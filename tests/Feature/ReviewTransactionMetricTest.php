<?php

namespace Tests\Feature;

use App\Models\Commodity;
use App\Models\CommodityCategory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReview;
use App\Models\Partnership;
use App\Models\Payment;
use App\Models\SupplierProduct;
use App\Models\SupplierProfile;
use App\Models\UmkmProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ReviewTransactionMetricTest extends TestCase
{
    use RefreshDatabase;

    private User $umkmUser;

    private UmkmProfile $umkmProfile;

    private User $supplierUser;

    private SupplierProfile $supplierProfile;

    private Partnership $partnership;

    private Order $completedOrder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->umkmUser = User::create([
            'email' => 'umkm.review@example.com',
            'password' => Hash::make('password123'),
            'role' => 'umkm',
            'status' => 'active',
        ]);

        $this->umkmProfile = UmkmProfile::create([
            'user_id' => $this->umkmUser->id,
            'business_name' => 'Dapur Sambal Istimewa',
            'owner_name' => 'Siti Aisyah',
            'phone' => '081234567890',
            'address' => 'Jl. Kawi No. 25, Malang',
        ]);

        $this->supplierUser = User::create([
            'email' => 'supplier.metric@example.com',
            'password' => Hash::make('password123'),
            'role' => 'supplier',
            'status' => 'active',
        ]);

        $category = CommodityCategory::create(['name' => 'Daging & Unggas']);

        $this->supplierProfile = SupplierProfile::create([
            'user_id' => $this->supplierUser->id,
            'commodity_id' => $category->id,
            'company_name' => 'CV Unggas Sejahtera',
            'owner_name' => 'H. Bambang',
            'phone' => '085712345678',
            'warehouse_address' => 'Jl. Peternakan Sejahtera No. 10',
            'max_capacity' => '8 Ton / Minggu',
            'delivery_area' => 'Malang Raya',
        ]);

        $commodity = Commodity::create([
            'name' => 'Daging Ayam Broiler Segar',
            'category' => 'Daging & Unggas',
            'unit' => 'kg',
            'government_ref_price' => 35000,
        ]);

        $product = SupplierProduct::create([
            'supplier_id' => $this->supplierProfile->id,
            'commodity_id' => $commodity->id,
            'price' => 32000,
            'stock_capacity' => 2000,
            'stock_status' => 'Tersedia',
            'delivery_area' => 'Malang',
            'unit' => 'kg',
        ]);

        $this->partnership = Partnership::create([
            'umkm_id' => $this->umkmProfile->id,
            'supplier_id' => $this->supplierProfile->id,
            'submission_details' => 'Kontrak Ayam Segar',
            'status' => 'active',
        ]);

        $this->completedOrder = Order::create([
            'partnership_id' => $this->partnership->id,
            'order_date' => now()->toDateString(),
            'delivery_date' => now()->toDateString(),
            'total_amount' => 1600000,
            'order_status' => Order::STATUS_COMPLETED,
        ]);

        OrderItem::create([
            'order_id' => $this->completedOrder->id,
            'supplier_product_id' => $product->id,
            'quantity' => 50,
            'quantity_delivered' => 50,
            'quantity_remaining' => 0,
            'unit_price' => 32000,
            'subtotal' => 1600000,
            'fulfillment_item_status' => 'fulfilled',
        ]);

        Payment::create([
            'order_id' => $this->completedOrder->id,
            'shipment_batch' => 1,
            'invoice_number' => 'INV-METRIC-001',
            'amount' => 1600000,
            'payment_status' => 'PAID',
        ]);
    }

    // UMKM buka tab rating dan ulasan di katalog
    public function test_umkm_can_view_rating_tab_in_katalog(): void
    {
        $this->actingAs($this->umkmUser);

        $response = $this->get('/umkm/katalog?tab=pemesanan&subtab=rating');

        $response->assertStatus(200);
        $response->assertViewIs('umkm.katalog.index');
    }

    // UMKM kirim rating bintang dan testimoni untuk order selesai
    public function test_umkm_can_store_order_review(): void
    {
        $this->actingAs($this->umkmUser);

        $response = $this->postJson("/umkm/pemesanan/{$this->completedOrder->id}/ulasan", [
            'rating' => 5,
            'review' => 'Kualitas karkas ayam broiler sangat segar dan tiba tepat sebelum jam persiapan masak.',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
        ]);

        $this->assertDatabaseHas('order_reviews', [
            'order_id' => $this->completedOrder->id,
            'umkm_id' => $this->umkmProfile->id,
            'supplier_id' => $this->supplierProfile->id,
            'rating' => 5,
            'review' => 'Kualitas karkas ayam broiler sangat segar dan tiba tepat sebelum jam persiapan masak.',
        ]);
    }

    // Update ulasan yang sudah pernah dibuat
    public function test_umkm_can_update_existing_order_review(): void
    {
        $this->actingAs($this->umkmUser);

        OrderReview::create([
            'order_id' => $this->completedOrder->id,
            'umkm_id' => $this->umkmProfile->id,
            'supplier_id' => $this->supplierProfile->id,
            'rating' => 4,
            'review' => 'Pengiriman tepat waktu.',
        ]);

        $response = $this->postJson("/umkm/pemesanan/{$this->completedOrder->id}/ulasan", [
            'rating' => 5,
            'review' => 'Setelah dicek kembali, seluruh kualitas daging grade A sempurna!',
        ]);

        $response->assertStatus(200);

        $this->assertDatabaseHas('order_reviews', [
            'order_id' => $this->completedOrder->id,
            'rating' => 5,
            'review' => 'Setelah dicek kembali, seluruh kualitas daging grade A sempurna!',
        ]);

        $this->assertEquals(1, OrderReview::where('order_id', $this->completedOrder->id)->count());
    }

    // Validasi nilai rating minimal 1 dan maksimal 5
    public function test_order_review_requires_valid_data(): void
    {
        $this->actingAs($this->umkmUser);

        $responseInvalidRating = $this->postJson("/umkm/pemesanan/{$this->completedOrder->id}/ulasan", [
            'rating' => 6,
            'review' => 'Rating tidak boleh lebih dari 5.',
        ]);
        $responseInvalidRating->assertStatus(422);
        $responseInvalidRating->assertJsonValidationErrors(['rating']);

        $responseEmpty = $this->postJson("/umkm/pemesanan/{$this->completedOrder->id}/ulasan", [
            'rating' => 0,
            'review' => '',
        ]);
        $responseEmpty->assertStatus(422);
        $responseEmpty->assertJsonValidationErrors(['rating', 'review']);
    }

    // Guest diarahkan ke login saat akses riwayat transaksi
    public function test_guest_is_redirected_when_accessing_riwayat_transaksi(): void
    {
        $response = $this->get('/supplier/riwayat-transaksi');

        $response->assertRedirect(route('login'));
    }

    // Pemasok buka riwayat transaksi pengadaan
    public function test_authenticated_supplier_can_access_riwayat_transaksi_page(): void
    {
        $this->actingAs($this->supplierUser);

        $response = $this->get('/supplier/riwayat-transaksi');

        $response->assertStatus(200);
        $response->assertViewIs('supplier.riwayat-transaksi.index');
        $response->assertViewHasAll([
            'transactions',
            'totalUangDidapat',
            'totalBelumDibayar',
            'countLunas',
            'countBelumDibayar',
        ]);
    }

    // Filter status transaksi paid dan unpaid
    public function test_supplier_can_filter_riwayat_transaksi_by_status(): void
    {
        $this->actingAs($this->supplierUser);

        $responsePaid = $this->get('/supplier/riwayat-transaksi?status=paid');
        $responsePaid->assertStatus(200);

        $responseUnpaid = $this->get('/supplier/riwayat-transaksi?status=unpaid');
        $responseUnpaid->assertStatus(200);
    }

    // Guest diredirect ke login jika buka dashboard pemasok
    public function test_guest_is_redirected_to_login_when_accessing_supplier_dashboard(): void
    {
        $response = $this->get('/supplier/dashboard');

        $response->assertRedirect(route('login'));
    }

    // Pemasok melihat ringkasan performa omset dan fulfillment rate
    public function test_authenticated_supplier_can_access_dashboard_and_view_metrics(): void
    {
        $this->actingAs($this->supplierUser);

        $response = $this->get('/supplier/dashboard');

        $response->assertStatus(200);
        $response->assertViewIs('supplier.dashboard.index');
        $response->assertViewHasAll([
            'totalOmset',
            'growthPercentage',
            'activeOrdersCount',
            'fulfillmentRate',
            'totalStokTerjual',
            'topCommodityName',
            'monthsTrend',
            'transactions',
        ]);
    }

    public function test_pending_review_count_decreases_when_umkm_rates_an_order(): void
    {
        $this->actingAs($this->umkmUser);

        // Buat order kedua yang juga sudah selesai lunas
        $order2 = Order::create([
            'partnership_id' => $this->partnership->id,
            'order_status' => 'completed',
            'order_date' => now()->toDateString(),
            'delivery_date' => now()->toDateString(),
            'total_amount' => 150000,
        ]);

        Payment::create([
            'order_id' => $order2->id,
            'shipment_batch' => 1,
            'invoice_number' => 'INV-TEST-002',
            'amount' => 150000,
            'payment_status' => 'PAID',
        ]);

        // Awalnya ada 2 pesanan yang belum diberi rating
        $response1 = $this->get(route('umkm.katalog.index', ['tab' => 'pemesanan', 'subtab' => 'rating']));
        $response1->assertOk();
        $this->assertEquals(2, $response1->viewData('pendingReviewCount'));
        $this->assertCount(2, $response1->viewData('reviewOrders'));

        // Beri ulasan untuk order pertama
        $postResponse = $this->postJson(route('umkm.pemesanan.ulasan', $this->completedOrder->id), [
            'rating' => 5,
            'review' => 'Kualitas ayam broiler sangat segar dan sesuai standar dapur!',
        ]);
        $postResponse->assertOk()->assertJson(['success' => true]);

        // Setelah order pertama diulas, pendingReviewCount harus berkurang menjadi 1
        $response2 = $this->get(route('umkm.katalog.index', ['tab' => 'pemesanan', 'subtab' => 'rating']));
        $response2->assertOk();
        $this->assertEquals(1, $response2->viewData('pendingReviewCount'));
        $this->assertCount(2, $response2->viewData('reviewOrders'));

        // Beri ulasan untuk order kedua
        $postResponse2 = $this->postJson(route('umkm.pemesanan.ulasan', $order2->id), [
            'rating' => 4,
            'review' => 'Pengiriman tepat waktu dan kemasan rapi.',
        ]);
        $postResponse2->assertOk()->assertJson(['success' => true]);

        // Setelah semua diulas, pendingReviewCount harus berkurang menjadi 0
        $response3 = $this->get(route('umkm.katalog.index', ['tab' => 'pemesanan', 'subtab' => 'rating']));
        $response3->assertOk();
        $this->assertEquals(0, $response3->viewData('pendingReviewCount'));
    }

    // UT-REV-05: Ulasan ditolak jika status order belum SELESAI
    public function test_review_cannot_be_submitted_for_order_not_yet_completed(): void
    {
        $this->actingAs($this->umkmUser);

        $shippedOrder = Order::create([
            'partnership_id' => $this->partnership->id,
            'order_date' => now()->toDateString(),
            'delivery_date' => now()->toDateString(),
            'total_amount' => 500000,
            'order_status' => Order::STATUS_SHIPPED,
        ]);

        $response = $this->postJson("/umkm/pemesanan/{$shippedOrder->id}/ulasan", [
            'rating' => 5,
            'review' => 'Mencoba memberi ulasan sebelum pesanan selesai.',
        ]);

        $response->assertStatus(422)->assertJson([
            'success' => false,
        ]);

        $this->assertDatabaseMissing('order_reviews', [
            'order_id' => $shippedOrder->id,
        ]);
    }

    // UT-REV-06: UMKM lain ditolak mengubah ulasan milik UMKM lain
    public function test_umkm_cannot_edit_review_owned_by_another_umkm(): void
    {
        OrderReview::create([
            'order_id' => $this->completedOrder->id,
            'umkm_id' => $this->umkmProfile->id,
            'supplier_id' => $this->supplierProfile->id,
            'rating' => 5,
            'review' => 'Kualitas sangat baik dan tepat waktu.',
        ]);

        $otherUmkmUser = User::create([
            'email' => 'umkm.other.review@example.com',
            'password' => Hash::make('password123'),
            'role' => 'umkm',
            'status' => 'active',
        ]);

        UmkmProfile::create([
            'user_id' => $otherUmkmUser->id,
            'business_name' => 'Warung Pihak Lain',
            'owner_name' => 'Rudi',
            'phone' => '081234567999',
            'address' => 'Jl. Semeru No. 11',
        ]);

        $this->actingAs($otherUmkmUser);

        $response = $this->postJson("/umkm/pemesanan/{$this->completedOrder->id}/ulasan", [
            'rating' => 1,
            'review' => 'Ulasan diubah oleh pihak yang tidak berhak.',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseHas('order_reviews', [
            'order_id' => $this->completedOrder->id,
            'rating' => 5,
            'review' => 'Kualitas sangat baik dan tepat waktu.',
        ]);
    }

    // UT-TRX-04: Riwayat transaksi pemasok hanya memuat data miliknya sendiri
    public function test_supplier_transaction_history_only_returns_own_records(): void
    {
        $otherSupplierUser = User::create([
            'email' => 'supplier.other.trx@example.com',
            'password' => Hash::make('password123'),
            'role' => 'supplier',
            'status' => 'active',
        ]);

        $otherSupplier = SupplierProfile::create([
            'user_id' => $otherSupplierUser->id,
            'company_name' => 'CV Pemasok Lain',
            'owner_name' => 'Pak Anton',
            'phone' => '085700001111',
            'warehouse_address' => 'Jl. Industri No. 99',
            'max_capacity' => '5 Ton / Minggu',
            'delivery_area' => 'Surabaya',
        ]);

        $otherPartnership = Partnership::create([
            'umkm_id' => $this->umkmProfile->id,
            'supplier_id' => $otherSupplier->id,
            'submission_details' => 'Kontrak Pemasok Lain',
            'status' => 'active',
        ]);

        $otherOrder = Order::create([
            'partnership_id' => $otherPartnership->id,
            'order_date' => now()->toDateString(),
            'delivery_date' => now()->toDateString(),
            'total_amount' => 9500000,
            'order_status' => Order::STATUS_COMPLETED,
        ]);

        Payment::create([
            'order_id' => $otherOrder->id,
            'shipment_batch' => 1,
            'invoice_number' => 'INV-OTHER-SUPPLIER-999',
            'amount' => 9500000,
            'payment_status' => 'PAID',
        ]);

        $this->actingAs($this->supplierUser);

        $response = $this->get('/supplier/riwayat-transaksi');

        $response->assertOk();
        $transactions = $response->viewData('transactions');
        $invoiceNumbers = collect($transactions->items())->pluck('invoice_number')->all();

        $this->assertContains('INV-METRIC-001', $invoiceNumbers);
        $this->assertNotContains('INV-OTHER-SUPPLIER-999', $invoiceNumbers);
        $this->assertEquals(1600000.0, $response->viewData('totalUangDidapat'));
        $this->assertSame(1, $response->viewData('totalCount'));
    }

    // UT-DSH-02: Perhitungan total pendapatan & pesanan aktif sesuai data DB
    public function test_supplier_dashboard_metrics_match_database_aggregations(): void
    {
        Order::create([
            'partnership_id' => $this->partnership->id,
            'order_date' => now()->toDateString(),
            'delivery_date' => now()->toDateString(),
            'total_amount' => 400000,
            'order_status' => Order::STATUS_PENDING,
        ]);

        Order::create([
            'partnership_id' => $this->partnership->id,
            'order_date' => now()->toDateString(),
            'delivery_date' => now()->toDateString(),
            'total_amount' => 500000,
            'order_status' => Order::STATUS_SHIPPED,
        ]);

        Order::create([
            'partnership_id' => $this->partnership->id,
            'order_date' => now()->toDateString(),
            'delivery_date' => now()->toDateString(),
            'total_amount' => 999000,
            'order_status' => Order::STATUS_CANCELLED,
        ]);

        // Order milik pemasok lain tidak boleh terhitung
        $otherSupplierUser = User::create([
            'email' => 'supplier.other.dsh@example.com',
            'password' => Hash::make('password123'),
            'role' => 'supplier',
            'status' => 'active',
        ]);

        $otherSupplier = SupplierProfile::create([
            'user_id' => $otherSupplierUser->id,
            'company_name' => 'CV Pemasok Lain DSH',
            'owner_name' => 'Pak Budi',
            'phone' => '085700002222',
            'warehouse_address' => 'Jl. Logistik No. 88',
            'max_capacity' => '5 Ton / Minggu',
            'delivery_area' => 'Malang',
        ]);

        $otherPartnership = Partnership::create([
            'umkm_id' => $this->umkmProfile->id,
            'supplier_id' => $otherSupplier->id,
            'submission_details' => 'Kontrak Pemasok Lain',
            'status' => 'active',
        ]);

        Order::create([
            'partnership_id' => $otherPartnership->id,
            'order_date' => now()->toDateString(),
            'delivery_date' => now()->toDateString(),
            'total_amount' => 8880000,
            'order_status' => Order::STATUS_COMPLETED,
        ]);

        $this->actingAs($this->supplierUser);

        $response = $this->get('/supplier/dashboard');

        $response->assertOk();
        $this->assertEquals(2100000.0, $response->viewData('totalOmset'));
        $this->assertSame(2, $response->viewData('activeOrdersCount'));
        $this->assertEquals(25.0, $response->viewData('fulfillmentRate'));
    }
}
