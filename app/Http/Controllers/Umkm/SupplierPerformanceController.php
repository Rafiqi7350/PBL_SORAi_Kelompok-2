<?php

namespace App\Http\Controllers\Umkm;

use App\Http\Controllers\Controller;
use App\Models\Partnership;
use App\Models\SupplierPerformanceScore;
use App\Models\SupplierProfile;
use App\Services\Performance\SupplierPerformanceTrackerService;
use App\Support\InputSanitizer;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class SupplierPerformanceController extends Controller
{
    public function __construct(
        protected SupplierPerformanceTrackerService $trackerService
    ) {}

    /**
     * Tampilkan detail evaluasi skor performa pemasok (OTD, Pemenuhan Kuota, Kualitas & Bintang).
     */
    public function show(string $supplierId, Request $request): JsonResponse
    {
        $supplier = SupplierProfile::findOrFail($supplierId);

        $partnership = null;
        if ($request->has('partnership_id')) {
            $partnership = Partnership::find($request->query('partnership_id'));
        }

        $latestScore = $partnership?->latestSupplierPerformanceScore ?? $supplier->latestPerformanceScore;

        if (! $latestScore) {
            $latestScore = $this->trackerService->calculate($supplier, $partnership);
        }

        $umkm = Auth::user()?->umkmProfile;
        $contracts = $this->getUmkmSupplierContracts($umkm?->id, $supplier->id);

        return response()->json([
            'status' => 'success',
            'data' => $this->formatPerformancePayload($supplier, $latestScore, $contracts),
        ]);
    }

    /**
     * Hitung ulang skor performa pemasok berdasarkan data riwayat transaksi & pengiriman terbaru.
     */
    public function recalculate(string $supplierId, Request $request): JsonResponse
    {
        $supplier = SupplierProfile::findOrFail($supplierId);

        $partnership = null;
        if ($request->has('partnership_id')) {
            $partnership = Partnership::find($request->input('partnership_id'));
        }

        $newScore = $this->trackerService->calculate($supplier, $partnership);
        $umkm = Auth::user()?->umkmProfile;
        $contracts = $this->getUmkmSupplierContracts($umkm?->id, $supplier->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Skor performa pemasok berhasil dikalkulasi ulang.',
            'data' => $this->formatPerformancePayload($supplier, $newScore, $contracts),
        ]);
    }

    /**
     * Ajukan penyelesaian kontrak kemitraan dari UMKM ke pemasok melalui Rapor Detail SLA.
     */
    public function requestCompletion(string $supplierId, Request $request): JsonResponse
    {
        $umkm = Auth::user()?->umkmProfile;
        if (! $umkm) {
            return response()->json([
                'status' => 'error',
                'message' => 'Profil UMKM tidak ditemukan.',
            ], 403);
        }

        $supplier = SupplierProfile::findOrFail($supplierId);

        $validated = $request->validate([
            'partnership_ids' => ['nullable', 'array', 'min:1'],
            'partnership_ids.*' => ['uuid'],
            'partnership_id' => ['nullable', 'uuid'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ], [
            'partnership_ids.min' => 'Pilih minimal satu kontrak bahan baku yang ingin diselesaikan.',
            'reason.max' => 'Alasan pengajuan penyelesaian kontrak maksimal 1000 karakter.',
        ]);

        $requestedIds = collect($validated['partnership_ids'] ?? []);
        if ($requestedIds->isEmpty() && ! empty($validated['partnership_id'])) {
            $requestedIds = collect([$validated['partnership_id']]);
        }

        if ($requestedIds->isEmpty()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pilih minimal satu kontrak bahan baku yang ingin diajukan penyelesaiannya.',
            ], 422);
        }

        $cleanedReason = InputSanitizer::sanitize($validated['reason'] ?? '');
        $sanitizedReason = $cleanedReason !== '' ? $cleanedReason : 'Pengajuan penyelesaian kontrak oleh UMKM.';

        $partnerships = Partnership::with(['deliverySchedules.supplierProduct.commodity'])
            ->where('umkm_id', $umkm->id)
            ->where('supplier_id', $supplier->id)
            ->whereIn('id', $requestedIds->unique()->values()->all())
            ->get();

        if ($partnerships->count() !== $requestedIds->unique()->count()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Sebagian kontrak yang dipilih tidak ditemukan atau bukan milik akun UMKM Anda.',
            ], 404);
        }

        $ineligible = $partnerships->first(function (Partnership $p): bool {
            $isPendingOrRejected = in_array(strtolower((string) $p->status), ['pending', 'menunggu', 'dalam_review', 'rejected', 'ditolak', 'cancelled', 'dibatalkan'], true);

            return $isPendingOrRejected || $p->isTerminatedStatus() || $p->hasPendingCompletionRequest();
        });

        if ($ineligible) {
            $msg = $ineligible->hasPendingCompletionRequest()
                ? "Kontrak {$ineligible->contract_code} sudah memiliki pengajuan penyelesaian yang sedang menunggu persetujuan pemasok."
                : "Kontrak {$ineligible->contract_code} tidak dalam status yang dapat diajukan penyelesaiannya.";

            return response()->json([
                'status' => 'error',
                'message' => $msg,
            ], 422);
        }

        DB::transaction(function () use ($partnerships, $sanitizedReason): void {
            foreach ($partnerships as $partnership) {
                $partnership->update([
                    'completion_status' => Partnership::COMPLETION_STATUS_PENDING,
                    'completion_requested_by' => Partnership::COMPLETION_BY_UMKM,
                    'completion_reason' => $sanitizedReason,
                    'completion_requested_at' => now(),
                    'completion_responded_at' => null,
                    'completion_rejection_reason' => null,
                ]);
            }
        });

        $latestScore = $supplier->latestPerformanceScore ?? $this->trackerService->calculate($supplier);
        $contracts = $this->getUmkmSupplierContracts($umkm->id, $supplier->id);
        $count = $partnerships->count();

        return response()->json([
            'status' => 'success',
            'message' => "Pengajuan penyelesaian untuk {$count} kontrak berhasil dikirim ke pemasok {$supplier->company_name}.",
            'data' => $this->formatPerformancePayload($supplier, $latestScore, $contracts),
        ]);
    }

    /**
     * Ubah status siklus kontrak dari sisi UMKM (jeda, aktifkan kembali, atau ajukan selesai) di Rapor Detail SLA.
     */
    public function updateContractStatus(string $supplierId, string $partnershipId, Request $request): JsonResponse
    {
        $umkm = Auth::user()?->umkmProfile;
        if (! $umkm) {
            return response()->json(['status' => 'error', 'message' => 'Profil UMKM tidak ditemukan.'], 403);
        }

        $supplier = SupplierProfile::findOrFail($supplierId);
        $partnership = Partnership::with(['deliverySchedules.supplierProduct.commodity'])
            ->where('umkm_id', $umkm->id)
            ->where('supplier_id', $supplier->id)
            ->findOrFail($partnershipId);

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:activate,pause,terminate'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'apply_to_all_umkm_contracts' => ['nullable', 'boolean'],
        ], [
            'action.required' => 'Aksi perubahan status kontrak wajib dipilih.',
            'action.in' => 'Aksi status kontrak tidak valid.',
            'reason.max' => 'Alasan maksimal 1000 karakter.',
        ]);

        $action = $validated['action'];
        $isTerminated = $partnership->isTerminatedStatus();

        if ($isTerminated && $action !== 'activate') {
            return response()->json([
                'status' => 'error',
                'message' => "Kontrak {$partnership->contract_code} yang telah selesai/dihentikan hanya dapat diaktifkan kembali.",
            ], 422);
        }

        if ($action === 'terminate') {
            if ($partnership->hasPendingCompletionRequest()) {
                $msg = $partnership->isCompletionRequestedBy(Partnership::COMPLETION_BY_SUPPLIER)
                    ? "Pemasok sudah mengajukan pemberhentian untuk kontrak {$partnership->contract_code}. Silakan setujui atau tolak di daftar kontrak."
                    : "Kontrak {$partnership->contract_code} sudah memiliki pengajuan penyelesaian yang sedang menunggu persetujuan pemasok.";

                return response()->json([
                    'status' => 'error',
                    'message' => $msg,
                ], 422);
            }

            $cleanedReason = InputSanitizer::sanitize($validated['reason'] ?? '');
            $reason = $cleanedReason !== '' ? $cleanedReason : 'Pengajuan penyelesaian kontrak oleh UMKM.';

            $partnership->update([
                'completion_status' => Partnership::COMPLETION_STATUS_PENDING,
                'completion_requested_by' => Partnership::COMPLETION_BY_UMKM,
                'completion_reason' => $reason,
                'completion_requested_at' => now(),
                'completion_responded_at' => null,
                'completion_rejection_reason' => null,
            ]);

            $latestScore = $supplier->latestPerformanceScore ?? $this->trackerService->calculate($supplier);
            $contracts = $this->getUmkmSupplierContracts($umkm->id, $supplier->id);

            return response()->json([
                'status' => 'success',
                'message' => "Pengajuan penyelesaian kontrak {$partnership->contract_code} berhasil dikirim ke pemasok {$supplier->company_name}.",
                'data' => $this->formatPerformancePayload($supplier, $latestScore, $contracts),
            ]);
        }

        $applyAll = $request->boolean('apply_to_all_umkm_contracts');

        DB::transaction(function () use ($partnership, $umkm, $supplier, $action, $applyAll): void {
            if ($action === 'activate') {
                $targets = $applyAll
                    ? Partnership::with('deliverySchedules')
                        ->where('umkm_id', $umkm->id)
                        ->where('supplier_id', $supplier->id)
                        ->whereRaw("LOWER(COALESCE(status, '')) NOT IN ('pending', 'menunggu', 'dalam_review', 'rejected', 'ditolak', 'cancelled', 'dibatalkan')")
                        ->get()
                    : collect([$partnership]);

                foreach ($targets as $target) {
                    $wasTerminated = $target->isTerminatedStatus();
                    $payload = ['status' => Partnership::STATUS_ACTIVE];

                    if ($wasTerminated) {
                        $payload = array_merge($payload, [
                            'completion_status' => null,
                            'completion_requested_by' => null,
                            'completion_reason' => null,
                            'completion_requested_at' => null,
                            'completion_responded_at' => null,
                            'completion_rejection_reason' => null,
                        ]);
                    }

                    $target->update($payload);

                    if ($wasTerminated) {
                        $target->deliverySchedules()->update(['is_auto_order_active' => true]);
                    }
                }
            } else {
                $partnership->update(['status' => Partnership::STATUS_PAUSED]);
                $partnership->deliverySchedules()->update(['is_auto_order_active' => false]);
            }
        });

        $message = $action === 'activate'
            ? "Kontrak {$partnership->contract_code} berhasil diaktifkan kembali."
            : "Kontrak {$partnership->contract_code} berhasil dijeda sementara.";

        $latestScore = $supplier->latestPerformanceScore ?? $this->trackerService->calculate($supplier);
        $contracts = $this->getUmkmSupplierContracts($umkm->id, $supplier->id);

        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $this->formatPerformancePayload($supplier, $latestScore, $contracts),
        ]);
    }

    /**
     * Setujui pengajuan pemberhentian kontrak yang dikirim oleh pemasok.
     */
    public function approveCompletion(string $supplierId, string $partnershipId): JsonResponse
    {
        $umkm = Auth::user()?->umkmProfile;
        if (! $umkm) {
            return response()->json(['status' => 'error', 'message' => 'Profil UMKM tidak ditemukan.'], 403);
        }

        $supplier = SupplierProfile::findOrFail($supplierId);
        $partnership = Partnership::with(['deliverySchedules.supplierProduct.commodity'])
            ->where('umkm_id', $umkm->id)
            ->where('supplier_id', $supplier->id)
            ->findOrFail($partnershipId);

        if ($partnership->isTerminatedStatus()) {
            return response()->json([
                'status' => 'error',
                'message' => "Kontrak {$partnership->contract_code} sudah dihentikan atau selesai sebelumnya.",
            ], 422);
        }

        if (! $partnership->isCompletionRequestedBy(Partnership::COMPLETION_BY_SUPPLIER)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kontrak ini tidak memiliki pengajuan pemberhentian dari pemasok yang menunggu persetujuan Anda.',
            ], 422);
        }

        DB::transaction(function () use ($partnership): void {
            $partnership->update([
                'status' => Partnership::STATUS_TERMINATED,
                'completion_status' => Partnership::COMPLETION_STATUS_APPROVED,
                'completion_responded_at' => now(),
                'completion_rejection_reason' => null,
            ]);

            $partnership->deliverySchedules()->update(['is_auto_order_active' => false]);
        });

        $latestScore = $supplier->latestPerformanceScore ?? $this->trackerService->calculate($supplier);
        $contracts = $this->getUmkmSupplierContracts($umkm->id, $supplier->id);

        return response()->json([
            'status' => 'success',
            'message' => "Pengajuan pemberhentian kontrak {$partnership->contract_code} telah disetujui. Kontrak kini berakhir dan Auto-Order dinonaktifkan.",
            'data' => $this->formatPerformancePayload($supplier, $latestScore, $contracts),
        ]);
    }

    /**
     * Tolak pengajuan pemberhentian kontrak yang dikirim oleh pemasok.
     */
    public function rejectCompletion(string $supplierId, string $partnershipId, Request $request): JsonResponse
    {
        $umkm = Auth::user()?->umkmProfile;
        if (! $umkm) {
            return response()->json(['status' => 'error', 'message' => 'Profil UMKM tidak ditemukan.'], 403);
        }

        $supplier = SupplierProfile::findOrFail($supplierId);
        $partnership = Partnership::with(['deliverySchedules.supplierProduct.commodity'])
            ->where('umkm_id', $umkm->id)
            ->where('supplier_id', $supplier->id)
            ->findOrFail($partnershipId);

        if ($partnership->isTerminatedStatus()) {
            return response()->json([
                'status' => 'error',
                'message' => "Kontrak {$partnership->contract_code} sudah berakhir.",
            ], 422);
        }

        if (! $partnership->isCompletionRequestedBy(Partnership::COMPLETION_BY_SUPPLIER)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kontrak ini tidak memiliki pengajuan pemberhentian dari pemasok yang menunggu persetujuan Anda.',
            ], 422);
        }

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:3', 'max:1000'],
        ], [
            'rejection_reason.required' => 'Alasan penolakan pemberhentian kontrak wajib diisi.',
            'rejection_reason.min' => 'Alasan penolakan minimal 3 karakter.',
            'rejection_reason.max' => 'Alasan penolakan maksimal 1000 karakter.',
        ]);

        $sanitizedReason = InputSanitizer::sanitize($validated['rejection_reason']);
        if (mb_strlen($sanitizedReason) < 3) {
            return response()->json([
                'status' => 'error',
                'message' => 'Alasan penolakan minimal 3 karakter yang valid.',
            ], 422);
        }

        $partnership->update([
            'completion_status' => Partnership::COMPLETION_STATUS_REJECTED,
            'completion_responded_at' => now(),
            'completion_rejection_reason' => $sanitizedReason,
        ]);

        $latestScore = $supplier->latestPerformanceScore ?? $this->trackerService->calculate($supplier);
        $contracts = $this->getUmkmSupplierContracts($umkm->id, $supplier->id);

        return response()->json([
            'status' => 'success',
            'message' => "Pengajuan pemberhentian kontrak {$partnership->contract_code} ditolak. Kontrak tetap berjalan.",
            'data' => $this->formatPerformancePayload($supplier, $latestScore, $contracts),
        ]);
    }

    /**
     * Ambil daftar kontrak antara UMKM dan pemasok untuk ditampilkan di Rapor Detail SLA.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function getUmkmSupplierContracts(?string $umkmId, string $supplierId): array
    {
        if (! $umkmId) {
            return [];
        }

        $partnerships = Partnership::with(['deliverySchedules.supplierProduct.commodity'])
            ->where('umkm_id', $umkmId)
            ->where('supplier_id', $supplierId)
            ->whereRaw("LOWER(COALESCE(status, '')) NOT IN ('pending', 'menunggu', 'dalam_review', 'rejected', 'ditolak', 'cancelled', 'dibatalkan')")
            ->latest()
            ->get();

        return $partnerships->map(function (Partnership $p): array {
            $schedule = $p->deliverySchedules->sortByDesc('created_at')->first();
            $commodity = $schedule?->supplierProduct?->commodity;
            $commodityName = $commodity?->name ?? 'Komoditas Pasokan';
            $unit = $schedule?->unit ?? $commodity?->unit ?? 'kg';
            $volumePerDelivery = (float) ($schedule?->volume_per_delivery ?? 0);
            $isTerminated = $p->isTerminatedStatus();
            $isPaused = $p->isPausedStatus();
            $isPendingCompletion = $p->hasPendingCompletionRequest();
            $requestedBy = $p->resolveCompletionRequester();

            $statusLabel = match (true) {
                $isTerminated => 'Kontrak Selesai',
                $isPendingCompletion && $requestedBy === Partnership::COMPLETION_BY_SUPPLIER => 'Pengajuan Berhenti dari Pemasok',
                $isPendingCompletion => 'Menunggu Persetujuan Pemasok',
                $isPaused => 'Dijeda Sementara',
                default => 'Kontrak Aktif',
            };

            $lifecycleStatus = match (true) {
                $isTerminated => 'terminated',
                $isPaused => 'paused',
                default => 'active',
            };

            return [
                'id' => (string) $p->id,
                'contract_code' => $p->contract_code,
                'commodity_name' => $commodityName,
                'volume_per_delivery' => $volumePerDelivery,
                'unit' => $unit,
                'status' => (string) $p->status,
                'lifecycle_status' => $lifecycleStatus,
                'status_label' => $statusLabel,
                'is_terminated' => $isTerminated,
                'is_paused' => $isPaused,
                'completion_status' => $p->completion_status,
                'completion_requested_by' => $requestedBy,
                'completion_reason' => $p->completion_reason,
                'completion_requested_at_formatted' => $p->completion_requested_at
                    ? Carbon::parse($p->completion_requested_at)->locale('id')->translatedFormat('d M Y H:i')
                    : null,
                'completion_responded_at_formatted' => $p->completion_responded_at
                    ? Carbon::parse($p->completion_responded_at)->locale('id')->translatedFormat('d M Y H:i')
                    : null,
                'completion_rejection_reason' => $p->completion_rejection_reason,
                'can_request_completion' => ! $isTerminated && ! $isPendingCompletion,
                'can_reactivate' => $isTerminated || $isPaused,
                'can_respond_supplier_termination' => ! $isTerminated && $p->isCompletionRequestedBy(Partnership::COMPLETION_BY_SUPPLIER),
            ];
        })->values()->all();
    }

    /**
     * Format payload performa pemasok secara konsisten dan lengkap.
     *
     * @param  array<int, array<string, mixed>>  $contracts
     */
    protected function formatPerformancePayload(SupplierProfile $supplier, SupplierPerformanceScore $latestScore, array $contracts = []): array
    {
        $metrics = $latestScore->metrics_breakdown ?? [];

        return [
            'supplier_id' => $supplier->id,
            'company_name' => $supplier->company_name,
            'owner_name' => $supplier->owner_name,
            'warehouse_address' => $supplier->warehouse_address,
            'delivery_area' => $supplier->delivery_area ?? 'Lokal',
            'final_score' => (float) $latestScore->final_score,
            'star_rating' => (float) $latestScore->star_rating,
            'grade' => $latestScore->grade,
            'grade_label' => $latestScore->getGradeLabel(),
            'grade_badge_color' => $latestScore->getGradeBadgeColor(),
            'is_recommended_for_renewal' => $latestScore->isRecommendedForRenewal(),
            'scores' => [
                'on_time_delivery' => (float) $latestScore->on_time_delivery_score,
                'quota_fulfillment' => (float) $latestScore->quota_fulfillment_score,
                'quality_rating' => (float) $latestScore->quality_rating_score,
            ],
            'metrics_summary' => [
                'otd_rate' => $metrics['delivery']['otd_rate'] ?? 100.0,
                'avg_delay_hours' => $metrics['delivery']['avg_delay_hours'] ?? 0.0,
                'severe_delays_count' => $metrics['delivery']['severe_delays_count'] ?? 0,
                'fill_rate' => $metrics['fulfillment']['fill_rate'] ?? 100.0,
                'backorder_rate' => $metrics['fulfillment']['backorder_rate'] ?? 0.0,
                'cancellation_rate' => $metrics['fulfillment']['cancellation_rate'] ?? 0.0,
                'average_rating' => $metrics['quality']['average_rating'] ?? 5.0,
                'defect_free_rate' => $metrics['quality']['defect_free_rate'] ?? 100.0,
                'total_reviews' => $metrics['quality']['total_reviews'] ?? 0,
                'total_shipments' => $metrics['total_shipments'] ?? 0,
                'is_cold_start' => (bool) ($metrics['is_cold_start'] ?? false),
            ],
            'recommendations' => $latestScore->recommendations ?? [
                'contract_advice' => 'Evaluasi berkala standar pemenuhan kontrak.',
                'buffer_stock_advice' => 'Siapkan cadangan bahan baku proporsional.',
                'negotiation_tip' => 'Diskusikan komitmen SLA pengiriman pada siklus berikutnya.',
            ],
            'calculated_at' => $latestScore->calculated_at?->translatedFormat('d F Y H:i WIB') ?? now()->translatedFormat('d F Y H:i WIB'),
            'contracts' => $contracts,
        ];
    }
}
