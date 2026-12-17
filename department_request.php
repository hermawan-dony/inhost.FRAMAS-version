<?php
/**
 * CEISA 4.0 & ERP Hub - Department Request (Permintaan Pengeluaran Barang Antar Departemen / BPPB)
 * Modul Permintaan Barang Lintas Departemen (Maintenance, Moldshop, Produksi, GA, Warehouse, dll.)
 * Mendukung Pemilihan Barang dari Dokumen Pabean (bc_1ab2), Riwayat Internal Issue (bc_issue_dtl),
 * Master Material (bc_material), maupun Input Part Baru secara Mandiri.
 * Mendukung Multi-Tenant & Multi-Plant Framas Indonesia (FRM-1, FRM-2, FRM-3, PDPLB).
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/app_settings_helper.php';

if (!$koneksi) {
    die("Koneksi database terputus. Silakan muat ulang halaman.");
}

// -------------------------------------------------------------
// 1. AUTO-HEAL: STRUKTUR TABEL bc_issue_dept_req_hdr & dtl
// -------------------------------------------------------------
function ensureDeptReqTables(mysqli $koneksi): void {
    $koneksi->query("CREATE TABLE IF NOT EXISTS `bc_issue_dept_req_hdr` (
      `cmp_id` varchar(30) NOT NULL DEFAULT 'FRM-1',
      `id` varchar(50) NOT NULL,
      `req_no` varchar(50) DEFAULT NULL,
      `no_bukti` varchar(50) DEFAULT NULL,
      `req_date` date DEFAULT NULL,
      `tgl` varchar(10) DEFAULT NULL,
      `need_date` date DEFAULT NULL,
      `dept_pemohon` varchar(50) DEFAULT NULL,
      `dept_fr` varchar(50) DEFAULT NULL,
      `dept_tujuan` varchar(50) DEFAULT 'GUDANG',
      `dept_to` varchar(50) DEFAULT 'GUDANG',
      `plant_tujuan` varchar(30) DEFAULT 'FRM-2',
      `klas` varchar(50) DEFAULT 'General',
      `pic` varchar(50) DEFAULT '',
      `wo_no` varchar(50) DEFAULT '',
      `wo_id` varchar(50) DEFAULT '',
      `sj_no` varchar(50) DEFAULT NULL,
      `sj_dt` varchar(10) DEFAULT NULL,
      `setby` varchar(50) DEFAULT NULL,
      `created_by` varchar(50) DEFAULT NULL,
      `iscancel` varchar(1) DEFAULT 'N',
      `so_no` varchar(50) DEFAULT NULL,
      `po_no` varchar(50) DEFAULT NULL,
      `buyer` varchar(30) DEFAULT NULL,
      `style` varchar(50) DEFAULT NULL,
      `note` text DEFAULT NULL,
      `nomor_aju` varchar(30) DEFAULT NULL,
      `h2h_transferred_at` datetime DEFAULT NULL,
      `h2h_transferred_by` varchar(50) DEFAULT NULL,
      `status` varchar(20) NOT NULL DEFAULT 'PENDING',
      `approved_by_1` varchar(50) DEFAULT NULL,
      `approved_at_1` datetime DEFAULT NULL,
      `rejected_by` varchar(50) DEFAULT NULL,
      `reject_reason` varchar(255) DEFAULT NULL,
      `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
      `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (`cmp_id`,`id`),
      KEY `idx_req_no` (`req_no`),
      KEY `idx_no_bukti` (`no_bukti`),
      KEY `idx_date_dept` (`req_date`,`dept_pemohon`,`dept_tujuan`),
      KEY `idx_plant_tujuan` (`plant_tujuan`),
      KEY `idx_nomor_aju` (`nomor_aju`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Auto-heal kolom plant_tujuan, nomor_aju, h2h_transferred_* jika tabel sudah ada sebelumnya
    $chkCol = $koneksi->query("SHOW COLUMNS FROM bc_issue_dept_req_hdr LIKE 'plant_tujuan'");
    if ($chkCol && $chkCol->num_rows === 0) {
        $koneksi->query("ALTER TABLE bc_issue_dept_req_hdr ADD COLUMN `plant_tujuan` varchar(30) DEFAULT 'FRM-2' AFTER `dept_to`");
        $koneksi->query("ALTER TABLE bc_issue_dept_req_hdr ADD INDEX `idx_plant_tujuan` (`plant_tujuan`)");
    }
    $chkAju = $koneksi->query("SHOW COLUMNS FROM bc_issue_dept_req_hdr LIKE 'nomor_aju'");
    if ($chkAju && $chkAju->num_rows === 0) {
        $koneksi->query("ALTER TABLE bc_issue_dept_req_hdr ADD COLUMN `nomor_aju` varchar(30) DEFAULT NULL AFTER `note`");
        $koneksi->query("ALTER TABLE bc_issue_dept_req_hdr ADD COLUMN `h2h_transferred_at` datetime DEFAULT NULL AFTER `nomor_aju`");
        $koneksi->query("ALTER TABLE bc_issue_dept_req_hdr ADD COLUMN `h2h_transferred_by` varchar(50) DEFAULT NULL AFTER `h2h_transferred_at`");
        $koneksi->query("ALTER TABLE bc_issue_dept_req_hdr ADD INDEX `idx_nomor_aju` (`nomor_aju`)");
    }

    $koneksi->query("CREATE TABLE IF NOT EXISTS `bc_issue_dept_req_dtl` (
      `cmp_id` varchar(30) NOT NULL DEFAULT 'FRM-1',
      `id` varchar(50) NOT NULL,
      `id_hdr` varchar(50) NOT NULL,
      `req_no` varchar(50) DEFAULT '',
      `seq` int(11) DEFAULT NULL,
      `kode_barang` varchar(100) NOT NULL,
      `nama_barang` varchar(255) NOT NULL,
      `sat` varchar(10) NOT NULL DEFAULT 'PCE',
      `klas` varchar(50) DEFAULT '',
      `qty_req` decimal(18,4) NOT NULL DEFAULT 0.0000,
      `qty` decimal(18,4) DEFAULT 0.0000,
      `qty_appr` decimal(18,4) NOT NULL DEFAULT 0.0000,
      `qty_issued` decimal(18,4) NOT NULL DEFAULT 0.0000,
      `qty_sj` decimal(18,4) DEFAULT NULL,
      `wo` varchar(50) DEFAULT NULL,
      `setby` varchar(50) DEFAULT NULL,
      `mat_id` varchar(50) DEFAULT NULL,
      `rack` varchar(50) DEFAULT NULL,
      `qty_trace` decimal(18,4) DEFAULT NULL,
      `harga` decimal(18,4) DEFAULT NULL,
      `source_type` varchar(30) DEFAULT 'bc_1ab2',
      `ref_bc` varchar(10) DEFAULT NULL,
      `ref_nomor_aju` varchar(50) DEFAULT NULL,
      `ref_no_daftar` varchar(50) DEFAULT NULL,
      `ref_tgl_daftar` varchar(15) DEFAULT NULL,
      `ref_seri_barang` int(11) DEFAULT 1,
      `ref_hs` varchar(25) DEFAULT NULL,
      `ref_no_bukti` varchar(100) DEFAULT NULL,
      `is_internal_produce` tinyint(1) NOT NULL DEFAULT 0,
      `trace_material_json` text DEFAULT NULL,
      `note` varchar(255) DEFAULT NULL,
      `status` varchar(20) NOT NULL DEFAULT 'PENDING',
      `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`cmp_id`,`id`),
      KEY `idx_hdr` (`id_hdr`),
      KEY `idx_kd_brg` (`kode_barang`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Auto-heal kolom Eks BC & Tracing di bc_issue_dept_req_dtl jika belum ada
    $dtlCols = [
        'ref_bc'              => "varchar(10) DEFAULT NULL AFTER `source_type`",
        'ref_tgl_daftar'      => "varchar(15) DEFAULT NULL AFTER `ref_no_daftar`",
        'ref_seri_barang'     => "int(11) DEFAULT 1 AFTER `ref_tgl_daftar`",
        'ref_hs'              => "varchar(25) DEFAULT NULL AFTER `ref_seri_barang`",
        'is_internal_produce' => "tinyint(1) NOT NULL DEFAULT 0 AFTER `ref_no_bukti`",
        'trace_material_json' => "text DEFAULT NULL AFTER `is_internal_produce`"
    ];
    foreach ($dtlCols as $col => $def) {
        $chk = $koneksi->query("SHOW COLUMNS FROM bc_issue_dept_req_dtl LIKE '{$col}'");
        if ($chk && $chk->num_rows === 0) {
            $koneksi->query("ALTER TABLE bc_issue_dept_req_dtl ADD COLUMN `{$col}` {$def}");
        }
    }
}
ensureDeptReqTables($koneksi);

// -------------------------------------------------------------
// METADATA RESMI PLANT FRAMAS INDONESIA
// -------------------------------------------------------------
$framasPlantMeta = [
    'FRM-1' => [
        'code'     => 'FRM-1',
        'badge'    => 'PLANT 1',
        'title'    => 'framas 1',
        'sub'      => 'framas 1',
        'fullname' => 'framas 1',
        'location' => '',
        'color'    => '#1677ff'
    ],
    'FRM-2' => [
        'code'     => 'FRM-2',
        'badge'    => 'PLANT 2',
        'title'    => 'framas 2',
        'sub'      => 'framas 2',
        'fullname' => 'framas 2',
        'location' => '',
        'color'    => '#059669'
    ],
    'FRM-3' => [
        'code'     => 'FRM-3',
        'badge'    => 'PLANT 3',
        'title'    => 'framas 3',
        'sub'      => 'framas 3',
        'fullname' => 'framas 3',
        'location' => '',
        'color'    => '#7c3aed'
    ],
    'PDPLB' => [
        'code'     => 'PDPLB',
        'badge'    => 'PLB',
        'title'    => 'PDPLB',
        'sub'      => 'PDPLB',
        'fullname' => 'PDPLB',
        'location' => '',
        'color'    => '#ea580c'
    ]
];

// -------------------------------------------------------------
// 2. SESI & MULTI-TENANT CONTEXT
// -------------------------------------------------------------
$sessionCmpId = $_SESSION['company_cmp_id'] ?? ($_SESSION['cmp_id'] ?? '');
if (!empty($_GET['cmp_id'])) {
    $sessionCmpId = trim($_GET['cmp_id']);
}
if (empty($sessionCmpId)) {
    $sessionCmpId = 'FRM-1';
}
$isFramasMultiPlant = in_array($sessionCmpId, ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB', 'SYSTEM', 'ALL', '']);
$isAdmin = !empty($_SESSION['is_admin']) || !empty($_SESSION['is_super_admin']);
$currentUser = $_SESSION['user_name'] ?? ($_SESSION['user_id'] ?? 'user');
$currentRole = $_SESSION['user_role'] ?? 'operator';
$theme = $_GET['theme'] ?? ($_COOKIE['ceisa_theme'] ?? 'light');

// Filter query multi-plant
$cleanCmp = $koneksi->real_escape_string($sessionCmpId);
if ($isFramasMultiPlant && ($sessionCmpId === 'ALL' || $sessionCmpId === 'SYSTEM')) {
    $cmpFilterHdr = " (cmp_id IN ('FRM-1', 'FRM-2', 'FRM-3', 'PDPLB') OR cmp_id = '' OR cmp_id IS NULL) ";
    $cmpFilter1ab2 = " (cmp_id IN ('FRM-1', 'FRM-2', 'FRM-3', 'PDPLB') OR cmp_id = '' OR cmp_id IS NULL) ";
} elseif ($isFramasMultiPlant) {
    // Satu entitas Framas: bisa melihat data antar plant Framas
    $cmpFilterHdr = " (cmp_id = '{$cleanCmp}' OR cmp_id IN ('FRM-1', 'FRM-2', 'FRM-3', 'PDPLB')) ";
    $cmpFilter1ab2 = " (cmp_id IN ('FRM-1', 'FRM-2', 'FRM-3', 'PDPLB') OR cmp_id = '' OR cmp_id IS NULL) ";
} else {
    $cmpFilterHdr = " cmp_id = '{$cleanCmp}' ";
    $cmpFilter1ab2 = " (cmp_id = '{$cleanCmp}' OR cmp_id = '' OR cmp_id IS NULL) ";
}

// -------------------------------------------------------------
// 3. AJAX ENDPOINTS & HELPERS
// -------------------------------------------------------------
function buildDeptReqPrefixSlug($deptPemohon) {
    $d = trim((string)$deptPemohon);
    if ($d === '' || strcasecmp($d, 'ALL') === 0) $d = 'GENERAL';
    $slug = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '-', $d));
    $slug = trim($slug, '-');
    return $slug !== '' ? $slug : 'GENERAL';
}

function generateNextDeptReqNo($koneksi, $deptPemohon, $reqDate = '') {
    $deptSlug = buildDeptReqPrefixSlug($deptPemohon);
    $dateYmd  = trim((string)$reqDate);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateYmd)) {
        $dateYmd = date('Y-m-d');
    }
    $prefix    = "{$deptSlug}-{$dateYmd}-";
    $escPrefix = $koneksi->real_escape_string($prefix);

    $maxSeq = 0;
    $qLast = $koneksi->query("SELECT req_no FROM bc_issue_dept_req_hdr WHERE req_no LIKE '{$escPrefix}%'");
    if ($qLast) {
        while ($rL = $qLast->fetch_assoc()) {
            $rn = (string)($rL['req_no'] ?? '');
            if (strpos($rn, $prefix) === 0) {
                $tail = substr($rn, strlen($prefix));
                if (preg_match('/^\d+$/', $tail)) {
                    $num = (int)$tail;
                    if ($num > $maxSeq) $maxSeq = $num;
                }
            }
        }
    }
    $nextSeq = $maxSeq + 1;
    $seqPad  = str_pad((string)$nextSeq, 3, '0', STR_PAD_LEFT);
    // Pastikan <= 50 char (req_no varchar(50))
    $maxSlugLen = max(4, 50 - 1 - strlen($dateYmd) - 1 - strlen($seqPad));
    if (strlen($deptSlug) > $maxSlugLen) {
        $deptSlug = rtrim(substr($deptSlug, 0, $maxSlugLen), '-');
    }
    return "{$deptSlug}-{$dateYmd}-{$seqPad}";
}

$action = $_REQUEST['action'] ?? '';

// --- A0. PREVIEW AUTO REQ_NO (DEPT-YYYY-MM-DD-SEQ) ---
if ($action === 'preview_req_no') {
    header('Content-Type: application/json; charset=utf-8');
    $dept = trim($_GET['dept'] ?? 'Maintenance');
    $reqDate = trim($_GET['req_date'] ?? date('Y-m-d'));
    echo json_encode([
        'status' => 'OK',
        'req_no' => generateNextDeptReqNo($koneksi, $dept, $reqDate)
    ]);
    exit;
}

// --- A1. LOOKUP PREFILL ITEMS DARI MASTER BARANG (KLIK KANAN -> REQUEST TRANSFER PLANT) ---
if ($action === 'lookup_prefill_items') {
    header('Content-Type: application/json; charset=utf-8');
    $raw  = file_get_contents('php://input');
    $post = json_decode($raw, true) ?: $_POST;
    $plantAsal = trim($post['plant_asal'] ?? 'FRM-1');
    if ($plantAsal === '' || $plantAsal === 'ALL' || $plantAsal === 'SYSTEM') $plantAsal = 'FRM-1';
    $inItems   = $post['items'] ?? [];
    if (!is_array($inItems)) $inItems = [];

    $escPlant = $koneksi->real_escape_string($plantAsal);
    $out = [];
    foreach ($inItems as $it) {
        $kd = trim((string)($it['kode_barang'] ?? ''));
        if ($kd === '') continue;
        $escKd = $koneksi->real_escape_string($kd);

        // Ambil info Master Material sebagai dasar
        $mRow = null;
        $qMat1 = $koneksi->query("SELECT KODE_BARANG, URAIAN, KLAS, KODE_SATUAN, POS_TARIF FROM bc_material WHERE cmp_id = '{$escPlant}' AND KODE_BARANG = '{$escKd}' LIMIT 1");
        if ($qMat1) $mRow = $qMat1->fetch_assoc();
        if (!$mRow) {
            $qMat2 = $koneksi->query("SELECT KODE_BARANG, URAIAN, KLAS, KODE_SATUAN, POS_TARIF FROM bc_material WHERE KODE_BARANG = '{$escKd}' LIMIT 1");
            if ($qMat2) $mRow = $qMat2->fetch_assoc();
        }

        // Cari dokumen pemasukan pabean terbaru (prioritas di plant_asal, lalu plant Framas lain)
        $bRow = null;
        $qB = $koneksi->query("
            SELECT cmp_id, BC, NOMOR_DAFTAR, TANGGAL_DAFTAR, NOMOR_AJU, SERI_BARANG, POS_TARIF, NO_BUKTI, UNIT
            FROM bc_1ab2
            WHERE KODE_BARANG = '{$escKd}'
              AND (AB IN ('A', 'M') OR AB = '' OR AB IS NULL)
              AND NOMOR_AJU IS NOT NULL AND TRIM(NOMOR_AJU) != ''
            ORDER BY (CASE WHEN cmp_id = '{$escPlant}' THEN 0 ELSE 1 END) ASC, TANGGAL_DAFTAR DESC, SERI_BARANG ASC
            LIMIT 1
        ");
        if ($qB) $bRow = $qB->fetch_assoc();

        $klasVal = trim((string)($mRow['KLAS'] ?? ($it['klas'] ?? 'General')));
        $namaVal = trim((string)($mRow['URAIAN'] ?? ($it['nama_barang'] ?? $kd)));
        $satVal  = trim((string)($mRow['KODE_SATUAN'] ?? ($it['sat'] ?? ($bRow['UNIT'] ?? 'PCE'))));
        $isProd  = in_array($klasVal, ['Finished Goods', 'Mold', 'Work In Progress'], true) || stripos($namaVal, 'REGRIND') !== false;

        $qtyReqVal = (float)($it['qty_req'] ?? 1);
        $out[] = [
            'kode_barang'         => $kd,
            'nama_barang'         => $namaVal,
            'sat'                 => $satVal !== '' ? $satVal : 'PCE',
            'klas'                => $klasVal !== '' ? $klasVal : 'General',
            'qty_req'             => $qtyReqVal > 0 ? $qtyReqVal : 1,
            'source_type'         => $bRow ? 'bc_1ab2' : 'bc_material',
            'ref_bc'              => $bRow['BC'] ?? '',
            'ref_no_daftar'       => $bRow['NOMOR_DAFTAR'] ?? '',
            'ref_tgl_daftar'      => $bRow['TANGGAL_DAFTAR'] ?? '',
            'ref_seri_barang'     => (int)($bRow['SERI_BARANG'] ?? 1),
            'ref_nomor_aju'       => $bRow['NOMOR_AJU'] ?? '',
            'ref_hs'              => trim((string)($bRow['POS_TARIF'] ?? ($mRow['POS_TARIF'] ?? ($it['pos_tarif'] ?? '')))),
            'ref_no_bukti'        => $bRow['NO_BUKTI'] ?? '',
            'is_internal_produce' => $isProd ? 1 : 0,
            'note'                => trim((string)($it['note'] ?? ''))
        ];
    }

    echo json_encode(['status' => 'OK', 'data' => $out]);
    exit;
}

// --- A. LIST PERMINTAAN BARANG ---
if ($action === 'list') {
    header('Content-Type: application/json; charset=utf-8');
    $search      = trim($_GET['q'] ?? '');
    $status      = strtoupper(trim($_GET['status'] ?? ''));
    $dept        = trim($_GET['dept'] ?? '');
    $plantAsal   = trim($_GET['plant_asal'] ?? '');
    $plantTujuan = trim($_GET['plant_tujuan'] ?? '');
    $h2hFilter   = trim($_GET['h2h'] ?? '');
    $page        = max(1, (int)($_GET['page'] ?? 1));
    $limitRaw    = strtolower(trim($_GET['limit'] ?? '200'));
    $limit       = ($limitRaw === 'all') ? 2000 : max(10, min(2000, (int)$limitRaw));
    $offset      = ($page - 1) * $limit;

    $where = [$cmpFilterHdr];
    if (!empty($plantAsal) && $plantAsal !== 'ALL') {
        $paEsc = $koneksi->real_escape_string($plantAsal);
        $where[] = "h.cmp_id = '{$paEsc}'";
    }
    if (!empty($plantTujuan) && $plantTujuan !== 'ALL') {
        $ptEsc = $koneksi->real_escape_string($plantTujuan);
        $where[] = "h.plant_tujuan = '{$ptEsc}'";
    }
    if ($h2hFilter === '1' || $h2hFilter === 'transferred') {
        $where[] = "(h.nomor_aju IS NOT NULL AND h.nomor_aju != '')";
    } elseif ($h2hFilter === '0' || $h2hFilter === 'pending') {
        $where[] = "(h.nomor_aju IS NULL OR h.nomor_aju = '')";
    }
    if (!empty($status) && $status !== 'ALL') {
        $stEsc = $koneksi->real_escape_string($status);
        $where[] = "h.status = '{$stEsc}'";
    }
    if (!empty($dept) && $dept !== 'ALL') {
        $dpEsc = $koneksi->real_escape_string($dept);
        $where[] = "(h.dept_pemohon = '{$dpEsc}' OR h.dept_fr = '{$dpEsc}')";
    }
    if (!empty($search)) {
        $sc = $koneksi->real_escape_string($search);
        $where[] = "(h.req_no LIKE '%{$sc}%' OR h.no_bukti LIKE '%{$sc}%' OR h.nomor_aju LIKE '%{$sc}%' OR h.dept_pemohon LIKE '%{$sc}%' OR h.wo_no LIKE '%{$sc}%' OR h.pic LIKE '%{$sc}%' OR h.note LIKE '%{$sc}%')";
    }

    $whereSql = "WHERE " . implode(" AND ", $where);

    // Hitung total dan counter KPI
    $kpiSql = "SELECT 
        COUNT(*) as cnt_total,
        SUM(CASE WHEN status = 'PENDING' THEN 1 ELSE 0 END) as cnt_pending,
        SUM(CASE WHEN status = 'APPROVED' THEN 1 ELSE 0 END) as cnt_approved,
        SUM(CASE WHEN status = 'COMPLETED' THEN 1 ELSE 0 END) as cnt_completed,
        SUM(CASE WHEN status = 'REJECTED' THEN 1 ELSE 0 END) as cnt_rejected,
        SUM(CASE WHEN status = 'DRAFT' THEN 1 ELSE 0 END) as cnt_draft,
        SUM(CASE WHEN nomor_aju IS NOT NULL AND nomor_aju != '' THEN 1 ELSE 0 END) as cnt_h2h
        FROM bc_issue_dept_req_hdr WHERE {$cmpFilterHdr}";
    $kpiRes = $koneksi->query($kpiSql)->fetch_assoc();

    $qCount = $koneksi->query("SELECT COUNT(*) as cnt FROM bc_issue_dept_req_hdr h {$whereSql}");
    $totalFiltered = (int)($qCount->fetch_assoc()['cnt'] ?? 0);

    $sqlData = "SELECT h.*,
        COALESCE(h.req_no, h.no_bukti) as display_req_no,
        COALESCE(h.req_date, h.tgl) as display_req_date,
        COALESCE(h.dept_pemohon, h.dept_fr) as display_dept_pemohon,
        COALESCE(h.dept_tujuan, h.dept_to) as display_dept_tujuan,
        COALESCE(h.plant_tujuan, CASE WHEN h.cmp_id = 'FRM-1' THEN 'FRM-2' ELSE 'FRM-1' END) as display_plant_tujuan,
        h.nomor_aju as display_nomor_aju,
        COALESCE(h.wo_no, h.wo_id) as display_wo_no,
        (SELECT COUNT(*) FROM bc_issue_dept_req_dtl d WHERE d.id_hdr = h.id AND d.cmp_id = h.cmp_id) as item_count,
        (SELECT COALESCE(SUM(COALESCE(d.qty_req, d.qty, 0)), 0) FROM bc_issue_dept_req_dtl d WHERE d.id_hdr = h.id AND d.cmp_id = h.cmp_id) as total_qty
        FROM bc_issue_dept_req_hdr h
        {$whereSql}
        ORDER BY COALESCE(h.req_date, h.tgl) DESC, h.created_at DESC
        LIMIT {$offset}, {$limit}";

    $res = $koneksi->query($sqlData);
    $rows = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
    }

    // Hitung jumlah permintaan per departemen pemohon
    $deptCounts = [];
    $qDeptCnt = $koneksi->query("SELECT COALESCE(NULLIF(TRIM(dept_pemohon),''), NULLIF(TRIM(dept_fr),''), 'General') AS dname, COUNT(*) AS cnt FROM bc_issue_dept_req_hdr WHERE {$cmpFilterHdr} GROUP BY dname");
    if ($qDeptCnt) {
        while ($dc = $qDeptCnt->fetch_assoc()) {
            $deptCounts[$dc['dname']] = (int)$dc['cnt'];
        }
    }

    echo json_encode([
        'status' => 'OK',
        'kpi' => $kpiRes,
        'dept_counts' => $deptCounts,
        'total' => $totalFiltered,
        'page' => $page,
        'limit' => $limit,
        'data' => $rows
    ]);
    exit;
}

// --- B. DETAIL PERMINTAAN ---
if ($action === 'get_detail') {
    header('Content-Type: application/json; charset=utf-8');
    $id = trim($_GET['id'] ?? '');
    $escId = $koneksi->real_escape_string($id);

    $qH = $koneksi->query("SELECT h.*,
        COALESCE(h.req_no, h.no_bukti) as display_req_no,
        COALESCE(h.req_date, h.tgl) as display_req_date,
        COALESCE(h.dept_pemohon, h.dept_fr) as display_dept_pemohon,
        COALESCE(h.dept_tujuan, h.dept_to) as display_dept_tujuan,
        COALESCE(h.plant_tujuan, CASE WHEN h.cmp_id = 'FRM-1' THEN 'FRM-2' ELSE 'FRM-1' END) as display_plant_tujuan,
        h.nomor_aju as display_nomor_aju,
        COALESCE(h.wo_no, h.wo_id) as display_wo_no
        FROM bc_issue_dept_req_hdr h 
        WHERE h.id = '{$escId}' LIMIT 1");

    if (!$qH || $qH->num_rows === 0) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Data permintaan tidak ditemukan.']);
        exit;
    }
    $header = $qH->fetch_assoc();

    $qD = $koneksi->query("SELECT d.*,
        COALESCE(d.qty_req, d.qty, 0) as display_qty_req,
        COALESCE(d.qty_appr, d.qty, 0) as display_qty_appr,
        COALESCE(d.qty_issued, 0) as display_qty_issued
        FROM bc_issue_dept_req_dtl d 
        WHERE d.id_hdr = '{$escId}' 
        ORDER BY d.seq ASC, d.id ASC");

    $items = [];
    if ($qD) {
        while ($r = $qD->fetch_assoc()) {
            $items[] = $r;
        }
    }

    echo json_encode(['status' => 'OK', 'header' => $header, 'items' => $items]);
    exit;
}

// --- C. PENCARIAN BARANG CERDAS (bc_1ab2 & bc_material) BERDASARKAN KLAS & DOKUMEN PABEAN ASAL ---
if ($action === 'search_goods') {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim($_GET['q'] ?? '');
    $source = trim($_GET['source'] ?? 'all');
    $dept = trim($_GET['dept'] ?? '');
    $klas = trim($_GET['klas'] ?? '');
    $escQ = $koneksi->real_escape_string($q);

    $results = [];

    // Filter kategori KLAS
    $klasCond1ab2 = "";
    $klasCondMat = "";
    if (!empty($klas) && $klas !== 'ALL') {
        $escKl = $koneksi->real_escape_string($klas);
        $klasCond1ab2 = " AND b.KLAS LIKE '%{$escKl}%' ";
        $klasCondMat = " AND m.KLAS LIKE '%{$escKl}%' ";
    } elseif (!empty($dept)) {
        $dLower = strtolower($dept);
        if (strpos($dLower, 'maint') !== false) {
            $klasCond1ab2 = " AND (b.KLAS IN ('Machine', 'Sparepart', 'Part Machine', 'Tools', 'Factory Equipment') OR b.URAIAN LIKE '%MESIN%' OR b.URAIAN LIKE '%BEARING%' OR b.URAIAN LIKE '%PART%') ";
            $klasCondMat  = " AND (m.KLAS IN ('Machine', 'Sparepart', 'Part Machine', 'Tools', 'Factory Equipment') OR m.URAIAN LIKE '%MESIN%' OR m.URAIAN LIKE '%BEARING%' OR m.URAIAN LIKE '%PART%') ";
        } elseif (strpos($dLower, 'mold') !== false) {
            $klasCond1ab2 = " AND (b.KLAS IN ('Mold', 'Tools') OR b.URAIAN LIKE '%MOLD%' OR b.URAIAN LIKE '%INJECTION%') ";
            $klasCondMat  = " AND (m.KLAS IN ('Mold', 'Tools') OR m.URAIAN LIKE '%MOLD%' OR m.URAIAN LIKE '%INJECTION%') ";
        } elseif (strpos($dLower, 'prod') !== false) {
            $klasCond1ab2 = " AND (b.KLAS IN ('Raw Materials', 'Finished Goods', 'Work In Progress')) ";
            $klasCondMat  = " AND (m.KLAS IN ('Raw Materials', 'Finished Goods', 'Work In Progress')) ";
        }
    }

    // 1. CARI DI bc_1ab2 (IT Inventory Pemasukan Pabean dengan Eks BC Lengkap)
    if ($source === 'all' || $source === 'bc_1ab2') {
        $whereSearch = "";
        if (!empty($escQ)) {
            $whereSearch = " AND (b.KODE_BARANG LIKE '%{$escQ}%' OR b.URAIAN LIKE '%{$escQ}%' OR b.NAMA_BS LIKE '%{$escQ}%' OR b.NOMOR_DAFTAR LIKE '%{$escQ}%' OR b.NOMOR_AJU LIKE '%{$escQ}%') ";
        }
        $sql1ab2 = "SELECT 
            b.KODE_BARANG, b.URAIAN, b.KLAS, b.UNIT, 
            COALESCE(b.BC, '') as ref_bc,
            COALESCE(b.NOMOR_DAFTAR, '') as ref_no_daftar,
            COALESCE(b.TANGGAL_DAFTAR, '') as ref_tgl_daftar,
            COALESCE(b.NAMA_BS, '') as ref_supplier,
            COALESCE(b.NOMOR_AJU, '') as ref_nomor_aju,
            COALESCE(b.SERI_BARANG, 1) as ref_seri_barang,
            COALESCE(b.POS_TARIF, '') as ref_hs,
            COALESCE(b.NO_BUKTI, '') as ref_no_bukti,
            COALESCE(b.HARGA_PENYERAHAN, b.CIF, 0) as harga,
            COALESCE(b.CIF, 0) as cif,
            SUM(b.QTY_AKTUAL) as total_qty_masuk
            FROM bc_1ab2 b
            WHERE (b.AB IN ('A', 'M') OR b.AB = '' OR b.AB IS NULL)
              AND {$cmpFilter1ab2}
              {$whereSearch}
              {$klasCond1ab2}
            GROUP BY b.KODE_BARANG, b.URAIAN, b.KLAS, b.UNIT, b.BC, b.NOMOR_DAFTAR, b.TANGGAL_DAFTAR, b.NOMOR_AJU, b.SERI_BARANG, b.POS_TARIF, b.HARGA_PENYERAHAN, b.CIF, b.NAMA_BS, b.NO_BUKTI
            HAVING total_qty_masuk > 0
            ORDER BY b.TANGGAL_DAFTAR DESC, b.KODE_BARANG ASC
            LIMIT 50";

        $res1 = $koneksi->query($sql1ab2);
        if ($res1) {
            while ($r = $res1->fetch_assoc()) {
                $isSelfProduce = in_array($r['KLAS'], ['Finished Goods', 'Mold', 'Work In Progress']) || stripos($r['URAIAN'], 'REGRIND') !== false;
                $results[] = [
                    'source'              => 'bc_1ab2',
                    'source_label'        => 'IT Inventory',
                    'badge_class'         => 'badge-source-pabean',
                    'kode_barang'         => $r['KODE_BARANG'],
                    'nama_barang'         => $r['URAIAN'],
                    'klas'                => !empty($r['KLAS']) ? $r['KLAS'] : 'General',
                    'sat'                 => !empty($r['UNIT']) ? $r['UNIT'] : 'PCE',
                    'ref_bc'              => $r['ref_bc'],
                    'ref_no_daftar'       => $r['ref_no_daftar'],
                    'ref_tgl_daftar'      => $r['ref_tgl_daftar'],
                    'ref_seri_barang'     => (int)$r['ref_seri_barang'],
                    'ref_nomor_aju'       => $r['ref_nomor_aju'],
                    'ref_hs'              => $r['ref_hs'],
                    'ref_supplier'        => $r['ref_supplier'],
                    'ref_no_bukti'        => $r['ref_no_bukti'],
                    'harga'               => (float)$r['harga'],
                    'cif'                 => (float)$r['cif'],
                    'is_internal_produce' => $isSelfProduce ? 1 : 0,
                    'stok_info'           => 'Saldo Masuk: ' . number_format((float)$r['total_qty_masuk'], 2, ',', '.') . ' ' . $r['UNIT']
                ];
            }
        }
    }

    // 2. CARI DI bc_material (Master Material Framas)
    if (($source === 'all' || $source === 'bc_material') && count($results) < 60) {
        $whereSearchMat = "";
        if (!empty($escQ)) {
            $whereSearchMat = " AND (m.KODE_BARANG LIKE '%{$escQ}%' OR m.URAIAN LIKE '%{$escQ}%') ";
        }
        $sqlMat = "SELECT m.KODE_BARANG, m.URAIAN, m.KLAS, m.KODE_SATUAN, m.POS_TARIF, m.UNIT_PRICE, m.PARENT
                   FROM bc_material m
                   WHERE (m.AKTIF IS NULL OR TRIM(m.AKTIF) = '' OR UPPER(TRIM(m.AKTIF)) <> 'N') {$whereSearchMat} {$klasCondMat}
                   ORDER BY m.KLAS ASC, m.KODE_BARANG ASC
                   LIMIT 40";
        $resMat = $koneksi->query($sqlMat);
        if ($resMat) {
            $existingKodes = array_column($results, 'kode_barang');
            while ($rm = $resMat->fetch_assoc()) {
                if ($source === 'all' && in_array($rm['KODE_BARANG'], $existingKodes)) continue;
                $isSelfProduce = in_array($rm['KLAS'], ['Finished Goods', 'Mold', 'Work In Progress', 'Raw Materials']) || stripos($rm['URAIAN'], 'REGRIND') !== false;
                $results[] = [
                    'source'              => 'bc_material',
                    'source_label'        => 'Master Material',
                    'badge_class'         => 'badge-source-material',
                    'kode_barang'         => $rm['KODE_BARANG'],
                    'nama_barang'         => $rm['URAIAN'],
                    'klas'                => !empty($rm['KLAS']) ? $rm['KLAS'] : 'General',
                    'sat'                 => !empty($rm['KODE_SATUAN']) ? $rm['KODE_SATUAN'] : 'PCE',
                    'ref_bc'              => '',
                    'ref_no_daftar'       => '',
                    'ref_tgl_daftar'      => '',
                    'ref_seri_barang'     => 1,
                    'ref_nomor_aju'       => '',
                    'ref_hs'              => $rm['POS_TARIF'] ?? '',
                    'ref_supplier'        => 'Master Framas',
                    'ref_no_bukti'        => '',
                    'harga'               => (float)($rm['UNIT_PRICE'] ?? 0),
                    'cif'                 => 0,
                    'is_internal_produce' => $isSelfProduce ? 1 : 0,
                    'stok_info'           => 'Master Data Material'
                ];
            }
        }
    }

    echo json_encode(['status' => 'OK', 'count' => count($results), 'data' => $results]);
    exit;
}

// --- C2. ENDPOINT TRACING ASAL BAHAN BAKU / EKS BC DARI IT INVENTORY (bc_1ab2) ---
if ($action === 'search_trace_materials') {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim($_GET['q'] ?? '');
    $klas = trim($_GET['klas'] ?? 'Raw Materials');
    $escQ = $koneksi->real_escape_string($q);

    $whereSearch = "";
    if (!empty($escQ)) {
        $whereSearch = " AND (b.KODE_BARANG LIKE '%{$escQ}%' OR b.URAIAN LIKE '%{$escQ}%' OR b.NOMOR_DAFTAR LIKE '%{$escQ}%' OR b.NOMOR_AJU LIKE '%{$escQ}%') ";
    }
    $whereKlas = "";
    if (!empty($klas) && $klas !== 'ALL') {
        $escKl = $koneksi->real_escape_string($klas);
        $whereKlas = " AND b.KLAS LIKE '%{$escKl}%' ";
    }

    $sql = "SELECT 
        b.KODE_BARANG, b.URAIAN, b.KLAS, b.UNIT, 
        COALESCE(b.BC, '23') as ref_bc,
        COALESCE(b.NOMOR_DAFTAR, '') as ref_no_daftar,
        COALESCE(b.TANGGAL_DAFTAR, '') as ref_tgl_daftar,
        COALESCE(b.NOMOR_AJU, '') as ref_nomor_aju,
        COALESCE(b.SERI_BARANG, 1) as ref_seri_barang,
        COALESCE(b.POS_TARIF, '') as ref_hs,
        COALESCE(b.HARGA_PENYERAHAN, b.CIF, 0) as harga,
        COALESCE(b.CIF, 0) as cif,
        COALESCE(b.NAMA_BS, '-') as ref_supplier,
        SUM(b.QTY_AKTUAL) as total_qty_masuk
        FROM bc_1ab2 b
        WHERE (b.AB IN ('A', 'M') OR b.AB = '' OR b.AB IS NULL)
          AND {$cmpFilter1ab2}
          {$whereSearch}
          {$whereKlas}
        GROUP BY b.KODE_BARANG, b.URAIAN, b.KLAS, b.UNIT, b.BC, b.NOMOR_DAFTAR, b.TANGGAL_DAFTAR, b.NOMOR_AJU, b.SERI_BARANG, b.POS_TARIF, b.HARGA_PENYERAHAN, b.CIF, b.NAMA_BS
        HAVING total_qty_masuk > 0
        ORDER BY b.TANGGAL_DAFTAR DESC, b.KODE_BARANG ASC
        LIMIT 40";

    $res = $koneksi->query($sql);
    $data = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $data[] = [
                'kode_barang'     => $r['KODE_BARANG'],
                'nama_barang'     => $r['URAIAN'],
                'klas'            => $r['KLAS'],
                'sat'             => $r['UNIT'],
                'ref_bc'          => $r['ref_bc'],
                'ref_no_daftar'   => $r['ref_no_daftar'],
                'ref_tgl_daftar'  => $r['ref_tgl_daftar'],
                'ref_nomor_aju'   => $r['ref_nomor_aju'],
                'ref_seri_barang' => (int)$r['ref_seri_barang'],
                'ref_hs'          => $r['ref_hs'],
                'ref_supplier'    => $r['ref_supplier'],
                'saldo_qty'       => (float)$r['total_qty_masuk'],
                'harga'           => (float)$r['harga'],
                'cif'             => (float)$r['cif']
            ];
        }
    }
    echo json_encode(['status' => 'OK', 'count' => count($data), 'data' => $data]);
    exit;
}

// --- D. SIMPAN PERMINTAAN (SAVE / UPDATE) ---
if ($action === 'save') {
    header('Content-Type: application/json; charset=utf-8');
    $raw = file_get_contents('php://input');
    $post = json_decode($raw, true) ?: $_POST;

    $id          = trim($post['id'] ?? '');
    $plantAsal   = trim($post['plant_asal'] ?? ($post['cmp_id'] ?? $sessionCmpId));
    if (empty($plantAsal) || $plantAsal === 'ALL') $plantAsal = 'FRM-1';
    $plantTujuan = trim($post['plant_tujuan'] ?? '');
    if (empty($plantTujuan)) {
        $plantTujuan = ($plantAsal === 'FRM-1') ? 'FRM-2' : 'FRM-1';
    }

    $reqNo       = trim($post['req_no'] ?? '');
    $reqDate     = trim($post['req_date'] ?? date('Y-m-d'));
    $needDate    = !empty($post['need_date']) ? trim($post['need_date']) : null;
    $deptPemohon = trim($post['dept_pemohon'] ?? 'Maintenance');
    $deptTujuan  = trim($post['dept_tujuan'] ?? 'GUDANG');
    $klas        = trim($post['klas'] ?? 'General');
    $pic         = trim($post['pic'] ?? $currentUser);
    $woNo        = trim($post['wo_no'] ?? '');
    $note        = trim($post['note'] ?? '');
    $targetStatus = strtoupper(trim($post['status'] ?? 'PENDING'));
    if (!in_array($targetStatus, ['DRAFT', 'PENDING', 'APPROVED'])) $targetStatus = 'PENDING';
    $items       = $post['items'] ?? [];

    if (empty($items)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Harap tambahkan minimal 1 item barang yang diminta.']);
        exit;
    }

    $isNew = empty($id);
    if ($isNew) {
        $id = bin2hex(random_bytes(16));
    }

    // Auto-generate nomor BPPB jika kosong atau jika baris baru sudah ada yg pakai nomor tsb
    // Format resmi: <NAMA_DEPARTEMEN>-<YYYY-MM-DD>-<SEQ> (contoh: MAINTENANCE-2026-12-02-001)
    if (empty($reqNo)) {
        $reqNo = generateNextDeptReqNo($koneksi, $deptPemohon, $reqDate);
    } elseif ($isNew) {
        $escChkNo = $koneksi->real_escape_string($reqNo);
        $qDup = $koneksi->query("SELECT id FROM bc_issue_dept_req_hdr WHERE req_no = '{$escChkNo}' LIMIT 1");
        if ($qDup && $qDup->num_rows > 0) {
            $reqNo = generateNextDeptReqNo($koneksi, $deptPemohon, $reqDate);
        }
    }

    $escId          = $koneksi->real_escape_string($id);
    $escCmp         = $koneksi->real_escape_string($plantAsal);
    $escPlantTujuan = $koneksi->real_escape_string($plantTujuan);
    $escReqNo       = $koneksi->real_escape_string($reqNo);
    $escReqDate     = $koneksi->real_escape_string($reqDate);
    $escDeptPemohon = $koneksi->real_escape_string($deptPemohon);
    $escDeptTujuan  = $koneksi->real_escape_string($deptTujuan);
    $escKlas        = $koneksi->real_escape_string($klas);
    $escPic         = $koneksi->real_escape_string($pic);
    $escWoNo        = $koneksi->real_escape_string($woNo);
    $escNote        = $koneksi->real_escape_string($note);
    $escUser        = $koneksi->real_escape_string($currentUser);
    $needDtSql      = !empty($needDate) ? "'{$koneksi->real_escape_string($needDate)}'" : "NULL";

    $koneksi->begin_transaction();
    try {
        if ($isNew) {
            $sqlHdr = "INSERT INTO bc_issue_dept_req_hdr 
                (cmp_id, id, req_no, no_bukti, req_date, tgl, need_date, dept_pemohon, dept_fr, dept_tujuan, dept_to, plant_tujuan, klas, pic, wo_no, wo_id, note, status, created_by, setby)
                VALUES 
                ('{$escCmp}', '{$escId}', '{$escReqNo}', '{$escReqNo}', '{$escReqDate}', '{$escReqDate}', {$needDtSql}, '{$escDeptPemohon}', '{$escDeptPemohon}', '{$escDeptTujuan}', '{$escDeptTujuan}', '{$escPlantTujuan}', '{$escKlas}', '{$escPic}', '{$escWoNo}', '{$escWoNo}', '{$escNote}', '{$targetStatus}', '{$escUser}', '{$escUser}')";
            if (!$koneksi->query($sqlHdr)) {
                throw new Exception('Gagal menyimpan header: ' . $koneksi->error);
            }
        } else {
            $sqlHdr = "UPDATE bc_issue_dept_req_hdr SET 
                cmp_id = '{$escCmp}',
                req_no = '{$escReqNo}', no_bukti = '{$escReqNo}',
                req_date = '{$escReqDate}', tgl = '{$escReqDate}',
                need_date = {$needDtSql},
                dept_pemohon = '{$escDeptPemohon}', dept_fr = '{$escDeptPemohon}',
                dept_tujuan = '{$escDeptTujuan}', dept_to = '{$escDeptTujuan}',
                plant_tujuan = '{$escPlantTujuan}',
                klas = '{$escKlas}', pic = '{$escPic}',
                wo_no = '{$escWoNo}', wo_id = '{$escWoNo}',
                note = '{$escNote}', status = '{$targetStatus}'
                WHERE id = '{$escId}'";
            if (!$koneksi->query($sqlHdr)) {
                throw new Exception('Gagal memperbarui header: ' . $koneksi->error);
            }
            $koneksi->query("DELETE FROM bc_issue_dept_req_dtl WHERE id_hdr = '{$escId}'");
        }

        // Insert Item Rincian dengan Eks BC & Tracing Lengkap
        $stmtDtl = $koneksi->prepare("INSERT INTO bc_issue_dept_req_dtl 
            (cmp_id, id, id_hdr, req_no, seq, kode_barang, nama_barang, sat, klas, qty_req, qty, qty_appr, source_type, ref_bc, ref_nomor_aju, ref_no_daftar, ref_tgl_daftar, ref_seri_barang, ref_hs, ref_no_bukti, is_internal_produce, trace_material_json, note, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        $seq = 1;
        foreach ($items as $it) {
            $dtlId   = bin2hex(random_bytes(16));
            $kd      = trim($it['kode_barang'] ?? '');
            $nm      = trim($it['nama_barang'] ?? '');
            $sat     = trim($it['sat'] ?? 'PCE');
            $iKlas   = trim($it['klas'] ?? $klas);
            $qtyReq  = (float)($it['qty_req'] ?? 1);
            $qtyAppr = ($targetStatus === 'APPROVED') ? $qtyReq : 0.0;
            $srcType = trim($it['source_type'] ?? 'bc_1ab2');
            $refBc   = trim($it['ref_bc'] ?? '');
            $refAju  = trim($it['ref_nomor_aju'] ?? '');
            $refDaft = trim($it['ref_no_daftar'] ?? '');
            $refTgl  = trim($it['ref_tgl_daftar'] ?? '');
            $refSeri = (int)($it['ref_seri_barang'] ?? 1);
            $refHs   = trim($it['ref_hs'] ?? '');
            $refBkt  = trim($it['ref_no_bukti'] ?? '');
            $isProduce = (int)($it['is_internal_produce'] ?? 0);
            $traceJson = !empty($it['trace_material_json']) ? (is_array($it['trace_material_json']) ? json_encode($it['trace_material_json']) : $it['trace_material_json']) : null;
            $iNote   = trim($it['note'] ?? '');
            $iStatus = $targetStatus;

            if (empty($kd) || $qtyReq <= 0) continue;

            $stmtDtl->bind_param("ssssissssdddsssssississs",
                $escCmp, $dtlId, $id, $reqNo, $seq,
                $kd, $nm, $sat, $iKlas,
                $qtyReq, $qtyReq, $qtyAppr,
                $srcType, $refBc, $refAju, $refDaft, $refTgl, $refSeri, $refHs, $refBkt,
                $isProduce, $traceJson, $iNote, $iStatus
            );
            $stmtDtl->execute();
            $seq++;
        }
        $stmtDtl->close();

        $koneksi->commit();
        echo json_encode([
            'status' => 'OK',
            'id' => $id,
            'req_no' => $reqNo,
            'message' => "Permintaan BPPB '{$reqNo}' berhasil disimpan dengan status: {$targetStatus}."
        ]);
        exit;
    } catch (Throwable $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => $e->getMessage()]);
        exit;
    }
}

// --- E. APPROVE / REJECT / COMPLETE / DELETE ---
if ($action === 'update_status') {
    header('Content-Type: application/json; charset=utf-8');
    $id = trim($_POST['id'] ?? '');
    $targetStatus = strtoupper(trim($_POST['status'] ?? ''));
    $reason = trim($_POST['reason'] ?? '');
    $escId = $koneksi->real_escape_string($id);
    $escUser = $koneksi->real_escape_string($currentUser);
    $escReason = $koneksi->real_escape_string($reason);

    if (empty($escId)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'ID permintaan tidak valid.']);
        exit;
    }

    if ($targetStatus === 'APPROVED') {
        $sql = "UPDATE bc_issue_dept_req_hdr SET 
            status = 'APPROVED', approved_by_1 = '{$escUser}', approved_at_1 = NOW() 
            WHERE id = '{$escId}'";
        $koneksi->query($sql);
        $koneksi->query("UPDATE bc_issue_dept_req_dtl SET status = 'APPROVED', qty_appr = qty_req WHERE id_hdr = '{$escId}'");
        echo json_encode(['status' => 'OK', 'message' => 'Permintaan BPPB berhasil disetujui (APPROVED). Siap untuk ditransfer ke Dokumen BC 2.7.']);
        exit;
    } elseif ($targetStatus === 'REJECTED') {
        $sql = "UPDATE bc_issue_dept_req_hdr SET 
            status = 'REJECTED', rejected_by = '{$escUser}', reject_reason = '{$escReason}' 
            WHERE id = '{$escId}'";
        $koneksi->query($sql);
        $koneksi->query("UPDATE bc_issue_dept_req_dtl SET status = 'REJECTED' WHERE id_hdr = '{$escId}'");
        echo json_encode(['status' => 'OK', 'message' => 'Permintaan BPPB telah ditolak.']);
        exit;
    } elseif ($targetStatus === 'COMPLETED') {
        $sql = "UPDATE bc_issue_dept_req_hdr SET status = 'COMPLETED' WHERE id = '{$escId}'";
        $koneksi->query($sql);
        $koneksi->query("UPDATE bc_issue_dept_req_dtl SET status = 'COMPLETED', qty_issued = qty_appr WHERE id_hdr = '{$escId}'");
        echo json_encode(['status' => 'OK', 'message' => 'Status BPPB berhasil diselesaikan (COMPLETED).']);
        exit;
    } elseif ($targetStatus === 'DELETE') {
        $koneksi->query("DELETE FROM bc_issue_dept_req_dtl WHERE id_hdr = '{$escId}'");
        $koneksi->query("DELETE FROM bc_issue_dept_req_hdr WHERE id = '{$escId}'");
        echo json_encode(['status' => 'OK', 'message' => 'Data permintaan BPPB berhasil dihapus.']);
        exit;
    }
}

// --- F. TRANSFER KE HOST TO HOST (BC 2.7 ANTAR FRAMAS) ---
if ($action === 'transfer_h2h') {
    header('Content-Type: application/json; charset=utf-8');
    $id = trim($_REQUEST['id'] ?? '');
    $escId = $koneksi->real_escape_string($id);

    // Ambil Data Header
    $qH = $koneksi->query("SELECT * FROM bc_issue_dept_req_hdr WHERE id = '{$escId}' LIMIT 1");
    if (!$qH || $qH->num_rows === 0) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Data BPPB tidak ditemukan.']);
        exit;
    }
    $hdr = $qH->fetch_assoc();

    $plantAsal   = !empty($hdr['cmp_id']) ? $hdr['cmp_id'] : 'FRM-1';
    $plantTujuan = !empty($hdr['plant_tujuan']) ? $hdr['plant_tujuan'] : (($plantAsal === 'FRM-1') ? 'FRM-2' : 'FRM-1');

    if ($plantAsal === $plantTujuan) {
        echo json_encode(['status' => 'ERROR', 'message' => "Plant asal ({$plantAsal}) dan tujuan ({$plantTujuan}) tidak boleh sama untuk transfer BC 2.7."]);
        exit;
    }

    // Ambil Detail Barang
    $qD = $koneksi->query("SELECT * FROM bc_issue_dept_req_dtl WHERE id_hdr = '{$escId}' ORDER BY seq ASC, id ASC");
    $items = [];
    if ($qD) {
        while ($r = $qD->fetch_assoc()) $items[] = $r;
    }
    if (empty($items)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Tidak ada item barang dalam BPPB ini untuk ditransfer.']);
        exit;
    }

    // Ambil Profil Plant Asal & Plant Tujuan
    $escAsal   = $koneksi->real_escape_string($plantAsal);
    $escTujuan = $koneksi->real_escape_string($plantTujuan);

    $cmpAsal   = $koneksi->query("SELECT * FROM bc_ceisa_company WHERE cmp_id = '{$escAsal}' LIMIT 1")->fetch_assoc() ?: [];
    $cmpTujuan = $koneksi->query("SELECT * FROM bc_ceisa_company WHERE cmp_id = '{$escTujuan}' LIMIT 1")->fetch_assoc() ?: [];

    $metaAsal   = $framasPlantMeta[$plantAsal] ?? ['title' => $plantAsal, 'fullname' => "PT FRAMAS INDONESIA ({$plantAsal})", 'location' => ''];
    $metaTujuan = $framasPlantMeta[$plantTujuan] ?? ['title' => $plantTujuan, 'fullname' => "PT FRAMAS INDONESIA ({$plantTujuan})", 'location' => ''];

    $npwpFramas = preg_replace('/[^0-9]/', '', $cmpAsal['npwp'] ?? '010816064431000');
    $namaAsal   = $cmpAsal['cmp_name'] ?: $metaAsal['fullname'];
    $alamatAsal = $cmpAsal['alamat'] ?: $metaAsal['location'];
    $namaTujuan = $cmpTujuan['cmp_name'] ?: $metaTujuan['fullname'];
    $alamatTujuan = $cmpTujuan['alamat'] ?: $metaTujuan['location'];
    $kodeKantor = $cmpAsal['kode_kantor'] ?: '050900';
    $ijinAsal   = $cmpAsal['nomor_skep'] ?: '000001/TPB/2020';
    $tglIjinAsal = $cmpAsal['tanggal_skep'] ?: '2020-01-01';
    $ijinTujuan = $cmpTujuan['nomor_skep'] ?: '000002/TPB/2020';
    $tglIjinTujuan = $cmpTujuan['tanggal_skep'] ?: '2020-01-01';

    // Nomor AJU BC 2.7
    $cleanBc  = '27';
    $kodeDok6 = str_pad($cleanBc, 6, '0', STR_PAD_LEFT);
    $kdCmp6   = substr($npwpFramas, 0, 6);
    if (strlen($kdCmp6) < 6) $kdCmp6 = str_pad($kdCmp6, 6, '0', STR_PAD_RIGHT);
    $tgl8     = date('Ymd');
    $prefixAju = $kodeDok6 . $kdCmp6 . $tgl8;

    $qSeq = $koneksi->query("SELECT nomor_aju FROM bc_ceisa_header WHERE nomor_aju LIKE '{$prefixAju}%' ORDER BY nomor_aju DESC LIMIT 1");
    $lastSeq = 0;
    if ($qSeq && $rSeq = $qSeq->fetch_assoc()) {
        $lastSeq = (int)substr($rSeq['nomor_aju'], -6);
    }
    $newSeq = str_pad($lastSeq + 1, 6, '0', STR_PAD_LEFT);
    $nomorAju = $prefixAju . $newSeq;
    $escAju = $koneksi->real_escape_string($nomorAju);

    $reqNo = $hdr['req_no'] ?: $hdr['no_bukti'];
    $reqDate = $hdr['req_date'] ?: ($hdr['tgl'] ?: date('Y-m-d'));

    // Hitung akumulasi qty, kemasan, netto, bruto, harga penyerahan
    $totQty = 0; $totKem = 0; $totHrg = 0; $totNetto = 0; $totBruto = 0;
    foreach ($items as $it) {
        $q = (float)($it['qty_appr'] > 0 ? $it['qty_appr'] : ($it['qty_req'] > 0 ? $it['qty_req'] : $it['qty']));
        if ($q <= 0) $q = 1;
        $prc = (float)($it['harga'] ?? 0);
        if ($prc <= 0) $prc = 10000;
        $fob = round($q * $prc, 2);
        $net = round($q * 0.15, 2);
        $brt = round($q * 0.17, 2);
        $kem = max(1, (int)ceil($q / 40));

        $totQty += $q;
        $totHrg += $fob;
        $totNetto += $net;
        $totBruto += $brt;
        $totKem += $kem;
    }

    $koneksi->begin_transaction();
    try {
        // 1. bc_ceisa_header
        $koneksi->query("DELETE FROM bc_ceisa_header WHERE nomor_aju = '{$escAju}'");
        $sqlH = "INSERT INTO bc_ceisa_header (
            cmp_id, nomor_aju, kode_dokumen, kode_kantor, kode_kantor_tujuan,
            kode_tujuan_pengiriman, kode_tujuan_tpb, kode_valuta,
            fob, cif, harga_penyerahan, netto, bruto,
            tanggal_pernyataan, user_id, upd_time
        ) VALUES (
            '{$escAsal}', '{$escAju}', '{$cleanBc}', '{$kodeKantor}', '{$kodeKantor}',
            '1', '1', 'IDR',
            {$totHrg}, {$totHrg}, {$totHrg}, {$totNetto}, {$totBruto},
            '{$reqDate}', 'DEPT_REQ', NOW()
        )";
        if (!$koneksi->query($sqlH)) {
            throw new Exception("Gagal menyimpan Header CEISA: " . $koneksi->error);
        }

        // 2. bc_ceisa_entitas
        $koneksi->query("DELETE FROM bc_ceisa_entitas WHERE nomor_aju = '{$escAju}'");
        // Seri 1: Pengirim TPB (Plant Asal)
        $koneksi->query("INSERT INTO bc_ceisa_entitas (
            cmp_id, nomor_aju, seri, kode_entitas, kode_jenis_identitas,
            nomor_identitas, nama_entitas, alamat_entitas, nomor_ijin_entitas, tanggal_ijin_entitas, kode_negara
        ) VALUES (
            '{$escAsal}', '{$escAju}', 1, '3', '5',
            '{$npwpFramas}', '{$koneksi->real_escape_string($namaAsal)}', '{$koneksi->real_escape_string($alamatAsal)}',
            '{$koneksi->real_escape_string($ijinAsal)}', '{$tglIjinAsal}', 'ID'
        )");
        // Seri 2: Penyelenggara TPB (PT FRAMAS INDONESIA)
        $koneksi->query("INSERT INTO bc_ceisa_entitas (
            cmp_id, nomor_aju, seri, kode_entitas, kode_jenis_identitas,
            nomor_identitas, nama_entitas, alamat_entitas, kode_negara
        ) VALUES (
            '{$escAsal}', '{$escAju}', 2, '7', '5',
            '{$npwpFramas}', 'PT FRAMAS INDONESIA', '{$koneksi->real_escape_string($alamatAsal)}', 'ID'
        )");
        // Seri 3: Penerima TPB (Plant Tujuan)
        $koneksi->query("INSERT INTO bc_ceisa_entitas (
            cmp_id, nomor_aju, seri, kode_entitas, kode_jenis_identitas,
            nomor_identitas, nama_entitas, alamat_entitas, nomor_ijin_entitas, tanggal_ijin_entitas, kode_negara
        ) VALUES (
            '{$escAsal}', '{$escAju}', 3, '8', '5',
            '{$npwpFramas}', '{$koneksi->real_escape_string($namaTujuan)}', '{$koneksi->real_escape_string($alamatTujuan)}',
            '{$koneksi->real_escape_string($ijinTujuan)}', '{$tglIjinTujuan}', 'ID'
        )");

        // 3. bc_ceisa_barang
        $koneksi->query("DELETE FROM bc_ceisa_barang WHERE nomor_aju = '{$escAju}'");
        $seri = 1;
        foreach ($items as $it) {
            $q = (float)($it['qty_appr'] > 0 ? $it['qty_appr'] : ($it['qty_req'] > 0 ? $it['qty_req'] : $it['qty']));
            if ($q <= 0) $q = 1;
            $kd = $koneksi->real_escape_string($it['kode_barang']);
            $ur = $koneksi->real_escape_string($it['nama_barang']);
            $st = $koneksi->real_escape_string($it['sat'] ?: 'PCE');
            $prc = (float)($it['harga'] ?? 0);
            if ($prc <= 0) $prc = 10000;
            $fob = round($q * $prc, 2);
            $net = round($q * 0.15, 2);
            $brt = round($q * 0.17, 2);
            $kem = max(1, (int)ceil($q / 40));

            $koneksi->query("INSERT INTO bc_ceisa_barang (
                cmp_id, nomor_aju, seri_barang, kode_barang, uraian, kode_satuan, jumlah_satuan,
                kode_kemasan, jumlah_kemasan, netto, bruto, harga_satuan, fob, cif, cif_rupiah,
                harga_penyerahan, user_id, upd_time
            ) VALUES (
                '{$escAsal}', '{$escAju}', {$seri}, '{$kd}', '{$ur}', '{$st}', {$q},
                'CT', {$kem}, {$net}, {$brt}, {$prc}, {$fob}, {$fob}, {$fob},
                {$fob}, 'DEPT_REQ', NOW()
            )");
            $seri++;
        }

        // 3b. bc_ceisa_bahanbaku (Sheet Bahan Baku BC 2.7 / Rekam Data Eks BC Pabean)
        $koneksi->query("DELETE FROM bc_ceisa_bahanbaku WHERE nomor_aju = '{$escAju}'");
        $seriBb = 1;
        $dokPabeanList = [];
        foreach ($items as $it) {
            $q = (float)($it['qty_appr'] > 0 ? $it['qty_appr'] : ($it['qty_req'] > 0 ? $it['qty_req'] : $it['qty']));
            if ($q <= 0) $q = 1;
            $prc = (float)($it['harga'] ?? 0);
            if ($prc <= 0) $prc = 10000;
            $fob = round($q * $prc, 2);
            $net = round($q * 0.15, 2);
            $brt = round($q * 0.17, 2);

            $bbKd   = $it['kode_barang'];
            $bbNm   = $it['nama_barang'];
            $bbSat  = $it['sat'] ?: 'PCE';
            $bbHs   = $it['ref_hs'] ?? '';
            $refBc  = !empty($it['ref_bc']) ? $it['ref_bc'] : '23';
            $refDaft= $it['ref_no_daftar'] ?? '';
            $refTgl = $it['ref_tgl_daftar'] ?? '';
            $refAju = $it['ref_nomor_aju'] ?? '';
            $refSeri= (int)($it['ref_seri_barang'] ?: 1);

            // Jika barang hasil produksi internal yang telah ditrace bahan bakunya
            if (!empty($it['is_internal_produce']) && !empty($it['trace_material_json'])) {
                $tj = json_decode($it['trace_material_json'], true);
                if ($tj && !empty($tj['kode_barang'])) {
                    $bbKd   = $tj['kode_barang'];
                    $bbNm   = $tj['nama_barang'];
                    $bbSat  = $tj['sat'] ?: $bbSat;
                    $bbHs   = !empty($tj['ref_hs']) ? $tj['ref_hs'] : $bbHs;
                    $refBc  = !empty($tj['ref_bc']) ? $tj['ref_bc'] : $refBc;
                    $refDaft= !empty($tj['ref_no_daftar']) ? $tj['ref_no_daftar'] : $refDaft;
                    $refTgl = !empty($tj['ref_tgl_daftar']) ? $tj['ref_tgl_daftar'] : $refTgl;
                    $refAju = !empty($tj['ref_nomor_aju']) ? $tj['ref_nomor_aju'] : $refAju;
                    $refSeri= (int)($tj['ref_seri_barang'] ?: $refSeri);
                }
            }

            $asalBb = ($refBc === '40') ? '1' : '0'; // 1 = Lokal (BC 40), 0 = Impor / Luar Negeri

            $escBbKd   = $koneksi->real_escape_string($bbKd);
            $escBbNm   = $koneksi->real_escape_string($bbNm);
            $escBbSat  = $koneksi->real_escape_string($bbSat);
            $escBbHs   = $koneksi->real_escape_string($bbHs);
            $escRefBc  = $koneksi->real_escape_string($refBc);
            $escRefDaft= $koneksi->real_escape_string($refDaft);
            $escRefTgl = $koneksi->real_escape_string($refTgl);
            $escRefAju = $koneksi->real_escape_string($refAju);

            $koneksi->query("INSERT INTO bc_ceisa_bahanbaku (
                cmp_id, nomor_aju, seri_barang, seri_bahan_baku, kode_asal_bahan_baku,
                hs, kode_barang, uraian, merek, tipe, ukuran, spesifikasi_lain,
                kode_satuan, jumlah_satuan, kode_kemasan, jumlah_kemasan,
                kode_dokumen_asal, nomor_daftar_asal, tanggal_daftar_asal, nomor_aju_asal, seri_barang_asal,
                netto, bruto, cif, cif_rupiah, ndpbm, harga_penyerahan, user_id, upd_time
            ) VALUES (
                '{$escAsal}', '{$escAju}', {$seriBb}, 1, '{$asalBb}',
                '{$escBbHs}', '{$escBbKd}', '{$escBbNm}', '-', '-', '-', '-',
                '{$escBbSat}', {$q}, 'CT', 1,
                '{$escRefBc}', '{$escRefDaft}', '{$escRefTgl}', '{$escRefAju}', {$refSeri},
                {$net}, {$brt}, {$fob}, {$fob}, 1, {$fob}, 'DEPT_REQ', NOW()
            )");

            if (!empty($refDaft)) {
                $dokPabeanList["{$refBc}_{$refDaft}"] = [
                    'kode_dokumen'    => $refBc,
                    'nomor_dokumen'   => $refDaft,
                    'tanggal_dokumen' => !empty($refTgl) ? $refTgl : $reqDate
                ];
            }
            $seriBb++;
        }

        // 4. bc_ceisa_dokumen (BPPB No sebagai Surat Jalan 217 + Dokumen Pabean Asal Eks BC)
        $koneksi->query("DELETE FROM bc_ceisa_dokumen WHERE nomor_aju = '{$escAju}'");
        $escReqNo = $koneksi->real_escape_string($reqNo);
        $koneksi->query("INSERT INTO bc_ceisa_dokumen (
            cmp_id, nomor_aju, seri, kode_dokumen, nomor_dokumen, tanggal_dokumen, user_id, upd_time
        ) VALUES (
            '{$escAsal}', '{$escAju}', 1, '217', '{$escReqNo}', '{$reqDate}', 'DEPT_REQ', NOW()
        )");

        $seriDok = 2;
        foreach ($dokPabeanList as $dp) {
            $eKode = $koneksi->real_escape_string($dp['kode_dokumen']);
            $eNom  = $koneksi->real_escape_string($dp['nomor_dokumen']);
            $eTgl  = $koneksi->real_escape_string($dp['tanggal_dokumen']);
            $koneksi->query("INSERT INTO bc_ceisa_dokumen (
                cmp_id, nomor_aju, seri, kode_dokumen, nomor_dokumen, tanggal_dokumen, user_id, upd_time
            ) VALUES (
                '{$escAsal}', '{$escAju}', {$seriDok}, '{$eKode}', '{$eNom}', '{$eTgl}', 'DEPT_REQ', NOW()
            )");
            $seriDok++;
        }

        // 5. bc_ceisa_kemasan
        $koneksi->query("DELETE FROM bc_ceisa_kemasan WHERE nomor_aju = '{$escAju}'");
        $koneksi->query("INSERT INTO bc_ceisa_kemasan (
            cmp_id, nomor_aju, seri, kode_kemasan, jumlah_kemasan, merek, user_id, upd_time
        ) VALUES (
            '{$escAsal}', '{$escAju}', 1, 'CT', {$totKem}, 'FRAMAS', 'DEPT_REQ', NOW()
        )");

        // 6. Update BPPB Header
        $escUser = $koneksi->real_escape_string($currentUser);
        $koneksi->query("UPDATE bc_issue_dept_req_hdr SET
            nomor_aju = '{$escAju}',
            status = 'COMPLETED',
            h2h_transferred_at = NOW(),
            h2h_transferred_by = '{$escUser}'
            WHERE id = '{$escId}'");

        $koneksi->commit();

        echo json_encode([
            'status' => 'OK',
            'nomor_aju' => $nomorAju,
            'plant_asal' => $plantAsal,
            'plant_tujuan' => $plantTujuan,
            'item_count' => count($items),
            'total_qty' => $totQty,
            'message' => "BPPB No. {$reqNo} berhasil ditransfer ke Host to Host sebagai Dokumen BC 2.7 ({$plantAsal} ➔ {$plantTujuan}) dengan Nomor AJU: {$nomorAju}."
        ]);
        exit;
    } catch (\Throwable $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal transfer ke H2H: ' . $e->getMessage()]);
        exit;
    }
}

// --- G. CETAK BPPB (PRINT BUKTI PERMINTAAN & PENGELUARAN BARANG ANTAR PLANT) ---
if ($action === 'print_bppb') {
    $id = trim($_GET['id'] ?? '');
    $escId = $koneksi->real_escape_string($id);
    $qH = $koneksi->query("SELECT * FROM bc_issue_dept_req_hdr WHERE id = '{$escId}' LIMIT 1");
    if (!$qH || $qH->num_rows === 0) die("Dokumen tidak ditemukan.");
    $hdr = $qH->fetch_assoc();
    $qD = $koneksi->query("SELECT * FROM bc_issue_dept_req_dtl WHERE id_hdr = '{$escId}' ORDER BY seq ASC");
    $items = [];
    if ($qD) while ($r = $qD->fetch_assoc()) $items[] = $r;

    $plantAsal   = !empty($hdr['cmp_id']) ? $hdr['cmp_id'] : 'FRM-1';
    $plantTujuan = !empty($hdr['plant_tujuan']) ? $hdr['plant_tujuan'] : (($plantAsal === 'FRM-1') ? 'FRM-2' : 'FRM-1');
    $metaAsal    = $framasPlantMeta[$plantAsal] ?? ['title' => $plantAsal, 'fullname' => "PT FRAMAS INDONESIA ({$plantAsal})", 'location' => ''];
    $metaTujuan  = $framasPlantMeta[$plantTujuan] ?? ['title' => $plantTujuan, 'fullname' => "PT FRAMAS INDONESIA ({$plantTujuan})", 'location' => ''];
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <title>BPPB - <?= htmlspecialchars($hdr['req_no']) ?></title>
        <style>
            @page { size: A4 portrait; margin: 12mm; }
            body { font-family: Arial, sans-serif; font-size: 11px; color: #111; margin: 0; padding: 20px; background: #fff; }
            .print-header { display: flex; align-items: center; border-bottom: 2px solid #333; padding-bottom: 10px; margin-bottom: 12px; }
            .print-logo { height: 42px; margin-right: 15px; }
            .print-title { flex: 1; }
            .print-title h2 { margin: 0 0 4px 0; font-size: 16px; font-weight: 800; text-transform: uppercase; }
            .print-title p { margin: 0; font-size: 11px; color: #444; font-weight: 600; }
            .meta-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 15px; background: #fafafa; border: 1px solid #ddd; padding: 10px; border-radius: 4px; }
            .meta-row { display: flex; margin-bottom: 4px; }
            .meta-label { width: 140px; font-weight: bold; color: #333; }
            .meta-val { flex: 1; }
            .route-box-print { background: #e6f7ff; border: 1px solid #91d5ff; border-radius: 4px; padding: 6px 10px; margin-bottom: 12px; font-size: 11px; display: flex; align-items: center; justify-content: space-between; }
            table.bppb-tbl { width: 100%; border-collapse: collapse; margin-bottom: 20px; }
            table.bppb-tbl th, table.bppb-tbl td { border: 1px solid #444; padding: 6px 8px; font-size: 10px; }
            table.bppb-tbl th { background: #f0f0f0; text-align: center; font-weight: bold; }
            .sig-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; text-align: center; margin-top: 25px; page-break-inside: avoid; }
            .sig-box { border: 1px solid #999; padding: 8px; border-radius: 4px; height: 95px; display: flex; flex-direction: column; justify-content: space-between; }
            .sig-title { font-weight: bold; font-size: 9.5px; border-bottom: 1px solid #ccc; padding-bottom: 4px; }
            .sig-name { font-size: 10px; border-top: 1px dashed #777; padding-top: 4px; }
            @media print {
                .no-print { display: none !important; }
                body { padding: 0; }
            }
        </style>
    </head>
    <body>
        <div class="no-print" style="margin-bottom: 15px; padding: 10px; background: #e6f7ff; border: 1px solid #91d5ff; border-radius: 4px; display: flex; justify-content: space-between; align-items: center;">
            <div><strong>Pratinjau Cetak BPPB Antar Plant</strong> (Bukti Permintaan & Pengeluaran Barang Antar Fasilitas Framas)</div>
            <div>
                <button type="button" onclick="window.print()" style="background:#1890ff; color:#fff; border:none; padding:6px 14px; border-radius:4px; font-weight:bold; cursor:pointer;">🖨️ Cetak Formulir</button>
                <button type="button" onclick="window.close()" style="background:#f5f5f5; border:1px solid #ccc; padding:6px 14px; border-radius:4px; margin-left:6px; cursor:pointer;">Tutup</button>
            </div>
        </div>

        <div class="print-header">
            <img src="/assets/logo.png" class="print-logo" onerror="this.style.display='none'">
            <div class="print-title">
                <h2>PT FRAMAS INDONESIA</h2>
                <p>BUKTI PERMINTAAN & PENGELUARAN BARANG (BPPB) ANTAR PLANT</p>
                <div style="font-size: 9.5px; color: #666;">Dasar Dokumen Pabean: <strong>BC 2.7 (Perpindahan Barang Antar Kawasan Berikat / PLB)</strong></div>
            </div>
            <div style="text-align: right;">
                <div style="font-size: 13px; font-weight: 800; font-family: monospace; color:#096dd9;"><?= htmlspecialchars($hdr['req_no']) ?></div>
                <div style="font-size: 9.5px; color: #666;">Status: <strong><?= htmlspecialchars($hdr['status']) ?></strong></div>
            </div>
        </div>

        <div class="route-box-print">
            <div>
                <strong>RUTE TRANSFER ANTAR PLANT:</strong> 
                <span style="font-weight:700; color:#096dd9;"><?= htmlspecialchars($metaAsal['title']) ?></span> 
                ➔ 
                <span style="font-weight:700; color:#389e0d;"><?= htmlspecialchars($metaTujuan['title']) ?></span>
            </div>
            <div>
                <?php if (!empty($hdr['nomor_aju'])): ?>
                    <span>No. AJU BC 2.7 (H2H): <strong style="font-family:monospace; color:#096dd9;"><?= htmlspecialchars($hdr['nomor_aju']) ?></strong></span>
                <?php else: ?>
                    <span style="color:#fa8c16; font-style:italic;">Draft BPPB (Belum ditransfer ke H2H)</span>
                <?php endif; ?>
            </div>
        </div>

        <div class="meta-grid">
            <div>
                <div class="meta-row"><span class="meta-label">Plant Pengirim (Asal)</span><span class="meta-val">: <strong><?= htmlspecialchars($metaAsal['fullname']) ?></strong></span></div>
                <div class="meta-row"><span class="meta-label">Lokasi Plant Asal</span><span class="meta-val">: <?= htmlspecialchars($metaAsal['location']) ?></span></div>
                <div class="meta-row"><span class="meta-label">Departemen Pemohon</span><span class="meta-val">: <strong><?= htmlspecialchars($hdr['dept_pemohon']) ?></strong></span></div>
                <div class="meta-row"><span class="meta-label">PIC Pemohon</span><span class="meta-val">: <?= htmlspecialchars($hdr['pic'] ?: '-') ?></span></div>
                <div class="meta-row"><span class="meta-label">Tgl. Permintaan</span><span class="meta-val">: <?= htmlspecialchars($hdr['req_date']) ?></span></div>
                <div class="meta-row"><span class="meta-label">Target Tgl. Butuh</span><span class="meta-val">: <?= htmlspecialchars($hdr['need_date'] ?: '-') ?></span></div>
            </div>
            <div>
                <div class="meta-row"><span class="meta-label">Plant Penerima (Tujuan)</span><span class="meta-val">: <strong><?= htmlspecialchars($metaTujuan['fullname']) ?></strong></span></div>
                <div class="meta-row"><span class="meta-label">Lokasi Plant Tujuan</span><span class="meta-val">: <?= htmlspecialchars($metaTujuan['location']) ?></span></div>
                <div class="meta-row"><span class="meta-label">Departemen Tujuan</span><span class="meta-val">: <strong><?= htmlspecialchars($hdr['dept_tujuan']) ?></strong></span></div>
                <div class="meta-row"><span class="meta-label">No. WO / Mesin Ref</span><span class="meta-val">: <?= htmlspecialchars($hdr['wo_no'] ?: '-') ?></span></div>
                <div class="meta-row"><span class="meta-label">Kategori / Klasifikasi</span><span class="meta-val">: <?= htmlspecialchars($hdr['klas']) ?></span></div>
                <div class="meta-row"><span class="meta-label">Catatan / Keperluan</span><span class="meta-val">: <?= htmlspecialchars($hdr['note'] ?: '-') ?></span></div>
            </div>
        </div>

        <table class="bppb-tbl">
            <thead>
                <tr>
                    <th style="width: 25px;">No</th>
                    <th style="width: 130px;">Kode Barang</th>
                    <th>Nama / Uraian Barang</th>
                    <th style="width: 45px;">Sat</th>
                    <th style="width: 65px;">Qty Minta</th>
                    <th style="width: 65px;">Qty Setuju</th>
                    <th style="width: 140px;">Ref Asal / Dok Pabean</th>
                    <th style="width: 130px;">Catatan</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($items)): ?>
                    <tr><td colspan="8" style="text-align: center; color: #999;">Tidak ada item barang</td></tr>
                <?php else: foreach ($items as $idx => $it): ?>
                    <tr>
                        <td style="text-align: center;"><?= $idx + 1 ?></td>
                        <td style="font-family: monospace; font-weight: bold;"><?= htmlspecialchars($it['kode_barang']) ?></td>
                        <td><?= htmlspecialchars($it['nama_barang']) ?></td>
                        <td style="text-align: center;"><?= htmlspecialchars($it['sat']) ?></td>
                        <td style="text-align: right; font-weight: bold;"><?= number_format((float)$it['qty_req'], 2, ',', '.') ?></td>
                        <td style="text-align: right;"><?= number_format((float)($it['qty_appr'] ?: $it['qty_req']), 2, ',', '.') ?></td>
                        <td style="font-size: 8.5px;">
                            <?php
                            $refDisplay = '-';
                            if (!empty($it['is_internal_produce']) && !empty($it['trace_material_json'])) {
                                $tj = json_decode($it['trace_material_json'], true);
                                if ($tj && !empty($tj['kode_barang'])) {
                                    $refDisplay = 'Hasil Produksi (Trace: ' . $tj['kode_barang'] . ' | BC ' . ($it['ref_bc'] ?: $tj['ref_bc']) . ' No. ' . ($it['ref_no_daftar'] ?: $tj['ref_no_daftar']) . ')';
                                }
                            } elseif (!empty($it['ref_no_daftar'])) {
                                $refDisplay = 'BC ' . ($it['ref_bc'] ?: '23') . ' No. ' . $it['ref_no_daftar'] . (!empty($it['ref_tgl_daftar']) ? ' Tgl ' . $it['ref_tgl_daftar'] : '') . ' Seri ' . ($it['ref_seri_barang'] ?: 1);
                            } elseif (!empty($it['ref_no_bukti'])) {
                                $refDisplay = $it['ref_no_bukti'];
                            }
                            echo htmlspecialchars($refDisplay);
                            ?>
                        </td>
                        <td><?= htmlspecialchars($it['note'] ?: '-') ?></td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>

        <div class="sig-grid">
            <div class="sig-box">
                <div class="sig-title">Diminta Oleh (Pemohon Plant Asal)</div>
                <div style="flex:1;"></div>
                <div class="sig-name">( <?= htmlspecialchars($hdr['pic'] ?: $hdr['created_by'] ?: '......................') ?> )</div>
            </div>
            <div class="sig-box">
                <div class="sig-title">Disetujui (Kepala Dept Plant Asal)</div>
                <div style="flex:1; display:flex; align-items:center; justify-content:center; color:#52c41a; font-weight:bold; font-size:10px;">
                    <?= $hdr['status'] === 'APPROVED' || $hdr['status'] === 'COMPLETED' ? '✓ APPROVED' : '' ?>
                </div>
                <div class="sig-name">( <?= htmlspecialchars($hdr['approved_by_1'] ?: '......................') ?> )</div>
            </div>
            <div class="sig-box">
                <div class="sig-title">Dikeluarkan Oleh (Gudang Plant Asal)</div>
                <div style="flex:1;"></div>
                <div class="sig-name">( ................................... )</div>
            </div>
            <div class="sig-box">
                <div class="sig-title">Diterima Oleh (Plant <?= htmlspecialchars($metaTujuan['title']) ?>)</div>
                <div style="flex:1;"></div>
                <div class="sig-name">( ................................... )</div>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Department Request — Permintaan Pengeluaran & Transfer Antar Plant</title>
    <!-- Fonts & Icons (Selaras ?tab=inv_material) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&family=Source+Sans+Pro:wght@300;400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <link rel="stylesheet" href="/assets/ant_grid.css?v=<?= @filemtime(__DIR__ . '/assets/ant_grid.css') ?: '1' ?>">
    <!-- SweetAlert2 & Grid/Excel -->
    <script src="/assets/sweetalert2.all.min.js"></script>
    <script src="/assets/sweetalert-theme.js"></script>
    <script src="/assets/xlsx.full.min.js"></script>
    <script src="/assets/ant_grid.js?v=<?= @filemtime(__DIR__ . '/assets/ant_grid.js') ?: '1' ?>"></script>

    <style>
        :root, html[data-theme='light'], body[data-theme='light'] {
            --bg-base: #f0f2f5;
            --bg-page: #f0f2f5;
            --bg-card: #ffffff;
            --text-main: #262626;
            --text-muted: #8c8c8c;
            --border-color: #e8e8e8;
            --border-input: #d9d9d9;
            --primary: #1890ff;
            --primary-hover: #40a9ff;
            --success: #52c41a;
            --warning: #faad14;
            --danger: #ff4d4f;
            --purple: #722ed1;
            --table-hover: #f0f7ff;
            --table-head-bg: #fafafa;
            --row-hover: #f0f7ff;
            color-scheme: light;
        }
        [data-theme='dark'], html[data-theme='dark'], body[data-theme='dark'] {
            --bg-base: #141414;
            --bg-page: #141414;
            --bg-card: #1f1f1f;
            --text-main: rgba(255, 255, 255, 0.85);
            --text-muted: rgba(255, 255, 255, 0.45);
            --border-color: #303030;
            --border-input: #434343;
            --primary: #177ddc;
            --primary-hover: #1890ff;
            --success: #49aa19;
            --warning: #d89614;
            --danger: #a61d24;
            --purple: #642ab5;
            --table-hover: #262638;
            --table-head-bg: #1d1d1d;
            --row-hover: #262638;
            color-scheme: dark !important;
        }
        [data-theme='dark'] select, [data-theme='dark'] input {
            background-color: var(--bg-card);
            color: var(--text-main);
            border-color: var(--border-color);
        }
        [data-theme='dark'] select option {
            background: #1f1f1f;
            color: #fff;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Poppins', 'Source Sans Pro', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background-color: var(--bg-base);
            color: var(--text-main);
            font-size: 10.5px;
            line-height: 1.45;
            padding: 6px 10px;
            -webkit-font-smoothing: antialiased;
        }

        /* CARD & HEADER ENTERPRISE (Mirip ?tab=inv_material) */
        .ant-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 3px;
            padding: 6px 10px;
            box-shadow: 0 1px 2px rgba(0,0,0,0.02);
        }
        .ant-card-head {
            min-height: 36px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-bottom: 1px solid var(--border-color);
            padding-bottom: 6px;
            margin-bottom: 8px;
            flex-wrap: wrap;
            gap: 6px;
        }
        .ant-card-title {
            font-size: 12px;
            font-weight: 600;
            color: var(--text-main);
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .ant-toolbar { display: flex; align-items: center; gap: 5px; flex-wrap: wrap; }

        /* BUTTONS */
        .ant-btn, .btn-action {
            font-family: inherit;
            font-size: 10px;
            height: 24px;
            padding: 0 9px;
            border-radius: 2px;
            border: 1px solid var(--border-input);
            background: var(--bg-card);
            color: var(--text-main);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-weight: 500;
            line-height: 1.4;
            transition: all .18s;
            text-decoration: none;
            white-space: nowrap;
        }
        .ant-btn:hover, .btn-action:hover { border-color: var(--primary); color: var(--primary); }
        .ant-btn-primary, .btn-primary { background: var(--primary); color: #fff; border-color: var(--primary); font-weight: 600; }
        .ant-btn-primary:hover, .btn-primary:hover { background: var(--primary-hover); border-color: var(--primary-hover); color: #fff; }
        .ant-btn-success, .btn-success { background: var(--success); color: #fff; border-color: var(--success); font-weight: 600; }
        .ant-btn-success:hover, .btn-success:hover { background: #389e0d; border-color: #389e0d; color: #fff; }
        .btn-default { background: var(--bg-card); border-color: var(--border-input); color: var(--text-main); }
        .btn-danger { background: var(--danger); color: #fff; border-color: var(--danger); }
        .btn-danger:hover { background: #cf1322; border-color: #cf1322; color: #fff; }
        .ant-btn-sm { height: 20px; padding: 0 6px; font-size: 9.5px; border-radius: 2px; }

        /* FILTER PANEL (Mirip ?tab=inv_material) */
        .filter-panel {
            background: var(--bg-base);
            border: 1px solid var(--border-color);
            border-radius: 3px;
            padding: 5px 8px;
            margin-bottom: 6px;
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
            font-size: 10px;
        }
        .filter-panel label {
            font-size: 9.5px;
            font-weight: 600;
            text-transform: uppercase;
            color: var(--text-muted);
            white-space: nowrap;
        }
        .form-control, .form-select-sm {
            font-family: inherit;
            font-size: 10px;
            height: 24px;
            padding: 1px 7px;
            border-radius: 2px;
            border: 1px solid var(--border-input);
            background: var(--bg-card);
            color: var(--text-main);
            outline: none;
        }
        .form-control:focus, .form-select-sm:focus { border-color: var(--primary); }

        /* KPI CARDS & DEPT FILTER BAR (Mirip ?tab=inv_material) */
        .kpi-container {
            display: flex;
            gap: 6px;
            margin-bottom: 6px;
            flex-wrap: wrap;
            align-items: center;
        }
        .kpi-chip {
            background: var(--bg-base);
            border: 1px solid var(--border-color);
            border-radius: 3px;
            padding: 3px 9px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
            transition: all 0.15s ease;
            user-select: none;
            white-space: nowrap;
        }
        .kpi-chip:hover { border-color: var(--primary); background: rgba(24,144,255,0.05); }
        .kpi-chip.active {
            border-color: var(--primary);
            background: #e6f7ff;
            box-shadow: 0 0 0 1px var(--primary);
        }
        [data-theme="dark"] .kpi-chip.active { background: rgba(23,125,220,0.22); }
        .kpi-label { font-size: 9.5px; font-weight: 600; color: var(--text-muted); text-transform: uppercase; }
        .kpi-val { font-size: 12px; font-weight: 700; color: var(--text-main); }
        .kpi-val.pending { color: #d46b08; }
        .kpi-val.approved { color: #096dd9; }
        .kpi-val.completed { color: #389e0d; }
        .kpi-val.rejected { color: #cf1322; }

        .kpi-dept-bar {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 5px;
            margin-bottom: 6px;
            padding: 4px 8px;
            background: var(--bg-base);
            border: 1px solid var(--border-color);
            border-radius: 3px;
        }
        .kpi-dept-label {
            font-size: 9.5px;
            font-weight: 700;
            color: var(--text-muted);
            text-transform: uppercase;
            margin-right: 2px;
            white-space: nowrap;
        }
        .dept-pill {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 2px 7px;
            border-radius: 3px;
            border: 1px solid var(--border-color);
            background: var(--bg-card);
            color: var(--text-main);
            font-size: 9.5px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.15s;
            user-select: none;
        }
        .dept-pill:hover { border-color: var(--primary); color: var(--primary); }
        .dept-pill.active {
            background: #1890ff;
            border-color: #1890ff;
            color: #fff !important;
        }
        .dept-pill.active i, .dept-pill.active span { color: #fff !important; }

        /* TABLE ENTERPRISE (?tab=inv_material .ant-table) */
        .table-responsive {
            max-height: calc(100vh - 210px);
            overflow: auto;
            border: 1px solid var(--border-color);
            border-radius: 3px;
            background: var(--bg-card);
        }
        .ant-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 10px;
            text-align: left;
        }
        .ant-table th {
            position: sticky;
            top: 0;
            background: var(--bg-base);
            color: var(--text-main);
            border-bottom: 1px solid var(--border-color);
            padding: 5px 7px;
            font-size: 9.5px;
            font-weight: 700;
            white-space: nowrap;
            z-index: 2;
        }
        .ant-table td {
            padding: 4px 7px;
            border-bottom: 1px solid var(--border-color);
            white-space: nowrap;
            vertical-align: middle;
        }
        .ant-table tbody tr:hover td { background-color: var(--table-hover); }
        .ant-badge {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            font-size: 9px;
            font-weight: 600;
            padding: 1px 6px;
            border-radius: 2px;
        }

        /* TABLE IN MODAL */
        table.custom-table { width: 100%; border-collapse: collapse; text-align: left; font-size: 10.5px; }
        table.custom-table th {
            background: var(--bg-base);
            color: var(--text-main);
            font-weight: 700;
            font-size: 10px;
            padding: 6px 8px;
            border-bottom: 1px solid var(--border-color);
            white-space: nowrap;
        }
        table.custom-table td {
            padding: 5px 8px;
            border-bottom: 1px solid var(--border-color);
            font-size: 10.5px;
            vertical-align: middle;
        }
        table.custom-table tbody tr:hover { background-color: var(--row-hover); }

        /* STATUS BADGES */
        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 1.5px 6px;
            border-radius: 3px;
            font-size: 9.5px;
            font-weight: 700;
            line-height: 14px;
        }
        .status-pending { background: #fff7e6; color: #d46b08; border: 1px solid #ffd591; }
        .status-approved { background: #e6f7ff; color: #096dd9; border: 1px solid #91d5ff; }
        .status-completed { background: #f6ffed; color: #389e0d; border: 1px solid #b7eb8f; }
        .status-rejected { background: #fff1f0; color: #cf1322; border: 1px solid #ffa39e; }
        .status-draft { background: #f5f5f5; color: #595959; border: 1px solid #d9d9d9; }

        /* SOURCE BADGES */
        .badge-source-pabean { background: #e6f7ff; color: #1890ff; border: 1px solid #91d5ff; padding: 1px 5px; border-radius: 3px; font-size: 9px; font-weight: 700; }
        .badge-source-issue { background: #fff7e6; color: #fa8c16; border: 1px solid #ffd591; padding: 1px 5px; border-radius: 3px; font-size: 9px; font-weight: 700; }
        .badge-source-material { background: #f6ffed; color: #52c41a; border: 1px solid #b7eb8f; padding: 1px 5px; border-radius: 3px; font-size: 9px; font-weight: 700; }
        .badge-source-produce { background: #ecfdf5; color: #059669; border: 1px solid #a7f3d0; padding: 1px 5px; border-radius: 3px; font-size: 9px; font-weight: 700; }
        .btn-trace-warning { background: #fffbe6; color: #d46b08; border: 1px solid #ffe58f; font-weight: 700; font-size: 9.5px; padding: 3px 7px; border-radius: 3px; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; }
        .btn-trace-warning:hover { background: #fff1b8; }
        .btn-link-trace { background: transparent; border: 1px solid var(--border-color); color: var(--text-main); font-size: 9.5px; padding: 1px 6px; border-radius: 3px; cursor: pointer; }
        .btn-link-trace:hover { background: var(--bg-card); color: var(--primary); border-color: var(--primary); }

        /* MODAL */
        .modal-overlay {
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.48);
            backdrop-filter: blur(2px);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 1000;
        }
        .swal2-container { z-index: 2000000 !important; }
        .modal-card {
            background: var(--bg-card);
            border-radius: 4px;
            border: 1px solid var(--border-color);
            width: 92%;
            max-width: 1120px;
            max-height: 92vh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            box-shadow: 0 8px 28px rgba(0,0,0,0.22);
        }
        .modal-card-fullscreen {
            width: 96vw !important;
            max-width: 96vw !important;
            height: 92vh !important;
            max-height: 94vh !important;
        }
        .modal-card-fullscreen.is-maximized {
            width: 99vw !important;
            max-width: 99vw !important;
            height: 98vh !important;
            max-height: 98vh !important;
        }

        /* KLAS CATEGORY CARDS */
        .klas-card-bar {
            display: flex;
            flex-wrap: wrap;
            gap: 5px;
            padding: 8px 14px;
            background: var(--bg-base);
            border-bottom: 1px solid var(--border-color);
        }
        .klas-card {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 4px 10px;
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 3px;
            cursor: pointer;
            font-size: 10.5px;
            font-weight: 600;
            color: var(--text-main);
            transition: all 0.15s ease-in-out;
            user-select: none;
        }
        .klas-card:hover { border-color: var(--primary); color: var(--primary); }
        .klas-card.active {
            background: #1890ff !important;
            border-color: #1890ff !important;
            color: #ffffff !important;
        }
        .klas-card-icon { font-size: 11px; color: var(--primary); }
        .klas-card.active .klas-card-icon, .klas-card.active .klas-card-icon i { color: #ffffff !important; }

        .modal-header {
            padding: 9px 14px;
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: var(--bg-card);
        }
        .modal-header h3 { margin: 0; font-size: 12.5px; font-weight: 700; }
        .modal-body { padding: 10px 14px; overflow-y: auto; flex: 1; }
        .modal-footer {
            padding: 7px 14px;
            border-top: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 6px;
            background: var(--bg-card);
        }

        /* FORM CONTROLS IN MODAL */
        .form-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .form-grid-3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 10px; }
        .form-grid-4 { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; }
        @media (max-width: 900px) { .form-grid-4, .form-grid-3 { grid-template-columns: 1fr 1fr; } }
        .form-group { margin-bottom: 8px; }
        .form-label { display: block; font-weight: 600; font-size: 10px; color: var(--text-muted); margin-bottom: 3px; text-transform: uppercase; }
        .modal-body .form-control { width: 100%; height: 28px; font-size: 11px; padding: 0 8px; }
        .modal-body textarea.form-control { height: auto; padding: 5px 8px; resize: vertical; }

        .dept-hint-box {
            background: rgba(24, 144, 255, 0.08);
            border: 1px solid rgba(24, 144, 255, 0.25);
            border-radius: 3px;
            padding: 5px 10px;
            font-size: 10.5px;
            color: var(--primary);
            margin-bottom: 10px;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .items-header-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-top: 10px;
            margin-bottom: 6px;
            padding-bottom: 5px;
            border-bottom: 1px solid var(--border-color);
        }
        /* ROUTE & PLANT BADGES */
        .route-banner {
            background: rgba(24, 144, 255, 0.05);
            border: 1px dashed rgba(24, 144, 255, 0.4);
            border-radius: 6px;
            padding: 8px 12px;
            margin-bottom: 12px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
        }
        .route-badge-box {
            display: flex;
            align-items: center;
            gap: 8px;
            font-weight: 700;
        }
        .route-plant-badge {
            padding: 3px 8px;
            border-radius: 4px;
            font-size: 11px;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .route-plant-badge.origin {
            background: #e6f7ff;
            color: #096dd9;
            border: 1px solid #91d5ff;
        }
        .route-plant-badge.destination {
            background: #f6ffed;
            color: #389e0d;
            border: 1px solid #b7eb8f;
        }
        .route-arrow {
            color: var(--primary);
            font-size: 13px;
        }
        .route-meta {
            font-size: 11px;
        }
        .badge-plant-pill {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            padding: 1px 6px;
            border-radius: 3px;
            font-size: 10px;
            font-weight: 700;
            font-family: monospace;
        }
        .plant-FRM-1 { background: #e6f7ff; color: #096dd9; border: 1px solid #91d5ff; }
        .plant-FRM-2 { background: #f6ffed; color: #389e0d; border: 1px solid #b7eb8f; }
        .plant-FRM-3 { background: #f9f0ff; color: #722ed1; border: 1px solid #d3adf7; }
        .plant-PDPLB { background: #fff7e6; color: #d46b08; border: 1px solid #ffd591; }
        .badge-h2h-link {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 10px;
            font-weight: 700;
            color: #096dd9;
            background: #e6f7ff;
            border: 1px solid #91d5ff;
            padding: 2px 6px;
            border-radius: 3px;
            text-decoration: none;
            font-family: monospace;
            cursor: pointer;
            transition: all 0.2s;
        }
        .badge-h2h-link:hover {
            background: #1890ff;
            color: #fff;
            border-color: #1890ff;
        }
    </style>
</head>
<body data-theme="<?= htmlspecialchars($theme) ?>">

<div class="ant-card">
    <!-- 1. HEADER & ENTERPRISE TOOLBAR (Mirip ?tab=inv_material) -->
    <div class="ant-card-head">
        <div class="ant-card-title">
            <i class="fa-solid fa-people-carry-box" style="color:var(--primary); font-size:14px;"></i>
            <span data-i18n="dr_title">Department Request (BPPB) — Request Transfer Plant</span>
            <span class="ant-badge" style="background:rgba(24,144,255,0.1); color:var(--primary); border:1px solid rgba(24,144,255,0.28); font-size:9px; font-weight:700;">
                <i class="fa-solid fa-industry"></i> <?= htmlspecialchars($sessionCmpId) ?>
            </span>
            <span class="ant-badge" style="background:#f6ffed; color:#389e0d; border:1px solid #b7eb8f; font-size:9px;">
                Target BC 2.7 (TPB)
            </span>
        </div>
        <div class="ant-toolbar">
            <span id="lblReqCountBadge" class="ant-badge" style="background:#e6f7ff; color:#096dd9; border:1px solid #91d5ff; padding:2px 8px; font-weight:600; font-size:9.5px;">
                <i class="fa-solid fa-list-ol"></i> <span id="lblReqCountDisplay">0 BPPB</span>
            </span>
            <button type="button" class="ant-btn ant-btn-primary" onclick="openCreateModal()">
                <i class="fa-solid fa-plus"></i> <span>Buat Request Transfer</span>
            </button>
            <button type="button" class="ant-btn ant-btn-success" onclick="exportReqExcel()">
                <i class="fa-solid fa-file-excel"></i> <span>Ekspor (.xlsx)</span>
            </button>
            <button type="button" class="ant-btn" onclick="loadList()">
                <i class="fa-solid fa-rotate"></i> <span data-i18n="btn_refresh">Refresh</span>
            </button>
        </div>
    </div>

    <!-- 2. KPI STATUS STRIP -->
    <div class="kpi-container">
        <div class="kpi-chip active" id="chipTotal" onclick="filterByStatus('ALL')">
            <span class="kpi-label">Total BPPB:</span>
            <span class="kpi-val" id="kpiTotal">0</span>
        </div>
        <div class="kpi-chip" id="chipPending" onclick="filterByStatus('PENDING')">
            <span class="kpi-label">Menunggu Approval:</span>
            <span class="kpi-val pending" id="kpiPending">0</span>
        </div>
        <div class="kpi-chip" id="chipApproved" onclick="filterByStatus('APPROVED')">
            <span class="kpi-label">Disetujui:</span>
            <span class="kpi-val approved" id="kpiApproved">0</span>
        </div>
        <div class="kpi-chip" id="chipH2h" onclick="filterByH2h('1')">
            <span class="kpi-label">Transfer BC 2.7 (H2H):</span>
            <span class="kpi-val completed" id="kpiH2h">0</span>
        </div>
        <div class="kpi-chip" id="chipCompleted" onclick="filterByStatus('COMPLETED')">
            <span class="kpi-label">Selesai:</span>
            <span class="kpi-val completed" id="kpiCompleted">0</span>
        </div>
        <div class="kpi-chip" id="chipDraft" onclick="filterByStatus('DRAFT')">
            <span class="kpi-label">Draft:</span>
            <span class="kpi-val" id="kpiDraft">0</span>
        </div>
        <div class="kpi-chip" id="chipRejected" onclick="filterByStatus('REJECTED')">
            <span class="kpi-label">Ditolak:</span>
            <span class="kpi-val rejected" id="kpiRejected">0</span>
        </div>
    </div>

    <!-- 2b. QUICK DEPARTMENT FILTER BAR (Mirip ?tab=inv_material) -->
    <div class="kpi-dept-bar" id="kpiDeptBar">
        <span class="kpi-dept-label"><i class="fa-solid fa-sitemap"></i> Dept Pemohon:</span>
        <span class="dept-pill active" data-dept="ALL" onclick="selectDeptPill('ALL')">Semua <span id="deptCnt_ALL">(0)</span></span>
        <span class="dept-pill" data-dept="Maintenance" onclick="selectDeptPill('Maintenance')"><i class="fa-solid fa-wrench" style="color:#d46b08;"></i> Maintenance <span id="deptCnt_Maintenance">(0)</span></span>
        <span class="dept-pill" data-dept="Moldshop" onclick="selectDeptPill('Moldshop')"><i class="fa-solid fa-cubes-stacked" style="color:#096dd9;"></i> Moldshop <span id="deptCnt_Moldshop">(0)</span></span>
        <span class="dept-pill" data-dept="Production" onclick="selectDeptPill('Production')"><i class="fa-solid fa-industry" style="color:#389e0d;"></i> Production <span id="deptCnt_Production">(0)</span></span>
        <span class="dept-pill" data-dept="GA/Secretary" onclick="selectDeptPill('GA/Secretary')"><i class="fa-solid fa-building-user" style="color:#722ed1;"></i> GA/Sec <span id="deptCnt_GA_Secretary">(0)</span></span>
        <span class="dept-pill" data-dept="IT" onclick="selectDeptPill('IT')"><i class="fa-solid fa-laptop-code" style="color:#08979c;"></i> IT <span id="deptCnt_IT">(0)</span></span>
        <span class="dept-pill" data-dept="HRD" onclick="selectDeptPill('HRD')"><i class="fa-solid fa-users" style="color:#c41d7f;"></i> HRD <span id="deptCnt_HRD">(0)</span></span>
        <span class="dept-pill" data-dept="Lean" onclick="selectDeptPill('Lean')"><i class="fa-solid fa-chart-line" style="color:#2f54eb;"></i> Lean <span id="deptCnt_Lean">(0)</span></span>
        <span class="dept-pill" data-dept="QA/QC/HSE" onclick="selectDeptPill('QA/QC/HSE')"><i class="fa-solid fa-shield-halved" style="color:#cf1322;"></i> QA/QC/HSE <span id="deptCnt_QA_QC_HSE">(0)</span></span>
        <span class="dept-pill" data-dept="LAB" onclick="selectDeptPill('LAB')"><i class="fa-solid fa-flask" style="color:#531dab;"></i> LAB <span id="deptCnt_LAB">(0)</span></span>
        <span class="dept-pill" data-dept="Dev" onclick="selectDeptPill('Dev')"><i class="fa-solid fa-compass-drafting" style="color:#1d39c4;"></i> Dev <span id="deptCnt_Dev">(0)</span></span>
        <span class="dept-pill" data-dept="Automation" onclick="selectDeptPill('Automation')"><i class="fa-solid fa-robot" style="color:#0958d9;"></i> Automation <span id="deptCnt_Automation">(0)</span></span>
        <span class="dept-pill" data-dept="Warehouse" onclick="selectDeptPill('Warehouse')"><i class="fa-solid fa-warehouse" style="color:#874d00;"></i> Warehouse <span id="deptCnt_Warehouse">(0)</span></span>
    </div>

    <!-- 3. FILTER PANEL (Mirip ?tab=inv_material) -->
    <div class="filter-panel">
        <div style="display:flex; align-items:center; gap:4px;">
            <label for="searchInput">Cari:</label>
            <input type="text" id="searchInput" class="form-control" style="width:180px;" placeholder="No. BPPB, AJU, Dept, WO, PIC..." onkeydown="if(event.key==='Enter') loadList()">
        </div>
        <div style="display:flex; align-items:center; gap:4px;">
            <label for="filterPlantAsal">Asal:</label>
            <select id="filterPlantAsal" class="form-select-sm" onchange="loadList()">
                <option value="ALL">Semua Plant Asal</option>
                <option value="FRM-1">framas 1 (FRM-1)</option>
                <option value="FRM-2">framas 2 (FRM-2)</option>
                <option value="FRM-3">framas 3 (FRM-3)</option>
                <option value="PDPLB">PDPLB</option>
            </select>
        </div>
        <div style="display:flex; align-items:center; gap:4px;">
            <label for="filterPlantTujuan">Tujuan:</label>
            <select id="filterPlantTujuan" class="form-select-sm" onchange="loadList()">
                <option value="ALL">Semua Plant Tujuan</option>
                <option value="FRM-1">framas 1 (FRM-1)</option>
                <option value="FRM-2">framas 2 (FRM-2)</option>
                <option value="FRM-3">framas 3 (FRM-3)</option>
                <option value="PDPLB">PDPLB</option>
            </select>
        </div>
        <div style="display:flex; align-items:center; gap:4px;">
            <label for="filterDept">Dept:</label>
            <select id="filterDept" class="form-select-sm" onchange="syncDeptPillFromSelect()">
                <option value="ALL">Semua Dept Pemohon</option>
                <option value="Maintenance">Maintenance (FI86)</option>
                <option value="Moldshop">Moldshop (FI85)</option>
                <option value="Production">Production (FI87)</option>
                <option value="GA/Secretary">GA / Secretary (FI88)</option>
                <option value="IT">IT (FI89)</option>
                <option value="HRD">HRD (FI90)</option>
                <option value="Lean">Lean (FI91)</option>
                <option value="QA/QC/HSE">QA/QC/HSE (FI92)</option>
                <option value="LAB">LAB (FI93)</option>
                <option value="Dev">Dev (FI94)</option>
                <option value="Automation">Automation (FI96)</option>
                <option value="Warehouse">Warehouse / Gudang</option>
            </select>
        </div>
        <div style="display:flex; align-items:center; gap:4px;">
            <label for="filterStatus">Status:</label>
            <select id="filterStatus" class="form-select-sm" onchange="loadList()">
                <option value="ALL">Semua Status</option>
                <option value="PENDING">Menunggu Approval</option>
                <option value="APPROVED">Disetujui</option>
                <option value="COMPLETED">Selesai</option>
                <option value="DRAFT">Draft</option>
                <option value="REJECTED">Ditolak</option>
            </select>
        </div>
        <div style="display:flex; align-items:center; gap:4px;">
            <label for="filterH2h">H2H:</label>
            <select id="filterH2h" class="form-select-sm" onchange="loadList()">
                <option value="ALL">Semua H2H</option>
                <option value="1">Sudah BC 2.7</option>
                <option value="0">Belum Transfer</option>
            </select>
        </div>
        <div style="display:flex; align-items:center; gap:4px;">
            <label for="filterLimit">Baris:</label>
            <select id="filterLimit" class="form-select-sm" onchange="loadList()" style="width:74px;">
                <option value="250" selected>250</option>
                <option value="500">500</option>
                <option value="1000">1.000</option>
                <option value="2000">Semua</option>
            </select>
        </div>
        <div style="display:flex; align-items:center; gap:4px; margin-left:auto;">
            <button type="button" class="ant-btn ant-btn-primary" onclick="loadList()">
                <i class="fa-solid fa-magnifying-glass"></i> Filter
            </button>
            <button type="button" class="ant-btn" onclick="resetFilters()" title="Reset semua filter">
                <i class="fa-solid fa-filter-circle-xmark"></i> Reset
            </button>
        </div>
    </div>

    <!-- 4. TABLE ENTERPRISE (Mirip ?tab=inv_material) -->
    <div class="table-responsive">
        <table class="ant-table" id="reqTable">
            <thead>
                <tr>
                    <th style="width:32px; text-align:center;">#</th>
                    <th style="width:185px;">No. BPPB / Transfer</th>
                    <th style="width:86px;">Tanggal</th>
                    <th style="width:155px;">Rute Antar Plant</th>
                    <th style="width:160px;">Departemen (Pemohon ➔ Tujuan)</th>
                    <th style="width:105px;">Kategori Barang</th>
                    <th style="width:110px;">No. WO / Mesin</th>
                    <th style="width:52px; text-align:center;">Items</th>
                    <th style="width:76px; text-align:right;">Total Qty</th>
                    <th style="width:130px; text-align:center;">Status & H2H</th>
                    <th>Catatan & Audit</th>
                    <th style="width:158px; text-align:center;">Aksi</th>
                </tr>
            </thead>
            <tbody id="reqTbody">
                <tr><td colspan="12" style="text-align:center; padding: 24px; color: var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memuat data permintaan...</td></tr>
            </tbody>
        </table>
    </div>
</div>

    <!-- 5. MODAL FORM: CREATE / EDIT DEPARTMENT REQUEST -->
    <div class="modal-overlay" id="modalReqForm">
        <div class="modal-card" style="width: 96vw; max-width: 1240px; height: 92vh;">
            <div class="modal-header">
                <h3 id="formTitle"><i class="fa-solid fa-file-pen" style="color:var(--primary); margin-right:6px;"></i> Form Request Transfer Plant & Pengeluaran Barang (BPPB)</h3>
                <button type="button" class="ant-btn" style="border:none; font-size:13px;" onclick="closeModal('modalReqForm')">✕</button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="fId" value="">
                <input type="hidden" id="fCmpId" value="<?= htmlspecialchars($sessionCmpId) ?>">

                <!-- Row 1: Rute Plant + Opsi Departemen -->
                <div class="form-grid-4">
                    <div class="form-group">
                        <label class="form-label">Plant Pengirim (Asal) <span style="color:red;">*</span> <?= !$isFramasMultiPlant ? '<i class="fa-solid fa-lock" style="font-size:10px; color:var(--text-muted); margin-left:3px;" title="Terkunci sesuai plant aktif"></i>' : '' ?></label>
                        <select id="fPlantAsal" class="form-control" onchange="onPlantAsalChange()" <?= !$isFramasMultiPlant ? 'disabled style="background-color: var(--bg-base); cursor: not-allowed; font-weight:600; opacity:0.95;"' : 'style="font-weight:600;"' ?>>
                            <option value="FRM-1" <?= ($sessionCmpId === 'FRM-1') ? 'selected' : '' ?>>framas 1 (FRM-1)</option>
                            <option value="FRM-2" <?= ($sessionCmpId === 'FRM-2') ? 'selected' : '' ?>>framas 2 (FRM-2)</option>
                            <option value="FRM-3" <?= ($sessionCmpId === 'FRM-3') ? 'selected' : '' ?>>framas 3 (FRM-3)</option>
                            <option value="PDPLB" <?= ($sessionCmpId === 'PDPLB') ? 'selected' : '' ?>>PDPLB</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Plant Penerima (Tujuan) <span style="color:red;">*</span></label>
                        <select id="fPlantTujuan" class="form-control" onchange="updateRoutePreview()" style="font-weight:600;">
                            <option value="FRM-1">framas 1 (FRM-1)</option>
                            <option value="FRM-2" selected>framas 2 (FRM-2)</option>
                            <option value="FRM-3">framas 3 (FRM-3)</option>
                            <option value="PDPLB">PDPLB</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Departemen Pemohon <span style="color:red;">*</span></label>
                        <select id="fDeptPemohon" class="form-control" onchange="onDeptFormChange(this.value)" style="font-weight:600;">
                            <option value="Maintenance">Maintenance (FI86)</option>
                            <option value="Moldshop">Moldshop (FI85)</option>
                            <option value="Production">Production / Produksi (FI87)</option>
                            <option value="GA/Secretary">GA / Secretary (FI88)</option>
                            <option value="IT">IT (FI89)</option>
                            <option value="HRD">HRD (FI90)</option>
                            <option value="Lean">Lean (FI91)</option>
                            <option value="QA/QC/HSE">QA / QC / HSE (FI92)</option>
                            <option value="LAB">LAB (FI93)</option>
                            <option value="Dev">Dev (FI94)</option>
                            <option value="Automation">Automation (FI96)</option>
                            <option value="Warehouse">Warehouse / Gudang</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Departemen Penerima / Tujuan</label>
                        <select id="fDeptTujuan" class="form-control" style="font-weight:600;">
                            <option value="Warehouse">Warehouse / Gudang</option>
                            <option value="Maintenance">Maintenance (FI86)</option>
                            <option value="Moldshop">Moldshop (FI85)</option>
                            <option value="Production">Production / Produksi (FI87)</option>
                            <option value="GA/Secretary">GA / Secretary (FI88)</option>
                            <option value="IT">IT (FI89)</option>
                            <option value="HRD">HRD (FI90)</option>
                            <option value="Lean">Lean (FI91)</option>
                            <option value="QA/QC/HSE">QA / QC / HSE (FI92)</option>
                            <option value="LAB">LAB (FI93)</option>
                            <option value="Dev">Dev (FI94)</option>
                            <option value="Automation">Automation (FI96)</option>
                        </select>
                    </div>
                </div>

                <!-- Row 2: Nomor Transaksi Auto + Tanggal + PIC -->
                <div class="form-grid-4">
                    <div class="form-group">
                        <label class="form-label" style="display:flex; align-items:center; justify-content:space-between;">
                            <span>No. Transaksi Transfer <span style="color:red;">*</span></span>
                            <span id="reqNoModeBadge" style="font-size:9px; color:#096dd9; font-weight:700; text-transform:none;">Format: DEPT-YYYY-MM-DD-SEQ</span>
                        </label>
                        <div style="display:flex; align-items:center; gap:4px;">
                            <input type="text" id="fReqNo" class="form-control" style="font-family:monospace; font-weight:700; color:#096dd9;" placeholder="MAINTENANCE-<?= date('Y-m-d') ?>-001" oninput="markReqNoManual()">
                            <button type="button" class="ant-btn" onclick="forceAutoReqNo()" title="Generate ulang nomor otomatis berdasarkan Departemen & Tanggal" style="height:28px; padding:0 8px; flex-shrink:0;">
                                <i class="fa-solid fa-wand-magic-sparkles" style="color:var(--primary);"></i> Auto
                            </button>
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Tanggal Transaksi / Request <span style="color:red;">*</span></label>
                        <input type="date" id="fReqDate" class="form-control" value="<?= date('Y-m-d') ?>" onchange="refreshAutoReqNoIfAuto()">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Target Tanggal Dibutuhkan</label>
                        <input type="date" id="fNeedDate" class="form-control" value="<?= date('Y-m-d') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">PIC Pemohon</label>
                        <input type="text" id="fPic" class="form-control" value="<?= htmlspecialchars($currentUser) ?>" placeholder="Nama PIC pemohon...">
                    </div>
                </div>

                <div class="route-banner" id="routeBanner">
                    <div class="route-badge-box">
                        <span class="route-plant-badge origin" id="badgeOriginPlant"><i class="fa-solid fa-industry"></i> Asal: <strong>framas 1</strong></span>
                        <i class="fa-solid fa-arrow-right-long route-arrow"></i>
                        <span class="route-plant-badge destination" id="badgeDestPlant"><i class="fa-solid fa-location-dot"></i> Tujuan: <strong>framas 2</strong></span>
                        <span class="ant-badge" id="badgeRouteDept" style="background:#f9f0ff; color:#531dab; border:1px solid #d3adf7; font-size:10px; padding:2px 8px;">
                            <i class="fa-solid fa-building-user"></i> Maintenance ➔ Warehouse
                        </span>
                    </div>
                    <div class="route-meta">
                        <strong>Perpindahan Barang Antar Plant Framas Indonesia</strong>
                        <span style="color:var(--text-muted); font-size:10.5px;"> • Target Dokumen Pabean: <strong>BC 2.7 (TPB Antar Kawasan Berikat / PLB)</strong></span>
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">No. WO / Mesin Ref / Alasan Pengeluaran</label>
                        <input type="text" id="fWoNo" class="form-control" placeholder="Contoh: Mesin Line 03, Mold M-201, Perbaikan Hidrolik...">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Catatan / Keterangan Keperluan</label>
                        <input type="text" id="fNote" class="form-control" placeholder="Tuliskan keterangan detail keperluan transfer antar plant...">
                    </div>
                </div>

                <!-- ITEMS SECTION -->
                <div class="items-header-bar">
                    <div style="font-weight: 700; font-size: 11.5px; display:flex; align-items:center; gap:6px;">
                        <span>📦 Daftar Barang yang Akan Ditransfer</span>
                        <span id="itemCountBadge" class="status-badge status-approved">0 Item</span>
                    </div>
                    <div style="display:flex; gap:6px;">
                        <button type="button" class="ant-btn ant-btn-primary" onclick="openItemPickerModal()" style="font-weight:700;">
                            <i class="fa-solid fa-magnifying-glass-plus"></i> <span>+ Pilih Barang dari Master / IT Inventory</span>
                        </button>
                    </div>
                </div>

                <div style="margin-bottom: 8px; font-size: 10.5px; color: var(--text-muted); background: rgba(0,0,0,0.02); border: 1px dashed var(--border-color); padding: 6px 10px; border-radius: 3px; display:flex; align-items:center; gap:8px;">
                    <i class="fa-solid fa-circle-info" style="color:var(--primary); font-size:13px;"></i> 
                    <span>Barang diambil dari <strong>Master Material / IT Inventory</strong> (termasuk pilih langsung lewat klik kanan dari <strong>Master Barang</strong>). Dokumen pabean asal (Eks BC) terisi otomatis jika histori BC tersedia. Barang tanpa histori BC tetap dapat disimpan sebagai <strong>Draft / Permintaan</strong> dan dilengkapi sebelum pembuatan <strong>BC 2.7 (H2H)</strong>.</span>
                </div>

                <table class="custom-table" style="border: 1px solid var(--border-color); border-radius: 3px;">
                    <thead>
                        <tr>
                            <th style="width:25px; text-align:center;">#</th>
                            <th style="width:105px;">Sumber & Klas</th>
                            <th style="width:130px;">Kode Barang</th>
                            <th>Nama / Uraian Barang</th>
                            <th style="width:60px; text-align:center;">Satuan</th>
                            <th style="width:75px; text-align:right;">Qty Minta</th>
                            <th style="width:235px;">Dokumen Pabean Asal (Eks BC)</th>
                            <th style="width:115px;">Catatan Item</th>
                            <th style="width:35px; text-align:center;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="fItemsTbody">
                        <!-- Dynamic Item Rows -->
                    </tbody>
                </table>
            </div>
            <div class="modal-footer">
                <button type="button" class="ant-btn" onclick="closeModal('modalReqForm')">Batal</button>
                <button type="button" class="ant-btn" onclick="submitRequest('DRAFT')">
                    <i class="fa-solid fa-floppy-disk"></i> <span>Simpan Draft</span>
                </button>
                <button type="button" class="ant-btn ant-btn-primary" onclick="submitRequest('PENDING')">
                    <i class="fa-solid fa-paper-plane"></i> <span>Kirim Permintaan (Submit)</span>
                </button>
            </div>
        </div>
    </div>

    <!-- 6. MODAL ITEM PICKER (PENCARIAN CERDAS DARI PABEAN & MASTER MATERIAL) -->
    <div class="modal-overlay" id="modalItemPicker" style="z-index: 1100;">
        <div class="modal-card modal-card-fullscreen" id="modalItemPickerCard">
            <div class="modal-header">
                <h3><i class="fa-solid fa-boxes-stacked" style="color:var(--primary); margin-right:6px;"></i> Pilih Barang dari IT Inventory / Master Material</h3>
                <div style="display:flex; align-items:center; gap:6px;">
                    <button type="button" class="btn-action btn-default" style="border:none; padding:4px 8px;" title="Perbesar / Perkecil Ukuran Jendela" onclick="togglePickerFullscreen()">
                        <i class="fa-solid fa-up-right-and-down-left-from-center" id="iconFullscreen"></i>
                    </button>
                    <button type="button" class="btn-action btn-default" style="border:none; font-size:14px;" onclick="closeModal('modalItemPicker')">✕</button>
                </div>
            </div>
            <div style="padding: 10px 16px; border-bottom: 1px solid var(--border-color); background: var(--bg-card); display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                <div class="search-box" style="flex:2; min-width:240px;">
                    <input type="text" id="pickerSearch" placeholder="Ketik Kode Barang, Uraian, Part No, Supplier..." oninput="debouncePickerSearch()">
                    <i class="fa-solid fa-magnifying-glass"></i>
                </div>
                <div>
                    <select id="pickerSource" class="form-select-sm" onchange="runPickerSearch()">
                        <option value="bc_1ab2">Dokumen Pabean Masuk / IT Inventory</option>
                        <option value="bc_material">Master Material Framas</option>
                        <option value="all">Semua Sumber Data</option>
                    </select>
                </div>
                <input type="hidden" id="pickerKlas" value="ALL">
            </div>

            <!-- KLAS CATEGORY CARDS STRIP -->
            <div class="klas-card-bar" id="klasCardGrid">
                <div class="klas-card active" data-klas="ALL" onclick="selectKlasCard('ALL', this)">
                    <span class="klas-card-icon"><i class="fa-solid fa-layer-group"></i></span>
                    <span>Semua Kategori</span>
                </div>
                <div class="klas-card" data-klas="Raw Materials" onclick="selectKlasCard('Raw Materials', this)">
                    <span class="klas-card-icon"><i class="fa-solid fa-cubes-stacked"></i></span>
                    <span>Raw Materials (Bahan Baku)</span>
                </div>
                <div class="klas-card" data-klas="Sparepart" onclick="selectKlasCard('Sparepart', this)">
                    <span class="klas-card-icon"><i class="fa-solid fa-gears"></i></span>
                    <span>Sparepart (Suku Cadang)</span>
                </div>
                <div class="klas-card" data-klas="Mold" onclick="selectKlasCard('Mold', this)">
                    <span class="klas-card-icon"><i class="fa-solid fa-shapes"></i></span>
                    <span>Mold (Cetakan)</span>
                </div>
                <div class="klas-card" data-klas="Tools" onclick="selectKlasCard('Tools', this)">
                    <span class="klas-card-icon"><i class="fa-solid fa-wrench"></i></span>
                    <span>Tools / Tooling</span>
                </div>
                <div class="klas-card" data-klas="Machine" onclick="selectKlasCard('Machine', this)">
                    <span class="klas-card-icon"><i class="fa-solid fa-industry"></i></span>
                    <span>Mesin (Machine)</span>
                </div>
                <div class="klas-card" data-klas="Finished Goods" onclick="selectKlasCard('Finished Goods', this)">
                    <span class="klas-card-icon"><i class="fa-solid fa-box-open"></i></span>
                    <span>Finished Goods (Barang Jadi)</span>
                </div>
                <div class="klas-card" data-klas="Work In Progress" onclick="selectKlasCard('Work In Progress', this)">
                    <span class="klas-card-icon"><i class="fa-solid fa-arrows-spin"></i></span>
                    <span>Work In Progress (WIP)</span>
                </div>
                <div class="klas-card" data-klas="Factory Equipment" onclick="selectKlasCard('Factory Equipment', this)">
                    <span class="klas-card-icon"><i class="fa-solid fa-toolbox"></i></span>
                    <span>Factory Equipment</span>
                </div>
                <div class="klas-card" data-klas="Wastes" onclick="selectKlasCard('Wastes', this)">
                    <span class="klas-card-icon"><i class="fa-solid fa-recycle"></i></span>
                    <span>Wastes / Scrap</span>
                </div>
            </div>

            <div class="modal-body" style="padding: 0; overflow-y: auto;">
                <table class="custom-table" id="pickerTable">
                    <thead>
                        <tr>
                            <th style="width: 85px;">Sumber</th>
                            <th style="width: 150px;">Kode Barang</th>
                            <th>Uraian Barang</th>
                            <th style="width: 120px;">Kategori</th>
                            <th style="width: 60px; text-align:center;">Sat</th>
                            <th style="width: 250px;">Dokumen Pabean Masuk (Eks BC)</th>
                            <th style="width: 85px; text-align:center;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="pickerTbody">
                        <tr><td colspan="7" style="text-align:center; padding:30px; color:var(--text-muted);">Ketik kata kunci atau klik salah satu kartu kategori untuk mencari barang...</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-action btn-default" onclick="closeModal('modalItemPicker')">Tutup</button>
            </div>
        </div>
    </div>

    <!-- 7. MODAL TRACE BAHAN BAKU / EKS BC (KHUSUS FINISH GOODS, MOLD, REGRIND, HASIL PRODUKSI) -->
    <div class="modal-overlay" id="modalTraceMaterial" style="z-index: 1200;">
        <div class="modal-card" style="max-width: 950px; height: 82vh;">
            <div class="modal-header" style="background: linear-gradient(135deg, #059669 0%, #047857 100%); color:#fff;">
                <h3 style="color:#fff;"><i class="fa-solid fa-code-branch" style="margin-right:6px;"></i> Tracing Dokumen Pabean Bahan Baku Asal (Eks BC)</h3>
                <button type="button" class="btn-action btn-default" style="border:none; color:#fff; background:rgba(255,255,255,0.2);" onclick="closeModal('modalTraceMaterial')">✕</button>
            </div>
            <div style="padding: 10px 16px; background: #f0fdf4; border-bottom: 1px solid #bbf7d0;">
                <div style="font-size:12px; color:#166534; font-weight:700;">
                    Barang yang Dikeluarkan: <span id="traceItemInfo" style="color:#047857;">-</span>
                </div>
                <div style="font-size:11px; color:#15803d; margin-top:2px;">
                    Barang hasil produksi (Finish Goods / Mold buatan sendiri / Raw Material regrind) <strong>wajib menautkan Dokumen Pabean Asal (Eks BC)</strong> dari IT Inventory agar sheet Bahan Baku BC 2.7 terisi otomatis dan valid.
                </div>
            </div>
            <div style="padding: 10px 16px; border-bottom: 1px solid var(--border-color); background: var(--bg-card); display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                <div class="search-box" style="flex:2;">
                    <input type="text" id="traceSearch" placeholder="Ketik Kode Bahan Baku, Uraian, No. Aju, No. Daftar BC..." oninput="debounceTraceSearch()">
                    <i class="fa-solid fa-magnifying-glass"></i>
                </div>
                <div>
                    <select id="traceKlas" class="form-select-sm" onchange="runTraceSearch()">
                        <option value="Raw Materials">Raw Materials (Bahan Baku)</option>
                        <option value="Sparepart">Sparepart (Suku Cadang)</option>
                        <option value="Tools">Tools / Tooling</option>
                        <option value="ALL">Semua Kategori IT Inventory</option>
                    </select>
                </div>
            </div>
            <div class="modal-body" style="padding: 0;">
                <table class="custom-table" id="traceTable">
                    <thead>
                        <tr>
                            <th style="width: 130px;">Kode Bahan</th>
                            <th>Uraian Bahan Baku</th>
                            <th style="width: 90px;">Kategori</th>
                            <th style="width: 50px; text-align:center;">Sat</th>
                            <th style="width: 200px;">Dokumen Pabean Asal (Eks BC)</th>
                            <th style="width: 90px; text-align:right;">Saldo Masuk</th>
                            <th style="width: 90px; text-align:center;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="traceTbody">
                        <tr><td colspan="7" style="text-align:center; padding:30px; color:var(--text-muted);">Memuat daftar bahan baku IT Inventory...</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-action btn-default" onclick="closeModal('modalTraceMaterial')">Batal</button>
            </div>
        </div>
    </div>

    <!-- JAVASCRIPT LOGIC -->
    <script>
        let currentStatusFilter = 'ALL';
        let reqDataList = [];
        let searchTimer = null;

        let isReqNoAutoMode = true;
        let isApplyingTransferPrefill = false;

        const DEPT_META_STYLE = {
            'Moldshop':     { color: '#096dd9', bg: '#e6f7ff', border: '#91d5ff', icon: 'fa-cubes-stacked' },
            'Maintenance':  { color: '#d46b08', bg: '#fff7e6', border: '#ffd591', icon: 'fa-wrench' },
            'Production':   { color: '#389e0d', bg: '#f6ffed', border: '#b7eb8f', icon: 'fa-industry' },
            'Produksi':     { color: '#389e0d', bg: '#f6ffed', border: '#b7eb8f', icon: 'fa-industry' },
            'GA/Secretary': { color: '#722ed1', bg: '#f9f0ff', border: '#d3adf7', icon: 'fa-building-user' },
            'IT':           { color: '#08979c', bg: '#e6fffb', border: '#87e8de', icon: 'fa-laptop-code' },
            'HRD':          { color: '#c41d7f', bg: '#fff0f6', border: '#ffadd2', icon: 'fa-users' },
            'Lean':         { color: '#2f54eb', bg: '#f0f5ff', border: '#adc6ff', icon: 'fa-chart-line' },
            'QA/QC/HSE':    { color: '#cf1322', bg: '#fff1f0', border: '#ffa39e', icon: 'fa-shield-halved' },
            'LAB':          { color: '#531dab', bg: '#f9f0ff', border: '#d3adf7', icon: 'fa-flask' },
            'Dev':          { color: '#1d39c4', bg: '#f0f5ff', border: '#adc6ff', icon: 'fa-compass-drafting' },
            'Automation':   { color: '#0958d9', bg: '#e6f4ff', border: '#91caff', icon: 'fa-robot' },
            'Warehouse':    { color: '#874d00', bg: '#fffbe6', border: '#ffe58f', icon: 'fa-warehouse' }
        };

        function renderDeptBadge(dept) {
            const d = (dept || '').trim();
            if (!d) return '<span style="color:var(--text-muted);">-</span>';
            const m = DEPT_META_STYLE[d] || { color: '#475569', bg: '#f1f5f9', border: '#cbd5e1', icon: 'fa-sitemap' };
            return `<span class="ant-badge" style="color:${m.color}; background:${m.bg}; border:1px solid ${m.border}; font-size:9.5px; font-weight:600; padding:1px 6px;"><i class="fa-solid ${m.icon}"></i> ${escapeHtml(d)}</span>`;
        }

        function ensureSelectOption(selEl, val) {
            if (!selEl || !val) return;
            const exists = Array.from(selEl.options).some(o => o.value === val);
            if (!exists) {
                const opt = document.createElement('option');
                opt.value = val;
                opt.textContent = val;
                selEl.appendChild(opt);
            }
            selEl.value = val;
        }

        function selectDeptPill(dept) {
            const sel = document.getElementById('filterDept');
            if (sel) sel.value = dept || 'ALL';
            document.querySelectorAll('#kpiDeptBar .dept-pill').forEach(el => {
                el.classList.toggle('active', (el.getAttribute('data-dept') || 'ALL') === (dept || 'ALL'));
            });
            loadList();
        }

        function syncDeptPillFromSelect() {
            const sel = document.getElementById('filterDept');
            const dept = sel ? sel.value : 'ALL';
            document.querySelectorAll('#kpiDeptBar .dept-pill').forEach(el => {
                el.classList.toggle('active', (el.getAttribute('data-dept') || 'ALL') === dept);
            });
            loadList();
        }

        function renderDeptCounts(deptCounts) {
            const mapIds = {
                'ALL': 'deptCnt_ALL',
                'Maintenance': 'deptCnt_Maintenance',
                'Moldshop': 'deptCnt_Moldshop',
                'Production': 'deptCnt_Production',
                'GA/Secretary': 'deptCnt_GA_Secretary',
                'IT': 'deptCnt_IT',
                'HRD': 'deptCnt_HRD',
                'Lean': 'deptCnt_Lean',
                'QA/QC/HSE': 'deptCnt_QA_QC_HSE',
                'LAB': 'deptCnt_LAB',
                'Dev': 'deptCnt_Dev',
                'Automation': 'deptCnt_Automation',
                'Warehouse': 'deptCnt_Warehouse'
            };
            const dc = deptCounts || {};
            Object.entries(mapIds).forEach(([k, id]) => {
                const el = document.getElementById(id);
                if (!el) return;
                let cnt = Number(dc[k] || 0);
                if (k === 'Production') cnt += Number(dc['Produksi'] || 0);
                el.textContent = `(${cnt.toLocaleString('id-ID')})`;
            });
        }

        function resetFilters() {
            document.getElementById('searchInput').value = '';
            document.getElementById('filterPlantAsal').value = 'ALL';
            document.getElementById('filterPlantTujuan').value = 'ALL';
            document.getElementById('filterDept').value = 'ALL';
            document.getElementById('filterStatus').value = 'ALL';
            document.getElementById('filterH2h').value = 'ALL';
            const limEl = document.getElementById('filterLimit');
            if (limEl) limEl.value = '250';
            document.querySelectorAll('.kpi-chip').forEach(c => c.classList.remove('active'));
            document.getElementById('chipTotal').classList.add('active');
            document.querySelectorAll('#kpiDeptBar .dept-pill').forEach(el => {
                el.classList.toggle('active', el.getAttribute('data-dept') === 'ALL');
            });
            loadList();
        }

        // Inisialisasi
        window.addEventListener('DOMContentLoaded', () => {
            loadList();
            onDeptChange(document.getElementById('fDeptPemohon').value);
            updateRoutePreview();
            setTimeout(checkPendingTransferPrefill, 150);
        });
        window.addEventListener('focus', () => {
            checkPendingTransferPrefill();
        });
        window.addEventListener('storage', (e) => {
            if (e && e.key === 'bppb_transfer_prefill_v1') checkPendingTransferPrefill();
        });

        function filterByStatus(st) {
            currentStatusFilter = st;
            document.querySelectorAll('.kpi-chip').forEach(c => c.classList.remove('active'));
            if (st === 'ALL') document.getElementById('chipTotal').classList.add('active');
            else if (st === 'PENDING') document.getElementById('chipPending').classList.add('active');
            else if (st === 'APPROVED') document.getElementById('chipApproved').classList.add('active');
            else if (st === 'COMPLETED') document.getElementById('chipCompleted').classList.add('active');
            else if (st === 'DRAFT') document.getElementById('chipDraft').classList.add('active');
            else if (st === 'REJECTED') document.getElementById('chipRejected').classList.add('active');

            document.getElementById('filterStatus').value = st;
            loadList();
        }

        function filterByH2h(val = '1') {
            document.querySelectorAll('.kpi-chip').forEach(c => c.classList.remove('active'));
            document.getElementById('chipH2h').classList.add('active');
            document.getElementById('filterH2h').value = val;
            loadList();
        }

        function renderPlantBadge(code) {
            code = (code || 'FRM-1').toUpperCase();
            let name = code;
            if (code === 'FRM-1') name = 'FRAMAS 1';
            else if (code === 'FRM-2') name = 'FRAMAS 2';
            else if (code === 'FRM-3') name = 'FRAMAS 3';
            else if (code === 'PDPLB') name = 'PDPLB';
            return `<span class="badge-plant-pill plant-${code}" title="${code}">${name}</span>`;
        }

        async function loadList() {
            const tbody = document.getElementById('reqTbody');
            tbody.innerHTML = `<tr><td colspan="12" style="text-align:center; padding: 24px; color: var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memuat data...</td></tr>`;

            const q           = encodeURIComponent(document.getElementById('searchInput').value.trim());
            const plantAsal   = encodeURIComponent(document.getElementById('filterPlantAsal').value);
            const plantTujuan = encodeURIComponent(document.getElementById('filterPlantTujuan').value);
            const h2h         = encodeURIComponent(document.getElementById('filterH2h').value);
            const dept        = encodeURIComponent(document.getElementById('filterDept').value);
            const st          = encodeURIComponent(document.getElementById('filterStatus').value);
            const limitEl     = document.getElementById('filterLimit');
            const limit       = encodeURIComponent(limitEl ? limitEl.value : '250');

            try {
                const res = await fetch(`department_request.php?action=list&q=${q}&plant_asal=${plantAsal}&plant_tujuan=${plantTujuan}&h2h=${h2h}&dept=${dept}&status=${st}&limit=${limit}&_t=${Date.now()}`);
                const json = await res.json();
                if (json.status !== 'OK') throw new Error(json.message || 'Gagal memuat data.');

                // Update KPI values
                if (json.kpi) {
                    document.getElementById('kpiTotal').innerText = Number(json.kpi.cnt_total || 0).toLocaleString('id-ID');
                    document.getElementById('kpiPending').innerText = Number(json.kpi.cnt_pending || 0).toLocaleString('id-ID');
                    document.getElementById('kpiApproved').innerText = Number(json.kpi.cnt_approved || 0).toLocaleString('id-ID');
                    document.getElementById('kpiH2h').innerText = Number(json.kpi.cnt_h2h || 0).toLocaleString('id-ID');
                    document.getElementById('kpiCompleted').innerText = Number(json.kpi.cnt_completed || 0).toLocaleString('id-ID');
                    document.getElementById('kpiDraft').innerText = Number(json.kpi.cnt_draft || 0).toLocaleString('id-ID');
                    document.getElementById('kpiRejected').innerText = Number(json.kpi.cnt_rejected || 0).toLocaleString('id-ID');
                }
                if (json.dept_counts) renderDeptCounts(json.dept_counts);

                reqDataList = json.data || [];
                const cntDisp = document.getElementById('lblReqCountDisplay');
                if (cntDisp) cntDisp.textContent = `${reqDataList.length.toLocaleString('id-ID')} BPPB`;

                renderTable();
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="12" style="text-align:center; padding: 20px; color: var(--danger);"><i class="fa-solid fa-triangle-exclamation"></i> Terjadi kesalahan: ${escapeHtml(err.message)}</td></tr>`;
            }
        }
        window.loadData = loadList;

        function exportReqExcel() {
            if (window.reqGrid && typeof window.reqGrid.exportExcel === 'function') {
                window.reqGrid.exportExcel();
            } else {
                Swal.fire('Informasi', 'Tabel belum siap untuk diekspor.', 'info');
            }
        }

        function renderTable() {
            const tbody = document.getElementById('reqTbody');
            if (reqDataList.length === 0) {
                tbody.innerHTML = `<tr><td colspan="12" style="text-align:center; padding: 30px; color: var(--text-muted);"><i class="fa-regular fa-folder-open" style="font-size:24px; opacity:0.4; display:block; margin-bottom:8px;"></i>Belum ada data permintaan BPPB yang sesuai filter.</td></tr>`;
                return;
            }

            let html = '';
            reqDataList.forEach((r, idx) => {
                let badgeClass = 'status-pending';
                let statusLabel = r.status;
                if (r.status === 'PENDING') { badgeClass = 'status-pending'; statusLabel = 'Menunggu Approval'; }
                else if (r.status === 'APPROVED') { badgeClass = 'status-approved'; statusLabel = 'Disetujui (Ready)'; }
                else if (r.status === 'COMPLETED') { badgeClass = 'status-completed'; statusLabel = 'Selesai'; }
                else if (r.status === 'REJECTED') { badgeClass = 'status-rejected'; statusLabel = 'Ditolak'; }
                else if (r.status === 'DRAFT') { badgeClass = 'status-draft'; statusLabel = 'Draft'; }

                let audit = '-';
                if (r.status === 'APPROVED' && r.approved_by_1) {
                    audit = `<span style="color:#096dd9;"><i class="fa-solid fa-check"></i> Disetujui: <strong>${escapeHtml(r.approved_by_1)}</strong></span>`;
                } else if (r.status === 'REJECTED' && r.rejected_by) {
                    audit = `<span style="color:#cf1322;"><i class="fa-solid fa-xmark"></i> Ditolak: "${escapeHtml(r.reject_reason || '-')}"</span>`;
                } else if (r.note) {
                    audit = `<span style="color:var(--text-muted);">${escapeHtml(r.note)}</span>`;
                }

                // Kolom Req No + Link AJU BC 2.7 jika sudah ditransfer
                let reqNoHtml = `<strong style="color:var(--primary); font-family:monospace; font-size:10.5px;">${escapeHtml(r.display_req_no)}</strong>`;
                if (r.display_nomor_aju) {
                    reqNoHtml += `<div style="margin-top:2px;"><a href="javascript:void(0)" onclick="openInH2H('${escapeHtml(r.display_nomor_aju)}', '${escapeHtml(r.cmp_id)}', 'editor')" class="badge-h2h-link" title="Buka Dokumen BC 2.7 di Form Editor"><i class="fa-solid fa-link"></i> BC 2.7: ${escapeHtml(r.display_nomor_aju)}</a></div>`;
                }
                const exportReqVal = r.display_nomor_aju ? `${r.display_req_no} (${r.display_nomor_aju})` : (r.display_req_no || '');

                // Kolom Rute Plant
                const routeHtml = `<div style="display:flex; align-items:center; gap:3px;">${renderPlantBadge(r.cmp_id)} <i class="fa-solid fa-arrow-right" style="color:var(--primary); font-size:9px;"></i> ${renderPlantBadge(r.display_plant_tujuan || 'FRM-2')}</div>`;

                // Kolom Departemen
                const deptHtml = `<div style="display:flex; align-items:center; gap:4px; flex-wrap:wrap;">${renderDeptBadge(r.display_dept_pemohon)} <span style="color:var(--text-muted); font-size:9.5px;">➔ ${escapeHtml(r.display_dept_tujuan || 'Warehouse')}</span></div>`;

                // Status & H2H badge
                let h2hBadge = '';
                if (r.display_nomor_aju) {
                    h2hBadge = `<div style="margin-top:2px;"><span class="status-badge status-completed" style="font-size:8.5px;"><i class="fa-solid fa-check-double"></i> BC 2.7 Ready</span></div>`;
                }

                // Action Buttons
                let h2hActionBtn = '';
                if (r.display_nomor_aju) {
                    h2hActionBtn = `<button type="button" class="ant-btn ant-btn-sm ant-btn-success" style="font-weight:700;" onclick="openInH2H('${escapeHtml(r.display_nomor_aju)}', '${escapeHtml(r.cmp_id)}', 'editor')" title="Buka Dokumen BC 2.7 di Form Editor Dokumen"><i class="fa-solid fa-file-invoice"></i> BC 2.7</button>`;
                } else {
                    h2hActionBtn = `<button type="button" class="ant-btn ant-btn-sm" style="font-weight:700; background:#fa8c16; border-color:#fa8c16; color:#fff;" onclick="transferToH2H('${r.id}', '${escapeHtml(r.display_req_no)}', '${escapeHtml(r.cmp_id)}', '${escapeHtml(r.display_plant_tujuan || '')}')" title="Transfer BPPB ke Host to Host (Dokumen BC 2.7 Antar Framas)"><i class="fa-solid fa-paper-plane"></i> Transfer BC 2.7</button>`;
                }

                const totalQtyNum = Number(r.total_qty || 0);
                const itemCountNum = Number(r.item_count || 0);

                html += `
                    <tr data-id="${r.id}">
                        <td style="text-align:center; color:var(--text-muted); font-family:monospace; font-size:10px;" data-export-num="${idx + 1}">${idx + 1}</td>
                        <td data-export-val="${escapeHtml(exportReqVal)}">${reqNoHtml}</td>
                        <td style="font-size:10px; font-family:monospace;" data-export-val="${escapeHtml(r.display_req_date || '')}">${escapeHtml(r.display_req_date || '-')}</td>
                        <td data-export-val="${escapeHtml((r.cmp_id || '') + ' -> ' + (r.display_plant_tujuan || 'FRM-2'))}">${routeHtml}</td>
                        <td data-export-val="${escapeHtml((r.display_dept_pemohon || '') + ' -> ' + (r.display_dept_tujuan || ''))}">${deptHtml}</td>
                        <td data-export-val="${escapeHtml(r.klas || 'General')}"><span class="ant-badge" style="font-size:9px; background:rgba(0,0,0,0.05); color:var(--text-main); border:1px solid var(--border-color);">${escapeHtml(r.klas || 'General')}</span></td>
                        <td data-export-val="${escapeHtml(r.display_wo_no || '')}"><span style="font-family:monospace; font-size:10px;">${escapeHtml(r.display_wo_no || '-')}</span></td>
                        <td style="text-align:center;" data-export-num="${itemCountNum}"><strong>${itemCountNum}</strong></td>
                        <td style="text-align:right; font-weight:700;" data-export-num="${totalQtyNum}">${totalQtyNum.toLocaleString('id-ID', {minimumFractionDigits:2, maximumFractionDigits:2})}</td>
                        <td style="text-align:center;" data-export-val="${escapeHtml(statusLabel)}"><span class="status-badge ${badgeClass}">${statusLabel}</span>${h2hBadge}</td>
                        <td data-export-val="${escapeHtml(r.note || '')}"><div style="max-width:170px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="${escapeHtml(r.note || '')}">${audit}</div></td>
                        <td style="text-align:center; white-space:nowrap;">
                            <div style="display:inline-flex; align-items:center; gap:3px;">
                                <button type="button" class="ant-btn ant-btn-sm" onclick="printBppb('${r.id}')" title="Cetak Formulir BPPB Resmi"><i class="fa-solid fa-print"></i></button>
                                ${h2hActionBtn}
                                ${(r.status === 'PENDING') ? `
                                    <button type="button" class="ant-btn ant-btn-sm ant-btn-success" onclick="approveRequest('${r.id}', '${escapeHtml(r.display_req_no)}')" title="Setujui"><i class="fa-solid fa-check"></i></button>
                                    <button type="button" class="ant-btn ant-btn-sm btn-danger" onclick="rejectRequest('${r.id}', '${escapeHtml(r.display_req_no)}')" title="Tolak"><i class="fa-solid fa-xmark"></i></button>
                                ` : ''}
                                ${(r.status === 'APPROVED' && !r.display_nomor_aju) ? `
                                    <button type="button" class="ant-btn ant-btn-sm ant-btn-primary" onclick="completeRequest('${r.id}', '${escapeHtml(r.display_req_no)}')" title="Tandai Selesai Dikeluarkan"><i class="fa-solid fa-box-open"></i></button>
                                ` : ''}
                                ${(r.status === 'DRAFT' || r.status === 'PENDING') ? `
                                    <button type="button" class="ant-btn ant-btn-sm" onclick="editRequest('${r.id}')" title="Edit"><i class="fa-solid fa-pen"></i></button>
                                    <button type="button" class="ant-btn ant-btn-sm" style="color:var(--danger);" onclick="deleteRequest('${r.id}', '${escapeHtml(r.display_req_no)}')" title="Hapus"><i class="fa-solid fa-trash"></i></button>
                                ` : ''}
                            </div>
                        </td>
                    </tr>
                `;
            });
            tbody.innerHTML = html;

            if (typeof AntEnterpriseGrid !== 'undefined') {
                if (window.reqGrid) {
                    window.reqGrid.refresh();
                } else {
                    window.reqGrid = new AntEnterpriseGrid('#reqTable', {
                        gridId: 'dept_request_grid',
                        enableSort: true,
                        enableResize: true,
                        enableContextMenu: true,
                        enablePagination: false,
                        skipCols: [11],
                        exportTitle: 'Department_Request_BPPB',
                        onEdit: (tr) => {
                            const id = tr && tr.getAttribute('data-id');
                            if (id) editRequest(id);
                        }
                    });
                }
            }
        }

        // --- AUTO REQ_NO GENERATOR (DEPT-YYYY-MM-DD-SEQ) ---
        function setReqNoModeBadge(mode) {
            const badge = document.getElementById('reqNoModeBadge');
            if (!badge) return;
            if (mode === 'auto') {
                badge.textContent = 'Otomatis: DEPT-YYYY-MM-DD-SEQ';
                badge.style.color = '#096dd9';
            } else if (mode === 'saved') {
                badge.textContent = 'Nomor Tersimpan';
                badge.style.color = '#389e0d';
            } else {
                badge.textContent = 'Mode Manual';
                badge.style.color = '#d46b08';
            }
        }

        function markReqNoManual() {
            const v = document.getElementById('fReqNo').value.trim();
            if (!v) {
                isReqNoAutoMode = true;
                setReqNoModeBadge('auto');
            } else {
                isReqNoAutoMode = false;
                setReqNoModeBadge('manual');
            }
        }

        function forceAutoReqNo() {
            isReqNoAutoMode = true;
            setReqNoModeBadge('auto');
            previewReqNo();
        }

        function refreshAutoReqNoIfAuto() {
            const existingId = document.getElementById('fId').value;
            if (isReqNoAutoMode && !existingId) {
                previewReqNo();
            }
        }

        async function previewReqNo(deptOverride = null, dateOverride = null) {
            const dept = deptOverride || document.getElementById('fDeptPemohon').value || 'Maintenance';
            const reqDate = dateOverride || document.getElementById('fReqDate').value || new Date().toISOString().substring(0, 10);
            try {
                const res = await fetch(`department_request.php?action=preview_req_no&dept=${encodeURIComponent(dept)}&req_date=${encodeURIComponent(reqDate)}&_t=${Date.now()}`);
                const json = await res.json();
                if (json.status === 'OK' && json.req_no && isReqNoAutoMode) {
                    document.getElementById('fReqNo').value = json.req_no;
                    setReqNoModeBadge('auto');
                }
            } catch (e) {}
        }

        // --- FORM CREATION & EDITING ---
        function onPlantAsalChange() {
            const pAsal = document.getElementById('fPlantAsal').value;
            syncPlantTujuanOptions();
            const pTujuanSelect = document.getElementById('fPlantTujuan');
            if (pTujuanSelect.value === pAsal) {
                if (pAsal === 'FRM-1') pTujuanSelect.value = 'FRM-2';
                else pTujuanSelect.value = 'FRM-1';
            }
            updateRoutePreview();
        }

        function updateRoutePreview() {
            const pAsal = document.getElementById('fPlantAsal') ? document.getElementById('fPlantAsal').value : 'FRM-1';
            const pTujuan = document.getElementById('fPlantTujuan') ? document.getElementById('fPlantTujuan').value : 'FRM-2';
            const dPemohon = document.getElementById('fDeptPemohon') ? document.getElementById('fDeptPemohon').value : 'Maintenance';
            const dTujuan = document.getElementById('fDeptTujuan') ? document.getElementById('fDeptTujuan').value : 'Warehouse';

            const originBadge = document.getElementById('badgeOriginPlant');
            const destBadge = document.getElementById('badgeDestPlant');
            const deptBadge = document.getElementById('badgeRouteDept');

            const plantNames = {
                'FRM-1': 'framas 1',
                'FRM-2': 'framas 2',
                'FRM-3': 'framas 3',
                'PDPLB': 'PDPLB'
            };

            if (originBadge) originBadge.innerHTML = `<i class="fa-solid fa-industry"></i> Asal: <strong>${plantNames[pAsal] || pAsal}</strong>`;
            if (destBadge) destBadge.innerHTML = `<i class="fa-solid fa-location-dot"></i> Tujuan: <strong>${plantNames[pTujuan] || pTujuan}</strong>`;
            if (deptBadge) deptBadge.innerHTML = `<i class="fa-solid fa-building-user"></i> ${escapeHtml(dPemohon)} ➔ ${escapeHtml(dTujuan)}`;
        }

        function onDeptFormChange(dept) {
            onDeptChange(dept);
            updateRoutePreview();
            refreshAutoReqNoIfAuto();
        }

        function onDeptChange(dept) {
            const hintBox = document.getElementById('deptHintBox');
            const hintText = document.getElementById('deptHintText');
            const pickerKlas = document.getElementById('pickerKlas');
            if (hintBox) hintBox.style.display = 'none';

            if (dept === 'Maintenance') {
                if (hintText) hintText.innerText = 'Departemen Maintenance aktif: Kategori barang difokuskan ke Mesin, Sparepart, Tools & Equipment.';
                if (pickerKlas) pickerKlas.value = 'Sparepart';
            } else if (dept === 'Moldshop') {
                if (hintText) hintText.innerText = 'Departemen Moldshop aktif: Kategori barang difokuskan ke Mold, Sparepart Mold & Tooling.';
                if (pickerKlas) pickerKlas.value = 'Mold';
            } else if (dept === 'Production' || dept === 'Produksi') {
                if (hintText) hintText.innerText = 'Departemen Production aktif: Kategori barang difokuskan ke Raw Materials & WIP.';
                if (pickerKlas) pickerKlas.value = 'Raw Materials';
            } else {
                if (hintText) hintText.innerText = `Departemen ${dept} aktif: Silakan pilih item barang sesuai kebutuhan dari master barang.`;
                if (pickerKlas) pickerKlas.value = 'ALL';
            }
        }

        function syncPlantTujuanOptions() {
            const pAsal = document.getElementById('fPlantAsal') ? document.getElementById('fPlantAsal').value : '';
            const pTujuan = document.getElementById('fPlantTujuan');
            if (!pTujuan || !pAsal) return;
            Array.from(pTujuan.options).forEach(opt => {
                opt.disabled = (opt.value === pAsal);
            });
            if (pTujuan.value === pAsal) {
                const firstAvail = Array.from(pTujuan.options).find(o => !o.disabled);
                if (firstAvail) pTujuan.value = firstAvail.value;
            }
        }

        function openCreateModal() {
            const sessionCmp = document.getElementById('fCmpId').value || 'FRM-1';
            const activePlant = (sessionCmp === 'SYSTEM' || sessionCmp === '*') ? 'FRM-1' : sessionCmp;
            const today = new Date().toISOString().substring(0, 10);

            document.getElementById('fId').value = '';
            ensureSelectOption(document.getElementById('fPlantAsal'), activePlant);
            syncPlantTujuanOptions();
            document.getElementById('fReqNo').value = '';
            document.getElementById('fReqDate').value = today;
            document.getElementById('fNeedDate').value = today;
            document.getElementById('fDeptPemohon').value = 'Maintenance';
            document.getElementById('fDeptTujuan').value = 'Warehouse';
            document.getElementById('fWoNo').value = '';
            document.getElementById('fNote').value = '';
            document.getElementById('fItemsTbody').innerHTML = '';
            onDeptChange('Maintenance');
            updateRoutePreview();
            updateItemCount();
            document.getElementById('formTitle').innerHTML = '<i class="fa-solid fa-file-pen" style="color:var(--primary); margin-right:6px;"></i> Buat Request Transfer Plant & Pengeluaran Barang (BPPB)';
            openModal('modalReqForm');
            forceAutoReqNo();
        }

        async function editRequest(id) {
            try {
                const res = await fetch(`department_request.php?action=get_detail&id=${encodeURIComponent(id)}`);
                const json = await res.json();
                if (json.status !== 'OK') throw new Error(json.message);

                const h = json.header;
                isReqNoAutoMode = false;
                setReqNoModeBadge('saved');
                document.getElementById('fId').value = h.id;
                ensureSelectOption(document.getElementById('fPlantAsal'), h.cmp_id || 'FRM-1');
                syncPlantTujuanOptions();
                document.getElementById('fPlantTujuan').value = h.plant_tujuan || ((h.cmp_id === 'FRM-1') ? 'FRM-2' : 'FRM-1');
                document.getElementById('fReqNo').value = h.display_req_no;
                document.getElementById('fReqDate').value = h.display_req_date;
                document.getElementById('fNeedDate').value = h.need_date || h.display_req_date;
                ensureSelectOption(document.getElementById('fDeptPemohon'), h.display_dept_pemohon || 'Maintenance');
                ensureSelectOption(document.getElementById('fDeptTujuan'), h.display_dept_tujuan || 'Warehouse');
                document.getElementById('fPic').value = h.pic || '';
                document.getElementById('fWoNo').value = h.display_wo_no || '';
                document.getElementById('fNote').value = h.note || '';

                onDeptChange(h.display_dept_pemohon);
                updateRoutePreview();

                const tbody = document.getElementById('fItemsTbody');
                tbody.innerHTML = '';
                (json.items || []).forEach(it => addItemRow(it));
                updateItemCount();

                document.getElementById('formTitle').innerHTML = `<i class="fa-solid fa-pen-to-square" style="color:var(--primary); margin-right:6px;"></i> Edit BPPB Antar Plant: <strong>${escapeHtml(h.display_req_no)}</strong>`;
                openModal('modalReqForm');
            } catch (err) {
                Swal.fire({ icon: 'error', title: 'Gagal Memuat Detail', text: err.message });
            }
        }

        let currentTraceTargetRowIdx = null;
        let traceSearchTimer = null;

        function addItemRow(it = {}) {
            const tbody = document.getElementById('fItemsTbody');
            const rowIdx = tbody.children.length + 1;
            const tr = document.createElement('tr');

            const isProduce = (it.is_internal_produce == 1) || 
                              ['Finished Goods', 'Mold', 'Work In Progress'].includes(it.klas) || 
                              (it.nama_barang && it.nama_barang.toUpperCase().includes('REGRIND'));

            let srcBadge = '<span class="badge-source-pabean">Pabean</span>';
            if (it.source_type === 'bc_material') srcBadge = '<span class="badge-source-material">Master</span>';

            const klasBadge = `<span style="font-size:9px; background:rgba(0,0,0,0.06); color:#374151; padding:1px 4px; border-radius:3px; font-weight:600; display:inline-block; margin-top:2px;">${escapeHtml(it.klas || 'General')}</span>`;

            // Parsing trace json jika barang hasil produksi internal
            let traceObj = null;
            if (it.trace_material_json) {
                try { traceObj = typeof it.trace_material_json === 'string' ? JSON.parse(it.trace_material_json) : it.trace_material_json; } catch(e){}
            }

            let eksBcHtml = '';
            if (traceObj && traceObj.kode_barang) {
                eksBcHtml = `
                    <div style="background:#f0fdf4; border:1px solid #bbf7d0; padding:4px 7px; border-radius:4px;">
                        <div style="display:flex; align-items:center; justify-content:space-between;">
                            <span class="badge-source-produce"><i class="fa-solid fa-seedling"></i> Traced Internal</span>
                            <button type="button" class="btn-link-trace" onclick="openTraceModalForRow(${rowIdx})"><i class="fa-solid fa-pen"></i> Ubah</button>
                        </div>
                        <div style="font-size:10px; font-weight:700; color:#166534; margin-top:2px;">${escapeHtml(traceObj.kode_barang)} - ${escapeHtml(traceObj.nama_barang)}</div>
                        <div style="font-size:9.5px; color:#15803d;">Eks BC ${escapeHtml(it.ref_bc || traceObj.ref_bc || '23')} No. ${escapeHtml(it.ref_no_daftar || traceObj.ref_no_daftar)} (Seri ${it.ref_seri_barang || traceObj.ref_seri_barang || 1})</div>
                        <div style="font-size:9px; font-family:monospace; color:#4b5563;">AJU: ${escapeHtml(it.ref_nomor_aju || traceObj.ref_nomor_aju)}</div>
                    </div>
                `;
            } else if (it.ref_no_daftar && it.ref_nomor_aju) {
                eksBcHtml = `
                    <div style="background:#f8fafc; border:1px solid #e2e8f0; padding:4px 7px; border-radius:4px;">
                        <div style="display:flex; align-items:center; justify-content:space-between;">
                            <div><span class="badge-source-pabean">BC ${escapeHtml(it.ref_bc || '23')}</span> <strong style="font-size:11px;">No. ${escapeHtml(it.ref_no_daftar)}</strong></div>
                            <button type="button" class="btn-link-trace" onclick="openTraceModalForRow(${rowIdx})" title="Ganti tautan Dokumen Asal"><i class="fa-solid fa-code-branch"></i> Ubah</button>
                        </div>
                        <div style="font-size:9.5px; color:var(--text-muted); margin-top:2px;">Tgl: ${escapeHtml(it.ref_tgl_daftar || '-')} | Seri: ${it.ref_seri_barang || 1}</div>
                        <div style="font-size:9px; font-family:monospace; color:#4b5563;">AJU: ${escapeHtml(it.ref_nomor_aju)}</div>
                    </div>
                `;
            } else {
                eksBcHtml = `
                    <button type="button" class="btn-trace-warning" style="width:100%; text-align:left; justify-content:space-between;" onclick="openTraceModalForRow(${rowIdx})">
                        <span><i class="fa-solid fa-triangle-exclamation"></i> Wajib Tautkan Asal Material (Eks BC)</span>
                        <i class="fa-solid fa-arrow-right"></i>
                    </button>
                `;
            }

            const traceJsonStr = traceObj ? JSON.stringify(traceObj) : (typeof it.trace_material_json === 'string' ? it.trace_material_json : '');

            tr.innerHTML = `
                <td style="text-align:center; color:var(--text-muted); font-size:11px;">${rowIdx}</td>
                <td>
                    <div>${srcBadge}</div>
                    <div>${klasBadge}</div>
                    <input type="hidden" class="it-src" value="${escapeHtml(it.source_type || 'bc_1ab2')}">
                    <input type="hidden" class="it-klas" value="${escapeHtml(it.klas || 'General')}">
                    <input type="hidden" class="it-is-internal" value="${isProduce ? 1 : 0}">
                    <input type="hidden" class="it-trace-json" value="${escapeHtml(traceJsonStr)}">
                </td>
                <td>
                    <input type="text" class="form-control it-kd" style="font-family:monospace; font-weight:700; background:rgba(0,0,0,0.02);" readonly value="${escapeHtml(it.kode_barang || '')}">
                </td>
                <td>
                    <input type="text" class="form-control it-nm" style="background:rgba(0,0,0,0.02);" readonly value="${escapeHtml(it.nama_barang || '')}">
                </td>
                <td>
                    <input type="text" class="form-control it-sat" style="text-align:center; background:rgba(0,0,0,0.02);" readonly value="${escapeHtml(it.sat || 'PCE')}">
                </td>
                <td>
                    <input type="number" step="0.01" min="0.01" class="form-control it-qty" style="text-align:right; font-weight:700;" value="${it.display_qty_req || it.qty_req || 1}">
                </td>
                <td>
                    <div class="it-eks-bc-container">${eksBcHtml}</div>
                    <input type="hidden" class="it-ref-bc" value="${escapeHtml(it.ref_bc || '')}">
                    <input type="hidden" class="it-ref-no-daftar" value="${escapeHtml(it.ref_no_daftar || '')}">
                    <input type="hidden" class="it-ref-tgl-daftar" value="${escapeHtml(it.ref_tgl_daftar || '')}">
                    <input type="hidden" class="it-ref-seri" value="${it.ref_seri_barang || 1}">
                    <input type="hidden" class="it-ref-aju" value="${escapeHtml(it.ref_nomor_aju || '')}">
                    <input type="hidden" class="it-ref-hs" value="${escapeHtml(it.ref_hs || '')}">
                </td>
                <td>
                    <input type="text" class="form-control it-note" style="font-size:10.5px;" value="${escapeHtml(it.note || '')}" placeholder="Catatan keperluan...">
                </td>
                <td style="text-align:center;">
                    <button type="button" class="btn-action btn-default" style="padding:2px 6px; height:24px; color:var(--danger); border:none;" onclick="this.closest('tr').remove(); reindexItemRows();"><i class="fa-solid fa-trash"></i></button>
                </td>
            `;
            tbody.appendChild(tr);
            updateItemCount();
            return rowIdx;
        }

        function reindexItemRows() {
            const rows = document.querySelectorAll('#fItemsTbody tr');
            rows.forEach((tr, idx) => {
                const newIdx = idx + 1;
                tr.children[0].innerText = newIdx;
                const btnTrace = tr.querySelector('.it-eks-bc-container button');
                if (btnTrace) {
                    btnTrace.setAttribute('onclick', `openTraceModalForRow(${newIdx})`);
                }
            });
            updateItemCount();
        }

        function updateItemCount() {
            const cnt = document.querySelectorAll('#fItemsTbody tr').length;
            const badge = document.getElementById('itemCountBadge');
            if (badge) badge.innerText = `${cnt} Item`;
        }

        async function submitRequest(status) {
            const rows = document.querySelectorAll('#fItemsTbody tr');
            if (rows.length === 0) {
                Swal.fire({ icon: 'warning', title: 'Item Kosong', text: 'Harap tambahkan minimal 1 item barang yang diminta.' });
                return;
            }

            const plantAsal = document.getElementById('fPlantAsal').value;
            const plantTujuan = document.getElementById('fPlantTujuan').value;
            if (plantAsal === plantTujuan) {
                Swal.fire({ icon: 'warning', title: 'Plant Tidak Valid', text: 'Plant Asal dan Plant Tujuan tidak boleh sama untuk transfer BPPB antar fasilitas Framas.' });
                return;
            }

            const items = [];
            let hasEmptyKd = false;
            let missingEksBc = [];

            rows.forEach(tr => {
                const kd = tr.querySelector('.it-kd').value.trim();
                const nm = tr.querySelector('.it-nm').value.trim();
                const sat = tr.querySelector('.it-sat').value.trim();
                const qty = parseFloat(tr.querySelector('.it-qty').value) || 0;
                const src = tr.querySelector('.it-src').value;
                const klas = tr.querySelector('.it-klas').value;
                const isInternal = parseInt(tr.querySelector('.it-is-internal').value) || 0;
                const traceJson = tr.querySelector('.it-trace-json').value;
                const refBc = tr.querySelector('.it-ref-bc').value.trim();
                const refNoDaftar = tr.querySelector('.it-ref-no-daftar').value.trim();
                const refTglDaftar = tr.querySelector('.it-ref-tgl-daftar').value.trim();
                const refSeri = parseInt(tr.querySelector('.it-ref-seri').value) || 1;
                const refAju = tr.querySelector('.it-ref-aju').value.trim();
                const refHs = tr.querySelector('.it-ref-hs').value.trim();
                const note = tr.querySelector('.it-note').value.trim();

                if (!kd || !nm) hasEmptyKd = true;
                if (!refNoDaftar || !refAju) {
                    missingEksBc.push(`${kd} (${nm})`);
                }

                items.push({
                    kode_barang: kd,
                    nama_barang: nm,
                    sat: sat || 'PCE',
                    qty_req: qty,
                    source_type: src,
                    klas: klas,
                    ref_bc: refBc,
                    ref_no_daftar: refNoDaftar,
                    ref_tgl_daftar: refTglDaftar,
                    ref_seri_barang: refSeri,
                    ref_nomor_aju: refAju,
                    ref_hs: refHs,
                    is_internal_produce: isInternal,
                    trace_material_json: traceJson,
                    note: note
                });
            });

            if (hasEmptyKd) {
                Swal.fire({ icon: 'warning', title: 'Data Belum Lengkap', text: 'Semua item barang harus memiliki Kode Barang dan Nama Barang.' });
                return;
            }

            if (missingEksBc.length > 0 && status !== 'DRAFT') {
                const previewList = missingEksBc.slice(0, 8).map(s => escapeHtml(s)).join('<br>') +
                    (missingEksBc.length > 8 ? `<br>...dan ${missingEksBc.length - 8} item lainnya` : '');
                const confirmEks = await Swal.fire({
                    icon: 'info',
                    title: 'Sebagian Item Belum Memiliki Eks BC',
                    html: `Item berikut belum tertaut ke Dokumen Pabean Asal (Eks BC):<br><br><div style="text-align:left; background:#fffbe6; border:1px solid #ffe58f; padding:8px 12px; border-radius:4px; font-size:11px; font-weight:600; color:#874d00; max-height:150px; overflow-y:auto;">${previewList}</div><br><small style="color:var(--text-muted);">Permintaan tetap dapat diajukan sekarang dan dokumen Eks BC dapat dilengkapi sebelum Transfer BC 2.7 (H2H).</small>`,
                    showCancelButton: true,
                    confirmButtonColor: '#1890ff',
                    confirmButtonText: 'Tetap Ajukan BPPB',
                    cancelButtonText: 'Batal / Lengkapi Eks BC'
                });
                if (!confirmEks.isConfirmed) return;
            }

            const payload = {
                id: document.getElementById('fId').value,
                plant_asal: plantAsal,
                plant_tujuan: plantTujuan,
                cmp_id: plantAsal,
                req_no: document.getElementById('fReqNo').value.trim(),
                req_date: document.getElementById('fReqDate').value,
                need_date: document.getElementById('fNeedDate').value,
                dept_pemohon: document.getElementById('fDeptPemohon').value,
                dept_tujuan: document.getElementById('fDeptTujuan').value,
                pic: document.getElementById('fPic').value.trim(),
                wo_no: document.getElementById('fWoNo').value.trim(),
                note: document.getElementById('fNote').value.trim(),
                status: status,
                items: items
            };

            try {
                Swal.fire({ title: 'Menyimpan...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
                const res = await fetch('department_request.php?action=save', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const json = await res.json();
                if (json.status !== 'OK') throw new Error(json.message);

                Swal.fire({ icon: 'success', title: 'Berhasil', text: json.message, timer: 2000, showConfirmButton: false });
                closeModal('modalReqForm');
                loadList();
            } catch (err) {
                Swal.fire({ icon: 'error', title: 'Gagal Menyimpan', text: err.message });
            }
        }

        // --- TRANSFER BPPB KE HOST TO HOST (BC 2.7) ---
        function transferToH2H(id, reqNo, plantAsal, plantTujuan) {
            if (!plantTujuan) plantTujuan = (plantAsal === 'FRM-1') ? 'FRM-2' : 'FRM-1';

            const plantNames = {
                'FRM-1': 'framas 1',
                'FRM-2': 'framas 2',
                'FRM-3': 'framas 3',
                'PDPLB': 'PDPLB'
            };

            Swal.fire({
                title: 'Transfer BPPB ke Host to Host?',
                html: `
                    <div style="text-align:left; font-size:12px; line-height:1.6;">
                        <p>Dokumen BPPB <strong>${escapeHtml(reqNo)}</strong> akan diproses menjadi <strong>Draft Dokumen BC 2.7</strong> (Perpindahan Antar Plant Framas):</p>
                        <div style="background:#f5f7fa; padding:10px; border-radius:6px; border:1px solid #e1e4e8; margin-bottom:10px;">
                            <div>🏢 <strong>Plant Asal (Pengirim):</strong> ${escapeHtml(plantNames[plantAsal] || plantAsal)}</div>
                            <div>🎯 <strong>Plant Tujuan (Penerima):</strong> ${escapeHtml(plantNames[plantTujuan] || plantTujuan)}</div>
                            <div>📋 <strong>Jenis Dokumen Pabean:</strong> BC 2.7 (TPB Antar Kawasan Berikat / PLB)</div>
                        </div>
                        <p style="color:#fa8c16; font-size:11.5px; margin:0;"><i class="fa-solid fa-circle-info"></i> Sistem akan meng-generate Nomor AJU resmi dan mengisi data entitas, barang, serta dokumen pelengkap secara otomatis ke CEISA 4.0.</p>
                    </div>
                `,
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#1890ff',
                cancelButtonColor: '#d9d9d9',
                confirmButtonText: '🚀 Ya, Transfer ke BC 2.7',
                cancelButtonText: 'Batal'
            }).then(async (result) => {
                if (!result.isConfirmed) return;

                Swal.fire({
                    title: 'Memproses Transfer BC 2.7...',
                    text: 'Menyimpan header, entitas pengirim/penerima, dan rincian barang...',
                    allowOutsideClick: false,
                    didOpen: () => Swal.showLoading()
                });

                try {
                    const formData = new FormData();
                    formData.append('id', id);
                    const res = await fetch('department_request.php?action=transfer_h2h', {
                        method: 'POST',
                        body: formData
                    });
                    const json = await res.json();
                    if (json.status !== 'OK') throw new Error(json.message);

                    Swal.fire({
                        title: 'Berhasil Ditransfer ke H2H!',
                        html: `
                            <div style="font-size:12.5px; text-align:left; line-height:1.6;">
                                <p style="color:#52c41a; font-weight:700;"><i class="fa-solid fa-circle-check"></i> Dokumen pabean BC 2.7 berhasil dibuat di Data Host to Host!</p>
                                <div style="background:#f6ffed; border:1px solid #b7eb8f; padding:10px; border-radius:6px; margin-bottom:12px;">
                                    <div><strong>Nomor AJU:</strong> <span style="font-family:monospace; font-weight:bold; color:#096dd9; font-size:13px;">${escapeHtml(json.nomor_aju)}</span></div>
                                    <div><strong>Rute:</strong> ${escapeHtml(json.plant_asal)} ➔ ${escapeHtml(json.plant_tujuan)}</div>
                                    <div><strong>Total Item:</strong> ${json.item_count} item (${Number(json.total_qty).toLocaleString('id-ID')} pcs)</div>
                                </div>
                                <p>Pilih tindakan selanjutnya untuk memproses dokumen:</p>
                            </div>
                        `,
                        icon: 'success',
                        showDenyButton: true,
                        showCancelButton: true,
                        confirmButtonText: '📝 Buka di Form Editor Dokumen',
                        confirmButtonColor: '#1890ff',
                        denyButtonText: '🌐 Buka di Data Host to Host',
                        denyButtonColor: '#52c41a',
                        cancelButtonText: 'Tutup'
                    }).then((res2) => {
                        loadList();
                        if (res2.isConfirmed) {
                            openInH2H(json.nomor_aju, json.plant_asal, 'editor');
                        } else if (res2.isDenied) {
                            openInH2H(json.nomor_aju, json.plant_asal, 'transfer');
                        }
                    });
                } catch (err) {
                    Swal.fire('Gagal Transfer H2H', err.message, 'error');
                }
            });
        }

        function openInH2H(nomorAju, cmpId, target = 'editor') {
            if (window.parent && typeof window.parent.switchMainTab === 'function') {
                if (target === 'editor') {
                    window.parent.switchMainTab('editor', nomorAju);
                } else {
                    window.parent.switchMainTab('transfer');
                }
            } else {
                if (target === 'editor') {
                    window.open(`/editor.php?nomor_aju=${encodeURIComponent(nomorAju)}&cmp_id=${encodeURIComponent(cmpId)}`, '_blank');
                } else {
                    window.open(`/transfer.php?cmp_id=${encodeURIComponent(cmpId)}`, '_blank');
                }
            }
        }

        // --- ITEM PICKER MODAL SEARCH ---
        function selectKlasCard(klas, el) {
            document.querySelectorAll('#klasCardGrid .klas-card').forEach(c => c.classList.remove('active'));
            if (el) el.classList.add('active');
            document.getElementById('pickerKlas').value = klas;
            runPickerSearch();
        }

        function togglePickerFullscreen() {
            const card = document.getElementById('modalItemPickerCard');
            const icon = document.getElementById('iconFullscreen');
            if (!card) return;
            card.classList.toggle('is-maximized');
            if (card.classList.contains('is-maximized')) {
                if (icon) icon.className = 'fa-solid fa-down-left-and-up-right-to-center';
            } else {
                if (icon) icon.className = 'fa-solid fa-up-right-and-down-left-from-center';
            }
        }

        function openItemPickerModal() {
            document.getElementById('pickerSearch').value = '';
            const allCard = document.querySelector('#klasCardGrid .klas-card[data-klas="ALL"]');
            if (allCard) {
                document.querySelectorAll('#klasCardGrid .klas-card').forEach(c => c.classList.remove('active'));
                allCard.classList.add('active');
            }
            document.getElementById('pickerKlas').value = 'ALL';
            runPickerSearch();
            openModal('modalItemPicker');
        }

        function debouncePickerSearch() {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => { runPickerSearch(); }, 300);
        }

        async function runPickerSearch() {
            const tbody = document.getElementById('pickerTbody');
            tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:20px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Mencari barang...</td></tr>`;

            const q = encodeURIComponent(document.getElementById('pickerSearch').value.trim());
            const src = encodeURIComponent(document.getElementById('pickerSource').value);
            const klas = encodeURIComponent(document.getElementById('pickerKlas').value);
            const dept = encodeURIComponent(document.getElementById('fDeptPemohon').value);

            try {
                const res = await fetch(`department_request.php?action=search_goods&q=${q}&source=${src}&klas=${klas}&dept=${dept}&_t=${Date.now()}`);
                const json = await res.json();
                if (json.status !== 'OK') throw new Error(json.message);

                if (!json.data || json.data.length === 0) {
                    tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:24px; color:var(--text-muted);"><i class="fa-solid fa-box-open" style="font-size:22px; opacity:0.4; display:block; margin-bottom:6px;"></i>Tidak ada barang ditemukan sesuai filter. Coba ubah kata kunci atau ganti filter kategori/sumber.</td></tr>`;
                    return;
                }

                let html = '';
                json.data.forEach(item => {
                    const itemJson = JSON.stringify(item).replace(/"/g, '&quot;');
                    let eksInfo = '';
                    if (item.ref_no_daftar && item.ref_nomor_aju) {
                        eksInfo = `<div><span class="badge-source-pabean">BC ${escapeHtml(item.ref_bc || '23')}</span> <strong style="font-size:11px;">No. ${escapeHtml(item.ref_no_daftar)}</strong></div>
                                   <div style="font-size:9.5px; color:var(--text-muted);">Tgl: ${escapeHtml(item.ref_tgl_daftar || '-')} | Seri: ${item.ref_seri_barang || 1}</div>
                                   <div style="font-size:9px; font-family:monospace; color:#4b5563;">AJU: ${escapeHtml(item.ref_nomor_aju)}</div>`;
                    } else if (item.is_internal_produce == 1) {
                        eksInfo = `<span style="color:#059669; font-size:10px; font-weight:700;"><i class="fa-solid fa-seedling"></i> Hasil Produksi - Butuh Trace Bahan Asal</span>`;
                    } else {
                        eksInfo = `<span style="color:#d97706; font-size:10px; font-weight:600;"><i class="fa-solid fa-triangle-exclamation"></i> Master - Butuh Tracing Eks BC</span>`;
                    }

                    html += `
                        <tr>
                            <td><span class="${item.badge_class}">${escapeHtml(item.source_label)}</span></td>
                            <td><strong style="font-family:monospace; color:var(--primary); font-size:11px;">${escapeHtml(item.kode_barang)}</strong></td>
                            <td>
                                <div style="font-weight:600;">${escapeHtml(item.nama_barang)}</div>
                                <div style="font-size:10px; color:var(--text-muted); margin-top:2px;">${escapeHtml(item.stok_info || '')}</div>
                            </td>
                            <td><span style="font-size:10px; background:rgba(0,0,0,0.05); padding:1px 5px; border-radius:3px;">${escapeHtml(item.klas)}</span></td>
                            <td style="text-align:center; font-weight:700;">${escapeHtml(item.sat)}</td>
                            <td style="font-size:10px;">${eksInfo}</td>
                            <td style="text-align:center;">
                                <button type="button" class="btn-action btn-primary" style="height:24px; padding:0 8px; font-size:10px;" onclick='selectPickerItem(${itemJson})'>
                                    + Pilih
                                </button>
                            </td>
                        </tr>
                    `;
                });
                tbody.innerHTML = html;
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; color:var(--danger); padding:16px;">Gagal memuat barang: ${escapeHtml(err.message)}</td></tr>`;
            }
        }

        function selectPickerItem(item) {
            const isInternal = (item.is_internal_produce == 1) || 
                               ['Finished Goods', 'Mold', 'Work In Progress'].includes(item.klas) || 
                               (item.nama_barang && item.nama_barang.toUpperCase().includes('REGRIND')) ||
                               (item.source === 'bc_material' && !item.ref_no_daftar);

            const newRowIdx = addItemRow({
                source_type: item.source,
                kode_barang: item.kode_barang,
                nama_barang: item.nama_barang,
                sat: item.sat || 'PCE',
                klas: item.klas || 'General',
                qty_req: 1,
                ref_bc: item.ref_bc || '',
                ref_no_daftar: item.ref_no_daftar || '',
                ref_tgl_daftar: item.ref_tgl_daftar || '',
                ref_nomor_aju: item.ref_nomor_aju || '',
                ref_seri_barang: item.ref_seri_barang || 1,
                ref_hs: item.ref_hs || '',
                is_internal_produce: isInternal ? 1 : 0,
                trace_material_json: '',
                note: ''
            });

            closeModal('modalItemPicker');

            if (isInternal && !item.ref_no_daftar) {
                // Otomatis buka modal Trace Bahan Baku agar user langsung menentukan Dokumen Asal
                setTimeout(() => {
                    openTraceModalForRow(newRowIdx);
                }, 200);
            } else {
                Swal.mixin({ toast: true, position: 'top-end', timer: 1800, showConfirmButton: false }).fire({
                    icon: 'success',
                    title: `Item '${item.kode_barang}' ditambahkan (Eks BC terekam)`
                });
            }
        }

        // --- TRACING DOKUMEN PABEAN ASAL (EKS BC) UNTUK PRODUKSI INTERNAL / MASTER ---
        function openTraceModalForRow(rowIdx) {
            currentTraceTargetRowIdx = rowIdx;
            const tbody = document.getElementById('fItemsTbody');
            const tr = tbody.children[rowIdx - 1];
            if (!tr) return;

            const kd = tr.querySelector('.it-kd').value;
            const nm = tr.querySelector('.it-nm').value;
            const klas = tr.querySelector('.it-klas').value;
            const sat = tr.querySelector('.it-sat').value;

            document.getElementById('traceItemInfo').innerText = `${kd} - ${nm} (${klas}) [Sat: ${sat}]`;
            document.getElementById('traceSearch').value = '';
            
            const traceKlasSel = document.getElementById('traceKlas');
            if (klas === 'Mold' || klas === 'Machine' || klas === 'Sparepart' || klas === 'Part Machine') {
                traceKlasSel.value = 'Sparepart';
            } else {
                traceKlasSel.value = 'Raw Materials';
            }

            runTraceSearch();
            openModal('modalTraceMaterial');
        }

        function debounceTraceSearch() {
            clearTimeout(traceSearchTimer);
            traceSearchTimer = setTimeout(() => { runTraceSearch(); }, 300);
        }

        async function runTraceSearch() {
            const tbody = document.getElementById('traceTbody');
            tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:20px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Mencari bahan baku di IT Inventory...</td></tr>`;

            const q = encodeURIComponent(document.getElementById('traceSearch').value.trim());
            const klas = encodeURIComponent(document.getElementById('traceKlas').value);

            try {
                const res = await fetch(`department_request.php?action=search_trace_materials&q=${q}&klas=${klas}&_t=${Date.now()}`);
                const json = await res.json();
                if (json.status !== 'OK') throw new Error(json.message);

                if (!json.data || json.data.length === 0) {
                    tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:24px; color:var(--text-muted);"><i class="fa-solid fa-box-open" style="font-size:22px; opacity:0.4; display:block; margin-bottom:6px;"></i>Tidak ada dokumen bahan baku ditemukan. Coba ubah kata kunci atau ganti filter kategori.</td></tr>`;
                    return;
                }

                let html = '';
                json.data.forEach(bb => {
                    const bbJson = JSON.stringify(bb).replace(/"/g, '&quot;');
                    html += `
                        <tr>
                            <td><strong style="font-family:monospace; color:var(--primary); font-size:11px;">${escapeHtml(bb.kode_barang)}</strong></td>
                            <td>
                                <div style="font-weight:600; font-size:11.5px;">${escapeHtml(bb.nama_barang)}</div>
                                <div style="font-size:10px; color:var(--text-muted);">Pemasok: ${escapeHtml(bb.ref_supplier || '-')}</div>
                            </td>
                            <td><span style="font-size:10px; background:rgba(0,0,0,0.05); padding:1px 5px; border-radius:3px;">${escapeHtml(bb.klas)}</span></td>
                            <td style="text-align:center; font-weight:700;">${escapeHtml(bb.sat)}</td>
                            <td style="font-size:10.5px;">
                                <div><span class="badge-source-pabean">BC ${escapeHtml(bb.ref_bc)}</span> <strong>No. ${escapeHtml(bb.ref_no_daftar)}</strong> <span style="color:var(--text-muted);">(Tgl: ${escapeHtml(bb.ref_tgl_daftar)})</span></div>
                                <div style="font-size:9.5px; font-family:monospace; color:#4b5563; margin-top:2px;">AJU: ${escapeHtml(bb.ref_nomor_aju)} | Seri: ${bb.ref_seri_barang}</div>
                            </td>
                            <td style="text-align:right; font-weight:700; font-size:11px;">
                                ${Number(bb.saldo_qty).toLocaleString('id-ID', {minimumFractionDigits:2, maximumFractionDigits:2})}
                            </td>
                            <td style="text-align:center;">
                                <button type="button" class="btn-action btn-primary" style="height:24px; padding:0 8px; font-size:10px;" onclick='selectTraceMaterial(${bbJson})'>
                                    + Hubungkan
                                </button>
                            </td>
                        </tr>
                    `;
                });
                tbody.innerHTML = html;
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; color:var(--danger); padding:16px;">Gagal memuat bahan baku: ${escapeHtml(err.message)}</td></tr>`;
            }
        }

        function selectTraceMaterial(bb) {
            if (!currentTraceTargetRowIdx) return;
            const tbody = document.getElementById('fItemsTbody');
            const tr = tbody.children[currentTraceTargetRowIdx - 1];
            if (!tr) return;

            tr.querySelector('.it-ref-bc').value = bb.ref_bc;
            tr.querySelector('.it-ref-no-daftar').value = bb.ref_no_daftar;
            tr.querySelector('.it-ref-tgl-daftar').value = bb.ref_tgl_daftar;
            tr.querySelector('.it-ref-seri').value = bb.ref_seri_barang;
            tr.querySelector('.it-ref-aju').value = bb.ref_nomor_aju;
            tr.querySelector('.it-ref-hs').value = bb.ref_hs || '';
            tr.querySelector('.it-is-internal').value = '1';
            tr.querySelector('.it-trace-json').value = JSON.stringify({
                kode_barang: bb.kode_barang,
                nama_barang: bb.nama_barang,
                sat: bb.sat,
                klas: bb.klas,
                ref_bc: bb.ref_bc,
                ref_no_daftar: bb.ref_no_daftar,
                ref_tgl_daftar: bb.ref_tgl_daftar,
                ref_seri_barang: bb.ref_seri_barang,
                ref_nomor_aju: bb.ref_nomor_aju,
                ref_hs: bb.ref_hs
            });

            // Update visual container
            const container = tr.querySelector('.it-eks-bc-container');
            container.innerHTML = `
                <div style="background:#f0fdf4; border:1px solid #bbf7d0; padding:4px 7px; border-radius:4px;">
                    <div style="display:flex; align-items:center; justify-content:space-between;">
                        <span class="badge-source-produce"><i class="fa-solid fa-seedling"></i> Traced Internal</span>
                        <button type="button" class="btn-link-trace" onclick="openTraceModalForRow(${currentTraceTargetRowIdx})"><i class="fa-solid fa-pen"></i> Ubah</button>
                    </div>
                    <div style="font-size:10px; font-weight:700; color:#166534; margin-top:2px;">${escapeHtml(bb.kode_barang)} - ${escapeHtml(bb.nama_barang)}</div>
                    <div style="font-size:9.5px; color:#15803d;">Eks BC ${escapeHtml(bb.ref_bc)} No. ${escapeHtml(bb.ref_no_daftar)} (Seri ${bb.ref_seri_barang})</div>
                    <div style="font-size:9px; font-family:monospace; color:#4b5563;">AJU: ${escapeHtml(bb.ref_nomor_aju)}</div>
                </div>
            `;

            closeModal('modalTraceMaterial');
            Swal.mixin({ toast: true, position: 'top-end', timer: 2000, showConfirmButton: false }).fire({
                icon: 'success',
                title: `Asal Bahan Baku '${bb.kode_barang}' berhasil dihubungkan!`
            });
        }

        // --- APPROVAL / STATUS ACTIONS ---
        async function approveRequest(id, reqNo) {
            const confirm = await Swal.fire({
                title: 'Setujui BPPB?',
                html: `Apakah Anda yakin ingin menyetujui BPPB <strong>${escapeHtml(reqNo)}</strong>?<br><small style="color:gray;">Setelah disetujui, BPPB dapat langsung ditransfer ke Host to Host menjadi dokumen pabean BC 2.7.</small>`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Ya, Setujui',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#52c41a'
            });
            if (!confirm.isConfirmed) return;

            postStatusChange(id, 'APPROVED');
        }

        async function rejectRequest(id, reqNo) {
            const { value: reason } = await Swal.fire({
                title: 'Tolak Permintaan?',
                text: `Masukkan alasan penolakan permintaan ${reqNo}:`,
                input: 'text',
                inputPlaceholder: 'Contoh: Stok tidak mencukupi, salah departemen...',
                showCancelButton: true,
                confirmButtonText: 'Tolak Permintaan',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#f5222d',
                inputValidator: (v) => { if (!v) return 'Alasan penolakan wajib diisi!'; }
            });
            if (!reason) return;

            postStatusChange(id, 'REJECTED', reason);
        }

        async function completeRequest(id, reqNo) {
            const confirm = await Swal.fire({
                title: 'Selesaikan Pengeluaran?',
                html: `Tandai permintaan <strong>${escapeHtml(reqNo)}</strong> sebagai selesai dikeluarkan (COMPLETED)?`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Ya, Selesai',
                cancelButtonText: 'Batal'
            });
            if (!confirm.isConfirmed) return;

            postStatusChange(id, 'COMPLETED');
        }

        async function deleteRequest(id, reqNo) {
            const confirm = await Swal.fire({
                title: 'Hapus Permintaan?',
                text: `Apakah Anda yakin ingin menghapus permintaan ${reqNo}?`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Ya, Hapus',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#f5222d'
            });
            if (!confirm.isConfirmed) return;

            postStatusChange(id, 'DELETE');
        }

        async function postStatusChange(id, st, reason = '') {
            try {
                Swal.fire({ title: 'Memproses...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
                const body = new URLSearchParams({ id: id, status: st, reason: reason });
                const res = await fetch('department_request.php?action=update_status', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: body
                });
                const json = await res.json();
                if (json.status !== 'OK') throw new Error(json.message);

                Swal.fire({ icon: 'success', title: 'Berhasil', text: json.message, timer: 1800, showConfirmButton: false });
                loadList();
            } catch (err) {
                Swal.fire({ icon: 'error', title: 'Gagal', text: err.message });
            }
        }

        function printBppb(id) {
            const w = window.open(`department_request.php?action=print_bppb&id=${encodeURIComponent(id)}`, '_blank', 'width=900,height=700,resizable=yes,scrollbars=yes');
            if (w) w.focus();
        }

        // --- PREFILL INTEGRASI DARI MASTER BARANG (KLIK KANAN -> REQUEST TRANSFER PLANT) ---
        async function checkPendingTransferPrefill() {
            if (isApplyingTransferPrefill) return;
            let raw = null;
            try { raw = localStorage.getItem('bppb_transfer_prefill_v1'); } catch (e) { return; }
            if (!raw) return;

            let data = null;
            try { data = JSON.parse(raw); } catch (e) {
                try { localStorage.removeItem('bppb_transfer_prefill_v1'); } catch (e2) {}
                return;
            }
            if (!data || !Array.isArray(data.items) || data.items.length === 0) return;
            if (data.ts && (Date.now() - Number(data.ts)) > 600000) {
                try { localStorage.removeItem('bppb_transfer_prefill_v1'); } catch (e2) {}
                return;
            }

            isApplyingTransferPrefill = true;
            try {
                try { localStorage.removeItem('bppb_transfer_prefill_v1'); } catch (e2) {}

                const today = new Date().toISOString().substring(0, 10);
                const sessionCmp = document.getElementById('fCmpId').value || 'FRM-1';
                const fPlantAsalEl = document.getElementById('fPlantAsal');
                let chosenPlantAsal = data.plant_asal || ((sessionCmp === 'SYSTEM' || sessionCmp === '*') ? 'FRM-1' : sessionCmp);
                if (fPlantAsalEl && fPlantAsalEl.disabled) {
                    chosenPlantAsal = fPlantAsalEl.value || chosenPlantAsal;
                } else if (fPlantAsalEl) {
                    ensureSelectOption(fPlantAsalEl, chosenPlantAsal);
                }

                syncPlantTujuanOptions();
                const chosenDept = data.dept_pemohon || data.items.find(x => x.dept)?.dept || 'Maintenance';

                document.getElementById('fId').value = '';
                document.getElementById('fReqDate').value = today;
                document.getElementById('fNeedDate').value = today;
                ensureSelectOption(document.getElementById('fDeptPemohon'), chosenDept);
                document.getElementById('fDeptTujuan').value = 'Warehouse';
                document.getElementById('fWoNo').value = '';
                document.getElementById('fNote').value = `Request Transfer Plant dari Master Barang (${data.items.length} item)`;
                document.getElementById('fItemsTbody').innerHTML = '';

                isReqNoAutoMode = true;
                setReqNoModeBadge('auto');
                onDeptChange(chosenDept);
                updateRoutePreview();
                updateItemCount();
                document.getElementById('formTitle').innerHTML = `<i class="fa-solid fa-truck-fast" style="color:var(--primary); margin-right:6px;"></i> Request Transfer Plant dari Master Barang (${data.items.length} Item)`;
                openModal('modalReqForm');

                previewReqNo(chosenDept, today);

                const res = await fetch('department_request.php?action=lookup_prefill_items', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        plant_asal: chosenPlantAsal,
                        items: data.items
                    })
                });
                const json = await res.json();
                if (json.status === 'OK' && Array.isArray(json.data) && json.data.length > 0) {
                    document.getElementById('fItemsTbody').innerHTML = '';
                    json.data.forEach(it => addItemRow(it));
                    updateItemCount();
                } else {
                    data.items.forEach(it => addItemRow({
                        kode_barang: it.kode_barang || '',
                        nama_barang: it.nama_barang || '',
                        sat: it.sat || 'PCE',
                        klas: it.klas || 'General',
                        qty_req: 1,
                        source_type: 'bc_material',
                        note: it.dept ? `Dept: ${it.dept}` : ''
                    }));
                    updateItemCount();
                }
            } catch (err) {
                console.error('Prefill Transfer Plant error:', err);
            } finally {
                isApplyingTransferPrefill = false;
            }
        }
        window.checkPendingTransferPrefill = checkPendingTransferPrefill;

        // --- UTILS ---
        function openModal(id) { document.getElementById(id).style.display = 'flex'; }
        function closeModal(id) { document.getElementById(id).style.display = 'none'; }
        function escapeHtml(str) {
            if (!str) return '';
            return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }
    </script>
    <script src="/assets/winline_i18n.js"></script>
</body>
</html>
