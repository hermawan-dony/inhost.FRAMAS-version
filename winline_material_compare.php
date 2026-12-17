<?php
/**
 * CEISA 4.0 - Add-on Module: Winline ERP Master Barang Compare & Reconciliation
 * File: winline_material_compare.php
 * 
 * Modul Rekonsiliasi Master Barang Bea Cukai IT Inventory vs Winline ERP:
 * 1. Menampilkan komparasi Kode Barang Master (bc_material) vs Winline (cwldata..t024).
 * 2. Mengidentifikasi Varian Kode Barang yang memiliki Parent Code resmi (c011 != c002) di Winline ERP.
 * 3. Fitur Penyelarasan / Harmonisasi Transaksi Atomik ke Parent Code Winline (c011):
 *    - Mengupdate bc_1ab2, bc_issue_dtl, bc_so0, bc_ceisa_tracebb, bc_1ab2_revisi, bc_material, dll.
 * 4. Deteksi Selisih Uraian / Nama Barang antara IT Inventory dan Winline ERP (c003).
 * 5. Fitur Pencarian Live Winline Explorer & Import Master Barang Baru ke bc_material.
 * 6. Ekspor hasil komparasi ke Excel.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/app_settings_helper.php';
require_once __DIR__ . '/winline_helper.php';

$isAdmin = !empty($_SESSION['is_admin']) || !empty($_SESSION['is_super_admin']) || (isset($_GET['is_admin']) && $_GET['is_admin'] === '1');
$sessionUser = $_SESSION['user_name'] ?? ($_SESSION['user'] ?? 'SYSTEM');
$sessionCmpId = $_SESSION['company_cmp_id'] ?? ($_SESSION['cmp_id'] ?? 'FRM-1');

$reqCmp = trim($_REQUEST['cmp_id'] ?? $sessionCmpId);
if (empty($reqCmp) || $reqCmp === 'rmb' || $reqCmp === 'SYSTEM' || $reqCmp === '*') {
    $reqCmp = 'FRM-1';
}

$framasPlants = [
    'ALL'   => 'Semua Plant Framas (FRM 1, 2, 3, PDPLB)',
    'FRM-1' => 'PT FRAMAS INDONESIA (Plant 1 MM2100)',
    'FRM-2' => 'PT FRAMAS INDONESIA (Plant 2 Kenari DS5)',
    'FRM-3' => 'PT FRAMAS INDONESIA (Plant 3 DS6)',
    'PDPLB' => 'PT FRAMAS INDONESIA (PLB MM2100)'
];

$theme = $_GET['theme'] ?? 'light';
if ($theme !== 'dark' && $theme !== 'light') $theme = 'light';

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

$action = trim($_REQUEST['action'] ?? ($_GET['action'] ?? ($_POST['action'] ?? '')));

// =========================================================================
// API 1: AMBIL DATA LIST & KPI REKONSILIASI (PAGINATED & FILTERED)
// =========================================================================
if ($action === 'get_data') {
    header('Content-Type: application/json; charset=utf-8');

    $tab = trim($_REQUEST['tab'] ?? ($_GET['tab'] ?? ($_POST['tab'] ?? 'varian')));
    $search = trim($_REQUEST['search'] ?? ($_GET['search'] ?? ($_POST['search'] ?? '')));
    $page = max(1, (int)($_REQUEST['page'] ?? ($_GET['page'] ?? 1)));
    $limit = max(10, min(200, (int)($_REQUEST['limit'] ?? ($_GET['limit'] ?? 50))));
    $offset = ($page - 1) * $limit;

    $cmpFilter = "";
    if ($reqCmp !== 'ALL' && !empty($reqCmp)) {
        $escCmp = $koneksi->real_escape_string($reqCmp);
        $cmpFilter = "AND m.cmp_id = '$escCmp'";
    } else {
        $cmpFilter = "AND m.cmp_id IN ('FRM-1','FRM-2','FRM-3','PDPLB')";
    }

    // 1. Hitung Global KPI untuk Plant Terpilih
    $sqlKpi = "SELECT 
        COUNT(DISTINCT TRIM(m.KODE_BARANG)) AS total_bc_codes,
        COUNT(DISTINCT CASE WHEN w.c002 IS NOT NULL OR wb.c002 IS NOT NULL THEN TRIM(m.KODE_BARANG) END) AS found_in_winline,
        COUNT(DISTINCT CASE WHEN (w.c002 IS NOT NULL AND w.c011 IS NOT NULL AND w.c011 <> '' AND w.c011 <> TRIM(m.KODE_BARANG)) OR (w.c002 IS NULL AND wb.c002 IS NOT NULL) THEN TRIM(m.KODE_BARANG) END) AS variants_with_parent,
        COUNT(DISTINCT CASE WHEN w.c002 IS NOT NULL AND (w.c011 IS NULL OR w.c011 = '' OR w.c011 = TRIM(m.KODE_BARANG)) AND TRIM(m.URAIAN) = TRIM(w.c003) THEN TRIM(m.KODE_BARANG) END) AS exact_matches,
        COUNT(DISTINCT CASE WHEN w.c002 IS NOT NULL AND (w.c011 IS NULL OR w.c011 = '' OR w.c011 = TRIM(m.KODE_BARANG)) AND TRIM(m.URAIAN) <> TRIM(w.c003) THEN TRIM(m.KODE_BARANG) END) AS desc_diff,
        COUNT(DISTINCT CASE WHEN w.c002 IS NULL AND wb.c002 IS NULL THEN TRIM(m.KODE_BARANG) END) AS only_in_bc
    FROM bc_material m
    LEFT JOIN bc_winline_item_map w ON TRIM(m.KODE_BARANG) = w.c002
    LEFT JOIN bc_winline_item_map wb ON (
        w.c002 IS NULL 
        AND REGEXP_REPLACE(TRIM(m.KODE_BARANG), '-(MWHS|MIX1|MIX2|MIX|MTNC|PROD|WHS|SMPL|SAMPLE|OLD|DEVT)$|OLD-(MWHS|WHS)$', '') = wb.c002
    )
    WHERE m.KODE_BARANG IS NOT NULL AND m.KODE_BARANG <> '' $cmpFilter";

    $resKpi = $koneksi->query($sqlKpi);
    $kpi = $resKpi ? $resKpi->fetch_assoc() : [
        'total_bc_codes'       => 0,
        'found_in_winline'     => 0,
        'variants_with_parent' => 0,
        'exact_matches'        => 0,
        'desc_diff'            => 0,
        'only_in_bc'           => 0
    ];

    // 2. Filter Tab
    $tabCondition = "";
    if ($tab === 'varian') {
        $tabCondition = "AND ((w.c002 IS NOT NULL AND w.c011 IS NOT NULL AND w.c011 <> '' AND w.c011 <> TRIM(m.KODE_BARANG)) OR (w.c002 IS NULL AND wb.c002 IS NOT NULL))";
    } elseif ($tab === 'desc_diff') {
        $tabCondition = "AND (w.c002 IS NOT NULL AND (w.c011 IS NULL OR w.c011 = '' OR w.c011 = TRIM(m.KODE_BARANG)) AND TRIM(m.URAIAN) <> TRIM(w.c003))";
    } elseif ($tab === 'only_bc') {
        $tabCondition = "AND (w.c002 IS NULL AND wb.c002 IS NULL)";
    } elseif ($tab === 'match') {
        $tabCondition = "AND (w.c002 IS NOT NULL AND (w.c011 IS NULL OR w.c011 = '' OR w.c011 = TRIM(m.KODE_BARANG)) AND TRIM(m.URAIAN) = TRIM(w.c003))";
    }

    // 3. Search Filter
    $searchCondition = "";
    if (!empty($search)) {
        $escSearch = $koneksi->real_escape_string($search);
        $searchCondition = "AND (m.KODE_BARANG LIKE '%$escSearch%' OR m.URAIAN LIKE '%$escSearch%' OR w.c002 LIKE '%$escSearch%' OR w.c011 LIKE '%$escSearch%' OR w.c003 LIKE '%$escSearch%' OR wb.c002 LIKE '%$escSearch%' OR wb.c011 LIKE '%$escSearch%' OR wb.c003 LIKE '%$escSearch%')";
    }

    // 4. Hitung Total Rows Filtered
    $sqlCount = "SELECT COUNT(DISTINCT TRIM(m.KODE_BARANG)) AS cnt
                 FROM bc_material m
                 LEFT JOIN bc_winline_item_map w ON TRIM(m.KODE_BARANG) = w.c002
                 LEFT JOIN bc_winline_item_map wb ON (
                     w.c002 IS NULL 
                     AND REGEXP_REPLACE(TRIM(m.KODE_BARANG), '-(MWHS|MIX1|MIX2|MIX|MTNC|PROD|WHS|SMPL|SAMPLE|OLD|DEVT)$|OLD-(MWHS|WHS)$', '') = wb.c002
                 )
                 WHERE m.KODE_BARANG IS NOT NULL AND m.KODE_BARANG <> '' $cmpFilter $tabCondition $searchCondition";
    $resCount = $koneksi->query($sqlCount);
    $totalRows = $resCount ? (int)$resCount->fetch_assoc()['cnt'] : 0;
    $totalPages = ceil($totalRows / $limit);

    // 5. Query Data Halaman Ini
    $sqlData = "SELECT 
                    TRIM(m.KODE_BARANG) AS KODE_BARANG,
                    MAX(m.URAIAN) AS URAIAN_BC,
                    MAX(m.KODE_SATUAN) AS KODE_SATUAN,
                    MAX(m.KLAS) AS KLAS,
                    GROUP_CONCAT(DISTINCT m.cmp_id ORDER BY m.cmp_id SEPARATOR ', ') AS PLANTS,
                    COALESCE(w.c002, wb.c002) AS WINLINE_CODE,
                    COALESCE(w.c003, wb.c003) AS WINLINE_DESC,
                    COALESCE(w.c011, wb.c011) AS WINLINE_PARENT,
                    CASE WHEN w.c002 IS NOT NULL THEN 'DIRECT' WHEN wb.c002 IS NOT NULL THEN 'BASE_FALLBACK' ELSE NULL END AS WINLINE_MATCH_TYPE,
                    COALESCE(w.updated_at, wb.updated_at) AS CACHE_TIME
                FROM bc_material m
                LEFT JOIN bc_winline_item_map w ON TRIM(m.KODE_BARANG) = w.c002
                LEFT JOIN bc_winline_item_map wb ON (
                    w.c002 IS NULL 
                    AND REGEXP_REPLACE(TRIM(m.KODE_BARANG), '-(MWHS|MIX1|MIX2|MIX|MTNC|PROD|WHS|SMPL|SAMPLE|OLD|DEVT)$|OLD-(MWHS|WHS)$', '') = wb.c002
                )
                WHERE m.KODE_BARANG IS NOT NULL AND m.KODE_BARANG <> '' $cmpFilter $tabCondition $searchCondition
                GROUP BY TRIM(m.KODE_BARANG)
                ORDER BY 
                    (CASE 
                        WHEN (w.c002 IS NOT NULL AND w.c011 IS NOT NULL AND w.c011 <> '' AND w.c011 <> TRIM(m.KODE_BARANG)) OR (w.c002 IS NULL AND wb.c002 IS NOT NULL) THEN 1 
                        WHEN w.c002 IS NOT NULL AND TRIM(m.URAIAN) <> TRIM(w.c003) THEN 2
                        WHEN w.c002 IS NULL AND wb.c002 IS NULL THEN 4
                        ELSE 3 
                     END) ASC,
                    TRIM(m.KODE_BARANG) ASC
                LIMIT $limit OFFSET $offset";

    $resData = $koneksi->query($sqlData);
    $items = [];
    $pageCodes = [];

    if ($resData) {
        while ($r = $resData->fetch_assoc()) {
            $code = trim($r['KODE_BARANG']);
            $pageCodes[] = $code;

            $hasWinline = !empty($r['WINLINE_CODE']);
            $parent = trim($r['WINLINE_PARENT'] ?? '');
            $matchType = $r['WINLINE_MATCH_TYPE'] ?? 'DIRECT';
            $hasParentVariant = ($hasWinline && !empty($parent) && strcasecmp($parent, $code) !== 0);
            $descMatch = ($hasWinline && trim($r['URAIAN_BC']) === trim($r['WINLINE_DESC'] ?? ''));

            $status = 'UNKNOWN';
            $statusLabel = 'Tidak Diketahui';
            $statusBadge = 'secondary';

            if (!$hasWinline) {
                $status = 'ONLY_IN_BC';
                $statusLabel = 'Hanya di Master BC';
                $statusBadge = 'secondary';
            } elseif ($matchType === 'BASE_FALLBACK') {
                $status = 'VARIAN_HAS_PARENT';
                $statusLabel = 'Varian Suffix (Induk: ' . htmlspecialchars($parent ?: $r['WINLINE_CODE']) . ')';
                $statusBadge = 'warning';
            } elseif ($hasParentVariant) {
                $status = 'VARIAN_HAS_PARENT';
                $statusLabel = 'Varian Winline (Induk: ' . htmlspecialchars($parent) . ')';
                $statusBadge = 'warning';
            } elseif (!$descMatch) {
                $status = 'DESC_MISMATCH';
                $statusLabel = 'Selisih Uraian';
                $statusBadge = 'info';
            } else {
                $status = 'MATCH';
                $statusLabel = 'Sinkron Sempurna';
                $statusBadge = 'success';
            }

            $items[] = [
                'kode_barang'        => $code,
                'uraian_bc'          => trim($r['URAIAN_BC'] ?? ''),
                'satuan'             => trim($r['KODE_SATUAN'] ?? ''),
                'klas'               => trim($r['KLAS'] ?? ''),
                'plants'             => $r['PLANTS'] ?? '',
                'winline_code'       => $r['WINLINE_CODE'] ?? null,
                'winline_desc'       => $r['WINLINE_DESC'] ?? null,
                'winline_parent'     => $parent ?: null,
                'status'             => $status,
                'status_label'       => $statusLabel,
                'status_badge'       => $statusBadge,
                'cache_time'         => $r['CACHE_TIME'] ?? null,
                'tx_1ab2'            => 0,
                'tx_issue'           => 0,
                'tx_so'              => 0,
                'total_tx'           => 0
            ];
        }
    }

    // 6. Hitung Transaksi Terdampak untuk Halaman Ini
    if (!empty($pageCodes)) {
        $escCodes = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $pageCodes)) . "'";
        $cFilterTx = ($reqCmp !== 'ALL' && !empty($reqCmp)) ? "AND cmp_id = '" . $koneksi->real_escape_string($reqCmp) . "'" : "AND cmp_id IN ('FRM-1','FRM-2','FRM-3','PDPLB')";

        // Hitung di bc_1ab2
        $qTx1 = $koneksi->query("SELECT KODE_BARANG, COUNT(1) AS cnt FROM bc_1ab2 WHERE KODE_BARANG IN ($escCodes) $cFilterTx GROUP BY KODE_BARANG");
        $txMap1 = [];
        if ($qTx1) while ($r = $qTx1->fetch_assoc()) $txMap1[trim($r['KODE_BARANG'])] = (int)$r['cnt'];

        // Hitung di bc_issue_dtl
        $qTx2 = $koneksi->query("SELECT kode_barang, COUNT(1) AS cnt FROM bc_issue_dtl WHERE kode_barang IN ($escCodes) $cFilterTx GROUP BY kode_barang");
        $txMap2 = [];
        if ($qTx2) while ($r = $qTx2->fetch_assoc()) $txMap2[trim($r['kode_barang'])] = (int)$r['cnt'];

        // Hitung di bc_so0
        $qTx3 = $koneksi->query("SELECT kode_barang, COUNT(1) AS cnt FROM bc_so0 WHERE kode_barang IN ($escCodes) $cFilterTx GROUP BY kode_barang");
        $txMap3 = [];
        if ($qTx3) while ($r = $qTx3->fetch_assoc()) $txMap3[trim($r['kode_barang'])] = (int)$r['cnt'];

        foreach ($items as &$it) {
            $c = $it['kode_barang'];
            $it['tx_1ab2'] = $txMap1[$c] ?? 0;
            $it['tx_issue'] = $txMap2[$c] ?? 0;
            $it['tx_so'] = $txMap3[$c] ?? 0;
            $it['total_tx'] = $it['tx_1ab2'] + $it['tx_issue'] + $it['tx_so'];
        }
        unset($it);
    }

    echo json_encode([
        'status'     => 'OK',
        'kpi'        => $kpi,
        'pagination' => [
            'total_rows'   => $totalRows,
            'total_pages'  => $totalPages,
            'current_page' => $page,
            'limit'        => $limit
        ],
        'data'       => $items
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// =========================================================================
// API 2: LIVE SEARCH WINLINE ERP (EXPLORER / IMPORT KE MASTER BC)
// =========================================================================
if ($action === 'winline_search') {
    header('Content-Type: application/json; charset=utf-8');

    $term = trim($_REQUEST['term'] ?? '');
    if (strlen($term) < 2) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Masukkan minimal 2 karakter untuk pencarian Winline ERP.']);
        exit;
    }

    $conn = getWinlineDb();
    if (!$conn) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal terhubung ke Microsoft SQL Server Winline ERP (192.168.170.254).']);
        exit;
    }

    $sql = "SELECT TOP 100 c002, c003, c011 
            FROM cwldata..t024 WITH (NOLOCK)
            WHERE mesocomp = '05FI' 
              AND mesoyear = 1512 
              AND (c002 LIKE ? OR c003 LIKE ? OR c011 LIKE ?)
            ORDER BY c002 ASC";
    
    $params = ["%$term%", "%$term%", "%$term%"];
    $stmt = sqlsrv_query($conn, $sql, $params);
    if (!$stmt) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal menjalankan kueri SQL Server Winline ERP.']);
        exit;
    }

    $winlineResults = [];
    $foundCodes = [];
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $c2 = trim($row['c002']);
        $c3 = trim($row['c003'] ?? '');
        $c11 = trim($row['c011'] ?? '');
        $foundCodes[] = $c2;
        $winlineResults[] = [
            'c002' => $c2,
            'c003' => $c3,
            'c011' => $c11,
            'is_variant' => (!empty($c11) && strcasecmp($c11, $c2) !== 0)
        ];
    }

    // Periksa apakah item-item ini sudah terdaftar di bc_material
    $bcMap = [];
    if (!empty($foundCodes)) {
        $esc = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $foundCodes)) . "'";
        $q = $koneksi->query("SELECT KODE_BARANG, URAIAN, KODE_SATUAN, KLAS, GROUP_CONCAT(DISTINCT cmp_id) AS PLANTS 
                              FROM bc_material WHERE KODE_BARANG IN ($esc) GROUP BY KODE_BARANG");
        if ($q) {
            while ($r = $q->fetch_assoc()) {
                $bcMap[trim($r['KODE_BARANG'])] = $r;
            }
        }
    }

    $finalList = [];
    foreach ($winlineResults as $w) {
        $inBc = isset($bcMap[$w['c002']]);
        $finalList[] = [
            'c002'          => $w['c002'],
            'c003'          => $w['c003'],
            'c011'          => $w['c011'],
            'is_variant'    => $w['is_variant'],
            'in_bc'         => $inBc,
            'bc_info'       => $inBc ? $bcMap[$w['c002']] : null
        ];
    }

    echo json_encode([
        'status' => 'OK',
        'count'  => count($finalList),
        'data'   => $finalList
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// =========================================================================
// API 3: PREVIEW HARMONISASI KE PARENT CODE WINLINE (c011)
// =========================================================================
if ($action === 'preview_harmonize') {
    header('Content-Type: application/json; charset=utf-8');

    $targetCode = trim($_POST['target_code'] ?? ''); // Parent Code Winline c011
    $variantCodes = json_decode($_POST['variant_codes'] ?? '[]', true);
    if (!is_array($variantCodes)) $variantCodes = [];

    $cleanVariants = [];
    foreach ($variantCodes as $c) {
        $c = trim((string)$c);
        if (!empty($c) && strcasecmp($c, $targetCode) !== 0) {
            $cleanVariants[] = $c;
        }
    }
    $cleanVariants = array_values(array_unique($cleanVariants));

    if (empty($targetCode) || empty($cleanVariants)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Parameter target_code (parent c011) dan variant_codes wajib diisi.']);
        exit;
    }

    $escOldList = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $cleanVariants)) . "'";
    $cmpFilter = ($reqCmp !== 'ALL' && !empty($reqCmp)) ? "AND cmp_id = '" . $koneksi->real_escape_string($reqCmp) . "'" : "AND cmp_id IN ('FRM-1','FRM-2','FRM-3','PDPLB')";

    $preview = [];

    // 1. bc_1ab2 (IT Inventory)
    $q = $koneksi->query("SELECT COUNT(1) AS cnt FROM bc_1ab2 WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
    $preview['bc_1ab2'] = $q ? (int)$q->fetch_assoc()['cnt'] : 0;

    // 2. bc_issue_dtl (Mutasi Produksi)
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
    $preview['bc_material_variants'] = $q ? (int)$q->fetch_assoc()['cnt'] : 0;

    $qTgt = $koneksi->query("SELECT COUNT(1) AS cnt FROM bc_material WHERE KODE_BARANG = '" . $koneksi->real_escape_string($targetCode) . "' $cmpFilter");
    $preview['target_exists_in_master'] = $qTgt ? ((int)$qTgt->fetch_assoc()['cnt'] > 0) : false;

    $totalAffected = array_sum($preview) - ($preview['target_exists_in_master'] ? 1 : 0);

    echo json_encode([
        'status'          => 'OK',
        'target_code'     => $targetCode,
        'variant_codes'   => $cleanVariants,
        'preview'         => $preview,
        'total_affected'  => $totalAffected
    ]);
    exit;
}

// =========================================================================
// API 4: EKSEKUSI HARMONISASI ATOMIK KE PARENT CODE WINLINE (c011)
// =========================================================================
if ($action === 'execute_harmonize') {
    header('Content-Type: application/json; charset=utf-8');

    $targetCode = trim($_POST['target_code'] ?? '');
    $variantCodes = json_decode($_POST['variant_codes'] ?? '[]', true);
    if (!is_array($variantCodes)) $variantCodes = [];

    $cleanVariants = [];
    foreach ($variantCodes as $c) {
        $c = trim((string)$c);
        if (!empty($c) && strcasecmp($c, $targetCode) !== 0) {
            $cleanVariants[] = $c;
        }
    }
    $cleanVariants = array_values(array_unique($cleanVariants));

    if (empty($targetCode)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Kode target (Parent Code Winline c011) wajib diisi.']);
        exit;
    }
    if (empty($cleanVariants)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Silakan tentukan minimal 1 kode varian yang akan diselaraskan.']);
        exit;
    }

    $escTarget = $koneksi->real_escape_string($targetCode);
    $escOldList = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $cleanVariants)) . "'";
    $cmpFilter = ($reqCmp !== 'ALL' && !empty($reqCmp)) ? "AND cmp_id = '" . $koneksi->real_escape_string($reqCmp) . "'" : "AND cmp_id IN ('FRM-1','FRM-2','FRM-3','PDPLB')";
    $plants = ($reqCmp !== 'ALL' && !empty($reqCmp)) ? [$reqCmp] : ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'];

    // Ambil deskripsi Winline untuk Parent Code jika ada
    $targetDesc = '';
    $resDesc = $koneksi->query("SELECT c003 FROM bc_winline_item_map WHERE c002 = '$escTarget' OR c011 = '$escTarget' LIMIT 1");
    if ($resDesc && $rD = $resDesc->fetch_assoc()) {
        $targetDesc = trim($rD['c003'] ?? '');
    }

    $koneksi->begin_transaction();
    $logResults = [];

    try {
        // 1. UPDATE bc_1ab2 (IT Inventory)
        $koneksi->query("UPDATE bc_1ab2 SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
        $logResults['bc_1ab2'] = max(0, (int)$koneksi->affected_rows);

        // 2. UPDATE bc_issue_dtl (Mutasi Produksi)
        $koneksi->query("UPDATE bc_issue_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
        $logResults['bc_issue_dtl'] = max(0, (int)$koneksi->affected_rows);

        // 3. UPDATE bc_so0 & bc_so (Stock Opname)
        $koneksi->query("UPDATE bc_so0 SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
        $logResults['bc_so0'] = max(0, (int)$koneksi->affected_rows);

        $koneksi->query("UPDATE bc_so SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOldList) $cmpFilter");
        $logResults['bc_so'] = max(0, (int)$koneksi->affected_rows);

        // 4. UPDATE bc_ceisa_tracebb (Traceability Bahan Baku)
        $koneksi->query("UPDATE bc_ceisa_tracebb SET kode_brg = '$escTarget' WHERE kode_brg IN ($escOldList) $cmpFilter");
        $logResults['bc_ceisa_tracebb'] = max(0, (int)$koneksi->affected_rows);

        // 5. UPDATE bc_1ab2_revisi
        $koneksi->query("UPDATE bc_1ab2_revisi SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
        $logResults['bc_1ab2_revisi'] = max(0, (int)$koneksi->affected_rows);

        // 6. UPDATE Dokumen Pabean & Modul Terkait Lainnya
        @$koneksi->query("UPDATE bc_1ab SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
        @$koneksi->query("UPDATE bc_1c SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
        @$koneksi->query("UPDATE bc_1d SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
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

        // 7. HARMONISASI MASTER DATA (bc_material)
        foreach ($plants as $p) {
            $ep = $koneksi->real_escape_string($p);
            $qCheck = $koneksi->query("SELECT 1 FROM bc_material WHERE KODE_BARANG = '$escTarget' AND cmp_id = '$ep' LIMIT 1");
            if ($qCheck && $qCheck->num_rows === 0) {
                // Copy metadata dari salah satu kode varian, gunakan deskripsi Winline jika ada
                $koneksi->query("INSERT IGNORE INTO bc_material (cmp_id, KODE_BARANG, URAIAN, POS_TARIF, KODE_SATUAN, KLAS, IS_ACTIVE, CREATED_AT)
                    SELECT '$ep', '$escTarget', " . (!empty($targetDesc) ? "'" . $koneksi->real_escape_string($targetDesc) . "'" : "URAIAN") . ", POS_TARIF, KODE_SATUAN, KLAS, 'Y', NOW()
                    FROM bc_material 
                    WHERE KODE_BARANG IN ($escOldList) AND cmp_id = '$ep'
                    ORDER BY LENGTH(URAIAN) DESC LIMIT 1");
            }
        }
        // Hapus kode varian dari bc_material agar master data tidak redundan
        $koneksi->query("DELETE FROM bc_material WHERE KODE_BARANG IN ($escOldList) $cmpFilter");
        $logResults['bc_material_cleaned'] = max(0, (int)$koneksi->affected_rows);

        $koneksi->commit();

        echo json_encode([
            'status'     => 'OK',
            'message'    => "Harmonisasi sukses! Kode varian (" . implode(', ', $cleanVariants) . ") berhasil diselaraskan ke Parent Winline '$targetCode'.",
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
// API 5: BATCH HARMONISASI MASSAL
// =========================================================================
if ($action === 'batch_harmonize') {
    header('Content-Type: application/json; charset=utf-8');

    $pairsJson = $_POST['pairs'] ?? '[]'; // Array of {variant: '...', parent: '...'}
    $pairs = json_decode($pairsJson, true);
    if (!is_array($pairs) || empty($pairs)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Daftar varian dan parent code kosong.']);
        exit;
    }

    $plants = ($reqCmp !== 'ALL' && !empty($reqCmp)) ? [$reqCmp] : ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'];
    $cmpFilter = ($reqCmp !== 'ALL' && !empty($reqCmp)) ? "AND cmp_id = '" . $koneksi->real_escape_string($reqCmp) . "'" : "AND cmp_id IN ('FRM-1','FRM-2','FRM-3','PDPLB')";

    $koneksi->begin_transaction();
    $processedCount = 0;
    $errors = [];

    try {
        foreach ($pairs as $item) {
            $variant = trim($item['variant'] ?? '');
            $parent = trim($item['parent'] ?? '');

            if (empty($variant) || empty($parent) || strcasecmp($variant, $parent) === 0) {
                continue;
            }

            $escTarget = $koneksi->real_escape_string($parent);
            $escOld = "'" . $koneksi->real_escape_string($variant) . "'";

            // Update tabel transaksi
            $koneksi->query("UPDATE bc_1ab2 SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOld) $cmpFilter");
            $koneksi->query("UPDATE bc_issue_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOld) $cmpFilter");
            $koneksi->query("UPDATE bc_so0 SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOld) $cmpFilter");
            $koneksi->query("UPDATE bc_so SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOld) $cmpFilter");
            $koneksi->query("UPDATE bc_ceisa_tracebb SET kode_brg = '$escTarget' WHERE kode_brg IN ($escOld) $cmpFilter");
            $koneksi->query("UPDATE bc_1ab2_revisi SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOld) $cmpFilter");

            @$koneksi->query("UPDATE bc_1ab SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOld) $cmpFilter");
            @$koneksi->query("UPDATE bc_1c SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOld) $cmpFilter");
            @$koneksi->query("UPDATE bc_1d SET KODE_BARANG = '$escTarget' WHERE KODE_BARANG IN ($escOld) $cmpFilter");
            @$koneksi->query("UPDATE bc_issue2 SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOld) $cmpFilter");
            @$koneksi->query("UPDATE bc_issue_dept_req_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOld) $cmpFilter");
            @$koneksi->query("UPDATE bc_po_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOld) $cmpFilter");
            @$koneksi->query("UPDATE bc_do_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOld) $cmpFilter");
            @$koneksi->query("UPDATE bc_si_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOld) $cmpFilter");
            @$koneksi->query("UPDATE bc_pi_dtl SET kode_barang = '$escTarget' WHERE kode_barang IN ($escOld) $cmpFilter");

            // Master bc_material
            foreach ($plants as $p) {
                $ep = $koneksi->real_escape_string($p);
                $qCheck = $koneksi->query("SELECT 1 FROM bc_material WHERE KODE_BARANG = '$escTarget' AND cmp_id = '$ep' LIMIT 1");
                if ($qCheck && $qCheck->num_rows === 0) {
                    $koneksi->query("INSERT IGNORE INTO bc_material (cmp_id, KODE_BARANG, URAIAN, POS_TARIF, KODE_SATUAN, KLAS, IS_ACTIVE, CREATED_AT)
                        SELECT '$ep', '$escTarget', URAIAN, POS_TARIF, KODE_SATUAN, KLAS, 'Y', NOW()
                        FROM bc_material 
                        WHERE KODE_BARANG = $escOld AND cmp_id = '$ep'
                        LIMIT 1");
                }
            }
            $koneksi->query("DELETE FROM bc_material WHERE KODE_BARANG IN ($escOld) $cmpFilter");

            $processedCount++;
        }

        $koneksi->commit();

        echo json_encode([
            'status'     => 'OK',
            'message'    => "Batch Harmonisasi berhasil! Sebanyak $processedCount kelompok varian telah diselaraskan ke Parent Code Winline masing-masing.",
            'processed'  => $processedCount
        ]);
        exit;
    } catch (Throwable $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal batch harmonisasi: ' . $e->getMessage()]);
        exit;
    }
}

// =========================================================================
// API 6: UPDATE URAIAN / DESKRIPSI DARI WINLINE (c003)
// =========================================================================
if ($action === 'update_description') {
    header('Content-Type: application/json; charset=utf-8');

    $code = trim($_POST['kode_barang'] ?? '');
    $newDesc = trim($_POST['new_uraian'] ?? '');

    if (empty($code) || empty($newDesc)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Kode barang dan uraian baru wajib diisi.']);
        exit;
    }

    $escCode = $koneksi->real_escape_string($code);
    $escDesc = $koneksi->real_escape_string($newDesc);
    $cmpFilter = ($reqCmp !== 'ALL' && !empty($reqCmp)) ? "AND cmp_id = '" . $koneksi->real_escape_string($reqCmp) . "'" : "AND cmp_id IN ('FRM-1','FRM-2','FRM-3','PDPLB')";

    $koneksi->query("UPDATE bc_material SET URAIAN = '$escDesc' WHERE KODE_BARANG = '$escCode' $cmpFilter");
    $affected = (int)$koneksi->affected_rows;

    echo json_encode([
        'status'   => 'OK',
        'message'  => "Uraian barang '$code' berhasil diselaraskan mengikuti deskripsi resmi Winline ERP.",
        'affected' => $affected
    ]);
    exit;
}

// =========================================================================
// API 7: IMPORT MASTER BARANG DARI WINLINE KE bc_material
// =========================================================================
if ($action === 'import_to_bc') {
    header('Content-Type: application/json; charset=utf-8');

    $code = trim($_POST['kode_barang'] ?? '');
    $desc = trim($_POST['uraian'] ?? '');
    $unit = trim($_POST['satuan'] ?? 'PCE');
    $klas = trim($_POST['klas'] ?? 'BAHAN BAKU');
    $targetPlant = trim($_POST['target_plant'] ?? $reqCmp);

    if (empty($code)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Kode barang wajib diisi.']);
        exit;
    }

    $plants = ($targetPlant === 'ALL') ? ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'] : [$targetPlant];
    $escCode = $koneksi->real_escape_string($code);
    $escDesc = $koneksi->real_escape_string($desc);
    $escUnit = $koneksi->real_escape_string($unit);
    $escKlas = $koneksi->real_escape_string($klas);

    $inserted = 0;
    foreach ($plants as $p) {
        $ep = $koneksi->real_escape_string($p);
        $res = $koneksi->query("INSERT INTO bc_material (cmp_id, KODE_BARANG, URAIAN, KODE_SATUAN, KLAS, IS_ACTIVE, CREATED_AT)
            VALUES ('$ep', '$escCode', '$escDesc', '$escUnit', '$escKlas', 'Y', NOW())
            ON DUPLICATE KEY UPDATE URAIAN = VALUES(URAIAN), KODE_SATUAN = VALUES(KODE_SATUAN), KLAS = VALUES(KLAS)");
        if ($res) $inserted++;
    }

    echo json_encode([
        'status'  => 'OK',
        'message' => "Item '$code' berhasil didaftarkan ke Master Barang Bea Cukai (bc_material) untuk plant " . implode(', ', $plants) . ".",
        'plants'  => $plants
    ]);
    exit;
}

// =========================================================================
// API 8: SYNC / REFRESH CACHE DARI WINLINE ERP (cwldata..t024)
// =========================================================================
if ($action === 'sync_cache') {
    header('Content-Type: application/json; charset=utf-8');

    $conn = getWinlineDb();
    if (!$conn) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal terhubung ke Microsoft SQL Server Winline ERP (192.168.170.254).']);
        exit;
    }

    // Ambil seluruh kode dari bc_material (termasuk stripped base code varian suffix)
    $res = $koneksi->query("SELECT DISTINCT TRIM(KODE_BARANG) AS c FROM bc_material WHERE cmp_id IN ('FRM-1','FRM-2','FRM-3','PDPLB') AND KODE_BARANG IS NOT NULL AND KODE_BARANG <> ''");
    $allCodesMap = [];
    while ($r = $res->fetch_assoc()) {
        $c = trim($r['c']);
        if (!empty($c)) {
            $allCodesMap[$c] = true;
            $base = preg_replace('/-(MWHS|MIX1|MIX2|MIX|MTNC|PROD|WHS|SMPL|SAMPLE|OLD|DEVT)$|OLD-(MWHS|WHS)$/i', '', $c);
            if (!empty($base) && $base !== $c) {
                $allCodesMap[$base] = true;
            }
        }
    }
    $allCodes = array_keys($allCodesMap);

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
        'message'      => "Sinkronisasi selesai! Sebanyak $totalSynced item berhasil diperbarui dari katalog Winline ERP.",
        'total_synced' => $totalSynced
    ]);
    exit;
}

// =========================================================================
// API 9: EXPORT EXCEL
// =========================================================================
if ($action === 'export_excel') {
    $tab = trim($_REQUEST['tab'] ?? 'all');
    $search = trim($_REQUEST['search'] ?? '');

    $cmpFilter = ($reqCmp !== 'ALL' && !empty($reqCmp)) ? "AND m.cmp_id = '" . $koneksi->real_escape_string($reqCmp) . "'" : "AND m.cmp_id IN ('FRM-1','FRM-2','FRM-3','PDPLB')";

    $tabCondition = "";
    if ($tab === 'varian') {
        $tabCondition = "AND ((w.c002 IS NOT NULL AND w.c011 IS NOT NULL AND w.c011 <> '' AND w.c011 <> TRIM(m.KODE_BARANG)) OR (w.c002 IS NULL AND wb.c002 IS NOT NULL))";
    } elseif ($tab === 'desc_diff') {
        $tabCondition = "AND (w.c002 IS NOT NULL AND (w.c011 IS NULL OR w.c011 = '' OR w.c011 = TRIM(m.KODE_BARANG)) AND TRIM(m.URAIAN) <> TRIM(w.c003))";
    } elseif ($tab === 'only_bc') {
        $tabCondition = "AND (w.c002 IS NULL AND wb.c002 IS NULL)";
    } elseif ($tab === 'match') {
        $tabCondition = "AND (w.c002 IS NOT NULL AND (w.c011 IS NULL OR w.c011 = '' OR w.c011 = TRIM(m.KODE_BARANG)) AND TRIM(m.URAIAN) = TRIM(w.c003))";
    }

    $searchCondition = "";
    if (!empty($search)) {
        $escSearch = $koneksi->real_escape_string($search);
        $searchCondition = "AND (m.KODE_BARANG LIKE '%$escSearch%' OR m.URAIAN LIKE '%$escSearch%' OR w.c002 LIKE '%$escSearch%' OR w.c011 LIKE '%$escSearch%' OR wb.c002 LIKE '%$escSearch%' OR wb.c011 LIKE '%$escSearch%')";
    }

    $sql = "SELECT 
                TRIM(m.KODE_BARANG) AS KODE_BARANG,
                MAX(m.URAIAN) AS URAIAN_BC,
                MAX(m.KODE_SATUAN) AS KODE_SATUAN,
                MAX(m.KLAS) AS KLAS,
                GROUP_CONCAT(DISTINCT m.cmp_id ORDER BY m.cmp_id SEPARATOR ', ') AS PLANTS,
                COALESCE(w.c002, wb.c002) AS WINLINE_CODE,
                COALESCE(w.c003, wb.c003) AS WINLINE_DESC,
                COALESCE(w.c011, wb.c011) AS WINLINE_PARENT,
                CASE WHEN w.c002 IS NOT NULL THEN 'DIRECT' WHEN wb.c002 IS NOT NULL THEN 'BASE_FALLBACK' ELSE NULL END AS WINLINE_MATCH_TYPE
            FROM bc_material m
            LEFT JOIN bc_winline_item_map w ON TRIM(m.KODE_BARANG) = w.c002
            LEFT JOIN bc_winline_item_map wb ON (
                w.c002 IS NULL 
                AND REGEXP_REPLACE(TRIM(m.KODE_BARANG), '-(MWHS|MIX1|MIX2|MIX|MTNC|PROD|WHS|SMPL|SAMPLE|OLD|DEVT)$|OLD-(MWHS|WHS)$', '') = wb.c002
            )
            WHERE m.KODE_BARANG IS NOT NULL AND m.KODE_BARANG <> '' $cmpFilter $tabCondition $searchCondition
            GROUP BY TRIM(m.KODE_BARANG)
            ORDER BY TRIM(m.KODE_BARANG) ASC";
    
    $res = $koneksi->query($sql);

    $filename = "Rekonsiliasi_Master_Winline_BC_" . ($reqCmp ?: 'ALL') . "_" . date('Ymd_His') . ".xls";
    header("Content-Type: application/vnd.ms-excel; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"$filename\"");
    header("Pragma: no-cache");
    header("Expires: 0");

    echo "<html xmlns:x=\"urn:schemas-microsoft-com:office:excel\">
    <head>
        <meta http-equiv=\"Content-Type\" content=\"text/html; charset=utf-8\">
        <style>
            table { border-collapse: collapse; width: 100%; font-family: Calibri, sans-serif; }
            th { background-color: #0f2b5c; color: #ffffff; border: 1px solid #cbd5e1; padding: 8px; font-weight: bold; }
            td { border: 1px solid #cbd5e1; padding: 6px; font-size: 11pt; vertical-align: top; }
            .badge-varian { background-color: #fef3c7; color: #92400e; font-weight: bold; }
            .badge-match { background-color: #d1fae5; color: #065f46; font-weight: bold; }
            .badge-diff { background-color: #e0f2fe; color: #0369a1; font-weight: bold; }
            .badge-onlybc { background-color: #f1f5f9; color: #475569; }
        </style>
    </head>
    <body>
        <h2>LAPORAN REKONSILIASI MASTER BARANG: IT INVENTORY (BC) VS WINLINE ERP</h2>
        <p><b>Plant:</b> " . htmlspecialchars($framasPlants[$reqCmp] ?? $reqCmp) . " | <b>Tanggal Unduh:</b> " . date('d/m/Y H:i:s') . "</p>
        <table border=\"1\">
            <thead>
                <tr>
                    <th>No</th>
                    <th>Status Rekonsiliasi</th>
                    <th>Kode Barang Bea Cukai</th>
                    <th>Satuan</th>
                    <th>Klasifikasi</th>
                    <th>Plant Terdaftar</th>
                    <th>Kode Winline (c002)</th>
                    <th>Parent Induk Winline (c011)</th>
                    <th>Uraian Bea Cukai</th>
                    <th>Uraian Winline ERP (c003)</th>
                </tr>
            </thead>
            <tbody>";

    $no = 1;
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $code = $r['KODE_BARANG'];
            $hasWinline = !empty($r['WINLINE_CODE']);
            $parent = trim($r['WINLINE_PARENT'] ?? '');
            $hasParentVariant = ($hasWinline && !empty($parent) && strcasecmp($parent, $code) !== 0);
            $descMatch = ($hasWinline && trim($r['URAIAN_BC']) === trim($r['WINLINE_DESC'] ?? ''));

            $matchType = $r['WINLINE_MATCH_TYPE'] ?? 'DIRECT';
            $statusText = "Match";
            $class = "badge-match";
            if (!$hasWinline) {
                $statusText = "Hanya di Master BC";
                $class = "badge-onlybc";
            } elseif ($matchType === 'BASE_FALLBACK') {
                $statusText = "Varian Suffix -> Induk Winline: " . ($parent ?: $r['WINLINE_CODE']);
                $class = "badge-varian";
            } elseif ($hasParentVariant) {
                $statusText = "Varian Winline -> Parent: $parent";
                $class = "badge-varian";
            } elseif (!$descMatch) {
                $statusText = "Selisih Uraian";
                $class = "badge-diff";
            }

            echo "<tr>
                <td align=\"center\">$no</td>
                <td class=\"$class\">$statusText</td>
                <td><b>" . htmlspecialchars($code) . "</b></td>
                <td align=\"center\">" . htmlspecialchars($r['KODE_SATUAN'] ?? '') . "</td>
                <td>" . htmlspecialchars($r['KLAS'] ?? '') . "</td>
                <td>" . htmlspecialchars($r['PLANTS'] ?? '') . "</td>
                <td>" . htmlspecialchars($r['WINLINE_CODE'] ?? '-') . "</td>
                <td><b>" . htmlspecialchars($parent ?: '-') . "</b></td>
                <td>" . htmlspecialchars($r['URAIAN_BC'] ?? '') . "</td>
                <td>" . htmlspecialchars($r['WINLINE_DESC'] ?? '-') . "</td>
            </tr>";
            $no++;
        }
    }
    echo "</tbody></table></body></html>";
    exit;
}

// Cek koneksi live ke SQL Server Winline
$isWinlineLive = (getWinlineDb() !== null);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Winline ERP Compare — Master Barang (Winline vs BC)</title>
    <!-- Fonts & Icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&family=Source+Sans+Pro:wght@300;400;600;700&display=swap" rel="stylesheet">
    <!-- SweetAlert2 -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root, html[data-theme="light"], body[data-theme="light"] {
            --bg-body: #f0f2f5;
            --bg-card: #ffffff;
            --border-card: #d9d9d9;
            --border-table: #d9d9d9;
            --table-head-bg: #fafafa;
            --primary: #1890ff;
            --primary-hover: #40a9ff;
            --primary-bg: #e6f7ff;
            --primary-border: #91d5ff;
            --text-main: #262626;
            --text-heading: #1f1f1f;
            --text-muted: #8c8c8c;
            --bg-filter: #fafafa;
            --bg-input: #ffffff;
            --border-input: #d9d9d9;
            --row-hover: #f0f7ff;
            --row-selected: #bae7ff;
            --row-selected-text: #002766;
            --badge-green-bg: #f6ffed;
            --badge-green-border: #b7eb8f;
            --badge-green-text: #52c41a;
            --badge-blue-bg: #e6f7ff;
            --badge-blue-border: #91d5ff;
            --badge-blue-text: #1890ff;
            --badge-orange-bg: #fffbe6;
            --badge-orange-border: #ffe58f;
            --badge-orange-text: #faad14;
            --badge-red-bg: #fff1f0;
            --badge-red-border: #ffa39e;
            --badge-red-text: #ff4d4f;
            --badge-purple-bg: #f9f0ff;
            --badge-purple-border: #d3adf7;
            --badge-purple-text: #722ed1;
            --font-family: 'Poppins', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            --font-mono: SFMono-Regular, Consolas, "Liberation Mono", Menlo, monospace;
        }

        html[data-theme="dark"], body[data-theme="dark"] {
            --bg-body: #141414;
            --bg-card: #1f1f1f;
            --border-card: #303030;
            --border-table: #303030;
            --table-head-bg: #1d1d1d;
            --primary: #177ddc;
            --primary-hover: #3c9ae8;
            --primary-bg: #111b26;
            --primary-border: #153450;
            --text-main: #d9d9d9;
            --text-heading: #ffffff;
            --text-muted: #8c8c8c;
            --bg-filter: #1a1a1a;
            --bg-input: #262626;
            --border-input: #434343;
            --row-hover: #1e2638;
            --row-selected: #112a45;
            --row-selected-text: #e6f7ff;
            --badge-green-bg: #162312;
            --badge-green-border: #274916;
            --badge-green-text: #49aa19;
            --badge-blue-bg: #111b26;
            --badge-blue-border: #153450;
            --badge-blue-text: #177ddc;
            --badge-orange-bg: #2b2111;
            --badge-orange-border: #594214;
            --badge-orange-text: #d89614;
            --badge-red-bg: #2a1215;
            --badge-red-border: #58181c;
            --badge-red-text: #e84749;
            --badge-purple-bg: #241630;
            --badge-purple-border: #4d236f;
            --badge-purple-text: #9254de;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: var(--font-family);
            background-color: var(--bg-body);
            color: var(--text-main);
            font-size: 11px;
            margin: 0;
            padding: 6px 8px;
            line-height: 1.35;
        }

        .reconcile-card {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 4px;
            height: calc(100vh - 12px);
            display: flex;
            flex-direction: column;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
        }

        .ant-card-head {
            padding: 4px 10px;
            min-height: 38px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-bottom: 1px solid var(--border-card);
            background: var(--bg-card);
            gap: 8px;
            flex-shrink: 0;
        }

        .ant-card-head-title {
            display: flex;
            align-items: center;
            gap: 8px;
            font-weight: 600;
            font-size: 13px;
            color: var(--text-heading);
            flex-shrink: 0;
        }

        .header-left-tools {
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .live-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 1px 7px;
            border-radius: 12px;
            font-size: 10px;
            font-weight: 600;
            background: var(--bg-filter);
            border: 1px solid var(--border-card);
            color: var(--text-muted);
        }
        .live-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #52c41a;
            box-shadow: 0 0 5px rgba(82, 196, 26, 0.6);
        }

        .plant-select-box {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 11px;
            font-weight: 500;
        }
        .plant-select-box select {
            height: 24px;
            font-size: 11px;
            font-family: inherit;
            border-radius: 3px;
            border: 1px solid var(--border-input);
            background: var(--bg-input);
            color: var(--text-main);
            padding: 0 6px;
            font-weight: 600;
            outline: none;
            cursor: pointer;
        }

        /* Compact KPI Chips */
        .kpi-chips-wrap {
            display: flex;
            align-items: center;
            gap: 5px;
            flex-wrap: wrap;
            justify-content: flex-end;
        }

        .kpi-chip {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 2px 7px;
            border-radius: 3px;
            font-size: 10.5px;
            font-weight: 500;
            background: var(--bg-filter);
            border: 1px solid var(--border-card);
            color: var(--text-main);
            cursor: pointer;
            transition: all 0.15s ease;
            white-space: nowrap;
            height: 24px;
            user-select: none;
        }
        .kpi-chip:hover {
            border-color: var(--primary);
            color: var(--primary);
        }
        .kpi-chip.active-chip {
            border-color: var(--primary);
            background: var(--primary-bg);
            color: var(--primary);
            font-weight: 700;
        }
        .kpi-chip-val {
            font-weight: 700;
            font-size: 11px;
        }
        .kpi-chip-val.text-primary { color: var(--primary); }
        .kpi-chip-val.text-purple { color: #722ed1; }
        .kpi-chip-val.text-orange { color: #faad14; }
        .kpi-chip-val.text-green { color: #52c41a; }
        .kpi-chip-val.text-muted { color: var(--text-muted); }

        /* Filter Panel */
        .filter-panel {
            padding: 4px 10px;
            background: var(--bg-filter);
            border-bottom: 1px solid var(--border-card);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 6px;
            flex-shrink: 0;
            flex-wrap: wrap;
        }

        .filter-group {
            display: flex;
            align-items: center;
            gap: 4px;
            flex-wrap: wrap;
        }

        .tab-pills {
            display: flex;
            gap: 3px;
        }

        .tab-pill {
            padding: 2px 8px;
            height: 23px;
            line-height: 18px;
            border: 1px solid var(--border-card);
            background: var(--bg-card);
            border-radius: 3px;
            font-size: 10.5px;
            font-family: inherit;
            color: var(--text-main);
            cursor: pointer;
            font-weight: 500;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            transition: all 0.15s;
        }
        .tab-pill:hover {
            border-color: var(--primary-hover);
            color: var(--primary);
        }
        .tab-pill.active {
            background: var(--primary-bg);
            border-color: var(--primary);
            color: var(--primary);
            font-weight: 700;
        }
        .tab-pill.active.tab-varian {
            background: var(--badge-purple-bg);
            border-color: var(--badge-purple-border);
            color: var(--badge-purple-text);
        }

        .filter-input {
            height: 23px;
            padding: 1px 6px;
            font-size: 11px;
            font-family: inherit;
            border: 1px solid var(--border-input);
            border-radius: 3px;
            background: var(--bg-input);
            color: var(--text-main);
            outline: none;
        }
        .filter-input:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 2px rgba(24, 144, 255, 0.2);
        }

        .search-box-wrap {
            position: relative;
            display: inline-flex;
            align-items: center;
        }
        .search-box-wrap i {
            position: absolute;
            left: 7px;
            font-size: 10px;
            color: var(--text-muted);
            pointer-events: none;
        }
        .search-box-wrap input {
            padding-left: 22px;
            width: 200px;
        }

        .btn-act {
            height: 23px;
            padding: 0 8px;
            font-size: 10.5px;
            font-weight: 500;
            border-radius: 3px;
            border: 1px solid var(--border-card);
            background: var(--bg-card);
            color: var(--text-main);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-family: inherit;
            transition: all 0.15s ease;
            white-space: nowrap;
        }
        .btn-act:hover {
            border-color: var(--primary);
            color: var(--primary);
        }
        .btn-act-primary {
            background: var(--primary);
            border-color: var(--primary);
            color: #ffffff;
            font-weight: 600;
        }
        .btn-act-primary:hover {
            background: var(--primary-hover);
            border-color: var(--primary-hover);
            color: #ffffff;
        }
        .btn-act-purple {
            background: #722ed1;
            border-color: #722ed1;
            color: #ffffff;
            font-weight: 600;
        }
        .btn-act-purple:hover {
            background: #9254de;
            border-color: #9254de;
            color: #ffffff;
        }
        .btn-act-success {
            background: #52c41a;
            border-color: #52c41a;
            color: #ffffff;
            font-weight: 600;
        }
        .btn-act-success:hover {
            background: #73d13d;
            border-color: #73d13d;
            color: #ffffff;
        }

        /* Batch Bar */
        .batch-bar-inline {
            display: none;
            align-items: center;
            gap: 8px;
            padding: 2px 8px;
            background: var(--badge-purple-bg);
            border: 1px solid var(--badge-purple-border);
            border-radius: 3px;
            color: var(--badge-purple-text);
            font-weight: 600;
            font-size: 10.5px;
        }

        /* Table & Excel Grid */
        .ant-table-wrapper {
            flex: 1;
            overflow: hidden;
            position: relative;
        }
        .table-scroll {
            width: 100%;
            height: 100%;
            overflow: auto;
        }

        table.excel-grid {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            font-size: 10.5px;
            table-layout: fixed;
            color: var(--text-main);
        }

        table.excel-grid thead th {
            position: sticky;
            top: 0;
            z-index: 10;
            background: var(--table-head-bg);
            color: var(--text-heading);
            font-weight: 600;
            text-transform: uppercase;
            font-size: 10px;
            letter-spacing: 0.3px;
            padding: 5px 6px;
            border-bottom: 2px solid var(--primary-border);
            border-right: 1px solid var(--border-table);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            user-select: none;
        }

        table.excel-grid thead th.sortable-th {
            cursor: pointer;
        }
        table.excel-grid thead th.sortable-th:hover {
            background: var(--row-hover);
        }
        .sort-icon {
            font-size: 9px;
            margin-left: 3px;
            color: var(--text-muted);
        }

        .col-resizer {
            position: absolute;
            top: 0;
            right: 0;
            width: 5px;
            cursor: col-resize;
            user-select: none;
            height: 100%;
            z-index: 1;
        }
        .col-resizer:hover, .col-resizer.resizing {
            background-color: var(--primary);
        }

        table.excel-grid tbody tr {
            transition: background 0.1s ease;
            cursor: pointer;
        }
        table.excel-grid tbody tr:hover td {
            background-color: var(--row-hover);
        }
        table.excel-grid tbody tr.selected-row td {
            background-color: var(--row-selected) !important;
            color: var(--row-selected-text) !important;
        }

        table.excel-grid td {
            padding: 4px 6px;
            border-bottom: 1px solid var(--border-table);
            border-right: 1px solid var(--border-table);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            font-size: 10.5px;
            vertical-align: middle;
        }

        /* Badges */
        .badge-status {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            padding: 1px 6px;
            border-radius: 3px;
            font-size: 9.5px;
            font-weight: 600;
            border: 1px solid transparent;
            white-space: nowrap;
        }
        .badge-status.badge-success {
            background: var(--badge-green-bg);
            border-color: var(--badge-green-border);
            color: var(--badge-green-text);
        }
        .badge-status.badge-warning {
            background: var(--badge-orange-bg);
            border-color: var(--badge-orange-border);
            color: var(--badge-orange-text);
        }
        .badge-status.badge-info {
            background: var(--badge-blue-bg);
            border-color: var(--badge-blue-border);
            color: var(--badge-blue-text);
        }
        .badge-status.badge-secondary {
            background: var(--bg-filter);
            border-color: var(--border-card);
            color: var(--text-muted);
        }
        .badge-status.badge-purple {
            background: var(--badge-purple-bg);
            border-color: var(--badge-purple-border);
            color: var(--badge-purple-text);
        }

        .code-badge {
            font-family: var(--font-mono);
            font-weight: 600;
            font-size: 10.5px;
            padding: 1px 5px;
            background: var(--bg-filter);
            border: 1px solid var(--border-card);
            border-radius: 3px;
            display: inline-block;
        }
        .code-parent {
            background: var(--badge-purple-bg);
            border-color: var(--badge-purple-border);
            color: var(--badge-purple-text);
            font-weight: 700;
        }
        .code-variant {
            background: #fff7ed;
            border-color: #fed7aa;
            color: #9a3412;
            text-decoration: line-through;
            opacity: 0.85;
        }

        .diff-uraian {
            font-size: 9.5px;
            color: #d97706;
            margin-top: 1px;
            font-style: italic;
        }

        .tx-badge {
            font-size: 9.5px;
            font-weight: 600;
            padding: 1px 5px;
            border-radius: 3px;
            background: var(--bg-filter);
            color: var(--text-muted);
            display: inline-flex;
            align-items: center;
            gap: 3px;
        }
        .tx-badge.has-tx {
            background: var(--badge-blue-bg);
            color: var(--badge-blue-text);
            border: 1px solid var(--badge-blue-border);
        }

        /* Footer & Pagination */
        .card-footer {
            padding: 3px 10px;
            background: var(--bg-filter);
            border-top: 1px solid var(--border-card);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-shrink: 0;
            font-size: 10.5px;
        }

        .pagination-btns {
            display: flex;
            gap: 3px;
        }

        .page-btn {
            padding: 1px 7px;
            height: 22px;
            border-radius: 3px;
            border: 1px solid var(--border-card);
            background: var(--bg-card);
            color: var(--text-main);
            font-size: 10px;
            font-family: inherit;
            cursor: pointer;
            transition: all 0.15s;
        }
        .page-btn:hover:not(:disabled) {
            border-color: var(--primary);
            color: var(--primary);
        }
        .page-btn.active {
            background: var(--primary);
            border-color: var(--primary);
            color: #fff;
            font-weight: 600;
        }
        .page-btn:disabled {
            opacity: 0.4;
            cursor: not-allowed;
        }
    </style>
</head>
<body>

<div class="reconcile-card">
    <!-- Header Card -->
    <div class="ant-card-head">
        <div class="ant-card-head-title">
            <i class="fa-solid fa-code-compare" style="color: var(--primary);"></i>
            <span>Winline ERP Compare — Master Barang</span>
            
            <div class="header-left-tools">
                <!-- Winline Live Connection Indicator -->
                <div class="live-pill" title="Koneksi Microsoft SQL Server Winline ERP (192.168.170.254 / FRAMASDB)">
                    <span class="live-dot" style="<?= $isWinlineLive ? '' : 'background: #ff4d4f; box-shadow: 0 0 6px #ff4d4f;' ?>"></span>
                    <span><?= $isWinlineLive ? 'Winline Live' : 'Disconnected' ?></span>
                </div>

                <!-- Plant Selector -->
                <div class="plant-select-box">
                    <label><i class="fa-solid fa-industry"></i></label>
                    <select id="plantSelect" onchange="changePlant(this.value)">
                        <?php foreach ($framasPlants as $pCode => $pName): ?>
                            <option value="<?= $pCode ?>" <?= ($reqCmp === $pCode) ? 'selected' : '' ?>>
                                <?= $pCode ?> - <?= htmlspecialchars($pName) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>

        <!-- Inline KPI Chips in Header -->
        <div class="kpi-chips-wrap">
            <div class="kpi-chip" onclick="switchFilterTab('all')" id="kpi-all" title="Semua Master BC">
                <span>Total Master:</span>
                <span class="kpi-chip-val text-primary" id="kpi-val-all">-</span>
            </div>
            <div class="kpi-chip active-chip" onclick="switchFilterTab('varian')" id="kpi-varian" title="Varian Ada Parent (c011)">
                <span>Varian Parent:</span>
                <span class="kpi-chip-val text-purple" id="kpi-val-varian">-</span>
            </div>
            <div class="kpi-chip" onclick="switchFilterTab('desc_diff')" id="kpi-desc" title="Selisih Uraian">
                <span>Beda Uraian:</span>
                <span class="kpi-chip-val text-orange" id="kpi-val-desc">-</span>
            </div>
            <div class="kpi-chip" onclick="switchFilterTab('match')" id="kpi-match" title="Sinkron Sempurna">
                <span>Match:</span>
                <span class="kpi-chip-val text-green" id="kpi-val-match">-</span>
            </div>
            <div class="kpi-chip" onclick="switchFilterTab('only_bc')" id="kpi-onlybc" title="Hanya di Master BC">
                <span>Hanya BC:</span>
                <span class="kpi-chip-val text-muted" id="kpi-val-onlybc">-</span>
            </div>

            <!-- Quick Action Buttons -->
            <button class="btn-act btn-act-purple" onclick="openWinlineExplorer()" title="Katalog Winline ERP (376k+ SKU)">
                <i class="fa-solid fa-magnifying-glass"></i> Explorer
            </button>
            <button class="btn-act" onclick="syncWinlineCache()" title="Perbarui Data Cache dari Server Winline ERP">
                <i class="fa-solid fa-rotate" id="syncIcon"></i> Sync
            </button>
            <button class="btn-act btn-act-success" onclick="exportExcel()" title="Export Excel">
                <i class="fa-solid fa-file-excel"></i> Excel
            </button>
        </div>
    </div>

    <!-- Filter & Toolbar Panel -->
    <div class="filter-panel">
        <div class="filter-group">
            <!-- Tabs as compact pills -->
            <div class="tab-pills">
                <button class="tab-pill active tab-varian" id="tab-btn-varian" onclick="switchFilterTab('varian')">
                    <i class="fa-solid fa-code-fork"></i> Varian Ada Parent
                    <span class="badge-status badge-purple" style="padding: 0 4px; font-size: 9px;" id="tab-cnt-varian">0</span>
                </button>
                <button class="tab-pill" id="tab-btn-all" onclick="switchFilterTab('all')">
                    <i class="fa-solid fa-list"></i> Semua Master
                    <span class="badge-status badge-secondary" style="padding: 0 4px; font-size: 9px;" id="tab-cnt-all">0</span>
                </button>
                <button class="tab-pill" id="tab-btn-desc_diff" onclick="switchFilterTab('desc_diff')">
                    <i class="fa-solid fa-pen-to-square"></i> Beda Uraian
                    <span class="badge-status badge-warning" style="padding: 0 4px; font-size: 9px;" id="tab-cnt-desc">0</span>
                </button>
                <button class="tab-pill" id="tab-btn-match" onclick="switchFilterTab('match')">
                    <i class="fa-solid fa-check"></i> Match
                    <span class="badge-status badge-success" style="padding: 0 4px; font-size: 9px;" id="tab-cnt-match">0</span>
                </button>
                <button class="tab-pill" id="tab-btn-only_bc" onclick="switchFilterTab('only_bc')">
                    <i class="fa-solid fa-database"></i> Hanya BC
                    <span class="badge-status badge-secondary" style="padding: 0 4px; font-size: 9px;" id="tab-cnt-onlybc">0</span>
                </button>
            </div>

            <!-- Inline Batch Bar -->
            <div class="batch-bar-inline" id="batchBar">
                <i class="fa-solid fa-check-double"></i>
                <span id="selectedCountText">0 varian</span>
                <button class="btn-act btn-act-purple" style="height: 19px; padding: 0 6px; font-size: 9.5px;" onclick="executeBatchHarmonize()">
                    <i class="fa-solid fa-wand-magic-sparkles"></i> Harmonisasi ke Parent
                </button>
                <button class="btn-act" style="height: 19px; padding: 0 5px; font-size: 9.5px;" onclick="clearBatchSelection()">
                    Batal
                </button>
            </div>
        </div>

        <div class="filter-group">
            <div class="search-box-wrap">
                <i class="fa-solid fa-magnifying-glass"></i>
                <input type="text" id="searchInput" class="filter-input" placeholder="Cari kode atau uraian..." oninput="debounceSearch()">
            </div>

            <select id="limitSelect" class="filter-input" onchange="changeLimit(this.value)" style="width: 75px; cursor: pointer;">
                <option value="25">25 / hal</option>
                <option value="50" selected>50 / hal</option>
                <option value="100">100 / hal</option>
                <option value="250">250 / hal</option>
            </select>
        </div>
    </div>

    <!-- Table Grid -->
    <div class="ant-table-wrapper">
        <div class="table-scroll">
            <table class="excel-grid winline-table" id="compareTable">
                <thead>
                    <tr>
                        <th style="width: 34px; text-align: center;">
                            <input type="checkbox" id="selectAllCheckbox" onchange="toggleSelectAll(this.checked)">
                        </th>
                        <th style="width: 38px; text-align: center;" class="sortable-th" onclick="sortGridTable('compareTable', 1)">
                            # <span class="sort-icon">↕</span>
                        </th>
                        <th style="width: 140px;" class="sortable-th" onclick="sortGridTable('compareTable', 2)">
                            Status Komparasi <span class="sort-icon">↕</span>
                        </th>
                        <th style="width: 170px;" class="sortable-th" onclick="sortGridTable('compareTable', 3)">
                            Kode Barang BC <span class="sort-icon">↕</span>
                        </th>
                        <th style="width: 110px;" class="sortable-th" onclick="sortGridTable('compareTable', 4)">
                            Satuan &amp; Plant <span class="sort-icon">↕</span>
                        </th>
                        <th style="width: 150px;" class="sortable-th" onclick="sortGridTable('compareTable', 5)">
                            Kode Winline (c002) <span class="sort-icon">↕</span>
                        </th>
                        <th style="width: 170px;" class="sortable-th" onclick="sortGridTable('compareTable', 6)">
                            Parent Code (c011) <span class="sort-icon">↕</span>
                        </th>
                        <th style="width: 320px;" class="sortable-th" onclick="sortGridTable('compareTable', 7)">
                            Uraian BC vs Winline <span class="sort-icon">↕</span>
                        </th>
                        <th style="width: 100px; text-align: center;" class="sortable-th" onclick="sortGridTable('compareTable', 8)">
                            Transaksi <span class="sort-icon">↕</span>
                        </th>
                        <th style="width: 140px; text-align: right;">
                            Aksi Rekonsiliasi
                        </th>
                    </tr>
                </thead>
                <tbody id="tableBody">
                    <tr>
                        <td colspan="10" style="text-align: center; padding: 40px; color: var(--text-muted);">
                            <i class="fa-solid fa-spinner fa-spin" style="font-size: 20px; color: var(--primary);"></i>
                            <div style="margin-top: 8px; font-weight: 500;">Memuat data komparasi master barang...</div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Footer Bar -->
    <div class="card-footer">
        <div id="paginationInfo" style="color: var(--text-muted);">Menampilkan 0 dari 0 item</div>
        <div class="pagination-btns" id="paginationBtns"></div>
    </div>
</div>

<script>
    let currentPlant = <?= json_encode($reqCmp) ?>;
    let currentTab = 'varian';
    let currentPage = 1;
    let currentLimit = 50;
    let currentSearch = '';
    let debounceTimer = null;
    let currentData = [];
    let selectedItems = new Map(); // variant_code => {variant, parent, desc}

    document.addEventListener('DOMContentLoaded', function() {
        initResizableColumns('compareTable', 'winline_mat_col_widths');
        loadData();
    });

    function changePlant(p) {
        currentPlant = p;
        currentPage = 1;
        selectedItems.clear();
        updateBatchBar();
        loadData();
    }

    function switchFilterTab(tab) {
        currentTab = tab;
        currentPage = 1;
        selectedItems.clear();
        updateBatchBar();

        document.querySelectorAll('.tab-pill').forEach(b => b.classList.remove('active', 'tab-varian'));
        const activeBtn = document.getElementById('tab-btn-' + tab);
        if (activeBtn) {
            activeBtn.classList.add('active');
            if (tab === 'varian') activeBtn.classList.add('tab-varian');
        }

        document.querySelectorAll('.kpi-chip').forEach(c => c.classList.remove('active-chip'));
        const kpiCard = document.getElementById('kpi-' + (tab === 'desc_diff' ? 'desc' : (tab === 'only_bc' ? 'onlybc' : tab)));
        if (kpiCard) kpiCard.classList.add('active-chip');

        loadData();
    }

    function changeLimit(lim) {
        currentLimit = parseInt(lim);
        currentPage = 1;
        loadData();
    }

    function debounceSearch() {
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(() => {
            currentSearch = document.getElementById('searchInput').value.trim();
            currentPage = 1;
            loadData();
        }, 300);
    }

    function loadData() {
        const tbody = document.getElementById('tableBody');
        tbody.innerHTML = `<tr><td colspan="10" style="text-align:center; padding: 40px; color: var(--text-muted);">
            <i class="fa-solid fa-spinner fa-spin" style="font-size: 20px; color: var(--primary);"></i>
            <div style="margin-top: 8px; font-weight: 500;">Memuat data...</div>
        </td></tr>`;

        const params = new URLSearchParams({
            action: 'get_data',
            cmp_id: currentPlant,
            tab: currentTab,
            search: currentSearch,
            page: currentPage,
            limit: currentLimit
        });

        fetch('winline_material_compare.php?' + params.toString())
            .then(r => r.json())
            .then(res => {
                if (res.status !== 'OK') {
                    tbody.innerHTML = `<tr><td colspan="10" style="text-align:center; padding: 25px; color: #ff4d4f;">${res.message || 'Gagal memuat data.'}</td></tr>`;
                    return;
                }

                // Update KPI counters (Safe lookups)
                const k = res.kpi || {};
                const setTxt = (id, val) => { const el = document.getElementById(id); if (el) el.innerText = val; };
                setTxt('kpi-val-all', Number(k.total_bc_codes || 0).toLocaleString());
                setTxt('kpi-val-varian', Number(k.variants_with_parent || 0).toLocaleString());
                setTxt('kpi-val-desc', Number(k.desc_diff || 0).toLocaleString());
                setTxt('kpi-val-match', Number(k.exact_matches || 0).toLocaleString());
                setTxt('kpi-val-onlybc', Number(k.only_in_bc || 0).toLocaleString());

                setTxt('tab-cnt-all', Number(k.total_bc_codes || 0).toLocaleString());
                setTxt('tab-cnt-varian', Number(k.variants_with_parent || 0).toLocaleString());
                setTxt('tab-cnt-desc', Number(k.desc_diff || 0).toLocaleString());
                setTxt('tab-cnt-match', Number(k.exact_matches || 0).toLocaleString());
                setTxt('tab-cnt-onlybc', Number(k.only_in_bc || 0).toLocaleString());

                currentData = res.data;
                renderTable(res.data, res.pagination);
            })
            .catch(err => {
                tbody.innerHTML = `<tr><td colspan="10" style="text-align:center; padding: 25px; color: #ff4d4f;">Terjadi kesalahan: ${err.message}</td></tr>`;
            });
    }

    function renderTable(items, pagination) {
        const tbody = document.getElementById('tableBody');
        if (!items || items.length === 0) {
            tbody.innerHTML = `<tr><td colspan="10" style="text-align:center; padding: 40px; color: var(--text-muted);">
                <i class="fa-solid fa-inbox" style="font-size: 26px; margin-bottom: 6px;"></i>
                <div style="font-weight: 500;">Tidak ada data yang sesuai filter saat ini.</div>
            </td></tr>`;
            renderPagination(pagination);
            return;
        }

        let html = '';
        const startNo = (pagination.current_page - 1) * pagination.limit + 1;

        items.forEach((it, idx) => {
            const no = startNo + idx;
            const isSelected = selectedItems.has(it.kode_barang);
            const hasParent = !!it.winline_parent && it.status === 'VARIAN_HAS_PARENT';

            let actionHtml = '';
            if (hasParent) {
                actionHtml = `
                    <button class="btn-act btn-act-purple" style="height: 20px; padding: 0 6px; font-size: 9.5px;" onclick="openHarmonizeModal('${encodeURIComponent(it.kode_barang)}', '${encodeURIComponent(it.winline_parent)}', '${encodeURIComponent(it.winline_desc || it.uraian_bc)}')">
                        <i class="fa-solid fa-wand-magic-sparkles"></i> Selaraskan
                    </button>
                `;
            } else if (it.status === 'DESC_MISMATCH') {
                actionHtml = `
                    <button class="btn-act" style="height: 20px; padding: 0 6px; font-size: 9.5px; color: var(--primary);" onclick="updateDescription('${encodeURIComponent(it.kode_barang)}', '${encodeURIComponent(it.winline_desc)}')">
                        <i class="fa-solid fa-pen"></i> Update Uraian
                    </button>
                `;
            } else {
                actionHtml = `<span style="color: var(--text-muted); font-size: 10px;"><i class="fa-solid fa-check"></i> Sesuai</span>`;
            }

            // Diff Uraian
            let uraianHtml = `<div><strong>${escapeHtml(it.uraian_bc)}</strong></div>`;
            if (it.winline_desc && it.winline_desc !== it.uraian_bc) {
                uraianHtml += `<div class="diff-uraian"><i class="fa-solid fa-arrow-right-arrow-left"></i> Winline: <strong>${escapeHtml(it.winline_desc)}</strong></div>`;
            }

            // Parent Code Display
            let parentHtml = '-';
            if (it.winline_parent) {
                if (hasParent) {
                    parentHtml = `
                        <div style="display: flex; align-items: center; gap: 4px;">
                            <span class="code-badge code-parent">
                                <i class="fa-solid fa-arrow-right"></i> ${escapeHtml(it.winline_parent)}
                            </span>
                        </div>
                    `;
                } else {
                    parentHtml = `<span class="code-badge">${escapeHtml(it.winline_parent)}</span>`;
                }
            }

            html += `
                <tr>
                    <td style="text-align: center;">
                        ${hasParent ? `<input type="checkbox" class="row-checkbox" value="${escapeHtml(it.kode_barang)}" data-parent="${escapeHtml(it.winline_parent)}" ${isSelected ? 'checked' : ''} onchange="toggleRowSelection(this)">` : '<span style="color:var(--border-table);">-</span>'}
                    </td>
                    <td style="text-align: center; color: var(--text-muted);">${no}</td>
                    <td>
                        <span class="badge-status badge-${it.status_badge}">
                            ${escapeHtml(it.status_label)}
                        </span>
                    </td>
                    <td>
                        <span class="code-badge ${hasParent ? 'code-variant' : ''}">
                            ${escapeHtml(it.kode_barang)}
                        </span>
                    </td>
                    <td>
                        <span style="font-weight: 700; color: var(--primary);">${escapeHtml(it.satuan || '-')}</span>
                        <span style="font-size: 9.5px; color: var(--text-muted); margin-left: 3px;">
                            (${escapeHtml(it.plants)})
                        </span>
                    </td>
                    <td>
                        ${it.winline_code ? `<span class="code-badge">${escapeHtml(it.winline_code)}</span>` : '<span style="color:var(--text-muted); font-style:italic;">Tidak Ada</span>'}
                    </td>
                    <td>${parentHtml}</td>
                    <td>${uraianHtml}</td>
                    <td style="text-align: center;">
                        <span class="tx-badge ${it.total_tx > 0 ? 'has-tx' : ''}" title="1A/1B: ${it.tx_1ab2} | Issue: ${it.tx_issue} | SO: ${it.tx_so}">
                            <i class="fa-solid fa-receipt"></i> ${it.total_tx}
                        </span>
                    </td>
                    <td style="text-align: right;">${actionHtml}</td>
                </tr>
            `;
        });

        tbody.innerHTML = html;
        attachRowSelection('compareTable');
        renderPagination(pagination);
    }

    function renderPagination(p) {
        const info = document.getElementById('paginationInfo');
        const btns = document.getElementById('paginationBtns');

        const start = p.total_rows === 0 ? 0 : (p.current_page - 1) * p.limit + 1;
        const end = Math.min(p.total_rows, p.current_page * p.limit);
        info.innerText = `Menampilkan ${start} - ${end} dari total ${p.total_rows.toLocaleString()} item`;

        let html = '';
        if (p.total_pages > 1) {
            html += `<button class="page-btn" ${p.current_page === 1 ? 'disabled' : ''} onclick="goToPage(1)"><i class="fa-solid fa-angles-left"></i></button>`;
            html += `<button class="page-btn" ${p.current_page === 1 ? 'disabled' : ''} onclick="goToPage(${p.current_page - 1})"><i class="fa-solid fa-angle-left"></i></button>`;

            const minP = Math.max(1, p.current_page - 2);
            const maxP = Math.min(p.total_pages, p.current_page + 2);

            for (let i = minP; i <= maxP; i++) {
                html += `<button class="page-btn ${i === p.current_page ? 'active' : ''}" onclick="goToPage(${i})">${i}</button>`;
            }

            html += `<button class="page-btn" ${p.current_page === p.total_pages ? 'disabled' : ''} onclick="goToPage(${p.current_page + 1})"><i class="fa-solid fa-angle-right"></i></button>`;
            html += `<button class="page-btn" ${p.current_page === p.total_pages ? 'disabled' : ''} onclick="goToPage(${p.total_pages})"><i class="fa-solid fa-angles-right"></i></button>`;
        }
        btns.innerHTML = html;
    }

    function goToPage(page) {
        currentPage = page;
        loadData();
    }

    // Selection Handlers
    function toggleRowSelection(cb) {
        const v = cb.value;
        const p = cb.getAttribute('data-parent');
        if (cb.checked) {
            selectedItems.set(v, { variant: v, parent: p });
        } else {
            selectedItems.delete(v);
        }
        updateBatchBar();
    }

    function toggleSelectAll(checked) {
        document.querySelectorAll('.row-checkbox').forEach(cb => {
            cb.checked = checked;
            const v = cb.value;
            const p = cb.getAttribute('data-parent');
            if (checked) {
                selectedItems.set(v, { variant: v, parent: p });
            } else {
                selectedItems.delete(v);
            }
        });
        updateBatchBar();
    }

    function clearBatchSelection() {
        selectedItems.clear();
        document.querySelectorAll('.row-checkbox').forEach(cb => cb.checked = false);
        document.getElementById('selectAllCheckbox').checked = false;
        updateBatchBar();
    }

    function updateBatchBar() {
        const bar = document.getElementById('batchBar');
        const txt = document.getElementById('selectedCountText');
        if (selectedItems.size > 0) {
            bar.style.display = 'inline-flex';
            txt.innerText = `${selectedItems.size} varian dipilih`;
        } else {
            bar.style.display = 'none';
        }
    }

    // Modal Harmonisasi Individual
    function openHarmonizeModal(encVariant, encParent, encDesc) {
        const variant = decodeURIComponent(encVariant);
        const parent = decodeURIComponent(encParent);
        const desc = decodeURIComponent(encDesc);

        Swal.fire({
            title: 'Memeriksa Dampak Transaksi...',
            html: `Menghitung baris transaksi terdampak untuk kode varian <b>${escapeHtml(variant)}</b>...`,
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        const formData = new FormData();
        formData.append('action', 'preview_harmonize');
        formData.append('cmp_id', currentPlant);
        formData.append('target_code', parent);
        formData.append('variant_codes', JSON.stringify([variant]));

        fetch('winline_material_compare.php', { method: 'POST', body: formData })
            .then(r => r.json())
            .then(res => {
                if (res.status !== 'OK') {
                    Swal.fire('Error', res.message || 'Gagal memuat preview.', 'error');
                    return;
                }

                const prev = res.preview;
                const contentHtml = `
                    <div style="text-align: left; font-size: 12px; line-height: 1.5;">
                        <div style="padding: 10px; background: #faf5ff; border: 1px solid #e9d5ff; border-radius: 6px; margin-bottom: 12px;">
                            <div style="font-size: 10px; text-transform: uppercase; font-weight: 700; color: #722ed1;">Perubahan Kode Barang:</div>
                            <div style="display: flex; align-items: center; gap: 8px; margin-top: 4px;">
                                <span style="font-family: monospace; font-weight: 700; color: #b91c1c; text-decoration: line-through;">${escapeHtml(variant)}</span>
                                <i class="fa-solid fa-arrow-right" style="color: #722ed1;"></i>
                                <span style="font-family: monospace; font-weight: 800; color: #059669; font-size: 13px;">${escapeHtml(parent)}</span>
                            </div>
                            <div style="font-size: 10.5px; color: #64748b; margin-top: 3px;">Deskripsi: <b>${escapeHtml(desc)}</b></div>
                        </div>

                        <div style="font-weight: 700; color: #0f172a; margin-bottom: 6px;">
                            <i class="fa-solid fa-table-list"></i> Tabel Transaksi Terdampak:
                        </div>
                        <table style="width: 100%; border-collapse: collapse; font-size: 11.5px;">
                            <tr style="border-bottom: 1px solid #e2e8f0; padding: 4px 0;">
                                <td style="padding: 4px 0;">IT Inventory (<code>bc_1ab2</code>):</td>
                                <td style="text-align: right; font-weight: 700; color: #0284c7;">${prev.bc_1ab2} baris</td>
                            </tr>
                            <tr style="border-bottom: 1px solid #e2e8f0;">
                                <td style="padding: 4px 0;">Mutasi Produksi (<code>bc_issue_dtl</code>):</td>
                                <td style="text-align: right; font-weight: 700; color: #0284c7;">${prev.bc_issue_dtl} baris</td>
                            </tr>
                            <tr style="border-bottom: 1px solid #e2e8f0;">
                                <td style="padding: 4px 0;">Stock Opname (<code>bc_so0 & bc_so</code>):</td>
                                <td style="text-align: right; font-weight: 700; color: #0284c7;">${prev.bc_so0 + prev.bc_so} baris</td>
                            </tr>
                            <tr style="border-bottom: 1px solid #e2e8f0;">
                                <td style="padding: 4px 0;">Traceability Bahan Baku (<code>bc_ceisa_tracebb</code>):</td>
                                <td style="text-align: right; font-weight: 700; color: #0284c7;">${prev.bc_ceisa_tracebb} baris</td>
                            </tr>
                            <tr>
                                <td style="padding: 4px 0;">Master Data Varian (<code>bc_material</code>):</td>
                                <td style="text-align: right; font-weight: 700; color: #dc2626;">Dibersihkan (${prev.bc_material_variants} SKU)</td>
                            </tr>
                        </table>
                    </div>
                `;

                Swal.fire({
                    title: 'Konfirmasi Harmonisasi ke Parent Winline',
                    html: contentHtml,
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonText: '<i class="fa-solid fa-check"></i> Eksekusi Penyelarasan',
                    cancelButtonText: 'Batal',
                    confirmButtonColor: '#722ed1',
                    cancelButtonColor: '#64748b'
                }).then(actionRes => {
                    if (actionRes.isConfirmed) {
                        executeHarmonize(variant, parent);
                    }
                });
            })
            .catch(err => {
                Swal.fire('Error', err.message, 'error');
            });
    }

    function executeHarmonize(variant, parent) {
        Swal.fire({
            title: 'Mengeksekusi Harmonisasi...',
            text: 'Memperbarui seluruh data tabel transaksi...',
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        const formData = new FormData();
        formData.append('action', 'execute_harmonize');
        formData.append('cmp_id', currentPlant);
        formData.append('target_code', parent);
        formData.append('variant_codes', JSON.stringify([variant]));

        fetch('winline_material_compare.php', { method: 'POST', body: formData })
            .then(r => r.json())
            .then(res => {
                if (res.status === 'OK') {
                    Swal.fire('Berhasil!', res.message, 'success').then(() => {
                        selectedItems.delete(variant);
                        updateBatchBar();
                        loadData();
                    });
                } else {
                    Swal.fire('Gagal', res.message || 'Eksekusi gagal.', 'error');
                }
            })
            .catch(err => Swal.fire('Error', err.message, 'error'));
    }

    // Batch Harmonisasi
    function executeBatchHarmonize() {
        if (selectedItems.size === 0) return;

        const pairs = Array.from(selectedItems.values());
        Swal.fire({
            title: 'Batch Harmonisasi Massal',
            html: `Anda akan menyelaraskan <b>${pairs.length} varian</b> ke masing-masing Parent Code Winline.<br><br>Seluruh tabel transaksi akan diselaraskan secara atomik. Lanjutkan?`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: `<i class="fa-solid fa-wand-magic-sparkles"></i> Ya, Selaraskan ${pairs.length} Varian`,
            cancelButtonText: 'Batal',
            confirmButtonColor: '#722ed1',
            cancelButtonColor: '#64748b'
        }).then(r => {
            if (r.isConfirmed) {
                Swal.fire({
                    title: 'Memproses Batch Harmonisasi...',
                    text: 'Harap tunggu hingga proses transaksi selesai...',
                    allowOutsideClick: false,
                    didOpen: () => Swal.showLoading()
                });

                const formData = new FormData();
                formData.append('action', 'batch_harmonize');
                formData.append('cmp_id', currentPlant);
                formData.append('pairs', JSON.stringify(pairs));

                fetch('winline_material_compare.php', { method: 'POST', body: formData })
                    .then(res => res.json())
                    .then(res => {
                        if (res.status === 'OK') {
                            Swal.fire('Batch Berhasil!', res.message, 'success').then(() => {
                                clearBatchSelection();
                                loadData();
                            });
                        } else {
                            Swal.fire('Gagal', res.message, 'error');
                        }
                    })
                    .catch(err => Swal.fire('Error', err.message, 'error'));
            }
        });
    }

    // Update Uraian dari Winline
    function updateDescription(encCode, encDesc) {
        const code = decodeURIComponent(encCode);
        const desc = decodeURIComponent(encDesc);

        Swal.fire({
            title: 'Update Uraian Barang dari Winline',
            html: `Apakah Anda ingin mengupdate uraian barang <b>${escapeHtml(code)}</b> di Master Bea Cukai menjadi:<br><br><div style="padding: 6px 10px; background: #e0f2fe; border: 1px solid #bae6fd; border-radius: 4px; font-weight: 700; color: #0369a1;">${escapeHtml(desc)}</div>`,
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Ya, Update Uraian',
            cancelButtonText: 'Batal',
            confirmButtonColor: '#1890ff'
        }).then(r => {
            if (r.isConfirmed) {
                const formData = new FormData();
                formData.append('action', 'update_description');
                formData.append('cmp_id', currentPlant);
                formData.append('kode_barang', code);
                formData.append('new_uraian', desc);

                fetch('winline_material_compare.php', { method: 'POST', body: formData })
                    .then(res => res.json())
                    .then(res => {
                        if (res.status === 'OK') {
                            Swal.fire('Berhasil!', res.message, 'success').then(() => loadData());
                        } else {
                            Swal.fire('Gagal', res.message, 'error');
                        }
                    })
                    .catch(err => Swal.fire('Error', err.message, 'error'));
            }
        });
    }

    // Live Winline Explorer Modal
    function openWinlineExplorer() {
        Swal.fire({
            title: '<i class="fa-solid fa-magnifying-glass"></i> Live Winline Explorer (376k+ SKU)',
            html: `
                <div style="text-align: left; font-size: 11px;">
                    <p style="color: var(--text-muted); margin-bottom: 8px;">Cari item langsung ke database SQL Server Winline ERP untuk melihat kode induk atau import ke Master Bea Cukai:</p>
                    <div style="display: flex; gap: 6px; margin-bottom: 10px;">
                        <input type="text" id="swalExplorerSearch" class="swal2-input" placeholder="Masukkan kode barang atau kata kunci (mis: FI80CONT)..." style="margin: 0; width: 100%; font-size: 12px; height: 32px;">
                        <button type="button" class="btn-act btn-act-primary" onclick="searchWinlineLive()" style="height: 32px; padding: 0 14px;">
                            <i class="fa-solid fa-search"></i> Cari
                        </button>
                    </div>
                    <div id="explorerResultsContainer" style="max-height: 360px; overflow-y: auto; border: 1px solid var(--border-card); border-radius: 4px; padding: 4px;">
                        <div style="text-align: center; padding: 30px; color: var(--text-muted);">
                            <i class="fa-solid fa-barcode" style="font-size: 26px; margin-bottom: 6px;"></i>
                            <div>Ketik kode atau nama barang lalu klik Cari</div>
                        </div>
                    </div>
                </div>
            `,
            width: '800px',
            showConfirmButton: false,
            showCloseButton: true
        });

        setTimeout(() => {
            const inp = document.getElementById('swalExplorerSearch');
            if (inp) {
                inp.focus();
                inp.addEventListener('keyup', (e) => {
                    if (e.key === 'Enter') searchWinlineLive();
                });
            }
        }, 100);
    }

    function searchWinlineLive() {
        const inp = document.getElementById('swalExplorerSearch');
        const term = inp ? inp.value.trim() : '';
        const container = document.getElementById('explorerResultsContainer');

        if (term.length < 2) {
            container.innerHTML = `<div style="text-align:center; padding: 15px; color: #ff4d4f;">Masukkan minimal 2 karakter untuk pencarian.</div>`;
            return;
        }

        container.innerHTML = `<div style="text-align:center; padding: 25px; color: var(--text-muted);">
            <i class="fa-solid fa-spinner fa-spin" style="font-size: 20px; color: var(--primary);"></i>
            <div style="margin-top: 8px;">Mencari di SQL Server Winline ERP...</div>
        </div>`;

        fetch(`winline_material_compare.php?action=winline_search&term=${encodeURIComponent(term)}`)
            .then(r => r.json())
            .then(res => {
                if (res.status !== 'OK') {
                    container.innerHTML = `<div style="text-align:center; padding: 15px; color: #ff4d4f;">${res.message || 'Gagal mencari.'}</div>`;
                    return;
                }

                if (!res.data || res.data.length === 0) {
                    container.innerHTML = `<div style="text-align:center; padding: 25px; color: var(--text-muted);">Tidak ditemukan item Winline dengan kata kunci tersebut.</div>`;
                    return;
                }

                let h = `
                    <table style="width: 100%; border-collapse: collapse; font-size: 10.5px; text-align: left;">
                        <thead>
                            <tr style="background: var(--bg-filter); border-bottom: 1px solid var(--border-card); color: var(--text-heading);">
                                <th style="padding: 5px 6px;">Kode Winline</th>
                                <th style="padding: 5px 6px;">Parent Code</th>
                                <th style="padding: 5px 6px;">Uraian Barang</th>
                                <th style="padding: 5px 6px; text-align: center;">Status BC</th>
                                <th style="padding: 5px 6px; text-align: right;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                `;

                res.data.forEach(item => {
                    let statusBc = '';
                    let actionBtn = '';

                    if (item.in_bc) {
                        statusBc = `<span class="badge-status badge-success"><i class="fa-solid fa-check"></i> Sudah Terdaftar</span>`;
                        actionBtn = `<span style="color:var(--text-muted); font-size:9.5px;">Plant: ${escapeHtml(item.bc_info.PLANTS)}</span>`;
                    } else {
                        statusBc = `<span class="badge-status badge-secondary">Belum Ada</span>`;
                        actionBtn = `
                            <button type="button" class="btn-act btn-act-primary" style="height: 20px; padding: 0 6px; font-size: 9.5px;" onclick="importToBc('${escapeHtml(item.c002)}', '${escapeHtml(item.c003)}')">
                                <i class="fa-solid fa-plus"></i> Import ke BC
                            </button>
                        `;
                    }

                    h += `
                        <tr style="border-bottom: 1px solid var(--border-card);">
                            <td style="padding: 5px 6px; font-family: monospace; font-weight: 700;">${escapeHtml(item.c002)}</td>
                            <td style="padding: 5px 6px; font-family: monospace;">
                                ${item.c011 ? `<span class="code-badge ${item.is_variant ? 'code-parent' : ''}">${escapeHtml(item.c011)}</span>` : '-'}
                            </td>
                            <td style="padding: 5px 6px;">${escapeHtml(item.c003)}</td>
                            <td style="padding: 5px 6px; text-align: center;">${statusBc}</td>
                            <td style="padding: 5px 6px; text-align: right;">${actionBtn}</td>
                        </tr>
                    `;
                });

                h += `</tbody></table>`;
                container.innerHTML = h;
            })
            .catch(err => {
                container.innerHTML = `<div style="text-align:center; padding: 15px; color: #ff4d4f;">${err.message}</div>`;
            });
    }

    function importToBc(code, desc) {
        Swal.fire({
            title: 'Import ke Master Barang Bea Cukai',
            html: `
                <div style="text-align: left; font-size: 11px;">
                    <p style="margin-bottom: 8px;">Item: <b style="font-family: monospace;">${escapeHtml(code)}</b><br>Deskripsi: <b>${escapeHtml(desc)}</b></p>
                    <div style="margin-top: 8px;">
                        <label style="font-weight: 600; color: var(--text-heading); display: block; margin-bottom: 3px;">Target Plant:</label>
                        <select id="swalTargetPlant" class="swal2-select" style="margin: 0; width: 100%; font-size: 11px; height: 30px;">
                            <option value="${currentPlant}" selected>${currentPlant} (Plant Aktif)</option>
                            <option value="ALL">Semua Plant Framas (FRM-1, FRM-2, FRM-3, PDPLB)</option>
                            <option value="FRM-1">FRM-1</option>
                            <option value="FRM-2">FRM-2</option>
                            <option value="FRM-3">FRM-3</option>
                            <option value="PDPLB">PDPLB</option>
                        </select>
                    </div>
                    <div style="margin-top: 8px;">
                        <label style="font-weight: 600; color: var(--text-heading); display: block; margin-bottom: 3px;">Kode Satuan:</label>
                        <input type="text" id="swalUnit" class="swal2-input" value="PCE" style="margin: 0; width: 100%; font-size: 11px; height: 30px; text-transform: uppercase;">
                    </div>
                    <div style="margin-top: 8px;">
                        <label style="font-weight: 600; color: var(--text-heading); display: block; margin-bottom: 3px;">Klasifikasi Barang:</label>
                        <select id="swalKlas" class="swal2-select" style="margin: 0; width: 100%; font-size: 11px; height: 30px;">
                            <option value="BAHAN BAKU" selected>BAHAN BAKU</option>
                            <option value="BAHAN PENOLONG">BAHAN PENOLONG</option>
                            <option value="BARANG JADI">BARANG JADI</option>
                            <option value="MESIN/PERALATAN">MESIN/PERALATAN</option>
                            <option value="SUKU CADANG">SUKU CADANG</option>
                            <option value="CETAKAN/MOLD">CETAKAN/MOLD</option>
                            <option value="SCRAP/SISA">SCRAP/SISA</option>
                        </select>
                    </div>
                </div>
            `,
            showCancelButton: true,
            confirmButtonText: '<i class="fa-solid fa-save"></i> Simpan ke bc_material',
            cancelButtonText: 'Batal',
            confirmButtonColor: '#1890ff',
            preConfirm: () => {
                return {
                    plant: document.getElementById('swalTargetPlant').value,
                    unit: document.getElementById('swalUnit').value.trim().toUpperCase(),
                    klas: document.getElementById('swalKlas').value
                };
            }
        }).then(r => {
            if (r.isConfirmed) {
                const data = r.value;
                const formData = new FormData();
                formData.append('action', 'import_to_bc');
                formData.append('cmp_id', currentPlant);
                formData.append('target_plant', data.plant);
                formData.append('kode_barang', code);
                formData.append('uraian', desc);
                formData.append('satuan', data.unit);
                formData.append('klas', data.klas);

                fetch('winline_material_compare.php', { method: 'POST', body: formData })
                    .then(res => res.json())
                    .then(res => {
                        if (res.status === 'OK') {
                            Swal.fire('Berhasil!', res.message, 'success').then(() => {
                                loadData();
                                searchWinlineLive();
                            });
                        } else {
                            Swal.fire('Gagal', res.message, 'error');
                        }
                    })
                    .catch(err => Swal.fire('Error', err.message, 'error'));
            }
        });
    }

    // Sync Winline Cache
    function syncWinlineCache() {
        const icon = document.getElementById('syncIcon');
        icon.classList.add('fa-spin');

        Swal.fire({
            title: 'Sinkronisasi Winline Cache...',
            text: 'Menghubungkan ke Microsoft SQL Server Winline ERP dan memperbarui metadata 8.000+ kode barang...',
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        fetch('winline_material_compare.php?action=sync_cache')
            .then(r => r.json())
            .then(res => {
                icon.classList.remove('fa-spin');
                if (res.status === 'OK') {
                    Swal.fire('Sinkronisasi Sukses!', res.message, 'success').then(() => loadData());
                } else {
                    Swal.fire('Gagal', res.message, 'error');
                }
            })
            .catch(err => {
                icon.classList.remove('fa-spin');
                Swal.fire('Error', err.message, 'error');
            });
    }

    // Export Excel
    function exportExcel() {
        const params = new URLSearchParams({
            action: 'export_excel',
            cmp_id: currentPlant,
            tab: currentTab,
            search: currentSearch
        });
        window.location.href = 'winline_material_compare.php?' + params.toString();
    }

    function escapeHtml(text) {
        if (!text) return '';
        return String(text)
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    // Resizable columns
    function initResizableColumns(tableId, storageKey) {
        const table = document.getElementById(tableId);
        if (!table) return;
        const ths = table.querySelectorAll('thead th');
        const savedWidths = JSON.parse(localStorage.getItem(storageKey) || '{}');

        ths.forEach((th, idx) => {
            if (savedWidths[idx]) th.style.width = savedWidths[idx] + 'px';
            if (idx === 0 || idx === ths.length - 1) return; // skip checkbox and action

            const resizer = document.createElement('div');
            resizer.className = 'col-resizer';
            th.style.position = 'relative';
            th.appendChild(resizer);

            let startX, startWidth;
            resizer.addEventListener('mousedown', function(e) {
                e.stopPropagation();
                startX = e.pageX;
                startWidth = th.offsetWidth;
                resizer.classList.add('resizing');

                function onMouseMove(e) {
                    const newW = Math.max(30, startWidth + (e.pageX - startX));
                    th.style.width = newW + 'px';
                }

                function onMouseUp() {
                    resizer.classList.remove('resizing');
                    document.removeEventListener('mousemove', onMouseMove);
                    document.removeEventListener('mouseup', onMouseUp);
                    const widths = {};
                    ths.forEach((t, i) => { widths[i] = t.offsetWidth; });
                    localStorage.setItem(storageKey, JSON.stringify(widths));
                }

                document.addEventListener('mousemove', onMouseMove);
                document.addEventListener('mouseup', onMouseUp);
            });
        });
    }

    // Sort table by column index
    function sortGridTable(tableId, colIndex) {
        const table = document.getElementById(tableId);
        if (!table) return;
        const tbody = table.querySelector('tbody');
        const rows = Array.from(tbody.querySelectorAll('tr'));
        if (rows.length <= 1) return;

        const th = table.querySelectorAll('thead th')[colIndex];
        const currentAsc = th.getAttribute('data-sort-asc') === 'true';
        const newAsc = !currentAsc;

        // Reset all sort icons
        table.querySelectorAll('thead th .sort-icon').forEach(icon => icon.textContent = '↕');
        th.setAttribute('data-sort-asc', newAsc);
        const icon = th.querySelector('.sort-icon');
        if (icon) icon.textContent = newAsc ? '▲' : '▼';

        rows.sort((a, b) => {
            const cellA = a.children[colIndex] ? a.children[colIndex].innerText.trim() : '';
            const cellB = b.children[colIndex] ? b.children[colIndex].innerText.trim() : '';
            const numA = parseFloat(cellA.replace(/[^0-9.-]/g, ''));
            const numB = parseFloat(cellB.replace(/[^0-9.-]/g, ''));

            if (!isNaN(numA) && !isNaN(numB) && cellA === String(numA) && cellB === String(numB)) {
                return newAsc ? numA - numB : numB - numA;
            }
            return newAsc ? cellA.localeCompare(cellB) : cellB.localeCompare(cellA);
        });

        rows.forEach(r => tbody.appendChild(r));
    }

    // Highlight row on click
    function attachRowSelection(tableId) {
        const table = document.getElementById(tableId);
        if (!table) return;
        table.querySelectorAll('tbody tr').forEach(tr => {
            tr.addEventListener('click', function(e) {
                if (e.target.tagName === 'INPUT' || e.target.tagName === 'BUTTON' || e.target.closest('button')) return;
                table.querySelectorAll('tbody tr').forEach(r => r.classList.remove('selected-row'));
                this.classList.add('selected-row');
            });
        });
    }
</script>
<script src="/assets/winline_i18n.js"></script>
</body>
</html>