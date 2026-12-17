<?php
/**
 * CEISA 4.0 - Dashboard Persentase Host to Host (H2H) Tiap Bulan
 * Menghitung rasio dokumen AJU yang dikirim via H2H (asalData = 'S') vs Non-H2H (Portal/Upload) per bulan & per jenis dokumen BC.
 */
@ini_set('memory_limit', '256M');

require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/app_settings_helper.php';
require_once __DIR__ . '/datalogin.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$isAdmin = !empty($_SESSION['is_admin']) || (isset($_GET['is_admin']) && $_GET['is_admin'] === '1');
$sessionCmpId = $_SESSION['company_cmp_id'] ?? ($_SESSION['cmp_id'] ?? ($_GET['cmp_id'] ?? ''));

if (empty($sessionCmpId) && isset($koneksi) && $koneksi) {
    $httpHost = strtolower($_SERVER['HTTP_HOST'] ?? '');
    $parts = explode('.', $httpHost);
    if (count($parts) > 2) {
        $subCandidate = preg_replace('/[^a-zA-Z0-9_-]/', '', $parts[0]);
        if (!in_array($subCandidate, ['www', 'mail', 'cpanel', 'webmail', 'inhost'])) {
            $qSub = $koneksi->query("SELECT cmp_id FROM bc_ceisa_company WHERE LOWER(subdomain) = '{$koneksi->real_escape_string($subCandidate)}' AND is_active = 1 LIMIT 1");
            if ($qSub && $rSub = $qSub->fetch_assoc()) {
                $sessionCmpId = $rSub['cmp_id'];
                $_SESSION['company_cmp_id'] = $sessionCmpId;
            }
        }
    }
}
if (!empty($sessionCmpId)) {
    ceisa_switch_company_db($sessionCmpId);
}

$appSettings = function_exists('getAppSettings') ? getAppSettings($koneksi, $sessionCmpId) : [];

// Profil perusahaan & izin dokumen BC
$targetCompanyRoles = 'tpb';
$targetCompanyAllowedDocs = null;
$companies = [];
if (isset($koneksi) && $koneksi) {
    $resComp = @$koneksi->query("SELECT cmp_id, cmp_name, npwp, subdomain, IFNULL(company_roles, 'tpb') AS company_roles, allowed_docs FROM bc_ceisa_company WHERE cmp_id NOT IN ('SYSTEM','*') ORDER BY FIELD(cmp_id,'FRM-1','FRM-2','FRM-3','PDPLB'), cmp_name ASC");
    if ($resComp) {
        while ($r = $resComp->fetch_assoc()) {
            if ($r['cmp_id'] === $sessionCmpId || (!empty($r['subdomain']) && strcasecmp($r['subdomain'], (string)$sessionCmpId) === 0) || ($r['npwp'] === $sessionCmpId)) {
                $targetCompanyRoles = $r['company_roles'];
                $targetCompanyAllowedDocs = $r['allowed_docs'];
            }
            $companies[] = $r;
        }
    }
}

if (in_array($sessionCmpId, ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'])) {
    $companyAllowedDocs = ['16', '20', '23', '25', '261', '262', '27', '27IN', '28', '30', '33', '331', '40', '41'];
} else {
    $companyAllowedDocs = ceisa_resolve_allowed_docs($targetCompanyRoles, $targetCompanyAllowedDocs);
}
$effectiveAllowedDocs = ceisa_get_effective_allowed_docs($companyAllowedDocs);

// Ambil daftar tahun yang tersedia di bc_ceisa_data
$availYears = [];
$qYrs = @$koneksi->query("SELECT DISTINCT YEAR(tanggalDaftar) AS yr FROM bc_ceisa_data WHERE tanggalDaftar IS NOT NULL ORDER BY yr DESC");
if ($qYrs) {
    while ($ry = $qYrs->fetch_assoc()) {
        if (!empty($ry['yr'])) $availYears[] = (string)$ry['yr'];
    }
}
if (empty($availYears)) $availYears = [date('Y')];
$defaultYear = in_array(date('Y'), $availYears, true) ? date('Y') : $availYears[0];

// Helper build WHERE untuk bc_ceisa_data alias 'a'
function buildH2hDashboardWhere($koneksi, $sessionCmpId, $isAdmin, $effectiveAllowedDocs, $filterPlant, $filterYear, $filterBc, $filterStatus) {
    $where = ["a.tanggalDaftar IS NOT NULL"];

    // Isolasi multi-tenant (Framas multi-plant vs filter spesifik plant)
    $cmpScope = trim((string)$filterPlant);
    if ($cmpScope === '' || $cmpScope === 'ALL_SCOPE') {
        $cmpCheck = trim((string)$sessionCmpId);
        if (!empty($cmpCheck) && $cmpCheck !== 'ALL' && $cmpCheck !== '*' && $cmpCheck !== 'SYSTEM') {
            $cleanCmp = $koneksi->real_escape_string($cmpCheck);
            $resComp = $koneksi->query("SELECT cmp_id, npwp FROM bc_ceisa_company WHERE cmp_id = '$cleanCmp' OR npwp = '$cleanCmp' OR subdomain = '$cleanCmp' LIMIT 1");
            if ($resComp && $cr = $resComp->fetch_assoc()) {
                $realCmpId = $cr['cmp_id'];
                $cmpNpwp = preg_replace('/[^0-9]/', '', (string)$cr['npwp']);
                $isMultiPlant = false;
                if (!empty($cmpNpwp)) {
                    $qM = $koneksi->query("SELECT COUNT(1) FROM bc_ceisa_company WHERE REPLACE(REPLACE(npwp, '-', ''), '.', '') = '$cmpNpwp'");
                    if ($qM && (int)$qM->fetch_row()[0] > 1) $isMultiPlant = true;
                }
                if ($isMultiPlant || in_array($realCmpId, ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'])) {
                    $npwpMatch = !empty($cmpNpwp) ? $cmpNpwp : '010816064431000';
                    $where[] = "(a.cmp_id IN ('FRM-1', 'FRM-2', 'FRM-3', 'PDPLB') OR a.cmp_id = '' OR a.cmp_id IS NULL OR a.idPerusahaan LIKE '%{$npwpMatch}%')";
                } else {
                    $cmpList = array_unique(array_filter([$cleanCmp, $realCmpId, $cmpNpwp]));
                    $escList = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $cmpList)) . "'";
                    $where[] = "(a.cmp_id IN ($escList) OR a.idPerusahaan LIKE '%$cmpNpwp%')";
                }
            } else {
                $where[] = "a.cmp_id = '$cleanCmp'";
            }
        }
    } elseif ($cmpScope === '(KOSONG)') {
        $where[] = "(a.cmp_id IS NULL OR TRIM(a.cmp_id) = '')";
    } else {
        $escPlant = $koneksi->real_escape_string($cmpScope);
        $where[] = "a.cmp_id = '$escPlant'";
    }

    // Penegakan Izin Jenis Dokumen Bea Cukai
    if (!$isAdmin) {
        if (!empty($effectiveAllowedDocs) && !in_array('*', $effectiveAllowedDocs)) {
            $escapedDocs = array_map(function($d) use ($koneksi) {
                return "'" . $koneksi->real_escape_string($d) . "'";
            }, $effectiveAllowedDocs);
            $where[] = "a.kodeDokumen IN (" . implode(',', $escapedDocs) . ")";
        } elseif (empty($effectiveAllowedDocs)) {
            $where[] = "1=0";
        }
    }

    if ($filterYear !== '' && $filterYear !== 'ALL' && is_numeric($filterYear)) {
        $where[] = "YEAR(a.tanggalDaftar) = " . (int)$filterYear;
    }

    if ($filterBc !== '' && $filterBc !== 'ALL') {
        $escBc = $koneksi->real_escape_string($filterBc);
        $where[] = "a.kodeDokumen = '$escBc'";
    }

    if ($filterStatus === 'posted') {
        $where[] = "LOWER(COALESCE(a.namaProses,'')) LIKE '%selesai%'";
    } elseif ($filterStatus === 'unposted') {
        $where[] = "LOWER(COALESCE(a.namaProses,'')) NOT LIKE '%selesai%'";
    }

    return 'WHERE ' . implode(' AND ', $where);
}

$action = trim($_GET['action'] ?? '');
if ($action === 'summary') {
    header('Content-Type: application/json; charset=utf-8');

    $filterYear   = trim($_GET['year'] ?? $defaultYear);
    $filterPlant  = trim($_GET['plant'] ?? '');
    $filterBc     = trim($_GET['bc'] ?? '');
    $filterStatus = trim($_GET['status'] ?? '');

    $whereSql = buildH2hDashboardWhere($koneksi, $sessionCmpId, $isAdmin, $effectiveAllowedDocs, $filterPlant, $filterYear, $filterBc, $filterStatus);

    // 1. Agregasi per bulan (asalData = 'S' adalah Host to Host)
    $sqlMonthly = "SELECT
        DATE_FORMAT(a.tanggalDaftar, '%Y-%m') AS ym,
        COUNT(*) AS total_aju,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(a.asalData,''))) = 'S' THEN 1 ELSE 0 END) AS h2h_cnt,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(a.asalData,''))) <> 'S' THEN 1 ELSE 0 END) AS non_h2h_cnt,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(a.asalData,''))) = 'C' THEN 1 ELSE 0 END) AS asal_c,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(a.asalData,''))) = 'E' THEN 1 ELSE 0 END) AS asal_e,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(a.asalData,''))) = 'W' THEN 1 ELSE 0 END) AS asal_w,
        SUM(CASE WHEN EXISTS (SELECT 1 FROM bc_ceisa_header h WHERE h.nomor_aju = a.nomorAju) THEN 1 ELSE 0 END) AS lokal_cnt
    FROM bc_ceisa_data a
    $whereSql
    GROUP BY ym
    ORDER BY ym ASC";

    $months = [];
    $totalAll = 0;
    $h2hAll = 0;
    $nonH2hAll = 0;
    $lokalAll = 0;

    $qM = $koneksi->query($sqlMonthly);
    if (!$qM) {
        echo json_encode(['status' => 'ERROR', 'message' => $koneksi->error]);
        exit;
    }
    while ($r = $qM->fetch_assoc()) {
        $tot = (int)$r['total_aju'];
        $h2h = (int)$r['h2h_cnt'];
        $non = (int)$r['non_h2h_cnt'];
        $lok = (int)$r['lokal_cnt'];
        $pct = $tot > 0 ? round(($h2h / $tot) * 100, 2) : 0;
        $lokPct = $tot > 0 ? round(($lok / $tot) * 100, 2) : 0;

        $months[$r['ym']] = [
            'ym'          => $r['ym'],
            'total_aju'   => $tot,
            'h2h_cnt'     => $h2h,
            'non_h2h_cnt' => $non,
            'asal_c'      => (int)$r['asal_c'],
            'asal_e'      => (int)$r['asal_e'],
            'asal_w'      => (int)$r['asal_w'],
            'lokal_cnt'   => $lok,
            'h2h_pct'     => $pct,
            'lokal_pct'   => $lokPct,
            'top_non_h2h' => [],
        ];
        $totalAll  += $tot;
        $h2hAll    += $h2h;
        $nonH2hAll += $non;
        $lokalAll  += $lok;
    }

    // 2. Top penyebab Non-H2H per bulan (kodeDokumen dengan asalData != 'S')
    $sqlNon = "SELECT
        DATE_FORMAT(a.tanggalDaftar, '%Y-%m') AS ym,
        a.kodeDokumen,
        COUNT(*) AS cnt
    FROM bc_ceisa_data a
    $whereSql AND UPPER(TRIM(COALESCE(a.asalData,''))) <> 'S'
    GROUP BY ym, a.kodeDokumen
    ORDER BY ym ASC, cnt DESC";
    $qNon = $koneksi->query($sqlNon);
    if ($qNon) {
        while ($rn = $qNon->fetch_assoc()) {
            $ym = $rn['ym'];
            if (isset($months[$ym]) && count($months[$ym]['top_non_h2h']) < 4) {
                $months[$ym]['top_non_h2h'][] = [
                    'bc'  => $rn['kodeDokumen'] ?: '-',
                    'cnt' => (int)$rn['cnt']
                ];
            }
        }
    }

    // Hitung MoM delta
    $prevPct = null;
    $bestMonth = null;
    $worstMonth = null;
    foreach ($months as &$m) {
        $m['mom_delta'] = ($prevPct !== null) ? round($m['h2h_pct'] - $prevPct, 2) : null;
        $prevPct = $m['h2h_pct'];
        if ($m['total_aju'] > 0) {
            if ($bestMonth === null || $m['h2h_pct'] > $bestMonth['h2h_pct']) {
                $bestMonth = ['ym' => $m['ym'], 'h2h_pct' => $m['h2h_pct'], 'h2h_cnt' => $m['h2h_cnt'], 'total_aju' => $m['total_aju']];
            }
            if ($worstMonth === null || $m['h2h_pct'] < $worstMonth['h2h_pct']) {
                $worstMonth = ['ym' => $m['ym'], 'h2h_pct' => $m['h2h_pct'], 'h2h_cnt' => $m['h2h_cnt'], 'total_aju' => $m['total_aju']];
            }
        }
    }
    unset($m);

    // 3. Rekap per Jenis Dokumen BC
    $sqlByDoc = "SELECT
        COALESCE(NULLIF(TRIM(a.kodeDokumen),''), '-') AS kodeDokumen,
        COUNT(*) AS total_aju,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(a.asalData,''))) = 'S' THEN 1 ELSE 0 END) AS h2h_cnt,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(a.asalData,''))) <> 'S' THEN 1 ELSE 0 END) AS non_h2h_cnt,
        SUM(CASE WHEN EXISTS (SELECT 1 FROM bc_ceisa_header h WHERE h.nomor_aju = a.nomorAju) THEN 1 ELSE 0 END) AS lokal_cnt
    FROM bc_ceisa_data a
    $whereSql
    GROUP BY kodeDokumen
    ORDER BY total_aju DESC";
    $byDoc = [];
    $qDoc = $koneksi->query($sqlByDoc);
    if ($qDoc) {
        while ($rd = $qDoc->fetch_assoc()) {
            $tot = (int)$rd['total_aju'];
            $h2h = (int)$rd['h2h_cnt'];
            $byDoc[] = [
                'kode_dokumen' => $rd['kodeDokumen'],
                'total_aju'    => $tot,
                'h2h_cnt'      => $h2h,
                'non_h2h_cnt'  => (int)$rd['non_h2h_cnt'],
                'lokal_cnt'    => (int)$rd['lokal_cnt'],
                'h2h_pct'      => $tot > 0 ? round(($h2h / $tot) * 100, 2) : 0,
                'lokal_pct'    => $tot > 0 ? round(((int)$rd['lokal_cnt'] / $tot) * 100, 2) : 0,
            ];
        }
    }

    // 4. Rekap per Plant (untuk breakdown lintas plant Framas)
    $sqlByPlant = "SELECT
        COALESCE(NULLIF(TRIM(a.cmp_id),''), '(Tanpa Plant)') AS cmp_id,
        COUNT(*) AS total_aju,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(a.asalData,''))) = 'S' THEN 1 ELSE 0 END) AS h2h_cnt,
        SUM(CASE WHEN UPPER(TRIM(COALESCE(a.asalData,''))) <> 'S' THEN 1 ELSE 0 END) AS non_h2h_cnt
    FROM bc_ceisa_data a
    $whereSql
    GROUP BY cmp_id
    ORDER BY total_aju DESC";
    $byPlant = [];
    $qPl = $koneksi->query($sqlByPlant);
    if ($qPl) {
        while ($rp = $qPl->fetch_assoc()) {
            $tot = (int)$rp['total_aju'];
            $h2h = (int)$rp['h2h_cnt'];
            $byPlant[] = [
                'cmp_id'      => $rp['cmp_id'],
                'total_aju'   => $tot,
                'h2h_cnt'     => $h2h,
                'non_h2h_cnt' => (int)$rp['non_h2h_cnt'],
                'h2h_pct'     => $tot > 0 ? round(($h2h / $tot) * 100, 2) : 0,
            ];
        }
    }

    $h2hPctAll   = $totalAll > 0 ? round(($h2hAll / $totalAll) * 100, 2) : 0;
    $lokalPctAll = $totalAll > 0 ? round(($lokalAll / $totalAll) * 100, 2) : 0;

    echo json_encode([
        'status'   => 'OK',
        'filters'  => [
            'year'   => $filterYear,
            'plant'  => $filterPlant,
            'bc'     => $filterBc,
            'status' => $filterStatus
        ],
        'kpi' => [
            'total_aju'   => $totalAll,
            'h2h_cnt'     => $h2hAll,
            'non_h2h_cnt' => $nonH2hAll,
            'lokal_cnt'   => $lokalAll,
            'h2h_pct'     => $h2hPctAll,
            'non_h2h_pct' => $totalAll > 0 ? round(100 - $h2hPctAll, 2) : 0,
            'lokal_pct'   => $lokalPctAll,
            'best_month'  => $bestMonth,
            'worst_month' => $worstMonth,
            'month_count' => count($months),
        ],
        'by_month' => array_values($months),
        'by_doc'   => $byDoc,
        'by_plant' => $byPlant,
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Ambil daftar dokumen BC untuk filter dropdown sesuai hak akses
$bcFilterOptions = ['16','20','23','25','261','262','27','28','30','33','331','40','41'];
if (!$isAdmin && !in_array('*', $effectiveAllowedDocs)) {
    $bcFilterOptions = array_values(array_intersect($bcFilterOptions, $effectiveAllowedDocs));
}

$theme = $_GET['theme'] ?? 'light';
?>
<!DOCTYPE html>
<html lang="id" data-theme="<?= htmlspecialchars($theme) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Persentase Host to Host (H2H) Tiap Bulan</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="assets/xlsx.full.min.js"></script>
    <style>
        :root {
            --bg-page: #f0f2f5;
            --bg-card: #ffffff;
            --bg-sub: #f8fafc;
            --border: #e2e8f0;
            --text-main: #0f172a;
            --text-muted: #64748b;
            --primary: #1677ff;
            --primary-soft: rgba(22, 119, 255, 0.10);
            --success: #16a34a;
            --success-soft: rgba(22, 163, 74, 0.12);
            --warning: #d97706;
            --warning-soft: rgba(217, 119, 6, 0.12);
            --danger: #dc2626;
            --danger-soft: rgba(220, 38, 38, 0.10);
            --shadow: 0 2px 8px rgba(15, 23, 42, 0.06);
        }
        [data-theme="dark"] {
            --bg-page: #0f172a;
            --bg-card: #1e293b;
            --bg-sub: #0f172a;
            --border: #334155;
            --text-main: #f1f5f9;
            --text-muted: #94a3b8;
            --primary: #3b82f6;
            --primary-soft: rgba(59, 130, 246, 0.18);
            --success: #22c55e;
            --success-soft: rgba(34, 197, 94, 0.16);
            --warning: #f59e0b;
            --warning-soft: rgba(245, 158, 11, 0.16);
            --danger: #f87171;
            --danger-soft: rgba(248, 113, 113, 0.16);
            --shadow: 0 2px 10px rgba(0, 0, 0, 0.35);
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 12px 14px 28px;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            font-size: 12.5px;
            background: var(--bg-page);
            color: var(--text-main);
        }
        .page-card {
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 10px;
            box-shadow: var(--shadow);
            overflow: hidden;
            margin-bottom: 12px;
        }
        .page-header {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 12px 16px;
            border-bottom: 1px solid var(--border);
            background: linear-gradient(135deg, rgba(22, 119, 255, 0.06), rgba(22, 163, 74, 0.04));
        }
        .page-title-wrap h2 {
            margin: 0;
            font-size: 16px;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .page-title-wrap p {
            margin: 3px 0 0;
            font-size: 11.5px;
            color: var(--text-muted);
        }
        .toolbar-actions {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            border: 1px solid var(--border);
            background: var(--bg-card);
            color: var(--text-main);
            transition: all .15s;
        }
        .btn:hover { border-color: var(--primary); color: var(--primary); }
        .btn-primary {
            background: var(--primary);
            border-color: var(--primary);
            color: #fff;
        }
        .btn-primary:hover { filter: brightness(1.08); color: #fff; }
        .btn-success {
            background: #16a34a;
            border-color: #16a34a;
            color: #fff;
        }
        .btn-success:hover { filter: brightness(1.08); color: #fff; }
        .filter-bar {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            gap: 10px;
            padding: 10px 16px;
            background: var(--bg-sub);
            border-bottom: 1px solid var(--border);
        }
        .filter-field {
            display: flex;
            flex-direction: column;
            gap: 3px;
        }
        .filter-field label {
            font-size: 10.5px;
            font-weight: 700;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: .3px;
        }
        .filter-field select {
            height: 32px;
            padding: 4px 10px;
            border: 1px solid var(--border);
            border-radius: 6px;
            background: var(--bg-card);
            color: var(--text-main);
            font-size: 12px;
            font-weight: 600;
            min-width: 145px;
        }
        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(195px, 1fr));
            gap: 10px;
            padding: 14px 16px;
        }
        .kpi-card {
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 12px 14px;
            background: var(--bg-card);
            position: relative;
            overflow: hidden;
        }
        .kpi-card::before {
            content: '';
            position: absolute;
            top: 0; left: 0; bottom: 0;
            width: 4px;
            background: var(--accent, var(--primary));
        }
        .kpi-label {
            font-size: 11px;
            font-weight: 700;
            color: var(--text-muted);
            text-transform: uppercase;
            margin-bottom: 5px;
        }
        .kpi-main {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 8px;
        }
        .kpi-number {
            font-size: 22px;
            font-weight: 800;
            line-height: 1.15;
            font-variant-numeric: tabular-nums;
        }
        .kpi-pct-pill {
            font-size: 12px;
            font-weight: 800;
            padding: 2px 8px;
            border-radius: 999px;
            background: var(--accent-soft, var(--primary-soft));
            color: var(--accent, var(--primary));
        }
        .kpi-sub {
            margin-top: 6px;
            font-size: 11px;
            color: var(--text-muted);
        }
        .progress-track {
            width: 100%;
            height: 8px;
            background: var(--bg-page);
            border-radius: 999px;
            overflow: hidden;
            margin-top: 6px;
            border: 1px solid var(--border);
        }
        .progress-fill {
            height: 100%;
            border-radius: 999px;
            transition: width .35s ease;
        }
        .section-grid {
            display: grid;
            grid-template-columns: 1.65fr 1fr;
            gap: 12px;
            margin-bottom: 12px;
        }
        @media (max-width: 1024px) {
            .section-grid { grid-template-columns: 1fr; }
        }
        .panel-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            padding: 10px 14px;
            border-bottom: 1px solid var(--border);
            font-weight: 700;
            font-size: 13px;
        }
        .chart-wrap {
            padding: 12px 14px 8px;
            position: relative;
        }
        .chart-tooltip {
            position: fixed;
            z-index: 9999;
            pointer-events: none;
            display: none;
            background: rgba(15, 23, 42, 0.94);
            color: #fff;
            padding: 8px 11px;
            border-radius: 7px;
            font-size: 11.5px;
            line-height: 1.45;
            box-shadow: 0 6px 18px rgba(0,0,0,0.25);
            min-width: 170px;
        }
        .table-wrap {
            overflow-x: auto;
        }
        table.data-tbl {
            width: 100%;
            border-collapse: collapse;
            font-size: 12px;
        }
        table.data-tbl th, table.data-tbl td {
            padding: 8px 10px;
            border-bottom: 1px solid var(--border);
            white-space: nowrap;
        }
        table.data-tbl th {
            background: var(--bg-sub);
            font-weight: 700;
            font-size: 11px;
            text-transform: uppercase;
            color: var(--text-muted);
            position: sticky;
            top: 0;
        }
        table.data-tbl tbody tr:hover {
            background: var(--primary-soft);
        }
        table.data-tbl tfoot td {
            background: var(--bg-sub);
            font-weight: 800;
            border-top: 2px solid var(--border);
        }
        .pct-badge {
            display: inline-block;
            min-width: 58px;
            text-align: center;
            padding: 2px 8px;
            border-radius: 999px;
            font-weight: 800;
            font-size: 11.5px;
            font-variant-numeric: tabular-nums;
        }
        .pct-high { background: var(--success-soft); color: var(--success); }
        .pct-mid  { background: var(--primary-soft); color: var(--primary); }
        .pct-warn { background: var(--warning-soft); color: var(--warning); }
        .pct-low  { background: var(--danger-soft);  color: var(--danger); }
        .inline-bar-wrap {
            display: flex;
            align-items: center;
            gap: 8px;
            min-width: 145px;
        }
        .inline-bar {
            flex: 1;
            height: 8px;
            background: var(--bg-page);
            border: 1px solid var(--border);
            border-radius: 999px;
            overflow: hidden;
            display: flex;
        }
        .mom-up { color: var(--success); font-weight: 700; }
        .mom-down { color: var(--danger); font-weight: 700; }
        .mom-flat { color: var(--text-muted); font-weight: 600; }
        .tag-mini {
            display: inline-block;
            padding: 1px 6px;
            border-radius: 4px;
            font-size: 10.5px;
            font-weight: 600;
            background: var(--warning-soft);
            color: var(--warning);
            margin-right: 4px;
        }
    </style>
</head>
<body>
    <div id="chartTooltip" class="chart-tooltip"></div>

    <div class="page-card">
        <div class="page-header">
            <div class="page-title-wrap">
                <h2><i class="fa-solid fa-chart-column" style="color:var(--primary);"></i> Dashboard Persentase Host to Host (H2H) Tiap Bulan</h2>
                <p>Monitoring tingkat adopsi pengiriman CEISA 4.0 via <b>Host to Host (asalData = 'S')</b> dibandingkan total pengajuan AJU (Portal / Non-H2H) per bulan &amp; per jenis dokumen BC.</p>
            </div>
            <div class="toolbar-actions">
                <button type="button" class="btn" onclick="openDaftarDokumen()"><i class="fa-solid fa-table-list"></i> Buka Dashboard Ceisa 4.0</button>
                <button type="button" class="btn btn-success" onclick="exportDashboardExcel()"><i class="fa-solid fa-file-excel"></i> Export Excel (.xlsx)</button>
                <button type="button" class="btn btn-primary" onclick="loadSummary()"><i class="fa-solid fa-rotate"></i> Muat Ulang</button>
            </div>
        </div>

        <div class="filter-bar">
            <div class="filter-field">
                <label>Tahun Daftar</label>
                <select id="fYear" onchange="loadSummary()">
                    <option value="ALL">Semua Tahun</option>
                    <?php foreach ($availYears as $yr): ?>
                        <option value="<?= htmlspecialchars($yr) ?>" <?= ($yr === $defaultYear) ? 'selected' : '' ?>>Tahun <?= htmlspecialchars($yr) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-field">
                <label>Plant / Entitas</label>
                <select id="fPlant" onchange="loadSummary()">
                    <option value="">Semua Plant (Sesuai Entitas)</option>
                    <?php foreach ($companies as $c): ?>
                        <option value="<?= htmlspecialchars($c['cmp_id']) ?>"><?= htmlspecialchars($c['cmp_id']) ?> — <?= htmlspecialchars($c['cmp_name']) ?></option>
                    <?php endforeach; ?>
                    <option value="(KOSONG)">(Belum Tag Plant)</option>
                </select>
            </div>
            <div class="filter-field">
                <label>Jenis Dokumen BC</label>
                <select id="fBc" onchange="loadSummary()">
                    <option value="ALL">Semua Dokumen BC</option>
                    <?php foreach ($bcFilterOptions as $bc): ?>
                        <option value="<?= htmlspecialchars($bc) ?>">BC <?= htmlspecialchars($bc) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-field">
                <label>Status Proses</label>
                <select id="fStatus" onchange="loadSummary()">
                    <option value="">Semua Status</option>
                    <option value="posted">Selesai Proses Saja</option>
                    <option value="unposted">Belum Selesai Saja</option>
                </select>
            </div>
            <div class="filter-field">
                <label>Urutan Bulan</label>
                <select id="fSortMonth" onchange="renderMonthlyTable()">
                    <option value="desc" selected>Terbaru Dulu ↓</option>
                    <option value="asc">Kronologis (Jan → Des) ↑</option>
                    <option value="pct_desc">% H2H Tertinggi ↓</option>
                    <option value="pct_asc">% H2H Terendah ↑</option>
                </select>
            </div>
        </div>

        <!-- KPI SUMMARY CARDS -->
        <div class="kpi-grid">
            <div class="kpi-card" style="--accent:#0f172a; --accent-soft:rgba(15,23,42,0.08);">
                <div class="kpi-label">Total Dokumen AJU</div>
                <div class="kpi-main">
                    <div class="kpi-number" id="kpiTotalAju">0</div>
                    <span class="kpi-pct-pill" id="kpiMonthSpan">0 Bulan</span>
                </div>
                <div class="kpi-sub">Total pengajuan pabean pada periode filter</div>
            </div>

            <div class="kpi-card" style="--accent:#1677ff; --accent-soft:rgba(22,119,255,0.12);">
                <div class="kpi-label">Sudah Host to Host (H2H)</div>
                <div class="kpi-main">
                    <div class="kpi-number" style="color:var(--primary);" id="kpiH2hCnt">0</div>
                    <span class="kpi-pct-pill" id="kpiH2hPct">0%</span>
                </div>
                <div class="progress-track"><div class="progress-fill" id="kpiH2hBar" style="width:0%; background:#1677ff;"></div></div>
                <div class="kpi-sub">Pengiriman via H2H (<code>asalData = 'S'</code>)</div>
            </div>

            <div class="kpi-card" style="--accent:#d97706; --accent-soft:rgba(217,119,6,0.12);">
                <div class="kpi-label">Non-H2H (Portal CEISA)</div>
                <div class="kpi-main">
                    <div class="kpi-number" style="color:var(--warning);" id="kpiNonH2hCnt">0</div>
                    <span class="kpi-pct-pill" id="kpiNonH2hPct">0%</span>
                </div>
                <div class="progress-track"><div class="progress-fill" id="kpiNonH2hBar" style="width:0%; background:#d97706;"></div></div>
                <div class="kpi-sub">Input langsung Portal / Excel (<code>asalData != 'S'</code>)</div>
            </div>

            <div class="kpi-card" style="--accent:#16a34a; --accent-soft:rgba(22,163,74,0.12);">
                <div class="kpi-label">Sudah Masuk Staging Lokal</div>
                <div class="kpi-main">
                    <div class="kpi-number" style="color:var(--success);" id="kpiLokalCnt">0</div>
                    <span class="kpi-pct-pill" id="kpiLokalPct">0%</span>
                </div>
                <div class="progress-track"><div class="progress-fill" id="kpiLokalBar" style="width:0%; background:#16a34a;"></div></div>
                <div class="kpi-sub">Tersimpan di <code>bc_ceisa_header</code></div>
            </div>

            <div class="kpi-card" style="--accent:#722ed1; --accent-soft:rgba(114,46,209,0.12);">
                <div class="kpi-label">Bulan Tertinggi &amp; Terendah</div>
                <div class="kpi-main" style="flex-direction:column; gap:4px; align-items:stretch;">
                    <div style="display:flex; justify-content:space-between; font-size:12px;">
                        <span>🏆 Tertinggi: <b id="kpiBestMonth">-</b></span>
                        <span class="pct-badge pct-high" id="kpiBestPct">0%</span>
                    </div>
                    <div style="display:flex; justify-content:space-between; font-size:12px;">
                        <span>⚠️ Terendah: <b id="kpiWorstMonth">-</b></span>
                        <span class="pct-badge pct-warn" id="kpiWorstPct">0%</span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- CHARTS ROW -->
    <div class="section-grid">
        <div class="page-card" style="margin-bottom:0;">
            <div class="panel-head">
                <span><i class="fa-solid fa-chart-line" style="color:var(--primary);"></i> Grafik Tren Persentase H2H (%) &amp; Volume AJU per Bulan</span>
                <div style="display:flex; align-items:center; gap:12px; font-size:11px; font-weight:600; color:var(--text-muted);">
                    <span><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:#1677ff;vertical-align:middle;"></span> H2H</span>
                    <span><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:#f59e0b;vertical-align:middle;"></span> Non-H2H</span>
                    <span><span style="display:inline-block;width:12px;height:3px;background:#16a34a;vertical-align:middle;"></span> % H2H</span>
                </div>
            </div>
            <div class="chart-wrap" id="monthlyChartContainer">
                <div style="padding:50px; text-align:center; color:var(--text-muted);">Memuat grafik bulanan...</div>
            </div>
        </div>

        <div class="page-card" style="margin-bottom:0;">
            <div class="panel-head">
                <span><i class="fa-solid fa-file-shield" style="color:#722ed1;"></i> Adopsi H2H per Jenis Dokumen BC</span>
                <span style="font-size:11px; color:var(--text-muted); font-weight:600;" id="docPanelSubtitle">-</span>
            </div>
            <div class="table-wrap" style="max-height:330px; overflow-y:auto;">
                <table class="data-tbl">
                    <thead>
                        <tr>
                            <th>Dokumen</th>
                            <th style="text-align:right;">Total</th>
                            <th style="text-align:right;">H2H</th>
                            <th style="text-align:right;">Non-H2H</th>
                            <th>% Host to Host</th>
                        </tr>
                    </thead>
                    <tbody id="byDocTbody">
                        <tr><td colspan="5" style="text-align:center; padding:24px; color:var(--text-muted);">Memuat data...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- MONTHLY DETAIL TABLE -->
    <div class="page-card">
        <div class="panel-head">
            <span><i class="fa-solid fa-calendar-days" style="color:var(--primary);"></i> Tabel Rincian Persentase Host to Host (H2H) Tiap Bulan</span>
            <span style="font-size:11px; color:var(--text-muted); font-weight:600;" id="plantSummaryPill">-</span>
        </div>
        <div class="table-wrap">
            <table class="data-tbl" id="tblMonthlyH2h">
                <thead>
                    <tr>
                        <th style="text-align:center; width:40px;">#</th>
                        <th>Bulan / Periode</th>
                        <th style="text-align:right;">Total AJU</th>
                        <th style="text-align:right;">Sudah H2H</th>
                        <th style="text-align:right;">Non-H2H (Portal)</th>
                        <th style="width:210px;">Persentase H2H (%)</th>
                        <th style="text-align:center;">MoM Δ</th>
                        <th style="text-align:right;">Staging Lokal</th>
                        <th>Sumber Non-H2H Terbesar</th>
                        <th style="text-align:center;">Aksi</th>
                    </tr>
                </thead>
                <tbody id="monthlyTbody">
                    <tr><td colspan="10" style="text-align:center; padding:30px; color:var(--text-muted);">Memuat data...</td></tr>
                </tbody>
                <tfoot id="monthlyTfoot"></tfoot>
            </table>
        </div>
    </div>

    <script>
        const MONTH_NAMES_ID = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
        let dashboardData = null;

        function fmtNum(v) {
            return Number(v || 0).toLocaleString('id-ID');
        }
        function fmtPct(v) {
            return Number(v || 0).toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '%';
        }
        function formatYmLabel(ym) {
            if (!ym || !ym.includes('-')) return ym || '-';
            const [y, m] = ym.split('-');
            const idx = parseInt(m, 10) - 1;
            return (MONTH_NAMES_ID[idx] || m) + ' ' + y;
        }
        function formatYmShort(ym) {
            if (!ym || !ym.includes('-')) return ym || '-';
            const [y, m] = ym.split('-');
            const idx = parseInt(m, 10) - 1;
            return (MONTH_NAMES_ID[idx] ? MONTH_NAMES_ID[idx].slice(0, 3) : m) + ' ' + y.slice(2);
        }
        function getPctClass(pct) {
            if (pct >= 85) return 'pct-high';
            if (pct >= 65) return 'pct-mid';
            if (pct >= 40) return 'pct-warn';
            return 'pct-low';
        }
        function getPctColor(pct) {
            if (pct >= 85) return '#16a34a';
            if (pct >= 65) return '#1677ff';
            if (pct >= 40) return '#d97706';
            return '#dc2626';
        }
        function escHtml(s) {
            return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
        }

        function applyThemeFromUrl() {
            const urlP = new URLSearchParams(window.location.search);
            const t = urlP.get('theme') || localStorage.getItem('ceisa_theme') || 'light';
            document.documentElement.setAttribute('data-theme', t === 'dark' ? 'dark' : 'light');
        }
        window.addEventListener('message', (e) => {
            if (e.data && e.data.type === 'SET_THEME') {
                document.documentElement.setAttribute('data-theme', e.data.theme === 'dark' ? 'dark' : 'light');
                if (dashboardData) renderMonthlyChart(dashboardData.by_month || []);
            }
        });
        applyThemeFromUrl();

        function openDaftarDokumen(ym) {
            if (window.parent && window.parent !== window && typeof window.parent.switchMainTab === 'function') {
                window.parent.switchMainTab('daftar_dokumen');
            } else {
                window.open('daftar_dokumen.php' + (ym ? '?q=' + encodeURIComponent(ym) : ''), '_blank');
            }
        }

        async function loadSummary() {
            const year   = document.getElementById('fYear').value;
            const plant  = document.getElementById('fPlant').value;
            const bc     = document.getElementById('fBc').value;
            const status = document.getElementById('fStatus').value;

            document.getElementById('monthlyTbody').innerHTML = '<tr><td colspan="10" style="text-align:center; padding:26px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Menghitung persentase Host to Host...</td></tr>';

            try {
                const url = `dashboard_h2h.php?action=summary&year=${encodeURIComponent(year)}&plant=${encodeURIComponent(plant)}&bc=${encodeURIComponent(bc)}&status=${encodeURIComponent(status)}`;
                const res = await fetch(url);
                const json = await res.json();
                if (!json || json.status !== 'OK') {
                    throw new Error(json?.message || 'Gagal memuat ringkasan H2H');
                }
                dashboardData = json;
                renderKpi(json.kpi);
                renderMonthlyChart(json.by_month || []);
                renderByDocTable(json.by_doc || []);
                renderMonthlyTable();
                renderPlantSummary(json.by_plant || []);
            } catch (err) {
                document.getElementById('monthlyTbody').innerHTML = `<tr><td colspan="10" style="text-align:center; padding:24px; color:var(--danger);">Error: ${escHtml(err.message)}</td></tr>`;
            }
        }

        function renderKpi(kpi) {
            if (!kpi) return;
            document.getElementById('kpiTotalAju').innerText   = fmtNum(kpi.total_aju);
            document.getElementById('kpiMonthSpan').innerText  = `${fmtNum(kpi.month_count)} Bulan`;
            document.getElementById('kpiH2hCnt').innerText     = fmtNum(kpi.h2h_cnt);
            document.getElementById('kpiH2hPct').innerText     = fmtPct(kpi.h2h_pct);
            document.getElementById('kpiH2hBar').style.width   = Math.min(100, Math.max(0, kpi.h2h_pct)) + '%';

            document.getElementById('kpiNonH2hCnt').innerText  = fmtNum(kpi.non_h2h_cnt);
            document.getElementById('kpiNonH2hPct').innerText  = fmtPct(kpi.non_h2h_pct);
            document.getElementById('kpiNonH2hBar').style.width = Math.min(100, Math.max(0, kpi.non_h2h_pct)) + '%';

            document.getElementById('kpiLokalCnt').innerText   = fmtNum(kpi.lokal_cnt);
            document.getElementById('kpiLokalPct').innerText   = fmtPct(kpi.lokal_pct);
            document.getElementById('kpiLokalBar').style.width = Math.min(100, Math.max(0, kpi.lokal_pct)) + '%';

            if (kpi.best_month) {
                document.getElementById('kpiBestMonth').innerText = formatYmShort(kpi.best_month.ym);
                document.getElementById('kpiBestPct').innerText   = fmtPct(kpi.best_month.h2h_pct);
            } else {
                document.getElementById('kpiBestMonth').innerText = '-';
                document.getElementById('kpiBestPct').innerText   = '0%';
            }
            if (kpi.worst_month) {
                document.getElementById('kpiWorstMonth').innerText = formatYmShort(kpi.worst_month.ym);
                document.getElementById('kpiWorstPct').innerText   = fmtPct(kpi.worst_month.h2h_pct);
                document.getElementById('kpiWorstPct').className   = 'pct-badge ' + getPctClass(kpi.worst_month.h2h_pct);
            } else {
                document.getElementById('kpiWorstMonth').innerText = '-';
                document.getElementById('kpiWorstPct').innerText   = '0%';
            }
        }

        function renderPlantSummary(byPlant) {
            const el = document.getElementById('plantSummaryPill');
            if (!el) return;
            if (!byPlant || byPlant.length === 0) {
                el.innerText = '-';
                return;
            }
            el.innerHTML = byPlant.map(p =>
                `<span style="margin-left:10px;"><b>${escHtml(p.cmp_id)}</b>: ${fmtPct(p.h2h_pct)} (${fmtNum(p.h2h_cnt)}/${fmtNum(p.total_aju)})</span>`
            ).join(' · ');
        }

        function renderByDocTable(byDoc) {
            const tbody = document.getElementById('byDocTbody');
            const sub = document.getElementById('docPanelSubtitle');
            if (sub) sub.innerText = `${byDoc.length} jenis dokumen`;
            if (!byDoc || byDoc.length === 0) {
                tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; padding:24px; color:var(--text-muted);">Tidak ada data dokumen pada filter ini.</td></tr>';
                return;
            }
            tbody.innerHTML = byDoc.map(d => {
                const col = getPctColor(d.h2h_pct);
                return `
                    <tr>
                        <td><b>BC ${escHtml(d.kode_dokumen)}</b></td>
                        <td style="text-align:right; font-weight:700;">${fmtNum(d.total_aju)}</td>
                        <td style="text-align:right; color:var(--primary); font-weight:700;">${fmtNum(d.h2h_cnt)}</td>
                        <td style="text-align:right; color:var(--warning);">${fmtNum(d.non_h2h_cnt)}</td>
                        <td>
                            <div class="inline-bar-wrap">
                                <div class="inline-bar"><div style="width:${d.h2h_pct}%; background:${col};"></div></div>
                                <span class="pct-badge ${getPctClass(d.h2h_pct)}">${fmtPct(d.h2h_pct)}</span>
                            </div>
                        </td>
                    </tr>
                `;
            }).join('');
        }

        function renderMonthlyTable() {
            if (!dashboardData) return;
            const raw = [...(dashboardData.by_month || [])];
            const sortMode = document.getElementById('fSortMonth').value;
            raw.sort((a, b) => {
                if (sortMode === 'asc') return a.ym.localeCompare(b.ym);
                if (sortMode === 'pct_desc') return b.h2h_pct - a.h2h_pct || b.ym.localeCompare(a.ym);
                if (sortMode === 'pct_asc') return a.h2h_pct - b.h2h_pct || b.ym.localeCompare(a.ym);
                return b.ym.localeCompare(a.ym);
            });

            const tbody = document.getElementById('monthlyTbody');
            const tfoot = document.getElementById('monthlyTfoot');
            if (raw.length === 0) {
                tbody.innerHTML = '<tr><td colspan="10" style="text-align:center; padding:28px; color:var(--text-muted);">Tidak ada transaksi dokumen CEISA pada filter yang dipilih.</td></tr>';
                tfoot.innerHTML = '';
                return;
            }

            tbody.innerHTML = raw.map((m, idx) => {
                const col = getPctColor(m.h2h_pct);
                let momHtml = '<span class="mom-flat">-</span>';
                if (m.mom_delta !== null && m.mom_delta !== undefined) {
                    if (m.mom_delta > 0.005) momHtml = `<span class="mom-up">▲ +${m.mom_delta.toFixed(2)}%</span>`;
                    else if (m.mom_delta < -0.005) momHtml = `<span class="mom-down">▼ ${m.mom_delta.toFixed(2)}%</span>`;
                    else momHtml = `<span class="mom-flat">0.00%</span>`;
                }
                const topNonHtml = (m.top_non_h2h && m.top_non_h2h.length > 0)
                    ? m.top_non_h2h.map(t => `<span class="tag-mini">BC ${escHtml(t.bc)} (${fmtNum(t.cnt)})</span>`).join('')
                    : '<span style="color:var(--success); font-weight:700; font-size:11px;">100% Host to Host ✓</span>';

                return `
                    <tr>
                        <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                        <td><b>${escHtml(formatYmLabel(m.ym))}</b> <span style="color:var(--text-muted); font-size:11px;">(${escHtml(m.ym)})</span></td>
                        <td style="text-align:right; font-weight:700;">${fmtNum(m.total_aju)}</td>
                        <td style="text-align:right; color:var(--primary); font-weight:700;">${fmtNum(m.h2h_cnt)}</td>
                        <td style="text-align:right; color:var(--warning); font-weight:600;">${fmtNum(m.non_h2h_cnt)}</td>
                        <td>
                            <div class="inline-bar-wrap">
                                <div class="inline-bar" title="H2H ${fmtPct(m.h2h_pct)} (${fmtNum(m.h2h_cnt)}/${fmtNum(m.total_aju)})">
                                    <div style="width:${m.h2h_pct}%; background:${col};"></div>
                                    <div style="width:${Math.max(0, 100 - m.h2h_pct)}%; background:rgba(217,119,6,0.22);"></div>
                                </div>
                                <span class="pct-badge ${getPctClass(m.h2h_pct)}">${fmtPct(m.h2h_pct)}</span>
                            </div>
                        </td>
                        <td style="text-align:center;">${momHtml}</td>
                        <td style="text-align:right;">${fmtNum(m.lokal_cnt)} <span style="color:var(--text-muted); font-size:11px;">(${fmtPct(m.lokal_pct)})</span></td>
                        <td style="white-space:normal; min-width:210px;">${topNonHtml}</td>
                        <td style="text-align:center;">
                            <button type="button" class="btn" style="padding:3px 8px; font-size:11px;" onclick="openDaftarDokumen('${escHtml(m.ym)}')" title="Buka Dashboard Ceisa 4.0">
                                <i class="fa-solid fa-up-right-from-square"></i> Detail
                            </button>
                        </td>
                    </tr>
                `;
            }).join('');

            const kpi = dashboardData.kpi;
            tfoot.innerHTML = `
                <tr>
                    <td colspan="2">TOTAL / RATA-RATA KESELURUHAN (${raw.length} Bulan)</td>
                    <td style="text-align:right;">${fmtNum(kpi.total_aju)}</td>
                    <td style="text-align:right; color:var(--primary);">${fmtNum(kpi.h2h_cnt)}</td>
                    <td style="text-align:right; color:var(--warning);">${fmtNum(kpi.non_h2h_cnt)}</td>
                    <td>
                        <div class="inline-bar-wrap">
                            <div class="inline-bar"><div style="width:${kpi.h2h_pct}%; background:${getPctColor(kpi.h2h_pct)};"></div></div>
                            <span class="pct-badge ${getPctClass(kpi.h2h_pct)}">${fmtPct(kpi.h2h_pct)}</span>
                        </div>
                    </td>
                    <td style="text-align:center;">-</td>
                    <td style="text-align:right;">${fmtNum(kpi.lokal_cnt)} (${fmtPct(kpi.lokal_pct)})</td>
                    <td colspan="2"></td>
                </tr>
            `;
        }

        function renderMonthlyChart(monthsAsc) {
            const container = document.getElementById('monthlyChartContainer');
            if (!monthsAsc || monthsAsc.length === 0) {
                container.innerHTML = '<div style="padding:50px; text-align:center; color:var(--text-muted);">Belum ada data untuk grafik.</div>';
                return;
            }
            // Show chronological (up to latest 18 months so labels fit cleanly)
            const list = monthsAsc.length > 18 ? monthsAsc.slice(-18) : monthsAsc;
            const n = list.length;
            const W = Math.max(660, n * 52 + 95);
            const H = 285;
            const padL = 48, padR = 48, padT = 26, padB = 46;
            const plotW = W - padL - padR;
            const plotH = H - padT - padB;
            const maxVol = Math.max(10, ...list.map(d => d.total_aju));
            const step = plotW / n;
            const barW = Math.min(30, Math.max(14, step * 0.56));
            const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
            const gridCol = isDark ? '#334155' : '#e2e8f0';
            const txtCol = isDark ? '#94a3b8' : '#64748b';

            let svg = `<div style="overflow-x:auto;"><svg viewBox="0 0 ${W} ${H}" style="width:100%; min-width:${Math.min(W, 640)}px; height:${H}px; display:block;">`;

            // Horizontal gridlines (0%, 25%, 50%, 75%, 100%)
            [0, 25, 50, 75, 100].forEach(p => {
                const y = padT + plotH * (1 - p / 100);
                const volLabel = Math.round(maxVol * p / 100);
                svg += `<line x1="${padL}" y1="${y}" x2="${W - padR}" y2="${y}" stroke="${gridCol}" stroke-dasharray="${p === 0 ? '0' : '3,3'}" stroke-width="1"/>`;
                svg += `<text x="${padL - 6}" y="${y + 4}" text-anchor="end" fill="${txtCol}" font-size="10">${fmtNum(volLabel)}</text>`;
                svg += `<text x="${W - padR + 6}" y="${y + 4}" text-anchor="start" fill="#16a34a" font-size="10" font-weight="700">${p}%</text>`;
            });

            // Stacked bars (H2H bottom + Non-H2H top)
            const linePts = [];
            list.forEach((d, i) => {
                const cx = padL + step * (i + 0.5);
                const x = cx - barW / 2;
                const hH2h = (d.h2h_cnt / maxVol) * plotH;
                const hNon = (d.non_h2h_cnt / maxVol) * plotH;
                const yH2h = padT + plotH - hH2h;
                const yNon = yH2h - hNon;

                svg += `<g class="chart-col" data-idx="${i}" style="cursor:pointer;">`;
                if (hH2h > 0) {
                    svg += `<rect x="${x}" y="${yH2h}" width="${barW}" height="${hH2h}" rx="2" fill="#1677ff" opacity="0.88"/>`;
                }
                if (hNon > 0) {
                    svg += `<rect x="${x}" y="${yNon}" width="${barW}" height="${hNon}" rx="2" fill="#f59e0b" opacity="0.82"/>`;
                }
                // Hover invisible hit area
                svg += `<rect x="${cx - step / 2}" y="${padT}" width="${step}" height="${plotH}" fill="transparent"/>`;
                // X axis label
                svg += `<text x="${cx}" y="${H - 22}" text-anchor="middle" fill="${txtCol}" font-size="10" font-weight="600">${escHtml(formatYmShort(d.ym))}</text>`;
                svg += `<text x="${cx}" y="${H - 8}" text-anchor="middle" fill="#16a34a" font-size="10" font-weight="800">${d.h2h_pct.toFixed(1)}%</text>`;
                svg += `</g>`;

                const yPct = padT + plotH * (1 - d.h2h_pct / 100);
                linePts.push({ x: cx, y: yPct, d });
            });

            // Percentage trend polyline + dots
            if (linePts.length > 0) {
                const ptsStr = linePts.map(p => `${p.x.toFixed(1)},${p.y.toFixed(1)}`).join(' ');
                svg += `<polyline fill="none" stroke="#16a34a" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" points="${ptsStr}"/>`;
                linePts.forEach(p => {
                    svg += `<circle cx="${p.x.toFixed(1)}" cy="${p.y.toFixed(1)}" r="4" fill="#fff" stroke="#16a34a" stroke-width="2.5" style="pointer-events:none;"/>`;
                });
            }

            svg += '</svg></div>';
            container.innerHTML = svg;

            const tip = document.getElementById('chartTooltip');
            container.querySelectorAll('.chart-col').forEach(g => {
                g.addEventListener('mousemove', (ev) => {
                    const d = list[parseInt(g.getAttribute('data-idx'), 10)];
                    if (!d) return;
                    tip.innerHTML = `
                        <div style="font-weight:800;margin-bottom:4px;border-bottom:1px solid rgba(255,255,255,0.2);padding-bottom:3px;">${escHtml(formatYmLabel(d.ym))}</div>
                        <div>Total AJU: <b>${fmtNum(d.total_aju)}</b></div>
                        <div style="color:#60a5fa;">Sudah H2H: <b>${fmtNum(d.h2h_cnt)}</b> (${fmtPct(d.h2h_pct)})</div>
                        <div style="color:#fbbf24;">Non-H2H: <b>${fmtNum(d.non_h2h_cnt)}</b> (${fmtPct(100 - d.h2h_pct)})</div>
                        <div style="color:#4ade80;">Staging Lokal: <b>${fmtNum(d.lokal_cnt)}</b> (${fmtPct(d.lokal_pct)})</div>
                    `;
                    tip.style.display = 'block';
                    tip.style.left = Math.min(window.innerWidth - 200, ev.clientX + 14) + 'px';
                    tip.style.top  = Math.max(8, ev.clientY - 20) + 'px';
                });
                g.addEventListener('mouseleave', () => { tip.style.display = 'none'; });
            });
        }

        function exportDashboardExcel() {
            if (!dashboardData || typeof XLSX === 'undefined') {
                alert('Data belum siap atau library Excel tidak tersedia.');
                return;
            }
            const wb = XLSX.utils.book_new();
            const mRows = (dashboardData.by_month || []).map((m, i) => ({
                'No': i + 1,
                'Periode': m.ym,
                'Bulan': formatYmLabel(m.ym),
                'Total AJU': m.total_aju,
                'Sudah H2H (asalData=S)': m.h2h_cnt,
                'Non-H2H (Portal)': m.non_h2h_cnt,
                'Persentase H2H (%)': m.h2h_pct,
                'MoM Delta (%)': m.mom_delta !== null ? m.mom_delta : '',
                'Sudah Staging Lokal': m.lokal_cnt,
                'Persentase Lokal (%)': m.lokal_pct,
                'Non-H2H Terbesar': (m.top_non_h2h || []).map(t => `BC ${t.bc} (${t.cnt})`).join(', ')
            }));
            const dRows = (dashboardData.by_doc || []).map((d, i) => ({
                'No': i + 1,
                'Dokumen BC': 'BC ' + d.kode_dokumen,
                'Total AJU': d.total_aju,
                'Sudah H2H': d.h2h_cnt,
                'Non-H2H': d.non_h2h_cnt,
                'Persentase H2H (%)': d.h2h_pct,
                'Staging Lokal': d.lokal_cnt
            }));
            XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(mRows), 'Persentase_H2H_Bulanan');
            XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(dRows), 'H2H_Per_Dokumen_BC');
            const yr = document.getElementById('fYear').value || 'ALL';
            XLSX.writeFile(wb, `Dashboard_Persentase_H2H_${yr}_${new Date().toISOString().slice(0,10)}.xlsx`);
        }

        document.addEventListener('DOMContentLoaded', loadSummary);
    </script>
</body>
</html>
