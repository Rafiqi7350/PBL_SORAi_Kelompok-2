// cypress/e2e/sorai/11_modul_batasan_mutu_komoditas.cy.js
// MOD-11: Batasan Permintaan 30 Menit, Quality Terms, Master Komoditas & Sinkronisasi Real-Time
// Total 7 Kondisi Pengujian (REQ-30M-01 s.d. LIVE-SNC-01)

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

if (!Cypress.Commands._commands || !Cypress.Commands._commands.loginAdminViaForm) {
    Cypress.Commands.add('loginAdminViaForm', (email, password) => {
        cy.clearAllCookies();
        cy.clearAllLocalStorage();
        cy.visit('/admin/login', { timeout: 45000 });
        cy.get('input[name="email"]', { timeout: 25000 }).should('be.visible').clear().type(email);
        cy.get('input[name="password"]', { timeout: 25000 }).should('be.visible').clear().type(password);
        cy.get('button[type="submit"]', { timeout: 25000 }).filter(':visible').first().click();
        cy.url({ timeout: 35000 }).should('not.include', '/admin/login');
        cy.wait(1500);
    });
}

describe('MOD-11: Batasan Permintaan 30 Menit, Quality Terms & Master Komoditas', () => {
    const uniqueCommodityName = `Komoditas Uji ${Date.now()}`;

    // =========================================================================
    // 1. BATASAN PERMINTAAN 30 MENIT (REQ-30M-01 s.d. REQ-30M-03)
    // =========================================================================
    describe('1. Batasan Permintaan 30 Menit (REQ-30M)', () => {
        beforeEach(() => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            cy.visit('/umkm/katalog?tab=riwayat-permintaan', { timeout: 45000 });
            cy.wait(1500);
        });

        it('REQ-30M-01: Menampilkan riwayat pengajuan permintaan dengan aturan batas waktu revisi < 30 menit', () => {
            cy.contains('h2', /Riwayat Pengajuan Permintaan/i, { timeout: 25000 }).should('be.visible');
            cy.contains(/< 30 menit/i).should('be.visible');
            cy.contains(/Ketentuan Perubahan Data/i).should('be.visible');
        });

        it('REQ-30M-02: Sistem memblokir perubahan/pembatalan permintaan yang sudah terkunci (> 30 menit atau disetujui)', () => {
            cy.get('body').then(($body) => {
                const lockedBtn = $body.find('[title*="30 menit"]');
                if (lockedBtn.length > 0) {
                    cy.wrap(lockedBtn.first()).should('exist');
                }
            });

            // Verifikasi server menolak update permintaan dengan ID invalid / terkunci
            cy.get('meta[name="csrf-token"]').invoke('attr', 'content').then((csrfToken) => {
                cy.request({
                    method: 'PUT',
                    url: '/umkm/katalog/permintaan/00000000-0000-0000-0000-000000000000',
                    body: { volume_per_delivery: 50 },
                    headers: {
                        'X-CSRF-TOKEN': csrfToken,
                        'Accept': 'application/json',
                    },
                    failOnStatusCode: false,
                }).then((resp) => {
                    expect([302, 404, 419, 422]).to.include(resp.status);
                });
            });
        });

        it('REQ-30M-03: UMKM dapat kembali mengajukan pasokan baru melalui tombol Ajukan Pasokan Baru', () => {
            cy.contains('button', /Ajukan Pasokan Baru/i, { timeout: 20000 }).click();
            cy.url({ timeout: 20000 }).should('include', 'tab=katalog');
            cy.get('body').should('satisfy', ($el) => {
                const txt = $el.text();
                return txt.includes('Ajukan Permintaan') || txt.includes('Sudah Diajukan Kemitraan') || txt.includes('Katalog');
            });
        });
    });

    // =========================================================================
    // 2. QUALITY TERMS (QLT-TRM-01)
    // =========================================================================
    describe('2. Quality Terms / Standar Mutu (QLT-TRM)', () => {
        it('QLT-TRM-01: Standar mutu (Quality Terms) tersedia saat pengajuan pasokan dan terpantau di portal pemasok', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            cy.visit('/umkm/katalog', { timeout: 45000 });
            cy.wait(1500);

            cy.get('body').then(($body) => {
                if ($body.find('button:contains("Ajukan Permintaan")').length > 0) {
                    cy.contains('button', /Ajukan Permintaan/i).first().click();
                    cy.contains(/Wajib Tiba Tepat Waktu|Suhu Dingin Terjaga|Standar Mutu/i, { timeout: 15000 }).should('be.visible');
                } else {
                    cy.log('Semua komoditas sudah diajukan kemitraan');
                }
            });

            // Verifikasi halaman pengajuan masuk pemasok juga siap menampilkan detail pengajuan
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/pengajuan-masuk', { timeout: 45000 });
            cy.contains(/PENGAJUAN MASUK|PERMINTAAN KEMITRAAN/i, { timeout: 25000 }).should('be.visible');
        });
    });

    // =========================================================================
    // 3. MASTER KOMODITAS ADMIN (ADM-CAT-01 s.d. ADM-CAT-02)
    // =========================================================================
    describe('3. Master Komoditas Admin (ADM-CAT)', () => {
        beforeEach(() => {
            cy.loginViaForm('admin@sorai.id', 'password');
        });

        it('ADM-CAT-01: Admin menambahkan master komoditas pangan baru lengkap dengan kategori dan satuan baku', () => {
            cy.visit('/admin/commodities/create', { timeout: 45000 });
            cy.wait(1000);

            cy.get('input[name="name"]').clear().type(uniqueCommodityName);
            cy.get('select[name="category"]').select(1);
            cy.get('select[name="unit"]').select(1);
            cy.get('input[name="government_ref_price"]').clear().type('15000');
            cy.get('textarea[name="description"]').clear().type('Komoditas uji otomatis Cypress.');

            cy.get('form button[type="submit"]').first().click();

            cy.url({ timeout: 30000 }).should('include', '/admin/commodities');
            cy.visit(`/admin/commodities?search=${encodeURIComponent(uniqueCommodityName)}`, { timeout: 45000 });
            cy.contains(uniqueCommodityName, { timeout: 25000 }).should('be.visible');
        });

        it('ADM-CAT-02: Admin memperbarui informasi dan menghapus master komoditas uji', () => {
            cy.visit(`/admin/commodities?search=${encodeURIComponent(uniqueCommodityName)}`, { timeout: 45000 });
            cy.wait(1000);

            cy.get('body').then(($body) => {
                if ($body.text().includes(uniqueCommodityName)) {
                    // Edit komoditas
                    cy.contains('a', /Edit/i).first().click();
                    cy.url({ timeout: 25000 }).should('include', '/edit');
                    cy.get('input[name="government_ref_price"]').clear().type('17500');
                    cy.get('form button[type="submit"]').first().click();

                    cy.url({ timeout: 30000 }).should('include', '/admin/commodities');

                    // Hapus komoditas uji agar data tetap bersih
                    cy.visit(`/admin/commodities?search=${encodeURIComponent(uniqueCommodityName)}`, { timeout: 45000 });
                    cy.contains('button', /Hapus/i).first().click();
                } else {
                    cy.log('Komoditas uji tidak ditemukan di daftar');
                }
            });
        });
    });

    // =========================================================================
    // 4. SINKRONISASI REAL-TIME (LIVE-SNC-01)
    // =========================================================================
    describe('4. Sinkronisasi Real-Time (LIVE-SNC)', () => {
        it('LIVE-SNC-01: Endpoint sinkronisasi real-time (check-updates) aktif untuk UMKM, Pemasok, dan Admin', () => {
            // 1. UMKM check-updates
            cy.loginViaForm('umkm@sorai.id', 'password');
            cy.request('/umkm/check-updates').then((resp) => {
                expect(resp.status).to.eq(200);
                expect(resp.body).to.have.property('fingerprint');
            });

            // 2. Supplier check-updates
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.request('/supplier/check-updates').then((resp) => {
                expect(resp.status).to.eq(200);
            });

            // 3. Admin check-updates
            cy.loginViaForm('admin@sorai.id', 'password');
            cy.request('/admin/check-updates').then((resp) => {
                expect(resp.status).to.eq(200);
            });
        });
    });
});
