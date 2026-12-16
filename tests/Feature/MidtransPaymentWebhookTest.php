<?php

namespace Tests\Feature;

use App\Models\Commodity;
use App\Models\CommodityCategory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Partnership;
use App\Models\Payment;
use App\Models\SupplierProduct;
use App\Models\SupplierProfile;
use App\Models\UmkmProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MidtransPaymentWebhookTest extends TestCase
{
    use RefreshDatabase;

    private User $umkmUser;

    private UmkmProfile $umkmProfile;

    private User $supplierUser;

    private SupplierProfile $supplierProfile;

    private Partnership $partnership;

    private Order $order;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->umkmUser = User::create([
            'email' => 'umkm.midtrans@example.com',
            'password' => Hash::make('password123'),
            'role' => 'umkm',
            'status' => 'active',
        ]);

        $this->umkmProfile = UmkmProfile::create([
            'user_id' => $this->umkmUser->id,
            'business_name' => 'Dapur Kuliner Mantap',
            'owner_name' => 'Budi Santoso',
            'phone' => '081234567890',
            'address' => 'Jl. Ijen No. 10, Malang',
        ]);

        $this->supplierUser = User::create([
            'email' => 'supplier.midtrans@example.com',
            'password' => Hash::make('password123'),
            'role' => 'supplier',
            'status' => 'active',
        ]);

        $category = CommodityCategory::create(['name' => 'Daging & Unggas']);

        $this->supplierProfile = SupplierProfile::create([
            'user_id' => $this->supplierUser->id,
            'commodity_id' => $category->id,
            'company_name' => 'Kelompok Tani Poultry',
            'owner_name' => 'Pak Joko',
            'phone' => '085712345678',
            'warehouse_address' => 'Jl. Peternakan 1',
            'max_capacity' => '5 Ton / Minggu',
            'delivery_area' => 'Malang',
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
            'price' => 30000,
            'stock_capacity' => 1000,
            'stock_status' => 'Tersedia',
            'delivery_area' => 'Malang',
            'unit' => 'kg',
        ]);

        $this->partnership = Partnership::create([
            'umkm_id' => $this->umkmProfile->id,
            'supplier_id' => $this->supplierProfile->id,
            'submission_details' => 'Kontrak Daging Ayam',
            'status' => 'active',
        ]);

        $this->order = Order::create([
            'partnership_id' => $this->partnership->id,
            'order_date' => now()->toDateString(),
            'delivery_date' => now()->toDateString(),
            'total_amount' => 1500000,
            'order_status' => Order::STATUS_SHIPPED,
        ]);

        OrderItem::create([
            'order_id' => $this->order->id,
            'supplier_product_id' => $product->id,
            'quantity' => 50,
            'quantity_delivered' => 50,
            'quantity_remaining' => 0,
            'unit_price' => 30000,
            'subtotal' => 1500000,
            'fulfillment_item_status' => 'fulfilled',
        ]);

        $this->payment = Payment::create([
            'order_id' => $this->order->id,
            'shipment_batch' => 1,
            'invoice_number' => 'INV-TEST-MIDTRANS-001',
            'midtrans_transaction_id' => 'INV-TEST-MIDTRANS-001',
            'amount' => 1500000,
            'payment_status' => 'UNPAID',
        ]);
    }

    // Webhook callback ditolak 403 jika signature SHA-512 tidak valid
    public function test_webhook_rejects_invalid_signature(): void
    {
        config(['midtrans.server_key' => 'secret_server_key_testing']);

        $response = $this->postJson('/midtrans/notification', [
            'order_id' => 'INV-TEST-MIDTRANS-001',
            'status_code' => '200',
            'gross_amount' => '1500000.00',
            'signature_key' => 'signature_palsu_yang_tidak_valid_1234567890abcdef',
            'transaction_status' => 'settlement',
        ]);

        $response->assertStatus(403);
        $response->assertJson([
            'success' => false,
        ]);

        $this->payment->refresh();
        $this->assertEquals('UNPAID', $this->payment->payment_status);
    }

    // Callback settlement berhasil update status invoice menjadi PAID
    public function test_webhook_successfully_updates_payment_to_paid_on_settlement(): void
    {
        $serverKey = 'secret_server_key_testing';
        config(['midtrans.server_key' => $serverKey]);

        $orderId = 'INV-TEST-MIDTRANS-001';
        $statusCode = '200';
        $grossAmount = '1500000.00';
        $validSignature = hash('sha512', $orderId.$statusCode.$grossAmount.$serverKey);

        $response = $this->postJson('/midtrans/notification', [
            'order_id' => $orderId,
            'status_code' => $statusCode,
            'gross_amount' => $grossAmount,
            'signature_key' => $validSignature,
            'transaction_status' => 'settlement',
            'payment_type' => 'bank_transfer',
            'transaction_id' => 'TRX-MIDTRANS-99999',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
        ]);

        $this->payment->refresh();
        $this->assertEquals('PAID', $this->payment->payment_status);
        $this->assertNotNull($this->payment->paid_at);
    }

    // Request snap token menggunakan mock jika server key belum diatur
    public function test_snap_token_endpoint_indicates_mock_when_server_key_is_empty(): void
    {
        config(['midtrans.server_key' => '']);

        $this->actingAs($this->umkmUser);

        $response = $this->postJson("/umkm/pemesanan/pembayaran/{$this->payment->id}/snap-token");

        $response->assertStatus(200);
        $response->assertJson([
            'is_mock' => true,
        ]);
    }

    // UT-PAY-04: Webhook settlement ganda tidak memproses ulang status/saldo
    public function test_duplicate_midtrans_settlement_webhook_is_idempotent(): void
    {
        $serverKey = 'secret_server_key_testing';
        config(['midtrans.server_key' => $serverKey]);

        $orderId = 'INV-TEST-MIDTRANS-001';
        $statusCode = '200';
        $grossAmount = '1500000.00';
        $validSignature = hash('sha512', $orderId.$statusCode.$grossAmount.$serverKey);

        $payload = [
            'order_id' => $orderId,
            'status_code' => $statusCode,
            'gross_amount' => $grossAmount,
            'signature_key' => $validSignature,
            'transaction_status' => 'settlement',
            'payment_type' => 'bank_transfer',
            'transaction_id' => 'TRX-MIDTRANS-IDEMP-01',
        ];

        $initialTime = Carbon::create(2026, 11, 3, 12, 0, 0);
        Carbon::setTestNow($initialTime);

        try {
            $firstResponse = $this->postJson('/midtrans/notification', $payload);
            $firstResponse->assertStatus(200)->assertJson([
                'success' => true,
                'data' => ['payment_status' => 'PAID'],
            ]);

            $this->payment->refresh();
            $firstPaidAt = $this->payment->paid_at;
            $firstTxTime = $this->payment->transaction_time;

            Carbon::setTestNow($initialTime->copy()->addMinutes(10));

            $duplicateResponse = $this->postJson('/midtrans/notification', array_merge($payload, [
                'payment_type' => 'qris',
                'transaction_id' => 'TRX-MIDTRANS-DUPLICATE',
            ]));

            $duplicateResponse->assertStatus(200)->assertJson([
                'success' => true,
                'data' => [
                    'status' => 'already_paid',
                    'payment_status' => 'PAID',
                    'idempotent' => true,
                ],
            ]);

            $this->payment->refresh();
            $this->assertTrue($this->payment->paid_at->equalTo($firstPaidAt));
            $this->assertTrue($this->payment->transaction_time->equalTo($firstTxTime));
            $this->assertSame('Midtrans (bank_transfer)', $this->payment->payment_method);
            $this->assertSame(1, Payment::where('order_id', $this->order->id)->where('payment_status', 'PAID')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    // UT-PAY-05: Callback expire mengubah status pembayaran dan mengembalikan stok
    public function test_midtrans_expire_webhook_marks_payment_expired_and_restores_stock(): void
    {
        $serverKey = 'secret_server_key_testing';
        config(['midtrans.server_key' => $serverKey]);

        $product = $this->order->items()->first()->supplierProduct;
        $product->update(['stock_capacity' => '950']);

        $orderId = 'INV-TEST-MIDTRANS-001';
        $statusCode = '202';
        $grossAmount = '1500000.00';
        $validSignature = hash('sha512', $orderId.$statusCode.$grossAmount.$serverKey);

        $response = $this->postJson('/midtrans/notification', [
            'order_id' => $orderId,
            'status_code' => $statusCode,
            'gross_amount' => $grossAmount,
            'signature_key' => $validSignature,
            'transaction_status' => 'expire',
            'payment_type' => 'bank_transfer',
            'transaction_id' => 'TRX-MIDTRANS-EXPIRE-01',
        ]);

        $response->assertStatus(200)->assertJson([
            'success' => true,
            'data' => ['payment_status' => 'EXPIRED'],
        ]);

        $this->assertSame('EXPIRED', $this->payment->fresh()->payment_status);
        $this->assertSame('1000', $product->fresh()->stock_capacity);
    }

    // UT-PAY-06: Nominal pembayaran yang dimanipulasi ditolak oleh handler
    public function test_midtrans_webhook_rejects_mismatched_gross_amount(): void
    {
        $serverKey = 'secret_server_key_testing';
        config(['midtrans.server_key' => $serverKey]);

        $orderId = 'INV-TEST-MIDTRANS-001';
        $statusCode = '200';
        $manipulatedGrossAmount = '1000.00';
        $validSignatureForManipulatedAmount = hash('sha512', $orderId.$statusCode.$manipulatedGrossAmount.$serverKey);

        $response = $this->postJson('/midtrans/notification', [
            'order_id' => $orderId,
            'status_code' => $statusCode,
            'gross_amount' => $manipulatedGrossAmount,
            'signature_key' => $validSignatureForManipulatedAmount,
            'transaction_status' => 'settlement',
            'payment_type' => 'bank_transfer',
        ]);

        $response->assertStatus(400)->assertJson([
            'success' => false,
        ]);

        $this->assertSame('UNPAID', $this->payment->fresh()->payment_status);
    }
}
