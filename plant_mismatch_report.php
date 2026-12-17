<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
ini_set('memory_limit', '768M');
set_time_limit(180);

require_once __DIR__ . '/koneksi.php';

if (!isset($koneksi) || !($koneksi instanceof mysqli)) {
    die("Koneksi database gagal.");
}

$sessionCmpId = trim($_GET['cmp_id'] ?? ($_SESSION['cmp_id'] ?? 'FRM-1'));
$embedded     = isset($_GET['embedded']) ? 1 : 0;
$isAdmin      = (isset($_GET['admin']) && $_GET['admin'] == '1') || (($_SESSION['role'] ?? '') === 'admin') || (($_SESSION['username'] ?? '') === 'dp');
$todayDate    = date('Y-m-d'); // Tanggal tarikan hari ini (2026-12-06 saat ini)

// Bebaskan lock file sesi PHP segera agar menu/tab lain tidak ikut terkunci saat scan berjalan
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// Helper: Deteksi Plant dengan aturan KETAT Address-First lalu SKEP Fallback
function pmDetectByAddressOnly($text) {
    $t = strtoupper(trim((string)$text));
    if ($t === '') return '';
    // PDPLB terlebih dahulu (karena sama-sama di MM2100)
    if (preg_match('/BLOK\s*O\b|O-?1-?2\b|PDPLB|PUSAT\s*LOGISTIK\s*BERIKAT|\bPLB\b/i', $t)) {
        return 'PDPLB';
    }
    // FRM-3 (Delta Silicon VI / Ramin / G6A / G64)
    if (preg_match('/\bRAMIN\b|BLOK\s*G\s*6\s*[A4]|\bG6[A4]\b|\bG-6[A4]\b|SILICON\s*(VI|6)\b|\bDS\s*(VI|6)\b/i', $t)) {
        return 'FRM-3';
    }
    // FRM-2 (Delta Silicon 5 / Kenari / 08B-09A / 088-09A)
    if (preg_match('/\bKENARI\b|08[B8]-?09A|BLOK\s*G5\b|SILICON\s*(5|V)\b|\bDS\s*(5|V)\b/i', $t)) {
        return 'FRM-2';
    }
    // FRM-1 (MM2100 Sulawesi Blok M No 33-34)
    if (preg_match('/\bSULAWESI\b|BLOK\s*M\b|M-?33\b|33\s*-\s*34/i', $t)) {
        return 'FRM-1';
    }
    return '';
}

function pmDetectBySkepOnly($text) {
    $t = strtoupper(trim((string)$text));
    if ($t === '') return '';
    if (strpos($t, '770') !== false) return 'FRM-3';
    if (strpos($t, '2739') !== false) return 'FRM-2';
    if (strpos($t, '1027') !== false) return 'PDPLB';
    if (strpos($t, '774') !== false) return 'FRM-1';
    return '';
}

function pmResolveEntityPlant($aju, $bc, $ab, $curCmp, $ents) {
    $bcNorm = strtoupper(trim((string)$bc));
    $abNorm = strtoupper(trim((string)$ab));
    $isBc27Like = in_array($bcNorm, ['27', '27IN', '26', '62', '261', '262'], true);

    // Filter kandidat entitas PT FRAMAS INDONESIA sesuai arah & jenis dokumen pabean
    $framasEnts = [];
    foreach ($ents as $e) {
        $nm = strtoupper((string)($e['nama_entitas'] ?? ''));
        if (strpos($nm, 'FRAMAS') === false) continue;
        $kd = trim((string)($e['kode_entitas'] ?? ''));
        if ($isBc27Like) {
            if ($abNorm === 'A') {
                // Pemasukan BC 27: hanya entitas Penerima TPB (kode_entitas = 8)
                if ($kd !== '8') continue;
            } else {
                // Pengeluaran BC 27: hanya Pengusaha / Pemilik TPB asal (kode_entitas 3, 7, 5)
                if (!in_array($kd, ['3', '7', '5'], true)) continue;
            }
        }
        $framasEnts[] = $e;
    }

    // Urutkan prioritas kode_entitas (Pengusaha 3 > Importir 1 > Pemilik 7 > Penerima 8 > lainnya)
    $rolePriority = ['3' => 100, '1' => 90, '7' => 80, '8' => 70, '5' => 60, '11' => 50];
    $scoreEnt = function($e) use ($rolePriority, $curCmp) {
        $kd = trim((string)($e['kode_entitas'] ?? ''));
        $score = $rolePriority[$kd] ?? 10;
        if (strtoupper(trim($e['cmp_id'] ?? '')) === $curCmp) $score += 5;
        return -$score;
    };

    if (!empty($framasEnts)) {
        usort($framasEnts, function($a, $b) use ($scoreEnt) { return $scoreEnt($a) <=> $scoreEnt($b); });
        // 1. Address-first
        foreach ($framasEnts as $e) {
            $p = pmDetectByAddressOnly($e['alamat_entitas'] ?? '');
            if ($p !== '') {
                return [
                    'plant'  => $p,
                    'source' => 'Alamat Entitas [' . ($e['kode_entitas'] ?? '-') . ']',
                    'text'   => $e['alamat_entitas'] ?? ''
                ];
            }
        }
        // 2. SKEP fallback
        foreach ($framasEnts as $e) {
            $p = pmDetectBySkepOnly($e['nomor_ijin_entitas'] ?? '');
            if ($p !== '') {
                return [
                    'plant'  => $p,
                    'source' => 'No. Ijin SKEP [' . ($e['kode_entitas'] ?? '-') . ']',
                    'text'   => ($e['nomor_ijin_entitas'] ?? '') . ' | ' . ($e['alamat_entitas'] ?? '')
                ];
            }
        }
        // 3. Generic MM2100 address fallback (jika tidak ada SKEP 1027/774)
        foreach ($framasEnts as $e) {
            $addr = strtoupper((string)($e['alamat_entitas'] ?? ''));
            if (strpos($addr, 'MM2100') !== false || strpos($addr, 'MM 2100') !== false) {
                return [
                    'plant'  => 'FRM-1',
                    'source' => 'Alamat MM2100 [' . ($e['kode_entitas'] ?? '-') . ']',
                    'text'   => $e['alamat_entitas'] ?? ''
                ];
            }
        }
    }

    return ['plant' => '', 'source' => '-', 'text' => ''];
}

// =========================================================================
// AJAX HANDLERS (READ-ONLY)
// =========================================================================
$action = $_REQUEST['action'] ?? '';

if ($action === 'scan') {
    @ini_set('display_errors', '0');
    if (php_sapi_name() !== 'cli' && !ob_get_level()) ob_start('ob_gzhandler');
    header('Content-Type: application/json; charset=utf-8');

    $scope        = $_GET['scope'] ?? '2024_2026'; // 2024_2026 | today_only | all
    $filterCmp    = strtoupper(trim($_GET['cmp_id'] ?? ''));
    $filterTarget = strtoupper(trim($_GET['target_cmp'] ?? ''));
    $filterPeriod = $_GET['period_tag'] ?? 'all'; // all | today | legacy
    $search       = trim($_GET['search'] ?? '');

    $whereParts = ["NOMOR_AJU IS NOT NULL", "NOMOR_AJU != ''"];
    if ($filterCmp !== '' && $filterCmp !== 'ALL') {
        $whereParts[] = "cmp_id = '" . $koneksi->real_escape_string($filterCmp) . "'";
    }
    if ($scope === '2024_2026') {
        $whereParts[] = "(TANGGAL_DAFTAR >= '2024-01-01' OR (CRT_DT REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}' AND CRT_DT >= '2024-01-01'))";
    } elseif ($scope === 'today_only') {
        $escToday = $koneksi->real_escape_string($todayDate);
        $whereParts[] = "(CRT_DT LIKE '$escToday%' OR NOMOR_AJU IN (SELECT nomor_aju FROM bc_ceisa_aju_posted WHERE DATE(waktu) >= '$escToday'))";
    }
    $whereSql = implode(' AND ', $whereParts);

    // Ambil daftar AJU yang ditarik hari ini dari bc_ceisa_aju_posted
    $postedTodayMap = [];
    $qPosted = $koneksi->query("SELECT cmp_id, nomor_aju, MAX(waktu) AS waktu FROM bc_ceisa_aju_posted WHERE DATE(waktu) >= '$todayDate' GROUP BY cmp_id, nomor_aju");
    if ($qPosted) {
        while ($rp = $qPosted->fetch_assoc()) {
            $postedTodayMap[strtoupper(trim($rp['cmp_id'])) . '|' . trim($rp['nomor_aju'])] = $rp['waktu'];
        }
    }

    // Agregasi AJU di bc_1ab2
    $sqlAb2 = "
        SELECT
            cmp_id,
            NOMOR_AJU,
            MAX(BC) AS BC,
            MAX(AB) AS AB,
            MAX(NOMOR_DAFTAR) AS NOMOR_DAFTAR,
            MAX(TANGGAL_DAFTAR) AS TANGGAL_DAFTAR,
            MAX(NAMA_BS) AS NAMA_BS,
            MAX(CRT_DT) AS CRT_DT,
            MAX(CRT_USER) AS CRT_USER,
            COUNT(*) AS row_cnt,
            SUM(IFNULL(QTY, 0)) AS total_qty
        FROM bc_1ab2
        WHERE $whereSql
        GROUP BY cmp_id, NOMOR_AJU
        ORDER BY TANGGAL_DAFTAR DESC, NOMOR_AJU DESC
    ";
    $resAb2 = $koneksi->query($sqlAb2);
    $ab2Groups = [];
    $ajuList   = [];
    if ($resAb2) {
        while ($r = $resAb2->fetch_assoc()) {
            $ab2Groups[] = $r;
            $ajuList[$r['NOMOR_AJU']] = true;
        }
    }
    $uniqueAjus = array_keys($ajuList);

    // Ambil bc_ceisa_entitas secara batch
    $entitasByAju = [];
    if (!empty($uniqueAjus)) {
        foreach (array_chunk($uniqueAjus, 1200) as $chunk) {
            $inList = implode(',', array_map(function($a) use ($koneksi) {
                return "'" . $koneksi->real_escape_string($a) . "'";
            }, $chunk));
            $qEnt = $koneksi->query("
                SELECT cmp_id, nomor_aju, kode_entitas, nama_entitas, alamat_entitas, nomor_ijin_entitas
                FROM bc_ceisa_entitas
                WHERE nomor_aju IN ($inList)
                  AND nama_entitas LIKE '%FRAMAS%'
            ");
            if ($qEnt) {
                while ($e = $qEnt->fetch_assoc()) {
                    $entitasByAju[$e['nomor_aju']][] = $e;
                }
            }
        }
    }

    // Deteksi duplikat Non-BC27 lintas plant di bc_1ab2 (2 langkah: index scan -> detail)
    $duplicates = [];
    $dupAjuSet  = [];
    $dupAjusOnly = [];
    $qDupIdx = $koneksi->query("
        SELECT NOMOR_AJU
        FROM bc_1ab2
        WHERE NOMOR_AJU IS NOT NULL AND NOMOR_AJU != ''
          AND BC NOT IN ('27','27IN','26','62')
        GROUP BY NOMOR_AJU
        HAVING COUNT(DISTINCT cmp_id) > 1
    ");
    if ($qDupIdx) {
        while ($di = $qDupIdx->fetch_row()) {
            $dupAjusOnly[] = "'" . $koneksi->real_escape_string($di[0]) . "'";
        }
    }
    if (!empty($dupAjusOnly)) {
        $qDupAb2 = $koneksi->query("
            SELECT
                NOMOR_AJU,
                GROUP_CONCAT(DISTINCT cmp_id ORDER BY cmp_id SEPARATOR ', ') AS plants,
                GROUP_CONCAT(DISTINCT BC ORDER BY BC SEPARATOR ', ') AS bcs,
                GROUP_CONCAT(DISTINCT AB ORDER BY AB SEPARATOR ', ') AS abs,
                MIN(TANGGAL_DAFTAR) AS tgl_daftar,
                MAX(NAMA_BS) AS nama_bs,
                COUNT(DISTINCT cmp_id) AS plant_cnt,
                COUNT(*) AS row_cnt
            FROM bc_1ab2
            WHERE NOMOR_AJU IN (" . implode(',', $dupAjusOnly) . ")
              AND BC NOT IN ('27','27IN','26','62')
            GROUP BY NOMOR_AJU
            ORDER BY tgl_daftar DESC, NOMOR_AJU DESC
        ");
        if ($qDupAb2) {
            while ($d = $qDupAb2->fetch_assoc()) {
                $dupAjuSet[$d['NOMOR_AJU']] = true;
                $duplicates[] = [
                    'table_src'  => 'bc_1ab2',
                    'nomor_aju'  => $d['NOMOR_AJU'],
                    'plants'     => $d['plants'],
                    'bcs'        => $d['bcs'],
                    'abs'        => $d['abs'],
                    'tgl_daftar' => $d['tgl_daftar'],
                    'nama_bs'    => $d['nama_bs'],
                    'plant_cnt'  => (int)$d['plant_cnt'],
                    'row_cnt'    => (int)$d['row_cnt']
                ];
            }
        }
    }

    $dupHdrCnt = 0;
    $qDupHdr = $koneksi->query("
        SELECT
            nomor_aju,
            GROUP_CONCAT(DISTINCT cmp_id ORDER BY cmp_id SEPARATOR ', ') AS plants,
            GROUP_CONCAT(DISTINCT kode_dokumen ORDER BY kode_dokumen SEPARATOR ', ') AS bcs,
            MIN(tanggal_daftar) AS tgl_daftar,
            COUNT(DISTINCT cmp_id) AS plant_cnt,
            COUNT(*) AS row_cnt
        FROM bc_ceisa_header
        WHERE nomor_aju IS NOT NULL AND nomor_aju != ''
          AND kode_dokumen NOT IN ('27','26')
        GROUP BY nomor_aju
        HAVING plant_cnt > 1
        ORDER BY tgl_daftar DESC, nomor_aju DESC
    ");
    if ($qDupHdr) {
        while ($d = $qDupHdr->fetch_assoc()) {
            $dupHdrCnt++;
            $duplicates[] = [
                'table_src'  => 'bc_ceisa_header',
                'nomor_aju'  => $d['nomor_aju'],
                'plants'     => $d['plants'],
                'bcs'        => $d['bcs'],
                'abs'        => '-',
                'tgl_daftar' => $d['tgl_daftar'],
                'nama_bs'    => '(Header CEISA)',
                'plant_cnt'  => (int)$d['plant_cnt'],
                'row_cnt'    => (int)$d['row_cnt']
            ];
        }
    }

    // Evaluasi seluruh AJU
    $plantKeys = ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'];
    $matrix = [];
    foreach ($plantKeys as $rp) {
        foreach ($plantKeys as $cp) $matrix[$rp][$cp] = 0;
    }

    $dirStats = []; // key: "$cur->$tgt"
    $summary = [
        'total_scanned'       => count($ab2Groups),
        'total_valid'         => 0,
        'total_unresolved'    => 0,
        'total_mismatch'      => 0,
        'today_total'         => 0,
        'today_mismatch'      => 0,
        'today_frm2_total'    => 0,
        'today_frm2_mismatch' => 0,
        'legacy_mismatch'     => 0,
        'dup_ab2_cnt'         => count($dupAjuSet),
        'dup_hdr_cnt'         => $dupHdrCnt,
        'today_date'          => $todayDate
    ];

    $mismatches = [];
    $searchLower = strtolower($search);

    foreach ($ab2Groups as $g) {
        $cur = strtoupper(trim($g['cmp_id']));
        $aju = trim($g['NOMOR_AJU']);
        $postedWaktu = $postedTodayMap[$cur . '|' . $aju] ?? '';
        $crtDtStr = trim((string)$g['CRT_DT']);
        $isToday = ($postedWaktu !== '' || (preg_match('/^\d{4}-\d{2}-\d{2}/', $crtDtStr) && substr($crtDtStr, 0, 10) >= $todayDate));

        if ($isToday) {
            $summary['today_total']++;
            if ($cur === 'FRM-2') $summary['today_frm2_total']++;
        }

        $ents = $entitasByAju[$aju] ?? [];
        $res = pmResolveEntityPlant($aju, $g['BC'], $g['AB'], $cur, $ents);
        $tgt = $res['plant'];

        if ($tgt === '') {
            $summary['total_unresolved']++;
            continue;
        }

        $isMis = ($tgt !== $cur && in_array($cur, $plantKeys, true) && in_array($tgt, $plantKeys, true));
        if (!$isMis) {
            $summary['total_valid']++;
            continue;
        }

        $summary['total_mismatch']++;
        if ($isToday) {
            $summary['today_mismatch']++;
            if ($cur === 'FRM-2' || $tgt === 'FRM-2') $summary['today_frm2_mismatch']++;
        } else {
            $summary['legacy_mismatch']++;
        }

        if (isset($matrix[$cur][$tgt])) {
            $matrix[$cur][$tgt]++;
        }

        $dirKey = "$cur->$tgt";
        if (!isset($dirStats[$dirKey])) {
            $dirStats[$dirKey] = [
                'from_plant' => $cur,
                'to_plant'   => $tgt,
                'today_cnt'  => 0,
                'legacy_cnt' => 0,
                'total_ajus' => 0,
                'total_rows' => 0,
                'sample_ajus'=> []
            ];
        }
        if ($isToday) $dirStats[$dirKey]['today_cnt']++;
        else $dirStats[$dirKey]['legacy_cnt']++;
        $dirStats[$dirKey]['total_ajus']++;
        $dirStats[$dirKey]['total_rows'] += (int)$g['row_cnt'];
        if (count($dirStats[$dirKey]['sample_ajus']) < 4) {
            $dirStats[$dirKey]['sample_ajus'][] = $aju . ' (BC ' . $g['BC'] . ')';
        }

        // Terapkan filter grid
        if ($filterTarget !== '' && $tgt !== $filterTarget) continue;
        if ($filterPeriod === 'today' && !$isToday) continue;
        if ($filterPeriod === 'legacy' && $isToday) continue;
        if ($searchLower !== '') {
            $hay = strtolower($aju . ' ' . $g['NOMOR_DAFTAR'] . ' ' . $g['NAMA_BS'] . ' ' . $res['text'] . ' ' . $g['BC']);
            if (strpos($hay, $searchLower) === false) continue;
        }

        $mismatches[] = [
            'cmp_id'         => $cur,
            'target_plant'   => $tgt,
            'nomor_aju'      => $aju,
            'bc'             => $g['BC'],
            'ab'             => $g['AB'],
            'nomor_daftar'   => $g['NOMOR_DAFTAR'],
            'tanggal_daftar' => $g['TANGGAL_DAFTAR'],
            'nama_bs'        => $g['NAMA_BS'],
            'crt_dt'         => $g['CRT_DT'],
            'crt_user'       => $g['CRT_USER'],
            'waktu_posted'   => $postedWaktu,
            'is_today'       => $isToday,
            'row_cnt'        => (int)$g['row_cnt'],
            'total_qty'      => round((float)$g['total_qty'], 2),
            'matched_source' => $res['source'],
            'matched_text'   => $res['text'],
            'is_cross_dup'   => isset($dupAjuSet[$aju])
        ];
    }

    usort($dirStats, function($a, $b) {
        return $b['total_ajus'] <=> $a['total_ajus'];
    });

    echo json_encode([
        'status'     => 'ok',
        'summary'    => $summary,
        'matrix'     => $matrix,
        'directions' => array_values($dirStats),
        'mismatches' => $mismatches,
        'duplicates' => $duplicates
    ]);
    exit;
}

if ($action === 'aju_preview') {
    header('Content-Type: application/json; charset=utf-8');
    $aju = trim($_GET['nomor_aju'] ?? '');
    if ($aju === '') {
        echo json_encode(['status' => 'error', 'message' => 'Nomor AJU kosong']);
        exit;
    }
    $escAju = $koneksi->real_escape_string($aju);

    $ab2Summary = [];
    $r1 = $koneksi->query("SELECT cmp_id, BC, AB, NOMOR_DAFTAR, TANGGAL_DAFTAR, CRT_DT, CRT_USER, COUNT(*) AS row_cnt, SUM(IFNULL(QTY,0)) AS total_qty FROM bc_1ab2 WHERE NOMOR_AJU = '$escAju' GROUP BY cmp_id, BC, AB, NOMOR_DAFTAR, TANGGAL_DAFTAR, CRT_DT, CRT_USER ORDER BY cmp_id");
    if ($r1) while ($row = $r1->fetch_assoc()) $ab2Summary[] = $row;

    $ab2Items = [];
    $r2 = $koneksi->query("SELECT cmp_id, SERI_BARANG, KODE_BARANG, URAIAN, KLAS, UNIT, QTY, NAMA_BS FROM bc_1ab2 WHERE NOMOR_AJU = '$escAju' ORDER BY cmp_id, SERI_BARANG LIMIT 60");
    if ($r2) while ($row = $r2->fetch_assoc()) $ab2Items[] = $row;

    $entitas = [];
    $r3 = $koneksi->query("SELECT cmp_id, kode_entitas, nama_entitas, alamat_entitas, nomor_ijin_entitas FROM bc_ceisa_entitas WHERE nomor_aju = '$escAju' ORDER BY cmp_id, kode_entitas");
    if ($r3) while ($row = $r3->fetch_assoc()) $entitas[] = $row;

    $headers = [];
    $r4 = $koneksi->query("SELECT cmp_id, kode_dokumen, nomor_daftar, tanggal_daftar, tanggal_pernyataan FROM bc_ceisa_header WHERE nomor_aju = '$escAju' ORDER BY cmp_id");
    if ($r4) while ($row = $r4->fetch_assoc()) $headers[] = $row;

    echo json_encode([
        'status'      => 'ok',
        'nomor_aju'   => $aju,
        'ab2_summary' => $ab2Summary,
        'ab2_items'   => $ab2Items,
        'entitas'     => $entitas,
        'headers'     => $headers
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="id" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laporan Audit Ketidaksesuaian Plant (Read-Only)</title>
    <link rel="stylesheet" href="/assets/fontawesome/css/all.min.css">
    <script src="/assets/xlsx.full.min.js"></script>
    <style>
        :root {
            --primary: #1890ff;
            --primary-hover: #40a9ff;
            --danger: #ff4d4f;
            --warning: #faad14;
            --success: #52c41a;
            --bg-base: #f5f7fa;
            --bg-card: #ffffff;
            --text-main: #262626;
            --text-muted: #595959;
            --border-color: #d9d9d9;
            --table-hover: #f0f5ff;
            --table-head-bg: #fafafa;
        }
        [data-theme="dark"] {
            --bg-base: #141414;
            --bg-card: #1f1f1f;
            --text-main: #e8e8e8;
            --text-muted: #a6a6a6;
            --border-color: #303030;
            --table-hover: rgba(24, 144, 255, 0.12);
            --table-head-bg: #262626;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 8px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
            font-size: 11px;
            background: var(--bg-base);
            color: var(--text-main);
        }
        .ant-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 3px;
            padding: 8px 10px;
        }
        .ant-card-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            padding-bottom: 7px;
            margin-bottom: 7px;
            border-bottom: 1px solid var(--border-color);
        }
        .ant-card-title {
            font-size: 13px;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 7px;
            flex-wrap: wrap;
        }
        .ant-toolbar { display: flex; gap: 5px; align-items: center; flex-wrap: wrap; }
        .ant-btn {
            display: inline-flex; align-items: center; gap: 4px;
            height: 24px; padding: 0 8px; font-size: 10.5px; font-weight: 500;
            border: 1px solid var(--border-color); border-radius: 2px;
            background: var(--bg-card); color: var(--text-main); cursor: pointer;
        }
        .ant-btn:hover { border-color: var(--primary); color: var(--primary); }
        .ant-btn-primary { background: var(--primary); border-color: var(--primary); color: #fff !important; }
        .ant-btn-primary:hover { background: var(--primary-hover); }
        .ro-banner {
            background: rgba(24, 144, 255, 0.08);
            border: 1px solid rgba(24, 144, 255, 0.3);
            border-radius: 2px;
            padding: 5px 9px;
            margin-bottom: 7px;
            font-size: 10.5px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
        }
        .kpi-container { display: flex; gap: 6px; margin-bottom: 7px; flex-wrap: wrap; }
        .kpi-badge {
            background: var(--bg-base); border: 1px solid var(--border-color);
            border-radius: 3px; padding: 4px 9px; cursor: pointer;
            display: inline-flex; flex-direction: column; min-width: 110px;
            transition: all .15s;
        }
        .kpi-badge:hover { border-color: var(--primary); }
        .kpi-badge.active { border-color: var(--primary); box-shadow: 0 0 0 1px var(--primary); background: rgba(24,144,255,0.09); }
        .kpi-title { font-size: 9px; color: var(--text-muted); font-weight: 600; text-transform: uppercase; }
        .kpi-val { font-size: 13px; font-weight: 700; margin-top: 1px; }

        .filter-panel {
            background: var(--bg-base); border: 1px solid var(--border-color);
            border-radius: 2px; padding: 5px 8px; margin-bottom: 7px;
            display: flex; align-items: center; gap: 8px; flex-wrap: wrap;
        }
        .filter-item { display: flex; align-items: center; gap: 4px; }
        .filter-item label { font-size: 9.5px; font-weight: 600; color: var(--text-muted); text-transform: uppercase; }
        .form-control {
            height: 23px; padding: 1px 6px; font-size: 10.5px;
            border: 1px solid var(--border-color); border-radius: 2px;
            background: var(--bg-card); color: var(--text-main); outline: none;
        }

        .grid-2col { display: grid; grid-template-columns: 1.05fr 1fr; gap: 8px; margin-bottom: 8px; }
        @media (max-width: 960px) { .grid-2col { grid-template-columns: 1fr; } }
        .panel-box {
            border: 1px solid var(--border-color); border-radius: 3px;
            padding: 6px 8px; background: var(--bg-card);
        }
        .panel-title { font-size: 11px; font-weight: 700; margin-bottom: 5px; display: flex; justify-content: space-between; align-items: center; }

        .matrix-table, .ant-table { width: 100%; border-collapse: collapse; font-size: 10px; }
        .matrix-table th, .matrix-table td { border: 1px solid var(--border-color); padding: 4px 6px; text-align: center; }
        .matrix-table th { background: var(--table-head-bg); font-weight: 600; }
        .matrix-cell-mismatch { background: rgba(255,77,79,0.11); color: #cf1322; font-weight: 700; cursor: pointer; }
        .matrix-cell-mismatch:hover { background: rgba(255,77,79,0.22); text-decoration: underline; }
        [data-theme="dark"] .matrix-cell-mismatch { color: #ff7875; }
        .matrix-cell-zero { color: var(--text-muted); opacity: 0.45; }

        .subtabs { display: flex; gap: 4px; border-bottom: 1px solid var(--border-color); margin-bottom: 6px; }
        .subtab-btn {
            padding: 5px 10px; font-size: 10.5px; font-weight: 600; cursor: pointer;
            border: 1px solid transparent; border-bottom: none; border-radius: 3px 3px 0 0;
            background: transparent; color: var(--text-muted);
        }
        .subtab-btn.active {
            background: var(--bg-card); color: var(--primary);
            border-color: var(--border-color); margin-bottom: -1px; padding-bottom: 6px;
        }
        .table-responsive {
            max-height: calc(100vh - 340px); min-height: 220px; overflow: auto;
            border: 1px solid var(--border-color); border-radius: 2px;
        }
        .ant-table th {
            position: sticky; top: 0; background: var(--table-head-bg);
            border-bottom: 1px solid var(--border-color); padding: 5px 6px;
            font-weight: 600; text-align: left; white-space: nowrap; z-index: 2;
        }
        .ant-table td { padding: 4px 6px; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        .ant-table tbody tr:hover td { background: var(--table-hover); }

        .ant-tag {
            display: inline-block; padding: 1px 5px; font-size: 9.5px; font-weight: 600;
            border-radius: 2px; border: 1px solid transparent; white-space: nowrap;
        }
        .ant-tag-blue { background: rgba(24,144,255,0.12); color: #096dd9; border-color: rgba(24,144,255,0.3); }
        .ant-tag-green { background: rgba(82,196,26,0.12); color: #389e0d; border-color: rgba(82,196,26,0.3); }
        .ant-tag-red { background: rgba(255,77,79,0.12); color: #cf1322; border-color: rgba(255,77,79,0.3); }
        .ant-tag-gold { background: rgba(250,173,20,0.12); color: #d48806; border-color: rgba(250,173,20,0.3); }
        .ant-tag-purple { background: rgba(114,46,209,0.12); color: #531dab; border-color: rgba(114,46,209,0.3); }
        [data-theme="dark"] .ant-tag-blue { color: #69c0ff; }
        [data-theme="dark"] .ant-tag-green { color: #95de64; }
        [data-theme="dark"] .ant-tag-red { color: #ff7875; }
        [data-theme="dark"] .ant-tag-gold { color: #ffd666; }

        .aju-link { color: var(--primary); font-family: monospace; font-weight: 600; cursor: pointer; text-decoration: underline; }
        .modal-backdrop {
            display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.5);
            z-index: 9999; align-items: center; justify-content: center; padding: 14px;
        }
        .modal-backdrop.open { display: flex; }
        .modal-box {
            background: var(--bg-card); color: var(--text-main); border: 1px solid var(--border-color);
            border-radius: 4px; width: 100%; max-width: 960px; max-height: 88vh;
            display: flex; flex-direction: column; overflow: hidden;
        }
        .modal-head {
            padding: 8px 12px; border-bottom: 1px solid var(--border-color);
            display: flex; justify-content: space-between; align-items: center; font-weight: 700; font-size: 12px;
        }
        .modal-body { padding: 10px 12px; overflow: auto; font-size: 10.5px; }

        /* PURE-CSS ANIMATED LOADER */
        @keyframes pmr-spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }
        @keyframes pmr-sweep { 0% { transform: translateX(-100%); } 50% { transform: translateX(60%); } 100% { transform: translateX(220%); } }
        .pmr-loader-box {
            display: none; align-items: center; gap: 12px;
            background: rgba(24, 144, 255, 0.08); border: 1px solid rgba(24, 144, 255, 0.35);
            border-radius: 3px; padding: 8px 12px; margin-bottom: 7px;
        }
        .pmr-loader-box.active { display: flex; }
        .pmr-spinner {
            width: 20px; height: 20px; flex-shrink: 0;
            border: 3px solid rgba(24, 144, 255, 0.22); border-top-color: var(--primary);
            border-radius: 50%; animation: pmr-spin 0.75s linear infinite;
        }
        .pmr-spinner-sm {
            display: inline-block; width: 11px; height: 11px; vertical-align: middle; margin-right: 5px;
            border: 2px solid rgba(24, 144, 255, 0.25); border-top-color: var(--primary);
            border-radius: 50%; animation: pmr-spin 0.7s linear infinite;
        }
        .pmr-progress-track { width: 100%; height: 4px; background: rgba(24, 144, 255, 0.16); border-radius: 99px; overflow: hidden; margin-top: 4px; }
        .pmr-progress-bar { width: 45%; height: 100%; background: linear-gradient(90deg, #1890ff, #40a9ff, #1890ff); border-radius: 99px; animation: pmr-sweep 1.3s ease-in-out infinite; }

        @media print {
            body { background: #fff; padding: 0; font-size: 8.5pt; color: #000; }
            .no-print { display: none !important; }
            .table-responsive { max-height: none !important; overflow: visible !important; }
            .ant-table th, .ant-table td { border: 1px solid #999 !important; font-size: 8pt !important; }
        }
    </style>
</head>
<body>

<div class="ant-card">
    <div class="ant-card-head">
        <div class="ant-card-title">
            <i class="fa-solid fa-magnifying-glass-chart" style="color:var(--primary);"></i>
            <span data-i18n="title">Laporan Audit Ketidaksesuaian Lokasi Plant (Read-Only)</span>
            <span class="ant-tag ant-tag-blue" data-i18n="badge_ro">MODE VERIFIKASI &bull; TANPA UBAH DATA</span>
        </div>
        <div class="ant-toolbar no-print">
            <button type="button" class="ant-btn" onclick="switchLang()" id="btnLang" title="Switch Language">
                <i class="fa-solid fa-language"></i> <span id="lblLang">ID / EN</span>
            </button>
            <button type="button" class="ant-btn" onclick="toggleTheme()">
                <i class="fa-solid fa-circle-half-stroke"></i> <span data-i18n="btn_theme">Tema</span>
            </button>
            <button type="button" class="ant-btn" onclick="exportExcel()">
                <i class="fa-solid fa-file-excel" style="color:#107c41;"></i> <span data-i18n="btn_excel">Ekspor Excel</span>
            </button>
            <button type="button" class="ant-btn" onclick="window.print()">
                <i class="fa-solid fa-print" style="color:#1890ff;"></i> <span data-i18n="btn_print">Cetak</span>
            </button>
            <button type="button" class="ant-btn ant-btn-primary" id="btnScanPmr" onclick="loadScan()">
                &#x21BB; <span data-i18n="btn_rescan">Scan Ulang</span>
            </button>
        </div>
    </div>

    <div id="pmrLoaderBox" class="pmr-loader-box no-print active">
        <div class="pmr-spinner"></div>
        <div style="flex:1; min-width:0;">
            <div style="display:flex; justify-content:space-between; align-items:center; gap:8px;">
                <span style="font-weight:700; font-size:11px; color:var(--primary);" id="lblPmrLoad">Sedang memindai bc_1ab2 &amp; mencocokkan alamat entitas di bc_ceisa_entitas...</span>
                <span style="font-size:10.5px; font-weight:700; font-family:monospace;" id="lblPmrTimer">0.0 dtk</span>
            </div>
            <div class="pmr-progress-track"><div class="pmr-progress-bar"></div></div>
        </div>
    </div>

    <div class="ro-banner">
        <div>
            <i class="fa-solid fa-shield-halved" style="color:var(--primary);"></i>
            <span data-i18n="ro_desc">Laporan ini membandingkan <b>cmp_id penyimpanan di bc_1ab2</b> dengan <b>alamat entitas &amp; nomor SKEP di bc_ceisa_entitas</b> (aturan Address-First + SKEP fallback) untuk memastikan tarikan H2H hari ini &amp; data historis bersih sebelum eksekusi pemindahan.</span>
        </div>
        <div id="scanTimestamp" style="font-size:9.5px; color:var(--text-muted);"></div>
    </div>

    <!-- KPI CARDS -->
    <div class="kpi-container">
        <div class="kpi-badge active" id="kpiAll" onclick="setPeriodFilter('all', this)">
            <span class="kpi-title" data-i18n="kpi_scanned">AJU bc_1ab2 Dipindai</span>
            <span class="kpi-val" id="valScanned">-</span>
        </div>
        <div class="kpi-badge" id="kpiValid" onclick="setPeriodFilter('all', this)">
            <span class="kpi-title" data-i18n="kpi_valid">Lokasi Plant Sesuai</span>
            <span class="kpi-val" style="color:var(--success);" id="valValid">-</span>
        </div>
        <div class="kpi-badge" id="kpiToday" onclick="setPeriodFilter('today', this)">
            <span class="kpi-title" data-i18n="kpi_today_mis">Tarikan Hari Ini (<?= htmlspecialchars($todayDate) ?>)</span>
            <span class="kpi-val" style="color:var(--warning);" id="valTodayMis">-</span>
        </div>
        <div class="kpi-badge" onclick="filterToFrm2Today()">
            <span class="kpi-title" data-i18n="kpi_frm2">Kebocoran FRM-2 Hari Ini</span>
            <span class="kpi-val" style="color:var(--success);" id="valFrm2Today">-</span>
        </div>
        <div class="kpi-badge" id="kpiLegacy" onclick="setPeriodFilter('legacy', this)">
            <span class="kpi-title" data-i18n="kpi_legacy_mis">Data Lama Salah Plant</span>
            <span class="kpi-val" style="color:var(--danger);" id="valLegacyMis">-</span>
        </div>
        <div class="kpi-badge" onclick="switchSubTab('dups')">
            <span class="kpi-title" data-i18n="kpi_dups">Duplikat Non-BC27 Lintas Plant</span>
            <span class="kpi-val" style="color:#722ed1;" id="valDups">-</span>
        </div>
    </div>

    <!-- FILTER BAR -->
    <div class="filter-panel no-print">
        <div class="filter-item">
            <label data-i18n="lbl_scope">Cakupan Data:</label>
            <select class="form-control" id="selScope" onchange="loadScan()">
                <option value="2024_2026">Data 2024 – 2026 &amp; Hari Ini (Disarankan)</option>
                <option value="today_only">Hanya Tarikan Hari Ini (<?= htmlspecialchars($todayDate) ?>)</option>
                <option value="all">Seluruh Tahun (Semua bc_1ab2)</option>
            </select>
        </div>
        <div class="filter-item">
            <label data-i18n="lbl_cur_plant">Plant Penyimpan:</label>
            <select class="form-control" id="selCurPlant" onchange="loadScan()">
                <option value="">Semua Plant</option>
                <option value="FRM-1">FRM-1</option>
                <option value="FRM-2">FRM-2</option>
                <option value="FRM-3">FRM-3</option>
                <option value="PDPLB">PDPLB</option>
            </select>
        </div>
        <div class="filter-item">
            <label data-i18n="lbl_tgt_plant">Plant Seharusnya:</label>
            <select class="form-control" id="selTgtPlant" onchange="applyClientFilter()">
                <option value="">Semua Plant Target</option>
                <option value="FRM-1">FRM-1</option>
                <option value="FRM-2">FRM-2</option>
                <option value="FRM-3">FRM-3</option>
                <option value="PDPLB">PDPLB</option>
            </select>
        </div>
        <div class="filter-item">
            <label data-i18n="lbl_search">Cari:</label>
            <input type="text" class="form-control" id="txtSearch" style="width:210px;" placeholder="Nomor AJU / No Daftar / Partner / Alamat..." onkeyup="if(event.key==='Enter') applyClientFilter();">
        </div>
        <button type="button" class="ant-btn ant-btn-primary" onclick="applyClientFilter()">
            <i class="fa-solid fa-filter"></i> <span data-i18n="btn_filter">Filter</span>
        </button>
        <button type="button" class="ant-btn" onclick="resetFilters()">
            <i class="fa-solid fa-eraser"></i> <span data-i18n="btn_reset">Reset</span>
        </button>
    </div>

    <!-- MATRIX & DIRECTION SUMMARY -->
    <div class="grid-2col">
        <div class="panel-box">
            <div class="panel-title">
                <span data-i18n="matrix_title">Matriks Silang Salah Plant (Klik Angka Merah untuk Filter)</span>
                <span style="font-size:9.5px; font-weight:normal; color:var(--text-muted);" data-i18n="matrix_sub">Baris = Saat Ini | Kolom = Seharusnya</span>
            </div>
            <table class="matrix-table" id="tblMatrix">
                <thead>
                    <tr>
                        <th data-i18n="mat_cur_tgt">Saat Ini \ Seharusnya</th>
                        <th>FRM-1</th><th>FRM-2</th><th>FRM-3</th><th>PDPLB</th>
                    </tr>
                </thead>
                <tbody id="matrixBody">
                    <tr><td colspan="5">Memuat...</td></tr>
                </tbody>
            </table>
        </div>
        <div class="panel-box">
            <div class="panel-title">
                <span data-i18n="dir_title">Ringkasan Arah Ketidaksesuaian</span>
                <span id="lblDirTotal" class="ant-tag ant-tag-red">0 arah</span>
            </div>
            <div style="max-height:135px; overflow:auto;">
                <table class="ant-table">
                    <thead>
                        <tr>
                            <th data-i18n="col_dir">Arah (Saat Ini &rarr; Seharusnya)</th>
                            <th data-i18n="col_today">Hari Ini</th>
                            <th data-i18n="col_legacy">Data Lama</th>
                            <th data-i18n="col_total_aju">Total AJU</th>
                            <th data-i18n="col_rows">Baris Item</th>
                        </tr>
                    </thead>
                    <tbody id="dirBody"></tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- SUBTABS -->
    <div class="subtabs no-print">
        <button type="button" class="subtab-btn active" id="tabBtnMismatch" onclick="switchSubTab('mismatch')">
            <i class="fa-solid fa-triangle-exclamation" style="color:var(--danger);"></i>
            <span data-i18n="tab_mismatch">Daftar AJU Salah Plant</span> (<span id="cntMismatchTab">0</span>)
        </button>
        <button type="button" class="subtab-btn" id="tabBtnDups" onclick="switchSubTab('dups')">
            <i class="fa-solid fa-clone" style="color:#722ed1;"></i>
            <span data-i18n="tab_dups">Duplikat Non-BC27 Lintas Plant</span> (<span id="cntDupsTab">0</span>)
        </button>
    </div>

    <!-- PANEL 1: MISMATCH LIST -->
    <div id="panelMismatch" class="table-responsive">
        <table class="ant-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th data-i18n="col_period">Periode</th>
                    <th data-i18n="col_aju">Nomor AJU (Klik Detail)</th>
                    <th>BC</th>
                    <th>AB</th>
                    <th data-i18n="col_cur">Saat Ini</th>
                    <th data-i18n="col_tgt">Seharusnya</th>
                    <th data-i18n="col_daftar">No / Tgl Daftar</th>
                    <th data-i18n="col_partner">Partner (NAMA_BS)</th>
                    <th data-i18n="col_rows_qty">Baris / Qty</th>
                    <th data-i18n="col_evidence">Dasar Entitas / Alamat / SKEP</th>
                    <th>CRT_DT / User</th>
                </tr>
            </thead>
            <tbody id="mismatchBody">
                <tr><td colspan="12" style="text-align:center; padding:18px;">Memuat data...</td></tr>
            </tbody>
        </table>
    </div>

    <!-- PANEL 2: DUPLICATES LIST -->
    <div id="panelDups" class="table-responsive" style="display:none;">
        <table class="ant-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th data-i18n="col_src_tbl">Tabel Sumber</th>
                    <th data-i18n="col_aju">Nomor AJU (Klik Detail)</th>
                    <th>BC</th>
                    <th>AB</th>
                    <th data-i18n="col_plants_dup">Plant Terdampak</th>
                    <th data-i18n="col_tgl">Tgl Daftar</th>
                    <th data-i18n="col_partner">Partner</th>
                    <th data-i18n="col_rows">Jml Baris</th>
                </tr>
            </thead>
            <tbody id="dupsBody">
                <tr><td colspan="9" style="text-align:center; padding:18px;">Memuat data...</td></tr>
            </tbody>
        </table>
    </div>
</div>

<!-- MODAL DETAIL AJU -->
<div class="modal-backdrop" id="modalAju" onclick="if(event.target===this) closeModal()">
    <div class="modal-box">
        <div class="modal-head">
            <span><i class="fa-solid fa-file-lines" style="color:var(--primary);"></i> <span data-i18n="modal_title">Inspeksi Entitas &amp; bc_1ab2:</span> <span id="mdlAjuCode" style="font-family:monospace;"></span></span>
            <button type="button" class="ant-btn" onclick="closeModal()">&times; <span data-i18n="btn_close">Tutup</span></button>
        </div>
        <div class="modal-body" id="mdlBody">Memuat...</div>
    </div>
</div>

<script>
let rawData = null;
let filteredMismatches = [];
let periodFilter = 'all'; // all | today | legacy
let activeSubTab = 'mismatch';
let curLang = localStorage.getItem('framas_lang') || 'id';

const I18N = {
    id: {
        title: 'Laporan Audit Ketidaksesuaian Lokasi Plant (Read-Only)',
        badge_ro: 'MODE VERIFIKASI \u2022 TANPA UBAH DATA',
        btn_theme: 'Tema', btn_excel: 'Ekspor Excel', btn_print: 'Cetak', btn_rescan: 'Scan Ulang',
        btn_filter: 'Filter', btn_reset: 'Reset', btn_close: 'Tutup',
        ro_desc: 'Laporan ini membandingkan <b>cmp_id penyimpanan di bc_1ab2</b> dengan <b>alamat entitas & nomor SKEP di bc_ceisa_entitas</b> (aturan Address-First + SKEP fallback) untuk memastikan tarikan H2H hari ini & data historis bersih sebelum eksekusi pemindahan.',
        kpi_scanned: 'AJU bc_1ab2 Dipindai', kpi_valid: 'Lokasi Plant Sesuai',
        kpi_today_mis: 'Salah Plant Tarikan Hari Ini', kpi_frm2: 'Kebocoran FRM-2 Hari Ini',
        kpi_legacy_mis: 'Data Lama Salah Plant', kpi_dups: 'Duplikat Non-BC27 Lintas Plant',
        lbl_scope: 'Cakupan Data:', lbl_cur_plant: 'Plant Penyimpan:', lbl_tgt_plant: 'Plant Seharusnya:', lbl_search: 'Cari:',
        matrix_title: 'Matriks Silang Salah Plant (Klik Angka Merah untuk Filter)',
        matrix_sub: 'Baris = Saat Ini | Kolom = Seharusnya', mat_cur_tgt: 'Saat Ini \\ Seharusnya',
        dir_title: 'Ringkasan Arah Ketidaksesuaian', col_dir: 'Arah (Saat Ini \u2192 Seharusnya)',
        col_today: 'Hari Ini', col_legacy: 'Data Lama', col_total_aju: 'Total AJU', col_rows: 'Baris Item',
        tab_mismatch: 'Daftar AJU Salah Plant', tab_dups: 'Duplikat Non-BC27 Lintas Plant',
        col_period: 'Periode', col_aju: 'Nomor AJU (Klik Detail)', col_cur: 'Saat Ini', col_tgt: 'Seharusnya',
        col_daftar: 'No / Tgl Daftar', col_partner: 'Partner (NAMA_BS)', col_rows_qty: 'Baris / Qty',
        col_evidence: 'Dasar Entitas / Alamat / SKEP', col_src_tbl: 'Tabel Sumber', col_plants_dup: 'Plant Terdampak',
        col_tgl: 'Tgl Daftar', modal_title: 'Inspeksi Entitas & bc_1ab2:'
    },
    en: {
        title: 'Plant Location Mismatch Audit Report (Read-Only)',
        badge_ro: 'VERIFICATION MODE \u2022 READ-ONLY',
        btn_theme: 'Theme', btn_excel: 'Export Excel', btn_print: 'Print', btn_rescan: 'Rescan',
        btn_filter: 'Filter', btn_reset: 'Reset', btn_close: 'Close',
        ro_desc: 'Compares <b>stored cmp_id in bc_1ab2</b> against <b>entity address & SKEP license in bc_ceisa_entitas</b> (Address-First + SKEP fallback) to verify today\'s H2H pulls & legacy records before executing any reassignment.',
        kpi_scanned: 'bc_1ab2 AJUs Scanned', kpi_valid: 'Matched Plant',
        kpi_today_mis: 'Today\'s Pull Mismatches', kpi_frm2: 'Today\'s FRM-2 Leaks',
        kpi_legacy_mis: 'Legacy Mismatches', kpi_dups: 'Cross-Plant Non-BC27 Duplicates',
        lbl_scope: 'Data Scope:', lbl_cur_plant: 'Stored Plant:', lbl_tgt_plant: 'Expected Plant:', lbl_search: 'Search:',
        matrix_title: 'Cross-Plant Mismatch Matrix (Click Red Count to Filter)',
        matrix_sub: 'Row = Current | Col = Expected', mat_cur_tgt: 'Current \\ Expected',
        dir_title: 'Mismatch Direction Summary', col_dir: 'Direction (Current \u2192 Expected)',
        col_today: 'Today', col_legacy: 'Legacy', col_total_aju: 'Total AJUs', col_rows: 'Item Rows',
        tab_mismatch: 'Wrong-Plant AJU List', tab_dups: 'Cross-Plant Non-BC27 Duplicates',
        col_period: 'Period', col_aju: 'AJU Number (Click Detail)', col_cur: 'Current', col_tgt: 'Expected',
        col_daftar: 'Reg No / Date', col_partner: 'Partner (NAMA_BS)', col_rows_qty: 'Rows / Qty',
        col_evidence: 'Entity / Address / SKEP Evidence', col_src_tbl: 'Source Table', col_plants_dup: 'Plants Affected',
        col_tgl: 'Reg Date', modal_title: 'Entity & bc_1ab2 Inspection:'
    }
};

function applyLang() {
    const dict = I18N[curLang] || I18N.id;
    document.querySelectorAll('[data-i18n]').forEach(el => {
        const k = el.getAttribute('data-i18n');
        if (dict[k]) el.innerHTML = dict[k];
    });
    document.getElementById('lblLang').textContent = curLang === 'id' ? 'ID \u2192 EN' : 'EN \u2192 ID';
}
function switchLang() {
    curLang = curLang === 'id' ? 'en' : 'id';
    localStorage.setItem('framas_lang', curLang);
    applyLang();
}
function toggleTheme() {
    const html = document.documentElement;
    const next = html.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
    html.setAttribute('data-theme', next);
    localStorage.setItem('framas_theme', next);
}
window.addEventListener('message', e => {
    if (e.data && e.data.type === 'SET_THEME') {
        document.documentElement.setAttribute('data-theme', e.data.theme === 'dark' ? 'dark' : 'light');
    }
});

function escHtml(s) {
    return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

let pmrTimerHandle = null;
let pmrStartTime = 0;

function loadScan() {
    const scope = document.getElementById('selScope').value;
    const curCmp = document.getElementById('selCurPlant').value;
    const lBox = document.getElementById('pmrLoaderBox');
    const lBtn = document.getElementById('btnScanPmr');
    if (lBox) lBox.classList.add('active');
    if (lBtn) lBtn.disabled = true;
    pmrStartTime = performance.now();
    if (pmrTimerHandle) clearInterval(pmrTimerHandle);
    pmrTimerHandle = setInterval(() => {
        const el = document.getElementById('lblPmrTimer');
        if (el) el.textContent = ((performance.now() - pmrStartTime) / 1000).toFixed(1) + ' dtk';
    }, 100);
    document.getElementById('mismatchBody').innerHTML = '<tr><td colspan="12" style="text-align:center; padding:20px;"><span class="pmr-spinner-sm"></span> Memindai bc_1ab2 &amp; bc_ceisa_entitas...</td></tr>';

    const params = new URLSearchParams({ action: 'scan', scope, cmp_id: curCmp });
    fetch('plant_mismatch_report.php?' + params.toString())
        .then(r => r.json())
        .then(res => {
            if (pmrTimerHandle) { clearInterval(pmrTimerHandle); pmrTimerHandle = null; }
            if (lBox) lBox.classList.remove('active');
            if (lBtn) lBtn.disabled = false;
            if (res.status !== 'ok') { alert('Gagal memuat audit.'); return; }
            rawData = res;
            renderSummaryAndMatrix();
            applyClientFilter();
            renderDuplicates();
            document.getElementById('scanTimestamp').textContent = 'Scan: ' + new Date().toLocaleTimeString() + ' (' + ((performance.now() - pmrStartTime)/1000).toFixed(1) + 's)';
        })
        .catch(err => {
            if (pmrTimerHandle) { clearInterval(pmrTimerHandle); pmrTimerHandle = null; }
            if (lBox) lBox.classList.remove('active');
            if (lBtn) lBtn.disabled = false;
            document.getElementById('mismatchBody').innerHTML = '<tr><td colspan="12" style="color:red; text-align:center;">Error: ' + escHtml(err.message) + '</td></tr>';
        });
}

function renderSummaryAndMatrix() {
    const s = rawData.summary;
    document.getElementById('valScanned').textContent = s.total_scanned.toLocaleString();
    document.getElementById('valValid').textContent = s.total_valid.toLocaleString();
    document.getElementById('valTodayMis').textContent = `${s.today_mismatch} / ${s.today_total}`;
    document.getElementById('valFrm2Today').textContent = `${s.today_frm2_mismatch} / ${s.today_frm2_total} bersih`;
    document.getElementById('valFrm2Today').style.color = s.today_frm2_mismatch > 0 ? 'var(--danger)' : 'var(--success)';
    document.getElementById('valLegacyMis').textContent = s.legacy_mismatch.toLocaleString();
    document.getElementById('valDups').textContent = `${s.dup_ab2_cnt} (ab2) / ${s.dup_hdr_cnt} (hdr)`;
    document.getElementById('cntDupsTab').textContent = rawData.duplicates.length;

    const plants = ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'];
    let mHtml = '';
    plants.forEach(rp => {
        mHtml += `<tr><th>${rp}</th>`;
        plants.forEach(cp => {
            const cnt = (rawData.matrix[rp] && rawData.matrix[rp][cp]) ? rawData.matrix[rp][cp] : 0;
            if (rp === cp) {
                mHtml += `<td class="matrix-cell-zero">&mdash;</td>`;
            } else if (cnt > 0) {
                mHtml += `<td class="matrix-cell-mismatch" onclick="filterByMatrix('${rp}','${cp}')">${cnt}</td>`;
            } else {
                mHtml += `<td class="matrix-cell-zero">0</td>`;
            }
        });
        mHtml += `</tr>`;
    });
    document.getElementById('matrixBody').innerHTML = mHtml;

    const dirs = rawData.directions || [];
    document.getElementById('lblDirTotal').textContent = dirs.length + ' arah';
    let dHtml = '';
    if (!dirs.length) {
        dHtml = '<tr><td colspan="5" style="text-align:center; color:var(--success); font-weight:600;">Tidak ada ketidaksesuaian!</td></tr>';
    } else {
        dirs.forEach(d => {
            dHtml += `<tr style="cursor:pointer;" onclick="filterByMatrix('${d.from_plant}','${d.to_plant}')">
                <td><span class="ant-tag ant-tag-red">${d.from_plant}</span> &rarr; <span class="ant-tag ant-tag-green">${d.to_plant}</span></td>
                <td>${d.today_cnt > 0 ? '<span class="ant-tag ant-tag-gold">'+d.today_cnt+'</span>' : '0'}</td>
                <td><b>${d.legacy_cnt}</b></td>
                <td><b>${d.total_ajus}</b></td>
                <td>${d.total_rows.toLocaleString()}</td>
            </tr>`;
        });
    }
    document.getElementById('dirBody').innerHTML = dHtml;
}

function setPeriodFilter(mode, el) {
    periodFilter = mode;
    document.querySelectorAll('.kpi-badge').forEach(b => b.classList.remove('active'));
    if (el) el.classList.add('active');
    switchSubTab('mismatch');
    applyClientFilter();
}

function filterToFrm2Today() {
    document.getElementById('selCurPlant').value = '';
    document.getElementById('selTgtPlant').value = 'FRM-2';
    periodFilter = 'today';
    switchSubTab('mismatch');
    applyClientFilter();
}

function filterByMatrix(fromP, toP) {
    // Jika selCurPlant masih kosong/beda, filter client-side saja agar tidak perlu rescan bila sudah Semua Plant
    if (document.getElementById('selCurPlant').value !== '' && document.getElementById('selCurPlant').value !== fromP) {
        document.getElementById('selCurPlant').value = '';
        loadScan();
        return;
    }
    document.getElementById('selTgtPlant').value = toP;
    periodFilter = 'all';
    switchSubTab('mismatch');
    applyClientFilter(fromP);
}

function resetFilters() {
    document.getElementById('selCurPlant').value = '';
    document.getElementById('selTgtPlant').value = '';
    document.getElementById('txtSearch').value = '';
    periodFilter = 'all';
    loadScan();
}

function applyClientFilter(forceFromPlant = '') {
    if (!rawData) return;
    const curSel = forceFromPlant || document.getElementById('selCurPlant').value;
    const tgtSel = document.getElementById('selTgtPlant').value;
    const q = document.getElementById('txtSearch').value.trim().toLowerCase();

    filteredMismatches = (rawData.mismatches || []).filter(m => {
        if (curSel && m.cmp_id !== curSel) return false;
        if (tgtSel && m.target_plant !== tgtSel) return false;
        if (periodFilter === 'today' && !m.is_today) return false;
        if (periodFilter === 'legacy' && m.is_today) return false;
        if (q) {
            const hay = `${m.nomor_aju} ${m.nomor_daftar} ${m.nama_bs} ${m.matched_text} ${m.bc} ${m.cmp_id} ${m.target_plant}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });

    document.getElementById('cntMismatchTab').textContent = filteredMismatches.length;
    let html = '';
    if (!filteredMismatches.length) {
        html = '<tr><td colspan="12" style="text-align:center; padding:18px; color:var(--text-muted);">Tidak ada data salah plant pada filter aktif.</td></tr>';
    } else {
        filteredMismatches.forEach((m, i) => {
            const perBadge = m.is_today
                ? '<span class="ant-tag ant-tag-gold">Hari Ini</span>'
                : '<span class="ant-tag ant-tag-purple">Historis</span>';
            const dupBadge = m.is_cross_dup ? ' <span class="ant-tag ant-tag-red" title="Duplikat Lintas Plant">DUP</span>' : '';
            html += `<tr>
                <td>${i+1}</td>
                <td>${perBadge}</td>
                <td><span class="aju-link" onclick="openAjuDetail('${escHtml(m.nomor_aju)}')">${escHtml(m.nomor_aju)}</span>${dupBadge}</td>
                <td><b>BC ${escHtml(m.bc)}</b></td>
                <td>${escHtml(m.ab)}</td>
                <td><span class="ant-tag ant-tag-red">${escHtml(m.cmp_id)}</span></td>
                <td><span class="ant-tag ant-tag-green">${escHtml(m.target_plant)}</span></td>
                <td>${escHtml(m.nomor_daftar)}<br><small style="color:var(--text-muted);">${escHtml(m.tanggal_daftar)}</small></td>
                <td>${escHtml(m.nama_bs)}</td>
                <td><b>${m.row_cnt}</b> brs<br><small>${Number(m.total_qty).toLocaleString()}</small></td>
                <td style="max-width:260px; white-space:normal;"><small><b>${escHtml(m.matched_source)}:</b> ${escHtml(m.matched_text)}</small></td>
                <td>${escHtml(m.crt_dt)}<br><small style="color:var(--text-muted);">${escHtml(m.crt_user)}</small></td>
            </tr>`;
        });
    }
    document.getElementById('mismatchBody').innerHTML = html;
}

function renderDuplicates() {
    const dups = rawData ? (rawData.duplicates || []) : [];
    let html = '';
    if (!dups.length) {
        html = '<tr><td colspan="9" style="text-align:center; padding:18px; color:var(--success);">Tidak ada duplikat Non-BC27 lintas plant.</td></tr>';
    } else {
        dups.forEach((d, i) => {
            const tagCls = d.table_src === 'bc_1ab2' ? 'ant-tag-red' : 'ant-tag-gold';
            html += `<tr>
                <td>${i+1}</td>
                <td><span class="ant-tag ${tagCls}">${escHtml(d.table_src)}</span></td>
                <td><span class="aju-link" onclick="openAjuDetail('${escHtml(d.nomor_aju)}')">${escHtml(d.nomor_aju)}</span></td>
                <td>BC ${escHtml(d.bcs)}</td>
                <td>${escHtml(d.abs)}</td>
                <td><b>${escHtml(d.plants)}</b> (${d.plant_cnt} plant)</td>
                <td>${escHtml(d.tgl_daftar)}</td>
                <td>${escHtml(d.nama_bs)}</td>
                <td><b>${d.row_cnt}</b></td>
            </tr>`;
        });
    }
    document.getElementById('dupsBody').innerHTML = html;
}

function switchSubTab(tab) {
    activeSubTab = tab;
    document.getElementById('tabBtnMismatch').classList.toggle('active', tab === 'mismatch');
    document.getElementById('tabBtnDups').classList.toggle('active', tab === 'dups');
    document.getElementById('panelMismatch').style.display = tab === 'mismatch' ? 'block' : 'none';
    document.getElementById('panelDups').style.display = tab === 'dups' ? 'block' : 'none';
}

function openAjuDetail(aju) {
    document.getElementById('mdlAjuCode').textContent = aju;
    document.getElementById('mdlBody').innerHTML = '<div style="padding:18px; text-align:center;"><i class="fa-solid fa-spinner fa-spin"></i> Mengambil data entitas &amp; bc_1ab2...</div>';
    document.getElementById('modalAju').classList.add('open');

    fetch('plant_mismatch_report.php?action=aju_preview&nomor_aju=' + encodeURIComponent(aju))
        .then(r => r.json())
        .then(res => {
            if (res.status !== 'ok') { document.getElementById('mdlBody').innerHTML = 'Gagal memuat detail.'; return; }
            let h = '<h4 style="margin:4px 0;">1. Lokasi Penyimpanan Saat Ini di bc_1ab2</h4>';
            h += '<table class="ant-table" style="margin-bottom:10px;"><thead><tr><th>Plant (cmp_id)</th><th>BC</th><th>AB</th><th>No / Tgl Daftar</th><th>CRT_DT / User</th><th>Baris / Qty</th></tr></thead><tbody>';
            res.ab2_summary.forEach(s => {
                h += `<tr><td><span class="ant-tag ant-tag-blue">${escHtml(s.cmp_id)}</span></td><td>${escHtml(s.BC)}</td><td>${escHtml(s.AB)}</td><td>${escHtml(s.NOMOR_DAFTAR)} (${escHtml(s.TANGGAL_DAFTAR)})</td><td>${escHtml(s.CRT_DT)} / ${escHtml(s.CRT_USER)}</td><td>${s.row_cnt} / ${Number(s.total_qty).toLocaleString()}</td></tr>`;
            });
            h += '</tbody></table>';

            h += '<h4 style="margin:6px 0 4px;">2. Data Entitas CEISA (bc_ceisa_entitas)</h4>';
            h += '<table class="ant-table" style="margin-bottom:10px;"><thead><tr><th>Plant Header</th><th>Kode Entitas</th><th>Nama Entitas</th><th>Alamat Entitas</th><th>Nomor Ijin (SKEP)</th></tr></thead><tbody>';
            if (!res.entitas.length) h += '<tr><td colspan="5">Tidak ada baris entitas di bc_ceisa_entitas.</td></tr>';
            res.entitas.forEach(e => {
                h += `<tr><td>${escHtml(e.cmp_id)}</td><td><b>${escHtml(e.kode_entitas)}</b></td><td>${escHtml(e.nama_entitas)}</td><td>${escHtml(e.alamat_entitas)}</td><td>${escHtml(e.nomor_ijin_entitas)}</td></tr>`;
            });
            h += '</tbody></table>';

            h += '<h4 style="margin:6px 0 4px;">3. Sampel Item Barang di bc_1ab2 (Maks. 60 baris)</h4>';
            h += '<table class="ant-table"><thead><tr><th>Plant</th><th>Seri</th><th>Kode Barang</th><th>Uraian</th><th>KLAS</th><th>Qty / Unit</th><th>Partner</th></tr></thead><tbody>';
            res.ab2_items.forEach(it => {
                h += `<tr><td>${escHtml(it.cmp_id)}</td><td>${it.SERI_BARANG}</td><td><b>${escHtml(it.KODE_BARANG)}</b></td><td>${escHtml(it.URAIAN)}</td><td>${escHtml(it.KLAS)}</td><td>${Number(it.QTY).toLocaleString()} ${escHtml(it.UNIT)}</td><td>${escHtml(it.NAMA_BS)}</td></tr>`;
            });
            h += '</tbody></table>';
            document.getElementById('mdlBody').innerHTML = h;
        });
}
function closeModal() { document.getElementById('modalAju').classList.remove('open'); }

function exportExcel() {
    if (!rawData || typeof XLSX === 'undefined') { alert('Data belum siap.'); return; }
    const wb = XLSX.utils.book_new();
    const dirs = (rawData.directions || []).map(d => ({
        'Plant Saat Ini': d.from_plant, 'Plant Seharusnya': d.to_plant,
        'Tarikan Hari Ini': d.today_cnt, 'Data Lama': d.legacy_cnt,
        'Total AJU': d.total_ajus, 'Total Baris Item': d.total_rows,
        'Contoh AJU': (d.sample_ajus || []).join('; ')
    }));
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(dirs.length ? dirs : [{'Info':'Bersih'}]), 'Ringkasan Arah');

    const mis = filteredMismatches.map((m, idx) => ({
        'No': idx + 1, 'Periode': m.is_today ? 'Hari Ini' : 'Historis',
        'Nomor AJU': m.nomor_aju, 'BC': m.bc, 'AB': m.ab,
        'Plant Saat Ini': m.cmp_id, 'Plant Seharusnya': m.target_plant,
        'No Daftar': m.nomor_daftar, 'Tgl Daftar': m.tanggal_daftar,
        'Partner': m.nama_bs, 'Jml Baris': m.row_cnt, 'Total Qty': m.total_qty,
        'Sumber Deteksi': m.matched_source, 'Bukti Alamat / SKEP': m.matched_text,
        'CRT_DT': m.crt_dt, 'CRT_USER': m.crt_user,
        'Duplikat Lintas Plant': m.is_cross_dup ? 'YA' : 'TIDAK'
    }));
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(mis.length ? mis : [{'Info':'Tidak ada mismatch'}]), 'Daftar Salah Plant');

    const dups = (rawData.duplicates || []).map((d, idx) => ({
        'No': idx + 1, 'Tabel Sumber': d.table_src, 'Nomor AJU': d.nomor_aju,
        'BC': d.bcs, 'AB': d.abs, 'Plant Terdampak': d.plants,
        'Tgl Daftar': d.tgl_daftar, 'Partner': d.nama_bs, 'Total Baris': d.row_cnt
    }));
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(dups.length ? dups : [{'Info':'Tidak ada duplikat'}]), 'Duplikat Lintas Plant');

    XLSX.writeFile(wb, 'Audit_Ketidaksesuaian_Plant_' + new Date().toISOString().slice(0,10) + '.xlsx');
}

document.addEventListener('DOMContentLoaded', () => {
    const savedTheme = localStorage.getItem('framas_theme');
    if (savedTheme) document.documentElement.setAttribute('data-theme', savedTheme);
    applyLang();
    loadScan();
});
</script>
</body>
</html>
