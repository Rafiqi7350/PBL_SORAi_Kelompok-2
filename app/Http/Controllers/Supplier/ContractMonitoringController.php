<?php

namespace App\Http\Controllers\Supplier;

use App\Http\Controllers\Controller;
use App\Models\Partnership;
use App\Models\PartnershipEvaluation;
use App\Services\Contract\ContractMonitoringService;
use App\Services\Reliability\UmkmReliabilityScoreService;
use App\Support\InputSanitizer;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ContractMonitoringController extends Controller
{
    public function __construct(
        protected ContractMonitoringService $contractService,
        protected UmkmReliabilityScoreService $reliabilityService
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $supplier = Auth::user()?->supplierProfile;

        if (! $supplier) {
            return redirect()->route('register.supplier')
                ->with('error', 'Silakan daftarkan profil Pemasok terlebih dahulu.');
        }

        $search = trim((string) $request->input('search', ''));
        $statusFilter = strtolower(trim((string) $request->input('status', 'all')));

        if (! in_array($statusFilter, ['all', 'active', 'attention', 'completion_requested', 'overdue', 'inactive'], true)) {
            $statusFilter = 'all';
        }

        $monitoringData = $this->contractService->buildMonitoringData(
            $supplier,
            $search,
            $statusFilter
        );

        $page = max(1, (int) $request->input('page', 1));
        $perPage = 10;
        $filteredContracts = $monitoringData['contracts'];
        $total = $filteredContracts->count();
        $paginatedContracts = new LengthAwarePaginator(
            $filteredContracts->forPage($page, $perPage)->values(),
            $total,
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return view('supplier.contract-monitoring.index', [
            'supplier' => $supplier,
            'contracts' => $paginatedContracts,
            'allContractsCount' => $monitoringData['all_contracts_count'],
            'kpis' => $monitoringData['kpis'],
            'counts' => $monitoringData['counts'],
            'alerts' => $monitoringData['alerts'],
            'search' => $search,
            'statusFilter' => $statusFilter,
        ]);
    }

    /**
     * Halaman detail kontrak kemitraan komprehensif.
     */
    public function show(string $partnership): View|RedirectResponse
    {
        $supplier = Auth::user()?->supplierProfile;

        if (! $supplier) {
            return redirect()->route('register.supplier')
                ->with('error', 'Silakan daftarkan profil Pemasok terlebih dahulu.');
        }

        $contractModel = $this->findSupplierContractOrFail($partnership);

        $umkmPartnerships = Partnership::with([
            'umkm.latestReliabilityScore',
            'deliverySchedules.supplierProduct.commodity',
            'orders.items.supplierProduct.commodity',
            'orders.review',
            'orders.payments',
            'orders.shipmentConfirmations',
            'evaluations',
        ])
            ->where('supplier_id', $supplier->id)
            ->where('umkm_id', $contractModel->umkm_id)
            ->whereRaw("LOWER(COALESCE(status, '')) NOT IN ('pending', 'menunggu', 'dalam_review', 'rejected', 'ditolak', 'cancelled', 'dibatalkan')")
            ->latest()
            ->get();

        $contract = $this->contractService->mapUmkmPartnershipsToContractItem($umkmPartnerships);

        return view('supplier.contract-monitoring.show', compact('contract', 'contractModel', 'supplier'));
    }

    /**
     * Simpan evaluasi periodik kontrak ke tabel partnership_evaluations.
     */
    public function storeEvaluation(Request $request, string $partnership): RedirectResponse
    {
        $contract = $this->findSupplierContractOrFail($partnership);

        $validated = $request->validate([
            'evaluation_period' => ['required', 'string', 'max:100'],
            'target_volume' => ['required', 'numeric', 'min:0.01', 'max:10000000'],
            'realized_volume' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'discrepancy_notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'evaluation_period.required' => 'Periode evaluasi wajib diisi.',
            'target_volume.required' => 'Target volume wajib diisi.',
            'target_volume.min' => 'Target volume harus lebih besar dari 0.',
            'realized_volume.required' => 'Realisasi volume wajib diisi.',
            'realized_volume.min' => 'Realisasi volume tidak boleh kurang dari 0.',
        ]);

        $targetVolume = (float) $validated['target_volume'];
        $realizedVolume = (float) $validated['realized_volume'];
        $fulfillmentRate = min(999.99, round(($realizedVolume / $targetVolume) * 100, 2));
        $notes = trim((string) ($validated['discrepancy_notes'] ?? ''));

        DB::transaction(function () use ($contract, $validated, $targetVolume, $realizedVolume, $fulfillmentRate, $notes): void {
            PartnershipEvaluation::create([
                'partnership_id' => $contract->id,
                'evaluation_period' => trim($validated['evaluation_period']),
                'target_volume' => $targetVolume,
                'realized_volume' => $realizedVolume,
                'fulfillment_rate_percentage' => $fulfillmentRate,
                'discrepancy_notes' => $notes !== '' ? $notes : null,
            ]);

            if ($contract->umkm) {
                $this->reliabilityService->calculate($contract->umkm, $contract);
            }
        });

        return redirect()->route('supplier.contract-monitoring.index')
            ->with('success', "✓ Evaluasi periode {$validated['evaluation_period']} untuk kontrak {$contract->contract_code} berhasil disimpan.");
    }

    /**
     * Perpanjang tanggal berakhir dan opsional target volume kontrak kemitraan.
     */
    public function extendContract(Request $request, string $partnership): RedirectResponse
    {
        $contract = $this->findSupplierContractOrFail($partnership, ['supplier.products.commodity', 'deliverySchedules']);

        if ($contract->isTerminatedStatus()) {
            return redirect()->back()
                ->with('error', 'Kontrak yang telah dihentikan harus diaktifkan kembali sebelum diperpanjang.');
        }

        $validated = $request->validate([
            'end_date' => ['required', 'date', 'after_or_equal:today'],
            'total_contract_volume' => ['nullable', 'numeric', 'min:1', 'max:10000000'],
            'volume_per_delivery' => ['nullable', 'numeric', 'min:0.1', 'max:1000000'],
            'frequency_type' => ['nullable', 'string', 'max:100'],
        ], [
            'end_date.required' => 'Tanggal berakhir kontrak baru wajib diisi.',
            'end_date.after_or_equal' => 'Tanggal berakhir kontrak baru minimal hari ini.',
            'total_contract_volume.min' => 'Target volume kontrak minimal 1 satuan.',
        ]);

        $currentSchedule = $contract->deliverySchedules->sortByDesc('created_at')->first();
        if ($currentSchedule && $currentSchedule->end_date !== null) {
            $currentEndDate = Carbon::parse($currentSchedule->end_date)->startOfDay();
            $requestedEndDate = Carbon::parse($validated['end_date'])->startOfDay();

            if ($requestedEndDate->lte($currentEndDate)) {
                return redirect()->back()
                    ->withInput()
                    ->withErrors([
                        'end_date' => 'Tanggal berakhir kontrak baru harus lebih dari tanggal berakhir kontrak saat ini.',
                    ]);
            }
        }

        DB::transaction(function () use ($contract, $validated): void {
            $this->contractService->extendPartnershipContract(
                $contract,
                $validated['end_date'],
                isset($validated['total_contract_volume']) ? (float) $validated['total_contract_volume'] : null,
                isset($validated['volume_per_delivery']) ? (float) $validated['volume_per_delivery'] : null,
                $validated['frequency_type'] ?? null
            );
        });

        $formattedDate = Carbon::parse($validated['end_date'])->locale('id')->translatedFormat('d M Y');

        return redirect()->route('supplier.contract-monitoring.index')
            ->with('success', "✓ Masa berlaku kontrak {$contract->contract_code} berhasil diperpanjang hingga {$formattedDate}.");
    }

    /**
     * Aktifkan atau nonaktifkan fitur Auto-Order pada jadwal kontrak.
     */
    public function toggleAutoOrder(string $partnership): RedirectResponse
    {
        $contract = $this->findSupplierContractOrFail($partnership, ['deliverySchedules']);

        if (! $contract->isActiveStatus()) {
            return redirect()->back()
                ->with('error', 'Auto-Order hanya dapat diubah untuk kontrak berstatus aktif.');
        }

        $schedule = $contract->deliverySchedules->sortByDesc('created_at')->first();

        if (! $schedule) {
            return redirect()->back()
                ->with('error', 'Kontrak ini belum memiliki jadwal pengiriman rutin untuk diatur Auto-Order.');
        }

        if ($schedule->end_date !== null && Carbon::parse($schedule->end_date)->startOfDay()->lt(Carbon::today())) {
            return redirect()->back()
                ->with('error', 'Masa berlaku kontrak telah berakhir. Perpanjang kontrak terlebih dahulu untuk mengatur Auto-Order.');
        }

        $nextState = ! (bool) $schedule->is_auto_order_active;
        $schedule->update(['is_auto_order_active' => $nextState]);

        $statusText = $nextState ? 'DIAKTIFKAN' : 'DINONAKTIFKAN';

        return redirect()->route('supplier.contract-monitoring.index')
            ->with('success', "✓ Auto-Order untuk kontrak {$contract->contract_code} berhasil {$statusText}.");
    }

    /**
     * Ubah status siklus hidup kontrak (aktifkan, jeda sementara, atau ajukan pemberhentian menunggu persetujuan UMKM).
     */
    public function updateStatus(Request $request, string $partnership): RedirectResponse
    {
        $contract = $this->findSupplierContractOrFail($partnership, ['deliverySchedules', 'umkm']);

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:activate,pause,terminate'],
            'termination_reason' => ['nullable', 'string', 'max:1000'],
        ], [
            'action.required' => 'Aksi perubahan status kontrak wajib dipilih.',
            'action.in' => 'Aksi status kontrak tidak valid.',
        ]);

        $action = $validated['action'];
        $isTerminated = $contract->isTerminatedStatus();

        if ($isTerminated && $action !== 'activate') {
            return redirect()->back()
                ->with('error', 'Kontrak yang telah dihentikan / berakhir hanya dapat diaktifkan kembali.');
        }

        if ($action === 'terminate') {
            if ($contract->hasPendingCompletionRequest()) {
                $pendingMsg = $contract->isCompletionRequestedBy(Partnership::COMPLETION_BY_UMKM)
                    ? "Mitra UMKM sudah mengajukan penyelesaian untuk kontrak {$contract->contract_code}. Silakan tinjau dan setujui pengajuan tersebut."
                    : "Pengajuan pemberhentian kontrak {$contract->contract_code} sudah dikirim dan sedang menunggu persetujuan dari UMKM.";

                return redirect()->back()->with('error', $pendingMsg);
            }

            $sanitizedReason = InputSanitizer::sanitize($validated['termination_reason'] ?? '');
            $reason = $sanitizedReason !== '' ? $sanitizedReason : 'Pengajuan pemberhentian kontrak oleh pemasok.';

            $contract->update([
                'completion_status' => Partnership::COMPLETION_STATUS_PENDING,
                'completion_requested_by' => Partnership::COMPLETION_BY_SUPPLIER,
                'completion_reason' => $reason,
                'completion_requested_at' => now(),
                'completion_responded_at' => null,
                'completion_rejection_reason' => null,
            ]);

            $umkmName = $contract->umkm?->business_name ?? 'Mitra UMKM';
            $redirect = $request->input('redirect_to') === 'show'
                ? redirect()->route('supplier.contract-monitoring.show', $contract->id)
                : redirect()->route('supplier.contract-monitoring.index');

            return $redirect->with(
                'success',
                "✓ Pengajuan pemberhentian kontrak {$contract->contract_code} berhasil dikirim ke {$umkmName} dan menunggu persetujuan UMKM."
            );
        }

        $applyAllUmkm = $request->boolean('apply_to_all_umkm_contracts');

        DB::transaction(function () use ($contract, $action, $applyAllUmkm): void {
            if ($action === 'activate') {
                $targets = $applyAllUmkm
                    ? Partnership::with('deliverySchedules')
                        ->where('supplier_id', $contract->supplier_id)
                        ->where('umkm_id', $contract->umkm_id)
                        ->whereRaw("LOWER(COALESCE(status, '')) NOT IN ('pending', 'menunggu', 'dalam_review', 'rejected', 'ditolak', 'cancelled', 'dibatalkan')")
                        ->get()
                    : collect([$contract]);

                foreach ($targets as $target) {
                    $wasTerminated = $target->isTerminatedStatus();
                    $updatePayload = ['status' => Partnership::STATUS_ACTIVE];

                    if ($wasTerminated) {
                        $updatePayload = array_merge($updatePayload, [
                            'completion_status' => null,
                            'completion_requested_by' => null,
                            'completion_reason' => null,
                            'completion_requested_at' => null,
                            'completion_responded_at' => null,
                            'completion_rejection_reason' => null,
                        ]);
                    }

                    $target->update($updatePayload);

                    if ($wasTerminated) {
                        $target->deliverySchedules()->update(['is_auto_order_active' => true]);
                    }
                }
            } else {
                $contract->update(['status' => Partnership::STATUS_PAUSED]);
                $contract->deliverySchedules()->update(['is_auto_order_active' => false]);
            }
        });

        $message = $action === 'activate'
            ? ($isTerminated
                ? "✓ Kontrak {$contract->contract_code} berhasil diaktifkan kembali dan siap digunakan."
                : "✓ Kontrak {$contract->contract_code} berhasil diaktifkan kembali.")
            : "✓ Kontrak {$contract->contract_code} berhasil dijeda sementara dan Auto-Order dinonaktifkan.";

        $redirect = $request->input('redirect_to') === 'show'
            ? redirect()->route('supplier.contract-monitoring.show', $contract->id)
            : redirect()->route('supplier.contract-monitoring.index');

        return $redirect->with('success', $message);
    }

    /**
     * Setujui pengajuan penyelesaian kontrak yang dikirim oleh UMKM.
     */
    public function approveCompletion(Request $request, string $partnership): RedirectResponse
    {
        $contract = $this->findSupplierContractOrFail($partnership, ['deliverySchedules.supplierProduct.commodity', 'umkm']);

        if ($contract->isTerminatedStatus()) {
            return redirect()->back()
                ->with('error', 'Kontrak ini sudah diselesaikan atau dihentikan sebelumnya.');
        }

        if (! $contract->isCompletionRequestedBy(Partnership::COMPLETION_BY_UMKM)) {
            return redirect()->back()
                ->with('error', 'Kontrak ini tidak memiliki pengajuan penyelesaian dari UMKM yang menunggu persetujuan Anda.');
        }

        $commodityName = $contract->deliverySchedules->first()?->supplierProduct?->commodity?->name ?? 'Komoditas Kemitraan';

        DB::transaction(function () use ($contract): void {
            $contract->update([
                'status' => Partnership::STATUS_COMPLETED,
                'completion_status' => Partnership::COMPLETION_STATUS_APPROVED,
                'completion_responded_at' => now(),
                'completion_rejection_reason' => null,
            ]);

            $contract->deliverySchedules()->update(['is_auto_order_active' => false]);
        });

        $redirect = $request->input('redirect_to') === 'show'
            ? redirect()->route('supplier.contract-monitoring.show', $contract->id)
            : redirect()->route('supplier.contract-monitoring.index');

        return $redirect->with(
            'success',
            "✓ Penyelesaian kontrak {$contract->contract_code} ({$commodityName}) disetujui. Kontrak kini selesai dan Auto-Order dinonaktifkan."
        );
    }

    /**
     * Tolak pengajuan penyelesaian kontrak dari UMKM disertai alasan penolakan.
     */
    public function rejectCompletion(Request $request, string $partnership): RedirectResponse
    {
        $contract = $this->findSupplierContractOrFail($partnership, ['deliverySchedules.supplierProduct.commodity', 'umkm']);

        if ($contract->isTerminatedStatus()) {
            return redirect()->back()
                ->with('error', 'Kontrak ini sudah berakhir dan tidak dapat memproses penolakan penyelesaian.');
        }

        if (! $contract->isCompletionRequestedBy(Partnership::COMPLETION_BY_UMKM)) {
            return redirect()->back()
                ->with('error', 'Kontrak ini tidak memiliki pengajuan penyelesaian dari UMKM yang menunggu persetujuan Anda.');
        }

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:3', 'max:1000'],
        ], [
            'rejection_reason.required' => 'Alasan penolakan penyelesaian kontrak wajib diisi.',
            'rejection_reason.min' => 'Alasan penolakan minimal 3 karakter.',
            'rejection_reason.max' => 'Alasan penolakan maksimal 1000 karakter.',
        ]);

        $sanitizedReason = InputSanitizer::sanitize($validated['rejection_reason']);
        if (mb_strlen($sanitizedReason) < 3) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['rejection_reason' => 'Alasan penolakan minimal 3 karakter yang valid.']);
        }

        $commodityName = $contract->deliverySchedules->first()?->supplierProduct?->commodity?->name ?? 'Komoditas Kemitraan';

        $contract->update([
            'completion_status' => Partnership::COMPLETION_STATUS_REJECTED,
            'completion_responded_at' => now(),
            'completion_rejection_reason' => $sanitizedReason,
        ]);

        $redirect = $request->input('redirect_to') === 'show'
            ? redirect()->route('supplier.contract-monitoring.show', $contract->id)
            : redirect()->route('supplier.contract-monitoring.index');

        return $redirect->with(
            'success',
            "Pengajuan penyelesaian kontrak {$contract->contract_code} ({$commodityName}) ditolak. Kontrak tetap berjalan aktif."
        );
    }

    /**
     * Ambil kontrak kemitraan milik pemasok yang sedang login (404 jika milik pemasok lain atau belum disetujui).
     *
     * @param  array<int, string>  $relations
     */
    protected function findSupplierContractOrFail(string $partnershipId, array $relations = ['umkm']): Partnership
    {
        $supplier = Auth::user()?->supplierProfile;

        if (! $supplier) {
            abort(404);
        }

        return Partnership::with($relations)
            ->where('supplier_id', $supplier->id)
            ->whereRaw("LOWER(COALESCE(status, '')) NOT IN ('pending', 'menunggu', 'dalam_review', 'rejected', 'ditolak', 'cancelled', 'dibatalkan')")
            ->findOrFail($partnershipId);
    }
}
