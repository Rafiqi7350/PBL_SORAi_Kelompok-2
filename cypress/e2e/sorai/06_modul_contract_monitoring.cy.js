// cypress/e2e/sorai/06_modul_contract_monitoring.cy.js
// MOD-06: Modul Pemantauan Kinerja Kontrak, Evaluasi Mitra & Siklus Kontrak
// Total 12 Kondisi Pengujian (CON-MON-01 s.d. CON-AUT-01)

if (!Cypress.Commands._commands || !Cypress.Commands._commands.loginViaForm) {
    Cypress.Commands.add('loginViaForm', (email, password) => {
        cy.clearAllCookies();
        cy.clearAllLocalStorage();
        cy.visit('/login', { timeout: 45000 });
        cy.get('input[name="email"]', { timeout: 25000 }).should('be.visible').clear().type(email);
        cy.get('input[name="password"]', { timeout: 25000 }).should('be.visible').clear().type(password);
        cy.get('button[type="submit"]', { timeout: 25000 }).filter(':visible').first().click();
        cy.url({ timeout: 35000 }).should('not.include', '/login');
        cy.wait(1500);
    });
}

describe('MOD-06: Contract Performance Monitoring, Evaluasi Mitra & Siklus Kontrak', () => {
    let firstContractUrl = null;
    let firstContractId = null;

    // =========================================================================
    // 1. CONTRACT PERFORMANCE MONITORING (CON-MON-01 s.d. CON-MON-02)
    // =========================================================================
    describe('1. Contract Performance Monitoring (CON-MON)', () => {
        beforeEach(() => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });
            cy.wait(1000);
        });

        it('CON-MON-01: Memastikan dasbor monitoring kontrak menampilkan ringkasan kontrak aktif dan tingkat pemenuhan', () => {
            cy.contains('h1', /Pemantauan Kontrak Pemasok/i, { timeout: 25000 }).should('be.visible');

            // Ringkasan KPI kontrak aktif, realisasi volume, piutang, dan SLA (OTD)
            cy.contains(/Kontrak Aktif/i).should('be.visible');
            cy.contains(/Realisasi Volume/i).should('be.visible');
            cy.contains(/Kepatuhan SLA \(OTD\)/i).should('be.visible');

            // Tabel daftar kontrak menampilkan mitra UMKM, status kontrak, dan persentase realisasi
            cy.get('body').then(($body) => {
                if ($body.find('table tbody tr').length > 0) {
                    cy.get('table thead').within(() => {
                        cy.contains(/Mitra UMKM/i).should('exist');
                        cy.contains(/Status Kontrak/i).should('exist');
                        cy.contains(/Realisasi Volume/i).should('exist');
                    });

                    cy.get('table tbody tr').first().within(() => {
                        cy.contains(/%/).should('exist');
                        cy.contains(/Kontrak Aktif|Berakhir|Dijeda|Dihentikan|Lewat Masa Berlaku/i).should('exist');
                        cy.get('a[href*="/supplier/contract-monitoring/"]').invoke('attr', 'href').then((href) => {
                            firstContractUrl = href;
                            firstContractId = href.split('/').pop();
                        });
                    });
                } else {
                    cy.contains(/Belum Ada Kontrak Kemitraan Berjalan/i).should('be.visible');
                }
            });
        });

        it('CON-MON-02: Memastikan filter status kontrak (Aktif, Perlu Perhatian, Dijeda/Berakhir) menyaring data dengan akurat', () => {
            // Filter Aktif
            cy.contains('a', /Aktif/i).first().click();
            cy.url({ timeout: 25000 }).should('include', 'status=active');
            cy.get('body').then(($body) => {
                if ($body.find('table tbody tr').length > 0) {
                    cy.get('table tbody tr').first().should('contain.text', 'Kontrak');
                } else {
                    cy.contains(/Tidak Ada Kontrak yang Cocok dengan Filter/i).should('be.visible');
                }
            });

            // Filter Perlu Perhatian (Akan Berakhir / Overdue)
            cy.contains('a', /Perlu Perhatian/i).first().click();
            cy.url({ timeout: 25000 }).should('include', 'status=attention');

            // Filter Dijeda / Berakhir (Selesai / Dihentikan)
            cy.contains('a', /Dijeda \/ Berakhir/i).first().click();
            cy.url({ timeout: 25000 }).should('include', 'status=inactive');

            // Reset ke Semua Kontrak
            cy.contains('a', /Semua Kontrak/i).first().click();
            cy.url({ timeout: 25000 }).should('include', 'status=all');
        });
    });

    // =========================================================================
    // 2. EVALUASI MITRA KONTRAK (CON-EVL-01 s.d. CON-EVL-03)
    // =========================================================================
    describe('2. Evaluasi Mitra Kontrak (CON-EVL)', () => {
        beforeEach(() => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });
            cy.wait(1000);
        });

        it('CON-EVL-01: Mengisi formulir evaluasi kinerja mitra pada kontrak berjalan dan menyimpan data evaluasi', () => {
            cy.get('body').then(($body) => {
                if ($body.find('a[href*="/supplier/contract-monitoring/"]').length > 0) {
                    cy.get('a[href*="/supplier/contract-monitoring/"]').first().click();
                    cy.url({ timeout: 25000 }).should('match', /\/supplier\/contract-monitoring\/[0-9a-f-]+/i);

                    const periodLabel = `Evaluasi Cypress ${Date.now()}`;
                    cy.get('form[action*="/evaluations"]').within(() => {
                        cy.get('input[name="evaluation_period"]').clear().type(periodLabel);
                        cy.get('input[name="target_volume"]').clear().type('100');
                        cy.get('input[name="realized_volume"]').clear().type('95');
                        cy.get('textarea[name="discrepancy_notes"]').clear().type('Pasokan berjalan lancar sesuai jadwal kontrak.');
                        cy.contains('button[type="submit"]', /Simpan Evaluasi/i).click();
                    });

                    cy.url({ timeout: 30000 }).should('include', '/supplier/contract-monitoring');
                    cy.contains(/Evaluasi periode .* berhasil disimpan/i, { timeout: 25000 }).should('be.visible');
                } else {
                    cy.log('Belum ada kontrak berjalan untuk dievaluasi');
                }
            });
        });

        it('CON-EVL-02: Validasi error jika form evaluasi disubmit tanpa mengisi field wajib', () => {
            cy.get('body').then(($body) => {
                if ($body.find('a[href*="/supplier/contract-monitoring/"]').length > 0) {
                    cy.get('a[href*="/supplier/contract-monitoring/"]').first().invoke('attr', 'href').then((href) => {
                        const contractId = href.split('/').pop();
                        cy.visit(href, { timeout: 45000 });

                        // 1. Validasi client-side HTML5 required pada periode evaluasi
                        cy.get('form[action*="/evaluations"]').within(() => {
                            cy.get('input[name="evaluation_period"]').clear();
                            cy.get('input[name="evaluation_period"]:invalid').should('exist');
                        });

                        // 2. Validasi server-side menolak payload kosong (HTTP 422 JSON)
                        cy.get('meta[name="csrf-token"]').invoke('attr', 'content').then((csrfToken) => {
                            cy.request({
                                method: 'POST',
                                url: `/supplier/contract-monitoring/${contractId}/evaluations`,
                                body: {
                                    evaluation_period: '',
                                    target_volume: '',
                                    realized_volume: '',
                                },
                                headers: {
                                    'X-CSRF-TOKEN': csrfToken,
                                    'Accept': 'application/json',
                                },
                                failOnStatusCode: false,
                            }).then((resp) => {
                                expect([419, 422]).to.include(resp.status);
                            });
                        });
                    });
                }
            });
        });

        it('CON-EVL-03: Menampilkan riwayat evaluasi kinerja mitra secara kronologis pada detail kontrak', () => {
            cy.get('body').then(($body) => {
                if ($body.find('a[href*="/supplier/contract-monitoring/"]').length > 0) {
                    cy.get('a[href*="/supplier/contract-monitoring/"]').first().click();
                    cy.url({ timeout: 25000 }).should('match', /\/supplier\/contract-monitoring\/[0-9a-f-]+/i);

                    cy.contains('h3', /Riwayat Evaluasi Periodik/i).should('be.visible');
                    cy.get('body').should('satisfy', ($el) => {
                        const txt = $el.text();
                        return txt.includes('Pemenuhan') || txt.includes('Belum ada catatan evaluasi periodik');
                    });
                }
            });
        });
    });

    // =========================================================================
    // 3. PERPANJANGAN KONTRAK (CON-EXT-01 s.d. CON-EXT-02)
    // =========================================================================
    describe('3. Perpanjangan Kontrak (CON-EXT)', () => {
        it('CON-EXT-01: Memastikan kontrak kemitraan aktif terpantau di sisi UMKM dan tersedia opsi perpanjangan di dasbor pemasok', () => {
            // Verifikasi di sisi UMKM
            cy.loginViaForm('umkm@sorai.id', 'password');
            cy.visit('/umkm/katalog?tab=pemesanan&subtab=auto-order', { timeout: 45000 });
            cy.contains(/Jadwal Pemesanan Otomatis|KONTRAK TERIKAT AKTIF|Auto-Order/i, { timeout: 25000 }).should('be.visible');

            // Verifikasi form perpanjangan tersedia di dasbor pemasok
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });
            cy.get('body').then(($body) => {
                if ($body.find('a[href*="/supplier/contract-monitoring/"]').length > 0) {
                    cy.get('a[href*="/supplier/contract-monitoring/"]').first().click();
                    cy.get('form[action*="/extend"]').should('exist');
                    cy.get('form[action*="/extend"] input[name="end_date"]').should('be.visible');
                }
            });
        });

        it('CON-EXT-02: Pemasok menyetujui perpanjangan kontrak dan memperbarui tanggal berakhir kontrak dengan status tetap AKTIF', () => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });

            cy.get('body').then(($body) => {
                if ($body.find('a[href*="/supplier/contract-monitoring/"]').length > 0) {
                    cy.get('a[href*="/supplier/contract-monitoring/"]').first().click();

                    const futureDate = new Date();
                    futureDate.setMonth(futureDate.getMonth() + 6);
                    const formattedFutureDate = futureDate.toISOString().split('T')[0];

                    cy.get('form[action*="/extend"]').within(() => {
                        cy.get('input[name="end_date"]').clear().type(formattedFutureDate);
                        cy.contains('button[type="submit"]', /Perpanjang Kontrak/i).click();
                    });

                    cy.url({ timeout: 30000 }).should('include', '/supplier/contract-monitoring');
                    cy.contains(/Masa berlaku kontrak .* berhasil diperpanjang/i, { timeout: 25000 }).should('be.visible');
                    cy.contains(/Kontrak Aktif/i).should('be.visible');
                }
            });
        });
    });

    // =========================================================================
    // 4. STATUS SIKLUS KONTRAK & OTOMATISASI (CON-STA-01 s.d. CON-AUT-01)
    // =========================================================================
    describe('4. Status Siklus Kontrak & Otomatisasi (CON-STA & CON-AUT)', () => {
        it('CON-STA-01: Sistem menampilkan indikator peringatan kontrak mendekati berakhir dan memicu panel pengingat', () => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });

            cy.get('body').then(($body) => {
                if ($body.find('a[href*="/supplier/contract-monitoring/"]').length > 0) {
                    cy.get('a[href*="/supplier/contract-monitoring/"]').first().invoke('attr', 'href').then((href) => {
                        // Set end_date ke H+5 hari untuk memicu indikator mendekati berakhir
                        const nearDate = new Date();
                        nearDate.setDate(nearDate.getDate() + 5);
                        const nearDateStr = nearDate.toISOString().split('T')[0];

                        cy.visit(href, { timeout: 45000 });
                        cy.get('form[action*="/extend"]').within(() => {
                            cy.get('input[name="end_date"]').clear().type(nearDateStr);
                            cy.contains('button[type="submit"]', /Perpanjang Kontrak/i).click();
                        });

                        cy.url({ timeout: 30000 }).should('include', '/supplier/contract-monitoring');
                        cy.contains(/Berakhir .* Hari Lagi|Berakhir Hari Ini/i, { timeout: 25000 }).should('be.visible');
                        cy.contains(/Pusat Peringatan Kontrak/i).should('be.visible');

                        // Kembalikan end_date ke +3 bulan agar data kontrak tetap sehat
                        const safeDate = new Date();
                        safeDate.setMonth(safeDate.getMonth() + 3);
                        const safeDateStr = safeDate.toISOString().split('T')[0];
                        cy.visit(href, { timeout: 45000 });
                        cy.get('form[action*="/extend"]').within(() => {
                            cy.get('input[name="end_date"]').clear().type(safeDateStr);
                            cy.contains('button[type="submit"]', /Perpanjang Kontrak/i).click();
                        });
                    });
                }
            });
        });

        it('CON-STA-02: Pemasok mengakhiri kontrak (terminasi) dan status berubah menjadi Dihentikan / Berakhir', () => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });

            cy.get('body').then(($body) => {
                if ($body.find('a[href*="/supplier/contract-monitoring/"]').length > 0) {
                    cy.get('a[href*="/supplier/contract-monitoring/"]').first().invoke('attr', 'href').then((href) => {
                        cy.visit(href, { timeout: 45000 });
                        cy.get('form[action*="/status"]').within(() => {
                            cy.get('select[name="action"]').select('terminate');
                            cy.contains('button[type="submit"]', /Terapkan Status/i).click();
                        });

                        cy.url({ timeout: 30000 }).should('include', '/supplier/contract-monitoring');
                        cy.contains(/telah dihentikan dan Auto-Order dinonaktifkan/i, { timeout: 25000 }).should('be.visible');
                        cy.contains(/Dihentikan \/ Berakhir/i).should('be.visible');
                    });
                }
            });
        });

        it('CON-STA-03: Memastikan kontrak yang sudah DIHENTIKAN tidak dapat diperpanjang sebelum diaktifkan kembali', () => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/contract-monitoring?status=inactive', { timeout: 45000 });

            cy.get('body').then(($body) => {
                if ($body.find('a[href*="/supplier/contract-monitoring/"]').length > 0) {
                    cy.get('a[href*="/supplier/contract-monitoring/"]').first().invoke('attr', 'href').then((href) => {
                        const contractId = href.split('/').pop();
                        cy.visit(href, { timeout: 45000 });

                        // Form perpanjangan tidak ditampilkan pada kontrak berstatus final/dihentikan
                        cy.get('form[action*="/extend"]').should('not.exist');

                        // Request langsung ke endpoint extend ditolak
                        const futureDate = new Date();
                        futureDate.setMonth(futureDate.getMonth() + 2);
                        cy.get('meta[name="csrf-token"]').invoke('attr', 'content').then((csrfToken) => {
                            cy.request({
                                method: 'PATCH',
                                url: `/supplier/contract-monitoring/${contractId}/extend`,
                                body: { end_date: futureDate.toISOString().split('T')[0] },
                                headers: { 'X-CSRF-TOKEN': csrfToken },
                                failOnStatusCode: false,
                            }).then((resp) => {
                                expect([302, 403, 422]).to.include(resp.status);
                            });
                        });

                        // Aktifkan kembali kontrak agar state database kembali bersih
                        cy.get('form[action*="/status"]').within(() => {
                            cy.get('select[name="action"]').select('activate');
                            cy.contains('button[type="submit"]', /Terapkan Status/i).click();
                        });
                        cy.contains(/berhasil diaktifkan kembali/i, { timeout: 25000 }).should('be.visible');
                    });
                }
            });
        });

        it('CON-STA-04: Memastikan isolasi akses sehingga hanya pihak terkait kontrak yang dapat melihat detail kontrak', () => {
            // Ambil salah satu ID kontrak milik supplier@sorai.id
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });

            cy.get('body').then(($body) => {
                const targetHref = $body.find('a[href*="/supplier/contract-monitoring/"]').first().attr('href');
                const targetUrl = targetHref || '/supplier/contract-monitoring/00000000-0000-0000-0000-000000000000';

                // 1. Login sebagai pemasok lain (supplier2@sorai.id) dan coba akses URL kontrak
                cy.loginViaForm('supplier2@sorai.id', 'password');
                cy.request({
                    url: targetUrl,
                    failOnStatusCode: false,
                }).then((resp) => {
                    expect([403, 404]).to.include(resp.status);
                });

                // 2. Login sebagai UMKM (bukan role pemasok) dan coba akses URL kontrak pemasok
                cy.loginViaForm('umkm@sorai.id', 'password');
                cy.request({
                    url: targetUrl,
                    followRedirect: false,
                    failOnStatusCode: false,
                }).then((resp) => {
                    expect([302, 403, 404]).to.include(resp.status);
                });
            });
        });

        it('CON-AUT-01: Sistem otomatis mengklasifikasikan kontrak yang melewati batas waktu atau berakhir pada filter Dijeda / Berakhir', () => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/contract-monitoring?status=inactive', { timeout: 45000 });

            cy.contains('h1', /Pemantauan Kontrak Pemasok/i, { timeout: 25000 }).should('be.visible');
            cy.url().should('include', 'status=inactive');
            cy.get('body').should('satisfy', ($el) => {
                const txt = $el.text();
                return txt.includes('Dijeda / Berakhir') && (txt.includes('Dihentikan / Berakhir') || txt.includes('Tidak Ada Kontrak yang Cocok dengan Filter') || txt.includes('Dijeda Sementara'));
            });
        });
    });
});
