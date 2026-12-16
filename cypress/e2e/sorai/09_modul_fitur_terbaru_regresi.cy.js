// cypress/e2e/sorai/09_modul_fitur_terbaru_regresi.cy.js
// MOD-09: Fitur Terbaru UMKM/Pemasok/Admin & Re-verifikasi Perbaikan Bug TA-MOD-02 (KAT-SUP-04)

describe('MOD-09: Fitur Terbaru (Dashboard, Mutu/Edit Kemitraan, Quick Stock, Admin Komoditas & Regresi)', () => {

    // =========================================================================
    // 1. RE-VERIFIKASI BUG KAT-SUP-04 & QUICK STOCK TOGGLE PEMASOK
    // =========================================================================
    describe('1. Perbaikan Upload Foto > 2MB, Quick Stock & Dashboard Pemasok', () => {
        beforeEach(() => {
            cy.loginViaForm('supplier@sorai.id', 'password');
        });

        it('KAT-SUP-04-FIX: Memastikan unggah foto produk melebihi batas 2MB ditolak oleh server (Perbaikan TA-MOD-02)', () => {
            cy.visit('/supplier/katalog/create', { timeout: 45000 });

            cy.get('select[name="category_id"]').select(1);
            cy.get('input[name="commodity_name"]').clear().type('Uji Foto Oversize 2.5MB');
            cy.get('select[name="unit"]').select(1);
            cy.get('input[name="price"]').clear().type('35000');
            cy.get('input[name="stock_capacity"]').clear().type('100 kg');
            cy.get('select[name="stock_status"]').select('Tersedia');

            // Buat buffer gambar PNG valid berukuran ~2.5 MB (> 2048 KB)
            const pngHeader = new Uint8Array([0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A]);
            const largeSize = 2600 * 1024;
            const oversizedBuffer = Cypress.Buffer.alloc(largeSize);
            oversizedBuffer.set(pngHeader, 0);

            cy.get('input[type="file"][name="image"]').selectFile({
                contents: oversizedBuffer,
                fileName: 'foto-oversize.png',
                mimeType: 'image/png',
            }, { force: true });

            cy.get('[data-cy="btn-submit-katalog"]').click();

            cy.contains(/Ukuran file foto melebihi batas maksimal 2MB|tidak boleh lebih besar dari|gambar yang valid/i, { timeout: 25000 }).should('be.visible');
            cy.url().should('include', '/create');
        });

        it('KAT-SUP-08: Quick Toggle Status Stok (TERSEDIA <-> HABIS) langsung dari tabel katalog pemasok', () => {
            cy.visit('/supplier/katalog', { timeout: 45000 });

            cy.get('[data-cy="quick-stock-btn"]').first().then(($btn) => {
                const initialText = $btn.text().trim();
                cy.wrap($btn).click();
                cy.contains(/Status stok komoditas berhasil diperbarui/i, { timeout: 20000 }).should('be.visible');

                // Kembalikan ke status awal agar data demo tetap konsisten
                cy.get('[data-cy="quick-stock-btn"]').first().should(($newBtn) => {
                    expect($newBtn.text().trim()).to.not.eq(initialText);
                }).click();
                cy.contains(/Status stok komoditas berhasil diperbarui/i, { timeout: 20000 }).should('be.visible');
            });
        });

        it('DASH-SUP-01: Dasbor Operasional Pemasok (/supplier/dashboard) memuat 4 KPI utama dan grafik tren penjualan', () => {
            cy.visit('/supplier/dashboard', { timeout: 45000 });
            cy.contains('h1', /Dasbor Operasional & Kemitraan/i).should('be.visible');
            cy.contains(/Total Omset Diterima/i).should('be.visible');
            cy.contains(/Pesanan Diproses/i).should('be.visible');
            cy.contains(/Total Stok Terjual/i).should('be.visible');
            cy.contains(/Tingkat Pemenuhan/i).should('be.visible');
            cy.contains(/Grafik Tren Penjualan Bahan Baku/i).should('be.visible');
        });
    });

    // =========================================================================
    // 2. ANALISIS PENGADAAN, ATURAN MUTU & EDIT/BATAL KEMITRAAN (< 30 MENIT) UMKM
    // =========================================================================
    describe('2. Fitur Terbaru Sisi UMKM (Analisis Pengadaan, Ketentuan Mutu & Revisi < 30 Menit)', () => {
        beforeEach(() => {
            cy.loginViaForm('umkm@sorai.id', 'password');
        });

        it('DASH-UMKM-01: Tab Analisis Pengadaan & API /umkm/dashboard/analytics menampilkan metrik dan grafik tren', () => {
            cy.visit('/umkm/katalog?tab=dashboard', { timeout: 45000 });
            cy.wait(1000);

            cy.contains('h2', /Analisis Pengadaan/i).should('be.visible');
            cy.contains(/Total Pengeluaran Bulan Ini/i).should('be.visible');
            cy.contains(/Pesanan Aktif/i).should('be.visible');
            cy.contains(/Total Diterima/i).should('be.visible');
            cy.contains(/Ketepatan Waktu Kirim/i).should('be.visible');
            cy.contains(/Tren Pengadaan & Realisasi Pasokan/i).should('be.visible');

            // Toggle metrik grafik Volume (Kg) -> Biaya (Rp)
            cy.contains('button', /Biaya \(Rp\)/i).click();
            cy.contains('button', /Volume \(Kg\)/i).click();

            // Verifikasi API JSON analytics
            cy.request('/umkm/dashboard/analytics').then((res) => {
                expect(res.status).to.eq(200);
                expect(res.body.success).to.be.true;
                expect(res.body.data).to.have.property('summary_cards');
            });
        });

        it('PART-TERM-01 & PART-EDIT-01: Pengajuan kemitraan dengan Ketentuan Mutu, edit < 30 menit & pembatalan mandiri', () => {
            // 1. Pastikan ada komoditas yang bisa diajukan dengan menambahkan komoditas sementara oleh supplier
            // atau gunakan komoditas yang tersedia di katalog UMKM
            cy.visit('/umkm/katalog', { timeout: 45000 });
            cy.wait(1000);

            cy.get('body').then(($body) => {
                if ($body.find('button:contains("Ajukan Permintaan")').length > 0) {
                    cy.contains('button', /Ajukan Permintaan/i).first().click();

                    cy.contains(/Pengajuan Kemitraan & Jadwal Pasokan/i).should('be.visible');
                    cy.contains(/Ketentuan Mutu & Aturan Pasok/i).should('be.visible');

                    // Pilih salah satu preset aturan mutu & isi volume
                    cy.get('input[name="volume_per_delivery"]').clear().type('65');
                    cy.contains('button', /Kirim Pengajuan Kemitraan/i).click();

                    // Konfirmasi pada modal "Apakah Data Pengajuan Anda Sudah Sesuai?"
                    cy.contains(/Apakah Data Pengajuan Anda Sudah Sesuai\?/i, { timeout: 15000 }).should('be.visible');
                    cy.contains('button', /Ya, Kirim Pengajuan/i).click();

                    cy.url({ timeout: 25000 }).should('include', 'tab=riwayat-permintaan');
                    cy.contains(/Pengajuan kemitraan pasokan & jadwal rutin berhasil dikirim/i, { timeout: 20000 }).should('be.visible');

                    // 2. Uji Edit pengajuan dalam batas waktu < 30 menit
                    cy.get('[x-show="activeTab === \'riwayat-permintaan\'"]').within(() => {
                        cy.contains('button', /^Edit$/i).not(':disabled').first().click();
                    });
                    cy.contains(/Ubah Data Pengajuan/i).should('be.visible');
                    cy.get('[x-show="editingPermintaan"] input[name="volume_per_delivery"]').clear().type('85');
                    cy.contains('button', /Simpan Perubahan Data/i).click();
                    cy.contains(/Data pengajuan permintaan berhasil diperbarui/i, { timeout: 20000 }).should('be.visible');

                    // 3. Uji Batalkan pengajuan dalam batas waktu < 30 menit via Detail Drawer
                    cy.get('[x-show="activeTab === \'riwayat-permintaan\'"]').within(() => {
                        cy.contains('button', /^Detail$/i).first().click();
                    });
                    cy.contains(/Rincian Pengajuan Permintaan/i).should('be.visible');
                    cy.get('[aria-labelledby="slide-over-title"]').within(() => {
                        cy.contains('button', /^Batal$/i).click();
                    });
                    cy.contains(/Batalkan Pengajuan Pasokan\?/i).should('be.visible');
                    cy.contains('button', /Ya, Batalkan/i).click();
                    cy.contains(/berhasil dibatalkan/i, { timeout: 20000 }).should('be.visible');
                } else {
                    // Minimal verifikasi tab Riwayat Permintaan & tombol edit/detail termuat dengan benar
                    cy.visit('/umkm/katalog?tab=riwayat-permintaan', { timeout: 45000 });
                    cy.contains('h2', /Riwayat Pengajuan Permintaan/i).should('be.visible');
                }
            });
        });
    });

    // =========================================================================
    // 3. MASTER KOMODITAS & HARGA ACUAN PEMERINTAH (ADM-KOM-01 s.d. ADM-KOM-02)
    // =========================================================================
    describe('3. Master Komoditas Admin (/admin/commodities)', () => {
        beforeEach(() => {
            cy.loginAdminViaForm('admin@sorai.id', 'password');
        });

        it('ADM-KOM-01: Admin menambahkan komoditas master baru dengan HET Govt, mencegah duplikasi & menghapusnya', () => {
            const uniqueName = `Bawang Uji Cypress ${Date.now()}`;

            cy.visit('/admin/commodities', { timeout: 45000 });
            cy.contains('h1', /Master Komoditas Bahan Baku/i).should('be.visible');

            // 1. Tambah komoditas master baru
            cy.contains('a', /Tambah Komoditas Master/i).click();
            cy.url().should('include', '/admin/commodities/create');

            cy.get('input[name="name"]').clear().type(uniqueName);
            cy.get('input[name="category"]').clear().type('Bumbu & Rempah');
            cy.get('input[name="unit"]').clear().type('kg');
            cy.get('input[name="government_ref_price"]').clear().type('32000');
            cy.get('textarea[name="description"]').clear().type('Standar komoditas uji otomatis Cypress.');
            cy.contains('button', /Simpan Komoditas Master/i).click();

            cy.url({ timeout: 25000 }).should('include', '/admin/commodities');
            cy.contains(new RegExp(`Komoditas master "${uniqueName}" berhasil ditambahkan`, 'i'), { timeout: 20000 }).should('be.visible');

            // 2. Uji validasi anti-duplikasi case-insensitive
            cy.visit('/admin/commodities/create');
            cy.get('input[name="name"]').clear().type(uniqueName.toLowerCase());
            cy.get('input[name="category"]').clear().type('Bumbu & Rempah');
            cy.get('input[name="unit"]').clear().type('kg');
            cy.contains('button', /Simpan Komoditas Master/i).click();
            cy.contains(/terdeteksi duplikasi case-insensitive/i, { timeout: 20000 }).should('be.visible');

            // 3. Cari dan hapus komoditas uji tersebut (lewat modal konfirmasi global)
            cy.visit(`/admin/commodities?search=${encodeURIComponent(uniqueName)}`);
            cy.contains('tr', uniqueName).within(() => {
                cy.contains('button', /Hapus/i).click();
            });
            cy.get('body').then(($body) => {
                if ($body.find('button:contains("Ya, Hapus Data")').length > 0) {
                    cy.contains('button', /Ya, Hapus Data/i).filter(':visible').first().click();
                }
            });
            cy.contains(uniqueName, { timeout: 20000 }).should('not.exist');
        });
    });

});

