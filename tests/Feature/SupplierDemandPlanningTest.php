<?php

namespace Tests\Feature;

use App\Models\Commodity;
use App\Models\DemandForecastItem;
use App\Models\DemandForecastRun;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Partnership;
use App\Models\PartnershipDeliverySchedule;
use App\Models\SupplierInventoryItem;
use App\Models\SupplierMaterialSource;
use App\Models\SupplierProduct;
use App\Models\SupplierProfile;
use App\Models\SupplierPurchaseSuggestion;
use App\Models\UmkmProfile;
use App\Models\User;
use App\Services\Planning\SupplierDemandPlanningService;
use Carbon\Carbon;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class SupplierDemandPlanningTest extends TestCase
{
    use RefreshDatabase;

    protected User $supplierUser;

    protected SupplierProfile $supplier;

    protected Commodity $commodity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->supplierUser = User::factory()->create([
            'role' => 'supplier',
            'email' => 'supplier.planning@test.com',
        ]);

        $this->supplier = SupplierProfile::create([
            'user_id' => $this->supplierUser->id,
            'company_name' => 'PT Pasokan Segar Nusantara',
            'owner_name' => 'Budi Santoso',
            'phone' => '081234567899',
            'warehouse_address' => 'Kawasan Industri Rungkut Surabaya',
            'delivery_area' => 'Jawa Timur',
        ]);

        $this->commodity = Commodity::create([
            'name' => 'Daging Ayam Broiler',
            'category' => 'Daging & Unggas',
            'unit' => 'kg',
            'government_ref_price' => 35000.00,
        ]);

        $product = SupplierProduct::create([
            'supplier_id' => $this->supplier->id,
            'commodity_id' => $this->commodity->id,
            'price' => 32000.00,
            'stock_capacity' => 1000.00,
            'stock_status' => 'Tersedia',
            'quality_grade' => 'Grade A',
            'is_halal_certified' => true,
        ]);

        $umkmUser = User::factory()->create(['role' => 'umkm']);
        $umkm = UmkmProfile::create([
            'user_id' => $umkmUser->id,
            'business_name' => 'Dapur Sejahtera',
            'owner_name' => 'Siti Aminah',
            'phone' => '081233344455',
            'address' => 'Malang',
        ]);

        $partnership = Partnership::create([
            'umkm_id' => $umkm->id,
            'supplier_id' => $this->supplier->id,
            'status' => 'BERJALAN',
        ]);

        PartnershipDeliverySchedule::create([
            'partnership_id' => $partnership->id,
            'supplier_product_id' => $product->id,
            'volume_per_delivery' => 100.0,
            'total_contract_volume' => 800.0,
            'unit' => 'kg',
            'frequency_type' => '3x Seminggu',
            'delivery_days' => ['Senin', 'Rabu', 'Jumat'],
            'delivery_time' => '05:30:00',
            'start_date' => now()->toDateString(),
            'is_auto_order_active' => true,
        ]);
    }

    public function test_service_generates_forecast_and_inventory_metrics(): void
    {
        $service = app(SupplierDemandPlanningService::class);
        $run = $service->generateForecastAndPlanning($this->supplier, '7_DAYS');

        $this->assertInstanceOf(DemandForecastRun::class, $run);
        $this->assertEquals('7_DAYS', $run->forecast_horizon);
        $this->assertEquals($this->supplier->id, $run->supplier_id);

        // Pastikan item peramalan harian tercipta
        $this->assertDatabaseHas('demand_forecast_items', [
            'forecast_run_id' => $run->id,
            'commodity_id' => $this->commodity->id,
        ]);

        // Pastikan data inventori dan ambang batas terinisialisasi
        $this->assertDatabaseHas('supplier_inventory_items', [
            'supplier_id' => $this->supplier->id,
            'commodity_id' => $this->commodity->id,
        ]);

        $inv = SupplierInventoryItem::where('supplier_id', $this->supplier->id)
            ->where('commodity_id', $this->commodity->id)
            ->first();

        $this->assertNotNull($inv);
        $this->assertGreaterThan(0, $inv->safety_stock);
        $this->assertGreaterThan(0, $inv->reorder_point);
    }

    public function test_what_if_scenario_simulation_calculates_additional_buffer_and_capital(): void
    {
        $service = app(SupplierDemandPlanningService::class);
        $service->generateForecastAndPlanning($this->supplier, '7_DAYS');

        $simulation = $service->simulateWhatIfScenario(
            $this->supplier,
            demandShockPct: 25.0,
            leadTimeDelayDays: 2,
            scenarioName: 'Lonjakan Hari Raya'
        );

        $this->assertEquals('Lonjakan Hari Raya', $simulation['scenario_name']);
        $this->assertEquals(25.0, $simulation['demand_shock_pct']);
        $this->assertEquals(2, $simulation['lead_time_delay_days']);
        $this->assertGreaterThan(0, $simulation['total_additional_buffer']);
        $this->assertGreaterThan(0, $simulation['total_additional_capital']);
        $this->assertNotEmpty($simulation['commodity_breakdowns']);
    }

    public function test_supplier_can_access_supply_planning_dashboard(): void
    {
        $response = $this->actingAs($this->supplierUser)
            ->get(route('supplier.supply-planning.index'));

        $response->assertOk();
        $response->assertViewIs('supplier.supply-planning.index');
        $response->assertViewHas('supplier');
        $response->assertViewHas('latestForecastRun');
        $response->assertViewHas('inventoryItems');
    }

    public function test_supplier_can_recalculate_demand_forecast_endpoint(): void
    {
        $response = $this->actingAs($this->supplierUser)
            ->postJson(route('supplier.demand-planning.recalculate'), [
                'horizon' => '7_DAYS',
            ]);

        $response->assertOk();
        $response->assertJson([
            'status' => 'success',
            'message' => 'Proyeksi demand dan ambang batas inventori berhasil dikalkulasi ulang.',
        ]);
        $response->assertJsonStructure([
            'status',
            'message',
            'data' => [
                'run_id',
                'horizon',
                'total_projected_volume',
                'items',
                'inventory',
            ],
        ]);
    }

    public function test_supplier_can_simulate_what_if_endpoint(): void
    {
        // Jalankan peramalan dasar terlebih dahulu
        app(SupplierDemandPlanningService::class)->generateForecastAndPlanning($this->supplier, '7_DAYS');

        $response = $this->actingAs($this->supplierUser)
            ->postJson(route('supplier.demand-planning.what-if'), [
                'demand_shock_pct' => 20.0,
                'lead_time_delay_days' => 1,
            ]);

        $response->assertOk();
        $response->assertJson([
            'status' => 'success',
        ]);
        $response->assertJsonStructure([
            'status',
            'data' => [
                'scenario_name',
                'total_additional_buffer',
                'total_additional_capital',
                'commodity_breakdowns',
            ],
        ]);
    }

    public function test_supplier_can_approve_purchase_suggestion_to_po(): void
    {
        $source = SupplierMaterialSource::create([
            'supplier_id' => $this->supplier->id,
            'commodity_id' => $this->commodity->id,
            'producer_name' => 'Kelompok Tani Ayam Mandiri',
            'contact_phone' => '081234567890',
            'lead_time_days' => 2,
            'minimum_order_qty' => 50.0,
            'unit_cost_price' => 28000.0,
        ]);

        $suggestion = SupplierPurchaseSuggestion::create([
            'supplier_id' => $this->supplier->id,
            'commodity_id' => $this->commodity->id,
            'material_source_id' => $source->id,
            'suggested_order_date' => now()->toDateString(),
            'target_arrival_date' => now()->addDays(2)->toDateString(),
            'suggested_quantity' => 100.0,
            'estimated_cost' => 2800000.0,
            'urgency_level' => SupplierPurchaseSuggestion::URGENCY_CRITICAL,
            'status' => SupplierPurchaseSuggestion::STATUS_PENDING_REVIEW,
            'po_reference_number' => 'PO-PROP-123456',
        ]);

        $response = $this->actingAs($this->supplierUser)
            ->postJson(route('supplier.demand-planning.purchase-suggestion.approve', ['id' => $suggestion->id]));

        $response->assertOk();
        $response->assertJson([
            'status' => 'success',
        ]);

        $this->assertEquals(
            SupplierPurchaseSuggestion::STATUS_ORDERED,
            $suggestion->fresh()->status
        );
        $this->assertStringStartsWith('PO/SORAI/', $suggestion->fresh()->po_reference_number);
    }

    public function test_supplier_can_ignore_purchase_suggestion(): void
    {
        $suggestion = SupplierPurchaseSuggestion::create([
            'supplier_id' => $this->supplier->id,
            'commodity_id' => $this->commodity->id,
            'suggested_order_date' => now()->toDateString(),
            'target_arrival_date' => now()->addDays(2)->toDateString(),
            'suggested_quantity' => 80.0,
            'estimated_cost' => 2000000.0,
            'urgency_level' => SupplierPurchaseSuggestion::URGENCY_WARNING,
            'status' => SupplierPurchaseSuggestion::STATUS_PENDING_REVIEW,
        ]);

        $response = $this->actingAs($this->supplierUser)
            ->postJson(route('supplier.demand-planning.purchase-suggestion.ignore', ['id' => $suggestion->id]));

        $response->assertOk();
        $response->assertJson([
            'status' => 'success',
            'message' => 'Rekomendasi pengadaan berhasil diabaikan.',
        ]);

        $this->assertEquals(
            SupplierPurchaseSuggestion::STATUS_IGNORED,
            $suggestion->fresh()->status
        );
    }

    public function test_supplier_can_update_inventory_stock(): void
    {
        $inventory = SupplierInventoryItem::create([
            'supplier_id' => $this->supplier->id,
            'commodity_id' => $this->commodity->id,
            'current_stock' => 50.0,
            'safety_stock' => 30.0,
            'reorder_point' => 70.0,
            'unit' => 'kg',
        ]);

        $response = $this->actingAs($this->supplierUser)
            ->patchJson(route('supplier.demand-planning.inventory.update', ['id' => $inventory->id]), [
                'current_stock' => 120.5,
            ]);

        $response->assertOk();
        $response->assertJson([
            'status' => 'success',
        ]);

        $this->assertEquals(120.5, (float) $inventory->fresh()->current_stock);
        $this->assertNotNull($inventory->fresh()->last_restocked_at);
    }

    public function test_update_inventory_stock_rejects_negative_value(): void
    {
        $inventory = SupplierInventoryItem::create([
            'supplier_id' => $this->supplier->id,
            'commodity_id' => $this->commodity->id,
            'current_stock' => 50.0,
            'safety_stock' => 30.0,
            'reorder_point' => 70.0,
            'unit' => 'kg',
        ]);

        $response = $this->actingAs($this->supplierUser)
            ->patchJson(route('supplier.demand-planning.inventory.update', ['id' => $inventory->id]), [
                'current_stock' => -10,
            ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['current_stock']);
    }

    public function test_artisan_calculate_supplier_demand_planning_command(): void
    {
        $this->artisan('supplier-demand:calculate')
            ->assertSuccessful();

        $this->assertDatabaseHas('demand_forecast_runs', [
            'supplier_id' => $this->supplier->id,
        ]);
    }

    /**
     * Helper to build an isolated supplier with one product and an active partnership (no schedules).
     *
     * @return array{supplierUser: User, supplier: SupplierProfile, commodity: Commodity, product: SupplierProduct, partnership: Partnership}
     */
    private function createIsolatedPlanningSupplier(string $suffix): array
    {
        $supplierUser = User::factory()->create(['role' => 'supplier', 'status' => 'active']);
        $supplier = SupplierProfile::create([
            'user_id' => $supplierUser->id,
            'company_name' => 'PT Isolasi Planning '.$suffix,
            'owner_name' => 'Owner '.$suffix,
            'phone' => '08129999'.substr(md5($suffix), 0, 4),
            'warehouse_address' => 'Gudang '.$suffix,
            'delivery_area' => 'Malang',
        ]);

        $commodity = Commodity::create([
            'name' => 'Komoditas '.$suffix,
            'category' => 'Sayuran',
            'unit' => 'kg',
            'government_ref_price' => 20000.00,
        ]);

        $product = SupplierProduct::create([
            'supplier_id' => $supplier->id,
            'commodity_id' => $commodity->id,
            'price' => 20000.00,
            'stock_capacity' => 500.00,
            'stock_status' => 'Tersedia',
        ]);

        $umkmUser = User::factory()->create(['role' => 'umkm', 'status' => 'active']);
        $umkm = UmkmProfile::create([
            'user_id' => $umkmUser->id,
            'business_name' => 'UMKM '.$suffix,
            'owner_name' => 'Pemilik '.$suffix,
            'phone' => '08139999'.substr(md5($suffix), 0, 4),
            'address' => 'Jl. Planning '.$suffix,
        ]);

        $partnership = Partnership::create([
            'umkm_id' => $umkm->id,
            'supplier_id' => $supplier->id,
            'status' => 'active',
        ]);

        return compact('supplierUser', 'supplier', 'commodity', 'product', 'partnership');
    }

    // UT-FCT-01: Proyeksi permintaan dihitung akurat dari histori order
    public function test_moving_average_forecast_calculates_expected_demand(): void
    {
        $ctx = $this->createIsolatedPlanningSupplier('fct01');

        foreach ([1 => 1000000, 2 => 2000000, 3 => 3000000] as $daysAgo => $totalAmount) {
            $order = Order::create([
                'partnership_id' => $ctx['partnership']->id,
                'order_date' => Carbon::today()->subDays($daysAgo)->toDateString(),
                'delivery_date' => Carbon::today()->subDays($daysAgo)->toDateString(),
                'total_amount' => $totalAmount,
                'order_status' => Order::STATUS_COMPLETED,
            ]);

            OrderItem::create([
                'order_id' => $order->id,
                'supplier_product_id' => $ctx['product']->id,
                'quantity' => 50,
                'unit_price' => 20000,
                'subtotal' => $totalAmount,
            ]);
        }

        // Mean = (1.000.000 + 2.000.000 + 3.000.000) / 3 / 10.000 = 200.0
        // Contract fallback = 200 * 0.6 = 120.0; base = 200 * 0.35 + 120 * 0.45 = 124.0
        $run = app(SupplierDemandPlanningService::class)->generateForecastAndPlanning($ctx['supplier'], '7_DAYS');

        $this->assertNotNull($run);
        $items = DemandForecastItem::where('forecast_run_id', $run->id)->get();
        $this->assertCount(7, $items);

        foreach ($items as $item) {
            $dayOfWeek = Carbon::parse($item->forecast_date)->dayOfWeek;
            $multiplier = in_array($dayOfWeek, [0, 5, 6], true) ? 1.25 : 0.95;
            $expectedBaseline = round(124.0 * $multiplier, 2);

            $this->assertEquals($expectedBaseline, (float) $item->baseline_demand);
        }
    }

    // UT-FCT-02: Data kosong mengembalikan proyeksi 0 dengan aman
    public function test_forecast_returns_zero_when_no_historical_data_exists(): void
    {
        $ctx = $this->createIsolatedPlanningSupplier('fct02');

        $service = app(SupplierDemandPlanningService::class);
        $run = $service->generateForecastAndPlanning($ctx['supplier'], '7_DAYS');

        $this->assertNotNull($run);
        $items = DemandForecastItem::where('forecast_run_id', $run->id)->get();
        $this->assertCount(7, $items);

        foreach ($items as $item) {
            $this->assertEquals(0.0, (float) $item->baseline_demand);
        }

        $inv = SupplierInventoryItem::where('supplier_id', $ctx['supplier']->id)->firstOrFail();
        $this->assertEquals(0.0, (float) $inv->safety_stock);
        $this->assertEquals(0.0, (float) $inv->reorder_point);

        // Supplier tanpa komoditas sama sekali mengembalikan null dengan aman
        $emptyUser = User::factory()->create(['role' => 'supplier', 'status' => 'active']);
        $emptySupplier = SupplierProfile::create([
            'user_id' => $emptyUser->id,
            'company_name' => 'PT Kosong',
            'owner_name' => 'Owner Kosong',
            'phone' => '081288887777',
            'warehouse_address' => 'Gudang Kosong',
        ]);
        $this->assertNull($service->generateForecastAndPlanning($emptySupplier, '7_DAYS'));
    }

    // UT-FCT-03: 1 titik data historis diproses tanpa error
    public function test_forecast_handles_single_period_historical_data(): void
    {
        $ctx = $this->createIsolatedPlanningSupplier('fct03');

        $order = Order::create([
            'partnership_id' => $ctx['partnership']->id,
            'order_date' => Carbon::today()->subDay()->toDateString(),
            'delivery_date' => Carbon::today()->subDay()->toDateString(),
            'total_amount' => 1500000,
            'order_status' => Order::STATUS_COMPLETED,
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'supplier_product_id' => $ctx['product']->id,
            'quantity' => 75,
            'unit_price' => 20000,
            'subtotal' => 1500000,
        ]);

        $run = app(SupplierDemandPlanningService::class)->generateForecastAndPlanning($ctx['supplier'], '7_DAYS');

        $this->assertNotNull($run);
        $items = DemandForecastItem::where('forecast_run_id', $run->id)->get();
        $this->assertCount(7, $items);
        $this->assertGreaterThan(0.0, (float) $items->first()->baseline_demand);
    }

    // UT-FCT-04: Kenaikan +25% meningkatkan proyeksi kebutuhan 1.25x
    public function test_what_if_simulation_applies_positive_percentage_surge(): void
    {
        $service = app(SupplierDemandPlanningService::class);
        $service->generateForecastAndPlanning($this->supplier, '7_DAYS');

        $inventory = SupplierInventoryItem::where('supplier_id', $this->supplier->id)->firstOrFail();
        $baselineSS = (float) $inventory->safety_stock;

        $simulation = $service->simulateWhatIfScenario($this->supplier, 25.0, 0, 'Lonjakan +25%');
        $breakdown = $simulation['commodity_breakdowns'][0];

        $this->assertEquals(round($baselineSS * 1.25, 2), (float) $breakdown['simulated_safety_stock']);
    }

    // UT-FCT-05: Penurunan -30% menurunkan proyeksi kebutuhan 0.70x
    public function test_what_if_simulation_applies_negative_percentage_drop(): void
    {
        $service = app(SupplierDemandPlanningService::class);
        $service->generateForecastAndPlanning($this->supplier, '7_DAYS');

        $inventory = SupplierInventoryItem::where('supplier_id', $this->supplier->id)->firstOrFail();
        $baselineSS = (float) $inventory->safety_stock;

        $simulation = $service->simulateWhatIfScenario($this->supplier, -30.0, 0, 'Penurunan -30%');
        $breakdown = $simulation['commodity_breakdowns'][0];

        $this->assertEquals(round($baselineSS * 0.70, 2), (float) $breakdown['simulated_safety_stock']);
        $this->assertEquals(0.0, (float) $breakdown['delta_buffer_needed']);
    }

    // UT-FCT-06: Simulasi 0% sama persis dengan proyeksi dasar
    public function test_what_if_zero_percent_matches_baseline_forecast(): void
    {
        $service = app(SupplierDemandPlanningService::class);
        $service->generateForecastAndPlanning($this->supplier, '7_DAYS');

        $inventory = SupplierInventoryItem::where('supplier_id', $this->supplier->id)->firstOrFail();
        $baselineSS = (float) $inventory->safety_stock;
        $baselineROP = (float) $inventory->reorder_point;

        $simulation = $service->simulateWhatIfScenario($this->supplier, 0.0, 0, 'Baseline 0%');
        $breakdown = $simulation['commodity_breakdowns'][0];

        $this->assertEquals($baselineSS, (float) $breakdown['simulated_safety_stock']);
        $this->assertEquals($baselineROP, (float) $breakdown['simulated_rop']);
        $this->assertEquals(0.0, (float) $breakdown['delta_buffer_needed']);
        $this->assertEquals(0.0, (float) $breakdown['additional_capital']);
    }

    // UT-FCT-07: Hasil simulasi tidak menjadi negatif (minimal 0)
    public function test_what_if_clamps_result_at_zero_for_minus_hundred_percent(): void
    {
        $service = app(SupplierDemandPlanningService::class);
        $service->generateForecastAndPlanning($this->supplier, '7_DAYS');

        $simulation = $service->simulateWhatIfScenario($this->supplier, -100.0, 0, 'Drop -100%');
        $breakdown = $simulation['commodity_breakdowns'][0];

        $this->assertEquals(0.0, (float) $breakdown['simulated_safety_stock']);
        $this->assertEquals(0.0, (float) $breakdown['simulated_rop']);
        $this->assertGreaterThanOrEqual(0.0, (float) $simulation['total_additional_buffer']);
        $this->assertGreaterThanOrEqual(0.0, (float) $simulation['total_additional_capital']);
    }

    // UT-FCT-08: Persentase < -100 atau > 500 memicu exception/validasi
    public function test_what_if_rejects_percentage_outside_allowed_bounds(): void
    {
        $service = app(SupplierDemandPlanningService::class);

        $threwLow = false;
        try {
            $service->simulateWhatIfScenario($this->supplier, -101.0, 0);
        } catch (InvalidArgumentException) {
            $threwLow = true;
        }
        $this->assertTrue($threwLow);

        $threwHigh = false;
        try {
            $service->simulateWhatIfScenario($this->supplier, 501.0, 0);
        } catch (InvalidArgumentException) {
            $threwHigh = true;
        }
        $this->assertTrue($threwHigh);

        $this->actingAs($this->supplierUser)
            ->postJson(route('supplier.demand-planning.what-if'), ['demand_shock_pct' => -101])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['demand_shock_pct']);

        $this->actingAs($this->supplierUser)
            ->postJson(route('supplier.demand-planning.what-if'), ['demand_shock_pct' => 501])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['demand_shock_pct']);
    }

    // UT-FCT-09: Stok pengaman dihitung sesuai lead time & buffer
    public function test_safety_stock_calculation_covers_lead_time_buffer(): void
    {
        SupplierMaterialSource::create([
            'supplier_id' => $this->supplier->id,
            'commodity_id' => $this->commodity->id,
            'producer_name' => 'Produsen Lead Time 5 Hari',
            'contact_phone' => '081234567890',
            'lead_time_days' => 5,
            'minimum_order_qty' => 50,
            'unit_cost_price' => 25000,
            'is_primary_source' => true,
        ]);

        app(SupplierDemandPlanningService::class)->generateForecastAndPlanning($this->supplier, '7_DAYS');

        $inv = SupplierInventoryItem::where('supplier_id', $this->supplier->id)
            ->where('commodity_id', $this->commodity->id)
            ->firstOrFail();

        // Scheduled meanDailyDemand = 300 / 3 = 100, stdDev = 0, leadTime = 5, leadTimeVariance = 0.5, Z = 1.645
        // SS = 1.645 * sqrt(100^2 * 0.5^2) = 1.645 * 50 = 82.25; ROP = (100 * 5) + 82.25 = 582.25
        $this->assertEquals(82.25, (float) $inv->safety_stock);
        $this->assertEquals(582.25, (float) $inv->reorder_point);
    }

    // UT-FCT-10: Defisit stok bernilai 0 jika stok gudang mencukupi
    public function test_stock_deficit_equals_zero_when_stock_exceeds_demand(): void
    {
        $inventory = SupplierInventoryItem::create([
            'supplier_id' => $this->supplier->id,
            'commodity_id' => $this->commodity->id,
            'current_stock' => 1000.0,
            'safety_stock' => 80.0,
            'reorder_point' => 200.0,
            'unit' => 'kg',
        ]);

        $this->assertSame(0.0, $inventory->calculateDeficit(450.0));
        $this->assertSame('OPTIMAL', $inventory->ews_status);

        app(SupplierDemandPlanningService::class)->generateForecastAndPlanning($this->supplier, '7_DAYS');

        $this->assertSame(0, SupplierPurchaseSuggestion::where('supplier_id', $this->supplier->id)->count());
    }

    // UT-FCT-11: Status overstock terdeteksi saat stok melebihi ambang batas
    public function test_overstock_flag_triggers_when_stock_exceeds_threshold(): void
    {
        $inventory = SupplierInventoryItem::create([
            'supplier_id' => $this->supplier->id,
            'commodity_id' => $this->commodity->id,
            'current_stock' => 500.0,
            'safety_stock' => 50.0,
            'reorder_point' => 150.0,
            'unit' => 'kg',
        ]);

        // Ambang batas default overstock = 2 * ROP (300.0); 500 > 300 -> overstock true
        $this->assertTrue($inventory->is_overstock);
        $this->assertTrue($inventory->isOverstock(400.0));

        $inventory->update(['current_stock' => 200.0]);
        $this->assertFalse($inventory->fresh()->is_overstock);
    }

    // UT-FCT-12: Status saran pengadaan berubah valid dari pending ke approved
    public function test_suggestion_transition_from_pending_to_approved(): void
    {
        $suggestion = SupplierPurchaseSuggestion::create([
            'supplier_id' => $this->supplier->id,
            'commodity_id' => $this->commodity->id,
            'suggested_order_date' => now()->toDateString(),
            'target_arrival_date' => now()->addDays(2)->toDateString(),
            'suggested_quantity' => 120.0,
            'estimated_cost' => 3000000.0,
            'urgency_level' => SupplierPurchaseSuggestion::URGENCY_CRITICAL,
            'status' => SupplierPurchaseSuggestion::STATUS_PENDING_REVIEW,
        ]);

        $response = $this->actingAs($this->supplierUser)
            ->postJson(route('supplier.demand-planning.purchase-suggestion.approve', ['id' => $suggestion->id]));

        $response->assertOk()->assertJson(['status' => 'success']);
        $this->assertSame(SupplierPurchaseSuggestion::STATUS_ORDERED, $suggestion->fresh()->status);
    }

    // UT-FCT-13: Status saran pengadaan berubah valid dari pending ke ignored
    public function test_suggestion_transition_from_pending_to_ignored(): void
    {
        $suggestion = SupplierPurchaseSuggestion::create([
            'supplier_id' => $this->supplier->id,
            'commodity_id' => $this->commodity->id,
            'suggested_order_date' => now()->toDateString(),
            'target_arrival_date' => now()->addDays(2)->toDateString(),
            'suggested_quantity' => 90.0,
            'estimated_cost' => 2250000.0,
            'urgency_level' => SupplierPurchaseSuggestion::URGENCY_WARNING,
            'status' => SupplierPurchaseSuggestion::STATUS_PENDING_REVIEW,
        ]);

        $response = $this->actingAs($this->supplierUser)
            ->postJson(route('supplier.demand-planning.purchase-suggestion.ignore', ['id' => $suggestion->id]));

        $response->assertOk()->assertJson(['status' => 'success']);
        $this->assertSame(SupplierPurchaseSuggestion::STATUS_IGNORED, $suggestion->fresh()->status);
    }

    // UT-FCT-14: Transisi status ilegal pada saran pengadaan ditolak
    public function test_approved_suggestion_cannot_transition_back_to_pending(): void
    {
        $suggestion = SupplierPurchaseSuggestion::create([
            'supplier_id' => $this->supplier->id,
            'commodity_id' => $this->commodity->id,
            'suggested_order_date' => now()->toDateString(),
            'target_arrival_date' => now()->addDays(2)->toDateString(),
            'suggested_quantity' => 100.0,
            'estimated_cost' => 2500000.0,
            'urgency_level' => SupplierPurchaseSuggestion::URGENCY_CRITICAL,
            'status' => SupplierPurchaseSuggestion::STATUS_ORDERED,
            'po_reference_number' => 'PO/SORAI/2026/11/APPROVED1',
        ]);

        $threwDomainException = false;
        try {
            $suggestion->transitionTo(SupplierPurchaseSuggestion::STATUS_PENDING_REVIEW);
        } catch (DomainException) {
            $threwDomainException = true;
        }
        $this->assertTrue($threwDomainException);

        $this->actingAs($this->supplierUser)
            ->postJson(route('supplier.demand-planning.purchase-suggestion.ignore', ['id' => $suggestion->id]))
            ->assertStatus(422)
            ->assertJson(['status' => 'error']);

        $this->assertSame(SupplierPurchaseSuggestion::STATUS_ORDERED, $suggestion->fresh()->status);
    }
}
