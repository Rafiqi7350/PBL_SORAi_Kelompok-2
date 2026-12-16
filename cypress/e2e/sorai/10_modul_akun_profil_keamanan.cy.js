// cypress/e2e/sorai/10_modul_akun_profil_keamanan.cy.js
// MOD-10: Manajemen Akun, Profil Usaha & Keamanan Media Foto
// Total 9 Kondisi Pengujian (PRF-EDT-01 s.d. PRF-PWD-02)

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

function visitUmkmAccountWithoutGuide() {
    cy.visit('/umkm/akun', {
        timeout: 45000,
        onBeforeLoad(win) {
            win.localStorage.setItem('sorai_umkm_guide_dismissed', 'true');
        },
    });
    cy.wait(1000);
}

describe('MOD-10: Manajemen Akun, Profil Usaha & Keamanan Media Foto', () => {

    // =========================================================================
    // 1. EDIT & VALIDASI PROFIL USAHA (PRF-EDT-01 s.d. PRF-VAL-01)
    // =========================================================================
    describe('1. Edit & Validasi Profil Usaha (PRF-EDT & PRF-VAL)', () => {
        it('PRF-EDT-01: UMKM memperbarui informasi nama usaha, alamat dapur, dan nomor WhatsApp operasional', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            visitUmkmAccountWithoutGuide();

            cy.intercept('POST', '**/umkm/akun').as('updateUmkmProfile');
            cy.get('[x-show="!isEditingProfile"]').filter('button, a').first().click();

            cy.get('form[action$="/umkm/akun"]').should('be.visible').within(() => {
                cy.get('input[name="business_name"]').clear().type('Dapur Nusantara Sejahtera');
                cy.get('input[name="phone"]').clear().type('081234567890');
                cy.get('textarea[name="address"], input[name="address"]').clear().type('Jl. Merdeka Kuliner No. 88, Bandung');
                cy.get('button[type="submit"]').click();
            });

            cy.wait('@updateUmkmProfile', { timeout: 30000 }).its('response.statusCode').should('be.oneOf', [200, 302]);
            cy.url({ timeout: 30000 }).should('include', '/umkm/akun');
            cy.contains('Dapur Nusantara Sejahtera', { timeout: 20000 }).should('be.visible');
            cy.contains('081234567890').should('be.visible');
        });

        it('PRF-EDT-02: Pemasok memperbarui data badan usaha dan cakupan wilayah operasional pengiriman', () => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/akun', { timeout: 45000 });
            cy.wait(1000);

            cy.intercept('POST', '**/supplier/akun').as('updateSupplierProfile');
            cy.get('[x-show="!isEditingProfile"]').filter('button, a').first().click();

            cy.get('form[action$="/supplier/akun"]').should('be.visible').within(() => {
                cy.get('input[name="delivery_area"]').clear().type('Jabodetabek & Bandung Raya');
                cy.get('textarea[name="warehouse_address"], input[name="warehouse_address"]').clear().type('Jl. Gudang Agribisnis No. 12, Bogor');
                cy.get('button[type="submit"]').click();
            });

            cy.wait('@updateSupplierProfile', { timeout: 30000 }).its('response.statusCode').should('be.oneOf', [200, 302]);
            cy.url({ timeout: 30000 }).should('include', '/supplier/akun');
            cy.contains('Jabodetabek & Bandung Raya', { timeout: 20000 }).should('be.visible');
        });

        it('PRF-VAL-01: Sistem menolak pembaruan profil jika format nomor WhatsApp tidak valid', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            visitUmkmAccountWithoutGuide();

            cy.intercept('POST', '**/umkm/akun').as('updateUmkmInvalid');
            cy.get('[x-show="!isEditingProfile"]').filter('button, a').first().click();

            cy.get('form[action$="/umkm/akun"]').should('be.visible').within(() => {
                cy.get('input[name="phone"]').invoke('removeAttr', 'pattern').clear().type('123');
                cy.get('button[type="submit"]').click();
            });

            cy.wait('@updateUmkmInvalid', { timeout: 30000 });
            cy.contains(/Nomor WhatsApp|Mohon periksa kembali data yang Anda masukkan/i, { timeout: 20000 }).should('be.visible');
        });
    });

    // =========================================================================
    // 2. KEAMANAN MEDIA FOTO (PRF-PHT-01 s.d. PRF-PHT-04)
    // =========================================================================
    describe('2. Keamanan Media Foto Profil (PRF-PHT)', () => {
        it('PRF-PHT-01: Pengguna mengunggah foto profil format valid (JPG) ukuran < 2MB', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            visitUmkmAccountWithoutGuide();

            cy.intercept('POST', '**/umkm/akun/foto').as('uploadPhoto');
            cy.get('button[x-show="!isEditingPhoto"]').first().click();

            cy.get('form[action$="/umkm/akun/foto"]').should('be.visible').within(() => {
                cy.get('input[name="photo"]').selectFile('cypress/fixtures/daging.jpg', { force: true });
                cy.get('button[type="submit"]').click();
            });

            cy.wait('@uploadPhoto', { timeout: 30000 }).its('response.statusCode').should('be.oneOf', [200, 302]);
            cy.get('img[src*="/akun/foto/"]', { timeout: 25000 }).should('be.visible');
        });

        it('PRF-PHT-02: Penolakan unggah file berbahaya atau ekstensi non-gambar (.php)', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            visitUmkmAccountWithoutGuide();

            cy.intercept('POST', '**/umkm/akun/foto').as('uploadInvalidExt');
            cy.get('button[x-show="!isEditingPhoto"]').first().click();

            cy.get('form[action$="/umkm/akun/foto"]').should('be.visible').within(() => {
                cy.get('input[name="photo"]').selectFile({
                    contents: Cypress.Buffer.from('<?php echo "hack"; ?>'),
                    fileName: 'malicious.php',
                    mimeType: 'application/x-php',
                }, { force: true });
                cy.get('button[type="submit"]').click();
            });

            cy.wait('@uploadInvalidExt', { timeout: 30000 });
            cy.contains(/Foto profil harus berupa file gambar yang valid|Format foto profil harus JPG|Mohon periksa kembali/i, { timeout: 20000 }).should('be.visible');
        });

        it('PRF-PHT-03: Penolakan unggah foto dengan ukuran melebihi batas maksimum (> 2MB)', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            visitUmkmAccountWithoutGuide();

            cy.intercept('POST', '**/umkm/akun/foto').as('uploadOversize');
            cy.get('button[x-show="!isEditingPhoto"]').first().click();

            const oversizeBuffer = Cypress.Buffer.alloc(2.5 * 1024 * 1024, 0xff);

            cy.get('form[action$="/umkm/akun/foto"]').should('be.visible').within(() => {
                cy.get('input[name="photo"]').selectFile({
                    contents: oversizeBuffer,
                    fileName: 'oversize_photo.jpg',
                    mimeType: 'image/jpeg',
                }, { force: true });
                cy.get('button[type="submit"]').click();
            });

            cy.wait('@uploadOversize', { timeout: 30000 });
            cy.contains(/Ukuran foto profil maksimal 2 MB|Foto profil harus berupa file gambar yang valid|failed to upload|gagal diunggah|Mohon periksa kembali/i, { timeout: 25000 }).should('be.visible');
        });

        it('PRF-PHT-04: Akses URL media foto profil terproteksi dari directory traversal & akses anonim', () => {
            // 1. Directory traversal ditolak (404)
            cy.request({
                url: '/akun/foto/..%2F..%2F.env',
                failOnStatusCode: false,
            }).then((resp) => {
                expect([400, 403, 404]).to.include(resp.status);
            });

            // 2. Akses tanpa login (anonim) ditolak / diarahkan ke login
            cy.clearAllCookies();
            cy.request({
                url: '/akun/foto/00000000-0000-0000-0000-000000000000',
                followRedirect: false,
                failOnStatusCode: false,
            }).then((resp) => {
                expect([302, 401, 403, 404]).to.include(resp.status);
            });
        });
    });

    // =========================================================================
    // 3. UBAH KATA SANDI (PRF-PWD-01 s.d. PRF-PWD-02)
    // =========================================================================
    describe('3. Ubah Kata Sandi (PRF-PWD)', () => {
        it('PRF-PWD-02: Sistem menolak perubahan password jika password lama salah atau konfirmasi tidak cocok', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            visitUmkmAccountWithoutGuide();

            cy.intercept('POST', '**/umkm/akun/password').as('updatePwdInvalid');
            cy.get('button[x-show="!isEditingPassword"]').first().click();

            cy.get('form[action$="/umkm/akun/password"]').should('be.visible').within(() => {
                cy.get('input[name="current_password"]').clear().type('password_salah');
                cy.get('input[name="password"]').clear().type('PasswordBaru123!');
                cy.get('input[name="password_confirmation"]').clear().type('TidakCocok123!');
                cy.get('button[type="submit"]').click();
            });

            cy.wait('@updatePwdInvalid', { timeout: 30000 });
            cy.contains(/Kata sandi saat ini tidak sesuai|Konfirmasi kata sandi baru tidak cocok|Mohon periksa kembali/i, { timeout: 20000 }).should('be.visible');
        });

        it('PRF-PWD-01: Pengguna mengubah kata sandi dengan password lama benar dan password baru valid', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            visitUmkmAccountWithoutGuide();

            cy.intercept('POST', '**/umkm/akun/password').as('updatePwdValid');
            cy.get('button[x-show="!isEditingPassword"]').first().click();

            cy.get('form[action$="/umkm/akun/password"]').should('be.visible').within(() => {
                cy.get('input[name="current_password"]').clear().type('password');
                cy.get('input[name="password"]').clear().type('PasswordBaru123!');
                cy.get('input[name="password_confirmation"]').clear().type('PasswordBaru123!');
                cy.get('button[type="submit"]').click();
            });

            cy.wait('@updatePwdValid', { timeout: 30000 }).its('response.statusCode').should('be.oneOf', [200, 302]);

            // Verifikasi login memakai password baru, lalu kembalikan ke 'password' agar akun demo tetap konsisten
            cy.loginViaForm('umkm@sorai.id', 'PasswordBaru123!');
            visitUmkmAccountWithoutGuide();
            cy.get('button[x-show="!isEditingPassword"]').first().click();

            cy.intercept('POST', '**/umkm/akun/password').as('restorePwd');
            cy.get('form[action$="/umkm/akun/password"]').should('be.visible').within(() => {
                cy.get('input[name="current_password"]').clear().type('PasswordBaru123!');
                cy.get('input[name="password"]').clear().type('password');
                cy.get('input[name="password_confirmation"]').clear().type('password');
                cy.get('button[type="submit"]').click();
            });
            cy.wait('@restorePwd', { timeout: 30000 }).its('response.statusCode').should('be.oneOf', [200, 302]);
        });
    });
});
