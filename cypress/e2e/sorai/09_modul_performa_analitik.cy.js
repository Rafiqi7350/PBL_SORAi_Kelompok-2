// cypress/e2e/sorai/09_modul_performa_analitik.cy.js
// MOD-09: Performa Pemasok & Dasbor Analitik Pengadaan UMKM
// Total 6 Kondisi Pengujian (PRF-SUP-01 s.d. ANL-EXP-01)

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

describe('MOD-09: Performa Pemasok & Dasbor Analitik Pengadaan UMKM', () => {

    // =========================================================================
    // 1. PERFORMA PEMASOK (PRF-SUP-01 s.d. PRF-SUP-02)
    // =========================================================================
    describe('1. Performa Pemasok (PRF-SUP)', () => {
        it('PRF-SUP-01: Menampilkan metrik kinerja pemasok (OTD/OTIF, tingkat pemenuhan, dan rating rata-rata)', () => {
            // 1. Verifikasi KPI pada dasbor pemasok
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/dashboard', { timeout: 45000 });
            cy.wait(1000);

            cy.contains('h1', /Dasbor Operasional & Kemitraan/i, { timeout: 25000 }).should('be.visible');
            cy.contains(/Total Omset Diterima/i).should('be.visible');
            cy.contains(/Pesanan Diproses/i).should('be.visible');
            cy.contains(/Total Stok Terjual/i).should('be.visible');
            cy.contains(/Tingkat Pemenuhan/i).should('be.visible');

            // 2. Verifikasi metrik Kepatuhan SLA (OTD) di pemantauan kontrak
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });
            cy.contains(/Kepatuhan SLA \(OTD\)/i, { timeout: 25000 }).should('be.visible');
        });

        it('PRF-SUP-02: Metrik ketepatan pengiriman (OTD/OTIF) pemasok dapat dikalkulasi ulang secara dinamis', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            cy.visit('/umkm/katalog', { timeout: 45000 });
            cy.wait(1500);

            // Ambil supplierId pertama dari halaman katalog jika tersedia, lalu uji endpoint recalculate-performance
            cy.window().then((win) => {
                cy.document().then((doc) => {
                    const html = doc.documentElement.innerHTML;
                    const match = html.match(/supplierScores\s*:\s*\{\s*['"]([0-9a-f-]+)['"]/i);
                    if (match && match[1]) {
                        const supplierId = match[1];
                        cy.get('meta[name="csrf-token"]').invoke('attr', 'content').then((csrfToken) => {
                            cy.request({
                                method: 'POST',
                                url: `/umkm/suppliers/${supplierId}/recalculate-performance`,
                                headers: {
                                    'X-CSRF-TOKEN': csrfToken,
                                    'Accept': 'application/json',
                                },
                            }).then((resp) => {
                                expect(resp.status).to.eq(200);
                                expect(resp.body.status).to.eq('success');
                                expect(resp.body.data).to.have.property('final_score');
                                expect(resp.body.data.metrics_summary).to.have.property('otd_rate');
                            });
                        });
                    } else {
                        cy.log('Belum ada data supplierScores pada halaman katalog');
                    }
                });
            });
        });
    });

    // =========================================================================
    // 2. DASBOR ANALITIK & EKSPOR UMKM (ANL-UMK-01 s.d. ANL-EXP-01)
    // =========================================================================
    describe('2. Dasbor Analitik & Ekspor Laporan UMKM (ANL-UMK & ANL-EXP)', () => {
        beforeEach(() => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            cy.visit('/umkm/katalog?tab=dashboard', { timeout: 45000 });
            cy.wait(1500);
        });

        it('ANL-UMK-01: Menampilkan grafik total pengeluaran dan realisasi pengadaan bahan baku UMKM per bulan', () => {
            cy.contains('h2', /Analisis Pengadaan/i, { timeout: 25000 }).should('be.visible');
            cy.contains(/Total Pengeluaran Bulan Ini/i).should('be.visible');
            cy.contains(/Pesanan Aktif/i).should('be.visible');
            cy.contains(/Total Diterima/i).should('be.visible');
            cy.contains(/Ketepatan Waktu Kirim/i).should('be.visible');
            cy.contains(/Tren Pengadaan & Realisasi Pasokan/i).should('be.visible');

            // Verifikasi endpoint analitik JSON mengembalikan status sukses
            cy.request('/umkm/dashboard/analytics').then((resp) => {
                expect(resp.status).to.eq(200);
                expect(resp.body.success).to.eq(true);
            });
        });

        it('ANL-UMK-02: Menyaring tampilan grafik analitik pengadaan antara Volume (Kg) dan Biaya (Rp) secara sinkron', () => {
            cy.get('[x-show="activeTab === \'dashboard\'"]', { timeout: 25000 }).should('be.visible').within(() => {
                cy.contains('h3', /Tren Pengadaan & Realisasi Pasokan/i).should('be.visible');

                // Klik filter Biaya (Rp)
                cy.contains('button', /Biaya \(Rp\)/i).click();
                cy.contains('button', /Biaya \(Rp\)/i).should('have.class', 'bg-[#ea580c]');
                cy.get('svg').invoke('text').should('include', '15jt');

                // Klik kembali filter Volume (Kg)
                cy.contains('button', /Volume \(Kg\)/i).click();
                cy.contains('button', /Volume \(Kg\)/i).should('have.class', 'bg-[#ea580c]');
                cy.get('svg').invoke('text').should('include', '500kg');

                // Verifikasi widget Distribusi Kontrak tampil
                cy.contains('h3', /Distribusi Kontrak/i).should('be.visible');
            });
        });

        it('ANL-UMK-03: Menampilkan daftar riwayat transaksi, komoditas, dan pemasok beserta status pembayaran & rating', () => {
            cy.get('[x-show="activeTab === \'dashboard\'"]', { timeout: 25000 }).should('be.visible').within(() => {
                cy.contains('h3', /Riwayat & Status Transaksi Dapur/i).should('be.visible');

                cy.get('table thead').first().within(() => {
                    cy.contains(/ID Transaksi/i).should('exist');
                    cy.contains(/Pemasok/i).should('exist');
                    cy.contains(/Komoditas/i).should('exist');
                    cy.contains(/Total Tagihan/i).should('exist');
                    cy.contains(/Status Bayar/i).should('exist');
                    cy.contains(/Ulasan Rating/i).should('exist');
                });
            });
        });

        it('ANL-EXP-01: UMKM dapat mencetak / mengekspor faktur laporan transaksi ke format PDF', () => {
            cy.get('[x-show="activeTab === \'dashboard\'"]', { timeout: 25000 }).should('be.visible').then(($dash) => {
                cy.wrap($dash).contains('h3', /Riwayat & Status Transaksi Dapur/i).should('be.visible');

                const invoiceBtns = $dash.find('button:contains("Faktur Invoice")');
                if (invoiceBtns.length > 0) {
                    cy.window().then((win) => {
                        const fakePopup = {
                            focus: cy.stub(),
                            print: cy.stub(),
                            close: cy.stub(),
                            document: {
                                open: cy.stub(),
                                write: cy.stub(),
                                close: cy.stub(),
                            },
                        };
                        cy.stub(win, 'open').returns(fakePopup).as('openPrintWindow');
                    });

                    cy.wrap($dash).contains('button', /Faktur Invoice/i).filter(':visible').first().click();
                    cy.get('@openPrintWindow').should('have.been.calledOnce');
                } else {
                    cy.wrap($dash).contains(/Belum Ada Riwayat Transaksi/i).should('be.visible');
                }
            });
        });
    });
});
