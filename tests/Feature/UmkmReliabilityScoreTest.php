<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Partnership;
use App\Models\PartnershipEvaluation;
use App\Models\Payment;
use App\Models\SupplierProfile;
use App\Models\UmkmProfile;
use App\Models\UmkmReliabilityScore;
use App\Models\User;
use App\Services\Reliability\UmkmReliabilityScoreService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UmkmReliabilityScoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_umkm_without_enough_orders_receives_unrated_grade(): void
    {
        $user = User::factory()->create(['role' => 'umkm', 'status' => 'active']);
        $umkm = UmkmProfile::create([
            'user_id' => $user->id,
            'business_name' => 'Katering Ibu Sejahtera',
            'owner_name' => 'Ibu Siti',
            'phone' => '081234567891',
            'address' => 'Jl. Merbabu No. 10',
        ]);

        $service = app(UmkmReliabilityScoreService::class);
        $score = $service->calculate($umkm);

        $this->assertEquals(UmkmReliabilityScore::GRADE_UNRATED, $score->grade);
        $this->assertTrue($score->metrics_breakdown['is_cold_start']);
        $this->assertEquals(0, $score->getRecommendedTopDays());
        $this->assertDatabaseHas('umkm_reliability_scores', [
            'umkm_id' => $umkm->id,
            'grade' => UmkmReliabilityScore::GRADE_UNRATED,
        ]);
    }

    public function test_umkm_with_on_time_payments_receives_high_grade_and_top_recommendation(): void
    {
        $supplierUser = User::factory()->create(['role' => 'supplier', 'status' => 'active']);
        $supplier = SupplierProfile::create([
            'user_id' => $supplierUser->id,
            'company_name' => 'PT Agrikultur Nusantara',
            'owner_name' => 'Bambang Sudiro',
            'phone' => '081299887766',
            'warehouse_address' => 'Gudang Sentral No. 12',
        ]);

        $umkmUser = User::factory()->create(['role' => 'umkm', 'status' => 'active']);
        $umkm = UmkmProfile::create([
            'user_id' => $umkmUser->id,
            'business_name' => 'Restoran Rasa Jaya',
            'owner_name' => 'Budi Santoso',
            'phone' => '081234567892',
            'address' => 'Jl. Semeru No. 5',
        ]);

        $partnership = Partnership::create([
            'umkm_id' => $umkm->id,
            'supplier_id' => $supplier->id,
            'status' => 'active',
        ]);

        // Buat 5 pesanan dengan pembayaran lunas tepat waktu
        for ($i = 0; $i < 5; $i++) {
            $order = Order::create([
                'partnership_id' => $partnership->id,
                'order_date' => now()->subMonths(3)->addDays($i * 10),
                'delivery_date' => now()->subMonths(3)->addDays($i * 10 + 2),
                'total_amount' => 15000000,
                'order_status' => Order::STATUS_COMPLETED,
            ]);

            Payment::create([
                'order_id' => $order->id,
                'amount' => 15000000,
                'payment_status' => 'PAID',
                'transaction_time' => now()->subMonths(3)->addDays($i * 10),
                'due_date' => now()->subMonths(2)->addDays($i * 10),
                'paid_at' => now()->subMonths(2)->addDays($i * 10 - 2), // 2 hari sebelum jatuh tempo
            ]);
        }

        $service = app(UmkmReliabilityScoreService::class);
        $score = $service->calculate($umkm, $partnership);

        $this->assertGreaterThanOrEqual(70.0, (float) $score->final_score);
        $this->assertContains($score->grade, [UmkmReliabilityScore::GRADE_A, UmkmReliabilityScore::GRADE_B]);
        $this->assertTrue($score->isEligibleForTop());
        $this->assertGreaterThanOrEqual(14, $score->getRecommendedTopDays());
    }

    public function test_hard_cap_penalty_applies_when_severe_payment_default_exists(): void
    {
        $supplierUser = User::factory()->create(['role' => 'supplier', 'status' => 'active']);
        $supplier = SupplierProfile::create([
            'user_id' => $supplierUser->id,
            'company_name' => 'CV Sumber Makmur',
            'owner_name' => 'Bambang Sudiro',
            'phone' => '081299887711',
            'warehouse_address' => 'Gudang Sentral No. 12',
        ]);

        $umkmUser = User::factory()->create(['role' => 'umkm', 'status' => 'active']);
        $umkm = UmkmProfile::create([
            'user_id' => $umkmUser->id,
            'business_name' => 'Warung Nasi Berkah',
            'owner_name' => 'Pak Joko',
            'phone' => '081234567893',
            'address' => 'Jl. Bromo No. 12',
        ]);

        $partnership = Partnership::create([
            'umkm_id' => $umkm->id,
            'supplier_id' => $supplier->id,
            'status' => 'active',
        ]);

        // Buat 3 pesanan
        for ($i = 0; $i < 3; $i++) {
            Order::create([
                'partnership_id' => $partnership->id,
                'order_date' => now()->subDays(90 - ($i * 10)),
                'delivery_date' => now()->subDays(90 - ($i * 10) - 2),
                'total_amount' => 5000000,
                'order_status' => Order::STATUS_COMPLETED,
            ]);
        }

        $orders = Order::where('partnership_id', $partnership->id)->get();

        // 1 tagihan menunggak 60 hari belum lunas (severe default)
        Payment::create([
            'order_id' => $orders->first()->id,
            'amount' => 5000000,
            'payment_status' => 'pending',
            'transaction_time' => now()->subDays(90),
            'due_date' => Carbon::now()->subDays(60),
            'paid_at' => null,
        ]);

        $service = app(UmkmReliabilityScoreService::class);
        $score = $service->calculate($umkm, $partnership);

        // Nilai harus terkunci maksimal 49.0
        $this->assertLessThanOrEqual(49.0, (float) $score->final_score);
        $this->assertContains($score->grade, [UmkmReliabilityScore::GRADE_D, UmkmReliabilityScore::GRADE_F]);
        $this->assertEquals(0, $score->getRecommendedTopDays());
    }

    public function test_supplier_can_fetch_privacy_safe_reliability_score_json(): void
    {
        $supplierUser = User::factory()->create(['role' => 'supplier', 'status' => 'active']);
        $supplier = SupplierProfile::create([
            'user_id' => $supplierUser->id,
            'company_name' => 'PT Pangan Mandiri',
            'owner_name' => 'Bambang Sudiro',
            'phone' => '081299887722',
            'warehouse_address' => 'Gudang Sentral No. 12',
        ]);

        $umkmUser = User::factory()->create(['role' => 'umkm', 'status' => 'active']);
        $umkm = UmkmProfile::create([
            'user_id' => $umkmUser->id,
            'business_name' => 'Bakso Sedap Malam',
            'owner_name' => 'Mas Hendra',
            'phone' => '081234567894',
            'address' => 'Jl. Kawi No. 2',
        ]);

        $response = $this->actingAs($supplierUser)
            ->getJson(route('supplier.umkm.reliability-score', $umkm->id));

        $response->assertOk();
        $response->assertJsonStructure([
            'status',
            'data' => [
                'umkm_id',
                'business_name',
                'final_score',
                'grade',
                'scores' => [
                    'payment_discipline',
                    'order_consistency',
                    'tenure_history',
                ],
                'recommendations',
                'privacy_notice',
            ],
        ]);
        $response->assertJsonPath('data.business_name', 'Bakso Sedap Malam');
    }

    public function test_supplier_can_update_credit_terms_for_partnership(): void
    {
        $supplierUser = User::factory()->create(['role' => 'supplier', 'status' => 'active']);
        $supplier = SupplierProfile::create([
            'user_id' => $supplierUser->id,
            'company_name' => 'PT Pangan Mandiri Berkah',
            'owner_name' => 'Bambang Sudiro',
            'phone' => '081299887733',
            'warehouse_address' => 'Gudang Sentral No. 12',
        ]);

        $umkmUser = User::factory()->create(['role' => 'umkm', 'status' => 'active']);
        $umkm = UmkmProfile::create([
            'user_id' => $umkmUser->id,
            'business_name' => 'Dapur Bunda',
            'owner_name' => 'Bunda Ani',
            'phone' => '081234567895',
            'address' => 'Jl. Ijen No. 10',
        ]);

        $partnership = Partnership::create([
            'umkm_id' => $umkm->id,
            'supplier_id' => $supplier->id,
            'status' => 'active',
            'term_of_payment_days' => 0,
            'credit_limit' => 0.00,
        ]);

        $response = $this->actingAs($supplierUser)
            ->patch(route('supplier.partnerships.update-credit-terms', $partnership->id), [
                'term_of_payment_days' => 30,
                'credit_limit' => 50000000,
            ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('partnerships', [
            'id' => $partnership->id,
            'term_of_payment_days' => 30,
            'credit_limit' => 50000000.00,
        ]);
    }

    public function test_supplier_can_render_pengajuan_masuk_with_reliability_score(): void
    {
        $supplierUser = User::factory()->create(['role' => 'supplier', 'status' => 'active']);
        $supplier = SupplierProfile::create([
            'user_id' => $supplierUser->id,
            'company_name' => 'PT Pangan Mandiri Makmur',
            'owner_name' => 'Bambang Sudiro',
            'phone' => '081299887744',
            'warehouse_address' => 'Gudang Sentral No. 12',
        ]);

        $umkmUser = User::factory()->create(['role' => 'umkm', 'status' => 'active']);
        $umkm = UmkmProfile::create([
            'user_id' => $umkmUser->id,
            'business_name' => 'Kantin Kampus',
            'owner_name' => 'Bu Darmi',
            'phone' => '081234567896',
            'address' => 'Jl. Veteran No. 1',
        ]);

        $partnership = Partnership::create([
            'umkm_id' => $umkm->id,
            'supplier_id' => $supplier->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($supplierUser)->get(route('supplier.pengajuan-masuk.index'));

        $response->assertOk();
        $response->assertSee('KANTIN KAMPUS');
        $response->assertSee('Skor Keandalan Mitra');
        $response->assertSee('GRADE');
    }

    /**
     * Helper to build an isolated supplier-UMKM partnership context for reliability tests.
     *
     * @return array{supplierUser: User, supplier: SupplierProfile, umkmUser: User, umkm: UmkmProfile, partnership: Partnership}
     */
    private function createReliabilityContext(string $suffix): array
    {
        $supplierUser = User::factory()->create(['role' => 'supplier', 'status' => 'active']);
        $supplier = SupplierProfile::create([
            'user_id' => $supplierUser->id,
            'company_name' => 'PT Mitra Pangan '.$suffix,
            'owner_name' => 'Pemilik '.$suffix,
            'phone' => '08120000'.substr(md5($suffix), 0, 4),
            'warehouse_address' => 'Gudang '.$suffix,
        ]);

        $umkmUser = User::factory()->create(['role' => 'umkm', 'status' => 'active']);
        $umkm = UmkmProfile::create([
            'user_id' => $umkmUser->id,
            'business_name' => 'Usaha Kuliner '.$suffix,
            'owner_name' => 'Pengusaha '.$suffix,
            'phone' => '08130000'.substr(md5($suffix), 0, 4),
            'address' => 'Jl. Kuliner '.$suffix,
        ]);

        $partnership = Partnership::create([
            'umkm_id' => $umkm->id,
            'supplier_id' => $supplier->id,
            'status' => 'active',
        ]);

        return compact('supplierUser', 'supplier', 'umkmUser', 'umkm', 'partnership');
    }

    // UT-REL-01: 0 transaksi menghasilkan status Unrated
    public function test_umkm_with_zero_transactions_returns_unrated(): void
    {
        $ctx = $this->createReliabilityContext('rel01');

        $score = app(UmkmReliabilityScoreService::class)->calculate($ctx['umkm'], $ctx['partnership']);

        $this->assertSame(UmkmReliabilityScore::GRADE_UNRATED, $score->grade);
        $this->assertTrue($score->metrics_breakdown['is_cold_start']);
        $this->assertSame(0, $score->metrics_breakdown['total_orders']);
    }

    // UT-REL-02: 2 transaksi (batas bawah <3) tetap berstatus Unrated
    public function test_umkm_with_two_transactions_remains_unrated(): void
    {
        $ctx = $this->createReliabilityContext('rel02');

        for ($i = 0; $i < 2; $i++) {
            $order = Order::create([
                'partnership_id' => $ctx['partnership']->id,
                'order_date' => now()->subDays(20 - $i),
                'delivery_date' => now()->subDays(19 - $i),
                'total_amount' => 1000000,
                'order_status' => Order::STATUS_COMPLETED,
            ]);

            Payment::create([
                'order_id' => $order->id,
                'amount' => 1000000,
                'payment_status' => 'PAID',
                'due_date' => now()->subDays(10 - $i),
                'paid_at' => now()->subDays(12 - $i),
            ]);
        }

        $score = app(UmkmReliabilityScoreService::class)->calculate($ctx['umkm'], $ctx['partnership']);

        $this->assertSame(UmkmReliabilityScore::GRADE_UNRATED, $score->grade);
        $this->assertTrue($score->metrics_breakdown['is_cold_start']);
        $this->assertSame(2, $score->metrics_breakdown['total_orders']);
    }

    // UT-REL-03: 3 transaksi tepat waktu menghasilkan skor Rated
    public function test_umkm_with_three_on_time_transactions_becomes_rated(): void
    {
        $ctx = $this->createReliabilityContext('rel03');

        for ($i = 0; $i < 3; $i++) {
            $order = Order::create([
                'partnership_id' => $ctx['partnership']->id,
                'order_date' => now()->subDays(30 - $i * 5),
                'delivery_date' => now()->subDays(28 - $i * 5),
                'total_amount' => 2000000,
                'order_status' => Order::STATUS_COMPLETED,
            ]);

            Payment::create([
                'order_id' => $order->id,
                'amount' => 2000000,
                'payment_status' => 'PAID',
                'due_date' => now()->subDays(15 - $i * 5),
                'paid_at' => now()->subDays(17 - $i * 5),
            ]);
        }

        $score = app(UmkmReliabilityScoreService::class)->calculate($ctx['umkm'], $ctx['partnership']);

        $this->assertNotSame(UmkmReliabilityScore::GRADE_UNRATED, $score->grade);
        $this->assertFalse($score->metrics_breakdown['is_cold_start']);
        $this->assertSame(3, $score->metrics_breakdown['total_orders']);
    }

    // UT-REL-04: Pembayaran tepat waktu konsisten menghasilkan skor 100
    public function test_all_on_time_payments_yield_maximum_reliability_score(): void
    {
        $ctx = $this->createReliabilityContext('rel04');
        $ctx['umkm']->forceFill(['created_at' => now()->subMonths(24)])->save();

        for ($i = 0; $i < 4; $i++) {
            $order = Order::create([
                'partnership_id' => $ctx['partnership']->id,
                'order_date' => now()->subMonths(4)->addDays($i * 15),
                'delivery_date' => now()->subMonths(4)->addDays($i * 15 + 1),
                'total_amount' => 30000000,
                'order_status' => Order::STATUS_COMPLETED,
            ]);

            Payment::create([
                'order_id' => $order->id,
                'amount' => 30000000,
                'payment_status' => 'PAID',
                'due_date' => now()->subMonths(3)->addDays($i * 15),
                'paid_at' => now()->subMonths(3)->addDays($i * 15 - 1),
            ]);
        }

        $score = app(UmkmReliabilityScoreService::class)->calculate($ctx['umkm'], $ctx['partnership']);

        $this->assertSame(100.0, (float) $score->payment_discipline_score);
        $this->assertSame(100.0, (float) $score->metrics_breakdown['payment']['otpr']);
        $this->assertSame(0.0, (float) $score->metrics_breakdown['payment']['avg_dpd']);
        $this->assertSame(UmkmReliabilityScore::GRADE_A, $score->grade);
    }

    // UT-REL-05: Keterlambatan pembayaran menurunkan skor keandalan proporsional
    public function test_late_payment_reduces_umkm_reliability_score(): void
    {
        $onTimeCtx = $this->createReliabilityContext('rel05_ontime');
        $lateCtx = $this->createReliabilityContext('rel05_late');

        for ($i = 0; $i < 3; $i++) {
            $onTimeOrder = Order::create([
                'partnership_id' => $onTimeCtx['partnership']->id,
                'order_date' => now()->subDays(40 - $i * 5),
                'delivery_date' => now()->subDays(39 - $i * 5),
                'total_amount' => 5000000,
                'order_status' => Order::STATUS_COMPLETED,
            ]);

            Payment::create([
                'order_id' => $onTimeOrder->id,
                'amount' => 5000000,
                'payment_status' => 'PAID',
                'due_date' => now()->subDays(30 - $i * 5),
                'paid_at' => now()->subDays(31 - $i * 5),
            ]);

            $lateOrder = Order::create([
                'partnership_id' => $lateCtx['partnership']->id,
                'order_date' => now()->subDays(40 - $i * 5),
                'delivery_date' => now()->subDays(39 - $i * 5),
                'total_amount' => 5000000,
                'order_status' => Order::STATUS_COMPLETED,
            ]);

            Payment::create([
                'order_id' => $lateOrder->id,
                'amount' => 5000000,
                'payment_status' => 'PAID',
                'due_date' => now()->subDays(30 - $i * 5),
                'paid_at' => now()->subDays(15 - $i * 5), // Terlambat 15 hari
            ]);
        }

        $service = app(UmkmReliabilityScoreService::class);
        $onTimeScore = $service->calculate($onTimeCtx['umkm'], $onTimeCtx['partnership']);
        $lateScore = $service->calculate($lateCtx['umkm'], $lateCtx['partnership']);

        $this->assertLessThan((float) $onTimeScore->payment_discipline_score, (float) $lateScore->payment_discipline_score);
        $this->assertLessThan((float) $onTimeScore->final_score, (float) $lateScore->final_score);
        $this->assertGreaterThan(0.0, (float) $lateScore->metrics_breakdown['payment']['avg_dpd']);
    }

    // UT-REL-06: Pembatalan pesanan sepihak memberikan penalti skor
    public function test_cancelled_orders_apply_penalty_to_reliability_score(): void
    {
        $cleanCtx = $this->createReliabilityContext('rel06_clean');
        $cancelledCtx = $this->createReliabilityContext('rel06_cancel');

        for ($i = 0; $i < 3; $i++) {
            Order::create([
                'partnership_id' => $cleanCtx['partnership']->id,
                'order_date' => now()->subDays(20 - $i),
                'delivery_date' => now()->subDays(19 - $i),
                'total_amount' => 2000000,
                'order_status' => Order::STATUS_COMPLETED,
            ]);

            Order::create([
                'partnership_id' => $cancelledCtx['partnership']->id,
                'order_date' => now()->subDays(20 - $i),
                'delivery_date' => now()->subDays(19 - $i),
                'total_amount' => 2000000,
                'order_status' => $i < 2 ? Order::STATUS_CANCELLED : Order::STATUS_COMPLETED,
            ]);
        }

        $service = app(UmkmReliabilityScoreService::class);
        $cleanScore = $service->calculate($cleanCtx['umkm'], $cleanCtx['partnership']);
        $cancelledScore = $service->calculate($cancelledCtx['umkm'], $cancelledCtx['partnership']);

        $this->assertLessThan((float) $cleanScore->order_consistency_score, (float) $cancelledScore->order_consistency_score);
        $this->assertLessThan((float) $cleanScore->final_score, (float) $cancelledScore->final_score);
        $this->assertGreaterThan(0.0, (float) $cancelledScore->metrics_breakdown['order']['cancellation_rate']);
    }

    // UT-REL-07: Skor terendah dibatasi minimal 0 (tidak negatif)
    public function test_reliability_score_never_drops_below_zero(): void
    {
        $ctx = $this->createReliabilityContext('rel07');

        PartnershipEvaluation::create([
            'partnership_id' => $ctx['partnership']->id,
            'evaluation_period' => '2026-10',
            'target_volume' => 1000,
            'realized_volume' => 0,
            'fulfillment_rate_percentage' => 0,
        ]);

        for ($i = 0; $i < 4; $i++) {
            $order = Order::create([
                'partnership_id' => $ctx['partnership']->id,
                'order_date' => now()->subDays(120),
                'delivery_date' => now()->subDays(118),
                'total_amount' => 1000000,
                'order_status' => Order::STATUS_CANCELLED,
            ]);

            Payment::create([
                'order_id' => $order->id,
                'amount' => 1000000,
                'payment_status' => 'UNPAID',
                'due_date' => now()->subDays(90),
                'paid_at' => null,
            ]);
        }

        $score = app(UmkmReliabilityScoreService::class)->calculate($ctx['umkm'], $ctx['partnership']);

        $this->assertGreaterThanOrEqual(0.0, (float) $score->final_score);
        $this->assertGreaterThanOrEqual(0.0, (float) $score->payment_discipline_score);
        $this->assertGreaterThanOrEqual(0.0, (float) $score->order_consistency_score);
    }

    // UT-REL-08: Skor tertinggi dibatasi maksimal 100
    public function test_reliability_score_never_exceeds_hundred(): void
    {
        $ctx = $this->createReliabilityContext('rel08');
        $ctx['umkm']->forceFill(['created_at' => now()->subMonths(60)])->save();

        for ($i = 0; $i < 5; $i++) {
            $order = Order::create([
                'partnership_id' => $ctx['partnership']->id,
                'order_date' => now()->subMonths(6)->addDays($i * 10),
                'delivery_date' => now()->subMonths(6)->addDays($i * 10 + 1),
                'total_amount' => 50000000,
                'order_status' => Order::STATUS_COMPLETED,
            ]);

            Payment::create([
                'order_id' => $order->id,
                'amount' => 50000000,
                'payment_status' => 'PAID',
                'due_date' => now()->subMonths(5)->addDays($i * 10),
                'paid_at' => now()->subMonths(5)->addDays($i * 10 - 5),
            ]);
        }

        $score = app(UmkmReliabilityScoreService::class)->calculate($ctx['umkm'], $ctx['partnership']);

        $this->assertLessThanOrEqual(100.0, (float) $score->final_score);
        $this->assertLessThanOrEqual(100.0, (float) $score->payment_discipline_score);
        $this->assertLessThanOrEqual(100.0, (float) $score->order_consistency_score);
        $this->assertLessThanOrEqual(100.0, (float) $score->tenure_history_score);
    }

    // UT-REL-09: Limit kredit <= 0 ditolak saat TOP diaktifkan
    public function test_top_credit_limit_must_be_positive_when_top_enabled(): void
    {
        $ctx = $this->createReliabilityContext('rel09');

        $zeroResponse = $this->actingAs($ctx['supplierUser'])
            ->patch(route('supplier.partnerships.update-credit-terms', $ctx['partnership']->id), [
                'term_of_payment_days' => 30,
                'credit_limit' => 0,
            ]);
        $zeroResponse->assertSessionHasErrors(['credit_limit']);

        $negativeResponse = $this->actingAs($ctx['supplierUser'])
            ->patch(route('supplier.partnerships.update-credit-terms', $ctx['partnership']->id), [
                'term_of_payment_days' => 14,
                'credit_limit' => -500000,
            ]);
        $negativeResponse->assertSessionHasErrors(['credit_limit']);
    }

    // UT-REL-10: Tenor hari TOP di luar 1-90 ditolak
    public function test_top_duration_days_must_be_within_valid_range(): void
    {
        $ctx = $this->createReliabilityContext('rel10');

        $tooLowResponse = $this->actingAs($ctx['supplierUser'])
            ->patch(route('supplier.partnerships.update-credit-terms', $ctx['partnership']->id), [
                'term_of_payment_days' => -1,
                'credit_limit' => 10000000,
            ]);
        $tooLowResponse->assertSessionHasErrors(['term_of_payment_days']);

        $tooHighResponse = $this->actingAs($ctx['supplierUser'])
            ->patch(route('supplier.partnerships.update-credit-terms', $ctx['partnership']->id), [
                'term_of_payment_days' => 91,
                'credit_limit' => 10000000,
            ]);
        $tooHighResponse->assertSessionHasErrors(['term_of_payment_days']);
    }

    // UT-REL-11: Sisa limit kredit berkurang sesuai tagihan TOP belum lunas
    public function test_remaining_credit_limit_deducts_unpaid_top_orders(): void
    {
        $ctx = $this->createReliabilityContext('rel11');
        $ctx['partnership']->update([
            'term_of_payment_days' => 30,
            'credit_limit' => 50000000,
        ]);

        // Order 1: belum lunas (tagihan UNPAID Rp 12.000.000) -> mengurangi sisa limit
        $unpaidOrder = Order::create([
            'partnership_id' => $ctx['partnership']->id,
            'order_date' => now()->toDateString(),
            'delivery_date' => now()->addDays(2)->toDateString(),
            'total_amount' => 12000000,
            'order_status' => Order::STATUS_SHIPPED,
        ]);

        Payment::create([
            'order_id' => $unpaidOrder->id,
            'amount' => 12000000,
            'payment_status' => 'UNPAID',
            'due_date' => now()->addDays(30),
        ]);

        // Order 2: sudah lunas (PAID Rp 8.000.000) -> tidak mengurangi sisa limit
        $paidOrder = Order::create([
            'partnership_id' => $ctx['partnership']->id,
            'order_date' => now()->subDays(10)->toDateString(),
            'delivery_date' => now()->subDays(8)->toDateString(),
            'total_amount' => 8000000,
            'order_status' => Order::STATUS_COMPLETED,
        ]);

        Payment::create([
            'order_id' => $paidOrder->id,
            'amount' => 8000000,
            'payment_status' => 'PAID',
            'due_date' => now()->addDays(20),
            'paid_at' => now()->subDays(5),
        ]);

        // Order 3: pending belum ada tagihan Payment (Rp 3.000.000) -> mengurangi sisa limit
        Order::create([
            'partnership_id' => $ctx['partnership']->id,
            'order_date' => now()->toDateString(),
            'delivery_date' => now()->addDays(1)->toDateString(),
            'total_amount' => 3000000,
            'order_status' => Order::STATUS_PENDING,
        ]);

        // Sisa limit = 50.000.000 - (12.000.000 + 3.000.000) = 35.000.000
        $this->assertEquals(35000000.0, $ctx['partnership']->fresh()->remaining_credit_limit);
    }

    // UT-REL-15: Perhitungan skor hanya mempertimbangkan transaksi dengan pemasok terkait
    public function test_reliability_calculation_isolates_orders_per_supplier(): void
    {
        $ctxA = $this->createReliabilityContext('rel15_a');

        $supplierBUser = User::factory()->create(['role' => 'supplier', 'status' => 'active']);
        $supplierB = SupplierProfile::create([
            'user_id' => $supplierBUser->id,
            'company_name' => 'PT Pemasok B',
            'owner_name' => 'Pemilik B',
            'phone' => '081277778888',
            'warehouse_address' => 'Gudang B',
        ]);

        $partnershipB = Partnership::create([
            'umkm_id' => $ctxA['umkm']->id,
            'supplier_id' => $supplierB->id,
            'status' => 'active',
        ]);

        // Transaksi dengan Supplier A: 3 transaksi lancar tepat waktu
        for ($i = 0; $i < 3; $i++) {
            $orderA = Order::create([
                'partnership_id' => $ctxA['partnership']->id,
                'order_date' => now()->subDays(30 - $i * 5),
                'delivery_date' => now()->subDays(28 - $i * 5),
                'total_amount' => 4000000,
                'order_status' => Order::STATUS_COMPLETED,
            ]);

            Payment::create([
                'order_id' => $orderA->id,
                'amount' => 4000000,
                'payment_status' => 'PAID',
                'due_date' => now()->subDays(15 - $i * 5),
                'paid_at' => now()->subDays(17 - $i * 5),
            ]);
        }

        // Transaksi UMKM yang sama dengan Supplier B: gagal bayar parah & dibatalkan
        for ($j = 0; $j < 4; $j++) {
            $orderB = Order::create([
                'partnership_id' => $partnershipB->id,
                'order_date' => now()->subDays(100),
                'delivery_date' => now()->subDays(98),
                'total_amount' => 10000000,
                'order_status' => Order::STATUS_CANCELLED,
            ]);

            Payment::create([
                'order_id' => $orderB->id,
                'amount' => 10000000,
                'payment_status' => 'UNPAID',
                'due_date' => now()->subDays(60),
                'paid_at' => null,
            ]);
        }

        $scoreForSupplierA = app(UmkmReliabilityScoreService::class)->calculate($ctxA['umkm'], $ctxA['partnership']);

        $this->assertSame(3, $scoreForSupplierA->metrics_breakdown['total_orders']);
        $this->assertFalse($scoreForSupplierA->metrics_breakdown['payment']['has_severe_default']);
        $this->assertSame(0.0, (float) $scoreForSupplierA->metrics_breakdown['order']['cancellation_rate']);
        $this->assertSame(100.0, (float) $scoreForSupplierA->payment_discipline_score);
        $this->assertGreaterThanOrEqual(80.0, (float) $scoreForSupplierA->final_score);
        $this->assertContains($scoreForSupplierA->grade, [UmkmReliabilityScore::GRADE_A, UmkmReliabilityScore::GRADE_B]);
    }
}
