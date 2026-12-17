/**
 * CEISA 4.0 - Winline ERP Native Dual Language (Bilingual) Engine: Indonesian & English
 * File: assets/winline_i18n.js
 * 
 * Provides instant, zero-latency, high-accuracy professional business & customs translations
 * for all Winline ERP modules without relying on external Google Translate:
 *   1. Sales Invoice (winline_sales_invoice.php)
 *   2. DN Transfer (winline_dn_transfer.php)
 *   3. Purchase Order (winline_purchase_order.php)
 *   4. Department Request (department_request.php)
 *   5. Winline Compare IDN & IT Inventory (winline_compare.php)
 *   6. Master Items Winline vs BC (winline_material_compare.php)
 *   7. Main Portal Navigation (index.php)
 */

(function (window, document) {
    'use strict';

    const I18N_DICT = {
        id: {
            // General / Common UI
            'lang_id': '🇮🇩 ID',
            'lang_en': '🇬🇧 EN',
            'btn_search': 'Tampilkan',
            'btn_display': 'Tampilkan Data',
            'btn_export_excel': 'Export Excel',
            'btn_sync_winline': 'Sync Winline',
            'btn_refresh': 'Segarkan',
            'btn_save': 'Simpan',
            'btn_cancel': 'Batal',
            'btn_close': 'Tutup',
            'btn_apply': 'Terapkan',
            'btn_reset': 'Reset Filter',
            'btn_create_ceisa': 'Buat Draft CEISA 4.0',
            'btn_harmonize': 'Harmonisasi ke Parent',
            'btn_import_master': 'Import ke Master BC',
            'loading': 'Memuat data...',
            'processing': 'Sedang memproses...',
            'no_data': 'Tidak ada data ditemukan.',
            'status_connected': 'Terhubung Live Winline',
            'status_disconnected': 'Terputus dari Winline',
            'plant': 'Plant / Pabrik',
            'all_plants': 'Semua Plant Framas',
            'date_range': 'Periode Tanggal',
            'today': 'Hari Ini',
            'yesterday': 'Kemarin',
            'last7': '7 Hari',
            'this_month': 'Bulan Ini',
            'last_month': 'Bulan Lalu',
            'to': 's/d',
            'search_placeholder': 'Cari data...',
            'action': 'Aksi',
            'status': 'Status',
            'remarks': 'Catatan / Keterangan',

            // Navigation Labels (index.php)
            'nav_winline_erp': 'WINLINE ERP',
            'nav_sales_invoice': 'Sales Invoice',
            'nav_sales_invoice_title': 'Sales Invoice (Integrasi Dokumen H2H BC 2.7, BC 3.0 ke Customer)',
            'nav_dn_transfer': 'DN Transfer',
            'nav_dn_transfer_title': 'DN Transfer (Integrasi Dokumen H2H BC 2.7 Antar Framas)',
            'nav_purchase_order': 'Purchase Order',
            'nav_purchase_order_title': 'Purchase Order (Integrasi Dokumen H2H BC 2.3, BC 4.0, BC 1.6)',
            'nav_department_request': 'Department Request',
            'nav_department_request_title': 'Department Request (Permintaan Pengeluaran Barang Antar Departemen)',
            'nav_winline_compare': 'Winline Compare',
            'nav_winline_compare_title': 'Winline Compare (Rekonsiliasi Winline vs IT Inventory/Ceisa)',
            'nav_winline_idn': 'IDN (Incoming Delivery Note)',
            'nav_winline_compare_inv': 'IDN vs IT Inventory',
            'nav_winline_material_compare': 'Master Barang (Winline vs BC)',
            'nav_winline_reconcile_idn': 'Reconsile IDN',

            // Common Table Columns
            'col_no': 'No.',
            'col_date': 'Tanggal',
            'col_item_code': 'Kode Barang',
            'col_item_name': 'Nama / Uraian Barang',
            'col_unit': 'Satuan',
            'col_qty': 'Jumlah (Qty)',
            'col_unit_price': 'Harga Satuan',
            'col_total_amount': 'Total Nilai',
            'col_hs_code': 'Kode HS',
            'col_status_bc': 'Status Pabean',
            'col_nomor_aju': 'Nomor AJU',
            'col_nomor_daftar': 'Nomor Daftar',
            'col_tanggal_daftar': 'Tanggal Daftar',
            'col_supplier': 'Pemasok / Supplier',
            'col_customer': 'Customer / Pembeli',
            'col_buyer': 'Buyer / Pembeli',
            'col_currency': 'Valuta',

            // Module 1: Sales Invoice
            'si_title': 'Winline ERP — Sales Invoice Integration',
            'si_sub': 'Integrasi Dokumen Penjualan Winline ERP ke Dokumen Pabean Ekspor (BC 3.0) & Lokal (BC 2.7 / 4.1)',
            'si_filter_customer': 'Pilih Customer:',
            'si_filter_all_cust': '-- Semua Customer --',
            'si_kpi_total_inv': 'Total Sales Invoice',
            'si_kpi_total_qty': 'Total Qty Terkirim',
            'si_kpi_total_val': 'Total Nilai Invoice',
            'si_kpi_staged': 'Siap Kirim ke CEISA',
            'si_col_inv_no': 'No. Sales Invoice',
            'si_col_category': 'Kategori Barang',

            // Module 2: DN Transfer
            'dn_title': 'Winline ERP — Delivery Note (DN) Inter-Plant Transfer',
            'dn_sub': 'Integrasi Surat Jalan Mutasi Antar Fasilitas Framas ke Dokumen BC 2.7 Antar Kawasan Berikat',
            'dn_filter_loc_from': 'Lokasi Asal (From):',
            'dn_filter_loc_to': 'Lokasi Tujuan (To):',
            'dn_kpi_total_dn': 'Total Dokumen DN',
            'dn_kpi_total_pcs': 'Total Qty Komponen',
            'dn_kpi_synced': 'Sudah Sinkron BC 2.7',
            'dn_kpi_pending': 'Belum Dibuatkan BC 2.7',
            'dn_col_dn_no': 'No. Surat Jalan (DN)',
            'dn_col_from': 'Gudang Asal',
            'dn_col_to': 'Gudang Tujuan',

            // Module 3: Purchase Order
            'po_title': 'Winline ERP — Purchase Order (PO) Management',
            'po_sub': 'Pemantauan Pesanan Pembelian Winline ERP & Kesiapan Dokumen Pabean Impor (BC 2.3) / Lokal (BC 4.0)',
            'po_filter_supplier': 'Pilih Supplier:',
            'po_kpi_total_po': 'Total Dokumen PO',
            'po_kpi_outstanding': 'Outstanding Qty',
            'po_kpi_received': 'Sudah Diterima (IDN)',
            'po_col_po_no': 'Nomor PO',
            'po_col_qty_order': 'Qty Dipesan',
            'po_col_qty_remain': 'Sisa Belum Kirim',

            // Module 4: Department Request
            'dr_title': 'Department Request — Permintaan Pengeluaran Barang',
            'dr_sub': 'Permintaan Bahan Baku & Perlengkapan Antar Departemen (Maintenance, Moldshop, Produksi, GA)',
            'dr_kpi_total_req': 'Total Pengajuan BPPB',
            'dr_kpi_approved': 'Disetujui / Selesai',
            'dr_kpi_pending': 'Menunggu Realisasi',
            'dr_col_req_no': 'No. Permintaan (BPPB)',
            'dr_col_dept_from': 'Departemen Pemohon',
            'dr_col_dept_to': 'Gudang Pengeluaran',
            'dr_col_wo': 'No. Work Order (WO)',

            // Module 5: Winline Compare (IDN vs IT Inventory)
            'cmp_tab_idn': 'IDN (Incoming Delivery Note)',
            'cmp_tab_compare': 'IDN vs IT Inventory',
            'cmp_idn_title': 'Winline ERP — IDN (Incoming Delivery Note)',
            'cmp_compare_title': 'Winline Compare — IDN vs IT Inventory / CEISA',
            'cmp_kpi_total_idn': 'Total Dokumen IDN',
            'cmp_kpi_total_po': 'Total Purchase Order',
            'cmp_kpi_total_items': 'Total Baris Item',
            'cmp_kpi_match': 'Penerimaan Cocok (Match)',
            'cmp_kpi_diff': 'Selisih / Belum Klir',
            'cmp_col_idn_no': 'No. IDN',
            'cmp_col_qty_idn': 'Qty IDN (Fisik Winline)',
            'cmp_col_qty_bc': 'Qty Dokumen Pabean',
            'cmp_col_diff': 'Selisih (Variance)',

            // Module 6: Master Barang Compare
            'mc_title': 'Winline ERP — Master Barang Comparison & Reconciliation',
            'mc_sub': 'Rekonsiliasi Kode Barang Master IT Inventory (bc_material) vs Winline ERP (cwldata..t024) • Harmonisasi Varian ke Parent Resmi (c011)',
            'mc_kpi_all': 'Total Master BC (SKU)',
            'mc_kpi_variant': 'Varian Memiliki Parent (c011)',
            'mc_kpi_desc': 'Selisih Uraian / Nama',
            'mc_kpi_match': 'Sinkron Sempurna',
            'mc_kpi_only_bc': 'Hanya di Master BC',
            'mc_kpi_explorer': 'Live Winline Explorer',
            'mc_col_variant_code': 'Kode Varian BC (m.KODE_BARANG)',
            'mc_col_parent_code': 'Parent Resmi Winline (c011)',
            'mc_col_bc_name': 'Nama Barang di Bea Cukai',
            'mc_col_wl_name': 'Nama Barang di Winline ERP',
            'mc_col_impact': 'Baris Transaksi Terdampak',
            'mc_btn_harmonize_single': 'Selaraskan Transaksi',
            'mc_btn_harmonize_all': 'Selaraskan Semua Varian (Batch)'
        },

        en: {
            // General / Common UI
            'lang_id': '🇮🇩 ID',
            'lang_en': '🇬🇧 EN',
            'btn_search': 'Search / Filter',
            'btn_display': 'Display Data',
            'btn_export_excel': 'Export to Excel',
            'btn_sync_winline': 'Sync Winline Cache',
            'btn_refresh': 'Refresh',
            'btn_save': 'Save Changes',
            'btn_cancel': 'Cancel',
            'btn_close': 'Close',
            'btn_apply': 'Apply',
            'btn_reset': 'Reset Filters',
            'btn_create_ceisa': 'Create CEISA 4.0 Draft',
            'btn_harmonize': 'Harmonize to Parent',
            'btn_import_master': 'Import to Customs Master',
            'loading': 'Loading data, please wait...',
            'processing': 'Processing request...',
            'no_data': 'No records found matching criteria.',
            'status_connected': 'Winline Live Connected',
            'status_disconnected': 'Winline Offline / Disconnected',
            'plant': 'Plant Facility',
            'all_plants': 'All Framas Plants',
            'date_range': 'Date Range',
            'today': 'Today',
            'yesterday': 'Yesterday',
            'last7': 'Last 7 Days',
            'this_month': 'This Month',
            'last_month': 'Last Month',
            'to': 'to',
            'search_placeholder': 'Search records...',
            'action': 'Action',
            'status': 'Status',
            'remarks': 'Remarks / Notes',

            // Navigation Labels (index.php)
            'nav_winline_erp': 'WINLINE ERP',
            'nav_sales_invoice': 'Sales Invoice',
            'nav_sales_invoice_title': 'Sales Invoice (Export BC 3.0 & Outward BC 2.7 Integration to Customers)',
            'nav_dn_transfer': 'DN Transfer',
            'nav_dn_transfer_title': 'DN Transfer (Inter-Plant Framas BC 2.7 Transfer Integration)',
            'nav_purchase_order': 'Purchase Order',
            'nav_purchase_order_title': 'Purchase Order (Import BC 2.3 & Inward BC 4.0 / 1.6 Integration)',
            'nav_department_request': 'Department Request',
            'nav_department_request_title': 'Department Request (Inter-Department Material Issue & Dispatch)',
            'nav_winline_compare': 'Winline Compare',
            'nav_winline_compare_title': 'Winline Compare (Reconciliation of Winline ERP vs IT Inventory / CEISA)',
            'nav_winline_idn': 'IDN (Incoming Goods)',
            'nav_winline_compare_inv': 'IDN vs IT Inventory / CEISA',
            'nav_winline_material_compare': 'Master Items (Winline vs Customs)',
            'nav_winline_reconcile_idn': 'Reconcile IDN',

            // Common Table Columns
            'col_no': 'No.',
            'col_date': 'Date',
            'col_item_code': 'Item Code',
            'col_item_name': 'Item Description / Name',
            'col_unit': 'Unit (UOM)',
            'col_qty': 'Quantity',
            'col_unit_price': 'Unit Price',
            'col_total_amount': 'Total Amount',
            'col_hs_code': 'HS Code',
            'col_status_bc': 'Customs Status',
            'col_nomor_aju': 'Declaration No. (AJU)',
            'col_nomor_daftar': 'Customs Reg. No.',
            'col_tanggal_daftar': 'Customs Reg. Date',
            'col_supplier': 'Vendor / Supplier',
            'col_customer': 'Customer / Client',
            'col_buyer': 'Buyer',
            'col_currency': 'Currency',

            // Module 1: Sales Invoice
            'si_title': 'Winline ERP — Sales Invoice Integration',
            'si_sub': 'Direct integration of Winline ERP Sales Invoices into Export Declarations (BC 3.0) & Domestic Invoices (BC 2.7 / 4.1)',
            'si_filter_customer': 'Filter Customer:',
            'si_filter_all_cust': '-- All Customers --',
            'si_kpi_total_inv': 'Total Sales Invoices',
            'si_kpi_total_qty': 'Total Dispatched Qty',
            'si_kpi_total_val': 'Total Invoice Value',
            'si_kpi_staged': 'Ready for CEISA Staging',
            'si_col_inv_no': 'Invoice Number',
            'si_col_category': 'Item Category',

            // Module 2: DN Transfer
            'dn_title': 'Winline ERP — Delivery Note (DN) Inter-Plant Transfer',
            'dn_sub': 'Integration of inter-plant transfer notes into bonded zone transfer declarations (BC 2.7)',
            'dn_filter_loc_from': 'Origin Location (From):',
            'dn_filter_loc_to': 'Destination Location (To):',
            'dn_kpi_total_dn': 'Total DN Documents',
            'dn_kpi_total_pcs': 'Total Component Qty',
            'dn_kpi_synced': 'Cleared with BC 2.7',
            'dn_kpi_pending': 'Pending BC 2.7 Declaration',
            'dn_col_dn_no': 'Delivery Note (DN) No.',
            'dn_col_from': 'Source Warehouse',
            'dn_col_to': 'Destination Warehouse',

            // Module 3: Purchase Order
            'po_title': 'Winline ERP — Purchase Order (PO) Management',
            'po_sub': 'Monitoring Winline Purchase Orders & readiness for customs declarations (Import BC 2.3 / Local BC 4.0)',
            'po_filter_supplier': 'Filter Supplier:',
            'po_kpi_total_po': 'Total PO Documents',
            'po_kpi_outstanding': 'Outstanding Qty',
            'po_kpi_received': 'Received to Date (IDN)',
            'po_col_po_no': 'Purchase Order No.',
            'po_col_qty_order': 'Ordered Quantity',
            'po_col_qty_remain': 'Remaining Balance',

            // Module 4: Department Request
            'dr_title': 'Department Request — Internal Material Issue',
            'dr_sub': 'Internal material requisition across plants and departments (Maintenance, Moldshop, Production, GA)',
            'dr_kpi_total_req': 'Total Requisitions',
            'dr_kpi_approved': 'Approved / Completed',
            'dr_kpi_pending': 'Pending Realization',
            'dr_col_req_no': 'Requisition No. (BPPB)',
            'dr_col_dept_from': 'Requesting Department',
            'dr_col_dept_to': 'Fulfilling Warehouse',
            'dr_col_wo': 'Work Order (WO) No.',

            // Module 5: Winline Compare (IDN vs IT Inventory)
            'cmp_tab_idn': 'IDN (Incoming Goods Note)',
            'cmp_tab_compare': 'IDN vs IT Inventory / CEISA',
            'cmp_idn_title': 'Winline ERP — IDN (Incoming Delivery Note)',
            'cmp_compare_title': 'Winline Compare — IDN vs IT Inventory / CEISA',
            'cmp_kpi_total_idn': 'Total IDN Documents',
            'cmp_kpi_total_po': 'Total Purchase Orders',
            'cmp_kpi_total_items': 'Total Item Rows',
            'cmp_kpi_match': 'Matched Clean Receipts',
            'cmp_kpi_diff': 'Variances / Unreconciled',
            'cmp_col_idn_no': 'IDN Number',
            'cmp_col_qty_idn': 'Physical Receipt Qty',
            'cmp_col_qty_bc': 'Customs Declaration Qty',
            'cmp_col_diff': 'Discrepancy (Variance)',

            // Module 6: Master Barang Compare
            'mc_title': 'Winline ERP — Master Items Comparison & Reconciliation',
            'mc_sub': 'Reconciliation of IT Inventory Master Codes (bc_material) vs Winline ERP (cwldata..t024) • Harmonize Variants to Parent (c011)',
            'mc_kpi_all': 'Total Customs Master (SKU)',
            'mc_kpi_variant': 'Variants with Parent (c011)',
            'mc_kpi_desc': 'Description Variances',
            'mc_kpi_match': 'Fully Synchronized',
            'mc_kpi_only_bc': 'Customs Master Only',
            'mc_kpi_explorer': 'Live Winline Explorer',
            'mc_col_variant_code': 'Customs Variant Code (m.KODE_BARANG)',
            'mc_col_parent_code': 'Official Winline Parent (c011)',
            'mc_col_bc_name': 'Customs Item Description',
            'mc_col_wl_name': 'Winline ERP Description',
            'mc_col_impact': 'Impacted Transaction Rows',
            'mc_btn_harmonize_single': 'Harmonize Transactions',
            'mc_btn_harmonize_all': 'Harmonize All Variants (Batch)'
        }
    };

    const WinlineI18n = {
        dict: I18N_DICT,
        currentLang: 'id',

        getLang() {
            let lang = localStorage.getItem('ceisa_app_lang');
            if (!lang || !['id', 'en'].includes(lang)) {
                const match = document.cookie.match(/(?:^|;\s*)googtrans=\/id\/([a-z]{2})/);
                if (match && ['id', 'en'].includes(match[1])) {
                    lang = match[1];
                } else {
                    lang = 'id';
                }
            }
            this.currentLang = lang;
            return lang;
        },

        t(key, fallback = '') {
            const lang = this.currentLang || 'id';
            if (I18N_DICT[lang] && I18N_DICT[lang][key] !== undefined) {
                return I18N_DICT[lang][key];
            }
            if (I18N_DICT['id'] && I18N_DICT['id'][key] !== undefined) {
                return I18N_DICT['id'][key];
            }
            return fallback || key;
        },

        setLang(lang) {
            if (!['id', 'en'].includes(lang)) lang = 'id';
            this.currentLang = lang;
            localStorage.setItem('ceisa_app_lang', lang);

            // Update cookie
            const host = window.location.hostname;
            const transVal = (lang === 'id') ? '/id/id' : ('/id/' + lang);
            document.cookie = 'googtrans=' + transVal + '; path=/;';
            document.cookie = 'googtrans=' + transVal + '; domain=' + host + '; path=/;';

            // Apply to DOM
            this.applyTranslations();
            this.updateSwitcherUI();

            // Notify parent window (index.php) if inside an iframe
            try {
                if (window.parent && window.parent !== window) {
                    window.parent.postMessage({ type: 'WINLINE_LANG_CHANGE', lang: lang }, '*');
                }
            } catch (e) {}

            // Dispatch local custom event
            window.dispatchEvent(new CustomEvent('winline_language_changed', { detail: { lang } }));
        },

        applyTranslations() {
            const lang = this.currentLang;
            const d = I18N_DICT[lang] || I18N_DICT['id'];

            // 1. Text elements with data-i18n
            document.querySelectorAll('[data-i18n]').forEach(el => {
                const key = el.getAttribute('data-i18n');
                if (d[key] !== undefined) {
                    el.innerHTML = d[key];
                }
            });

            // 2. Placeholder attributes
            document.querySelectorAll('[data-i18n-placeholder]').forEach(el => {
                const key = el.getAttribute('data-i18n-placeholder');
                if (d[key] !== undefined) {
                    el.placeholder = d[key];
                }
            });

            // 3. Title / tooltip attributes
            document.querySelectorAll('[data-i18n-title]').forEach(el => {
                const key = el.getAttribute('data-i18n-title');
                if (d[key] !== undefined) {
                    el.title = d[key];
                }
            });

            // 4. Auto-translate common preset buttons and labels if present
            document.querySelectorAll('.preset-btn').forEach(btn => {
                const txt = btn.textContent.trim().toLowerCase();
                if (txt === 'hari ini' || txt === 'today') btn.textContent = d['today'];
                if (txt === 'kemarin' || txt === 'yesterday') btn.textContent = d['yesterday'];
                if (txt === '7 hari' || txt === 'last 7 days') btn.textContent = d['last7'];
                if (txt === 'bulan ini' || txt === 'this month') btn.textContent = d['this_month'];
                if (txt === 'bulan lalu' || txt === 'last month') btn.textContent = d['last_month'];
            });
        },

        updateSwitcherUI() {
            const lang = this.currentLang;
            document.querySelectorAll('.winline-lang-btn').forEach(btn => {
                btn.classList.toggle('active', btn.getAttribute('data-lang') === lang);
            });
        },

        renderSwitcherPill(targetContainer) {
            if (document.getElementById('winlineLangSwitcherPill')) return;

            const pill = document.createElement('div');
            pill.id = 'winlineLangSwitcherPill';
            pill.className = 'winline-lang-pill notranslate';
            pill.setAttribute('translate', 'no');
            pill.innerHTML = `
                <button type="button" class="winline-lang-btn ${this.currentLang === 'id' ? 'active' : ''}" data-lang="id" onclick="WinlineI18n.setLang('id')" title="Bahasa Indonesia">
                    🇮🇩 ID
                </button>
                <button type="button" class="winline-lang-btn ${this.currentLang === 'en' ? 'active' : ''}" data-lang="en" onclick="WinlineI18n.setLang('en')" title="English (UK/US)">
                    🇬🇧 EN
                </button>
            `;

            if (targetContainer) {
                targetContainer.prepend(pill);
            } else {
                const fallback = document.querySelector('.header-actions') || 
                                 document.querySelector('.page-header') || 
                                 document.querySelector('.toolbar') || 
                                 document.body;
                if (fallback) fallback.appendChild(pill);
            }
        },

        injectStyles() {
            if (document.getElementById('winline-i18n-styles')) return;
            const style = document.createElement('style');
            style.id = 'winline-i18n-styles';
            style.textContent = `
                .winline-lang-pill {
                    display: inline-flex;
                    align-items: center;
                    background: var(--bg-card, #ffffff);
                    border: 1px solid var(--border-color, #cbd5e1);
                    border-radius: 20px;
                    padding: 2px;
                    box-shadow: 0 1px 3px rgba(0,0,0,0.06);
                    font-family: inherit;
                    vertical-align: middle;
                    user-select: none;
                }
                .winline-lang-btn {
                    border: none;
                    background: transparent;
                    color: var(--text-muted, #64748b);
                    font-size: 10px;
                    font-weight: 700;
                    padding: 3px 8px;
                    border-radius: 16px;
                    cursor: pointer;
                    transition: all 0.2s ease;
                    display: inline-flex;
                    align-items: center;
                    gap: 4px;
                    line-height: 1.2;
                }
                .winline-lang-btn:hover {
                    color: #0078d4;
                    background: rgba(0, 120, 212, 0.08);
                }
                .winline-lang-btn.active {
                    background: linear-gradient(135deg, #0078d4 0%, #106ebe 100%);
                    color: #ffffff !important;
                    box-shadow: 0 2px 5px rgba(0, 120, 212, 0.35);
                }
                body[data-theme="dark"] .winline-lang-pill {
                    background: #1e1e2d;
                    border-color: #2b2b40;
                }
                body[data-theme="dark"] .winline-lang-btn {
                    color: #92929f;
                }
                body[data-theme="dark"] .winline-lang-btn:hover {
                    color: #3699ff;
                    background: rgba(54, 153, 255, 0.15);
                }
                body[data-theme="dark"] .winline-lang-btn.active {
                    background: linear-gradient(135deg, #3699ff 0%, #187de4 100%);
                    color: #ffffff !important;
                }
            `;
            document.head.appendChild(style);
        },

        init(moduleName = '') {
            this.getLang();
            this.injectStyles();

            const targetHeader = document.querySelector('.header-actions') || 
                                 document.querySelector('.toolbar-right') || 
                                 document.querySelector('.page-header .header-title') || 
                                 document.querySelector('.page-header');
            this.renderSwitcherPill(targetHeader);
            this.applyTranslations();

            // Listen to language changes from parent (index.php)
            window.addEventListener('message', (event) => {
                if (event.data && event.data.type === 'CEISA_LANG_CHANGE') {
                    const newLang = event.data.lang;
                    if (['id', 'en'].includes(newLang) && newLang !== this.currentLang) {
                        this.currentLang = newLang;
                        this.applyTranslations();
                        this.updateSwitcherUI();
                    }
                }
            });

            // Listen to localStorage changes across browser tabs
            window.addEventListener('storage', (event) => {
                if (event.key === 'ceisa_app_lang') {
                    const newLang = event.newValue;
                    if (['id', 'en'].includes(newLang) && newLang !== this.currentLang) {
                        this.currentLang = newLang;
                        this.applyTranslations();
                        this.updateSwitcherUI();
                    }
                }
            });
        }
    };

    window.WinlineI18n = WinlineI18n;

    // Auto-init on DOMContentLoaded
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => WinlineI18n.init());
    } else {
        WinlineI18n.init();
    }

})(window, document);
