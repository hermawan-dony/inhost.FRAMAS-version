<?php
/**
 * CEISA 4.0 - Master Data Barang (material.php)
 * Mengadopsi w_material.srw & d_material.srd
 * Pengelolaan Master Items / Material / Barang Jadi / Bahan Baku / Scrap
 * Dilengkapi Import & Export Excel (.xlsx) dan Klasifikasi dinamis dari bc_tipe
 */
@ini_set('memory_limit', '512M');
@set_time_limit(300);
session_start();
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/includes/bc1ab2_stats_cache_helper.php';

$isAdmin = !empty($_SESSION['is_admin']) || (isset($_GET['is_admin']) && $_GET['is_admin'] === '1');
$sessionUserId = strtolower(trim((string)($_SESSION['user_id'] ?? '')));
$savedMatDept  = function_exists('ceisa_get_user_last_dept') ? ceisa_get_user_last_dept($koneksi, $sessionUserId, 'material') : '';
$sessionCmpId = $_SESSION['company_cmp_id'] ?? ($_SESSION['cmp_id'] ?? ($_GET['cmp_id'] ?? ''));
$escSessionCmp = $koneksi->real_escape_string($sessionCmpId);

// Pastikan seluruh klasifikasi resmi di bc_tipe memiliki urutan (idx), grup (grp), dan warna grup (r,g,b) seragam per group
$ensureTipes = [
    ['tipe' => 'Raw Materials',       'r' => 56,  'g' => 158, 'b' => 13,  'grp' => 'RM', 'idx' => 1],
    ['tipe' => 'Sample Material',     'r' => 56,  'g' => 158, 'b' => 13,  'grp' => 'RM', 'idx' => 2],
    ['tipe' => 'Supporting Material', 'r' => 56,  'g' => 158, 'b' => 13,  'grp' => 'RM', 'idx' => 3],
    ['tipe' => 'Finished Goods',      'r' => 24,  'g' => 144, 'b' => 255, 'grp' => 'FG', 'idx' => 4],
    ['tipe' => 'Sample FG',           'r' => 24,  'g' => 144, 'b' => 255, 'grp' => 'FG', 'idx' => 5],
    ['tipe' => 'Claim FG',            'r' => 24,  'g' => 144, 'b' => 255, 'grp' => 'FG', 'idx' => 6],
    ['tipe' => 'Work In Progress',    'r' => 114, 'g' => 46,  'b' => 209, 'grp' => 'WI', 'idx' => 7],
    ['tipe' => 'Mold',                'r' => 250, 'g' => 140, 'b' => 22,  'grp' => 'CG', 'idx' => 8],
    ['tipe' => 'Machine',             'r' => 250, 'g' => 140, 'b' => 22,  'grp' => 'CG', 'idx' => 9],
    ['tipe' => 'Sparepart',           'r' => 250, 'g' => 140, 'b' => 22,  'grp' => 'CG', 'idx' => 10],
    ['tipe' => 'Robot',               'r' => 250, 'g' => 140, 'b' => 22,  'grp' => 'CG', 'idx' => 11],
    ['tipe' => 'Tools',               'r' => 250, 'g' => 140, 'b' => 22,  'grp' => 'CG', 'idx' => 12],
    ['tipe' => 'Factory Equipment',   'r' => 250, 'g' => 140, 'b' => 22,  'grp' => 'CG', 'idx' => 13],
    ['tipe' => 'Wastes',              'r' => 108, 'g' => 117, 'b' => 125, 'grp' => 'W',  'idx' => 14],
    ['tipe' => 'Unclassified',        'r' => 225, 'g' => 29,  'b' => 72,  'grp' => 'OT', 'idx' => 15],
];
if (empty($_SESSION['_bc_tipe_rm_fg_grouped_v2'])) {
    foreach ($ensureTipes as $et) {
        $escTp  = $koneksi->real_escape_string($et['tipe']);
        $escGrp = $koneksi->real_escape_string($et['grp']);
        $chkTp  = @$koneksi->query("SELECT r, g, b, grp, idx FROM bc_tipe WHERE LOWER(tipe) = LOWER('$escTp') LIMIT 1");
        if ($chkTp && $chkTp->num_rows === 0) {
            @$koneksi->query("INSERT INTO bc_tipe (tipe, r, g, b, grp, idx) VALUES ('$escTp', {$et['r']}, {$et['g']}, {$et['b']}, '$escGrp', {$et['idx']})");
        } elseif ($chkTp && ($rwTp = $chkTp->fetch_assoc())) {
            if (
                $rwTp['grp'] !== $et['grp'] ||
                (int)$rwTp['idx'] !== $et['idx'] ||
                (int)$rwTp['r'] !== $et['r'] ||
                (int)$rwTp['g'] !== $et['g'] ||
                (int)$rwTp['b'] !== $et['b']
            ) {
                @$koneksi->query("UPDATE bc_tipe SET r = {$et['r']}, g = {$et['g']}, b = {$et['b']}, grp = '$escGrp', idx = {$et['idx']} WHERE LOWER(tipe) = LOWER('$escTp')");
            }
        }
    }
    $_SESSION['_bc_tipe_rm_fg_grouped_v2'] = 1;
}

// Ambil Referensi Klasifikasi dari bc_tipe dan petakan r, g, b
$klasList = [];
$validKlasList = [];
$bcTipeColors = [];

$qAllTipe = $koneksi->query("SELECT tipe, r, g, b, grp, idx FROM bc_tipe");
if ($qAllTipe) {
    while ($t = $qAllTipe->fetch_assoc()) {
        $tp = trim($t['tipe'] ?? '');
        if ($tp === '' || $tp === '-- SEMUA KLAS --') continue;
        $r = isset($t['r']) && $t['r'] !== null && $t['r'] !== '' ? (int)$t['r'] : null;
        $g = isset($t['g']) && $t['g'] !== null && $t['g'] !== '' ? (int)$t['g'] : null;
        $b = isset($t['b']) && $t['b'] !== null && $t['b'] !== '' ? (int)$t['b'] : null;
        if ($r !== null && $g !== null && $b !== null) {
            $bcTipeColors[strtolower($tp)] = [
                'name' => $tp,
                'r' => $r,
                'g' => $g,
                'b' => $b,
                'rgb' => "rgb($r, $g, $b)",
                'rgba' => "rgba($r, $g, $b, 0.12)",
                'hex' => sprintf("#%02x%02x%02x", $r, $g, $b)
            ];
        }
    }
}

$qTipe = $koneksi->query("SELECT * FROM bc_tipe WHERE NOT grp IN ('FA', 'Consumables') ORDER BY idx");
if ($qTipe) {
    while ($t = $qTipe->fetch_assoc()) {
        $tp = trim($t['tipe'] ?? '');
        if ($tp !== '' && $tp !== '-- SEMUA KLAS --' && !in_array($tp, $validKlasList, true)) {
            $klasList[] = $t;
            $validKlasList[] = $tp;
        }
    }
}
// Tambahkan juga setiap KLAS unik yang tercatat di bc_material untuk perusahaan aktif
$cmpMatWhere = !empty($sessionCmpId) ? "WHERE cmp_id = '$escSessionCmp'" : "";
$qMatKlas = $koneksi->query("SELECT DISTINCT TRIM(KLAS) as mat_klas FROM bc_material $cmpMatWhere ORDER BY KLAS");
if ($qMatKlas) {
    while ($mk = $qMatKlas->fetch_assoc()) {
        $mkTipe = trim($mk['mat_klas'] ?? '');
        if ($mkTipe !== '' && !in_array($mkTipe, $validKlasList, true)) {
            $klasList[] = ['tipe' => $mkTipe, 'grp' => 'MAT', 'idx' => 99];
            $validKlasList[] = $mkTipe;
        }
    }
}

// Helper Render Optgroup Klasifikasi Berkelompok & Berwarna Sesuai Urutan bc_tipe
function renderKlasGroupedOptions($klasList, $bcTipeColors, $includeGroupFilters = false) {
    $groups = [
        'RM' => ['label' => '── GROUP RM (Bahan Baku) ──', 'color' => 'rgb(56,158,13)', 'items' => []],
        'FG' => ['label' => '── GROUP FG (Barang Jadi) ──', 'color' => 'rgb(24,144,255)', 'items' => []],
        'WI' => ['label' => '── WORK IN PROGRESS ──', 'color' => 'rgb(114,46,209)', 'items' => []],
        'CG' => ['label' => '── GROUP CG (Capital Goods) ──', 'color' => 'rgb(250,140,22)', 'items' => []],
        'W'  => ['label' => '── WASTES ──', 'color' => 'rgb(108,117,125)', 'items' => []],
        'OT' => ['label' => '── UNCLASSIFIED ──', 'color' => 'rgb(225,29,72)', 'items' => []],
    ];
    foreach ($klasList as $k) {
        $kt = trim((string)($k['tipe'] ?? ''));
        if ($kt === '') continue;
        $kg = strtoupper(trim((string)($k['grp'] ?? '')));
        $kl = strtolower($kt);
        if ($kg === 'RM' || in_array($kl, ['raw materials', 'sample material', 'supporting material'], true)) {
            $groups['RM']['items'][] = $kt;
        } elseif ($kg === 'FG' || in_array($kl, ['finished goods', 'sample fg', 'claim fg'], true)) {
            $groups['FG']['items'][] = $kt;
        } elseif ($kg === 'WI' || $kl === 'work in progress' || $kl === 'wip') {
            $groups['WI']['items'][] = $kt;
        } elseif ($kg === 'CG' || in_array($kl, ['mold', 'machine', 'sparepart', 'robot', 'tools', 'factory equipment'], true)) {
            $groups['CG']['items'][] = $kt;
        } elseif ($kg === 'W' || $kl === 'wastes' || $kl === 'waste' || $kl === 'scrap') {
            $groups['W']['items'][] = $kt;
        } else {
            $groups['OT']['items'][] = $kt;
        }
    }

    $html = '';
    foreach ($groups as $gCode => $gMeta) {
        if (empty($gMeta['items']) && !($includeGroupFilters && ($gCode === 'RM' || $gCode === 'FG'))) continue;
        $gColor = htmlspecialchars($gMeta['color']);
        $html .= '<optgroup label="' . htmlspecialchars($gMeta['label']) . '" style="color:' . $gColor . '; font-weight:700;">';
        if ($includeGroupFilters && $gCode === 'RM') {
            $html .= '<option value="GROUP:RM" style="color:' . $gColor . '; font-weight:700;">GROUP RM (Semua RM)</option>';
        } elseif ($includeGroupFilters && $gCode === 'FG') {
            $html .= '<option value="GROUP:FG" style="color:' . $gColor . '; font-weight:700;">GROUP FG (Semua FG)</option>';
        }
        foreach ($gMeta['items'] as $kt) {
            $c = $bcTipeColors[strtolower($kt)]['rgb'] ?? $gMeta['color'];
            $html .= '<option value="' . htmlspecialchars($kt) . '" style="color:' . htmlspecialchars($c) . '; font-weight:600;">' . htmlspecialchars($kt) . '</option>';
        }
        $html .= '</optgroup>';
    }
    return $html;
}

// Helper Metadata Warna & Deskripsi Klasifikasi (Mengutamakan r, g, b dari tabel bc_tipe)
$getKlasMeta = function($name) use (&$bcTipeColors) {
    $n = strtolower(trim($name));

    // 1. Cek langsung kecocokan persis di $bcTipeColors
    if (isset($bcTipeColors[$n])) {
        $c = $bcTipeColors[$n];
        return ['color' => $c['rgb'], 'r' => $c['r'], 'g' => $c['g'], 'b' => $c['b'], 'title' => $c['name'], 'hex' => $c['hex']];
    }

    // 2. Cek alias / fuzzy matching terhadap bc_tipe
    $matchKey = null;
    if (strpos($n, 'raw') !== false || strpos($n, 'bahan baku') !== false) {
        $matchKey = 'raw materials';
    } elseif (strpos($n, 'finish') !== false || strpos($n, 'barang jadi') !== false) {
        $matchKey = 'finished goods';
    } elseif (strpos($n, 'progress') !== false || strpos($n, 'wip') !== false || strpos($n, 'dalam proses') !== false) {
        $matchKey = 'work in progress';
    } elseif (strpos($n, 'waste') !== false || strpos($n, 'scrap') !== false || strpos($n, 'afval') !== false || strpos($n, 'limbah') !== false) {
        $matchKey = 'wastes';
    } elseif (strpos($n, 'part machine') !== false || strpos($n, 'spare') !== false) {
        $matchKey = 'sparepart';
    } elseif (strpos($n, 'machine') !== false) {
        $matchKey = 'machine';
    } elseif (strpos($n, 'robot') !== false) {
        $matchKey = 'robot';
    } elseif (strpos($n, 'mold') !== false || strpos($n, 'cetakan') !== false || strpos($n, 'mould') !== false) {
        $matchKey = 'mold';
    } elseif (strpos($n, 'tool') !== false || strpos($n, 'alat') !== false) {
        $matchKey = 'tools';
    } elseif (strpos($n, 'equip') !== false || strpos($n, 'peralatan') !== false) {
        $matchKey = 'factory equipment';
    } elseif (strpos($n, 'support') !== false) {
        $matchKey = 'supporting material';
    } elseif (strpos($n, 'office') !== false) {
        $matchKey = 'office equipments';
    }

    if ($matchKey && isset($bcTipeColors[$matchKey])) {
        $c = $bcTipeColors[$matchKey];
        return ['color' => $c['rgb'], 'r' => $c['r'], 'g' => $c['g'], 'b' => $c['b'], 'title' => $c['name'], 'hex' => $c['hex']];
    }

    // 3. Fallback bila tidak ditemukan di bc_tipe
    $palette = ['#722ed1', '#eb2f96', '#13c2c2', '#2f54eb', '#fa541c', '#fa8c16', '#a0d911', '#08979c', '#d48806', '#1d39c4', '#531dab'];
    $hash = abs(crc32($name)) % count($palette);
    return ['color' => $palette[$hash], 'r' => 120, 'g' => 120, 'b' => 120, 'title' => $name, 'hex' => $palette[$hash]];
};

// Helper Builder KPI Items untuk Semua Klasifikasi
$buildKpiItems = function($klasList, $kpiCounts, $getKlasMeta) {
    $items = [];
    $handledKlas = [];

    foreach ($klasList as $k) {
        $std = $k['tipe'];
        $stdLower = strtolower($std);
        $cnt = 0;

        foreach ($kpiCounts as $kName => $c) {
            $kn = strtolower(trim($kName));
            $matched = false;

            if ($kn === $stdLower) {
                $matched = true;
            } elseif ($stdLower === 'raw materials') {
                if (in_array($kn, ['raw material', 'raw materials', 'bahan baku'], true)) $matched = true;
            } elseif ($stdLower === 'supporting material') {
                if (in_array($kn, ['supporting material', 'supporting materials', 'bahan penolong'], true)) $matched = true;
            } elseif ($stdLower === 'sample material') {
                if (in_array($kn, ['sample material', 'sample materials'], true)) $matched = true;
            } elseif ($stdLower === 'finished goods') {
                if (in_array($kn, ['finished good', 'finished goods', 'barang jadi'], true)) $matched = true;
            } elseif ($stdLower === 'sample fg') {
                if ($kn === 'sample fg') $matched = true;
            } elseif ($stdLower === 'claim fg') {
                if ($kn === 'claim fg') $matched = true;
            } elseif (strpos($stdLower, 'progress') !== false || strpos($stdLower, 'wip') !== false || strpos($stdLower, 'dalam proses') !== false) {
                if (strpos($kn, 'progress') !== false || strpos($kn, 'wip') !== false || strpos($kn, 'dalam proses') !== false) $matched = true;
            } elseif (strpos($stdLower, 'waste') !== false || strpos($stdLower, 'scrap') !== false || strpos($stdLower, 'limbah') !== false || strpos($stdLower, 'afval') !== false) {
                if (strpos($kn, 'waste') !== false || strpos($kn, 'scrap') !== false || strpos($kn, 'limbah') !== false || strpos($kn, 'afval') !== false) $matched = true;
            } elseif (strpos($stdLower, 'part machine') !== false || strpos($stdLower, 'spare') !== false) {
                if (strpos($kn, 'part machine') !== false || strpos($kn, 'spare') !== false) $matched = true;
            } elseif (strpos($stdLower, 'capital') !== false || strpos($stdLower, 'modal') !== false) {
                if (strpos($kn, 'capital') !== false || strpos($kn, 'modal') !== false) $matched = true;
            } elseif (strpos($stdLower, 'machine') !== false) {
                if (strpos($kn, 'machine') !== false && strpos($kn, 'part') === false) $matched = true;
            } elseif (strpos($stdLower, 'robot') !== false) {
                if (strpos($kn, 'robot') !== false) $matched = true;
            } elseif (strpos($stdLower, 'mold') !== false) {
                if (strpos($kn, 'mold') !== false || strpos($kn, 'mould') !== false) $matched = true;
            } elseif (strpos($stdLower, 'tool') !== false) {
                if (strpos($kn, 'tool') !== false) $matched = true;
            } elseif (strpos($stdLower, 'equip') !== false) {
                if (strpos($kn, 'equip') !== false) $matched = true;
            }

            if ($matched && !isset($handledKlas[$kName])) {
                $cnt += $c;
                $handledKlas[$kName] = true;
            }
        }

        $meta = $getKlasMeta($std);
        $items[] = [
            'name' => $std,
            'grp' => trim((string)($k['grp'] ?? '')),
            'count' => $cnt,
            'color' => $meta['color'],
            'r' => $meta['r'],
            'g' => $meta['g'],
            'b' => $meta['b'],
            'hex' => $meta['hex'] ?? '',
            'title' => $meta['title']
        ];
    }

    // Klasifikasi lain di database yang belum terdaftar di $klasList (misal Unclassified atau nama custom)
    foreach ($kpiCounts as $kName => $c) {
        if (!isset($handledKlas[$kName]) && $c > 0) {
            $meta = $getKlasMeta($kName);
            $items[] = [
                'name' => $kName,
                'count' => $c,
                'color' => $meta['color'],
                'r' => $meta['r'],
                'g' => $meta['g'],
                'b' => $meta['b'],
                'hex' => $meta['hex'] ?? '',
                'title' => $meta['title']
            ];
            $handledKlas[$kName] = true;
        }
    }

    return $items;
};

// Cek setting perusahaan: Allow huruf kecil
$allowLowercase = false;
$activeCmpName  = 'Perusahaan';
if (!empty($sessionCmpId)) {
    $qCmp = $koneksi->query("SELECT cmp_name, allow_lowercase_code FROM bc_ceisa_company WHERE cmp_id = '$escSessionCmp' LIMIT 1");
    if ($qCmp && $rCmp = $qCmp->fetch_assoc()) {
        $allowLowercase = ((int)$rCmp['allow_lowercase_code'] === 1);
        $activeCmpName  = $rCmp['cmp_name'];
    }
} else if (isset($_SESSION['company_allow_lowercase'])) {
    $allowLowercase = ((int)$_SESSION['company_allow_lowercase'] === 1);
    $activeCmpName  = $_SESSION['company_name'] ?? 'Perusahaan';
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$action = $_REQUEST['action'] ?? $_POST['action'] ?? $_GET['action'] ?? '';

function sendMaterialJson($payload) {
    $json = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        $json = json_encode(['status' => 'ERROR', 'message' => 'JSON encode gagal: ' . json_last_error_msg()]);
    }
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        $acceptEnc = strtolower((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''));
        if (strpos($acceptEnc, 'gzip') !== false && function_exists('gzencode') && strlen($json) >= 1024) {
            $gz = gzencode($json, 6);
            if ($gz !== false) {
                header('Content-Encoding: gzip');
                header('Vary: Accept-Encoding');
                header('Content-Length: ' . strlen($gz));
                echo $gz;
                exit;
            }
        }
        header('Content-Length: ' . strlen($json));
    }
    echo $json;
    exit;
}

// Alert counts dimuat async lewat action=get_audit_alerts (di-skip otomatis saat Fast Mode aktif)
$cntInvalidKlas = 0;
$cntDiffSatuan = 0;
$cntInvalidSatuan = 0;
$cntPendingApproval = 0;

// Helper bersama daftar 11 Departemen Resmi PT Framas Indonesia
function getOfficialFramasDepts() {
    return [
        'Moldshop'     => ['icon' => 'fa-industry',      'color' => '#fa8c16', 'code' => 'FI85', 'id' => 'valKpiMoldshop'],
        'Maintenance'  => ['icon' => 'fa-wrench',        'color' => '#f5222d', 'code' => 'FI86', 'id' => 'valKpiMaintenance'],
        'Production'   => ['icon' => 'fa-gears',         'color' => '#13c2c2', 'code' => 'FI87', 'id' => 'valKpiProduction'],
        'GA/Secretary' => ['icon' => 'fa-folder-open',   'color' => '#eb2f96', 'code' => 'FI88', 'id' => 'valKpiGA'],
        'IT'           => ['icon' => 'fa-laptop-code',   'color' => '#2f54eb', 'code' => 'FI89', 'id' => 'valKpiIT'],
        'HRD'          => ['icon' => 'fa-users',         'color' => '#722ed1', 'code' => 'FI90', 'id' => 'valKpiHRD'],
        'Lean'         => ['icon' => 'fa-chart-line',    'color' => '#52c41a', 'code' => 'FI91', 'id' => 'valKpiLean'],
        'QA/QC/HSE'    => ['icon' => 'fa-shield-halved', 'color' => '#faad14', 'code' => 'FI92', 'id' => 'valKpiQA'],
        'LAB'          => ['icon' => 'fa-flask',         'color' => '#1890ff', 'code' => 'FI93', 'id' => 'valKpiLAB'],
        'Dev'          => ['icon' => 'fa-lightbulb',     'color' => '#fa541c', 'code' => 'FI94', 'id' => 'valKpiDev'],
        'Automation'   => ['icon' => 'fa-robot',         'color' => '#1d39c4', 'code' => 'FI96', 'id' => 'valKpiAuto']
    ];
}

// Satuan CEISA 4.0 standar (UN/CEFACT Rec 20) & pengecualian operasional (PR) yang melengkapi bc_ceisa_reff
function getSupplementalCeisaSatuan() {
    return [
        'PR'  => 'Pair (Pasang)',
        'MTR' => 'Metre',
        'LTR' => 'Litre',
        'GRM' => 'Gram',
        'TNE' => 'Tonne (metric ton)',
        'NIU' => 'Number of international units',
        'UNT' => 'Unit',
    ];
}

// Katalog lengkap Satuan Resmi CEISA 4.0 dari bc_ceisa_reff (tanpa menyaring status='N') + suplemen standar
function getValidCeisaSatuanCatalog($koneksi) {
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $catalog = [];
    $q = $koneksi->query("SELECT UPPER(TRIM(kode)) AS kd, MAX(TRIM(teks)) AS teks
                          FROM bc_ceisa_reff
                          WHERE reff = 'SATUAN BARANG'
                            AND kode IS NOT NULL
                            AND TRIM(kode) != ''
                            AND TRIM(kode) != '--'
                          GROUP BY UPPER(TRIM(kode))");
    if ($q) {
        while ($r = $q->fetch_assoc()) {
            $kd = strtoupper(trim((string)($r['kd'] ?? '')));
            if ($kd !== '') {
                $catalog[$kd] = trim((string)($r['teks'] ?? ''));
            }
        }
    }

    foreach (getSupplementalCeisaSatuan() as $kd => $teks) {
        if (!isset($catalog[$kd]) || $catalog[$kd] === '') {
            $catalog[$kd] = $teks;
        }
    }

    $cached = $catalog;
    return $cached;
}

// Daftar satuan CEISA terurut dengan kode paling umum di bagian atas untuk dropdown
function getValidCeisaSatuanDropdownList($koneksi) {
    $catalog = getValidCeisaSatuanCatalog($koneksi);
    $priorityOrder = [
        'PCE', 'KGM', 'PR', 'NPR', 'SET', 'MTR', 'LTR', 'GRM', 'TNE',
        'NIU', 'UNT', 'RO', 'NRL', 'BX', 'PK', 'PA', 'CT', 'SA', 'ST',
        'DZN', 'YRD', 'EA', 'SHT', 'CMT', 'MMT', 'MTK', 'MTQ', 'CJ',
        'RL', 'BO', 'TU', 'GRO', 'RM', 'NMB', 'NMP', 'H87'
    ];
    $priorityRank = array_flip($priorityOrder);

    $list = [];
    foreach ($catalog as $kd => $teks) {
        $list[] = ['kode' => $kd, 'teks' => $teks];
    }
    usort($list, function ($a, $b) use ($priorityRank) {
        $ra = $priorityRank[$a['kode']] ?? PHP_INT_MAX;
        $rb = $priorityRank[$b['kode']] ?? PHP_INT_MAX;
        if ($ra !== $rb) {
            return $ra <=> $rb;
        }
        return strcmp($a['kode'], $b['kode']);
    });
    return $list;
}

// Pemetaan otomatis satuan non-standar ke kode resmi CEISA 4.0 (tidak termasuk PR)
function getAutoCeisaSatuanMap() {
    return [
        'PRS'    => ['code' => 'NPR', 'desc' => 'Number of pairs (Pasang)'],
        'PASANG' => ['code' => 'NPR', 'desc' => 'Number of pairs (Pasang)'],
        'KG'     => ['code' => 'KGM', 'desc' => 'Kilogram (Kg)'],
        'KGS'    => ['code' => 'KGM', 'desc' => 'Kilogram (Kg)'],
        'KILO'   => ['code' => 'KGM', 'desc' => 'Kilogram (Kg)'],
        'PCS'    => ['code' => 'PCE', 'desc' => 'Piece (Buah / Pcs)'],
        'PC'     => ['code' => 'PCE', 'desc' => 'Piece (Buah / Pcs)'],
        'BH'     => ['code' => 'PCE', 'desc' => 'Piece (Buah / Pcs)'],
        'BUAH'   => ['code' => 'PCE', 'desc' => 'Piece (Buah / Pcs)'],
        'BJ'     => ['code' => 'PCE', 'desc' => 'Piece (Biji / Pcs)'],
        'M'      => ['code' => 'MTR', 'desc' => 'Metre (Meter)'],
        'METER'  => ['code' => 'MTR', 'desc' => 'Metre (Meter)'],
        'L'      => ['code' => 'LTR', 'desc' => 'Litre (Liter)'],
        'LITER'  => ['code' => 'LTR', 'desc' => 'Litre (Liter)'],
        'G'      => ['code' => 'GRM', 'desc' => 'Gram (Gram)'],
        'GR'     => ['code' => 'GRM', 'desc' => 'Gram (Gram)'],
        'GRAM'   => ['code' => 'GRM', 'desc' => 'Gram (Gram)'],
        'TON'    => ['code' => 'TNE', 'desc' => 'Tonne (Ton)'],
        'TONS'   => ['code' => 'TNE', 'desc' => 'Tonne (Ton)'],
        'ROL'    => ['code' => 'RO',  'desc' => 'Roll (Gulung)'],
        'ROLL'   => ['code' => 'RO',  'desc' => 'Roll (Gulung)'],
        'RL'     => ['code' => 'RO',  'desc' => 'Roll (Gulung)'],
        'BOX'    => ['code' => 'BX',  'desc' => 'Box (Kotak / Dus)'],
        'KOTAK'  => ['code' => 'BX',  'desc' => 'Box (Kotak / Dus)'],
        'DUS'    => ['code' => 'BX',  'desc' => 'Box (Kotak / Dus)'],
        'LUSIN'  => ['code' => 'DZN', 'desc' => 'Dozen (Lusin)'],
        'DZ'     => ['code' => 'DZN', 'desc' => 'Dozen (Lusin)'],
        'LEMBAR' => ['code' => 'ST',  'desc' => 'Sheet (Lembar)'],
        'LBR'    => ['code' => 'ST',  'desc' => 'Sheet (Lembar)'],
        'YD'     => ['code' => 'YRD', 'desc' => 'Yard'],
        'YARD'   => ['code' => 'YRD', 'desc' => 'Yard'],
        'PAKET'  => ['code' => 'SET', 'desc' => 'Set (Paket)'],
        'PAC'    => ['code' => 'PK',  'desc' => 'Pack (Pak / Kemasan)'],
        'PKG'    => ['code' => 'PK',  'desc' => 'Pack (Pak / Kemasan)'],
        'PAK'    => ['code' => 'PK',  'desc' => 'Pack (Pak / Kemasan)'],
    ];
}

// Ambil kelompok satuan master yang tidak termasuk katalog CEISA 4.0 + PR
function getInvalidSatuanGroups($koneksi, $cmpFilterMat, $withSamples = true) {
    $validCatalog = getValidCeisaSatuanCatalog($koneksi);
    $selectSamples = $withSamples
        ? ", GROUP_CONCAT(m.KODE_BARANG ORDER BY m.KODE_BARANG SEPARATOR ', ') AS sample_kode,
             GROUP_CONCAT(m.URAIAN ORDER BY m.KODE_BARANG SEPARATOR ' || ') AS sample_uraian"
        : "";
    $sqlInv = "SELECT
        UPPER(TRIM(m.KODE_SATUAN)) AS satuan_invalid,
        COUNT(1) AS jml_item
        $selectSamples
    FROM bc_material m
    WHERE m.KODE_SATUAN IS NOT NULL
      AND TRIM(m.KODE_SATUAN) != ''
      AND TRIM(m.KODE_SATUAN) != '-'
      $cmpFilterMat
    GROUP BY UPPER(TRIM(m.KODE_SATUAN))
    ORDER BY jml_item DESC";

    $rows = [];
    $qRes = $koneksi->query($sqlInv);
    if ($qRes) {
        while ($r = $qRes->fetch_assoc()) {
            $sat = strtoupper(trim((string)($r['satuan_invalid'] ?? '')));
            if ($sat !== '' && !isset($validCatalog[$sat])) {
                $rows[] = $r;
            }
        }
    }
    return $rows;
}

// Kondisi SQL untuk mencocokkan satuan transaksi terhadap katalog CEISA 4.0
function buildValidCeisaSatuanSqlCondition($koneksi, $columnExpr) {
    $supCodes = array_map(function ($k) use ($koneksi) {
        return "'" . $koneksi->real_escape_string($k) . "'";
    }, array_keys(getSupplementalCeisaSatuan()));
    $supIn = implode(',', $supCodes);
    return "(UPPER(TRIM($columnExpr)) IN (SELECT UPPER(TRIM(kode)) FROM bc_ceisa_reff WHERE reff = 'SATUAN BARANG' AND kode IS NOT NULL AND TRIM(kode) != '' AND TRIM(kode) != '--') OR UPPER(TRIM($columnExpr)) IN ($supIn))";
}

// Helper bersama kondisi SQL KLAS (konsisten untuk list, list_distinct, list_daily_stock, & Dept KPI)
function buildMaterialKlasCondition($koneksi, $klas) {
    $klas = trim((string)$klas);
    if ($klas === '') return '';
    $escKlas = $koneksi->real_escape_string($klas);
    $lower   = strtolower($klas);

    // Dukungan Group RM & Group FG (menggabungkan klas-klas anggota grup secara dinamis dari bc_tipe + fallback standar)
    if ($lower === 'group:rm' || $lower === 'group_rm' || $lower === 'rm') {
        $rmList = ['Raw Materials', 'Raw Material', 'Bahan Baku', 'Sample Material', 'Supporting Material', 'Supporting Materials', 'Bahan Penolong'];
        $qGrp = @$koneksi->query("SELECT tipe FROM bc_tipe WHERE grp = 'RM'");
        if ($qGrp) {
            while ($rg = $qGrp->fetch_row()) {
                if (trim((string)$rg[0]) !== '') $rmList[] = trim((string)$rg[0]);
            }
        }
        $rmIn = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], array_values(array_unique($rmList)))) . "'";
        return "m.KLAS IN ($rmIn)";
    }
    if ($lower === 'group:fg' || $lower === 'group_fg' || $lower === 'fg') {
        $fgList = ['Finished Goods', 'Finished Good', 'Barang Jadi', 'Sample FG', 'Claim FG'];
        $qGrp = @$koneksi->query("SELECT tipe FROM bc_tipe WHERE grp = 'FG'");
        if ($qGrp) {
            while ($rg = $qGrp->fetch_row()) {
                if (trim((string)$rg[0]) !== '') $fgList[] = trim((string)$rg[0]);
            }
        }
        $fgIn = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], array_values(array_unique($fgList)))) . "'";
        return "m.KLAS IN ($fgIn)";
    }

    if (in_array($lower, ['sample material', 'sample fg', 'claim fg', 'supporting material', 'supporting materials'], true)) {
        return "(m.KLAS = '$escKlas' OR TRIM(m.KLAS) = '$escKlas')";
    }

    $patterns = [
        ['keys' => ['raw material', 'raw materials', 'bahan baku'], 'sql' => "(m.KLAS = '%s' OR m.KLAS IN ('Raw Materials','Raw Material','Bahan Baku'))"],
        ['keys' => ['finished good', 'finished goods', 'barang jadi'], 'sql' => "(m.KLAS = '%s' OR m.KLAS IN ('Finished Goods','Finished Good','Barang Jadi'))"],
        ['keys' => ['progress', 'wip', 'dalam proses'],  'sql' => "(m.KLAS = '%s' OR m.KLAS LIKE '%%Progress%%' OR m.KLAS LIKE '%%WIP%%' OR m.KLAS LIKE '%%Dalam Proses%%')"],
        ['keys' => ['waste', 'scrap', 'limbah', 'afval'], 'sql' => "(m.KLAS = '%s' OR m.KLAS LIKE '%%Waste%%' OR m.KLAS LIKE '%%Scrap%%' OR m.KLAS LIKE '%%Limbah%%')"],
        ['keys' => ['part machine', 'spare'],            'sql' => "(m.KLAS = '%s' OR m.KLAS LIKE '%%Part Machine%%' OR m.KLAS LIKE '%%Spare%%')"],
        ['keys' => ['capital', 'modal'],                 'sql' => "(m.KLAS = '%s' OR m.KLAS LIKE '%%Capital%%')"],
        ['keys' => ['machine'],                          'sql' => "(m.KLAS = '%s' OR (m.KLAS LIKE '%%Machine%%' AND m.KLAS NOT LIKE '%%Part%%'))"],
        ['keys' => ['robot'],                            'sql' => "(m.KLAS = '%s' OR m.KLAS LIKE '%%Robot%%')"],
        ['keys' => ['mold'],                             'sql' => "(m.KLAS = '%s' OR m.KLAS LIKE '%%Mold%%' OR m.KLAS LIKE '%%Mould%%')"],
        ['keys' => ['tool'],                             'sql' => "(m.KLAS = '%s' OR m.KLAS LIKE '%%Tool%%')"],
        ['keys' => ['equip'],                            'sql' => "(m.KLAS = '%s' OR m.KLAS LIKE '%%Equipment%%')"],
        ['keys' => ['unclassified'],                     'sql' => "(m.KLAS = '%s' OR m.KLAS IS NULL OR TRIM(m.KLAS) = '')"],
    ];

    foreach ($patterns as $p) {
        foreach ($p['keys'] as $kw) {
            if (strpos($lower, $kw) !== false) {
                return sprintf($p['sql'], $escKlas);
            }
        }
    }
    return "(m.KLAS = '$escKlas' OR TRIM(m.KLAS) = '$escKlas')";
}

// Helper bersama kondisi SQL LOKASI / Departemen
function buildMaterialLokasiCondition($koneksi, $lokasi) {
    $lokasi = trim((string)$lokasi);
    if ($lokasi === '') return '';
    if ($lokasi === 'ALL_DEPT') {
        return "m.LOKASI IS NOT NULL AND TRIM(m.LOKASI) != '' AND TRIM(m.LOKASI) != '-'";
    }
    if ($lokasi === '(Tanpa Dept)') {
        return "(m.LOKASI IS NULL OR TRIM(m.LOKASI) = '' OR TRIM(m.LOKASI) = '-')";
    }
    $escLokasi = $koneksi->real_escape_string($lokasi);
    return "(m.LOKASI LIKE '%$escLokasi%')";
}

// Helper bersama kondisi SQL Status Transaksi bc_1ab2 (HAS_TX = pernah ada transaksi, NO_TX = master baru/belum ada)
function buildMaterialTxStatusCondition($txStatus, $perPlant = true) {
    $txStatus = strtoupper(trim((string)$txStatus));
    if ($txStatus === 'HAS_TX') {
        return $perPlant
            ? "EXISTS (SELECT 1 FROM bc_1ab2 b WHERE b.KODE_BARANG = m.KODE_BARANG AND b.cmp_id = m.cmp_id)"
            : "EXISTS (SELECT 1 FROM bc_1ab2 b WHERE b.KODE_BARANG = m.KODE_BARANG)";
    }
    if ($txStatus === 'NO_TX') {
        return $perPlant
            ? "NOT EXISTS (SELECT 1 FROM bc_1ab2 b WHERE b.KODE_BARANG = m.KODE_BARANG AND b.cmp_id = m.cmp_id)"
            : "NOT EXISTS (SELECT 1 FROM bc_1ab2 b WHERE b.KODE_BARANG = m.KODE_BARANG)";
    }
    return '';
}

// Helper kondisi SQL Status Aktif (Y = Aktif, N = Non-Aktif Pre-2020)
function buildMaterialAktifCondition($aktifFilter) {
    $a = strtoupper(trim((string)$aktifFilter));
    if ($a === 'Y') {
        return "(m.AKTIF IS NULL OR TRIM(m.AKTIF) = '' OR UPPER(TRIM(m.AKTIF)) <> 'N')";
    }
    if ($a === 'N') {
        return "UPPER(TRIM(COALESCE(m.AKTIF, ''))) = 'N'";
    }
    return '';
}

// Helper bersama perkaya baris Master Barang dengan jumlah & ringkasan transaksi bc_1ab2 (pakai cache ringkasan + fallback idx_1ab2_kode)
function enrichMaterialRowsWithBc1ab2Stats($koneksi, array &$rows, $perPlant = true) {
    if (empty($rows)) return;

    $byPlantKode = [];
    $byKodeAll   = [];
    $loadedFromCache = false;

    if (function_exists('loadAllBc1ab2StatsFromCache')) {
        $cachedStats = loadAllBc1ab2StatsFromCache($koneksi, $perPlant);
        if (is_array($cachedStats)) {
            $byPlantKode = $cachedStats['byPlantKode'];
            $byKodeAll   = $cachedStats['byKodeAll'];
            $loadedFromCache = true;
            unset($cachedStats);
        }
    }

    if (!$loadedFromCache) {
        $kodesMap = [];
        foreach ($rows as $r) {
            $k = (string)($r['KODE_BARANG'] ?? '');
            if ($k !== '') $kodesMap[$k] = true;
        }
        if (empty($kodesMap)) return;

        $kodeChunks = array_chunk(array_keys($kodesMap), 800);
        foreach ($kodeChunks as $chunk) {
            $inList = implode(',', array_map(function($k) use ($koneksi) {
                return "'" . $koneksi->real_escape_string($k) . "'";
            }, $chunk));
            $sqlTx = "SELECT cmp_id, KODE_BARANG,
                             COUNT(1) AS tx_cnt,
                             SUM(CASE WHEN AB = 'A' THEN 1 ELSE 0 END) AS tx_in,
                             SUM(CASE WHEN AB = 'B' THEN 1 ELSE 0 END) AS tx_out,
                             MAX(TANGGAL_DAFTAR) AS last_dt
                      FROM bc_1ab2
                      WHERE KODE_BARANG IN ($inList)
                      GROUP BY cmp_id, KODE_BARANG";
            $qTx = $koneksi->query($sqlTx);
            if (!$qTx) continue;
            while ($t = $qTx->fetch_assoc()) {
                $cmp = strtoupper(trim((string)($t['cmp_id'] ?? '')));
                $kbRaw = (string)($t['KODE_BARANG'] ?? '');
                $kbKey = strtolower(trim($kbRaw));
                $cnt = (int)($t['tx_cnt'] ?? 0);
                $inC = (int)($t['tx_in'] ?? 0);
                $outC = (int)($t['tx_out'] ?? 0);
                $lastDt = (string)($t['last_dt'] ?? '');

                if ($perPlant) {
                    $pk = $cmp . '|' . $kbKey;
                    if (!isset($byPlantKode[$pk])) {
                        $byPlantKode[$pk] = ['cnt' => 0, 'in' => 0, 'out' => 0, 'last_dt' => ''];
                    }
                    $byPlantKode[$pk]['cnt'] += $cnt;
                    $byPlantKode[$pk]['in']  += $inC;
                    $byPlantKode[$pk]['out'] += $outC;
                    if ($lastDt !== '' && $lastDt > $byPlantKode[$pk]['last_dt']) {
                        $byPlantKode[$pk]['last_dt'] = $lastDt;
                    }
                }

                if (!isset($byKodeAll[$kbKey])) {
                    $byKodeAll[$kbKey] = ['cnt' => 0, 'in' => 0, 'out' => 0, 'last_dt' => '', 'plants' => []];
                }
                $byKodeAll[$kbKey]['cnt'] += $cnt;
                $byKodeAll[$kbKey]['in']  += $inC;
                $byKodeAll[$kbKey]['out'] += $outC;
                if ($lastDt !== '' && $lastDt > $byKodeAll[$kbKey]['last_dt']) {
                    $byKodeAll[$kbKey]['last_dt'] = $lastDt;
                }
                if ($cmp !== '') {
                    $byKodeAll[$kbKey]['plants'][$cmp] = ($byKodeAll[$kbKey]['plants'][$cmp] ?? 0) + $cnt;
                }
            }
            $qTx->free();
        }
        unset($kodesMap, $kodeChunks);
    }

    foreach ($rows as &$r) {
        $kbKey = strtolower(trim((string)($r['KODE_BARANG'] ?? '')));
        $cmp   = strtoupper(trim((string)($r['cmp_id'] ?? '')));
        $allInfo = $byKodeAll[$kbKey] ?? ['cnt' => 0, 'in' => 0, 'out' => 0, 'last_dt' => '', 'plants' => []];
        $plantsParts = [];
        foreach ($allInfo['plants'] as $pName => $pCnt) {
            $plantsParts[] = $pName . ': ' . $pCnt;
        }
        $plantsSummary = implode(', ', $plantsParts);

        if ($perPlant) {
            $pInfo = $byPlantKode[$cmp . '|' . $kbKey] ?? ['cnt' => 0, 'in' => 0, 'out' => 0, 'last_dt' => ''];
            $r['bc1ab2_cnt']       = $pInfo['cnt'];
            $r['bc1ab2_in']        = $pInfo['in'];
            $r['bc1ab2_out']       = $pInfo['out'];
            $r['bc1ab2_last_dt']   = $pInfo['last_dt'];
            $r['bc1ab2_other_cnt'] = max(0, $allInfo['cnt'] - $pInfo['cnt']);
            $r['bc1ab2_plants']    = $plantsSummary;
        } else {
            $r['bc1ab2_cnt']       = $allInfo['cnt'];
            $r['bc1ab2_in']        = $allInfo['in'];
            $r['bc1ab2_out']       = $allInfo['out'];
            $r['bc1ab2_last_dt']   = $allInfo['last_dt'];
            $r['bc1ab2_other_cnt'] = 0;
            $r['bc1ab2_plants']    = $plantsSummary;
        }
    }
    unset($r, $byPlantKode, $byKodeAll);
}

// Helper bersama hitung jumlah barang per Departemen sesuai filter aktif (Plant + KLAS + SubKlas + Search)
function computeMaterialDeptStats($koneksi, $whereSqlWithoutLokasi, $isDistinct = false) {
    $officialDepts   = getOfficialFramasDepts();
    $deptCounts      = array_fill_keys(array_keys($officialDepts), 0);
    $allDeptTotal    = 0;
    $unassignedTotal = 0;

    $whereClause = trim((string)$whereSqlWithoutLokasi);
    if ($whereClause !== '' && stripos($whereClause, 'WHERE') !== 0) {
        $whereClause = 'WHERE ' . $whereClause;
    }

    $countExpr = $isDistinct ? "COUNT(DISTINCT m.KODE_BARANG)" : "COUNT(1)";
    $sql = "SELECT IFNULL(NULLIF(TRIM(m.LOKASI), ''), '') AS d_name, $countExpr AS cnt
            FROM bc_material m
            $whereClause
            GROUP BY d_name";
    $qDept = $koneksi->query($sql);
    if ($qDept) {
        while ($rd = $qDept->fetch_assoc()) {
            $rawD = (string)$rd['d_name'];
            $c    = (int)$rd['cnt'];
            if ($rawD === '' || $rawD === '-') {
                $unassignedTotal += $c;
                continue;
            }
            $matched = false;
            foreach ($officialDepts as $dKey => $dMeta) {
                if (stripos($rawD, $dKey) !== false || stripos($rawD, $dMeta['code']) !== false) {
                    $deptCounts[$dKey] += $c;
                    $allDeptTotal += $c;
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                // Non-empty custom LOKASI tetap dihitung ke total berdepartemen
                $allDeptTotal += $c;
            }
        }
    }

    $qScopeTotal = $koneksi->query("SELECT $countExpr FROM bc_material m $whereClause");
    $scopeTotal  = $qScopeTotal ? (int)($qScopeTotal->fetch_row()[0] ?? 0) : ($allDeptTotal + $unassignedTotal);

    return [
        'dept_counts'      => $deptCounts,
        'all_dept_total'   => $allDeptTotal,
        'unassigned_total' => $unassignedTotal,
        'scope_total'      => $scopeTotal,
    ];
}

// Helper bersama hitung KPI Total Items & per-Klasifikasi sesuai Plant + Status Aktif (Y / N / Semua)
function computeMaterialKpiSummary($koneksi, $plant, $aktifFilter, $isDistinct, $klasList, $buildKpiItems, $getKlasMeta) {
    $kpiWhereParts = [];
    if (!$isDistinct && !empty($plant) && $plant !== 'ALL' && $plant !== 'SEMUA') {
        $escPlant = $koneksi->real_escape_string($plant);
        $kpiWhereParts[] = "m.cmp_id = '$escPlant'";
    }
    $aktifCond = buildMaterialAktifCondition($aktifFilter);
    if ($aktifCond !== '') {
        $kpiWhereParts[] = $aktifCond;
    }
    $kpiWhereSql = !empty($kpiWhereParts) ? ('WHERE ' . implode(' AND ', $kpiWhereParts)) : '';

    $countExpr = $isDistinct ? "COUNT(DISTINCT m.KODE_BARANG)" : "COUNT(1)";
    $kpiTotal = (int)($koneksi->query("SELECT $countExpr FROM bc_material m $kpiWhereSql")->fetch_row()[0] ?? 0);

    $kpiCounts = [];
    $qKpiCounts = $koneksi->query("SELECT IFNULL(NULLIF(TRIM(m.KLAS), ''), 'Unclassified') AS k_name, $countExpr AS cnt FROM bc_material m $kpiWhereSql GROUP BY k_name ORDER BY cnt DESC");
    if ($qKpiCounts) {
        while ($rc = $qKpiCounts->fetch_assoc()) {
            $kpiCounts[$rc['k_name']] = (int)$rc['cnt'];
        }
    }

    $kpiItems = $buildKpiItems($klasList, $kpiCounts, $getKlasMeta);

    $kpiBb = 0; $kpiFg = 0; $kpiWip = 0;
    $kpiGroupRm = 0; $kpiGroupFg = 0;
    foreach ($kpiItems as $it) {
        $n = strtolower(trim($it['name']));
        $g = strtoupper(trim((string)($it['grp'] ?? '')));
        if (in_array($n, ['raw materials', 'raw material', 'bahan baku'], true)) $kpiBb = $it['count'];
        if (in_array($n, ['finished goods', 'finished good', 'barang jadi'], true)) $kpiFg = $it['count'];
        if (strpos($n, 'progress') !== false || strpos($n, 'wip') !== false) $kpiWip = $it['count'];
        if ($g === 'RM' || in_array($n, ['raw materials', 'sample material', 'supporting material'], true)) {
            $kpiGroupRm += (int)$it['count'];
        }
        if ($g === 'FG' || in_array($n, ['finished goods', 'sample fg', 'claim fg'], true)) {
            $kpiGroupFg += (int)$it['count'];
        }
    }

    return [
        'total'          => $kpiTotal,
        'bahan_baku'     => $kpiBb,
        'finished_goods' => $kpiFg,
        'group_rm'       => $kpiGroupRm,
        'group_fg'       => $kpiGroupFg,
        'wip'            => $kpiWip,
        'items'          => $kpiItems
    ];
}

// 0. AJAX: SIMPAN PREFERENSI DEPARTEMEN TERAKHIR USER (PERMANEN LINTAS SESI & LOGOUT)
if ($action === 'save_last_dept') {
    header('Content-Type: application/json; charset=utf-8');
    $deptVal = trim((string)($_REQUEST['dept'] ?? ''));
    if (function_exists('ceisa_set_user_last_dept')) {
        ceisa_set_user_last_dept($koneksi, $sessionUserId, $deptVal, 'material');
    }
    echo json_encode(['status' => 'OK', 'dept' => $deptVal]);
    exit;
}

// 0B. AJAX: CEK AUDIT ANOMALI (NON-BLOCKING BACKGROUND CHECK, DI-SKIP SAAT FAST MODE)
if ($action === 'get_audit_alerts') {
    header('Content-Type: application/json; charset=utf-8');
    $reqCmp = trim((string)($_GET['cmp_id'] ?? $sessionCmpId));
    if (strtoupper($reqCmp) === 'ALL' || strtoupper($reqCmp) === 'SEMUA') $reqCmp = '';
    $escReqCmp = $koneksi->real_escape_string($reqCmp);

    $cntInvalidKlas = 0;
    $cntDiffSatuan = 0;
    $cntInvalidSatuan = 0;
    $cntPendingApproval = 0;

    $cmpFilter1ab2 = !empty($reqCmp) ? " AND (cmp_id = '$escReqCmp' OR cmp_id = '')" : "";
    try {
        $qInv = $koneksi->query("SELECT COUNT(1) FROM bc_1ab2 WHERE (KLAS IS NULL OR TRIM(KLAS) = '' OR TRIM(KLAS) = '-' OR KLAS NOT IN (SELECT tipe FROM bc_tipe))$cmpFilter1ab2");
        if ($qInv && $rInv = $qInv->fetch_row()) {
            $cntInvalidKlas = (int)($rInv[0] ?? 0);
        }
    } catch (\Throwable $e) {}

    $cmpFilterDiffSat = !empty($reqCmp) ? " AND (t.cmp_id = '$escReqCmp' OR t.cmp_id = '') AND (m.cmp_id = '$escReqCmp' OR m.cmp_id = '')" : "";
    try {
        $qDiffSat = $koneksi->query("SELECT COUNT(DISTINCT m.KODE_BARANG)
                                     FROM bc_material m
                                     JOIN bc_1ab2 t ON m.KODE_BARANG = t.KODE_BARANG AND (m.cmp_id = t.cmp_id OR m.cmp_id = '' OR t.cmp_id = '')
                                     WHERE (t.UNIT != m.KODE_SATUAN OR t.UNIT IS NULL OR TRIM(t.UNIT) = '' OR TRIM(t.UNIT) = '-')
                                       AND m.KODE_SATUAN IS NOT NULL AND TRIM(m.KODE_SATUAN) != '' AND TRIM(m.KODE_SATUAN) != '-'
                                     $cmpFilterDiffSat");
        if ($qDiffSat && $rD = $qDiffSat->fetch_row()) {
            $cntDiffSatuan = (int)($rD[0] ?? 0);
        }
    } catch (\Throwable $e) {}

    $cmpFilterMatSat = !empty($reqCmp) ? "AND (m.cmp_id = '$escReqCmp' OR m.cmp_id = '')" : "";
    try {
        $invalidSatGroups = getInvalidSatuanGroups($koneksi, $cmpFilterMatSat, false);
        foreach ($invalidSatGroups as $gRow) {
            $cntInvalidSatuan += (int)($gRow['jml_item'] ?? 0);
        }
    } catch (\Throwable $e) {}

    $cmpFilterAppr = !empty($reqCmp) ? " AND (cmp_id = '$escReqCmp' OR cmp_id = '')" : "";
    try {
        $qAppr = $koneksi->query("SELECT COUNT(1) FROM bc_material_approval WHERE status = 'PENDING' $cmpFilterAppr");
        if ($qAppr && $rA = $qAppr->fetch_row()) {
            $cntPendingApproval = (int)($rA[0] ?? 0);
        }
    } catch (\Throwable $e) {}

    sendMaterialJson([
        'status'           => 'OK',
        'invalid_klas'     => $cntInvalidKlas,
        'diff_satuan'      => $cntDiffSatuan,
        'invalid_satuan'   => $cntInvalidSatuan,
        'pending_approval' => $cntPendingApproval
    ]);
}

// 1. AJAX: LIST DATA MATERIAL
if ($action === 'list') {
    header('Content-Type: application/json; charset=utf-8');
    $fastMode = !isset($_GET['fast']) || ($_GET['fast'] !== '0' && $_GET['fast'] !== 'false');
    $search   = trim($_GET['q'] ?? '');
    $klas     = trim($_GET['klas'] ?? '');
    $lokasi   = trim($_GET['lokasi'] ?? '');
    $subKlas     = trim($_GET['sub_klas'] ?? '');
    $txStatus    = trim($_GET['tx_status'] ?? '');
    $aktifFilter = trim($_GET['aktif'] ?? '');
    $plant       = trim($_GET['plant'] ?? '');
    if ($plant === '' && isset($_GET['cmp_id']) && $_GET['cmp_id'] !== 'ALL') {
        $plant = trim($_GET['cmp_id']);
    }

    $baseWhere = []; // Filter aktif tanpa LOKASI agar angka per-departemen mencerminkan KLAS/Plant/Search aktif
    $kpiCmpWhere = "";

    if (!empty($plant) && $plant !== 'ALL' && $plant !== 'SEMUA') {
        $escPlant = $koneksi->real_escape_string($plant);
        $baseWhere[] = "m.cmp_id = '$escPlant'";
        $kpiCmpWhere = "WHERE cmp_id = '$escPlant'";
    } else {
        $plant = 'ALL';
        $kpiCmpWhere = "";
    }

    if (!empty($subKlas)) {
        if ($subKlas === '(Tanpa Sub Klas)') {
            $baseWhere[] = "(m.SUB_KLAS IS NULL OR TRIM(m.SUB_KLAS) = '' OR TRIM(m.SUB_KLAS) = '-')";
        } else {
            $escSubKlas = $koneksi->real_escape_string($subKlas);
            $baseWhere[] = "m.SUB_KLAS = '$escSubKlas'";
        }
    }
    $klasCond = buildMaterialKlasCondition($koneksi, $klas);
    if ($klasCond !== '') {
        $baseWhere[] = $klasCond;
    }
    if (!empty($search)) {
        $s = $koneksi->real_escape_string($search);
        $baseWhere[] = "(m.KODE_BARANG LIKE '%$s%' OR m.KODE_BARANG2 LIKE '%$s%' OR m.URAIAN LIKE '%$s%' OR m.POS_TARIF LIKE '%$s%' OR m.MODEL LIKE '%$s%')";
    }
    $txCond = buildMaterialTxStatusCondition($txStatus, true);
    if ($txCond !== '') {
        $baseWhere[] = $txCond;
    }
    $aktifCond = buildMaterialAktifCondition($aktifFilter);
    if ($aktifCond !== '') {
        $baseWhere[] = $aktifCond;
    }

    $where = $baseWhere;
    $lokasiCond = buildMaterialLokasiCondition($koneksi, $lokasi);
    if ($lokasiCond !== '') {
        $where[] = $lokasiCond;
    }

    $limitParam = strtolower(trim($_GET['limit'] ?? '500'));
    $limitSql = ($limitParam !== 'all' && $limitParam !== '0' && is_numeric($limitParam) && (int)$limitParam > 0) ? 'LIMIT ' . (int)$limitParam : '';
    $whereSql     = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
    $baseWhereSql = !empty($baseWhere) ? 'WHERE ' . implode(' AND ', $baseWhere) : '';

    $bomSelect = $fastMode ? "0 AS jml_bom" : "IFNULL(bom.jml_bom, 0) AS jml_bom";
    $bomJoin   = $fastMode ? "" : "LEFT JOIN (SELECT kode_barang, COUNT(1) AS jml_bom FROM bc_ceisa_bom GROUP BY kode_barang) bom ON bom.kode_barang = m.KODE_BARANG";
    $sql = "SELECT 
        m.cmp_id, m.KODE_BARANG, m.KODE_BARANG2, m.URAIAN, m.MODEL, m.POS_TARIF, m.KODE_SATUAN, m.KODE_SATUAN2, m.KONVERSI,
        m.UNIT_PRICE, m.UNIT_PRICE2, m.KODE_VALUTA, m.BERAT, m.KLAS, m.SUB_KLAS, m.STOK_MINIMAL, m.LOKASI, m.NOTE, m.AKTIF,
        m.Old_KodeBarang, m.Old_Klas,
        $bomSelect
    FROM bc_material m
    $bomJoin
    $whereSql
    ORDER BY m.KLAS ASC, m.KODE_BARANG ASC $limitSql";

    $res = $koneksi->query($sql);
    $data = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $data[] = $r;
        }
        $res->free();
    }
    if (!$fastMode) {
        enrichMaterialRowsWithBc1ab2Stats($koneksi, $data, true);
    }

    // Hitung KPI Dinamis per Klasifikasi sesuai Plant + Status Aktif (Y / N / Semua)
    $kpiSummary = computeMaterialKpiSummary($koneksi, $plant, $aktifFilter, false, $klasList, $buildKpiItems, $getKlasMeta);

    // Hitung KPI Departemen Dinamis sesuai kategori KLAS, Plant, SubKlas, & Search yang sedang dipilih
    $deptStats       = computeMaterialDeptStats($koneksi, $baseWhereSql, false);
    $deptCounts      = $deptStats['dept_counts'];
    $allDeptTotal    = $deptStats['all_dept_total'];
    $unassignedTotal = $deptStats['unassigned_total'];
    $deptScopeTotal  = $deptStats['scope_total'];

    sendMaterialJson([
        'status'                => 'OK',
        'fast_mode'             => $fastMode ? 1 : 0,
        'data'                  => $data,
        'count'                 => count($data),
        'dept_counts'           => $deptCounts,
        'dept_scope_total'      => $deptScopeTotal,
        'all_dept_total'        => $allDeptTotal,
        'unassigned_dept_total' => $unassignedTotal,
        'kpi'                   => array_merge($kpiSummary, [
            'dept_counts'           => $deptCounts,
            'dept_scope_total'      => $deptScopeTotal,
            'all_dept_total'        => $allDeptTotal,
            'unassigned_dept_total' => $unassignedTotal
        ])
    ]);
}

// 1B-2. AJAX: LIST MASTER BARANG DISTINCT LINTAS PLANT (MATRIKS CENTANG HIJAU)
if ($action === 'list_distinct') {
    header('Content-Type: application/json; charset=utf-8');
    $fastMode = !isset($_GET['fast']) || ($_GET['fast'] !== '0' && $_GET['fast'] !== 'false');
    $search      = trim($_GET['q'] ?? '');
    $klas        = trim($_GET['klas'] ?? '');
    $lokasi      = trim($_GET['lokasi'] ?? '');
    $txStatus    = trim($_GET['tx_status'] ?? '');
    $aktifFilter = trim($_GET['aktif'] ?? '');
    
    $baseWhere = [];
    $klasCond = buildMaterialKlasCondition($koneksi, $klas);
    if ($klasCond !== '') $baseWhere[] = $klasCond;
    if (!empty($search)) {
        $s = $koneksi->real_escape_string($search);
        $baseWhere[] = "(m.KODE_BARANG LIKE '%$s%' OR m.URAIAN LIKE '%$s%' OR m.MODEL LIKE '%$s%' OR m.POS_TARIF LIKE '%$s%')";
    }
    $txCond = buildMaterialTxStatusCondition($txStatus, false);
    if ($txCond !== '') $baseWhere[] = $txCond;
    $aktifCond = buildMaterialAktifCondition($aktifFilter);
    if ($aktifCond !== '') $baseWhere[] = $aktifCond;

    $where = $baseWhere;
    $lokasiCond = buildMaterialLokasiCondition($koneksi, $lokasi);
    if ($lokasiCond !== '') $where[] = $lokasiCond;

    $limitParam = strtolower(trim($_GET['limit'] ?? '500'));
    $limitSql = ($limitParam !== 'all' && $limitParam !== '0' && is_numeric($limitParam) && (int)$limitParam > 0) ? 'LIMIT ' . (int)$limitParam : '';
    $whereSql     = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
    $baseWhereSql = !empty($baseWhere) ? 'WHERE ' . implode(' AND ', $baseWhere) : '';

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
        COUNT(DISTINCT m.cmp_id) AS total_plant
    FROM bc_material m
    $whereSql
    GROUP BY m.KODE_BARANG
    ORDER BY m.KODE_BARANG ASC
    $limitSql";

    $res = $koneksi->query($sql);
    $data = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $data[] = $r;
        }
        $res->free();
    }
    if (!$fastMode) {
        enrichMaterialRowsWithBc1ab2Stats($koneksi, $data, false);
    }
    $deptStats = computeMaterialDeptStats($koneksi, $baseWhereSql, true);
    $kpiSummary = computeMaterialKpiSummary($koneksi, 'ALL', $aktifFilter, true, $klasList, $buildKpiItems, $getKlasMeta);

    sendMaterialJson([
        'status'                => 'OK',
        'fast_mode'             => $fastMode ? 1 : 0,
        'data'                  => $data,
        'count'                 => count($data),
        'dept_counts'           => $deptStats['dept_counts'],
        'dept_scope_total'      => $deptStats['scope_total'],
        'all_dept_total'        => $deptStats['all_dept_total'],
        'unassigned_dept_total' => $deptStats['unassigned_total'],
        'kpi'                   => $kpiSummary
    ]);
}

// 1B-3. AJAX: LAPORAN STOK PER HARI INI LINTAS PLANT (REALTIME STOCK BREAKDOWN)
if ($action === 'list_daily_stock') {
    header('Content-Type: application/json; charset=utf-8');
    $fastMode = !isset($_GET['fast']) || ($_GET['fast'] !== '0' && $_GET['fast'] !== 'false');
    $search      = trim($_GET['q'] ?? '');
    $klas        = trim($_GET['klas'] ?? '');
    $lokasi      = trim($_GET['lokasi'] ?? '');
    $txStatus    = trim($_GET['tx_status'] ?? '');
    $aktifFilter = trim($_GET['aktif'] ?? '');

    $baseWhere = [];
    $klasCond = buildMaterialKlasCondition($koneksi, $klas);
    if ($klasCond !== '') $baseWhere[] = $klasCond;
    if (!empty($search)) {
        $s = $koneksi->real_escape_string($search);
        $baseWhere[] = "(m.KODE_BARANG LIKE '%$s%' OR m.URAIAN LIKE '%$s%')";
    }
    $txCond = buildMaterialTxStatusCondition($txStatus, false);
    if ($txCond !== '') $baseWhere[] = $txCond;
    $aktifCond = buildMaterialAktifCondition($aktifFilter);
    if ($aktifCond !== '') $baseWhere[] = $aktifCond;

    $where = $baseWhere;
    $lokasiCond = buildMaterialLokasiCondition($koneksi, $lokasi);
    if ($lokasiCond !== '') $where[] = $lokasiCond;

    $limitParam = strtolower(trim($_GET['limit'] ?? '500'));
    $limitSql = ($limitParam !== 'all' && $limitParam !== '0' && is_numeric($limitParam) && (int)$limitParam > 0) ? 'LIMIT ' . (int)$limitParam : '';
    $whereSql     = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
    $baseWhereSql = !empty($baseWhere) ? 'WHERE ' . implode(' AND ', $baseWhere) : '';

    $qMat = $koneksi->query("SELECT m.KODE_BARANG, MAX(m.URAIAN) AS URAIAN, MAX(m.KODE_SATUAN) AS KODE_SATUAN, MAX(m.KLAS) AS KLAS, MAX(CASE WHEN IFNULL(NULLIF(TRIM(m.AKTIF),''),'Y') <> 'N' THEN 'Y' ELSE 'N' END) AS AKTIF, MAX(m.Old_KodeBarang) AS Old_KodeBarang, GROUP_CONCAT(DISTINCT NULLIF(NULLIF(TRIM(m.LOKASI), ''), '-') ORDER BY m.LOKASI SEPARATOR ', ') AS LOKASI FROM bc_material m $whereSql GROUP BY m.KODE_BARANG ORDER BY m.KODE_BARANG ASC $limitSql");
    $items = [];
    $kodes = [];
    if ($qMat) {
        while ($row = $qMat->fetch_assoc()) {
            $k = $row['KODE_BARANG'];
            $kodes[] = "'" . $koneksi->real_escape_string($k) . "'";
            $items[$k] = [
                'KODE_BARANG'    => $k,
                'URAIAN'         => $row['URAIAN'] ?? '',
                'LOKASI'         => $row['LOKASI'] ?? '',
                'KODE_SATUAN'    => $row['KODE_SATUAN'] ?? 'PCE',
                'SATUAN'         => $row['KODE_SATUAN'] ?? 'PCE',
                'KLAS'           => $row['KLAS'] ?? '',
                'AKTIF'          => $row['AKTIF'] ?? 'Y',
                'Old_KodeBarang' => $row['Old_KodeBarang'] ?? '',
                'stok_frm1'      => 0,
                'stok_frm2'      => 0,
                'stok_frm3'      => 0,
                'stok_pdplb'     => 0,
                'total_stok'     => 0
            ];
        }
    }

    if (!empty($kodes)) {
        $inSql = implode(',', $kodes);
        $curYear   = date('Y');
        $yearStart = $curYear . '-01-01';
        $asNow     = date('Y-m-d');
        $itemsKeyByUpper = [];
        foreach ($items as $origK => $unused) {
            $itemsKeyByUpper[strtoupper(trim($origK))] = $origK;
        }
        $sqlStock = "SELECT m.cmp_id, m.KODE_BARANG, COALESCE(SUM(sub.stok), 0) AS total_sub
        FROM bc_material m
        JOIN (
            SELECT cmp_id, KODE_BARANG, UPPER(TRIM(COALESCE(UNIT, ''))) AS u, SUM(CASE WHEN AB = 'A' THEN QTY_AKTUAL ELSE -QTY_AKTUAL END) AS stok
            FROM bc_1ab2
            WHERE KODE_BARANG IN ($inSql)
              AND TGL_PROSES >= '$yearStart' AND TGL_PROSES <= '$asNow'
            GROUP BY cmp_id, KODE_BARANG, UPPER(TRIM(COALESCE(UNIT, '')))
            UNION ALL
            SELECT cmp_id, kode_barang AS KODE_BARANG, UPPER(TRIM(COALESCE(unit, ''))) AS u, SUM(stok_awal) AS stok
            FROM bc_so0
            WHERE kode_barang IN ($inSql) AND tahun = '$curYear'
            GROUP BY cmp_id, kode_barang, UPPER(TRIM(COALESCE(unit, '')))
            UNION ALL
            SELECT ni.cmp_id, na.kode_barang AS KODE_BARANG, UPPER(TRIM(COALESCE(na.sat, ''))) AS u, SUM(CASE WHEN ni.AB = 'A' THEN na.qty ELSE -na.qty END) AS stok
            FROM bc_issue_hdr ni
            JOIN bc_issue_dtl na ON ni.id = na.id_hdr AND (ni.cmp_id = na.cmp_id OR na.cmp_id = '')
            WHERE (ni.iscancel IS NULL OR ni.iscancel <> 'Y')
              AND na.kode_barang IN ($inSql)
              AND ni.tgl >= '$yearStart' AND ni.tgl <= '$asNow'
            GROUP BY ni.cmp_id, na.kode_barang, UPPER(TRIM(COALESCE(na.sat, '')))
        ) sub ON sub.cmp_id = m.cmp_id
             AND UPPER(TRIM(sub.KODE_BARANG)) = UPPER(TRIM(m.KODE_BARANG))
             AND UPPER(TRIM(COALESCE(m.KODE_SATUAN, ''))) <> ''
             AND sub.u = UPPER(TRIM(m.KODE_SATUAN))
        WHERE m.KODE_BARANG IN ($inSql)
        GROUP BY m.cmp_id, m.KODE_BARANG";

        $qStok = $koneksi->query($sqlStock);
        if ($qStok) {
            while ($sRow = $qStok->fetch_assoc()) {
                $kbRaw = $sRow['KODE_BARANG'];
                $kb = isset($items[$kbRaw]) ? $kbRaw : ($itemsKeyByUpper[strtoupper(trim($kbRaw))] ?? null);
                $cmp = strtoupper(trim($sRow['cmp_id'] ?? ''));
                $qty = round((float)($sRow['total_sub'] ?? 0), 4);
                if (abs($qty) < 0.00005) $qty = 0;
                if ($kb !== null && isset($items[$kb])) {
                    if ($cmp === 'FRM-1') $items[$kb]['stok_frm1'] += $qty;
                    else if ($cmp === 'FRM-2') $items[$kb]['stok_frm2'] += $qty;
                    else if ($cmp === 'FRM-3') $items[$kb]['stok_frm3'] += $qty;
                    else if ($cmp === 'PDPLB') $items[$kb]['stok_pdplb'] += $qty;
                    $items[$kb]['total_stok'] += $qty;
                }
            }
        }
    }

    $data = array_values($items);
    unset($items, $kodes, $itemsKeyByUpper);
    if (!$fastMode) {
        enrichMaterialRowsWithBc1ab2Stats($koneksi, $data, false);
    }
    $deptStats = computeMaterialDeptStats($koneksi, $baseWhereSql, true);
    $kpiSummary = computeMaterialKpiSummary($koneksi, 'ALL', $aktifFilter, true, $klasList, $buildKpiItems, $getKlasMeta);

    sendMaterialJson([
        'status'                => 'OK',
        'fast_mode'             => $fastMode ? 1 : 0,
        'data'                  => $data,
        'count'                 => count($data),
        'dept_counts'           => $deptStats['dept_counts'],
        'dept_scope_total'      => $deptStats['scope_total'],
        'all_dept_total'        => $deptStats['all_dept_total'],
        'unassigned_dept_total' => $deptStats['unassigned_total'],
        'kpi'                   => $kpiSummary
    ]);
}


// 2. AJAX: SIMPAN / UPDATE MATERIAL SATUAN
if ($action === 'save') {
    header('Content-Type: application/json; charset=utf-8');
    $is_edit    = (trim($_POST['is_edit'] ?? '0') === '1');
    $oldRawKode = trim(str_replace(['"', '`', '[', ']'], '', (string)($_POST['old_kode_barang'] ?? '')));
    $oldKode    = $allowLowercase ? $oldRawKode : strtoupper($oldRawKode);
    $rawKode = trim(str_replace(['"', '`', '[', ']'], '', (string)($_POST['kode_barang'] ?? '')));
    $kode    = $allowLowercase ? $rawKode : strtoupper($rawKode);
    $kode2   = trim(str_replace(['"', '`', '[', ']'], '', (string)($_POST['kode_barang2'] ?? '')));
    $uraian  = trim($_POST['uraian'] ?? '');
    $model   = trim($_POST['model'] ?? '');
    $hs      = preg_replace('/[^0-9]/', '', $_POST['pos_tarif'] ?? '');
    $satuan  = strtoupper(trim($_POST['kode_satuan'] ?? 'PCE'));
    $satuan2 = strtoupper(trim($_POST['kode_satuan2'] ?? ''));
    $konversi = intval($_POST['konversi'] ?? 1);
    $harga   = floatval(str_replace(',', '', $_POST['unit_price'] ?? '0'));
    $valuta  = strtoupper(trim($_POST['kode_valuta'] ?? 'IDR'));
    $berat   = floatval($_POST['berat'] ?? '0');
    $klas    = trim($_POST['klas'] ?? 'Raw Materials');
    $lokasi  = trim($_POST['lokasi'] ?? '');
    $note    = trim($_POST['note'] ?? '');
    $aktifIn = strtoupper(trim($_POST['aktif'] ?? 'Y'));
    $aktif   = ($aktifIn === 'N') ? 'N' : 'Y';

    if (empty($kode) || $kode === '-') {
        echo json_encode(['status' => 'ERROR', 'message' => 'Kode Barang wajib diisi dan DILARANG KERAS menggunakan tanda "-".']);
        exit;
    }
    if (empty($uraian)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Uraian Barang wajib diisi.']);
        exit;
    }
    if (empty($klas) || $klas === '-') {
        echo json_encode(['status' => 'ERROR', 'message' => 'Klasifikasi (KLAS) tidak boleh kosong atau bernilai "-".']);
        exit;
    }

    $escKode    = $koneksi->real_escape_string($kode);
    $escOldKode = $koneksi->real_escape_string(!empty($oldKode) ? $oldKode : $kode);
    $escKode2  = $koneksi->real_escape_string($kode2);
    $escUraian = $koneksi->real_escape_string($uraian);
    $escModel  = $koneksi->real_escape_string($model);
    $escHs     = $koneksi->real_escape_string($hs);
    $escSat    = $koneksi->real_escape_string($satuan);
    $escSat2   = $koneksi->real_escape_string($satuan2);
    $escVal    = $koneksi->real_escape_string($valuta);
    $escKlas   = $koneksi->real_escape_string($klas);
    $escLokasi = $koneksi->real_escape_string($lokasi);
    $escNote   = $koneksi->real_escape_string($note);
    $escAktif  = $koneksi->real_escape_string($aktif);

    if ($is_edit) {
        if ($kode !== $oldKode && !empty($oldKode)) {
            $chk = $koneksi->query("SELECT 1 FROM bc_material WHERE KODE_BARANG = '$escKode' AND (cmp_id = '$escSessionCmp' OR cmp_id = '') LIMIT 1");
            if ($chk && $chk->num_rows > 0) {
                echo json_encode(['status' => 'ERROR', 'message' => "Kode Barang '$kode' sudah ada di database untuk item lain. Silakan gunakan kode lain atau fitur Merge Dobel."]);
                exit;
            }
        }

        $sql = "UPDATE bc_material SET
            KODE_BARANG = '$escKode',
            KODE_BARANG2 = '$escKode2',
            URAIAN = '$escUraian',
            MODEL = '$escModel',
            POS_TARIF = '$escHs',
            KODE_SATUAN = '$escSat',
            KODE_SATUAN2 = '$escSat2',
            KONVERSI = $konversi,
            UNIT_PRICE = $harga,
            KODE_VALUTA = '$escVal',
            BERAT = $berat,
            KLAS = '$escKlas',
            LOKASI = '$escLokasi',
            NOTE = '$escNote',
            AKTIF = '$escAktif',
            TGL_UPDATE = NOW()
            WHERE KODE_BARANG = '$escOldKode' AND (cmp_id = '$escSessionCmp' OR cmp_id = '')";
        $ok = $koneksi->query($sql);
        if ($ok) {
            // SINKRONISASI OTOMATIS KE bc_1ab2 & SAMAKAN KLAS/LOKASI KE SEMUA PLANT
            $koneksi->query("UPDATE bc_material SET KLAS = '$escKlas', LOKASI = '$escLokasi', TGL_UPDATE = NOW() WHERE KODE_BARANG = '$escKode'");
            $koneksi->query("UPDATE bc_1ab2 SET KODE_BARANG = '$escKode', KLAS = '$escKlas' WHERE KODE_BARANG = '$escOldKode'");
            $syncedRows = max(0, (int)$koneksi->affected_rows);
            $cmpFilterAppr = !empty($sessionCmpId) ? " AND (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";
            $koneksi->query("UPDATE bc_material_approval SET kode_barang = '$escKode' WHERE kode_barang = '$escOldKode'$cmpFilterAppr");
            $msg = "Item $kode berhasil diperbarui (Klasifikasi & Departemen disamakan di semua Plant)";
            if ($syncedRows > 0) {
                $msg .= " dan disinkronkan ke $syncedRows baris transaksi IT Inventory!";
            } else {
                $msg .= "!";
            }
            echo json_encode(['status' => 'OK', 'message' => $msg, 'synced_1ab2' => $syncedRows]);
        } else {
            echo json_encode(['status' => 'ERROR', 'message' => $koneksi->error]);
        }
    } else {
        $chk = $koneksi->query("SELECT 1 FROM bc_material WHERE KODE_BARANG = '$escKode' AND (cmp_id = '$escSessionCmp' OR cmp_id = '') LIMIT 1");
        if ($chk && $chk->num_rows > 0) {
            echo json_encode(['status' => 'ERROR', 'message' => "Kode Barang $kode sudah ada di database."]);
            exit;
        }
        $sql = "INSERT INTO bc_material (
            cmp_id, KODE_BARANG, KODE_BARANG2, URAIAN, MODEL, POS_TARIF, KODE_SATUAN, KODE_SATUAN2,
            KONVERSI, UNIT_PRICE, KODE_VALUTA, BERAT, KLAS, LOKASI, NOTE, AKTIF, TGL_REGISTER
        ) VALUES (
            '$escSessionCmp', '$escKode', '$escKode2', '$escUraian', '$escModel', '$escHs', '$escSat', '$escSat2',
            $konversi, $harga, '$escVal', $berat, '$escKlas', '$escLokasi', '$escNote', '$escAktif', NOW()
        )";
        $ok = $koneksi->query($sql);
        if ($ok) {
            // Sinkronkan juga jika sudah ada transaksi di bc_1ab2 dengan kode ini yang KLAS-nya kosong/berbeda
            $cmpFilter1ab2 = !empty($sessionCmpId) ? " AND (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";
            $koneksi->query("UPDATE bc_1ab2 SET KLAS = '$escKlas' WHERE KODE_BARANG = '$escKode'$cmpFilter1ab2");
            $syncedRows = max(0, (int)$koneksi->affected_rows);
            $msg = "Item $kode berhasil ditambahkan";
            if ($syncedRows > 0) {
                $msg .= " dan disinkronkan ke $syncedRows baris transaksi IT Inventory!";
            } else {
                $msg .= "!";
            }
            echo json_encode(['status' => 'OK', 'message' => $msg, 'synced_1ab2' => $syncedRows]);
        } else {
            echo json_encode(['status' => 'ERROR', 'message' => $koneksi->error]);
        }
    }
    exit;
}

// 3. AJAX: IMPORT DATA DARI EXCEL (BATCH UPSERT)
if ($action === 'import_excel') {
    header('Content-Type: application/json; charset=utf-8');
    $rowsJson = $_POST['rows'] ?? '[]';
    $rows = json_decode($rowsJson, true);
    if (!is_array($rows) || empty($rows)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Data impor kosong atau format salah.']);
        exit;
    }

    $inserted = 0;
    $updated  = 0;
    foreach ($rows as $r) {
        $rawKode = trim(str_replace(['"', '`', '[', ']'], '', (string)($r['kode_barang'] ?? ($r['KODE_BARANG'] ?? ($r['Kode Barang'] ?? '')))));
        $kode    = $allowLowercase ? $rawKode : strtoupper($rawKode);
        $uraian  = trim($r['uraian'] ?? ($r['URAIAN'] ?? ($r['Uraian'] ?? ($r['Nama Barang'] ?? ''))));
        if (empty($kode) || $kode === '-' || empty($uraian)) continue;

        $kode2  = trim(str_replace(['"', '`', '[', ']'], '', (string)($r['kode_barang2'] ?? ($r['KODE_BARANG2'] ?? ($r['Part No'] ?? '')))));
        $model  = trim($r['model'] ?? ($r['MODEL'] ?? ($r['Model'] ?? '')));
        $hs     = preg_replace('/[^0-9]/', '', $r['pos_tarif'] ?? ($r['POS_TARIF'] ?? ($r['HS Code'] ?? '')));
        $sat    = strtoupper(trim($r['kode_satuan'] ?? ($r['KODE_SATUAN'] ?? ($r['Satuan'] ?? 'PCE'))));
        $harga  = floatval($r['unit_price'] ?? ($r['UNIT_PRICE'] ?? ($r['Harga'] ?? 0)));
        $valuta = strtoupper(trim($r['kode_valuta'] ?? ($r['KODE_VALUTA'] ?? 'IDR')));
        $klas   = trim($r['klas'] ?? ($r['KLAS'] ?? ($r['Klasifikasi'] ?? 'Raw Materials')));
        if (empty($klas) || $klas === '-') $klas = 'Raw Materials';
        $lokasi = trim($r['lokasi'] ?? ($r['LOKASI'] ?? ($r['Lokasi'] ?? '')));
        $note   = trim($r['note'] ?? ($r['NOTE'] ?? ($r['Catatan'] ?? '')));

        $escKode    = $koneksi->real_escape_string($kode);
        $escKode2  = $koneksi->real_escape_string($kode2);
        $escUraian = $koneksi->real_escape_string($uraian);
        $escModel  = $koneksi->real_escape_string($model);
        $escHs     = $koneksi->real_escape_string($hs);
        $escSat    = $koneksi->real_escape_string($sat);
        $escVal    = $koneksi->real_escape_string($valuta);
        $escKlas   = $koneksi->real_escape_string($klas);
        $escLokasi = $koneksi->real_escape_string($lokasi);
        $escNote   = $koneksi->real_escape_string($note);

        $sql = "INSERT INTO bc_material (
            cmp_id, KODE_BARANG, KODE_BARANG2, URAIAN, MODEL, POS_TARIF, KODE_SATUAN,
            UNIT_PRICE, KODE_VALUTA, KLAS, LOKASI, NOTE, AKTIF, TGL_REGISTER
        ) VALUES (
            '$escSessionCmp', '$escKode', '$escKode2', '$escUraian', '$escModel', '$escHs', '$escSat',
            $harga, '$escVal', '$escKlas', '$escLokasi', '$escNote', 'Y', NOW()
        ) ON DUPLICATE KEY UPDATE
            cmp_id = VALUES(cmp_id),
            KODE_BARANG2 = VALUES(KODE_BARANG2),
            URAIAN = VALUES(URAIAN),
            MODEL = VALUES(MODEL),
            POS_TARIF = VALUES(POS_TARIF),
            KODE_SATUAN = VALUES(KODE_SATUAN),
            UNIT_PRICE = VALUES(UNIT_PRICE),
            KLAS = VALUES(KLAS),
            LOKASI = VALUES(LOKASI),
            NOTE = VALUES(NOTE),
            TGL_UPDATE = NOW()";

        if ($koneksi->query($sql)) {
            if ($koneksi->affected_rows === 1) $inserted++;
            else $updated++;
        }
    }

    echo json_encode([
        'status' => 'OK',
        'message' => "Proses Impor Berhasil: $inserted item baru ditambahkan, $updated item diperbarui.",
        'inserted' => $inserted,
        'updated' => $updated
    ]);
    exit;
}

// 4. AJAX: HAPUS MATERIAL (HANYA BILA BELUM ADA HISTORY BC & KONFIRMASI KETIK KODE BARANG)
if ($action === 'delete') {
    header('Content-Type: application/json; charset=utf-8');
    $kode        = trim((string)($_POST['kode_barang'] ?? ''));
    $confirmKode = trim((string)($_POST['confirm_kode'] ?? ''));
    $rowCmp      = trim((string)($_POST['cmp_id'] ?? ''));

    if ($kode === '') {
        echo json_encode(['status' => 'ERROR', 'message' => 'Kode barang kosong.']);
        exit;
    }
    if ($confirmKode === '' || $confirmKode !== $kode) {
        echo json_encode(['status' => 'ERROR', 'message' => "Konfirmasi tidak sesuai! Anda harus mengetik Kode Barang '$kode' secara tepat."]);
        exit;
    }

    $targetCmp = ($rowCmp !== '' && strtoupper($rowCmp) !== 'ALL') ? $rowCmp : $sessionCmpId;
    $escKode   = $koneksi->real_escape_string($kode);
    $escTarget = $koneksi->real_escape_string($targetCmp);

    // Validasi: selama belum ada history BC di bc_1ab2 baru boleh dihapus
    $bcWhere = $targetCmp !== ''
        ? "KODE_BARANG = '$escKode' AND (cmp_id = '$escTarget' OR cmp_id = '')"
        : "KODE_BARANG = '$escKode'";
    $qChkBc = $koneksi->query("SELECT COUNT(1) AS cnt FROM bc_1ab2 WHERE $bcWhere");
    $bcCnt  = ($qChkBc && $rBc = $qChkBc->fetch_assoc()) ? (int)$rBc['cnt'] : 0;
    if ($bcCnt > 0) {
        echo json_encode([
            'status'  => 'ERROR',
            'message' => "Barang '$kode' tidak dapat dihapus karena sudah memiliki $bcCnt History Dokumen BC (bc_1ab2)."
        ]);
        exit;
    }

    $delWhere = $targetCmp !== ''
        ? "KODE_BARANG = '$escKode' AND (cmp_id = '$escTarget' OR cmp_id = '')"
        : "KODE_BARANG = '$escKode'";
    $del = $koneksi->query("DELETE FROM bc_material WHERE $delWhere");
    if ($del) {
        $affected = max(0, (int)$koneksi->affected_rows);
        if ($affected === 0) {
            echo json_encode(['status' => 'ERROR', 'message' => "Data barang '$kode' tidak ditemukan pada plant aktif."]);
            exit;
        }
        echo json_encode(['status' => 'OK', 'message' => "Item '$kode' ($affected baris) berhasil dihapus permanen dari Master Data Barang!"]);
    } else {
        echo json_encode(['status' => 'ERROR', 'message' => $koneksi->error]);
    }
    exit;
}

// 4b. AJAX: KOSONGKAN / HAPUS SELURUH MASTER DATA BARANG PERUSAHAAN
if ($action === 'clear_company_materials') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$isAdmin) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Hanya Administrator yang memiliki wewenang mengosongkan Master Barang.']);
        exit;
    }
    if (empty($sessionCmpId) || $sessionCmpId === 'ALL') {
        echo json_encode(['status' => 'ERROR', 'message' => 'Perusahaan aktif tidak valid untuk proses reset data.']);
        exit;
    }

    $confirmText = trim($_POST['confirm_text'] ?? '');
    if ($confirmText !== 'HAPUS SEMUA' && $confirmText !== 'RESET') {
        echo json_encode(['status' => 'ERROR', 'message' => 'Konfirmasi teks tidak sesuai. Ketik "HAPUS SEMUA" untuk melanjutkan.']);
        exit;
    }

    // Buat backup otomatis terlebih dahulu sebelum penghapusan
    $tblBak = "bc_material_bak_" . date('Ymd_His');
    $koneksi->query("CREATE TABLE `$tblBak` AS SELECT * FROM bc_material WHERE cmp_id = '$escSessionCmp'");

    $del = $koneksi->query("DELETE FROM bc_material WHERE cmp_id = '$escSessionCmp'");
    if ($del) {
        $deletedCount = max(0, (int)$koneksi->affected_rows);
        echo json_encode([
            'status' => 'OK',
            'deleted' => $deletedCount,
            'backup_table' => $tblBak,
            'message' => "Berhasil mengosongkan $deletedCount data barang perusahaan! (Cadangan aman tersimpan di tabel `$tblBak`)"
        ]);
    } else {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal menghapus: ' . $koneksi->error]);
    }
    exit;
}

// 5. AJAX: GET IMPORT CANDIDATES (DARI bc_1ab2 ATAU bc_ceisa_barang)
// Deduplikasi menggunakan MAX(...) agar tidak ada barang dobel, pisahkan yang berkode '-'
if ($action === 'get_import_candidates') {
    header('Content-Type: application/json; charset=utf-8');
    $source = trim($_GET['source'] ?? '1ab2'); // '1ab2' atau 'staging'
    $q      = trim($_GET['q'] ?? '');

    // List material yang sudah ada di bc_material
    $existingItems = [];
    $existingDescMap = [];
    $cmpMatWhere = !empty($sessionCmpId) ? "WHERE (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";
    $qMat = $koneksi->query("SELECT KODE_BARANG, URAIAN, POS_TARIF, KODE_SATUAN, KLAS FROM bc_material $cmpMatWhere");
    if ($qMat) {
        while ($m = $qMat->fetch_assoc()) {
            $normK = strtoupper(trim($m['KODE_BARANG']));
            $existingItems[$normK] = $m;

            $normUr  = strtoupper(trim($m['URAIAN'] ?? ''));
            $cleanHs = preg_replace('/[^0-9]/', '', $m['POS_TARIF'] ?? '');
            $normSat = strtoupper(trim($m['KODE_SATUAN'] ?? ''));

            if (!empty($normUr) && !empty($normSat)) {
                if (!empty($cleanHs)) {
                    $existingDescMap[$normUr . '|' . $cleanHs . '|' . $normSat] = $m['KODE_BARANG'];
                }
                if (!isset($existingDescMap[$normUr . '||' . $normSat])) {
                    $existingDescMap[$normUr . '||' . $normSat] = $m['KODE_BARANG'];
                }
            }
        }
    }

    $candidates = [];

    if ($source === '1ab2') {
        // Dari IT Inventory: bc_1ab2
        $where = [];
        if (!empty($sessionCmpId)) {
            $where[] = "(cmp_id = '$escSessionCmp' OR cmp_id = '')";
        }
        if (!empty($q)) {
            $escQ = $koneksi->real_escape_string($q);
            $where[] = "(KODE_BARANG LIKE '%$escQ%' OR URAIAN LIKE '%$escQ%' OR POS_TARIF LIKE '%$escQ%')";
        }
        $limitParam = strtolower(trim($_GET['limit'] ?? 'all'));
    $limitSql = ($limitParam !== 'all' && $limitParam !== '0' && is_numeric($limitParam) && (int)$limitParam > 0) ? 'LIMIT ' . (int)$limitParam : '';
    $whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

        // DEDUP: GROUP BY Uraian/Kode + Satuan agar tidak ada barang dobel, tapi jika beda satuan tetap dipisahkan
        $sql = "SELECT 
            MAX(TRIM(KODE_BARANG)) AS raw_kode,
            MAX(TRIM(URAIAN)) AS uraian,
            MAX(TRIM(POS_TARIF)) AS pos_tarif,
            UPPER(TRIM(UNIT)) AS kode_satuan,
            MAX(TRIM(KLAS)) AS raw_klas,
            COUNT(1) AS jml_transaksi,
            SUM(CASE WHEN AB = 'B' OR BC IN ('25', '261', '27', '30', '41', '33', '331', '613', '631', '27OUT') THEN 1 ELSE 0 END) AS cnt_outbound,
            SUM(CASE WHEN AB = 'A' OR BC IN ('20', '23', '40', '16', '262', '28', '611', '27IN') THEN 1 ELSE 0 END) AS cnt_inbound
        FROM bc_1ab2
        $whereSql
        GROUP BY 
            IF(TRIM(KODE_BARANG) IN ('', '-'), CONCAT('__MINUS__', UPPER(TRIM(URAIAN))), UPPER(TRIM(KODE_BARANG))),
            UPPER(TRIM(UNIT))
        ORDER BY (MAX(TRIM(KODE_BARANG)) IN ('', '-')) DESC, raw_kode ASC
        LIMIT 2500";

        $res = $koneksi->query($sql);
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $rawKode = trim(str_replace(['[', ']'], '', $row['raw_kode'] ?? ''));
                $isMinus = ($rawKode === '-' || $rawKode === '');
                $satuan  = strtoupper(trim($row['kode_satuan'] ?: 'PCE'));
                $rawUraian = trim($row['uraian'] ?? '');
                $rawHs = preg_replace('/[^0-9]/', '', $row['pos_tarif'] ?? ($row['hs'] ?? ''));
                $normUr = strtoupper($rawUraian);

                // Jika kode minus (-), cek apakah (Nama Barang, HS Code, Satuan) sudah pernah terdaftar di Master Barang
                if ($isMinus && !empty($normUr)) {
                    $matchedCode = null;
                    if (!empty($rawHs) && isset($existingDescMap[$normUr . '|' . $rawHs . '|' . $satuan])) {
                        $matchedCode = $existingDescMap[$normUr . '|' . $rawHs . '|' . $satuan];
                    } elseif (isset($existingDescMap[$normUr . '||' . $satuan])) {
                        $matchedCode = $existingDescMap[$normUr . '||' . $satuan];
                    }

                    if ($matchedCode) {
                        $kode = $matchedCode;
                        $isMinus = false;
                    } else {
                        $kode = '-';
                    }
                } else {
                    $kode = $isMinus ? '-' : ($allowLowercase ? $rawKode : strtoupper($rawKode));
                }

                // Jika kode tidak minus, periksa apakah ada kode yang sama tapi beda satuan
                if (!$isMinus) {
                    $normK = strtoupper($kode);
                    // 1. Cek terhadap Master Barang yang sudah ada di database (existingItems)
                    if (isset($existingItems[$normK])) {
                        $existSat = strtoupper(trim($existingItems[$normK]['KODE_SATUAN'] ?? ''));
                        if ($existSat !== '' && $existSat !== $satuan) {
                            $newKode = "{$kode}({$satuan})";
                            $seq = 1;
                            while (isset($seenCodes[strtoupper($newKode)]) || isset($existingItems[strtoupper($newKode)])) {
                                $newKode = "{$kode}({$satuan})-{$seq}";
                                $seq++;
                            }
                            $kode = $newKode;
                        }
                    }
                    // 2. Cek terhadap seenCodes dalam batch kandidat saat ini
                    if (isset($seenCodes[$normK])) {
                        $prevUnit = $seenCodes[$normK];
                        if ($prevUnit !== '' && $prevUnit !== $satuan) {
                            $newKode = "{$kode}({$satuan})";
                            $seq = 1;
                            while (isset($seenCodes[strtoupper($newKode)]) || isset($existingItems[strtoupper($newKode)])) {
                                $newKode = "{$kode}({$satuan})-{$seq}";
                                $seq++;
                            }
                            $kode = $newKode;
                        }
                    }
                    $seenCodes[strtoupper($kode)] = $satuan;
                }

                $cntOut = (int)($row['cnt_outbound'] ?? 0);
                $cntIn  = (int)($row['cnt_inbound'] ?? 0);
                $rawKlas = trim($row['raw_klas'] ?? '');
                $uUpper = strtoupper($rawUraian);

                if (empty($rawKlas) || $rawKlas === '-' || !in_array($rawKlas, $validKlasList) || ($rawKlas === 'Raw Materials' && $cntOut > 0 && $cntIn == 0)) {
                    if (preg_match('/(WASTE|AFVAL|SCRAP|SISA)/i', $uUpper)) {
                        $klas = 'Wastes';
                    } elseif (preg_match('/(MOLD|MOULD|CETAKAN)/i', $uUpper)) {
                        $klas = 'Mold';
                    } elseif (preg_match('/(MESIN|MACHINE)/i', $uUpper)) {
                        $klas = 'Machine';
                    } elseif (preg_match('/(SAMPLE|CONTOH)/i', $uUpper)) {
                        $klas = 'Product Sample';
                    } elseif (strpos($rawHs, '8712') === 0 || ($cntOut > 0 && $cntOut >= $cntIn)) {
                        $klas = 'Finished Goods';
                    } else {
                        $klas = 'Raw Materials';
                    }
                } else {
                    $klas = $rawKlas;
                }
                $isKlasValid = (!empty($klas) && $klas !== '-' && in_array($klas, $validKlasList));
                $exists  = (!$isMinus && isset($existingItems[strtoupper($kode)]));

                $candidates[] = [
                    'source'         => '1ab2',
                    'raw_kode'       => $rawKode,
                    'kode_barang'    => $kode,
                    'is_minus'       => $isMinus,
                    'uraian'         => $row['uraian'] ?? '',
                    'pos_tarif'      => preg_replace('/[^0-9]/', '', $row['pos_tarif'] ?? ''),
                    'kode_satuan'    => $satuan,
                    'unit_price'     => 0,
                    'klas'           => $isKlasValid ? $klas : '',
                    'is_klas_valid'  => $isKlasValid,
                    'jml_transaksi'  => (int)$row['jml_transaksi'],
                    'exists'         => $exists,
                    'selected'       => true
                ];
            }
        }
    } else {
        // Dari Staging Pabean: bc_ceisa_barang
        $where = [];
        if (!empty($sessionCmpId)) {
            $escCmp = $koneksi->real_escape_string($sessionCmpId);
            $where[] = "cmp_id = '$escCmp'";
        }
        if (!empty($q)) {
            $escQ = $koneksi->real_escape_string($q);
            $where[] = "(kode_barang LIKE '%$escQ%' OR uraian LIKE '%$escQ%' OR hs LIKE '%$escQ%')";
        }
        $limitParam = strtolower(trim($_GET['limit'] ?? 'all'));
    $limitSql = ($limitParam !== 'all' && $limitParam !== '0' && is_numeric($limitParam) && (int)$limitParam > 0) ? 'LIMIT ' . (int)$limitParam : '';
    $whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

        // DEDUP: GROUP BY Uraian/Kode + Satuan
        $sql = "SELECT 
            MAX(TRIM(kode_barang)) AS raw_kode,
            MAX(TRIM(uraian)) AS uraian,
            MAX(TRIM(hs)) AS pos_tarif,
            UPPER(TRIM(kode_satuan)) AS kode_satuan,
            MAX(harga_satuan) AS unit_price,
            COUNT(1) AS jml_transaksi,
            SUM(CASE WHEN h.kode_dokumen IN ('25', '261', '27', '30', '41', '33', '331', '613', '631', '27OUT') THEN 1 ELSE 0 END) AS cnt_outbound,
            SUM(CASE WHEN h.kode_dokumen IN ('20', '23', '40', '16', '262', '28', '611', '27IN') THEN 1 ELSE 0 END) AS cnt_inbound,
            GROUP_CONCAT(DISTINCT h.kode_dokumen) AS doc_types
        FROM bc_ceisa_barang b
        LEFT JOIN bc_ceisa_header h ON b.nomor_aju = h.nomor_aju
        $whereSql
        GROUP BY 
            IF(TRIM(kode_barang) IN ('', '-'), CONCAT('__MINUS__', UPPER(TRIM(uraian))), UPPER(TRIM(kode_barang))),
            UPPER(TRIM(kode_satuan))
        ORDER BY (MAX(TRIM(kode_barang)) IN ('', '-')) DESC, raw_kode ASC
        LIMIT 2500";

        $res = $koneksi->query($sql);
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $rawKode = trim(str_replace(['[', ']'], '', $row['raw_kode'] ?? ''));
                $isMinus = ($rawKode === '-' || $rawKode === '');
                $satuan  = strtoupper(trim($row['kode_satuan'] ?: 'PCE'));
                $rawUraian = trim($row['uraian'] ?? '');
                $rawHs = preg_replace('/[^0-9]/', '', $row['pos_tarif'] ?? ($row['hs'] ?? ''));
                $normUr = strtoupper($rawUraian);

                // Jika kode minus (-), cek apakah (Nama Barang, HS Code, Satuan) sudah pernah terdaftar di Master Barang
                if ($isMinus && !empty($normUr)) {
                    $matchedCode = null;
                    if (!empty($rawHs) && isset($existingDescMap[$normUr . '|' . $rawHs . '|' . $satuan])) {
                        $matchedCode = $existingDescMap[$normUr . '|' . $rawHs . '|' . $satuan];
                    } elseif (isset($existingDescMap[$normUr . '||' . $satuan])) {
                        $matchedCode = $existingDescMap[$normUr . '||' . $satuan];
                    }

                    if ($matchedCode) {
                        $kode = $matchedCode;
                        $isMinus = false;
                    } else {
                        $kode = '-';
                    }
                } else {
                    $kode = $isMinus ? '-' : ($allowLowercase ? $rawKode : strtoupper($rawKode));
                }

                // Jika kode tidak minus, periksa apakah ada kode yang sama tapi beda satuan
                if (!$isMinus) {
                    $normK = strtoupper($kode);
                    // 1. Cek terhadap Master Barang yang sudah ada di database (existingItems)
                    if (isset($existingItems[$normK])) {
                        $existSat = strtoupper(trim($existingItems[$normK]['KODE_SATUAN'] ?? ''));
                        if ($existSat !== '' && $existSat !== $satuan) {
                            $newKode = "{$kode}({$satuan})";
                            $seq = 1;
                            while (isset($seenCodes[strtoupper($newKode)]) || isset($existingItems[strtoupper($newKode)])) {
                                $newKode = "{$kode}({$satuan})-{$seq}";
                                $seq++;
                            }
                            $kode = $newKode;
                        }
                    }
                    // 2. Cek terhadap seenCodes dalam batch kandidat saat ini
                    if (isset($seenCodes[$normK])) {
                        $prevUnit = $seenCodes[$normK];
                        if ($prevUnit !== '' && $prevUnit !== $satuan) {
                            $newKode = "{$kode}({$satuan})";
                            $seq = 1;
                            while (isset($seenCodes[strtoupper($newKode)]) || isset($existingItems[strtoupper($newKode)])) {
                                $newKode = "{$kode}({$satuan})-{$seq}";
                                $seq++;
                            }
                            $kode = $newKode;
                        }
                    }
                    $seenCodes[strtoupper($kode)] = $satuan;
                }

                $exists  = (!$isMinus && isset($existingItems[strtoupper($kode)]));

                $cntOut = (int)($row['cnt_outbound'] ?? 0);
                $cntIn  = (int)($row['cnt_inbound'] ?? 0);
                $uUpper = strtoupper($rawUraian);

                if (preg_match('/(WASTE|AFVAL|SCRAP|SISA)/i', $uUpper)) {
                    $suggestedKlas = 'Wastes';
                } elseif (preg_match('/(MOLD|MOULD|CETAKAN)/i', $uUpper)) {
                    $suggestedKlas = 'Mold';
                } elseif (preg_match('/(MESIN|MACHINE)/i', $uUpper)) {
                    $suggestedKlas = 'Machine';
                } elseif (preg_match('/(SAMPLE|CONTOH)/i', $uUpper)) {
                    $suggestedKlas = 'Product Sample';
                } elseif (strpos($rawHs, '8712') === 0 || ($cntOut > 0 && $cntOut >= $cntIn)) {
                    $suggestedKlas = 'Finished Goods';
                } elseif ($cntIn > 0) {
                    $suggestedKlas = 'Raw Materials';
                } else {
                    $suggestedKlas = 'Raw Materials';
                }

                $candidates[] = [
                    'source'         => 'staging',
                    'raw_kode'       => $rawKode,
                    'kode_barang'    => $kode,
                    'is_minus'       => $isMinus,
                    'uraian'         => $row['uraian'] ?? '',
                    'pos_tarif'      => preg_replace('/[^0-9]/', '', $row['pos_tarif'] ?? ''),
                    'kode_satuan'    => $satuan,
                    'unit_price'     => floatval($row['unit_price'] ?? 0),
                    'klas'           => $suggestedKlas,
                    'is_klas_valid'  => true,
                    'doc_types'      => $row['doc_types'] ?? '',
                    'jml_transaksi'  => (int)$row['jml_transaksi'],
                    'exists'         => $exists,
                    'selected'       => true
                ];
            }
        }
    }

    $masterExistingUnits = [];
    foreach ($existingItems as $k => $item) {
        $masterExistingUnits[$k] = strtoupper(trim($item['KODE_SATUAN'] ?? ''));
    }

    echo json_encode([
        'status'             => 'OK',
        'source'             => $source,
        'allow_lowercase'    => $allowLowercase,
        'active_cmp_name'    => $activeCmpName,
        'total'              => count($candidates),
        'data'               => $candidates,
        'klas_options'       => $klasList,
        'existing_units'     => $masterExistingUnits,
        'existing_desc_map'  => $existingDescMap
    ]);
    exit;
}

// 6. AJAX: SIMPAN HASIL IMPORT DARI DATABASE (bc_1ab2 ATAU bc_ceisa_barang)
if ($action === 'save_imported_materials') {
    header('Content-Type: application/json; charset=utf-8');
    $itemsJson = $_POST['items'] ?? '[]';
    $items = json_decode($itemsJson, true);

    if (!is_array($items) || empty($items)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Tidak ada item yang dipilih untuk diimport.']);
        exit;
    }

    // Map tipe valid
    $validKlasMap = [];
    $qK = $koneksi->query("SELECT tipe FROM bc_tipe");
    if ($qK) {
        while ($tk = $qK->fetch_assoc()) {
            $validKlasMap[$tk['tipe']] = true;
        }
    }

    $inserted = 0;
    $updated  = 0;
    $processedCodes = [];

    $koneksi->begin_transaction();
    $itemErrors = [];

    try {
        foreach ($items as $idx => $it) {
            $rawKode = trim(str_replace(['[', ']'], '', $it['kode_barang'] ?? ''));
            $uraian  = trim($it['uraian'] ?? '');
            $hs      = preg_replace('/[^0-9]/', '', $it['pos_tarif'] ?? '');
            $satuan  = strtoupper(trim($it['kode_satuan'] ?? 'PCE'));
            $harga   = floatval($it['unit_price'] ?? 0);
            $klas    = trim($it['klas'] ?? '');

            // 1. VALIDASI MUTLAK: DILARANG KERAS KODE '-' ATAU KOSONG
            if ($rawKode === '-' || $rawKode === '') {
                throw new Exception("Baris #" . ($idx + 1) . " ('$uraian'): DILARANG KERAS Kode Barang bernilai '-' atau kosong! Wajib tentukan kode barang baru sebelum menyimpan.");
            }

            // 2. FORMAT KODE: Huruf Kapital (Default) vs Allow Huruf Kecil
            $kode = $allowLowercase ? $rawKode : strtoupper($rawKode);
            $kode = str_replace(['[', ']'], '', $kode);
            $kode = mb_substr($kode, 0, 100);

            // Validasi keunikan dalam batch
            $normKey = strtoupper($kode);
            if (isset($processedCodes[$normKey])) {
                $prevUnit = $processedCodes[$normKey];
                if ($prevUnit !== $satuan) {
                    throw new Exception("Baris #" . ($idx + 1) . " (Kode: $kode): DILARANG! Kode barang '$kode' digunakan untuk 2 satuan berbeda dalam batch ('$prevUnit' dan '$satuan'). Harap bedakan kodenya (misal: '{$kode}({$satuan})').");
                }
                // Lewati duplikasi identik dalam batch pengiriman yang sama
                continue;
            }
            $processedCodes[$normKey] = $satuan;

            // 3. VALIDASI & NORMALISASI URAIAN MULTI-BYTE / FULLWIDTH
            if (empty($uraian)) {
                throw new Exception("Baris #" . ($idx + 1) . " (Kode: $kode): Uraian barang wajib diisi.");
            }

            // Normalisasi tanda baca fullwidth & karakter khusus Asia agar tersimpan rapi dan kompatibel
            $uraian = str_replace(
                ['（', '）', '【', '】', '［', '］', '〔', '〕', '、', '，', '：', '；', '“', '”', '’', '‘', '—', '–'],
                ['(',  ')',  '[',  ']',  '[',  ']',  '(',  ')',  ', ', ', ', ': ', '; ', '"', '"', "'", "'", '-', '-'],
                $uraian
            );
            if (!mb_check_encoding($uraian, 'UTF-8')) {
                $uraian = mb_convert_encoding($uraian, 'UTF-8', 'UTF-8');
            }
            $uraian = mb_substr(trim($uraian), 0, 255);

            // 4. VALIDASI MUTLAK: KLAS TIDAK BOLEH KOSONG ATAU '-'
            if (empty($klas) || $klas === '-' || !isset($validKlasMap[$klas])) {
                throw new Exception("Baris #" . ($idx + 1) . " (Kode: $kode): Klasifikasi (KLAS) '$klas' tidak valid atau kosong! Pilih klasifikasi resmi dari daftar referensi.");
            }

            $satuan = substr($satuan, 0, 5);
            $hs     = substr($hs, 0, 20);
            $klas   = mb_substr($klas, 0, 40);

            $escKode    = $koneksi->real_escape_string($kode);
            $escUraian = $koneksi->real_escape_string($uraian);
            $escHs     = $koneksi->real_escape_string($hs);
            $escSat    = $koneksi->real_escape_string($satuan);
            $escKlas   = $koneksi->real_escape_string($klas);

            // Cek apakah item sudah ada di bc_material
            $chk = $koneksi->query("SELECT KODE_SATUAN FROM bc_material WHERE KODE_BARANG = '$escKode' AND (cmp_id = '$escSessionCmp' OR cmp_id = '') LIMIT 1");
            $isExist = ($chk && $chk->num_rows > 0);

            if ($isExist) {
                $rowMat = $chk->fetch_assoc();
                $existingSat = strtoupper(trim($rowMat['KODE_SATUAN'] ?? ''));
                if ($existingSat !== '' && $satuan !== '' && $existingSat !== $satuan) {
                    if (!empty($_POST['auto_resolve_diff_unit']) || !empty($_REQUEST['auto_resolve_diff_unit'])) {
                        // Otomatisasi: buat kode baru dengan pembeda satuan
                        $baseKode = preg_replace('/\([^\)]+\)$/', '', $kode);
                        $newKode  = "{$baseKode}({$satuan})";
                        $seq = 1;
                        while (isset($processedCodes[strtoupper($newKode)])) {
                            $newKode = "{$baseKode}({$satuan})-{$seq}";
                            $seq++;
                        }
                        $kode = $newKode;
                        $escKode = $koneksi->real_escape_string($kode);
                        $processedCodes[strtoupper($kode)] = $satuan;

                        // Periksa lagi apakah kode dengan pembeda satuan ini sudah ada di database
                        $chkNew = $koneksi->query("SELECT 1 FROM bc_material WHERE KODE_BARANG = '$escKode' AND (cmp_id = '$escSessionCmp' OR cmp_id = '') LIMIT 1");
                        if ($chkNew && $chkNew->num_rows > 0) {
                            $isExist = true;
                        } else {
                            $isExist = false;
                        }
                    } else {
                        throw new Exception("Baris #" . ($idx + 1) . " (Kode: $kode): Kode barang '$kode' sudah terdaftar di Master Barang dengan satuan '$existingSat'. Dilarang mengubah satuan menjadi '$satuan'. Harap gunakan kode berbeda (misal: '{$kode}({$satuan})').");
                    }
                }
                // Update item yang sudah ada (hanya update kolom relevan)
                $sql = "UPDATE bc_material SET
                    URAIAN = '$escUraian',
                    POS_TARIF = IF('$escHs' != '', '$escHs', POS_TARIF),
                    KODE_SATUAN = IF('$escSat' != '', '$escSat', KODE_SATUAN),
                    UNIT_PRICE = IF($harga > 0, $harga, UNIT_PRICE),
                    KLAS = '$escKlas',
                    TGL_UPDATE = NOW()
                    WHERE KODE_BARANG = '$escKode' AND (cmp_id = '$escSessionCmp' OR cmp_id = '')";
                if (!$koneksi->query($sql)) {
                    $itemErrors[] = "Update [$kode]: " . $koneksi->error;
                    continue;
                }
                $updated++;
            } else {
                // Insert item baru
                $sql = "INSERT INTO bc_material (
                    cmp_id, KODE_BARANG, URAIAN, POS_TARIF, KODE_SATUAN, UNIT_PRICE,
                    KODE_VALUTA, KLAS, AKTIF, TGL_REGISTER
                ) VALUES (
                    '$escSessionCmp', '$escKode', '$escUraian', '$escHs', '$escSat', $harga,
                    'IDR', '$escKlas', 'Y', NOW()
                )";
                if (!$koneksi->query($sql)) {
                    $itemErrors[] = "Insert [$kode]: " . $koneksi->error;
                    continue;
                }
                $inserted++;
            }
        }

        if (($inserted + $updated) === 0 && !empty($itemErrors)) {
            throw new Exception("Gagal menyimpan item ke database: " . implode('; ', array_slice($itemErrors, 0, 5)));
        }

        $koneksi->commit();

        $msg = "Import berhasil disimpan! Berhasil menambahkan <strong>$inserted</strong> item baru dan memperbarui <strong>$updated</strong> item yang sudah ada.";
        if (!empty($itemErrors)) {
            $msg .= "<br><small style='color:#fa8c16;'>⚠️ Catatan: " . count($itemErrors) . " item dilewati karena kesalahan format.</small>";
        }

        echo json_encode([
            'status'   => 'OK',
            'inserted' => $inserted,
            'updated'  => $updated,
            'total'    => ($inserted + $updated),
            'errors'   => $itemErrors,
            'message'  => $msg
        ]);
    } catch (Exception $e) {
        $koneksi->rollback();
        echo json_encode([
            'status'  => 'ERROR',
            'message' => $e->getMessage()
        ]);
    }
    exit;
}

// 7. AJAX: PINDAH KLASIFIKASI BARANG (SELECTED ATAU MASSAL) + SINKRONISASI KE bc_1ab2
// Helper: pastikan skema audit trail bc_klas_log dan bc_material.Old_Klas siap
function ensureKlasAuditSchema($koneksi) {
    static $done = false;
    if ($done) return;
    $done = true;

    $koneksi->query("CREATE TABLE IF NOT EXISTS bc_klas_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        cmp_id VARCHAR(30) NOT NULL DEFAULT 'SYSTEM',
        kode_barang VARCHAR(100) NOT NULL,
        uraian VARCHAR(255) NULL,
        klas_lama TEXT NULL,
        klas_baru VARCHAR(50) NOT NULL,
        reason VARCHAR(255) NULL,
        affected_tables TEXT NULL,
        total_affected_rows INT DEFAULT 0,
        scope VARCHAR(30) DEFAULT 'all_plants',
        changed_by VARCHAR(50) NOT NULL,
        user_ip VARCHAR(50) NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_kode (kode_barang),
        INDEX idx_cmp (cmp_id),
        INDEX idx_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $chkReason = $koneksi->query("SHOW COLUMNS FROM bc_klas_log LIKE 'reason'");
    if ($chkReason && $chkReason->num_rows === 0) {
        $koneksi->query("ALTER TABLE bc_klas_log ADD COLUMN reason VARCHAR(255) NULL AFTER klas_baru");
    }

    $chkOld = $koneksi->query("SHOW COLUMNS FROM bc_material LIKE 'Old_Klas'");
    if ($chkOld && $chkOld->num_rows === 0) {
        $koneksi->query("ALTER TABLE bc_material ADD COLUMN Old_Klas VARCHAR(50) NULL AFTER KLAS");
    }
}

// Helper: sinkronkan perubahan KLAS ke seluruh tabel transaksi terkait per plant & kode barang
function syncKlasToRelatedTables($koneksi, $kodeBarang, $cmpId, $newKlas) {
    $escKlas = $koneksi->real_escape_string($newKlas);
    $escKode = $koneksi->real_escape_string($kodeBarang);
    $cmpCond = (!empty($cmpId) && $cmpId !== 'ALL')
        ? "AND cmp_id = '" . $koneksi->real_escape_string($cmpId) . "'"
        : "";

    $tables = [
        ['table' => 'bc_1ab2',               'col_klas' => 'KLAS', 'col_kode' => 'KODE_BARANG'],
        ['table' => 'bc_1ab',                'col_klas' => 'KLAS', 'col_kode' => 'KODE_BARANG'],
        ['table' => 'bc_issue2',             'col_klas' => 'klas', 'col_kode' => 'kode_barang'],
        ['table' => 'bc_issue_dept_req_dtl', 'col_klas' => 'klas', 'col_kode' => 'kode_barang'],
        ['table' => 'bc_material_approval',  'col_klas' => 'klas', 'col_kode' => 'kode_internal'],
    ];

    $affectedTables = [];
    $totalRows = 0;
    foreach ($tables as $t) {
        $tbl = $t['table'];
        $ck  = $t['col_klas'];
        $cd  = $t['col_kode'];
        $sql = "UPDATE `$tbl` SET `$ck` = '$escKlas' WHERE `$cd` = '$escKode' $cmpCond AND (`$ck` != '$escKlas' OR `$ck` IS NULL OR TRIM(`$ck`) = '')";
        if (@$koneksi->query($sql)) {
            $cnt = max(0, (int)$koneksi->affected_rows);
            if ($cnt > 0) {
                $affectedTables[] = "$tbl($cnt)";
                $totalRows += $cnt;
            }
        }
    }
    return [$totalRows, $affectedTables];
}

// Helper: catat setiap perubahan KLAS ke tabel audit bc_klas_log
function logKlasChange($koneksi, $cmpId, $kodeBarang, $uraian, $klasLama, $klasBaru, $affectedTables, $totalAffectedRows, $scope = 'manual', $reason = '') {
    ensureKlasAuditSchema($koneksi);
    $changedBy = $_SESSION['username'] ?? ($_SESSION['user_id'] ?? ($_SESSION['nama'] ?? 'ADMIN'));
    $userIp    = $_SERVER['REMOTE_ADDR'] ?? 'CLI';
    $tblStr    = is_array($affectedTables) ? implode(', ', $affectedTables) : (string)$affectedTables;
    $cmpVal    = !empty($cmpId) ? $cmpId : 'SYSTEM';
    $uraianVal = function_exists('mb_substr') ? mb_substr((string)$uraian, 0, 250) : substr((string)$uraian, 0, 250);
    $reasonVal = function_exists('mb_substr') ? mb_substr((string)$reason, 0, 250) : substr((string)$reason, 0, 250);

    $stmt = $koneksi->prepare("INSERT INTO bc_klas_log (cmp_id, kode_barang, uraian, klas_lama, klas_baru, reason, affected_tables, total_affected_rows, scope, changed_by, user_ip) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    if ($stmt) {
        $rowsInt = (int)$totalAffectedRows;
        $stmt->bind_param("sssssssisss", $cmpVal, $kodeBarang, $uraianVal, $klasLama, $klasBaru, $reasonVal, $tblStr, $rowsInt, $scope, $changedBy, $userIp);
        $stmt->execute();
        $stmt->close();
    }
}

/**
 * Rule engine deteksi KLAS otomatis berdasarkan HS Code (POS_TARIF), Satuan (KODE_SATUAN),
 * serta pola deskripsi/kode barang PT Framas Indonesia (Plastik Resin Raw Materials & Footwear Finished Goods).
 * @return array [target_klas|null, reason, confidence ('HIGH'|'MEDIUM'|'SKIP')]
 */
function detectKlasByHsAndUnit($row) {
    $kode   = strtoupper(trim((string)($row['KODE_BARANG'] ?? '')));
    $uraian = strtoupper(trim((string)($row['URAIAN'] ?? '')));
    $hs     = preg_replace('/[^0-9]/', '', (string)($row['POS_TARIF'] ?? ''));
    $sat    = strtoupper(trim((string)($row['KODE_SATUAN'] ?? '')));
    $cur    = trim((string)($row['KLAS'] ?? ''));

    $hs4 = substr($hs, 0, 4);
    $hs6 = substr($hs, 0, 6);

    $isPairUnit   = in_array($sat, ['PR', 'PRS', 'NPR'], true);
    $isWeightUnit = in_array($sat, ['KG', 'KGM', 'TNE'], true);

    $isWasteKw = (bool)preg_match('/\b(WASTE|AFVAL|SCRAP|CRUSHED|ABU CRUSERAN|BEKUAN)\b/i', $uraian) || strpos($kode, 'SCRAP') === 0;
    $isMoldKw  = (bool)preg_match('/\b(MOLD|MOULD|CETAKAN)\b/i', $uraian) && !preg_match('/\b(MOLDING MACHINE|INJECTION MACHINE|PART|PARTS|COMPONENT|PIN\b|PINS\b|SPARE|HEATER|SCREW|CLEANER|OIL|GREASE|TEMPERATURE CONTROLLER|TEME?PRATURE CONTROL|OPENING MACHINE|CLAMPING)\b/i', $uraian);
    $isRobotKw = (bool)preg_match('/\b(TAKE[-\s]*OUT\s*ROBOT|SERVO\s*ROBOT|TRAVERSE.*ROBOT|AXIS\s*ROBOT|ROBOT\s*MANIPULATOR|ROBOT\s+SEMA|ROBOT\s+SCII|ROBOT\s+MODEL|COBOT)\b/i', $uraian) && !preg_match('/\b(INJECTION\s*MOLDING\s*MACHINE|MOLDING\s*MACHINE|PART\b|PARTS\b|PENDANT|ADAPTOR|ADAPTER|SPACER|BRACKET|STAND\b|BOX\b|CABLE|KABEL|QUICK\s*CHANGER|ACCESSOR|BASE\b|BELLOWS|VACUM|VACUUM|CRUSHER|CONVEYOR|ROBODRILL)\b/i', $uraian);
    $isMachKw  = (bool)preg_match('/\b(INJECTION.*MACHINE|MOLDING MACHINE|DRYER|GRANULATOR|CRUSHER|CONVEYOR|MILLING|LATHE|CNC MACHINE|FORKLIFT)\b/i', $uraian) && !preg_match('/\b(PART|SPARE|SEAL|O-RING|BEARING|VALVE|SENSOR|HEATER|SWITCH|CABLE|RELAY|PENDANT|FILTER|NOZZLE|TIEBAR|TIE BAR|BARREL|SCREW|COVER|CHILLER)\b/i', $uraian);
    $isPartKw  = (bool)preg_match('/\b(PART |SPARE\s*PART|O-RING|OIL SEAL|BEARING|VALVE|SENSOR|THERMOCOUPLE|HEATER|CONTACTOR|RELAY|SWITCH|CAP SCREW|SOCKET HEAD|BOLT|NUT|WASHER|GASKET|CYLINDER|PISTON|TIE\s*BAR|NOZZLE|FITTING|HOSE|COUPLING|SOLENOID|MOTOR|PUMP|INVERTER|FILTER|COVER\b|GEARBOX|BUSHING|PENDANT|EJECTOR PIN|DOWEL PIN|ANGULAR PIN)\b/i', $uraian);
    $isToolKw  = (bool)preg_match('/\b(WOODEN JIG|WOOD GAUGE|JIG\b|CALIPER|MICROMETER|WRENCH|SPANNER|DRILL|ENDMILL|END MILL|CUTTER|BLADE|CARBIDE|REAMER|TAP\b|RAGUM|TEST\s*PLATE|TESTPLATE|SHARPENING|GAUGE)/i', $uraian);
    $isEquipKw = (bool)preg_match('/\b(PALLET|TROLLEY|TROLLY|CONTAINER|BIN\b|BAK\b|RACK|MEJA|TABLE|CABINET|CHAIR|CRANE|HOIST|STAIR|MONITOR|PRINTER|SCANNER|LAPTOP|COMPUTER|AIR CONDITIONER|FAN|BLOWER|LOCKER|CHILLER)\b/i', $uraian);

    if ($cur === 'Robot') {
        return [null, '', 'SKIP'];
    }

    // 0. ROBOT (Unit Robot Otomasi Capital Goods)
    if ($isRobotKw && !$isPartKw && !$isEquipKw && !$isToolKw) {
        return ['Robot', "Unit Robot Otomasi (" . ($hs ?: 'CG') . ")", 'HIGH'];
    }

    // 1. WASTES (HS 3915 / 7204 or explicit scrap keywords, excluding containers/trolleys/parts/molds/granulator/runner)
    if (($hs4 === '3915' || $hs4 === '7204' || ($isWasteKw && $cur !== 'Raw Materials'))
        && !$isEquipKw && !$isPartKw && !$isMoldKw && !preg_match('/\b(GRANULATOR|SPRUE|RUNNER|FMB|2311|2316|S50C)\b/i', $uraian)) {
        return ['Wastes', "HS " . ($hs4 ?: '-') . " / Scrap & Waste Plastik", 'HIGH'];
    }

    // 2. FINISHED GOODS: Satuan PR / PRS / NPR (Pasang) -> Produk jadi komponen sepatu Framas
    if ($isPairUnit) {
        if (preg_match('/\b(WOODEN JIG|WOOD GAUGE|TEST\s*PLATE|TESTPLATE|GAUGE)/i', $uraian)) {
            return ['Tools', "Satuan $sat namun item alat ukur/Jig", 'MEDIUM'];
        }
        if (preg_match('/\b(PART\s*MOLD|PART OF MOLD)\b/i', $uraian)) {
            return ['Sparepart', "Satuan $sat namun deskripsi Part Mold", 'MEDIUM'];
        }
        if ($hs4 === '6406' || !$isMoldKw) {
            return ['Finished Goods', "Satuan Pair ($sat)" . ($hs4 ? " + HS $hs4" : ''), 'HIGH'];
        }
    }

    // 3. FINISHED GOODS: HS 6406 (Komponen Alas Kaki / Outsole / Heel Counter / Cleat)
    if ($hs4 === '6406') {
        if (preg_match('/\b(WOODEN JIG|WOOD GAUGE|JIG\b|GAUGE)/i', $uraian)) {
            return ['Tools', "HS 6406 namun deskripsi Jig/Alat Ukur", 'MEDIUM'];
        }
        if (preg_match('/\b(PART\s*MOLD|PART OF MOLD)\b/i', $uraian)) {
            return ['Sparepart', "HS 6406 namun deskripsi Part Mold", 'MEDIUM'];
        }
        if (preg_match('/\b(TEST\s*PLATE|TESTPLATE)\b/i', $uraian) && $cur === 'Factory Equipment') {
            return [null, '', 'SKIP'];
        }
        if (preg_match('/\b(OUTSOLE|BOTTOM|SOLE|HEEL|CLEAT|COMPONENT|INSOLE|QTR|CS2|CS3|PAD|OS\b)\b/i', $uraian) || $sat === '' || $isPairUnit) {
            if ($cur !== 'Finished Goods') {
                return ['Finished Goods', "HS 6406 (Komponen Alas Kaki Framas)", 'HIGH'];
            }
        }
    }

    // 4. RAW MATERIALS: Bahan Baku Plastik (HS 3901-3914), Pigmen/Masterbatch (3204-3207), Additives (3812, 3824, 4002, 3506)
    if (($hs4 >= '3901' && $hs4 <= '3914') || ($hs4 >= '3204' && $hs4 <= '3207') || in_array($hs4, ['3812', '3824', '4002', '3506'], true)) {
        if ($isMoldKw || $isEquipKw || preg_match('/\b(TUBE|MESH|TEST\s*PLATE|SEAL|GASKET|O-RING|TAPE|FILM|SHEET|BAG|SACK)\b/i', $uraian)) {
            if (preg_match('/\b(DESMOPAN|PEBAX|TPU|POLYURETH|RESIN|PELLET|PARTICLE|MASTERBATCH|FMB|FDC|PIGMENT|PIG |RAW MATERIAL|RILSAN|AVALON|UTECHLLAN|ESTANE|ELASTOLLAN)\b/i', $uraian)) {
                return ['Raw Materials', "HS $hs4 (Polimer/Resin/Pigmen Plastik Framas)" . ($sat ? " [$sat]" : ''), 'HIGH'];
            }
            return [null, '', 'SKIP'];
        }
        if ($isWeightUnit || $sat === '' || preg_match('/\b(DESMOPAN|PEBAX|TPU|POLYURETH|RESIN|PELLET|PARTICLE|MASTERBATCH|FMB|FDC|PIG |FAP |RAW MATERIAL|RILSAN|AVALON|UTECHLLAN|ULTRAMID|ZYTEL|TECHNYL|HIPS|ABS|PP|PE|EVA|TPR)\b/i', $uraian)) {
            return ['Raw Materials', "HS $hs4 (Bahan Baku Plastik / Pigmen)" . ($sat ? " [$sat]" : ''), 'HIGH'];
        }
    }

    $isStrictMoldCode = (bool)(
        $kode !== 'B504' && (
            preg_match('/^FM[0-9]{3,6}$/', $kode)
            || preg_match('/^B[0-9]{4,6}$/', $kode)
            || in_array($kode, ['B010', 'B025', 'B026', 'B102'], true)
            || preg_match('/^(FM[0-9]{3,6}|B[0-9]{4,6})(\s*[\/&]\s*(FM[0-9]{3,6}|B[0-9]{4,6}|[0-9]{4,6}))+$/', $kode)
        )
    );

    // 5. MOLD: HANYA kode FMxxxx / Bxxxx (angka) + HS 8480*
    if ($isStrictMoldCode) {
        if ($cur !== 'Mold') {
            return ['Mold', "Kode Mold Resmi ($kode)", 'HIGH'];
        }
    } elseif ($hs4 === '8480') {
        if ($cur === 'Mold') {
            if ($isToolKw || preg_match('/^FI94/', $kode)) {
                return ['Tools', "HS $hs4 Tools/Jig/Gauge (Non-FM/B)", 'MEDIUM'];
            }
            if ($isMachKw && !$isPartKw) {
                return ['Machine', "HS $hs4 Machine (Non-FM/B)", 'MEDIUM'];
            }
            return ['Sparepart', "HS $hs4 Sparepart/Komponen Mold (Non-FM/B)", 'MEDIUM'];
        }
    }

    // 6. MACHINE vs SPAREPART for HS 8477
    if ($hs4 === '8477') {
        if (($hs6 === '847790' && ($isPartKw || in_array($cur, ['Finished Goods', 'Mold'], true))) || ($isPartKw && !$isToolKw && !$isEquipKw)) {
            if (!in_array($cur, ['Sparepart', 'Mold'], true)) {
                return ['Sparepart', "HS $hs6 (Sparepart Mesin Injeksi)", 'MEDIUM'];
            }
        } elseif (in_array($hs6, ['847710', '847720', '847730', '847740', '847751', '847759', '847780'], true) && $isMachKw && !$isPartKw) {
            if ($cur !== 'Machine') {
                return ['Machine', "HS $hs6 (Mesin Injeksi/Plastik)", 'HIGH'];
            }
        }
    }

    // 7. TOOLS: HS 8204-8209
    if ($hs4 >= '8204' && $hs4 <= '8209') {
        if ($isToolKw && $cur !== 'Tools') {
            return ['Tools', "HS $hs4 (Perkakas/Cutting Tools)", 'MEDIUM'];
        }
    }

    // 8. SPAREPART mekanik salah kamar ke Finished Goods / Raw Materials / Mold
    if (in_array($hs4, ['4016', '8481', '8482', '8483', '8484', '9026', '9032'], true) && !$isEquipKw && !$isMachKw) {
        if (in_array($cur, ['Finished Goods', 'Raw Materials', 'Mold'], true)) {
            return ['Sparepart', "HS $hs4 (Komponen Mekanik/Sparepart)", 'HIGH'];
        }
    }

    // 9. Barang bukan 6406 & bukan pair yang salah masuk Finished Goods
    if ($cur === 'Finished Goods' && $hs4 !== '6406' && !$isPairUnit) {
        if ($isStrictMoldCode) {
            return ['Mold', "Kode Mold Resmi FM/B (Salah masuk Finished Goods)", 'HIGH'];
        }
        if ($isPartKw || $hs6 === '847790' || $hs4 === '8460') {
            return ['Sparepart', "HS " . ($hs4 ?: '-') . " / Deskripsi Sparepart (Salah masuk Finished Goods)", 'HIGH'];
        }
    }

    // 10. FACTORY EQUIPMENT -> SPAREPART: Cek HS Code part mesin/mekanik/elektrik + baca Nama Barang (URAIAN)
    if ($cur === 'Factory Equipment' && $hs4 !== '6406') {
        $isNonPartAsset = (bool)preg_match('/\b(RACK|RACKING|RAK\b|MEJA|TABLE|DESK|CABINET|LOCKER|CHAIR|KURSI|TROLLEY|TROLLY|PALLET|HAND\s*PALLET|STACKER|CRANE|HOIST|GANTRY|STAIR|BRIDGE|FORKLIFT|FORKLIF|REACH\s*TRUCK|HAND\s*TRUCK|PRINTER|PRINT\s+SCAN|SCANNER|MONITOR|MINIPC|MINI\s*PC|LAPTOP|COMPUTER|CISCO|CATALYST|TRANSCEIVER|APC\s+SMART|APC\s+UPS|UPS\b|SMART\s*TV|RUGGED\s*CASE|AIR\s*CONDITIONER|CHILLERS?|COOLING\s*TOWER|VACUM|VACUUM\s*CLEANER|RESIN\s*DRYER|DRYER|SPEEDCRUSHER|CRUSHER|GRANULATOR|MIXER|TCU-MATIC|THE?MPERATUR[E]?\s*CONTROL(?:LER)?|MOLD\s*TEMP|THERMOSTAT\s*CONTROL|AGING\s*OVEN|BURNING\s*OVEN|TEST\s*CHAMBER|CONVEYOR|CONVEYING|METAL\s*DETECTOR|VIBRATION\s*SCREENER|CALIBRATOR|SHREDDER|EOAT\b|SCALES?|TIMBANGAN|WEIGHING|JIG\b|GAUGE(?!\s+AND\s+THE\s+HOSE)|CALIPER|MICROMETER|WRENCH|AIR\s*TOOLS|GRINDER|POLISHING\s*STONE|OIL\s*STONE|FELT\s*BOB|MOUNTED\s*POINTS|RUBBERIZE\s*POINTS|ABRASIVE\s*PAPER|CUTTING\s*WHEEL|HAND\s*TAP|REAMER|DRILL\s+DIA|BEARING\s*HEATER|TEST\s*PLATE|TESTPLATE|DOUBLE\s*TAPE|MASKING\s*TAPE|STERCH\s*FILM|PENETRATING\s*OIL|LUBRICANT|GREASE\s+EP|RENOLIN|RENOLIT|SULFURIC|CLEANER|CHEMICAL\s*TREATMENT|AIR\s*COOLANT|ALAT\s*KEBERSIHAN|ALUMINIUM\s*PROFILE|BARCODE\s*PLATE|SHOE\s*HORN|ABRASION\s*RESIS|HARDNESS\s*SHORE|SLIP\s*RESIS|DUROMETER|DAYLIGHT|HEIGHT\s*GAUGE|FOOT\s*STEP|POLE\s*GUARD|SAFETY\s*RAIL|SAFETY\s*GATE|CURTAIN|FENCE|BINS?\b|CONTAINER|DIVIDER|BLUE\s*BOX|RED\s*BOX|BOX\s+JX|THERMAL\s*SEMICOAT|ACRYLIC|KARPET|ALAS\s*KARET|INSULATION|TANK\s+COMPRESS|AIR\s*TANK|DUMMY\s*MOLD|MOVACOLOR|SINGLE\s*GIRDER|STRUCTURE\s+FOR\s+CRANE|MOB\s*DEMOB|CHAIN\s*SLING|RADIO\s*REMOTE\s*CONTROL|LASER\s*WELDING|CLEANING\s*MACHINE|JAHIT\s*KARUNG|DRY\s*ICE|PAPER\s*SHREADER|WORKBENCH|SINGLE\s*HOPPER|MODBUS\s*GATEWAY|MIFARE\s*SECTOR\s*READER|BOOSTER\s*PUMP|GRUNDFOS|SIGNAL\s*TOWER|TOWER\s*LAMP|EMERGENCY\s*LAMP|SEMERGENCY\s*LAMP|LED\s*HIGH\s*BAY|DIES\s+INSOLE|EXTENDER\s+X4262|TAKE-OUT\s*ROBOT)\b/i', $uraian);

        $isExplicitPartContext = (bool)preg_match('/\b(SPARE\s*PART|PART\s+FOR|PARTS?\s+OF|PART\s+MACHINE|PART\s+INJECTION|PART\s+ENGEL|PART\s+SHINI|PENJEPIT\s+PISAU|FIXED\s+BLADES|USE\s+FOR\s+STC|WARRANTY\s+FOR\s+MOLD\s*TEMP|SCREW\s+SET.*MULTIPLAST|MOVING\s+PLATEN\s+ENGEL|GREASE\s*LUBE|BRAKE\s+LINING)\b/i', $uraian)
            && !preg_match('/\b(RACK|MEJA|TABLE|TAKE-OUT\s*ROBOT)\b/i', $uraian);

        if (!$isNonPartAsset || $isExplicitPartContext) {
            $isSparepartName = (bool)preg_match('/\b(SPARE\s*PART|PART\s+(FOR|OF|MACHINE|INJECTION|ENGEL|SHINI)|PARTS\b|O[\s-]*RING|ORING|OIL\s*SEAL|SEAL\s+(USH|ISI|LBH)|SEAL;|ORAR00|MECHANICAL\s+SEAL|PACKING\s+(KARET|SET)|SEALING\s+PACKING|GASKET|BEARING|PILLOW\s*BLOCK|LINEAR\s*(WAY|GUIDE)|HIWIN|SOLENOID|SELENOID|VALVE|MANIFOLD|CUPLA|COUPLING|AIR\s*FITTING|SMC\s*FITTING|NIPPLE|NEPPLE|ELBOW|TEE\s*GALVANIS|WATER\s*MUR|REDUCER\s+\d|SOCKET\s*HEAD|CAP\s*SCREW|COUNTERSUNK\s*HEAD|SCREW\s*(SET|BARREL|PLUG|CHROMATE)|SET\s*SCREW|BOLT\s*(LM|DIA|SUS|\d)|HEX\s*BOLT|PULLER\s*BOLT|STAPPING|NUT\s*M\s*\d|LOCK\s*NUT|FLANGE\s*NUT|HEXAGON\s*NUT|WASHER|RING\s*(PER|PLAT)|EJECTOR\s*(PIN|ENSL|SLEEVE)|RETURN\s*PIN|ANGULAR\s*PINS?|DOWEL\s*PIN|RUNNER\s*PULLER|COOLING\s*(PLUG|JOINT)|LOCKING\s*RING|SHIM\s*PLATE|HOSE\s*(TEFLON|HYDRAULIC|PU|100|GREASE|NEPPLE|CLAMP|\d+)|FIT\s+\d+\s+MB|THERMOCOUPLE|PROBE\s*PT1000?|RESISTANCE\s*THERMOMETER|TRANSDUCER|TRANDUCER|PROXIMITY|SMART\s*SENSOR|PRESSURE\s*(SENSOR|TRANSMITTER|SWITCH|VALVE)|CONTACTOR|AUXILARY|OVERLOAD\s*RELAY|SAFETY\s*RELAY|TIME\s*RELAY|SWITCHING\s*RELAY|SSR\b|RELAY\b|CIRCUIT\s*BREAKER|BREAKER\s+\d|MCB\b|MCCB\b|SOCKET\s*TIMER|THERMO\s*SWITCH|LIMIT\s*SWITCH|MAGNETIC\s*SWITCH|MAIN\s*SWITCH\s*PLUG|SWITCH\s*BOX|HEATING\s*(ELEMENT|BAND)|BAND\s*HEATER|CARTRIDGE\s*HEATER|HEATER\s*(DAIS|\d)|RESISTOR|CAPACITOR|INVERTER|POWER\s*MODULE|POWER\s*SUPPLY|DRIVER\s*FOR\s*SERVO|INJECTION\s*CYLINDER|ARM\s*TOGGLE|MOVING\s*PLATEN|BARREL\s*(SET|HEAD)|GEARBOX|SYNCHRONOUS\s*BELT|TIMING\s*BELT|V-BELT|\bBELT\b|FILTER\s*(SCREEN|ELEMENT|CARTRIDGE|REGULATOR|BUSA)|DISC\s*FILTER|PISAU\s*(EXTRUDER|CRUSHER)|FIXED\s*BLADE|PENJEPIT\s*PISAU|BUSHING|CLAMP\s*(LEVER|MOLD)|TERMINAL\s*BOARD|ELECTRONIC\s*BOARD|BOARD\s*ASSY|SXPL-D\s*BOARD|COLORED\s*LCD|TOUCH\s*PANEL|HARNESS|CEE\s*PLUGS?|CEE\s*WALL|PLUG\s*250A|WALL\s*MOUNTED\s*RECEP|CIRCULAR\s*CONECTOR|CONNECTOR\s+HE-|CONNECTING\s*TERMINAL|TEE\s*LESTRIK|TIE\s*MOUNTS\s*CABLE|SCUN\s*DIA|SPIRAL\s*CABLE|CABLE\s*(ASS|FOR|YSLY|BELDEN|NYYHY|NYMHY|NYA|OPTION|TIES)|KABEL\s*(BELDEN|OPTION|NYAF)|NOZZLE\b|FLAT\s*FAN\s*NOZZLE|GREASE\s*(LUBE|NIPPLE)|OIL\s*POWER\s*PACK|AUTOLOADER\s*PART|PO\s*LOCK|BRAKE\s*LINING|KIPAS\s*(PANEL|BLOWER|ORIX)|ROTARY\s*FAN|BELLOWS\s*CUP|SUCTION\s*STEM|REVERSED\s*MINI\s*AIR|PUMP\s*\(?\d*TYPE|WATER\s*PUM|HYD-MTR|\bMOTOR\s+(POMPA|VCM)\b|COIL\s+110V|SOLENOID\s*COIL|SLIDE\s*UNIT|LEVELLING\s*PAD|SPACER\b|SUPPORT\s+BSB|SUPPORT\s+C-3|LOCK\s*SET\s+MPLK|AMPERE\s*METER|VOLT\s*METER|HI-LOCK\s*UNIT)\b/i', $uraian);

            $coreSpareHs4 = ['4009', '4010', '4016', '7307', '7318', '7320', '7413', '7614', '8412', '8421', '8431', '8482', '8483', '8484', '8505', '8516', '8538'];
            if ($isSparepartName || in_array($hs4, $coreSpareHs4, true)) {
                return ['Sparepart', "HS " . ($hs4 ?: '-') . " + Nama Barang Part Mesin/Sparepart (Factory Equipment -> Sparepart)", 'HIGH'];
            }
        }
    }

    return [null, '', 'SKIP'];
}

// Helper: ekstrak daftar unik KODE_BARANG yang sudah di-escape dari payload items
function extractUniqueItemCodesFromPayload($koneksi, $items) {
    $codes = [];
    if (!is_array($items)) return $codes;
    foreach ($items as $it) {
        $c = is_array($it)
            ? trim((string)($it['kode'] ?? ($it['KODE_BARANG'] ?? '')))
            : trim((string)$it);
        if ($c !== '' && $c !== '-') {
            $codes[$c] = "'" . $koneksi->real_escape_string($c) . "'";
        }
    }
    return $codes;
}

if ($action === 'move_klas') {
    header('Content-Type: application/json; charset=utf-8');
    ensureKlasAuditSchema($koneksi);

    $mode       = trim($_POST['mode'] ?? 'selected'); // 'selected' atau 'bulk'
    $targetKlas = trim($_POST['target_klas'] ?? '');
    $sourceKlas = trim($_POST['source_klas'] ?? '');
    $sync1ab2   = (trim($_POST['sync_1ab2'] ?? '1') === '1');
    $itemsJson  = $_POST['items'] ?? '[]';
    $items      = json_decode($itemsJson, true);
    $adminUser  = $_SESSION['username'] ?? ($_SESSION['user_id'] ?? 'ADMIN');
    $escUser    = $koneksi->real_escape_string($adminUser);

    if (empty($targetKlas) || $targetKlas === '-') {
        echo json_encode(['status' => 'ERROR', 'message' => 'Klasifikasi tujuan wajib dipilih.']);
        exit;
    }

    $escTargetKlas = $koneksi->real_escape_string($targetKlas);
    $plantParam    = trim($_POST['plant'] ?? ($_REQUEST['plant'] ?? ''));
    if (!empty($plantParam) && $plantParam !== 'ALL') {
        $escP = $koneksi->real_escape_string($plantParam);
        $cmpFilterMat  = "AND cmp_id = '$escP'";
    } else {
        $cmpFilterMat  = "";
    }

    $cntMat  = 0;
    $cnt1ab2 = 0;

    if ($mode === 'selected') {
        $uniqueCodes = extractUniqueItemCodesFromPayload($koneksi, $items);
        if (empty($uniqueCodes)) {
            echo json_encode(['status' => 'ERROR', 'message' => 'Silakan pilih setidaknya satu item barang yang akan dipindahkan klasifikasinya.']);
            exit;
        }

        // Terapkan serentak ke SELURUH PLANT untuk setiap Kode Barang yang sama agar semua plant konsisten
        $condMat = "KODE_BARANG IN (" . implode(',', array_values($uniqueCodes)) . ")";

        // Snapshot data semua plant sebelum diubah untuk pencatatan audit log
        $snapRows = [];
        $qSnap = $koneksi->query("SELECT cmp_id, KODE_BARANG, URAIAN, KLAS FROM bc_material WHERE $condMat");
        if ($qSnap) {
            while ($sr = $qSnap->fetch_assoc()) $snapRows[] = $sr;
        }

        // 1. Update bc_material lintas semua plant + simpan Old_Klas
        $koneksi->query("UPDATE bc_material SET Old_Klas = IF(KLAS != '$escTargetKlas' AND (Old_Klas IS NULL OR Old_Klas = ''), KLAS, Old_Klas), KLAS = '$escTargetKlas', TGL_UPDATE = NOW(), USER_ID = '$escUser' WHERE $condMat");
        $cntMat = max(0, (int)$koneksi->affected_rows);

        // 2. Sinkronkan ke tabel transaksi terkait per plant & catat Log per item yang berubah
        foreach ($snapRows as $sr) {
            $oldK = trim((string)($sr['KLAS'] ?? ''));
            if ($oldK === $targetKlas) continue;
            $tRows = 0;
            $tTbls = ['bc_material(1)'];
            if ($sync1ab2) {
                [$syncCnt, $syncTbls] = syncKlasToRelatedTables($koneksi, $sr['KODE_BARANG'], $sr['cmp_id'], $targetKlas);
                $cnt1ab2 += $syncCnt;
                $tRows = 1 + $syncCnt;
                $tTbls = array_merge($tTbls, $syncTbls);
            } else {
                $tRows = 1;
            }
            logKlasChange($koneksi, $sr['cmp_id'], $sr['KODE_BARANG'], $sr['URAIAN'] ?? '', $oldK !== '' ? $oldK : '(Kosong)', $targetKlas, $tTbls, $tRows, 'all_plants', 'Pindah Klasifikasi Terpilih (Sinkron Semua Plant)');
        }

        $codeCnt = count($uniqueCodes);
        echo json_encode([
            'status' => 'OK',
            'count_codes' => $codeCnt,
            'count_material' => $cntMat,
            'count_1ab2' => $cnt1ab2,
            'message' => "Berhasil memindahkan $codeCnt kode barang ($cntMat baris lintas semua Plant) ke '$targetKlas'" . ($sync1ab2 ? " dan menyinkronkan $cnt1ab2 baris data di IT Inventory!" : "!") . " (Semua perubahan tercatat di Log)"
        ]);
        exit;
    } elseif ($mode === 'bulk') {
        if (empty($sourceKlas) || $sourceKlas === '-') {
            echo json_encode(['status' => 'ERROR', 'message' => 'Klasifikasi asal wajib dipilih.']);
            exit;
        }
        if ($sourceKlas === $targetKlas) {
            echo json_encode(['status' => 'ERROR', 'message' => 'Klasifikasi asal dan tujuan tidak boleh sama.']);
            exit;
        }

        $escSourceKlas = $koneksi->real_escape_string($sourceKlas);
        $whereSrc = ($sourceKlas === '(Kosong)')
            ? "(KLAS IS NULL OR TRIM(KLAS) = '' OR TRIM(KLAS) = '-') $cmpFilterMat"
            : "KLAS = '$escSourceKlas' $cmpFilterMat";

        $snapRows = [];
        $qSnap = $koneksi->query("SELECT cmp_id, KODE_BARANG, URAIAN, KLAS FROM bc_material WHERE $whereSrc");
        if ($qSnap) {
            while ($sr = $qSnap->fetch_assoc()) $snapRows[] = $sr;
        }

        // 1. Update bc_material + simpan Old_Klas
        $koneksi->query("UPDATE bc_material SET Old_Klas = IF(KLAS != '$escTargetKlas' AND (Old_Klas IS NULL OR Old_Klas = ''), KLAS, Old_Klas), KLAS = '$escTargetKlas', TGL_UPDATE = NOW(), USER_ID = '$escUser' WHERE $whereSrc");
        $cntMat = max(0, (int)$koneksi->affected_rows);

        // 2. Sinkronkan & catat Log
        foreach ($snapRows as $sr) {
            $oldK = trim((string)($sr['KLAS'] ?? ''));
            $tRows = 1;
            $tTbls = ['bc_material(1)'];
            if ($sync1ab2) {
                [$syncCnt, $syncTbls] = syncKlasToRelatedTables($koneksi, $sr['KODE_BARANG'], $sr['cmp_id'], $targetKlas);
                $cnt1ab2 += $syncCnt;
                $tRows += $syncCnt;
                $tTbls = array_merge($tTbls, $syncTbls);
            }
            logKlasChange($koneksi, $sr['cmp_id'], $sr['KODE_BARANG'], $sr['URAIAN'] ?? '', $oldK !== '' ? $oldK : '(Kosong)', $targetKlas, $tTbls, $tRows, 'manual_bulk', "Pindah Massal dari '$sourceKlas'");
        }

        echo json_encode([
            'status' => 'OK',
            'count_material' => $cntMat,
            'count_1ab2' => $cnt1ab2,
            'message' => "Berhasil memindahkan massal $cntMat item dari '$sourceKlas' ke '$targetKlas'" . ($sync1ab2 ? " dan menyinkronkan $cnt1ab2 baris data di IT Inventory!" : "!") . " (Semua perubahan tercatat di Log)"
        ]);
        exit;
    } else {
        echo json_encode(['status' => 'ERROR', 'message' => 'Mode pindah tidak valid.']);
        exit;
    }
}

// 7b. AJAX: SET DEPARTEMEN / LOKASI MASSAL (PER CENTANG / KLIK KANAN, SINKRON SEMUA PLANT)
if ($action === 'set_dept') {
    header('Content-Type: application/json; charset=utf-8');

    $targetDept = trim((string)($_POST['target_dept'] ?? ''));
    if ($targetDept === '-') $targetDept = '';
    $itemsJson  = $_POST['items'] ?? '[]';
    $items      = json_decode($itemsJson, true);
    $adminUser  = $_SESSION['username'] ?? ($_SESSION['user_id'] ?? 'ADMIN');
    $escUser    = $koneksi->real_escape_string($adminUser);

    $uniqueCodes = extractUniqueItemCodesFromPayload($koneksi, $items);
    if (empty($uniqueCodes)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Daftar item yang dipilih tidak valid atau kosong.']);
        exit;
    }

    // Terapkan ke SELURUH PLANT untuk Kode Barang yang sama agar lintas plant tetap identik
    $condMat = "KODE_BARANG IN (" . implode(',', array_values($uniqueCodes)) . ")";
    $escDept = $koneksi->real_escape_string($targetDept);
    $ok = $koneksi->query("UPDATE bc_material SET LOKASI = '$escDept', TGL_UPDATE = NOW(), USER_ID = '$escUser' WHERE $condMat");
    if (!$ok) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal memperbarui departemen: ' . $koneksi->error]);
        exit;
    }

    $cntMat = max(0, (int)$koneksi->affected_rows);
    $codeCnt = count($uniqueCodes);
    $deptLabel = $targetDept !== '' ? $targetDept : '(Dikosongkan / Belum Ber-Dept)';
    echo json_encode([
        'status'        => 'OK',
        'updated_count' => $cntMat,
        'selected_count'=> $codeCnt,
        'target_dept'   => $targetDept,
        'message'       => "Berhasil mengatur Departemen menjadi '$deptLabel' untuk $codeCnt kode barang ($cntMat baris lintas semua Plant)."
    ]);
    exit;
}

// 8. AJAX: SINKRONKAN SEMUA KLAS DARI bc_material KE bc_1ab2
if ($action === 'sync_all_klas_to_1ab2') {
    header('Content-Type: application/json; charset=utf-8');
    $cmpFilterMat  = !empty($sessionCmpId) ? "AND (m.cmp_id = '$escSessionCmp' OR m.cmp_id = '')" : "";
    $cmpFilter1ab2 = !empty($sessionCmpId) ? "AND (t.cmp_id = '$escSessionCmp' OR t.cmp_id = '')" : "";

    $sqlSync = "UPDATE bc_1ab2 t
                JOIN bc_material m ON t.KODE_BARANG = m.KODE_BARANG AND (t.cmp_id = m.cmp_id OR t.cmp_id = '' OR m.cmp_id = '')
                SET t.KLAS = m.KLAS
                WHERE 1=1 $cmpFilterMat $cmpFilter1ab2
                  AND (t.KLAS != m.KLAS OR t.KLAS IS NULL OR TRIM(t.KLAS) = '' OR TRIM(t.KLAS) = '-')";
    $ok = $koneksi->query($sqlSync);
    if ($ok) {
        $updatedCount = max(0, (int)$koneksi->affected_rows);
        echo json_encode([
            'status' => 'OK',
            'updated_count' => $updatedCount,
            'message' => "Sinkronisasi selesai! Sebanyak $updatedCount baris data transaksi di IT Inventory telah diselaraskan dengan Klasifikasi Master Barang."
        ]);
    } else {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal melakukan sinkronisasi: ' . $koneksi->error]);
    }
    exit;
}

// 9. AJAX: AMBIL RINGKASAN KLASIFIKASI DARI bc_material
if ($action === 'get_klas_summary') {
    header('Content-Type: application/json; charset=utf-8');
    $cmpFilterMat = !empty($sessionCmpId) ? "WHERE (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";
    $q = $koneksi->query("SELECT IFNULL(NULLIF(TRIM(KLAS), ''), '(Kosong)') AS klas_name, COUNT(1) AS cnt 
                          FROM bc_material $cmpFilterMat 
                          GROUP BY KLAS ORDER BY cnt DESC, KLAS ASC");
    $summary = [];
    if ($q) {
        while ($r = $q->fetch_assoc()) {
            $summary[] = $r;
        }
    }
    echo json_encode(['status' => 'OK', 'data' => $summary]);
    exit;
}

// 9b. AJAX: AUTO-KLASIFIKASI CERDAS BERDASARKAN DOKUMEN PABEAN (STAGING & IT INVENTORY)
if ($action === 'auto_classify') {
    header('Content-Type: application/json; charset=utf-8');
    ensureKlasAuditSchema($koneksi);
    $cmpFilterMat       = !empty($sessionCmpId) ? "AND (m.cmp_id = '$escSessionCmp' OR m.cmp_id = '')" : "";
    $cmpFilter1ab2      = !empty($sessionCmpId) ? "AND (t.cmp_id = '$escSessionCmp' OR t.cmp_id = '')" : "";
    $sqlMat = "SELECT m.cmp_id, m.KODE_BARANG, m.URAIAN, MAX(m.POS_TARIF) AS POS_TARIF, m.KLAS,
                      SUM(CASE WHEN h.kode_dokumen IN ('25', '261', '27', '30', '41', '33', '331', '613', '631', '27OUT') THEN 1 ELSE 0 END) AS cnt_outbound,
                      SUM(CASE WHEN h.kode_dokumen IN ('20', '23', '40', '16', '262', '28', '611', '27IN') THEN 1 ELSE 0 END) AS cnt_inbound,
                      GROUP_CONCAT(DISTINCT h.kode_dokumen) as doc_types
               FROM bc_material m
               LEFT JOIN bc_ceisa_barang b ON (m.KODE_BARANG = b.kode_barang AND (b.cmp_id = m.cmp_id OR b.cmp_id = '' OR b.cmp_id IS NULL))
               LEFT JOIN bc_ceisa_header h ON (b.nomor_aju = h.nomor_aju AND (h.cmp_id = m.cmp_id OR h.cmp_id = '' OR h.cmp_id IS NULL))
               WHERE 1=1 $cmpFilterMat
               GROUP BY m.cmp_id, m.KODE_BARANG, m.URAIAN, m.KLAS";
    $qMat = $koneksi->query($sqlMat);

    $updatedFg = 0;
    $updatedRm = 0;
    $updatedOthers = 0;
    $syncedRows = 0;

    if ($qMat) {
        while ($r = $qMat->fetch_assoc()) {
            $kode        = $r['KODE_BARANG'];
            $cmpRow      = $r['cmp_id'] ?? '';
            $uraian      = $r['URAIAN'] ?? '';
            $currentKlas = $r['KLAS'] ?? '';
            $out         = (int)$r['cnt_outbound'];
            $in          = (int)$r['cnt_inbound'];
            $uUpper      = strtoupper($uraian);

            $targetKlas = null;
            $posTarif   = preg_replace('/[^0-9]/', '', (string)($r['POS_TARIF'] ?? ''));
            if (preg_match('/(WASTE|AFVAL|SCRAP|SISA)/i', $uUpper)) {
                $targetKlas = 'Wastes';
            } elseif (preg_match('/(MOLD|MOULD|CETAKAN)/i', $uUpper)) {
                $targetKlas = 'Mold';
            } elseif (preg_match('/(MESIN|MACHINE)/i', $uUpper)) {
                $targetKlas = 'Machine';
            } elseif (preg_match('/(SAMPLE|CONTOH)/i', $uUpper)) {
                $targetKlas = 'Product Sample';
            } elseif (strpos($posTarif, '8712') === 0 || ($out > 0 && $out >= $in)) {
                $targetKlas = 'Finished Goods';
            } elseif ($in > 0) {
                $targetKlas = 'Raw Materials';
            }
            if ($targetKlas && $targetKlas !== $currentKlas) {
                $escKode = $koneksi->real_escape_string($kode);
                $escCmpR = $koneksi->real_escape_string($cmpRow);
                $escTgt  = $koneksi->real_escape_string($targetKlas);
                $koneksi->query("UPDATE bc_material SET Old_Klas = IF(KLAS != '$escTgt' AND (Old_Klas IS NULL OR Old_Klas = ''), KLAS, Old_Klas), KLAS = '$escTgt', TGL_UPDATE = NOW() WHERE KODE_BARANG = '$escKode' AND cmp_id = '$escCmpR'");
                [$sCnt, $sTbls] = syncKlasToRelatedTables($koneksi, $kode, $cmpRow, $targetKlas);
                $syncedRows += $sCnt;
                logKlasChange($koneksi, $cmpRow, $kode, $uraian, $currentKlas, $targetKlas, array_merge(['bc_material(1)'], $sTbls), 1 + $sCnt, 'auto_bc_doc', 'Auto-Klasifikasi Dokumen BC (' . ($r['doc_types'] ?: 'keyword') . ')');
                if ($targetKlas === 'Finished Goods') $updatedFg++;
                elseif ($targetKlas === 'Raw Materials') $updatedRm++;
                else $updatedOthers++;
            }
        }
    }

    $msg = "Auto-Klasifikasi selesai! Berhasil memperbarui $updatedFg item Finished Goods, $updatedRm item Raw Materials" . ($updatedOthers > 0 ? ", $updatedOthers klasifikasi lainnya" : "") . ", serta menyinkronkan $syncedRows baris mutasi di IT Inventory. (Seluruh perubahan dicatat di Log)";
    echo json_encode([
        'status'         => 'OK',
        'updated_fg'     => $updatedFg,
        'updated_rm'     => $updatedRm,
        'updated_others' => $updatedOthers,
        'synced_1ab2'    => $syncedRows,
        'message'        => $msg
    ]);
    exit;
}

// 9c. AJAX: PREVIEW AUTO-KLASIFIKASI BERDASARKAN HS CODE (POS_TARIF) & SATUAN (KODE_SATUAN)
if ($action === 'auto_classify_hs_preview') {
    header('Content-Type: application/json; charset=utf-8');
    ensureKlasAuditSchema($koneksi);

    $plantParam = trim($_REQUEST['plant'] ?? 'ALL');
    $whereCmp = "";
    if (!empty($plantParam) && $plantParam !== 'ALL') {
        $escP = $koneksi->real_escape_string($plantParam);
        $whereCmp = "WHERE m.cmp_id = '$escP'";
    } elseif (!$isAdmin && !empty($sessionCmpId)) {
        $whereCmp = "WHERE (m.cmp_id = '$escSessionCmp' OR m.cmp_id = '')";
    }

    // Hitung jumlah transaksi di bc_1ab2 per (cmp_id, KODE_BARANG) untuk preview dampak mutasi
    $txCounts = [];
    $qTx = $koneksi->query("SELECT cmp_id, KODE_BARANG, COUNT(1) AS cnt FROM bc_1ab2 GROUP BY cmp_id, KODE_BARANG");
    if ($qTx) {
        while ($tr = $qTx->fetch_assoc()) {
            $txCounts[$tr['cmp_id'] . '||' . $tr['KODE_BARANG']] = (int)$tr['cnt'];
        }
    }

    $q = $koneksi->query("SELECT m.cmp_id, m.KODE_BARANG, m.URAIAN, m.POS_TARIF, m.KODE_SATUAN, m.KLAS FROM bc_material m $whereCmp ORDER BY m.cmp_id, m.KODE_BARANG");
    $candidates = [];
    $transitions = [];
    $totalScanned = 0;
    $highCount = 0;
    $medCount = 0;

    if ($q) {
        while ($r = $q->fetch_assoc()) {
            $totalScanned++;
            [$target, $reason, $conf] = detectKlasByHsAndUnit($r);
            $cur = trim((string)($r['KLAS'] ?? ''));
            if ($target && $target !== $cur) {
                $txCnt = $txCounts[($r['cmp_id'] ?? '') . '||' . $r['KODE_BARANG']] ?? 0;
                if ($conf === 'HIGH') $highCount++; else $medCount++;
                $trKey = ($cur !== '' ? $cur : '(Kosong)') . ' -> ' . $target;
                $transitions[$trKey] = ($transitions[$trKey] ?? 0) + 1;

                $candidates[] = [
                    'cmp_id'      => $r['cmp_id'] ?? '',
                    'KODE_BARANG' => $r['KODE_BARANG'],
                    'URAIAN'      => $r['URAIAN'] ?? '',
                    'POS_TARIF'   => $r['POS_TARIF'] ?? '',
                    'KODE_SATUAN' => $r['KODE_SATUAN'] ?? '',
                    'old_klas'    => $cur !== '' ? $cur : '(Kosong)',
                    'new_klas'    => $target,
                    'reason'      => $reason,
                    'confidence'  => $conf,
                    'tx_1ab2'     => $txCnt
                ];
            }
        }
    }
    arsort($transitions);

    echo json_encode([
        'status'      => 'OK',
        'candidates'  => $candidates,
        'transitions' => $transitions,
        'stats'       => [
            'total_scanned'    => $totalScanned,
            'total_candidates' => count($candidates),
            'high_conf'        => $highCount,
            'medium_conf'      => $medCount
        ]
    ]);
    exit;
}

// 9d. AJAX: EKSEKUSI AUTO-KLASIFIKASI HS CODE & SATUAN + SIMPAN KE LOG (bc_klas_log)
if ($action === 'auto_classify_hs_apply') {
    header('Content-Type: application/json; charset=utf-8');
    ensureKlasAuditSchema($koneksi);

    $itemsJson = $_POST['items'] ?? '[]';
    $items     = json_decode($itemsJson, true);
    $syncTx    = (trim($_POST['sync_tx'] ?? '1') === '1');
    $adminUser = $_SESSION['username'] ?? ($_SESSION['user_id'] ?? 'ADMIN');
    $escUser   = $koneksi->real_escape_string($adminUser);

    if (!is_array($items) || empty($items)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Tidak ada item yang dipilih untuk diperbaiki.']);
        exit;
    }

    $updatedCount = 0;
    $syncedRows   = 0;
    $breakdown    = [];

    $koneksi->begin_transaction();
    try {
        foreach ($items as $it) {
            $cmpId   = trim((string)($it['cmp_id'] ?? ''));
            $kode    = trim((string)($it['kode_barang'] ?? ($it['KODE_BARANG'] ?? '')));
            $newKlas = trim((string)($it['new_klas'] ?? ''));
            $reason  = trim((string)($it['reason'] ?? 'Auto-KLAS HS Code & Satuan'));
            if ($kode === '' || $newKlas === '') continue;

            $escKode = $koneksi->real_escape_string($kode);
            $escCmp  = $koneksi->real_escape_string($cmpId);
            $cmpWhere = $cmpId !== '' ? "AND cmp_id = '$escCmp'" : "";

            $qCur = $koneksi->query("SELECT cmp_id, KODE_BARANG, URAIAN, POS_TARIF, KODE_SATUAN, KLAS FROM bc_material WHERE KODE_BARANG = '$escKode' $cmpWhere LIMIT 1");
            $curRow = $qCur ? $qCur->fetch_assoc() : null;
            if (!$curRow) continue;

            $oldKlas = trim((string)($curRow['KLAS'] ?? ''));
            if ($oldKlas === $newKlas) continue;

            $escNew = $koneksi->real_escape_string($newKlas);
            $koneksi->query("UPDATE bc_material SET Old_Klas = IF(KLAS != '$escNew' AND (Old_Klas IS NULL OR Old_Klas = ''), KLAS, Old_Klas), KLAS = '$escNew', TGL_UPDATE = NOW(), USER_ID = '$escUser' WHERE KODE_BARANG = '$escKode' $cmpWhere");
            if ($koneksi->affected_rows > 0) {
                $updatedCount++;
                $breakdown[$newKlas] = ($breakdown[$newKlas] ?? 0) + 1;

                $tRows = 1;
                $tTbls = ['bc_material(1)'];
                if ($syncTx) {
                    [$sCnt, $sTbls] = syncKlasToRelatedTables($koneksi, $kode, $curRow['cmp_id'] ?? $cmpId, $newKlas);
                    $syncedRows += $sCnt;
                    $tRows += $sCnt;
                    $tTbls = array_merge($tTbls, $sTbls);
                }

                $hsInfo  = trim((string)($curRow['POS_TARIF'] ?? ''));
                $satInfo = trim((string)($curRow['KODE_SATUAN'] ?? ''));
                $fullReason = $reason . ($hsInfo ? " | HS:$hsInfo" : '') . ($satInfo ? " | SAT:$satInfo" : '');

                logKlasChange(
                    $koneksi,
                    $curRow['cmp_id'] ?? $cmpId,
                    $kode,
                    $curRow['URAIAN'] ?? '',
                    $oldKlas !== '' ? $oldKlas : '(Kosong)',
                    $newKlas,
                    $tTbls,
                    $tRows,
                    'auto_hs_satuan',
                    $fullReason
                );
            }
        }
        $koneksi->commit();
    } catch (Throwable $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal menyimpan perubahan: ' . $e->getMessage()]);
        exit;
    }

    arsort($breakdown);
    $bParts = [];
    foreach ($breakdown as $k => $v) $bParts[] = "$k: <b>$v</b>";
    $msg = "Auto-KLAS berdasarkan HS Code & Satuan selesai! Sebanyak <b>$updatedCount</b> item berhasil diperbaiki & dicatat ke Log" . (!empty($bParts) ? " (" . implode(', ', $bParts) . ")" : "") . ($syncTx ? ", serta menyinkronkan <b>$syncedRows</b> baris transaksi IT Inventory." : ".");
    echo json_encode([
        'status'        => 'OK',
        'updated_count' => $updatedCount,
        'synced_rows'   => $syncedRows,
        'breakdown'     => $breakdown,
        'message'       => $msg
    ]);
    exit;
}

// 9e. AJAX: AMBIL RIWAYAT LOG PERUBAHAN KLAS (bc_klas_log)
if ($action === 'get_klas_log') {
    header('Content-Type: application/json; charset=utf-8');
    ensureKlasAuditSchema($koneksi);

    $plantParam = trim($_REQUEST['plant'] ?? 'ALL');
    $search     = trim($_REQUEST['search'] ?? '');
    $limit      = max(50, min(2000, (int)($_REQUEST['limit'] ?? 500)));

    $where = ["1=1"];
    if (!empty($plantParam) && $plantParam !== 'ALL') {
        $where[] = "cmp_id = '" . $koneksi->real_escape_string($plantParam) . "'";
    } elseif (!$isAdmin && !empty($sessionCmpId)) {
        $where[] = "(cmp_id = '$escSessionCmp' OR cmp_id = 'SYSTEM')";
    }
    if ($search !== '') {
        $escS = $koneksi->real_escape_string($search);
        $where[] = "(kode_barang LIKE '%$escS%' OR uraian LIKE '%$escS%' OR klas_lama LIKE '%$escS%' OR klas_baru LIKE '%$escS%' OR IFNULL(reason, '') LIKE '%$escS%' OR changed_by LIKE '%$escS%')";
    }

    $whereSql = implode(' AND ', $where);
    $q = $koneksi->query("SELECT id, cmp_id, kode_barang, uraian, klas_lama, klas_baru, reason, affected_tables, total_affected_rows, scope, changed_by, user_ip, created_at FROM bc_klas_log WHERE $whereSql ORDER BY id DESC LIMIT $limit");
    $rows = [];
    if ($q) {
        while ($r = $q->fetch_assoc()) $rows[] = $r;
    }

    $qCnt = $koneksi->query("SELECT COUNT(1) AS cnt FROM bc_klas_log WHERE $whereSql");
    $total = $qCnt ? (int)$qCnt->fetch_assoc()['cnt'] : count($rows);

    echo json_encode(['status' => 'OK', 'data' => $rows, 'total' => $total]);
    exit;
}

// 9f. AJAX: AUTO-BALANCE STOK ANTI-MINUS PER TANGGAL & REKONSILIASI SO (bc_issue_hdr/dtl & bc_so0)
if ($action === 'auto_balance_stock') {
    header('Content-Type: application/json; charset=utf-8');
    require_once __DIR__ . '/includes/auto_balance_helper.php';

    $dryRun    = (trim($_REQUEST['dry_run'] ?? '1') === '1');
    $plantReq  = trim($_REQUEST['plant'] ?? 'ALL');
    $adminUser = $_SESSION['username'] ?? ($_SESSION['user_id'] ?? 'ADMIN');

    if (!empty($plantReq) && $plantReq !== 'ALL' && $plantReq !== 'SEMUA') {
        $plants = [$plantReq];
    } elseif (!$isAdmin && !empty($sessionCmpId)) {
        $plants = [$sessionCmpId];
    } else {
        $plants = ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'];
    }

    try {
        $report = runChronologicalAutoBalance($koneksi, $plants, $dryRun, $adminUser);
        $totHdr = 0; $totDtl = 0; $totSo0 = 0;
        foreach ($report as $p => $r) {
            $totHdr += (int)($r['hdr_inserted'] ?? 0);
            $totDtl += (int)($r['dtl_inserted'] ?? 0);
            $totSo0 += (int)($r['so0_fixed'] ?? 0);
        }
        $msg = $dryRun
            ? 'Simulasi selesai.'
            : "Auto-Balance selesai! Sebanyak <b>$totHdr</b> header &amp; <b>$totDtl</b> detail penyeimbang disimpan ke <code>bc_issue_hdr/dtl</code>, serta <b>$totSo0</b> baris <code>bc_so0</code> diselaraskan (<code>bc_1ab2</code> tidak diubah).";
        echo json_encode(['status' => 'OK', 'report' => $report, 'message' => $msg]);
    } catch (\Throwable $e) {
        echo json_encode(['status' => 'ERROR', 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'get_merge_materials') {
    header('Content-Type: application/json; charset=utf-8');
    $cmpFilter = !empty($sessionCmpId) ? "WHERE (m.cmp_id = '$escSessionCmp' OR m.cmp_id = '')" : "";
    $sql = "SELECT m.KODE_BARANG, m.URAIAN, m.POS_TARIF, m.KODE_SATUAN, m.KLAS,
                   COALESCE(t.jml_transaksi, 0) AS jml_transaksi
            FROM bc_material m
            LEFT JOIN (
                SELECT KODE_BARANG, COUNT(1) AS jml_transaksi 
                FROM bc_1ab2 
                " . (!empty($sessionCmpId) ? "WHERE (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "") . "
                GROUP BY KODE_BARANG
            ) t ON m.KODE_BARANG = t.KODE_BARANG
            $cmpFilter
            ORDER BY m.URAIAN ASC, m.POS_TARIF ASC, m.KODE_SATUAN ASC, m.KODE_BARANG ASC";
    $res = $koneksi->query($sql);
    $items = [];
    $uraianCounts = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $normUraian = strtoupper(trim($r['URAIAN'] ?? ''));
            $uraianCounts[$normUraian] = ($uraianCounts[$normUraian] ?? 0) + 1;
            $items[] = [
                'kode_barang'   => $r['KODE_BARANG'],
                'uraian'        => $r['URAIAN'],
                'pos_tarif'     => $r['POS_TARIF'] ?: '-',
                'kode_satuan'   => strtoupper(trim($r['KODE_SATUAN'] ?: 'PCE')),
                'klas'          => $r['KLAS'] ?: '-',
                'jml_transaksi' => (int)$r['jml_transaksi'],
            ];
        }
    }
    // Tandai item yang memiliki nama/uraian duplikat (count > 1)
    foreach ($items as &$it) {
        $normU = strtoupper(trim($it['uraian'] ?? ''));
        $it['has_dup_name'] = ($uraianCounts[$normU] ?? 0) > 1;
    }
    unset($it);

    echo json_encode([
        'status' => 'OK',
        'total'  => count($items),
        'data'   => $items
    ]);
    exit;
}

// 11. AJAX: PREVIEW DAMPAK MERGE KODE BARANG
if ($action === 'preview_merge') {
    header('Content-Type: application/json; charset=utf-8');
    $targetCode   = trim($_REQUEST['target_code'] ?? '');
    $oldCodesJson = $_REQUEST['old_codes'] ?? '[]';
    $oldCodes     = json_decode($oldCodesJson, true);
    if (!is_array($oldCodes)) $oldCodes = [];

    $cleanOldCodes = [];
    foreach ($oldCodes as $c) {
        $trimmed = trim((string)$c);
        if (!empty($trimmed) && strcasecmp($trimmed, $targetCode) !== 0) {
            $cleanOldCodes[] = $trimmed;
        }
    }
    $cleanOldCodes = array_values(array_unique($cleanOldCodes));

    $cmpFilterMat   = !empty($sessionCmpId) ? "AND (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";
    $cmpFilter1ab2  = !empty($sessionCmpId) ? "AND (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";
    $cmpFilterTrace = !empty($sessionCmpId) ? "AND (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";
    $cmpFilterSo    = !empty($sessionCmpId) ? "AND (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";

    $escTarget    = $koneksi->real_escape_string($targetCode);
    $targetExists = false;
    $targetUraian = '';
    if (!empty($targetCode)) {
        $chkTarget = $koneksi->query("SELECT URAIAN FROM bc_material WHERE KODE_BARANG = '$escTarget' $cmpFilterMat LIMIT 1");
        if ($chkTarget && $rT = $chkTarget->fetch_assoc()) {
            $targetExists = true;
            $targetUraian = $rT['URAIAN'] ?? '';
        }
    }

    if (empty($cleanOldCodes)) {
        echo json_encode([
            'status'        => 'OK',
            'target_code'   => $targetCode,
            'target_exists' => $targetExists,
            'target_uraian' => $targetUraian,
            'old_codes'     => [],
            'counts'        => [
                '1ab2'        => 0,
                'tracebb'     => 0,
                'issue_dtl'   => 0,
                '1ab2_revisi' => 0,
                'so'          => 0,
                'material'    => 0
            ]
        ]);
        exit;
    }

    $escOldList = array_map(function($c) use ($koneksi) {
        return "'" . $koneksi->real_escape_string($c) . "'";
    }, $cleanOldCodes);
    $inOldList = implode(',', $escOldList);

    $cnt1ab2    = $koneksi->query("SELECT COUNT(1) FROM bc_1ab2 WHERE KODE_BARANG IN ($inOldList) $cmpFilter1ab2")->fetch_row()[0] ?? 0;
    $cntTrace   = $koneksi->query("SELECT COUNT(1) FROM bc_ceisa_tracebb WHERE kode_brg IN ($inOldList) $cmpFilterTrace")->fetch_row()[0] ?? 0;
    $cntIssue   = $koneksi->query("SELECT COUNT(1) FROM bc_issue_dtl WHERE kode_barang IN ($inOldList)")->fetch_row()[0] ?? 0;
    $cnt1ab2Rev = $koneksi->query("SELECT COUNT(1) FROM bc_1ab2_revisi WHERE KODE_BARANG IN ($inOldList) $cmpFilter1ab2")->fetch_row()[0] ?? 0;
    $cntSo      = $koneksi->query("SELECT COUNT(1) FROM bc_so WHERE kode_barang IN ($inOldList) $cmpFilterSo")->fetch_row()[0] ?? 0;
    $cntSo0     = $koneksi->query("SELECT COUNT(1) FROM bc_so0 WHERE kode_barang IN ($inOldList) $cmpFilterSo")->fetch_row()[0] ?? 0;
    $cntMat     = $koneksi->query("SELECT COUNT(1) FROM bc_material WHERE KODE_BARANG IN ($inOldList) $cmpFilterMat")->fetch_row()[0] ?? 0;

    echo json_encode([
        'status'        => 'OK',
        'target_code'   => $targetCode,
        'target_exists' => $targetExists,
        'target_uraian' => $targetUraian,
        'old_codes'     => $cleanOldCodes,
        'counts'        => [
            '1ab2'        => (int)$cnt1ab2,
            'tracebb'     => (int)$cntTrace,
            'issue_dtl'   => (int)$cntIssue,
            '1ab2_revisi' => (int)$cnt1ab2Rev,
            'so'          => (int)($cntSo + $cntSo0),
            'material'    => (int)$cntMat
        ]
    ]);
    exit;
}

// 11. AJAX: EKSEKUSI FIX/MERGE KODE DOBEL BARANG
if ($action === 'merge_kode') {
    header('Content-Type: application/json; charset=utf-8');

    $targetCode   = trim($_POST['target_code'] ?? '');
    $oldCodesJson = $_POST['old_codes'] ?? '[]';
    $oldCodes     = json_decode($oldCodesJson, true);
    if (!is_array($oldCodes)) $oldCodes = [];

    // Filter kode lama agar tidak menyertakan kode target
    $cleanOldCodes = [];
    foreach ($oldCodes as $c) {
        $trimmed = trim((string)$c);
        if (!empty($trimmed) && strcasecmp($trimmed, $targetCode) !== 0) {
            $cleanOldCodes[] = $trimmed;
        }
    }
    $cleanOldCodes = array_values(array_unique($cleanOldCodes));

    if (empty($targetCode)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Kode target (kode utama baru) wajib ditentukan.']);
        exit;
    }
    if (empty($cleanOldCodes)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Silakan tentukan minimal 1 kode lama yang akan digabungkan ke kode target.']);
        exit;
    }

    // VALIDASI WAJIB: Satuan berbeda WAJIB menggunakan kode barang berbeda!
    $cmpFilterMat = !empty($sessionCmpId) ? "AND (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";
    $allMergeCodes = array_merge([$targetCode], $cleanOldCodes);
    $allEscList = array_map(function($c) use ($koneksi) { return "'" . $koneksi->real_escape_string($c) . "'"; }, $allMergeCodes);
    $qSatCheck = $koneksi->query("SELECT KODE_BARANG, KODE_SATUAN FROM bc_material WHERE KODE_BARANG IN (" . implode(',', $allEscList) . ") $cmpFilterMat");
    $distinctUnits = [];
    if ($qSatCheck) {
        while ($rS = $qSatCheck->fetch_assoc()) {
            $u = strtoupper(trim($rS['KODE_SATUAN'] ?? ''));
            if ($u !== '') $distinctUnits[$u] = true;
        }
    }
    if (count($distinctUnits) > 1) {
        $unitNames = implode(', ', array_keys($distinctUnits));
        echo json_encode([
            'status' => 'ERROR',
            'message' => "Dilarang Merge: Item yang dipilih memiliki satuan berbeda ($unitNames). Berdasarkan regulasi kepabeanan CEISA 4.0 dan IT Inventory, satuan berbeda WAJIB menggunakan kode barang berbeda!"
        ]);
        exit;
    }

    $escTarget = $koneksi->real_escape_string($targetCode);
    $escOldList = array_map(function($c) use ($koneksi) {
        return "'" . $koneksi->real_escape_string($c) . "'";
    }, $cleanOldCodes);
    $inOldList = implode(',', $escOldList);

    $cmpFilterMat   = !empty($sessionCmpId) ? "AND (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";
    $cmpFilter1ab2  = !empty($sessionCmpId) ? "AND (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";
    $cmpFilterTrace = !empty($sessionCmpId) ? "AND (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";
    $cmpFilterSo    = !empty($sessionCmpId) ? "AND (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";

    $sync1ab2    = (trim($_POST['sync_1ab2'] ?? '1') === '1');
    $syncTrace   = (trim($_POST['sync_trace'] ?? '1') === '1');
    $syncIssue   = (trim($_POST['sync_issue'] ?? '1') === '1');
    $syncSo      = (trim($_POST['sync_so'] ?? '1') === '1');
    $cleanMaster = (trim($_POST['clean_master'] ?? '1') === '1');

    $koneksi->begin_transaction();
    try {
        $cnt1ab2     = 0;
        $cntTrace    = 0;
        $cntIssue    = 0;
        $cnt1ab2Rev  = 0;
        $cntSo       = 0;
        $cntSo0      = 0;
        $cntMatClean = 0;

        // 1. UPDATE bc_1ab2
        if ($sync1ab2) {
            $koneksi->query("UPDATE bc_1ab2 SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($inOldList) $cmpFilter1ab2");
            $cnt1ab2 = max(0, (int)$koneksi->affected_rows);
        }

        // 2. UPDATE bc_ceisa_tracebb
        if ($syncTrace) {
            $koneksi->query("UPDATE bc_ceisa_tracebb SET kode_brg = '$escTarget' WHERE kode_brg IN ($inOldList) $cmpFilterTrace");
            $cntTrace = max(0, (int)$koneksi->affected_rows);
        }

        // 3. UPDATE bc_issue_dtl
        if ($syncIssue) {
            $koneksi->query("UPDATE bc_issue_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($inOldList)");
            $cntIssue = max(0, (int)$koneksi->affected_rows);
        }

        // 4. UPDATE bc_1ab2_revisi, bc_so, bc_so0
        if ($syncSo) {
            $koneksi->query("UPDATE bc_1ab2_revisi SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($inOldList) $cmpFilter1ab2");
            $cnt1ab2Rev = max(0, (int)$koneksi->affected_rows);

            $koneksi->query("UPDATE bc_so SET kode_barang = '$escTarget' WHERE kode_barang IN ($inOldList) $cmpFilterSo");
            $cntSo = max(0, (int)$koneksi->affected_rows);

            $koneksi->query("UPDATE bc_so0 SET kode_barang = '$escTarget' WHERE kode_barang IN ($inOldList) $cmpFilterSo");
            $cntSo0 = max(0, (int)$koneksi->affected_rows);
        }

        // 5. UPDATE / BERSIHKAN MASTER DATA BARANG (bc_material)
        if ($cleanMaster) {
            $chkTarget = $koneksi->query("SELECT 1 FROM bc_material WHERE KODE_BARANG = '$escTarget' $cmpFilterMat LIMIT 1");
            $targetExists = ($chkTarget && $chkTarget->num_rows > 0);

            if ($targetExists) {
                // Target sudah ada, hapus kode lama dari master sehingga tidak dobel
                $koneksi->query("DELETE FROM bc_material WHERE KODE_BARANG IN ($inOldList) $cmpFilterMat");
                $cntMatClean = max(0, (int)$koneksi->affected_rows);
            } else {
                // Target belum ada di master: jadikan kode lama pertama sebagai target
                $escFirstOld = $koneksi->real_escape_string($cleanOldCodes[0]);
                $koneksi->query("UPDATE bc_material SET KODE_BARANG = '$escTarget', TGL_UPDATE = NOW() WHERE KODE_BARANG = '$escFirstOld' $cmpFilterMat LIMIT 1");
                $cntMatClean = 1;

                // Jika ada lebih dari satu kode lama, hapus sisanya
                if (count($cleanOldCodes) > 1) {
                    $otherOlds = array_slice($cleanOldCodes, 1);
                    $escOthers = array_map(function($c) use ($koneksi) { return "'" . $koneksi->real_escape_string($c) . "'"; }, $otherOlds);
                    $inOthers  = implode(',', $escOthers);
                    $koneksi->query("DELETE FROM bc_material WHERE KODE_BARANG IN ($inOthers) $cmpFilterMat");
                    $cntMatClean += max(0, (int)$koneksi->affected_rows);
                }
            }
        }

        $koneksi->commit();

        $msgParts = [];
        $msgParts[] = "Berhasil menggabungkan " . count($cleanOldCodes) . " kode barang lama ke '$targetCode':";
        if ($sync1ab2)    $msgParts[] = "• $cnt1ab2 baris data di IT Inventory diperbarui.";
        if ($syncTrace)   $msgParts[] = "• $cntTrace baris data di Traceability Bahan Baku diperbarui.";
        if ($syncIssue)   $msgParts[] = "• $cntIssue baris data di Pengeluaran (Issue) diperbarui.";
        if ($syncSo && ($cntSo + $cntSo0 + $cnt1ab2Rev) > 0) {
            $msgParts[] = "• " . ($cntSo + $cntSo0 + $cnt1ab2Rev) . " baris data di Revisi & Stock Opname diperbarui.";
        }
        if ($cleanMaster) $msgParts[] = "• Master Data Barang diselaraskan ($cntMatClean kode lama dihapus/digabung).";

        echo json_encode([
            'status'      => 'OK',
            'target_code' => $targetCode,
            'old_codes'   => $cleanOldCodes,
            'counts'      => [
                '1ab2'        => $cnt1ab2,
                'tracebb'     => $cntTrace,
                'issue_dtl'   => $cntIssue,
                '1ab2_revisi' => $cnt1ab2Rev,
                'so'          => $cntSo + $cntSo0,
                'mat_clean'   => $cntMatClean
            ],
            'message'     => implode("\n", $msgParts)
        ]);
        exit;
    } catch (\Throwable $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal melakukan merge kode: ' . $e->getMessage()]);
        exit;
    }
}

// 12. AJAX: REPORT DATA DENGAN SATUAN BERBEDA
if ($action === 'get_diff_satuan_report') {
    header('Content-Type: application/json; charset=utf-8');

    $cmpFilterMat   = !empty($sessionCmpId) ? "AND (m.cmp_id = '$escSessionCmp' OR m.cmp_id = '')" : "";
    $cmpFilter1ab2  = !empty($sessionCmpId) ? "AND (t.cmp_id = '$escSessionCmp' OR t.cmp_id = '')" : "";
    $cmpFilterSo    = !empty($sessionCmpId) ? "AND (s.cmp_id = '$escSessionCmp' OR s.cmp_id = '')" : "";

    $report = [];
    $totalTrans1ab2 = 0;
    $distinctItems  = [];

    // 1. Data beda satuan dari bc_1ab2 (IT Inventory)
    $sql1ab2 = "SELECT 
        m.KODE_BARANG, m.URAIAN, m.KLAS, m.KODE_SATUAN AS SAT_MASTER,
        IFNULL(NULLIF(TRIM(t.UNIT), ''), '(Kosong)') AS SAT_TRANSAKSI,
        'IT Inventory' AS MODUL,
        'bc_1ab2' AS TABEL,
        COUNT(1) AS JML_TRANSAKSI
    FROM bc_material m
    JOIN bc_1ab2 t ON m.KODE_BARANG = t.KODE_BARANG AND (m.cmp_id = t.cmp_id OR m.cmp_id = '' OR t.cmp_id = '')
    WHERE (t.UNIT != m.KODE_SATUAN OR t.UNIT IS NULL OR TRIM(t.UNIT) = '' OR TRIM(t.UNIT) = '-')
      AND m.KODE_SATUAN IS NOT NULL AND TRIM(m.KODE_SATUAN) != '' AND TRIM(m.KODE_SATUAN) != '-'
    $cmpFilterMat $cmpFilter1ab2
    GROUP BY m.KODE_BARANG, m.URAIAN, m.KLAS, m.KODE_SATUAN, t.UNIT
    ORDER BY JML_TRANSAKSI DESC, m.KODE_BARANG ASC";

    $q1 = $koneksi->query($sql1ab2);
    if ($q1) {
        while ($r = $q1->fetch_assoc()) {
            $report[] = $r;
            $totalTrans1ab2 += (int)$r['JML_TRANSAKSI'];
            $distinctItems[$r['KODE_BARANG']] = true;
        }
    }

    // 2. Data beda satuan dari bc_issue_dtl (Pengeluaran Barang)
    $sqlIssue = "SELECT 
        m.KODE_BARANG, m.URAIAN, m.KLAS, m.KODE_SATUAN AS SAT_MASTER,
        IFNULL(NULLIF(TRIM(i.sat), ''), '(Kosong)') AS SAT_TRANSAKSI,
        'Pengeluaran' AS MODUL,
        'bc_issue_dtl' AS TABEL,
        COUNT(1) AS JML_TRANSAKSI
    FROM bc_material m
    JOIN bc_issue_dtl i ON m.KODE_BARANG = i.kode_barang
    WHERE (i.sat != m.KODE_SATUAN OR i.sat IS NULL OR TRIM(i.sat) = '' OR TRIM(i.sat) = '-')
      AND m.KODE_SATUAN IS NOT NULL AND TRIM(m.KODE_SATUAN) != '' AND TRIM(m.KODE_SATUAN) != '-'
    $cmpFilterMat
    GROUP BY m.KODE_BARANG, m.URAIAN, m.KLAS, m.KODE_SATUAN, i.sat
    ORDER BY JML_TRANSAKSI DESC, m.KODE_BARANG ASC";

    $totalTransIssue = 0;
    $qIssue = $koneksi->query($sqlIssue);
    if ($qIssue) {
        while ($r = $qIssue->fetch_assoc()) {
            $report[] = $r;
            $totalTransIssue += (int)$r['JML_TRANSAKSI'];
            $distinctItems[$r['KODE_BARANG']] = true;
        }
    }

    // 3. Data beda satuan dari bc_so (Stock Opname)
    $sqlSo = "SELECT 
        m.KODE_BARANG, m.URAIAN, m.KLAS, m.KODE_SATUAN AS SAT_MASTER,
        IFNULL(NULLIF(TRIM(s.unit), ''), '(Kosong)') AS SAT_TRANSAKSI,
        'Stock Opname' AS MODUL,
        'bc_so' AS TABEL,
        COUNT(1) AS JML_TRANSAKSI
    FROM bc_material m
    JOIN bc_so s ON m.KODE_BARANG = s.kode_barang AND (m.cmp_id = s.cmp_id OR m.cmp_id = '' OR s.cmp_id = '')
    WHERE (s.unit != m.KODE_SATUAN OR s.unit IS NULL OR TRIM(s.unit) = '' OR TRIM(s.unit) = '-')
      AND m.KODE_SATUAN IS NOT NULL AND TRIM(m.KODE_SATUAN) != '' AND TRIM(m.KODE_SATUAN) != '-'
    $cmpFilterMat $cmpFilterSo
    GROUP BY m.KODE_BARANG, m.URAIAN, m.KLAS, m.KODE_SATUAN, s.unit
    ORDER BY JML_TRANSAKSI DESC, m.KODE_BARANG ASC";

    $totalTransSo = 0;
    $qSo = $koneksi->query($sqlSo);
    if ($qSo) {
        while ($r = $qSo->fetch_assoc()) {
            $report[] = $r;
            $totalTransSo += (int)$r['JML_TRANSAKSI'];
            $distinctItems[$r['KODE_BARANG']] = true;
        }
    }

    // Validasi keabsahan Satuan terhadap referensi resmi Bea Cukai CEISA 4.0 (bc_ceisa_reff + suplemen standar & PR)
    $validCeisaSatuan = getValidCeisaSatuanCatalog($koneksi);

    $enrichedReport = [];
    $cntNeedUpdateMaster = 0;
    $cntNeedSyncTrans = 0;

    foreach ($report as $r) {
        $satMaster = strtoupper(trim($r['SAT_MASTER'] ?? ''));
        $satTrans  = strtoupper(trim($r['SAT_TRANSAKSI'] ?? ''));

        $masterValid = isset($validCeisaSatuan[$satMaster]);
        $transValid  = isset($validCeisaSatuan[$satTrans]);

        $r['SAT_MASTER_VALID']    = $masterValid;
        $r['SAT_MASTER_TEKS']     = $validCeisaSatuan[$satMaster] ?? '';
        $r['SAT_TRANSAKSI_VALID'] = $transValid;
        $r['SAT_TRANSAKSI_TEKS']  = $validCeisaSatuan[$satTrans] ?? '';

        if ($transValid && !$masterValid) {
            $r['RECOMMENDATION'] = 'UPDATE_MASTER';
            $r['REC_TITLE']      = 'Perbarui Satuan Master ke ' . $satTrans . ' (CEISA Valid)';
            $cntNeedUpdateMaster++;
        } elseif ($masterValid && !$transValid) {
            $r['RECOMMENDATION'] = 'SYNC_TRANSAKSI';
            $r['REC_TITLE']      = 'Selaraskan Transaksi ke ' . $satMaster;
            $cntNeedSyncTrans++;
        } elseif ($masterValid && $transValid) {
            $r['RECOMMENDATION'] = 'MANUAL';
            $r['REC_TITLE']      = 'Kedua Satuan Valid CEISA (Perlu Pilih Arah)';
        } else {
            $r['RECOMMENDATION'] = 'INVALID_BOTH';
            $r['REC_TITLE']      = 'Kedua Satuan Bukan Kode Resmi CEISA';
        }

        $enrichedReport[] = $r;
    }

    echo json_encode([
        'status' => 'OK',
        'data'   => $enrichedReport,
        'kpi'    => [
            'total_items'              => count($distinctItems),
            'total_trans_1ab2'         => $totalTrans1ab2,
            'total_trans_issue'        => $totalTransIssue,
            'total_trans_so'           => $totalTransSo,
            'grand_total_trans'        => $totalTrans1ab2 + $totalTransIssue + $totalTransSo,
            'count_need_update_master' => $cntNeedUpdateMaster,
            'count_need_sync_trans'    => $cntNeedSyncTrans
        ]
    ]);
    exit;
}

// 13. AJAX: EKSEKUSI FIX / SINKRONISASI SATUAN (DUA ARAH: KE TRANSAKSI ATAU KE MASTER)
if ($action === 'sync_satuan') {
    header('Content-Type: application/json; charset=utf-8');

    $direction = trim($_POST['direction'] ?? 'to_transaksi'); // 'to_transaksi' atau 'to_master'
    $mode      = trim($_POST['mode'] ?? 'all'); // 'all' atau 'selected'
    $itemsJson = $_POST['items'] ?? '[]';
    $items     = json_decode($itemsJson, true);
    if (!is_array($items)) $items = [];

    $itemWhere1ab2  = "";
    $itemWhereIssue = "";
    $itemWhereSo    = "";
    $itemWhereTrace = "";

    if ($mode === 'selected') {
        if (empty($items)) {
            echo json_encode(['status' => 'ERROR', 'message' => 'Pilih setidaknya 1 item barang untuk diselaraskan satuannya.']);
            exit;
        }
        $escItems = [];
        foreach ($items as $it) {
            $c = trim((string)$it);
            if (!empty($c)) {
                $escItems[] = "'" . $koneksi->real_escape_string($c) . "'";
            }
        }
        if (empty($escItems)) {
            echo json_encode(['status' => 'ERROR', 'message' => 'Daftar kode barang tidak valid.']);
            exit;
        }
        $inList = implode(',', $escItems);
        $itemWhere1ab2  = "AND a.KODE_BARANG IN ($inList)";
        $itemWhereIssue = "AND a.kode_barang IN ($inList)";
        $itemWhereSo    = "AND a.kode_barang IN ($inList)";
        $itemWhereTrace = "AND a.kode_brg IN ($inList)";
    }

    $cmpFilterMat   = !empty($sessionCmpId) ? "AND (b.cmp_id = '$escSessionCmp' OR b.cmp_id = '')" : "";
    $cmpFilter1ab2  = !empty($sessionCmpId) ? "AND (a.cmp_id = '$escSessionCmp' OR a.cmp_id = '')" : "";
    $cmpFilterSo    = !empty($sessionCmpId) ? "AND (a.cmp_id = '$escSessionCmp' OR a.cmp_id = '')" : "";
    $cmpFilterTrace = !empty($sessionCmpId) ? "AND (a.cmp_id = '$escSessionCmp' OR a.cmp_id = '')" : "";

    $koneksi->begin_transaction();
    try {
        if ($direction === 'to_master') {
            // Mode SMART FIX: Update Satuan di bc_material mengikuti Satuan Transaksi yang VALID CEISA
            $itemWhereMat = ($mode === 'selected' && !empty($inList)) ? "AND b.KODE_BARANG IN ($inList)" : "";
            
            $validSqlUnit = buildValidCeisaSatuanSqlCondition($koneksi, 'a.UNIT');
            $validSqlSat  = buildValidCeisaSatuanSqlCondition($koneksi, 'a.sat');

            $qUpdMaster = $koneksi->query("UPDATE bc_material b
                                           JOIN bc_1ab2 a ON a.KODE_BARANG = b.KODE_BARANG AND (a.cmp_id = b.cmp_id OR a.cmp_id = '' OR b.cmp_id = '')
                                           SET b.KODE_SATUAN = a.UNIT
                                           WHERE a.UNIT IS NOT NULL AND TRIM(a.UNIT) != '' AND TRIM(a.UNIT) != '-'
                                             AND (b.KODE_SATUAN != a.UNIT OR b.KODE_SATUAN IS NULL)
                                             AND $validSqlUnit
                                             $itemWhereMat $cmpFilterMat $cmpFilter1ab2");
            $cntMaster = max(0, (int)$koneksi->affected_rows);

            // Update juga dari bc_issue_dtl
            $qUpdIss = $koneksi->query("UPDATE bc_material b
                                        JOIN bc_issue_dtl a ON a.kode_barang = b.KODE_BARANG
                                        SET b.KODE_SATUAN = a.sat
                                        WHERE a.sat IS NOT NULL AND TRIM(a.sat) != '' AND TRIM(a.sat) != '-'
                                          AND (b.KODE_SATUAN != a.sat OR b.KODE_SATUAN IS NULL)
                                          AND $validSqlSat
                                          $itemWhereMat $cmpFilterMat");
            $cntMaster += max(0, (int)$koneksi->affected_rows);

            $koneksi->commit();
            echo json_encode([
                'status'  => 'OK',
                'message' => "Penyelarasan Sukses! Sebanyak $cntMaster item Master Barang telah diperbarui ke Satuan Resmi CEISA Transaksi."
            ]);
            exit;
        }

        // Mode standar (to_transaksi): Selaraskan transaksi mengikuti Satuan Master Data
        $cnt1ab2    = 0;
        $cnt1ab2Rev = 0;
        $cntIssue   = 0;
        $cntSo0     = 0;
        $cntSo      = 0;
        $cntTrace   = 0;

        // 1. UPDATE bc_1ab2 (IT Inventory)
        $q1 = $koneksi->query("UPDATE bc_1ab2 a
                               JOIN bc_material b ON a.KODE_BARANG = b.KODE_BARANG AND (a.cmp_id = b.cmp_id OR a.cmp_id = '' OR b.cmp_id = '')
                               SET a.UNIT = b.KODE_SATUAN
                               WHERE (a.UNIT != b.KODE_SATUAN OR a.UNIT IS NULL OR TRIM(a.UNIT) = '' OR TRIM(a.UNIT) = '-')
                                 AND b.KODE_SATUAN IS NOT NULL AND TRIM(b.KODE_SATUAN) != '' AND TRIM(b.KODE_SATUAN) != '-'
                                 $itemWhere1ab2 $cmpFilterMat $cmpFilter1ab2");
        $cnt1ab2 = max(0, (int)$koneksi->affected_rows);

        // 2. UPDATE bc_1ab2_revisi (Revisi IT Inventory)
        $q1Rev = $koneksi->query("UPDATE bc_1ab2_revisi a
                                  JOIN bc_material b ON a.KODE_BARANG = b.KODE_BARANG AND (a.cmp_id = b.cmp_id OR a.cmp_id = '' OR b.cmp_id = '')
                                  SET a.UNIT = b.KODE_SATUAN
                                  WHERE (a.UNIT != b.KODE_SATUAN OR a.UNIT IS NULL OR TRIM(a.UNIT) = '' OR TRIM(a.UNIT) = '-')
                                    AND b.KODE_SATUAN IS NOT NULL AND TRIM(b.KODE_SATUAN) != '' AND TRIM(b.KODE_SATUAN) != '-'
                                    $itemWhere1ab2 $cmpFilterMat $cmpFilter1ab2");
        $cnt1ab2Rev = max(0, (int)$koneksi->affected_rows);

        // 3. UPDATE bc_issue_dtl (Pengeluaran Barang)
        $qIss = $koneksi->query("UPDATE bc_issue_dtl a
                                 JOIN bc_material b ON a.kode_barang = b.KODE_BARANG
                                 SET a.sat = b.KODE_SATUAN
                                 WHERE (a.sat != b.KODE_SATUAN OR a.sat IS NULL OR TRIM(a.sat) = '' OR TRIM(a.sat) = '-')
                                   AND b.KODE_SATUAN IS NOT NULL AND TRIM(b.KODE_SATUAN) != '' AND TRIM(b.KODE_SATUAN) != '-'
                                   $itemWhereIssue $cmpFilterMat");
        $cntIssue = max(0, (int)$koneksi->affected_rows);

        // 4. UPDATE bc_so0 (Saldo Awal Stock Opname)
        $qSo0 = $koneksi->query("UPDATE bc_so0 a
                                 JOIN bc_material b ON a.kode_barang = b.KODE_BARANG AND (a.cmp_id = b.cmp_id OR a.cmp_id = '' OR b.cmp_id = '')
                                 SET a.unit = b.KODE_SATUAN
                                 WHERE (a.unit != b.KODE_SATUAN OR a.unit IS NULL OR TRIM(a.unit) = '' OR TRIM(a.unit) = '-')
                                   AND b.KODE_SATUAN IS NOT NULL AND TRIM(b.KODE_SATUAN) != '' AND TRIM(b.KODE_SATUAN) != '-'
                                   $itemWhereSo $cmpFilterMat $cmpFilterSo");
        $cntSo0 = max(0, (int)$koneksi->affected_rows);

        // 5. UPDATE bc_so (Stock Opname)
        $qSo = $koneksi->query("UPDATE bc_so a
                                JOIN bc_material b ON a.kode_barang = b.KODE_BARANG AND (a.cmp_id = b.cmp_id OR a.cmp_id = '' OR b.cmp_id = '')
                                SET a.unit = b.KODE_SATUAN
                                WHERE (a.unit != b.KODE_SATUAN OR a.unit IS NULL OR TRIM(a.unit) = '' OR TRIM(a.unit) = '-')
                                  AND b.KODE_SATUAN IS NOT NULL AND TRIM(b.KODE_SATUAN) != '' AND TRIM(b.KODE_SATUAN) != '-'
                                  $itemWhereSo $cmpFilterMat $cmpFilterSo");
        $cntSo = max(0, (int)$koneksi->affected_rows);

        // 6. UPDATE bc_ceisa_tracebb (Traceability Bahan Baku)
        $qTr = $koneksi->query("UPDATE bc_ceisa_tracebb a
                                JOIN bc_material b ON a.kode_brg = b.KODE_BARANG AND (a.cmp_id = b.cmp_id OR a.cmp_id = '' OR b.cmp_id = '')
                                SET a.sat = b.KODE_SATUAN
                                WHERE (a.sat != b.KODE_SATUAN OR a.sat IS NULL OR TRIM(a.sat) = '' OR TRIM(a.sat) = '-')
                                  AND b.KODE_SATUAN IS NOT NULL AND TRIM(b.KODE_SATUAN) != '' AND TRIM(b.KODE_SATUAN) != '-'
                                  $itemWhereTrace $cmpFilterMat $cmpFilterTrace");
        $cntTrace = max(0, (int)$koneksi->affected_rows);

        // 7. Dynamic check for optional tables
        $optionalTables = [
            ['tbl' => 'bc_pi_dtl', 'code' => 'kode_barang', 'unit' => 'sat'],
            ['tbl' => 'bc_si_dtl', 'code' => 'kode_barang', 'unit' => 'sat'],
            ['tbl' => 'bc_po_dtl', 'code' => 'kode_barang', 'unit' => 'sat'],
            ['tbl' => 'bc_do_dtl', 'code' => 'kode_barang', 'unit' => 'sat'],
            ['tbl' => 'bc_issue2', 'code' => 'kode_barang', 'unit' => 'sat'],
            ['tbl' => 'bc_issue_aju', 'code' => 'kode_brg', 'unit' => 'sat'],
        ];
        $cntOpt = 0;
        foreach ($optionalTables as $opt) {
            $chk = $koneksi->query("SHOW TABLES LIKE '{$opt['tbl']}'");
            if ($chk && $chk->num_rows > 0) {
                $codeCol = $opt['code'];
                $unitCol = $opt['unit'];
                $tblName = $opt['tbl'];
                $itemWhereOpt = ($mode === 'selected' && !empty($inList)) ? "AND a.`$codeCol` IN ($inList)" : "";
                $koneksi->query("UPDATE `$tblName` a 
                                 JOIN bc_material b ON a.`$codeCol` = b.KODE_BARANG 
                                 SET a.`$unitCol` = b.KODE_SATUAN 
                                 WHERE (a.`$unitCol` != b.KODE_SATUAN OR a.`$unitCol` IS NULL OR TRIM(a.`$unitCol`) = '' OR TRIM(a.`$unitCol`) = '-')
                                   AND b.KODE_SATUAN IS NOT NULL AND TRIM(b.KODE_SATUAN) != ''
                                   $itemWhereOpt $cmpFilterMat");
                $cntOpt += max(0, (int)$koneksi->affected_rows);
            }
        }

        $koneksi->commit();

        $totalUpdated = $cnt1ab2 + $cnt1ab2Rev + $cntIssue + $cntSo0 + $cntSo + $cntTrace + $cntOpt;

        $msgList = [];
        $msgList[] = "Sinkronisasi Satuan Berhasil! Total $totalUpdated baris data telah diselaraskan dengan Satuan Master Data Barang:";
        if ($cnt1ab2 > 0)    $msgList[] = "• $cnt1ab2 baris di IT Inventory";
        if ($cnt1ab2Rev > 0) $msgList[] = "• $cnt1ab2Rev baris di Revisi IT Inventory";
        if ($cntIssue > 0)   $msgList[] = "• $cntIssue baris di Pengeluaran (Issue)";
        if ($cntSo + $cntSo0 > 0) $msgList[] = "• " . ($cntSo + $cntSo0) . " baris di Stock Opname";
        if ($cntTrace > 0)   $msgList[] = "• $cntTrace baris di Traceability Bahan Baku";
        if ($cntOpt > 0)     $msgList[] = "• $cntOpt baris di modul lainnya";
        if ($totalUpdated === 0) {
            $msgList[] = "(Seluruh transaksi sudah sesuai dengan satuan master barang)";
        }

        echo json_encode([
            'status'        => 'OK',
            'total_updated' => $totalUpdated,
            'counts'        => [
                '1ab2'        => $cnt1ab2,
                '1ab2_revisi' => $cnt1ab2Rev,
                'issue'       => $cntIssue,
                'so'          => $cntSo + $cntSo0,
                'trace'       => $cntTrace,
                'other'       => $cntOpt
            ],
            'message'       => implode("\n", $msgList)
        ]);
        exit;
    } catch (\Throwable $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal menyelaraskan satuan: ' . $e->getMessage()]);
        exit;
    }
}

// 14. AJAX: UPDATE SATUAN TUNGGAL PER BARIS (JADIKAN MASTER / SELARASKAN TRANSAKSI)
if ($action === 'sync_single_satuan') {
    header('Content-Type: application/json; charset=utf-8');
    $kodeBarang = trim($_POST['kode_barang'] ?? '');
    $targetSat  = strtoupper(trim($_POST['target_satuan'] ?? ''));
    $targetType = trim($_POST['target_type'] ?? 'master'); // 'master' atau 'transaksi'

    if (empty($kodeBarang) || empty($targetSat)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Parameter kode barang atau satuan tidak valid.']);
        exit;
    }
    $escKb  = $koneksi->real_escape_string($kodeBarang);
    $escSat = $koneksi->real_escape_string($targetSat);
    $plantParam    = trim($_POST['plant'] ?? ($_REQUEST['plant'] ?? ''));
    if (!empty($plantParam) && $plantParam !== 'ALL') {
        $escP = $koneksi->real_escape_string($plantParam);
        $cmpFilterMat  = "AND cmp_id = '$escP'";
        $cmpFilter1ab2 = "AND cmp_id = '$escP'";
    } else {
        $cmpFilterMat  = "";
        $cmpFilter1ab2 = "";
    }

    if ($targetType === 'master') {
        $koneksi->query("UPDATE bc_material SET KODE_SATUAN = '$escSat' WHERE KODE_BARANG = '$escKb' $cmpFilterMat");
        echo json_encode(['status' => 'OK', 'message' => "Satuan Master untuk item [$kodeBarang] berhasil diperbarui menjadi [$targetSat]."]);
    } else {
        $koneksi->query("UPDATE bc_1ab2 SET UNIT = '$escSat' WHERE KODE_BARANG = '$escKb' $cmpFilter1ab2");
        $koneksi->query("UPDATE bc_1ab2_revisi SET UNIT = '$escSat' WHERE KODE_BARANG = '$escKb' $cmpFilter1ab2");
        $koneksi->query("UPDATE bc_issue_dtl SET sat = '$escSat' WHERE kode_barang = '$escKb'");
        $koneksi->query("UPDATE bc_so SET unit = '$escSat' WHERE kode_barang = '$escKb' $cmpFilter1ab2");
        $koneksi->query("UPDATE bc_so0 SET unit = '$escSat' WHERE kode_barang = '$escKb' $cmpFilter1ab2");
        echo json_encode(['status' => 'OK', 'message' => "Satuan Transaksi untuk item [$kodeBarang] berhasil diselaraskan menjadi [$targetSat]."]);
    }
    exit;
}

// 15. AJAX: REPORT KODE SATUAN MASTER YANG SALAH (TIDAK SESUAI bc_ceisa_reff)
if ($action === 'get_invalid_satuan_report') {
    header('Content-Type: application/json; charset=utf-8');

    $cmpFilterMat = !empty($sessionCmpId) ? "AND (m.cmp_id = '$escSessionCmp' OR m.cmp_id = '')" : "";
    $autoCeisaMap = getAutoCeisaSatuanMap();
    $rawGroups = getInvalidSatuanGroups($koneksi, $cmpFilterMat, true);

    $items = [];
    $totalInvalidItems = 0;

    foreach ($rawGroups as $r) {
        $sat = strtoupper(trim((string)($r['satuan_invalid'] ?? '')));
        $recCode = $autoCeisaMap[$sat]['code'] ?? '';
        $recDesc = $autoCeisaMap[$sat]['desc'] ?? '';

        $samples = !empty($r['sample_kode']) ? explode(', ', $r['sample_kode']) : [];
        $sampleUraian = !empty($r['sample_uraian']) ? explode(' || ', $r['sample_uraian']) : [];
        $sampleList = [];
        for ($i = 0; $i < min(3, count($samples)); $i++) {
            $sampleList[] = [
                'kode'   => $samples[$i] ?? '',
                'uraian' => $sampleUraian[$i] ?? ''
            ];
        }

        $items[] = [
            'satuan_invalid'    => $sat,
            'jml_item'          => (int)$r['jml_item'],
            'rekomendasi_ceisa' => $recCode,
            'rekomendasi_teks'  => $recDesc,
            'samples'           => $sampleList
        ];
        $totalInvalidItems += (int)$r['jml_item'];
    }

    // Ambil daftar lengkap satuan resmi CEISA 4.0 dari bc_ceisa_reff (termasuk status='N') + suplemen standar
    $validSatuanList = getValidCeisaSatuanDropdownList($koneksi);

    echo json_encode([
        'status' => 'OK',
        'data'   => $items,
        'kpi'    => [
            'total_invalid_satuan' => count($items),
            'total_items'          => $totalInvalidItems
        ],
        'valid_satuan_list' => $validSatuanList
    ]);
    exit;
}

// 16. AJAX: EKSEKUSI PERBAIKAN SATUAN MASTER TUNGGAL
if ($action === 'fix_invalid_master_satuan') {
    header('Content-Type: application/json; charset=utf-8');

    $oldSat = strtoupper(trim($_POST['old_satuan'] ?? ''));
    $newSat = strtoupper(trim($_POST['new_satuan'] ?? ''));

    if (empty($oldSat) || empty($newSat)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Satuan lama dan satuan baru wajib diisi.']);
        exit;
    }

    $validCatalog = getValidCeisaSatuanCatalog($koneksi);
    if (!isset($validCatalog[$newSat])) {
        echo json_encode(['status' => 'ERROR', 'message' => "Kode satuan [$newSat] tidak ditemukan di tabel referensi resmi Bea Cukai (bc_ceisa_reff)."]);
        exit;
    }
    $rTeks = $validCatalog[$newSat] ?? '';

    $escOld = $koneksi->real_escape_string($oldSat);
    $escNew = $koneksi->real_escape_string($newSat);
    $cmpFilterMat = !empty($sessionCmpId) ? "AND (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";

    $koneksi->query("UPDATE bc_material SET KODE_SATUAN = '$escNew' WHERE UPPER(TRIM(KODE_SATUAN)) = '$escOld' $cmpFilterMat");
    $aff = max(0, (int)$koneksi->affected_rows);

    $koneksi->query("UPDATE bc_material SET KODE_SATUAN2 = '$escNew' WHERE UPPER(TRIM(KODE_SATUAN2)) = '$escOld' $cmpFilterMat");

    echo json_encode([
        'status'   => 'OK',
        'message'  => "Berhasil memperbarui $aff item dari satuan [$oldSat] ke [$newSat] ($rTeks)!",
        'affected' => $aff
    ]);
    exit;
}

// 17. AJAX: EKSEKUSI BATCH PERBAIKAN SEMUA SATUAN MASTER MENGIKUTI REKOMENDASI CEISA
if ($action === 'fix_all_invalid_master_satuan_auto') {
    header('Content-Type: application/json; charset=utf-8');

    $autoCeisaMap = getAutoCeisaSatuanMap();
    $cmpFilterMat = !empty($sessionCmpId) ? "AND (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";
    $totalUpdated = 0;
    $updatedTypes = [];

    $koneksi->begin_transaction();
    try {
        foreach ($autoCeisaMap as $old => $meta) {
            $new = $meta['code'];
            $escO = $koneksi->real_escape_string($old);
            $escN = $koneksi->real_escape_string($new);
            $koneksi->query("UPDATE bc_material SET KODE_SATUAN = '$escN' WHERE UPPER(TRIM(KODE_SATUAN)) = '$escO' $cmpFilterMat");
            $aff = max(0, (int)$koneksi->affected_rows);
            if ($aff > 0) {
                $totalUpdated += $aff;
                $updatedTypes[] = "$old &rarr; $new ($aff item)";
            }
            $koneksi->query("UPDATE bc_material SET KODE_SATUAN2 = '$escN' WHERE UPPER(TRIM(KODE_SATUAN2)) = '$escO' $cmpFilterMat");
        }
        $koneksi->commit();

        echo json_encode([
            'status'        => 'OK',
            'message'       => "Otomasi Berhasil: $totalUpdated item berhasil diperbarui ke standar CEISA 4.0!<br><small>" . implode(', ', $updatedTypes) . "</small>",
            'total_updated' => $totalUpdated
        ]);
    } catch (\Throwable $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal memproses perbaikan otomatis: ' . $e->getMessage()]);
    }
    exit;
}

// 14. AJAX: GET PENDING APPROVALS COUNT
if ($action === 'get_pending_approvals_count') {
    header('Content-Type: application/json; charset=utf-8');
    $cnt = 0;
    $cmpFilterAppr = !empty($sessionCmpId) ? " AND (cmp_id = '$escSessionCmp' OR cmp_id = '')" : "";
    try {
        $q = $koneksi->query("SELECT COUNT(1) FROM bc_material_approval WHERE status = 'PENDING' $cmpFilterAppr");
        if ($q && $r = $q->fetch_row()) $cnt = (int)$r[0];
    } catch (\Throwable $e) {}
    echo json_encode(['status' => 'OK', 'count' => $cnt]);
    exit;
}

// 15. AJAX: LIST DATA PENGAJUAN APPROVAL KODE BARANG
if ($action === 'approval_list') {
    header('Content-Type: application/json; charset=utf-8');
    $statusFilter = trim($_GET['status_filter'] ?? 'PENDING');
    $search       = trim($_GET['q'] ?? '');

    $where = [];
    if (!empty($sessionCmpId)) {
        $where[] = "(cmp_id = '$escSessionCmp' OR cmp_id = '')";
    }
    if (!empty($statusFilter) && $statusFilter !== 'ALL') {
        $where[] = "status = '" . $koneksi->real_escape_string($statusFilter) . "'";
    }
    if (!empty($search)) {
        $s = $koneksi->real_escape_string($search);
        $where[] = "(kode_supplier LIKE '%$s%' OR kode_internal LIKE '%$s%' OR uraian LIKE '%$s%' OR nomor_aju LIKE '%$s%' OR requested_by LIKE '%$s%')";
    }

    $limitParam = strtolower(trim($_GET['limit'] ?? 'all'));
    $limitSql = ($limitParam !== 'all' && $limitParam !== '0' && is_numeric($limitParam) && (int)$limitParam > 0) ? 'LIMIT ' . (int)$limitParam : '';
    $whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
    $sql = "SELECT * FROM bc_material_approval $whereSql ORDER BY (status = 'PENDING') DESC, id DESC LIMIT 150";

    $list = [];
    $res = $koneksi->query($sql);
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $list[] = $r;
        }
    }

    echo json_encode([
        'status' => 'OK',
        'data'   => $list,
        'count'  => count($list)
    ]);
    exit;
}

// 16. AJAX: SEARCH EXISTING MASTER FOR APPROVAL MAPPING
if ($action === 'approval_search_existing') {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim($_GET['q'] ?? '');
    $escQ = $koneksi->real_escape_string($q);
    $where = [];
    if (!empty($sessionCmpId)) {
        $where[] = "(cmp_id = '$escSessionCmp' OR cmp_id = '')";
    }
    if (!empty($escQ)) {
        $where[] = "(KODE_BARANG LIKE '%$escQ%' OR KODE_BARANG2 LIKE '%$escQ%' OR URAIAN LIKE '%$escQ%' OR POS_TARIF LIKE '%$escQ%')";
    }
    $limitParam = strtolower(trim($_GET['limit'] ?? 'all'));
    $limitSql = ($limitParam !== 'all' && $limitParam !== '0' && is_numeric($limitParam) && (int)$limitParam > 0) ? 'LIMIT ' . (int)$limitParam : '';
    $whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
    $res = $koneksi->query("SELECT KODE_BARANG, KODE_BARANG2, URAIAN, KLAS, KODE_SATUAN, POS_TARIF FROM bc_material $whereSql ORDER BY KODE_BARANG ASC LIMIT 25");
    $items = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $items[] = $r;
        }
    }
    echo json_encode(['status' => 'OK', 'items' => $items]);
    exit;
}

// 17. AJAX: APPROVE PENGAJUAN KODE BARANG
if ($action === 'approval_approve') {
    header('Content-Type: application/json; charset=utf-8');
    $id           = (int)($_POST['id'] ?? 0);
    $kodeInternal = trim(str_replace(['[', ']'], '', $_POST['kode_internal'] ?? ''));
    $uraian       = trim($_POST['uraian'] ?? '');
    $klas         = trim($_POST['klas'] ?? '');
    $satuan       = trim($_POST['satuan'] ?? 'PCE');
    $posTarif     = trim($_POST['pos_tarif'] ?? '');
    $model        = trim($_POST['model'] ?? '');
    $notes        = trim($_POST['notes'] ?? 'Disetujui Admin Inventory');
    $adminUser    = $_SESSION['username'] ?? ($_SESSION['user_id'] ?? 'ADMIN');

    if ($id <= 0 || empty($kodeInternal) || empty($uraian) || empty($klas)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'ID, Usulan Kode Internal, Uraian, dan Klasifikasi wajib diisi!']);
        exit;
    }

    // Ambil data pengajuan
    $qReq = $koneksi->query("SELECT * FROM bc_material_approval WHERE id = $id LIMIT 1");
    $req = $qReq ? $qReq->fetch_assoc() : null;
    if (!$req) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Data pengajuan tidak ditemukan.']);
        exit;
    }

    $escInt = $koneksi->real_escape_string($kodeInternal);
    $docCmp = !empty($req['cmp_id']) ? $req['cmp_id'] : $sessionCmpId;
    $escCmp = $koneksi->real_escape_string($docCmp);

    $koneksi->begin_transaction();
    try {
        // Cek apakah kode_internal sudah ada di bc_material
        $chkMat = $koneksi->query("SELECT KODE_BARANG FROM bc_material WHERE KODE_BARANG = '$escInt' AND (cmp_id = '$escCmp' OR cmp_id = '') LIMIT 1");
        if ($chkMat && $chkMat->num_rows > 0) {
            // Update mapping KODE_BARANG2 pada master yang sudah ada
            $upd = $koneksi->prepare("UPDATE bc_material SET KODE_BARANG2 = ?, TGL_UPDATE = NOW() WHERE KODE_BARANG = ? AND (cmp_id = ? OR cmp_id = '')");
            if ($upd) {
                $upd->bind_param("sss", $req['kode_supplier'], $kodeInternal, $docCmp);
                $upd->execute();
                $upd->close();
            }
        } else {
            // Insert item baru ke bc_material
            $ins = $koneksi->prepare("
                INSERT INTO bc_material (
                    cmp_id, KODE_BARANG, KODE_BARANG2, URAIAN, MODEL, POS_TARIF, KODE_SATUAN, KLAS, AKTIF, TGL_REGISTER, USER_ID
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, 'Y', NOW(), ?
                )
            ");
            if (!$ins) {
                throw new Exception("Prepare insert bc_material error: " . $koneksi->error);
            }
            $ins->bind_param("sssssssss", $docCmp, $kodeInternal, $req['kode_supplier'], $uraian, $model, $posTarif, $satuan, $klas, $adminUser);
            $ins->execute();
            $ins->close();
        }

        // Update status di bc_material_approval
        $updAppr = $koneksi->prepare("
            UPDATE bc_material_approval 
            SET status = 'APPROVED', kode_internal = ?, uraian = ?, klas = ?, satuan = ?, pos_tarif = ?, approval_notes = ?, approved_by = ?, approved_at = NOW()
            WHERE id = ?
        ");
        if ($updAppr) {
            $updAppr->bind_param("sssssssi", $kodeInternal, $uraian, $klas, $satuan, $posTarif, $notes, $adminUser, $id);
            $updAppr->execute();
            $updAppr->close();
        }

        $koneksi->commit();
        echo json_encode([
            'status'  => 'OK',
            'message' => "Pengajuan berhasil disetujui! Kode Barang '$kodeInternal' telah resmi didaftarkan ke Master Data Barang dengan Part No supplier '{$req['kode_supplier']}'."
        ]);
        exit;
    } catch (\Throwable $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal menyetujui pengajuan: ' . $e->getMessage()]);
        exit;
    }
}

// 18. AJAX: MAP EXISTING PADA APPROVAL
if ($action === 'approval_map_existing') {
    header('Content-Type: application/json; charset=utf-8');
    $id         = (int)($_POST['id'] ?? 0);
    $targetCode = trim($_POST['target_code'] ?? '');
    $notes      = trim($_POST['notes'] ?? 'Dimapping ke kode master existing oleh Admin');
    $adminUser  = $_SESSION['username'] ?? ($_SESSION['user_id'] ?? 'ADMIN');

    if ($id <= 0 || empty($targetCode)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'ID dan Kode Barang Target wajib diisi!']);
        exit;
    }

    $qReq = $koneksi->query("SELECT * FROM bc_material_approval WHERE id = $id LIMIT 1");
    $req = $qReq ? $qReq->fetch_assoc() : null;
    if (!$req) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Data pengajuan tidak ditemukan.']);
        exit;
    }

    $escTarget = $koneksi->real_escape_string($targetCode);
    $docCmp = !empty($req['cmp_id']) ? $req['cmp_id'] : $sessionCmpId;
    $escCmp = $koneksi->real_escape_string($docCmp);

    // Pastikan target code ada di bc_material
    $chkTarget = $koneksi->query("SELECT KODE_BARANG, URAIAN, KLAS FROM bc_material WHERE KODE_BARANG = '$escTarget' AND (cmp_id = '$escCmp' OR cmp_id = '') LIMIT 1")->fetch_assoc();
    if (!$chkTarget) {
        echo json_encode(['status' => 'ERROR', 'message' => "Kode Barang Target '$targetCode' tidak ditemukan pada Master Data Barang."]);
        exit;
    }

    $koneksi->begin_transaction();
    try {
        // Update KODE_BARANG2 di bc_material
        $upd = $koneksi->prepare("UPDATE bc_material SET KODE_BARANG2 = ?, TGL_UPDATE = NOW() WHERE KODE_BARANG = ? AND (cmp_id = ? OR cmp_id = '')");
        if ($upd) {
            $upd->bind_param("sss", $req['kode_supplier'], $targetCode, $docCmp);
            $upd->execute();
            $upd->close();
        }

        // Update status di bc_material_approval
        $updAppr = $koneksi->prepare("
            UPDATE bc_material_approval 
            SET status = 'APPROVED', kode_internal = ?, approval_notes = ?, approved_by = ?, approved_at = NOW()
            WHERE id = ?
        ");
        if ($updAppr) {
            $fullNotes = "Dimapping ke kode existing [$targetCode]. " . $notes;
            $updAppr->bind_param("sssi", $targetCode, $fullNotes, $adminUser, $id);
            $updAppr->execute();
            $updAppr->close();
        }

        $koneksi->commit();
        echo json_encode([
            'status'  => 'OK',
            'message' => "Berhasil memetakan kode supplier '{$req['kode_supplier']}' ke kode existing '$targetCode' ({$chkTarget['URAIAN']})."
        ]);
        exit;
    } catch (\Throwable $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal memproses pemetaan: ' . $e->getMessage()]);
        exit;
    }
}

// 19. AJAX: REJECT PENGAJUAN APPROVAL KODE BARANG
if ($action === 'approval_reject') {
    header('Content-Type: application/json; charset=utf-8');
    $id        = (int)($_POST['id'] ?? 0);
    $notes     = trim($_POST['notes'] ?? 'Ditolak oleh Admin Inventory');
    $adminUser = $_SESSION['username'] ?? ($_SESSION['user_id'] ?? 'ADMIN');

    if ($id <= 0) {
        echo json_encode(['status' => 'ERROR', 'message' => 'ID pengajuan tidak valid.']);
        exit;
    }

    $upd = $koneksi->prepare("UPDATE bc_material_approval SET status = 'REJECTED', approval_notes = ?, approved_by = ?, approved_at = NOW() WHERE id = ?");
    if ($upd) {
        $upd->bind_param("ssi", $notes, $adminUser, $id);
        $upd->execute();
        $upd->close();
        echo json_encode(['status' => 'OK', 'message' => 'Pengajuan kode barang telah ditolak.']);
    } else {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal menolak pengajuan: ' . $koneksi->error]);
    }
    exit;
}


// =========================================================================
// 20. AJAX: GET HISTORY DOKUMEN PABEAN (bc_1ab2) UNTUK KODE BARANG
// =========================================================================
if ($action === 'get_item_doc_history') {
    header('Content-Type: application/json; charset=utf-8');
    $kodeBarang = trim($_REQUEST['kode_barang'] ?? '');
    $plant      = trim($_REQUEST['plant'] ?? 'ALL');

    if (empty($kodeBarang)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Parameter kode_barang tidak boleh kosong.']);
        exit;
    }

    $escKode = $koneksi->real_escape_string($kodeBarang);
    $itemInfo = null;
    $targetCodes = [$kodeBarang];

    // Ambil info master barang & Old_KodeBarang dari bc_material
    $qMat = $koneksi->query("SELECT cmp_id, KODE_BARANG, KODE_BARANG2, URAIAN, MODEL, POS_TARIF, KODE_SATUAN, KLAS, SUB_KLAS, LOKASI, Old_KodeBarang FROM bc_material WHERE KODE_BARANG = '$escKode' LIMIT 1");
    if ($qMat && $rowMat = $qMat->fetch_assoc()) {
        $itemInfo = $rowMat;
        $oldCodesRaw = trim($rowMat['Old_KodeBarang'] ?? '');
        if (!empty($oldCodesRaw)) {
            if ($oldCodesRaw[0] === '[' && substr($oldCodesRaw, -1) === ']') {
                $decoded = json_decode($oldCodesRaw, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $c) {
                        $c = trim($c);
                        if (!empty($c) && !in_array($c, $targetCodes, true)) $targetCodes[] = $c;
                    }
                }
            } else {
                $parts = preg_split('/[\r\n,;|]+/', $oldCodesRaw);
                foreach ($parts as $p) {
                    $p = trim($p);
                    if (!empty($p) && !in_array($p, $targetCodes, true)) $targetCodes[] = $p;
                }
            }
        }
    }

    // Ambil juga dari log harmonisasi jika ada
    $qLog = $koneksi->query("SELECT old_codes FROM bc_code_harmonize_log WHERE target_code = '$escKode' AND status = 'COMPLETED'");
    if ($qLog) {
        while ($lRow = $qLog->fetch_assoc()) {
            $raw = trim($lRow['old_codes'] ?? '');
            if (!empty($raw)) {
                $parts = preg_split('/[\r\n,;|]+/', $raw);
                foreach ($parts as $p) {
                    $p = trim($p);
                    if (!empty($p) && !in_array($p, $targetCodes, true)) $targetCodes[] = $p;
                }
            }
        }
    }

    // Bangun query ke bc_1ab2
    $escapedCodes = array_map(function($c) use ($koneksi) {
        return "'" . $koneksi->real_escape_string($c) . "'";
    }, $targetCodes);
    $inCodesSql = implode(',', $escapedCodes);

    $where = ["b.KODE_BARANG IN ($inCodesSql)"];
    if ($plant !== 'ALL' && !empty($plant)) {
        $escPlant = $koneksi->real_escape_string($plant);
        $where[] = "b.cmp_id = '$escPlant'";
    }

    $whereSql = implode(' AND ', $where);

    $sql = "SELECT 
        b.ID_HEADER, b.cmp_id, b.BC, b.AB, b.NOMOR_AJU, b.NOMOR_DAFTAR, b.TANGGAL_DAFTAR, 
        b.NO_BUKTI, b.TGL_BUKTI, b.NAMA_BS, b.KODE_BARANG, b.URAIAN, b.QTY, b.UNIT, 
        b.NILAI, b.KURS, b.SJ, b.INVOICE, b.DOK, b.SERI_BARANG, b.POS_TARIF
    FROM bc_1ab2 b
    WHERE $whereSql
    ORDER BY b.TANGGAL_DAFTAR DESC, b.NOMOR_DAFTAR DESC, b.NOMOR_AJU DESC";

    $res = $koneksi->query($sql);
    $rows = [];
    $summary = [
        'total_rows'      => 0,
        'total_aju'       => 0,
        'count_masuk'     => 0,
        'count_keluar'    => 0,
        'total_qty_masuk' => 0,
        'total_qty_keluar'=> 0,
        'target_codes'    => $targetCodes
    ];
    $distinctAjus = [];

    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $summary['total_rows']++;
            $aju = trim($r['NOMOR_AJU'] ?? '');
            if (!empty($aju)) $distinctAjus[$aju] = true;

            $ab = strtoupper(trim($r['AB'] ?? ''));
            $qty = (float)($r['QTY'] ?? 0);

            if ($ab === 'A') {
                $summary['count_masuk']++;
                $summary['total_qty_masuk'] += $qty;
            } else if ($ab === 'B') {
                $summary['count_keluar']++;
                $summary['total_qty_keluar'] += $qty;
            }

            $rows[] = [
                'id_header'      => $r['ID_HEADER'],
                'cmp_id'         => $r['cmp_id'],
                'bc'             => $r['BC'],
                'ab'             => $ab,
                'nomor_aju'      => $aju,
                'nomor_daftar'   => trim($r['NOMOR_DAFTAR'] ?? ''),
                'tanggal_daftar' => trim($r['TANGGAL_DAFTAR'] ?? ''),
                'no_bukti'       => trim($r['NO_BUKTI'] ?? ''),
                'tgl_bukti'      => trim($r['TGL_BUKTI'] ?? ''),
                'nama_bs'        => trim($r['NAMA_BS'] ?? ''),
                'kode_barang'    => trim($r['KODE_BARANG'] ?? ''),
                'uraian'         => trim($r['URAIAN'] ?? ''),
                'pos_tarif'      => trim($r['POS_TARIF'] ?? ''),
                'qty'            => $qty,
                'unit'           => trim($r['UNIT'] ?? ''),
                'nilai'          => (float)($r['NILAI'] ?? 0),
                'kurs'           => (float)($r['KURS'] ?? 0),
                'sj'             => trim($r['SJ'] ?? ''),
                'invoice'        => trim($r['INVOICE'] ?? ''),
                'dok'            => trim($r['DOK'] ?? ''),
                'seri'           => $r['SERI_BARANG'] ?? ''
            ];
        }
    }
    $summary['total_aju'] = count($distinctAjus);

    echo json_encode([
        'status'   => 'OK',
        'item'     => $itemInfo ?: ['KODE_BARANG' => $kodeBarang, 'URAIAN' => $rows[0]['uraian'] ?? '', 'KODE_SATUAN' => $rows[0]['unit'] ?? ''],
        'summary'  => $summary,
        'data'     => $rows
    ]);
    exit;
}

// =========================================================================
// Helper: Pencarian Nomor PO Otomatis dari Winline ERP (cwldata..t025/t026)
// =========================================================================
function lookupWinlinePoForAju($koneksi, $header, $ceisaItems, $items1ab2, $docs) {
    $results = [];
    if (!file_exists(__DIR__ . '/winline_helper.php')) {
        return $results;
    }

    $ab = strtoupper(trim((string)($header['ab'] ?? '')));
    $bc = preg_replace('/[^0-9]/', '', (string)($header['kode_dokumen'] ?? ''));
    $isInbound = ($ab === 'A') || in_array($bc, ['20', '23', '262', '27', '40'], true);
    if (!$isInbound) {
        return $results;
    }

    require_once __DIR__ . '/winline_helper.php';
    $wConn = @getWinlineDb();
    if (!$wConn) {
        return $results;
    }

    $tglDaftar = trim((string)($header['tanggal_daftar'] ?? ($header['tanggal_pernyataan'] ?? '')));
    if (empty($tglDaftar) && !empty($items1ab2[0]['TANGGAL_DAFTAR'])) {
        $tglDaftar = $items1ab2[0]['TANGGAL_DAFTAR'];
    }
    $refTs = !empty($tglDaftar) ? @strtotime($tglDaftar) : false;
    if (!$refTs) {
        return $results;
    }

    $dateFrom = date('Y-m-d', strtotime('-15 days', $refTs));
    $dateTo   = date('Y-m-d', strtotime('+30 days', $refTs));

    // Kumpulkan kata kunci uraian & kode barang (dari bc_ceisa_barang & bc_1ab2)
    $uraianKeywords = [];
    $kodeList = [];
    $allRows = array_merge($ceisaItems ?: [], $items1ab2 ?: []);
    foreach ($allRows as $it) {
        $kb = trim((string)($it['kode_barang'] ?? ($it['KODE_BARANG'] ?? '')));
        if ($kb !== '' && $kb !== '-') {
            $cleanKb = preg_replace('/-(MWHS|MTNC|MIX|OLD|WHS|398W|SAMPLE).*$/i', '', $kb);
            $kodeList[$cleanKb] = true;
            // Juga pecah segmen kode (mis. BEARING-AXIS -> BEARING AXIS)
            if (strlen($cleanKb) >= 4) {
                $uraianKeywords[] = str_replace('-', ' ', $cleanKb);
            }
        }
        $ur = trim((string)($it['uraian'] ?? ($it['URAIAN'] ?? '')));
        if ($ur !== '' && $ur !== '-') {
            // Ambil 2 kata pertama yang cukup spesifik (>= 4 huruf)
            $words = preg_split('/[\s;,\-\/()]+/', strtoupper($ur));
            $picked = [];
            foreach ($words as $w) {
                if (strlen($w) >= 4 && !in_array($w, ['PART', 'SPARE', 'MACHINE', 'WITH', 'FROM', 'UNIT', 'TYPE', 'MODEL'], true)) {
                    $picked[] = $w;
                    if (count($picked) >= 2) break;
                }
            }
            if (!empty($picked)) {
                $uraianKeywords[] = implode(' ', $picked);
            }
        }
    }
    $uraianKeywords = array_values(array_unique(array_filter($uraianKeywords)));

    $suppName = strtoupper(trim((string)($header['nama_pengirim'] ?? ($header['nama_pemasok'] ?? ''))));
    $suppToken = '';
    if ($suppName !== '' && $suppName !== '-') {
        $sWords = preg_split('/\s+/', preg_replace('/[^A-Z0-9\s]/', ' ', $suppName));
        $sPicked = [];
        foreach ($sWords as $sw) {
            if (strlen($sw) >= 3 && !in_array($sw, ['PT', 'CV', 'CO', 'LTD', 'INC', 'CORP', 'SDN', 'BHD'], true)) {
                $sPicked[] = $sw;
                if (count($sPicked) >= 2) break;
            }
        }
        $suppToken = implode(' ', $sPicked);
    }

    $params = [$dateFrom, $dateTo];
    $condParts = [];

    if (!empty($suppToken)) {
        // Jika ada nama supplier, filter supplier dulu agar cepat dan akurat
        $suppCond = "t025.c004 LIKE ?";
        $params[] = '%' . $suppToken . '%';
    } else {
        $suppCond = "1=1";
    }

    $itemConds = [];
    foreach (array_slice($kodeList, 0, 8, true) as $kd => $_) {
        $itemConds[] = "t026.c003 LIKE ?";
        $params[] = $kd . '%';
    }
    foreach (array_slice($uraianKeywords, 0, 8) as $kw) {
        $parts = explode(' ', $kw);
        if (count($parts) >= 2) {
            $itemConds[] = "(t026.c004 LIKE ? AND t026.c004 LIKE ?)";
            $params[] = '%' . $parts[0] . '%';
            $params[] = '%' . $parts[1] . '%';
        } else {
            $itemConds[] = "t026.c004 LIKE ?";
            $params[] = '%' . $parts[0] . '%';
        }
    }

    if (empty($itemConds) && empty($suppToken)) {
        return $results;
    }

    $itemWhere = !empty($itemConds) ? '(' . implode(' OR ', $itemConds) . ')' : '1=1';

    $sql = "SELECT TOP 25
                t025.c044 AS po_number,
                t025.c045 AS idn_no,
                CONVERT(varchar(10), t025.c029, 20) AS idn_dt,
                t025.c004 AS supplier_name,
                t026.c003 AS item_code,
                t026.c004 AS item_name,
                t026.c005 AS qty
            FROM cwldata..t025 t025
            JOIN cwldata..t026 t026 ON t025.c021 = t026.c044 AND t025.c022 = t026.c045
            WHERE t025.c029 BETWEEN ? AND ?
              AND $suppCond
              AND $itemWhere
              AND t025.c044 IS NOT NULL AND LTRIM(RTRIM(t025.c044)) <> ''
              AND t026.c003 <> 'TEXT'
              AND t026.c003 NOT LIKE '%-MWHS'
            ORDER BY t025.c029 ASC, t025.c045 ASC";

    $st = @sqlsrv_query($wConn, $sql, $params);
    $seenPoIdn = [];
    if ($st) {
        while ($row = sqlsrv_fetch_array($st, SQLSRV_FETCH_ASSOC)) {
            $po = trim((string)($row['po_number'] ?? ''));
            $idn = trim((string)($row['idn_no'] ?? ''));
            if ($po === '') continue;
            $key = $po . '|' . $idn;
            if (!isset($seenPoIdn[$key])) {
                $seenPoIdn[$key] = [
                    'po_number' => $po,
                    'idn_no'    => $idn,
                    'idn_dt'    => trim((string)($row['idn_dt'] ?? '')),
                    'supplier'  => trim((string)($row['supplier_name'] ?? '')),
                    'source'    => 'WINLINE_ERP',
                    'items'     => []
                ];
            }
            $seenPoIdn[$key]['items'][] = trim((string)($row['item_code'] ?? '')) . ': ' . trim((string)($row['item_name'] ?? '')) . ' (' . (float)($row['qty'] ?? 0) . ')';
        }
    }

    return array_values($seenPoIdn);
}

// =========================================================================
// 21a. AJAX: TARIK DOKUMEN LENGKAP LANGSUNG DARI API CEISA 4.0 KE STAGING
// =========================================================================
if ($action === 'sync_aju_from_ceisa') {
    header('Content-Type: application/json; charset=utf-8');
    $nomorAju  = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($_REQUEST['nomor_aju'] ?? ''));
    $targetCmp = trim($_REQUEST['cmp_id'] ?? '');

    if (empty($nomorAju)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor AJU tidak boleh kosong.']);
        exit;
    }

    $escAju = $koneksi->real_escape_string($nomorAju);

    // 1. Cari idHeader & cmp_id dari bc_ceisa_data / bc_1ab2
    $idHeader    = '';
    $kodeDokumen = '';
    $rowCeisaData = null;
    $qCd = $koneksi->query("SELECT * FROM bc_ceisa_data WHERE nomorAju = '$escAju' LIMIT 1");
    if ($qCd && $rowCd = $qCd->fetch_assoc()) {
        $rowCeisaData = $rowCd;
        $idHeader     = trim((string)($rowCd['idHeader'] ?? ''));
        $kodeDokumen  = trim((string)($rowCd['kodeDokumen'] ?? ''));
        if (empty($targetCmp) && !empty($rowCd['cmp_id'])) {
            $targetCmp = trim($rowCd['cmp_id']);
        }
    }

    if (empty($targetCmp)) {
        $q1 = $koneksi->query("SELECT cmp_id, BC FROM bc_1ab2 WHERE NOMOR_AJU = '$escAju' LIMIT 1");
        if ($q1 && $r1 = $q1->fetch_assoc()) {
            $targetCmp = trim((string)($r1['cmp_id'] ?? ''));
            if (empty($kodeDokumen)) $kodeDokumen = trim((string)($r1['BC'] ?? ''));
        }
    }

    require_once __DIR__ . '/datalogin.php';
    $comp = ceisa_get_company(!empty($targetCmp) ? $targetCmp : $nomorAju);
    if ($comp && !empty($comp['cmp_id'])) {
        $targetCmp = $comp['cmp_id'];
    }
    if (empty($comp['id_user_ceisa'])) {
        echo json_encode([
            'status'  => 'ERROR',
            'message' => 'Kredensial CEISA 4.0 (ID User / MFA) belum dikonfigurasi untuk perusahaan ' . ($targetCmp ?: '-')
        ]);
        exit;
    }

    // 2. Jika idHeader belum ada di bc_ceisa_data, cari live ke Portal Browse Service
    if (empty($idHeader)) {
        $cmp_id = $targetCmp;
        $_GET['cmp_id'] = $targetCmp;
        require __DIR__ . '/initmfa.php';
        $bearer = $activeToken ?? ($_SESSION["mfatoken_" . $targetCmp] ?? '');
        if (!empty($bearer)) {
            $npwpClean = preg_replace('/[^0-9]/', '', (string)($comp['npwp'] ?? ''));
            $core15 = (strlen($npwpClean) === 15) ? $npwpClean : ((strlen($npwpClean) >= 16) ? substr($npwpClean, -15) : $npwpClean);
            if (strlen($npwpClean) === 22) $core15 = substr($npwpClean, 1, 15);
            $npwpVariants = !empty($core15) ? array_values(array_unique(['0' . $core15 . '000000', $core15 . '0', $core15])) : [$npwpClean];

            foreach ($npwpVariants as $identitas) {
                $browseUrl = "https://apis-gw.beacukai.go.id/v2/browse-service/v1/browse/dokumen-pabean-portal?" . http_build_query([
                    'nomorIdentitas' => $identitas,
                    'kodeDokumen'    => $kodeDokumen ?: '',
                    'nomorAju'       => $nomorAju,
                    'page'           => 1,
                    'size'           => 10,
                    'idUser'         => $comp['id_user_ceisa']
                ]);
                $chB = curl_init();
                curl_setopt_array($chB, [
                    CURLOPT_URL            => $browseUrl,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => 25,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_ENCODING       => '',
                    CURLOPT_HTTPHEADER     => [
                        'Authorization: Bearer ' . $bearer,
                        'Content-Type: application/json',
                        'Accept: application/json, text/plain, */*',
                        'Origin: https://portal.beacukai.go.id',
                        'Referer: https://portal.beacukai.go.id/'
                    ]
                ]);
                $bResp = curl_exec($chB);
                $bCode = curl_getinfo($chB, CURLINFO_HTTP_CODE);
                curl_close($chB);
                $bJson = @json_decode($bResp, true);
                if ($bCode === 200 && !empty($bJson['data'][0]['idHeader'])) {
                    $bRow = $bJson['data'][0];
                    $idHeader    = trim((string)$bRow['idHeader']);
                    $kodeDokumen = trim((string)($bRow['kodeDokumen'] ?? $kodeDokumen));
                    // Simpan ke bc_ceisa_data agar riwayat & cetak PDF langsung tersedia
                    $stmtUp = $koneksi->prepare("INSERT INTO bc_ceisa_data (cmp_id, idHeader, nomorAju, nomorDaftar, tanggalDaftar, kodeDokumen, namaDokumen, kodeKantor, namaKantorPendek, kodeProses, namaProses, idRespon, namaRespon, nomorRespon, tanggalRespon, pdf)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE idHeader=VALUES(idHeader), nomorDaftar=VALUES(nomorDaftar), tanggalDaftar=VALUES(tanggalDaftar), kodeProses=VALUES(kodeProses), namaProses=VALUES(namaProses), idRespon=VALUES(idRespon), namaRespon=VALUES(namaRespon), nomorRespon=VALUES(nomorRespon), tanggalRespon=VALUES(tanggalRespon), pdf=VALUES(pdf)");
                    if ($stmtUp) {
                        $nd  = $bRow['nomorDaftar'] ?? '';
                        $td  = !empty($bRow['tanggalDaftar']) ? date('Y-m-d', strtotime($bRow['tanggalDaftar'])) : null;
                        $nmd = $bRow['namaDokumen'] ?? ('BC ' . $kodeDokumen);
                        $kk  = $bRow['kodeKantor'] ?? '';
                        $nkp = $bRow['namaKantorPendek'] ?? '';
                        $kp  = $bRow['kodeProses'] ?? '';
                        $np  = $bRow['namaProses'] ?? '';
                        $idr = $bRow['idRespon'] ?? '';
                        $nmr = $bRow['namaRespon'] ?? '';
                        $nor = $bRow['nomorRespon'] ?? '';
                        $tgr = !empty($bRow['tanggalRespon']) ? date('Y-m-d H:i:s', strtotime($bRow['tanggalRespon'])) : null;
                        $pdf = $bRow['pdf'] ?? '';
                        $stmtUp->bind_param('ssssssssssssssss', $targetCmp, $idHeader, $nomorAju, $nd, $td, $kodeDokumen, $nmd, $kk, $nkp, $kp, $np, $idr, $nmr, $nor, $tgr, $pdf);
                        @$stmtUp->execute();
                        $stmtUp->close();
                    }
                    break;
                }
            }
        }
    }

    if (empty($idHeader)) {
        echo json_encode([
            'status'  => 'ERROR',
            'message' => "Dokumen AJU $nomorAju tidak ditemukan di Portal CEISA 4.0 untuk akun perusahaan $targetCmp (atau sesi MFA belum siap)."
        ]);
        exit;
    }

    // 3. Tarik dokumen lengkap dari LNSW (/v2/report-parser/v1/lnsw/get-data-doc/td-header) dan simpan ke bc_ceisa_*
    try {
        require_once __DIR__ . '/CeisaJsonDocParser.php';
        $docArr = CeisaJsonDocParser::fetchLnswDoc($idHeader, $targetCmp);
        if (empty($docArr['data'])) {
            throw new Exception('Respon JSON LNSW kosong untuk idHeader ' . $idHeader);
        }

        $importResult = CeisaJsonDocParser::importToStaging($koneksi, $docArr, $targetCmp, true);

        // Pastikan nomor_daftar & tanggal_daftar di bc_ceisa_header terisi dari bc_ceisa_data / bc_1ab2 jika kosong dari td-header
        $fallbackNd = trim((string)($rowCeisaData['nomorDaftar'] ?? ''));
        $fallbackTd = !empty($rowCeisaData['tanggalDaftar']) ? date('Y-m-d', strtotime($rowCeisaData['tanggalDaftar'])) : '';
        if ($fallbackNd === '' || $fallbackTd === '') {
            $q1b = $koneksi->query("SELECT NOMOR_DAFTAR, TANGGAL_DAFTAR FROM bc_1ab2 WHERE NOMOR_AJU = '$escAju' LIMIT 1");
            if ($q1b && $r1b = $q1b->fetch_assoc()) {
                if ($fallbackNd === '') $fallbackNd = trim((string)($r1b['NOMOR_DAFTAR'] ?? ''));
                if ($fallbackTd === '') $fallbackTd = trim((string)($r1b['TANGGAL_DAFTAR'] ?? ''));
            }
        }
        if ($fallbackNd !== '' || $fallbackTd !== '') {
            $sets = [];
            if ($fallbackNd !== '') $sets[] = "nomor_daftar = IF(nomor_daftar IS NULL OR TRIM(nomor_daftar)='', '" . $koneksi->real_escape_string($fallbackNd) . "', nomor_daftar)";
            if ($fallbackTd !== '') $sets[] = "tanggal_daftar = IF(tanggal_daftar IS NULL, '" . $koneksi->real_escape_string($fallbackTd) . "', tanggal_daftar)";
            if (!empty($sets)) {
                $koneksi->query("UPDATE bc_ceisa_header SET " . implode(', ', $sets) . " WHERE nomor_aju = '$escAju'");
            }
        }

        $rawData = $docArr['data'];
        echo json_encode([
            'status'      => 'OK',
            'nomor_aju'   => $nomorAju,
            'id_header'   => $idHeader,
            'cmp_id'      => $targetCmp,
            'dok_count'   => count($rawData['dokumen'] ?? []),
            'barang_count'=> count($rawData['barang'] ?? []),
            'entitas_count'=> count($rawData['entitas'] ?? []),
            'message'     => "Dokumen lengkap AJU $nomorAju berhasil ditarik dari CEISA 4.0 (" . count($rawData['barang'] ?? []) . " barang, " . count($rawData['dokumen'] ?? []) . " lampiran dokumen).",
            'details'     => $importResult
        ]);
    } catch (\Throwable $e) {
        echo json_encode([
            'status'  => 'ERROR',
            'message' => 'Gagal menarik dokumen dari CEISA 4.0: ' . $e->getMessage()
        ]);
    }
    exit;
}

// =========================================================================
// 21. AJAX: GET DETAIL DOKUMEN AJU LENGKAP (HEADER, DOKUMEN, BARANG, PO)
// =========================================================================
if ($action === 'get_aju_detail') {
    header('Content-Type: application/json; charset=utf-8');
    $nomorAju = trim($_REQUEST['nomor_aju'] ?? '');

    if (empty($nomorAju)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor AJU tidak boleh kosong.']);
        exit;
    }

    $escAju = $koneksi->real_escape_string($nomorAju);

    // 1. Cek di bc_ceisa_header (+ nama kantor dari bc_ceisa_reff)
    $header = null;
    $qH = $koneksi->query("SELECT h.*, COALESCE(rk.teks, '') AS nama_kantor
                           FROM bc_ceisa_header h
                           LEFT JOIN bc_ceisa_reff rk ON rk.reff = 'KANTOR' AND rk.kode = h.kode_kantor
                           WHERE h.nomor_aju = '$escAju'
                           LIMIT 1");
    if ($qH && $rowH = $qH->fetch_assoc()) {
        $header = $rowH;
    }
    $foundCeisa = !empty($header);

    // Cek juga metadata portal di bc_ceisa_data (untuk idHeader & SPPD/respon)
    $ceisaMeta = null;
    $qMeta = $koneksi->query("SELECT * FROM bc_ceisa_data WHERE nomorAju = '$escAju' LIMIT 1");
    if ($qMeta && $rowM = $qMeta->fetch_assoc()) {
        $ceisaMeta = $rowM;
    }

    // 1b. Ambil entitas dari bc_ceisa_entitas
    $entities = [];
    $qEnt = $koneksi->query("SELECT e.*, COALESCE(re.teks, '') AS jenis_entitas_teks
                             FROM bc_ceisa_entitas e
                             LEFT JOIN bc_ceisa_reff re ON re.reff = 'ENTITAS' AND re.kode = e.kode_entitas
                             WHERE e.nomor_aju = '$escAju'
                             ORDER BY e.seri ASC");
    if ($qEnt) {
        while ($er = $qEnt->fetch_assoc()) {
            $entities[] = $er;
        }
    }

    // 2. Cek Dokumen Lampiran di bc_ceisa_dokumen (+ join bc_ceisa_reff DOKUMEN)
    $docs = [];
    $qD = $koneksi->query("SELECT d.*, COALESCE(r.teks, '') AS nama_dokumen
                           FROM bc_ceisa_dokumen d
                           LEFT JOIN bc_ceisa_reff r ON r.reff = 'DOKUMEN' AND r.kode = d.kode_dokumen
                           WHERE d.nomor_aju = '$escAju'
                           ORDER BY d.seri ASC");
    if ($qD) {
        while ($d = $qD->fetch_assoc()) {
            $docs[] = $d;
        }
    }

    // 3. Cek Barang di bc_ceisa_barang / bc_ceisa_bahanbaku
    $ceisaItems = [];
    $qB = $koneksi->query("SELECT * FROM bc_ceisa_barang WHERE nomor_aju = '$escAju' ORDER BY seri_barang");
    if ($qB) {
        while ($b = $qB->fetch_assoc()) {
            $ceisaItems[] = $b;
        }
    }
    if (empty($ceisaItems)) {
        $qBB = $koneksi->query("SELECT * FROM bc_ceisa_bahanbaku WHERE nomor_aju = '$escAju' ORDER BY seri_bahan_baku");
        if ($qBB) {
            while ($bb = $qBB->fetch_assoc()) {
                $ceisaItems[] = $bb;
            }
        }
    }

    // 4. Cek Respon di bc_ceisa_respons (+ fallback bc_ceisa_data & bc_ceisa_status)
    $responses = [];
    $qR = $koneksi->query("SELECT r.*, COALESCE(rr.teks, '') AS nama_respon
                           FROM bc_ceisa_respons r
                           LEFT JOIN bc_ceisa_reff rr ON rr.reff = 'RESPON' AND rr.kode = r.kode_respon
                           WHERE r.nomor_aju = '$escAju'
                           ORDER BY r.tanggal_respon DESC");
    if ($qR) {
        while ($r = $qR->fetch_assoc()) {
            $responses[] = $r;
        }
    }
    if (empty($responses) && $ceisaMeta && (!empty($ceisaMeta['nomorRespon']) || !empty($ceisaMeta['namaRespon']))) {
        $responses[] = [
            'waktu_respon'   => $ceisaMeta['tanggalRespon'] ?? '',
            'kode_respon'    => $ceisaMeta['kodeProses'] ?? '-',
            'nama_respon'    => $ceisaMeta['namaRespon'] ?? ($ceisaMeta['namaProses'] ?? 'RESPON'),
            'nomor_respon'   => $ceisaMeta['nomorRespon'] ?? '-',
            'tanggal_respon' => !empty($ceisaMeta['tanggalRespon']) ? substr($ceisaMeta['tanggalRespon'], 0, 10) : '-',
            'keterangan'     => trim(($ceisaMeta['namaProses'] ?? '') . (!empty($ceisaMeta['kodeJalur']) ? ' | Jalur ' . $ceisaMeta['kodeJalur'] : '')),
            'pdf'            => $ceisaMeta['pdf'] ?? ''
        ];
    }

    // 5. Selalu ambil juga semua item dari bc_1ab2 sebagai referensi / fallback
    $items1ab2 = [];
    $q1ab2 = $koneksi->query("SELECT * FROM bc_1ab2 WHERE NOMOR_AJU = '$escAju' ORDER BY SERI_BARANG, ID_HEADER");
    if ($q1ab2) {
        while ($it = $q1ab2->fetch_assoc()) {
            $items1ab2[] = $it;
        }
    }

    // Lengkapi field header CEISA dari entitas, bc_ceisa_data, bc_ceisa_dokumen, dan bc_1ab2
    if ($header) {
        if (empty($header['nomor_daftar']) && !empty($ceisaMeta['nomorDaftar'])) $header['nomor_daftar'] = $ceisaMeta['nomorDaftar'];
        if (empty($header['tanggal_daftar']) && !empty($ceisaMeta['tanggalDaftar'])) $header['tanggal_daftar'] = $ceisaMeta['tanggalDaftar'];
        if (empty($header['kantor_pabean'])) {
            $kKode = trim((string)($header['kode_kantor'] ?? ($ceisaMeta['kodeKantor'] ?? '')));
            $kNama = trim((string)($header['nama_kantor'] ?? ($ceisaMeta['namaKantorPendek'] ?? '')));
            $header['kantor_pabean'] = trim($kKode . ($kNama !== '' ? " - $kNama" : ''));
        }
        $header['berat_bersih'] = $header['netto'] ?? 0;
        $header['berat_kotor']  = $header['bruto'] ?? 0;

        $kodeDokStr = strtoupper(trim((string)($header['kode_dokumen'] ?? '')));
        $entByCode = [];
        foreach ($entities as $ent) {
            $ke = trim((string)($ent['kode_entitas'] ?? ''));
            $entName = trim((string)($ent['nama_entitas'] ?? ''));
            if ($ke !== '' && $entName !== '' && !isset($entByCode[$ke])) {
                $entByCode[$ke] = $entName;
            }
            if ($ke === '4' && $entName !== '' && empty($header['nama_ppjk'])) {
                $header['nama_ppjk'] = $entName;
            }
        }
        $isBc27Doc = ($kodeDokStr === '27' || $kodeDokStr === '27IN');
        $isOutDoc  = in_array($kodeDokStr, ['25', '26', '261', '30', '33', '41'], true);
        if ($isBc27Doc) {
            $senderPrio   = ['9', '5', '3', '7', '2'];
            $receiverPrio = ['8'];
        } elseif ($isOutDoc) {
            $senderPrio   = ['3', '2', '7'];
            $receiverPrio = ['8', '6'];
        } else {
            $senderPrio   = ['5', '9', '6', '10'];
            $receiverPrio = ['3', '1', '7', '8'];
        }
        foreach ($senderPrio as $sk) {
            if (empty($header['nama_pengirim']) && !empty($entByCode[$sk])) {
                $header['nama_pengirim'] = $entByCode[$sk];
                break;
            }
        }
        foreach ($receiverPrio as $rk) {
            if (empty($header['nama_penerima']) && !empty($entByCode[$rk])) {
                $header['nama_penerima'] = $entByCode[$rk];
                break;
            }
        }
        if (!empty($items1ab2[0])) {
            $f1 = $items1ab2[0];
            if (empty($header['nomor_daftar']))   $header['nomor_daftar'] = $f1['NOMOR_DAFTAR'];
            if (empty($header['tanggal_daftar'])) $header['tanggal_daftar'] = $f1['TANGGAL_DAFTAR'];
            if (empty($header['nama_pengirim']))  $header['nama_pengirim'] = ($f1['AB'] === 'A') ? $f1['NAMA_BS'] : 'PT FRAMAS INDONESIA';
            if (empty($header['nama_penerima']))  $header['nama_penerima'] = ($f1['AB'] === 'B') ? $f1['NAMA_BS'] : 'PT FRAMAS INDONESIA';
            if (empty($header['nomor_bukti']))    $header['nomor_bukti'] = $f1['NO_BUKTI'];
            if (empty($header['invoice']))        $header['invoice'] = $f1['INVOICE'];
            if (empty($header['sj']))             $header['sj'] = $f1['SJ'];
            if (empty($header['ab']))             $header['ab'] = $f1['AB'];
        }
        foreach ($docs as $dk) {
            if (($dk['kode_dokumen'] ?? '') === '380' && empty($header['nomor_bukti'])) {
                $header['nomor_bukti'] = $dk['nomor_dokumen'];
            }
        }
    } elseif (!empty($items1ab2)) {
        // Fallback header dari record bc_1ab2 + bc_ceisa_data
        $first = $items1ab2[0];
        $kKode = trim((string)($ceisaMeta['kodeKantor'] ?? ''));
        $kNama = trim((string)($ceisaMeta['namaKantorPendek'] ?? ''));
        $header = [
            'nomor_aju'        => $nomorAju,
            'kode_dokumen'     => $first['BC'],
            'nomor_daftar'     => $first['NOMOR_DAFTAR'] ?: ($ceisaMeta['nomorDaftar'] ?? ''),
            'tanggal_daftar'   => $first['TANGGAL_DAFTAR'] ?: ($ceisaMeta['tanggalDaftar'] ?? ''),
            'kantor_pabean'    => trim($kKode . ($kNama !== '' ? " - $kNama" : '')),
            'nama_pengirim'    => ($first['AB'] === 'A') ? $first['NAMA_BS'] : 'PT FRAMAS INDONESIA',
            'nama_penerima'    => ($first['AB'] === 'B') ? $first['NAMA_BS'] : 'PT FRAMAS INDONESIA',
            'nomor_bukti'      => $first['NO_BUKTI'],
            'tanggal_bukti'    => $first['TGL_BUKTI'],
            'sj'               => $first['SJ'],
            'invoice'          => $first['INVOICE'],
            'cmp_id'           => $first['cmp_id'],
            'ab'               => $first['AB'],
            'is_historical'    => true
        ];
    }

    // 6. Kumpulkan Nomor PO (Prioritas dari lampiran CEISA, lalu fallback ke Winline ERP)
    $poList = [];
    $seenPoKey = [];
    foreach ($docs as $dk) {
        $kd = trim((string)($dk['kode_dokumen'] ?? ''));
        $nd = trim((string)($dk['nomor_dokumen'] ?? ''));
        if ($nd !== '' && (in_array($kd, ['315', '911'], true) || stripos($nd, 'PO') === 0)) {
            $seenPoKey[$nd] = true;
            $poList[] = [
                'po_number' => $nd,
                'idn_no'    => '',
                'idn_dt'    => $dk['tanggal_dokumen'] ?? '',
                'source'    => 'CEISA',
                'items'     => []
            ];
        }
    }
    if (!empty($items1ab2[0])) {
        foreach ([$items1ab2[0]['NO_BUKTI'] ?? '', $items1ab2[0]['SJ'] ?? '', $items1ab2[0]['INVOICE'] ?? ''] as $candPo) {
            $candPo = trim((string)$candPo);
            if ($candPo !== '' && stripos($candPo, 'PO') === 0 && !isset($seenPoKey[$candPo])) {
                $seenPoKey[$candPo] = true;
                $poList[] = ['po_number' => $candPo, 'idn_no' => '', 'idn_dt' => '', 'source' => 'BC_1AB2', 'items' => []];
            }
        }
    }
    if (empty($poList) && $header) {
        $winlinePos = lookupWinlinePoForAju($koneksi, $header, $ceisaItems, $items1ab2, $docs);
        foreach ($winlinePos as $wp) {
            $poList[] = $wp;
        }
    }

    echo json_encode([
        'status'         => 'OK',
        'found_ceisa'    => $foundCeisa,
        'has_id_header'  => !empty($ceisaMeta['idHeader']),
        'id_header'      => $ceisaMeta['idHeader'] ?? '',
        'header'         => $header,
        'entities'       => $entities,
        'documents'      => $docs,
        'ceisa_items'    => $ceisaItems,
        'bc1ab2_items'   => $items1ab2,
        'responses'      => $responses,
        'po_numbers'     => $poList
    ]);
    exit;
}

// =========================================================================
// 22. AJAX: CEK REKONSILIASI IDN (INBOUND) / DN (OUTBOUND) KE WINLINE ERP
// =========================================================================
if ($action === 'check_item_idn_dn') {
    header('Content-Type: application/json; charset=utf-8');
    require_once __DIR__ . '/winline_helper.php';

    $nomorAju    = trim($_REQUEST['nomor_aju'] ?? '');
    $kodeBarang  = trim($_REQUEST['kode_barang'] ?? '');
    $ab          = strtoupper(trim($_REQUEST['ab'] ?? ''));
    $noBukti     = trim($_REQUEST['no_bukti'] ?? '');
    $sj          = trim($_REQUEST['sj'] ?? '');
    $invoice     = trim($_REQUEST['invoice'] ?? '');
    $nomorDaftar = trim($_REQUEST['nomor_daftar'] ?? '');
    $tglDaftar   = trim($_REQUEST['tanggal_daftar'] ?? '');
    $qtyBc       = (float)($_REQUEST['qty'] ?? 0);
    $dokCol      = trim($_REQUEST['dok'] ?? '');

    $wConn = getWinlineDb();
    if (!$wConn) {
        echo json_encode([
            'status'  => 'ERROR',
            'message' => 'Tidak dapat tersambung ke database SQL Server Winline ERP.'
        ]);
        exit;
    }

    $cleanKode = preg_replace('/-(MWHS|MTNC|MIX|OLD|WHS|398W|SAMPLE).*$/i', '', $kodeBarang);

    // =====================================================================
    // KASUS 1: DOKUMEN MASUK (AB = 'A') -> CEK IDN
    // =====================================================================
    if ($ab === 'A') {
        $poList = [];
        if (!empty($nomorAju)) {
            $escAju = $koneksi->real_escape_string($nomorAju);
            $qPo = $koneksi->query("SELECT nomor_dokumen FROM bc_ceisa_dokumen WHERE nomor_aju = '$escAju' AND (kode_dokumen = '315' OR nomor_dokumen LIKE 'PO%')");
            if ($qPo) {
                while ($poRow = $qPo->fetch_assoc()) {
                    $cleanPo = preg_replace('/[^A-Za-z0-9]/', '', strtoupper($poRow['nomor_dokumen']));
                    if (!empty($cleanPo)) $poList[] = $cleanPo;
                }
            }
        }
        if (stripos($noBukti, 'PO') === 0) {
            $cleanPo = preg_replace('/[^A-Za-z0-9]/', '', strtoupper($noBukti));
            if (!empty($cleanPo) && !in_array($cleanPo, $poList, true)) $poList[] = $cleanPo;
        }

        $rangeDays = max(0, min(90, (int)($_REQUEST['range_days'] ?? 30)));
        $refDate = !empty($tglDaftar) ? date('Y-m-d', strtotime($tglDaftar)) : date('Y-m-d');
        $dateFrom = date('Y-m-d', strtotime("$refDate -$rangeDays days"));
        $dateTo   = date('Y-m-d', strtotime("$refDate +$rangeDays days"));

        $matchedIdn = null;
        $matchType = 'NONE';

        // 1. Jika di kolom DOK sudah ada IDN / DNS
        if (!empty($dokCol) && (stripos($dokCol, 'IDN') === 0 || stripos($dokCol, 'DNS') === 0)) {
            $sqlD = "SELECT TOP 1 
                CONVERT(varchar(10), t025.c029, 20) AS idn_dt, 
                t025.c045 AS dn_no, 
                t025.c044 AS po_number, 
                t025.c004 AS supplier_name, 
                t026.c003 AS item_code, 
                t026.c004 AS item_name,
                t026.c005 AS qty 
            FROM cwldata..t025 t025, cwldata..t026 t026 
            WHERE t025.c021 = t026.c044 AND t025.c022 = t026.c045 
              AND t025.c045 = ? AND t026.c003 <> 'TEXT'";
            $stD = sqlsrv_query($wConn, $sqlD, [$dokCol]);
            if ($stD && $rowD = sqlsrv_fetch_array($stD, SQLSRV_FETCH_ASSOC)) {
                $matchedIdn = $rowD;
                $matchType = 'EXISTING_DOK';
            }
        }

        // 2. Cari berdasarkan DN / No Bukti jika berawalan IDN atau DNS
        if (!$matchedIdn && (!empty($noBukti) || !empty($sj) || !empty($invoice))) {
            $searchDns = array_filter([$noBukti, $sj, $invoice], function($x) {
                return !empty($x) && (stripos($x, 'IDN') === 0 || stripos($x, 'DNS') === 0);
            });
            foreach ($searchDns as $sdn) {
                $sqlDn = "SELECT TOP 1 
                    CONVERT(varchar(10), t025.c029, 20) AS idn_dt, 
                    t025.c045 AS dn_no, 
                    t025.c044 AS po_number, 
                    t025.c004 AS supplier_name, 
                    t026.c003 AS item_code, 
                    t026.c004 AS item_name,
                    t026.c005 AS qty 
                FROM cwldata..t025 t025, cwldata..t026 t026 
                WHERE t025.c021 = t026.c044 AND t025.c022 = t026.c045 
                  AND t025.c045 = ? AND t026.c003 <> 'TEXT'";
                $stDn = sqlsrv_query($wConn, $sqlDn, [$sdn]);
                if ($stDn && $rowDn = sqlsrv_fetch_array($stDn, SQLSRV_FETCH_ASSOC)) {
                    $matchedIdn = $rowDn;
                    $matchType = 'EXACT_DN_NUMBER';
                    break;
                }
            }
        }

        // 3. Cari berdasarkan PO
        if (!$matchedIdn && !empty($poList)) {
            foreach ($poList as $po) {
                $sqlPo = "SELECT TOP 1 
                    CONVERT(varchar(10), t025.c029, 20) AS idn_dt, 
                    t025.c045 AS dn_no, 
                    t025.c044 AS po_number, 
                    t025.c004 AS supplier_name, 
                    t026.c003 AS item_code, 
                    t026.c004 AS item_name, 
                    t026.c005 AS qty 
                FROM cwldata..t025 t025, cwldata..t026 t026 
                WHERE t025.c021 = t026.c044 AND t025.c022 = t026.c045 
                  AND (REPLACE(REPLACE(t025.c044, '-', ''), ' ', '') = ? OR t025.c044 LIKE ?)
                  AND (t026.c003 LIKE ? OR t026.c003 LIKE ?)
                  AND t026.c003 <> 'TEXT'";
                $stPo = sqlsrv_query($wConn, $sqlPo, [$po, "%$po%", $kodeBarang . '%', $cleanKode . '%']);
                if ($stPo && $rowPo = sqlsrv_fetch_array($stPo, SQLSRV_FETCH_ASSOC)) {
                    $matchedIdn = $rowPo;
                    $matchType = 'PO_AND_ITEM_MATCH';
                    break;
                }
            }
        }

        // 4. Cari berdasarkan Item Code & Rentang Tanggal
        if (!$matchedIdn) {
            $sqlItem = "SELECT TOP 1 
                CONVERT(varchar(10), t025.c029, 20) AS idn_dt, 
                t025.c045 AS dn_no, 
                t025.c044 AS po_number, 
                t025.c004 AS supplier_name, 
                t026.c003 AS item_code, 
                t026.c004 AS item_name, 
                t026.c005 AS qty 
            FROM cwldata..t025 t025, cwldata..t026 t026 
            WHERE t025.c021 = t026.c044 AND t025.c022 = t026.c045 
              AND t025.c029 BETWEEN ? AND ?
              AND (t026.c003 = ? OR t026.c003 LIKE ?)
              AND (LEFT(t025.c045, 3) = 'IDN' OR LEFT(t025.c045, 3) = 'DNS')
              AND t026.c003 <> 'TEXT'
            ORDER BY ABS(t026.c005 - ?) ASC, t025.c029 DESC";
            $stItem = sqlsrv_query($wConn, $sqlItem, [$dateFrom, $dateTo, $kodeBarang, $cleanKode . '%', $qtyBc]);
            if ($stItem && $rowItem = sqlsrv_fetch_array($stItem, SQLSRV_FETCH_ASSOC)) {
                $matchedIdn = $rowItem;
                $matchType = 'ITEM_DATE_MATCH';
            }
        }

        if ($matchedIdn) {
            $matchedQty = (float)($matchedIdn['qty'] ?? 0);
            $diffQty = round(abs($qtyBc - $matchedQty), 4);
            $isQtyMatch = ($diffQty < 0.001);

            echo json_encode([
                'status'        => 'OK',
                'direction'     => 'INBOUND',
                'found'         => true,
                'match_type'    => $matchType,
                'dn_no'         => trim($matchedIdn['dn_no']),
                'delivery_dt'   => trim($matchedIdn['idn_dt']),
                'po_number'     => trim($matchedIdn['po_number']),
                'partner_name'  => trim($matchedIdn['supplier_name']),
                'item_code'     => trim($matchedIdn['item_code']),
                'item_name'     => trim($matchedIdn['item_name']),
                'qty_erp'       => $matchedQty,
                'qty_bc'        => $qtyBc,
                'qty_diff'      => $diffQty,
                'is_qty_match'  => $isQtyMatch,
                'range_days'    => $rangeDays,
                'date_from'     => $dateFrom,
                'date_to'       => $dateTo,
                'details'       => [$matchedIdn]
            ]);
        } else {
            echo json_encode([
                'status'        => 'OK',
                'direction'     => 'INBOUND',
                'found'         => false,
                'range_days'    => $rangeDays,
                'date_from'     => $dateFrom,
                'date_to'       => $dateTo,
                'message'       => "Tidak ditemukan dokumen IDN untuk kode '$kodeBarang' pada rentang toleransi ± $rangeDays hari ($dateFrom s/d $dateTo) di sekitar tanggal $refDate."
            ]);
        }
        exit;
    }

    // =====================================================================
    // KASUS 2: DOKUMEN KELUAR (AB = 'B') -> CEK DN / PUR_ORDER2CASH
    // =====================================================================
    if ($ab === 'B') {
        $matchedDn = null;
        $matchType = 'NONE';
        $dnDetails = [];

        $rawTokens = array_filter(preg_split('/[\r\n,;\/|\s]+/', "$noBukti $sj $invoice"));

        // 1. Cari di pur_order2cash_sales berdasarkan nomor_aju atau nomor_daftar
        if (!empty($nomorAju) || !empty($nomorDaftar)) {
            $sqlS = "SELECT TOP 1 
                dn_no, inv_no, delivery_dt, customer, nomor_aju, nomor_daftar, 
                sppb, custom_conform, custom_date, driver, truck_no, category 
            FROM pur_order2cash_sales WITH (NOLOCK) 
            WHERE (nomor_aju = ? AND nomor_aju != '') OR (nomor_daftar = ? AND nomor_daftar != '')";
            $stS = sqlsrv_query($wConn, $sqlS, [$nomorAju, $nomorDaftar]);
            if ($stS && $rS = sqlsrv_fetch_array($stS, SQLSRV_FETCH_ASSOC)) {
                $matchedDn = $rS;
                $matchType = 'ORDER2CASH_AJU_MATCH';
            }
        }

        // 2. Cari di pur_order2cash_sales berdasarkan kandidat dn_no / inv_no
        if (!$matchedDn && !empty($rawTokens)) {
            foreach ($rawTokens as $tok) {
                $tok = trim($tok);
                if (strlen($tok) < 3) continue;
                $sqlTok = "SELECT TOP 1 
                    dn_no, inv_no, delivery_dt, customer, nomor_aju, nomor_daftar, 
                    sppb, custom_conform, custom_date, driver, truck_no, category 
                FROM pur_order2cash_sales WITH (NOLOCK) 
                WHERE dn_no = ? OR inv_no = ? OR dn_no LIKE ? OR inv_no LIKE ?";
                $stTok = sqlsrv_query($wConn, $sqlTok, [$tok, $tok, "%$tok%", "%$tok%"]);
                if ($stTok && $rTok = sqlsrv_fetch_array($stTok, SQLSRV_FETCH_ASSOC)) {
                    $matchedDn = $rTok;
                    $matchType = 'ORDER2CASH_DOC_NUMBER';
                    break;
                }
            }
        }

        // Ambil item details dari pur_order2cash_detail jika sales matched
        if ($matchedDn) {
            $targetDn = trim($matchedDn['dn_no']);
            $targetInv = trim($matchedDn['inv_no']);
            $sqlDtl = "SELECT 
                delivery_dt, nomor_daftar, order_no, dn_no, inv_no, oc_number, 
                supplier_name, seq, item_code, item_name, color, size, qty, uom, price 
            FROM pur_order2cash_detail WITH (NOLOCK) 
            WHERE dn_no = ? OR inv_no = ?
            ORDER BY seq ASC";
            $stDtl = sqlsrv_query($wConn, $sqlDtl, [$targetDn, $targetInv]);
            if ($stDtl) {
                while ($rd = sqlsrv_fetch_array($stDtl, SQLSRV_FETCH_ASSOC)) {
                    $dnDetails[] = [
                        'item_code' => trim($rd['item_code'] ?? ''),
                        'item_name' => trim($rd['item_name'] ?? ''),
                        'color'     => trim($rd['color'] ?? ''),
                        'size'      => trim($rd['size'] ?? ''),
                        'qty'       => (float)($rd['qty'] ?? 0),
                        'uom'       => trim($rd['uom'] ?? ''),
                        'price'     => (float)($rd['price'] ?? 0)
                    ];
                }
            }
        }

        // 3. Fallback: Cari di Winline t025/t026 jika belum ditemukan di pur_order2cash
        if (!$matchedDn && !empty($rawTokens)) {
            foreach ($rawTokens as $tok) {
                $sqlW = "SELECT TOP 1 
                    CONVERT(varchar(10), t025.c029, 20) AS delivery_dt, 
                    t025.c045 AS dn_no, 
                    t025.c044 AS po_number, 
                    t025.c004 AS customer, 
                    t026.c003 AS item_code, 
                    t026.c004 AS item_name, 
                    t026.c005 AS qty 
                FROM cwldata..t025 t025, cwldata..t026 t026 
                WHERE t025.c021 = t026.c044 AND t025.c022 = t026.c045 
                  AND (t025.c045 = ? OR t025.c045 LIKE ?)";
                $stW = sqlsrv_query($wConn, $sqlW, [$tok, "%$tok%"]);
                if ($stW && $rW = sqlsrv_fetch_array($stW, SQLSRV_FETCH_ASSOC)) {
                    $matchedDn = [
                        'dn_no'          => $rW['dn_no'],
                        'inv_no'         => '',
                        'delivery_dt'    => $rW['delivery_dt'],
                        'customer'       => $rW['customer'],
                        'nomor_aju'      => '',
                        'nomor_daftar'   => '',
                        'sppb'           => '',
                        'custom_conform' => '',
                        'category'       => 'Winline T025'
                    ];
                    $dnDetails[] = [
                        'item_code' => trim($rW['item_code']),
                        'item_name' => trim($rW['item_name']),
                        'qty'       => (float)$rW['qty'],
                        'uom'       => '',
                        'price'     => 0
                    ];
                    $matchType = 'WINLINE_T025_MATCH';
                    break;
                }
            }
        }

        if ($matchedDn) {
            $totalErpItemQty = 0;
            $matchedLines = [];
            foreach ($dnDetails as $d) {
                $c = $d['item_code'];
                if ($c === $kodeBarang || stripos($c, $kodeBarang) === 0 || stripos($c, $cleanKode) === 0) {
                    $totalErpItemQty += $d['qty'];
                    $matchedLines[] = $d;
                }
            }
            if (empty($matchedLines)) {
                $matchedLines = $dnDetails;
                foreach ($dnDetails as $d) $totalErpItemQty += $d['qty'];
            }

            $diffQty = round(abs($qtyBc - $totalErpItemQty), 4);
            $delivDt = is_a($matchedDn['delivery_dt'] ?? null, 'DateTime') ? $matchedDn['delivery_dt']->format('Y-m-d') : trim($matchedDn['delivery_dt'] ?? '');

            echo json_encode([
                'status'        => 'OK',
                'direction'     => 'OUTBOUND',
                'found'         => true,
                'match_type'    => $matchType,
                'dn_no'         => trim($matchedDn['dn_no'] ?? ''),
                'inv_no'        => trim($matchedDn['inv_no'] ?? ''),
                'delivery_dt'   => $delivDt,
                'partner_name'  => trim($matchedDn['customer'] ?? ''),
                'sppb'          => trim($matchedDn['sppb'] ?? ''),
                'custom_conform'=> trim($matchedDn['custom_conform'] ?? ''),
                'driver'        => trim($matchedDn['driver'] ?? ''),
                'truck_no'      => trim($matchedDn['truck_no'] ?? ''),
                'category'      => trim($matchedDn['category'] ?? ''),
                'qty_erp'       => $totalErpItemQty,
                'qty_bc'        => $qtyBc,
                'qty_diff'      => $diffQty,
                'is_qty_match'  => ($diffQty < 0.001),
                'details'       => $matchedLines,
                'all_details'   => $dnDetails
            ]);
        } else {
            echo json_encode([
                'status'        => 'OK',
                'direction'     => 'OUTBOUND',
                'found'         => false,
                'message'       => "Tidak ditemukan rekonsiliasi DN di pur_order2cash_sales untuk AJU '$nomorAju' / Dokumen '$noBukti'."
            ]);
        }
        exit;
    }

    echo json_encode(['status' => 'ERROR', 'message' => "Arah dokumen tidak valid: '$ab' (Harus 'A' untuk Masuk atau 'B' untuk Keluar)."]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Master Data Barang<?= $isAdmin ? ' (bc_material)' : '' ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <script>
        window.caughtErrors = [];
        window.onerror = function(m, u, l, c, e) {
            window.caughtErrors.push({msg: m, line: l, col: c, stack: e ? e.stack : ''});
            console.error('PAGE_ERROR:', m, l, c);
        };
        (function() {
            var urlParams = new URLSearchParams(window.location.search);
            var theme = urlParams.get('theme') || localStorage.getItem('ceisa_theme') || 'light';
            document.documentElement.setAttribute('data-theme', theme);
            document.documentElement.style.colorScheme = theme;
        })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&family=Source+Sans+Pro:wght@300;400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="/assets/ant_grid.css?v=<?= @filemtime(__DIR__ . '/assets/ant_grid.css') ?: '1' ?>">
    <script src="/assets/sweetalert2.all.min.js"></script>
    <script src="/assets/sweetalert-theme.js"></script>
    <script src="/assets/xlsx.full.min.js"></script>
    <script src="/assets/ant_grid.js?v=<?= @filemtime(__DIR__ . '/assets/ant_grid.js') ?: '1' ?>"></script>
    <style>
        :root, html[data-theme='light'], body[data-theme='light'] {
            --bg-base: #f0f2f5;
            --bg-card: #ffffff;
            --border-color: #e8e8e8;
            --text-main: #262626;
            --text-muted: #8c8c8c;
            --primary: #1890ff;
            --primary-hover: #40a9ff;
            --success: #52c41a;
            --warning: #faad14;
            --danger: #ff4d4f;
            --table-hover: #f0f7ff;
            --table-head-bg: #fafafa;
            --bg-input: #ffffff;
            --border-input: #d9d9d9;
            color-scheme: light;
        }
        [data-theme='dark'], html[data-theme='dark'], body[data-theme='dark'] {
            --bg-base: #141414;
            --bg-card: #1f1f1f;
            --border-color: #303030;
            --text-main: rgba(255, 255, 255, 0.85);
            --text-muted: rgba(255, 255, 255, 0.45);
            --primary: #177ddc;
            --primary-hover: #1890ff;
            --success: #49aa19;
            --warning: #d89614;
            --danger: #a61d24;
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
        [data-theme='dark'] .alert-card, [data-theme='dark'] div[style*="background:#fff"] {
            background: #222 !important;
            border-color: #444 !important;
            color: var(--text-main) !important;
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
        .ant-card-title { font-size: 12px; font-weight: 600; color: var(--text-main); display: flex; align-items: center; gap: 6px; }
        .ant-toolbar { display: flex; align-items: center; gap: 4px; flex-wrap: wrap; }
        .ant-btn {
            font-family: inherit; font-size: 10px; height: 22px; padding: 0 7px; border-radius: 2px;
            border: 1px solid var(--border-color); background: var(--bg-card); color: var(--text-main);
            cursor: pointer; display: inline-flex; align-items: center; gap: 4px; font-weight: 500; line-height: 1.4;
            transition: all .2s;
        }
        .ant-btn:hover { border-color: var(--primary); color: var(--primary); }
        .ant-btn-primary { background: var(--primary); color: #fff; border-color: var(--primary); }
        .ant-btn-primary:hover { background: var(--primary-hover); border-color: var(--primary-hover); color:#fff; }
        .ant-btn-success { background: var(--success); color: #fff; border-color: var(--success); }
        .ant-btn-success:hover { background: #49ad16; border-color: #49ad16; color:#fff; }
        .ant-btn-sm { height: 18px; padding: 0 5px; font-size: 9px; border-radius: 2px; }
        
        .ant-dropdown-menu {
            transition: all 0.15s ease-in-out;
            box-shadow: 0 6px 16px rgba(0, 0, 0, 0.12), 0 3px 6px -4px rgba(0, 0, 0, 0.12);
        }
        .ant-dropdown-item {
            cursor: pointer;
            transition: background 0.15s, color 0.15s;
        }
        .ant-dropdown-item:hover {
            background: rgba(24, 144, 255, 0.08) !important;
            color: var(--primary) !important;
        }
        [data-theme="dark"] .ant-dropdown-item:hover {
            background: rgba(255, 255, 255, 0.08) !important;
            color: var(--primary) !important;
        }
        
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
        .filter-panel label { font-size: 9px; font-weight: 600; text-transform: uppercase; color: var(--text-muted); }
        .form-control {
            font-family: inherit; font-size: 9.5px; height: 22px; padding: 1px 6px; border-radius: 2px;
            border: 1px solid var(--border-color); background: var(--bg-card); color: var(--text-main); outline: none;
        }
        .form-control:focus { border-color: var(--primary); }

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
            position: relative;
        }
        .kpi-container .kpi-badge:hover {
            border-color: var(--primary);
            background: rgba(24, 144, 255, 0.08);
            transform: translateY(-1px);
            box-shadow: 0 2px 5px rgba(0,0,0,0.06);
        }
        .kpi-container .kpi-badge:active {
            transform: translateY(0);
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
            color: inherit;
            margin-left: 2px;
        }
        html[data-theme="dark"] .kpi-container .kpi-badge {
            background: #1f1f1f;
            border-color: #303030;
        }
        html[data-theme="dark"] .kpi-container .kpi-badge:hover {
            border-color: #177ddc;
            background: rgba(23, 125, 220, 0.15);
        }
        html[data-theme="dark"] .kpi-container .kpi-badge.active {
            border-color: #177ddc !important;
            background: rgba(23, 125, 220, 0.25) !important;
            box-shadow: 0 0 0 1.5px #177ddc;
        }
        html[data-theme="dark"] .kpi-container .kpi-badge.active .kpi-title {
            color: #177ddc !important;
        }
        html[data-theme="dark"] .kpi-container .kpi-badge.active::after {
            content: ' \2713';
            color: #177ddc;
        }
        .kpi-badge {
            background: var(--bg-base);
            border: 1px solid var(--border-color);
            border-radius: 3px;
            padding: 2.5px 8px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 9.5px;
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
            user-select: none;
        }
        .kpi-title { font-size: 9px; color: var(--text-muted); font-weight: 600; text-transform: uppercase; }
        .kpi-val { font-size: 11px; font-weight: 700; color: var(--text-main); }

        /* KPI DEPARTEMEN BADGES & HI-LIGHT SELEKSI (COMPACT + COLLAPSIBLE) */
        .kpi-dept-bar {
            display: flex;
            align-items: center;
            gap: 3px;
            margin: 4px 0 8px 0;
            padding: 3.5px 7px;
            background: rgba(0, 0, 0, 0.02);
            border-radius: 5px;
            border: 1px solid var(--border-color);
            flex-wrap: wrap;
        }
        html[data-theme="dark"] .kpi-dept-bar {
            background: rgba(255, 255, 255, 0.03);
        }
        .kpi-dept-bar .kpi-dept-label {
            font-size: 9px;
            font-weight: 700;
            color: var(--text-muted);
            display: inline-flex;
            align-items: center;
            gap: 3px;
            margin-right: 1px;
            white-space: nowrap;
        }
        .kpi-dept-bar .kpi-dept-badge {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 3px;
            padding: 1.5px 4.5px;
            gap: 3px;
            cursor: pointer;
            position: relative;
            transition: all 0.18s ease;
            white-space: nowrap;
        }
        .kpi-dept-bar .kpi-dept-badge .kpi-title {
            font-size: 8.5px;
            line-height: 1.15;
            letter-spacing: -0.1px;
        }
        .kpi-dept-bar .kpi-dept-badge .kpi-val {
            font-size: 10px;
            line-height: 1.15;
        }
        .kpi-dept-badge:hover {
            transform: translateY(-1px);
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.08);
            border-color: var(--primary) !important;
        }
        .kpi-dept-badge.active {
            font-weight: 800 !important;
            border-width: 1.5px !important;
            border-style: solid !important;
            transform: translateY(-1px);
            z-index: 2;
        }
        .kpi-dept-badge.active::after {
            content: ' \2713';
            font-size: 9px;
            font-weight: 900;
            margin-left: 1px;
        }
        .dept-bar-toggle-btn {
            margin-left: auto;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 2px 7px;
            font-size: 9.5px;
            font-weight: 600;
            color: var(--text-muted);
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 3px;
            cursor: pointer;
            white-space: nowrap;
            transition: all 0.15s ease;
        }
        .dept-bar-toggle-btn:hover {
            color: var(--primary);
            border-color: var(--primary);
            background: rgba(24, 144, 255, 0.06);
        }
        .kpi-dept-collapsed-bar {
            display: none;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin: 4px 0 8px 0;
            padding: 3.5px 10px;
            background: rgba(114, 46, 209, 0.04);
            border: 1px solid var(--border-color);
            border-radius: 5px;
            font-size: 10px;
        }
        html[data-theme="dark"] .kpi-dept-collapsed-bar {
            background: rgba(114, 46, 209, 0.10);
        }

        /* TABLE ROW SELECTION HIGHLIGHT */
        table.ant-grid-table tbody tr.ant-grid-row-selected td,
        .table-responsive table tbody tr.ant-grid-row-selected td {
            background-color: rgba(24, 144, 255, 0.16) !important;
            font-weight: 600;
        }
        html[data-theme="dark"] table.ant-grid-table tbody tr.ant-grid-row-selected td,
        html[data-theme="dark"] .table-responsive table tbody tr.ant-grid-row-selected td {
            background-color: rgba(23, 125, 220, 0.28) !important;
        }

        .table-responsive { max-height: calc(100vh - 170px); overflow: auto; border: 1px solid var(--border-color); border-radius: 3px; }
        .ant-table { width: 100%; border-collapse: collapse; font-size: 10px; text-align: left; }
        .ant-table th {
            position: sticky; top: 0; background: var(--bg-base); border-bottom: 1px solid var(--border-color);
            padding: 4px 6px; font-size: 9.5px; font-weight: 600; white-space: nowrap; z-index: 2;
        }
        .ant-table td { padding: 3px 6px; border-bottom: 1px solid var(--border-color); white-space: nowrap; vertical-align: middle; }
        .ant-table tr:hover td { background-color: var(--table-hover); }
        .tag-badge { display: inline-block; padding: 1px 5px; border-radius: 2px; font-size: 9px; font-weight: 600; }
        .tag-blue { background: rgba(24, 144, 255, 0.12); color: var(--primary); }
        .input-error { border: 1.5px solid #ff4d4f !important; background: #fff2f0 !important; }
        .ant-badge { display: inline-flex; align-items: center; gap: 3px; font-size: 9px; font-weight: 600; padding: 1px 6px; border-radius: 2px; }

        /* Modal */
        .modal {
            display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(0,0,0,0.45); z-index: 1000005; align-items: center; justify-content: center;
        }
        .swal2-container {
            z-index: 2000000 !important;
        }
        .modal-content {
            background: var(--bg-card); border: 1px solid var(--border-color); border-radius: 4px;
            width: 90%; max-width: 760px; max-height: 90vh; display: flex; flex-direction: column;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
        }
        .modal-header { padding: 8px 12px; border-bottom: 1px solid var(--border-color); display: flex; align-items: center; justify-content: space-between; font-size: 11.5px; font-weight: 600; }
        .modal-body { padding: 10px 14px; overflow-y: auto; flex: 1; }
        .modal-footer { padding: 6px 12px; border-top: 1px solid var(--border-color); display: flex; justify-content: flex-end; gap: 6px; }
        .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .form-group { display: flex; flex-direction: column; gap: 2px; }
        .form-group label { font-size: 9.5px; font-weight: 600; color: var(--text-muted); }
        .dropzone {
            border: 2px dashed var(--border-color); border-radius: 4px; padding: 18px; text-align: center;
            cursor: pointer; background: var(--bg-base); transition: 0.2s; margin-bottom: 8px; font-size: 10.5px;
        }
        .dropzone:hover { border-color: var(--primary); }
        .merge-chip {
            display: inline-flex; align-items: center; gap: 4px;
            background: rgba(196, 29, 127, 0.1); border: 1px solid rgba(196, 29, 127, 0.3);
            color: #c41d7f; font-family: monospace; font-size: 11px; font-weight: 600;
            padding: 2px 7px; border-radius: 12px;
        }
        .merge-chip i { cursor: pointer; opacity: 0.7; }
        .merge-chip i:hover { opacity: 1; color: #ff4d4f; }
    
        /* Responsive View Switcher */
        .view-mode-btn {
            padding: 4px 10px;
            font-size: 11px;
            border: 1px solid var(--border-color);
            background: var(--bg-card);
            color: var(--text-main);
            border-radius: 4px;
            cursor: pointer;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            text-decoration: none;
        }
        .view-mode-btn:hover {
            border-color: var(--primary);
            color: var(--primary);
        }
        .view-mode-btn.active {
            background: var(--primary);
            color: #fff;
            border-color: var(--primary);
            font-weight: 600;
        }
        .fast-mode-toggle {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 3px 9px;
            font-size: 11px;
            font-weight: 600;
            border-radius: 4px;
            border: 1px solid var(--border-color);
            background: var(--bg-card);
            color: var(--text-main);
            cursor: pointer;
            user-select: none;
            transition: all 0.15s ease;
            margin-bottom: 0;
        }
        .fast-mode-toggle.active {
            background: #fff7e6;
            color: #d46b08;
            border-color: #ffa940;
            box-shadow: 0 0 0 1px rgba(250, 140, 22, 0.25);
        }
        @keyframes matSelDockIn {
            from { opacity: 0; transform: translate(-50%, 14px) scale(0.97); }
            to   { opacity: 1; transform: translate(-50%, 0) scale(1); }
        }
        #materialSelectionBar.mat-sel-bar {
            display: none;
            position: fixed;
            bottom: 20px;
            left: 50%;
            transform: translateX(-50%);
            z-index: 99999;
            align-items: center;
            flex-wrap: nowrap;
            gap: 8px;
            max-width: calc(100vw - 24px);
            overflow-x: auto;
            padding: 8px 12px;
            border-radius: 999px;
            background: rgba(15, 23, 42, 0.92);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            color: #f8fafc;
            border: 1px solid rgba(255, 255, 255, 0.14);
            box-shadow: 0 14px 36px rgba(15, 23, 42, 0.48), 0 0 0 1px rgba(255, 255, 255, 0.06) inset;
            animation: matSelDockIn 0.18s cubic-bezier(0.16, 1, 0.3, 1);
            scrollbar-width: none;
        }
        #materialSelectionBar.mat-sel-bar::-webkit-scrollbar {
            display: none;
        }
        .mat-sel-badge {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            white-space: nowrap;
            flex-shrink: 0;
            padding: 6px 12px;
            border-radius: 999px;
            background: rgba(34, 197, 94, 0.14);
            border: 1px solid rgba(34, 197, 94, 0.34);
            font-size: 11.5px;
            font-weight: 600;
            color: #e2e8f0;
            line-height: 1;
        }
        .mat-sel-badge strong {
            color: #4ade80;
            font-size: 12.5px;
            font-weight: 800;
        }
        .mat-sel-divider {
            width: 1px;
            height: 20px;
            background: rgba(255, 255, 255, 0.14);
            flex-shrink: 0;
        }
        .mat-sel-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            height: 32px;
            padding: 0 14px;
            border-radius: 999px;
            border: 1px solid transparent;
            font-family: inherit;
            font-size: 11.5px;
            font-weight: 600;
            line-height: 1;
            white-space: nowrap;
            flex-shrink: 0;
            color: #ffffff;
            cursor: pointer;
            transition: transform 0.14s ease, box-shadow 0.14s ease, filter 0.14s ease, background 0.14s ease;
        }
        .mat-sel-btn:hover {
            transform: translateY(-1px);
            filter: brightness(1.08);
        }
        .mat-sel-btn:active {
            transform: translateY(0);
        }
        .mat-sel-btn-klas {
            background: linear-gradient(135deg, #7c3aed, #9333ea);
            box-shadow: 0 4px 12px rgba(124, 58, 237, 0.35);
        }
        .mat-sel-btn-dept {
            background: linear-gradient(135deg, #0d9488, #06b6d4);
            box-shadow: 0 4px 12px rgba(13, 148, 136, 0.35);
        }
        .mat-sel-btn-transfer {
            background: linear-gradient(135deg, #ea580c, #f59e0b);
            box-shadow: 0 4px 12px rgba(234, 88, 12, 0.35);
        }
        .mat-sel-btn-merge {
            background: rgba(30, 41, 59, 0.95);
            border-color: rgba(148, 163, 184, 0.28);
            color: #f1f5f9;
        }
        .mat-sel-btn-merge:hover {
            border-color: rgba(244, 114, 182, 0.55);
            background: rgba(51, 65, 85, 0.95);
        }
        .mat-sel-btn-cancel {
            background: rgba(255, 255, 255, 0.08);
            border-color: rgba(255, 255, 255, 0.10);
            color: #cbd5e1;
            padding: 0 11px;
        }
        .mat-sel-btn-cancel:hover {
            background: rgba(239, 68, 68, 0.20);
            border-color: rgba(248, 113, 113, 0.40);
            color: #fecaca;
        }
        .hide-col-kode2 .col-kode2 {
            display: none !important;
        }
        .col-uraian {
            min-width: 120px;
            max-width: 380px;
            white-space: normal !important;
            word-wrap: break-word;
            overflow-wrap: break-word;
            word-break: break-word;
            line-height: 1.35;
            padding-top: 6px !important;
            padding-bottom: 6px !important;
        }

        /* ============================================================ */
        /* MAXIMIZE / RESTORE GRID TABLE STYLING                        */
        /* ============================================================ */
        .material-grid-wrapper {
            position: relative;
            display: flex;
            flex-direction: column;
            margin-top: 8px;
            transition: all 0.2s ease;
        }

        .grid-toolbar-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 6px;
        }

        .material-grid-wrapper.grid-maximized {
            position: fixed !important;
            top: 0 !important;
            left: 0 !important;
            right: 0 !important;
            bottom: 0 !important;
            width: 100vw !important;
            height: 100vh !important;
            max-width: 100vw !important;
            max-height: 100vh !important;
            z-index: 999999 !important;
            background: var(--bg-card) !important;
            padding: 8px 12px !important;
            margin: 0 !important;
            border: none !important;
            border-radius: 0 !important;
            box-shadow: 0 0 35px rgba(0, 0, 0, 0.4) !important;
            display: flex !important;
            flex-direction: column !important;
            box-sizing: border-box !important;
            overflow: hidden !important;
        }

        .material-grid-wrapper.grid-maximized .grid-toolbar-bar {
            flex-shrink: 0 !important;
            padding-bottom: 6px !important;
            margin-bottom: 6px !important;
            border-bottom: 1px solid var(--border-color) !important;
            background: var(--bg-card) !important;
        }

        .material-grid-wrapper.grid-maximized .table-responsive {
            flex: 1 1 auto !important;
            height: calc(100vh - 50px) !important;
            max-height: calc(100vh - 50px) !important;
            overflow: auto !important;
            border: 1px solid var(--border-color) !important;
            border-radius: 4px !important;
            background: var(--bg-card) !important;
        }

        .material-grid-wrapper.grid-maximized .ant-table th {
            position: sticky !important;
            top: 0 !important;
            z-index: 10 !important;
            background: var(--bg-base) !important;
        }

        /* ============================================================ */
        /* FULLSCREEN / GRID OVERLAY LOADER (ANTI-HANG FEEDBACK)        */
        /* ============================================================ */
        #materialLoaderOverlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.38);
            backdrop-filter: blur(2.5px);
            -webkit-backdrop-filter: blur(2.5px);
            z-index: 1000015;
            align-items: center;
            justify-content: center;
        }
        #materialLoaderOverlay.active {
            display: flex;
        }
        .mat-loader-card {
            background: var(--bg-card, #ffffff);
            color: var(--text-main, #1f2937);
            border: 1px solid var(--border-color, #d9d9d9);
            border-radius: 10px;
            padding: 20px 28px;
            min-width: 310px;
            max-width: 90vw;
            box-shadow: 0 12px 36px rgba(0, 0, 0, 0.25);
            text-align: center;
        }
        .mat-loader-spinner {
            width: 40px;
            height: 40px;
            margin: 0 auto 12px auto;
            border: 3.5px solid rgba(24, 144, 255, 0.18);
            border-top-color: #1890ff;
            border-radius: 50%;
            animation: matSpin 0.75s linear infinite;
        }
        @keyframes matSpin {
            to { transform: rotate(360deg); }
        }
        .mat-loader-title {
            font-size: 13px;
            font-weight: 700;
            color: var(--text-heading, #111827);
            margin-bottom: 4px;
        }
        .mat-loader-sub {
            font-size: 11px;
            color: var(--text-muted, #6b7280);
            margin-bottom: 10px;
        }
        .mat-loader-progress-track {
            width: 100%;
            height: 6px;
            background: rgba(0, 0, 0, 0.08);
            border-radius: 99px;
            overflow: hidden;
        }
        .mat-loader-progress-bar {
            height: 100%;
            width: 25%;
            background: linear-gradient(90deg, #1890ff, #52c41a);
            border-radius: 99px;
            transition: width 0.18s ease-out;
        }
</style>
</head>
<body>
    <div class="ant-card">
        <div class="ant-card-head">
            <div class="ant-card-title">
                <i class="fa-solid fa-boxes-stacked" style="color:var(--primary);"></i> Master Data Barang<?= $isAdmin ? ' <span style="font-size:11px; font-weight:normal; opacity:0.8;">(bc_material)</span>' : '' ?>
            </div>
            <div class="ant-toolbar">
                <button type="button" class="ant-btn ant-btn-primary" onclick="openAddModal()">
                    <i class="fa-solid fa-plus"></i> Tambah Item Baru
                </button>
                <!-- DROPDOWN IMPORT DATA BARANG -->
                <div class="ant-dropdown" style="position:relative; display:inline-block;">
                    <button type="button" class="ant-btn ant-btn-success" onclick="toggleImportDropdown(event)" id="btnImportDropdown" style="font-weight:600;">
                        <i class="fa-solid fa-file-import"></i> Import Data Barang <i class="fa-solid fa-caret-down" style="font-size:9px; margin-left:2px;"></i>
                    </button>
                    <div class="ant-dropdown-menu" id="importDropdownMenu" style="display:none; position:absolute; top:calc(100% + 4px); left:0; min-width:245px; background:var(--bg-card); border:1px solid var(--border-color); border-radius:4px; z-index:1050; padding:4px 0;">
                        <a href="javascript:void(0)" class="ant-dropdown-item" onclick="openImportModal(); closeImportDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:var(--text-main); text-decoration:none;">
                            <i class="fa-solid fa-file-excel" style="color:#52c41a; font-size:12px; width:16px; text-align:center;"></i>
                            <div>
                                <div style="font-weight:600;">Import Excel</div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Upload master barang dari template file .xlsx</div>
                            </div>
                        </a>
                        <div style="height:1px; background:var(--border-color); margin:3px 0;"></div>
                        <a href="javascript:void(0)" class="ant-dropdown-item" onclick="openDbImportModal('1ab2'); closeImportDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:var(--text-main); text-decoration:none;">
                            <i class="fa-solid fa-warehouse" style="color:#722ed1; font-size:12px; width:16px; text-align:center;"></i>
                            <div>
                                <div style="font-weight:600;">Import IT Inventory<?= $isAdmin ? ' <span style="font-size:9px; font-weight:normal; opacity:0.8;">(bc_1ab2)</span>' : '' ?></div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Tarik barang unik dari mutasi transaksi IT Inventory</div>
                            </div>
                        </a>
                        <div style="height:1px; background:var(--border-color); margin:3px 0;"></div>
                        <a href="javascript:void(0)" class="ant-dropdown-item" onclick="openDbImportModal('staging'); closeImportDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:var(--text-main); text-decoration:none;">
                            <i class="fa-solid fa-file-invoice" style="color:#13c2c2; font-size:12px; width:16px; text-align:center;"></i>
                            <div>
                                <div style="font-weight:600;">Import Staging Pabean<?= $isAdmin ? ' <span style="font-size:9px; font-weight:normal; opacity:0.8;">(bc_ceisa_barang)</span>' : '' ?></div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Tarik barang unik dari rincian dokumen BC CEISA</div>
                            </div>
                        </a>
                    </div>
                </div>
                <!-- DROPDOWN UTILITAS -->
                <div class="ant-dropdown" style="position:relative; display:inline-block;">
                    <button type="button" class="ant-btn" onclick="toggleUtilitasDropdown(event)" id="btnUtilitasDropdown" style="background:#531dab; color:#fff; border-color:#531dab; font-weight:600;">
                        <i class="fa-solid fa-screwdriver-wrench"></i> Utilitas <i class="fa-solid fa-caret-down" style="font-size:9px; margin-left:2px;"></i>
                        <span id="badgeUtilitasAlert" style="<?= ($cntInvalidKlas > 0 || $cntDiffSatuan > 0 || $cntInvalidSatuan > 0) ? '' : 'display:none;' ?> background:#ff4d4f; color:#fff; font-weight:700; border-radius:10px; padding:0 5px; font-size:9px; margin-left:3px;">!</span>
                    </button>
                    <div class="ant-dropdown-menu" id="utilitasDropdownMenu" style="display:none; position:absolute; top:calc(100% + 4px); left:0; min-width:280px; background:var(--bg-card); border:1px solid var(--border-color); border-radius:4px; z-index:1050; padding:4px 0;">
                        <a href="javascript:void(0)" class="ant-dropdown-item" onclick="openAutoKlasHsModal(); closeUtilitasDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:var(--text-main); text-decoration:none;">
                            <i class="fa-solid fa-microchip" style="color:#13c2c2; font-size:12px; width:16px; text-align:center;"></i>
                            <div style="flex:1;">
                                <div style="font-weight:700; color:#08979c;">Auto-KLAS by HS Code &amp; Satuan</div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Perbaiki KLAS Plastik (KG), Finished Good (PR/PRS/NPR) &amp; Mold (8480) + Log</div>
                            </div>
                        </a>
                        <div style="height:1px; background:var(--border-color); margin:3px 0;"></div>
                        <a href="javascript:void(0)" class="ant-dropdown-item" onclick="openKlasAuditLogModal(); closeUtilitasDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:var(--text-main); text-decoration:none;">
                            <i class="fa-solid fa-clock-rotate-left" style="color:#722ed1; font-size:12px; width:16px; text-align:center;"></i>
                            <div style="flex:1;">
                                <div style="font-weight:600;">Log Perubahan KLAS<?= $isAdmin ? ' (bc_klas_log)' : '' ?></div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Lihat seluruh riwayat perubahan &amp; export audit log ke Excel</div>
                            </div>
                        </a>
                        <div style="height:1px; background:var(--border-color); margin:3px 0;"></div>
                        <a href="javascript:void(0)" class="ant-dropdown-item" onclick="runAutoBalanceStockTool(); closeUtilitasDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:var(--text-main); text-decoration:none;">
                            <i class="fa-solid fa-scale-balanced" style="color:#52c41a; font-size:12px; width:16px; text-align:center;"></i>
                            <div style="flex:1;">
                                <div style="font-weight:700; color:#389e0d;">Auto-Balance Stok Anti-Minus &amp; SO</div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Perbaiki stok minus per tanggal via <code>bc_issue</code> &amp; <code>bc_so0</code> (<code>bc_1ab2</code> tetap utuh)</div>
                            </div>
                        </a>
                        <div style="height:1px; background:var(--border-color); margin:3px 0;"></div>
                        <a href="javascript:void(0)" class="ant-dropdown-item" onclick="autoClassifyMaterials(); closeUtilitasDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:var(--text-main); text-decoration:none;">
                            <i class="fa-solid fa-wand-magic-sparkles" style="color:#1890ff; font-size:12px; width:16px; text-align:center;"></i>
                            <div style="flex:1;">
                                <div style="font-weight:600;">Auto-Klasifikasi Cerdas (Dokumen BC)</div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Klasifikasikan Finished Goods (BC 2.5/4.1/6.1.3) &amp; Raw Materials (BC Inbound) otomatis</div>
                            </div>
                        </a>
                        <div style="height:1px; background:var(--border-color); margin:3px 0;"></div>
                        <a href="javascript:void(0)" class="ant-dropdown-item" onclick="openResetMaterialsModal(); closeUtilitasDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:#ff4d4f; text-decoration:none;">
                            <i class="fa-solid fa-trash-can" style="color:#ff4d4f; font-size:12px; width:16px; text-align:center;"></i>
                            <div style="flex:1;">
                                <div style="font-weight:600; color:#ff4d4f;">Kosongkan Master Barang (Reset)</div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Hapus seluruh barang perusahaan ini untuk import ulang</div>
                            </div>
                        </a>
                        <div style="height:1px; background:var(--border-color); margin:3px 0;"></div>
                        <a href="javascript:void(0)" class="ant-dropdown-item" onclick="openKoreksiKlas(); closeUtilitasDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:var(--text-main); text-decoration:none;">
                            <i class="fa-solid fa-triangle-exclamation" style="color:#fa8c16; font-size:12px; width:16px; text-align:center;"></i>
                            <div style="flex:1;">
                                <div style="font-weight:600; display:flex; justify-content:space-between; align-items:center;">
                                    <span>Koreksi Klasifikasi IT Inv<?= $isAdmin ? ' (KLAS)' : '' ?></span>
                                    <span id="badgeInvalidKlas" style="<?= $cntInvalidKlas > 0 ? '' : 'display:none;' ?> background:#fa8c16; color:#fff; font-weight:700; border-radius:10px; padding:0 5px; font-size:9px;"><?= $cntInvalidKlas ?></span>
                                </div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Cek &amp; perbaiki klasifikasi barang yang tidak valid</div>
                            </div>
                        </a>
                        <div style="height:1px; background:var(--border-color); margin:3px 0;"></div>
                        <a href="javascript:void(0)" class="ant-dropdown-item" onclick="openPindahKlasModal(); closeUtilitasDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:var(--text-main); text-decoration:none;">
                            <i class="fa-solid fa-arrows-split-up-and-left" style="color:#722ed1; font-size:12px; width:16px; text-align:center;"></i>
                            <div style="flex:1;">
                                <div style="font-weight:600; display:flex; justify-content:space-between; align-items:center;">
                                    <span>Pindah Klasifikasi</span>
                                    <span id="badgeSelectedMat" style="display:none; background:#ff4d4f; color:#fff; font-weight:700; border-radius:10px; padding:0 6px; font-size:9px;">0</span>
                                </div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Pindahkan klasifikasi item terpilih &amp; sinkronkan</div>
                            </div>
                        </a>
                        <div style="height:1px; background:var(--border-color); margin:3px 0;"></div>
                        <a href="javascript:void(0)" class="ant-dropdown-item" onclick="syncAllKlasTo1ab2(); closeUtilitasDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:var(--text-main); text-decoration:none;">
                            <i class="fa-solid fa-rotate" style="color:#096dd9; font-size:12px; width:16px; text-align:center;"></i>
                            <div style="flex:1;">
                                <div style="font-weight:600;">Sync KLAS ke IT Inv<?= $isAdmin ? ' (bc_1ab2)' : '' ?></div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Sinkronkan seluruh master KLAS ke mutasi IT Inventory</div>
                            </div>
                        </a>
                        <div style="height:1px; background:var(--border-color); margin:3px 0;"></div>
                        <a href="javascript:void(0)" class="ant-dropdown-item" onclick="openMergeKodeModal(); closeUtilitasDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:var(--text-main); text-decoration:none;">
                            <i class="fa-solid fa-code-merge" style="color:#c41d7f; font-size:12px; width:16px; text-align:center;"></i>
                            <div style="flex:1;">
                                <div style="font-weight:600; display:flex; justify-content:space-between; align-items:center;">
                                    <span>Fix/Merge Kode Dobel</span>
                                    <span id="badgeMergeMat" style="display:none; background:#ff4d4f; color:#fff; font-weight:700; border-radius:10px; padding:0 6px; font-size:9px;">0</span>
                                </div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Gabungkan beberapa kode ganda jadi 1 kode utama</div>
                            </div>
                        </a>
                        <div style="height:1px; background:var(--border-color); margin:3px 0;"></div>
                        <a href="javascript:void(0)" class="ant-dropdown-item" onclick="openFixSatuanModal(); closeUtilitasDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:var(--text-main); text-decoration:none;">
                            <i class="fa-solid fa-scale-balanced" style="color:#08979c; font-size:12px; width:16px; text-align:center;"></i>
                            <div style="flex:1;">
                                <div style="font-weight:600; display:flex; justify-content:space-between; align-items:center;">
                                    <span>Fix Satuan Beda</span>
                                    <span id="badgeDiffSatuan" style="<?= $cntDiffSatuan > 0 ? '' : 'display:none;' ?> background:#ff4d4f; color:#fff; font-weight:700; border-radius:10px; padding:0 6px; font-size:9px;"><?= $cntDiffSatuan ?></span>
                                </div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Cek &amp; selaraskan perbedaan satuan transaksi</div>
                            </div>
                        </a>
                        <div style="height:1px; background:var(--border-color); margin:3px 0;"></div>
                        <a href="javascript:void(0)" class="ant-dropdown-item" onclick="openKoreksiSatuanModal(); closeUtilitasDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:var(--text-main); text-decoration:none;">
                            <i class="fa-solid fa-spell-check" style="color:#eb2f96; font-size:12px; width:16px; text-align:center;"></i>
                            <div style="flex:1;">
                                <div style="font-weight:600; display:flex; justify-content:space-between; align-items:center;">
                                    <span>Audit Satuan Master (CEISA 4.0)</span>
                                    <span id="badgeInvalidSatuan" style="<?= $cntInvalidSatuan > 0 ? '' : 'display:none;' ?> background:#ff4d4f; color:#fff; font-weight:700; border-radius:10px; padding:0 6px; font-size:9px;"><?= $cntInvalidSatuan ?></span>
                                </div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Cek &amp; perbaiki kode satuan master non-standar</div>
                            </div>
                        </a>
                    </div>
                </div>
                <button type="button" class="ant-btn" style="background:#d46b08; color:#fff; border-color:#d46b08;" onclick="openApprovalModal()" title="Approval Pengajuan Kode Barang Baru & Mapping Supplier dari Dokumen Incoming">
                    <i class="fa-solid fa-stamp"></i> Approval Kode Barang <span id="badgePendingApproval" style="<?= $cntPendingApproval > 0 ? '' : 'display:none;' ?> background:#ff4d4f; color:#fff; font-weight:700; border-radius:10px; padding:0 6px; font-size:10px; margin-left:4px;"><?= $cntPendingApproval ?></span>
                </button>
                <!-- DROPDOWN EKSPOR EXCEL -->
                <div class="ant-dropdown" style="position:relative; display:inline-block;">
                    <button type="button" class="ant-btn" onclick="toggleExportDropdown(event)" id="btnExportDropdown">
                        <i class="fa-solid fa-file-export"></i> Ekspor Excel <i class="fa-solid fa-caret-down" style="font-size:9px; margin-left:2px;"></i>
                    </button>
                    <div class="ant-dropdown-menu" id="exportDropdownMenu" style="display:none; position:absolute; top:calc(100% + 4px); right:0; min-width:275px; background:var(--bg-card); border:1px solid var(--border-color); border-radius:4px; z-index:1050; padding:4px 0;">
                        <a href="javascript:void(0)" class="ant-dropdown-item" onclick="exportExcel(); closeExportDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:var(--text-main); text-decoration:none;">
                            <i class="fa-solid fa-file-excel" style="color:#52c41a; font-size:12px; width:16px; text-align:center;"></i>
                            <div>
                                <div style="font-weight:600;">Ekspor Data Master (Tampilan Saat Ini)</div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Unduh data barang sesuai tabel &amp; filter aktif</div>
                            </div>
                        </a>
                        <div style="height:1px; background:var(--border-color); margin:3px 0;"></div>
                        <a href="xls/Data_Master_Barang_RMB_dengan_Rekomendasi_Kode.xlsx" target="_blank" class="ant-dropdown-item" onclick="closeExportDropdown();" style="display:flex; align-items:center; gap:8px; padding:6px 12px; font-size:10px; color:var(--text-main); text-decoration:none;">
                            <i class="fa-solid fa-file-circle-check" style="color:#1890ff; font-size:12px; width:16px; text-align:center;"></i>
                            <div>
                                <div style="font-weight:600; color:#1890ff;">Ekspor Rekomendasi Kode (Analisis Duplikat)</div>
                                <div style="font-size:8.5px; color:var(--text-muted);">Sort nama, highlight kode kembar &amp; kode rekomendasi</div>
                            </div>
                        </a>
                    </div>
                </div>
                <button type="button" class="ant-btn" onclick="loadData()">
                    <i class="fa-solid fa-rotate"></i> Muat Ulang
                </button>
            </div>
        </div>

        <div id="alertBannerPendingApproval" class="alert-banner" style="display:<?= $cntPendingApproval > 0 ? 'flex' : 'none' ?>; background:#fff7e6; border:1px solid #ffd591; border-radius:3px; padding:6px 12px; margin-bottom:8px; align-items:center; justify-content:space-between; font-size:10.5px;">
            <div style="display:flex; align-items:center; gap:8px;">
                <i class="fa-solid fa-stamp" style="color:#d46b08; font-size:14px;"></i>
                <div>
                    <strong>Persetujuan Dibutuhkan:</strong> Terdapat <b id="cntPendingApprovalBanner"><?= $cntPendingApproval ?></b> pengajuan Kode Barang Baru / Mapping Supplier dari Dokumen Incoming yang menunggu Approval Admin Inventory.
                </div>
            </div>
            <div style="display:flex; align-items:center; gap:8px;">
                <button type="button" onclick="openApprovalModal()" class="ant-btn ant-btn-sm" style="background:#d46b08; color:#fff; border-color:#d46b08; font-weight:600;">
                    <i class="fa-solid fa-stamp"></i> Buka Antrian Approval (<span id="cntPendingApprovalBtn"><?= $cntPendingApproval ?></span>) &raquo;
                </button>
                <button type="button" onclick="this.closest('.alert-banner').style.display='none'" style="background:none; border:none; font-size:18px; line-height:1; color:#8c8c8c; cursor:pointer; padding:0 4px;" title="Tutup Perhatian">&times;</button>
            </div>
        </div>

        <div id="alertBannerInvalidKlas" class="alert-banner" style="display:<?= $cntInvalidKlas > 0 ? 'flex' : 'none' ?>; background:#fffbe6; border:1px solid #ffe58f; border-radius:3px; padding:6px 12px; margin-bottom:8px; align-items:center; justify-content:space-between; font-size:10.5px;">
            <div style="display:flex; align-items:center; gap:8px;">
                <i class="fa-solid fa-triangle-exclamation" style="color:#faad14; font-size:14px;"></i>
                <div>
                    <strong>Perhatian:</strong> Ditemukan <b id="cntInvalidKlasBanner"><?= $cntInvalidKlas ?></b> baris data transaksi di IT Inventory<?= $isAdmin ? ' (<code>bc_1ab2</code>)' : '' ?> dengan Klasifikasi<?= $isAdmin ? ' (KLAS)' : '' ?> kosong, bernilai <code>'-'</code>, atau tidak sesuai referensi.
                </div>
            </div>
            <div style="display:flex; align-items:center; gap:8px;">
                <button type="button" onclick="openKoreksiKlas()" class="ant-btn ant-btn-sm" style="background:#fa8c16; color:#fff; border-color:#fa8c16; font-weight:600;">
                    <i class="fa-solid fa-pen-to-square"></i> Buka Halaman Koreksi Klasifikasi IT Inv &raquo;
                </button>
                <button type="button" onclick="this.closest('.alert-banner').style.display='none'" style="background:none; border:none; font-size:18px; line-height:1; color:#8c8c8c; cursor:pointer; padding:0 4px;" title="Tutup Perhatian">&times;</button>
            </div>
        </div>

        <div id="alertBannerDiffSatuan" class="alert-banner" style="display:<?= $cntDiffSatuan > 0 ? 'flex' : 'none' ?>; background:#e6fffb; border:1px solid #87e8de; border-radius:3px; padding:6px 12px; margin-bottom:8px; align-items:center; justify-content:space-between; font-size:10.5px;">
            <div style="display:flex; align-items:center; gap:8px;">
                <i class="fa-solid fa-scale-balanced" style="color:#08979c; font-size:14px;"></i>
                <div>
                    <strong>Perhatian:</strong> Ditemukan <b id="cntDiffSatuanBanner"><?= $cntDiffSatuan ?></b> item barang dengan Satuan Transaksi di IT Inventory<?= $isAdmin ? ' (<code>bc_1ab2</code>)' : '' ?> berbeda dari Satuan Master Barang<?= $isAdmin ? ' (<code>bc_material</code>)' : '' ?>.
                </div>
            </div>
            <div style="display:flex; align-items:center; gap:8px;">
                <button type="button" onclick="openFixSatuanModal()" class="ant-btn ant-btn-sm" style="background:#08979c; color:#fff; border-color:#08979c; font-weight:600;">
                    <i class="fa-solid fa-scale-balanced"></i> Buka Report &amp; Selaraskan Satuan (<span id="cntDiffSatuanBtn"><?= $cntDiffSatuan ?></span>) &raquo;
                </button>
                <button type="button" onclick="this.closest('.alert-banner').style.display='none'" style="background:none; border:none; font-size:18px; line-height:1; color:#8c8c8c; cursor:pointer; padding:0 4px;" title="Tutup Perhatian">&times;</button>
            </div>
        </div>

        <div id="alertBannerInvalidSatuan" class="alert-banner" style="display:<?= $cntInvalidSatuan > 0 ? 'flex' : 'none' ?>; background:#fff0f6; border:1px solid #ffadd2; border-radius:3px; padding:6px 12px; margin-bottom:8px; align-items:center; justify-content:space-between; font-size:10.5px;">
            <div style="display:flex; align-items:center; gap:8px;">
                <i class="fa-solid fa-spell-check" style="color:#eb2f96; font-size:14px;"></i>
                <div>
                    <strong>Perhatian:</strong> Ditemukan <b id="cntInvalidSatuanBanner"><?= $cntInvalidSatuan ?></b> item barang di Master Data<?= $isAdmin ? ' (<code>bc_material</code>)' : '' ?> dengan Kode Satuan yang <b>tidak sesuai referensi resmi Bea Cukai CEISA 4.0</b> (misal: <code>KG</code> &rarr; <code>KGM</code>, <code>PCS</code> &rarr; <code>PCE</code>, <code>PRS</code> &rarr; <code>NPR</code>).
                </div>
            </div>
            <div style="display:flex; align-items:center; gap:8px;">
                <button type="button" onclick="openKoreksiSatuanModal()" class="ant-btn ant-btn-sm" style="background:#eb2f96; color:#fff; border-color:#eb2f96; font-weight:600;">
                    <i class="fa-solid fa-spell-check"></i> Buka Koreksi Satuan Master (<span id="cntInvalidSatuanBtn"><?= $cntInvalidSatuan ?></span>) &raquo;
                </button>
                <button type="button" onclick="this.closest('.alert-banner').style.display='none'" style="background:none; border:none; font-size:18px; line-height:1; color:#8c8c8c; cursor:pointer; padding:0 4px;" title="Tutup Perhatian">&times;</button>
            </div>
        </div>

        <!-- Filter Bar -->
        <?php
        $selectedPlant = trim($_GET['plant'] ?? 'ALL');
        if (empty($selectedPlant)) $selectedPlant = 'ALL';
        $initAktifRaw = isset($_GET['aktif']) ? strtoupper(trim((string)$_GET['aktif'])) : 'Y';
        $initAktif = ($initAktifRaw === 'ALL' || $initAktifRaw === '') ? '' : ($initAktifRaw === 'N' ? 'N' : 'Y');
        ?>
        <div class="filter-panel" style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:10px; background:var(--bg-card); padding:8px 12px; border:1px solid var(--border-color); border-radius:4px;">
            <div style="display:flex; align-items:center; gap:6px;">
                <label style="font-weight:600; font-size:11.5px;"><i class="fa-solid fa-industry"></i> Plant:</label>
                <select id="filterPlant" class="form-control" onchange="onPlantChange()" style="min-width:140px; font-weight:600;">
                    <option value="ALL" <?= $selectedPlant === 'ALL' ? 'selected' : '' ?>>🌐 SEMUA PLANT (ALL FRAMAS)</option>
                    <option value="FRM-1" <?= $selectedPlant === 'FRM-1' ? 'selected' : '' ?>>🏭 Plant 1 (FRM-1)</option>
                    <option value="FRM-2" <?= $selectedPlant === 'FRM-2' ? 'selected' : '' ?>>🏭 Plant 2 (FRM-2)</option>
                    <option value="FRM-3" <?= $selectedPlant === 'FRM-3' ? 'selected' : '' ?>>🏭 Plant 3 (FRM-3)</option>
                    <option value="PDPLB" <?= $selectedPlant === 'PDPLB' ? 'selected' : '' ?>>📦 PDPLB</option>
                </select>
            </div>
            <div style="display:flex; align-items:center; gap:6px;">
                <label style="font-weight:600; font-size:11.5px;"><i class="fa-solid fa-magnifying-glass"></i> Cari:</label>
                <input type="text" id="filterSearch" class="form-control" style="width:200px;" placeholder="Kode Barang, Uraian, HS..." onkeyup="if(event.key==='Enter') loadData()">
            </div>
            <div style="display:flex; align-items:center; gap:6px;">
                <label style="font-weight:600; font-size:11.5px;"><i class="fa-solid fa-tags"></i> Klasifikasi:</label>
                <select id="filterKlas" class="form-control" onchange="loadData()">
                    <option value="">-- SEMUA KLAS --</option>
                    <?= renderKlasGroupedOptions($klasList, $bcTipeColors, true) ?>
                </select>
            </div>
            <div style="display:flex; align-items:center; gap:6px;">
                <label style="font-weight:600; font-size:11.5px;"><i class="fa-solid fa-building-user"></i> Departemen:</label>
                <select id="filterLokasi" class="form-control" onchange="filterByDept(this.value)" style="min-width:210px; font-weight:600; border-color:#722ed1;">
                    <option value="">🌐 SEMUA BARANG (ALL)</option>
                    <option value="ALL_DEPT">🏢 SEMUA YANG BER-DEPARTEMEN</option>
                    <option value="Moldshop">🏭 Moldshop (FI85)</option>
                    <option value="Maintenance">🔧 Maintenance (FI86)</option>
                    <option value="Production">⚙️ Production (FI87)</option>
                    <option value="GA/Secretary">📁 GA/Secretary (FI88)</option>
                    <option value="IT">💻 IT (FI89)</option>
                    <option value="HRD">👥 HRD (FI90)</option>
                    <option value="Lean">📈 Lean (FI91)</option>
                    <option value="QA/QC/HSE">🛡️ QA/QC/HSE (FI92)</option>
                    <option value="LAB">🔬 LAB (FI93)</option>
                    <option value="Dev">💡 Dev (FI94)</option>
                    <option value="Automation">🤖 Automation (FI96)</option>
                    <option value="(Tanpa Dept)">⚪ Belum Ada Departemen (Unassigned)</option>
                </select>
            </div>
            <div style="display:flex; align-items:center; gap:6px;">
                <label style="font-weight:600; font-size:11.5px;"><i class="fa-solid fa-layer-group"></i> Sub Klas:</label>
                <select id="filterSubKlas" class="form-control" onchange="loadData()" style="min-width:170px; font-weight:600;">
                    <option value="">-- SEMUA SUB KLAS --</option>
                    <optgroup label="TOOLS">
                        <option value="CNC TOOLS">CNC TOOLS</option>
                        <option value="MANUAL TOOLS">MANUAL TOOLS</option>
                        <option value="POLISHING">POLISHING</option>
                    </optgroup>
                    <optgroup label="SPAREPART">
                        <option value="MOLD PART">MOLD PART</option>
                    </optgroup>
                    <optgroup label="MOLD">
                        <option value="MOLD MATERIAL">MOLD MATERIAL</option>
                        <option value="MOLDBASE">MOLDBASE</option>
                        <option value="MOLD FINISH">MOLD FINISH</option>
                        <option value="MOLD SUBCON">MOLD SUBCON</option>
                    </optgroup>
                    <option value="(Tanpa Sub Klas)">⚪ Tanpa Sub Klas (Kosong)</option>
                </select>
            </div>
            <div style="display:flex; align-items:center; gap:6px;">
                <label style="font-weight:600; font-size:11.5px;"><i class="fa-solid fa-file-invoice"></i> Histori BC:</label>
                <select id="filterTxStatus" class="form-control" onchange="loadData()" style="width:165px; font-weight:600;" title="Filter barang berdasarkan keberadaan transaksi di bc_1ab2">
                    <option value="">Semua Barang</option>
                    <option value="HAS_TX">Ada Transaksi bc_1ab2</option>
                    <option value="NO_TX">Baru / Belum Ada BC</option>
                </select>
            </div>
            <div style="display:flex; align-items:center; gap:6px;">
                <label style="font-weight:600; font-size:11.5px;"><i class="fa-solid fa-toggle-on"></i> Status:</label>
                <select id="filterAktif" class="form-control" onchange="loadData()" style="width:140px; font-weight:600;" title="Filter status aktif kode barang (Non-Aktif = hanya ada sebelum tahun 2020)">
                    <option value="" <?= $initAktif === '' ? 'selected' : '' ?>>Semua Status</option>
                    <option value="Y" <?= $initAktif === 'Y' ? 'selected' : '' ?>>✅ Aktif</option>
                    <option value="N" <?= $initAktif === 'N' ? 'selected' : '' ?>>⛔ Non-Aktif</option>
                </select>
            </div>
            <div style="display:flex; align-items:center; gap:6px;">
                <label style="font-weight:600; font-size:11.5px;"><i class="fa-solid fa-list-ol"></i> Limit:</label>
                <select id="filterLimit" class="form-control" onchange="loadData()" style="width:145px; font-weight:600; color:var(--primary);">
                    <option value="500" selected>500 Baris</option>
                    <option value="1000">1.000 Baris</option>
                    <option value="2500">2.500 Baris</option>
                    <option value="5000">5.000 Baris</option>
                    <option value="all">Semua (Tanpa Limit)</option>
                </select>
            </div>
            <button type="button" class="ant-btn ant-btn-primary" onclick="loadData()"><i class="fa-solid fa-filter"></i> Filter</button>
            <button type="button" class="ant-btn" onclick="resetFilter()" title="Reset Filter"><i class="fa-solid fa-rotate-left"></i> Reset</button>
            <label id="lblFastModeToggle" class="fast-mode-toggle" title="Fast Mode (Tanpa Cek): lewati cek histori bc_1ab2 per baris &amp; audit anomali agar tampil instan">
                <input type="checkbox" id="chkFastMode" onchange="onToggleFastMode()" style="cursor:pointer; margin:0; accent-color:#fa8c16;">
                <span><i class="fa-solid fa-bolt" style="color:#fa8c16;"></i> Fast Mode (Tanpa Cek)</span>
            </label>
            <div id="filterInfoBadge" style="margin-left:auto; font-size:10px; font-weight:600;">
                <span class="ant-badge" id="badgeRowCounter" style="background:#e6f7ff; color:#096dd9; border:1px solid #91d5ff; font-weight:700; font-size:11px; padding:3px 10px; border-radius:3px;">
                    <i class="fa-solid fa-infinity" style="color:#52c41a;"></i> Tampil: <b id="lblCountDisplay">0 item (Semua)</b>
                </span>
            </div>
        </div>

        <?php
        // Hitung KPI Awal untuk Render HTML (Default view: Matriks Unik / DISTINCT lintas plant, Status: Aktif)
        $initPlant = $selectedPlant ?? 'ALL';
        $initViewMode = strtolower(trim($_GET['view'] ?? 'distinct'));
        $initIsDistinct = ($initViewMode === 'distinct' || $initViewMode === 'stock');
        $initKpiSummary = computeMaterialKpiSummary($koneksi, $initPlant, $initAktif, $initIsDistinct, $klasList, $buildKpiItems, $getKlasMeta);
        $kpiInitTotal = (int)($initKpiSummary['total'] ?? 0);
        $initCards = $initKpiSummary['items'] ?? [];
        $initDeptWhereParts = [];
        if (!$initIsDistinct && !empty($initPlant) && $initPlant !== 'ALL') {
            $initDeptWhereParts[] = "m.cmp_id = '" . $koneksi->real_escape_string($initPlant) . "'";
        }
        $initAktifCond = buildMaterialAktifCondition($initAktif);
        if ($initAktifCond !== '') {
            $initDeptWhereParts[] = $initAktifCond;
        }
        $kpiCmpWhere = !empty($initDeptWhereParts) ? ('WHERE ' . implode(' AND ', $initDeptWhereParts)) : '';
        ?>
        <!-- KPI Cards -->
        <div class="kpi-container">
            <div class="kpi-badge active" id="kpiBadgeTotal" data-klas="" onclick="filterByKpi('')" title="Klik untuk menampilkan semua klasifikasi barang">
                <span class="kpi-title">Total Items</span>
                <span class="kpi-val" id="kpiTotal"><?= number_format($kpiInitTotal, 0, ',', '.') ?></span>
            </div>
            <?php
            $prevGrpInit = null;
            foreach ($initCards as $card):
                $cardR = $card['r'] ?? 24;
                $cardG = $card['g'] ?? 144;
                $cardB = $card['b'] ?? 255;
                $curGrpInit = strtoupper(trim((string)($card['grp'] ?? 'OT')));
                if ($curGrpInit !== $prevGrpInit):
            ?>
                <span class="kpi-group-sep" style="display:inline-block; width:1px; height:20px; background:var(--border-color); margin:0 2px;"></span>
            <?php
                endif;
                $prevGrpInit = $curGrpInit;
            ?>
                <div class="kpi-badge" data-klas="<?= htmlspecialchars($card['name']) ?>" data-r="<?= $cardR ?>" data-g="<?= $cardG ?>" data-b="<?= $cardB ?>" style="border-left:3px solid rgb(<?= $cardR ?>,<?= $cardG ?>,<?= $cardB ?>); background:rgba(<?= $cardR ?>,<?= $cardG ?>,<?= $cardB ?>,0.05);" onclick="filterByKpi('<?= addslashes(htmlspecialchars($card['name'])) ?>')" title="Klik untuk memfilter: <?= htmlspecialchars($card['title']) ?>">
                    <span class="kpi-title"><?= htmlspecialchars($card['name']) ?></span>
                    <span class="kpi-val" style="color:rgb(<?= $cardR ?>,<?= $cardG ?>,<?= $cardB ?>); font-weight:700;"><?= number_format($card['count'], 0, ',', '.') ?></span>
                </div>
            <?php endforeach; ?>
        </div>

        <?php
        // Hitung KPI Departemen Awal (Semua 11 Departemen Resmi Framas)
        $officialDepts = getOfficialFramasDepts();
        $initDeptStats = computeMaterialDeptStats($koneksi, $kpiCmpWhere, $initIsDistinct);
        $initDeptCounts   = $initDeptStats['dept_counts'];
        $initAllDeptTotal = $initDeptStats['all_dept_total'];
        $initScopeTotal   = $initDeptStats['scope_total'];
        $initUnassigned   = $initDeptStats['unassigned_total'];
        ?>
        <!-- KPI Cards Departemen Framas (Compact 1-Row + Minimize/Expand, Default Tampil) -->
        <div class="kpi-dept-bar" id="deptKpiExpandedBar">
            <span class="kpi-dept-label" title="Filter cepat berdasarkan Departemen">
                <i class="fa-solid fa-filter" style="color:#722ed1;"></i> Dept:
            </span>
            <div class="kpi-badge kpi-dept-badge active" id="kpiDeptAll" data-dept="" data-label="Semua" data-color="#1890ff" onclick="filterByDept('')" title="Tampilkan SEMUA Barang sesuai Klasifikasi aktif" style="border-left:3px solid #1890ff;">
                <span class="kpi-title">Semua</span>
                <span class="kpi-val" style="color:#1890ff;" id="valKpiAll"><?= number_format($initScopeTotal, 0, ',', '.') ?></span>
            </div>
            <div class="kpi-badge kpi-dept-badge" id="kpiDeptAllDept" data-dept="ALL_DEPT" data-label="Ber-Dept" data-color="#722ed1" onclick="filterByDept('ALL_DEPT')" title="Tampilkan SEMUA Barang yang Berdepartemen" style="border-left:3px solid #722ed1;">
                <span class="kpi-title">Ber-Dept</span>
                <span class="kpi-val" style="color:#722ed1;" id="valKpiAllDept"><?= number_format($initAllDeptTotal, 0, ',', '.') ?></span>
            </div>
            <?php foreach ($officialDepts as $dKey => $dMeta): ?>
            <div class="kpi-badge kpi-dept-badge" id="kpiDept<?= preg_replace('/[^a-zA-Z0-9]/', '', $dKey) ?>" data-dept="<?= htmlspecialchars($dKey) ?>" data-label="<?= htmlspecialchars($dKey) ?>" data-color="<?= $dMeta['color'] ?>" onclick="filterByDept('<?= addslashes(htmlspecialchars($dKey)) ?>')" title="Filter barang <?= htmlspecialchars($dKey) ?> (<?= $dMeta['code'] ?>)" style="border-left:3px solid <?= $dMeta['color'] ?>;">
                <span class="kpi-title"><i class="fa-solid <?= $dMeta['icon'] ?>" style="color:<?= $dMeta['color'] ?>; font-size:9px;"></i> <?= htmlspecialchars($dKey) ?></span>
                <span class="kpi-val" style="color:<?= $dMeta['color'] ?>;" id="<?= $dMeta['id'] ?>"><?= number_format($initDeptCounts[$dKey] ?? 0, 0, ',', '.') ?></span>
            </div>
            <?php endforeach; ?>
            <div class="kpi-badge kpi-dept-badge" id="kpiDeptUnassigned" data-dept="(Tanpa Dept)" data-label="Tanpa Dept" data-color="#595959" onclick="filterByDept('(Tanpa Dept)')" title="Filter barang yang belum ditentukan departemennya" style="border-left:3px solid #8c8c8c;">
                <span class="kpi-title">Tanpa Dept</span>
                <span class="kpi-val" style="color:#595959; font-weight:700;" id="valKpiUnassigned"><?= number_format($initUnassigned, 0, ',', '.') ?></span>
            </div>
            <button type="button" class="dept-bar-toggle-btn" onclick="toggleDeptKpiBar(true)" title="Sembunyikan (minimize) bar filter departemen">
                <i class="fa-solid fa-chevron-up"></i>
            </button>
        </div>

        <div class="kpi-dept-collapsed-bar" id="deptKpiCollapsedBar">
            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                <span style="font-weight:700; color:var(--text-muted); display:inline-flex; align-items:center; gap:5px;">
                    <i class="fa-solid fa-filter" style="color:#722ed1;"></i> Filter Departemen:
                </span>
                <span id="deptCollapsedActivePill" style="display:inline-flex; align-items:center; gap:4px; padding:1px 7px; border-radius:3px; font-weight:700; background:rgba(24,144,255,0.12); color:#1890ff; border:1px solid rgba(24,144,255,0.35);">
                    Aktif: Semua (<?= number_format($initScopeTotal, 0, ',', '.') ?>)
                </span>
                <span style="color:var(--text-muted); font-size:9.5px;" id="deptCollapsedStatsText">
                    Ber-Dept: <b><?= number_format($initAllDeptTotal, 0, ',', '.') ?></b> &bull; Tanpa Dept: <b><?= number_format($initUnassigned, 0, ',', '.') ?></b>
                </span>
            </div>
            <button type="button" class="dept-bar-toggle-btn" onclick="toggleDeptKpiBar(false)" title="Tampilkan (expand) semua filter cepat departemen">
                <i class="fa-solid fa-chevron-down"></i> Tampilkan Dept
            </button>
        </div>

        <!-- Maximizable Material Grid Wrapper -->
        <div class="material-grid-wrapper" id="materialGridWrapper">
            <div class="grid-toolbar-bar" id="gridToolbarBar">
                <div class="grid-toolbar-left" style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <span id="normalGridHeader" style="font-size:10px; font-weight:700; color:var(--text-muted); text-transform:uppercase; display:flex; align-items:center; gap:5px;">
                        <i class="fa-solid fa-table-list" style="color:var(--primary);"></i> <span id="lblGridHeaderTitle">MATRIKS MASTER BARANG UNIK (DISTINCT LINTAS PLANT)</span>
                    </span>

                    <!-- Segmented View Switcher: Standard (Per Plant) vs Distinct Matrix vs Daily Stock -->
                    <div style="display:flex; align-items:center; gap:4px; margin-left:6px;" id="materialViewSwitcher">
                        <button type="button" class="view-mode-btn" id="btnViewStandard" onclick="switchMaterialView('standard')" title="Tampilan Data Master per Lokasi Plant">
                            <i class="fa-solid fa-industry"></i> Per Plant
                        </button>
                        <button type="button" class="view-mode-btn active" id="btnViewDistinct" onclick="switchMaterialView('distinct')" title="Tampilan Master Barang Unik (DISTINCT) dengan centang lokasi FRM-1, FRM-2, FRM-3, PDPLB">
                            <i class="fa-solid fa-cubes"></i> Matriks Unik (DISTINCT)
                        </button>
                        <button type="button" class="view-mode-btn" id="btnViewStock" onclick="switchMaterialView('stock')" title="Laporan Stok Per Hari Ini lintas Plant (FRM-1, FRM-2, FRM-3, PDPLB)">
                            <i class="fa-solid fa-boxes-stacked"></i> Stok Per Hari Ini
                        </button>
                    </div>

                    <div id="maximizedGridHeader" style="display:none; align-items:center; gap:10px; flex-wrap:wrap;">
                        <span style="font-size:11px; font-weight:700; color:var(--text-main); display:flex; align-items:center; gap:6px;">
                            <i class="fa-solid fa-boxes-stacked" style="color:var(--primary);"></i> <span id="lblMaxHeaderTitle">Master Data Barang</span>
                            <span class="tag-badge tag-blue" style="font-size:9px;">Mode Layar Penuh</span>
                        </span>
                        <div style="display:flex; align-items:center; gap:4px;">
                            <i class="fa-solid fa-magnifying-glass" style="font-size:10px; color:var(--text-muted);"></i>
                            <input type="text" id="maxQuickSearch" class="form-control" style="width:220px; height:22px; font-size:10px; padding:0 6px;" placeholder="Cari Kode, Uraian, HS... (Enter)" onkeyup="syncFromMaxSearch(event)">
                        </div>
                        <button type="button" class="ant-btn ant-btn-sm" onclick="loadData()"><i class="fa-solid fa-rotate"></i> Refresh</button>
                    </div>
                </div>
                <div class="grid-toolbar-right" style="display:flex; align-items:center; gap:8px;">
                    <!-- Checkbox Toggle Tampil Kode 2: Muncul pada tampilan Standard (Per Plant) untuk seluruh klasifikasi -->
                    <label id="lblToggleKode2" style="display:none; align-items:center; gap:5px; font-size:10px; font-weight:600; cursor:pointer; margin-bottom:0; background:var(--bg-base); padding:2px 8px; border-radius:4px; border:1px solid var(--border-color); user-select:none; color:var(--text-main);" title="Tampilkan / Sembunyikan kolom Part No / Kode 2">
                        <input type="checkbox" id="chkShowKode2" onchange="onToggleKode2Changed()" style="cursor:pointer; margin:0; accent-color:var(--primary);">
                        <span><i class="fa-solid fa-barcode" style="color:var(--primary);"></i> Tampil Kode 2</span>
                    </label>

                    <!-- Checkbox Toggle Tampil Desimal (.00): Hanya muncul di tampilan Stok Per Hari Ini -->
                    <label id="lblToggleStockDecimal" style="display:none; align-items:center; gap:5px; font-size:10px; font-weight:600; cursor:pointer; margin-bottom:0; background:var(--bg-base); padding:2px 8px; border-radius:4px; border:1px solid var(--border-color); user-select:none; color:var(--text-main);" title="Tampilkan angka nol desimal (.00) pada bilangan bulat (angka berkoma tetap tampil otomatis)">
                        <input type="checkbox" id="chkShowStockDecimal" onchange="onToggleStockDecimalChanged()" style="cursor:pointer; margin:0; accent-color:#08979c;">
                        <span><i class="fa-solid fa-percent" style="color:#08979c;"></i> Desimal (.00)</span>
                    </label>

                    <!-- Tombol Ekspor Khusus Matriks / Stok -->
                    <button type="button" class="ant-btn ant-btn-sm" id="btnExportActiveView" onclick="exportActiveViewReport()" style="display:none; font-weight:600; height:21px; font-size:9.5px; padding:0 8px; border-color:#52c41a; color:#52c41a;">
                        <i class="fa-solid fa-file-excel"></i> <span id="textExportActiveView">Ekspor</span>
                    </button>

                    <span id="gridItemCountBadge" class="filter-info-badge-val" style="font-size:10px; font-weight:600;"></span>
                    <button type="button" class="ant-btn ant-btn-sm" id="btnMaximizeGrid" onclick="toggleMaximizeGrid()" title="Maksimalkan Grid Tabel ke Layar Penuh (ESC untuk keluar)" style="font-weight:600; height:21px; font-size:9.5px; padding:0 8px; border-color:var(--primary); color:var(--primary); display:inline-flex; align-items:center; gap:4px;">
                        <i class="fa-solid fa-expand" id="iconMaximizeGrid"></i> <span id="textMaximizeGrid">Maksimalkan</span>
                    </button>
                </div>
            </div>
            <div class="table-responsive" id="tableResponsive">
                <table class="ant-table hide-col-kode2" id="tblMaterial">
                    <thead id="tblMaterialHead">
                        <tr>
                            <th style="width:30px; text-align:center;"><input type="checkbox" id="checkAllMat" onchange="toggleSelectAllMat(this)" title="Pilih Semua"></th>
                            <th style="width:35px; text-align:center;">#</th>
                            <th style="width:70px; text-align:center;">Plant</th>
                            <th>Kode Barang</th>
                            <th class="col-kode2">Part No / Kode 2</th>
                            <th>Uraian Barang</th>
                            <th>Model / Tipe</th>
                            <th>HS Code</th>
                            <th>Satuan</th>
                            <th style="text-align:right;">Harga Satuan</th>
                            <th>Valuta</th>
                            <th style="text-align:center;">Klasifikasi</th>
                            <th style="text-align:center; width:85px;">Status Aktif</th>
                            <th style="text-align:center; min-width:130px;"><i class="fa-solid fa-building-user"></i> Departemen / Lokasi</th>
                            <th>Catatan</th>
                            <th style="min-width:130px; font-family:monospace;"><i class="fa-solid fa-clock-rotate-left"></i> Old_KodeBarang</th>
                            <th style="text-align:center; min-width:90px;"><i class="fa-solid fa-clock-rotate-left"></i> Old_Klas</th>
                            <th style="text-align:center; width:110px;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="tableBody">
                        <tr><td colspan="18" style="text-align:center; padding:15px;">Memuat data material...</td></tr>
                    </tbody>
                </table>
            </div>
            <div id="matClientPagerBar" style="display:none; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap; padding:6px 10px; border-top:1px solid var(--border-color); background:var(--bg-base); font-size:11px;"></div>
        </div>
    </div>

    <!-- Modal Form Tambah/Edit -->
    <div class="modal" id="modalForm">
        <div class="modal-content">
            <div class="modal-header">
                <h3 style="font-size:12.5px; font-weight:700;" id="modalTitle"><i class="fa-solid fa-box"></i> Tambah Item Barang</h3>
                <span style="cursor:pointer; font-size:16px;" onclick="closeModal('modalForm')">&times;</span>
            </div>
            <div class="modal-body">
                <input type="hidden" id="modalIsEdit" value="0">
                <input type="hidden" id="modalOldKode" value="">
                <div class="form-grid">
                    <div class="form-group">
                        <label>Kode Barang (Primary Key)*</label>
                        <input type="text" id="modalKode" class="form-control" placeholder="Contoh: RM-FABRIC-001">
                    </div>
                    <div class="form-group">
                        <label>Kode Barang 2 / Part No</label>
                        <input type="text" id="modalKode2" class="form-control">
                    </div>
                    <div class="form-group" style="grid-column: 1 / -1;">
                        <label>Uraian Barang (Nama Lengkap)*</label>
                        <input type="text" id="modalUraian" class="form-control" placeholder="Deskripsi spesifikasi barang">
                    </div>
                    <div class="form-group">
                        <label>Model / Type / Style</label>
                        <input type="text" id="modalModel" class="form-control">
                    </div>
                    <div class="form-group">
                        <label>HS Code (Pos Tarif Pabean)</label>
                        <input type="text" id="modalHs" class="form-control" placeholder="8 digit angka">
                    </div>
                    <div class="form-group">
                        <label>Satuan Utama (Kode Satuan CEISA)</label>
                        <input type="text" id="modalSatuan" class="form-control" value="PCE">
                    </div>
                    <div class="form-group">
                        <label>Satuan Alternatif / Kemasan</label>
                        <input type="text" id="modalSatuan2" class="form-control">
                    </div>
                    <div class="form-group">
                        <label>Nilai Konversi Satuan</label>
                        <input type="number" id="modalKonversi" class="form-control" value="1">
                    </div>
                    <div class="form-group">
                        <label>Harga Satuan (Unit Price)</label>
                        <input type="number" step="0.01" id="modalHarga" class="form-control" value="0.00">
                    </div>
                    <div class="form-group">
                        <label>Mata Uang (Valuta)</label>
                        <input type="text" id="modalValuta" class="form-control" value="IDR">
                    </div>
                    <div class="form-group">
                        <label>Klasifikasi Kategori<?= $isAdmin ? ' (bc_tipe)' : '' ?>*</label>
                        <select id="modalKlas" class="form-control">
                            <?= renderKlasGroupedOptions($klasList, $bcTipeColors, false) ?>
                        </select>
                        <div style="font-size:9.5px; color:var(--text-muted); margin-top:2px;">
                            <i class="fa-solid fa-circle-info" style="color:var(--primary);"></i> Perubahan klasifikasi akan otomatis disinkronkan ke seluruh data transaksi IT Inventory<?= $isAdmin ? ' (bc_1ab2)' : '' ?>.
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Departemen / Lokasi Gudang</label>
                        <select id="modalLokasi" class="form-control">
                            <option value="">-- Belum Ada Departemen (-) --</option>
                            <?php foreach ($officialDepts as $dName => $dMeta): ?>
                                <option value="<?= htmlspecialchars($dName) ?>"><?= htmlspecialchars($dName) ?> (<?= htmlspecialchars($dMeta['code']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Status Aktif</label>
                        <select id="modalAktif" class="form-control">
                            <option value="Y">Aktif (Y) - Tampil di Picker Mutasi Produksi</option>
                            <option value="N">Non-Aktif (N) - Arsip Pre-2020 (Disembunyikan di Mutasi Produksi)</option>
                        </select>
                    </div>
                    <div class="form-group" style="grid-column: 1 / -1;">
                        <label>Catatan Tambahan</label>
                        <input type="text" id="modalNote" class="form-control">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ant-btn" onclick="closeModal('modalForm')">Batal</button>
                <button type="button" class="ant-btn ant-btn-primary" onclick="saveItem()"><i class="fa-solid fa-floppy-disk"></i> Simpan Item</button>
            </div>
        </div>
    </div>

    <!-- Modal Import Excel -->
    <div class="modal" id="modalImport">
        <div class="modal-content" style="max-width: 900px;">
            <div class="modal-header">
                <h3 style="font-size:12.5px; font-weight:700;"><i class="fa-solid fa-file-excel" style="color:var(--success);"></i> Import Master Barang dari Excel</h3>
                <span style="cursor:pointer; font-size:16px;" onclick="closeModal('modalImport')">&times;</span>
            </div>
            <div class="modal-body">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                    <div style="font-size:11px; color:var(--text-muted);">
                        Unggah file Excel (<strong>.xlsx, .xls, .csv</strong>) berisi data Master Barang.
                    </div>
                    <button type="button" class="ant-btn" onclick="downloadTemplate()"><i class="fa-solid fa-download"></i> Unduh Format Template</button>
                </div>
                
                <div class="dropzone" id="dropzone" onclick="document.getElementById('excelFileInput').click()">
                    <i class="fa-solid fa-cloud-arrow-up" style="font-size:32px; color:var(--primary); margin-bottom:6px;"></i>
                    <div style="font-weight:600; font-size:12px;">Klik atau Tarik File Excel ke Sini</div>
                    <div style="font-size:10.5px; color:var(--text-muted); margin-top:3px;">Format yang didukung: .xlsx, .xls, .csv</div>
                    <input type="file" id="excelFileInput" accept=".xlsx, .xls, .csv" style="display:none;" onchange="handleExcelUpload(event)">
                </div>

                <div id="importPreviewArea" style="display:none;">
                    <div style="font-weight:600; margin-bottom:6px; display:flex; justify-content:space-between;">
                        <span>Preview Data Excel: <strong id="importRowCount" style="color:var(--primary);">0</strong> baris terdeteksi</span>
                        <span id="importStatusNote" style="font-size:11px;"></span>
                    </div>
                    <div style="max-height: 250px; overflow: auto; border: 1px solid var(--border-color); border-radius: 4px;">
                        <table class="ant-table" style="font-size:10.5px;">
                            <thead>
                                <tr style="background:var(--bg-base);">
                                    <th>#</th>
                                    <th>Kode Barang</th>
                                    <th>Part No</th>
                                    <th>Uraian Barang</th>
                                    <th>HS Code</th>
                                    <th>Satuan</th>
                                    <th>Harga</th>
                                    <th>Klasifikasi</th>
                                </tr>
                            </thead>
                            <tbody id="importPreviewBody"></tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ant-btn" onclick="closeModal('modalImport')">Batal</button>
                <button type="button" class="ant-btn ant-btn-success" id="btnExecuteImport" style="display:none;" onclick="executeImport()">
                    <i class="fa-solid fa-upload"></i> Proses Simpan ke Database
                </button>
            </div>
        </div>
    </div>

    <!-- Modal Import dari IT Inventory (bc_1ab2) & Staging Pabean (bc_ceisa_barang) -->
    <div class="modal" id="modalDbImport">
        <div class="modal-content modal-xl" style="max-width:1150px; width:95%; height:90vh;">
            <div class="modal-header">
                <div style="display:flex; align-items:center; gap:8px;">
                    <span id="dbImportModalIcon" style="font-size:16px;">📥</span>
                    <h3 style="font-size:12.5px; font-weight:700;" id="dbImportModalTitle">Import Master Barang</h3>
                    <span id="dbImportSourceBadge" class="ant-badge" style="background:#e6f7ff; color:#1890ff; border:1px solid #91d5ff;">IT Inventory</span>
                    <span class="ant-badge" style="<?= $allowLowercase ? 'background:#f6ffed; color:#52c41a; border:1px solid #b7eb8f;' : 'background:#f0f5ff; color:#2f54eb; border:1px solid #adc6ff;' ?>">
                        <?= $allowLowercase ? '🔤 Allow Huruf Kecil' : '🔠 Wajib HURUF BESAR' ?>
                    </span>
                </div>
                <span style="cursor:pointer; font-size:18px; line-height:1;" onclick="closeModal('modalDbImport')">&times;</span>
            </div>
            <div class="modal-body" style="padding:10px 14px; display:flex; flex-direction:column; gap:8px;">
                <!-- Toolbar Filter & Quick Actions -->
                <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:3px; padding:6px 10px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px; flex-shrink:0;">
                    <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                        <input type="text" id="dbImportSearch" class="form-control" style="width:180px;" placeholder="Cari kode/uraian..." oninput="filterCandidateRows()">
                        <select id="dbImportFilterStatus" class="form-control" style="width:145px;" onchange="filterCandidateRows()">
                            <option value="all">Semua Status</option>
                            <option value="new">Hanya Item Baru</option>
                            <option value="exist">Hanya Item Update</option>
                            <option value="minus">⚠️ Kode '-' Dilarang</option>
                            <option value="invalid_klas">⚠️ Klasifikasi Belum Terisi</option>
                        </select>
                    </div>

                    <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                        <label style="font-size:10px; font-weight:600; color:var(--text-muted);">Set Default Klasifikasi<?= $isAdmin ? ' (KLAS)' : '' ?>:</label>
                        <select id="dbImportBulkKlas" class="form-control" style="width:160px; font-weight:600;">
                            <?php foreach ($klasList as $k): ?>
                                <option value="<?= htmlspecialchars($k['tipe']) ?>"><?= htmlspecialchars($k['tipe']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="button" class="ant-btn ant-btn-sm" style="background:var(--primary); color:#fff; border-color:var(--primary);" onclick="applyBulkKlasToSelected()">
                            <i class="fa-solid fa-check-double"></i> Terapkan ke Terpilih
                        </button>
                        <button type="button" class="ant-btn ant-btn-sm" style="background:#fa8c16; color:#fff; border-color:#fa8c16;" onclick="autoGenerateCodesForMinus()">
                            <i class="fa-solid fa-wand-magic-sparkles"></i> Auto-Kode untuk '-'
                        </button>
                        <button type="button" class="ant-btn ant-btn-sm" style="background:#722ed1; color:#fff; border-color:#722ed1;" onclick="autoResolveDiffUnits(true)" title="Otomatiskan kode barang yang sama dengan Master tapi beda satuan">
                            <i class="fa-solid fa-wand-magic-sparkles"></i> Otomatisasi Beda Satuan
                        </button>
                    </div>
                </div>

                <!-- KPI Summary Mini -->
                <div style="display:flex; gap:6px; flex-wrap:wrap; flex-shrink:0;">
                    <div class="kpi-badge">
                        <span class="kpi-title">Kandidat (Deduplikasi MAX):</span>
                        <span class="kpi-val" id="dbImportTotalCount">0</span>
                    </div>
                    <div class="kpi-badge">
                        <span class="kpi-title">Item Baru:</span>
                        <span class="kpi-val" id="dbImportNewCount" style="color:#1890ff;">0</span>
                    </div>
                    <div class="kpi-badge">
                        <span class="kpi-title">Item Update:</span>
                        <span class="kpi-val" id="dbImportExistCount" style="color:#52c41a;">0</span>
                    </div>
                    <div class="kpi-badge">
                        <span class="kpi-title">⚠️ Kode '-' Dilarang:</span>
                        <span class="kpi-val" id="dbImportMinusCount" style="color:#ff4d4f;">0</span>
                    </div>
                    <div class="kpi-badge">
                        <span class="kpi-title">⚠️ Klasifikasi Kosong:</span>
                        <span class="kpi-val" id="dbImportInvalidKlasCount" style="color:#faad14;">0</span>
                    </div>
                </div>

                <!-- Info Alert -->
                <div id="dbImportValidationAlert" style="display:none; background:#fff2f0; border:1px solid #ffccc7; border-radius:3px; padding:6px 10px; font-size:10px; color:#cf1322; flex-shrink:0;">
                    <i class="fa-solid fa-circle-exclamation"></i> <span id="dbImportValidationMsg"></span>
                </div>

                <!-- Table Preview -->
                <div style="flex:1; overflow:auto; border:1px solid var(--border-color); border-radius:3px; min-height:220px;">
                    <table class="ant-table" style="font-size:10px; width:100%;">
                        <thead>
                            <tr style="background:var(--bg-base); position:sticky; top:0; z-index:3;">
                                <th style="width:30px; text-align:center;">
                                    <input type="checkbox" id="dbImportCheckAll" onchange="toggleSelectAllCandidates(this.checked)" checked>
                                </th>
                                <th style="width:35px; text-align:center;">#</th>
                                <th style="width:80px; text-align:center;">Status</th>
                                <th style="width:200px;">Kode Barang <span style="color:red;">*</span></th>
                                <th>Uraian Barang (Nama Lengkap) <span style="color:red;">*</span></th>
                                <th style="width:90px;">HS Code</th>
                                <th style="width:75px;">Satuan</th>
                                <th style="width:180px;">Klasifikasi<?= $isAdmin ? ' (KLAS)' : '' ?> <span style="color:red;">*</span></th>
                                <th style="width:65px; text-align:center;">Jml Trx</th>
                            </tr>
                        </thead>
                        <tbody id="dbImportTableBody">
                            <tr><td colspan="9" style="text-align:center; padding:25px;">Memuat data kandidat...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer" style="display:flex; justify-content:space-between; align-items:center;">
                <div style="font-size:10.5px; color:var(--text-muted);">
                    <span id="dbImportSelectedCount" style="font-weight:700; color:var(--primary);">0</span> item dipilih untuk diimport.
                </div>
                <div style="display:flex; gap:6px;">
                    <button type="button" class="ant-btn" onclick="closeModal('modalDbImport')">Batal</button>
                    <button type="button" class="ant-btn ant-btn-primary" id="btnExecuteDbImport" onclick="executeDbImport()">
                        <i class="fa-solid fa-cloud-arrow-down"></i> Proses Import ke Master Data
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Pindah Klasifikasi -->
    <div class="modal" id="modalPindahKlas">
        <div class="modal-content" style="max-width: 620px;">
            <div class="modal-header" style="background:linear-gradient(135deg, #722ed1, #9254de); color:#fff;">
                <h3 style="font-size:12.5px; font-weight:700; color:#fff; display:flex; align-items:center; gap:8px;">
                    <i class="fa-solid fa-arrows-split-up-and-left"></i> Pindah &amp; Sinkronkan Klasifikasi Barang
                </h3>
                <span style="cursor:pointer; font-size:16px; color:#fff;" onclick="closeModal('modalPindahKlas')">&times;</span>
            </div>
            <div class="modal-body" style="padding:14px 16px; display:flex; flex-direction:column; gap:12px;">
                <!-- Tab Selector Mode -->
                <div style="display:flex; border-bottom:1px solid var(--border-color); gap:6px; padding-bottom:6px;">
                    <button type="button" id="tabBtnPindahSelected" class="ant-btn ant-btn-sm ant-btn-primary" style="font-weight:600;" onclick="switchPindahTab('selected')">
                        <i class="fa-solid fa-check-double"></i> Item Terpilih (<span id="pindahSelectedCountLabel">0</span>)
                    </button>
                    <button type="button" id="tabBtnPindahBulk" class="ant-btn ant-btn-sm" style="font-weight:600;" onclick="switchPindahTab('bulk')">
                        <i class="fa-solid fa-layer-group"></i> Pindah Massal Kategori
                    </button>
                    <button type="button" id="tabBtnSyncAll" class="ant-btn ant-btn-sm" style="font-weight:600;" onclick="switchPindahTab('sync')">
                        <i class="fa-solid fa-rotate"></i> Sinkronisasi IT Inv
                    </button>
                </div>

                <!-- Panel 1: Item Terpilih -->
                <div id="panelPindahSelected">
                    <div id="pindahSelectedAlert" style="background:rgba(114,46,209,0.08); border:1px solid rgba(114,46,209,0.25); border-radius:4px; padding:10px 12px; margin-bottom:12px; font-size:11px;">
                        <!-- Diisi via renderPindahSelectedAlert() -->
                    </div>
                    <div class="form-group" style="margin-bottom:12px;">
                        <label style="font-weight:600; font-size:11px; display:block; margin-bottom:4px;">Pindahkan ke Klasifikasi Tujuan Baru:*</label>
                        <select id="pindahSelectedTargetKlas" class="form-control" style="width:100%; font-size:11.5px; font-weight:600;">
                            <?= renderKlasGroupedOptions($klasList, $bcTipeColors, false) ?>
                        </select>
                    </div>
                    <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:8px 12px; font-size:11px; color:var(--text-muted);">
                        <label style="display:flex; align-items:center; gap:6px; cursor:pointer; color:var(--text-heading); font-weight:500;">
                            <input type="checkbox" id="pindahSelectedSync1ab2" checked>
                            <span>Sinkronkan juga klasifikasi ke seluruh transaksi IT Inventory<?= $isAdmin ? ' (bc_1ab2)' : '' ?></span>
                        </label>
                        <div style="margin-left:20px; font-size:10px; margin-top:2px;">
                            Seluruh data transaksi penerimaan, pengeluaran, dan mutasi barang ini di IT Inventory otomatis diperbarui ke klasifikasi baru.
                        </div>
                    </div>
                </div>

                <!-- Panel 2: Pindah Massal per Kategori -->
                <div id="panelPindahBulk" style="display:none;">
                    <div style="background:rgba(250,140,22,0.08); border:1px solid rgba(250,140,22,0.25); border-radius:4px; padding:10px 12px; margin-bottom:12px; font-size:11px;">
                        <i class="fa-solid fa-triangle-exclamation" style="color:#fa8c16;"></i> Fitur ini akan memindahkan <b>SEMUA barang</b> dari Klasifikasi Asal ke Klasifikasi Tujuan dalam satu langkah cepat.
                    </div>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:12px;">
                        <div class="form-group">
                            <label style="font-weight:600; font-size:11px; display:block; margin-bottom:4px;">Klasifikasi Asal (Lama):*</label>
                            <select id="pindahBulkSourceKlas" class="form-control" style="width:100%; font-size:11.5px; font-weight:600;">
                                <!-- Diisi via loadKlasSummaryForBulk() -->
                            </select>
                        </div>
                        <div class="form-group">
                            <label style="font-weight:600; font-size:11px; display:block; margin-bottom:4px;">Klasifikasi Tujuan (Baru):*</label>
                            <select id="pindahBulkTargetKlas" class="form-control" style="width:100%; font-size:11.5px; font-weight:600;">
                                <?= renderKlasGroupedOptions($klasList, $bcTipeColors, false) ?>
                            </select>
                        </div>
                    </div>
                    <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:8px 12px; font-size:11px; color:var(--text-muted);">
                        <label style="display:flex; align-items:center; gap:6px; cursor:pointer; color:var(--text-heading); font-weight:500;">
                            <input type="checkbox" id="pindahBulkSync1ab2" checked>
                            <span>Sinkronkan juga klasifikasi ke seluruh transaksi IT Inventory<?= $isAdmin ? ' (bc_1ab2)' : '' ?></span>
                        </label>
                    </div>
                </div>

                <!-- Panel 3: Sinkronisasi Menyeluruh (Sync All) -->
                <div id="panelSyncAll" style="display:none;">
                    <div style="background:rgba(24,144,255,0.08); border:1px solid rgba(24,144,255,0.25); border-radius:4px; padding:12px; font-size:11px; line-height:1.6;">
                        <div style="font-weight:700; color:#1890ff; margin-bottom:4px;">
                            <i class="fa-solid fa-circle-info"></i> Sinkronisasi Menyeluruh Master ke IT Inventory
                        </div>
                        Sistem akan mencocokkan setiap transaksi pada tabel IT Inventory<?= $isAdmin ? ' (<code>bc_1ab2</code>)' : '' ?> dengan Master Data Barang<?= $isAdmin ? ' (<code>bc_material</code>)' : '' ?> berdasarkan <b>Kode Barang</b> yang identik, dan memperbarui kolom <code>KLAS</code> transaksi agar selaras dengan master.<br><br>
                        <strong>Kapan fitur ini digunakan?</strong>
                        <ul style="margin:4px 0 0 16px; padding:0;">
                            <li>Ketika terdapat transaksi barang di IT Inventory yang memiliki klasifikasi berbeda atau kosong.</li>
                            <li>Setelah mengoreksi atau mengubah klasifikasi master barang agar semua laporan mutasi IT Inventory otomatis terupdate.</li>
                        </ul>
                    </div>
                </div>
            </div>
            <div class="modal-footer" style="padding:10px 16px; display:flex; justify-content:flex-end; gap:8px;">
                <button type="button" class="ant-btn" onclick="closeModal('modalPindahKlas')">Batal</button>
                <button type="button" id="btnExecutePindah" class="ant-btn" style="background:#722ed1; color:#fff; border-color:#722ed1; font-weight:600;" onclick="executePindahKlas()">
                    <i class="fa-solid fa-check"></i> Proses Pindah Klasifikasi
                </button>
            </div>
        </div>
    </div>

    <!-- Modal Auto-Klasifikasi HS Code & Satuan (Preview + Log) -->
    <div class="modal" id="modalAutoKlasHs">
        <div class="modal-content" style="max-width: 1180px; width: 96vw; max-height: 94vh; display: flex; flex-direction: column;">
            <div class="modal-header" style="background:linear-gradient(135deg, #08979c, #13c2c2); color:#fff; padding: 10px 16px; flex-shrink: 0;">
                <h3 style="font-size:13px; font-weight:700; color:#fff; display:flex; align-items:center; gap:8px; margin: 0;">
                    <i class="fa-solid fa-microchip"></i> Auto-Perbaikan KLAS Berdasarkan HS Code &amp; Satuan (PT Framas)
                </h3>
                <span style="cursor:pointer; font-size:16px; color:#fff;" onclick="closeModal('modalAutoKlasHs')">&times;</span>
            </div>
            <div class="modal-body" style="padding:12px 16px; display:flex; flex-direction:column; gap:10px; overflow:hidden; flex:1;">
                <!-- Info Aturan Pabrik Plastik Framas -->
                <div style="background:rgba(19,194,194,0.08); border:1px solid rgba(19,194,194,0.3); border-radius:4px; padding:8px 12px; font-size:10.5px; display:flex; flex-wrap:wrap; gap:10px; align-items:center; justify-content:space-between;">
                    <div>
                        <b>Aturan Otomatis HS &amp; Satuan:</b>
                        <span style="margin-left:6px;">🟢 <b>Finished Goods</b>: Satuan <code>PR/PRS/NPR</code> atau HS <code>6406*</code></span>
                        <span style="margin-left:8px;">🟡 <b>Raw Materials</b>: HS <code>3901-3914</code>, <code>3204-3207</code>, <code>3812/3824/4002</code> + Satuan <code>KG/KGM</code></span>
                        <span style="margin-left:8px;">🟣 <b>Mold</b>: HS <code>8480*</code></span>
                        <span style="margin-left:8px;">🔵 <b>Machine/Part/Tools</b>: HS <code>8477*/8204-8209/8481-8484</code></span>
                        <span style="margin-left:8px;">🟠 <b>Wastes</b>: HS <code>3915*/7204*</code></span>
                    </div>
                    <div style="display:flex; gap:10px; font-size:10.5px;">
                        <span>Dipindai: <b id="autoHsStatScanned">0</b></span>
                        <span>Terdeteksi: <b id="autoHsStatFound" style="color:#08979c;">0</b></span>
                        <span>High: <b id="autoHsStatHigh" style="color:#389e0d;">0</b></span>
                        <span>Review: <b id="autoHsStatMed" style="color:#d46b08;">0</b></span>
                    </div>
                </div>

                <!-- Controls -->
                <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                    <select id="autoHsPlant" class="form-control" style="width:160px; font-weight:600; font-size:11px;" onchange="loadAutoKlasHsPreview()">
                        <option value="ALL">🌐 SEMUA PLANT</option>
                        <option value="FRM-1">🏭 Plant 1 (FRM-1)</option>
                        <option value="FRM-2">🏭 Plant 2 (FRM-2)</option>
                        <option value="FRM-3">🏭 Plant 3 (FRM-3)</option>
                        <option value="PDPLB">📦 PDPLB</option>
                    </select>
                    <input type="text" id="autoHsSearch" class="form-control" style="flex:1; min-width:180px; font-size:11px;" placeholder="Cari Kode Barang, Uraian, HS Code, Satuan..." oninput="filterAutoKlasHsTable()">
                    <select id="autoHsConfFilter" class="form-control" style="width:140px; font-size:11px;" onchange="filterAutoKlasHsTable()">
                        <option value="ALL">Semua Keyakinan</option>
                        <option value="HIGH">HIGH (Akurat)</option>
                        <option value="MEDIUM">REVIEW (Cek Ulang)</option>
                    </select>
                    <button type="button" class="ant-btn ant-btn-sm" onclick="selectAutoHsByConfidence('HIGH')" title="Centang semua HIGH confidence">✓ Pilih HIGH</button>
                    <button type="button" class="ant-btn ant-btn-sm" onclick="selectAutoHsByConfidence('ALL')" title="Centang semua kandidat">✓ Pilih Semua</button>
                    <button type="button" class="ant-btn ant-btn-sm" onclick="selectAutoHsByConfidence('NONE')" title="Kosongkan centang">✕ Kosongkan</button>
                    <button type="button" class="ant-btn ant-btn-sm" onclick="openKlasAuditLogModal()" style="background:#531dab; color:#fff; border-color:#531dab;"><i class="fa-solid fa-clock-rotate-left"></i> Lihat Log</button>
                </div>

                <!-- Transition Chips -->
                <div id="autoHsTransitionChips" style="display:flex; gap:5px; flex-wrap:wrap;"></div>

                <!-- Table -->
                <div style="flex:1; overflow:auto; border:1px solid var(--border-color); border-radius:4px;">
                    <table class="ant-table" style="width:100%; border-collapse:collapse; font-size:11px;">
                        <thead style="position:sticky; top:0; z-index:2; background:var(--bg-card);">
                            <tr>
                                <th style="width:32px; text-align:center;"><input type="checkbox" id="autoHsChkAll" onchange="toggleSelectAllAutoHs(this.checked)"></th>
                                <th style="width:65px; text-align:center;">Plant</th>
                                <th style="width:130px;">Kode Barang</th>
                                <th>Uraian Barang</th>
                                <th style="width:85px; text-align:center;">HS Code</th>
                                <th style="width:60px; text-align:center;">Satuan</th>
                                <th style="width:120px;">KLAS Lama</th>
                                <th style="width:145px;">KLAS Baru (Target)</th>
                                <th style="width:240px;">Alasan Deteksi HS / Satuan</th>
                            </tr>
                        </thead>
                        <tbody id="autoHsTbody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer" style="padding:10px 16px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                <label style="display:flex; align-items:center; gap:6px; font-size:11px; cursor:pointer;">
                    <input type="checkbox" id="autoHsSyncTx" checked>
                    <span>Sinkronkan otomatis ke transaksi IT Inventory (<code>bc_1ab2</code>, <code>bc_1ab</code>, issue) &amp; simpan seluruh riwayat ke Audit Log (<code>bc_klas_log</code>)</span>
                </label>
                <div style="display:flex; gap:8px;">
                    <button type="button" class="ant-btn" onclick="closeModal('modalAutoKlasHs')">Tutup</button>
                    <button type="button" class="ant-btn" style="background:#13c2c2; color:#fff; border-color:#13c2c2; font-weight:700;" onclick="executeAutoKlasHsApply()">
                        <i class="fa-solid fa-wand-magic-sparkles"></i> Terapkan Perbaikan (<span id="autoHsBtnCount">0</span> Item) &amp; Catat Log
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Riwayat Audit Log Perubahan KLAS (bc_klas_log) -->
    <div class="modal" id="modalKlasAuditLog">
        <div class="modal-content" style="max-width: 1180px; width: 96vw; max-height: 92vh; display: flex; flex-direction: column;">
            <div class="modal-header" style="background:linear-gradient(135deg, #391085, #722ed1); color:#fff; padding: 10px 16px; flex-shrink: 0;">
                <h3 style="font-size:13px; font-weight:700; color:#fff; display:flex; align-items:center; gap:8px; margin: 0;">
                    <i class="fa-solid fa-clock-rotate-left"></i> Audit Log Riwayat Perubahan KLAS (bc_klas_log)
                </h3>
                <span style="cursor:pointer; font-size:16px; color:#fff;" onclick="closeModal('modalKlasAuditLog')">&times;</span>
            </div>
            <div class="modal-body" style="padding:12px 16px; display:flex; flex-direction:column; gap:10px; overflow:hidden; flex:1;">
                <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                    <select id="klasLogPlant" class="form-control" style="width:160px; font-weight:600; font-size:11px;" onchange="loadKlasAuditLog()">
                        <option value="ALL">🌐 SEMUA PLANT</option>
                        <option value="FRM-1">🏭 Plant 1 (FRM-1)</option>
                        <option value="FRM-2">🏭 Plant 2 (FRM-2)</option>
                        <option value="FRM-3">🏭 Plant 3 (FRM-3)</option>
                        <option value="PDPLB">📦 PDPLB</option>
                    </select>
                    <input type="text" id="klasLogSearch" class="form-control" style="flex:1; min-width:200px; font-size:11px;" placeholder="Cari Kode Barang, Uraian, KLAS Lama/Baru, Alasan, User..." onkeyup="if(event.key==='Enter') loadKlasAuditLog()">
                    <button type="button" class="ant-btn ant-btn-primary ant-btn-sm" onclick="loadKlasAuditLog()"><i class="fa-solid fa-magnifying-glass"></i> Muat Ulang</button>
                    <button type="button" class="ant-btn ant-btn-success ant-btn-sm" onclick="exportKlasAuditLogExcel()"><i class="fa-solid fa-file-excel"></i> Export Excel Log</button>
                    <span id="klasLogTotalBadge" style="background:rgba(114,46,209,0.12); color:#722ed1; font-weight:700; padding:3px 10px; border-radius:12px; font-size:10.5px;">Total: 0 Log</span>
                </div>
                <div style="flex:1; overflow:auto; border:1px solid var(--border-color); border-radius:4px;">
                    <table class="ant-table" style="width:100%; border-collapse:collapse; font-size:11px;">
                        <thead style="position:sticky; top:0; z-index:2; background:var(--bg-card);">
                            <tr>
                                <th style="width:130px;">Waktu</th>
                                <th style="width:65px; text-align:center;">Plant</th>
                                <th style="width:125px;">Kode Barang</th>
                                <th>Uraian</th>
                                <th style="width:110px;">KLAS Lama</th>
                                <th style="width:110px;">KLAS Baru</th>
                                <th style="width:220px;">Alasan HS / Satuan</th>
                                <th style="width:110px; text-align:center;">Baris Terdampak</th>
                                <th style="width:105px;">User / Scope</th>
                            </tr>
                        </thead>
                        <tbody id="klasLogTbody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer" style="padding:10px 16px; display:flex; justify-content:space-between; align-items:center;">
                <a href="klas_koreksi.php" target="_blank" style="font-size:11px; color:#722ed1; text-decoration:none; font-weight:600;"><i class="fa-solid fa-arrow-up-right-from-square"></i> Buka Halaman Lengkap Koreksi &amp; Audit KLAS</a>
                <button type="button" class="ant-btn" onclick="closeModal('modalKlasAuditLog')">Tutup</button>
            </div>
        </div>
    </div>

    <!-- Modal Fix / Merge Kode Dobel (Redesigned) -->
    <div class="modal" id="modalMergeKode">
        <div class="modal-content" style="max-width: 1140px; width: 95vw; max-height: 94vh; display: flex; flex-direction: column;">
            <div class="modal-header" style="background:linear-gradient(135deg, #c41d7f, #eb2f96); color:#fff; padding: 10px 16px; flex-shrink: 0;">
                <h3 style="font-size:13px; font-weight:700; color:#fff; display:flex; align-items:center; gap:8px; margin: 0;">
                    <i class="fa-solid fa-code-merge"></i> Fix / Merge Kode Barang Dobel (Penyatuan Kode Unik)
                </h3>
                <span style="cursor:pointer; font-size:18px; color:#fff;" onclick="closeModal('modalMergeKode')">&times;</span>
            </div>
            <div class="modal-body" style="padding:12px 16px; display:flex; flex-direction:column; gap:10px; overflow-y: auto; flex: 1;">
                <!-- Info Penjelasan -->
                <div style="background:rgba(196,29,127,0.06); border:1px solid rgba(196,29,127,0.22); border-radius:4px; padding:8px 12px; font-size:10.5px; line-height:1.4; display: flex; justify-content: space-between; align-items: center; gap: 10px;">
                    <div>
                        <i class="fa-solid fa-circle-info" style="color:#c41d7f;"></i> 
                        Centang 2 atau lebih barang dengan nama/uraian sama atau mirip untuk digabungkan menjadi <b>1 Kode Barang Utama</b>. Riwayat mutasi (IT Inventory, Traceability, Pengeluaran) otomatis dialihkan.
                    </div>
                    <div style="font-weight: 700; color: #c41d7f; white-space: nowrap;">
                        <span id="mergeSelectedBadge" class="badge" style="background:#c41d7f; color:#fff; font-size:10px; padding:3px 8px; border-radius:10px;">0 barang dipilih</span>
                    </div>
                </div>

                <!-- Toolbar Filter & Pencarian -->
                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <div style="flex:1; min-width:260px; position:relative;">
                        <i class="fa-solid fa-magnifying-glass" style="position:absolute; left:8px; top:6px; color:var(--text-muted); font-size:11px;"></i>
                        <input type="text" id="mergeSearchInput" class="form-control" placeholder="Cari Nama Barang / Uraian, Kode, HS Code..." style="width:100%; padding-left:26px; font-size:10.5px; height:26px;" oninput="filterMergeMaterialsTable()">
                    </div>
                    <button type="button" class="ant-btn ant-btn-sm" id="btnMergeFilterDupOnly" style="background:#fff0f6; color:#c41d7f; border-color:#ffadd2; font-weight:600;" onclick="toggleMergeDupOnly()">
                        <i class="fa-solid fa-copy"></i> Hanya Tampilkan Uraian Dobel (<span id="mergeDupCount">0</span>)
                    </button>
                    <button type="button" class="ant-btn ant-btn-sm" onclick="clearMergeTableFilters()">
                        <i class="fa-solid fa-arrows-rotate"></i> Tampilkan Semua (<span id="mergeTotalCount">0</span>)
                    </button>
                    <button type="button" class="ant-btn ant-btn-sm" style="color:var(--danger);" onclick="clearMergeSelection()" title="Batalkan semua pilihan centang">
                        <i class="fa-solid fa-xmark"></i> Reset Centang
                    </button>
                </div>

                <!-- Banner Validasi Satuan -->
                <div id="mergeUnitValidationAlert" style="display:none; padding:7px 12px; border-radius:4px; font-size:11px; line-height:1.4;"></div>

                <!-- Tabel Data Barang (Sorted by Uraian, HS, Satuan) -->
                <div style="border:1px solid var(--border-color); border-radius:4px; overflow-y:auto; max-height:280px; background:var(--bg-card);">
                    <table class="dw" style="width:100%; border-collapse:collapse; font-size:9.5px;" id="mergeMaterialsTable">
                        <thead>
                            <tr style="position:sticky; top:0; z-index:2; background:var(--table-head-bg);">
                                <th style="width:32px; text-align:center;"><input type="checkbox" id="checkAllMergeVisible" onchange="toggleSelectAllMergeVisible(this.checked)"></th>
                                <th style="width:36px; text-align:center;">#</th>
                                <th style="cursor:pointer; min-width:140px;" onclick="sortMergeMaterials('kode_barang')">KODE BARANG <i class="fa-solid fa-sort" id="sortIcon_kode_barang"></i></th>
                                <th style="cursor:pointer; min-width:240px;" onclick="sortMergeMaterials('uraian')">URAIAN / NAMA BARANG <i class="fa-solid fa-sort-up" id="sortIcon_uraian" style="color:#c41d7f;"></i></th>
                                <th style="cursor:pointer; width:90px; text-align:center;" onclick="sortMergeMaterials('pos_tarif')">HS CODE <i class="fa-solid fa-sort" id="sortIcon_pos_tarif"></i></th>
                                <th style="cursor:pointer; width:65px; text-align:center;" onclick="sortMergeMaterials('kode_satuan')">SATUAN <i class="fa-solid fa-sort" id="sortIcon_kode_satuan"></i></th>
                                <th style="width:100px;">KLASIFIKASI</th>
                                <th style="cursor:pointer; width:75px; text-align:right;" onclick="sortMergeMaterials('jml_transaksi')">TRANSAKSI <i class="fa-solid fa-sort" id="sortIcon_jml_transaksi"></i></th>
                                <th style="width:105px; text-align:center;">AKSI CEPAT</th>
                            </tr>
                        </thead>
                        <tbody id="mergeMaterialsTableBody">
                            <tr><td colspan="9" style="text-align:center; padding:20px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memuat data barang...</td></tr>
                        </tbody>
                    </table>
                </div>

                <!-- Panel Pemilihan Kode Utama & Opsi Sinkronisasi -->
                <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:10px 14px; display:flex; flex-direction:column; gap:8px;">
                    <div style="display:flex; gap:14px; align-items:center; justify-content:space-between; flex-wrap:wrap;">
                        <div style="flex:1; min-width:320px;">
                            <label style="font-weight:700; font-size:11px; color:#c41d7f; margin-bottom:4px; display:block;">
                                Tentukan 1 Kode Barang Utama (Target):*
                            </label>
                            <div style="display:flex; gap:8px; align-items:center;">
                                <select id="mergeTargetSelect" class="form-control" style="flex:1; font-weight:700; font-size:11px; height:28px;" onchange="onMergeTargetSelectChanged()">
                                    <option value="">-- Centang item di tabel atas terlebih dahulu --</option>
                                </select>
                                <span style="font-size:10px; color:var(--text-muted);">atau</span>
                                <input type="text" id="mergeTargetCustom" class="form-control" placeholder="Ketik kode baru..." style="width:160px; font-weight:700; font-size:11px; height:28px;" oninput="onMergeTargetCustomChanged()">
                            </div>
                        </div>
                        <div style="display:flex; gap:10px; align-items:center; font-size:10px; flex-wrap:wrap;">
                            <label style="display:flex; align-items:center; gap:4px; cursor:pointer;">
                                <input type="checkbox" id="mergeSync1ab2" checked onchange="triggerMergePreview()"> IT Inventory
                            </label>
                            <label style="display:flex; align-items:center; gap:4px; cursor:pointer;">
                                <input type="checkbox" id="mergeSyncTrace" checked onchange="triggerMergePreview()"> Traceability
                            </label>
                            <label style="display:flex; align-items:center; gap:4px; cursor:pointer;">
                                <input type="checkbox" id="mergeSyncIssue" checked onchange="triggerMergePreview()"> Pengeluaran
                            </label>
                            <label style="display:flex; align-items:center; gap:4px; cursor:pointer;">
                                <input type="checkbox" id="mergeSyncSo" checked onchange="triggerMergePreview()"> SO / Revisi
                            </label>
                            <label style="display:flex; align-items:center; gap:4px; cursor:pointer; font-weight:600; color:#cf1322;">
                                <input type="checkbox" id="mergeCleanMaster" checked onchange="triggerMergePreview()"> Hapus Kode Lama dari Master
                            </label>
                        </div>
                    </div>
                </div>

                <!-- Bagian Pratinjau Dampak Update -->
                <div id="mergeImpactBox" style="background:#f6ffed; border:1px solid #b7eb8f; border-radius:4px; padding:8px 12px; font-size:11px; display:none;">
                    <div style="font-weight:700; color:#52c41a; display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
                        <span><i class="fa-solid fa-magnifying-glass-chart"></i> Pratinjau Dampak Penggabungan Kode:</span>
                        <button type="button" class="ant-btn ant-btn-sm" style="font-size:10px; padding:1px 6px;" onclick="triggerMergePreview()"><i class="fa-solid fa-arrows-rotate"></i> Cek Ulang</button>
                    </div>
                    <div style="display:grid; grid-template-columns:repeat(4, 1fr); gap:8px; text-align:center;">
                        <div style="background:#fff; border:1px solid #d9d9d9; border-radius:4px; padding:4px;">
                            <div style="font-size:9.5px; color:var(--text-muted);">IT Inventory</div>
                            <div id="impactCnt1ab2" style="font-size:13px; font-weight:700; color:#1890ff;">0</div>
                        </div>
                        <div style="background:#fff; border:1px solid #d9d9d9; border-radius:4px; padding:4px;">
                            <div style="font-size:9.5px; color:var(--text-muted);">Traceability</div>
                            <div id="impactCntTrace" style="font-size:13px; font-weight:700; color:#722ed1;">0</div>
                        </div>
                        <div style="background:#fff; border:1px solid #d9d9d9; border-radius:4px; padding:4px;">
                            <div style="font-size:9.5px; color:var(--text-muted);">Pengeluaran</div>
                            <div id="impactCntIssue" style="font-size:13px; font-weight:700; color:#fa8c16;">0</div>
                        </div>
                        <div style="background:#fff; border:1px solid #d9d9d9; border-radius:4px; padding:4px;">
                            <div style="font-size:9.5px; color:var(--text-muted);">Master Barang Dihapus</div>
                            <div id="impactCntMat" style="font-size:13px; font-weight:700; color:#eb2f96;">0</div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer" style="padding:10px 16px; display:flex; justify-content:space-between; align-items:center; flex-shrink: 0;">
                <div id="mergeStatusSummary" style="font-size:11px; color:var(--text-muted);">
                    Centang minimal 2 barang dengan nama sama untuk digabungkan.
                </div>
                <div style="display:flex; gap:8px;">
                    <button type="button" class="ant-btn" onclick="closeModal('modalMergeKode')">Batal</button>
                    <button type="button" id="btnExecuteMerge" class="ant-btn" style="background:#c41d7f; color:#fff; border-color:#c41d7f; font-weight:700; height:28px; padding:0 14px;" disabled onclick="executeMergeKode()">
                        <i class="fa-solid fa-code-merge"></i> Gabungkan Jadi 1 Kode Utama
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Audit & Koreksi Satuan Master (bc_material) vs Standar CEISA 4.0 (bc_ceisa_reff) -->
    <div class="modal" id="modalKoreksiSatuan">
        <div class="modal-content" style="max-width: 980px;">
            <div class="modal-header" style="background:linear-gradient(135deg, #eb2f96, #722ed1); color:#fff;">
                <h3 style="font-size:12.5px; font-weight:700; color:#fff; display:flex; align-items:center; gap:8px;">
                    <i class="fa-solid fa-spell-check"></i> Audit &amp; Koreksi Satuan Master Barang (Standar CEISA 4.0)
                </h3>
                <span style="cursor:pointer; font-size:16px; color:#fff;" onclick="closeModal('modalKoreksiSatuan')">&times;</span>
            </div>
            <div class="modal-body" style="padding:14px 16px; display:flex; flex-direction:column; gap:12px;">
                <!-- Info Penjelasan -->
                <div style="background:rgba(235,47,150,0.08); border:1px solid rgba(235,47,150,0.25); border-radius:4px; padding:10px 12px; font-size:11px; line-height:1.5;">
                    <i class="fa-solid fa-circle-info" style="color:#eb2f96;"></i> 
                    Sistem Bea Cukai CEISA 4.0 mewajibkan kode satuan internasional <b>UN/CEFACT Rec 20</b> (tabel <code>bc_ceisa_reff</code>). 
                    Kode satuan lama seperti <code>KG</code> harus menggunakan <code>KGM</code>, <code>PCS</code> menjadi <code>PCE</code>, dan <code>ROL</code> menjadi <code>RO</code> (sedangkan <code>PR</code> tetap diperbolehkan).
                    Modul ini mengaudit seluruh <b>Master Data Barang</b> (<code>bc_material</code>) yang kodenya belum memenuhi standar kepabeanan dan memfasilitasi perbaikan cepat.
                </div>

                <!-- KPI Ringkasan Satuan Invalid -->
                <div style="display:grid; grid-template-columns:repeat(3, 1fr); gap:8px; text-align:center;">
                    <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:8px 6px;">
                        <div style="font-size:9.5px; color:var(--text-muted); font-weight:600; text-transform:uppercase;">Jenis Satuan Tidak Standar</div>
                        <div id="kpiInvalidSatuanCount" style="font-size:15px; font-weight:700; color:#eb2f96;">0 jenis</div>
                    </div>
                    <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:8px 6px;">
                        <div style="font-size:9.5px; color:var(--text-muted); font-weight:600; text-transform:uppercase;">Total Item Barang Terdampak</div>
                        <div id="kpiInvalidSatuanTotalItems" style="font-size:15px; font-weight:700; color:#fa8c16;">0 item</div>
                    </div>
                    <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:8px 6px;">
                        <div style="font-size:9.5px; color:var(--text-muted); font-weight:600; text-transform:uppercase;">Status Referensi CEISA 4.0</div>
                        <div id="kpiInvalidSatuanStatus" style="font-size:15px; font-weight:700; color:#52c41a;">Memeriksa...</div>
                    </div>
                </div>

                <!-- Tabel Koreksi Satuan Master -->
                <div style="max-height:320px; overflow-y:auto; border:1px solid var(--border-color); border-radius:4px;">
                    <table class="ant-table" style="font-size:10.5px;">
                        <thead>
                            <tr style="background:var(--bg-base);">
                                <th style="width:35px; text-align:center;">#</th>
                                <th style="text-align:center;">Satuan Master Saat Ini<br><small style="font-weight:normal; color:#ff4d4f;">(Bukan CEISA)</small></th>
                                <th style="text-align:right;">Jml Item</th>
                                <th>Contoh Kode &amp; Uraian Barang</th>
                                <th style="min-width:180px;">Rekomendasi Standar CEISA 4.0</th>
                                <th style="text-align:center; width:120px;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="invalidSatuanTableBody">
                            <tr>
                                <td colspan="6" style="text-align:center; padding:15px; color:var(--text-muted);">
                                    <i class="fa-solid fa-spinner fa-spin"></i> Memeriksa kode satuan master...
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer" style="padding:10px 16px; display:flex; justify-content:space-between; align-items:center;">
                <button type="button" class="ant-btn" onclick="closeModal('modalKoreksiSatuan')">Tutup</button>
                <div style="display:flex; gap:8px;">
                    <button type="button" class="ant-btn" style="border-color:#eb2f96; color:#eb2f96; font-weight:600;" onclick="loadInvalidSatuanReport()">
                        <i class="fa-solid fa-arrows-rotate"></i> Refresh Audit
                    </button>
                    <button type="button" id="btnFixAllSatuanAuto" class="ant-btn" style="background:#eb2f96; color:#fff; border-color:#eb2f96; font-weight:700;" onclick="executeFixAllInvalidSatuanAuto()">
                        <i class="fa-solid fa-bolt"></i> Auto-Perbaiki SEMUA Satuan Master ke Standar CEISA
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Laporan & Perbaikan Satuan Beda -->
    <div class="modal" id="modalFixSatuan">
        <div class="modal-content" style="max-width: 1050px;">
            <div class="modal-header" style="background:linear-gradient(135deg, #08979c, #13c2c2); color:#fff;">
                <h3 style="font-size:12.5px; font-weight:700; color:#fff; display:flex; align-items:center; gap:8px;">
                    <i class="fa-solid fa-scale-balanced"></i> Laporan &amp; Perbaikan Satuan Berbeda (Fix Satuan)
                </h3>
                <span style="cursor:pointer; font-size:16px; color:#fff;" onclick="closeModal('modalFixSatuan')">&times;</span>
            </div>
            <div class="modal-body" style="padding:14px 16px; display:flex; flex-direction:column; gap:12px;">
                <!-- Info Penjelasan -->
                <div style="background:rgba(19,194,194,0.08); border:1px solid rgba(19,194,194,0.25); border-radius:4px; padding:10px 12px; font-size:11px; line-height:1.5;">
                    <i class="fa-solid fa-circle-info" style="color:#08979c;"></i> 
                    Laporan ini mendeteksi item di mana <b>Satuan Transaksi IT Inventory</b> berbeda dengan <b>Satuan Master Data Barang</b> (<code>bc_material</code>).<br>
                    <b>Aturan Integritas Kepabeanan:</b> Jika Satuan Transaksi sudah sesuai standar CEISA (misal: <code>NPR</code> atau <code>KGM</code>) sedangkan Satuan Master masih kode lokal lama (misal: <code>PR</code> atau <code>KG</code>), pilih opsi <b>"⭐ Perbarui Satuan Master ke Standar CEISA Transaksi"</b> agar Master Data patuh pada standar Bea Cukai tanpa merusak riwayat transaksi.
                </div>

                <!-- KPI Ringkasan Beda Satuan -->
                <div style="display:grid; grid-template-columns:repeat(5, 1fr); gap:8px; text-align:center;">
                    <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:8px 6px;">
                        <div style="font-size:9.5px; color:var(--text-muted); font-weight:600; text-transform:uppercase;">Item Beda Satuan</div>
                        <div id="kpiDiffTotalItems" style="font-size:15px; font-weight:700; color:#08979c;">0</div>
                    </div>
                    <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:8px 6px;">
                        <div style="font-size:9.5px; color:var(--text-muted); font-weight:600; text-transform:uppercase;">Update Master (CEISA)</div>
                        <div id="kpiDiffNeedUpdateMaster" style="font-size:15px; font-weight:700; color:#1890ff;">0 item</div>
                    </div>
                    <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:8px 6px;">
                        <div style="font-size:9.5px; color:var(--text-muted); font-weight:600; text-transform:uppercase;">IT Inventory<?= $isAdmin ? ' (bc_1ab2)' : '' ?></div>
                        <div id="kpiDiff1ab2" style="font-size:15px; font-weight:700; color:#52c41a;">0 baris</div>
                    </div>
                    <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:8px 6px;">
                        <div style="font-size:9.5px; color:var(--text-muted); font-weight:600; text-transform:uppercase;">Pengeluaran<?= $isAdmin ? ' (bc_issue_dtl)' : '' ?></div>
                        <div id="kpiDiffIssue" style="font-size:15px; font-weight:700; color:#fa8c16;">0 baris</div>
                    </div>
                    <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:8px 6px;">
                        <div style="font-size:9.5px; color:var(--text-muted); font-weight:600; text-transform:uppercase;">Stock Opname<?= $isAdmin ? ' (bc_so)' : '' ?></div>
                        <div id="kpiDiffSo" style="font-size:15px; font-weight:700; color:#722ed1;">0 baris</div>
                    </div>
                </div>

                <!-- Filter & Pencarian Laporan -->
                <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap;">
                    <div style="display:flex; gap:8px; align-items:center; flex:1;">
                        <input type="text" id="diffSatuanSearch" class="form-control" placeholder="Cari Kode atau Uraian Barang..." style="max-width:260px; font-size:11px;" oninput="filterDiffSatuanTable()">
                        <select id="diffSatuanModulFilter" class="form-control" style="max-width:180px; font-size:11px;" onchange="filterDiffSatuanTable()">
                            <option value="">-- Semua Modul --</option>
                            <option value="IT Inventory">IT Inventory</option>
                            <option value="Pengeluaran">Pengeluaran</option>
                            <option value="Stock Opname">Stock Opname</option>
                        </select>
                    </div>
                    <div>
                        <button type="button" class="ant-btn ant-btn-sm" onclick="loadDiffSatuanReport()">
                            <i class="fa-solid fa-arrows-rotate"></i> Refresh Laporan
                        </button>
                    </div>
                </div>

                <!-- Tabel Laporan Beda Satuan -->
                <div style="max-height:320px; overflow-y:auto; border:1px solid var(--border-color); border-radius:4px;">
                    <table class="ant-table" style="font-size:10.5px;">
                        <thead>
                            <tr style="background:var(--bg-base);">
                                <th style="width:30px; text-align:center;">
                                    <input type="checkbox" id="checkAllDiffSatuan" onchange="toggleSelectAllDiffSatuan(this)">
                                </th>
                                <th style="width:30px; text-align:center;">#</th>
                                <th>Kode Barang</th>
                                <th>Uraian Barang</th>
                                <th>Klasifikasi</th>
                                <th style="text-align:center;">Satuan Master<br><small style="font-weight:normal;">(bc_material)</small></th>
                                <th style="text-align:center;">Satuan Transaksi<br><small style="font-weight:normal;">(IT Inventory)</small></th>
                                <th style="text-align:center;">Rekomendasi CEISA 4.0</th>
                                <th>Modul Transaksi</th>
                                <th style="text-align:right;">Jml Transaksi</th>
                                <th style="text-align:center; width:130px;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="diffSatuanTableBody">
                            <tr>
                                <td colspan="11" style="text-align:center; padding:15px; color:var(--text-muted);">
                                    <i class="fa-solid fa-spinner fa-spin"></i> Memuat laporan perbedaan satuan...
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer" style="padding:10px 16px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                <div style="font-size:11px; color:var(--text-muted);">
                    <span id="diffSatuanSelectedCount" style="font-weight:700; color:#08979c;">0</span> item dipilih.
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="button" class="ant-btn" onclick="closeModal('modalFixSatuan')">Tutup</button>
                    <button type="button" id="btnSyncSelectedToMaster" class="ant-btn" style="border-color:#1890ff; color:#1890ff; font-weight:600;" onclick="executeSyncSatuan('to_master', 'selected')" disabled>
                        <i class="fa-solid fa-arrow-left"></i> Perbarui Master Terpilih
                    </button>
                    <button type="button" id="btnSyncAllToMaster" class="ant-btn" style="background:#1890ff; color:#fff; border-color:#1890ff; font-weight:700;" onclick="executeSyncSatuan('to_master', 'all')">
                        <i class="fa-solid fa-star"></i> ⭐ Perbarui Satuan Master ke Standar CEISA Transaksi
                    </button>
                    <button type="button" id="btnSyncAllToTrans" class="ant-btn" style="border-color:#08979c; color:#08979c; font-weight:600;" onclick="executeSyncSatuan('to_transaksi', 'all')">
                        <i class="fa-solid fa-rotate"></i> Selaraskan Transaksi ke Master
                    </button>
                </div>
            </div>
        </div>
    </div>
    </div>

    <!-- Modal Approval Pengajuan Kode Barang & Mapping Supplier -->
    <div class="modal" id="modalApproval">
        <div class="modal-content" style="max-width: 1200px; width: 95%;">
            <div class="modal-header" style="background:#d46b08; color:#fff; padding:10px 16px;">
                <h3 style="font-size:13px; font-weight:700; margin:0; display:flex; align-items:center; gap:8px;">
                    <i class="fa-solid fa-stamp"></i> Approval Pengajuan Kode Barang (Master Data Barang &amp; Mapping Supplier)
                </h3>
                <span style="cursor:pointer; font-size:18px; color:#fff;" onclick="closeModal('modalApproval')">&times;</span>
            </div>
            <div class="modal-body" style="padding:12px 16px;">
                <div style="background:#fffbe6; border:1px solid #ffe58f; border-radius:3px; padding:6px 12px; margin-bottom:10px; font-size:10px; line-height:1.5;">
                    <i class="fa-solid fa-circle-info" style="color:#d46b08;"></i>
                    Modul ini memverifikasi seluruh permohonan pendaftaran kode barang baru dan mapping kode supplier dari proses penarikan dokumen pabean incoming.
                    Item yang disetujui akan resmi dimasukkan ke tabel <code>bc_material</code> dengan kolom <code>KODE_BARANG2</code> terisi kode supplier untuk auto-mapping otomatis di masa mendatang.
                </div>

                <!-- Filter Controls -->
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; gap:8px; flex-wrap:wrap;">
                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        <label style="font-weight:600; font-size:10px; text-transform:uppercase; color:var(--text-muted);">Status:</label>
                        <select id="approvalStatusFilter" class="form-control" style="width:180px; height:24px;" onchange="loadApprovalList()">
                            <option value="PENDING" selected>Menunggu Approval (Pending)</option>
                            <option value="ALL">Semua Pengajuan (Riwayat)</option>
                            <option value="APPROVED">Disetujui (Approved)</option>
                            <option value="REJECTED">Ditolak (Rejected)</option>
                        </select>
                        <input type="text" id="approvalSearchInput" class="form-control" style="width:220px; height:24px;" placeholder="Cari Kode, Uraian, No AJU, Pemohon..." onkeyup="if(event.key==='Enter') loadApprovalList()">
                        <button type="button" class="ant-btn ant-btn-sm ant-btn-primary" onclick="loadApprovalList()">
                            <i class="fa-solid fa-magnifying-glass"></i> Cari
                        </button>
                    </div>
                    <div style="display:flex; align-items:center; gap:6px;">
                        <button type="button" class="ant-btn ant-btn-sm" onclick="loadApprovalList()">
                            <i class="fa-solid fa-rotate"></i> Muat Ulang
                        </button>
                    </div>
                </div>

                <!-- Table Approvals -->
                <div style="max-height: 400px; overflow-y: auto; border: 1px solid var(--border-color); border-radius: 3px;">
                    <table class="ant-table" style="font-size:10px; width:100%;">
                        <thead>
                            <tr style="position:sticky; top:0; background:var(--bg-base); z-index:2;">
                                <th style="width:30px; text-align:center;">#</th>
                                <th style="width:110px;">Tgl Pengajuan</th>
                                <th style="width:80px; text-align:center;">Tipe</th>
                                <th style="width:160px;">No AJU</th>
                                <th style="width:130px;">Kode Supplier</th>
                                <th style="width:130px;">Kode Internal Usulan</th>
                                <th>Uraian Barang</th>
                                <th style="width:110px;">Klasifikasi</th>
                                <th style="width:60px; text-align:center;">Satuan</th>
                                <th style="width:130px;">Pemohon &amp; Alasan</th>
                                <th style="width:90px; text-align:center;">Status</th>
                                <th style="width:160px; text-align:center;">Aksi Admin</th>
                            </tr>
                        </thead>
                        <tbody id="approvalTableBody">
                            <tr><td colspan="12" style="text-align:center; padding:20px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memuat antrian persetujuan...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer" style="padding:8px 16px;">
                <button type="button" class="ant-btn" onclick="closeModal('modalApproval')">Tutup</button>
            </div>
        </div>
    </div>

    <!-- Modal Review & Final Approve -->
    <div class="modal" id="modalApprovalReview">
        <div class="modal-content" style="max-width: 650px;">
            <div class="modal-header" style="background:#389e0d; color:#fff; padding:8px 14px;">
                <h3 style="font-size:12px; font-weight:700; margin:0;"><i class="fa-solid fa-circle-check"></i> Verifikasi &amp; Setujui Kode Barang Baru</h3>
                <span style="cursor:pointer; font-size:16px; color:#fff;" onclick="closeModal('modalApprovalReview')">&times;</span>
            </div>
            <div class="modal-body" style="padding:12px 14px; font-size:10.5px;">
                <input type="hidden" id="revApprId">
                <div class="form-grid">
                    <div class="form-group">
                        <label>Kode Supplier / Part No Asal:</label>
                        <input type="text" id="revSuppCode" class="form-control" readonly style="background:#f5f5f5; font-family:monospace; font-weight:700; color:#cf1322;">
                    </div>
                    <div class="form-group">
                        <label>Kode Barang Internal (Disetujui):*</label>
                        <input type="text" id="revIntCode" class="form-control" style="font-family:monospace; font-weight:700; color:#096dd9;">
                    </div>
                    <div class="form-group" style="grid-column: 1 / -1;">
                        <label>Uraian Barang Lengkap:*</label>
                        <input type="text" id="revUraian" class="form-control">
                    </div>
                    <div class="form-group">
                        <label>Klasifikasi Kategori:*</label>
                        <select id="revKlas" class="form-control">
                            <?php foreach ($klasList as $k): ?>
                                <option value="<?= htmlspecialchars($k['tipe']) ?>"><?= htmlspecialchars($k['tipe']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Satuan CEISA:*</label>
                        <input type="text" id="revSatuan" class="form-control" value="PCE">
                    </div>
                    <div class="form-group">
                        <label>HS Code (Pos Tarif):</label>
                        <input type="text" id="revHs" class="form-control">
                    </div>
                    <div class="form-group">
                        <label>Model / Type / Style:</label>
                        <input type="text" id="revModel" class="form-control">
                    </div>
                    <div class="form-group" style="grid-column: 1 / -1;">
                        <label>Catatan Persetujuan Admin:</label>
                        <input type="text" id="revNotes" class="form-control" value="Disetujui &amp; diverifikasi Admin Inventory">
                    </div>
                </div>
            </div>
            <div class="modal-footer" style="padding:8px 14px;">
                <button type="button" class="ant-btn" onclick="closeModal('modalApprovalReview')">Batal</button>
                <button type="button" id="btnSubmitApprove" class="ant-btn ant-btn-success" onclick="submitApproveReview()">
                    <i class="fa-solid fa-floppy-disk"></i> Setujui &amp; Daftarkan ke Master Data
                </button>
            </div>
        </div>
    </div>

    <!-- Modal Alihkan / Map ke Master Existing -->
    <div class="modal" id="modalApprovalMap">
        <div class="modal-content" style="max-width: 650px;">
            <div class="modal-header" style="background:#096dd9; color:#fff; padding:8px 14px;">
                <h3 style="font-size:12px; font-weight:700; margin:0;"><i class="fa-solid fa-link"></i> Alihkan ke Master Barang Existing</h3>
                <span style="cursor:pointer; font-size:16px; color:#fff;" onclick="closeModal('modalApprovalMap')">&times;</span>
            </div>
            <div class="modal-body" style="padding:12px 14px; font-size:10.5px;">
                <input type="hidden" id="mapApprId">
                <div style="margin-bottom:8px;">
                    Kode Supplier Dokumen: <strong id="mapApprSuppCode" style="color:#cf1322; font-family:monospace;"></strong>
                </div>
                <div class="form-group" style="margin-bottom:8px;">
                    <label style="font-weight:600;">Cari Barang Master yang Sudah Ada:</label>
                    <input type="text" id="mapApprSearch" class="form-control" placeholder="Ketik kode atau uraian barang..." oninput="debounceApprSearch(this.value)">
                </div>

                <div id="mapApprSearchResults" style="max-height: 180px; overflow-y:auto; border:1px solid var(--border-color); border-radius:3px; background:var(--bg-base); margin-bottom:8px; padding:4px;">
                    <div style="padding:10px; text-align:center; color:var(--text-muted);">Ketik untuk mencari master barang...</div>
                </div>

                <div id="mapApprSelectedBox" style="display:none; background:#f6ffed; border:1px solid #b7eb8f; border-radius:3px; padding:8px; margin-bottom:8px;">
                    <strong>Barang Terpilih:</strong> <span id="mapApprSelectedCode" style="font-family:monospace; color:#096dd9; font-weight:700;"></span> - <span id="mapApprSelectedDesc"></span>
                </div>

                <div class="form-group">
                    <label>Catatan Pemetaan:</label>
                    <input type="text" id="mapApprNotes" class="form-control" value="Barang sebenarnya sudah ada di master, dialihkan ke kode existing">
                </div>
            </div>
            <div class="modal-footer" style="padding:8px 14px;">
                <button type="button" class="ant-btn" onclick="closeModal('modalApprovalMap')">Batal</button>
                <button type="button" id="btnSubmitApprMap" class="ant-btn ant-btn-primary" onclick="submitApprovalMap()" disabled>
                    <i class="fa-solid fa-link"></i> Simpan Pemetaan &amp; Setujui
                </button>
            </div>
        </div>
    </div>


    <!-- ============================================================= -->
    <!-- MODAL HISTORY DOKUMEN PABEAN (bc_1ab2) & CEK IDN/DN           -->
    <!-- ============================================================= -->
    <div class="modal" id="modalMaterialDocHistory">
        <div class="modal-content" style="max-width: 1320px; width: 96vw; max-height: 94vh; display: flex; flex-direction: column;">
            <div class="modal-header" style="background: linear-gradient(135deg, #0284c7, #0369a1); color: #fff; padding: 10px 16px; flex-shrink: 0;">
                <div style="display: flex; align-items: center; gap: 10px;">
                    <i class="fa-solid fa-clock-rotate-left" style="font-size: 16px;"></i>
                    <div>
                        <div style="font-size: 13px; font-weight: 700; color: #fff; line-height: 1.2;">
                            History Dokumen Pabean (bc_1ab2)
                        </div>
                        <div style="font-size: 10.5px; opacity: 0.9; color: #e0f2fe; margin-top: 1px;" id="docHistHeaderSubtitle">
                            Memuat data transaksi...
                        </div>
                    </div>
                </div>
                <div style="display: flex; align-items: center; gap: 8px;">
                    <button type="button" class="ant-btn" style="background: rgba(255,255,255,0.2); border-color: rgba(255,255,255,0.4); color: #fff; height: 26px; padding: 0 10px; font-size: 11px;" onclick="refreshCurrentDocHistory()">
                        <i class="fa-solid fa-arrows-rotate"></i> Muat Ulang
                    </button>
                    <span style="cursor: pointer; font-size: 20px; color: #fff; line-height: 1;" onclick="closeModal('modalMaterialDocHistory')">&times;</span>
                </div>
            </div>

            <!-- Header Info & KPI Strip -->
            <div style="background: var(--bg-base); border-bottom: 1px solid var(--border-color); padding: 8px 16px; flex-shrink: 0; display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between;">
                <!-- Item Info Badges -->
                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                    <span style="font-weight: 700; font-family: monospace; font-size: 13px; color: var(--primary); background: rgba(24,144,255,0.1); padding: 2px 8px; border-radius: 4px; border: 1px solid rgba(24,144,255,0.3);" id="docHistBadgeKode">
                        -
                    </span>
                    <span style="font-weight: 600; font-size: 11px; color: var(--text-color);" id="docHistBadgeUraian">-</span>
                    <span class="ant-badge" style="background: #f6ffed; border: 1px solid #b7eb8f; color: #52c41a; font-weight: 600;" id="docHistBadgeSatuan">-</span>
                    <span class="ant-badge" style="background: #fff7e6; border: 1px solid #ffd591; color: #d46b08; font-weight: 600;" id="docHistBadgeKlas">-</span>
                    <div id="docHistHarmonizedInfo" style="display: none; font-size: 10px; color: #722ed1; background: #f9f0ff; border: 1px solid #d3adf7; padding: 2px 8px; border-radius: 4px;">
                        <i class="fa-solid fa-code-merge"></i> Termasuk kode varian/lama: <strong id="docHistOldCodesList"></strong>
                    </div>
                </div>

                <!-- KPI Counters -->
                <div style="display: flex; align-items: center; gap: 8px;">
                    <div style="background: var(--bg-card); border: 1px solid var(--border-color); border-radius: 4px; padding: 3px 10px; text-align: center;">
                        <div style="font-size: 9px; color: var(--text-muted); font-weight: 600;">TOTAL TRANSAKSI</div>
                        <div style="font-size: 13px; font-weight: 700; color: var(--text-heading);" id="docHistStatTotal">0</div>
                    </div>
                    <div style="background: #f6ffed; border: 1px solid #b7eb8f; border-radius: 4px; padding: 3px 10px; text-align: center;">
                        <div style="font-size: 9px; color: #389e0d; font-weight: 700;">MASUK (INBOUND / IDN)</div>
                        <div style="font-size: 13px; font-weight: 700; color: #52c41a;" id="docHistStatMasuk">0</div>
                    </div>
                    <div style="background: #e6f7ff; border: 1px solid #91d5ff; border-radius: 4px; padding: 3px 10px; text-align: center;">
                        <div style="font-size: 9px; color: #096dd9; font-weight: 700;">KELUAR (OUTBOUND / DN)</div>
                        <div style="font-size: 13px; font-weight: 700; color: #1890ff;" id="docHistStatKeluar">0</div>
                    </div>
                    <div style="background: #f9f0ff; border: 1px solid #d3adf7; border-radius: 4px; padding: 3px 10px; text-align: center;">
                        <div style="font-size: 9px; color: #722ed1; font-weight: 700;">TOTAL DOKUMEN AJU</div>
                        <div style="font-size: 13px; font-weight: 700; color: #722ed1;" id="docHistStatAju">0</div>
                    </div>
                </div>
            </div>

            <!-- Toolbar & Filter -->
            <div style="background: var(--bg-card); padding: 8px 16px; border-bottom: 1px solid var(--border-color); display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;">
                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                    <div class="ant-btn-group" style="display: flex;">
                        <button type="button" class="ant-btn ant-btn-sm doc-hist-filter-dir active" data-dir="ALL" onclick="filterDocHistoryDir('ALL', this)">Semua Arah</button>
                        <button type="button" class="ant-btn ant-btn-sm doc-hist-filter-dir" data-dir="A" onclick="filterDocHistoryDir('A', this)"><i class="fa-solid fa-arrow-down" style="color:#52c41a;"></i> Masuk (IDN)</button>
                        <button type="button" class="ant-btn ant-btn-sm doc-hist-filter-dir" data-dir="B" onclick="filterDocHistoryDir('B', this)"><i class="fa-solid fa-arrow-up" style="color:#1890ff;"></i> Keluar (DN)</button>
                    </div>

                    <select id="docHistFilterBc" class="form-control" style="width: 140px; height: 26px; font-size: 11px;" onchange="renderFilteredDocHistoryTable()">
                        <option value="ALL">-- Semua Dokumen BC --</option>
                        <option value="23">BC 2.3 (Impor TPB)</option>
                        <option value="40">BC 4.0 (Pemasukan Lokal)</option>
                        <option value="27">BC 2.7 (Antar TPB/PLB)</option>
                        <option value="25">BC 2.5 (Pengeluaran Lokal)</option>
                        <option value="30">BC 3.0 (Ekspor)</option>
                        <option value="261">BC 2.6.1 (Subkon Keluar)</option>
                        <option value="262">BC 2.6.2 (Subkon Masuk)</option>
                        <option value="16">BC 1.6 (PLB Masuk)</option>
                        <option value="28">BC 2.8 (PLB Keluar)</option>
                    </select>

                    <div style="display: inline-flex; align-items: center; gap: 5px; background: var(--bg-base); border: 1px solid var(--border-color); padding: 0 8px; border-radius: 3px; height: 26px;">
                        <label style="font-size: 10.5px; font-weight: 600; color: var(--text-muted); white-space: nowrap; margin: 0;">
                            <i class="fa-solid fa-calendar-days" style="color: #0284c7;"></i> Range Cek IDN:
                        </label>
                        <select id="docHistDateRange" class="form-control" style="width: 140px; height: 22px; font-size: 10.5px; font-weight: 600; color: #0284c7; border: none; background: transparent; padding: 0 2px;" onchange="onDocHistDateRangeChanged()" title="Rentang toleransi hari pencarian dokumen IDN terhadap tanggal dokumen BC">
                            <option value="0">0 Hari (Tgl Sama)</option>
                            <option value="3">± 3 Hari</option>
                            <option value="7">± 7 Hari</option>
                            <option value="14">± 14 Hari</option>
                            <option value="21">± 21 Hari</option>
                            <option value="30" selected>± 30 Hari (Maksimal)</option>
                        </select>
                    </div>

                    <div style="position: relative; width: 230px;">
                        <input type="text" id="docHistSearchInput" class="form-control" placeholder="Cari AJU, No Daftar, No Bukti, Partner..." style="height: 26px; font-size: 11px; padding-left: 24px;" oninput="renderFilteredDocHistoryTable()">
                        <i class="fa-solid fa-magnifying-glass" style="position: absolute; left: 8px; top: 7px; color: var(--text-muted); font-size: 10px;"></i>
                    </div>
                </div>

                <div style="display: flex; align-items: center; gap: 8px;">
                    <button type="button" id="btnCheckAllIdnDn" class="ant-btn ant-btn-primary" style="height: 26px; font-size: 11px; font-weight: 600;" onclick="checkAllVisibleIdnDn()">
                        <i class="fa-solid fa-bolt"></i> Cek Semua IDN / DN
                    </button>
                    <button type="button" class="ant-btn" style="height: 26px; font-size: 11px;" onclick="exportDocHistoryTable()">
                        <i class="fa-solid fa-file-excel" style="color:#10b981;"></i> Ekspor (.xlsx)
                    </button>
                </div>
            </div>

            <!-- Table Body -->
            <div class="modal-body" style="padding: 0; overflow: auto; flex: 1;">
                <table class="ant-table" id="tblDocHistory" style="width: 100%; border-collapse: collapse; font-size: 11px;">
                    <thead style="position: sticky; top: 0; z-index: 10; background: var(--bg-base);">
                        <tr>
                            <th style="width: 38px; text-align: center;">#</th>
                            <th style="width: 65px; text-align: center;">Plant</th>
                            <th style="width: 105px; text-align: center;">Dokumen BC</th>
                            <th style="width: 225px; font-family: monospace;">Nomor AJU (Klik Detail)</th>
                            <th style="width: 85px; text-align: center;">No Daftar</th>
                            <th style="width: 85px; text-align: center;">Tgl Daftar</th>
                            <th style="width: 150px;">Nomor Bukti (SJ/Inv)</th>
                            <th style="min-width: 170px;">Partner (Pemasok / Penerima)</th>
                            <th style="width: 115px;">Kode Barang</th>
                            <th style="width: 85px; text-align: right;">Qty</th>
                            <th style="width: 45px; text-align: center;">Unit</th>
                            <th style="width: 175px; text-align: center;">Status Rekonsiliasi (IDN / DN)</th>
                        </tr>
                    </thead>
                    <tbody id="tblDocHistoryBody">
                        <tr>
                            <td colspan="12" style="text-align: center; padding: 25px; color: var(--text-muted);">
                                <i class="fa-solid fa-spinner fa-spin" style="font-size: 18px; color: var(--primary);"></i>
                                <div style="margin-top: 8px;">Memuat riwayat transaksi...</div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="modal-footer" style="padding: 6px 16px; background: var(--bg-base); display: flex; justify-content: space-between; align-items: center;">
                <div style="font-size: 10.5px; color: var(--text-muted);">
                    <i class="fa-solid fa-circle-info" style="color: #1890ff;"></i> Klik pada <strong>Nomor AJU</strong> untuk melihat rincian dokumen pabean, atau klik tombol <strong>Cek IDN/DN</strong> untuk memeriksa mutasi Winline ERP / Order2Cash.
                </div>
                <button type="button" class="ant-btn" onclick="closeModal('modalMaterialDocHistory')">Tutup</button>
            </div>
        </div>
    </div>

    <!-- ============================================================= -->
    <!-- MODAL DETAIL DOKUMEN AJU LENGKAP                              -->
    <!-- ============================================================= -->
    <div class="modal" id="modalAjuDetail" style="z-index: 2100;">
        <div class="modal-content" style="max-width: 1120px; width: 92vw; max-height: 92vh; display: flex; flex-direction: column;">
            <div class="modal-header" style="background: linear-gradient(135deg, #1890ff, #096dd9); color: #fff; padding: 9px 16px; flex-shrink: 0;">
                <div style="display: flex; align-items: center; gap: 8px;">
                    <i class="fa-solid fa-file-invoice" style="font-size: 15px;"></i>
                    <div>
                        <div style="font-size: 12.5px; font-weight: 700; color: #fff; line-height: 1.2;">
                            Rincian Dokumen Pabean: <span id="ajuDetailNomorAju" style="font-family: monospace;">-</span>
                        </div>
                        <div style="font-size: 10px; color: #e6f7ff; opacity: 0.9;" id="ajuDetailSubtitle">
                            Informasi Header, Lampiran &amp; Item Barang
                        </div>
                    </div>
                </div>
                <span style="cursor: pointer; font-size: 18px; color: #fff; line-height: 1;" onclick="closeModal('modalAjuDetail')">&times;</span>
            </div>

            <!-- Tab Header -->
            <div style="background: var(--bg-base); border-bottom: 1px solid var(--border-color); padding: 0 16px; display: flex; gap: 4px; flex-shrink: 0;">
                <button type="button" class="ant-btn aju-detail-tab-btn active" data-tab="tabAjuHeader" onclick="switchAjuDetailTab('tabAjuHeader', this)" style="border-radius: 0; border-top: none; border-bottom: 2px solid #1890ff; background: transparent; font-weight: 600; font-size: 11px;">
                    <i class="fa-solid fa-circle-info"></i> Header Dokumen
                </button>
                <button type="button" class="ant-btn aju-detail-tab-btn" data-tab="tabAjuBarang" onclick="switchAjuDetailTab('tabAjuBarang', this)" style="border-radius: 0; border-top: none; border-bottom: 2px solid transparent; background: transparent; font-size: 11px;">
                    <i class="fa-solid fa-boxes-stacked"></i> Rincian Barang (<span id="ajuDetailBarangCount">0</span>)
                </button>
                <button type="button" class="ant-btn aju-detail-tab-btn" data-tab="tabAjuDokumen" onclick="switchAjuDetailTab('tabAjuDokumen', this)" style="border-radius: 0; border-top: none; border-bottom: 2px solid transparent; background: transparent; font-size: 11px;">
                    <i class="fa-solid fa-paperclip"></i> Dokumen Lampiran (<span id="ajuDetailDokCount">0</span>)
                </button>
                <button type="button" class="ant-btn aju-detail-tab-btn" data-tab="tabAjuRespon" onclick="switchAjuDetailTab('tabAjuRespon', this)" style="border-radius: 0; border-top: none; border-bottom: 2px solid transparent; background: transparent; font-size: 11px;">
                    <i class="fa-solid fa-stamp"></i> Respon &amp; SPPB (<span id="ajuDetailResponCount">0</span>)
                </button>
            </div>

            <!-- Tab Body -->
            <div class="modal-body" style="padding: 12px 16px; overflow-y: auto; flex: 1;">
                <!-- TAB 1: HEADER -->
                <div id="tabAjuHeader" class="aju-detail-tab-pane">
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;" id="ajuDetailHeaderGrid">
                        <!-- Loaded dynamically -->
                    </div>
                </div>

                <!-- TAB 2: BARANG -->
                <div id="tabAjuBarang" class="aju-detail-tab-pane" style="display: none;">
                    <table class="ant-table" style="width: 100%; border-collapse: collapse; font-size: 11px;">
                        <thead>
                            <tr style="background: var(--bg-base);">
                                <th style="width: 40px; text-align: center;">Seri</th>
                                <th style="width: 140px;">Kode Barang</th>
                                <th>Uraian Spesifikasi</th>
                                <th style="width: 90px; text-align: center;">HS Code</th>
                                <th style="width: 85px; text-align: right;">Qty</th>
                                <th style="width: 50px; text-align: center;">Unit</th>
                                <th style="width: 100px; text-align: right;">Harga / Nilai</th>
                            </tr>
                        </thead>
                        <tbody id="tblAjuBarangBody"></tbody>
                    </table>
                </div>

                <!-- TAB 3: DOKUMEN LAMPIRAN -->
                <div id="tabAjuDokumen" class="aju-detail-tab-pane" style="display: none;">
                    <table class="ant-table" style="width: 100%; border-collapse: collapse; font-size: 11px;">
                        <thead>
                            <tr style="background: var(--bg-base);">
                                <th style="width: 40px; text-align: center;">Seri</th>
                                <th style="width: 80px; text-align: center;">Kode Dok</th>
                                <th style="width: 180px;">Jenis Dokumen</th>
                                <th style="width: 200px;">Nomor Dokumen</th>
                                <th style="width: 100px; text-align: center;">Tanggal Dokumen</th>
                            </tr>
                        </thead>
                        <tbody id="tblAjuDokumenBody"></tbody>
                    </table>
                </div>

                <!-- TAB 4: RESPON & SPPB -->
                <div id="tabAjuRespon" class="aju-detail-tab-pane" style="display: none;">
                    <table class="ant-table" style="width: 100%; border-collapse: collapse; font-size: 11px;">
                        <thead>
                            <tr style="background: var(--bg-base);">
                                <th style="width: 130px;">Waktu Respon</th>
                                <th style="width: 90px; text-align: center;">Kode Respon</th>
                                <th style="width: 160px;">Respon CEISA</th>
                                <th style="width: 180px;">Nomor Respon / SPPB</th>
                                <th style="width: 90px; text-align: center;">Tanggal Respon</th>
                                <th>Keterangan / Catatan</th>
                            </tr>
                        </thead>
                        <tbody id="tblAjuResponBody"></tbody>
                    </table>
                </div>
            </div>

            <div class="modal-footer" style="padding: 6px 16px; background: var(--bg-base); display: flex; justify-content: space-between; align-items: center;">
                <div id="ajuDetailEditorLinkBox"></div>
                <button type="button" class="ant-btn" onclick="closeModal('modalAjuDetail')">Tutup</button>
            </div>
        </div>
    </div>

    <!-- ============================================================= -->
    <!-- MODAL HASIL REKONSILIASI IDN / DN                             -->
    <!-- ============================================================= -->
    <div class="modal" id="modalIdnDnDetail" style="z-index: 2200;">
        <div class="modal-content" style="max-width: 860px; width: 90vw; max-height: 85vh; display: flex; flex-direction: column;">
            <div class="modal-header" id="idnDnDetailHeader" style="background: linear-gradient(135deg, #10b981, #059669); color: #fff; padding: 9px 16px; flex-shrink: 0;">
                <div style="display: flex; align-items: center; gap: 8px;">
                    <i class="fa-solid fa-code-compare" style="font-size: 15px;"></i>
                    <div style="font-size: 12.5px; font-weight: 700; color: #fff;" id="idnDnDetailTitle">
                        Hasil Pengecekan IDN / DN Winline ERP
                    </div>
                </div>
                <span style="cursor: pointer; font-size: 18px; color: #fff; line-height: 1;" onclick="closeModal('modalIdnDnDetail')">&times;</span>
            </div>
            <div class="modal-body" id="idnDnDetailBody" style="padding: 14px 16px; overflow-y: auto; flex: 1;">
                <!-- Loaded dynamically -->
            </div>
            <div class="modal-footer" style="padding: 6px 16px; background: var(--bg-base);">
                <button type="button" class="ant-btn" onclick="closeModal('modalIdnDnDetail')">Tutup</button>
            </div>
        </div>
    </div>

    <!-- ============================================================= -->
    <!-- FULLSCREEN / GRID LOADER OVERLAY                             -->
    <!-- ============================================================= -->
    <div id="materialLoaderOverlay" role="status" aria-live="polite">
        <div class="mat-loader-card">
            <div class="mat-loader-spinner"></div>
            <div class="mat-loader-title" id="materialLoaderTitle">Memuat Data Barang...</div>
            <div class="mat-loader-sub" id="materialLoaderSubtitle">Sedang mengambil data dari database...</div>
            <div class="mat-loader-progress-track">
                <div class="mat-loader-progress-bar" id="materialLoaderProgressBar"></div>
            </div>
        </div>
    </div>

    <!-- ============================================================= -->
    <!-- FLOATING SELECTION ACTION BAR (PILIH MASSAL)                   -->
    <!-- ============================================================= -->
    <div id="materialSelectionBar" class="mat-sel-bar">
        <div class="mat-sel-badge">
            <i class="fa-solid fa-circle-check" style="color:#4ade80; font-size:13px;"></i>
            <span><strong id="selBarCount">0</strong> item terpilih</span>
        </div>
        <div class="mat-sel-divider"></div>
        <button type="button" class="mat-sel-btn mat-sel-btn-klas" onclick="openPindahKlasModal('selected')">
            <i class="fa-solid fa-arrows-split-up-and-left"></i> Ganti Klasifikasi Massal
        </button>
        <button type="button" class="mat-sel-btn mat-sel-btn-dept" onclick="openBulkSetDeptFromGrid(null)">
            <i class="fa-solid fa-building-user"></i> Set Departemen Massal
        </button>
        <button type="button" class="mat-sel-btn mat-sel-btn-transfer" onclick="openRequestTransferPlantFromGrid(null)">
            <i class="fa-solid fa-truck-fast"></i> Request Transfer Plant
        </button>
        <button type="button" class="mat-sel-btn mat-sel-btn-merge" onclick="openMergeKodeModal()">
            <i class="fa-solid fa-code-merge" style="color:#f472b6;"></i> Fix / Merge Kode
        </button>
        <button type="button" class="mat-sel-btn mat-sel-btn-cancel" onclick="uncheckAllMat()" title="Batal Pilih Semua">
            <i class="fa-solid fa-xmark"></i> Batal
        </button>
    </div>

    <script>
        const isAdmin = <?= $isAdmin ? 'true' : 'false' ?>;
        const sessionCmpId = '<?= htmlspecialchars($sessionCmpId) ?>';
        const BC_TIPE_COLORS = <?= json_encode($bcTipeColors) ?>;
        let activeKpiFilter = '';
        let activeDeptFilter = '';

        window.addEventListener('error', function(e) {
            console.error('JS Error:', e.message, e.filename, e.lineno);
            const tbody = document.getElementById('tableBody');
            if (tbody && (tbody.innerHTML.includes('Memuat data material...') || tbody.innerHTML.includes('fa-spinner'))) {
                const safeMsg = (e && e.message) ? escapeHtml(e.message) : 'Kesalahan skrip tidak diketahui';
                const safeLine = (e && e.lineno) ? e.lineno : '-';
                tbody.innerHTML = `<tr><td colspan="17" style="text-align:center; padding:20px; color:#cf1322; background:#fff1f0; border:1px solid #ffa39e;"><i class="fa-solid fa-triangle-exclamation"></i> <b>Terjadi Kendala JavaScript:</b> ${safeMsg} (baris ${safeLine})<br><button type="button" class="ant-btn ant-btn-primary" style="margin-top:8px;" onclick="loadData()"><i class="fa-solid fa-rotate-right"></i> Coba Muat Ulang</button></td></tr>`;
            }
        });
        window.addEventListener('unhandledrejection', function(e) {
            console.error('Unhandled Promise Rejection:', e.reason);
            const tbody = document.getElementById('tableBody');
            if (tbody && (tbody.innerHTML.includes('Memuat data material...') || tbody.innerHTML.includes('fa-spinner'))) {
                const msg = e.reason ? (e.reason.message || String(e.reason)) : 'Kesalahan jaringan atau server';
                tbody.innerHTML = `<tr><td colspan="17" style="text-align:center; padding:20px; color:#cf1322; background:#fff1f0; border:1px solid #ffa39e;"><i class="fa-solid fa-triangle-exclamation"></i> <b>Gagal Memuat Data:</b> ${escapeHtml(msg)}<br><button type="button" class="ant-btn ant-btn-primary" style="margin-top:8px;" onclick="loadData()"><i class="fa-solid fa-rotate-right"></i> Coba Muat Ulang</button></td></tr>`;
            }
        });

        function escapeHtml(text) {
            if (text === null || text === undefined) return '';
            return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        function escapeJs(str) {
            if (str === null || str === undefined) return '';
            return String(str)
                .replace(/\\/g, '\\\\')
                .replace(/'/g, "\\'")
                .replace(/"/g, '\\"')
                .replace(/\n/g, '\\n')
                .replace(/\r/g, '\\r');
        }

        const KLAS_COLORS = {};
        for (let k in BC_TIPE_COLORS) {
            KLAS_COLORS[k] = { r: BC_TIPE_COLORS[k].r, g: BC_TIPE_COLORS[k].g, b: BC_TIPE_COLORS[k].b };
        }
        KLAS_COLORS['bahan baku'] = KLAS_COLORS['raw materials'] || { r: 56, g: 158, b: 13 };
        KLAS_COLORS['sample material'] = KLAS_COLORS['sample material'] || { r: 56, g: 158, b: 13 };
        KLAS_COLORS['supporting material'] = KLAS_COLORS['supporting material'] || { r: 56, g: 158, b: 13 };
        KLAS_COLORS['barang jadi'] = KLAS_COLORS['finished goods'] || { r: 24, g: 144, b: 255 };
        KLAS_COLORS['sample fg'] = KLAS_COLORS['sample fg'] || { r: 24, g: 144, b: 255 };
        KLAS_COLORS['claim fg'] = KLAS_COLORS['claim fg'] || { r: 24, g: 144, b: 255 };
        KLAS_COLORS['wip'] = KLAS_COLORS['work in progress'] || { r: 114, g: 46, b: 209 };
        KLAS_COLORS['dalam proses'] = KLAS_COLORS['work in progress'] || { r: 114, g: 46, b: 209 };
        KLAS_COLORS['scrap'] = KLAS_COLORS['wastes'] || { r: 108, g: 117, b: 125 };
        KLAS_COLORS['limbah'] = KLAS_COLORS['wastes'] || { r: 108, g: 117, b: 125 };
        KLAS_COLORS['afval'] = KLAS_COLORS['wastes'] || { r: 108, g: 117, b: 125 };
        KLAS_COLORS['part machine'] = KLAS_COLORS['sparepart'] || { r: 250, g: 140, b: 22 };
        KLAS_COLORS['suku cadang'] = KLAS_COLORS['sparepart'] || { r: 250, g: 140, b: 22 };
        KLAS_COLORS['capital goods'] = KLAS_COLORS['factory equipment'] || { r: 250, g: 140, b: 22 };
        KLAS_COLORS['modal'] = KLAS_COLORS['factory equipment'] || { r: 250, g: 140, b: 22 };
        KLAS_COLORS['unclassified'] = KLAS_COLORS['unclassified'] || { r: 225, g: 29, b: 72 };

        function getKlasBadgeHtml(klas, clickable = false, kodeBarang = '') {
            if (!klas || klas === '-') return '<span class="ant-badge" style="background:#f5f5f5; color:#8c8c8c; border:1px solid #d9d9d9; font-size:10px; padding:2px 7px; border-radius:10px;">-</span>';
            const clean = String(klas).trim();
            const key = clean.toLowerCase();
            let c = KLAS_COLORS[key] || null;
            if (!c) {
                for (let tk in KLAS_COLORS) {
                    if (key.indexOf(tk) !== -1 || tk.indexOf(key) !== -1) { c = KLAS_COLORS[tk]; break; }
                }
            }
            const clickAttr = clickable ? `cursor:pointer;" onclick="quickMoveSingleKlas('${escapeJs(kodeBarang)}', '${escapeJs(clean)}')` : '';
            const clickTitle = clickable ? 'title="Klik untuk memindahkan klasifikasi"' : '';
            if (c && c.r !== undefined) {
                const { r, g, b } = c;
                const lum = 0.299 * r + 0.587 * g + 0.114 * b;
                let tr = r, tg = g, tb = b;
                if (lum > 140) {
                    tr = Math.max(0, Math.floor(r * 0.72));
                    tg = Math.max(0, Math.floor(g * 0.72));
                    tb = Math.max(0, Math.floor(b * 0.72));
                }
                return `<span class="ant-badge" style="background:rgba(${r},${g},${b},0.12); color:rgb(${tr},${tg},${tb}); border:1px solid rgba(${r},${g},${b},0.45); font-weight:600; font-size:10px; padding:2px 8px; border-radius:10px; display:inline-block; white-space:nowrap; ${clickAttr}" ${clickTitle}>${escapeHtml(clean)}</span>`;
            }
            return `<span class="ant-badge ant-badge-blue" style="${clickAttr}" ${clickTitle}>${escapeHtml(clean)}</span>`;
        }

        function getSubKlasBadgeHtml(subKlas, klas, kodeBarang, lokasi) {
            if (!subKlas || subKlas === '-') return '<span style="color:#bfbfbf;">-</span>';
            return `<span class="ant-badge" style="background:#f0f5ff; color:#1d39c4; border:1px solid #adc6ff; font-size:10px; padding:2px 6px; border-radius:3px;">${escapeHtml(subKlas)}</span>`;
        }

        function getLokasiBadgeHtml(lokasi, kodeBarang) {
            if (!lokasi || lokasi === '-') return '<span style="color:#bfbfbf;">-</span>';
            return `<span class="ant-badge" style="background:#f9f0ff; color:#531dab; border:1px solid #d3adf7; font-size:10px; padding:2px 6px; border-radius:3px;"><i class="fa-solid fa-building-user"></i> ${escapeHtml(lokasi)}</span>`;
        }

        function toggleImportDropdown(e) {
            if (e) e.stopPropagation();
            const m = document.getElementById('importDropdownMenu');
            if (!m) return;
            const isVisible = m.style.display === 'block';
            closeAllDropdowns();
            if (!isVisible) m.style.display = 'block';
        }

        function closeImportDropdown() {
            const m = document.getElementById('importDropdownMenu');
            if (m) m.style.display = 'none';
        }

        function toggleUtilitasDropdown(e) {
            if (e) e.stopPropagation();
            const m = document.getElementById('utilitasDropdownMenu');
            if (!m) return;
            const isVisible = m.style.display === 'block';
            closeAllDropdowns();
            if (!isVisible) m.style.display = 'block';
        }

        function closeUtilitasDropdown() {
            const m = document.getElementById('utilitasDropdownMenu');
            if (m) m.style.display = 'none';
        }

        function toggleExportDropdown(e) {
            if (e) e.stopPropagation();
            const m = document.getElementById('exportDropdownMenu');
            if (!m) return;
            const isVisible = m.style.display === 'block';
            closeAllDropdowns();
            if (!isVisible) m.style.display = 'block';
        }

        function closeExportDropdown() {
            const m = document.getElementById('exportDropdownMenu');
            if (m) m.style.display = 'none';
        }

        function closeAllDropdowns() {
            closeImportDropdown();
            closeUtilitasDropdown();
            closeExportDropdown();
        }

        document.addEventListener('click', function(e) {
            if (!e.target.closest('#btnImportDropdown') && !e.target.closest('#importDropdownMenu') &&
                !e.target.closest('#btnUtilitasDropdown') && !e.target.closest('#utilitasDropdownMenu') &&
                !e.target.closest('#btnExportDropdown') && !e.target.closest('#exportDropdownMenu')) {
                closeAllDropdowns();
            }
        });

        function openKoreksiKlas() {
            if (window.parent && typeof window.parent.switchMainTab === 'function') {
                window.parent.switchMainTab('inv_koreksi_klas');
            } else {
                window.location.href = 'klas_koreksi.php?cmp_id=' + encodeURIComponent(sessionCmpId);
            }
        }

        let rawItemsData = [];
        let parsedExcelRows = [];

        function isMatchingKlas(val1, val2) {
            if (!val1 && !val2) return true;
            if (!val1 || !val2) return false;
            const v1 = val1.trim().toLowerCase();
            const v2 = val2.trim().toLowerCase();
            if (v1 === v2) return true;
            if (v1 === 'group:rm' || v2 === 'group:rm' || v1 === 'group:fg' || v2 === 'group:fg') {
                return false;
            }
            const exactSingles = ['sample material', 'sample fg', 'claim fg', 'supporting material', 'supporting materials', 'unclassified'];
            if (exactSingles.includes(v1) || exactSingles.includes(v2)) {
                return false;
            }
            const rmSet = ['raw material', 'raw materials', 'bahan baku'];
            if (rmSet.includes(v1) && rmSet.includes(v2)) return true;
            const fgSet = ['finished good', 'finished goods', 'barang jadi'];
            if (fgSet.includes(v1) && fgSet.includes(v2)) return true;
            if ((v1.includes('progress') || v1.includes('wip') || v1.includes('dalam proses')) && (v2.includes('progress') || v2.includes('wip') || v2.includes('dalam proses'))) return true;
            if ((v1.includes('waste') || v1.includes('scrap') || v1.includes('limbah') || v1.includes('afval')) && (v2.includes('waste') || v2.includes('scrap') || v2.includes('limbah') || v2.includes('afval'))) return true;
            if ((v1.includes('capital') || v1.includes('modal')) && (v2.includes('capital') || v2.includes('modal'))) return true;
            if ((v1.includes('part machine') || v1.includes('spare')) && (v2.includes('part machine') || v2.includes('spare'))) return true;
            if (v1.includes('machine') && !v1.includes('part') && v2.includes('machine') && !v2.includes('part')) return true;
            if (v1.includes('mold') && v2.includes('mold')) return true;
            if (v1.includes('tool') && v2.includes('tool')) return true;
            if (v1.includes('equip') && v2.includes('equip')) return true;
            return false;
        }

        function filterByKpi(klasName) {
            const filterKlasSelect = document.getElementById('filterKlas');
            const currentVal = filterKlasSelect ? filterKlasSelect.value : '';

            // Jika mengklik card yang sudah aktif (kecuali ''), toggle off ke Semua Klasifikasi
            let targetVal = klasName;
            if (klasName !== '' && (currentVal === klasName || isMatchingKlas(currentVal, klasName))) {
                targetVal = '';
            }

            if (filterKlasSelect) {
                let found = false;
                for (let i = 0; i < filterKlasSelect.options.length; i++) {
                    const optVal = filterKlasSelect.options[i].value;
                    if (targetVal === '' && optVal === '') {
                        filterKlasSelect.selectedIndex = i;
                        found = true;
                        break;
                    } else if (targetVal !== '' && isMatchingKlas(optVal, targetVal)) {
                        filterKlasSelect.selectedIndex = i;
                        found = true;
                        break;
                    }
                }
                if (!found && targetVal !== '') {
                    const opt = document.createElement('option');
                    opt.value = targetVal;
                    opt.textContent = targetVal;
                    filterKlasSelect.appendChild(opt);
                    filterKlasSelect.value = targetVal;
                } else if (!found) {
                    filterKlasSelect.value = targetVal;
                }
            }

            syncKpiCardActive(targetVal);
            loadData();
        }

        function syncKpiCardActive(currentKlas) {
            const badges = document.querySelectorAll('.kpi-container .kpi-badge');
            badges.forEach(b => {
                b.classList.remove('active');
                const br = b.getAttribute('data-r');
                const bg = b.getAttribute('data-g');
                const bb = b.getAttribute('data-b');
                b.style.borderColor = '';
                b.style.borderLeft = (br && bg && bb) ? `3px solid rgb(${br},${bg},${bb})` : '';
                b.style.background = (br && bg && bb) ? `rgba(${br},${bg},${bb},0.05)` : '';
                b.style.boxShadow = '';
                b.style.transform = '';
                b.style.fontWeight = '';
                const titleSpan = b.querySelector('.kpi-title');
                const bKlasAttr = b.getAttribute('data-klas') || '';
                if (titleSpan && bKlasAttr !== '') {
                    titleSpan.style.color = (bKlasAttr === 'GROUP:RM' || bKlasAttr === 'GROUP:FG') && br ? `rgb(${br},${bg},${bb})` : '';
                    titleSpan.style.fontWeight = (bKlasAttr === 'GROUP:RM' || bKlasAttr === 'GROUP:FG') ? '700' : '';
                }
            });

            let matched = false;
            const target = (currentKlas || '').trim();
            if (target !== '') {
                badges.forEach(b => {
                    const bKlas = b.getAttribute('data-klas');
                    if (bKlas && !matched && isMatchingKlas(target, bKlas)) {
                        b.classList.add('active');
                        matched = true;
                        const r = b.getAttribute('data-r');
                        const g = b.getAttribute('data-g');
                        const bVal = b.getAttribute('data-b');
                        if (r && g && bVal) {
                            b.style.borderColor = `rgb(${r},${g},${bVal})`;
                            b.style.background = `rgba(${r},${g},${bVal},0.16)`;
                            b.style.boxShadow = `0 0 0 2px rgb(${r},${g},${bVal}), 0 3px 10px rgba(${r},${g},${bVal},0.25)`;
                            b.style.transform = 'translateY(-1px) scale(1.03)';
                            b.style.fontWeight = '800';
                            const titleSpan = b.querySelector('.kpi-title');
                            if (titleSpan) {
                                titleSpan.style.color = `rgb(${r},${g},${bVal})`;
                                titleSpan.style.fontWeight = '800';
                            }
                            const valSpan = b.querySelector('.kpi-val');
                            if (valSpan) {
                                valSpan.style.fontWeight = '800';
                            }
                        }
                    }
                });
            }
            if (!matched) {
                const totalBadge = document.querySelector('.kpi-container .kpi-badge[data-klas=""]') || document.getElementById('kpiBadgeTotal');
                if (totalBadge) {
                    totalBadge.classList.add('active');
                    totalBadge.style.borderColor = '#1890ff';
                    totalBadge.style.background = 'rgba(24, 144, 255, 0.16)';
                    totalBadge.style.boxShadow = '0 0 0 2px #1890ff, 0 3px 10px rgba(24, 144, 255, 0.25)';
                    totalBadge.style.transform = 'translateY(-1px) scale(1.03)';
                }
            }
        }

        function renderKpiCards(kpiData) {
            const container = document.querySelector('.kpi-container');
            if (!container || !kpiData) return;

            const filterKlasSelect = document.getElementById('filterKlas');
            const currentKlas = filterKlasSelect ? filterKlasSelect.value.trim() : '';

            let isTotalActive = (!currentKlas || currentKlas === '');
            let hasMatchedItem = false;

            const items = kpiData.items || [];
            let itemsHtml = '';
            let prevGrp = null;
            items.forEach((item, idx) => {
                const isAct = Boolean(currentKlas && isMatchingKlas(currentKlas, item.name));
                if (isAct) hasMatchedItem = true;

                const safeName = escapeHtml(item.name);
                const safeTitle = escapeHtml(item.title || item.name);
                const kLower = item.name.toLowerCase();
                const r = item.r !== undefined ? item.r : (KLAS_COLORS[kLower]?.r ?? 24);
                const g = item.g !== undefined ? item.g : (KLAS_COLORS[kLower]?.g ?? 144);
                const b = item.b !== undefined ? item.b : (KLAS_COLORS[kLower]?.b ?? 255);
                const colorStr = `rgb(${r},${g},${b})`;
                const jsVal = item.name.replace(/\\/g, '\\\\').replace(/'/g, "\\'");

                const curGrp = String(item.grp || 'OT').toUpperCase();
                if (curGrp !== prevGrp) {
                    itemsHtml += `<span class="kpi-group-sep" style="display:inline-block; width:1px; height:20px; background:var(--border-color); margin:0 2px;"></span>`;
                }
                prevGrp = curGrp;

                const cardStyle = isAct
                    ? `style="border-left:3px solid rgb(${r},${g},${b}); border-color:rgb(${r},${g},${b}) !important; background:rgba(${r},${g},${b},0.16) !important; box-shadow:0 0 0 2px rgb(${r},${g},${b});"`
                    : `style="border-left:3px solid rgb(${r},${g},${b}); background:rgba(${r},${g},${b},0.05);"`;

                itemsHtml += `
                    <div class="kpi-badge ${isAct ? 'active' : ''}" data-klas="${safeName}" data-r="${r}" data-g="${g}" data-b="${b}" ${cardStyle} onclick="filterByKpi('${jsVal}')" title="Klik untuk memfilter: ${safeTitle}">
                        <span class="kpi-title" ${isAct ? `style="color:rgb(${r},${g},${b}) !important; font-weight:700;"` : ''}>${safeName}</span>
                        <span class="kpi-val" style="color:${colorStr}; font-weight:700;">${Number(item.count || 0).toLocaleString('id-ID')}</span>
                    </div>
                `;
            });

            if (hasMatchedItem) isTotalActive = false;

            container.innerHTML = `
                <div class="kpi-badge ${isTotalActive ? 'active' : ''}" id="kpiBadgeTotal" data-klas="" onclick="filterByKpi('')" title="Klik untuk menampilkan semua klasifikasi barang">
                    <span class="kpi-title">Total Items</span>
                    <span class="kpi-val" id="kpiTotal">${Number(kpiData.total || 0).toLocaleString('id-ID')}</span>
                </div>
                ${itemsHtml}
            `;
        }


        let activeMaterialView = 'distinct'; // 'standard' | 'distinct' | 'stock'
        let currentDocHistoryRows = [];
        let filteredDocHistoryRows = [];
        let currentDocHistoryTargetCode = '';
        let currentDocHistoryItemInfo = null;

        function switchMaterialView(mode) {
            activeMaterialView = mode;
            document.querySelectorAll('.view-mode-btn').forEach(btn => btn.classList.remove('active'));
            if (mode === 'standard') document.getElementById('btnViewStandard')?.classList.add('active');
            else if (mode === 'distinct') document.getElementById('btnViewDistinct')?.classList.add('active');
            else if (mode === 'stock') document.getElementById('btnViewStock')?.classList.add('active');

            const btnExp = document.getElementById('btnExportActiveView');
            const textExp = document.getElementById('textExportActiveView');
            const lblTtl = document.getElementById('lblGridHeaderTitle');
            const lblMax = document.getElementById('lblMaxHeaderTitle');
            const toggleK2 = document.getElementById('lblToggleKode2');
            const toggleStockDec = document.getElementById('lblToggleStockDecimal');

            if (mode === 'standard') {
                if (lblTtl) lblTtl.innerText = 'Tabel Data Barang';
                if (lblMax) lblMax.innerText = 'Master Data Barang';
                if (btnExp) btnExp.style.display = 'none';
                if (toggleStockDec) toggleStockDec.style.display = 'none';
                syncKode2ColumnVisibility();
            } else if (mode === 'distinct') {
                if (lblTtl) lblTtl.innerText = 'MATRIKS MASTER BARANG UNIK (DISTINCT LINTAS PLANT)';
                if (lblMax) lblMax.innerText = 'Matriks Master Unik (DISTINCT)';
                if (btnExp) {
                    btnExp.style.display = 'inline-flex';
                    if (textExp) textExp.innerText = 'Ekspor Matriks (.xlsx)';
                }
                if (toggleK2) toggleK2.style.display = 'none';
                if (toggleStockDec) toggleStockDec.style.display = 'none';
            } else if (mode === 'stock') {
                if (lblTtl) lblTtl.innerText = 'Laporan Realtime Stok Barang Per Hari Ini Lintas Plant';
                if (lblMax) lblMax.innerText = 'Stok Lintas Plant Per Hari Ini';
                if (btnExp) {
                    btnExp.style.display = 'inline-flex';
                    if (textExp) textExp.innerText = 'Ekspor Stok (.xlsx)';
                }
                if (toggleK2) toggleK2.style.display = 'none';
                if (toggleStockDec) toggleStockDec.style.display = 'inline-flex';
            }

            renderTableHeaderForView(mode);
            if (window.materialGrid && typeof window.materialGrid.destroy === 'function') {
                window.materialGrid.destroy();
                window.materialGrid = null;
            }
            loadData();
        }

        function renderTableHeaderForView(mode) {
            const thead = document.getElementById('tblMaterialHead');
            if (!thead) return;

            if (mode === 'distinct') {
                thead.innerHTML = `
                    <tr>
                        <th style="width:30px; text-align:center;"><input type="checkbox" id="checkAllMat" onchange="toggleSelectAllMat(this)" title="Pilih Semua"></th>
                        <th style="width:35px; text-align:center;">#</th>
                        <th>Kode Barang</th>
                        <th>Uraian Barang</th>
                        <th style="min-width:125px;"><i class="fa-solid fa-building-user"></i> Departemen</th>
                        <th>Model / Tipe</th>
                        <th>HS Code</th>
                        <th>Satuan</th>
                        <th style="text-align:center;">Klasifikasi</th>
                        <th style="text-align:center; width:85px;">Status Aktif</th>
                        <th style="text-align:center; width:65px;">FRM-1</th>
                        <th style="text-align:center; width:65px;">FRM-2</th>
                        <th style="text-align:center; width:65px;">FRM-3</th>
                        <th style="text-align:center; width:65px;">PDPLB</th>
                        <th style="text-align:center; width:90px;">Total Plant</th>
                    </tr>`;
            } else if (mode === 'stock') {
                thead.innerHTML = `
                    <tr>
                        <th style="width:30px; text-align:center;"><input type="checkbox" id="checkAllMat" onchange="toggleSelectAllMat(this)" title="Pilih Semua"></th>
                        <th style="width:35px; text-align:center;">#</th>
                        <th>Kode Barang</th>
                        <th>Uraian Barang</th>
                        <th style="min-width:125px;"><i class="fa-solid fa-building-user"></i> Departemen</th>
                        <th>Satuan</th>
                        <th style="text-align:center;">Klasifikasi</th>
                        <th style="text-align:center; width:85px;">Status Aktif</th>
                        <th style="text-align:center; width:95px;">Stok FRM-1</th>
                        <th style="text-align:center; width:95px;">Stok FRM-2</th>
                        <th style="text-align:center; width:95px;">Stok FRM-3</th>
                        <th style="text-align:center; width:95px;">Stok PDPLB</th>
                        <th style="text-align:center; width:110px; font-weight:800; color:#003a8c;">Total Stok</th>
                    </tr>`;
            } else {
                thead.innerHTML = `
                    <tr>
                        <th style="width:30px; text-align:center;"><input type="checkbox" id="checkAllMat" onchange="toggleSelectAllMat(this)" title="Pilih Semua"></th>
                        <th style="width:35px; text-align:center;">#</th>
                        <th style="width:70px; text-align:center;">Plant</th>
                        <th>Kode Barang</th>
                        <th class="col-kode2">Part No / Kode 2</th>
                        <th>Uraian Barang</th>
                        <th>Model / Tipe</th>
                        <th>HS Code</th>
                        <th>Satuan</th>
                        <th style="text-align:right;">Harga Satuan</th>
                        <th>Valuta</th>
                        <th style="text-align:center;">Klasifikasi</th>
                        <th style="text-align:center; width:85px;">Status Aktif</th>
                        <th style="text-align:center; min-width:130px;"><i class="fa-solid fa-building-user"></i> Departemen / Lokasi</th>
                        <th>Catatan</th>
                        <th style="min-width:130px; font-family:monospace;"><i class="fa-solid fa-clock-rotate-left"></i> Old_KodeBarang</th>
                        <th style="text-align:center; min-width:90px;"><i class="fa-solid fa-clock-rotate-left"></i> Old_Klas</th>
                        <th style="text-align:center; width:110px;">Aksi</th>
                    </tr>`;
            }
        }

        function isMaterialOrFinishedGoods(klas) {
            if (!klas) return false;
            const k = klas.toLowerCase();
            return (k.includes('raw') || k.includes('bahan baku') || k.includes('finish') || k.includes('barang jadi'));
        }

        const MATERIAL_SHOW_KODE2_KEY = 'material_show_kode2';

        function getKode2ColIndex(gridOrTable) {
            const tbl = (gridOrTable && gridOrTable.table) ? gridOrTable.table : document.getElementById('tblMaterial');
            if (!tbl) return -1;
            const ths = Array.from(tbl.querySelectorAll('thead th'));
            return ths.findIndex(th => th.classList.contains('col-kode2'));
        }

        function syncKode2ColumnVisibility() {
            const table = document.getElementById('tblMaterial');
            const toggleWrapper = document.getElementById('lblToggleKode2');
            const chk = document.getElementById('chkShowKode2');
            if (!table) return;

            if (activeMaterialView !== 'standard') {
                if (toggleWrapper) toggleWrapper.style.display = 'none';
                table.classList.add('hide-col-kode2');
                return;
            }

            if (toggleWrapper) toggleWrapper.style.display = 'inline-flex';
            const shouldShow = Boolean(chk && chk.checked);
            table.classList.toggle('hide-col-kode2', !shouldShow);

            if (window.materialGrid && window.materialGrid.gridId === 'master_material_grid_standard') {
                const k2Idx = getKode2ColIndex(window.materialGrid);
                if (k2Idx >= 0) {
                    const curHidden = Array.isArray(window.materialGrid.hiddenCols) ? window.materialGrid.hiddenCols : [];
                    const isHiddenInGrid = curHidden.includes(k2Idx);
                    if (shouldShow && isHiddenInGrid) {
                        window.materialGrid.setHiddenColumns(curHidden.filter(idx => idx !== k2Idx), false);
                    } else if (!shouldShow && !isHiddenInGrid) {
                        window.materialGrid.setHiddenColumns([...curHidden, k2Idx], false);
                    }
                }
            }
        }

        function onToggleKode2Changed() {
            const chk = document.getElementById('chkShowKode2');
            try {
                localStorage.setItem(MATERIAL_SHOW_KODE2_KEY, (chk && chk.checked) ? '1' : '0');
            } catch (e) {}
            syncKode2ColumnVisibility();
        }

        function hexToRgba(color, alpha) {
            if (!color) return `rgba(24, 144, 255, ${alpha})`;
            if (color.startsWith('rgb')) {
                return color.replace('rgb', 'rgba').replace(')', `, ${alpha})`);
            }
            let hex = color.replace('#', '');
            if (hex.length === 3) {
                hex = hex.split('').map(c => c + c).join('');
            }
            const num = parseInt(hex, 16);
            if (isNaN(num)) return `rgba(24, 144, 255, ${alpha})`;
            const r = (num >> 16) & 255;
            const g = (num >> 8) & 255;
            const b = num & 255;
            return `rgba(${r}, ${g}, ${b}, ${alpha})`;
        }

        const SESSION_USER_KEY = <?= json_encode($sessionUserId ?: 'guest') ?>;
        const SAVED_SERVER_DEPT_MAT = <?= json_encode($savedMatDept) ?>;

        function persistMaterialDeptChoice(dept) {
            const val = (dept || '').trim();
            try {
                localStorage.setItem('ceisa_last_dept_mat_' + SESSION_USER_KEY, val);
            } catch (e) {}
            const body = new URLSearchParams({ action: 'save_last_dept', dept: val });
            fetch('material.php', { method: 'POST', body: body }).catch(() => {});
        }

        function filterByDept(dept, shouldPersist = true) {
            const sel = document.getElementById('filterLokasi');
            if (sel) sel.value = dept;
            if (shouldPersist) persistMaterialDeptChoice(dept);
            syncDeptBadgeActive(dept);
            loadData();
        }

        function syncDeptBadgeActive(currentDept) {
            const badges = document.querySelectorAll('.kpi-dept-badge');
            const target = (currentDept || '').trim();
            badges.forEach(b => {
                const d = (b.getAttribute('data-dept') || '').trim();
                const col = b.getAttribute('data-color') || '#1890ff';
                const isMatch = (d === target);
                if (isMatch) {
                    b.classList.add('active');
                    b.style.borderColor = col;
                    b.style.color = col;
                    b.style.background = hexToRgba(col, 0.16);
                    b.style.boxShadow = `0 0 0 1.5px ${col}, 0 2px 6px rgba(0, 0, 0, 0.14)`;
                    b.style.fontWeight = '800';
                    b.style.transform = 'translateY(-1px)';
                    b.style.opacity = '1';
                    const titleSpan = b.querySelector('.kpi-title');
                    if (titleSpan) {
                        titleSpan.style.color = col;
                        titleSpan.style.fontWeight = '800';
                    }
                    const valSpan = b.querySelector('.kpi-val');
                    if (valSpan) {
                        valSpan.style.color = col;
                        valSpan.style.fontWeight = '800';
                    }
                } else {
                    b.classList.remove('active');
                    b.style.borderColor = '';
                    b.style.color = '';
                    b.style.background = '';
                    b.style.boxShadow = '';
                    b.style.fontWeight = '';
                    b.style.transform = '';
                    b.style.opacity = target ? '0.78' : '1';
                    const titleSpan = b.querySelector('.kpi-title');
                    if (titleSpan) {
                        titleSpan.style.color = '';
                        titleSpan.style.fontWeight = '';
                    }
                    const valSpan = b.querySelector('.kpi-val');
                    if (valSpan) {
                        valSpan.style.color = col;
                        valSpan.style.fontWeight = '';
                    }
                }
            });
            updateDeptCollapsedSummary();
        }

        function toggleDeptKpiBar(minimize) {
            const expanded = document.getElementById('deptKpiExpandedBar');
            const collapsed = document.getElementById('deptKpiCollapsedBar');
            if (!expanded || !collapsed) return;
            const isMin = Boolean(minimize);
            expanded.style.display = isMin ? 'none' : 'flex';
            collapsed.style.display = isMin ? 'flex' : 'none';
            try {
                localStorage.setItem('material_dept_bar_minimized', isMin ? '1' : '0');
            } catch (e) {}
            if (isMin) updateDeptCollapsedSummary();
        }

        function updateDeptCollapsedSummary() {
            const activePill = document.getElementById('deptCollapsedActivePill');
            const statsText = document.getElementById('deptCollapsedStatsText');
            if (activePill) {
                const activeBadge = document.querySelector('.kpi-dept-badge.active') || document.getElementById('kpiDeptAll');
                if (activeBadge) {
                    const label = activeBadge.getAttribute('data-label') || activeBadge.getAttribute('data-dept') || 'Semua';
                    const col = activeBadge.getAttribute('data-color') || '#1890ff';
                    const valEl = activeBadge.querySelector('.kpi-val');
                    const cnt = valEl ? valEl.innerText.trim() : '0';
                    activePill.textContent = `Aktif: ${label} (${cnt})`;
                    activePill.style.color = col;
                    activePill.style.background = hexToRgba(col, 0.12);
                    activePill.style.borderColor = hexToRgba(col, 0.4);
                }
            }
            if (statsText) {
                const allDeptVal = (document.getElementById('valKpiAllDept')?.innerText || '0').trim();
                const unassVal = (document.getElementById('valKpiUnassigned')?.innerText || '0').trim();
                statsText.innerHTML = `Ber-Dept: <b>${escapeHtml(allDeptVal)}</b> &bull; Tanpa Dept: <b>${escapeHtml(unassVal)}</b>`;
            }
        }

        function renderDeptKpiCounts(deptCounts, totalAll, allDeptTotal, unassignedTotal) {
            if (!deptCounts) return;
            const elAll = document.getElementById('valKpiAll');
            const elAllDept = document.getElementById('valKpiAllDept');
            const elUnassigned = document.getElementById('valKpiUnassigned');
            if (elAll && totalAll !== undefined && totalAll !== null) {
                elAll.innerText = Number(totalAll).toLocaleString('id-ID');
            }
            if (elAllDept && allDeptTotal !== undefined && allDeptTotal !== null) {
                elAllDept.innerText = Number(allDeptTotal).toLocaleString('id-ID');
            }
            if (elUnassigned && unassignedTotal !== undefined && unassignedTotal !== null) {
                elUnassigned.innerText = Number(unassignedTotal).toLocaleString('id-ID');
            }

            const map = {
                'Moldshop': 'valKpiMoldshop',
                'Maintenance': 'valKpiMaintenance',
                'Production': 'valKpiProduction',
                'GA/Secretary': 'valKpiGA',
                'IT': 'valKpiIT',
                'HRD': 'valKpiHRD',
                'Lean': 'valKpiLean',
                'QA/QC/HSE': 'valKpiQA',
                'LAB': 'valKpiLAB',
                'Dev': 'valKpiDev',
                'Automation': 'valKpiAuto'
            };

            for (const [key, elId] of Object.entries(map)) {
                const el = document.getElementById(elId);
                if (el && deptCounts[key] !== undefined) {
                    el.innerText = Number(deptCounts[key] || 0).toLocaleString('id-ID');
                }
            }
            updateDeptCollapsedSummary();
        }

        function updateDeptBadges(deptCounts, totalAll, allDeptTotal, unassignedTotal) {
            renderDeptKpiCounts(deptCounts, totalAll, allDeptTotal, unassignedTotal);
        }

        function updateKpiBadges(kpiData) {
            renderKpiCards(kpiData);
        }

        function onPlantChange() {
            window._auditAlertsLoaded = false;
            loadData();
        }

        function resetFilter() {
            const searchEl = document.getElementById('filterSearch') || document.getElementById('searchQuery');
            const klasEl = document.getElementById('filterKlas');
            const deptEl = document.getElementById('filterLokasi');
            const subKlasEl = document.getElementById('filterSubKlas');
            const txStatusEl = document.getElementById('filterTxStatus');
            const aktifEl = document.getElementById('filterAktif');
            const plantEl = document.getElementById('filterPlant');
            const limitEl = document.getElementById('filterLimit');
            
            if (searchEl) searchEl.value = '';
            if (klasEl) klasEl.value = '';
            if (deptEl) deptEl.value = '';
            if (subKlasEl) subKlasEl.value = '';
            if (txStatusEl) txStatusEl.value = '';
            if (aktifEl) aktifEl.value = 'Y';
            if (plantEl) plantEl.value = 'ALL';
            if (limitEl) limitEl.value = '500';

            activeKpiFilter = '';
            activeDeptFilter = '';
            persistMaterialDeptChoice('');
            syncKpiCardActive('');
            syncDeptBadgeActive('');
            syncKode2ColumnVisibility();
            loadData();
        }

        function resetFilters() {
            resetFilter();
        }

        function syncFromMaxSearch(event) {
            const val = document.getElementById('maxQuickSearch')?.value || '';
            const searchEl = document.getElementById('filterSearch') || document.getElementById('searchQuery');
            if (searchEl) searchEl.value = val;
            if (event.key === 'Enter') {
                loadData();
            }
        }

        function toggleMaximizeGrid() {
            const wrapper = document.getElementById('materialGridWrapper');
            const normalH = document.getElementById('normalGridHeader');
            const maxH = document.getElementById('maximizedGridHeader');
            const icon = document.getElementById('iconMaximizeGrid');
            const text = document.getElementById('textMaximizeGrid');
            const btn = document.getElementById('btnMaximizeGrid');
            if (!wrapper) return;

            const isMax = wrapper.classList.toggle('grid-maximized');
            if (normalH) normalH.style.display = isMax ? 'none' : 'flex';
            if (maxH) maxH.style.display = isMax ? 'flex' : 'none';
            if (icon) icon.className = isMax ? 'fa-solid fa-compress' : 'fa-solid fa-expand';
            if (text) text.innerText = isMax ? 'Normalkan' : 'Maksimalkan';
            if (btn) {
                btn.title = isMax ? 'Kembalikan Tampilan Normal (ESC)' : 'Maksimalkan Grid Tabel ke Layar Penuh (ESC untuk keluar)';
                if (isMax) {
                    btn.style.borderColor = '#fa8c16';
                    btn.style.color = '#fa8c16';
                    btn.style.background = 'rgba(250, 140, 22, 0.12)';
                } else {
                    btn.style.borderColor = 'var(--primary)';
                    btn.style.color = 'var(--primary)';
                    btn.style.background = '';
                }
            }

            document.body.style.overflow = isMax ? 'hidden' : '';

            // Kirim notifikasi ke parent (index.php) jika dijalankan dalam iframe
            try {
                if (window.parent && window.parent !== window) {
                    window.parent.postMessage({ type: 'TOGGLE_TAB_FULLSCREEN', isMax: isMax }, '*');
                }
            } catch (e) {}

            if (isMax) {
                const searchEl = document.getElementById('filterSearch') || document.getElementById('searchQuery');
                const maxSearch = document.getElementById('maxQuickSearch');
                if (maxSearch && searchEl) maxSearch.value = searchEl.value;
                maxSearch?.focus();
            }

            setTimeout(() => {
                if (window.materialGrid && typeof window.materialGrid.refresh === 'function') {
                    window.materialGrid.refresh();
                }
            }, 60);
        }

        // Shortcut ESC untuk keluar dari mode fullscreen (Restore)
        window.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                const wrapper = document.getElementById('materialGridWrapper');
                if (wrapper && wrapper.classList.contains('grid-maximized')) {
                    toggleMaximizeGrid();
                }
            }
        });

        // Sinkronisasi jika parent index.php merestore fullscreen
        window.addEventListener('message', function(e) {
            if (!e.data || typeof e.data !== 'object') return;
            if (e.data.type === 'RESTORE_TAB_FULLSCREEN') {
                const wrapper = document.getElementById('materialGridWrapper');
                if (wrapper && wrapper.classList.contains('grid-maximized')) {
                    toggleMaximizeGrid();
                }
            }
        });

        window._materialLoadSeq = 0;

        function nextFrame() {
            return new Promise(resolve => {
                let done = false;
                const finish = () => {
                    if (done) return;
                    done = true;
                    resolve();
                };
                if (typeof requestAnimationFrame === 'function') {
                    requestAnimationFrame(finish);
                }
                setTimeout(finish, 30);
            });
        }

        function showMaterialLoader(title, subtitle, pct = 15) {
            const ov = document.getElementById('materialLoaderOverlay');
            const ttl = document.getElementById('materialLoaderTitle');
            const sub = document.getElementById('materialLoaderSubtitle');
            const bar = document.getElementById('materialLoaderProgressBar');
            if (ttl && title) ttl.innerText = title;
            if (sub && subtitle) sub.innerText = subtitle;
            if (bar && pct !== null) bar.style.width = Math.max(5, Math.min(100, pct)) + '%';
            if (ov) ov.classList.add('active');
        }

        function updateMaterialLoader(subtitle, pct = null) {
            const sub = document.getElementById('materialLoaderSubtitle');
            const bar = document.getElementById('materialLoaderProgressBar');
            if (sub && subtitle) sub.innerText = subtitle;
            if (bar && pct !== null) bar.style.width = Math.max(5, Math.min(100, pct)) + '%';
        }

        function hideMaterialLoader() {
            const ov = document.getElementById('materialLoaderOverlay');
            if (ov) ov.classList.remove('active');
        }

        function getMaterialExportMeta(rowCount) {
            const searchEl = document.getElementById('filterSearch') || document.getElementById('searchQuery');
            const q = searchEl ? searchEl.value.trim() : '';
            const klas = (typeof activeKpiFilter !== 'undefined' ? activeKpiFilter : '') || document.getElementById('filterKlas')?.value || '';
            const lokasi = (typeof activeDeptFilter !== 'undefined' ? activeDeptFilter : '') || document.getElementById('filterLokasi')?.value || '';
            const subKlas = document.getElementById('filterSubKlas')?.value || '';
            const plantEl = document.getElementById('filterPlant');
            const plant = plantEl ? (plantEl.value || 'ALL') : 'ALL';
            const curLimit = document.getElementById('filterLimit')?.value || '500';
            const view = typeof activeMaterialView !== 'undefined' ? activeMaterialView : 'standard';

            let viewPrefix = 'Master_Barang';
            let sheetName = 'Master Barang';
            let viewLabel = 'Per Plant';
            if (view === 'distinct') {
                viewPrefix = 'Matriks_Unik_DISTINCT';
                sheetName = 'Matriks Distinct';
                viewLabel = 'Matriks Unik (DISTINCT)';
            } else if (view === 'stock') {
                viewPrefix = 'Stok_Per_Hari_Ini';
                sheetName = 'Stok Per Hari Ini';
                viewLabel = 'Stok Per Hari Ini';
            }

            const san = (s, maxLen = 28) => String(s || '')
                .trim()
                .replace(/[^a-zA-Z0-9_-]+/g, '_')
                .replace(/_+/g, '_')
                .replace(/^_|_$/g, '')
                .slice(0, maxLen);

            const parts = [viewPrefix];
            if (view === 'standard') {
                parts.push(plant === 'ALL' ? 'ALL_Plant' : san(plant, 16));
            } else {
                parts.push('Lintas_Plant');
            }

            if (klas) {
                parts.push(san(klas, 24));
            } else {
                parts.push('Semua_Klas');
            }

            let lokasiDisplay = 'Semua Departemen (ALL)';
            if (lokasi === 'ALL_DEPT') {
                parts.push('Semua_BerDept');
                lokasiDisplay = 'Semua Yang Ber-Departemen';
            } else if (lokasi === '(Tanpa Dept)') {
                parts.push('Belum_BerDept');
                lokasiDisplay = 'Belum Ada Departemen';
            } else if (lokasi) {
                parts.push('Dept_' + san(lokasi, 20));
                lokasiDisplay = lokasi;
            }

            if (subKlas) {
                parts.push('Sub_' + san(subKlas, 20));
            }
            if (q) {
                parts.push('Cari_' + san(q, 20));
            }

            let gridFilterDisplay = '-';
            if (window.materialGrid && window.materialGrid.customFilter && window.materialGrid.customFilter.colIndex !== undefined) {
                const cf = window.materialGrid.customFilter;
                const ths = window.materialGrid.getHeaders();
                const colName = (ths[cf.colIndex]?.dataset?.colName || ths[cf.colIndex]?.innerText || `Kol${cf.colIndex}`).replace(/[▲▼↕]/g, '').trim();
                gridFilterDisplay = `${colName} ${cf.op || '='} "${cf.val || ''}"`;
                parts.push('Grid_' + san(colName + '_' + (cf.val || ''), 20));
            }

            parts.push(curLimit === 'all' ? 'Semua' : `${curLimit}Baris`);

            const exportTitle = parts.filter(Boolean).join('_');
            let totalRowsExported = (rowCount !== undefined && rowCount !== null) ? rowCount : null;
            if (totalRowsExported === null) {
                if (window.materialGrid && typeof window.materialGrid.getVisibleExportRows === 'function') {
                    totalRowsExported = window.materialGrid.getVisibleExportRows().length;
                } else {
                    const trs = document.querySelectorAll('#tableBody tr');
                    let domCnt = 0;
                    trs.forEach(r => { if (r.style.display !== 'none' && r.cells.length > 1) domCnt++; });
                    totalRowsExported = domCnt || (Array.isArray(rawItemsData) ? rawItemsData.length : 0);
                }
            }

            const infoRows = [
                ['INFORMASI FILTER EXPORT EXCEL', ''],
                ['Tanggal Export', new Date().toLocaleString('id-ID')],
                ['Mode Tampilan', viewLabel],
                ['Plant', view === 'standard' ? (plant === 'ALL' ? 'SEMUA PLANT (ALL FRAMAS)' : plant) : 'Lintas Semua Plant'],
                ['Klasifikasi', klas || '-- SEMUA KLAS --'],
                ['Departemen / Lokasi', lokasiDisplay],
                ['Sub Klas', subKlas || '-- SEMUA SUB KLAS --'],
                ['Kata Kunci Pencarian', q || '-'],
                ['Filter Grid Kustom', gridFilterDisplay],
                ['Limit Tampilan', curLimit === 'all' ? 'Semua (Tanpa Limit)' : `${Number(curLimit).toLocaleString('id-ID')} Baris`],
                ['Jumlah Baris Diekspor', Number(totalRowsExported).toLocaleString('id-ID') + ' item']
            ];

            return {
                exportTitle,
                sheetName,
                infoRows
            };
        }

        window._materialAbortCtrl = null;

        function isFastModeActive() {
            const chk = document.getElementById('chkFastMode');
            return Boolean(chk && chk.checked);
        }

        function syncFastModeUI() {
            const active = isFastModeActive();
            const lbl = document.getElementById('lblFastModeToggle');
            if (lbl) lbl.classList.toggle('active', active);
            if (active) {
                ['alertBannerInvalidKlas', 'alertBannerDiffSatuan', 'alertBannerInvalidSatuan'].forEach(id => {
                    const el = document.getElementById(id);
                    if (el) el.style.display = 'none';
                });
            }
        }

        const FAST_MODE_STORAGE_KEY = 'material_fast_mode_v3';
        let matClientPage = 1;
        let matClientPageSize = 250;
        window._matClientPagedActive = false;

        function getMaterialPageSlice(data) {
            const total = Array.isArray(data) ? data.length : 0;
            if (total <= matClientPageSize) {
                matClientPage = 1;
                window._matClientPagedActive = false;
                renderMaterialClientPager(total, 0, total);
                return { items: data || [], startOffset: 0 };
            }
            const totalPages = Math.max(1, Math.ceil(total / matClientPageSize));
            if (matClientPage < 1) matClientPage = 1;
            if (matClientPage > totalPages) matClientPage = totalPages;
            const startOffset = (matClientPage - 1) * matClientPageSize;
            const endOffset = Math.min(total, startOffset + matClientPageSize);
            window._matClientPagedActive = true;
            renderMaterialClientPager(total, startOffset, endOffset);
            return { items: data.slice(startOffset, endOffset), startOffset };
        }

        function renderMaterialClientPager(total, startOffset, endOffset) {
            const bar = document.getElementById('matClientPagerBar');
            if (!bar) return;
            if (!total || (total <= matClientPageSize && total <= 250)) {
                bar.style.display = 'none';
                bar.innerHTML = '';
                return;
            }
            const totalPages = Math.max(1, Math.ceil(total / matClientPageSize));
            const fromNum = (startOffset + 1).toLocaleString('id-ID');
            const toNum = endOffset.toLocaleString('id-ID');
            const totalNum = total.toLocaleString('id-ID');
            const pageSizeOpts = [100, 250, 500, 1000, 2500, 5000].map(sz =>
                `<option value="${sz}" ${matClientPageSize === sz ? 'selected' : ''}>${sz.toLocaleString('id-ID')}</option>`
            ).join('');
            bar.style.display = 'flex';
            bar.style.flexWrap = 'wrap';
            bar.style.alignItems = 'center';
            bar.style.justifyContent = 'space-between';
            bar.style.gap = '10px';
            bar.style.padding = '10px 14px';
            bar.style.borderTop = '1px solid #e2e8f0';
            bar.style.background = '#f8fafc';
            bar.style.fontSize = '12px';
            bar.style.color = '#334155';
            bar.innerHTML = `
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    <span style="font-weight:700;color:#0f172a;">Menampilkan ${fromNum}&ndash;${toNum} dari ${totalNum} item</span>
                    <span style="color:#64748b;">(Mode ringan: max ${matClientPageSize.toLocaleString('id-ID')} baris/halaman agar browser tidak hang; Ekspor Excel tetap mengunduh semua ${totalNum} item)</span>
                </div>
                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                    <label style="font-size:11px;color:#475569;font-weight:600;">Per hal:
                        <select onchange="changeMaterialClientPageSize(this.value)" style="padding:3px 6px;border:1px solid #cbd5e1;border-radius:6px;font-size:12px;background:#fff;">
                            ${pageSizeOpts}
                        </select>
                    </label>
                    <button type="button" onclick="goMaterialClientPage(1)" ${matClientPage <= 1 ? 'disabled' : ''} style="padding:4px 9px;border:1px solid #cbd5e1;border-radius:6px;background:${matClientPage <= 1 ? '#f1f5f9' : '#fff'};cursor:${matClientPage <= 1 ? 'default' : 'pointer'};font-weight:600;">&laquo; Awal</button>
                    <button type="button" onclick="goMaterialClientPage(${matClientPage - 1})" ${matClientPage <= 1 ? 'disabled' : ''} style="padding:4px 9px;border:1px solid #cbd5e1;border-radius:6px;background:${matClientPage <= 1 ? '#f1f5f9' : '#fff'};cursor:${matClientPage <= 1 ? 'default' : 'pointer'};font-weight:600;">&lsaquo; Prev</button>
                    <span style="padding:0 6px;font-weight:700;color:#1e293b;">Hal ${matClientPage} / ${totalPages}</span>
                    <button type="button" onclick="goMaterialClientPage(${matClientPage + 1})" ${matClientPage >= totalPages ? 'disabled' : ''} style="padding:4px 9px;border:1px solid #cbd5e1;border-radius:6px;background:${matClientPage >= totalPages ? '#f1f5f9' : '#fff'};cursor:${matClientPage >= totalPages ? 'default' : 'pointer'};font-weight:600;">Next &rsaquo;</button>
                    <button type="button" onclick="goMaterialClientPage(${totalPages})" ${matClientPage >= totalPages ? 'disabled' : ''} style="padding:4px 9px;border:1px solid #cbd5e1;border-radius:6px;background:${matClientPage >= totalPages ? '#f1f5f9' : '#fff'};cursor:${matClientPage >= totalPages ? 'default' : 'pointer'};font-weight:600;">Akhir &raquo;</button>
                </div>
            `;
        }

        async function renderActiveMaterialViewRows(seqId) {
            const targetSeq = (seqId !== undefined && seqId !== null) ? seqId : (window._materialLoadSeq = (window._materialLoadSeq || 0) + 1);
            if (activeMaterialView === 'standard') {
                await renderTable(rawItemsData, targetSeq);
                if (targetSeq !== window._materialLoadSeq) return;
                syncKode2ColumnVisibility();
            } else if (activeMaterialView === 'distinct') {
                await renderTableDistinct(rawItemsData, targetSeq);
            } else if (activeMaterialView === 'stock') {
                await renderTableDailyStock(rawItemsData, targetSeq);
            }
        }

        function goMaterialClientPage(p) {
            const total = Array.isArray(rawItemsData) ? rawItemsData.length : 0;
            const totalPages = Math.max(1, Math.ceil(total / matClientPageSize));
            const next = Math.max(1, Math.min(totalPages, parseInt(p, 10) || 1));
            if (next === matClientPage) return;
            matClientPage = next;
            renderActiveMaterialViewRows();
            const resp = document.getElementById('tableResponsive');
            if (resp) resp.scrollTop = 0;
        }

        function changeMaterialClientPageSize(sz) {
            const val = parseInt(sz, 10) || 250;
            if (val === matClientPageSize) return;
            matClientPageSize = val;
            matClientPage = 1;
            renderActiveMaterialViewRows();
        }

        function onToggleFastMode() {
            const active = isFastModeActive();
            try {
                localStorage.setItem(FAST_MODE_STORAGE_KEY, active ? '1' : '0');
                localStorage.setItem('material_fast_mode', active ? '1' : '0');
            } catch (e) {}
            syncFastModeUI();
            loadData();
            if (!active) {
                loadAuditAlertsIfNeeded(true);
            }
        }

        async function fetchMaterialJsonWithRetry(url, fetchOpts = {}, maxRetries = 2) {
            let lastErr = null;
            for (let attempt = 0; attempt <= maxRetries; attempt++) {
                try {
                    const res = await fetch(url, fetchOpts);
                    if (!res.ok) {
                        throw new Error(`HTTP ${res.status} (${res.statusText || 'Server Error'})`);
                    }
                    updateMaterialLoader('Membaca paket data JSON dari server...', 35);
                    return await res.json();
                } catch (err) {
                    if (err && err.name === 'AbortError') throw err;
                    lastErr = err;
                    if (attempt < maxRetries) {
                        updateMaterialLoader(`Koneksi terputus, mencoba ulang (${attempt + 1}/${maxRetries})...`, 20);
                        await new Promise(r => setTimeout(r, 350 * (attempt + 1)));
                        if (fetchOpts.signal && fetchOpts.signal.aborted) {
                            const abErr = new Error('Aborted');
                            abErr.name = 'AbortError';
                            throw abErr;
                        }
                    }
                }
            }
            throw lastErr || new Error('Gagal terhubung ke server');
        }

        async function loadData() {
            const tbody = document.getElementById('tableBody');
            const seqId = ++window._materialLoadSeq;
            if (window._materialAbortCtrl) {
                try { window._materialAbortCtrl.abort(); } catch (e) {}
            }
            window._materialAbortCtrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
            const fastMode = isFastModeActive();

            try {
                const searchEl = document.getElementById('filterSearch') || document.getElementById('searchQuery');
                const q = searchEl ? searchEl.value.trim() : '';
                const klas = (typeof activeKpiFilter !== 'undefined' ? activeKpiFilter : '') || document.getElementById('filterKlas')?.value || '';
                const lokasi = (typeof activeDeptFilter !== 'undefined' ? activeDeptFilter : '') || document.getElementById('filterLokasi')?.value || '';
                const subKlas = document.getElementById('filterSubKlas')?.value || '';
                const plantEl = document.getElementById('filterPlant');
                const plant = plantEl ? (plantEl.value || 'ALL') : 'ALL';
                const txStatus = document.getElementById('filterTxStatus')?.value || '';
                const aktifEl = document.getElementById('filterAktif');
                const aktifFilter = aktifEl ? aktifEl.value : 'Y';
                const curLimit = document.getElementById('filterLimit')?.value || '500';
                const view = typeof activeMaterialView !== 'undefined' ? activeMaterialView : 'standard';

                if (typeof syncKpiCardActive === 'function') syncKpiCardActive(klas);
                if (typeof syncDeptBadgeActive === 'function') syncDeptBadgeActive(lokasi);

                const limitLabel = (curLimit === 'all') ? 'Semua Data (Tanpa Limit)' : `maks. ${Number(curLimit).toLocaleString('id-ID')} baris`;
                showMaterialLoader('Memuat Master Data Barang...', `Mengambil ${limitLabel} dari server (${plant === 'ALL' ? 'Semua Plant' : plant})${fastMode ? ' [Fast Mode]' : ''}...`, 12);

                if (tbody) {
                    tbody.innerHTML = '<tr><td colspan="18" style="text-align:center; padding:20px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memuat data barang...</td></tr>';
                }

                await nextFrame();
                if (seqId !== window._materialLoadSeq) return;

                const fastParam = fastMode ? '&fast=1' : '&fast=0';
                let url = '';
                if (view === 'standard') {
                    url = `material.php?action=list&q=${encodeURIComponent(q)}&klas=${encodeURIComponent(klas)}&lokasi=${encodeURIComponent(lokasi)}&sub_klas=${encodeURIComponent(subKlas)}&tx_status=${encodeURIComponent(txStatus)}&aktif=${encodeURIComponent(aktifFilter)}&plant=${encodeURIComponent(plant)}&cmp_id=${encodeURIComponent(plant)}&limit=${encodeURIComponent(curLimit)}${fastParam}`;
                } else if (view === 'distinct') {
                    url = `material.php?action=list_distinct&q=${encodeURIComponent(q)}&klas=${encodeURIComponent(klas)}&lokasi=${encodeURIComponent(lokasi)}&tx_status=${encodeURIComponent(txStatus)}&aktif=${encodeURIComponent(aktifFilter)}&limit=${encodeURIComponent(curLimit)}${fastParam}`;
                } else if (view === 'stock') {
                    url = `material.php?action=list_daily_stock&q=${encodeURIComponent(q)}&klas=${encodeURIComponent(klas)}&lokasi=${encodeURIComponent(lokasi)}&tx_status=${encodeURIComponent(txStatus)}&aktif=${encodeURIComponent(aktifFilter)}&limit=${encodeURIComponent(curLimit)}${fastParam}`;
                }

                const fetchOpts = window._materialAbortCtrl ? { signal: window._materialAbortCtrl.signal } : {};
                const json = await fetchMaterialJsonWithRetry(url, fetchOpts, 2);
                if (seqId !== window._materialLoadSeq) return;

                if (json.status === 'OK') {
                    rawItemsData = json.data || [];
                    const serverFastMode = (json.fast_mode !== undefined && json.fast_mode !== null) ? Boolean(Number(json.fast_mode)) : fastMode;
                    if (json.kpi) {
                        renderKpiCards(json.kpi);
                    }
                    const deptMap        = json.dept_counts || (json.kpi && json.kpi.dept_counts);
                    const scopeTotal     = json.dept_scope_total ?? (json.kpi && (json.kpi.dept_scope_total ?? json.kpi.total));
                    const allDeptTotal   = json.all_dept_total ?? (json.kpi && json.kpi.all_dept_total);
                    const unassignedTot  = json.unassigned_dept_total ?? (json.kpi && json.kpi.unassigned_dept_total);
                    if (deptMap) {
                        renderDeptKpiCounts(deptMap, scopeTotal, allDeptTotal, unassignedTot);
                    }

                    // Update live badge counter in filter bar AND grid toolbar
                    const countBadge = document.getElementById('badgeRowCounter');
                    const countLbl = document.getElementById('lblCountDisplay');
                    const gridBadge = document.getElementById('gridItemCountBadge');
                    const totalCnt = json.count !== undefined ? json.count : rawItemsData.length;
                    const cntFormatted = Number(totalCnt).toLocaleString('id-ID');

                    let badgeHtml = '';
                    if (curLimit === 'all') {
                        badgeHtml = `<i class="fa-solid fa-infinity" style="color:#52c41a;"></i> Tampil: <b>${cntFormatted} item (Semua)</b>`;
                    } else {
                        badgeHtml = `<i class="fa-solid fa-list-ol"></i> Tampil: <b>${cntFormatted} item</b>`;
                    }

                    if (countLbl) countLbl.innerText = `${cntFormatted} item`;
                    if (countBadge) countBadge.innerHTML = badgeHtml;
                    if (gridBadge) {
                        let txSummaryHtml = '';
                        if (serverFastMode) {
                            txSummaryHtml = ` <span style="margin-left:6px; padding-left:6px; border-left:1px solid #91d5ff; font-size:10px; font-weight:700; color:#d46b08;"><i class="fa-solid fa-bolt"></i> Fast Mode (Tanpa Cek)</span>`;
                        } else if (rawItemsData.length > 0) {
                            const hasTxCount = rawItemsData.reduce((acc, it) => acc + (Number(it.bc1ab2_cnt || 0) > 0 ? 1 : 0), 0);
                            const noTxCount = Math.max(0, rawItemsData.length - hasTxCount);
                            txSummaryHtml = ` <span style="margin-left:6px; padding-left:6px; border-left:1px solid #91d5ff; font-size:10px; font-weight:600;"><span style="color:#389e0d;">${hasTxCount.toLocaleString('id-ID')} Ada BC</span> · <span style="color:#d46b08;">${noTxCount.toLocaleString('id-ID')} Baru</span></span>`;
                        }
                        gridBadge.innerHTML = `<span class="ant-badge" style="background:#e6f7ff; color:#096dd9; border:1px solid #91d5ff; font-weight:700; font-size:11px; padding:3px 10px; border-radius:3px;">${badgeHtml}${txSummaryHtml}</span>`;
                    }

                    updateMaterialLoader(`Menyiapkan tampilan ${cntFormatted} baris tabel...`, 45);
                    await nextFrame();
                    if (seqId !== window._materialLoadSeq) return;

                    matClientPage = 1;
                    await renderActiveMaterialViewRows(seqId);

                    if (seqId === window._materialLoadSeq) {
                        updateMaterialLoader('Selesai!', 100);
                        if (!fastMode) {
                            loadAuditAlertsIfNeeded(false);
                        }
                    }
                } else {
                    getMaterialPageSlice([]);
                    if (tbody) tbody.innerHTML = `<tr><td colspan="18" style="text-align:center; color:red;">${json.message}</td></tr>`;
                }
            } catch (err) {
                if (err && err.name === 'AbortError') return;
                if (seqId === window._materialLoadSeq && tbody) {
                    getMaterialPageSlice([]);
                    tbody.innerHTML = `<tr><td colspan="18" style="text-align:center; color:red;">Gagal memuat: ${err.message}</td></tr>`;
                }
            } finally {
                if (seqId === window._materialLoadSeq) {
                    hideMaterialLoader();
                }
            }
        }

        function initOrRefreshGrid() {
            const isStd = (activeMaterialView === 'standard');
            const targetGridId = 'master_material_grid_' + activeMaterialView;
            const exportMeta = getMaterialExportMeta();

            const onGridColVisChange = (hiddenCols, grid) => {
                if (activeMaterialView !== 'standard') return;
                const k2Idx = getKode2ColIndex(grid);
                if (k2Idx < 0) return;
                const shouldShow = !hiddenCols.includes(k2Idx);
                const chk = document.getElementById('chkShowKode2');
                if (chk) chk.checked = shouldShow;
                try {
                    localStorage.setItem(MATERIAL_SHOW_KODE2_KEY, shouldShow ? '1' : '0');
                } catch (e) {}
                const table = document.getElementById('tblMaterial');
                if (table) table.classList.toggle('hide-col-kode2', !shouldShow);
            };

            if (window.materialGrid && window.materialGrid.gridId === targetGridId) {
                window.materialGrid.options.exportTitle = exportMeta.exportTitle;
                window.materialGrid.options.getExportMeta = (cnt) => getMaterialExportMeta(cnt);
                window.materialGrid.options.onColumnVisibilityChange = onGridColVisChange;
                window.materialGrid.refresh();
            } else {
                if (window.materialGrid && typeof window.materialGrid.destroy === 'function') {
                    window.materialGrid.destroy();
                }
                if (typeof AntEnterpriseGrid !== 'undefined') {
                    window.materialGrid = new AntEnterpriseGrid('#tblMaterial', {
                        gridId: targetGridId,
                        enableSort: true,
                        enableResize: true,
                        enableContextMenu: true,
                        enablePagination: false,
                        skipCols: isStd ? [0, 17] : [0],
                        exportTitle: exportMeta.exportTitle,
                        getExportMeta: (cnt) => getMaterialExportMeta(cnt),
                        onColumnVisibilityChange: onGridColVisChange,
                        onEdit: (tr) => {
                            const btn = tr.querySelector('button[onclick*="openEditModal"]');
                            if (btn) btn.click();
                        },
                        onDocHistory: (tr) => {
                            onMaterialDocHistoryFromGrid(tr);
                        },
                        onChangeKlas: (tr) => {
                            openBulkChangeKlasFromGrid(tr);
                        },
                        onSetDept: (tr) => {
                            openBulkSetDeptFromGrid(tr);
                        },
                        onRequestTransferPlant: (tr) => {
                            openRequestTransferPlantFromGrid(tr);
                        },
                        onDeleteItem: (tr) => {
                            openDeleteItemFromGrid(tr);
                        }
                    });
                }
            }
        }

        const MAT_NUM_FMT = new Intl.NumberFormat('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const MAT_STOCK_FMT_SMART = new Intl.NumberFormat('id-ID', { minimumFractionDigits: 0, maximumFractionDigits: 4 });
        const MAT_STOCK_FMT_DEC = new Intl.NumberFormat('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 4 });

        function formatMaterialStockNumber(val) {
            let num = parseFloat(val) || 0;
            num = Math.round(num * 10000) / 10000;
            if (Math.abs(num) < 1e-6) num = 0;
            const forceDec = Boolean(document.getElementById('chkShowStockDecimal')?.checked);
            return (forceDec ? MAT_STOCK_FMT_DEC : MAT_STOCK_FMT_SMART).format(num);
        }

        function onToggleStockDecimalChanged() {
            const chk = document.getElementById('chkShowStockDecimal');
            try {
                localStorage.setItem('material_stock_show_decimals', chk && chk.checked ? '1' : '0');
            } catch (e) {}
            if (activeMaterialView === 'stock' && Array.isArray(rawItemsData)) {
                renderActiveMaterialViewRows();
            }
        }

        async function renderRowsChunked(tbody, data, buildRowHtml, seqId, startOffset = 0) {
            const total = data.length;
            const CHUNK_SIZE = 700;
            if (total <= CHUNK_SIZE) {
                let html = '';
                for (let i = 0; i < total; i++) {
                    html += buildRowHtml(data[i], startOffset + i);
                }
                tbody.innerHTML = html;
                return true;
            }

            tbody.innerHTML = '';
            for (let start = 0; start < total; start += CHUNK_SIZE) {
                if (seqId !== undefined && seqId !== window._materialLoadSeq) return false;
                const end = Math.min(start + CHUNK_SIZE, total);
                let chunkHtml = '';
                for (let i = start; i < end; i++) {
                    chunkHtml += buildRowHtml(data[i], startOffset + i);
                }
                tbody.insertAdjacentHTML('beforeend', chunkHtml);
                const pct = 45 + Math.round((end / total) * 45);
                updateMaterialLoader(`Merender ${end.toLocaleString('id-ID')} / ${total.toLocaleString('id-ID')} baris ke layar (${Math.round((end / total) * 100)}%)...`, pct);
                await nextFrame();
            }
            return true;
        }

        function renderBc1ab2StatusBadgeHtml(r, isPerPlant = false) {
            if (isFastModeActive() || r.bc1ab2_cnt === undefined || r.bc1ab2_cnt === null) {
                return '';
            }
            const cnt = Number(r.bc1ab2_cnt || 0);
            const otherCnt = Number(r.bc1ab2_other_cnt || 0);
            const inC = Number(r.bc1ab2_in || 0);
            const outC = Number(r.bc1ab2_out || 0);
            const lastDt = r.bc1ab2_last_dt ? `, terakhir ${r.bc1ab2_last_dt}` : '';
            const plantsTxt = r.bc1ab2_plants ? ` | ${r.bc1ab2_plants}` : '';
            const kode = r.KODE_BARANG || '';

            if (cnt > 0) {
                const tip = `Ada ${cnt} transaksi di bc_1ab2 (${inC} masuk / ${outC} keluar${lastDt}${plantsTxt}) — Klik untuk cek History Dokumen`;
                return `<button type="button" onclick="event.stopPropagation(); openMaterialDocHistory('${escapeJs(kode)}')" title="${escapeHtml(tip)}" style="margin-left:5px; background:#f6ffed; color:#389e0d; border:1px solid #b7eb8f; border-radius:3px; padding:0 5px; font-size:9.5px; font-weight:700; line-height:1.5; cursor:pointer; display:inline-flex; align-items:center; gap:3px; vertical-align:middle; font-family:sans-serif;"><i class="fa-solid fa-clock-rotate-left" style="font-size:8.5px;"></i> BC (${cnt})</button>`;
            }
            if (isPerPlant && otherCnt > 0) {
                const tip = `0 transaksi di ${r.cmp_id || '-'}, namun ada ${otherCnt} transaksi di plant lain (${r.bc1ab2_plants || '-'}) — Klik untuk cek History Dokumen`;
                return `<button type="button" onclick="event.stopPropagation(); openMaterialDocHistory('${escapeJs(kode)}')" title="${escapeHtml(tip)}" style="margin-left:5px; background:#e6f7ff; color:#096dd9; border:1px solid #91d5ff; border-radius:3px; padding:0 5px; font-size:9.5px; font-weight:600; line-height:1.5; cursor:pointer; display:inline-flex; align-items:center; gap:3px; vertical-align:middle; font-family:sans-serif;"><i class="fa-solid fa-right-left" style="font-size:8.5px;"></i> BC Plant Lain (${otherCnt})</button>`;
            }
            return `<span title="Data tambahan / master baru — belum ada transaksi di bc_1ab2" style="margin-left:5px; background:#fff7e6; color:#d46b08; border:1px solid #ffd591; border-radius:3px; padding:0 5px; font-size:9px; font-weight:600; line-height:1.5; display:inline-flex; align-items:center; vertical-align:middle; font-family:sans-serif;">Baru</span>`;
        }

        function getMaterialAktifBadgeHtml(aktifVal) {
            const isNonAktif = String(aktifVal || 'Y').trim().toUpperCase() === 'N';
            if (isNonAktif) {
                return `<span class="ant-badge" style="background:#fff1f0; color:#cf1322; border:1px solid #ffa39e; font-weight:700; font-size:9.5px;" title="Non-Aktif (Hanya ada transaksi sebelum tahun 2020, tidak tampil di picker Mutasi Produksi)"><i class="fa-solid fa-ban" style="font-size:8.5px; margin-right:3px;"></i>Non-Aktif</span>`;
            }
            return `<span class="ant-badge" style="background:#f6ffed; color:#389e0d; border:1px solid #b7eb8f; font-weight:700; font-size:9.5px;" title="Aktif"><i class="fa-solid fa-check-circle" style="font-size:8.5px; margin-right:3px;"></i>Aktif</span>`;
        }

        async function renderTable(data, seqId) {
            const tbody = document.getElementById('tableBody');
            const checkAll = document.getElementById('checkAllMat');
            if (checkAll) checkAll.checked = false;

            if (!data || data.length === 0) {
                getMaterialPageSlice([]);
                tbody.innerHTML = '<tr><td colspan="18" style="text-align:center; padding:15px;">Tidak ada item barang ditemukan.</td></tr>';
                updateSelectedMatCount();
                initOrRefreshGrid();
                return;
            }

            const sliceInfo = getMaterialPageSlice(data);
            const ok = await renderRowsChunked(tbody, sliceInfo.items, (r, i) => {
                const kodeEsc = escapeHtml(r.KODE_BARANG);
                const cmpEsc = escapeHtml(r.cmp_id || '');
                const uraianEsc = escapeHtml(r.URAIAN || '-');
                const klasVal = r.KLAS || '';
                const aktifLabel = String(r.AKTIF || 'Y').trim().toUpperCase() === 'N' ? 'Non-Aktif' : 'Aktif';
                const oldKodeEsc = escapeHtml(r.Old_KodeBarang || '-');
                const deptLokasi = escapeHtml(r.DEPT ? r.DEPT + (r.LOKASI ? ' / ' + r.LOKASI : '') : (r.LOKASI || '-'));
                const unitPriceNum = Number(r.UNIT_PRICE || 0);
                const bcCnt = Number(r.bc1ab2_cnt || 0);
                const delBtnStyle = bcCnt > 0 ? 'padding:2px 6px; color:#8c8c8c; opacity:0.45; cursor:not-allowed;' : 'padding:2px 6px; color:var(--danger);';
                const delBtnTitle = bcCnt > 0 ? `Terkunci: Sudah ada ${bcCnt} History BC` : 'Hapus Item (Belum ada History BC)';

                return `
                <tr data-kode="${kodeEsc}" data-cmp="${cmpEsc}" data-old="${escapeHtml(r.Old_KodeBarang || '')}" data-bc-cnt="${bcCnt}">
                    <td style="text-align:center;"><input type="checkbox" class="mat-checkbox" value="${kodeEsc}" data-kode="${kodeEsc}" data-cmp="${cmpEsc}" data-uraian="${escapeHtml(r.URAIAN || '')}" data-klas="${escapeHtml(klasVal)}" onchange="updateSelectedMatCount()"></td>
                    <td style="text-align:center; color:var(--text-muted);" data-export-num="${i + 1}">${i + 1}</td>
                    <td style="text-align:center;" data-export-val="${cmpEsc || '-'}"><span class="ant-badge" style="background:#e6f7ff; color:#096dd9; font-weight:700;">${cmpEsc || '-'}</span></td>
                    <td style="font-weight:600; color:var(--primary); font-family:monospace; white-space:nowrap;" data-export-val="${kodeEsc}"><span>${kodeEsc}</span>${renderBc1ab2StatusBadgeHtml(r, true)}</td>
                    <td class="col-kode2" data-export-val="${escapeHtml(r.KODE_BARANG2 || '-')}">${escapeHtml(r.KODE_BARANG2 || '-')}</td>
                    <td class="col-uraian" style="font-weight:500;" title="${uraianEsc}" data-export-val="${uraianEsc}">${uraianEsc}</td>
                    <td>${escapeHtml(r.MODEL || '-')}</td>
                    <td style="font-family:monospace;" data-export-val="${escapeHtml(r.POS_TARIF || '-')}">${escapeHtml(r.POS_TARIF || '-')}</td>
                    <td>${escapeHtml(r.KODE_SATUAN || 'PCE')}</td>
                    <td style="text-align:right; font-weight:600;" data-export-num="${unitPriceNum}">${MAT_NUM_FMT.format(unitPriceNum)}</td>
                    <td>${escapeHtml(r.KODE_VALUTA || 'IDR')}</td>
                    <td style="text-align:center;" data-export-val="${escapeHtml(klasVal || 'Unclassified')}">${getKlasBadgeHtml(klasVal, true, r.KODE_BARANG)}</td>
                    <td style="text-align:center;" data-export-val="${aktifLabel}">${getMaterialAktifBadgeHtml(r.AKTIF)}</td>
                    <td data-export-val="${deptLokasi}">${deptLokasi}</td>
                    <td data-export-val="${escapeHtml(r.NOTE || '-')}">${escapeHtml(r.NOTE || '-')}</td>
                    <td style="font-family:monospace; font-size:10px; color:var(--text-muted);" title="${oldKodeEsc}" data-export-val="${oldKodeEsc}">${oldKodeEsc}</td>
                    <td style="text-align:center; font-size:10px; color:var(--text-muted);">${escapeHtml(r.Old_Klas || '-')}</td>
                    <td style="text-align:center; white-space:nowrap;">
                        <button class="ant-btn" style="padding:2px 6px;" title="History Dokumen (Klik Kanan)" onclick="openMaterialDocHistory('${escapeJs(r.KODE_BARANG)}')"><i class="fa-solid fa-clock-rotate-left" style="color:#0284c7;"></i></button>
                        <button class="ant-btn" style="padding:2px 6px;" title="Edit Item" onclick="openEditModal(${i})"><i class="fa-solid fa-pen"></i></button>
                        <button class="ant-btn" style="padding:2px 6px; color:#722ed1; border-color:#d3adf7;" title="Pindah Klasifikasi" onclick="quickMoveSingleKlas('${escapeJs(r.KODE_BARANG)}', '${escapeJs(klasVal)}', '${escapeJs(r.cmp_id || '')}')"><i class="fa-solid fa-arrows-split-up-and-left"></i></button>
                        <button class="ant-btn" style="padding:2px 6px; color:#c41d7f; border-color:#ffadd2;" title="Fix/Merge Kode Dobel" onclick="quickMergeSingleKode('${escapeJs(r.KODE_BARANG)}')"><i class="fa-solid fa-code-merge"></i></button>
                        <button class="ant-btn" style="${delBtnStyle}" title="${escapeHtml(delBtnTitle)}" onclick="deleteItem('${escapeJs(r.KODE_BARANG)}', '${escapeJs(r.cmp_id || '')}', ${bcCnt})"><i class="fa-solid fa-trash"></i></button>
                    </td>
                </tr>`;
            }, seqId, sliceInfo.startOffset);

            if (!ok) return;
            updateMaterialLoader('Menyesuaikan kolom & pengaturan grid...', 94);
            await nextFrame();
            updateSelectedMatCount();
            initOrRefreshGrid();
        }

        const DEPT_META_STYLE = {
            'Moldshop':     { icon: 'fa-industry',      color: '#fa8c16', bg: '#fff7e6', border: '#ffd591' },
            'Maintenance':  { icon: 'fa-wrench',        color: '#cf1322', bg: '#fff1f0', border: '#ffa39e' },
            'Production':   { icon: 'fa-gears',         color: '#08979c', bg: '#e6fffb', border: '#87e8de' },
            'GA/Secretary': { icon: 'fa-folder-open',   color: '#c41d7f', bg: '#fff0f6', border: '#ffadd2' },
            'IT':           { icon: 'fa-laptop-code',   color: '#1d39c4', bg: '#f0f5ff', border: '#adc6ff' },
            'HRD':          { icon: 'fa-users',         color: '#531dab', bg: '#f9f0ff', border: '#d3adf7' },
            'Lean':         { icon: 'fa-chart-line',    color: '#389e0d', bg: '#f6ffed', border: '#b7eb8f' },
            'QA/QC/HSE':    { icon: 'fa-shield-halved', color: '#d48806', bg: '#fffbe6', border: '#ffe58f' },
            'LAB':          { icon: 'fa-flask',         color: '#096dd9', bg: '#e6f7ff', border: '#91d5ff' },
            'Dev':          { icon: 'fa-lightbulb',     color: '#d4380d', bg: '#fff2e8', border: '#ffbb96' },
            'Automation':   { icon: 'fa-robot',         color: '#10239e', bg: '#f0f5ff', border: '#adc6ff' }
        };

        function renderMaterialDeptBadgesHtml(lokasiStr) {
            const raw = (lokasiStr || '').trim();
            if (!raw || raw === '-') return '<span style="color:#bfbfbf;">-</span>';
            const parts = raw.split(',').map(s => s.trim()).filter(s => s && s !== '-');
            if (parts.length === 0) return '<span style="color:#bfbfbf;">-</span>';
            return parts.map(d => {
                const st = DEPT_META_STYLE[d] || { icon: 'fa-building-user', color: '#475569', bg: '#f1f5f9', border: '#cbd5e1' };
                return `<span class="ant-badge" style="background:${st.bg}; color:${st.color}; border:1px solid ${st.border}; font-weight:600; font-size:10px; margin:1px 2px; display:inline-flex; align-items:center; gap:4px;"><i class="fa-solid ${st.icon}" style="font-size:9px;"></i>${escapeHtml(d)}</span>`;
            }).join(' ');
        }

        async function renderTableDistinct(data, seqId) {
            const tbody = document.getElementById('tableBody');
            const checkAll = document.getElementById('checkAllMat');
            if (checkAll) checkAll.checked = false;

            if (!data || data.length === 0) {
                getMaterialPageSlice([]);
                tbody.innerHTML = '<tr><td colspan="15" style="text-align:center; padding:15px;">Tidak ada item barang ditemukan.</td></tr>';
                updateSelectedMatCount();
                initOrRefreshGrid();
                return;
            }
            const checkIcon = `<i class="fa-solid fa-circle-check" style="color:#52c41a; font-size:14px;" title="Terdaftar di Plant ini"></i>`;
            const emptyIcon = `<span style="color:#bfbfbf; font-weight:bold;">-</span>`;

            const sliceInfo = getMaterialPageSlice(data);
            const ok = await renderRowsChunked(tbody, sliceInfo.items, (r, i) => {
                const tot = Number(r.total_plant || 0);
                const badgePlant = `<span class="ant-badge" style="background:#f0f5ff; color:#2f54eb; border:1px solid #adc6ff; font-weight:700;">${tot} / 4 Plant</span>`;
                const deptText = (r.LOKASI || '').trim();
                const kodeEsc = escapeHtml(r.KODE_BARANG);
                const uraianEsc = escapeHtml(r.URAIAN || '');
                const klasVal = r.KLAS || '';
                const aktifLabel = String(r.AKTIF || 'Y').trim().toUpperCase() === 'N' ? 'Non-Aktif' : 'Aktif';
                return `
                <tr data-kode="${kodeEsc}" data-old="${escapeHtml(r.Old_KodeBarang || '')}" data-bc-cnt="${Number(r.bc1ab2_cnt || 0)}">
                    <td style="text-align:center;"><input type="checkbox" class="mat-checkbox" value="${kodeEsc}" data-kode="${kodeEsc}" data-cmp="" data-uraian="${uraianEsc}" data-klas="${escapeHtml(klasVal)}" onchange="updateSelectedMatCount()"></td>
                    <td style="text-align:center; color:var(--text-muted);" data-export-num="${i + 1}">${i + 1}</td>
                    <td style="font-weight:600; color:var(--primary); font-family:monospace; white-space:nowrap;" data-export-val="${kodeEsc}"><span>${kodeEsc}</span>${renderBc1ab2StatusBadgeHtml(r, false)}</td>
                    <td class="col-uraian" style="font-weight:500;" title="${uraianEsc}" data-export-val="${escapeHtml(r.URAIAN || '-')}">${escapeHtml(r.URAIAN || '-')}</td>
                    <td data-export-val="${escapeHtml(deptText || '-')}">${renderMaterialDeptBadgesHtml(deptText)}</td>
                    <td>${escapeHtml(r.MODEL || '-')}</td>
                    <td style="font-family:monospace;" data-export-val="${escapeHtml(r.POS_TARIF || '-')}">${escapeHtml(r.POS_TARIF || '-')}</td>
                    <td>${escapeHtml(r.KODE_SATUAN || 'PCE')}</td>
                    <td style="text-align:center;" data-export-val="${escapeHtml(klasVal || 'Unclassified')}">${getKlasBadgeHtml(klasVal, true, r.KODE_BARANG)}</td>
                    <td style="text-align:center;" data-export-val="${aktifLabel}">${getMaterialAktifBadgeHtml(r.AKTIF)}</td>
                    <td style="text-align:center;" data-export-val="${Number(r.has_frm1) ? 'YA' : '-'}">${Number(r.has_frm1) ? checkIcon : emptyIcon}</td>
                    <td style="text-align:center;" data-export-val="${Number(r.has_frm2) ? 'YA' : '-'}">${Number(r.has_frm2) ? checkIcon : emptyIcon}</td>
                    <td style="text-align:center;" data-export-val="${Number(r.has_frm3) ? 'YA' : '-'}">${Number(r.has_frm3) ? checkIcon : emptyIcon}</td>
                    <td style="text-align:center;" data-export-val="${Number(r.has_pdplb) ? 'YA' : '-'}">${Number(r.has_pdplb) ? checkIcon : emptyIcon}</td>
                    <td style="text-align:center;" data-export-num="${tot}">${badgePlant}</td>
                </tr>`;
            }, seqId, sliceInfo.startOffset);

            if (!ok) return;
            updateMaterialLoader('Menyesuaikan kolom & pengaturan grid...', 94);
            await nextFrame();
            updateSelectedMatCount();
            initOrRefreshGrid();
        }

        async function renderTableDailyStock(data, seqId) {
            const tbody = document.getElementById('tableBody');
            const checkAll = document.getElementById('checkAllMat');
            if (checkAll) checkAll.checked = false;

            if (!data || data.length === 0) {
                getMaterialPageSlice([]);
                tbody.innerHTML = '<tr><td colspan="13" style="text-align:center; padding:15px;">Tidak ada data stok ditemukan.</td></tr>';
                updateSelectedMatCount();
                initOrRefreshGrid();
                return;
            }

            function formatStockCell(val) {
                const rawNum = parseFloat(val) || 0;
                const num = Math.abs(Math.round(rawNum * 10000) / 10000) < 1e-6 ? 0 : rawNum;
                const txt = formatMaterialStockNumber(num);
                if (num > 0) {
                    return `<span style="display:inline-block; min-width:28px; padding:1px 7px; border-radius:4px; background:#f6ffed; color:#135200; border:1px solid #73d13d; font-weight:800; font-size:12px; font-variant-numeric:tabular-nums;">${txt}</span>`;
                } else if (num < 0) {
                    return `<span style="display:inline-block; min-width:28px; padding:1px 7px; border-radius:4px; background:#fff1f0; color:#a8071a; border:1px solid #ff7875; font-weight:800; font-size:12px; font-variant-numeric:tabular-nums;" title="Stok Negatif">${txt}</span>`;
                } else {
                    return `<span style="color:#b8bec6; font-weight:500; font-size:11px; font-variant-numeric:tabular-nums;">${txt}</span>`;
                }
            }

            const sliceInfo = getMaterialPageSlice(data);
            const ok = await renderRowsChunked(tbody, sliceInfo.items, (r, i) => {
                const s1 = parseFloat(r.stok_frm1) || 0;
                const s2 = parseFloat(r.stok_frm2) || 0;
                const s3 = parseFloat(r.stok_frm3) || 0;
                const s4 = parseFloat(r.stok_pdplb) || 0;
                const rawTot = parseFloat(r.total_stok) || 0;
                const tot = Math.abs(Math.round(rawTot * 10000) / 10000) < 1e-6 ? 0 : rawTot;
                const totTxt = formatMaterialStockNumber(tot);
                const deptText = (r.LOKASI || '').trim();
                const kodeEsc = escapeHtml(r.KODE_BARANG);
                const uraianEsc = escapeHtml(r.URAIAN || '');
                const klasVal = r.KLAS || '';
                const aktifLabel = String(r.AKTIF || 'Y').trim().toUpperCase() === 'N' ? 'Non-Aktif' : 'Aktif';
                const totFormatted = tot > 0 
                    ? `<span style="display:inline-block; min-width:32px; padding:1px 9px; border-radius:4px; background:#e6f7ff; color:#003a8c; border:1px solid #40a9ff; font-weight:800; font-size:12px; font-variant-numeric:tabular-nums;">${totTxt}</span>` 
                    : (tot < 0 
                        ? `<span style="display:inline-block; min-width:32px; padding:1px 9px; border-radius:4px; background:#ffccc7; color:#820014; border:1px solid #ff4d4f; font-weight:800; font-size:12px; font-variant-numeric:tabular-nums;" title="Total Stok Negatif">${totTxt}</span>` 
                        : `<span style="color:#94a3b8; font-weight:600; font-size:11px; font-variant-numeric:tabular-nums;">${totTxt}</span>`);

                return `
                <tr data-kode="${kodeEsc}" data-old="${escapeHtml(r.Old_KodeBarang || '')}" data-bc-cnt="${Number(r.bc1ab2_cnt || 0)}">
                    <td style="text-align:center;"><input type="checkbox" class="mat-checkbox" value="${kodeEsc}" data-kode="${kodeEsc}" data-cmp="" data-uraian="${uraianEsc}" data-klas="${escapeHtml(klasVal)}" onchange="updateSelectedMatCount()"></td>
                    <td style="text-align:center; color:var(--text-muted);" data-export-num="${i + 1}">${i + 1}</td>
                    <td style="font-weight:600; color:var(--primary); font-family:monospace; white-space:nowrap;" data-export-val="${kodeEsc}"><span>${kodeEsc}</span>${renderBc1ab2StatusBadgeHtml(r, false)}</td>
                    <td class="col-uraian" style="font-weight:500;" title="${uraianEsc}" data-export-val="${escapeHtml(r.URAIAN || '-')}">${escapeHtml(r.URAIAN || '-')}</td>
                    <td data-export-val="${escapeHtml(deptText || '-')}">${renderMaterialDeptBadgesHtml(deptText)}</td>
                    <td style="text-align:center;">${escapeHtml(r.KODE_SATUAN || r.SATUAN || 'PCE')}</td>
                    <td style="text-align:center;" data-export-val="${escapeHtml(klasVal || 'Unclassified')}">${getKlasBadgeHtml(klasVal, true, r.KODE_BARANG)}</td>
                    <td style="text-align:center;" data-export-val="${aktifLabel}">${getMaterialAktifBadgeHtml(r.AKTIF)}</td>
                    <td style="text-align:center;" data-export-num="${s1}">${formatStockCell(s1)}</td>
                    <td style="text-align:center;" data-export-num="${s2}">${formatStockCell(s2)}</td>
                    <td style="text-align:center;" data-export-num="${s3}">${formatStockCell(s3)}</td>
                    <td style="text-align:center;" data-export-num="${s4}">${formatStockCell(s4)}</td>
                    <td style="text-align:center; background:rgba(24,144,255,0.03);" data-export-num="${tot}">${totFormatted}</td>
                </tr>`;
            }, seqId, sliceInfo.startOffset);

            if (!ok) return;
            updateMaterialLoader('Menyesuaikan kolom & pengaturan grid...', 94);
            await nextFrame();
            updateSelectedMatCount();
            initOrRefreshGrid();
        }

        function exportActiveViewReport() {
            exportExcel();
        }

        function exportActiveViewExcel() {
            exportExcel();
        }

        function exportExcelDistinct() {
            exportExcel();
        }

        function exportExcelDailyStock() {
            exportExcel();
        }

        // =====================================================================
        // FITUR HISTORY DOKUMEN PABEAN (bc_1ab2) & CEK IDN/DN
        // =====================================================================
        let currentHistDirFilter = 'ALL';

        function onMaterialDocHistoryFromGrid(tr) {
            if (!tr) return;
            const code = tr.getAttribute('data-kode') || (tr.querySelector('[data-export-val]')?.getAttribute('data-export-val')) || (tr.cells[3]?.innerText.trim().split('\n')[0].trim()) || '';
            if (!code) {
                Swal.fire('Peringatan', 'Kode barang tidak ditemukan pada baris yang dipilih.', 'warning');
                return;
            }
            openMaterialDocHistory(code);
        }

        async function openMaterialDocHistory(kodeBarang) {
            currentDocHistoryTargetCode = kodeBarang;
            currentHistDirFilter = 'ALL';
            document.querySelectorAll('.doc-hist-filter-dir').forEach(b => b.classList.remove('active'));
            document.querySelector('.doc-hist-filter-dir[data-dir="ALL"]')?.classList.add('active');
            const selBc = document.getElementById('docHistFilterBc');
            if (selBc) selBc.value = 'ALL';
            const sInput = document.getElementById('docHistSearchInput');
            if (sInput) sInput.value = '';

            document.getElementById('modalMaterialDocHistory').style.display = 'flex';
            document.getElementById('docHistBadgeKode').innerText = kodeBarang;
            document.getElementById('docHistBadgeUraian').innerText = 'Memuat deskripsi...';
            document.getElementById('docHistBadgeSatuan').innerText = '-';
            document.getElementById('docHistBadgeKlas').innerText = '-';
            document.getElementById('docHistHarmonizedInfo').style.display = 'none';

            document.getElementById('docHistStatTotal').innerText = '...';
            document.getElementById('docHistStatMasuk').innerText = '...';
            document.getElementById('docHistStatKeluar').innerText = '...';
            document.getElementById('docHistStatAju').innerText = '...';

            const tbody = document.getElementById('tblDocHistoryBody');
            tbody.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:25px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin" style="font-size:18px; color:var(--primary);"></i><div style="margin-top:8px;">Memuat riwayat transaksi dari bc_1ab2...</div></td></tr>`;

            try {
                const res = await fetch(`material.php?action=get_item_doc_history&kode_barang=${encodeURIComponent(kodeBarang)}&plant=ALL`);
                const json = await res.json();
                if (json.status === 'OK') {
                    currentDocHistoryItemInfo = json.item;
                    currentDocHistoryRows = json.data || [];
                    const sm = json.summary || {};

                    document.getElementById('docHistHeaderSubtitle').innerText = `Ditemukan ${sm.total_rows || 0} baris transaksi mutasi pabean across ${sm.total_aju || 0} Dokumen AJU`;
                    document.getElementById('docHistBadgeUraian').innerText = json.item.URAIAN || '-';
                    document.getElementById('docHistBadgeSatuan').innerText = json.item.KODE_SATUAN || json.item.UNIT || 'PCE';
                    document.getElementById('docHistBadgeKlas').innerText = json.item.KLAS || 'Unclassified';

                    if (sm.target_codes && sm.target_codes.length > 1) {
                        const oldOnly = sm.target_codes.filter(c => c !== kodeBarang);
                        document.getElementById('docHistOldCodesList').innerText = oldOnly.join(', ');
                        document.getElementById('docHistHarmonizedInfo').style.display = 'inline-flex';
                    } else {
                        document.getElementById('docHistHarmonizedInfo').style.display = 'none';
                    }

                    document.getElementById('docHistStatTotal').innerText = sm.total_rows || 0;
                    document.getElementById('docHistStatMasuk').innerText = `${sm.count_masuk || 0} Dok (${(sm.total_qty_masuk || 0).toLocaleString('id-ID', {maximumFractionDigits:2})})`;
                    document.getElementById('docHistStatKeluar').innerText = `${sm.count_keluar || 0} Dok (${(sm.total_qty_keluar || 0).toLocaleString('id-ID', {maximumFractionDigits:2})})`;
                    document.getElementById('docHistStatAju').innerText = `${sm.total_aju || 0} AJU`;

                    renderFilteredDocHistoryTable();
                } else {
                    tbody.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:20px; color:#ff4d4f;">${json.message}</td></tr>`;
                }
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:20px; color:#ff4d4f;">Gagal memuat history: ${err.message}</td></tr>`;
            }
        }

        function refreshCurrentDocHistory() {
            if (currentDocHistoryTargetCode) {
                openMaterialDocHistory(currentDocHistoryTargetCode);
            }
        }

        function filterDocHistoryDir(dir, btn) {
            currentHistDirFilter = dir;
            document.querySelectorAll('.doc-hist-filter-dir').forEach(b => b.classList.remove('active'));
            if (btn) btn.classList.add('active');
            renderFilteredDocHistoryTable();
        }

        function renderFilteredDocHistoryTable() {
            const tbody = document.getElementById('tblDocHistoryBody');
            if (!currentDocHistoryRows) return;

            const bcFilter = document.getElementById('docHistFilterBc')?.value || 'ALL';
            const term = (document.getElementById('docHistSearchInput')?.value || '').toLowerCase().trim();

            filteredDocHistoryRows = currentDocHistoryRows.filter(r => {
                // Arah Filter
                if (currentHistDirFilter !== 'ALL' && r.ab !== currentHistDirFilter) return false;
                // BC Dokumen Filter
                if (bcFilter !== 'ALL' && String(r.bc) !== String(bcFilter)) return false;
                // Search term
                if (term) {
                    const match = (r.nomor_aju || '').toLowerCase().includes(term) ||
                                  (r.nomor_daftar || '').toLowerCase().includes(term) ||
                                  (r.no_bukti || '').toLowerCase().includes(term) ||
                                  (r.nama_bs || '').toLowerCase().includes(term) ||
                                  (r.kode_barang || '').toLowerCase().includes(term) ||
                                  (r.invoice || '').toLowerCase().includes(term) ||
                                  (r.sj || '').toLowerCase().includes(term);
                    if (!match) return false;
                }
                return true;
            });

            if (filteredDocHistoryRows.length === 0) {
                tbody.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:25px; color:var(--text-muted);">Tidak ada transaksi yang cocok dengan filter yang dipilih.</td></tr>`;
                return;
            }

            tbody.innerHTML = filteredDocHistoryRows.map((r, i) => {
                const isMasuk = (r.ab === 'A');
                const badgeDir = isMasuk 
                    ? `<span class="ant-badge" style="background:#f6ffed; border:1px solid #b7eb8f; color:#389e0d; font-weight:700;"><i class="fa-solid fa-arrow-down"></i> BC ${escapeHtml(r.bc)} In</span>`
                    : `<span class="ant-badge" style="background:#e6f7ff; border:1px solid #91d5ff; color:#096dd9; font-weight:700;"><i class="fa-solid fa-arrow-up"></i> BC ${escapeHtml(r.bc)} Out</span>`;

                const plantBadge = `<span class="plant-chip ${r.cmp_id ? r.cmp_id.toLowerCase().replace('-', '') : ''}">${escapeHtml(r.cmp_id || '-')}</span>`;

                // Tanda jika kode barang adalah varian lama yang diharmonisasikan
                const isVariant = (r.kode_barang !== currentDocHistoryTargetCode);
                const kodeBadge = isVariant 
                    ? `<span title="Varian Kode Lama Harmonisasi" style="color:#c41d7f; font-weight:600; font-family:monospace;"><i class="fa-solid fa-code-merge" style="font-size:9px;"></i> ${escapeHtml(r.kode_barang)}</span>`
                    : `<span style="font-family:monospace; font-weight:600; color:var(--text-heading);">${escapeHtml(r.kode_barang)}</span>`;

                const noBuktiDisplay = escapeHtml(r.no_bukti || r.invoice || r.sj || '-');
                const noBuktiTooltip = `SJ: ${escapeHtml(r.sj || '-')} | Inv: ${escapeHtml(r.invoice || '-')}`;

                return `
                <tr id="histRow_${i}">
                    <td style="text-align:center; color:var(--text-muted);">${i + 1}</td>
                    <td style="text-align:center;">${plantBadge}</td>
                    <td style="text-align:center;">${badgeDir}</td>
                    <td style="font-family:monospace; font-weight:600;">
                        <a href="javascript:void(0)" onclick="openAjuDetailModal('${escapeHtml(r.nomor_aju)}')" style="color:#1890ff; text-decoration:none; display:inline-flex; align-items:center; gap:5px;" title="Klik untuk melihat detail lengkap dokumen AJU ini">
                            <i class="fa-regular fa-file-lines"></i> ${escapeHtml(r.nomor_aju || '-')}
                        </a>
                    </td>
                    <td style="text-align:center; font-family:monospace;">${escapeHtml(r.nomor_daftar || '-')}</td>
                    <td style="text-align:center;">${escapeHtml(r.tanggal_daftar || '-')}</td>
                    <td title="${noBuktiTooltip}" style="font-family:monospace; font-size:10.5px;">${noBuktiDisplay}</td>
                    <td title="${escapeHtml(r.nama_bs || '-')}">${escapeHtml(r.nama_bs || '-')}</td>
                    <td>${kodeBadge}</td>
                    <td style="text-align:right; font-weight:600; font-family:monospace;">${Number(r.qty || 0).toLocaleString('id-ID', {minimumFractionDigits:2, maximumFractionDigits:2})}</td>
                    <td style="text-align:center;">${escapeHtml(r.unit || 'PCE')}</td>
                    <td style="text-align:center;" id="cellIdnDn_${i}">
                        <button type="button" class="ant-btn ant-btn-sm" id="btnIdnDn_${i}" onclick="checkSingleIdnDn(${i})" style="height:22px; font-size:10px; font-weight:600; padding:0 8px; border-color:${isMasuk ? '#52c41a' : '#1890ff'}; color:${isMasuk ? '#389e0d' : '#096dd9'};">
                            <i class="fa-solid fa-magnifying-glass"></i> Cek ${isMasuk ? 'IDN' : 'DN'}
                        </button>
                    </td>
                </tr>`;
            }).join('');
        }

        function exportDocHistoryTable() {
            if (!filteredDocHistoryRows || filteredDocHistoryRows.length === 0) {
                Swal.fire('Info', 'Tidak ada data transaksi untuk diekspor.', 'info');
                return;
            }
            const exportData = filteredDocHistoryRows.map((r, i) => ({
                'No': i + 1,
                'Plant': r.cmp_id || '',
                'Dokumen BC': r.bc || '',
                'Arah': r.ab === 'A' ? 'Masuk' : 'Keluar',
                'Nomor AJU': r.nomor_aju || '',
                'Nomor Daftar': r.nomor_daftar || '',
                'Tanggal Daftar': r.tanggal_daftar || '',
                'Nomor Bukti': r.no_bukti || '',
                'SJ': r.sj || '',
                'Invoice': r.invoice || '',
                'Partner': r.nama_bs || '',
                'Kode Barang': r.kode_barang || '',
                'Uraian': r.uraian || '',
                'Qty': r.qty || 0,
                'Unit': r.unit || '',
                'Nilai': r.nilai || 0,
                'Kurs': r.kurs || 0,
                'DOK IDN/DN': r.dok || ''
            }));
            const ws = XLSX.utils.json_to_sheet(exportData);
            const wb = XLSX.utils.book_new();
            XLSX.utils.book_append_sheet(wb, ws, "History Pabean");
            XLSX.writeFile(wb, `History_Dokumen_${currentDocHistoryTargetCode}_${new Date().toISOString().slice(0,10)}.xlsx`);
        }

        // =====================================================================
        // AJU DOCUMENT DETAIL MODAL LOGIC
        // =====================================================================
        async function syncAjuFromCeisa(nomorAju, cmpId = '', isAuto = false) {
            if (!nomorAju) return { ok: false, message: 'Nomor AJU kosong' };
            const btn = document.getElementById('btnSyncAjuCeisa');
            const origHtml = btn ? btn.innerHTML : '';
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Menarik dari CEISA...';
            }

            try {
                const body = new URLSearchParams();
                body.append('action', 'sync_aju_from_ceisa');
                body.append('nomor_aju', nomorAju);
                if (cmpId) body.append('cmp_id', cmpId);

                const res = await fetch('material.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: body.toString()
                });
                const json = await res.json();
                if (json.status === 'OK') {
                    await openAjuDetailModal(nomorAju, true);
                    return { ok: true, json };
                }
                if (!isAuto && typeof showToast === 'function') {
                    showToast(json.message || 'Gagal menarik dokumen dari CEISA 4.0', 'error');
                }
                return { ok: false, message: json.message || 'Gagal menarik dokumen dari CEISA 4.0' };
            } catch (err) {
                if (!isAuto && typeof showToast === 'function') {
                    showToast('Error koneksi CEISA: ' + err.message, 'error');
                }
                return { ok: false, message: err.message };
            } finally {
                const btnNow = document.getElementById('btnSyncAjuCeisa');
                if (btnNow && btnNow === btn) {
                    btnNow.disabled = false;
                    btnNow.innerHTML = origHtml;
                }
            }
        }

        async function openAjuDetailModal(nomorAju, isRetryAfterSync = false) {
            if (!nomorAju) return;
            document.getElementById('modalAjuDetail').style.display = 'flex';
            document.getElementById('ajuDetailNomorAju').innerText = nomorAju;
            document.getElementById('ajuDetailSubtitle').innerText = 'Memuat informasi detail dokumen...';

            switchAjuDetailTab('tabAjuHeader', document.querySelector('.aju-detail-tab-btn[data-tab="tabAjuHeader"]'));

            const grid = document.getElementById('ajuDetailHeaderGrid');
            grid.innerHTML = '<div style="grid-column:1/-1; text-align:center; padding:30px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memuat detail dokumen...</div>';

            try {
                const res = await fetch(`material.php?action=get_aju_detail&nomor_aju=${encodeURIComponent(nomorAju)}`);
                const json = await res.json();
                if (json.status === 'OK') {
                    let autoSyncError = '';
                    if (!json.found_ceisa && !isRetryAfterSync) {
                        const guessCmp = (json.header && json.header.cmp_id) ? json.header.cmp_id : '';
                        grid.innerHTML = '<div style="grid-column:1/-1; text-align:center; padding:30px; color:var(--primary);"><i class="fa-solid fa-cloud-arrow-down fa-bounce"></i> Menarik dokumen lengkap (CIF, HS, Lampiran, Respon &amp; PO) dari Server CEISA 4.0...</div>';
                        const syncRes = await syncAjuFromCeisa(nomorAju, guessCmp, true);
                        if (syncRes.ok) return;
                        autoSyncError = syncRes.message || 'Belum dapat terhubung ke Server CEISA 4.0';
                    }

                    const h = json.header || {};
                    const docs = json.documents || [];
                    const items = json.ceisa_items && json.ceisa_items.length > 0 ? json.ceisa_items : (json.bc1ab2_items || []);
                    const resps = json.responses || [];
                    const poList = json.po_numbers || [];

                    document.getElementById('ajuDetailBarangCount').innerText = items.length;
                    document.getElementById('ajuDetailDokCount').innerText = docs.length;
                    document.getElementById('ajuDetailResponCount').innerText = resps.length;

                    document.getElementById('ajuDetailSubtitle').innerText = `Dokumen BC ${h.kode_dokumen || h.BC || ''} | No Daftar: ${h.nomor_daftar || '-'} (${h.tanggal_daftar || '-'})`;

                    const poHtml = poList.length === 0
                        ? '<span style="color:var(--text-muted);">- (Tidak tercantum di CEISA / Winline)</span>'
                        : poList.map(p => {
                            const srcText = p.source === 'CEISA'
                                ? 'CEISA'
                                : (p.idn_no ? `${p.source} · ${p.idn_no}${p.idn_dt ? ' (' + p.idn_dt + ')' : ''}` : p.source);
                            const tip = Array.isArray(p.items) && p.items.length > 0 ? p.items.join(' | ') : (srcText || '');
                            return `<span class="ant-badge" title="${escapeHtml(tip)}" style="background:#fff7e6; color:#d46b08; border:1px solid #ffd591; font-family:monospace; font-weight:700; margin-right:4px; margin-bottom:2px; display:inline-flex; align-items:center; gap:4px;">
                                <span>${escapeHtml(p.po_number)}</span>
                                <span style="font-size:9px; font-weight:500; color:#8c8c8c; font-family:sans-serif;">(${escapeHtml(srcText)})</span>
                            </span>`;
                        }).join('');

                    const ppjkRow = h.nama_ppjk
                        ? `<tr><td style="color:var(--text-muted);">PPJK / Pengurus:</td><td>${escapeHtml(h.nama_ppjk)}</td></tr>`
                        : '';

                    // Render TAB 1: HEADER
                    grid.innerHTML = `
                        <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:10px 14px;">
                            <div style="font-weight:700; color:var(--primary); font-size:11px; margin-bottom:8px; border-bottom:1px solid var(--border-color); padding-bottom:4px;">
                                <i class="fa-solid fa-id-card"></i> IDENTITAS PENDAFTARAN &amp; KANTOR
                            </div>
                            <table style="width:100%; font-size:11px; line-height:1.7;">
                                <tr><td style="width:130px; color:var(--text-muted);">Nomor Pengajuan:</td><td style="font-family:monospace; font-weight:700;">${escapeHtml(h.nomor_aju || nomorAju)}</td></tr>
                                <tr><td style="color:var(--text-muted);">Jenis Dokumen BC:</td><td><strong style="color:var(--primary);">BC ${escapeHtml(h.kode_dokumen || h.BC || '-')}</strong></td></tr>
                                <tr><td style="color:var(--text-muted);">Nomor Pendaftaran:</td><td style="font-family:monospace; font-weight:700;">${escapeHtml(h.nomor_daftar || '-')}</td></tr>
                                <tr><td style="color:var(--text-muted);">Tanggal Pendaftaran:</td><td>${escapeHtml(h.tanggal_daftar || '-')}</td></tr>
                                <tr><td style="color:var(--text-muted);">Kantor Pabean:</td><td>${escapeHtml(h.kantor_pabean || h.kode_kantor || '-')}</td></tr>
                                <tr><td style="color:var(--text-muted);">Plant / Perusahaan:</td><td><span class="plant-chip">${escapeHtml(h.cmp_id || '-')}</span></td></tr>
                                ${ppjkRow}
                            </table>
                        </div>

                        <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:10px 14px;">
                            <div style="font-weight:700; color:var(--primary); font-size:11px; margin-bottom:8px; border-bottom:1px solid var(--border-color); padding-bottom:4px;">
                                <i class="fa-solid fa-handshake"></i> ENTITAS &amp; TRANSAKSI
                            </div>
                            <table style="width:100%; font-size:11px; line-height:1.7;">
                                <tr><td style="width:130px; color:var(--text-muted);">Pengirim / Pemasok:</td><td><strong>${escapeHtml(h.nama_pengirim || h.nama_pemasok || '-')}</strong></td></tr>
                                <tr><td style="color:var(--text-muted);">Penerima / Pembeli:</td><td><strong>${escapeHtml(h.nama_penerima || h.nama_importir || '-')}</strong></td></tr>
                                <tr><td style="color:var(--text-muted);">Nomor Bukti (SJ/Inv):</td><td style="font-family:monospace;">${escapeHtml(h.nomor_bukti || h.no_bukti || h.invoice || '-')}</td></tr>
                                <tr><td style="color:var(--text-muted); vertical-align:top;">Nomor PO:</td><td>${poHtml}</td></tr>
                                <tr><td style="color:var(--text-muted);">Valuta / Devisa:</td><td>${escapeHtml(h.kode_valuta || 'USD')} ${Number(h.cif || h.fob || h.harga_penyerahan || 0).toLocaleString('id-ID', {minimumFractionDigits:2})}</td></tr>
                                <tr><td style="color:var(--text-muted);">Berat Bersih / Kotor:</td><td>${Number(h.berat_bersih || 0).toLocaleString('id-ID')} / ${Number(h.berat_kotor || 0).toLocaleString('id-ID')} KGM</td></tr>
                            </table>
                        </div>
                    `;

                    // Render TAB 2: BARANG
                    const tbodyB = document.getElementById('tblAjuBarangBody');
                    if (items.length === 0) {
                        tbodyB.innerHTML = '<tr><td colspan="7" style="text-align:center; padding:15px;">Tidak ada rincian barang.</td></tr>';
                    } else {
                        tbodyB.innerHTML = items.map((it, idx) => {
                            const kode = it.kode_barang || it.KODE_BARANG || '';
                            const uraian = it.uraian || it.URAIAN || '';
                            const hs = it.hs || it.pos_tarif || it.POS_TARIF || '-';
                            const qty = Number(it.jumlah_satuan || it.QTY || 0);
                            const unit = it.kode_satuan || it.UNIT || '';
                            const harga = Number(it.cif || it.harga_penyerahan || it.harga_satuan || it.NILAI || 0);
                            const isCurrent = (kode === currentDocHistoryTargetCode);

                            return `
                            <tr style="${isCurrent ? 'background:#e6f7ff; font-weight:600;' : ''}">
                                <td style="text-align:center;">${it.seri_barang || it.SERI_BARANG || (idx + 1)}</td>
                                <td style="font-family:monospace;">${escapeHtml(kode)} ${isCurrent ? '<span class="ant-badge" style="background:#1890ff; color:#fff; font-size:9px;">Item Aktif</span>' : ''}</td>
                                <td>${escapeHtml(uraian)}</td>
                                <td style="text-align:center; font-family:monospace;">${escapeHtml(hs)}</td>
                                <td style="text-align:right; font-family:monospace;">${qty.toLocaleString('id-ID', {minimumFractionDigits:0, maximumFractionDigits:4})}</td>
                                <td style="text-align:center;">${escapeHtml(unit)}</td>
                                <td style="text-align:right; font-family:monospace;">${harga.toLocaleString('id-ID', {minimumFractionDigits:2, maximumFractionDigits:2})}</td>
                            </tr>`;
                        }).join('');
                    }

                    // Render TAB 3: DOKUMEN LAMPIRAN
                    const tbodyD = document.getElementById('tblAjuDokumenBody');
                    if (docs.length === 0) {
                        tbodyD.innerHTML = '<tr><td colspan="5" style="text-align:center; padding:15px; color:var(--text-muted);">Tidak ada dokumen lampiran yang tercatat di bc_ceisa_dokumen.</td></tr>';
                    } else {
                        tbodyD.innerHTML = docs.map((d, idx) => `
                            <tr>
                                <td style="text-align:center;">${d.seri || d.seri_dokumen || (idx + 1)}</td>
                                <td style="text-align:center; font-family:monospace;">${escapeHtml(d.kode_dokumen || '-')}</td>
                                <td>${escapeHtml(d.nama_dokumen || '-')}</td>
                                <td style="font-family:monospace; font-weight:600;">${escapeHtml(d.nomor_dokumen || '-')}</td>
                                <td style="text-align:center;">${escapeHtml(d.tanggal_dokumen || '-')}</td>
                            </tr>
                        `).join('');
                    }

                    // Render TAB 4: RESPON
                    const tbodyR = document.getElementById('tblAjuResponBody');
                    if (resps.length === 0) {
                        tbodyR.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:15px; color:var(--text-muted);">Tidak ada riwayat respon resmi pabean (SPPB) di tabel bc_ceisa_respons.</td></tr>';
                    } else {
                        tbodyR.innerHTML = resps.map(r => `
                            <tr>
                                <td style="font-family:monospace;">${escapeHtml(r.waktu_respon || r.tanggal_respon || '-')}</td>
                                <td style="text-align:center; font-family:monospace;">${escapeHtml(r.kode_respon || '-')}</td>
                                <td><strong>${escapeHtml(r.nama_respon || '-')}</strong></td>
                                <td style="font-family:monospace; font-weight:700; color:#52c41a;">${escapeHtml(r.nomor_respon || '-')}</td>
                                <td style="text-align:center;">${escapeHtml(r.tanggal_respon || '-')}</td>
                                <td>${escapeHtml(r.keterangan || '-')}</td>
                            </tr>
                        `).join('');
                    }

                    // Footer Actions & Status
                    const linkBox = document.getElementById('ajuDetailEditorLinkBox');
                    linkBox.style.cssText = 'display:flex; align-items:center; gap:8px; flex-wrap:wrap;';
                    const cmpForAction = h.cmp_id || '';
                    const syncBtnHtml = `<button type="button" id="btnSyncAjuCeisa" class="ant-btn" style="font-size:11px; border-color:#1890ff; color:#1890ff;" onclick='syncAjuFromCeisa(${JSON.stringify(nomorAju)}, ${JSON.stringify(cmpForAction)}, false)'><i class="fa-solid fa-cloud-arrow-down"></i> ${json.found_ceisa ? 'Refresh dari CEISA 4.0' : 'Tarik Lengkap dari CEISA 4.0'}</button>`;
                    const pdfBtnHtml = (json.has_id_header || json.found_ceisa)
                        ? `<a href="daftar_dokumen.php?action=cetak_formulir&nomor_aju=${encodeURIComponent(nomorAju)}&cmp_id=${encodeURIComponent(cmpForAction)}" target="_blank" class="ant-btn" style="font-size:11px;"><i class="fa-solid fa-file-pdf" style="color:#ff4d4f;"></i> Cetak PDF CEISA</a>`
                        : '';

                    if (json.found_ceisa) {
                        linkBox.innerHTML = `<span style="font-size:10.5px; color:#389e0d; font-weight:600;"><i class="fa-solid fa-circle-check"></i> Data Lengkap CEISA 4.0</span> ${syncBtnHtml} ${pdfBtnHtml} <a href="/editor.php?nomor_aju=${encodeURIComponent(nomorAju)}" target="_blank" class="ant-btn ant-btn-primary" style="font-size:11px;"><i class="fa-solid fa-up-right-from-square"></i> Buka di Editor CEISA 4.0 &raquo;</a>`;
                    } else {
                        const warnHtml = autoSyncError ? ` <span style="font-size:10px; color:#d46b08;" title="${escapeHtml(autoSyncError)}">(Auto-pull gagal: ${escapeHtml(autoSyncError)})</span>` : '';
                        linkBox.innerHTML = `<span style="font-size:10.5px; color:var(--text-muted);"><i class="fa-solid fa-box-archive"></i> Data historis dari buku mutasi pabean bc_1ab2</span>${warnHtml} ${syncBtnHtml} ${pdfBtnHtml}`;
                    }
                } else {
                    grid.innerHTML = `<div style="grid-column:1/-1; color:#ff4d4f; padding:20px; text-align:center;">${json.message}</div>`;
                }
            } catch (err) {
                grid.innerHTML = `<div style="grid-column:1/-1; color:#ff4d4f; padding:20px; text-align:center;">Gagal memuat detail: ${err.message}</div>`;
            }
        }

        function switchAjuDetailTab(tabId, btn) {
            document.querySelectorAll('.aju-detail-tab-pane').forEach(el => el.style.display = 'none');
            document.querySelectorAll('.aju-detail-tab-btn').forEach(el => el.classList.remove('active'));

            const targetPane = document.getElementById(tabId);
            if (targetPane) targetPane.style.display = 'block';
            if (btn) btn.classList.add('active');
        }

        function onDocHistDateRangeChanged() {
            renderFilteredDocHistoryTable();
        }

        // =====================================================================
        // CEK REKONSILIASI IDN / DN KE WINLINE ERP
        // =====================================================================
        async function checkSingleIdnDn(idx) {
            const row = filteredDocHistoryRows[idx];
            if (!row) return;

            const btn = document.getElementById(`btnIdnDn_${idx}`);
            const originalHtml = btn ? btn.innerHTML : '';
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = `<i class="fa-solid fa-spinner fa-spin"></i> Cek...`;
            }

            const dateRange = document.getElementById('docHistDateRange')?.value || '30';

            try {
                const params = new URLSearchParams({
                    action: 'check_item_idn_dn',
                    nomor_aju: row.nomor_aju || '',
                    kode_barang: row.kode_barang || '',
                    ab: row.ab || '',
                    no_bukti: row.no_bukti || '',
                    sj: row.sj || '',
                    invoice: row.invoice || '',
                    nomor_daftar: row.nomor_daftar || '',
                    tanggal_daftar: row.tanggal_daftar || '',
                    qty: row.qty || 0,
                    dok: row.dok || '',
                    range_days: dateRange
                });

                const res = await fetch(`material.php?${params.toString()}`);
                const json = await res.json();

                if (json.status === 'OK') {
                    if (json.found) {
                        const isMatch = json.is_qty_match;
                        const badgeColor = isMatch ? '#52c41a' : '#faad14';
                        const badgeBg = isMatch ? '#f6ffed' : '#fffbe6';
                        const badgeBorder = isMatch ? '#b7eb8f' : '#ffe58f';
                        const docLabel = (row.ab === 'A' ? 'IDN' : 'DN') + ': ' + json.dn_no;

                        if (btn) {
                            btn.outerHTML = `
                                <button type="button" class="ant-btn ant-btn-sm" onclick="showIdnDnResultModal(${idx}, ${escapeHtml(JSON.stringify(json))})" style="height:22px; font-size:10px; font-weight:700; background:${badgeBg}; border-color:${badgeBorder}; color:${badgeColor}; padding:0 8px;">
                                    <i class="fa-solid fa-circle-check"></i> ${escapeHtml(docLabel)}
                                </button>
                            `;
                        }
                        showIdnDnResultModal(idx, json);
                    } else {
                        if (btn) {
                            btn.disabled = false;
                            btn.innerHTML = `<i class="fa-solid fa-circle-question" style="color:#d46b08;"></i> Tidak Ditemukan`;
                            btn.style.color = '#d46b08';
                            btn.style.borderColor = '#ffd591';
                            btn.style.background = '#fffbe6';
                        }
                        Swal.fire({
                            title: `Pengecekan ${row.ab === 'A' ? 'IDN' : 'DN'} Winline`,
                            text: json.message || 'Tidak ditemukan catatan mutasi delivery note yang cocok di Winline ERP.',
                            icon: 'info'
                        });
                    }
                } else {
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = originalHtml;
                    }
                    Swal.fire('Error', json.message || 'Gagal mengecek rekonsiliasi ke Winline.', 'error');
                }
            } catch (err) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = originalHtml;
                }
                Swal.fire('Error', 'Gagal memproses pengecekan: ' + err.message, 'error');
            }
        }

        async function checkAllVisibleIdnDn() {
            if (!filteredDocHistoryRows || filteredDocHistoryRows.length === 0) {
                Swal.fire('Info', 'Tidak ada data transaksi pada tampilan saat ini.', 'info');
                return;
            }

            const btnAll = document.getElementById('btnCheckAllIdnDn');
            if (btnAll) {
                btnAll.disabled = true;
                btnAll.innerHTML = `<i class="fa-solid fa-spinner fa-spin"></i> Memeriksa Semua...`;
            }

            const dateRange = document.getElementById('docHistDateRange')?.value || '30';
            let countMatched = 0;
            let countTotal = Math.min(filteredDocHistoryRows.length, 50); // limit 50 at once to protect SQL Server

            for (let i = 0; i < countTotal; i++) {
                const row = filteredDocHistoryRows[i];
                const btn = document.getElementById(`btnIdnDn_${i}`);
                if (!btn) continue;

                btn.innerHTML = `<i class="fa-solid fa-spinner fa-spin"></i>`;
                try {
                    const params = new URLSearchParams({
                        action: 'check_item_idn_dn',
                        nomor_aju: row.nomor_aju || '',
                        kode_barang: row.kode_barang || '',
                        ab: row.ab || '',
                        no_bukti: row.no_bukti || '',
                        sj: row.sj || '',
                        invoice: row.invoice || '',
                        nomor_daftar: row.nomor_daftar || '',
                        tanggal_daftar: row.tanggal_daftar || '',
                        qty: row.qty || 0,
                        dok: row.dok || '',
                        range_days: dateRange
                    });

                    const res = await fetch(`material.php?${params.toString()}`);
                    const json = await res.json();
                    if (json.status === 'OK' && json.found) {
                        countMatched++;
                        const isMatch = json.is_qty_match;
                        const badgeColor = isMatch ? '#52c41a' : '#faad14';
                        const badgeBg = isMatch ? '#f6ffed' : '#fffbe6';
                        const badgeBorder = isMatch ? '#b7eb8f' : '#ffe58f';
                        const docLabel = (row.ab === 'A' ? 'IDN' : 'DN') + ': ' + json.dn_no;

                        btn.outerHTML = `
                            <button type="button" class="ant-btn ant-btn-sm" onclick="showIdnDnResultModal(${i}, ${escapeHtml(JSON.stringify(json))})" style="height:22px; font-size:10px; font-weight:700; background:${badgeBg}; border-color:${badgeBorder}; color:${badgeColor}; padding:0 8px;">
                                <i class="fa-solid fa-circle-check"></i> ${escapeHtml(docLabel)}
                            </button>
                        `;
                    } else {
                        btn.innerHTML = `<i class="fa-solid fa-circle-question" style="color:#bfbfbf;"></i> -`;
                        btn.style.color = '#8c8c8c';
                        btn.style.borderColor = '#d9d9d9';
                    }
                } catch (e) {}
            }

            if (btnAll) {
                btnAll.disabled = false;
                btnAll.innerHTML = `<i class="fa-solid fa-bolt"></i> Cek Semua IDN / DN`;
            }

            Swal.fire({
                title: 'Pemeriksaan Selesai',
                text: `Berhasil memeriksa ${countTotal} dokumen. Ditemukan ${countMatched} mutasi cocok di Winline ERP.`,
                icon: 'success'
            });
        }

        function showIdnDnResultModal(idx, res) {
            const row = filteredDocHistoryRows[idx] || {};
            const isMasuk = (res.direction === 'INBOUND');

            document.getElementById('modalIdnDnDetail').style.display = 'flex';
            document.getElementById('idnDnDetailTitle').innerHTML = isMasuk 
                ? `<i class="fa-solid fa-arrow-down" style="color:#fff;"></i> Hasil Rekonsiliasi IDN (Delivery Note Masuk): <strong>${escapeHtml(res.dn_no || '')}</strong>`
                : `<i class="fa-solid fa-arrow-up" style="color:#fff;"></i> Hasil Rekonsiliasi DN (Delivery Note Keluar / Order2Cash): <strong>${escapeHtml(res.dn_no || '')}</strong>`;

            const headerBg = isMasuk ? 'linear-gradient(135deg, #10b981, #059669)' : 'linear-gradient(135deg, #0284c7, #0369a1)';
            document.getElementById('idnDnDetailHeader').style.background = headerBg;

            const qtyBc = Number(res.qty_bc || row.qty || 0);
            const qtyErp = Number(res.qty_erp || 0);
            const isQtyMatch = res.is_qty_match;

            let detailsTableHtml = '';
            if (res.details && res.details.length > 0) {
                detailsTableHtml = `
                    <div style="margin-top:14px;">
                        <div style="font-weight:700; font-size:11px; color:var(--text-heading); margin-bottom:6px;">
                            <i class="fa-solid fa-list-check"></i> Rincian Baris Barang di ERP / Delivery Note:
                        </div>
                        <table class="ant-table" style="width:100%; font-size:10.5px;">
                            <thead>
                                <tr style="background:var(--bg-base);">
                                    <th>Kode Barang ERP</th>
                                    <th>Nama Barang</th>
                                    ${res.details[0].color ? '<th>Color</th>' : ''}
                                    ${res.details[0].size ? '<th>Size</th>' : ''}
                                    <th style="text-align:right;">Qty ERP</th>
                                    <th>UoM</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${res.details.map(d => `
                                    <tr>
                                        <td style="font-family:monospace; font-weight:600;">${escapeHtml(d.item_code || '-')}</td>
                                        <td>${escapeHtml(d.item_name || '-')}</td>
                                        ${d.color ? `<td>${escapeHtml(d.color)}</td>` : ''}
                                        ${d.size ? `<td>${escapeHtml(d.size)}</td>` : ''}
                                        <td style="text-align:right; font-weight:700;">${Number(d.qty || 0).toLocaleString('id-ID', {minimumFractionDigits:2, maximumFractionDigits:2})}</td>
                                        <td>${escapeHtml(d.uom || 'PR')}</td>
                                    </tr>
                                `).join('')}
                            </tbody>
                        </table>
                    </div>
                `;
            }

            document.getElementById('idnDnDetailBody').innerHTML = `
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                    <!-- SISI BEA CUKAI CEISA -->
                    <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:10px 14px;">
                        <div style="font-weight:700; font-size:11px; color:#1890ff; margin-bottom:8px; border-bottom:1px solid var(--border-color); padding-bottom:4px;">
                            <i class="fa-solid fa-file-shield"></i> DOKUMEN BEA CUKAI (CEISA 4.0)
                        </div>
                        <table style="width:100%; font-size:11px; line-height:1.8;">
                            <tr><td style="width:120px; color:var(--text-muted);">Nomor AJU:</td><td style="font-family:monospace; font-weight:600;">${escapeHtml(row.nomor_aju || '-')}</td></tr>
                            <tr><td style="color:var(--text-muted);">Dokumen BC:</td><td><strong>BC ${escapeHtml(row.bc || '-')} (${isMasuk ? 'Masuk' : 'Keluar'})</strong></td></tr>
                            <tr><td style="color:var(--text-muted);">Nomor Daftar:</td><td style="font-family:monospace;">${escapeHtml(row.nomor_daftar || '-')}</td></tr>
                            <tr><td style="color:var(--text-muted);">Tanggal Daftar:</td><td>${escapeHtml(row.tanggal_daftar || '-')}</td></tr>
                            <tr><td style="color:var(--text-muted);">Nomor Bukti:</td><td style="font-family:monospace;">${escapeHtml(row.no_bukti || row.invoice || '-')}</td></tr>
                            <tr><td style="color:var(--text-muted);">Partner BC:</td><td>${escapeHtml(row.nama_bs || '-')}</td></tr>
                            <tr><td style="color:var(--text-muted);">Kode Barang BC:</td><td style="font-family:monospace; font-weight:700;">${escapeHtml(row.kode_barang || '-')}</td></tr>
                            <tr><td style="color:var(--text-muted);">Qty Dokumen BC:</td><td style="font-weight:700; font-size:12px; color:var(--text-heading);">${qtyBc.toLocaleString('id-ID', {minimumFractionDigits:2, maximumFractionDigits:2})} ${escapeHtml(row.unit || 'PCE')}</td></tr>
                        </table>
                    </div>

                    <!-- SISI WINLINE ERP / ORDER2CASH -->
                    <div style="background:#f6ffed; border:1px solid #b7eb8f; border-radius:4px; padding:10px 14px;">
                        <div style="font-weight:700; font-size:11px; color:#389e0d; margin-bottom:8px; border-bottom:1px solid #d9f7be; padding-bottom:4px;">
                            <i class="fa-solid fa-server"></i> REKONSILIASI WINLINE ERP / ORDER2CASH
                        </div>
                        <table style="width:100%; font-size:11px; line-height:1.8;">
                            <tr><td style="width:120px; color:var(--text-muted);">Nomor DN:</td><td style="font-family:monospace; font-weight:700; color:#389e0d;">${escapeHtml(res.dn_no || '-')}</td></tr>
                            ${res.inv_no ? `<tr><td style="color:var(--text-muted);">Nomor Invoice:</td><td style="font-family:monospace; font-weight:600;">${escapeHtml(res.inv_no)}</td></tr>` : ''}
                            ${res.po_number ? `<tr><td style="color:var(--text-muted);">Nomor PO:</td><td style="font-family:monospace; font-weight:600;">${escapeHtml(res.po_number)}</td></tr>` : ''}
                            <tr><td style="color:var(--text-muted);">Tanggal Kirim/Tiba:</td><td>${escapeHtml(res.delivery_dt || '-')}</td></tr>
                            <tr><td style="color:var(--text-muted);">Customer/Supplier:</td><td><strong>${escapeHtml(res.partner_name || '-')}</strong></td></tr>
                            ${res.range_days !== undefined ? `<tr><td style="color:var(--text-muted);">Toleransi Range:</td><td><span class="ant-badge" style="background:#f0f5ff; color:#2f54eb; border-color:#d6e4ff; font-weight:600;"><i class="fa-solid fa-calendar-days"></i> ± ${res.range_days} Hari (${res.date_from} s/d ${res.date_to})</span></td></tr>` : ''}
                            ${res.sppb ? `<tr><td style="color:var(--text-muted);">Nomor SPPB ERP:</td><td style="font-family:monospace; font-weight:600; color:#52c41a;">${escapeHtml(res.sppb)}</td></tr>` : ''}
                            <tr><td style="color:var(--text-muted);">Metode Pencocokan:</td><td><span class="ant-badge" style="background:#e6f7ff; color:#096dd9; border-color:#91d5ff;">${escapeHtml(res.match_type || '-')}</span></td></tr>
                            <tr><td style="color:var(--text-muted);">Total Qty ERP:</td><td style="font-weight:700; font-size:12px; color:#389e0d;">${qtyErp.toLocaleString('id-ID', {minimumFractionDigits:2, maximumFractionDigits:2})}</td></tr>
                        </table>
                    </div>
                </div>

                <!-- STATUS KECOCOKAN QTY -->
                <div style="margin-top:12px; background:${isQtyMatch ? '#f6ffed' : '#fffbe6'}; border:1px solid ${isQtyMatch ? '#b7eb8f' : '#ffe58f'}; border-radius:4px; padding:8px 14px; display:flex; align-items:center; justify-content:space-between;">
                    <div style="display:flex; align-items:center; gap:8px;">
                        <i class="fa-solid ${isQtyMatch ? 'fa-circle-check' : 'fa-triangle-exclamation'}" style="font-size:16px; color:${isQtyMatch ? '#52c41a' : '#faad14'};"></i>
                        <div>
                            <strong style="color:${isQtyMatch ? '#389e0d' : '#d46b08'}; font-size:11.5px;">${isQtyMatch ? 'Kuantitas Sempurna Cocok (Match 100%)' : 'Perbedaan Kuantitas Ditemukan'}</strong>
                            <div style="font-size:10.5px; color:var(--text-muted);">Qty BC: <strong>${qtyBc.toLocaleString('id-ID', {maximumFractionDigits:2})}</strong> vs Qty ERP: <strong>${qtyErp.toLocaleString('id-ID', {maximumFractionDigits:2})}</strong> (Selisih: <strong>${Math.abs(qtyBc - qtyErp).toLocaleString('id-ID', {maximumFractionDigits:2})}</strong>)</div>
                        </div>
                    </div>
                    <span class="ant-badge" style="background:${isQtyMatch ? '#52c41a' : '#faad14'}; color:#fff; font-weight:700; font-size:11px;">
                        ${isQtyMatch ? 'COCOK' : 'BEDA QTY'}
                    </span>
                </div>

                ${detailsTableHtml}
            `;
        }


        function toggleSelectAllMat(masterCb) {
            const cbs = document.querySelectorAll('.mat-checkbox');
            cbs.forEach(cb => { cb.checked = masterCb.checked; });
            updateSelectedMatCount();
        }

        function getSelectedMatItems() {
            const cbs = document.querySelectorAll('.mat-checkbox:checked');
            return Array.from(cbs).map(cb => {
                const tr = cb.closest('tr');
                const hasCmpAttr = cb.hasAttribute('data-cmp');
                return {
                    kode: cb.getAttribute('data-kode') || cb.value || '',
                    cmp_id: hasCmpAttr ? (cb.getAttribute('data-cmp') || '') : (tr?.cells[2]?.innerText?.trim() || ''),
                    uraian: cb.getAttribute('data-uraian') || (tr?.querySelector('.col-uraian')?.innerText?.trim() || ''),
                    klas: cb.getAttribute('data-klas') || (tr?.cells[11]?.innerText?.trim() || '')
                };
            });
        }

        function getSelectedMatCodes() {
            const items = getSelectedMatItems();
            return Array.from(new Set(items.map(it => it.kode).filter(Boolean)));
        }

        function uncheckAllMat() {
            const cbs = document.querySelectorAll('.mat-checkbox');
            cbs.forEach(cb => { cb.checked = false; });
            const masterCb = document.getElementById('checkAllMat');
            if (masterCb) masterCb.checked = false;
            updateSelectedMatCount();
        }

        function openRequestTransferPlantFromGrid(tr) {
            let items = getSelectedMatItems();
            if (items.length === 0 && tr) {
                const cb = tr.querySelector('.mat-checkbox');
                if (cb) {
                    cb.checked = true;
                    updateSelectedMatCount();
                    items = getSelectedMatItems();
                }
            }
            if (items.length === 0) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Tidak Ada Item Terpilih',
                    text: 'Silakan centang minimal 1 baris item barang atau klik kanan langsung pada baris item yang ingin ditransfer antar plant.'
                });
                return;
            }

            const seenKey = new Set();
            const enriched = [];
            const plantVotes = {};
            const deptVotes = {};

            items.forEach(it => {
                const kodeKey = String(it.kode || '').trim();
                if (!kodeKey) return;
                const rawMatch = (Array.isArray(rawItemsData) ? rawItemsData : []).find(r =>
                    String(r.KODE_BARANG || '').trim() === kodeKey && (!it.cmp_id || String(r.cmp_id || '') === String(it.cmp_id || ''))
                ) || (Array.isArray(rawItemsData) ? rawItemsData : []).find(r =>
                    String(r.KODE_BARANG || '').trim() === kodeKey
                ) || {};

                // Hindari duplikat kode yang sama jika user mencentang dari 2 plant berbeda
                if (seenKey.has(kodeKey.toLowerCase())) return;
                seenKey.add(kodeKey.toLowerCase());

                const itemCmp = String(rawMatch.cmp_id || it.cmp_id || '').trim();
                if (itemCmp && itemCmp !== 'ALL') {
                    plantVotes[itemCmp] = (plantVotes[itemCmp] || 0) + 1;
                } else {
                    const stockPairs = [
                        ['FRM-1', parseFloat(rawMatch.stok_frm1) || 0],
                        ['FRM-2', parseFloat(rawMatch.stok_frm2) || 0],
                        ['FRM-3', parseFloat(rawMatch.stok_frm3) || 0],
                        ['PDPLB', parseFloat(rawMatch.stok_pdplb) || 0]
                    ].sort((a, b) => b[1] - a[1]);
                    if (stockPairs[0][1] > 0) {
                        plantVotes[stockPairs[0][0]] = (plantVotes[stockPairs[0][0]] || 0) + 1;
                    }
                }

                const lokasiRaw = String(rawMatch.LOKASI || '').trim();
                lokasiRaw.split(',').map(s => s.trim()).filter(s => s && s !== '-').forEach(d => {
                    deptVotes[d] = (deptVotes[d] || 0) + 1;
                });

                enriched.push({
                    kode_barang: kodeKey,
                    nama_barang: String(rawMatch.URAIAN || it.uraian || kodeKey),
                    sat: String(rawMatch.KODE_SATUAN || rawMatch.SATUAN || 'PCE'),
                    klas: String(rawMatch.KLAS || it.klas || 'General'),
                    pos_tarif: String(rawMatch.POS_TARIF || ''),
                    dept: lokasiRaw,
                    cmp_id: itemCmp
                });
            });

            let plantAsal = '';
            const sortedPlants = Object.entries(plantVotes).sort((a, b) => b[1] - a[1]);
            if (sortedPlants.length > 0) {
                plantAsal = sortedPlants[0][0];
            } else {
                const filterPlant = document.getElementById('filterPlant')?.value || '';
                if (filterPlant && filterPlant !== 'ALL') plantAsal = filterPlant;
                else if (typeof sessionCmpId !== 'undefined' && sessionCmpId && sessionCmpId !== 'ALL' && sessionCmpId !== 'SYSTEM') plantAsal = sessionCmpId;
                else plantAsal = 'FRM-1';
            }

            let deptPemohon = '';
            const curDeptFilter = (typeof activeDeptFilter !== 'undefined' ? activeDeptFilter : '') || (document.getElementById('filterLokasi')?.value || '');
            if (curDeptFilter && curDeptFilter !== 'ALL_DEPT' && curDeptFilter !== '(Tanpa Dept)') {
                deptPemohon = curDeptFilter;
            } else {
                const sortedDepts = Object.entries(deptVotes).sort((a, b) => b[1] - a[1]);
                deptPemohon = sortedDepts.length > 0 ? sortedDepts[0][0] : 'Maintenance';
            }

            const payload = {
                ts: Date.now(),
                plant_asal: plantAsal,
                dept_pemohon: deptPemohon,
                items: enriched
            };

            try {
                localStorage.setItem('bppb_transfer_prefill_v1', JSON.stringify(payload));
            } catch (e) {
                Swal.fire('Error', 'Gagal menyiapkan data transfer: ' + e.message, 'error');
                return;
            }

            if (window.parent && typeof window.parent.switchMainTab === 'function') {
                if (typeof window.parent.showToast === 'function') {
                    window.parent.showToast(`Membuka Request Transfer Plant (${enriched.length} item)...`);
                }
                window.parent.switchMainTab('department_request');
            } else {
                window.location.href = `/department_request.php?cmp_id=${encodeURIComponent(plantAsal)}&prefill=1`;
            }
        }

        function openBulkChangeKlasFromGrid(tr) {
            const items = getSelectedMatItems();
            if (items.length > 0) {
                openPindahKlasModal('selected');
                return;
            }
            if (tr) {
                const cb = tr.querySelector('.mat-checkbox');
                if (cb) {
                    cb.checked = true;
                    updateSelectedMatCount();
                }
            }
            openPindahKlasModal('selected');
        }

        function openBulkSetDeptFromGrid(tr) {
            let items = getSelectedMatItems();
            if (items.length === 0 && tr) {
                const cb = tr.querySelector('.mat-checkbox');
                if (cb) {
                    cb.checked = true;
                    updateSelectedMatCount();
                    items = getSelectedMatItems();
                }
            }
            if (items.length === 0) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Tidak Ada Item Terpilih',
                    text: 'Silakan centang minimal 1 baris item barang atau klik kanan langsung pada baris item yang ingin diatur departemennya.'
                });
                return;
            }

            const deptEntries = Object.entries(DEPT_META_STYLE);
            const optionsHtml = `<option value="">-- Belum Ada Departemen / Kosongkan (-) --</option>` +
                deptEntries.map(([name]) => `<option value="${escapeHtml(name)}">${escapeHtml(name)}</option>`).join('');

            const chipsHtml = deptEntries.map(([name, st]) => `
                <button type="button" class="swal-dept-chip" data-dept="${escapeHtml(name)}"
                    style="background:${st.bg}; color:${st.color}; border:1px solid ${st.border}; padding:4px 9px; border-radius:14px; font-size:11px; font-weight:600; cursor:pointer; display:inline-flex; align-items:center; gap:5px;">
                    <i class="fa-solid ${st.icon}" style="font-size:10px;"></i>${escapeHtml(name)}
                </button>
            `).join('') + `
                <button type="button" class="swal-dept-chip" data-dept=""
                    style="background:#f5f5f5; color:#595959; border:1px solid #d9d9d9; padding:4px 9px; border-radius:14px; font-size:11px; font-weight:600; cursor:pointer; display:inline-flex; align-items:center; gap:5px;">
                    <i class="fa-solid fa-ban" style="font-size:10px;"></i>Kosongkan (-)
                </button>`;

            const sampleCodes = items.slice(0, 5).map(it => `<code style="margin:0 2px;">${escapeHtml(it.kode)}</code>`).join(', ') +
                (items.length > 5 ? ` +${items.length - 5} lainnya` : '');

            Swal.fire({
                icon: 'question',
                title: `Set Departemen (${items.length} Item Terpilih)`,
                width: 540,
                html: `
                    <div style="text-align:left; font-size:11.5px; margin-bottom:10px; padding:8px 10px; background:#e6fffb; border:1px solid #87e8de; border-radius:4px; color:#006d75;">
                        <i class="fa-solid fa-circle-info"></i> Item terpilih: ${sampleCodes}
                        <div style="font-size:10px; margin-top:3px; color:#08979c;"><i class="fa-solid fa-globe"></i> Perubahan berlaku sinkron untuk <b>semua Plant</b> dengan Kode Barang yang sama.</div>
                    </div>
                    <div style="text-align:left; margin-bottom:10px;">
                        <label style="display:block; font-size:11px; font-weight:700; margin-bottom:5px;">Pilih Departemen Tujuan:</label>
                        <select id="swalBulkTargetDept" class="form-control" style="width:100%; height:32px; font-size:12px; font-weight:600; border:1px solid #08979c; border-radius:4px; padding:0 8px;">
                            ${optionsHtml}
                        </select>
                    </div>
                    <div style="text-align:left;">
                        <div style="font-size:10px; color:#8c8c8c; margin-bottom:5px;">Atau klik cepat Departemen:</div>
                        <div id="swalDeptChipWrap" style="display:flex; flex-wrap:wrap; gap:6px;">
                            ${chipsHtml}
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: '<i class="fa-solid fa-check"></i> Terapkan Departemen',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#08979c',
                didOpen: () => {
                    const sel = document.getElementById('swalBulkTargetDept');
                    const chips = document.querySelectorAll('.swal-dept-chip');
                    const syncChips = (val) => {
                        chips.forEach(c => {
                            const match = c.getAttribute('data-dept') === val;
                            c.style.boxShadow = match ? '0 0 0 2px #08979c' : 'none';
                            c.style.transform = match ? 'scale(1.03)' : 'scale(1)';
                        });
                    };
                    if (sel) {
                        sel.addEventListener('change', () => syncChips(sel.value));
                    }
                    chips.forEach(chip => {
                        chip.addEventListener('click', () => {
                            const val = chip.getAttribute('data-dept') || '';
                            if (sel) sel.value = val;
                            syncChips(val);
                        });
                    });
                },
                preConfirm: () => {
                    const sel = document.getElementById('swalBulkTargetDept');
                    return sel ? sel.value : '';
                }
            }).then(async (res) => {
                if (!res.isConfirmed) return;
                const targetDept = res.value || '';

                Swal.fire({
                    title: 'Menyimpan Departemen...',
                    text: `Memperbarui departemen untuk ${items.length} item...`,
                    allowOutsideClick: false,
                    didOpen: () => Swal.showLoading()
                });

                const fd = new FormData();
                fd.append('action', 'set_dept');
                fd.append('target_dept', targetDept);
                fd.append('items', JSON.stringify(items));

                try {
                    const resp = await fetch('material.php', { method: 'POST', body: fd });
                    const json = await resp.json();
                    if (json.status === 'OK') {
                        await Swal.fire({
                            icon: 'success',
                            title: 'Departemen Berhasil Diperbarui!',
                            text: json.message,
                            confirmButtonColor: '#08979c'
                        });
                        uncheckAllMat();
                        loadData();
                    } else {
                        Swal.fire({ icon: 'error', title: 'Gagal', text: json.message || 'Gagal memperbarui departemen.' });
                    }
                } catch (err) {
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Koneksi gagal: ' + err.message });
                }
            });
        }

        function updateSelectedMatCount() {
            const items = getSelectedMatItems();
            const badge = document.getElementById('badgeSelectedMat');
            const badgeMerge = document.getElementById('badgeMergeMat');
            const lbl = document.getElementById('pindahSelectedCountLabel');
            if (badge) {
                if (items.length > 0) {
                    badge.style.display = 'inline-block';
                    badge.innerText = items.length;
                } else {
                    badge.style.display = 'none';
                }
            }
            if (badgeMerge) {
                if (items.length > 0) {
                    badgeMerge.style.display = 'inline-block';
                    badgeMerge.innerText = items.length;
                } else {
                    badgeMerge.style.display = 'none';
                }
            }
            if (lbl) lbl.innerText = items.length;

            // Floating Selection Bar
            const selBar = document.getElementById('materialSelectionBar');
            const selBarCount = document.getElementById('selBarCount');
            if (selBar) {
                if (items.length > 0) {
                    selBar.style.display = 'flex';
                    if (selBarCount) selBarCount.innerText = items.length;
                } else {
                    selBar.style.display = 'none';
                }
            }

            const masterCb = document.getElementById('checkAllMat');
            const allCbs = document.querySelectorAll('.mat-checkbox');
            if (masterCb && allCbs.length > 0) {
                masterCb.checked = (items.length === allCbs.length);
            }

            // Highlight baris tabel yang dicentang
            allCbs.forEach(cb => {
                const tr = cb.closest('tr');
                if (tr) {
                    if (cb.checked) {
                        tr.classList.add('ant-grid-row-selected');
                    } else {
                        tr.classList.remove('ant-grid-row-selected');
                    }
                }
            });
        }

        function quickMoveSingleKlas(kodeBarang, currentKlas, cmpId) {
            const allCbs = document.querySelectorAll('.mat-checkbox');
            allCbs.forEach(cb => {
                const c = cb.getAttribute('data-kode') || cb.value;
                const p = cb.getAttribute('data-cmp') || '';
                if (cmpId) {
                    cb.checked = (c === kodeBarang && p === cmpId);
                } else {
                    cb.checked = (c === kodeBarang);
                }
            });
            updateSelectedMatCount();
            openPindahKlasModal('selected');
        }

        let currentPindahTab = 'selected';

        async function openPindahKlasModal(defaultTab) {
            const selected = getSelectedMatCodes();
            if (defaultTab) {
                switchPindahTab(defaultTab);
            } else if (selected.length > 0) {
                switchPindahTab('selected');
            } else {
                switchPindahTab('bulk');
            }

            renderPindahSelectedAlert();
            await loadKlasSummaryForBulk();

            document.getElementById('modalPindahKlas').style.display = 'flex';
        }

        function closePindahKlasModal() {
            document.getElementById('modalPindahKlas').style.display = 'none';
        }

        function switchPindahTab(tab) {
            currentPindahTab = tab;
            const pSel = document.getElementById('panelPindahSelected');
            const pBulk = document.getElementById('panelPindahBulk');
            const pSync = document.getElementById('panelSyncAll');
            const btnSel = document.getElementById('tabBtnPindahSelected');
            const btnBulk = document.getElementById('tabBtnPindahBulk');
            const btnSync = document.getElementById('tabBtnSyncAll');
            const btnExec = document.getElementById('btnExecutePindah');

            pSel.style.display = (tab === 'selected') ? 'block' : 'none';
            pBulk.style.display = (tab === 'bulk') ? 'block' : 'none';
            pSync.style.display = (tab === 'sync') ? 'block' : 'none';

            btnSel.className = (tab === 'selected') ? 'ant-btn ant-btn-sm ant-btn-primary' : 'ant-btn ant-btn-sm';
            btnBulk.className = (tab === 'bulk') ? 'ant-btn ant-btn-sm ant-btn-primary' : 'ant-btn ant-btn-sm';
            btnSync.className = (tab === 'sync') ? 'ant-btn ant-btn-sm ant-btn-primary' : 'ant-btn ant-btn-sm';

            if (tab === 'sync') {
                btnExec.innerHTML = '<i class="fa-solid fa-sync"></i> Jalankan Sinkronisasi ke IT Inv';
                btnExec.style.background = '#096dd9';
                btnExec.style.borderColor = '#096dd9';
            } else {
                btnExec.innerHTML = '<i class="fa-solid fa-check"></i> Proses Pindah Klasifikasi';
                btnExec.style.background = '#722ed1';
                btnExec.style.borderColor = '#722ed1';
            }
        }

        function renderPindahSelectedAlert() {
            const items = getSelectedMatItems();
            const el = document.getElementById('pindahSelectedAlert');
            if (!el) return;
            if (items.length > 0) {
                const targetKlasSel = document.getElementById('pindahSelectedTargetKlas');
                if (targetKlasSel) {
                    // Cek jika ada indikasi MOLD dari uraian/kode, arahkan default target ke Mold
                    const hasMoldInName = items.some(it => /mold|outsole|sole|bottom|os\s|\#\d+t/i.test(it.uraian || '') || /fm\d+/i.test(it.kode || ''));
                    if (hasMoldInName) {
                        const optMold = Array.from(targetKlasSel.options).find(o => /^mold$/i.test(o.value.trim()));
                        if (optMold) targetKlasSel.value = optMold.value;
                    }
                }

                let rowsHtml = items.slice(0, 10).map((it, idx) => `
                    <tr style="border-bottom:1px solid var(--border-color);">
                        <td style="padding:4px 6px; text-align:center; color:var(--text-muted);">${idx + 1}</td>
                        <td style="padding:4px 6px; text-align:center;"><span class="plant-chip ${it.cmp_id ? it.cmp_id.toLowerCase().replace('-', '') : ''}">${escapeHtml(it.cmp_id || 'ALL PLANT')}</span></td>
                        <td style="padding:4px 6px; font-family:monospace; font-weight:700; color:var(--primary);">${escapeHtml(it.kode)}</td>
                        <td style="padding:4px 6px; max-width:230px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="${escapeHtml(it.uraian)}">${escapeHtml(it.uraian || '-')}</td>
                        <td style="padding:4px 6px; text-align:center;">${getKlasBadgeHtml(it.klas || 'Wastes')}</td>
                    </tr>
                `).join('');

                const moreCount = items.length - 10;
                const moreText = moreCount > 0 ? `<div style="text-align:center; padding:4px; font-size:10.5px; color:var(--text-muted); background:var(--bg-base); font-style:italic;">...dan ${moreCount} item barang lainnya</div>` : '';

                el.innerHTML = `
                    <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:6px; gap:8px; flex-wrap:wrap;">
                        <strong style="color:#722ed1; font-size:12px;"><i class="fa-solid fa-layer-group"></i> ${items.length} Item Barang Terpilih untuk Dipindahkan <span style="font-size:10.5px; font-weight:600; color:#08979c;">(Sinkron Semua Plant)</span>:</strong>
                        <span class="ant-badge" style="background:#722ed1; color:#fff; font-weight:700;">${items.length} Barang</span>
                    </div>
                    <div style="max-height:180px; overflow-y:auto; border:1px solid var(--border-color); border-radius:4px; background:var(--bg-card);">
                        <table style="width:100%; border-collapse:collapse; font-size:11px;">
                            <thead>
                                <tr style="background:var(--bg-base); border-bottom:1px solid var(--border-color); color:var(--text-muted); font-size:10px; font-weight:700;">
                                    <th style="padding:4px 6px; text-align:center; width:30px;">#</th>
                                    <th style="padding:4px 6px; text-align:center; width:65px;">Plant</th>
                                    <th style="padding:4px 6px; text-align:left;">Kode Barang</th>
                                    <th style="padding:4px 6px; text-align:left;">Uraian</th>
                                    <th style="padding:4px 6px; text-align:center; width:95px;">Klas Asal</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${rowsHtml}
                            </tbody>
                        </table>
                        ${moreText}
                    </div>
                `;
            } else {
                el.innerHTML = `<div style="color:#d46b08;"><strong><i class="fa-solid fa-triangle-exclamation"></i> Belum ada item yang dicentang di tabel.</strong></div>` +
                               `<div style="margin-top:2px; font-size:10.5px; color:var(--text-muted);">Silakan centang item pada tabel utama atau gunakan tab <b>Pindah Massal Kategori</b> di atas.</div>`;
            }
        }

        async function loadKlasSummaryForBulk() {
            const sel = document.getElementById('pindahBulkSourceKlas');
            if (!sel) return;
            sel.innerHTML = '<option value="">-- Memuat data... --</option>';
            try {
                const res = await fetch('material.php?action=get_klas_summary');
                const json = await res.json();
                if (json.status === 'OK' && Array.isArray(json.data) && json.data.length > 0) {
                    sel.innerHTML = json.data.map(k => `
                        <option value="${escapeHtml(k.klas_name)}">${escapeHtml(k.klas_name)} (${Number(k.cnt).toLocaleString('id-ID')} item)</option>
                    `).join('');
                } else {
                    sel.innerHTML = '<option value="">(Tidak ada data material)</option>';
                }
            } catch (e) {
                sel.innerHTML = '<option value="">(Gagal memuat kategori)</option>';
            }
        }

        async function executePindahKlas() {
            if (currentPindahTab === 'sync') {
                closePindahKlasModal();
                await syncAllKlasTo1ab2();
                return;
            }

            if (currentPindahTab === 'selected') {
                const items = getSelectedMatItems();
                if (items.length === 0) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Tidak Ada Item Terpilih',
                        text: 'Silakan centang setidaknya satu item barang pada tabel utama terlebih dahulu.'
                    });
                    return;
                }
                const targetKlas = document.getElementById('pindahSelectedTargetKlas').value;
                const sync1ab2 = document.getElementById('pindahSelectedSync1ab2').checked ? '1' : '0';

                const confirm = await Swal.fire({
                    icon: 'question',
                    title: 'Konfirmasi Pindah Klasifikasi',
                    html: `Apakah Anda yakin ingin memindahkan <b>${items.length} item</b> barang terpilih ke klasifikasi <b>${escapeHtml(targetKlas)}</b>?<br><small style="color:#08979c;">✓ Berlaku sinkron untuk seluruh Plant dengan Kode Barang yang sama.</small>` +
                          (sync1ab2 === '1' ? `<br><small style="color:#52c41a;">✓ Transaksi di IT Inventory${isAdmin ? ' (bc_1ab2)' : ''} akan otomatis disinkronkan.</small>` : ''),
                    showCancelButton: true,
                    confirmButtonText: 'Ya, Pindahkan',
                    cancelButtonText: 'Batal',
                    confirmButtonColor: '#722ed1'
                });
                if (!confirm.isConfirmed) return;

                Swal.fire({
                    title: 'Memproses...',
                    text: 'Memindahkan klasifikasi dan menyinkronkan data...',
                    allowOutsideClick: false,
                    didOpen: () => Swal.showLoading()
                });

                const fd = new FormData();
                fd.append('action', 'move_klas');
                fd.append('mode', 'selected');
                fd.append('target_klas', targetKlas);
                fd.append('sync_1ab2', sync1ab2);
                fd.append('items', JSON.stringify(items));

                try {
                    const res = await fetch('material.php', { method: 'POST', body: fd });
                    const json = await res.json();
                    if (json.status === 'OK') {
                        Swal.fire({
                            icon: 'success',
                            title: 'Pindah Klasifikasi Berhasil',
                            text: json.message
                        });
                        closePindahKlasModal();
                        loadData();
                    } else {
                        Swal.fire({ icon: 'error', title: 'Gagal', text: json.message });
                    }
                } catch (err) {
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Koneksi gagal: ' + err.message });
                }
            } else if (currentPindahTab === 'bulk') {
                const sourceKlas = document.getElementById('pindahBulkSourceKlas').value;
                const targetKlas = document.getElementById('pindahBulkTargetKlas').value;
                const sync1ab2 = document.getElementById('pindahBulkSync1ab2').checked ? '1' : '0';

                if (!sourceKlas) {
                    Swal.fire({ icon: 'warning', title: 'Pilih Klasifikasi Asal', text: 'Silakan pilih klasifikasi asal yang ingin dipindahkan.' });
                    return;
                }
                if (sourceKlas === targetKlas) {
                    Swal.fire({ icon: 'warning', title: 'Klasifikasi Sama', text: 'Klasifikasi asal dan tujuan tidak boleh sama.' });
                    return;
                }

                const confirm = await Swal.fire({
                    icon: 'warning',
                    title: 'Pindah Massal Seluruh Kategori?',
                    html: `Apakah Anda yakin ingin memindahkan <b>SEMUA barang</b> dari:<br><br>` +
                          `<span style="color:#d46b08; font-weight:700;">${escapeHtml(sourceKlas)}</span> &rarr; <span style="color:#52c41a; font-weight:700;">${escapeHtml(targetKlas)}</span>?` +
                          (sync1ab2 === '1' ? `<br><br><small style="color:#52c41a;">✓ Seluruh transaksi di IT Inventory${isAdmin ? ' (bc_1ab2)' : ''} akan otomatis disinkronkan.</small>` : ''),
                    showCancelButton: true,
                    confirmButtonText: 'Ya, Jalankan Pindah Massal',
                    cancelButtonText: 'Batal',
                    confirmButtonColor: '#722ed1'
                });
                if (!confirm.isConfirmed) return;

                Swal.fire({
                    title: 'Memproses Massal...',
                    text: 'Memindahkan seluruh kategori dan menyinkronkan data...',
                    allowOutsideClick: false,
                    didOpen: () => Swal.showLoading()
                });

                const fd = new FormData();
                fd.append('action', 'move_klas');
                fd.append('mode', 'bulk');
                fd.append('source_klas', sourceKlas);
                fd.append('target_klas', targetKlas);
                fd.append('sync_1ab2', sync1ab2);

                try {
                    const res = await fetch('material.php', { method: 'POST', body: fd });
                    const json = await res.json();
                    if (json.status === 'OK') {
                        Swal.fire({
                            icon: 'success',
                            title: 'Pindah Massal Berhasil',
                            text: json.message
                        });
                        closePindahKlasModal();
                        loadData();
                    } else {
                        Swal.fire({ icon: 'error', title: 'Gagal', text: json.message });
                    }
                } catch (err) {
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Koneksi gagal: ' + err.message });
                }
            }
        }

        async function syncAllKlasTo1ab2() {
            const confirm = await Swal.fire({
                icon: 'question',
                title: 'Sinkronkan Klasifikasi ke IT Inventory?',
                html: `Sistem akan menyamakan seluruh kolom <b>Klasifikasi (KLAS)</b> pada transaksi IT Inventory${isAdmin ? ' (bc_1ab2)' : ''} agar sesuai dengan <b>Master Data Barang</b>${isAdmin ? ' (bc_material)' : ''}.<br><br>Lanjutkan proses sinkronisasi?`,
                showCancelButton: true,
                confirmButtonText: 'Ya, Sinkronkan Sekarang',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#096dd9'
            });
            if (!confirm.isConfirmed) return;

            Swal.fire({
                title: 'Menyinkronkan...',
                text: 'Memperbarui data IT Inventory...',
                allowOutsideClick: false,
                didOpen: () => Swal.showLoading()
            });

            const fd = new FormData();
            fd.append('action', 'sync_all_klas_to_1ab2');

            try {
                const res = await fetch('material.php', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.status === 'OK') {
                    Swal.fire({
                        icon: 'success',
                        title: 'Sinkronisasi Selesai',
                        text: json.message
                    });
                    loadData();
                } else {
                    Swal.fire({ icon: 'error', title: 'Gagal', text: json.message });
                }
            } catch (err) {
                Swal.fire({ icon: 'error', title: 'Error', text: 'Koneksi gagal: ' + err.message });
            }
        }

        function autoClassifyMaterials() {
            Swal.fire({
                title: 'Auto-Klasifikasi Cerdas?',
                html: `Sistem akan menganalisis riwayat transaksi dokumen pabean untuk seluruh barang perusahaan ini:<br>
                       <ul style="text-align:left; font-size:11px; margin-top:8px; line-height:1.6;">
                           <li><b style="color:#1890ff;">Pengeluaran (BC 2.5, 4.1, 6.1.3, 3.0, 2.7 Out)</b> &rarr; <code>Finished Goods</code></li>
                           <li><b style="color:#52c41a;">Pemasukan (BC 2.0, 2.3, 4.0, 6.1.1, 1.6, 2.7 In)</b> &rarr; <code>Raw Materials</code></li>
                           <li><b style="color:#fa8c16;">Scrap / Sisa Olahan</b> &rarr; <code>Wastes</code></li>
                       </ul>
                       Hasil klasifikasi akan otomatis disimpan ke Master Barang, dicatat ke Log, dan disinkronkan ke mutasi IT Inventory.`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: '<i class="fa-solid fa-wand-magic-sparkles"></i> Jalankan Auto-Klasifikasi',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#1890ff'
            }).then(async res => {
                if (!res.isConfirmed) return;
                Swal.fire({
                    title: 'Menganalisis & Mengklasifikasikan...',
                    html: 'Mohon tunggu sebentar, sistem sedang memindai dokumen pabean...',
                    allowOutsideClick: false,
                    didOpen: () => Swal.showLoading()
                });
                try {
                    const fd = new FormData();
                    fd.append('action', 'auto_classify');
                    const resp = await fetch('material.php', { method: 'POST', body: fd });
                    const json = await resp.json();
                    if (json.status === 'OK') {
                        Swal.fire({
                            icon: 'success',
                            title: 'Auto-Klasifikasi Selesai!',
                            html: json.message
                        });
                        loadData();
                    } else {
                        Swal.fire({ icon: 'error', title: 'Gagal', text: json.message });
                    }
                } catch (err) {
                    Swal.fire({ icon: 'error', title: 'Terjadi Kesalahan', text: err.message });
                }
            });
        }

        function openResetMaterialsModal() {
            Swal.fire({
                title: 'Kosongkan Master Barang?',
                html: `Tindakan ini akan <b>MENGHAPUS SEMUA DATA MASTER BARANG</b> untuk perusahaan aktif ini agar bisa di-import ulang secara bersih.<br><br>
                       <span style="color:#ff4d4f; font-weight:600; font-size:11px;">âš ï¸ Cadangan data akan otomatis dibuat oleh sistem sebelum penghapusan.</span><br><br>
                       Ketik <b>HAPUS SEMUA</b> di bawah ini untuk konfirmasi:`,
                input: 'text',
                inputPlaceholder: 'Ketik HAPUS SEMUA',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: '<i class="fa-solid fa-trash-can"></i> Ya, Kosongkan Master Barang',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#ff4d4f'
            }).then(async res => {
                if (!res.isConfirmed) return;
                if ((res.value || '').trim().toUpperCase() !== 'HAPUS SEMUA') {
                    Swal.fire({ icon: 'error', title: 'Batal', text: 'Konfirmasi tidak sesuai. Penghapusan dibatalkan.' });
                    return;
                }

                Swal.fire({
                    title: 'Mengosongkan Data...',
                    text: 'Membuat cadangan aman & menghapus data barang...',
                    allowOutsideClick: false,
                    didOpen: () => Swal.showLoading()
                });

                const fd = new FormData();
                fd.append('action', 'clear_company_materials');
                fd.append('confirm_text', 'HAPUS SEMUA');

                try {
                    const resp = await fetch('material.php', { method: 'POST', body: fd });
                    const json = await resp.json();
                    if (json.status === 'OK') {
                        Swal.fire({ icon: 'success', title: 'Master Barang Berhasil Dikosongkan!', html: json.message });
                        loadData();
                    } else {
                        Swal.fire({ icon: 'error', title: 'Gagal', text: json.message });
                    }
                } catch (err) {
                    Swal.fire({ icon: 'error', title: 'Terjadi Kesalahan', text: err.message });
                }
            });
        }

        // ==================== AUTO-KLASIFIKASI HS CODE & SATUAN + LOG ====================
        const AUTO_HS_VALID_KLAS = <?= json_encode(array_values(array_map(fn($k) => $k['tipe'], $klasList))) ?>;
        let autoHsCandidates = [];
        let autoHsFiltered = [];
        let autoHsCheckedKeys = new Set();
        let autoHsTransitionFilter = 'ALL';
        let klasAuditRows = [];

        function getAutoHsKey(item) {
            return `${item.cmp_id || ''}||${item.KODE_BARANG || ''}`;
        }

        function openAutoKlasHsModal() {
            const modal = document.getElementById('modalAutoKlasHs');
            const plantSel = document.getElementById('autoHsPlant');
            const mainPlant = document.getElementById('filterPlant')?.value || 'ALL';
            if (plantSel && mainPlant) plantSel.value = mainPlant;
            document.getElementById('autoHsSearch').value = '';
            document.getElementById('autoHsConfFilter').value = 'ALL';
            autoHsTransitionFilter = 'ALL';
            modal.style.display = 'flex';
            loadAutoKlasHsPreview();
        }

        async function loadAutoKlasHsPreview() {
            const plant = document.getElementById('autoHsPlant')?.value || 'ALL';
            const tbody = document.getElementById('autoHsTbody');
            tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:24px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memindai HS Code, Satuan &amp; Deskripsi...</td></tr>';

            try {
                const resp = await fetch(`material.php?action=auto_classify_hs_preview&plant=${encodeURIComponent(plant)}`);
                const json = await resp.json();
                if (json.status !== 'OK') {
                    tbody.innerHTML = `<tr><td colspan="9" style="text-align:center; color:#ff4d4f; padding:20px;">${escapeHtml(json.message || 'Gagal memindai')}</td></tr>`;
                    return;
                }

                autoHsCandidates = json.candidates || [];
                autoHsCheckedKeys = new Set();
                autoHsCandidates.forEach(item => {
                    if (item.confidence === 'HIGH') autoHsCheckedKeys.add(getAutoHsKey(item));
                });

                const stats = json.stats || {};
                document.getElementById('autoHsStatScanned').textContent = (stats.total_scanned || 0).toLocaleString('id-ID');
                document.getElementById('autoHsStatFound').textContent   = (stats.total_candidates || 0).toLocaleString('id-ID');
                document.getElementById('autoHsStatHigh').textContent    = (stats.high_conf || 0).toLocaleString('id-ID');
                document.getElementById('autoHsStatMed').textContent     = (stats.medium_conf || 0).toLocaleString('id-ID');

                const chipBox = document.getElementById('autoHsTransitionChips');
                const entries = Object.entries(json.transitions || {});
                let chipsHtml = `<button type="button" data-tr="ALL" class="ant-btn ant-btn-sm ${autoHsTransitionFilter === 'ALL' ? 'ant-btn-primary' : ''}" onclick="setAutoHsTransitionFilter(this.dataset.tr)" style="font-size:10px; height:22px; padding:0 8px;">Semua (${autoHsCandidates.length})</button>`;
                entries.slice(0, 10).forEach(([tr, cnt]) => {
                    const activeCls = autoHsTransitionFilter === tr ? 'ant-btn-primary' : '';
                    chipsHtml += `<button type="button" data-tr="${escapeHtml(tr)}" class="ant-btn ant-btn-sm ${activeCls}" onclick="setAutoHsTransitionFilter(this.dataset.tr)" style="font-size:10px; height:22px; padding:0 8px;">${escapeHtml(tr)} (${cnt})</button>`;
                });
                chipBox.innerHTML = chipsHtml;

                filterAutoKlasHsTable();
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="9" style="text-align:center; color:#ff4d4f; padding:20px;">Error: ${escapeHtml(err.message)}</td></tr>`;
            }
        }

        function setAutoHsTransitionFilter(tr) {
            autoHsTransitionFilter = tr;
            document.querySelectorAll('#autoHsTransitionChips button').forEach(btn => {
                btn.classList.toggle('ant-btn-primary', btn.dataset.tr === tr);
            });
            filterAutoKlasHsTable();
        }

        function filterAutoKlasHsTable() {
            const q = (document.getElementById('autoHsSearch')?.value || '').trim().toLowerCase();
            const confF = document.getElementById('autoHsConfFilter')?.value || 'ALL';

            autoHsFiltered = autoHsCandidates.filter(item => {
                const trKey = `${item.old_klas} -> ${item.new_klas}`;
                if (autoHsTransitionFilter !== 'ALL' && trKey !== autoHsTransitionFilter) return false;
                if (confF !== 'ALL' && item.confidence !== confF) return false;
                if (q) {
                    const hay = `${item.cmp_id} ${item.KODE_BARANG} ${item.URAIAN} ${item.POS_TARIF} ${item.KODE_SATUAN} ${item.old_klas} ${item.new_klas} ${item.reason}`.toLowerCase();
                    if (!hay.includes(q)) return false;
                }
                return true;
            });

            renderAutoKlasHsTable();
        }

        function renderAutoKlasHsTable() {
            const tbody = document.getElementById('autoHsTbody');
            if (!autoHsFiltered.length) {
                tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:24px; color:var(--text-muted);"><i class="fa-solid fa-circle-check" style="color:#52c41a;"></i> Tidak ada item bermasalah pada filter ini.</td></tr>';
                updateAutoHsSelectedUI();
                return;
            }

            const html = autoHsFiltered.map(item => {
                const key = getAutoHsKey(item);
                const checked = autoHsCheckedKeys.has(key) ? 'checked' : '';
                const confBadge = item.confidence === 'HIGH'
                    ? '<span style="background:#f6ffed; color:#389e0d; border:1px solid #b7eb8f; padding:1px 5px; border-radius:3px; font-size:9px; font-weight:700;">HIGH</span>'
                    : '<span style="background:#fff7e6; color:#d46b08; border:1px solid #ffd591; padding:1px 5px; border-radius:3px; font-size:9px; font-weight:700;">REVIEW</span>';
                const optsHtml = AUTO_HS_VALID_KLAS.map(k => `<option value="${escapeHtml(k)}" ${k === item.new_klas ? 'selected' : ''}>${escapeHtml(k)}</option>`).join('');
                return `
                    <tr>
                        <td style="text-align:center;"><input type="checkbox" class="auto-hs-chk" data-key="${escapeHtml(key)}" ${checked} onchange="toggleAutoHsRow(this)"></td>
                        <td style="text-align:center; font-weight:700;">${escapeHtml(item.cmp_id)}</td>
                        <td style="font-family:monospace; font-weight:600;">${escapeHtml(item.KODE_BARANG)}</td>
                        <td style="max-width:250px;" title="${escapeHtml(item.URAIAN)}">${escapeHtml(item.URAIAN)}</td>
                        <td style="font-family:monospace; text-align:center;">${escapeHtml(item.POS_TARIF || '-')}</td>
                        <td style="text-align:center; font-weight:700;">${escapeHtml(item.KODE_SATUAN || '-')}</td>
                        <td><span style="background:rgba(255,77,79,0.1); color:#cf1322; padding:1px 6px; border-radius:3px; font-size:10px; font-weight:600;">${escapeHtml(item.old_klas)}</span></td>
                        <td>
                            <select class="form-control" style="height:22px; font-size:10.5px; font-weight:700; color:#1890ff; padding:1px 4px;" data-key="${escapeHtml(key)}" onchange="changeAutoHsTargetKlas(this)">
                                ${optsHtml}
                            </select>
                        </td>
                        <td style="font-size:10px;">${confBadge} ${escapeHtml(item.reason)}${item.tx_1ab2 > 0 ? ` <span style="color:#722ed1; font-weight:600;">(${item.tx_1ab2} mutasi)</span>` : ''}</td>
                    </tr>
                `;
            }).join('');

            tbody.innerHTML = html;
            updateAutoHsSelectedUI();
        }

        function toggleAutoHsRow(el) {
            const key = el.dataset.key;
            if (el.checked) autoHsCheckedKeys.add(key);
            else autoHsCheckedKeys.delete(key);
            updateAutoHsSelectedUI();
        }

        function toggleSelectAllAutoHs(checked) {
            autoHsFiltered.forEach(item => {
                const key = getAutoHsKey(item);
                if (checked) autoHsCheckedKeys.add(key);
                else autoHsCheckedKeys.delete(key);
            });
            renderAutoKlasHsTable();
        }

        function selectAutoHsByConfidence(mode) {
            autoHsCheckedKeys = new Set();
            if (mode !== 'NONE') {
                autoHsCandidates.forEach(item => {
                    if (mode === 'ALL' || item.confidence === mode) autoHsCheckedKeys.add(getAutoHsKey(item));
                });
            }
            renderAutoKlasHsTable();
        }

        function changeAutoHsTargetKlas(sel) {
            const key = sel.dataset.key;
            const found = autoHsCandidates.find(x => getAutoHsKey(x) === key);
            if (found) found.new_klas = sel.value;
        }

        function updateAutoHsSelectedUI() {
            const cntEl = document.getElementById('autoHsBtnCount');
            if (cntEl) cntEl.textContent = autoHsCheckedKeys.size;
            const allChk = document.getElementById('autoHsChkAll');
            if (allChk) {
                allChk.checked = autoHsFiltered.length > 0 && autoHsFiltered.every(it => autoHsCheckedKeys.has(getAutoHsKey(it)));
            }
        }

        async function executeAutoKlasHsApply() {
            const selectedItems = autoHsCandidates.filter(it => autoHsCheckedKeys.has(getAutoHsKey(it)));
            if (!selectedItems.length) {
                Swal.fire({ icon: 'warning', title: 'Belum Ada Item Dipilih', text: 'Centang minimal satu barang yang ingin diperbaiki KLAS-nya.' });
                return;
            }

            const syncTx = document.getElementById('autoHsSyncTx')?.checked ? '1' : '0';
            const conf = await Swal.fire({
                icon: 'question',
                title: `Perbaiki ${selectedItems.length} Item KLAS?`,
                html: `Semua perubahan akan:<br>
                       1. Memperbarui Master Barang &amp; menyimpan <b>Old_Klas</b><br>
                       2. Menyinkronkan mutasi IT Inventory &amp; dokumen terkait (${syncTx === '1' ? '<b>Aktif</b>' : 'Nonaktif'})<br>
                       3. Mencatat seluruh riwayat ke tabel Audit Log (<code>bc_klas_log</code>)`,
                showCancelButton: true,
                confirmButtonText: '<i class="fa-solid fa-check"></i> Jalankan & Catat Log',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#13c2c2'
            });
            if (!conf.isConfirmed) return;

            Swal.fire({
                title: 'Memperbaiki KLAS & Mencatat Log...',
                text: `Sedang memproses ${selectedItems.length} item barang...`,
                allowOutsideClick: false,
                didOpen: () => Swal.showLoading()
            });

            try {
                const payload = selectedItems.map(it => ({
                    cmp_id: it.cmp_id,
                    kode_barang: it.KODE_BARANG,
                    new_klas: it.new_klas,
                    reason: it.reason
                }));
                const fd = new FormData();
                fd.append('action', 'auto_classify_hs_apply');
                fd.append('sync_tx', syncTx);
                fd.append('items', JSON.stringify(payload));

                const resp = await fetch('material.php', { method: 'POST', body: fd });
                const json = await resp.json();
                if (json.status === 'OK') {
                    await Swal.fire({ icon: 'success', title: 'Berhasil Diperbaiki!', html: json.message });
                    loadAutoKlasHsPreview();
                    loadData();
                } else {
                    Swal.fire({ icon: 'error', title: 'Gagal', text: json.message });
                }
            } catch (err) {
                Swal.fire({ icon: 'error', title: 'Error', text: err.message });
            }
        }

        function openKlasAuditLogModal() {
            const modal = document.getElementById('modalKlasAuditLog');
            const plantSel = document.getElementById('klasLogPlant');
            const mainPlant = document.getElementById('filterPlant')?.value || 'ALL';
            if (plantSel && mainPlant) plantSel.value = mainPlant;
            modal.style.display = 'flex';
            loadKlasAuditLog();
        }

        async function loadKlasAuditLog() {
            const plant  = document.getElementById('klasLogPlant')?.value || 'ALL';
            const search = document.getElementById('klasLogSearch')?.value || '';
            const tbody  = document.getElementById('klasLogTbody');
            tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:24px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memuat riwayat perubahan KLAS...</td></tr>';

            try {
                const resp = await fetch(`material.php?action=get_klas_log&plant=${encodeURIComponent(plant)}&search=${encodeURIComponent(search)}&limit=500`);
                const json = await resp.json();
                if (json.status !== 'OK') {
                    tbody.innerHTML = `<tr><td colspan="9" style="text-align:center; color:#ff4d4f; padding:20px;">${escapeHtml(json.message || 'Gagal memuat log')}</td></tr>`;
                    return;
                }

                klasAuditRows = json.data || [];
                document.getElementById('klasLogTotalBadge').textContent = `Total: ${(json.total || 0).toLocaleString('id-ID')} Log`;

                if (!klasAuditRows.length) {
                    tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:24px; color:var(--text-muted);">Belum ada riwayat perubahan KLAS.</td></tr>';
                    return;
                }

                tbody.innerHTML = klasAuditRows.map(r => `
                    <tr>
                        <td style="white-space:nowrap; font-size:10px; font-family:monospace;">${escapeHtml(r.created_at || '')}</td>
                        <td style="text-align:center; font-weight:700;">${escapeHtml(r.cmp_id || '')}</td>
                        <td style="font-family:monospace; font-weight:600;">${escapeHtml(r.kode_barang || '')}</td>
                        <td style="max-width:200px;" title="${escapeHtml(r.uraian || '')}">${escapeHtml(r.uraian || '')}</td>
                        <td><span style="background:rgba(255,77,79,0.1); color:#cf1322; padding:1px 5px; border-radius:3px; font-size:10px;">${escapeHtml(r.klas_lama || '-')}</span></td>
                        <td><span style="background:rgba(82,196,26,0.12); color:#389e0d; padding:1px 5px; border-radius:3px; font-size:10px; font-weight:700;">${escapeHtml(r.klas_baru || '')}</span></td>
                        <td style="font-size:10px;">${escapeHtml(r.reason || r.scope || '-')}</td>
                        <td style="font-size:10px; text-align:center;"><b>${Number(r.total_affected_rows || 0).toLocaleString('id-ID')}</b><div style="font-size:8.5px; color:var(--text-muted);">${escapeHtml(r.affected_tables || '')}</div></td>
                        <td style="font-size:10px;"><b>${escapeHtml(r.changed_by || '')}</b><div style="font-size:8.5px; color:var(--text-muted);">${escapeHtml(r.scope || '')}</div></td>
                    </tr>
                `).join('');
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="9" style="text-align:center; color:#ff4d4f; padding:20px;">Error: ${escapeHtml(err.message)}</td></tr>`;
            }
        }

        function exportKlasAuditLogExcel() {
            if (!klasAuditRows.length) {
                Swal.fire({ icon: 'info', title: 'Kosong', text: 'Tidak ada data log untuk di-export.' });
                return;
            }
            const data = klasAuditRows.map((r, i) => ({
                'No': i + 1,
                'Waktu': r.created_at,
                'Plant': r.cmp_id,
                'Kode Barang': r.kode_barang,
                'Uraian': r.uraian,
                'KLAS Lama': r.klas_lama,
                'KLAS Baru': r.klas_baru,
                'Alasan HS / Satuan': r.reason || '',
                'Scope': r.scope,
                'Total Baris Terdampak': Number(r.total_affected_rows || 0),
                'Tabel Terdampak': r.affected_tables || '',
                'Diubah Oleh': r.changed_by,
                'IP Address': r.user_ip || ''
            }));
            const ws = XLSX.utils.json_to_sheet(data);
            const wb = XLSX.utils.book_new();
            XLSX.utils.book_append_sheet(wb, ws, 'Log Perubahan KLAS');
            const dt = new Date().toISOString().slice(0, 10);
            XLSX.writeFile(wb, `Log_Perubahan_KLAS_${dt}.xlsx`);
        }

        async function runAutoBalanceStockTool() {
            const curPlant = document.getElementById('filterPlant')?.value || 'ALL';
            Swal.fire({
                title: 'Memindai Ledger Stok...',
                html: 'Sedang simulasi pengecekan stok per tanggal dari tahun awal hingga hari ini (<code>bc_so0</code>, <code>bc_1ab2</code>, <code>bc_issue</code>, <code>bc_so</code>)...',
                allowOutsideClick: false,
                didOpen: () => Swal.showLoading()
            });

            try {
                const fdPrev = new FormData();
                fdPrev.append('action', 'auto_balance_stock');
                fdPrev.append('dry_run', '1');
                fdPrev.append('plant', curPlant);

                const resPrev = await fetch('material.php', { method: 'POST', body: fdPrev });
                const jPrev = await resPrev.json();
                if (jPrev.status !== 'OK') {
                    Swal.fire({ icon: 'error', title: 'Gagal Simulasi', text: jPrev.message || 'Unknown error' });
                    return;
                }

                const rep = jPrev.report || {};
                let rowsHtml = '';
                let totalBalIn = 0;
                let totalSo0Fix = 0;
                for (const [p, info] of Object.entries(rep)) {
                    totalBalIn += Number(info.bal_in_items || 0);
                    totalSo0Fix += Number(info.so0_fixed || 0);
                    rowsHtml += `<tr>
                        <td style="padding:4px 8px; border:1px solid #d9d9d9;"><b>${escapeHtml(p)}</b> (${escapeHtml(info.years)})</td>
                        <td style="padding:4px 8px; border:1px solid #d9d9d9; text-align:right;">${Number(info.so0_neg_found || 0).toLocaleString('id-ID')} / ${Number(info.so0_fixed || 0).toLocaleString('id-ID')}</td>
                        <td style="padding:4px 8px; border:1px solid #d9d9d9; text-align:right;">${Number(info.bal_in_items || 0).toLocaleString('id-ID')}</td>
                        <td style="padding:4px 8px; border:1px solid #d9d9d9; text-align:right;">+${Number(info.so_in_items || 0)} / -${Number(info.so_out_items || 0)}</td>
                    </tr>`;
                }

                const conf = await Swal.fire({
                    icon: 'question',
                    title: 'Auto-Balance Stok Anti-Minus & SO',
                    width: '680px',
                    html: `
                        <div style="text-align:left; font-size:11px; margin-bottom:8px;">
                            Sistem akan memastikan <b>0 stok minus per tanggal</b> dari awal periode hingga hari ini, menjaga <code>bc_so0 &ge; 0</code>, dan menyamakan saldo saat tanggal <code>bc_so</code>. <b>Tabel <code>bc_1ab2</code> TIDAK DIUBAH.</b>
                        </div>
                        <table style="width:100%; border-collapse:collapse; font-size:11px; text-align:left;">
                            <thead>
                                <tr style="background:#f5f5f5;">
                                    <th style="padding:5px 8px; border:1px solid #d9d9d9;">Plant (Tahun)</th>
                                    <th style="padding:5px 8px; border:1px solid #d9d9d9; text-align:right;">bc_so0 Neg/Sync</th>
                                    <th style="padding:5px 8px; border:1px solid #d9d9d9; text-align:right;">Defisit Per Tanggal</th>
                                    <th style="padding:5px 8px; border:1px solid #d9d9d9; text-align:right;">Rekonsiliasi SO</th>
                                </tr>
                            </thead>
                            <tbody>${rowsHtml}</tbody>
                        </table>
                    `,
                    showCancelButton: true,
                    confirmButtonText: '<i class="fa-solid fa-scale-balanced"></i> Jalankan Auto-Balance Sekarang',
                    cancelButtonText: 'Batal',
                    confirmButtonColor: '#52c41a'
                });

                if (!conf.isConfirmed) return;

                Swal.fire({
                    title: 'Menjalankan Auto-Balance...',
                    html: 'Memperbarui <code>bc_so0</code> &amp; menyimpan dokumen penyeimbang ke <code>bc_issue_hdr</code> / <code>bc_issue_dtl</code>...',
                    allowOutsideClick: false,
                    didOpen: () => Swal.showLoading()
                });

                const fdRun = new FormData();
                fdRun.append('action', 'auto_balance_stock');
                fdRun.append('dry_run', '0');
                fdRun.append('plant', curPlant);
                const resRun = await fetch('material.php', { method: 'POST', body: fdRun });
                const jRun = await resRun.json();
                if (jRun.status === 'OK') {
                    await Swal.fire({ icon: 'success', title: 'Auto-Balance Selesai!', html: jRun.message });
                    loadData();
                } else {
                    Swal.fire({ icon: 'error', title: 'Gagal', text: jRun.message });
                }
            } catch (err) {
                Swal.fire({ icon: 'error', title: 'Error', text: err.message });
            }
        }

        // ==================== FIX / MERGE KODE DOBEL (REDESIGNED) ====================
        let mergeMaterialsMaster = [];
        let mergeMaterialsFiltered = [];
        let selectedMergeCodes = new Set();
        let mergeSortCol = 'uraian';
        let mergeSortDir = 'asc';
        let mergeFilterDupOnly = false;
        let mergePreviewTimeout = null;

        async function openMergeKodeModal(presetCodes = null) {
            document.getElementById('modalMergeKode').style.display = 'flex';
            selectedMergeCodes.clear();

            if (Array.isArray(presetCodes) && presetCodes.length > 0) {
                presetCodes.forEach(c => {
                    const tr = String(c).trim();
                    if (tr) selectedMergeCodes.add(tr);
                });
            } else {
                const selected = getSelectedMatCodes();
                if (selected.length > 0) {
                    selected.forEach(c => {
                        const tr = String(c).trim();
                        if (tr) selectedMergeCodes.add(tr);
                    });
                }
            }

            await loadMergeMaterials();
        }

        function quickMergeSingleKode(kodeBarang) {
            openMergeKodeModal([kodeBarang]);
        }

        async function loadMergeMaterials() {
            const tb = document.getElementById('mergeMaterialsTableBody');
            tb.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:20px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memuat data barang...</td></tr>';

            try {
                const res = await fetch('material.php?action=get_merge_materials');
                const json = await res.json();
                if (json.status === 'OK') {
                    mergeMaterialsMaster = json.data || [];
                    document.getElementById('mergeTotalCount').innerText = mergeMaterialsMaster.length.toLocaleString('id-ID');
                    const dupCount = mergeMaterialsMaster.filter(it => it.has_dup_name).length;
                    document.getElementById('mergeDupCount').innerText = dupCount.toLocaleString('id-ID');

                    filterMergeMaterialsTable();
                } else {
                    tb.innerHTML = `<tr><td colspan="9" style="text-align:center; color:red; padding:20px;">Gagal memuat: ${json.message}</td></tr>`;
                }
            } catch (err) {
                tb.innerHTML = `<tr><td colspan="9" style="text-align:center; color:red; padding:20px;">Error: ${err.message}</td></tr>`;
            }
        }

        function filterMergeMaterialsTable() {
            const q = (document.getElementById('mergeSearchInput').value || '').toLowerCase().trim();
            mergeMaterialsFiltered = mergeMaterialsMaster.filter(it => {
                if (mergeFilterDupOnly && !it.has_dup_name) {
                    return false;
                }
                if (q) {
                    const kode = (it.kode_barang || '').toLowerCase();
                    const uraian = (it.uraian || '').toLowerCase();
                    const hs = (it.pos_tarif || '').toLowerCase();
                    const sat = (it.kode_satuan || '').toLowerCase();
                    if (!kode.includes(q) && !uraian.includes(q) && !hs.includes(q) && !sat.includes(q)) {
                        return false;
                    }
                }
                return true;
            });

            sortMergeArray(mergeMaterialsFiltered, mergeSortCol, mergeSortDir);
            renderMergeMaterialsTable();
        }

        function toggleMergeDupOnly() {
            mergeFilterDupOnly = !mergeFilterDupOnly;
            const btn = document.getElementById('btnMergeFilterDupOnly');
            if (mergeFilterDupOnly) {
                btn.style.background = '#c41d7f';
                btn.style.color = '#fff';
                btn.style.borderColor = '#c41d7f';
            } else {
                btn.style.background = '#fff0f6';
                btn.style.color = '#c41d7f';
                btn.style.borderColor = '#ffadd2';
            }
            filterMergeMaterialsTable();
        }

        function clearMergeTableFilters() {
            document.getElementById('mergeSearchInput').value = '';
            mergeFilterDupOnly = false;
            const btn = document.getElementById('btnMergeFilterDupOnly');
            btn.style.background = '#fff0f6';
            btn.style.color = '#c41d7f';
            btn.style.borderColor = '#ffadd2';
            filterMergeMaterialsTable();
        }

        function sortMergeMaterials(col) {
            if (mergeSortCol === col) {
                mergeSortDir = (mergeSortDir === 'asc') ? 'desc' : 'asc';
            } else {
                mergeSortCol = col;
                mergeSortDir = 'asc';
            }

            ['kode_barang', 'uraian', 'pos_tarif', 'kode_satuan', 'jml_transaksi'].forEach(c => {
                const el = document.getElementById(`sortIcon_${c}`);
                if (el) {
                    if (c === mergeSortCol) {
                        el.className = `fa-solid fa-sort-${mergeSortDir === 'asc' ? 'up' : 'down'}`;
                        el.style.color = '#c41d7f';
                    } else {
                        el.className = 'fa-solid fa-sort';
                        el.style.color = '';
                    }
                }
            });

            filterMergeMaterialsTable();
        }

        function sortMergeArray(arr, col, dir) {
            arr.sort((a, b) => {
                let valA = a[col] || '';
                let valB = b[col] || '';
                if (col === 'jml_transaksi') {
                    valA = Number(valA) || 0;
                    valB = Number(valB) || 0;
                    return dir === 'asc' ? valA - valB : valB - valA;
                }
                valA = String(valA).toLowerCase();
                valB = String(valB).toLowerCase();
                if (valA < valB) return dir === 'asc' ? -1 : 1;
                if (valA > valB) return dir === 'asc' ? 1 : -1;
                if (col !== 'uraian') {
                    const uA = String(a.uraian || '').toLowerCase();
                    const uB = String(b.uraian || '').toLowerCase();
                    if (uA !== uB) return uA < uB ? -1 : 1;
                }
                const kA = String(a.kode_barang || '').toLowerCase();
                const kB = String(b.kode_barang || '').toLowerCase();
                return kA < kB ? -1 : 1;
            });
        }

        function renderMergeMaterialsTable() {
            const tb = document.getElementById('mergeMaterialsTableBody');
            if (mergeMaterialsFiltered.length === 0) {
                tb.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:20px; color:var(--text-muted);">Tidak ada data barang yang sesuai filter.</td></tr>';
                updateMergeActionUI();
                return;
            }

            let html = '';
            mergeMaterialsFiltered.forEach((it, idx) => {
                const isChecked = selectedMergeCodes.has(it.kode_barang);
                const hasDup = it.has_dup_name;
                const rowBg = isChecked ? 'background:#fff0f6;' : (hasDup ? 'background:#fcfaff;' : '');

                html += `
                    <tr style="${rowBg}">
                        <td style="text-align:center;">
                            <input type="checkbox" ${isChecked ? 'checked' : ''} onchange="toggleMergeRow('${escapeJs(it.kode_barang)}', this.checked)">
                        </td>
                        <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                        <td style="font-family:monospace; font-weight:700; color:#096dd9;">
                            ${escapeHtml(it.kode_barang)}
                        </td>
                        <td>
                            <div style="font-weight:${hasDup ? '600' : 'normal'}; display:flex; align-items:center; gap:6px;">
                                ${escapeHtml(it.uraian)}
                                ${hasDup ? '<span class="badge" style="background:rgba(196,29,127,0.1); color:#c41d7f; font-size:8.5px; padding:0 4px; border-radius:3px;" title="Uraian ini terdaftar pada lebih dari 1 kode barang">Dobel</span>' : ''}
                            </div>
                        </td>
                        <td style="text-align:center; font-family:monospace; color:var(--text-muted);">${escapeHtml(it.pos_tarif)}</td>
                        <td style="text-align:center;">
                            <span class="badge" style="background:var(--bg-base); border:1px solid var(--border-color); font-weight:700; padding:1px 6px;">${escapeHtml(it.kode_satuan)}</span>
                        </td>
                        <td style="color:var(--text-muted); font-size:9px;">${escapeHtml(it.klas)}</td>
                        <td style="text-align:right; font-family:monospace; font-weight:600; color:${it.jml_transaksi > 0 ? '#1890ff' : 'var(--text-muted)'};">
                            ${it.jml_transaksi.toLocaleString('id-ID')}
                        </td>
                        <td style="text-align:center;">
                            <button type="button" class="ant-btn ant-btn-sm" style="font-size:9px; padding:0 6px; height:20px; color:#c41d7f; border-color:#ffadd2;" onclick="quickSelectSameUraian('${escapeJs(it.uraian)}')" title="Centang seluruh barang yang memiliki uraian sama persis">
                                <i class="fa-solid fa-check-double"></i> Pilih se-Nama
                            </button>
                        </td>
                    </tr>
                `;
            });

            tb.innerHTML = html;
            updateMergeActionUI();
        }

        function toggleMergeRow(kode, checked) {
            if (checked) {
                selectedMergeCodes.add(kode);
            } else {
                selectedMergeCodes.delete(kode);
            }
            renderMergeMaterialsTable();
        }

        function toggleSelectAllMergeVisible(checked) {
            mergeMaterialsFiltered.forEach(it => {
                if (checked) {
                    selectedMergeCodes.add(it.kode_barang);
                } else {
                    selectedMergeCodes.delete(it.kode_barang);
                }
            });
            renderMergeMaterialsTable();
        }

        function clearMergeSelection() {
            selectedMergeCodes.clear();
            renderMergeMaterialsTable();
        }

        function quickSelectSameUraian(uraian) {
            const norm = (uraian || '').toLowerCase().trim();
            if (!norm) return;
            let count = 0;
            mergeMaterialsMaster.forEach(it => {
                if ((it.uraian || '').toLowerCase().trim() === norm) {
                    selectedMergeCodes.add(it.kode_barang);
                    count++;
                }
            });
            renderMergeMaterialsTable();
            Swal.fire({
                icon: 'info',
                title: 'Pilih se-Nama',
                text: `${count} barang dengan nama '${uraian}' telah dicentang untuk digabungkan.`,
                timer: 1600,
                showConfirmButton: false
            });
        }

        function checkMergeUnitValidity() {
            const alertBox = document.getElementById('mergeUnitValidationAlert');
            const btn = document.getElementById('btnExecuteMerge');
            const summary = document.getElementById('mergeStatusSummary');

            const selectedList = mergeMaterialsMaster.filter(it => selectedMergeCodes.has(it.kode_barang));
            const count = selectedList.length;

            document.getElementById('mergeSelectedBadge').innerText = `${count} barang dipilih`;

            if (count === 0) {
                alertBox.style.display = 'none';
                btn.disabled = true;
                summary.innerHTML = '<span style="color:var(--text-muted);">Centang minimal 2 barang dengan nama sama untuk digabungkan.</span>';
                updateTargetDropdown([]);
                return false;
            }

            if (count === 1) {
                alertBox.style.display = 'none';
                btn.disabled = true;
                summary.innerHTML = `<span style="color:#fa8c16;"><i class="fa-solid fa-circle-exclamation"></i> Baru 1 barang dipilih ('${selectedList[0].kode_barang}'). Centang minimal 1 barang lagi yang ingin digabungkan ke barang ini.</span>`;
                updateTargetDropdown(selectedList);
                return false;
            }

            // Validasi: Cek perbedaan satuan di antara item yang dicentang
            const units = [...new Set(selectedList.map(it => (it.kode_satuan || '').toUpperCase().trim()))];

            if (units.length > 1) {
                // BEDA SATUAN: BLOKIR DENGAN PESAN TEGAS
                alertBox.style.display = 'block';
                alertBox.style.background = '#fff2f0';
                alertBox.style.border = '1px solid #ffccc7';
                alertBox.style.color = '#cf1322';
                alertBox.innerHTML = `
                    <div style="font-weight:700; margin-bottom:3px;">
                        <i class="fa-solid fa-ban"></i> DILARANG MERGE (BEDA SATUAN):
                    </div>
                    <div>
                        Barang yang Anda centang memiliki satuan berbeda: <b>${units.join(' vs ')}</b>.<br>
                        Berdasarkan regulasi kepabeanan CEISA 4.0 dan IT Inventory, <b>satuan berbeda WAJIB menggunakan kode barang berbeda</b>! Harap batalkan centang pada barang yang berbeda satuan.
                    </div>
                `;
                btn.disabled = true;
                summary.innerHTML = '<span style="color:#cf1322; font-weight:700;"><i class="fa-solid fa-ban"></i> Dilarang merge karena perbedaan satuan.</span>';
                updateTargetDropdown(selectedList);
                return false;
            }

            // SATUAN SAMA: VALID
            const unitName = units[0] || 'PCE';
            alertBox.style.display = 'block';
            alertBox.style.background = '#f6ffed';
            alertBox.style.border = '1px solid #b7eb8f';
            alertBox.style.color = '#389e0d';
            alertBox.innerHTML = `
                <i class="fa-solid fa-circle-check"></i>
                <b>Satuan Selaras: [ ${unitName} ]</b> &bull; ${count} kode barang siap disatukan menjadi 1 kode utama.
            `;

            btn.disabled = false;
            summary.innerHTML = `<span style="color:#389e0d; font-weight:600;"><i class="fa-solid fa-check"></i> Siap merge ${count} kode menjadi 1 kode unik.</span>`;
            updateTargetDropdown(selectedList);
            triggerMergePreview();
            return true;
        }

        function updateTargetDropdown(selectedList) {
            const sel = document.getElementById('mergeTargetSelect');
            const prevVal = sel.value;
            sel.innerHTML = '';

            if (selectedList.length === 0) {
                sel.innerHTML = '<option value="">-- Centang item di tabel atas terlebih dahulu --</option>';
                return;
            }

            selectedList.forEach(it => {
                const opt = document.createElement('option');
                opt.value = it.kode_barang;
                opt.innerText = `${it.kode_barang} (${it.uraian.substring(0, 35)} - ${it.kode_satuan})`;
                if (it.kode_barang === prevVal) {
                    opt.selected = true;
                }
                sel.appendChild(opt);
            });

            if (!sel.value && selectedList.length > 0) {
                sel.value = selectedList[0].kode_barang;
            }
        }

        function updateMergeActionUI() {
            checkMergeUnitValidity();
        }

        function onMergeTargetSelectChanged() {
            document.getElementById('mergeTargetCustom').value = '';
            triggerMergePreview();
        }

        function onMergeTargetCustomChanged() {
            triggerMergePreview();
        }

        function getActiveTargetCode() {
            const custom = document.getElementById('mergeTargetCustom').value.trim();
            if (custom) return custom;
            return document.getElementById('mergeTargetSelect').value.trim();
        }

        function triggerMergePreview() {
            clearTimeout(mergePreviewTimeout);
            mergePreviewTimeout = setTimeout(fetchMergePreview, 350);
        }

        async function fetchMergePreview() {
            const targetCode = getActiveTargetCode();
            const allSelected = Array.from(selectedMergeCodes);
            const oldCodes = allSelected.filter(c => c.toUpperCase() !== targetCode.toUpperCase());
            const impactBox = document.getElementById('mergeImpactBox');

            if (oldCodes.length === 0 && !targetCode) {
                if (impactBox) impactBox.style.display = 'none';
                return;
            }

            try {
                const res = await fetch(`material.php?action=preview_merge&target_code=${encodeURIComponent(targetCode)}&old_codes=${encodeURIComponent(JSON.stringify(oldCodes))}`);
                const json = await res.json();
                if (json.status === 'OK' && impactBox) {
                    impactBox.style.display = 'block';
                    document.getElementById('impactCnt1ab2').innerText = Number(json.counts['1ab2'] || 0).toLocaleString('id-ID');
                    document.getElementById('impactCntTrace').innerText = Number(json.counts['tracebb'] || 0).toLocaleString('id-ID');
                    document.getElementById('impactCntIssue').innerText = Number(json.counts['issue_dtl'] || 0).toLocaleString('id-ID');
                    document.getElementById('impactCntMat').innerText = Number(json.counts['material'] || 0).toLocaleString('id-ID');
                }
            } catch (e) {}
        }

        async function executeMergeKode() {
            if (!checkMergeUnitValidity()) return;

            const targetCode = getActiveTargetCode();
            if (!targetCode) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Tentukan Kode Utama',
                    text: 'Pilih salah satu kode dari dropdown atau ketik kode utama baru.'
                });
                return;
            }

            const allSelected = Array.from(selectedMergeCodes);
            const oldCodes = allSelected.filter(c => c.toUpperCase() !== targetCode.toUpperCase());
            if (oldCodes.length === 0) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Tidak Ada Kode Sumber',
                    text: 'Minimal harus ada 1 kode barang lama yang berbeda dari kode target untuk digabungkan.'
                });
                return;
            }

            const sync1ab2 = document.getElementById('mergeSync1ab2').checked ? '1' : '0';
            const syncTrace = document.getElementById('mergeSyncTrace').checked ? '1' : '0';
            const syncIssue = document.getElementById('mergeSyncIssue').checked ? '1' : '0';
            const syncSo = document.getElementById('mergeSyncSo').checked ? '1' : '0';
            const cleanMaster = document.getElementById('mergeCleanMaster').checked ? '1' : '0';

            const confirm = await Swal.fire({
                icon: 'warning',
                title: 'Konfirmasi Penyatuan Kode Unik',
                html: `<div style="text-align:left; font-size:12px;">` +
                      `<p>Anda akan menggabungkan <b>${oldCodes.length} kode barang lama</b> berikut:</p>` +
                      `<div style="max-height:80px; overflow-y:auto; background:#fff2f0; border:1px solid #ffccc7; border-radius:4px; padding:6px; font-family:monospace; font-size:11px; color:#cf1322; margin-bottom:10px;">` +
                      oldCodes.map(c => `&bull; ${escapeHtml(c)}`).join('<br>') +
                      `</div>` +
                      `<p>Menjadi <b>1 Kode Barang Utama</b>:</p>` +
                      `<div style="font-family:monospace; font-size:13px; font-weight:700; color:#c41d7f; background:rgba(196,29,127,0.1); padding:4px 8px; border-radius:4px; margin-bottom:10px;">${escapeHtml(targetCode)}</div>` +
                      `<small style="color:var(--text-muted);">Seluruh transaksi mutasi (IT Inventory, Traceability, Pengeluaran) otomatis dialihkan ke kode utama ini, dan kode lama akan dibersihkan dari Master Barang.</small>` +
                      `</div>`,
                showCancelButton: true,
                confirmButtonText: '<i class="fa-solid fa-code-merge"></i> Ya, Jalankan Merge Kode',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#c41d7f'
            });
            if (!confirm.isConfirmed) return;

            Swal.fire({
                title: 'Memproses Merge Kode...',
                text: 'Mengupdate transaksi dan menyelaraskan kode barang...',
                allowOutsideClick: false,
                didOpen: () => Swal.showLoading()
            });

            const fd = new FormData();
            fd.append('action', 'merge_kode');
            fd.append('target_code', targetCode);
            fd.append('old_codes', JSON.stringify(oldCodes));
            fd.append('sync_1ab2', sync1ab2);
            fd.append('sync_trace', syncTrace);
            fd.append('sync_issue', syncIssue);
            fd.append('sync_so', syncSo);
            fd.append('clean_master', cleanMaster);

            try {
                const res = await fetch('material.php', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.status === 'OK') {
                    await Swal.fire({
                        icon: 'success',
                        title: 'Merge Kode Berhasil!',
                        html: `<pre style="text-align:left; font-size:11px; background:#f6ffed; border:1px solid #b7eb8f; border-radius:4px; padding:10px; white-space:pre-wrap;">${escapeHtml(json.message)}</pre>`,
                        confirmButtonColor: '#c41d7f'
                    });
                    selectedMergeCodes.clear();
                    await loadMergeMaterials();
                    loadData();
                } else {
                    Swal.fire({ icon: 'error', title: 'Gagal Merge Kode', text: json.message });
                }
            } catch (err) {
                Swal.fire({ icon: 'error', title: 'Error', text: 'Koneksi gagal: ' + err.message });
            }
        }

        // ==================== AUDIT & KOREKSI SATUAN MASTER (CEISA 4.0) ====================
        let invalidSatuanRawData = [];
        let validSatuanRefList = [];

        function openKoreksiSatuanModal() {
            document.getElementById('modalKoreksiSatuan').style.display = 'flex';
            loadInvalidSatuanReport();
        }

        async function loadInvalidSatuanReport() {
            const tbody = document.getElementById('invalidSatuanTableBody');
            tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:15px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memeriksa kode satuan master...</td></tr>';
            try {
                const res = await fetch('material.php?action=get_invalid_satuan_report');
                const json = await res.json();
                if (json.status === 'OK') {
                    invalidSatuanRawData = json.data || [];
                    validSatuanRefList = json.valid_satuan_list || [];

                    const totalInvalid = json.kpi.total_invalid_satuan || 0;
                    const totalItems = json.kpi.total_items || 0;

                    document.getElementById('kpiInvalidSatuanCount').innerText = totalInvalid + ' jenis';
                    document.getElementById('kpiInvalidSatuanTotalItems').innerText = Number(totalItems).toLocaleString('id-ID') + ' item';
                    const statusEl = document.getElementById('kpiInvalidSatuanStatus');
                    if (totalInvalid > 0) {
                        statusEl.innerText = 'Perlu Penyesuaian (' + totalInvalid + ')';
                        statusEl.style.color = '#ff4d4f';
                    } else {
                        statusEl.innerText = 'Semua Sesuai Standar';
                        statusEl.style.color = '#52c41a';
                    }

                    // Update Badge di Toolbar & Banner
                    const badge = document.getElementById('badgeInvalidSatuan');
                    if (badge) {
                        if (totalItems > 0) {
                            badge.style.display = 'inline-block';
                            badge.innerText = totalItems;
                        } else {
                            badge.style.display = 'none';
                        }
                    }
                    const bannerInv = document.getElementById('alertBannerInvalidSatuan');
                    if (bannerInv && totalItems === 0) {
                        bannerInv.style.display = 'none';
                    }

                    renderInvalidSatuanTable(invalidSatuanRawData);
                } else {
                    tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; padding:15px; color:#ff4d4f;">Gagal memuat: ${escapeHtml(json.message)}</td></tr>`;
                }
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; padding:15px; color:#ff4d4f;">Koneksi error: ${escapeHtml(err.message)}</td></tr>`;
            }
        }

        function renderInvalidSatuanTable(list) {
            const tbody = document.getElementById('invalidSatuanTableBody');
            const btnFixAll = document.getElementById('btnFixAllSatuanAuto');

            if (!list || list.length === 0) {
                tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:20px; color:#52c41a;"><i class="fa-solid fa-circle-check" style="font-size:16px;"></i><br><b>Hebat!</b> Seluruh Satuan di Master Data Barang (bc_material) sudah 100% sesuai standar referensi Bea Cukai CEISA 4.0.</td></tr>';
                if (btnFixAll) btnFixAll.disabled = true;
                return;
            }
            if (btnFixAll) btnFixAll.disabled = false;

            tbody.innerHTML = list.map((r, i) => {
                const rawSat = String(r.satuan_invalid || r.KODE_SATUAN || '').trim();
                const recCode = String(r.rekomendasi_ceisa || r.REC_CEISA || '').trim();
                const recTitle = String(r.rekomendasi_teks || r.REC_TITLE || '').trim();
                const jmlItem = Number(r.jml_item ?? r.JML_ITEM ?? 0);
                const oldSat = escapeHtml(rawSat || '(Kosong)');
                const escOld = escapeJs(rawSat);

                const samplesArr = Array.isArray(r.samples) ? r.samples : [];
                const sampleText = samplesArr.length > 0
                    ? samplesArr.map(s => `${s.kode || ''}${s.uraian ? ' — ' + s.uraian : ''}`).join(' | ')
                    : String(r.CONTOH_BARANG || '-');
                const sampleShortHtml = samplesArr.length > 0
                    ? samplesArr.slice(0, 2).map(s => `<div><b style="color:var(--primary); font-family:monospace;">${escapeHtml(s.kode || '')}</b> <span style="color:var(--text-muted);">${escapeHtml((s.uraian || '').slice(0, 38))}</span></div>`).join('')
                    : `<span style="font-size:10px;">${escapeHtml(sampleText)}</span>`;

                // Buat dropdown pilihan referensi satuan CEISA jika user mau pilih lain
                let optionsHtml = '<option value="">-- Pilih Standar CEISA --</option>';
                if (validSatuanRefList && validSatuanRefList.length > 0) {
                    optionsHtml += validSatuanRefList.map(v => {
                        const sel = (recCode && v.kode === recCode) ? 'selected' : '';
                        return `<option value="${escapeHtml(v.kode)}" ${sel}>${escapeHtml(v.kode)} - ${escapeHtml(v.teks)}</option>`;
                    }).join('');
                } else if (recCode) {
                    optionsHtml = `<option value="${escapeHtml(recCode)}" selected>${escapeHtml(recCode)}</option>`;
                }

                return `
                    <tr>
                        <td style="text-align:center; color:var(--text-muted);">${i + 1}</td>
                        <td style="text-align:center;">
                            <span class="tag-badge" style="background:#fff2f0; color:#ff4d4f; border:1px solid #ffccc7; font-weight:700; font-size:11px;">
                                ${oldSat}
                            </span>
                            <div style="font-size:8.5px; color:#cf1322; margin-top:2px;">Bukan CEISA</div>
                        </td>
                        <td style="text-align:right; font-weight:700; color:#fa8c16;">
                            ${jmlItem.toLocaleString('id-ID')}
                        </td>
                        <td style="max-width:260px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; font-size:10px; line-height:1.35;" title="${escapeHtml(sampleText)}">
                            ${sampleShortHtml}
                        </td>
                        <td>
                            <div style="display:flex; align-items:center; gap:6px;">
                                <select id="selRecSatuan_${i}" class="form-control" style="font-size:10.5px; font-weight:600; width:100%; border-color:#eb2f96;">
                                    ${optionsHtml}
                                </select>
                            </div>
                            ${recCode ? `<div style="font-size:8.5px; color:#52c41a; margin-top:2px;"><i class="fa-solid fa-check"></i> Rekomendasi: <b>${escapeHtml(recCode)}</b>${recTitle ? ' (' + escapeHtml(recTitle) + ')' : ''}</div>` : `<div style="font-size:8.5px; color:#fa8c16; margin-top:2px;"><i class="fa-solid fa-circle-info"></i> Pilih kode CEISA pengganti secara manual</div>`}
                        </td>
                        <td style="text-align:center; white-space:nowrap;">
                            <button type="button" class="ant-btn ant-btn-sm" style="background:#eb2f96; color:#fff; border-color:#eb2f96; padding:2px 8px; font-size:10px; font-weight:600;" onclick="executeFixSingleSatuanRow('${escOld}', 'selRecSatuan_${i}')">
                                <i class="fa-solid fa-wand-magic-sparkles"></i> Perbaiki
                            </button>
                        </td>
                    </tr>
                `;
            }).join('');
        }

        async function executeFixSingleSatuanRow(oldSat, selectId) {
            const selEl = document.getElementById(selectId);
            const newSat = selEl ? selEl.value.trim().toUpperCase() : '';
            const modalAudit = document.getElementById('modalKoreksiSatuan');
            const wasModalAuditOpen = modalAudit && modalAudit.style.display !== 'none';
            const restoreModalAudit = () => {
                if (wasModalAuditOpen && modalAudit) {
                    modalAudit.style.display = 'flex';
                }
            };

            if (!newSat) {
                if (wasModalAuditOpen) modalAudit.style.display = 'none';
                await Swal.fire({ icon: 'warning', title: 'Pilih Satuan', text: 'Silakan pilih kode satuan standar CEISA 4.0 tujuan.' });
                restoreModalAudit();
                return;
            }

            // Sembunyikan modal Audit Satuan otomatis agar konfirmasi SweetAlert terlihat penuh
            if (wasModalAuditOpen) modalAudit.style.display = 'none';

            const confirm = await Swal.fire({
                icon: 'question',
                title: `Perbaiki Satuan [${oldSat}] &rarr; [${newSat}]?`,
                html: `Sistem akan memperbarui kolom <b>KODE_SATUAN</b> di Master Data Barang (<code>bc_material</code>) dari <code>${escapeHtml(oldSat)}</code> menjadi kode resmi Bea Cukai CEISA 4.0: <b><code>${escapeHtml(newSat)}</code></b>.<br><br>Lanjutkan perbaikan?`,
                showCancelButton: true,
                confirmButtonText: 'Ya, Perbarui Satuan',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#eb2f96'
            });
            if (!confirm.isConfirmed) {
                restoreModalAudit();
                return;
            }

            Swal.fire({
                title: 'Memperbarui Satuan...',
                text: `Mengubah [${oldSat}] ke [${newSat}]...`,
                allowOutsideClick: false,
                didOpen: () => Swal.showLoading()
            });

            const fd = new FormData();
            fd.append('action', 'fix_invalid_master_satuan');
            fd.append('old_satuan', oldSat);
            fd.append('new_satuan', newSat);

            try {
                const res = await fetch('material.php', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.status === 'OK') {
                    await Swal.fire({
                        icon: 'success',
                        title: 'Satuan Berhasil Diperbarui!',
                        html: escapeHtml(json.message),
                        confirmButtonColor: '#eb2f96'
                    });
                    restoreModalAudit();
                    loadInvalidSatuanReport();
                    loadData();
                } else {
                    await Swal.fire({ icon: 'error', title: 'Gagal', text: json.message });
                    restoreModalAudit();
                }
            } catch (err) {
                await Swal.fire({ icon: 'error', title: 'Error', text: err.message });
                restoreModalAudit();
            }
        }

        async function executeFixAllInvalidSatuanAuto() {
            const modalAudit = document.getElementById('modalKoreksiSatuan');
            const wasModalAuditOpen = modalAudit && modalAudit.style.display !== 'none';
            const restoreModalAudit = () => {
                if (wasModalAuditOpen && modalAudit) {
                    modalAudit.style.display = 'flex';
                }
            };

            // Sembunyikan modal Audit Satuan otomatis agar konfirmasi SweetAlert tampil penuh tanpa tertutup
            if (wasModalAuditOpen) modalAudit.style.display = 'none';

            const confirm = await Swal.fire({
                icon: 'question',
                title: '⚡ Auto-Perbaiki SEMUA Satuan Master ke Standar CEISA 4.0?',
                html: `Sistem akan secara cerdas memetakan seluruh satuan non-standar di Master Barang ke kode resmi Bea Cukai:<br><br>
                       <ul style="text-align:left; font-size:11px; line-height:1.6; background:rgba(235,47,150,0.06); padding:10px 24px; border-radius:4px;">
                           <li><code>PRS / PASANG</code> &rarr; <b>NPR</b> (Number of pairs)</li>
                           <li><code>KG / KGS / KILO</code> &rarr; <b>KGM</b> (Kilogram)</li>
                           <li><code>PCS / PC / BUAH / BH</code> &rarr; <b>PCE</b> (Piece)</li>
                           <li><code>M / METER</code> &rarr; <b>MTR</b> (Metre)</li>
                           <li><code>L / LITER</code> &rarr; <b>LTR</b> (Litre)</li>
                           <li><code>ROL / ROLL / RL</code> &rarr; <b>RO</b> (Roll)</li>
                           <li><code>BOX / KOTAK / DUS</code> &rarr; <b>BX</b> (Box)</li>
                           <li><code>PAC / PKG / PAK</code> &rarr; <b>PK</b> (Pack)</li>
                           <li><code>LUSIN / DZ</code> &rarr; <b>DZN</b> (Dozen)</li>
                       </ul><br>Lanjutkan konversi massal otomatis?`,
                showCancelButton: true,
                confirmButtonText: 'Ya, Jalankan Auto-Fix Sekarang',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#eb2f96'
            });
            if (!confirm.isConfirmed) {
                restoreModalAudit();
                return;
            }

            Swal.fire({
                title: 'Menyelaraskan ke Standar CEISA...',
                text: 'Memproses pembaruan massal satuan master barang...',
                allowOutsideClick: false,
                didOpen: () => Swal.showLoading()
            });

            const fd = new FormData();
            fd.append('action', 'fix_all_invalid_master_satuan_auto');

            try {
                const res = await fetch('material.php', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.status === 'OK') {
                    await Swal.fire({
                        icon: 'success',
                        title: 'Konversi Standar CEISA Berhasil!',
                        html: json.message,
                        confirmButtonColor: '#eb2f96'
                    });
                    restoreModalAudit();
                    loadInvalidSatuanReport();
                    loadData();
                } else {
                    await Swal.fire({ icon: 'error', title: 'Gagal', text: json.message });
                    restoreModalAudit();
                }
            } catch (err) {
                await Swal.fire({ icon: 'error', title: 'Error', text: err.message });
                restoreModalAudit();
            }
        }

        // ==================== FIX SATUAN BEDA (MASTER VS TRANSAKSI) ====================
        let diffSatuanRawData = [];

        function openFixSatuanModal() {
            document.getElementById('modalFixSatuan').style.display = 'flex';
            loadDiffSatuanReport();
        }

        async function loadDiffSatuanReport() {
            const tbody = document.getElementById('diffSatuanTableBody');
            tbody.innerHTML = '<tr><td colspan="11" style="text-align:center; padding:15px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memuat laporan perbedaan satuan...</td></tr>';
            try {
                const res = await fetch('material.php?action=get_diff_satuan_report');
                const json = await res.json();
                if (json.status === 'OK') {
                    diffSatuanRawData = json.data || [];

                    // Update KPI cards
                    document.getElementById('kpiDiffTotalItems').innerText = Number(json.kpi.total_items || 0).toLocaleString('id-ID');
                    const updateMasterEl = document.getElementById('kpiDiffNeedUpdateMaster');
                    if (updateMasterEl) {
                        updateMasterEl.innerText = Number(json.kpi.count_need_update_master || 0).toLocaleString('id-ID') + ' item';
                    }
                    document.getElementById('kpiDiff1ab2').innerText = Number(json.kpi.total_trans_1ab2 || 0).toLocaleString('id-ID') + ' baris';
                    document.getElementById('kpiDiffIssue').innerText = Number(json.kpi.total_trans_issue || 0).toLocaleString('id-ID') + ' baris';
                    document.getElementById('kpiDiffSo').innerText = Number(json.kpi.total_trans_so || 0).toLocaleString('id-ID') + ' baris';

                    // Update Toolbar Badge & Banner
                    const totalDiff = json.kpi.total_items || 0;
                    const badge = document.getElementById('badgeDiffSatuan');
                    if (badge) {
                        if (totalDiff > 0) {
                            badge.style.display = 'inline-block';
                            badge.innerText = totalDiff;
                        } else {
                            badge.style.display = 'none';
                        }
                    }
                    const bannerDiff = document.getElementById('alertBannerDiffSatuan');
                    if (bannerDiff && totalDiff === 0) {
                        bannerDiff.style.display = 'none';
                    }

                    filterDiffSatuanTable();
                } else {
                    tbody.innerHTML = `<tr><td colspan="11" style="text-align:center; padding:15px; color:#ff4d4f;">Gagal memuat: ${escapeHtml(json.message)}</td></tr>`;
                }
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="11" style="text-align:center; padding:15px; color:#ff4d4f;">Koneksi error: ${escapeHtml(err.message)}</td></tr>`;
            }
        }

        function filterDiffSatuanTable() {
            const q = (document.getElementById('diffSatuanSearch').value || '').toLowerCase().trim();
            const modul = document.getElementById('diffSatuanModulFilter').value;

            let filtered = diffSatuanRawData;
            if (modul) {
                filtered = filtered.filter(it => it.MODUL === modul);
            }
            if (q) {
                filtered = filtered.filter(it => 
                    (it.KODE_BARANG || '').toLowerCase().includes(q) ||
                    (it.URAIAN || '').toLowerCase().includes(q) ||
                    (it.KLAS || '').toLowerCase().includes(q)
                );
            }
            renderDiffSatuanTable(filtered);
        }

        function renderDiffSatuanTable(data = null) {
            const list = data !== null ? data : diffSatuanRawData;
            const tbody = document.getElementById('diffSatuanTableBody');

            if (list.length === 0) {
                tbody.innerHTML = '<tr><td colspan="11" style="text-align:center; padding:20px; color:#52c41a;"><i class="fa-solid fa-circle-check" style="font-size:16px;"></i><br><b>Bagus!</b> Tidak ditemukan perbedaan satuan. Seluruh transaksi sudah selaras dengan Satuan Master Barang.</td></tr>';
                updateDiffSatuanSelectedCount();
                return;
            }

            tbody.innerHTML = list.map((r, i) => {
                const masterValid = Boolean(r.SAT_MASTER_VALID);
                const transValid  = Boolean(r.SAT_TRANSAKSI_VALID);
                const rec = r.RECOMMENDATION || '';

                const masterBadge = masterValid
                    ? `<span style="display:inline-block; font-size:8.5px; background:#f6ffed; color:#52c41a; border:1px solid #b7eb8f; padding:0 3px; border-radius:2px; margin-top:2px;">✓ CEISA</span>`
                    : `<span style="display:inline-block; font-size:8.5px; background:#fff2f0; color:#ff4d4f; border:1px solid #ffccc7; padding:0 3px; border-radius:2px; margin-top:2px;">⚠ Bukan CEISA</span>`;

                const transBadge = transValid
                    ? `<span style="display:inline-block; font-size:8.5px; background:#f6ffed; color:#52c41a; border:1px solid #b7eb8f; padding:0 3px; border-radius:2px; margin-top:2px;">✓ CEISA</span>`
                    : `<span style="display:inline-block; font-size:8.5px; background:#fff2f0; color:#ff4d4f; border:1px solid #ffccc7; padding:0 3px; border-radius:2px; margin-top:2px;">⚠ Bukan CEISA</span>`;

                let recBadge = '';
                if (rec === 'UPDATE_MASTER') {
                    recBadge = `<span class="tag-badge" style="background:#e6f7ff; color:#1890ff; border:1px solid #91d5ff; font-weight:700;">⭐ Update Master &rarr; ${escapeHtml(r.SAT_TRANSAKSI)}</span>`;
                } else if (rec === 'SYNC_TRANSAKSI') {
                    recBadge = `<span class="tag-badge" style="background:#f6ffed; color:#52c41a; border:1px solid #b7eb8f; font-weight:700;">Sync Trans &rarr; ${escapeHtml(r.SAT_MASTER)}</span>`;
                } else {
                    recBadge = `<span class="tag-badge" style="background:#fff7e6; color:#fa8c16; border:1px solid #ffd591;">Periksa Manual</span>`;
                }

                // Tombol aksi baris
                let actionBtn = '';
                if (rec === 'UPDATE_MASTER') {
                    actionBtn = `
                        <button type="button" class="ant-btn ant-btn-sm" style="background:#1890ff; color:#fff; border-color:#1890ff; padding:1px 6px; font-size:9.5px; font-weight:600;" onclick="syncSingleSatuanItem('${escapeJs(r.KODE_BARANG)}', '${escapeJs(r.SAT_MASTER)}', '${escapeJs(r.SAT_TRANSAKSI)}', 'to_master')" title="Perbarui Satuan Master bc_material ke ${escapeHtml(r.SAT_TRANSAKSI)}">
                            <i class="fa-solid fa-arrow-left"></i> Update Master
                        </button>
                    `;
                } else {
                    actionBtn = `
                        <button type="button" class="ant-btn ant-btn-sm" style="border-color:#13c2c2; color:#08979c; padding:1px 6px; font-size:9.5px;" onclick="syncSingleSatuanItem('${escapeJs(r.KODE_BARANG)}', '${escapeJs(r.SAT_MASTER)}', '${escapeJs(r.SAT_TRANSAKSI)}', 'to_transaksi')" title="Selaraskan Satuan Transaksi ke ${escapeHtml(r.SAT_MASTER)}">
                            <i class="fa-solid fa-rotate"></i> Sync Trans
                        </button>
                    `;
                }

                return `
                    <tr>
                        <td style="text-align:center;">
                            <input type="checkbox" class="diff-sat-cb" value="${escapeHtml(r.KODE_BARANG)}" data-rec="${rec}" onchange="updateDiffSatuanSelectedCount()">
                        </td>
                        <td style="text-align:center; color:var(--text-muted);">${i + 1}</td>
                        <td style="font-weight:700; font-family:monospace; color:var(--primary);">${escapeHtml(r.KODE_BARANG)}</td>
                        <td>${escapeHtml(r.URAIAN || '-')}</td>
                        <td>${getKlasBadgeHtml(r.KLAS)}</td>
                        <td style="text-align:center;">
                            <span class="tag-badge" style="background:#fafafa; border:1px solid #d9d9d9; font-weight:700; font-size:10.5px;">${escapeHtml(r.SAT_MASTER)}</span>
                            <div>${masterBadge}</div>
                        </td>
                        <td style="text-align:center;">
                            <span class="tag-badge" style="background:#fafafa; border:1px solid #d9d9d9; font-weight:700; font-size:10.5px;">${escapeHtml(r.SAT_TRANSAKSI)}</span>
                            <div>${transBadge}</div>
                        </td>
                        <td style="text-align:center;">${recBadge}</td>
                        <td>
                            <span class="tag-badge" style="background:${r.MODUL === 'IT Inventory' ? '#e6f7ff' : (r.MODUL === 'Pengeluaran' ? '#fff7e6' : '#f9f0ff')}; color:${r.MODUL === 'IT Inventory' ? '#1890ff' : (r.MODUL === 'Pengeluaran' ? '#d46b08' : '#722ed1')}; font-weight:600;">
                                ${escapeHtml(r.MODUL)}${isAdmin ? ' (' + escapeHtml(r.TABEL) + ')' : ''}
                            </span>
                        </td>
                        <td style="text-align:right; font-weight:700; color:#1890ff;">${Number(r.JML_TRANSAKSI).toLocaleString('id-ID')}</td>
                        <td style="text-align:center; white-space:nowrap;">${actionBtn}</td>
                    </tr>
                `;
            }).join('');

            updateDiffSatuanSelectedCount();
        }

        function toggleSelectAllDiffSatuan(masterCb) {
            const cbs = document.querySelectorAll('.diff-sat-cb');
            cbs.forEach(cb => { cb.checked = masterCb.checked; });
            updateDiffSatuanSelectedCount();
        }

        function getSelectedDiffSatCodes() {
            const cbs = document.querySelectorAll('.diff-sat-cb:checked');
            return [...new Set(Array.from(cbs).map(cb => cb.value))];
        }

        function updateDiffSatuanSelectedCount() {
            const selected = getSelectedDiffSatCodes();
            const lbl = document.getElementById('diffSatuanSelectedCount');
            const btnSyncMaster = document.getElementById('btnSyncSelectedToMaster');
            if (lbl) lbl.innerText = selected.length;
            if (btnSyncMaster) btnSyncMaster.disabled = (selected.length === 0);

            const masterCb = document.getElementById('checkAllDiffSatuan');
            const allCbs = document.querySelectorAll('.diff-sat-cb');
            if (masterCb && allCbs.length > 0) {
                masterCb.checked = (selected.length === allCbs.length);
            }
        }

        async function syncSingleSatuanItem(kodeBarang, satMaster, satTrans, direction = 'to_transaksi') {
            await executeSyncSatuan(direction, 'selected', [kodeBarang]);
        }

        async function executeSyncSatuan(direction = 'to_master', mode = 'all', itemArray = null) {
            const modalFix = document.getElementById('modalFixSatuan');
            const wasModalFixOpen = modalFix && modalFix.style.display !== 'none';
            const restoreModalFix = () => {
                if (wasModalFixOpen && modalFix) {
                    modalFix.style.display = 'flex';
                }
            };

            let itemsToSync = [];
            if (mode === 'selected') {
                itemsToSync = Array.isArray(itemArray) ? itemArray : getSelectedDiffSatCodes();
                if (itemsToSync.length === 0) {
                    if (wasModalFixOpen) modalFix.style.display = 'none';
                    await Swal.fire({
                        icon: 'warning',
                        title: 'Tidak Ada Item Terpilih',
                        text: 'Silakan centang setidaknya 1 item barang yang ingin diselaraskan.'
                    });
                    restoreModalFix();
                    return;
                }
            }

            // Sembunyikan modal Fix Satuan otomatis sebelum popup konfirmasi SweetAlert muncul
            if (wasModalFixOpen) {
                modalFix.style.display = 'none';
            }

            const isAll = (mode === 'all');
            let confirmTitle = '';
            let confirmHtml = '';

            if (direction === 'to_master') {
                confirmTitle = isAll ? '⭐ Perbarui Satuan Master ke Standar CEISA Transaksi?' : `Perbarui Satuan Master untuk ${itemsToSync.length} Item?`;
                confirmHtml = isAll
                    ? `Sistem akan memperbarui kolom <b>KODE_SATUAN</b> di Master Data Barang (<code>bc_material</code>) agar mengikuti <b>Satuan Transaksi IT Inventory yang sudah resmi dan valid CEISA 4.0</b> (misal: <code>NPR</code>, <code>KGM</code>).<br><br>Ini adalah opsi yang sangat disarankan untuk menjaga kepatuhan data kepabeanan tanpa mengubah riwayat transaksi.<br><br>Lanjutkan proses pembaruan Master Data?`
                    : `Sistem akan memperbarui kolom KODE_SATUAN di Master Data Barang untuk <b>${itemsToSync.length} kode barang</b> mengikuti satuan transaksi CEISA.<br><br>Lanjutkan?`;
            } else {
                confirmTitle = isAll ? 'Selaraskan Transaksi ke Satuan Master Data?' : `Selaraskan Transaksi untuk ${itemsToSync.length} Item?`;
                confirmHtml = isAll
                    ? `<span style="color:#d46b08; font-weight:700;">⚠ Peringatan Integritas:</span><br>Sistem akan menimpa seluruh kolom <b>Satuan Transaksi</b> di IT Inventory agar berpatokan pada <b>Master Data Barang</b>.<br><br>Jika Satuan di Master Data belum standar CEISA (misal masih <code>PR</code> atau <code>KG</code>), hal ini dapat memicu peringatan invalid satuan di laporan kepabeanan.<br><br>Yakin ingin menyelaraskan transaksi ke Master Data?`
                    : `Sistem akan menyamakan Satuan Transaksi untuk <b>${itemsToSync.length} kode barang</b> mengikuti Master Data Barang.<br><br>Lanjutkan?`;
            }

            const confirm = await Swal.fire({
                icon: direction === 'to_master' ? 'question' : 'warning',
                title: confirmTitle,
                html: confirmHtml,
                showCancelButton: true,
                confirmButtonText: direction === 'to_master' ? 'Ya, Perbarui Master Sekarang' : 'Ya, Selaraskan Transaksi',
                cancelButtonText: 'Batal',
                confirmButtonColor: direction === 'to_master' ? '#1890ff' : '#08979c'
            });
            if (!confirm.isConfirmed) {
                restoreModalFix();
                return;
            }

            Swal.fire({
                title: 'Menyelaraskan Satuan...',
                text: direction === 'to_master' ? 'Memperbarui satuan master barang...' : 'Memperbarui satuan transaksi IT Inventory...',
                allowOutsideClick: false,
                didOpen: () => Swal.showLoading()
            });

            const fd = new FormData();
            fd.append('action', 'sync_satuan');
            fd.append('direction', direction);
            fd.append('mode', mode);
            if (mode === 'selected') {
                fd.append('items', JSON.stringify(itemsToSync));
            }

            try {
                const res = await fetch('material.php', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.status === 'OK') {
                    await Swal.fire({
                        icon: 'success',
                        title: 'Sinkronisasi Satuan Berhasil!',
                        html: `<pre style="text-align:left; font-size:11px; background:#f6ffed; border:1px solid #b7eb8f; border-radius:4px; padding:10px; white-space:pre-wrap;">${escapeHtml(json.message)}</pre>`,
                        confirmButtonColor: direction === 'to_master' ? '#1890ff' : '#08979c'
                    });
                    restoreModalFix();
                    loadDiffSatuanReport();
                    loadData();
                } else {
                    await Swal.fire({ icon: 'error', title: 'Gagal Sinkronisasi', text: json.message });
                    restoreModalFix();
                }
            } catch (err) {
                await Swal.fire({ icon: 'error', title: 'Error', text: 'Koneksi gagal: ' + err.message });
                restoreModalFix();
            }
        }

        function setModalLokasiSelectValue(rawVal) {
            const sel = document.getElementById('modalLokasi');
            if (!sel) return;
            // Bersihkan opsi custom legacy sementara jika ada
            sel.querySelectorAll('option[data-legacy-lokasi="1"]').forEach(opt => opt.remove());
            const clean = String(rawVal || '').trim();
            if (!clean || clean === '-') {
                sel.value = '';
                return;
            }
            const exists = Array.from(sel.options).some(o => o.value === clean);
            if (!exists) {
                const opt = document.createElement('option');
                opt.value = clean;
                opt.text = clean + ' (Lainnya)';
                opt.setAttribute('data-legacy-lokasi', '1');
                sel.appendChild(opt);
            }
            sel.value = clean;
        }

        function openAddModal() {
            document.getElementById('modalTitle').innerHTML = '<i class="fa-solid fa-plus"></i> Tambah Item Barang Baru';
            document.getElementById('modalIsEdit').value = '0';
            document.getElementById('modalOldKode').value = '';
            document.getElementById('modalKode').value = '';
            document.getElementById('modalKode').removeAttribute('readonly');
            document.getElementById('modalKode2').value = '';
            document.getElementById('modalUraian').value = '';
            document.getElementById('modalModel').value = '';
            document.getElementById('modalHs').value = '';
            document.getElementById('modalSatuan').value = 'PCE';
            document.getElementById('modalSatuan2').value = '';
            document.getElementById('modalKonversi').value = '1';
            document.getElementById('modalHarga').value = '0.00';
            document.getElementById('modalValuta').value = 'IDR';
            setModalLokasiSelectValue('');
            const mAktifEl = document.getElementById('modalAktif');
            if (mAktifEl) mAktifEl.value = 'Y';
            document.getElementById('modalNote').value = '';
            document.getElementById('modalForm').style.display = 'flex';
        }

        function openEditModal(idx) {
            const r = rawItemsData[idx];
            if (!r) return;
            document.getElementById('modalTitle').innerHTML = `<i class="fa-solid fa-pen"></i> Edit Item: ${escapeHtml(r.KODE_BARANG)}`;
            document.getElementById('modalIsEdit').value = '1';
            document.getElementById('modalKode').value = r.KODE_BARANG;
            document.getElementById('modalOldKode').value = r.KODE_BARANG;
            document.getElementById('modalKode').removeAttribute('readonly');
            document.getElementById('modalKode2').value = r.KODE_BARANG2 || '';
            document.getElementById('modalUraian').value = r.URAIAN || '';
            document.getElementById('modalModel').value = r.MODEL || '';
            document.getElementById('modalHs').value = r.POS_TARIF || '';
            document.getElementById('modalSatuan').value = r.KODE_SATUAN || 'PCE';
            document.getElementById('modalSatuan2').value = r.KODE_SATUAN2 || '';
            document.getElementById('modalKonversi').value = r.KONVERSI || '1';
            document.getElementById('modalHarga').value = r.UNIT_PRICE || '0.00';
            document.getElementById('modalValuta').value = r.KODE_VALUTA || 'IDR';
            document.getElementById('modalKlas').value = r.KLAS || '';
            setModalLokasiSelectValue(r.LOKASI || '');
            const mAktifEl = document.getElementById('modalAktif');
            if (mAktifEl) mAktifEl.value = (String(r.AKTIF || 'Y').trim().toUpperCase() === 'N') ? 'N' : 'Y';
            document.getElementById('modalNote').value = r.NOTE || '';
            document.getElementById('modalForm').style.display = 'flex';
        }

        async function saveItem() {
            const isEdit = document.getElementById('modalIsEdit').value;
            const oldKode = (document.getElementById('modalOldKode')?.value || '').replace(/["`\[\]]/g, '').trim();
            const kode = document.getElementById('modalKode').value.replace(/["`\[\]]/g, '').trim();
            const kode2 = document.getElementById('modalKode2').value.replace(/["`\[\]]/g, '').trim();
            const uraian = document.getElementById('modalUraian').value.trim();
            const model = document.getElementById('modalModel').value.trim();
            const hs = document.getElementById('modalHs').value.trim();
            const sat = document.getElementById('modalSatuan').value.trim();
            const sat2 = document.getElementById('modalSatuan2').value.trim();
            const konversi = document.getElementById('modalKonversi').value;
            const harga = document.getElementById('modalHarga').value;
            const valuta = document.getElementById('modalValuta').value.trim();
            const klas = document.getElementById('modalKlas').value;
            const lokasi = document.getElementById('modalLokasi').value.trim();
            const aktif = document.getElementById('modalAktif')?.value || 'Y';
            const note = document.getElementById('modalNote').value.trim();

            if (!kode || !uraian) {
                Swal.fire('Peringatan', 'Kode Barang dan Uraian wajib diisi!', 'warning');
                return;
            }

            const fd = new FormData();
            fd.append('action', 'save');
            fd.append('is_edit', isEdit);
            fd.append('old_kode_barang', oldKode);
            fd.append('kode_barang', kode);
            fd.append('kode_barang2', kode2);
            fd.append('uraian', uraian);
            fd.append('model', model);
            fd.append('pos_tarif', hs);
            fd.append('kode_satuan', sat);
            fd.append('kode_satuan2', sat2);
            fd.append('konversi', konversi);
            fd.append('unit_price', harga);
            fd.append('kode_valuta', valuta);
            fd.append('klas', klas);
            fd.append('lokasi', lokasi);
            fd.append('aktif', aktif);
            fd.append('note', note);

            try {
                const res = await fetch('material.php', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.status === 'OK') {
                    Swal.fire('Berhasil', json.message, 'success');
                    closeModal('modalForm');
                    loadData();
                } else {
                    Swal.fire('Error', json.message, 'error');
                }
            } catch (err) {
                Swal.fire('Error', err.message, 'error');
            }
        }

        function openDeleteItemFromGrid(tr) {
            if (!tr) {
                Swal.fire('Informasi', 'Klik kanan langsung pada baris barang yang ingin dihapus.', 'info');
                return;
            }
            const kode  = tr.dataset.kode || '';
            const cmp   = tr.dataset.cmp || '';
            const bcCnt = Number(tr.dataset.bcCnt || 0);
            if (!kode) return;
            deleteItem(kode, cmp, bcCnt);
        }

        async function deleteItem(kode, rowCmp = '', bcCnt = 0) {
            if (Number(bcCnt) > 0) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Tidak Dapat Dihapus',
                    html: `Barang <code style="font-weight:700; color:#cf1322;">${escapeHtml(kode)}</code> sudah memiliki <b>${bcCnt} History Dokumen BC (bc_1ab2)</b>.<br><br>Sesuai aturan kepabeanan, hanya barang berstatus <b>Baru</b> (belum ada history BC) yang dapat dihapus.`
                });
                return;
            }

            const plantInfo = rowCmp ? ` pada plant <b>${escapeHtml(rowCmp)}</b>` : '';
            const confirmRes = await Swal.fire({
                title: 'Konfirmasi Hapus Barang',
                html: `<div style="font-size:12px; line-height:1.5;">
                    Anda akan menghapus permanen data barang${plantInfo}:<br>
                    <div style="margin:8px 0; padding:6px 10px; background:#fff1f0; border:1px solid #ffa39e; border-radius:4px; font-family:monospace; font-weight:700; font-size:13px; color:#cf1322; user-select:all;">${escapeHtml(kode)}</div>
                    Ketik persis <b>Kode Barang</b> di atas untuk melanjutkan penghapusan:
                </div>`,
                input: 'text',
                inputPlaceholder: `Ketik: ${kode}`,
                inputAttributes: { autocomplete: 'off', spellcheck: 'false' },
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#ff4d4f',
                confirmButtonText: 'Ya, Hapus Permanen',
                cancelButtonText: 'Batal',
                preConfirm: (val) => {
                    const typed = String(val || '').trim();
                    if (typed !== kode) {
                        Swal.showValidationMessage(`Kode tidak cocok! Harus mengetik persis: ${kode}`);
                        return false;
                    }
                    return typed;
                }
            });
            if (!confirmRes.isConfirmed || !confirmRes.value) return;

            const fd = new FormData();
            fd.append('action', 'delete');
            fd.append('kode_barang', kode);
            fd.append('confirm_kode', confirmRes.value);
            if (rowCmp) fd.append('cmp_id', rowCmp);

            try {
                const res = await fetch('material.php', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.status === 'OK') {
                    Swal.fire('Berhasil', json.message, 'success');
                    loadData();
                } else {
                    Swal.fire('Gagal', json.message, 'error');
                }
            } catch (e) { Swal.fire('Error', e.message, 'error'); }
        }

        // ================= EXCEL EXPORT & IMPORT ================= //
        async function exportExcel() {
            if (!rawItemsData || rawItemsData.length === 0) {
                Swal.fire('Informasi', 'Tidak ada data untuk diekspor.', 'info');
                return;
            }

            if (typeof XLSX === 'undefined') {
                Swal.fire('Error', 'Library Excel (SheetJS) belum siap.', 'error');
                return;
            }

            try {
                let visCount = 0;
                const isClientPaged = Boolean(window._matClientPagedActive && Array.isArray(rawItemsData) && rawItemsData.length > 0);
                const hasNewGridExport = !isClientPaged && !!(window.materialGrid && typeof window.materialGrid.getVisibleExportRows === 'function' && typeof window.materialGrid.exportExcel === 'function');
                if (isClientPaged) {
                    visCount = rawItemsData.length;
                } else if (hasNewGridExport) {
                    visCount = window.materialGrid.getVisibleExportRows().length;
                } else {
                    const trs = document.querySelectorAll('#tableBody tr');
                    trs.forEach(r => { if (r.style.display !== 'none' && r.cells.length > 1) visCount++; });
                    if (visCount === 0 && Array.isArray(rawItemsData)) visCount = rawItemsData.length;
                }
                if (visCount === 0) {
                    Swal.fire('Informasi', 'Tidak ada baris data yang tampil pada layar sesuai filter saat ini.', 'info');
                    return;
                }

                showMaterialLoader('Menyiapkan Ekspor Excel...', `Menyusun ${Number(visCount).toLocaleString('id-ID')} baris sesuai tampilan & filter layar...`, 60);
                await nextFrame();

                if (hasNewGridExport) {
                    window.materialGrid.exportExcel();
                } else {
                    const meta = getMaterialExportMeta(rawItemsData.length);
                    const dateStr = new Date().toISOString().slice(0, 10);
                    const safeTitle = String(meta.exportTitle || 'Master_Barang').replace(/[^a-zA-Z0-9_-]+/g, '_').replace(/_+/g, '_').replace(/^_|_$/g, '');
                    const showKode2 = !document.getElementById('tblMaterial')?.classList.contains('hide-col-kode2');

                    let exportRows = [];
                    if (activeMaterialView === 'distinct') {
                        exportRows = rawItemsData.map((r, i) => ({
                            'No': i + 1,
                            'Kode Barang': r.KODE_BARANG || '',
                            'Uraian Barang': r.URAIAN || '',
                            'Departemen': r.LOKASI || '-',
                            'Model / Tipe': r.MODEL || '',
                            'HS Code': r.POS_TARIF || '',
                            'Satuan': r.KODE_SATUAN || '',
                            'Klasifikasi': r.KLAS || '',
                            'Status Aktif': String(r.AKTIF || 'Y').trim().toUpperCase() === 'N' ? 'Non-Aktif' : 'Aktif',
                            'FRM-1': Number(r.has_frm1) ? 'YA' : '-',
                            'FRM-2': Number(r.has_frm2) ? 'YA' : '-',
                            'FRM-3': Number(r.has_frm3) ? 'YA' : '-',
                            'PDPLB': Number(r.has_pdplb) ? 'YA' : '-',
                            'Total Plant': Number(r.total_plant || 0)
                        }));
                    } else if (activeMaterialView === 'stock') {
                        exportRows = rawItemsData.map((r, i) => ({
                            'No': i + 1,
                            'Kode Barang': r.KODE_BARANG || '',
                            'Uraian Barang': r.URAIAN || '',
                            'Departemen': r.LOKASI || '-',
                            'Satuan': r.KODE_SATUAN || r.SATUAN || '',
                            'Klasifikasi': r.KLAS || '',
                            'Status Aktif': String(r.AKTIF || 'Y').trim().toUpperCase() === 'N' ? 'Non-Aktif' : 'Aktif',
                            'Stok FRM-1': parseFloat(r.stok_frm1) || 0,
                            'Stok FRM-2': parseFloat(r.stok_frm2) || 0,
                            'Stok FRM-3': parseFloat(r.stok_frm3) || 0,
                            'Stok PDPLB': parseFloat(r.stok_pdplb) || 0,
                            'Total Stok': parseFloat(r.total_stok) || 0
                        }));
                    } else {
                        exportRows = rawItemsData.map((r, i) => {
                            const row = {
                                'No': i + 1,
                                'Plant': r.cmp_id || '-',
                                'Kode Barang': r.KODE_BARANG || ''
                            };
                            if (showKode2) row['Part No / Kode 2'] = r.KODE_BARANG2 || '';
                            row['Uraian Barang'] = r.URAIAN || '';
                            row['Model / Tipe'] = r.MODEL || '';
                            row['HS Code'] = r.POS_TARIF || '';
                            row['Satuan'] = r.KODE_SATUAN || 'PCE';
                            row['Harga Satuan'] = Number(r.UNIT_PRICE || 0);
                            row['Valuta'] = r.KODE_VALUTA || 'IDR';
                            row['Klasifikasi'] = r.KLAS || '';
                            row['Status Aktif'] = String(r.AKTIF || 'Y').trim().toUpperCase() === 'N' ? 'Non-Aktif' : 'Aktif';
                            row['Departemen / Lokasi'] = r.DEPT ? r.DEPT + (r.LOKASI ? ' / ' + r.LOKASI : '') : (r.LOKASI || '-');
                            row['Catatan'] = r.NOTE || '';
                            row['Old_KodeBarang'] = r.Old_KodeBarang || '';
                            row['Old_Klas'] = r.Old_Klas || '';
                            return row;
                        });
                    }

                    const ws = XLSX.utils.json_to_sheet(exportRows);
                    const wb = XLSX.utils.book_new();
                    XLSX.utils.book_append_sheet(wb, ws, meta.sheetName.slice(0, 31));
                    if (Array.isArray(meta.infoRows) && meta.infoRows.length > 0) {
                        const wsInfo = XLSX.utils.aoa_to_sheet(meta.infoRows);
                        wsInfo['!cols'] = [{ wch: 24 }, { wch: 55 }];
                        XLSX.utils.book_append_sheet(wb, wsInfo, 'Info Filter');
                    }
                    XLSX.writeFile(wb, `${safeTitle}_${dateStr}.xlsx`);
                }
            } finally {
                hideMaterialLoader();
            }
        }

        function openImportModal() {
            document.getElementById('excelFileInput').value = '';
            document.getElementById('importPreviewArea').style.display = 'none';
            document.getElementById('btnExecuteImport').style.display = 'none';
            parsedExcelRows = [];
            document.getElementById('modalImport').style.display = 'flex';
        }

        function downloadTemplate() {
            const templateData = [
                {
                    'Kode Barang': 'RM-FABRIC-001',
                    'Part No': 'FAB-POL-BLK',
                    'Uraian Barang': 'Kain Poliester Hitam Tebal',
                    'Model': '100% Polyester',
                    'HS Code': '54075200',
                    'Satuan': 'MTR',
                    'Harga': 25000,
                    'Valuta': 'IDR',
                    'Klasifikasi': 'Raw Materials',
                    'Lokasi': 'Gudang A-1',
                    'Catatan': 'Bahan Utama'
                },
                {
                    'Kode Barang': 'FG-SHIRT-M',
                    'Part No': 'TS-001-M',
                    'Uraian Barang': 'T-Shirt Lengan Pendek Ukuran M',
                    'Model': 'Casual Slim Fit',
                    'HS Code': '61091010',
                    'Satuan': 'PCE',
                    'Harga': 75000,
                    'Valuta': 'IDR',
                    'Klasifikasi': 'Finished Goods',
                    'Lokasi': 'Gudang FG',
                    'Catatan': 'Siap Jual'
                }
            ];
            const ws = XLSX.utils.json_to_sheet(templateData);
            const wb = XLSX.utils.book_new();
            XLSX.utils.book_append_sheet(wb, ws, "Template_Material");
            XLSX.writeFile(wb, "Template_Import_Master_Barang.xlsx");
        }

        function handleExcelUpload(event) {
            const file = event.target.files[0];
            if (!file) return;

            const reader = new FileReader();
            reader.onload = function(e) {
                try {
                    const data = new Uint8Array(e.target.result);
                    const workbook = XLSX.read(data, { type: 'array' });
                    const firstSheet = workbook.SheetNames[0];
                    const rows = XLSX.utils.sheet_to_json(workbook.Sheets[firstSheet]);

                    if (rows.length === 0) {
                        Swal.fire('Error', 'File Excel kosong atau format tidak sesuai.', 'error');
                        return;
                    }

                    // Sanitasi otomatis: hilangkan tanda kutip ganda dan trim spasi di awal / akhir
                    rows.forEach(r => {
                        ['Kode Barang', 'kode_barang', 'KODE_BARANG'].forEach(k => {
                            if (typeof r[k] !== 'undefined') {
                                r[k] = String(r[k]).replace(/["`\[\]]/g, '').trim();
                            }
                        });
                        ['Part No', 'kode_barang2', 'KODE_BARANG2'].forEach(k => {
                            if (typeof r[k] !== 'undefined') {
                                r[k] = String(r[k]).replace(/["`\[\]]/g, '').trim();
                            }
                        });
                    });

                    parsedExcelRows = rows;
                    document.getElementById('importRowCount').innerText = rows.length;
                    
                    const tbody = document.getElementById('importPreviewBody');
                    tbody.innerHTML = rows.slice(0, 50).map((r, i) => `
                        <tr>
                            <td>${i + 1}</td>
                            <td style="font-weight:600; font-family:monospace;">${escapeHtml(r['Kode Barang'] || r.kode_barang || r.KODE_BARANG || '-')}</td>
                            <td>${escapeHtml(r['Part No'] || r.kode_barang2 || '-')}</td>
                            <td>${escapeHtml(r['Uraian Barang'] || r.uraian || r.Nama || '-')}</td>
                            <td>${escapeHtml(r['HS Code'] || r.pos_tarif || '-')}</td>
                            <td>${escapeHtml(r['Satuan'] || r.kode_satuan || 'PCE')}</td>
                            <td>${Number(r['Harga'] || r.unit_price || 0).toLocaleString('id-ID')}</td>
                            <td>${escapeHtml(r['Klasifikasi'] || r.klas || 'Raw Materials')}</td>
                        </tr>
                    `).join('');

                    document.getElementById('importPreviewArea').style.display = 'block';
                    document.getElementById('btnExecuteImport').style.display = 'inline-flex';
                } catch (err) {
                    Swal.fire('Error Baca File', err.message, 'error');
                }
            };
            reader.readAsArrayBuffer(file);
        }

        async function executeImport() {
            if (!parsedExcelRows.length) return;
            const btn = document.getElementById('btnExecuteImport');
            btn.disabled = true;
            btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Menyimpan ke Database...';

            const fd = new FormData();
            fd.append('action', 'import_excel');
            fd.append('rows', JSON.stringify(parsedExcelRows));

            try {
                const res = await fetch('material.php', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.status === 'OK') {
                    Swal.fire('Sukses Impor', json.message, 'success');
                    closeModal('modalImport');
                    loadData();
                } else {
                    Swal.fire('Gagal Impor', json.message, 'error');
                }
            } catch (err) {
                Swal.fire('Error Server', err.message, 'error');
            } finally {
                btn.disabled = false;
                btn.innerHTML = '<i class="fa-solid fa-upload"></i> Proses Simpan ke Database';
            }
        }

        function closeModal(id) {
            document.getElementById(id).style.display = 'none';
        }

        function escapeHtml(text) {
            if (!text) return '';
            return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        // -------------------------------------------------------------
        // FITUR IMPORT DARI DATABASE: IT INVENTORY & STAGING PABEAN
        // -------------------------------------------------------------
        const ALLOW_LOWERCASE = <?= $allowLowercase ? 'true' : 'false' ?>;
        const KLAS_OPTIONS = <?= json_encode($klasList) ?>;
        let dbImportCandidates = [];
        let currentImportSource = '1ab2';

        function openDbImportModal(source) {
            currentImportSource = source;
            const modal = document.getElementById('modalDbImport');
            modal.style.display = 'flex';

            const is1ab2 = (source === '1ab2');
            document.getElementById('dbImportModalIcon').innerHTML = is1ab2 ? '📦' : '📑';
            document.getElementById('dbImportModalTitle').innerText = is1ab2 
                ? ('Import Master Barang dari IT Inventory' + (isAdmin ? ' (bc_1ab2)' : '')) 
                : ('Import Master Barang dari Staging Pabean' + (isAdmin ? ' (bc_ceisa_barang)' : ''));
            document.getElementById('dbImportSourceBadge').innerText = is1ab2 
                ? ('IT Inventory' + (isAdmin ? ' (bc_1ab2)' : '')) 
                : ('Staging Pabean' + (isAdmin ? ' (bc_ceisa_barang)' : ''));
            document.getElementById('dbImportSourceBadge').style.background = is1ab2 ? '#f9f0ff' : '#e6fffb';
            document.getElementById('dbImportSourceBadge').style.color = is1ab2 ? '#722ed1' : '#13c2c2';
            document.getElementById('dbImportSourceBadge').style.borderColor = is1ab2 ? '#d3adf7' : '#87e8de';

            // Reset filter
            document.getElementById('dbImportSearch').value = '';
            document.getElementById('dbImportFilterStatus').value = 'all';

            loadDbImportCandidates(source);
        }

        async function loadDbImportCandidates(source) {
            const tbody = document.getElementById('dbImportTableBody');
            tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:25px;"><i class="fa-solid fa-spinner fa-spin"></i> Menghubungi database & memproses deduplikasi (MAX)...</td></tr>';

            try {
                const res = await fetch(`material.php?action=get_import_candidates&source=${source}`);
                const json = await res.json();
                if (json.status === 'OK') {
                    dbImportCandidates = json.data;
                    window.MASTER_EXISTING_UNITS = json.existing_units || {};
                    window.MASTER_EXISTING_DESC_MAP = json.existing_desc_map || {};
                    renderDbImportTable();
                } else {
                    tbody.innerHTML = `<tr><td colspan="9" style="text-align:center; color:red; padding:20px;">Gagal memuat kandidat: ${json.message}</td></tr>`;
                }
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="9" style="text-align:center; color:red; padding:20px;">Error koneksi: ${err.message}</td></tr>`;
            }
        }

        function filterCandidateRows() {
            renderDbImportTable();
        }

        function renderDbImportTable() {
            const tbody = document.getElementById('dbImportTableBody');
            const search = (document.getElementById('dbImportSearch').value || '').trim().toLowerCase();
            const statusFilter = document.getElementById('dbImportFilterStatus').value;

            let totalCount = dbImportCandidates.length;
            let newCount = 0;
            let existCount = 0;
            let minusCount = 0;
            let invalidKlasCount = 0;
            let selectedCount = 0;

            dbImportCandidates.forEach(it => {
                const isBadCode = (it.is_minus || it.kode_barang.trim() === '-' || it.kode_barang.trim() === '');
                const isBadKlas = (!it.klas || it.klas.trim() === '' || it.klas.trim() === '-');
                if (isBadCode) minusCount++;
                if (isBadKlas) invalidKlasCount++;
                if (it.exists) existCount++;
                else newCount++;
                if (it.selected) selectedCount++;
            });

            document.getElementById('dbImportTotalCount').innerText = totalCount.toLocaleString('id-ID');
            document.getElementById('dbImportNewCount').innerText = newCount.toLocaleString('id-ID');
            document.getElementById('dbImportExistCount').innerText = existCount.toLocaleString('id-ID');
            document.getElementById('dbImportMinusCount').innerText = minusCount.toLocaleString('id-ID');
            document.getElementById('dbImportInvalidKlasCount').innerText = invalidKlasCount.toLocaleString('id-ID');
            document.getElementById('dbImportSelectedCount').innerText = selectedCount.toLocaleString('id-ID');

            // Filter items
            const filtered = dbImportCandidates.map((it, idx) => ({ ...it, originalIndex: idx })).filter(it => {
                const matchSearch = (!search || 
                    it.kode_barang.toLowerCase().includes(search) || 
                    it.uraian.toLowerCase().includes(search) || 
                    it.pos_tarif.toLowerCase().includes(search)
                );
                if (!matchSearch) return false;

                const isBadCode = (it.is_minus || it.kode_barang.trim() === '-' || it.kode_barang.trim() === '');
                const isBadKlas = (!it.klas || it.klas.trim() === '' || it.klas.trim() === '-');

                if (statusFilter === 'new') return !it.exists && !isBadCode;
                if (statusFilter === 'exist') return it.exists && !isBadCode;
                if (statusFilter === 'minus') return isBadCode;
                if (statusFilter === 'invalid_klas') return isBadKlas;
                return true;
            });

            if (filtered.length === 0) {
                tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:20px; color:var(--text-muted);">Tidak ada data yang sesuai filter pencarian.</td></tr>';
                validateDbImportState();
                return;
            }

            let html = '';
            filtered.forEach((it, fIdx) => {
                const idx = it.originalIndex;
                const isBadCode = (it.is_minus || it.kode_barang.trim() === '-' || it.kode_barang.trim() === '');
                const isBadKlas = (!it.klas || it.klas.trim() === '' || it.klas.trim() === '-');

                let badgeHtml = '';
                if (isBadCode) {
                    badgeHtml = '<span class="tag-badge" style="background:#fff2f0; color:#ff4d4f; border:1px solid #ffccc7;"><i class="fa-solid fa-ban"></i> Kode "-"</span>';
                } else if (it.exists) {
                    badgeHtml = '<span class="tag-badge" style="background:#f6ffed; color:#52c41a; border:1px solid #b7eb8f;">Update</span>';
                } else {
                    badgeHtml = '<span class="tag-badge" style="background:#e6f7ff; color:#1890ff; border:1px solid #91d5ff;">Baru</span>';
                }

                let klasSelectHtml = `<select class="form-control ${isBadKlas ? 'input-error' : ''}" style="width:100%; font-size:10px;" onchange="updateCandidateKlas(${idx}, this.value)">`;
                klasSelectHtml += `<option value="">-- WAJIB PILIH KLAS --</option>`;
                KLAS_OPTIONS.forEach(k => {
                    const sel = (k.tipe === it.klas) ? 'selected' : '';
                    klasSelectHtml += `<option value="${escapeHtml(k.tipe)}" ${sel}>${escapeHtml(k.tipe)}</option>`;
                });
                klasSelectHtml += `</select>`;

                html += `
                    <tr style="${isBadCode ? 'background:#fff8f7;' : ''}">
                        <td style="text-align:center;">
                            <input type="checkbox" ${it.selected ? 'checked' : ''} onchange="toggleSelectCandidate(${idx}, this.checked)">
                        </td>
                        <td style="text-align:center; color:var(--text-muted);">${fIdx + 1}</td>
                        <td style="text-align:center;">${badgeHtml}</td>
                        <td>
                            <div style="display:flex; align-items:center; gap:3px;">
                                <input type="text" 
                                       class="form-control ${isBadCode ? 'input-error' : ''}" 
                                       value="${escapeHtml(it.kode_barang)}" 
                                       style="width:100%; font-family:monospace; font-weight:600; font-size:10px;"
                                       placeholder="Kode Barang" 
                                       oninput="updateCandidateCode(${idx}, this.value)">
                                ${isBadCode ? `
                                    <button type="button" class="ant-btn ant-btn-sm" style="background:#fa8c16; color:#fff; border-color:#fa8c16; flex-shrink:0;" title="Auto Generate Kode" onclick="autoGenerateSingleCode(${idx})">
                                        <i class="fa-solid fa-wand-magic-sparkles"></i>
                                    </button>
                                ` : ''}
                            </div>
                            ${isBadCode ? '<div style="font-size:8.5px; color:#ff4d4f; margin-top:2px; font-weight:600;">⛔ Wajib diganti (Dilarang "-")</div>' : ''}
                        </td>
                        <td>
                            <input type="text" class="form-control" value="${escapeHtml(it.uraian)}" style="width:100%; font-size:10px;" oninput="updateCandidateUraian(${idx}, this.value)">
                        </td>
                        <td>
                            <input type="text" class="form-control" value="${escapeHtml(it.pos_tarif)}" style="width:100%; font-size:10px; font-family:monospace;" oninput="updateCandidateHs(${idx}, this.value)">
                        </td>
                        <td>
                            <input type="text" class="form-control" value="${escapeHtml(it.kode_satuan)}" style="width:100%; font-size:10px; text-transform:uppercase;" oninput="updateCandidateSatuan(${idx}, this.value)">
                        </td>
                        <td>
                            ${klasSelectHtml}
                            ${isBadKlas ? '<div style="font-size:8.5px; color:#faad14; margin-top:2px; font-weight:600;">⚠️ KLAS Tidak Boleh Kosong</div>' : ''}
                        </td>
                        <td style="text-align:center; font-weight:600; color:var(--text-muted);">
                            ${it.jml_transaksi || 1}
                        </td>
                    </tr>
                `;
            });

            tbody.innerHTML = html;
            validateDbImportState();
        }

        function toggleSelectAllCandidates(checked) {
            dbImportCandidates.forEach(it => it.selected = checked);
            renderDbImportTable();
        }

        function toggleSelectCandidate(idx, checked) {
            dbImportCandidates[idx].selected = checked;
            const selCount = dbImportCandidates.filter(it => it.selected).length;
            document.getElementById('dbImportSelectedCount').innerText = selCount.toLocaleString('id-ID');
            validateDbImportState();
        }

        function updateCandidateCode(idx, val) {
            if (!ALLOW_LOWERCASE) {
                val = val.toUpperCase();
            }
            dbImportCandidates[idx].kode_barang = val;
            dbImportCandidates[idx].is_minus = (val.trim() === '-' || val.trim() === '');
            validateDbImportState();
        }

        function updateCandidateUraian(idx, val) {
            dbImportCandidates[idx].uraian = val;
        }

        function updateCandidateHs(idx, val) {
            dbImportCandidates[idx].pos_tarif = val.replace(/[^0-9]/g, '');
        }

        function updateCandidateSatuan(idx, val) {
            dbImportCandidates[idx].kode_satuan = val.toUpperCase().trim();
        }

        function updateCandidateKlas(idx, val) {
            dbImportCandidates[idx].klas = val;
            dbImportCandidates[idx].is_klas_valid = (val.trim() !== '' && val.trim() !== '-');
            validateDbImportState();
        }

        function applyBulkKlasToSelected() {
            const bulkKlas = document.getElementById('dbImportBulkKlas').value;
            if (!bulkKlas) return;

            let updated = 0;
            dbImportCandidates.forEach(it => {
                if (it.selected) {
                    it.klas = bulkKlas;
                    it.is_klas_valid = true;
                    updated++;
                }
            });

            renderDbImportTable();
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'success',
                title: `Klasifikasi '${bulkKlas}' berhasil diterapkan ke ${updated} baris terpilih!`,
                showConfirmButton: false,
                timer: 2000
            });
        }

        function checkDiffUnitConflicts() {
            const conflicts = [];
            const codeUnitMap = new Map();
            const masterUnits = window.MASTER_EXISTING_UNITS || {};

            dbImportCandidates.forEach((it, idx) => {
                if (!it.selected) return;
                const k = (it.kode_barang || '').trim().toUpperCase();
                const u = (it.kode_satuan || '').trim().toUpperCase();
                if (!k || k === '-') return;

                // 1. Cek bentrok dengan Master Barang yang sudah ada
                if (masterUnits[k] && masterUnits[k] !== u) {
                    conflicts.push({
                        index: idx,
                        kode: it.kode_barang,
                        satuan: u,
                        masterSatuan: masterUnits[k],
                        reason: `Di Master Barang satuannya '${masterUnits[k]}', sedangkan di kandidat '${u}'`
                    });
                }

                // 2. Cek bentrok antar kandidat terpilih
                if (codeUnitMap.has(k) && codeUnitMap.get(k) !== u) {
                    conflicts.push({
                        index: idx,
                        kode: it.kode_barang,
                        satuan: u,
                        masterSatuan: codeUnitMap.get(k),
                        reason: `Baris lain menggunakan satuan '${codeUnitMap.get(k)}'`
                    });
                } else {
                    codeUnitMap.set(k, u);
                }
            });

            return conflicts;
        }

        function autoResolveDiffUnits(showToast = false) {
            const existingCodeUnits = new Map();
            if (window.MASTER_EXISTING_UNITS) {
                for (const [k, u] of Object.entries(window.MASTER_EXISTING_UNITS)) {
                    existingCodeUnits.set(k.toUpperCase(), (u || '').toUpperCase());
                }
            }

            let resolvedCount = 0;
            dbImportCandidates.forEach(it => {
                const k = (it.kode_barang || '').trim();
                const u = (it.kode_satuan || '').trim().toUpperCase();
                if (!k || k === '-') return;

                const normK = k.toUpperCase();
                // Jika kodenya sudah terdaftar di Master Barang atau kandidat sebelumnya dengan satuan berbeda
                if (existingCodeUnits.has(normK) && existingCodeUnits.get(normK) !== u) {
                    // Otomatis tambahkan pembeda satuan
                    const base = k.replace(/\([^\)]+\)$/, '').trim();
                    let newCode = `${base}(${u})`;
                    let seq = 1;
                    while (existingCodeUnits.has(newCode.toUpperCase())) {
                        newCode = `${base}(${u})-${seq}`;
                        seq++;
                    }
                    it.kode_barang = newCode;
                    existingCodeUnits.set(newCode.toUpperCase(), u);
                    resolvedCount++;
                } else if (!existingCodeUnits.has(normK)) {
                    existingCodeUnits.set(normK, u);
                }
            });

            renderDbImportTable();
            validateDbImportState();

            if (showToast) {
                if (resolvedCount > 0) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Otomatisasi Berhasil',
                        text: `${resolvedCount} item yang berbeda satuan telah disesuaikan kode barangnya secara otomatis dengan akhiran satuan.`
                    });
                } else {
                    Swal.fire({
                        icon: 'info',
                        title: 'Tidak Ada Konflik Satuan',
                        text: 'Seluruh kode barang sudah memiliki satuan yang selaras dengan Master Data.'
                    });
                }
            }
            return resolvedCount;
        }

        function autoGenerateCodesForMinus() {
            // Bangun peta Kode => Satuan dari Master & kandidat yang sudah berkode
            const existingCodeUnits = new Map();
            if (window.MASTER_EXISTING_UNITS) {
                for (const [k, u] of Object.entries(window.MASTER_EXISTING_UNITS)) {
                    existingCodeUnits.set(k.toUpperCase(), (u || '').toUpperCase());
                }
            }

            // Bangun peta Uraian + HS + Satuan => Kode dari Master
            const descMap = new Map();
            if (window.MASTER_EXISTING_DESC_MAP) {
                for (const [key, code] of Object.entries(window.MASTER_EXISTING_DESC_MAP)) {
                    descMap.set(key, code);
                }
            }

            // Daftarkan juga kandidat yang sudah berkode di batch saat ini
            dbImportCandidates.forEach(it => {
                const k = (it.kode_barang || '').trim().toUpperCase();
                const u = (it.kode_satuan || '').trim().toUpperCase();
                const hs = (it.pos_tarif || '').replace(/[^0-9]/g, '');
                const ur = (it.uraian || '').trim().toUpperCase();

                if (k && k !== '-') {
                    if (!existingCodeUnits.has(k)) {
                        existingCodeUnits.set(k, u);
                    }
                    if (ur && u) {
                        if (hs && !descMap.has(`${ur}|${hs}|${u}`)) {
                            descMap.set(`${ur}|${hs}|${u}`, it.kode_barang);
                        }
                        if (!descMap.has(`${ur}||${u}`)) {
                            descMap.set(`${ur}||${u}`, it.kode_barang);
                        }
                    }
                }
            });

            let countReused = 0;
            let countGenerated = 0;

            dbImportCandidates.forEach(it => {
                if (it.is_minus || it.kode_barang.trim() === '-' || it.kode_barang.trim() === '') {
                    const u = (it.kode_satuan || 'PCE').trim().toUpperCase();
                    const hs = (it.pos_tarif || '').replace(/[^0-9]/g, '');
                    const ur = (it.uraian || '').trim().toUpperCase();

                    // 1. Cek apakah ada kecocokan nama barang + HS + satuan di Master/batch
                    let matched = null;
                    if (hs && descMap.has(`${ur}|${hs}|${u}`)) {
                        matched = descMap.get(`${ur}|${hs}|${u}`);
                    } else if (descMap.has(`${ur}||${u}`)) {
                        matched = descMap.get(`${ur}||${u}`);
                    }

                    if (matched) {
                        it.kode_barang = matched;
                        it.is_minus = false;
                        countReused++;
                    } else {
                        // 2. Jika tidak ada yang sama, buatkan kode baru unik
                        const newCode = generateUniqueItemCode(it.uraian, it.kode_satuan, existingCodeUnits).replace(/[\[\]]/g, '');
                        it.kode_barang = newCode;
                        it.is_minus = false;

                        if (ur && u) {
                            if (hs) descMap.set(`${ur}|${hs}|${u}`, newCode);
                            descMap.set(`${ur}||${u}`, newCode);
                        }
                        countGenerated++;
                    }
                } else {
                    it.kode_barang = (it.kode_barang || '').replace(/[\[\]]/g, '').trim();
                }
            });

            renderDbImportTable();
            Swal.fire({
                icon: 'success',
                title: 'Auto-Kode Berhasil',
                html: `Penyesuaian kode barang selesai:<br>` +
                      `â€¢ <b>${countReused} item</b> menggunakan kode yang sudah ada sebelumnya (berdasarkan Nama Barang, HS Code, & Satuan).<br>` +
                      `â€¢ <b>${countGenerated} item</b> dibuatkan kode baru unik.`
            });
        }

        function autoGenerateSingleCode(idx) {
            const existingCodeUnits = new Map();
            if (window.MASTER_EXISTING_UNITS) {
                for (const [k, u] of Object.entries(window.MASTER_EXISTING_UNITS)) {
                    existingCodeUnits.set(k.toUpperCase(), (u || '').toUpperCase());
                }
            }
            dbImportCandidates.forEach((it, i) => {
                if (i !== idx) {
                    const k = (it.kode_barang || '').trim().toUpperCase();
                    const u = (it.kode_satuan || '').trim().toUpperCase();
                    if (k && k !== '-') {
                        if (!existingCodeUnits.has(k)) {
                            existingCodeUnits.set(k, u);
                        }
                    }
                }
            });

            const it = dbImportCandidates[idx];
            it.kode_barang = generateUniqueItemCode(it.uraian, it.kode_satuan, existingCodeUnits).replace(/[\[\]]/g, '');
            it.is_minus = false;
            renderDbImportTable();
        }

        function generateUniqueItemCode(uraian, satuan, existingCodeUnits) {
            const cleanSatuan = (satuan || '').toUpperCase().trim();
            let clean = (uraian || 'BARANG')
                .toUpperCase()
                .replace(/[\[\]]/g, '')
                .replace(/[^A-Z0-9]/g, ' ')
                .trim()
                .split(/\s+/)
                .slice(0, 3)
                .join('-');
            if (!clean) clean = 'ITEM';
            if (clean.length > 25) clean = clean.substring(0, 25);

            let code = clean;

            // Jika kode dasar belum pernah terdaftar sama sekali
            if (!existingCodeUnits.has(code)) {
                existingCodeUnits.set(code, cleanSatuan);
                return code;
            }

            // Kode dasar sudah terdaftar, cek apakah satuannya berbeda
            const registeredUnit = existingCodeUnits.get(code);

            if (registeredUnit !== cleanSatuan) {
                // KODE SAMA TAPI BEDA SATUAN: Tambahkan unit satuan ke kodenya, contoh: BICYCLE-PARTS-HANGER(KGM)
                let unitCode = cleanSatuan ? `${clean}(${cleanSatuan})` : `${clean}-1`;
                let finalCode = unitCode;
                let seq = 1;
                while (existingCodeUnits.has(finalCode)) {
                    finalCode = cleanSatuan ? `${clean}(${cleanSatuan})-${seq}` : `${clean}-${seq}`;
                    seq++;
                }
                existingCodeUnits.set(finalCode, cleanSatuan);
                return finalCode;
            } else {
                // KODE SAMA DENGAN SATUAN SAMA: Beri nomor urut biasa (-1, -2, ...)
                let seq = 1;
                let finalCode = `${clean}-${seq}`;
                while (existingCodeUnits.has(finalCode)) {
                    seq++;
                    finalCode = `${clean}-${seq}`;
                }
                existingCodeUnits.set(finalCode, cleanSatuan);
                return finalCode;
            }
        }

        function validateDbImportState() {
            const alertBox = document.getElementById('dbImportValidationAlert');
            const alertMsg = document.getElementById('dbImportValidationMsg');
            const btn = document.getElementById('btnExecuteDbImport');

            const selected = dbImportCandidates.filter(it => it.selected);
            if (selected.length === 0) {
                alertBox.style.display = 'block';
                alertMsg.innerText = 'Pilih setidaknya 1 baris item untuk diimport.';
                btn.disabled = true;
                return false;
            }

            const badMinus = selected.filter(it => it.is_minus || it.kode_barang.trim() === '-' || it.kode_barang.trim() === '');
            if (badMinus.length > 0) {
                alertBox.style.display = 'block';
                alertMsg.innerHTML = `<strong>DILARANG KERAS:</strong> Terdapat <b>${badMinus.length} item</b> terpilih dengan Kode Barang bernilai <code>'-'</code> atau kosong! Klik tombol <b>'Auto-Kode untuk -'</b> atau isi kode barang baru sebelum melanjutkan.`;
                btn.disabled = true;
                return false;
            }

            const badKlas = selected.filter(it => !it.klas || it.klas.trim() === '' || it.klas.trim() === '-');
            if (badKlas.length > 0) {
                alertBox.style.display = 'block';
                alertMsg.innerHTML = `<strong>KLASIFIKASI WAJIB:</strong> Terdapat <b>${badKlas.length} item</b> terpilih yang belum memiliki Klasifikasi (KLAS)! Gunakan fitur <b>'Set Default KLAS'</b> atau pilih klasifikasi pada masing-masing baris.`;
                btn.disabled = true;
                return false;
            }

            // Validasi: Cek perbedaan satuan dengan Master atau antar item terpilih
            const conflicts = checkDiffUnitConflicts();
            if (conflicts.length > 0) {
                alertBox.style.display = 'block';
                alertMsg.innerHTML = `<strong>PERHATIAN - BEDA SATUAN (${conflicts.length} ITEM):</strong> Terdapat kode barang yang sama dengan Master tetapi satuannya berbeda (misal: <code>${conflicts[0].kode}</code>). Anda dapat mengklik tombol <button type="button" class="ant-btn ant-btn-sm" style="background:#722ed1; color:#fff; border-color:#722ed1; padding:0 6px;" onclick="autoResolveDiffUnits(true)"><i class="fa-solid fa-wand-magic-sparkles"></i> Otomatisasi Beda Satuan</button> atau sistem akan menawarkan konfirmasi otomatisasi saat tombol Simpan ditekan.`;
                // Biarkan tombol aktif agar memicu dialog konfirmasi otomatisasi saat diklik
                btn.disabled = false;
                return true;
            }

            alertBox.style.display = 'none';
            btn.disabled = false;
            return true;
        }

        async function executeDbImport(isAutoRetry = false) {
            if (!validateDbImportState()) return;

            // Periksa apakah masih ada item dengan bentrok satuan
            const conflicts = checkDiffUnitConflicts();
            if (conflicts.length > 0 && !isAutoRetry) {
                const sampleList = conflicts.slice(0, 3).map(c => `<li><b>${c.kode}</b>: ${c.reason} &rarr; Diusulkan: <code>${c.kode}(${c.satuan})</code></li>`).join('');
                const extraNote = conflicts.length > 3 ? `<li>...dan ${conflicts.length - 3} item lainnya.</li>` : '';

                const confirmAuto = await Swal.fire({
                    title: 'Tawaran Otomatisasi Kode Barang',
                    html: `<div style="text-align:left; font-size:12px;">` +
                          `<p>Ditemukan <b>${conflicts.length} item</b> yang kodenya sama dengan Master Barang tetapi memiliki <b>satuan yang berbeda</b>:</p>` +
                          `<ul style="padding-left:18px; margin-bottom:12px; color:var(--text-muted);">${sampleList}${extraNote}</ul>` +
                          `<p>Di Master Data CEISA, satu kode barang wajib memiliki 1 satuan unik. Apakah Anda ingin sistem <b>mengotomatiskan penamaan kode barang</b> (menambahkan pembeda satuan) dan langsung melanjutkan import?</p>` +
                          `</div>`,
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonColor: '#722ed1',
                    cancelButtonColor: '#6c757d',
                    confirmButtonText: '<i class="fa-solid fa-wand-magic-sparkles"></i> Ya, Otomatiskan &amp; Simpan',
                    cancelButtonText: 'Batal (Edit Manual)'
                });

                if (confirmAuto.isConfirmed) {
                    autoResolveDiffUnits(false);
                    return executeDbImport(true);
                } else {
                    return;
                }
            }

            const selectedItems = dbImportCandidates.filter(it => it.selected);
            const btn = document.getElementById('btnExecuteDbImport');
            btn.disabled = true;
            btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Menyimpan ke Master Data...';

            const fd = new FormData();
            fd.append('action', 'save_imported_materials');
            fd.append('items', JSON.stringify(selectedItems));
            fd.append('auto_resolve_diff_unit', '1');

            try {
                const res = await fetch('material.php', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.status === 'OK') {
                    Swal.fire({
                        icon: 'success',
                        title: 'Import Master Data Berhasil!',
                        html: json.message,
                        confirmButtonText: 'OK'
                    });
                    closeModal('modalDbImport');
                    loadData();
                } else {
                    // Jika gagal karena bentrok satuan yang belum tercover
                    if (json.message && json.message.toLowerCase().includes('dilarang mengubah satuan')) {
                        const offerRetry = await Swal.fire({
                            title: 'Tawaran Otomatisasi Kode Barang',
                            html: `<div style="text-align:left; font-size:12px;">${json.message}<br><br>Apakah Anda ingin sistem <b>mengotomatiskan kode barang dengan menambahkan akhiran satuan</b> dan langsung mencoba menyimpan kembali?</div>`,
                            icon: 'warning',
                            showCancelButton: true,
                            confirmButtonColor: '#722ed1',
                            confirmButtonText: '<i class="fa-solid fa-wand-magic-sparkles"></i> Ya, Otomatiskan &amp; Simpan',
                            cancelButtonText: 'Batal'
                        });
                        if (offerRetry.isConfirmed) {
                            autoResolveDiffUnits(false);
                            return executeDbImport(true);
                        }
                    } else {
                        Swal.fire('Gagal Import', json.message, 'error');
                    }
                }
            } catch (err) {
                Swal.fire('Error Server', err.message, 'error');
            } finally {
                btn.disabled = false;
                btn.innerHTML = '<i class="fa-solid fa-cloud-arrow-down"></i> Proses Import ke Master Data';
            }
        }

        // -------------------------------------------------------------
        // APPROVAL WORKFLOW PENGELOLAAN KODE BARANG & MAPPING SUPPLIER
        // -------------------------------------------------------------
        let approvalDataList = [];
        let selectedApprTarget = null;
        let searchApprDebounce = null;

        function openApprovalModal() {
            document.getElementById('modalApproval').style.display = 'flex';
            loadApprovalList();
        }

        async function loadApprovalList() {
            const status = document.getElementById('approvalStatusFilter').value;
            const q = document.getElementById('approvalSearchInput').value.trim();
            const tb = document.getElementById('approvalTableBody');
            tb.innerHTML = '<tr><td colspan="12" style="text-align:center; padding:20px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memuat antrian persetujuan...</td></tr>';

            try {
                const res = await fetch(`material.php?action=approval_list&status_filter=${encodeURIComponent(status)}&q=${encodeURIComponent(q)}`);
                const json = await res.json();
                if (json.status === 'OK') {
                    approvalDataList = json.data || [];
                    renderApprovalTable();
                    updateApprovalBadge();
                } else {
                    tb.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:15px; color:#ff4d4f;">Gagal memuat: ${escapeHtml(json.message)}</td></tr>`;
                }
            } catch (err) {
                tb.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:15px; color:#ff4d4f;">Error koneksi: ${escapeHtml(err.message)}</td></tr>`;
            }
        }

        function renderApprovalTable() {
            const tb = document.getElementById('approvalTableBody');
            if (approvalDataList.length === 0) {
                tb.innerHTML = '<tr><td colspan="12" style="text-align:center; padding:25px; color:var(--text-muted);">Tidak ada permohonan persetujuan kode barang pada filter ini.</td></tr>';
                return;
            }

            let html = '';
            approvalDataList.forEach((it, i) => {
                let statusBadge = '';
                if (it.status === 'PENDING') {
                    statusBadge = '<span class="badge" style="background:#fff7e6; color:#d46b08; border:1px solid #ffd591; padding:2px 6px; border-radius:2px; font-weight:700;"><i class="fa-solid fa-clock"></i> PENDING</span>';
                } else if (it.status === 'APPROVED') {
                    statusBadge = '<span class="badge" style="background:#f6ffed; color:#389e0d; border:1px solid #b7eb8f; padding:2px 6px; border-radius:2px; font-weight:700;"><i class="fa-solid fa-check"></i> APPROVED</span>';
                } else {
                    statusBadge = '<span class="badge" style="background:#fff1f0; color:#cf1322; border:1px solid #ffa39e; padding:2px 6px; border-radius:2px; font-weight:700;"><i class="fa-solid fa-xmark"></i> REJECTED</span>';
                }

                let tipeBadge = it.tipe_pengajuan === 'MAPPING_SUPPLIER'
                    ? '<span class="badge" style="background:#e6f7ff; color:#096dd9; border:1px solid #91d5ff; padding:1px 5px; font-size:9px;">MAPPING</span>'
                    : '<span class="badge" style="background:#f9f0ff; color:#722ed1; border:1px solid #d3adf7; padding:1px 5px; font-size:9px;">KODE BARU</span>';

                let actionBtns = '';
                if (it.status === 'PENDING') {
                    actionBtns = `
                        <div style="display:flex; gap:4px; justify-content:center;">
                            <button type="button" class="ant-btn ant-btn-sm" style="background:#389e0d; color:#fff; border-color:#389e0d; padding:0 6px;" title="Verifikasi & Setujui Kode Baru" onclick="openApproveReview(${it.id})">
                                <i class="fa-solid fa-check"></i> Setujui
                            </button>
                            <button type="button" class="ant-btn ant-btn-sm" style="background:#096dd9; color:#fff; border-color:#096dd9; padding:0 6px;" title="Alihkan / Map ke Kode Existing" onclick="openMapExistingReview(${it.id})">
                                <i class="fa-solid fa-link"></i> Map
                            </button>
                            <button type="button" class="ant-btn ant-btn-sm" style="background:#ff4d4f; color:#fff; border-color:#ff4d4f; padding:0 5px;" title="Tolak Pengajuan" onclick="rejectApproval(${it.id})">
                                <i class="fa-solid fa-xmark"></i>
                            </button>
                        </div>
                    `;
                } else {
                    const by = it.approved_by ? `<div style="font-size:9px; color:var(--text-muted); margin-top:2px;">Oleh: ${escapeHtml(it.approved_by)}</div>` : '';
                    actionBtns = `<span style="font-size:9.5px; color:var(--text-muted);">${escapeHtml(it.approval_notes || '-')}${by}</span>`;
                }

                html += `
                    <tr>
                        <td style="text-align:center; color:var(--text-muted);">${i + 1}</td>
                        <td style="white-space:nowrap;">${escapeHtml(it.requested_at)}</td>
                        <td style="text-align:center;">${tipeBadge}</td>
                        <td style="font-family:monospace;">${escapeHtml(it.nomor_aju || '-')}</td>
                        <td style="font-family:monospace; font-weight:700; color:#cf1322;">${escapeHtml(it.kode_supplier)}</td>
                        <td style="font-family:monospace; font-weight:700; color:#096dd9;">${escapeHtml(it.kode_internal)}</td>
                        <td style="max-width:200px;" class="text-truncate" title="${escapeHtml(it.uraian)}">${escapeHtml(it.uraian)}</td>
                        <td><span class="badge" style="background:var(--bg-base); border:1px solid var(--border-color); padding:1px 5px;">${escapeHtml(it.klas || '-')}</span></td>
                        <td style="text-align:center;">${escapeHtml(it.satuan || 'PCE')}</td>
                        <td>
                            <div><b>${escapeHtml(it.requested_by || 'PIC')}</b></div>
                            <div style="font-size:9px; color:var(--text-muted);">${escapeHtml(it.alasan || '-')}</div>
                        </td>
                        <td style="text-align:center;">${statusBadge}</td>
                        <td>${actionBtns}</td>
                    </tr>
                `;
            });
            tb.innerHTML = html;
        }

        function openApproveReview(id) {
            const item = approvalDataList.find(x => parseInt(x.id) === parseInt(id));
            if (!item) return;

            document.getElementById('revApprId').value = item.id;
            document.getElementById('revSuppCode').value = item.kode_supplier;
            document.getElementById('revIntCode').value = item.kode_internal;
            document.getElementById('revUraian').value = item.uraian;
            document.getElementById('revKlas').value = item.klas || 'Raw Materials';
            document.getElementById('revSatuan').value = item.satuan || 'PCE';
            document.getElementById('revHs').value = item.pos_tarif || '';
            document.getElementById('revModel').value = item.model || '';
            document.getElementById('revNotes').value = 'Disetujui & diverifikasi Admin Inventory';

            document.getElementById('modalApprovalReview').style.display = 'flex';
        }

        async function submitApproveReview() {
            const id = document.getElementById('revApprId').value;
            const intCode = document.getElementById('revIntCode').value.trim();
            const uraian = document.getElementById('revUraian').value.trim();
            const klas = document.getElementById('revKlas').value;
            const satuan = document.getElementById('revSatuan').value.trim();
            const hs = document.getElementById('revHs').value.trim();
            const model = document.getElementById('revModel').value.trim();
            const notes = document.getElementById('revNotes').value.trim();

            if (!intCode || !uraian || !klas) {
                Swal.fire('Data Tidak Lengkap', 'Kode Internal, Uraian Barang, dan Klasifikasi wajib diisi!', 'warning');
                return;
            }

            const btn = document.getElementById('btnSubmitApprove');
            btn.disabled = true;
            btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Menyimpan...';

            const fd = new FormData();
            fd.append('action', 'approval_approve');
            fd.append('id', id);
            fd.append('kode_internal', intCode);
            fd.append('uraian', uraian);
            fd.append('klas', klas);
            fd.append('satuan', satuan);
            fd.append('pos_tarif', hs);
            fd.append('model', model);
            fd.append('notes', notes);

            try {
                const res = await fetch('material.php', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.status === 'OK') {
                    Swal.fire('Persetujuan Berhasil', json.message, 'success');
                    closeModal('modalApprovalReview');
                    loadApprovalList();
                    loadData();
                } else {
                    Swal.fire('Gagal Menyetujui', json.message, 'error');
                }
            } catch (err) {
                Swal.fire('Error', err.message, 'error');
            } finally {
                btn.disabled = false;
                btn.innerHTML = '<i class="fa-solid fa-floppy-disk"></i> Setujui &amp; Daftarkan ke Master Data';
            }
        }

        function openMapExistingReview(id) {
            const item = approvalDataList.find(x => parseInt(x.id) === parseInt(id));
            if (!item) return;

            document.getElementById('mapApprId').value = item.id;
            document.getElementById('mapApprSuppCode').innerText = item.kode_supplier;
            document.getElementById('mapApprSearch').value = '';
            document.getElementById('mapApprSearchResults').innerHTML = '<div style="padding:10px; text-align:center; color:var(--text-muted);">Ketik untuk mencari master barang...</div>';
            document.getElementById('mapApprSelectedBox').style.display = 'none';
            document.getElementById('btnSubmitApprMap').disabled = true;
            selectedApprTarget = null;

            document.getElementById('modalApprovalMap').style.display = 'flex';
            setTimeout(() => document.getElementById('mapApprSearch').focus(), 300);
        }

        function debounceApprSearch(val) {
            clearTimeout(searchApprDebounce);
            searchApprDebounce = setTimeout(() => searchExistingForApproval(val), 300);
        }

        async function searchExistingForApproval(keyword) {
            keyword = keyword.trim();
            const container = document.getElementById('mapApprSearchResults');
            if (keyword.length < 1) {
                container.innerHTML = '<div style="padding:10px; text-align:center; color:var(--text-muted);">Ketik untuk mencari master barang...</div>';
                return;
            }

            container.innerHTML = '<div style="padding:10px; text-align:center; color:var(--primary);"><i class="fa-solid fa-spinner fa-spin"></i> Mencari...</div>';

            try {
                const res = await fetch(`material.php?action=approval_search_existing&q=${encodeURIComponent(keyword)}`);
                const json = await res.json();
                if (json.status === 'OK' && json.items && json.items.length > 0) {
                    let html = '<div style="display:flex; flex-direction:column; gap:4px;">';
                    json.items.forEach(it => {
                        html += `
                            <div style="display:flex; justify-content:space-between; align-items:center; background:var(--bg-card); border:1px solid var(--border-color); padding:5px 8px; border-radius:3px; cursor:pointer;" onclick="selectTargetForApprovalMap('${escapeHtml(it.KODE_BARANG)}', '${escapeJs(it.URAIAN)}')">
                                <div>
                                    <strong style="font-family:monospace; color:#096dd9;">${escapeHtml(it.KODE_BARANG)}</strong>
                                    <span style="margin-left:6px; color:var(--text-main);">${escapeHtml(it.URAIAN)}</span>
                                </div>
                                <div style="display:flex; gap:6px; align-items:center;">
                                    <span class="badge" style="background:var(--bg-base); font-size:9px;">${escapeHtml(it.KLAS || '-')}</span>
                                    <button type="button" class="ant-btn ant-btn-sm ant-btn-primary">Pilih</button>
                                </div>
                            </div>
                        `;
                    });
                    html += '</div>';
                    container.innerHTML = html;
                } else {
                    container.innerHTML = '<div style="padding:10px; text-align:center; color:#ff4d4f;">Tidak ditemukan barang yang sesuai.</div>';
                }
            } catch (err) {
                container.innerHTML = `<div style="padding:10px; text-align:center; color:#ff4d4f;">Error: ${escapeHtml(err.message)}</div>`;
            }
        }

        function selectTargetForApprovalMap(code, desc) {
            selectedApprTarget = { code, desc };
            document.getElementById('mapApprSelectedCode').innerText = code;
            document.getElementById('mapApprSelectedDesc').innerText = desc;
            document.getElementById('mapApprSelectedBox').style.display = 'block';
            document.getElementById('btnSubmitApprMap').disabled = false;
        }

        async function submitApprovalMap() {
            if (!selectedApprTarget) return;

            const id = document.getElementById('mapApprId').value;
            const notes = document.getElementById('mapApprNotes').value.trim();

            const btn = document.getElementById('btnSubmitApprMap');
            btn.disabled = true;
            btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Menyimpan...';

            const fd = new FormData();
            fd.append('action', 'approval_map_existing');
            fd.append('id', id);
            fd.append('target_code', selectedApprTarget.code);
            fd.append('notes', notes);

            try {
                const res = await fetch('material.php', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.status === 'OK') {
                    Swal.fire('Pemetaan Berhasil', json.message, 'success');
                    closeModal('modalApprovalMap');
                    loadApprovalList();
                    loadData();
                } else {
                    Swal.fire('Gagal Memetakan', json.message, 'error');
                }
            } catch (err) {
                Swal.fire('Error', err.message, 'error');
            } finally {
                btn.disabled = false;
                btn.innerHTML = '<i class="fa-solid fa-link"></i> Simpan Pemetaan &amp; Setujui';
            }
        }

        async function rejectApproval(id) {
            const { value: reason } = await Swal.fire({
                title: 'Tolak Pengajuan Kode Barang?',
                input: 'textarea',
                inputLabel: 'Alasan Penolakan:',
                inputPlaceholder: 'Tuliskan alasan penolakan untuk pemohon...',
                showCancelButton: true,
                confirmButtonColor: '#ff4d4f',
                confirmButtonText: 'Tolak Pengajuan',
                cancelButtonText: 'Batal',
                inputValidator: (val) => {
                    if (!val || !val.trim()) return 'Alasan penolakan wajib diisi!';
                }
            });

            if (!reason) return;

            const fd = new FormData();
            fd.append('action', 'approval_reject');
            fd.append('id', id);
            fd.append('notes', reason.trim());

            try {
                const res = await fetch('material.php', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.status === 'OK') {
                    Swal.fire('Ditolak', json.message, 'info');
                    loadApprovalList();
                } else {
                    Swal.fire('Gagal', json.message, 'error');
                }
            } catch (e) {
                Swal.fire('Error', e.message, 'error');
            }
        }

        window._auditAlertsLoaded = false;

        async function loadAuditAlertsIfNeeded(force = false) {
            if (isFastModeActive()) return;
            if (window._auditAlertsLoaded && !force) return;
            try {
                const plantEl = document.getElementById('filterPlant');
                const plant = plantEl ? (plantEl.value || 'ALL') : 'ALL';
                const res = await fetch(`material.php?action=get_audit_alerts&cmp_id=${encodeURIComponent(plant)}`);
                const json = await res.json();
                if (!json || json.status !== 'OK') return;
                window._auditAlertsLoaded = true;

                const invKlas = Number(json.invalid_klas || 0);
                const diffSat = Number(json.diff_satuan || 0);
                const invSat  = Number(json.invalid_satuan || 0);
                const appr    = Number(json.pending_approval || 0);

                const setCnt = (id, val) => { const el = document.getElementById(id); if (el) el.innerText = val; };
                const setShow = (id, show, disp = 'flex') => { const el = document.getElementById(id); if (el) el.style.display = show ? disp : 'none'; };

                setCnt('badgePendingApproval', appr);
                setShow('badgePendingApproval', appr > 0, 'inline-block');
                setCnt('cntPendingApprovalBanner', appr);
                setCnt('cntPendingApprovalBtn', appr);
                setShow('alertBannerPendingApproval', appr > 0);

                setCnt('badgeInvalidKlas', invKlas);
                setShow('badgeInvalidKlas', invKlas > 0, 'inline-block');
                setCnt('cntInvalidKlasBanner', invKlas);
                setShow('alertBannerInvalidKlas', invKlas > 0);

                setCnt('badgeDiffSatuan', diffSat);
                setShow('badgeDiffSatuan', diffSat > 0, 'inline-block');
                setCnt('cntDiffSatuanBanner', diffSat);
                setCnt('cntDiffSatuanBtn', diffSat);
                setShow('alertBannerDiffSatuan', diffSat > 0);

                setCnt('badgeInvalidSatuan', invSat);
                setShow('badgeInvalidSatuan', invSat > 0, 'inline-block');
                setCnt('cntInvalidSatuanBanner', invSat);
                setCnt('cntInvalidSatuanBtn', invSat);
                setShow('alertBannerInvalidSatuan', invSat > 0);
            } catch (e) {}
        }

        async function updateApprovalBadge() {
            try {
                const res = await fetch('material.php?action=get_pending_approvals_count');
                const json = await res.json();
                if (json.status === 'OK') {
                    const badge = document.getElementById('badgePendingApproval');
                    if (badge) {
                        badge.innerText = json.count;
                        badge.style.display = json.count > 0 ? 'inline-block' : 'none';
                    }
                }
            } catch (e) {}
        }

        function applyCurrentTheme(th) {
            if (!th) {
                var urlParams = new URLSearchParams(window.location.search);
                th = urlParams.get('theme') || localStorage.getItem('ceisa_theme') || 'light';
            }
            if (th !== 'light' && th !== 'dark') th = 'light';
            document.documentElement.setAttribute('data-theme', th);
            document.documentElement.style.colorScheme = th;
            if (document.body) document.body.setAttribute('data-theme', th);
        }
        applyCurrentTheme();

        window.addEventListener('message', function(e) {
            if (e.data && e.data.type === 'SET_THEME') {
                applyCurrentTheme(e.data.theme);
            }
        });

        function initMaterialPage() {
            window._initCalled = true;
            const urlParams = new URLSearchParams(window.location.search);
            const initKlas = urlParams.get('klas');
            if (initKlas) {
                const sel = document.getElementById('filterKlas');
                if (sel) {
                    for (let i = 0; i < sel.options.length; i++) {
                        if (isMatchingKlas(sel.options[i].value, initKlas)) {
                            sel.selectedIndex = i;
                            break;
                        }
                    }
                }
            }

            const initDeptParam = urlParams.get('lokasi') || urlParams.get('dept');
            let resolvedDept = '';
            if (initDeptParam !== null && initDeptParam !== '') {
                resolvedDept = initDeptParam;
            } else if (SAVED_SERVER_DEPT_MAT) {
                resolvedDept = SAVED_SERVER_DEPT_MAT;
            } else {
                try {
                    resolvedDept = localStorage.getItem('ceisa_last_dept_mat_' + SESSION_USER_KEY) || '';
                } catch (e) {}
            }
            if (resolvedDept) {
                const selDept = document.getElementById('filterLokasi');
                if (selDept) selDept.value = resolvedDept;
                syncDeptBadgeActive(resolvedDept);
            }

            try {
                if (localStorage.getItem('material_dept_bar_minimized') === '1') {
                    toggleDeptKpiBar(true);
                }
                const chkStockDec = document.getElementById('chkShowStockDecimal');
                if (chkStockDec) {
                    chkStockDec.checked = (localStorage.getItem('material_stock_show_decimals') === '1');
                }
                const chkKode2 = document.getElementById('chkShowKode2');
                if (chkKode2) {
                    chkKode2.checked = (localStorage.getItem(MATERIAL_SHOW_KODE2_KEY) === '1');
                }
                const chkFast = document.getElementById('chkFastMode');
                if (chkFast) {
                    const fastParam = urlParams.get('fast');
                    if (fastParam === '1' || fastParam === '0') {
                        chkFast.checked = (fastParam === '1');
                        localStorage.setItem(FAST_MODE_STORAGE_KEY, chkFast.checked ? '1' : '0');
                        localStorage.setItem('material_fast_mode', chkFast.checked ? '1' : '0');
                    } else {
                        const savedV3 = localStorage.getItem(FAST_MODE_STORAGE_KEY);
                        chkFast.checked = (savedV3 === '1');
                    }
                    syncFastModeUI();
                }
            } catch (e) {}

            const initView = (urlParams.get('view') || 'distinct').toLowerCase();
            if (initView === 'distinct' || initView === 'stock') {
                switchMaterialView(initView);
            } else {
                switchMaterialView('standard');
            }
            const elModalKode = document.getElementById('modalKode');
            if (elModalKode) {
                elModalKode.addEventListener('input', function() {
                    if (this.value.includes('"') || this.value.includes('`')) {
                        this.value = this.value.replace(/["`]/g, '');
                    }
                });
                elModalKode.addEventListener('blur', function() {
                    this.value = this.value.replace(/["`]/g, '').trim();
                });
            }
            const elModalKode2 = document.getElementById('modalKode2');
            if (elModalKode2) {
                elModalKode2.addEventListener('input', function() {
                    if (this.value.includes('"') || this.value.includes('`')) {
                        this.value = this.value.replace(/["`]/g, '');
                    }
                });
                elModalKode2.addEventListener('blur', function() {
                    this.value = this.value.replace(/["`]/g, '').trim();
                });
            }

            const initAktifParam = urlParams.get('aktif');
            if (initAktifParam !== null) {
                const elAktif = document.getElementById('filterAktif');
                const normAktif = initAktifParam.trim().toUpperCase();
                if (elAktif) {
                    elAktif.value = (normAktif === 'ALL' || normAktif === '') ? '' : (normAktif === 'N' ? 'N' : 'Y');
                }
            }

            if (!isFastModeActive()) {
                updateApprovalBadge();
            }
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initMaterialPage);
        } else {
            initMaterialPage();
        }
    </script>
</body>
</html>
