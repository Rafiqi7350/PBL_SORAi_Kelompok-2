<?php

namespace Tests\Feature;

use App\Models\Commodity;
use App\Models\CommodityCategory;
use App\Models\CommodityUnit;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Partnership;
use App\Models\Payment;
use App\Models\SupplierProduct;
use App\Models\SupplierProfile;
use App\Models\UmkmProfile;
use App\Models\User;
use App\Services\TransactionExportService;
use App\Support\CurrencyFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MasterDataAndExportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $supplierUser;

    private SupplierProfile $supplier;

    private UmkmProfile $umkm;

    private Partnership $partnership;

    private Commodity $commodity;

    private SupplierProduct $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'email' => 'admin.mst@sorai.id',
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'status' => 'active',
        ]);

        $this->supplierUser = User::create([
            'email' => 'supplier.mst@example.com',
            'password' => Hash::make('password123'),
            'role' => 'supplier',
            'status' => 'active',
        ]);

        $this->supplier = SupplierProfile::create([
            'user_id' => $this->supplierUser->id,
            'company_name' => 'PT Pangan Master Sejahtera',
            'owner_name' => 'Pak Jaya',
            'phone' => '085711112222',
            'warehouse_address' => 'Jl. Raya Gudang No. 1',
            'delivery_area' => 'Malang',
        ]);

        $umkmUser = User::create([
            'email' => 'umkm.mst@example.com',
            'password' => Hash::make('password123'),
            'role' => 'umkm',
            'status' => 'active',
        ]);

        $this->umkm = UmkmProfile::create([
            'user_id' => $umkmUser->id,
            'business_name' => 'Warung Master Kuliner',
            'owner_name' => 'Ibu Sari',
            'phone' => '081211112222',
            'address' => 'Jl. Kuliner No. 2',
        ]);

        $this->partnership = Partnership::create([
            'umkm_id' => $this->umkm->id,
            'supplier_id' => $this->supplier->id,
            'status' => Partnership::STATUS_ACTIVE,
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
            'stock_capacity' => '500',
            'stock_status' => 'Tersedia',
        ]);
    }

    // UT-MST-01: Kategori baru tersimpan dengan nama & slug valid
    public function test_category_creation_generates_clean_slug_and_name(): void
    {
        $response = $this->actingAs($this->admin)->post('/admin/categories', [
            'name' => '  Bumbu & Rempah Nusantara  ',
            'description' => 'Rempah dapur segar.',
        ]);

        $response->assertRedirect('/admin?tab=master');
        $this->assertDatabaseHas('commodity_categories', [
            'name' => 'Bumbu & Rempah Nusantara',
            'slug' => 'bumbu-rempah-nusantara',
        ]);
    }

    // UT-MST-02: Nama kategori kembar (case-insensitive) ditolak
    public function test_duplicate_category_name_is_rejected_case_insensitively(): void
    {
        CommodityCategory::create([
            'name' => 'Sayuran Segar',
            'slug' => 'sayuran-segar',
        ]);

        $response = $this->actingAs($this->admin)->post('/admin/categories', [
            'name' => 'sayuran SEGAR',
        ]);

        $response->assertSessionHasErrors(['name']);
        $this->assertSame(1, CommodityCategory::count());
    }

    // UT-MST-03: Kategori yang masih punya komoditas aktif tidak bisa dihapus
    public function test_category_with_active_commodities_cannot_be_deleted(): void
    {
        $category = CommodityCategory::create([
            'name' => 'Daging & Unggas',
            'slug' => 'daging-unggas',
        ]);

        $response = $this->actingAs($this->admin)->delete("/admin/categories/{$category->id}");

        $response->assertRedirect('/admin?tab=master');
        $response->assertSessionHas('error');
        $this->assertDatabaseHas('commodity_categories', ['id' => $category->id]);
    }

    // UT-MST-04: Kategori kosong berhasil dihapus
    public function test_category_without_commodities_can_be_safely_deleted(): void
    {
        $category = CommodityCategory::create([
            'name' => 'Kategori Kosong',
            'slug' => 'kategori-kosong',
        ]);

        $response = $this->actingAs($this->admin)->delete("/admin/categories/{$category->id}");

        $response->assertRedirect('/admin?tab=master');
        $response->assertSessionHas('success');
        $this->assertDatabaseMissing('commodity_categories', ['id' => $category->id]);
    }

    // UT-MST-05: Satuan baku wajib memiliki nama dan simbol valid
    public function test_measurement_unit_requires_name_and_symbol(): void
    {
        $invalidResponse = $this->actingAs($this->admin)->post('/admin/units', [
            'name' => '',
            'symbol' => '',
        ]);

        $invalidResponse->assertSessionHasErrors(['name', 'symbol']);
        $this->assertSame(0, CommodityUnit::count());

        $validResponse = $this->actingAs($this->admin)->post('/admin/units', [
            'name' => 'Kilogram',
            'symbol' => 'kg',
        ]);

        $validResponse->assertRedirect('/admin?tab=master');
        $this->assertDatabaseHas('commodity_units', [
            'name' => 'Kilogram',
            'symbol' => 'kg',
        ]);
    }

    // UT-MST-06: Satuan yang dipakai komoditas aktif gagal dihapus
    public function test_measurement_unit_in_use_cannot_be_deleted(): void
    {
        $unit = CommodityUnit::create([
            'name' => 'Kilogram',
            'symbol' => 'kg',
        ]);

        $response = $this->actingAs($this->admin)->delete("/admin/units/{$unit->id}");

        $response->assertRedirect('/admin?tab=master');
        $response->assertSessionHas('error');
        $this->assertDatabaseHas('commodity_units', ['id' => $unit->id]);
    }

    // UT-MST-07: Subtotal item dihitung akurat (qty * harga satuan)
    public function test_order_item_subtotal_equals_quantity_times_unit_price(): void
    {
        $order = Order::create([
            'partnership_id' => $this->partnership->id,
            'order_date' => '2026-11-03',
            'delivery_date' => '2026-11-04',
            'total_amount' => 442500,
            'order_status' => Order::STATUS_PENDING,
        ]);

        $item = OrderItem::create([
            'order_id' => $order->id,
            'supplier_product_id' => $this->product->id,
            'quantity' => 12.5,
            'unit_price' => 35400,
            'subtotal' => OrderItem::computeSubtotal(12.5, 35400),
        ]);

        $this->assertSame(442500.0, OrderItem::computeSubtotal(12.5, 35400));
        $this->assertSame(442500.0, $item->calculated_subtotal);
        $this->assertSame('442500.00', (string) $item->subtotal);
    }

    // UT-MST-08: Format mata uang Rupiah konsisten tanpa artefak floating-point
    public function test_currency_formatting_formats_rupiah_consistently(): void
    {
        $this->assertSame('Rp 1.500.000', CurrencyFormatter::formatRupiah(1500000));
        $this->assertSame('Rp 0', CurrencyFormatter::formatRupiah(0));
        $this->assertSame('Rp 30.000', CurrencyFormatter::formatRupiah((0.1 + 0.2) * 100000));
        $this->assertSame('Rp 250.000', CurrencyFormatter::formatRupiah('250000.00'));
    }

    // UT-MST-09: Ekspor data transaksi kosong tetap menghasilkan struktur valid
    public function test_transaction_export_handles_empty_dataset_gracefully(): void
    {
        $dataset = app(TransactionExportService::class)->buildExportDataset($this->supplier);

        $this->assertNotEmpty($dataset['headers']);
        $this->assertSame([], $dataset['rows']);
        $this->assertSame(0, $dataset['summary']['total_count']);
        $this->assertSame(0.0, $dataset['summary']['total_amount']);
        $this->assertSame('Rp 0', $dataset['summary']['total_amount_formatted']);
        $this->assertStringContainsString('No. Invoice', $dataset['csv']);

        $this->actingAs($this->supplierUser)
            ->get(route('supplier.riwayat-transaksi.export'))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }

    // UT-MST-10: Karakter awal =/+/-/@ diamankan dari CSV formula injection
    public function test_transaction_export_escapes_formula_injection_prefixes(): void
    {
        $this->assertSame("'=CMD|' /C calc'!A0", TransactionExportService::escapeCsvFormula("=CMD|' /C calc'!A0"));
        $this->assertSame("'+SUM(A1:A2)", TransactionExportService::escapeCsvFormula('+SUM(A1:A2)'));
        $this->assertSame("'-1+1", TransactionExportService::escapeCsvFormula('-1+1'));
        $this->assertSame("'@SUM(1+1)", TransactionExportService::escapeCsvFormula('@SUM(1+1)'));

        $this->umkm->update(['business_name' => '=HYPERLINK("http://evil.test","Klik")']);

        $order = Order::create([
            'partnership_id' => $this->partnership->id,
            'order_date' => '2026-11-03',
            'delivery_date' => '2026-11-04',
            'total_amount' => 500000,
            'order_status' => Order::STATUS_COMPLETED,
        ]);

        Payment::create([
            'order_id' => $order->id,
            'shipment_batch' => 1,
            'invoice_number' => 'INV-SAFE-001',
            'amount' => 500000,
            'payment_status' => 'PAID',
            'notes' => '+123456',
            'paid_at' => '2026-11-03 10:00:00',
        ]);

        $dataset = app(TransactionExportService::class)->buildExportDataset($this->supplier);

        $this->assertSame("'=HYPERLINK(\"http://evil.test\",\"Klik\")", $dataset['rows'][0]['customer_name']);
        $this->assertSame("'+123456", $dataset['rows'][0]['notes']);
    }

    private function seedExportTransaction(string $invoice, float $amount, string $status, string $date): Payment
    {
        $order = Order::create([
            'partnership_id' => $this->partnership->id,
            'order_date' => $date,
            'delivery_date' => $date,
            'total_amount' => $amount,
            'order_status' => Order::STATUS_COMPLETED,
        ]);

        return Payment::create([
            'order_id' => $order->id,
            'shipment_batch' => 1,
            'invoice_number' => $invoice,
            'amount' => $amount,
            'payment_status' => $status,
            'transaction_time' => $date.' 09:00:00',
            'paid_at' => $status === 'PAID' ? $date.' 10:00:00' : null,
        ]);
    }

    // UT-MST-11: Data ekspor terfilter akurat sesuai rentang tanggal
    public function test_transaction_export_filters_records_by_date_range(): void
    {
        $this->seedExportTransaction('INV-OCT-01', 100000, 'PAID', '2026-10-15');
        $this->seedExportTransaction('INV-NOV-01', 250000, 'PAID', '2026-11-02');
        $this->seedExportTransaction('INV-NOV-02', 350000, 'UNPAID', '2026-11-05');
        $this->seedExportTransaction('INV-DEC-01', 500000, 'PAID', '2026-12-01');

        $dataset = app(TransactionExportService::class)->buildExportDataset(
            $this->supplier,
            '2026-11-01',
            '2026-11-30',
            'all'
        );

        $invoices = collect($dataset['rows'])->pluck('invoice_number')->all();
        sort($invoices);

        $this->assertSame(['INV-NOV-01', 'INV-NOV-02'], $invoices);
    }

    // UT-MST-12: Data ekspor terfilter akurat berdasarkan status transaksi
    public function test_transaction_export_filters_records_by_status(): void
    {
        $this->seedExportTransaction('INV-PAID-01', 400000, 'PAID', '2026-11-02');
        $this->seedExportTransaction('INV-UNPAID-01', 200000, 'UNPAID', '2026-11-03');
        $this->seedExportTransaction('INV-PAID-02', 600000, 'PAID', '2026-11-04');

        $service = app(TransactionExportService::class);

        $paidOnly = $service->buildExportDataset($this->supplier, null, null, 'paid');
        $paidInvoices = collect($paidOnly['rows'])->pluck('invoice_number')->all();
        sort($paidInvoices);
        $this->assertSame(['INV-PAID-01', 'INV-PAID-02'], $paidInvoices);

        $unpaidOnly = $service->buildExportDataset($this->supplier, null, null, 'unpaid');
        $unpaidInvoices = collect($unpaidOnly['rows'])->pluck('invoice_number')->all();
        $this->assertSame(['INV-UNPAID-01'], $unpaidInvoices);
    }

    // UT-MST-13: Ringkasan total nominal sesuai dengan baris terfilter
    public function test_transaction_export_summary_matches_filtered_rows(): void
    {
        $this->seedExportTransaction('INV-SUM-01', 150000, 'PAID', '2026-11-01');
        $this->seedExportTransaction('INV-SUM-02', 250000, 'PAID', '2026-11-02');
        $this->seedExportTransaction('INV-SUM-03', 400000, 'UNPAID', '2026-11-03');
        $this->seedExportTransaction('INV-OUT-04', 900000, 'PAID', '2026-12-01');

        $dataset = app(TransactionExportService::class)->buildExportDataset(
            $this->supplier,
            '2026-11-01',
            '2026-11-30',
            'paid'
        );

        $this->assertSame(2, $dataset['summary']['total_count']);
        $this->assertSame(400000.0, $dataset['summary']['total_amount']);
        $this->assertSame(400000.0, $dataset['summary']['total_paid_amount']);
        $this->assertSame(0.0, $dataset['summary']['total_unpaid_amount']);
        $this->assertSame('Rp 400.000', $dataset['summary']['total_amount_formatted']);
    }
}

