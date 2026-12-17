<?php
/**
 * CEISA 4.0 - ERP Hub: Mutasi Produksi (stock_transfer.php)
 * Porting Resmi dari PowerBuilder TPB-ERP: w_issue.srw, bc_issue_hdr2.srd, bc_issue_dtl.srd, d_mutasi_prod_data.srd, d_issue_aju.srd
 * Style: Ant Design Enterprise Compact Desktop ERP (9.5px, Poppins, Dark/Light Mode)
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/koneksi.php';

$isAdmin = !empty($_SESSION['is_admin']) || (isset($_GET['is_admin']) && $_GET['is_admin'] === '1');
$sessionUserId = strtolower(trim((string)($_SESSION['user_id'] ?? '')));
$sessionUser = trim((string)($_SESSION['user_name'] ?? ($_SESSION['user_id'] ?? ($_SESSION['user'] ?? 'SYSTEM'))));
if ($sessionUser === '') {
    $sessionUser = 'SYSTEM';
}
$savedStDept = function_exists('ceisa_get_user_last_dept') ? ceisa_get_user_last_dept($koneksi, $sessionUserId, 'stock_transfer') : '';
$sessionCmpId = $_SESSION['company_cmp_id'] ?? ($_SESSION['cmp_id'] ?? '');
$reqCmp = trim($_GET['cmp_id'] ?? $sessionCmpId);
if (empty($reqCmp) || $reqCmp === 'rmb') {
    $firstCmpRes = $koneksi->query("SELECT cmp_id, cmp_name, logo, alamat, npwp FROM bc_ceisa_company WHERE cmp_id NOT IN ('SYSTEM','*') ORDER BY FIELD(cmp_id, 'FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'), cmp_id ASC LIMIT 1");
    if ($firstCmpRes && $fcRow = $firstCmpRes->fetch_assoc()) {
        $reqCmp = $fcRow['cmp_id'];
    } else {
        $reqCmp = 'FRM-1';
    }
}

$escReq = $koneksi->real_escape_string($reqCmp);
$compRes = $koneksi->query("SELECT cmp_id, cmp_name, logo, alamat, npwp FROM bc_ceisa_company WHERE cmp_id = '$escReq' OR LOWER(subdomain) = LOWER('$escReq') LIMIT 1");
if ($compRes && $rowComp = $compRes->fetch_assoc()) {
    $cmp_id = $rowComp['cmp_id'];
    $companyInfo = [
        'cmp_id'   => $rowComp['cmp_id'],
        'cmp_name' => $rowComp['cmp_name'] ?: 'PT FRAMAS INDONESIA',
        'logo'     => $rowComp['logo'] ?: '/assets/logo.png',
        'alamat'   => $rowComp['alamat'] ?: '',
        'npwp'     => $rowComp['npwp'] ?: ''
    ];
} else {
    $cmp_id = $reqCmp;
    $companyInfo = [
        'cmp_id'   => $cmp_id,
        'cmp_name' => 'PT FRAMAS INDONESIA',
        'logo'     => '/assets/logo.png',
        'alamat'   => '',
        'npwp'     => ''
    ];
}

if (!empty($cmp_id) && $cmp_id !== 'ALL' && function_exists('ceisa_switch_company_db')) {
    ceisa_switch_company_db($cmp_id);
}

// 12 Mode Standar Modul Issue (Mengadopsi w_issue.srw rb_1 s/d rb_12)
$issueModes = [
    'BB-OUT' => [
        'code' => 'BB-OUT',
        'title' => 'Pengeluaran Bahan Baku ke Produksi',
        'transaksi' => 'PENGELUARAN',
        'klas' => 'Raw Materials',
        'ab' => 'B',
        'dept_filter' => 'prod',
        'desc' => 'Pengeluaran Bahan Baku (Raw Materials) ke Line Produksi'
    ],
    'BB-RETUR' => [
        'code' => 'BB-RETUR',
        'title' => 'Retur Bahan Baku dari Produksi',
        'transaksi' => 'PENERIMAAN',
        'klas' => 'Raw Materials',
        'ab' => 'A',
        'dept_filter' => 'prod',
        'desc' => 'Pengembalian Sisa Bahan Baku dari Produksi ke Gudang'
    ],
    'WIP-IN' => [
        'code' => 'WIP-IN',
        'title' => 'Pemasukan WIP dari Produksi',
        'transaksi' => 'PENERIMAAN',
        'klas' => 'Work In Progress',
        'ab' => 'A',
        'dept_filter' => 'wip',
        'desc' => 'Penerimaan Hasil Proses Barang Dalam Proses (WIP)'
    ],
    'WIP-OUT' => [
        'code' => 'WIP-OUT',
        'title' => 'Pengeluaran WIP ke Produksi',
        'transaksi' => 'PENGELUARAN',
        'klas' => 'Work In Progress',
        'ab' => 'B',
        'dept_filter' => 'wip',
        'desc' => 'Pengeluaran Barang Dalam Proses (WIP) ke Tahap Selanjutnya'
    ],
    'BJ-IN' => [
        'code' => 'BJ-IN',
        'title' => 'Entri Hasil Produksi (Barang Jadi Masuk)',
        'transaksi' => 'PENERIMAAN',
        'klas' => 'Finished Goods',
        'ab' => 'A',
        'dept_filter' => 'fg',
        'desc' => 'Penerimaan Hasil Produksi Barang Jadi ke Gudang FG'
    ],
    'BJ-RETUR' => [
        'code' => 'BJ-RETUR',
        'title' => 'Retur Barang Jadi ke Produksi',
        'transaksi' => 'PENGELUARAN',
        'klas' => 'Finished Goods',
        'ab' => 'B',
        'dept_filter' => 'fg',
        'desc' => 'Pengembalian Barang Jadi ke Bagian Produksi'
    ],
    'SCRAP-IN' => [
        'code' => 'SCRAP-IN',
        'title' => 'Tambah Scrap / Sisa Produksi',
        'transaksi' => 'PENERIMAAN',
        'klas' => 'Wastes',
        'ab' => 'A',
        'dept_filter' => 'scrap',
        'desc' => 'Pencatatan Limbah / Scrap Hasil Produksi'
    ],
    'SCRAP-OUT' => [
        'code' => 'SCRAP-OUT',
        'title' => 'Pengeluaran / Re-Use Scrap ke Produksi',
        'transaksi' => 'PENGELUARAN',
        'klas' => 'Wastes',
        'ab' => 'B',
        'dept_filter' => 'scrap',
        'desc' => 'Pengeluaran Scrap untuk Dipakai Ulang / Dijual'
    ],
    'SP-OUT' => [
        'code' => 'SP-OUT',
        'title' => 'Issue Sparepart ke Departemen',
        'transaksi' => 'PENGELUARAN',
        'klas' => 'Sparepart',
        'ab' => 'B',
        'dept_filter' => 'cons',
        'desc' => 'Pengeluaran Sparepart / Suku Cadang (Mold, Mesin, Robot)'
    ],
    'SP-RETUR' => [
        'code' => 'SP-RETUR',
        'title' => 'Retur Sparepart',
        'transaksi' => 'PENERIMAAN',
        'klas' => 'Sparepart',
        'ab' => 'A',
        'dept_filter' => 'cons',
        'desc' => 'Pengembalian Sparepart / Suku Cadang'
    ],
    'TOOLS-OUT' => [
        'code' => 'TOOLS-OUT',
        'title' => 'Issue Tools ke Departemen',
        'transaksi' => 'PENGELUARAN',
        'klas' => 'Tools',
        'ab' => 'B',
        'dept_filter' => '',
        'desc' => 'Pengeluaran Perkakas / Tools ke Departemen'
    ],
    'TOOLS-RETUR' => [
        'code' => 'TOOLS-RETUR',
        'title' => 'Retur Tools',
        'transaksi' => 'PENERIMAAN',
        'klas' => 'Tools',
        'ab' => 'A',
        'dept_filter' => '',
        'desc' => 'Pengembalian Perkakas / Tools ke Gudang'
    ],
    'MOLD-OUT' => [
        'code' => 'MOLD-OUT',
        'title' => 'DISAMBLE MOLD',
        'transaksi' => 'PENGELUARAN',
        'klas' => 'Mold',
        'ab' => 'B',
        'dept_filter' => 'mold',
        'desc' => 'DISAMBLE MOLD — Pengeluaran / Pembongkaran Cetakan Mold'
    ],
    'MOLD-IN' => [
        'code' => 'MOLD-IN',
        'title' => 'InHouse Mold',
        'transaksi' => 'PENERIMAAN',
        'klas' => 'Mold',
        'ab' => 'A',
        'dept_filter' => 'mold',
        'desc' => 'InHouse Mold — Penerimaan / Masuk Cetakan Mold ke Gudang'
    ],
    'MOLD-RETUR' => [
        'code' => 'MOLD-IN',
        'title' => 'InHouse Mold',
        'transaksi' => 'PENERIMAAN',
        'klas' => 'Mold',
        'ab' => 'A',
        'dept_filter' => 'mold',
        'desc' => 'InHouse Mold — Penerimaan / Masuk Cetakan Mold ke Gudang'
    ],
    'ROBOT-OUT' => [
        'code' => 'ROBOT-OUT',
        'title' => 'DISAMBLE ROBOT',
        'transaksi' => 'PENGELUARAN',
        'klas' => 'Robot',
        'ab' => 'B',
        'dept_filter' => 'robot',
        'desc' => 'DISAMBLE ROBOT — Pengeluaran / Pembongkaran Robot Capital Goods'
    ],
    'ROBOT-IN' => [
        'code' => 'ROBOT-IN',
        'title' => 'Assembly Robot',
        'transaksi' => 'PENERIMAAN',
        'klas' => 'Robot',
        'ab' => 'A',
        'dept_filter' => 'robot',
        'desc' => 'Assembly Robot — Penerimaan / Perakitan Robot Capital Goods'
    ]
];

// Helper Hitung Stok Realtime Mengadopsi f_stok2.srf PowerBuilder
function get_stok_material($koneksi, $kode_barang, $tgl = null, $cmp_id = '') {
    if (!$tgl) $tgl = date('Y-m-d');
    $yy = substr($tgl, 0, 4);
    $escKode = $koneksi->real_escape_string($kode_barang);
    $escTgl  = $koneksi->real_escape_string($tgl);
    $escCmp  = $koneksi->real_escape_string($cmp_id);
    $cmp1ab2 = !empty($escCmp) ? " AND (cmp_id = '$escCmp' OR cmp_id = '') " : "";
    $cmpIssue = !empty($escCmp) ? " AND (ni.cmp_id = '$escCmp' OR ni.cmp_id = '') " : "";

    $sql = "SELECT COALESCE(SUM(stok), 0) AS current_stok FROM (
        SELECT SUM(CASE WHEN ab = 'A' THEN QTY_AKTUAL ELSE QTY_AKTUAL * -1 END) AS stok
        FROM bc_1ab2
        WHERE SUBSTR(DATE_FORMAT(tgl_proses, '%Y-%m'), 1, 4) = '$yy' 
          AND kode_barang = '$escKode'
          AND tgl_proses <= '$escTgl'
          $cmp1ab2
        UNION ALL
        SELECT stok_awal AS stok
        FROM bc_so0
        WHERE tahun = '$yy' AND kode_barang = '$escKode'
        UNION ALL
        SELECT SUM(CASE WHEN ni.ab = 'A' THEN na.qty ELSE na.qty * -1 END) AS stok
        FROM bc_issue_hdr ni
        JOIN bc_issue_dtl na ON ni.id = na.id_hdr
        WHERE (ni.iscancel IS NULL OR ni.iscancel <> 'Y')
          AND SUBSTR(ni.tgl, 1, 4) = '$yy'
          AND na.kode_barang = '$escKode'
          AND ni.tgl <= '$escTgl'
          $cmpIssue
    ) xx";

    $res = @$koneksi->query($sql);
    if ($res && $row = $res->fetch_assoc()) {
        return floatval($row['current_stok']);
    }
    return 0;
}

// Helper Penomoran Otomatis Mengadopsi f_genurut PowerBuilder
function get_next_issue_number($koneksi, $cmp_id, $modul, $ab) {
    $yy = date('y');
    $prefix = ($ab === 'A') ? 'RCV' . $yy . '-' : 'ST' . $yy . '-';
    $escCmp = $koneksi->real_escape_string($cmp_id);
    
    // Cek nomor terakhir di bc_issue_hdr
    $res = $koneksi->query("SELECT no_bukti FROM bc_issue_hdr WHERE cmp_id = '$escCmp' AND no_bukti LIKE '{$prefix}%' ORDER BY no_bukti DESC LIMIT 1");
    if ($res && $row = $res->fetch_assoc()) {
        $last = $row['no_bukti'];
        if (preg_match('/(\d+)$/', $last, $m)) {
            $num = intval($m[1]) + 1;
            return preg_replace('/(\d+)$/', str_pad($num, max(4, strlen($m[1])), '0', STR_PAD_LEFT), $last);
        }
    }
    return $prefix . '0001';
}

// =========================================================================
// HELPERS: PROJECT BOM ASSEMBLY (1-KLIK & BERTAHAP KE bc_issue_hdr/dtl)
// =========================================================================
function ensureProjectBomSchema($koneksi) {
    static $done = false;
    if ($done) return;
    $done = true;

    $checkHdr = @$koneksi->query("SHOW COLUMNS FROM bc_wo_hdr LIKE 'target_kode'");
    if ($checkHdr && $checkHdr->num_rows === 0) {
        @$koneksi->query("ALTER TABLE bc_wo_hdr
            ADD COLUMN target_kode VARCHAR(60) NULL,
            ADD COLUMN target_qty DECIMAL(12,4) NOT NULL DEFAULT 1,
            ADD COLUMN target_klas VARCHAR(40) NULL,
            ADD COLUMN target_modul VARCHAR(20) NULL,
            ADD COLUMN completed_no_bukti VARCHAR(50) NULL,
            ADD COLUMN completed_id_hdr VARCHAR(50) NULL");
    }

    $checkDtl = @$koneksi->query("SHOW COLUMNS FROM bc_wo_dtl LIKE 'klas'");
    if ($checkDtl && $checkDtl->num_rows === 0) {
        @$koneksi->query("ALTER TABLE bc_wo_dtl
            ADD COLUMN klas VARCHAR(40) NULL,
            ADD COLUMN harga DECIMAL(18,2) NOT NULL DEFAULT 0");
    }
}

function projectResolveTargetMode($targetKlas) {
    $k = strtolower(trim((string)$targetKlas));
    if (strpos($k, 'robot') !== false) {
        return ['modul' => 'ROBOT-IN', 'klas' => 'Robot', 'prefix' => 'PRJ-R'];
    }
    if (strpos($k, 'mold') !== false || strpos($k, 'mould') !== false) {
        return ['modul' => 'MOLD-IN', 'klas' => 'Mold', 'prefix' => 'PRJ-M'];
    }
    if (strpos($k, 'finished') !== false || $k === 'bj') {
        return ['modul' => 'BJ-IN', 'klas' => 'Finished Goods', 'prefix' => 'PRJ-FG'];
    }
    if (strpos($k, 'wip') !== false || strpos($k, 'work in progress') !== false) {
        return ['modul' => 'WIP-IN', 'klas' => 'Work In Progress', 'prefix' => 'PRJ-W'];
    }
    if (strpos($k, 'tool') !== false) {
        return ['modul' => 'TOOLS-RETUR', 'klas' => 'Tools', 'prefix' => 'PRJ-T'];
    }
    if (strpos($k, 'spare') !== false) {
        return ['modul' => 'SP-RETUR', 'klas' => 'Sparepart', 'prefix' => 'PRJ-S'];
    }
    return ['modul' => 'MOLD-IN', 'klas' => ($targetKlas ?: 'Mold'), 'prefix' => 'PRJ-P'];
}

function generateNextProjectNo($koneksi, $cmp_id, $prefix = 'PRJ-M') {
    $yymm = date('ym');
    $fullPrefix = $prefix . $yymm . '-';
    $escCmp = $koneksi->real_escape_string($cmp_id);
    $escPre = $koneksi->real_escape_string($fullPrefix);
    $res = @$koneksi->query("SELECT wo_no FROM bc_wo_hdr
        WHERE (cmp_id = '$escCmp' OR cmp_id = '') AND wo_no LIKE '{$escPre}%'
        ORDER BY wo_no DESC LIMIT 1");
    if ($res && $row = $res->fetch_assoc()) {
        if (preg_match('/(\d+)$/', $row['wo_no'], $m)) {
            $next = intval($m[1]) + 1;
            return $fullPrefix . str_pad($next, max(3, strlen($m[1])), '0', STR_PAD_LEFT);
        }
    }
    return $fullPrefix . '001';
}

/**
 * Insert grouped issue/receipt docs into bc_issue_hdr & bc_issue_dtl.
 * When AB='B' and $explicitKlas='', splits rows by each item's bc_material.KLAS.
 */
function insertProjectIssueDocs($koneksi, $cmp_id, $sessionUser, $tgl, $dept, $ab, $woNo, $targetKode, $pic, $baseNote, $items, $bypassStock = true, $explicitKlas = '') {
    $escCmp = $koneksi->real_escape_string($cmp_id);
    $ab = strtoupper(trim($ab)) === 'A' ? 'A' : 'B';

    // Lookup KLAS & UNIT_PRICE from bc_material when needed
    $matMeta = [];
    $kodeList = [];
    foreach ($items as $it) {
        $k = trim((string)($it['kode_barang'] ?? ''));
        if ($k !== '' && floatval($it['qty'] ?? 0) > 0) {
            $kodeList[] = "'" . $koneksi->real_escape_string($k) . "'";
        }
    }
    if (empty($kodeList)) {
        throw new Exception('Tidak ada item barang dengan qty > 0 untuk diproses.');
    }
    $resMat = $koneksi->query("SELECT KODE_BARANG, URAIAN, KODE_SATUAN, KLAS, UNIT_PRICE, hpp
        FROM bc_material WHERE (cmp_id = '$escCmp' OR cmp_id = '') AND KODE_BARANG IN (" . implode(',', array_unique($kodeList)) . ")");
    if ($resMat) {
        while ($mr = $resMat->fetch_assoc()) {
            $matMeta[$mr['KODE_BARANG']] = $mr;
        }
    }

    // Validasi stok untuk AB='B' jika bypassStock = false
    if ($ab === 'B' && !$bypassStock) {
        foreach ($items as $it) {
            $kd  = trim((string)($it['kode_barang'] ?? ''));
            $qty = floatval($it['qty'] ?? 0);
            if ($kd !== '' && $qty > 0) {
                $curStok = get_stok_material($koneksi, $kd, $tgl, $cmp_id);
                if ($qty > $curStok) {
                    throw new Exception("Validasi Stok Gagal: Qty keluar '$kd' ($qty) melebihi stok tersedia ($curStok). Centang 'Abaikan Cek Stok' untuk melanjutkan.");
                }
            }
        }
    }

    // Kelompokkan per KLAS
    $groups = [];
    foreach ($items as $it) {
        $kd  = trim((string)($it['kode_barang'] ?? ''));
        $qty = floatval($it['qty'] ?? 0);
        if ($kd === '' || $qty <= 0) continue;

        $meta = $matMeta[$kd] ?? null;
        $klas = $explicitKlas !== '' ? $explicitKlas : (trim((string)($it['klas'] ?? '')) ?: ($meta['KLAS'] ?? 'Raw Materials'));
        $nm   = trim((string)($it['nama_barang'] ?? '')) ?: ($meta['URAIAN'] ?? $kd);
        $sat  = trim((string)($it['sat'] ?? '')) ?: ($meta['KODE_SATUAN'] ?? 'PCE');
        $hrg  = floatval($it['harga'] ?? 0);
        if ($hrg <= 0 && $meta) {
            $hrg = floatval($meta['hpp'] ?: ($meta['UNIT_PRICE'] ?: 0));
        }

        if (!isset($groups[$klas])) $groups[$klas] = [];
        $groups[$klas][] = [
            'kode_barang' => $kd,
            'nama_barang' => $nm,
            'sat'         => substr($sat ?: 'PCE', 0, 5),
            'qty'         => $qty,
            'harga'       => $hrg,
            'note'        => trim((string)($it['note'] ?? ''))
        ];
    }

    $createdDocs = [];
    $safeTgl  = $koneksi->real_escape_string(substr($tgl, 0, 10));
    $safeDept = $koneksi->real_escape_string(substr($dept ?: 'Production', 0, 50));
    $safePic  = $koneksi->real_escape_string(substr($pic ?: $sessionUser, 0, 30));
    $safeUser = $koneksi->real_escape_string(substr($sessionUser, 0, 30));
    $safeWo   = $koneksi->real_escape_string(substr($woNo, 0, 20));
    $safeFg   = $koneksi->real_escape_string(substr($targetKode, 0, 30));

    foreach ($groups as $grpKlas => $grpItems) {
        $noBukti = get_next_issue_number($koneksi, $cmp_id, '', $ab);
        $hdrId   = 'ISS-' . date('YmdHis') . '-' . strtoupper(substr(md5(uniqid((string)mt_rand(), true)), 0, 6));
        $escNo   = $koneksi->real_escape_string($noBukti);
        $escId   = $koneksi->real_escape_string($hdrId);
        $escKlas = $koneksi->real_escape_string(substr($grpKlas, 0, 30));
        $escNote = $koneksi->real_escape_string(substr($baseNote, 0, 255));

        $insHdr = "INSERT INTO bc_issue_hdr
            (id, cmp_id, tgl, no_bukti, dept, AB, klas, pic, setby, iscancel, wo_no, fg, note)
            VALUES
            ('$escId', '$escCmp', '$safeTgl', '$escNo', '$safeDept', '$ab', '$escKlas', '$safePic', '$safeUser', 'N', '$safeWo', '$safeFg', '$escNote')";
        if (!$koneksi->query($insHdr)) {
            throw new Exception("Gagal insert bc_issue_hdr ($grpKlas): " . $koneksi->error);
        }

        $seq = 1;
        $grpCost = 0;
        foreach ($grpItems as $gi) {
            $dtlId  = 'ISD-' . date('YmdHis') . '-' . $seq . '-' . strtoupper(substr(md5(uniqid((string)mt_rand(), true)), 0, 4));
            $escKd  = $koneksi->real_escape_string(substr($gi['kode_barang'], 0, 100));
            $escNm  = $koneksi->real_escape_string(substr($gi['nama_barang'], 0, 200));
            $escSat = $koneksi->real_escape_string($gi['sat']);
            $qty    = floatval($gi['qty']);
            $hrg    = floatval($gi['harga']);
            $escNt  = $koneksi->real_escape_string(substr($gi['note'] ?: "Project $woNo", 0, 60));

            $insDtl = "INSERT INTO bc_issue_dtl
                (id, id_hdr, cmp_id, kode_barang, nama_barang, qty, sat, note, wo, setby, seq, harga)
                VALUES
                ('$dtlId', '$escId', '$escCmp', '$escKd', '$escNm', $qty, '$escSat', '$escNt', '$safeWo', '$safeUser', $seq, $hrg)";
            if (!$koneksi->query($insDtl)) {
                throw new Exception("Gagal insert bc_issue_dtl ($escKd): " . $koneksi->error);
            }
            $grpCost += ($qty * $hrg);
            $seq++;
        }

        @$koneksi->query("INSERT INTO bc_ref_urut (cmp_id, kolom, lastno, keterangan)
            VALUES ('$escCmp', 'IS', '$escNo', 'Nomor Terakhir Issue/Mutasi')
            ON DUPLICATE KEY UPDATE lastno = '$escNo'");

        $createdDocs[] = [
            'id'          => $hdrId,
            'no_bukti'    => $noBukti,
            'ab'          => $ab,
            'klas'        => $grpKlas,
            'items_count' => $seq - 1,
            'total_cost'  => round($grpCost, 2)
        ];
    }

    return $createdDocs;
}

$action = $_REQUEST['action'] ?? '';

// =========================================================================
// BACKEND AJAX ACTIONS
// =========================================================================

// 0. AJAX: SIMPAN PREFERENSI DEPARTEMEN TERAKHIR USER (PERMANEN LINTAS SESI & LOGOUT)
if ($action === 'save_last_dept') {
    header('Content-Type: application/json; charset=utf-8');
    $deptVal = trim((string)($_REQUEST['dept'] ?? ''));
    if (function_exists('ceisa_set_user_last_dept')) {
        ceisa_set_user_last_dept($koneksi, $sessionUserId, $deptVal, 'stock_transfer');
    }
    echo json_encode(['status' => 'OK', 'dept' => $deptVal]);
    exit;
}

// 1. AJAX: GENERATE NEXT NO BUKTI
if ($action === 'get_next_no') {
    header('Content-Type: application/json; charset=utf-8');
    $modul = trim($_GET['modul'] ?? 'BB-OUT');
    $ab    = strtoupper(trim($_GET['ab'] ?? 'B'));
    $nextNo = get_next_issue_number($koneksi, $cmp_id, $modul, $ab);
    echo json_encode(['status' => 'OK', 'next_no' => $nextNo]);
    exit;
}

// 2. AJAX: CEK STOK REALTIME MATERIAL
if ($action === 'get_stock') {
    header('Content-Type: application/json; charset=utf-8');
    $kode = trim($_GET['kode_barang'] ?? '');
    $tgl  = trim($_GET['tgl'] ?? date('Y-m-d'));
    $stok = get_stok_material($koneksi, $kode, $tgl, $cmp_id);
    echo json_encode(['status' => 'OK', 'kode_barang' => $kode, 'stok' => $stok]);
    exit;
}

// 3. AJAX: PENCARIAN MASTER BARANG (AUTOCOMPLETE / MODAL PICKER)
if ($action === 'search_material') {
    header('Content-Type: application/json; charset=utf-8');
    $q              = trim($_GET['q'] ?? '');
    $klas           = trim($_GET['klas'] ?? '');
    $deptFilter     = trim($_GET['dept'] ?? '');
    $includeNonAktif = (trim($_GET['include_nonaktif'] ?? '0') === '1');
    $escCmp         = $koneksi->real_escape_string($cmp_id);

    $where = ["(cmp_id = '$escCmp' OR cmp_id = '')"];
    if (!$includeNonAktif) {
        $where[] = "(AKTIF IS NULL OR TRIM(AKTIF) = '' OR UPPER(TRIM(AKTIF)) <> 'N')";
    }
    if (!empty($klas) && strtoupper($klas) !== 'ALL' && $klas !== '*') {
        $escK = $koneksi->real_escape_string($klas);
        if (strtolower($klas) === 'mold') {
            $where[] = "(KLAS = '$escK' OR KLAS LIKE '%Mold%' OR KLAS LIKE '%Mould%')";
        } elseif (strtolower($klas) === 'robot') {
            $where[] = "(KLAS = '$escK' OR KLAS LIKE '%Robot%')";
        } else {
            $where[] = "KLAS = '$escK'";
        }
    }
    if ($deptFilter !== '' && strtoupper($deptFilter) !== 'ALL') {
        if ($deptFilter === '__EMPTY__') {
            $where[] = "((LOKASI IS NULL OR TRIM(LOKASI) = '' OR TRIM(LOKASI) = '-') AND (DEPT IS NULL OR TRIM(DEPT) = '' OR TRIM(DEPT) = '-'))";
        } else {
            $escD = $koneksi->real_escape_string($deptFilter);
            $where[] = "(LOKASI = '$escD' OR LOKASI LIKE '%$escD%' OR DEPT = '$escD')";
        }
    }
    if (!empty($q)) {
        $escQ = $koneksi->real_escape_string($q);
        $where[] = "(KODE_BARANG LIKE '%$escQ%' OR URAIAN LIKE '%$escQ%' OR POS_TARIF LIKE '%$escQ%')";
    }
    $whereSql = implode(' AND ', $where);

    $sql = "SELECT KODE_BARANG, URAIAN, KODE_SATUAN, KLAS, UNIT_PRICE, POS_TARIF, GUDANG,
                   IFNULL(NULLIF(TRIM(LOKASI), ''), IFNULL(NULLIF(TRIM(DEPT), ''), '')) AS dept_name
            FROM bc_material 
            WHERE $whereSql 
            ORDER BY KODE_BARANG ASC 
            LIMIT 100";
    $res = $koneksi->query($sql);
    $items = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $items[] = [
                'kode_barang' => $r['KODE_BARANG'],
                'nama_barang' => $r['URAIAN'],
                'satuan'      => $r['KODE_SATUAN'] ?: 'PCE',
                'klas'        => $r['KLAS'],
                'dept'        => $r['dept_name'] ?: '',
                'harga'       => floatval($r['UNIT_PRICE'] ?: 0),
                'hs_code'     => $r['POS_TARIF'] ?: ''
            ];
        }
    }
    echo json_encode(['status' => 'OK', 'items' => $items, 'count' => count($items)]);
    exit;
}

// 3b. AJAX: BATCH LOOKUP MATERIAL UNTUK CLIPBOARD EXCEL (F3) - w_issue.srw stok_urgent
if ($action === 'lookup_materials_batch') {
    header('Content-Type: application/json; charset=utf-8');
    $escCmp = $koneksi->real_escape_string($cmp_id);
    $tgl = trim($_POST['tgl'] ?? date('Y-m-d'));
    $itemsJson = $_POST['items'] ?? '[]';
    $rawItems = json_decode($itemsJson, true);
    if (!is_array($rawItems) || empty($rawItems)) {
        echo json_encode(['status' => 'OK', 'items' => []]);
        exit;
    }

    $kodeList = [];
    foreach ($rawItems as $ri) {
        $k = trim($ri['kode_barang'] ?? '');
        if ($k !== '') {
            $kodeList[$k] = true;
        }
    }

    if (empty($kodeList)) {
        echo json_encode(['status' => 'OK', 'items' => []]);
        exit;
    }

    $escapedKodes = [];
    foreach (array_keys($kodeList) as $k) {
        $escapedKodes[] = "'" . $koneksi->real_escape_string($k) . "'";
    }

    $sqlMat = "SELECT KODE_BARANG, URAIAN, KODE_SATUAN, KLAS, UNIT_PRICE, POS_TARIF 
               FROM bc_material 
               WHERE (cmp_id = '$escCmp' OR cmp_id = '') 
                 AND KODE_BARANG IN (" . implode(',', $escapedKodes) . ")";
    $resMat = $koneksi->query($sqlMat);
    $matMap = [];
    if ($resMat) {
        while ($r = $resMat->fetch_assoc()) {
            $matMap[$r['KODE_BARANG']] = [
                'nama_barang' => $r['URAIAN'],
                'satuan'      => $r['KODE_SATUAN'] ?: 'PCE',
                'klas'        => $r['KLAS'],
                'harga'       => floatval($r['UNIT_PRICE'] ?: 0),
                'hs_code'     => $r['POS_TARIF'] ?: ''
            ];
        }
    }

    $stockCache = [];
    $result = [];
    foreach ($rawItems as $ri) {
        $k = trim($ri['kode_barang'] ?? '');
        if ($k === '') continue;
        $qty = floatval($ri['qty'] ?? 1);
        if ($qty <= 0) $qty = 1;

        $mat = $matMap[$k] ?? null;
        if (!isset($stockCache[$k])) {
            $stockCache[$k] = get_stok_material($koneksi, $k, $tgl, $cmp_id);
        }

        $result[] = [
            'kode_barang' => $k,
            'nama_barang' => $mat ? $mat['nama_barang'] : $k,
            'sat'         => $mat ? $mat['satuan'] : 'PCE',
            'qty'         => $qty,
            'stok'        => floatval($stockCache[$k] ?? 0),
            'harga'       => $mat ? $mat['harga'] : 0,
            'note'        => '',
            'found'       => ($mat !== null)
        ];
    }

    echo json_encode(['status' => 'OK', 'items' => $result]);
    exit;
}

// 4. AJAX: PENCARIAN WORK ORDER (WO) & LOAD BOM
if ($action === 'search_wo') {
    header('Content-Type: application/json; charset=utf-8');
    $escCmp = $koneksi->real_escape_string($cmp_id);
    $q = trim($_GET['q'] ?? '');
    $where = ["(cmp_id = '$escCmp' OR cmp_id = '')"];
    if (!empty($q)) {
        $escQ = $koneksi->real_escape_string($q);
        $where[] = "(wo_no LIKE '%$escQ%' OR note LIKE '%$escQ%')";
    }
    $whereSql = implode(' AND ', $where);
    $sql = "SELECT id, wo_no, wo_dt, exp_dt, note, dept, wo_type FROM bc_wo_hdr WHERE $whereSql ORDER BY wo_dt DESC, id DESC LIMIT 50";
    $res = $koneksi->query($sql);
    $wos = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $wos[] = $r;
        }
    }
    echo json_encode(['status' => 'OK', 'wos' => $wos]);
    exit;
}

if ($action === 'load_wo_items') {
    header('Content-Type: application/json; charset=utf-8');
    $wo_no = trim($_GET['wo_no'] ?? '');
    $escCmp = $koneksi->real_escape_string($cmp_id);
    $escWo  = $koneksi->real_escape_string($wo_no);

    $sql = "SELECT d.id, d.kode_barang, m.URAIAN AS nama_barang, d.sat, d.qty, d.qty_taken, (d.qty - COALESCE(d.qty_taken, 0)) AS qty_sisa, m.UNIT_PRICE AS harga
            FROM bc_wo_dtl d
            JOIN bc_wo_hdr h ON d.id_hdr = h.id
            LEFT JOIN bc_material m ON d.kode_barang = m.KODE_BARANG AND (m.cmp_id = '$escCmp' OR m.cmp_id = '')
            WHERE h.wo_no = '$escWo' AND (h.cmp_id = '$escCmp' OR h.cmp_id = '')
            ORDER BY d.seq ASC";
    $res = $koneksi->query($sql);
    $items = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $items[] = $r;
        }
    }
    echo json_encode(['status' => 'OK', 'items' => $items]);
    exit;
}

// 5. AJAX: SIMPAN MUTASI PRODUKSI (INSERT / UPDATE)
if ($action === 'save') {
    header('Content-Type: application/json; charset=utf-8');
    $id          = trim($_POST['id'] ?? '');
    $no_bukti    = trim($_POST['no_bukti'] ?? '');
    $tgl         = trim($_POST['tgl'] ?? date('Y-m-d'));
    $dept        = trim($_POST['dept'] ?? 'PRODUKSI');
    $ab          = strtoupper(trim($_POST['ab'] ?? 'B'));
    $klas        = trim($_POST['klas'] ?? 'Raw Materials');
    $pic         = trim($_POST['pic'] ?? '');
    $wo_no       = trim($_POST['wo_no'] ?? '');
    $job         = trim($_POST['job'] ?? '');
    $note        = trim($_POST['note'] ?? '');
    $bypassStock = !empty($_POST['bypass_stock']) && $_POST['bypass_stock'] == '1';
    $itemsJson   = $_POST['items'] ?? '[]';

    if (empty($no_bukti)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor Bukti/Transaksi tidak boleh kosong!']);
        exit;
    }
    if (empty($dept)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Departemen belum dipilih!']);
        exit;
    }
    if (empty($klas)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Klasifikasi barang tidak boleh kosong!']);
        exit;
    }

    // Validasi Lock Departemen per Klasifikasi / Fitur
    $klasLow = strtolower(trim($klas));
    $deptLow = strtolower(trim($dept));
    if (in_array($klasLow, ['raw materials', 'work in progress', 'finished goods'], true) && $deptLow !== 'production') {
        echo json_encode(['status' => 'ERROR', 'message' => "Fitur mutasi '$klas' (BB / WIP / BJ) dikunci khusus untuk Departemen Production!"]);
        exit;
    }
    if ($klasLow === 'wastes' && !in_array($deptLow, ['production', 'moldshop'], true)) {
        echo json_encode(['status' => 'ERROR', 'message' => "Fitur mutasi '$klas' (SCRAP-IN / SCRAP-OUT) dikunci khusus untuk Departemen Production dan Moldshop!"]);
        exit;
    }
    if ($klasLow === 'mold' && $deptLow !== 'moldshop') {
        echo json_encode(['status' => 'ERROR', 'message' => "Fitur mutasi Mold (MOLD-OUT / MOLD-IN) dikunci khusus untuk Departemen Moldshop!"]);
        exit;
    }
    if ($klasLow === 'robot' && $deptLow !== 'automation') {
        echo json_encode(['status' => 'ERROR', 'message' => "Fitur mutasi Robot (ROBOT-OUT / ROBOT-IN) dikunci khusus untuk Departemen Automation!"]);
        exit;
    }

    $items = json_decode($itemsJson, true);
    if (!is_array($items) || empty($items)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Daftar item barang tidak boleh kosong. Tambahkan minimal 1 item!']);
        exit;
    }

    // Validasi Cek Stok jika AB = 'B' (Pengeluaran) dan bypass_stock = false (w_issue.srw baris 286-298)
    if ($ab === 'B' && !$bypassStock) {
        foreach ($items as $it) {
            $kd = trim($it['kode_barang'] ?? '');
            $qty = floatval($it['qty'] ?? 0);
            if (!empty($kd) && $qty > 0) {
                $curStok = get_stok_material($koneksi, $kd, $tgl, $cmp_id);
                if ($qty > $curStok) {
                    echo json_encode([
                        'status' => 'ERROR',
                        'message' => "Validasi Stok Gagal: Qty keluar untuk item '$kd' ($qty) melebihi stok yang tersedia ($curStok)! Centang 'Abaikan Cek Stok' jika ingin memaksakan pengeluaran."
                    ]);
                    exit;
                }
            }
        }
    }

    $escCmp   = $koneksi->real_escape_string($cmp_id);
    $escNo    = $koneksi->real_escape_string($no_bukti);
    $escTgl   = $koneksi->real_escape_string($tgl);
    $escDept  = $koneksi->real_escape_string($dept);
    $escAb    = $koneksi->real_escape_string($ab);
    $escKlas  = $koneksi->real_escape_string($klas);
    $escPic   = $koneksi->real_escape_string($pic);
    $escWo    = $koneksi->real_escape_string($wo_no);
    $escJob   = $koneksi->real_escape_string($job);
    $escNote  = $koneksi->real_escape_string($note);
    $escUser  = $koneksi->real_escape_string($sessionUser);

    $isNew = empty($id);
    if ($isNew) {
        $id = 'ISS-' . date('YmdHis') . '-' . strtoupper(substr(uniqid(), -4));
    }
    $escId = $koneksi->real_escape_string($id);

    $koneksi->begin_transaction();
    try {
        if ($isNew) {
            $insHdr = "INSERT INTO bc_issue_hdr 
                (id, cmp_id, tgl, no_bukti, dept, AB, klas, pic, setby, iscancel, wo_no, fg, note) 
                VALUES 
                ('$escId', '$escCmp', '$escTgl', '$escNo', '$escDept', '$escAb', '$escKlas', '$escPic', '$escUser', 'N', '$escWo', '$escJob', '$escNote')";
            if (!$koneksi->query($insHdr)) {
                throw new Exception("Gagal insert bc_issue_hdr: " . $koneksi->error);
            }
        } else {
            $updHdr = "UPDATE bc_issue_hdr SET 
                tgl = '$escTgl', no_bukti = '$escNo', dept = '$escDept', AB = '$escAb', klas = '$escKlas', 
                pic = '$escPic', setby = '$escUser', wo_no = '$escWo', fg = '$escJob', note = '$escNote' 
                WHERE id = '$escId' AND (cmp_id = '$escCmp' OR cmp_id = '')";
            if (!$koneksi->query($updHdr)) {
                throw new Exception("Gagal update bc_issue_hdr: " . $koneksi->error);
            }
            // Hapus detail lama sebelum insert ulang
            $koneksi->query("DELETE FROM bc_issue_dtl WHERE id_hdr = '$escId'");
        }

        $seq = 1;
        foreach ($items as $it) {
            $kdBrg = $koneksi->real_escape_string(trim($it['kode_barang'] ?? ''));
            $nmBrg = $koneksi->real_escape_string(trim($it['nama_barang'] ?? ''));
            $sat   = $koneksi->real_escape_string(trim($it['sat'] ?? 'PCE'));
            $qty   = floatval($it['qty'] ?? 0);
            $hrg   = floatval($it['harga'] ?? 0);
            $itNote = $koneksi->real_escape_string(trim($it['note'] ?? ''));
            $dtlId = 'ISD-' . date('YmdHis') . '-' . $seq . '-' . strtoupper(substr(uniqid(), -3));

            if (!empty($kdBrg) && $qty > 0) {
                $insDtl = "INSERT INTO bc_issue_dtl 
                    (id, id_hdr, cmp_id, kode_barang, nama_barang, qty, sat, note, wo, setby, seq, harga) 
                    VALUES 
                    ('$dtlId', '$escId', '$escCmp', '$kdBrg', '$nmBrg', $qty, '$sat', '$itNote', '$escWo', '$escUser', $seq, $hrg)";
                if (!$koneksi->query($insDtl)) {
                    throw new Exception("Gagal insert bc_issue_dtl row #$seq: " . $koneksi->error);
                }
                $seq++;
            }
        }

        // Simpan / perbarui nomor terakhir di bc_ref_urut
        $koneksi->query("INSERT INTO bc_ref_urut (cmp_id, kolom, lastno, keterangan) 
                         VALUES ('$escCmp', 'IS', '$escNo', 'Nomor Terakhir Issue/Mutasi') 
                         ON DUPLICATE KEY UPDATE lastno = '$escNo'");

        $koneksi->commit();
        echo json_encode([
            'status' => 'OK',
            'message' => "Transaksi Mutasi Produksi $no_bukti berhasil disimpan.",
            'id' => $id,
            'no_bukti' => $no_bukti
        ]);
    } catch (Exception $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => $e->getMessage()]);
    }
    exit;
}

// =========================================================================
// 5b. AJAX: PROJECT BOM ASSEMBLY (1-KLIK & BERTAHAP)
// =========================================================================

if ($action === 'project_next_no') {
    header('Content-Type: application/json; charset=utf-8');
    ensureProjectBomSchema($koneksi);
    $targetKlas = trim($_GET['target_klas'] ?? 'Mold');
    $modeInfo   = projectResolveTargetMode($targetKlas);
    $nextNo     = generateNextProjectNo($koneksi, $cmp_id, $modeInfo['prefix']);
    echo json_encode(['status' => 'OK', 'wo_no' => $nextNo, 'mode' => $modeInfo]);
    exit;
}

if ($action === 'project_load_bom_template') {
    header('Content-Type: application/json; charset=utf-8');
    $kode   = trim($_GET['kode_barang'] ?? '');
    $tgl    = trim($_GET['tgl'] ?? date('Y-m-d'));
    $escCmp = $koneksi->real_escape_string($cmp_id);
    $escKd  = $koneksi->real_escape_string($kode);

    $sql = "SELECT b.komponen, b.req_qty, m.URAIAN AS nama_barang, m.KODE_SATUAN AS sat, m.KLAS, m.UNIT_PRICE, m.hpp
            FROM bc_ceisa_bom b
            LEFT JOIN bc_material m ON b.komponen = m.KODE_BARANG AND (m.cmp_id = '$escCmp' OR m.cmp_id = '')
            WHERE (b.cmp_id = '$escCmp' OR b.cmp_id = '')
              AND (b.kode_barang = '$escKd' OR b.style = '$escKd')
            ORDER BY b.komponen ASC";
    $res = @$koneksi->query($sql);
    $items = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $komp = trim((string)$r['komponen']);
            if ($komp === '') continue;
            $hrg = floatval($r['hpp'] ?: ($r['UNIT_PRICE'] ?: 0));
            $items[] = [
                'kode_barang' => $komp,
                'nama_barang' => $r['nama_barang'] ?: $komp,
                'sat'         => $r['sat'] ?: 'PCE',
                'klas'        => $r['KLAS'] ?: 'Raw Materials',
                'qty'         => floatval($r['req_qty'] ?: 1),
                'harga'       => $hrg,
                'stok'        => get_stok_material($koneksi, $komp, $tgl, $cmp_id)
            ];
        }
    }
    echo json_encode(['status' => 'OK', 'items' => $items]);
    exit;
}

if ($action === 'project_quick_create_item') {
    header('Content-Type: application/json; charset=utf-8');
    $kode = trim($_POST['kode_barang'] ?? '');
    $nama = trim($_POST['nama_barang'] ?? '');
    $sat  = substr(trim($_POST['satuan'] ?? 'SET') ?: 'SET', 0, 5);
    $klas = trim($_POST['klas'] ?? 'Mold');
    $dept = trim($_POST['dept'] ?? '');
    $hrg  = floatval($_POST['harga'] ?? 0);

    if ($kode === '' || $nama === '') {
        echo json_encode(['status' => 'ERROR', 'message' => 'Kode Barang dan Nama Barang wajib diisi!']);
        exit;
    }

    $escCmp  = $koneksi->real_escape_string($cmp_id);
    $escKode = $koneksi->real_escape_string(substr($kode, 0, 100));
    $cek = $koneksi->query("SELECT KODE_BARANG FROM bc_material WHERE cmp_id = '$escCmp' AND KODE_BARANG = '$escKode' LIMIT 1");
    if ($cek && $cek->num_rows > 0) {
        echo json_encode(['status' => 'ERROR', 'message' => "Kode barang '$kode' sudah terdaftar di Master Barang!"]);
        exit;
    }

    $escNama = $koneksi->real_escape_string(substr($nama, 0, 255));
    $escSat  = $koneksi->real_escape_string($sat);
    $escKlas = $koneksi->real_escape_string(substr($klas, 0, 40));
    $escDept = $koneksi->real_escape_string(substr($dept, 0, 30));
    $escDept20 = $koneksi->real_escape_string(substr($dept, 0, 20));
    $escUser = $koneksi->real_escape_string(substr($sessionUser, 0, 20));

    $ins = "INSERT INTO bc_material
        (cmp_id, KODE_BARANG, URAIAN, KODE_SATUAN, KLAS, LOKASI, DEPT, UNIT_PRICE, hpp, AKTIF, USER_ID, TGL_UPDATE, NOTE)
        VALUES
        ('$escCmp', '$escKode', '$escNama', '$escSat', '$escKlas', '$escDept', '$escDept20', $hrg, $hrg, 'Y', '$escUser', NOW(), 'Created via Project BOM')";
    if (!$koneksi->query($ins)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal simpan ke Master Barang: ' . $koneksi->error]);
        exit;
    }

    echo json_encode([
        'status' => 'OK',
        'message' => "Master barang '$kode' ($klas) berhasil dibuat.",
        'item' => [
            'kode_barang' => $kode,
            'nama_barang' => $nama,
            'satuan'      => $sat,
            'klas'        => $klas,
            'harga'       => $hrg
        ]
    ]);
    exit;
}

if ($action === 'project_list') {
    header('Content-Type: application/json; charset=utf-8');
    ensureProjectBomSchema($koneksi);
    $escCmp = $koneksi->real_escape_string($cmp_id);
    $q      = trim($_GET['q'] ?? '');
    $st     = strtoupper(trim($_GET['status'] ?? 'ALL'));

    $where = [
        "(h.cmp_id = '$escCmp' OR h.cmp_id = '')",
        "h.wo_type LIKE 'PROJECT%'"
    ];
    if ($st === 'O' || $st === 'C') {
        $escSt = $koneksi->real_escape_string($st);
        $where[] = "h.status = '$escSt'";
    }
    if ($q !== '') {
        $escQ = $koneksi->real_escape_string($q);
        $where[] = "(h.wo_no LIKE '%$escQ%' OR h.target_kode LIKE '%$escQ%' OR h.note LIKE '%$escQ%' OR h.dept LIKE '%$escQ%')";
    }
    $whereSql = implode(' AND ', $where);

    $sql = "SELECT h.id, h.wo_no, h.wo_dt, h.dept, h.wo_type, h.status, h.note, h.set_by,
                   h.target_kode, h.target_qty, h.target_klas, h.target_modul, h.completed_no_bukti,
                   m.URAIAN AS target_nama, m.KODE_SATUAN AS target_sat,
                   COALESCE(COUNT(d.id), 0) AS item_count,
                   COALESCE(SUM(d.qty), 0) AS total_plan_qty,
                   COALESCE(SUM(d.qty_taken), 0) AS total_taken_qty
            FROM bc_wo_hdr h
            LEFT JOIN bc_wo_dtl d ON h.id = d.id_hdr
            LEFT JOIN bc_material m ON h.target_kode = m.KODE_BARANG AND (m.cmp_id = '$escCmp' OR m.cmp_id = '')
            WHERE $whereSql
            GROUP BY h.id, h.wo_no, h.wo_dt, h.dept, h.wo_type, h.status, h.note, h.set_by,
                     h.target_kode, h.target_qty, h.target_klas, h.target_modul, h.completed_no_bukti,
                     m.URAIAN, m.KODE_SATUAN
            ORDER BY (CASE WHEN h.status = 'O' THEN 0 ELSE 1 END), h.wo_dt DESC, h.id DESC
            LIMIT 100";
    $res = $koneksi->query($sql);
    $projects = [];
    $woNos = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $r['consumed_cost'] = 0;
            $r['issue_docs_count'] = 0;
            $r['docs'] = [];
            $projects[] = $r;
            if (!empty($r['wo_no'])) {
                $woNos[] = "'" . $koneksi->real_escape_string(substr($r['wo_no'], 0, 20)) . "'";
            }
        }
    }

    // Aggregate actual consumed cost & linked bc_issue_hdr documents per project
    if (!empty($woNos)) {
        $sqlDocs = "SELECT ih.wo_no, ih.no_bukti, ih.AB, ih.klas, ih.tgl,
                           COALESCE(SUM(CASE WHEN ih.AB = 'B' THEN idt.qty * CASE WHEN COALESCE(idt.harga,0) > 0 THEN idt.harga ELSE COALESCE(mm.UNIT_PRICE, 0) END ELSE 0 END), 0) AS out_cost
                    FROM bc_issue_hdr ih
                    LEFT JOIN bc_issue_dtl idt ON ih.id = idt.id_hdr
                    LEFT JOIN bc_material mm ON idt.kode_barang = mm.KODE_BARANG AND (mm.cmp_id = '$escCmp' OR mm.cmp_id = '')
                    WHERE (ih.cmp_id = '$escCmp' OR ih.cmp_id = '')
                      AND (ih.iscancel IS NULL OR ih.iscancel <> 'Y')
                      AND ih.wo_no IN (" . implode(',', array_unique($woNos)) . ")
                    GROUP BY ih.wo_no, ih.id, ih.no_bukti, ih.AB, ih.klas, ih.tgl
                    ORDER BY ih.tgl ASC, ih.no_bukti ASC";
        $resDocs = $koneksi->query($sqlDocs);
        $docMap = [];
        if ($resDocs) {
            while ($dr = $resDocs->fetch_assoc()) {
                $w = $dr['wo_no'];
                if (!isset($docMap[$w])) $docMap[$w] = ['cost' => 0, 'docs' => []];
                $docMap[$w]['cost'] += floatval($dr['out_cost'] ?? 0);
                $docMap[$w]['docs'][] = [
                    'no_bukti' => $dr['no_bukti'],
                    'ab'       => $dr['AB'],
                    'klas'     => $dr['klas'],
                    'tgl'      => $dr['tgl']
                ];
            }
        }
        foreach ($projects as &$p) {
            $wKey = substr((string)$p['wo_no'], 0, 20);
            if (isset($docMap[$wKey])) {
                $p['consumed_cost'] = round($docMap[$wKey]['cost'], 2);
                $p['issue_docs_count'] = count($docMap[$wKey]['docs']);
                $p['docs'] = $docMap[$wKey]['docs'];
            }
        }
        unset($p);
    }

    echo json_encode(['status' => 'OK', 'projects' => $projects]);
    exit;
}

if ($action === 'project_detail') {
    header('Content-Type: application/json; charset=utf-8');
    ensureProjectBomSchema($koneksi);
    $woNo   = trim($_GET['wo_no'] ?? '');
    $tgl    = trim($_GET['tgl'] ?? date('Y-m-d'));
    $escCmp = $koneksi->real_escape_string($cmp_id);
    $escWo  = $koneksi->real_escape_string($woNo);

    $hdrRes = $koneksi->query("SELECT h.*, m.URAIAN AS target_nama, m.KODE_SATUAN AS target_sat
        FROM bc_wo_hdr h
        LEFT JOIN bc_material m ON h.target_kode = m.KODE_BARANG AND (m.cmp_id = '$escCmp' OR m.cmp_id = '')
        WHERE h.wo_no = '$escWo' AND (h.cmp_id = '$escCmp' OR h.cmp_id = '') LIMIT 1");
    $hdr = $hdrRes ? $hdrRes->fetch_assoc() : null;
    if (!$hdr) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Data Project BOM tidak ditemukan.']);
        exit;
    }

    $dtlSql = "SELECT d.id, d.seq, d.kode_barang, COALESCE(m.URAIAN, d.kode_barang) AS nama_barang,
                      COALESCE(NULLIF(d.sat,''), m.KODE_SATUAN, 'PCE') AS sat,
                      COALESCE(NULLIF(d.klas,''), m.KLAS, 'Raw Materials') AS klas,
                      d.qty, COALESCE(d.qty_taken, 0) AS qty_taken,
                      GREATEST(0, COALESCE(d.qty, 0) - COALESCE(d.qty_taken, 0)) AS qty_sisa,
                      CASE WHEN COALESCE(d.harga,0) > 0 THEN d.harga ELSE COALESCE(m.hpp, m.UNIT_PRICE, 0) END AS harga
               FROM bc_wo_dtl d
               LEFT JOIN bc_material m ON d.kode_barang = m.KODE_BARANG AND (m.cmp_id = '$escCmp' OR m.cmp_id = '')
               WHERE d.id_hdr = '" . $koneksi->real_escape_string($hdr['id']) . "'
               ORDER BY d.seq ASC";
    $resDtl = $koneksi->query($dtlSql);
    $items = [];
    if ($resDtl) {
        while ($dr = $resDtl->fetch_assoc()) {
            $dr['stok'] = get_stok_material($koneksi, $dr['kode_barang'], $tgl, $cmp_id);
            $items[] = $dr;
        }
    }

    $safeWo = $koneksi->real_escape_string(substr($woNo, 0, 20));
    $sqlLogs = "SELECT ih.id, ih.no_bukti, ih.tgl, ih.AB, ih.klas, ih.dept, ih.pic, ih.note,
                       COALESCE(SUM(idt.qty), 0) AS total_qty,
                       COALESCE(SUM(idt.qty * CASE WHEN COALESCE(idt.harga,0) > 0 THEN idt.harga ELSE COALESCE(mm.UNIT_PRICE, 0) END), 0) AS total_nilai
                FROM bc_issue_hdr ih
                LEFT JOIN bc_issue_dtl idt ON ih.id = idt.id_hdr
                LEFT JOIN bc_material mm ON idt.kode_barang = mm.KODE_BARANG AND (mm.cmp_id = '$escCmp' OR mm.cmp_id = '')
                WHERE ih.wo_no = '$safeWo' AND (ih.cmp_id = '$escCmp' OR ih.cmp_id = '')
                  AND (ih.iscancel IS NULL OR ih.iscancel <> 'Y')
                GROUP BY ih.id, ih.no_bukti, ih.tgl, ih.AB, ih.klas, ih.dept, ih.pic, ih.note
                ORDER BY ih.tgl ASC, ih.no_bukti ASC";
    $resLogs = $koneksi->query($sqlLogs);
    $issueDocs = [];
    $consumedCost = 0;
    if ($resLogs) {
        while ($lr = $resLogs->fetch_assoc()) {
            if ($lr['AB'] === 'B') $consumedCost += floatval($lr['total_nilai'] ?? 0);
            $issueDocs[] = $lr;
        }
    }

    echo json_encode([
        'status'        => 'OK',
        'header'        => $hdr,
        'items'         => $items,
        'issue_docs'    => $issueDocs,
        'consumed_cost' => round($consumedCost, 2)
    ]);
    exit;
}

if ($action === 'project_save') {
    header('Content-Type: application/json; charset=utf-8');
    ensureProjectBomSchema($koneksi);

    $execMode      = strtolower(trim($_POST['exec_mode'] ?? 'staged')); // 'staged' | 'one_click'
    $woNo          = trim($_POST['wo_no'] ?? '');
    $tgl           = trim($_POST['tgl'] ?? date('Y-m-d'));
    $dept          = trim($_POST['dept'] ?? 'Moldshop');
    $pic           = trim($_POST['pic'] ?? $sessionUser);
    $targetKode    = trim($_POST['target_kode'] ?? '');
    $targetKlasIn  = trim($_POST['target_klas'] ?? 'Mold');
    $targetQty     = floatval($_POST['target_qty'] ?? 1);
    $note          = trim($_POST['note'] ?? '');
    $bypassStock   = !empty($_POST['bypass_stock']) && $_POST['bypass_stock'] == '1';
    $saveBomMaster = !empty($_POST['save_bom_master']) && $_POST['save_bom_master'] == '1';
    $items         = json_decode($_POST['items'] ?? '[]', true);

    if ($targetKode === '') {
        echo json_encode(['status' => 'ERROR', 'message' => 'Target Barang Jadi / Mold / Robot belum dipilih!']);
        exit;
    }
    if ($targetQty <= 0) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Qty Target hasil Project harus lebih dari 0!']);
        exit;
    }
    if (!is_array($items) || empty($items)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Daftar komponen BOM tidak boleh kosong!']);
        exit;
    }

    $escCmp    = $koneksi->real_escape_string($cmp_id);
    $escTarget = $koneksi->real_escape_string($targetKode);
    $resTgt    = $koneksi->query("SELECT KODE_BARANG, URAIAN, KODE_SATUAN, KLAS FROM bc_material
        WHERE (cmp_id = '$escCmp' OR cmp_id = '') AND KODE_BARANG = '$escTarget' LIMIT 1");
    $tgtRow    = $resTgt ? $resTgt->fetch_assoc() : null;
    if (!$tgtRow) {
        echo json_encode(['status' => 'ERROR', 'message' => "Target barang '$targetKode' tidak ditemukan di Master Barang."]);
        exit;
    }

    $targetNama = $tgtRow['URAIAN'] ?: $targetKode;
    $targetSat  = $tgtRow['KODE_SATUAN'] ?: 'SET';
    $targetKlas = $tgtRow['KLAS'] ?: $targetKlasIn;
    $modeInfo   = projectResolveTargetMode($targetKlas);

    if ($woNo === '') {
        $woNo = generateNextProjectNo($koneksi, $cmp_id, $modeInfo['prefix']);
    }
    $woNo = substr($woNo, 0, 20); // agar fit bc_issue_hdr.wo_no varchar(20)
    $escWo = $koneksi->real_escape_string($woNo);

    $dupCheck = $koneksi->query("SELECT id FROM bc_wo_hdr WHERE (cmp_id = '$escCmp' OR cmp_id = '') AND wo_no = '$escWo' LIMIT 1");
    if ($dupCheck && $dupCheck->num_rows > 0) {
        echo json_encode(['status' => 'ERROR', 'message' => "Nomor Project '$woNo' sudah ada! Gunakan nomor lain."]);
        exit;
    }

    $woId       = 'WO-' . date('YmdHis') . '-' . strtoupper(substr(md5(uniqid((string)mt_rand(), true)), 0, 4));
    $initStatus = ($execMode === 'one_click') ? 'C' : 'O';
    $woType     = substr('PROJECT-' . strtoupper($modeInfo['klas']), 0, 50);
    $hdrNote    = substr($note ?: "Project Assembly: $targetKode ($targetQty $targetSat)", 0, 100);
    $safeSetBy  = substr($pic ?: $sessionUser, 0, 40);

    $koneksi->begin_transaction();
    try {
        $insWoHdr = "INSERT INTO bc_wo_hdr
            (cmp_id, id, wo_no, wo_dt, bs, note, dept, wo_type, set_by, status, target_kode, target_qty, target_klas, target_modul)
            VALUES
            ('$escCmp', '$woId', '$escWo', '" . $koneksi->real_escape_string(substr($tgl, 0, 10)) . "', 'BOM',
             '" . $koneksi->real_escape_string($hdrNote) . "', '" . $koneksi->real_escape_string(substr($dept, 0, 50)) . "',
             '" . $koneksi->real_escape_string($woType) . "', '" . $koneksi->real_escape_string($safeSetBy) . "', '$initStatus',
             '" . $koneksi->real_escape_string(substr($targetKode, 0, 60)) . "', $targetQty,
             '" . $koneksi->real_escape_string(substr($targetKlas, 0, 40)) . "', '" . $koneksi->real_escape_string($modeInfo['modul']) . "')";
        if (!$koneksi->query($insWoHdr)) {
            throw new Exception('Gagal menyimpan header Project WO: ' . $koneksi->error);
        }

        $seq = 1;
        $validItems = [];
        foreach ($items as $it) {
            $kd  = trim((string)($it['kode_barang'] ?? ''));
            $qty = floatval($it['qty'] ?? 0);
            if ($kd === '' || $qty <= 0) continue;

            $sat  = substr(trim((string)($it['sat'] ?? 'PCE')) ?: 'PCE', 0, 10);
            $klas = trim((string)($it['klas'] ?? 'Raw Materials'));
            $hrg  = floatval($it['harga'] ?? 0);
            $dtlId = 'WOD-' . date('YmdHis') . '-' . $seq . '-' . strtoupper(substr(md5(uniqid((string)mt_rand(), true)), 0, 4));
            $qtyTaken = ($execMode === 'one_click') ? $qty : 0;
            $dtlStatus = ($execMode === 'one_click') ? 'C' : 'O';

            $insWoDtl = "INSERT INTO bc_wo_dtl
                (cmp_id, id, id_hdr, seq, kode_barang, bom, qty, sat, status, set_by, qty_taken, klas, harga)
                VALUES
                ('$escCmp', '$dtlId', '$woId', $seq, '" . $koneksi->real_escape_string(substr($kd, 0, 100)) . "',
                 '" . $koneksi->real_escape_string(substr($targetKode, 0, 30)) . "', $qty,
                 '" . $koneksi->real_escape_string($sat) . "', '$dtlStatus',
                 '" . $koneksi->real_escape_string($safeSetBy) . "', $qtyTaken,
                 '" . $koneksi->real_escape_string(substr($klas, 0, 40)) . "', $hrg)";
            if (!$koneksi->query($insWoDtl)) {
                throw new Exception("Gagal menyimpan detail BOM row #$seq: " . $koneksi->error);
            }

            if ($saveBomMaster) {
                $reqQty = $qty / $targetQty;
                $escKomp = $koneksi->real_escape_string(substr($kd, 0, 60));
                $escFg60 = $koneksi->real_escape_string(substr($targetKode, 0, 60));
                $escUid15 = $koneksi->real_escape_string(substr($sessionUser, 0, 15));
                @$koneksi->query("DELETE FROM bc_ceisa_bom WHERE cmp_id = '$escCmp' AND kode_barang = '$escFg60' AND komponen = '$escKomp'");
                @$koneksi->query("INSERT INTO bc_ceisa_bom (cmp_id, kode_barang, style, komponen, req_qty, user_id, upd_time, cek)
                    VALUES ('$escCmp', '$escFg60', '$escFg60', '$escKomp', $reqQty, '$escUid15', NOW(), 1)");
            }

            $validItems[] = [
                'kode_barang' => $kd,
                'nama_barang' => trim((string)($it['nama_barang'] ?? '')),
                'sat'         => $sat,
                'klas'        => $klas,
                'qty'         => $qty,
                'harga'       => $hrg,
                'note'        => trim((string)($it['note'] ?? "BOM Project $woNo"))
            ];
            $seq++;
        }

        if (empty($validItems)) {
            throw new Exception('Minimal 1 item komponen BOM harus memiliki Qty > 0.');
        }

        $consumeDocs = [];
        $receiptDocs = [];
        $totalBomCost = 0;

        if ($execMode === 'one_click') {
            $consumeDocs = insertProjectIssueDocs(
                $koneksi, $cmp_id, $sessionUser, $tgl, $dept, 'B',
                $woNo, $targetKode, $pic,
                "Konsumsi BOM Project $woNo -> $targetKode",
                $validItems, $bypassStock, ''
            );
            foreach ($consumeDocs as $cd) {
                $totalBomCost += floatval($cd['total_cost'] ?? 0);
            }
            $unitCost = $targetQty > 0 ? round($totalBomCost / $targetQty, 2) : $totalBomCost;

            $receiptDocs = insertProjectIssueDocs(
                $koneksi, $cmp_id, $sessionUser, $tgl, $dept, 'A',
                $woNo, $targetKode, $pic,
                "Hasil {$modeInfo['modul']} Project $woNo ($dept)",
                [[
                    'kode_barang' => $targetKode,
                    'nama_barang' => $targetNama,
                    'sat'         => $targetSat,
                    'klas'        => $targetKlas,
                    'qty'         => $targetQty,
                    'harga'       => $unitCost,
                    'note'        => "1-Klik Assembly $woNo"
                ]],
                true,
                $targetKlas
            );

            $recNo = $koneksi->real_escape_string($receiptDocs[0]['no_bukti'] ?? '');
            $recId = $koneksi->real_escape_string($receiptDocs[0]['id'] ?? '');
            $koneksi->query("UPDATE bc_wo_hdr SET completed_no_bukti = '$recNo', completed_id_hdr = '$recId' WHERE id = '$woId'");
            if ($unitCost > 0) {
                @$koneksi->query("UPDATE bc_material SET hpp = $unitCost WHERE (cmp_id = '$escCmp' OR cmp_id = '') AND KODE_BARANG = '$escTarget'");
            }
        }

        $koneksi->commit();
        echo json_encode([
            'status'       => 'OK',
            'exec_mode'    => $execMode,
            'wo_no'        => $woNo,
            'wo_status'    => $initStatus,
            'target_kode'  => $targetKode,
            'target_modul' => $modeInfo['modul'],
            'consume_docs' => $consumeDocs,
            'receipt_docs' => $receiptDocs,
            'total_cost'   => round($totalBomCost, 2),
            'message'      => ($execMode === 'one_click')
                ? "Project 1-Klik $woNo berhasil! Material BOM terpotong (" . count($consumeDocs) . " dok) & hasil {$modeInfo['modul']} ($targetKode qty $targetQty) masuk ke stok."
                : "Project WO Bertahap $woNo berhasil dibuka (Status: OPEN). Silakan ambil material bertahap atau klik Complete Assembly."
        ]);
    } catch (Exception $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'project_consume_partial') {
    header('Content-Type: application/json; charset=utf-8');
    ensureProjectBomSchema($koneksi);

    $woNo        = trim($_POST['wo_no'] ?? '');
    $tgl         = trim($_POST['tgl'] ?? date('Y-m-d'));
    $dept        = trim($_POST['dept'] ?? 'Moldshop');
    $pic         = trim($_POST['pic'] ?? $sessionUser);
    $note        = trim($_POST['note'] ?? '');
    $bypassStock = !empty($_POST['bypass_stock']) && $_POST['bypass_stock'] == '1';
    $items       = json_decode($_POST['items'] ?? '[]', true);

    if ($woNo === '' || !is_array($items)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Parameter WO / item pengambilan tidak valid.']);
        exit;
    }

    $escCmp = $koneksi->real_escape_string($cmp_id);
    $escWo  = $koneksi->real_escape_string($woNo);
    $hdrRes = $koneksi->query("SELECT * FROM bc_wo_hdr WHERE wo_no = '$escWo' AND (cmp_id = '$escCmp' OR cmp_id = '') LIMIT 1");
    $hdr    = $hdrRes ? $hdrRes->fetch_assoc() : null;
    if (!$hdr) {
        echo json_encode(['status' => 'ERROR', 'message' => "Project WO '$woNo' tidak ditemukan."]);
        exit;
    }
    if (strtoupper($hdr['status'] ?? '') === 'C') {
        echo json_encode(['status' => 'ERROR', 'message' => "Project WO '$woNo' sudah COMPLETED. Tidak dapat mengambil material lagi."]);
        exit;
    }

    $toConsume = [];
    foreach ($items as $it) {
        $qNow = floatval($it['qty_now'] ?? ($it['qty'] ?? 0));
        $kd   = trim((string)($it['kode_barang'] ?? ''));
        if ($kd !== '' && $qNow > 0) {
            $toConsume[] = [
                'dtl_id'      => trim((string)($it['dtl_id'] ?? ($it['id'] ?? ''))),
                'kode_barang' => $kd,
                'nama_barang' => trim((string)($it['nama_barang'] ?? '')),
                'sat'         => trim((string)($it['sat'] ?? 'PCE')),
                'klas'        => trim((string)($it['klas'] ?? '')),
                'qty'         => $qNow,
                'harga'       => floatval($it['harga'] ?? 0),
                'note'        => trim((string)($it['note'] ?? "Ambil bertahap $woNo"))
            ];
        }
    }
    if (empty($toConsume)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Isi minimal 1 item dengan Qty Ambil > 0.']);
        exit;
    }

    $targetKode = $hdr['target_kode'] ?: '';
    $useDept    = $dept ?: ($hdr['dept'] ?: 'Moldshop');

    $koneksi->begin_transaction();
    try {
        $consumeDocs = insertProjectIssueDocs(
            $koneksi, $cmp_id, $sessionUser, $tgl, $useDept, 'B',
            $woNo, $targetKode, $pic,
            $note ?: "Pengambilan Bertahap BOM $woNo -> $targetKode",
            $toConsume, $bypassStock, ''
        );

        $escHdrId = $koneksi->real_escape_string($hdr['id']);
        foreach ($toConsume as $tc) {
            $qAdd = floatval($tc['qty']);
            if (!empty($tc['dtl_id'])) {
                $escDtl = $koneksi->real_escape_string($tc['dtl_id']);
                $koneksi->query("UPDATE bc_wo_dtl SET
                    qty_taken = COALESCE(qty_taken, 0) + $qAdd,
                    status = CASE WHEN COALESCE(qty_taken, 0) + $qAdd >= COALESCE(qty, 0) THEN 'C' ELSE 'O' END
                    WHERE id = '$escDtl' AND id_hdr = '$escHdrId'");
            } else {
                $escKd = $koneksi->real_escape_string($tc['kode_barang']);
                $koneksi->query("UPDATE bc_wo_dtl SET
                    qty_taken = COALESCE(qty_taken, 0) + $qAdd,
                    status = CASE WHEN COALESCE(qty_taken, 0) + $qAdd >= COALESCE(qty, 0) THEN 'C' ELSE 'O' END
                    WHERE id_hdr = '$escHdrId' AND kode_barang = '$escKd' LIMIT 1");
            }
        }

        $totalCost = 0;
        foreach ($consumeDocs as $cd) $totalCost += floatval($cd['total_cost'] ?? 0);

        $koneksi->commit();
        echo json_encode([
            'status'       => 'OK',
            'wo_no'        => $woNo,
            'consume_docs' => $consumeDocs,
            'total_cost'   => round($totalCost, 2),
            'message'      => "Pengambilan bertahap berhasil disimpan ke bc_issue_hdr (" . count($consumeDocs) . " dokumen BPPB)."
        ]);
    } catch (Exception $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'project_complete') {
    header('Content-Type: application/json; charset=utf-8');
    ensureProjectBomSchema($koneksi);

    $woNo             = trim($_POST['wo_no'] ?? '');
    $tgl              = trim($_POST['tgl'] ?? date('Y-m-d'));
    $dept             = trim($_POST['dept'] ?? '');
    $pic              = trim($_POST['pic'] ?? $sessionUser);
    $note             = trim($_POST['note'] ?? '');
    $consumeRemaining = !empty($_POST['consume_remaining']) && $_POST['consume_remaining'] == '1';
    $bypassStock      = !empty($_POST['bypass_stock']) && $_POST['bypass_stock'] == '1';
    $overrideUnitCost = floatval($_POST['override_unit_cost'] ?? 0);

    if ($woNo === '') {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor Project WO wajib diisi.']);
        exit;
    }

    $escCmp = $koneksi->real_escape_string($cmp_id);
    $escWo  = $koneksi->real_escape_string($woNo);
    $hdrRes = $koneksi->query("SELECT h.*, m.URAIAN AS target_nama, m.KODE_SATUAN AS target_sat, m.KLAS AS mat_klas
        FROM bc_wo_hdr h
        LEFT JOIN bc_material m ON h.target_kode = m.KODE_BARANG AND (m.cmp_id = '$escCmp' OR m.cmp_id = '')
        WHERE h.wo_no = '$escWo' AND (h.cmp_id = '$escCmp' OR h.cmp_id = '') LIMIT 1");
    $hdr = $hdrRes ? $hdrRes->fetch_assoc() : null;
    if (!$hdr) {
        echo json_encode(['status' => 'ERROR', 'message' => "Project WO '$woNo' tidak ditemukan."]);
        exit;
    }
    if (strtoupper($hdr['status'] ?? '') === 'C') {
        echo json_encode(['status' => 'ERROR', 'message' => "Project WO '$woNo' sudah COMPLETED (" . ($hdr['completed_no_bukti'] ?: '-') . ")."]);
        exit;
    }

    $targetKode = trim((string)($hdr['target_kode'] ?? ''));
    $targetQty  = floatval($hdr['target_qty'] ?? 1);
    $targetKlas = trim((string)($hdr['target_klas'] ?? ($hdr['mat_klas'] ?? 'Mold')));
    $targetNama = $hdr['target_nama'] ?: $targetKode;
    $targetSat  = $hdr['target_sat'] ?: 'SET';
    $modeInfo   = projectResolveTargetMode($targetKlas);
    $useDept    = $dept ?: ($hdr['dept'] ?: 'Moldshop');

    if ($targetKode === '' || $targetQty <= 0) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Target barang / qty project tidak valid untuk assembly completion.']);
        exit;
    }

    $koneksi->begin_transaction();
    try {
        $consumeDocs = [];
        $escHdrId = $koneksi->real_escape_string($hdr['id']);

        if ($consumeRemaining) {
            $remSql = "SELECT d.id, d.kode_barang, COALESCE(m.URAIAN, d.kode_barang) AS nama_barang,
                              COALESCE(NULLIF(d.sat,''), m.KODE_SATUAN, 'PCE') AS sat,
                              COALESCE(NULLIF(d.klas,''), m.KLAS, 'Raw Materials') AS klas,
                              GREATEST(0, COALESCE(d.qty, 0) - COALESCE(d.qty_taken, 0)) AS qty_sisa,
                              CASE WHEN COALESCE(d.harga,0) > 0 THEN d.harga ELSE COALESCE(m.hpp, m.UNIT_PRICE, 0) END AS harga
                       FROM bc_wo_dtl d
                       LEFT JOIN bc_material m ON d.kode_barang = m.KODE_BARANG AND (m.cmp_id = '$escCmp' OR m.cmp_id = '')
                       WHERE d.id_hdr = '$escHdrId'";
            $resRem = $koneksi->query($remSql);
            $remItems = [];
            if ($resRem) {
                while ($rr = $resRem->fetch_assoc()) {
                    if (floatval($rr['qty_sisa']) > 0) {
                        $remItems[] = [
                            'kode_barang' => $rr['kode_barang'],
                            'nama_barang' => $rr['nama_barang'],
                            'sat'         => $rr['sat'],
                            'klas'        => $rr['klas'],
                            'qty'         => floatval($rr['qty_sisa']),
                            'harga'       => floatval($rr['harga']),
                            'note'        => "Pelunasan BOM $woNo"
                        ];
                    }
                }
            }
            if (!empty($remItems)) {
                $consumeDocs = insertProjectIssueDocs(
                    $koneksi, $cmp_id, $sessionUser, $tgl, $useDept, 'B',
                    $woNo, $targetKode, $pic,
                    "Konsumsi Sisa BOM Completion $woNo -> $targetKode",
                    $remItems, $bypassStock, ''
                );
                $koneksi->query("UPDATE bc_wo_dtl SET qty_taken = qty, status = 'C' WHERE id_hdr = '$escHdrId'");
            }
        }

        // Hitung akumulasi total HPP dari seluruh bc_issue_hdr AB='B' milik Project WO ini
        $safeWo = $koneksi->real_escape_string(substr($woNo, 0, 20));
        $costRes = $koneksi->query("SELECT COALESCE(SUM(idt.qty * CASE WHEN COALESCE(idt.harga,0) > 0 THEN idt.harga ELSE COALESCE(mm.hpp, mm.UNIT_PRICE, 0) END), 0) AS total_hpp
            FROM bc_issue_hdr ih
            JOIN bc_issue_dtl idt ON ih.id = idt.id_hdr
            LEFT JOIN bc_material mm ON idt.kode_barang = mm.KODE_BARANG AND (mm.cmp_id = '$escCmp' OR mm.cmp_id = '')
            WHERE ih.wo_no = '$safeWo' AND ih.AB = 'B'
              AND (ih.cmp_id = '$escCmp' OR ih.cmp_id = '')
              AND (ih.iscancel IS NULL OR ih.iscancel <> 'Y')");
        $totalBomCost = ($costRes && $cr = $costRes->fetch_assoc()) ? floatval($cr['total_hpp'] ?? 0) : 0;
        $unitCost = ($overrideUnitCost > 0) ? $overrideUnitCost : (($targetQty > 0) ? round($totalBomCost / $targetQty, 2) : $totalBomCost);

        $receiptDocs = insertProjectIssueDocs(
            $koneksi, $cmp_id, $sessionUser, $tgl, $useDept, 'A',
            $woNo, $targetKode, $pic,
            $note ?: "Complete Assembly {$modeInfo['modul']} Project $woNo",
            [[
                'kode_barang' => $targetKode,
                'nama_barang' => $targetNama,
                'sat'         => $targetSat,
                'klas'        => $targetKlas,
                'qty'         => $targetQty,
                'harga'       => $unitCost,
                'note'        => "Assembly Selesai $woNo"
            ]],
            true,
            $targetKlas
        );

        $recNo = $koneksi->real_escape_string($receiptDocs[0]['no_bukti'] ?? '');
        $recId = $koneksi->real_escape_string($receiptDocs[0]['id'] ?? '');
        $koneksi->query("UPDATE bc_wo_hdr SET status = 'C', completed_no_bukti = '$recNo', completed_id_hdr = '$recId' WHERE id = '$escHdrId'");
        if ($unitCost > 0) {
            $escTarget = $koneksi->real_escape_string($targetKode);
            @$koneksi->query("UPDATE bc_material SET hpp = $unitCost WHERE (cmp_id = '$escCmp' OR cmp_id = '') AND KODE_BARANG = '$escTarget'");
        }

        $koneksi->commit();
        echo json_encode([
            'status'       => 'OK',
            'wo_no'        => $woNo,
            'target_kode'  => $targetKode,
            'target_modul' => $modeInfo['modul'],
            'consume_docs' => $consumeDocs,
            'receipt_docs' => $receiptDocs,
            'total_cost'   => round($totalBomCost, 2),
            'unit_cost'    => $unitCost,
            'message'      => "Project $woNo COMPLETED! Stok {$modeInfo['modul']} ($targetKode qty $targetQty) bertambah melalui dokumen $recNo."
        ]);
    } catch (Exception $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'project_delete') {
    header('Content-Type: application/json; charset=utf-8');
    ensureProjectBomSchema($koneksi);
    $woNo   = trim($_POST['wo_no'] ?? '');
    $escCmp = $koneksi->real_escape_string($cmp_id);
    $escWo  = $koneksi->real_escape_string($woNo);

    if ($woNo === '') {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor Project WO wajib diisi.']);
        exit;
    }

    $hdrRes = $koneksi->query("SELECT id, wo_no FROM bc_wo_hdr WHERE wo_no = '$escWo' AND (cmp_id = '$escCmp' OR cmp_id = '') LIMIT 1");
    $hdr = $hdrRes ? $hdrRes->fetch_assoc() : null;
    if (!$hdr) {
        echo json_encode(['status' => 'ERROR', 'message' => "Project WO '$woNo' tidak ditemukan."]);
        exit;
    }

    $safeWo = $koneksi->real_escape_string(substr($woNo, 0, 20));
    $chkRes = $koneksi->query("SELECT COUNT(1) AS cnt FROM bc_issue_hdr
        WHERE wo_no = '$safeWo' AND (cmp_id = '$escCmp' OR cmp_id = '')
          AND (iscancel IS NULL OR iscancel <> 'Y')");
    $activeDocs = ($chkRes && $cr = $chkRes->fetch_assoc()) ? intval($cr['cnt']) : 0;
    if ($activeDocs > 0) {
        echo json_encode([
            'status'  => 'ERROR',
            'message' => "Project WO '$woNo' masih memiliki $activeDocs dokumen aktif di tabel Issue (bc_issue_hdr). Hapus dokumen Issue tersebut terlebih dahulu di tab Browse & TRACE sebelum menghapus Project WO."
        ]);
        exit;
    }

    $escHdrId = $koneksi->real_escape_string($hdr['id']);
    $koneksi->begin_transaction();
    try {
        $koneksi->query("DELETE FROM bc_wo_dtl WHERE id_hdr = '$escHdrId'");
        $koneksi->query("DELETE FROM bc_wo_hdr WHERE id = '$escHdrId'");
        $koneksi->commit();
        echo json_encode(['status' => 'OK', 'message' => "Project WO '$woNo' berhasil dihapus permanen."]);
    } catch (Exception $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'project_usage_report') {
    header('Content-Type: application/json; charset=utf-8');
    ensureProjectBomSchema($koneksi);
    $escCmp = $koneksi->real_escape_string($cmp_id);
    $dt1    = trim($_GET['dt1'] ?? '');
    $dt2    = trim($_GET['dt2'] ?? '');
    $dept   = trim($_GET['dept'] ?? '');
    $woNo   = trim($_GET['wo_no'] ?? '');
    $status = strtoupper(trim($_GET['status'] ?? 'ALL'));
    $q      = trim($_GET['q'] ?? '');

    $where = [
        "(h.cmp_id = '$escCmp' OR h.cmp_id = '')",
        "h.wo_type LIKE 'PROJECT%'"
    ];
    if ($dt1 !== '') $where[] = "h.wo_dt >= '" . $koneksi->real_escape_string($dt1) . "'";
    if ($dt2 !== '') $where[] = "h.wo_dt <= '" . $koneksi->real_escape_string($dt2) . "'";
    if ($dept !== '') $where[] = "h.dept = '" . $koneksi->real_escape_string($dept) . "'";
    if ($woNo !== '') $where[] = "h.wo_no = '" . $koneksi->real_escape_string($woNo) . "'";
    if ($status === 'O' || $status === 'C') $where[] = "h.status = '" . $koneksi->real_escape_string($status) . "'";
    if ($q !== '') {
        $escQ = $koneksi->real_escape_string($q);
        $where[] = "(h.wo_no LIKE '%$escQ%' OR h.target_kode LIKE '%$escQ%' OR h.note LIKE '%$escQ%' OR d.kode_barang LIKE '%$escQ%' OR m.URAIAN LIKE '%$escQ%')";
    }
    $whereSql = implode(' AND ', $where);

    $sql = "SELECT h.id AS wo_id, h.wo_no, h.wo_dt, h.dept, h.wo_type, h.status, h.note, h.set_by,
                   h.target_kode, h.target_qty, h.target_klas, h.target_modul, h.completed_no_bukti,
                   tm.URAIAN AS target_nama, COALESCE(tm.KODE_SATUAN, 'SET') AS target_sat,
                   d.seq, d.kode_barang, COALESCE(m.URAIAN, d.kode_barang) AS nama_barang,
                   COALESCE(NULLIF(d.klas,''), m.KLAS, 'Raw Materials') AS klas,
                   COALESCE(NULLIF(d.sat,''), m.KODE_SATUAN, 'PCE') AS sat,
                   COALESCE(d.qty, 0) AS qty_bom,
                   COALESCE(d.qty_taken, 0) AS qty_taken_wo,
                   CASE WHEN COALESCE(d.harga,0) > 0 THEN d.harga ELSE COALESCE(m.hpp, m.UNIT_PRICE, 0) END AS plan_harga
            FROM bc_wo_hdr h
            LEFT JOIN bc_material tm ON h.target_kode = tm.KODE_BARANG AND (tm.cmp_id = '$escCmp' OR tm.cmp_id = '')
            LEFT JOIN bc_wo_dtl d ON h.id = d.id_hdr
            LEFT JOIN bc_material m ON d.kode_barang = m.KODE_BARANG AND (m.cmp_id = '$escCmp' OR m.cmp_id = '')
            WHERE $whereSql
            ORDER BY h.wo_dt DESC, h.wo_no DESC, d.seq ASC
            LIMIT 1000";
    $res = $koneksi->query($sql);

    $rawRows = [];
    $woSet = [];
    $woMeta = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $rawRows[] = $r;
            if (!empty($r['wo_no'])) {
                $w20 = substr($r['wo_no'], 0, 20);
                $woSet[$w20] = "'" . $koneksi->real_escape_string($w20) . "'";
                if (!isset($woMeta[$r['wo_no']])) {
                    $woMeta[$r['wo_no']] = [
                        'wo_no' => $r['wo_no'],
                        'wo_dt' => $r['wo_dt'],
                        'dept'  => $r['dept'],
                        'status'=> $r['status'],
                        'target_kode' => $r['target_kode'],
                        'target_qty'  => floatval($r['target_qty'] ?: 0)
                    ];
                }
            }
        }
    }

    // Aggregate actual bc_issue_hdr + bc_issue_dtl per (wo_no, kode_barang) for AB='B' and receipts AB='A'
    $actualOutMap = []; // [wo20|kode] => ['qty'=>..., 'cost'=>..., 'docs'=>[]]
    $receiptMap   = []; // [wo20] => ['qty'=>..., 'docs'=>[]]
    $issueDetails = []; // Raw chronological issue log rows

    if (!empty($woSet)) {
        $inWo = implode(',', array_values($woSet));
        $sqlIss = "SELECT ih.wo_no, ih.no_bukti, ih.tgl, ih.AB, ih.klas, ih.dept, ih.pic,
                          idt.kode_barang, idt.nama_barang, idt.sat, idt.qty,
                          CASE WHEN COALESCE(idt.harga,0) > 0 THEN idt.harga ELSE COALESCE(mm.hpp, mm.UNIT_PRICE, 0) END AS harga
                   FROM bc_issue_hdr ih
                   JOIN bc_issue_dtl idt ON ih.id = idt.id_hdr
                   LEFT JOIN bc_material mm ON idt.kode_barang = mm.KODE_BARANG AND (mm.cmp_id = '$escCmp' OR mm.cmp_id = '')
                   WHERE (ih.cmp_id = '$escCmp' OR ih.cmp_id = '')
                     AND (ih.iscancel IS NULL OR ih.iscancel <> 'Y')
                     AND ih.wo_no IN ($inWo)
                   ORDER BY ih.tgl DESC, ih.no_bukti DESC, idt.seq ASC";
        $resIss = $koneksi->query($sqlIss);
        if ($resIss) {
            while ($ir = $resIss->fetch_assoc()) {
                $ir['qty'] = floatval($ir['qty'] ?: 0);
                $ir['harga'] = floatval($ir['harga'] ?: 0);
                $ir['subtotal'] = round($ir['qty'] * $ir['harga'], 2);
                $issueDetails[] = $ir;

                $w20 = $ir['wo_no'];
                if ($ir['AB'] === 'B') {
                    $k = $w20 . '|' . $ir['kode_barang'];
                    if (!isset($actualOutMap[$k])) {
                        $actualOutMap[$k] = ['qty' => 0, 'cost' => 0, 'docs' => []];
                    }
                    $actualOutMap[$k]['qty']  += $ir['qty'];
                    $actualOutMap[$k]['cost'] += $ir['subtotal'];
                    $actualOutMap[$k]['docs'][$ir['no_bukti']] = $ir['no_bukti'];
                } elseif ($ir['AB'] === 'A') {
                    if (!isset($receiptMap[$w20])) {
                        $receiptMap[$w20] = ['qty' => 0, 'docs' => []];
                    }
                    $receiptMap[$w20]['qty'] += $ir['qty'];
                    $receiptMap[$w20]['docs'][$ir['no_bukti']] = $ir['no_bukti'];
                }
            }
        }
    }

    $rows = [];
    $totBom = 0; $totActualQty = 0; $totActualCost = 0;
    $seenWo = []; $openCnt = 0; $doneCnt = 0; $receiptQtySum = 0;

    foreach ($rawRows as $rr) {
        $wNo = $rr['wo_no'];
        $w20 = substr($wNo, 0, 20);
        if (!isset($seenWo[$wNo])) {
            $seenWo[$wNo] = true;
            if (strtoupper($rr['status'] ?? '') === 'C') $doneCnt++;
            else $openCnt++;
            $receiptQtySum += floatval($receiptMap[$w20]['qty'] ?? 0);
        }

        if (empty($rr['kode_barang'])) continue;
        $k = $w20 . '|' . $rr['kode_barang'];
        $act = $actualOutMap[$k] ?? ['qty' => 0, 'cost' => 0, 'docs' => []];
        $rec = $receiptMap[$w20] ?? ['qty' => 0, 'docs' => []];

        $qBom = floatval($rr['qty_bom']);
        $qAct = floatval($act['qty']);
        $cAct = floatval($act['cost']);
        $avgH = ($qAct > 0) ? round($cAct / $qAct, 2) : floatval($rr['plan_harga']);

        $totBom        += $qBom;
        $totActualQty  += $qAct;
        $totActualCost += $cAct;

        $rows[] = [
            'wo_no'        => $wNo,
            'wo_dt'        => $rr['wo_dt'],
            'dept'         => $rr['dept'],
            'status'       => $rr['status'],
            'target_kode'  => $rr['target_kode'],
            'target_nama'  => $rr['target_nama'] ?: $rr['target_kode'],
            'target_qty'   => floatval($rr['target_qty'] ?: 1),
            'target_sat'   => $rr['target_sat'],
            'target_modul' => $rr['target_modul'],
            'kode_barang'  => $rr['kode_barang'],
            'nama_barang'  => $rr['nama_barang'],
            'klas'         => $rr['klas'],
            'sat'          => $rr['sat'],
            'qty_bom'      => $qBom,
            'qty_actual'   => $qAct,
            'qty_sisa'     => max(0, $qBom - $qAct),
            'harga'        => $avgH,
            'total_cost'   => round($cAct, 2),
            'bppb_docs'    => array_values($act['docs']),
            'receipt_docs' => array_values($rec['docs']),
            'receipt_qty'  => floatval($rec['qty'])
        ];
    }

    // List dropdown options of all Project WOs
    $woOptRes = $koneksi->query("SELECT wo_no, target_kode, dept, status FROM bc_wo_hdr WHERE (cmp_id = '$escCmp' OR cmp_id = '') AND wo_type LIKE 'PROJECT%' ORDER BY wo_dt DESC, id DESC LIMIT 200");
    $woOptions = [];
    if ($woOptRes) {
        while ($wo = $woOptRes->fetch_assoc()) $woOptions[] = $wo;
    }

    echo json_encode([
        'status'        => 'OK',
        'summary'       => [
            'total_wo'       => count($seenWo),
            'open_wo'        => $openCnt,
            'completed_wo'   => $doneCnt,
            'total_bom_qty'  => round($totBom, 4),
            'total_out_qty'  => round($totActualQty, 4),
            'total_out_cost' => round($totActualCost, 2),
            'total_rec_qty'  => round($receiptQtySum, 4)
        ],
        'rows'          => $rows,
        'issue_details' => $issueDetails,
        'wo_options'    => $woOptions
    ]);
    exit;
}

// 6. AJAX: DETAIL TRANSAKSI UNTUK EDIT / LOAD DI ENTRI TAB
if ($action === 'detail') {
    header('Content-Type: application/json; charset=utf-8');
    $id = trim($_GET['id'] ?? '');
    $escId = $koneksi->real_escape_string($id);
    $escCmp = $koneksi->real_escape_string($cmp_id);

    $hdrRes = $koneksi->query("SELECT * FROM bc_issue_hdr WHERE id = '$escId' AND (cmp_id = '$escCmp' OR cmp_id = '') LIMIT 1");
    $hdr = $hdrRes ? $hdrRes->fetch_assoc() : null;
    if (!$hdr) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Transaksi tidak ditemukan.']);
        exit;
    }

    $dtlRes = $koneksi->query("SELECT d.*, m.POS_TARIF AS hs_code 
                              FROM bc_issue_dtl d
                              LEFT JOIN bc_material m ON d.kode_barang = m.KODE_BARANG AND (m.cmp_id = '$escCmp' OR m.cmp_id = '')
                              WHERE d.id_hdr = '$escId' 
                              ORDER BY d.seq ASC, d.id ASC");
    $details = [];
    if ($dtlRes) {
        while ($r = $dtlRes->fetch_assoc()) {
            $curStok = get_stok_material($koneksi, $r['kode_barang'], $hdr['tgl'], $cmp_id);
            $r['stok'] = $curStok;
            $details[] = $r;
        }
    }

    echo json_encode(['status' => 'OK', 'header' => $hdr, 'details' => $details]);
    exit;
}

// 7. AJAX: LIST DATA BROWSE (Mengadopsi d_mutasi_prod_data.srd)
if ($action === 'list') {
    header('Content-Type: application/json; charset=utf-8');
    $dt1    = trim($_GET['dt1'] ?? date('Y-m-01'));
    $dt2    = trim($_GET['dt2'] ?? date('Y-m-d'));
    $search = trim($_GET['q'] ?? '');
    $dept   = trim($_GET['dept'] ?? '');
    $klas   = trim($_GET['klas'] ?? '');
    $ab     = trim($_GET['ab'] ?? '');
    $escCmp = $koneksi->real_escape_string($cmp_id);

    $where = ["(a.cmp_id = '$escCmp' OR a.cmp_id = '')"];
    if (!empty($dt1) && !empty($dt2)) {
        $where[] = "a.tgl BETWEEN '" . $koneksi->real_escape_string($dt1) . "' AND '" . $koneksi->real_escape_string($dt2) . "'";
    }
    if (!empty($dept)) {
        $deptAliasMap = [
            'Moldshop'     => ['Moldshop', 'MOLDSHOP', 'FI85'],
            'Maintenance'  => ['Maintenance', 'MAINTENANCE', 'FI86'],
            'Production'   => ['Production', 'PRODUKSI', 'PR1', 'FI87'],
            'GA/Secretary' => ['GA/Secretary', 'GA', 'FI88'],
            'IT'           => ['IT', 'FI89'],
            'HRD'          => ['HRD', 'FI90'],
            'Lean'         => ['Lean', 'FI91'],
            'QA/QC/HSE'    => ['QA/QC/HSE', 'QC', 'FI92'],
            'LAB'          => ['LAB', 'FI93'],
            'Dev'          => ['Dev', 'FI94'],
            'Automation'   => ['Automation', 'AUTOMATION', 'FI96']
        ];
        if (isset($deptAliasMap[$dept])) {
            $inVals = array_map(fn($v) => "'" . $koneksi->real_escape_string($v) . "'", $deptAliasMap[$dept]);
            $where[] = "a.dept IN (" . implode(',', $inVals) . ")";
        } else {
            $where[] = "a.dept = '" . $koneksi->real_escape_string($dept) . "'";
        }
    }
    if (!empty($klas)) {
        $where[] = "a.klas = '" . $koneksi->real_escape_string($klas) . "'";
    }
    if (!empty($ab)) {
        $where[] = "a.AB = '" . $koneksi->real_escape_string($ab) . "'";
    }
    if (!empty($search)) {
        $s = $koneksi->real_escape_string($search);
        $where[] = "(a.no_bukti LIKE '%$s%' OR a.wo_no LIKE '%$s%' OR a.pic LIKE '%$s%' OR b.kode_barang LIKE '%$s%' OR b.nama_barang LIKE '%$s%')";
    }

    $whereSql = implode(' AND ', $where);

    $sql = "SELECT 
        b.id_hdr, a.tgl, a.no_bukti, a.dept, a.AB, a.klas, a.pic, a.wo_no, a.fg AS job,
        b.id, b.kode_barang, COALESCE(b.nama_barang, '') AS nama_barang, b.qty, b.sat, b.note, b.setby, b.harga
    FROM bc_issue_hdr a
    JOIN bc_issue_dtl b ON a.id = b.id_hdr AND (b.cmp_id = a.cmp_id OR b.cmp_id = '' OR a.cmp_id = '')
    WHERE $whereSql
    ORDER BY a.tgl DESC, a.no_bukti DESC, b.seq ASC
    LIMIT 500";

    $res = $koneksi->query($sql);
    $data = [];
    $hdrIds = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $hid = $r['id_hdr'] ?? '';
            if ($hid !== '') $hdrIds[$hid] = true;
            $data[] = $r;
        }
    }

    // Hitung total_items & total_qty HANYA untuk header yang tampil (menghindari N+1 subquery jutaan baris sebelum LIMIT)
    $hdrStats = [];
    if (!empty($hdrIds)) {
        $inHdr = implode(',', array_map(fn($h) => "'" . $koneksi->real_escape_string($h) . "'", array_keys($hdrIds)));
        $qSt = $koneksi->query("SELECT id_hdr, COUNT(1) AS total_items, COALESCE(SUM(qty), 0) AS total_qty FROM bc_issue_dtl WHERE id_hdr IN ($inHdr) AND (cmp_id = '$escCmp' OR cmp_id = '') GROUP BY id_hdr");
        if ($qSt) {
            while ($st = $qSt->fetch_assoc()) {
                $hdrStats[$st['id_hdr']] = $st;
            }
        }
    }
    foreach ($data as &$row) {
        $st = $hdrStats[$row['id_hdr'] ?? ''] ?? null;
        $row['total_items'] = $st ? $st['total_items'] : '1';
        $row['total_qty']   = $st ? $st['total_qty'] : ($row['qty'] ?? '0');
    }
    unset($row);

    echo json_encode([
        'status' => 'OK',
        'data' => $data,
        'count' => count($data)
    ]);
    exit;
}

// 8. AJAX: TRACE DOKUMEN BC (Mengadopsi d_issue_aju.srd & d_trace_issue.srd)
if ($action === 'trace_data') {
    header('Content-Type: application/json; charset=utf-8');
    $kode_barang = trim($_GET['kode_barang'] ?? '');
    $id_issue    = trim($_GET['id_issue'] ?? '');
    $escCmp      = $koneksi->real_escape_string($cmp_id);
    $escKode     = $koneksi->real_escape_string($kode_barang);

    $traces = [];
    $traceSource = 'none';
    $bomInfo = null;

    try {
        // 1. Cek alokasi spesifik di bc_issue_aju jika ada
        if (!empty($id_issue)) {
            $escIdIssue = $koneksi->real_escape_string($id_issue);
            $qAju = $koneksi->query("SELECT 
                COALESCE(jenis_bc, 'BC') AS KODE_DOKUMEN_PABEAN,
                COALESCE(nama_bs, '-') AS SUPPLIER,
                nomor_aju AS NOMOR_AJU,
                no_daftar AS NOMOR_DAFTAR,
                tgl_daftar AS TANGGAL_DAFTAR,
                seri_barang AS SERI_BARANG,
                kode_brg AS KODE_BARANG,
                nama_brg AS URAIAN,
                sat AS SAT,
                qty_use AS REAL_QTY,
                harga AS HARGA
            FROM bc_issue_aju
            WHERE id_issue = '$escIdIssue' AND (cmp_id = '$escCmp' OR cmp_id = '')");
            if ($qAju && $qAju->num_rows > 0) {
                while ($r = $qAju->fetch_assoc()) {
                    $traces[] = $r;
                }
                $traceSource = 'issue_aju';
            }
        }

        // 2. Fallback: Telusuri dokumen pemasukan pabean (Inbound BC 2.3, 2.7, 4.0) dari bc_1ab2
        if (empty($traces) && !empty($escKode)) {
            $sql = "SELECT 
                COALESCE(a.BC, 'BC') AS KODE_DOKUMEN_PABEAN,
                COALESCE(a.NAMA_BS, '-') AS SUPPLIER,
                a.NOMOR_AJU,
                a.NOMOR_DAFTAR,
                a.TANGGAL_DAFTAR,
                a.SERI_BARANG,
                a.KODE_BARANG,
                a.URAIAN,
                a.UNIT AS SAT,
                a.QTY_AKTUAL AS REAL_QTY,
                a.HARGA_PENYERAHAN AS HARGA
            FROM bc_1ab2 a
            WHERE a.ab = 'A' AND a.KODE_BARANG = '$escKode' AND (a.cmp_id = '$escCmp' OR a.cmp_id = '')
            ORDER BY a.TANGGAL_DAFTAR DESC, a.NOMOR_DAFTAR DESC
            LIMIT 25";

            $res = $koneksi->query($sql);
            if ($res && $res->num_rows > 0) {
                while ($r = $res->fetch_assoc()) {
                    $traces[] = $r;
                }
                $traceSource = 'inbound_direct';
            }
        }

        // 3. Fallback: Jika barang adalah Finished Goods / WIP (hasil produksi), telusuri bahan bakunya via BOM
        if (empty($traces) && !empty($escKode)) {
            $qBom = $koneksi->query("SELECT komponen, req_qty FROM bc_ceisa_bom WHERE kode_barang = '$escKode' AND (cmp_id = '$escCmp' OR cmp_id = '') LIMIT 10");
            if ($qBom && $qBom->num_rows > 0) {
                $bomComponents = [];
                while ($rb = $qBom->fetch_assoc()) {
                    $bomComponents[] = $rb;
                }
                if (!empty($bomComponents)) {
                    $kompCodes = array_map(function($c) use ($koneksi) { return "'" . $koneksi->real_escape_string($c['komponen']) . "'"; }, $bomComponents);
                    $sqlBomTrace = "SELECT 
                        COALESCE(a.BC, 'BC') AS KODE_DOKUMEN_PABEAN,
                        COALESCE(a.NAMA_BS, '-') AS SUPPLIER,
                        a.NOMOR_AJU,
                        a.NOMOR_DAFTAR,
                        a.TANGGAL_DAFTAR,
                        a.SERI_BARANG,
                        a.KODE_BARANG,
                        CONCAT('[BOM BB] ', a.URAIAN) AS URAIAN,
                        a.UNIT AS SAT,
                        a.QTY_AKTUAL AS REAL_QTY,
                        a.HARGA_PENYERAHAN AS HARGA
                    FROM bc_1ab2 a
                    WHERE a.ab = 'A' AND a.KODE_BARANG IN (" . implode(',', $kompCodes) . ") AND (a.cmp_id = '$escCmp' OR a.cmp_id = '')
                    ORDER BY a.TANGGAL_DAFTAR DESC
                    LIMIT 25";
                    $resBomTrace = $koneksi->query($sqlBomTrace);
                    if ($resBomTrace && $resBomTrace->num_rows > 0) {
                        while ($r = $resBomTrace->fetch_assoc()) {
                            $traces[] = $r;
                        }
                        $traceSource = 'inbound_bom';
                        $bomInfo = "Ditelusuri melalui Bahan Baku BOM (" . count($bomComponents) . " komponen)";
                    }
                }
            }
        }
    } catch (\Throwable $e) {
        $traces = [];
    }

    echo json_encode([
        'status'       => 'OK',
        'traces'       => $traces,
        'trace_source' => $traceSource,
        'bom_info'     => $bomInfo,
        'count'        => count($traces)
    ]);
    exit;
}

// 9. AJAX: HAPUS TRANSAKSI
if ($action === 'delete') {
    header('Content-Type: application/json; charset=utf-8');
    $id = trim($_POST['id'] ?? '');
    if (empty($id)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'ID Transaksi tidak boleh kosong!']);
        exit;
    }
    $escId = $koneksi->real_escape_string($id);
    $escCmp = $koneksi->real_escape_string($cmp_id);

    $koneksi->begin_transaction();
    try {
        $hdrInfoRes = $koneksi->query("SELECT wo_no, AB FROM bc_issue_hdr WHERE id = '$escId' AND (cmp_id = '$escCmp' OR cmp_id = '') LIMIT 1");
        $hdrInfo    = $hdrInfoRes ? $hdrInfoRes->fetch_assoc() : null;

        $koneksi->query("DELETE FROM bc_issue_dtl WHERE id_hdr = '$escId' AND (cmp_id = '$escCmp' OR cmp_id = '')");
        $koneksi->query("DELETE FROM bc_issue_hdr WHERE id = '$escId' AND (cmp_id = '$escCmp' OR cmp_id = '')");

        // Sinkronisasi kembali progres Project WO jika dokumen Issue ini terkait wo_no
        if ($hdrInfo && !empty($hdrInfo['wo_no'])) {
            $safeWo = $koneksi->real_escape_string($hdrInfo['wo_no']);
            $woHdrRes = $koneksi->query("SELECT id FROM bc_wo_hdr WHERE wo_no = '$safeWo' AND wo_type LIKE 'PROJECT%' AND (cmp_id = '$escCmp' OR cmp_id = '') LIMIT 1");
            if ($woHdrRes && $woRow = $woHdrRes->fetch_assoc()) {
                $escWoId = $koneksi->real_escape_string($woRow['id']);
                // Hitung ulang qty_taken dari sisa bc_issue_hdr AB='B'
                $koneksi->query("UPDATE bc_wo_dtl d
                    LEFT JOIN (
                        SELECT idt.kode_barang, SUM(idt.qty) AS sum_q
                        FROM bc_issue_hdr ih
                        JOIN bc_issue_dtl idt ON ih.id = idt.id_hdr
                        WHERE ih.wo_no = '$safeWo' AND ih.AB = 'B'
                          AND (ih.cmp_id = '$escCmp' OR ih.cmp_id = '')
                          AND (ih.iscancel IS NULL OR ih.iscancel <> 'Y')
                        GROUP BY idt.kode_barang
                    ) s ON d.kode_barang = s.kode_barang
                    SET d.qty_taken = COALESCE(s.sum_q, 0),
                        d.status = CASE WHEN COALESCE(s.sum_q, 0) >= COALESCE(d.qty, 0) THEN 'C' ELSE 'O' END
                    WHERE d.id_hdr = '$escWoId'");

                // Jika tidak ada lagi dokumen AB='A' untuk WO ini, kembalikan status ke OPEN ('O')
                $chkRec = $koneksi->query("SELECT COUNT(1) AS cnt FROM bc_issue_hdr
                    WHERE wo_no = '$safeWo' AND AB = 'A'
                      AND (cmp_id = '$escCmp' OR cmp_id = '')
                      AND (iscancel IS NULL OR iscancel <> 'Y')");
                $recLeft = ($chkRec && $rr = $chkRec->fetch_assoc()) ? intval($rr['cnt']) : 0;
                if ($recLeft === 0) {
                    $koneksi->query("UPDATE bc_wo_hdr SET status = 'O', completed_no_bukti = NULL, completed_id_hdr = NULL WHERE id = '$escWoId'");
                }
            }
        }

        $koneksi->commit();
        echo json_encode(['status' => 'OK', 'message' => 'Transaksi berhasil dihapus.']);
    } catch (Exception $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => $e->getMessage()]);
    }
    exit;
}

// 10. CETAK FORMULIR RESMI BPPB (BUKTI PENGELUARAN / PENERIMAAN BARANG)
if ($action === 'print') {
    $id = trim($_GET['id'] ?? '');
    $escId = $koneksi->real_escape_string($id);
    $escCmp = $koneksi->real_escape_string($cmp_id);

    $hdrRes = $koneksi->query("SELECT * FROM bc_issue_hdr WHERE id = '$escId' AND (cmp_id = '$escCmp' OR cmp_id = '') LIMIT 1");
    $hdr = $hdrRes ? $hdrRes->fetch_assoc() : null;

    $dtlRes = $koneksi->query("SELECT * FROM bc_issue_dtl WHERE id_hdr = '$escId' ORDER BY seq ASC, id ASC");
    $items = [];
    $totalQty = 0;
    $totalNilai = 0;
    if ($dtlRes) {
        while ($r = $dtlRes->fetch_assoc()) {
            $items[] = $r;
            $totalQty += floatval($r['qty'] ?: 0);
            $totalNilai += (floatval($r['qty'] ?: 0) * floatval($r['harga'] ?: 0));
        }
    }

    $docTitle = ($hdr['AB'] === 'A') ? 'BUKTI PENERIMAAN HASIL PRODUKSI' : 'BUKTI PENGELUARAN BARANG (BPPB)';
    $subTitle = ($hdr['AB'] === 'A') ? 'Bukti Masuk Gudang / Mutasi Hasil Produksi' : 'Bukti Pengeluaran Material ke Bagian Produksi';
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <title><?= htmlspecialchars($docTitle . ' - ' . ($hdr['no_bukti'] ?? '')) ?></title>
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
        <style>
            @page { size: A4 portrait; margin: 12mm 15mm; }
            body {
                font-family: 'Poppins', 'Source Sans Pro', sans-serif;
                font-size: 10px;
                color: #000;
                background: #fff;
                margin: 0;
                padding: 15px;
            }
            .print-header {
                display: flex;
                align-items: center;
                justify-content: space-between;
                border-bottom: 2px solid #000;
                padding-bottom: 8px;
                margin-bottom: 12px;
            }
            .company-info { display: flex; align-items: center; gap: 12px; }
            .company-info img { height: 50px; max-width: 140px; object-fit: contain; }
            .company-text h2 { margin: 0; font-size: 14px; font-weight: 700; text-transform: uppercase; }
            .company-text p { margin: 2px 0 0; font-size: 9px; color: #333; line-height: 1.3; }
            .doc-title-block { text-align: right; }
            .doc-title-block h3 { margin: 0; font-size: 13px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; }
            .doc-title-block span { font-size: 9px; color: #555; }
            .meta-table { width: 100%; border-collapse: collapse; margin-bottom: 12px; font-size: 9.5px; }
            .meta-table td { padding: 3px 6px; }
            .meta-label { font-weight: 600; width: 110px; color: #222; }
            .meta-val { width: 220px; }
            .item-table { width: 100%; border-collapse: collapse; font-size: 9.5px; margin-bottom: 15px; }
            .item-table th { background: #f0f0f0; border: 1px solid #000; padding: 4px 6px; font-size: 9px; font-weight: 600; text-transform: uppercase; }
            .item-table td { border: 1px solid #000; padding: 3px 6px; }
            .text-center { text-align: center; }
            .text-right { text-align: right; }
            .sign-table { width: 100%; border-collapse: collapse; margin-top: 25px; page-break-inside: avoid; }
            .sign-table td { width: 25%; text-align: center; font-size: 9.5px; padding: 4px; vertical-align: top; }
            .sign-box { height: 60px; }
            .sign-name { font-weight: 600; text-decoration: underline; }
            @media print {
                .no-print { display: none !important; }
                body { padding: 0; }
            }
        </style>
    </head>
    <body>
        <div class="no-print" style="margin-bottom: 15px; display: flex; gap: 8px;">
            <button onclick="window.print()" style="padding: 6px 14px; font-weight: 600; background: #1890ff; color: #fff; border: none; border-radius: 3px; cursor: pointer;">🖨️ Cetak Dokumen</button>
            <button onclick="window.close()" style="padding: 6px 14px; background: #eee; border: 1px solid #ccc; border-radius: 3px; cursor: pointer;">Tutup</button>
        </div>

        <div class="print-header">
            <div class="company-info">
                <img src="<?= htmlspecialchars($companyInfo['logo']) ?>" alt="Logo">
                <div class="company-text">
                    <h2><?= htmlspecialchars($companyInfo['cmp_name']) ?></h2>
                    <p><?= htmlspecialchars($companyInfo['alamat']) ?></p>
                    <p>NPWP: <?= htmlspecialchars($companyInfo['npwp']) ?></p>
                </div>
            </div>
            <div class="doc-title-block">
                <h3><?= htmlspecialchars($docTitle) ?></h3>
                <span><?= htmlspecialchars($subTitle) ?></span>
            </div>
        </div>

        <table class="meta-table">
            <tr>
                <td class="meta-label">Nomor Bukti / SJ</td>
                <td class="meta-val">: <strong><?= htmlspecialchars($hdr['no_bukti'] ?? '-') ?></strong></td>
                <td class="meta-label">Tanggal Transaksi</td>
                <td class="meta-val">: <?= htmlspecialchars($hdr['tgl'] ?? date('Y-m-d')) ?></td>
            </tr>
            <tr>
                <td class="meta-label">Departemen</td>
                <td class="meta-val">: <?= htmlspecialchars($hdr['dept'] ?? 'PRODUKSI') ?></td>
                <td class="meta-label">Nomor WO / SPK</td>
                <td class="meta-val">: <?= htmlspecialchars($hdr['wo_no'] ?: '-') ?></td>
            </tr>
            <tr>
                <td class="meta-label">Klasifikasi Barang</td>
                <td class="meta-val">: <?= htmlspecialchars($hdr['klas'] ?? '-') ?></td>
                <td class="meta-label">PIC / Petugas</td>
                <td class="meta-val">: <?= htmlspecialchars($hdr['pic'] ?: '-') ?></td>
            </tr>
            <tr>
                <td class="meta-label">Catatan / Job</td>
                <td class="meta-val" colspan="3">: <?= htmlspecialchars(($hdr['fg'] ? 'Job: ' . $hdr['fg'] . ' | ' : '') . ($hdr['note'] ?: '-')) ?></td>
            </tr>
        </table>

        <table class="item-table">
            <thead>
                <tr>
                    <th style="width: 25px;">#</th>
                    <th style="width: 140px;">Kode Barang</th>
                    <th>Nama / Uraian Barang</th>
                    <th style="width: 50px;" class="text-center">Sat</th>
                    <th style="width: 75px;" class="text-right">Qty Mutasi</th>
                    <th style="width: 85px;" class="text-right">Harga Satuan</th>
                    <th style="width: 95px;" class="text-right">Total Nilai</th>
                    <th style="width: 120px;">Keterangan</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($items)): ?>
                    <?php $no = 1; foreach ($items as $it): 
                        $qty = floatval($it['qty'] ?: 0);
                        $hrg = floatval($it['harga'] ?: 0);
                        $sub = $qty * $hrg;
                    ?>
                        <tr>
                            <td class="text-center"><?= $no++ ?></td>
                            <td><strong><?= htmlspecialchars($it['kode_barang']) ?></strong></td>
                            <td><?= htmlspecialchars($it['nama_barang']) ?></td>
                            <td class="text-center"><?= htmlspecialchars($it['sat'] ?: 'PCE') ?></td>
                            <td class="text-right"><strong><?= number_format($qty, 2, ',', '.') ?></strong></td>
                            <td class="text-right"><?= ($hrg > 0) ? number_format($hrg, 2, ',', '.') : '-' ?></td>
                            <td class="text-right"><?= ($sub > 0) ? number_format($sub, 2, ',', '.') : '-' ?></td>
                            <td><?= htmlspecialchars($it['note'] ?: '-') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="8" class="text-center">Tidak ada rincian item barang.</td></tr>
                <?php endif; ?>
            </tbody>
            <tfoot>
                <tr style="background: #fafafa; font-weight: 600;">
                    <td colspan="4" class="text-right">TOTAL:</td>
                    <td class="text-right"><?= number_format($totalQty, 2, ',', '.') ?></td>
                    <td></td>
                    <td class="text-right"><?= ($totalNilai > 0) ? number_format($totalNilai, 2, ',', '.') : '-' ?></td>
                    <td><?= count($items) ?> Item</td>
                </tr>
            </tfoot>
        </table>

        <table class="sign-table">
            <tr>
                <td>
                    Dibuat Oleh,<br><strong>Petugas Gudang / PIC</strong>
                    <div class="sign-box"></div>
                    <div class="sign-name">( <?= htmlspecialchars($hdr['pic'] ?: '.....................') ?> )</div>
                    <span>Tgl: <?= date('d/m/Y') ?></span>
                </td>
                <td>
                    Diserahkan Oleh,<br><strong>Staff Logistik / Pengirim</strong>
                    <div class="sign-box"></div>
                    <div class="sign-name">( ..................... )</div>
                    <span>Tgl: .....................</span>
                </td>
                <td>
                    Diterima Oleh,<br><strong>Bagian <?= htmlspecialchars($hdr['dept'] ?? 'Produksi') ?></strong>
                    <div class="sign-box"></div>
                    <div class="sign-name">( ..................... )</div>
                    <span>Tgl: .....................</span>
                </td>
                <td>
                    Mengetahui,<br><strong>Kepala Bagian / PPIC</strong>
                    <div class="sign-box"></div>
                    <div class="sign-name">( ..................... )</div>
                    <span>Tgl: .....................</span>
                </td>
            </tr>
        </table>

        <div style="margin-top: 20px; font-size: 8.5px; color: #888; text-align: right;">
            Dicetak otomatis oleh CEISA 4.0 ERP Hub | Waktu: <?= date('Y-m-d H:i:s') ?> | User: <?= htmlspecialchars($sessionUser) ?>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// Daftar Departemen Resmi PT Framas Indonesia (disamakan 100% dengan Master Barang, tanpa kode FIxx)
$deptList = [
    ['kode' => 'Moldshop',     'nama_dept' => 'Moldshop',     'icon' => 'fa-industry',      'color' => '#fa8c16'],
    ['kode' => 'Maintenance',  'nama_dept' => 'Maintenance',  'icon' => 'fa-wrench',        'color' => '#f5222d'],
    ['kode' => 'Production',   'nama_dept' => 'Production',   'icon' => 'fa-gears',         'color' => '#13c2c2'],
    ['kode' => 'GA/Secretary', 'nama_dept' => 'GA/Secretary', 'icon' => 'fa-folder-open',   'color' => '#eb2f96'],
    ['kode' => 'IT',           'nama_dept' => 'IT',           'icon' => 'fa-laptop-code',   'color' => '#2f54eb'],
    ['kode' => 'HRD',          'nama_dept' => 'HRD',          'icon' => 'fa-users',         'color' => '#722ed1'],
    ['kode' => 'Lean',         'nama_dept' => 'Lean',         'icon' => 'fa-chart-line',    'color' => '#52c41a'],
    ['kode' => 'QA/QC/HSE',    'nama_dept' => 'QA/QC/HSE',    'icon' => 'fa-shield-halved', 'color' => '#faad14'],
    ['kode' => 'LAB',          'nama_dept' => 'LAB',          'icon' => 'fa-flask',         'color' => '#1890ff'],
    ['kode' => 'Dev',          'nama_dept' => 'Dev',          'icon' => 'fa-lightbulb',     'color' => '#fa541c'],
    ['kode' => 'Automation',   'nama_dept' => 'Automation',   'icon' => 'fa-robot',         'color' => '#1d39c4']
];
$validOfficialDeptNames = array_column($deptList, 'nama_dept');
if ($savedStDept === '' || !in_array($savedStDept, $validOfficialDeptNames, true)) {
    $savedStDept = '';
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Mutasi Produksi (TPB-ERP w_issue) - <?= htmlspecialchars($companyInfo['cmp_name']) ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <script>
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
    <link rel="stylesheet" href="/assets/sweetalert2.min.css">
    <script src="/assets/sweetalert2.all.min.js"></script>
    <script src="/assets/sweetalert-theme.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
    <link rel="stylesheet" href="/assets/ant_grid.css">
    <script src="/assets/ant_grid.js"></script>
    <style>
        :root, html[data-theme='light'], body[data-theme='light'] {
            --bg-base: #f0f2f5;
            --bg-card: #ffffff;
            --border-color: #d9d9d9;
            --border-table: #e8e8e8;
            --text-main: #262626;
            --text-muted: #8c8c8c;
            --primary: #1890ff;
            --primary-hover: #40a9ff;
            --success: #52c41a;
            --warning: #faad14;
            --danger: #ff4d4f;
            --row-hover: #f0f7ff;
            --row-selected: #e6f7ff;
            --table-head-bg: #fafafa;
            --bg-input: #ffffff;
            --border-input: #d9d9d9;
            --banner-bg: #e6f7ff;
            --banner-border: #91d5ff;
            --banner-text: #0050b3;
            color-scheme: light;
        }
        [data-theme='dark'], html[data-theme='dark'], body[data-theme='dark'] {
            --bg-base: #141414;
            --bg-card: #1f1f1f;
            --border-color: #303030;
            --border-table: #303030;
            --text-main: rgba(255, 255, 255, 0.85);
            --text-muted: rgba(255, 255, 255, 0.45);
            --primary: #177ddc;
            --primary-hover: #1890ff;
            --success: #49aa19;
            --warning: #d89614;
            --danger: #a61d24;
            --row-hover: #262638;
            --row-selected: #111d2c;
            --table-head-bg: #1d1d1d;
            --bg-input: #141414;
            --border-input: #434343;
            --banner-bg: #111d2c;
            --banner-border: #15395b;
            --banner-text: #69c0ff;
            color-scheme: dark;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Poppins', 'Source Sans Pro', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background-color: var(--bg-base);
            color: var(--text-main);
            font-size: 9.5px;
            line-height: 1.4;
            padding: 6px;
            overflow: hidden;
            height: 100vh;
        }

        /* Portal Main Container with Left Vertical Tabs (PowerBuilder w_issue style) */
        .app-window {
            display: flex;
            height: calc(100vh - 12px);
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 3px;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.08);
        }

        /* Left Vertical Tab Strip (PowerBuilder Compact Vertical Text Style) */
        .vtab-strip {
            width: 34px;
            min-width: 34px;
            max-width: 34px;
            background: var(--table-head-bg);
            border-right: 1px solid var(--border-color);
            display: flex;
            flex-direction: column;
            align-items: center;
            user-select: none;
            padding: 0;
            transition: width 0.18s ease;
            z-index: 5;
        }
        .vtab-strip.expanded {
            width: 140px;
            min-width: 140px;
            max-width: 140px;
            align-items: stretch;
        }
        .vtab-header {
            width: 100%;
            height: 32px;
            padding: 0 8px;
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            font-weight: 700;
            font-size: 10.5px;
            color: var(--primary);
            cursor: pointer;
            overflow: hidden;
            white-space: nowrap;
        }
        .vtab-strip.expanded .vtab-header {
            justify-content: flex-start;
        }
        .vtab-btn {
            width: 100%;
            padding: 14px 2px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 8px;
            font-size: 9.5px;
            font-weight: 500;
            cursor: pointer;
            border-left: 2.5px solid transparent;
            color: var(--text-main);
            transition: all 0.18s ease;
            text-align: center;
            border-bottom: 1px solid var(--border-table);
            overflow: hidden;
        }
        .vtab-strip.expanded .vtab-btn {
            flex-direction: row;
            justify-content: flex-start;
            padding: 8px 12px;
            text-align: left;
        }
        .vtab-btn .vtab-text {
            writing-mode: vertical-rl;
            transform: rotate(180deg);
            letter-spacing: 0.8px;
            font-size: 9px;
            font-weight: 600;
            white-space: nowrap;
            text-transform: uppercase;
        }
        .vtab-strip.expanded .vtab-btn .vtab-text {
            writing-mode: horizontal-tb;
            transform: none;
            letter-spacing: normal;
            font-size: 9.5px;
            text-transform: none;
        }
        .vtab-btn:hover {
            background: var(--row-hover);
            color: var(--primary);
        }
        .vtab-btn.active {
            background: var(--bg-card);
            border-left-color: var(--primary);
            color: var(--primary);
            font-weight: 600;
        }
        .vtab-btn i { font-size: 13px; width: 14px; text-align: center; }

        .vtab-footer {
            margin-top: auto;
            width: 100%;
            display: flex;
            justify-content: center;
            padding: 6px;
            border-top: 1px solid var(--border-color);
        }

        /* Tab Content Area */
        .tab-content-area {
            flex: 1;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            background: var(--bg-card);
        }
        .tab-pane {
            display: none;
            flex-direction: column;
            height: 100%;
            overflow: hidden;
        }
        .tab-pane.active {
            display: flex;
        }

        /* Ant Design Compact Form Elements (Height 21px, Font 9.5px) */
        input[type="text"], input[type="date"], input[type="number"], select {
            font-family: inherit;
            font-size: 9.5px;
            height: 21px;
            padding: 0 6px;
            border-radius: 2px;
            border: 1px solid var(--border-input);
            background: var(--bg-input);
            color: var(--text-main);
            outline: none;
            line-height: 21px;
        }
        input:focus, select:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 2px rgba(24, 144, 255, 0.2);
        }
        input[readonly], select[disabled] {
            background: rgba(0, 0, 0, 0.04);
            cursor: not-allowed;
            color: var(--text-muted);
        }
        [data-theme='dark'] input[readonly], [data-theme='dark'] select[disabled] {
            background: rgba(255, 255, 255, 0.04);
        }

        /* Ant Design Buttons */
        .ant-btn {
            font-family: inherit;
            font-size: 9.5px;
            height: 21px;
            padding: 0 8px;
            border-radius: 2px;
            border: 1px solid var(--border-input);
            background: var(--bg-card);
            color: var(--text-main);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            white-space: nowrap;
            line-height: 1;
            transition: all 0.2s ease;
        }
        .ant-btn:hover {
            color: var(--primary);
            border-color: var(--primary);
        }
        .ant-btn-primary {
            background: var(--primary);
            border-color: var(--primary);
            color: #ffffff;
            font-weight: 500;
        }
        .ant-btn-primary:hover {
            background: var(--primary-hover);
            border-color: var(--primary-hover);
            color: #ffffff;
        }
        .ant-btn-danger {
            color: var(--danger);
            border-color: rgba(255, 77, 79, 0.3);
        }
        .ant-btn-danger:hover {
            background: var(--danger);
            border-color: var(--danger);
            color: #ffffff;
        }

        /* Top Department Card Bar (Identik ?tab=inv_material) */
        .kpi-dept-bar {
            display: flex;
            align-items: center;
            gap: 4px;
            padding: 5px 10px;
            background: rgba(0, 0, 0, 0.02);
            border-bottom: 1px solid var(--border-color);
            flex-wrap: wrap;
        }
        html[data-theme="dark"] .kpi-dept-bar {
            background: rgba(255, 255, 255, 0.03);
        }
        .kpi-dept-label {
            font-size: 9.5px;
            font-weight: 700;
            color: var(--text-muted);
            display: inline-flex;
            align-items: center;
            gap: 4px;
            margin-right: 2px;
            white-space: nowrap;
            text-transform: uppercase;
        }
        .kpi-dept-badge {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 4px;
            padding: 3px 8px;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            cursor: pointer;
            position: relative;
            transition: all 0.18s ease;
            white-space: nowrap;
            user-select: none;
            font-size: 9.5px;
            font-weight: 600;
            color: var(--text-main);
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
            font-size: 9.5px;
            font-weight: 900;
            margin-left: 1px;
        }
        .dept-active-chip {
            margin-left: auto;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 9px;
            font-weight: 700;
            background: rgba(24, 144, 255, 0.1);
            color: var(--primary);
            border: 1px solid rgba(24, 144, 255, 0.3);
            white-space: nowrap;
        }

        /* Top Radio Groupbox: Modul Issue (16 Radio Buttons in 8 columns) */
        .issue-modul-box {
            padding: 5px 10px;
            border-bottom: 1px solid var(--border-color);
            background: var(--bg-card);
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        /* Top Colorful Action Buttons (Moved from lower toolbar to top-right) */
        .top-action-group {
            margin-left: auto;
            display: flex;
            align-items: center;
            gap: 5px;
            flex-wrap: wrap;
        }
        .btn-top {
            font-family: inherit;
            font-size: 9.2px;
            font-weight: 600;
            height: 26px;
            padding: 0 9px;
            border-radius: 6px;
            border: none;
            color: #ffffff;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            white-space: nowrap;
            letter-spacing: 0.15px;
            transition: transform 0.14s ease, box-shadow 0.18s ease, filter 0.15s ease;
        }
        .btn-top:hover {
            transform: translateY(-1px);
            filter: brightness(1.06);
        }
        .btn-top:active {
            transform: translateY(0);
        }
        .btn-top-project {
            background: linear-gradient(135deg, #722ed1 0%, #531dab 100%);
            box-shadow: 0 2px 6px rgba(114, 46, 209, 0.35);
        }
        .btn-top-save {
            background: linear-gradient(135deg, #1890ff 0%, #096dd9 100%);
            box-shadow: 0 2px 6px rgba(24, 144, 255, 0.35);
        }
        .btn-top-new {
            background: linear-gradient(135deg, #13c2c2 0%, #08979c 100%);
            box-shadow: 0 2px 6px rgba(19, 194, 194, 0.32);
        }
        .btn-top-print {
            background: linear-gradient(135deg, #fa8c16 0%, #d46b08 100%);
            box-shadow: 0 2px 6px rgba(250, 140, 22, 0.35);
        }
        .btn-top-del {
            background: linear-gradient(135deg, #ff4d4f 0%, #cf1322 100%);
            box-shadow: 0 2px 6px rgba(255, 77, 79, 0.35);
        }
        .btn-top-help {
            background: linear-gradient(135deg, #3b82f6 0%, #6366f1 100%);
            box-shadow: 0 2px 6px rgba(99, 102, 241, 0.32);
            width: 26px;
            padding: 0;
            justify-content: center;
            border-radius: 50%;
            font-size: 11px;
        }
        .btn-hdr-help {
            width: 22px;
            height: 22px;
            border-radius: 50%;
            border: 1px solid rgba(114, 46, 209, 0.35);
            background: linear-gradient(135deg, #722ed1 0%, #1890ff 100%);
            color: #ffffff;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 2px 5px rgba(114, 46, 209, 0.25);
            transition: transform 0.15s ease, filter 0.15s ease;
        }
        .btn-hdr-help:hover {
            transform: scale(1.08);
            filter: brightness(1.08);
        }
        #modal-guide {
            z-index: 1220;
        }
        .guide-step-card {
            border: 1px solid var(--border-color);
            border-radius: 5px;
            padding: 8px 10px;
            background: var(--bg-card);
            margin-bottom: 8px;
        }
        .guide-mode-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 8px;
            margin: 6px 0 10px;
        }
        .guide-mode-box {
            border-radius: 5px;
            padding: 8px 10px;
            border: 1px solid var(--border-color);
            background: var(--table-head-bg);
        }
        #modal-material {
            z-index: 1150;
        }
        .pbom-tabs {
            display: flex;
            gap: 4px;
            padding: 6px 12px 0;
            background: var(--table-head-bg);
            border-bottom: 1px solid var(--border-color);
        }
        .pbom-tab-btn {
            padding: 6px 12px;
            font-size: 10px;
            font-weight: 600;
            border: 1px solid transparent;
            border-bottom: none;
            border-radius: 5px 5px 0 0;
            background: transparent;
            color: var(--text-muted);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .pbom-tab-btn.active {
            background: var(--bg-card);
            color: var(--primary);
            border-color: var(--border-color);
            margin-bottom: -1px;
            padding-bottom: 7px;
        }
        .pbom-card-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px 12px;
            padding: 10px 12px;
            background: var(--table-head-bg);
            border: 1px solid var(--border-color);
            border-radius: 5px;
            margin-bottom: 8px;
        }
        .pbom-badge-open {
            background: rgba(250, 173, 20, 0.16);
            color: #d48806;
            border: 1px solid rgba(250, 173, 20, 0.45);
            padding: 1px 6px;
            border-radius: 10px;
            font-size: 8.5px;
            font-weight: 700;
        }
        .pbom-badge-done {
            background: rgba(82, 196, 26, 0.16);
            color: #389e0d;
            border: 1px solid rgba(82, 196, 26, 0.45);
            padding: 1px 6px;
            border-radius: 10px;
            font-size: 8.5px;
            font-weight: 700;
        }
        .pbom-progress-wrap {
            width: 100%;
            height: 6px;
            background: rgba(0, 0, 0, 0.08);
            border-radius: 4px;
            overflow: hidden;
            margin-top: 3px;
        }
        .pbom-progress-bar {
            height: 100%;
            background: linear-gradient(90deg, #1890ff, #52c41a);
            transition: width 0.25s ease;
        }
        .issue-modul-title {
            font-size: 10px;
            font-weight: 700;
            color: var(--primary);
            white-space: nowrap;
            display: flex;
            align-items: center;
            gap: 5px;
        }
        .radio-grid {
            display: grid;
            grid-template-columns: repeat(8, auto);
            gap: 3px 6px;
            align-items: center;
        }
        .radio-item {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            cursor: pointer;
            font-size: 8.8px;
            font-weight: 600;
            white-space: nowrap;
            padding: 2px 4px;
            border-radius: 4px;
            border: 1px solid transparent;
            transition: all 0.15s ease;
        }
        .radio-item:hover {
            background: var(--row-hover);
            border-color: var(--border-color);
        }
        .radio-item:has(input[type="radio"]:checked) {
            background: rgba(24, 144, 255, 0.12);
            border-color: rgba(24, 144, 255, 0.45);
            color: var(--primary);
            font-weight: 700;
        }
        .radio-item input[type="radio"] {
            margin: 0;
            cursor: pointer;
            accent-color: var(--primary);
        }
        .radio-item.radio-locked {
            opacity: 0.36;
            cursor: not-allowed;
            background: rgba(0, 0, 0, 0.03);
            color: var(--text-muted);
        }
        .radio-item.radio-locked:hover {
            background: rgba(0, 0, 0, 0.03);
            border-color: transparent;
        }
        .radio-item.radio-locked input[type="radio"] {
            cursor: not-allowed;
        }

        /* Header Form Card */
        .hdr-form-card {
            background: var(--bg-card);
            padding: 6px 10px;
            border-bottom: 1px solid var(--border-color);
        }
        .hdr-banner {
            background: var(--banner-bg);
            border: 1px solid var(--banner-border);
            border-radius: 2px;
            padding: 3px 8px;
            margin-bottom: 6px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .hdr-banner-title {
            font-size: 11px;
            font-weight: 700;
            color: var(--banner-text);
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        .hdr-badges {
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .ant-tag {
            display: inline-block;
            padding: 1px 5px;
            border-radius: 2px;
            font-size: 8.5px;
            font-weight: 600;
            text-transform: uppercase;
        }
        .tag-out { background: rgba(255, 77, 79, 0.12); color: var(--danger); border: 1px solid rgba(255,77,79,0.3); }
        .tag-in  { background: rgba(82, 196, 26, 0.12); color: var(--success); border: 1px solid rgba(82,196,26,0.3); }

        .fld-grid {
            display: grid;
            grid-template-columns: 1fr 1fr 1fr;
            gap: 4px 14px;
        }
        .fld-row {
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .fld-row label {
            width: 80px;
            min-width: 80px;
            font-size: 9.5px;
            font-weight: 600;
            color: var(--text-muted);
            text-align: right;
            white-space: nowrap;
        }
        .fld-row .fld-input {
            flex: 1;
            display: flex;
            align-items: center;
            gap: 4px;
        }
        .fld-row .fld-input input, .fld-row .fld-input select {
            width: 100%;
        }

        /* Detail Grid Toolbar */
        .grid-toolbar {
            padding: 4px 10px;
            background: var(--table-head-bg);
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 6px;
            flex-wrap: wrap;
        }
        .toolbar-left, .toolbar-right {
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .ant-checkbox-label {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 9.5px;
            font-weight: 600;
            cursor: pointer;
            user-select: none;
        }
        .ant-checkbox-label input[type="checkbox"] {
            margin: 0;
            cursor: pointer;
            accent-color: var(--primary);
        }

        /* Grid Table Container */
        .grid-scroll-area {
            flex: 1;
            overflow: auto;
            position: relative;
            background: var(--bg-card);
        }
        table.dw {
            width: 100%;
            border-collapse: collapse;
            font-size: 9.5px;
            table-layout: auto;
        }
        table.dw th {
            position: sticky;
            top: 0;
            background: var(--table-head-bg);
            border-bottom: 1px solid var(--border-color);
            border-right: 1px solid var(--border-table);
            padding: 3px 6px;
            font-size: 9.5px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            color: var(--text-main);
            white-space: nowrap;
            z-index: 5;
            text-align: left;
        }
        table.dw td {
            padding: 2px 6px;
            border-bottom: 1px solid var(--border-table);
            border-right: 1px solid var(--border-table);
            white-space: nowrap;
            vertical-align: middle;
            color: var(--text-main);
            height: 23px;
        }
        table.dw tr:hover td {
            background-color: var(--row-hover) !important;
        }
        table.dw tr.selected td {
            background-color: var(--row-selected) !important;
        }
        table.dw td input[type="text"], table.dw td input[type="number"] {
            width: 100%;
            height: 19px;
            padding: 0 4px;
            font-size: 9.5px;
            border-color: transparent;
            background: transparent;
        }
        table.dw td input:focus {
            border-color: var(--primary);
            background: var(--bg-input);
        }

        /* Browse Tab Elements */
        .browse-toolbar {
            padding: 6px 10px;
            background: var(--table-head-bg);
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 6px;
            flex-wrap: wrap;
        }
        .browse-filters {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }

        /* Split Lower Trace Panel */
        .split-trace-panel {
            height: 175px;
            border-top: 2px solid var(--border-color);
            background: var(--bg-card);
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .trace-header {
            padding: 3px 8px;
            background: var(--table-head-bg);
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-weight: 600;
            font-size: 9px;
            color: var(--primary);
        }

        /* Stock Badge in Cell */
        .stock-badge {
            display: inline-block;
            padding: 0 4px;
            border-radius: 2px;
            font-weight: 600;
            font-size: 8.5px;
        }
        .stock-ok { background: rgba(82, 196, 26, 0.15); color: var(--success); }
        .stock-low { background: rgba(255, 77, 79, 0.15); color: var(--danger); font-weight: 700; }

        /* Modal Material Picker */
        .modal-overlay {
            display: none;
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0, 0, 0, 0.45);
            z-index: 1000;
            align-items: center;
            justify-content: center;
        }
        .modal-box {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 3px;
            width: 780px;
            max-width: 95vw;
            max-height: 85vh;
            display: flex;
            flex-direction: column;
            box-shadow: 0 4px 12px rgba(0,0,0,0.2);
        }
        .modal-hdr {
            padding: 6px 12px;
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 11px;
            font-weight: 700;
            color: var(--primary);
        }
        .modal-bdy {
            padding: 8px 12px;
            overflow-y: auto;
            flex: 1;
        }
        .modal-ftr {
            padding: 6px 12px;
            border-top: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 6px;
        }
    </style>
</head>
<body>

    <div class="app-window">
        <!-- Left Vertical Tab Strip (PowerBuilder Compact Vertical Text Style) -->
        <div class="vtab-strip" id="vtabStrip">
            <div class="vtab-header" onclick="toggleVtabStrip()" title="Klik untuk perkecil / perlebar panel tab">
                <i class="fa-solid fa-arrows-split-up-and-left" style="font-size:12px;"></i>
                <span class="vtab-header-text" style="display:none; font-size:10px; font-weight:700; margin-left:6px;">Mutasi Produksi</span>
                <i class="fa-solid fa-angles-right" id="vtabToggleIcon" style="font-size:10px; color:var(--text-muted); margin-left:auto; display:none;"></i>
            </div>
            <div class="vtab-btn active" id="btn-tab-entri" onclick="switchTab('entri')" title="Entri Mutasi Produksi">
                <i class="fa-solid fa-pen-to-square"></i>
                <span class="vtab-text">Entri</span>
            </div>
            <div class="vtab-btn" id="btn-tab-browse" onclick="switchTab('browse')" title="Browse &amp; TRACE Dokumen Pabean">
                <i class="fa-solid fa-table-list"></i>
                <span class="vtab-text">Browse &amp; TRACE</span>
            </div>
            <div class="vtab-btn" id="btn-tab-wo-report" onclick="switchTab('wo_report')" title="Laporan Pemakaian Material &amp; Hasil Assembly Project WO">
                <i class="fa-solid fa-chart-column"></i>
                <span class="vtab-text">Report WO</span>
            </div>
            <div class="vtab-footer">
                <button type="button" class="ant-btn ant-btn-sm" id="btnGuideVtab" style="width:26px; height:26px; padding:0; display:flex; align-items:center; justify-content:center;" onclick="openModuleGuide()" title="Panduan Modul &amp; SOP">
                    <i class="fa-solid fa-circle-question" style="color:var(--primary); font-size:13px;"></i>
                </button>
            </div>
        </div>

        <!-- Right Content Area -->
        <div class="tab-content-area">

            <!-- ========================================================= -->
            <!-- TAB 1: ENTRI MUTASI PRODUKSI                              -->
            <!-- ========================================================= -->
            <div class="tab-pane active" id="pane-entri">

                <!-- 0. TOP CARD DEPARTEMEN (Sama dengan ?tab=inv_material, tersimpan permanen per user) -->
                <div class="kpi-dept-bar" id="stDeptCardBar">
                    <span class="kpi-dept-label" title="Pilih Departemen (Tersimpan otomatis per user)">
                        <i class="fa-solid fa-building-user" style="color:#722ed1;"></i> Dept:
                    </span>
                    <?php foreach ($deptList as $dItem):
                        $dName  = $dItem['nama_dept'];
                        $dIcon  = $dItem['icon'];
                        $dColor = $dItem['color'];
                        $isDefActive = ($savedStDept !== '' ? ($savedStDept === $dName) : ($dName === 'Production'));
                    ?>
                    <div class="kpi-dept-badge<?= $isDefActive ? ' active' : '' ?>"
                         data-dept="<?= htmlspecialchars($dName) ?>"
                         data-color="<?= htmlspecialchars($dColor) ?>"
                         onclick="selectDeptCard('<?= addslashes(htmlspecialchars($dName)) ?>', true)"
                         title="Pilih Departemen <?= htmlspecialchars($dName) ?> (disimpan permanen per user)"
                         style="border-left: 3px solid <?= htmlspecialchars($dColor) ?>;">
                        <i class="fa-solid <?= htmlspecialchars($dIcon) ?>" style="color:<?= htmlspecialchars($dColor) ?>; font-size:9.5px;"></i>
                        <span class="dept-card-title"><?= htmlspecialchars($dName) ?></span>
                    </div>
                    <?php endforeach; ?>
                    <span class="dept-active-chip" id="lblStActiveDept" title="Departemen terpilih akan selalu diingat meski sudah logout">
                        <i class="fa-solid fa-bookmark"></i> Aktif: <strong id="lblStActiveDeptVal"><?= htmlspecialchars($savedStDept ?: 'Production') ?></strong>
                    </span>
                </div>

                <!-- 16 Mode Radio Groupbox: Modul Issue -->
                <div class="issue-modul-box">
                    <div class="issue-modul-title">
                        <i class="fa-solid fa-layer-group"></i> Modul Issue
                    </div>
                    <div class="radio-grid">
                        <!-- Col 1: Raw Materials -->
                        <label class="radio-item">
                            <input type="radio" name="rb_modul" value="BB-OUT" checked onchange="onRadioModeChange('BB-OUT')"> BB-OUT
                        </label>
                        <!-- Col 2: WIP -->
                        <label class="radio-item">
                            <input type="radio" name="rb_modul" value="WIP-IN" onchange="onRadioModeChange('WIP-IN')"> WIP-IN
                        </label>
                        <!-- Col 3: Finished Goods -->
                        <label class="radio-item">
                            <input type="radio" name="rb_modul" value="BJ-IN" onchange="onRadioModeChange('BJ-IN')"> BJ-IN
                        </label>
                        <!-- Col 4: Scrap -->
                        <label class="radio-item">
                            <input type="radio" name="rb_modul" value="SCRAP-IN" onchange="onRadioModeChange('SCRAP-IN')"> SCRAP-IN
                        </label>
                        <!-- Col 5: Spareparts -->
                        <label class="radio-item">
                            <input type="radio" name="rb_modul" value="SP-OUT" onchange="onRadioModeChange('SP-OUT')"> SP-OUT
                        </label>
                        <!-- Col 6: Tools -->
                        <label class="radio-item">
                            <input type="radio" name="rb_modul" value="TOOLS-OUT" onchange="onRadioModeChange('TOOLS-OUT')"> TOOLS-OUT
                        </label>
                        <!-- Col 7: Mold -->
                        <label class="radio-item">
                            <input type="radio" name="rb_modul" value="MOLD-OUT" onchange="onRadioModeChange('MOLD-OUT')"> MOLD-OUT
                        </label>
                        <!-- Col 8: Robot (Capital Goods) -->
                        <label class="radio-item" title="Disamble Robot">
                            <input type="radio" name="rb_modul" value="ROBOT-OUT" onchange="onRadioModeChange('ROBOT-OUT')"> ROBOT-OUT
                        </label>

                        <!-- Row 2 -->
                        <label class="radio-item">
                            <input type="radio" name="rb_modul" value="BB-RETUR" onchange="onRadioModeChange('BB-RETUR')"> BB-RETUR
                        </label>
                        <label class="radio-item">
                            <input type="radio" name="rb_modul" value="WIP-OUT" onchange="onRadioModeChange('WIP-OUT')"> WIP-OUT
                        </label>
                        <label class="radio-item">
                            <input type="radio" name="rb_modul" value="BJ-RETUR" onchange="onRadioModeChange('BJ-RETUR')"> BJ-RETUR
                        </label>
                        <label class="radio-item">
                            <input type="radio" name="rb_modul" value="SCRAP-OUT" onchange="onRadioModeChange('SCRAP-OUT')"> SCRAP-OUT
                        </label>
                        <label class="radio-item">
                            <input type="radio" name="rb_modul" value="SP-RETUR" onchange="onRadioModeChange('SP-RETUR')"> SP-RETUR
                        </label>
                        <label class="radio-item">
                            <input type="radio" name="rb_modul" value="TOOLS-RETUR" onchange="onRadioModeChange('TOOLS-RETUR')"> TOOLS-RETUR
                        </label>
                        <label class="radio-item" title="InHouse Mold">
                            <input type="radio" name="rb_modul" value="MOLD-IN" onchange="onRadioModeChange('MOLD-IN')"> MOLD-IN
                        </label>
                        <label class="radio-item" title="Assembly Robot">
                            <input type="radio" name="rb_modul" value="ROBOT-IN" onchange="onRadioModeChange('ROBOT-IN')"> ROBOT-IN
                        </label>
                    </div>
                    <div class="top-action-group">
                        <button type="button" class="btn-top btn-top-project" onclick="openProjectBomModal()" title="Buat / Kelola Project BOM Assembly (Mold Baru / Robot Baru — 1-Klik & Bertahap)">
                            <i class="fa-solid fa-diagram-project"></i> Project BOM
                        </button>
                        <button type="button" class="btn-top btn-top-save" onclick="saveTransaction()" title="Simpan Transaksi Mutasi Produksi">
                            <i class="fa-solid fa-floppy-disk"></i> Simpan
                        </button>
                        <button type="button" class="btn-top btn-top-new" onclick="resetForm()" title="Buat Transaksi Baru / Reset Form">
                            <i class="fa-solid fa-rotate-left"></i> Baru
                        </button>
                        <button type="button" class="btn-top btn-top-print" id="btn-print" onclick="printTransaction()" title="Cetak Formulir BPPB">
                            <i class="fa-solid fa-print"></i> Cetak BPPB
                        </button>
                        <button type="button" class="btn-top btn-top-del" id="btn-delete" style="display:none;" onclick="deleteTransaction()" title="Hapus Transaksi Ini">
                            <i class="fa-solid fa-trash"></i> Hapus
                        </button>
                        <button type="button" class="btn-top btn-top-help" id="btn-top-help" onclick="openModuleGuide('sop')" title="Buka Panduan &amp; Tutorial Lengkap Modul Mutasi Produksi &amp; Project BOM">
                            <i class="fa-solid fa-question"></i>
                        </button>
                    </div>
                </div>

                <!-- Form Header Card -->
                <div class="hdr-form-card">
                    <div class="hdr-banner">
                        <span class="hdr-banner-title" id="lbl-banner-title">Pengeluaran Bahan Baku ke Produksi</span>
                        <div class="hdr-badges">
                            <span class="ant-tag tag-out" id="lbl-tag-arah">📤 PENGELUARAN (AB=B)</span>
                            <span class="ant-tag" id="lbl-tag-klas" style="background:var(--row-selected); color:var(--primary); border:1px solid var(--border-color);">Raw Materials</span>
                        </div>
                    </div>

                    <input type="hidden" id="hdr-id" value="">
                    <input type="hidden" id="hdr-modul" value="BB-OUT">
                    <input type="hidden" id="hdr-ab" value="B">
                    <input type="hidden" id="hdr-klas" value="Raw Materials">

                    <div class="fld-grid">
                        <!-- Col 1 -->
                        <div class="fld-row">
                            <label>Tanggal :</label>
                            <div class="fld-input">
                                <input type="date" id="fld-tgl" value="<?= date('Y-m-d') ?>" onchange="onDateChange()">
                            </div>
                        </div>
                        <!-- Col 2 -->
                        <div class="fld-row">
                            <label>No Bukti/SJ :</label>
                            <div class="fld-input">
                                <input type="text" id="fld-no-bukti" placeholder="ST26-xxxx" style="font-weight:600;">
                                <button type="button" class="ant-btn" onclick="genNextNumber()" title="Generate Nomor Baru"><i class="fa-solid fa-wand-magic-sparkles"></i></button>
                            </div>
                        </div>
                        <!-- Col 3 -->
                        <div class="fld-row">
                            <label>No WO :</label>
                            <div class="fld-input">
                                <input type="text" id="fld-wo-no" placeholder="Ketik No WO / SPK">
                                <button type="button" class="ant-btn" onclick="openWoPicker()" title="Pilih WO & Muat BOM"><i class="fa-solid fa-magnifying-glass"></i></button>
                            </div>
                        </div>

                        <!-- Row 2 -->
                        <div class="fld-row">
                            <label>Transaksi :</label>
                            <div class="fld-input">
                                <input type="text" id="fld-transaksi" value="PENGELUARAN" readonly style="font-weight:600;">
                            </div>
                        </div>
                        <div class="fld-row">
                            <label>Dept :</label>
                            <div class="fld-input">
                                <select id="fld-dept" onchange="selectDeptCard(this.value, true)">
                                    <?php foreach ($deptList as $d): ?>
                                        <option value="<?= htmlspecialchars($d['nama_dept']) ?>">
                                            <?= htmlspecialchars($d['nama_dept']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="fld-row">
                            <label>Job :</label>
                            <div class="fld-input">
                                <input type="text" id="fld-job" placeholder="Target / Keterangan Job">
                            </div>
                        </div>

                        <!-- Row 3 -->
                        <div class="fld-row">
                            <label>Klas :</label>
                            <div class="fld-input">
                                <input type="text" id="fld-klas-display" value="Raw Materials" readonly style="font-weight:600;">
                            </div>
                        </div>
                        <div class="fld-row">
                            <label>PIC :</label>
                            <div class="fld-input">
                                <input type="text" id="fld-pic" value="<?= htmlspecialchars($sessionUser) ?>" placeholder="Nama User Login">
                            </div>
                        </div>
                        <div class="fld-row">
                            <label>Note :</label>
                            <div class="fld-input">
                                <input type="text" id="fld-note" placeholder="Catatan transaksi mutasi...">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Grid Toolbar (Matching PowerBuilder w_issue toolbar) -->
                <div class="grid-toolbar">
                    <div class="toolbar-left">
                        <button type="button" class="ant-btn ant-btn-sm" onclick="openMaterialPicker()" title="Pilih barang dari Master Material">
                            <i class="fa-solid fa-plus" style="color:var(--primary);"></i> (+) Tambah
                        </button>
                        <button type="button" class="ant-btn ant-btn-sm ant-btn-danger" onclick="deleteDetailRow()" title="Hapus baris barang yang dipilih">
                            <i class="fa-solid fa-xmark"></i> (x) Hapus
                        </button>
                        <button type="button" class="ant-btn ant-btn-sm" onclick="copyDetailToClipboard()" title="Salin rincian barang ke clipboard Excel (Shortcut: F2)">
                            <i class="fa-solid fa-copy"></i> Copy (F2)
                        </button>
                        <button type="button" class="ant-btn ant-btn-sm" onclick="pasteDetailFromClipboard()" title="Tempel / Impor data dari clipboard Excel format: Kode Barang [Tab] Qty (Shortcut: F3)">
                            <i class="fa-solid fa-paste" style="color:var(--success);"></i> Paste Excel (F3)
                        </button>
                        <label class="ant-checkbox-label" style="margin-left: 10px;">
                            <input type="checkbox" id="chk-mode-edit" checked onchange="toggleEditMode()"> Mode Edit
                        </label>
                        <label class="ant-checkbox-label" style="margin-left: 6px;" title="Izinkan mutasi jika stok tidak mencukupi">
                            <input type="checkbox" id="chk-bypass-stok" checked> Abaikan Cek Stok
                        </label>
                    </div>
                    <div style="font-size:9px; color:var(--text-muted); font-weight:500;">
                        <i class="fa-solid fa-wand-magic-sparkles" style="color:#722ed1;"></i> Pakai <strong>Project BOM</strong> di atas untuk Assembly Mold / Robot berbasis BOM.
                    </div>
                </div>

                <!-- Detail Grid Table (Enterprise DataGrid) -->
                <div class="grid-scroll-area">
                    <table class="dw" id="tbl-detail">
                        <thead>
                            <tr>
                                <th style="width: 30px; text-align: center;">#</th>
                                <th style="width: 160px;">Kode Barang</th>
                                <th>Nama Barang</th>
                                <th style="width: 60px; text-align: center;">Sat</th>
                                <th style="width: 85px; text-align: right;">Qty</th>
                                <th style="width: 85px; text-align: right;">Stok</th>
                                <th style="width: 140px;">Note</th>
                                <th style="width: 95px; text-align: right;">Harga (IDR)</th>
                                <th style="width: 100px;">Set by</th>
                            </tr>
                        </thead>
                        <tbody id="tbody-detail">
                            <!-- Rows rendered dynamically -->
                        </tbody>
                    </table>
                </div>

                <!-- Summary Footer Bar -->
                <div style="padding: 4px 10px; background: var(--table-head-bg); border-top: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; font-size: 9px; font-weight: 600;">
                    <div>
                        <span id="lbl-row-count">0 Baris</span> | Perusahaan: <span style="color:var(--primary);"><?= htmlspecialchars($companyInfo['cmp_name']) ?> (<?= htmlspecialchars($cmp_id) ?>)</span>
                    </div>
                    <div>
                        Total Qty Mutasi: <span id="lbl-total-qty" style="color:var(--primary); font-size:10.5px; font-weight:700;">0.00</span>
                    </div>
                </div>

            </div>

            <!-- ========================================================= -->
            <!-- TAB 2: BROWSE & TRACE DOKUMEN BC                          -->
            <!-- ========================================================= -->
            <div class="tab-pane" id="pane-browse">
                <!-- Filter Bar -->
                <div class="browse-toolbar">
                    <div class="browse-filters">
                        <span style="font-weight:600; color:var(--text-muted);"><i class="fa-solid fa-calendar-days"></i> Periode:</span>
                        <input type="date" id="filter-dt1" value="<?= date('Y-m-01') ?>">
                        <span>s/d</span>
                        <input type="date" id="filter-dt2" value="<?= date('Y-m-d') ?>">

                        <select id="filter-dept">
                            <option value="">Semua Dept</option>
                            <?php foreach ($deptList as $d): ?>
                                <option value="<?= htmlspecialchars($d['nama_dept']) ?>"><?= htmlspecialchars($d['nama_dept']) ?></option>
                            <?php endforeach; ?>
                        </select>

                        <select id="filter-klas">
                            <option value="">Semua Klasifikasi</option>
                            <option value="Raw Materials">Raw Materials</option>
                            <option value="Work In Progress">Work In Progress</option>
                            <option value="Finished Goods">Finished Goods</option>
                            <option value="Wastes">Wastes / Scrap</option>
                            <option value="Sparepart">Sparepart</option>
                            <option value="Tools">Tools</option>
                            <option value="Mold">Mold</option>
                            <option value="Robot">Robot</option>
                            <option value="Machine">Machine</option>
                            <option value="Factory Equipment">Factory Equipment</option>
                        </select>

                        <select id="filter-ab">
                            <option value="">Semua Arah</option>
                            <option value="B">Keluar (B)</option>
                            <option value="A">Masuk (A)</option>
                        </select>

                        <input type="text" id="filter-q" placeholder="Cari No Bukti / Kode / Nama..." style="width: 170px;" onkeyup="if(event.key==='Enter') loadBrowseData()">
                        
                        <label class="ant-checkbox-label" style="margin-left:6px;">
                            <input type="checkbox" id="chk-trace" onchange="toggleTracePanel()"> Trace Dokumen BC
                        </label>

                        <button type="button" class="ant-btn ant-btn-primary ant-btn-sm" onclick="loadBrowseData()">
                            <i class="fa-solid fa-magnifying-glass"></i> Cari
                        </button>
                    </div>
                    <div>
                        <button type="button" class="ant-btn ant-btn-sm" onclick="exportBrowseExcel()">
                            <i class="fa-solid fa-file-excel" style="color:var(--success);"></i> Ekspor Excel
                        </button>
                    </div>
                </div>

                <!-- Upper Grid: d_mutasi_prod_data -->
                <div class="grid-scroll-area" id="browse-grid-container">
                    <table class="dw" id="tbl-browse">
                        <thead>
                            <tr>
                                <th style="width: 30px; text-align: center;">#</th>
                                <th style="width: 95px;">No Bukti</th>
                                <th style="width: 75px;">Tanggal</th>
                                <th style="width: 50px; text-align: center;">Arah</th>
                                <th style="width: 90px;">Klasifikasi</th>
                                <th style="width: 80px;">Dept</th>
                                <th style="width: 130px;">Kode Barang</th>
                                <th>Nama Barang</th>
                                <th style="width: 45px; text-align: center;">Sat</th>
                                <th style="width: 75px; text-align: right;">Qty</th>
                                <th style="width: 80px; text-align: right;">Harga (IDR)</th>
                                <th style="width: 85px;">No WO</th>
                                <th style="width: 80px;">PIC</th>
                                <th style="width: 80px;">Set by</th>
                            </tr>
                        </thead>
                        <tbody id="tbody-browse">
                            <tr><td colspan="14" style="text-align: center; padding: 20px;">Memuat data mutasi produksi...</td></tr>
                        </tbody>
                    </table>
                </div>

                <!-- Lower Split Trace Panel: d_issue_aju -->
                <div class="split-trace-panel" id="panel-trace" style="display:none;">
                    <div class="trace-header">
                        <span><i class="fa-solid fa-link"></i> Rincian Traceability Dokumen Pabean (Inbound BC 2.3, 2.7, 4.0) untuk Item Terpilih: <strong id="lbl-trace-item">-</strong></span>
                        <button type="button" class="ant-btn ant-btn-sm" onclick="toggleTracePanel(false)"><i class="fa-solid fa-xmark"></i> Tutup Trace</button>
                    </div>
                    <div style="flex:1; overflow:auto;">
                        <table class="dw" id="tbl-trace">
                            <thead>
                                <tr>
                                    <th style="width: 70px;">Jenis BC</th>
                                    <th>Pemasok / Supplier</th>
                                    <th style="width: 140px;">Nomor Aju</th>
                                    <th style="width: 90px;">No Daftar</th>
                                    <th style="width: 75px;">Tgl Daftar</th>
                                    <th style="width: 40px; text-align: center;">Seri</th>
                                    <th style="width: 120px;">Kode Barang</th>
                                    <th>Uraian Barang</th>
                                    <th style="width: 45px; text-align: center;">Sat</th>
                                    <th style="width: 75px; text-align: right;">Qty Masuk</th>
                                    <th style="width: 80px; text-align: right;">Harga Satuan</th>
                                </tr>
                            </thead>
                            <tbody id="tbody-trace">
                                <tr><td colspan="11" style="text-align: center; padding: 10px;">Pilih baris transaksi di atas untuk melihat trace dokumen pabean.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Browse Footer -->
                <div style="padding: 4px 10px; background: var(--table-head-bg); border-top: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; font-size: 9px; font-weight: 600;">
                    <div>
                        <span id="lbl-browse-count">0 Baris</span> | Dobel klik pada baris untuk membuka dan mengedit di tab <strong>Entri</strong>.
                    </div>
                </div>

            </div>

            <!-- ========================================================= -->
            <!-- TAB 3: REPORT PEMAKAIAN PROJECT WO                        -->
            <!-- ========================================================= -->
            <div class="tab-pane" id="pane-wo-report">
                <div class="browse-toolbar">
                    <div class="browse-filters">
                        <span style="font-weight:700; color:#531dab;"><i class="fa-solid fa-chart-column"></i> Report Pemakaian Project WO:</span>
                        <input type="date" id="worpt-dt1" value="<?= date('Y-m-01') ?>">
                        <span>s/d</span>
                        <input type="date" id="worpt-dt2" value="<?= date('Y-m-d') ?>">
                        <select id="worpt-wo-no" style="width:155px; font-weight:600;" onchange="loadWoUsageReport()">
                            <option value="">-- Semua Project WO --</option>
                        </select>
                        <select id="worpt-dept" onchange="loadWoUsageReport()">
                            <option value="">Semua Dept</option>
                            <?php foreach ($deptList as $d): ?>
                                <option value="<?= htmlspecialchars($d['nama_dept']) ?>"><?= htmlspecialchars($d['nama_dept']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select id="worpt-status" onchange="loadWoUsageReport()">
                            <option value="ALL">Semua Status</option>
                            <option value="O">OPEN</option>
                            <option value="C">COMPLETED</option>
                        </select>
                        <input type="text" id="worpt-q" placeholder="Cari Kode / Material / Target..." style="width:165px;" onkeyup="if(event.key==='Enter') loadWoUsageReport()">
                        <button type="button" class="ant-btn ant-btn-primary ant-btn-sm" onclick="loadWoUsageReport()">
                            <i class="fa-solid fa-magnifying-glass"></i> Tampilkan
                        </button>
                    </div>
                    <div style="display:flex; gap:5px; align-items:center;">
                        <button type="button" class="ant-btn ant-btn-sm" id="worpt-btn-view-summary" style="border-color:var(--primary); color:var(--primary); font-weight:700;" onclick="switchWoReportView('summary')">
                            <i class="fa-solid fa-layer-group"></i> Rekap BOM vs Pemakaian
                        </button>
                        <button type="button" class="ant-btn ant-btn-sm" id="worpt-btn-view-log" onclick="switchWoReportView('log')">
                            <i class="fa-solid fa-receipt"></i> Log Dokumen Issue
                        </button>
                        <button type="button" class="ant-btn ant-btn-sm" onclick="exportWoUsageExcel()">
                            <i class="fa-solid fa-file-excel" style="color:var(--success);"></i> Ekspor Excel
                        </button>
                    </div>
                </div>

                <!-- Summary KPI Strip -->
                <div style="padding:6px 10px; background:var(--bg-card); border-bottom:1px solid var(--border-color); display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
                    <span class="ant-tag" style="background:rgba(114,46,209,0.1); color:#531dab; border:1px solid rgba(114,46,209,0.28); padding:2px 8px; font-size:9.5px;">
                        Total WO: <strong id="worpt-kpi-wo">0</strong> (<span id="worpt-kpi-open">0</span> Open · <span id="worpt-kpi-done">0</span> Done)
                    </span>
                    <span class="ant-tag" style="background:rgba(24,144,255,0.1); color:#096dd9; border:1px solid rgba(24,144,255,0.28); padding:2px 8px; font-size:9.5px;">
                        Qty Plan BOM: <strong id="worpt-kpi-bom">0</strong>
                    </span>
                    <span class="ant-tag" style="background:rgba(250,140,22,0.1); color:#d46b08; border:1px solid rgba(250,140,22,0.28); padding:2px 8px; font-size:9.5px;">
                        Aktual Pemakaian (AB=B): <strong id="worpt-kpi-out">0</strong>
                    </span>
                    <span class="ant-tag" style="background:rgba(255,77,79,0.1); color:#cf1322; border:1px solid rgba(255,77,79,0.28); padding:2px 8px; font-size:9.5px;">
                        Total Biaya HPP: <strong id="worpt-kpi-cost">Rp 0</strong>
                    </span>
                    <span class="ant-tag" style="background:rgba(82,196,26,0.1); color:#389e0d; border:1px solid rgba(82,196,26,0.28); padding:2px 8px; font-size:9.5px;">
                        Total Hasil Jadi (AB=A): <strong id="worpt-kpi-rec">0</strong>
                    </span>
                </div>

                <!-- View 1: Rekap BOM vs Aktual Pemakaian -->
                <div class="grid-scroll-area" id="worpt-view-summary">
                    <table class="dw" id="tbl-worpt-summary">
                        <thead>
                            <tr>
                                <th style="width:28px; text-align:center;">#</th>
                                <th style="width:110px;">No Project WO</th>
                                <th style="width:72px;">Tgl WO</th>
                                <th style="width:82px;">Dept</th>
                                <th style="width:115px;">Target Jadi</th>
                                <th style="width:125px;">Kode Komponen</th>
                                <th>Nama Material</th>
                                <th style="width:88px;">KLAS</th>
                                <th style="width:42px; text-align:center;">Sat</th>
                                <th style="width:65px; text-align:right;">Qty BOM</th>
                                <th style="width:75px; text-align:right;">Aktual Pakai</th>
                                <th style="width:60px; text-align:right;">Sisa</th>
                                <th style="width:80px; text-align:right;">Harga Unit</th>
                                <th style="width:92px; text-align:right;">Total Biaya</th>
                                <th style="width:125px;">Dok. BPPB (AB=B)</th>
                                <th style="width:110px;">Status / Hasil</th>
                            </tr>
                        </thead>
                        <tbody id="tbody-worpt-summary">
                            <tr><td colspan="16" style="text-align:center; padding:25px; color:var(--text-muted);">Klik <strong>Tampilkan</strong> untuk memuat laporan pemakaian Project WO.</td></tr>
                        </tbody>
                    </table>
                </div>

                <!-- View 2: Log Dokumen Issue / Penerimaan terkait Project WO -->
                <div class="grid-scroll-area" id="worpt-view-log" style="display:none;">
                    <table class="dw" id="tbl-worpt-log">
                        <thead>
                            <tr>
                                <th style="width:28px; text-align:center;">#</th>
                                <th style="width:110px;">No Project WO</th>
                                <th style="width:95px;">No Bukti Issue</th>
                                <th style="width:74px;">Tanggal</th>
                                <th style="width:65px; text-align:center;">Arah</th>
                                <th style="width:88px;">KLAS</th>
                                <th style="width:82px;">Dept</th>
                                <th style="width:125px;">Kode Barang</th>
                                <th>Nama Barang</th>
                                <th style="width:42px; text-align:center;">Sat</th>
                                <th style="width:70px; text-align:right;">Qty</th>
                                <th style="width:85px; text-align:right;">Harga</th>
                                <th style="width:95px; text-align:right;">Subtotal</th>
                                <th style="width:80px;">PIC</th>
                            </tr>
                        </thead>
                        <tbody id="tbody-worpt-log">
                            <tr><td colspan="14" style="text-align:center; padding:25px; color:var(--text-muted);">Belum ada log dokumen pemakaian WO.</td></tr>
                        </tbody>
                    </table>
                </div>

                <div style="padding: 4px 10px; background: var(--table-head-bg); border-top: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; font-size: 9px; font-weight: 600;">
                    <span id="lbl-worpt-count">0 Baris Pemakaian BOM</span>
                    <span style="color:var(--text-muted);">Sumber: <code>bc_wo_hdr</code>, <code>bc_wo_dtl</code>, <code>bc_issue_hdr</code>, <code>bc_issue_dtl</code></span>
                </div>
            </div>

        </div>
    </div>

    <!-- ========================================================= -->
    <!-- MODAL: PICKER MASTER BARANG (EXPANDED PB-STYLE)            -->
    <!-- ========================================================= -->
    <div class="modal-overlay" id="modal-material">
        <div class="modal-box" style="width: 1060px; max-width: 96vw; max-height: 88vh; display: flex; flex-direction: column;">
            <div class="modal-hdr">
                <span><i class="fa-solid fa-boxes-stacked"></i> Pilih Master Barang (<span id="modal-klas-filter">Raw Materials</span>)</span>
                <i class="fa-solid fa-xmark" style="cursor:pointer;" onclick="closeMaterialPicker()"></i>
            </div>
            <div style="padding: 7px 14px; background: var(--table-head-bg); border-bottom: 1px solid var(--border-color); display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                <select id="modal-material-dept-select" style="width: 155px; height: 23px; font-size: 9.5px; font-weight: 600;" onchange="filterMaterialModal()" title="Filter Barang berdasarkan Departemen">
                    <option value="ALL">Semua Departemen</option>
                    <?php foreach ($deptList as $d): ?>
                        <option value="<?= htmlspecialchars($d['nama_dept']) ?>"><?= htmlspecialchars($d['nama_dept']) ?></option>
                    <?php endforeach; ?>
                    <option value="__EMPTY__">(Tanpa Departemen)</option>
                </select>
                <select id="modal-material-klas-select" style="width: 145px; height: 23px; font-size: 9.5px; display: none;" onchange="filterMaterialModal()">
                    <option value="ALL">Semua Klasifikasi</option>
                    <option value="Raw Materials">Raw Materials</option>
                    <option value="Sparepart">Sparepart</option>
                    <option value="Tools">Tools</option>
                    <option value="Work In Progress">Work In Progress</option>
                    <option value="Finished Goods">Finished Goods</option>
                    <option value="Mold">Mold</option>
                    <option value="Robot">Robot</option>
                    <option value="Wastes">Wastes</option>
                    <option value="Machine">Machine</option>
                    <option value="Factory Equipment">Factory Equipment</option>
                </select>
                <div style="position: relative; flex: 1; min-width: 200px;">
                    <i class="fa-solid fa-magnifying-glass" style="position: absolute; left: 8px; top: 6px; color: var(--text-muted); font-size: 11px;"></i>
                    <input type="text" id="modal-search-input" placeholder="Cari kode barang, uraian / nama barang, atau HS code... (Tekan Enter)" style="width: 100%; padding-left: 26px; height: 23px; font-size: 9.5px;" onkeydown="if(event.key==='Enter') filterMaterialModal()">
                </div>
                <button type="button" class="ant-btn ant-btn-primary ant-btn-sm" onclick="filterMaterialModal()"><i class="fa-solid fa-magnifying-glass"></i> Cari</button>
                <label class="ant-checkbox-label" id="modal-keep-open-wrap" style="display:none; font-size: 9px;" title="Centang agar modal tidak langsung tertutup setelah memilih komponen BOM">
                    <input type="checkbox" id="chk-modal-keep-open"> Tambah Banyak (Tetap Buka)
                </label>
                <span style="font-size: 9.5px; color: var(--primary); font-weight: 500; white-space: nowrap; margin-left: 4px;">
                    <i class="fa-solid fa-mouse-pointer"></i> Dobel klik / klik Pilih
                </span>
            </div>
            <div class="modal-bdy" style="flex: 1; overflow-y: auto; overflow-x: hidden; padding: 0;">
                <table class="dw" id="tbl-modal-materials" style="width: 100%; border-collapse: collapse;">
                    <thead>
                        <tr>
                            <th style="width: 160px;">Kode Barang</th>
                            <th>Uraian / Nama Barang</th>
                            <th style="width: 55px; text-align: center;">Satuan</th>
                            <th style="width: 120px;">Klasifikasi</th>
                            <th style="width: 115px;">Departemen</th>
                            <th style="width: 95px; text-align: right;">Harga Unit</th>
                            <th style="width: 88px; text-align: center;">HS Code</th>
                            <th style="width: 65px; text-align: center;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="tbody-modal-materials">
                        <tr><td colspan="8" style="text-align: center; padding: 25px;">Memuat master barang...</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="modal-ftr" style="display: flex; justify-content: space-between; align-items: center;">
                <span style="font-size: 9.5px; color: var(--text-muted);">
                    <i class="fa-solid fa-circle-info"></i> Dobel klik pada baris atau klik tombol <strong>Pilih</strong> untuk memasukkan barang ke rincian.
                </span>
                <button type="button" class="ant-btn ant-btn-sm" onclick="closeMaterialPicker()">Tutup</button>
            </div>
        </div>
    </div>

    <!-- ========================================================= -->
    <!-- MODAL: PASTE DATA CLIPBOARD EXCEL (F3)                    -->
    <!-- ========================================================= -->
    <div class="modal-overlay" id="modal-paste-excel">
        <div class="modal-box" style="width: 650px; max-width: 95vw; display: flex; flex-direction: column;">
            <div class="modal-hdr">
                <span><i class="fa-solid fa-file-excel" style="color:var(--success);"></i> Impor Data dari Clipboard Excel (F3)</span>
                <i class="fa-solid fa-xmark" style="cursor:pointer;" onclick="closePasteModal()"></i>
            </div>
            <div style="padding: 12px 16px; background: var(--bg-card); display: flex; flex-direction: column; gap: 8px;">
                <div style="font-size: 9.5px; color: var(--text-color); line-height: 1.5;">
                    Salin data dari Microsoft Excel dengan format <strong>2 kolom</strong>:
                    <div style="margin: 6px 0; padding: 6px 10px; background: var(--table-head-bg); border-left: 3px solid var(--primary); font-family: monospace; font-size: 10px;">
                        <strong>Kode Barang</strong> [Tab] <strong>Qty</strong>
                    </div>
                    Tekan <strong>Ctrl + V</strong> pada kotak teks di bawah ini, lalu klik tombol <strong>Proses Impor</strong>:
                </div>
                <textarea id="txt-paste-clipboard" rows="9" placeholder="Tempelkan data excel di sini (Ctrl+V)...&#10;Contoh:&#10;RM-001	100&#10;RM-002	50.5" style="width: 100%; font-family: monospace; font-size: 10px; padding: 8px; border: 1px solid var(--border-color); border-radius: 3px; background: var(--input-bg); color: var(--text-color); resize: vertical; box-sizing: border-box;"></textarea>
                <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 4px;">
                    <label class="ant-checkbox-label" style="font-size: 9.5px;">
                        <input type="checkbox" id="chk-paste-replace"> Ganti seluruh data yang ada saat ini (Replace All)
                    </label>
                    <span id="lbl-paste-preview-count" style="font-size: 9px; color: var(--text-muted);"></span>
                </div>
            </div>
            <div class="modal-ftr" style="display: flex; justify-content: flex-end; gap: 6px;">
                <button type="button" class="ant-btn ant-btn-sm" onclick="closePasteModal()">Batal</button>
                <button type="button" class="ant-btn ant-btn-primary ant-btn-sm" onclick="submitPastedText()"><i class="fa-solid fa-cloud-arrow-up"></i> Proses Impor</button>
            </div>
        </div>
    </div>

    <!-- ========================================================= -->
    <!-- MODAL: PICKER WORK ORDER (WO)                             -->
    <!-- ========================================================= -->
    <div class="modal-overlay" id="modal-wo">
        <div class="modal-box" style="width: 700px;">
            <div class="modal-hdr">
                <span><i class="fa-solid fa-clipboard-list"></i> Pilih Work Order (WO) & Muat Kebutuhan Material</span>
                <i class="fa-solid fa-xmark" style="cursor:pointer;" onclick="closeWoPicker()"></i>
            </div>
            <div style="padding: 6px 12px; background: var(--table-head-bg); border-bottom: 1px solid var(--border-color); display: flex; gap: 6px;">
                <input type="text" id="modal-wo-search" placeholder="Cari No WO / Job..." style="flex:1;" onkeyup="loadWoList()">
                <button type="button" class="ant-btn ant-btn-primary" onclick="loadWoList()"><i class="fa-solid fa-magnifying-glass"></i> Cari</button>
            </div>
            <div class="modal-bdy">
                <table class="dw" id="tbl-modal-wo">
                    <thead>
                        <tr>
                            <th style="width: 130px;">No WO</th>
                            <th style="width: 80px;">Tanggal</th>
                            <th style="width: 80px;">Tipe</th>
                            <th>Departemen / Keterangan</th>
                            <th style="width: 70px; text-align: center;">Pilih</th>
                        </tr>
                    </thead>
                    <tbody id="tbody-modal-wo">
                        <tr><td colspan="5" style="text-align: center; padding: 15px;">Memuat data Work Order...</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="modal-ftr">
                <button type="button" class="ant-btn" onclick="closeWoPicker()">Tutup</button>
            </div>
        </div>
    </div>

    <!-- ========================================================= -->
    <!-- MODAL: PANDUAN SOP & TUTORIAL LENGKAP PROJECT BOM         -->
    <!-- ========================================================= -->
    <div class="modal-overlay" id="modal-guide">
        <div class="modal-box" style="width: 860px; max-width: 96vw; max-height: 90vh;">
            <div class="modal-hdr" style="background: linear-gradient(90deg, rgba(24,144,255,0.08), rgba(114,46,209,0.08));">
                <span style="display:flex; align-items:center; gap:7px;">
                    <i class="fa-solid fa-circle-question" style="color:#722ed1;"></i>
                    <strong>Panduan &amp; Tutorial Lengkap Mutasi Produksi &amp; Project BOM</strong>
                </span>
                <i class="fa-solid fa-xmark" style="cursor:pointer; font-size:13px;" onclick="closeModuleGuide()"></i>
            </div>

            <div class="pbom-tabs">
                <button type="button" class="pbom-tab-btn" id="guide-tab-sop" onclick="switchGuideTab('sop')">
                    <i class="fa-solid fa-book-open" style="color:#1890ff;"></i> 1. SOP Mutasi Produksi (16 Mode)
                </button>
                <button type="button" class="pbom-tab-btn active" id="guide-tab-pbom" onclick="switchGuideTab('pbom')">
                    <i class="fa-solid fa-diagram-project" style="color:#722ed1;"></i> 2. Tutorial Lengkap Project BOM (1-Klik &amp; Bertahap)
                </button>
            </div>

            <!-- TAB 1: SOP UMUM MUTASI PRODUKSI -->
            <div class="modal-bdy" id="guide-pane-sop" style="display:none; line-height: 1.55; font-size: 10px;">
                <h4 style="color:var(--primary); margin-bottom: 4px;">1. Pengenalan Modul Mutasi Produksi</h4>
                <p>Modul ini merupakan porting resmi sistem PowerBuilder Desktop (<code>w_issue</code>) yang mengelola pergerakan stok internal di area produksi, buffer WIP, gudang barang jadi, tools, sparepart, mold, robot, serta limbah sisa hasil produksi.</p>

                <h4 style="color:var(--primary); margin: 8px 0 4px;">2. Card Departemen &amp; Matriks 16 Jenis Mutasi (Modul Issue)</h4>
                <p style="margin-bottom: 4px;">Pilih <strong>Card Departemen</strong> di bar paling atas — pilihan Departemen akan tersimpan otomatis per user meskipun logout.</p>
                <ul style="margin-left: 18px; margin-bottom: 6px;">
                    <li><strong>BB-OUT / BB-RETUR</strong>: Pengeluaran bahan baku (<code>AB=B</code>) dan pengembalian sisa ke gudang (<code>AB=A</code>).</li>
                    <li><strong>WIP-IN / WIP-OUT</strong>: Pemasukan dan pengeluaran barang setengah jadi antar proses (Work In Progress).</li>
                    <li><strong>BJ-IN / BJ-RETUR</strong>: Pencatatan hasil barang jadi (Finished Goods) masuk ke gudang dan retur re-work.</li>
                    <li><strong>SCRAP-IN / SCRAP-OUT</strong>: Pencatatan limbah reject/scrap produksi dan pengeluaran daur ulang/pemusnahan.</li>
                    <li><strong>SP-OUT / SP-RETUR</strong>: Mutasi Sparepart / Suku Cadang Mesin, Mold &amp; Robot.</li>
                    <li><strong>TOOLS-OUT / TOOLS-RETUR</strong>: Mutasi Perkakas / Tools / Jig ke departemen dan pengembaliannya.</li>
                    <li><strong>MOLD-OUT / MOLD-IN</strong>: <strong>DISAMBLE MOLD</strong> (<code>AB=B</code>) dan penerimaan <strong>InHouse Mold</strong> (<code>AB=A</code>).</li>
                    <li><strong>ROBOT-OUT / ROBOT-IN</strong>: Mutasi Capital Goods Robot — <strong>DISAMBLE ROBOT</strong> (<code>AB=B</code>) dan <strong>Assembly Robot</strong> (<code>AB=A</code>).</li>
                </ul>

                <h4 style="color:var(--primary); margin: 8px 0 4px;">3. Kepatuhan IT Inventory &amp; Formulir Resmi Cetak BPPB</h4>
                <p>Seluruh transaksi tersimpan ke <code>bc_issue_hdr</code> dan <code>bc_issue_dtl</code> serta otomatis terhitung ke Laporan <strong>IT Inventory 1D</strong>. Gunakan tombol warna di kanan atas (<strong>Project BOM</strong>, <strong>Simpan</strong>, <strong>Baru</strong>, <strong>Cetak BPPB</strong>) untuk akses cepat.</p>
            </div>

            <!-- TAB 2: TUTORIAL LENGKAP PROJECT BOM ASSEMBLY -->
            <div class="modal-bdy" id="guide-pane-pbom" style="display:block; line-height: 1.55; font-size: 10px;">
                <div style="padding:8px 10px; border-radius:5px; background:linear-gradient(90deg, rgba(114,46,209,0.08), rgba(24,144,255,0.08)); border:1px solid rgba(114,46,209,0.25); margin-bottom:8px;">
                    <strong style="color:#531dab; font-size:10.5px;"><i class="fa-solid fa-lightbulb"></i> Konsep Kerja Project BOM Assembly</strong><br>
                    Digunakan oleh <strong>Moldshop</strong>, <strong>Automation</strong>, <strong>Maintenance</strong>, atau departemen lain saat membuat unit/aset baru (misal <em>Mold Baru</em>, <em>Robot Baru</em>, <em>Tools/Jig</em>, atau <em>FG</em>) dari daftar komponen BOM.
                    Sistem otomatis <strong>mengurangi stok</strong> Material, Sparepart, Supporting Material, &amp; Tools (<code>AB = B</code>) dan <strong>menambah stok</strong> hasil Mold/Robot jadi (<code>AB = A</code>) sekaligus menghitung <strong>HPP per unit</strong> — semua tercatat resmi ke tabel <code>bc_issue_hdr</code>, <code>bc_issue_dtl</code>, serta Laporan <strong>IT Inventory 1D</strong>.
                </div>

                <div class="guide-mode-grid">
                    <div class="guide-mode-box" style="border-left:3px solid #722ed1;">
                        <div style="font-weight:700; color:#531dab; margin-bottom:4px;">
                            <i class="fa-solid fa-bolt"></i> Mode 1-Klik Langsung (Fast Assembly)
                        </div>
                        <p style="margin-bottom:4px;">Cocok bila seluruh material diambil sekaligus dan unit Mold/Robot langsung selesai pada hari yang sama.</p>
                        <ul style="margin-left:16px;">
                            <li>Menyimpan Project WO dengan status langsung <code>COMPLETED</code>.</li>
                            <li>Otomatis membuat dokumen keluar (<code>AB=B</code>) — <strong>dikelompokkan rapi 1 dokumen per KLAS komponen</strong> (Raw Materials, Sparepart, Tools, dll).</li>
                            <li>Otomatis membuat dokumen masuk hasil assembly (<code>AB=A</code>, misal <code>MOLD-IN</code> / <code>ROBOT-IN</code>) dengan nilai HPP = Total Biaya BOM / Qty Hasil.</li>
                        </ul>
                    </div>
                    <div class="guide-mode-box" style="border-left:3px solid #13c2c2;">
                        <div style="font-weight:700; color:#08979c; margin-bottom:4px;">
                            <i class="fa-solid fa-list-check"></i> Mode Bertahap (Project WO Open → Ambil Bertahap → Complete)
                        </div>
                        <p style="margin-bottom:4px;">Cocok untuk proyek pengerjaan beberapa hari/minggu (misal perakitan Mold / Robot bertahap).</p>
                        <ul style="margin-left:16px;">
                            <li><strong>Tahap 1:</strong> Simpan Project WO (<code>status=OPEN</code>). Stok belum terpotong.</li>
                            <li><strong>Tahap 2:</strong> Ambil material bertahap sesuai progres lewat tab <em>Daftar Project WO</em> → progress bar terupdate otomatis.</li>
                            <li><strong>Tahap 3:</strong> Saat unit selesai dirakit, klik <strong>Complete Assembly</strong> untuk mencatat hasil masuk (<code>AB=A</code>) &amp; menutup WO.</li>
                        </ul>
                    </div>
                </div>

                <div class="guide-step-card">
                    <strong style="color:var(--primary); font-size:10.5px;"><i class="fa-solid fa-shoe-prints"></i> Langkah-demi-Langkah Penggunaan</strong>
                    <ol style="margin:5px 0 0 18px; display:flex; flex-direction:column; gap:4px;">
                        <li><strong>Pilih Jenis Project &amp; Target Barang:</strong> Pilih jenis proyek (<em>InHouse Mold Baru</em>, <em>Assembly Robot Baru</em>, <em>FG</em>, <em>WIP</em>, <em>Tools/Jig</em>, <em>Sparepart</em>). Klik ikon kaca pembesar (<i class="fa-solid fa-magnifying-glass"></i>) untuk memilih kode target dari Master Barang. Bila kode Mold/Robot baru belum ada, klik tombol hijau <strong>(+)</strong> untuk langsung mendaftarkannya ke <code>bc_material</code>.</li>
                        <li><strong>Susun Daftar Komponen BOM:</strong> Klik <strong>+ Tambah Komponen BOM</strong> untuk memilih bahan lintas klasifikasi (Material, Sparepart, Supporting, Tools). Jika target sudah pernah disimpan resepnya, klik <strong>Muat dari Master BOM</strong>. Centang <em>Simpan resep ke Master BOM</em> agar bisa dipakai ulang di proyek berikutnya.</li>
                        <li><strong>Pilih Eksekusi:</strong> Klik tombol teal <strong>Mode Bertahap (Simpan Project WO Open)</strong> jika material akan diambil mencicil, atau tombol ungu <strong>Mode 1-Klik</strong> untuk langsung potong komponen &amp; tambah stok target sekarang juga.</li>
                        <li><strong>Pengambilan Bertahap (Khusus Mode Bertahap):</strong> Buka tab <strong>Daftar Project WO</strong> → klik <strong>Ambil / Selesaikan</strong> pada baris project <code>OPEN</code> → isi kolom <em>Qty Ambil Skrg</em> → klik <strong>Ambil Material Terisi (Bertahap)</strong>. Dokumen BPPB keluar (<code>AB=B</code>) langsung terbentuk setiap kali pengambilan.</li>
                        <li><strong>Penyelesaian Unit Jadi (Complete Assembly):</strong> Ketika perakitan selesai, klik <strong>Complete Assembly (Masuk Stok Jadi)</strong>. Jika masih ada komponen BOM yang belum diambil, sistem akan menanyakan apakah sisanya ingin dipotong sekalian atau hanya menghitung biaya dari material yang sudah diambil.</li>
                    </ol>
                </div>

                <div class="guide-step-card" style="background:rgba(24,144,255,0.04);">
                    <strong style="color:var(--primary); font-size:10.5px;"><i class="fa-solid fa-database"></i> Jejak Tabel &amp; Rekonsiliasi IT Inventory</strong>
                    <ul style="margin:4px 0 0 18px;">
                        <li>Semua komponen keluar tersimpan di <code>bc_issue_hdr</code> (<code>AB='B'</code>) &amp; <code>bc_issue_dtl</code> dengan referensi <code>wo_no = No Project</code> dan <code>fg = Kode Target</code>.</li>
                        <li>Unit Mold/Robot jadi masuk ke <code>bc_issue_hdr</code> (<code>AB='A'</code>, <code>klas='Mold'</code>/<code>'Robot'</code>) sehingga stok langsung bertambah di <strong>Master Data Barang</strong> &amp; <strong>IT Inventory 1D</strong>.</li>
                        <li>Semua dokumen dapat dilacak dan dicetak ulang kapan saja melalui tab <strong>Browse &amp; TRACE</strong> di sisi kiri layar.</li>
                    </ul>
                </div>
            </div>

            <div class="modal-ftr" style="justify-content:space-between;">
                <span style="font-size:9px; color:var(--text-muted);"><i class="fa-solid fa-circle-info"></i> Klik tab di atas untuk beralih antara Panduan Mutasi Umum &amp; Tutorial Project BOM.</span>
                <button type="button" class="ant-btn ant-btn-primary" onclick="closeModuleGuide()">Mengerti &amp; Tutup</button>
            </div>
        </div>
    </div>

    <!-- ========================================================= -->
    <!-- MODAL: PROJECT BOM ASSEMBLY (1-KLIK & BERTAHAP)           -->
    <!-- ========================================================= -->
    <div class="modal-overlay" id="modalProjectBom">
        <div class="modal-box" style="width: 1120px; max-width: 97vw; max-height: 92vh;">
            <div class="modal-hdr" style="background: linear-gradient(90deg, rgba(114,46,209,0.08), rgba(24,144,255,0.08));">
                <span style="display:flex; align-items:center; gap:7px; color:#531dab;">
                    <i class="fa-solid fa-diagram-project"></i>
                    <strong>Project BOM Assembly — Mold Baru, Robot Baru &amp; Custom Project</strong>
                </span>
                <div style="display:flex; align-items:center; gap:8px;">
                    <button type="button" class="btn-hdr-help" id="btnProjectBomGuide" onclick="openModuleGuide('pbom')" title="Buka Tutorial Lengkap Project BOM Assembly (Mode 1-Klik &amp; Bertahap)">
                        <i class="fa-solid fa-question"></i>
                    </button>
                    <i class="fa-solid fa-xmark" style="cursor:pointer; font-size:13px;" onclick="closeProjectBomModal()" title="Tutup"></i>
                </div>
            </div>

            <div class="pbom-tabs">
                <button type="button" class="pbom-tab-btn active" id="pbom-tab-create" onclick="switchProjectBomTab('create')">
                    <i class="fa-solid fa-plus-circle" style="color:#722ed1;"></i> Buat Project BOM Baru
                </button>
                <button type="button" class="pbom-tab-btn" id="pbom-tab-list" onclick="switchProjectBomTab('list')">
                    <i class="fa-solid fa-list-check" style="color:#1890ff;"></i> Daftar Project WO (Ambil Bertahap &amp; Complete Assembly)
                    <span id="pbom-open-badge" class="pbom-badge-open" style="display:none;">0 Open</span>
                </button>
            </div>

            <!-- SUB-PANE 1: BUAT PROJECT BOM BARU -->
            <div class="modal-bdy" id="pbom-pane-create" style="display:flex; flex-direction:column; gap:8px;">
                <div class="pbom-card-grid">
                    <div class="fld-row">
                        <label>Jenis Project :</label>
                        <div class="fld-input">
                            <select id="pbom-target-klas" onchange="onProjectTargetKlasChange()">
                                <option value="Mold">InHouse Mold Baru (MOLD-IN)</option>
                                <option value="Robot">Assembly Robot Baru (ROBOT-IN)</option>
                                <option value="Finished Goods">Finished Goods Assembly (BJ-IN)</option>
                                <option value="Work In Progress">WIP Sub-Assembly (WIP-IN)</option>
                                <option value="Tools">Pembuatan Tools / Jig (TOOLS-RETUR)</option>
                                <option value="Sparepart">Assembly Sparepart (SP-RETUR)</option>
                            </select>
                        </div>
                    </div>
                    <div class="fld-row">
                        <label>No Project / WO :</label>
                        <div class="fld-input">
                            <input type="text" id="pbom-wo-no" maxlength="20" placeholder="PRJ-M2612-001" style="font-weight:700;">
                            <button type="button" class="ant-btn" onclick="genProjectBomNumber()" title="Generate Nomor Project Baru"><i class="fa-solid fa-wand-magic-sparkles"></i></button>
                        </div>
                    </div>
                    <div class="fld-row">
                        <label>Tanggal :</label>
                        <div class="fld-input">
                            <input type="date" id="pbom-tgl" value="<?= date('Y-m-d') ?>">
                        </div>
                    </div>

                    <div class="fld-row">
                        <label>Target Barang :</label>
                        <div class="fld-input">
                            <input type="text" id="pbom-target-kode" placeholder="Pilih Kode Mold/Robot..." readonly style="font-weight:700; color:var(--primary);">
                            <button type="button" class="ant-btn ant-btn-primary" onclick="pickProjectTargetMaterial()" title="Pilih Target Barang dari Master Barang"><i class="fa-solid fa-magnifying-glass"></i></button>
                            <button type="button" class="ant-btn" onclick="toggleQuickCreateBox()" title="Buat Kode Mold/Robot Baru di Master Barang"><i class="fa-solid fa-plus" style="color:#52c41a;"></i></button>
                        </div>
                    </div>
                    <div class="fld-row">
                        <label>Nama Target :</label>
                        <div class="fld-input">
                            <input type="text" id="pbom-target-nama" placeholder="Nama unit Mold / Robot hasil assembly" readonly>
                        </div>
                    </div>
                    <div class="fld-row">
                        <label>Qty Hasil :</label>
                        <div class="fld-input">
                            <input type="number" id="pbom-target-qty" value="1" min="0.0001" step="any" style="width:75px; text-align:right; font-weight:700;" oninput="recalcProjectBomTotal()">
                            <span id="pbom-target-sat" class="ant-tag" style="white-space:nowrap;">SET</span>
                        </div>
                    </div>

                    <div class="fld-row">
                        <label>Departemen :</label>
                        <div class="fld-input">
                            <select id="pbom-dept">
                                <?php foreach ($deptList as $d): ?>
                                    <option value="<?= htmlspecialchars($d['nama_dept']) ?>"><?= htmlspecialchars($d['nama_dept']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="fld-row">
                        <label>PIC :</label>
                        <div class="fld-input">
                            <input type="text" id="pbom-pic" value="<?= htmlspecialchars($sessionUser) ?>" maxlength="30">
                        </div>
                    </div>
                    <div class="fld-row">
                        <label>Catatan Project :</label>
                        <div class="fld-input">
                            <input type="text" id="pbom-note" maxlength="100" placeholder="Keterangan proyek pembuatan Mold / Robot...">
                        </div>
                    </div>
                </div>

                <!-- Inline Quick Create Master Barang (bila kode Mold/Robot baru belum ada) -->
                <div id="pbom-quick-create-box" style="display:none; padding:8px 12px; background:rgba(82,196,26,0.07); border:1px dashed #52c41a; border-radius:5px; align-items:center; gap:8px; flex-wrap:wrap;">
                    <strong style="font-size:9.5px; color:#389e0d;"><i class="fa-solid fa-sparkles"></i> Buat Target Baru di Master Barang:</strong>
                    <input type="text" id="qc-kode" placeholder="Kode (mis. MLD-2026-01)" style="width:155px;" maxlength="100">
                    <input type="text" id="qc-nama" placeholder="Nama / Uraian Barang (mis. Mold Housing XYZ)" style="flex:1; min-width:200px;" maxlength="255">
                    <input type="text" id="qc-sat" value="SET" placeholder="Satuan" style="width:55px; text-align:center;" maxlength="5">
                    <button type="button" class="ant-btn ant-btn-primary" onclick="submitQuickCreateItem()"><i class="fa-solid fa-check"></i> Simpan ke Master</button>
                    <button type="button" class="ant-btn" onclick="toggleQuickCreateBox(false)">Batal</button>
                </div>

                <!-- Toolbar Komponen BOM -->
                <div style="display:flex; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap;">
                    <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                        <button type="button" class="ant-btn ant-btn-primary" onclick="pickProjectBomComponent()" title="Tambah komponen Material / Sparepart / Supporting Material / Tools ke BOM">
                            <i class="fa-solid fa-plus"></i> Tambah Komponen BOM
                        </button>
                        <button type="button" class="ant-btn" onclick="loadProjectBomTemplate()" title="Muat template resep dari Master BOM (bc_ceisa_bom) bila sudah tersimpan">
                            <i class="fa-solid fa-book-bookmark" style="color:#722ed1;"></i> Muat dari Master BOM
                        </button>
                        <label class="ant-checkbox-label" style="margin-left:6px;">
                            <input type="checkbox" id="pbom-save-master" checked> Simpan resep ke Master BOM
                        </label>
                        <label class="ant-checkbox-label" style="margin-left:6px;">
                            <input type="checkbox" id="pbom-bypass-stok" checked> Abaikan Cek Stok
                        </label>
                    </div>
                    <div style="font-size:10px; font-weight:700; color:var(--primary);">
                        Estimasi Total Nilai BOM: <span id="pbom-total-cost" style="color:#531dab; font-size:11px;">Rp 0</span>
                        <span style="font-weight:500; color:var(--text-muted);" id="pbom-unit-cost">(HPP/unit: Rp 0)</span>
                    </div>
                </div>

                <!-- Tabel Komponen BOM -->
                <div style="flex:1; min-height:200px; max-height:310px; overflow:auto; border:1px solid var(--border-color); border-radius:4px;">
                    <table class="dw" id="tbl-pbom-items">
                        <thead>
                            <tr>
                                <th style="width:28px; text-align:center;">#</th>
                                <th style="width:145px;">Kode Komponen</th>
                                <th>Nama Material / Sparepart / Supporting</th>
                                <th style="width:110px;">KLAS</th>
                                <th style="width:48px; text-align:center;">Sat</th>
                                <th style="width:85px; text-align:right;">Qty BOM</th>
                                <th style="width:80px; text-align:right;">Stok</th>
                                <th style="width:100px; text-align:right;">Harga Unit</th>
                                <th style="width:105px; text-align:right;">Subtotal</th>
                                <th style="width:40px; text-align:center;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="tbody-pbom-items">
                            <tr><td colspan="10" style="text-align:center; padding:24px; color:var(--text-muted);">Belum ada komponen BOM. Klik <strong>+ Tambah Komponen BOM</strong> untuk memilih Material, Sparepart, Supporting Material, atau Tools.</td></tr>
                        </tbody>
                    </table>
                </div>

                <!-- 2 Mode Eksekusi Tersedia -->
                <div style="display:flex; align-items:center; justify-content:space-between; gap:10px; padding-top:6px; border-top:1px solid var(--border-color); flex-wrap:wrap;">
                    <div style="font-size:9px; color:var(--text-muted); line-height:1.4;">
                        <i class="fa-solid fa-circle-info" style="color:var(--primary);"></i>
                        <strong>Mode Bertahap:</strong> Buka Project WO terlebih dahulu, lalu ambil material bertahap sesuai progres &amp; selesaikan saat assembly jadi.<br>
                        <strong>Mode 1-Klik Langsung:</strong> Sekaligus potong stok komponen (<code>AB=B</code> per KLAS) &amp; tambah stok target jadi (<code>AB=A</code>) sekarang juga.
                    </div>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <button type="button" class="btn-top btn-top-new" onclick="submitProjectBom('staged')" title="Buat Project WO Status OPEN untuk diambil materialnya secara bertahap">
                            <i class="fa-solid fa-list-check"></i> Mode Bertahap (Simpan Project WO Open)
                        </button>
                        <button type="button" class="btn-top btn-top-project" onclick="submitProjectBom('one_click')" title="Langsung potong stok seluruh komponen BOM (AB=B) dan tambah stok Mold/Robot jadi (AB=A)">
                            <i class="fa-solid fa-bolt"></i> Mode 1-Klik: Konsumsi BOM &amp; Tambah Stok Jadi
                        </button>
                    </div>
                </div>
            </div>

            <!-- SUB-PANE 2: DAFTAR PROJECT WO (AMBIL BERTAHAP & COMPLETE ASSEMBLY) -->
            <div class="modal-bdy" id="pbom-pane-list" style="display:none; flex-direction:column; gap:8px; overflow-y:auto;">
                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <input type="text" id="pbom-list-search" placeholder="Cari No Project, Kode Target, Departemen..." style="flex:1; min-width:220px;" onkeydown="if(event.key==='Enter') loadProjectBomList()">
                    <select id="pbom-list-status" onchange="loadProjectBomList()" style="width:130px;">
                        <option value="ALL">Semua Status</option>
                        <option value="O">OPEN (Berjalan)</option>
                        <option value="C">COMPLETED (Selesai)</option>
                    </select>
                    <button type="button" class="ant-btn ant-btn-primary" onclick="loadProjectBomList()"><i class="fa-solid fa-rotate"></i> Refresh</button>
                    <button type="button" class="ant-btn" onclick="openWoReportFor('')" title="Buka Tab Report Pemakaian Semua Project WO">
                        <i class="fa-solid fa-chart-column" style="color:#722ed1;"></i> Report Pemakaian WO
                    </button>
                </div>

                <div style="max-height:220px; overflow:auto; border:1px solid var(--border-color); border-radius:4px;">
                    <table class="dw" id="tbl-pbom-list">
                        <thead>
                            <tr>
                                <th style="width:110px;">No Project</th>
                                <th style="width:72px;">Tanggal</th>
                                <th style="width:85px;">Dept</th>
                                <th style="width:120px;">Target Kode</th>
                                <th>Nama Target &amp; Catatan</th>
                                <th style="width:108px;">Progres Ambil</th>
                                <th style="width:88px; text-align:right;">HPP Terpakai</th>
                                <th style="width:78px; text-align:center;">Status</th>
                                <th style="width:205px; text-align:center;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="tbody-pbom-list">
                            <tr><td colspan="9" style="text-align:center; padding:20px;">Memuat daftar Project BOM...</td></tr>
                        </tbody>
                    </table>
                </div>

                <!-- Panel Detail Pengambilan Bertahap / Completion untuk Project Terpilih -->
                <div id="pbom-staged-workspace" style="display:none; border:1px solid rgba(24,144,255,0.35); border-radius:5px; padding:8px 10px; background:rgba(24,144,255,0.03); flex-direction:column; gap:6px;">
                    <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px;">
                        <div>
                            <strong style="color:var(--primary); font-size:10.5px;" id="pbom-ws-title">Detail Project</strong>
                            <span style="font-size:9px; color:var(--text-muted); margin-left:6px;" id="pbom-ws-sub"></span>
                        </div>
                        <div style="display:flex; align-items:center; gap:5px; flex-wrap:wrap;">
                            <label class="ant-checkbox-label"><input type="checkbox" id="pbom-ws-bypass" checked> Abaikan Cek Stok</label>
                            <button type="button" class="ant-btn ant-btn-sm" id="pbom-btn-ws-report" onclick="openWoReportFor(activeStagedWo ? activeStagedWo.wo_no : '')" title="Lihat Report Pemakaian WO Ini">
                                <i class="fa-solid fa-chart-column" style="color:#722ed1;"></i> Report WO
                            </button>
                            <button type="button" class="ant-btn ant-btn-sm ant-btn-danger" id="pbom-btn-delete-wo" style="display:none;" onclick="deleteProjectBom(activeStagedWo ? activeStagedWo.wo_no : '', activeStagedIssueCount)" title="Hapus Project WO (tersedia bila tidak ada transaksi Issue aktif)">
                                <i class="fa-solid fa-trash"></i> Hapus WO
                            </button>
                            <button type="button" class="btn-top btn-top-save" id="pbom-btn-partial" onclick="submitPartialConsume()" style="height:24px; font-size:9px;">
                                <i class="fa-solid fa-boxes-packing"></i> Ambil Material Terisi (Bertahap)
                            </button>
                            <button type="button" class="btn-top btn-top-project" id="pbom-btn-complete" onclick="submitCompleteAssembly()" style="height:24px; font-size:9px;">
                                <i class="fa-solid fa-circle-check"></i> Complete Assembly (Masuk Stok Jadi)
                            </button>
                        </div>
                    </div>

                    <div style="max-height:190px; overflow:auto; border:1px solid var(--border-color); border-radius:4px; background:var(--bg-card);">
                        <table class="dw">
                            <thead>
                                <tr>
                                    <th style="width:28px; text-align:center;">#</th>
                                    <th style="width:130px;">Kode Komponen</th>
                                    <th>Nama Material</th>
                                    <th style="width:95px;">KLAS</th>
                                    <th style="width:45px; text-align:center;">Sat</th>
                                    <th style="width:65px; text-align:right;">BOM Qty</th>
                                    <th style="width:65px; text-align:right;">Sudah Ambil</th>
                                    <th style="width:65px; text-align:right;">Sisa</th>
                                    <th style="width:70px; text-align:right;">Stok</th>
                                    <th style="width:85px; text-align:right; background:rgba(24,144,255,0.08);">Qty Ambil Skrg</th>
                                </tr>
                            </thead>
                            <tbody id="tbody-pbom-ws-items"></tbody>
                        </table>
                    </div>

                    <div id="pbom-ws-docs" style="font-size:9px; color:var(--text-muted); display:flex; flex-wrap:wrap; gap:6px; align-items:center;"></div>
                </div>
            </div>

            <div class="modal-ftr" style="justify-content: space-between;">
                <span style="font-size:9px; color:var(--text-muted);">
                    <i class="fa-solid fa-database"></i> Seluruh pengambilan material (<code>AB=B</code>) &amp; hasil assembly (<code>AB=A</code>) otomatis masuk ke <strong>bc_issue_hdr</strong>, <strong>bc_issue_dtl</strong>, dan Laporan IT Inventory 1D.
                </span>
                <button type="button" class="ant-btn" onclick="closeProjectBomModal()">Tutup</button>
            </div>
        </div>
    </div>

    <!-- ========================================================= -->
    <!-- JAVASCRIPT LOGIC & REACTIVITY                             -->
    <!-- ========================================================= -->
    <script>
        const CMP_ID = <?= json_encode($cmp_id) ?>;
        const MODES_CONFIG = <?= json_encode($issueModes) ?>;
        const LOGGED_IN_PIC = <?= json_encode($sessionUser) ?>;
        const SESSION_USER_KEY = <?= json_encode($sessionUserId ?: 'guest') ?>;
        const SAVED_SERVER_DEPT = <?= json_encode($savedStDept) ?>;

        let detailItems = [];
        let selectedDetailIndex = -1;
        let selectedBrowseId = null;
        let masterMaterialsCache = [];
        let activeSavedDept = SAVED_SERVER_DEPT || '';

        function hexToRgbaSt(color, alpha) {
            if (!color) return `rgba(24, 144, 255, ${alpha})`;
            let hex = String(color).replace('#', '');
            if (hex.length === 3) hex = hex.split('').map(c => c + c).join('');
            const num = parseInt(hex, 16);
            if (isNaN(num)) return `rgba(24, 144, 255, ${alpha})`;
            return `rgba(${(num >> 16) & 255}, ${(num >> 8) & 255}, ${num & 255}, ${alpha})`;
        }

        function syncDeptCardVisual(deptName) {
            const target = String(deptName || '').trim();
            document.querySelectorAll('#stDeptCardBar .kpi-dept-badge').forEach(card => {
                const d = (card.getAttribute('data-dept') || '').trim();
                const col = card.getAttribute('data-color') || '#1890ff';
                const titleEl = card.querySelector('.dept-card-title');
                if (d === target) {
                    card.classList.add('active');
                    card.style.borderColor = col;
                    card.style.background = hexToRgbaSt(col, 0.16);
                    card.style.boxShadow = `0 0 0 1.5px ${col}, 0 2px 6px rgba(0, 0, 0, 0.12)`;
                    card.style.opacity = '1';
                    if (titleEl) titleEl.style.color = col;
                } else {
                    card.classList.remove('active');
                    card.style.borderColor = '';
                    card.style.background = '';
                    card.style.boxShadow = '';
                    card.style.opacity = target ? '0.82' : '1';
                    if (titleEl) titleEl.style.color = '';
                }
            });
            const lblVal = document.getElementById('lblStActiveDeptVal');
            if (lblVal) lblVal.textContent = target || '-';
        }

        function persistStockTransferDept(deptName) {
            const val = String(deptName || '').trim();
            if (!val) return;
            activeSavedDept = val;
            try {
                localStorage.setItem('ceisa_last_dept_st_' + SESSION_USER_KEY, val);
            } catch (e) {}
            const body = new URLSearchParams({ action: 'save_last_dept', dept: val });
            fetch('stock_transfer.php', { method: 'POST', body: body }).catch(() => {});
        }

        const DEPT_LOCKED_MODES = {
            'BB-OUT': ['Production'], 'BB-RETUR': ['Production'],
            'WIP-IN': ['Production'], 'WIP-OUT': ['Production'],
            'BJ-IN': ['Production'], 'BJ-RETUR': ['Production'],
            'SCRAP-IN': ['Production', 'Moldshop'], 'SCRAP-OUT': ['Production', 'Moldshop'],
            'MOLD-OUT': ['Moldshop'], 'MOLD-IN': ['Moldshop'],
            'ROBOT-OUT': ['Automation'], 'ROBOT-IN': ['Automation']
        };

        function isModulAllowedForDept(modulKey, deptName) {
            const reqDepts = DEPT_LOCKED_MODES[modulKey];
            if (!reqDepts) return true; // SP & TOOLS bebas semua departemen
            const list = Array.isArray(reqDepts) ? reqDepts : [reqDepts];
            const dLow = String(deptName || '').trim().toLowerCase();
            return list.some(d => d.toLowerCase() === dLow);
        }

        function getDefaultModulForDept(deptName) {
            const dLow = String(deptName || '').trim().toLowerCase();
            if (dLow === 'production') return 'BB-OUT';
            if (dLow === 'moldshop')   return 'MOLD-OUT';
            if (dLow === 'automation') return 'ROBOT-OUT';
            return 'SP-OUT';
        }

        function enforceDeptModeRules(deptName, autoSwitch = true) {
            const curModul = document.getElementById('hdr-modul')?.value || 'BB-OUT';
            document.querySelectorAll('input[name="rb_modul"]').forEach(radio => {
                const modKey = radio.value;
                const allowed = isModulAllowedForDept(modKey, deptName);
                const label = radio.closest('.radio-item');
                radio.disabled = !allowed;
                if (label) {
                    label.classList.toggle('radio-locked', !allowed);
                    if (!allowed) {
                        const reqList = DEPT_LOCKED_MODES[modKey];
                        const reqDept = Array.isArray(reqList) ? reqList.join(' / ') : (reqList || '');
                        label.title = `Terkunci: Hanya tersedia untuk Departemen ${reqDept}`;
                    } else {
                        label.title = (MODES_CONFIG[modKey]?.title || modKey);
                    }
                }
            });

            if (autoSwitch && !isModulAllowedForDept(curModul, deptName)) {
                const defMod = getDefaultModulForDept(deptName);
                const defRadio = document.querySelector(`input[name="rb_modul"][value="${defMod}"]`);
                if (defRadio) {
                    defRadio.checked = true;
                    onRadioModeChange(defMod, !document.getElementById('hdr-id').value, true);
                }
            }
        }

        function selectDeptCard(deptName, persist = true, opts = {}) {
            const clean = String(deptName || '').trim() || 'Production';
            ensureDeptSelectOption(clean);
            const mapped = document.getElementById('fld-dept')?.value || clean;
            syncDeptCardVisual(mapped);
            const autoSwitch = (opts && opts.autoSwitchInvalid === false) ? false : true;
            enforceDeptModeRules(mapped, autoSwitch);
            if (persist) {
                persistStockTransferDept(mapped);
            }
        }

        // 1. Inisialisasi Halaman
        document.addEventListener('DOMContentLoaded', function() {
            let initDept = SAVED_SERVER_DEPT || '';
            if (!initDept) {
                try {
                    initDept = localStorage.getItem('ceisa_last_dept_st_' + SESSION_USER_KEY) || '';
                } catch (e) {}
            }
            if (!initDept) initDept = 'Production';
            activeSavedDept = initDept;

            selectDeptCard(initDept, false, { autoSwitchInvalid: false });
            const startModul = getDefaultModulForDept(document.getElementById('fld-dept')?.value || initDept);
            const startRadio = document.querySelector(`input[name="rb_modul"][value="${startModul}"]`);
            if (startRadio) startRadio.checked = true;
            onRadioModeChange(startModul, false, true);
            enforceDeptModeRules(document.getElementById('fld-dept')?.value || initDept, true);
            const picInp = document.getElementById('fld-pic');
            if (picInp) picInp.value = LOGGED_IN_PIC;
            genNextNumber();

            // Dengarkan perubahan tema dari portal
            window.addEventListener('message', function(e) {
                if (e.data && e.data.type === 'THEME_CHANGE') {
                    const th = e.data.theme || 'light';
                    document.documentElement.setAttribute('data-theme', th);
                    document.documentElement.style.colorScheme = th;
                }
            });
        });

        // 2. Tab Navigation
        function switchTab(tab) {
            document.querySelectorAll('.vtab-btn').forEach(b => b.classList.remove('active'));
            document.querySelectorAll('.tab-pane').forEach(p => p.classList.remove('active'));

            if (tab === 'entri') {
                document.getElementById('btn-tab-entri').classList.add('active');
                document.getElementById('pane-entri').classList.add('active');
            } else if (tab === 'wo_report') {
                document.getElementById('btn-tab-wo-report').classList.add('active');
                document.getElementById('pane-wo-report').classList.add('active');
                loadWoUsageReport();
            } else {
                document.getElementById('btn-tab-browse').classList.add('active');
                document.getElementById('pane-browse').classList.add('active');
                loadBrowseData();
            }
        }

        function ensureDeptSelectOption(deptVal) {
            const deptSelect = document.getElementById('fld-dept');
            if (!deptSelect) return;
            const clean = String(deptVal || '').trim();
            if (!clean) return;
            const aliasToOfficial = {
                'PR1': 'Production',
                'PRODUKSI': 'Production',
                'FI87': 'Production',
                'FI85': 'Moldshop',
                'MOLDSHOP': 'Moldshop',
                'FI86': 'Maintenance',
                'MAINTENANCE': 'Maintenance',
                'FI88': 'GA/Secretary',
                'GA': 'GA/Secretary',
                'FI89': 'IT',
                'FI90': 'HRD',
                'FI91': 'Lean',
                'FI92': 'QA/QC/HSE',
                'QC': 'QA/QC/HSE',
                'FI93': 'LAB',
                'FI94': 'Dev',
                'FI96': 'Automation',
                'AUTOMATION': 'Automation'
            };
            const mapped = aliasToOfficial[clean.toUpperCase()] || clean;
            const hasOpt = Array.from(deptSelect.options).some(o => o.value === mapped);
            if (!hasOpt) {
                const opt = document.createElement('option');
                opt.value = mapped;
                opt.textContent = mapped;
                deptSelect.appendChild(opt);
            }
            deptSelect.value = mapped;
        }

        // 3. Switch Mode Radio Button (w_issue.srw rb_1 s/d rb_16)
        function onRadioModeChange(modulKey, autoGen = true, preserveHeader = false) {
            const cfg = MODES_CONFIG[modulKey];
            if (!cfg) return;

            document.getElementById('hdr-modul').value = cfg.code;
            document.getElementById('hdr-ab').value = cfg.ab;
            document.getElementById('hdr-klas').value = cfg.klas;

            document.getElementById('lbl-banner-title').textContent = cfg.title;
            document.getElementById('fld-transaksi').value = cfg.transaksi;
            document.getElementById('fld-klas-display').value = cfg.klas;

            const tagArah = document.getElementById('lbl-tag-arah');
            if (cfg.ab === 'B') {
                tagArah.className = 'ant-tag tag-out';
                tagArah.textContent = '📤 PENGELUARAN (AB=B)';
            } else {
                tagArah.className = 'ant-tag tag-in';
                tagArah.textContent = '📥 PENERIMAAN (AB=A)';
            }
            document.getElementById('lbl-tag-klas').textContent = cfg.klas;

            if (!preserveHeader) {
                // Pertahankan Departemen yang sudah dipilih & disimpan user
                if (!document.getElementById('fld-dept').value) {
                    const fallbackDept = activeSavedDept || 'Production';
                    selectDeptCard(fallbackDept, false);
                }

                // PIC selalu otomatis menggunakan nama user yang sedang login bila masih kosong/baru
                const picInp = document.getElementById('fld-pic');
                if (picInp && (!document.getElementById('hdr-id').value || !picInp.value.trim())) {
                    picInp.value = LOGGED_IN_PIC;
                }
            }

            if (autoGen && !document.getElementById('hdr-id').value) {
                genNextNumber();
            }
        }

        // 4. Generate Nomor Bukti Otomatis
        function genNextNumber() {
            const modul = document.getElementById('hdr-modul').value;
            const ab    = document.getElementById('hdr-ab').value;

            fetch(`stock_transfer.php?action=get_next_no&cmp_id=${encodeURIComponent(CMP_ID)}&modul=${encodeURIComponent(modul)}&ab=${encodeURIComponent(ab)}`)
                .then(r => r.json())
                .then(res => {
                    if (res.status === 'OK' && res.next_no) {
                        document.getElementById('fld-no-bukti').value = res.next_no;
                    }
                })
                .catch(() => {});
        }

        // 5. Render Detail Table
        function renderDetailTable() {
            const tbody = document.getElementById('tbody-detail');
            tbody.innerHTML = '';

            let totalQty = 0;
            const isEditMode = document.getElementById('chk-mode-edit').checked;

            if (detailItems.length === 0) {
                tbody.innerHTML = `<tr><td colspan="9" style="text-align:center; padding: 25px; color:var(--text-muted);">
                    <i class="fa-solid fa-box-open" style="font-size: 18px; margin-bottom: 6px; display:block;"></i>
                    Belum ada item barang. Klik tombol <strong>(+) Tambah</strong> di atas atau muat dari Work Order.
                </td></tr>`;
                document.getElementById('lbl-row-count').textContent = '0 Baris';
                document.getElementById('lbl-total-qty').textContent = '0.00';
                return;
            }

            detailItems.forEach((it, idx) => {
                const tr = document.createElement('tr');
                if (idx === selectedDetailIndex) tr.classList.add('selected');

                tr.onclick = () => {
                    selectedDetailIndex = idx;
                    document.querySelectorAll('#tbody-detail tr').forEach(r => r.classList.remove('selected'));
                    tr.classList.add('selected');
                };

                const qtyVal = parseFloat(it.qty || 0);
                totalQty += qtyVal;
                const stokVal = parseFloat(it.stok || 0);
                const isKeluar = (document.getElementById('hdr-ab').value === 'B');
                const isMinus = isKeluar && (qtyVal > stokVal);

                tr.innerHTML = `
                    <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                    <td><strong>${escapeHtml(it.kode_barang)}</strong></td>
                    <td>${escapeHtml(it.nama_barang || '')}</td>
                    <td style="text-align:center;">${escapeHtml(it.sat || 'PCE')}</td>
                    <td style="text-align:right;">
                        ${isEditMode ? 
                            `<input type="number" step="any" min="0" value="${qtyVal}" onchange="updateDetailItem(${idx}, 'qty', this.value)" style="text-align:right; font-weight:700;">` : 
                            `<strong>${qtyVal.toFixed(2)}</strong>`
                        }
                    </td>
                    <td style="text-align:right;">
                        <span class="stock-badge ${isMinus ? 'stock-low' : 'stock-ok'}">
                            ${stokVal.toFixed(2)} ${isMinus ? '⚠️' : '✓'}
                        </span>
                    </td>
                    <td>
                        ${isEditMode ? 
                            `<input type="text" value="${escapeHtml(it.note || '')}" placeholder="Catatan item..." onchange="updateDetailItem(${idx}, 'note', this.value)">` : 
                            escapeHtml(it.note || '-')
                        }
                    </td>
                    <td style="text-align:right;">
                        ${isEditMode ? 
                            `<input type="number" step="any" value="${parseFloat(it.harga || 0)}" onchange="updateDetailItem(${idx}, 'harga', this.value)" style="text-align:right;">` : 
                            (parseFloat(it.harga || 0) > 0 ? parseFloat(it.harga).toLocaleString('id-ID') : '-')
                        }
                    </td>
                    <td style="color:var(--text-muted); font-size:8.5px;">${escapeHtml(it.setby || 'SYSTEM')}</td>
                `;
                tbody.appendChild(tr);
            });

            document.getElementById('lbl-row-count').textContent = `${detailItems.length} Baris`;
            document.getElementById('lbl-total-qty').textContent = totalQty.toFixed(2);
        }

        function updateDetailItem(idx, field, val) {
            if (detailItems[idx]) {
                detailItems[idx][field] = val;
                if (field === 'qty') {
                    renderDetailTable();
                }
            }
        }

        function toggleEditMode() {
            renderDetailTable();
        }

        function deleteDetailRow() {
            if (selectedDetailIndex >= 0 && selectedDetailIndex < detailItems.length) {
                detailItems.splice(selectedDetailIndex, 1);
                selectedDetailIndex = -1;
                renderDetailTable();
            } else if (detailItems.length > 0) {
                detailItems.pop();
                renderDetailTable();
            }
        }

        // 6. Modal Material Picker (Reusable untuk Grid Utama & Project BOM)
        let customMaterialPickerCtx = null;

        function openMaterialPicker(opts = null) {
            customMaterialPickerCtx = opts || null;
            const klas = (opts && opts.klasOverride !== undefined)
                ? opts.klasOverride
                : document.getElementById('hdr-klas').value;
            const label = (opts && opts.klasLabel) ? opts.klasLabel : (klas === 'ALL' ? 'Semua Klasifikasi' : klas);
            document.getElementById('modal-klas-filter').textContent = label;

            const deptSel = document.getElementById('modal-material-dept-select');
            if (deptSel) {
                const defDept = (opts && opts.defaultDept !== undefined)
                    ? opts.defaultDept
                    : (document.getElementById('fld-dept')?.value || 'ALL');
                if (defDept && !Array.from(deptSel.options).some(o => o.value === defDept)) {
                    const opt = document.createElement('option');
                    opt.value = defDept;
                    opt.textContent = defDept;
                    deptSel.appendChild(opt);
                }
                deptSel.value = defDept || 'ALL';
            }

            const klasSel = document.getElementById('modal-material-klas-select');
            const keepWrap = document.getElementById('modal-keep-open-wrap');
            const keepChk  = document.getElementById('chk-modal-keep-open');
            if (klasSel) {
                const allowFilter = !!(opts && opts.allowKlasFilter);
                klasSel.style.display = allowFilter ? 'inline-block' : 'none';
                klasSel.value = (opts && opts.defaultKlas) ? opts.defaultKlas : 'ALL';
            }
            if (keepWrap && keepChk) {
                const allowMulti = !!(opts && opts.allowMulti);
                keepWrap.style.display = allowMulti ? 'inline-flex' : 'none';
                keepChk.checked = false;
            }

            document.getElementById('modal-search-input').value = '';
            document.getElementById('modal-material').style.display = 'flex';
            setTimeout(() => document.getElementById('modal-search-input').focus(), 50);
            filterMaterialModal();
        }

        function closeMaterialPicker() {
            document.getElementById('modal-material').style.display = 'none';
            customMaterialPickerCtx = null;
        }

        function showAllDeptsInMaterialPicker() {
            const deptSel = document.getElementById('modal-material-dept-select');
            if (deptSel) {
                deptSel.value = 'ALL';
                filterMaterialModal();
            }
        }

        function filterMaterialModal() {
            const q = document.getElementById('modal-search-input').value.trim();
            const deptSel = document.getElementById('modal-material-dept-select');
            const deptFilter = deptSel ? deptSel.value : 'ALL';
            const klasSel = document.getElementById('modal-material-klas-select');
            const klas = (customMaterialPickerCtx && customMaterialPickerCtx.allowKlasFilter && klasSel)
                ? klasSel.value
                : ((customMaterialPickerCtx && customMaterialPickerCtx.klasOverride !== undefined)
                    ? customMaterialPickerCtx.klasOverride
                    : document.getElementById('hdr-klas').value);
            const tbody = document.getElementById('tbody-modal-materials');
            tbody.innerHTML = '<tr><td colspan="8" style="text-align:center; padding:20px;"><i class="fa-solid fa-spinner fa-spin"></i> Mencari data master barang...</td></tr>';

            fetch(`stock_transfer.php?action=search_material&cmp_id=${encodeURIComponent(CMP_ID)}&klas=${encodeURIComponent(klas)}&dept=${encodeURIComponent(deptFilter)}&q=${encodeURIComponent(q)}`)
                .then(r => r.json())
                .then(res => {
                    if (res.status === 'OK' && res.items) {
                        masterMaterialsCache = res.items;
                        if (res.items.length === 0) {
                            const extraBtn = (deptFilter && deptFilter !== 'ALL')
                                ? ` <button type="button" class="ant-btn ant-btn-primary ant-btn-sm" style="margin-left:8px;" onclick="showAllDeptsInMaterialPicker()">Tampilkan Semua Departemen</button>`
                                : '';
                            tbody.innerHTML = `<tr><td colspan="8" style="text-align:center; padding:18px; color:var(--text-muted);">Tidak ada barang pada Departemen <strong>${escapeHtml(deptFilter === '__EMPTY__' ? 'Tanpa Departemen' : deptFilter)}</strong>.${extraBtn}</td></tr>`;
                            return;
                        }
                        tbody.innerHTML = '';
                        res.items.forEach(it => {
                            const tr = document.createElement('tr');
                            tr.style.cursor = 'pointer';
                            tr.title = 'Dobel klik baris untuk memilih barang ini ke rincian';
                            tr.ondblclick = () => selectMaterial(it.kode_barang);
                            const deptBadge = it.dept
                                ? `<span class="ant-tag" style="background:rgba(24,144,255,0.1); color:var(--primary); border:1px solid rgba(24,144,255,0.25); font-size:8.5px;">${escapeHtml(it.dept)}</span>`
                                : `<span style="color:var(--text-muted); font-size:8.5px;">-</span>`;
                            tr.innerHTML = `
                                <td><strong style="color:var(--primary);">${escapeHtml(it.kode_barang)}</strong></td>
                                <td>${escapeHtml(it.nama_barang)}</td>
                                <td style="text-align:center;"><span class="ant-tag">${escapeHtml(it.satuan)}</span></td>
                                <td>${escapeHtml(it.klas || '-')}</td>
                                <td>${deptBadge}</td>
                                <td style="text-align:right;">${it.harga > 0 ? it.harga.toLocaleString('id-ID') : '-'}</td>
                                <td style="text-align:center;">${escapeHtml(it.hs_code || '-')}</td>
                                <td style="text-align:center;"></td>
                            `;
                            const btnPick = document.createElement('button');
                            btnPick.type = 'button';
                            btnPick.className = 'ant-btn ant-btn-primary ant-btn-sm';
                            btnPick.textContent = 'Pilih';
                            btnPick.onclick = (e) => {
                                e.stopPropagation();
                                selectMaterial(it.kode_barang);
                            };
                            tr.lastElementChild.appendChild(btnPick);
                            tbody.appendChild(tr);
                        });
                    }
                })
                .catch(() => {
                    tbody.innerHTML = '<tr><td colspan="8" style="text-align:center; color:var(--danger);">Gagal memuat barang.</td></tr>';
                });
        }

        function selectMaterial(kode) {
            const found = masterMaterialsCache.find(m => m.kode_barang === kode);
            if (!found) return;

            const ctx = customMaterialPickerCtx;
            if (ctx && typeof ctx.onPick === 'function') {
                const cb = ctx.onPick;
                const chkKeepEl = document.getElementById('chk-modal-keep-open');
                const keepOpen = !!ctx.keepOpen || (ctx.allowMulti && chkKeepEl && chkKeepEl.checked);
                const tglPick = (ctx.tgl || document.getElementById('fld-tgl').value);
                const needStock = !!ctx.fetchStock;
                if (!keepOpen) closeMaterialPicker();

                if (needStock) {
                    fetch(`stock_transfer.php?action=get_stock&cmp_id=${encodeURIComponent(CMP_ID)}&kode_barang=${encodeURIComponent(kode)}&tgl=${encodeURIComponent(tglPick)}`)
                        .then(r => r.json())
                        .then(sRes => {
                            const curStok = (sRes.status === 'OK') ? parseFloat(sRes.stok || 0) : 0;
                            cb(found, curStok);
                        })
                        .catch(() => cb(found, 0));
                } else {
                    cb(found, 0);
                }
                return;
            }

            // Cek apakah item sudah ada di grid
            const existing = detailItems.find(d => d.kode_barang === kode);
            if (existing) {
                existing.qty = (parseFloat(existing.qty || 0) + 1);
                renderDetailTable();
                closeMaterialPicker();
                return;
            }

            // Ambil stok realtime
            const tgl = document.getElementById('fld-tgl').value;
            fetch(`stock_transfer.php?action=get_stock&cmp_id=${encodeURIComponent(CMP_ID)}&kode_barang=${encodeURIComponent(kode)}&tgl=${encodeURIComponent(tgl)}`)
                .then(r => r.json())
                .then(sRes => {
                    const curStok = (sRes.status === 'OK') ? parseFloat(sRes.stok || 0) : 0;
                    detailItems.push({
                        kode_barang: found.kode_barang,
                        nama_barang: found.nama_barang,
                        sat: found.satuan || 'PCE',
                        qty: 1,
                        stok: curStok,
                        harga: found.harga || 0,
                        note: '',
                        setby: '<?= htmlspecialchars($sessionUser) ?>'
                    });
                    renderDetailTable();
                    closeMaterialPicker();
                })
                .catch(() => {
                    detailItems.push({
                        kode_barang: found.kode_barang,
                        nama_barang: found.nama_barang,
                        sat: found.satuan || 'PCE',
                        qty: 1,
                        stok: 0,
                        harga: found.harga || 0,
                        note: '',
                        setby: '<?= htmlspecialchars($sessionUser) ?>'
                    });
                    renderDetailTable();
                    closeMaterialPicker();
                });
        }

        // =========================================================
        // 6b. POWERBUILDER w_issue CLIPBOARD FEATURE (F2 & F3)
        // Mengadopsi event rahasia & dw_rahasia w_issue.srw PB Desktop
        // =========================================================

        // F2: Copy detail table to clipboard (saveas('', clipboard!, true))
        function copyDetailToClipboard() {
            if (!detailItems || detailItems.length === 0) {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'info',
                    title: 'Tabel rincian masih kosong, tidak ada data untuk dicopy.',
                    showConfirmButton: false,
                    timer: 2500
                });
                return;
            }

            let tsv = "Kode Barang\tNama Barang\tSat\tQty\tStok\tHarga\tNote\n";
            detailItems.forEach(it => {
                tsv += `${it.kode_barang}\t${it.nama_barang}\t${it.sat}\t${it.qty}\t${it.stok}\t${it.harga}\t${it.note || ''}\n`;
            });

            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(tsv).then(() => {
                    Swal.fire({
                        toast: true,
                        position: 'top-end',
                        icon: 'success',
                        title: `Data (${detailItems.length} baris) berhasil dicopy ke clipboard!`,
                        showConfirmButton: false,
                        timer: 2500
                    });
                }).catch(() => fallbackCopyText(tsv));
            } else {
                fallbackCopyText(tsv);
            }
        }

        function fallbackCopyText(text) {
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed';
            ta.style.left = '-9999px';
            document.body.appendChild(ta);
            ta.select();
            try {
                document.execCommand('copy');
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: `Data (${detailItems.length} baris) berhasil dicopy ke clipboard!`,
                    showConfirmButton: false,
                    timer: 2500
                });
            } catch (e) {
                Swal.fire('Error', 'Gagal menyalin ke clipboard browser.', 'error');
            }
            document.body.removeChild(ta);
        }

        // F3: Paste detail from Excel clipboard (dw_rahasia.importclipboard)
        async function pasteDetailFromClipboard() {
            if (navigator.clipboard && navigator.clipboard.readText) {
                try {
                    const clipText = await navigator.clipboard.readText();
                    if (clipText && clipText.trim().length > 0) {
                        parseAndProcessExcelText(clipText);
                        return;
                    }
                } catch (err) {
                    console.warn('Clipboard readText ditolak/tidak diizinkan:', err);
                }
            }
            openPasteModal();
        }

        function openPasteModal() {
            document.getElementById('txt-paste-clipboard').value = '';
            document.getElementById('chk-paste-replace').checked = (detailItems.length === 0);
            document.getElementById('lbl-paste-preview-count').textContent = '';
            document.getElementById('modal-paste-excel').style.display = 'flex';
            setTimeout(() => {
                const ta = document.getElementById('txt-paste-clipboard');
                ta.focus();
            }, 100);
        }

        function closePasteModal() {
            document.getElementById('modal-paste-excel').style.display = 'none';
        }

        function submitPastedText() {
            const txt = document.getElementById('txt-paste-clipboard').value.trim();
            if (!txt) {
                Swal.fire('Validasi', 'Silakan tempel (Ctrl+V) data dari Excel terlebih dahulu.', 'warning');
                return;
            }
            const forceReplace = document.getElementById('chk-paste-replace').checked;
            parseAndProcessExcelText(txt, forceReplace);
        }

        function parseAndProcessExcelText(rawText, forceReplace = null) {
            const lines = rawText.split(/\r?\n/);
            const parsed = [];

            for (let i = 0; i < lines.length; i++) {
                const line = lines[i].trim();
                if (!line) continue;

                let cols = [];
                if (line.includes('\t')) {
                    cols = line.split('\t');
                } else if (line.includes(';')) {
                    cols = line.split(';');
                } else if (line.includes(',')) {
                    cols = line.split(',');
                } else {
                    cols = line.split(/\s+/);
                }

                if (cols.length === 0) continue;
                const kode = cols[0].trim();
                if (!kode) continue;

                // Abaikan header jika baris pertama memuat kata 'kode', 'item', 'part', 'qty'
                if (i === 0 && (kode.toLowerCase().includes('kode') || kode.toLowerCase().includes('item') || kode.toLowerCase().includes('part'))) {
                    continue;
                }

                let qtyRaw = (cols[1] || '1').trim();
                // Normalisasi pemisah ribuan dan desimal
                let cleanedQty = qtyRaw.replace(/\s+/g, '');
                if (cleanedQty.includes(',') && cleanedQty.includes('.')) {
                    if (cleanedQty.lastIndexOf(',') > cleanedQty.lastIndexOf('.')) {
                        cleanedQty = cleanedQty.replace(/\./g, '').replace(',', '.');
                    } else {
                        cleanedQty = cleanedQty.replace(/,/g, '');
                    }
                } else if (cleanedQty.includes(',')) {
                    cleanedQty = cleanedQty.replace(',', '.');
                }

                const qty = parseFloat(cleanedQty);
                if (isNaN(qty) && i === 0) {
                    continue; // Header baris
                }

                parsed.push({
                    kode_barang: kode,
                    qty: (!isNaN(qty) && qty > 0) ? qty : 1
                });
            }

            if (parsed.length === 0) {
                Swal.fire('Format Data', 'Tidak ditemukan data valid dari clipboard. Pastikan format terdiri dari minimal 2 kolom:<br><strong>Kode Barang [Tab] Qty</strong>', 'warning');
                return;
            }

            if (forceReplace === true || forceReplace === false) {
                execImportBatch(parsed, forceReplace);
            } else if (detailItems.length > 0) {
                Swal.fire({
                    title: `Impor ${parsed.length} Item Excel`,
                    text: `Terdapat ${detailItems.length} baris di tabel saat ini. Apakah Anda ingin menambahkan data baru atau mengganti seluruh isi tabel?`,
                    icon: 'question',
                    showCancelButton: true,
                    showDenyButton: true,
                    confirmButtonText: '<i class="fa-solid fa-plus"></i> Tambahkan (Append)',
                    denyButtonText: '<i class="fa-solid fa-rotate"></i> Ganti Semua (Replace)',
                    cancelButtonText: 'Batal'
                }).then(res => {
                    if (res.isConfirmed) {
                        execImportBatch(parsed, false);
                    } else if (res.isDenied) {
                        execImportBatch(parsed, true);
                    }
                });
            } else {
                execImportBatch(parsed, true);
            }
        }

        function execImportBatch(parsed, isReplace) {
            const tgl = document.getElementById('fld-tgl').value;
            Swal.fire({
                title: 'Memproses Clipboard Excel...',
                text: `Memvalidasi master barang dan mengambil stok untuk ${parsed.length} item...`,
                allowOutsideClick: false,
                didOpen: () => Swal.showLoading()
            });

            const formData = new FormData();
            formData.append('tgl', tgl);
            formData.append('items', JSON.stringify(parsed));

            fetch(`stock_transfer.php?action=lookup_materials_batch&cmp_id=${encodeURIComponent(CMP_ID)}`, {
                method: 'POST',
                body: formData
            })
            .then(r => r.json())
            .then(res => {
                if (res.status === 'OK' && res.items) {
                    if (isReplace) {
                        detailItems = [];
                    }
                    let addedCount = 0;
                    let notFoundCount = 0;

                    res.items.forEach(it => {
                        if (!it.found) notFoundCount++;
                        const existing = detailItems.find(d => d.kode_barang.toUpperCase() === it.kode_barang.toUpperCase());
                        if (existing) {
                            existing.qty = parseFloat(existing.qty || 0) + parseFloat(it.qty || 0);
                        } else {
                            detailItems.push({
                                kode_barang: it.kode_barang,
                                nama_barang: it.nama_barang,
                                sat: it.sat || 'PCE',
                                qty: parseFloat(it.qty || 0),
                                stok: parseFloat(it.stok || 0),
                                harga: parseFloat(it.harga || 0),
                                note: it.note || '',
                                setby: '<?= htmlspecialchars($sessionUser) ?>'
                            });
                        }
                        addedCount++;
                    });

                    renderDetailTable();
                    closePasteModal();

                    let msg = `Berhasil memuat <strong>${addedCount}</strong> item dari Excel!`;
                    if (notFoundCount > 0) {
                        msg += `<br><small style="color:var(--warning);"><i class="fa-solid fa-triangle-exclamation"></i> Catatan: ${notFoundCount} kode barang tidak terdaftar di Master Material.</small>`;
                    }
                    Swal.fire({
                        icon: 'success',
                        title: 'Impor Clipboard Selesai',
                        html: msg
                    });
                } else {
                    Swal.fire('Gagal', res.message || 'Gagal memproses data material.', 'error');
                }
            })
            .catch(err => {
                Swal.fire('Error', 'Terjadi kesalahan saat memproses data batch: ' + err.message, 'error');
            });
        }

        // Global Shortcut: F2 (Copy Clipboard) & F3 (Paste Excel)
        document.addEventListener('keydown', function(e) {
            // Jika modal paste sedang terbuka, biarkan textarea menangani input kecuali Escape
            const pasteModal = document.getElementById('modal-paste-excel');
            if (pasteModal && pasteModal.style.display === 'flex') {
                if (e.key === 'Escape') closePasteModal();
                return;
            }

            if (e.key === 'F2') {
                e.preventDefault();
                copyDetailToClipboard();
            } else if (e.key === 'F3') {
                e.preventDefault();
                pasteDetailFromClipboard();
            }
        });

        // 7. Modal Work Order (WO) Picker
        function openWoPicker() {
            document.getElementById('modal-wo-search').value = '';
            document.getElementById('modal-wo').style.display = 'flex';
            loadWoList();
        }

        function closeWoPicker() {
            document.getElementById('modal-wo').style.display = 'none';
        }

        function loadWoList() {
            const q = document.getElementById('modal-wo-search').value.trim();
            const tbody = document.getElementById('tbody-modal-wo');
            tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; padding:15px;">Mencari Work Order...</td></tr>';

            fetch(`stock_transfer.php?action=search_wo&cmp_id=${encodeURIComponent(CMP_ID)}&q=${encodeURIComponent(q)}`)
                .then(r => r.json())
                .then(res => {
                    if (res.status === 'OK' && res.wos) {
                        if (res.wos.length === 0) {
                            tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; padding:15px; color:var(--text-muted);">Tidak ada Work Order aktif.</td></tr>';
                            return;
                        }
                        tbody.innerHTML = '';
                        res.wos.forEach(w => {
                            const tr = document.createElement('tr');
                            tr.innerHTML = `
                                <td><strong>${escapeHtml(w.wo_no)}</strong></td>
                                <td>${escapeHtml(w.wo_dt || '-')}</td>
                                <td>${escapeHtml(w.wo_type || 'PRODUKSI')}</td>
                                <td>${escapeHtml(w.dept || '')} - ${escapeHtml(w.note || '')}</td>
                                <td style="text-align:center;">
                                    <button type="button" class="ant-btn ant-btn-primary ant-btn-sm" onclick="selectWo('${escapeHtml(w.wo_no)}')">Pilih</button>
                                </td>
                            `;
                            tbody.appendChild(tr);
                        });
                    }
                })
                .catch(() => {
                    tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:var(--danger);">Gagal memuat WO.</td></tr>';
                });
        }

        function selectWo(woNo) {
            document.getElementById('fld-wo-no').value = woNo;
            closeWoPicker();

            // Tanya user apakah ingin memuat BOM otomatis
            Swal.fire({
                title: 'Muat Kebutuhan Material WO?',
                text: `Apakah Anda ingin memuat daftar material BOM untuk WO ${woNo} ke dalam tabel rincian?`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Ya, Muat Material',
                cancelButtonText: 'Hanya Isi Nomor WO'
            }).then(result => {
                if (result.isConfirmed) {
                    fetch(`stock_transfer.php?action=load_wo_items&cmp_id=${encodeURIComponent(CMP_ID)}&wo_no=${encodeURIComponent(woNo)}`)
                        .then(r => r.json())
                        .then(res => {
                            if (res.status === 'OK' && res.items && res.items.length > 0) {
                                detailItems = [];
                                res.items.forEach(it => {
                                    const sisa = parseFloat(it.qty_sisa || it.qty || 0);
                                    if (sisa > 0) {
                                        detailItems.push({
                                            kode_barang: it.kode_barang,
                                            nama_barang: it.nama_barang || '',
                                            sat: it.sat || 'PCE',
                                            qty: sisa,
                                            stok: 0,
                                            harga: parseFloat(it.harga || 0),
                                            note: `WO: ${woNo}`,
                                            setby: '<?= htmlspecialchars($sessionUser) ?>'
                                        });
                                    }
                                });
                                renderDetailTable();
                                Swal.fire('Berhasil', `${detailItems.length} item material BOM berhasil dimuat.`, 'success');
                            } else {
                                Swal.fire('Info', 'Tidak ditemukan item material pada WO ini.', 'info');
                            }
                        });
                }
            });
        }

        // 8. Simpan Transaksi (Mengadopsi ue_save w_issue.srw)
        function saveTransaction() {
            const id       = document.getElementById('hdr-id').value;
            const modul    = document.getElementById('hdr-modul').value;
            const no_bukti = document.getElementById('fld-no-bukti').value.trim();
            const tgl      = document.getElementById('fld-tgl').value;
            const dept     = document.getElementById('fld-dept').value;
            const ab       = document.getElementById('hdr-ab').value;
            const klas     = document.getElementById('hdr-klas').value;
            const pic      = document.getElementById('fld-pic').value.trim();
            const wo_no    = document.getElementById('fld-wo-no').value.trim();
            const job      = document.getElementById('fld-job').value.trim();
            const note     = document.getElementById('fld-note').value.trim();
            const bypass   = document.getElementById('chk-bypass-stok').checked ? 1 : 0;

            if (!no_bukti) {
                Swal.fire('Validasi', 'Nomor Bukti/Transaksi tidak boleh kosong!', 'warning');
                return;
            }
            if (!dept) {
                Swal.fire('Validasi', 'Departemen belum dipilih!', 'warning');
                return;
            }
            if (detailItems.length === 0) {
                Swal.fire('Validasi', 'Daftar item barang masih kosong! Tambahkan minimal 1 item.', 'warning');
                return;
            }

            const formData = new FormData();
            formData.append('id', id);
            formData.append('modul', modul);
            formData.append('no_bukti', no_bukti);
            formData.append('tgl', tgl);
            formData.append('dept', dept);
            formData.append('ab', ab);
            formData.append('klas', klas);
            formData.append('pic', pic);
            formData.append('wo_no', wo_no);
            formData.append('job', job);
            formData.append('note', note);
            formData.append('bypass_stock', bypass);
            formData.append('items', JSON.stringify(detailItems));

            fetch(`stock_transfer.php?action=save&cmp_id=${encodeURIComponent(CMP_ID)}`, {
                method: 'POST',
                body: formData
            })
            .then(r => r.json())
            .then(res => {
                if (res.status === 'OK') {
                    document.getElementById('hdr-id').value = res.id;
                    document.getElementById('btn-print').style.display = 'inline-flex';
                    document.getElementById('btn-delete').style.display = 'inline-flex';
                    Swal.fire('Sukses Simpan', res.message, 'success');
                } else {
                    Swal.fire('Gagal Simpan', res.message, 'error');
                }
            })
            .catch(err => {
                Swal.fire('Error', 'Terjadi kesalahan sistem: ' + err.message, 'error');
            });
        }

        // 9. Reset Form Baru (Mengadopsi wf_init w_issue.srw)
        function resetForm() {
            document.getElementById('hdr-id').value = '';
            document.getElementById('fld-wo-no').value = '';
            document.getElementById('fld-job').value = '';
            document.getElementById('fld-note').value = '';
            document.getElementById('fld-pic').value = LOGGED_IN_PIC;
            if (activeSavedDept) {
                selectDeptCard(activeSavedDept, false);
            }
            document.getElementById('btn-delete').style.display = 'none';
            detailItems = [];
            selectedDetailIndex = -1;
            renderDetailTable();
            genNextNumber();
        }

        // 10. Cetak BPPB
        function printTransaction() {
            const id = document.getElementById('hdr-id').value;
            if (!id) {
                Swal.fire('Info', 'Simpan transaksi terlebih dahulu sebelum mencetak formulir BPPB.', 'info');
                return;
            }
            window.open(`stock_transfer.php?action=print&cmp_id=${encodeURIComponent(CMP_ID)}&id=${encodeURIComponent(id)}`, '_blank', 'width=900,height=700');
        }

        // 11. Hapus Transaksi
        function deleteTransaction() {
            const id = document.getElementById('hdr-id').value;
            const no = document.getElementById('fld-no-bukti').value;
            if (!id) return;

            Swal.fire({
                title: 'Hapus Transaksi?',
                text: `Yakin ingin menghapus mutasi transaksi ${no}? Tindakan ini tidak dapat dibatalkan.`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#ff4d4f',
                confirmButtonText: 'Ya, Hapus Data',
                cancelButtonText: 'Batal'
            }).then(result => {
                if (result.isConfirmed) {
                    const formData = new FormData();
                    formData.append('id', id);
                    fetch(`stock_transfer.php?action=delete&cmp_id=${encodeURIComponent(CMP_ID)}`, {
                        method: 'POST',
                        body: formData
                    })
                    .then(r => r.json())
                    .then(res => {
                        if (res.status === 'OK') {
                            Swal.fire('Terhapus', res.message, 'success');
                            resetForm();
                        } else {
                            Swal.fire('Gagal', res.message, 'error');
                        }
                    });
                }
            });
        }

        // 12. Load Browse Data (d_mutasi_prod_data.srd)
        function loadBrowseData() {
            const dt1   = document.getElementById('filter-dt1').value;
            const dt2   = document.getElementById('filter-dt2').value;
            const dept  = document.getElementById('filter-dept').value;
            const klas  = document.getElementById('filter-klas').value;
            const ab    = document.getElementById('filter-ab').value;
            const q     = document.getElementById('filter-q').value.trim();
            const tbody = document.getElementById('tbody-browse');

            tbody.innerHTML = '<tr><td colspan="14" style="text-align:center; padding:20px;">Memuat data mutasi produksi...</td></tr>';

            const url = `stock_transfer.php?action=list&cmp_id=${encodeURIComponent(CMP_ID)}&dt1=${encodeURIComponent(dt1)}&dt2=${encodeURIComponent(dt2)}&dept=${encodeURIComponent(dept)}&klas=${encodeURIComponent(klas)}&ab=${encodeURIComponent(ab)}&q=${encodeURIComponent(q)}`;

            fetch(url)
                .then(r => {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    return r.json();
                })
                .then(res => {
                    if (res && res.status === 'OK' && Array.isArray(res.data)) {
                        if (res.data.length === 0) {
                            tbody.innerHTML = '<tr><td colspan="14" style="text-align:center; padding:20px; color:var(--text-muted);">Tidak ada transaksi mutasi produksi pada periode ini.</td></tr>';
                            document.getElementById('lbl-browse-count').textContent = '0 Baris';
                            return;
                        }

                        tbody.innerHTML = '';
                        document.getElementById('lbl-browse-count').textContent = `${res.count} Baris Ditemukan`;

                        res.data.forEach((r, idx) => {
                            const tr = document.createElement('tr');
                            tr.setAttribute('data-id', r.id_hdr);
                            tr.setAttribute('data-kode', r.kode_barang);

                            // Single click: Highlight & Trace
                            tr.onclick = () => {
                                document.querySelectorAll('#tbody-browse tr').forEach(row => row.classList.remove('selected'));
                                tr.classList.add('selected');
                                selectedBrowseId = r.id_hdr;
                                if (document.getElementById('chk-trace').checked) {
                                    loadTraceData(r.kode_barang, r.id_hdr);
                                }
                            };

                            // Double click: Edit in Tab Entri
                            tr.ondblclick = () => {
                                loadTransactionToEntri(r.id_hdr);
                            };

                            const isOut = (r.AB === 'B');
                            tr.innerHTML = `
                                <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                                <td><strong>${escapeHtml(r.no_bukti)}</strong></td>
                                <td>${escapeHtml(r.tgl)}</td>
                                <td style="text-align:center;">
                                    <span class="ant-tag ${isOut ? 'tag-out' : 'tag-in'}">${r.AB === 'B' ? 'KELUAR' : 'MASUK'}</span>
                                </td>
                                <td>${escapeHtml(r.klas || '-')}</td>
                                <td>${escapeHtml(r.dept || '-')}</td>
                                <td><strong>${escapeHtml(r.kode_barang)}</strong></td>
                                <td>${escapeHtml(r.nama_barang || '')}</td>
                                <td style="text-align:center;">${escapeHtml(r.sat || 'PCE')}</td>
                                <td style="text-align:right;"><strong>${parseFloat(r.qty || 0).toFixed(2)}</strong></td>
                                <td style="text-align:right;">${parseFloat(r.harga || 0) > 0 ? parseFloat(r.harga).toLocaleString('id-ID') : '-'}</td>
                                <td>${escapeHtml(r.wo_no || '-')}</td>
                                <td>${escapeHtml(r.pic || '-')}</td>
                                <td style="color:var(--text-muted); font-size:8.5px;">${escapeHtml(r.setby || '-')}</td>
                            `;
                            tbody.appendChild(tr);
                        });
                    } else {
                        const errMsg = (res && res.message) ? escapeHtml(res.message) : 'Respon server tidak valid.';
                        tbody.innerHTML = `<tr><td colspan="14" style="text-align:center; padding:20px; color:var(--danger);">${errMsg}</td></tr>`;
                        document.getElementById('lbl-browse-count').textContent = '0 Baris';
                    }
                })
                .catch(err => {
                    tbody.innerHTML = `<tr><td colspan="14" style="text-align:center; padding:20px; color:var(--danger);">Gagal memuat data mutasi: ${escapeHtml(err && err.message ? err.message : String(err))}</td></tr>`;
                    document.getElementById('lbl-browse-count').textContent = '0 Baris';
                });
        }

        // 13. Load Transaction ke Tab Entri saat Dobel Klik
        function loadTransactionToEntri(idHdr) {
            fetch(`stock_transfer.php?action=detail&cmp_id=${encodeURIComponent(CMP_ID)}&id=${encodeURIComponent(idHdr)}`)
                .then(r => r.json())
                .then(res => {
                    if (res.status === 'OK' && res.header) {
                        const h = res.header;
                        let matchedRadio = 'BB-OUT';
                        const hKlasLow = String(h.klas || '').toLowerCase();
                        for (const [key, cfg] of Object.entries(MODES_CONFIG)) {
                            if ((cfg.klas || '').toLowerCase() === hKlasLow && cfg.ab === h.AB) {
                                matchedRadio = cfg.code || key;
                                break;
                            }
                        }
                        const rInput = document.querySelector(`input[name="rb_modul"][value="${matchedRadio}"]`);
                        if (rInput) rInput.checked = true;
                        onRadioModeChange(matchedRadio, false, true);

                        document.getElementById('hdr-id').value = h.id;
                        document.getElementById('fld-no-bukti').value = h.no_bukti;
                        document.getElementById('fld-tgl').value = h.tgl;
                        selectDeptCard(h.dept || 'Production', false, { autoSwitchInvalid: false });
                        document.getElementById('fld-wo-no').value = h.wo_no || '';
                        document.getElementById('fld-job').value = h.fg || '';
                        document.getElementById('fld-pic').value = h.pic || LOGGED_IN_PIC;
                        document.getElementById('fld-note').value = h.note || '';

                        detailItems = res.details.map(d => ({
                            kode_barang: d.kode_barang,
                            nama_barang: d.nama_barang,
                            sat: d.sat || 'PCE',
                            qty: parseFloat(d.qty || 0),
                            stok: parseFloat(d.stok || 0),
                            harga: parseFloat(d.harga || 0),
                            note: d.note || '',
                            setby: d.setby || 'SYSTEM'
                        }));

                        renderDetailTable();
                        document.getElementById('btn-print').style.display = 'inline-flex';
                        document.getElementById('btn-delete').style.display = 'inline-flex';

                        // Beralih ke tab Entri
                        switchTab('entri');
                    }
                });
        }

        // 14. Trace Panel (d_issue_aju.srd)
        function toggleTracePanel(forceOpen = null) {
            const panel = document.getElementById('panel-trace');
            const chk = document.getElementById('chk-trace');
            const shouldOpen = (forceOpen !== null) ? forceOpen : chk.checked;

            panel.style.display = shouldOpen ? 'flex' : 'none';
            chk.checked = shouldOpen;

            if (shouldOpen && selectedBrowseId) {
                const selectedTr = document.querySelector('#tbody-browse tr.selected');
                if (selectedTr) {
                    const kode = selectedTr.getAttribute('data-kode');
                    loadTraceData(kode, selectedBrowseId);
                }
            }
        }

        // Toggle Vtab Strip (Expand / Collapse)
        function toggleVtabStrip() {
            const strip = document.getElementById('vtabStrip');
            if (!strip) return;
            strip.classList.toggle('expanded');
            const isExp = strip.classList.contains('expanded');
            try { localStorage.setItem('mutasi_vtab_expanded', isExp ? '1' : '0'); } catch(e){}
            updateVtabStripUi(isExp);
        }

        function updateVtabStripUi(isExp) {
            const strip = document.getElementById('vtabStrip');
            if (!strip) return;
            const headerText = strip.querySelector('.vtab-header-text');
            const toggleIcon = document.getElementById('vtabToggleIcon');
            const guideBtn = document.getElementById('btnGuideVtab');
            if (isExp) {
                if (headerText) headerText.style.display = 'inline';
                if (toggleIcon) {
                    toggleIcon.style.display = 'inline';
                    toggleIcon.className = 'fa-solid fa-angles-left';
                }
                if (guideBtn) {
                    guideBtn.style.width = '100%';
                    guideBtn.innerHTML = '<i class="fa-solid fa-circle-question" style="color:var(--primary); font-size:11px;"></i> <span style="margin-left:4px; font-weight:600;">Panduan SOP</span>';
                }
            } else {
                if (headerText) headerText.style.display = 'none';
                if (toggleIcon) toggleIcon.style.display = 'none';
                if (guideBtn) {
                    guideBtn.style.width = '26px';
                    guideBtn.innerHTML = '<i class="fa-solid fa-circle-question" style="color:var(--primary); font-size:13px;"></i>';
                }
            }
        }

        // Inisialisasi status vtab dari localStorage saat muat
        document.addEventListener('DOMContentLoaded', () => {
            const savedExp = localStorage.getItem('mutasi_vtab_expanded') === '1';
            const strip = document.getElementById('vtabStrip');
            if (strip && savedExp) {
                strip.classList.add('expanded');
                updateVtabStripUi(true);
            }
        });

        function loadTraceData(kodeBarang, idIssue) {
            const lblItem = document.getElementById('lbl-trace-item');
            if (lblItem) lblItem.textContent = kodeBarang || '-';
            const tbody = document.getElementById('tbody-trace');
            tbody.innerHTML = '<tr><td colspan="11" style="text-align:center; padding:12px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Melacak dokumen pabean masuk...</td></tr>';

            fetch(`stock_transfer.php?action=trace_data&cmp_id=${encodeURIComponent(CMP_ID)}&kode_barang=${encodeURIComponent(kodeBarang)}&id_issue=${encodeURIComponent(idIssue)}`)
                .then(r => r.json())
                .then(res => {
                    if (res && res.status === 'OK') {
                        const traces = res.traces || [];
                        if (traces.length === 0) {
                            tbody.innerHTML = `
                                <tr>
                                    <td colspan="11" style="text-align:center; padding:16px; color:var(--text-muted);">
                                        <i class="fa-solid fa-box-open" style="font-size:16px; color:#bfbfbf; margin-bottom:4px; display:block;"></i>
                                        <b>Tidak ada data dokumen pabean inbound untuk item ini.</b><br>
                                        <span style="font-size:8.5px;">Item ini merupakan barang jadi/WIP hasil olahan produksi atau belum memiliki dokumen pemasukan (BC 2.3 / 2.7 / 4.0) di IT Inventory.</span>
                                    </td>
                                </tr>
                            `;
                            return;
                        }
                        let noteHeader = '';
                        if (res.bom_info) {
                            noteHeader = `<tr><td colspan="11" style="background:rgba(24,144,255,0.06); padding:4px 8px; font-size:8.5px; color:var(--primary); font-weight:600;"><i class="fa-solid fa-circle-info"></i> ${escapeHtml(res.bom_info)}</td></tr>`;
                        }
                        tbody.innerHTML = noteHeader;
                        traces.forEach(t => {
                            const tr = document.createElement('tr');
                            tr.innerHTML = `
                                <td><span class="ant-tag tag-in" style="font-size:8.5px; font-weight:600;">${escapeHtml(t.KODE_DOKUMEN_PABEAN || 'BC 2.3')}</span></td>
                                <td>${escapeHtml(t.SUPPLIER || '-')}</td>
                                <td style="font-family:monospace;">${escapeHtml(t.NOMOR_AJU || '-')}</td>
                                <td><strong>${escapeHtml(t.NOMOR_DAFTAR || '-')}</strong></td>
                                <td>${escapeHtml(t.TANGGAL_DAFTAR || '-')}</td>
                                <td style="text-align:center;">${escapeHtml(t.SERI_BARANG || '1')}</td>
                                <td style="font-family:monospace; font-weight:600; color:var(--primary);">${escapeHtml(t.KODE_BARANG || '-')}</td>
                                <td>${escapeHtml(t.URAIAN || '-')}</td>
                                <td style="text-align:center;"><span class="ant-tag" style="font-size:8.5px;">${escapeHtml(t.SAT || 'PCE')}</span></td>
                                <td style="text-align:right;"><strong>${parseFloat(t.REAL_QTY || 0).toLocaleString('id-ID', {minimumFractionDigits: 2, maximumFractionDigits: 4})}</strong></td>
                                <td style="text-align:right;">${parseFloat(t.HARGA || 0) > 0 ? parseFloat(t.HARGA).toLocaleString('id-ID', {minimumFractionDigits: 2, maximumFractionDigits: 2}) : '-'}</td>
                            `;
                            tbody.appendChild(tr);
                        });
                    } else {
                        tbody.innerHTML = '<tr><td colspan="11" style="text-align:center; padding:12px; color:var(--text-muted);"><i class="fa-solid fa-box-open"></i> Tidak ada data dokumen pabean inbound untuk item ini.</td></tr>';
                    }
                })
                .catch(err => {
                    console.warn('Trace fetch info:', err);
                    tbody.innerHTML = '<tr><td colspan="11" style="text-align:center; padding:12px; color:var(--text-muted);"><i class="fa-solid fa-box-open"></i> Tidak ada data dokumen pabean inbound untuk item ini.</td></tr>';
                });
        }

        // 15. Ekspor Excel
        function exportBrowseExcel() {
            const tbl = document.getElementById('tbl-browse');
            const wb = XLSX.utils.table_to_book(tbl, { sheet: "Mutasi_Produksi" });
            XLSX.writeFile(wb, `Mutasi_Produksi_${CMP_ID}_${new Date().toISOString().slice(0,10)}.xlsx`);
        }

        // 16. Panduan SOP Modul & Tutorial Lengkap Project BOM
        function openModuleGuide(tab = null) {
            document.getElementById('modal-guide').style.display = 'flex';
            const pbomVisible = (document.getElementById('modalProjectBom').style.display === 'flex');
            switchGuideTab(tab || (pbomVisible ? 'pbom' : 'sop'));
        }
        function switchGuideTab(tab = 'pbom') {
            const isPbom = (tab === 'pbom');
            document.getElementById('guide-pane-sop').style.display = isPbom ? 'none' : 'block';
            document.getElementById('guide-pane-pbom').style.display = isPbom ? 'block' : 'none';
            document.getElementById('guide-tab-sop').classList.toggle('active', !isPbom);
            document.getElementById('guide-tab-pbom').classList.toggle('active', isPbom);
        }
        function closeModuleGuide() {
            document.getElementById('modal-guide').style.display = 'none';
        }

        // =========================================================
        // 17. PROJECT BOM ASSEMBLY (MODE 1-KLIK & MODE BERTAHAP)
        // =========================================================
        let projectBomItems = [];
        let activeStagedWo = null;
        let activeStagedItems = [];
        let activeStagedIssueCount = 0;

        function openProjectBomModal(defaultTab = 'create') {
            document.getElementById('modalProjectBom').style.display = 'flex';
            const mainDept = document.getElementById('fld-dept').value;
            const pbomDept = document.getElementById('pbom-dept');
            if (mainDept && pbomDept) pbomDept.value = mainDept;
            const mainTgl = document.getElementById('fld-tgl').value;
            if (mainTgl) document.getElementById('pbom-tgl').value = mainTgl;
            document.getElementById('pbom-pic').value = document.getElementById('fld-pic').value || LOGGED_IN_PIC;

            // Default jenis project mengikuti dept aktif jika relevan
            const dLow = (mainDept || '').toLowerCase();
            if (dLow.includes('robot') || dLow.includes('automation')) {
                document.getElementById('pbom-target-klas').value = 'Robot';
            } else if (dLow.includes('mold')) {
                document.getElementById('pbom-target-klas').value = 'Mold';
            }

            genProjectBomNumber();
            switchProjectBomTab(defaultTab);
            loadProjectBomList(true);
        }

        function closeProjectBomModal() {
            document.getElementById('modalProjectBom').style.display = 'none';
        }

        function switchProjectBomTab(tab) {
            const isCreate = (tab === 'create');
            document.getElementById('pbom-pane-create').style.display = isCreate ? 'flex' : 'none';
            document.getElementById('pbom-pane-list').style.display = isCreate ? 'none' : 'flex';
            document.getElementById('pbom-tab-create').classList.toggle('active', isCreate);
            document.getElementById('pbom-tab-list').classList.toggle('active', !isCreate);
            if (!isCreate) loadProjectBomList();
        }

        function onProjectTargetKlasChange() {
            document.getElementById('pbom-target-kode').value = '';
            document.getElementById('pbom-target-nama').value = '';
            genProjectBomNumber();
        }

        function genProjectBomNumber() {
            const tk = document.getElementById('pbom-target-klas').value;
            fetch(`stock_transfer.php?action=project_next_no&cmp_id=${encodeURIComponent(CMP_ID)}&target_klas=${encodeURIComponent(tk)}`)
                .then(r => r.json())
                .then(res => {
                    if (res.status === 'OK' && res.wo_no) {
                        document.getElementById('pbom-wo-no').value = res.wo_no;
                    }
                })
                .catch(() => {});
        }

        function toggleQuickCreateBox(forceVal = null) {
            const box = document.getElementById('pbom-quick-create-box');
            const show = (forceVal !== null) ? forceVal : (box.style.display === 'none' || box.style.display === '');
            box.style.display = show ? 'flex' : 'none';
            if (show) document.getElementById('qc-kode').focus();
        }

        function submitQuickCreateItem() {
            const kode = document.getElementById('qc-kode').value.trim();
            const nama = document.getElementById('qc-nama').value.trim();
            const sat  = document.getElementById('qc-sat').value.trim() || 'SET';
            const klas = document.getElementById('pbom-target-klas').value;
            const dept = document.getElementById('pbom-dept').value;
            if (!kode || !nama) {
                alert('Kode Barang dan Nama Target wajib diisi.');
                return;
            }
            const fd = new FormData();
            fd.append('action', 'project_quick_create_item');
            fd.append('cmp_id', CMP_ID);
            fd.append('kode_barang', kode);
            fd.append('nama_barang', nama);
            fd.append('satuan', sat);
            fd.append('klas', klas);
            fd.append('dept', dept);
            fetch('stock_transfer.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    if (res.status === 'OK' && res.item) {
                        document.getElementById('pbom-target-kode').value = res.item.kode_barang;
                        document.getElementById('pbom-target-nama').value = res.item.nama_barang;
                        document.getElementById('pbom-target-sat').textContent = res.item.satuan || 'SET';
                        document.getElementById('qc-kode').value = '';
                        document.getElementById('qc-nama').value = '';
                        toggleQuickCreateBox(false);
                    } else {
                        alert('Gagal: ' + (res.message || 'Unknown error'));
                    }
                })
                .catch(err => alert('Error jaringan: ' + err));
        }

        function pickProjectTargetMaterial() {
            const tk = document.getElementById('pbom-target-klas').value;
            const pDept = document.getElementById('pbom-dept').value || 'ALL';
            openMaterialPicker({
                klasOverride: tk,
                klasLabel: 'Target Project: ' + tk,
                defaultDept: pDept,
                fetchStock: false,
                onPick: (found) => {
                    document.getElementById('pbom-target-kode').value = found.kode_barang;
                    document.getElementById('pbom-target-nama').value = found.nama_barang;
                    document.getElementById('pbom-target-sat').textContent = found.satuan || 'SET';
                    loadProjectBomTemplate(true);
                }
            });
        }

        function pickProjectBomComponent() {
            const tgl = document.getElementById('pbom-tgl').value;
            const pDept = document.getElementById('pbom-dept').value || 'ALL';
            openMaterialPicker({
                klasOverride: 'ALL',
                klasLabel: 'Semua Komponen BOM (Material / Sparepart / Supporting / Tools)',
                defaultDept: pDept,
                allowKlasFilter: true,
                allowMulti: true,
                fetchStock: true,
                tgl: tgl,
                onPick: (found, curStok) => {
                    const existing = projectBomItems.find(x => x.kode_barang === found.kode_barang);
                    if (existing) {
                        existing.qty = parseFloat(existing.qty || 0) + 1;
                    } else {
                        projectBomItems.push({
                            kode_barang: found.kode_barang,
                            nama_barang: found.nama_barang,
                            klas: found.klas || 'Raw Materials',
                            sat: found.satuan || 'PCE',
                            qty: 1,
                            stok: curStok,
                            harga: parseFloat(found.harga || 0)
                        });
                    }
                    renderProjectBomTable();
                }
            });
        }

        function loadProjectBomTemplate(silentEmpty = false) {
            const kd = document.getElementById('pbom-target-kode').value.trim();
            const tgl = document.getElementById('pbom-tgl').value;
            if (!kd) {
                if (!silentEmpty) alert('Pilih Target Barang terlebih dahulu untuk memuat Master BOM.');
                return;
            }
            fetch(`stock_transfer.php?action=project_load_bom_template&cmp_id=${encodeURIComponent(CMP_ID)}&kode_barang=${encodeURIComponent(kd)}&tgl=${encodeURIComponent(tgl)}`)
                .then(r => r.json())
                .then(res => {
                    if (res.status === 'OK' && res.items && res.items.length > 0) {
                        const tQty = parseFloat(document.getElementById('pbom-target-qty').value || 1) || 1;
                        projectBomItems = res.items.map(it => ({
                            kode_barang: it.kode_barang,
                            nama_barang: it.nama_barang,
                            klas: it.klas || 'Raw Materials',
                            sat: it.sat || 'PCE',
                            qty: parseFloat(it.qty || 1) * tQty,
                            stok: parseFloat(it.stok || 0),
                            harga: parseFloat(it.harga || 0)
                        }));
                        renderProjectBomTable();
                    } else if (!silentEmpty) {
                        alert(`Belum ada resep Master BOM (bc_ceisa_bom) untuk '${kd}'. Silakan klik + Tambah Komponen BOM.`);
                    }
                })
                .catch(() => {});
        }

        function renderProjectBomTable() {
            const tbody = document.getElementById('tbody-pbom-items');
            if (projectBomItems.length === 0) {
                tbody.innerHTML = '<tr><td colspan="10" style="text-align:center; padding:24px; color:var(--text-muted);">Belum ada komponen BOM. Klik <strong>+ Tambah Komponen BOM</strong> untuk memilih Material, Sparepart, Supporting Material, atau Tools.</td></tr>';
                recalcProjectBomTotal();
                return;
            }
            tbody.innerHTML = '';
            projectBomItems.forEach((it, idx) => {
                const qty = parseFloat(it.qty || 0);
                const hrg = parseFloat(it.harga || 0);
                const stok = parseFloat(it.stok || 0);
                const sub = qty * hrg;
                const isLow = qty > stok;
                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                    <td><strong style="color:var(--primary);">${escapeHtml(it.kode_barang)}</strong></td>
                    <td>${escapeHtml(it.nama_barang)}</td>
                    <td><span class="ant-tag" style="font-size:8.5px;">${escapeHtml(it.klas)}</span></td>
                    <td style="text-align:center;">${escapeHtml(it.sat)}</td>
                    <td style="text-align:right;">
                        <input type="number" step="any" min="0.0001" value="${qty}" style="text-align:right; font-weight:700;"
                               onchange="projectBomItems[${idx}].qty = parseFloat(this.value || 0); renderProjectBomTable();">
                    </td>
                    <td style="text-align:right;">
                        <span class="stock-badge ${isLow ? 'stock-low' : 'stock-ok'}">${stok.toFixed(2)} ${isLow ? '⚠️' : '✓'}</span>
                    </td>
                    <td style="text-align:right;">
                        <input type="number" step="any" min="0" value="${hrg}" style="text-align:right;"
                               onchange="projectBomItems[${idx}].harga = parseFloat(this.value || 0); renderProjectBomTable();">
                    </td>
                    <td style="text-align:right; font-weight:600;">${sub.toLocaleString('id-ID', {maximumFractionDigits: 2})}</td>
                    <td style="text-align:center;">
                        <button type="button" class="ant-btn ant-btn-danger" style="height:19px; padding:0 5px;" onclick="projectBomItems.splice(${idx}, 1); renderProjectBomTable();" title="Hapus komponen"><i class="fa-solid fa-trash"></i></button>
                    </td>
                `;
                tbody.appendChild(tr);
            });
            recalcProjectBomTotal();
        }

        function recalcProjectBomTotal() {
            let total = 0;
            projectBomItems.forEach(it => {
                total += (parseFloat(it.qty || 0) * parseFloat(it.harga || 0));
            });
            const tQty = parseFloat(document.getElementById('pbom-target-qty').value || 1) || 1;
            const unitHpp = total / tQty;
            document.getElementById('pbom-total-cost').textContent = 'Rp ' + total.toLocaleString('id-ID', {maximumFractionDigits: 2});
            document.getElementById('pbom-unit-cost').textContent = `(HPP/unit: Rp ${unitHpp.toLocaleString('id-ID', {maximumFractionDigits: 2})})`;
        }

        function submitProjectBom(execMode) {
            const targetKode = document.getElementById('pbom-target-kode').value.trim();
            const targetKlas = document.getElementById('pbom-target-klas').value;
            const targetQty  = parseFloat(document.getElementById('pbom-target-qty').value || 0);
            const woNo       = document.getElementById('pbom-wo-no').value.trim();

            if (!targetKode) {
                alert('Pilih Target Barang Jadi / Mold / Robot terlebih dahulu!');
                return;
            }
            if (targetQty <= 0) {
                alert('Qty Target harus lebih dari 0.');
                return;
            }
            if (projectBomItems.length === 0) {
                alert('Tambahkan minimal 1 komponen BOM terlebih dahulu.');
                return;
            }

            const msgConfirm = (execMode === 'one_click')
                ? `Jalankan MODE 1-KLIK untuk Project ${woNo}?\n\nSistem akan:\n1. Memotong stok ${projectBomItems.length} komponen BOM ke bc_issue_hdr (AB=B per KLAS).\n2. Menambah stok hasil ${targetKode} (${targetQty} unit) ke bc_issue_hdr (AB=A).`
                : `Simpan Project WO ${woNo} dalam MODE BERTAHAP (Status OPEN)?\nAnda nanti dapat mengambil material bertahap lalu klik Complete Assembly.`;
            if (!confirm(msgConfirm)) return;

            const fd = new FormData();
            fd.append('action', 'project_save');
            fd.append('cmp_id', CMP_ID);
            fd.append('exec_mode', execMode);
            fd.append('wo_no', woNo);
            fd.append('tgl', document.getElementById('pbom-tgl').value);
            fd.append('dept', document.getElementById('pbom-dept').value);
            fd.append('pic', document.getElementById('pbom-pic').value);
            fd.append('target_kode', targetKode);
            fd.append('target_klas', targetKlas);
            fd.append('target_qty', targetQty);
            fd.append('note', document.getElementById('pbom-note').value);
            fd.append('save_bom_master', document.getElementById('pbom-save-master').checked ? '1' : '0');
            fd.append('bypass_stock', document.getElementById('pbom-bypass-stok').checked ? '1' : '0');
            fd.append('items', JSON.stringify(projectBomItems));

            fetch('stock_transfer.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    if (res.status === 'OK') {
                        alert(res.message);
                        projectBomItems = [];
                        document.getElementById('pbom-target-kode').value = '';
                        document.getElementById('pbom-target-nama').value = '';
                        document.getElementById('pbom-note').value = '';
                        renderProjectBomTable();
                        genProjectBomNumber();
                        loadProjectBomList();
                        if (execMode === 'staged') {
                            switchProjectBomTab('list');
                            setTimeout(() => openStagedProjectDetail(res.wo_no), 150);
                        }
                        if (typeof loadBrowseData === 'function') loadBrowseData();
                    } else {
                        alert('Gagal: ' + (res.message || 'Unknown error'));
                    }
                })
                .catch(err => alert('Error jaringan: ' + err));
        }

        function loadProjectBomList(badgeOnly = false) {
            const q = document.getElementById('pbom-list-search').value.trim();
            const st = document.getElementById('pbom-list-status').value;
            fetch(`stock_transfer.php?action=project_list&cmp_id=${encodeURIComponent(CMP_ID)}&status=${encodeURIComponent(st)}&q=${encodeURIComponent(q)}`)
                .then(r => r.json())
                .then(res => {
                    if (res.status !== 'OK') return;
                    const list = res.projects || [];
                    const openCount = list.filter(p => (p.status || 'O').toUpperCase() === 'O').length;
                    const badge = document.getElementById('pbom-open-badge');
                    if (badge) {
                        badge.style.display = openCount > 0 ? 'inline-block' : 'none';
                        badge.textContent = `${openCount} Open`;
                    }
                    if (badgeOnly) return;

                    const tbody = document.getElementById('tbody-pbom-list');
                    if (list.length === 0) {
                        tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:22px; color:var(--text-muted);">Belum ada data Project BOM.</td></tr>';
                        return;
                    }
                    tbody.innerHTML = '';
                    list.forEach(p => {
                        const isDone = (p.status || '').toUpperCase() === 'C';
                        const planQ = parseFloat(p.total_plan_qty || 0);
                        const takenQ = parseFloat(p.total_taken_qty || 0);
                        const pct = planQ > 0 ? Math.min(100, Math.round((takenQ / planQ) * 100)) : 0;
                        const docsCnt = parseInt(p.issue_docs_count || 0, 10);
                        const canDelete = (docsCnt === 0);
                        const tr = document.createElement('tr');
                        tr.setAttribute('data-wo', p.wo_no);
                        if (activeStagedWo && activeStagedWo.wo_no === p.wo_no) tr.classList.add('selected');
                        tr.style.cursor = 'pointer';
                        tr.onclick = () => openStagedProjectDetail(p.wo_no);
                        tr.innerHTML = `
                            <td><strong style="color:var(--primary); font-family:monospace;">${escapeHtml(p.wo_no)}</strong></td>
                            <td>${escapeHtml(p.wo_dt || '')}</td>
                            <td>${escapeHtml(p.dept || '')}</td>
                            <td>
                                <strong>${escapeHtml(p.target_kode || '-')}</strong>
                                <div style="font-size:8px; color:var(--text-muted);">${escapeHtml(p.target_modul || '')} (${parseFloat(p.target_qty || 1)})</div>
                            </td>
                            <td>
                                <div>${escapeHtml(p.target_nama || '')}</div>
                                <div style="font-size:8px; color:var(--text-muted);">${escapeHtml(p.note || '')}</div>
                            </td>
                            <td>
                                <div style="font-size:8.5px; font-weight:600;">${takenQ.toFixed(1)} / ${planQ.toFixed(1)} (${pct}%)</div>
                                <div class="pbom-progress-wrap"><div class="pbom-progress-bar" style="width:${pct}%;"></div></div>
                            </td>
                            <td style="text-align:right; font-weight:600;">Rp ${parseFloat(p.consumed_cost || 0).toLocaleString('id-ID', {maximumFractionDigits: 0})}</td>
                            <td style="text-align:center;">
                                ${isDone
                                    ? `<span class="pbom-badge-done">COMPLETED</span><div style="font-size:8px; color:#389e0d;">${escapeHtml(p.completed_no_bukti || '')}</div>`
                                    : '<span class="pbom-badge-open">OPEN</span>'}
                                ${canDelete ? `<div style="font-size:7.5px; color:#cf1322;">(0 Dok Issue)</div>` : ''}
                            </td>
                            <td style="text-align:center; white-space:nowrap;">
                                <button type="button" class="ant-btn ${isDone ? '' : 'ant-btn-primary'}" onclick="event.stopPropagation(); openStagedProjectDetail('${escapeHtml(p.wo_no)}')">
                                    <i class="fa-solid ${isDone ? 'fa-eye' : 'fa-boxes-packing'}"></i> ${isDone ? 'Lihat Detail' : 'Ambil / Selesaikan'}
                                </button>
                                <button type="button" class="ant-btn" onclick="event.stopPropagation(); openWoReportFor('${escapeHtml(p.wo_no)}')" title="Buka Report Pemakaian WO Ini">
                                    <i class="fa-solid fa-chart-column" style="color:#722ed1;"></i>
                                </button>
                                <button type="button" class="ant-btn ${canDelete ? 'ant-btn-danger' : ''}" style="${canDelete ? '' : 'opacity:0.4; cursor:not-allowed;'}" onclick="event.stopPropagation(); deleteProjectBom('${escapeHtml(p.wo_no)}', ${docsCnt})" title="${canDelete ? 'Hapus Project WO (semua transaksi Issue kosong)' : 'Terkunci: Hapus semua dokumen Issue WO ini terlebih dahulu di Browse'}">
                                    <i class="fa-solid fa-trash"></i>
                                </button>
                            </td>
                        `;
                        tbody.appendChild(tr);
                    });
                })
                .catch(() => {});
        }

        function openStagedProjectDetail(woNo) {
            // Highlight selected row immediately
            document.querySelectorAll('#tbody-pbom-list tr').forEach(r => {
                r.classList.toggle('selected', r.getAttribute('data-wo') === woNo);
            });

            const ws = document.getElementById('pbom-staged-workspace');
            ws.style.display = 'flex';
            document.getElementById('pbom-ws-title').textContent = `Memuat detail ${woNo}...`;
            document.getElementById('pbom-ws-sub').textContent = '';
            const tbody = document.getElementById('tbody-pbom-ws-items');
            tbody.innerHTML = '<tr><td colspan="10" style="text-align:center; padding:16px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memuat rincian BOM &amp; riwayat transaksi...</td></tr>';

            const tgl = document.getElementById('pbom-tgl').value || document.getElementById('fld-tgl').value;
            fetch(`stock_transfer.php?action=project_detail&cmp_id=${encodeURIComponent(CMP_ID)}&wo_no=${encodeURIComponent(woNo)}&tgl=${encodeURIComponent(tgl)}&_t=${Date.now()}`)
                .then(r => r.json())
                .then(res => {
                    if (res.status !== 'OK' || !res.header) {
                        alert(res.message || 'Gagal memuat detail project.');
                        return;
                    }
                    activeStagedWo = res.header;
                    activeStagedItems = res.items || [];
                    const docs = res.issue_docs || [];
                    activeStagedIssueCount = docs.length;
                    const isDone = (res.header.status || '').toUpperCase() === 'C';

                    ws.style.display = 'flex';
                    document.getElementById('pbom-ws-title').textContent =
                        `${res.header.wo_no} → ${res.header.target_kode || '-'} (${res.header.target_nama || '-'})`;
                    document.getElementById('pbom-ws-sub').textContent =
                        `Target: ${parseFloat(res.header.target_qty || 1)} ${res.header.target_sat || 'SET'} [${res.header.target_modul || '-'}] | Total HPP Terpakai: Rp ${parseFloat(res.consumed_cost || 0).toLocaleString('id-ID')}`;

                    document.getElementById('pbom-btn-partial').style.display = isDone ? 'none' : 'inline-flex';
                    document.getElementById('pbom-btn-complete').style.display = isDone ? 'none' : 'inline-flex';
                    const delBtn = document.getElementById('pbom-btn-delete-wo');
                    if (delBtn) delBtn.style.display = (docs.length === 0) ? 'inline-flex' : 'none';

                    tbody.innerHTML = '';
                    if (activeStagedItems.length === 0) {
                        tbody.innerHTML = '<tr><td colspan="10" style="text-align:center; padding:16px; color:var(--text-muted);">Tidak ada detail komponen BOM untuk WO ini.</td></tr>';
                    }
                    activeStagedItems.forEach((it, idx) => {
                        const qtyPlan  = parseFloat(it.qty || 0);
                        const qtyTaken = parseFloat(it.qty_taken || 0);
                        const qtySisa  = parseFloat(it.qty_sisa || 0);
                        const stok     = parseFloat(it.stok || 0);
                        const defNow   = isDone ? 0 : qtySisa;
                        it.qty_now     = defNow;
                        const tr = document.createElement('tr');
                        tr.innerHTML = `
                            <td style="text-align:center;">${idx + 1}</td>
                            <td><strong>${escapeHtml(it.kode_barang)}</strong></td>
                            <td>${escapeHtml(it.nama_barang)}</td>
                            <td><span class="ant-tag" style="font-size:8.5px;">${escapeHtml(it.klas)}</span></td>
                            <td style="text-align:center;">${escapeHtml(it.sat)}</td>
                            <td style="text-align:right;">${qtyPlan.toFixed(2)}</td>
                            <td style="text-align:right; color:#1890ff; font-weight:600;">${qtyTaken.toFixed(2)}</td>
                            <td style="text-align:right; font-weight:700; color:${qtySisa > 0 ? '#fa8c16' : '#52c41a'};">${qtySisa.toFixed(2)}</td>
                            <td style="text-align:right;"><span class="stock-badge ${stok >= defNow ? 'stock-ok' : 'stock-low'}">${stok.toFixed(2)}</span></td>
                            <td style="text-align:right;">
                                ${isDone
                                    ? '<span style="color:var(--text-muted);">-</span>'
                                    : `<input type="number" step="any" min="0" value="${defNow}" style="text-align:right; font-weight:700;"
                                              onchange="activeStagedItems[${idx}].qty_now = parseFloat(this.value || 0);">`
                                }
                            </td>
                        `;
                        tbody.appendChild(tr);
                    });

                    const docsDiv = document.getElementById('pbom-ws-docs');
                    if (docs.length === 0) {
                        docsDiv.innerHTML = '<span><i class="fa-solid fa-file-lines"></i> Belum ada / seluruh dokumen Issue di <code>bc_issue_hdr</code> sudah dihapus. WO ini dapat dihapus dengan tombol <strong>Hapus WO</strong>.</span>';
                    } else {
                        docsDiv.innerHTML = '<span><i class="fa-solid fa-file-lines"></i> Dokumen <code>bc_issue_hdr</code> terkait:</span> ' +
                            docs.map(d => `<span class="ant-tag ${d.AB === 'A' ? 'tag-in' : 'tag-out'}" style="font-size:8.5px;">${escapeHtml(d.no_bukti)} (${d.AB === 'A' ? 'MASUK' : 'KELUAR'} · ${escapeHtml(d.klas)} · Qty ${parseFloat(d.total_qty || 0).toFixed(2)})</span>`).join(' ');
                    }

                    try { ws.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); } catch (e) {}
                })
                .catch(err => alert('Error: ' + err));
        }

        function deleteProjectBom(woNo, issueDocsCount = 0) {
            if (!woNo) return;
            if (parseInt(issueDocsCount || 0, 10) > 0) {
                alert(`Project WO ${woNo} masih memiliki ${issueDocsCount} dokumen aktif di tabel Issue (bc_issue_hdr).\n\nHapus terlebih dahulu transaksi Issue tersebut di tab Browse & TRACE sebelum menghapus WO.`);
                return;
            }
            if (!confirm(`Hapus permanen Project WO '${woNo}' dari daftar Project?\n(Seluruh dokumen Issue untuk WO ini sudah kosong)`)) return;

            const fd = new FormData();
            fd.append('action', 'project_delete');
            fd.append('cmp_id', CMP_ID);
            fd.append('wo_no', woNo);

            fetch('stock_transfer.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    if (res.status === 'OK') {
                        alert(res.message);
                        if (activeStagedWo && activeStagedWo.wo_no === woNo) {
                            activeStagedWo = null;
                            document.getElementById('pbom-staged-workspace').style.display = 'none';
                        }
                        loadProjectBomList();
                    } else {
                        alert('Gagal: ' + (res.message || 'Unknown error'));
                    }
                })
                .catch(err => alert('Error jaringan: ' + err));
        }

        function submitPartialConsume() {
            if (!activeStagedWo) return;
            const picked = activeStagedItems.filter(it => parseFloat(it.qty_now || 0) > 0).map(it => ({
                dtl_id: it.id,
                kode_barang: it.kode_barang,
                nama_barang: it.nama_barang,
                sat: it.sat,
                klas: it.klas,
                harga: it.harga,
                qty_now: parseFloat(it.qty_now || 0)
            }));
            if (picked.length === 0) {
                alert('Isi Qty Ambil Skrg > 0 pada minimal 1 komponen.');
                return;
            }
            const fd = new FormData();
            fd.append('action', 'project_consume_partial');
            fd.append('cmp_id', CMP_ID);
            fd.append('wo_no', activeStagedWo.wo_no);
            fd.append('tgl', document.getElementById('pbom-tgl').value || document.getElementById('fld-tgl').value);
            fd.append('dept', activeStagedWo.dept || document.getElementById('pbom-dept').value);
            fd.append('pic', document.getElementById('pbom-pic').value || LOGGED_IN_PIC);
            fd.append('bypass_stock', document.getElementById('pbom-ws-bypass').checked ? '1' : '0');
            fd.append('items', JSON.stringify(picked));

            fetch('stock_transfer.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    if (res.status === 'OK') {
                        alert(res.message);
                        openStagedProjectDetail(activeStagedWo.wo_no);
                        loadProjectBomList();
                        if (typeof loadBrowseData === 'function') loadBrowseData();
                    } else {
                        alert('Gagal: ' + (res.message || 'Unknown error'));
                    }
                })
                .catch(err => alert('Error jaringan: ' + err));
        }

        function submitCompleteAssembly() {
            if (!activeStagedWo) return;
            const sisaCount = activeStagedItems.filter(it => parseFloat(it.qty_sisa || 0) > 0).length;
            let consumeRem = false;
            if (sisaCount > 0) {
                consumeRem = confirm(`Masih ada ${sisaCount} komponen yang memiliki sisa qty BOM.\n\nKlik OK untuk SEKALIAN memotong sisa BOM yang belum diambil sebelum menyelesaikan Assembly.\nKlik Cancel untuk menyelesaikan Assembly hanya dari material yang sudah diambil.`);
            } else if (!confirm(`Selesaikan Assembly untuk ${activeStagedWo.wo_no}?\n\nStok ${activeStagedWo.target_kode} (${activeStagedWo.target_modul}) akan otomatis bertambah ke bc_issue_hdr (AB=A).`)) {
                return;
            }

            const fd = new FormData();
            fd.append('action', 'project_complete');
            fd.append('cmp_id', CMP_ID);
            fd.append('wo_no', activeStagedWo.wo_no);
            fd.append('tgl', document.getElementById('pbom-tgl').value || document.getElementById('fld-tgl').value);
            fd.append('dept', activeStagedWo.dept || document.getElementById('pbom-dept').value);
            fd.append('pic', document.getElementById('pbom-pic').value || LOGGED_IN_PIC);
            fd.append('consume_remaining', consumeRem ? '1' : '0');
            fd.append('bypass_stock', document.getElementById('pbom-ws-bypass').checked ? '1' : '0');

            fetch('stock_transfer.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    if (res.status === 'OK') {
                        alert(res.message);
                        openStagedProjectDetail(activeStagedWo.wo_no);
                        loadProjectBomList();
                        if (typeof loadBrowseData === 'function') loadBrowseData();
                    } else {
                        alert('Gagal: ' + (res.message || 'Unknown error'));
                    }
                })
                .catch(err => alert('Error jaringan: ' + err));
        }

        // =========================================================
        // 18. REPORT PEMAKAIAN PROJECT WO (#pane-wo-report)
        // =========================================================
        let activeWoReportView = 'summary';

        function openWoReportFor(woNo = '') {
            closeProjectBomModal();
            switchTab('wo_report');
            const sel = document.getElementById('worpt-wo-no');
            if (sel) {
                if (woNo && !Array.from(sel.options).some(o => o.value === woNo)) {
                    const opt = document.createElement('option');
                    opt.value = woNo;
                    opt.textContent = woNo;
                    sel.appendChild(opt);
                }
                sel.value = woNo || '';
            }
            if (woNo) {
                document.getElementById('worpt-dt1').value = '';
                document.getElementById('worpt-dt2').value = '';
            }
            loadWoUsageReport();
        }

        function switchWoReportView(view) {
            activeWoReportView = (view === 'log') ? 'log' : 'summary';
            const isSum = (activeWoReportView === 'summary');
            document.getElementById('worpt-view-summary').style.display = isSum ? 'block' : 'none';
            document.getElementById('worpt-view-log').style.display = isSum ? 'none' : 'block';

            const bSum = document.getElementById('worpt-btn-view-summary');
            const bLog = document.getElementById('worpt-btn-view-log');
            bSum.style.borderColor = isSum ? 'var(--primary)' : '';
            bSum.style.color       = isSum ? 'var(--primary)' : '';
            bSum.style.fontWeight  = isSum ? '700' : '';
            bLog.style.borderColor = !isSum ? 'var(--primary)' : '';
            bLog.style.color       = !isSum ? 'var(--primary)' : '';
            bLog.style.fontWeight  = !isSum ? '700' : '';
        }

        function loadWoUsageReport() {
            const dt1    = document.getElementById('worpt-dt1').value;
            const dt2    = document.getElementById('worpt-dt2').value;
            const woNo   = document.getElementById('worpt-wo-no').value;
            const dept   = document.getElementById('worpt-dept').value;
            const status = document.getElementById('worpt-status').value;
            const q      = document.getElementById('worpt-q').value.trim();

            const tbodySum = document.getElementById('tbody-worpt-summary');
            const tbodyLog = document.getElementById('tbody-worpt-log');
            tbodySum.innerHTML = '<tr><td colspan="16" style="text-align:center; padding:20px;"><i class="fa-solid fa-spinner fa-spin"></i> Memuat laporan pemakaian WO...</td></tr>';
            tbodyLog.innerHTML = '<tr><td colspan="14" style="text-align:center; padding:20px;"><i class="fa-solid fa-spinner fa-spin"></i> Memuat log dokumen Issue...</td></tr>';

            const url = `stock_transfer.php?action=project_usage_report&cmp_id=${encodeURIComponent(CMP_ID)}&dt1=${encodeURIComponent(dt1)}&dt2=${encodeURIComponent(dt2)}&wo_no=${encodeURIComponent(woNo)}&dept=${encodeURIComponent(dept)}&status=${encodeURIComponent(status)}&q=${encodeURIComponent(q)}&_t=${Date.now()}`;
            fetch(url)
                .then(r => r.json())
                .then(res => {
                    if (res.status !== 'OK') return;

                    // Populate WO dropdown options without losing current choice
                    const woSel = document.getElementById('worpt-wo-no');
                    if (woSel && Array.isArray(res.wo_options)) {
                        const prev = woSel.value;
                        woSel.innerHTML = '<option value="">-- Semua Project WO --</option>';
                        res.wo_options.forEach(w => {
                            const o = document.createElement('option');
                            o.value = w.wo_no;
                            o.textContent = `${w.wo_no} (${w.target_kode || '-'} · ${w.status === 'C' ? 'Done' : 'Open'})`;
                            woSel.appendChild(o);
                        });
                        if (prev) woSel.value = prev;
                    }

                    const sum = res.summary || {};
                    document.getElementById('worpt-kpi-wo').textContent   = sum.total_wo || 0;
                    document.getElementById('worpt-kpi-open').textContent = sum.open_wo || 0;
                    document.getElementById('worpt-kpi-done').textContent = sum.completed_wo || 0;
                    document.getElementById('worpt-kpi-bom').textContent  = parseFloat(sum.total_bom_qty || 0).toLocaleString('id-ID', {maximumFractionDigits: 2});
                    document.getElementById('worpt-kpi-out').textContent  = parseFloat(sum.total_out_qty || 0).toLocaleString('id-ID', {maximumFractionDigits: 2});
                    document.getElementById('worpt-kpi-cost').textContent = 'Rp ' + parseFloat(sum.total_out_cost || 0).toLocaleString('id-ID', {maximumFractionDigits: 0});
                    document.getElementById('worpt-kpi-rec').textContent  = parseFloat(sum.total_rec_qty || 0).toLocaleString('id-ID', {maximumFractionDigits: 2});

                    const rows = res.rows || [];
                    document.getElementById('lbl-worpt-count').textContent = `${rows.length} Baris Pemakaian BOM | ${(res.issue_details || []).length} Log Issue`;

                    if (rows.length === 0) {
                        tbodySum.innerHTML = '<tr><td colspan="16" style="text-align:center; padding:25px; color:var(--text-muted);">Tidak ada data Project WO untuk filter ini.</td></tr>';
                    } else {
                        tbodySum.innerHTML = '';
                        rows.forEach((r, i) => {
                            const tr = document.createElement('tr');
                            const isDone = (r.status || '').toUpperCase() === 'C';
                            const bppbTxt = (r.bppb_docs || []).length > 0
                                ? r.bppb_docs.map(d => `<span class="ant-tag tag-out" style="font-size:8px;">${escapeHtml(d)}</span>`).join(' ')
                                : '<span style="color:var(--text-muted); font-size:8.5px;">Belum ambil</span>';
                            const recTxt = (r.receipt_docs || []).length > 0
                                ? r.receipt_docs.join(', ')
                                : '-';
                            tr.innerHTML = `
                                <td style="text-align:center; color:var(--text-muted);">${i + 1}</td>
                                <td><strong style="color:var(--primary); font-family:monospace;">${escapeHtml(r.wo_no)}</strong></td>
                                <td>${escapeHtml(r.wo_dt || '')}</td>
                                <td>${escapeHtml(r.dept || '')}</td>
                                <td><strong>${escapeHtml(r.target_kode || '-')}</strong> <span style="font-size:8px; color:var(--text-muted);">(${escapeHtml(r.target_modul || '')})</span></td>
                                <td><strong>${escapeHtml(r.kode_barang)}</strong></td>
                                <td>${escapeHtml(r.nama_barang)}</td>
                                <td><span class="ant-tag" style="font-size:8px;">${escapeHtml(r.klas)}</span></td>
                                <td style="text-align:center;">${escapeHtml(r.sat)}</td>
                                <td style="text-align:right;">${parseFloat(r.qty_bom || 0).toFixed(2)}</td>
                                <td style="text-align:right; font-weight:700; color:#d46b08;">${parseFloat(r.qty_actual || 0).toFixed(2)}</td>
                                <td style="text-align:right; color:${r.qty_sisa > 0 ? '#fa8c16' : '#52c41a'};">${parseFloat(r.qty_sisa || 0).toFixed(2)}</td>
                                <td style="text-align:right;">${parseFloat(r.harga || 0).toLocaleString('id-ID', {maximumFractionDigits: 2})}</td>
                                <td style="text-align:right; font-weight:700;">${parseFloat(r.total_cost || 0).toLocaleString('id-ID', {maximumFractionDigits: 2})}</td>
                                <td>${bppbTxt}</td>
                                <td>${isDone ? `<span class="pbom-badge-done">DONE</span> <span style="font-size:8px;">${escapeHtml(recTxt)}</span>` : '<span class="pbom-badge-open">OPEN</span>'}</td>
                            `;
                            tbodySum.appendChild(tr);
                        });
                    }

                    const logs = res.issue_details || [];
                    if (logs.length === 0) {
                        tbodyLog.innerHTML = '<tr><td colspan="14" style="text-align:center; padding:25px; color:var(--text-muted);">Belum ada log transaksi Issue (bc_issue_hdr) untuk Project WO ini.</td></tr>';
                    } else {
                        tbodyLog.innerHTML = '';
                        logs.forEach((l, i) => {
                            const isIn = (l.AB === 'A');
                            const tr = document.createElement('tr');
                            tr.innerHTML = `
                                <td style="text-align:center; color:var(--text-muted);">${i + 1}</td>
                                <td><strong style="color:var(--primary); font-family:monospace;">${escapeHtml(l.wo_no)}</strong></td>
                                <td><strong>${escapeHtml(l.no_bukti)}</strong></td>
                                <td>${escapeHtml(l.tgl)}</td>
                                <td style="text-align:center;"><span class="ant-tag ${isIn ? 'tag-in' : 'tag-out'}" style="font-size:8px;">${isIn ? 'MASUK (A)' : 'KELUAR (B)'}</span></td>
                                <td>${escapeHtml(l.klas)}</td>
                                <td>${escapeHtml(l.dept)}</td>
                                <td><strong>${escapeHtml(l.kode_barang)}</strong></td>
                                <td>${escapeHtml(l.nama_barang)}</td>
                                <td style="text-align:center;">${escapeHtml(l.sat)}</td>
                                <td style="text-align:right; font-weight:700;">${parseFloat(l.qty || 0).toFixed(2)}</td>
                                <td style="text-align:right;">${parseFloat(l.harga || 0).toLocaleString('id-ID', {maximumFractionDigits: 2})}</td>
                                <td style="text-align:right; font-weight:700;">${parseFloat(l.subtotal || 0).toLocaleString('id-ID', {maximumFractionDigits: 2})}</td>
                                <td>${escapeHtml(l.pic || '-')}</td>
                            `;
                            tbodyLog.appendChild(tr);
                        });
                    }
                })
                .catch(() => {});
        }

        function exportWoUsageExcel() {
            const tblId = (activeWoReportView === 'log') ? 'tbl-worpt-log' : 'tbl-worpt-summary';
            const sheetName = (activeWoReportView === 'log') ? 'Log_Issue_WO' : 'Rekap_Pemakaian_WO';
            const tbl = document.getElementById(tblId);
            if (!tbl) return;
            const wb = XLSX.utils.table_to_book(tbl, { sheet: sheetName });
            XLSX.writeFile(wb, `${sheetName}_${CMP_ID}_${new Date().toISOString().slice(0,10)}.xlsx`);
        }

        // Helper: Escape HTML
        function escapeHtml(text) {
            if (!text) return '';
            return String(text).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#039;");
        }
    </script>
</body>
</html>
