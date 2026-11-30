<?php

/*
| Satu-satunya daftar menu + kunci izin. Sidebar, middleware 'permission',
| dan halaman Role semuanya membaca file ini. Menu baru = tambah 1 item.
| Struktur: section > group (menu induk di sidebar) > items (submenu).
| Group juga boleh berisi 'submenus' (menu tingkat 3): group > submenu > items.
| 'superadmin_only' => true artinya tidak bisa diberikan ke role staff.
| 'sidebar' => false artinya tidak tampil di sidebar (mis. dipakai sebagai tab).
*/

return [
    // Aplikasi untuk user (owner). Nanti dibatasi sesuai package yang aktif.
    'apps' => [
        'label' => 'Aplikasi',
        'owner_app' => true,
        'groups' => [
            // Event: page bertemplate tiket, dijual sebagai layanan sendiri (paket Event). Fiturnya sama dengan page tiket.
            'events' => [
                'label' => 'Event',
                'app' => 'events',
                'icon' => 'ri-coupon-3-line',
                'items' => [
                    'events.list' => [
                        'label' => 'List Event',
                        'route' => 'events.index',
                        'active' => ['events.*', '!events.customers.*'],
                    ],
                    // Customer khusus Event (pembeli tiket).
                    'events.customers' => [
                        'label' => 'Customers',
                        'route' => 'events.customers.index',
                        'active' => 'events.customers.*',
                    ],
                ],
            ],
            'pages' => [
                'label' => 'Pages',
                'app' => 'pages',
                'icon' => 'ri-pages-line',
                'items' => [
                    'pages.list' => [
                        'label' => 'List Page',
                        'route' => 'pages.index',
                        'active' => ['pages.*', '!pages.customers.*'],
                    ],
                    // Customer khusus Pages (pemesan katalog, peserta kuis).
                    'pages.customers' => [
                        'label' => 'Customers',
                        'route' => 'pages.customers.index',
                        'active' => 'pages.customers.*',
                    ],
                ],
            ],
            // Jadwal rutin & sesi, master data Ruangan > Bidang > Kategori > Grade, plus Pengajar & Murid.
            'schedules' => [
                'label' => 'Schedules',
                'app' => 'schedules',
                'icon' => 'ri-calendar-2-line',
                'items' => [
                    'schedules.routines' => [
                        'label' => 'Jadwal',
                        'route' => 'schedules.routines.index',
                        'active' => 'schedules.routines.*',
                    ],
                    'schedules.sessions' => [
                        'label' => 'Sesi & Absensi',
                        'route' => 'schedules.sessions.index',
                        'active' => 'schedules.sessions.*',
                    ],
                    'schedules.rooms' => [
                        'label' => 'Ruangan',
                        'route' => 'schedules.rooms.index',
                        'active' => 'schedules.rooms.*',
                    ],
                    'schedules.subjects' => [
                        'label' => 'Bidang',
                        'route' => 'schedules.subjects.index',
                        'active' => 'schedules.subjects.*',
                    ],
                    'schedules.categories' => [
                        'label' => 'Kategori',
                        'route' => 'schedules.categories.index',
                        'active' => 'schedules.categories.*',
                    ],
                    'schedules.grades' => [
                        'label' => 'Grade',
                        'route' => 'schedules.grades.index',
                        'active' => 'schedules.grades.*',
                    ],
                    'schedules.teachers' => [
                        'label' => 'Pengajar',
                        'route' => 'schedules.teachers.index',
                        'active' => 'schedules.teachers.*',
                    ],
                    'schedules.students' => [
                        'label' => 'Murid',
                        'route' => 'schedules.students.index',
                        'active' => 'schedules.students.*',
                    ],
                    // Sakelar & isi pesan WhatsApp Jadwal (murid, pengajar, admin), per branch.
                    'schedules.notifications' => [
                        'label' => 'Notifikasi',
                        'route' => 'schedules.notifications.index',
                        'active' => 'schedules.notifications.*',
                    ],
                    'schedules.portal' => [
                        'label' => 'Portal Murid & Pengajar',
                        'route' => 'schedules.portal.requests',
                        'active' => 'schedules.portal.*',
                    ],
                ],
            ],
            // Tagihan ke customer: dari dashboard (kategori > periode) atau lewat API website.
            'invoices' => [
                'label' => 'Invoice',
                'app' => 'invoices',
                'icon' => 'ri-file-list-3-line',
                'items' => [
                    'invoices.list' => ['label' => 'Semua Invoice', 'route' => 'invoices.index', 'active' => ['invoices.index', 'invoices.show']],
                    'invoices.batches' => ['label' => 'Invoice Periode', 'route' => 'invoices.batches.index', 'active' => 'invoices.batches.*'],
                    'invoices.categories' => ['label' => 'Kategori', 'route' => 'invoices.categories.index', 'active' => 'invoices.categories.*'],
                    // Customer khusus Invoice (orang yang ditagih).
                    'invoices.customers' => ['label' => 'Customers', 'route' => 'invoices.customers.index', 'active' => 'invoices.customers.*'],
                    'invoices.api' => ['label' => 'API & Integrasi', 'route' => 'invoices.api.index', 'active' => ['invoices.api.*', 'invoices.docs']],
                    // Kirim dana dari saldo ke banyak rekening (dashboard / API). Tab di dalam halaman.
                    'invoices.disbursements' => ['label' => 'Disbursement', 'route' => 'invoices.disbursements.index', 'active' => 'invoices.disbursements.*'],
                ],
            ],
            // Nomor WhatsApp per branch, inbox realtime, dan Phone Book (Buku Kontak + Group).
            'whatsapp' => [
                'label' => 'WhatsApp',
                'app' => 'whatsapp',
                'icon' => 'ri-whatsapp-line',
                'items' => [
                    'whatsapp.devices' => ['label' => 'Device & Inbox', 'route' => 'whatsapp.devices.index', 'active' => ['whatsapp.devices.*', 'whatsapp.inbox.*']],
                ],
                'submenus' => [
                    'settings' => [
                        'label' => 'Settings',
                        'items' => [
                            'whatsapp.messages' => ['label' => 'Message', 'route' => 'whatsapp.messages.index', 'active' => 'whatsapp.messages.*'],
                            'whatsapp.flows' => ['label' => 'Chatbot Flow', 'route' => 'whatsapp.flows.index', 'active' => 'whatsapp.flows.*'],
                            'whatsapp.auto-replies' => ['label' => 'Auto Reply', 'route' => 'whatsapp.auto-replies.index', 'active' => 'whatsapp.auto-replies.*'],
                            'whatsapp.quick-replies' => ['label' => 'Quick Reply', 'route' => 'whatsapp.quick-replies.index', 'active' => 'whatsapp.quick-replies.*'],
                            'whatsapp.ai-bots' => ['label' => 'AI Bot', 'route' => 'whatsapp.ai-bots.index', 'active' => 'whatsapp.ai-bots.*'],
                            'whatsapp.templates' => ['label' => 'Template', 'route' => 'whatsapp.templates.index', 'active' => 'whatsapp.templates.*'],
                            'whatsapp.labels' => ['label' => 'Label', 'route' => 'whatsapp.labels.index', 'active' => 'whatsapp.labels.*'],
                        ],
                    ],
                    'phone-book' => [
                        'label' => 'Phone Book',
                        'items' => [
                            // Customer khusus WhatsApp.
                            'whatsapp.contacts' => ['label' => 'Customers', 'route' => 'whatsapp.contacts.index', 'active' => 'whatsapp.contacts.*'],
                            'whatsapp.groups' => ['label' => 'Group', 'route' => 'whatsapp.groups.index', 'active' => 'whatsapp.groups.*'],
                            'whatsapp.wa-groups' => ['label' => 'Group WhatsApp', 'route' => 'whatsapp.wa-groups.index', 'active' => 'whatsapp.wa-groups.*'],
                        ],
                    ],
                    // Aplikasi lain yang memakai WhatsApp bizbos: Integrasi Web (API Key + dokumentasi) dan Google Form.
                    'third-party' => [
                        'label' => 'Third Party',
                        'items' => [
                            'whatsapp.third-party' => ['label' => 'Integrasi Web', 'route' => 'whatsapp.third-party.index', 'active' => ['whatsapp.third-party.*', 'whatsapp.api-key.*']],
                            'whatsapp.google-forms' => ['label' => 'Google Form', 'route' => 'whatsapp.google-forms.index', 'active' => 'whatsapp.google-forms.*'],
                        ],
                    ],
                ],
            ],
        ],
    ],
    'superadmin' => [
        'label' => 'Superadmin',
        'groups' => [
            'data-user' => [
                'label' => 'Data User',
                'icon' => 'ri-group-line',
                'items' => [
                    'superadmin.users' => [
                        'label' => 'User',
                        'route' => 'superadmin.users.index',
                        'active' => ['superadmin.users.*', 'superadmin.companies.*', 'superadmin.branches.*', 'superadmin.referral.*'],
                    ],
                    // Semua customer milik owner (semua aplikasi), lengkap dengan export/import Excel.
                    'superadmin.customers' => [
                        'label' => 'Customer',
                        'route' => 'superadmin.contacts.index',
                        'active' => 'superadmin.contacts.*',
                    ],
                    // Tiga item ini tampil sebagai tab di halaman User, bukan di sidebar.
                    'superadmin.companies' => [
                        'label' => 'Company',
                        'route' => 'superadmin.companies.index',
                        'active' => 'superadmin.companies.*',
                        'sidebar' => false,
                    ],
                    'superadmin.branches' => [
                        'label' => 'Branch',
                        'route' => 'superadmin.branches.index',
                        'active' => 'superadmin.branches.*',
                        'sidebar' => false,
                    ],
                    'superadmin.referral' => [
                        'label' => 'Referral',
                        'route' => 'superadmin.referral.index',
                        'active' => 'superadmin.referral.*',
                        'sidebar' => false,
                    ],
                ],
            ],
            // Aplikasi yang dijual, sama seperti menu user, tapi superadmin mengelola semua datanya.
            'applications' => [
                'label' => 'Applications',
                'icon' => 'ri-apps-2-line',
                'submenus' => [
                    'events' => [
                        'label' => 'Event',
                        'items' => [
                            'superadmin.events' => [
                                'label' => 'List Event',
                                'route' => 'superadmin.events.index',
                                'active' => ['superadmin.events.*', 'superadmin.ticket-fee.*'],
                            ],
                        ],
                    ],
                    'pages' => [
                        'label' => 'Pages',
                        'items' => [
                            // Kategori yang dipilih user saat membuat page.
                            'superadmin.page-types' => [
                                'label' => 'Category Pages',
                                'route' => 'superadmin.page-types.index',
                                'active' => 'superadmin.page-types.*',
                            ],
                            'superadmin.pages' => [
                                'label' => 'List Pages',
                                'route' => 'superadmin.pages.index',
                                'active' => 'superadmin.pages.*',
                            ],
                        ],
                    ],
                    'schedules' => [
                        'label' => 'Schedules',
                        'items' => [
                            'superadmin.schedules' => [
                                'label' => 'Data Schedules',
                                'route' => 'superadmin.schedules.rooms.index',
                                'active' => 'superadmin.schedules.*',
                            ],
                        ],
                    ],
                    'invoices' => [
                        'label' => 'Invoice',
                        'items' => [
                            'superadmin.invoices' => [
                                'label' => 'List Invoice',
                                'route' => 'superadmin.invoices.index',
                                'active' => ['superadmin.invoices.index', 'superadmin.invoices.show'],
                            ],
                            // Biaya layanan bizbos yang dipotong dari setiap pembayaran invoice.
                            'superadmin.invoice-settings' => [
                                'label' => 'Biaya Invoice',
                                'route' => 'superadmin.invoices.settings',
                                'active' => 'superadmin.invoices.settings*',
                                'superadmin_only' => true,
                            ],
                        ],
                    ],
                ],
            ],
            'packages' => [
                'label' => 'Packages',
                'icon' => 'ri-box-3-line',
                'items' => [
                    'superadmin.category-applications' => [
                        'label' => 'Kategori Aplikasi',
                        'route' => 'superadmin.category-applications.index',
                        'active' => 'superadmin.category-applications.*',
                    ],
                    'superadmin.packages' => [
                        'label' => 'Package',
                        'route' => 'superadmin.packages.index',
                        'active' => 'superadmin.packages.*',
                    ],
                    'superadmin.vouchers' => [
                        'label' => 'Voucher',
                        'route' => 'superadmin.vouchers.index',
                        'active' => 'superadmin.vouchers.*',
                    ],
                ],
            ],
            'deposit' => [
                'label' => 'Sett & Lap',
                'icon' => 'ri-wallet-3-line',
                'items' => [
                    // Tab Data Deposit, History Saldo User & Mutasi.
                    'superadmin.deposits' => [
                        'label' => 'Data Deposit',
                        'route' => 'superadmin.deposits.index',
                        'active' => ['superadmin.deposits.*', 'superadmin.wallet-adjustment.*', 'superadmin.mutations.*'],
                    ],
                    // Lihat = lihat pengaturan, Kelola = ubah kredensial Duitku.
                    'superadmin.payment-gateway' => [
                        'label' => 'Payment Gateway',
                        'route' => 'superadmin.payment-gateway.setting',
                        'active' => 'superadmin.payment-gateway.*',
                    ],
                    // Pengajuan, verifikasi rekening, dan kredensial Duitku Disbursement (tab).
                    'superadmin.withdrawals' => [
                        'label' => 'Penarikan Saldo',
                        'route' => 'superadmin.withdrawals.index',
                        'active' => ['superadmin.withdrawals.*', 'superadmin.bank-accounts.*', 'superadmin.disbursement.*', 'superadmin.payouts.*'],
                        'superadmin_only' => true,
                    ],
                    // Tab Mutasi di Data Deposit: semua uang masuk & keluar lewat Duitku. Khusus superadmin.
                    'superadmin.mutations' => [
                        'label' => 'Mutasi',
                        'route' => 'superadmin.mutations.index',
                        'active' => 'superadmin.mutations.*',
                        'superadmin_only' => true,
                        'sidebar' => false,
                    ],
                    'superadmin.wallet-adjustment' => [
                        'label' => 'Koreksi Saldo',
                        'route' => 'superadmin.wallet-adjustment.create',
                        'active' => 'superadmin.wallet-adjustment.*',
                        'superadmin_only' => true,
                        'sidebar' => false,
                    ],
                ],
            ],
            // Marketing bizbos (dulu "Tools"). Disusun sebagai satu alur: cari → pilih → sapa → ngobrol, plus konten.
            // Kunci izin, route & fungsi tidak berubah; yang berubah hanya label, urutan & ikon. Kunci grup tetap 'tools'
            // (dipakai Menu::withSuperadminOwnApps untuk menambahkan submenu WhatsApp di bawahnya).
            'tools' => [
                'label' => 'Marketing',
                'icon' => 'ri-megaphone-line',
                'items' => [
                    // 1 · Cari: Open Places (gratis, 10.000/bulan) — halaman & kode sama dengan Google Places.
                    'superadmin.tools.open-places' => [
                        'label' => 'Cari pelanggan',
                        'item_icon' => 'ri-map-pin-line',
                        'route' => 'superadmin.tools.open-places.index',
                        'active' => 'superadmin.tools.open-places.*',
                        'superadmin_only' => true,
                    ],
                    // 1 · Cari: Google Maps (Places API resmi, berbayar per pencarian).
                    'superadmin.tools.google-places' => [
                        'label' => 'Cari via Google',
                        'item_icon' => 'ri-google-line',
                        'route' => 'superadmin.tools.google-places.index',
                        'active' => 'superadmin.tools.google-places.*',
                    ],
                    // 2 · Pilih: calon pelanggan tersimpan, dengan status follow-up & tombol sapa.
                    'superadmin.tools.prospects' => [
                        'label' => 'Prospek',
                        'item_icon' => 'ri-list-check-3',
                        'route' => 'superadmin.tools.prospects.index',
                        'active' => 'superadmin.tools.prospects.*',
                        'superadmin_only' => true,
                    ],
                    // 3–4 · Sapa & ngobrol: WhatsApp branch superadmin + DM/komentar sosmed resmi bizbos, Agent Bizbos, Antrean Sapa.
                    'superadmin.tools.inbox' => [
                        'label' => 'Percakapan & sapa',
                        'item_icon' => 'ri-chat-smile-2-line',
                        'route' => 'superadmin.tools.inbox.index',
                        'active' => 'superadmin.tools.inbox.*',
                        'superadmin_only' => true,
                    ],
                    // 3 · Sapa lewat email: kirim email penawaran (blast) & baca inbox email hosting tersendiri.
                    'superadmin.tools.email-blast' => [
                        'label' => 'Email penawaran',
                        'item_icon' => 'ri-mail-send-line',
                        'route' => 'superadmin.tools.email-blast.index',
                        'active' => 'superadmin.tools.email-blast.*',
                        'superadmin_only' => true,
                    ],
                    // Jalur konten: rencana & jadwal posting, riset, SEO, kompetitor, artikel. Berisi biaya AI, khusus superadmin.
                    'superadmin.tools.content' => [
                        'label' => 'Konten & riset',
                        'item_icon' => 'ri-quill-pen-line',
                        'route' => 'superadmin.tools.content.index',
                        'active' => 'superadmin.tools.content.*',
                        'superadmin_only' => true,
                    ],
                    // Ruang chat AI untuk superadmin (penyedia & model dari Settings › AI). Berisi biaya API, jadi khusus superadmin.
                    'superadmin.tools.ai-assistant' => [
                        'label' => 'Asisten AI',
                        'item_icon' => 'ri-sparkling-line',
                        'route' => 'superadmin.ai-assistant.index',
                        'active' => 'superadmin.ai-assistant.*',
                        'superadmin_only' => true,
                    ],
                    // Satu pintu ke semua pengaturan marketing (agent, sapa, konten, riset, akun sosmed). Hanya tautan & status.
                    'superadmin.tools.marketing' => [
                        'label' => 'Pengaturan marketing',
                        'item_icon' => 'ri-settings-4-line',
                        'route' => 'superadmin.tools.marketing.settings',
                        'active' => ['superadmin.tools.marketing.*', 'superadmin.tools.social.*'],
                        'superadmin_only' => true,
                    ],
                    // Instagram, Facebook Page, TikTok & YouTube resmi bizbos (OAuth). Dibuka dari Pengaturan marketing, tidak di sidebar.
                    'superadmin.tools.social' => [
                        'label' => 'Akun Sosmed',
                        'route' => 'superadmin.tools.social.index',
                        'active' => 'superadmin.tools.social.*',
                        'superadmin_only' => true,
                        'sidebar' => false,
                    ],
                ],
            ],
            'settings' => [
                'label' => 'Settings',
                'icon' => 'ri-settings-3-line',
                'items' => [
                    'superadmin.roles' => [
                        'label' => 'Role',
                        'route' => 'superadmin.roles.index',
                        'active' => 'superadmin.roles.*',
                        'superadmin_only' => true,
                    ],
                    // App Key/Secret Lazada (nanti TikTok Shop & Shopee) untuk tab Marketplace di Catalog Online. Berisi rahasia, khusus superadmin.
                    'superadmin.marketplace-apps' => [
                        'label' => 'Marketplace Apps',
                        'route' => 'superadmin.marketplace-apps.index',
                        'active' => 'superadmin.marketplace-apps.*',
                        'superadmin_only' => true,
                    ],
                    // Berisi API key penyedia AI, jadi khusus superadmin.
                    'superadmin.ai' => [
                        'label' => 'AI',
                        'route' => 'superadmin.ai.index',
                        'active' => 'superadmin.ai.*',
                        'superadmin_only' => true,
                    ],
                    // Widget tanya-jawab di header bizbos.id (jawaban dari AI + konten Website).
                    'superadmin.web.live-chat' => [
                        'label' => 'Live Chat',
                        'route' => 'superadmin.web.live-chat.edit',
                        'active' => 'superadmin.web.live-chat.*',
                    ],
                    // Antrean email/job, job gagal, pembayaran & transfer yang tertahan.
                    'superadmin.monitor' => [
                        'label' => 'Antrean & Tugas',
                        'route' => 'superadmin.monitor.index',
                        'active' => 'superadmin.monitor.*',
                        'superadmin_only' => true,
                    ],
                    // Semua email aplikasi + status kirim & kirim ulang. Berisi alamat email user, jadi khusus superadmin.
                    'superadmin.emails' => [
                        'label' => 'Riwayat Email',
                        'route' => 'superadmin.emails.index',
                        'active' => 'superadmin.emails.*',
                        'superadmin_only' => true,
                    ],
                    // Tab Pengunjung Website (bizbos.id) & Aktivitas Pengguna (app.bizbos). Berisi IP, jadi khusus superadmin.
                    'superadmin.activity' => [
                        'label' => 'Aktivitas & Pengunjung',
                        'route' => 'superadmin.activity.visitors',
                        'active' => 'superadmin.activity.*',
                        'superadmin_only' => true,
                    ],
                    // Berisi seluruh data, jadi khusus superadmin.
                    'superadmin.backups' => [
                        'label' => 'Backup Database',
                        'route' => 'superadmin.backups.index',
                        'active' => 'superadmin.backups.*',
                        'superadmin_only' => true,
                    ],
                ],
                // Konten website bizbos yang dibaca fe-konexa lewat API.
                'submenus' => [
                    'website' => [
                        'label' => 'Website',
                        'items' => [
                            'superadmin.web.meta-tags' => ['label' => 'Meta Tags', 'route' => 'superadmin.web.meta-tags.index', 'active' => 'superadmin.web.meta-tags.*'],
                            'superadmin.web.category-articles' => ['label' => 'Kategori Artikel', 'route' => 'superadmin.web.category-articles.index', 'active' => 'superadmin.web.category-articles.*'],
                            'superadmin.web.articles' => ['label' => 'Artikel', 'route' => 'superadmin.web.articles.index', 'active' => 'superadmin.web.articles.*'],
                            'superadmin.web.faqs' => ['label' => 'FAQ', 'route' => 'superadmin.web.faqs.index', 'active' => 'superadmin.web.faqs.*'],
                            'superadmin.web.term-conditions' => ['label' => 'Syarat & Ketentuan', 'route' => 'superadmin.web.term-conditions.index', 'active' => 'superadmin.web.term-conditions.*'],
                            'superadmin.web.category-videos' => ['label' => 'Kategori Video', 'route' => 'superadmin.web.category-videos.index', 'active' => 'superadmin.web.category-videos.*'],
                            'superadmin.web.videos' => ['label' => 'Video', 'route' => 'superadmin.web.videos.index', 'active' => 'superadmin.web.videos.*'],
                            'superadmin.web.headers' => ['label' => 'Header', 'route' => 'superadmin.web.headers.index', 'active' => 'superadmin.web.headers.*'],
                            'superadmin.web.home-sections' => ['label' => 'Susunan Beranda', 'route' => 'superadmin.web.home-sections.index', 'active' => ['superadmin.web.home-sections.*', 'superadmin.web.home-section-items.*']],
                            'superadmin.web.pages' => ['label' => 'Halaman', 'route' => 'superadmin.web.pages.index', 'active' => 'superadmin.web.pages.*'],
                            'superadmin.web.contact-messages' => ['label' => 'Pesan Masuk', 'route' => 'superadmin.web.contact-messages.index', 'active' => 'superadmin.web.contact-messages.*'],
                            'superadmin.web.features' => ['label' => 'Fitur', 'route' => 'superadmin.web.features.index', 'active' => 'superadmin.web.features.*'],
                            'superadmin.web.footers' => ['label' => 'Footer', 'route' => 'superadmin.web.footers.index', 'active' => 'superadmin.web.footers.*'],
                            'superadmin.web.setting' => ['label' => 'Pengaturan Web', 'route' => 'superadmin.web.setting.edit', 'active' => 'superadmin.web.setting.*'],
                        ],
                    ],
                ],
            ],
        ],
    ],
];
