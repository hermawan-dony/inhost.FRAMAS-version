/**
 * IT Inventory Native Bilingual Engine (ID & EN)
 * Translates IT Inventory Dashboard, 1A, 1B, 1C, 1D, Log, Modals & Exports
 * 100% Local Dictionary — Tanpa Google Translator.
 */
(function (window, document) {
    'use strict';

    const I18N_DICT = {
        id: {
            // Loader
            loader_title: 'Menarik Data IT Inventory...',
            loader_sub: 'Memproses data transaksi & saldo stok dari database, mohon tunggu.',
            loader_data_msg: 'Menarik data...',
            loader_subklas: 'Memfilter sub-klasifikasi...',
            loader_dept: 'Memfilter departemen...',
            loader_stok: 'Memuat ulang data stok...',
            loader_dec: 'Menyesuaikan tampilan desimal...',
            loader_tab: 'Membuka tab laporan...',

            // Inactive Banner
            mod_inactive_title: 'Modul IT Inventory Non-Aktif',
            mod_inactive_desc: 'Fitur IT Inventory sedang dinonaktifkan untuk perusahaan ini. Untuk mengaktifkannya, silakan ubah status IT Inventory menjadi <strong>Aktif</strong> pada menu <em>Kelola Perusahaan</em>.',

            // Top Tabs
            tab_home: 'Dashboard Home',
            tab_1a: '1A - Pemasukan Barang',
            tab_1b: '1B - Pengeluaran Barang',
            tab_1c: '1C - Posisi WIP',
            tab_1d: '1D - Mutasi Barang',
            tab_log: 'Log Perubahan Data',

            // Home Banner
            home_banner_title: 'Bea Cukai IT Inventory Report',
            home_compliance_desc: 'Guna memenuhi ketentuan Peraturan Direktur Jenderal Bea Dan Cukai Nomor <strong style="color:var(--primary); font-weight:700;">PER-6/BC/2023</strong> / <strong style="color:var(--primary); font-weight:700;">PER-02/BC/2019</strong> Tentang Tata Laksana Kawasan Berikat dan Tempat Penimbunan Berikat.',
            lbl_year: 'Tahun:',
            btn_refresh: 'Refresh',
            btn_read_reg: '<i class="fa-regular fa-file-pdf"></i> Lihat Peraturan',
            reg_open_title: 'Buka PDF PER-6/BC/2023 (Bahasa Indonesia)',
            reg_dl_title: 'Download PDF PER-6/BC/2023 (Bahasa Indonesia)',
            reg_menu_id: '🇮🇩 Indonesia (Asli)',
            reg_menu_en: '🇬🇧 English (Terjemahan)',
            reg_action_open: 'Buka',
            reg_action_dl: 'Unduh',
            home_instruction: 'Silahkan pilih Laporan yang ingin ditampilkan atau pantau ringkasan performa kepabeanan di bawah:',

            // Home 7 Tiles
            tile_1a: 'Pemasukan Barang',
            tile_1b: 'Pengeluaran Barang',
            tile_1c: 'Posisi WIP',
            tile_1d_rm: 'Mutasi Bahan Baku',
            tile_1d_fg: 'Mutasi Barang Jadi',
            tile_1d_cg: 'Mutasi Mesin/Peralatan',
            tile_1d_w: 'Mutasi Scrap',

            // Home 4 KPI Cards
            kpi_1a_title: 'Pemasukan Barang (1A)',
            kpi_1b_title: 'Pengeluaran Barang (1B)',
            kpi_1c_title: 'Posisi Barang WIP (1C)',
            kpi_1d_title: 'Master Barang & Mutasi (1D)',
            badge_year_prefix: 'Tahun',
            badge_wip_floor: 'Lantai Produksi',
            lbl_docs: 'Dokumen',
            lbl_items: 'Item',
            lbl_wip_sku: 'SKU / Item Dalam Proses',
            lbl_total_sku: 'Total SKU Terdaftar',
            lbl_total_vol_qty: 'Total Volume / Qty:',
            lbl_total_customs_val: 'Total Nilai Pabean:',
            lbl_total_cif_val: 'Total Nilai CIF:',
            lbl_delivery_val: 'Harga Penyerahan:',
            lbl_total_bal_qty: 'Total Kuantitas Saldo:',
            lbl_wip_audit_status: 'Status Audit WIP:',
            val_wip_ready: '<i class="fa-solid fa-circle-check"></i> Siap Audit Fisik',
            lbl_reg_rule: 'Ketentuan Regulasi:',
            val_reg_article: 'PER-6/BC/2023 Pasal 14',
            lbl_rm_count: 'Bahan Baku (RM):',
            lbl_fg_count: 'Barang Jadi (FG):',
            lbl_cg_waste_count: 'Mesin & Modal (CG) / Sisa:',
            link_open_1a: 'Buka Laporan 1A Lengkap <i class="fa-solid fa-arrow-right"></i>',
            link_open_1b: 'Buka Laporan 1B Lengkap <i class="fa-solid fa-arrow-right"></i>',
            link_open_1c: 'Buka Posisi WIP 1C <i class="fa-solid fa-arrow-right"></i>',
            link_open_1d: 'Buka Mutasi Persediaan 1D <i class="fa-solid fa-arrow-right"></i>',

            // Home Charts & Feeds
            chart_trend_title: 'Tren Arus Dokumen Pabean Bulanan',
            btn_metric_nilai: '💰 Nilai (Rp)',
            btn_metric_qty: '📦 Qty Satuan',
            btn_metric_docs: '📑 Dokumen',
            chart_ds_in: 'Pemasukan (1A)',
            chart_ds_out: 'Pengeluaran (1B)',
            chart_unit_docs: ' Dokumen',
            chart_donut_title: 'Komposisi Dokumen Pabean',
            lbl_total_prefix: 'Total:',
            lbl_doc_unit_short: 'Dok',
            chart_empty_msg: 'Belum ada transaksi dokumen pabean pada tahun ini.',
            feed_in_title: '5 Dokumen Pemasukan Terkini (1A - Inbound)',
            feed_out_title: '5 Dokumen Pengeluaran Terkini (1B - Outbound)',
            link_view_all: 'Lihat Semua ➔',
            th_bc_doc: 'Dokumen BC',
            th_date: 'Tanggal',
            th_sender_vendor: 'Pengirim / Vendor',
            th_recipient_buyer: 'Penerima / Buyer',
            th_item_desc: 'Uraian Barang',
            th_unit_qty: 'Qty Satuan',
            th_customs_val: 'Nilai Pabean',
            th_action: 'Aksi',
            btn_open: 'Buka ↗',
            feed_in_empty: 'Belum ada data pemasukan tercatat.',
            feed_out_empty: 'Belum ada data pengeluaran tercatat.',

            // Compliance Checklist & Footer
            comp_title: 'Status Kepatuhan Kriteria IT Inventory (PER-6/BC/2023 & PER-02/BC/2019)',
            comp_badge: '● 100% COMPLIANT & REALTIME',
            comp_1_t: 'Pencatatan Pemasukan Realtime',
            comp_1_d: 'Integrasi dokumen BC 2.3, BC 4.0, BC 2.7 terhubung langsung ke mutasi stok bahan baku.',
            comp_2_t: 'Pencatatan Pengeluaran & Ekspor',
            comp_2_d: 'Verifikasi dokumen BC 3.0, BC 2.5, BC 4.1 otomatis memotong saldo persediaan barang jadi.',
            comp_3_t: 'Traceability WIP & Konversi Bahan',
            comp_3_d: 'Pemantauan posisi barang dalam proses (WIP) dapat diaudit per batch kerja & formula konversi.',
            comp_4_t: 'Akses Khusus Pejabat Bea Cukai 24/7',
            comp_4_d: 'Portal Host to Host independen dan read-only siap diakses auditor kepabeanan kapan saja.',
            home_footer: 'Portal CEISA 4.0 Host to Host IT Inventory &bull; Dikembangkan Sesuai Regulasi Ditjen Bea dan Cukai RI',

            // Toolbars & Filters
            lbl_periode: 'Periode:',
            lbl_to: '-s/d-',
            lbl_cutoff: 'Tanggal Cut-off:',
            lbl_bc: 'BC:',
            opt_all_bc: '- SEMUA BC -',
            lbl_klas: 'Klas:',
            lbl_subklas: 'Sub-Klas:',
            opt_all_klas: '-- SEMUA KLAS --',
            opt_klas_rm_full: 'Raw Materials (Bahan Baku & Penolong)',
            opt_klas_rm: 'Raw Materials',
            opt_klas_sm_full: 'Supporting Material (Bahan Penolong)',
            opt_klas_sm: 'Supporting Material',
            opt_klas_fg: 'Finished Goods',
            opt_klas_cg: 'Capital Goods',
            opt_klas_w: 'Wastes',
            opt_klas_wip: 'Work In Progress',
            lbl_dept: '<i class="fa-solid fa-building-user"></i> Dept:',
            opt_all_dept: '-- SEMUA DEPT (ALL) --',
            opt_all_with_dept: '🏢 Semua Ber-Dept',
            opt_no_dept: '⚪ Belum Ber-Dept',
            btn_admin_tools: '<i class="fa-solid fa-wand-magic-sparkles"></i> 🛠️ Admin Tools (1D) <i class="fa-solid fa-caret-down" style="font-size:9px;"></i>',
            btn_show: '<i class="fa-solid fa-desktop"></i> Tampilkan',
            btn_reset_col: '<i class="fa-solid fa-arrows-left-right-to-line"></i> Reset Kolom',
            btn_print_pdf: '<i class="fa-solid fa-file-pdf"></i> Cetak ke PDF',
            btn_export_xlsx: '<i class="fa-solid fa-file-excel"></i> Export ke XLSX',
            btn_load_data: '<i class="fa-solid fa-magnifying-glass"></i> Muat Data',
            btn_reset: '<i class="fa-solid fa-rotate-left"></i> Reset',
            btn_copy_grid: '<i class="fa-solid fa-clipboard"></i> Copy Grid',
            btn_save_excel_sm: '<i class="fa-solid fa-file-excel"></i> Save Excel (.xlsx)',
            ph_search_table: 'Filter Data / Cari Teks..',
            ph_search_log: 'Ketik kata kunci...',
            ph_instant_search: 'Cari instan di tabel (semua kolom)...',
            chk_group_mode: 'Tampilan Grup',
            chk_show_ext: 'Tampilkan No. AJU, Netto, Gross',
            chk_show_dec: 'Tampilkan Desimal',
            lbl_reg_ver_1d: 'Format:',
            opt_reg_per6: 'PER-6/BC/2023 (+ Kolom Jumlah)',
            opt_reg_legacy: 'Versi Lama (Tanpa Kolom Jumlah)',
            lbl_wip_total_badge: 'Total WIP:',
            lbl_rows_unit: 'Baris',
            lbl_rows_data: 'Baris Data',
            lbl_total_data: 'Total Data:',
            lbl_sort_hint: '<i class="fa-regular fa-lightbulb" style="color:#faad14;"></i> Klik judul kolom untuk mengurutkan (Sort ▲▼)',
            lbl_req_start: 'Tanggal Request Awal',
            lbl_req_end: 'Tanggal Request Akhir',
            lbl_search_kw: 'Kata Kunci Cari',

            // Stock Checkbox dynamic labels
            stok_all: 'Tampilkan Semua Stok',
            stok_rm: 'Tampilkan Semua Stok Bahan Baku / Penolong',
            stok_fg: 'Tampilkan Semua Stok Barang Jadi',
            stok_cg: 'Tampilkan Semua Stok Mesin dan Peralatan',
            stok_w: 'Tampilkan Semua Stok Scrap / Wastes',
            stok_wip: 'Tampilkan Semua Stok Barang Dalam Proses (WIP)',
            stok_prefix: 'Tampilkan Semua Stok ',

            // Report Banner Titles
            rpt_1a: 'Laporan Pemasukan Barang Per Dokumen Pabean (1A)',
            rpt_1b: 'Laporan Pengeluaran Barang Per Dokumen Pabean (1B)',
            rpt_1c: 'Laporan 1C - Posisi Barang Dalam Proses (WIP)',
            rpt_1d_prefix: 'Laporan Pertanggungjawaban Mutasi ',
            rpt_1d_kla_all: 'Barang',
            rpt_1d_kla_rm: 'Bahan Baku dan Bahan Penolong',
            rpt_1d_kla_sm: 'Bahan Penolong (Supporting Material)',
            rpt_1d_kla_fg: 'Barang Jadi',
            rpt_1d_kla_cg: 'Mesin dan Peralatan',
            rpt_1d_kla_w: 'Barang Sisa / Scrap',
            rpt_1d_kla_wip: 'Barang Dalam Proses (WIP)',

            // Table Headers 1A/1B
            th_no: 'No.',
            th_customs_doc_grp: 'Dokumen Pabean',
            th_receipt_1a: 'Bukti Penerimaan',
            th_receipt_1b: 'Bukti Pengeluaran',
            th_type: 'Jenis',
            th_number: 'Nomor',
            th_shipper_1a: 'Pengirim Barang',
            th_consignee_1b: 'Penerima Barang',
            th_item_code: 'Kode Barang',
            th_hs_code: 'HS Kode',
            th_item_name: 'Nama Barang',
            th_dept: 'Departemen',
            th_klas: 'Klasifikasi',
            th_sat_short: 'Sat',
            th_qty_short: 'Jumlah',
            th_curr: 'Kurs',
            th_val: 'Nilai',
            th_idr_price: 'Harga Rupiah',
            th_aju_no: 'No. AJU',
            th_netto: 'Netto',
            th_gross: 'Gross',

            // Table Headers 1C
            th_item_desc_1c: 'Uraian Barang',
            th_model: 'Model',
            th_unit: 'Satuan',
            th_wip_qty: 'Jumlah Stok WIP',
            th_status: 'Status',
            badge_wip_active: 'Aktif di WIP',
            tfoot_total_wip: 'TOTAL STOK WIP:',

            // Table Headers 1D
            th_1d_stok: 'Jumlah<br>Barang',
            th_1d_awal: 'Saldo Awal',
            th_1d_masuk: 'Pemasukan',
            th_1d_keluar: 'Pengeluaran',
            th_1d_adj: 'Penyesuaian',
            th_1d_akhir: 'Saldo Akhir',
            th_1d_so: 'Stok Opname',
            th_1d_selisih: 'Selisih',
            th_1d_ket: 'Keterangan',
            badge_sesuai: 'Sesuai',
            badge_lebih: 'Selisih Lebih',
            badge_kurang: 'Selisih Kurang',
            tfoot_total: 'TOTAL:',

            // Log Headers & Badges
            log_req_date: 'Tgl Request',
            log_entity: 'Nama Entitas / Perusahaan',
            log_req_user: 'User Request',
            log_reason: 'Alasan Unposting',
            log_appv_user: 'User Appv',
            log_appv_date: 'Tgl Appv',
            log_archive: 'Arsip Revisi',
            log_approved: 'Disetujui',
            log_rejected: 'Ditolak',
            log_submitted: 'Diajukan',
            log_btn_detail: 'Detail',
            empty_table: 'Tidak ada data yang ditemukan untuk kriteria filter ini.',

            // Context Menu & Admin Tools
            ctx_admin_hdr: 'Menu Khusus Admin',
            ctx_fix_minus_sel: '<i class="fa-solid fa-circle-check"></i> Fix Stok Minus (Pilihan)',
            ctx_fix_minus_batch: '<i class="fa-solid fa-bolt" style="color:#faad14;"></i> ⚡ Fix Semua Stok Minus (Batch)',
            ctx_fix_klas: '<i class="fa-solid fa-tags" style="color:#722ed1;"></i> Fix Salah Klas',
            ctx_fix_dobel: '<i class="fa-solid fa-code-compare" style="color:#eb2f96;"></i> Fix Kode Dobel',
            ctx_fix_satuan: '<i class="fa-solid fa-scale-balanced" style="color:#fa8c16;"></i> Fix Satuan Beda',
            ctx_sort: '<i class="fa-solid fa-arrow-down-a-z" style="color:#1890ff; width:16px;"></i> Sort',
            ctx_filter: '<i class="fa-solid fa-filter" style="color:#52c41a; width:16px;"></i> Filter',
            ctx_export: '<i class="fa-solid fa-file-excel" style="color:#13c2c2; width:16px;"></i> Export',
            ctx_copy: '<i class="fa-solid fa-copy" style="color:#faad14; width:16px;"></i> Copy ke Clipboard',
            ctx_fix_minus: '<i class="fa-solid fa-circle-check" style="width:16px;"></i> Fix Stok Minus',

            // Modals & Popups
            modal_mutasi_title: 'Detail Mutasi',
            modal_mutasi_loading: 'Memuat rincian breakdown mutasi...',
            btn_popout: '<i class="fa-solid fa-arrow-up-right-from-square"></i> Pop-out',
            btn_excel_sm: '<i class="fa-solid fa-file-excel"></i> Excel',
            btn_close: 'Tutup',
            modal_rev_title: 'Detail Arsip Revisi Data (bc_1ab2_revisi)',
            modal_rev_loading: 'Memuat detail revisi...',
            mut_in_label: 'MASUK',
            mut_out_label: 'KELUAR',
            mut_period_prefix: 'Periode:',
            mut_tx_word: 'Transaksi',
            mut_err_load: 'Gagal memuat rincian',
            mut_total_tx: 'Total Transaksi:',
            mut_empty: 'Tidak ada transaksi rincian mutasi untuk barang ini.',
            mut_th_code: 'Kode Brg',
            mut_th_sat: 'Sat',
            mut_th_qty: 'Jumlah',
            mut_th_docdate: 'Tgl Bukti',
            mut_th_docno: 'No. Bukti',
            mut_th_nodaf: 'Nomor Daftar',
            mut_th_tgldaf: 'Tgl Daftar',
            mut_th_aju: 'Nomor AJU',
            mut_th_tglproses: 'Tgl Proses',
            swal_col_reset_t: 'Ukuran Kolom Direset',
            swal_col_reset_m: 'Lebar kolom tabel telah dikembalikan ke ukuran standar bawaan.'
        },
        en: {
            // Loader
            loader_title: 'Fetching IT Inventory Data...',
            loader_sub: 'Processing transactions & stock balances from database, please wait.',
            loader_data_msg: 'Loading data...',
            loader_subklas: 'Filtering sub-classification...',
            loader_dept: 'Filtering department...',
            loader_stok: 'Reloading stock data...',
            loader_dec: 'Updating decimal display...',
            loader_tab: 'Opening report tab...',

            // Inactive Banner
            mod_inactive_title: 'IT Inventory Module Disabled',
            mod_inactive_desc: 'The IT Inventory feature is currently disabled for this company. To enable it, please set IT Inventory status to <strong>Active</strong> in <em>Manage Company</em>.',

            // Top Tabs
            tab_home: 'Dashboard Home',
            tab_1a: '1A - Incoming Goods',
            tab_1b: '1B - Outgoing Goods',
            tab_1c: '1C - WIP Position',
            tab_1d: '1D - Inventory Movement',
            tab_log: 'Data Revision Log',

            // Home Banner
            home_banner_title: 'Customs IT Inventory Report',
            home_compliance_desc: 'In compliance with Regulation of the Directorate General of Customs and Excise No. <strong style="color:var(--primary); font-weight:700;">PER-6/BC/2023</strong> / <strong style="color:var(--primary); font-weight:700;">PER-02/BC/2019</strong> Regarding Bonded Zones and Bonded Storage Procedures.',
            lbl_year: 'Year:',
            btn_refresh: 'Refresh',
            btn_read_reg: '<i class="fa-regular fa-file-pdf"></i> View Regulation',
            reg_open_title: 'Open PDF PER-6/BC/2023 (English Version)',
            reg_dl_title: 'Download PDF PER-6/BC/2023 (English Version)',
            reg_menu_id: '🇮🇩 Indonesian (Original)',
            reg_menu_en: '🇬🇧 English (Translation)',
            reg_action_open: 'Open',
            reg_action_dl: 'Download',
            home_instruction: 'Please select a report to view or monitor the customs performance summary below:',

            // Home 7 Tiles
            tile_1a: 'Incoming Goods',
            tile_1b: 'Outgoing Goods',
            tile_1c: 'WIP Position',
            tile_1d_rm: 'Raw Material Movement',
            tile_1d_fg: 'Finished Goods Movement',
            tile_1d_cg: 'Machinery & Equipment',
            tile_1d_w: 'Scrap & Waste Movement',

            // Home 4 KPI Cards
            kpi_1a_title: 'Incoming Goods (1A)',
            kpi_1b_title: 'Outgoing Goods (1B)',
            kpi_1c_title: 'WIP Inventory Position (1C)',
            kpi_1d_title: 'Item Master & Movement (1D)',
            badge_year_prefix: 'Year',
            badge_wip_floor: 'Production Floor',
            lbl_docs: 'Documents',
            lbl_items: 'Items',
            lbl_wip_sku: 'SKU / Items in Process',
            lbl_total_sku: 'Total Registered SKUs',
            lbl_total_vol_qty: 'Total Volume / Qty:',
            lbl_total_customs_val: 'Total Customs Value:',
            lbl_total_cif_val: 'Total CIF Value:',
            lbl_delivery_val: 'Delivery Value:',
            lbl_total_bal_qty: 'Total Balance Qty:',
            lbl_wip_audit_status: 'WIP Audit Status:',
            val_wip_ready: '<i class="fa-solid fa-circle-check"></i> Ready for Physical Audit',
            lbl_reg_rule: 'Regulation:',
            val_reg_article: 'PER-6/BC/2023 Article 14',
            lbl_rm_count: 'Raw Materials (RM):',
            lbl_fg_count: 'Finished Goods (FG):',
            lbl_cg_waste_count: 'Machinery (CG) / Scrap:',
            link_open_1a: 'Open Full 1A Report <i class="fa-solid fa-arrow-right"></i>',
            link_open_1b: 'Open Full 1B Report <i class="fa-solid fa-arrow-right"></i>',
            link_open_1c: 'Open WIP Position 1C <i class="fa-solid fa-arrow-right"></i>',
            link_open_1d: 'Open Inventory Movement 1D <i class="fa-solid fa-arrow-right"></i>',

            // Home Charts & Feeds
            chart_trend_title: 'Monthly Customs Document Flow Trend',
            btn_metric_nilai: '💰 Value (IDR)',
            btn_metric_qty: '📦 Unit Qty',
            btn_metric_docs: '📑 Documents',
            chart_ds_in: 'Incoming (1A)',
            chart_ds_out: 'Outgoing (1B)',
            chart_unit_docs: ' Docs',
            chart_donut_title: 'Customs Document Composition',
            lbl_total_prefix: 'Total:',
            lbl_doc_unit_short: 'Docs',
            chart_empty_msg: 'No customs document transactions found for this year.',
            feed_in_title: 'Latest 5 Incoming Documents (1A - Inbound)',
            feed_out_title: 'Latest 5 Outgoing Documents (1B - Outbound)',
            link_view_all: 'View All ➔',
            th_bc_doc: 'Customs Doc',
            th_date: 'Date',
            th_sender_vendor: 'Sender / Vendor',
            th_recipient_buyer: 'Recipient / Buyer',
            th_item_desc: 'Item Description',
            th_unit_qty: 'Unit Qty',
            th_customs_val: 'Customs Value',
            th_action: 'Action',
            btn_open: 'Open ↗',
            feed_in_empty: 'No incoming records found.',
            feed_out_empty: 'No outgoing records found.',

            // Compliance Checklist & Footer
            comp_title: 'IT Inventory Compliance Status (PER-6/BC/2023 & PER-02/BC/2019)',
            comp_badge: '● 100% COMPLIANT & REALTIME',
            comp_1_t: 'Realtime Inbound Recording',
            comp_1_d: 'BC 2.3, BC 4.0, and BC 2.7 document integrations update raw material stock movements directly.',
            comp_2_t: 'Outbound & Export Recording',
            comp_2_d: 'Verification of BC 3.0, BC 2.5, and BC 4.1 documents automatically deducts finished goods balances.',
            comp_3_t: 'WIP Traceability & Material Conversion',
            comp_3_d: 'Work-in-progress (WIP) positions can be audited per work batch & conversion formula.',
            comp_4_t: '24/7 Customs Officer Dedicated Access',
            comp_4_d: 'Independent, read-only Host-to-Host portal ready for customs auditor inspection anytime.',
            home_footer: 'CEISA 4.0 Host to Host IT Inventory Portal &bull; Developed in Compliance with Indonesian Customs Regulations',

            // Toolbars & Filters
            lbl_periode: 'Period:',
            lbl_to: 'to',
            lbl_cutoff: 'Cut-off Date:',
            lbl_bc: 'BC:',
            opt_all_bc: '- ALL BC -',
            lbl_klas: 'Class:',
            lbl_subklas: 'Sub-Class:',
            opt_all_klas: '-- ALL CLASSES --',
            opt_klas_rm_full: 'Raw Materials (Raw & Supporting)',
            opt_klas_rm: 'Raw Materials',
            opt_klas_sm_full: 'Supporting Material (Auxiliary)',
            opt_klas_sm: 'Supporting Material',
            opt_klas_fg: 'Finished Goods',
            opt_klas_cg: 'Capital Goods',
            opt_klas_w: 'Wastes / Scrap',
            opt_klas_wip: 'Work In Progress',
            lbl_dept: '<i class="fa-solid fa-building-user"></i> Dept:',
            opt_all_dept: '-- ALL DEPTS --',
            opt_all_with_dept: '🏢 All Assigned Dept',
            opt_no_dept: '⚪ Unassigned Dept',
            btn_admin_tools: '<i class="fa-solid fa-wand-magic-sparkles"></i> 🛠️ Admin Tools (1D) <i class="fa-solid fa-caret-down" style="font-size:9px;"></i>',
            btn_show: '<i class="fa-solid fa-desktop"></i> Show',
            btn_reset_col: '<i class="fa-solid fa-arrows-left-right-to-line"></i> Reset Cols',
            btn_print_pdf: '<i class="fa-solid fa-file-pdf"></i> Print PDF',
            btn_export_xlsx: '<i class="fa-solid fa-file-excel"></i> Export XLSX',
            btn_load_data: '<i class="fa-solid fa-magnifying-glass"></i> Load Data',
            btn_reset: '<i class="fa-solid fa-rotate-left"></i> Reset',
            btn_copy_grid: '<i class="fa-solid fa-clipboard"></i> Copy Grid',
            btn_save_excel_sm: '<i class="fa-solid fa-file-excel"></i> Save Excel (.xlsx)',
            ph_search_table: 'Filter Data / Search Text..',
            ph_search_log: 'Type keyword...',
            ph_instant_search: 'Instant search in table (all columns)...',
            chk_group_mode: 'Group View',
            chk_show_ext: 'Show AJU No., Net, Gross',
            chk_show_dec: 'Show Decimals',
            lbl_reg_ver_1d: 'Format:',
            opt_reg_per6: 'PER-6/BC/2023 (+ Current Stock Col)',
            opt_reg_legacy: 'Legacy View (Hide Current Stock)',
            lbl_wip_total_badge: 'Total WIP:',
            lbl_rows_unit: 'Rows',
            lbl_rows_data: 'Data Rows',
            lbl_total_data: 'Total Data:',
            lbl_sort_hint: '<i class="fa-regular fa-lightbulb" style="color:#faad14;"></i> Click column header to sort (Sort ▲▼)',
            lbl_req_start: 'Request Start Date',
            lbl_req_end: 'Request End Date',
            lbl_search_kw: 'Search Keyword',

            // Stock Checkbox dynamic labels
            stok_all: 'Show All Stock',
            stok_rm: 'Show All Raw & Supporting Material Stock',
            stok_fg: 'Show All Finished Goods Stock',
            stok_cg: 'Show All Machinery & Equipment Stock',
            stok_w: 'Show All Scrap / Waste Stock',
            stok_wip: 'Show All Work In Progress (WIP) Stock',
            stok_prefix: 'Show All Stock: ',

            // Report Banner Titles
            rpt_1a: 'Incoming Goods Report Per Customs Document (1A)',
            rpt_1b: 'Outgoing Goods Report Per Customs Document (1B)',
            rpt_1c: 'Report 1C - Work In Progress (WIP) Position',
            rpt_1d_prefix: 'Inventory Movement Report - ',
            rpt_1d_kla_all: 'All Items',
            rpt_1d_kla_rm: 'Raw & Supporting Materials',
            rpt_1d_kla_sm: 'Supporting Materials',
            rpt_1d_kla_fg: 'Finished Goods',
            rpt_1d_kla_cg: 'Machinery & Equipment',
            rpt_1d_kla_w: 'Scrap / Waste Goods',
            rpt_1d_kla_wip: 'Work In Progress (WIP)',

            // Table Headers 1A/1B
            th_no: 'No.',
            th_customs_doc_grp: 'Customs Document',
            th_receipt_1a: 'Receiving Receipt',
            th_receipt_1b: 'Issuing Slip',
            th_type: 'Type',
            th_number: 'Number',
            th_shipper_1a: 'Shipper / Sender',
            th_consignee_1b: 'Consignee / Recipient',
            th_item_code: 'Item Code',
            th_hs_code: 'HS Code',
            th_item_name: 'Item Name',
            th_dept: 'Department',
            th_klas: 'Classification',
            th_sat_short: 'Unit',
            th_qty_short: 'Qty',
            th_curr: 'Curr',
            th_val: 'Value',
            th_idr_price: 'IDR Value',
            th_aju_no: 'AJU No.',
            th_netto: 'Net Weight',
            th_gross: 'Gross Weight',

            // Table Headers 1C
            th_item_desc_1c: 'Item Description',
            th_model: 'Model',
            th_unit: 'Unit',
            th_wip_qty: 'WIP Stock Qty',
            th_status: 'Status',
            badge_wip_active: 'Active in WIP',
            tfoot_total_wip: 'TOTAL WIP STOCK:',

            // Table Headers 1D
            th_1d_stok: 'Current<br>Stock',
            th_1d_awal: 'Beginning Bal.',
            th_1d_masuk: 'Receipts',
            th_1d_keluar: 'Issues',
            th_1d_adj: 'Adjustment',
            th_1d_akhir: 'Ending Bal.',
            th_1d_so: 'Stock Opname',
            th_1d_selisih: 'Variance',
            th_1d_ket: 'Remarks',
            badge_sesuai: 'Matched',
            badge_lebih: 'Surplus',
            badge_kurang: 'Shortage',
            tfoot_total: 'TOTAL:',

            // Log Headers & Badges
            log_req_date: 'Request Date',
            log_entity: 'Entity / Company Name',
            log_req_user: 'Requested By',
            log_reason: 'Unpost Reason',
            log_appv_user: 'Approved By',
            log_appv_date: 'Approved Date',
            log_archive: 'Revision Archive',
            log_approved: 'Approved',
            log_rejected: 'Rejected',
            log_submitted: 'Submitted',
            log_btn_detail: 'Detail',
            empty_table: 'No records found matching the selected filter criteria.',

            // Context Menu & Admin Tools
            ctx_admin_hdr: 'Admin Menu',
            ctx_fix_minus_sel: '<i class="fa-solid fa-circle-check"></i> Fix Negative Stock (Selected)',
            ctx_fix_minus_batch: '<i class="fa-solid fa-bolt" style="color:#faad14;"></i> ⚡ Fix All Negative Stock (Batch)',
            ctx_fix_klas: '<i class="fa-solid fa-tags" style="color:#722ed1;"></i> Fix Wrong Class',
            ctx_fix_dobel: '<i class="fa-solid fa-code-compare" style="color:#eb2f96;"></i> Fix Duplicate Code',
            ctx_fix_satuan: '<i class="fa-solid fa-scale-balanced" style="color:#fa8c16;"></i> Fix Unit Mismatch',
            ctx_sort: '<i class="fa-solid fa-arrow-down-a-z" style="color:#1890ff; width:16px;"></i> Sort',
            ctx_filter: '<i class="fa-solid fa-filter" style="color:#52c41a; width:16px;"></i> Filter',
            ctx_export: '<i class="fa-solid fa-file-excel" style="color:#13c2c2; width:16px;"></i> Export',
            ctx_copy: '<i class="fa-solid fa-copy" style="color:#faad14; width:16px;"></i> Copy to Clipboard',
            ctx_fix_minus: '<i class="fa-solid fa-circle-check" style="width:16px;"></i> Fix Negative Stock',

            // Modals & Popups
            modal_mutasi_title: 'Movement Detail',
            modal_mutasi_loading: 'Loading movement breakdown details...',
            btn_popout: '<i class="fa-solid fa-arrow-up-right-from-square"></i> Pop-out',
            btn_excel_sm: '<i class="fa-solid fa-file-excel"></i> Excel',
            btn_close: 'Close',
            modal_rev_title: 'Data Revision Archive Detail (bc_1ab2_revisi)',
            modal_rev_loading: 'Loading revision details...',
            mut_in_label: 'INBOUND',
            mut_out_label: 'OUTBOUND',
            mut_period_prefix: 'Period:',
            mut_tx_word: 'Transactions',
            mut_err_load: 'Failed to load details',
            mut_total_tx: 'Total Transactions:',
            mut_empty: 'No movement breakdown transactions found for this item.',
            mut_th_code: 'Item Code',
            mut_th_sat: 'Unit',
            mut_th_qty: 'Qty',
            mut_th_docdate: 'Receipt Date',
            mut_th_docno: 'Receipt No.',
            mut_th_nodaf: 'Reg. No.',
            mut_th_tgldaf: 'Reg. Date',
            mut_th_aju: 'AJU No.',
            mut_th_tglproses: 'Process Date',
            swal_col_reset_t: 'Column Widths Reset',
            swal_col_reset_m: 'Table column widths have been restored to default.'
        }
    };

    const ItInvI18n = {
        dict: I18N_DICT,
        currentLang: 'id',

        getLang() {
            let lang = localStorage.getItem('ceisa_app_lang') || localStorage.getItem('it_inv_lang') || 'id';
            if (lang !== 'en' && lang !== 'id') lang = 'id';
            this.currentLang = lang;
            return lang;
        },

        t(key, fallback = '') {
            const lang = this.currentLang || 'id';
            if (I18N_DICT[lang] && I18N_DICT[lang][key] !== undefined) {
                return I18N_DICT[lang][key];
            }
            if (I18N_DICT.id[key] !== undefined) {
                return I18N_DICT.id[key];
            }
            return fallback || key;
        },

        setLang(lang, notifyParent = true) {
            if (lang !== 'en' && lang !== 'id') lang = 'id';
            this.currentLang = lang;
            try {
                localStorage.setItem('ceisa_app_lang', lang);
                localStorage.setItem('it_inv_lang', lang);
            } catch (e) {}

            this.applyTranslations();
            this.updateSwitcherUI();

            if (notifyParent) {
                try {
                    if (window.parent && window.parent !== window) {
                        window.parent.postMessage({ type: 'IT_INV_LANG_CHANGE', lang: lang }, '*');
                    }
                } catch (e) {}
            }

            window.dispatchEvent(new CustomEvent('it_inv_language_changed', { detail: { lang } }));
        },

        applyTranslations() {
            const lang = this.currentLang || 'id';
            const d = I18N_DICT[lang] || I18N_DICT.id;
            document.documentElement.setAttribute('lang', lang);

            document.querySelectorAll('[data-i18n]').forEach(el => {
                const key = el.getAttribute('data-i18n');
                if (d[key] !== undefined) {
                    el.innerHTML = d[key];
                }
            });

            document.querySelectorAll('[data-i18n-text]').forEach(el => {
                const key = el.getAttribute('data-i18n-text');
                if (d[key] !== undefined) {
                    el.textContent = d[key];
                }
            });

            document.querySelectorAll('[data-i18n-placeholder]').forEach(el => {
                const key = el.getAttribute('data-i18n-placeholder');
                if (d[key] !== undefined) {
                    el.placeholder = d[key];
                }
            });

            document.querySelectorAll('[data-i18n-title]').forEach(el => {
                const key = el.getAttribute('data-i18n-title');
                if (d[key] !== undefined) {
                    el.title = d[key];
                }
            });

            // Dynamic Stock Checkbox Prefix (Capital Goods Sub-Klas)
            document.querySelectorAll('[data-i18n-stok-sub]').forEach(el => {
                const sub = el.getAttribute('data-i18n-stok-sub') || '';
                el.textContent = d.stok_prefix + sub;
            });
        },

        updateSwitcherUI() {
            const lang = this.currentLang;
            document.querySelectorAll('.it-inv-lang-btn').forEach(btn => {
                btn.classList.toggle('active', btn.getAttribute('data-lang') === lang);
            });
        },

        injectStyles() {
            if (document.getElementById('it-inv-i18n-styles')) return;
            const style = document.createElement('style');
            style.id = 'it-inv-i18n-styles';
            style.textContent = `
                .it-inv-lang-pill {
                    display: inline-flex;
                    align-items: center;
                    margin-left: auto;
                    margin-bottom: 3px;
                    background: var(--bg-card, #ffffff);
                    border: 1px solid var(--border-card, #d9d9d9);
                    border-radius: 16px;
                    padding: 1.5px;
                    gap: 1px;
                    flex-shrink: 0;
                    user-select: none;
                }
                .it-inv-lang-btn {
                    border: none;
                    background: transparent;
                    color: var(--text-muted, #64748b);
                    font-size: 9.5px;
                    font-weight: 700;
                    padding: 2px 7px;
                    border-radius: 14px;
                    cursor: pointer;
                    transition: all 0.15s ease;
                    display: inline-flex;
                    align-items: center;
                    gap: 3px;
                    line-height: 1.25;
                }
                .it-inv-lang-btn:hover {
                    color: var(--primary, #1890ff);
                    background: rgba(24, 144, 255, 0.08);
                }
                .it-inv-lang-btn.active {
                    background: var(--primary, #1890ff);
                    color: #ffffff !important;
                    box-shadow: 0 1px 4px rgba(24, 144, 255, 0.35);
                }
                body[data-theme="dark"] .it-inv-lang-pill {
                    background: #141414;
                    border-color: #303030;
                }
            `;
            document.head.appendChild(style);
        },

        renderSwitcherPill() {
            if (document.getElementById('itInvLangPill')) return;
            const nav = document.querySelector('.ant-tabs-nav');
            if (!nav) return;

            const pill = document.createElement('div');
            pill.id = 'itInvLangPill';
            pill.className = 'it-inv-lang-pill';
            pill.innerHTML = `
                <button type="button" class="it-inv-lang-btn ${this.currentLang === 'id' ? 'active' : ''}" data-lang="id" onclick="ItInvI18n.setLang('id')" title="Bahasa Indonesia">🇮🇩 ID</button>
                <button type="button" class="it-inv-lang-btn ${this.currentLang === 'en' ? 'active' : ''}" data-lang="en" onclick="ItInvI18n.setLang('en')" title="English">🇬🇧 EN</button>
            `;
            nav.appendChild(pill);
        },

        init() {
            this.getLang();
            this.injectStyles();
            this.renderSwitcherPill();
            this.applyTranslations();

            window.addEventListener('message', (event) => {
                if (event.data && (event.data.type === 'CEISA_LANG_CHANGE' || event.data.type === 'SET_LANGUAGE')) {
                    const newLang = event.data.lang;
                    if ((newLang === 'id' || newLang === 'en') && newLang !== this.currentLang) {
                        this.setLang(newLang, false);
                    }
                }
            });

            window.addEventListener('storage', (event) => {
                if (event.key === 'ceisa_app_lang' || event.key === 'it_inv_lang') {
                    const newLang = event.newValue;
                    if ((newLang === 'id' || newLang === 'en') && newLang !== this.currentLang) {
                        this.setLang(newLang, false);
                    }
                }
            });
        }
    };

    window.ItInvI18n = ItInvI18n;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => ItInvI18n.init());
    } else {
        ItInvI18n.init();
    }
})(window, document);
