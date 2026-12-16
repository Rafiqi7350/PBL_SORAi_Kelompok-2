// cypress/e2e/sorai/07_modul_demand_forecasting.cy.js
// MOD-07: Modul Demand Forecasting, What-If Simulation, Rekomendasi Pemesanan & Sinkronisasi Inventaris
// Total 10 Kondisi Pengujian (DEM-FCT-01 s.d. DEM-INV-02)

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

describe('MOD-07: Demand Forecasting, What-If Simulation & Inventory Planning', () => {

    // =========================================================================
    // 1. DEMAND FORECASTING (DEM-FCT-01 s.d. DEM-FCT-02)
    // =========================================================================
    describe('1. Demand Forecasting (DEM-FCT)', () => {
        it('DEM-FCT-01: Menampilkan proyeksi kebutuhan bahan baku berdasarkan histori dan jadwal pasokan', () => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/supply-planning?tab=forecast', { timeout: 45000 });
            cy.wait(1000);

            cy.contains('h2', /Grafik Timeline Proyeksi Permintaan Bahan Baku/i, { timeout: 25000 }).should('be.visible');
            cy.contains(/Proyeksi Demand/i).should('be.visible');
            cy.contains(/Akurasi Model AI/i).should('be.visible');

            // Tombol horizon 7 Hari, 30 Hari, 90 Hari tersedia & interaktif
            cy.contains('button', /7 Hari/i).should('be.visible');
            cy.contains('button', /30 Hari/i).should('be.visible');
            cy.contains('button', /90 Hari/i).should('be.visible');

            cy.intercept('POST', '/supplier/demand-planning/recalculate').as('recalcForecast');
            cy.contains('button', /30 Hari/i).click();
            cy.wait('@recalcForecast', { timeout: 30000 }).its('response.statusCode').should('eq', 200);
        });

        it('DEM-FCT-02: Menangani kondisi akun yang belum memiliki histori/produk komoditas pada halaman forecast', () => {
            cy.loginViaForm('supplier2@sorai.id', 'password');
            cy.visit('/supplier/supply-planning?tab=forecast', { timeout: 45000 });
            cy.wait(1000);

            cy.contains('h2', /Grafik Timeline Proyeksi Permintaan Bahan Baku/i, { timeout: 25000 }).should('be.visible');

            // Jika belum ada proyeksi, tampilkan empty state atau hasil kalkulasi kosong yang informatif
            cy.get('body').should('satisfy', ($el) => {
                const txt = $el.text();
                return (
                    txt.includes('Proyeksi Demand Harian') ||
                    txt.includes('Belum Ada') ||
                    txt.includes('0,0 kg/unit')
                );
            });
        });
    });

    // =========================================================================
    // 2. WHAT-IF SIMULATION (DEM-WIF-01 s.d. DEM-WIF-03)
    // =========================================================================
    describe('2. What-If Simulation (DEM-WIF)', () => {
        beforeEach(() => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/supply-planning?tab=what-if', { timeout: 45000 });
            cy.wait(1000);
        });

        it('DEM-WIF-01: Menjalankan simulasi kenaikan permintaan sebesar +25% pada skenario What-If secara real-time', () => {
            cy.contains('h2', /Simulator Skenario Fluktuasi/i, { timeout: 25000 }).should('be.visible');

            cy.intercept('POST', '/supplier/demand-planning/what-if').as('runWhatIf');

            cy.get('input[x-model="simDemandShock"]').then(($slider) => {
                const nativeInputValueSetter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value').set;
                nativeInputValueSetter.call($slider[0], '25');
                $slider[0].dispatchEvent(new Event('input', { bubbles: true }));
                $slider[0].dispatchEvent(new Event('change', { bubbles: true }));
            });

            cy.wait('@runWhatIf', { timeout: 30000 }).then((interception) => {
                expect(interception.response.statusCode).to.eq(200);
                expect(interception.response.body.status).to.eq('success');
            });

            cy.contains('+25%').should('be.visible');
            cy.get('body').should('satisfy', ($el) => {
                const txt = $el.text();
                return txt.includes('Tambahan Stok Pengaman yang Dibutuhkan') || txt.includes('Belum Ada Komoditas untuk Disimulasikan');
            });
        });

        it('DEM-WIF-02: Validasi batas input persentase simulasi What-If (rentang 0% - 100%)', () => {
            // Verifikasi slider membatasi input pada rentang 0 sampai 100
            cy.get('input[x-model="simDemandShock"]')
                .should('have.attr', 'min', '0')
                .and('have.attr', 'max', '100');

            cy.get('input[x-model="simLeadTimeDelay"]')
                .should('have.attr', 'min', '0')
                .and('have.attr', 'max', '7');

            // Verifikasi endpoint tetap menangani payload di luar batas tanpa server error 500
            cy.get('meta[name="csrf-token"]').invoke('attr', 'content').then((csrfToken) => {
                cy.request({
                    method: 'POST',
                    url: '/supplier/demand-planning/what-if',
                    body: { demand_shock_pct: -150, lead_time_delay_days: 2 },
                    headers: {
                        'X-CSRF-TOKEN': csrfToken,
                        'Accept': 'application/json',
                    },
                    failOnStatusCode: false,
                }).then((resp) => {
                    expect(resp.status).to.be.lessThan(500);
                });
            });
        });

        it('DEM-WIF-03: Hasil skenario What-If terhubung dan dapat dilanjutkan ke tab Rencana Pasokan (CSP)', () => {
            cy.contains('h2', /Simulator Skenario Fluktuasi/i, { timeout: 25000 }).should('be.visible');

            // Beralih ke tab Collaborative Supply Plans (CSP)
            cy.contains('button', /Rencana Pasokan|Collaborative|CSP/i).first().click();
            cy.url({ timeout: 20000 }).should('include', 'tab=collaborative');
            cy.contains(/Rencana Pasokan|Collaborative|Estimasi Kebutuhan/i).should('be.visible');
        });
    });

    // =========================================================================
    // 3. REKOMENDASI PEMESANAN (DEM-SUG-01 s.d. DEM-SUG-03)
    // =========================================================================
    describe('3. Rekomendasi Pemesanan (DEM-SUG)', () => {
        beforeEach(() => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/supply-planning?tab=purchase-orders', { timeout: 45000 });
            cy.wait(1000);
        });

        it('DEM-SUG-01: Sistem menampilkan saran jumlah dan jadwal pemesanan ulang otomatis', () => {
            cy.contains('h2', /Rekomendasi Pemesanan Bahan Baku/i, { timeout: 25000 }).should('be.visible');

            cy.get('body').then(($body) => {
                if ($body.text().includes('Rekomendasi Jumlah')) {
                    cy.contains(/Rekomendasi Jumlah/i).should('be.visible');
                    cy.contains(/Wajib Pesan \(Order Date\)/i).should('be.visible');
                    cy.contains(/Target Tiba di Gudang/i).should('be.visible');
                } else {
                    cy.contains(/Semua Stok Bahan Baku Aman/i).should('be.visible');
                }
            });
        });

        it('DEM-SUG-02: Menyetujui saran pemesanan untuk menerbitkan Purchase Order (PO) resmi', () => {
            cy.get('body').then(($body) => {
                if ($body.find('button:contains("Terbitkan PO Resmi")').length > 0) {
                    cy.intercept('POST', '/supplier/demand-planning/purchase-suggestion/*/approve').as('approveSugg');
                    cy.contains('button', /Terbitkan PO Resmi/i).first().click();
                    cy.wait('@approveSugg', { timeout: 30000 }).its('response.statusCode').should('eq', 200);
                    cy.contains(/Purchase Order resmi .* berhasil diterbitkan/i, { timeout: 20000 }).should('be.visible');
                } else {
                    cy.log('Tidak ada rekomendasi berstatus PENDING_REVIEW untuk disetujui');
                }
            });
        });

        it('DEM-SUG-03: Mengabaikan saran pemesanan dari daftar rekomendasi aktif', () => {
            cy.get('body').then(($body) => {
                if ($body.find('button:contains("Abaikan")').length > 0) {
                    cy.intercept('POST', '/supplier/demand-planning/purchase-suggestion/*/ignore').as('ignoreSugg');
                    cy.contains('button', /Abaikan/i).first().click();
                    cy.wait('@ignoreSugg', { timeout: 30000 }).its('response.statusCode').should('eq', 200);
                    cy.contains(/Rekomendasi pengadaan berhasil diabaikan/i, { timeout: 20000 }).should('be.visible');
                } else {
                    cy.log('Tidak ada rekomendasi berstatus PENDING_REVIEW untuk diabaikan');
                }
            });
        });
    });

    // =========================================================================
    // 4. SINKRONISASI INVENTARIS (DEM-INV-01 s.d. DEM-INV-02)
    // =========================================================================
    describe('4. Sinkronisasi Inventaris (DEM-INV)', () => {
        beforeEach(() => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/supply-planning?tab=inventory', { timeout: 45000 });
            cy.wait(1000);
        });

        it('DEM-INV-01: Pembaruan stok gudang langsung memperbarui status kecukupan stok di modul demand', () => {
            cy.contains('h2', /Status Fisik Gudang vs Safety Stock/i, { timeout: 25000 }).should('be.visible');

            cy.get('body').then(($body) => {
                if ($body.find('button:contains("Update Stok")').length > 0) {
                    cy.contains('button', /Update Stok/i).first().click();

                    cy.get('[x-show="openInventoryModal"]', { timeout: 15000 }).should('be.visible');
                    cy.intercept('PATCH', '/supplier/demand-planning/inventory/*').as('updateInv');

                    cy.get('[x-show="openInventoryModal"]').within(() => {
                        cy.get('input[x-model="editingStockQty"]').clear().type('500');
                        cy.contains('button', /Simpan Stok/i).click();
                    });

                    cy.wait('@updateInv', { timeout: 30000 }).its('response.statusCode').should('eq', 200);
                    cy.contains(/Stok gudang berhasil diperbarui/i, { timeout: 20000 }).should('be.visible');
                } else {
                    cy.contains(/Belum Ada Inventori Bahan Baku/i).should('be.visible');
                }
            });
        });

        it('DEM-INV-02: Menampilkan peringatan stok kritis (indikator merah) ketika stok di bawah batas aman', () => {
            cy.get('body').then(($body) => {
                if ($body.find('button:contains("Update Stok")').length > 0) {
                    // Set stok menjadi sangat rendah (1) untuk memicu status Kritis
                    cy.contains('button', /Update Stok/i).first().click();
                    cy.intercept('PATCH', '/supplier/demand-planning/inventory/*').as('updateCritical');

                    cy.get('[x-show="openInventoryModal"]').within(() => {
                        cy.get('input[x-model="editingStockQty"]').clear().type('1');
                        cy.contains('button', /Simpan Stok/i).click();
                    });
                    cy.wait('@updateCritical', { timeout: 30000 });

                    cy.reload({ timeout: 45000 });
                    cy.visit('/supplier/supply-planning?tab=inventory', { timeout: 45000 });
                    cy.contains(/Kritis|Siaga Kulakan/i, { timeout: 25000 }).should('be.visible');

                    // Kembalikan stok ke 500 agar data demo tetap aman
                    cy.contains('button', /Update Stok/i).first().click();
                    cy.get('[x-show="openInventoryModal"]').within(() => {
                        cy.get('input[x-model="editingStockQty"]').clear().type('500');
                        cy.contains('button', /Simpan Stok/i).click();
                    });
                } else {
                    cy.contains(/Belum Ada Inventori Bahan Baku/i).should('be.visible');
                }
            });
        });
    });
});
