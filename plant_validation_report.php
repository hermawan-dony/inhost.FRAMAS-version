<?php
/**
 * CEISA 4.0 - Laporan Audit Validasi & Rekonsiliasi Lokasi Dokumen (Multi-Plant PT FRAMAS INDONESIA)
 * File: plant_validation_report.php
 * 
 * Fitur:
 * 1. Audit komprehensif alokasi dokumen pabean antar plant (FRM-1, FRM-2, FRM-3, PDPLB).
 * 2. Matriks Silang Alokasi Dokumen (Cross-Plant Transfer Matrix).
 * 3. Filter berdasarkan Plant Asal, Plant Seharusnya, Status Kesesuaian, Dokumen BC, dan Periode.
 * 4. Rekonsiliasi instan satuan maupun massal (Batch Reassign) yang otomatis menyinkronkan:
 *    - 22 Tabel Staging CEISA
 *    - Tabel IT Inventory MySQL 8 (bc_1ab2 di framasbc port 3307)
 *    - Database Plant MySQL 5 (tpbdb, tpbdelta, tpbfrm3, tpbplb di port 3306)
 * 5. Ekspor Excel (.xlsx) rapi dan Mode Cetak Laporan Audit Resmi (Print PDF).
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/plant_validator_helper.php';

$isAdmin = !empty($_SESSION['is_admin']) || (isset($_SESSION['user_level']) && $_SESSION['user_level'] === 'superadmin') || (isset($_GET['is_admin']) && $_GET['is_admin'] === '1');
$sessionUser = $_SESSION['user_name'] ?? ($_SESSION['username'] ?? 'USER');
$sessionCmpId = $_SESSION['company_cmp_id'] ?? ($_SESSION['cmp_id'] ?? '');

// Bebaskan lock file sesi PHP segera agar tab/menu lain tidak terkunci selama scan/reconcile
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$action = $_REQUEST['action'] ?? '';

// Master Plant Framas
$masterPlants = [
    'FRM-1' => ['name' => 'PT FRAMAS INDONESIA (Plant 1 Kenari / Sulawesi MM2100)', 'short' => 'Plant 1 MM2100', 'color' => '#1890ff'],
    'FRM-2' => ['name' => 'PT FRAMAS INDONESIA (Plant 2 Kenari Delta Silicon 5)', 'short' => 'Plant 2 DS5', 'color' => '#722ed1'],
    'FRM-3' => ['name' => 'PT FRAMAS INDONESIA (Plant 3 Ramin Delta Silicon 6)', 'short' => 'Plant 3 DS6', 'color' => '#fa8c16'],
    'PDPLB' => ['name' => 'PT FRAMAS INDONESIA (PLB MM2100 Blok O-1-2)', 'short' => 'PLB MM2100', 'color' => '#13c2c2']
];

// =========================================================================
// 1. AJAX: SCAN DOKUMEN & AUDIT LOKASI PLANT
// =========================================================================
if ($action === 'scan') {
    header('Content-Type: application/json; charset=utf-8');

    $filterCurrentCmp = trim($_GET['current_cmp'] ?? '');
    $filterTargetCmp  = trim($_GET['target_cmp'] ?? '');
    $filterStatus     = trim($_GET['status_filter'] ?? 'mismatch_only'); // mismatch_only, valid_only, bc27_internal, all
    $filterDoc        = trim($_GET['kode_dokumen'] ?? '');
    $filterPeriode    = trim($_GET['periode'] ?? '');
    $filterTgl1       = trim($_GET['tgl_awal'] ?? '');
    $filterTgl2       = trim($_GET['tgl_akhir'] ?? '');
    $search           = trim($_GET['q'] ?? '');

    $where = ["h.nomor_aju != ''", "(h.user_id != 'CEISA_PORTAL' OR h.user_id IS NULL OR h.user_id = '')"];

    if (!empty($filterCurrentCmp)) {
        $where[] = "h.cmp_id = '" . $koneksi->real_escape_string($filterCurrentCmp) . "'";
    }
    if (!empty($filterDoc)) {
        if ($filterDoc === '27IN') {
            $where[] = "(h.kode_dokumen = '27IN' OR (h.kode_dokumen = '27' AND h.kode_jenis_prosedur = '1'))";
        } else {
            $where[] = "h.kode_dokumen = '" . $koneksi->real_escape_string($filterDoc) . "'";
        }
    }

    if (!empty($filterTgl1) && !empty($filterTgl2)) {
        $t1 = $koneksi->real_escape_string($filterTgl1);
        $t2 = $koneksi->real_escape_string($filterTgl2);
        $where[] = "((h.tanggal_pernyataan >= '$t1' AND h.tanggal_pernyataan <= '$t2') OR (h.tanggal_daftar >= '$t1' AND h.tanggal_daftar <= '$t2'))";
    } elseif (!empty($filterPeriode)) {
        $per = $koneksi->real_escape_string($filterPeriode);
        $where[] = "(h.tanggal_pernyataan LIKE '$per%' OR h.tanggal_daftar LIKE '$per%')";
    }

    $whereSql = implode(' AND ', $where);

    $sql = "
        SELECT 
            h.cmp_id, 
            h.nomor_aju, 
            h.kode_dokumen, 
            h.nomor_daftar, 
            h.tanggal_daftar, 
            h.tanggal_pernyataan,
            IFNULL(h.kode_valuta, 'IDR') AS kode_valuta,
            IFNULL(h.bruto, 0) AS bruto,
            IFNULL(c.nama_entitas, '-') AS nama_entitas,
            IFNULL(c.nomor_identitas, '') AS nomor_identitas,
            EXISTS(SELECT 1 FROM bc_ceisa_aju_posted p WHERE p.nomor_aju = h.nomor_aju) AS is_posted,
            EXISTS(SELECT 1 FROM bc_1ab2 it WHERE it.nomor_aju = h.nomor_aju) AS in_it_inv
        FROM bc_ceisa_header h
        LEFT JOIN (
            SELECT cmp_id, nomor_aju, MIN(nama_entitas) AS nama_entitas, MIN(nomor_identitas) AS nomor_identitas
            FROM bc_ceisa_entitas
            WHERE kode_entitas IN ('5', '6', '8', '9', '7', '3')
            GROUP BY cmp_id, nomor_aju
        ) c ON h.cmp_id = c.cmp_id AND h.nomor_aju = c.nomor_aju
        WHERE $whereSql
        ORDER BY h.tanggal_pernyataan DESC, h.nomor_aju DESC
    ";

    $res = $koneksi->query($sql);
    $headers = [];
    $ajus = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $headers[] = $r;
            if (!empty($r['nomor_aju'])) $ajus[] = $r['nomor_aju'];
        }
    }

    // Batch fetching entitas & acuan bc_1ab2 untuk penentuan plant akurat
    $entitasByAju = [];
    $uniqueAjus = array_values(array_unique($ajus));
    $ab2ByAju = getBc1ab2PlantsMap($koneksi, $uniqueAjus);
    if (!empty($uniqueAjus)) {
        $chunks = array_chunk($uniqueAjus, 400);
        foreach ($chunks as $chunk) {
            $escChunk = array_map(function($a) use ($koneksi) { return "'" . $koneksi->real_escape_string($a) . "'"; }, $chunk);
            $qEnt = $koneksi->query("SELECT nomor_aju, kode_entitas, nama_entitas, alamat_entitas, nomor_ijin_entitas 
                                      FROM bc_ceisa_entitas 
                                      WHERE nomor_aju IN (" . implode(',', $escChunk) . ")");
            if ($qEnt) {
                while ($e = $qEnt->fetch_assoc()) {
                    $entitasByAju[$e['nomor_aju']][] = $e;
                }
            }
        }
    }

    // Inisialisasi Matriks Silang
    $plantKeys = ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'];
    $matrix = [];
    foreach ($plantKeys as $rPlant) {
        foreach ($plantKeys as $cPlant) {
            $matrix[$rPlant][$cPlant] = 0;
        }
    }

    $summary = [
        'total_scanned'        => count($headers),
        'total_valid'          => 0,
        'total_mismatch'       => 0,
        'total_bc27_internal'  => 0,
        'total_it_inv'         => 0,
        'total_posted'         => 0
    ];

    $records = [];
    $searchLower = strtolower($search);

    foreach ($headers as $h) {
        $ents = $entitasByAju[$h['nomor_aju']] ?? [];
        $ab2Plants = $ab2ByAju[$h['nomor_aju']] ?? [];
        $resPlant = resolveDocumentPlant($h['nomor_aju'], $h['kode_dokumen'], $h['cmp_id'], $ents, $ab2Plants);

        $curPlant = strtoupper(trim($h['cmp_id']));
        $tgtPlant = $resPlant['plant'];
        $isMis    = $resPlant['is_mismatch'];
        $isBc27Int = (strpos($resPlant['reason'], 'Internal') !== false || ($h['kode_dokumen'] == '27' && strpos($resPlant['reason'], 'Pengirim') !== false && in_array($curPlant, $plantKeys)));

        if ($isMis) {
            $summary['total_mismatch']++;
            if (isset($matrix[$curPlant][$tgtPlant])) {
                $matrix[$curPlant][$tgtPlant]++;
            }
        } else {
            $summary['total_valid']++;
        }

        if ($isBc27Int) {
            $summary['total_bc27_internal']++;
        }
        if ($h['in_it_inv']) $summary['total_it_inv']++;
        if ($h['is_posted']) $summary['total_posted']++;

        // Filter berdasarkan status
        if ($filterStatus === 'mismatch_only' && !$isMis) continue;
        if ($filterStatus === 'valid_only' && $isMis) continue;
        if ($filterStatus === 'bc27_internal' && !$isBc27Int) continue;

        // Filter target plant
        if (!empty($filterTargetCmp) && $tgtPlant !== $filterTargetCmp) continue;

        // Search text
        if (!empty($searchLower)) {
            $haystack = strtolower($h['nomor_aju'] . ' ' . $h['nomor_daftar'] . ' ' . $h['nama_entitas'] . ' ' . $h['nomor_identitas']);
            if (strpos($haystack, $searchLower) === false) continue;
        }

        $records[] = [
            'nomor_aju'          => $h['nomor_aju'],
            'kode_dokumen'       => $h['kode_dokumen'],
            'nomor_daftar'       => $h['nomor_daftar'] ?: '-',
            'tanggal_daftar'     => $h['tanggal_daftar'] ? substr($h['tanggal_daftar'], 0, 10) : '-',
            'tanggal_pernyataan' => $h['tanggal_pernyataan'] ? substr($h['tanggal_pernyataan'], 0, 10) : '-',
            'current_cmp'        => $curPlant,
            'target_cmp'         => $tgtPlant,
            'target_ab'          => $resPlant['ab'],
            'is_mismatch'        => $isMis ? 1 : 0,
            'reason'             => $resPlant['reason'],
            'nama_entitas'       => $h['nama_entitas'],
            'nomor_identitas'    => $h['nomor_identitas'],
            'kode_valuta'        => $h['kode_valuta'],
            'bruto'              => (float)$h['bruto'],
            'is_posted'          => (int)$h['is_posted'] > 0,
            'in_it_inv'          => (int)$h['in_it_inv'] > 0
        ];
    }

    echo json_encode([
        'status'  => 'OK',
        'summary' => $summary,
        'matrix'  => $matrix,
        'count'   => count($records),
        'data'    => $records
    ]);
    exit;
}

// =========================================================================
// 2. AJAX: REVISI LOKASI PLANT DOKUMEN TUNGGAL
// =========================================================================
if ($action === 'reassign_plant') {
    header('Content-Type: application/json; charset=utf-8');
    $nomor_aju  = trim($_REQUEST['nomor_aju'] ?? '');
    $target_cmp = strtoupper(trim($_REQUEST['target_cmp'] ?? ''));

    if (empty($nomor_aju)) {
        echo json_encode(['status' => false, 'message' => 'Nomor AJU tidak boleh kosong.']);
        exit;
    }
    if (empty($target_cmp)) {
        echo json_encode(['status' => false, 'message' => 'Plant tujuan tidak boleh kosong.']);
        exit;
    }

    $old_cmp    = strtoupper(trim($_REQUEST['old_cmp'] ?? ($_REQUEST['current_cmp'] ?? '')));
    $res = reassignDocumentPlant($koneksi, $nomor_aju, $target_cmp, $old_cmp);
    echo json_encode($res);
    exit;
}

// =========================================================================
// 3. AJAX: REVISI MASSAL TERPILIH (BATCH REASSIGN)
// =========================================================================
if ($action === 'reassign_batch') {
    header('Content-Type: application/json; charset=utf-8');
    $items = $_POST['items'] ?? [];
    if (empty($items) || !is_array($items)) {
        echo json_encode(['status' => false, 'message' => 'Tidak ada dokumen yang dipilih.']);
        exit;
    }

    $success = 0;
    $errors = [];
    foreach ($items as $it) {
        $aju = trim($it['nomor_aju'] ?? '');
        $tgt = strtoupper(trim($it['target_cmp'] ?? ''));
        $old = strtoupper(trim($it['current_cmp'] ?? ($it['old_cmp'] ?? '')));
        if (!empty($aju) && !empty($tgt)) {
            $r = reassignDocumentPlant($koneksi, $aju, $tgt, $old);
            if ($r['status']) {
                $success++;
            } else {
                $errors[] = "$aju: " . ($r['message'] ?? 'Gagal');
            }
        }
    }

    echo json_encode([
        'status'  => true,
        'total'   => count($items),
        'success' => $success,
        'errors'  => $errors,
        'message' => "Berhasil merevisi $success dari " . count($items) . " dokumen terpilih."
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laporan Audit Validasi &amp; Rekonsiliasi Lokasi Plant — PT FRAMAS INDONESIA</title>
    
    <!-- Font & Icons (Mengikuti Master Data Barang) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&family=Source+Sans+Pro:wght@300;400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <link rel="stylesheet" href="/assets/ant_grid.css?v=<?= @filemtime(__DIR__ . '/assets/ant_grid.css') ?: '1' ?>">
    <script src="/assets/sweetalert2.all.min.js"></script>
    <script src="/assets/sweetalert-theme.js"></script>
    <script src="/assets/xlsx.full.min.js"></script>
    <script src="/assets/ant_grid.js?v=<?= @filemtime(__DIR__ . '/assets/ant_grid.js') ?: '1' ?>"></script>

    <script>
        (function() {
            var urlParams = new URLSearchParams(window.location.search);
            var theme = urlParams.get('theme') || localStorage.getItem('ceisa_theme') || 'light';
            document.documentElement.setAttribute('data-theme', theme);
            document.documentElement.style.colorScheme = theme;
        })();
    </script>

    <style>
        :root, html[data-theme='light'], body[data-theme='light'] {
            --bg-base: #f0f2f5;
            --bg-card: #ffffff;
            --bg-header: #fafafa;
            --bg-hover: #f0f7ff;
            --border-color: #e8e8e8;
            --border-light: #f0f0f0;
            --text-main: #262626;
            --text-muted: #8c8c8c;
            --primary: #1890ff;
            --primary-hover: #40a9ff;
            --danger: #ff4d4f;
            --success: #52c41a;
            --warning: #faad14;
            --table-hover: #f0f7ff;
            --table-head-bg: #fafafa;
            --bg-input: #ffffff;
            --border-input: #d9d9d9;
            --app-font: 'Poppins', 'Source Sans Pro', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            color-scheme: light;
        }

        [data-theme='dark'], html[data-theme='dark'], body[data-theme='dark'] {
            --bg-base: #141414;
            --bg-card: #1f1f1f;
            --bg-header: #1d1d1d;
            --bg-hover: #262638;
            --border-color: #303030;
            --border-light: #303030;
            --text-main: rgba(255, 255, 255, 0.85);
            --text-muted: rgba(255, 255, 255, 0.45);
            --primary: #177ddc;
            --primary-hover: #1890ff;
            --danger: #a61d24;
            --success: #49aa19;
            --warning: #d89614;
            --table-hover: #262638;
            --table-head-bg: #1d1d1d;
            --bg-input: #141414;
            --border-input: #434343;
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
            font-family: var(--app-font);
            background-color: var(--bg-base);
            color: var(--text-main);
            font-size: 10.5px;
            line-height: 1.45;
            padding: 6px 10px;
            -webkit-font-smoothing: antialiased;
        }

        /* ANT CARD WRAPPER (Identik Master Barang) */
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
        .ant-toolbar {
            display: flex;
            align-items: center;
            gap: 4px;
            flex-wrap: wrap;
        }

        /* BUTTONS (Identik Master Barang: height 22px, font 10px) */
        .ant-btn {
            font-family: inherit;
            font-size: 10px;
            height: 22px;
            padding: 0 7px;
            border-radius: 2px;
            border: 1px solid var(--border-color);
            background: var(--bg-card);
            color: var(--text-main);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-weight: 500;
            line-height: 1.4;
            transition: all 0.2s;
            text-decoration: none;
            white-space: nowrap;
        }
        .ant-btn:hover:not(:disabled) {
            color: var(--primary);
            border-color: var(--primary);
        }
        .ant-btn:disabled {
            opacity: 0.48;
            cursor: not-allowed;
        }
        .ant-btn-primary {
            background: var(--primary);
            border-color: var(--primary);
            color: #ffffff !important;
        }
        .ant-btn-primary:hover:not(:disabled) {
            background: var(--primary-hover);
            border-color: var(--primary-hover);
            color: #ffffff !important;
        }
        .ant-btn-danger {
            background: var(--danger);
            border-color: var(--danger);
            color: #ffffff !important;
        }
        .ant-btn-danger:hover:not(:disabled) {
            filter: brightness(1.08);
            color: #ffffff !important;
        }
        .ant-btn-sm {
            height: 18px;
            padding: 0 5px;
            font-size: 9px;
            border-radius: 2px;
        }

        /* KPI BADGES (Identik Master Barang) */
        .kpi-container {
            display: flex;
            gap: 6px;
            margin-bottom: 6px;
            flex-wrap: wrap;
            align-items: center;
        }
        .kpi-container .kpi-badge {
            background: var(--bg-base);
            border: 1px solid var(--border-color);
            border-radius: 3px;
            padding: 2.5px 8px;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 9.5px;
            cursor: pointer;
            user-select: none;
            transition: all 0.18s ease-in-out;
        }
        .kpi-container .kpi-badge:hover {
            border-color: var(--primary);
            background: rgba(24, 144, 255, 0.08);
            transform: translateY(-1px);
            box-shadow: 0 2px 5px rgba(0,0,0,0.06);
        }
        .kpi-container .kpi-badge.active {
            border-color: var(--primary) !important;
            background: rgba(24, 144, 255, 0.12) !important;
            box-shadow: 0 0 0 1.5px var(--primary);
        }
        .kpi-container .kpi-badge.active .kpi-title {
            color: var(--primary) !important;
            font-weight: 700;
        }
        .kpi-container .kpi-badge.active .kpi-val {
            font-weight: 800;
        }
        .kpi-container .kpi-badge.active::after {
            content: ' \2713';
            font-size: 9.5px;
            font-weight: 800;
            color: var(--primary);
            margin-left: 2px;
        }
        html[data-theme="dark"] .kpi-container .kpi-badge {
            background: #1f1f1f;
            border-color: #303030;
        }
        html[data-theme="dark"] .kpi-container .kpi-badge.active {
            border-color: #177ddc !important;
            background: rgba(23, 125, 220, 0.25) !important;
            box-shadow: 0 0 0 1.5px #177ddc;
        }
        .kpi-title { font-size: 9px; color: var(--text-muted); font-weight: 600; text-transform: uppercase; }
        .kpi-val { font-size: 11px; font-weight: 700; color: var(--text-main); }

        /* FILTER PANEL (Identik Master Barang) */
        .filter-panel {
            background: var(--bg-base);
            border: 1px solid var(--border-color);
            border-radius: 2px;
            padding: 5px 8px;
            margin-bottom: 6px;
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
            font-size: 10px;
        }
        .filter-item {
            display: flex;
            align-items: center;
            gap: 5px;
        }
        .filter-panel label, .filter-label {
            font-size: 9px;
            font-weight: 600;
            color: var(--text-muted);
            text-transform: uppercase;
            white-space: nowrap;
        }
        .form-control, .filter-control {
            font-family: inherit;
            font-size: 9.5px;
            height: 22px;
            padding: 1px 6px;
            border-radius: 2px;
            border: 1px solid var(--border-color);
            background: var(--bg-card);
            color: var(--text-main);
            outline: none;
        }
        .form-control:focus, .filter-control:focus {
            border-color: var(--primary);
        }

        /* MATRIX COMPACT PANEL */
        .matrix-section {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 3px;
            padding: 6px 8px;
            margin-bottom: 8px;
        }
        .matrix-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
            margin-bottom: 5px;
        }
        .matrix-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 10px;
        }
        .matrix-table th, .matrix-table td {
            border: 1px solid var(--border-color);
            padding: 3px 8px;
            text-align: center;
        }
        .matrix-table th {
            background: var(--table-head-bg);
            font-size: 9.5px;
            font-weight: 600;
            color: var(--text-main);
        }
        .matrix-cell-mismatch {
            background: rgba(255, 77, 79, 0.10);
            color: #cf1322;
            font-weight: 700;
            cursor: pointer;
            transition: background 0.15s;
        }
        [data-theme="dark"] .matrix-cell-mismatch {
            color: #ff7875;
        }
        .matrix-cell-mismatch:hover {
            background: rgba(255, 77, 79, 0.22);
            text-decoration: underline;
        }
        .matrix-cell-zero {
            color: var(--text-muted);
            opacity: 0.45;
        }

        /* GRID TABLE & TOOLBAR (Identik Master Barang + AntEnterpriseGrid) */
        .material-grid-wrapper {
            position: relative;
            display: flex;
            flex-direction: column;
            transition: all 0.2s ease;
        }
        .grid-toolbar-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
            margin-bottom: 5px;
        }
        .table-responsive {
            max-height: calc(100vh - 285px);
            min-height: 220px;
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
            border-bottom: 1px solid var(--border-color);
            padding: 4px 6px;
            font-size: 9.5px;
            font-weight: 600;
            white-space: nowrap;
            z-index: 2;
        }
        .ant-table td {
            padding: 3px 6px;
            border-bottom: 1px solid var(--border-color);
            white-space: nowrap;
            vertical-align: middle;
        }
        .ant-table tr:hover td {
            background-color: var(--table-hover);
        }
        .ant-table tr.row-mismatch td {
            background: rgba(255, 77, 79, 0.035);
        }
        table.ant-grid-table tbody tr.ant-grid-row-selected td,
        .table-responsive table tbody tr.ant-grid-row-selected td {
            background-color: rgba(24, 144, 255, 0.16) !important;
            font-weight: 600;
        }
        html[data-theme="dark"] table.ant-grid-table tbody tr.ant-grid-row-selected td,
        html[data-theme="dark"] .table-responsive table tbody tr.ant-grid-row-selected td {
            background-color: rgba(23, 125, 220, 0.28) !important;
        }

        /* MAXIMIZE GRID (Identik Master Barang) */
        .material-grid-wrapper.grid-maximized {
            position: fixed !important;
            inset: 0 !important;
            width: 100vw !important;
            height: 100vh !important;
            z-index: 999999 !important;
            background: var(--bg-card) !important;
            padding: 8px 12px !important;
            margin: 0 !important;
            display: flex !important;
            flex-direction: column !important;
            overflow: hidden !important;
        }
        .material-grid-wrapper.grid-maximized .grid-toolbar-bar {
            flex-shrink: 0 !important;
            padding-bottom: 6px !important;
            margin-bottom: 6px !important;
            border-bottom: 1px solid var(--border-color) !important;
        }
        .material-grid-wrapper.grid-maximized .table-responsive {
            flex: 1 1 auto !important;
            height: calc(100vh - 50px) !important;
            max-height: calc(100vh - 50px) !important;
        }

        /* TAGS & BADGES (Compact Master Barang scale) */
        .ant-tag {
            display: inline-block;
            padding: 1px 5px;
            font-size: 9px;
            border-radius: 2px;
            font-weight: 600;
            border: 1px solid transparent;
            white-space: nowrap;
        }
        .ant-tag-blue { background: rgba(24,144,255,0.12); color: #096dd9; border-color: rgba(24,144,255,0.3); }
        .ant-tag-green { background: rgba(82,196,26,0.12); color: #389e0d; border-color: rgba(82,196,26,0.3); }
        .ant-tag-red { background: rgba(255,77,79,0.12); color: #cf1322; border-color: rgba(255,77,79,0.3); }
        .ant-tag-gold { background: rgba(250,173,20,0.12); color: #d48806; border-color: rgba(250,173,20,0.3); }
        .ant-tag-purple { background: rgba(114,46,209,0.12); color: #531dab; border-color: rgba(114,46,209,0.3); }
        .ant-tag-cyan { background: rgba(19,194,194,0.12); color: #08979c; border-color: rgba(19,194,194,0.3); }
        [data-theme="dark"] .ant-tag-blue { color: #69c0ff; }
        [data-theme="dark"] .ant-tag-green { color: #95de64; }
        [data-theme="dark"] .ant-tag-red { color: #ff7875; }
        [data-theme="dark"] .ant-tag-gold { color: #ffd666; }
        [data-theme="dark"] .ant-tag-purple { color: #b37feb; }
        [data-theme="dark"] .ant-tag-cyan { color: #5cdbd3; }

        /* PRINT STYLES */
        @media print {
            body { background: #fff; padding: 0; font-size: 9pt; color: #000; }
            .no-print { display: none !important; }
            .ant-card, .matrix-section { border: none; box-shadow: none; padding: 0; }
            .table-responsive { max-height: none; overflow: visible; border: none; }
            .ant-table th, .ant-table td { border: 1px solid #999 !important; padding: 3px 5px !important; font-size: 8pt !important; }
            .matrix-table th, .matrix-table td { border: 1px solid #999; padding: 3px 5px; font-size: 8pt; }
            .print-signature { display: flex !important; justify-content: space-between; margin-top: 24px; page-break-inside: avoid; }
        }
    </style>
</head>
<body>

<div class="ant-card">
    <!-- CARD HEADER (Identik Master Data Barang) -->
    <div class="ant-card-head">
        <div class="ant-card-title">
            <i class="fa-solid fa-building-circle-check" style="color:var(--primary);"></i>
            Laporan Audit Validasi &amp; Rekonsiliasi Lokasi Plant
            <span style="font-size:10px; font-weight:normal; color:var(--text-muted);">(FRM-1 &bull; FRM-2 &bull; FRM-3 &bull; PDPLB)</span>
        </div>
        <div class="ant-toolbar no-print">
            <button type="button" class="ant-btn" onclick="toggleTheme()" title="Ubah Tema Gelap / Terang">
                <i class="fa-solid fa-circle-half-stroke"></i> Tema
            </button>
            <button type="button" class="ant-btn" onclick="exportToExcel()" title="Unduh Laporan Audit ke Excel (.xlsx)">
                <i class="fa-solid fa-file-excel" style="color:#107c41;"></i> Unduh Excel
            </button>
            <button type="button" class="ant-btn" onclick="window.print()" title="Cetak atau Simpan PDF">
                <i class="fa-solid fa-print" style="color:#1890ff;"></i> Cetak Laporan
            </button>
            <button type="button" class="ant-btn ant-btn-primary" onclick="loadAuditData()" title="Muat Ulang Analisis">
                <i class="fa-solid fa-rotate"></i> Scan Ulang
            </button>
        </div>
    </div>

    <!-- KPI BADGES (Compact Pill Bar identik Master Barang) -->
    <div class="kpi-container">
        <div class="kpi-badge" id="kpiCardAll" onclick="setAuditStatusFilter('all')" title="Tampilkan semua dokumen hasil scan">
            <i class="fa-solid fa-layer-group" style="color:var(--primary);"></i>
            <span class="kpi-title">Total Discan:</span>
            <span class="kpi-val" id="kpiTotal">0</span>
        </div>
        <div class="kpi-badge active" id="kpiCardMismatch" onclick="setAuditStatusFilter('mismatch_only')" style="border-left: 3px solid #cf1322;" title="Klik untuk filter hanya dokumen salah lokasi">
            <i class="fa-solid fa-triangle-exclamation" style="color:#cf1322;"></i>
            <span class="kpi-title">Salah Lokasi:</span>
            <span class="kpi-val" id="kpiMismatch" style="color:#cf1322;">0</span>
        </div>
        <div class="kpi-badge" id="kpiCardValid" onclick="setAuditStatusFilter('valid_only')" style="border-left: 3px solid #389e0d;" title="Klik untuk filter dokumen valid/tepat lokasi">
            <i class="fa-solid fa-circle-check" style="color:#389e0d;"></i>
            <span class="kpi-title">Valid / Tepat:</span>
            <span class="kpi-val" id="kpiValid" style="color:#389e0d;">0</span>
        </div>
        <div class="kpi-badge" id="kpiCardBc27" onclick="setAuditStatusFilter('bc27_internal')" style="border-left: 3px solid #722ed1;" title="Klik untuk filter dokumen BC 2.7 antar-plant">
            <i class="fa-solid fa-arrows-split-up-and-left" style="color:#722ed1;"></i>
            <span class="kpi-title">BC 2.7 Antar-Plant:</span>
            <span class="kpi-val" id="kpiBc27" style="color:#722ed1;">0</span>
        </div>
    </div>

    <!-- FILTER PANEL (Identik Master Barang) -->
    <div class="filter-panel no-print">
        <div class="filter-item">
            <label for="filterCurrentCmp">Asal:</label>
            <select id="filterCurrentCmp" class="form-control" style="width:112px;" onchange="loadAuditData()">
                <option value="">Semua Asal</option>
                <option value="FRM-1">FRM-1 (MM2100)</option>
                <option value="FRM-2">FRM-2 (Kenari DS5)</option>
                <option value="FRM-3">FRM-3 (Ramin DS6)</option>
                <option value="PDPLB">PDPLB (PLB)</option>
            </select>
        </div>

        <div class="filter-item">
            <label for="filterTargetCmp">Target:</label>
            <select id="filterTargetCmp" class="form-control" style="width:112px;" onchange="loadAuditData()">
                <option value="">Semua Target</option>
                <option value="FRM-1">FRM-1 (MM2100)</option>
                <option value="FRM-2">FRM-2 (Kenari DS5)</option>
                <option value="FRM-3">FRM-3 (Ramin DS6)</option>
                <option value="PDPLB">PDPLB (PLB)</option>
            </select>
        </div>

        <div class="filter-item">
            <label for="filterStatus">Status:</label>
            <select id="filterStatus" class="form-control" style="width:136px; font-weight:600;" onchange="syncKpiBadgeFromSelect(); loadAuditData();">
                <option value="mismatch_only" selected>⚠️ Salah Lokasi</option>
                <option value="all">Semua Status</option>
                <option value="valid_only">✅ Tepat / Valid</option>
                <option value="bc27_internal">🔄 BC 2.7 Antar-Plant</option>
            </select>
        </div>

        <div class="filter-item">
            <label for="filterDoc">Doc BC:</label>
            <select id="filterDoc" class="form-control" style="width:86px;" onchange="loadAuditData()">
                <option value="">Semua BC</option>
                <option value="40">BC 4.0</option>
                <option value="23">BC 2.3</option>
                <option value="27">BC 2.7</option>
                <option value="27IN">BC 2.7 IN</option>
                <option value="30">BC 3.0</option>
                <option value="25">BC 2.5</option>
                <option value="261">BC 2.6.1</option>
                <option value="262">BC 2.6.2</option>
                <option value="16">BC 1.6</option>
                <option value="28">BC 2.8</option>
                <option value="41">BC 4.1</option>
            </select>
        </div>

        <div class="filter-item">
            <label for="filterPeriode">Bulan:</label>
            <input type="month" id="filterPeriode" class="form-control" style="width:110px;" value="<?= date('Y-m') ?>" onchange="clearDateRange(); loadAuditData();">
        </div>

        <div class="filter-item">
            <label>Tgl:</label>
            <input type="date" id="filterTgl1" class="form-control" style="width:98px;" onchange="clearMonth(); loadAuditData();">
            <span style="font-size:9px; color:var(--text-muted);">s/d</span>
            <input type="date" id="filterTgl2" class="form-control" style="width:98px;" onchange="clearMonth(); loadAuditData();">
        </div>

        <div class="filter-item" style="flex:1; min-width:115px;">
            <label for="filterSearch">Cari:</label>
            <input type="text" id="filterSearch" class="form-control" style="flex:1; min-width:95px;" placeholder="AJU / Daftar / Mitra..." oninput="debounceSearch()">
        </div>

        <button type="button" class="ant-btn ant-btn-sm" onclick="resetFilter()" title="Reset Semua Filter">
            <i class="fa-solid fa-rotate-left"></i> Reset
        </button>
    </div>

    <!-- CROSS-PLANT MISPLACEMENT MATRIX -->
    <div class="matrix-section" id="matrixSection">
        <div class="matrix-head">
            <div style="font-weight:600; font-size:10.5px; display:flex; align-items:center; gap:6px;">
                <i class="fa-solid fa-table-cells-large" style="color:var(--primary);"></i> Matriks Silang Alokasi Dokumen (Cross-Plant Transfer Matrix)
            </div>
            <div style="display:flex; align-items:center; gap:8px;">
                <span style="font-size:9.5px; color:var(--text-muted);">* Klik angka merah untuk memfilter dokumen salah lokasi</span>
                <button type="button" class="ant-btn ant-btn-sm" id="btnToggleMatrix" onclick="toggleMatrixCollapse()">
                    <i class="fa-solid fa-chevron-up"></i> Sembunyikan
                </button>
            </div>
        </div>
        <div id="matrixTableWrap">
            <table class="matrix-table">
                <thead>
                    <tr>
                        <th style="text-align:left; width:175px;">Lokasi Saat Ini &darr; \ Seharusnya &rarr;</th>
                        <th>Ke FRM-1 (Plant 1)</th>
                        <th>Ke FRM-2 (Plant 2)</th>
                        <th>Ke FRM-3 (Plant 3)</th>
                        <th>Ke PDPLB (PLB)</th>
                        <th style="background:rgba(255,77,79,0.08); color:#cf1322; width:130px;">Total Salah di Plant</th>
                    </tr>
                </thead>
                <tbody id="matrixBody">
                    <tr><td colspan="6" style="padding:10px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Menghitung matriks alokasi plant...</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- MAIN DATA GRID (Menggunakan AntEnterpriseGrid Identik Master Barang) -->
    <div class="material-grid-wrapper" id="auditGridWrapper">
        <div class="grid-toolbar-bar no-print">
            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                <span style="font-weight:600; font-size:11px; display:flex; align-items:center; gap:5px;">
                    <i class="fa-solid fa-list-check" style="color:var(--primary);"></i> Rincian Dokumen Pabean
                </span>
                <span class="ant-tag ant-tag-blue" id="tagFilteredCount">0 Dokumen</span>
            </div>
            <div style="display:flex; gap:5px; align-items:center; flex-wrap:wrap;">
                <button type="button" class="ant-btn ant-btn-danger" id="btnBatchReassign" onclick="reassignSelectedRows()" disabled>
                    <i class="fa-solid fa-bolt"></i> Revisi Terpilih (<span id="countSelected">0</span>)
                </button>
                <button type="button" class="ant-btn ant-btn-danger" id="btnReassignAll" onclick="reassignAllFiltered()" style="font-weight:600;" disabled>
                    <i class="fa-solid fa-wand-magic-sparkles"></i> Revisi SEMUA Salah Lokasi
                </button>
                <button type="button" class="ant-btn" id="btnToggleMaxAuditGrid" onclick="toggleMaximizeAuditGrid()" title="Perbesar / Restore Tabel Grid (Fullscreen)">
                    <i class="fa-solid fa-maximize"></i> Perbesar Tabel
                </button>
            </div>
        </div>

        <div class="table-responsive">
            <table class="ant-table" id="tblAuditPlant">
                <thead>
                    <tr>
                        <th class="no-print" style="width:26px; text-align:center;">
                            <input type="checkbox" id="chkSelectAll" onchange="toggleSelectAll(this.checked)" title="Pilih Semua">
                        </th>
                        <th style="width:28px; text-align:center;">#</th>
                        <th style="width:54px; text-align:center;">BC</th>
                        <th style="width:185px;">Nomor AJU</th>
                        <th style="width:68px; text-align:center;">No. Daftar</th>
                        <th style="width:74px; text-align:center;">Tgl Daftar</th>
                        <th style="width:76px; text-align:center;">Tgl Dokumen</th>
                        <th style="min-width:140px;">Pemasok / Penerima (Mitra)</th>
                        <th style="width:66px; text-align:center;">Asal</th>
                        <th style="width:72px; text-align:center;">Target</th>
                        <th style="width:54px; text-align:center;">Arus</th>
                        <th style="min-width:145px;">Dasar / Indikator Validasi</th>
                        <th style="width:70px; text-align:center;">Status</th>
                        <th class="no-print" style="width:62px; text-align:center;">Aksi</th>
                    </tr>
                </thead>
                <tbody id="detailTbody">
                    <tr>
                        <td colspan="14" style="text-align:center; padding:25px; color:var(--text-muted);">
                            <i class="fa-solid fa-spinner fa-spin" style="font-size:15px; margin-bottom:6px; display:block; color:var(--primary);"></i>
                            Memindai database &amp; memvalidasi lokasi dokumen...
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- PRINT SIGNATURE AREA (PRINT ONLY) -->
    <div class="print-signature" style="display:none;">
        <div style="text-align:center; width:200px;">
            <p>Dibuat Oleh,</p>
            <br><br><br>
            <p><b>( <?= htmlspecialchars($sessionUser) ?> )</b><br>Staff Operasional BC</p>
        </div>
        <div style="text-align:center; width:200px;">
            <p>Diperiksa &amp; Diverifikasi,</p>
            <br><br><br>
            <p><b>( Supervisor Pabean )</b><br>Customs Compliance</p>
        </div>
    </div>

</div>

<script>
    let rawAuditData = [];
    let selectedAjus = new Set();
    let debounceTimer = null;

    const plantLabels = {
        'FRM-1': 'FRM-1 (Plant 1 Kenari MM2100)',
        'FRM-2': 'FRM-2 (Plant 2 Kenari DS5)',
        'FRM-3': 'FRM-3 (Plant 3 Ramin DS6)',
        'PDPLB': 'PDPLB (PLB MM2100)'
    };

    function escapeHtml(text) {
        if (!text) return '';
        return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function toggleTheme() {
        const cur = document.documentElement.getAttribute('data-theme') || 'light';
        const next = (cur === 'dark') ? 'light' : 'dark';
        document.documentElement.setAttribute('data-theme', next);
        localStorage.setItem('ceisa_theme', next);
    }

    function clearDateRange() {
        document.getElementById('filterTgl1').value = '';
        document.getElementById('filterTgl2').value = '';
    }

    function clearMonth() {
        document.getElementById('filterPeriode').value = '';
    }

    function debounceSearch() {
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(() => {
            loadAuditData();
        }, 300);
    }

    function syncKpiBadgeFromSelect() {
        const val = document.getElementById('filterStatus').value;
        const map = {
            'all': 'kpiCardAll',
            'mismatch_only': 'kpiCardMismatch',
            'valid_only': 'kpiCardValid',
            'bc27_internal': 'kpiCardBc27'
        };
        document.querySelectorAll('.kpi-container .kpi-badge').forEach(el => el.classList.remove('active'));
        if (map[val]) {
            const target = document.getElementById(map[val]);
            if (target) target.classList.add('active');
        }
    }

    function setAuditStatusFilter(statusVal) {
        document.getElementById('filterStatus').value = statusVal;
        syncKpiBadgeFromSelect();
        loadAuditData();
    }

    function toggleMatrixCollapse() {
        const wrap = document.getElementById('matrixTableWrap');
        const btn = document.getElementById('btnToggleMatrix');
        if (!wrap || !btn) return;
        const isHidden = (wrap.style.display === 'none');
        wrap.style.display = isHidden ? '' : 'none';
        btn.innerHTML = isHidden
            ? '<i class="fa-solid fa-chevron-up"></i> Sembunyikan'
            : '<i class="fa-solid fa-chevron-down"></i> Tampilkan';
    }

    function toggleMaximizeAuditGrid() {
        const wrapper = document.getElementById('auditGridWrapper');
        const btn = document.getElementById('btnToggleMaxAuditGrid');
        if (!wrapper || !btn) return;
        const isMax = wrapper.classList.toggle('grid-maximized');
        btn.innerHTML = isMax
            ? '<i class="fa-solid fa-minimize"></i> Kembalikan'
            : '<i class="fa-solid fa-maximize"></i> Perbesar Tabel';
        btn.classList.toggle('ant-btn-primary', isMax);
        if (window.auditPlantGrid && typeof window.auditPlantGrid.refresh === 'function') {
            setTimeout(() => window.auditPlantGrid.refresh(), 50);
        }
    }

    function resetFilter() {
        document.getElementById('filterCurrentCmp').value = '';
        document.getElementById('filterTargetCmp').value = '';
        document.getElementById('filterStatus').value = 'mismatch_only';
        document.getElementById('filterDoc').value = '';
        document.getElementById('filterPeriode').value = '<?= date('Y-m') ?>';
        document.getElementById('filterTgl1').value = '';
        document.getElementById('filterTgl2').value = '';
        document.getElementById('filterSearch').value = '';
        syncKpiBadgeFromSelect();
        loadAuditData();
    }

    async function loadAuditData() {
        const tbody = document.getElementById('detailTbody');
        tbody.innerHTML = '<tr><td colspan="14" style="text-align:center; padding:35px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin" style="font-size:18px; margin-bottom:8px; display:block; color:var(--primary);"></i>Memindai database &amp; memvalidasi lokasi dokumen...</td></tr>';
        
        selectedAjus.clear();
        updateSelectedUI();

        const params = new URLSearchParams({
            action: 'scan',
            current_cmp: document.getElementById('filterCurrentCmp').value,
            target_cmp: document.getElementById('filterTargetCmp').value,
            status_filter: document.getElementById('filterStatus').value,
            kode_dokumen: document.getElementById('filterDoc').value,
            periode: document.getElementById('filterPeriode').value,
            tgl_awal: document.getElementById('filterTgl1').value,
            tgl_akhir: document.getElementById('filterTgl2').value,
            q: document.getElementById('filterSearch').value
        });

        try {
            const res = await fetch(`plant_validation_report.php?${params.toString()}`);
            const json = await res.json();

            if (json.status !== 'OK') {
                tbody.innerHTML = `<tr><td colspan="14" style="text-align:center; padding:20px; color:#ff4d4f;">Gagal memuat data: ${json.message || 'Error'}</td></tr>`;
                return;
            }

            rawAuditData = json.data || [];
            renderKPI(json.summary || {});
            renderMatrix(json.matrix || {});
            renderTable(rawAuditData);

        } catch (err) {
            tbody.innerHTML = `<tr><td colspan="14" style="text-align:center; padding:20px; color:#ff4d4f;">Network Error: ${err.message}</td></tr>`;
        }
    }

    function renderKPI(s) {
        document.getElementById('kpiTotal').innerText = Number(s.total_scanned || 0).toLocaleString('id-ID');
        document.getElementById('kpiMismatch').innerText = Number(s.total_mismatch || 0).toLocaleString('id-ID');
        document.getElementById('kpiValid').innerText = Number(s.total_valid || 0).toLocaleString('id-ID');
        document.getElementById('kpiBc27').innerText = Number(s.total_bc27_internal || 0).toLocaleString('id-ID');
    }

    function renderMatrix(m) {
        const tbody = document.getElementById('matrixBody');
        const plants = ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'];
        let html = '';

        plants.forEach(cur => {
            let rowTotalWrong = 0;
            let cells = '';

            plants.forEach(tgt => {
                const count = (m[cur] && m[cur][tgt]) ? m[cur][tgt] : 0;
                if (cur !== tgt) {
                    rowTotalWrong += count;
                    if (count > 0) {
                        cells += `<td class="matrix-cell-mismatch" onclick="filterByMatrixPair('${cur}', '${tgt}')" title="Klik untuk melihat ${count} dokumen dari ${cur} yang seharusnya di ${tgt}">${count}</td>`;
                    } else {
                        cells += `<td class="matrix-cell-zero">0</td>`;
                    }
                } else {
                    cells += `<td style="background:var(--bg-header); color:var(--text-muted); font-size:10px;">-</td>`;
                }
            });

            const totalClass = rowTotalWrong > 0 ? 'color:#cf1322; font-weight:700; background:rgba(255,77,79,0.10);' : 'color:var(--text-muted);';
            html += `
                <tr>
                    <td style="text-align:left; font-weight:600;">${cur}</td>
                    ${cells}
                    <td style="${totalClass}">${rowTotalWrong}</td>
                </tr>
            `;
        });

        tbody.innerHTML = html;
    }

    function filterByMatrixPair(cur, tgt) {
        document.getElementById('filterCurrentCmp').value = cur;
        document.getElementById('filterTargetCmp').value = tgt;
        document.getElementById('filterStatus').value = 'mismatch_only';
        syncKpiBadgeFromSelect();
        loadAuditData();
    }

    function selectAuditRow(tr) {
        document.querySelectorAll('#tblAuditPlant tbody tr.ant-grid-row-selected').forEach(r => r.classList.remove('ant-grid-row-selected'));
        if (tr) tr.classList.add('ant-grid-row-selected');
    }

    function initOrRefreshAuditGrid() {
        if (typeof AntEnterpriseGrid === 'undefined') return;
        if (window.auditPlantGrid && typeof window.auditPlantGrid.refresh === 'function') {
            window.auditPlantGrid.refresh();
        } else {
            window.auditPlantGrid = new AntEnterpriseGrid('#tblAuditPlant', {
                gridId: 'plant_validation_audit_v1',
                enableSort: true,
                enableResize: true,
                enableContextMenu: true,
                enablePagination: false,
                skipCols: [0, 1, 13],
                exportTitle: 'Laporan_Audit_Lokasi_Plant',
                onEdit: (tr) => {
                    const btn = tr.querySelector('button[onclick*="executeReassign"], button[onclick*="promptMove"]');
                    if (btn) btn.click();
                }
            });
        }
    }

    function renderTable(data) {
        const tbody = document.getElementById('detailTbody');
        document.getElementById('tagFilteredCount').innerText = `${data.length} Dokumen`;

        const btnAll = document.getElementById('btnReassignAll');
        const mismatchRows = data.filter(r => r.is_mismatch === 1);
        if (btnAll) {
            btnAll.disabled = (mismatchRows.length === 0);
            btnAll.innerHTML = `<i class="fa-solid fa-wand-magic-sparkles"></i> Revisi SEMUA Salah Lokasi (${mismatchRows.length})`;
        }

        if (data.length === 0) {
            tbody.innerHTML = '<tr><td colspan="14" style="text-align:center; padding:25px; color:#52c41a; font-weight:600;"><i class="fa-solid fa-circle-check" style="font-size:14px; margin-right:6px;"></i> Tidak ada data dokumen yang cocok dengan kriteria filter.</td></tr>';
            initOrRefreshAuditGrid();
            return;
        }

        let html = '';
        data.forEach((r, idx) => {
            const isMis = (r.is_mismatch === 1);
            const rowClass = isMis ? 'row-mismatch' : '';
            const checked = selectedAjus.has(r.nomor_aju) ? 'checked' : '';

            let bcColor = 'ant-tag-blue';
            if (['40', '41'].includes(r.kode_dokumen)) bcColor = 'ant-tag-gold';
            else if (['27', '27IN'].includes(r.kode_dokumen)) bcColor = 'ant-tag-purple';
            else if (['30'].includes(r.kode_dokumen)) bcColor = 'ant-tag-cyan';

            const curTag = isMis ? `<span class="ant-tag ant-tag-red" style="font-weight:700;">${escapeHtml(r.current_cmp)}</span>` : `<span class="ant-tag ant-tag-green">${escapeHtml(r.current_cmp)}</span>`;
            const tgtTag = `<span class="ant-tag ant-tag-green" style="font-weight:700;">${escapeHtml(r.target_cmp)}</span>`;
            const ajuTag = isMis ? ` <span class="ant-tag ant-tag-red" style="font-size:9px; padding:0 3px;">⚠️ ${escapeHtml(r.target_cmp)}</span>` : '';

            let statBadges = [];
            if (r.is_posted) statBadges.push('<span class="ant-tag ant-tag-blue" style="font-size:9px;">H2H</span>');
            if (r.in_it_inv) statBadges.push('<span class="ant-tag ant-tag-green" style="font-size:9px;">IT-Inv</span>');
            if (statBadges.length === 0) statBadges.push('<span class="ant-tag" style="font-size:9px; color:var(--text-muted); border-color:var(--border-color);">Draft</span>');

            const arusBadge = (r.target_ab === 'A') ? '<span class="ant-tag ant-tag-cyan" title="Pemasukan (Inbound)">IN (A)</span>' : '<span class="ant-tag ant-tag-purple" title="Pengeluaran (Outbound)">OUT (B)</span>';

            html += `
                <tr class="${rowClass}" onclick="selectAuditRow(this)">
                    <td class="no-print" style="text-align:center;" onclick="event.stopPropagation();">
                        <input type="checkbox" class="chk-row" data-aju="${escapeHtml(r.nomor_aju)}" data-target="${escapeHtml(r.target_cmp)}" ${checked} onchange="onRowCheck(this, '${escapeHtml(r.nomor_aju)}')">
                    </td>
                    <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                    <td style="text-align:center;"><span class="ant-tag ${bcColor}">BC ${escapeHtml(r.kode_dokumen)}</span></td>
                    <td style="font-weight:600; color:var(--primary); font-family:monospace;">${escapeHtml(r.nomor_aju)}${ajuTag}</td>
                    <td style="text-align:center; font-family:monospace;">${escapeHtml(r.nomor_daftar)}</td>
                    <td style="text-align:center;">${escapeHtml(r.tanggal_daftar)}</td>
                    <td style="text-align:center;">${escapeHtml(r.tanggal_pernyataan)}</td>
                    <td title="${escapeHtml(r.nama_entitas)}" style="white-space:normal; line-height:1.3;">${escapeHtml(r.nama_entitas)}</td>
                    <td style="text-align:center;">${curTag}</td>
                    <td style="text-align:center;">${tgtTag}</td>
                    <td style="text-align:center;">${arusBadge}</td>
                    <td style="font-size:9.5px; white-space:normal; line-height:1.3;">${escapeHtml(r.reason)}</td>
                    <td style="text-align:center;">${statBadges.join(' ')}</td>
                    <td class="no-print" style="text-align:center;" onclick="event.stopPropagation();">
                        ${isMis ? `
                            <button type="button" class="ant-btn ant-btn-sm" style="color:#cf1322; border-color:#cf1322; font-weight:600;" onclick="executeReassign('${escapeHtml(r.nomor_aju)}', '${escapeHtml(r.target_cmp)}')">
                                Revisi
                            </button>
                        ` : `
                            <button type="button" class="ant-btn ant-btn-sm" onclick="promptMove('${escapeHtml(r.nomor_aju)}')">
                                Pindah
                            </button>
                        `}
                    </td>
                </tr>
            `;
        });

        tbody.innerHTML = html;
        initOrRefreshAuditGrid();
    }

    function onRowCheck(chk, aju) {
        if (chk.checked) {
            selectedAjus.add(aju);
        } else {
            selectedAjus.delete(aju);
        }
        updateSelectedUI();
    }

    function toggleSelectAll(checked) {
        const checkboxes = document.querySelectorAll('.chk-row');
        checkboxes.forEach(cb => {
            cb.checked = checked;
            const aju = cb.dataset.aju;
            if (checked) selectedAjus.add(aju);
            else selectedAjus.delete(aju);
        });
        updateSelectedUI();
    }

    function updateSelectedUI() {
        const cnt = selectedAjus.size;
        document.getElementById('countSelected').innerText = cnt;
        const btn = document.getElementById('btnBatchReassign');
        if (btn) btn.disabled = (cnt === 0);
    }

    async function executeReassign(nomor_aju, target_cmp) {
        if (!confirm(`Revisi dokumen AJU ${nomor_aju} ke plant ${target_cmp}? Seluruh data staging, posting, dan IT Inventory akan disinkronkan.`)) {
            return;
        }

        try {
            const formData = new FormData();
            formData.append('nomor_aju', nomor_aju);
            formData.append('target_cmp', target_cmp);

            const res = await fetch('plant_validation_report.php?action=reassign_plant', {
                method: 'POST',
                body: formData
            });
            const json = await res.json();

            if (json.status) {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: `Berhasil dipindahkan ke ${target_cmp}!`,
                    showConfirmButton: false,
                    timer: 2000
                });
                loadAuditData();
            } else {
                Swal.fire('Gagal', json.message || 'Gagal memindahkan dokumen', 'error');
            }
        } catch (err) {
            Swal.fire('Network Error', err.message, 'error');
        }
    }

    async function promptMove(nomor_aju) {
        const { value: targetPlant } = await Swal.fire({
            title: 'Pindahkan Dokumen ke Plant Lain',
            html: `<div style="font-size:12px; margin-bottom:10px; text-align:left;">Pilih plant tujuan untuk AJU: <b>${escapeHtml(nomor_aju)}</b></div>`,
            input: 'select',
            inputOptions: plantLabels,
            inputPlaceholder: '-- Pilih Plant Tujuan --',
            showCancelButton: true,
            confirmButtonText: 'Pindahkan',
            cancelButtonText: 'Batal',
            inputValidator: (value) => {
                if (!value) return 'Anda harus memilih plant tujuan!';
            }
        });

        if (targetPlant) {
            executeReassign(nomor_aju, targetPlant);
        }
    }

    async function reassignSelectedRows() {
        if (selectedAjus.size === 0) return;
        const items = [];
        selectedAjus.forEach(aju => {
            const row = rawAuditData.find(r => r.nomor_aju === aju);
            if (row) {
                items.push({ nomor_aju: row.nomor_aju, target_cmp: row.target_cmp });
            }
        });

        if (!confirm(`Apakah Anda yakin ingin memindahkan ${items.length} dokumen yang dipilih ke plant yang seharusnya?`)) {
            return;
        }

        try {
            const formData = new FormData();
            items.forEach((it, idx) => {
                formData.append(`items[${idx}][nomor_aju]`, it.nomor_aju);
                formData.append(`items[${idx}][target_cmp]`, it.target_cmp);
            });

            const res = await fetch('plant_validation_report.php?action=reassign_batch', {
                method: 'POST',
                body: formData
            });
            const json = await res.json();

            if (json.status) {
                Swal.fire('Revisi Berhasil', json.message, 'success');
                loadAuditData();
            } else {
                Swal.fire('Gagal', json.message || 'Gagal revisi batch', 'error');
            }
        } catch (err) {
            Swal.fire('Network Error', err.message, 'error');
        }
    }

    async function reassignAllFiltered() {
        const mismatches = rawAuditData.filter(r => r.is_mismatch === 1);
        if (mismatches.length === 0) return;

        if (!confirm(`Apakah Anda yakin ingin merevisi SEMUA ${mismatches.length} dokumen salah lokasi yang ada pada filter saat ini?`)) {
            return;
        }

        const items = mismatches.map(m => ({ nomor_aju: m.nomor_aju, target_cmp: m.target_cmp }));
        try {
            const formData = new FormData();
            items.forEach((it, idx) => {
                formData.append(`items[${idx}][nomor_aju]`, it.nomor_aju);
                formData.append(`items[${idx}][target_cmp]`, it.target_cmp);
            });

            const res = await fetch('plant_validation_report.php?action=reassign_batch', {
                method: 'POST',
                body: formData
            });
            const json = await res.json();

            if (json.status) {
                Swal.fire('Revisi Massal Berhasil', json.message, 'success');
                loadAuditData();
            } else {
                Swal.fire('Gagal', json.message || 'Gagal revisi massal', 'error');
            }
        } catch (err) {
            Swal.fire('Network Error', err.message, 'error');
        }
    }

    function exportToExcel() {
        if (rawAuditData.length === 0) {
            Swal.fire('Info', 'Tidak ada data dokumen untuk diekspor.', 'info');
            return;
        }

        const rows = [
            ['NO', 'JENIS BC', 'NOMOR AJU', 'NO DAFTAR', 'TGL DAFTAR', 'TGL AJU', 'MITRA / ENTITAS', 'LOKASI ASAL', 'LOKASI SEHARUSNYA', 'ARUS', 'STATUS LOKASI', 'DASAR / ALASAN VALIDASI', 'POSTED H2H', 'IT INVENTORY']
        ];

        rawAuditData.forEach((r, idx) => {
            rows.push([
                idx + 1,
                `BC ${r.kode_dokumen}`,
                r.nomor_aju,
                r.nomor_daftar,
                r.tanggal_daftar,
                r.tanggal_pernyataan,
                r.nama_entitas,
                r.current_cmp,
                r.target_cmp,
                r.target_ab === 'A' ? 'IN (A)' : 'OUT (B)',
                r.is_mismatch ? 'SALAH LOKASI' : 'VALID',
                r.reason,
                r.is_posted ? 'SUDAH' : 'BELUM',
                r.in_it_inv ? 'SUDAH' : 'BELUM'
            ]);
        });

        const ws = XLSX.utils.aoa_to_sheet(rows);
        const wb = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(wb, ws, 'Audit Lokasi Plant');

        const now = new Date().toISOString().slice(0, 10).replace(/-/g, '');
        XLSX.writeFile(wb, `Laporan_Audit_Lokasi_Plant_Framas_${now}.xlsx`);
    }

    // Load data otomatis saat pertama kali dibuka
    window.addEventListener('DOMContentLoaded', () => {
        loadAuditData();
    });
</script>

</body>
</html>
