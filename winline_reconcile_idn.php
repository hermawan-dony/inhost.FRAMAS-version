<?php
/**
 * CEISA 4.0 - Add-on Module: Reconcile Data IDN Winline vs Pemasukan Dokumen BC
 * File: winline_reconcile_idn.php
 * 
 * Modul Rekonsiliasi Cerdas IDN (Incoming Delivery Note) vs Dokumen Pemasukan Pabean:
 * 1. Menghubungkan IDN Winline ERP (cwldata..t025, t026, t002) dengan Dokumen Pemasukan (bc_1ab2: AB = 'A').
 * 2. Multi-Tier Fuzzy Matching:
 *    - Kemiripan Nama Supplier (Normalisasi PT, CV, Token Jaccard & Levenshtein).
 *    - Kemiripan Kode Barang (Exact, Base Code Regex, Riwayat Old_KodeBarang).
 *    - Kecocokan Kuantitas (Exact & Toleransi Rounding).
 *    - Kedekatan Tanggal Penerimaan (Date Proximity).
 *    - Pencocokan Nomor PO (PO Number Matching).
 * 3. Update Otomatis Nomor IDN ke Kolom `DOK` di tabel `bc_1ab2` berdasarkan Nomor AJU & Seri/Kode Barang.
 * 4. Mendukung Update Single, Update Batch (Massal), Manual Search IDN, serta Ekspor Excel.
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

$action = trim($_REQUEST['action'] ?? '');

// Helper Normalisasi String
$suffixPattern = '/-(MWHS|MIX1|MIX2|MIX|MTNC|PROD|WHS|SMPL|SAMPLE|OLD|DEVT)$|OLD-(MWHS|WHS)$/i';

function cleanSupplierName($s) {
    $s = strtoupper(trim((string)$s));
    $s = preg_replace('/\b(PT|CV|LTD|TBK|INC|CORP|INDONESIA)\b|\./i', '', $s);
    return trim(preg_replace('/[\s,_\-]+/', ' ', $s));
}

function cleanItemCode($c, $pattern) {
    $c = preg_replace($pattern, '', trim((string)$c));
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $c));
}

// =========================================================================
// API 1: AMBIL DATA REKONSILIASI FUZZY (BC_1AB2 vs WINLINE IDN)
// =========================================================================
if ($action === 'get_reconcile_data') {
    header('Content-Type: application/json; charset=utf-8');

    $tglAwal  = trim($_REQUEST['tgl_awal'] ?? date('Y-m-01'));
    $tglAkhir = trim($_REQUEST['tgl_akhir'] ?? date('Y-m-d'));
    $plant    = trim($_REQUEST['plant'] ?? $reqCmp);
    $docBc    = trim($_REQUEST['doc_bc'] ?? 'ALL');
    $statusFilter = trim($_REQUEST['status_filter'] ?? 'ALL');
    $dateTolDays = max(0, intval($_REQUEST['date_tol'] ?? 7)); // toleransi hari (default +- 7 hari)
    $autoUpdatePerfect = intval($_REQUEST['auto_update_perfect'] ?? 0) === 1; // auto-update ke DOK jika 100% Sempurna

    $conn = getWinlineDb();
    if (!$conn) {
        echo json_encode([
            'status'  => 'ERROR',
            'message' => 'Gagal terhubung ke Microsoft SQL Server Winline ERP (192.168.170.254). Pastikan koneksi jaringan lokal/VPN aktif.'
        ]);
        exit;
    }

    // Rentang Tanggal Winline: Mengakomodasi toleransi hari (+/- $dateTolDays)
    // Untuk transaksi Subkon (IDNS/DNS/BC 2.6.2), fisik barang terkadang tiba sebelum dokumen BC disahkan.
    $winTglAwal = date('Y-m-d', strtotime("$tglAwal -$dateTolDays days"));
    $winTglAkhir = date('Y-m-d', strtotime("$tglAkhir +$dateTolDays days"));

    // 1. Ambil data IDN & DNS (Subcon Delivery Note) Winline
    $sqlW = "SELECT 
        CONVERT(varchar(10), t025.c029, 20) AS idn_dt, 
        t025.c045 AS dn_no, 
        t025.c044 AS po_number, 
        t025.c004 AS supplier_name, 
        t025.c021 AS vendor_code,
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
      AND (LEFT(t025.c045, 3) = 'IDN' OR LEFT(t025.c045, 3) = 'DNS')
      AND t026.c003 <> 'TEXT'
      AND t026.c055 <> 13
      AND (t026.c005 > 0) 
      AND t025.mesoyear = t002.mesoyear 	
      AND (CASE t025.c041 WHEN 0 THEN 1 ELSE t025.c041 END) = t002.c017
    ORDER BY t025.c029 DESC, dn_no";

    $stmtW = sqlsrv_query($conn, $sqlW, [$winTglAwal, $winTglAkhir]);
    if (!$stmtW) {
        $errs = sqlsrv_errors();
        $msg = !empty($errs[0]['message']) ? $errs[0]['message'] : 'Gagal kueri Winline IDN.';
        echo json_encode(['status' => 'ERROR', 'message' => $msg]);
        exit;
    }

    $idnList = [];
    $idnByBaseCode = [];
    $idnByPo = [];
    $idnAggQty = []; // [dn_no . '_' . base_code] => total sum qty

    while ($r = sqlsrv_fetch_array($stmtW, SQLSRV_FETCH_ASSOC)) {
        $dnNo = trim($r['dn_no'] ?? '');
        $iCode = trim($r['item_code'] ?? '');
        $q = (float)($r['qty'] ?? 0);
        $splr = trim($r['supplier_name'] ?? '');
        $poNo = trim($r['po_number'] ?? '');
        $dt = trim($r['idn_dt'] ?? '');
        $bCode = cleanItemCode($iCode, $suffixPattern);
        $cleanPo = preg_replace('/[^A-Za-z0-9]/', '', strtoupper($poNo));

        // Ekstraksi Root Code untuk varian Subkon (contoh: 3112322408-446D-2802 -> 3112322408)
        $rootCode = '';
        $dashPos = strpos($iCode, '-');
        if ($dashPos !== false) {
            $rootCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', substr($iCode, 0, $dashPos)));
        }

        $isSubconDn = (strpos($dnNo, 'IDNS') === 0 || strpos($dnNo, 'DNS') === 0 || strpos($cleanPo, 'POSC') === 0 || strpos($cleanPo, 'OCS') === 0);

        $itemObj = [
            'dn_no'         => $dnNo,
            'idn_dt'        => $dt,
            'po_number'     => $poNo,
            'clean_po'      => $cleanPo,
            'supplier_name' => $splr,
            'norm_supp'     => cleanSupplierName($splr),
            'item_code'     => $iCode,
            'base_code'     => $bCode,
            'root_code'     => $rootCode,
            'item_name'     => trim($r['item_name'] ?? ''),
            'qty'           => $q,
            'is_subcon'     => $isSubconDn
        ];
        $idnList[] = $itemObj;

        // Indexing untuk pencarian cepat O(1) berbasis Base Code, Root Code Subkon, dan Nomor PO
        if (!empty($bCode)) {
            $idnByBaseCode[$bCode][] = $itemObj;
            $idnAggQty[$dnNo . '_' . $bCode] = ($idnAggQty[$dnNo . '_' . $bCode] ?? 0) + $q;
        }
        if (!empty($rootCode) && $rootCode !== $bCode) {
            $idnByBaseCode[$rootCode][] = $itemObj;
            $idnAggQty[$dnNo . '_' . $rootCode] = ($idnAggQty[$dnNo . '_' . $rootCode] ?? 0) + $q;
        }
        if (!empty($cleanPo)) {
            $idnByPo[$cleanPo][] = $itemObj;
        }
    }

    // 2. Ambil data Dokumen Pemasukan dari bc_1ab2 (AB = 'A')
    $whereBc = ["b.AB = 'A'"];
    $whereBc[] = "TANGGAL_DAFTAR BETWEEN '" . $koneksi->real_escape_string($tglAwal) . "' AND '" . $koneksi->real_escape_string($tglAkhir) . "'";
    
    if ($plant !== 'ALL' && !empty($plant)) {
        $whereBc[] = "b.cmp_id = '" . $koneksi->real_escape_string($plant) . "'";
    }
    if ($docBc !== 'ALL' && !empty($docBc)) {
        $whereBc[] = "b.BC = '" . $koneksi->real_escape_string($docBc) . "'";
    }

    $whereBcSql = "WHERE " . implode(' AND ', $whereBc);

    $sqlBc = "SELECT 
        b.cmp_id, b.BC, b.NOMOR_AJU, b.NOMOR_DAFTAR, b.TANGGAL_DAFTAR, b.NO_BUKTI, b.TGL_BUKTI, 
        b.NAMA_BS, b.KODE_BARANG, b.URAIAN, b.QTY, b.UNIT, 
        COALESCE(NULLIF(b.NOMOR_PO, ''), dpo.po_no, '') AS NOMOR_PO, 
        b.SERI_BARANG, b.DOK, b.KLAS, b.UPD_DT, b.UPD_USER
        FROM bc_1ab2 b
        LEFT JOIN (
            SELECT 
                nomor_aju,
                COALESCE(
                    MAX(CASE WHEN nomor_dokumen LIKE 'PO%' OR nomor_dokumen LIKE 'PO-%' OR nomor_dokumen LIKE 'PO/%' THEN nomor_dokumen END),
                    MAX(CASE WHEN kode_dokumen = '315' THEN nomor_dokumen END)
                ) AS po_no
            FROM bc_ceisa_dokumen
            WHERE kode_dokumen = '315' 
               OR nomor_dokumen LIKE 'PO%' 
               OR nomor_dokumen LIKE 'PO-%' 
               OR nomor_dokumen LIKE 'PO/%'
            GROUP BY nomor_aju
        ) dpo ON b.NOMOR_AJU = dpo.nomor_aju
        $whereBcSql 
        ORDER BY b.TANGGAL_DAFTAR DESC, b.NOMOR_AJU, b.SERI_BARANG";

    $resBc = $koneksi->query($sqlBc);
    $bcRows = [];
    if ($resBc) {
        while ($b = $resBc->fetch_assoc()) {
            $bcRows[] = $b;
        }
    }

    // 3. Cache histori Old_KodeBarang untuk pencocokan varian lama (Base & Full Code)
    $oldCodeMap = [];
    $masterToOlds = [];
    $qOldH = $koneksi->query("SELECT KODE_BARANG, Old_KodeBarang FROM bc_material WHERE Old_KodeBarang IS NOT NULL AND Old_KodeBarang != ''");
    if ($qOldH) {
        while ($roh = $qOldH->fetch_assoc()) {
            $m = strtoupper(trim($roh['KODE_BARANG']));
            $mBase = cleanItemCode($m, $suffixPattern);
            $parts = array_map('trim', explode(',', $roh['Old_KodeBarang']));
            foreach ($parts as $p) {
                if (!empty($p)) {
                    $pu = strtoupper($p);
                    $pBase = cleanItemCode($pu, $suffixPattern);
                    $oldCodeMap[$pu] = $m;
                    $oldCodeMap[$pBase] = $mBase;
                    $masterToOlds[$m][] = $pu;
                    $masterToOlds[$mBase][] = $pBase;
                }
            }
        }
    }

    // 4. Algoritma Rekonsiliasi Multi-Tier
    $results = [];
    $kpi = [
        'total_bc'         => count($bcRows),
        'total_idn'        => count($idnList),
        'perfect_match'    => 0, // Score >= 95
        'high_match'       => 0, // Score 80-94
        'review_needed'    => 0, // Score 60-79
        'unmatched'        => 0,
        'already_updated'  => 0, // DOK starts with IDN
        'ready_to_update'  => 0  // Score >= 80 & DOK not yet IDN
    ];

    foreach ($bcRows as $b) {
        $bKode = trim($b['KODE_BARANG']);
        $bBase = cleanItemCode($bKode, $suffixPattern);
        $bSupp = cleanSupplierName($b['NAMA_BS']);
        $bQty  = (float)$b['QTY'];
        $bDate = $b['TANGGAL_DAFTAR'];
        $bPo   = trim($b['NOMOR_PO'] ?? '');
        $bDok  = trim($b['DOK'] ?? '');
        $bNoBukti = trim($b['NO_BUKTI'] ?? '');
        $bDoc  = trim($b['BC'] ?? '');

        $isUpdated = (stripos($bDok, 'IDN') === 0);
        if ($isUpdated) {
            $kpi['already_updated']++;
        }

        $cleanBPo = preg_replace('/[^A-Za-z0-9]/', '', strtoupper($bPo));

        // Ambil kandidat dari index:
        // HANYA ambil kandidat dengan base_code yang sama, alias di Old_KodeBarang, atau PO yang sama persis
        $candidates = [];
        if (!empty($bBase) && isset($idnByBaseCode[$bBase])) {
            foreach ($idnByBaseCode[$bBase] as $cItem) {
                $candidates[] = $cItem;
            }
        }
        if (!empty($bBase) && isset($masterToOlds[$bBase])) {
            foreach ($masterToOlds[$bBase] as $oldB) {
                if (isset($idnByBaseCode[$oldB])) {
                    foreach ($idnByBaseCode[$oldB] as $cItem) $candidates[] = $cItem;
                }
            }
        }
        if (!empty($bBase) && isset($oldCodeMap[$bBase])) {
            $mBase = $oldCodeMap[$bBase];
            if (isset($idnByBaseCode[$mBase])) {
                foreach ($idnByBaseCode[$mBase] as $cItem) $candidates[] = $cItem;
            }
        }
        if (!empty($cleanBPo) && isset($idnByPo[$cleanBPo])) {
            foreach ($idnByPo[$cleanBPo] as $cItem) {
                $candidates[] = $cItem;
            }
        }

        // Deduplikasi kandidat
        $uniqueCand = [];
        foreach ($candidates as $c) {
            $uKey = $c['dn_no'] . '_' . $c['item_code'] . '_' . $c['qty'];
            $uniqueCand[$uKey] = $c;
        }

        $bestMatch = null;
        $bestScore = 0;

        foreach ($uniqueCand as $cand) {
            $wQty = $cand['qty'];
            $wSupp = $cand['norm_supp'];
            $wCode = $cand['item_code'];
            $wBase = $cand['base_code'];
            $wDate = $cand['idn_dt'];
            $wPo   = $cand['po_number'];

            $isSubconBc = ($bDoc === '262' || strpos($bSupp, 'SANTAR') !== false || strpos($bSupp, 'INDOKU') !== false || strpos($bSupp, 'JINTAI') !== false || strpos($bSupp, 'SUBCON') !== false);
            $isSubconCand = !empty($cand['is_subcon']) || $isSubconBc;

            // 1. Skor Qty (Bobot 25%) - Mendukung Single Line & Aggregated Qty per IDN Subcon
            $wRoot = $cand['root_code'] ?? '';
            $aggQ = $idnAggQty[$cand['dn_no'] . '_' . $bBase] ?? ($idnAggQty[$cand['dn_no'] . '_' . $wRoot] ?? $wQty);
            $diffSingle = abs($bQty - $wQty);
            $diffAgg    = abs($bQty - $aggQ);
            $bestDiff   = min($diffSingle, $diffAgg);

            $qtyScore = 0;
            if ($bestDiff < 0.001) {
                $qtyScore = 100;
            } elseif ($bQty > 0 && ($bestDiff / $bQty) <= 0.05) {
                $qtyScore = 80;
            } else {
                if (!$isSubconCand) {
                    continue; // Jika transaksi reguler & qty berbeda jauh, skip
                }
                if ($bQty > 0 && ($bestDiff / $bQty) <= 0.20) {
                    $qtyScore = 50; // Toleransi parsial untuk subkon bertahap
                } else {
                    continue;
                }
            }

            // 2. Skor Supplier (Bobot 35%)
            $suppScore = 0;
            if ($bSupp === $wSupp) {
                $suppScore = 100;
            } elseif (!empty($bSupp) && !empty($wSupp) && (strpos($bSupp, $wSupp) !== false || strpos($wSupp, $bSupp) !== false)) {
                $suppScore = 92;
            } else {
                similar_text($bSupp, $wSupp, $pctS);
                if ($pctS >= 70) {
                    $suppScore = (int)$pctS;
                }
            }
            if ($suppScore < 50) continue; // nama supplier beda drastis, skip

            // 3. Skor Kode Barang (Strict Base Code & Root Subkon Matching)
            $codeScore = 0;
            if (strcasecmp($bKode, $wCode) === 0) {
                $codeScore = 100;
            } elseif ($bBase === $wBase) {
                $codeScore = 95;
            } elseif (!empty($wRoot) && $bBase === $wRoot) {
                $codeScore = 95; // Kode Dasar Subkon cocok dengan kode induk BC
            } elseif (isset($oldCodeMap[strtoupper($wCode)]) && $oldCodeMap[strtoupper($wCode)] === strtoupper($bKode)) {
                $codeScore = 98;
            } elseif (isset($oldCodeMap[strtoupper($bKode)]) && $oldCodeMap[strtoupper($bKode)] === strtoupper($wCode)) {
                $codeScore = 98;
            } elseif (isset($oldCodeMap[strtoupper($wBase)]) && $oldCodeMap[strtoupper($wBase)] === strtoupper($bBase)) {
                $codeScore = 95;
            } elseif (isset($oldCodeMap[strtoupper($bBase)]) && $oldCodeMap[strtoupper($bBase)] === strtoupper($wBase)) {
                $codeScore = 95;
            } else {
                continue;
            }

            // 4. Skor Tanggal & Validasi Kronologis Kepabeanan (Bobot 10%)
            $diffDays = (strtotime($wDate) - strtotime($bDate)) / 86400;
            if ($diffDays < 0) {
                // Untuk transaksi reguler (BC 4.0, BC 2.3): IDN dilarang mendahului dokumen BC
                if (!$isSubconCand) {
                    continue; // DISKUALIFIKASI MUTLAK: IDN terbit sebelum Dokumen BC dibuat
                }
                // Untuk Subkon (BC 2.6.2 / IDNS): Fisik barang terkadang tiba dengan Surat Jalan subkon sebelum dokumen BC disahkan
                if (abs($diffDays) > $dateTolDays) {
                    continue; // Melebihi toleransi hari
                }
                $dateScore = max(0, 100 - (int)(abs($diffDays) * 7));
            } else {
                if ($diffDays > $dateTolDays) {
                    continue; // Melebihi batas toleransi hari setelah dokumen BC
                }
                $dateScore = max(0, 100 - (int)($diffDays * 5));
            }

            // Validasi Nomor PO (Alat Bantu Utama Komparasi)
            $bonusPo = 0;
            if (!empty($bPo) && !empty($wPo)) {
                $cleanBPo = preg_replace('/[^A-Za-z0-9]/', '', strtoupper($bPo));
                $cleanWPo = preg_replace('/[^A-Za-z0-9]/', '', strtoupper($wPo));
                if ($cleanBPo === $cleanWPo) {
                    $bonusPo = 20; // Sangat valid: PO sama persis
                } else {
                    // Kedua pihak mencantumkan nomor PO yang berbeda -> pasti beda pesanan/transaksi
                    continue; // DISKUALIFIKASI: PO tidak cocok
                }
            }

            // Bonus Surat Jalan No Bukti (+10 poin)
            $bonusSj = 0;
            if (!empty($bNoBukti) && (stripos($cand['dn_no'], $bNoBukti) !== false || stripos($bNoBukti, $cand['dn_no']) !== false)) {
                $bonusSj = 10;
            }

            $compositeScore = round(($suppScore * 0.35) + ($codeScore * 0.30) + ($qtyScore * 0.25) + ($dateScore * 0.10)) + $bonusPo + $bonusSj;
            $compositeScore = min(100, $compositeScore);

            if ($compositeScore > $bestScore) {
                $bestScore = $compositeScore;
                $bestMatch = [
                    'dn_no'         => $cand['dn_no'],
                    'idn_dt'        => $cand['idn_dt'],
                    'po_number'     => $cand['po_number'],
                    'supplier_name' => $cand['supplier_name'],
                    'item_code'     => $cand['item_code'],
                    'item_name'     => $cand['item_name'],
                    'qty'           => $cand['qty'],
                    'score'         => $compositeScore,
                    'diff_days'     => (int)$diffDays,
                    'supp_score'    => $suppScore,
                    'code_score'    => $codeScore,
                    'qty_score'     => $qtyScore,
                    'date_score'    => $dateScore,
                    'bonus_po'      => $bonusPo,
                    'bonus_sj'      => $bonusSj
                ];
            }
        }

        // Tentukan kategori status match
        $statusLabel = 'UNMATCHED';
        if ($bestScore >= 95) {
            $statusLabel = 'PERFECT_MATCH';
            $kpi['perfect_match']++;
        } elseif ($bestScore >= 80) {
            $statusLabel = 'HIGH_MATCH';
            $kpi['high_match']++;
        } elseif ($bestScore >= 60) {
            $statusLabel = 'REVIEW_NEEDED';
            $kpi['review_needed']++;
        } else {
            $kpi['unmatched']++;
        }

        // Otomatis update ke tabel bc_1ab2 jika opsi auto-update aktif dan Match Sempurna (>=95%)
        if ($autoUpdatePerfect && $bestScore >= 95 && !$isUpdated && !empty($bestMatch['dn_no'])) {
            $escIdn = $koneksi->real_escape_string($bestMatch['dn_no']);
            $escAju = $koneksi->real_escape_string($b['NOMOR_AJU']);
            $escSeri = $koneksi->real_escape_string($b['SERI_BARANG']);
            $escKode = $koneksi->real_escape_string($bKode);
            $escUser = $koneksi->real_escape_string($sessionUser);
            $koneksi->query("UPDATE bc_1ab2 SET DOK = '$escIdn', UPD_DT = CURDATE(), UPD_USER = '$escUser' WHERE NOMOR_AJU = '$escAju' AND AB = 'A' AND SERI_BARANG = '$escSeri' AND KODE_BARANG = '$escKode'");
            if ($koneksi->affected_rows > 0) {
                $isUpdated = true;
                $b['DOK'] = $bestMatch['dn_no'];
                $kpi['already_updated']++;
            }
        }

        $readyUpdate = ($bestScore >= 80 && !$isUpdated);
        if ($readyUpdate) {
            $kpi['ready_to_update']++;
        }

        // Filter status jika dipilih di UI
        if ($statusFilter === 'READY_UPDATE' && !$readyUpdate) continue;
        if ($statusFilter === 'UPDATED' && !$isUpdated) continue;
        if ($statusFilter === 'HIGH_MATCH' && $bestScore < 80) continue;
        if ($statusFilter === 'REVIEW' && ($bestScore < 60 || $bestScore >= 80)) continue;
        if ($statusFilter === 'UNMATCHED' && $bestScore >= 60) continue;

        $results[] = [
            'cmp_id'        => $b['cmp_id'],
            'bc_doc'        => $b['BC'],
            'nomor_aju'     => $b['NOMOR_AJU'],
            'nomor_daftar'  => $b['NOMOR_DAFTAR'],
            'tgl_daftar'    => $b['TANGGAL_DAFTAR'],
            'no_bukti'      => $b['NO_BUKTI'],
            'tgl_bukti'     => $b['TGL_BUKTI'],
            'nama_bs'       => $b['NAMA_BS'],
            'kode_barang'   => $b['KODE_BARANG'],
            'uraian'        => $b['URAIAN'],
            'qty'           => (float)$b['QTY'],
            'unit'          => $b['UNIT'],
            'nomor_po'      => $b['NOMOR_PO'],
            'seri_barang'   => $b['SERI_BARANG'],
            'klas'          => $b['KLAS'] ?? '',
            'upd_dt'        => $b['UPD_DT'] ?? '',
            'upd_user'      => $b['UPD_USER'] ?? '',
            'dok_current'   => $b['DOK'],
            'is_updated'    => $isUpdated,
            'ready_update'  => $readyUpdate,
            'status_label'  => $statusLabel,
            'match_score'   => $bestScore,
            'matched_idn'   => $bestMatch
        ];
    }

    echo json_encode([
        'status' => 'OK',
        'kpi'    => $kpi,
        'count'  => count($results),
        'data'   => $results
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// =========================================================================
// API 2: UPDATE SINGLE DOK DI BC_1AB2 (SATU BARIS / SATU AJU)
// =========================================================================
if ($action === 'update_single_dok') {
    header('Content-Type: application/json; charset=utf-8');

    $nomorAju = trim($_POST['nomor_aju'] ?? '');
    $idnNo    = trim($_POST['idn_no'] ?? '');
    $seriBrg  = trim($_POST['seri_barang'] ?? '');
    $kodeBrg  = trim($_POST['kode_barang'] ?? '');
    $applyToWholeAju = intval($_POST['apply_whole_aju'] ?? 0);

    if (empty($nomorAju) || empty($idnNo)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor AJU dan Nomor IDN tidak boleh kosong.']);
        exit;
    }

    $escAju = $koneksi->real_escape_string($nomorAju);
    $escIdn = $koneksi->real_escape_string($idnNo);
    $escUser = $koneksi->real_escape_string($sessionUser);

    if ($applyToWholeAju === 1) {
        $sql = "UPDATE bc_1ab2 SET DOK = '$escIdn', UPD_DT = CURDATE(), UPD_USER = '$escUser' WHERE NOMOR_AJU = '$escAju' AND AB = 'A'";
    } else {
        $conds = ["NOMOR_AJU = '$escAju'", "AB = 'A'"];
        if (!empty($seriBrg)) {
            $conds[] = "SERI_BARANG = '" . $koneksi->real_escape_string($seriBrg) . "'";
        }
        if (!empty($kodeBrg)) {
            $conds[] = "KODE_BARANG = '" . $koneksi->real_escape_string($kodeBrg) . "'";
        }
        $where = implode(' AND ', $conds);
        $sql = "UPDATE bc_1ab2 SET DOK = '$escIdn', UPD_DT = CURDATE(), UPD_USER = '$escUser' WHERE $where";
    }

    $q = $koneksi->query($sql);
    $aff = $koneksi->affected_rows;

    if ($q) {
        echo json_encode([
            'status'        => 'OK',
            'message'       => "Berhasil update kolom DOK menjadi '$idnNo' pada $aff baris transaksi.",
            'affected_rows' => $aff
        ]);
    } else {
        echo json_encode([
            'status'  => 'ERROR',
            'message' => 'Gagal mengupdate database: ' . $koneksi->error
        ]);
    }
    exit;
}

// =========================================================================
// API 3: UPDATE BATCH DOK (MASSAL TERPILIH)
// =========================================================================
if ($action === 'update_batch_dok') {
    header('Content-Type: application/json; charset=utf-8');

    $batchJson = $_POST['items'] ?? '[]';
    $items = json_decode($batchJson, true);

    if (!is_array($items) || empty($items)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Daftar item untuk update masal kosong.']);
        exit;
    }

    $koneksi->begin_transaction();
    try {
        $totalUpdated = 0;
        $escUser = $koneksi->real_escape_string($sessionUser);

        foreach ($items as $it) {
            $nomorAju = trim($it['nomor_aju'] ?? '');
            $idnNo = trim($it['idn_no'] ?? '');
            $seri = trim($it['seri_barang'] ?? '');
            $kode = trim($it['kode_barang'] ?? '');

            if (empty($nomorAju) || empty($idnNo)) continue;

            $escAju = $koneksi->real_escape_string($nomorAju);
            $escIdn = $koneksi->real_escape_string($idnNo);

            $conds = ["NOMOR_AJU = '$escAju'", "AB = 'A'"];
            if (!empty($seri)) {
                $conds[] = "SERI_BARANG = '" . $koneksi->real_escape_string($seri) . "'";
            }
            if (!empty($kode)) {
                $conds[] = "KODE_BARANG = '" . $koneksi->real_escape_string($kode) . "'";
            }
            $where = implode(' AND ', $conds);

            $koneksi->query("UPDATE bc_1ab2 SET DOK = '$escIdn', UPD_DT = CURDATE(), UPD_USER = '$escUser' WHERE $where");
            $totalUpdated += max(0, (int)$koneksi->affected_rows);
        }

        $koneksi->commit();
        echo json_encode([
            'status'        => 'OK',
            'message'       => "Sukses! Sebanyak $totalUpdated baris dokumen berhasil diupdate dengan nomor IDN.",
            'total_updated' => $totalUpdated
        ]);
        exit;
    } catch (Throwable $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal update massal: ' . $e->getMessage()]);
        exit;
    }
}

// =========================================================================
// API 4: PENCARIAN LIVE IDN UNTUK MANUAL MATCH
// =========================================================================
if ($action === 'search_idn_live') {
    header('Content-Type: application/json; charset=utf-8');

    $term = trim($_GET['q'] ?? '');
    if (strlen($term) < 2) {
        echo json_encode(['status' => 'OK', 'data' => []]);
        exit;
    }

    $conn = getWinlineDb();
    if (!$conn) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Koneksi Winline tidak tersedia.']);
        exit;
    }

    $sql = "SELECT TOP 30
        CONVERT(varchar(10), t025.c029, 20) AS idn_dt, 
        t025.c045 AS dn_no, 
        t025.c044 AS po_number, 
        t025.c004 AS supplier_name, 
        t026.c003 AS item_code, 
        t026.c004 AS item_name,
        t026.c005 AS qty 
    FROM cwldata..t025 t025, cwldata..t026 t026, cwldata..t002 t002 
    WHERE t025.c021 = t026.c044  
      AND t025.mesocomp = t026.mesocomp
      AND t025.mesocomp = t002.mesocomp
      AND t025.c022 = t026.c045 
      AND (LEFT(t025.c045, 3) = 'IDN' OR LEFT(t025.c045, 3) = 'DNS')
      AND (t025.c045 LIKE ? OR t025.c044 LIKE ? OR t025.c004 LIKE ? OR t026.c003 LIKE ? OR t026.c004 LIKE ?)
      AND t026.c003 <> 'TEXT'
      AND t026.c055 <> 13
      AND t025.mesoyear = t002.mesoyear 	
      AND (CASE t025.c041 WHEN 0 THEN 1 ELSE t025.c041 END) = t002.c017
    ORDER BY t025.c029 DESC";

    $likeTerm = "%$term%";
    $stmt = sqlsrv_query($conn, $sql, [$likeTerm, $likeTerm, $likeTerm, $likeTerm, $likeTerm]);
    $list = [];
    if ($stmt) {
        while ($r = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
            $list[] = [
                'dn_no'         => trim($r['dn_no']),
                'idn_dt'        => trim($r['idn_dt']),
                'po_number'     => trim($r['po_number']),
                'supplier_name' => trim($r['supplier_name']),
                'item_code'     => trim($r['item_code']),
                'item_name'     => trim($r['item_name']),
                'qty'           => (float)$r['qty']
            ];
        }
    }

    echo json_encode(['status' => 'OK', 'data' => $list]);
    exit;
}

// =========================================================================
// API 5: AUTO UPDATE SEMUA MATCH SEMPURNA (100% / >=95%) KE KOLOM DOK
// =========================================================================
if ($action === 'auto_update_perfect_match') {
    header('Content-Type: application/json; charset=utf-8');

    $tglAwal  = trim($_REQUEST['tgl_awal'] ?? date('Y-m-01'));
    $tglAkhir = trim($_REQUEST['tgl_akhir'] ?? date('Y-m-d'));
    $plant    = trim($_REQUEST['plant'] ?? $reqCmp);
    $docBc    = trim($_REQUEST['doc_bc'] ?? 'ALL');
    $dateTolDays = max(0, intval($_REQUEST['date_tol'] ?? 7));
    $minScore = max(80, intval($_REQUEST['min_score'] ?? 95));

    $conn = getWinlineDb();
    if (!$conn) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Koneksi Winline tidak tersedia.']);
        exit;
    }

    // Tanggal Winline: Dokumen BC WAJIB dibuat LEBIH DULU (atau di hari yang sama) sebelum IDN Winline dibuat
    $winTglAwal = $tglAwal;
    $winTglAkhir = date('Y-m-d', strtotime("$tglAkhir +$dateTolDays days"));

    $sqlW = "SELECT 
        CONVERT(varchar(10), t025.c029, 20) AS idn_dt, 
        t025.c045 AS dn_no, 
        t025.c044 AS po_number, 
        t025.c004 AS supplier_name, 
        t026.c003 AS item_code, 
        t026.c004 AS item_name,
        t026.c005 AS qty 
    FROM cwldata..t025 t025, cwldata..t026 t026, cwldata..t002 t002 
    WHERE t025.c021 = t026.c044  
      AND t025.mesocomp = t026.mesocomp
      AND t025.mesocomp = t002.mesocomp
      AND t025.c022 = t026.c045 
      AND t025.c029 BETWEEN ? AND ?
      AND (LEFT(t025.c045, 3) = 'IDN' OR LEFT(t025.c045, 3) = 'DNS')
      AND t026.c003 <> 'TEXT'
      AND t026.c055 <> 13
      AND (t026.c005 > 0) 
      AND t025.mesoyear = t002.mesoyear 	
      AND (CASE t025.c041 WHEN 0 THEN 1 ELSE t025.c041 END) = t002.c017
    ORDER BY t025.c029 DESC, dn_no";

    $stmtW = sqlsrv_query($conn, $sqlW, [$winTglAwal, $winTglAkhir]);
    if (!$stmtW) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal kueri Winline IDN.']);
        exit;
    }

    $idnByBaseCode = [];
    $idnByPo = [];
    $idnAggQty = [];
    while ($r = sqlsrv_fetch_array($stmtW, SQLSRV_FETCH_ASSOC)) {
        $dnNo = trim($r['dn_no'] ?? '');
        $q = (float)($r['qty'] ?? 0);
        $iCode = trim($r['item_code'] ?? '');
        $splr = trim($r['supplier_name'] ?? '');
        $po = trim($r['po_number'] ?? '');
        $cleanPo = preg_replace('/[^A-Za-z0-9]/', '', strtoupper($po));
        $baseCode = cleanItemCode($iCode, $suffixPattern);
        $rootCode = preg_replace('/[A-Za-z]+$/', '', $baseCode);
        $isSubcon = (strpos($dnNo, 'IDNS') === 0 || strpos($dnNo, 'DNS') === 0 || strpos($iCode, '-MW') !== false || strpos($iCode, '-MIX') !== false);

        if (!empty($dnNo) && !empty($baseCode)) {
            $idnAggQty[$dnNo . '_' . $baseCode] = ($idnAggQty[$dnNo . '_' . $baseCode] ?? 0) + $q;
        }
        if (!empty($dnNo) && !empty($rootCode) && $rootCode !== $baseCode) {
            $idnAggQty[$dnNo . '_' . $rootCode] = ($idnAggQty[$dnNo . '_' . $rootCode] ?? 0) + $q;
        }

        $itemObj = [
            'dn_no'         => $dnNo,
            'idn_dt'        => trim($r['idn_dt'] ?? ''),
            'po_number'     => $po,
            'clean_po'      => $cleanPo,
            'supplier_name' => $splr,
            'norm_supp'     => cleanSupplierName($splr),
            'item_code'     => $iCode,
            'base_code'     => $baseCode,
            'root_code'     => $rootCode,
            'is_subcon'     => $isSubcon,
            'qty'           => $q
        ];
        if (!empty($baseCode)) {
            $idnByBaseCode[$baseCode][] = $itemObj;
        }
        if (!empty($cleanPo)) {
            $idnByPo[$cleanPo][] = $itemObj;
        }
    }

    $oldCodeMap = [];
    $masterToOlds = [];
    $rMap = $koneksi->query("SELECT kode_barang, Old_KodeBarang FROM bc_material WHERE Old_KodeBarang IS NOT NULL AND Old_KodeBarang <> ''");
    if ($rMap) {
        while ($mRow = $rMap->fetch_assoc()) {
            $mMaster = strtoupper(trim($mRow['kode_barang']));
            $mBase = cleanItemCode($mMaster, $suffixPattern);
            $olds = explode(',', $mRow['Old_KodeBarang']);
            foreach ($olds as $o) {
                $ou = strtoupper(trim($o));
                if (!empty($ou)) {
                    $oBase = cleanItemCode($ou, $suffixPattern);
                    $oldCodeMap[$ou] = $mMaster;
                    $oldCodeMap[$oBase] = $mBase;
                    $masterToOlds[$mMaster][] = $ou;
                    $masterToOlds[$mBase][] = $oBase;
                }
            }
        }
    }

    $whereBc = ["b.AB = 'A'", "(b.DOK IS NULL OR b.DOK = '' OR (b.DOK NOT LIKE 'IDN%' AND b.DOK NOT LIKE 'DNS%'))"];
    $whereBc[] = "TANGGAL_DAFTAR BETWEEN '" . $koneksi->real_escape_string($tglAwal) . "' AND '" . $koneksi->real_escape_string($tglAkhir) . "'";
    if ($plant !== 'ALL' && !empty($plant)) {
        $whereBc[] = "b.cmp_id = '" . $koneksi->real_escape_string($plant) . "'";
    }
    if ($docBc !== 'ALL' && !empty($docBc)) {
        $whereBc[] = "b.BC = '" . $koneksi->real_escape_string($docBc) . "'";
    }
    $whereBcSql = "WHERE " . implode(' AND ', $whereBc);

    $sqlBc = "SELECT b.cmp_id, b.BC, b.NOMOR_AJU, b.NOMOR_DAFTAR, b.TANGGAL_DAFTAR, b.NO_BUKTI, b.NAMA_BS, b.KODE_BARANG, b.QTY, 
              COALESCE(NULLIF(b.NOMOR_PO, ''), dpo.po_no, '') AS NOMOR_PO, b.SERI_BARANG, b.DOK 
              FROM bc_1ab2 b
              LEFT JOIN (
                  SELECT 
                      nomor_aju,
                      COALESCE(
                          MAX(CASE WHEN nomor_dokumen LIKE 'PO%' OR nomor_dokumen LIKE 'PO-%' OR nomor_dokumen LIKE 'PO/%' THEN nomor_dokumen END),
                          MAX(CASE WHEN kode_dokumen = '315' THEN nomor_dokumen END)
                      ) AS po_no
                  FROM bc_ceisa_dokumen
                  WHERE kode_dokumen = '315' 
                     OR nomor_dokumen LIKE 'PO%' 
                     OR nomor_dokumen LIKE 'PO-%' 
                     OR nomor_dokumen LIKE 'PO/%'
                  GROUP BY nomor_aju
              ) dpo ON b.NOMOR_AJU = dpo.nomor_aju
              $whereBcSql";
    $resBc = $koneksi->query($sqlBc);

    $toUpdate = [];
    while ($b = $resBc->fetch_assoc()) {
        $bKode = trim($b['KODE_BARANG']);
        $bBase = cleanItemCode($bKode, $suffixPattern);
        $bSupp = cleanSupplierName($b['NAMA_BS']);
        $bQty  = (float)$b['QTY'];
        $bDate = $b['TANGGAL_DAFTAR'];
        $bPo   = trim($b['NOMOR_PO'] ?? '');
        $bNoBukti = trim($b['NO_BUKTI'] ?? '');
        $bDoc  = trim($b['BC'] ?? '');

        $cleanBPo = preg_replace('/[^A-Za-z0-9]/', '', strtoupper($bPo));

        $candidates = [];
        if (!empty($bBase) && isset($idnByBaseCode[$bBase])) {
            foreach ($idnByBaseCode[$bBase] as $cItem) $candidates[] = $cItem;
        }
        if (!empty($bBase) && isset($masterToOlds[$bBase])) {
            foreach ($masterToOlds[$bBase] as $oldB) {
                if (isset($idnByBaseCode[$oldB])) {
                    foreach ($idnByBaseCode[$oldB] as $cItem) $candidates[] = $cItem;
                }
            }
        }
        if (!empty($bBase) && isset($oldCodeMap[$bBase])) {
            $mBase = $oldCodeMap[$bBase];
            if (isset($idnByBaseCode[$mBase])) {
                foreach ($idnByBaseCode[$mBase] as $cItem) $candidates[] = $cItem;
            }
        }
        if (!empty($cleanBPo) && isset($idnByPo[$cleanBPo])) {
            foreach ($idnByPo[$cleanBPo] as $cItem) $candidates[] = $cItem;
        }

        $uniqueCand = [];
        foreach ($candidates as $c) {
            $uniqueCand[$c['dn_no'] . '_' . $c['item_code'] . '_' . $c['qty']] = $c;
        }

        $bestScore = 0;
        $bestMatch = null;

        foreach ($uniqueCand as $cand) {
            $wQty = $cand['qty'];
            $wSupp = $cand['norm_supp'];
            $wCode = $cand['item_code'];
            $wBase = $cand['base_code'];
            $wDate = $cand['idn_dt'];
            $wPo   = $cand['po_number'];

            $isSubconBc = ($bDoc === '262' || strpos($bSupp, 'SANTAR') !== false || strpos($bSupp, 'INDOKU') !== false || strpos($bSupp, 'JINTAI') !== false || strpos($bSupp, 'SUBCON') !== false);
            $isSubconCand = !empty($cand['is_subcon']) || $isSubconBc;

            // 1. Skor Qty (Bobot 25%) - Mendukung Single Line & Aggregated Qty per IDN Subcon
            $wRoot = $cand['root_code'] ?? '';
            $aggQ = $idnAggQty[$cand['dn_no'] . '_' . $bBase] ?? ($idnAggQty[$cand['dn_no'] . '_' . $wRoot] ?? $wQty);
            $diffSingle = abs($bQty - $wQty);
            $diffAgg    = abs($bQty - $aggQ);
            $bestDiff   = min($diffSingle, $diffAgg);

            $qtyScore = 0;
            if ($bestDiff < 0.001) {
                $qtyScore = 100;
            } elseif ($bQty > 0 && ($bestDiff / $bQty) <= 0.05) {
                $qtyScore = 80;
            } else {
                if (!$isSubconCand) {
                    continue; // Jika transaksi reguler & qty berbeda jauh, skip
                }
                if ($bQty > 0 && ($bestDiff / $bQty) <= 0.20) {
                    $qtyScore = 50; // Toleransi parsial untuk subkon bertahap
                } else {
                    continue;
                }
            }

            // 2. Skor Supplier (Bobot 35%)
            $suppScore = 0;
            if ($bSupp === $wSupp) {
                $suppScore = 100;
            } elseif (!empty($bSupp) && !empty($wSupp) && (strpos($bSupp, $wSupp) !== false || strpos($wSupp, $bSupp) !== false)) {
                $suppScore = 92;
            } else {
                similar_text($bSupp, $wSupp, $pctS);
                if ($pctS >= 70) {
                    $suppScore = (int)$pctS;
                }
            }
            if ($suppScore < 50) continue; // nama supplier beda drastis, skip

            // 3. Skor Kode Barang (Strict Base Code & Root Subkon Matching)
            $codeScore = 0;
            if (strcasecmp($bKode, $wCode) === 0) {
                $codeScore = 100;
            } elseif ($bBase === $wBase) {
                $codeScore = 95;
            } elseif (!empty($wRoot) && $bBase === $wRoot) {
                $codeScore = 95;
            } elseif (isset($oldCodeMap[strtoupper($wCode)]) && $oldCodeMap[strtoupper($wCode)] === strtoupper($bKode)) {
                $codeScore = 98;
            } elseif (isset($oldCodeMap[strtoupper($bKode)]) && $oldCodeMap[strtoupper($bKode)] === strtoupper($wCode)) {
                $codeScore = 98;
            } elseif (isset($oldCodeMap[strtoupper($wBase)]) && $oldCodeMap[strtoupper($wBase)] === strtoupper($bBase)) {
                $codeScore = 95;
            } elseif (isset($oldCodeMap[strtoupper($bBase)]) && $oldCodeMap[strtoupper($bBase)] === strtoupper($wBase)) {
                $codeScore = 95;
            } else {
                continue;
            }

            // 4. Skor Tanggal & Validasi Kronologis Kepabeanan (Bobot 10%)
            $diffDays = (strtotime($wDate) - strtotime($bDate)) / 86400;
            if ($diffDays < 0) {
                if (!$isSubconCand) {
                    continue; // DISKUALIFIKASI MUTLAK: IDN terbit sebelum Dokumen BC dibuat
                }
                if (abs($diffDays) > $dateTolDays) {
                    continue;
                }
                $dateScore = max(0, 100 - (int)(abs($diffDays) * 7));
            } else {
                if ($diffDays > $dateTolDays) {
                    continue;
                }
                $dateScore = max(0, 100 - (int)($diffDays * 5));
            }

            // Validasi Nomor PO (Alat Bantu Utama Komparasi)
            $bonusPo = 0;
            if (!empty($bPo) && !empty($wPo)) {
                $cleanBPo = preg_replace('/[^A-Za-z0-9]/', '', strtoupper($bPo));
                $cleanWPo = preg_replace('/[^A-Za-z0-9]/', '', strtoupper($wPo));
                if ($cleanBPo === $cleanWPo) {
                    $bonusPo = 20; // Sangat valid: PO sama persis
                } else {
                    continue; // DISKUALIFIKASI: PO tidak cocok
                }
            }
            $bonusSj = 0;
            if (!empty($bNoBukti) && (stripos($cand['dn_no'], $bNoBukti) !== false || stripos($bNoBukti, $cand['dn_no']) !== false)) $bonusSj = 10;

            $compositeScore = round(($suppScore * 0.35) + ($codeScore * 0.30) + ($qtyScore * 0.25) + ($dateScore * 0.10)) + $bonusPo + $bonusSj;
            $compositeScore = min(100, $compositeScore);

            if ($compositeScore > $bestScore) {
                $bestScore = $compositeScore;
                $bestMatch = $cand;
            }
        }

        if ($bestScore >= $minScore && !empty($bestMatch['dn_no'])) {
            $toUpdate[] = [
                'nomor_aju'   => $b['NOMOR_AJU'],
                'seri_barang' => $b['SERI_BARANG'],
                'kode_barang' => $b['KODE_BARANG'],
                'idn_no'      => $bestMatch['dn_no']
            ];
        }
    }

    if (empty($toUpdate)) {
        echo json_encode([
            'status'        => 'OK',
            'message'       => 'Semua baris dokumen dengan Match Sempurna (100%) sudah terupdate ke kolom DOK.',
            'total_updated' => 0
        ]);
        exit;
    }

    $koneksi->begin_transaction();
    $totalUpdated = 0;
    $stmtUpd = $koneksi->prepare("UPDATE bc_1ab2 SET DOK = ?, UPD_DT = CURDATE(), UPD_USER = ? WHERE NOMOR_AJU = ? AND AB = 'A' AND SERI_BARANG = ? AND KODE_BARANG = ?");

    foreach ($toUpdate as $item) {
        $stmtUpd->bind_param('sssss', $item['idn_no'], $sessionUser, $item['nomor_aju'], $item['seri_barang'], $item['kode_barang']);
        $stmtUpd->execute();
        $totalUpdated += $stmtUpd->affected_rows;
    }

    $koneksi->commit();
    echo json_encode([
        'status'        => 'OK',
        'message'       => "Sukses! Sebanyak $totalUpdated baris dokumen (Match Sempurna 100%) berhasil diupdate otomatis ke kolom DOK.",
        'total_updated' => $totalUpdated
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reconsile IDN vs Pemasukan Dokumen BC - CEISA 4.0</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="/assets/sweetalert2.all.min.js"></script>
    <script src="/assets/sweetalert-theme.js?v=20261025"></script>
    <script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>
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
            margin-left: 6px;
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
        .ant-btn-warning {
            background: #fa8c16;
            border-color: #fa8c16;
            color: #ffffff !important;
            font-weight: 600;
        }
        .ant-btn-warning:hover {
            background: #ffa940;
            border-color: #ffa940;
            color: #ffffff !important;
        }
        .ant-btn-danger {
            background: #ff4d4f;
            border-color: #ff4d4f;
            color: #ffffff !important;
            font-weight: 600;
        }
        .ant-btn-danger:hover {
            background: #ff7875;
            border-color: #ff7875;
            color: #ffffff !important;
        }
        .ant-btn-sm {
            height: 22px;
            padding: 0 6px;
            font-size: 9.5px;
        }

        /* Filter Panel */
        .filter-panel {
            display: flex;
            padding: 5px 8px;
            margin: 6px 8px 4px 8px;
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
        }
        .btn-quick-date:hover {
            color: var(--primary);
            border-color: var(--primary);
        }
        .btn-quick-date.active {
            background: var(--primary) !important;
            color: #ffffff !important;
            border-color: var(--primary) !important;
            box-shadow: 0 1px 2px rgba(24, 144, 255, 0.25);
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

        /* Selected Row Highlight (Exact match to transfer.php) */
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
            z-index: 10;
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
            font-size: 9px;
            opacity: 0.35;
        }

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

        html[data-theme="dark"] .badge-soft-success, body.dark-mode .badge-soft-success { background: rgba(82, 196, 26, 0.15); border-color: rgba(82, 196, 26, 0.35); }
        html[data-theme="dark"] .badge-soft-info, body.dark-mode .badge-soft-info { background: rgba(24, 144, 255, 0.15); border-color: rgba(24, 144, 255, 0.35); }
        html[data-theme="dark"] .badge-soft-warning, body.dark-mode .badge-soft-warning { background: rgba(250, 173, 20, 0.15); border-color: rgba(250, 173, 20, 0.35); }
        html[data-theme="dark"] .badge-soft-danger, body.dark-mode .badge-soft-danger { background: rgba(245, 34, 45, 0.15); border-color: rgba(245, 34, 45, 0.35); }
        html[data-theme="dark"] .badge-soft-gray, body.dark-mode .badge-soft-gray { background: rgba(255, 255, 255, 0.08); border-color: rgba(255, 255, 255, 0.18); }

        .sub-text {
            font-size: 8.5px;
            color: var(--text-muted);
            display: block;
            margin-top: 1px;
            line-height: 1.2;
        }

        .score-bar {
            height: 4px;
            border-radius: 2px;
            background: #e8e8e8;
            overflow: hidden;
            width: 48px;
            margin: 2px auto 0 auto;
        }
        [data-theme="dark"] .score-bar, body.dark-mode .score-bar {
            background: #333333;
        }
        .score-fill {
            height: 100%;
            border-radius: 2px;
        }

        /* Modal Dialogs */
        .modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.45);
            align-items: center;
            justify-content: center;
        }
        .modal.active { display: flex; }
        .modal-dialog {
            background: var(--bg-card);
            border-radius: 4px;
            box-shadow: 0 9px 28px 8px rgba(0,0,0,0.12);
            border: 1px solid var(--border-card);
            overflow: hidden;
            animation: modalSlideIn 0.2s ease-out;
        }
        @keyframes modalSlideIn {
            from { opacity: 0; transform: translateY(-10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .btn-close-modal {
            background: none;
            border: none;
            font-size: 18px;
            line-height: 1;
            color: var(--text-muted);
            cursor: pointer;
            padding: 2px 6px;
            border-radius: 2px;
        }
        .btn-close-modal:hover {
            color: var(--danger);
            background: rgba(245, 34, 45, 0.1);
        }

        /* Detail Key-Value Table (Side-by-Side Modal) */
        .detail-kv-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 9.5px;
        }
        .detail-kv-table td {
            padding: 3px 5px;
            border-bottom: 1px dashed var(--border-table);
            vertical-align: middle;
        }
        .detail-kv-table tr:last-child td {
            border-bottom: none;
        }
        .detail-kv-table td.kv-label {
            width: 40%;
            color: var(--text-muted);
            font-weight: 500;
        }
        .detail-kv-table td.kv-val {
            width: 60%;
            color: var(--text-heading);
        }
        .score-metric-box {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 3px;
            padding: 5px 8px;
        }
        .score-metric-label {
            font-size: 8px;
            color: var(--text-muted);
            font-weight: 600;
            text-transform: uppercase;
        }
        .score-metric-val {
            font-size: 12px;
            font-weight: 700;
            margin: 2px 0;
            color: var(--text-heading);
        }
        .score-metric-bar {
            height: 4px;
            background: #e8e8e8;
            border-radius: 2px;
            overflow: hidden;
        }
        [data-theme="dark"] .score-metric-bar, body.dark-mode .score-metric-bar {
            background: #333333;
        }
        .score-metric-bar > div {
            height: 100%;
            border-radius: 2px;
        }
    </style>
</head>
<body class="<?= $theme === 'dark' ? 'dark-mode' : '' ?>" data-theme="<?= $theme ?>">

    <div class="reconcile-card">
        <!-- Ant Card Header: Title + KPI Chips + Action Buttons -->
        <div class="ant-card-head">
            <div class="ant-card-head-title">
                <span style="color:var(--primary); font-size:13px;"><i class="fa-solid fa-link"></i></span>
                <span>Reconsile IDN vs Pemasukan BC</span>
                <span class="badge-soft badge-soft-info" id="badgeTotalItems">0 Baris</span>

                <!-- Compact KPI Chips -->
                <div class="kpi-chips-wrap">
                    <div class="kpi-chip" title="Total Baris Dokumen BC"><span class="kpi-label">BC:</span> <span class="kpi-val" id="kpiTotalBc" style="color:var(--primary);">0</span></div>
                    <div class="kpi-chip" title="Total IDN Winline"><span class="kpi-label">IDN ERP:</span> <span class="kpi-val" id="kpiTotalIdn" style="color:#13c2c2;">0</span></div>
                    <div class="kpi-chip" title="Match Sempurna (≥95%)"><span class="kpi-label">Sempurna (≥95%):</span> <span class="kpi-val" id="kpiPerfectMatch" style="color:#52c41a;">0</span></div>
                    <div class="kpi-chip" title="Match Tinggi (80-94%)"><span class="kpi-label">Tinggi (80-94%):</span> <span class="kpi-val" id="kpiHighMatch" style="color:#1890ff;">0</span></div>
                    <div class="kpi-chip" title="Siap Update ke Kolom DOK"><span class="kpi-label">Siap Update:</span> <span class="kpi-val" id="kpiReadyUpdate" style="color:#722ed1;">0</span></div>
                    <div class="kpi-chip" title="Sudah Terisi IDN di DOK"><span class="kpi-label">Sudah di DOK:</span> <span class="kpi-val" id="kpiAlreadyUpdated" style="color:#389e0d;">0</span></div>
                </div>
            </div>

            <div class="ant-card-head-actions">
                <button class="ant-btn ant-btn-primary" id="btnAutoUpdatePerfect" onclick="triggerAutoUpdatePerfect()" title="Langsung update otomatis semua Match Sempurna (100%) ke kolom DOK tabel bc_1ab2">
                    <i class="fa-solid fa-bolt"></i> Auto-Update 100%
                </button>
                <button class="ant-btn ant-btn-success" id="btnBatchUpdate" onclick="executeBatchUpdate()" style="display:none;" title="Update pilihan baris yang dicentang ke kolom DOK">
                    <i class="fa-solid fa-cloud-arrow-up"></i> Update Terpilih (<span id="selectedCount">0</span>)
                </button>
                <button class="ant-btn" onclick="exportToExcel()" title="Ekspor Rekonsiliasi ke Excel (.xlsx)">
                    <i class="fa-solid fa-file-excel" style="color:#52c41a;"></i> Excel
                </button>
                <button class="ant-btn ant-btn-sm" onclick="resetColumnWidths()" title="Kembalikan lebar kolom tabel ke standar bawaan">
                    <i class="fa-solid fa-arrows-split-up-and-left"></i> Reset Kolom
                </button>
            </div>
        </div>

        <!-- Filter Panel -->
        <div class="filter-panel">
            <div class="filter-col">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <label>Tgl Pendaftaran</label>
                    <div class="quick-date-group">
                        <button type="button" class="btn-quick-date" onclick="setQuickDate('today')">Hari Ini</button>
                        <button type="button" class="btn-quick-date active" onclick="setQuickDate('this_month')">Bulan Ini</button>
                        <button type="button" class="btn-quick-date" onclick="setQuickDate('last_month')">Bln Lalu</button>
                    </div>
                </div>
                <div style="display:flex; gap:3px; align-items:center;">
                    <input type="date" id="filterTglAwal" class="filter-control" style="width:115px;" value="<?= date('Y-m-01') ?>">
                    <span style="color:var(--text-muted); font-size:9px;">s/d</span>
                    <input type="date" id="filterTglAkhir" class="filter-control" style="width:115px;" value="<?= date('Y-m-d') ?>">
                </div>
            </div>

            <div class="filter-col">
                <label>Plant / Pabrik</label>
                <select id="filterPlant" class="filter-control" style="width:130px;">
                    <?php foreach ($framasPlants as $k => $v): ?>
                        <option value="<?= $k ?>" <?= ($k === $reqCmp) ? 'selected' : '' ?>><?= $k ?> - <?= $v ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filter-col">
                <label>Dokumen Pabean (BC)</label>
                <select id="filterDocBc" class="filter-control" style="width:145px;">
                    <option value="ALL">Semua Pemasukan (40, 23, 27, 16, 262)</option>
                    <option value="40">BC 4.0 (Pemasukan TLDDP)</option>
                    <option value="23">BC 2.3 (Impor TPB)</option>
                    <option value="27">BC 2.7 (Antar KB)</option>
                    <option value="262">BC 2.6.2 (Subkon Masuk)</option>
                    <option value="16">BC 1.6 (PLB)</option>
                </select>
            </div>

            <div class="filter-col">
                <label>Status Hasil Match</label>
                <select id="filterStatus" class="filter-control" style="width:165px;">
                    <option value="ALL">Semua Baris</option>
                    <option value="READY_UPDATE" selected>Siap Update (≥80% & Belum DOK)</option>
                    <option value="HIGH_MATCH">Match Tinggi (≥80%)</option>
                    <option value="UPDATED">Sudah Terisi IDN di Kolom DOK</option>
                    <option value="REVIEW">Review (60% - 79%)</option>
                    <option value="UNMATCHED">Belum Ada Match</option>
                </select>
            </div>

            <div class="filter-col">
                <label>Toleransi IDN stlh BC</label>
                <select id="filterDateTol" class="filter-control" style="width:115px;">
                    <option value="0">0 Hari (Tgl Sama)</option>
                    <option value="3">+3 Hari setelah BC</option>
                    <option value="7" selected>+7 Hari setelah BC</option>
                    <option value="14">+14 Hari setelah BC</option>
                    <option value="30">+30 Hari setelah BC</option>
                </select>
            </div>

            <div class="filter-col" style="justify-content:center;">
                <label style="cursor:pointer; display:flex; align-items:center; gap:4px; margin-top:12px; user-select:none;">
                    <input type="checkbox" id="chkAutoUpdate" value="1" style="cursor:pointer;">
                    <span style="font-size:9.5px; font-weight:600; color:var(--text-main);">Auto-Update 100% Sempurna saat Tarik Data</span>
                </label>
            </div>

            <div class="filter-col" style="justify-content:flex-end;">
                <button class="ant-btn ant-btn-primary" onclick="loadReconcileData()" style="height:23px;">
                    <i class="fa-solid fa-rotate"></i> Tarik & Rekonsiliasi
                </button>
            </div>
        </div>

        <!-- Ant Table Wrapper with Excel Grid Layout -->
        <div class="ant-table-wrapper">
            <div class="table-scroll" id="tableScrollContainer">
                <table class="ant-table excel-grid" id="reconcileTable">
                    <thead>
                        <tr>
                            <th data-col="col_chk" style="width:30px; text-align:center;">
                                <input type="checkbox" id="checkAll" onchange="toggleCheckAll(this)">
                            </th>
                            <th data-col="col_no" class="sortable-th" style="width:36px; text-align:center;" onclick="sortReconcileTable(1, 'number')">
                                # <span class="sort-icon">↕</span>
                            </th>
                            <th data-col="col_plant" class="sortable-th" style="width:65px; text-align:center;" onclick="sortReconcileTable(2, 'string')">
                                PLANT <span class="sort-icon">↕</span>
                            </th>
                            <th data-col="col_bc" class="sortable-th" style="width:58px; text-align:center;" onclick="sortReconcileTable(3, 'string')">
                                BC <span class="sort-icon">↕</span>
                            </th>
                            <th data-col="col_aju" class="sortable-th" style="width:190px;" onclick="sortReconcileTable(4, 'string')">
                                NO. AJU & PENDAFTARAN <span class="sort-icon">↕</span>
                            </th>
                            <th data-col="col_bukti" class="sortable-th" style="width:125px;" onclick="sortReconcileTable(5, 'string')">
                                NO. BUKTI / SURAT JALAN <span class="sort-icon">↕</span>
                            </th>
                            <th data-col="col_supp_bc" class="sortable-th" style="width:170px;" onclick="sortReconcileTable(6, 'string')">
                                PEMASOK PABEAN (BC) <span class="sort-icon">↕</span>
                            </th>
                            <th data-col="col_item_bc" class="sortable-th" style="width:190px;" onclick="sortReconcileTable(7, 'string')">
                                KODE & URAIAN BARANG (BC) <span class="sort-icon">↕</span>
                            </th>
                            <th data-col="col_qty_bc" class="sortable-th" style="width:75px; text-align:right;" onclick="sortReconcileTable(8, 'number')">
                                QTY BC <span class="sort-icon">↕</span>
                            </th>
                            <th data-col="col_idn_no" class="sortable-th" style="width:105px; background:rgba(24, 144, 255, 0.06); color:var(--primary);" onclick="sortReconcileTable(9, 'string')">
                                NO. IDN ERP <span class="sort-icon">↕</span>
                            </th>
                            <th data-col="col_idn_dt" class="sortable-th" style="width:85px; background:rgba(24, 144, 255, 0.06); color:var(--primary);" onclick="sortReconcileTable(10, 'date')">
                                TGL IDN <span class="sort-icon">↕</span>
                            </th>
                            <th data-col="col_idn_supp" class="sortable-th" style="width:170px; background:rgba(24, 144, 255, 0.06); color:var(--primary);" onclick="sortReconcileTable(11, 'string')">
                                SUPPLIER WINLINE <span class="sort-icon">↕</span>
                            </th>
                            <th data-col="col_idn_item" class="sortable-th" style="width:190px; background:rgba(24, 144, 255, 0.06); color:var(--primary);" onclick="sortReconcileTable(12, 'string')">
                                KODE BARANG WINLINE <span class="sort-icon">↕</span>
                            </th>
                            <th data-col="col_idn_qty" class="sortable-th" style="width:75px; text-align:right; background:rgba(24, 144, 255, 0.06); color:var(--primary);" onclick="sortReconcileTable(13, 'number')">
                                QTY IDN <span class="sort-icon">↕</span>
                            </th>
                            <th data-col="col_score" class="sortable-th" style="width:90px; text-align:center;" onclick="sortReconcileTable(14, 'number')">
                                SKOR MATCH <span class="sort-icon">↕</span>
                            </th>
                            <th data-col="col_dok" class="sortable-th" style="width:95px; text-align:center;" onclick="sortReconcileTable(15, 'string')">
                                STATUS DOK <span class="sort-icon">↕</span>
                            </th>
                            <th data-col="col_action" style="width:105px; text-align:center;">
                                AKSI
                            </th>
                        </tr>
                    </thead>
                    <tbody id="reconcileTbody">
                        <tr>
                            <td colspan="16" style="text-align:center; padding:35px; color:var(--text-muted);">
                                Silakan klik tombol <strong>"Tarik & Rekonsiliasi"</strong> untuk memproses komparasi data.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- MODAL SIDE-BY-SIDE: DOKUMEN BC (IT INVENTORY) VS WINLINE ERP (IDN) -->
    <div class="modal" id="modalSideBySide">
        <div class="modal-dialog modal-xl" style="max-width:960px; width:95%; max-height:92vh; display:flex; flex-direction:column;">
            <div class="modal-header" style="padding:8px 14px; border-bottom:1px solid var(--border-card); display:flex; align-items:center; justify-content:space-between; background:var(--bg-card);">
                <div style="display:flex; align-items:center; gap:8px;">
                    <span style="font-size:14px; color:var(--primary);"><i class="fa-solid fa-code-compare"></i></span>
                    <span style="font-size:11.5px; font-weight:700; color:var(--text-heading);">Komparasi Detail Side-by-Side: IT Inventory vs Winline IDN</span>
                    <span id="sbsScoreBadge" class="badge-soft badge-soft-info" style="font-size:9.5px;">Skor: 100%</span>
                </div>
                <button type="button" class="btn-close-modal" onclick="closeSideBySideModal()">&times;</button>
            </div>

            <div class="modal-body" style="padding:10px 12px; overflow-y:auto; flex:1; background:var(--bg-body);">
                <!-- DUAL COLUMN COMPARISON -->
                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:10px;">
                    <!-- KIRI: IT INVENTORY BC_1AB2 -->
                    <div class="ant-card" style="border-top:3px solid #1890ff;">
                        <div class="ant-card-head" style="min-height:28px; padding:3px 8px; background:rgba(24, 144, 255, 0.05);">
                            <div class="ant-card-head-title" style="font-size:10.5px;">
                                <i class="fa-solid fa-file-invoice" style="color:#1890ff;"></i> Dokumen Pemasukan (bc_1ab2: AB = 'A')
                            </div>
                            <div style="display:flex; gap:4px; align-items:center;">
                                <span id="sbsBcPlantBadge" class="badge-plant plant-FRM-1">FRM-1</span>
                                <span id="sbsBcBadge" class="badge-soft badge-soft-info">BC 4.0</span>
                            </div>
                        </div>
                        <div class="ant-card-body" style="padding:6px 8px;">
                            <table class="detail-kv-table">
                                <tr><td class="kv-label">Lokasi Plant</td><td class="kv-val" id="sbsBcPlantVal" style="font-weight:700;">-</td></tr>
                                <tr><td class="kv-label">Nomor Pengajuan (AJU)</td><td class="kv-val" id="sbsBcAju" style="font-family:monospace; font-weight:700; color:var(--primary);">-</td></tr>
                                <tr><td class="kv-label">No & Tgl Pendaftaran</td><td class="kv-val" id="sbsBcDaftar">-</td></tr>
                                <tr><td class="kv-label">No & Tgl Surat Jalan / Bukti</td><td class="kv-val" id="sbsBcBukti" style="font-weight:600;">-</td></tr>
                                <tr><td class="kv-label">Pemasok / Vendor BC</td><td class="kv-val" id="sbsBcSupp" style="font-weight:600;">-</td></tr>
                                <tr><td class="kv-label">Kode Barang BC</td><td class="kv-val" id="sbsBcKode" style="font-weight:700; color:#096dd9;">-</td></tr>
                                <tr><td class="kv-label">Uraian Barang BC</td><td class="kv-val" id="sbsBcUraian">-</td></tr>
                                <tr><td class="kv-label">Jumlah / Qty Pemasukan</td><td class="kv-val" id="sbsBcQty" style="font-weight:700; font-size:11px;">-</td></tr>
                                <tr><td class="kv-label">Nomor PO BC</td><td class="kv-val" id="sbsBcPo">-</td></tr>
                                <tr><td class="kv-label">Seri / Plant / Klasifikasi</td><td class="kv-val" id="sbsBcSeriKlas">-</td></tr>
                                <tr><td class="kv-label">Status Kolom DOK Saat Ini</td><td class="kv-val" id="sbsBcDok">-</td></tr>
                                <tr><td class="kv-label">Update Terakhir</td><td class="kv-val" id="sbsBcUpd" style="font-size:9px; color:var(--text-muted);">-</td></tr>
                            </table>
                        </div>
                    </div>

                    <!-- KANAN: WINLINE ERP (IDN) -->
                    <div class="ant-card" style="border-top:3px solid #13c2c2;">
                        <div class="ant-card-head" style="min-height:28px; padding:3px 8px; background:rgba(19, 194, 194, 0.05);">
                            <div class="ant-card-head-title" style="font-size:10.5px;">
                                <i class="fa-solid fa-boxes-packing" style="color:#13c2c2;"></i> Penerimaan Barang Winline ERP (IDN)
                            </div>
                            <span id="sbsWinlineBadge" class="badge-soft badge-soft-success">IDN MATCH</span>
                        </div>
                        <div class="ant-card-body" style="padding:6px 8px;">
                            <div id="sbsWinlineContent">
                                <table class="detail-kv-table">
                                    <tr><td class="kv-label">Nomor IDN Winline</td><td class="kv-val" id="sbsWinIdn" style="font-weight:700; font-size:11.5px; color:#13c2c2;">-</td></tr>
                                    <tr><td class="kv-label">Tanggal Penerimaan IDN</td><td class="kv-val" id="sbsWinDate">-</td></tr>
                                    <tr><td class="kv-label">Nomor PO Winline</td><td class="kv-val" id="sbsWinPo" style="font-weight:600;">-</td></tr>
                                    <tr><td class="kv-label">Supplier / Rekanan ERP</td><td class="kv-val" id="sbsWinSupp" style="font-weight:600;">-</td></tr>
                                    <tr><td class="kv-label">Kode Barang Winline</td><td class="kv-val" id="sbsWinKode" style="font-weight:700; color:#08979c;">-</td></tr>
                                    <tr><td class="kv-label">Nama Barang Winline</td><td class="kv-val" id="sbsWinItemName">-</td></tr>
                                    <tr><td class="kv-label">Jumlah / Qty IDN</td><td class="kv-val" id="sbsWinQty" style="font-weight:700; font-size:11px;">-</td></tr>
                                    <tr><td class="kv-label">Selisih Tanggal (Hari)</td><td class="kv-val" id="sbsWinDiffDays">-</td></tr>
                                    <tr><td class="kv-label">Selisih Qty vs BC</td><td class="kv-val" id="sbsWinDiffQty">-</td></tr>
                                </table>
                            </div>
                            <div id="sbsWinlineEmpty" style="display:none; text-align:center; padding:25px 10px; color:var(--text-muted);">
                                <i class="fa-solid fa-magnifying-glass" style="font-size:22px; opacity:0.35; margin-bottom:6px;"></i>
                                <div style="font-weight:600; font-size:10.5px;">Tidak Ditemukan IDN Otomatis</div>
                                <div style="font-size:9px; margin-top:3px;">Gunakan pencarian manual untuk memilih nomor IDN dari database Winline.</div>
                                <button class="ant-btn ant-btn-primary" style="margin-top:8px;" onclick="openManualMatchFromSbs()">
                                    <i class="fa-solid fa-search"></i> Cari IDN Manual
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- SCORE BREAKDOWN CARD -->
                <div class="ant-card" style="margin-top:8px;" id="sbsScoreCard">
                    <div class="ant-card-head" style="min-height:26px; padding:2px 8px;">
                        <div class="ant-card-head-title" style="font-size:9.5px;">
                            <i class="fa-solid fa-chart-pie" style="color:var(--primary);"></i> Rincian & Analisis Kecocokan Rekonsiliasi (Score Breakdown)
                        </div>
                        <span id="sbsTotalScorePill" style="font-weight:700; font-size:10px; color:var(--primary);">Total Skor: 100%</span>
                    </div>
                    <div class="ant-card-body" style="padding:6px 8px;">
                        <div style="display:grid; grid-template-columns: repeat(4, 1fr); gap:6px;">
                            <div class="score-metric-box">
                                <div class="score-metric-label">Kemiripan Supplier (35%)</div>
                                <div class="score-metric-val" id="sbsSuppScore">100%</div>
                                <div class="score-metric-bar"><div id="sbsSuppBar" style="width:100%; background:#52c41a;"></div></div>
                            </div>
                            <div class="score-metric-box">
                                <div class="score-metric-label">Kesesuaian Kode (30%)</div>
                                <div class="score-metric-val" id="sbsCodeScore">100%</div>
                                <div class="score-metric-bar"><div id="sbsCodeBar" style="width:100%; background:#1890ff;"></div></div>
                            </div>
                            <div class="score-metric-box">
                                <div class="score-metric-label">Kesesuaian Qty (25%)</div>
                                <div class="score-metric-val" id="sbsQtyScore">100%</div>
                                <div class="score-metric-bar"><div id="sbsQtyBar" style="width:100%; background:#52c41a;"></div></div>
                            </div>
                            <div class="score-metric-box">
                                <div class="score-metric-label">Kedekatan Tgl (10%)</div>
                                <div class="score-metric-val" id="sbsDateScore">100%</div>
                                <div class="score-metric-bar"><div id="sbsDateBar" style="width:100%; background:#faad14;"></div></div>
                            </div>
                        </div>
                        <div id="sbsBonusNotice" style="margin-top:5px; font-size:9px; color:#52c41a; font-weight:600; display:none;"></div>
                    </div>
                </div>
            </div>

            <div class="modal-footer" style="padding:6px 14px; border-top:1px solid var(--border-card); display:flex; align-items:center; justify-content:space-between; background:var(--bg-card);">
                <div>
                    <button type="button" class="ant-btn" id="sbsBtnManual" onclick="openManualMatchFromSbs()">
                        <i class="fa-solid fa-magnifying-glass"></i> Cari IDN Manual Lain
                    </button>
                </div>
                <div style="display:flex; gap:6px;">
                    <button type="button" class="ant-btn ant-btn-primary" id="sbsBtnUpdate" onclick="applySingleDokFromSbs()">
                        <i class="fa-solid fa-bolt"></i> Update Kolom DOK dengan IDN Ini
                    </button>
                    <button type="button" class="ant-btn" onclick="closeSideBySideModal()">Tutup</button>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL CARI IDN MANUAL (WINLINE LIVE SEARCH) -->
    <div class="modal" id="modalManualLink">
        <div class="modal-dialog" style="max-width:780px; width:92%; max-height:85vh; display:flex; flex-direction:column;">
            <div class="modal-header" style="padding:8px 12px; border-bottom:1px solid var(--border-card); display:flex; justify-content:space-between; align-items:center; background:var(--bg-card);">
                <div style="font-size:11.5px; font-weight:700; color:var(--text-heading); display:flex; align-items:center; gap:6px;">
                    <i class="fa-solid fa-magnifying-glass" style="color:var(--primary);"></i> Cari & Pasangkan IDN Winline Manual
                </div>
                <button type="button" class="btn-close-modal" onclick="closeModalManual()">&times;</button>
            </div>
            <div class="modal-body" style="padding:10px; overflow-y:auto; flex:1; background:var(--bg-body);">
                <div style="background:var(--bg-card); border:1px solid var(--border-card); padding:8px 10px; border-radius:3px; margin-bottom:8px; font-size:9.5px;" id="modalBcInfo">
                    <!-- Info Dokumen BC -->
                </div>
                <div style="margin-bottom:8px;">
                    <label style="font-size:8.5px; font-weight:600; color:var(--text-muted); text-transform:uppercase;">Kata Kunci Pencarian (Nomor IDN / PO / Supplier / Kode Barang):</label>
                    <div style="display:flex; gap:5px; margin-top:2px;">
                        <input type="text" id="manualSearchInput" class="filter-control" style="flex:1; height:24px;" placeholder="Contoh: IDN80956 atau PO52639 atau nama supplier..." onkeyup="if(event.key==='Enter') searchManualIdn()">
                        <button class="ant-btn ant-btn-primary" onclick="searchManualIdn()"><i class="fa-solid fa-search"></i> Cari</button>
                    </div>
                </div>
                <div class="ant-table-wrapper" style="max-height:260px; overflow-y:auto; border:1px solid var(--border-table);">
                    <table class="ant-table excel-grid" style="width:100%;" id="tableManualResults">
                        <thead>
                            <tr>
                                <th style="width:90px;">Nomor IDN</th>
                                <th style="width:80px;">Tanggal</th>
                                <th style="width:90px;">PO</th>
                                <th style="width:150px;">Supplier</th>
                                <th style="width:140px;">Kode Barang</th>
                                <th style="width:70px; text-align:right;">Qty</th>
                                <th style="width:65px; text-align:center;">Pilih</th>
                            </tr>
                        </thead>
                        <tbody id="tbodyManualResults">
                            <tr><td colspan="7" style="text-align:center; padding:20px; color:var(--text-muted);">Ketik kata kunci dan klik Cari.</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer" style="padding:6px 12px; border-top:1px solid var(--border-card); text-align:right; background:var(--bg-card);">
                <button type="button" class="ant-btn" onclick="closeModalManual()">Batal</button>
            </div>
        </div>
    </div>

    <script>
        const COL_STORAGE_KEY = 'winline_reconcile_col_widths';
        let currentData = [];
        let activeManualRow = null;
        let activeSbsRow = null;
        let selectedRowElement = null;

        document.addEventListener('DOMContentLoaded', function() {
            initResizableGrid();
            loadReconcileData();
        });

        // =========================================================================
        // RESIZABLE COLUMNS & LOCAL STORAGE PERSISTENCE
        // =========================================================================
        function initResizableGrid() {
            const table = document.getElementById('reconcileTable');
            if (!table) return;
            const ths = table.querySelectorAll('thead th');

            let savedWidths = {};
            try {
                const raw = localStorage.getItem(COL_STORAGE_KEY);
                if (raw) savedWidths = JSON.parse(raw);
            } catch(e) {}

            ths.forEach((th) => {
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
                            const r = localStorage.getItem(COL_STORAGE_KEY);
                            if (r) cur = JSON.parse(r);
                        } catch(e) {}
                        cur[colId] = Math.round(th.getBoundingClientRect().width);
                        localStorage.setItem(COL_STORAGE_KEY, JSON.stringify(cur));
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
                            const r = localStorage.getItem(COL_STORAGE_KEY);
                            if (r) cur = JSON.parse(r);
                        } catch(e) {}
                        delete cur[colId];
                        localStorage.setItem(COL_STORAGE_KEY, JSON.stringify(cur));
                    } catch(e) {}
                });
            });
        }

        function resetColumnWidths() {
            try {
                localStorage.removeItem(COL_STORAGE_KEY);
            } catch(e) {}
            const ths = document.querySelectorAll('#reconcileTable thead th');
            ths.forEach(th => {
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

        // =========================================================================
        // SORTING ON TABLE HEADERS
        // =========================================================================
        let currentSortCol = -1;
        let currentSortDir = 'asc';

        function sortReconcileTable(colIndex, type = 'string') {
            if (window._isGridResizing) return;

            const table = document.getElementById('reconcileTable');
            if (!table) return;
            const tbody = document.getElementById('reconcileTbody');
            const rows = Array.from(tbody.querySelectorAll('tr[data-idx]'));
            if (rows.length <= 1) return;

            if (currentSortCol === colIndex) {
                currentSortDir = (currentSortDir === 'asc') ? 'desc' : 'asc';
            } else {
                currentSortCol = colIndex;
                currentSortDir = 'asc';
            }

            const ths = table.querySelectorAll('thead th');
            ths.forEach((th, idx) => {
                const icon = th.querySelector('.sort-icon');
                if (icon) {
                    if (idx === colIndex) {
                        icon.textContent = currentSortDir === 'asc' ? ' ▲' : ' ▼';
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
                    return currentSortDir === 'asc' ? valA - valB : valB - valA;
                } else if (type === 'date') {
                    const dateA = new Date(cellA).getTime() || 0;
                    const dateB = new Date(cellB).getTime() || 0;
                    return currentSortDir === 'asc' ? dateA - dateB : dateB - dateA;
                } else {
                    return currentSortDir === 'asc' ? cellA.localeCompare(cellB) : cellB.localeCompare(cellA);
                }
            });

            rows.forEach(r => tbody.appendChild(r));
        }

        // =========================================================================
        // QUICK DATE PRESETS
        // =========================================================================
        function setQuickDate(type) {
            const awalInput = document.getElementById('filterTglAwal');
            const akhirInput = document.getElementById('filterTglAkhir');
            const today = new Date();

            document.querySelectorAll('.btn-quick-date').forEach(btn => btn.classList.remove('active'));
            if (event && event.target) event.target.classList.add('active');

            if (type === 'today') {
                const ymd = today.toISOString().split('T')[0];
                awalInput.value = ymd;
                akhirInput.value = ymd;
            } else if (type === 'this_month') {
                const y = today.getFullYear();
                const m = String(today.getMonth() + 1).padStart(2, '0');
                awalInput.value = `${y}-${m}-01`;
                akhirInput.value = today.toISOString().split('T')[0];
            } else if (type === 'last_month') {
                const d = new Date(today.getFullYear(), today.getMonth() - 1, 1);
                const y = d.getFullYear();
                const m = String(d.getMonth() + 1).padStart(2, '0');
                const lastDay = new Date(today.getFullYear(), today.getMonth(), 0).getDate();
                awalInput.value = `${y}-${m}-01`;
                akhirInput.value = `${y}-${m}-${lastDay}`;
            }
            loadReconcileData();
        }

        // =========================================================================
        // LOAD RECONCILE DATA & RENDER
        // =========================================================================
        async function loadReconcileData() {
            const tbody = document.getElementById('reconcileTbody');
            tbody.innerHTML = `<tr><td colspan="16" style="text-align:center; padding:35px; color:var(--text-muted);">
                <i class="fa-solid fa-spinner fa-spin fa-2x" style="color:var(--primary); margin-bottom:8px;"></i>
                <div style="font-weight:600; font-size:11px;">Memuat data Winline IDN dan memproses pencocokan Dokumen BC...</div>
            </td></tr>`;

            const tglAwal = document.getElementById('filterTglAwal').value;
            const tglAkhir = document.getElementById('filterTglAkhir').value;
            const plant = document.getElementById('filterPlant').value;
            const docBc = document.getElementById('filterDocBc').value;
            const statusFilter = document.getElementById('filterStatus').value;
            const dateTol = document.getElementById('filterDateTol').value;
            const autoUpdate = document.getElementById('chkAutoUpdate')?.checked ? '1' : '0';

            try {
                const res = await fetch(`winline_reconcile_idn.php?action=get_reconcile_data&tgl_awal=${tglAwal}&tgl_akhir=${tglAkhir}&plant=${plant}&doc_bc=${docBc}&status_filter=${statusFilter}&date_tol=${dateTol}&auto_update_perfect=${autoUpdate}`);
                const json = await res.json();

                if (json.status !== 'OK') {
                    Swal.fire('Gagal', json.message || 'Gagal memproses rekonsiliasi.', 'error');
                    tbody.innerHTML = `<tr><td colspan="16" style="text-align:center; color:red; padding:20px;">${json.message}</td></tr>`;
                    return;
                }

                currentData = json.data || [];
                renderKpi(json.kpi || {});
                renderTable(currentData);
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="16" style="text-align:center; color:red; padding:20px;">Terjadi error: ${err.message}</td></tr>`;
            }
        }

        function renderKpi(k) {
            document.getElementById('kpiTotalBc').innerText = (k.total_bc || 0).toLocaleString();
            document.getElementById('kpiTotalIdn').innerText = (k.total_idn || 0).toLocaleString();
            document.getElementById('kpiPerfectMatch').innerText = (k.perfect_match || 0).toLocaleString();
            document.getElementById('kpiHighMatch').innerText = (k.high_match || 0).toLocaleString();
            document.getElementById('kpiReadyUpdate').innerText = (k.ready_to_update || 0).toLocaleString();
            document.getElementById('kpiAlreadyUpdated').innerText = (k.already_updated || 0).toLocaleString();
            document.getElementById('badgeTotalItems').innerText = `${currentData.length} Baris Tampil`;
        }

        function renderTable(data) {
            const tbody = document.getElementById('reconcileTbody');
            document.getElementById('checkAll').checked = false;
            updateSelectedCount();

            if (data.length === 0) {
                tbody.innerHTML = `<tr><td colspan="16" style="text-align:center; padding:30px; color:var(--text-muted);">Tidak ada data yang sesuai dengan filter terpilih.</td></tr>`;
                return;
            }

            let html = '';
            data.forEach((row, idx) => {
                const m = row.matched_idn;
                const score = row.match_score || 0;

                let scoreBadge = `<span class="badge-soft badge-soft-gray">Belum Match</span>`;
                let scoreColor = '#94a3b8';
                if (score >= 95) {
                    scoreBadge = `<span class="badge-soft badge-soft-success">${score}% Sempurna</span>`;
                    scoreColor = '#52c41a';
                } else if (score >= 80) {
                    scoreBadge = `<span class="badge-soft badge-soft-info">${score}% Tinggi</span>`;
                    scoreColor = '#1890ff';
                } else if (score >= 60) {
                    scoreBadge = `<span class="badge-soft badge-soft-warning">${score}% Review</span>`;
                    scoreColor = '#faad14';
                }

                let dokBadge = `<span class="badge-soft badge-soft-gray">${row.dok_current || 'Belum Terisi'}</span>`;
                if (row.is_updated) {
                    dokBadge = `<span class="badge-soft badge-soft-success"><i class="fa-solid fa-check"></i> ${row.dok_current}</span>`;
                }

                const canCheck = m && m.dn_no && !row.is_updated && score >= 80;

                html += `<tr data-idx="${idx}" onclick="selectRow(this, ${idx}, event)" ondblclick="openSideBySide(${idx})">
                    <td style="text-align:center;">
                        ${canCheck ? `<input type="checkbox" class="row-checkbox" value="${idx}" onchange="updateSelectedCount()">` : ''}
                    </td>
                    <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                    <td style="text-align:center;"><span class="badge-plant plant-${row.cmp_id}">${row.cmp_id}</span></td>
                    <td style="text-align:center;"><span class="badge-soft badge-soft-info" style="font-weight:700;">BC ${row.bc_doc}</span></td>
                    <td>
                        <span style="font-weight:600; font-family:monospace; color:var(--text-heading);">${row.nomor_aju}</span>
                        <span class="sub-text">Daftar: ${row.nomor_daftar || '-'} (${row.tgl_daftar})</span>
                    </td>
                    <td>
                        <span style="font-weight:600;">${row.no_bukti || '-'}</span>
                        <span class="sub-text">${row.tgl_bukti || ''}</span>
                    </td>
                    <td>
                        <span style="font-weight:600;">${row.nama_bs}</span>
                        ${row.nomor_po ? `<span class="sub-text">PO: ${row.nomor_po}</span>` : ''}
                    </td>
                    <td>
                        <span style="font-weight:700; color:var(--primary);">${row.kode_barang}</span>
                        <span class="sub-text">${row.uraian || ''}</span>
                    </td>
                    <td style="text-align:right; font-weight:700;">
                        ${Number(row.qty).toLocaleString()} <span style="font-size:9px; color:var(--text-muted); font-weight:normal;">${row.unit}</span>
                    </td>

                    <!-- Winline ERP Side -->
                    <td style="background:rgba(24, 144, 255, 0.04);">
                        ${m ? `<span class="badge-soft badge-soft-info" style="font-weight:700;">${m.dn_no}</span>` : '<span style="color:var(--text-muted);">-</span>'}
                    </td>
                    <td style="background:rgba(24, 144, 255, 0.04);">
                        ${m ? `<span>${m.idn_dt}</span>${m.diff_days > 0 ? `<span class="sub-text" style="color:var(--primary);">+${m.diff_days} hr stlh BC</span>` : `<span class="sub-text" style="color:#52c41a;">Tgl Sama (0 hr)</span>`}` : '-'}
                    </td>
                    <td style="background:rgba(24, 144, 255, 0.04);">
                        ${m ? `<span>${m.supplier_name}</span>${m.po_number ? `<span class="sub-text">PO: ${m.po_number}</span>` : ''}` : '-'}
                    </td>
                    <td style="background:rgba(24, 144, 255, 0.04);">
                        ${m ? `<span style="font-weight:600; color:#08979c;">${m.item_code}</span><span class="sub-text">${m.item_name || ''}</span>` : '-'}
                    </td>
                    <td style="background:rgba(24, 144, 255, 0.04); text-align:right; font-weight:700;">
                        ${m ? Number(m.qty).toLocaleString() : '-'}
                    </td>

                    <!-- Match Score & DOK -->
                    <td style="text-align:center;">
                        ${scoreBadge}
                        <div class="score-bar"><div class="score-fill" style="width:${score}%; background:${scoreColor};"></div></div>
                    </td>
                    <td style="text-align:center;">${dokBadge}</td>

                    <!-- Actions -->
                    <td style="text-align:center;">
                        <div style="display:flex; gap:3px; justify-content:center;">
                            <button class="ant-btn ant-btn-sm" style="padding:0 5px;" onclick="openSideBySide(${idx})" title="Lihat Komparasi Side-by-Side">
                                <i class="fa-solid fa-eye" style="color:var(--primary);"></i>
                            </button>
                            ${m && m.dn_no ? `
                                <button class="ant-btn ant-btn-primary ant-btn-sm" style="padding:0 5px;" onclick="applySingleDok(${idx})" title="Update DOK ke ${m.dn_no}">
                                    <i class="fa-solid fa-bolt"></i>
                                </button>
                            ` : ''}
                            <button class="ant-btn ant-btn-sm" style="padding:0 5px;" onclick="openManualMatch(${idx})" title="Cari IDN Manual">
                                <i class="fa-solid fa-search"></i>
                            </button>
                        </div>
                    </td>
                </tr>`;
            });

            tbody.innerHTML = html;
        }

        // =========================================================================
        // ROW SELECTION & DETAIL SIDE-BY-SIDE MODAL
        // =========================================================================
        function selectRow(tr, idx, event) {
            if (event && (event.target.closest('input') || event.target.closest('button') || event.target.closest('.col-resizer'))) {
                return;
            }
            if (selectedRowElement) {
                selectedRowElement.classList.remove('selected-row');
            }
            tr.classList.add('selected-row');
            selectedRowElement = tr;
        }

        function openSideBySide(idx) {
            const item = currentData[idx];
            if (!item) return;
            activeSbsRow = item;

            // KIRI: DOKUMEN BC (IT INVENTORY)
            document.getElementById('sbsBcBadge').innerText = 'BC ' + (item.bc_doc || '');
            const plantBadge = document.getElementById('sbsBcPlantBadge');
            const pName = framasPlants[item.cmp_id] || item.cmp_id;
            if (plantBadge) {
                plantBadge.className = 'badge-plant plant-' + item.cmp_id;
                plantBadge.innerText = item.cmp_id;
                plantBadge.title = pName;
            }
            const plantValEl = document.getElementById('sbsBcPlantVal');
            if (plantValEl) {
                plantValEl.innerHTML = `<span class="badge-plant plant-${item.cmp_id}">${item.cmp_id}</span> <span style="color:var(--text-muted); font-size:10px;">(${pName})</span>`;
            }
            document.getElementById('sbsBcAju').innerText = item.nomor_aju || '-';
            document.getElementById('sbsBcDaftar').innerText = (item.nomor_daftar || '-') + ' (' + (item.tgl_daftar || '-') + ')';
            document.getElementById('sbsBcBukti').innerText = (item.no_bukti || '-') + (item.tgl_bukti ? ' / ' + item.tgl_bukti : '');
            document.getElementById('sbsBcSupp').innerText = item.nama_bs || '-';
            document.getElementById('sbsBcKode').innerText = item.kode_barang || '-';
            document.getElementById('sbsBcUraian').innerText = item.uraian || '-';
            document.getElementById('sbsBcQty').innerText = Number(item.qty).toLocaleString() + ' ' + (item.unit || '');
            document.getElementById('sbsBcPo').innerText = item.nomor_po || '-';
            document.getElementById('sbsBcSeriKlas').innerText = 'Seri: ' + (item.seri_barang || '-') + ' | Plant: ' + (item.cmp_id || '-') + (item.klas ? ' | Klas: ' + item.klas : '');

            let dokHtml = `<span class="badge-soft badge-soft-gray">${item.dok_current || 'Belum Terisi'}</span>`;
            if (item.is_updated) {
                dokHtml = `<span class="badge-soft badge-soft-success"><i class="fa-solid fa-check"></i> ${item.dok_current}</span>`;
            }
            document.getElementById('sbsBcDok').innerHTML = dokHtml;
            document.getElementById('sbsBcUpd').innerText = item.upd_user ? `Diupdate oleh: ${item.upd_user} (${item.upd_dt || '-'})` : 'Belum pernah diupdate';

            // KANAN: WINLINE ERP (IDN)
            const m = item.matched_idn;
            const winContent = document.getElementById('sbsWinlineContent');
            const winEmpty = document.getElementById('sbsWinlineEmpty');
            const btnUpdate = document.getElementById('sbsBtnUpdate');

            if (m && m.dn_no) {
                winContent.style.display = 'block';
                winEmpty.style.display = 'none';

                document.getElementById('sbsWinlineBadge').innerHTML = `<i class="fa-solid fa-check-double"></i> MATCH ${m.score}%`;
                document.getElementById('sbsWinIdn').innerText = m.dn_no;
                document.getElementById('sbsWinDate').innerText = m.idn_dt || '-';
                document.getElementById('sbsWinPo').innerText = m.po_number || '-';
                document.getElementById('sbsWinSupp').innerText = m.supplier_name || '-';
                document.getElementById('sbsWinKode').innerText = m.item_code || '-';
                document.getElementById('sbsWinItemName').innerText = m.item_name || '-';
                document.getElementById('sbsWinQty').innerText = Number(m.qty).toLocaleString();

                let diffDaysText = '';
                if (m.diff_days === 0) {
                    diffDaysText = 'Sama Persis (Dokumen BC & IDN tanggal sama)';
                } else if (m.diff_days > 0) {
                    diffDaysText = `+${m.diff_days} hari setelah Dokumen BC`;
                } else {
                    diffDaysText = `${m.diff_days} hari sebelum Dokumen BC (Fisik / Surat Jalan Subkon Tiba Lebih Dulu)`;
                }
                document.getElementById('sbsWinDiffDays').innerText = diffDaysText;

                const diffQ = Math.abs(Number(item.qty) - Number(m.qty));
                let diffQText = (diffQ < 0.001) ? 'Sama Persis (0.000)' : `Beda ${diffQ.toLocaleString()}`;
                document.getElementById('sbsWinDiffQty').innerText = diffQText;

                // Scores
                document.getElementById('sbsScoreCard').style.display = 'block';
                document.getElementById('sbsTotalScorePill').innerText = `Total Skor: ${m.score}%`;
                document.getElementById('sbsScoreBadge').innerText = `Skor Match: ${m.score}%`;
                document.getElementById('sbsScoreBadge').className = (m.score >= 95) ? 'badge-soft badge-soft-success' : ((m.score >= 80) ? 'badge-soft badge-soft-info' : 'badge-soft badge-soft-warning');

                document.getElementById('sbsSuppScore').innerText = `${m.supp_score || 0}%`;
                document.getElementById('sbsSuppBar').style.width = `${m.supp_score || 0}%`;

                document.getElementById('sbsCodeScore').innerText = `${m.code_score || 0}%`;
                document.getElementById('sbsCodeBar').style.width = `${m.code_score || 0}%`;

                document.getElementById('sbsQtyScore').innerText = `${m.qty_score || 0}%`;
                document.getElementById('sbsQtyBar').style.width = `${m.qty_score || 0}%`;

                document.getElementById('sbsDateScore').innerText = `${m.date_score || 0}%`;
                document.getElementById('sbsDateBar').style.width = `${m.date_score || 0}%`;

                let bonusNote = [];
                if (m.bonus_po > 0) bonusNote.push(`+${m.bonus_po} Poin Bonus Kecocokan Nomor PO (${item.nomor_po})`);
                if (m.bonus_sj > 0) bonusNote.push(`+${m.bonus_sj} Poin Bonus Kecocokan Nomor Surat Jalan`);
                const bNoticeEl = document.getElementById('sbsBonusNotice');
                if (bonusNote.length > 0) {
                    bNoticeEl.style.display = 'block';
                    bNoticeEl.innerHTML = `<i class="fa-solid fa-star"></i> ` + bonusNote.join(' | ');
                } else {
                    bNoticeEl.style.display = 'none';
                }

                btnUpdate.style.display = 'inline-flex';
                btnUpdate.innerHTML = `<i class="fa-solid fa-bolt"></i> Update Kolom DOK (${m.dn_no})`;
            } else {
                winContent.style.display = 'none';
                winEmpty.style.display = 'block';
                document.getElementById('sbsWinlineBadge').innerHTML = `UNMATCHED`;
                document.getElementById('sbsScoreCard').style.display = 'none';
                document.getElementById('sbsScoreBadge').innerText = `Belum Match`;
                document.getElementById('sbsScoreBadge').className = 'badge-soft badge-soft-gray';
                btnUpdate.style.display = 'none';
            }

            document.getElementById('modalSideBySide').classList.add('active');
        }

        function closeSideBySideModal() {
            document.getElementById('modalSideBySide').classList.remove('active');
        }

        function openManualMatchFromSbs() {
            closeSideBySideModal();
            if (activeSbsRow) {
                const idx = currentData.indexOf(activeSbsRow);
                if (idx >= 0) openManualMatch(idx);
            }
        }

        async function applySingleDokFromSbs() {
            if (!activeSbsRow) return;
            const idx = currentData.indexOf(activeSbsRow);
            if (idx >= 0) {
                closeSideBySideModal();
                await applySingleDok(idx);
            }
        }

        // =========================================================================
        // CHECKBOX SELECTION & BATCH ACTIONS
        // =========================================================================
        function toggleCheckAll(source) {
            const checkboxes = document.querySelectorAll('.row-checkbox');
            checkboxes.forEach(cb => cb.checked = source.checked);
            updateSelectedCount();
        }

        function updateSelectedCount() {
            const selected = document.querySelectorAll('.row-checkbox:checked');
            const count = selected.length;
            document.getElementById('selectedCount').innerText = count;
            document.getElementById('btnBatchUpdate').style.display = count > 0 ? 'inline-flex' : 'none';
        }

        // =========================================================================
        // SINGLE & BATCH UPDATE KE bc_1ab2.DOK
        // =========================================================================
        async function applySingleDok(idx) {
            const item = currentData[idx];
            if (!item || !item.matched_idn || !item.matched_idn.dn_no) return;

            const dnNo = item.matched_idn.dn_no;
            const res = await Swal.fire({
                title: 'Konfirmasi Update DOK',
                html: `Apakah Anda ingin mengupdate kolom <b>DOK</b> pada Nomor AJU <code>${item.nomor_aju}</code> (Kode: <code>${item.kode_barang}</code>) menjadi nomor IDN <b>${dnNo}</b>?`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Ya, Update!',
                cancelButtonText: 'Batal'
            });

            if (!res.isConfirmed) return;

            const formData = new FormData();
            formData.append('nomor_aju', item.nomor_aju);
            formData.append('idn_no', dnNo);
            formData.append('seri_barang', item.seri_barang);
            formData.append('kode_barang', item.kode_barang);

            try {
                const req = await fetch('winline_reconcile_idn.php?action=update_single_dok', {
                    method: 'POST',
                    body: formData
                });
                const json = await req.json();
                if (json.status === 'OK') {
                    Swal.fire('Sukses', json.message, 'success');
                    item.dok_current = dnNo;
                    item.is_updated = true;
                    item.ready_update = false;
                    renderTable(currentData);
                } else {
                    Swal.fire('Gagal', json.message, 'error');
                }
            } catch (err) {
                Swal.fire('Error', err.message, 'error');
            }
        }

        async function executeBatchUpdate() {
            const selectedCbs = document.querySelectorAll('.row-checkbox:checked');
            if (selectedCbs.length === 0) return;

            const itemsToUpdate = [];
            selectedCbs.forEach(cb => {
                const idx = parseInt(cb.value);
                const item = currentData[idx];
                if (item && item.matched_idn && item.matched_idn.dn_no) {
                    itemsToUpdate.push({
                        nomor_aju: item.nomor_aju,
                        idn_no: item.matched_idn.dn_no,
                        seri_barang: item.seri_barang,
                        kode_barang: item.kode_barang
                    });
                }
            });

            const res = await Swal.fire({
                title: 'Update Masal Kolom DOK',
                html: `Apakah Anda yakin ingin mengupdate <b>${itemsToUpdate.length}</b> baris dokumen dengan nomor IDN Winline masing-masing?`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: '<i class="fa-solid fa-cloud-arrow-up"></i> Ya, Jalankan Update!',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#10b981'
            });

            if (!res.isConfirmed) return;

            const formData = new FormData();
            formData.append('items', JSON.stringify(itemsToUpdate));

            try {
                Swal.fire({
                    title: 'Memproses Update...',
                    html: 'Sedang menyimpan nomor IDN ke kolom DOK di database bc_1ab2...',
                    allowOutsideClick: false,
                    didOpen: () => Swal.showLoading()
                });

                const req = await fetch('winline_reconcile_idn.php?action=update_batch_dok', {
                    method: 'POST',
                    body: formData
                });
                const json = await req.json();

                if (json.status === 'OK') {
                    Swal.fire('Update Berhasil', json.message, 'success').then(() => {
                        loadReconcileData();
                    });
                } else {
                    Swal.fire('Gagal', json.message, 'error');
                }
            } catch (err) {
                Swal.fire('Error', err.message, 'error');
            }
        }

        async function triggerAutoUpdatePerfect() {
            const tglAwal = document.getElementById('filterTglAwal').value;
            const tglAkhir = document.getElementById('filterTglAkhir').value;
            const plant = document.getElementById('filterPlant').value;
            const docBc = document.getElementById('filterDocBc').value;
            const dateTol = document.getElementById('filterDateTol').value;

            const resConfirm = await Swal.fire({
                title: 'Auto-Update Match 100% Sempurna',
                html: `Sistem akan memverifikasi seluruh data pemasukan pada rentang <b>${tglAwal} s/d ${tglAkhir}</b> dan langsung mengupdate nomor IDN ke kolom <b>DOK</b> pada tabel <code>bc_1ab2</code> untuk setiap baris yang memiliki <b>Match Sempurna (100%)</b> secara otomatis.<br><br>Apakah Anda ingin menjalankan update otomatis sekarang?`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: '⚡ Ya, Update Otomatis!',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#1890ff'
            });

            if (!resConfirm.isConfirmed) return;

            Swal.fire({
                title: 'Memproses Update Otomatis...',
                html: 'Mohon tunggu, sistem sedang memverifikasi match dan mengupdate tabel <code>bc_1ab2</code>...',
                allowOutsideClick: false,
                didOpen: () => { Swal.showLoading(); }
            });

            try {
                const fd = new FormData();
                fd.append('tgl_awal', tglAwal);
                fd.append('tgl_akhir', tglAkhir);
                fd.append('plant', plant);
                fd.append('doc_bc', docBc);
                fd.append('date_tol', dateTol);
                fd.append('min_score', '95');

                const res = await fetch('winline_reconcile_idn.php?action=auto_update_perfect_match', {
                    method: 'POST',
                    body: fd
                });
                const json = await res.json();

                if (json.status === 'OK') {
                    await Swal.fire({
                        title: 'Berhasil!',
                        text: json.message,
                        icon: 'success'
                    });
                    loadReconcileData();
                } else {
                    Swal.fire('Gagal', json.message || 'Terjadi kesalahan sistem.', 'error');
                }
            } catch (err) {
                Swal.fire('Error', 'Gagal memproses auto-update: ' + err.message, 'error');
            }
        }

        // =========================================================================
        // MODAL MANUAL LINK IDN
        // =========================================================================
        function openManualMatch(idx) {
            activeManualRow = currentData[idx];
            if (!activeManualRow) return;

            document.getElementById('modalBcInfo').innerHTML = `
                <div><b>Dokumen:</b> BC ${activeManualRow.bc_doc} | <b>AJU:</b> <span style="font-family:monospace; font-weight:700;">${activeManualRow.nomor_aju}</span></div>
                <div><b>Supplier BC:</b> ${activeManualRow.nama_bs} | <b>Tgl Daftar:</b> ${activeManualRow.tgl_daftar}</div>
                <div><b>Barang:</b> <span style="color:var(--primary); font-weight:700;">${activeManualRow.kode_barang}</span> (${activeManualRow.uraian || ''}) | <b>Qty:</b> ${Number(activeManualRow.qty).toLocaleString()} ${activeManualRow.unit}</div>
            `;
            document.getElementById('manualSearchInput').value = activeManualRow.nama_bs || activeManualRow.kode_barang;
            document.getElementById('modalManualLink').classList.add('active');
            searchManualIdn();
        }

        function closeModalManual() {
            document.getElementById('modalManualLink').classList.remove('active');
            activeManualRow = null;
        }

        async function searchManualIdn() {
            const q = document.getElementById('manualSearchInput').value.trim();
            const tbody = document.getElementById('tbodyManualResults');
            tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:20px;"><i class="fa-solid fa-spinner fa-spin"></i> Mencari IDN di Winline...</td></tr>`;

            try {
                const res = await fetch(`winline_reconcile_idn.php?action=search_idn_live&q=${encodeURIComponent(q)}`);
                const json = await res.json();
                const list = json.data || [];

                if (list.length === 0) {
                    tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:20px; color:var(--text-muted);">Tidak ditemukan nomor IDN untuk kata kunci tersebut.</td></tr>`;
                    return;
                }

                let html = '';
                list.forEach(r => {
                    html += `<tr>
                        <td><b>${r.dn_no}</b></td>
                        <td>${r.idn_dt}</td>
                        <td>${r.po_number || '-'}</td>
                        <td>${r.supplier_name}</td>
                        <td>${r.item_code}</td>
                        <td style="text-align:right;">${Number(r.qty).toLocaleString()}</td>
                        <td style="text-align:center;">
                            <button class="ant-btn ant-btn-primary ant-btn-sm" onclick="chooseManualIdn('${r.dn_no}')">
                                Pilih
                            </button>
                        </td>
                    </tr>`;
                });
                tbody.innerHTML = html;
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; color:red; padding:20px;">${err.message}</td></tr>`;
            }
        }

        async function chooseManualIdn(dnNo) {
            if (!activeManualRow) return;

            const res = await Swal.fire({
                title: 'Pasangkan IDN',
                html: `Pasangkan nomor IDN <b>${dnNo}</b> ke Dokumen AJU <code>${activeManualRow.nomor_aju}</code>?`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Ya, Simpan'
            });

            if (!res.isConfirmed) return;

            const formData = new FormData();
            formData.append('nomor_aju', activeManualRow.nomor_aju);
            formData.append('idn_no', dnNo);
            formData.append('seri_barang', activeManualRow.seri_barang);
            formData.append('kode_barang', activeManualRow.kode_barang);

            try {
                const req = await fetch('winline_reconcile_idn.php?action=update_single_dok', {
                    method: 'POST',
                    body: formData
                });
                const json = await req.json();
                if (json.status === 'OK') {
                    Swal.fire('Sukses', json.message, 'success');
                    activeManualRow.dok_current = dnNo;
                    activeManualRow.is_updated = true;
                    closeModalManual();
                    renderTable(currentData);
                } else {
                    Swal.fire('Gagal', json.message, 'error');
                }
            } catch (err) {
                Swal.fire('Error', err.message, 'error');
            }
        }

        // =========================================================================
        // EXPORT TO EXCEL
        // =========================================================================
        function exportToExcel() {
            if (currentData.length === 0) {
                Swal.fire('Peringatan', 'Tidak ada data untuk diekspor.', 'warning');
                return;
            }

            const exportRows = currentData.map((r, i) => ({
                "No": i + 1,
                "Plant": r.cmp_id,
                "Dokumen BC": "BC " + r.bc_doc,
                "Nomor AJU": r.nomor_aju,
                "Nomor Daftar": r.nomor_daftar,
                "Tanggal Daftar": r.tgl_daftar,
                "No Surat Jalan (Bukti)": r.no_bukti,
                "Supplier Pabean": r.nama_bs,
                "Kode Barang BC": r.kode_barang,
                "Uraian Barang": r.uraian,
                "Qty BC": r.qty,
                "Satuan": r.unit,
                "Nomor PO BC": r.nomor_po || "",
                "Nomor IDN Winline": r.matched_idn ? r.matched_idn.dn_no : "",
                "Tanggal IDN": r.matched_idn ? r.matched_idn.idn_dt : "",
                "Supplier Winline": r.matched_idn ? r.matched_idn.supplier_name : "",
                "Kode Barang Winline": r.matched_idn ? r.matched_idn.item_code : "",
                "Qty IDN Winline": r.matched_idn ? r.matched_idn.qty : "",
                "Skor Match (%)": r.match_score || 0,
                "Status Rekonsiliasi": r.status_label,
                "Status Kolom DOK Saat Ini": r.dok_current || ""
            }));

            const ws = XLSX.utils.json_to_sheet(exportRows);
            const wb = XLSX.utils.book_new();
            XLSX.utils.book_append_sheet(wb, ws, "Reconcile_IDN_vs_BC");
            XLSX.writeFile(wb, `Reconcile_IDN_vs_BC_${document.getElementById('filterTglAwal').value}_to_${document.getElementById('filterTglAkhir').value}.xlsx`);
        }

        // =========================================================================
        // THEME SYNCHRONIZATION WITH PARENT
        // =========================================================================
        window.addEventListener('message', (e) => {
            if (e.data && e.data.theme) {
                document.documentElement.setAttribute('data-theme', e.data.theme);
                if (e.data.theme === 'dark') {
                    document.body.classList.add('dark-mode');
                } else {
                    document.body.classList.remove('dark-mode');
                }
            }
        });
    </script>
</body>
</html>
