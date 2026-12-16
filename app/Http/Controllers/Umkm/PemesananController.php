<?php

namespace App\Http\Controllers\Umkm;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReview;
use App\Models\PartnershipDeliverySchedule;
use App\Models\Payment;
use App\Models\ShipmentConfirmation;
use App\Services\MidtransService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PemesananController extends Controller
{
    public function __construct(
        protected MidtransService $midtransService
    ) {}

    /**
     * Tampilkan daftar pesanan UMKM yang sedang login.
     * Mengarahkan ke tab Pesanan & Pengiriman di portal UMKM.
     */
    public function index()
    {
        return redirect()->route('umkm.katalog.index', ['tab' => 'pemesanan']);
    }

    /**
     * Menerbitkan pesanan otomatis berdasarkan jadwal kontrak pengiriman (Auto Order).
     * Pesanan ini langsung masuk ke database orders & order_items dan muncul di portal Pemasok.
     */
    public function terbitkan(Request $request)
    {
        $request->validate([
            'schedule_id' => ['required', 'uuid', 'exists:partnership_delivery_schedules,id'],
            'quantity' => ['nullable', 'numeric', 'gt:0'],
        ], [
            'quantity.numeric' => 'Jumlah pesanan harus berupa angka yang valid.',
            'quantity.gt' => 'Jumlah pesanan harus lebih besar dari 0.',
        ]);

        $schedule = PartnershipDeliverySchedule::with(['partnership.supplier', 'supplierProduct'])->findOrFail($request->input('schedule_id'));
        $partnership = $schedule->partnership;
        $product = $schedule->supplierProduct;

        $umkm = Auth::user()?->umkmProfile;
        if ($umkm && $partnership && $partnership->umkm_id !== $umkm->id) {
            abort(403, 'Anda tidak memiliki hak akses terhadap jadwal kemitraan ini.');
        }

        $isContractActive = $partnership && in_array(strtolower((string) $partnership->status), ['active', 'approved', 'disetujui']);
        if (! $isContractActive) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Transaksi hanya diizinkan pada kontrak kemitraan aktif.',
                ], 422);
            }

            return redirect()->back()->with('error', 'Transaksi hanya diizinkan pada kontrak kemitraan aktif.');
        }

        if (! $product) {
            return redirect()->back()->with('error', 'Komoditas pada jadwal pengiriman ini tidak ditemukan.');
        }

        $volume = $request->filled('quantity')
            ? (float) $request->input('quantity')
            : (float) $schedule->volume_per_delivery;

        if ($volume <= 0) {
            $qtyError = 'Jumlah pesanan harus lebih besar dari 0.';

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => $qtyError,
                ], 422);
            }

            return redirect()->back()
                ->with('error', $qtyError)
                ->withErrors(['quantity' => $qtyError, 'schedule_id' => $qtyError]);
        }

        $price = (float) ($product->price ?? 0);
        $total = $volume * $price;

        $availableStock = $product->parseNumericStockCapacity();
        $isOutOfStock = in_array(strtolower((string) $product->stock_status), ['habis', 'stok habis'], true);
        if ($isOutOfStock || ($availableStock !== null && ($availableStock <= 0 || $volume > $availableStock))) {
            $stockError = 'Jumlah pesanan melebihi stok komoditas yang tersedia.';

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => $stockError,
                ], 422);
            }

            return redirect()->back()
                ->with('error', $stockError)
                ->withErrors(['schedule_id' => $stockError]);
        }

        DB::transaction(function () use ($partnership, $product, $volume, $price, $total) {
            $order = Order::create([
                'partnership_id' => $partnership->id,
                'order_date' => now()->toDateString(),
                'delivery_date' => now()->toDateString(),
                'total_amount' => $total,
                'order_status' => Order::STATUS_PENDING,
            ]);

            OrderItem::create([
                'order_id' => $order->id,
                'supplier_product_id' => $product->id,
                'quantity' => $volume,
                'quantity_delivered' => 0,
                'quantity_remaining' => $volume,
                'unit_price' => $price,
                'subtotal' => $total,
                'fulfillment_item_status' => 'pending',
            ]);

            $product->adjustStock(-$volume);
        });

        return redirect()->route('umkm.katalog.index', ['tab' => 'pemesanan', 'subtab' => 'auto-order'])
            ->with('success', '✓ Pesanan otomatis berhasil diterbitkan ke Pemasok! Pesanan telah masuk ke daftar pengiriman mitra pemasok.');
    }

    /**
     * Ensure the given order belongs to the currently authenticated UMKM profile.
     */
    private function ensureOrderOwnedByCurrentUmkm(Order $order): void
    {
        $umkm = Auth::user()?->umkmProfile;

        if (! $umkm || $order->partnership?->umkm_id !== $umkm->id) {
            abort(403, 'Anda tidak memiliki hak akses terhadap pesanan ini.');
        }
    }

    /**
     * Tampilkan detail modal konfirmasi penerimaan pesanan.
     * Digunakan oleh AJAX untuk mengambil data order & foto bukti.
     */
    public function showKonfirmasi(Order $order)
    {
        $this->ensureOrderOwnedByCurrentUmkm($order);

        $order->load([
            'partnership.supplier',
            'items.supplierProduct.commodity',
            'shipmentConfirmations',
        ]);

        return response()->json([
            'order' => $order,
            'shipments' => $order->shipmentConfirmations,
            'latest_shipment' => $order->latestShipmentConfirmation,
        ]);
    }

    /**
     * UMKM mengkonfirmasi penerimaan fisik Batch 1 beserta upload foto bukti.
     */
    public function konfirmasi(Request $request, Order $order)
    {
        $this->ensureOrderOwnedByCurrentUmkm($order);

        $hasShippedShipment = $order->shipmentConfirmations()
            ->where('shipment_batch', 1)
            ->whereNotNull('shipped_at')
            ->exists();

        if (
            in_array($order->order_status, [
                Order::STATUS_PENDING,
                Order::STATUS_CONFIRMED,
                Order::STATUS_WAITING_BACKORDER_APPROVAL,
                Order::STATUS_CANCELLED,
            ])
            || (! $hasShippedShipment && ! in_array($order->order_status, [Order::STATUS_SHIPPED, Order::STATUS_PARTIALLY_SHIPPED, 'DIKIRIM']))
        ) {
            return redirect()->back()->with('error', 'Pesanan belum dikirim oleh armada pemasok mitra.');
        }

        $request->validate([
            'proof_photo' => 'required|image|max:5120', // max 5MB
            'confirmation_notes' => 'nullable|string|max:500',
        ]);

        $umkm = Auth::user()?->umkmProfile;

        // Upload foto bukti ke storage
        $photoPath = $request->file('proof_photo')->store('shipment-proofs', 'public');
        $photoUrl = Storage::url($photoPath);

        DB::transaction(function () use ($request, $order, $umkm, $photoUrl) {
            // Cari shipment confirmation kloter 1 (atau buat jika belum ada)
            $batch1 = $order->shipmentConfirmations()->where('shipment_batch', 1)->first();

            if (! $batch1) {
                $batch1 = ShipmentConfirmation::create([
                    'order_id' => $order->id,
                    'shipment_batch' => 1,
                    'shipped_quantity' => $order->items->sum('quantity_delivered') ?: $order->items->sum('quantity'),
                    'backorder_action' => 'none',
                    'fulfillment_status' => 'BARANG_DITERIMA',
                    'shipped_at' => now(),
                ]);
            }

            // Update data penerimaan fisik batch 1
            $batch1->update([
                'received_at' => now(),
                'fulfillment_status' => 'BARANG_DITERIMA',
                'proof_photo_url' => $photoUrl,
                'confirmation_notes' => $request->input('confirmation_notes'),
                'confirmed_by_umkm_id' => $umkm?->id,
            ]);

            // Evaluasi status kelanjutan pesanan berdasarkan keputusan backorder
            if ($batch1->backorder_action === 'create_backorder') {
                if ($batch1->backorder_approval_status === 'pending') {
                    $order->update([
                        'order_status' => Order::STATUS_WAITING_BACKORDER_APPROVAL,
                    ]);
                } else {
                    $order->update([
                        'order_status' => Order::STATUS_BACKORDER_PENDING,
                    ]);
                }
            } elseif ($batch1->backorder_action === 'no_backorder' || $batch1->backorder_approval_status === 'rejected') {
                // Selesai sebagian karena sisa dibatalkan
                $order->update([
                    'order_status' => Order::STATUS_COMPLETED_PARTIAL,
                ]);
            } else {
                // Kirim Penuh lunas diterima
                $order->update([
                    'order_status' => Order::STATUS_COMPLETED,
                ]);
            }
        });

        // Flash message sesuai keputusan
        $batch1 = $order->shipmentConfirmations()->where('shipment_batch', 1)->first();
        if ($batch1?->backorder_action === 'create_backorder') {
            return redirect()->route('umkm.katalog.index', ['tab' => 'pemesanan', 'subtab' => 'payment'])
                ->with('success', '✓ Penerimaan fisik Batch 1 berhasil dikonfirmasi! Invoice Batch 1 kini siap dibayar di tab Pembayaran Midtrans, sementara sisa Backorder dipantau di tab "Pesanan Backorder".');
        } elseif ($batch1?->backorder_action === 'no_backorder') {
            return redirect()->route('umkm.katalog.index', ['tab' => 'pemesanan', 'subtab' => 'payment'])
                ->with('success', '✓ Penerimaan fisik Batch 1 berhasil dikonfirmasi (No Backorder). Invoice siap dibayar di tab Pembayaran Midtrans.');
        }

        return redirect()->route('umkm.katalog.index', ['tab' => 'pemesanan', 'subtab' => 'payment'])
            ->with('success', '✓ Penerimaan fisik seluruh bahan baku (Pengiriman Penuh) berhasil dikonfirmasi! Silakan lunasi invoice di tab Pembayaran Midtrans.');
    }

    /**
     * UMKM mengkonfirmasi penerimaan fisik sisa barang Backorder (Batch 2).
     */
    public function konfirmasiBackorder(Request $request, Order $order)
    {
        $this->ensureOrderOwnedByCurrentUmkm($order);

        // Pastikan Batch 1 sudah diterima terlebih dahulu
        $batch1 = $order->shipmentConfirmations()->where('shipment_batch', 1)->first();
        if (! $batch1 || ! $batch1->received_at) {
            return redirect()->back()->with('error', 'Silakan konfirmasi penerimaan fisik Batch 1 terlebih dahulu sebelum mengonfirmasi sisa Backorder.');
        }

        // Pastikan Batch 2 sudah dikirim oleh pemasok
        $batch2 = $order->shipmentConfirmations()->where('shipment_batch', 2)->first();
        if (! $batch2 || ! $batch2->shipped_at) {
            return redirect()->back()->with('error', 'Pemasok belum mengirimkan pengiriman sisa Backorder (Batch 2).');
        }

        $request->validate([
            'proof_photo' => 'required|image|max:5120',
            'confirmation_notes' => 'nullable|string|max:500',
        ]);

        $umkm = Auth::user()?->umkmProfile;

        $photoPath = $request->file('proof_photo')->store('shipment-proofs', 'public');
        $photoUrl = Storage::url($photoPath);

        DB::transaction(function () use ($request, $order, $umkm, $photoUrl, $batch2) {
            $batch2->update([
                'received_at' => now(),
                'fulfillment_status' => 'BARANG_DITERIMA',
                'proof_photo_url' => $photoUrl,
                'confirmation_notes' => $request->input('confirmation_notes'),
                'confirmed_by_umkm_id' => $umkm?->id,
            ]);

            // Pesanan kini selesai penuh!
            $order->update([
                'order_status' => Order::STATUS_COMPLETED,
            ]);
        });

        return redirect()->route('umkm.katalog.index', ['tab' => 'pemesanan', 'subtab' => 'payment'])
            ->with('success', '✓ Penerimaan fisik sisa Backorder (Batch 2) berhasil dikonfirmasi! Invoice Batch 2 kini siap Anda bayar di tab Pembayaran Midtrans.');
    }

    /**
     * UMKM melakukan pembayaran tagihan/invoice untuk batch pengiriman tertentu via Midtrans Simulator.
     */
    public function bayarInvoice(Request $request, Payment $payment)
    {
        $request->validate([
            'payment_method' => ['nullable', 'string', 'max:100'],
        ]);

        $method = $request->input('payment_method', 'Midtrans BCA Virtual Account');

        $payment->update([
            'payment_method' => $method,
            'payment_status' => 'PAID',
            'midtrans_transaction_id' => 'MID-'.date('YmdHis').'-'.strtoupper(substr(uniqid(), -5)),
            'transaction_time' => now(),
            'paid_at' => now(),
        ]);

        $batchText = $payment->shipment_batch == 2 ? 'Batch 2 (Backorder)' : 'Batch 1';
        $invText = $payment->invoice_number ?: 'Invoice';

        // Cek apakah seluruh invoice untuk order ini sudah lunas
        $order = $payment->order;
        if ($order) {
            $hasUnpaidPayments = $order->payments()->whereNotIn('payment_status', ['PAID', 'settlement', 'capture', 'success'])->exists();
            if (! $hasUnpaidPayments && in_array($order->order_status, [Order::STATUS_COMPLETED, 'BARANG_DITERIMA'])) {
                // Semua batch sudah lunas dan barang sudah diterima
                return redirect()->route('umkm.katalog.index', ['tab' => 'pemesanan', 'subtab' => 'rating'])
                    ->with('success', "Pembayaran {$invText} ({$batchText}) sebesar Rp ".number_format($payment->amount, 0, ',', '.').' berhasil lunas via Midtrans. Seluruh tagihan pesanan telah selesai dibayar.');
            }
        }

        return redirect()->route('umkm.katalog.index', ['tab' => 'pemesanan', 'subtab' => 'payment'])
            ->with('success', "Pembayaran {$invText} ({$batchText}) sebesar Rp ".number_format($payment->amount, 0, ',', '.').' berhasil lunas via Midtrans.');
    }

    /**
     * Dapatkan Snap Token dari Midtrans untuk pembayaran invoice batch.
     */
    public function getSnapToken(Payment $payment): JsonResponse
    {
        if ($payment->isPaid()) {
            return response()->json([
                'success' => false,
                'message' => 'Tagihan invoice ini sudah berstatus lunas.',
            ], 400);
        }

        if (empty(config('midtrans.server_key'))) {
            return response()->json([
                'success' => false,
                'is_mock' => true,
                'message' => 'MIDTRANS_SERVER_KEY belum disetel di file .env. Anda dapat menggunakan simulator cepat atau memasukkan kunci Midtrans Sandbox.',
            ]);
        }

        try {
            $snapToken = $this->midtransService->createSnapToken($payment);

            return response()->json([
                'success' => true,
                'snap_token' => $snapToken,
                'client_key' => config('midtrans.client_key'),
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal membuat transaksi Midtrans: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Sinkronisasi status pembayaran langsung ke API Midtrans.
     */
    public function syncPaymentStatus(Payment $payment)
    {
        try {
            $result = $this->midtransService->syncTransactionStatus($payment);
            $status = $result['payment_status'] ?? $payment->payment_status;

            return redirect()->back()->with('success', "Status pembayaran Midtrans berhasil disinkronkan: {$status}");
        } catch (Exception $e) {
            return redirect()->back()->with('error', 'Gagal menyinkronkan status dengan Midtrans: '.$e->getMessage());
        }
    }

    /**
     * UMKM menyetujui pengajuan backorder / pemenuhan sebagian dari pemasok.
     */
    public function terimaBackorder(Request $request, Order $order)
    {
        $this->ensureOrderOwnedByCurrentUmkm($order);

        $batch1 = $order->shipmentConfirmations()->where('shipment_batch', 1)->first();

        if (! $batch1 || ! in_array($batch1->backorder_action, ['create_backorder', 'no_backorder'])) {
            return redirect()->back()->with('error', 'Tidak ada pengajuan backorder / pemenuhan sebagian yang dapat disetujui untuk pesanan ini.');
        }

        DB::transaction(function () use ($order, $batch1) {
            $batch1->update([
                'backorder_approval_status' => 'approved',
                'backorder_approved_at' => now(),
            ]);

            if ($batch1->backorder_action === 'no_backorder') {
                // UMKM menyetujui pemenuhan sebagian tanpa backorder:
                // Sisa kuantitas resmi dibatalkan & total tagihan disesuaikan hanya untuk kuantitas yang disetujui.
                $newTotalAmount = 0;
                foreach ($order->items as $item) {
                    $deliveredQty = (float) $item->quantity_delivered;
                    $newSubtotal = $deliveredQty * (float) $item->unit_price;
                    $newTotalAmount += $newSubtotal;

                    $item->update([
                        'quantity_remaining' => 0,
                        'fulfillment_item_status' => 'partially_accepted',
                        'subtotal' => $newSubtotal,
                    ]);
                }

                $order->update([
                    'total_amount' => $newTotalAmount,
                    'order_status' => Order::STATUS_BACKORDER_PENDING,
                ]);
            } else {
                // Status pesanan resmi masuk ke antrean backorder aktif
                $order->update([
                    'order_status' => Order::STATUS_BACKORDER_PENDING,
                ]);
            }
        });

        $msg = $batch1->backorder_action === 'no_backorder'
            ? '✓ Anda menyetujui pemenuhan sebagian (tanpa backorder). Sisa pesanan ditiadakan & total tagihan disesuaikan. Menunggu pemasok memberangkatkan barang.'
            : '✓ Anda menyetujui pengajuan Backorder! Sisa barang akan dikirim oleh pemasok sesuai estimasi jadwal.';

        return redirect()->route('umkm.katalog.index', ['tab' => 'pemesanan', 'subtab' => 'backorder'])
            ->with('success', $msg);
    }

    /**
     * UMKM menolak pengajuan backorder / pemenuhan sebagian dari pemasok.
     */
    public function tolakBackorder(Request $request, Order $order)
    {
        $this->ensureOrderOwnedByCurrentUmkm($order);

        $request->validate([
            'rejection_reason' => ['required', 'string', 'max:500'],
        ]);

        $batch1 = $order->shipmentConfirmations()->where('shipment_batch', 1)->first();

        if (! $batch1 || ! in_array($batch1->backorder_action, ['create_backorder', 'no_backorder'])) {
            return redirect()->back()->with('error', 'Tidak ada pengajuan yang dapat ditolak untuk pesanan ini.');
        }

        DB::transaction(function () use ($request, $order, $batch1) {
            $reason = $request->input('rejection_reason');

            $batch1->update([
                'backorder_approval_status' => 'rejected',
                'backorder_rejection_reason' => $reason,
                'backorder_rejected_at' => now(),
            ]);

            if ($batch1->backorder_action === 'no_backorder') {
                // Pemasok mengajukan pemenuhan sebagian tanpa backorder, namun ditolak oleh UMKM.
                // Seluruh pesanan resmi dibatalkan karena UMKM tidak menerima pasokan parsial tanpa sisa.
                foreach ($order->items as $item) {
                    $item->update([
                        'quantity_remaining' => 0,
                        'fulfillment_item_status' => 'cancelled',
                    ]);
                }

                $order->update([
                    'order_status' => Order::STATUS_CANCELLED,
                ]);
            } else {
                $batch1->update([
                    'backorder_action' => 'no_backorder',
                ]);

                // Sisa kuantitas resmi dibatalkan
                $newTotalAmount = 0;
                foreach ($order->items as $item) {
                    $deliveredQty = (float) $item->quantity_delivered;
                    $newSubtotal = $deliveredQty * (float) $item->unit_price;
                    $newTotalAmount += $newSubtotal;

                    $item->update([
                        'quantity_remaining' => 0,
                        'fulfillment_item_status' => 'cancelled',
                        'subtotal' => $newSubtotal,
                    ]);
                }

                // Total tagihan pesanan otomatis dipotong dan dihitung ulang hanya untuk kloter 1
                $order->update([
                    'total_amount' => $newTotalAmount,
                    'order_status' => $batch1->shipped_at ? ($batch1->received_at ? Order::STATUS_COMPLETED_PARTIAL : Order::STATUS_PARTIALLY_SHIPPED) : Order::STATUS_BACKORDER_PENDING,
                ]);

                // Sesuaikan invoice Batch 1 jika sudah ada
                $payment1 = $order->payments()->where('shipment_batch', 1)->first();
                if ($payment1) {
                    $payment1->update([
                        'amount' => $newTotalAmount,
                        'notes' => 'Tagihan disesuaikan (Backorder ditolak UMKM: '.$reason.')',
                    ]);
                }
            }

            // Hapus record invoice batch 2 jika pernah terbuat
            $order->payments()->where('shipment_batch', 2)->delete();
        });

        $msg = $batch1->backorder_action === 'no_backorder'
            ? '✓ Pengajuan pemenuhan sebagian berhasil ditolak. Seluruh pesanan telah dibatalkan.'
            : '✓ Pengajuan Backorder berhasil ditolak. Sisa pesanan dibatalkan dan total tagihan disesuaikan hanya untuk kloter yang dikirim.';

        return redirect()->route('umkm.katalog.index', ['tab' => 'pemesanan', 'subtab' => 'backorder'])
            ->with('success', $msg);
    }

    /**
     * Menyimpan atau mengupdate rating bintang dan pesan teks ulasan pesanan oleh UMKM.
     */
    public function storeOrUpdateReview(Request $request, $orderId): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'review' => 'required|string|max:1000',
        ]);

        $order = Order::with('partnership.supplier')->findOrFail($orderId);

        $user = Auth::user();
        $umkm = $user?->umkmProfile;

        // Validasi kepemilikan pesanan
        if (! $umkm || $order->partnership?->umkm_id !== $umkm->id) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki hak akses untuk memberikan ulasan pada pesanan ini.',
                ], 403);
            }

            return redirect()->back()->with('error', 'Anda tidak memiliki hak akses untuk memberikan ulasan pada pesanan ini.');
        }

        // Validasi status pesanan harus sudah selesai sebelum ulasan dapat dikirim
        $completedStatuses = [Order::STATUS_COMPLETED, Order::STATUS_COMPLETED_PARTIAL, 'completed', 'SELESAI'];
        if (! in_array($order->order_status, $completedStatuses, true)) {
            $statusError = 'Ulasan hanya dapat diberikan untuk pesanan yang sudah selesai.';

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => $statusError,
                ], 422);
            }

            return redirect()->back()->with('error', $statusError);
        }

        $umkmId = $umkm?->id ?? $order->partnership?->umkm_id;
        $supplierId = $order->partnership?->supplier_id;

        $review = OrderReview::updateOrCreate(
            ['order_id' => $order->id],
            [
                'umkm_id' => $umkmId,
                'supplier_id' => $supplierId,
                'rating' => (int) $validated['rating'],
                'review' => trim($validated['review']),
            ]
        );

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => '✓ Ulasan & Rating '.$review->rating.' Bintang berhasil disimpan!',
                'data' => [
                    'order_id' => $order->id,
                    'rating' => $review->rating,
                    'review' => $review->review,
                    'updated_at' => $review->updated_at?->format('d/m/Y H:i'),
                ],
            ]);
        }

        return redirect()->route('umkm.katalog.index', ['tab' => 'pemesanan', 'subtab' => 'rating'])
            ->with('success', '✓ Ulasan & Rating '.$review->rating.' Bintang berhasil disimpan!');
    }

    public function batalPesanan(Request $request, Order $order)
    {
        $umkm = Auth::user()?->umkmProfile;
        if (! $umkm && ! Auth::check()) {
            $dummyUmkmUser = User::where('role', 'umkm')->first();
            $umkm = $dummyUmkmUser?->umkmProfile;
        }

        if (! $umkm || $order->partnership?->umkm_id !== $umkm->id) {
            abort(403, 'Akses ditolak.');
        }

        $diffMinutes = $order->created_at ? abs(now()->diffInMinutes($order->created_at)) : 999;
        if ($diffMinutes >= 30) {
            return redirect()->back()->with('error', 'Batas waktu 30 menit untuk membatalkan pesanan telah berakhir.');
        }

        $isShipped = $order->shipmentConfirmations()->whereNotNull('shipped_at')->exists();
        if ($isShipped) {
            return redirect()->back()->with('error', 'Pesanan tidak dapat dibatalkan karena armada pemasok telah diberangkatkan.');
        }

        if (! in_array($order->order_status, ['pending', 'confirmed'])) {
            return redirect()->back()->with('error', 'Status pesanan saat ini tidak memungkinkan pembatalan.');
        }

        DB::transaction(function () use ($order) {
            $order->update([
                'order_status' => Order::STATUS_CANCELLED,
            ]);

            foreach ($order->items()->with('supplierProduct')->get() as $item) {
                $item->update([
                    'quantity_remaining' => 0,
                    'fulfillment_item_status' => 'cancelled',
                ]);

                $item->supplierProduct?->adjustStock((float) $item->quantity);
            }
        });

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Pesanan #'.strtoupper(substr($order->id, 0, 8)).' berhasil dibatalkan.',
            ]);
        }

        return redirect()->route('umkm.katalog.index', ['tab' => 'pemesanan', 'subtab' => 'auto-order'])
            ->with('success', 'Pesanan #'.strtoupper(substr($order->id, 0, 8)).' berhasil dibatalkan.');
    }
}
