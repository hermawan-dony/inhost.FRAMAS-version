<?php
/**
 * Modul Harmonisasi & Rekomendasi Kode Barang Mirip
 * Sistem CEISA 4.0 & IT Inventory Enterprise Multi-Tenant
 * PT FRAMAS INDONESIA
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/winline_helper.php';

// Pastikan tabel cache bc_winline_item_map tersedia
$koneksi->query("CREATE TABLE IF NOT EXISTS `bc_winline_item_map` (
  `c002` varchar(60) NOT NULL,
  `c003` varchar(255) DEFAULT NULL,
  `c011` varchar(60) DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`c002`),
  KEY `idx_c011` (`c011`),
  KEY `idx_c003` (`c003`(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

// Verifikasi Akses & Identifikasi Pengguna
$isAdmin = !empty($_SESSION['is_admin']) || !empty($_SESSION['is_super_admin']) || (isset($_GET['is_admin']) && $_GET['is_admin'] === '1');
$sessionUser = $_SESSION['user_name'] ?? ($_SESSION['user'] ?? 'SYSTEM');
$sessionCmpId = $_SESSION['company_cmp_id'] ?? ($_SESSION['cmp_id'] ?? '');
$currentUser = $_SESSION['user_id'] ?? ($_SESSION['user_name'] ?? ($_SESSION['username'] ?? ($_SESSION['user'] ?? 'SYSTEM')));
$clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

$reqCmp = trim($_GET['cmp_id'] ?? $sessionCmpId);
if (empty($reqCmp) || $reqCmp === 'rmb') {
    $firstCmpRes = $koneksi->query("SELECT cmp_id, cmp_name FROM bc_ceisa_company WHERE cmp_id NOT IN ('SYSTEM','*') ORDER BY FIELD(cmp_id, 'FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'), cmp_id ASC LIMIT 1");
    if ($firstCmpRes && $fcRow = $firstCmpRes->fetch_assoc()) {
        $reqCmp = $fcRow['cmp_id'];
    } else {
        $reqCmp = 'FRM-1';
    }
}

$theme = $_GET['theme'] ?? 'light';
if ($theme !== 'dark' && $theme !== 'light') $theme = 'light';

// Helper Suffix Regex untuk Framas
$suffixPattern = '/-(MWHS|MIX1|MIX2|MIX|MTNC|PROD|WHS|SMPL|SAMPLE|OLD|DEVT)$|OLD-(MWHS|WHS)$/i';

// Auto-migration: Pastikan kolom Old_KodeBarang tersedia di bc_material
$colCheck = $koneksi->query("SHOW COLUMNS FROM bc_material LIKE 'Old_KodeBarang'");
if ($colCheck && $colCheck->num_rows === 0) {
    $koneksi->query("ALTER TABLE bc_material ADD COLUMN Old_KodeBarang TEXT NULL AFTER KLAS");
}

// Auto-migration: Pastikan kolom Old_Klas tersedia di bc_material
$colCheckKlas = $koneksi->query("SHOW COLUMNS FROM bc_material LIKE 'Old_Klas'");
if ($colCheckKlas && $colCheckKlas->num_rows === 0) {
    $koneksi->query("ALTER TABLE bc_material ADD COLUMN Old_Klas VARCHAR(100) NULL AFTER KLAS");
}

// Auto-migration: Pastikan tabel audit log bc_code_harmonize_log tersedia
$koneksi->query("CREATE TABLE IF NOT EXISTS `bc_code_harmonize_log` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `cmp_id` VARCHAR(30) NOT NULL DEFAULT 'ALL',
  `cluster_id` VARCHAR(50) NULL,
  `target_code` VARCHAR(100) NOT NULL,
  `old_codes` TEXT NOT NULL,
  `uraian` VARCHAR(255) NULL,
  `affected_tables` TEXT NULL,
  `total_affected_rows` INT DEFAULT 0,
  `changed_by` VARCHAR(50) NOT NULL,
  `user_ip` VARCHAR(50) NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_target (`target_code`),
  INDEX idx_cmp (`cmp_id`),
  INDEX idx_created (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$action = $_REQUEST['action'] ?? ($_GET['action'] ?? ($_POST['action'] ?? ''));
$reqCmp = trim($_REQUEST['cmp_id'] ?? ($_GET['cmp_id'] ?? ($_POST['cmp_id'] ?? $sessionCmpId)));

// =========================================================================
// 0. AJAX: SINKRONISASI KATALOG WINLINE ERP (MSSQL -> bc_winline_item_map)
// =========================================================================
if ($action === 'sync_winline') {
    header('Content-Type: application/json; charset=utf-8');

    $conn = getWinlineDb();
    if (!$conn) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal terhubung ke Microsoft SQL Server Winline ERP (192.168.170.254). Pastikan server aktif dan terhubung ke jaringan lokal.']);
        exit;
    }

    $res = $koneksi->query("SELECT DISTINCT KODE_BARANG FROM bc_material WHERE cmp_id IN ('FRM-1','FRM-2','FRM-3','PDPLB') AND KODE_BARANG IS NOT NULL AND KODE_BARANG <> ''");
    $allCodes = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $c = trim($r['KODE_BARANG']);
            if (!empty($c)) $allCodes[] = $c;
        }
    }

    $chunks = array_chunk($allCodes, 500);
    $totalSynced = 0;

    foreach ($chunks as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $sql = "SELECT c002, c003, c011 
                FROM cwldata..t024 WITH (NOLOCK)
                WHERE mesocomp = '05FI' 
                  AND mesoyear = 1512 
                  AND c002 IN ($placeholders)";
        $stmt = sqlsrv_query($conn, $sql, $chunk);
        if ($stmt) {
            $insertVals = [];
            while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
                $c002 = $koneksi->real_escape_string(trim($row['c002']));
                $c003 = $koneksi->real_escape_string(trim($row['c003'] ?? ''));
                $c011 = $koneksi->real_escape_string(trim($row['c011'] ?? ''));
                $insertVals[] = "('$c002', '$c003', '$c011', NOW())";
            }
            if (!empty($insertVals)) {
                $koneksi->query("INSERT INTO bc_winline_item_map (c002, c003, c011, updated_at) 
                                 VALUES " . implode(',', $insertVals) . " 
                                 ON DUPLICATE KEY UPDATE c003 = VALUES(c003), c011 = VALUES(c011), updated_at = NOW()");
                $totalSynced += count($insertVals);
            }
        }
    }

    echo json_encode([
        'status'       => 'OK',
        'message'      => "Sinkronisasi berhasil! Sebanyak $totalSynced item dicocokkan dengan katalog Winline ERP.",
        'total_synced' => $totalSynced
    ]);
    exit;
}

// =========================================================================
// 1. AJAX: AMBIL DATA CLUSTER BARANG MIRIP DENGAN REKOMENDASI KODE
// =========================================================================
if ($action === 'get_clusters') {
    header('Content-Type: application/json; charset=utf-8');

    $cmpFilter = "";
    if ($reqCmp !== 'ALL' && !empty($reqCmp)) {
        $escCmp = $koneksi->real_escape_string($reqCmp);
        $cmpFilter = "AND m.cmp_id = '$escCmp'";
    } else {
        $cmpFilter = "AND m.cmp_id IN ('FRM-1', 'FRM-2', 'FRM-3', 'PDPLB')";
    }

    // 1. Ambil data master barang
    $sql = "SELECT m.cmp_id, m.KODE_BARANG, m.URAIAN, m.POS_TARIF, m.KODE_SATUAN, m.KLAS, IFNULL(m.Old_Klas, '') AS Old_Klas, IFNULL(m.Old_KodeBarang, '') AS Old_KodeBarang 
            FROM bc_material m
            WHERE m.KODE_BARANG IS NOT NULL AND m.KODE_BARANG <> '' $cmpFilter
            ORDER BY m.URAIAN ASC, m.KODE_BARANG ASC";
    $res = $koneksi->query($sql);

    // 2. Ambil agregat transaksi per kode barang untuk efisiensi
    $txCounts = [];
    $cmp1ab2 = ($reqCmp !== 'ALL' && !empty($reqCmp)) ? "WHERE cmp_id = '" . $koneksi->real_escape_string($reqCmp) . "'" : "WHERE cmp_id IN ('FRM-1','FRM-2','FRM-3','PDPLB')";
    
    // Transaksi bc_1ab2
    $q1 = $koneksi->query("SELECT KODE_BARANG, COUNT(1) AS cnt FROM bc_1ab2 $cmp1ab2 GROUP BY KODE_BARANG");
    if ($q1) {
        while ($row = $q1->fetch_assoc()) {
            $txCounts[$row['KODE_BARANG']]['1ab2'] = (int)$row['cnt'];
        }
    }
    // Transaksi bc_issue_dtl
    $q2 = $koneksi->query("SELECT kode_barang, COUNT(1) AS cnt FROM bc_issue_dtl $cmp1ab2 GROUP BY kode_barang");
    if ($q2) {
        while ($row = $q2->fetch_assoc()) {
            $txCounts[$row['kode_barang']]['issue'] = (int)$row['cnt'];
        }
    }
    // Transaksi bc_so0 & bc_so
    $q3 = $koneksi->query("SELECT kode_barang, COUNT(1) AS cnt FROM bc_so0 $cmp1ab2 GROUP BY kode_barang");
    if ($q3) {
        while ($row = $q3->fetch_assoc()) {
            $txCounts[$row['kode_barang']]['so0'] = (int)$row['cnt'];
        }
    }
    // Transaksi bc_ceisa_tracebb
    $q4 = $koneksi->query("SELECT kode_brg, COUNT(1) AS cnt FROM bc_ceisa_tracebb $cmp1ab2 GROUP BY kode_brg");
    if ($q4) {
        while ($row = $q4->fetch_assoc()) {
            $txCounts[$row['kode_brg']]['trace'] = (int)$row['cnt'];
        }
    }

    // 2b. Ambil cache Winline ERP catalog map
    $winlineMap = [];
    $qWin = $koneksi->query("SELECT c002, c003, c011 FROM bc_winline_item_map");
    if ($qWin) {
        while ($w = $qWin->fetch_assoc()) {
            $winlineMap[$w['c002']] = [
                'desc'   => trim($w['c003'] ?? ''),
                'parent' => trim($w['c011'] ?? '')
            ];
        }
    }

    $rawItems = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $kode = trim($r['KODE_BARANG']);
            $uraian = trim($r['URAIAN'] ?? '');
            $base = preg_replace($suffixPattern, '', $kode);
            $normUraian = strtoupper(preg_replace('/[\s\-_#,\.\/\(\)]+/', ' ', $uraian));

            $cnt1ab2 = $txCounts[$kode]['1ab2'] ?? 0;
            $cntIssue = $txCounts[$kode]['issue'] ?? 0;
            $cntSo0 = $txCounts[$kode]['so0'] ?? 0;
            $cntTrace = $txCounts[$kode]['trace'] ?? 0;
            $totalTx = $cnt1ab2 + $cntIssue + $cntSo0 + $cntTrace;

            $winData = $winlineMap[$kode] ?? null;
            $inWinline = ($winData !== null);
            $winDesc = $winData ? $winData['desc'] : '';
            $winParent = $winData ? $winData['parent'] : '';

            $rawItems[] = [
                'cmp_id'           => $r['cmp_id'],
                'kode_barang'      => $kode,
                'base_code'        => $base,
                'uraian'           => $uraian,
                'norm_uraian'      => $normUraian,
                'pos_tarif'        => $r['POS_TARIF'] ?? '',
                'kode_satuan'      => $r['KODE_SATUAN'] ?? '',
                'klas'             => $r['KLAS'] ?? '',
                'old_klas_history' => $r['Old_Klas'] ?? '',
                'old_kode_history' => $r['Old_KodeBarang'] ?? '',
                'in_winline'       => $inWinline,
                'winline_desc'     => $winDesc,
                'winline_parent'   => $winParent,
                'tx_1ab2'          => $cnt1ab2,
                'tx_issue'         => $cntIssue,
                'tx_so0'           => $cntSo0,
                'tx_trace'         => $cntTrace,
                'total_tx'         => $totalTx
            ];
        }
    }

    // CLUSTERING ALGORITHM
    // 1. Deteksi berdasarkan Base Code (Suffix Variants)
    $clusters = [];
    $clusterMap = []; // code => cluster_id

    // Index by Base Code
    $byBase = [];
    foreach ($rawItems as $it) {
        $base = $it['base_code'];
        if (strlen($base) >= 4) {
            $byBase[$base][] = $it;
        }
    }

    $clusterSeq = 1;
    foreach ($byBase as $base => $items) {
        // Cek apakah ada lebih dari 1 kode unik
        $uniqueCodes = [];
        foreach ($items as $it) {
            $uniqueCodes[$it['kode_barang']] = true;
        }
        if (count($uniqueCodes) > 1) {
            $cId = 'CLS-BASE-' . $clusterSeq++;
            
            // Tentukan Uraian representatif & unit check
            $units = [];
            $klasMap = [];
            $primaryUraian = '';
            foreach ($items as $it) {
                if ($it['kode_satuan']) $units[strtoupper($it['kode_satuan'])] = true;
                if ($it['klas']) $klasMap[$it['klas']] = true;
                if (empty($primaryUraian) || strlen($it['uraian']) > strlen($primaryUraian)) {
                    $primaryUraian = $it['uraian'];
                }
            }

            // Tentukan Kode Rekomendasi:
            // 1. Cek apakah ada Parent Code resmi Winline (c011) di antara items
            // 2. Jika ada kode yang persis sama dengan base_code murni (tanpa suffix)
            // 3. Jika tidak, urutkan: prioritas terdaftar di Winline, lalu total transaksi tertinggi
            $recCode = $base;
            $winParentCandidate = '';
            $hasWinline = false;
            foreach ($items as $it) {
                if (!empty($it['in_winline'])) $hasWinline = true;
                if (!empty($it['winline_parent']) && isset($uniqueCodes[$it['winline_parent']])) {
                    $winParentCandidate = $it['winline_parent'];
                }
            }

            if (!empty($winParentCandidate)) {
                $recCode = $winParentCandidate;
            } elseif (isset($uniqueCodes[$base])) {
                $recCode = $base;
            } else {
                usort($items, function($a, $b) {
                    if ($a['in_winline'] !== $b['in_winline']) {
                        return $b['in_winline'] ? 1 : -1;
                    }
                    if ($b['total_tx'] === $a['total_tx']) {
                        return strlen($a['kode_barang']) <=> strlen($b['kode_barang']);
                    }
                    return $b['total_tx'] <=> $a['total_tx'];
                });
                $recCode = $items[0]['kode_barang'];
            }

            // Deduplikasi item list per kode_barang
            $groupedItems = [];
            foreach ($items as $it) {
                $k = $it['kode_barang'];
                if (!isset($groupedItems[$k])) {
                    $groupedItems[$k] = $it;
                    $groupedItems[$k]['plants'] = [$it['cmp_id']];
                } else {
                    if (!in_array($it['cmp_id'], $groupedItems[$k]['plants'])) {
                        $groupedItems[$k]['plants'][] = $it['cmp_id'];
                    }
                }
            }

            $clusters[$cId] = [
                'cluster_id'       => $cId,
                'match_type'       => 'SUFFIX_VARIANT',
                'type_label'       => 'Varian Suffix Kode',
                'badge_color'      => '#722ed1',
                'base_code'        => $base,
                'common_uraian'    => $primaryUraian ?: $base,
                'rekomendasi_kode' => $recCode,
                'unit_status'      => count($units) <= 1 ? 'MATCH' : 'MISMATCH',
                'units'            => array_keys($units),
                'klas_list'        => array_keys($klasMap),
                'has_winline'      => $hasWinline,
                'winline_parent'   => $winParentCandidate,
                'items'            => array_values($groupedItems)
            ];

            foreach (array_keys($uniqueCodes) as $k) {
                $clusterMap[$k] = $cId;
            }
        }
    }

    // 2. Deteksi berdasarkan Uraian Sama Persis (untuk yang belum masuk cluster base code)
    $byUraian = [];
    foreach ($rawItems as $it) {
        $nu = $it['norm_uraian'];
        if (strlen($nu) >= 4 && !in_array($nu, ['0 0000', '-', 'N A', 'NULL'])) {
            $byUraian[$nu][] = $it;
        }
    }

    foreach ($byUraian as $nu => $items) {
        $uniqueCodes = [];
        $unclusteredCodes = [];
        foreach ($items as $it) {
            $uniqueCodes[$it['kode_barang']] = true;
            if (!isset($clusterMap[$it['kode_barang']])) {
                $unclusteredCodes[$it['kode_barang']] = true;
            }
        }

        // Hanya buat cluster baru jika ada minimal 2 kode dan setidaknya 1 belum ter-cluster
        if (count($uniqueCodes) > 1 && count($unclusteredCodes) > 1) {
            $cId = 'CLS-DESC-' . $clusterSeq++;

            $units = [];
            $klasMap = [];
            $primaryUraian = $items[0]['uraian'];
            $hasWinlineDesc = false;
            foreach ($items as $it) {
                if ($it['kode_satuan']) $units[strtoupper($it['kode_satuan'])] = true;
                if ($it['klas']) $klasMap[$it['klas']] = true;
                if (!empty($it['in_winline'])) $hasWinlineDesc = true;
            }

            // Tentukan kode rekomendasi: prioritas terdaftar di Winline, lalu total transaksi tertinggi
            $candItems = array_filter($items, function($it) use ($unclusteredCodes) {
                return isset($unclusteredCodes[$it['kode_barang']]);
            });
            usort($candItems, function($a, $b) {
                if ($a['in_winline'] !== $b['in_winline']) {
                    return $b['in_winline'] ? 1 : -1;
                }
                if ($b['total_tx'] === $a['total_tx']) {
                    return strlen($a['kode_barang']) <=> strlen($b['kode_barang']);
                }
                return $b['total_tx'] <=> $a['total_tx'];
            });
            $recCode = !empty($candItems) ? $candItems[0]['kode_barang'] : $items[0]['kode_barang'];

            $groupedItems = [];
            foreach ($items as $it) {
                $k = $it['kode_barang'];
                if (!isset($unclusteredCodes[$k])) continue; // lewati yg sudah masuk cluster base
                if (!isset($groupedItems[$k])) {
                    $groupedItems[$k] = $it;
                    $groupedItems[$k]['plants'] = [$it['cmp_id']];
                } else {
                    if (!in_array($it['cmp_id'], $groupedItems[$k]['plants'])) {
                        $groupedItems[$k]['plants'][] = $it['cmp_id'];
                    }
                }
            }

            if (count($groupedItems) > 1) {
                $clusters[$cId] = [
                    'cluster_id'       => $cId,
                    'match_type'       => 'SAME_URAIAN',
                    'type_label'       => 'Uraian Sama Persis',
                    'badge_color'      => '#1890ff',
                    'base_code'        => $recCode,
                    'common_uraian'    => $primaryUraian,
                    'rekomendasi_kode' => $recCode,
                    'unit_status'      => count($units) <= 1 ? 'MATCH' : 'MISMATCH',
                    'units'            => array_keys($units),
                    'klas_list'        => array_keys($klasMap),
                    'has_winline'      => $hasWinlineDesc,
                    'winline_parent'   => '',
                    'items'            => array_values($groupedItems)
                ];
                foreach (array_keys($groupedItems) as $k) {
                    $clusterMap[$k] = $cId;
                }
            }
        }
    }

    $clusterList = array_values($clusters);

    // Hitung KPI
    $totalClusters = count($clusterList);
    $totalVariants = 0;
    $totalTxAffected = 0;
    $safeClusters = 0;
    $winlineClusters = 0;
    $winlineVariants = 0;

    foreach ($clusterList as $cl) {
        $totalVariants += count($cl['items']);
        if ($cl['unit_status'] === 'MATCH') $safeClusters++;
        if (!empty($cl['has_winline'])) $winlineClusters++;
        foreach ($cl['items'] as $it) {
            $totalTxAffected += (int)$it['total_tx'];
            if (!empty($it['in_winline'])) $winlineVariants++;
        }
    }

    echo json_encode([
        'status' => 'OK',
        'kpi'    => [
            'total_clusters'    => $totalClusters,
            'total_variants'    => $totalVariants,
            'total_tx_affected' => $totalTxAffected,
            'safe_clusters'     => $safeClusters,
            'winline_clusters'  => $winlineClusters,
            'winline_variants'  => $winlineVariants
        ],
        'data'   => $clusterList
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// =========================================================================
// 2. AJAX: PREVIEW DAMPAK UPDATE TABEL TRANSAKSI
// =========================================================================
if ($action === 'preview_update') {
    header('Content-Type: application/json; charset=utf-8');

    $targetCode = trim($_POST['target_code'] ?? '');
    $oldCodes = json_decode($_POST['old_codes'] ?? '[]', true);
    if (!is_array($oldCodes)) $oldCodes = [];

    // Filter keluar kode target dari daftar kode lama
    $cleanOld = [];
    foreach ($oldCodes as $c) {
        $c = trim((string)$c);
        if (!empty($c) && strcasecmp($c, $targetCode) !== 0) {
            $cleanOld[] = $c;
        }
    }
    $cleanOld = array_values(array_unique($cleanOld));

    if (empty($targetCode) || empty($cleanOld)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Parameter target_code dan old_codes wajib diisi.']);
        exit;
    }

    $escOldList = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $cleanOld)) . "'";
    $cmpFilter = ($reqCmp !== 'ALL' && !empty($reqCmp)) ? "AND cmp_id = '" . $koneksi->real_escape_string($reqCmp) . "'" : "AND cmp_id IN ('FRM-1','FRM-2','FRM-3','PDPLB')";

    $preview = [];

    // 1. bc_1ab2 (IT Inventory)
    $q = $koneksi->query("SELECT COUNT(1) AS cnt FROM bc_1ab2 WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
    $preview['bc_1ab2'] = $q ? (int)$q->fetch_assoc()['cnt'] : 0;

    // 2. bc_issue_dtl (Mutasi Produksi PowerBuilder)
    $q = $koneksi->query("SELECT COUNT(1) AS cnt FROM bc_issue_dtl WHERE kode_barang IN ($escOldList) $cmpFilter");
    $preview['bc_issue_dtl'] = $q ? (int)$q->fetch_assoc()['cnt'] : 0;

    // 3. bc_so0 & bc_so (Stock Opname)
    $q = $koneksi->query("SELECT COUNT(1) AS cnt FROM bc_so0 WHERE kode_barang IN ($escOldList) $cmpFilter");
    $preview['bc_so0'] = $q ? (int)$q->fetch_assoc()['cnt'] : 0;

    $q = $koneksi->query("SELECT COUNT(1) AS cnt FROM bc_so WHERE kode_barang IN ($escOldList) $cmpFilter");
    $preview['bc_so'] = $q ? (int)$q->fetch_assoc()['cnt'] : 0;

    // 4. bc_ceisa_tracebb (Traceability Bahan Baku)
    $q = $koneksi->query("SELECT COUNT(1) AS cnt FROM bc_ceisa_tracebb WHERE kode_brg IN ($escOldList) $cmpFilter");
    $preview['bc_ceisa_tracebb'] = $q ? (int)$q->fetch_assoc()['cnt'] : 0;

    // 5. bc_1ab2_revisi
    $q = $koneksi->query("SELECT COUNT(1) AS cnt FROM bc_1ab2_revisi WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
    $preview['bc_1ab2_revisi'] = $q ? (int)$q->fetch_assoc()['cnt'] : 0;

    // 6. Master bc_material
    $q = $koneksi->query("SELECT COUNT(1) AS cnt FROM bc_material WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
    $preview['bc_material_old'] = $q ? (int)$q->fetch_assoc()['cnt'] : 0;

    $qTgt = $koneksi->query("SELECT COUNT(1) AS cnt FROM bc_material WHERE KODE_BARANG = '" . $koneksi->real_escape_string($targetCode) . "' $cmpFilter");
    $preview['target_exists_in_master'] = $qTgt ? ((int)$qTgt->fetch_assoc()['cnt'] > 0) : false;

    $totalAffected = array_sum($preview) - ($preview['target_exists_in_master'] ? 1 : 0);

    echo json_encode([
        'status'          => 'OK',
        'target_code'     => $targetCode,
        'old_codes'       => $cleanOld,
        'preview'         => $preview,
        'total_affected'  => $totalAffected
    ]);
    exit;
}

// =========================================================================
// 2b. AJAX: RINCIAN SUMBER DATA TRANSAKSI DETAIL PER KODE BARANG
// =========================================================================
if ($action === 'get_tx_details') {
    header('Content-Type: application/json; charset=utf-8');

    $kode = trim($_GET['kode_barang'] ?? '');
    $cmp = trim($_GET['cmp_id'] ?? $reqCmp);

    if (empty($kode)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Parameter kode_barang wajib diisi.']);
        exit;
    }

    $escKode = $koneksi->real_escape_string($kode);
    $cmpFilter = ($cmp !== 'ALL' && !empty($cmp)) ? "AND cmp_id = '" . $koneksi->real_escape_string($cmp) . "'" : "AND cmp_id IN ('FRM-1','FRM-2','FRM-3','PDPLB')";

    // 1. bc_1ab2 (IT Inventory)
    $q1 = $koneksi->query("SELECT 
        cmp_id, BC, NOMOR_DAFTAR, TANGGAL_DAFTAR, NO_BUKTI, TGL_BUKTI, 
        NAMA_BS, NOMOR_AJU, QTY, UNIT, AB, TGL_PROSES, URAIAN, KLAS
        FROM bc_1ab2 
        WHERE KODE_BARANG = '$escKode' $cmpFilter
        ORDER BY COALESCE(TGL_PROSES, TANGGAL_DAFTAR) DESC, NOMOR_DAFTAR DESC 
        LIMIT 50");
    $rec1ab2 = [];
    if ($q1) {
        while ($r = $q1->fetch_assoc()) $rec1ab2[] = $r;
    }

    // 2. bc_issue_dtl (Mutasi Produksi)
    $q2 = $koneksi->query("SELECT 
        cmp_id, id_hdr, kode_barang, nama_barang, qty, sat, note, wo
        FROM bc_issue_dtl 
        WHERE kode_barang = '$escKode' $cmpFilter
        ORDER BY id_hdr DESC 
        LIMIT 50");
    $recIssue = [];
    if ($q2) {
        while ($r = $q2->fetch_assoc()) $recIssue[] = $r;
    }

    // 3. bc_so0 & bc_so (Stock Opname)
    $recSo = [];
    $q3 = $koneksi->query("SELECT 
        cmp_id, tgl_so AS periode, kode_barang, unit, stok, aktual, selisih, note, 'SO' AS sumber
        FROM bc_so 
        WHERE kode_barang = '$escKode' $cmpFilter
        UNION ALL
        SELECT 
        cmp_id, tahun AS periode, kode_barang, unit, stok_awal AS stok, stok_awal AS aktual, 0 AS selisih, 'Saldo Awal' AS note, 'SO0' AS sumber
        FROM bc_so0 
        WHERE kode_barang = '$escKode' $cmpFilter
        LIMIT 50");
    if ($q3) {
        while ($r = $q3->fetch_assoc()) $recSo[] = $r;
    }

    // 4. bc_ceisa_tracebb (Traceability Bahan Baku)
    $q4 = $koneksi->query("SELECT 
        cmp_id, nomor_aju, jenis_bc, no_daftar, tgl_daftar, kode_brg, nama_brg, qty_use, sat
        FROM bc_ceisa_tracebb 
        WHERE kode_brg = '$escKode' $cmpFilter
        ORDER BY tgl_daftar DESC 
        LIMIT 50");
    $recTrace = [];
    if ($q4) {
        while ($r = $q4->fetch_assoc()) $recTrace[] = $r;
    }

    echo json_encode([
        'status' => 'OK',
        'kode_barang' => $kode,
        'records' => [
            'bc_1ab2' => $rec1ab2,
            'bc_issue_dtl' => $recIssue,
            'bc_so' => $recSo,
            'bc_ceisa_tracebb' => $recTrace
        ]
    ]);
    exit;
}

// =========================================================================
// 3. AJAX: EKSEKUSI UPDATE / PENYELARASAN SELURUH TABEL TERKAIT
// =========================================================================
if ($action === 'execute_update') {
    header('Content-Type: application/json; charset=utf-8');

    $targetCode = trim($_POST['target_code'] ?? '');
    $oldCodes = json_decode($_POST['old_codes'] ?? '[]', true);
    if (!is_array($oldCodes)) $oldCodes = [];

    $cleanOld = [];
    foreach ($oldCodes as $c) {
        $c = trim((string)$c);
        if (!empty($c) && strcasecmp($c, $targetCode) !== 0) {
            $cleanOld[] = $c;
        }
    }
    $cleanOld = array_values(array_unique($cleanOld));

    if (empty($targetCode)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Kode target (kode rekomendasi) wajib ditentukan.']);
        exit;
    }
    if (empty($cleanOld)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Silakan tentukan minimal 1 kode lama yang akan diselaraskan.']);
        exit;
    }

    $escTarget = $koneksi->real_escape_string($targetCode);
    $escOldList = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $cleanOld)) . "'";
    $cmpFilter = ($reqCmp !== 'ALL' && !empty($reqCmp)) ? "AND cmp_id = '" . $koneksi->real_escape_string($reqCmp) . "'" : "AND cmp_id IN ('FRM-1','FRM-2','FRM-3','PDPLB')";

    // Target plants list
    $plants = ($reqCmp !== 'ALL' && !empty($reqCmp)) ? [$reqCmp] : ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'];

    $koneksi->begin_transaction();
    try {
        $logResults = [];

        // 1. UPDATE bc_1ab2 (IT Inventory 1A, 1B, Mutasi)
        $koneksi->query("UPDATE IGNORE bc_1ab2 SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
        $logResults['bc_1ab2'] = max(0, (int)$koneksi->affected_rows);

        // 2. UPDATE bc_issue_dtl (Mutasi Produksi PowerBuilder w_issue)
        $koneksi->query("UPDATE bc_issue_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
        $logResults['bc_issue_dtl'] = max(0, (int)$koneksi->affected_rows);

        // 3. UPDATE bc_so0 (Konsolidasi Saldo Awal / Stok Opname Master)
        $qSo0 = $koneksi->query("SELECT cmp_id, tahun, MAX(unit) as unit, SUM(stok_awal) as tot_stok FROM bc_so0 WHERE kode_barang IN ('$escTarget', $escOldList) $cmpFilter GROUP BY cmp_id, tahun");
        $so0Count = 0;
        if ($qSo0 && $qSo0->num_rows > 0) {
            $so0Rows = [];
            while ($sr = $qSo0->fetch_assoc()) $so0Rows[] = $sr;
            $koneksi->query("DELETE FROM bc_so0 WHERE kode_barang IN ('$escTarget', $escOldList) $cmpFilter");
            foreach ($so0Rows as $sr) {
                $ecmp = $koneksi->real_escape_string($sr['cmp_id']);
                $eth = $koneksi->real_escape_string($sr['tahun']);
                $eun = $koneksi->real_escape_string($sr['unit']);
                $tot = (float)$sr['tot_stok'];
                $koneksi->query("INSERT INTO bc_so0 (cmp_id, tahun, kode_barang, unit, stok_awal, set_by) VALUES ('$ecmp', '$eth', '$escTarget', '$eun', $tot, 'HARMONISASI') ON DUPLICATE KEY UPDATE stok_awal = stok_awal + VALUES(stok_awal)");
                $so0Count++;
            }
        }
        $logResults['bc_so0'] = $so0Count;

        // 4. UPDATE bc_so (Konsolidasi Stok Opname Transaksi)
        $qSo = $koneksi->query("SELECT cmp_id, tgl_so, unit, MAX(sesuai) as sesuai, SUM(stok) as tot_stok, SUM(aktual) as tot_aktual, SUM(selisih) as tot_selisih, MAX(note) as note, MAX(tipe) as tipe FROM bc_so WHERE kode_barang IN ('$escTarget', $escOldList) $cmpFilter GROUP BY cmp_id, tgl_so, unit");
        $soCount = 0;
        if ($qSo && $qSo->num_rows > 0) {
            $soRows = [];
            while ($sr = $qSo->fetch_assoc()) $soRows[] = $sr;
            $koneksi->query("DELETE FROM bc_so WHERE kode_barang IN ('$escTarget', $escOldList) $cmpFilter");
            foreach ($soRows as $sr) {
                $ecmp = $koneksi->real_escape_string($sr['cmp_id']);
                $etgl = $koneksi->real_escape_string($sr['tgl_so']);
                $eun = $koneksi->real_escape_string($sr['unit']);
                $esesuai = $koneksi->real_escape_string($sr['sesuai'] ?? 'Y');
                $stok = (float)$sr['tot_stok'];
                $akt = (float)$sr['tot_aktual'];
                $sel = (float)$sr['tot_selisih'];
                $enote = $koneksi->real_escape_string($sr['note'] ?? '');
                $etipe = $koneksi->real_escape_string($sr['tipe'] ?? '');
                $koneksi->query("INSERT INTO bc_so (cmp_id, tgl_so, kode_barang, unit, stok, sesuai, aktual, selisih, set_by, note, tipe) VALUES ('$ecmp', '$etgl', '$escTarget', '$eun', $stok, '$esesuai', $akt, $sel, 'HARMONISASI', '$enote', '$etipe') ON DUPLICATE KEY UPDATE stok = stok + VALUES(stok), aktual = aktual + VALUES(aktual), selisih = selisih + VALUES(selisih)");
                $soCount++;
            }
        }
        $logResults['bc_so'] = $soCount;

        // 5. UPDATE bc_ceisa_tracebb (Traceability Bahan Baku CEISA 4.0)
        $koneksi->query("UPDATE bc_ceisa_tracebb SET kode_brg = '$escTarget' WHERE kode_brg IN ($escOldList) $cmpFilter");
        $logResults['bc_ceisa_tracebb'] = max(0, (int)$koneksi->affected_rows);

        // 6. UPDATE bc_1ab2_revisi
        $koneksi->query("UPDATE bc_1ab2_revisi SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
        $logResults['bc_1ab2_revisi'] = max(0, (int)$koneksi->affected_rows);

        // 7. UPDATE bc_1ab, bc_1c, bc_1d (Tabel agregat / historis jika ada)
        @$koneksi->query("UPDATE bc_1ab SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
        @$koneksi->query("UPDATE bc_1c SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
        @$koneksi->query("UPDATE bc_1d SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOldList) $cmpFilter");

        // 8. UPDATE Modul Transaksi Lainnya (PO, DO, SI, PI, Dept Request, Issue2)
        @$koneksi->query("UPDATE bc_issue2 SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
        @$koneksi->query("UPDATE bc_issue_aju SET kode_brg = '$escTarget' WHERE kode_brg IN ($escOldList) $cmpFilter");
        @$koneksi->query("UPDATE bc_issue_dept_req_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
        @$koneksi->query("UPDATE bc_po_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
        @$koneksi->query("UPDATE bc_do_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
        @$koneksi->query("UPDATE bc_si_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
        @$koneksi->query("UPDATE bc_pi_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
        @$koneksi->query("UPDATE bc_wo_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
        @$koneksi->query("UPDATE bc_ceisa_barang SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
        @$koneksi->query("UPDATE bc_ceisa_bahanbaku SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");

        // 9. HARMONISASI MASTER DATA (bc_material)
        // Simpan seluruh kode lama ke kolom Old_KodeBarang sebelum dilebur/dihapus
        foreach ($plants as $p) {
            $ep = $koneksi->real_escape_string($p);

            // Kumpulkan riwayat kode lama
            $historyCodes = $cleanOld;
            $qOldH = $koneksi->query("SELECT Old_KodeBarang FROM bc_material WHERE KODE_BARANG IN ($escOldList) AND cmp_id = '$ep'");
            if ($qOldH) {
                while ($rowH = $qOldH->fetch_assoc()) {
                    if (!empty($rowH['Old_KodeBarang'])) {
                        $parts = array_map('trim', explode(',', $rowH['Old_KodeBarang']));
                        $historyCodes = array_merge($historyCodes, $parts);
                    }
                }
            }
            $qTgtH = $koneksi->query("SELECT Old_KodeBarang FROM bc_material WHERE KODE_BARANG = '$escTarget' AND cmp_id = '$ep' LIMIT 1");
            if ($qTgtH && $rowTgt = $qTgtH->fetch_assoc()) {
                if (!empty($rowTgt['Old_KodeBarang'])) {
                    $parts = array_map('trim', explode(',', $rowTgt['Old_KodeBarang']));
                    $historyCodes = array_merge($historyCodes, $parts);
                }
            }
            // Bersihkan duplikat & abaikan targetCode sendiri
            $historyCodes = array_values(array_unique(array_filter($historyCodes, function($c) use ($targetCode) {
                return !empty($c) && strcasecmp($c, $targetCode) !== 0;
            })));
            $mergedOldStr = $koneksi->real_escape_string(implode(', ', $historyCodes));

            $qCheck = $koneksi->query("SELECT 1 FROM bc_material WHERE KODE_BARANG = '$escTarget' AND cmp_id = '$ep' LIMIT 1");
            if ($qCheck && $qCheck->num_rows === 0) {
                // Target belum ada di plant ini: buat baru dengan mewarisi metadata terbaik & simpan Old_KodeBarang & Old_Klas
                $koneksi->query("INSERT IGNORE INTO bc_material (cmp_id, KODE_BARANG, URAIAN, POS_TARIF, KODE_SATUAN, KLAS, Old_Klas, Old_KodeBarang, AKTIF, TGL_REGISTER, TGL_UPDATE)
                    SELECT '$ep', '$escTarget', URAIAN, POS_TARIF, KODE_SATUAN, KLAS, Old_Klas, '$mergedOldStr', 'Y', NOW(), NOW()
                    FROM bc_material 
                    WHERE KODE_BARANG IN ($escOldList) AND cmp_id = '$ep'
                    ORDER BY LENGTH(URAIAN) DESC LIMIT 1");
            } else {
                // Perbarui kolom Old_KodeBarang pada target record
                $koneksi->query("UPDATE bc_material SET Old_KodeBarang = '$mergedOldStr', TGL_UPDATE = NOW() WHERE KODE_BARANG = '$escTarget' AND cmp_id = '$ep'");
            }
        }
        // Hapus oldCodes yang sudah dilebur dari bc_material agar master data bersih
        $koneksi->query("DELETE FROM bc_material WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
        $logResults['bc_material_cleaned'] = max(0, (int)$koneksi->affected_rows);

        // 10. Catat Audit Log ke bc_code_harmonize_log
        $uraianTgt = '';
        $qUr = $koneksi->query("SELECT URAIAN FROM bc_material WHERE KODE_BARANG = '$escTarget' LIMIT 1");
        if ($qUr && $rUr = $qUr->fetch_assoc()) {
            $uraianTgt = $rUr['URAIAN'] ?? '';
        }
        $totalHarmonizeRows = array_sum($logResults);
        $affJson = json_encode($logResults);
        $oldCodesJoined = implode(', ', $cleanOld);
        $clusterId = trim($_POST['cluster_id'] ?? '');
        $stmtHLog = $koneksi->prepare("
            INSERT INTO bc_code_harmonize_log
            (cmp_id, cluster_id, target_code, old_codes, uraian, affected_tables, total_affected_rows, changed_by, user_ip, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        if ($stmtHLog) {
            $stmtHLog->bind_param("ssssssiss", $reqCmp, $clusterId, $targetCode, $oldCodesJoined, $uraianTgt, $affJson, $totalHarmonizeRows, $currentUser, $clientIp);
            $stmtHLog->execute();
            $stmtHLog->close();
        }

        $koneksi->commit();

        echo json_encode([
            'status'     => 'OK',
            'message'    => "Harmonisasi sukses! Kode lama (" . implode(', ', $cleanOld) . ") berhasil diselaraskan ke '$targetCode'.",
            'log'        => $logResults
        ]);
        exit;
    } catch (Throwable $e) {
        $koneksi->rollback();
        echo json_encode([
            'status'  => 'ERROR',
            'message' => 'Gagal mengeksekusi update harmonisasi: ' . $e->getMessage()
        ]);
        exit;
    }
}

// =========================================================================
// 4. AJAX: BATCH HARMONIZATION (MASSAL)
// =========================================================================
if ($action === 'batch_harmonize') {
    header('Content-Type: application/json; charset=utf-8');

    $batchDataJson = $_POST['batch_data'] ?? '[]';
    $batchData = json_decode($batchDataJson, true);
    if (!is_array($batchData) || empty($batchData)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Daftar data kelompok batch kosong.']);
        exit;
    }

    $successCount = 0;
    $totalUpdatedRecords = 0;
    $errors = [];

    $cmpFilter = ($reqCmp !== 'ALL' && !empty($reqCmp)) ? "AND cmp_id = '" . $koneksi->real_escape_string($reqCmp) . "'" : "AND cmp_id IN ('FRM-1','FRM-2','FRM-3','PDPLB')";
    $plants = ($reqCmp !== 'ALL' && !empty($reqCmp)) ? [$reqCmp] : ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'];

    foreach ($batchData as $b) {
        $targetCode = trim($b['target_code'] ?? '');
        $oldCodes = $b['old_codes'] ?? [];
        $clusterId = trim($b['cluster_id'] ?? '');
        if (!is_array($oldCodes)) continue;

        $cleanOld = [];
        foreach ($oldCodes as $c) {
            $c = trim((string)$c);
            if (!empty($c) && strcasecmp($c, $targetCode) !== 0) {
                $cleanOld[] = $c;
            }
        }
        $cleanOld = array_values(array_unique($cleanOld));
        if (empty($targetCode) || empty($cleanOld)) continue;

        $escTarget = $koneksi->real_escape_string($targetCode);
        $escOldList = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $cleanOld)) . "'";

        $koneksi->begin_transaction();
        try {
            $clusterLog = [];

            // 1. UPDATE bc_1ab2
            $koneksi->query("UPDATE IGNORE bc_1ab2 SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
            $aff = max(0, (int)$koneksi->affected_rows);
            $totalUpdatedRecords += $aff;
            $clusterLog['bc_1ab2'] = $aff;

            // 2. UPDATE bc_issue_dtl
            $koneksi->query("UPDATE bc_issue_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
            $aff = max(0, (int)$koneksi->affected_rows);
            $totalUpdatedRecords += $aff;
            $clusterLog['bc_issue_dtl'] = $aff;

            // 3. UPDATE bc_so0 (Konsolidasi Saldo Awal / Stok Opname Master)
            $qSo0 = $koneksi->query("SELECT cmp_id, tahun, MAX(unit) as unit, SUM(stok_awal) as tot_stok FROM bc_so0 WHERE kode_barang IN ('$escTarget', $escOldList) $cmpFilter GROUP BY cmp_id, tahun");
            $so0Count = 0;
            if ($qSo0 && $qSo0->num_rows > 0) {
                $so0Rows = [];
                while ($sr = $qSo0->fetch_assoc()) $so0Rows[] = $sr;
                $koneksi->query("DELETE FROM bc_so0 WHERE kode_barang IN ('$escTarget', $escOldList) $cmpFilter");
                foreach ($so0Rows as $sr) {
                    $ecmp = $koneksi->real_escape_string($sr['cmp_id']);
                    $eth = $koneksi->real_escape_string($sr['tahun']);
                    $eun = $koneksi->real_escape_string($sr['unit']);
                    $tot = (float)$sr['tot_stok'];
                    $koneksi->query("INSERT INTO bc_so0 (cmp_id, tahun, kode_barang, unit, stok_awal, set_by) VALUES ('$ecmp', '$eth', '$escTarget', '$eun', $tot, 'HARMONISASI') ON DUPLICATE KEY UPDATE stok_awal = stok_awal + VALUES(stok_awal)");
                    $so0Count++;
                }
            }
            $totalUpdatedRecords += $so0Count;
            $clusterLog['bc_so0'] = $so0Count;

            // 4. UPDATE bc_so (Konsolidasi Stok Opname Transaksi)
            $qSo = $koneksi->query("SELECT cmp_id, tgl_so, unit, MAX(sesuai) as sesuai, SUM(stok) as tot_stok, SUM(aktual) as tot_aktual, SUM(selisih) as tot_selisih, MAX(note) as note, MAX(tipe) as tipe FROM bc_so WHERE kode_barang IN ('$escTarget', $escOldList) $cmpFilter GROUP BY cmp_id, tgl_so, unit");
            $soCount = 0;
            if ($qSo && $qSo->num_rows > 0) {
                $soRows = [];
                while ($sr = $qSo->fetch_assoc()) $soRows[] = $sr;
                $koneksi->query("DELETE FROM bc_so WHERE kode_barang IN ('$escTarget', $escOldList) $cmpFilter");
                foreach ($soRows as $sr) {
                    $ecmp = $koneksi->real_escape_string($sr['cmp_id']);
                    $etgl = $koneksi->real_escape_string($sr['tgl_so']);
                    $eun = $koneksi->real_escape_string($sr['unit']);
                    $esesuai = $koneksi->real_escape_string($sr['sesuai'] ?? 'Y');
                    $stok = (float)$sr['tot_stok'];
                    $akt = (float)$sr['tot_aktual'];
                    $sel = (float)$sr['tot_selisih'];
                    $enote = $koneksi->real_escape_string($sr['note'] ?? '');
                    $etipe = $koneksi->real_escape_string($sr['tipe'] ?? '');
                    $koneksi->query("INSERT INTO bc_so (cmp_id, tgl_so, kode_barang, unit, stok, sesuai, aktual, selisih, set_by, note, tipe) VALUES ('$ecmp', '$etgl', '$escTarget', '$eun', $stok, '$esesuai', $akt, $sel, 'HARMONISASI', '$enote', '$etipe') ON DUPLICATE KEY UPDATE stok = stok + VALUES(stok), aktual = aktual + VALUES(aktual), selisih = selisih + VALUES(selisih)");
                    $soCount++;
                }
            }
            $totalUpdatedRecords += $soCount;
            $clusterLog['bc_so'] = $soCount;

            // 5. UPDATE bc_ceisa_tracebb
            $koneksi->query("UPDATE bc_ceisa_tracebb SET kode_brg = '$escTarget' WHERE kode_brg IN ($escOldList) $cmpFilter");
            $aff = max(0, (int)$koneksi->affected_rows);
            $totalUpdatedRecords += $aff;
            $clusterLog['bc_ceisa_tracebb'] = $aff;

            // 6. UPDATE bc_1ab2_revisi
            $koneksi->query("UPDATE bc_1ab2_revisi SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
            $aff = max(0, (int)$koneksi->affected_rows);
            if ($aff > 0) $clusterLog['bc_1ab2_revisi'] = $aff;

            // 7. UPDATE bc_1ab, bc_1c, bc_1d
            @$koneksi->query("UPDATE bc_1ab SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
            @$koneksi->query("UPDATE bc_1c SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
            @$koneksi->query("UPDATE bc_1d SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOldList) $cmpFilter");

            // 8. UPDATE transaksi tambahan
            @$koneksi->query("UPDATE bc_issue2 SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
            $aff = max(0, (int)$koneksi->affected_rows);
            if ($aff > 0) { $totalUpdatedRecords += $aff; $clusterLog['bc_issue2'] = $aff; }

            @$koneksi->query("UPDATE bc_issue_aju SET kode_brg = '$escTarget' WHERE kode_brg IN ($escOldList) $cmpFilter");
            @$koneksi->query("UPDATE bc_issue_dept_req_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
            @$koneksi->query("UPDATE bc_po_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
            @$koneksi->query("UPDATE bc_do_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
            @$koneksi->query("UPDATE bc_si_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
            @$koneksi->query("UPDATE bc_pi_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
            @$koneksi->query("UPDATE bc_wo_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
            @$koneksi->query("UPDATE bc_ceisa_barang SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
            @$koneksi->query("UPDATE bc_ceisa_bahanbaku SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");

            // 9. Master data: Simpan seluruh kode lama ke Old_KodeBarang
            foreach ($plants as $p) {
                $ep = $koneksi->real_escape_string($p);

                $historyCodes = $cleanOld;
                $qOldH = $koneksi->query("SELECT Old_KodeBarang FROM bc_material WHERE KODE_BARANG IN ($escOldList) AND cmp_id = '$ep'");
                if ($qOldH) {
                    while ($rowH = $qOldH->fetch_assoc()) {
                        if (!empty($rowH['Old_KodeBarang'])) {
                            $parts = array_map('trim', explode(',', $rowH['Old_KodeBarang']));
                            $historyCodes = array_merge($historyCodes, $parts);
                        }
                    }
                }
                $qTgtH = $koneksi->query("SELECT Old_KodeBarang FROM bc_material WHERE KODE_BARANG = '$escTarget' AND cmp_id = '$ep' LIMIT 1");
                if ($qTgtH && $rowTgt = $qTgtH->fetch_assoc()) {
                    if (!empty($rowTgt['Old_KodeBarang'])) {
                        $parts = array_map('trim', explode(',', $rowTgt['Old_KodeBarang']));
                        $historyCodes = array_merge($historyCodes, $parts);
                    }
                }
                $historyCodes = array_values(array_unique(array_filter($historyCodes, function($c) use ($targetCode) {
                    return !empty($c) && strcasecmp($c, $targetCode) !== 0;
                })));
                $mergedOldStr = $koneksi->real_escape_string(implode(', ', $historyCodes));

                $qCheck = $koneksi->query("SELECT 1 FROM bc_material WHERE KODE_BARANG = '$escTarget' AND cmp_id = '$ep' LIMIT 1");
                if ($qCheck && $qCheck->num_rows === 0) {
                    $koneksi->query("INSERT IGNORE INTO bc_material (cmp_id, KODE_BARANG, URAIAN, POS_TARIF, KODE_SATUAN, KLAS, Old_Klas, Old_KodeBarang, AKTIF, TGL_REGISTER, TGL_UPDATE)
                        SELECT '$ep', '$escTarget', URAIAN, POS_TARIF, KODE_SATUAN, KLAS, Old_Klas, '$mergedOldStr', 'Y', NOW(), NOW()
                        FROM bc_material 
                        WHERE KODE_BARANG IN ($escOldList) AND cmp_id = '$ep'
                        ORDER BY LENGTH(URAIAN) DESC LIMIT 1");
                } else {
                    $koneksi->query("UPDATE bc_material SET Old_KodeBarang = '$mergedOldStr', TGL_UPDATE = NOW() WHERE KODE_BARANG = '$escTarget' AND cmp_id = '$ep'");
                }
            }
            $koneksi->query("DELETE FROM bc_material WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
            $affMatClean = max(0, (int)$koneksi->affected_rows);
            $clusterLog['bc_material_cleaned'] = $affMatClean;

            // 10. Catat Audit Log per cluster ke bc_code_harmonize_log
            $uraianTgt = '';
            $qUr = $koneksi->query("SELECT URAIAN FROM bc_material WHERE KODE_BARANG = '$escTarget' LIMIT 1");
            if ($qUr && $rUr = $qUr->fetch_assoc()) {
                $uraianTgt = $rUr['URAIAN'] ?? '';
            }
            $clusterTotal = array_sum($clusterLog);
            $affJson = json_encode($clusterLog);
            $oldCodesJoined = implode(', ', $cleanOld);
            $stmtHLog = $koneksi->prepare("
                INSERT INTO bc_code_harmonize_log
                (cmp_id, cluster_id, target_code, old_codes, uraian, affected_tables, total_affected_rows, changed_by, user_ip, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            if ($stmtHLog) {
                $stmtHLog->bind_param("ssssssiss", $reqCmp, $clusterId, $targetCode, $oldCodesJoined, $uraianTgt, $affJson, $clusterTotal, $currentUser, $clientIp);
                $stmtHLog->execute();
                $stmtHLog->close();
            }

            $koneksi->commit();
            $successCount++;
        } catch (Throwable $e) {
            $koneksi->rollback();
            $errors[] = "Cluster target '$targetCode': " . $e->getMessage();
        }
    }

    echo json_encode([
        'status'         => 'OK',
        'success_count'  => $successCount,
        'total_updated'  => $totalUpdatedRecords,
        'errors'         => $errors,
        'message'        => "Berhasil mengharmonisasi $successCount kelompok kode barang ($totalUpdatedRecords baris transaksi diperbarui)."
    ]);
    exit;
}

// =========================================================================
// 5. AJAX: GET HARMONIZE AUDIT LOG (bc_code_harmonize_log)
// =========================================================================
if ($action === 'get_harmonize_log') {
    header('Content-Type: application/json; charset=utf-8');

    $search = trim($_GET['q'] ?? '');
    $where = [];
    if (!empty($search)) {
        $s = $koneksi->real_escape_string($search);
        $where[] = "(target_code LIKE '%$s%' OR old_codes LIKE '%$s%' OR uraian LIKE '%$s%' OR changed_by LIKE '%$s%')";
    }
    $whereSql = !empty($where) ? "WHERE " . implode(' AND ', $where) : "";

    $sql = "SELECT * FROM bc_code_harmonize_log $whereSql ORDER BY created_at DESC LIMIT 500";
    $res = $koneksi->query($sql);
    $data = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $data[] = $r;
        }
    }

    echo json_encode([
        'status' => 'OK',
        'count'  => count($data),
        'data'   => $data
    ]);
    exit;
}

// =========================================================================
// 6. AJAX: RECOVER / ROLLBACK HARMONISASI KODE BARANG
// =========================================================================
if ($action === 'recover_harmonize') {
    header('Content-Type: application/json; charset=utf-8');

    $logId = (int)($_POST['log_id'] ?? 0);
    $targetCode = trim($_POST['target_code'] ?? '');
    $oldCodesInput = $_POST['old_codes'] ?? '';
    
    // Jika log_id diberikan, ambil dari bc_code_harmonize_log
    $logRow = null;
    if ($logId > 0) {
        $qLog = $koneksi->query("SELECT * FROM bc_code_harmonize_log WHERE id = $logId LIMIT 1");
        if ($qLog && $rLog = $qLog->fetch_assoc()) {
            $logRow = $rLog;
            $targetCode = trim($logRow['target_code']);
            $oldCodesInput = $logRow['old_codes'];
        }
    }

    if (empty($targetCode)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Kode target tidak ditemukan atau tidak valid.']);
        exit;
    }

    $oldCodes = [];
    if (is_array($oldCodesInput)) {
        $oldCodes = $oldCodesInput;
    } elseif (is_string($oldCodesInput)) {
        $oldCodes = array_map('trim', explode(',', $oldCodesInput));
    }
    $oldCodes = array_values(array_unique(array_filter($oldCodes, function($c) use ($targetCode) {
        return !empty($c) && strcasecmp($c, $targetCode) !== 0;
    })));

    if (empty($oldCodes)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Tidak ditemukan kode barang asal (old codes) yang perlu di-recover.']);
        exit;
    }

    $plantDbMap = [
        'FRM-1' => 'tpbdb',
        'FRM-2' => 'tpbdelta',
        'FRM-3' => 'tpbfrm3',
        'PDPLB' => 'tpbplb'
    ];

    $logCmp = $logRow['cmp_id'] ?? ($reqCmp ?? 'ALL');
    $plants = ($logCmp !== 'ALL' && !empty($logCmp) && isset($plantDbMap[$logCmp])) ? [$logCmp] : ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'];

    $koneksi->begin_transaction();
    $recoveredCounts = [
        'bc_1ab2' => 0,
        'bc_issue_dtl' => 0,
        'bc_so0' => 0,
        'bc_so' => 0,
        'bc_ceisa_tracebb' => 0,
        'bc_material' => 0
    ];

    try {
        foreach ($plants as $p) {
            $srcDb = $plantDbMap[$p] ?? 'tpbdb';
            $c3306 = @mysqli_connect('127.0.0.1', 'beacukai', 'beacukai', $srcDb, 3306);

            foreach ($oldCodes as $old) {
                $escOld = $koneksi->real_escape_string($old);
                $escTarget = $koneksi->real_escape_string($targetCode);
                $escP = $koneksi->real_escape_string($p);

                if ($c3306) {
                    // 1. RECOVER bc_1ab2 dari port 3306
                    $q1ab2 = $c3306->query("SELECT NOMOR_AJU, SERI_BARANG FROM bc_1ab2 WHERE KODE_BARANG = '$escOld'");
                    if ($q1ab2 && $q1ab2->num_rows > 0) {
                        $ajuSeriPairs = [];
                        while ($r = $q1ab2->fetch_assoc()) {
                            $aju = $koneksi->real_escape_string($r['NOMOR_AJU']);
                            $seri = (int)$r['SERI_BARANG'];
                            $ajuSeriPairs[] = "('$aju', $seri)";
                        }
                        if (!empty($ajuSeriPairs)) {
                            $chunks = array_chunk($ajuSeriPairs, 100);
                            foreach ($chunks as $chk) {
                                $inSql = implode(',', $chk);
                                $koneksi->query("
                                    UPDATE bc_1ab2 
                                    SET KODE_BARANG = '$escOld' 
                                    WHERE cmp_id = '$escP' 
                                      AND KODE_BARANG = '$escTarget' 
                                      AND (NOMOR_AJU, SERI_BARANG) IN ($inSql)
                                ");
                                $recoveredCounts['bc_1ab2'] += max(0, (int)$koneksi->affected_rows);
                            }
                        }
                    }

                    // 2. RECOVER bc_issue_dtl dari port 3306
                    $qIssue = $c3306->query("SELECT no_bukti FROM bc_issue_dtl WHERE kode_barang = '$escOld'");
                    if ($qIssue && $qIssue->num_rows > 0) {
                        $issueBukti = [];
                        while ($r = $qIssue->fetch_assoc()) {
                            $issueBukti[] = "'" . $koneksi->real_escape_string($r['no_bukti']) . "'";
                        }
                        if (!empty($issueBukti)) {
                            $inBukti = implode(',', array_unique($issueBukti));
                            $koneksi->query("
                                UPDATE bc_issue_dtl 
                                SET kode_barang = '$escOld' 
                                WHERE cmp_id = '$escP' 
                                  AND kode_barang = '$escTarget' 
                                  AND no_bukti IN ($inBukti)
                            ");
                            $recoveredCounts['bc_issue_dtl'] += max(0, (int)$koneksi->affected_rows);
                        }
                    }

                    // 3. RECOVER bc_so0 dari port 3306
                    $qSo0 = $c3306->query("SELECT tgl_so, lokasi FROM bc_so0 WHERE kode_barang = '$escOld'");
                    if ($qSo0 && $qSo0->num_rows > 0) {
                        while ($r = $qSo0->fetch_assoc()) {
                            $tgl = $koneksi->real_escape_string($r['tgl_so']);
                            $lok = $koneksi->real_escape_string($r['lokasi']);
                            $koneksi->query("
                                UPDATE bc_so0 
                                SET kode_barang = '$escOld' 
                                WHERE cmp_id = '$escP' 
                                  AND kode_barang = '$escTarget' 
                                  AND tgl_so = '$tgl' AND lokasi = '$lok'
                                LIMIT 1
                            ");
                            $recoveredCounts['bc_so0'] += max(0, (int)$koneksi->affected_rows);
                        }
                    }

                    // 4. RECOVER bc_so dari port 3306
                    $qSo = $c3306->query("SELECT tgl_so, lokasi FROM bc_so WHERE kode_barang = '$escOld'");
                    if ($qSo && $qSo->num_rows > 0) {
                        while ($r = $qSo->fetch_assoc()) {
                            $tgl = $koneksi->real_escape_string($r['tgl_so']);
                            $lok = $koneksi->real_escape_string($r['lokasi']);
                            $koneksi->query("
                                UPDATE bc_so 
                                SET kode_barang = '$escOld' 
                                WHERE cmp_id = '$escP' 
                                  AND kode_barang = '$escTarget' 
                                  AND tgl_so = '$tgl' AND lokasi = '$lok'
                                LIMIT 1
                            ");
                            $recoveredCounts['bc_so'] += max(0, (int)$koneksi->affected_rows);
                        }
                    }

                    // 5. RECOVER bc_ceisa_tracebb
                    $qTrace = $c3306->query("SELECT no_bukti FROM bc_ceisa_tracebb WHERE kode_brg = '$escOld'");
                    if ($qTrace && $qTrace->num_rows > 0) {
                        $traceBukti = [];
                        while ($r = $qTrace->fetch_assoc()) {
                            $traceBukti[] = "'" . $koneksi->real_escape_string($r['no_bukti']) . "'";
                        }
                        if (!empty($traceBukti)) {
                            $inTr = implode(',', array_unique($traceBukti));
                            $koneksi->query("
                                UPDATE bc_ceisa_tracebb 
                                SET kode_brg = '$escOld' 
                                WHERE cmp_id = '$escP' 
                                  AND kode_brg = '$escTarget' 
                                  AND no_bukti IN ($inTr)
                            ");
                            $recoveredCounts['bc_ceisa_tracebb'] += max(0, (int)$koneksi->affected_rows);
                        }
                    }

                    // 6. RESTORE bc_material ASLI DARI PORT 3306
                    $qMat = $c3306->query("SELECT * FROM bc_material WHERE KODE_BARANG = '$escOld' LIMIT 1");
                    if ($qMat && $rM = $qMat->fetch_assoc()) {
                        $ur = $koneksi->real_escape_string($rM['URAIAN'] ?? '');
                        $hs = $koneksi->real_escape_string($rM['POS_TARIF'] ?? '');
                        $sat = $koneksi->real_escape_string($rM['KODE_SATUAN'] ?? '');
                        $klas = $koneksi->real_escape_string($rM['KLAS'] ?? '');
                        $koneksi->query("
                            INSERT INTO bc_material (cmp_id, KODE_BARANG, URAIAN, POS_TARIF, KODE_SATUAN, KLAS, AKTIF, TGL_REGISTER, TGL_UPDATE)
                            VALUES ('$escP', '$escOld', '$ur', '$hs', '$sat', '$klas', 'Y', NOW(), NOW())
                            ON DUPLICATE KEY UPDATE AKTIF = 'Y', URAIAN = '$ur', KLAS = '$klas'
                        ");
                        $recoveredCounts['bc_material'] += max(0, (int)$koneksi->affected_rows);
                    }
                } else {
                    // Fallback jika MySQL 3306 tidak terhubung:
                    $koneksi->query("
                        INSERT IGNORE INTO bc_material (cmp_id, KODE_BARANG, URAIAN, POS_TARIF, KODE_SATUAN, KLAS, AKTIF, TGL_REGISTER, TGL_UPDATE)
                        SELECT '$escP', '$escOld', URAIAN, POS_TARIF, KODE_SATUAN, KLAS, 'Y', NOW(), NOW()
                        FROM bc_material WHERE KODE_BARANG = '$escTarget' AND cmp_id = '$escP' LIMIT 1
                    ");
                    $recoveredCounts['bc_material'] += max(0, (int)$koneksi->affected_rows);
                }

                // Bersihkan $old dari Old_KodeBarang di target material
                $qCur = $koneksi->query("SELECT Old_KodeBarang FROM bc_material WHERE KODE_BARANG = '$escTarget' AND cmp_id = '$escP'");
                if ($qCur && $rCur = $qCur->fetch_assoc()) {
                    $existingOld = array_map('trim', explode(',', $rCur['Old_KodeBarang'] ?? ''));
                    $newOld = array_values(array_filter($existingOld, function($c) use ($old) {
                        return !empty($c) && strcasecmp($c, $old) !== 0;
                    }));
                    $newOldStr = $koneksi->real_escape_string(implode(', ', $newOld));
                    $koneksi->query("UPDATE bc_material SET Old_KodeBarang = '$newOldStr', TGL_UPDATE = NOW() WHERE KODE_BARANG = '$escTarget' AND cmp_id = '$escP'");
                }
            }
            if ($c3306) @$c3306->close();
        }

        // Tandai status di bc_code_harmonize_log
        if ($logId > 0) {
            $koneksi->query("
                UPDATE bc_code_harmonize_log 
                SET status = 'REVERTED', reverted_at = NOW(), reverted_by = '$currentUser' 
                WHERE id = $logId
            ");
        } else {
            $escT = $koneksi->real_escape_string($targetCode);
            $koneksi->query("
                UPDATE bc_code_harmonize_log 
                SET status = 'REVERTED', reverted_at = NOW(), reverted_by = '$currentUser' 
                WHERE target_code = '$escT' AND status != 'REVERTED'
            ");
        }

        $koneksi->commit();

        echo json_encode([
            'status'  => 'OK',
            'message' => "Kode barang berhasil di-recover! Kode (" . implode(', ', $oldCodes) . ") telah dipulihkan kembali dari '$targetCode' di seluruh tabel transaksi dan master data.",
            'recovered_counts' => $recoveredCounts,
            'target_code' => $targetCode,
            'old_codes' => $oldCodes
        ]);
        exit;

    } catch (Throwable $e) {
        $koneksi->rollback();
        echo json_encode([
            'status'  => 'ERROR',
            'message' => 'Gagal me-recover kode barang: ' . $e->getMessage()
        ]);
        exit;
    }
}

// =========================================================================
// 6B. AJAX: GET ITEM MERGE INFO (Pengecekan Apakah Suatu Barang Hasil Merge)
// =========================================================================
if ($action === 'get_item_merge_info') {
    header('Content-Type: application/json; charset=utf-8');

    $code = trim($_GET['kode_barang'] ?? '');
    if (empty($code)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Kode barang kosong.']);
        exit;
    }

    $escCode = $koneksi->real_escape_string($code);

    // Cek di bc_code_harmonize_log
    $qLog = $koneksi->query("SELECT * FROM bc_code_harmonize_log WHERE target_code = '$escCode' AND status != 'REVERTED' ORDER BY id DESC");
    $logs = [];
    if ($qLog) {
        while ($r = $qLog->fetch_assoc()) {
            $logs[] = $r;
        }
    }

    // Cek di bc_material Old_KodeBarang
    $qMat = $koneksi->query("SELECT Old_KodeBarang, URAIAN, KLAS FROM bc_material WHERE KODE_BARANG = '$escCode' AND Old_KodeBarang IS NOT NULL AND Old_KodeBarang != '' LIMIT 1");
    $matOld = '';
    if ($qMat && $rM = $qMat->fetch_assoc()) {
        $matOld = trim($rM['Old_KodeBarang'] ?? '');
    }

    $hasMerge = (!empty($logs) || !empty($matOld));

    echo json_encode([
        'status'    => 'OK',
        'has_merge' => $hasMerge,
        'logs'      => $logs,
        'old_codes_str' => $matOld,
        'kode_barang' => $code
    ]);
    exit;
}


// =========================================================================
// 7. AJAX: QUICK EDIT KLASIFIKASI DARI HALAMAN HARMONISASI (KLIK KANAN)
// =========================================================================
if ($action === 'quick_edit_klas') {
    header('Content-Type: application/json; charset=utf-8');

    $rawCodes = $_POST['codes'] ?? '';
    $codes = json_decode($rawCodes, true);
    if (!is_array($codes) || empty($codes)) {
        $singleCode = trim($_POST['kode_barang'] ?? '');
        if (!empty($singleCode)) {
            $codes = [$singleCode];
        } else {
            echo json_encode(['status' => 'ERROR', 'message' => 'Daftar kode barang tidak boleh kosong.']);
            exit;
        }
    }

    $newKlas = trim($_POST['new_klas'] ?? '');
    if (empty($newKlas)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Klasifikasi baru harus dipilih.']);
        exit;
    }

    $syncTx = isset($_POST['sync_tx']) ? (int)$_POST['sync_tx'] : 1;
    $commonUraian = trim($_POST['uraian'] ?? '');
    $currentUser = $_SESSION['user_name'] ?? ($_SESSION['user'] ?? 'system');
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    $cleanCodes = array_values(array_unique(array_filter(array_map('trim', $codes))));
    $escCodes = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $cleanCodes)) . "'";

    $koneksi->begin_transaction();

    try {
        // 1. Ambil KLAS lama untuk keperluan log audit
        $oldKlasMap = [];
        $qOld = $koneksi->query("SELECT KODE_BARANG, URAIAN, KLAS, cmp_id FROM bc_material WHERE KODE_BARANG IN ($escCodes)");
        if ($qOld) {
            while ($ro = $qOld->fetch_assoc()) {
                $oldKlasMap[$ro['KODE_BARANG']] = [
                    'klas' => $ro['KLAS'] ?? '',
                    'uraian' => $ro['URAIAN'] ?? $commonUraian,
                    'cmp_id' => $ro['cmp_id'] ?? 'ALL'
                ];
            }
        }

        // 2. Update bc_material (simpan klas lama ke Old_Klas jika berbeda)
        $stmtMat = $koneksi->prepare("UPDATE bc_material SET Old_Klas = IF(KLAS != ? AND (Old_Klas IS NULL OR Old_Klas = ''), KLAS, Old_Klas), KLAS = ?, TGL_UPDATE = NOW(), USER_ID = ? WHERE KODE_BARANG = ?");
        $affectedMat = 0;
        foreach ($cleanCodes as $cd) {
            $stmtMat->bind_param("ssss", $newKlas, $newKlas, $currentUser, $cd);
            $stmtMat->execute();
            $affectedMat += $stmtMat->affected_rows;
        }
        $stmtMat->close();

        $affected1ab2 = 0;
        $affected1ab = 0;
        $affectedIssue = 0;
        $affectedDeptReq = 0;
        $affectedAppr = 0;

        // 3. Update tabel transaksi jika sync_tx diaktifkan
        if ($syncTx) {
            // bc_1ab2
            $stmt1ab2 = $koneksi->prepare("UPDATE bc_1ab2 SET KLAS = ? WHERE KODE_BARANG = ?");
            foreach ($cleanCodes as $cd) {
                $stmt1ab2->bind_param("ss", $newKlas, $cd);
                $stmt1ab2->execute();
                $affected1ab2 += $stmt1ab2->affected_rows;
            }
            $stmt1ab2->close();

            // bc_1ab
            $stmt1ab = $koneksi->prepare("UPDATE bc_1ab SET KLAS = ? WHERE KODE_BARANG = ?");
            foreach ($cleanCodes as $cd) {
                $stmt1ab->bind_param("ss", $newKlas, $cd);
                $stmt1ab->execute();
                $affected1ab += $stmt1ab->affected_rows;
            }
            $stmt1ab->close();

            // bc_issue2
            $stmtIss = $koneksi->prepare("UPDATE bc_issue2 SET klas = ? WHERE kode_barang = ?");
            foreach ($cleanCodes as $cd) {
                $stmtIss->bind_param("ss", $newKlas, $cd);
                $stmtIss->execute();
                $affectedIssue += $stmtIss->affected_rows;
            }
            $stmtIss->close();

            // bc_issue_dept_req_dtl
            $stmtReq = $koneksi->prepare("UPDATE bc_issue_dept_req_dtl SET klas = ? WHERE kode_barang = ?");
            foreach ($cleanCodes as $cd) {
                $stmtReq->bind_param("ss", $newKlas, $cd);
                $stmtReq->execute();
                $affectedDeptReq += $stmtReq->affected_rows;
            }
            $stmtReq->close();

            // bc_material_approval
            $stmtAppr = $koneksi->prepare("UPDATE bc_material_approval SET klas = ? WHERE kode_internal = ?");
            foreach ($cleanCodes as $cd) {
                $stmtAppr->bind_param("ss", $newKlas, $cd);
                $stmtAppr->execute();
                $affectedAppr += $stmtAppr->affected_rows;
            }
            $stmtAppr->close();
        }

        // 4. Catat Audit Log ke bc_klas_log
        $affectedTables = [
            'bc_material' => $affectedMat,
            'bc_1ab2' => $affected1ab2,
            'bc_1ab' => $affected1ab,
            'bc_issue2' => $affectedIssue,
            'bc_issue_dept_req_dtl' => $affectedDeptReq,
            'bc_material_approval' => $affectedAppr
        ];
        $totalAffected = array_sum($affectedTables);
        $affectedJson = json_encode($affectedTables);

        // Buat tabel jika belum ada
        $koneksi->query("CREATE TABLE IF NOT EXISTS bc_klas_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            cmp_id VARCHAR(30) DEFAULT 'ALL',
            kode_barang VARCHAR(100) NOT NULL,
            uraian VARCHAR(255) DEFAULT NULL,
            klas_lama VARCHAR(100) DEFAULT NULL,
            klas_baru VARCHAR(100) NOT NULL,
            affected_tables TEXT DEFAULT NULL,
            total_affected_rows INT DEFAULT 0,
            scope VARCHAR(50) DEFAULT 'all_plants',
            changed_by VARCHAR(50) NOT NULL,
            user_ip VARCHAR(50) DEFAULT NULL,
            created_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $stmtLog = $koneksi->prepare("
            INSERT INTO bc_klas_log 
            (cmp_id, kode_barang, uraian, klas_lama, klas_baru, affected_tables, total_affected_rows, scope, changed_by, user_ip, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'all_plants', ?, ?, NOW())
        ");

        if ($stmtLog) {
            foreach ($cleanCodes as $cd) {
                $oldInfo = $oldKlasMap[$cd] ?? [];
                $oldKlas = $oldInfo['klas'] ?? '-';
                $ur = $oldInfo['uraian'] ?? $commonUraian;
                $cmpLog = $oldInfo['cmp_id'] ?? 'ALL';
                $stmtLog->bind_param("ssssssiss", $cmpLog, $cd, $ur, $oldKlas, $newKlas, $affectedJson, $totalAffected, $currentUser, $clientIp);
                $stmtLog->execute();
            }
            $stmtLog->close();
        }

        $koneksi->commit();

        echo json_encode([
            'status'         => 'OK',
            'message'        => "Klasifikasi untuk " . count($cleanCodes) . " kode barang berhasil diubah menjadi '$newKlas'!",
            'new_klas'       => $newKlas,
            'affected_codes' => $cleanCodes,
            'affected_mat'   => $affectedMat,
            'affected_1ab2'  => $affected1ab2,
            'affected_issue' => $affectedIssue,
            'total_affected' => $totalAffected
        ]);
        exit;
    } catch (Throwable $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal mengubah klasifikasi: ' . $e->getMessage()]);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="id" data-theme="<?= $theme ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Harmonisasi & Rekomendasi Kode Barang Mirip - CEISA 4.0</title>

    <!-- Font Awesome 6 & Google Fonts -->
    <link rel="stylesheet" href="assets/fontawesome/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">

    <!-- SweetAlert2 -->
    <link rel="stylesheet" href="assets/sweetalert2.min.css">
    <script src="assets/sweetalert2.all.min.js"></script>

    <!-- SheetJS for Export -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
    <script>if (typeof XLSX === 'undefined') { document.write('<script src="/assets/xlsx.full.min.js"><\/script>'); }</script>

    <style>
        :root {
            --primary: #1890ff;
            --primary-hover: #40a9ff;
            --primary-bg: #e6f7ff;
            --primary-border: #91d5ff;
            --success: #52c41a;
            --warning: #faad14;
            --danger: #f5222d;
            --purple: #722ed1;
            
            --bg-page: #f0f2f5;
            --bg-card: #ffffff;
            --text-heading: #1f1f1f;
            --text-main: #262626;
            --text-muted: #8c8c8c;
            --border-color: #d9d9d9;
            --table-head-bg: #fafafa;
            --row-hover: #f5f5f5;
        }

        [data-theme="dark"] {
            --bg-page: #141414;
            --bg-card: #1f1f1f;
            --text-heading: #f0f0f0;
            --text-main: #d9d9d9;
            --text-muted: #737373;
            --border-color: #303030;
            --table-head-bg: #1d1d1d;
            --row-hover: #262626;
            --primary-bg: rgba(24, 144, 255, 0.15);
            --primary-border: #177ddc;
        }

        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 12px;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            font-size: 11px;
            color: var(--text-main);
            background: var(--bg-page);
            line-height: 1.4;
        }

        /* Top Header Card */
        .page-header {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 6px;
            padding: 10px 14px;
            margin-bottom: 10px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
        }
        .header-title {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .header-icon {
            width: 32px;
            height: 32px;
            background: linear-gradient(135deg, #722ed1, #9254de);
            color: #ffffff;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 15px;
            box-shadow: 0 2px 6px rgba(114, 46, 209, 0.25);
        }
        .header-text h1 {
            margin: 0;
            font-size: 13.5px;
            font-weight: 800;
            color: var(--text-heading);
            letter-spacing: -0.2px;
        }
        .header-text p {
            margin: 2px 0 0 0;
            font-size: 10px;
            color: var(--text-muted);
        }

        /* KPI Cards */
        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 8px;
            margin-bottom: 10px;
        }
        @media (max-width: 1100px) {
            .kpi-grid { grid-template-columns: repeat(3, 1fr); }
        }
        @media (max-width: 700px) {
            .kpi-grid { grid-template-columns: repeat(2, 1fr); }
        }
        .kpi-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 6px;
            padding: 9px 12px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            box-shadow: 0 1px 2px rgba(0,0,0,0.02);
            transition: transform 0.15s, border-color 0.15s;
        }
        .kpi-card:hover {
            border-color: var(--primary);
            transform: translateY(-1px);
        }
        .kpi-info .kpi-label {
            font-size: 9.5px;
            font-weight: 600;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        .kpi-info .kpi-val {
            font-size: 16px;
            font-weight: 800;
            color: var(--text-heading);
            margin-top: 2px;
            font-family: 'JetBrains Mono', monospace;
        }
        .kpi-icon {
            width: 30px;
            height: 30px;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 13px;
        }

        /* Toolbar Filter & Search */
        .toolbar-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 6px;
            padding: 8px 12px;
            margin-bottom: 10px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
        }
        .toolbar-left, .toolbar-right {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }

        /* Ant Buttons */
        .ant-btn {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 4px 10px;
            font-size: 10.5px;
            font-weight: 600;
            border-radius: 4px;
            border: 1px solid var(--border-color);
            background: var(--bg-card);
            color: var(--text-main);
            cursor: pointer;
            transition: all 0.2s;
            height: 27px;
            white-space: nowrap;
        }
        .ant-btn:hover {
            color: var(--primary);
            border-color: var(--primary);
        }
        .ant-btn-primary {
            background: var(--primary);
            border-color: var(--primary);
            color: #ffffff !important;
        }
        .ant-btn-primary:hover {
            background: var(--primary-hover);
            border-color: var(--primary-hover);
        }
        .ant-btn-purple {
            background: #722ed1;
            border-color: #722ed1;
            color: #ffffff !important;
        }
        .ant-btn-purple:hover {
            background: #9254de;
            border-color: #9254de;
        }
        .ant-btn-success {
            background: #52c41a;
            border-color: #52c41a;
            color: #ffffff !important;
        }
        .ant-btn-success:hover {
            background: #73d13d;
            border-color: #73d13d;
        }
        .ant-btn-sm {
            padding: 2px 7px;
            font-size: 9.5px;
            height: 22px;
        }

        /* Inputs & Select */
        .form-control {
            height: 27px;
            padding: 3px 8px;
            font-size: 10.5px;
            border: 1px solid var(--border-color);
            border-radius: 4px;
            background: var(--bg-card);
            color: var(--text-main);
            outline: none;
        }
        .form-control:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 2px rgba(24, 144, 255, 0.2);
        }

        /* Compact SweetAlert for Edit KLAS modal */
        .swal-modal-compact {
            padding: 14px 18px !important;
            border-radius: 8px !important;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.15) !important;
            border: 1px solid var(--border-color) !important;
            background: var(--bg-card) !important;
        }
        .swal-title-compact {
            font-size: 13.5px !important;
            font-weight: 700 !important;
            color: var(--text-heading) !important;
            padding: 0 0 10px 0 !important;
            margin: 0 0 10px 0 !important;
            border-bottom: 1px solid var(--border-color) !important;
            display: flex !important;
            align-items: center !important;
            gap: 6px !important;
            text-align: left !important;
        }
        .swal-html-compact {
            padding: 0 !important;
            margin: 0 !important;
        }
        .swal-actions-compact {
            margin: 12px 0 0 0 !important;
            padding: 0 !important;
            gap: 8px !important;
            justify-content: flex-end !important;
        }
        .swal-actions-compact button {
            margin: 0 !important;
        }

        /* Filter Tab Pills */
        .filter-pills {
            display: inline-flex;
            background: var(--bg-page);
            border: 1px solid var(--border-color);
            border-radius: 5px;
            padding: 2px;
            gap: 2px;
        }
        .pill-btn {
            border: none;
            background: transparent;
            padding: 3px 9px;
            font-size: 10px;
            font-weight: 600;
            border-radius: 4px;
            color: var(--text-muted);
            cursor: pointer;
            transition: all 0.15s;
        }
        .pill-btn.active {
            background: var(--bg-card);
            color: var(--primary);
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        }

        /* Cluster Table */
        .table-container {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 6px;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.02);
        }
        .cluster-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 10px;
        }
        .cluster-table th {
            background: var(--table-head-bg);
            color: var(--text-heading);
            font-weight: 700;
            padding: 6px 8px;
            text-align: left;
            border-bottom: 1px solid var(--border-color);
            position: sticky;
            top: 0;
            z-index: 10;
        }
        .cluster-table td {
            padding: 6px 8px;
            border-bottom: 1px solid var(--border-color);
            vertical-align: middle;
        }
        .cluster-table tr:hover td {
            background: var(--row-hover);
        }

        /* Variant Item Mini Table / Subgrid */
        .variant-box {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }
        .variant-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 4px 7px;
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 4px;
            font-size: 10px;
            gap: 8px;
            transition: all 0.15s ease;
        }
        .variant-row:hover {
            border-color: #91c5ff;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        .variant-row.variant-target {
            background: rgba(82, 196, 26, 0.06);
            border: 1px solid #b7eb8f;
        }
        [data-theme="dark"] .variant-row.variant-target {
            background: rgba(82, 196, 26, 0.12);
            border-color: #237804;
        }
        .variant-row.variant-old {
            background: var(--bg-page);
            border: 1px dashed var(--border-color);
        }
        .variant-code-wrap {
            display: flex;
            flex-direction: column;
            gap: 2px;
            min-width: 0;
        }
        .variant-code-title {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-family: 'JetBrains Mono', monospace;
            font-size: 10px;
        }
        .variant-code-title.target-code {
            font-weight: 800;
            color: #135200;
        }
        [data-theme="dark"] .variant-code-title.target-code {
            color: #73d13d;
        }
        .variant-code-title.old-code {
            font-weight: 600;
            color: var(--text-main);
        }
        .variant-badge-target {
            background: #52c41a;
            color: #ffffff;
            font-size: 8px;
            font-weight: 800;
            padding: 1px 5px;
            border-radius: 3px;
            font-family: 'Inter', sans-serif;
            letter-spacing: 0.2px;
            box-shadow: 0 1px 2px rgba(82,196,26,0.25);
        }
        .variant-badge-merge {
            background: #fff7e6;
            color: #d46b08;
            border: 1px solid #ffd591;
            font-size: 8px;
            font-weight: 700;
            padding: 1px 4px;
            border-radius: 3px;
            font-family: 'Inter', sans-serif;
        }
        [data-theme="dark"] .variant-badge-merge {
            background: #2b1d11;
            color: #d48806;
            border-color: #874d00;
        }
        .variant-subtext {
            font-size: 8.5px;
            color: var(--text-muted);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 240px;
        }
        .variant-stats {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 9px;
            color: var(--text-muted);
            flex-shrink: 0;
        }
        .stat-pill {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            padding: 1px 4px;
            border-radius: 3px;
        }
        .stat-plant {
            font-weight: 700;
            padding: 1.5px 6px;
            border-radius: 3px;
            font-size: 8.5px;
            letter-spacing: 0.2px;
        }
        .plant-frm-1 { background:#e6f4ff; color:#0958d9; border:1px solid #91c5ff; }
        .plant-frm-2 { background:#f6ffed; color:#389e0d; border:1px solid #b7eb8f; }
        .plant-frm-3 { background:#f9f0ff; color:#531dab; border:1px solid #d3adf7; }
        .plant-pdplb { background:#fff7e6; color:#d46b08; border:1px solid #ffd591; }
        .plant-multi { background:#e6fffb; color:#08979c; border:1px solid #87e8de; }
        [data-theme="dark"] .plant-frm-1 { background:#111d2c; color:#177ddc; border-color:#15395b; }
        [data-theme="dark"] .plant-frm-2 { background:#162312; color:#49aa19; border-color:#274916; }
        [data-theme="dark"] .plant-frm-3 { background:#24163a; color:#9254de; border-color:#432968; }
        [data-theme="dark"] .plant-pdplb { background:#2b1d11; color:#d48806; border-color:#5c3a1e; }
        [data-theme="dark"] .plant-multi { background:#112123; color:#13a8a8; border-color:#1d474d; }
        .stat-tx-btn {
            background: #e6f4ff;
            color: #0958d9;
            border: 1px solid #91c5ff;
            padding: 1.5px 7px;
            border-radius: 12px;
            font-size: 9.5px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            cursor: pointer;
            transition: all 0.2s ease;
            outline: none;
            line-height: 1.2;
        }
        .stat-tx-btn:hover {
            background: #1677ff;
            color: #ffffff;
            border-color: #1677ff;
            box-shadow: 0 2px 5px rgba(22, 119, 255, 0.3);
            transform: translateY(-1px);
        }
        .stat-tx-btn.zero-tx {
            background: #f5f5f5;
            color: #8c8c8c;
            border-color: #d9d9d9;
            cursor: pointer;
        }
        .stat-tx-btn.zero-tx:hover {
            background: #e8e8e8;
            color: #262626;
            border-color: #bfbfbf;
            box-shadow: none;
            transform: none;
        }
        [data-theme="dark"] .stat-tx-btn {
            background: #112a45;
            color: #69b1ff;
            border-color: #15395b;
        }
        [data-theme="dark"] .stat-tx-btn:hover {
            background: #177ddc;
            color: #ffffff;
        }
        [data-theme="dark"] .stat-tx-btn.zero-tx {
            background: #1f1f1f;
            color: #595959;
            border-color: #303030;
        }
        [data-theme="dark"] .stat-tx-btn.zero-tx:hover {
            background: #2a2a2a;
            color: #d9d9d9;
        }

        /* Modal Source Data Details */
        .source-modal-card {
            background: var(--bg-card);
            border-radius: 8px;
            width: 95%;
            max-width: 950px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.35);
            border: 1px solid var(--border-color);
            overflow: hidden;
            display: flex;
            flex-direction: column;
            animation: modalFadeIn 0.2s ease-out;
        }
        @keyframes modalFadeIn {
            from { opacity: 0; transform: translateY(-15px) scale(0.98); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }
        .source-tab-btn {
            border: none;
            background: transparent;
            padding: 8px 14px;
            font-size: 11px;
            font-weight: 600;
            color: var(--text-muted);
            border-bottom: 2px solid transparent;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.15s;
        }
        .source-tab-btn:hover {
            color: var(--primary);
        }
        .source-tab-btn.active {
            color: var(--primary);
            border-bottom-color: var(--primary);
            font-weight: 700;
        }
        .source-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 9.5px;
        }
        .source-table th {
            background: var(--table-head-bg);
            color: var(--text-heading);
            font-weight: 700;
            padding: 6px 8px;
            text-align: left;
            border-bottom: 1px solid var(--border-color);
            position: sticky;
            top: 0;
            z-index: 5;
        }
        .source-table td {
            padding: 5px 8px;
            border-bottom: 1px solid var(--border-color);
            vertical-align: middle;
        }
        .source-table tr:hover td {
            background: var(--row-hover);
        }

        /* Recommendation Column */
        .rec-select-wrap {
            display: flex;
            align-items: center;
            gap: 4px;
        }
        .rec-select {
            height: 24px;
            font-size: 9.5px;
            font-family: 'JetBrains Mono', monospace;
            font-weight: 700;
            color: #0f2b5c;
            background: #f0f7ff;
            border: 1px solid #91d5ff;
            border-radius: 4px;
            padding: 0 4px;
            max-width: 170px;
        }
        [data-theme="dark"] .rec-select {
            background: #112a45;
            color: #bae7ff;
            border-color: #177ddc;
        }

        /* Badges */
        .badge {
            display: inline-block;
            padding: 2px 6px;
            font-size: 9px;
            font-weight: 700;
            border-radius: 4px;
            white-space: nowrap;
        }
        .badge-purple { background: rgba(114, 46, 209, 0.12); color: #722ed1; border: 1px solid rgba(114, 46, 209, 0.3); }
        .badge-blue { background: rgba(24, 144, 255, 0.12); color: #1890ff; border: 1px solid rgba(24, 144, 255, 0.3); }
        .badge-green { background: rgba(82, 196, 26, 0.12); color: #52c41a; border: 1px solid rgba(82, 196, 26, 0.3); }
        .badge-orange { background: rgba(250, 173, 20, 0.15); color: #d48806; border: 1px solid rgba(250, 173, 20, 0.4); }
        .badge-winline { background: rgba(8, 151, 156, 0.12); color: #08979c; border: 1px solid rgba(8, 151, 156, 0.35); }
        .badge-winline-parent { background: rgba(19, 194, 194, 0.15); color: #006d75; border: 1px solid rgba(19, 194, 194, 0.4); font-weight: 700; }
        .badge-non-winline { background: rgba(140, 140, 140, 0.1); color: #8c8c8c; border: 1px solid rgba(140, 140, 140, 0.25); }
        [data-theme='dark'] .badge-winline { background: rgba(19, 194, 194, 0.18); color: #5cdbd3; border-color: rgba(19, 194, 194, 0.4); }
        [data-theme='dark'] .badge-winline-parent { background: rgba(19, 194, 194, 0.25); color: #87e8de; border-color: rgba(19, 194, 194, 0.5); }
        [data-theme='dark'] .badge-non-winline { background: rgba(255, 255, 255, 0.05); color: #bfbfbf; border-color: rgba(255, 255, 255, 0.15); }

        /* Modal Preview */
        .modal-mask {
            display: none;
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0, 0, 0, 0.65);
            z-index: 1000;
            align-items: center;
            justify-content: center;
            backdrop-filter: blur(2px);
        }
        .modal-card {
            background: var(--bg-card);
            border-radius: 6px;
            width: 90%;
            max-width: 620px;
            box-shadow: 0 8px 30px rgba(0,0,0,0.3);
            border: 1px solid var(--border-color);
            overflow: hidden;
            display: flex;
            flex-direction: column;
        }
        .modal-header {
            background: var(--table-head-bg);
            border-bottom: 1px solid var(--border-color);
            padding: 10px 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .modal-body {
            padding: 14px;
            max-height: 70vh;
            overflow-y: auto;
        }
        .modal-footer {
            background: var(--table-head-bg);
            border-top: 1px solid var(--border-color);
            padding: 8px 14px;
            display: flex;
            justify-content: flex-end;
            gap: 8px;
        }
        .breakdown-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 5px 8px;
            border-bottom: 1px dashed var(--border-color);
            font-size: 10.5px;
        }
        .breakdown-row:last-child { border-bottom: none; }
        .breakdown-num {
            font-family: 'JetBrains Mono', monospace;
            font-weight: 700;
            color: var(--primary);
        }

        /* Language Switcher Pill */
        .lang-switch-pill {
            display: inline-flex;
            align-items: center;
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 20px;
            padding: 2px;
            box-shadow: 0 1px 2px rgba(0,0,0,0.05);
            user-select: none;
            gap: 2px;
        }
        .lang-btn {
            border: none;
            background: transparent;
            color: var(--text-muted);
            font-size: 10px;
            font-weight: 700;
            padding: 2px 7px;
            border-radius: 14px;
            cursor: pointer;
            transition: all 0.2s ease;
            line-height: 1.2;
            display: inline-flex;
            align-items: center;
            gap: 3px;
        }
        .lang-btn:hover {
            color: var(--primary);
            background: rgba(24, 144, 255, 0.08);
        }
        .lang-btn.active {
            background: var(--primary);
            color: #ffffff !important;
            box-shadow: 0 1px 4px rgba(24, 144, 255, 0.35);
        }

        /* Context Menu Klasifikasi (Klik Kanan) */
        .pb-context-menu {
            position: absolute;
            z-index: 99999;
            background: var(--bg-card, #ffffff);
            border: 1px solid var(--border-color, #d9d9d9);
            border-radius: 4px;
            box-shadow: 0 6px 18px rgba(0,0,0,0.18);
            padding: 4px 0;
            min-width: 210px;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            font-size: 11px;
            display: none;
            user-select: none;
        }
        .pb-context-menu-header {
            padding: 5px 12px;
            font-size: 9px;
            color: var(--text-muted, #8c8c8c);
            text-transform: uppercase;
            font-weight: 700;
            background: var(--table-head-bg, #fafafa);
            border-bottom: 1px solid var(--border-color, #f0f0f0);
            margin-bottom: 2px;
            letter-spacing: 0.3px;
        }
        .pb-context-menu-item {
            padding: 7px 14px;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 9px;
            color: var(--text-main, #262626);
            transition: all 0.1s ease;
            font-size: 11px;
        }
        .pb-context-menu-item:hover {
            background: rgba(24, 144, 255, 0.12);
            color: var(--primary, #1890ff);
        }
        .pb-context-menu-item.highlight {
            background: #1890ff;
            color: #ffffff !important;
            font-weight: 600;
        }
        .pb-context-menu-item.highlight i {
            color: #ffffff !important;
        }
        .pb-context-menu-item.highlight:hover {
            background: #096dd9;
            color: #ffffff !important;
        }
        .pb-context-menu-divider {
            height: 1px;
            background: var(--border-color, #f0f0f0);
            margin: 4px 0;
        }

        .klas-col-cell {
            position: relative;
            cursor: pointer;
            transition: background 0.15s ease;
            user-select: none;
        }
        .klas-col-cell:hover {
            background: rgba(24, 144, 255, 0.08) !important;
        }
        .klas-col-cell:hover .klas-hover-hint {
            opacity: 1 !important;
        }
        .klas-hover-hint {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            font-size: 8px;
            color: var(--primary);
            font-weight: 600;
            margin-top: 2px;
            opacity: 0.65;
            transition: all 0.15s ease;
        }
    </style>
</head>
<body>

    <!-- Header -->
    <div class="page-header">
        <div class="header-title">
            <div class="header-icon">
                <i class="fa-solid fa-code-compare"></i>
            </div>
            <div class="header-text">
                <h1 id="pageTitle">Item Code Harmonization &amp; Smart Recommendation</h1>
                <p id="pageSubtitle">Identify similar item code variants, duplicate descriptions, and harmonize transactions across all tables (bc_1ab2, issue, so, tracebb)</p>
            </div>
        </div>
        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
            <!-- Language Switcher Pill (Default: English) -->
            <div class="lang-switch-pill" id="langSwitchPill" title="Switch Language / Ganti Bahasa">
                <button type="button" class="lang-btn active" id="btnLangEn" onclick="setLanguage('en')">🇬🇧 EN</button>
                <button type="button" class="lang-btn" id="btnLangId" onclick="setLanguage('id')">🇮🇩 ID</button>
            </div>

            <label style="font-weight:600; font-size:10px; color:var(--text-muted);" id="lblPlant">Plant:</label>
            <select id="filterPlant" class="form-control" onchange="loadClusters()" style="font-weight:700; min-width:130px;">
                <option value="ALL" <?= $reqCmp === 'ALL' ? 'selected' : '' ?> id="optPlantAll">🏢 ALL PLANTS (FRAMAS)</option>
                <option value="FRM-1" <?= $reqCmp === 'FRM-1' ? 'selected' : '' ?>>FRM-1 (Plant 1 MM2100)</option>
                <option value="FRM-2" <?= $reqCmp === 'FRM-2' ? 'selected' : '' ?>>FRM-2 (Plant 2 Kenari DS5)</option>
                <option value="FRM-3" <?= $reqCmp === 'FRM-3' ? 'selected' : '' ?>>FRM-3 (Plant 3 Delta Silicon 6)</option>
                <option value="PDPLB" <?= $reqCmp === 'PDPLB' ? 'selected' : '' ?>>PDPLB (PLB MM2100)</option>
            </select>
            <button class="ant-btn" id="btnReload" onclick="loadClusters()" title="Refresh cluster data"><i class="fa-solid fa-rotate"></i> Reload</button>
            <button class="ant-btn" id="btnSyncWinline" onclick="syncWinlineKatalog()" title="Sync master item codes &amp; parent relations from Winline ERP"><i class="fa-solid fa-arrows-rotate"></i> Sync Winline</button>
            <button class="ant-btn ant-btn-success" id="btnExportExcel" onclick="exportClustersToExcel()" title="Export report to Excel workbook"><i class="fa-solid fa-file-excel"></i> Export Excel</button>
            <button type="button" class="ant-btn" id="btnProcessAllHeader" style="background:#722ed1; border-color:#722ed1; color:#ffffff !important; font-weight:700;" onclick="triggerProcessAllAutomatic()" title="Automatically harmonize all similar code variant clusters">
                <i class="fa-solid fa-wand-magic-sparkles"></i> Auto Harmonize All
            </button>
            <button type="button" class="ant-btn" id="btnOpenKlasCorrector" style="background:#e11d48; border-color:#e11d48; color:#ffffff !important; font-weight:700;" onclick="openDedicatedKlasCorrector()" title="Open dedicated page for resolving multi-plant classification conflicts">
                <i class="fa-solid fa-shapes"></i> KLAS Conflict Corrector
            </button>
            <button type="button" class="ant-btn" id="btnHarmonizeLog" style="background:#0284c7; border-color:#0284c7; color:#ffffff !important; font-weight:700;" onclick="openHarmonizeLogModal()" title="View item code harmonization audit log trail">
                <i class="fa-solid fa-clock-rotate-left"></i> <span id="txtHarmonizeLog">Audit Log</span>
            </button>
        </div>
    </div>

    <!-- KPI Summary Cards -->
    <div class="kpi-grid">
        <div class="kpi-card">
            <div class="kpi-info">
                <div class="kpi-label" id="lblKpiClusters">Similar Item Clusters</div>
                <div class="kpi-val" id="kpiClusters" style="color:#722ed1;">0</div>
            </div>
            <div class="kpi-icon" style="background:rgba(114,46,209,0.12); color:#722ed1;">
                <i class="fa-solid fa-boxes-stacked"></i>
            </div>
        </div>
        <div class="kpi-card">
            <div class="kpi-info">
                <div class="kpi-label" id="lblKpiVariants">Total Code Variants</div>
                <div class="kpi-val" id="kpiVariants" style="color:#1890ff;">0</div>
            </div>
            <div class="kpi-icon" style="background:rgba(24,144,255,0.12); color:#1890ff;">
                <i class="fa-solid fa-tags"></i>
            </div>
        </div>
        <div class="kpi-card">
            <div class="kpi-info">
                <div class="kpi-label" id="lblKpiTx">Impacted Transactions</div>
                <div class="kpi-val" id="kpiTx" style="color:#faad14;">0</div>
            </div>
            <div class="kpi-icon" style="background:rgba(250,173,20,0.15); color:#faad14;">
                <i class="fa-solid fa-clock-rotate-left"></i>
            </div>
        </div>
        <div class="kpi-card">
            <div class="kpi-info">
                <div class="kpi-label" id="lblKpiSafe">Safe to Harmonize (Same Unit)</div>
                <div class="kpi-val" id="kpiSafe" style="color:#52c41a;">0</div>
            </div>
            <div class="kpi-icon" style="background:rgba(82,196,26,0.12); color:#52c41a;">
                <i class="fa-solid fa-circle-check"></i>
            </div>
        </div>
        <div class="kpi-card">
            <div class="kpi-info">
                <div class="kpi-label" id="lblKpiWinline">Verified in Winline ERP</div>
                <div class="kpi-val" id="kpiWinline" style="color:#08979c;">0</div>
            </div>
            <div class="kpi-icon" style="background:rgba(8,151,156,0.12); color:#08979c;">
                <i class="fa-solid fa-diagram-project"></i>
            </div>
        </div>
    </div>

    <!-- Toolbar Filter -->
    <div class="toolbar-card">
        <div class="toolbar-left">
            <!-- Filter Pills -->
            <div class="filter-pills">
                <button type="button" class="pill-btn active" id="pillAll" onclick="setModeFilter('ALL')"><span id="txtPillAll">All</span> (<span id="cntPillAll">0</span>)</button>
                <button type="button" class="pill-btn" id="pillSuffix" onclick="setModeFilter('SUFFIX_VARIANT')"><span id="txtPillSuffix">🎯 Suffix Variants</span> (<span id="cntPillSuffix">0</span>)</button>
                <button type="button" class="pill-btn" id="pillDesc" onclick="setModeFilter('SAME_URAIAN')"><span id="txtPillDesc">📋 Identical Descriptions</span> (<span id="cntPillDesc">0</span>)</button>
                <button type="button" class="pill-btn" id="pillMismatch" onclick="setModeFilter('MISMATCH')" style="color:#d4380d;"><span id="txtPillMismatch">⚠️ Unit Mismatch</span> (<span id="cntPillMismatch">0</span>)</button>
                <button type="button" class="pill-btn" id="pillWinline" onclick="setModeFilter('WINLINE')" style="color:#08979c;"><span id="txtPillWinline">💼 In Winline ERP</span> (<span id="cntPillWinline">0</span>)</button>
                <button type="button" class="pill-btn" id="pillNonWinline" onclick="setModeFilter('NON_WINLINE')" style="color:#8c8c8c;"><span id="txtPillNonWinline">⚪ Non-ERP</span> (<span id="cntPillNonWinline">0</span>)</button>
            </div>

            <!-- Search Input -->
            <div style="position:relative;">
                <i class="fa-solid fa-magnifying-glass" style="position:absolute; left:8px; top:8px; color:var(--text-muted); font-size:10px;"></i>
                <input type="text" id="searchInput" class="form-control" placeholder="Search Item Code / Description..." style="padding-left:24px; width:230px;" oninput="applyFilters()">
            </div>

            <!-- Klas Filter -->
            <select id="filterKlas" class="form-control" onchange="applyFilters()">
                <option value="" id="optKlasAll">-- All Classifications --</option>
                <option value="Raw Materials">Raw Materials</option>
                <option value="Finished Goods">Finished Goods</option>
                <option value="Sparepart">Sparepart</option>
                <option value="Factory Equipment">Factory Equipment</option>
                <option value="Mold">Mold</option>
            </select>
        </div>

        <div class="toolbar-right">
            <span id="selectedCountBadge" style="display:none; font-weight:700; color:#722ed1; font-size:10.5px;">
                <span id="numSelected">0</span> <span id="lblSelectedClusters">cluster(s) selected</span>
            </span>
            <button type="button" class="ant-btn ant-btn-purple" id="btnBatchHarmonize" style="display:none;" onclick="triggerBatchHarmonize()">
                <i class="fa-solid fa-bolt"></i> Harmonize Selected
            </button>
            <button type="button" class="ant-btn" id="btnProcessAllToolbar" style="background:#722ed1; border-color:#722ed1; color:#ffffff !important; font-weight:700;" onclick="triggerProcessAllAutomatic()" title="Automatically harmonize all similar code variant clusters">
                <i class="fa-solid fa-wand-magic-sparkles"></i> Auto Harmonize All
            </button>
        </div>
    </div>

    <!-- Cluster Data Table -->
    <div class="table-container">
        <table class="cluster-table" id="clusterTable">
            <thead>
                <tr>
                    <th style="width:30px; text-align:center;">
                        <input type="checkbox" id="checkAllVisible" onchange="toggleSelectAll(this.checked)">
                    </th>
                    <th style="width:35px; text-align:center;">#</th>
                    <th style="width:110px; text-align:center;" id="thType">Cluster Type</th>
                    <th style="min-width:220px;" id="thDesc">Item Description / Name</th>
                    <th style="width:115px; text-align:center;" id="thKlas">CLASS</th>
                    <th style="min-width:340px;" id="thVariants">Discovered Code Variants (Master &amp; Transactions)</th>
                    <th style="width:75px; text-align:center;" id="thUnit">UoM</th>
                    <th style="width:200px;" id="thRecCode">Target Recommendation (Master Code)</th>
                    <th style="width:130px; text-align:center;" id="thActions">Harmonization Actions</th>
                </tr>
            </thead>
            <tbody id="clusterTableBody">
                <tr>
                    <td colspan="9" style="text-align:center; padding:30px; color:var(--text-muted);">
                        <i class="fa-solid fa-spinner fa-spin" style="font-size:18px;"></i><br><br><span id="txtLoading">Analyzing similar item codes &amp; transaction records...</span>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>


    <!-- Context Menu Klasifikasi & Cluster (Klik Kanan) -->
    <div id="klasContextMenu" class="pb-context-menu">
        <div class="pb-context-menu-header" id="klasCtxHeader">KLASIFIKASI &amp; HARMONISASI</div>
        <div class="pb-context-menu-item highlight" onclick="triggerQuickEditFromContext()">
            <i class="fa-solid fa-pen-to-square" style="width:16px;"></i> <span id="lblCtxEditKlas">Edit Klasifikasi (KLAS)</span>
        </div>
        <div class="pb-context-menu-item" onclick="triggerOpenDedicatedKlasFromContext()">
            <i class="fa-solid fa-tags" style="color:#722ed1; width:16px;"></i> <span id="lblCtxDedicatedKlas">Buka di Halaman Koreksi KLAS</span>
        </div>
        <div class="pb-context-menu-divider"></div>
        <div class="pb-context-menu-item" onclick="triggerCopyCodeFromContext()">
            <i class="fa-solid fa-copy" style="color:#faad14; width:16px;"></i> <span id="lblCtxCopyInfo">Salin Kode & Uraian</span>
        </div>
        <div class="pb-context-menu-divider"></div>
        <div class="pb-context-menu-item" style="color:#0284c7;" onclick="triggerRecoverClusterFromContext()">
            <i class="fa-solid fa-rotate-left" style="color:#0284c7; width:16px;"></i> <span id="lblCtxClusterRecover">Recover / Batalkan Merge Kode Ini</span>
        </div>
    </div>

    <!-- Context Menu Audit Log (Klik Kanan pada Baris Audit Log) -->
    <div id="logContextMenu" class="pb-context-menu">
        <div class="pb-context-menu-header" id="logCtxHeader">LOG HARMONISASI</div>
        <div class="pb-context-menu-item highlight" style="color:#0284c7;" onclick="triggerRecoverFromLogContext()">
            <i class="fa-solid fa-rotate-left" style="color:#0284c7; width:16px;"></i> <span id="lblCtxLogRecover">Recover / Batalkan Harmonisasi Baris Ini</span>
        </div>
        <div class="pb-context-menu-divider"></div>
        <div class="pb-context-menu-item" onclick="triggerCopyLogInfoFromContext()">
            <i class="fa-solid fa-copy" style="color:#faad14; width:16px;"></i> <span>Salin Rincian Log</span>
        </div>
    </div>

    <!-- Modal Preview Detail -->
    <div class="modal-mask" id="previewModalMask">
        <div class="modal-card">
            <div class="modal-header">
                <div style="font-weight:700; font-size:12px; color:var(--text-heading); display:flex; align-items:center; gap:6px;">
                    <i class="fa-solid fa-magnifying-glass-chart" style="color:var(--primary);"></i>
                    <span id="previewModalTitle">Harmonization Impact Preview</span>
                </div>
                <span style="cursor:pointer; font-size:16px; color:var(--text-muted);" onclick="closePreviewModal()">&times;</span>
            </div>
            <div class="modal-body" id="previewModalBody">
                <!-- Injected via JS -->
            </div>
            <div class="modal-footer">
                <button type="button" class="ant-btn" id="btnPreviewCancel" onclick="closePreviewModal()">Close</button>
                <button type="button" class="ant-btn ant-btn-primary" id="btnConfirmExecute">
                    <i class="fa-solid fa-check"></i> <span id="btnConfirmText">Confirm &amp; Harmonize Now</span>
                </button>
            </div>
        </div>
    </div>

    <!-- Modal Detail Sumber Data Transaksi -->
    <div class="modal-mask" id="sourceDataModalMask" onclick="if(event.target === this) closeSourceModal()">
        <div class="source-modal-card">
            <div class="modal-header">
                <div>
                    <div style="font-weight:700; font-size:12.5px; color:var(--text-heading); display:flex; align-items:center; gap:6px;">
                        <i class="fa-solid fa-database" style="color:var(--primary);"></i>
                        <span id="srcModalTitlePrefix">Transaction Source Data:</span> <span id="srcModalKode" style="font-family:'JetBrains Mono',monospace; color:var(--primary); background:rgba(24,144,255,0.08); padding:1px 6px; border-radius:4px; border:1px solid rgba(24,144,255,0.25);"></span>
                    </div>
                    <div id="srcModalSub" style="font-size:9.5px; color:var(--text-muted); margin-top:3px;"></div>
                </div>
                <span style="cursor:pointer; font-size:18px; color:var(--text-muted); padding:0 4px; line-height:1;" onclick="closeSourceModal()">&times;</span>
            </div>
            
            <!-- Winline ERP Status Banner in Modal -->
            <div id="srcModalWinlineBanner" style="padding:6px 14px 0 14px;"></div>

            <!-- Summary KPI Badges inside Modal -->
            <div style="padding:8px 14px; background:var(--bg-page); border-bottom:1px solid var(--border-color); display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                <div style="font-weight:700; font-size:10px; color:var(--text-heading); margin-right:4px;" id="srcModalTabDist">
                    Table Distribution:
                </div>
                <span class="stat-pill" style="border-left:3px solid #1890ff; padding:2px 7px;">
                    <i class="fa-solid fa-table-list" style="color:#1890ff;"></i> <b>bc_1ab2:</b> <span id="srcCnt1ab2">0</span> <span class="lbl-rec-unit">records</span>
                </span>
                <span class="stat-pill" style="border-left:3px solid #52c41a; padding:2px 7px;">
                    <i class="fa-solid fa-boxes-packing" style="color:#52c41a;"></i> <b>bc_issue_dtl:</b> <span id="srcCntIssue">0</span> <span class="lbl-rec-unit">records</span>
                </span>
                <span class="stat-pill" style="border-left:3px solid #faad14; padding:2px 7px;">
                    <i class="fa-solid fa-clipboard-check" style="color:#faad14;"></i> <b>bc_so:</b> <span id="srcCntSo">0</span> <span class="lbl-rec-unit">records</span>
                </span>
                <span class="stat-pill" style="border-left:3px solid #722ed1; padding:2px 7px;">
                    <i class="fa-solid fa-route" style="color:#722ed1;"></i> <b>bc_ceisa_tracebb:</b> <span id="srcCntTrace">0</span> <span class="lbl-rec-unit">records</span>
                </span>
                <span class="stat-pill" style="margin-left:auto; background:rgba(24,144,255,0.1); border:1px solid rgba(24,144,255,0.3); color:var(--primary); font-weight:700; padding:2px 8px;" id="srcCntTotalWrap">
                    Total: <span id="srcCntTotal">0</span> <span id="lblTxUnit">Transactions</span>
                </span>
            </div>

            <!-- Tab Buttons -->
            <div style="display:flex; border-bottom:1px solid var(--border-color); background:var(--table-head-bg); padding:0 8px; gap:4px;">
                <button type="button" class="source-tab-btn active" id="tabBtn1ab2" onclick="switchSourceTab('1ab2')">
                    <i class="fa-solid fa-table-list" style="color:#1890ff;"></i> <span id="tabBtn1ab2Text">bc_1ab2 (IT Inventory)</span> <span class="badge badge-blue" id="tabBadge1ab2">0</span>
                </button>
                <button type="button" class="source-tab-btn" id="tabBtnIssue" onclick="switchSourceTab('issue')">
                    <i class="fa-solid fa-boxes-packing" style="color:#52c41a;"></i> <span id="tabBtnIssueText">bc_issue_dtl (Production)</span> <span class="badge badge-green" id="tabBadgeIssue">0</span>
                </button>
                <button type="button" class="source-tab-btn" id="tabBtnSo" onclick="switchSourceTab('so')">
                    <i class="fa-solid fa-clipboard-check" style="color:#faad14;"></i> <span id="tabBtnSoText">bc_so (Stock Opname)</span> <span class="badge badge-orange" id="tabBadgeSo">0</span>
                </button>
                <button type="button" class="source-tab-btn" id="tabBtnTrace" onclick="switchSourceTab('trace')">
                    <i class="fa-solid fa-route" style="color:#722ed1;"></i> <span id="tabBtnTraceText">bc_ceisa_tracebb (Traceability)</span> <span class="badge badge-purple" id="tabBadgeTrace">0</span>
                </button>
            </div>

            <!-- Modal Body Content for Tabs -->
            <div class="modal-body" style="padding:10px 14px; max-height:55vh; overflow-y:auto;">
                <div id="srcTabContent1ab2" class="source-tab-content">
                    <div style="text-align:center; padding:25px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> <span id="txtLoading1ab2">Loading transaction records for bc_1ab2...</span></div>
                </div>
                <div id="srcTabContentIssue" class="source-tab-content" style="display:none;"></div>
                <div id="srcTabContentSo" class="source-tab-content" style="display:none;"></div>
                <div id="srcTabContentTrace" class="source-tab-content" style="display:none;"></div>
            </div>

            <div class="modal-footer" style="display:flex; justify-content:space-between; align-items:center;">
                <div style="font-size:9.5px; color:var(--text-muted);" id="srcModalFooterNote">
                    <i class="fa-solid fa-shield-halved" style="color:#52c41a;"></i> Displaying live database transaction records. Capped at 50 most recent records per table.
                </div>
                <button type="button" class="ant-btn ant-btn-primary" id="srcModalCloseBtn" onclick="closeSourceModal()">Close</button>
            </div>
        </div>
    </div>

    <!-- Modal Audit Log Harmonisasi Kode -->
    <div class="modal-mask" id="harmonizeLogModalMask" onclick="if(event.target === this) closeHarmonizeLogModal()">
        <div class="source-modal-card" style="max-width:1150px; width:96%;">
            <div class="modal-header">
                <div>
                    <div style="font-weight:700; font-size:13px; color:var(--text-heading); display:flex; align-items:center; gap:8px;">
                        <i class="fa-solid fa-clock-rotate-left" style="color:#0284c7;"></i>
                        <span id="logModalTitle">Audit Trail: Riwayat Harmonisasi Kode Barang</span>
                    </div>
                    <div id="logModalSub" style="font-size:10px; color:var(--text-muted); margin-top:2px;">
                        Rekam jejak seluruh peleburan kode barang varian yang telah dieksekusi lintas plant dan tabel
                    </div>
                </div>
                <span style="cursor:pointer; font-size:18px; color:var(--text-muted); padding:0 4px; line-height:1;" onclick="closeHarmonizeLogModal()">&times;</span>
            </div>

            <!-- Toolbar in Modal -->
            <div style="padding:8px 14px; background:var(--bg-page); border-bottom:1px solid var(--border-color); display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                <div style="position:relative; flex:1; min-width:220px;">
                    <i class="fa-solid fa-search" style="position:absolute; left:9px; top:8px; font-size:10px; color:var(--text-muted);"></i>
                    <input type="text" id="logSearchInput" class="form-control" placeholder="Cari Kode Target / Kode Lama / Uraian / User..." style="padding-left:26px; height:28px; font-size:10.5px;" onkeyup="if(event.key === 'Enter') loadHarmonizeLog()">
                </div>
                <button type="button" class="ant-btn" onclick="loadHarmonizeLog()" style="height:28px; padding:0 10px; font-size:10.5px;">
                    <i class="fa-solid fa-rotate"></i> Reload
                </button>
                <button type="button" class="ant-btn ant-btn-success" onclick="exportHarmonizeLogToExcel()" style="height:28px; padding:0 10px; font-size:10.5px;">
                    <i class="fa-solid fa-file-excel"></i> Export Excel
                </button>
                <span class="stat-pill" style="margin-left:auto; background:rgba(2,132,199,0.1); border:1px solid rgba(2,132,199,0.3); color:#0284c7; font-weight:700; padding:3px 10px;">
                    Total Log: <span id="logModalTotalCount">0</span> records
                </span>
            </div>

            <!-- Body Table -->
            <div class="modal-body" style="padding:0; max-height:60vh; overflow-y:auto;">
                <table class="source-table" id="harmonizeLogTable">
                    <thead>
                        <tr>
                            <th style="width:35px; text-align:center;">#</th>
                            <th style="width:125px;">Waktu Eksekusi</th>
                            <th style="width:65px; text-align:center;">Plant</th>
                            <th style="width:130px;">Kode Standar (Target)</th>
                            <th style="min-width:150px;">Kode Lama (Dilebur)</th>
                            <th style="min-width:180px;">Uraian Barang</th>
                            <th style="min-width:190px;">Rincian Tabel Terdampak</th>
                            <th style="width:80px; text-align:right;">Total Baris</th>
                            <th style="width:105px;">User &amp; IP</th>
                            <th style="width:100px; text-align:center;">Status / Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="harmonizeLogTableBody">
                        <tr>
                            <td colspan="10" style="text-align:center; padding:30px; color:var(--text-muted);">
                                <i class="fa-solid fa-spinner fa-spin"></i> Memuat data log...
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="modal-footer" style="display:flex; justify-content:space-between; align-items:center;">
                <div style="font-size:9.5px; color:var(--text-muted);">
                    <i class="fa-solid fa-shield-halved" style="color:#0284c7;"></i> Data riwayat audit tersimpan permanen di database <code>framasbc.bc_code_harmonize_log</code>.
                </div>
                <button type="button" class="ant-btn ant-btn-primary" onclick="closeHarmonizeLogModal()">Tutup</button>
            </div>
        </div>
    </div>

    <script>
        // =========================================================================
        // NATIVE BILINGUAL ENGINE: ENGLISH (DEFAULT) & INDONESIAN
        // =========================================================================
        const SIMILARITY_I18N = {
            en: {
                page_title: "Item Code Harmonization & Smart Recommendation",
                page_subtitle: "Identify similar item code variants, duplicate descriptions, and harmonize transactions across all tables (bc_1ab2, issue, so, tracebb)",
                plant_label: "Plant:",
                plant_all: "🏢 ALL PLANTS (FRAMAS)",
                btn_reload: "Reload",
                btn_reload_title: "Refresh cluster data",
                btn_sync_winline: "Sync Winline",
                btn_sync_winline_title: "Sync master item codes & parent relations from Winline ERP (cwldata..t024)",
                btn_export_excel: "Export Excel",
                btn_export_excel_title: "Export report to Excel workbook",
                btn_process_all: "Auto Harmonize All",
                btn_process_all_title: "Automatically harmonize all similar code variant clusters",
                btn_klas_corrector: "KLAS Conflict Corrector",
                btn_klas_corrector_title: "Open dedicated page for resolving multi-plant classification conflicts",

                kpi_clusters: "Similar Item Clusters",
                kpi_variants: "Total Code Variants",
                kpi_transactions: "Impacted Transactions",
                kpi_safe: "Safe to Harmonize (Same Unit)",
                kpi_winline: "Verified in Winline ERP",

                pill_all: "All",
                pill_suffix: "🎯 Suffix Variants",
                pill_desc: "📋 Identical Descriptions",
                pill_mismatch: "⚠️ Unit Mismatch",
                pill_winline: "💼 In Winline ERP",
                pill_non_winline: "⚪ Non-ERP",
                search_placeholder: "Search Item Code / Description...",
                filter_all_klas: "-- All Classifications --",
                selected_clusters: "cluster(s) selected",
                btn_batch_harmonize: "Harmonize Selected",

                th_no: "#",
                th_type: "Cluster Type",
                th_desc: "Item Description / Name",
                th_klas: "CLASS",
                th_variants: "Discovered Code Variants (Master & Transactions)",
                th_unit: "UoM",
                th_rec_code: "Target Recommendation (Master Code)",
                th_actions: "Harmonization Actions",

                badge_suffix: "Suffix Variant",
                badge_same_desc: "Identical Description",
                badge_rec_main: "RECOMMENDED",
                badge_rec_main_title: "Primary Recommended Master Code",
                badge_to_merge: "TO BE MERGED",
                badge_to_merge_title: "Variant code to be merged into master code",
                badge_prev_merged: "Prev: ",
                badge_prev_title: "Previously merged from: ",
                badge_winline: "Winline",
                badge_winline_title: "Registered in official Winline ERP catalog",
                badge_winline_parent: "Parent: ",
                badge_winline_parent_title: "Official base / parent item in Winline ERP (c011)",
                badge_non_winline: "Non-ERP",
                badge_non_winline_title: "Not found in Winline ERP catalog (only in customs records)",
                badge_erp_desc: "ERP: ",
                badge_erp_desc_title: "Official Winline description: ",
                btn_tx_title: "Click to inspect live transaction details and database source",
                tx_label: "Transactions",
                zero_tx_label: "0 Transactions",
                system_rec: "System Recommendation",
                rec_opt_base_new: "⭐ {code} (New Base Code)",
                rec_opt_winline_parent: " [⭐ Winline Parent]",
                rec_opt_winline: " [Winline]",
                btn_preview: "Preview",
                btn_preview_title: "Inspect transaction records that will be updated",
                btn_update: "Harmonize",
                btn_update_title: "Execute harmonization for this cluster",
                table_loading: "Analyzing similar item codes & transaction records...",
                table_empty: "No similar item code clusters matching current filter.",

                preview_modal_title: "Harmonization Impact Preview",
                preview_target_code: "Target Master Code:",
                preview_codes_to_merge: "Codes to be merged into master:",
                preview_table_breakdown_title: "Impacted Database Transaction Tables Breakdown:",
                preview_rec_count: "records",
                preview_items_cleaned: "items consolidated",
                preview_note_1ab2: "(IT Inventory In / Out / Transfers)",
                preview_note_issue: "(Production Material Issues)",
                preview_note_so: "(Stock Opname & Initial Balance)",
                preview_note_trace: "(CEISA Raw Material Traceability)",
                preview_note_revisi: "(Transaction Revision History Log)",
                preview_note_material: "(Old Material Master Cleanup)",
                preview_atomic_note: "All updates execute inside an atomic database transaction. If any error occurs, all changes roll back automatically without corrupting data.",
                btn_confirm_execute: "Confirm & Harmonize Now",
                btn_close: "Close",
                preview_loading: "Calculating impacted transaction records...",

                modal_source_title: "Transaction Source Data:",
                modal_desc_label: "Description:",
                modal_plant_label: "Plant:",
                modal_win_verified: "Verified in Winline ERP Catalog",
                modal_win_desc: "ERP Description:",
                modal_win_parent: "Parent Item Code:",
                modal_win_not_found: "This item code is not registered in Winline ERP catalog (only exists in local customs transactions).",
                modal_table_distribution: "Table Distribution:",
                modal_total_tx: "Total: {count} Transactions",
                tab_1ab2: "bc_1ab2 (IT Inventory)",
                tab_issue: "bc_issue_dtl (Production)",
                tab_so: "bc_so (Stock Opname)",
                tab_trace: "bc_ceisa_tracebb (Traceability)",
                modal_tx_loading: "Loading live transaction records...",
                modal_footer_note: "Displaying live database transaction records. Capped at 50 most recent records per table.",
                empty_1ab2: "No transaction records found in <b>bc_1ab2</b> (IT Inventory In / Out).",
                empty_issue: "No production issue records found in <b>bc_issue_dtl</b>.",
                empty_so: "No stock opname records found in <b>bc_so</b>.",
                empty_trace: "No traceability records found in <b>bc_ceisa_tracebb</b>.",

                col_plant: "Plant",
                col_doc_type: "Doc Type",
                col_doc_no: "Doc No. & Date",
                col_proof_no: "Proof No. & Date",
                col_type: "Type",
                col_qty: "Qty",
                col_unit: "UoM",
                col_desc: "Description",
                col_header_id: "Header Tx ID",
                col_wo_no: "Work Order (WO)",
                col_source: "Source",
                col_so_period: "Period / Date",
                col_book_balance: "Book Balance",
                col_physical_balance: "Physical Balance",
                col_diff: "Difference",
                col_remarks: "Remarks",
                col_aju_no: "CEISA AJU No.",
                col_bc_type: "BC Doc",
                col_reg_no: "Reg No.",
                col_reg_date: "Reg Date",
                col_qty_used: "Qty Used",

                swal_sync_title: "Synchronize Winline ERP Catalog?",
                swal_sync_text: "The system will query Microsoft SQL Server Winline ERP (192.168.170.254) to update master codes, parent items (c011), and official descriptions.",
                swal_sync_confirm: "Yes, Sync Now",
                swal_sync_cancel: "Cancel",
                swal_sync_progress_title: "Synchronizing...",
                swal_sync_progress_text: "Checking Winline ERP catalog cwldata..t024...",
                swal_sync_success_title: "Synchronization Successful!",
                swal_sync_error_title: "Synchronization Failed",

                swal_single_confirm_title: "Confirm Harmonization",
                swal_single_confirm_html: "Are you sure you want to harmonize <b>{count} variant code(s)</b> into the master code <b><span style=\"font-family:monospace; color:#1890ff;\">{target}</span></b>?<br><br><small style=\"color:#8c8c8c;\">Will update records in bc_1ab2, issue, so, tracebb, and related tables.</small>",
                swal_single_confirm_btn: "Yes, Harmonize",
                swal_single_cancel_btn: "Cancel",
                swal_single_progress: "Harmonizing transactions into code <b>{target}</b>...",
                swal_single_success_title: "Harmonization Successful!",
                swal_single_failed_title: "Harmonization Failed",

                swal_batch_confirm_title: "Execute Bulk Harmonization?",
                swal_batch_confirm_html: "You are about to harmonize <b>{count} item code clusters</b> in bulk across database transactions.{warning}",
                swal_batch_warning_mismatch: "<br><br><span style=\"color:#d4380d; font-weight:700;\"><i class=\"fa-solid fa-triangle-exclamation\"></i> Notice: Some clusters have unit mismatches! Ensure they are verified before execution.</span>",
                swal_batch_confirm_btn: "Yes, Run Bulk Harmonization",
                swal_batch_cancel_btn: "Cancel",
                swal_batch_progress_title: "Processing Bulk Harmonization...",
                swal_batch_progress_text: "Please wait, updating all impacted transaction tables...",
                swal_batch_success_title: "Bulk Harmonization Completed!",

                swal_auto_all_title: "⚡ Auto Harmonize All",
                swal_auto_all_desc: "The system will automatically consolidate legacy variant codes into their <b>Master Recommended Code</b> across all transaction tables (<code>bc_1ab2, bc_issue_dtl, bc_so, bc_ceisa_tracebb</code>, etc.).",
                swal_auto_all_note_history: "Legacy codes will be automatically archived into column <code>Old_KodeBarang</code> in table <code>bc_material</code> before merging.",
                swal_auto_all_scope_title: "Select Processing Scope:",
                swal_auto_all_scope_safe: "Only Clusters with Matching Units (Recommended / Safe)",
                swal_auto_all_scope_safe_sub: "Total: <b>{clusters} clusters</b> &bull; Impacted transactions: <b>{tx} records</b>",
                swal_auto_all_scope_all: "All Displayed Clusters ({clusters} clusters)",
                swal_auto_all_scope_all_sub: "Includes unit mismatches &bull; Impacted transactions: <b>{tx} records</b>",
                swal_auto_all_btn_exec: "Yes, Execute Automatically Now",
                swal_auto_all_cancel_btn: "Cancel",
                swal_auto_all_progress_title: "Processing Automatic Harmonization...",
                swal_auto_all_progress_text: "Processing <b>{total} clusters</b> &amp; archiving to <code>Old_KodeBarang</code>...",
                swal_auto_all_success_title: "Automatic Harmonization Completed!",
                swal_auto_all_success_text: "Successfully harmonized <b>{clusters} item code clusters</b> into Master Codes.<br>&bull; <b>{tx} transaction records</b> updated.<br>&bull; All variant codes preserved in <code>Old_KodeBarang</code>.",
                swal_auto_all_partial_title: "Harmonization Partially Completed",

                excel_sheet_name: "Item Code Harmonization",
                excel_filename: "Item_Code_Harmonization_Report_{plant}_{date}.xlsx",
                excel_col_cluster_no: "Cluster No",
                excel_col_cluster_type: "Cluster Type",
                excel_col_item_desc: "Item Description",
                excel_col_actual_code: "Actual Item Code",
                excel_col_rec_code: "RECOMMENDED MASTER CODE",
                excel_col_status: "Status",
                excel_col_uom: "UoM",
                excel_col_unit_val: "Unit Validation",
                excel_col_in_winline: "In Winline ERP",
                excel_col_winline_parent: "Winline Parent Code",
                excel_col_winline_desc: "Winline Description",
                excel_col_klas: "Classification",
                excel_col_old_history: "Old_KodeBarang History",
                excel_col_plant: "Plant",
                excel_col_tx_1ab2: "Tx bc_1ab2",
                excel_col_tx_issue: "Tx Issue",
                excel_col_tx_so: "Tx SO",
                excel_col_tx_trace: "Tx Trace",
                excel_col_total_tx: "Total Transactions",
                status_master: "MASTER CODE",
                status_to_merge: "VARIANT TO BE MERGED",
                unit_match: "SAME UNIT",
                unit_mismatch: "DIFFERENT UNITS",
                yes: "YES",
                no: "NO",
                klas_click_hint: "Right-click or click to edit Classification (KLAS)",
                modal_edit_klas_title: "Edit Material Classification (KLAS)",
                lbl_affected_codes: "Affected Variant Codes in Group:",
                lbl_current_klas: "Current Classification:",
                lbl_new_klas: "Select New Valid Classification:",
                lbl_sync_tx: "Synchronize to all transaction tables (bc_1ab2, bc_1ab, issue, approval)",
                desc_sync_tx: "Recommended: Keeps IT Inventory, movement, and CEISA reports fully aligned.",
                link_open_dedicated_klas: "Open in Dedicated KLAS Corrector Module",
                btn_save_klas: "Save Classification",
                btn_cancel: "Cancel",
                loading_saving_klas: "Saving Classification...",
                loading_saving_klas_desc: "Updating master records, transactions, and writing audit log...",
                swal_klas_saved: "Classification Updated Successfully!",
                ctx_edit_klas: "Edit Classification (KLAS)",
                ctx_open_klas_page: "Open in Dedicated KLAS Corrector",
                ctx_copy_info: "Copy Code & Description",
                copied_clipboard: "Item {code} copied to clipboard!",
                btn_harmonize_log: "Audit Log",
                btn_harmonize_log_title: "View item code harmonization audit log trail",
                modal_harmonize_log_title: "Audit Trail: Item Code Harmonization Log",
                harmonize_log_subtitle: "Historical record of all item code consolidation executed across plants and tables",
                col_log_time: "Timestamp",
                col_log_plant: "Plant",
                col_log_target: "Standard Target Code",
                col_log_old_codes: "Merged Legacy Codes",
                col_log_uraian: "Description",
                col_log_affected: "Affected Tables & Records",
                col_log_total_rows: "Total Rows",
                col_log_user: "User & IP",
                log_empty: "No harmonization audit logs found.",
                log_loading: "Loading harmonization audit log...",
                btn_export_log_excel: "Export Log to Excel"
            },
            id: {
                page_title: "Harmonisasi & Rekomendasi Kode Barang Mirip",
                page_subtitle: "Identifikasi varian kode barang mirip, duplikasi uraian, dan penyelarasan otomatis ke seluruh tabel transaksi (bc_1ab2, issue, so, tracebb)",
                plant_label: "Plant:",
                plant_all: "🏢 SEMUA PLANT (FRAMAS)",
                btn_reload: "Muat Ulang",
                btn_reload_title: "Segarkan data",
                btn_sync_winline: "Sync Winline",
                btn_sync_winline_title: "Tarik pembaruan katalog kode barang resmi dari Winline ERP",
                btn_export_excel: "Ekspor Excel",
                btn_export_excel_title: "Ekspor laporan ke file Excel",
                btn_process_all: "Proses All Otomatis",
                btn_process_all_title: "Harmonisasi seluruh kelompok varian kode secara otomatis",
                btn_klas_corrector: "Koreksi Konflik KLAS",
                btn_klas_corrector_title: "Buka halaman khusus untuk memperbaiki konflik klasifikasi antar plant",

                kpi_clusters: "Kelompok Barang Mirip",
                kpi_variants: "Total Varian Kode",
                kpi_transactions: "Transaksi Terdampak",
                kpi_safe: "Aman Diharmonisasi (Satuan Sama)",
                kpi_winline: "Ada di Winline ERP",

                pill_all: "Semua",
                pill_suffix: "🎯 Varian Suffix",
                pill_desc: "📋 Uraian Sama",
                pill_mismatch: "⚠️ Cek Satuan",
                pill_winline: "💼 Ada di Winline",
                pill_non_winline: "⚪ Non-ERP",
                search_placeholder: "Cari Kode Barang / Uraian...",
                filter_all_klas: "-- Semua Klasifikasi --",
                selected_clusters: "kelompok dipilih",
                btn_batch_harmonize: "Harmonisasi Massal Terpilih",

                th_no: "#",
                th_type: "Tipe Mirip",
                th_desc: "Uraian / Nama Barang",
                th_klas: "KLAS",
                th_variants: "Daftar Varian Kode Ditemukan (Master & Transaksi)",
                th_unit: "Satuan",
                th_rec_code: "Kolom Rekomendasi (Kode Utama)",
                th_actions: "Aksi Penyelarasan",

                badge_suffix: "Varian Suffix Kode",
                badge_same_desc: "Uraian Sama Persis",
                badge_rec_main: "REKOMENDASI",
                badge_rec_main_title: "Kode Rekomendasi Utama",
                badge_to_merge: "AKAN DILEBUR",
                badge_to_merge_title: "Variasi Kode yang akan dilebur ke kode utama",
                badge_prev_merged: "Eks: ",
                badge_prev_title: "Pernah dilebur dari: ",
                badge_winline: "Winline",
                badge_winline_title: "Terdaftar di katalog resmi Winline ERP",
                badge_winline_parent: "Induk: ",
                badge_winline_parent_title: "Barang induk / base item resmi di Winline ERP (c011)",
                badge_non_winline: "Non-ERP",
                badge_non_winline_title: "Tidak ditemukan di katalog Winline ERP (hanya ada di Bea Cukai)",
                badge_erp_desc: "ERP: ",
                badge_erp_desc_title: "Deskripsi resmi Winline: ",
                btn_tx_title: "Klik untuk menampilkan rincian dan sumber data transaksi",
                tx_label: "Transaksi",
                zero_tx_label: "0 Transaksi",
                system_rec: "Rekomendasi Sistem",
                rec_opt_base_new: "⭐ {code} (Base Baru)",
                rec_opt_winline_parent: " [⭐ Winline Induk]",
                rec_opt_winline: " [Winline]",
                btn_preview: "Preview",
                btn_preview_title: "Lihat rincian baris data yang akan diupdate",
                btn_update: "Update",
                btn_update_title: "Eksekusi penyelarasan kode untuk kelompok ini",
                table_loading: "Sedang menganalisis kode barang mirip & transaksi...",
                table_empty: "Tidak ada kelompok kode barang mirip yang sesuai filter.",

                preview_modal_title: "Preview Dampak Harmonisasi Kode",
                preview_target_code: "Target Kode Standar:",
                preview_codes_to_merge: "Kode yang akan dilebur:",
                preview_table_breakdown_title: "Rincian Tabel Transaksi yang Akan Diperbarui:",
                preview_rec_count: "baris",
                preview_items_cleaned: "item dibersihkan",
                preview_note_1ab2: "(IT Inventory Masuk / Keluar / Mutasi)",
                preview_note_issue: "(Mutasi Produksi PowerBuilder)",
                preview_note_so: "(Stok Opname & Saldo Awal)",
                preview_note_trace: "(Traceability Bahan Baku CEISA)",
                preview_note_revisi: "(Log Riwayat Revisi Transaksi)",
                preview_note_material: "(Pembersihan Master Barang Lama)",
                preview_atomic_note: "Seluruh proses dijalankan dalam transaksi basis data atomik. Jika terjadi gangguan, pembaruan otomatis dibatalkan tanpa merusak data.",
                btn_confirm_execute: "Konfirmasi & Eksekusi Sekarang",
                btn_close: "Tutup",
                preview_loading: "Menghitung rincian transaksi terdampak...",

                modal_source_title: "Sumber Data Transaksi:",
                modal_desc_label: "Uraian:",
                modal_plant_label: "Plant:",
                modal_win_verified: "Terdaftar di Katalog Winline ERP",
                modal_win_desc: "Deskripsi ERP:",
                modal_win_parent: "Kode Induk:",
                modal_win_not_found: "Kode barang ini belum / tidak terdaftar di katalog Winline ERP (hanya ditemukan di transaksi lokal Bea Cukai).",
                modal_table_distribution: "Distribusi Tabel:",
                modal_total_tx: "Total: {count} Transaksi",
                tab_1ab2: "bc_1ab2 (IT Inventory)",
                tab_issue: "bc_issue_dtl (Produksi)",
                tab_so: "bc_so (Stock Opname)",
                tab_trace: "bc_ceisa_tracebb (Traceability)",
                modal_tx_loading: "Memuat riwayat transaksi aktual...",
                modal_footer_note: "Menampilkan riwayat transaksi aktual dari database. Maksimal 50 transaksi terakhir per tabel.",
                empty_1ab2: "Tidak ada riwayat transaksi pada tabel <b>bc_1ab2</b> (IT Inventory Masuk/Keluar).",
                empty_issue: "Tidak ada riwayat transaksi produksi pada tabel <b>bc_issue_dtl</b>.",
                empty_so: "Tidak ada riwayat stok opname pada tabel <b>bc_so</b>.",
                empty_trace: "Tidak ada riwayat penelusuran bahan baku pada tabel <b>bc_ceisa_tracebb</b>.",

                col_plant: "Plant",
                col_doc_type: "Jenis Dokumen",
                col_doc_no: "No & Tgl Dokumen",
                col_proof_no: "No & Tgl Bukti",
                col_type: "Tipe",
                col_qty: "Jumlah (Qty)",
                col_unit: "Satuan",
                col_desc: "Uraian Barang",
                col_header_id: "ID Transaksi Header",
                col_wo_no: "Work Order (WO)",
                col_source: "Sumber",
                col_so_period: "Periode / Tgl SO",
                col_book_balance: "Saldo Buku",
                col_physical_balance: "Saldo Fisik",
                col_diff: "Selisih",
                col_remarks: "Keterangan",
                col_aju_no: "Nomor Aju Dokumen",
                col_bc_type: "Dok BC",
                col_reg_no: "No Daftar",
                col_reg_date: "Tgl Daftar",
                col_qty_used: "Qty Digunakan",

                swal_sync_title: "Sinkronisasi Katalog Winline ERP?",
                swal_sync_text: "Sistem akan menghubungkan ke Microsoft SQL Server Winline ERP (192.168.170.254) untuk memperbarui referensi kode barang, kode induk (c011), dan uraian resmi ERP.",
                swal_sync_confirm: "Ya, Sinkronkan Sekarang",
                swal_sync_cancel: "Batal",
                swal_sync_progress_title: "Sedang Sinkronisasi...",
                swal_sync_progress_text: "Memeriksa katalog Winline ERP cwldata..t024...",
                swal_sync_success_title: "Sinkronisasi Berhasil!",
                swal_sync_error_title: "Gagal Sinkronisasi",

                swal_single_confirm_title: "Konfirmasi Penyelarasan",
                swal_single_confirm_html: "Apakah Anda yakin ingin menyelaraskan <b>{count} varian kode</b> ke kode standar <b><span style=\"font-family:monospace; color:#1890ff;\">{target}</span></b>?<br><br><small style=\"color:#8c8c8c;\">Akan memperbarui data di bc_1ab2, issue, so, tracebb, dan tabel terkait.</small>",
                swal_single_confirm_btn: "Ya, Eksekusi",
                swal_single_cancel_btn: "Batal",
                swal_single_progress: "Menyelaraskan data transaksi ke kode <b>{target}</b>...",
                swal_single_success_title: "Harmonisasi Berhasil!",
                swal_single_failed_title: "Gagal",

                swal_batch_confirm_title: "Eksekusi Harmonisasi Massal?",
                swal_batch_confirm_html: "Anda akan mengeksekusi penyelarasan <b>{count} kelompok kode barang</b> secara massal ke database.{warning}",
                swal_batch_warning_mismatch: "<br><br><span style=\"color:#d4380d; font-weight:700;\"><i class=\"fa-solid fa-triangle-exclamation\"></i> Perhatian: Beberapa kelompok memiliki perbedaan satuan! Pastikan sudah diverifikasi sebelum eksekusi.</span>",
                swal_batch_confirm_btn: "Ya, Jalankan Massal",
                swal_batch_cancel_btn: "Batal",
                swal_batch_progress_title: "Memproses Harmonisasi Massal...",
                swal_batch_progress_text: "Mohon tunggu, sedang memperbarui seluruh transaksi...",
                swal_batch_success_title: "Penyelarasan Massal Selesai!",

                swal_auto_all_title: "⚡ Proses All Otomatis",
                swal_auto_all_desc: "Sistem akan melebur seluruh variasi kode barang lama ke <b>Kode Rekomendasi Utama</b> pada seluruh tabel transaksi (<code>bc_1ab2, bc_issue_dtl, bc_so, bc_ceisa_tracebb</code>, dll).",
                swal_auto_all_note_history: "Kode lama akan otomatis dicatat &amp; disimpan ke kolom <code>Old_KodeBarang</code> di tabel <code>bc_material</code> sebelum dilebur.",
                swal_auto_all_scope_title: "Pilih Cakupan Pemrosesan:",
                swal_auto_all_scope_safe: "Hanya yang Satuan Sama (Direkomendasikan / Aman)",
                swal_auto_all_scope_safe_sub: "Total: <b>{clusters} kelompok</b> &bull; Transaksi terdampak: <b>{tx} baris</b>",
                swal_auto_all_scope_all: "Semua Kelompok Tampil ({clusters} kelompok)",
                swal_auto_all_scope_all_sub: "Termasuk satuan beda &bull; Transaksi terdampak: <b>{tx} baris</b>",
                swal_auto_all_btn_exec: "Ya, Eksekusi Otomatis Sekarang",
                swal_auto_all_cancel_btn: "Batal",
                swal_auto_all_progress_title: "Sedang Memproses Penyelarasan Otomatis...",
                swal_auto_all_progress_text: "Memproses <b>{total} kelompok</b> &amp; mencatat ke <code>Old_KodeBarang</code>...",
                swal_auto_all_success_title: "Harmonisasi Otomatis Sukses!",
                swal_auto_all_success_text: "Berhasil menyelaraskan <b>{clusters} kelompok kode barang</b> ke Kode Utama.<br>&bull; <b>{tx} baris transaksi</b> berhasil diperbarui.<br>&bull; Seluruh variasi kode lama tersimpan rapi di kolom <code>Old_KodeBarang</code>.",
                swal_auto_all_partial_title: "Penyelarasan Selesai Sebagian",

                excel_sheet_name: "Harmonisasi Kode Mirip",
                excel_filename: "Laporan_Harmonisasi_Kode_Barang_Mirip_{plant}_{date}.xlsx",
                excel_col_cluster_no: "No Cluster",
                excel_col_cluster_type: "Tipe Mirip",
                excel_col_item_desc: "Uraian Barang",
                excel_col_actual_code: "Kode Barang Aktual",
                excel_col_rec_code: "KODE REKOMENDASI",
                excel_col_status: "Status",
                excel_col_uom: "Satuan",
                excel_col_unit_val: "Validasi Satuan",
                excel_col_in_winline: "Ada di Winline ERP",
                excel_col_winline_parent: "Kode Induk Winline",
                excel_col_winline_desc: "Deskripsi Winline",
                excel_col_klas: "Klasifikasi",
                excel_col_old_history: "Riwayat Old_KodeBarang",
                excel_col_plant: "Plant",
                excel_col_tx_1ab2: "Tx bc_1ab2",
                excel_col_tx_issue: "Tx Issue",
                excel_col_tx_so: "Tx SO",
                excel_col_tx_trace: "Tx Trace",
                excel_col_total_tx: "Total Transaksi",
                status_master: "KODE UTAMA",
                status_to_merge: "VARIASI AKAN DILEBUR",
                unit_match: "SATUAN SAMA",
                unit_mismatch: "SATUAN BEDA",
                yes: "YA",
                no: "TIDAK",
                klas_click_hint: "Klik kanan atau klik untuk Edit Klasifikasi (KLAS)",
                modal_edit_klas_title: "Edit Klasifikasi Barang (KLAS)",
                lbl_affected_codes: "Kode Barang Terdampak dalam Kelompok:",
                lbl_current_klas: "Klasifikasi Saat Ini:",
                lbl_new_klas: "Pilih Klasifikasi Baru yang Benar:",
                lbl_sync_tx: "Sinkronkan ke seluruh tabel transaksi (bc_1ab2, bc_1ab, issue, approval)",
                desc_sync_tx: "Direkomendasikan: Memastikan saldo IT Inventory dan mutasi pabean sinkron.",
                link_open_dedicated_klas: "Buka di Halaman Khusus Analisis Koreksi KLAS",
                btn_save_klas: "Simpan Klasifikasi",
                btn_cancel: "Batal",
                loading_saving_klas: "Menyimpan Klasifikasi...",
                loading_saving_klas_desc: "Memperbarui master data, tabel mutasi, dan mencatat log audit...",
                swal_klas_saved: "Klasifikasi Berhasil Diperbarui!",
                ctx_edit_klas: "Edit Klasifikasi (KLAS)",
                ctx_open_klas_page: "Buka di Halaman Koreksi KLAS",
                ctx_copy_info: "Salin Kode & Uraian",
                copied_clipboard: "Barang {code} berhasil disalin ke clipboard!",
                btn_harmonize_log: "Audit Log",
                btn_harmonize_log_title: "Lihat riwayat jejak audit log harmonisasi kode barang",
                modal_harmonize_log_title: "Audit Trail: Riwayat Harmonisasi Kode Barang",
                harmonize_log_subtitle: "Rekam jejak seluruh peleburan kode barang varian yang telah dieksekusi lintas plant dan tabel",
                col_log_time: "Waktu Eksekusi",
                col_log_plant: "Plant",
                col_log_target: "Kode Standar (Target)",
                col_log_old_codes: "Kode Lama (Dilebur)",
                col_log_uraian: "Uraian Barang",
                col_log_affected: "Rincian Tabel Terdampak",
                col_log_total_rows: "Total Baris",
                col_log_user: "Pengguna & IP",
                log_empty: "Belum ada riwayat audit log harmonisasi kode barang.",
                log_loading: "Memuat riwayat audit log harmonisasi...",
                btn_export_log_excel: "Ekspor Log ke Excel"
            }
        };

        // Determine initial language: Default is English ('en')
        const savedSimilarityLang = localStorage.getItem('ceisa_similarity_lang');
        const savedAppLang = localStorage.getItem('ceisa_app_lang');
        let currentLang = 'en'; // DEFAULT IS ENGLISH
        if (savedSimilarityLang === 'id' || savedSimilarityLang === 'en') {
            currentLang = savedSimilarityLang;
        } else if (savedAppLang === 'id' || savedAppLang === 'en') {
            currentLang = savedAppLang;
        }

        function t(key, params = {}) {
            let str = (SIMILARITY_I18N[currentLang] && SIMILARITY_I18N[currentLang][key]) 
                ? SIMILARITY_I18N[currentLang][key] 
                : (SIMILARITY_I18N['en'][key] || key);
            for (const p in params) {
                str = str.replace(new RegExp('\\{' + p + '\\}', 'g'), params[p]);
            }
            return str;
        }

        function formatNum(num) {
            return Number(num || 0).toLocaleString(currentLang === 'id' ? 'id-ID' : 'en-US');
        }

        function setLanguage(lang) {
            if (!['en', 'id'].includes(lang)) lang = 'en';
            currentLang = lang;
            localStorage.setItem('ceisa_similarity_lang', lang);
            localStorage.setItem('ceisa_app_lang', lang);

            const btnEn = document.getElementById('btnLangEn');
            const btnId = document.getElementById('btnLangId');
            if (btnEn && btnId) {
                btnEn.classList.toggle('active', lang === 'en');
                btnId.classList.toggle('active', lang === 'id');
            }

            applyTranslations();
            renderTable();
        }

        function applyTranslations() {
            // Header
            const elTitle = document.getElementById('pageTitle');
            if (elTitle) elTitle.innerText = t('page_title');

            const elSub = document.getElementById('pageSubtitle');
            if (elSub) elSub.innerText = t('page_subtitle');

            const lblPlant = document.getElementById('lblPlant');
            if (lblPlant) lblPlant.innerText = t('plant_label');

            const optPlantAll = document.getElementById('optPlantAll');
            if (optPlantAll) optPlantAll.innerText = t('plant_all');

            const btnReload = document.getElementById('btnReload');
            if (btnReload) {
                btnReload.innerHTML = `<i class="fa-solid fa-rotate"></i> ${t('btn_reload')}`;
                btnReload.title = t('btn_reload_title');
            }

            const btnSyncWin = document.getElementById('btnSyncWinline');
            if (btnSyncWin) {
                btnSyncWin.innerHTML = `<i class="fa-solid fa-arrows-rotate"></i> ${t('btn_sync_winline')}`;
                btnSyncWin.title = t('btn_sync_winline_title');
            }

            const btnExp = document.getElementById('btnExportExcel');
            if (btnExp) {
                btnExp.innerHTML = `<i class="fa-solid fa-file-excel"></i> ${t('btn_export_excel')}`;
                btnExp.title = t('btn_export_excel_title');
            }

            const btnProcHdr = document.getElementById('btnProcessAllHeader');
            if (btnProcHdr) {
                btnProcHdr.innerHTML = `<i class="fa-solid fa-wand-magic-sparkles"></i> ${t('btn_process_all')}`;
                btnProcHdr.title = t('btn_process_all_title');
            }

            const btnProcTb = document.getElementById('btnProcessAllToolbar');
            if (btnProcTb) {
                btnProcTb.innerHTML = `<i class="fa-solid fa-wand-magic-sparkles"></i> ${t('btn_process_all')}`;
                btnProcTb.title = t('btn_process_all_title');
            }

            const btnKlasHdr = document.getElementById('btnOpenKlasCorrector');
            if (btnKlasHdr) {
                btnKlasHdr.innerHTML = `<i class="fa-solid fa-shapes"></i> ${t('btn_klas_corrector')}`;
                btnKlasHdr.title = t('btn_klas_corrector_title');
            }

            const btnHarmLog = document.getElementById('btnHarmonizeLog');
            if (btnHarmLog) {
                btnHarmLog.innerHTML = `<i class="fa-solid fa-clock-rotate-left"></i> ${t('btn_harmonize_log')}`;
                btnHarmLog.title = t('btn_harmonize_log_title');
            }

            // KPI Cards
            const kpiLabels = {
                'lblKpiClusters': 'kpi_clusters',
                'lblKpiVariants': 'kpi_variants',
                'lblKpiTx': 'kpi_transactions',
                'lblKpiSafe': 'kpi_safe',
                'lblKpiWinline': 'kpi_winline'
            };
            for (const id in kpiLabels) {
                const el = document.getElementById(id);
                if (el) el.innerText = t(kpiLabels[id]);
            }

            // Filter Pills
            const pillLabels = {
                'txtPillAll': 'pill_all',
                'txtPillSuffix': 'pill_suffix',
                'txtPillDesc': 'pill_desc',
                'txtPillMismatch': 'pill_mismatch',
                'txtPillWinline': 'pill_winline',
                'txtPillNonWinline': 'pill_non_winline'
            };
            for (const id in pillLabels) {
                const el = document.getElementById(id);
                if (el) el.innerText = t(pillLabels[id]);
            }

            const sInput = document.getElementById('searchInput');
            if (sInput) sInput.placeholder = t('search_placeholder');

            const optKlasAll = document.getElementById('optKlasAll');
            if (optKlasAll) optKlasAll.innerText = t('filter_all_klas');

            const lblSelCl = document.getElementById('lblSelectedClusters');
            if (lblSelCl) lblSelCl.innerText = t('selected_clusters');

            const btnBatch = document.getElementById('btnBatchHarmonize');
            if (btnBatch) btnBatch.innerHTML = `<i class="fa-solid fa-bolt"></i> ${t('btn_batch_harmonize')}`;

            // Table Headers
            const thMap = {
                'thType': 'th_type',
                'thDesc': 'th_desc',
                'thKlas': 'th_klas',
                'thVariants': 'th_variants',
                'thUnit': 'th_unit',
                'thRecCode': 'th_rec_code',
                'thActions': 'th_actions'
            };
            for (const id in thMap) {
                const el = document.getElementById(id);
                if (el) el.innerText = t(thMap[id]);
            }

            // Modals
            const pTitle = document.getElementById('previewModalTitle');
            if (pTitle) pTitle.innerText = t('preview_modal_title');

            const pCancel = document.getElementById('btnPreviewCancel');
            if (pCancel) pCancel.innerText = t('btn_close');

            const pConfirm = document.getElementById('btnConfirmText');
            if (pConfirm) pConfirm.innerText = t('btn_confirm_execute');

            const srcPrefix = document.getElementById('srcModalTitlePrefix');
            if (srcPrefix) srcPrefix.innerText = t('modal_source_title');

            const srcTabDist = document.getElementById('srcModalTabDist');
            if (srcTabDist) srcTabDist.innerText = t('modal_table_distribution');

            const tab1ab2 = document.getElementById('tabBtn1ab2Text');
            if (tab1ab2) tab1ab2.innerText = t('tab_1ab2');

            const tabIssue = document.getElementById('tabBtnIssueText');
            if (tabIssue) tabIssue.innerText = t('tab_issue');

            const tabSo = document.getElementById('tabBtnSoText');
            if (tabSo) tabSo.innerText = t('tab_so');

            const tabTrace = document.getElementById('tabBtnTraceText');
            if (tabTrace) tabTrace.innerText = t('tab_trace');

            const srcFooter = document.getElementById('srcModalFooterNote');
            if (srcFooter) srcFooter.innerHTML = `<i class="fa-solid fa-shield-halved" style="color:#52c41a;"></i> ${t('modal_footer_note')}`;

            const srcClose = document.getElementById('srcModalCloseBtn');
            if (srcClose) srcClose.innerText = t('btn_close');

            document.querySelectorAll('.lbl-rec-unit').forEach(el => {
                el.innerText = t('preview_rec_count');
            });
        }

        let allClusters = [];
        let filteredClusters = [];
        let activeModeFilter = 'ALL';
        let currentTargetData = null;

        // Muat Data Cluster dari Backend
        async function loadClusters() {
            const plant = document.getElementById('filterPlant').value;
            const tb = document.getElementById('clusterTableBody');
            tb.innerHTML = `<tr><td colspan="9" style="text-align:center; padding:30px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin" style="font-size:18px;"></i><br><br>${t('table_loading')}</td></tr>`;

            try {
                const res = await fetch(`material_similarity.php?action=get_clusters&cmp_id=${encodeURIComponent(plant)}&_t=${Date.now()}`);
                const json = await res.json();
                if (json.status === 'OK') {
                    allClusters = json.data || [];
                    
                    // Update KPI
                    document.getElementById('kpiClusters').innerText = formatNum(json.kpi.total_clusters || 0);
                    document.getElementById('kpiVariants').innerText = formatNum(json.kpi.total_variants || 0);
                    document.getElementById('kpiTx').innerText = formatNum(json.kpi.total_tx_affected || 0);
                    document.getElementById('kpiSafe').innerText = formatNum(json.kpi.safe_clusters || 0);
                    document.getElementById('kpiWinline').innerText = formatNum(json.kpi.winline_clusters || 0);

                    // Hitung filter counts
                    updatePillCounts();
                    applyFilters();
                } else {
                    tb.innerHTML = `<tr><td colspan="9" style="text-align:center; color:red; padding:30px;">Error: ${json.message}</td></tr>`;
                }
            } catch (e) {
                tb.innerHTML = `<tr><td colspan="9" style="text-align:center; color:red; padding:30px;">Connection Error: ${e.message}</td></tr>`;
            }
        }

        function updatePillCounts() {
            const cntAll = allClusters.length;
            const cntSuffix = allClusters.filter(c => c.match_type === 'SUFFIX_VARIANT').length;
            const cntDesc = allClusters.filter(c => c.match_type === 'SAME_URAIAN').length;
            const cntMismatch = allClusters.filter(c => c.unit_status === 'MISMATCH').length;
            const cntWinline = allClusters.filter(c => c.has_winline).length;
            const cntNonWinline = allClusters.filter(c => !c.has_winline).length;

            document.getElementById('cntPillAll').innerText = cntAll;
            document.getElementById('cntPillSuffix').innerText = cntSuffix;
            document.getElementById('cntPillDesc').innerText = cntDesc;
            document.getElementById('cntPillMismatch').innerText = cntMismatch;
            document.getElementById('cntPillWinline').innerText = cntWinline;
            document.getElementById('cntPillNonWinline').innerText = cntNonWinline;
        }

        function setModeFilter(mode) {
            activeModeFilter = mode;
            document.querySelectorAll('.filter-pills .pill-btn').forEach(btn => btn.classList.remove('active'));
            if (mode === 'ALL') document.getElementById('pillAll').classList.add('active');
            else if (mode === 'SUFFIX_VARIANT') document.getElementById('pillSuffix').classList.add('active');
            else if (mode === 'SAME_URAIAN') document.getElementById('pillDesc').classList.add('active');
            else if (mode === 'MISMATCH') document.getElementById('pillMismatch').classList.add('active');
            else if (mode === 'WINLINE') document.getElementById('pillWinline').classList.add('active');
            else if (mode === 'NON_WINLINE') document.getElementById('pillNonWinline').classList.add('active');
            applyFilters();
        }

        function applyFilters() {
            const searchKw = (document.getElementById('searchInput').value || '').toLowerCase().trim();
            const klasKw = document.getElementById('filterKlas').value;

            filteredClusters = allClusters.filter(c => {
                if (activeModeFilter === 'SUFFIX_VARIANT' && c.match_type !== 'SUFFIX_VARIANT') return false;
                if (activeModeFilter === 'SAME_URAIAN' && c.match_type !== 'SAME_URAIAN') return false;
                if (activeModeFilter === 'MISMATCH' && c.unit_status !== 'MISMATCH') return false;
                if (activeModeFilter === 'WINLINE' && !c.has_winline) return false;
                if (activeModeFilter === 'NON_WINLINE' && c.has_winline) return false;

                if (klasKw && !c.klas_list.includes(klasKw)) return false;

                if (searchKw) {
                    const matchUraian = (c.common_uraian || '').toLowerCase().includes(searchKw);
                    const matchBase = (c.base_code || '').toLowerCase().includes(searchKw);
                    const matchItems = c.items.some(it => it.kode_barang.toLowerCase().includes(searchKw) || it.uraian.toLowerCase().includes(searchKw));
                    if (!matchUraian && !matchBase && !matchItems) return false;
                }

                return true;
            });

            renderTable();
        }

        function renderTable() {
            const tb = document.getElementById('clusterTableBody');
            if (filteredClusters.length === 0) {
                tb.innerHTML = `<tr><td colspan="9" style="text-align:center; padding:30px; color:var(--text-muted);"><i class="fa-solid fa-circle-check" style="color:#52c41a; font-size:18px;"></i><br><br>${t('table_empty')}</td></tr>`;
                return;
            }

            let html = '';
            filteredClusters.forEach((c, idx) => {
                const isMismatch = (c.unit_status === 'MISMATCH');
                const typeLabelText = (c.match_type === 'SUFFIX_VARIANT') ? t('badge_suffix') : t('badge_same_desc');
                const badgeType = `<span class="badge" style="background:${c.badge_color}18; color:${c.badge_color}; border:1px solid ${c.badge_color}40;">${escapeHtml(typeLabelText)}</span>`;
                const badgeUnit = isMismatch ? 
                    `<span class="badge badge-orange" title="${t('unit_mismatch')}: ${c.units.join(', ')}"><i class="fa-solid fa-triangle-exclamation"></i> ${c.units.join('/')}</span>` :
                    `<span class="badge badge-green"><i class="fa-solid fa-check"></i> ${c.units[0] || '-'}</span>`;

                // Sub-rows varian barang
                let variantHtml = '';
                c.items.forEach(it => {
                    const isTarget = (it.kode_barang === c.rekomendasi_kode);
                    const plantCodes = it.plants || (it.cmp_id ? [it.cmp_id] : ['-']);
                    
                    const plantBadges = plantCodes.map(p => {
                        let plantClass = 'plant-frm-1';
                        if (p === 'FRM-2') plantClass = 'plant-frm-2';
                        else if (p === 'FRM-3') plantClass = 'plant-frm-3';
                        else if (p === 'PDPLB') plantClass = 'plant-pdplb';
                        else if (plantCodes.length > 1) plantClass = 'plant-multi';
                        return `<span class="stat-plant ${plantClass}">${escapeHtml(p)}</span>`;
                    }).join(' ');

                    const isZeroTx = (it.total_tx || 0) === 0;

                    // Riwayat Old_KodeBarang
                    const oldHistHtml = it.old_kode_history ? 
                        `<div style="font-size:8.5px; color:#722ed1; margin-top:2px;" title="${t('badge_prev_title')}${escapeHtml(it.old_kode_history)}">
                            <i class="fa-solid fa-clock-rotate-left"></i> ${t('badge_prev_merged')}<b>${escapeHtml(it.old_kode_history)}</b>
                        </div>` : '';

                    // Uraian jika beda
                    const diffUraianHtml = (it.uraian && it.uraian !== c.common_uraian) ?
                        `<div class="variant-subtext" title="${escapeHtml(it.uraian)}">${escapeHtml(it.uraian)}</div>` : '';

                    // Status Winline ERP
                    let winBadgeHtml = '';
                    if (it.in_winline) {
                        const winParentBadge = it.winline_parent ? `<span class="badge badge-winline-parent" title="${t('badge_winline_parent_title')}"><i class="fa-solid fa-sitemap"></i> ${t('badge_winline_parent')}${escapeHtml(it.winline_parent)}</span>` : '';
                        winBadgeHtml = `
                            <span class="badge badge-winline" title="${t('badge_winline_title')}${it.winline_desc ? ': ' + escapeHtml(it.winline_desc) : ''}">
                                <i class="fa-solid fa-check-double"></i> ${t('badge_winline')}
                            </span>
                            ${winParentBadge}
                        `;
                    } else {
                        winBadgeHtml = `<span class="badge badge-non-winline" title="${t('badge_non_winline_title')}"><i class="fa-solid fa-circle-question"></i> ${t('badge_non_winline')}</span>`;
                    }

                    const winDescHtml = (it.in_winline && it.winline_desc && it.winline_desc !== it.uraian) ?
                        `<div style="font-size:8.5px; color:#08979c; margin-top:2px;" title="${t('badge_erp_desc_title')}${escapeHtml(it.winline_desc)}">
                            <i class="fa-solid fa-file-invoice"></i> ${t('badge_erp_desc')}<b>${escapeHtml(it.winline_desc)}</b>
                        </div>` : '';

                    variantHtml += `
                        <div class="variant-row ${isTarget ? 'variant-target' : 'variant-old'}" id="var_row_${c.cluster_id}_${escapeHtml(it.kode_barang)}">
                            <div class="variant-code-wrap">
                                <div class="variant-code-title ${isTarget ? 'target-code' : 'old-code'}">
                                    ${isTarget ? `<i class="fa-solid fa-star" style="color:#52c41a; font-size:9.5px;" title="${t('badge_rec_main_title')}"></i>` : `<i class="fa-solid fa-code-branch" style="color:#bfbfbf; font-size:9px;" title="${t('badge_to_merge_title')}"></i>`}
                                    <span>${escapeHtml(it.kode_barang)}</span>
                                    ${isTarget ? `<span class="variant-badge-target">${t('badge_rec_main')}</span>` : `<span class="variant-badge-merge">${t('badge_to_merge')}</span>`}
                                    ${winBadgeHtml}
                                </div>
                                ${diffUraianHtml}
                                ${winDescHtml}
                                ${oldHistHtml}
                            </div>
                            <div class="variant-stats">
                                ${plantBadges}
                                <button type="button" class="stat-tx-btn ${isZeroTx ? 'zero-tx' : ''}" onclick="openTxDetailModal('${escapeHtml(it.kode_barang)}', '${c.cluster_id}')" title="${t('btn_tx_title')}">
                                    <i class="fa-solid fa-list-check" style="font-size:9.5px;"></i>
                                    <b>${formatNum(it.total_tx || 0)}</b> ${t('tx_label')}
                                    <i class="fa-solid fa-circle-info" style="font-size:9px; opacity:0.75;"></i>
                                </button>
                            </div>
                        </div>
                    `;
                });

                // Klasifikasi (KLAS) Badges
                let klasHtml = (c.klas_list && c.klas_list.length > 0) ? c.klas_list.map(k => {
                    let cls = 'badge-blue';
                    const lk = k.toLowerCase();
                    if (lk.includes('raw')) cls = 'badge-blue';
                    else if (lk.includes('part') || lk.includes('mach')) cls = 'badge-purple';
                    else if (lk.includes('finish')) cls = 'badge-green';
                    else if (lk.includes('equip') || lk.includes('fact')) cls = 'badge-orange';
                    else if (lk.includes('tool')) cls = 'badge-blue';
                    return `<span class="badge ${cls}" style="display:inline-block; margin:1.5px 0; font-size:8.5px;">${escapeHtml(k)}</span>`;
                }).join('<br>') : '<span style="color:var(--text-muted); font-size:9.5px;">-</span>';

                if (c.klas_list && c.klas_list.length > 1) {
                    klasHtml += `
                        <div style="margin-top:4px;">
                            <a href="javascript:void(0)" onclick="openDedicatedKlasCorrector('${escapeHtml(c.base_code)}')" style="display:inline-flex; align-items:center; gap:3px; background:rgba(239,68,68,0.12); color:#dc2626; border:1px solid rgba(239,68,68,0.3); border-radius:4px; padding:2px 5px; font-size:8.5px; font-weight:700; text-decoration:none;" title="Buka Halaman Khusus Koreksi Konflik KLAS">
                                <i class="fa-solid fa-triangle-exclamation"></i> Konflik KLAS
                            </a>
                        </div>
                    `;
                }

                // Dropdown Pilihan Rekomendasi
                let selectOptions = '';
                c.items.forEach(it => {
                    const sel = (it.kode_barang === c.rekomendasi_kode) ? 'selected' : '';
                    let winTag = '';
                    if (it.in_winline) {
                        winTag = (it.kode_barang === it.winline_parent) ? t('rec_opt_winline_parent') : t('rec_opt_winline');
                    }
                    selectOptions += `<option value="${escapeHtml(it.kode_barang)}" ${sel}>${escapeHtml(it.kode_barang)}${winTag} (${it.total_tx} tx)</option>`;
                });
                if (!c.items.some(it => it.kode_barang === c.base_code)) {
                    selectOptions += `<option value="${escapeHtml(c.base_code)}">${t('rec_opt_base_new', {code: escapeHtml(c.base_code)})}</option>`;
                }

                html += `
                    <tr id="row_${c.cluster_id}" oncontextmenu="openRowKlasContextMenu(event, '${c.cluster_id}')">
                        <td style="text-align:center;">
                            <input type="checkbox" class="cluster-cb" data-cluster-id="${c.cluster_id}" onchange="updateSelectedCount()">
                        </td>
                        <td style="text-align:center; color:var(--text-muted); font-weight:600;">${idx + 1}</td>
                        <td style="text-align:center;">${badgeType}</td>
                        <td>
                            <div style="font-weight:700; color:var(--text-heading); font-size:10.5px;">${escapeHtml(c.common_uraian)}</div>
                        </td>
                        <td style="text-align:center; vertical-align:middle;" 
                            class="klas-col-cell" 
                            id="klas_cell_${c.cluster_id}"
                            oncontextmenu="openKlasContextMenu(event, '${c.cluster_id}')"
                            onclick="openQuickEditKlasModal('${c.cluster_id}')"
                            title="${t('klas_click_hint')}">
                            <div class="klas-badges-wrap">
                                ${klasHtml}
                            </div>
                            <div class="klas-hover-hint">
                                <i class="fa-solid fa-pen-to-square"></i> <span>Edit KLAS</span>
                            </div>
                        </td>
                        <td>
                            <div class="variant-box">
                                ${variantHtml}
                            </div>
                        </td>
                        <td style="text-align:center;">${badgeUnit}</td>
                        <td>
                            <div class="rec-select-wrap">
                                <select class="rec-select" id="rec_select_${c.cluster_id}" onchange="onRecCodeChanged('${c.cluster_id}')">
                                    ${selectOptions}
                                </select>
                            </div>
                            <div style="font-size:8.5px; color:#52c41a; margin-top:2px; font-weight:600;">
                                <i class="fa-solid fa-wand-magic-sparkles"></i> ${t('system_rec')}
                            </div>
                        </td>
                        <td style="text-align:center; white-space:nowrap;">
                            <button type="button" class="ant-btn ant-btn-sm" onclick="openPreviewModal('${c.cluster_id}')" title="${t('btn_preview_title')}">
                                <i class="fa-solid fa-eye"></i> ${t('btn_preview')}
                            </button>
                            <button type="button" class="ant-btn ant-btn-sm ant-btn-primary" onclick="quickExecuteSingle('${c.cluster_id}')" title="${t('btn_update_title')}">
                                <i class="fa-solid fa-bolt"></i> ${t('btn_update')}
                            </button>
                        </td>
                    </tr>
                `;
            });

            tb.innerHTML = html;
            updateSelectedCount();
        }

        function onRecCodeChanged(clusterId) {
            const cluster = allClusters.find(c => c.cluster_id === clusterId);
            if (!cluster) return;
            const select = document.getElementById(`rec_select_${clusterId}`);
            if (select) {
                cluster.rekomendasi_kode = select.value;
                renderTable();
            }
        }

        function toggleSelectAll(checked) {
            document.querySelectorAll('.cluster-cb').forEach(cb => {
                cb.checked = checked;
            });
            updateSelectedCount();
        }

        function updateSelectedCount() {
            const checked = document.querySelectorAll('.cluster-cb:checked');
            const cnt = checked.length;
            const badge = document.getElementById('selectedCountBadge');
            const btn = document.getElementById('btnBatchHarmonize');
            document.getElementById('numSelected').innerText = cnt;
            if (cnt > 0) {
                badge.style.display = 'inline-block';
                btn.style.display = 'inline-flex';
            } else {
                badge.style.display = 'none';
                btn.style.display = 'none';
            }
        }

        // Preview Modal
        async function openPreviewModal(clusterId) {
            const cluster = allClusters.find(c => c.cluster_id === clusterId);
            if (!cluster) return;

            const recSelect = document.getElementById(`rec_select_${clusterId}`);
            const targetCode = recSelect ? recSelect.value : cluster.rekomendasi_kode;
            const oldCodes = cluster.items.map(it => it.kode_barang).filter(k => k !== targetCode);

            const plant = document.getElementById('filterPlant').value;
            const body = document.getElementById('previewModalBody');
            body.innerHTML = `<div style="text-align:center; padding:20px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> ${t('preview_loading')}</div>`;
            document.getElementById('previewModalMask').style.display = 'flex';

            currentTargetData = {
                cluster_id: clusterId,
                target_code: targetCode,
                old_codes: oldCodes,
                plant: plant
            };

            try {
                const formData = new FormData();
                formData.append('target_code', targetCode);
                formData.append('old_codes', JSON.stringify(oldCodes));
                formData.append('cmp_id', plant);

                const res = await fetch('material_similarity.php?action=preview_update', {
                    method: 'POST',
                    body: formData
                });
                const json = await res.json();

                if (json.status === 'OK') {
                    const p = json.preview;
                    body.innerHTML = `
                        <div style="background:rgba(24,144,255,0.08); border:1px solid #91d5ff; border-radius:5px; padding:10px; margin-bottom:12px;">
                            <div style="font-size:11px; font-weight:700; color:#0050b3; margin-bottom:4px;">
                                ${t('preview_target_code')} <span style="font-family:monospace; font-size:12px; background:#fff; padding:2px 6px; border-radius:3px; border:1px solid #91d5ff;">${escapeHtml(targetCode)}</span>
                            </div>
                            <div style="font-size:10px; color:var(--text-muted);">
                                ${t('preview_codes_to_merge')} <b>${oldCodes.map(c => escapeHtml(c)).join(', ')}</b>
                            </div>
                        </div>

                        <div style="font-weight:700; font-size:11px; margin-bottom:6px; color:var(--text-heading);">
                            ${t('preview_table_breakdown_title')}
                        </div>

                        <div style="background:var(--bg-card); border:1px solid var(--border-color); border-radius:4px; padding:4px 8px;">
                            <div class="breakdown-row">
                                <span><i class="fa-solid fa-table-list" style="color:#1890ff; width:16px;"></i> <b>bc_1ab2</b> ${t('preview_note_1ab2')}</span>
                                <span class="breakdown-num">${formatNum(p.bc_1ab2)} ${t('preview_rec_count')}</span>
                            </div>
                            <div class="breakdown-row">
                                <span><i class="fa-solid fa-boxes-packing" style="color:#52c41a; width:16px;"></i> <b>bc_issue_dtl</b> ${t('preview_note_issue')}</span>
                                <span class="breakdown-num">${formatNum(p.bc_issue_dtl)} ${t('preview_rec_count')}</span>
                            </div>
                            <div class="breakdown-row">
                                <span><i class="fa-solid fa-clipboard-check" style="color:#faad14; width:16px;"></i> <b>bc_so0 &amp; bc_so</b> ${t('preview_note_so')}</span>
                                <span class="breakdown-num">${formatNum(p.bc_so0 + p.bc_so)} ${t('preview_rec_count')}</span>
                            </div>
                            <div class="breakdown-row">
                                <span><i class="fa-solid fa-route" style="color:#722ed1; width:16px;"></i> <b>bc_ceisa_tracebb</b> ${t('preview_note_trace')}</span>
                                <span class="breakdown-num">${formatNum(p.bc_ceisa_tracebb)} ${t('preview_rec_count')}</span>
                            </div>
                            <div class="breakdown-row">
                                <span><i class="fa-solid fa-clock-rotate-left" style="color:#13c2c2; width:16px;"></i> <b>bc_1ab2_revisi</b> ${t('preview_note_revisi')}</span>
                                <span class="breakdown-num">${formatNum(p.bc_1ab2_revisi)} ${t('preview_rec_count')}</span>
                            </div>
                            <div class="breakdown-row">
                                <span><i class="fa-solid fa-tags" style="color:#eb2f96; width:16px;"></i> <b>bc_material</b> ${t('preview_note_material')}</span>
                                <span class="breakdown-num">${formatNum(p.bc_material_old)} ${t('preview_items_cleaned')}</span>
                            </div>
                        </div>

                        <div style="margin-top:10px; font-size:10px; color:var(--text-muted); line-height:1.4;">
                            <i class="fa-solid fa-shield-halved" style="color:#52c41a;"></i> ${t('preview_atomic_note')}
                        </div>
                    `;

                    document.getElementById('btnConfirmExecute').onclick = () => executeHarmonize(currentTargetData);
                } else {
                    body.innerHTML = `<div style="color:red; padding:20px;">Failed: ${json.message}</div>`;
                }
            } catch (e) {
                body.innerHTML = `<div style="color:red; padding:20px;">Error: ${e.message}</div>`;
            }
        }

        function closePreviewModal() {
            document.getElementById('previewModalMask').style.display = 'none';
            currentTargetData = null;
        }

        // =========================================================================
        // SOURCE DATA TRANSACTION DETAIL MODAL
        // =========================================================================
        let currentSourceModalData = null;

        function openDedicatedKlasCorrector(code = '') {
            const plant = document.getElementById('filterPlant').value;
            const qParam = code ? `&q=${encodeURIComponent(code)}` : '';
            if (window.parent && typeof window.parent.switchMainTab === 'function') {
                window.parent.switchMainTab('inv_koreksi_klas');
            } else {
                window.open(`klas_koreksi.php?cmp_id=${encodeURIComponent(plant)}${qParam}&embedded=1`, '_blank');
            }
        }

        async function openTxDetailModal(kodeBarang, clusterId) {
            const cluster = allClusters.find(c => c.cluster_id === clusterId);
            const item = cluster ? cluster.items.find(it => it.kode_barang === kodeBarang) : null;
            
            const modalMask = document.getElementById('sourceDataModalMask');
            const lblKode = document.getElementById('srcModalKode');
            const lblSub = document.getElementById('srcModalSub');
            
            const plantVal = document.getElementById('filterPlant').value;
            const plantStr = item && item.plants ? item.plants.join(', ') : (item ? item.cmp_id : plantVal);
            const uraianStr = item ? item.uraian : (cluster ? cluster.common_uraian : '');

            lblKode.innerText = kodeBarang;
            lblSub.innerHTML = `${t('modal_desc_label')} <b>${escapeHtml(uraianStr)}</b> &bull; ${t('modal_plant_label')} <b>${escapeHtml(plantStr || '-')}</b>`;

            // Status Katalog Winline ERP Banner
            const winBanner = document.getElementById('srcModalWinlineBanner');
            if (winBanner) {
                if (item && item.in_winline) {
                    const parentPart = item.winline_parent ? `<span style="font-size:9.5px; color:#006d75; background:#e6fffb; border:1px solid #87e8de; padding:2px 7px; border-radius:4px; font-weight:700;"><i class="fa-solid fa-sitemap"></i> ${t('modal_win_parent')} <b>${escapeHtml(item.winline_parent)}</b></span>` : '';
                    winBanner.innerHTML = `
                        <div style="background:rgba(8,151,156,0.08); border:1px solid #87e8de; border-radius:5px; padding:6px 10px; margin-bottom:8px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:6px;">
                            <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                <span class="badge badge-winline" style="font-size:10px;"><i class="fa-solid fa-check-double"></i> ${t('modal_win_verified')}</span>
                                ${item.winline_desc ? `<span style="font-size:10px; color:#08979c;">${t('modal_win_desc')} <b>${escapeHtml(item.winline_desc)}</b></span>` : ''}
                            </div>
                            ${parentPart}
                        </div>
                    `;
                } else {
                    winBanner.innerHTML = `
                        <div style="background:rgba(0,0,0,0.02); border:1px dashed var(--border-color); border-radius:5px; padding:5px 10px; margin-bottom:8px; display:flex; align-items:center; gap:6px; font-size:9.5px; color:var(--text-muted);">
                            <i class="fa-solid fa-circle-question" style="color:#8c8c8c;"></i>
                            <span>${t('modal_win_not_found')}</span>
                        </div>
                    `;
                }
            }

            // Hitungan Awal dari data cluster
            const cnt1ab2 = item ? (item.tx_1ab2 || 0) : 0;
            const cntIssue = item ? (item.tx_issue || 0) : 0;
            const cntSo = item ? (item.tx_so0 || 0) : 0;
            const cntTrace = item ? (item.tx_trace || 0) : 0;
            const cntTotal = item ? (item.total_tx || 0) : (cnt1ab2 + cntIssue + cntSo + cntTrace);

            document.getElementById('srcCnt1ab2').innerText = formatNum(cnt1ab2);
            document.getElementById('srcCntIssue').innerText = formatNum(cntIssue);
            document.getElementById('srcCntSo').innerText = formatNum(cntSo);
            document.getElementById('srcCntTrace').innerText = formatNum(cntTrace);
            document.getElementById('srcCntTotal').innerText = formatNum(cntTotal);

            document.getElementById('tabBadge1ab2').innerText = formatNum(cnt1ab2);
            document.getElementById('tabBadgeIssue').innerText = formatNum(cntIssue);
            document.getElementById('tabBadgeSo').innerText = formatNum(cntSo);
            document.getElementById('tabBadgeTrace').innerText = formatNum(cntTrace);

            ['1ab2', 'issue', 'so', 'trace'].forEach(tKey => {
                const el = document.getElementById(`srcTabContent${tKey.charAt(0).toUpperCase() + tKey.slice(1)}`);
                if (el) el.innerHTML = `<div style="text-align:center; padding:30px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin" style="font-size:18px;"></i><br><br>${t('modal_tx_loading')}</div>`;
            });

            let defaultTab = '1ab2';
            if (cnt1ab2 > 0) defaultTab = '1ab2';
            else if (cntIssue > 0) defaultTab = 'issue';
            else if (cntSo > 0) defaultTab = 'so';
            else if (cntTrace > 0) defaultTab = 'trace';
            switchSourceTab(defaultTab);

            modalMask.style.display = 'flex';

            try {
                const res = await fetch(`material_similarity.php?action=get_tx_details&kode_barang=${encodeURIComponent(kodeBarang)}&cmp_id=${encodeURIComponent(plantVal)}&_t=${Date.now()}`);
                const json = await res.json();
                if (json.status === 'OK') {
                    currentSourceModalData = json.records || {};
                    renderSourceTabsContent(currentSourceModalData);
                } else {
                    document.getElementById('srcTabContent1ab2').innerHTML = `<div style="color:red; padding:20px;">Failed: ${json.message}</div>`;
                }
            } catch (err) {
                document.getElementById('srcTabContent1ab2').innerHTML = `<div style="color:red; padding:20px;">Connection Error: ${err.message}</div>`;
            }
        }

        function closeSourceModal() {
            document.getElementById('sourceDataModalMask').style.display = 'none';
            currentSourceModalData = null;
        }

        function switchSourceTab(tabKey) {
            ['1ab2', 'issue', 'so', 'trace'].forEach(tKey => {
                const btn = document.getElementById(`tabBtn${tKey.charAt(0).toUpperCase() + tKey.slice(1)}`);
                const content = document.getElementById(`srcTabContent${tKey.charAt(0).toUpperCase() + tKey.slice(1)}`);
                if (tKey === tabKey) {
                    if (btn) btn.classList.add('active');
                    if (content) content.style.display = 'block';
                } else {
                    if (btn) btn.classList.remove('active');
                    if (content) content.style.display = 'none';
                }
            });
        }

        function renderSourceTabsContent(rec) {
            document.getElementById('srcTabContent1ab2').innerHTML = render1ab2Table(rec.bc_1ab2 || []);
            document.getElementById('srcTabContentIssue').innerHTML = renderIssueTable(rec.bc_issue_dtl || []);
            document.getElementById('srcTabContentSo').innerHTML = renderSoTable(rec.bc_so || []);
            document.getElementById('srcTabContentTrace').innerHTML = renderTraceTable(rec.bc_ceisa_tracebb || []);
        }

        function render1ab2Table(rows) {
            if (!rows || rows.length === 0) {
                return `<div style="text-align:center; padding:30px; color:var(--text-muted);"><i class="fa-solid fa-folder-open" style="font-size:24px; opacity:0.4; margin-bottom:8px;"></i><br>${t('empty_1ab2')}</div>`;
            }
            let html = `
                <table class="source-table">
                    <thead>
                        <tr>
                            <th style="width:30px; text-align:center;">#</th>
                            <th style="width:55px;">${t('col_plant')}</th>
                            <th style="width:75px;">${t('col_doc_type')}</th>
                            <th style="width:110px;">${t('col_reg_no')}</th>
                            <th style="width:85px;">${t('col_reg_date')}</th>
                            <th style="min-width:140px;">${t('col_proof_no')}</th>
                            <th style="width:65px; text-align:center;">${t('col_type')}</th>
                            <th style="width:110px; text-align:right;">${t('col_qty')}</th>
                            <th style="min-width:180px;">${t('col_desc')}</th>
                        </tr>
                    </thead>
                    <tbody>
            `;
            rows.forEach((r, idx) => {
                const isMasuk = (r.AB === 'A' || r.AB === 'M');
                const abBadge = isMasuk ? `<span class="badge badge-green">${currentLang === 'id' ? 'MASUK' : 'IN'}</span>` : `<span class="badge badge-orange">${currentLang === 'id' ? 'KELUAR' : 'OUT'}</span>`;
                const bcBadge = `<span class="badge badge-blue">BC ${escapeHtml(r.BC || '-')}</span>`;
                const qtyFormatted = Number(r.QTY || 0).toLocaleString(currentLang === 'id' ? 'id-ID' : 'en-US', {maximumFractionDigits: 4});
                const tgl = r.TANGGAL_DAFTAR || r.TGL_PROSES || r.TGL_BUKTI || '-';
                const bukti = r.NO_BUKTI || r.NOMOR_AJU || '-';

                html += `
                    <tr>
                        <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                        <td><span class="stat-plant">${escapeHtml(r.cmp_id || '-')}</span></td>
                        <td>${bcBadge}</td>
                        <td style="font-family:'JetBrains Mono',monospace; font-weight:600;">${escapeHtml(r.NOMOR_DAFTAR || '-')}</td>
                        <td>${escapeHtml(tgl)}</td>
                        <td style="font-size:9px;">${escapeHtml(bukti)}</td>
                        <td style="text-align:center;">${abBadge}</td>
                        <td style="text-align:right; font-family:'JetBrains Mono',monospace; font-weight:700;">${qtyFormatted} <span style="font-size:8.5px; color:var(--text-muted);">${escapeHtml(r.UNIT || '')}</span></td>
                        <td>${escapeHtml(r.URAIAN || '-')}</td>
                    </tr>
                `;
            });
            html += '</tbody></table>';
            return html;
        }

        function renderIssueTable(rows) {
            if (!rows || rows.length === 0) {
                return `<div style="text-align:center; padding:30px; color:var(--text-muted);"><i class="fa-solid fa-folder-open" style="font-size:24px; opacity:0.4; margin-bottom:8px;"></i><br>${t('empty_issue')}</div>`;
            }
            let html = `
                <table class="source-table">
                    <thead>
                        <tr>
                            <th style="width:30px; text-align:center;">#</th>
                            <th style="width:55px;">${t('col_plant')}</th>
                            <th style="width:110px;">${t('col_header_id')}</th>
                            <th style="width:100px;">${t('col_wo_no')}</th>
                            <th style="min-width:180px;">${t('col_desc')}</th>
                            <th style="width:100px; text-align:right;">${t('col_qty')}</th>
                            <th style="width:50px; text-align:center;">${t('col_unit')}</th>
                            <th style="min-width:140px;">${t('col_remarks')}</th>
                        </tr>
                    </thead>
                    <tbody>
            `;
            rows.forEach((r, idx) => {
                const qtyFormatted = Number(r.qty || 0).toLocaleString(currentLang === 'id' ? 'id-ID' : 'en-US', {maximumFractionDigits: 4});
                html += `
                    <tr>
                        <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                        <td><span class="stat-plant">${escapeHtml(r.cmp_id || '-')}</span></td>
                        <td style="font-family:'JetBrains Mono',monospace;">${escapeHtml(r.id_hdr || '-')}</td>
                        <td style="font-family:'JetBrains Mono',monospace; font-weight:700; color:#1890ff;">${escapeHtml(r.wo || '-')}</td>
                        <td>${escapeHtml(r.nama_barang || '-')}</td>
                        <td style="text-align:right; font-family:'JetBrains Mono',monospace; font-weight:700;">${qtyFormatted}</td>
                        <td style="text-align:center;"><span class="badge">${escapeHtml(r.sat || '-')}</span></td>
                        <td>${escapeHtml(r.note || '-')}</td>
                    </tr>
                `;
            });
            html += '</tbody></table>';
            return html;
        }

        function renderSoTable(rows) {
            if (!rows || rows.length === 0) {
                return `<div style="text-align:center; padding:30px; color:var(--text-muted);"><i class="fa-solid fa-folder-open" style="font-size:24px; opacity:0.4; margin-bottom:8px;"></i><br>${t('empty_so')}</div>`;
            }
            let html = `
                <table class="source-table">
                    <thead>
                        <tr>
                            <th style="width:30px; text-align:center;">#</th>
                            <th style="width:55px;">${t('col_plant')}</th>
                            <th style="width:75px; text-align:center;">${t('col_source')}</th>
                            <th style="width:100px;">${t('col_so_period')}</th>
                            <th style="width:100px; text-align:right;">${t('col_book_balance')}</th>
                            <th style="width:100px; text-align:right;">${t('col_physical_balance')}</th>
                            <th style="width:100px; text-align:right;">${t('col_diff')}</th>
                            <th style="width:50px; text-align:center;">${t('col_unit')}</th>
                            <th style="min-width:140px;">${t('col_remarks')}</th>
                        </tr>
                    </thead>
                    <tbody>
            `;
            rows.forEach((r, idx) => {
                const stokFormatted = Number(r.stok || 0).toLocaleString(currentLang === 'id' ? 'id-ID' : 'en-US', {maximumFractionDigits: 4});
                const aktualFormatted = Number(r.aktual || 0).toLocaleString(currentLang === 'id' ? 'id-ID' : 'en-US', {maximumFractionDigits: 4});
                const selisihNum = Number(r.selisih || 0);
                const selisihFormatted = selisihNum.toLocaleString(currentLang === 'id' ? 'id-ID' : 'en-US', {maximumFractionDigits: 4});
                const selisihColor = selisihNum < 0 ? '#f5222d' : (selisihNum > 0 ? '#52c41a' : 'inherit');
                const badgeSumber = r.sumber === 'SO0' 
                    ? `<span class="badge badge-purple">${currentLang === 'id' ? 'Saldo Awal' : 'Initial Balance'}</span>` 
                    : `<span class="badge badge-orange">${currentLang === 'id' ? 'Stock Opname' : 'Stock Opname'}</span>`;

                html += `
                    <tr>
                        <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                        <td><span class="stat-plant">${escapeHtml(r.cmp_id || '-')}</span></td>
                        <td style="text-align:center;">${badgeSumber}</td>
                        <td style="font-family:'JetBrains Mono',monospace;">${escapeHtml(r.periode || '-')}</td>
                        <td style="text-align:right; font-family:'JetBrains Mono',monospace;">${stokFormatted}</td>
                        <td style="text-align:right; font-family:'JetBrains Mono',monospace;">${aktualFormatted}</td>
                        <td style="text-align:right; font-family:'JetBrains Mono',monospace; font-weight:700; color:${selisihColor};">${selisihFormatted}</td>
                        <td style="text-align:center;"><span class="badge">${escapeHtml(r.unit || '-')}</span></td>
                        <td>${escapeHtml(r.note || '-')}</td>
                    </tr>
                `;
            });
            html += '</tbody></table>';
            return html;
        }

        function renderTraceTable(rows) {
            if (!rows || rows.length === 0) {
                return `<div style="text-align:center; padding:30px; color:var(--text-muted);"><i class="fa-solid fa-folder-open" style="font-size:24px; opacity:0.4; margin-bottom:8px;"></i><br>${t('empty_trace')}</div>`;
            }
            let html = `
                <table class="source-table">
                    <thead>
                        <tr>
                            <th style="width:30px; text-align:center;">#</th>
                            <th style="width:55px;">${t('col_plant')}</th>
                            <th style="min-width:180px;">${t('col_aju_no')}</th>
                            <th style="width:75px; text-align:center;">${t('col_bc_type')}</th>
                            <th style="width:105px;">${t('col_reg_no')}</th>
                            <th style="width:85px;">${t('col_reg_date')}</th>
                            <th style="width:110px; text-align:right;">${t('col_qty_used')}</th>
                            <th style="width:50px; text-align:center;">${t('col_unit')}</th>
                        </tr>
                    </thead>
                    <tbody>
            `;
            rows.forEach((r, idx) => {
                const qtyFormatted = Number(r.qty_use || 0).toLocaleString(currentLang === 'id' ? 'id-ID' : 'en-US', {maximumFractionDigits: 4});
                const bcBadge = `<span class="badge badge-purple">${escapeHtml(r.jenis_bc || '-')}</span>`;
                html += `
                    <tr>
                        <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                        <td><span class="stat-plant">${escapeHtml(r.cmp_id || '-')}</span></td>
                        <td style="font-family:'JetBrains Mono',monospace; font-size:9px;">${escapeHtml(r.nomor_aju || '-')}</td>
                        <td style="text-align:center;">${bcBadge}</td>
                        <td style="font-family:'JetBrains Mono',monospace;">${escapeHtml(r.no_daftar || '-')}</td>
                        <td>${escapeHtml(r.tgl_daftar || '-')}</td>
                        <td style="text-align:right; font-family:'JetBrains Mono',monospace; font-weight:700;">${qtyFormatted}</td>
                        <td style="text-align:center;"><span class="badge">${escapeHtml(r.sat || '-')}</span></td>
                    </tr>
                `;
            });
            html += '</tbody></table>';
            return html;
        }

        // Eksekusi Single Harmonisasi
        function quickExecuteSingle(clusterId) {
            const cluster = allClusters.find(c => c.cluster_id === clusterId);
            if (!cluster) return;

            const recSelect = document.getElementById(`rec_select_${clusterId}`);
            const targetCode = recSelect ? recSelect.value : cluster.rekomendasi_kode;
            const oldCodes = cluster.items.map(it => it.kode_barang).filter(k => k !== targetCode);

            if (oldCodes.length === 0) {
                Swal.fire('Info', currentLang === 'id' ? 'Tidak ada kode lain yang perlu diselaraskan ke target ini.' : 'All variant codes in this cluster are already consolidated.', 'info');
                return;
            }

            const plant = document.getElementById('filterPlant').value;

            Swal.fire({
                title: t('swal_single_confirm_title'),
                html: t('swal_single_confirm_html', {count: oldCodes.length, target: escapeHtml(targetCode)}),
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: t('swal_single_confirm_btn'),
                cancelButtonText: t('swal_single_cancel_btn'),
                confirmButtonColor: '#1890ff'
            }).then((result) => {
                if (result.isConfirmed) {
                    executeHarmonize({
                        cluster_id: clusterId,
                        target_code: targetCode,
                        old_codes: oldCodes,
                        plant: plant
                    });
                }
            });
        }

        async function executeHarmonize(data) {
            closePreviewModal();

            Swal.fire({
                title: currentLang === 'id' ? 'Sedang Memperbarui Data...' : 'Harmonizing Data...',
                html: t('swal_single_progress', {target: escapeHtml(data.target_code)}),
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });

            try {
                const formData = new FormData();
                formData.append('target_code', data.target_code);
                formData.append('old_codes', JSON.stringify(data.old_codes));
                formData.append('cmp_id', data.plant);

                const res = await fetch('material_similarity.php?action=execute_update', {
                    method: 'POST',
                    body: formData
                });
                const json = await res.json();

                if (json.status === 'OK') {
                    Swal.fire({
                        title: t('swal_single_success_title'),
                        html: `${json.message}<br><br><small style="font-family:monospace; color:#52c41a;">1ab2: ${json.log.bc_1ab2} | Issue: ${json.log.bc_issue_dtl} | SO: ${json.log.bc_so0} | Trace: ${json.log.bc_ceisa_tracebb}</small>`,
                        icon: 'success'
                    }).then(() => {
                        loadClusters();
                    });
                } else {
                    Swal.fire(t('swal_single_failed_title'), json.message, 'error');
                }
            } catch (e) {
                Swal.fire('Error', e.message, 'error');
            }
        }

        // Batch Harmonisasi
        function triggerBatchHarmonize() {
            const checkedBoxes = Array.from(document.querySelectorAll('.cluster-cb:checked'));
            if (checkedBoxes.length === 0) return;

            const selectedClusters = [];
            let hasMismatch = false;

            checkedBoxes.forEach(cb => {
                const cId = cb.getAttribute('data-cluster-id');
                const cluster = allClusters.find(c => c.cluster_id === cId);
                if (cluster) {
                    if (cluster.unit_status === 'MISMATCH') hasMismatch = true;
                    const recSelect = document.getElementById(`rec_select_${cId}`);
                    const targetCode = recSelect ? recSelect.value : cluster.rekomendasi_kode;
                    const oldCodes = cluster.items.map(it => it.kode_barang).filter(k => k !== targetCode);
                    if (oldCodes.length > 0) {
                        selectedClusters.push({
                            cluster_id: cId,
                            target_code: targetCode,
                            old_codes: oldCodes
                        });
                    }
                }
            });

            if (selectedClusters.length === 0) {
                Swal.fire('Info', currentLang === 'id' ? 'Tidak ada kode lama yang perlu diselaraskan pada kelompok terpilih.' : 'No variant codes need harmonization in the selected clusters.', 'info');
                return;
            }

            let warningText = hasMismatch ? t('swal_batch_warning_mismatch') : '';

            Swal.fire({
                title: t('swal_batch_confirm_title'),
                html: t('swal_batch_confirm_html', {count: selectedClusters.length, warning: warningText}),
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: t('swal_batch_confirm_btn'),
                cancelButtonText: t('swal_batch_cancel_btn'),
                confirmButtonColor: '#722ed1'
            }).then(async (result) => {
                if (result.isConfirmed) {
                    Swal.fire({
                        title: t('swal_batch_progress_title'),
                        html: t('swal_batch_progress_text'),
                        allowOutsideClick: false,
                        didOpen: () => Swal.showLoading()
                    });

                    try {
                        const plant = document.getElementById('filterPlant').value;
                        const formData = new FormData();
                        formData.append('batch_data', JSON.stringify(selectedClusters));
                        formData.append('cmp_id', plant);

                        const res = await fetch('material_similarity.php?action=batch_harmonize', {
                            method: 'POST',
                            body: formData
                        });
                        const json = await res.json();

                        if (json.status === 'OK') {
                            Swal.fire({
                                title: t('swal_batch_success_title'),
                                html: json.message,
                                icon: 'success'
                            }).then(() => {
                                loadClusters();
                            });
                        } else {
                            Swal.fire('Failed', json.message, 'error');
                        }
                    } catch (err) {
                        Swal.fire('Error', err.message, 'error');
                    }
                }
            });
        }

        // =========================================================================
        // PROSES ALL OTOMATIS (MASSAL OTOMATIS)
        // =========================================================================
        async function triggerProcessAllAutomatic() {
            if (!filteredClusters || filteredClusters.length === 0) {
                Swal.fire('Info', currentLang === 'id' ? 'Tidak ada data kelompok kode barang untuk diproses.' : 'No item clusters available to process.', 'info');
                return;
            }

            const candidates = filteredClusters.filter(c => {
                const recCode = c.rekomendasi_kode;
                return c.items.some(it => it.kode_barang !== recCode);
            });

            if (candidates.length === 0) {
                Swal.fire('Info', currentLang === 'id' ? 'Seluruh kelompok yang tampil saat ini sudah selaras (tidak ada varian yang perlu dilebur).' : 'All clusters currently displayed are already harmonized.', 'info');
                return;
            }

            const safeCandidates = candidates.filter(c => c.unit_status === 'MATCH');
            const totalSafeTx = safeCandidates.reduce((sum, c) => sum + (c.items.reduce((s2, it) => s2 + (it.kode_barang !== c.rekomendasi_kode ? (it.total_tx || 0) : 0), 0)), 0);
            const totalAllTx = candidates.reduce((sum, c) => sum + (c.items.reduce((s2, it) => s2 + (it.kode_barang !== c.rekomendasi_kode ? (it.total_tx || 0) : 0), 0)), 0);
            const plant = document.getElementById('filterPlant').value;

            const { value: selectedScope } = await Swal.fire({
                title: t('swal_auto_all_title'),
                html: `
                    <div style="text-align:left; font-size:11px; line-height:1.5;">
                        <div style="background:rgba(114,46,209,0.08); border:1px solid #d3adf7; border-radius:6px; padding:10px; margin-bottom:12px;">
                            <div style="font-weight:700; color:#531dab; margin-bottom:4px; font-size:11.5px;">
                                <i class="fa-solid fa-wand-magic-sparkles"></i> ${t('page_title')}
                            </div>
                            <div>${t('swal_auto_all_desc')}</div>
                            <div style="margin-top:6px; font-weight:700; color:#52c41a;">
                                <i class="fa-solid fa-shield-halved"></i> ${t('swal_auto_all_note_history')}
                            </div>
                        </div>

                        <div style="margin-bottom:8px; font-weight:700; color:var(--text-heading);">${t('swal_auto_all_scope_title')}</div>
                        
                        <div style="background:var(--bg-card); border:1px solid var(--border-color); border-radius:6px; padding:8px 12px; margin-bottom:8px;">
                            <label style="display:flex; align-items:flex-start; gap:8px; cursor:pointer;">
                                <input type="radio" name="auto_scope" id="scopeSafe" value="SAFE" checked style="margin-top:3px;">
                                <div>
                                    <b style="color:#52c41a;"><i class="fa-solid fa-circle-check"></i> ${t('swal_auto_all_scope_safe')}</b>
                                    <div style="font-size:10px; color:var(--text-muted); margin-top:2px;">
                                        ${t('swal_auto_all_scope_safe_sub', {clusters: safeCandidates.length, tx: formatNum(totalSafeTx)})}
                                    </div>
                                </div>
                            </label>
                        </div>

                        <div style="background:var(--bg-card); border:1px solid var(--border-color); border-radius:6px; padding:8px 12px;">
                            <label style="display:flex; align-items:flex-start; gap:8px; cursor:pointer;">
                                <input type="radio" name="auto_scope" id="scopeAll" value="ALL" style="margin-top:3px;">
                                <div>
                                    <b style="color:#d46b08;"><i class="fa-solid fa-triangle-exclamation"></i> ${t('swal_auto_all_scope_all', {clusters: candidates.length})}</b>
                                    <div style="font-size:10px; color:var(--text-muted); margin-top:2px;">
                                        ${t('swal_auto_all_scope_all_sub', {tx: formatNum(totalAllTx)})}
                                    </div>
                                </div>
                            </label>
                        </div>
                    </div>
                `,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: `<i class="fa-solid fa-bolt"></i> ${t('swal_auto_all_btn_exec')}`,
                cancelButtonText: t('swal_auto_all_cancel_btn'),
                confirmButtonColor: '#722ed1',
                width: 600,
                preConfirm: () => {
                    const elSafe = document.getElementById('scopeSafe');
                    return (elSafe && elSafe.checked) ? 'SAFE' : 'ALL';
                }
            });

            if (!selectedScope) return;

            const targetClusters = (selectedScope === 'SAFE') ? safeCandidates : candidates;
            if (targetClusters.length === 0) {
                Swal.fire('Info', currentLang === 'id' ? 'Tidak ada data pada opsi cakupan yang dipilih.' : 'No data in the selected scope.', 'info');
                return;
            }

            const batchList = targetClusters.map(c => {
                const recSelect = document.getElementById(`rec_select_${c.cluster_id}`);
                const targetCode = recSelect ? recSelect.value : c.rekomendasi_kode;
                const oldCodes = c.items.map(it => it.kode_barang).filter(k => k !== targetCode);
                return {
                    cluster_id: c.cluster_id,
                    target_code: targetCode,
                    old_codes: oldCodes
                };
            }).filter(b => b.old_codes.length > 0);

            Swal.fire({
                title: t('swal_auto_all_progress_title'),
                html: `${t('swal_auto_all_progress_text', {total: batchList.length})}<br><br><i class="fa-solid fa-spinner fa-spin fa-2x" style="color:#722ed1;"></i>`,
                allowOutsideClick: false,
                allowEscapeKey: false,
                showConfirmButton: false
            });

            const chunkSize = 50;
            let successTotal = 0;
            let txTotal = 0;
            let errorMsgs = [];

            for (let i = 0; i < batchList.length; i += chunkSize) {
                const chunk = batchList.slice(i, i + chunkSize);
                try {
                    const formData = new FormData();
                    formData.append('batch_data', JSON.stringify(chunk));
                    formData.append('cmp_id', plant);

                    const res = await fetch('material_similarity.php?action=batch_harmonize', {
                        method: 'POST',
                        body: formData
                    });
                    const json = await res.json();
                    if (json.status === 'OK') {
                        successTotal += (json.success_count || chunk.length);
                        txTotal += (json.total_updated || 0);
                    } else {
                        errorMsgs.push(json.message);
                    }
                } catch (err) {
                    errorMsgs.push(err.message);
                }
            }

            if (errorMsgs.length === 0) {
                Swal.fire({
                    title: t('swal_auto_all_success_title'),
                    html: `
                        <div style="font-size:12px; line-height:1.6; text-align:left;">
                            <div style="color:#52c41a; font-weight:700; margin-bottom:8px;">
                                <i class="fa-solid fa-circle-check"></i> ${t('swal_auto_all_success_title')}
                            </div>
                            ${t('swal_auto_all_success_text', {clusters: formatNum(successTotal), tx: formatNum(txTotal)})}
                        </div>
                    `,
                    icon: 'success'
                }).then(() => {
                    loadClusters();
                });
            } else {
                Swal.fire({
                    title: t('swal_auto_all_partial_title'),
                    html: `Processed <b>${successTotal} clusters</b> (${formatNum(txTotal)} transactions).<br><br><small style="color:red;">Errors: ${errorMsgs.slice(0, 3).join(', ')}</small>`,
                    icon: 'warning'
                }).then(() => {
                    loadClusters();
                });
            }
        }

        // Export to Excel
        function exportClustersToExcel() {
            if (typeof XLSX === 'undefined') {
                Swal.fire({
                    title: 'Loading Excel Library...',
                    text: currentLang === 'id' ? 'Pustaka Excel sedang dimuat, silakan coba 2 detik lagi.' : 'Excel library is loading, please try again in 2 seconds.',
                    icon: 'info'
                });
                return;
            }

            if (!filteredClusters || filteredClusters.length === 0) {
                Swal.fire('Info', currentLang === 'id' ? 'Tidak ada data untuk diekspor.' : 'No data to export.', 'info');
                return;
            }

            Swal.fire({
                title: currentLang === 'id' ? 'Menyiapkan Ekspor Excel...' : 'Preparing Excel Export...',
                html: '<i class="fa-solid fa-spinner fa-spin fa-2x" style="color:#52c41a;"></i><br><br><span style="font-size:12px; color:var(--text-muted);">' + 
                      (currentLang === 'id' ? 'Menyusun baris data varian...' : 'Compiling variant rows...') + '</span>',
                allowOutsideClick: false,
                showConfirmButton: false,
                timer: 1200
            });

            setTimeout(() => {
                try {
                    const dataRows = [];
                    filteredClusters.forEach((c, idx) => {
                        (c.items || []).forEach(it => {
                            const rowObj = {};
                            rowObj[t('excel_col_cluster_no')] = idx + 1;
                            rowObj[t('excel_col_cluster_type')] = (c.match_type === 'SUFFIX_VARIANT') ? t('badge_suffix') : t('badge_same_desc');
                            rowObj[t('excel_col_item_desc')] = c.common_uraian || '';
                            rowObj[t('excel_col_actual_code')] = it.kode_barang || '';
                            rowObj[t('excel_col_rec_code')] = c.rekomendasi_kode || '';
                            rowObj[t('excel_col_status')] = (it.kode_barang === c.rekomendasi_kode) ? t('status_master') : t('status_to_merge');
                            rowObj[t('excel_col_uom')] = it.kode_satuan || '';
                            rowObj[t('excel_col_unit_val')] = c.unit_status === 'MATCH' ? t('unit_match') : t('unit_mismatch');
                            rowObj[t('excel_col_in_winline')] = it.in_winline ? t('yes') : t('no');
                            rowObj[t('excel_col_winline_parent')] = it.winline_parent || '-';
                            rowObj[t('excel_col_winline_desc')] = it.winline_desc || '-';
                            rowObj[t('excel_col_klas')] = it.klas || '';
                            rowObj[t('excel_col_old_history')] = it.old_kode_history || '-';
                            rowObj[t('excel_col_plant')] = it.plants ? it.plants.join(', ') : (it.cmp_id || '');
                            rowObj[t('excel_col_tx_1ab2')] = it.tx_1ab2 || 0;
                            rowObj[t('excel_col_tx_issue')] = it.tx_issue || 0;
                            rowObj[t('excel_col_tx_so')] = it.tx_so0 || 0;
                            rowObj[t('excel_col_tx_trace')] = it.tx_trace || 0;
                            rowObj[t('excel_col_total_tx')] = it.total_tx || 0;
                            dataRows.push(rowObj);
                        });
                    });

                    const ws = XLSX.utils.json_to_sheet(dataRows);
                    ws['!cols'] = [
                        {wch: 10}, {wch: 16}, {wch: 45}, {wch: 22}, {wch: 25},
                        {wch: 16}, {wch: 8},  {wch: 16}, {wch: 14}, {wch: 22},
                        {wch: 35}, {wch: 18}, {wch: 25}, {wch: 18}, {wch: 12},
                        {wch: 12}, {wch: 12}, {wch: 12}, {wch: 14}
                    ];

                    const wb = XLSX.utils.book_new();
                    XLSX.utils.book_append_sheet(wb, ws, t('excel_sheet_name'));

                    const plant = document.getElementById('filterPlant').value;
                    const filename = t('excel_filename', {plant: plant, date: new Date().toISOString().slice(0, 10)});
                    
                    const wbout = XLSX.write(wb, { bookType: 'xlsx', type: 'array' });
                    const blob = new Blob([wbout], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
                    const blobUrl = URL.createObjectURL(blob);
                    
                    const a = document.createElement('a');
                    a.href = blobUrl;
                    a.download = filename;
                    document.body.appendChild(a);
                    a.click();
                    setTimeout(() => {
                        document.body.removeChild(a);
                        URL.revokeObjectURL(blobUrl);
                    }, 500);

                    Swal.fire({
                        title: currentLang === 'id' ? 'Ekspor Berhasil!' : 'Export Successful!',
                        text: (currentLang === 'id' ? 'File Excel berhasil diunduh: ' : 'Excel file downloaded: ') + filename,
                        icon: 'success',
                        timer: 2000,
                        showConfirmButton: false
                    });
                } catch (err) {
                    Swal.fire('Export Error', err.message, 'error');
                }
            }, 300);
        }

        // Sinkronisasi Katalog Winline ERP
        async function syncWinlineKatalog() {
            const confirm = await Swal.fire({
                title: t('swal_sync_title'),
                html: `<div style="font-size:12px; line-height:1.5; text-align:left;">${t('swal_sync_text')}</div>`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#08979c',
                confirmButtonText: `<i class="fa-solid fa-arrows-rotate"></i> ${t('swal_sync_confirm')}`,
                cancelButtonText: t('swal_sync_cancel')
            });

            if (!confirm.isConfirmed) return;

            Swal.fire({
                title: t('swal_sync_progress_title'),
                html: `<i class="fa-solid fa-spinner fa-spin fa-2x" style="color:#08979c;"></i><br><br><span style="font-size:12px; color:var(--text-muted);">${t('swal_sync_progress_text')}</span>`,
                allowOutsideClick: false,
                showConfirmButton: false
            });

            try {
                const res = await fetch('material_similarity.php?action=sync_winline&_t=' + Date.now());
                const json = await res.json();
                if (json.status === 'OK') {
                    Swal.fire({
                        title: t('swal_sync_success_title'),
                        html: `<div style="font-size:12px; line-height:1.5;">${escapeHtml(json.message)}</div>`,
                        icon: 'success'
                    }).then(() => {
                        loadClusters();
                    });
                } else {
                    Swal.fire(t('swal_sync_error_title'), json.message, 'error');
                }
            } catch (err) {
                Swal.fire('Error', err.message, 'error');
            }
        }

        function escapeHtml(text) {
            if (!text) return '';
            return String(text)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        // Close modals on Escape key
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                closePreviewModal();
                closeSourceModal();
            }
        });

        // Sync Theme & Language with Parent frame
        window.addEventListener('message', (e) => {
            if (e.data && e.data.theme) {
                document.documentElement.setAttribute('data-theme', e.data.theme);
            }
            if (e.data && e.data.type === 'CEISA_LANG_CHANGE') {
                if (['en', 'id'].includes(e.data.lang) && e.data.lang !== currentLang) {
                    setLanguage(e.data.lang);
                }
            }
        });

        // Sync across browser tabs
        window.addEventListener('storage', (e) => {
            if (e.key === 'ceisa_similarity_lang' || e.key === 'ceisa_app_lang') {
                if (['en', 'id'].includes(e.newValue) && e.newValue !== currentLang) {
                    setLanguage(e.newValue);
                }
            }
        });

        window.onload = function() {
            setLanguage(currentLang);
            loadClusters();
        };

        // =========================================================================
        // JAVASCRIPT CONTEXT MENU KLASIFIKASI & QUICK EDIT MODAL
        // =========================================================================
        let activeKlasClusterId = null;

        function openKlasContextMenu(e, clusterId) {
            e.preventDefault();
            e.stopPropagation();
            activeKlasClusterId = clusterId;

            const cluster = allClusters.find(c => c.cluster_id === clusterId);
            if (!cluster) return;

            const menu = document.getElementById('klasContextMenu');
            if (!menu) return;

            const header = document.getElementById('klasCtxHeader');
            if (header) {
                header.innerHTML = `<i class="fa-solid fa-tags" style="color:var(--primary);"></i> KLAS: ${escapeHtml(cluster.base_code)}`;
            }

            document.getElementById('lblCtxEditKlas').innerText = t('ctx_edit_klas');
            document.getElementById('lblCtxDedicatedKlas').innerText = t('ctx_open_klas_page');
            document.getElementById('lblCtxCopyInfo').innerText = t('ctx_copy_info');

            menu.style.display = 'block';

            let posX = e.pageX;
            let posY = e.pageY;
            const menuWidth = menu.offsetWidth || 215;
            const menuHeight = menu.offsetHeight || 150;
            const windowWidth = window.innerWidth + window.scrollX;
            const windowHeight = window.innerHeight + window.scrollY;

            if (posX + menuWidth > windowWidth) {
                posX = windowWidth - menuWidth - 10;
            }
            if (posY + menuHeight > windowHeight) {
                posY = windowHeight - menuHeight - 10;
            }

            menu.style.left = posX + 'px';
            menu.style.top = posY + 'px';
        }

        function openRowKlasContextMenu(e, clusterId) {
            if (e.target.closest('button') || e.target.closest('select') || e.target.closest('input') || e.target.closest('a')) {
                return;
            }
            openKlasContextMenu(e, clusterId);
        }

        function closeKlasContextMenu() {
            const menu = document.getElementById('klasContextMenu');
            if (menu) menu.style.display = 'none';
        }

        document.addEventListener('click', function(e) {
            if (!e.target.closest('#klasContextMenu')) {
                closeKlasContextMenu();
            }
        });
        window.addEventListener('resize', closeKlasContextMenu);
        window.addEventListener('scroll', closeKlasContextMenu, true);

        function triggerQuickEditFromContext() {
            const cid = activeKlasClusterId;
            closeKlasContextMenu();
            if (cid) openQuickEditKlasModal(cid);
        }

        function triggerOpenDedicatedKlasFromContext() {
            const cid = activeKlasClusterId;
            closeKlasContextMenu();
            if (!cid) return;
            const cluster = allClusters.find(c => c.cluster_id === cid);
            if (cluster) {
                openDedicatedKlasCorrector(cluster.base_code);
            }
        }

        function triggerCopyCodeFromContext() {
            const cid = activeKlasClusterId;
            closeKlasContextMenu();
            if (!cid) return;
            const cluster = allClusters.find(c => c.cluster_id === cid);
            if (!cluster) return;
            const textToCopy = `${cluster.base_code}\t${cluster.common_uraian}\t${(cluster.klas_list || []).join(', ')}`;
            navigator.clipboard.writeText(textToCopy).then(() => {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: t('copied_clipboard', {code: cluster.base_code}),
                    showConfirmButton: false,
                    timer: 2000
                });
            });
        }

        function openQuickEditKlasModal(clusterId) {
            closeKlasContextMenu();
            const cluster = allClusters.find(c => c.cluster_id === clusterId);
            if (!cluster) return;

            const allCodes = cluster.items.map(it => it.kode_barang);
            const codesBadgeHtml = allCodes.map(cd => `<span style="font-family:'JetBrains Mono',monospace; background:rgba(24,144,255,0.08); border:1px solid rgba(24,144,255,0.25); border-radius:3px; padding:2px 6px; margin:2px; display:inline-block; font-size:10px; font-weight:600; color:#0050b3;">${escapeHtml(cd)}</span>`).join(' ');

            const curKlasBadges = (cluster.klas_list && cluster.klas_list.length > 0) ? cluster.klas_list.map(k => {
                let cls = 'badge-blue';
                const lk = k.toLowerCase();
                if (lk.includes('raw')) cls = 'badge-blue';
                else if (lk.includes('part') || lk.includes('mach')) cls = 'badge-purple';
                else if (lk.includes('finish')) cls = 'badge-green';
                else if (lk.includes('equip') || lk.includes('fact')) cls = 'badge-orange';
                else if (lk.includes('tool')) cls = 'badge-blue';
                return `<span class="badge ${cls}" style="display:inline-block; font-size:9.5px; margin:2px;">${escapeHtml(k)}</span>`;
            }).join(' ') : '<span style="color:var(--text-muted);">-</span>';

            const standardKlasList = [
                'Raw Materials',
                'Finished Goods',
                'Work In Progress',
                'Capital Goods',
                'Wastes',
                'Sparepart',
                'Tools',
                'Factory Equipment',
                'Consumables'
            ];

            const currentPrimary = cluster.klas_list && cluster.klas_list[0] ? cluster.klas_list[0] : 'Raw Materials';

            let selectOptions = standardKlasList.map(k => {
                const isSel = (k.toLowerCase() === currentPrimary.toLowerCase()) ? 'selected' : '';
                return `<option value="${escapeHtml(k)}" ${isSel}>${escapeHtml(k)}</option>`;
            }).join('');

            Swal.fire({
                title: `<div style="font-size:13.5px; font-weight:700; color:var(--text-heading); display:flex; align-items:center; gap:6px;"><i class="fa-solid fa-shapes" style="color:#1890ff; font-size:13px;"></i> ${t('modal_edit_klas_title')}</div>`,
                width: 440,
                customClass: {
                    popup: 'swal-modal-compact',
                    title: 'swal-title-compact',
                    htmlContainer: 'swal-html-compact',
                    actions: 'swal-actions-compact',
                    confirmButton: 'ant-btn ant-btn-primary',
                    cancelButton: 'ant-btn'
                },
                buttonsStyling: false,
                html: `
                    <div style="text-align:left; font-size:11px; line-height:1.5;">
                        <div style="background:rgba(24,144,255,0.06); border:1px solid rgba(24,144,255,0.25); border-radius:6px; padding:8px 10px; margin-bottom:10px;">
                            <div style="font-weight:700; color:var(--text-heading); font-size:11px; margin-bottom:3px; word-break:break-word;">
                                ${escapeHtml(cluster.common_uraian)}
                            </div>
                            <div style="margin-top:4px;">
                                <span style="color:var(--text-muted); font-size:9.5px;">${t('lbl_affected_codes')}</span>
                                <div style="margin-top:2px; display:flex; flex-wrap:wrap; gap:3px;">${codesBadgeHtml}</div>
                            </div>
                            <div style="margin-top:6px; display:flex; align-items:center; gap:6px;">
                                <span style="color:var(--text-muted); font-size:9.5px;">${t('lbl_current_klas')}</span>
                                <div>${curKlasBadges}</div>
                            </div>
                        </div>

                        <div style="margin-bottom:10px;">
                            <label style="font-weight:600; color:var(--text-heading); display:block; margin-bottom:3px; font-size:10.5px;">
                                ${t('lbl_new_klas')}
                            </label>
                            <select id="swalEditNewKlas" class="form-control" style="width:100%; height:29px; font-size:11px; font-weight:600; margin:0; padding:0 8px; border-radius:4px;">
                                ${selectOptions}
                            </select>
                        </div>

                        <div style="background:var(--bg-card); border:1px solid var(--border-color); border-radius:5px; padding:6px 9px; margin-bottom:8px;">
                            <label style="display:flex; align-items:flex-start; gap:6px; cursor:pointer; margin:0; user-select:none;">
                                <input type="checkbox" id="swalSyncTx" checked style="margin-top:2px; cursor:pointer; width:13px; height:13px; accent-color:#1890ff;">
                                <div>
                                    <div style="font-weight:600; color:var(--text-heading); font-size:10px;">${t('lbl_sync_tx')}</div>
                                    <div style="font-size:9px; color:var(--text-muted);">${t('desc_sync_tx')}</div>
                                </div>
                            </label>
                        </div>

                        <div style="text-align:right;">
                            <a href="javascript:void(0)" onclick="Swal.close(); openDedicatedKlasCorrector('${escapeHtml(cluster.base_code)}')" style="font-size:9.5px; color:#1890ff; text-decoration:none;">
                                <i class="fa-solid fa-arrow-up-right-from-square"></i> ${t('link_open_dedicated_klas')}
                            </a>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: `<i class="fa-solid fa-floppy-disk"></i> ${t('btn_save_klas')}`,
                cancelButtonText: `<i class="fa-solid fa-xmark"></i> ${t('btn_cancel')}`,
                focusConfirm: false,
                preConfirm: () => {
                    const newKlas = document.getElementById('swalEditNewKlas').value;
                    const syncTx = document.getElementById('swalSyncTx').checked ? 1 : 0;
                    if (!newKlas) {
                        Swal.showValidationMessage('Klasifikasi baru harus dipilih.');
                        return false;
                    }
                    return { newKlas, syncTx };
                }
            }).then(async (result) => {
                if (!result.isConfirmed) return;
                const { newKlas, syncTx } = result.value;

                Swal.fire({
                    title: t('loading_saving_klas'),
                    text: t('loading_saving_klas_desc'),
                    allowOutsideClick: false,
                    didOpen: () => { Swal.showLoading(); }
                });

                try {
                    const formData = new FormData();
                    formData.append('action', 'quick_edit_klas');
                    formData.append('cluster_id', clusterId);
                    formData.append('codes', JSON.stringify(allCodes));
                    formData.append('new_klas', newKlas);
                    formData.append('sync_tx', syncTx);
                    formData.append('uraian', cluster.common_uraian);

                    const res = await fetch('material_similarity.php', {
                        method: 'POST',
                        body: formData
                    });
                    const json = await res.json();

                    if (json.status === 'OK') {
                        // Perbarui data memori cluster secara langsung
                        cluster.klas_list = [newKlas];
                        cluster.items.forEach(it => {
                            it.klas = newKlas;
                        });

                        // Re-render tabel seketika tanpa refresh halaman
                        renderTable();

                        Swal.fire({
                            icon: 'success',
                            title: t('swal_klas_saved'),
                            html: `${json.message}<br><small style="font-family:monospace; color:#52c41a;">bc_material: ${json.affected_mat || 0} | bc_1ab2: ${json.affected_1ab2 || 0} | Issue: ${json.affected_issue || 0}</small>`,
                            timer: 3500
                        });
                    } else {
                        Swal.fire('Error', json.message || 'Gagal menyimpan perubahan KLAS.', 'error');
                    }
                } catch (err) {
                    Swal.fire('Error', 'Koneksi gagal: ' + err.message, 'error');
                }
            });
        }

        // =========================================================================
        // HARMONIZATION AUDIT LOG MODAL & EXCEL EXPORT
        // =========================================================================
        let rawHarmonizeLogs = [];

        function openHarmonizeLogModal() {
            const modal = document.getElementById('harmonizeLogModalMask');
            if (modal) {
                modal.style.display = 'flex';
                loadHarmonizeLog();
            }
        }

        function closeHarmonizeLogModal() {
            const modal = document.getElementById('harmonizeLogModalMask');
            if (modal) modal.style.display = 'none';
        }

        async function loadHarmonizeLog() {
            const tbody = document.getElementById('harmonizeLogTableBody');
            const searchInput = document.getElementById('logSearchInput');
            const q = searchInput ? searchInput.value.trim() : '';

            if (tbody) {
                tbody.innerHTML = `<tr><td colspan="9" style="text-align:center; padding:30px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> ${t('log_loading')}</td></tr>`;
            }

            try {
                const res = await fetch(`material_similarity.php?action=get_harmonize_log&q=${encodeURIComponent(q)}&_t=${Date.now()}`);
                const json = await res.json();
                if (json.status === 'OK') {
                    rawHarmonizeLogs = json.data || [];
                    renderHarmonizeLogTable(rawHarmonizeLogs);
                } else {
                    if (tbody) {
                        tbody.innerHTML = `<tr><td colspan="9" style="text-align:center; padding:20px; color:#dc2626;">Gagal memuat log: ${escapeHtml(json.message || 'Terjadi kesalahan')}</td></tr>`;
                    }
                }
            } catch (err) {
                if (tbody) {
                    tbody.innerHTML = `<tr><td colspan="9" style="text-align:center; padding:20px; color:#dc2626;">Koneksi gagal: ${escapeHtml(err.message)}</td></tr>`;
                }
            }
        }

        function renderHarmonizeLogTable(logs) {
            const tbody = document.getElementById('harmonizeLogTableBody');
            const cntSpan = document.getElementById('logModalTotalCount');
            if (cntSpan) cntSpan.textContent = formatNum(logs.length);

            if (!tbody) return;

            if (!logs || logs.length === 0) {
                tbody.innerHTML = `<tr><td colspan="9" style="text-align:center; padding:30px; color:var(--text-muted);"><i class="fa-solid fa-inbox" style="font-size:24px; margin-bottom:8px; display:block; opacity:0.5;"></i> ${t('log_empty')}</td></tr>`;
                return;
            }

            let html = '';
            logs.forEach((item, idx) => {
                let affectedBadges = '';
                try {
                    const aff = typeof item.affected_tables === 'string' ? JSON.parse(item.affected_tables) : (item.affected_tables || {});
                    const badges = [];
                    for (const tbl in aff) {
                        const cnt = aff[tbl];
                        if (cnt > 0) {
                            let badgeCls = 'badge-blue';
                            if (tbl.includes('issue')) badgeCls = 'badge-green';
                            else if (tbl.includes('so')) badgeCls = 'badge-orange';
                            else if (tbl.includes('trace')) badgeCls = 'badge-purple';
                            else if (tbl.includes('cleaned')) badgeCls = 'badge-non-winline';
                            badges.push(`<span class="badge ${badgeCls}" style="margin:2px 3px 2px 0;">${escapeHtml(tbl)}: <b>${formatNum(cnt)}</b></span>`);
                        }
                    }
                    affectedBadges = badges.length > 0 ? badges.join('') : '<span style="color:var(--text-muted);">-</span>';
                } catch (e) {
                    affectedBadges = `<span style="font-size:9px; color:var(--text-muted);">${escapeHtml(item.affected_tables || '-')}</span>`;
                }

                const oldCodesList = (item.old_codes || '').split(',').map(c => c.trim()).filter(Boolean);
                const oldCodesBadges = oldCodesList.map(c => `<span class="badge badge-purple" style="font-family:'JetBrains Mono',monospace; margin:1px 2px;">${escapeHtml(c)}</span>`).join(' ');

                const isReverted = (item.status === 'REVERTED');
                let actionBtn = '';
                if (isReverted) {
                    actionBtn = `<span class="badge badge-secondary" style="font-size:9px; padding:2px 5px;" title="Telah di-recover oleh ${escapeHtml(item.reverted_by || '')} (${escapeHtml(item.reverted_at || '')})"><i class="fa-solid fa-check"></i> Reverted</span>`;
                } else {
                    actionBtn = `
                        <button type="button" class="ant-btn ant-btn-sm" style="color:#0284c7; border-color:#0284c7; padding:1px 6px; font-size:9.5px; font-weight:700;" onclick="executeRecoverLog(${item.id}, '${escapeHtml(item.target_code)}', '${escapeHtml(item.old_codes || '')}')" title="Klik atau Klik Kanan untuk Recover / Batalkan Harmonisasi">
                            <i class="fa-solid fa-rotate-left"></i> Recover
                        </button>
                    `;
                }

                html += `
                    <tr id="log_row_${item.id}" 
                        oncontextmenu="openLogRowContextMenu(event, ${item.id}, '${escapeHtml(item.target_code)}', '${escapeHtml(item.old_codes || '')}', '${escapeHtml(item.status || '')}')"
                        style="cursor:context-menu; ${isReverted ? 'opacity:0.65; background:rgba(0,0,0,0.02);' : ''}">
                        <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                        <td style="font-size:9.5px; white-space:nowrap; font-family:'JetBrains Mono',monospace;">
                            <i class="fa-regular fa-clock" style="color:var(--text-muted); margin-right:3px;"></i>${escapeHtml(item.created_at || '-')}
                        </td>
                        <td style="text-align:center;">
                            <span class="stat-pill" style="font-weight:700; padding:1px 6px;">${escapeHtml(item.cmp_id || 'ALL')}</span>
                        </td>
                        <td style="font-family:'JetBrains Mono',monospace; font-weight:700; color:var(--primary);">
                            <i class="fa-solid fa-cube" style="font-size:9px; margin-right:4px;"></i>${escapeHtml(item.target_code)}
                        </td>
                        <td>${oldCodesBadges}</td>
                        <td style="font-size:10px; max-width:260px; line-height:1.3;">${escapeHtml(item.uraian || '-')}</td>
                        <td>${affectedBadges}</td>
                        <td style="text-align:right; font-weight:700; font-family:'JetBrains Mono',monospace; color:var(--success);">
                            ${formatNum(item.total_affected_rows)}
                        </td>
                        <td style="font-size:9.5px; line-height:1.3;">
                            <div style="font-weight:600;"><i class="fa-solid fa-user" style="font-size:9px; color:var(--text-muted);"></i> ${escapeHtml(item.changed_by)}</div>
                            <div style="font-size:9px; color:var(--text-muted); font-family:'JetBrains Mono',monospace;">${escapeHtml(item.user_ip || '-')}</div>
                        </td>
                        <td style="text-align:center; white-space:nowrap;">
                            ${actionBtn}
                        </td>
                    </tr>
                `;
            });

            tbody.innerHTML = html;
        }

        function exportHarmonizeLogToExcel() {
            if (typeof XLSX === 'undefined') {
                Swal.fire('Error', 'Pustaka SheetJS belum selesai dimuat.', 'error');
                return;
            }
            if (!rawHarmonizeLogs || rawHarmonizeLogs.length === 0) {
                Swal.fire('Info', 'Tidak ada riwayat audit log untuk diekspor.', 'info');
                return;
            }

            const exportData = rawHarmonizeLogs.map((item, idx) => {
                let affectedSummary = '';
                try {
                    const aff = typeof item.affected_tables === 'string' ? JSON.parse(item.affected_tables) : (item.affected_tables || {});
                    const parts = [];
                    for (const tbl in aff) {
                        if (aff[tbl] > 0) parts.push(`${tbl}: ${aff[tbl]}`);
                    }
                    affectedSummary = parts.join('; ');
                } catch (e) {
                    affectedSummary = item.affected_tables || '';
                }

                return {
                    'No': idx + 1,
                    'Waktu Eksekusi': item.created_at,
                    'Plant': item.cmp_id,
                    'Cluster ID': item.cluster_id || '-',
                    'Target Kode Standar': item.target_code,
                    'Kode Lama (Dilebur)': item.old_codes,
                    'Uraian Barang': item.uraian || '-',
                    'Rincian Tabel Terdampak': affectedSummary,
                    'Total Baris Transaksi Diperbarui': Number(item.total_affected_rows || 0),
                    'Dieksekusi Oleh': item.changed_by,
                    'IP Address': item.user_ip || '-'
                };
            });

            const ws = XLSX.utils.json_to_sheet(exportData);
            const wb = XLSX.utils.book_new();
            XLSX.utils.book_append_sheet(wb, ws, "Harmonize_Audit_Log");
            const filename = `Audit_Log_Harmonisasi_Kode_${new Date().toISOString().slice(0, 10)}.xlsx`;
            XLSX.writeFile(wb, filename);
        }

        // =========================================================
        // RECOVER / ROLLBACK LOGIC & CONTEXT MENU
        // =========================================================
        let activeLogContextItem = null;

        function openLogRowContextMenu(e, logId, targetCode, oldCodes, status) {
            e.preventDefault();
            e.stopPropagation();
            activeLogContextItem = { logId, targetCode, oldCodes, status };

            const menu = document.getElementById('logContextMenu');
            if (!menu) return;

            const header = document.getElementById('logCtxHeader');
            if (header) {
                header.innerHTML = `<i class="fa-solid fa-clock-rotate-left" style="color:#0284c7;"></i> LOG #${logId}: ${escapeHtml(targetCode)}`;
            }

            const itemRecover = document.getElementById('lblCtxLogRecover');
            if (itemRecover) {
                if (status === 'REVERTED') {
                    itemRecover.innerHTML = `<span style="text-decoration:line-through; color:var(--text-muted);">Sudah Di-Recover</span>`;
                } else {
                    itemRecover.innerHTML = `Recover / Batalkan Harmonisasi Baris Ini`;
                }
            }

            menu.style.display = 'block';
            const menuW = menu.offsetWidth || 230;
            const menuH = menu.offsetHeight || 140;
            let posX = e.clientX;
            let posY = e.clientY;
            if (posX + menuW > window.innerWidth) posX = window.innerWidth - menuW - 10;
            if (posY + menuH > window.innerHeight) posY = window.innerHeight - menuH - 10;
            menu.style.left = `${posX}px`;
            menu.style.top = `${posY}px`;
        }

        function closeLogContextMenu() {
            const menu = document.getElementById('logContextMenu');
            if (menu) menu.style.display = 'none';
        }

        document.addEventListener('click', function(e) {
            if (!e.target.closest('#logContextMenu')) {
                closeLogContextMenu();
            }
        });
        window.addEventListener('resize', closeLogContextMenu);
        window.addEventListener('scroll', closeLogContextMenu, true);

        function triggerRecoverFromLogContext() {
            const it = activeLogContextItem;
            closeLogContextMenu();
            if (!it) return;
            if (it.status === 'REVERTED') {
                Swal.fire('Info', `Log #${it.logId} untuk target '${it.targetCode}' sudah pernah di-recover sebelumnya.`, 'info');
                return;
            }
            executeRecoverLog(it.logId, it.targetCode, it.oldCodes);
        }

        function triggerCopyLogInfoFromContext() {
            const it = activeLogContextItem;
            closeLogContextMenu();
            if (!it) return;
            const text = `Log ID: ${it.logId} | Target: ${it.targetCode} | Old: ${it.oldCodes}`;
            navigator.clipboard.writeText(text).then(() => {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: 'Informasi log disalin ke clipboard.',
                    showConfirmButton: false,
                    timer: 1500
                });
            });
        }

        async function executeRecoverLog(logId, targetCode, oldCodes) {
            const result = await Swal.fire({
                title: 'Batalkan Harmonisasi (Recover)?',
                html: `Apakah Anda yakin ingin membatalkan (recover) peleburan kode pada log <b>#${logId || 'Spesifik'}</b>?<br><br>
                       <table style="width:100%; font-size:11px; text-align:left; border:1px solid #ddd; border-radius:4px; margin-top:8px;">
                         <tr style="background:#f8fafc;"><td style="padding:6px; font-weight:700; width:130px;">Kode Saat Ini (Target):</td><td style="padding:6px; color:var(--primary); font-family:monospace; font-weight:700;">${escapeHtml(targetCode)}</td></tr>
                         <tr><td style="padding:6px; font-weight:700;">Kode Asal Dipulihkan:</td><td style="padding:6px; color:#722ed1; font-family:monospace; font-weight:700;">${escapeHtml(oldCodes)}</td></tr>
                       </table><br>
                       <div style="font-size:10px; color:var(--text-muted); text-align:left;">
                         <i class="fa-solid fa-triangle-exclamation" style="color:#faad14;"></i> 
                         Sistem akan memulihkan data transaksi (<code>bc_1ab2</code>, <code>bc_issue_dtl</code>, <code>bc_so0</code>) dan membangkitkan kembali master data <code>bc_material</code> asli dari database referensi awal.
                       </div>`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: '<i class="fa-solid fa-rotate-left"></i> Ya, Batalkan &amp; Recover',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#0284c7'
            });

            if (!result.isConfirmed) return;

            Swal.fire({
                title: 'Memproses Pemulihan Data...',
                html: `<i class="fa-solid fa-spinner fa-spin fa-2x" style="color:#0284c7; margin-bottom:10px;"></i><br>
                       Mengembalikan transaksi dan master data dari sumber asli...`,
                allowOutsideClick: false,
                showConfirmButton: false
            });

            try {
                const formData = new URLSearchParams({
                    action: 'recover_harmonize',
                    log_id: logId || 0,
                    target_code: targetCode,
                    old_codes: oldCodes
                });
                const res = await fetch('material_similarity.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: formData.toString()
                });
                const json = await res.json();

                if (json.status === 'OK') {
                    await Swal.fire({
                        icon: 'success',
                        title: 'Recover Berhasil!',
                        html: `${escapeHtml(json.message)}<br><br>
                               <div style="font-size:10.5px; text-align:left; background:rgba(0,0,0,0.03); padding:8px; border-radius:4px; line-height:1.5;">
                                 <b>Baris Dipulihkan:</b><br>
                                 &bull; bc_1ab2: <b>${json.recovered_counts?.bc_1ab2 || 0}</b> baris<br>
                                 &bull; bc_issue_dtl: <b>${json.recovered_counts?.bc_issue_dtl || 0}</b> baris<br>
                                 &bull; bc_so0: <b>${json.recovered_counts?.bc_so0 || 0}</b> baris<br>
                                 &bull; bc_so: <b>${json.recovered_counts?.bc_so || 0}</b> baris<br>
                                 &bull; bc_material: <b>${json.recovered_counts?.bc_material || 0}</b> baris
                               </div>`,
                        confirmButtonColor: '#0284c7'
                    });
                    loadHarmonizeLog();
                    loadClusters();
                } else {
                    Swal.fire('Gagal Recover', json.message || 'Terjadi kesalahan sistem.', 'error');
                }
            } catch (err) {
                Swal.fire('Koneksi Gagal', err.message, 'error');
            }
        }

        async function triggerRecoverClusterFromContext() {
            const cid = activeKlasClusterId;
            closeKlasContextMenu();
            if (!cid) return;
            const cluster = allClusters.find(c => c.cluster_id === cid);
            if (!cluster) return;

            const baseCode = cluster.base_code;

            Swal.fire({
                title: 'Mengecek Riwayat Merge...',
                allowOutsideClick: false,
                didOpen: () => { Swal.showLoading(); }
            });

            try {
                const res = await fetch(`material_similarity.php?action=get_item_merge_info&kode_barang=${encodeURIComponent(baseCode)}&_t=${Date.now()}`);
                const json = await res.json();
                Swal.close();

                if (!json.has_merge || (!json.logs?.length && !json.old_codes_str)) {
                    Swal.fire({
                        icon: 'info',
                        title: 'Tidak Ada Riwayat Merge',
                        text: `Kode '${baseCode}' belum memiliki riwayat peleburan (merge) yang dapat di-recover.`
                    });
                    return;
                }

                const log = json.logs && json.logs.length > 0 ? json.logs[0] : null;
                const oldCodes = log ? log.old_codes : json.old_codes_str;
                const logId = log ? log.id : 0;

                executeRecoverLog(logId, baseCode, oldCodes);

            } catch (err) {
                Swal.fire('Error', err.message, 'error');
            }
        }
    </script>
</body>
</html>
