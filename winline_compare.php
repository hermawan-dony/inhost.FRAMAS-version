<?php
/**
 * CEISA 4.0 - Add-on Module: Winline Compare & IDN (Incoming Delivery Note)
 * File: winline_compare.php
 * 
 * Modul terintegrasi Winline ERP PT Framas Indonesia:
 * 1. IDN (Incoming Delivery Note):
 *    - Query live dari Microsoft SQL Server Winline (FRAMASDB @ 192.168.170.254)
 *    - Mengambil data penerimaan barang masuk supplier (cwldata..t025, t026, t002, t023)
 *    - Filter default: per HARI INI dengan dukungan date-range & quick presets
 * 2. IDN vs IT Inventory (Winline Compare):
 *    - Rekonsiliasi ringkasan harian (Daily Summary) dan detail per transaksi
 *    - Membandingkan IDN Winline dengan Dokumen Pemasukan Pabean:
 *      * Pilihan Sumber: Tabel bc_1ab2 (IT Inventory) ATAU bc_ceisa_data (Sync CEISA 4.0)
 *      * Jenis Dokumen Inbound: BC 4.0, BC 2.3, BC 1.6, BC 2.6.2, BC 2.7 IN
 *    - Kalkulasi selisih dokumen & qty per hari, indikator MATCH / SELISIH / HANYA DI WINLINE / HANYA DI PABEAN
 *    - Modal drill-down perbandingan dua sisi (Side-by-Side Reconciliation)
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/app_settings_helper.php';
require_once __DIR__ . '/winline_helper.php';

$isAdmin = !empty($_SESSION['is_admin']) || (isset($_GET['is_admin']) && $_GET['is_admin'] === '1');
$sessionCmpId = $_POST['cmp_id'] ?? ($_GET['cmp_id'] ?? ($_SESSION['company_cmp_id'] ?? 'FRM-1'));
$activeTab = trim($_REQUEST['tab'] ?? ($_GET['tab'] ?? 'idn'));
if (!in_array($activeTab, ['idn', 'compare'])) {
    $activeTab = 'idn';
}
$defaultSource = trim($_REQUEST['source'] ?? 'bc_ceisa_data');

$escCmp = $koneksi->real_escape_string($sessionCmpId);

// Ambil profil perusahaan aktif
$company = [];
$resCmp = $koneksi->query("SELECT * FROM bc_ceisa_company WHERE cmp_id = '$escCmp' LIMIT 1");
if ($resCmp && $rC = $resCmp->fetch_assoc()) {
    $company = $rC;
}

// Master Plant Framas
$framasPlants = [
    'ALL'   => 'Semua Plant Framas (FRM 1, 2, 3, PDPLB)',
    'FRM-1' => 'PT FRAMAS INDONESIA (Plant 1 MM2100)',
    'FRM-2' => 'PT FRAMAS INDONESIA (Plant 2 Kenari DS5)',
    'FRM-3' => 'PT FRAMAS INDONESIA (Plant 3 DS6)',
    'PDPLB' => 'PT FRAMAS INDONESIA (PLB MM2100)'
];

$action = trim($_REQUEST['action'] ?? '');

// =========================================================================
// API 1: AMBIL DATA IDN (Incoming Delivery Note) DARI WINLINE SQL SERVER
// =========================================================================
if ($action === 'get_idn_data') {
    header('Content-Type: application/json; charset=utf-8');

    $tglAwal = trim($_REQUEST['tgl_awal'] ?? date('Y-m-d'));
    $tglAkhir = trim($_REQUEST['tgl_akhir'] ?? date('Y-m-d'));
    $search = trim($_REQUEST['search'] ?? '');

    $conn = getWinlineDb();
    if (!$conn) {
        echo json_encode([
            'status'  => 'ERROR',
            'message' => 'Gagal terhubung ke database Winline SQL Server (192.168.170.254). Periksa koneksi LAN/VPN Anda.'
        ]);
        exit;
    }

    $sql = "SELECT 
        CONVERT(varchar(10), t025.c029, 20) AS idn_dt, 
        t025.c045 AS dn_no, 
        t025.c044 AS po_number, 
        (CASE WHEN LEFT(t025.c045, 5) = 'IDNSC' OR t025.c044 LIKE 'POSC%' THEN 'Subcon' ELSE 'Pembelian' END) AS trx_type,
        CONVERT(varchar(10), t025.c059, 20) AS order_dt, 
        t025.c004 AS supplier_name, 
        t025.c021 AS vendor,
        t026.c114 AS seq, 
        t026.c003 AS item_code, 
        t026.c004 AS item_name,
        t026.c005 AS qty 
    FROM cwldata..t025 t025, cwldata..t026 t026, cwldata..t002 t002 
    WHERE t025.c021 = t026.c044  
      AND t025.mesocomp = t026.mesocomp
      AND t025.mesocomp = t002.mesocomp
      AND t025.c022 = t026.c045 
      AND t025.c029 BETWEEN ? AND ?
      AND LEFT(t025.c045, 3) = 'IDN'
      AND t026.c003 <> 'TEXT'
      AND t026.c055 <> 13
      AND (t026.c005 > 0) 
      AND t025.mesoyear = t002.mesoyear 	
      AND (CASE t025.c041 WHEN 0 THEN 1 ELSE t025.c041 END) = t002.c017
    ORDER BY dn_no, seq";

    $params = [$tglAwal, $tglAkhir];
    $stmt = sqlsrv_query($conn, $sql, $params);

    if (!$stmt) {
        $errs = sqlsrv_errors();
        $msg = !empty($errs[0]['message']) ? $errs[0]['message'] : 'Gagal mengeksekusi kueri Winline IDN.';
        echo json_encode(['status' => 'ERROR', 'message' => $msg]);
        exit;
    }

    $rows = [];
    $dnSet = [];
    $poSet = [];
    $supplierSet = [];
    $totQty = 0;

    $sLower = strtolower($search);

    while ($r = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $dnNo = trim($r['dn_no'] ?? '');
        $poNo = trim($r['po_number'] ?? '');
        $splr = trim($r['supplier_name'] ?? '');
        $iCode = trim($r['item_code'] ?? '');
        $iName = trim($r['item_name'] ?? '');
        $q = (float)($r['qty'] ?? 0);

        // Filter search jika ada
        if (!empty($sLower)) {
            $haystack = strtolower("$dnNo $poNo $splr $iCode $iName");
            if (strpos($haystack, $sLower) === false) {
                continue;
            }
        }

        $dnSet[$dnNo] = true;
        if (!empty($poNo)) $poSet[$poNo] = true;
        if (!empty($splr)) $supplierSet[$splr] = true;
        $totQty += $q;

        $rows[] = [
            'idn_dt'        => trim($r['idn_dt'] ?? ''),
            'dn_no'         => $dnNo,
            'po_number'     => $poNo,
            'trx_type'      => trim($r['trx_type'] ?? 'Pembelian'),
            'order_dt'      => trim($r['order_dt'] ?? ''),
            'supplier_name' => $splr,
            'vendor'        => trim($r['vendor'] ?? ''),
            'seq'           => (int)($r['seq'] ?? 0),
            'item_code'     => $iCode,
            'item_name'     => $iName,
            'qty'           => $q
        ];
    }

    echo json_encode([
        'status' => 'OK',
        'data'   => $rows,
        'kpi'    => [
            'total_rows'      => count($rows),
            'total_dn'        => count($dnSet),
            'total_po'        => count($poSet),
            'total_suppliers' => count($supplierSet),
            'total_qty'       => $totQty
        ]
    ]);
    exit;
}

// =========================================================================
// API 2: AMBIL SUMMARY KOMPARASI HARIAN (IDN vs IT INVENTORY / CEISA)
// =========================================================================
if ($action === 'get_compare_summary') {
    header('Content-Type: application/json; charset=utf-8');

    $tglAwal  = trim($_REQUEST['tgl_awal'] ?? date('Y-m-d'));
    $tglAkhir = trim($_REQUEST['tgl_akhir'] ?? date('Y-m-d'));
    $source   = trim($_REQUEST['source'] ?? 'bc_ceisa_data'); // default 'bc_ceisa_data' (CEISA 4.0 Sync)
    $plant    = trim($_REQUEST['plant'] ?? 'ALL');
    $statusFilter = trim($_REQUEST['status_filter'] ?? 'ALL');

    // Dokumen Pemasukan yang dipilih (default: 40, 23, 16, 262, 27)
    $docsReq = $_REQUEST['doc_types'] ?? ['40', '23', '16', '262', '27'];
    if (is_string($docsReq)) {
        $docsReq = explode(',', $docsReq);
    }
    $cleanDocs = [];
    foreach ($docsReq as $d) {
        $d = trim($d);
        if (in_array($d, ['40', '23', '16', '262', '27', '20'])) {
            $cleanDocs[] = $d;
        }
    }
    if (empty($cleanDocs)) {
        $cleanDocs = ['40', '23', '16', '262', '27'];
    }

    // 1. Ambil Ringkasan Harian dari Winline SQL Server (Semua IDN: Pembelian & Subcon)
    $winlineDaily = [];
    $conn = getWinlineDb();
    if ($conn) {
        $sqlWinline = "SELECT 
            CONVERT(varchar(10), t025.c029, 20) AS idn_dt, 
            (CASE WHEN LEFT(t025.c045, 5) = 'IDNSC' OR t025.c044 LIKE 'POSC%' THEN 'Subcon' ELSE 'Pembelian' END) AS trx_type,
            COUNT(DISTINCT t025.c045) AS cnt_dn,
            COUNT(DISTINCT t025.c044) AS cnt_po,
            COUNT(*) AS cnt_item,
            COALESCE(SUM(t026.c005), 0) AS tot_qty
        FROM cwldata..t025 t025, cwldata..t026 t026, cwldata..t002 t002 
        WHERE t025.c021 = t026.c044  
          AND t025.mesocomp = t026.mesocomp
          AND t025.mesocomp = t002.mesocomp
          AND t025.c022 = t026.c045 
          AND t025.c029 BETWEEN ? AND ?
          AND LEFT(t025.c045, 3) = 'IDN'
          AND t026.c003 <> 'TEXT'
          AND t026.c055 <> 13
          AND (t026.c005 > 0) 
          AND t025.mesoyear = t002.mesoyear 	
          AND (CASE t025.c041 WHEN 0 THEN 1 ELSE t025.c041 END) = t002.c017
        GROUP BY CONVERT(varchar(10), t025.c029, 20), (CASE WHEN LEFT(t025.c045, 5) = 'IDNSC' OR t025.c044 LIKE 'POSC%' THEN 'Subcon' ELSE 'Pembelian' END)";

        $stmtW = sqlsrv_query($conn, $sqlWinline, [$tglAwal, $tglAkhir]);
        if ($stmtW) {
            while ($r = sqlsrv_fetch_array($stmtW, SQLSRV_FETCH_ASSOC)) {
                $dt = trim($r['idn_dt'] ?? '');
                $trx = trim($r['trx_type'] ?? 'Pembelian');
                if (!empty($dt)) {
                    if (!isset($winlineDaily[$dt])) {
                        $winlineDaily[$dt] = [
                            'cnt_dn'    => 0,
                            'cnt_po'    => 0,
                            'cnt_item'  => 0,
                            'tot_qty'   => 0,
                            'pembelian' => ['cnt' => 0, 'qty' => 0],
                            'subcon'    => ['cnt' => 0, 'qty' => 0]
                        ];
                    }
                    $c_dn = (int)($r['cnt_dn'] ?? 0);
                    $q_dn = (float)($r['tot_qty'] ?? 0);
                    $winlineDaily[$dt]['cnt_dn'] += $c_dn;
                    $winlineDaily[$dt]['cnt_po'] += (int)($r['cnt_po'] ?? 0);
                    $winlineDaily[$dt]['cnt_item'] += (int)($r['cnt_item'] ?? 0);
                    $winlineDaily[$dt]['tot_qty'] += $q_dn;

                    if ($trx === 'Subcon') {
                        $winlineDaily[$dt]['subcon']['cnt'] += $c_dn;
                        $winlineDaily[$dt]['subcon']['qty'] += $q_dn;
                    } else {
                        $winlineDaily[$dt]['pembelian']['cnt'] += $c_dn;
                        $winlineDaily[$dt]['pembelian']['qty'] += $q_dn;
                    }
                }
            }
        }
    }

    // 2. Ambil Ringkasan Harian dari Database Lokal Pabean (MySQL framasbc)
    $customsDaily = [];
    $docInSql = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $cleanDocs)) . "'";
    $escTglAwal = $koneksi->real_escape_string($tglAwal);
    $escTglAkhir = $koneksi->real_escape_string($tglAkhir);

    // Filter plant
    $plantSqlBc1a = "";
    $plantSqlCeisa = "";
    if ($plant !== 'ALL' && !empty($plant)) {
        $escPlant = $koneksi->real_escape_string($plant);
        $plantSqlBc1a = "AND cmp_id = '{$escPlant}'";
        $plantSqlCeisa = "AND d.cmp_id = '{$escPlant}'";
    }

    if ($source === 'bc_1ab2') {
        // Sumber: Tabel bc_1ab2 (IT Inventory Pemasukan: MUTLAK AB = 'A')
        $sqlCust = "SELECT 
            DATE(TANGGAL_DAFTAR) AS tgl,
            BC AS kode_dokumen,
            COUNT(DISTINCT NOMOR_DAFTAR) AS cnt_dok,
            COUNT(*) AS cnt_item,
            COALESCE(SUM(QTY), 0) AS tot_qty
        FROM bc_1ab2 
        WHERE AB = 'A' 
          AND BC IN ({$docInSql})
          {$plantSqlBc1a}
          AND TANGGAL_DAFTAR BETWEEN '{$escTglAwal}' AND '{$escTglAkhir}'
        GROUP BY DATE(TANGGAL_DAFTAR), BC";

        $resCust = $koneksi->query($sqlCust);
        if ($resCust) {
            while ($r = $resCust->fetch_assoc()) {
                $dt = trim($r['tgl'] ?? '');
                $kdok = trim($r['kode_dokumen'] ?? '');
                if (!empty($dt)) {
                    if (!isset($customsDaily[$dt])) {
                        $customsDaily[$dt] = [
                            'cnt_dok'   => 0,
                            'cnt_item'  => 0,
                            'tot_qty'   => 0,
                            'docs'      => [],
                            'pembelian' => ['cnt' => 0, 'qty' => 0],
                            'subcon'    => ['cnt' => 0, 'qty' => 0]
                        ];
                    }
                    $c_dok = (int)($r['cnt_dok'] ?? 0);
                    $q_dok = (float)($r['tot_qty'] ?? 0);
                    $customsDaily[$dt]['cnt_dok'] += $c_dok;
                    $customsDaily[$dt]['cnt_item'] += (int)($r['cnt_item'] ?? 0);
                    $customsDaily[$dt]['tot_qty'] += $q_dok;

                    if (!isset($customsDaily[$dt]['docs'][$kdok])) {
                        $customsDaily[$dt]['docs'][$kdok] = ['cnt' => 0, 'qty' => 0];
                    }
                    $customsDaily[$dt]['docs'][$kdok]['cnt'] += $c_dok;
                    $customsDaily[$dt]['docs'][$kdok]['qty'] += $q_dok;

                    if (in_array($kdok, ['262', '261'])) {
                        $customsDaily[$dt]['subcon']['cnt'] += $c_dok;
                        $customsDaily[$dt]['subcon']['qty'] += $q_dok;
                    } else {
                        $customsDaily[$dt]['pembelian']['cnt'] += $c_dok;
                        $customsDaily[$dt]['pembelian']['qty'] += $q_dok;
                    }
                }
            }
        }
    } else {
        // Sumber: Tabel bc_ceisa_data (Hasil Sinkronisasi CEISA 4.0: BC 27 BUKAN dari FRAMAS karena BC 27 FRAMAS adalah OUT)
        $sqlCust = "SELECT 
            d.tanggalDaftar AS tgl,
            d.kodeDokumen AS kode_dokumen,
            COUNT(DISTINCT d.nomorDaftar) AS cnt_dok,
            COUNT(b.seri_barang) AS cnt_item,
            COALESCE(SUM(b.jumlah_satuan), 0) AS tot_qty
        FROM bc_ceisa_data d
        LEFT JOIN bc_ceisa_barang b ON d.nomorAju = b.nomor_aju
        WHERE d.kodeDokumen IN ({$docInSql})
          {$plantSqlCeisa}
          AND d.tanggalDaftar BETWEEN '{$escTglAwal}' AND '{$escTglAkhir}'
          AND NOT (d.kodeDokumen = '27' AND (d.namaPerusahaan LIKE '%FRAMAS%' OR d.namaEntitas LIKE '%FRAMAS%' OR d.nomorAju LIKE '%FRM%'))
        GROUP BY d.tanggalDaftar, d.kodeDokumen";

        $resCust = $koneksi->query($sqlCust);
        if ($resCust) {
            while ($r = $resCust->fetch_assoc()) {
                $dt = trim($r['tgl'] ?? '');
                $kdok = trim($r['kode_dokumen'] ?? '');
                if (!empty($dt)) {
                    if (!isset($customsDaily[$dt])) {
                        $customsDaily[$dt] = [
                            'cnt_dok'   => 0,
                            'cnt_item'  => 0,
                            'tot_qty'   => 0,
                            'docs'      => [],
                            'pembelian' => ['cnt' => 0, 'qty' => 0],
                            'subcon'    => ['cnt' => 0, 'qty' => 0]
                        ];
                    }
                    $c_dok = (int)($r['cnt_dok'] ?? 0);
                    $q_dok = (float)($r['tot_qty'] ?? 0);
                    $customsDaily[$dt]['cnt_dok'] += $c_dok;
                    $customsDaily[$dt]['cnt_item'] += (int)($r['cnt_item'] ?? 0);
                    $customsDaily[$dt]['tot_qty'] += $q_dok;

                    if (!isset($customsDaily[$dt]['docs'][$kdok])) {
                        $customsDaily[$dt]['docs'][$kdok] = ['cnt' => 0, 'qty' => 0];
                    }
                    $customsDaily[$dt]['docs'][$kdok]['cnt'] += $c_dok;
                    $customsDaily[$dt]['docs'][$kdok]['qty'] += $q_dok;

                    if (in_array($kdok, ['262', '261'])) {
                        $customsDaily[$dt]['subcon']['cnt'] += $c_dok;
                        $customsDaily[$dt]['subcon']['qty'] += $q_dok;
                    } else {
                        $customsDaily[$dt]['pembelian']['cnt'] += $c_dok;
                        $customsDaily[$dt]['pembelian']['qty'] += $q_dok;
                    }
                }
            }
        }
    }

    // 3. Gabungkan Semua Tanggal (Outer Merge)
    $allDates = array_unique(array_merge(array_keys($winlineDaily), array_keys($customsDaily)));
    rsort($allDates);

    $summaryList = [];
    $totalWinlineQty = 0;
    $totalCustomsQty = 0;
    $totalWinlineDok = 0;
    $totalCustomsDok = 0;
    $cntMatch = 0;
    $cntDiff = 0;

    foreach ($allDates as $dt) {
        $w = $winlineDaily[$dt] ?? [
            'cnt_dn'   => 0, 
            'cnt_po'   => 0, 
            'cnt_item' => 0, 
            'tot_qty'  => 0,
            'pembelian' => ['cnt' => 0, 'qty' => 0],
            'subcon'    => ['cnt' => 0, 'qty' => 0]
        ];
        $c = $customsDaily[$dt] ?? [
            'cnt_dok'  => 0, 
            'cnt_item' => 0, 
            'tot_qty'  => 0,
            'docs'     => [],
            'pembelian' => ['cnt' => 0, 'qty' => 0],
            'subcon'    => ['cnt' => 0, 'qty' => 0]
        ];

        $wQty = round($w['tot_qty'], 4);
        $cQty = round($c['tot_qty'], 4);
        $wDok = $w['cnt_dn'];
        $cDok = $c['cnt_dok'];

        $diffQty = round($wQty - $cQty, 4);
        $diffDok = $wDok - $cDok;

        // Status Klasifikasi
        $status = 'MATCH';
        if ($wDok > 0 && $cDok === 0) {
            $status = 'WINLINE_ONLY';
        } elseif ($wDok === 0 && $cDok > 0) {
            $status = 'CUSTOMS_ONLY';
        } elseif (abs($diffQty) > 0.0001 || $diffDok !== 0) {
            $status = 'VARIANCE';
        } else {
            $status = 'MATCH';
        }

        if ($status === 'MATCH') {
            $cntMatch++;
        } else {
            $cntDiff++;
        }

        // Filter status jika dipilih
        if ($statusFilter !== 'ALL' && $statusFilter !== $status) {
            continue;
        }

        $totalWinlineQty += $wQty;
        $totalCustomsQty += $cQty;
        $totalWinlineDok += $wDok;
        $totalCustomsDok += $cDok;

        $summaryList[] = [
            'tanggal'           => $dt,
            'winline_dn'        => $wDok,
            'winline_po'        => $w['cnt_po'] ?? 0,
            'winline_items'     => $w['cnt_item'] ?? 0,
            'winline_qty'       => $wQty,
            'winline_breakdown' => [
                'pembelian' => $w['pembelian'] ?? ['cnt' => 0, 'qty' => 0],
                'subcon'    => $w['subcon'] ?? ['cnt' => 0, 'qty' => 0]
            ],
            'customs_dok'       => $cDok,
            'customs_items'     => $c['cnt_item'] ?? 0,
            'customs_qty'       => $cQty,
            'customs_docs'      => $c['docs'] ?? [],
            'customs_breakdown' => [
                'pembelian' => $c['pembelian'] ?? ['cnt' => 0, 'qty' => 0],
                'subcon'    => $c['subcon'] ?? ['cnt' => 0, 'qty' => 0]
            ],
            'diff_dok'          => $diffDok,
            'diff_qty'          => $diffQty,
            'status'            => $status
        ];
    }

    $totProcessed = $cntMatch + $cntDiff;
    $matchRate = $totProcessed > 0 ? round(($cntMatch / $totProcessed) * 100, 1) : 100;

    echo json_encode([
        'status' => 'OK',
        'data'   => $summaryList,
        'kpi'    => [
            'total_dates'       => count($summaryList),
            'winline_total_qty' => $totalWinlineQty,
            'customs_total_qty' => $totalCustomsQty,
            'net_qty_diff'      => round($totalWinlineQty - $totalCustomsQty, 4),
            'winline_total_dok' => $totalWinlineDok,
            'customs_total_dok' => $totalCustomsDok,
            'net_dok_diff'      => $totalWinlineDok - $totalCustomsDok,
            'match_count'       => $cntMatch,
            'variance_count'    => $cntDiff,
            'match_rate'        => $matchRate
        ]
    ]);
    exit;
}

// =========================================================================
// API 2B: CEK DOKUMEN CEISA YANG BELUM DITARIK KE STAGING H2H
// =========================================================================
if ($action === 'get_unimported_h2h') {
    header('Content-Type: application/json; charset=utf-8');
    $tglAwal  = trim($_REQUEST['tgl_awal'] ?? date('Y-m-d'));
    $tglAkhir = trim($_REQUEST['tgl_akhir'] ?? date('Y-m-d'));
    $plant    = trim($_REQUEST['plant'] ?? 'ALL');
    $docsReq  = $_REQUEST['doc_types'] ?? ['40', '23', '16', '262', '27'];
    if (is_string($docsReq)) $docsReq = explode(',', $docsReq);
    $cleanDocs = [];
    foreach ($docsReq as $d) {
        $d = trim($d);
        if (in_array($d, ['40', '23', '16', '262', '27', '20'])) $cleanDocs[] = $d;
    }
    if (empty($cleanDocs)) $cleanDocs = ['40', '23', '16', '262', '27'];
    $docInSql = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $cleanDocs)) . "'";
    $escTglAwal = $koneksi->real_escape_string($tglAwal);
    $escTglAkhir = $koneksi->real_escape_string($tglAkhir);

    $plantSqlCeisa = "";
    if ($plant !== 'ALL' && !empty($plant)) {
        $escPlant = $koneksi->real_escape_string($plant);
        $plantSqlCeisa = "AND d.cmp_id = '{$escPlant}'";
    }

    $sql = "SELECT d.nomorAju, d.nomorDaftar, d.tanggalDaftar, d.kodeDokumen, 
                   COALESCE(
                       (SELECT ge.nama_entitas 
                        FROM bc_ceisa_get_entitas ge 
                        JOIN bc_ceisa_bs_entitas bs ON bs.kode_dokumen = (CASE WHEN d.kodeDokumen = '27' THEN '27IN' ELSE d.kodeDokumen END)
                                                   AND ge.kode_entitas = bs.kode_entitas
                        WHERE ge.nomor_aju = d.nomorAju 
                        LIMIT 1),
                       (SELECT ce.nama_entitas 
                        FROM bc_ceisa_entitas ce 
                        JOIN bc_ceisa_bs_entitas bs ON bs.kode_dokumen = (CASE WHEN d.kodeDokumen = '27' THEN '27IN' ELSE d.kodeDokumen END)
                                                   AND ce.kode_entitas = bs.kode_entitas
                        WHERE ce.nomor_aju = d.nomorAju 
                        LIMIT 1),
                       (SELECT ge2.nama_entitas 
                        FROM bc_ceisa_get_entitas ge2 
                        WHERE ge2.nomor_aju = d.nomorAju 
                          AND ge2.nama_entitas NOT LIKE '%FRAMAS%'
                        LIMIT 1),
                       (SELECT ce2.nama_entitas 
                        FROM bc_ceisa_entitas ce2 
                        WHERE ce2.nomor_aju = d.nomorAju 
                          AND ce2.kode_entitas IN ('9', '5', '3')
                          AND ce2.nama_entitas NOT LIKE '%FRAMAS%'
                        ORDER BY FIELD(ce2.kode_entitas, '9', '5', '3')
                        LIMIT 1),
                       (CASE WHEN d.namaPerusahaan NOT LIKE '%FRAMAS%' AND d.namaPerusahaan != '' THEN d.namaPerusahaan ELSE NULL END),
                       (CASE WHEN d.namaEntitas NOT LIKE '%FRAMAS%' AND d.namaEntitas != '' THEN d.namaEntitas ELSE NULL END),
                       d.namaPerusahaan,
                       '-'
                   ) AS pemasok,
                   d.idHeader, d.cmp_id 
            FROM bc_ceisa_data d 
            WHERE d.kodeDokumen IN ({$docInSql}) 
              {$plantSqlCeisa} 
              AND d.tanggalDaftar BETWEEN '{$escTglAwal}' AND '{$escTglAkhir}' 
              AND NOT (d.kodeDokumen = '27' AND (d.namaPerusahaan LIKE '%FRAMAS%' OR d.namaEntitas LIKE '%FRAMAS%' OR d.nomorAju LIKE '%FRM%'))
              AND NOT EXISTS (SELECT 1 FROM bc_ceisa_header h WHERE h.nomor_aju = d.nomorAju)
            ORDER BY d.tanggalDaftar DESC, d.nomorDaftar DESC";

    $res = $koneksi->query($sql);
    $unimported = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $unimported[] = $r;
        }
    }

    echo json_encode([
        'status' => 'OK',
        'count'  => count($unimported),
        'data'   => $unimported
    ]);
    exit;
}

// =========================================================================
// API 2C: TARIK SATU DOKUMEN DARI CEISA/LNSW KE STAGING H2H
// =========================================================================
if ($action === 'import_h2h_single') {
    header('Content-Type: application/json; charset=utf-8');
    $nomor_aju = trim($_REQUEST['nomor_aju'] ?? '');
    $targetCmp = trim($_REQUEST['cmp_id'] ?? '');

    if (empty($nomor_aju)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor Pengajuan (AJU) tidak boleh kosong.']);
        exit;
    }

    $cleanAju = preg_replace('/[^a-zA-Z0-9_-]/', '', $nomor_aju);
    $escAju = $koneksi->real_escape_string($cleanAju);

    $sqlDoc = "SELECT idHeader, kodeDokumen, cmp_id FROM bc_ceisa_data WHERE nomorAju = '{$escAju}' LIMIT 1";
    $resDoc = $koneksi->query($sqlDoc);
    $rowDoc = $resDoc ? $resDoc->fetch_assoc() : null;

    $idHeader = trim($rowDoc['idHeader'] ?? '');
    if (empty($targetCmp) && !empty($rowDoc['cmp_id'])) {
        $targetCmp = $rowDoc['cmp_id'];
    } elseif (empty($targetCmp) && !empty($_SESSION['company_cmp_id'])) {
        $targetCmp = $_SESSION['company_cmp_id'];
    }
    if (empty($targetCmp)) $targetCmp = 'FRM-1';

    if (empty($idHeader)) {
        echo json_encode(['status' => 'ERROR', 'message' => "idHeader untuk AJU {$cleanAju} tidak ditemukan di bc_ceisa_data."]);
        exit;
    }

    try {
        require_once __DIR__ . '/CeisaJsonDocParser.php';
        $docArr = CeisaJsonDocParser::fetchLnswDoc($idHeader, $targetCmp);
        if (!empty($docArr['data'])) {
            $importResult = CeisaJsonDocParser::importToStaging($koneksi, $docArr, $targetCmp, true);
            echo json_encode([
                'status'    => 'OK',
                'nomor_aju' => $cleanAju,
                'cmp_id'    => $targetCmp,
                'message'   => "Dokumen {$cleanAju} berhasil ditarik ke Staging H2H!"
            ]);
            exit;
        } else {
            echo json_encode(['status' => 'ERROR', 'message' => "Respon data dokumen dari gateway LNSW kosong."]);
            exit;
        }
    } catch (Throwable $e) {
        echo json_encode(['status' => 'ERROR', 'message' => $e->getMessage()]);
        exit;
    }
}

// =========================================================================
// API 3: AMBIL DETAIL PERBANDINGAN DUA SISI PADA SATU TANGGAL
// =========================================================================
if ($action === 'get_compare_detail') {
    header('Content-Type: application/json; charset=utf-8');

    $targetDate = trim($_REQUEST['tgl'] ?? date('Y-m-d'));
    $source     = trim($_REQUEST['source'] ?? 'bc_ceisa_data'); // default 'bc_ceisa_data' (CEISA 4.0 Sync)
    $plant      = trim($_REQUEST['plant'] ?? 'ALL');

    $docsReq = $_REQUEST['doc_types'] ?? ['40', '23', '16', '262', '27'];
    if (is_string($docsReq)) $docsReq = explode(',', $docsReq);
    $cleanDocs = [];
    foreach ($docsReq as $d) {
        $d = trim($d);
        if (in_array($d, ['40', '23', '16', '262', '27', '20'])) $cleanDocs[] = $d;
    }
    if (empty($cleanDocs)) $cleanDocs = ['40', '23', '16', '262', '27'];

    // 1. Data IDN Winline pada tanggal tersebut
    $winlineItems = [];
    $conn = getWinlineDb();
    if ($conn) {
        $sqlW = "SELECT 
            t025.c045 AS dn_no, 
            t025.c044 AS po_number, 
            (CASE WHEN LEFT(t025.c045, 5) = 'IDNSC' OR t025.c044 LIKE 'POSC%' THEN 'Subcon' ELSE 'Pembelian' END) AS trx_type,
            CONVERT(varchar(10), t025.c059, 20) AS order_dt, 
            t025.c004 AS supplier_name, 
            t026.c114 AS seq, 
            t026.c003 AS item_code, 
            t026.c004 AS item_name,
            t026.c005 AS qty 
        FROM cwldata..t025 t025, cwldata..t026 t026, cwldata..t002 t002 
        WHERE t025.c021 = t026.c044  
          AND t025.mesocomp = t026.mesocomp
          AND t025.mesocomp = t002.mesocomp
          AND t025.c022 = t026.c045 
          AND t025.c029 = ?
          AND LEFT(t025.c045, 3) = 'IDN'
          AND t026.c003 <> 'TEXT'
          AND t026.c055 <> 13
          AND (t026.c005 > 0) 
          AND t025.mesoyear = t002.mesoyear 	
          AND (CASE t025.c041 WHEN 0 THEN 1 ELSE t025.c041 END) = t002.c017
        ORDER BY dn_no, seq";

        $stmtW = sqlsrv_query($conn, $sqlW, [$targetDate]);
        if ($stmtW) {
            while ($r = sqlsrv_fetch_array($stmtW, SQLSRV_FETCH_ASSOC)) {
                $winlineItems[] = [
                    'dn_no'         => trim($r['dn_no'] ?? ''),
                    'po_number'     => trim($r['po_number'] ?? ''),
                    'trx_type'      => trim($r['trx_type'] ?? 'Pembelian'),
                    'order_dt'      => trim($r['order_dt'] ?? ''),
                    'supplier_name' => trim($r['supplier_name'] ?? ''),
                    'seq'           => (int)($r['seq'] ?? 0),
                    'item_code'     => trim($r['item_code'] ?? ''),
                    'item_name'     => trim($r['item_name'] ?? ''),
                    'qty'           => (float)($r['qty'] ?? 0)
                ];
            }
        }
    }

    // 2. Data Pabean pada tanggal tersebut
    $customsItems = [];
    $docInSql = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $cleanDocs)) . "'";
    $escDate = $koneksi->real_escape_string($targetDate);

    $plantSqlBc1a = "";
    $plantSqlCeisa = "";
    if ($plant !== 'ALL' && !empty($plant)) {
        $escPlant = $koneksi->real_escape_string($plant);
        $plantSqlBc1a = "AND cmp_id = '{$escPlant}'";
        $plantSqlCeisa = "AND d.cmp_id = '{$escPlant}'";
    }

    if ($source === 'bc_1ab2') {
        $sqlC = "SELECT 
            a.BC AS kode_dokumen,
            (CASE WHEN a.BC IN ('262', '261') THEN 'Subcon' ELSE 'Pembelian' END) AS trx_type,
            a.NOMOR_DAFTAR AS nomor_daftar,
            a.TANGGAL_DAFTAR AS tanggal_daftar,
            a.NO_BUKTI AS nomor_bukti,
            a.NOMOR_PO AS nomor_po,
            COALESCE(
                NULLIF(a.NOMOR_AJU, ''),
                (SELECT h.nomor_aju FROM bc_ceisa_header h WHERE h.nomor_daftar = a.NOMOR_DAFTAR AND h.tanggal_daftar = a.TANGGAL_DAFTAR AND h.kode_dokumen = a.BC LIMIT 1),
                (SELECT d.nomorAju FROM bc_ceisa_data d WHERE d.nomorDaftar = a.NOMOR_DAFTAR AND d.tanggalDaftar = a.TANGGAL_DAFTAR AND d.kodeDokumen = a.BC LIMIT 1)
            ) AS nomor_aju,
            a.NAMA_BS AS pemasok,
            a.KODE_BARANG AS kode_barang,
            a.URAIAN AS uraian,
            a.UNIT AS sat,
            a.QTY AS qty,
            a.NILAI AS nilai,
            a.cmp_id
        FROM bc_1ab2 a
        WHERE a.AB = 'A'
          AND a.BC IN ({$docInSql})
          " . (!empty($plant) && $plant !== 'ALL' ? "AND a.cmp_id = '{$escPlant}'" : "") . "
          AND a.TANGGAL_DAFTAR = '{$escDate}'
        ORDER BY a.NOMOR_DAFTAR, a.SERI_BARANG, a.KODE_BARANG";

        $resC = $koneksi->query($sqlC);
        if ($resC) {
            while ($r = $resC->fetch_assoc()) {
                $customsItems[] = [
                    'kode_dokumen'  => $r['kode_dokumen'],
                    'trx_type'      => $r['trx_type'],
                    'nomor_daftar' => $r['nomor_daftar'],
                    'tanggal_daftar'=> $r['tanggal_daftar'],
                    'nomor_bukti'  => $r['nomor_bukti'],
                    'nomor_po'     => $r['nomor_po'],
                    'nomor_aju'    => $r['nomor_aju'],
                    'pemasok'      => $r['pemasok'],
                    'kode_barang'  => $r['kode_barang'],
                    'uraian'       => $r['uraian'],
                    'sat'          => $r['sat'],
                    'qty'          => (float)$r['qty'],
                    'nilai'        => (float)$r['nilai'],
                    'cmp_id'       => $r['cmp_id'],
                    'in_staging'   => 1
                ];
            }
        }
    } else {
        $sqlC = "SELECT 
            d.kodeDokumen AS kode_dokumen,
            (CASE WHEN d.kodeDokumen IN ('262', '261') THEN 'Subcon' ELSE 'Pembelian' END) AS trx_type,
            d.nomorDaftar AS nomor_daftar,
            d.tanggalDaftar AS tanggal_daftar,
            d.nomorAju AS nomor_aju,
            COALESCE(
                (SELECT ge.nama_entitas 
                 FROM bc_ceisa_get_entitas ge 
                 JOIN bc_ceisa_bs_entitas bs ON bs.kode_dokumen = (CASE WHEN d.kodeDokumen = '27' THEN '27IN' ELSE d.kodeDokumen END)
                                            AND ge.kode_entitas = bs.kode_entitas
                 WHERE ge.nomor_aju = d.nomorAju 
                 LIMIT 1),
                (SELECT ce.nama_entitas 
                 FROM bc_ceisa_entitas ce 
                 JOIN bc_ceisa_bs_entitas bs ON bs.kode_dokumen = (CASE WHEN d.kodeDokumen = '27' THEN '27IN' ELSE d.kodeDokumen END)
                                            AND ce.kode_entitas = bs.kode_entitas
                 WHERE ce.nomor_aju = d.nomorAju 
                 LIMIT 1),
                (SELECT ge2.nama_entitas 
                 FROM bc_ceisa_get_entitas ge2 
                 WHERE ge2.nomor_aju = d.nomorAju 
                   AND ge2.nama_entitas NOT LIKE '%FRAMAS%'
                 LIMIT 1),
                (SELECT ce2.nama_entitas 
                 FROM bc_ceisa_entitas ce2 
                 WHERE ce2.nomor_aju = d.nomorAju 
                   AND ce2.kode_entitas IN ('9', '5', '3')
                   AND ce2.nama_entitas NOT LIKE '%FRAMAS%'
                 ORDER BY FIELD(ce2.kode_entitas, '9', '5', '3')
                 LIMIT 1),
                (CASE WHEN d.namaPerusahaan NOT LIKE '%FRAMAS%' AND d.namaPerusahaan != '' THEN d.namaPerusahaan ELSE NULL END),
                (CASE WHEN d.namaEntitas NOT LIKE '%FRAMAS%' AND d.namaEntitas != '' THEN d.namaEntitas ELSE NULL END),
                d.namaPerusahaan,
                '-'
            ) AS pemasok,
            d.idHeader,
            b.kode_barang,
            b.uraian,
            b.kode_satuan AS sat,
            b.jumlah_satuan AS qty,
            b.fob AS nilai,
            d.cmp_id,
            (CASE WHEN EXISTS(SELECT 1 FROM bc_ceisa_header h WHERE h.nomor_aju = d.nomorAju) THEN 1 ELSE 0 END) AS in_staging
        FROM bc_ceisa_data d
        LEFT JOIN bc_ceisa_barang b ON d.nomorAju = b.nomor_aju
        WHERE d.kodeDokumen IN ({$docInSql})
          {$plantSqlCeisa}
          AND d.tanggalDaftar = '{$escDate}'
          AND NOT (d.kodeDokumen = '27' AND (d.namaPerusahaan LIKE '%FRAMAS%' OR d.namaEntitas LIKE '%FRAMAS%' OR d.nomorAju LIKE '%FRM%'))
        ORDER BY d.nomorDaftar, b.seri_barang";

        $resC = $koneksi->query($sqlC);
        if ($resC) {
            while ($r = $resC->fetch_assoc()) {
                $customsItems[] = [
                    'kode_dokumen'  => $r['kode_dokumen'],
                    'trx_type'      => $r['trx_type'],
                    'nomor_daftar' => $r['nomor_daftar'],
                    'tanggal_daftar'=> $r['tanggal_daftar'],
                    'nomor_bukti'  => '-',
                    'nomor_po'     => '-',
                    'nomor_aju'    => $r['nomor_aju'],
                    'pemasok'      => $r['pemasok'],
                    'kode_barang'  => $r['kode_barang'] ?: '-',
                    'uraian'       => $r['uraian'] ?: '-',
                    'sat'          => $r['sat'] ?: '-',
                    'qty'          => (float)($r['qty'] ?? 0),
                    'nilai'        => (float)($r['nilai'] ?? 0),
                    'cmp_id'       => $r['cmp_id'],
                    'idHeader'     => $r['idHeader'] ?? '',
                    'in_staging'   => (int)($r['in_staging'] ?? 0)
                ];
            }
        }
    }

    echo json_encode([
        'status'        => 'OK',
        'target_date'   => $targetDate,
        'source'        => $source,
        'winline_items' => $winlineItems,
        'customs_items' => $customsItems
    ]);
    exit;
}

// Cek status koneksi live SQL Server Winline
$isDbOnline = false;
$testConn = getWinlineDb();
if ($testConn) {
    $isDbOnline = true;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Winline Compare & IDN — PT FRAMAS INDONESIA</title>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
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
            --row-selected-border: #1890ff;
            --success: #52c41a;
            --warning: #faad14;
            --danger: #f5222d;
            --info: #13c2c2;
            --purple: #722ed1;
            color-scheme: light;
        }

        html[data-theme="dark"], body[data-theme="dark"], body.dark-mode {
            --bg-body: #141414;
            --bg-card: #1f1f1f;
            --border-card: #303030;
            --border-table: #383838;
            --table-head-bg: #1d1d1d;
            --primary: #177ddc;
            --primary-hover: #1890ff;
            --primary-bg: rgba(24, 144, 255, 0.15);
            --primary-border: #177ddc;
            --text-main: rgba(255, 255, 255, 0.85);
            --text-heading: #ffffff;
            --text-muted: rgba(255, 255, 255, 0.45);
            --bg-filter: #191919;
            --bg-input: #141414;
            --border-input: #434343;
            --row-hover: #262638;
            --row-selected: #112a45;
            --row-selected-text: #e6f7ff;
            --row-selected-border: #177ddc;
            --success: #49aa19;
            --warning: #d89614;
            --danger: #a61d24;
            --info: #13a8a8;
            --purple: #642ab5;
            color-scheme: dark;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }
        html, body {
            height: 100%;
            overflow: hidden;
        }
        body {
            font-family: 'Poppins', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 10.5px;
            line-height: 1.45;
            background: var(--bg-body);
            color: var(--text-main);
            padding: 6px 10px;
            -webkit-font-smoothing: antialiased;
        }

        /* Container Card */
        .reconcile-card {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 4px;
            box-shadow: 0 1px 2px rgba(0,0,0,0.03);
            display: flex;
            flex-direction: column;
            height: calc(100vh - 12px);
            overflow: hidden;
        }

        /* Ant Card Header */
        .ant-card-head {
            min-height: 36px;
            padding: 4px 10px;
            border-bottom: 1px solid var(--border-card);
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: var(--bg-card);
            gap: 8px;
            flex-wrap: wrap;
            flex-shrink: 0;
        }
        .ant-card-head-title {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 11px;
            font-weight: 600;
            color: var(--text-heading);
            flex-wrap: wrap;
        }
        .ant-card-head-actions {
            display: flex;
            align-items: center;
            gap: 5px;
            flex-wrap: wrap;
        }

        /* KPI Chips (Compact Metrics inline in Toolbar) */
        .kpi-chips-wrap {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            flex-wrap: wrap;
            margin-left: 4px;
        }
        .kpi-chip {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 2px;
            padding: 1px 6px;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 9.5px;
            height: 20px;
            white-space: nowrap;
        }
        .kpi-label {
            color: var(--text-muted);
            font-weight: 500;
            font-size: 8.5px;
        }
        .kpi-val {
            font-weight: 700;
            font-size: 10px;
        }

        /* Buttons (.ant-btn) */
        .ant-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 4px;
            height: 24px;
            padding: 0 8px;
            font-size: 10px;
            font-weight: 500;
            border-radius: 3px;
            border: 1px solid var(--border-input);
            background: var(--bg-card);
            color: var(--text-main);
            cursor: pointer;
            transition: all 0.2s;
            text-decoration: none;
            white-space: nowrap;
            font-family: inherit;
        }
        .ant-btn:hover {
            color: var(--primary);
            border-color: var(--primary);
        }
        .ant-btn-primary {
            background: var(--primary);
            border-color: var(--primary);
            color: #ffffff !important;
            font-weight: 600;
        }
        .ant-btn-primary:hover {
            background: var(--primary-hover);
            border-color: var(--primary-hover);
            color: #ffffff !important;
        }
        .ant-btn-success {
            background: #52c41a;
            border-color: #52c41a;
            color: #ffffff !important;
            font-weight: 600;
        }
        .ant-btn-success:hover {
            background: #73d13d;
            border-color: #73d13d;
            color: #ffffff !important;
        }
        .ant-btn-sm {
            height: 22px;
            padding: 0 6px;
            font-size: 9.5px;
        }

        /* Tab Switcher Pills in Header */
        .modal-pill-group {
            display: inline-flex;
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 3px;
            padding: 1px;
            gap: 2px;
        }
        .modal-pill-btn {
            background: transparent;
            border: none;
            padding: 2px 8px;
            font-size: 9.5px;
            font-weight: 600;
            color: var(--text-muted);
            border-radius: 2px;
            cursor: pointer;
            transition: all 0.15s ease;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-family: inherit;
        }
        .modal-pill-btn:hover {
            color: var(--primary);
        }
        .modal-pill-btn.active {
            background: var(--primary);
            color: #ffffff !important;
            box-shadow: 0 1px 2px rgba(24, 144, 255, 0.25);
        }

        /* Filter Panel */
        .filter-panel {
            display: flex;
            padding: 4px 8px;
            margin: 4px 8px 4px 8px;
            gap: 6px;
            align-items: flex-end;
            background: var(--bg-filter);
            border: 1px solid var(--border-card);
            border-radius: 3px;
            flex-wrap: wrap;
            flex-shrink: 0;
        }
        .filter-col {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }
        .filter-col label {
            font-size: 8.5px;
            font-weight: 600;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        .filter-control {
            padding: 1px 6px;
            height: 23px;
            font-size: 10px;
            border-radius: 3px;
            border: 1px solid var(--border-input);
            background-color: var(--bg-input);
            color: var(--text-main);
            outline: none;
            font-family: inherit;
        }
        .filter-control:focus {
            border-color: var(--primary);
        }

        /* Quick Date Presets */
        .quick-date-group {
            display: inline-flex;
            gap: 2px;
            align-items: center;
        }
        .btn-quick-date {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 2px;
            font-size: 8.5px;
            font-weight: 600;
            padding: 1px 5px;
            height: 16px;
            line-height: 14px;
            color: var(--text-muted);
            cursor: pointer;
            transition: all 0.15s ease;
            white-space: nowrap;
            font-family: inherit;
        }
        .btn-quick-date:hover {
            color: var(--primary);
            border-color: var(--primary);
        }
        .btn-quick-date.active {
            background: var(--primary) !important;
            color: #ffffff !important;
            border-color: var(--primary) !important;
        }

        /* Table & Excel Grid */
        .ant-table-wrapper {
            width: 100%;
            border-top: 1px solid var(--border-table);
            background: var(--bg-card);
            overflow: hidden;
            flex: 1;
            display: flex;
            flex-direction: column;
        }
        .table-scroll {
            width: 100%;
            height: 100%;
            overflow: auto;
        }
        .ant-table, table.excel-grid {
            width: 100%;
            table-layout: fixed !important;
            border-collapse: collapse !important;
            border-spacing: 0;
            font-size: 10px;
            text-align: left;
            border: 1px solid var(--border-table) !important;
        }
        .ant-table th, table.excel-grid th {
            color: var(--text-heading);
            font-weight: 600;
            background: var(--table-head-bg);
            border: 1px solid var(--border-table) !important;
            padding: 4px 6px;
            font-size: 9.5px;
            white-space: nowrap;
            position: sticky;
            top: 0;
            z-index: 10;
            overflow: hidden;
            text-overflow: ellipsis;
            box-sizing: border-box;
            position: relative;
        }
        .ant-table td, table.excel-grid td {
            border: 1px solid var(--border-table) !important;
            padding: 3px 6px;
            font-size: 10px;
            vertical-align: middle;
            color: var(--text-main);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            box-sizing: border-box;
        }
        .ant-table-tbody > tr, table.excel-grid tbody > tr {
            cursor: pointer;
            transition: background 0.15s;
        }
        .ant-table-tbody > tr:hover > td, table.excel-grid tbody > tr:hover > td {
            background: var(--row-hover) !important;
        }

        /* Selected Row Highlight */
        table.excel-grid tbody tr.selected-row td {
            background: var(--row-selected) !important;
            color: var(--row-selected-text) !important;
        }

        /* Column Resizer */
        .col-resizer {
            position: absolute;
            top: 0;
            right: 0;
            width: 5px;
            height: 100%;
            cursor: col-resize !important;
            user-select: none;
            z-index: 20;
        }
        .col-resizer:hover,
        .col-resizer.is-resizing {
            background-color: var(--primary, #1890ff);
            opacity: 0.85;
        }
        body.grid-resizing, body.grid-resizing * {
            cursor: col-resize !important;
            user-select: none !important;
        }

        /* Sortable Header */
        th.sortable-th {
            cursor: pointer;
            user-select: none;
            transition: background 0.15s, color 0.15s;
        }
        th.sortable-th:hover {
            background: var(--row-hover) !important;
            color: var(--primary) !important;
        }
        th.sortable-th .sort-icon {
            display: inline-block;
            margin-left: 3px;
            font-size: 8.5px;
            opacity: 0.35;
        }

        /* Connection indicator */
        .conn-indicator {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 10px;
            padding: 2px 8px;
            border-radius: 12px;
            font-weight: 600;
        }
        .conn-online { background: rgba(82, 196, 26, 0.15); color: #52c41a; border: 1px solid rgba(82, 196, 26, 0.3); }
        .conn-offline { background: rgba(245, 34, 45, 0.15); color: #f5222d; border: 1px solid rgba(245, 34, 45, 0.3); }
        .dot { width: 6px; height: 6px; border-radius: 50%; }
        .dot-green { background: #52c41a; box-shadow: 0 0 6px #52c41a; }
        .dot-red { background: #f5222d; }

        /* Badges & Soft Pills */
        .badge-soft {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            padding: 1px 5px;
            border-radius: 2px;
            font-size: 9px;
            font-weight: 600;
            line-height: 13px;
            white-space: nowrap;
        }
        .badge-soft-success { background: #f6ffed; color: #52c41a; border: 1px solid #b7eb8f; }
        .badge-soft-info { background: #e6f7ff; color: #1890ff; border: 1px solid #91d5ff; }
        .badge-soft-warning { background: #fffbe6; color: #faad14; border: 1px solid #ffe58f; }
        .badge-soft-danger { background: #fff1f0; color: #f5222d; border: 1px solid #ffa39e; }
        .badge-soft-gray { background: #f5f5f5; color: #8c8c8c; border: 1px solid #d9d9d9; }

        /* Clickable Metric Cell on Compare Table */
        .clickable-cell {
            cursor: pointer;
            display: inline-block;
            padding: 1px 5px;
            border-radius: 3px;
            transition: all 0.15s ease;
            user-select: none;
        }
        .clickable-cell.cell-winline {
            color: #1890ff;
            font-weight: 700;
        }
        .clickable-cell.cell-winline:hover {
            background: rgba(24, 144, 255, 0.15);
            text-decoration: underline;
        }
        .clickable-cell.cell-customs {
            color: #13c2c2;
            font-weight: 700;
        }
        .clickable-cell.cell-customs:hover {
            background: rgba(19, 194, 194, 0.18);
            text-decoration: underline;
        }
        .clickable-cell.cell-variance {
            cursor: pointer;
        }
        .clickable-cell.cell-variance:hover {
            background: rgba(250, 140, 22, 0.15);
            text-decoration: underline;
        }

        /* Two-Tier Sticky Header Fix for #tableCompare */
        #tableCompare {
            border-collapse: separate !important;
            border-spacing: 0 !important;
        }
        #tableCompare thead tr.thead-row-group th {
            position: sticky;
            top: 0;
            z-index: 10;
            height: 28px;
            line-height: 18px;
            padding: 4px 6px;
            font-size: 9.5px;
            font-weight: 700;
            box-sizing: border-box;
            border-bottom: 1px solid var(--border-table);
            white-space: nowrap;
        }
        #tableCompare thead tr.thead-row-group th.th-pinned {
            position: sticky;
            top: 0;
            z-index: 15;
            height: 54px;
            line-height: 18px;
            box-sizing: border-box;
            background: var(--table-head-bg) !important;
            color: var(--text-heading);
            vertical-align: middle;
            border-bottom: 1px solid var(--border-table) !important;
        }
        #tableCompare thead tr.thead-row-sub th {
            position: sticky;
            top: 28px;
            z-index: 10;
            height: 26px;
            line-height: 16px;
            padding: 3px 6px;
            font-size: 9px;
            font-weight: 600;
            box-sizing: border-box;
            border-bottom: 1px solid var(--border-table) !important;
            white-space: nowrap;
        }
        .th-winline-hdr { background: #e6f4ff !important; color: #0958d9 !important; text-align: center; border-left: 2px solid #1890ff !important; }
        .th-winline-sub { background: #f0f7ff !important; color: #1677ff !important; }
        .th-winline-start { border-left: 2px solid #1890ff !important; }
        .th-customs-hdr { background: #e6fffb !important; color: #08979c !important; text-align: center; border-left: 2px solid #13c2c2 !important; }
        .th-customs-sub { background: #f0fdfa !important; color: #006d75 !important; }
        .th-customs-start { border-left: 2px solid #13c2c2 !important; }
        .th-variance-hdr { background: #fff7e6 !important; color: #d46b08 !important; text-align: center; border-left: 2px solid #fa8c16 !important; }
        .th-variance-sub { background: #fffbe6 !important; color: #ad4e00 !important; }
        .th-variance-start { border-left: 2px solid #fa8c16 !important; }

        html[data-theme="dark"] #tableCompare thead tr.thead-row-group th.th-pinned, body.dark-mode #tableCompare thead tr.thead-row-group th.th-pinned {
            background: #1d1d1d !important;
            color: #d9d9d9 !important;
        }
        html[data-theme="dark"] .th-winline-hdr, body.dark-mode .th-winline-hdr { background: #112a45 !important; color: #40a9ff !important; }
        html[data-theme="dark"] .th-winline-sub, body.dark-mode .th-winline-sub { background: #0e2238 !important; color: #69b1ff !important; }
        html[data-theme="dark"] .th-customs-hdr, body.dark-mode .th-customs-hdr { background: #0f3636 !important; color: #36cfc9 !important; }
        html[data-theme="dark"] .th-customs-sub, body.dark-mode .th-customs-sub { background: #0a2525 !important; color: #5cdbd3 !important; }
        html[data-theme="dark"] .th-variance-hdr, body.dark-mode .th-variance-hdr { background: #382813 !important; color: #ffa940 !important; }
        html[data-theme="dark"] .th-variance-sub, body.dark-mode .th-variance-sub { background: #2b1d0b !important; color: #ffc069 !important; }

        .badge-doc { display: inline-block; font-family: SFMono-Regular, Consolas, Menlo, monospace; font-size: 9.5px; font-weight: 700; padding: 1px 5px; border-radius: 2px; }
        .badge-dn { background: rgba(24, 144, 255, 0.12); color: #1890ff; }
        .badge-po { background: rgba(114, 46, 209, 0.12); color: #722ed1; }
        .badge-bc { background: rgba(19, 194, 194, 0.12); color: #13c2c2; }
        .badge-seq { background: var(--table-head-bg); color: var(--text-muted); border: 1px solid var(--border-table); }

        .badge-status { font-size: 9px; font-weight: 700; padding: 1px 6px; border-radius: 10px; display: inline-flex; align-items: center; gap: 3px; }
        .status-match { background: rgba(82, 196, 26, 0.12); color: #52c41a; border: 1px solid rgba(82, 196, 26, 0.3); }
        .status-variance { background: rgba(245, 34, 45, 0.12); color: #f5222d; border: 1px solid rgba(245, 34, 45, 0.3); }
        .status-winline-only { background: rgba(24, 144, 255, 0.12); color: #1890ff; border: 1px solid rgba(24, 144, 255, 0.3); }
        .status-customs-only { background: rgba(250, 140, 22, 0.12); color: #fa8c16; border: 1px solid rgba(250, 140, 22, 0.3); }

        .diff-pos { color: #52c41a; font-weight: 700; }
        .diff-neg { color: #f5222d; font-weight: 700; }
        .diff-zero { color: var(--text-muted); }

        /* Modal Styles */
        .custom-modal-backdrop {
            position: fixed; top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.5); z-index: 1000; display: none;
            justify-content: center; align-items: center; padding: 15px;
        }
        .custom-modal-dialog {
            background: var(--bg-card); border-radius: 6px; border: 1px solid var(--border-card);
            width: 96%; max-width: 1400px; max-height: 94vh; display: flex; flex-direction: column;
            overflow: hidden; box-shadow: 0 10px 30px rgba(0,0,0,0.25);
        }
        #drilldownModal .custom-modal-dialog { height: 90vh; max-height: 860px; min-height: 580px; }
        #drilldownModal .modal-body-custom { display: flex; flex-direction: column; overflow-y: hidden; flex: 1; }
        #modalMasterGrid { flex: 0 0 220px; height: 220px; }
        #modalMasterGrid .split-pane { height: 100%; }
        .master-table-scroll { flex: 1; height: 180px; overflow-y: auto; overflow-x: auto; }
        .modal-summary-strip {
            display: grid; grid-template-columns: 1fr auto 1fr; gap: 10px;
            align-items: center; margin-bottom: 8px; padding: 6px 10px;
            background: var(--bg-filter); border: 1px solid var(--border-card); border-radius: 4px;
        }
        .summary-box { display: flex; align-items: center; gap: 8px; }
        .summary-box.winline { color: #1890ff; }
        .summary-box.customs { color: #13c2c2; }
        .summary-val { font-size: 11px; font-weight: 700; color: var(--text-main); }
        .summary-diff-badge {
            display: flex; flex-direction: column; align-items: center; justify-content: center;
            padding: 3px 10px; border-radius: 4px; font-weight: 700; font-size: 10.5px;
        }
        .diff-match { background: rgba(82, 196, 26, 0.15); color: #52c41a; border: 1px solid rgba(82, 196, 26, 0.3); }
        .diff-variance { background: rgba(245, 34, 45, 0.15); color: #f5222d; border: 1px solid rgba(245, 34, 45, 0.3); }
        .doc-pill { display: inline-flex; align-items: center; gap: 2px; padding: 1px 5px; border-radius: 2px; font-size: 9px; font-weight: 700; }
        .doc-pill-40 { background: #e6f7ff; color: #1890ff; border: 1px solid #91d5ff; }
        .doc-pill-16 { background: #e6fffb; color: #13c2c2; border: 1px solid #87e8de; }
        .doc-pill-262 { background: #fff7e6; color: #d46b08; border: 1px solid #ffd591; }
        .doc-pill-27 { background: #f6ffed; color: #389e0d; border: 1px solid #b7eb8f; }
        .doc-pill-23 { background: #f9f0ff; color: #722ed1; border: 1px solid #d3adf7; }
        .doc-pill-beli { background: #e6f7ff; color: #096dd9; border: 1px solid #91d5ff; }
        .doc-pill-subcon { background: #fff7e6; color: #d46b08; border: 1px solid #ffd591; }
        .master-row { cursor: pointer; transition: all 0.15s ease; }
        .master-row:hover { background: var(--row-hover) !important; }
        .master-row.selected-winline { background: rgba(24, 144, 255, 0.14) !important; font-weight: 600; outline: 1.5px solid #1890ff; }
        .master-row.selected-customs { background: rgba(19, 194, 194, 0.14) !important; font-weight: 600; outline: 1.5px solid #13c2c2; }
        .detail-pane-header { padding: 5px 8px; font-size: 10px; font-weight: 700; display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border-card); background: var(--table-head-bg); }
        .modal-header-custom { padding: 8px 12px; border-bottom: 1px solid var(--border-card); display: flex; justify-content: space-between; align-items: center; background: var(--table-head-bg); }
        .modal-header-custom h3 { margin: 0; font-size: 12px; font-weight: 700; display: flex; align-items: center; gap: 6px; }
        .modal-body-custom { padding: 8px 10px; overflow-y: auto; flex: 1; }
        .split-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        @media (max-width: 900px) { .split-grid { grid-template-columns: 1fr; } }
        .split-pane { background: var(--bg-card); border: 1px solid var(--border-card); border-radius: 4px; overflow: hidden; display: flex; flex-direction: column; }
        .split-pane-header { padding: 5px 8px; font-weight: 700; font-size: 10.5px; display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border-card); }
        .pane-winline-header { background: rgba(24, 144, 255, 0.1); color: #1890ff; }
        .pane-customs-header { background: rgba(19, 194, 194, 0.1); color: #13c2c2; }
        .spinner-custom { display: inline-block; width: 14px; height: 14px; border: 2px solid rgba(255,255,255,0.3); border-radius: 50%; border-top-color: #fff; animation: spin 0.8s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg); } }
        .alert-banner { background: rgba(245, 34, 45, 0.08); border: 1px solid rgba(245, 34, 45, 0.3); color: #f5222d; padding: 6px 10px; border-radius: 4px; margin-bottom: 6px; display: flex; align-items: center; gap: 8px; font-size: 10.5px; font-weight: 600; }
        .goog-te-banner-frame.skiptranslate, .goog-te-banner-frame { display: none !important; }
        #google_translate_element { display: none !important; }
        .goog-tooltip, .goog-tooltip:hover { display: none !important; }
        .goog-text-highlight { background-color: transparent !important; border: none !important; box-shadow: none !important; }
    </style>
</head>
<body data-theme="<?= htmlspecialchars($_GET['theme'] ?? 'light') ?>">
    <div class="reconcile-card">
        <!-- Ant Card Header: Title + Switcher + KPI Chips + Actions -->
        <div class="ant-card-head">
            <div class="ant-card-head-title">
                <span style="color:var(--primary); font-size:12px;"><i class="fa-solid fa-scale-balanced"></i></span>
                <span id="pageTitleText" style="font-weight:700; font-size:11px;"><?= $activeTab === 'idn' ? 'Winline ERP — IDN (Incoming Delivery Note)' : 'Winline Compare — IDN vs IT Inventory / CEISA' ?></span>
                <span class="badge-soft badge-soft-info" title="<?= htmlspecialchars($company['cmp_name'] ?? 'FRAMAS') ?>"><?= htmlspecialchars($sessionCmpId) ?></span>
                <span class="conn-indicator <?= $isDbOnline ? 'conn-online' : 'conn-offline' ?>" title="Koneksi Microsoft SQL Server Winline ERP" style="padding:1px 6px; font-size:9px;">
                    <span class="dot <?= $isDbOnline ? 'dot-green' : 'dot-red' ?>"></span>
                    <span><?= $isDbOnline ? 'FRAMASDB Online' : 'Winline Offline' ?></span>
                </span>

                <!-- Tab Switcher Pills -->
                <div class="modal-pill-group" style="margin-left:6px;">
                    <button type="button" class="modal-pill-btn <?= $activeTab === 'idn' ? 'active' : '' ?>" id="tabBtnIdn" onclick="switchViewTab('idn')">
                        <i class="fas fa-inbox"></i> IDN Winline
                    </button>
                    <button type="button" class="modal-pill-btn <?= $activeTab === 'compare' ? 'active' : '' ?>" id="tabBtnCmp" onclick="switchViewTab('compare')">
                        <i class="fas fa-balance-scale"></i> IDN vs IT Inventory
                    </button>
                </div>

                <!-- KPI Chips IDN -->
                <div class="kpi-chips-wrap" id="kpiChipsIdn" style="display: <?= $activeTab === 'idn' ? 'inline-flex' : 'none' ?>;">
                    <div class="kpi-chip" title="Total Dokumen IDN"><span class="kpi-label">IDN:</span> <span class="kpi-val" id="kpiIdnTotalDn" style="color:var(--primary);">0</span></div>
                    <div class="kpi-chip" title="Total Purchase Order"><span class="kpi-label">PO:</span> <span class="kpi-val" id="kpiIdnTotalPo" style="color:#722ed1;">0</span></div>
                    <div class="kpi-chip" title="Total Baris Item"><span class="kpi-label">Items:</span> <span class="kpi-val" id="kpiIdnTotalItems" style="color:#13c2c2;">0</span></div>
                    <div class="kpi-chip" title="Total Qty Fisik Masuk"><span class="kpi-label">Qty:</span> <span class="kpi-val" id="kpiIdnTotalQty" style="color:#52c41a;">0</span></div>
                    <div class="kpi-chip" title="Jumlah Supplier Pengirim"><span class="kpi-label">Vendor:</span> <span class="kpi-val" id="kpiIdnTotalSuppliers" style="color:#faad14;">0</span></div>
                </div>

                <!-- KPI Chips Compare -->
                <div class="kpi-chips-wrap" id="kpiChipsCompare" style="display: <?= $activeTab === 'compare' ? 'inline-flex' : 'none' ?>;">
                    <div class="kpi-chip" id="kpiChipWinline" title="Total Qty Winline IDN"><span class="kpi-label">Winline Qty:</span> <span class="kpi-val" id="kpiCmpWinlineQty" style="color:var(--primary);">0</span> <span id="kpiCmpWinlineDok" style="font-size:10px; color:var(--text-muted); margin-left:3px;">(0 Dok)</span></div>
                    <div class="kpi-chip" id="kpiChipCustoms" title="Total Qty Dokumen Pabean"><span class="kpi-label">Pabean Qty:</span> <span class="kpi-val" id="kpiCmpCustomsQty" style="color:#13c2c2;">0</span> <span id="kpiCmpCustomsDok" style="font-size:10px; color:var(--text-muted); margin-left:3px;">(0 Dok)</span></div>
                    <div class="kpi-chip" id="kpiChipNet" title="Net Selisih Qty"><span class="kpi-label">Net Selisih:</span> <span class="kpi-val" id="kpiCmpNetQty" style="color:#faad14;">0</span> <span id="kpiCmpNetDok" style="font-size:10px; color:var(--text-muted); margin-left:3px;">(0 Dok)</span></div>
                    <div class="kpi-chip" id="kpiChipMatch" title="Tingkat Keselarasan Dokumen"><span class="kpi-label">Match Rate:</span> <span class="kpi-val" id="kpiCmpMatchRate" style="color:#52c41a;">100%</span> <span id="kpiCmpMatchSummary" style="font-size:10px; color:var(--text-muted); margin-left:3px;"></span></div>
                </div>
            </div>

            <!-- Actions IDN -->
            <div class="ant-card-head-actions" id="actionsIdn" style="display: <?= $activeTab === 'idn' ? 'inline-flex' : 'none' ?>;">
                <button type="button" class="ant-btn ant-btn-success" onclick="exportIdnExcel()" title="Export Excel data IDN">
                    <i class="fas fa-file-excel"></i> Excel
                </button>
                <button type="button" class="ant-btn ant-btn-sm" onclick="resetColumnWidths('tableIdn', 'winline_idn_col_widths')" title="Kembalikan lebar kolom tabel IDN ke standar">
                    <i class="fa-solid fa-arrows-split-up-and-left"></i> Reset Kolom
                </button>
            </div>

            <!-- Actions Compare -->
            <div class="ant-card-head-actions" id="actionsCompare" style="display: <?= $activeTab === 'compare' ? 'inline-flex' : 'none' ?>;">
                <button type="button" class="ant-btn" id="btnSyncCeisaBrowse" onclick="syncCeisaBrowse()" style="background:#722ed1; color:#fff;" title="Sinkronkan daftar dokumen terbaru dari Portal CEISA 4.0">
                    <i class="fas fa-sync"></i> Sync CEISA
                </button>
                <button type="button" class="ant-btn ant-btn-primary" id="btnTarikH2hStaging" onclick="checkAndSyncH2hStaging()" title="Tarik data dokumen CEISA pada periode ini ke Staging H2H">
                    <i class="fas fa-cloud-download-alt"></i> Tarik Staging <span id="badgeUnimportedCount" style="display:none; background:#ff4d4f; color:#fff; border-radius:10px; padding:0 5px; font-size:8.5px; margin-left:3px;">0</span>
                </button>
                <button type="button" class="ant-btn ant-btn-success" onclick="exportCompareExcel()" title="Export Rekap Rekonsiliasi ke Excel">
                    <i class="fas fa-file-excel"></i> Rekap Excel
                </button>
                <button type="button" class="ant-btn ant-btn-sm" onclick="resetColumnWidths('tableCompare', 'winline_cmp_col_widths')" title="Kembalikan lebar kolom tabel Compare ke standar">
                    <i class="fa-solid fa-arrows-split-up-and-left"></i> Reset Kolom
                </button>
            </div>
        </div>

        <?php if (!$isDbOnline): ?>
        <div class="alert-banner" style="margin:4px 8px;">
            <i class="fas fa-exclamation-triangle"></i>
            <span>Peringatan: Gagal terhubung ke Microsoft SQL Server Winline ERP (IP: <code>192.168.170.254:1433</code>). Pastikan Anda terhubung ke jaringan LAN pabrik atau VPN Framas aktif.</span>
        </div>
        <?php endif; ?>

        <!-- VIEW 1: IDN (Incoming Delivery Note) -->
        <div id="view-idn" style="display: <?= $activeTab === 'idn' ? 'flex' : 'none' ?>; flex-direction:column; flex:1; overflow:hidden;">
            <!-- Filter Panel IDN -->
            <div class="filter-panel">
                <div class="filter-col">
                    <label><i class="far fa-calendar-alt"></i> Periode IDN</label>
                    <div style="display:inline-flex; align-items:center; gap:4px;">
                        <input type="date" id="idnDateFrom" class="filter-control" value="<?= date('Y-m-d') ?>" style="width: 120px;">
                        <span style="color:var(--text-muted); font-size:9.5px;">s/d</span>
                        <input type="date" id="idnDateTo" class="filter-control" value="<?= date('Y-m-d') ?>" style="width: 120px;">
                    </div>
                </div>
                <div class="filter-col">
                    <label>Preset</label>
                    <div class="quick-date-group">
                        <button type="button" class="btn-quick-date active" onclick="setPresetDate('idn', 'today')">Hari Ini</button>
                        <button type="button" class="btn-quick-date" onclick="setPresetDate('idn', 'yesterday')">Kemarin</button>
                        <button type="button" class="btn-quick-date" onclick="setPresetDate('idn', 'last7')">7 Hari</button>
                        <button type="button" class="btn-quick-date" onclick="setPresetDate('idn', 'this_month')">Bulan Ini</button>
                        <button type="button" class="btn-quick-date" onclick="setPresetDate('idn', 'last_month')">Bulan Lalu</button>
                    </div>
                </div>
                <div class="filter-col" style="flex:1; min-width:180px;">
                    <label><i class="fas fa-search"></i> Pencarian</label>
                    <input type="text" id="idnSearch" class="filter-control" placeholder="Cari No. IDN / No. PO / Supplier / Kode / Nama..." style="width:100%;">
                </div>
                <button type="button" class="ant-btn ant-btn-primary" onclick="loadIdnData()">
                    <i class="fas fa-search"></i> Tampilkan
                </button>
            </div>

            <!-- Table IDN (Excel Grid) -->
            <div class="ant-table-wrapper">
                <div class="table-scroll">
                    <table class="excel-grid winline-table" id="tableIdn">
                        <thead>
                            <tr>
                                <th data-col="no" class="sortable-th" style="width: 35px; text-align: center;" onclick="sortGridTable('tableIdn', 0, 'number')">No<span class="sort-icon"> ↕</span></th>
                                <th data-col="tgl_idn" class="sortable-th" style="width: 85px;" onclick="sortGridTable('tableIdn', 1, 'string')">Tgl IDN<span class="sort-icon"> ↕</span></th>
                                <th data-col="no_idn" class="sortable-th" style="width: 105px;" onclick="sortGridTable('tableIdn', 2, 'string')">No. IDN<span class="sort-icon"> ↕</span></th>
                                <th data-col="no_po" class="sortable-th" style="width: 100px;" onclick="sortGridTable('tableIdn', 3, 'string')">No. PO<span class="sort-icon"> ↕</span></th>
                                <th data-col="tgl_po" class="sortable-th" style="width: 85px;" onclick="sortGridTable('tableIdn', 4, 'string')">Tgl PO<span class="sort-icon"> ↕</span></th>
                                <th data-col="supplier" class="sortable-th" style="width: 220px;" onclick="sortGridTable('tableIdn', 5, 'string')">Nama Supplier / Vendor<span class="sort-icon"> ↕</span></th>
                                <th data-col="seq" class="sortable-th" style="width: 45px; text-align: center;" onclick="sortGridTable('tableIdn', 6, 'number')">Seq<span class="sort-icon"> ↕</span></th>
                                <th data-col="kode_barang" class="sortable-th" style="width: 160px;" onclick="sortGridTable('tableIdn', 7, 'string')">Kode Barang<span class="sort-icon"> ↕</span></th>
                                <th data-col="nama_barang" class="sortable-th" style="width: 240px;" onclick="sortGridTable('tableIdn', 8, 'string')">Nama / Uraian Barang<span class="sort-icon"> ↕</span></th>
                                <th data-col="qty" class="sortable-th" style="width: 90px; text-align: right;" onclick="sortGridTable('tableIdn', 9, 'number')">Qty<span class="sort-icon"> ↕</span></th>
                            </tr>
                        </thead>
                        <tbody id="tbodyIdn">
                            <tr>
                                <td colspan="10" style="text-align: center; padding: 25px; color: var(--text-muted);">
                                    <i class="fas fa-spinner fa-spin"></i> Memuat data IDN Winline...
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- VIEW 2: COMPARE -->
        <div id="view-compare" style="display: <?= $activeTab === 'compare' ? 'flex' : 'none' ?>; flex-direction:column; flex:1; overflow:hidden;">
            <!-- Filter Panel Compare -->
            <div class="filter-panel">
                <div class="filter-col">
                    <label><i class="far fa-calendar-alt"></i> Range Rekonsiliasi</label>
                    <div style="display:inline-flex; align-items:center; gap:4px;">
                        <input type="date" id="cmpDateFrom" class="filter-control" value="<?= date('Y-m-d', strtotime('-7 days')) ?>" style="width: 120px;">
                        <span style="color:var(--text-muted); font-size:9.5px;">s/d</span>
                        <input type="date" id="cmpDateTo" class="filter-control" value="<?= date('Y-m-d') ?>" style="width: 120px;">
                    </div>
                </div>
                <div class="filter-col">
                    <label>Preset</label>
                    <div class="quick-date-group">
                        <button type="button" class="btn-quick-date" onclick="setPresetDate('cmp', 'today')">Hari Ini</button>
                        <button type="button" class="btn-quick-date" onclick="setPresetDate('cmp', 'yesterday')">Kemarin</button>
                        <button type="button" class="btn-quick-date active" onclick="setPresetDate('cmp', 'last7')">7 Hari</button>
                        <button type="button" class="btn-quick-date" onclick="setPresetDate('cmp', 'this_month')">Bulan Ini</button>
                        <button type="button" class="btn-quick-date" onclick="setPresetDate('cmp', 'last_month')">Bulan Lalu</button>
                    </div>
                </div>
                <div class="filter-col">
                    <label><i class="fas fa-database"></i> Sumber Pabean</label>
                    <select id="cmpSource" class="filter-control" style="font-weight: 600;" onchange="loadCompareSummary()">
                        <option value="bc_ceisa_data" <?= ($defaultSource === 'bc_ceisa_data') ? 'selected' : '' ?>>Data Ceisa 4.0</option>
                        <option value="bc_1ab2" <?= ($defaultSource === 'bc_1ab2') ? 'selected' : '' ?>>Data IT Inventory</option>
                    </select>
                </div>
                <div class="filter-col">
                    <label><i class="fas fa-industry"></i> Plant</label>
                    <select id="cmpPlant" class="filter-control">
                        <?php foreach ($framasPlants as $pCode => $pName): ?>
                            <option value="<?= $pCode ?>" <?= $pCode === 'ALL' ? 'selected' : '' ?>><?= $pCode ?> — <?= $pName ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-col">
                    <label><i class="fas fa-file-invoice"></i> Inbound</label>
                    <div style="display:inline-flex; align-items:center; gap:5px; height:23px; padding:0 2px;">
                        <label style="margin: 0; cursor: pointer; font-size: 9.5px; display:inline-flex; align-items:center; gap:2px;"><input type="checkbox" class="doc-filter-chk" value="40" checked> 4.0</label>
                        <label style="margin: 0; cursor: pointer; font-size: 9.5px; display:inline-flex; align-items:center; gap:2px;"><input type="checkbox" class="doc-filter-chk" value="23" checked> 2.3</label>
                        <label style="margin: 0; cursor: pointer; font-size: 9.5px; display:inline-flex; align-items:center; gap:2px;"><input type="checkbox" class="doc-filter-chk" value="16" checked> 1.6</label>
                        <label style="margin: 0; cursor: pointer; font-size: 9.5px; display:inline-flex; align-items:center; gap:2px;"><input type="checkbox" class="doc-filter-chk" value="262" checked> 2.6.2</label>
                        <label style="margin: 0; cursor: pointer; font-size: 9.5px; display:inline-flex; align-items:center; gap:2px;"><input type="checkbox" class="doc-filter-chk" value="27" checked> 2.7</label>
                    </div>
                </div>
                <div class="filter-col">
                    <label><i class="fas fa-filter"></i> Filter Status</label>
                    <select id="cmpStatusFilter" class="filter-control" style="width: 125px;">
                        <option value="ALL">Semua Status</option>
                        <option value="VARIANCE">⚠️ Hanya Selisih</option>
                        <option value="MATCH">✅ Hanya Match</option>
                        <option value="WINLINE_ONLY">🔵 Hanya di Winline</option>
                        <option value="CUSTOMS_ONLY">🟠 Hanya di Pabean</option>
                    </select>
                </div>
                <button type="button" class="ant-btn ant-btn-primary" onclick="loadCompareSummary()">
                    <i class="fas fa-sync-alt"></i> Bandingkan
                </button>
            </div>

            <!-- Table Compare (Excel Grid) -->
            <div class="ant-table-wrapper">
                <div class="table-scroll">
                    <table class="excel-grid winline-table" id="tableCompare">
                        <thead>
                            <tr class="thead-row-group">
                                <th rowspan="2" data-col="cmp_tgl" class="th-pinned th-date sortable-th" style="width: 95px; text-align: center; vertical-align: middle;" onclick="sortGridTable('tableCompare', 0, 'string')">Tanggal<span class="sort-icon"> ↕</span></th>
                                <th colspan="3" class="th-winline-hdr">📥 WINLINE ERP (IDN)</th>
                                <th colspan="3" class="th-customs-hdr">🛳️ BEA CUKAI (INBOUND)</th>
                                <th colspan="2" class="th-variance-hdr">⚖️ SELISIH (VARIAN)</th>
                                <th rowspan="2" data-col="cmp_status" class="th-pinned th-status sortable-th" style="width: 120px; text-align: center; vertical-align: middle;" onclick="sortGridTable('tableCompare', 9, 'string')">Status<span class="sort-icon"> ↕</span></th>
                                <th rowspan="2" data-col="cmp_aksi" class="th-pinned th-action" style="width: 75px; text-align: center; vertical-align: middle;">Aksi</th>
                            </tr>
                            <tr class="thead-row-sub">
                                <!-- Winline -->
                                <th data-col="cmp_w_dok" class="th-winline-sub th-winline-start sortable-th" style="width: 75px; text-align: right;" onclick="sortGridTable('tableCompare', 1, 'number')">Dokumen<span class="sort-icon"> ↕</span></th>
                                <th data-col="cmp_w_item" class="th-winline-sub sortable-th" style="width: 65px; text-align: right;" onclick="sortGridTable('tableCompare', 2, 'number')">Item<span class="sort-icon"> ↕</span></th>
                                <th data-col="cmp_w_qty" class="th-winline-sub sortable-th" style="width: 95px; text-align: right;" onclick="sortGridTable('tableCompare', 3, 'number')">Total Qty<span class="sort-icon"> ↕</span></th>
                                <!-- Customs -->
                                <th data-col="cmp_c_dok" class="th-customs-sub th-customs-start sortable-th" style="width: 75px; text-align: right;" onclick="sortGridTable('tableCompare', 4, 'number')">Dokumen<span class="sort-icon"> ↕</span></th>
                                <th data-col="cmp_c_item" class="th-customs-sub sortable-th" style="width: 65px; text-align: right;" onclick="sortGridTable('tableCompare', 5, 'number')">Item<span class="sort-icon"> ↕</span></th>
                                <th data-col="cmp_c_qty" class="th-customs-sub sortable-th" style="width: 95px; text-align: right;" onclick="sortGridTable('tableCompare', 6, 'number')">Total Qty<span class="sort-icon"> ↕</span></th>
                                <!-- Selisih -->
                                <th data-col="cmp_d_dok" class="th-variance-sub th-variance-start sortable-th" style="width: 70px; text-align: right;" onclick="sortGridTable('tableCompare', 7, 'number')">Δ Dok<span class="sort-icon"> ↕</span></th>
                                <th data-col="cmp_d_qty" class="th-variance-sub sortable-th" style="width: 90px; text-align: right;" onclick="sortGridTable('tableCompare', 8, 'number')">Δ Qty<span class="sort-icon"> ↕</span></th>
                            </tr>
                        </thead>
                        <tbody id="tbodyCompare">
                            <tr>
                                <td colspan="11" style="text-align: center; padding: 25px; color: var(--text-muted);">
                                    Silakan klik tombol "Bandingkan Data" untuk memproses rekonsiliasi.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
<div class="custom-modal-backdrop" id="drilldownModal">
        <div class="custom-modal-dialog">
            <div class="modal-header-custom" style="padding: 8px 14px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                <h3 style="margin:0; font-size:12.5px; font-weight:700;">
                    <i class="fas fa-balance-scale" style="color: var(--primary);"></i>
                    <span>Rekonsiliasi Master-Detail Tanggal: <strong id="modalDateTitle" style="color: var(--primary);">-</strong></span>
                    <span id="modalSourceBadge" style="font-size:9.5px; font-weight:600; padding:1px 6px; border-radius:4px; margin-left:6px; background:#e6f7ff; color:#1890ff; border:1px solid #91d5ff;">-</span>
                </h3>

                <!-- Controls Sisi -->
                <div style="display:inline-flex; align-items:center; gap:8px;">
                    <div class="modal-pill-group">
                        <button type="button" class="modal-pill-btn active" id="btnSideBoth" onclick="switchModalSide('both')" title="Tampilkan perbandingan kedua sisi berdampingan">
                            <i class="fas fa-columns"></i> Dua Sisi
                        </button>
                        <button type="button" class="modal-pill-btn" id="btnSideWinline" onclick="switchModalSide('winline')" title="Hanya tampilkan IDN Winline ERP">
                            <i class="fas fa-inbox"></i> Hanya Winline
                        </button>
                        <button type="button" class="modal-pill-btn" id="btnSideCustoms" onclick="switchModalSide('customs')" title="Hanya tampilkan Dokumen Pabean">
                            <i class="fas fa-passport"></i> Hanya Pabean
                        </button>
                    </div>
                </div>

                <button type="button" onclick="closeDrilldownModal()" style="background:none; border:none; font-size:18px; cursor:pointer; color:var(--text-muted);">&times;</button>
            </div>
            <div class="modal-body-custom">
                <!-- Summary Strip Perbandingan Dokumen IDN vs Dokumen BC -->
                <div class="modal-summary-strip" id="modalSummaryStrip">
                    <div class="summary-box winline">
                        <i class="fas fa-inbox" style="font-size:16px;"></i>
                        <div>
                            <div style="font-size:10px; text-transform:uppercase; font-weight:700; letter-spacing:0.5px;">Winline IDN</div>
                            <div class="summary-val"><span id="sumWinlineDocs">0</span> Dokumen &bull; <span id="sumWinlineQty">0.00</span> Qty</div>
                        </div>
                    </div>
                    <div class="summary-diff-badge diff-match" id="summaryDiffBadge">
                        <span><i class="fas fa-balance-scale"></i> <span id="sumDiffDocs">0 Dokumen</span></span>
                        <span style="font-size:10px; font-weight:600;">(<span id="sumDiffQty">Selisih: 0.00 Qty</span>)</span>
                    </div>
                    <div class="summary-box customs">
                        <i class="fas fa-passport" style="font-size:16px;"></i>
                        <div>
                            <div style="font-size:10px; text-transform:uppercase; font-weight:700; letter-spacing:0.5px;">Dokumen Pabean (<span id="paneCustomsSourceLabel">Data IT Inventory</span>)</div>
                            <div class="summary-val"><span id="sumCustomsDocs">0</span> Dokumen &bull; <span id="sumCustomsQty">0.00</span> Qty</div>
                        </div>
                    </div>
                </div>

                <!-- Rekap Dokumen & Filter Jenis Transaksi (Pembelian vs Subcon) -->
                <div class="modal-rekap-bar" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; padding:6px 12px; background:var(--header-bg); border:1px solid var(--border-color); border-radius:6px; margin-bottom:10px;">
                    <div style="display:inline-flex; align-items:center; gap:6px; flex-wrap:wrap;">
                        <span style="font-size:10px; font-weight:700; color:var(--text-muted); text-transform:uppercase;"><i class="fas fa-filter"></i> Filter:</span>
                        <div class="modal-pill-group" style="padding:2px;">
                            <button type="button" class="modal-pill-btn active" id="btnFilterTrxAll" onclick="setModalTrxFilter('ALL')">
                                Semua Transaksi (<span id="rekapTrxAllTotal">0</span>)
                            </button>
                            <button type="button" class="modal-pill-btn" id="btnFilterTrxPembelian" onclick="setModalTrxFilter('Pembelian')">
                                <i class="fas fa-shopping-cart"></i> Pembelian (<span id="rekapTrxBeliTotal">0</span> IDN vs <span id="rekapTrxBcBeliTotal">0</span> BC)
                            </button>
                            <button type="button" class="modal-pill-btn" id="btnFilterTrxSubcon" onclick="setModalTrxFilter('Subcon')">
                                <i class="fas fa-sync-alt"></i> Subcon (<span id="rekapTrxSubconTotal">0</span> IDN vs <span id="rekapTrxBcSubconTotal">0</span> BC)
                            </button>
                        </div>
                    </div>
                    <div id="modalBcBreakdownWrap" style="display:inline-flex; align-items:center; gap:5px; flex-wrap:wrap;">
                        <!-- Breakdown Dokumen BC -->
                    </div>
                </div>

                <!-- BAGIAN 1: HEADER DOKUMEN (MASTER LIST) -->
                <div class="split-grid" id="modalMasterGrid">
                    <!-- Master Kiri: Daftar Dokumen IDN -->
                    <div class="split-pane" id="paneWinlineMaster">
                        <div class="split-pane-header pane-winline-header">
                            <span><i class="fas fa-file-invoice"></i> <strong>Header IDN Winline</strong> (<span id="paneWinlineMasterCount">0 Dokumen</span>)</span>
                            <span style="font-size:9.5px; opacity:0.85;"><i class="fas fa-hand-pointer"></i> Klik baris untuk detail</span>
                        </div>
                        <div class="master-table-scroll">
                            <table class="winline-table master-table" id="tableWinlineMaster">
                                <thead>
                                    <tr>
                                        <th style="width: 80px;">No. IDN</th>
                                        <th style="width: 65px; text-align: center;">Jenis</th>
                                        <th style="width: 75px;">No. PO</th>
                                        <th>Supplier</th>
                                        <th style="width: 70px;">Tgl Order</th>
                                        <th style="width: 45px; text-align: center;">Item</th>
                                        <th style="width: 70px; text-align: right;">Total Qty</th>
                                    </tr>
                                </thead>
                                <tbody id="tbodyWinlineMaster">
                                    <tr><td colspan="7" style="text-align:center; padding:15px; color:var(--text-muted);">Memuat dokumen...</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Master Kanan: Daftar Dokumen Pabean -->
                    <div class="split-pane" id="paneCustomsMaster">
                        <div class="split-pane-header pane-customs-header" style="display:flex; justify-content:space-between; align-items:center;">
                            <span><i class="fas fa-file-invoice-dollar"></i> <strong>Header Dokumen Pabean</strong> (<span id="paneCustomsMasterCount">0 Dokumen</span>)</span>
                            <div style="display:inline-flex; align-items:center; gap:6px;">
                                <button type="button" id="btnPullAllModal" class="btn-custom btn-primary" onclick="pullAllModalH2h()" style="display:none; height:20px; padding:0 8px; font-size:9.5px; font-weight:600;" title="Tarik semua dokumen yang belum ada di staging secara otomatis">
                                    <i class="fas fa-cloud-download-alt"></i> ⚡ Tarik Semua Belum Staging (<span id="unStagedCount">0</span>)
                                </button>
                                <span style="font-size:9.5px; opacity:0.85;"><i class="fas fa-hand-pointer"></i> Klik baris untuk detail</span>
                            </div>
                        </div>
                        <div class="master-table-scroll">
                            <table class="winline-table master-table" id="tableCustomsMaster">
                                <thead>
                                    <tr>
                                        <th style="width: 45px;">BC</th>
                                        <th style="width: 65px; text-align: center;">Jenis</th>
                                        <th style="width: 140px;">No. Daftar / No. AJU</th>
                                        <th style="width: 75px;">Tanggal</th>
                                        <th>Pemasok / Pengirim (NAMA_BS)</th>
                                        <th style="width: 45px; text-align: center;">Item</th>
                                        <th style="width: 70px; text-align: right;">Total Qty</th>
                                        <th style="width: 75px; text-align: center;">Status</th>
                                    </tr>
                                </thead>
                                <tbody id="tbodyCustomsMaster">
                                    <tr><td colspan="8" style="text-align:center; padding:15px; color:var(--text-muted);">Memuat dokumen...</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- BAGIAN 2: DETAIL ITEM DOKUMEN (CHILD DETAIL) -->
                <div class="split-grid" id="modalDetailGrid" style="margin-top: 10px;">
                    <!-- Detail Kiri: Rincian Item IDN Terpilih -->
                    <div class="split-pane" id="paneWinlineDetail">
                        <div class="detail-pane-header pane-winline-header">
                            <span>
                                <i class="fas fa-boxes"></i> Rincian Item IDN: 
                                <strong id="detailWinlineTitle" style="color:#1890ff;">Pilih IDN di atas</strong>
                            </span>
                            <span id="detailWinlineCount" class="badge-doc badge-seq" style="display:none;">0 Item</span>
                        </div>
                        <div class="detail-table-scroll">
                            <table class="winline-table" id="tableWinlineDetail">
                                <thead>
                                    <tr>
                                        <th style="width: 45px; text-align: center;">Seq</th>
                                        <th style="width: 140px;">Kode Barang</th>
                                        <th>Nama Barang</th>
                                        <th style="width: 75px; text-align: right;">Qty</th>
                                    </tr>
                                </thead>
                                <tbody id="tbodyWinlineDetail">
                                    <tr><td colspan="4" style="text-align:center; padding:15px; color:var(--text-muted);">Pilih salah satu baris IDN pada tabel di atas untuk menampilkan rincian barang.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Detail Kanan: Rincian Item Dokumen Pabean Terpilih -->
                    <div class="split-pane" id="paneCustomsDetail">
                        <div class="detail-pane-header pane-customs-header">
                            <span>
                                <i class="fas fa-boxes"></i> Rincian Item Pabean: 
                                <strong id="detailCustomsTitle" style="color:#13c2c2;">Pilih Dokumen di atas</strong>
                            </span>
                            <span id="detailCustomsCount" class="badge-doc badge-bc" style="display:none;">0 Item</span>
                        </div>
                        <div class="detail-table-scroll">
                            <table class="winline-table" id="tableCustomsDetail">
                                <thead>
                                    <tr>
                                        <th style="width: 40px; text-align: center;">No</th>
                                        <th style="width: 130px;">Kode Barang</th>
                                        <th>Uraian / Nama Barang</th>
                                        <th style="width: 50px;">Sat</th>
                                        <th style="width: 75px; text-align: right;">Qty</th>
                                    </tr>
                                </thead>
                                <tbody id="tbodyCustomsDetail">
                                    <tr><td colspan="5" style="text-align:center; padding:15px; color:var(--text-muted);">Pilih salah satu baris Dokumen BC pada tabel di atas untuk menampilkan rincian barang.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <div style="padding: 8px 14px; background: var(--header-bg); border-top: 1px solid var(--border-color); display:flex; justify-content:space-between; align-items:center;">
                <div style="font-size:10.5px; color:var(--text-muted);">
                    <i class="fas fa-info-circle" style="color:var(--primary);"></i> <b>Master-Detail</b>: Klik pada baris dokumen IDN atau Dokumen BC di atas untuk memuat rincian barangnya secara spesifik di bawah.
                </div>
                <button type="button" class="btn-custom btn-secondary" onclick="closeDrilldownModal()">Tutup</button>
            </div>
        </div>
    </div>
    <!-- ========================================================================= -->
    <!-- MODAL BATCH TARIK DATA H2H CEISA KE STAGING                                -->
    <!-- ========================================================================= -->
    <div class="custom-modal-backdrop" id="batchH2hModal">
        <div class="custom-modal-dialog" style="max-width: 600px;">
            <div class="modal-header-custom">
                <h3><i class="fas fa-cloud-download-alt" style="color:var(--primary);"></i> <span>Tarik Data Dokumen H2H CEISA ke Staging</span></h3>
                <button type="button" onclick="closeBatchH2hModal()" style="background:none; border:none; font-size:18px; cursor:pointer; color:var(--text-muted);">&times;</button>
            </div>
            <div class="modal-body-custom" style="padding: 16px;">
                <div id="batchH2hStatusText" style="font-size:12px; font-weight:600; margin-bottom:8px; color:var(--text-main);">Menyiapkan proses penarikan...</div>
                <div style="background:#f0f2f5; border-radius:8px; height:18px; overflow:hidden; position:relative; margin-bottom:12px;">
                    <div id="batchH2hProgressBar" style="width:0%; height:100%; background:linear-gradient(90deg, #1890ff, #52c41a); transition: width 0.3s;"></div>
                    <span id="batchH2hPercent" style="position:absolute; top:0; left:0; right:0; text-align:center; font-size:10px; font-weight:700; line-height:18px; color:#262626;">0%</span>
                </div>
                <div style="display:flex; justify-content:space-between; font-size:11px; margin-bottom:12px;">
                    <span><i class="fas fa-check-circle" style="color:#52c41a;"></i> Berhasil: <b id="batchH2hSuccessCount" style="color:#52c41a;">0</b></span>
                    <span><i class="fas fa-times-circle" style="color:#f5222d;"></i> Gagal: <b id="batchH2hFailedCount" style="color:#f5222d;">0</b></span>
                    <span>Total: <b id="batchH2hTotalCount">0</b> Dokumen</span>
                </div>
                <div id="batchH2hLogList" style="max-height:180px; overflow-y:auto; background:var(--header-bg); border:1px solid var(--border-color); border-radius:6px; padding:8px; font-family:monospace; font-size:10px;">
                </div>
            </div>
            <div style="padding:8px 14px; background:var(--header-bg); border-top:1px solid var(--border-color); text-align:right;">
                <button type="button" class="btn-custom btn-secondary" id="btnBatchH2hCancel" onclick="cancelBatchH2h()">Batal / Tutup</button>
            </div>
        </div>
    </div>

    <!-- ========================================================================= -->
    <!-- JAVASCRIPT LOGIC & HANDLERS                                               -->
    <!-- ========================================================================= -->
    <script>
        let currentTab = '<?= $activeTab ?>';
        let idnRawData = [];
        let compareRawData = [];
        let currentLang = 'id';

        const I18N_WINLINE = {
            id: {
                title_idn: "Winline ERP — IDN (Incoming Delivery Note)",
                title_compare: "Winline Compare — IDN vs IT Inventory / CEISA",
                tab_idn: "Incoming Delivery Note (IDN)",
                tab_compare: "Rekonsiliasi IDN vs Pabean",
                filter_idn_title: "Filter Data IDN",
                filter_cmp_title: "Filter Rekonsiliasi",
                period_idn: "Periode IDN:",
                period_cmp: "Periode Banding:",
                to: "s/d",
                preset_today: "Hari Ini",
                preset_yesterday: "Kemarin",
                preset_last7: "7 Hari",
                preset_this_month: "Bulan Ini",
                preset_last_month: "Bulan Lalu",
                search_idn_ph: "Cari No. IDN / No. PO / Supplier / Kode / Nama Barang...",
                search_cmp_ph: "Cari tanggal...",
                btn_show: "Tampilkan",
                btn_compare: "Bandingkan Data",
                btn_export: "Export Excel",
                btn_export_rekap: "Export Rekap",
                btn_auto_h2h: "Tarik Otomatis H2H",
                btn_tarik_staging: "Tarik Data H2H ke Staging",
                btn_sync_ceisa: "Sync CEISA",
                btn_details: "Rincian",
                btn_close: "Tutup",
                kpi_total_dn: "Total Dokumen IDN",
                kpi_total_po: "Total Purchase Order",
                kpi_total_items: "Total Baris Item",
                kpi_total_supplier: "Jumlah Supplier",
                kpi_total_qty_idn: "Total Qty Diterima",
                kpi_dn_sub: "Nomor Delivery Note",
                kpi_po_sub: "Nomor PO Winline",
                kpi_items_sub: "Detail Baris Barang",
                kpi_supplier_sub: "Vendor Pengirim",
                kpi_qty_sub: "Akumulasi Fisik Barang",
                kpi_cmp_winline_qty: "Total Qty Winline IDN",
                kpi_cmp_customs_qty: "Total Qty Bea Cukai",
                kpi_cmp_net_qty: "Net Selisih Qty",
                kpi_cmp_match_rate: "Tingkat Keselarasan",
                source_pabean: "Sumber Pabean:",
                source_bc1ab2: "Data IT Inventory",
                source_ceisa: "Data Ceisa 4.0",
                plant_label: "Plant:",
                plant_all: "Semua Plant Framas (FRM 1, 2, 3, PDPLB)",
                status_label: "Filter Status:",
                status_all: "Semua Status",
                status_match_only: "Hanya Match (Sesuai)",
                status_var_only: "Hanya Selisih (Varian)",
                status_winline_only: "Hanya di Winline",
                status_customs_only: "Hanya di Pabean",
                docs_inbound_label: "Dokumen Pemasukan:",
                th_no: "No",
                th_tgl_idn: "Tgl IDN",
                th_no_idn: "No. IDN",
                th_no_po: "No. PO",
                th_trx_type: "Tipe Transaksi",
                th_tgl_po: "Tgl PO",
                th_supplier: "Nama Supplier / Vendor",
                th_seq: "Seq",
                th_kode_brg: "Kode Barang",
                th_nama_brg: "Nama / Uraian Barang",
                th_qty: "Qty",
                th_tanggal: "Tanggal",
                th_winline_hdr: "📥 WINLINE ERP (IDN)",
                th_customs_hdr: "🛳️ BEA CUKAI (INBOUND)",
                th_variance_hdr: "⚖️ SELISIH (VARIAN)",
                th_dokumen: "Dokumen",
                th_item: "Item",
                th_total_qty: "Total Qty",
                th_delta_dok: "Δ Dok",
                th_delta_qty: "Δ Qty",
                th_status: "Status",
                th_aksi: "Aksi",
                badge_match: "MATCH",
                badge_variance: "SELISIH",
                badge_winline_only: "HANYA WINLINE",
                badge_customs_only: "HANYA PABEAN",
                badge_purchase: "Pembelian",
                badge_subcon: "Subcon",
                modal_title: "Rekonsiliasi Master-Detail Tanggal:",
                modal_pill_both: "Dua Sisi",
                modal_pill_winline: "Hanya Winline",
                modal_pill_customs: "Hanya Pabean",
                th_nomor_aju: "Nomor AJU",
                th_nomor_daftar: "Nomor Daftar",
                th_tgl_daftar: "Tgl Daftar",
                th_no_bukti: "No. Bukti / Surat Jalan",
                th_satuan: "Sat",
                th_nilai: "Nilai"
            },
            en: {
                title_idn: "Winline ERP — IDN (Incoming Delivery Note)",
                title_compare: "Winline Compare — IDN vs IT Inventory / CEISA",
                tab_idn: "Incoming Delivery Note (IDN)",
                tab_compare: "Reconciliation IDN vs Customs",
                filter_idn_title: "IDN Data Filter",
                filter_cmp_title: "Reconciliation Filter",
                period_idn: "IDN Period:",
                period_cmp: "Compare Period:",
                to: "to",
                preset_today: "Today",
                preset_yesterday: "Yesterday",
                preset_last7: "7 Days",
                preset_this_month: "This Month",
                preset_last_month: "Last Month",
                search_idn_ph: "Search IDN No / PO No / Supplier / Item Code / Name...",
                search_cmp_ph: "Search date...",
                btn_show: "Show",
                btn_compare: "Compare Data",
                btn_export: "Export Excel",
                btn_export_rekap: "Export Summary",
                btn_auto_h2h: "Auto Pull H2H",
                btn_tarik_staging: "Pull H2H Data to Staging",
                btn_sync_ceisa: "Sync CEISA",
                btn_details: "Details",
                btn_close: "Close",
                kpi_total_dn: "Total IDN Documents",
                kpi_total_po: "Total Purchase Orders",
                kpi_total_items: "Total Item Rows",
                kpi_total_supplier: "Total Suppliers",
                kpi_total_qty_idn: "Total Received Qty",
                kpi_dn_sub: "Delivery Note Number",
                kpi_po_sub: "Winline PO Number",
                kpi_items_sub: "Detailed Item Lines",
                kpi_supplier_sub: "Vendor / Supplier",
                kpi_qty_sub: "Physical Item Total",
                kpi_cmp_winline_qty: "Total Winline IDN Qty",
                kpi_cmp_customs_qty: "Total Customs Inbound Qty",
                kpi_cmp_net_qty: "Net Qty Variance",
                kpi_cmp_match_rate: "Reconciliation Rate",
                source_pabean: "Customs Source:",
                source_bc1ab2: "IT Inventory Data",
                source_ceisa: "CEISA 4.0 Data",
                plant_label: "Plant:",
                plant_all: "All Framas Plants (FRM 1, 2, 3, PDPLB)",
                status_label: "Filter Status:",
                status_all: "All Statuses",
                status_match_only: "Only Match",
                status_var_only: "Only Variance",
                status_winline_only: "Only in Winline",
                status_customs_only: "Only in Customs",
                docs_inbound_label: "Inbound Documents:",
                th_no: "No",
                th_tgl_idn: "IDN Date",
                th_no_idn: "IDN No.",
                th_no_po: "PO No.",
                th_trx_type: "Trx Type",
                th_tgl_po: "PO Date",
                th_supplier: "Supplier / Vendor Name",
                th_seq: "Seq",
                th_kode_brg: "Item Code",
                th_nama_brg: "Item Name / Description",
                th_qty: "Qty",
                th_tanggal: "Date",
                th_winline_hdr: "📥 WINLINE ERP (IDN)",
                th_customs_hdr: "🛳️ CUSTOMS (INBOUND)",
                th_variance_hdr: "⚖️ VARIANCE (DIFF)",
                th_dokumen: "Documents",
                th_item: "Items",
                th_total_qty: "Total Qty",
                th_delta_dok: "Δ Docs",
                th_delta_qty: "Δ Qty",
                th_status: "Status",
                th_aksi: "Action",
                badge_match: "MATCH",
                badge_variance: "VARIANCE",
                badge_winline_only: "WINLINE ONLY",
                badge_customs_only: "CUSTOMS ONLY",
                badge_purchase: "Purchase",
                badge_subcon: "Subcon",
                modal_title: "Master-Detail Reconciliation Date:",
                modal_pill_both: "Two Sides",
                modal_pill_winline: "Winline Only",
                modal_pill_customs: "Customs Only",
                th_nomor_aju: "AJU Number",
                th_nomor_daftar: "Reg Number",
                th_tgl_daftar: "Reg Date",
                th_no_bukti: "Proof No / Delivery Note",
                th_satuan: "Unit",
                th_nilai: "Amount"
            },
            vi: {
                title_idn: "Winline ERP — IDN (Phiếu Giao Hàng Đến)",
                title_compare: "So Sánh Winline — IDN vs IT Inventory / CEISA",
                tab_idn: "Phiếu Giao Hàng Đến (IDN)",
                tab_compare: "Đối Chiếu IDN vs Hải Quan",
                filter_idn_title: "Bộ Lọc Dữ Liệu IDN",
                filter_cmp_title: "Bộ Lọc Đối Chiếu",
                period_idn: "Kỳ IDN:",
                period_cmp: "Kỳ So Sánh:",
                to: "đến",
                preset_today: "Hôm Nay",
                preset_yesterday: "Hôm Qua",
                preset_last7: "7 Ngày",
                preset_this_month: "Tháng Này",
                preset_last_month: "Tháng Trước",
                search_idn_ph: "Tìm số IDN / số PO / Nhà cung cấp / Mã hàng / Tên hàng...",
                search_cmp_ph: "Tìm ngày...",
                btn_show: "Hiển Thị",
                btn_compare: "So Sánh Dữ Liệu",
                btn_export: "Xuất Excel",
                btn_export_rekap: "Xuất Tổng Hợp",
                btn_auto_h2h: "Tự Động Kéo H2H",
                btn_tarik_staging: "Kéo Dữ Liệu H2H vào Staging",
                btn_sync_ceisa: "Đồng Bộ CEISA",
                btn_details: "Chi Tiết",
                btn_close: "Đóng",
                kpi_total_dn: "Tổng Số Chứng Từ IDN",
                kpi_total_po: "Tổng Số Đơn Hàng PO",
                kpi_total_items: "Tổng Số Dòng Hàng",
                kpi_total_supplier: "Tổng Nhà Cung Cấp",
                kpi_total_qty_idn: "Tổng SL Đã Nhận",
                kpi_dn_sub: "Số Phiếu Giao Hàng",
                kpi_po_sub: "Số Đơn Hàng PO Winline",
                kpi_items_sub: "Chi Tiết Dòng Hàng",
                kpi_supplier_sub: "Nhà Cung Cấp",
                kpi_qty_sub: "Tổng Số Lượng Thực Tế",
                kpi_cmp_winline_qty: "Tổng SL Winline IDN",
                kpi_cmp_customs_qty: "Tổng SL Hải Quan Nhập",
                kpi_cmp_net_qty: "Chênh Lệch Ròng SL",
                kpi_cmp_match_rate: "Tỷ Lệ Đối Chiếu Khớp",
                source_pabean: "Nguồn Hải Quan:",
                source_bc1ab2: "Dữ Liệu IT Inventory",
                source_ceisa: "Dữ Liệu CEISA 4.0",
                plant_label: "Nhà Máy:",
                plant_all: "Tất Cả Nhà Máy Framas (FRM 1, 2, 3, PDPLB)",
                status_label: "Lọc Trạng Thái:",
                status_all: "Tất Cả Trạng Thái",
                status_match_only: "Chỉ Khớp",
                status_var_only: "Chỉ Chênh Lệch",
                status_winline_only: "Chỉ Có ở Winline",
                status_customs_only: "Chỉ Có ở Hải Quan",
                docs_inbound_label: "Chứng Từ Nhập Khẩu:",
                th_no: "STT",
                th_tgl_idn: "Ngày IDN",
                th_no_idn: "Số IDN",
                th_no_po: "Số PO",
                th_trx_type: "Loại GD",
                th_tgl_po: "Ngày PO",
                th_supplier: "Tên Nhà Cung Cấp / Vendor",
                th_seq: "Thứ Tự",
                th_kode_brg: "Mã Hàng",
                th_nama_brg: "Tên / Mô Tả Hàng Hóa",
                th_qty: "Số Lượng",
                th_tanggal: "Ngày",
                th_winline_hdr: "📥 WINLINE ERP (IDN)",
                th_customs_hdr: "🛳️ HẢI QUAN (NHẬP KHẨU)",
                th_variance_hdr: "⚖️ CHÊNH LỆCH (BIẾN ĐỘNG)",
                th_dokumen: "Chứng Từ",
                th_item: "Mặt Hàng",
                th_total_qty: "Tổng SL",
                th_delta_dok: "Δ CT",
                th_delta_qty: "Δ SL",
                th_status: "Trạng Thái",
                th_aksi: "Thao Tác",
                badge_match: "KHỚP",
                badge_variance: "CHÊNH LỆCH",
                badge_winline_only: "CHỈ WINLINE",
                badge_customs_only: "CHỈ HẢI QUAN",
                badge_purchase: "Mua Hàng",
                badge_subcon: "Gia Công",
                modal_title: "Đối Chiếu Master-Detail Ngày:",
                modal_pill_both: "Hai Bên",
                modal_pill_winline: "Chỉ Winline",
                modal_pill_customs: "Chỉ Hải Quan",
                th_nomor_aju: "Số AJU",
                th_nomor_daftar: "Số Đăng Ký",
                th_tgl_daftar: "Ngày Đăng Ký",
                th_no_bukti: "Số Chứng Từ / Phiếu",
                th_satuan: "ĐVT",
                th_nilai: "Trị Giá"
            }
        };

        function getI18nText(key, defaultVal) {
            return (I18N_WINLINE[currentLang] && I18N_WINLINE[currentLang][key]) || (I18N_WINLINE['id'] && I18N_WINLINE['id'][key]) || defaultVal || key;
        }

        // Tab View Switcher
        function switchViewTab(tab) {
            currentTab = tab;
            document.querySelectorAll('.main-tab-btn, .modal-pill-btn').forEach(b => b.classList.remove('active'));
            document.querySelectorAll('#view-idn, #view-compare').forEach(v => v.style.display = 'none');
            const kpiIdn = document.getElementById('kpiChipsIdn');
            const kpiCmp = document.getElementById('kpiChipsCompare');
            const actIdn = document.getElementById('actionsIdn');
            const actCmp = document.getElementById('actionsCompare');

            if (tab === 'idn') {
                const btnIdn = document.getElementById('tabBtnIdn');
                if (btnIdn) btnIdn.classList.add('active');
                document.getElementById('view-idn').style.display = 'flex';
                if (kpiIdn) kpiIdn.style.display = 'inline-flex';
                if (kpiCmp) kpiCmp.style.display = 'none';
                if (actIdn) actIdn.style.display = 'inline-flex';
                if (actCmp) actCmp.style.display = 'none';
                document.getElementById('pageTitleText').innerText = getI18nText('title_idn', 'Winline ERP — IDN (Incoming Delivery Note)');
                if (idnRawData.length === 0) loadIdnData();
            } else {
                const btnCmp = document.getElementById('tabBtnCmp');
                if (btnCmp) btnCmp.classList.add('active');
                document.getElementById('view-compare').style.display = 'flex';
                if (kpiIdn) kpiIdn.style.display = 'none';
                if (kpiCmp) kpiCmp.style.display = 'inline-flex';
                if (actIdn) actIdn.style.display = 'none';
                if (actCmp) actCmp.style.display = 'inline-flex';
                document.getElementById('pageTitleText').innerText = getI18nText('title_compare', 'Winline Compare — IDN vs IT Inventory / CEISA');
                if (compareRawData.length === 0) loadCompareSummary();
            }
        }

        // Date Preset Helper
        function setPresetDate(prefix, type) {
            const fromInput = document.getElementById(prefix === 'idn' ? 'idnDateFrom' : 'cmpDateFrom');
            const toInput = document.getElementById(prefix === 'idn' ? 'idnDateTo' : 'cmpDateTo');

            // Toggle active preset button in container
            const container = fromInput.closest('.filter-row').querySelector('.quick-presets');
            if (container) {
                container.querySelectorAll('.preset-btn').forEach(b => b.classList.remove('active'));
                const clickedBtn = event ? event.target : null;
                if (clickedBtn && clickedBtn.classList.contains('preset-btn')) clickedBtn.classList.add('active');
            }

            const now = new Date();
            const formatDate = (d) => {
                const year = d.getFullYear();
                const month = String(d.getMonth() + 1).padStart(2, '0');
                const day = String(d.getDate()).padStart(2, '0');
                return `${year}-${month}-${day}`;
            };

            if (type === 'today') {
                fromInput.value = formatDate(now);
                toInput.value = formatDate(now);
            } else if (type === 'yesterday') {
                const y = new Date(now);
                y.setDate(y.getDate() - 1);
                fromInput.value = formatDate(y);
                toInput.value = formatDate(y);
            } else if (type === 'last7') {
                const l7 = new Date(now);
                l7.setDate(l7.getDate() - 6);
                fromInput.value = formatDate(l7);
                toInput.value = formatDate(now);
            } else if (type === 'this_month') {
                const f = new Date(now.getFullYear(), now.getMonth(), 1);
                fromInput.value = formatDate(f);
                toInput.value = formatDate(now);
            } else if (type === 'last_month') {
                const f = new Date(now.getFullYear(), now.getMonth() - 1, 1);
                const l = new Date(now.getFullYear(), now.getMonth(), 0);
                fromInput.value = formatDate(f);
                toInput.value = formatDate(l);
            }

            if (prefix === 'idn') loadIdnData();
            else loadCompareSummary();
        }

        // Format Numbers
        function formatNumber(num, decimals = 2) {
            if (num === null || num === undefined || isNaN(num)) return '0';
            return parseFloat(num).toLocaleString('id-ID', {
                minimumFractionDigits: decimals,
                maximumFractionDigits: decimals
            });
        }

        // =========================================================
        // HANDLER 1: LOAD IDN DATA
        // =========================================================
        async function loadIdnData() {
            const tglAwal = document.getElementById('idnDateFrom').value;
            const tglAkhir = document.getElementById('idnDateTo').value;
            const search = document.getElementById('idnSearch').value;
            const tbody = document.getElementById('tbodyIdn');

            tbody.innerHTML = `<tr><td colspan="10" style="text-align:center; padding:25px; color:var(--text-muted);"><i class="fas fa-spinner fa-spin"></i> Memuat data IDN Winline dari 192.168.170.254...</td></tr>`;

            try {
                const res = await fetch(`winline_compare.php?action=get_idn_data&tgl_awal=${encodeURIComponent(tglAwal)}&tgl_akhir=${encodeURIComponent(tglAkhir)}&search=${encodeURIComponent(search)}`);
                const json = await res.json();

                if (json.status !== 'OK') throw new Error(json.message);

                idnRawData = json.data || [];
                const kpi = json.kpi || {};

                // Update KPI IDN (Safe lookups)
                const elDn = document.getElementById('kpiIdnTotalDn'); if (elDn) elDn.innerText = formatNumber(kpi.total_dn, 0);
                const elPo = document.getElementById('kpiIdnTotalPo'); if (elPo) elPo.innerText = formatNumber(kpi.total_po, 0);
                const elItems = document.getElementById('kpiIdnTotalItems'); if (elItems) elItems.innerText = formatNumber(kpi.total_rows, 0);
                const elQty = document.getElementById('kpiIdnTotalQty'); if (elQty) elQty.innerText = formatNumber(kpi.total_qty, 2);
                const elSup = document.getElementById('kpiIdnTotalSuppliers'); if (elSup) elSup.innerText = formatNumber(kpi.total_suppliers, 0);

                if (idnRawData.length === 0) {
                    tbody.innerHTML = `<tr><td colspan="10" style="text-align:center; padding:30px; color:var(--text-muted);">Tidak ada data Incoming Delivery Note (IDN) pada rentang tanggal terpilih.</td></tr>`;
                    return;
                }

                let html = '';
                idnRawData.forEach((r, idx) => {
                    html += `
                        <tr>
                            <td style="text-align: center; color: var(--text-muted);">${idx + 1}</td>
                            <td>${r.idn_dt}</td>
                            <td><span class="badge-doc badge-dn">${r.dn_no}</span></td>
                            <td>${r.po_number ? `<span class="badge-doc badge-po">${r.po_number}</span>` : '-'}</td>
                            <td>${r.order_dt || '-'}</td>
                            <td><strong>${r.supplier_name || '-'}</strong> ${r.vendor ? `<span style="color:var(--text-muted); font-size:9.5px;">(${r.vendor})</span>` : ''}</td>
                            <td style="text-align: center;"><span class="badge-doc badge-seq">${r.seq}</span></td>
                            <td><code style="font-weight:700; color:var(--primary);">${r.item_code}</code></td>
                            <td>${r.item_name || '-'}</td>
                            <td style="text-align: right; font-weight: 700;">${formatNumber(r.qty, 2)}</td>
                        </tr>
                    `;
                });
                tbody.innerHTML = html;
                attachRowSelection('tableIdn');
                initColumnResize('tableIdn', 'winline_idn_col_widths');

            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="10" style="text-align:center; padding:25px; color:var(--danger);"><i class="fas fa-exclamation-circle"></i> ${err.message}</td></tr>`;
            }
        }

        // Live search pada input IDN
        let idnSearchTimeout = null;
        document.getElementById('idnSearch').addEventListener('input', () => {
            clearTimeout(idnSearchTimeout);
            idnSearchTimeout = setTimeout(() => {
                loadIdnData();
            }, 300);
        });

        // State variables for Master-Detail Drilldown Modal
        let currentModalDate = '';
        let currentModalSide = 'both'; // 'both', 'winline', 'customs'
        let currentModalTrxFilter = 'ALL'; // 'ALL', 'Pembelian', 'Subcon'
        let currentModalWinlineItems = [];
        let currentModalCustomsItems = [];
        let groupedWinlineDocs = {};
        let groupedCustomsDocs = {};
        let selectedWinlineDn = null;
        let selectedCustomsKey = null;
        let currentModalSource = '';
        let batchH2hCancelled = false;
        let batchH2hInProgress = false;

        function escapeHtml(str) {
            if (str === null || str === undefined) return '';
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        function renderWinlinePills(wb) {
            if (!wb) return '';
            let pills = '';
            if (wb.pembelian && wb.pembelian.cnt > 0) {
                pills += `<span class="doc-pill doc-pill-beli" title="Pembelian Vendor: ${wb.pembelian.cnt} IDN, ${formatNumber(wb.pembelian.qty, 2)} Qty">Beli: ${wb.pembelian.cnt}</span>`;
            }
            if (wb.subcon && wb.subcon.cnt > 0) {
                pills += `<span class="doc-pill doc-pill-subcon" title="Subcon: ${wb.subcon.cnt} IDN, ${formatNumber(wb.subcon.qty, 2)} Qty">Subcon: ${wb.subcon.cnt}</span>`;
            }
            return pills ? `<div class="doc-pill-wrap" style="justify-content: flex-end;">${pills}</div>` : '';
        }

        function renderCustomsDocPills(docs) {
            if (!docs || typeof docs !== 'object') return '';
            let pills = '';
            const order = ['40', '262', '27', '23', '16', '261', '20'];
            order.forEach(k => {
                if (docs[k] && docs[k].cnt > 0) {
                    const cls = (k === '40') ? 'doc-pill-40' : ((k === '262' || k === '261') ? 'doc-pill-262' : ((k === '27') ? 'doc-pill-27' : 'doc-pill-23'));
                    const docName = (k === '40') ? 'BC 4.0' : ((k === '262') ? 'BC 2.6.2 (Subcon)' : ((k === '27') ? 'BC 2.7 IN' : ((k === '23') ? 'BC 2.3' : `BC ${k}`)));
                    pills += `<span class="doc-pill ${cls}" title="${docName}: ${docs[k].cnt} Dok, ${formatNumber(docs[k].qty, 2)} Qty">${k}: ${docs[k].cnt}</span>`;
                }
            });
            return pills ? `<div class="doc-pill-wrap" style="justify-content: flex-end;">${pills}</div>` : '';
        }

        // =========================================================
        // HANDLER 2: LOAD COMPARE SUMMARY
        // =========================================================
        async function loadCompareSummary() {
            const tglAwal = document.getElementById('cmpDateFrom').value;
            const tglAkhir = document.getElementById('cmpDateTo').value;
            const source = document.getElementById('cmpSource').value;
            const plant = document.getElementById('cmpPlant').value;
            const statusFilter = document.getElementById('cmpStatusFilter').value;

            // Dokumen Pemasukan tercentang
            const checkedDocs = [];
            document.querySelectorAll('.doc-filter-chk:checked').forEach(c => checkedDocs.push(c.value));
            if (checkedDocs.length === 0) {
                Swal.fire({ icon: 'warning', title: 'Pilih Dokumen', text: 'Pilih minimal satu jenis dokumen pemasukan pabean.' });
                return;
            }

            const tbody = document.getElementById('tbodyCompare');
            tbody.innerHTML = `<tr><td colspan="11" style="text-align:center; padding:25px; color:var(--text-muted);"><i class="fas fa-spinner fa-spin"></i> Memproses rekonsiliasi data Winline vs Pabean...</td></tr>`;

            try {
                const params = new URLSearchParams({
                    action: 'get_compare_summary',
                    tgl_awal: tglAwal,
                    tgl_akhir: tglAkhir,
                    source: source,
                    plant: plant,
                    status_filter: statusFilter,
                    doc_types: checkedDocs.join(',')
                });

                const res = await fetch(`winline_compare.php?${params.toString()}`);
                const json = await res.json();

                if (json.status !== 'OK') throw new Error(json.message);

                compareRawData = json.data || [];
                const kpi = json.kpi || {};

                // Update KPI Compare (Safe lookups)
                const elWlQty = document.getElementById('kpiCmpWinlineQty');
                if (elWlQty) elWlQty.innerText = formatNumber(kpi.winline_total_qty, 2);

                const elWlDok = document.getElementById('kpiCmpWinlineDok');
                if (elWlDok) elWlDok.innerText = `(${formatNumber(kpi.winline_total_dok, 0)} Dok)`;

                const elCustQty = document.getElementById('kpiCmpCustomsQty');
                if (elCustQty) elCustQty.innerText = formatNumber(kpi.customs_total_qty, 2);

                const elCustDok = document.getElementById('kpiCmpCustomsDok');
                if (elCustDok) elCustDok.innerText = `(${formatNumber(kpi.customs_total_dok, 0)} Dok)`;

                const netQtyEl = document.getElementById('kpiCmpNetQty');
                if (netQtyEl) {
                    netQtyEl.innerText = formatNumber(kpi.net_qty_diff, 2);
                    if (Math.abs(kpi.net_qty_diff) > 0.0001) {
                        netQtyEl.style.color = '#f5222d';
                    } else {
                        netQtyEl.style.color = '#52c41a';
                    }
                }

                const elNetDok = document.getElementById('kpiCmpNetDok');
                if (elNetDok) elNetDok.innerText = `(${kpi.net_dok_diff > 0 ? '+' : ''}${kpi.net_dok_diff} Dok)`;

                const elMatchRate = document.getElementById('kpiCmpMatchRate');
                if (elMatchRate) elMatchRate.innerText = `${kpi.match_rate}%`;

                const elMatchSummary = document.getElementById('kpiCmpMatchSummary');
                if (elMatchSummary) elMatchSummary.innerText = `(${kpi.match_count} Match / ${kpi.variance_count} Selisih)`;

                if (compareRawData.length === 0) {
                    tbody.innerHTML = `<tr><td colspan="11" style="text-align:center; padding:30px; color:var(--text-muted);">Tidak ada data rekonsiliasi pada rentang tanggal atau filter terpilih.</td></tr>`;
                    checkUnimportedH2hCount();
                    return;
                }

                let html = '';
                compareRawData.forEach(r => {
                    let statusBadge = '';
                    if (r.status === 'MATCH') {
                        statusBadge = `<span class="badge-status status-match"><i class="fas fa-check-circle"></i> ${getI18nText('badge_match', 'MATCH')}</span>`;
                    } else if (r.status === 'VARIANCE') {
                        statusBadge = `<span class="badge-status status-variance"><i class="fas fa-exclamation-circle"></i> ${getI18nText('badge_variance', 'SELISIH')}</span>`;
                    } else if (r.status === 'WINLINE_ONLY') {
                        statusBadge = `<span class="badge-status status-winline-only"><i class="fas fa-info-circle"></i> ${getI18nText('badge_winline_only', 'HANYA WINLINE')}</span>`;
                    } else if (r.status === 'CUSTOMS_ONLY') {
                        statusBadge = `<span class="badge-status status-customs-only"><i class="fas fa-info-circle"></i> ${getI18nText('badge_customs_only', 'HANYA PABEAN')}</span>`;
                    }

                    const diffDokCls = r.diff_dok === 0 ? 'diff-zero' : (r.diff_dok > 0 ? 'diff-pos' : 'diff-neg');
                    const diffQtyCls = Math.abs(r.diff_qty) < 0.0001 ? 'diff-zero' : (r.diff_qty > 0 ? 'diff-pos' : 'diff-neg');

                    html += `
                        <tr>
                            <td><strong>${r.tanggal}</strong></td>
                            <!-- Winline (Klik Angka untuk Rincian) -->
                            <td style="text-align: right; border-left: 2px solid #1890ff;">
                                <span class="clickable-cell cell-winline" onclick="openDrilldownModal('${r.tanggal}', 'winline', 'doc')" title="Klik untuk rincian ${r.winline_dn} Dokumen IDN Winline (${r.tanggal})">
                                    ${r.winline_dn}
                                </span>
                                ${renderWinlinePills(r.winline_breakdown)}
                            </td>
                            <td style="text-align: right; color:var(--text-muted);">
                                <span class="clickable-cell cell-winline" onclick="openDrilldownModal('${r.tanggal}', 'winline', 'item')" title="Klik untuk rincian ${r.winline_items} Item IDN Winline (${r.tanggal})">
                                    ${r.winline_items}
                                </span>
                            </td>
                            <td style="text-align: right;">
                                <span class="clickable-cell cell-winline" onclick="openDrilldownModal('${r.tanggal}', 'winline', 'item')" title="Klik untuk rincian Total Qty IDN Winline (${r.tanggal})">
                                    ${formatNumber(r.winline_qty, 2)}
                                </span>
                            </td>
                            <!-- Customs (Klik Angka untuk Rincian) -->
                            <td style="text-align: right; border-left: 2px solid #13c2c2;">
                                <span class="clickable-cell cell-customs" onclick="openDrilldownModal('${r.tanggal}', 'customs', 'doc')" title="Klik untuk rincian ${r.customs_dok} Dokumen Pabean (${r.tanggal})">
                                    ${r.customs_dok}
                                </span>
                                ${renderCustomsDocPills(r.customs_docs)}
                            </td>
                            <td style="text-align: right; color:var(--text-muted);">
                                <span class="clickable-cell cell-customs" onclick="openDrilldownModal('${r.tanggal}', 'customs', 'item')" title="Klik untuk rincian ${r.customs_items} Item Dokumen Pabean (${r.tanggal})">
                                    ${r.customs_items}
                                </span>
                            </td>
                            <td style="text-align: right;">
                                <span class="clickable-cell cell-customs" onclick="openDrilldownModal('${r.tanggal}', 'customs', 'item')" title="Klik untuk rincian Total Qty Dokumen Pabean (${r.tanggal})">
                                    ${formatNumber(r.customs_qty, 2)}
                                </span>
                            </td>
                            <!-- Selisih -->
                            <td style="text-align: right; border-left: 2px solid #fa8c16;" class="${diffDokCls}">
                                <span class="clickable-cell cell-variance" onclick="openDrilldownModal('${r.tanggal}', 'both', 'doc')" title="Klik untuk membandingkan dokumen (${r.tanggal})">
                                    ${r.diff_dok > 0 ? '+' : ''}${r.diff_dok}
                                </span>
                            </td>
                            <td style="text-align: right;" class="${diffQtyCls}">
                                <span class="clickable-cell cell-variance" onclick="openDrilldownModal('${r.tanggal}', 'both', 'item')" title="Klik untuk membandingkan selisih item/qty (${r.tanggal})">
                                    ${r.diff_qty > 0 ? '+' : ''}${formatNumber(r.diff_qty, 2)}
                                </span>
                            </td>
                            <td style="text-align: center;">${statusBadge}</td>
                            <td style="text-align: center;">
                                <button type="button" class="btn-custom btn-secondary" style="height:22px; padding:0 6px; font-size:10px;" onclick="openDrilldownModal('${r.tanggal}', 'both', 'item')" title="Lihat Rincian Dua Sisi">
                                    <i class="fas fa-search-plus"></i> ${getI18nText('btn_details', 'Rincian')}
                                </button>
                            </td>
                        </tr>
                    `;
                });
                tbody.innerHTML = html;
                attachRowSelection('tableCompare');
                initColumnResize('tableCompare', 'winline_cmp_col_widths');

                // Periksa jumlah dokumen CEISA yang belum di-staging
                checkUnimportedH2hCount();

            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="11" style="text-align:center; padding:25px; color:var(--danger);"><i class="fas fa-exclamation-circle"></i> ${err.message}</td></tr>`;
            }
        }

        // =========================================================
        // CEK DOKUMEN CEISA YANG BELUM DI-STAGING
        // =========================================================
        async function checkUnimportedH2hCount() {
            const source = document.getElementById('cmpSource').value;
            const badge = document.getElementById('badgeUnimportedCount');
            if (!badge) return;

            if (source !== 'bc_ceisa_data') {
                badge.style.display = 'none';
                return;
            }

            try {
                const tglAwal = document.getElementById('cmpDateFrom').value;
                const tglAkhir = document.getElementById('cmpDateTo').value;
                const plant = document.getElementById('cmpPlant').value;
                const checkedDocs = [];
                document.querySelectorAll('.doc-filter-chk:checked').forEach(c => checkedDocs.push(c.value));

                const params = new URLSearchParams({
                    action: 'get_unimported_h2h',
                    tgl_awal: tglAwal,
                    tgl_akhir: tglAkhir,
                    plant: plant,
                    doc_types: checkedDocs.join(',')
                });
                const res = await fetch(`winline_compare.php?${params.toString()}`);
                const json = await res.json();
                if (json.status === 'OK' && json.count > 0) {
                    badge.innerText = `${json.count} Belum Staging`;
                    badge.style.display = 'inline-block';
                } else {
                    badge.style.display = 'none';
                }
            } catch(e) {
                badge.style.display = 'none';
            }
        }

        // =========================================================
        // HANDLER 3: MASTER-DETAIL DRILLDOWN MODAL
        // =========================================================
        async function openDrilldownModal(dateStr, side = 'both') {
            currentModalDate = dateStr;
            currentModalSide = side;

            document.getElementById('modalDateTitle').innerText = dateStr;
            const source = document.getElementById('cmpSource').value;
            currentModalSource = source;

            const sourceBadge = document.getElementById('modalSourceBadge');
            if (sourceBadge) {
                sourceBadge.innerText = (source === 'bc_1ab2') ? 'Sumber: Data IT Inventory' : 'Sumber: Data Ceisa 4.0';
            }
            const paneCustSource = document.getElementById('paneCustomsSourceLabel');
            if (paneCustSource) {
                paneCustSource.innerText = (source === 'bc_1ab2') ? 'Data IT Inventory' : 'Data Ceisa 4.0';
            }

            currentModalTrxFilter = 'ALL';
            document.querySelectorAll('.filter-trx-btn').forEach(b => {
                b.classList.remove('active');
                if (b.dataset.trx === 'ALL') b.classList.add('active');
            });

            switchModalSide(side);
            document.getElementById('drilldownModal').style.display = 'flex';

            const tbodyWM = document.getElementById('tbodyWinlineMaster');
            const tbodyCM = document.getElementById('tbodyCustomsMaster');
            const tbodyWD = document.getElementById('tbodyWinlineDetail');
            const tbodyCD = document.getElementById('tbodyCustomsDetail');

            tbodyWM.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:15px; color:var(--text-muted);"><i class="fas fa-spinner fa-spin"></i> Memuat dokumen IDN...</td></tr>`;
            tbodyCM.innerHTML = `<tr><td colspan="8" style="text-align:center; padding:15px; color:var(--text-muted);"><i class="fas fa-spinner fa-spin"></i> Memuat dokumen Pabean...</td></tr>`;
            tbodyWD.innerHTML = `<tr><td colspan="4" style="text-align:center; padding:15px; color:var(--text-muted);">Menunggu data dokumen...</td></tr>`;
            tbodyCD.innerHTML = `<tr><td colspan="5" style="text-align:center; padding:15px; color:var(--text-muted);">Menunggu data dokumen...</td></tr>`;

            const plant = document.getElementById('cmpPlant').value;
            const checkedDocs = [];
            document.querySelectorAll('.doc-filter-chk:checked').forEach(c => checkedDocs.push(c.value));

            try {
                const params = new URLSearchParams({
                    action: 'get_compare_detail',
                    tgl: dateStr,
                    source: source,
                    plant: plant,
                    doc_types: checkedDocs.join(',')
                });

                const res = await fetch(`winline_compare.php?${params.toString()}`);
                const json = await res.json();

                if (json.status !== 'OK') throw new Error(json.message);

                currentModalWinlineItems = json.winline_items || [];
                currentModalCustomsItems = json.customs_items || [];

                renderMasterDetailPanes();

            } catch (err) {
                tbodyWM.innerHTML = `<tr><td colspan="6" style="color:var(--danger); font-size:11px;">${err.message}</td></tr>`;
                tbodyCM.innerHTML = `<tr><td colspan="7" style="color:var(--danger); font-size:11px;">${err.message}</td></tr>`;
            }
        }

        function switchModalSide(side) {
            currentModalSide = side;
            document.querySelectorAll('#btnSideBoth, #btnSideWinline, #btnSideCustoms').forEach(b => b.classList.remove('active'));
            if (currentModalSide === 'both') document.getElementById('btnSideBoth')?.classList.add('active');
            else if (currentModalSide === 'winline') document.getElementById('btnSideWinline')?.classList.add('active');
            else if (currentModalSide === 'customs') document.getElementById('btnSideCustoms')?.classList.add('active');

            const masterGrid = document.getElementById('modalMasterGrid');
            const detailGrid = document.getElementById('modalDetailGrid');
            const paneWM = document.getElementById('paneWinlineMaster');
            const paneCM = document.getElementById('paneCustomsMaster');
            const paneWD = document.getElementById('paneWinlineDetail');
            const paneCD = document.getElementById('paneCustomsDetail');

            if (currentModalSide === 'both') {
                masterGrid.style.gridTemplateColumns = '1fr 1fr';
                detailGrid.style.gridTemplateColumns = '1fr 1fr';
                paneWM.style.display = 'flex';
                paneCM.style.display = 'flex';
                paneWD.style.display = 'flex';
                paneCD.style.display = 'flex';
            } else if (currentModalSide === 'winline') {
                masterGrid.style.gridTemplateColumns = '1fr';
                detailGrid.style.gridTemplateColumns = '1fr';
                paneWM.style.display = 'flex';
                paneCM.style.display = 'none';
                paneWD.style.display = 'flex';
                paneCD.style.display = 'none';
            } else if (currentModalSide === 'customs') {
                masterGrid.style.gridTemplateColumns = '1fr';
                detailGrid.style.gridTemplateColumns = '1fr';
                paneWM.style.display = 'none';
                paneCM.style.display = 'flex';
                paneWD.style.display = 'none';
                paneCD.style.display = 'flex';
            }
        }

        function setModalTrxFilter(type) {
            currentModalTrxFilter = type;
            document.querySelectorAll('.filter-trx-btn').forEach(b => {
                b.classList.remove('active');
                if (b.dataset.trx === type) b.classList.add('active');
            });
            renderMasterDetailPanes();
        }

        function pullAllModalH2h() {
            if (!groupedCustomsDocs) return;
            const allCDocList = Object.values(groupedCustomsDocs);
            const unStagedDocs = allCDocList.filter(d => d.in_staging !== 1 && d.nomor_aju);
            if (unStagedDocs.length === 0) {
                Swal.fire({
                    icon: 'info',
                    title: 'Sudah di Staging',
                    text: 'Semua dokumen pabean pada tanggal ini sudah berada di Staging H2H.'
                });
                return;
            }

            const unimportedList = unStagedDocs.map(d => ({
                nomorAju: d.nomor_aju,
                cmp_id: d.cmp_id,
                kodeDokumen: d.kode_dokumen
            }));

            Swal.fire({
                title: 'Tarik Semua ke Staging H2H?',
                html: `Ditemukan <b>${unimportedList.length} dokumen</b> pada tanggal <b>${currentModalDate}</b> yang belum ditarik ke Staging H2H.<br><br>Apakah Anda ingin menarik seluruh data dokumen & item pabean ini secara otomatis?`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: '<i class="fas fa-bolt"></i> Ya, Tarik Semua',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#1890ff'
            }).then(result => {
                if (result.isConfirmed) {
                    startBatchH2h(unimportedList);
                }
            });
        }

        function renderMasterDetailPanes() {
            const wItems = currentModalWinlineItems;
            const cItems = currentModalCustomsItems;

            // 1. Group Winline Items by dn_no
            groupedWinlineDocs = {};
            let totalWinlineQty = 0;
            wItems.forEach(r => {
                const dn = r.dn_no || 'NO_DN';
                if (!groupedWinlineDocs[dn]) {
                    const tType = r.trx_type || ((r.dn_no && (r.dn_no.startsWith('IDNSC') || (r.po_number && r.po_number.startsWith('POSC')))) ? 'Subcon' : 'Pembelian');
                    groupedWinlineDocs[dn] = {
                        dn_no: r.dn_no,
                        po_number: r.po_number,
                        order_dt: r.order_dt,
                        supplier_name: r.supplier_name,
                        trx_type: tType,
                        items: [],
                        total_qty: 0
                    };
                }
                groupedWinlineDocs[dn].items.push(r);
                groupedWinlineDocs[dn].total_qty += r.qty;
                totalWinlineQty += r.qty;
            });
            const allWDocList = Object.values(groupedWinlineDocs);

            // 2. Group Customs Items by Document Key (nomor_daftar or nomor_aju)
            groupedCustomsDocs = {};
            let totalCustomsQty = 0;
            cItems.forEach(r => {
                const k = (r.nomor_daftar && r.nomor_daftar !== '-') ? (r.kode_dokumen + '_' + r.nomor_daftar) : (r.nomor_aju || 'NO_DOC');
                if (!groupedCustomsDocs[k]) {
                    const tType = r.trx_type || (['262', '261'].includes(String(r.kode_dokumen)) ? 'Subcon' : 'Pembelian');
                    groupedCustomsDocs[k] = {
                        docKey: k,
                        kode_dokumen: r.kode_dokumen,
                        nomor_daftar: r.nomor_daftar,
                        tanggal_daftar: r.tanggal_daftar,
                        nomor_aju: r.nomor_aju,
                        nomor_bukti: r.nomor_bukti,
                        nomor_po: r.nomor_po,
                        pemasok: r.pemasok,
                        cmp_id: r.cmp_id,
                        idHeader: r.idHeader,
                        in_staging: r.in_staging,
                        trx_type: tType,
                        items: [],
                        total_qty: 0
                    };
                }
                if (r.kode_barang && r.kode_barang !== '-') {
                    groupedCustomsDocs[k].items.push(r);
                    groupedCustomsDocs[k].total_qty += r.qty;
                    totalCustomsQty += r.qty;
                }
            });
            const allCDocList = Object.values(groupedCustomsDocs);

            // 3. Hitung Rekap Breakdown Trx & Dokumen Pabean
            let wBeliDocs = 0, wSubconDocs = 0;
            allWDocList.forEach(d => {
                if (d.trx_type === 'Subcon') wSubconDocs++; else wBeliDocs++;
            });

            let cBeliDocs = 0, cSubconDocs = 0;
            const cDocBreakdown = {};
            allCDocList.forEach(d => {
                if (d.trx_type === 'Subcon') cSubconDocs++; else cBeliDocs++;
                const kd = String(d.kode_dokumen || '');
                if (!cDocBreakdown[kd]) cDocBreakdown[kd] = { count: 0, qty: 0 };
                cDocBreakdown[kd].count++;
                cDocBreakdown[kd].qty += d.total_qty;
            });

            // Update Header Rekap Bar
            const elRW = document.getElementById('rekapTrxWinlineTotal');
            if (elRW) elRW.innerText = `Pembelian: ${wBeliDocs} | Subcon: ${wSubconDocs}`;
            const elRC = document.getElementById('rekapTrxCustomsTotal');
            if (elRC) elRC.innerText = `Pembelian: ${cBeliDocs} | Subcon: ${cSubconDocs}`;

            // Render Customs Dokumen Breakdown Pills (BC 40, BC 262, BC 27 IN, dll)
            const bcWrap = document.getElementById('modalBcBreakdownWrap');
            if (bcWrap) {
                let bcHtml = '';
                const sortedKds = Object.keys(cDocBreakdown).sort((a,b) => {
                    const order = {'40':1, '262':2, '27':3, '23':4};
                    return (order[a] || 99) - (order[b] || 99);
                });
                sortedKds.forEach(kd => {
                    const info = cDocBreakdown[kd];
                    const cls = (kd === '40') ? 'doc-pill-40' : (kd === '262' ? 'doc-pill-262' : (kd === '27' ? 'doc-pill-27' : 'doc-pill-23'));
                    const lbl = (kd === '27') ? 'BC 2.7 IN' : ('BC ' + (kd === '262' ? '2.6.2' : (kd === '40' ? '4.0' : (kd === '23' ? '2.3' : kd))));
                    bcHtml += `<span class="doc-pill ${cls}" title="${lbl}: ${info.count} Dokumen (${formatNumber(info.qty, 2)} Qty)">${lbl}: <b>${info.count}</b> <small>(${formatNumber(info.qty, 0)})</small></span>`;
                });
                bcWrap.innerHTML = bcHtml || '<span style="font-size:10px; color:var(--text-muted);">-</span>';
            }

            // Tombol "Tarik Semua Belum Staging" di Header Customs Master
            const unStagedDocs = allCDocList.filter(d => d.in_staging !== 1 && d.nomor_aju);
            const btnPullAll = document.getElementById('btnPullAllModal');
            if (btnPullAll) {
                if (currentModalSource === 'bc_ceisa_data' && unStagedDocs.length > 0) {
                    btnPullAll.style.display = 'inline-flex';
                    btnPullAll.innerHTML = `<i class="fas fa-bolt"></i> Tarik Semua Belum Staging (${unStagedDocs.length})`;
                } else {
                    btnPullAll.style.display = 'none';
                }
            }

            // 4. Update Summary Strip Atas
            document.getElementById('sumWinlineDocs').innerText = allWDocList.length;
            document.getElementById('sumWinlineQty').innerText = formatNumber(totalWinlineQty, 2);
            document.getElementById('sumCustomsDocs').innerText = allCDocList.length;
            document.getElementById('sumCustomsQty').innerText = formatNumber(totalCustomsQty, 2);

            const diffDocs = allWDocList.length - allCDocList.length;
            const diffQty = totalWinlineQty - totalCustomsQty;
            const diffBadge = document.getElementById('summaryDiffBadge');
            const diffDocsEl = document.getElementById('sumDiffDocs');
            const diffQtyEl = document.getElementById('sumDiffQty');

            diffDocsEl.innerText = `${diffDocs === 0 ? 'Match' : (diffDocs > 0 ? '+' + diffDocs : diffDocs)} Dokumen`;
            diffQtyEl.innerText = `Selisih: ${diffQty > 0 ? '+' : ''}${formatNumber(diffQty, 2)} Qty`;

            if (diffDocs === 0 && Math.abs(diffQty) < 0.001) {
                diffBadge.className = 'summary-diff-badge diff-match';
            } else {
                diffBadge.className = 'summary-diff-badge diff-variance';
            }

            // 5. Terapkan Filter Jenis Transaksi jika aktif
            const wDocList = (currentModalTrxFilter === 'ALL') 
                ? allWDocList 
                : allWDocList.filter(d => d.trx_type === currentModalTrxFilter);
            const cDocList = (currentModalTrxFilter === 'ALL') 
                ? allCDocList 
                : allCDocList.filter(d => d.trx_type === currentModalTrxFilter);

            document.getElementById('paneWinlineMasterCount').innerText = `${wDocList.length} Dokumen`;
            document.getElementById('paneCustomsMasterCount').innerText = `${cDocList.length} Dokumen`;

            // 6. Render Master Winline Table
            const tbodyWM = document.getElementById('tbodyWinlineMaster');
            if (wDocList.length === 0) {
                tbodyWM.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:20px; color:var(--text-muted);">Tidak ada transaksi IDN Winline${currentModalTrxFilter !== 'ALL' ? ' (' + currentModalTrxFilter + ')' : ''} pada tanggal ini.</td></tr>`;
                selectedWinlineDn = null;
            } else {
                let htmlWM = '';
                wDocList.forEach((r, idx) => {
                    const isSel = (selectedWinlineDn === r.dn_no) || (!selectedWinlineDn && idx === 0);
                    if (isSel) selectedWinlineDn = r.dn_no;
                    const tagClass = (r.trx_type === 'Subcon') ? 'badge-tag-subcon' : 'badge-tag-pembelian';
                    htmlWM += `
                        <tr class="master-row ${isSel ? 'selected-winline' : ''}" id="mRowW_${escapeHtml(r.dn_no)}" onclick="selectWinlineDoc('${escapeHtml(r.dn_no)}')">
                            <td><span class="badge-doc badge-dn">${escapeHtml(r.dn_no)}</span></td>
                            <td style="text-align:center;"><span class="${tagClass}">${escapeHtml(r.trx_type)}</span></td>
                            <td>${r.po_number ? `<span class="badge-doc badge-po">${escapeHtml(r.po_number)}</span>` : '-'}</td>
                            <td style="max-width:140px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="${escapeHtml(r.supplier_name)}"><strong>${escapeHtml(r.supplier_name || '-')}</strong></td>
                            <td style="color:var(--text-muted); font-size:10px;">${escapeHtml(r.order_dt || '-')}</td>
                            <td style="text-align:center;"><span class="badge-doc badge-seq">${r.items.length} Item</span></td>
                            <td style="text-align:right; font-weight:700; color:#1890ff;">${formatNumber(r.total_qty, 2)}</td>
                        </tr>
                    `;
                });
                tbodyWM.innerHTML = htmlWM;
            }

            // 7. Render Master Customs Table
            const tbodyCM = document.getElementById('tbodyCustomsMaster');
            if (cDocList.length === 0) {
                tbodyCM.innerHTML = `<tr><td colspan="8" style="text-align:center; padding:20px; color:var(--text-muted);">Tidak ada transaksi dokumen pabean${currentModalTrxFilter !== 'ALL' ? ' (' + currentModalTrxFilter + ')' : ''} pada tanggal ini.</td></tr>`;
                selectedCustomsKey = null;
            } else {
                let htmlCM = '';
                cDocList.forEach((r, idx) => {
                    const isSel = (selectedCustomsKey === r.docKey) || (!selectedCustomsKey && idx === 0);
                    if (isSel) selectedCustomsKey = r.docKey;

                    let statusStagingCol = '';
                    if (r.in_staging === 1) {
                        statusStagingCol = `<span class="badge-staging-ok" style="font-size:9px;"><i class="fas fa-check-circle"></i> Staging</span>`;
                    } else {
                        statusStagingCol = `
                            <button type="button" class="btn-custom btn-primary" style="height:18px; padding:0 5px; font-size:8.5px;" onclick="event.stopPropagation(); pullSingleH2h('${escapeHtml(r.nomor_aju)}', '${escapeHtml(r.cmp_id)}', this)" title="Tarik dokumen ini ke Staging">
                                <i class="fas fa-download"></i> Tarik
                            </button>
                        `;
                    }

                    const tagClass = (r.trx_type === 'Subcon') ? 'badge-tag-subcon' : 'badge-tag-pembelian';

                    htmlCM += `
                        <tr class="master-row ${isSel ? 'selected-customs' : ''}" id="mRowC_${escapeHtml(r.docKey)}" onclick="selectCustomsDoc('${escapeHtml(r.docKey)}')">
                            <td><span class="badge-doc badge-bc">BC ${escapeHtml(r.kode_dokumen)}</span></td>
                            <td style="text-align:center;"><span class="${tagClass}">${escapeHtml(r.trx_type)}</span></td>
                            <td>
                                <strong>${escapeHtml(r.nomor_daftar || '-')}</strong>
                                ${r.nomor_aju ? `<div style="font-size:9px; color:#1890ff; font-family:Consolas, monospace; line-height:1.2; margin-top:2px; word-break:break-all;" title="Nomor AJU: ${escapeHtml(r.nomor_aju)}"><i class="fa-solid fa-hashtag" style="font-size:8px; opacity:0.7;"></i> ${escapeHtml(r.nomor_aju)}</div>` : ''}
                            </td>
                            <td style="color:var(--text-muted); font-size:10px;">${escapeHtml(r.tanggal_daftar || '-')}</td>
                            <td style="max-width:140px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="${escapeHtml(r.pemasok)}">
                                <strong style="color:var(--text-main); font-size:10.5px;">${escapeHtml(r.pemasok || '-')}</strong>
                            </td>
                            <td style="text-align:center;"><span class="badge-doc badge-seq">${r.items.length} Item</span></td>
                            <td style="text-align:right; font-weight:700; color:#13c2c2;">${formatNumber(r.total_qty, 2)}</td>
                            <td style="text-align:center;">${statusStagingCol}</td>
                        </tr>
                    `;
                });
                tbodyCM.innerHTML = htmlCM;
            }

            // 8. Render Detail Panels for selected documents
            renderWinlineDetail(selectedWinlineDn);
            renderCustomsDetail(selectedCustomsKey);
        }

        function selectWinlineDoc(dnNo) {
            selectedWinlineDn = dnNo;
            document.querySelectorAll('#tbodyWinlineMaster tr').forEach(r => r.classList.remove('selected-winline'));
            const el = document.getElementById('mRowW_' + dnNo);
            if (el) el.classList.add('selected-winline');
            renderWinlineDetail(dnNo);
        }

        function renderWinlineDetail(dnNo) {
            const titleEl = document.getElementById('detailWinlineTitle');
            const badgeEl = document.getElementById('detailWinlineCount');
            const tbody = document.getElementById('tbodyWinlineDetail');

            if (!dnNo || !groupedWinlineDocs[dnNo]) {
                titleEl.innerText = 'Pilih salah satu IDN di atas';
                badgeEl.style.display = 'none';
                tbody.innerHTML = `<tr><td colspan="4" style="text-align:center; padding:15px; color:var(--text-muted);">Pilih salah satu baris IDN pada tabel di atas untuk menampilkan rincian barang.</td></tr>`;
                return;
            }

            const doc = groupedWinlineDocs[dnNo];
            titleEl.innerText = `${doc.dn_no} — ${doc.supplier_name || 'Tanpa Supplier'}`;
            badgeEl.innerText = `${doc.items.length} Item • Total Qty: ${formatNumber(doc.total_qty, 2)}`;
            badgeEl.style.display = 'inline-block';

            let html = '';
            doc.items.forEach(it => {
                html += `
                    <tr>
                        <td style="text-align:center; color:var(--text-muted); font-size:10px;">${it.seq}</td>
                        <td><code style="font-weight:700;">${escapeHtml(it.item_code)}</code></td>
                        <td>${escapeHtml(it.item_name)}</td>
                        <td style="text-align:right; font-weight:700; color:#1890ff;">${formatNumber(it.qty, 2)}</td>
                    </tr>
                `;
            });
            tbody.innerHTML = html;
        }

        function selectCustomsDoc(docKey) {
            selectedCustomsKey = docKey;
            document.querySelectorAll('#tbodyCustomsMaster tr').forEach(r => r.classList.remove('selected-customs'));
            const el = document.getElementById('mRowC_' + docKey);
            if (el) el.classList.add('selected-customs');
            renderCustomsDetail(docKey);
        }

        function renderCustomsDetail(docKey) {
            const titleEl = document.getElementById('detailCustomsTitle');
            const badgeEl = document.getElementById('detailCustomsCount');
            const tbody = document.getElementById('tbodyCustomsDetail');

            if (!docKey || !groupedCustomsDocs[docKey]) {
                titleEl.innerText = 'Pilih salah satu Dokumen di atas';
                badgeEl.style.display = 'none';
                tbody.innerHTML = `<tr><td colspan="5" style="text-align:center; padding:15px; color:var(--text-muted);">Pilih salah satu baris Dokumen BC pada tabel di atas untuk menampilkan rincian barang.</td></tr>`;
                return;
            }

            const doc = groupedCustomsDocs[docKey];
            const ajuHtml = doc.nomor_aju ? `<span style="font-family:Consolas, monospace; font-size:10.5px; color:#1890ff; font-weight:normal; margin-left:4px;" title="Nomor Pengajuan">[AJU: ${escapeHtml(doc.nomor_aju)}]</span>` : '';
            const docLabel = (doc.nomor_daftar && doc.nomor_daftar !== '-') 
                ? `BC ${doc.kode_dokumen} No. ${doc.nomor_daftar} ${ajuHtml}` 
                : `BC ${doc.kode_dokumen} ${ajuHtml || '[AJU: -]'}`;
            titleEl.innerHTML = `${docLabel} — <span style="color:var(--text-main); font-weight:600;">${escapeHtml(doc.pemasok || 'Tanpa Pemasok')}</span>`;
            badgeEl.innerText = `${doc.items.length} Item • Total Qty: ${formatNumber(doc.total_qty, 2)}`;
            badgeEl.style.display = 'inline-block';

            if (doc.items.length === 0) {
                if (currentModalSource === 'bc_ceisa_data' && doc.in_staging !== 1) {
                    tbody.innerHTML = `
                        <tr>
                            <td colspan="5" style="text-align:center; padding:20px; color:var(--text-muted);">
                                <div><i class="fas fa-exclamation-triangle" style="color:#fa8c16; font-size:14px;"></i> Dokumen ini belum ditarik ke staging lokal.</div>
                                <div style="font-size:10px; margin-top:4px;">Klik tombol <b>Tarik</b> pada tabel Header Dokumen di atas untuk memuat rincian barang dokumen ini.</div>
                            </td>
                        </tr>
                    `;
                } else {
                    tbody.innerHTML = `<tr><td colspan="5" style="text-align:center; padding:15px; color:var(--text-muted);">Tidak ada rincian item barang untuk dokumen ini.</td></tr>`;
                }
                return;
            }

            let html = '';
            doc.items.forEach((it, idx) => {
                html += `
                    <tr>
                        <td style="text-align:center; color:var(--text-muted); font-size:10px;">${idx + 1}</td>
                        <td><code style="font-weight:700;">${escapeHtml(it.kode_barang)}</code></td>
                        <td>${escapeHtml(it.uraian)}</td>
                        <td style="color:var(--text-muted); font-size:10px;">${escapeHtml(it.sat || '-')}</td>
                        <td style="text-align:right; font-weight:700; color:#13c2c2;">${formatNumber(it.qty, 2)}</td>
                    </tr>
                `;
            });
            tbody.innerHTML = html;
        }

        function closeDrilldownModal() {
            document.getElementById('drilldownModal').style.display = 'none';
        }

        // Close modal on backdrop click
        document.getElementById('drilldownModal').addEventListener('click', (e) => {
            if (e.target.id === 'drilldownModal') closeDrilldownModal();
        });

        // =========================================================
        // HANDLER 3B: TARIK SATU DOKUMEN H2H KE STAGING
        // =========================================================
        async function pullSingleH2h(aju, cmpId, btnEl) {
            if (!aju) {
                Swal.fire({ icon: 'error', title: 'Error', text: 'Nomor AJU tidak ditemukan.' });
                return;
            }
            if (btnEl) {
                btnEl.disabled = true;
                btnEl.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Menarik...';
            }

            try {
                const res = await fetch(`winline_compare.php?action=import_h2h_single&nomor_aju=${encodeURIComponent(aju)}&cmp_id=${encodeURIComponent(cmpId || '')}`);
                const json = await res.json();

                if (json.status === 'OK') {
                    Swal.fire({
                        icon: 'success',
                        title: 'Berhasil Tarik ke Staging!',
                        text: `Dokumen ${aju} berhasil diimpor dari API LNSW ke Staging H2H. Item dan kuantiti telah dimutakhirkan.`,
                        timer: 2500,
                        showConfirmButton: false
                    });

                    // Reload modal detail dan compare summary
                    if (currentModalDate) {
                        openDrilldownModal(currentModalDate, currentModalSide);
                    }
                    loadCompareSummary();
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Gagal Menarik Dokumen',
                        text: json.message || 'Terjadi kesalahan saat menarik data dari gateway LNSW.'
                    });
                    if (btnEl) {
                        btnEl.disabled = false;
                        btnEl.innerHTML = '<i class="fas fa-cloud-download-alt"></i> Tarik';
                    }
                }
            } catch (err) {
                Swal.fire({ icon: 'error', title: 'Kesalahan Jaringan', text: err.message });
                if (btnEl) {
                    btnEl.disabled = false;
                    btnEl.innerHTML = '<i class="fas fa-cloud-download-alt"></i> Tarik';
                }
            }
        }

        // =========================================================
        // HANDLER 3C: BATCH TARIK DATA H2H KE STAGING (ALL PER RANGE)
        // =========================================================
        async function checkAndSyncH2hStaging() {
            const tglAwal = document.getElementById('cmpDateFrom').value;
            const tglAkhir = document.getElementById('cmpDateTo').value;
            const plant = document.getElementById('cmpPlant').value;
            const checkedDocs = [];
            document.querySelectorAll('.doc-filter-chk:checked').forEach(c => checkedDocs.push(c.value));

            const btn = document.getElementById('btnTarikH2hStaging');
            if (btn) btn.disabled = true;

            try {
                const params = new URLSearchParams({
                    action: 'get_unimported_h2h',
                    tgl_awal: tglAwal,
                    tgl_akhir: tglAkhir,
                    plant: plant,
                    doc_types: checkedDocs.join(',')
                });

                const res = await fetch(`winline_compare.php?${params.toString()}`);
                const json = await res.json();
                if (btn) btn.disabled = false;

                if (json.status !== 'OK') throw new Error(json.message);

                const unimportedList = json.data || [];
                if (unimportedList.length === 0) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Data Mutakhir!',
                        text: `Semua dokumen pabean pada periode ${tglAwal} s/d ${tglAkhir} sudah ditarik ke Staging H2H.`
                    });
                    return;
                }

                const result = await Swal.fire({
                    title: 'Tarik ke Staging H2H?',
                    html: `Ditemukan <b>${unimportedList.length} dokumen</b> CEISA pada periode <b>${tglAwal} s/d ${tglAkhir}</b> yang belum ditarik ke Staging H2H.<br><br>Apakah Anda ingin menarik semua data dokumen & item pabean ke Staging sekarang secara otomatis tanpa harus membuka menu Daftar Dokumen?`,
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonText: '<i class="fas fa-cloud-download-alt"></i> Ya, Tarik Semua',
                    cancelButtonText: 'Batal',
                    confirmButtonColor: '#1890ff'
                });

                if (result.isConfirmed) {
                    startBatchH2h(unimportedList);
                }

            } catch (err) {
                if (btn) btn.disabled = false;
                Swal.fire({ icon: 'error', title: 'Gagal Memeriksa Data', text: err.message });
            }
        }

        async function startBatchH2h(docList) {
            batchH2hCancelled = false;
            batchH2hInProgress = true;

            document.getElementById('batchH2hModal').style.display = 'flex';
            document.getElementById('batchH2hTotalCount').innerText = docList.length;
            document.getElementById('batchH2hSuccessCount').innerText = '0';
            document.getElementById('batchH2hFailedCount').innerText = '0';
            document.getElementById('batchH2hProgressBar').style.width = '0%';
            document.getElementById('batchH2hPercent').innerText = '0%';
            document.getElementById('batchH2hLogList').innerHTML = '';
            document.getElementById('btnBatchH2hCancel').innerText = 'Batalkan';

            let success = 0;
            let failed = 0;

            for (let i = 0; i < docList.length; i++) {
                if (batchH2hCancelled) {
                    appendBatchH2hLog(`[DIBATALKAN] Penarikan dibatalkan oleh pengguna.`, 'color:#faad14;');
                    break;
                }

                const item = docList[i];
                const num = i + 1;
                document.getElementById('batchH2hStatusText').innerHTML = `[${num}/${docList.length}] Menarik AJU: <b style="color:var(--primary); font-family:monospace;">${item.nomorAju}</b>...`;

                try {
                    const res = await fetch(`winline_compare.php?action=import_h2h_single&nomor_aju=${encodeURIComponent(item.nomorAju)}&cmp_id=${encodeURIComponent(item.cmp_id || '')}`);
                    const json = await res.json();

                    if (json.status === 'OK') {
                        success++;
                        document.getElementById('batchH2hSuccessCount').innerText = success;
                        appendBatchH2hLog(`[✓ OK] ${item.nomorAju} (${item.kodeDokumen}) berhasil ditarik ke staging.`, 'color:#52c41a;');
                    } else {
                        failed++;
                        document.getElementById('batchH2hFailedCount').innerText = failed;
                        appendBatchH2hLog(`[✗ GAGAL] ${item.nomorAju}: ${json.message || 'Gagal'}`, 'color:#f5222d;');
                    }
                } catch (e) {
                    failed++;
                    document.getElementById('batchH2hFailedCount').innerText = failed;
                    appendBatchH2hLog(`[✗ ERROR] ${item.nomorAju}: ${e.message}`, 'color:#f5222d;');
                }

                const pct = Math.round((num / docList.length) * 100);
                document.getElementById('batchH2hProgressBar').style.width = `${pct}%`;
                document.getElementById('batchH2hPercent').innerText = `${pct}%`;
            }

            batchH2hInProgress = false;
            document.getElementById('btnBatchH2hCancel').innerText = 'Tutup';
            document.getElementById('batchH2hStatusText').innerHTML = `<b>Selesai!</b> Berhasil: <span style="color:#52c41a;">${success}</span>, Gagal: <span style="color:#f5222d;">${failed}</span>.`;

            // Reload compare summary & drilldown modal jika sedang dibuka
            loadCompareSummary();
            if (currentModalDate) {
                openDrilldownModal(currentModalDate, currentModalSide);
            }
        }

        function appendBatchH2hLog(text, style = '') {
            const list = document.getElementById('batchH2hLogList');
            if (!list) return;
            const div = document.createElement('div');
            div.style.cssText = style;
            div.innerText = text;
            list.appendChild(div);
            list.scrollTop = list.scrollHeight;
        }

        function cancelBatchH2h() {
            if (batchH2hInProgress) {
                batchH2hCancelled = true;
                document.getElementById('btnBatchH2hCancel').innerText = 'Menutup...';
            } else {
                closeBatchH2hModal();
            }
        }

        function closeBatchH2hModal() {
            document.getElementById('batchH2hModal').style.display = 'none';
        }

        // Sinkronisasi CEISA 4.0 Browse
        async function syncCeisaBrowse() {
            const btn = document.getElementById('btnSyncCeisaBrowse');
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sync...';
            }

            try {
                const cmpId = document.getElementById('cmpPlant')?.value || 'FRM-1';
                const res = await fetch(`ceisa_sync_service.php?cmp_id=${encodeURIComponent(cmpId === 'ALL' ? 'FRM-1' : cmpId)}&force=1`);
                const json = await res.json();
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-sync"></i> Sync CEISA';
                }

                Swal.fire({
                    icon: 'success',
                    title: 'Sinkronisasi CEISA',
                    text: json.message || 'Sinkronisasi daftar dokumen CEISA 4.0 berhasil.',
                    timer: 2000,
                    showConfirmButton: false
                });

                loadCompareSummary();

            } catch (e) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-sync"></i> Sync CEISA';
                }
                Swal.fire({ icon: 'error', title: 'Gagal Sync CEISA', text: e.message });
            }
        }

        function applyTheme(theme) {
            if (theme !== 'light' && theme !== 'dark') theme = 'light';
            document.body.setAttribute('data-theme', theme);
            document.documentElement.setAttribute('data-theme', theme);
        }

        function applyWinlineLanguage(lang) {
            if (!['id', 'en', 'vi'].includes(lang)) lang = 'id';
            currentLang = lang;
            localStorage.setItem('ceisa_app_lang', lang);

            const dict = I18N_WINLINE[lang] || I18N_WINLINE['id'];

            // 1. Title
            const titleEl = document.getElementById('pageTitleText');
            if (titleEl) {
                titleEl.innerText = (currentTab === 'idn') ? dict.title_idn : dict.title_compare;
            }

            // 2. Tabs
            const tabBtns = document.querySelectorAll('.main-tab-btn');
            if (tabBtns.length >= 2) {
                tabBtns[0].innerHTML = `<i class="fas fa-inbox"></i> ${dict.tab_idn}`;
                tabBtns[1].innerHTML = `<i class="fas fa-balance-scale"></i> ${dict.tab_compare}`;
            }

            // 3. Quick Presets
            document.querySelectorAll('.quick-presets').forEach(container => {
                const btns = container.querySelectorAll('.preset-btn');
                if (btns.length >= 5) {
                    btns[0].innerText = dict.preset_today;
                    btns[1].innerText = dict.preset_yesterday;
                    btns[2].innerText = dict.preset_last7;
                    btns[3].innerText = dict.preset_this_month;
                    btns[4].innerText = dict.preset_last_month;
                }
            });

            // 4. View IDN Filters & Buttons
            const elFltIdnPeriod = document.querySelector('#view-idn .filter-label');
            if (elFltIdnPeriod) elFltIdnPeriod.innerHTML = `<i class="far fa-calendar-alt"></i> ${dict.period_idn}`;
            
            const idnSearch = document.getElementById('idnSearch');
            if (idnSearch) idnSearch.placeholder = dict.search_idn_ph;

            const btnShow = document.querySelector('#view-idn .btn-primary');
            if (btnShow) btnShow.innerHTML = `<i class="fas fa-search"></i> ${dict.btn_show}`;
            const btnExpIdn = document.querySelector('#view-idn .btn-success');
            if (btnExpIdn) btnExpIdn.innerHTML = `<i class="fas fa-file-excel"></i> ${dict.btn_export}`;

            // KPI IDN
            const kpiIdn = document.querySelectorAll('#view-idn .kpi-card');
            if (kpiIdn.length >= 5) {
                const t0 = kpiIdn[0].querySelector('.kpi-title'); if (t0) t0.innerText = dict.kpi_total_dn;
                const s0 = kpiIdn[0].querySelector('.kpi-sub'); if (s0) s0.innerText = dict.kpi_dn_sub;
                const t1 = kpiIdn[1].querySelector('.kpi-title'); if (t1) t1.innerText = dict.kpi_total_po;
                const s1 = kpiIdn[1].querySelector('.kpi-sub'); if (s1) s1.innerText = dict.kpi_po_sub;
                const t2 = kpiIdn[2].querySelector('.kpi-title'); if (t2) t2.innerText = dict.kpi_total_items;
                const s2 = kpiIdn[2].querySelector('.kpi-sub'); if (s2) s2.innerText = dict.kpi_items_sub;
                const t3 = kpiIdn[3].querySelector('.kpi-title'); if (t3) t3.innerText = dict.kpi_total_qty_idn;
                const s3 = kpiIdn[3].querySelector('.kpi-sub'); if (s3) s3.innerText = dict.kpi_qty_sub;
                const t4 = kpiIdn[4].querySelector('.kpi-title'); if (t4) t4.innerText = dict.kpi_total_supplier;
                const s4 = kpiIdn[4].querySelector('.kpi-sub'); if (s4) s4.innerText = dict.kpi_supplier_sub;
            }

            // Table IDN Headers
            const thsIdn = document.querySelectorAll('#tableIdn thead th');
            if (thsIdn.length >= 10) {
                thsIdn[0].innerText = dict.th_no;
                thsIdn[1].innerText = dict.th_tgl_idn;
                thsIdn[2].innerText = dict.th_no_idn;
                thsIdn[3].innerText = dict.th_no_po;
                thsIdn[4].innerText = dict.th_tgl_po;
                thsIdn[5].innerText = dict.th_supplier;
                thsIdn[6].innerText = dict.th_seq;
                thsIdn[7].innerText = dict.th_kode_brg;
                thsIdn[8].innerText = dict.th_nama_brg;
                thsIdn[9].innerText = dict.th_qty;
            }

            // 5. View Compare Filters & Buttons
            const cmpLabels = document.querySelectorAll('#view-compare .filter-label');
            if (cmpLabels.length >= 4) {
                cmpLabels[0].innerHTML = `<i class="far fa-calendar-alt"></i> ${dict.period_cmp}`;
                cmpLabels[1].innerHTML = `<i class="fas fa-database"></i> ${dict.source_pabean}`;
                cmpLabels[2].innerHTML = `<i class="fas fa-industry"></i> ${dict.plant_label}`;
                cmpLabels[3].innerHTML = `<i class="fas fa-file-invoice"></i> ${dict.docs_inbound_label}`;
                if (cmpLabels[4]) cmpLabels[4].innerHTML = `<i class="fas fa-filter"></i> ${dict.status_label}`;
            }

            const optSource = document.getElementById('cmpSource');
            if (optSource) {
                for (let i = 0; i < optSource.options.length; i++) {
                    if (optSource.options[i].value === 'bc_ceisa_data') optSource.options[i].text = dict.source_ceisa;
                    if (optSource.options[i].value === 'bc_1ab2') optSource.options[i].text = dict.source_bc1ab2;
                }
            }

            const optStatus = document.getElementById('cmpStatusFilter');
            if (optStatus && optStatus.options.length >= 5) {
                optStatus.options[0].text = dict.status_all;
                optStatus.options[1].text = `⚠️ ${dict.status_var_only}`;
                optStatus.options[2].text = `✅ ${dict.status_match_only}`;
                optStatus.options[3].text = `🔵 ${dict.status_winline_only}`;
                optStatus.options[4].text = `🟠 ${dict.status_customs_only}`;
            }

            const btnCmp = document.querySelector('#view-compare button[onclick="loadCompareSummary()"]');
            if (btnCmp) btnCmp.innerHTML = `<i class="fas fa-sync-alt"></i> ${dict.btn_compare}`;
            const btnExpCmp = document.querySelector('#view-compare button[onclick="exportCompareExcel()"]');
            if (btnExpCmp) btnExpCmp.innerHTML = `<i class="fas fa-file-excel"></i> ${dict.btn_export_rekap}`;
            const btnSyncC = document.getElementById('btnSyncCeisaBrowse');
            if (btnSyncC) btnSyncC.innerHTML = `<i class="fas fa-sync"></i> ${dict.btn_sync_ceisa}`;

            // KPI Compare
            const kpiCmp = document.querySelectorAll('#view-compare .kpi-card');
            if (kpiCmp.length >= 4) {
                const tc0 = kpiCmp[0].querySelector('.kpi-title'); if (tc0) tc0.innerText = dict.kpi_cmp_winline_qty;
                const tc1 = kpiCmp[1].querySelector('.kpi-title'); if (tc1) tc1.innerText = dict.kpi_cmp_customs_qty;
                const tc2 = kpiCmp[2].querySelector('.kpi-title'); if (tc2) tc2.innerText = dict.kpi_cmp_net_qty;
                const tc3 = kpiCmp[3].querySelector('.kpi-title'); if (tc3) tc3.innerText = dict.kpi_cmp_match_rate;
            }

            // Table Compare Headers
            const thTanggal = document.querySelector('#tableCompare thead th.th-date');
            if (thTanggal) thTanggal.innerText = dict.th_tanggal;
            const thWinlineHdr = document.querySelector('#tableCompare thead th.th-winline-hdr');
            if (thWinlineHdr) thWinlineHdr.innerHTML = `📥 ${dict.th_winline_hdr.replace('📥 ', '')}`;
            const thCustomsHdr = document.querySelector('#tableCompare thead th.th-customs-hdr');
            if (thCustomsHdr) thCustomsHdr.innerHTML = `🛳️ ${dict.th_customs_hdr.replace('🛳️ ', '')}`;
            const thVarianceHdr = document.querySelector('#tableCompare thead th.th-variance-hdr');
            if (thVarianceHdr) thVarianceHdr.innerHTML = `⚖️ ${dict.th_variance_hdr.replace('⚖️ ', '')}`;
            const thStatus = document.querySelector('#tableCompare thead th.th-status');
            if (thStatus) thStatus.innerText = dict.th_status;
            const thAksi = document.querySelector('#tableCompare thead th.th-action');
            if (thAksi) thAksi.innerText = dict.th_aksi;

            const subs = document.querySelectorAll('#tableCompare thead tr.thead-row-sub th');
            if (subs.length >= 8) {
                subs[0].innerText = dict.th_dokumen;
                subs[1].innerText = dict.th_item;
                subs[2].innerText = dict.th_total_qty;
                subs[3].innerText = dict.th_dokumen;
                subs[4].innerText = dict.th_item;
                subs[5].innerText = dict.th_total_qty;
                subs[6].innerText = dict.th_delta_dok;
                subs[7].innerText = dict.th_delta_qty;
            }

            // Modal Pills
            const btnBoth = document.getElementById('btnSideBoth');
            if (btnBoth) btnBoth.innerHTML = `<i class="fas fa-columns"></i> ${dict.modal_pill_both}`;
            const btnW = document.getElementById('btnSideWinline');
            if (btnW) btnW.innerHTML = `<i class="fas fa-inbox"></i> ${dict.modal_pill_winline}`;
            const btnC = document.getElementById('btnSideCustoms');
            if (btnC) btnC.innerHTML = `<i class="fas fa-passport"></i> ${dict.modal_pill_customs}`;

            // Trigger Google Translate combo if present
            const combo = document.querySelector('.goog-te-combo');
            if (combo && combo.value !== lang) {
                combo.value = lang;
                combo.dispatchEvent(new Event('change'));
            }
        }

        // PostMessage Listener for Cross-Frame Sync (Theme & Language)
        window.addEventListener('message', function(e) {
            if (!e.data) return;
            if (e.data.type === 'SET_LANGUAGE') {
                applyWinlineLanguage(e.data.lang);
            }
            if (e.data.type === 'SET_THEME') {
                applyTheme(e.data.theme);
            }
        });

        // Global AJAX Switcher saat user berganti plant dari sidebar
        window.switchCompanyAjax = function(newCmpId) {
            const el = document.getElementById('cmpPlant');
            if (el) {
                el.value = newCmpId;
                initColumnResize('tableIdn', 'winline_idn_col_widths');
            initColumnResize('tableCompare', 'winline_cmp_col_widths');

            if (currentTab === 'idn') {
                    loadIdnData();
                } else {
                    loadCompareSummary();
                }
            }
        };

        // Initialize on load
                // =========================================================================
        // EXCEL GRID RESIZING, SORTING, & ROW SELECTION (Transfer.php / Ant Style)
        // =========================================================================
        function attachRowSelection(tableId) {
            const table = document.getElementById(tableId);
            if (!table) return;
            table.querySelectorAll('tbody tr').forEach(tr => {
                tr.addEventListener('click', function(e) {
                    if (e.target.closest('button') || e.target.closest('a') || e.target.closest('.clickable-cell') || e.target.closest('input')) return;
                    table.querySelectorAll('tbody tr.selected-row').forEach(r => r.classList.remove('selected-row'));
                    this.classList.add('selected-row');
                });
            });
        }

        function initColumnResize(tableId, storageKey) {
            const table = document.getElementById(tableId);
            if (!table) return;
            let savedWidths = {};
            try {
                const raw = localStorage.getItem(storageKey);
                if (raw) savedWidths = JSON.parse(raw);
            } catch(e) {}

            const ths = table.querySelectorAll('thead th[data-col]');
            ths.forEach(th => {
                const colId = th.getAttribute('data-col');
                if (!colId) return;

                if (savedWidths[colId]) {
                    th.style.width = savedWidths[colId] + 'px';
                    th.style.minWidth = savedWidths[colId] + 'px';
                    th.style.maxWidth = savedWidths[colId] + 'px';
                }

                if (th.querySelector('.col-resizer')) return;

                const resizer = document.createElement('div');
                resizer.className = 'col-resizer';
                resizer.title = 'Tarik untuk mengatur lebar kolom (Dobel-klik untuk reset)';
                th.appendChild(resizer);

                let startX = 0;
                let startWidth = 0;

                const onMouseMove = (e) => {
                    window._isGridResizing = true;
                    const diff = e.pageX - startX;
                    const newW = Math.max(25, startWidth + diff);
                    th.style.width = newW + 'px';
                    th.style.minWidth = newW + 'px';
                    th.style.maxWidth = newW + 'px';
                    resizer.classList.add('is-resizing');
                    document.body.classList.add('grid-resizing');
                };

                const onMouseUp = () => {
                    resizer.classList.remove('is-resizing');
                    document.body.classList.remove('grid-resizing');
                    document.removeEventListener('mousemove', onMouseMove);
                    document.removeEventListener('mouseup', onMouseUp);

                    setTimeout(() => { window._isGridResizing = false; }, 100);

                    try {
                        let cur = {};
                        try {
                            const r = localStorage.getItem(storageKey);
                            if (r) cur = JSON.parse(r);
                        } catch(e) {}
                        cur[colId] = Math.round(th.getBoundingClientRect().width);
                        localStorage.setItem(storageKey, JSON.stringify(cur));
                    } catch(e) {}
                };

                resizer.addEventListener('mousedown', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    startX = e.pageX;
                    startWidth = th.offsetWidth;
                    document.addEventListener('mousemove', onMouseMove);
                    document.addEventListener('mouseup', onMouseUp);
                });

                resizer.addEventListener('dblclick', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    th.style.width = '';
                    th.style.minWidth = '';
                    th.style.maxWidth = '';
                    try {
                        let cur = {};
                        try {
                            const r = localStorage.getItem(storageKey);
                            if (r) cur = JSON.parse(r);
                        } catch(e) {}
                        delete cur[colId];
                        localStorage.setItem(storageKey, JSON.stringify(cur));
                    } catch(e) {}
                });
            });
        }

        function resetColumnWidths(tableId, storageKey) {
            try {
                localStorage.removeItem(storageKey);
            } catch(e) {}
            const table = document.getElementById(tableId);
            if (!table) return;
            table.querySelectorAll('thead th[data-col]').forEach(th => {
                th.style.width = '';
                th.style.minWidth = '';
                th.style.maxWidth = '';
            });
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'info',
                title: 'Lebar kolom dikembalikan ke ukuran standar.',
                showConfirmButton: false,
                timer: 1500
            });
        }

        let tableSortStates = {};
        function sortGridTable(tableId, colIndex, type = 'string') {
            if (window._isGridResizing) return;
            const table = document.getElementById(tableId);
            if (!table) return;
            const tbody = table.querySelector('tbody');
            if (!tbody) return;
            const rows = Array.from(tbody.querySelectorAll('tr'));
            if (rows.length <= 1) return;

            if (!tableSortStates[tableId]) tableSortStates[tableId] = { col: -1, dir: 'asc' };
            const state = tableSortStates[tableId];

            if (state.col === colIndex) {
                state.dir = (state.dir === 'asc') ? 'desc' : 'asc';
            } else {
                state.col = colIndex;
                state.dir = 'asc';
            }

            const ths = table.querySelectorAll('thead th');
            ths.forEach((th, idx) => {
                const icon = th.querySelector('.sort-icon');
                if (icon) {
                    if (idx === colIndex) {
                        icon.textContent = state.dir === 'asc' ? ' ▲' : ' ▼';
                        icon.style.opacity = '1';
                        icon.style.color = 'var(--primary)';
                    } else {
                        icon.textContent = ' ↕';
                        icon.style.opacity = '0.35';
                        icon.style.color = 'inherit';
                    }
                }
            });

            rows.sort((a, b) => {
                const cellA = (a.cells[colIndex] ? a.cells[colIndex].innerText : '').trim();
                const cellB = (b.cells[colIndex] ? b.cells[colIndex].innerText : '').trim();

                if (type === 'number') {
                    const cleanA = cellA.replace(/,/g, '').replace(/[^\d.-]/g, '');
                    const cleanB = cellB.replace(/,/g, '').replace(/[^\d.-]/g, '');
                    const numA = parseFloat(cleanA);
                    const numB = parseFloat(cleanB);
                    const valA = isNaN(numA) ? -999999999 : numA;
                    const valB = isNaN(numB) ? -999999999 : numB;
                    return state.dir === 'asc' ? valA - valB : valB - valA;
                } else {
                    return state.dir === 'asc' ? cellA.localeCompare(cellB) : cellB.localeCompare(cellA);
                }
            });

            rows.forEach(r => tbody.appendChild(r));
        }

        window.addEventListener('DOMContentLoaded', () => {
            // Apply saved theme & language immediately
            const savedTheme = localStorage.getItem('ceisa_theme') || 'light';
            applyTheme(savedTheme);

            const m = document.cookie.match(/(?:^|;\s*)googtrans=\/id\/([a-z]{2})/);
            const savedLang = (m && ['id', 'en', 'vi'].includes(m[1])) ? m[1] : (localStorage.getItem('ceisa_app_lang') || 'id');
            applyWinlineLanguage(savedLang);

            initColumnResize('tableIdn', 'winline_idn_col_widths');
            initColumnResize('tableCompare', 'winline_cmp_col_widths');

            if (currentTab === 'idn') {
                loadIdnData();
            } else {
                loadCompareSummary();
            }
        });
    </script>
    <div id="google_translate_element" style="display:none;"></div>
    <script type="text/javascript">
        function googleTranslateElementInit() {
            try {
                new google.translate.TranslateElement({
                    pageLanguage: 'id',
                    includedLanguages: 'id,en,vi',
                    autoDisplay: false
                }, 'google_translate_element');
            } catch(e) {}
        }
    </script>
    <script src="/assets/winline_i18n.js"></script>
    <script type="text/javascript" src="//translate.google.com/translate_a/element.js?cb=googleTranslateElementInit"></script>
</body>
</html>
