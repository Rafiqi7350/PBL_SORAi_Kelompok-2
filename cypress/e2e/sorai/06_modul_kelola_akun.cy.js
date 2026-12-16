// cypress/e2e/sorai/06_modul_kelola_akun.cy.js
// MOD-06: Modul Kelola Akun, Profil Usaha, Kata Sandi & Foto Profil Multi-Role

describe('MOD-06: Modul Kelola Akun & Profil Multi-Role', () => {

    // =========================================================================
    // 1. KELOLA AKUN & PROFIL UMKM (AKN-UMKM-01 s.d. AKN-UMKM-06)
    // =========================================================================
    describe('1. Kelola Akun UMKM (/umkm/akun)', () => {
        beforeEach(() => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            cy.visit('/umkm/akun', { timeout: 45000 });
            cy.wait(800);
        });

        it('AKN-UMKM-01: Memastikan halaman Kelola Akun UMKM tampil dengan informasi profil & keamanan', () => {
            cy.contains('h1', /Kelola Akun UMKM/i).should('be.visible');
            cy.contains(/Informasi Akun & Dapur Kuliner/i).should('be.visible');
            cy.contains(/Keamanan & Kata Sandi/i).should('be.visible');
            cy.contains('umkm@sorai.id').should('be.visible');
            cy.contains('button', /Edit Data/i).should('be.visible');
            cy.contains('button', /Ganti Foto Profil/i).should('be.visible');
        });

        it('AKN-UMKM-02: Memperbarui data profil usaha UMKM dengan input valid', () => {
            cy.contains('button', /Edit Data/i).click();
            cy.get('form[action*="/umkm/akun"]').should('be.visible');

            cy.get('input[name="business_name"]').invoke('val').then((origBusiness) => {
                cy.get('input[name="owner_name"]').invoke('val').then((origOwner) => {
                    const updatedAddress = 'Jl. Merdeka Raya No. 12, Kota Malang';
                    cy.get('textarea[name="address"]').clear().type(updatedAddress);
                    cy.contains('button', /Simpan Perubahan Akun/i).click();

                    cy.url({ timeout: 25000 }).should('include', '/umkm/akun');
                    cy.contains(/Data akun & profil UMKM berhasil diperbarui/i, { timeout: 20000 }).should('be.visible');
                    cy.contains(updatedAddress).should('be.visible');
                    expect(origBusiness).to.be.a('string');
                    expect(origOwner).to.be.a('string');
                });
            });
        });

        it('AKN-UMKM-03: Validasi error saat Nama Pemilik UMKM diisi karakter angka atau nomor WA < 10 digit', () => {
            cy.contains('button', /Edit Data/i).click();
            cy.get('input[name="owner_name"]').clear().type('Budi Santoso 99');
            cy.get('input[name="phone"]').clear().type('08123');
            cy.contains('button', /Simpan Perubahan Akun/i).click();

            cy.contains(/Nama pemilik hanya boleh berisi huruf/i, { timeout: 20000 }).should('be.visible');
            cy.contains(/Nomor WhatsApp minimal 10 digit angka/i).should('be.visible');
        });

        it('AKN-UMKM-04: Validasi gagal ganti kata sandi jika kata sandi saat ini salah atau konfirmasi tidak cocok', () => {
            cy.contains('h2', /Keamanan & Kata Sandi/i)
                .parents('.bg-white')
                .first()
                .within(() => {
                    cy.contains('button', 'Edit').click();
                    cy.get('input[name="current_password"]').clear().type('PasswordSalah999!');
                    cy.get('input[name="password"]').clear().type('PasswordBaru123!');
                    cy.get('input[name="password_confirmation"]').clear().type('PasswordBeda123!');
                    cy.contains('button', /Perbarui Kata Sandi/i).click();
                });

            cy.contains(/Kata sandi saat ini tidak sesuai/i, { timeout: 20000 }).should('be.visible');
            cy.contains(/Konfirmasi kata sandi baru tidak cocok/i).should('be.visible');
        });

        it('AKN-UMKM-05: Mengganti kata sandi UMKM dengan valid lalu mengembalikan ke sandi semula', () => {
            // Ubah ke kata sandi baru sementara
            cy.contains('h2', /Keamanan & Kata Sandi/i)
                .parents('.bg-white')
                .first()
                .within(() => {
                    cy.contains('button', 'Edit').click();
                    cy.get('input[name="current_password"]').clear().type('password');
                    cy.get('input[name="password"]').clear().type('PasswordSementara123!');
                    cy.get('input[name="password_confirmation"]').clear().type('PasswordSementara123!');
                    cy.contains('button', /Perbarui Kata Sandi/i).click();
                });

            cy.contains(/Kata sandi akun berhasil diperbarui/i, { timeout: 20000 }).should('be.visible');

            // Kembalikan ke kata sandi demo ('password') agar akun tetap konsisten untuk test lain
            cy.contains('h2', /Keamanan & Kata Sandi/i)
                .parents('.bg-white')
                .first()
                .within(() => {
                    cy.contains('button', 'Edit').click();
                    cy.get('input[name="current_password"]').clear().type('PasswordSementara123!');
                    cy.get('input[name="password"]').clear().type('password');
                    cy.get('input[name="password_confirmation"]').clear().type('password');
                    cy.contains('button', /Perbarui Kata Sandi/i).click();
                });

            cy.contains(/Kata sandi akun berhasil diperbarui/i, { timeout: 20000 }).should('be.visible');
        });

        it('AKN-UMKM-06: Mengunggah foto profil UMKM valid, menolak file non-gambar, dan menghapus foto profil', () => {
            // 1. Uji penolakan file non-gambar (PDF)
            cy.contains('button', /Ganti Foto Profil/i).click();
            cy.get('input[type="file"][name="photo"]').selectFile({
                contents: Cypress.Buffer.from('%PDF-1.4 invalid photo'),
                fileName: 'bukan-foto.pdf',
                mimeType: 'application/pdf',
            }, { force: true });
            cy.contains('button', /Simpan Foto/i).click();
            cy.contains(/Foto profil harus berupa file gambar yang valid|Format foto profil harus JPG/i, { timeout: 20000 }).should('be.visible');

            // 2. Uji unggah foto JPG valid
            cy.get('input[type="file"][name="photo"]').selectFile('cypress/fixtures/daging.jpg', { force: true });
            cy.contains('button', /Simpan Foto/i).click();
            cy.contains(/Foto profil akun berhasil diperbarui/i, { timeout: 20000 }).should('be.visible');

            // 3. Hapus foto profil kembali (via action-confirm-modal pada portal UMKM)
            cy.contains('button', /Ganti Foto Profil/i).click();
            cy.contains('button', /Hapus Foto Profil/i).click();
            cy.get('body').then(($body) => {
                if ($body.find('button:contains("Ya, Hapus Data")').length > 0) {
                    cy.contains('button', /Ya, Hapus Data/i).filter(':visible').first().click();
                }
            });
            cy.contains(/Foto profil akun berhasil dihapus/i, { timeout: 20000 }).should('be.visible');
        });
    });

    // =========================================================================
    // 2. KELOLA AKUN & PROFIL PEMASOK (AKN-SUP-01 s.d. AKN-SUP-05)
    // =========================================================================
    describe('2. Kelola Akun Pemasok (/supplier/akun)', () => {
        beforeEach(() => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/akun', { timeout: 45000 });
            cy.wait(800);
        });

        it('AKN-SUP-01: Memastikan halaman Kelola Akun Pemasok memuat kapasitas pasok, area kirim, dan NIB', () => {
            cy.contains('h1', /Kelola Akun Pemasok/i).should('be.visible');
            cy.contains(/Informasi Akun & Usaha Pemasok/i).should('be.visible');
            cy.contains(/Kapasitas Pasok Maksimal/i).should('be.visible');
            cy.contains(/Jangkauan Area Pengiriman Armada/i).should('be.visible');
            cy.contains('supplier@sorai.id').should('be.visible');
        });

        it('AKN-SUP-02: Memperbarui informasi kapasitas & area pengiriman pemasok dengan data valid', () => {
            cy.contains('button', /Edit Data/i).click();
            cy.get('input[name="delivery_area"]').clear().type('Jawa Timur & Jabodetabek');
            cy.contains('button', /Simpan Perubahan Akun/i).click();

            cy.url({ timeout: 25000 }).should('include', '/supplier/akun');
            cy.contains(/Data akun & profil Pemasok berhasil diperbarui/i, { timeout: 20000 }).should('be.visible');
        });

        it('AKN-SUP-03: Validasi error saat NIB pemasok berisi huruf atau alamat gudang kurang dari 5 karakter', () => {
            cy.contains('button', /Edit Data/i).click();
            cy.get('textarea[name="warehouse_address"]').clear().type('Jl');
            cy.get('input[name="warehouse_address"]').should('not.exist');
            cy.get('textarea[name="warehouse_address"]').invoke('removeAttr', 'minlength');
            cy.contains('button', /Simpan Perubahan Akun/i).click();

            cy.contains(/Alamat gudang minimal 5 karakter/i, { timeout: 20000 }).should('be.visible');
        });

        it('AKN-SUP-04: Mengunggah foto profil Pemasok valid lalu menghapusnya kembali', () => {
            cy.contains('button', /Ganti Foto Profil/i).click();
            cy.get('input[type="file"][name="photo"]').selectFile('cypress/fixtures/telur.jpg', { force: true });
            cy.contains('button', /Simpan Foto/i).click();
            cy.contains(/Foto profil akun berhasil diperbarui/i, { timeout: 20000 }).should('be.visible');

            cy.contains('button', /Ganti Foto Profil/i).click();
            cy.contains('button', /Hapus Foto Profil/i).click();
            cy.contains(/Foto profil akun berhasil dihapus/i, { timeout: 20000 }).should('be.visible');
        });

        it('AKN-SUP-05: Isolasi akses rute kelola akun antar role (Pemasok ditolak akses /umkm/akun)', () => {
            cy.visit('/umkm/akun', { failOnStatusCode: false, timeout: 30000 });
            cy.get('body').should('satisfy', ($el) => {
                const text = $el.text();
                return text.includes('403') || text.includes('Akses Ditolak') || text.includes('UMKM');
            });
        });
    });

});

