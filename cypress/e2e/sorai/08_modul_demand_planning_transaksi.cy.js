// cypress/e2e/sorai/08_modul_demand_planning_transaksi.cy.js
// MOD-08: Demand Planning, Inventory EWS, What-If Simulator & Riwayat Transaksi Pemasok

describe('MOD-08: Demand Planning, Inventory EWS & Riwayat Transaksi Pemasok', () => {

    // =========================================================================
    // 1. DEMAND PLANNING, KONTROL STOK EWS & WHAT-IF SIMULATOR
    // =========================================================================
    describe('1. Demand Planning & Inventory EWS (/supplier/supply-planning)', () => {
        beforeEach(() => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/supply-planning', { timeout: 45000 });
            cy.wait(1000);
        });

        it('DMP-SUP-01: Memastikan halaman Perencanaan Kebutuhan menampilkan 4 KPI utama dan 5 tab modul', () => {
            cy.contains('h1', /Perencanaan Kebutuhan & Pasokan/i).should('be.visible');
            cy.contains(/Total Proyeksi 7 Hari/i).should('be.visible');
            cy.contains(/Peringatan Stok \(EWS\)/i).should('be.visible');
            cy.contains(/Saran Order Pengadaan/i).should('be.visible');
            cy.contains(/Akurasi Algoritma/i).should('be.visible');

            cy.contains('button', /Proyeksi Permintaan 7–90 Hari/i).should('be.visible');
            cy.contains('button', /Kontrol Stok & EWS/i).should('be.visible');
            cy.contains('button', /Saran Pengadaan \(PO Otomatis\)/i).should('be.visible');
            cy.contains('button', /Simulator Skenario What-If/i).should('be.visible');
            cy.contains('button', /Respon Kuota Dapur UMKM/i).should('be.visible');
        });

        it('DMP-SUP-02: Kalkulasi ulang proyeksi demand 30 Hari dan 7 Hari via endpoint realtime', () => {
            cy.intercept('POST', '**/supplier/demand-planning/recalculate').as('recalcDemand');

            cy.contains('button', /^30 Hari$/i).click();
            cy.wait('@recalcDemand', { timeout: 30000 }).then((interception) => {
                expect(interception.response.statusCode).to.eq(200);
                expect(interception.response.body.status).to.eq('success');
            });

            cy.contains(/Proyeksi demand dan ambang batas inventori berhasil dikalkulasi ulang|Belum ada produk komoditas/i, { timeout: 20000 }).should('be.visible');
        });

        it('DMP-SUP-03: Tab Kontrol Stok & EWS menampilkan Safety Stock/ROP dan modal Update Stok memperbarui gudang', () => {
            cy.contains('button', /Kontrol Stok & EWS/i).click();
            cy.contains(/Status Fisik Gudang vs Safety Stock & Reorder Point/i).should('be.visible');

            cy.get('body').then(($body) => {
                if ($body.find('button:contains("Update Stok")').length > 0) {
                    cy.intercept('PATCH', '**/supplier/demand-planning/inventory/*').as('updateInv');
                    cy.contains('button', /Update Stok/i).filter(':visible').first().click();
                    cy.get('input[x-model="editingStockQty"]').should('be.visible').clear().type('450');
                    cy.contains('button', /Simpan Stok|Perbarui Stok/i).filter(':visible').first().click();

                    cy.wait('@updateInv', { timeout: 30000 }).its('response.statusCode').should('eq', 200);
                    cy.contains(/Stok gudang berhasil diperbarui/i, { timeout: 20000 }).should('be.visible');
                } else {
                    cy.contains(/Belum Ada Inventori Bahan Baku/i).should('be.visible');
                }
            });
        });

        it('DMP-SUP-04: Tab Saran Pengadaan (PO Otomatis) menampilkan daftar rekomendasi pengadaan hulu', () => {
            cy.contains('button', /Saran Pengadaan \(PO Otomatis\)/i).click();
            cy.contains(/Rekomendasi Pemesanan Bahan Baku ke Petani/i).should('be.visible');
            cy.get('body').should('satisfy', ($el) => {
                const text = $el.text();
                return (
                    text.includes('Semua Stok Bahan Baku Aman') ||
                    text.includes('Rekomendasi Jumlah') ||
                    text.includes('Terbitkan PO Resmi') ||
                    text.includes('PO/SORAI/')
                );
            });
        });

        it('DMP-SUP-05: Simulator Skenario What-If menghitung tambahan buffer stok & modal kerja secara dinamis', () => {
            cy.intercept('POST', '**/supplier/demand-planning/what-if').as('whatIf');

            cy.contains('button', /Simulator Skenario What-If/i).click();
            cy.contains(/Simulator Skenario Fluktuasi & Keterlambatan Pasokan/i).should('be.visible');

            cy.get('input[type="range"][x-model="simDemandShock"]')
                .invoke('val', 40)
                .trigger('input')
                .trigger('change');

            cy.wait('@whatIf', { timeout: 30000 }).then((interception) => {
                expect(interception.response.statusCode).to.eq(200);
                expect(interception.response.body.status).to.eq('success');
            });

            cy.contains(/Simulasi skenario berhasil dijalankan/i, { timeout: 20000 }).should('be.visible');
        });
    });

    // =========================================================================
    // 2. RIWAYAT TRANSAKSI & CETAK INVOICE PEMASOK (TRX-SUP-01 s.d. TRX-SUP-04)
    // =========================================================================
    describe('2. Riwayat Transaksi & Cetak Invoice (/supplier/riwayat-transaksi)', () => {
        beforeEach(() => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/riwayat-transaksi', { timeout: 45000 });
            cy.wait(1000);
        });

        it('TRX-SUP-01: Halaman Riwayat Transaksi menampilkan 2 kartu statistik keuangan dan tabel histori', () => {
            cy.contains('h1', /Riwayat Transaksi Pemasok/i).should('be.visible');
            cy.contains(/Total Uang yang Didapat/i).should('be.visible');
            cy.contains(/Total Belum Dibayar/i).should('be.visible');
            cy.contains('h2', /Histori Seluruh Transaksi/i).should('be.visible');
            cy.get('table').should('be.visible');
        });

        it('TRX-SUP-02: Filter status (Semua, Lunas, Belum Dibayar) dan pencarian invoice/mitra bekerja akurat', () => {
            cy.contains('a', /^Lunas \(/i).click();
            cy.url().should('include', 'status=paid');

            cy.contains('a', /^Belum Dibayar \(/i).click();
            cy.url().should('include', 'status=unpaid');

            cy.contains('a', /^Semua \(/i).click();
            cy.url().should('include', 'status=all');

            cy.get('input[name="search"]').clear().type('INV-TIDAK-ADA-999');
            cy.contains('button', /^Cari$/i).click();
            cy.contains(/Tidak ada riwayat transaksi/i).should('be.visible');
        });

        it('TRX-SUP-03: Klik Detail pada transaksi membuka modal rincian invoice, komoditas & data UMKM', () => {
            cy.get('body').then(($body) => {
                if ($body.find('button:contains("Detail")').length > 0) {
                    cy.contains('button', /^Detail$/i).first().click();
                    cy.contains(/Detail Lengkap Transaksi/i).should('be.visible');
                    cy.contains(/Status Pembayaran/i).should('be.visible');
                    cy.contains(/Komoditas & Pengiriman/i).should('be.visible');
                    cy.get('[role="dialog"] button').first().click();
                } else {
                    cy.contains(/Tidak ada riwayat transaksi/i).should('be.visible');
                }
            });
        });

        it('TRX-SUP-04: Tombol Cetak Rekap dan Cetak Faktur Invoice memicu jendela pratinjau dokumen cetak', () => {
            cy.window().then((win) => {
                const fakePopup = {
                    document: {
                        open: cy.stub(),
                        write: cy.stub().as('printWrite'),
                        close: cy.stub(),
                    },
                    focus: cy.stub(),
                    print: cy.stub(),
                };
                cy.stub(win, 'open').returns(fakePopup).as('windowOpen');
            });

            cy.contains('button', /Cetak Rekap/i).click();
            cy.get('@windowOpen').should('have.been.calledOnce');
            cy.get('@printWrite').should('have.been.calledWithMatch', /REKAPITULASI TRANSAKSI/);

            cy.get('body').then(($body) => {
                if ($body.find('button[title="Cetak Faktur Invoice Resmi"]').length > 0) {
                    cy.get('button[title="Cetak Faktur Invoice Resmi"]').first().click();
                    cy.get('@windowOpen').should('have.been.calledTwice');
                    cy.get('@printWrite').should('have.been.calledWithMatch', /FAKTUR INVOICE RESMI/);
                }
            });
        });
    });

});

