<?php

namespace Tests\Feature;

use App\Models\Commodity;
use App\Models\Partnership;
use App\Models\PartnershipDeliverySchedule;
use App\Models\SupplierProduct;
use App\Models\SupplierProfile;
use App\Models\UmkmProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ContractCompletionFlowTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_umkm_can_view_contracts_and_request_completion_via_sla_detail_endpoint(): void
    {
        ['umkmUser' => $umkmUser, 'umkm' => $umkm] = $this->createUmkmContext('Dapur Sejahtera');
        ['supplier' => $supplier, 'products' => $products] = $this->createSupplierWithProducts('PT Pangan Sejahtera', [
            'Daging Ayam Broiler',
            'Beras Pandan Wangi',
        ]);

        $partnershipAyam = $this->createPartnershipWithSchedule($umkm, $supplier, $products[0], 50);
        $partnershipBeras = $this->createPartnershipWithSchedule($umkm, $supplier, $products[1], 100);

        $perfResponse = $this->actingAs($umkmUser)
            ->getJson(route('umkm.suppliers.performance', ['supplierId' => $supplier->id]));

        $perfResponse->assertOk();
        $perfResponse->assertJsonCount(2, 'data.contracts');
        $perfResponse->assertJsonPath('data.contracts.0.can_request_completion', true);

        $requestResponse = $this->actingAs($umkmUser)
            ->postJson(route('umkm.suppliers.request-completion', ['supplierId' => $supplier->id]), [
                'partnership_ids' => [$partnershipAyam->id],
                'reason' => 'Periode kontrak ayam sudah terpenuhi dan menu berganti.',
            ]);

        $requestResponse->assertOk();
        $requestResponse->assertJsonPath('status', 'success');

        $partnershipAyam->refresh();
        $partnershipBeras->refresh();

        $this->assertSame(Partnership::STATUS_ACTIVE, $partnershipAyam->status);
        $this->assertSame(Partnership::COMPLETION_STATUS_PENDING, $partnershipAyam->completion_status);
        $this->assertSame('Periode kontrak ayam sudah terpenuhi dan menu berganti.', $partnershipAyam->completion_reason);
        $this->assertNotNull($partnershipAyam->completion_requested_at);

        $this->assertNull($partnershipBeras->completion_status);
    }

    public function test_umkm_cannot_submit_duplicate_or_invalid_completion_request(): void
    {
        ['umkmUser' => $umkmUser, 'umkm' => $umkm] = $this->createUmkmContext();
        ['umkm' => $otherUmkm] = $this->createUmkmContext('Dapur Lain');
        ['supplier' => $supplier, 'products' => $products] = $this->createSupplierWithProducts('PT Mitra Pangan', ['Minyak Goreng']);

        $partnership = $this->createPartnershipWithSchedule($umkm, $supplier, $products[0], 40);
        $foreignPartnership = $this->createPartnershipWithSchedule($otherUmkm, $supplier, $products[0], 30);

        // Tanpa memilih kontrak ditolak
        $emptySelection = $this->actingAs($umkmUser)
            ->postJson(route('umkm.suppliers.request-completion', ['supplierId' => $supplier->id]), [
                'partnership_ids' => [],
                'reason' => 'Kontrak selesai.',
            ]);
        $emptySelection->assertStatus(422);

        // Kontrak milik UMKM lain ditolak
        $foreignResponse = $this->actingAs($umkmUser)
            ->postJson(route('umkm.suppliers.request-completion', ['supplierId' => $supplier->id]), [
                'partnership_ids' => [$foreignPartnership->id],
                'reason' => 'Coba selesaikan kontrak milik orang lain.',
            ]);
        $foreignResponse->assertNotFound();

        // Pengajuan pertama berhasil meskipun alasan dikosongkan (opsional seperti pemasok)
        $this->actingAs($umkmUser)
            ->postJson(route('umkm.suppliers.request-completion', ['supplierId' => $supplier->id]), [
                'partnership_ids' => [$partnership->id],
                'reason' => '',
            ])
            ->assertOk();

        $this->assertSame('Pengajuan penyelesaian kontrak oleh UMKM.', $partnership->fresh()->completion_reason);

        // Pengajuan ganda saat masih pending ditolak
        $duplicateResponse = $this->actingAs($umkmUser)
            ->postJson(route('umkm.suppliers.request-completion', ['supplierId' => $supplier->id]), [
                'partnership_ids' => [$partnership->id],
                'reason' => 'Mengajukan ulang sebelum ditinjau.',
            ]);
        $duplicateResponse->assertStatus(422);
    }

    public function test_supplier_contract_monitoring_groups_by_umkm_and_lists_all_materials_in_detail(): void
    {
        ['umkm' => $umkm] = $this->createUmkmContext('Katering Nusantara Mandiri');
        ['supplierUser' => $supplierUser, 'supplier' => $supplier, 'products' => $products] = $this->createSupplierWithProducts('CV Agro Makmur', [
            'Bawang Merah Brebes',
            'Cabai Rawit Merah',
            'Tomat Segar',
        ]);

        $p1 = $this->createPartnershipWithSchedule($umkm, $supplier, $products[0], 30);
        $p2 = $this->createPartnershipWithSchedule($umkm, $supplier, $products[1], 20);
        $p3 = $this->createPartnershipWithSchedule($umkm, $supplier, $products[2], 40);

        $indexResponse = $this->actingAs($supplierUser)
            ->get(route('supplier.contract-monitoring.index'));

        $indexResponse->assertOk();
        // Hanya 1 baris UMKM pada daftar Pemantauan Kontrak, bukan 3 baris per bahan baku
        $indexResponse->assertViewHas('contracts', function ($contracts): bool {
            return $contracts->count() === 1
                && $contracts->first()['umkm_name'] === 'Katering Nusantara Mandiri'
                && $contracts->first()['materials_count'] === 3;
        });
        $indexResponse->assertSee('Katering Nusantara Mandiri');
        $indexResponse->assertSee('3 Bahan Baku Terkontrak');

        // Pencarian berdasarkan bahan baku tetap menemukan UMKM tersebut
        $searchResponse = $this->actingAs($supplierUser)
            ->get(route('supplier.contract-monitoring.index', ['search' => 'Cabai Rawit']));
        $searchResponse->assertOk();
        $searchResponse->assertViewHas('contracts', fn ($contracts): bool => $contracts->count() === 1);

        // Halaman detail menampilkan ketiga bahan baku yang diajukan
        $detailResponse = $this->actingAs($supplierUser)
            ->get(route('supplier.contract-monitoring.show', $p1->id));

        $detailResponse->assertOk();
        $detailResponse->assertSee('Semua Bahan Baku yang Diajukan (3)');
        $detailResponse->assertSee('Bawang Merah Brebes');
        $detailResponse->assertSee('Cabai Rawit Merah');
        $detailResponse->assertSee('Tomat Segar');
        $detailResponse->assertSee($p1->contract_code);
        $detailResponse->assertSee($p2->contract_code);
        $detailResponse->assertSee($p3->contract_code);
    }

    public function test_supplier_can_approve_and_reject_umkm_completion_requests(): void
    {
        ['umkmUser' => $umkmUser, 'umkm' => $umkm] = $this->createUmkmContext('Warung Berkah Abadi');
        ['supplierUser' => $supplierUser, 'supplier' => $supplier, 'products' => $products] = $this->createSupplierWithProducts('PT Sumber Pangan', [
            'Beras Premium',
            'Telur Ayam Negeri',
        ]);

        $pBeras = $this->createPartnershipWithSchedule($umkm, $supplier, $products[0], 100);
        $pTelur = $this->createPartnershipWithSchedule($umkm, $supplier, $products[1], 50);

        // UMKM mengajukan penyelesaian kedua kontrak dari Rapor Detail SLA
        $this->actingAs($umkmUser)
            ->postJson(route('umkm.suppliers.request-completion', ['supplierId' => $supplier->id]), [
                'partnership_ids' => [$pBeras->id, $pTelur->id],
                'reason' => 'Operasional dapur selesai untuk periode semester ini.',
            ])
            ->assertOk();

        // Pemasok melihat notifikasi pengajuan penyelesaian di Pemantauan Kontrak
        $monitoringIndex = $this->actingAs($supplierUser)
            ->get(route('supplier.contract-monitoring.index', ['status' => 'completion_requested']));
        $monitoringIndex->assertOk();
        $monitoringIndex->assertSee('Warung Berkah Abadi');
        $monitoringIndex->assertSee('Pengajuan Penyelesaian Kontrak');

        // Pemasok menyetujui penyelesaian kontrak Beras
        $approveResponse = $this->actingAs($supplierUser)
            ->patch(route('supplier.contract-monitoring.completion.approve', $pBeras->id), [
                'redirect_to' => 'show',
            ]);
        $approveResponse->assertRedirect(route('supplier.contract-monitoring.show', $pBeras->id));
        $approveResponse->assertSessionHas('success');

        $pBeras->refresh();
        $this->assertSame(Partnership::STATUS_COMPLETED, $pBeras->status);
        $this->assertSame(Partnership::COMPLETION_STATUS_APPROVED, $pBeras->completion_status);
        $this->assertNotNull($pBeras->completion_responded_at);
        $this->assertFalse((bool) $pBeras->deliverySchedules()->first()->is_auto_order_active);

        // Pemasok menolak penyelesaian kontrak Telur dengan alasan
        $rejectResponse = $this->actingAs($supplierUser)
            ->patch(route('supplier.contract-monitoring.completion.reject', $pTelur->id), [
                'redirect_to' => 'show',
                'rejection_reason' => 'Masih ada pengiriman terjadwal minggu ini yang sedang diproses.',
            ]);
        $rejectResponse->assertRedirect(route('supplier.contract-monitoring.show', $pTelur->id));
        $rejectResponse->assertSessionHas('success');

        $pTelur->refresh();
        $this->assertSame(Partnership::STATUS_ACTIVE, $pTelur->status);
        $this->assertSame(Partnership::COMPLETION_STATUS_REJECTED, $pTelur->completion_status);
        $this->assertSame('Masih ada pengiriman terjadwal minggu ini yang sedang diproses.', $pTelur->completion_rejection_reason);
        $this->assertTrue((bool) $pTelur->deliverySchedules()->first()->is_auto_order_active);

        // UMKM dapat melihat hasil penolakan dan mengajukan ulang kontrak Telur
        $recheckPerf = $this->actingAs($umkmUser)
            ->getJson(route('umkm.suppliers.performance', ['supplierId' => $supplier->id]));
        $recheckPerf->assertOk();

        $contracts = collect($recheckPerf->json('data.contracts'));
        $telurPayload = $contracts->firstWhere('id', $pTelur->id);
        $this->assertSame(Partnership::COMPLETION_STATUS_REJECTED, $telurPayload['completion_status']);
        $this->assertTrue($telurPayload['can_request_completion']);
    }

    public function test_cross_tenant_supplier_cannot_approve_or_reject_other_suppliers_completion_request(): void
    {
        ['umkm' => $umkm] = $this->createUmkmContext();
        ['supplier' => $ownerSupplier, 'products' => $products] = $this->createSupplierWithProducts('PT Pemilik Asli', ['Gula Pasir']);
        ['supplierUser' => $otherSupplierUser] = $this->createSupplierWithProducts('PT Penyusup', ['Garam']);

        $partnership = $this->createPartnershipWithSchedule($umkm, $ownerSupplier, $products[0], 25);
        $partnership->update([
            'completion_status' => Partnership::COMPLETION_STATUS_PENDING,
            'completion_reason' => 'Ingin menyelesaikan kontrak.',
            'completion_requested_at' => now(),
        ]);

        $this->actingAs($otherSupplierUser)
            ->patch(route('supplier.contract-monitoring.completion.approve', $partnership->id))
            ->assertNotFound();

        $this->actingAs($otherSupplierUser)
            ->patch(route('supplier.contract-monitoring.completion.reject', $partnership->id), [
                'rejection_reason' => 'Mencoba menolak kontrak milik pemasok lain.',
            ])
            ->assertNotFound();

        $this->assertSame(Partnership::COMPLETION_STATUS_PENDING, $partnership->fresh()->completion_status);
    }

    public function test_supplier_termination_waits_for_umkm_approval_and_cannot_self_approve(): void
    {
        ['umkmUser' => $umkmUser, 'umkm' => $umkm] = $this->createUmkmContext('Dapur Mitra Utama');
        ['supplierUser' => $supplierUser, 'supplier' => $supplier, 'products' => $products] = $this->createSupplierWithProducts('PT Supply Nusantara', [
            'Minyak Kelapa',
            'Gula Aren',
        ]);

        $pMinyak = $this->createPartnershipWithSchedule($umkm, $supplier, $products[0], 35);
        $pGula = $this->createPartnershipWithSchedule($umkm, $supplier, $products[1], 20);

        // Supplier mengajukan pemberhentian untuk pMinyak & pGula
        $this->actingAs($supplierUser)
            ->patch(route('supplier.contract-monitoring.status.update', $pMinyak->id), [
                'action' => 'terminate',
                'termination_reason' => 'Pasokan dihentikan sementara karena pergantian musim.',
            ])
            ->assertRedirect(route('supplier.contract-monitoring.index'));

        $this->actingAs($supplierUser)
            ->patch(route('supplier.contract-monitoring.status.update', $pGula->id), [
                'action' => 'terminate',
                'termination_reason' => 'Kendala distribusi lokal.',
            ])
            ->assertRedirect(route('supplier.contract-monitoring.index'));

        $pMinyak->refresh();
        $this->assertSame(Partnership::STATUS_ACTIVE, $pMinyak->status);
        $this->assertSame(Partnership::COMPLETION_STATUS_PENDING, $pMinyak->completion_status);
        $this->assertSame(Partnership::COMPLETION_BY_SUPPLIER, $pMinyak->completion_requested_by);
        $this->assertTrue((bool) $pMinyak->deliverySchedules()->first()->is_auto_order_active);

        // Supplier tidak bisa menyetujui pengajuan pemberhentiannya sendiri
        $this->actingAs($supplierUser)
            ->patch(route('supplier.contract-monitoring.completion.approve', $pMinyak->id))
            ->assertSessionHas('error');
        $this->assertSame(Partnership::STATUS_ACTIVE, $pMinyak->fresh()->status);

        // UMKM melihat status pengajuan pemberhentian dari supplier pada endpoint SLA
        $perfResponse = $this->actingAs($umkmUser)
            ->getJson(route('umkm.suppliers.performance', ['supplierId' => $supplier->id]));
        $perfResponse->assertOk();
        $contracts = collect($perfResponse->json('data.contracts'));
        $minyakItem = $contracts->firstWhere('id', $pMinyak->id);
        $this->assertSame(Partnership::COMPLETION_BY_SUPPLIER, $minyakItem['completion_requested_by']);
        $this->assertTrue((bool) $minyakItem['can_respond_supplier_termination']);

        // UMKM menyetujui pemberhentian pMinyak
        $approveResponse = $this->actingAs($umkmUser)
            ->postJson(route('umkm.suppliers.completion.approve', [
                'supplierId' => $supplier->id,
                'partnership' => $pMinyak->id,
            ]));
        $approveResponse->assertOk();

        $pMinyak->refresh();
        $this->assertSame(Partnership::STATUS_TERMINATED, $pMinyak->status);
        $this->assertSame(Partnership::COMPLETION_STATUS_APPROVED, $pMinyak->completion_status);
        $this->assertFalse((bool) $pMinyak->deliverySchedules()->first()->is_auto_order_active);

        // UMKM menolak pemberhentian pGula
        $rejectResponse = $this->actingAs($umkmUser)
            ->postJson(route('umkm.suppliers.completion.reject', [
                'supplierId' => $supplier->id,
                'partnership' => $pGula->id,
            ]), [
                'rejection_reason' => 'Kontrak masih dibutuhkan sampai akhir bulan berjalan.',
            ]);
        $rejectResponse->assertOk();

        $pGula->refresh();
        $this->assertSame(Partnership::STATUS_ACTIVE, $pGula->status);
        $this->assertSame(Partnership::COMPLETION_STATUS_REJECTED, $pGula->completion_status);
        $this->assertSame('Kontrak masih dibutuhkan sampai akhir bulan berjalan.', $pGula->completion_rejection_reason);
        $this->assertTrue((bool) $pGula->deliverySchedules()->first()->is_auto_order_active);
    }

    public function test_supplier_uploaded_product_image_resolves_locally_via_media_route(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('commodities/bumbu-pecel-test.jpg', 'fake-image-bytes');

        ['umkmUser' => $umkmUser] = $this->createUmkmContext('Dapur Katalog Foto');
        ['supplier' => $supplier, 'products' => $products] = $this->createSupplierWithProducts('CV Rempah Asli', ['Bumbu Pecel']);
        $product = $products[0];
        $product->update([
            'image_url' => '/storage/commodities/bumbu-pecel-test.jpg',
        ]);

        $displayUrl = $product->fresh()->display_image_url;
        $this->assertSame('/media/commodities/bumbu-pecel-test.jpg', $displayUrl);

        $catalogResponse = $this->actingAs($umkmUser)
            ->get(route('umkm.katalog.index'));
        $catalogResponse->assertOk();
        $catalogResponse->assertSee('src="/media/commodities/bumbu-pecel-test.jpg"', false);

        $mediaResponse = $this->get(route('media.public', ['path' => 'commodities/bumbu-pecel-test.jpg']));
        $mediaResponse->assertOk();
    }

    public function test_umkm_order_rejects_non_positive_quantity_and_shows_umkm_business_name_on_supplier_shipment(): void
    {
        ['umkmUser' => $umkmUser, 'umkm' => $umkm] = $this->createUmkmContext('Katering Dapur Sentosa');
        ['supplierUser' => $supplierUser, 'supplier' => $supplier, 'products' => $products] = $this->createSupplierWithProducts('PT Tani Jaya', ['Beras Putih']);

        $partnership = $this->createPartnershipWithSchedule($umkm, $supplier, $products[0], 25);
        $schedule = $partnership->deliverySchedules()->first();

        // Kuantitas 0 atau negatif ditolak
        $zeroResponse = $this->actingAs($umkmUser)
            ->post(route('umkm.pemesanan.terbitkan'), [
                'schedule_id' => $schedule->id,
                'quantity' => 0,
            ]);
        $zeroResponse->assertSessionHasErrors('quantity');
        $this->assertDatabaseCount('orders', 0);

        // Kuantitas > 0 berhasil terbit dan muncul di Pengiriman Pemasok dengan business_name UMKM
        $validResponse = $this->actingAs($umkmUser)
            ->post(route('umkm.pemesanan.terbitkan'), [
                'schedule_id' => $schedule->id,
                'quantity' => 15,
            ]);
        $validResponse->assertRedirect();
        $validResponse->assertSessionHas('success');
        $this->assertDatabaseHas('orders', [
            'partnership_id' => $partnership->id,
        ]);
        $this->assertDatabaseHas('order_items', [
            'supplier_product_id' => $products[0]->id,
            'quantity' => 15,
        ]);

        $shipmentIndex = $this->actingAs($supplierUser)
            ->get(route('supplier.pengiriman.index', ['search' => 'Katering Dapur Sentosa']));
        $shipmentIndex->assertOk();
        $shipmentIndex->assertSee('Katering Dapur Sentosa');
    }

    public function test_supplier_can_reactivate_terminated_contracts_and_umkm_can_still_order_new_products_from_supplier(): void
    {
        ['umkmUser' => $umkmUser, 'umkm' => $umkm] = $this->createUmkmContext('Dapur Reaktivasi');
        ['supplierUser' => $supplierUser, 'supplier' => $supplier, 'products' => $products] = $this->createSupplierWithProducts('PT Berkah Pangan', [
            'Beras Merah',
            'Kacang Hijau',
            'Gula Kelapa',
        ]);

        // Produk ke-3 diset Pre-Order untuk memastikan produk baru tetap bisa dipesan
        $products[2]->update(['stock_status' => 'Pre-Order']);

        $p1 = $this->createPartnershipWithSchedule($umkm, $supplier, $products[0], 30);
        $p2 = $this->createPartnershipWithSchedule($umkm, $supplier, $products[1], 40);

        // Kedua kontrak dihentikan / selesai
        foreach ([$p1, $p2] as $terminatedPartnership) {
            $terminatedPartnership->update([
                'status' => Partnership::STATUS_TERMINATED,
                'completion_status' => Partnership::COMPLETION_STATUS_APPROVED,
                'completion_requested_by' => Partnership::COMPLETION_BY_UMKM,
                'completion_reason' => 'Periode kontrak lama berakhir.',
                'completion_requested_at' => now()->subDay(),
                'completion_responded_at' => now(),
            ]);
            $terminatedPartnership->deliverySchedules()->update(['is_auto_order_active' => false]);
        }

        // UMKM tetap bisa memesan produk baru dari supplier yang sama meskipun kontrak sebelumnya terminated
        $newProductOrder = $this->actingAs($umkmUser)
            ->post(route('umkm.katalog.ajukan'), [
                'supplier_id' => $supplier->id,
                'supplier_product_id' => $products[2]->id,
                'volume_per_delivery' => 25,
                'unit' => 'kg',
                'frequency_type' => '2x Seminggu (Senin & Kamis)',
                'delivery_days' => ['Senin', 'Kamis'],
            ]);
        $newProductOrder->assertRedirect(route('umkm.katalog.index', ['tab' => 'riwayat-permintaan']));
        $newProductOrder->assertSessionHas('success');

        // UMKM juga bisa mengajukan kembali produk yang kontraknya sudah berakhir
        $reorderTerminatedProduct = $this->actingAs($umkmUser)
            ->post(route('umkm.katalog.ajukan'), [
                'supplier_id' => $supplier->id,
                'supplier_product_id' => $products[0]->id,
                'volume_per_delivery' => 20,
                'unit' => 'kg',
                'frequency_type' => '1x Seminggu',
                'delivery_days' => ['Senin'],
            ]);
        $reorderTerminatedProduct->assertRedirect(route('umkm.katalog.index', ['tab' => 'riwayat-permintaan']));
        $reorderTerminatedProduct->assertSessionHas('success');

        // Supplier dapat mengaktifkan kembali kontrak yang dihentikan (beserta semua bahan baku UMKM tersebut)
        $reactivateResponse = $this->actingAs($supplierUser)
            ->patch(route('supplier.contract-monitoring.status.update', $p1->id), [
                'action' => 'activate',
                'redirect_to' => 'show',
                'apply_to_all_umkm_contracts' => '1',
            ]);
        $reactivateResponse->assertRedirect(route('supplier.contract-monitoring.show', $p1->id));
        $reactivateResponse->assertSessionHas('success');

        $p1->refresh();
        $p2->refresh();

        $this->assertSame(Partnership::STATUS_ACTIVE, $p1->status);
        $this->assertSame(Partnership::STATUS_ACTIVE, $p2->status);
        $this->assertNull($p1->completion_status);
        $this->assertNull($p2->completion_requested_by);
        $this->assertTrue((bool) $p1->deliverySchedules()->first()->is_auto_order_active);
        $this->assertTrue((bool) $p2->deliverySchedules()->first()->is_auto_order_active);
    }

    public function test_umkm_can_pause_reactivate_and_complete_contract_from_sla_detail_like_supplier(): void
    {
        ['umkmUser' => $umkmUser, 'umkm' => $umkm] = $this->createUmkmContext('Dapur SLA Lengkap');
        ['supplierUser' => $supplierUser, 'supplier' => $supplier, 'products' => $products] = $this->createSupplierWithProducts('PT Mitra SLA', [
            'Minyak Sawit',
            'Tepung Terigu',
        ]);

        $p1 = $this->createPartnershipWithSchedule($umkm, $supplier, $products[0], 30);
        $p2 = $this->createPartnershipWithSchedule($umkm, $supplier, $products[1], 50);

        // 1. UMKM menjeda kontrak p1 sementara dari Rapor Detail SLA
        $pauseRes = $this->actingAs($umkmUser)
            ->postJson(route('umkm.suppliers.contract.status', [
                'supplierId' => $supplier->id,
                'partnership' => $p1->id,
            ]), [
                'action' => 'pause',
            ]);
        $pauseRes->assertOk();
        $this->assertSame(Partnership::STATUS_PAUSED, $p1->fresh()->status);
        $this->assertFalse((bool) $p1->deliverySchedules()->first()->is_auto_order_active);

        // 2. UMKM mengaktifkan kembali kontrak p1 dari Rapor Detail SLA
        $activateRes = $this->actingAs($umkmUser)
            ->postJson(route('umkm.suppliers.contract.status', [
                'supplierId' => $supplier->id,
                'partnership' => $p1->id,
            ]), [
                'action' => 'activate',
            ]);
        $activateRes->assertOk();
        $this->assertSame(Partnership::STATUS_ACTIVE, $p1->fresh()->status);

        // 3. UMKM mengajukan penyelesaian p1 dengan alasan opsional (langsung terkirim ke pemasok)
        $terminateRes = $this->actingAs($umkmUser)
            ->postJson(route('umkm.suppliers.contract.status', [
                'supplierId' => $supplier->id,
                'partnership' => $p1->id,
            ]), [
                'action' => 'terminate',
                'reason' => '',
            ]);
        $terminateRes->assertOk();
        $this->assertSame(Partnership::COMPLETION_STATUS_PENDING, $p1->fresh()->completion_status);
        $this->assertSame(Partnership::COMPLETION_BY_UMKM, $p1->fresh()->completion_requested_by);
        $this->assertSame('Pengajuan penyelesaian kontrak oleh UMKM.', $p1->fresh()->completion_reason);

        // 4. Pemasok menyetujui penyelesaian p1
        $this->actingAs($supplierUser)
            ->patch(route('supplier.contract-monitoring.completion.approve', $p1->id))
            ->assertRedirect();
        $this->assertSame(Partnership::STATUS_COMPLETED, $p1->fresh()->status);

        // 5. UMKM dapat mengaktifkan kembali kontrak p1 yang sudah berstatus selesai/berakhir dari Rapor Detail SLA
        $reactivateFinishedRes = $this->actingAs($umkmUser)
            ->postJson(route('umkm.suppliers.contract.status', [
                'supplierId' => $supplier->id,
                'partnership' => $p1->id,
            ]), [
                'action' => 'activate',
            ]);
        $reactivateFinishedRes->assertOk();
        $this->assertSame(Partnership::STATUS_ACTIVE, $p1->fresh()->status);
        $this->assertNull($p1->fresh()->completion_status);
        $this->assertTrue((bool) $p1->deliverySchedules()->first()->is_auto_order_active);
        $this->assertSame(Partnership::STATUS_ACTIVE, $p2->fresh()->status);
    }

    /**
     * @return array{umkmUser: User, umkm: UmkmProfile}
     */
    private function createUmkmContext(string $businessName = 'Dapur Uji Coba'): array
    {
        $user = User::factory()->create(['role' => 'umkm', 'status' => 'active']);
        $umkm = UmkmProfile::create([
            'user_id' => $user->id,
            'business_name' => $businessName,
            'owner_name' => 'Pemilik '.$businessName,
            'phone' => '081234560000',
            'address' => 'Jl. Soekarno Hatta No. 1, Malang',
        ]);

        return [
            'umkmUser' => $user,
            'umkm' => $umkm,
        ];
    }

    /**
     * @param  array<int, string>  $commodityNames
     * @return array{supplierUser: User, supplier: SupplierProfile, products: array<int, SupplierProduct>}
     */
    private function createSupplierWithProducts(string $companyName, array $commodityNames): array
    {
        $user = User::factory()->create(['role' => 'supplier', 'status' => 'active']);
        $supplier = SupplierProfile::create([
            'user_id' => $user->id,
            'company_name' => $companyName,
            'owner_name' => 'Direktur '.$companyName,
            'phone' => '081999990000',
            'warehouse_address' => 'Kawasan Gudang Raya No. 8',
            'delivery_area' => 'Malang Raya',
        ]);

        $products = [];
        foreach ($commodityNames as $name) {
            $commodity = Commodity::create([
                'name' => $name,
                'category' => 'Bahan Pokok',
                'unit' => 'kg',
            ]);

            $products[] = SupplierProduct::create([
                'supplier_id' => $supplier->id,
                'commodity_id' => $commodity->id,
                'price' => 25000,
                'stock_capacity' => '1000',
                'stock_status' => 'Tersedia',
            ]);
        }

        return [
            'supplierUser' => $user,
            'supplier' => $supplier,
            'products' => $products,
        ];
    }

    private function createPartnershipWithSchedule(
        UmkmProfile $umkm,
        SupplierProfile $supplier,
        SupplierProduct $product,
        float $volumePerDelivery
    ): Partnership {
        $partnership = Partnership::create([
            'umkm_id' => $umkm->id,
            'supplier_id' => $supplier->id,
            'status' => Partnership::STATUS_ACTIVE,
            'submission_details' => '[Ketentuan Mutu: Garansi Segar] Kirim pagi hari.',
        ]);

        PartnershipDeliverySchedule::create([
            'partnership_id' => $partnership->id,
            'supplier_product_id' => $product->id,
            'volume_per_delivery' => $volumePerDelivery,
            'total_contract_volume' => $volumePerDelivery * 8,
            'unit' => 'kg',
            'frequency_type' => '2x Seminggu (Senin & Kamis)',
            'delivery_days' => ['Senin', 'Kamis'],
            'delivery_time' => '05:30:00',
            'is_auto_order_active' => true,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonths(2)->toDateString(),
        ]);

        return $partnership;
    }
}
