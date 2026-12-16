<?php

namespace Tests\Feature;

use App\Models\Commodity;
use App\Models\Partnership;
use App\Models\PartnershipDeliverySchedule;
use App\Models\SupplierProduct;
use App\Models\SupplierProfile;
use App\Models\UmkmProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ContractAndModerationTest extends TestCase
{
    use RefreshDatabase;

    private User $umkmUser;

    private UmkmProfile $umkm;

    private User $supplierUser;

    private SupplierProfile $supplier;

    private Commodity $commodity;

    private SupplierProduct $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->umkmUser = User::create([
            'email' => 'umkm.mod@example.com',
            'password' => Hash::make('password123'),
            'role' => 'umkm',
            'status' => 'active',
        ]);

        $this->umkm = UmkmProfile::create([
            'user_id' => $this->umkmUser->id,
            'business_name' => 'Dapur Nusantara',
            'owner_name' => 'Siti Aminah',
            'phone' => '081234567890',
            'address' => 'Jl. Veteran No. 1, Malang',
        ]);

        $this->supplierUser = User::create([
            'email' => 'supplier.mod@example.com',
            'password' => Hash::make('password123'),
            'role' => 'supplier',
            'status' => 'active',
        ]);

        $this->supplier = SupplierProfile::create([
            'user_id' => $this->supplierUser->id,
            'company_name' => 'PT Pangan Makmur',
            'owner_name' => 'Pak Hendra',
            'phone' => '085712345678',
            'warehouse_address' => 'Jl. Industri No. 10',
            'max_capacity' => '10 Ton / Minggu',
            'delivery_area' => 'Malang Raya',
        ]);

        $this->commodity = Commodity::create([
            'name' => 'Daging Ayam Broiler',
            'category' => 'Daging & Unggas',
            'unit' => 'kg',
            'government_ref_price' => 35000,
        ]);

        $this->product = SupplierProduct::create([
            'supplier_id' => $this->supplier->id,
            'commodity_id' => $this->commodity->id,
            'price' => 34000,
            'stock_capacity' => '1000',
            'stock_status' => 'Tersedia',
        ]);
    }

    private function createPendingPartnershipWithSchedule(int $minutesAgo): Partnership
    {
        $partnership = Partnership::create([
            'umkm_id' => $this->umkm->id,
            'supplier_id' => $this->supplier->id,
            'status' => 'pending',
            'submission_details' => 'Catatan awal',
        ]);

        Partnership::where('id', $partnership->id)->update([
            'created_at' => now()->subMinutes($minutesAgo),
        ]);
        $partnership->refresh();

        PartnershipDeliverySchedule::create([
            'partnership_id' => $partnership->id,
            'supplier_product_id' => $this->product->id,
            'volume_per_delivery' => 50,
            'total_contract_volume' => 400,
            'unit' => 'kg',
            'frequency_type' => '2x Seminggu',
            'delivery_days' => ['Senin', 'Kamis'],
            'delivery_time' => '05:30:00',
            'start_date' => now()->addDay()->toDateString(),
            'is_auto_order_active' => true,
        ]);

        return $partnership;
    }

    // UT-MOD-01: Pengajuan berusia < 30 menit dinyatakan dapat diedit
    public function test_partnership_is_editable_within_thirty_minutes_of_creation(): void
    {
        $this->travelTo('2026-11-03 10:00:00');
        $partnership = $this->createPendingPartnershipWithSchedule(15);

        $this->assertTrue($partnership->isEditableWithinWindow());

        $response = $this->actingAs($this->umkmUser)
            ->put(route('umkm.katalog.permintaan.update', $partnership->id), [
                'volume_per_delivery' => 80,
                'submission_details' => 'Diubah dalam batas aman 15 menit.',
            ]);

        $response->assertRedirect(route('umkm.katalog.index', ['tab' => 'riwayat-permintaan']));
        $this->assertSame('Diubah dalam batas aman 15 menit.', $partnership->fresh()->submission_details);
    }

    // UT-MOD-02: Pengajuan tepat berusia 30 menit masih valid diedit
    public function test_partnership_is_editable_at_exact_thirty_minutes(): void
    {
        $this->travelTo('2026-11-03 10:00:00');
        $partnership = $this->createPendingPartnershipWithSchedule(30);

        $this->assertTrue($partnership->isEditableWithinWindow());

        $response = $this->actingAs($this->umkmUser)
            ->put(route('umkm.katalog.permintaan.update', $partnership->id), [
                'volume_per_delivery' => 90,
                'submission_details' => 'Diubah tepat di menit ke-30.',
            ]);

        $response->assertRedirect(route('umkm.katalog.index', ['tab' => 'riwayat-permintaan']));
        $this->assertSame('Diubah tepat di menit ke-30.', $partnership->fresh()->submission_details);
    }

    // UT-MOD-03: Pengajuan berusia > 30 menit terkunci (tidak dapat diedit/batal)
    public function test_partnership_is_locked_after_thirty_minutes_elapsed(): void
    {
        $this->travelTo('2026-11-03 10:00:00');
        $partnership = $this->createPendingPartnershipWithSchedule(31);

        $this->assertFalse($partnership->isEditableWithinWindow());

        $editResponse = $this->actingAs($this->umkmUser)
            ->put(route('umkm.katalog.permintaan.update', $partnership->id), [
                'volume_per_delivery' => 200,
            ]);
        $editResponse->assertSessionHas('error');

        $cancelResponse = $this->actingAs($this->umkmUser)
            ->post(route('umkm.katalog.permintaan.batal', $partnership->id));
        $cancelResponse->assertSessionHas('error');

        $this->assertSame('pending', $partnership->fresh()->status);
        $this->assertSame('Catatan awal', $partnership->fresh()->submission_details);
    }

    // UT-MOD-04: Pengajuan yang sudah disetujui tidak dapat diedit
    public function test_approved_partnership_is_not_editable_even_under_thirty_minutes(): void
    {
        $this->travelTo('2026-11-03 10:00:00');
        $partnership = $this->createPendingPartnershipWithSchedule(5);
        $partnership->update(['status' => Partnership::STATUS_ACTIVE]);

        $this->assertFalse($partnership->isEditableWithinWindow());

        $response = $this->actingAs($this->umkmUser)
            ->put(route('umkm.katalog.permintaan.update', $partnership->id), [
                'volume_per_delivery' => 150,
            ]);

        $response->assertSessionHas('error');
        $this->assertSame('Catatan awal', $partnership->fresh()->submission_details);
    }

    // UT-MOD-05: Tanggal akhir baru > tanggal akhir lama dinyatakan valid
    public function test_contract_can_extend_when_new_end_date_is_after_current(): void
    {
        $this->travelTo('2026-11-03 09:00:00');

        $partnership = Partnership::create([
            'umkm_id' => $this->umkm->id,
            'supplier_id' => $this->supplier->id,
            'status' => Partnership::STATUS_ACTIVE,
        ]);

        $schedule = PartnershipDeliverySchedule::create([
            'partnership_id' => $partnership->id,
            'supplier_product_id' => $this->product->id,
            'volume_per_delivery' => 40,
            'total_contract_volume' => 320,
            'unit' => 'kg',
            'frequency_type' => 'weekly',
            'start_date' => '2026-10-01',
            'end_date' => '2026-11-30',
            'is_auto_order_active' => true,
        ]);

        $response = $this->actingAs($this->supplierUser)->patch(
            route('supplier.contract-monitoring.extend', $partnership->id),
            [
                'end_date' => '2027-02-28',
                'total_contract_volume' => 640,
            ]
        );

        $response->assertRedirect(route('supplier.contract-monitoring.index'));
        $response->assertSessionHas('success');
        $this->assertSame('2027-02-28', $schedule->fresh()->end_date->toDateString());
    }

    // UT-MOD-06: Tanggal akhir baru <= tanggal akhir lama ditolak
    public function test_contract_cannot_extend_when_new_end_date_is_earlier(): void
    {
        $this->travelTo('2026-11-03 09:00:00');

        $partnership = Partnership::create([
            'umkm_id' => $this->umkm->id,
            'supplier_id' => $this->supplier->id,
            'status' => Partnership::STATUS_ACTIVE,
        ]);

        $schedule = PartnershipDeliverySchedule::create([
            'partnership_id' => $partnership->id,
            'supplier_product_id' => $this->product->id,
            'volume_per_delivery' => 40,
            'total_contract_volume' => 320,
            'unit' => 'kg',
            'frequency_type' => 'weekly',
            'start_date' => '2026-10-01',
            'end_date' => '2026-12-31',
        ]);

        $earlierResponse = $this->actingAs($this->supplierUser)->patch(
            route('supplier.contract-monitoring.extend', $partnership->id),
            ['end_date' => '2026-11-15']
        );
        $earlierResponse->assertSessionHasErrors(['end_date']);

        $sameDateResponse = $this->actingAs($this->supplierUser)->patch(
            route('supplier.contract-monitoring.extend', $partnership->id),
            ['end_date' => '2026-12-31']
        );
        $sameDateResponse->assertSessionHasErrors(['end_date']);

        $this->assertSame('2026-12-31', $schedule->fresh()->end_date->toDateString());
    }

    // UT-MOD-07: Transisi active -> paused -> active berjalan valid
    public function test_contract_status_machine_allows_pause_and_resume(): void
    {
        $partnership = Partnership::create([
            'umkm_id' => $this->umkm->id,
            'supplier_id' => $this->supplier->id,
            'status' => Partnership::STATUS_ACTIVE,
        ]);

        $this->actingAs($this->supplierUser)
            ->patch(route('supplier.contract-monitoring.status.update', $partnership->id), ['action' => 'pause'])
            ->assertRedirect(route('supplier.contract-monitoring.index'));

        $this->assertSame(Partnership::STATUS_PAUSED, $partnership->fresh()->status);

        $this->actingAs($this->supplierUser)
            ->patch(route('supplier.contract-monitoring.status.update', $partnership->id), ['action' => 'activate'])
            ->assertRedirect(route('supplier.contract-monitoring.index'));

        $this->assertSame(Partnership::STATUS_ACTIVE, $partnership->fresh()->status);
    }

    // UT-MOD-08: Kontrak terminated menolak pause dan dapat diaktifkan kembali
    public function test_terminated_contract_rejects_resume_and_pause(): void
    {
        $partnership = Partnership::create([
            'umkm_id' => $this->umkm->id,
            'supplier_id' => $this->supplier->id,
            'status' => Partnership::STATUS_TERMINATED,
        ]);

        $pauseResponse = $this->actingAs($this->supplierUser)
            ->patch(route('supplier.contract-monitoring.status.update', $partnership->id), ['action' => 'pause']);
        $pauseResponse->assertSessionHas('error');
        $this->assertSame(Partnership::STATUS_TERMINATED, $partnership->fresh()->status);

        $resumeResponse = $this->actingAs($this->supplierUser)
            ->patch(route('supplier.contract-monitoring.status.update', $partnership->id), ['action' => 'activate']);
        $resumeResponse->assertRedirect(route('supplier.contract-monitoring.index'));
        $resumeResponse->assertSessionHas('success');
        $this->assertSame(Partnership::STATUS_ACTIVE, $partnership->fresh()->status);
    }

    // UT-MOD-09: Relasi Eloquent model kontrak mengembalikan entitas terkait
    public function test_contract_belongs_to_umkm_supplier_and_commodity(): void
    {
        $partnership = Partnership::create([
            'umkm_id' => $this->umkm->id,
            'supplier_id' => $this->supplier->id,
            'status' => Partnership::STATUS_ACTIVE,
        ]);

        $schedule = PartnershipDeliverySchedule::create([
            'partnership_id' => $partnership->id,
            'supplier_product_id' => $this->product->id,
            'volume_per_delivery' => 50,
            'unit' => 'kg',
            'frequency_type' => 'weekly',
        ]);

        $this->assertTrue($partnership->umkm->is($this->umkm));
        $this->assertTrue($partnership->supplier->is($this->supplier));
        $this->assertTrue($schedule->supplierProduct->commodity->is($this->commodity));
    }

    // UT-MOD-10: Struktur syarat mutu ter-cast dan tervalidasi dengan benar
    public function test_quality_terms_attribute_casts_and_validates_fields(): void
    {
        $partnership = new Partnership([
            'submission_details' => '[Ketentuan Mutu: Garansi Segar & Bebas Busuk | Kemasan Higienis | Tiba Sebelum 06:00] Potong karkas menjadi 8 bagian.',
        ]);

        $this->assertIsArray($partnership->quality_terms);
        $this->assertSame([
            'Garansi Segar & Bebas Busuk',
            'Kemasan Higienis',
            'Tiba Sebelum 06:00',
        ], $partnership->quality_terms);
        $this->assertSame('Potong karkas menjadi 8 bagian.', $partnership->clean_notes);

        $invalidResponse = $this->actingAs($this->umkmUser)
            ->post(route('umkm.katalog.ajukan'), [
                'supplier_product_id' => $this->product->id,
                'supplier_id' => $this->supplier->id,
                'unit' => 'kg',
                'volume' => 0,
            ]);
        $invalidResponse->assertSessionHasErrors(['volume']);
    }

    // UT-MOD-11: Auto-order hanya aktif jika status kontrak active
    public function test_auto_order_can_only_be_active_on_active_contract(): void
    {
        $this->travelTo('2026-11-03 09:00:00');

        $pausedPartnership = Partnership::create([
            'umkm_id' => $this->umkm->id,
            'supplier_id' => $this->supplier->id,
            'status' => Partnership::STATUS_PAUSED,
        ]);

        $pausedSchedule = PartnershipDeliverySchedule::create([
            'partnership_id' => $pausedPartnership->id,
            'supplier_product_id' => $this->product->id,
            'volume_per_delivery' => 30,
            'unit' => 'kg',
            'frequency_type' => 'weekly',
            'is_auto_order_active' => false,
            'end_date' => '2026-12-31',
        ]);

        $pausedResponse = $this->actingAs($this->supplierUser)
            ->patch(route('supplier.contract-monitoring.toggle-auto-order', $pausedPartnership->id));

        $pausedResponse->assertSessionHas('error');
        $this->assertFalse($pausedSchedule->fresh()->is_auto_order_active);

        // Aktifkan kontrak lalu aktifkan auto-order
        $pausedPartnership->update(['status' => Partnership::STATUS_ACTIVE]);

        $activeResponse = $this->actingAs($this->supplierUser)
            ->patch(route('supplier.contract-monitoring.toggle-auto-order', $pausedPartnership->id));

        $activeResponse->assertRedirect(route('supplier.contract-monitoring.index'));
        $this->assertTrue($pausedSchedule->fresh()->is_auto_order_active);
    }

    // UT-MOD-12: Perhitungan sisa hari kontrak akurat sesuai tanggal
    public function test_contract_remaining_days_calculates_accurately(): void
    {
        $this->travelTo('2026-11-03 09:00:00');

        $partnership = Partnership::create([
            'umkm_id' => $this->umkm->id,
            'supplier_id' => $this->supplier->id,
            'status' => Partnership::STATUS_ACTIVE,
        ]);

        $schedule = PartnershipDeliverySchedule::create([
            'partnership_id' => $partnership->id,
            'supplier_product_id' => $this->product->id,
            'volume_per_delivery' => 30,
            'unit' => 'kg',
            'frequency_type' => 'weekly',
            'start_date' => '2026-10-01',
            'end_date' => '2026-11-18',
        ]);

        $this->assertSame(15, $schedule->remaining_days);

        $schedule->update(['end_date' => '2026-10-30']);
        $this->assertSame(-4, $schedule->fresh()->remaining_days);
    }

    // UT-MOD-13: Nomor kode kontrak dihasilkan unik per kontrak
    public function test_contract_number_generation_is_unique(): void
    {
        $codes = [];

        for ($i = 0; $i < 10; $i++) {
            $contract = Partnership::create([
                'umkm_id' => $this->umkm->id,
                'supplier_id' => $this->supplier->id,
                'status' => Partnership::STATUS_ACTIVE,
            ]);

            $this->assertMatchesRegularExpression('/^CTR-[A-Z0-9]{8}$/', $contract->contract_code);
            $codes[] = $contract->contract_code;
        }

        $this->assertCount(10, array_unique($codes));
    }

    // UT-MOD-14: Query scope active() hanya mengambil kontrak aktif
    public function test_active_contract_scope_filters_only_active_records(): void
    {
        $activeContract = Partnership::create([
            'umkm_id' => $this->umkm->id,
            'supplier_id' => $this->supplier->id,
            'status' => Partnership::STATUS_ACTIVE,
        ]);

        Partnership::create([
            'umkm_id' => $this->umkm->id,
            'supplier_id' => $this->supplier->id,
            'status' => Partnership::STATUS_PAUSED,
        ]);

        Partnership::create([
            'umkm_id' => $this->umkm->id,
            'supplier_id' => $this->supplier->id,
            'status' => Partnership::STATUS_TERMINATED,
        ]);

        Partnership::create([
            'umkm_id' => $this->umkm->id,
            'supplier_id' => $this->supplier->id,
            'status' => 'pending',
        ]);

        $results = Partnership::active()->pluck('id')->all();

        $this->assertSame([$activeContract->id], $results);
    }
}
