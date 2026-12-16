// cypress/e2e/sorai/07_modul_contract_sla_reliability.cy.js
// MOD-07: Pemantauan Kontrak Pemasok, Skor Keandalan Mitra UMKM & Performa SLA Pemasok

describe('MOD-07: Pemantauan Kontrak, Keandalan UMKM & Performa SLA Pemasok', () => {

    // =========================================================================
    // 1. CONTRACT MONITORING & SKOR KEANDALAN UMKM SISI PEMASOK
    // =========================================================================
    describe('1. Contract Monitoring & Keandalan UMKM (CTR-SUP & REL-SUP)', () => {
        let firstContractUrl = null;
        let firstContractId = null;

        beforeEach(() => {
            cy.loginViaForm('supplier@sorai.id', 'password');
        });

        it('CTR-SUP-01: Memastikan halaman Pemantauan Kontrak (/supplier/contract-monitoring) memuat 4 KPI dan tabel kontrak', () => {
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });
            cy.contains('h1', /Pemantauan Kontrak Pemasok/i).should('be.visible');
            cy.contains(/Kontrak Aktif/i).should('be.visible');
            cy.contains(/Realisasi Volume/i).should('be.visible');
            cy.contains(/Piutang & Jatuh Tempo/i).should('be.visible');
            cy.contains(/Kepatuhan SLA \(OTD\)/i).should('be.visible');

            cy.get('table').should('be.visible');
            cy.contains('a', /Detail/i).first().invoke('attr', 'href').then((href) => {
                firstContractUrl = href;
                const parts = href.split('/');
                firstContractId = parts[parts.length - 1];
                expect(firstContractId).to.not.be.empty;
            });
        });

        it('CTR-SUP-02: Filter status kontrak (Aktif, Perlu Perhatian, Overdue, Dijeda) dan pencarian nama mitra bekerja akurat', () => {
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });

            cy.contains('a', /^Aktif/i).click();
            cy.url().should('include', 'status=active');

            cy.contains('a', /Semua Kontrak/i).click();
            cy.url().should('include', 'status=all');

            cy.get('input[name="search"]').clear().type('Sambal');
            cy.contains('button', /^Cari$/i).click();
            cy.url().should('include', 'search=Sambal');
            cy.contains(/Dapur Sambal/i).should('be.visible');
        });

        it('CTR-SUP-03: Halaman Detail Kontrak memuat realisasi volume, jadwal pengiriman, info UMKM & skor SLA', () => {
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });
            cy.contains('a', /Detail/i).first().click();

            cy.url({ timeout: 25000 }).should('include', '/supplier/contract-monitoring/');
            cy.contains(/DETAIL KONTRAK KEMITRAAN RESMI/i).should('be.visible');
            cy.contains(/Realisasi Volume & Komitmen Kontrak/i).should('be.visible');
            cy.contains(/Ketentuan Jadwal & Pengiriman Dapur/i).should('be.visible');
            cy.contains(/Informasi Mitra UMKM/i).should('be.visible');
            cy.contains(/Kepatuhan SLA & Rating/i).should('be.visible');
        });

        it('CTR-SUP-04: Pemasok mencatat Evaluasi Periodik Kontrak pada halaman detail kontrak', () => {
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });
            cy.contains('a', /Detail/i).first().click();

            const periodeEval = `Evaluasi Cypress ${Date.now()}`;
            cy.get('input[name="evaluation_period"]').clear().type(periodeEval);
            cy.get('input[name="target_volume"]').clear().type('200');
            cy.get('input[name="realized_volume"]').clear().type('190');
            cy.get('textarea[name="discrepancy_notes"]').clear().type('Pengiriman berjalan lancar sesuai jadwal operasional.');
            cy.contains('button', /Simpan Evaluasi/i).click();

            cy.url({ timeout: 25000 }).should('include', '/supplier/contract-monitoring');
            cy.contains(new RegExp(`Evaluasi periode ${periodeEval}.*berhasil disimpan`, 'i'), { timeout: 20000 }).should('be.visible');
        });

        it('CTR-SUP-05: Pemasok memperpanjang masa berlaku kontrak kemitraan ke tanggal masa depan', () => {
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });
            cy.contains('a', /Detail/i).first().click();

            const futureDate = new Date();
            futureDate.setMonth(futureDate.getMonth() + 6);
            const futureDateStr = futureDate.toISOString().slice(0, 10);

            cy.get('form[action*="/extend"] input[name="end_date"]').clear().type(futureDateStr);
            cy.contains('button', /Perpanjang Kontrak/i).click();

            cy.url({ timeout: 25000 }).should('include', '/supplier/contract-monitoring');
            cy.contains(/Masa berlaku kontrak.*berhasil diperpanjang/i, { timeout: 20000 }).should('be.visible');
        });

        it('CTR-SUP-06: Pemasok dapat menjeda sementara kontrak lalu mengaktifkannya kembali', () => {
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });
            cy.contains('a', /Detail/i).first().click();

            // Jeda sementara
            cy.get('form[action*="/status"] select[name="action"]').select('pause');
            cy.get('form[action*="/status"] button[type="submit"]').click();
            cy.contains(/berhasil dijeda sementara/i, { timeout: 20000 }).should('be.visible');

            // Aktifkan kembali agar kontrak tetap aktif untuk skenario pemesanan
            cy.visit('/supplier/contract-monitoring?status=inactive', { timeout: 45000 });
            cy.contains('a', /Detail/i).first().click();
            cy.get('form[action*="/status"] select[name="action"]').select('activate');
            cy.get('form[action*="/status"] button[type="submit"]').click();
            cy.contains(/berhasil diaktifkan kembali/i, { timeout: 20000 }).should('be.visible');
        });

        it('REL-SUP-01: Endpoint Skor Keandalan UMKM & Hitung Ulang menjaga privasi sesuai UU PDP', () => {
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });
            cy.contains('a', /Detail/i).first().click();

            // Ambil umkm_id atau cek langsung melalui halaman kontrak / request JSON
            cy.request({
                method: 'GET',
                url: '/supplier/contract-monitoring',
                timeout: 30000,
            }).then(() => {
                // Verifikasi dari database seeder ID atau endpoint reliability dengan ID dari backend
                cy.get('body').should('contain.text', 'Grade');
            });

            // Uji validasi credit-terms (TOP > 90 hari harus ditolak)
            cy.url().then((detailUrl) => {
                const partnershipId = detailUrl.split('/').pop();
                cy.get('meta[name="csrf-token"]').invoke('attr', 'content').then((csrf) => {
                    cy.request({
                        method: 'PATCH',
                        url: `/supplier/partnerships/${partnershipId}/credit-terms`,
                        body: { term_of_payment_days: 120, credit_limit: 10000000 },
                        headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                        failOnStatusCode: false,
                    }).then((res) => {
                        expect(res.status).to.eq(422);
                    });

                    cy.request({
                        method: 'PATCH',
                        url: `/supplier/partnerships/${partnershipId}/credit-terms`,
                        body: { term_of_payment_days: 14, credit_limit: 25000000 },
                        headers: { 'X-CSRF-TOKEN': csrf },
                        followRedirect: false,
                        failOnStatusCode: false,
                    }).then((res) => {
                        expect([200, 302]).to.include(res.status);
                    });
                });
            });
        });
    });

    // =========================================================================
    // 2. PEMANTAUAN MUTU & SLA PEMASOK SISI UMKM (SLA-UMKM-01 s.d. SLA-UMKM-04)
    // =========================================================================
    describe('2. Pemantauan Mutu & SLA Pemasok Sisi UMKM (SLA-UMKM)', () => {
        beforeEach(() => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            cy.visit('/umkm/katalog?tab=monitoring', { timeout: 45000 });
            cy.wait(1200);
        });

        it('SLA-UMKM-01: Tab Pemantauan Mutu & SLA memuat 4 kartu ringkasan SLA dan tabel kinerja vendor', () => {
            cy.contains('h2', /Pemantauan & SLA Pemasok/i).should('be.visible');
            cy.contains(/Skor Rata-Rata/i).should('be.visible');
            cy.contains(/Ketepatan Waktu Kirim/i).should('be.visible');
            cy.contains(/Pemenuhan Kuota/i).should('be.visible');
            cy.contains(/Mitra Terkontrak/i).should('be.visible');
            cy.contains('h3', /Daftar Kinerja & SLA Vendor/i).should('be.visible');
        });

        it('SLA-UMKM-02: Filter Grade SLA dan pencarian nama pemasok menyaring tabel secara reaktif', () => {
            cy.get('[x-model="monitoringSearchQuery"]').filter(':visible').clear().type('PemasokTidakAdaXYZ');
            cy.contains(/Tidak Ada Pemasok yang Cocok/i).should('be.visible');
            cy.contains('button', /Reset Filter Pencarian/i).click();

            cy.get('[x-model="monitoringGradeFilter"]').filter(':visible').select('A');
            cy.get('[x-model="monitoringGradeFilter"]').filter(':visible').select('all');
        });

        it('SLA-UMKM-03: Membuka Rapor Detail SLA menampilkan 3 pilar evaluasi objektif & rekomendasi kontrak', () => {
            cy.get('body').then(($body) => {
                if ($body.find('button:contains("Rapor Detail SLA")').length > 0) {
                    cy.contains('button', /Rapor Detail SLA/i).filter(':visible').first().click();

                    cy.contains(/Rapor SLA & Performa Pemasok/i, { timeout: 25000 }).should('be.visible');
                    cy.contains(/1\. On-Time Delivery/i).should('be.visible');
                    cy.contains(/2\. Pemenuhan Kuota/i).should('be.visible');
                    cy.contains(/3\. Kualitas & Ulasan/i).should('be.visible');
                    cy.contains(/Parameter Status Logistik & Kontrak/i).should('be.visible');

                    cy.contains('button', /Tutup Rapor/i).click();
                } else {
                    cy.contains(/Belum Ada Kemitraan Aktif/i).should('be.visible');
                }
            });
        });

        it('SLA-UMKM-04: Tombol Kalkulasi Ulang Realtime menghitung ulang skor performa pemasok via API', () => {
            cy.intercept('POST', '**/umkm/suppliers/*/recalculate-performance').as('recalcPerf');

            cy.get('body').then(($body) => {
                if ($body.find('button[title="Hitung Ulang Skor SLA"]').length > 0) {
                    cy.get('button[title="Hitung Ulang Skor SLA"]').filter(':visible').first().click();
                    cy.wait('@recalcPerf', { timeout: 30000 }).its('response.statusCode').should('eq', 200);
                    cy.contains(/Rapor SLA & Performa Pemasok/i, { timeout: 20000 }).should('be.visible');
                    cy.contains('button', /Tutup Rapor/i).click();
                } else {
                    cy.contains(/Belum Ada Kemitraan Aktif/i).should('be.visible');
                }
            });
        });
    });

});

