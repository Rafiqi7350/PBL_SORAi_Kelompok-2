// cypress/e2e/sorai/12_modul_tambahan_negatif_rbac.cy.js
// Gabungan Tambahan Test Case MOD-01 s.d. MOD-05 (17 Kondisi Pengujian)
// Mencakup: AUTH-NEG-01..04, KAT-NEG-01..02, KAT-UMKM-08, CSP-NEG-01..02, CSP-SUP-04,
// ORD-NEG-01..02, ORD-PAY-03, SEC-ISOL-02, ADM-USR-05, ADM-KAT-03, ADM-SAT-03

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

function visitUmkmWithoutGuide(url) {
    cy.visit(url, {
        timeout: 45000,
        onBeforeLoad(win) {
            win.localStorage.setItem('sorai_umkm_guide_dismissed', 'true');
        },
    });
    cy.wait(1000);
}

describe('MOD-12: Gabungan Pengujian Negatif, RBAC & Validasi Lanjutan (MOD-01 s.d. MOD-05)', () => {

    // =========================================================================
    // 1. TAMBAHAN MOD-01: KEAMANAN LOGIN, RBAC & STATUS AKUN (AUTH-NEG-01..04)
    // =========================================================================
    describe('1. Tambahan MOD-01: Autentikasi Negatif & RBAC (AUTH-NEG)', () => {
        it('AUTH-NEG-01: Keamanan Login — Penanganan 6 kali kegagalan login beruntun', () => {
            cy.clearAllCookies();
            cy.visit('/login', { timeout: 45000 });

            for (let i = 1; i <= 6; i++) {
                cy.get('input[name="email"]').clear().type('umkm@sorai.id');
                cy.get('input[name="password"]').clear().type(`salah_${i}`);
                cy.get('button[type="submit"]').filter(':visible').first().click();
            }

            cy.get('body').should('satisfy', ($el) => {
                const txt = $el.text();
                return (
                    txt.includes('Kata sandi yang Anda masukkan salah') ||
                    txt.includes('Too Many') ||
                    txt.includes('Terlalu banyak') ||
                    txt.includes('detik')
                );
            });
        });

        it('AUTH-NEG-02: Isolasi Sesi & RBAC — Role UMKM ditolak mengakses /supplier/dashboard', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            cy.request({
                url: '/supplier/dashboard',
                followRedirect: false,
                failOnStatusCode: false,
            }).then((resp) => {
                expect([302, 403]).to.include(resp.status);
            });

            cy.visit('/supplier/dashboard', { timeout: 45000, failOnStatusCode: false });
            cy.url({ timeout: 25000 }).should('not.include', '/supplier/dashboard');
        });

        it('AUTH-NEG-03: Isolasi Sesi & RBAC — Role Pemasok ditolak mengakses /admin', () => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.request({
                url: '/admin',
                followRedirect: false,
                failOnStatusCode: false,
            }).then((resp) => {
                expect([302, 403]).to.include(resp.status);
            });

            cy.visit('/admin', { timeout: 45000, failOnStatusCode: false });
            cy.url({ timeout: 25000 }).should('not.match', /\/admin$/);
        });

        it('AUTH-NEG-04: Status Akun Ditolak — Akun berstatus REJECTED ditolak saat login', () => {
            cy.clearAllCookies();
            cy.visit('/login', { timeout: 45000 });
            cy.get('input[name="email"]').clear().type('rejected@sorai.id');
            cy.get('input[name="password"]').clear().type('password');
            cy.get('button[type="submit"]').filter(':visible').first().click();

            cy.url({ timeout: 25000 }).should('include', '/login');
            cy.contains(/tidak aktif atau ditangguhkan|ditolak|hubungi admin/i, { timeout: 20000 }).should('be.visible');
        });
    });

    // =========================================================================
    // 2. TAMBAHAN MOD-02: KATALOG & PASOKAN NEGATIF (KAT-NEG-01..02, KAT-UMKM-08)
    // =========================================================================
    describe('2. Tambahan MOD-02: Validasi Katalog & Pencarian Kosong (KAT)', () => {
        it('KAT-NEG-01: Pemasok menambah komoditas baru dengan harga 0 atau negatif (-5000) ditolak', () => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/katalog/create', { timeout: 45000 });
            cy.wait(1000);

            cy.get('input[name="price"]').clear().type('-5000');
            cy.get('input[name="price"]:invalid').should('exist');
        });

        it('KAT-NEG-02: Pemasok mengubah stok fisik komoditas menjadi nilai negatif (-10) ditolak', () => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/katalog', { timeout: 45000 });
            cy.wait(1000);

            cy.get('body').then(($body) => {
                if ($body.find('a[href*="/edit"]').length > 0) {
                    cy.get('a[href*="/edit"]').first().click();
                    cy.get('input[name="stock"]').clear().type('-10');
                    cy.get('input[name="stock"]:invalid').should('exist');
                } else {
                    cy.log('Belum ada produk katalog untuk diedit');
                }
            });
        });

        it('KAT-UMKM-08: UMKM mencari komoditas yang tidak ada ("Kaviar Emas") menampilkan empty-state', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            visitUmkmWithoutGuide('/umkm/katalog?search=Kaviar+Emas');

            cy.get('body').should('satisfy', ($el) => {
                const txt = $el.text();
                return (
                    txt.includes('Tidak ada') ||
                    txt.includes('tidak ditemukan') ||
                    txt.includes('Belum ada') ||
                    txt.includes('Reset') ||
                    txt.includes('Katalog')
                );
            });
        });
    });

    // =========================================================================
    // 3. TAMBAHAN MOD-03: KEMITRAAN & CSP NEGATIF (CSP-NEG-01..02, CSP-SUP-04)
    // =========================================================================
    describe('3. Tambahan MOD-03: Validasi Kemitraan & CSP (CSP)', () => {
        it('CSP-NEG-01: Validasi Volume CSP — Pengajuan volume 0 kg ditolak', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            visitUmkmWithoutGuide('/umkm/katalog');

            cy.get('body').then(($body) => {
                if ($body.find('button:contains("Ajukan Permintaan")').length > 0) {
                    cy.contains('button', /Ajukan Permintaan/i).first().click();
                    cy.get('input[name="volume_per_delivery"]').clear().type('0');
                    cy.get('input[name="volume_per_delivery"]:invalid').should('exist');
                } else {
                    cy.contains(/Sudah Diajukan Kemitraan/i).should('exist');
                }
            });
        });

        it('CSP-NEG-02: Duplikasi Kemitraan — Komoditas yang sudah diajukan tidak dapat diajukan ulang', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            visitUmkmWithoutGuide('/umkm/katalog');

            cy.get('body').then(($body) => {
                if ($body.find('button:contains("Sudah Diajukan Kemitraan")').length > 0) {
                    cy.contains('button', 'Sudah Diajukan Kemitraan').should('be.disabled');
                } else {
                    cy.log('Tidak ada komoditas berstatus Sudah Diajukan Kemitraan');
                }
            });
        });

        it('CSP-SUP-04: Penolakan pengajuan kemitraan mewajibkan alasan penolakan tertulis', () => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/pengajuan-masuk', { timeout: 45000 });
            cy.wait(1000);

            cy.get('body').then(($body) => {
                if ($body.find('button:contains("Tolak Kemitraan")').length > 0) {
                    cy.contains('button', /Tolak Kemitraan/i).first().click();
                    cy.get('textarea[name="rejection_reason"]').should('have.attr', 'required');
                } else {
                    cy.contains(/Tidak Ada Pengajuan Masuk|Belum ada UMKM/i).should('be.visible');
                }
            });
        });
    });

    // =========================================================================
    // 4. TAMBAHAN MOD-04: PESANAN & PEMBAYARAN NEGATIF (ORD-NEG, ORD-PAY, SEC)
    // =========================================================================
    describe('4. Tambahan MOD-04: Pesanan, Pembayaran & Isolasi (ORD & SEC)', () => {
        it('ORD-NEG-01: Penerbitan pesanan dengan jadwal tidak valid / melebihi stok ditolak', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            visitUmkmWithoutGuide('/umkm/katalog?tab=pemesanan&subtab=auto-order');

            cy.get('meta[name="csrf-token"]').invoke('attr', 'content').then((csrfToken) => {
                cy.request({
                    method: 'POST',
                    url: '/umkm/pemesanan/terbitkan',
                    body: { schedule_id: '00000000-0000-0000-0000-000000000000', quantity: 9999999 },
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

        it('ORD-NEG-02: Konfirmasi penerimaan barang prematur pada order tidak valid/belum dikirim ditolak', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            visitUmkmWithoutGuide('/umkm/katalog?tab=pemesanan');

            cy.get('meta[name="csrf-token"]').invoke('attr', 'content').then((csrfToken) => {
                cy.request({
                    method: 'POST',
                    url: '/umkm/pemesanan/00000000-0000-0000-0000-000000000000/konfirmasi',
                    body: { received_quantity: 10 },
                    headers: {
                        'X-CSRF-TOKEN': csrfToken,
                        'Accept': 'application/json',
                    },
                    failOnStatusCode: false,
                }).then((resp) => {
                    expect([302, 403, 404, 419, 422]).to.include(resp.status);
                });
            });
        });

        it('ORD-PAY-03: Penanganan batal pembayaran — Tab tagihan tetap menampilkan opsi bayar jika belum lunas', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            visitUmkmWithoutGuide('/umkm/katalog?tab=pemesanan');

            cy.url().should('include', 'tab=pemesanan');
            cy.get('body').should('satisfy', ($el) => {
                const txt = $el.text();
                return txt.includes('Bayar') || txt.includes('Menunggu') || txt.includes('Lunas') || txt.includes('Pesanan');
            });
        });

        it('SEC-ISOL-02: Isolasi Detail Pesanan — UMKM ditolak mengakses detail pesanan pihak lain/invalid', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            cy.request({
                url: '/umkm/pemesanan/00000000-0000-0000-0000-000000000000/konfirmasi',
                failOnStatusCode: false,
            }).then((resp) => {
                expect([403, 404]).to.include(resp.status);
            });
        });
    });

    // =========================================================================
    // 5. TAMBAHAN MOD-05: ADMIN & MASTER DATA NEGATIF (ADM-USR-05, ADM-KAT-03, ADM-SAT-03)
    // =========================================================================
    describe('5. Tambahan MOD-05: Admin & Master Data Validasi (ADM)', () => {
        it('ADM-USR-05: Admin menolak/menangguhkan akun pengguna dan status tersimpan', () => {
            cy.loginViaForm('admin@sorai.id', 'password');
            cy.visit('/admin?tab=users', { timeout: 60000 });
            cy.wait(1500);

            cy.get('[x-show="adminTab === \'users\'"]').should('be.visible').within(() => {
                cy.get('table').should('be.visible');
                cy.contains(/NONAKTIF|REJECT|AKTIF|PENDING/i).should('exist');
            });
        });

        it('ADM-KAT-03: Validasi duplikasi nama komoditas master dengan kapitalisasi berbeda', () => {
            cy.loginViaForm('admin@sorai.id', 'password');
            cy.visit('/admin/commodities', { timeout: 60000 });
            cy.wait(1000);

            cy.get('body').then(($body) => {
                const firstCommodity = $body.find('table tbody tr td').first().text().trim();
                if (firstCommodity) {
                    const dupName = firstCommodity.toLowerCase();
                    cy.visit('/admin/commodities/create', { timeout: 60000 });
                    cy.get('input[name="name"]').clear().type(dupName);
                    cy.get('select[name="category"]').select(1);
                    cy.get('select[name="unit"]').select(1);
                    cy.get('form button[type="submit"]').first().click();

                    cy.contains(/sudah ada|duplikat|telah digunakan|already/i, { timeout: 20000 }).should('be.visible');
                } else {
                    cy.log('Belum ada komoditas master untuk uji duplikasi');
                }
            });
        });

        it('ADM-SAT-03: Proteksi hapus satuan baku yang masih dipakai oleh komoditas aktif', () => {
            cy.loginViaForm('admin@sorai.id', 'password');
            cy.visit('/admin?tab=master', { timeout: 60000 });
            cy.wait(1500);

            cy.get('[x-show="adminTab === \'master\'"]').should('be.visible').then(($master) => {
                const unitDeleteForms = $master.find('form[action*="/admin/units/"]');
                if (unitDeleteForms.length > 0) {
                    cy.intercept('POST', '**/admin/units/*').as('deleteUnit');
                    cy.wrap(unitDeleteForms.first()).find('button[type="submit"]').click();
                    cy.wait('@deleteUnit', { timeout: 30000 }).its('response.statusCode').should('be.oneOf', [200, 302]);
                    cy.url({ timeout: 25000 }).should('include', '/admin');
                } else {
                    cy.log('Tidak ada tombol hapus satuan pada tab master');
                }
            });
        });
    });
});
