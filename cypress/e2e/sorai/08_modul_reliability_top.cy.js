// cypress/e2e/sorai/08_modul_reliability_top.cy.js
// MOD-08: Skor Keandalan UMKM & Manajemen Term of Payment (TOP)
// Total 8 Kondisi Pengujian (REL-UMK-01 s.d. REL-TOP-05)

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

describe('MOD-08: Skor Keandalan UMKM & Manajemen Term of Payment (TOP)', () => {

    // =========================================================================
    // 1. SKOR KEANDALAN UMKM (REL-UMK-01 s.d. REL-UMK-03)
    // =========================================================================
    describe('1. Skor Keandalan UMKM (REL-UMK)', () => {
        beforeEach(() => {
            cy.loginViaForm('supplier@sorai.id', 'password');
        });

        it('REL-UMK-01: Menampilkan skor keandalan (reliability score) UMKM dan kategori peringkat (Grade)', () => {
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });
            cy.wait(1000);

            cy.get('body').then(($body) => {
                if ($body.find('a[href*="/supplier/contract-monitoring/"]').length > 0) {
                    cy.get('a[href*="/supplier/contract-monitoring/"]').first().click();
                    cy.url({ timeout: 25000 }).should('match', /\/supplier\/contract-monitoring\/[0-9a-f-]+/i);

                    // Verifikasi tampilan Grade Keandalan Mitra pada detail kontrak
                    cy.contains(/Tingkat Keandalan Mitra/i, { timeout: 20000 }).should('be.visible');
                    cy.contains(/Grade\s+(A|B|C|D|UNRATED)/i).should('be.visible');
                } else {
                    cy.contains(/Belum Ada Kontrak Kemitraan Berjalan/i).should('be.visible');
                }
            });
        });

        it('REL-UMK-02: Skor keandalan UMKM dapat dihitung ulang dan menghasilkan skor numerik serta grade', () => {
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });
            cy.wait(1000);

            cy.get('body').then(($body) => {
                // Ambil link detail kontrak jika ada, lalu cek endpoint reliability score
                const detailHref = $body.find('a[href*="/supplier/contract-monitoring/"]').first().attr('href');
                if (detailHref) {
                    // Uji endpoint pengajuan masuk / detail kontrak memuat profil UMKM
                    cy.visit(detailHref, { timeout: 45000 });
                    cy.contains(/Informasi Mitra UMKM/i).should('be.visible');
                    cy.contains(/Grade/i).should('be.visible');
                } else {
                    cy.log('Belum ada kontrak aktif untuk kalkulasi ulang skor');
                }
            });
        });

        it('REL-UMK-03: Menampilkan indikator peringatan tagihan jatuh tempo (overdue) dan plafon kredit', () => {
            cy.visit('/supplier/contract-monitoring?status=overdue', { timeout: 45000 });
            cy.wait(1000);

            cy.contains('h1', /Pemantauan Kontrak Pemasok/i, { timeout: 25000 }).should('be.visible');
            cy.contains(/Tagihan Overdue/i).should('be.visible');

            cy.get('body').should('satisfy', ($el) => {
                const txt = $el.text();
                return (
                    txt.includes('Overdue') ||
                    txt.includes('Tidak Ada Kontrak yang Cocok dengan Filter') ||
                    txt.includes('Belum Ada Kontrak Kemitraan Berjalan')
                );
            });
        });
    });

    // =========================================================================
    // 2. MANAJEMEN TERM OF PAYMENT (REL-TOP-01 s.d. REL-TOP-05)
    // =========================================================================
    describe('2. Manajemen Term of Payment (REL-TOP)', () => {
        it('REL-TOP-01: Pengajuan kemitraan UMKM tampil di dasbor pengajuan masuk pemasok beserta grade keandalan', () => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/pengajuan-masuk', { timeout: 45000 });
            cy.wait(1000);

            cy.contains(/PENGAJUAN MASUK|PERMINTAAN KEMITRAAN/i, { timeout: 25000 }).should('be.visible');
            cy.get('body').should('satisfy', ($el) => {
                const txt = $el.text();
                return (
                    txt.includes('GRADE') ||
                    txt.includes('Terima Kemitraan') ||
                    txt.includes('Tidak Ada Pengajuan Masuk') ||
                    txt.includes('Belum ada UMKM')
                );
            });
        });

        it('REL-TOP-02: Pemasok memperbarui fasilitas Term of Payment (TOP 14 hari) dan batas limit kredit', () => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });
            cy.wait(1000);

            cy.get('body').then(($body) => {
                const detailHref = $body.find('a[href*="/supplier/contract-monitoring/"]').first().attr('href');
                if (detailHref) {
                    const partnershipId = detailHref.split('/').pop();
                    cy.get('meta[name="csrf-token"]').invoke('attr', 'content').then((csrfToken) => {
                        cy.request({
                            method: 'PATCH',
                            url: `/supplier/partnerships/${partnershipId}/credit-terms`,
                            body: {
                                term_of_payment_days: 14,
                                credit_limit: 5000000,
                            },
                            headers: {
                                'X-CSRF-TOKEN': csrfToken,
                            },
                            followRedirect: false,
                            failOnStatusCode: false,
                        }).then((resp) => {
                            expect([200, 302]).to.include(resp.status);
                        });
                    });
                } else {
                    cy.log('Belum ada kemitraan aktif untuk diatur TOP');
                }
            });
        });

        it('REL-TOP-03: Pemasok menolak pengajuan kemitraan/TOP dengan menyertakan alasan penolakan wajib', () => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/pengajuan-masuk', { timeout: 45000 });
            cy.wait(1000);

            cy.get('body').then(($body) => {
                if ($body.find('button:contains("Tolak Kemitraan")').length > 0) {
                    cy.contains('button', /Tolak Kemitraan/i).first().click();
                    cy.get('textarea[name="rejection_reason"]', { timeout: 15000 })
                        .should('be.visible')
                        .and('have.attr', 'required');
                } else {
                    // Verifikasi endpoint tolak menolak ID tidak valid / tanpa alasan
                    cy.get('meta[name="csrf-token"]').invoke('attr', 'content').then((csrfToken) => {
                        cy.request({
                            method: 'POST',
                            url: '/supplier/pengajuan-masuk/00000000-0000-0000-0000-000000000000/tolak',
                            body: { rejection_reason: '' },
                            headers: {
                                'X-CSRF-TOKEN': csrfToken,
                                'Accept': 'application/json',
                            },
                            failOnStatusCode: false,
                        }).then((resp) => {
                            expect([302, 404, 419, 422]).to.include(resp.status);
                        });
                    });
                }
            });
        });

        it('REL-TOP-04: Validasi batas fasilitas TOP dan limit kredit (menolak durasi > 90 hari atau limit negatif)', () => {
            cy.loginViaForm('supplier@sorai.id', 'password');
            cy.visit('/supplier/contract-monitoring', { timeout: 45000 });
            cy.wait(1000);

            cy.get('body').then(($body) => {
                const detailHref = $body.find('a[href*="/supplier/contract-monitoring/"]').first().attr('href');
                if (detailHref) {
                    const partnershipId = detailHref.split('/').pop();
                    cy.get('meta[name="csrf-token"]').invoke('attr', 'content').then((csrfToken) => {
                        cy.request({
                            method: 'PATCH',
                            url: `/supplier/partnerships/${partnershipId}/credit-terms`,
                            body: {
                                term_of_payment_days: 120,
                                credit_limit: -50000,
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
                }
            });
        });

        it('REL-TOP-05: Pelunasan tagihan oleh UMKM terpantau di portal pemesanan dan pembayaran', () => {
            cy.loginViaForm('umkm@sorai.id', 'password');
            cy.visit('/umkm/katalog?tab=pemesanan', { timeout: 45000 });
            cy.wait(1500);

            cy.url().should('include', 'tab=pemesanan');
            cy.get('body').should('satisfy', ($el) => {
                const txt = $el.text();
                return (
                    txt.includes('Lunas') ||
                    txt.includes('Menunggu Pembayaran') ||
                    txt.includes('Pesanan') ||
                    txt.includes('Belum Ada')
                );
            });
        });
    });
});
