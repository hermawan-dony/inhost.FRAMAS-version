<?php
/**
 * Helper Terintegrasi untuk Warehouse Incoming (warehouse_incoming.php)
 * - Auto-heal tabel internal Bukti Penerimaan Barang (bc_wh_receipt_hdr / bc_wh_receipt_dtl)
 * - Pencarian cerdas IDN Winline ERP (cwldata..t025 & t026)
 * - Auto-generate nomor Bukti Penerimaan Barang internal Framas (BPB-{PLANT}-{YYYYMM}-{SEQ4})
 * - Validasi ketat KODE_BARANG terhadap Master Barang (bc_material) + Live Search Picker
 * - Cetak Dokumen Bukti Penerimaan Barang formal dengan Tanda Tangan Penerima Barang & Approval
 */

function ensureWhReceiptTables($koneksi) {
    static $done = false;
    if ($done || !$koneksi) return;
    $done = true;

    @$koneksi->query("CREATE TABLE IF NOT EXISTS `bc_wh_receipt_hdr` (
        `id` varchar(40) NOT NULL,
        `cmp_id` varchar(30) NOT NULL DEFAULT '',
        `bpb_no` varchar(80) NOT NULL,
        `bpb_source` varchar(30) NOT NULL DEFAULT 'AUTO_BPB',
        `nomor_aju` varchar(40) NOT NULL,
        `kode_bc` varchar(10) DEFAULT '',
        `nomor_daftar` varchar(30) DEFAULT '',
        `tanggal_daftar` varchar(20) DEFAULT '',
        `tgl_terima` date NOT NULL,
        `supplier_name` varchar(200) DEFAULT '',
        `sj_supplier` varchar(200) DEFAULT '',
        `invoice_supplier` varchar(200) DEFAULT '',
        `po_no` varchar(100) DEFAULT '',
        `idn_no` varchar(80) DEFAULT '',
        `penerima_nama` varchar(100) DEFAULT '',
        `penerima_jabatan` varchar(100) DEFAULT 'Penerima Barang (Warehouse)',
        `approval_nama` varchar(100) DEFAULT '',
        `approval_jabatan` varchar(100) DEFAULT 'Approval Warehouse / SPV',
        `note` varchar(255) DEFAULT '',
        `created_by` varchar(60) DEFAULT '',
        `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_wh_cmp_aju` (`cmp_id`, `nomor_aju`),
        KEY `idx_wh_bpb_no` (`cmp_id`, `bpb_no`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    @$koneksi->query("CREATE TABLE IF NOT EXISTS `bc_wh_receipt_dtl` (
        `id` int NOT NULL AUTO_INCREMENT,
        `id_hdr` varchar(40) NOT NULL,
        `cmp_id` varchar(30) NOT NULL DEFAULT '',
        `seri_barang` int NOT NULL DEFAULT 1,
        `kode_barang_ceisa` varchar(100) DEFAULT '',
        `kode_barang_master` varchar(100) DEFAULT '',
        `uraian` varchar(255) DEFAULT '',
        `satuan` varchar(10) DEFAULT '',
        `qty_dokumen` decimal(18,4) DEFAULT '0.0000',
        `qty_aktual` decimal(18,4) DEFAULT '0.0000',
        `sesuai` char(1) DEFAULT 'Y',
        `klas` varchar(40) DEFAULT '',
        `memo` varchar(255) DEFAULT '',
        `master_valid` tinyint(1) DEFAULT 1,
        PRIMARY KEY (`id`),
        KEY `idx_wh_dtl_hdr` (`id_hdr`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function whCleanSup($s) {
    $s = strtoupper(trim((string)$s));
    $s = preg_replace('/\b(PT|CV|LTD|TBK|INC|CORP|INDONESIA|DISTRIBUTION|DISTRIBUSI)\b|\.|,/i', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

function resolveWhSupplierName($koneksi, $nomorAju, $kodeDokumen = '', $fallback = '-') {
    $escAju = $koneksi->real_escape_string(trim((string)$nomorAju));
    if ($escAju === '') return $fallback;
    $bc = strtoupper(trim((string)$kodeDokumen));
    if ($bc === '') {
        $qh = $koneksi->query("SELECT kode_dokumen FROM bc_ceisa_header WHERE nomor_aju = '$escAju' LIMIT 1");
        if ($qh && $rh = $qh->fetch_assoc()) {
            $bc = strtoupper(trim((string)$rh['kode_dokumen']));
        }
    }
    // CEISA 4.0:
    // - 16/20/23/28/40/262/611/613: 5 (Pemasok), 9 (Pengirim), 10 (Penjual) adalah Supplier; 3/7/1 adalah Framas (Pengusaha/Pemilik/Importir).
    // - 27 (Transfer TPB): 3/7 adalah Pengirim (TPB Asal), 8 adalah Penerima (TPB Tujuan).
    $orderClause = ($bc === '27' || $bc === '27IN')
        ? "FIELD(kode_entitas, 'PENGIRIM','5','PEMASOK','9','3','7','10','PENJUAL','8','1')"
        : "FIELD(kode_entitas, '5','PEMASOK','9','PENGIRIM','10','PENJUAL','8','7','3','1')";
    $sql = "SELECT nama_entitas
            FROM bc_ceisa_entitas
            WHERE nomor_aju = '$escAju'
              AND TRIM(IFNULL(nama_entitas, '')) <> ''
              AND kode_entitas IN ('5','PEMASOK','9','PENGIRIM','10','PENJUAL','3','7','8','1')
            ORDER BY $orderClause ASC, seri ASC
            LIMIT 1";
    $res = $koneksi->query($sql);
    if ($res && $row = $res->fetch_assoc()) {
        $nm = trim((string)$row['nama_entitas']);
        if ($nm !== '') return $nm;
    }
    return $fallback;
}

function whNormCode($c) {
    $c = preg_replace('/-(MWHS(?:\d*|\s+F?\d*|\s+\d+)?|MIX(?:[123G])?|MNTC|MTNC|MTC2?|MTN\d*|PROD|WHS|SMPL|SAMPLE|OLD|DEVT)$/i', '', trim((string)$c));
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $c));
}

function generateNextFramasBpbNo($koneksi, $cmpId, $tglProses = '') {
    $plantTag = preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string)$cmpId)));
    if ($plantTag === '') $plantTag = 'FRAMAS';
    $ts = (!empty($tglProses) && strtotime($tglProses)) ? strtotime($tglProses) : time();
    $ym = date('Ym', $ts);
    $prefix = "BPB-{$plantTag}-{$ym}-";
    $escPref = $koneksi->real_escape_string($prefix);
    $escCmp  = $koneksi->real_escape_string($cmpId);

    $maxSeq = 0;
    $q1 = @$koneksi->query("SELECT bpb_no FROM bc_wh_receipt_hdr WHERE bpb_no LIKE '{$escPref}%' AND (cmp_id = '{$escCmp}' OR cmp_id = '')");
    if ($q1) {
        while ($r = $q1->fetch_row()) {
            if (preg_match('/-(\d+)$/', $r[0], $m)) {
                $n = (int)$m[1];
                if ($n > $maxSeq) $maxSeq = $n;
            }
        }
    }
    $q2 = @$koneksi->query("SELECT DISTINCT DOK FROM bc_1ab2 WHERE DOK LIKE '{$escPref}%' AND (cmp_id = '{$escCmp}' OR cmp_id = '')");
    if ($q2) {
        while ($r = $q2->fetch_row()) {
            if (preg_match('/-(\d+)$/', $r[0], $m)) {
                $n = (int)$m[1];
                if ($n > $maxSeq) $maxSeq = $n;
            }
        }
    }
    return $prefix . str_pad((string)($maxSeq + 1), 4, '0', STR_PAD_LEFT);
}

function validateItemAgainstMaster($koneksi, $docCmp, $kodeBarang, $kodeUnit = '', $uraian = '') {
    $rawCode = trim((string)$kodeBarang);
    $escCmp  = $koneksi->real_escape_string($docCmp);
    $escCode = $koneksi->real_escape_string($rawCode);
    $uUnit   = strtoupper(trim((string)$kodeUnit));

    $hintKode = '';
    $normUr = trim(preg_replace('/\s+/', ' ', (string)$uraian));
    if ($normUr !== '') {
        $escUr = $koneksi->real_escape_string($normUr);
        $qh = @$koneksi->query("SELECT KODE_BARANG FROM bc_material WHERE UPPER(TRIM(URAIAN)) = UPPER('$escUr') AND (cmp_id = '$escCmp' OR cmp_id = '' OR cmp_id IS NULL) ORDER BY (cmp_id = '$escCmp') DESC LIMIT 1");
        if ($qh && ($rh = $qh->fetch_assoc())) {
            $hintKode = $rh['KODE_BARANG'];
        }
    }

    if ($rawCode === '' || in_array(strtoupper($rawCode), ['-', '.', '--', '0', 'N/A', 'NA'], true)) {
        return [
            'master_valid'     => false,
            'master_status'    => 'INVALID_EMPTY',
            'master_kode'      => '',
            'master_klas'      => 'Raw Materials',
            'master_satuan'    => '',
            'master_uraian'    => '',
            'unit_match'       => false,
            'uraian_hint_kode' => $hintKode,
        ];
    }

    // 1. Exact KODE_BARANG match
    $q1 = $koneksi->query("SELECT KODE_BARANG, KLAS, KODE_SATUAN, URAIAN FROM bc_material WHERE KODE_BARANG = '$escCode' AND (cmp_id = '$escCmp' OR cmp_id = '' OR cmp_id IS NULL) ORDER BY (cmp_id = '$escCmp') DESC LIMIT 1");
    if ($q1 && ($m = $q1->fetch_assoc())) {
        $mSat = strtoupper(trim((string)($m['KODE_SATUAN'] ?? '')));
        return [
            'master_valid'     => true,
            'master_status'    => 'EXACT',
            'master_kode'      => $m['KODE_BARANG'],
            'master_klas'      => trim((string)$m['KLAS']) ?: 'Raw Materials',
            'master_satuan'    => $mSat,
            'master_uraian'    => $m['URAIAN'] ?? '',
            'unit_match'       => ($mSat === '' || $uUnit === '' || $mSat === $uUnit),
            'uraian_hint_kode' => '',
        ];
    }

    // 2. Alias KODE_BARANG2 match
    $q2 = $koneksi->query("SELECT KODE_BARANG, KLAS, KODE_SATUAN, URAIAN FROM bc_material WHERE KODE_BARANG2 = '$escCode' AND (cmp_id = '$escCmp' OR cmp_id = '' OR cmp_id IS NULL) ORDER BY (cmp_id = '$escCmp') DESC LIMIT 1");
    if ($q2 && ($m = $q2->fetch_assoc())) {
        $mSat = strtoupper(trim((string)($m['KODE_SATUAN'] ?? '')));
        return [
            'master_valid'     => true,
            'master_status'    => 'ALIAS',
            'master_kode'      => $m['KODE_BARANG'],
            'master_klas'      => trim((string)$m['KLAS']) ?: 'Raw Materials',
            'master_satuan'    => $mSat,
            'master_uraian'    => $m['URAIAN'] ?? '',
            'unit_match'       => ($mSat === '' || $uUnit === '' || $mSat === $uUnit),
            'uraian_hint_kode' => '',
        ];
    }

    return [
        'master_valid'     => false,
        'master_status'    => 'NOT_IN_MASTER',
        'master_kode'      => '',
        'master_klas'      => 'Raw Materials',
        'master_satuan'    => '',
        'master_uraian'    => '',
        'unit_match'       => false,
        'uraian_hint_kode' => $hintKode,
    ];
}

function findWinlineIdnCandidates($tglDoc, $supplierName, $poNo, $ceisaItems) {
    if (!function_exists('getWinlineDb')) {
        return ['connected' => false, 'candidates' => [], 'best_idn' => ''];
    }
    $conn = @getWinlineDb();
    if (!$conn) {
        return ['connected' => false, 'candidates' => [], 'best_idn' => ''];
    }

    $baseTs = (!empty($tglDoc) && strtotime($tglDoc)) ? strtotime($tglDoc) : time();
    $d1 = date('Y-m-d', strtotime('-14 days', $baseTs));
    $d2 = date('Y-m-d', strtotime('+14 days', $baseTs));

    $sqlW = "SELECT
        CONVERT(varchar(10), t025.c029, 20) AS idn_dt,
        t025.c045 AS dn_no,
        t025.c044 AS po_number,
        t025.c004 AS supplier_name,
        t026.c003 AS item_code,
        t026.c004 AS item_name,
        t026.c005 AS qty
    FROM cwldata..t025 t025 WITH (NOLOCK)
    INNER JOIN cwldata..t026 t026 WITH (NOLOCK)
        ON t025.c021 = t026.c044 AND t025.mesocomp = t026.mesocomp AND t025.c022 = t026.c045
    WHERE t025.c029 BETWEEN ? AND ?
      AND (LEFT(t025.c045, 3) = 'IDN' OR LEFT(t025.c045, 3) = 'DNS')
      AND t026.c003 <> 'TEXT'
      AND t026.c055 <> 13
      AND t026.c005 > 0";

    $stmtW = @sqlsrv_query($conn, $sqlW, [$d1, $d2]);
    if (!$stmtW) {
        return ['connected' => false, 'candidates' => [], 'best_idn' => ''];
    }

    $idnGroups = [];
    while ($r = sqlsrv_fetch_array($stmtW, SQLSRV_FETCH_ASSOC)) {
        $dn = trim((string)$r['dn_no']);
        if ($dn === '') continue;
        if (!isset($idnGroups[$dn])) {
            $idnGroups[$dn] = [
                'dn_no'         => $dn,
                'idn_dt'        => trim((string)$r['idn_dt']),
                'po_number'     => trim((string)$r['po_number']),
                'supplier_name' => trim((string)$r['supplier_name']),
                'items'         => [],
            ];
        }
        $idnGroups[$dn]['items'][] = [
            'code' => whNormCode($r['item_code']),
            'qty'  => (float)$r['qty'],
        ];
    }
    @sqlsrv_free_stmt($stmtW);

    $cleanSupTarget = whCleanSup($supplierName);
    $supTokens = array_values(array_filter(explode(' ', $cleanSupTarget), fn($w) => strlen($w) >= 3));
    $cleanPoTarget = strtoupper(trim((string)$poNo));
    $ceisaCodes = [];
    $ceisaTotalQty = 0.0;
    foreach ($ceisaItems as $it) {
        $nc = whNormCode($it['kode_barang'] ?? '');
        if ($nc !== '') $ceisaCodes[$nc] = true;
        $ncInt = whNormCode($it['kode_internal'] ?? '');
        if ($ncInt !== '') $ceisaCodes[$ncInt] = true;
        $ceisaTotalQty += (float)($it['jumlah_satuan'] ?? 0);
    }

    $candidates = [];
    foreach ($idnGroups as $g) {
        $score = 0;
        $reasons = [];

        if ($cleanPoTarget !== '' && strtoupper($g['po_number']) === $cleanPoTarget) {
            $score += 55;
            $reasons[] = 'PO Match';
        }

        $supW = whCleanSup($g['supplier_name']);
        $supHits = 0;
        foreach ($supTokens as $tok) {
            if (strpos($supW, $tok) !== false) $supHits++;
        }
        if ($supHits > 0 && count($supTokens) > 0) {
            $supPct = $supHits / count($supTokens);
            $score += (int)round($supPct * 35);
            if ($supPct >= 0.5) $reasons[] = 'Supplier Match';
        }

        $itemHits = 0;
        $idnTotQty = 0.0;
        foreach ($g['items'] as $wi) {
            $idnTotQty += $wi['qty'];
            if ($wi['code'] !== '' && isset($ceisaCodes[$wi['code']])) {
                $itemHits++;
            }
        }
        if ($itemHits > 0) {
            $score += min(35, $itemHits * 20);
            $reasons[] = 'Kode Barang Match';
        }
        if ($ceisaTotalQty > 0 && abs($idnTotQty - $ceisaTotalQty) < 0.01) {
            $score += 15;
            $reasons[] = 'Qty Exact';
        }

        $daysDiff = abs((int)round((strtotime($g['idn_dt']) - $baseTs) / 86400));
        if ($daysDiff <= 3) $score += 10;
        elseif ($daysDiff <= 7) $score += 5;

        if ($score >= 30) {
            $candidates[] = [
                'dn_no'         => $g['dn_no'],
                'idn_dt'        => $g['idn_dt'],
                'po_number'     => $g['po_number'],
                'supplier_name' => $g['supplier_name'],
                'total_qty'     => $idnTotQty,
                'item_count'    => count($g['items']),
                'score'         => $score,
                'reason'        => implode(', ', $reasons),
            ];
        }
    }

    usort($candidates, fn($a, $b) => $b['score'] <=> $a['score']);
    $candidates = array_slice($candidates, 0, 10);
    $bestIdn = (!empty($candidates) && $candidates[0]['score'] >= 45) ? $candidates[0]['dn_no'] : '';

    return ['connected' => true, 'candidates' => $candidates, 'best_idn' => $bestIdn];
}

function handleWhIncomingExtraActions($koneksi, $action, $sessionCmpId, $escCmp = '') {
    if ($action === 'generate_bpb_no') {
        header('Content-Type: application/json; charset=utf-8');
        $cmpReq = trim($_GET['cmp_id'] ?? $sessionCmpId);
        $tglReq = trim($_GET['tgl'] ?? date('Y-m-d'));
        echo json_encode([
            'status' => 'OK',
            'bpb_no' => generateNextFramasBpbNo($koneksi, $cmpReq, $tglReq),
        ]);
        exit;
    }

    if ($action === 'search_master_barang') {
        header('Content-Type: application/json; charset=utf-8');
        $cmpReq = trim($_GET['cmp_id'] ?? $sessionCmpId);
        $q      = trim($_GET['q'] ?? '');
        $escC   = $koneksi->real_escape_string($cmpReq);
        $escQ   = $koneksi->real_escape_string($q);

        $where = "(cmp_id = '$escC' OR cmp_id = '' OR cmp_id IS NULL)";
        if ($q !== '') {
            $where .= " AND (KODE_BARANG LIKE '%$escQ%' OR KODE_BARANG2 LIKE '%$escQ%' OR URAIAN LIKE '%$escQ%')";
        }
        $sql = "SELECT KODE_BARANG, IFNULL(KODE_BARANG2,'') AS KODE_BARANG2, URAIAN, IFNULL(KLAS,'Raw Materials') AS KLAS, IFNULL(KODE_SATUAN,'PCE') AS KODE_SATUAN, IFNULL(POS_TARIF,'') AS POS_TARIF
                FROM bc_material
                WHERE $where
                ORDER BY (cmp_id = '$escC') DESC, (KODE_BARANG LIKE '$escQ%') DESC, KODE_BARANG ASC
                LIMIT 60";
        $res = $koneksi->query($sql);
        $rows = [];
        if ($res) while ($r = $res->fetch_assoc()) $rows[] = $r;
        echo json_encode(['status' => 'OK', 'data' => $rows]);
        exit;
    }

    if ($action === 'search_winline_idn') {
        header('Content-Type: application/json; charset=utf-8');
        $q = trim($_GET['q'] ?? '');
        $conn = function_exists('getWinlineDb') ? @getWinlineDb() : null;
        if (!$conn) {
            echo json_encode(['status' => 'ERROR', 'message' => 'Koneksi ke Winline ERP tidak tersedia saat ini.']);
            exit;
        }
        $term = "%$q%";
        $sql = "SELECT TOP 30
                    CONVERT(varchar(10), t025.c029, 20) AS idn_dt,
                    t025.c045 AS dn_no,
                    MAX(t025.c044) AS po_number,
                    MAX(t025.c004) AS supplier_name,
                    COUNT(t026.c003) AS item_count,
                    SUM(t026.c005) AS total_qty
                FROM cwldata..t025 t025 WITH (NOLOCK)
                INNER JOIN cwldata..t026 t026 WITH (NOLOCK)
                    ON t025.c021 = t026.c044 AND t025.mesocomp = t026.mesocomp AND t025.c022 = t026.c045
                WHERE (LEFT(t025.c045, 3) = 'IDN' OR LEFT(t025.c045, 3) = 'DNS')
                  AND t026.c003 <> 'TEXT' AND t026.c005 > 0
                  AND (t025.c045 LIKE ? OR t025.c004 LIKE ? OR t025.c044 LIKE ?)
                GROUP BY t025.c029, t025.c045
                ORDER BY t025.c029 DESC";
        $stmt = @sqlsrv_query($conn, $sql, [$term, $term, $term]);
        $rows = [];
        if ($stmt) {
            while ($r = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) $rows[] = $r;
            @sqlsrv_free_stmt($stmt);
        }
        echo json_encode(['status' => 'OK', 'data' => $rows]);
        exit;
    }

    if ($action === 'list_active_employees') {
        header('Content-Type: application/json; charset=utf-8');
        $q = trim($_GET['q'] ?? '');
        $conn = function_exists('getWinlineDb') ? @getWinlineDb() : null;
        if (!$conn) {
            echo json_encode([
                'status'  => 'OFFLINE',
                'message' => 'Koneksi ke SQL Server FRAMASDB tidak tersedia saat ini.',
                'data'    => []
            ]);
            exit;
        }

        $sql = "SELECT DISTINCT
                    LTRIM(RTRIM(emp_nm)) AS emp_nm,
                    LTRIM(RTRIM(ISNULL(SEC_DESC, ''))) AS sec_desc
                FROM v_emp_table WITH (NOLOCK)
                WHERE emp_status = 'Active'
                  AND LTRIM(RTRIM(ISNULL(emp_nm, ''))) <> ''";
        $params = [];
        if ($q !== '') {
            $term = "%$q%";
            $sql .= " AND (emp_nm LIKE ? OR SEC_DESC LIKE ?)";
            $params[] = $term;
            $params[] = $term;
        }
        $sql .= " ORDER BY LTRIM(RTRIM(emp_nm)) ASC";

        $stmt = @sqlsrv_query($conn, $sql, $params);
        if (!$stmt) {
            echo json_encode([
                'status'  => 'ERROR',
                'message' => 'Gagal membaca data karyawan aktif dari v_emp_table.',
                'data'    => []
            ]);
            exit;
        }
        $rows = [];
        while ($r = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
            $nm  = trim((string)($r['emp_nm'] ?? ''));
            $sec = trim((string)($r['sec_desc'] ?? ''));
            if ($nm !== '') {
                $rows[] = [
                    'emp_nm'   => $nm,
                    'sec_desc' => $sec,
                ];
            }
        }
        @sqlsrv_free_stmt($stmt);

        echo json_encode([
            'status' => 'OK',
            'count'  => count($rows),
            'data'   => $rows,
        ]);
        exit;
    }

    if ($action === 'detail_barang') {
        header('Content-Type: application/json; charset=utf-8');
        $nomor_aju = trim($_GET['nomor_aju'] ?? '');
        if (empty($nomor_aju)) {
            echo json_encode(['status' => 'ERROR', 'message' => 'Nomor AJU tidak boleh kosong.']);
            exit;
        }
        $escAju = $koneksi->real_escape_string($nomor_aju);

        $h = $koneksi->query("SELECT cmp_id, nomor_aju, kode_dokumen, nomor_daftar, tanggal_daftar, tanggal_pernyataan, nama_pernyataan FROM bc_ceisa_header WHERE nomor_aju = '$escAju' LIMIT 1")->fetch_assoc();
        $docCmp = !empty($h['cmp_id']) ? $h['cmp_id'] : $sessionCmpId;
        $supplier = resolveWhSupplierName($koneksi, $nomor_aju, $h['kode_dokumen'] ?? '', $h['nama_pernyataan'] ?? '-');
        $sjSupplier = $koneksi->query("SELECT nomor_dokumen FROM bc_ceisa_dokumen WHERE nomor_aju = '$escAju' AND kode_dokumen IN ('640','230','380','217') ORDER BY FIELD(kode_dokumen,'640','230','380','217') LIMIT 1")->fetch_assoc()['nomor_dokumen'] ?? '';
        $invSupplier = $koneksi->query("SELECT nomor_dokumen FROM bc_ceisa_dokumen WHERE nomor_aju = '$escAju' AND kode_dokumen IN ('380','217') ORDER BY FIELD(kode_dokumen,'380','217') LIMIT 1")->fetch_assoc()['nomor_dokumen'] ?? '';
        $poNo = $koneksi->query("SELECT nomor_dokumen FROM bc_ceisa_dokumen WHERE nomor_aju = '$escAju' AND (kode_dokumen = '315' OR nomor_dokumen LIKE 'PO%') ORDER BY (kode_dokumen = '315') DESC LIMIT 1")->fetch_assoc()['nomor_dokumen'] ?? '';

        $postedInfo = $koneksi->query("SELECT MAX(TGL_PROSES) AS tgl_proses, MAX(DOK) AS dok, COUNT(1) AS jml FROM bc_1ab2 WHERE nomor_aju = '$escAju'")->fetch_assoc();
        $isPosted = !empty($postedInfo['jml']) && intval($postedInfo['jml']) > 0;
        $receiptHdr = $koneksi->query("SELECT * FROM bc_wh_receipt_hdr WHERE nomor_aju = '$escAju' ORDER BY created_at DESC LIMIT 1")->fetch_assoc();
        $receiptDtlMap = [];
        if ($receiptHdr) {
            $qrDtl = $koneksi->query("SELECT * FROM bc_wh_receipt_dtl WHERE id_hdr = '" . $koneksi->real_escape_string($receiptHdr['id']) . "'");
            if ($qrDtl) while ($rd = $qrDtl->fetch_assoc()) $receiptDtlMap[(int)$rd['seri_barang']] = $rd;
        }

        $sql = "SELECT
            b.seri_barang,
            b.kode_barang,
            b.uraian,
            IFNULL(b.jumlah_satuan, 0) AS jumlah_satuan,
            IFNULL(b.kode_satuan, 'PCE') AS kode_satuan,
            IFNULL(b.hs, '') AS pos_tarif,
            IFNULL(b.harga_penyerahan, 0) AS harga_penyerahan,
            IFNULL(b.cif, 0) AS cif,
            IFNULL(b.netto, 0) AS netto,
            inv.KODE_BARANG AS inv_kode_barang,
            inv.SESUAI AS inv_sesuai,
            inv.QTY_AKTUAL AS inv_qty_aktual,
            inv.MEMO AS inv_memo
        FROM bc_ceisa_barang b
        LEFT JOIN bc_1ab2 inv ON b.nomor_aju = inv.nomor_aju AND b.seri_barang = inv.SERI_BARANG
        WHERE b.nomor_aju = '$escAju'
        ORDER BY b.seri_barang ASC";

        $res = $koneksi->query($sql);
        $rows = [];
        $totQtyDok = 0;
        $totQtyAktual = 0;
        $totCif = 0;
        $invalidMasterCount = 0;

        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $seri = (int)$r['seri_barang'];
                $rd = $receiptDtlMap[$seri] ?? null;
                $qtyDok = floatval($r['jumlah_satuan']);
                $totQtyDok += $qtyDok;
                $totCif += floatval($r['cif']);

                $codeToValidate = $isPosted ? ($r['inv_kode_barang'] ?: $r['kode_barang']) : ($rd['kode_barang_master'] ?? $r['kode_barang']);
                $valInfo = validateItemAgainstMaster($koneksi, $docCmp, $codeToValidate, $r['kode_satuan'], $r['uraian']);

                $r['master_valid']       = $valInfo['master_valid'];
                $r['master_status']      = $valInfo['master_status'];
                $r['kode_internal']      = $valInfo['master_kode'] ?: $r['kode_barang'];
                $r['mapped_kode_barang'] = $valInfo['master_valid'] ? $valInfo['master_kode'] : '';
                $r['klas']               = $valInfo['master_klas'];
                $r['master_satuan']      = $valInfo['master_satuan'];
                $r['master_uraian']      = $valInfo['master_uraian'];
                $r['unit_match']         = $valInfo['unit_match'];
                $r['uraian_hint_kode']   = $valInfo['uraian_hint_kode'];

                if (!$valInfo['master_valid']) {
                    $invalidMasterCount++;
                }

                if ($isPosted) {
                    $qtyAktual = floatval($r['inv_qty_aktual']);
                    $sesuai = $r['inv_sesuai'] ?: ($qtyAktual == $qtyDok ? 'Y' : 'N');
                    $memo = $r['inv_memo'] ?? '';
                } else {
                    $qtyAktual = $qtyDok;
                    $sesuai = 'Y';
                    $memo = '';
                }
                $totQtyAktual += $qtyAktual;

                $r['qty_dokumen'] = $qtyDok;
                $r['qty_aktual']  = $qtyAktual;
                $r['sesuai']      = $sesuai;
                $r['memo']        = $memo;

                $rows[] = $r;
            }
        }

        $tglRef = $h['tanggal_daftar'] ?: ($h['tanggal_pernyataan'] ?: date('Y-m-d'));
        $idnLookup = $isPosted
            ? ['connected' => true, 'candidates' => [], 'best_idn' => ($receiptHdr['idn_no'] ?? '')]
            : findWinlineIdnCandidates($tglRef, $supplier, $poNo, $rows);
        $autoBpbNo = generateNextFramasBpbNo($koneksi, $docCmp, date('Y-m-d'));
        $bestIdn = $idnLookup['best_idn'] ?? '';
        $suggestedDok = !empty($bestIdn) ? $bestIdn : $autoBpbNo;
        $suggestedSource = !empty($bestIdn) ? 'WINLINE_IDN' : 'AUTO_BPB';
        $defaultPenerima = trim((string)($_SESSION['user_name'] ?? ($_SESSION['user_id'] ?? '')));

        echo json_encode([
            'status'               => 'OK',
            'nomor_aju'            => $nomor_aju,
            'doc_cmp'              => $docCmp,
            'header'               => $h,
            'supplier'             => $supplier,
            'sj_supplier'          => $sjSupplier ?: ($invSupplier ?: '-'),
            'invoice_supplier'     => $invSupplier ?: ($sjSupplier ?: '-'),
            'po_no'                => $poNo,
            'idn_connected'        => $idnLookup['connected'],
            'idn_candidates'       => $idnLookup['candidates'],
            'best_idn'             => $bestIdn,
            'auto_bpb_no'          => $autoBpbNo,
            'suggested_dok'        => $suggestedDok,
            'suggested_source'     => $suggestedSource,
            'default_penerima'     => $defaultPenerima,
            'receipt_hdr'          => $receiptHdr,
            'invalid_master_count' => $invalidMasterCount,
            'is_posted'            => $isPosted,
            'posted_info'          => [
                'tgl_proses' => $postedInfo['tgl_proses'] ?? '',
                'dok'        => $postedInfo['dok'] ?? '',
                'bpb_source' => $receiptHdr['bpb_source'] ?? '',
                'penerima'   => $receiptHdr['penerima_nama'] ?? '',
                'approval'   => $receiptHdr['approval_nama'] ?? '',
            ],
            'totals'               => [
                'qty_dokumen' => $totQtyDok,
                'qty_aktual'  => $totQtyAktual,
                'cif'         => $totCif,
            ],
            'data'                 => $rows,
        ]);
        exit;
    }

    if ($action === 'confirm_post') {
        header('Content-Type: application/json; charset=utf-8');
        $nomor_aju     = trim($_POST['nomor_aju'] ?? '');
        $tgl_proses    = trim($_POST['tanggal_proses'] ?? date('Y-m-d'));
        $dok           = trim($_POST['dok'] ?? '');
        $bpb_source    = trim($_POST['bpb_source'] ?? 'AUTO_BPB');
        $penerima_nama = trim($_POST['penerima_nama'] ?? '');
        $penerima_sec  = trim($_POST['penerima_sec'] ?? '');
        $approval_nama = trim($_POST['approval_nama'] ?? '');
        $receipt_note  = trim($_POST['receipt_note'] ?? '');
        $itemsJson     = $_POST['items'] ?? '[]';
        $items         = json_decode($itemsJson, true);

        if (empty($nomor_aju)) {
            echo json_encode(['status' => 'ERROR', 'message' => 'Nomor AJU tidak boleh kosong.']);
            exit;
        }
        if (empty($tgl_proses)) {
            echo json_encode(['status' => 'ERROR', 'message' => 'Tanggal Aktual Masuk (TANGGAL_PROSES) wajib diisi.']);
            exit;
        }
        if (empty($dok)) {
            echo json_encode(['status' => 'ERROR', 'message' => 'Nomor Bukti Penerimaan Framas (IDN / BPB) wajib diisi.']);
            exit;
        }
        if (empty($penerima_nama)) {
            echo json_encode(['status' => 'ERROR', 'message' => 'Nama Penerima Barang wajib diisi untuk tanda tangan Bukti Penerimaan!']);
            exit;
        }
        if (!is_array($items) || empty($items)) {
            echo json_encode(['status' => 'ERROR', 'message' => 'Daftar rincian barang kosong.']);
            exit;
        }

        $escAju = $koneksi->real_escape_string($nomor_aju);
        $chk = $koneksi->query("SELECT COUNT(1) FROM bc_1ab2 WHERE nomor_aju = '$escAju'")->fetch_row()[0] ?? 0;
        if ($chk > 0) {
            echo json_encode(['status' => 'ERROR', 'message' => "Dokumen AJU $nomor_aju sudah terposting di IT Inventory!"]);
            exit;
        }

        $h = $koneksi->query("SELECT * FROM bc_ceisa_header WHERE nomor_aju = '$escAju' LIMIT 1")->fetch_assoc();
        if (!$h) {
            echo json_encode(['status' => 'ERROR', 'message' => "Dokumen AJU $nomor_aju tidak ditemukan di staging header."]);
            exit;
        }

        $docCmp    = !empty($h['cmp_id']) ? $h['cmp_id'] : $sessionCmpId;
        $kodeBc    = substr((string)($h['kode_dokumen'] ?? '23'), 0, 5);
        $noDaftar  = substr((string)($h['nomor_daftar'] ?? '-'), 0, 10);
        $tglDaftar = substr((string)($h['tanggal_daftar'] ?? '-'), 0, 10);

        $supplier    = resolveWhSupplierName($koneksi, $nomor_aju, $kodeBc, $h['nama_pernyataan'] ?? 'PEMASOK');
        $invoice     = $koneksi->query("SELECT nomor_dokumen FROM bc_ceisa_dokumen WHERE nomor_aju = '$escAju' AND kode_dokumen IN ('380','217') ORDER BY FIELD(kode_dokumen,'380','217') LIMIT 1")->fetch_assoc()['nomor_dokumen'] ?? '';
        $sj          = $koneksi->query("SELECT nomor_dokumen FROM bc_ceisa_dokumen WHERE nomor_aju = '$escAju' AND kode_dokumen IN ('640','230') ORDER BY FIELD(kode_dokumen,'640','230') LIMIT 1")->fetch_assoc()['nomor_dokumen'] ?? '';
        $poNo        = $koneksi->query("SELECT nomor_dokumen FROM bc_ceisa_dokumen WHERE nomor_aju = '$escAju' AND (kode_dokumen = '315' OR nomor_dokumen LIKE 'PO%') ORDER BY (kode_dokumen = '315') DESC LIMIT 1")->fetch_assoc()['nomor_dokumen'] ?? '';

        $qBrg = $koneksi->query("SELECT * FROM bc_ceisa_barang WHERE nomor_aju = '$escAju'");
        $mapBrg = [];
        if ($qBrg) {
            while ($b = $qBrg->fetch_assoc()) {
                $mapBrg[(int)$b['seri_barang']] = $b;
            }
        }

        // Validasi Ketat Semua Item Terhadap Master Barang (bc_material) sebelum transaksi
        $validatedRows = [];
        foreach ($items as $it) {
            $seri = intval($it['seri_barang'] ?? 0);
            if (!isset($mapBrg[$seri])) continue;
            $b = $mapBrg[$seri];

            $qtyDok = floatval($b['jumlah_satuan'] ?? 0);
            $qtyAkt = floatval($it['qty_aktual'] ?? $qtyDok);
            $sesuai = ($it['sesuai'] === 'Y' || ($qtyAkt == $qtyDok && empty($it['memo']))) ? 'Y' : 'N';
            $memo   = trim((string)($it['memo'] ?? ''));

            if ($qtyAkt != $qtyDok && empty($memo)) {
                echo json_encode(['status' => 'ERROR', 'message' => "Baris #$seri (Kode: {$b['kode_barang']}) memiliki selisih fisik ({$qtyAkt} vs {$qtyDok}), kolom MEMO wajib diisi alasan selisih!"]);
                exit;
            }

            $candidateCode = trim((string)($it['mapped_kode_barang'] ?? ''));
            if ($candidateCode === '') {
                $candidateCode = trim((string)$b['kode_barang']);
            }
            $valInfo = validateItemAgainstMaster($koneksi, $docCmp, $candidateCode, $b['kode_satuan'] ?? '', $b['uraian'] ?? '');
            if (!$valInfo['master_valid']) {
                $disp = $candidateCode !== '' ? $candidateCode : '(kosong)';
                echo json_encode([
                    'status'  => 'ERROR',
                    'message' => "VALIDASI KODE BARANG GAGAL! Baris #$seri memiliki kode '{$disp}' yang BELUM sesuai kode standar di Master Barang (bc_material). Silakan mapping ke kode Master terlebih dahulu atau daftarkan kode standar di Master Barang."
                ]);
                exit;
            }

            if ($valInfo['master_kode'] !== trim((string)$b['kode_barang']) && $memo === '') {
                $memo = substr("Map Master: {$b['kode_barang']} -> {$valInfo['master_kode']}", 0, 100);
            }

            $validatedRows[] = [
                'seri'          => $seri,
                'b'             => $b,
                'qtyDok'        => $qtyDok,
                'qtyAkt'        => $qtyAkt,
                'sesuai'        => $sesuai,
                'memo'          => substr($memo, 0, 100),
                'final_kode'    => $valInfo['master_kode'],
                'klas'          => substr(trim((string)($valInfo['master_klas'] ?? '')) !== '' && trim((string)($valInfo['master_klas'] ?? '')) !== '-' ? trim((string)$valInfo['master_klas']) : 'Raw Materials', 0, 20),
                'master_satuan' => $valInfo['master_satuan'],
            ];
        }

        if (empty($validatedRows)) {
            echo json_encode(['status' => 'ERROR', 'message' => 'Tidak ada baris barang valid untuk diposting.']);
            exit;
        }

        $koneksi->begin_transaction();
        try {
            $stmtInsert = $koneksi->prepare("
                INSERT INTO bc_1ab2 (
                    cmp_id, BC, NOMOR_DAFTAR, TANGGAL_DAFTAR, NO_BUKTI, TGL_BUKTI, NAMA_BS,
                    KODE_BARANG, POS_TARIF, URAIAN, KLAS, UNIT, QTY, KURS, NILAI, AB, ID_HEADER,
                    SJ, INVOICE, FAKTUR, NOMOR_AJU, SERI_BARANG, HARGA_PENYERAHAN, CIF, NETTO,
                    SESUAI, QTY_AKTUAL, MEMO, NOMOR_PO, DOK, TGL_PROSES, CRT_DT, CRT_USER, GROSS
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?, ?, ?, ?, ?
                )
            ");
            if (!$stmtInsert) {
                throw new Exception("Prepare bc_1ab2 gagal: " . $koneksi->error);
            }

            $currentUser = $_SESSION['user_id'] ?? ($_SESSION['username'] ?? 'WAREHOUSE');
            $crtDt  = date('Y-m-d');
            $crtUsr = substr($penerima_nama ?: $currentUser, 0, 30);
            $valuta = substr(strtoupper((string)($h['kode_valuta'] ?: 'IDR')), 0, 3);
            $ndpbm  = floatval($h['ndpbm'] ?? 1);
            if ($ndpbm <= 0) $ndpbm = 1;
            $noBukti  = !empty($invoice) ? $invoice : (!empty($sj) ? $sj : $noDaftar);
            $tglBukti = substr((string)($h['tanggal_pernyataan'] ?: ($h['tanggal_daftar'] ?: date('Y-m-d'))), 0, 10);
            $ab       = 'A';
            $faktur   = '';
            $postedItems = 0;

            foreach ($validatedRows as $vr) {
                $b      = $vr['b'];
                $seri   = $vr['seri'];
                $hs     = substr((string)($b['hs'] ?? ''), 0, 15);
                $ur     = substr((string)($b['uraian'] ?? ''), 0, 200);
                $satuan = substr(strtoupper((string)($vr['master_satuan'] ?: ($b['kode_satuan'] ?: 'PCE'))), 0, 5);

                $cif = floatval($b['cif'] ?? 0);
                $fob = floatval($b['fob'] ?? 0);
                $hargaPenyerahan = floatval($b['harga_penyerahan'] ?? 0);
                if ($valuta !== 'IDR') {
                    $nilai = ($cif > 0) ? $cif : (($fob > 0) ? $fob : $hargaPenyerahan);
                    if ($hargaPenyerahan <= 0) $hargaPenyerahan = $nilai * $ndpbm;
                } else {
                    $nilai = ($hargaPenyerahan > 0) ? $hargaPenyerahan : ($cif > 0 ? $cif : 0);
                }
                $netto = floatval($b['netto'] ?? 0);
                $gross = floatval($b['bruto'] ?: ($h['bruto'] ?: $netto));
                $poShort = substr((string)$poNo, 0, 30);

                $stmtInsert->bind_param(
                    "ssssssssssssdsdssssssidddsdssssssd",
                    $docCmp, $kodeBc, $noDaftar, $tglDaftar, $noBukti, $tglBukti, $supplier,
                    $vr['final_kode'], $hs, $ur, $vr['klas'], $satuan, $vr['qtyDok'], $valuta, $nilai, $ab, $nomor_aju,
                    $sj, $invoice, $faktur, $nomor_aju, $seri, $hargaPenyerahan, $cif, $netto,
                    $vr['sesuai'], $vr['qtyAkt'], $vr['memo'], $poShort, $dok, $tgl_proses, $crtDt, $crtUsr, $gross
                );

                if (!$stmtInsert->execute()) {
                    throw new Exception("Execute insert error item #$seri: " . $stmtInsert->error);
                }
                $postedItems++;
            }
            $stmtInsert->close();

            // Simpan Bukti Penerimaan Resmi Framas ke bc_wh_receipt_hdr & bc_wh_receipt_dtl
            $recId  = 'WHR-' . substr(md5($docCmp . '|' . $nomor_aju), 0, 24);
            $idnNo  = (stripos($dok, 'IDN') === 0 || stripos($dok, 'DNS') === 0 || $bpb_source === 'WINLINE_IDN') ? $dok : '';
            $sjSup  = $sj ?: $invoice;
            $noteClean = substr($receipt_note !== '' ? $receipt_note : "Penerimaan fisik gudang $dok", 0, 255);
            if ($penerima_sec === '' && $penerima_nama !== '' && function_exists('getWinlineDb')) {
                $wConnEmp = @getWinlineDb();
                if ($wConnEmp) {
                    $stEmp = @sqlsrv_query($wConnEmp, "SELECT TOP 1 LTRIM(RTRIM(ISNULL(SEC_DESC,''))) AS sec_desc FROM v_emp_table WITH (NOLOCK) WHERE emp_status = 'Active' AND UPPER(LTRIM(RTRIM(emp_nm))) = UPPER(?)", [$penerima_nama]);
                    if ($stEmp && $rEmp = sqlsrv_fetch_array($stEmp, SQLSRV_FETCH_ASSOC)) {
                        $penerima_sec = trim((string)$rEmp['sec_desc']);
                    }
                    if ($stEmp) @sqlsrv_free_stmt($stEmp);
                }
            }
            $penerimaJabatan = substr($penerima_sec !== '' ? $penerima_sec : 'Penerima Barang (Warehouse)', 0, 100);

            $koneksi->query("DELETE FROM bc_wh_receipt_dtl WHERE id_hdr = '" . $koneksi->real_escape_string($recId) . "'");
            $stmtHdr = $koneksi->prepare("
                INSERT INTO bc_wh_receipt_hdr (
                    id, cmp_id, bpb_no, bpb_source, nomor_aju, kode_bc, nomor_daftar, tanggal_daftar,
                    tgl_terima, supplier_name, sj_supplier, invoice_supplier, po_no, idn_no,
                    penerima_nama, penerima_jabatan, approval_nama, note, created_by
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    bpb_no = VALUES(bpb_no), bpb_source = VALUES(bpb_source), tgl_terima = VALUES(tgl_terima),
                    supplier_name = VALUES(supplier_name), sj_supplier = VALUES(sj_supplier),
                    invoice_supplier = VALUES(invoice_supplier), po_no = VALUES(po_no), idn_no = VALUES(idn_no),
                    penerima_nama = VALUES(penerima_nama), penerima_jabatan = VALUES(penerima_jabatan), approval_nama = VALUES(approval_nama),
                    note = VALUES(note), created_by = VALUES(created_by)
            ");
            $stmtHdr->bind_param(
                "sssssssssssssssssss",
                $recId, $docCmp, $dok, $bpb_source, $nomor_aju, $kodeBc, $noDaftar, $tglDaftar,
                $tgl_proses, $supplier, $sjSup, $invoice, $poNo, $idnNo,
                $penerima_nama, $penerimaJabatan, $approval_nama, $noteClean, $currentUser
            );
            $stmtHdr->execute();
            $stmtHdr->close();

            $stmtDtl = $koneksi->prepare("
                INSERT INTO bc_wh_receipt_dtl (
                    id_hdr, cmp_id, seri_barang, kode_barang_ceisa, kode_barang_master,
                    uraian, satuan, qty_dokumen, qty_aktual, sesuai, klas, memo, master_valid
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
            ");
            foreach ($validatedRows as $vr) {
                $b = $vr['b'];
                $urDtl = substr((string)($b['uraian'] ?? ''), 0, 255);
                $satDtl = substr(strtoupper((string)($vr['master_satuan'] ?: ($b['kode_satuan'] ?: 'PCE'))), 0, 10);
                $stmtDtl->bind_param(
                    "ssissssddsss",
                    $recId, $docCmp, $vr['seri'], $b['kode_barang'], $vr['final_kode'],
                    $urDtl, $satDtl, $vr['qtyDok'], $vr['qtyAkt'], $vr['sesuai'], $vr['klas'], $vr['memo']
                );
                $stmtDtl->execute();
            }
            $stmtDtl->close();

            $koneksi->query("INSERT INTO bc_ceisa_aju_posted (cmp_id, nomor_aju, waktu, bc, nomor_daftar, tanggal_daftar)
                             VALUES ('$docCmp', '$escAju', NOW(), '$kodeBc', '$noDaftar', '$tglDaftar')
                             ON DUPLICATE KEY UPDATE waktu = NOW(), nomor_daftar = VALUES(nomor_daftar), tanggal_daftar = VALUES(tanggal_daftar)");

            $koneksi->commit();
            echo json_encode([
                'status'     => 'OK',
                'bpb_no'     => $dok,
                'bpb_source' => $bpb_source,
                'nomor_aju'  => $nomor_aju,
                'message'    => "Penerimaan berhasil disimpan! Bukti Penerimaan: <b>$dok</b> ($postedItems item masuk IT Inventory 1A)."
            ]);
        } catch (Exception $e) {
            $koneksi->rollback();
            echo json_encode(['status' => 'ERROR', 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'unpost_it_inv') {
        header('Content-Type: application/json; charset=utf-8');
        $nomor_aju = trim($_POST['nomor_aju'] ?? '');
        if (empty($nomor_aju)) {
            echo json_encode(['status' => 'ERROR', 'message' => 'Nomor AJU tidak boleh kosong.']);
            exit;
        }
        $escAju = $koneksi->real_escape_string($nomor_aju);

        $koneksi->begin_transaction();
        try {
            $del = $koneksi->query("DELETE FROM bc_1ab2 WHERE nomor_aju = '$escAju'");
            if (!$del) {
                throw new Exception("Gagal menghapus data dari bc_1ab2: " . $koneksi->error);
            }
            $qh = $koneksi->query("SELECT id FROM bc_wh_receipt_hdr WHERE nomor_aju = '$escAju'");
            if ($qh) {
                while ($rh = $qh->fetch_assoc()) {
                    $koneksi->query("DELETE FROM bc_wh_receipt_dtl WHERE id_hdr = '" . $koneksi->real_escape_string($rh['id']) . "'");
                }
            }
            $koneksi->query("DELETE FROM bc_wh_receipt_hdr WHERE nomor_aju = '$escAju'");

            $koneksi->commit();
            echo json_encode([
                'status'  => 'OK',
                'message' => "Posting IT Inventory & Bukti Penerimaan untuk AJU $nomor_aju berhasil dibatalkan. Dokumen siap diverifikasi ulang."
            ]);
        } catch (Exception $e) {
            $koneksi->rollback();
            echo json_encode(['status' => 'ERROR', 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'print_receipt') {
        renderWhReceiptPrintHtml($koneksi, $sessionCmpId);
        exit;
    }
}

function renderWhReceiptPrintHtml($koneksi, $sessionCmpId) {
    $aju = trim($_GET['nomor_aju'] ?? '');
    if ($aju === '') die("Nomor AJU tidak boleh kosong.");
    $escAju = $koneksi->real_escape_string($aju);

    $recHdr = $koneksi->query("SELECT * FROM bc_wh_receipt_hdr WHERE nomor_aju = '$escAju' LIMIT 1")->fetch_assoc();
    $ceisaHdr = $koneksi->query("SELECT * FROM bc_ceisa_header WHERE nomor_aju = '$escAju' LIMIT 1")->fetch_assoc();
    $docCmp = $recHdr['cmp_id'] ?? ($ceisaHdr['cmp_id'] ?? $sessionCmpId);
    $escDocCmp = $koneksi->real_escape_string($docCmp);

    $ab2Rows = [];
    $qAb2 = $koneksi->query("SELECT * FROM bc_1ab2 WHERE NOMOR_AJU = '$escAju' ORDER BY SERI_BARANG ASC");
    if ($qAb2) while ($r = $qAb2->fetch_assoc()) $ab2Rows[] = $r;

    if (!$recHdr && empty($ab2Rows)) {
        die("Bukti Penerimaan Barang belum diposting untuk Nomor AJU: " . htmlspecialchars($aju));
    }

    $bpbNo      = $recHdr['bpb_no'] ?? ($ab2Rows[0]['DOK'] ?? ($ab2Rows[0]['NO_BUKTI'] ?? '-'));
    $bpbSource  = $recHdr['bpb_source'] ?? (stripos($bpbNo, 'IDN') === 0 ? 'WINLINE_IDN' : 'IT_INV');
    $tglTerima  = $recHdr['tgl_terima'] ?? ($ab2Rows[0]['TGL_PROSES'] ?? date('Y-m-d'));
    $kodeBc     = $recHdr['kode_bc'] ?? ($ceisaHdr['kode_dokumen'] ?? ($ab2Rows[0]['BC'] ?? '-'));
    $supplier   = trim((string)($recHdr['supplier_name'] ?? ($ab2Rows[0]['NAMA_BS'] ?? '')));
    $resolvedSup = resolveWhSupplierName($koneksi, $aju, $kodeBc, '');
    if ($resolvedSup !== '' && ($supplier === '' || $supplier === '-' || (stripos($supplier, 'FRAMAS') !== false && stripos($resolvedSup, 'FRAMAS') === false))) {
        $supplier = $resolvedSup;
    }
    if ($supplier === '') $supplier = '-';
    $sjSup      = $recHdr['sj_supplier'] ?? ($ab2Rows[0]['SJ'] ?: ($ab2Rows[0]['INVOICE'] ?? '-'));
    $invSup     = $recHdr['invoice_supplier'] ?? ($ab2Rows[0]['INVOICE'] ?? '-');
    $poNo       = $recHdr['po_no'] ?? ($ab2Rows[0]['NOMOR_PO'] ?? '-');
    $noDaftar   = $recHdr['nomor_daftar'] ?? ($ceisaHdr['nomor_daftar'] ?? ($ab2Rows[0]['NOMOR_DAFTAR'] ?? '-'));
    $tglDaftar  = $recHdr['tanggal_daftar'] ?? ($ceisaHdr['tanggal_daftar'] ?? ($ab2Rows[0]['TANGGAL_DAFTAR'] ?? '-'));
    $penerima   = trim((string)($recHdr['penerima_nama'] ?? ($ab2Rows[0]['CRT_USER'] ?? '')));
    $penerimaSec = trim((string)($recHdr['penerima_jabatan'] ?? ''));
    $approval   = trim((string)($recHdr['approval_nama'] ?? ''));
    $noteHdr    = trim((string)($recHdr['note'] ?? 'Barang telah diterima dan diperiksa fisik oleh Warehouse sesuai dokumen pemasukan.'));

    $items = [];
    if ($recHdr) {
        $qDtl = $koneksi->query("SELECT * FROM bc_wh_receipt_dtl WHERE id_hdr = '" . $koneksi->real_escape_string($recHdr['id']) . "' ORDER BY seri_barang ASC");
        if ($qDtl) while ($r = $qDtl->fetch_assoc()) $items[] = $r;
    }
    if (empty($items)) {
        foreach ($ab2Rows as $r) {
            $items[] = [
                'seri_barang'        => $r['SERI_BARANG'],
                'kode_barang_ceisa'  => $r['KODE_BARANG'],
                'kode_barang_master' => $r['KODE_BARANG'],
                'uraian'             => $r['URAIAN'],
                'satuan'             => $r['UNIT'],
                'qty_dokumen'        => $r['QTY'],
                'qty_aktual'         => $r['QTY_AKTUAL'],
                'sesuai'             => $r['SESUAI'],
                'klas'               => $r['KLAS'],
                'memo'               => $r['MEMO'],
            ];
        }
    }

    $cmpProfile = $koneksi->query("SELECT * FROM bc_ceisa_company WHERE cmp_id = '$escDocCmp' LIMIT 1")->fetch_assoc() ?: [];
    $cmpName = $cmpProfile['cmp_name'] ?? 'PT FRAMAS INDONESIA';
    $cmpAddr = $cmpProfile['cmp_address'] ?? 'Kawasan Berikat, Indonesia';
    $cmpNpwp = $cmpProfile['npwp'] ?? '-';
    $cmpNib  = $cmpProfile['nib'] ?? '-';
    $cmpLogo = trim($cmpProfile['logo'] ?? '');
    if (!empty($cmpLogo) && !preg_match('#^(https?://|/)#i', $cmpLogo)) $cmpLogo = '/' . $cmpLogo;
    if (empty($cmpLogo)) $cmpLogo = '/assets/logo.png';

    $sourceBadgeText = ($bpbSource === 'WINLINE_IDN')
        ? 'Winline ERP IDN'
        : (($bpbSource === 'AUTO_BPB') ? 'Auto-Generated Receiving Slip (Non-IDN)' : 'Manual Warehouse Doc');
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <title>Bukti Penerimaan Barang - <?= htmlspecialchars($bpbNo) ?></title>
        <style>
            * { box-sizing: border-box; margin: 0; padding: 0; font-family: Arial, Helvetica, sans-serif; }
            body { font-size: 11px; color: #0f172a; background: #f8fafc; padding: 18px; line-height: 1.4; }
            .toolbar { max-width: 860px; margin: 0 auto 12px auto; display: flex; justify-content: space-between; align-items: center; background: #fff; border: 1px solid #cbd5e1; border-radius: 6px; padding: 8px 14px; }
            .btn-print { padding: 7px 18px; background: #1677ff; color: #fff; border: none; border-radius: 5px; font-weight: 700; font-size: 12px; cursor: pointer; }
            .sheet { max-width: 860px; margin: 0 auto; background: #fff; border: 1.5px solid #1e293b; padding: 20px 22px; box-shadow: 0 4px 16px rgba(15,23,42,0.06); }
            .hdr-top { width: 100%; border-collapse: collapse; border-bottom: 2px solid #0f172a; padding-bottom: 10px; margin-bottom: 12px; }
            .doc-title { font-size: 16px; font-weight: 800; color: #0958d9; letter-spacing: 0.4px; text-transform: uppercase; }
            .doc-no { font-size: 13px; font-weight: 800; color: #0f172a; margin-top: 3px; font-family: monospace; }
            .doc-badge { display: inline-block; margin-top: 4px; padding: 2px 8px; border-radius: 999px; font-size: 9.5px; font-weight: 700; background: #e6f4ff; color: #0958d9; border: 1px solid #91caff; }
            .info-grid { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
            .info-grid th, .info-grid td { border: 1px solid #cbd5e1; padding: 5px 8px; font-size: 10px; vertical-align: top; text-align: left; }
            .info-grid th { background: #f1f5f9; font-weight: 700; color: #334155; }
            .kv-row { display: grid; grid-template-columns: 125px 1fr; gap: 3px; margin-bottom: 2px; }
            table.items { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
            table.items th, table.items td { border: 1px solid #334155; padding: 5px 6px; font-size: 10px; }
            table.items th { background: #e2e8f0; font-weight: 700; text-align: center; }
            .num { text-align: right; }
            .center { text-align: center; }
            .note-box { border: 1px solid #cbd5e1; background: #f8fafc; padding: 7px 10px; font-size: 10px; border-radius: 3px; margin-bottom: 16px; }
            .sign-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 14px; margin-top: 18px; text-align: center; font-size: 10px; }
            .sign-card { border: 1px solid #cbd5e1; padding: 8px 10px; border-radius: 4px; }
            .sign-role { font-weight: 700; color: #334155; margin-bottom: 2px; }
            .sign-sub { font-size: 9px; color: #64748b; }
            .sign-space { height: 58px; display: flex; align-items: flex-end; justify-content: center; padding-bottom: 4px; }
            .sign-stamp { font-size: 9px; color: #16a34a; border: 1px dashed #16a34a; padding: 2px 8px; border-radius: 4px; font-weight: 700; }
            .sign-name { font-weight: 700; border-top: 1px solid #334155; padding-top: 4px; margin-top: 2px; font-size: 10.5px; }
            @media print {
                body { background: #fff; padding: 0; }
                .no-print { display: none !important; }
                .sheet { border: 1px solid #000; box-shadow: none; padding: 14px; }
            }
        </style>
    </head>
    <body>
        <div class="toolbar no-print">
            <div>
                <strong style="color:#0958d9;">Preview Bukti Penerimaan Barang (Framas Warehouse)</strong>
                <span style="font-size:10px; color:#64748b; margin-left:8px;">No: <?= htmlspecialchars($bpbNo) ?></span>
            </div>
            <button type="button" class="btn-print" onclick="window.print()">Cetak Dokumen (Ctrl + P)</button>
        </div>

        <div class="sheet">
            <table class="hdr-top">
                <tr>
                    <td style="width:60%; padding-bottom:10px; vertical-align:middle;">
                        <div style="display:flex; align-items:center; gap:12px;">
                            <img src="<?= htmlspecialchars($cmpLogo) ?>" alt="Logo" style="max-height:46px; max-width:110px; object-fit:contain;" onerror="this.style.display='none'">
                            <div>
                                <div style="font-size:13.5px; font-weight:800; text-transform:uppercase;"><?= htmlspecialchars($cmpName) ?></div>
                                <div style="font-size:9.5px; color:#475569;"><?= nl2br(htmlspecialchars($cmpAddr)) ?></div>
                                <div style="font-size:9px; color:#475569;">NPWP: <strong><?= htmlspecialchars($cmpNpwp) ?></strong> | NIB: <strong><?= htmlspecialchars($cmpNib) ?></strong></div>
                            </div>
                        </div>
                    </td>
                    <td style="width:40%; text-align:right; padding-bottom:10px; vertical-align:middle;">
                        <div class="doc-title">BUKTI PENERIMAAN BARANG</div>
                        <div class="doc-no">NO: <?= htmlspecialchars($bpbNo) ?></div>
                        <div class="doc-badge"><?= htmlspecialchars($sourceBadgeText) ?></div>
                    </td>
                </tr>
            </table>

            <table class="info-grid">
                <tr>
                    <th style="width:50%;">INFORMASI SUPPLIER &amp; DOKUMEN PENGIRIMAN</th>
                    <th style="width:50%;">REFERENSI PABEAN (CEISA 4.0) &amp; PENERIMAAN</th>
                </tr>
                <tr>
                    <td>
                        <div class="kv-row"><span>Supplier / Pengirim:</span><strong><?= htmlspecialchars($supplier) ?></strong></div>
                        <div class="kv-row"><span>SJ / Inv. Supplier:</span><strong><?= htmlspecialchars($sjSup ?: '-') ?></strong></div>
                        <?php if ($invSup && $invSup !== $sjSup): ?>
                        <div class="kv-row"><span>Invoice Supplier:</span><span><?= htmlspecialchars($invSup) ?></span></div>
                        <?php endif; ?>
                        <div class="kv-row"><span>No. PO Acuan:</span><strong><?= htmlspecialchars($poNo ?: '-') ?></strong></div>
                    </td>
                    <td>
                        <div class="kv-row"><span>Tanggal Diterima:</span><strong><?= htmlspecialchars(!empty($tglTerima) ? date('d F Y', strtotime($tglTerima)) : '-') ?></strong></div>
                        <div class="kv-row"><span>Dokumen Pabean:</span><strong>BC <?= htmlspecialchars($kodeBc) ?> (No. Daftar: <?= htmlspecialchars($noDaftar) ?>)</strong></div>
                        <div class="kv-row"><span>Tanggal Daftar:</span><span><?= htmlspecialchars($tglDaftar ?: '-') ?></span></div>
                        <div class="kv-row"><span>Nomor Pengajuan:</span><code style="font-size:9.5px;"><?= htmlspecialchars($aju) ?></code></div>
                    </td>
                </tr>
            </table>

            <table class="items">
                <thead>
                    <tr>
                        <th style="width:28px;">#</th>
                        <th style="width:140px;">Kode Barang (Master)</th>
                        <th>Uraian Barang</th>
                        <th style="width:48px;">Sat</th>
                        <th style="width:76px;">Qty Dok</th>
                        <th style="width:76px;">Qty Aktual</th>
                        <th style="width:65px;">Status</th>
                        <th style="width:95px;">Klasifikasi</th>
                        <th style="width:110px;">Catatan</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $totDok = 0; $totAkt = 0;
                    foreach ($items as $idx => $it):
                        $qd = (float)$it['qty_dokumen'];
                        $qa = (float)$it['qty_aktual'];
                        $totDok += $qd;
                        $totAkt += $qa;
                        $diff = $qa - $qd;
                        $isOk = abs($diff) < 0.0001;
                    ?>
                    <tr>
                        <td class="center"><?= $idx + 1 ?></td>
                        <td style="font-family:monospace;">
                            <strong><?= htmlspecialchars($it['kode_barang_master'] ?: $it['kode_barang_ceisa']) ?></strong>
                            <?php if (!empty($it['kode_barang_ceisa']) && $it['kode_barang_ceisa'] !== $it['kode_barang_master']): ?>
                                <br><span style="font-size:8.5px; color:#64748b;">CEISA: <?= htmlspecialchars($it['kode_barang_ceisa']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($it['uraian']) ?></td>
                        <td class="center"><?= htmlspecialchars($it['satuan']) ?></td>
                        <td class="num"><?= number_format($qd, 2, '.', ',') ?></td>
                        <td class="num"><strong><?= number_format($qa, 2, '.', ',') ?></strong></td>
                        <td class="center"><?= $isOk ? '<span style="color:#16a34a;font-weight:700;">Sesuai</span>' : '<span style="color:#dc2626;font-weight:700;">' . ($diff > 0 ? '+' : '') . number_format($diff, 2) . '</span>' ?></td>
                        <td class="center"><?= htmlspecialchars($it['klas'] ?: 'Raw Materials') ?></td>
                        <td><?= htmlspecialchars($it['memo'] ?: '-') ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr style="background:#f1f5f9; font-weight:700;">
                        <td colspan="4" class="num">TOTAL KUANTITAS:</td>
                        <td class="num"><?= number_format($totDok, 2, '.', ',') ?></td>
                        <td class="num"><?= number_format($totAkt, 2, '.', ',') ?></td>
                        <td colspan="3"></td>
                    </tr>
                </tbody>
            </table>

            <div class="note-box">
                <strong>Catatan Penerimaan:</strong> <?= nl2br(htmlspecialchars($noteHdr)) ?>
            </div>

            <div class="sign-grid">
                <div class="sign-card">
                    <div class="sign-role">Diserahkan Oleh,</div>
                    <div class="sign-sub">Pengirim / Driver Ekspedisi</div>
                    <div class="sign-space"></div>
                    <div class="sign-name">( .......................................... )</div>
                </div>
                <div class="sign-card" style="border-color:#0958d9; background:#f8fbff;">
                    <div class="sign-role" style="color:#0958d9;">Diterima Oleh (Penerima Barang),</div>
                    <div class="sign-sub"><?= htmlspecialchars($penerimaSec !== '' ? $penerimaSec : 'Warehouse Receiving PIC') ?> &bull; <?= htmlspecialchars(!empty($tglTerima) ? date('d/m/Y', strtotime($tglTerima)) : date('d/m/Y')) ?></div>
                    <div class="sign-space">
                        <span class="sign-stamp">RECEIVED FISIK OK</span>
                    </div>
                    <div class="sign-name"><?= htmlspecialchars($penerima !== '' ? $penerima : '( .......................................... )') ?></div>
                </div>
                <div class="sign-card">
                    <div class="sign-role">Disetujui Oleh (Approval),</div>
                    <div class="sign-sub">Supervisor / Head of Warehouse</div>
                    <div class="sign-space">
                        <?php if ($approval !== ''): ?>
                        <span class="sign-stamp" style="color:#0958d9; border-color:#0958d9;">APPROVED</span>
                        <?php endif; ?>
                    </div>
                    <div class="sign-name"><?= htmlspecialchars($approval !== '' ? $approval : '( .......................................... )') ?></div>
                </div>
            </div>
        </div>
    </body>
    </html>
    <?php
}
