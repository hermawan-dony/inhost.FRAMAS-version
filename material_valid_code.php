<?php
/**
 * CEISA 4.0 - Report Validasi Kode Barang (Winline ERP Standard)
 * File: material_valid_code.php
 *
 * Aturan Validasi Kode Barang (bc_material):
 * 1. Scrap (KLAS Wastes / Scrap) -> Diabaikan dari evaluasi ketidaksesuaian.
 * 2. Awalan "FI..." -> FIX Kode Winline (Valid).
 * 3. Terdaftar di doge_wh..v_WinlineMaterialsList (MaterialCode) -> Raw Material - Winline (Valid).
 * 4. Awalan "30..." atau "31..." (Valid), serta "B31...", atau "D31..." dengan Satuan "PR" atau "NPR" -> Finished Goods - Winline (Valid).
 * 5. Khusus kategori MOLD (KLAS mengandung Mold): awalan "FM..." (mold) atau "B..." selain B31 (mold base) -> Mold Winline Ext (Valid).
 * 6. Selain aturan di atas -> TIDAK SESUAI Rule Winline (Invalid).
 */
session_start();
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/winline_helper.php';

$isAdmin = !empty($_SESSION['is_admin']) || (isset($_GET['is_admin']) && $_GET['is_admin'] === '1');
$sessionCmpId = trim((string)($_SESSION['company_cmp_id'] ?? ($_SESSION['cmp_id'] ?? ($_GET['cmp_id'] ?? 'ALL'))));
if ($sessionCmpId === '') $sessionCmpId = 'ALL';

// Bebaskan lock file sesi PHP segera agar tab/menu lain tidak terkunci selama analisa Winline
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$action = $_REQUEST['action'] ?? '';

if (!empty($action) && !headers_sent() && strpos($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip') !== false && extension_loaded('zlib')) {
    if (!ob_get_level()) {
        @ob_start('ob_gzhandler');
    }
}

/**
 * Muat daftar MaterialCode dari doge_wh..v_WinlineMaterialsList pada SQL Server Winline.
 */
function loadWinlineMaterialsLookup() {
    $conn = function_exists('getWinlineDb') ? getWinlineDb() : null;
    if (!$conn) {
        return ['ok' => false, 'error' => 'Tidak dapat terhubung ke server Winline ERP (192.168.170.254).', 'map' => []];
    }

    $sql = "SELECT MaterialCode, MaterialName FROM doge_wh..v_WinlineMaterialsList WITH (NOLOCK)";
    $stmt = @sqlsrv_query($conn, $sql);
    if (!$stmt) {
        return ['ok' => false, 'error' => 'Query doge_wh..v_WinlineMaterialsList gagal dijalankan.', 'map' => []];
    }

    $map = [];
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $mc = strtoupper(trim((string)($row['MaterialCode'] ?? '')));
        if ($mc === '') continue;
        if (!isset($map[$mc])) {
            $map[$mc] = trim((string)($row['MaterialName'] ?? ''));
        }
    }
    @sqlsrv_free_stmt($stmt);

    return ['ok' => true, 'error' => '', 'map' => $map];
}

/**
 * Evaluasi satu baris item master terhadap seluruh rule kode valid Winline.
 */
function evaluateValidCodeItem(array $row, array &$winlineMap) {
    $codeRaw = trim((string)($row['KODE_BARANG'] ?? ''));
    $code    = strtoupper($codeRaw);
    $sat     = strtoupper(trim((string)($row['KODE_SATUAN'] ?? '')));
    $klasRaw = trim((string)($row['KLAS'] ?? ''));
    $klas    = $klasRaw !== '' ? $klasRaw : '(Kosong)';
    $deptRaw = trim((string)($row['LOKASI'] ?? ''));
    $dept    = ($deptRaw === '' || $deptRaw === '-') ? '(Tanpa Dept)' : $deptRaw;

    $isScrap = (
        stripos($klas, 'waste') !== false ||
        stripos($klas, 'scrap') !== false ||
        stripos($klas, 'limbah') !== false ||
        stripos($klas, 'afval') !== false
    );

    if ($isScrap) {
        return [
            'status'       => 'IGNORED',
            'rule_key'     => 'SCRAP_IGNORED',
            'rule_label'   => 'Scrap / Wastes (Diabaikan)',
            'winline_name' => '',
            'note_key'     => 'note_scrap',
            'note_arg'     => '',
            'note'         => 'Kategori Scrap diabaikan sesuai rule.',
            'klas'         => $klas,
            'dept'         => $dept,
        ];
    }

    if ($code === '') {
        return [
            'status'       => 'INVALID',
            'rule_key'     => 'INVALID',
            'rule_label'   => 'Tidak Sesuai Rule Winline',
            'winline_name' => '',
            'note_key'     => 'note_empty',
            'note_arg'     => '',
            'note'         => 'Kode barang kosong.',
            'klas'         => $klas,
            'dept'         => $dept,
        ];
    }

    // Rule 1: Awalan FI.. -> FIX Kode Winline
    if (strpos($code, 'FI') === 0) {
        return [
            'status'       => 'VALID',
            'rule_key'     => 'WINLINE_FI',
            'rule_label'   => 'Winline FI.. (FIX)',
            'winline_name' => $winlineMap[$code] ?? '',
            'note_key'     => 'note_fi',
            'note_arg'     => '',
            'note'         => 'Memenuhi rule awalan FI.. (Winline).',
            'klas'         => $klas,
            'dept'         => $dept,
        ];
    }

    // Rule 2: Terdaftar di doge_wh..v_WinlineMaterialsList -> Raw Material - Winline
    if (isset($winlineMap[$code])) {
        return [
            'status'       => 'VALID',
            'rule_key'     => 'WINLINE_RM',
            'rule_label'   => 'Raw Material - Winline',
            'winline_name' => $winlineMap[$code],
            'note_key'     => 'note_rm',
            'note_arg'     => '',
            'note'         => 'Terdaftar di v_WinlineMaterialsList.',
            'klas'         => $klas,
            'dept'         => $dept,
        ];
    }

    // Rule 3: Awalan 30.. / 31.. (semua satuan VALID), atau B31.. / D31.. + Satuan PR / NPR -> Finished Goods - Winline
    $is30or31   = (strpos($code, '30') === 0 || strpos($code, '31') === 0);
    $isBd31     = (strpos($code, 'B31') === 0 || strpos($code, 'D31') === 0);
    $isPairUnit = ($sat === 'PR' || $sat === 'NPR');
    if ($is30or31 || ($isBd31 && $isPairUnit)) {
        $prefLabel = strpos($code, '30') === 0 ? '30' : (strpos($code, '31') === 0 ? '31' : 'B31/D31');
        return [
            'status'       => 'VALID',
            'rule_key'     => 'WINLINE_FG',
            'rule_label'   => 'Finished Goods - Winline',
            'winline_name' => '',
            'note_key'     => $is30or31 ? 'note_fg_3031' : 'note_fg',
            'note_arg'     => $is30or31 ? ($prefLabel . ($sat !== '' ? " ($sat)" : '')) : $sat,
            'note'         => $is30or31
                ? "Awalan $prefLabel.. (Valid Finished Goods Winline" . ($sat !== '' ? ", satuan $sat" : '') . ")."
                : "Awalan B31/D31 dengan satuan $sat.",
            'klas'         => $klas,
            'dept'         => $dept,
        ];
    }

    // Rule 4: Khusus MOLD -> FM.. (mold) atau B.. selain B31 (mold base)
    $isMoldKlas = (stripos($klas, 'mold') !== false || stripos($klas, 'mould') !== false);
    if ($isMoldKlas && (strpos($code, 'FM') === 0 || (strpos($code, 'B') === 0 && strpos($code, 'B31') !== 0))) {
        $isFm = (strpos($code, 'FM') === 0);
        $subType = $isFm ? 'Mold (FM..)' : 'Mold Base (B..)';
        return [
            'status'       => 'VALID',
            'rule_key'     => 'WINLINE_EXT_MOLD',
            'rule_label'   => "Winline Ext - $subType",
            'winline_name' => '',
            'note_key'     => $isFm ? 'note_mold_fm' : 'note_mold_b',
            'note_arg'     => '',
            'note'         => "Kategori Mold dengan kode $subType.",
            'klas'         => $klas,
            'dept'         => $dept,
        ];
    }

    // Rule 5: Khusus KLAS MACHINE yang uraiannya mengandung "COST CENTER :" -> Serial Number Machine (Valid)
    $uraianRaw = (string)($row['URAIAN'] ?? '');
    $isMachineKlas = (strcasecmp($klas, 'Machine') === 0 || (stripos($klas, 'machine') !== false && stripos($klas, 'part') === false));
    if ($isMachineKlas && preg_match('/COST\s*CENTER\s*:/i', $uraianRaw)) {
        return [
            'status'       => 'VALID',
            'rule_key'     => 'WINLINE_MACHINE_SN',
            'rule_label'   => 'Machine SN (Cost Center)',
            'winline_name' => '',
            'note_key'     => 'note_machine_cc',
            'note_arg'     => '',
            'note'         => 'Serial Number Machine dengan keterangan COST CENTER (Valid).',
            'klas'         => $klas,
            'dept'         => $dept,
        ];
    }

    // Diagnosa alasan tidak sesuai agar user mudah menindaklanjuti
    $noteKey = 'note_inv_default';
    $noteArg = '';
    $note = 'Tidak berawalan FI.., tidak ada di v_WinlineMaterialsList, dan bukan FG/Mold valid.';
    if ($isBd31 && !$isPairUnit) {
        $satDisp = $sat !== '' ? $sat : '(Kosong)';
        $noteKey = 'note_inv_fg_unit';
        $noteArg = $satDisp;
        $note = "Awalan B31/D31 tetapi satuan '$satDisp' (wajib PR atau NPR).";
    } elseif ($isMoldKlas) {
        $noteKey = 'note_inv_mold';
        $note = 'Kategori Mold wajib berkode FM.. (Mold), B.. (Mold Base), atau FI.. (Winline).';
    } elseif (stripos($klas, 'raw') !== false || stripos($klas, 'bahan') !== false) {
        $noteKey = 'note_inv_rm';
        $note = 'Raw Material tidak ditemukan pada doge_wh..v_WinlineMaterialsList (dan bukan FI..).';
    }

    return [
        'status'       => 'INVALID',
        'rule_key'     => 'INVALID',
        'rule_label'   => 'Tidak Sesuai Rule Winline',
        'winline_name' => '',
        'note_key'     => $noteKey,
        'note_arg'     => $noteArg,
        'note'         => $note,
        'klas'         => $klas,
        'dept'         => $dept,
    ];
}

if ($action === 'analyze') {
    header('Content-Type: application/json; charset=utf-8');

    $plant = trim((string)($_GET['plant'] ?? 'ALL'));
    $scope = strtolower(trim((string)($_GET['scope'] ?? 'per_plant'))); // per_plant | distinct

    $winRes = loadWinlineMaterialsLookup();
    $winMap = $winRes['map'];

    $whereSql = '';
    if ($plant !== '' && strtoupper($plant) !== 'ALL' && strtoupper($plant) !== 'SEMUA') {
        $escPlant = $koneksi->real_escape_string($plant);
        $whereSql = "WHERE m.cmp_id = '$escPlant'";
    }

    if ($scope === 'distinct') {
        $sql = "SELECT
            GROUP_CONCAT(DISTINCT m.cmp_id ORDER BY m.cmp_id SEPARATOR ', ') AS cmp_id,
            m.KODE_BARANG,
            MAX(m.URAIAN) AS URAIAN,
            MAX(m.KODE_SATUAN) AS KODE_SATUAN,
            MAX(m.KLAS) AS KLAS,
            COALESCE(NULLIF(GROUP_CONCAT(DISTINCT NULLIF(NULLIF(TRIM(m.LOKASI), ''), '-') ORDER BY m.LOKASI SEPARATOR ', '), ''), '(Tanpa Dept)') AS LOKASI
        FROM bc_material m
        $whereSql
        GROUP BY m.KODE_BARANG
        ORDER BY m.KLAS ASC, m.KODE_BARANG ASC";
    } else {
        $sql = "SELECT
            m.cmp_id, m.KODE_BARANG, m.URAIAN, m.KODE_SATUAN, m.KLAS, m.LOKASI
        FROM bc_material m
        $whereSql
        ORDER BY m.KLAS ASC, m.KODE_BARANG ASC";
    }

    $qMat = $koneksi->query($sql);
    if (!$qMat) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Query bc_material gagal: ' . $koneksi->error]);
        exit;
    }

    $summary = [
        'total_master_rows' => 0,
        'non_scrap_total'   => 0,
        'scrap_ignored'     => 0,
        'valid_total'       => 0,
        'invalid_total'     => 0,
        'valid_pct'         => 0.0,
        'invalid_pct'       => 0.0,
        'rules'             => [
            'WINLINE_FI'         => 0,
            'WINLINE_RM'         => 0,
            'WINLINE_FG'         => 0,
            'WINLINE_EXT_MOLD'   => 0,
            'WINLINE_MACHINE_SN' => 0,
            'INVALID'            => 0,
            'SCRAP_IGNORED'      => 0,
        ],
    ];

    $byKlas = [];
    $byDept = [];
    $items  = [];

    while ($row = $qMat->fetch_assoc()) {
        $summary['total_master_rows']++;
        $eval = evaluateValidCodeItem($row, $winMap);
        $summary['rules'][$eval['rule_key']] = ($summary['rules'][$eval['rule_key']] ?? 0) + 1;

        if ($eval['status'] === 'IGNORED') {
            $summary['scrap_ignored']++;
        } else {
            $summary['non_scrap_total']++;
            if ($eval['status'] === 'VALID') {
                $summary['valid_total']++;
            } else {
                $summary['invalid_total']++;
            }

            $k = $eval['klas'];
            if (!isset($byKlas[$k])) {
                $byKlas[$k] = ['name' => $k, 'total' => 0, 'valid' => 0, 'invalid' => 0, 'rules' => ['FI' => 0, 'RM' => 0, 'FG' => 0, 'MOLD' => 0, 'MACHINE_SN' => 0]];
            }
            $byKlas[$k]['total']++;
            if ($eval['status'] === 'VALID') {
                $byKlas[$k]['valid']++;
                if ($eval['rule_key'] === 'WINLINE_FI') $byKlas[$k]['rules']['FI']++;
                elseif ($eval['rule_key'] === 'WINLINE_RM') $byKlas[$k]['rules']['RM']++;
                elseif ($eval['rule_key'] === 'WINLINE_FG') $byKlas[$k]['rules']['FG']++;
                elseif ($eval['rule_key'] === 'WINLINE_EXT_MOLD') $byKlas[$k]['rules']['MOLD']++;
                elseif ($eval['rule_key'] === 'WINLINE_MACHINE_SN') $byKlas[$k]['rules']['MACHINE_SN']++;
            } else {
                $byKlas[$k]['invalid']++;
            }

            // Departemen: jika scope distinct punya gabungan "A, B", pecah atau pakai string gabungan? Hitung di tiap kategori dept agar akurat!
            $deptParts = ($scope === 'distinct' && strpos($eval['dept'], ',') !== false)
                ? array_values(array_unique(array_filter(array_map('trim', explode(',', $eval['dept'])))))
                : [$eval['dept']];
            foreach ($deptParts as $dp) {
                if ($dp === '' || $dp === '-') $dp = '(Tanpa Dept)';
                if (!isset($byDept[$dp])) {
                    $byDept[$dp] = ['name' => $dp, 'total' => 0, 'valid' => 0, 'invalid' => 0];
                }
                $byDept[$dp]['total']++;
                if ($eval['status'] === 'VALID') {
                    $byDept[$dp]['valid']++;
                } else {
                    $byDept[$dp]['invalid']++;
                }
            }
        }

        $items[] = [
            'cmp_id'       => (string)($row['cmp_id'] ?? ''),
            'kode_barang'  => (string)($row['KODE_BARANG'] ?? ''),
            'uraian'       => (string)($row['URAIAN'] ?? ''),
            'satuan'       => (string)($row['KODE_SATUAN'] ?? ''),
            'klas'         => $eval['klas'],
            'dept'         => $eval['dept'],
            'status'       => $eval['status'],
            'rule_key'     => $eval['rule_key'],
            'rule_label'   => $eval['rule_label'],
            'winline_name' => $eval['winline_name'],
            'note_key'     => $eval['note_key'],
            'note_arg'     => $eval['note_arg'],
            'note'         => $eval['note'],
        ];
    }

    $denom = max(1, $summary['non_scrap_total']);
    $summary['valid_pct']   = round(($summary['valid_total'] / $denom) * 100, 2);
    $summary['invalid_pct'] = round(($summary['invalid_total'] / $denom) * 100, 2);

    $formatBreakdown = function (array $map) {
        $list = [];
        foreach ($map as $row) {
            $t = max(1, (int)$row['total']);
            $row['valid_pct']   = round(((int)$row['valid'] / $t) * 100, 2);
            $row['invalid_pct'] = round(((int)$row['invalid'] / $t) * 100, 2);
            $list[] = $row;
        }
        usort($list, function ($a, $b) {
            if ($b['invalid_pct'] !== $a['invalid_pct']) {
                return ($b['invalid_pct'] > $a['invalid_pct']) ? 1 : -1;
            }
            return $b['invalid'] <=> $a['invalid'];
        });
        return $list;
    };

    echo json_encode([
        'status'            => 'OK',
        'winline_ok'        => $winRes['ok'],
        'winline_error'     => $winRes['error'],
        'winline_ref_count' => count($winMap),
        'plant'             => $plant,
        'scope'             => $scope,
        'summary'           => $summary,
        'by_klas'           => $formatBreakdown($byKlas),
        'by_dept'           => $formatBreakdown($byDept),
        'items'             => $items,
    ]);
    exit;
}

if ($action === 'get_bc1ab2_docs') {
    header('Content-Type: application/json; charset=utf-8');
    $kodeBarang = trim((string)($_GET['kode_barang'] ?? ''));
    $plant      = trim((string)($_GET['plant'] ?? 'ALL'));

    if ($kodeBarang === '') {
        echo json_encode(['status' => 'ERROR', 'message' => 'Kode barang kosong.']);
        exit;
    }

    $escKode = $koneksi->real_escape_string($kodeBarang);
    $itemInfo = null;
    $targetCodes = [$kodeBarang];

    $qMat = $koneksi->query("SELECT cmp_id, KODE_BARANG, URAIAN, KODE_SATUAN, KLAS, Old_KodeBarang FROM bc_material WHERE KODE_BARANG = '$escKode' LIMIT 1");
    if ($qMat && $rowMat = $qMat->fetch_assoc()) {
        $itemInfo = $rowMat;
        $oldCodesRaw = trim((string)($rowMat['Old_KodeBarang'] ?? ''));
        if ($oldCodesRaw !== '') {
            if ($oldCodesRaw[0] === '[' && substr($oldCodesRaw, -1) === ']') {
                $decoded = json_decode($oldCodesRaw, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $c) {
                        $c = trim((string)$c);
                        if ($c !== '' && !in_array($c, $targetCodes, true)) $targetCodes[] = $c;
                    }
                }
            } else {
                foreach (preg_split('/[\r\n,;|]+/', $oldCodesRaw) as $p) {
                    $p = trim((string)$p);
                    if ($p !== '' && !in_array($p, $targetCodes, true)) $targetCodes[] = $p;
                }
            }
        }
    }

    $qLog = @$koneksi->query("SELECT old_codes FROM bc_code_harmonize_log WHERE target_code = '$escKode' AND status = 'COMPLETED'");
    if ($qLog) {
        while ($lRow = $qLog->fetch_assoc()) {
            $raw = trim((string)($lRow['old_codes'] ?? ''));
            if ($raw !== '') {
                foreach (preg_split('/[\r\n,;|]+/', $raw) as $p) {
                    $p = trim((string)$p);
                    if ($p !== '' && !in_array($p, $targetCodes, true)) $targetCodes[] = $p;
                }
            }
        }
    }

    $inCodesSql = implode(',', array_map(function ($c) use ($koneksi) {
        return "'" . $koneksi->real_escape_string($c) . "'";
    }, $targetCodes));

    $where = ["KODE_BARANG IN ($inCodesSql)"];
    if ($plant !== '' && strtoupper($plant) !== 'ALL' && strtoupper($plant) !== 'SEMUA') {
        $plants = array_values(array_filter(array_map('trim', explode(',', $plant))));
        if (count($plants) === 1) {
            $where[] = "cmp_id = '" . $koneksi->real_escape_string($plants[0]) . "'";
        } elseif (count($plants) > 1) {
            $escList = implode(',', array_map(function ($p) use ($koneksi) {
                return "'" . $koneksi->real_escape_string($p) . "'";
            }, $plants));
            $where[] = "cmp_id IN ($escList)";
        }
    }
    $whereSql = implode(' AND ', $where);

    $sumSql = "SELECT
        COUNT(1) AS total_rows,
        COUNT(DISTINCT NULLIF(TRIM(NOMOR_AJU), '')) AS total_aju,
        SUM(CASE WHEN AB = 'A' THEN 1 ELSE 0 END) AS count_masuk,
        SUM(CASE WHEN AB = 'B' THEN 1 ELSE 0 END) AS count_keluar,
        SUM(CASE WHEN AB = 'A' THEN COALESCE(QTY, 0) ELSE 0 END) AS total_qty_masuk,
        SUM(CASE WHEN AB = 'B' THEN COALESCE(QTY, 0) ELSE 0 END) AS total_qty_keluar
    FROM bc_1ab2
    WHERE $whereSql";
    $qSum = $koneksi->query($sumSql);
    $sumRow = $qSum ? $qSum->fetch_assoc() : [];

    $docSql = "SELECT
        cmp_id, BC, AB, NOMOR_AJU, NOMOR_DAFTAR, TANGGAL_DAFTAR,
        NO_BUKTI, TGL_BUKTI, NAMA_BS, KODE_BARANG, URAIAN,
        QTY, UNIT, NILAI, KURS, SJ, INVOICE, DOK, SERI_BARANG, KLAS
    FROM bc_1ab2
    WHERE $whereSql
    ORDER BY TANGGAL_DAFTAR DESC, NOMOR_DAFTAR DESC, NOMOR_AJU DESC
    LIMIT 1000";
    $qDocs = $koneksi->query($docSql);
    $rows = [];
    if ($qDocs) {
        while ($r = $qDocs->fetch_assoc()) {
            $rows[] = [
                'cmp_id'         => (string)($r['cmp_id'] ?? ''),
                'bc'             => (string)($r['BC'] ?? ''),
                'ab'             => strtoupper(trim((string)($r['AB'] ?? ''))),
                'nomor_aju'      => trim((string)($r['NOMOR_AJU'] ?? '')),
                'nomor_daftar'   => trim((string)($r['NOMOR_DAFTAR'] ?? '')),
                'tanggal_daftar' => trim((string)($r['TANGGAL_DAFTAR'] ?? '')),
                'no_bukti'       => trim((string)($r['NO_BUKTI'] ?? '')),
                'tgl_bukti'      => trim((string)($r['TGL_BUKTI'] ?? '')),
                'nama_bs'        => trim((string)($r['NAMA_BS'] ?? '')),
                'kode_barang'    => trim((string)($r['KODE_BARANG'] ?? '')),
                'uraian'         => trim((string)($r['URAIAN'] ?? '')),
                'qty'            => (float)($r['QTY'] ?? 0),
                'unit'           => trim((string)($r['UNIT'] ?? '')),
                'nilai'          => (float)($r['NILAI'] ?? 0),
                'kurs'           => (float)($r['KURS'] ?? 0),
                'sj'             => trim((string)($r['SJ'] ?? '')),
                'invoice'        => trim((string)($r['INVOICE'] ?? '')),
                'dok'            => trim((string)($r['DOK'] ?? '')),
                'seri_barang'    => (string)($r['SERI_BARANG'] ?? ''),
                'klas'           => trim((string)($r['KLAS'] ?? '')),
            ];
        }
    }

    echo json_encode([
        'status'      => 'OK',
        'kode_barang' => $kodeBarang,
        'plant'       => $plant,
        'item'        => $itemInfo ?: ['KODE_BARANG' => $kodeBarang, 'URAIAN' => '', 'KODE_SATUAN' => '', 'KLAS' => ''],
        'summary'     => [
            'total_rows'       => (int)($sumRow['total_rows'] ?? 0),
            'total_aju'        => (int)($sumRow['total_aju'] ?? 0),
            'count_masuk'      => (int)($sumRow['count_masuk'] ?? 0),
            'count_keluar'     => (int)($sumRow['count_keluar'] ?? 0),
            'total_qty_masuk'  => round((float)($sumRow['total_qty_masuk'] ?? 0), 4),
            'total_qty_keluar' => round((float)($sumRow['total_qty_keluar'] ?? 0), 4),
            'target_codes'     => $targetCodes,
            'limited_to'       => 1000,
        ],
        'rows' => $rows,
    ]);
    exit;
}

$selectedPlant = trim((string)($_GET['plant'] ?? ($_GET['cmp_id'] ?? 'ALL')));
if ($selectedPlant === '') $selectedPlant = 'ALL';
?>
<!DOCTYPE html>
<html lang="en" data-theme="light" translate="no" class="notranslate">
<head>
    <meta charset="UTF-8">
    <meta name="google" content="notranslate">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Valid Item Code Report (Winline Standard) - CEISA 4.0</title>
    <link rel="stylesheet" href="/assets/fontawesome/css/all.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
    <script>if (typeof XLSX === 'undefined') { document.write('<script src="/assets/xlsx.full.min.js"><\/script>'); }</script>
    <style>
        :root {
            --bg-body: #f4f6f9;
            --bg-card: #ffffff;
            --bg-subtle: #fafafa;
            --text-main: #1e293b;
            --text-muted: #64748b;
            --border-color: #e2e8f0;
            --primary: #1890ff;
            --danger: #ff4d4f;
            --success: #52c41a;
            --warning: #fa8c16;
            --purple: #722ed1;
            --table-head: #f1f5f9;
            --row-hover: #f8fafc;
        }
        [data-theme="dark"] {
            --bg-body: #0f172a;
            --bg-card: #1e293b;
            --bg-subtle: #162032;
            --text-main: #f1f5f9;
            --text-muted: #94a3b8;
            --border-color: #334155;
            --table-head: #273449;
            --row-hover: #253145;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 12px 14px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 12px;
            background: var(--bg-body);
            color: var(--text-main);
        }
        .card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 6px;
            padding: 12px 14px;
            margin-bottom: 12px;
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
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
            font-size: 15px;
            font-weight: 800;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .page-sub {
            margin: 3px 0 0 0;
            font-size: 11px;
            color: var(--text-muted);
        }
        .toolbar-controls {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .form-control {
            height: 29px;
            padding: 3px 8px;
            font-size: 11.5px;
            border: 1px solid var(--border-color);
            border-radius: 4px;
            background: var(--bg-card);
            color: var(--text-main);
        }
        .ant-btn {
            height: 29px;
            padding: 0 11px;
            font-size: 11.5px;
            font-weight: 600;
            border-radius: 4px;
            border: 1px solid var(--border-color);
            background: var(--bg-card);
            color: var(--text-main);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            transition: all 0.15s ease;
        }
        .ant-btn:hover { border-color: var(--primary); color: var(--primary); }
        .ant-btn-primary { background: var(--primary); border-color: var(--primary); color: #fff; }
        .ant-btn-primary:hover { filter: brightness(1.08); color: #fff; }
        .ant-btn-success { background: #389e0d; border-color: #389e0d; color: #fff; }
        .ant-btn-success:hover { filter: brightness(1.08); color: #fff; }

        .rules-strip {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-top: 10px;
            padding-top: 10px;
            border-top: 1px dashed var(--border-color);
        }
        .rule-chip {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 3px 8px;
            border-radius: 4px;
            font-size: 10.5px;
            font-weight: 600;
            border: 1px solid var(--border-color);
            background: var(--bg-subtle);
        }

        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
            gap: 10px;
            margin-bottom: 12px;
        }
        .kpi-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-left: 4px solid var(--primary);
            border-radius: 6px;
            padding: 10px 12px;
        }
        .kpi-card.danger { border-left-color: var(--danger); background: rgba(255, 77, 79, 0.04); }
        .kpi-card.success { border-left-color: var(--success); }
        .kpi-card.warning { border-left-color: var(--warning); }
        .kpi-card.muted { border-left-color: #94a3b8; }
        .kpi-label { font-size: 10.5px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; }
        .kpi-value { font-size: 22px; font-weight: 800; margin: 3px 0 2px; line-height: 1.1; }
        .kpi-sub { font-size: 10.5px; color: var(--text-muted); }

        .split-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
            margin-bottom: 12px;
        }
        @media (max-width: 980px) {
            .split-grid { grid-template-columns: 1fr; }
        }
        .section-title {
            margin: 0 0 8px 0;
            font-size: 12.5px;
            font-weight: 800;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 6px;
        }
        .table-wrap {
            overflow-x: auto;
            border: 1px solid var(--border-color);
            border-radius: 4px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
        }
        th {
            background: var(--table-head);
            color: var(--text-main);
            font-weight: 700;
            text-align: left;
            padding: 6px 8px;
            border-bottom: 1px solid var(--border-color);
            white-space: nowrap;
        }
        td {
            padding: 5px 8px;
            border-bottom: 1px solid var(--border-color);
            vertical-align: middle;
        }
        tbody tr:hover { background: var(--row-hover); }
        tr.clickable-row { cursor: pointer; }
        tr.clickable-row.selected-row { background: rgba(24, 144, 255, 0.12) !important; }

        .pct-bar-wrap {
            display: flex;
            align-items: center;
            gap: 6px;
            min-width: 125px;
        }
        .pct-bar-track {
            flex: 1;
            height: 7px;
            background: rgba(148, 163, 184, 0.22);
            border-radius: 999px;
            overflow: hidden;
        }
        .pct-bar-fill {
            height: 100%;
            border-radius: 999px;
        }
        .pct-text {
            font-weight: 800;
            font-variant-numeric: tabular-nums;
            min-width: 48px;
            text-align: right;
        }
        .badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 1px 6px;
            border-radius: 4px;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }
        .badge-invalid { background: #fff1f0; color: #cf1322; border: 1px solid #ffa39e; }
        .badge-valid   { background: #f6ffed; color: #389e0d; border: 1px solid #b7eb8f; }
        .badge-ignored { background: #f1f5f9; color: #64748b; border: 1px solid #cbd5e1; }
        .badge-rule    { background: #e6f7ff; color: #096dd9; border: 1px solid #91d5ff; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }

        .detail-filter-bar {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
            margin-bottom: 8px;
        }
        .pagination-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 8px;
            font-size: 11px;
        }
        .warn-banner {
            display: none;
            background: #fff2f0;
            border: 1px solid #ffccc7;
            color: #a8071a;
            padding: 8px 12px;
            border-radius: 5px;
            margin-bottom: 10px;
            font-weight: 600;
        }
        .code-link {
            color: var(--primary);
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .code-link:hover {
            text-decoration: underline;
        }
        .modal-backdrop {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.55);
            z-index: 9999;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .modal-backdrop.open { display: flex; }
        .modal-box {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 8px;
            width: min(1240px, 98vw);
            max-height: 90vh;
            display: flex;
            flex-direction: column;
            box-shadow: 0 20px 50px rgba(0,0,0,0.25);
            overflow: hidden;
        }
        .modal-head {
            padding: 12px 16px;
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            background: var(--bg-subtle);
        }
        .modal-body {
            padding: 12px 16px;
            overflow-y: auto;
            flex: 1;
        }
        .modal-kpi-strip {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 10px;
        }
        .modal-kpi-pill {
            padding: 5px 10px;
            border-radius: 5px;
            border: 1px solid var(--border-color);
            background: var(--bg-subtle);
            font-size: 11px;
            font-weight: 600;
        }
        .lang-switcher {
            display: inline-flex;
            align-items: center;
            background: var(--bg-subtle);
            border: 1px solid var(--border-color);
            border-radius: 5px;
            padding: 2px;
            gap: 2px;
        }
        .lang-btn {
            height: 23px;
            padding: 0 8px;
            font-size: 11px;
            font-weight: 700;
            border: none;
            border-radius: 3px;
            background: transparent;
            color: var(--text-muted);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            transition: all 0.15s ease;
        }
        .lang-btn:hover { color: var(--text-main); }
        .lang-btn.active {
            background: var(--primary);
            color: #fff;
        }
        .ant-btn-sm { height: 24px; padding: 0 8px; font-size: 11px; }
        .ant-btn-group .ant-btn { border-radius: 0; margin-left: -1px; }
        .ant-btn-group .ant-btn:first-child { border-top-left-radius: 4px; border-bottom-left-radius: 4px; margin-left: 0; }
        .ant-btn-group .ant-btn:last-child { border-top-right-radius: 4px; border-bottom-right-radius: 4px; }
        .doc-hist-filter-dir.active {
            background: var(--primary);
            color: #fff;
            border-color: var(--primary);
            z-index: 1;
        }
        .ant-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 1px 6px;
            border-radius: 4px;
            font-size: 10px;
            font-weight: 600;
            border: 1px solid var(--border-color);
        }
        .plant-chip {
            display: inline-block;
            padding: 1px 6px;
            border-radius: 4px;
            font-size: 10px;
            font-weight: 700;
            font-family: ui-monospace, monospace;
            background: rgba(24, 144, 255, 0.12);
            color: #096dd9;
            border: 1px solid rgba(24, 144, 255, 0.25);
        }
        .aju-detail-tab-btn.active {
            border-bottom: 2px solid #1890ff !important;
            color: #1890ff;
            font-weight: 700;
        }
        .modal-header-grad {
            padding: 10px 16px;
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-shrink: 0;
        }
        .modal-footer-bar {
            padding: 7px 16px;
            background: var(--bg-subtle);
            border-top: 1px solid var(--border-color);
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            flex-shrink: 0;
        }
        .print-only { display: none; }
        .print-kop { border-bottom: 2.5px double #0f172a; padding-bottom: 8px; margin-bottom: 10px; }
        .print-kop-top { display: flex; justify-content: space-between; align-items: flex-end; gap: 12px; }
        .print-kop-meta { margin-top: 7px; display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; background: #f8fafc; border: 1px solid #cbd5e1; padding: 5px 8px; font-size: 8.5pt; }
        .print-sign-grid { display: none; margin-top: 24px; grid-template-columns: repeat(3, 1fr); gap: 22px; text-align: center; font-size: 9pt; }
        .print-sign-line { margin-top: 48px; border-top: 1px solid #333; padding-top: 4px; font-weight: 700; display: inline-block; min-width: 170px; }

        @page { size: A4 landscape; margin: 11mm; }
        @media print {
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
            html, body { background: #ffffff !important; color: #111111 !important; padding: 0 !important; margin: 0 !important; font-size: 8.5pt !important; }
            .no-print, .toolbar-controls, .detail-filter-bar, .pagination-bar, .modal-backdrop { display: none !important; }
            .print-only { display: block !important; }
            .card { border: none !important; box-shadow: none !important; padding: 0 !important; margin-bottom: 10px !important; background: #ffffff !important; }
            .kpi-grid { grid-template-columns: repeat(4, 1fr) !important; gap: 8px !important; margin-bottom: 10px !important; page-break-inside: avoid; }
            .kpi-card { background: #f8fafc !important; border: 1px solid #94a3b8 !important; padding: 6px 8px !important; }
            .section-grid { grid-template-columns: 1fr 1fr !important; gap: 10px !important; margin-bottom: 10px !important; page-break-inside: avoid; }
            .table-wrap { max-height: none !important; overflow: visible !important; border: none !important; }
            table { width: 100% !important; font-size: 8pt !important; }
            thead { display: table-header-group; }
            tr { page-break-inside: avoid; break-inside: avoid; }
            th { position: static !important; background: #e2e8f0 !important; color: #0f172a !important; border: 1px solid #64748b !important; padding: 4px 6px !important; font-size: 8pt !important; white-space: normal !important; }
            td { border: 1px solid #94a3b8 !important; padding: 4px 6px !important; font-size: 8pt !important; color: #111111 !important; white-space: normal !important; word-break: break-word !important; overflow-wrap: anywhere !important; }
            .rule-chip { border: 1px solid #94a3b8 !important; background: #f8fafc !important; color: #111 !important; font-size: 7.5pt !important; }
            body.print-summary-only #detailCardSection { display: none !important; }
            .print-sign-grid { display: grid !important; page-break-inside: avoid; }
        }
    </style>
</head>
<body class="notranslate" translate="no">
    <div id="winlineWarnBanner" class="warn-banner"></div>

    <!-- OFFICIAL PRINT LETTERHEAD -->
    <div class="print-only print-kop">
        <div class="print-kop-top">
            <div>
                <h2 style="font-size:15pt; font-weight:800; margin:0; color:#0f172a;">PT FRAMAS INDONESIA</h2>
                <div style="font-size:8.5pt; color:#475569;">MM2100 Industrial Estate (Plant 1 &amp; PDPLB) &bull; Delta Silicon 5 (Plant 2) &bull; Delta Silicon 6 (Plant 3)</div>
                <div style="font-size:9.5pt; font-weight:700; color:#1e40af; margin-top:3px;" data-i18n="print_doc_title">VALID ITEM CODE COMPLIANCE REPORT (WINLINE ERP STANDARD)</div>
            </div>
            <div style="text-align:right; font-size:8pt; color:#334155;">
                <div><b data-i18n="print_date_lbl">Print Date:</b> <span id="lblMvcPrintDate"><?= date('Y-m-d H:i') ?></span></div>
                <div><b data-i18n="print_plant_lbl">Plant Scope:</b> <span id="lblMvcPrintPlant">ALL</span></div>
                <div><b data-i18n="print_basis_lbl">Basis:</b> <span id="lblMvcPrintScope">Per Plant Rows</span></div>
            </div>
        </div>
        <div class="print-kop-meta">
            <div><b data-i18n="print_ref_lbl">ERP Reference:</b><br><code>doge_wh..v_WinlineMaterialsList</code> &amp; Winline Ext</div>
            <div><b data-i18n="print_customs_lbl">Customs System:</b><br>CEISA 4.0 IT Inventory (<code>bc_material</code>)</div>
            <div><b data-i18n="print_aud_lbl">Distribution:</b><br>BOD / EXIM / Purchasing / Indonesian Customs</div>
        </div>
    </div>

    <div class="card">
        <div class="header-row">
            <div>
                <h1 class="page-title">
                    <i class="fa-solid fa-shield-halved" style="color:#1890ff;"></i>
                    <span data-i18n="page_title">Report Cek Kode Barang Valid (Standar Winline ERP)</span>
                </h1>
                <p class="page-sub" data-i18n-html="page_sub">
                    Mengukur kepatuhan kode barang di <code>bc_material</code> terhadap master ERP Winline (<code>doge_wh..v_WinlineMaterialsList</code>) &amp; Winline Ext.
                </p>
            </div>
            <div class="toolbar-controls">
                <div class="lang-switcher" title="Select Language / Pilih Bahasa">
                    <button type="button" class="lang-btn" id="btnLangId" onclick="setLanguage('id')">🇮🇩 ID</button>
                    <button type="button" class="lang-btn active" id="btnLangEn" onclick="setLanguage('en')">🇬🇧 EN</button>
                </div>

                <label style="font-weight:700; font-size:11px;" data-i18n="lbl_plant">Plant:</label>
                <select id="selPlant" class="form-control" onchange="runAnalysis()">
                    <option value="ALL" data-i18n="opt_all_plants" <?= $selectedPlant === 'ALL' ? 'selected' : '' ?>>SEMUA PLANT (ALL FRAMAS)</option>
                    <option value="FRM-1" <?= $selectedPlant === 'FRM-1' ? 'selected' : '' ?>>Plant 1 (FRM-1)</option>
                    <option value="FRM-2" <?= $selectedPlant === 'FRM-2' ? 'selected' : '' ?>>Plant 2 (FRM-2)</option>
                    <option value="FRM-3" <?= $selectedPlant === 'FRM-3' ? 'selected' : '' ?>>Plant 3 (FRM-3)</option>
                    <option value="PDPLB" <?= $selectedPlant === 'PDPLB' ? 'selected' : '' ?>>PDPLB</option>
                </select>

                <label style="font-weight:700; font-size:11px;" data-i18n="lbl_scope">Basis Hitung:</label>
                <select id="selScope" class="form-control" onchange="runAnalysis()">
                    <option value="per_plant" data-i18n="opt_scope_plant" selected>Per Baris Plant (bc_material)</option>
                    <option value="distinct" data-i18n="opt_scope_distinct">Kode Unik (DISTINCT KODE_BARANG)</option>
                </select>

                <button type="button" class="ant-btn ant-btn-primary" onclick="runAnalysis()">
                    <i class="fa-solid fa-rotate"></i> <span data-i18n="btn_reload">Muat Ulang Analisis</span>
                </button>
                <button type="button" class="ant-btn" onclick="printValidReport(true)">
                    &#128424; <span data-i18n="btn_print_sum">Print Summary</span>
                </button>
                <button type="button" class="ant-btn" onclick="printValidReport(false)">
                    &#128196; <span data-i18n="btn_print_full">Print + Details</span>
                </button>
                <button type="button" class="ant-btn ant-btn-success" onclick="exportReportExcel()">
                    <i class="fa-solid fa-file-excel"></i> <span data-i18n="btn_export">Ekspor Excel</span>
                </button>
            </div>
        </div>

        <div class="rules-strip">
            <span class="rule-chip" data-i18n-html="chip_fi"><i class="fa-solid fa-circle-check" style="color:#52c41a;"></i> <code>FI..</code> = FIX Kode Winline</span>
            <span class="rule-chip" data-i18n-html="chip_rm"><i class="fa-solid fa-database" style="color:#1890ff;"></i> Ada di <code>doge_wh..v_WinlineMaterialsList</code> = Raw Material Winline</span>
            <span class="rule-chip" data-i18n-html="chip_fg"><i class="fa-solid fa-box" style="color:#722ed1;"></i> <code>30.. / 31..</code> (All) / <code>B31.. / D31..</code> + <code>PR/NPR</code> = Finished Goods - Winline</span>
            <span class="rule-chip" data-i18n-html="chip_mold"><i class="fa-solid fa-cubes" style="color:#fa8c16;"></i> Khusus MOLD (Winline Ext): <code>FM..</code> atau <code>B..</code> (Mold Base)</span>
            <span class="rule-chip" data-i18n-html="chip_machine"><i class="fa-solid fa-gears" style="color:#13c2c2;"></i> Khusus MACHINE: Uraian ada <code>COST CENTER : ..</code> = Serial Number Machine</span>
            <span class="rule-chip" data-i18n-html="chip_scrap"><i class="fa-solid fa-ban" style="color:#64748b;"></i> Scrap (<code>Wastes</code>) = Diabaikan</span>
        </div>
    </div>

    <div class="kpi-grid">
        <div class="kpi-card danger">
            <div class="kpi-label" data-i18n="kpi_invalid_pct">% Tidak Sesuai Rule</div>
            <div class="kpi-value" id="kpiInvalidPct" style="color:#cf1322;">-</div>
            <div class="kpi-sub" id="kpiInvalidSub">Memuat data...</div>
        </div>
        <div class="kpi-card success">
            <div class="kpi-label" data-i18n="kpi_valid_pct">% Sesuai Rule (Valid)</div>
            <div class="kpi-value" id="kpiValidPct" style="color:#389e0d;">-</div>
            <div class="kpi-sub" id="kpiValidSub">-</div>
        </div>
        <div class="kpi-card">
            <div class="kpi-label" data-i18n="kpi_rule_breakdown">Rincian Valid per Rule</div>
            <div style="font-size:11px; line-height:1.55; margin-top:2px;" id="kpiRuleBreakdown">-</div>
        </div>
        <div class="kpi-card muted">
            <div class="kpi-label" data-i18n="kpi_total_scrap">Total Dievaluasi &amp; Scrap</div>
            <div class="kpi-value" id="kpiTotalNonScrap">-</div>
            <div class="kpi-sub" id="kpiScrapInfo">-</div>
        </div>
    </div>

    <div class="split-grid">
        <div class="card" style="margin-bottom:0;">
            <h2 class="section-title">
                <span><i class="fa-solid fa-tags" style="color:#1890ff;"></i> <span data-i18n="sec_by_klas">Persentase Tidak Sesuai per Kategori KLAS</span></span>
                <span style="font-size:10px; font-weight:500; color:var(--text-muted);" data-i18n="click_row_hint">Klik baris untuk filter detail</span>
            </h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>#</th>
                            <th data-i18n="col_klas_cat">Kategori KLAS</th>
                            <th style="text-align:right;" data-i18n="col_total">Total</th>
                            <th style="text-align:right;" data-i18n="col_valid">Sesuai</th>
                            <th style="text-align:right;" data-i18n="col_invalid">Tidak Sesuai</th>
                            <th data-i18n="col_pct_invalid">% Tidak Sesuai</th>
                        </tr>
                    </thead>
                    <tbody id="tbodyByKlas">
                        <tr><td colspan="6" style="text-align:center; padding:16px;">Memuat data...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card" style="margin-bottom:0;">
            <h2 class="section-title">
                <span><i class="fa-solid fa-building-user" style="color:#722ed1;"></i> <span data-i18n="sec_by_dept">Persentase Tidak Sesuai per Departemen</span></span>
                <span style="font-size:10px; font-weight:500; color:var(--text-muted);" data-i18n="click_row_hint">Klik baris untuk filter detail</span>
            </h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>#</th>
                            <th data-i18n="col_dept">Departemen</th>
                            <th style="text-align:right;" data-i18n="col_total">Total</th>
                            <th style="text-align:right;" data-i18n="col_valid">Sesuai</th>
                            <th style="text-align:right;" data-i18n="col_invalid">Tidak Sesuai</th>
                            <th data-i18n="col_pct_invalid">% Tidak Sesuai</th>
                        </tr>
                    </thead>
                    <tbody id="tbodyByDept">
                        <tr><td colspan="6" style="text-align:center; padding:16px;">Memuat data...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="card" id="detailCardSection">
        <h2 class="section-title">
            <span><i class="fa-solid fa-table-list" style="color:#fa8c16;"></i> <span data-i18n="sec_detail">Detail Item Master Barang</span></span>
            <span id="detailCountBadge" style="font-size:11px; color:var(--text-muted); font-weight:600;">0 item</span>
        </h2>

        <div class="detail-filter-bar">
            <select id="fltStatus" class="form-control" onchange="applyDetailFilters(true)">
                <option value="INVALID" data-i18n="opt_st_invalid" selected>Hanya Tidak Sesuai Rule</option>
                <option value="NON_SCRAP" data-i18n="opt_st_non_scrap">Semua Non-Scrap (Valid &amp; Tidak Sesuai)</option>
                <option value="VALID" data-i18n="opt_st_valid">Hanya Sesuai Rule (Valid)</option>
                <option value="IGNORED" data-i18n="opt_st_ignored">Scrap (Diabaikan)</option>
            </select>
            <select id="fltKlas" class="form-control" onchange="applyDetailFilters(true)">
                <option value="">Semua KLAS</option>
            </select>
            <select id="fltDept" class="form-control" onchange="applyDetailFilters(true)">
                <option value="">Semua Departemen</option>
            </select>
            <select id="fltRule" class="form-control" onchange="applyDetailFilters(true)">
                <option value="" data-i18n="opt_rule_all">Semua Rule</option>
                <option value="INVALID" data-i18n="rule_invalid">Tidak Sesuai Rule</option>
                <option value="WINLINE_FI" data-i18n="rule_fi">Winline FI..</option>
                <option value="WINLINE_RM" data-i18n="rule_rm">Raw Material - Winline</option>
                <option value="WINLINE_FG" data-i18n="rule_fg">Finished Goods - Winline</option>
                <option value="WINLINE_EXT_MOLD" data-i18n="rule_mold">Winline Ext - Mold</option>
                <option value="WINLINE_MACHINE_SN" data-i18n="rule_machine_sn">Machine SN (Cost Center)</option>
                <option value="SCRAP_IGNORED" data-i18n="rule_scrap">Scrap (Diabaikan)</option>
            </select>
            <input type="text" id="fltSearch" class="form-control" style="width:230px;" placeholder="Cari Kode, Uraian, Nama Winline..." data-i18n-ph="ph_detail_search" oninput="debouncedFilter()">
            <select id="fltPageSize" class="form-control" onchange="applyDetailFilters(true)">
                <option value="100" data-i18n="opt_pg_100" selected>100 / hal</option>
                <option value="250" data-i18n="opt_pg_250">250 / hal</option>
                <option value="500" data-i18n="opt_pg_500">500 / hal</option>
            </select>
            <button type="button" class="ant-btn" onclick="resetDetailFilters()">
                <i class="fa-solid fa-rotate-left"></i> <span data-i18n="btn_reset_filter">Reset Filter</span>
            </button>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th data-i18n="col_plant">Plant</th>
                        <th data-i18n="col_item_code">Kode Barang</th>
                        <th data-i18n="col_item_name">Uraian Barang</th>
                        <th data-i18n="col_unit">Satuan</th>
                        <th data-i18n="col_klas">KLAS</th>
                        <th data-i18n="col_dept">Departemen</th>
                        <th data-i18n="col_status">Status</th>
                        <th data-i18n="col_rule_ref">Aturan / Referensi</th>
                        <th data-i18n="col_note">Keterangan</th>
                    </tr>
                </thead>
                <tbody id="tbodyDetail">
                    <tr><td colspan="10" style="text-align:center; padding:18px;">Menjalankan pengecekan ke Winline...</td></tr>
                </tbody>
            </table>
        </div>

        <div class="pagination-bar">
            <div id="pageInfo">Menampilkan 0 data</div>
            <div style="display:flex; align-items:center; gap:6px;">
                <button type="button" class="ant-btn" id="btnPrevPage" onclick="changePage(-1)">&laquo; <span data-i18n="btn_prev">Sebelumnya</span></button>
                <span id="pageNumberText" style="font-weight:700;">Hal 1 / 1</span>
                <button type="button" class="ant-btn" id="btnNextPage" onclick="changePage(1)"><span data-i18n="btn_next">Berikutnya</span> &raquo;</button>
            </div>
        </div>
    </div>

    <!-- PRINT SIGNATURES -->
    <div class="print-sign-grid">
        <div><div>Bekasi, <?= date('F d, Y') ?><br><span data-i18n="sig_prep">Prepared By,</span></div><div class="print-sign-line">IT / Purchasing / EXIM</div></div>
        <div><div><br><span data-i18n="sig_rev">Reviewed / Approved By,</span></div><div class="print-sign-line">General Manager / BOD</div></div>
        <div><div><br><span data-i18n="sig_ver">Acknowledged By,</span></div><div class="print-sign-line">EXIM &amp; Customs Compliance</div></div>
    </div>

    <script>
        let rawReportData = null;
        let filteredDetailItems = [];
        let currentPage = 1;
        let searchTimer = null;

        const VALID_CODE_I18N = {
            id: {
                doc_title: 'Report Cek Kode Valid (Winline Standard) - CEISA 4.0',
                page_title: 'Report Cek Kode Barang Valid (Standar Winline ERP)',
                page_sub: 'Mengukur kepatuhan kode barang di <code>bc_material</code> terhadap master ERP Winline (<code>doge_wh..v_WinlineMaterialsList</code>) &amp; Winline Ext.',
                lbl_plant: 'Plant:',
                opt_all_plants: 'SEMUA PLANT (ALL FRAMAS)',
                lbl_scope: 'Basis Hitung:',
                opt_scope_plant: 'Per Baris Plant (bc_material)',
                opt_scope_distinct: 'Kode Unik (DISTINCT KODE_BARANG)',
                btn_reload: 'Muat Ulang Analisis',
                btn_print_sum: 'Cetak Ringkasan',
                btn_print_full: 'Cetak + Detail',
                btn_export: 'Ekspor Excel',
                btn_close: 'Tutup',
                print_doc_title: 'LAPORAN KEPATUHAN KODE BARANG VALID (STANDAR WINLINE ERP)',
                print_date_lbl: 'Tanggal Cetak:',
                print_plant_lbl: 'Cakupan Plant:',
                print_basis_lbl: 'Basis Hitung:',
                print_ref_lbl: 'Referensi ERP:',
                print_customs_lbl: 'Sistem Pabean:',
                print_aud_lbl: 'Distribusi:',
                sig_prep: 'Disiapkan Oleh,',
                sig_rev: 'Diperiksa / Diketahui,',
                sig_ver: 'Diketahui / Verifikasi,',
                chip_fi: '<i class="fa-solid fa-circle-check" style="color:#52c41a;"></i> <code>FI..</code> = FIX Kode Winline',
                chip_rm: '<i class="fa-solid fa-database" style="color:#1890ff;"></i> Ada di <code>doge_wh..v_WinlineMaterialsList</code> = Raw Material Winline',
                chip_fg: '<i class="fa-solid fa-box" style="color:#722ed1;"></i> <code>30.. / 31..</code> (Semua) / <code>B31.. / D31..</code> + Satuan <code>PR/NPR</code> = Finished Goods Winline',
                chip_mold: '<i class="fa-solid fa-cubes" style="color:#fa8c16;"></i> Khusus MOLD (Winline Ext): <code>FM..</code> atau <code>B..</code> (Mold Base)',
                chip_machine: '<i class="fa-solid fa-gears" style="color:#13c2c2;"></i> Khusus MACHINE: Uraian ada <code>COST CENTER : ..</code> = Serial Number Machine',
                chip_scrap: '<i class="fa-solid fa-ban" style="color:#64748b;"></i> Scrap (<code>Wastes</code>) = Diabaikan',
                kpi_invalid_pct: '% Tidak Sesuai Rule',
                kpi_valid_pct: '% Sesuai Rule (Valid)',
                kpi_rule_breakdown: 'Rincian Valid per Rule',
                kpi_total_scrap: 'Total Dievaluasi & Scrap',
                sec_by_klas: 'Persentase Tidak Sesuai per Kategori KLAS',
                sec_by_dept: 'Persentase Tidak Sesuai per Departemen',
                click_row_hint: 'Klik baris untuk filter detail',
                col_klas_cat: 'Kategori KLAS',
                col_total: 'Total',
                col_valid: 'Sesuai',
                col_invalid: 'Tidak Sesuai',
                col_pct_invalid: '% Tidak Sesuai',
                sec_detail: 'Detail Item Master Barang',
                opt_st_invalid: 'Hanya Tidak Sesuai Rule',
                opt_st_non_scrap: 'Semua Non-Scrap (Valid & Tidak Sesuai)',
                opt_st_valid: 'Hanya Sesuai Rule (Valid)',
                opt_st_ignored: 'Scrap (Diabaikan)',
                opt_all_klas: 'Semua KLAS',
                opt_all_dept: 'Semua Departemen',
                opt_rule_all: 'Semua Rule',
                rule_invalid: 'Tidak Sesuai Rule',
                rule_fi: 'Winline FI.. (FIX)',
                rule_rm: 'Raw Material - Winline',
                rule_fg: 'Finished Goods - Winline',
                rule_mold: 'Winline Ext - Mold',
                rule_machine_sn: 'Machine SN (Cost Center)',
                rule_scrap: 'Scrap / Wastes (Diabaikan)',
                ph_detail_search: 'Cari Kode, Uraian, Nama Winline...',
                opt_pg_100: '100 / hal',
                opt_pg_250: '250 / hal',
                opt_pg_500: '500 / hal',
                btn_reset_filter: 'Reset Filter',
                col_plant: 'Plant',
                col_item_code: 'Kode Barang',
                col_item_name: 'Uraian Barang',
                col_unit: 'Satuan',
                col_klas: 'KLAS',
                col_dept: 'Departemen',
                col_status: 'Status',
                col_rule_ref: 'Aturan / Referensi',
                col_note: 'Keterangan',
                btn_prev: 'Sebelumnya',
                btn_next: 'Berikutnya',
                loading_calc: 'Menghitung...',
                loading_winline: 'Mengambil master Winline & mengevaluasi kode...',
                no_data: 'Tidak ada data.',
                no_filtered_item: 'Tidak ada item untuk filter saat ini.',
                no_matching_filter: 'Tidak ada item sesuai filter',
                kpi_inv_sub: '{inv} dari {tot} item non-Scrap',
                kpi_val_sub: '{val} item sesuai rule (Ref Winline: {ref} kode)',
                kpi_scrap_sub: 'Scrap diabaikan: {scrap} (Total master: {all})',
                rule_line_fi: '• FI.. (Winline):',
                rule_line_rm: '• Raw Material Winline:',
                rule_line_fg: '• Finished Goods Winline:',
                rule_line_mold: '• Mold Winline Ext (FM/B):',
                rule_line_machine: '• Machine SN (Cost Center):',
                winline_warn: 'Peringatan Koneksi Winline: {err}',
                winline_warn_fallback: 'Gagal query doge_wh..v_WinlineMaterialsList. Raw Material Winline mungkin terbaca tidak valid.',
                detail_count: '{n} item ditampilkan',
                page_info: 'Menampilkan {from}–{to} dari {tot} item',
                page_num: 'Hal {cur} / {tot}',
                st_invalid: 'TIDAK SESUAI',
                st_valid: 'SESUAI',
                st_ignored: 'DIABAIKAN',
                code_click_tip: 'Klik untuk melihat detail dokumen bc_1ab2',
                note_scrap: 'Kategori Scrap diabaikan sesuai rule.',
                note_empty: 'Kode barang kosong.',
                note_fi: 'Memenuhi rule awalan FI.. (Winline).',
                note_rm: 'Terdaftar di v_WinlineMaterialsList.',
                note_fg: 'Awalan B31/D31 dengan satuan {arg}.',
                note_fg_3031: 'Memenuhi rule awalan {arg}.. (Valid Winline Finished Goods).',
                note_mold_fm: 'Kategori Mold dengan kode Mold (FM..).',
                note_mold_b: 'Kategori Mold dengan kode Mold Base (B..).',
                note_machine_cc: 'Serial Number Machine dengan keterangan COST CENTER (Valid).',
                note_inv_default: 'Tidak berawalan FI.., tidak ada di v_WinlineMaterialsList, dan bukan FG/Mold valid.',
                note_inv_fg_unit: "Awalan B31/D31 tetapi satuan '{arg}' (wajib PR atau NPR).",
                note_inv_mold: 'Kategori Mold wajib berkode FM.. (Mold), B.. (Mold Base), atau FI.. (Winline).',
                note_inv_rm: 'Raw Material tidak ditemukan pada doge_wh..v_WinlineMaterialsList (dan bukan FI..).',
                mdl_title: 'Detail Dokumen bc_1ab2',
                mdl_master_sub: 'Uraian Master: ',
                mdl_loading: 'Mengambil detail transaksi bc_1ab2...',
                mdl_all_plants: 'Semua Plant',
                mdl_all_dir: 'Semua Arah (Masuk & Keluar)',
                mdl_dir_in: 'Masuk (AB = A)',
                mdl_dir_out: 'Keluar (AB = B)',
                mdl_search_ph: 'Cari No AJU, No Daftar, Bukti, Pihak, Invoice...',
                mdl_th_bc: 'BC',
                mdl_th_dir: 'Arah',
                mdl_th_nodaf: 'No. Daftar',
                mdl_th_tgldaf: 'Tgl Daftar',
                mdl_th_aju: 'Nomor AJU',
                mdl_th_bukti: 'No. Bukti / SJ / Invoice',
                mdl_th_party: 'Supplier / Customer',
                mdl_th_qty: 'Qty',
                mdl_th_uraian: 'Uraian (bc_1ab2)',
                mdl_empty: 'Belum ada data transaksi di <code>bc_1ab2</code> untuk filter ini.',
                mdl_kpi_total: 'Total Transaksi:',
                mdl_kpi_limit: '(tampil {n} terbaru)',
                mdl_kpi_aju: 'Dokumen AJU Unik:',
                mdl_kpi_in: 'Masuk (A):',
                mdl_kpi_out: 'Keluar (B):',
                mdl_badge_in: 'Masuk (A)',
                mdl_badge_out: 'Keluar (B)',
                alert_no_excel_data: 'Data belum siap atau library Excel belum termuat.',
                alert_no_modal_excel: 'Tidak ada data transaksi untuk diekspor.',
                xls_title: 'REPORT CEK KODE BARANG VALID (STANDAR WINLINE ERP)',
                xls_sheet_summary: 'Ringkasan & Persentase',
                xls_sheet_detail: 'Detail Item',
                xls_sheet_docs: 'Dokumen bc_1ab2',
                hist_title: 'History Dokumen Pabean (bc_1ab2)',
                hist_sub_found: 'Ditemukan {rows} baris transaksi mutasi pabean across {aju} Dokumen AJU',
                hist_stat_total: 'TOTAL TRANSAKSI',
                hist_stat_masuk: 'MASUK (INBOUND / IDN)',
                hist_stat_keluar: 'KELUAR (OUTBOUND / DN)',
                hist_stat_aju: 'TOTAL DOKUMEN AJU',
                hist_dir_all: 'Semua Arah',
                hist_dir_in: 'Masuk (IDN)',
                hist_dir_out: 'Keluar (DN)',
                hist_bc_all: '-- Semua Dokumen BC --',
                hist_range_lbl: 'Range Cek IDN:',
                hist_range_0: '0 Hari (Tgl Sama)',
                hist_range_n: '± {n} Hari',
                hist_range_30: '± 30 Hari (Maksimal)',
                hist_btn_check_all: 'Cek Semua IDN / DN',
                hist_checking_all: 'Memeriksa Semua...',
                hist_th_bc: 'Dokumen BC',
                hist_th_aju: 'Nomor AJU (Klik Detail)',
                hist_th_nodaf: 'No Daftar',
                hist_th_tgldaf: 'Tgl Daftar',
                hist_th_bukti: 'Nomor Bukti (SJ/Inv)',
                hist_th_partner: 'Partner (Pemasok / Penerima)',
                hist_th_rec: 'Status Rekonsiliasi (IDN / DN)',
                hist_footer_tip: 'Klik pada <strong>Nomor AJU</strong> untuk melihat rincian dokumen pabean, atau klik tombol <strong>Cek IDN/DN</strong> untuk memeriksa mutasi Winline ERP / Order2Cash.',
                hist_btn_chk_idn: 'Cek IDN',
                hist_btn_chk_dn: 'Cek DN',
                hist_chk_loading: 'Cek...',
                hist_not_found: 'Tidak Ditemukan',
                hist_variant_info: 'Termasuk kode varian/lama:',
                hist_doc_in: 'BC {bc} Masuk',
                hist_doc_out: 'BC {bc} Keluar',
                rec_title_in: 'Hasil Rekonsiliasi IDN (Delivery Note Masuk)',
                rec_title_out: 'Hasil Rekonsiliasi DN (Delivery Note Keluar / Order2Cash)',
                rec_ceisa_hdr: 'DOKUMEN BEA CUKAI (CEISA 4.0)',
                rec_erp_hdr: 'REKONSILIASI WINLINE ERP / ORDER2CASH',
                rec_match_ok: 'Kuantitas Sempurna Cocok (Match 100%)',
                rec_match_diff: 'Perbedaan Kuantitas Ditemukan',
                rec_badge_ok: 'COCOK',
                rec_badge_diff: 'BEDA QTY',
                rec_erp_lines: 'Rincian Baris Barang di ERP / Delivery Note:',
                rec_not_found_title: 'Pengecekan {tp} Winline',
                rec_not_found_msg: 'Tidak ditemukan catatan mutasi delivery note yang cocok di Winline ERP.',
                aju_title: 'Rincian Dokumen Pabean:',
                aju_sub: 'Informasi Header, Lampiran & Item Barang',
                aju_tab_hdr: 'Header Dokumen',
                aju_tab_brg: 'Rincian Barang',
                aju_tab_dok: 'Dokumen Lampiran',
                aju_tab_resp: 'Respon & SPPB',
            },
            en: {
                doc_title: 'Valid Code Check Report (Winline Standard) - CEISA 4.0',
                page_title: 'Valid Item Code Report (Winline ERP Standard)',
                page_sub: 'Measures item code compliance in <code>bc_material</code> against Winline ERP master (<code>doge_wh..v_WinlineMaterialsList</code>) &amp; Winline Ext.',
                lbl_plant: 'Plant:',
                opt_all_plants: 'ALL PLANTS (ALL FRAMAS)',
                lbl_scope: 'Scope:',
                opt_scope_plant: 'Per Plant Rows (bc_material)',
                opt_scope_distinct: 'Unique Codes (DISTINCT KODE_BARANG)',
                btn_reload: 'Refresh Analysis',
                btn_print_sum: 'Print Summary',
                btn_print_full: 'Print + Details',
                btn_export: 'Export Excel',
                btn_close: 'Close',
                print_doc_title: 'VALID ITEM CODE COMPLIANCE REPORT (WINLINE ERP STANDARD)',
                print_date_lbl: 'Print Date:',
                print_plant_lbl: 'Plant Scope:',
                print_basis_lbl: 'Scope:',
                print_ref_lbl: 'ERP Reference:',
                print_customs_lbl: 'Customs System:',
                print_aud_lbl: 'Distribution:',
                sig_prep: 'Prepared By,',
                sig_rev: 'Reviewed / Approved By,',
                sig_ver: 'Acknowledged By,',
                chip_fi: '<i class="fa-solid fa-circle-check" style="color:#52c41a;"></i> <code>FI..</code> = Confirmed Winline Code',
                chip_rm: '<i class="fa-solid fa-database" style="color:#1890ff;"></i> Listed in <code>doge_wh..v_WinlineMaterialsList</code> = Raw Material - Winline',
                chip_fg: '<i class="fa-solid fa-box" style="color:#722ed1;"></i> <code>30.. / 31..</code> (All) or <code>B31.. / D31..</code> + Unit <code>PR/NPR</code> = Finished Goods - Winline',
                chip_mold: '<i class="fa-solid fa-cubes" style="color:#fa8c16;"></i> MOLD Only (Winline Ext): <code>FM..</code> or <code>B..</code> (Mold Base)',
                chip_machine: '<i class="fa-solid fa-gears" style="color:#13c2c2;"></i> MACHINE Only: Desc contains <code>COST CENTER : ..</code> = Machine Serial Number',
                chip_scrap: '<i class="fa-solid fa-ban" style="color:#64748b;"></i> Scrap (<code>Wastes</code>) = Ignored',
                kpi_invalid_pct: '% Non-Compliant',
                kpi_valid_pct: '% Compliant (Valid)',
                kpi_rule_breakdown: 'Valid Breakdown by Rule',
                kpi_total_scrap: 'Total Evaluated & Scrap',
                sec_by_klas: 'Non-Compliance Rate by KLAS Category',
                sec_by_dept: 'Non-Compliance Rate by Department',
                click_row_hint: 'Click a row to filter details',
                col_klas_cat: 'KLAS Category',
                col_total: 'Total',
                col_valid: 'Valid',
                col_invalid: 'Non-Compliant',
                col_pct_invalid: '% Non-Compliant',
                sec_detail: 'Master Item Details',
                opt_st_invalid: 'Non-Compliant Only',
                opt_st_non_scrap: 'All Non-Scrap (Valid & Non-Compliant)',
                opt_st_valid: 'Compliant Only (Valid)',
                opt_st_ignored: 'Scrap (Ignored)',
                opt_all_klas: 'All KLAS',
                opt_all_dept: 'All Departments',
                opt_rule_all: 'All Rules',
                rule_invalid: 'Non-Compliant',
                rule_fi: 'Winline FI.. (Confirmed)',
                rule_rm: 'Raw Material - Winline',
                rule_fg: 'Finished Goods - Winline',
                rule_mold: 'Winline Ext - Mold',
                rule_machine_sn: 'Machine SN (Cost Center)',
                rule_scrap: 'Scrap / Wastes (Ignored)',
                ph_detail_search: 'Search Code, Description, Winline Name...',
                opt_pg_100: '100 / page',
                opt_pg_250: '250 / page',
                opt_pg_500: '500 / page',
                btn_reset_filter: 'Reset Filter',
                col_plant: 'Plant',
                col_item_code: 'Item Code',
                col_item_name: 'Item Description',
                col_unit: 'Unit',
                col_klas: 'KLAS',
                col_dept: 'Department',
                col_status: 'Status',
                col_rule_ref: 'Rule / Reference',
                col_note: 'Remarks',
                btn_prev: 'Previous',
                btn_next: 'Next',
                loading_calc: 'Calculating...',
                loading_winline: 'Fetching Winline master & evaluating codes...',
                no_data: 'No data available.',
                no_filtered_item: 'No items match the current filters.',
                no_matching_filter: 'No matching items',
                kpi_inv_sub: '{inv} of {tot} non-Scrap items',
                kpi_val_sub: '{val} compliant items (Winline Ref: {ref} codes)',
                kpi_scrap_sub: 'Scrap ignored: {scrap} (Total master: {all})',
                rule_line_fi: '• FI.. (Winline):',
                rule_line_rm: '• Raw Material - Winline:',
                rule_line_fg: '• Finished Goods - Winline:',
                rule_line_mold: '• Mold - Winline Ext (FM/B):',
                rule_line_machine: '• Machine SN (Cost Center):',
                winline_warn: 'Winline Connection Warning: {err}',
                winline_warn_fallback: 'Failed querying doge_wh..v_WinlineMaterialsList. Raw Material - Winline items may appear non-compliant.',
                detail_count: '{n} items shown',
                page_info: 'Showing {from}–{to} of {tot} items',
                page_num: 'Page {cur} / {tot}',
                st_invalid: 'NON-COMPLIANT',
                st_valid: 'VALID',
                st_ignored: 'IGNORED',
                code_click_tip: 'Click to view document details in bc_1ab2',
                note_scrap: 'Scrap category is ignored per validation rule.',
                note_empty: 'Item code is empty.',
                note_fi: 'Matches Winline FI.. prefix rule.',
                note_rm: 'Found in doge_wh..v_WinlineMaterialsList.',
                note_fg: 'Prefix B31/D31 with unit {arg}.',
                note_fg_3031: 'Matches {arg}.. prefix rule (Valid Winline Finished Goods).',
                note_mold_fm: 'Mold category with Mold code (FM..).',
                note_mold_b: 'Mold category with Mold Base code (B..).',
                note_machine_cc: 'Machine Serial Number containing COST CENTER in description (Valid).',
                note_inv_default: 'Does not start with FI.., not found in v_WinlineMaterialsList, and not a valid FG/Mold code.',
                note_inv_fg_unit: "Prefix B31/D31 but unit is '{arg}' (must be PR or NPR).",
                note_inv_mold: 'Mold items must start with FM.. (Mold), B.. (Mold Base), or FI.. (Winline).',
                note_inv_rm: 'Raw Material not found in doge_wh..v_WinlineMaterialsList (and not FI..).',
                mdl_title: 'Document Details (bc_1ab2)',
                mdl_master_sub: 'Master Description: ',
                mdl_loading: 'Loading bc_1ab2 transaction details...',
                mdl_all_plants: 'All Plants',
                mdl_all_dir: 'All Directions (In & Out)',
                mdl_dir_in: 'Inbound (AB = A)',
                mdl_dir_out: 'Outbound (AB = B)',
                mdl_search_ph: 'Search AJU No, Reg No, Doc No, Partner, Invoice...',
                mdl_th_bc: 'BC',
                mdl_th_dir: 'Dir',
                mdl_th_nodaf: 'Reg. No',
                mdl_th_tgldaf: 'Reg. Date',
                mdl_th_aju: 'AJU Number',
                mdl_th_bukti: 'Evidence / DN / Invoice',
                mdl_th_party: 'Supplier / Customer',
                mdl_th_qty: 'Qty',
                mdl_th_uraian: 'Description (bc_1ab2)',
                mdl_empty: 'No transaction records in <code>bc_1ab2</code> for this filter.',
                mdl_kpi_total: 'Total Transactions:',
                mdl_kpi_limit: '(showing latest {n})',
                mdl_kpi_aju: 'Unique AJU Docs:',
                mdl_kpi_in: 'Inbound (A):',
                mdl_kpi_out: 'Outbound (B):',
                mdl_badge_in: 'Inbound (A)',
                mdl_badge_out: 'Outbound (B)',
                alert_no_excel_data: 'Report data is not ready or Excel library failed to load.',
                alert_no_modal_excel: 'No transaction rows to export.',
                xls_title: 'VALID ITEM CODE REPORT (WINLINE ERP STANDARD)',
                xls_sheet_summary: 'Summary & Rates',
                xls_sheet_detail: 'Item Details',
                xls_sheet_docs: 'Docs bc_1ab2',
                hist_title: 'Customs Document History (bc_1ab2)',
                hist_sub_found: 'Found {rows} customs mutation rows across {aju} AJU Documents',
                hist_stat_total: 'TOTAL TRANSACTIONS',
                hist_stat_masuk: 'INBOUND (IDN)',
                hist_stat_keluar: 'OUTBOUND (DN)',
                hist_stat_aju: 'TOTAL AJU DOCS',
                hist_dir_all: 'All Directions',
                hist_dir_in: 'Inbound (IDN)',
                hist_dir_out: 'Outbound (DN)',
                hist_bc_all: '-- All BC Docs --',
                hist_range_lbl: 'IDN Check Range:',
                hist_range_0: '0 Days (Exact Date)',
                hist_range_n: '± {n} Days',
                hist_range_30: '± 30 Days (Max)',
                hist_btn_check_all: 'Check All IDN / DN',
                hist_checking_all: 'Checking All...',
                hist_th_bc: 'BC Doc',
                hist_th_aju: 'AJU Number (Click Detail)',
                hist_th_nodaf: 'Reg No',
                hist_th_tgldaf: 'Reg Date',
                hist_th_bukti: 'Evidence No (SJ/Inv)',
                hist_th_partner: 'Partner (Supplier / Consignee)',
                hist_th_rec: 'Reconciliation Status (IDN / DN)',
                hist_footer_tip: 'Click an <strong>AJU Number</strong> to view full customs details, or click <strong>Check IDN/DN</strong> to verify Winline ERP / Order2Cash records.',
                hist_btn_chk_idn: 'Check IDN',
                hist_btn_chk_dn: 'Check DN',
                hist_chk_loading: 'Checking...',
                hist_not_found: 'Not Found',
                hist_variant_info: 'Includes old/variant codes:',
                hist_doc_in: 'BC {bc} In',
                hist_doc_out: 'BC {bc} Out',
                rec_title_in: 'IDN Reconciliation Result (Inbound Delivery Note)',
                rec_title_out: 'DN Reconciliation Result (Outbound Delivery Note / Order2Cash)',
                rec_ceisa_hdr: 'CUSTOMS DOCUMENT (CEISA 4.0)',
                rec_erp_hdr: 'WINLINE ERP / ORDER2CASH RECONCILIATION',
                rec_match_ok: 'Quantity Perfect Match (100%)',
                rec_match_diff: 'Quantity Discrepancy Found',
                rec_badge_ok: 'MATCH',
                rec_badge_diff: 'QTY DIFF',
                rec_erp_lines: 'ERP / Delivery Note Item Breakdown:',
                rec_not_found_title: 'Winline {tp} Check',
                rec_not_found_msg: 'No matching delivery note record found in Winline ERP.',
                aju_title: 'Customs Document Details:',
                aju_sub: 'Header Information, Attachments & Item Details',
                aju_tab_hdr: 'Document Header',
                aju_tab_brg: 'Item Details',
                aju_tab_dok: 'Attached Documents',
                aju_tab_resp: 'Responses & SPPB',
            }
        };

        let currentLang = (() => {
            const p = new URLSearchParams(window.location.search).get('lang');
            if (p === 'id' || p === 'en') return p;
            try {
                const s1 = localStorage.getItem('ceisa_valid_code_lang');
                if (s1 === 'id' || s1 === 'en') return s1;
            } catch (e) {}
            return 'en';
        })();

        function t(key, params = {}) {
            const dict = VALID_CODE_I18N[currentLang] || VALID_CODE_I18N.id;
            let str = (dict[key] !== undefined) ? dict[key] : (VALID_CODE_I18N.id[key] || key);
            for (const p in params) {
                str = str.replace(new RegExp('\\{' + p + '\\}', 'g'), params[p]);
            }
            return str;
        }

        function setLanguage(lang) {
            currentLang = (lang === 'en') ? 'en' : 'id';
            try { localStorage.setItem('ceisa_valid_code_lang', currentLang); } catch (e) {}
            applyTranslations();
        }

        function applyTranslations() {
            document.documentElement.lang = currentLang;
            document.title = t('doc_title');
            const btnId = document.getElementById('btnLangId');
            const btnEn = document.getElementById('btnLangEn');
            if (btnId) btnId.classList.toggle('active', currentLang === 'id');
            if (btnEn) btnEn.classList.toggle('active', currentLang === 'en');

            document.querySelectorAll('[data-i18n]').forEach(el => {
                el.innerText = t(el.getAttribute('data-i18n'));
            });
            document.querySelectorAll('[data-i18n-html]').forEach(el => {
                el.innerHTML = t(el.getAttribute('data-i18n-html'));
            });
            document.querySelectorAll('[data-i18n-ph]').forEach(el => {
                el.placeholder = t(el.getAttribute('data-i18n-ph'));
            });

            if (rawReportData) {
                renderSummary(rawReportData);
                renderBreakdown('tbodyByKlas', rawReportData.by_klas, 'klas');
                renderBreakdown('tbodyByDept', rawReportData.by_dept, 'dept');
                populateFilterOptions(rawReportData);
                renderDetailTable();
            }
            if (document.getElementById('modalBc1ab2Docs')?.classList.contains('open')) {
                if (modalBc1ab2State.summary) renderBc1ab2ModalKpi(modalBc1ab2State.summary);
                renderBc1ab2ModalTable();
            }
        }

        function formatRuleLabel(ruleKey, fallback) {
            if (ruleKey === 'WINLINE_FI') return t('rule_fi');
            if (ruleKey === 'WINLINE_RM') return t('rule_rm');
            if (ruleKey === 'WINLINE_FG') return t('rule_fg');
            if (ruleKey === 'WINLINE_EXT_MOLD') return fallback && currentLang === 'id' ? fallback : t('rule_mold');
            if (ruleKey === 'WINLINE_MACHINE_SN') return t('rule_machine_sn');
            if (ruleKey === 'SCRAP_IGNORED') return t('rule_scrap');
            if (ruleKey === 'INVALID') return t('rule_invalid');
            return fallback || ruleKey;
        }

        function formatItemNote(it) {
            if (it.note_key) {
                let arg = it.note_arg || '';
                if (arg === '(Kosong)' && currentLang === 'en') arg = '(Empty)';
                return t(it.note_key, { arg });
            }
            return it.note || '';
        }

        function applyCurrentTheme(th) {
            if (!th) {
                const urlParams = new URLSearchParams(window.location.search);
                th = urlParams.get('theme') || localStorage.getItem('ceisa_theme') || 'light';
            }
            if (th !== 'light' && th !== 'dark') th = 'light';
            document.documentElement.setAttribute('data-theme', th);
            document.documentElement.style.colorScheme = th;
        }
        applyCurrentTheme();
        window.addEventListener('message', e => {
            if (e.data && e.data.type === 'SET_THEME') applyCurrentTheme(e.data.theme);
            if (e.data && e.data.type === 'SET_LANG' && (e.data.lang === 'id' || e.data.lang === 'en')) {
                setLanguage(e.data.lang);
            }
        });

        function escHtml(s) {
            return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
        }

        function fmtNum(n) {
            return Number(n || 0).toLocaleString(currentLang === 'en' ? 'en-US' : 'id-ID');
        }

        function fmtPct(n) {
            return Number(n || 0).toFixed(2) + '%';
        }

        function getPctColor(pct) {
            const v = Number(pct || 0);
            if (v >= 50) return '#cf1322';
            if (v >= 20) return '#fa541c';
            if (v > 0)   return '#fa8c16';
            return '#389e0d';
        }

        function renderPctBar(pct) {
            const c = getPctColor(pct);
            const w = Math.min(100, Math.max(0, Number(pct || 0)));
            return `
                <div class="pct-bar-wrap">
                    <div class="pct-bar-track"><div class="pct-bar-fill" style="width:${w}%; background:${c};"></div></div>
                    <span class="pct-text" style="color:${c};">${fmtPct(w)}</span>
                </div>
            `;
        }

        async function runAnalysis() {
            const plant = document.getElementById('selPlant').value;
            const scope = document.getElementById('selScope').value;

            document.getElementById('tbodyByKlas').innerHTML = `<tr><td colspan="6" style="text-align:center; padding:16px;"><i class="fa-solid fa-spinner fa-spin"></i> ${escHtml(t('loading_calc'))}</td></tr>`;
            document.getElementById('tbodyByDept').innerHTML = `<tr><td colspan="6" style="text-align:center; padding:16px;"><i class="fa-solid fa-spinner fa-spin"></i> ${escHtml(t('loading_calc'))}</td></tr>`;
            document.getElementById('tbodyDetail').innerHTML = `<tr><td colspan="10" style="text-align:center; padding:18px;"><i class="fa-solid fa-spinner fa-spin"></i> ${escHtml(t('loading_winline'))}</td></tr>`;

            try {
                const res = await fetch(`material_valid_code.php?action=analyze&plant=${encodeURIComponent(plant)}&scope=${encodeURIComponent(scope)}`);
                const json = await res.json();
                if (!json || json.status !== 'OK') {
                    throw new Error(json?.message || 'Error');
                }
                rawReportData = json;

                const warnEl = document.getElementById('winlineWarnBanner');
                if (!json.winline_ok) {
                    warnEl.style.display = 'block';
                    warnEl.innerText = t('winline_warn', { err: json.winline_error || t('winline_warn_fallback') });
                } else {
                    warnEl.style.display = 'none';
                }

                renderSummary(json);
                renderBreakdown('tbodyByKlas', json.by_klas, 'klas');
                renderBreakdown('tbodyByDept', json.by_dept, 'dept');
                populateFilterOptions(json);
                applyDetailFilters(true);
            } catch (err) {
                document.getElementById('tbodyDetail').innerHTML = `<tr><td colspan="10" style="text-align:center; color:#cf1322; padding:16px;">${escHtml(err.message)}</td></tr>`;
            }
        }

        function renderSummary(json) {
            const s = json.summary || {};
            const r = s.rules || {};
            document.getElementById('kpiInvalidPct').innerText = fmtPct(s.invalid_pct);
            document.getElementById('kpiInvalidSub').innerText = t('kpi_inv_sub', { inv: fmtNum(s.invalid_total), tot: fmtNum(s.non_scrap_total) });

            document.getElementById('kpiValidPct').innerText = fmtPct(s.valid_pct);
            document.getElementById('kpiValidSub').innerText = t('kpi_val_sub', { val: fmtNum(s.valid_total), ref: fmtNum(json.winline_ref_count) });

            document.getElementById('kpiRuleBreakdown').innerHTML =
                `<div>${escHtml(t('rule_line_fi'))} <b>${fmtNum(r.WINLINE_FI)}</b></div>` +
                `<div>${escHtml(t('rule_line_rm'))} <b>${fmtNum(r.WINLINE_RM)}</b></div>` +
                `<div>${escHtml(t('rule_line_fg'))} <b>${fmtNum(r.WINLINE_FG)}</b></div>` +
                `<div>${escHtml(t('rule_line_mold'))} <b>${fmtNum(r.WINLINE_EXT_MOLD)}</b></div>` +
                `<div>${escHtml(t('rule_line_machine'))} <b>${fmtNum(r.WINLINE_MACHINE_SN)}</b></div>`;

            document.getElementById('kpiTotalNonScrap').innerText = fmtNum(s.non_scrap_total);
            document.getElementById('kpiScrapInfo').innerText = t('kpi_scrap_sub', { scrap: fmtNum(s.scrap_ignored), all: fmtNum(s.total_master_rows) });
        }

        function renderBreakdown(tbodyId, rows, filterType) {
            const tb = document.getElementById(tbodyId);
            if (!rows || rows.length === 0) {
                tb.innerHTML = `<tr><td colspan="6" style="text-align:center; padding:12px;">${escHtml(t('no_data'))}</td></tr>`;
                return;
            }
            const activeVal = document.getElementById(filterType === 'klas' ? 'fltKlas' : 'fltDept').value;
            tb.innerHTML = rows.map((row, idx) => {
                const isSel = (activeVal && activeVal === row.name) ? 'selected-row' : '';
                return `
                    <tr class="clickable-row ${isSel}" onclick="selectBreakdownFilter('${filterType}', '${escHtml(row.name).replace(/'/g, "\\'")}')">
                        <td>${idx + 1}</td>
                        <td style="font-weight:700;">${escHtml(row.name)}</td>
                        <td style="text-align:right; font-variant-numeric:tabular-nums;">${fmtNum(row.total)}</td>
                        <td style="text-align:right; color:#389e0d; font-weight:600; font-variant-numeric:tabular-nums;">${fmtNum(row.valid)}</td>
                        <td style="text-align:right; color:#cf1322; font-weight:700; font-variant-numeric:tabular-nums;">${fmtNum(row.invalid)}</td>
                        <td>${renderPctBar(row.invalid_pct)}</td>
                    </tr>
                `;
            }).join('');
        }

        function populateFilterOptions(json) {
            const fltK = document.getElementById('fltKlas');
            const prevK = fltK.value;
            fltK.innerHTML = `<option value="">${escHtml(t('opt_all_klas'))}</option>` +
                (json.by_klas || []).map(x => `<option value="${escHtml(x.name)}">${escHtml(x.name)} (${fmtPct(x.invalid_pct)})</option>`).join('');
            if (prevK) fltK.value = prevK;

            const fltD = document.getElementById('fltDept');
            const prevD = fltD.value;
            fltD.innerHTML = `<option value="">${escHtml(t('opt_all_dept'))}</option>` +
                (json.by_dept || []).map(x => `<option value="${escHtml(x.name)}">${escHtml(x.name)} (${fmtPct(x.invalid_pct)})</option>`).join('');
            if (prevD) fltD.value = prevD;
        }

        function selectBreakdownFilter(type, val) {
            const el = document.getElementById(type === 'klas' ? 'fltKlas' : 'fltDept');
            el.value = (el.value === val) ? '' : val;
            if (rawReportData) {
                renderBreakdown('tbodyByKlas', rawReportData.by_klas, 'klas');
                renderBreakdown('tbodyByDept', rawReportData.by_dept, 'dept');
            }
            applyDetailFilters(true);
        }

        function resetDetailFilters() {
            document.getElementById('fltStatus').value = 'INVALID';
            document.getElementById('fltKlas').value = '';
            document.getElementById('fltDept').value = '';
            document.getElementById('fltRule').value = '';
            document.getElementById('fltSearch').value = '';
            if (rawReportData) {
                renderBreakdown('tbodyByKlas', rawReportData.by_klas, 'klas');
                renderBreakdown('tbodyByDept', rawReportData.by_dept, 'dept');
            }
            applyDetailFilters(true);
        }

        function debouncedFilter() {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => applyDetailFilters(true), 180);
        }

        function applyDetailFilters(resetPage = false) {
            if (!rawReportData) return;
            if (resetPage) currentPage = 1;

            const st   = document.getElementById('fltStatus').value;
            const kl   = document.getElementById('fltKlas').value;
            const dp   = document.getElementById('fltDept').value;
            const rl   = document.getElementById('fltRule').value;
            const q    = document.getElementById('fltSearch').value.trim().toLowerCase();
            const all  = rawReportData.items || [];

            filteredDetailItems = all.filter(it => {
                if (st === 'NON_SCRAP' && it.status === 'IGNORED') return false;
                if (st === 'INVALID' && it.status !== 'INVALID') return false;
                if (st === 'VALID' && it.status !== 'VALID') return false;
                if (st === 'IGNORED' && it.status !== 'IGNORED') return false;
                if (kl && it.klas !== kl) return false;
                if (dp) {
                    if (dp === '(Tanpa Dept)') {
                        if (it.dept !== '(Tanpa Dept)') return false;
                    } else if (!it.dept.split(',').map(s => s.trim()).includes(dp)) {
                        return false;
                    }
                }
                if (rl && it.rule_key !== rl) return false;
                if (q) {
                    const hay = `${it.kode_barang} ${it.uraian} ${it.winline_name} ${it.note} ${formatItemNote(it)} ${it.klas} ${it.dept}`.toLowerCase();
                    if (!hay.includes(q)) return false;
                }
                return true;
            });

            renderDetailTable();
        }

        function changePage(delta) {
            const pageSize = parseInt(document.getElementById('fltPageSize').value, 10) || 100;
            const totalPages = Math.max(1, Math.ceil(filteredDetailItems.length / pageSize));
            const next = Math.min(totalPages, Math.max(1, currentPage + delta));
            if (next !== currentPage) {
                currentPage = next;
                renderDetailTable();
            }
        }

        function renderDetailTable() {
            const total = filteredDetailItems.length;
            const pageSize = parseInt(document.getElementById('fltPageSize').value, 10) || 100;
            const totalPages = Math.max(1, Math.ceil(total / pageSize));
            if (currentPage > totalPages) currentPage = totalPages;

            const startIdx = (currentPage - 1) * pageSize;
            const slice = filteredDetailItems.slice(startIdx, startIdx + pageSize);

            document.getElementById('detailCountBadge').innerText = t('detail_count', { n: fmtNum(total) });
            document.getElementById('pageInfo').innerText = total > 0
                ? t('page_info', { from: fmtNum(startIdx + 1), to: fmtNum(startIdx + slice.length), tot: fmtNum(total) })
                : t('no_matching_filter');
            document.getElementById('pageNumberText').innerText = t('page_num', { cur: currentPage, tot: totalPages });
            document.getElementById('btnPrevPage').disabled = (currentPage <= 1);
            document.getElementById('btnNextPage').disabled = (currentPage >= totalPages);

            const tb = document.getElementById('tbodyDetail');
            if (slice.length === 0) {
                tb.innerHTML = `<tr><td colspan="10" style="text-align:center; padding:18px; color:var(--text-muted);">${escHtml(t('no_filtered_item'))}</td></tr>`;
                return;
            }

            tb.innerHTML = slice.map((it, idx) => {
                let badgeHtml = `<span class="badge badge-invalid"><i class="fa-solid fa-xmark"></i> ${escHtml(t('st_invalid'))}</span>`;
                if (it.status === 'VALID') {
                    badgeHtml = `<span class="badge badge-valid"><i class="fa-solid fa-check"></i> ${escHtml(t('st_valid'))}</span>`;
                } else if (it.status === 'IGNORED') {
                    badgeHtml = `<span class="badge badge-ignored"><i class="fa-solid fa-ban"></i> ${escHtml(t('st_ignored'))}</span>`;
                }
                const winRef = it.winline_name ? `<div style="font-size:10px; color:var(--text-muted); margin-top:2px;">Winline: ${escHtml(it.winline_name)}</div>` : '';
                return `
                    <tr>
                        <td>${startIdx + idx + 1}</td>
                        <td><span class="mono" style="font-weight:600;">${escHtml(it.cmp_id || '-')}</span></td>
                        <td class="mono"><a href="javascript:void(0)" class="code-link" onclick="openBc1ab2Modal('${escHtml(it.kode_barang).replace(/'/g, "\\'")}', '${escHtml(it.cmp_id || '').replace(/'/g, "\\'")}', '${escHtml(it.uraian || '').replace(/'/g, "\\'")}')" title="${escHtml(t('code_click_tip'))}">${escHtml(it.kode_barang)} <i class="fa-solid fa-file-invoice" style="font-size:10px; opacity:0.75;"></i></a></td>
                        <td>${escHtml(it.uraian || '-')}</td>
                        <td><span class="mono">${escHtml(it.satuan || '-')}</span></td>
                        <td>${escHtml(it.klas)}</td>
                        <td>${escHtml(it.dept)}</td>
                        <td>${badgeHtml}</td>
                        <td><span class="badge badge-rule">${escHtml(formatRuleLabel(it.rule_key, it.rule_label))}</span>${winRef}</td>
                        <td style="font-size:10.5px; color:var(--text-muted);">${escHtml(formatItemNote(it))}</td>
                    </tr>
                `;
            }).join('');
        }

        function exportReportExcel() {
            if (!rawReportData || typeof XLSX === 'undefined') {
                alert(t('alert_no_excel_data'));
                return;
            }
            const s = rawReportData.summary || {};
            const r = s.rules || {};

            const summaryRows = [
                [t('xls_title')],
                [t('col_plant'), rawReportData.plant, t('lbl_scope'), rawReportData.scope],
                [t('kpi_total_scrap'), s.non_scrap_total, t('opt_st_ignored'), s.scrap_ignored],
                [t('opt_st_valid'), s.valid_total, t('kpi_valid_pct'), s.valid_pct + '%'],
                [t('rule_invalid'), s.invalid_total, t('kpi_invalid_pct'), s.invalid_pct + '%'],
                [],
                [t('kpi_rule_breakdown'), t('col_total')],
                [t('rule_fi'), r.WINLINE_FI || 0],
                [t('rule_rm'), r.WINLINE_RM || 0],
                [t('rule_fg'), r.WINLINE_FG || 0],
                [t('rule_mold'), r.WINLINE_EXT_MOLD || 0],
                [t('rule_machine_sn'), r.WINLINE_MACHINE_SN || 0],
                [],
                [t('sec_by_klas').toUpperCase()],
                [t('col_klas'), t('col_total'), t('col_valid'), t('col_invalid'), t('col_pct_invalid'), t('kpi_valid_pct')]
            ];
            (rawReportData.by_klas || []).forEach(x => {
                summaryRows.push([x.name, x.total, x.valid, x.invalid, x.invalid_pct / 100, x.valid_pct / 100]);
            });
            summaryRows.push([], [t('sec_by_dept').toUpperCase()], [t('col_dept'), t('col_total'), t('col_valid'), t('col_invalid'), t('col_pct_invalid'), t('kpi_valid_pct')]);
            (rawReportData.by_dept || []).forEach(x => {
                summaryRows.push([x.name, x.total, x.valid, x.invalid, x.invalid_pct / 100, x.valid_pct / 100]);
            });

            const detailRows = [
                [t('col_plant'), t('col_item_code'), t('col_item_name'), t('col_unit'), t('col_klas'), t('col_dept'), t('col_status'), t('col_rule_ref'), 'Winline Name', t('col_note')]
            ];
            filteredDetailItems.forEach(it => {
                detailRows.push([it.cmp_id, it.kode_barang, it.uraian, it.satuan, it.klas, it.dept, it.status, formatRuleLabel(it.rule_key, it.rule_label), it.winline_name, formatItemNote(it)]);
            });

            const wb = XLSX.utils.book_new();
            const wsSummary = XLSX.utils.aoa_to_sheet(summaryRows);
            const wsDetail  = XLSX.utils.aoa_to_sheet(detailRows);
            XLSX.utils.book_append_sheet(wb, wsSummary, t('xls_sheet_summary'));
            XLSX.utils.book_append_sheet(wb, wsDetail, t('xls_sheet_detail'));
            const today = new Date().toISOString().slice(0, 10);
            XLSX.writeFile(wb, `Report_Cek_Kode_Valid_${rawReportData.plant}_${today}.xlsx`);
        }

        // =====================================================================
        // MODAL HISTORY DOKUMEN PABEAN (bc_1ab2) & REKONSILIASI IDN/DN WINLINE
        // =====================================================================
        let modalBc1ab2State = { kode: '', plant: 'ALL', uraian: '', rows: [], filtered: [], summary: null, dirFilter: 'ALL' };
        let currentAjuTargetCode = '';

        function openBc1ab2Modal(kode, rowPlant, uraian) {
            const activePlant = document.getElementById('selPlant')?.value || 'ALL';
            modalBc1ab2State = {
                kode: kode || '',
                plant: (activePlant !== 'ALL') ? activePlant : 'ALL',
                uraian: uraian || '',
                rows: [],
                filtered: [],
                summary: null,
                dirFilter: 'ALL'
            };
            currentAjuTargetCode = kode || '';

            document.querySelectorAll('.doc-hist-filter-dir').forEach(b => b.classList.remove('active'));
            document.querySelector('.doc-hist-filter-dir[data-dir="ALL"]')?.classList.add('active');
            const selBc = document.getElementById('docHistFilterBc');
            if (selBc) selBc.value = 'ALL';
            const selPlantMdl = document.getElementById('mdlBc1ab2Plant');
            if (selPlantMdl) selPlantMdl.value = modalBc1ab2State.plant;
            const sInput = document.getElementById('docHistSearchInput');
            if (sInput) sInput.value = '';

            document.getElementById('docHistBadgeKode').innerText = kode || '-';
            document.getElementById('docHistBadgeUraian').innerText = uraian || '-';
            document.getElementById('docHistBadgeSatuan').innerText = '-';
            document.getElementById('docHistBadgeKlas').innerText = '-';
            document.getElementById('docHistHeaderSubtitle').innerText = t('mdl_loading');
            document.getElementById('docHistHarmonizedInfo').style.display = 'none';
            document.getElementById('docHistStatTotal').innerText = '...';
            document.getElementById('docHistStatMasuk').innerText = '...';
            document.getElementById('docHistStatKeluar').innerText = '...';
            document.getElementById('docHistStatAju').innerText = '...';

            document.getElementById('modalBc1ab2Docs').classList.add('open');
            fetchBc1ab2ModalDocs();
        }

        function closeBc1ab2Modal() {
            document.getElementById('modalBc1ab2Docs').classList.remove('open');
        }

        function refreshCurrentDocHistory() {
            if (modalBc1ab2State.kode) {
                fetchBc1ab2ModalDocs();
            }
        }

        function filterDocHistoryDir(dir, btn) {
            modalBc1ab2State.dirFilter = dir || 'ALL';
            document.querySelectorAll('.doc-hist-filter-dir').forEach(b => b.classList.remove('active'));
            if (btn) btn.classList.add('active');
            filterBc1ab2Modal();
        }

        function renderBc1ab2ModalKpi(s) {
            if (!s) return;
            const loc = currentLang === 'en' ? 'en-US' : 'id-ID';
            const totalRows = Number(s.total_rows || 0);
            const shownRows = (modalBc1ab2State.rows || []).length;
            const limitNote = (totalRows > shownRows)
                ? ` (${t('mdl_kpi_limit', { n: fmtNum(shownRows) })})`
                : '';
            document.getElementById('docHistHeaderSubtitle').innerText =
                t('hist_sub_found', { rows: fmtNum(totalRows), aju: fmtNum(s.total_aju || 0) }) + limitNote;

            document.getElementById('docHistStatTotal').innerText = fmtNum(totalRows);
            document.getElementById('docHistStatMasuk').innerText =
                `${fmtNum(s.count_masuk || 0)} (${Number(s.total_qty_masuk || 0).toLocaleString(loc, { maximumFractionDigits: 2 })})`;
            document.getElementById('docHistStatKeluar').innerText =
                `${fmtNum(s.count_keluar || 0)} (${Number(s.total_qty_keluar || 0).toLocaleString(loc, { maximumFractionDigits: 2 })})`;
            document.getElementById('docHistStatAju').innerText = `${fmtNum(s.total_aju || 0)} AJU`;
        }

        async function fetchBc1ab2ModalDocs() {
            const tb = document.getElementById('mdlBc1ab2Tbody');
            const plant = document.getElementById('mdlBc1ab2Plant')?.value || 'ALL';
            modalBc1ab2State.plant = plant;

            tb.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:25px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin" style="font-size:18px; color:var(--primary);"></i><div style="margin-top:8px;">${escHtml(t('mdl_loading'))}</div></td></tr>`;

            try {
                const url = `material_valid_code.php?action=get_bc1ab2_docs&kode_barang=${encodeURIComponent(modalBc1ab2State.kode)}&plant=${encodeURIComponent(plant)}`;
                const res = await fetch(url);
                const json = await res.json();
                if (!json || json.status !== 'OK') {
                    throw new Error(json?.message || 'Error');
                }
                const it = json.item || {};
                const sm = json.summary || {};
                modalBc1ab2State.summary = sm;
                modalBc1ab2State.rows = json.rows || [];

                document.getElementById('docHistBadgeUraian').innerText = it.URAIAN || modalBc1ab2State.uraian || '-';
                document.getElementById('docHistBadgeSatuan').innerText = it.KODE_SATUAN || it.UNIT || '-';
                document.getElementById('docHistBadgeKlas').innerText = it.KLAS || '-';

                if (Array.isArray(sm.target_codes) && sm.target_codes.length > 1) {
                    const oldOnly = sm.target_codes.filter(c => c !== modalBc1ab2State.kode);
                    document.getElementById('docHistOldCodesList').innerText = oldOnly.join(', ');
                    document.getElementById('docHistHarmonizedInfo').style.display = 'inline-flex';
                } else {
                    document.getElementById('docHistHarmonizedInfo').style.display = 'none';
                }

                renderBc1ab2ModalKpi(sm);
                filterBc1ab2Modal();
            } catch (err) {
                tb.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:18px; color:#cf1322;">${escHtml(err.message)}</td></tr>`;
            }
        }

        function filterBc1ab2Modal() {
            const dir = modalBc1ab2State.dirFilter || 'ALL';
            const bcFilter = document.getElementById('docHistFilterBc')?.value || 'ALL';
            const q = (document.getElementById('docHistSearchInput')?.value || '').trim().toLowerCase();

            modalBc1ab2State.filtered = (modalBc1ab2State.rows || []).filter(r => {
                if (dir !== 'ALL' && r.ab !== dir) return false;
                if (bcFilter !== 'ALL' && String(r.bc) !== String(bcFilter)) return false;
                if (q) {
                    const hay = `${r.cmp_id} ${r.bc} ${r.nomor_aju} ${r.nomor_daftar} ${r.no_bukti} ${r.nama_bs} ${r.sj} ${r.invoice} ${r.kode_barang} ${r.uraian} ${r.klas}`.toLowerCase();
                    if (!hay.includes(q)) return false;
                }
                return true;
            });
            renderBc1ab2ModalTable();
        }

        function renderBc1ab2ModalTable() {
            const tb = document.getElementById('mdlBc1ab2Tbody');
            const rows = modalBc1ab2State.filtered || [];
            if (rows.length === 0) {
                tb.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:25px; color:var(--text-muted);">${t('mdl_empty')}</td></tr>`;
                return;
            }
            const loc = currentLang === 'en' ? 'en-US' : 'id-ID';
            tb.innerHTML = rows.map((r, i) => {
                const isMasuk = (r.ab === 'A');
                const badgeDir = isMasuk
                    ? `<span class="ant-badge" style="background:#f6ffed; border-color:#b7eb8f; color:#389e0d; font-weight:700;"><i class="fa-solid fa-arrow-down"></i> ${escHtml(t('hist_doc_in', { bc: r.bc || '-' }))}</span>`
                    : `<span class="ant-badge" style="background:#e6f7ff; border-color:#91d5ff; color:#096dd9; font-weight:700;"><i class="fa-solid fa-arrow-up"></i> ${escHtml(t('hist_doc_out', { bc: r.bc || '-' }))}</span>`;
                const plantBadge = `<span class="plant-chip">${escHtml(r.cmp_id || '-')}</span>`;
                const isVariant = (r.kode_barang !== modalBc1ab2State.kode);
                const kodeBadge = isVariant
                    ? `<span style="color:#c41d7f; font-weight:600; font-family:monospace;"><i class="fa-solid fa-code-merge" style="font-size:9px;"></i> ${escHtml(r.kode_barang)}</span>`
                    : `<span style="font-family:monospace; font-weight:600;">${escHtml(r.kode_barang)}</span>`;
                const noBuktiDisplay = escHtml(r.no_bukti || r.invoice || r.sj || '-');
                const noBuktiTip = `SJ: ${r.sj || '-'} | Inv: ${r.invoice || '-'}`;
                const qtyFmt = Number(r.qty || 0).toLocaleString(loc, { minimumFractionDigits: 2, maximumFractionDigits: 4 });
                const chkLabel = isMasuk ? t('hist_btn_chk_idn') : t('hist_btn_chk_dn');

                let idnBtnHtml = `<button type="button" class="ant-btn ant-btn-sm" id="btnIdnDn_${i}" onclick="checkSingleIdnDn(${i})" style="height:22px; font-size:10px; font-weight:600; padding:0 8px; border-color:${isMasuk ? '#52c41a' : '#1890ff'}; color:${isMasuk ? '#389e0d' : '#096dd9'};">
                    <i class="fa-solid fa-magnifying-glass"></i> ${escHtml(chkLabel)}
                </button>`;
                if (r._idn_res) {
                    const resJson = r._idn_res;
                    if (resJson.found) {
                        const isMatch = resJson.is_qty_match;
                        const docLabel = (isMasuk ? 'IDN' : 'DN') + ': ' + (resJson.dn_no || '');
                        idnBtnHtml = `<button type="button" class="ant-btn ant-btn-sm" onclick="showIdnDnResultModal(${i})" style="height:22px; font-size:10px; font-weight:700; background:${isMatch ? '#f6ffed' : '#fffbe6'}; border-color:${isMatch ? '#b7eb8f' : '#ffe58f'}; color:${isMatch ? '#389e0d' : '#d46b08'}; padding:0 8px;">
                            <i class="fa-solid fa-circle-check"></i> ${escHtml(docLabel)}
                        </button>`;
                    } else {
                        idnBtnHtml = `<button type="button" class="ant-btn ant-btn-sm" id="btnIdnDn_${i}" onclick="checkSingleIdnDn(${i})" style="height:22px; font-size:10px; font-weight:600; padding:0 8px; border-color:#ffd591; color:#d46b08; background:#fffbe6;">
                            <i class="fa-solid fa-circle-question"></i> ${escHtml(t('hist_not_found'))}
                        </button>`;
                    }
                }

                return `
                    <tr>
                        <td style="text-align:center; color:var(--text-muted);">${i + 1}</td>
                        <td style="text-align:center;">${plantBadge}</td>
                        <td style="text-align:center;">${badgeDir}</td>
                        <td class="mono" style="font-weight:600;">
                            <a href="javascript:void(0)" onclick="openAjuDetailModal('${escHtml(r.nomor_aju).replace(/'/g, "\\'")}')" style="color:#1890ff; text-decoration:none; display:inline-flex; align-items:center; gap:5px;" title="${escHtml(t('hist_th_aju'))}">
                                <i class="fa-regular fa-file-lines"></i> ${escHtml(r.nomor_aju || '-')}
                            </a>
                        </td>
                        <td class="mono" style="text-align:center;">${escHtml(r.nomor_daftar || '-')}</td>
                        <td style="text-align:center;">${escHtml(r.tanggal_daftar || '-')}</td>
                        <td class="mono" style="font-size:10.5px;" title="${escHtml(noBuktiTip)}">${noBuktiDisplay}</td>
                        <td title="${escHtml(r.nama_bs || '-')}">${escHtml(r.nama_bs || '-')}</td>
                        <td>${kodeBadge}</td>
                        <td class="mono" style="text-align:right; font-weight:600;">${qtyFmt}</td>
                        <td style="text-align:center;">${escHtml(r.unit || 'PCE')}</td>
                        <td style="text-align:center;" id="cellIdnDn_${i}">${idnBtnHtml}</td>
                    </tr>
                `;
            }).join('');
        }

        async function checkSingleIdnDn(idx) {
            const row = modalBc1ab2State.filtered[idx];
            if (!row) return;
            const btn = document.getElementById(`btnIdnDn_${idx}`);
            const origHtml = btn ? btn.innerHTML : '';
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = `<i class="fa-solid fa-spinner fa-spin"></i> ${escHtml(t('hist_chk_loading'))}`;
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
                    row._idn_res = json;
                    renderBc1ab2ModalTable();
                    if (json.found) {
                        showIdnDnResultModal(idx);
                    } else {
                        showIdnDnNotFoundModal(idx, json);
                    }
                } else {
                    if (btn) { btn.disabled = false; btn.innerHTML = origHtml; }
                    alert(json.message || 'Error');
                }
            } catch (err) {
                if (btn) { btn.disabled = false; btn.innerHTML = origHtml; }
                alert(err.message);
            }
        }

        async function checkAllVisibleIdnDn() {
            const rows = modalBc1ab2State.filtered || [];
            if (rows.length === 0) {
                alert(t('alert_no_modal_excel'));
                return;
            }
            const btnAll = document.getElementById('btnCheckAllIdnDn');
            if (btnAll) {
                btnAll.disabled = true;
                btnAll.innerHTML = `<i class="fa-solid fa-spinner fa-spin"></i> ${escHtml(t('hist_checking_all'))}`;
            }
            const dateRange = document.getElementById('docHistDateRange')?.value || '30';
            const limit = Math.min(rows.length, 50);
            let matched = 0;

            for (let i = 0; i < limit; i++) {
                const row = rows[i];
                const btn = document.getElementById(`btnIdnDn_${i}`);
                if (btn) btn.innerHTML = `<i class="fa-solid fa-spinner fa-spin"></i>`;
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
                        row._idn_res = json;
                        if (json.found) matched++;
                    }
                } catch (e) {}
            }
            renderBc1ab2ModalTable();
            if (btnAll) {
                btnAll.disabled = false;
                btnAll.innerHTML = `<i class="fa-solid fa-bolt"></i> ${escHtml(t('hist_btn_check_all'))}`;
            }
        }

        function showIdnDnNotFoundModal(idx, res) {
            const row = modalBc1ab2State.filtered[idx] || {};
            const tp = (row.ab === 'A') ? 'IDN' : 'DN';
            document.getElementById('idnDnDetailHeader').style.background = 'linear-gradient(135deg, #fa8c16, #d46b08)';
            document.getElementById('idnDnDetailTitle').innerHTML = `<i class="fa-solid fa-circle-question"></i> ${escHtml(t('rec_not_found_title', { tp }))}`;
            document.getElementById('idnDnDetailBody').innerHTML = `
                <div style="padding:14px; background:#fffbe6; border:1px solid #ffe58f; border-radius:6px; font-size:12px;">
                    <div style="font-weight:700; color:#d46b08; margin-bottom:6px;">${escHtml(res.message || t('rec_not_found_msg'))}</div>
                    <div style="color:var(--text-muted); font-size:11px;">Kode: <b class="mono">${escHtml(row.kode_barang || '-')}</b> | AJU: <span class="mono">${escHtml(row.nomor_aju || '-')}</span> | Tgl: ${escHtml(row.tanggal_daftar || '-')}</div>
                </div>
            `;
            document.getElementById('modalIdnDnDetail').classList.add('open');
        }

        function showIdnDnResultModal(idx) {
            const row = modalBc1ab2State.filtered[idx] || {};
            const res = row._idn_res || {};
            const isMasuk = (res.direction === 'INBOUND' || row.ab === 'A');
            const loc = currentLang === 'en' ? 'en-US' : 'id-ID';

            document.getElementById('idnDnDetailHeader').style.background = isMasuk
                ? 'linear-gradient(135deg, #10b981, #059669)'
                : 'linear-gradient(135deg, #0284c7, #0369a1)';
            document.getElementById('idnDnDetailTitle').innerHTML =
                `<i class="fa-solid ${isMasuk ? 'fa-arrow-down' : 'fa-arrow-up'}"></i> ${escHtml(isMasuk ? t('rec_title_in') : t('rec_title_out'))}: <strong>${escHtml(res.dn_no || '')}</strong>`;

            const qtyBc = Number(res.qty_bc || row.qty || 0);
            const qtyErp = Number(res.qty_erp || 0);
            const isQtyMatch = Boolean(res.is_qty_match);

            let detailsTableHtml = '';
            if (res.details && res.details.length > 0) {
                detailsTableHtml = `
                    <div style="margin-top:14px;">
                        <div style="font-weight:700; font-size:11px; margin-bottom:6px;">
                            <i class="fa-solid fa-list-check"></i> ${escHtml(t('rec_erp_lines'))}
                        </div>
                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Kode ERP</th>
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
                                            <td class="mono" style="font-weight:600;">${escHtml(d.item_code || '-')}</td>
                                            <td>${escHtml(d.item_name || '-')}</td>
                                            ${d.color ? `<td>${escHtml(d.color)}</td>` : ''}
                                            ${d.size ? `<td>${escHtml(d.size)}</td>` : ''}
                                            <td style="text-align:right; font-weight:700;">${Number(d.qty || 0).toLocaleString(loc, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</td>
                                            <td>${escHtml(d.uom || 'PR')}</td>
                                        </tr>
                                    `).join('')}
                                </tbody>
                            </table>
                        </div>
                    </div>
                `;
            }

            document.getElementById('idnDnDetailBody').innerHTML = `
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                    <div style="background:var(--bg-subtle); border:1px solid var(--border-color); border-radius:4px; padding:10px 14px;">
                        <div style="font-weight:700; font-size:11px; color:#1890ff; margin-bottom:8px; border-bottom:1px solid var(--border-color); padding-bottom:4px;">
                            <i class="fa-solid fa-file-shield"></i> ${escHtml(t('rec_ceisa_hdr'))}
                        </div>
                        <table style="width:100%; font-size:11px; line-height:1.8;">
                            <tr><td style="width:120px; color:var(--text-muted);">Nomor AJU:</td><td class="mono" style="font-weight:600;">${escHtml(row.nomor_aju || '-')}</td></tr>
                            <tr><td style="color:var(--text-muted);">Dokumen BC:</td><td><strong>BC ${escHtml(row.bc || '-')} (${isMasuk ? 'Masuk' : 'Keluar'})</strong></td></tr>
                            <tr><td style="color:var(--text-muted);">Nomor Daftar:</td><td class="mono">${escHtml(row.nomor_daftar || '-')}</td></tr>
                            <tr><td style="color:var(--text-muted);">Tanggal Daftar:</td><td>${escHtml(row.tanggal_daftar || '-')}</td></tr>
                            <tr><td style="color:var(--text-muted);">Nomor Bukti:</td><td class="mono">${escHtml(row.no_bukti || row.invoice || '-')}</td></tr>
                            <tr><td style="color:var(--text-muted);">Partner BC:</td><td>${escHtml(row.nama_bs || '-')}</td></tr>
                            <tr><td style="color:var(--text-muted);">Kode Barang BC:</td><td class="mono" style="font-weight:700;">${escHtml(row.kode_barang || '-')}</td></tr>
                            <tr><td style="color:var(--text-muted);">Qty Dokumen BC:</td><td style="font-weight:700; font-size:12px;">${qtyBc.toLocaleString(loc, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${escHtml(row.unit || 'PCE')}</td></tr>
                        </table>
                    </div>
                    <div style="background:#f6ffed; border:1px solid #b7eb8f; border-radius:4px; padding:10px 14px; color:#1e293b;">
                        <div style="font-weight:700; font-size:11px; color:#389e0d; margin-bottom:8px; border-bottom:1px solid #d9f7be; padding-bottom:4px;">
                            <i class="fa-solid fa-server"></i> ${escHtml(t('rec_erp_hdr'))}
                        </div>
                        <table style="width:100%; font-size:11px; line-height:1.8;">
                            <tr><td style="width:120px; color:#64748b;">Nomor DN / IDN:</td><td class="mono" style="font-weight:700; color:#389e0d;">${escHtml(res.dn_no || '-')}</td></tr>
                            ${res.inv_no ? `<tr><td style="color:#64748b;">Nomor Invoice:</td><td class="mono" style="font-weight:600;">${escHtml(res.inv_no)}</td></tr>` : ''}
                            ${res.po_number ? `<tr><td style="color:#64748b;">Nomor PO:</td><td class="mono" style="font-weight:600;">${escHtml(res.po_number)}</td></tr>` : ''}
                            <tr><td style="color:#64748b;">Tanggal Kirim/Tiba:</td><td>${escHtml(res.delivery_dt || '-')}</td></tr>
                            <tr><td style="color:#64748b;">Partner ERP:</td><td><strong>${escHtml(res.partner_name || '-')}</strong></td></tr>
                            ${res.range_days !== undefined ? `<tr><td style="color:#64748b;">Range:</td><td><span class="ant-badge" style="background:#f0f5ff; color:#2f54eb;">± ${res.range_days} (${res.date_from} .. ${res.date_to})</span></td></tr>` : ''}
                            <tr><td style="color:#64748b;">Metode Match:</td><td><span class="ant-badge" style="background:#e6f7ff; color:#096dd9;">${escHtml(res.match_type || '-')}</span></td></tr>
                            <tr><td style="color:#64748b;">Total Qty ERP:</td><td style="font-weight:700; font-size:12px; color:#389e0d;">${qtyErp.toLocaleString(loc, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</td></tr>
                        </table>
                    </div>
                </div>
                <div style="margin-top:12px; background:${isQtyMatch ? '#f6ffed' : '#fffbe6'}; border:1px solid ${isQtyMatch ? '#b7eb8f' : '#ffe58f'}; border-radius:4px; padding:8px 14px; display:flex; align-items:center; justify-content:space-between; color:#1e293b;">
                    <div style="display:flex; align-items:center; gap:8px;">
                        <i class="fa-solid ${isQtyMatch ? 'fa-circle-check' : 'fa-triangle-exclamation'}" style="font-size:16px; color:${isQtyMatch ? '#52c41a' : '#faad14'};"></i>
                        <div>
                            <strong style="color:${isQtyMatch ? '#389e0d' : '#d46b08'}; font-size:11.5px;">${escHtml(isQtyMatch ? t('rec_match_ok') : t('rec_match_diff'))}</strong>
                            <div style="font-size:10.5px; color:#64748b;">Qty BC: <strong>${qtyBc.toLocaleString(loc, { maximumFractionDigits: 2 })}</strong> vs Qty ERP: <strong>${qtyErp.toLocaleString(loc, { maximumFractionDigits: 2 })}</strong> (Diff: <strong>${Math.abs(qtyBc - qtyErp).toLocaleString(loc, { maximumFractionDigits: 2 })}</strong>)</div>
                        </div>
                    </div>
                    <span class="ant-badge" style="background:${isQtyMatch ? '#52c41a' : '#faad14'}; color:#fff; font-weight:700; font-size:11px; border:none;">
                        ${escHtml(isQtyMatch ? t('rec_badge_ok') : t('rec_badge_diff'))}
                    </span>
                </div>
                ${detailsTableHtml}
            `;
            document.getElementById('modalIdnDnDetail').classList.add('open');
        }

        function closeIdnDnModal() {
            document.getElementById('modalIdnDnDetail').classList.remove('open');
        }

        async function openAjuDetailModal(nomorAju) {
            if (!nomorAju) return;
            document.getElementById('modalAjuDetail').classList.add('open');
            document.getElementById('ajuDetailNomorAju').innerText = nomorAju;
            switchAjuDetailTab('tabAjuHeader', document.querySelector('.aju-detail-tab-btn[data-tab="tabAjuHeader"]'));
            const grid = document.getElementById('ajuDetailHeaderGrid');
            grid.innerHTML = `<div style="grid-column:1/-1; text-align:center; padding:30px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> ${escHtml(t('mdl_loading'))}</div>`;

            try {
                const res = await fetch(`material.php?action=get_aju_detail&nomor_aju=${encodeURIComponent(nomorAju)}`);
                const json = await res.json();
                if (!json || json.status !== 'OK') throw new Error(json?.message || 'Error');

                const h = json.header || {};
                const docs = json.documents || [];
                const items = (json.ceisa_items && json.ceisa_items.length > 0) ? json.ceisa_items : (json.bc1ab2_items || []);
                const resps = json.responses || [];
                const poList = json.po_numbers || [];
                const loc = currentLang === 'en' ? 'en-US' : 'id-ID';

                document.getElementById('ajuDetailBarangCount').innerText = items.length;
                document.getElementById('ajuDetailDokCount').innerText = docs.length;
                document.getElementById('ajuDetailResponCount').innerText = resps.length;
                document.getElementById('ajuDetailSubtitle').innerText = `BC ${h.kode_dokumen || h.BC || ''} | No Daftar: ${h.nomor_daftar || '-'} (${h.tanggal_daftar || '-'})`;

                const poHtml = poList.length === 0 ? '<span style="color:var(--text-muted);">-</span>' : poList.map(p =>
                    `<span class="ant-badge" style="background:#fff7e6; color:#d46b08; border-color:#ffd591; font-family:monospace; font-weight:700; margin-right:4px;">${escHtml(p.po_number)} <span style="font-size:9px; font-weight:500;">(${escHtml(p.source || '')})</span></span>`
                ).join('');

                grid.innerHTML = `
                    <div style="background:var(--bg-subtle); border:1px solid var(--border-color); border-radius:4px; padding:10px 14px;">
                        <div style="font-weight:700; color:var(--primary); font-size:11px; margin-bottom:8px; border-bottom:1px solid var(--border-color); padding-bottom:4px;">IDENTITAS PENDAFTARAN</div>
                        <table style="width:100%; font-size:11px; line-height:1.7;">
                            <tr><td style="width:125px; color:var(--text-muted);">Nomor AJU:</td><td class="mono" style="font-weight:700;">${escHtml(h.nomor_aju || nomorAju)}</td></tr>
                            <tr><td style="color:var(--text-muted);">Dokumen BC:</td><td><strong style="color:var(--primary);">BC ${escHtml(h.kode_dokumen || h.BC || '-')}</strong></td></tr>
                            <tr><td style="color:var(--text-muted);">No. Daftar:</td><td class="mono">${escHtml(h.nomor_daftar || '-')} (${escHtml(h.tanggal_daftar || '-')})</td></tr>
                            <tr><td style="color:var(--text-muted);">Plant:</td><td><span class="plant-chip">${escHtml(h.cmp_id || '-')}</span></td></tr>
                        </table>
                    </div>
                    <div style="background:var(--bg-subtle); border:1px solid var(--border-color); border-radius:4px; padding:10px 14px;">
                        <div style="font-weight:700; color:var(--primary); font-size:11px; margin-bottom:8px; border-bottom:1px solid var(--border-color); padding-bottom:4px;">ENTITAS &amp; TRANSAKSI</div>
                        <table style="width:100%; font-size:11px; line-height:1.7;">
                            <tr><td style="width:125px; color:var(--text-muted);">Pemasok:</td><td><strong>${escHtml(h.nama_pengirim || h.nama_pemasok || '-')}</strong></td></tr>
                            <tr><td style="color:var(--text-muted);">Penerima:</td><td><strong>${escHtml(h.nama_penerima || h.nama_importir || '-')}</strong></td></tr>
                            <tr><td style="color:var(--text-muted);">Nomor Bukti:</td><td class="mono">${escHtml(h.nomor_bukti || h.no_bukti || h.invoice || '-')}</td></tr>
                            <tr><td style="color:var(--text-muted); vertical-align:top;">Nomor PO:</td><td>${poHtml}</td></tr>
                        </table>
                    </div>
                `;

                document.getElementById('tblAjuBarangBody').innerHTML = items.length === 0
                    ? `<tr><td colspan="7" style="text-align:center; padding:15px;">${escHtml(t('no_data'))}</td></tr>`
                    : items.map((it, idx) => {
                        const kd = it.kode_barang || it.KODE_BARANG || '';
                        const isCur = (kd === currentAjuTargetCode);
                        return `<tr style="${isCur ? 'background:rgba(24,144,255,0.1); font-weight:600;' : ''}">
                            <td style="text-align:center;">${it.seri_barang || it.SERI_BARANG || (idx + 1)}</td>
                            <td class="mono">${escHtml(kd)}</td>
                            <td>${escHtml(it.uraian || it.URAIAN || '-')}</td>
                            <td class="mono" style="text-align:center;">${escHtml(it.hs || it.pos_tarif || it.POS_TARIF || '-')}</td>
                            <td class="mono" style="text-align:right;">${Number(it.jumlah_satuan || it.QTY || 0).toLocaleString(loc, { maximumFractionDigits: 4 })}</td>
                            <td style="text-align:center;">${escHtml(it.kode_satuan || it.UNIT || '')}</td>
                            <td class="mono" style="text-align:right;">${Number(it.cif || it.harga_penyerahan || it.NILAI || 0).toLocaleString(loc, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</td>
                        </tr>`;
                    }).join('');

                document.getElementById('tblAjuDokumenBody').innerHTML = docs.length === 0
                    ? `<tr><td colspan="5" style="text-align:center; padding:15px;">${escHtml(t('no_data'))}</td></tr>`
                    : docs.map((d, idx) => `<tr>
                        <td style="text-align:center;">${d.seri || d.seri_dokumen || (idx + 1)}</td>
                        <td class="mono" style="text-align:center;">${escHtml(d.kode_dokumen || '-')}</td>
                        <td>${escHtml(d.nama_dokumen || '-')}</td>
                        <td class="mono" style="font-weight:600;">${escHtml(d.nomor_dokumen || '-')}</td>
                        <td style="text-align:center;">${escHtml(d.tanggal_dokumen || '-')}</td>
                    </tr>`).join('');

                document.getElementById('tblAjuResponBody').innerHTML = resps.length === 0
                    ? `<tr><td colspan="6" style="text-align:center; padding:15px;">${escHtml(t('no_data'))}</td></tr>`
                    : resps.map(r => `<tr>
                        <td class="mono">${escHtml(r.waktu_respon || r.tanggal_respon || '-')}</td>
                        <td class="mono" style="text-align:center;">${escHtml(r.kode_respon || '-')}</td>
                        <td><strong>${escHtml(r.nama_respon || '-')}</strong></td>
                        <td class="mono" style="font-weight:700; color:#52c41a;">${escHtml(r.nomor_respon || '-')}</td>
                        <td style="text-align:center;">${escHtml(r.tanggal_respon || '-')}</td>
                        <td>${escHtml(r.keterangan || '-')}</td>
                    </tr>`).join('');
            } catch (err) {
                grid.innerHTML = `<div style="grid-column:1/-1; color:#cf1322; padding:20px; text-align:center;">${escHtml(err.message)}</div>`;
            }
        }

        function closeAjuDetailModal() {
            document.getElementById('modalAjuDetail').classList.remove('open');
        }

        function switchAjuDetailTab(tabId, btn) {
            document.querySelectorAll('.aju-detail-tab-pane').forEach(el => el.style.display = 'none');
            document.querySelectorAll('.aju-detail-tab-btn').forEach(el => el.classList.remove('active'));
            const pane = document.getElementById(tabId);
            if (pane) pane.style.display = 'block';
            if (btn) btn.classList.add('active');
        }

        function exportBc1ab2ModalExcel() {
            if (!modalBc1ab2State.filtered || modalBc1ab2State.filtered.length === 0 || typeof XLSX === 'undefined') {
                alert(t('alert_no_modal_excel'));
                return;
            }
            const rows = [[t('col_plant'), t('hist_th_bc'), t('mdl_th_dir'), t('hist_th_nodaf'), t('hist_th_tgldaf'), t('mdl_th_aju'), 'No Bukti', 'Tgl Bukti', 'SJ', 'Invoice', t('mdl_th_party'), t('col_item_code'), t('mdl_th_uraian'), t('mdl_th_qty'), t('col_unit'), t('col_klas')]];
            modalBc1ab2State.filtered.forEach(r => {
                rows.push([r.cmp_id, r.bc, r.ab === 'A' ? t('mdl_badge_in') : t('mdl_badge_out'), r.nomor_daftar, r.tanggal_daftar, r.nomor_aju, r.no_bukti, r.tgl_bukti, r.sj, r.invoice, r.nama_bs, r.kode_barang, r.uraian, r.qty, r.unit, r.klas]);
            });
            const wb = XLSX.utils.book_new();
            const ws = XLSX.utils.aoa_to_sheet(rows);
            XLSX.utils.book_append_sheet(wb, ws, t('xls_sheet_docs'));
            const safeKode = String(modalBc1ab2State.kode || 'item').replace(/[^a-zA-Z0-9_-]/g, '_').slice(0, 24);
            XLSX.writeFile(wb, `History_Dokumen_${safeKode}.xlsx`);
        }

        document.addEventListener('keydown', e => {
            if (e.key === 'Escape') {
                if (document.getElementById('modalIdnDnDetail').classList.contains('open')) closeIdnDnModal();
                else if (document.getElementById('modalAjuDetail').classList.contains('open')) closeAjuDetailModal();
                else closeBc1ab2Modal();
            }
        });

        function printValidReport(summaryOnly) {
            const dEl = document.getElementById('lblMvcPrintDate');
            const pEl = document.getElementById('lblMvcPrintPlant');
            const sEl = document.getElementById('lblMvcPrintScope');
            if (dEl) dEl.textContent = new Date().toLocaleString(currentLang === 'en' ? 'en-US' : 'id-ID');
            if (pEl) pEl.textContent = document.getElementById('selPlant')?.value || 'ALL';
            if (sEl) {
                const sel = document.getElementById('selScope');
                sEl.textContent = sel ? sel.options[sel.selectedIndex].text : '-';
            }
            if (summaryOnly) document.body.classList.add('print-summary-only');
            else document.body.classList.remove('print-summary-only');
            window.print();
            setTimeout(() => document.body.classList.remove('print-summary-only'), 800);
        }

        document.addEventListener('DOMContentLoaded', () => {
            applyTranslations();
            runAnalysis();
        });
    </script>

    <!-- MODAL HISTORY DOKUMEN PABEAN (bc_1ab2) & REKONSILIASI IDN/DN -->
    <div id="modalBc1ab2Docs" class="modal-backdrop" onclick="if (event.target === this) closeBc1ab2Modal();">
        <div class="modal-box" style="width:min(1320px, 97vw); max-height:94vh;">
            <div class="modal-header-grad" style="background:linear-gradient(135deg, #0284c7, #0369a1);">
                <div style="display:flex; align-items:center; gap:10px;">
                    <i class="fa-solid fa-clock-rotate-left" style="font-size:16px;"></i>
                    <div>
                        <div style="font-size:13px; font-weight:700; line-height:1.2;" data-i18n="hist_title">History Dokumen Pabean (bc_1ab2)</div>
                        <div style="font-size:10.5px; opacity:0.9; color:#e0f2fe; margin-top:1px;" id="docHistHeaderSubtitle">-</div>
                    </div>
                </div>
                <div style="display:flex; align-items:center; gap:8px;">
                    <button type="button" class="ant-btn" style="background:rgba(255,255,255,0.2); border-color:rgba(255,255,255,0.4); color:#fff; height:26px; padding:0 10px; font-size:11px;" onclick="refreshCurrentDocHistory()">
                        <i class="fa-solid fa-arrows-rotate"></i> <span data-i18n="btn_reload">Muat Ulang Analisis</span>
                    </button>
                    <span style="cursor:pointer; font-size:20px; color:#fff; line-height:1;" onclick="closeBc1ab2Modal()">&times;</span>
                </div>
            </div>

            <!-- Item Info & KPI Strip -->
            <div style="background:var(--bg-subtle); border-bottom:1px solid var(--border-color); padding:8px 16px; display:flex; flex-wrap:wrap; gap:12px; align-items:center; justify-content:space-between; flex-shrink:0;">
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <span id="docHistBadgeKode" class="mono" style="font-weight:700; font-size:13px; color:var(--primary); background:rgba(24,144,255,0.1); padding:2px 8px; border-radius:4px; border:1px solid rgba(24,144,255,0.3);">-</span>
                    <span id="docHistBadgeUraian" style="font-weight:600; font-size:11px;">-</span>
                    <span id="docHistBadgeSatuan" class="ant-badge" style="background:#f6ffed; border-color:#b7eb8f; color:#52c41a; font-weight:600;">-</span>
                    <span id="docHistBadgeKlas" class="ant-badge" style="background:#fff7e6; border-color:#ffd591; color:#d46b08; font-weight:600;">-</span>
                    <div id="docHistHarmonizedInfo" style="display:none; font-size:10px; color:#722ed1; background:#f9f0ff; border:1px solid #d3adf7; padding:2px 8px; border-radius:4px;">
                        <i class="fa-solid fa-code-merge"></i> <span data-i18n="hist_variant_info">Termasuk kode varian/lama:</span> <strong id="docHistOldCodesList"></strong>
                    </div>
                </div>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <div style="background:var(--bg-card); border:1px solid var(--border-color); border-radius:4px; padding:3px 10px; text-align:center;">
                        <div style="font-size:9px; color:var(--text-muted); font-weight:600;" data-i18n="hist_stat_total">TOTAL TRANSAKSI</div>
                        <div style="font-size:13px; font-weight:700;" id="docHistStatTotal">0</div>
                    </div>
                    <div style="background:#f6ffed; border:1px solid #b7eb8f; border-radius:4px; padding:3px 10px; text-align:center;">
                        <div style="font-size:9px; color:#389e0d; font-weight:700;" data-i18n="hist_stat_masuk">MASUK (INBOUND / IDN)</div>
                        <div style="font-size:13px; font-weight:700; color:#52c41a;" id="docHistStatMasuk">0</div>
                    </div>
                    <div style="background:#e6f7ff; border:1px solid #91d5ff; border-radius:4px; padding:3px 10px; text-align:center;">
                        <div style="font-size:9px; color:#096dd9; font-weight:700;" data-i18n="hist_stat_keluar">KELUAR (OUTBOUND / DN)</div>
                        <div style="font-size:13px; font-weight:700; color:#1890ff;" id="docHistStatKeluar">0</div>
                    </div>
                    <div style="background:#f9f0ff; border:1px solid #d3adf7; border-radius:4px; padding:3px 10px; text-align:center;">
                        <div style="font-size:9px; color:#722ed1; font-weight:700;" data-i18n="hist_stat_aju">TOTAL DOKUMEN AJU</div>
                        <div style="font-size:13px; font-weight:700; color:#722ed1;" id="docHistStatAju">0</div>
                    </div>
                </div>
            </div>

            <!-- Toolbar & Filter -->
            <div style="background:var(--bg-card); padding:8px 16px; border-bottom:1px solid var(--border-color); display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap; flex-shrink:0;">
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <div class="ant-btn-group" style="display:flex;">
                        <button type="button" class="ant-btn ant-btn-sm doc-hist-filter-dir active" data-dir="ALL" onclick="filterDocHistoryDir('ALL', this)" data-i18n="hist_dir_all">Semua Arah</button>
                        <button type="button" class="ant-btn ant-btn-sm doc-hist-filter-dir" data-dir="A" onclick="filterDocHistoryDir('A', this)"><i class="fa-solid fa-arrow-down" style="color:#52c41a;"></i> <span data-i18n="hist_dir_in">Masuk (IDN)</span></button>
                        <button type="button" class="ant-btn ant-btn-sm doc-hist-filter-dir" data-dir="B" onclick="filterDocHistoryDir('B', this)"><i class="fa-solid fa-arrow-up" style="color:#1890ff;"></i> <span data-i18n="hist_dir_out">Keluar (DN)</span></button>
                    </div>

                    <select id="mdlBc1ab2Plant" class="form-control" style="width:125px; height:26px; font-size:11px;" onchange="fetchBc1ab2ModalDocs()">
                        <option value="ALL" data-i18n="mdl_all_plants">Semua Plant</option>
                        <option value="FRM-1">FRM-1</option>
                        <option value="FRM-2">FRM-2</option>
                        <option value="FRM-3">FRM-3</option>
                        <option value="PDPLB">PDPLB</option>
                    </select>

                    <select id="docHistFilterBc" class="form-control" style="width:155px; height:26px; font-size:11px;" onchange="filterBc1ab2Modal()">
                        <option value="ALL" data-i18n="hist_bc_all">-- Semua Dokumen BC --</option>
                        <option value="23">BC 2.3</option>
                        <option value="40">BC 4.0</option>
                        <option value="27">BC 2.7</option>
                        <option value="25">BC 2.5</option>
                        <option value="30">BC 3.0</option>
                        <option value="261">BC 2.6.1</option>
                        <option value="262">BC 2.6.2</option>
                        <option value="16">BC 1.6</option>
                        <option value="28">BC 2.8</option>
                    </select>

                    <div style="display:inline-flex; align-items:center; gap:5px; background:var(--bg-subtle); border:1px solid var(--border-color); padding:0 8px; border-radius:4px; height:26px;">
                        <label style="font-size:10.5px; font-weight:600; color:var(--text-muted); white-space:nowrap; margin:0;">
                            <i class="fa-solid fa-calendar-days" style="color:#0284c7;"></i> <span data-i18n="hist_range_lbl">Range Cek IDN:</span>
                        </label>
                        <select id="docHistDateRange" class="form-control" style="width:130px; height:22px; font-size:10.5px; font-weight:600; color:#0284c7; border:none; background:transparent; padding:0 2px;">
                            <option value="0">0 Days / Hari</option>
                            <option value="3">± 3</option>
                            <option value="7">± 7</option>
                            <option value="14">± 14</option>
                            <option value="21">± 21</option>
                            <option value="30" selected>± 30 (Max)</option>
                        </select>
                    </div>

                    <input type="text" id="docHistSearchInput" class="form-control" style="width:210px; height:26px; font-size:11px;" placeholder="Cari No AJU, No Daftar, Bukti..." data-i18n-ph="mdl_search_ph" oninput="filterBc1ab2Modal()">
                </div>

                <div style="display:flex; align-items:center; gap:8px;">
                    <button type="button" id="btnCheckAllIdnDn" class="ant-btn ant-btn-primary" style="height:26px; font-size:11px;" onclick="checkAllVisibleIdnDn()">
                        <i class="fa-solid fa-bolt"></i> <span data-i18n="hist_btn_check_all">Cek Semua IDN / DN</span>
                    </button>
                    <button type="button" class="ant-btn" style="height:26px; font-size:11px;" onclick="exportBc1ab2ModalExcel()">
                        <i class="fa-solid fa-file-excel" style="color:#10b981;"></i> <span data-i18n="btn_export">Ekspor Excel</span>
                    </button>
                </div>
            </div>

            <div class="modal-body" style="padding:0; overflow:auto; flex:1;">
                <table style="width:100%; border-collapse:collapse; font-size:11px;">
                    <thead style="position:sticky; top:0; z-index:10; background:var(--table-head);">
                        <tr>
                            <th style="width:36px; text-align:center;">#</th>
                            <th style="width:62px; text-align:center;" data-i18n="col_plant">Plant</th>
                            <th style="width:105px; text-align:center;" data-i18n="hist_th_bc">Dokumen BC</th>
                            <th style="width:210px;" data-i18n="hist_th_aju">Nomor AJU (Klik Detail)</th>
                            <th style="width:80px; text-align:center;" data-i18n="hist_th_nodaf">No Daftar</th>
                            <th style="width:85px; text-align:center;" data-i18n="hist_th_tgldaf">Tgl Daftar</th>
                            <th style="width:140px;" data-i18n="hist_th_bukti">Nomor Bukti (SJ/Inv)</th>
                            <th style="min-width:155px;" data-i18n="hist_th_partner">Partner (Pemasok / Penerima)</th>
                            <th style="width:110px;" data-i18n="col_item_code">Kode Barang</th>
                            <th style="width:80px; text-align:right;" data-i18n="mdl_th_qty">Qty</th>
                            <th style="width:45px; text-align:center;" data-i18n="col_unit">Unit</th>
                            <th style="width:170px; text-align:center;" data-i18n="hist_th_rec">Status Rekonsiliasi (IDN / DN)</th>
                        </tr>
                    </thead>
                    <tbody id="mdlBc1ab2Tbody">
                        <tr><td colspan="12" style="text-align:center; padding:20px;">...</td></tr>
                    </tbody>
                </table>
            </div>

            <div class="modal-footer-bar">
                <div style="font-size:10.5px; color:var(--text-muted);">
                    <i class="fa-solid fa-circle-info" style="color:#1890ff;"></i> <span data-i18n-html="hist_footer_tip">Klik pada <strong>Nomor AJU</strong> untuk melihat rincian dokumen pabean, atau klik tombol <strong>Cek IDN/DN</strong> untuk memeriksa mutasi Winline ERP / Order2Cash.</span>
                </div>
                <button type="button" class="ant-btn" onclick="closeBc1ab2Modal()" data-i18n="btn_close">Tutup</button>
            </div>
        </div>
    </div>

    <!-- MODAL DETAIL DOKUMEN AJU -->
    <div id="modalAjuDetail" class="modal-backdrop" style="z-index:10050;" onclick="if (event.target === this) closeAjuDetailModal();">
        <div class="modal-box" style="width:min(1100px, 93vw); max-height:92vh;">
            <div class="modal-header-grad" style="background:linear-gradient(135deg, #1890ff, #096dd9);">
                <div style="display:flex; align-items:center; gap:8px;">
                    <i class="fa-solid fa-file-invoice" style="font-size:15px;"></i>
                    <div>
                        <div style="font-size:12.5px; font-weight:700;">
                            <span data-i18n="aju_title">Rincian Dokumen Pabean:</span> <span id="ajuDetailNomorAju" class="mono">-</span>
                        </div>
                        <div style="font-size:10px; color:#e6f7ff; opacity:0.9;" id="ajuDetailSubtitle" data-i18n="aju_sub">Informasi Header, Lampiran &amp; Item Barang</div>
                    </div>
                </div>
                <span style="cursor:pointer; font-size:18px; color:#fff; line-height:1;" onclick="closeAjuDetailModal()">&times;</span>
            </div>
            <div style="background:var(--bg-subtle); border-bottom:1px solid var(--border-color); padding:0 16px; display:flex; gap:4px; flex-shrink:0;">
                <button type="button" class="ant-btn aju-detail-tab-btn active" data-tab="tabAjuHeader" onclick="switchAjuDetailTab('tabAjuHeader', this)" style="border:none; border-radius:0; border-bottom:2px solid #1890ff; background:transparent; font-size:11px;" data-i18n="aju_tab_hdr">Header Dokumen</button>
                <button type="button" class="ant-btn aju-detail-tab-btn" data-tab="tabAjuBarang" onclick="switchAjuDetailTab('tabAjuBarang', this)" style="border:none; border-radius:0; background:transparent; font-size:11px;"><span data-i18n="aju_tab_brg">Rincian Barang</span> (<span id="ajuDetailBarangCount">0</span>)</button>
                <button type="button" class="ant-btn aju-detail-tab-btn" data-tab="tabAjuDokumen" onclick="switchAjuDetailTab('tabAjuDokumen', this)" style="border:none; border-radius:0; background:transparent; font-size:11px;"><span data-i18n="aju_tab_dok">Dokumen Lampiran</span> (<span id="ajuDetailDokCount">0</span>)</button>
                <button type="button" class="ant-btn aju-detail-tab-btn" data-tab="tabAjuRespon" onclick="switchAjuDetailTab('tabAjuRespon', this)" style="border:none; border-radius:0; background:transparent; font-size:11px;"><span data-i18n="aju_tab_resp">Respon &amp; SPPB</span> (<span id="ajuDetailResponCount">0</span>)</button>
            </div>
            <div class="modal-body">
                <div id="tabAjuHeader" class="aju-detail-tab-pane">
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;" id="ajuDetailHeaderGrid"></div>
                </div>
                <div id="tabAjuBarang" class="aju-detail-tab-pane" style="display:none;">
                    <div class="table-wrap"><table><thead><tr><th>Seri</th><th>Kode</th><th>Uraian</th><th>HS</th><th style="text-align:right;">Qty</th><th>Unit</th><th style="text-align:right;">Nilai</th></tr></thead><tbody id="tblAjuBarangBody"></tbody></table></div>
                </div>
                <div id="tabAjuDokumen" class="aju-detail-tab-pane" style="display:none;">
                    <div class="table-wrap"><table><thead><tr><th>Seri</th><th>Kode Dok</th><th>Jenis</th><th>Nomor Dokumen</th><th>Tanggal</th></tr></thead><tbody id="tblAjuDokumenBody"></tbody></table></div>
                </div>
                <div id="tabAjuRespon" class="aju-detail-tab-pane" style="display:none;">
                    <div class="table-wrap"><table><thead><tr><th>Waktu</th><th>Kode</th><th>Respon</th><th>Nomor Respon</th><th>Tanggal</th><th>Keterangan</th></tr></thead><tbody id="tblAjuResponBody"></tbody></table></div>
                </div>
            </div>
            <div class="modal-footer-bar">
                <span></span>
                <button type="button" class="ant-btn" onclick="closeAjuDetailModal()" data-i18n="btn_close">Tutup</button>
            </div>
        </div>
    </div>

    <!-- MODAL HASIL REKONSILIASI IDN / DN -->
    <div id="modalIdnDnDetail" class="modal-backdrop" style="z-index:10100;" onclick="if (event.target === this) closeIdnDnModal();">
        <div class="modal-box" style="width:min(880px, 92vw); max-height:86vh;">
            <div class="modal-header-grad" id="idnDnDetailHeader" style="background:linear-gradient(135deg, #10b981, #059669);">
                <div style="display:flex; align-items:center; gap:8px;">
                    <i class="fa-solid fa-code-compare" style="font-size:15px;"></i>
                    <div style="font-size:12.5px; font-weight:700;" id="idnDnDetailTitle">IDN / DN Winline ERP</div>
                </div>
                <span style="cursor:pointer; font-size:18px; color:#fff; line-height:1;" onclick="closeIdnDnModal()">&times;</span>
            </div>
            <div class="modal-body" id="idnDnDetailBody"></div>
            <div class="modal-footer-bar">
                <span></span>
                <button type="button" class="ant-btn" onclick="closeIdnDnModal()" data-i18n="btn_close">Tutup</button>
            </div>
        </div>
    </div>
</body>
</html>
