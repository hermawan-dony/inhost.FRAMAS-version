<?php
/**
 * CEISA 4.0 - Public Read-Only Distinct Item Matrix Across All Plants (Tanpa Login)
 * File: material_distinct_matrix.php
 *
 * Menampilkan seluruh barang unik (DISTINCT KODE_BARANG) di tabel master bc_material
 * beserta matriks ketersediaannya pada 4 Plant PT Framas Indonesia:
 *   FRM-1 | FRM-2 | FRM-3 | PDPLB
 */
@ini_set('memory_limit', '512M');
@set_time_limit(180);
session_start();
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/includes/bc1ab2_stats_cache_helper.php';

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$action = $_REQUEST['action'] ?? '';
if (!empty($action) && !headers_sent() && strpos($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip') !== false && extension_loaded('zlib')) {
    if (!ob_get_level()) {
        @ob_start('ob_gzhandler');
    }
}

$theme = trim((string)($_GET['theme'] ?? ($_SESSION['theme'] ?? 'light')));
if (!in_array($theme, ['light', 'dark'], true)) $theme = 'light';

// -------------------------------------------------------------
// AJAX: LOAD DISTINCT MATRIX ACROSS ALL PLANTS
// -------------------------------------------------------------
if ($action === 'load_matrix') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        // Warna KLAS dari bc_tipe
        $klasColors = [];
        $qTipe = @$koneksi->query("SELECT tipe, r, g, b FROM bc_tipe");
        if ($qTipe) {
            while ($t = $qTipe->fetch_assoc()) {
                $tp = trim((string)($t['tipe'] ?? ''));
                if ($tp === '' || $tp === '-- SEMUA KLAS --') continue;
                $r = (isset($t['r']) && $t['r'] !== '') ? (int)$t['r'] : 100;
                $g = (isset($t['g']) && $t['g'] !== '') ? (int)$t['g'] : 116;
                $b = (isset($t['b']) && $t['b'] !== '') ? (int)$t['b'] : 139;
                $klasColors[strtolower($tp)] = [
                    'name' => $tp,
                    'rgb'  => "rgb($r,$g,$b)",
                    'bg'   => "rgba($r,$g,$b,0.12)",
                    'hex'  => sprintf('#%02x%02x%02x', $r, $g, $b),
                ];
            }
            $qTipe->free();
        }

        $sql = "SELECT
                    m.KODE_BARANG,
                    MAX(m.URAIAN) AS URAIAN,
                    MAX(m.MODEL) AS MODEL,
                    MAX(m.POS_TARIF) AS POS_TARIF,
                    MAX(m.KODE_SATUAN) AS KODE_SATUAN,
                    MAX(m.KLAS) AS KLAS,
                    MAX(CASE WHEN IFNULL(NULLIF(TRIM(m.AKTIF),''),'Y') <> 'N' THEN 'Y' ELSE 'N' END) AS AKTIF,
                    MAX(m.Old_KodeBarang) AS Old_KodeBarang,
                    GROUP_CONCAT(DISTINCT NULLIF(NULLIF(TRIM(m.LOKASI), ''), '-') ORDER BY m.LOKASI SEPARATOR ', ') AS LOKASI,
                    MAX(CASE WHEN m.cmp_id = 'FRM-1' THEN 1 ELSE 0 END) AS has_frm1,
                    MAX(CASE WHEN m.cmp_id = 'FRM-2' THEN 1 ELSE 0 END) AS has_frm2,
                    MAX(CASE WHEN m.cmp_id = 'FRM-3' THEN 1 ELSE 0 END) AS has_frm3,
                    MAX(CASE WHEN m.cmp_id = 'PDPLB' THEN 1 ELSE 0 END) AS has_pdplb,
                    COUNT(DISTINCT CASE WHEN m.cmp_id IN ('FRM-1','FRM-2','FRM-3','PDPLB') THEN m.cmp_id END) AS total_plant
                FROM bc_material m
                WHERE TRIM(IFNULL(m.KODE_BARANG, '')) <> ''
                GROUP BY m.KODE_BARANG
                ORDER BY m.KODE_BARANG ASC";

        $res = $koneksi->query($sql);
        if (!$res) {
            throw new Exception('Query error: ' . $koneksi->error);
        }

        $rows = [];
        $stats = [
            'total_distinct' => 0,
            'frm1'           => 0,
            'frm2'           => 0,
            'frm3'           => 0,
            'pdplb'          => 0,
            'multi_plant'    => 0,
            'all_four'       => 0,
            'single_plant'   => 0,
        ];
        $klasCounts = [];
        $deptCounts = [];

        while ($r = $res->fetch_assoc()) {
            $f1 = (int)$r['has_frm1'];
            $f2 = (int)$r['has_frm2'];
            $f3 = (int)$r['has_frm3'];
            $f4 = (int)$r['has_pdplb'];
            $tp = (int)$r['total_plant'];
            if ($tp === 0) {
                $tp = $f1 + $f2 + $f3 + $f4;
            }

            $klasVal = trim((string)($r['KLAS'] ?? ''));
            if ($klasVal === '' || $klasVal === '-') $klasVal = 'Unclassified';

            $lokVal = trim((string)($r['LOKASI'] ?? ''));

            $stats['total_distinct']++;
            if ($f1) $stats['frm1']++;
            if ($f2) $stats['frm2']++;
            if ($f3) $stats['frm3']++;
            if ($f4) $stats['pdplb']++;
            if ($tp >= 2) $stats['multi_plant']++;
            if ($tp >= 4) $stats['all_four']++;
            if ($tp === 1) $stats['single_plant']++;

            $klasCounts[$klasVal] = ($klasCounts[$klasVal] ?? 0) + 1;

            if ($lokVal === '' || $lokVal === '-') {
                $deptCounts['(No Dept)'] = ($deptCounts['(No Dept)'] ?? 0) + 1;
            } else {
                $parts = array_unique(array_filter(array_map('trim', explode(',', $lokVal))));
                foreach ($parts as $dp) {
                    if ($dp !== '' && $dp !== '-') {
                        $deptCounts[$dp] = ($deptCounts[$dp] ?? 0) + 1;
                    }
                }
            }

            $rows[] = [
                'k'  => (string)$r['KODE_BARANG'],
                'u'  => (string)($r['URAIAN'] ?? ''),
                'l'  => $lokVal,
                'm'  => (string)($r['MODEL'] ?? ''),
                'hs' => (string)($r['POS_TARIF'] ?? ''),
                's'  => (string)($r['KODE_SATUAN'] ?? 'PCE'),
                'kl' => $klasVal,
                'ak' => (string)($r['AKTIF'] ?? 'Y'),
                'o'  => (string)($r['Old_KodeBarang'] ?? ''),
                'p1' => $f1,
                'p2' => $f2,
                'p3' => $f3,
                'p4' => $f4,
                'tp' => $tp,
            ];
        }
        $res->free();

        arsort($klasCounts);
        arsort($deptCounts);

        $totalPlantRows = (int)($koneksi->query("SELECT COUNT(1) FROM bc_material")->fetch_row()[0] ?? 0);

        echo json_encode([
            'status'          => 'OK',
            'generated_at'    => date('Y-m-d H:i:s'),
            'total_raw_rows'  => $totalPlantRows,
            'stats'           => $stats,
            'klas_counts'     => $klasCounts,
            'dept_counts'     => $deptCounts,
            'klas_colors'     => $klasColors,
            'data'            => $rows,
        ], JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (\Throwable $e) {
        echo json_encode(['status' => 'ERROR', 'message' => $e->getMessage()]);
    }
    exit;
}

// -------------------------------------------------------------
// AJAX: FAST STATUS TRANSAKSI BC (bc_1ab2) VIA SUMMARY CACHE
// -------------------------------------------------------------
if ($action === 'load_bc_stats') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!function_exists('ensureFreshBc1ab2StatsCache') || !ensureFreshBc1ab2StatsCache($koneksi)) {
            throw new Exception('Failed to prepare bc_1ab2 stats cache.');
        }
        $sql = "SELECT
                    KODE_BARANG AS kb,
                    SUM(tx_cnt) AS cnt,
                    SUM(tx_in) AS cin,
                    SUM(tx_out) AS cout,
                    GROUP_CONCAT(DISTINCT NULLIF(cmp_id, '') ORDER BY cmp_id SEPARATOR ',') AS plants
                FROM bc_1ab2_kode_stats_cache
                GROUP BY KODE_BARANG
                ORDER BY NULL";
        $res = $koneksi->query($sql);
        if (!$res) {
            throw new Exception('Query error: ' . $koneksi->error);
        }
        $map = [];
        while ($r = $res->fetch_row()) {
            $kb = $r[0];
            if ($kb === '') continue;
            $map[$kb] = [
                'c'  => (int)$r[1],
                'in' => (int)$r[2],
                'ot' => (int)$r[3],
                'p'  => (string)($r[4] ?? ''),
            ];
        }
        $res->free();
        echo json_encode(['status' => 'OK', 'map' => $map], JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (\Throwable $e) {
        echo json_encode(['status' => 'ERROR', 'message' => $e->getMessage()]);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= htmlspecialchars($theme) ?>">
<head>
    <meta charset="UTF-8">
    <title>Distinct Item Master Matrix (All Plants) - PT Framas Indonesia</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
    <script>if (typeof XLSX === 'undefined') { document.write('<script src="/assets/xlsx.full.min.js"><\/script>'); }</script>
    <style>
        :root, html[data-theme="light"] {
            --bg-page: #f1f5f9;
            --bg-card: #ffffff;
            --bg-subtle: #f8fafc;
            --border-color: #e2e8f0;
            --text-main: #1e293b;
            --text-muted: #64748b;
            --primary: #1890ff;
            --primary-dark: #096dd9;
            --success: #52c41a;
            --warning: #faad14;
            --danger: #ff4d4f;
        }
        html[data-theme="dark"] {
            --bg-page: #0f172a;
            --bg-card: #1e293b;
            --bg-subtle: #0f172a;
            --border-color: #334155;
            --text-main: #f1f5f9;
            --text-muted: #94a3b8;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 14px 16px;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: var(--bg-page);
            color: var(--text-main);
            font-size: 12px;
        }
        .card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 10px;
            padding: 14px 16px;
            margin-bottom: 12px;
            box-shadow: 0 2px 6px rgba(15, 23, 42, 0.04);
        }
        .header-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
        }
        .page-title {
            margin: 0;
            font-size: 17px;
            font-weight: 800;
            display: flex;
            align-items: center;
            gap: 8px;
            color: var(--text-main);
        }
        .page-sub {
            margin: 3px 0 0 0;
            font-size: 11.5px;
            color: var(--text-muted);
        }
        .toolbar-controls {
            display: flex;
            align-items: center;
            gap: 7px;
            flex-wrap: wrap;
        }
        .lang-switcher {
            display: inline-flex;
            border: 1px solid var(--border-color);
            border-radius: 6px;
            overflow: hidden;
            background: var(--bg-subtle);
        }
        .lang-btn {
            border: none;
            background: transparent;
            padding: 5px 9px;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            color: var(--text-muted);
        }
        .lang-btn.active {
            background: #1890ff;
            color: #fff;
        }
        .ant-btn {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 6px 11px;
            font-size: 11.5px;
            font-weight: 600;
            border-radius: 6px;
            border: 1px solid var(--border-color);
            background: var(--bg-card);
            color: var(--text-main);
            cursor: pointer;
            transition: all 0.15s;
        }
        .ant-btn:hover { border-color: var(--primary); color: var(--primary); }
        .ant-btn-primary { background: #1890ff; border-color: #1890ff; color: #fff; }
        .ant-btn-primary:hover { background: #40a9ff; border-color: #40a9ff; color: #fff; }
        .ant-btn-success { background: #16a34a; border-color: #16a34a; color: #fff; }
        .ant-btn-success:hover { background: #15803d; border-color: #15803d; color: #fff; }
        .ant-btn:disabled { opacity: 0.55; cursor: not-allowed; }
        .form-control {
            height: 30px;
            padding: 4px 9px;
            border: 1px solid var(--border-color);
            border-radius: 6px;
            background: var(--bg-card);
            color: var(--text-main);
            font-size: 11.5px;
            outline: none;
        }
        .form-control:focus { border-color: #1890ff; box-shadow: 0 0 0 2px rgba(24, 144, 255, 0.15); }

        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(7, minmax(125px, 1fr));
            gap: 10px;
            margin-bottom: 12px;
        }
        @media (max-width: 1180px) {
            .kpi-grid { grid-template-columns: repeat(4, 1fr); }
        }
        @media (max-width: 680px) {
            .kpi-grid { grid-template-columns: repeat(2, 1fr); }
        }
        .kpi-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-left: 4px solid #1890ff;
            border-radius: 8px;
            padding: 10px 12px;
            cursor: pointer;
            transition: transform 0.12s, box-shadow 0.12s, border-color 0.12s;
        }
        .kpi-card:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.08);
        }
        .kpi-card.active {
            background: #f0f7ff;
            border-color: #1890ff;
            box-shadow: 0 0 0 2px rgba(24, 144, 255, 0.18);
        }
        .kpi-card.p1 { border-left-color: #1677ff; }
        .kpi-card.p2 { border-left-color: #52c41a; }
        .kpi-card.p3 { border-left-color: #722ed1; }
        .kpi-card.p4 { border-left-color: #fa8c16; }
        .kpi-card.multi { border-left-color: #13c2c2; }
        .kpi-card.all4 { border-left-color: #eb2f96; }
        .kpi-lbl { font-size: 10.5px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.3px; }
        .kpi-val { font-size: 20px; font-weight: 800; margin-top: 2px; font-variant-numeric: tabular-nums; }
        .kpi-sub { font-size: 10px; color: var(--text-muted); margin-top: 2px; }

        .klas-strip {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            align-items: center;
        }
        .klas-chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 9px;
            border-radius: 999px;
            border: 1px solid var(--border-color);
            background: var(--bg-subtle);
            font-size: 11px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.12s;
        }
        .klas-chip:hover { border-color: var(--primary); }
        .klas-chip.active {
            background: #1890ff !important;
            color: #fff !important;
            border-color: #1890ff !important;
        }
        .klas-chip.active .chip-cnt { background: rgba(255,255,255,0.22); color: #fff; }
        .chip-cnt {
            padding: 1px 6px;
            border-radius: 999px;
            background: rgba(15, 23, 42, 0.08);
            font-size: 10px;
            font-weight: 700;
        }

        .filter-bar {
            display: flex;
            flex-wrap: wrap;
            gap: 7px;
            align-items: center;
            margin-bottom: 10px;
        }
        .table-wrap {
            border: 1px solid var(--border-color);
            border-radius: 8px;
            overflow: auto;
            max-height: calc(100vh - 340px);
            min-height: 300px;
            background: var(--bg-card);
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11.5px;
        }
        th, td {
            padding: 6px 8px;
            border-bottom: 1px solid var(--border-color);
            border-right: 1px solid var(--border-color);
            vertical-align: middle;
        }
        th {
            position: sticky;
            top: 0;
            z-index: 3;
            background: var(--bg-subtle);
            font-weight: 700;
            color: var(--text-main);
            text-align: left;
            white-space: nowrap;
            cursor: pointer;
            user-select: none;
        }
        th:hover { background: #e2e8f0; }
        tbody tr:hover { background: rgba(24, 144, 255, 0.05); }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
        .check-ok { color: #52c41a; font-size: 14px; }
        .check-no { color: #cbd5e1; font-weight: 700; }
        .plant-badge {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 5px;
            font-size: 10.5px;
            font-weight: 700;
            background: #f0f5ff;
            color: #2f54eb;
            border: 1px solid #adc6ff;
            white-space: nowrap;
        }
        .plant-badge.all4 { background: #f6ffed; color: #237804; border-color: #95de64; }
        .dept-pill {
            display: inline-block;
            padding: 1px 6px;
            border-radius: 4px;
            font-size: 10px;
            font-weight: 600;
            background: rgba(24, 144, 255, 0.09);
            color: #0958d9;
            border: 1px solid rgba(24, 144, 255, 0.22);
            margin: 1px 2px 1px 0;
        }
        .klas-pill {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 4px;
            font-size: 10.5px;
            font-weight: 700;
            white-space: nowrap;
        }
        .bc-pill {
            display: inline-block;
            margin-left: 5px;
            padding: 1px 5px;
            border-radius: 4px;
            font-size: 9.5px;
            font-weight: 700;
        }
        .bc-yes { background: #f6ffed; color: #237804; border: 1px solid #b7eb8f; }
        .bc-no  { background: #fff7e6; color: #d46b08; border: 1px solid #ffd591; }
        .pagination-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 10px;
            font-size: 11.5px;
            color: var(--text-muted);
        }
        .print-only { display: none; }
        .print-kop { border-bottom: 2.5px double #0f172a; padding-bottom: 8px; margin-bottom: 10px; }
        .print-kop-top { display: flex; justify-content: space-between; align-items: flex-end; gap: 12px; }
        .print-sign-grid { display: none; margin-top: 20px; grid-template-columns: repeat(3, 1fr); gap: 20px; text-align: center; font-size: 9pt; }
        .print-sign-line { margin-top: 44px; border-top: 1px solid #333; padding-top: 4px; font-weight: 700; display: inline-block; min-width: 170px; }
        @page { size: A4 landscape; margin: 10mm; }
        @media print {
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
            body { background: #fff !important; color: #111 !important; padding: 0 !important; font-size: 8.5pt !important; }
            .no-print, .toolbar-controls, .filter-bar, .pagination-bar { display: none !important; }
            .print-only { display: block !important; }
            .card { border: none !important; box-shadow: none !important; padding: 0 !important; margin-bottom: 8px !important; }
            .kpi-grid { grid-template-columns: repeat(7, 1fr) !important; gap: 6px !important; }
            .table-wrap { max-height: none !important; overflow: visible !important; border: none !important; }
            table { font-size: 7.5pt !important; }
            th { position: static !important; background: #e2e8f0 !important; border: 1px solid #64748b !important; }
            td { border: 1px solid #94a3b8 !important; white-space: normal !important; word-break: break-word; }
            .print-sign-grid { display: grid !important; page-break-inside: avoid; }
        }
    </style>
</head>
<body class="notranslate" translate="no">

    <div class="print-only print-kop">
        <div class="print-kop-top">
            <div>
                <h2 style="font-size:15pt; font-weight:800; margin:0; color:#0f172a;">PT FRAMAS INDONESIA</h2>
                <div style="font-size:8.5pt; color:#475569;">MM2100 Industrial Estate (Plant 1 &amp; PDPLB) &bull; Delta Silicon 5 (Plant 2) &bull; Delta Silicon 6 (Plant 3)</div>
                <div style="font-size:9.5pt; font-weight:700; color:#1e40af; margin-top:3px;" data-i18n="print_title">DISTINCT ITEM MASTER MATRIX &mdash; ALL ITEMS, ALL PLANTS</div>
            </div>
            <div style="text-align:right; font-size:8pt; color:#334155;">
                <div><b data-i18n="print_dt">Print Date:</b> <?= date('Y-m-d H:i') ?></div>
                <div><b data-i18n="print_scope">Scope:</b> <span id="lblPrintFilter">ALL PLANTS / ALL ITEMS</span></div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="header-row">
            <div>
                <h1 class="page-title">
                    <i class="fa-solid fa-cubes" style="color:#1890ff;"></i>
                    <span data-i18n="page_title">Distinct Item Master Matrix (All Items, All Plants)</span>
                </h1>
                <p class="page-sub" data-i18n="page_sub">
                    Consolidated unique item catalog (DISTINCT KODE_BARANG) showing cross-plant registration across FRM-1, FRM-2, FRM-3, and PDPLB.
                </p>
            </div>
            <div class="toolbar-controls no-print">
                <div class="lang-switcher">
                    <button type="button" class="lang-btn" id="btnLangId" onclick="setLanguage('id')">🇮🇩 ID</button>
                    <button type="button" class="lang-btn active" id="btnLangEn" onclick="setLanguage('en')">🇬🇧 EN</button>
                </div>
                <button type="button" class="ant-btn" id="btnLoadBcTx" onclick="loadBcTxStats()">
                    <i class="fa-solid fa-file-shield" style="color:#1890ff;"></i>
                    <span data-i18n="btn_load_bc">Cek Status BC 1A/1B</span>
                </button>
                <button type="button" class="ant-btn ant-btn-primary" onclick="loadMatrixData()">
                    <i class="fa-solid fa-rotate"></i>
                    <span data-i18n="btn_reload">Refresh</span>
                </button>
                <button type="button" class="ant-btn" onclick="window.print()">
                    &#128424; <span data-i18n="btn_print">Print</span>
                </button>
                <button type="button" class="ant-btn ant-btn-success" onclick="exportMatrixExcel()">
                    <i class="fa-solid fa-file-excel"></i>
                    <span data-i18n="btn_export">Export Excel</span>
                </button>
            </div>
        </div>
    </div>

    <div class="kpi-grid">
        <div class="kpi-card active" data-plant-filter="ALL" onclick="selectPlantKpi('ALL')">
            <div class="kpi-lbl" data-i18n="kpi_total_distinct">Total Unique Items</div>
            <div class="kpi-val" id="kpiTotalDistinct">-</div>
            <div class="kpi-sub" id="kpiTotalRaw">-</div>
        </div>
        <div class="kpi-card p1" data-plant-filter="FRM-1" onclick="selectPlantKpi('FRM-1')">
            <div class="kpi-lbl">FRM-1</div>
            <div class="kpi-val" id="kpiFrm1" style="color:#1677ff;">-</div>
            <div class="kpi-sub" data-i18n="kpi_plant1_sub">Plant 1 / MM2100</div>
        </div>
        <div class="kpi-card p2" data-plant-filter="FRM-2" onclick="selectPlantKpi('FRM-2')">
            <div class="kpi-lbl">FRM-2</div>
            <div class="kpi-val" id="kpiFrm2" style="color:#389e0d;">-</div>
            <div class="kpi-sub" data-i18n="kpi_plant2_sub">Plant 2 / DS 5</div>
        </div>
        <div class="kpi-card p3" data-plant-filter="FRM-3" onclick="selectPlantKpi('FRM-3')">
            <div class="kpi-lbl">FRM-3</div>
            <div class="kpi-val" id="kpiFrm3" style="color:#722ed1;">-</div>
            <div class="kpi-sub" data-i18n="kpi_plant3_sub">Plant 3 / DS 6</div>
        </div>
        <div class="kpi-card p4" data-plant-filter="PDPLB" onclick="selectPlantKpi('PDPLB')">
            <div class="kpi-lbl">PDPLB</div>
            <div class="kpi-val" id="kpiPdplb" style="color:#d46b08;">-</div>
            <div class="kpi-sub" data-i18n="kpi_pdplb_sub">PLB MM2100</div>
        </div>
        <div class="kpi-card multi" data-plant-filter="MULTI" onclick="selectPlantKpi('MULTI')">
            <div class="kpi-lbl" data-i18n="kpi_multi">Multi-Plant (&ge; 2)</div>
            <div class="kpi-val" id="kpiMulti" style="color:#08979c;">-</div>
            <div class="kpi-sub" data-i18n="kpi_multi_sub">Shared across plants</div>
        </div>
        <div class="kpi-card all4" data-plant-filter="ALL4" onclick="selectPlantKpi('ALL4')">
            <div class="kpi-lbl" data-i18n="kpi_all4">All 4 Plants (4/4)</div>
            <div class="kpi-val" id="kpiAll4" style="color:#c41d7f;">-</div>
            <div class="kpi-sub" id="kpiSingleSub">-</div>
        </div>
    </div>

    <div class="card">
        <div class="klas-strip no-print" id="klasChipStrip" style="margin-bottom:10px;"></div>

        <div class="filter-bar no-print">
            <select id="fltPlantMode" class="form-control" onchange="onPlantSelectChange()">
                <option value="ALL" data-i18n="opt_p_all">All Plants (FRM-1..PDPLB)</option>
                <option value="FRM-1" data-i18n="opt_p_1">Registered in FRM-1</option>
                <option value="FRM-2" data-i18n="opt_p_2">Registered in FRM-2</option>
                <option value="FRM-3" data-i18n="opt_p_3">Registered in FRM-3</option>
                <option value="PDPLB" data-i18n="opt_p_4">Registered in PDPLB</option>
                <option value="MULTI" data-i18n="opt_p_multi">Shared Multi-Plant (&ge; 2 Plants)</option>
                <option value="ALL4" data-i18n="opt_p_all4">Present in All 4 Plants (4/4)</option>
                <option value="SINGLE" data-i18n="opt_p_single">Single Plant Only (1/4)</option>
            </select>

            <select id="fltKlas" class="form-control" onchange="applyFilters(true)">
                <option value="" data-i18n="opt_all_klas">All Classifications (KLAS)</option>
            </select>

            <select id="fltDept" class="form-control" onchange="applyFilters(true)">
                <option value="" data-i18n="opt_all_dept">All Departments</option>
            </select>

            <select id="fltAktif" class="form-control" onchange="applyFilters(true)">
                <option value="" data-i18n="opt_ak_all">All Active Status</option>
                <option value="Y" data-i18n="opt_ak_y">Active (Y)</option>
                <option value="N" data-i18n="opt_ak_n">Inactive Pre-2020 (N)</option>
            </select>

            <select id="fltBcStatus" class="form-control" onchange="applyFilters(true)" style="display:none;">
                <option value="" data-i18n="opt_bc_all">All BC Tx Status</option>
                <option value="YES" data-i18n="opt_bc_yes">Has BC 1A/1B Tx</option>
                <option value="NO" data-i18n="opt_bc_no">No BC Tx Yet</option>
            </select>

            <input type="text" id="fltSearch" class="form-control" style="flex:1; min-width:220px;" placeholder="Search Item Code, Description, Model, HS Code..." data-i18n-ph="ph_search" oninput="debouncedFilter()">

            <select id="fltPageSize" class="form-control" onchange="applyFilters(true)">
                <option value="100" selected>100 / page</option>
                <option value="250">250 / page</option>
                <option value="500">500 / page</option>
                <option value="1000">1,000 / page</option>
                <option value="all" data-i18n="opt_all_rows">All Filtered Rows</option>
            </select>

            <button type="button" class="ant-btn" onclick="resetFilters()">
                <i class="fa-solid fa-rotate-left"></i> <span data-i18n="btn_reset">Reset</span>
            </button>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th style="width:42px; text-align:center;" onclick="sortBy('idx')">#</th>
                        <th onclick="sortBy('k')"><span data-i18n="col_code">Item Code</span> <span class="sort-ind" id="srt-k"></span></th>
                        <th onclick="sortBy('u')"><span data-i18n="col_name">Item Description</span> <span class="sort-ind" id="srt-u"></span></th>
                        <th onclick="sortBy('l')"><span data-i18n="col_dept">Department</span> <span class="sort-ind" id="srt-l"></span></th>
                        <th onclick="sortBy('m')"><span data-i18n="col_model">Model / Type</span> <span class="sort-ind" id="srt-m"></span></th>
                        <th onclick="sortBy('hs')"><span data-i18n="col_hs">HS Code</span> <span class="sort-ind" id="srt-hs"></span></th>
                        <th onclick="sortBy('s')" style="text-align:center;"><span data-i18n="col_unit">Unit</span> <span class="sort-ind" id="srt-s"></span></th>
                        <th onclick="sortBy('kl')" style="text-align:center;"><span data-i18n="col_klas">Classification</span> <span class="sort-ind" id="srt-kl"></span></th>
                        <th onclick="sortBy('ak')" style="text-align:center; width:82px;"><span data-i18n="col_status">Status</span> <span class="sort-ind" id="srt-ak"></span></th>
                        <th onclick="sortBy('p1')" style="text-align:center; width:64px;">FRM-1 <span class="sort-ind" id="srt-p1"></span></th>
                        <th onclick="sortBy('p2')" style="text-align:center; width:64px;">FRM-2 <span class="sort-ind" id="srt-p2"></span></th>
                        <th onclick="sortBy('p3')" style="text-align:center; width:64px;">FRM-3 <span class="sort-ind" id="srt-p3"></span></th>
                        <th onclick="sortBy('p4')" style="text-align:center; width:64px;">PDPLB <span class="sort-ind" id="srt-p4"></span></th>
                        <th onclick="sortBy('tp')" style="text-align:center; width:96px;"><span data-i18n="col_tot_plant">Total Plant</span> <span class="sort-ind" id="srt-tp"></span></th>
                    </tr>
                </thead>
                <tbody id="tblBody">
                    <tr><td colspan="13" style="text-align:center; padding:26px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Loading distinct master items across all plants...</td></tr>
                </tbody>
            </table>
        </div>

        <div class="pagination-bar no-print">
            <div id="pageInfoText">Loading...</div>
            <div style="display:flex; gap:6px; align-items:center;" id="pageBtnBar"></div>
        </div>
    </div>

    <div class="print-sign-grid">
        <div><div data-i18n="sign_prep">Prepared By,</div><div class="print-sign-line">IT Inventory / System</div></div>
        <div><div data-i18n="sign_rev">Reviewed By,</div><div class="print-sign-line">EXIM / Warehouse Manager</div></div>
        <div><div data-i18n="sign_app">Acknowledged By,</div><div class="print-sign-line">Management / Indonesian Customs</div></div>
    </div>

    <script>
        const I18N = {
            en: {
                page_title: 'Distinct Item Master Matrix (All Items, All Plants)',
                page_sub: 'Consolidated unique item catalog (DISTINCT KODE_BARANG) showing registration across FRM-1, FRM-2, FRM-3, and PDPLB.',
                print_title: 'DISTINCT ITEM MASTER MATRIX — ALL ITEMS, ALL PLANTS',
                print_dt: 'Print Date:',
                print_scope: 'Active Scope:',
                btn_load_bc: 'Check BC 1A/1B Status',
                btn_bc_loaded: 'BC 1A/1B Status Loaded',
                btn_reload: 'Refresh',
                btn_print: 'Print',
                btn_export: 'Export Excel',
                btn_reset: 'Reset',
                kpi_total_distinct: 'Total Unique Items',
                kpi_plant1_sub: 'Plant 1 / MM2100',
                kpi_plant2_sub: 'Plant 2 / DS 5',
                kpi_plant3_sub: 'Plant 3 / DS 6',
                kpi_pdplb_sub: 'PLB MM2100',
                kpi_multi: 'Multi-Plant (≥ 2)',
                kpi_multi_sub: 'Shared across ≥ 2 plants',
                kpi_all4: 'All 4 Plants (4/4)',
                opt_p_all: 'All Plants (FRM-1..PDPLB)',
                opt_p_1: 'Registered in FRM-1',
                opt_p_2: 'Registered in FRM-2',
                opt_p_3: 'Registered in FRM-3',
                opt_p_4: 'Registered in PDPLB',
                opt_p_multi: 'Shared Multi-Plant (≥ 2 Plants)',
                opt_p_all4: 'Present in All 4 Plants (4/4)',
                opt_p_single: 'Single Plant Only (1/4)',
                opt_all_klas: 'All Classifications (KLAS)',
                opt_all_dept: 'All Departments',
                opt_ak_all: 'All Active Status',
                opt_ak_y: 'Active (Y)',
                opt_ak_n: 'Inactive Pre-2020 (N)',
                opt_bc_all: 'All BC Tx Status',
                opt_bc_yes: 'Has BC 1A/1B Tx',
                opt_bc_no: 'No BC Tx Yet',
                opt_all_rows: 'All Filtered Rows',
                ph_search: 'Search Item Code, Description, Model, HS Code...',
                col_code: 'Item Code',
                col_name: 'Item Description',
                col_dept: 'Department',
                col_model: 'Model / Type',
                col_hs: 'HS Code',
                col_unit: 'Unit',
                col_klas: 'Classification',
                col_status: 'Status',
                col_tot_plant: 'Total Plant',
                all_klas_chip: 'All KLAS',
                empty_rows: 'No matching items found for current filters.',
                sign_prep: 'Prepared By,',
                sign_rev: 'Reviewed By,',
                sign_app: 'Acknowledged By,'
            },
            id: {
                page_title: 'Matriks Master Barang Unik (Semua Barang, Semua Plant)',
                page_sub: 'Katalog barang unik (DISTINCT KODE_BARANG) lengkap beserta tanda registrasi di FRM-1, FRM-2, FRM-3, dan PDPLB.',
                print_title: 'MATRIKS MASTER BARANG UNIK (DISTINCT) — SEMUA BARANG, SEMUA PLANT',
                print_dt: 'Tanggal Cetak:',
                print_scope: 'Cakupan Filter:',
                btn_load_bc: 'Cek Status BC 1A/1B',
                btn_bc_loaded: 'Status BC 1A/1B Aktif',
                btn_reload: 'Muat Ulang',
                btn_print: 'Cetak',
                btn_export: 'Ekspor Excel',
                btn_reset: 'Reset',
                kpi_total_distinct: 'Total Kode Unik',
                kpi_plant1_sub: 'Plant 1 / MM2100',
                kpi_plant2_sub: 'Plant 2 / DS 5',
                kpi_plant3_sub: 'Plant 3 / DS 6',
                kpi_pdplb_sub: 'PLB MM2100',
                kpi_multi: 'Multi-Plant (≥ 2)',
                kpi_multi_sub: 'Ada di ≥ 2 plant',
                kpi_all4: 'Lengkap 4 Plant (4/4)',
                opt_p_all: 'Semua Plant (FRM-1..PDPLB)',
                opt_p_1: 'Terdaftar di FRM-1',
                opt_p_2: 'Terdaftar di FRM-2',
                opt_p_3: 'Terdaftar di FRM-3',
                opt_p_4: 'Terdaftar di PDPLB',
                opt_p_multi: 'Lintas Plant (≥ 2 Plant)',
                opt_p_all4: 'Lengkap 4 Plant (4/4)',
                opt_p_single: 'Hanya 1 Plant (1/4)',
                opt_all_klas: 'Semua Klasifikasi (KLAS)',
                opt_all_dept: 'Semua Departemen',
                opt_ak_all: 'Semua Status Aktif',
                opt_ak_y: 'Aktif (Y)',
                opt_ak_n: 'Non-Aktif Pre-2020 (N)',
                opt_bc_all: 'Semua Status Transaksi BC',
                opt_bc_yes: 'Ada Transaksi BC 1A/1B',
                opt_bc_no: 'Belum Ada Transaksi BC',
                opt_all_rows: 'Semua Baris Terfilter',
                ph_search: 'Cari Kode Barang, Uraian, Model, HS Code...',
                col_code: 'Kode Barang',
                col_name: 'Uraian Barang',
                col_dept: 'Departemen',
                col_model: 'Model / Tipe',
                col_hs: 'Kode HS',
                col_unit: 'Satuan',
                col_klas: 'Klasifikasi',
                col_status: 'Status',
                col_tot_plant: 'Total Plant',
                all_klas_chip: 'Semua KLAS',
                empty_rows: 'Tidak ada item barang yang cocok dengan filter.',
                sign_prep: 'Disiapkan Oleh,',
                sign_rev: 'Diperiksa Oleh,',
                sign_app: 'Diketahui Oleh,'
            }
        };

        let curLang = 'en';
        let matrixPayload = null;
        let allRows = [];
        let filteredRows = [];
        let bcTxMap = null;
        let curPage = 1;
        let sortField = 'k';
        let sortAsc = true;
        let debounceTimer = null;

        function t(key) {
            return (I18N[curLang] && I18N[curLang][key]) || I18N.en[key] || key;
        }

        function setLanguage(lang) {
            curLang = (lang === 'id') ? 'id' : 'en';
            document.getElementById('btnLangId').classList.toggle('active', curLang === 'id');
            document.getElementById('btnLangEn').classList.toggle('active', curLang === 'en');
            document.querySelectorAll('[data-i18n]').forEach(el => {
                el.textContent = t(el.dataset.i18n);
            });
            document.querySelectorAll('[data-i18n-ph]').forEach(el => {
                el.placeholder = t(el.dataset.i18nPh);
            });
            if (matrixPayload) {
                renderKlasChips();
                renderSummarySublabels();
                renderPage();
            }
        }

        function escapeHtml(s) {
            return String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        async function loadMatrixData() {
            const tbody = document.getElementById('tblBody');
            tbody.innerHTML = `<tr><td colspan="13" style="text-align:center; padding:26px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Loading distinct items...</td></tr>`;
            try {
                const res = await fetch('material_distinct_matrix.php?action=load_matrix');
                const json = await res.json();
                if (json.status !== 'OK') {
                    throw new Error(json.message || 'Failed to load matrix');
                }
                matrixPayload = json;
                allRows = (json.data || []).map(r => {
                    r._ku = (r.k || '').toUpperCase();
                    r._q = `${r.k || ''} ${r.u || ''} ${r.m || ''} ${r.hs || ''} ${r.o || ''}`.toLowerCase();
                    r._depts = (r.l && r.l !== '-') ? r.l.split(',').map(x => x.trim()).filter(Boolean) : [];
                    return r;
                });
                populateFilterDropdowns();
                renderKpis();
                renderKlasChips();
                applyFilters(true);
                if (!bcTxMap) {
                    loadBcTxStats(true);
                }
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="13" style="text-align:center; padding:24px; color:#cf1322; font-weight:700;">Error: ${escapeHtml(err.message)}</td></tr>`;
            }
        }

        function renderSummarySublabels() {
            if (!matrixPayload) return;
            const s = matrixPayload.stats;
            const rawTot = Number(matrixPayload.total_raw_rows || 0).toLocaleString('en-US');
            document.getElementById('kpiTotalRaw').textContent = (curLang === 'id')
                ? `${rawTot} baris per-plant (bc_material)`
                : `${rawTot} total plant rows (bc_material)`;
            document.getElementById('kpiSingleSub').textContent = (curLang === 'id')
                ? `${Number(s.single_plant || 0).toLocaleString('en-US')} item di 1 plant saja`
                : `${Number(s.single_plant || 0).toLocaleString('en-US')} items in 1 plant only`;
        }

        function renderKpis() {
            const s = matrixPayload.stats;
            document.getElementById('kpiTotalDistinct').textContent = Number(s.total_distinct || 0).toLocaleString('en-US');
            document.getElementById('kpiFrm1').textContent = Number(s.frm1 || 0).toLocaleString('en-US');
            document.getElementById('kpiFrm2').textContent = Number(s.frm2 || 0).toLocaleString('en-US');
            document.getElementById('kpiFrm3').textContent = Number(s.frm3 || 0).toLocaleString('en-US');
            document.getElementById('kpiPdplb').textContent = Number(s.pdplb || 0).toLocaleString('en-US');
            document.getElementById('kpiMulti').textContent = Number(s.multi_plant || 0).toLocaleString('en-US');
            document.getElementById('kpiAll4').textContent = Number(s.all_four || 0).toLocaleString('en-US');
            renderSummarySublabels();
        }

        function populateFilterDropdowns() {
            const fltKlas = document.getElementById('fltKlas');
            const prevK = fltKlas.value;
            let kHtml = `<option value="">${escapeHtml(t('opt_all_klas'))}</option>`;
            Object.entries(matrixPayload.klas_counts || {}).forEach(([kName, cnt]) => {
                kHtml += `<option value="${escapeHtml(kName)}">${escapeHtml(kName)} (${Number(cnt).toLocaleString('en-US')})</option>`;
            });
            fltKlas.innerHTML = kHtml;
            fltKlas.value = prevK;

            const fltDept = document.getElementById('fltDept');
            const prevD = fltDept.value;
            let dHtml = `<option value="">${escapeHtml(t('opt_all_dept'))}</option>`;
            Object.entries(matrixPayload.dept_counts || {}).forEach(([dName, cnt]) => {
                dHtml += `<option value="${escapeHtml(dName)}">${escapeHtml(dName)} (${Number(cnt).toLocaleString('en-US')})</option>`;
            });
            fltDept.innerHTML = dHtml;
            fltDept.value = prevD;
        }

        function renderKlasChips() {
            if (!matrixPayload) return;
            const strip = document.getElementById('klasChipStrip');
            const activeK = document.getElementById('fltKlas').value;
            const tot = matrixPayload.stats.total_distinct || 0;
            let html = `<button type="button" class="klas-chip ${activeK === '' ? 'active' : ''}" onclick="pickKlasChip('')">
                <span>${escapeHtml(t('all_klas_chip'))}</span>
                <span class="chip-cnt">${Number(tot).toLocaleString('en-US')}</span>
            </button>`;
            Object.entries(matrixPayload.klas_counts || {}).forEach(([kName, cnt]) => {
                const isAct = activeK === kName;
                html += `<button type="button" class="klas-chip ${isAct ? 'active' : ''}" onclick="pickKlasChip('${escapeHtml(kName).replace(/'/g, "\\'")}')">
                    <span>${escapeHtml(kName)}</span>
                    <span class="chip-cnt">${Number(cnt).toLocaleString('en-US')}</span>
                </button>`;
            });
            strip.innerHTML = html;
        }

        function pickKlasChip(k) {
            document.getElementById('fltKlas').value = k;
            renderKlasChips();
            applyFilters(true);
        }

        function selectPlantKpi(mode) {
            document.getElementById('fltPlantMode').value = mode;
            syncPlantKpiHighlight();
            applyFilters(true);
        }

        function onPlantSelectChange() {
            syncPlantKpiHighlight();
            applyFilters(true);
        }

        function syncPlantKpiHighlight() {
            const mode = document.getElementById('fltPlantMode').value;
            document.querySelectorAll('.kpi-card[data-plant-filter]').forEach(c => {
                c.classList.toggle('active', c.dataset.plantFilter === mode);
            });
        }

        function debouncedFilter() {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(() => applyFilters(true), 160);
        }

        function resetFilters() {
            document.getElementById('fltPlantMode').value = 'ALL';
            document.getElementById('fltKlas').value = '';
            document.getElementById('fltDept').value = '';
            const fltAkEl = document.getElementById('fltAktif');
            if (fltAkEl) fltAkEl.value = '';
            document.getElementById('fltBcStatus').value = '';
            document.getElementById('fltSearch').value = '';
            syncPlantKpiHighlight();
            renderKlasChips();
            applyFilters(true);
        }

        function sortBy(field) {
            if (field === 'idx') return;
            if (sortField === field) sortAsc = !sortAsc;
            else {
                sortField = field;
                sortAsc = true;
            }
            applyFilters(false);
        }

        function applyFilters(resetPage = true) {
            const pMode = document.getElementById('fltPlantMode').value;
            const klas  = document.getElementById('fltKlas').value;
            const dept  = document.getElementById('fltDept').value;
            const ak    = document.getElementById('fltAktif')?.value || '';
            const bcSt  = document.getElementById('fltBcStatus').value;
            const q     = document.getElementById('fltSearch').value.trim().toLowerCase();

            renderKlasChips();

            filteredRows = allRows.filter(r => {
                if (pMode === 'FRM-1' && !r.p1) return false;
                if (pMode === 'FRM-2' && !r.p2) return false;
                if (pMode === 'FRM-3' && !r.p3) return false;
                if (pMode === 'PDPLB' && !r.p4) return false;
                if (pMode === 'MULTI' && r.tp < 2) return false;
                if (pMode === 'ALL4' && r.tp < 4) return false;
                if (pMode === 'SINGLE' && r.tp !== 1) return false;

                if (klas && r.kl !== klas) return false;
                if (ak && String(r.ak || 'Y').toUpperCase() !== ak) return false;
                if (dept) {
                    if (dept === '(No Dept)') {
                        if (r._depts.length > 0) return false;
                    } else if (!r._depts.includes(dept)) {
                        return false;
                    }
                }
                if (bcTxMap && bcSt) {
                    const info = bcTxMap[r._ku];
                    const hasBc = info && info.c > 0;
                    if (bcSt === 'YES' && !hasBc) return false;
                    if (bcSt === 'NO' && hasBc) return false;
                }
                if (q && !r._q.includes(q)) return false;
                return true;
            });

            // Sort
            const dir = sortAsc ? 1 : -1;
            filteredRows.sort((a, b) => {
                const va = a[sortField];
                const vb = b[sortField];
                if (typeof va === 'number' && typeof vb === 'number') {
                    return (va - vb) * dir;
                }
                return String(va ?? '').localeCompare(String(vb ?? '')) * dir;
            });

            document.querySelectorAll('.sort-ind').forEach(el => el.textContent = '');
            const activeSrt = document.getElementById('srt-' + sortField);
            if (activeSrt) activeSrt.textContent = sortAsc ? '▲' : '▼';

            document.getElementById('lblPrintFilter').textContent =
                `Plant=${pMode}` + (klas ? ` | KLAS=${klas}` : '') + (dept ? ` | Dept=${dept}` : '') + (q ? ` | Search="${q}"` : '');

            if (resetPage) curPage = 1;
            renderPage();
        }

        function getKlasPillHtml(klas) {
            const kLow = (klas || '').toLowerCase();
            const cMap = (matrixPayload && matrixPayload.klas_colors) || {};
            const meta = cMap[kLow];
            if (meta) {
                return `<span class="klas-pill" style="background:${meta.bg}; color:${meta.hex}; border:1px solid ${meta.rgb};">${escapeHtml(klas)}</span>`;
            }
            return `<span class="klas-pill" style="background:#f1f5f9; color:#334155; border:1px solid #cbd5e1;">${escapeHtml(klas || 'Unclassified')}</span>`;
        }

        function renderDeptPills(lok) {
            if (!lok || lok === '-') return '<span style="color:#94a3b8;">-</span>';
            return lok.split(',').map(x => x.trim()).filter(Boolean)
                .map(d => `<span class="dept-pill">${escapeHtml(d)}</span>`).join('');
        }

        function renderPage() {
            const tbody = document.getElementById('tblBody');
            const total = filteredRows.length;
            if (total === 0) {
                tbody.innerHTML = `<tr><td colspan="14" style="text-align:center; padding:24px; color:var(--text-muted);">${escapeHtml(t('empty_rows'))}</td></tr>`;
                document.getElementById('pageInfoText').textContent = '0 items';
                document.getElementById('pageBtnBar').innerHTML = '';
                return;
            }

            const pgVal = document.getElementById('fltPageSize').value;
            const pageSize = (pgVal === 'all') ? total : Math.max(1, parseInt(pgVal, 10) || 100);
            const totalPages = Math.max(1, Math.ceil(total / pageSize));
            if (curPage > totalPages) curPage = totalPages;
            const start = (curPage - 1) * pageSize;
            const end = Math.min(total, start + pageSize);

            const checkIcon = `<i class="fa-solid fa-circle-check check-ok" title="Registered"></i>`;
            const dashIcon = `<span class="check-no">-</span>`;

            let html = '';
            for (let i = start; i < end; i++) {
                const r = filteredRows[i];
                let bcTag = '';
                if (bcTxMap) {
                    const info = bcTxMap[r._ku];
                    if (info && info.c > 0) {
                        bcTag = `<span class="bc-pill bc-yes" title="IN: ${info.in} | OUT: ${info.ot} (${escapeHtml(info.p)})">BC: ${info.c}</span>`;
                    } else {
                        bcTag = `<span class="bc-pill bc-no">New</span>`;
                    }
                }
                const isNonAktif = String(r.ak || 'Y').toUpperCase() === 'N';
                const akPill = isNonAktif
                    ? `<span class="klas-pill" style="background:#fff1f0; color:#cf1322; border:1px solid #ffa39e;">Non-Aktif</span>`
                    : `<span class="klas-pill" style="background:#f6ffed; color:#389e0d; border:1px solid #b7eb8f;">Aktif</span>`;
                const tpClass = r.tp >= 4 ? 'plant-badge all4' : 'plant-badge';
                html += `<tr>
                    <td style="text-align:center; color:var(--text-muted);">${i + 1}</td>
                    <td class="mono" style="font-weight:700; color:var(--primary-dark); white-space:nowrap;">${escapeHtml(r.k)}${bcTag}</td>
                    <td style="min-width:220px; font-weight:500;">${escapeHtml(r.u || '-')}</td>
                    <td>${renderDeptPills(r.l)}</td>
                    <td style="color:var(--text-muted);">${escapeHtml(r.m || '-')}</td>
                    <td class="mono">${escapeHtml(r.hs || '-')}</td>
                    <td style="text-align:center; font-weight:600;">${escapeHtml(r.s || 'PCE')}</td>
                    <td style="text-align:center;">${getKlasPillHtml(r.kl)}</td>
                    <td style="text-align:center;">${akPill}</td>
                    <td style="text-align:center;">${r.p1 ? checkIcon : dashIcon}</td>
                    <td style="text-align:center;">${r.p2 ? checkIcon : dashIcon}</td>
                    <td style="text-align:center;">${r.p3 ? checkIcon : dashIcon}</td>
                    <td style="text-align:center;">${r.p4 ? checkIcon : dashIcon}</td>
                    <td style="text-align:center;"><span class="${tpClass}">${r.tp} / 4 Plant</span></td>
                </tr>`;
            }
            tbody.innerHTML = html;

            document.getElementById('pageInfoText').textContent = (curLang === 'id')
                ? `Menampilkan ${(start + 1).toLocaleString('id-ID')}–${end.toLocaleString('id-ID')} dari ${total.toLocaleString('id-ID')} barang unik (Total Master: ${allRows.length.toLocaleString('id-ID')})`
                : `Showing ${(start + 1).toLocaleString('en-US')}–${end.toLocaleString('en-US')} of ${total.toLocaleString('en-US')} unique items (All Master: ${allRows.length.toLocaleString('en-US')})`;

            const bar = document.getElementById('pageBtnBar');
            if (totalPages <= 1) {
                bar.innerHTML = '';
                return;
            }
            bar.innerHTML = `
                <button type="button" class="ant-btn" ${curPage <= 1 ? 'disabled' : ''} onclick="goPage(1)">&laquo;</button>
                <button type="button" class="ant-btn" ${curPage <= 1 ? 'disabled' : ''} onclick="goPage(${curPage - 1})">&lsaquo;</button>
                <span style="font-weight:700; padding:0 6px;">${curPage} / ${totalPages}</span>
                <button type="button" class="ant-btn" ${curPage >= totalPages ? 'disabled' : ''} onclick="goPage(${curPage + 1})">&rsaquo;</button>
                <button type="button" class="ant-btn" ${curPage >= totalPages ? 'disabled' : ''} onclick="goPage(${totalPages})">&raquo;</button>
            `;
        }

        function goPage(p) {
            curPage = p;
            renderPage();
            document.querySelector('.table-wrap').scrollTop = 0;
        }

        async function loadBcTxStats(silent = false) {
            const btn = document.getElementById('btnLoadBcTx');
            btn.disabled = true;
            const oldHtml = btn.innerHTML;
            btn.innerHTML = `<i class="fa-solid fa-spinner fa-spin"></i> Loading bc_1ab2...`;
            try {
                const res = await fetch('material_distinct_matrix.php?action=load_bc_stats');
                const json = await res.json();
                if (json.status !== 'OK') throw new Error(json.message || 'Error');
                bcTxMap = json.map || {};
                document.getElementById('fltBcStatus').style.display = '';
                btn.innerHTML = `<i class="fa-solid fa-circle-check" style="color:#52c41a;"></i> <span data-i18n="btn_bc_loaded">${escapeHtml(t('btn_bc_loaded'))}</span>`;
                renderPage();
            } catch (err) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
                if (!silent) {
                    alert('Failed loading BC stats: ' + err.message);
                }
            }
        }

        function exportMatrixExcel() {
            if (!filteredRows || filteredRows.length === 0 || typeof XLSX === 'undefined') {
                alert('No rows to export.');
                return;
            }
            const header = ['#', 'Item Code', 'Item Description', 'Department', 'Model', 'HS Code', 'Unit', 'Classification', 'Status', 'FRM-1', 'FRM-2', 'FRM-3', 'PDPLB', 'Total Plant'];
            if (bcTxMap) header.push('BC 1A/1B Tx Count');

            const aoa = [header];
            filteredRows.forEach((r, idx) => {
                const row = [
                    idx + 1,
                    r.k,
                    r.u || '',
                    r.l || '',
                    r.m || '',
                    r.hs || '',
                    r.s || 'PCE',
                    r.kl || 'Unclassified',
                    String(r.ak || 'Y').toUpperCase() === 'N' ? 'Non-Aktif' : 'Aktif',
                    r.p1 ? 'YES' : '-',
                    r.p2 ? 'YES' : '-',
                    r.p3 ? 'YES' : '-',
                    r.p4 ? 'YES' : '-',
                    r.tp
                ];
                if (bcTxMap) {
                    const info = bcTxMap[r._ku];
                    row.push(info ? info.c : 0);
                }
                aoa.push(row);
            });

            const wb = XLSX.utils.book_new();
            const ws = XLSX.utils.aoa_to_sheet(aoa);
            XLSX.utils.book_append_sheet(wb, ws, 'Distinct Item Matrix');
            const today = new Date().toISOString().split('T')[0];
            XLSX.writeFile(wb, `Distinct_Item_Matrix_All_Plants_${today}.xlsx`);
        }

        document.addEventListener('DOMContentLoaded', () => {
            setLanguage('en');
            loadMatrixData();
        });
    </script>
</body>
</html>
