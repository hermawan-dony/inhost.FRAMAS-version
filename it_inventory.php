<?php
/**
 * CEISA 4.0 - IT Inventory Web Application
 * Style: Ant Design 5.0 / Metronic Clean Dashboard
 * Sesuai sumber PowerBuilder:
 *   - w_rpt_1a.srw & d_rpt_1a.srd (1A - Pemasukan Barang)
 *   - w_rpt_1b.srw & d_rpt_1b.srd (1B - Pengeluaran Barang)
 *   - w_rpt_1c.srw & d_rpt_1c.srd (1C - Posisi Barang Dalam Proses / WIP)
 *   - w_rpt_1d.srw & d_rpt_1d_2025.srd (1D - Pertanggungjawaban Mutasi Barang)
 *   - w_bc_ceisa_unposting_rpt.srw (Log Perubahan Data & Revisi)
 */

if (!headers_sent() && extension_loaded('zlib') && ini_get('zlib.output_compression') != '1' && isset($_SERVER['HTTP_ACCEPT_ENCODING']) && stripos($_SERVER['HTTP_ACCEPT_ENCODING'], 'gzip') !== false) {
    @ob_start('ob_gzhandler');
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/koneksi.php';

// Authentication & Session Guard
$user_id   = $_SESSION['user_id'] ?? 'user';
$user_name = $_SESSION['user_name'] ?? 'User Operator';
$user_role = $_SESSION['user_role'] ?? 'operator';
$cmp_id    = $_GET['cmp_id'] ?? ($_SESSION['company_cmp_id'] ?? ($_SESSION['cmp_id'] ?? 'ALL'));
$cmp_name  = $_SESSION['company_name'] ?? '';
$is_admin  = isset($_SESSION['is_admin']) && $_SESSION['is_admin'] == 1 ? 1 : 0;
if (isset($_GET['is_admin'])) {
    $is_admin = (int)$_GET['is_admin'];
}
// Pengecekan Admin Menyeluruh (PowerBuilder 1D Admin Mode)
$is_admin = (!empty($is_admin) 
    || !empty($_SESSION['is_admin']) 
    || !empty($_SESSION['is_super_admin']) 
    || in_array(strtolower($_SESSION['user_role'] ?? ''), ['admin', 'superadmin']) 
    || in_array(strtolower($_SESSION['user'] ?? ''), ['dp', 'admin']) 
    || in_array(strtolower($_SESSION['user_id'] ?? ''), ['dp', 'admin'])
    || (isset($_GET['is_admin']) && $_GET['is_admin'] === '1')) ? 1 : 0;

if (!empty($cmp_id) && $cmp_id !== 'ALL') {
    ceisa_switch_company_db($cmp_id);
}

$escCmp = (!empty($cmp_id) && $cmp_id !== 'ALL' && isset($koneksi) && $koneksi) ? $koneksi->real_escape_string($cmp_id) : '';
$cmpFilter = (!empty($escCmp)) ? " AND (cmp_id = '$escCmp' OR cmp_id = '')" : "";
$cmpHdrFilter = (!empty($escCmp)) ? " AND (h.cmp_id = '$escCmp' OR h.cmp_id = '')" : "";

$is_inv = 1;
$targetCompanyRoles = 'tpb';
$targetCompanyAllowedDocs = null;
if (!empty($cmp_id) && $cmp_id !== 'ALL' && isset($koneksi) && $koneksi) {
    $qInv = $koneksi->query("SELECT IFNULL(IS_INV, 1) as is_inv, cmp_name, IFNULL(company_roles, 'tpb') as company_roles, allowed_docs FROM bc_ceisa_company WHERE cmp_id = '" . $koneksi->real_escape_string($cmp_id) . "' LIMIT 1");
    if ($qInv && $row = $qInv->fetch_assoc()) {
        $is_inv = (int)$row['is_inv'];
        if (empty($cmp_name) && !empty($row['cmp_name'])) {
            $cmp_name = $row['cmp_name'];
        }
        $targetCompanyRoles = $row['company_roles'];
        $targetCompanyAllowedDocs = $row['allowed_docs'];
    }
} else {
    if (!empty($_SESSION['company_roles'])) {
        $targetCompanyRoles = $_SESSION['company_roles'];
    }
    if (isset($_SESSION['allowed_docs_raw'])) {
        $targetCompanyAllowedDocs = $_SESSION['allowed_docs_raw'];
    }
}
if (empty($cmp_name)) {
    $cmp_name = 'PT. FRAMAS INDONESIA';
}

$companyAllowedDocs = is_array(ceisa_resolve_allowed_docs($targetCompanyRoles, $targetCompanyAllowedDocs)) ? ceisa_resolve_allowed_docs($targetCompanyRoles, $targetCompanyAllowedDocs) : [];
$effectiveAllowedDocs = is_array(ceisa_get_effective_allowed_docs($companyAllowedDocs)) ? ceisa_get_effective_allowed_docs($companyAllowedDocs) : [];

if (!function_exists('isItDocPermitted')) {
    function isItDocPermitted($d) {
        global $is_admin, $cmp_id, $companyAllowedDocs, $effectiveAllowedDocs;
        if (!empty($is_admin) && (empty($cmp_id) || $cmp_id === 'ALL')) {
            return true;
        }
        if (!empty($is_admin)) {
            $allowed = (array)$companyAllowedDocs;
            if ($d === '27' && in_array('27IN', $allowed)) return true;
            if ($d === '27IN' && in_array('27', $allowed)) return true;
            return !empty($companyAllowedDocs) ? in_array((string)$d, $companyAllowedDocs) : true;
        }
        $targetAllowed = (array)$effectiveAllowedDocs;
        if (in_array('*', $targetAllowed)) return true;
        if ($d === '27' && in_array('27IN', $targetAllowed)) return true;
        if ($d === '27IN' && in_array('27', $targetAllowed)) return true;
        return !empty($effectiveAllowedDocs) ? in_array((string)$d, $effectiveAllowedDocs) : false;
    }
}

$allowedInbound = array_values(array_filter(['27', '20', '23', '40', '16', '262', '28', '611', '612', '613'], 'isItDocPermitted'));
$allowedOutbound = array_values(array_filter(['27', '30', '25', '41', '261', '33', '331', '631'], 'isItDocPermitted'));

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// AJAX Endpoint: Detail Arsip Revisi (bc_1ab2_revisi)
if (isset($_GET['action']) && $_GET['action'] === 'get_revisi') {
    $nomor_aju = $_GET['aju'] ?? '';
    $cek_id    = (int)($_GET['cek'] ?? 0);
    $stmt = $koneksi->prepare("SELECT * FROM bc_1ab2_revisi WHERE (nomor_aju = ? OR CEK = ?)$cmpFilter");
    if ($stmt) {
        $stmt->bind_param("si", $nomor_aju, $cek_id);
        $stmt->execute();
        $res = $stmt->get_result();
        echo '<table class="ant-table" style="width:100%; border:1px solid var(--border-table);">';
        echo '<thead><tr><th>No</th><th>BC</th><th>No Daftar</th><th>Kode Barang</th><th>Uraian</th><th style="text-align:right;">Qty Aktual</th><th>Unit</th><th style="text-align:right;">Nilai</th><th>Keterangan</th></tr></thead><tbody>';
        $no = 1;
        if ($res->num_rows === 0) {
            echo '<tr><td colspan="9" style="text-align:center; padding:16px; color:var(--text-muted);">Tidak ada rincian data arsip untuk request ini.</td></tr>';
        } else {
            while ($rv = $res->fetch_assoc()) {
                echo '<tr>';
                echo '<td style="text-align:center;">' . $no++ . '</td>';
                echo '<td><span class="ant-badge ant-badge-blue">' . htmlspecialchars($rv['BC'] ?? '-') . '</span></td>';
                echo '<td>' . htmlspecialchars($rv['NOMOR_DAFTAR'] ?? '-') . '</td>';
                echo '<td style="font-family:monospace; font-weight:600;">' . htmlspecialchars($rv['KODE_BARANG'] ?? '-') . '</td>';
                echo '<td>' . htmlspecialchars($rv['URAIAN'] ?? '-') . '</td>';
                echo '<td style="text-align:right; font-weight:600;">' . number_format((float)($rv['QTY_AKTUAL'] ?? 0), 2) . '</td>';
                echo '<td>' . htmlspecialchars($rv['UNIT'] ?? '-') . '</td>';
                echo '<td style="text-align:right; font-weight:600; color:#52c41a;">' . number_format((float)($rv['NILAI'] ?? 0), 2) . '</td>';
                echo '<td>' . htmlspecialchars($rv['MEMO'] ?? '-') . '</td>';
                echo '</tr>';
            }
        }
        echo '</tbody></table>';
        $stmt->close();
    }
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'get_mutasi_detail') {
    header('Content-Type: application/json; charset=utf-8');
    $kode  = trim($_GET["kode"] ?? '');
    $awal  = trim($_GET["awal"] ?? date('Y-m-01'));
    $akhir = trim($_GET["akhir"] ?? date('Y-m-d'));
    $ab    = strtoupper(trim($_GET["ab"] ?? 'A'));
    $klas  = trim($_GET["klas"] ?? '');

    $escKode  = $koneksi->real_escape_string($kode);
    $escAwal  = $koneksi->real_escape_string($awal);
    $escAkhir = $koneksi->real_escape_string($akhir);
    $escAb    = $koneksi->real_escape_string($ab);

    $cmpDetailFilter = (!empty($escCmp)) ? " AND (a.cmp_id = '$escCmp' OR a.cmp_id = '')" : "";
    $cmpIssueFilter  = (!empty($escCmp)) ? " AND (na.cmp_id = '$escCmp' OR na.cmp_id = '')" : "";

    $sql = "
    SELECT 'Eksternal' AS TIPE, a.KODE_BARANG, a.UNIT AS SATUAN, a.QTY_AKTUAL AS JUMLAH, a.TGL_BUKTI, a.NO_BUKTI, a.NAMA_BS, 
    a.BC, a.NOMOR_DAFTAR AS NOMOR_DOK, a.TANGGAL_DAFTAR AS TGL_DOK, a.NOMOR_AJU, a.TGL_PROSES
    FROM bc_1ab2 a
    WHERE a.tgl_proses BETWEEN '$escAwal' AND '$escAkhir' AND a.ab = '$escAb' 
    AND a.KODE_BARANG = '$escKode'
    $cmpDetailFilter

    UNION ALL

    SELECT 'Issue' AS TIPE, na.kode_barang, na.sat AS SATUAN, na.qty AS JUMLAH, ni.tgl AS TGL_BUKTI, ni.no_bukti AS NO_BUKTI, '*** Issue Produksi ***' AS NAMA_BS, NULL AS BC, NULL AS NOMOR_DOK, NULL AS TGL_DOK, null AS NOMOR_AJU, null AS TGL_PROSES
    FROM bc_issue_hdr ni, bc_issue_dtl na
    WHERE ni.id = na.id_hdr and (ni.iscancel IS NULL OR ni.iscancel <> 'Y')
    AND ni.tgl BETWEEN '$escAwal' AND '$escAkhir' AND ni.ab = '$escAb' 
    AND na.kode_barang = '$escKode' 
    $cmpIssueFilter

    ORDER BY TIPE, TGL_PROSES ASC, NO_BUKTI ASC
    ";

    $hasil = $koneksi->query($sql);
    $rows = [];
    $sumjml = 0;
    if ($hasil) {
        while ($r = $hasil->fetch_assoc()) {
            $sumjml += (float)$r['JUMLAH'];
            $rows[] = $r;
        }
    }

    $uraianBarang = '';
    $qMat = $koneksi->query("SELECT URAIAN FROM bc_material WHERE KODE_BARANG = '$escKode' LIMIT 1");
    if ($qMat && $rm = $qMat->fetch_assoc()) {
        $uraianBarang = $rm['URAIAN'];
    }

    echo json_encode([
        'status' => 'success',
        'kode' => $kode,
        'uraian' => $uraianBarang,
        'ab' => $ab,
        'label_ab' => ($ab === 'A') ? 'MASUK' : 'KELUAR',
        'label_bs' => ($ab === 'A') ? 'Pengirim' : 'Penerima',
        'awal' => $awal,
        'akhir' => $akhir,
        'total_qty' => $sumjml,
        'count' => count($rows),
        'data' => $rows
    ]);
    exit;
}

// =========================================================================
// AJAX ENDPOINT KHUSUS ADMIN (POWERBUILDER 1D): FIX STOK MINUS VIA ISSUE
// =========================================================================
if (isset($_POST['action']) && $_POST['action'] === 'fix_stok_minus') {
    header('Content-Type: application/json; charset=utf-8');
    if (empty($is_admin)) {
        echo json_encode(['status' => 'FORBIDDEN', 'message' => 'Akses ditolak: Fitur ini khusus untuk Administrator.']);
        exit;
    }

    $kodeBarang  = trim($_POST['kode_barang'] ?? '');
    $targetSaldo = (float)($_POST['target_saldo'] ?? 0);
    $saldoAkhir  = (float)($_POST['saldo_akhir'] ?? 0);
    $qtyAdjust   = (float)($_POST['qty_adjust'] ?? 0);
    $tglAdjust   = trim($_POST['tgl_adjust'] ?? date('Y-m-d'));
    $cmpTarget   = trim($_POST['cmp_id'] ?? $cmp_id);

    if (empty($cmpTarget) || $cmpTarget === 'ALL') {
        $qMatCmp = $koneksi->query("SELECT cmp_id FROM bc_material WHERE KODE_BARANG = '" . $koneksi->real_escape_string($kodeBarang) . "' LIMIT 1");
        if ($qMatCmp && $rcmp = $qMatCmp->fetch_assoc()) {
            $cmpTarget = $rcmp['cmp_id'] ?: 'FRM-1';
        } else {
            $cmpTarget = 'FRM-1';
        }
    }

    if ($qtyAdjust <= 0 && $saldoAkhir < $targetSaldo) {
        $qtyAdjust = round($targetSaldo - $saldoAkhir, 2);
    }

    if (empty($kodeBarang) || $qtyAdjust <= 0) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Parameter tidak valid atau Qty penyesuaian harus lebih dari 0.']);
        exit;
    }

    $qMat = $koneksi->query("SELECT URAIAN, KODE_SATUAN, KLAS FROM bc_material WHERE KODE_BARANG = '" . $koneksi->real_escape_string($kodeBarang) . "' LIMIT 1");
    $namaBarang = $kodeBarang;
    $satuan = 'PCE';
    $klas = 'Raw Materials';
    if ($qMat && $rm = $qMat->fetch_assoc()) {
        $namaBarang = $rm['URAIAN'] ?: $kodeBarang;
        $satuan = $rm['KODE_SATUAN'] ?: 'PCE';
        $klas = $rm['KLAS'] ?: 'Raw Materials';
    }

    $hdrId = 'ISS-' . date('YmdHis') . '-' . substr(bin2hex(random_bytes(4)), 0, 6);
    $dtlId = 'ISSDTL-' . date('YmdHis') . '-' . substr(bin2hex(random_bytes(4)), 0, 6);
    $cleanKode = preg_replace('/[^A-Za-z0-9]/', '', $kodeBarang);
    $noBukti = 'ADJ-MINUS-' . date('Ymd') . '-' . substr($cleanKode, 0, 8);
    $hdrNote = 'Fix Stok Minus IT Inventory: ' . $kodeBarang . ' (Saldo: ' . $saldoAkhir . ' -> ' . $targetSaldo . ')';
    $dtlNote = substr('Fix Stok Minus (' . $saldoAkhir . ' -> ' . $targetSaldo . ')', 0, 60);
    $userActor = $_SESSION['user_name'] ?? ($_SESSION['user'] ?? 'admin');

    $stmtHdr = $koneksi->prepare("INSERT INTO bc_issue_hdr (id, cmp_id, tgl, no_bukti, dept, AB, klas, pic, setby, note) VALUES (?, ?, ?, ?, 'PROD', 'A', ?, 'ADMIN', ?, ?)");
    if (!$stmtHdr) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal prepare header: ' . $koneksi->error]);
        exit;
    }
    $stmtHdr->bind_param("sssssss", $hdrId, $cmpTarget, $tglAdjust, $noBukti, $klas, $userActor, $hdrNote);
    if (!$stmtHdr->execute()) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal simpan header: ' . $stmtHdr->error]);
        $stmtHdr->close();
        exit;
    }
    $stmtHdr->close();

    $stmtDtl = $koneksi->prepare("INSERT INTO bc_issue_dtl (id, id_hdr, kode_barang, nama_barang, qty, sat, note) VALUES (?, ?, ?, ?, ?, ?, ?)");
    if (!$stmtDtl) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal prepare detail: ' . $koneksi->error]);
        exit;
    }
    $stmtDtl->bind_param("ssssdss", $dtlId, $hdrId, $kodeBarang, $namaBarang, $qtyAdjust, $satuan, $dtlNote);
    if (!$stmtDtl->execute()) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal simpan detail: ' . $stmtDtl->error]);
        $stmtDtl->close();
        exit;
    }
    $stmtDtl->close();

    echo json_encode([
        'status' => 'OK',
        'message' => "Stok minus berhasil diperbaiki via Issue Produksi (AB = 'A') sebesar " . number_format($qtyAdjust, 2) . " $satuan. No Bukti: $noBukti.",
        'no_bukti' => $noBukti,
        'hdr_id' => $hdrId,
        'qty_adjusted' => $qtyAdjust,
        'saldo_sebelum' => $saldoAkhir,
        'saldo_target' => $targetSaldo
    ]);
    exit;
}

// BATCH FIX SEMUA STOK MINUS
if (isset($_POST['action']) && $_POST['action'] === 'batch_fix_stok_minus') {
    header('Content-Type: application/json; charset=utf-8');
    if (empty($is_admin)) {
        echo json_encode(['status' => 'FORBIDDEN', 'message' => 'Akses ditolak: Fitur ini khusus untuk Administrator.']);
        exit;
    }

    $rawItems = $_POST['items'] ?? '';
    $items = json_decode($rawItems, true);
    if (!is_array($items) || empty($items)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Daftar barang stok minus kosong.']);
        exit;
    }

    $tglAdjust = trim($_POST['tgl_adjust'] ?? date('Y-m-d'));
    $cmpTarget = trim($_POST['cmp_id'] ?? $cmp_id);
    if (empty($cmpTarget) || $cmpTarget === 'ALL') $cmpTarget = 'FRM-1';
    $userActor = $_SESSION['user_name'] ?? ($_SESSION['user'] ?? 'admin');

    $koneksi->begin_transaction();
    $countFixed = 0;
    $totalQty = 0;

    try {
        $stmtHdr = $koneksi->prepare("INSERT INTO bc_issue_hdr (id, cmp_id, tgl, no_bukti, dept, AB, klas, pic, setby, note) VALUES (?, ?, ?, ?, 'PROD', 'A', ?, 'ADMIN', ?, ?)");
        $stmtDtl = $koneksi->prepare("INSERT INTO bc_issue_dtl (id, id_hdr, kode_barang, nama_barang, qty, sat, note) VALUES (?, ?, ?, ?, ?, ?, ?)");

        foreach ($items as $it) {
            $kode = trim($it['kode'] ?? '');
            $nama = trim($it['nama'] ?? $kode);
            $sat  = trim($it['satuan'] ?? 'PCE');
            $klas = trim($it['klas'] ?? 'Raw Materials');
            $saldoAkhir = (float)($it['saldo_akhir'] ?? 0);
            $targetSaldo = 0.0;
            $qty = (float)($it['qty'] ?? 0);
            if ($qty <= 0 && $saldoAkhir < 0) {
                $qty = abs($saldoAkhir);
            }
            if (empty($kode) || $qty <= 0) continue;

            $hdrId = 'ISS-' . date('YmdHis') . '-' . substr(bin2hex(random_bytes(4)), 0, 6);
            $dtlId = 'ISSDTL-' . date('YmdHis') . '-' . substr(bin2hex(random_bytes(4)), 0, 6);
            $cleanKode = preg_replace('/[^A-Za-z0-9]/', '', $kode);
            $noBukti = 'ADJ-MINUS-' . date('Ymd') . '-' . substr($cleanKode, 0, 8);
            $hdrNote = 'Batch Fix Stok Minus IT Inventory: ' . $kode;
            $dtlNote = substr('Fix Stok Minus (' . $saldoAkhir . ' -> 0)', 0, 60);

            $stmtHdr->bind_param("sssssss", $hdrId, $cmpTarget, $tglAdjust, $noBukti, $klas, $userActor, $hdrNote);
            $stmtHdr->execute();

            $stmtDtl->bind_param("ssssdss", $dtlId, $hdrId, $kode, $nama, $qty, $sat, $dtlNote);
            $stmtDtl->execute();

            $countFixed++;
            $totalQty += $qty;
        }

        if ($stmtHdr) $stmtHdr->close();
        if ($stmtDtl) $stmtDtl->close();

        $koneksi->commit();
        echo json_encode([
            'status' => 'OK',
            'message' => "Berhasil memperbaiki $countFixed barang stok minus via Issue Produksi (AB = 'A'). Total penyesuaian: " . number_format($totalQty, 2),
            'count_fixed' => $countFixed,
            'total_qty' => $totalQty
        ]);
        exit;
    } catch (Throwable $e) {
        $koneksi->rollback();
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal batch fix stok minus: ' . $e->getMessage()]);
        exit;
    }
}

// QUICK FIX KLAS
if (isset($_POST['action']) && $_POST['action'] === 'fix_klas_fast') {
    header('Content-Type: application/json; charset=utf-8');
    if (empty($is_admin)) {
        echo json_encode(['status' => 'FORBIDDEN', 'message' => 'Akses ditolak: Fitur ini khusus untuk Administrator.']);
        exit;
    }
    $kode = trim($_POST['kode_barang'] ?? '');
    $klasBaru = trim($_POST['klas_baru'] ?? '');
    if (empty($kode) || empty($klasBaru)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Kode barang dan Klasifikasi baru wajib diisi.']);
        exit;
    }
    $escKode = $koneksi->real_escape_string($kode);
    $escKlas = $koneksi->real_escape_string($klasBaru);
    $koneksi->query("UPDATE bc_material SET KLAS = '$escKlas' WHERE KODE_BARANG = '$escKode'");
    $koneksi->query("UPDATE bc_1ab2 SET KLAS = '$escKlas' WHERE KODE_BARANG = '$escKode'");
    echo json_encode(['status' => 'OK', 'message' => "Klasifikasi untuk $kode berhasil diubah menjadi '$klasBaru'."]);
    exit;
}

// QUICK FIX SATUAN
if (isset($_POST['action']) && $_POST['action'] === 'fix_satuan_fast') {
    header('Content-Type: application/json; charset=utf-8');
    if (empty($is_admin)) {
        echo json_encode(['status' => 'FORBIDDEN', 'message' => 'Akses ditolak: Fitur ini khusus untuk Administrator.']);
        exit;
    }
    $kode = trim($_POST['kode_barang'] ?? '');
    $satBaru = strtoupper(trim($_POST['satuan_baru'] ?? ''));
    if (empty($kode) || empty($satBaru)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Kode barang dan Satuan baru wajib diisi.']);
        exit;
    }
    $escKode = $koneksi->real_escape_string($kode);
    $escSat  = $koneksi->real_escape_string($satBaru);
    $koneksi->query("UPDATE bc_material SET KODE_SATUAN = '$escSat' WHERE KODE_BARANG = '$escKode'");
    echo json_encode(['status' => 'OK', 'message' => "Satuan untuk $kode berhasil diubah menjadi '$satBaru'."]);
    exit;
}

$theme = $_GET['theme'] ?? 'light';
$activeTab = $_GET['tab'] ?? '';
if (empty($activeTab)) {
    $activeTab = ($user_role === 'bc') ? 'home' : '1a';
}
if (!in_array($activeTab, ['home', '1a', '1b', '1c', '1d', 'log'])) {
    $activeTab = 'home';
}

// Format Default Tanggal
$tgl_awal_default  = in_array($activeTab, ['1a', '1b', '1d']) ? date('Y-m-01') : date('Y-01-01');
$tgl_akhir_default = date('Y-m-d');

$tgl1 = $_GET['tgl1'] ?? $tgl_awal_default;
$tgl2 = $_GET['tgl2'] ?? $tgl_akhir_default; $tgl_type = in_array(strtolower(trim((string)($_GET['tgl_type'] ?? 'tgl_proses'))), ['tgl_proses', 'tgl_daftar'], true) ? strtolower(trim((string)($_GET['tgl_type'] ?? 'tgl_proses'))) : 'tgl_proses';
$bc_filter = $_GET['bc'] ?? '%';
if ($bc_filter !== '%' && !empty($bc_filter) && !isItDocPermitted($bc_filter)) {
    $bc_filter = '%';
}
$search_field = $_GET['search_field'] ?? 'all';
$search_kw = trim($_GET['search_kw'] ?? '');
$doc_aju = trim((string)($_GET['doc_aju'] ?? ''));

if (in_array($activeTab, ['1a', '1b'])) {
    $klas_filter = trim($_GET['klas'] ?? '%');
    if (empty($klas_filter)) $klas_filter = '%';
} else {
    $klas_filter = trim($_GET['klas'] ?? '');
    if (empty($klas_filter) || $klas_filter === '%') {
        $klas_filter = 'Raw Materials';
    }
}

// Opsi Tampilan Tab 1A & 1B (Group Mode & Kolom Tambahan No. AJU, Netto, Gross)
$group_mode = isset($_GET['group_mode']) ? (int)$_GET['group_mode'] : 0;
$show_ext   = isset($_GET['show_ext']) ? (int)$_GET['show_ext'] : 1;

// Opsi Tampilan Tab 1D Mutasi (Default: 'Y' agar item tetap tampil termasuk Saldo Awal = 0)
$stok_param = $_GET['stok'] ?? 'Y';
$show_all_stok = ($stok_param === 'Y' || $stok_param === '1');

// Opsi Format Tabel Tab 1D Mutasi: 'per6' = PER-6/BC/2023 (+ Kolom Jumlah), 'legacy' = Versi Lama (Tanpa Kolom Jumlah)
$has_reg_ver_param = isset($_GET['reg_ver']);
$mutasi_reg_ver = strtolower(trim((string)($_GET['reg_ver'] ?? 'per6')));
if (!in_array($mutasi_reg_ver, ['per6', 'legacy'], true)) {
    $mutasi_reg_ver = 'per6';
}

// Opsi Tampilan Desimal Angka (auto = hanya Raw Material pakai desimal, show = semua .00, hide = bulat tanpa desimal)
$dec_mode = strtolower(trim((string)($_GET['dec_mode'] ?? 'auto')));
if (!in_array($dec_mode, ['auto', 'show', 'hide'], true)) {
    $dec_mode = 'auto';
}

// Helper Format Angka
if (!function_exists('fnum')) {
    function fnum($val, $dec = 2) {
        if ($val === null || $val === '') return '0.00';
        return number_format((float)$val, $dec, '.', ',');
    }
}

if (!function_exists('isRawMaterialKlas')) {
    function isRawMaterialKlas($klasStr) {
        $k = strtolower(trim((string)$klasStr));
        if ($k === '' || $k === '-') return false;
        return in_array($k, ['raw material', 'raw materials', 'rm', 'sample material', 'sample materials', 'supporting material', 'supporting materials', 'bahan penolong', 'group:rm'], true)
            || strpos($k, 'raw material') !== false;
    }
}

if (!function_exists('isDecimalDefaultKlas')) {
    function isDecimalDefaultKlas($klasStr) {
        if (isRawMaterialKlas($klasStr)) return true;
        $k = strtolower(trim((string)$klasStr));
        return in_array($k, ['wastes', 'waste', 'scrap', 'w'], true);
    }
}

if (!function_exists('resolveQtyDecimals')) {
    function resolveQtyDecimals($rowKlas = '', $decMode = null) {
        global $dec_mode;
        $mode = ($decMode !== null) ? $decMode : ($dec_mode ?? 'auto');
        if ($mode === 'show') return 2;
        if ($mode === 'hide') return 0;
        return isDecimalDefaultKlas($rowKlas) ? 2 : 0;
    }
}

if (!function_exists('isZeroQty')) {
    function isZeroQty($val) {
        return abs((float)($val ?? 0)) < 0.00001;
    }
}

if (!function_exists('fqty')) {
    function fqty($val, $rowKlas = '', $decMode = null) {
        global $dec_mode;
        $mode = ($decMode !== null) ? $decMode : ($dec_mode ?? 'auto');
        $v = (float)($val ?? 0);
        if (isZeroQty($v)) {
            return ($mode === 'show') ? '0.00' : '0';
        }
        $dec = resolveQtyDecimals($rowKlas, $mode);
        return number_format($v, $dec, '.', ',');
    }
}

if (!function_exists('renderDecModeSelectHtml')) {
    function renderDecModeSelectHtml($curMode = 'auto', $selectId = 'chkDecMode', $activeKlas = '') {
        $cur = in_array($curMode, ['auto', 'show', 'hide'], true) ? $curMode : 'auto';
        $isChecked = ($cur === 'show') || ($cur === 'auto' && isDecimalDefaultKlas($activeKlas));
        $hidId = 'hid_' . $selectId;
        ob_start();
        ?>
        <input type="hidden" name="dec_mode" id="<?= htmlspecialchars($hidId) ?>" value="<?= htmlspecialchars($cur) ?>">
        <label style="display:inline-flex; align-items:center; gap:3px; font-size:9.5px; font-weight:500; color:var(--text-muted); cursor:pointer; user-select:none; margin:0; white-space:nowrap; padding-left:8px; border-left:1px solid var(--border-light);" title="Tampilkan atau sembunyikan desimal koma (Default aktif untuk Raw Material &amp; Wastes/Scrap)">
            <input type="checkbox" id="<?= htmlspecialchars($selectId) ?>" <?= $isChecked ? 'checked' : '' ?> onchange="var h=document.getElementById('<?= htmlspecialchars($hidId) ?>'); if(h) h.value=this.checked?'show':'hide'; showItInvLoader(window.ItInvI18n ? ItInvI18n.t('loader_dec') : 'Menyesuaikan tampilan desimal...'); this.form.submit();" style="cursor:pointer; width:12px; height:12px; margin:0;">
            <span data-i18n="chk_show_dec">Tampilkan Desimal</span>
        </label>
        <?php
        return ob_get_clean();
    }
}

// Ambil Referensi Jenis Klas & Warna RGB dari bc_tipe untuk Tab 1D Mutasi Barang & Badge Klasifikasi
// Mengacu ke SQL: SELECT * FROM bc_tipe WHERE NOT grp IN ('FA', 'Consumables') ORDER BY idx
$cgTypes = [];
$rmGroupTypes = [];
$fgGroupTypes = [];
// Pastikan seluruh klasifikasi resmi di bc_tipe memiliki urutan (idx), grup (grp), dan warna grup (r,g,b) seragam per group
$tipeColorMap = [];
$existingTipesLower = [];
$resKlas = $koneksi->query("SELECT tipe, r, g, b, grp, idx FROM bc_tipe ORDER BY idx");
if ($resKlas) {
    while ($rk = $resKlas->fetch_assoc()) {
        $g = trim($rk['grp'] ?? '');
        $t = trim($rk['tipe'] ?? '');
        if ($t !== '') {
            $existingTipesLower[strtolower($t)] = true;
        }
        if ($g === 'RM' && !empty($t) && !in_array($t, $rmGroupTypes)) {
            $rmGroupTypes[] = $t;
        }
        if ($g === 'FG' && !empty($t) && !in_array($t, $fgGroupTypes)) {
            $fgGroupTypes[] = $t;
        }
        if ($g === 'CG' && !empty($t) && !in_array($t, $cgTypes) && !in_array($g, ['FA', 'Consumables'])) {
            $cgTypes[] = $t;
        }
        if (!empty($t) && $rk['r'] !== null && $rk['g'] !== null && $rk['b'] !== null) {
            $tipeColorMap[strtolower($t)] = [
                'r' => (int)$rk['r'],
                'g' => (int)$rk['g'],
                'b' => (int)$rk['b']
            ];
        }
    }
}
$seedTipeMissing = [];
foreach ([
    ['Raw Materials',       56,  158, 13,  'RM', 1],
    ['Sample Material',     56,  158, 13,  'RM', 2],
    ['Supporting Material', 56,  158, 13,  'RM', 3],
    ['Finished Goods',      24,  144, 255, 'FG', 4],
    ['Sample FG',           24,  144, 255, 'FG', 5],
    ['Claim FG',            24,  144, 255, 'FG', 6],
    ['Work In Progress',    114, 46,  209, 'WI', 7],
    ['Mold',                250, 140, 22,  'CG', 8],
    ['Machine',             250, 140, 22,  'CG', 9],
    ['Sparepart',           250, 140, 22,  'CG', 10],
    ['Robot',               250, 140, 22,  'CG', 11],
    ['Tools',               250, 140, 22,  'CG', 12],
    ['Factory Equipment',   250, 140, 22,  'CG', 13],
    ['Wastes',              108, 117, 125, 'W',  14],
    ['Unclassified',        225, 29,  72,  'OT', 15],
] as $seedTipeIt) {
    $low = strtolower($seedTipeIt[0]);
    if (!isset($existingTipesLower[$low])) {
        $sName = $koneksi->real_escape_string($seedTipeIt[0]);
        $seedTipeMissing[] = "('$sName', {$seedTipeIt[1]}, {$seedTipeIt[2]}, {$seedTipeIt[3]}, '{$seedTipeIt[4]}', {$seedTipeIt[5]})";
        $tipeColorMap[$low] = ['r' => $seedTipeIt[1], 'g' => $seedTipeIt[2], 'b' => $seedTipeIt[3]];
        if ($seedTipeIt[4] === 'RM' && !in_array($seedTipeIt[0], $rmGroupTypes)) $rmGroupTypes[] = $seedTipeIt[0];
        if ($seedTipeIt[4] === 'FG' && !in_array($seedTipeIt[0], $fgGroupTypes)) $fgGroupTypes[] = $seedTipeIt[0];
        if ($seedTipeIt[4] === 'CG' && !in_array($seedTipeIt[0], $cgTypes)) $cgTypes[] = $seedTipeIt[0];
    }
}
if (!empty($seedTipeMissing)) {
    @$koneksi->query("INSERT INTO bc_tipe (tipe, r, g, b, grp, idx) VALUES " . implode(',', $seedTipeMissing));
}
if (empty($rmGroupTypes)) {
    $rmGroupTypes = ['Raw Materials', 'Sample Material', 'Supporting Material'];
}
if (empty($fgGroupTypes)) {
    $fgGroupTypes = ['Finished Goods', 'Sample FG', 'Claim FG'];
}
if (empty($cgTypes)) {
    $cgTypes = ['Mold', 'Machine', 'Sparepart', 'Robot', 'Tools', 'Factory Equipment'];
}

if (!function_exists('renderKlasBadge')) {
    function renderKlasBadge($klas, $tipeColorMap = []) {
        $cleanKlas = trim((string)$klas);
        if ($cleanKlas === '' || $cleanKlas === '-') {
            return '<span class="ant-badge" style="background:#f5f5f5; color:#8c8c8c; border:1px solid #d9d9d9; font-size:10px; padding:2px 7px; border-radius:10px;">-</span>';
        }
        $key = strtolower($cleanKlas);
        $c = $tipeColorMap[$key] ?? null;
        if (!$c) {
            foreach ($tipeColorMap as $tk => $rgb) {
                if ($tk !== '' && (strpos($key, $tk) !== false || strpos($tk, $key) !== false)) {
                    $c = $rgb;
                    break;
                }
            }
        }
        if ($c) {
            $r = $c['r'];
            $g = $c['g'];
            $b = $c['b'];
            $lum = 0.299 * $r + 0.587 * $g + 0.114 * $b;
            if ($lum > 140) {
                $darkFactor = 0.72;
                $tr = max(0, (int)($r * $darkFactor));
                $tg = max(0, (int)($g * $darkFactor));
                $tb = max(0, (int)($b * $darkFactor));
            } else {
                $tr = $r;
                $tg = $g;
                $tb = $b;
            }
            return '<span class="ant-badge ant-badge-custom-klas" style="background:rgba(' . $r . ',' . $g . ',' . $b . ',0.12); color:rgb(' . $tr . ',' . $tg . ',' . $tb . '); border:1px solid rgba(' . $r . ',' . $g . ',' . $b . ',0.45); font-weight:600; font-size:10px; padding:2px 8px; border-radius:10px; display:inline-block; white-space:nowrap;">' . htmlspecialchars($cleanKlas) . '</span>';
        }
        return '<span class="ant-badge ant-badge-gold">' . htmlspecialchars($cleanKlas) . '</span>';
    }
}

// Helper Bersama Departemen (Kolom Terpisah & Dropdown Filter untuk 1A, 1B, 1C, 1D)
if (!function_exists('getItDeptMetaMap')) {
    function getItDeptMetaMap() {
        return [
            'Moldshop'     => ['bg' => '#fff7e6', 'color' => '#d46b08', 'bd' => '#ffd591', 'ico' => '🏭', 'code' => 'FI85'],
            'Maintenance'  => ['bg' => '#fff1f0', 'color' => '#cf1322', 'bd' => '#ffa39e', 'ico' => '🔧', 'code' => 'FI86'],
            'Production'   => ['bg' => '#e6fffb', 'color' => '#08979c', 'bd' => '#87e8de', 'ico' => '⚙️', 'code' => 'FI87'],
            'GA/Secretary' => ['bg' => '#fff0f6', 'color' => '#c41d7f', 'bd' => '#ffadd2', 'ico' => '📁', 'code' => 'FI88'],
            'IT'           => ['bg' => '#f0f5ff', 'color' => '#1d39c4', 'bd' => '#adc6ff', 'ico' => '💻', 'code' => 'FI89'],
            'HRD'          => ['bg' => '#f9f0ff', 'color' => '#531dab', 'bd' => '#d3adf7', 'ico' => '👥', 'code' => 'FI90'],
            'Lean'         => ['bg' => '#f6ffed', 'color' => '#389e0d', 'bd' => '#b7eb8f', 'ico' => '📈', 'code' => 'FI91'],
            'QA/QC/HSE'    => ['bg' => '#feffe6', 'color' => '#d48806', 'bd' => '#fffb8f', 'ico' => '🛡️', 'code' => 'FI92'],
            'LAB'          => ['bg' => '#e6f7ff', 'color' => '#096dd9', 'bd' => '#91caff', 'ico' => '🔬', 'code' => 'FI93'],
            'Dev'          => ['bg' => '#fff2e8', 'color' => '#d4380d', 'bd' => '#ffbb96', 'ico' => '💡', 'code' => 'FI94'],
            'Automation'   => ['bg' => '#e6f4ff', 'color' => '#0050b3', 'bd' => '#85a5ff', 'ico' => '🤖', 'code' => 'FI96'],
        ];
    }
}

if (!function_exists('buildItDeptSqlCondition')) {
    function buildItDeptSqlCondition($koneksi, $deptFilter, $colExpr = 'LOKASI') {
        $d = trim((string)$deptFilter);
        if ($d === '' || $d === '%' || $d === 'ALL') return '';
        if ($d === 'ALL_DEPT') {
            $keys = array_keys(getItDeptMetaMap());
            $inList = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $keys)) . "'";
            return " AND $colExpr IN ($inList)";
        }
        if ($d === '(Tanpa Dept)' || $d === 'empty') {
            return " AND ($colExpr IS NULL OR TRIM($colExpr) = '' OR TRIM($colExpr) = '-')";
        }
        $esc = $koneksi->real_escape_string($d);
        return " AND $colExpr = '$esc'";
    }
}

if (!function_exists('renderItDeptBadge')) {
    function renderItDeptBadge($lokasi) {
        static $badgeCache = [];
        $clean = trim((string)$lokasi);
        if (isset($badgeCache[$clean])) {
            return $badgeCache[$clean];
        }
        if ($clean === '' || $clean === '-') {
            return $badgeCache[$clean] = '<span style="color:#bfbfbf;">-</span>';
        }
        $map = getItDeptMetaMap();
        if (isset($map[$clean])) {
            $st = $map[$clean];
            return $badgeCache[$clean] = '<span class="ant-badge" style="background:' . $st['bg'] . '; color:' . $st['color'] . '; border:1px solid ' . $st['bd'] . '; font-size:8.5px; padding:1px 5px; border-radius:8px; white-space:nowrap;">' . $st['ico'] . ' ' . htmlspecialchars($clean) . '</span>';
        }
        return $badgeCache[$clean] = '<span class="ant-badge" style="background:#f5f5f5; color:#434343; border:1px solid #d9d9d9; font-size:8.5px; padding:1px 5px; border-radius:8px; white-space:nowrap;">' . htmlspecialchars($clean) . '</span>';
    }
}

if (!function_exists('renderItDeptSelectHtml')) {
    function renderItDeptSelectHtml($deptFilter, $selectId = 'selectDept') {
        $cur = trim((string)$deptFilter);
        $map = getItDeptMetaMap();
        ob_start();
        ?>
        <div style="display:inline-flex; align-items:center; gap:3px; margin-left:auto;">
            <label style="font-size:9.5px; font-weight:700; color:#722ed1; margin:0; white-space:nowrap;" data-i18n="lbl_dept"><i class="fa-solid fa-building-user"></i> Dept:</label>
            <select name="dept" id="<?= htmlspecialchars($selectId) ?>" class="filter-control" style="width:140px; height:21px; font-size:9.5px; padding:0 3px; font-weight:600; border-color:#722ed1;" onchange="showItInvLoader(window.ItInvI18n ? ItInvI18n.t('loader_dept') : 'Memfilter departemen...'); this.form.submit()">
                <option value="%" <?= ($cur === '%' || $cur === '' || $cur === 'ALL') ? 'selected' : '' ?> data-i18n-text="opt_all_dept">-- SEMUA DEPT (ALL) --</option>
                <option value="ALL_DEPT" <?= $cur === 'ALL_DEPT' ? 'selected' : '' ?> data-i18n-text="opt_all_with_dept">🏢 Semua Ber-Dept</option>
                <?php foreach ($map as $dName => $st): ?>
                    <option value="<?= htmlspecialchars($dName) ?>" <?= $cur === $dName ? 'selected' : '' ?>><?= $st['ico'] ?> <?= htmlspecialchars($dName) ?> (<?= $st['code'] ?>)</option>
                <?php endforeach; ?>
                <option value="(Tanpa Dept)" <?= $cur === '(Tanpa Dept)' ? 'selected' : '' ?> data-i18n-text="opt_no_dept">⚪ Belum Ber-Dept</option>
            </select>
        </div>
        <?php
        return ob_get_clean();
    }
}

// Sub-filter seragam untuk Group RM, Group FG, dan Capital Goods
$sub_klas = trim($_GET['sub_klas'] ?? '%');
if ($sub_klas === '' || $sub_klas === '-- SEMUA KLAS --') $sub_klas = '%';

if ($klas_filter === 'GROUP:RM' || in_array($klas_filter, ['Raw Materials', 'Raw Material', 'RM'])) {
    $klas_filter = 'Raw Materials';
} elseif (in_array($klas_filter, ['Sample Material', 'Sample Materials'])) {
    $sub_klas = 'Sample Material';
    $klas_filter = 'Raw Materials';
} elseif (in_array($klas_filter, ['Supporting Material', 'Supporting Materials', 'SM', 'Bahan Penolong'])) {
    $sub_klas = 'Supporting Material';
    $klas_filter = 'Raw Materials';
} elseif ($klas_filter === 'GROUP:FG' || in_array($klas_filter, ['Finished Goods', 'Finished Good', 'FG'])) {
    $klas_filter = 'Finished Goods';
} elseif (in_array($klas_filter, ['Sample FG', 'Claim FG'])) {
    $sub_klas = $klas_filter;
    $klas_filter = 'Finished Goods';
} elseif (in_array($klas_filter, $cgTypes)) {
    $sub_klas = $klas_filter;
    $klas_filter = 'Capital Goods';
}

$isRawMaterials  = ($klas_filter === 'Raw Materials');
$isFinishedGoods = ($klas_filter === 'Finished Goods');
$isCapitalGoods  = in_array($klas_filter, ['Capital Goods', 'CG']);
$hasSubKlasGroup = ($isRawMaterials || $isFinishedGoods || $isCapitalGoods);

$activeSubKlasOptions = [];
if ($isRawMaterials) {
    $activeSubKlasOptions = $rmGroupTypes;
} elseif ($isFinishedGoods) {
    $activeSubKlasOptions = $fgGroupTypes;
} elseif ($isCapitalGoods) {
    $activeSubKlasOptions = $cgTypes;
}

if (!$hasSubKlasGroup || ($sub_klas !== '%' && !in_array($sub_klas, $activeSubKlasOptions))) {
    $sub_klas = '%';
}
$hasSpecificSubKlas = ($hasSubKlasGroup && $sub_klas !== '%' && $sub_klas !== '-- SEMUA KLAS --');

// Filter Departemen (Berlaku untuk 1A, 1B, 1C, 1D)
$dept_filter = trim($_GET['dept'] ?? '%');
if (empty($dept_filter)) $dept_filter = '%';

$stokCheckboxLabel = 'Tampilkan Semua Stok';
if ($isRawMaterials) {
    $stokCheckboxLabel = $hasSpecificSubKlas ? ('Tampilkan Semua Stok ' . $sub_klas) : 'Tampilkan Semua Stok Bahan Baku / Penolong';
} elseif ($isFinishedGoods) {
    $stokCheckboxLabel = $hasSpecificSubKlas ? ('Tampilkan Semua Stok ' . $sub_klas) : 'Tampilkan Semua Stok Barang Jadi';
} elseif ($isCapitalGoods) {
    $stokCheckboxLabel = $hasSpecificSubKlas ? ('Tampilkan Semua Stok ' . $sub_klas) : 'Tampilkan Semua Stok Mesin dan Peralatan';
} elseif (in_array($klas_filter, ['Wastes', 'Waste', 'W'])) {
    $stokCheckboxLabel = 'Tampilkan Semua Stok Scrap / Wastes';
} elseif (in_array($klas_filter, ['Work In Progress', 'WIP', 'WI'])) {
    $stokCheckboxLabel = 'Tampilkan Semua Stok Barang Dalam Proses (WIP)';
}

if (!function_exists('getItBcLabelMap')) {
    function getItBcLabelMap() {
        return [
            '16'  => 'BC 1.6',
            '20'  => 'BC 2.0',
            '23'  => 'BC 2.3',
            '25'  => 'BC 2.5',
            '27'  => 'BC 2.7',
            '28'  => 'BC 2.8',
            '30'  => 'BC 3.0',
            '33'  => 'BC 3.3',
            '331' => 'BC 3.3.1',
            '40'  => 'BC 4.0',
            '41'  => 'BC 4.1',
            '261' => 'BC 2.6.1',
            '262' => 'BC 2.6.2',
            '611' => 'PPKEK 6.1.1',
            '612' => 'PPKEK 6.1.2',
            '613' => 'PPKEK 6.1.3',
            '631' => 'PPKEK 6.3.1',
        ];
    }
}

if (!function_exists('buildIt1abWhereClause')) {
    function buildIt1abWhereClause($koneksi, array $opts) {
        $abFlag             = ($opts['abFlag'] ?? 'A') === 'B' ? 'B' : 'A';
        $tgl1               = $opts['tgl1'] ?? date('Y-m-01');
        $tgl2               = $opts['tgl2'] ?? date('Y-m-d');
        $tglType            = ($opts['tglType'] ?? 'tgl_proses') === 'tgl_daftar' ? 'tgl_daftar' : 'tgl_proses';
        $escCmp             = $opts['escCmp'] ?? '';
        $deptFilter         = $opts['deptFilter'] ?? '%';
        $bcFilter           = $opts['bcFilter'] ?? '%';
        $permittedDocs      = $opts['permittedDocs'] ?? [];
        $isAdmin            = !empty($opts['isAdmin']);
        $cmpId              = $opts['cmpId'] ?? 'ALL';
        $klasFilter         = $opts['klasFilter'] ?? '%';
        $subKlas            = $opts['subKlas'] ?? '%';
        $hasSpecificSubKlas = !empty($opts['hasSpecificSubKlas']);
        $isCapitalGoods     = !empty($opts['isCapitalGoods']);
        $isRawMaterials     = !empty($opts['isRawMaterials']);
        $isFinishedGoods    = !empty($opts['isFinishedGoods']);
        $cgTypes            = $opts['cgTypes'] ?? [];
        $rmGroupTypes       = $opts['rmGroupTypes'] ?? [];
        $fgGroupTypes       = $opts['fgGroupTypes'] ?? [];
        $searchKw           = trim((string)($opts['searchKw'] ?? ''));
        $docAju             = trim((string)($opts['docAju'] ?? ''));

        $cmpBFilter = (!empty($escCmp)) ? " AND b.cmp_id IN ('$escCmp', '')" : "";
        $lokExpr1ab = "COALESCE(NULLIF(NULLIF(TRIM(bm.LOKASI), ''), '-'), (SELECT MAX(NULLIF(NULLIF(TRIM(ma.LOKASI), ''), '-')) FROM bc_material ma WHERE ma.KODE_BARANG = b.KODE_BARANG), '')";
        $deptSqlAb  = buildItDeptSqlCondition($koneksi, $deptFilter, $lokExpr1ab);
        $dateCol    = ($tglType === 'tgl_daftar') ? "b.TANGGAL_DAFTAR" : "b.TGL_PROSES";

        $where = "b.ab = '$abFlag' AND $dateCol BETWEEN ? AND ? $cmpBFilter $deptSqlAb ";
        $params = [$tgl1, $tgl2];
        $types  = "ss";

        if ($bcFilter !== '%' && !empty($bcFilter)) {
            $where .= " AND b.BC = ? ";
            $params[] = $bcFilter;
            $types .= "s";
        } elseif (!($isAdmin && (empty($cmpId) || $cmpId === 'ALL'))) {
            $inList = !empty($permittedDocs) ? "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $permittedDocs)) . "'" : "'__NONE__'";
            $where .= " AND b.BC IN ($inList) ";
        }

        if ($klasFilter !== '%' && !empty($klasFilter)) {
            if ($isCapitalGoods) {
                if ($hasSpecificSubKlas) {
                    $where .= " AND b.KLAS = ? ";
                    $params[] = $subKlas;
                    $types .= "s";
                } else {
                    $quotedCg = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $cgTypes)) . "', 'Capital Goods', 'CG', 'Office Equipments'";
                    $where .= " AND b.KLAS IN ($quotedCg) ";
                }
            } elseif ($isRawMaterials) {
                if ($hasSpecificSubKlas) {
                    $where .= " AND b.KLAS = ? ";
                    $params[] = $subKlas;
                    $types .= "s";
                } else {
                    $rmAll = array_values(array_unique(array_merge($rmGroupTypes, ['Raw Materials', 'Raw Material', 'RM', 'Sample Material', 'Sample Materials', 'Supporting Material', 'Supporting Materials', 'SM', 'Bahan Penolong'])));
                    $quotedRm = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $rmAll)) . "'";
                    $where .= " AND b.KLAS IN ($quotedRm) ";
                }
            } elseif ($isFinishedGoods) {
                if ($hasSpecificSubKlas) {
                    $where .= " AND b.KLAS = ? ";
                    $params[] = $subKlas;
                    $types .= "s";
                } else {
                    $fgAll = array_values(array_unique(array_merge($fgGroupTypes, ['Finished Goods', 'Finished Good', 'FG', 'Sample FG', 'Claim FG'])));
                    $quotedFg = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $fgAll)) . "'";
                    $where .= " AND b.KLAS IN ($quotedFg) ";
                }
            } else {
                $where .= " AND b.KLAS = ? ";
                $params[] = $klasFilter;
                $types .= "s";
            }
        }

        if ($docAju !== '') {
            $where .= " AND b.NOMOR_AJU = ? ";
            $params[] = $docAju;
            $types .= "s";
        }

        if (!empty($searchKw)) {
            $where .= " AND (b.KODE_BARANG LIKE ? OR b.URAIAN LIKE ? OR b.NOMOR_DAFTAR LIKE ? OR b.NAMA_BS LIKE ? OR b.NOMOR_AJU LIKE ? OR b.NO_BUKTI LIKE ? OR b.POS_TARIF LIKE ?) ";
            $kw = "%$searchKw%";
            array_push($params, $kw, $kw, $kw, $kw, $kw, $kw, $kw);
            $types .= "sssssss";
        }

        return [
            'where'      => $where,
            'types'      => $types,
            'params'     => $params,
            'lokExpr1ab' => $lokExpr1ab,
        ];
    }
}

// AJAX Endpoint: Rekap Dokumen 1A / 1B dalam Range Periode Terpilih
if (isset($_GET['action']) && $_GET['action'] === 'get_rekap_dokumen_1ab') {
    header('Content-Type: application/json; charset=utf-8');
    $reqTab = strtolower(trim((string)($_GET['tab'] ?? '1a')));
    if (!in_array($reqTab, ['1a', '1b'], true)) $reqTab = '1a';
    $abFlag = ($reqTab === '1b') ? 'B' : 'A';
    $permittedDocs = ($reqTab === '1a') ? $allowedInbound : $allowedOutbound;

    $built = buildIt1abWhereClause($koneksi, [
        'abFlag'             => $abFlag,
        'tgl1'               => $tgl1,
        'tgl2'               => $tgl2,
        'tglType'            => $tgl_type,
        'escCmp'             => $escCmp,
        'deptFilter'         => $dept_filter,
        'bcFilter'           => '%',
        'permittedDocs'      => $permittedDocs,
        'isAdmin'            => $is_admin,
        'cmpId'              => $cmp_id,
        'klasFilter'         => $klas_filter,
        'subKlas'            => $sub_klas,
        'hasSpecificSubKlas' => $hasSpecificSubKlas,
        'isCapitalGoods'     => $isCapitalGoods,
        'isRawMaterials'     => $isRawMaterials,
        'isFinishedGoods'    => $isFinishedGoods,
        'cgTypes'            => $cgTypes,
        'rmGroupTypes'       => $rmGroupTypes,
        'fgGroupTypes'       => $fgGroupTypes,
        'searchKw'           => '',
        'docAju'             => '',
    ]);

    $sqlRekap = "SELECT
            COALESCE(NULLIF(TRIM(b.BC), ''), '-') AS JENIS_DOC,
            COALESCE(NULLIF(TRIM(b.NOMOR_DAFTAR), ''), '-') AS NO_DOC,
            b.TANGGAL_DAFTAR AS TGL_DOC,
            COALESCE(NULLIF(TRIM(b.NO_BUKTI), ''), '-') AS NO_BUKTI,
            b.TGL_BUKTI AS TGL_BUKTI,
            COALESCE(NULLIF(TRIM(b.NOMOR_AJU), ''), '-') AS NO_AJU,
            MAX(COALESCE(NULLIF(TRIM(b.NAMA_BS), ''), '-')) AS PARTNER,
            MAX(COALESCE(b.TGL_PROSES, b.TANGGAL_DAFTAR)) AS TGL_PROSES,
            MAX(IFNULL(b.KURS, 'IDR')) AS KURS,
            COUNT(*) AS JML_ITEM,
            SUM(COALESCE(b.QTY_AKTUAL, 0)) AS TOTAL_QTY,
            SUM(COALESCE(b.NILAI, 0)) AS TOTAL_NILAI,
            SUM(COALESCE(b.HARGA_PENYERAHAN, 0)) AS TOTAL_IDR
        FROM bc_1ab2 b
        LEFT JOIN bc_material bm ON bm.cmp_id = b.cmp_id AND bm.KODE_BARANG = b.KODE_BARANG
        WHERE " . $built['where'] . "
        GROUP BY b.BC, b.NOMOR_DAFTAR, b.TANGGAL_DAFTAR, b.NO_BUKTI, b.TGL_BUKTI, b.NOMOR_AJU
        ORDER BY TGL_PROSES DESC, b.BC ASC, b.NOMOR_DAFTAR DESC, b.NO_BUKTI ASC
        LIMIT 5000";

    $documents = [];
    $bcAgg = [];
    $bcLabelMap = getItBcLabelMap();
    $totals = [
        'jml_dok'     => 0,
        'jml_item'    => 0,
        'total_qty'   => 0.0,
        'total_nilai' => 0.0,
        'total_idr'   => 0.0,
    ];

    $stmt = $koneksi->prepare($sqlRekap);
    if (!$stmt) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal menyiapkan query rekap: ' . $koneksi->error]);
        exit;
    }
    $stmt->bind_param($built['types'], ...$built['params']);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $bcCode   = (string)($row['JENIS_DOC'] ?? '-');
        $jmlItem  = (int)($row['JML_ITEM'] ?? 0);
        $totQty   = (float)($row['TOTAL_QTY'] ?? 0);
        $totNilai = (float)($row['TOTAL_NILAI'] ?? 0);
        $totIdr   = (float)($row['TOTAL_IDR'] ?? 0);

        $row['BC_LABEL']   = $bcLabelMap[$bcCode] ?? ('BC ' . $bcCode);
        $row['JML_ITEM']   = $jmlItem;
        $row['TOTAL_QTY']  = $totQty;
        $row['TOTAL_NILAI']= $totNilai;
        $row['TOTAL_IDR']  = $totIdr;
        $documents[] = $row;

        if (!isset($bcAgg[$bcCode])) {
            $bcAgg[$bcCode] = [
                'bc'          => $bcCode,
                'label'       => $row['BC_LABEL'],
                'jml_dok'     => 0,
                'jml_item'    => 0,
                'total_qty'   => 0.0,
                'total_nilai' => 0.0,
                'total_idr'   => 0.0,
            ];
        }
        $bcAgg[$bcCode]['jml_dok']++;
        $bcAgg[$bcCode]['jml_item']    += $jmlItem;
        $bcAgg[$bcCode]['total_qty']   += $totQty;
        $bcAgg[$bcCode]['total_nilai'] += $totNilai;
        $bcAgg[$bcCode]['total_idr']   += $totIdr;

        $totals['jml_dok']++;
        $totals['jml_item']    += $jmlItem;
        $totals['total_qty']   += $totQty;
        $totals['total_nilai'] += $totNilai;
        $totals['total_idr']   += $totIdr;
    }
    $stmt->close();

    $bcSummary = array_values($bcAgg);
    usort($bcSummary, function($a, $b) {
        if ($b['jml_dok'] !== $a['jml_dok']) return $b['jml_dok'] <=> $a['jml_dok'];
        return strcmp((string)$a['bc'], (string)$b['bc']);
    });

    echo json_encode([
        'status'     => 'success',
        'tab'        => $reqTab,
        'tgl1'       => $tgl1,
        'tgl2'       => $tgl2,
        'tgl_type'   => $tgl_type,
        'cmp_name'   => $cmp_name,
        'klas'       => $klas_filter,
        'sub_klas'   => $hasSpecificSubKlas ? $sub_klas : '%',
        'dept'       => $dept_filter,
        'totals'     => $totals,
        'bc_summary' => $bcSummary,
        'documents'  => $documents,
    ]);
    exit;
}

// =========================================================================
// QUERY BUILDER BERDASARKAN TAB AKTIF
// =========================================================================

$dataRows = [];
$stats = [
    'total_rows' => 0,
    'total_qty'  => 0,
    'total_nilai' => 0,
    'total_cif'  => 0,
    'total_harga_penyerahan' => 0,
    'total_netto' => 0,
    'total_gross' => 0,
    'total_stok' => 0,
    'total_awal' => 0,
    'total_masuk' => 0,
    'total_keluar' => 0,
    'total_adj' => 0,
    'total_akhir' => 0,
    'total_so' => 0,
    'total_selisih' => 0
];

if ($activeTab === 'home') {
    // Mode Dashboard Home untuk Bea Cukai - Agregasi Data Eksekutif & Chart Realtime
    $dataRows = [];

    // 1. Tahun Dashboard Aktif
    $dashboardYear = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
    if ($dashboardYear < 2000 || $dashboardYear > 2100) {
        $dashboardYear = (int)date('Y');
    }

    $cmpTargetList = [];
    if (!empty($escCmp)) {
        $cmpTargetList = [$escCmp, ''];
    } else {
        $cmpTargetList = [''];
        $qCmpsHome = $koneksi->query("SELECT cmp_id FROM bc_ceisa_company");
        if ($qCmpsHome) {
            while ($ch = $qCmpsHome->fetch_row()) {
                if ($ch[0] !== '') $cmpTargetList[] = $ch[0];
            }
        }
    }
    $cmpAllInHome = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $cmpTargetList)) . "'";
    $cmpInFilter = " AND cmp_id IN ($cmpAllInHome)";
    $homeCovIdx = (!empty($escCmp)) ? "FORCE INDEX (idx_1ab2_cmp_tglp_cov)" : "FORCE INDEX (idx_1ab2_tglp_cov)";
    $homeKpiIdx = "FORCE INDEX (idx_1ab2_cmp_ab_tglp_kpi)";

    $yearSet = [];
    $qMinYr = $koneksi->query("SELECT YEAR(TGL_PROSES) FROM bc_1ab2 FORCE INDEX (idx_1ab2_tglp_cov) WHERE TGL_PROSES IS NOT NULL $cmpInFilter ORDER BY TGL_PROSES ASC LIMIT 1");
    $qMaxYr = $koneksi->query("SELECT YEAR(TGL_PROSES) FROM bc_1ab2 FORCE INDEX (idx_1ab2_tglp_cov) WHERE TGL_PROSES IS NOT NULL $cmpInFilter ORDER BY TGL_PROSES DESC LIMIT 1");
    if ($qMinYr && $qMaxYr && ($rMinY = $qMinYr->fetch_row()) && ($rMaxY = $qMaxYr->fetch_row())) {
        $yStart = max(2000, (int)($rMinY[0] ?? date('Y')));
        $yEnd   = min(2100, (int)($rMaxY[0] ?? date('Y')));
        for ($yrProbe = $yEnd; $yrProbe >= $yStart; $yrProbe--) {
            $qYrP = $koneksi->query("SELECT 1 FROM bc_1ab2 $homeCovIdx WHERE TGL_PROSES BETWEEN '$yrProbe-01-01' AND '$yrProbe-12-31' $cmpInFilter LIMIT 1");
            if ($qYrP && $qYrP->num_rows > 0) {
                $yearSet[$yrProbe] = true;
            }
        }
    }
    $qYrNull = $koneksi->query("SELECT DISTINCT YEAR(TANGGAL_DAFTAR) as yr FROM bc_1ab2 WHERE TGL_PROSES IS NULL AND TANGGAL_DAFTAR IS NOT NULL $cmpInFilter");
    if ($qYrNull) {
        while ($yRow = $qYrNull->fetch_assoc()) {
            if (!empty($yRow['yr'])) {
                $yearSet[(int)$yRow['yr']] = true;
            }
        }
    }
    $availableYears = array_keys($yearSet);
    rsort($availableYears, SORT_NUMERIC);
    if (empty($availableYears)) {
        $availableYears = [(int)date('Y'), (int)date('Y') - 1];
    }
    if (!in_array($dashboardYear, $availableYears)) {
        $dashboardYear = $availableYears[0];
    }

    $qHasNullTgl = $koneksi->query("SELECT 1 FROM bc_1ab2 WHERE TGL_PROSES IS NULL AND TANGGAL_DAFTAR BETWEEN '$dashboardYear-01-01' AND '$dashboardYear-12-31' $cmpInFilter LIMIT 1");
    $hasNullTglYear = ($qHasNullTgl && $qHasNullTgl->num_rows > 0);
    $homeYearCond = $hasNullTglYear
        ? "((TGL_PROSES BETWEEN '$dashboardYear-01-01' AND '$dashboardYear-12-31') OR (TGL_PROSES IS NULL AND TANGGAL_DAFTAR BETWEEN '$dashboardYear-01-01' AND '$dashboardYear-12-31'))"
        : "TGL_PROSES BETWEEN '$dashboardYear-01-01' AND '$dashboardYear-12-31'";
    $homeHint = $hasNullTglYear ? "" : $homeKpiIdx;

    // 2. KPI Pemasukan (1A - Inbound)
    $kpi1A = [
        'count_docs'  => 0,
        'count_items' => 0,
        'total_qty'   => 0,
        'total_nilai' => 0,
        'total_cif'   => 0
    ];
    $q1A = $koneksi->query("SELECT 
        COUNT(DISTINCT NOMOR_DAFTAR) as cnt_doc,
        COUNT(*) as cnt_item,
        COALESCE(SUM(QTY_AKTUAL), 0) as sum_qty,
        COALESCE(SUM(NILAI), 0) as sum_nilai,
        COALESCE(SUM(CIF), 0) as sum_cif
        FROM bc_1ab2 $homeHint
        WHERE AB IN ('A', 'M') 
          AND $homeYearCond $cmpInFilter");
    if ($q1A && $r1A = $q1A->fetch_assoc()) {
        $kpi1A['count_docs']  = (int)$r1A['cnt_doc'];
        $kpi1A['count_items'] = (int)$r1A['cnt_item'];
        $kpi1A['total_qty']   = (float)$r1A['sum_qty'];
        $kpi1A['total_nilai'] = (float)$r1A['sum_nilai'];
        $kpi1A['total_cif']   = (float)$r1A['sum_cif'];
    }

    // 3. KPI Pengeluaran (1B - Outbound)
    $kpi1B = [
        'count_docs'        => 0,
        'count_items'       => 0,
        'total_qty'         => 0,
        'total_nilai'       => 0,
        'total_penyerahan'  => 0
    ];
    $q1B = $koneksi->query("SELECT 
        COUNT(DISTINCT NOMOR_DAFTAR) as cnt_doc,
        COUNT(*) as cnt_item,
        COALESCE(SUM(QTY_AKTUAL), 0) as sum_qty,
        COALESCE(SUM(NILAI), 0) as sum_nilai,
        COALESCE(SUM(HARGA_PENYERAHAN), 0) as sum_penyerahan
        FROM bc_1ab2 $homeHint
        WHERE AB IN ('B', 'K') 
          AND $homeYearCond $cmpInFilter");
    if ($q1B && $r1B = $q1B->fetch_assoc()) {
        $kpi1B['count_docs']        = (int)$r1B['cnt_doc'];
        $kpi1B['count_items']       = (int)$r1B['cnt_item'];
        $kpi1B['total_qty']         = (float)$r1B['sum_qty'];
        $kpi1B['total_nilai']       = (float)$r1B['sum_nilai'];
        $kpi1B['total_penyerahan']  = (float)$r1B['sum_penyerahan'];
    }

    // 4. KPI Posisi WIP (1C - Work in Progress)
    $kpi1C = [
        'total_sku' => 0,
        'total_qty' => 0
    ];
    $q1C = $koneksi->query("SELECT 
        COUNT(DISTINCT KODE_BARANG) as cnt_sku,
        COALESCE(SUM(QTY_AKTUAL), 0) as sum_qty
        FROM bc_1ab2 
        WHERE KLAS IN ('Work In Progress', 'WIP') 
          AND $homeYearCond $cmpInFilter");
    if ($q1C && $r1C = $q1C->fetch_assoc()) {
        $kpi1C['total_sku'] = (int)$r1C['cnt_sku'];
        $kpi1C['total_qty'] = (float)$r1C['sum_qty'];
    }
    if ($kpi1C['total_sku'] === 0) {
        $qWipMat = $koneksi->query("SELECT COUNT(*) as cnt FROM bc_material WHERE KLAS IN ('Work In Progress', 'WIP') $cmpInFilter");
        if ($qWipMat && $rw = $qWipMat->fetch_assoc()) {
            $kpi1C['total_sku'] = (int)$rw['cnt'];
        }
    }

    // 5. KPI Master Data Barang (1D Inventory)
    $kpi1D = [
        'total_materials' => 0,
        'raw_materials'   => 0,
        'finished_goods'  => 0,
        'capital_goods'   => 0,
        'wastes'          => 0,
        'other'           => 0
    ];
    $q1D = $koneksi->query("SELECT KLAS, COUNT(*) as cnt FROM bc_material WHERE 1=1 $cmpInFilter GROUP BY KLAS");
    if ($q1D) {
        while ($r1D = $q1D->fetch_assoc()) {
            $cnt = (int)$r1D['cnt'];
            $kpi1D['total_materials'] += $cnt;
            $kl = strtoupper(trim($r1D['KLAS'] ?? ''));
            if (strpos($kl, 'RAW') !== false || $kl === 'RM' || strpos($kl, 'SAMPLE MATERIAL') !== false || strpos($kl, 'SUPPORTING') !== false || $kl === 'SM' || strpos($kl, 'BAHAN PENOLONG') !== false) {
                $kpi1D['raw_materials'] += $cnt;
            } elseif (strpos($kl, 'FINISHED') !== false || $kl === 'FG' || $kl === 'SAMPLE FG' || $kl === 'CLAIM FG') {
                $kpi1D['finished_goods'] += $cnt;
            } elseif (strpos($kl, 'CAPITAL') !== false || strpos($kl, 'MACHINE') !== false || strpos($kl, 'MOLD') !== false || strpos($kl, 'SPAREPART') !== false || strpos($kl, 'TOOL') !== false || strpos($kl, 'ROBOT') !== false || strpos($kl, 'EQUIPMENT') !== false || $kl === 'CG') {
                $kpi1D['capital_goods'] += $cnt;
            } elseif (strpos($kl, 'WASTE') !== false || strpos($kl, 'SCRAP') !== false) {
                // Dihitung di query khusus Waste ber-riwayat BC 2.5 di bawah agar selaras dengan Laporan 1D Mutasi Scrap
            } else {
                $kpi1D['other'] += $cnt;
            }
        }
    }
    $cmpFilter1DW = !empty($escCmp) ? " AND m.cmp_id IN ('$escCmp', '')" : "";
    $q1DW = $koneksi->query("SELECT COUNT(*) FROM bc_material m WHERE m.KLAS IN ('Wastes', 'Waste', 'Scrap') $cmpFilter1DW AND (EXISTS (SELECT 1 FROM bc_1ab2 b25 WHERE b25.KODE_BARANG = m.KODE_BARANG AND b25.cmp_id IN (m.cmp_id, '') AND b25.BC = '25') OR EXISTS (SELECT 1 FROM bc_issue_dtl wi WHERE wi.kode_barang = m.KODE_BARANG AND wi.cmp_id IN (m.cmp_id, '')))");
    if ($q1DW && $r1DW = $q1DW->fetch_row()) {
        $kpi1D['wastes'] = (int)$r1DW[0];
    }

    // 6. Tren Arus Barang 12 Bulan (Pemasukan vs Pengeluaran)
    $monthlyData = [
        'in_nilai'  => array_fill(1, 12, 0),
        'out_nilai' => array_fill(1, 12, 0),
        'in_qty'    => array_fill(1, 12, 0),
        'out_qty'   => array_fill(1, 12, 0),
        'in_docs'   => array_fill(1, 12, 0),
        'out_docs'  => array_fill(1, 12, 0)
    ];
    $qTrend = $koneksi->query("SELECT 
        MONTH(COALESCE(TGL_PROSES, TANGGAL_DAFTAR)) as bln,
        AB,
        COUNT(DISTINCT NOMOR_DAFTAR) as cnt_doc,
        COALESCE(SUM(QTY_AKTUAL), 0) as sum_qty,
        COALESCE(SUM(NILAI), 0) as sum_nilai
        FROM bc_1ab2 $homeHint
        WHERE AB IN ('A', 'B', 'M', 'K') AND $homeYearCond $cmpInFilter
        GROUP BY bln, AB");
    if ($qTrend) {
        while ($rt = $qTrend->fetch_assoc()) {
            $m = (int)$rt['bln'];
            if ($m >= 1 && $m <= 12) {
                $isMasuk = in_array($rt['AB'], ['A', 'M']);
                if ($isMasuk) {
                    $monthlyData['in_nilai'][$m] += (float)$rt['sum_nilai'];
                    $monthlyData['in_qty'][$m]   += (float)$rt['sum_qty'];
                    $monthlyData['in_docs'][$m]  += (int)$rt['cnt_doc'];
                } else {
                    $monthlyData['out_nilai'][$m] += (float)$rt['sum_nilai'];
                    $monthlyData['out_qty'][$m]   += (float)$rt['sum_qty'];
                    $monthlyData['out_docs'][$m]  += (int)$rt['cnt_doc'];
                }
            }
        }
    }

    // 7. Breakdown Komposisi Dokumen Pabean (Donut Chart)
    $docsBreakdown = [];
    $qDocs = $koneksi->query("SELECT 
        BC,
        AB,
        COUNT(*) as cnt_item,
        COUNT(DISTINCT NOMOR_DAFTAR) as cnt_doc,
        COALESCE(SUM(QTY_AKTUAL), 0) as sum_qty,
        COALESCE(SUM(NILAI), 0) as sum_nilai
        FROM bc_1ab2 $homeHint
        WHERE AB IN ('A', 'B', 'M', 'K') AND $homeYearCond $cmpInFilter
        GROUP BY BC, AB
        ORDER BY sum_nilai DESC");
    if ($qDocs) {
        while ($rd = $qDocs->fetch_assoc()) {
            $bcCode = trim($rd['BC']);
            $isMasuk = in_array($rd['AB'], ['A', 'M']);
            $docDesc = 'BC ' . $bcCode;
            switch ($bcCode) {
                case '23': $docDesc = 'BC 2.3 (Impor)'; break;
                case '40': $docDesc = 'BC 4.0 (TLDDP Masuk)'; break;
                case '27': $docDesc = ($isMasuk) ? 'BC 2.7 (TPB Masuk)' : 'BC 2.7 (TPB Keluar)'; break;
                case '25': $docDesc = 'BC 2.5 (TLDDP Jual)'; break;
                case '30': $docDesc = 'BC 3.0 (Ekspor)'; break;
                case '41': $docDesc = 'BC 4.1 (Subkontrak)'; break;
                case '261': $docDesc = 'BC 2.6.1 (Subkon Masuk)'; break;
                case '262': $docDesc = 'BC 2.6.2 (Subkon Keluar)'; break;
                case '16': $docDesc = 'BC 1.6 (PLB Masuk)'; break;
                case '28': $docDesc = 'BC 2.8 (PLB Keluar)'; break;
                case '33': $docDesc = 'BC 3.3 (PLB Ekspor)'; break;
                case '611': $docDesc = 'PPKEK 6.1.1 (Impor KEK)'; break;
                case '612': $docDesc = 'PPKEK 6.1.2 (Pemasukan KEK)'; break;
                case '613': $docDesc = 'PPKEK 6.1.3 (TLDDP Masuk KEK)'; break;
                case '631': $docDesc = 'PPKEK 6.3.1 (Pengeluaran KEK)'; break;
                default: $docDesc = 'BC ' . $bcCode . ($isMasuk ? ' (Masuk)' : ' (Keluar)'); break;
            }
            $docsBreakdown[] = [
                'bc'         => $bcCode,
                'label'      => $docDesc,
                'ab'         => $rd['AB'],
                'is_inbound' => $isMasuk,
                'cnt_doc'    => (int)$rd['cnt_doc'],
                'cnt_item'   => (int)$rd['cnt_item'],
                'sum_qty'    => (float)$rd['sum_qty'],
                'sum_nilai'  => (float)$rd['sum_nilai']
            ];
        }
    }

    // 8 & 9. Top 5 Dokumen Pemasukan (1A) & Pengeluaran (1B) Terkini (seek MAX TGL_PROSES per cmp_id)
    $fetchHomeRecent = function($abArr) use ($koneksi, $cmpTargetList, $cmpInFilter, $cmpFilter) {
        $abIn = "'" . implode("','", $abArr) . "'";
        $maxDt = null;
        foreach ($cmpTargetList as $cOne) {
            $ecOne = $koneksi->real_escape_string($cOne);
            foreach ($abArr as $abOne) {
                $qM = $koneksi->query("SELECT MAX(TGL_PROSES) FROM bc_1ab2 FORCE INDEX (idx_1ab2_cmp_ab_tglp_kpi) WHERE cmp_id = '$ecOne' AND AB = '$abOne'");
                if ($qM && ($rM = $qM->fetch_row()) && $rM[0]) {
                    if (!$maxDt || $rM[0] > $maxDt) $maxDt = $rM[0];
                }
            }
        }
        $rows = [];
        if ($maxDt) {
            $dtFloor = date('Y-m-d', strtotime($maxDt . ' -7 days'));
            $qFast = $koneksi->query("SELECT 
                BC, NOMOR_DAFTAR, TANGGAL_DAFTAR, TGL_PROSES,
                NO_BUKTI, TGL_BUKTI, NAMA_BS, KODE_BARANG, URAIAN, QTY_AKTUAL, UNIT, NILAI, IFNULL(KURS, 'IDR') as KURS, NOMOR_AJU
                FROM bc_1ab2 FORCE INDEX (idx_1ab2_cmp_ab_tglp_kpi)
                WHERE AB IN ($abIn) AND TGL_PROSES >= '$dtFloor' $cmpInFilter
                ORDER BY TGL_PROSES DESC, NOMOR_DAFTAR DESC, SERI_BARANG ASC
                LIMIT 5");
            if ($qFast) {
                while ($r = $qFast->fetch_assoc()) $rows[] = $r;
            }
        }
        if (count($rows) < 5) {
            $rows = [];
            $qFb = $koneksi->query("SELECT 
                BC, NOMOR_DAFTAR, TANGGAL_DAFTAR, COALESCE(TGL_PROSES, TANGGAL_DAFTAR) as TGL_PROSES,
                NO_BUKTI, TGL_BUKTI, NAMA_BS, KODE_BARANG, URAIAN, QTY_AKTUAL, UNIT, NILAI, IFNULL(KURS, 'IDR') as KURS, NOMOR_AJU
                FROM bc_1ab2
                WHERE AB IN ($abIn) $cmpFilter
                ORDER BY COALESCE(TGL_PROSES, TANGGAL_DAFTAR) DESC, NOMOR_DAFTAR DESC, SERI_BARANG ASC
                LIMIT 5");
            if ($qFb) {
                while ($r = $qFb->fetch_assoc()) $rows[] = $r;
            }
        }
        return $rows;
    };
    $recentInbound  = $fetchHomeRecent(['A', 'M']);
    $recentOutbound = $fetchHomeRecent(['B', 'K']);
} elseif ($activeTab === '1a' || $activeTab === '1b') {
    // -------------------------------------------------------------
    // TAB 1A / 1B: PEMASUKAN & PENGELUARAN BARANG - MUTLAK DARI bc_1ab2 + LOKASI bc_material
    // -------------------------------------------------------------
    $abFlag = ($activeTab === '1a') ? 'A' : 'B';
    $permittedDocs = ($activeTab === '1a') ? $allowedInbound : $allowedOutbound;
    $built1ab = buildIt1abWhereClause($koneksi, [
        'abFlag'             => $abFlag,
        'tgl1'               => $tgl1,
        'tgl2'               => $tgl2,
        'tglType'            => $tgl_type,
        'escCmp'             => $escCmp,
        'deptFilter'         => $dept_filter,
        'bcFilter'           => $bc_filter,
        'permittedDocs'      => $permittedDocs,
        'isAdmin'            => $is_admin,
        'cmpId'              => $cmp_id,
        'klasFilter'         => $klas_filter,
        'subKlas'            => $sub_klas,
        'hasSpecificSubKlas' => $hasSpecificSubKlas,
        'isCapitalGoods'     => $isCapitalGoods,
        'isRawMaterials'     => $isRawMaterials,
        'isFinishedGoods'    => $isFinishedGoods,
        'cgTypes'            => $cgTypes,
        'rmGroupTypes'       => $rmGroupTypes,
        'fgGroupTypes'       => $fgGroupTypes,
        'searchKw'           => $search_kw,
        'docAju'             => $doc_aju,
    ]);
    $lokExpr1ab = $built1ab['lokExpr1ab'];
    $params     = $built1ab['params'];
    $types      = $built1ab['types'];

    $sql = "SELECT b.ID_HEADER ID, b.SERI_BARANG ID_BRG, b.BC JENIS_DOC, b.NOMOR_DAFTAR NO_DOC, b.TANGGAL_DAFTAR TGL_DOC,
                b.NO_BUKTI, b.TGL_BUKTI, b.NAMA_BS NAMA_PENERIMA_BARANG, b.NAMA_BS VENDOR, b.KODE_BARANG, b.URAIAN NAMA_BARANG,
                b.QTY_AKTUAL JUMLAH, b.UNIT SATUAN, b.NILAI, b.POS_TARIF, b.NOMOR_AJU NO_AJU, b.SJ, b.INVOICE, b.FAKTUR, b.NOMOR_PO,
                b.TUJUAN_PENGIRIMAN, b.TUJUAN_PEMASUKAN, ifnull(b.KURS, 'IDR') KODE_VALUTA, b.KLAS,
                $lokExpr1ab AS LOKASI,
                coalesce(b.TGL_PROSES, b.TANGGAL_DAFTAR) TANGGAL_PROSES, b.NETTO, b.CIF,
                b.HARGA_PENYERAHAN, b.GROSS
            FROM bc_1ab2 b
            LEFT JOIN bc_material bm ON bm.cmp_id = b.cmp_id AND bm.KODE_BARANG = b.KODE_BARANG
            WHERE " . $built1ab['where'] . "
            ORDER BY " . (($tgl_type === 'tgl_daftar') ? "b.TANGGAL_DAFTAR" : "b.TGL_PROSES") . " ASC, b.BC ASC, b.NOMOR_DAFTAR ASC, b.NO_BUKTI ASC, b.SERI_BARANG ASC LIMIT 5000";

        $stmt = $koneksi->prepare($sql);
        if ($stmt) {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $dataRows[] = $row;
                $stats['total_qty'] += (float)$row['JUMLAH'];
                $stats['total_nilai'] += (float)$row['NILAI'];
                $stats['total_cif'] += (float)$row['CIF'];
                $stats['total_harga_penyerahan'] += (float)($row['HARGA_PENYERAHAN'] ?? 0);
                $stats['total_netto'] += (float)($row['NETTO'] ?? 0);
                $stats['total_gross'] += (float)($row['GROSS'] ?? 0);
            }
            $stmt->close();
        }
        $stats['total_rows'] = count($dataRows);
} elseif ($activeTab === '1c') {
    // -------------------------------------------------------------
    // TAB 1C: POSISI BARANG DALAM PROSES (WIP)
    // Sesuai d_rpt_1c.srd
    // -------------------------------------------------------------
    $deptSqlWip = buildItDeptSqlCondition($koneksi, $dept_filter, 'LOKASI');
    $cmpInWip = (!empty($escCmp)) ? " AND cmp_id IN ('$escCmp', '')" : "";
    $sqlWip = "SELECT MASTER.KODE_BARANG, MASTER.URAIAN, MASTER.LOKASI, MODEL, MASTER.KODE_SATUAN, coalesce(AWAL.STOK,0) JUMLAH
               FROM (SELECT * FROM bc_material WHERE KLAS = 'Work In Progress'$cmpInWip $deptSqlWip) MASTER
               LEFT JOIN (
                   SELECT kode_barang, unit, sum(stok) stok
                   FROM (
                       SELECT kode_barang, unit, sum(CASE WHEN ab = 'A' THEN QTY_AKTUAL ELSE QTY_AKTUAL * -1 END) stok
                       FROM bc_1ab2
                       WHERE tanggal_daftar BETWEEN CONCAT(SUBSTR(?,1,4), '-01-01') AND ? AND KLAS = 'Work In Progress'$cmpInWip
                       GROUP BY kode_barang, unit
                       UNION ALL
                       SELECT kode_barang, unit, sum(selisih)
                       FROM bc_so a
                       WHERE tgl_so BETWEEN CONCAT(SUBSTR(?,1,4), '-01-01') AND ?$cmpInWip
                       GROUP BY kode_barang, unit
                       UNION ALL
                       SELECT kode_barang, unit, stok_awal
                       FROM bc_so0 a
                       WHERE tahun = substr(?,1,4)$cmpInWip
                   ) sub
                   GROUP BY kode_barang, unit
               ) AWAL ON (MASTER.KODE_BARANG, MASTER.KODE_SATUAN) = (AWAL.KODE_BARANG, AWAL.unit) ";

    $params = [$tgl2, $tgl2, $tgl2, $tgl2, $tgl2];
    $types = "sssss";

    if (!empty($search_kw)) {
        $sqlWip .= " WHERE (MASTER.KODE_BARANG LIKE ? OR MASTER.URAIAN LIKE ? OR MASTER.MODEL LIKE ?) ";
        $kw = "%$search_kw%";
        $params[] = $kw; $params[] = $kw; $params[] = $kw;
        $types .= "sss";
    }

    $stmt = $koneksi->prepare($sqlWip);
    if ($stmt) {
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $dataRows[] = $row;
            $stats['total_qty'] += (float)$row['JUMLAH'];
        }
        $stmt->close();
    }
    $stats['total_rows'] = count($dataRows);
} elseif ($activeTab === '1d') {
    // -------------------------------------------------------------
    // TAB 1D: MUTASI BARANG
    // Sesuai D:\xampp\htdocs\bc3\1d_bb, 1d_bj, 1d_ma, 1d_s\sql.php
    // -------------------------------------------------------------
    // Filter SQL Departemen (LOKASI di bc_material)
    $deptSql = buildItDeptSqlCondition($koneksi, $dept_filter, 'LOKASI');

    // Jika filter Departemen dipilih dan Klas adalah Semua/ALL (%), izinkan lintas semua klasifikasi barang
    if (($dept_filter !== '%' && $dept_filter !== 'ALL') && ($klas_filter === '%' || empty($klas_filter) || $klas_filter === 'ALL')) {
        $klasSql = "1=1";
        $klasVal = 'Semua Klas (Dept: ' . $dept_filter . ')';
    } else {
        $klasVal = (empty($klas_filter) || $klas_filter === '%') ? 'Raw Materials' : $klas_filter;

        // Filter SQL untuk klasifikasi (Mendukung Sub-filter Group RM, Group FG, dan Capital Goods)
        if ($isCapitalGoods) {
            if ($hasSpecificSubKlas) {
                $escSub = $koneksi->real_escape_string($sub_klas);
                $klasSql = "KLAS = '$escSub'";
            } else {
                $quotedCg = "'" . implode("','", array_map(function($v) use ($koneksi) { return $koneksi->real_escape_string($v); }, $cgTypes)) . "', 'Capital Goods', 'CG', 'Office Equipments'";
                $klasSql = "KLAS IN ($quotedCg)";
            }
        } elseif ($isRawMaterials) {
            if ($hasSpecificSubKlas) {
                if (strtolower($sub_klas) === 'supporting material') {
                    $klasSql = "KLAS IN ('Supporting Material', 'Supporting Materials', 'Bahan Penolong')";
                } elseif (strtolower($sub_klas) === 'sample material') {
                    $klasSql = "KLAS IN ('Sample Material', 'Sample Materials')";
                } else {
                    $klasSql = "KLAS IN ('Raw Materials', 'Raw Material')";
                }
            } else {
                $rmAll = array_values(array_unique(array_merge($rmGroupTypes, ['Raw Materials', 'Raw Material', 'RM', 'Sample Material', 'Sample Materials', 'Supporting Material', 'Supporting Materials', 'SM', 'Bahan Penolong'])));
                $quotedRm = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $rmAll)) . "'";
                $klasSql = "KLAS IN ($quotedRm)";
            }
        } elseif ($isFinishedGoods) {
            if ($hasSpecificSubKlas) {
                if (strtolower($sub_klas) === 'finished goods') {
                    $klasSql = "KLAS IN ('Finished Goods', 'Finished Good')";
                } else {
                    $escSub = $koneksi->real_escape_string($sub_klas);
                    $klasSql = "KLAS = '$escSub'";
                }
            } else {
                $fgAll = array_values(array_unique(array_merge($fgGroupTypes, ['Finished Goods', 'Finished Good', 'FG', 'Sample FG', 'Claim FG'])));
                $quotedFg = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $fgAll)) . "'";
                $klasSql = "KLAS IN ($quotedFg)";
            }
        } elseif ($klasVal === 'Work In Progress' || $klasVal === 'WIP' || $klasVal === 'WI') {
            $klasSql = "KLAS IN ('Work In Progress', 'WIP')";
        } elseif ($klasVal === 'Wastes' || $klasVal === 'Waste' || $klasVal === 'W') {
            $klasSql = "KLAS IN ('Wastes', 'Waste', 'Scrap') AND (EXISTS (SELECT 1 FROM bc_1ab2 b25 WHERE b25.KODE_BARANG = bc_material.KODE_BARANG AND (b25.cmp_id = bc_material.cmp_id OR b25.cmp_id = '') AND b25.BC = '25') OR EXISTS (SELECT 1 FROM bc_issue_dtl wi WHERE wi.kode_barang = bc_material.KODE_BARANG AND (wi.cmp_id = bc_material.cmp_id OR wi.cmp_id = '')))";
        } else {
            $escKlas = $koneksi->real_escape_string($klasVal);
            $klasSql = "KLAS = '$escKlas'";
        }
    }

    $as_now = date('Y-m-d');
    $escAwal  = $koneksi->real_escape_string($tgl1);
    $escAkhir = $koneksi->real_escape_string($tgl2);
    $escNow   = $koneksi->real_escape_string($as_now);

    $cmpDetailFilter = (!empty($escCmp)) ? " AND cmp_id IN ('$escCmp', '')" : "";
    $cmpIssueFilter  = (!empty($escCmp)) ? " AND na.cmp_id IN ('$escCmp', '')" : "";
    $yrAwal1d = substr($escAwal, 0, 4);
    $yrNow1d  = substr($escNow, 0, 4);
    $awalJan1 = $yrAwal1d . '-01-01';
    $nowJan1  = $yrNow1d . '-01-01';
    $maxPeriode1d = max($escAwal, $escAkhir);

    if ($yrAwal1d === $yrNow1d) {
        $min1ab2Date = min($awalJan1, $escAwal, $nowJan1);
        $max1ab2Date = max($escAwal, $escAkhir, $escNow);
        $cond1ab2Range = "tgl_proses BETWEEN '$min1ab2Date' AND '$max1ab2Date'";
        $condIssueRange = "ni.tgl BETWEEN '$min1ab2Date' AND '$max1ab2Date'";
        $condSo0Tahun = "tahun = '$yrAwal1d'";
    } elseif ($maxPeriode1d < $nowJan1) {
        $minHist1d = min($awalJan1, $escAwal);
        $cond1ab2Range = "((tgl_proses BETWEEN '$minHist1d' AND '$maxPeriode1d') OR (tgl_proses BETWEEN '$nowJan1' AND '$escNow'))";
        $condIssueRange = "((ni.tgl BETWEEN '$minHist1d' AND '$maxPeriode1d') OR (ni.tgl BETWEEN '$nowJan1' AND '$escNow'))";
        $condSo0Tahun = "tahun IN ('$yrAwal1d', '$yrNow1d')";
    } else {
        $min1ab2Date = min($awalJan1, $escAwal, $nowJan1);
        $max1ab2Date = max($escAwal, $escAkhir, $escNow);
        $cond1ab2Range = "tgl_proses BETWEEN '$min1ab2Date' AND '$max1ab2Date'";
        $condIssueRange = "ni.tgl BETWEEN '$min1ab2Date' AND '$max1ab2Date'";
        $condSo0Tahun = "tahun IN ('$yrAwal1d', '$yrNow1d')";
    }

    $forceIdx1d = (!empty($escCmp)) ? "FORCE INDEX (idx_1ab2_cmp_tglp_cov)" : "FORCE INDEX (idx_1ab2_tglp_cov)";

    $sql1d = "
    SELECT
        MASTER.KODE_BARANG,
        MASTER.URAIAN,
        MASTER.MODEL,
        MASTER.KODE_SATUAN,
        MASTER.KLAS,
        MASTER.LOKASI,
        COALESCE(AGG.STOK, 0) AS STOK,
        COALESCE(AGG.AWAL, 0) AS AWAL,
        COALESCE(AGG.MASUK, 0) AS MASUK,
        COALESCE(AGG.KELUAR, 0) AS KELUAR,
        (COALESCE(AGG.AWAL, 0) + COALESCE(AGG.MASUK, 0) - COALESCE(AGG.KELUAR, 0)) AS AKHIR,
        COALESCE(AGG.ADJ, 0) AS ADJ,
        COALESCE(SO_TBL.SO, 0) AS SO,
        CASE WHEN SO_TBL.kode_barang IS NOT NULL THEN
            (COALESCE(SO_TBL.SO, 0) - (COALESCE(AGG.AWAL, 0) + COALESCE(AGG.MASUK, 0) - COALESCE(AGG.KELUAR, 0)))
        ELSE 0 END AS SELISIH
    FROM (
        SELECT KODE_BARANG, URAIAN, MODEL, KODE_SATUAN, KLAS, LOKASI
        FROM bc_material
        WHERE $klasSql $cmpDetailFilter $deptSql
    ) MASTER
    LEFT JOIN (
        SELECT kode_barang, unit,
               SUM(AWAL) AS AWAL,
               SUM(MASUK) AS MASUK,
               SUM(KELUAR) AS KELUAR,
               SUM(STOK) AS STOK,
               SUM(ADJ) AS ADJ
        FROM (
            SELECT kode_barang, unit,
                SUM(CASE WHEN tgl_proses >= '$awalJan1' AND tgl_proses < '$escAwal' THEN (CASE WHEN ab = 'A' THEN QTY_AKTUAL ELSE -QTY_AKTUAL END) ELSE 0 END) AS AWAL,
                SUM(CASE WHEN tgl_proses BETWEEN '$escAwal' AND '$escAkhir' AND ab = 'A' THEN QTY_AKTUAL ELSE 0 END) AS MASUK,
                SUM(CASE WHEN tgl_proses BETWEEN '$escAwal' AND '$escAkhir' AND ab = 'B' THEN QTY_AKTUAL ELSE 0 END) AS KELUAR,
                SUM(CASE WHEN tgl_proses >= '$nowJan1' AND tgl_proses <= '$escNow' THEN (CASE WHEN ab = 'A' THEN QTY_AKTUAL ELSE -QTY_AKTUAL END) ELSE 0 END) AS STOK,
                SUM(CASE WHEN tgl_proses BETWEEN '$escAwal' AND '$escAkhir' AND bc = 'SPP' THEN (CASE WHEN ab = 'A' THEN qty ELSE -qty END) ELSE 0 END) AS ADJ
            FROM bc_1ab2 $forceIdx1d
            WHERE $cond1ab2Range $cmpDetailFilter
            GROUP BY kode_barang, unit

            UNION ALL

            SELECT kode_barang, unit,
                SUM(CASE WHEN tahun = '$yrAwal1d' THEN stok_awal ELSE 0 END) AS AWAL,
                0 AS MASUK,
                0 AS KELUAR,
                SUM(CASE WHEN tahun = '$yrNow1d' THEN stok_awal ELSE 0 END) AS STOK,
                0 AS ADJ
            FROM bc_so0
            WHERE $condSo0Tahun $cmpDetailFilter
            GROUP BY kode_barang, unit

            UNION ALL

            SELECT na.kode_barang, na.sat AS unit,
                SUM(CASE WHEN ni.tgl >= '$awalJan1' AND ni.tgl < '$escAwal' THEN (CASE WHEN ni.ab = 'A' THEN na.qty ELSE -na.qty END) ELSE 0 END) AS AWAL,
                SUM(CASE WHEN ni.tgl BETWEEN '$escAwal' AND '$escAkhir' AND ni.ab = 'A' THEN na.qty ELSE 0 END) AS MASUK,
                SUM(CASE WHEN ni.tgl BETWEEN '$escAwal' AND '$escAkhir' AND ni.ab = 'B' THEN na.qty ELSE 0 END) AS KELUAR,
                SUM(CASE WHEN ni.tgl >= '$nowJan1' AND ni.tgl <= '$escNow' THEN (CASE WHEN ni.ab = 'A' THEN na.qty ELSE -na.qty END) ELSE 0 END) AS STOK,
                0 AS ADJ
            FROM bc_issue_hdr ni
            INNER JOIN bc_issue_dtl na ON ni.id = na.id_hdr
            WHERE (ni.iscancel IS NULL OR ni.iscancel <> 'Y')
              AND $condIssueRange $cmpIssueFilter
            GROUP BY na.kode_barang, na.sat
        ) u
        GROUP BY kode_barang, unit
    ) AGG ON MASTER.KODE_BARANG = AGG.kode_barang AND MASTER.KODE_SATUAN = AGG.unit
    LEFT JOIN (
        SELECT kode_barang, unit, SUM(AKTUAL) AS SO
        FROM bc_so
        WHERE TGL_SO = '$escAkhir' AND TIPE = 'SO' $cmpDetailFilter
        GROUP BY kode_barang, unit
    ) SO_TBL ON MASTER.KODE_BARANG = SO_TBL.kode_barang AND MASTER.KODE_SATUAN = SO_TBL.unit
    WHERE 1=1 ";

    if (!empty($search_kw)) {
        $escKw = $koneksi->real_escape_string($search_kw);
        $sql1d .= " AND (MASTER.KODE_BARANG LIKE '%$escKw%' OR MASTER.URAIAN LIKE '%$escKw%' OR MASTER.MODEL LIKE '%$escKw%') ";
    }

    if (!$show_all_stok) {
        $sql1d .= " AND (COALESCE(AGG.AWAL, 0) != 0 OR COALESCE(AGG.MASUK, 0) != 0 OR COALESCE(AGG.KELUAR, 0) != 0 OR COALESCE(AGG.STOK, 0) != 0) ";
    }

    $sql1d .= " ORDER BY MASTER.KODE_BARANG ASC ";

    $res = $koneksi->query($sql1d);
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $dataRows[] = $row;
            $stats['total_stok'] += (float)$row['STOK'];
            $stats['total_awal'] += (float)$row['AWAL'];
            $stats['total_masuk'] += (float)$row['MASUK'];
            $stats['total_keluar'] += (float)$row['KELUAR'];
            $stats['total_adj'] += (float)$row['ADJ'];
            $stats['total_akhir'] += (float)$row['AKHIR'];
            $stats['total_so'] += (float)$row['SO'];
            $stats['total_selisih'] += (float)$row['SELISIH'];
        }
    }
} elseif ($activeTab === 'log') {
    // -------------------------------------------------------------
    // TAB 5: LOG PERUBAHAN DATA & UNPOSTING
    // Sesuai w_bc_ceisa_unposting_rpt.srw
    // -------------------------------------------------------------
    $sqlLog = "SELECT r.ROWID, r.NOMOR_AJU, r.BC, r.NAMA_BS, r.TGL_REQ, r.USER_REQ, r.ALASAN, 
               r.STATUS, r.USER_APPV, r.TGL_APPV,
               (SELECT COUNT(*) FROM bc_1ab2_revisi rv WHERE rv.CEK = r.ROWID) AS JUMLAH_REVISI
               FROM bc_ceisa_req_unpost r
               WHERE 1=1 ";
    if (!empty($escCmp)) {
        $sqlLog .= " AND r.cmp_id = '$escCmp' ";
    }
    $params = [];
    $types = "";

    if (!empty($search_kw)) {
        $sqlLog .= " AND (r.NOMOR_AJU LIKE ? OR r.ALASAN LIKE ? OR r.NAMA_BS LIKE ? OR r.USER_REQ LIKE ?) ";
        $kw = "%$search_kw%";
        $params[] = $kw; $params[] = $kw; $params[] = $kw; $params[] = $kw;
        $types .= "ssss";
    }
    $sqlLog .= " ORDER BY r.ROWID DESC LIMIT 500";

    if (!empty($params)) {
        $stmt = $koneksi->prepare($sqlLog);
        if ($stmt) {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $dataRows[] = $row;
            }
            $stmt->close();
        }
    } else {
        $res = $koneksi->query($sqlLog);
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $dataRows[] = $row;
            }
        }
    }
}

$stats['total_rows'] = count($dataRows);
?>
<!DOCTYPE html>
<html lang="id" data-theme="<?= htmlspecialchars($theme) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>IT Inventory - CEISA 4.0 Host to Host</title>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <script src="/assets/sweetalert2.all.min.js"></script>
    <script src="/assets/sweetalert-theme.js"></script>
    <script src="assets/xlsx.bundle.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <style>
        :root, html[data-theme="light"], body[data-theme="light"] {
            --bg-body: #f0f2f5;
            --bg-card: #ffffff;
            --border-card: #e8e8e8;
            --border-table: #e8e8e8;
            --table-head-bg: #fafafa;
            --primary: #1890ff;
            --primary-hover: #40a9ff;
            --text-main: #262626;
            --text-heading: #1f1f1f;
            --text-muted: #8c8c8c;
            --bg-filter: #fafafa;
            --bg-input: #ffffff;
            --border-input: #d9d9d9;
            --row-hover: #f0f7ff;
            --row-selected: #e6f7ff;
            --row-selected-border: #1890ff;
            color-scheme: light;
        }

        html[data-theme="dark"], body[data-theme="dark"] {
            --bg-body: #141414;
            --bg-card: #1f1f1f;
            --border-card: #303030;
            --border-table: #303030;
            --table-head-bg: #1d1d1d;
            --primary: #177ddc;
            --primary-hover: #1890ff;
            --text-main: rgba(255, 255, 255, 0.85);
            --text-heading: #ffffff;
            --text-muted: rgba(255, 255, 255, 0.45);
            --bg-filter: #191919;
            --bg-input: #141414;
            --border-input: #434343;
            --row-hover: #262638;
            --row-selected: #111d2c;
            --row-selected-border: #177ddc;
            color-scheme: dark;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Poppins', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 10.5px;
            line-height: 1.45;
            background: var(--bg-body);
            color: var(--text-main);
            padding: 6px 10px;
            -webkit-font-smoothing: antialiased;
        }

        /* CARD STYLES */
        .ant-card {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 4px;
            margin-bottom: 8px;
            box-shadow: 0 1px 2px rgba(0,0,0,0.03);
            overflow: hidden;
        }
        .ant-card-head {
            min-height: 38px;
            padding: 4px 12px;
            border-bottom: 1px solid var(--border-card);
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: var(--bg-card);
            gap: 8px;
            flex-wrap: wrap;
        }
        .ant-card-head-title {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 11.5px;
            font-weight: 600;
            color: var(--text-heading);
        }
        .ant-card-head-actions {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }
        .ant-card-body {
            padding: 8px 10px;
        }

        /* NAVIGATION TABS */
        .ant-tabs-nav {
            display: flex;
            align-items: center;
            gap: 4px;
            border-bottom: 1px solid var(--border-card);
            background: var(--bg-filter);
            padding: 4px 8px 0 8px;
            margin-bottom: 8px;
            border-radius: 4px 4px 0 0;
            overflow-x: auto;
        }
        .ant-tabs-tab {
            padding: 5px 12px;
            font-size: 10.5px;
            font-weight: 500;
            color: var(--text-muted);
            cursor: pointer;
            border: 1px solid transparent;
            border-bottom: none;
            border-radius: 4px 4px 0 0;
            background: transparent;
            transition: all 0.2s;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            text-decoration: none;
            white-space: nowrap;
        }
        .ant-tabs-tab:hover {
            color: var(--primary);
        }
        .ant-tabs-tab.active {
            background: var(--bg-card);
            color: var(--primary);
            font-weight: 600;
            border-color: var(--border-card);
            border-bottom-color: var(--bg-card);
            margin-bottom: -1px;
        }

        /* BUTTONS */
        .ant-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 4px;
            height: 25px;
            padding: 0 10px;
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
        }

        /* LAPORAN 1A/1B/1C/1D CUSTOM TOOLBAR STYLES */
        .filter-panel-1a {
            background: var(--bg-filter);
            border: 1px solid var(--border-card);
            border-radius: 4px;
            padding: 3px 6px;
            margin-bottom: 4px;
        }
        .filter-toolbar-wrap {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 5px 10px;
            flex-wrap: wrap;
            padding: 5px 8px;
            margin-bottom: 5px;
            overflow: visible;
        }
        .toolbar-left-wrap {
            display: flex;
            align-items: center;
            gap: 5px 8px;
            flex-wrap: wrap;
            flex: 1 1 560px;
            min-width: 0;
        }
        .toolbar-actions-group {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            flex-wrap: wrap;
            margin-left: auto;
            flex-shrink: 0;
        }
        .filter-panel-1a .filter-control {
            height: 21px;
            font-size: 9.5px;
            padding: 1px 4px;
            border: 1px solid var(--border-input);
            border-radius: 3px;
            background: var(--bg-input);
            color: var(--text-main);
            outline: none;
        }
        .filter-panel-1a .filter-control:focus {
            border-color: var(--primary);
        }
        .ant-table thead {
            position: sticky;
            top: 0;
            z-index: 8;
        }
        .ant-table thead tr th {
            background: var(--table-head-bg);
        }
        .ant-table tbody tr.row-selected td {
            background-color: #69c0ff !important;
            color: #000000 !important;
        }
        html[data-theme="dark"] .ant-table tbody tr.row-selected td,
        body[data-theme="dark"] .ant-table tbody tr.row-selected td {
            background-color: #11355c !important;
            color: #ffffff !important;
        }
        /* INNER REPORT HEADER BANNER: Sembunyikan dari layar (hanya untuk Print PDF & Export Excel) */
        .report-header-banner {
            display: none;
        }

        @page {
            size: A4 landscape;
            margin: 4mm;
        }

        @media print {
            @page {
                size: A4 landscape;
                margin: 4mm;
            }
            html, body {
                background: #ffffff !important;
                color: #000000 !important;
                font-family: 'Poppins', -apple-system, BlinkMacSystemFont, Arial, sans-serif !important;
                font-size: 6.2pt !important;
                margin: 0 !important;
                padding: 0 !important;
                width: 100% !important;
                max-width: 100% !important;
                overflow: visible !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            .screen-only-header,
            .ant-tabs-nav,
            .filter-panel-1a,
            .filter-panel,
            .kpi-container,
            .ant-modal-mask,
            #tableFilterInput,
            #rowCountBadge,
            button,
            .ant-btn {
                display: none !important;
            }
            .report-header-banner {
                display: block !important;
                text-align: center !important;
                margin: 0 0 6px 0 !important;
                padding: 0 !important;
            }
            .report-header-banner .banner-title {
                font-size: 11pt !important;
                font-weight: 700 !important;
                color: #000000 !important;
                letter-spacing: 0.2px !important;
                margin-bottom: 2px !important;
            }
            .report-header-banner .banner-sub {
                font-size: 8pt !important;
                font-weight: 600 !important;
                color: #222222 !important;
            }
            .table-scroll,
            .ant-table-wrapper {
                max-height: none !important;
                overflow: visible !important;
                width: 100% !important;
                max-width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
                border: none !important;
            }
            .ant-table {
                width: 100% !important;
                max-width: 100% !important;
                table-layout: auto !important;
                border-collapse: collapse !important;
                font-size: 6.2pt !important;
                page-break-inside: auto !important;
            }
            .ant-table tr {
                page-break-inside: avoid !important;
                page-break-after: auto !important;
            }
            .ant-table thead {
                display: table-header-group !important;
            }
            .ant-table tfoot {
                display: table-footer-group !important;
            }
            .ant-table th, .ant-table td {
                border: 0.5pt solid #333333 !important;
                padding: 2px 2.5px !important;
                font-size: 6.2pt !important;
                line-height: 1.15 !important;
                color: #000000 !important;
                word-break: break-word !important;
                white-space: normal !important;
                box-sizing: border-box !important;
            }
            .ant-table th {
                background: #f0f0f0 !important;
                font-weight: 700 !important;
                text-align: center !important;
            }
            .ant-table td.col-no,
            .ant-table td.col-jenis,
            .ant-table td.col-tgldoc,
            .ant-table td.col-tglbukti,
            .ant-table td.col-ext-netto,
            .ant-table td.col-ext-gross,
            .ant-table td:nth-child(8),
            .ant-table td:nth-child(11),
            .ant-table td:nth-child(12),
            .ant-table td:nth-child(13),
            .ant-table td:nth-child(14),
            .ant-table td:nth-child(15) {
                white-space: nowrap !important;
            }
            .ant-badge {
                border: none !important;
                background: transparent !important;
                color: #000000 !important;
                padding: 0 !important;
                font-size: 6.2pt !important;
                font-weight: normal !important;
            }
        }
        /* FILTER PANEL */
        .filter-panel {
            display: flex;
            padding: 8px 10px;
            margin-bottom: 8px;
            gap: 8px;
            align-items: flex-end;
            background: var(--bg-filter);
            border: 1px solid var(--border-card);
            border-radius: 4px;
            flex-wrap: wrap;
        }
        .filter-col {
            display: flex;
            flex-direction: column;
            gap: 3px;
        }
        .filter-col label {
            font-size: 9px;
            font-weight: 600;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        .filter-control {
            padding: 2px 8px;
            height: 25px;
            font-size: 10.5px;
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

        /* KPI CHIPS */
        .kpi-container {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
            margin-bottom: 8px;
        }
        .kpi-chip {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 3px;
            padding: 3px 8px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 10px;
        }
        .kpi-label {
            color: var(--text-muted);
            font-weight: 500;
            font-size: 9px;
            text-transform: uppercase;
        }
        .kpi-val {
            font-weight: 700;
            color: var(--text-heading);
        }

        /* TABLE WRAPPER */
        .ant-table-wrapper {
            width: 100%;
            border: 1px solid var(--border-table);
            border-radius: 4px;
            background: var(--bg-card);
            overflow: hidden;
        }
        .table-scroll {
            width: 100%;
            max-height: calc(100vh - 120px);
            min-height: 420px;
            overflow: auto;
        }
        .ant-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            font-size: 9.5px;
        }
        .ant-table th {
            background: var(--table-head-bg);
            color: var(--text-heading);
            font-weight: 600;
            padding: 4px 6px;
            text-align: left;
            border-bottom: 1px solid var(--border-table);
            border-right: 1px solid var(--border-table);
            white-space: nowrap;
            position: relative;
        }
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
        .ant-table th.sortable-th {
            cursor: pointer;
            user-select: none;
            transition: background 0.15s, color 0.15s;
        }
        .ant-table th.sortable-th:hover {
            background: var(--row-hover);
            color: var(--primary);
        }
        .ant-table th.sortable-th .sort-icon {
            display: inline-block;
            margin-left: 4px;
            font-size: 11px;
        }
        .ant-table td {
            padding: 2.5px 6px;
            border-bottom: 1px solid var(--border-table);
            border-right: 1px solid var(--border-table);
            white-space: nowrap;
            color: var(--text-main);
            font-size: 9.5px;
        }
        .ant-table td.col-wrap-text {
            white-space: normal !important;
            word-break: break-word;
            overflow-wrap: anywhere;
            line-height: 1.28;
            vertical-align: middle;
        }
        .ant-table td.col-1d-kode {
            width: 95px;
            min-width: 65px;
            max-width: 120px;
        }
        .ant-table td.col-1d-nama {
            width: 190px;
            min-width: 95px;
            max-width: 230px;
        }
        .ant-table td[rowspan] {
            vertical-align: top !important;
            background: var(--bg-card);
        }
        .ant-table td[rowspan] .grp-sticky-inner {
            position: sticky;
            top: calc(var(--it-thead-h, 48px) + 3px);
        }
        .ant-table td.col-nobukti {
            max-width: 170px;
            font-family: monospace;
            font-weight: 500;
            line-height: 1.35 !important;
        }
        .ant-table td.col-nobukti .grp-sticky-inner {
            max-width: 160px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .ant-table td.col-partner {
            max-width: 200px;
            line-height: 1.35 !important;
        }
        .ant-table td.col-partner .grp-sticky-inner {
            white-space: normal;
            word-break: break-word;
            overflow-wrap: anywhere;
        }
        .ant-table tbody tr:hover td {
            background: var(--row-hover);
        }
        .ant-table td.num-zero, .ant-table th.num-zero, .num-zero {
            color: #cfd5dd !important;
            font-weight: 400 !important;
        }
        html[data-theme="dark"] .ant-table td.num-zero,
        html[data-theme="dark"] .ant-table th.num-zero,
        html[data-theme="dark"] .num-zero,
        body[data-theme="dark"] .ant-table td.num-zero,
        body[data-theme="dark"] .ant-table th.num-zero,
        body[data-theme="dark"] .num-zero {
            color: rgba(255, 255, 255, 0.24) !important;
        }
        .ant-table td.num-zero a {
            color: inherit !important;
        }
        .ant-table tfoot th, .ant-table tfoot td {
            position: sticky;
            bottom: 0;
            background: var(--table-head-bg);
            font-weight: 700;
            border-top: 2px solid var(--border-table);
            padding: 5px 8px;
            z-index: 2;
        }

        /* BADGES */
        .ant-badge {
            display: inline-block;
            padding: 1px 6px;
            border-radius: 3px;
            font-size: 9px;
            font-weight: 600;
            text-align: center;
        }
        .ant-badge-blue { background: #e6f7ff; color: #1890ff; border: 1px solid #91d5ff; }
        .ant-badge-green { background: #f6ffed; color: #52c41a; border: 1px solid #b7eb8f; }
        .ant-badge-gold { background: #fffbe6; color: #faad14; border: 1px solid #ffe58f; }
        .ant-badge-red { background: #fff1f0; color: #f5222d; border: 1px solid #ffa39e; }
        .ant-badge-purple { background: #f9f0ff; color: #722ed1; border: 1px solid #d3adf7; }

        /* MODAL */
        .ant-modal-mask {
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.5);
            z-index: 1000;
            display: none;
            align-items: center;
            justify-content: center;
        }
        .ant-modal {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 4px;
            width: 85%;
            max-width: 950px;
            max-height: 85vh;
            display: flex;
            flex-direction: column;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
            overflow: hidden;
        }
        .ant-modal-header {
            padding: 8px 14px;
            border-bottom: 1px solid var(--border-card);
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-weight: 600;
            font-size: 11.5px;
            background: var(--bg-card);
        }
        .ant-modal-body {
            padding: 12px;
            overflow-y: auto;
            flex: 1;
        }
        .ant-modal-footer {
            padding: 8px 14px;
            border-top: 1px solid var(--border-card);
            display: flex;
            justify-content: flex-end;
            gap: 8px;
            background: var(--bg-filter);
        }

        /* REKAP DOKUMEN POPUP 1A/1B */
        .rekap-bc-grid {
            display: flex;
            flex-wrap: wrap;
            gap: 7px;
            margin-bottom: 10px;
        }
        .rekap-bc-card {
            flex: 1 1 150px;
            max-width: 225px;
            min-width: 140px;
            background: var(--bg-filter);
            border: 1px solid var(--border-card);
            border-radius: 5px;
            padding: 7px 10px;
            cursor: pointer;
            transition: all 0.15s ease;
            text-align: left;
            position: relative;
        }
        .rekap-bc-card:hover {
            border-color: var(--primary);
            background: var(--row-hover);
            transform: translateY(-1px);
            box-shadow: 0 2px 8px rgba(24,144,255,0.14);
        }
        .rekap-bc-card.active {
            border-color: #722ed1;
            background: rgba(114,46,209,0.09);
            box-shadow: 0 0 0 1px rgba(114,46,209,0.28);
        }
        .rekap-bc-card-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 6px;
            margin-bottom: 3px;
        }
        .rekap-bc-card-title {
            font-size: 10.5px;
            font-weight: 700;
            color: var(--text-heading);
        }
        .rekap-bc-card-dok {
            font-size: 10px;
            font-weight: 700;
            color: #722ed1;
            background: rgba(114,46,209,0.12);
            padding: 1px 6px;
            border-radius: 9px;
            white-space: nowrap;
        }
        .rekap-bc-card-meta {
            font-size: 9px;
            color: var(--text-muted);
            display: flex;
            justify-content: space-between;
            gap: 6px;
        }
        .rekap-bc-card-idr {
            font-size: 9.5px;
            font-weight: 600;
            color: #52c41a;
            margin-top: 2px;
        }
        #rekapDokumenTable tbody tr.rekap-doc-row {
            cursor: pointer;
            transition: background 0.12s ease;
        }
        #rekapDokumenTable tbody tr.rekap-doc-row:hover td {
            background: var(--row-hover) !important;
        }
        #rekapDokumenTable tbody tr.rekap-doc-row.active td {
            background: rgba(114,46,209,0.11) !important;
        }

        /* =========================================================
           BEA CUKAI HOME DASHBOARD CONCEPT (PER-6/BC/2023) - COMPACT
           ========================================================= */
        .bc-home-container {
            padding: 12px 16px;
        }
        .bc-banner-card {
            background: var(--bg-filter);
            border: 1px solid var(--border-card);
            border-radius: 6px;
            padding: 10px 14px;
            margin-bottom: 12px;
        }
        .bc-banner-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }
        .bc-banner-left {
            display: flex;
            flex-direction: column;
            gap: 3px;
        }
        .bc-banner-title-line {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .bc-banner-badge {
            background: #e6f7ff;
            color: #096dd9;
            border: 1px solid #91d5ff;
            padding: 1px 7px;
            border-radius: 3px;
            font-size: 9.5px;
            font-weight: 700;
            letter-spacing: 0.5px;
        }
        body[data-theme="dark"] .bc-banner-badge {
            background: #111d2c;
            color: #177ddc;
            border-color: #153450;
        }
        .bc-banner-title {
            font-size: 14px;
            font-weight: 700;
            color: var(--text-heading);
            letter-spacing: -0.2px;
        }
        .bc-banner-divider {
            color: var(--text-muted);
            font-size: 12px;
        }
        .bc-company-name {
            font-size: 13.5px;
            font-weight: 800;
            color: var(--primary);
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        .bc-compliance-desc {
            font-size: 11px;
            color: var(--text-muted);
            line-height: 1.4;
        }
        .bc-reg-btn {
            padding: 4px 10px;
            font-size: 10.5px;
            font-weight: 600;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            color: var(--primary);
            border-radius: 4px;
            transition: all 0.2s;
            white-space: nowrap;
        }
        .bc-reg-btn:hover {
            border-color: var(--primary);
            background: rgba(24, 144, 255, 0.08);
            color: var(--primary);
        }
        .bc-reg-split {
            position: relative;
            display: inline-flex;
            align-items: stretch;
            height: 24px;
            border: 1px solid var(--border-card);
            border-radius: 4px;
            background: var(--bg-card);
        }
        .bc-reg-split-btn {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 0 8px;
            font-size: 10.5px;
            font-weight: 600;
            text-decoration: none;
            color: var(--primary);
            background: transparent;
            border: none;
            cursor: pointer;
            white-space: nowrap;
            transition: background 0.15s ease;
        }
        .bc-reg-split-btn:hover {
            background: rgba(24, 144, 255, 0.08);
            color: var(--primary);
        }
        .bc-reg-split-sep {
            width: 1px;
            background: var(--border-card);
        }
        .bc-reg-dropdown {
            display: none;
            position: absolute;
            top: calc(100% + 4px);
            right: 0;
            min-width: 220px;
            background: var(--bg-card, #ffffff);
            border: 1px solid var(--border-card, #d9d9d9);
            border-radius: 6px;
            box-shadow: 0 6px 18px rgba(15, 23, 42, 0.14);
            padding: 5px;
            z-index: 999;
        }
        .bc-reg-dropdown.open {
            display: block;
        }
        .bc-reg-drop-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            padding: 5px 7px;
            border-radius: 4px;
            font-size: 10.5px;
            color: var(--text-main, #1f2937);
        }
        .bc-reg-drop-row:hover {
            background: rgba(24, 144, 255, 0.06);
        }
        .bc-reg-drop-actions {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            flex-shrink: 0;
        }
        .bc-reg-drop-link {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            padding: 2px 6px;
            border-radius: 3px;
            border: 1px solid var(--border-card, #d9d9d9);
            color: var(--primary, #1890ff);
            text-decoration: none;
            font-size: 9.5px;
            font-weight: 600;
            background: transparent;
        }
        .bc-reg-drop-link:hover {
            border-color: var(--primary, #1890ff);
            background: rgba(24, 144, 255, 0.1);
        }
        body[data-theme="dark"] .bc-reg-dropdown {
            background: #1f1f1f;
            border-color: #303030;
            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.45);
        }
        .bc-instruction-text {
            margin-top: 8px;
            padding-top: 6px;
            border-top: 1px dashed var(--border-card);
            font-size: 11px;
            font-weight: 600;
            color: var(--text-main);
            display: flex;
            align-items: center;
            gap: 6px;
        }

        /* TILES GRID */
        .bc-tiles-grid {
            display: grid;
            grid-template-columns: repeat(7, 1fr);
            gap: 10px;
            margin-top: 8px;
            margin-bottom: 12px;
        }
        @media (max-width: 1199px) {
            .bc-tiles-grid {
                grid-template-columns: repeat(4, 1fr);
            }
        }
        @media (max-width: 680px) {
            .bc-tiles-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }
        .bc-tile-card {
            display: flex;
            flex-direction: column;
            text-decoration: none;
            border-radius: 6px;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.06);
            transition: all 0.2s ease;
            border: 1px solid var(--border-card);
        }
        .bc-tile-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0,0,0,0.12);
            border-color: var(--primary);
        }
        .tile-icon-box {
            padding: 8px 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            color: #ffffff;
        }
        .tile-icon {
            font-size: 20px;
            line-height: 1;
        }
        .tile-code {
            font-size: 14px;
            font-weight: 800;
            letter-spacing: 0.3px;
        }
        .tile-footer {
            background: var(--bg-card);
            color: var(--text-heading);
            padding: 6px 6px;
            text-align: center;
            font-size: 11px;
            font-weight: 700;
            border-top: 1px solid var(--border-card);
            transition: background 0.2s;
            min-height: 32px;
            display: flex;
            align-items: center;
            justify-content: center;
            line-height: 1.25;
        }
        body[data-theme="dark"] .tile-footer {
            background: #1f1f1f;
            color: rgba(255,255,255,0.9);
            border-top: 1px solid #303030;
        }

        /* Tile Color Schemes Matching User Concept */
        .tile-blue .tile-icon-box { background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%); }
        .tile-green .tile-icon-box { background: linear-gradient(135deg, #10b981 0%, #059669 100%); }
        .tile-red .tile-icon-box { background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%); }
        .tile-lime .tile-icon-box { background: linear-gradient(135deg, #84cc16 0%, #65a30d 100%); }
        .tile-purple .tile-icon-box { background: linear-gradient(135deg, #8b5cf6 0%, #7c3aed 100%); }
        .tile-cyan .tile-icon-box { background: linear-gradient(135deg, #06b6d4 0%, #0891b2 100%); }
        .tile-gold .tile-icon-box { background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%); }

        .bc-home-footer {
            margin-top: 14px;
            padding-top: 10px;
            border-top: 1px solid var(--border-card);
            font-size: 10.5px;
            color: var(--text-muted);
            text-align: center;
        }

        /* EXECUTIVE KPI CARDS GRID */
        .bc-kpi-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 10px;
            margin-bottom: 12px;
        }
        .bc-kpi-card {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 6px;
            padding: 10px 12px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            position: relative;
            box-shadow: 0 1px 3px rgba(0,0,0,0.04);
            transition: all 0.2s ease;
            overflow: hidden;
        }
        .bc-kpi-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0,0,0,0.08);
            border-color: var(--primary);
        }
        .bc-kpi-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 4px;
            height: 100%;
        }
        .bc-kpi-card.kpi-inbound::before { background: #0284c7; }
        .bc-kpi-card.kpi-outbound::before { background: #10b981; }
        .bc-kpi-card.kpi-wip::before { background: #ef4444; }
        .bc-kpi-card.kpi-master::before { background: #8b5cf6; }

        .bc-kpi-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 4px;
        }
        .bc-kpi-title {
            font-size: 10px;
            font-weight: 700;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.4px;
            display: flex;
            align-items: center;
            gap: 5px;
        }
        .bc-kpi-badge {
            font-size: 9px;
            font-weight: 700;
            padding: 1px 6px;
            border-radius: 3px;
        }
        .badge-blue { background: rgba(2, 132, 199, 0.12); color: #0284c7; }
        .badge-green { background: rgba(16, 185, 129, 0.12); color: #10b981; }
        .badge-red { background: rgba(239, 68, 68, 0.12); color: #ef4444; }
        .badge-purple { background: rgba(139, 92, 246, 0.12); color: #8b5cf6; }

        .bc-kpi-value {
            font-size: 19px;
            font-weight: 800;
            color: var(--text-heading);
            letter-spacing: -0.3px;
            line-height: 1.2;
            margin-bottom: 4px;
        }
        .bc-kpi-value small {
            font-size: 10.5px;
            font-weight: 500;
            color: var(--text-muted);
            margin-left: 3px;
        }
        .bc-kpi-details {
            display: flex;
            flex-direction: column;
            gap: 3px;
            padding-top: 5px;
            border-top: 1px dashed var(--border-card);
            font-size: 9.5px;
            color: var(--text-main);
        }
        .bc-kpi-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .bc-kpi-link {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 9.5px;
            font-weight: 600;
            color: var(--primary);
            text-decoration: none;
            margin-top: 6px;
            padding-top: 4px;
            transition: color 0.2s;
        }
        .bc-kpi-link:hover {
            color: var(--primary-hover);
            text-decoration: underline;
        }

        /* CHARTS SECTION */
        .bc-charts-grid {
            display: grid;
            grid-template-columns: 1.45fr 1fr;
            gap: 10px;
            margin-bottom: 12px;
        }
        .bc-chart-box {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 6px;
            padding: 10px 12px;
            display: flex;
            flex-direction: column;
            box-shadow: 0 1px 3px rgba(0,0,0,0.04);
        }
        .bc-chart-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 8px;
            padding-bottom: 6px;
            border-bottom: 1px solid var(--border-card);
            flex-wrap: wrap;
            gap: 6px;
        }
        .bc-chart-title {
            font-size: 11px;
            font-weight: 700;
            color: var(--text-heading);
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .bc-metric-btn-group {
            display: inline-flex;
            border: 1px solid var(--border-input);
            border-radius: 4px;
            overflow: hidden;
        }
        .bc-metric-btn {
            background: var(--bg-card);
            border: none;
            border-right: 1px solid var(--border-input);
            padding: 2px 7px;
            font-size: 9px;
            font-weight: 600;
            color: var(--text-muted);
            cursor: pointer;
            transition: all 0.2s;
        }
        .bc-metric-btn:last-child {
            border-right: none;
        }
        .bc-metric-btn.active {
            background: var(--primary);
            color: #fff;
        }
        .bc-chart-body {
            position: relative;
            flex: 1;
            min-height: 220px;
        }

        /* TABLES & FEEDS SECTION */
        .bc-tables-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin-bottom: 12px;
        }
        .bc-table-box {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 6px;
            padding: 10px 12px;
            display: flex;
            flex-direction: column;
            box-shadow: 0 1px 3px rgba(0,0,0,0.04);
        }
        .bc-feed-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 9.5px;
            margin-top: 4px;
        }
        .bc-feed-table th {
            background: var(--table-head-bg);
            padding: 4px 6px;
            border: 1px solid var(--border-table);
            font-size: 9px;
            font-weight: 600;
            text-align: left;
            color: var(--text-heading);
        }
        .bc-feed-table td {
            padding: 4px 6px;
            border: 1px solid var(--border-table);
            color: var(--text-main);
        }
        .bc-feed-table tr:hover td {
            background: var(--row-hover);
        }

        /* COMPLIANCE CHECKLIST BAR */
        .bc-compliance-bar {
            background: var(--bg-filter);
            border: 1px solid var(--border-card);
            border-radius: 6px;
            padding: 10px 12px;
            margin-bottom: 10px;
        }
        .bc-compliance-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 8px;
            margin-top: 6px;
        }
        .bc-compliance-item {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 4px;
            padding: 6px 8px;
            display: flex;
            align-items: flex-start;
            gap: 6px;
        }
        .bc-check-icon {
            color: #52c41a;
            font-size: 13px;
            margin-top: 1px;
            flex-shrink: 0;
        }
        .bc-compliance-text strong {
            display: block;
            font-size: 9.5px;
            color: var(--text-heading);
            margin-bottom: 2px;
        }
        .bc-compliance-text span {
            font-size: 8.5px;
            color: var(--text-muted);
            line-height: 1.3;
            display: block;
        }

        @media (max-width: 1100px) {
            .bc-kpi-grid { grid-template-columns: repeat(2, 1fr); }
            .bc-charts-grid { grid-template-columns: 1fr; }
            .bc-tables-grid { grid-template-columns: 1fr; }
            .bc-compliance-grid { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 640px) {
            .bc-kpi-grid { grid-template-columns: 1fr; }
            .bc-compliance-grid { grid-template-columns: 1fr; }
        }

        /* SORTABLE TABLE HEADERS */
        th.sortable-th {
            cursor: pointer;
            user-select: none;
            position: relative;
            transition: background 0.2s, color 0.2s;
        }
        th.sortable-th:hover {
            background: var(--row-hover) !important;
            color: var(--primary) !important;
        }
        th.sortable-th::after,
        #mainDataTable thead th::after {
            content: none !important;
        }
        .sort-icon {
            display: none !important;
        }

        /* POWERBUILDER 1D CONTEXT MENU & ADMIN TOOLS */
        .pb-context-menu {
            position: absolute;
            z-index: 99999;
            background: var(--bg-card, #ffffff);
            border: 1px solid var(--border-card, #d9d9d9);
            border-radius: 4px;
            box-shadow: 0 6px 18px rgba(0,0,0,0.18);
            padding: 4px 0;
            min-width: 200px;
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
            border-bottom: 1px solid var(--border-card, #f0f0f0);
            margin-bottom: 2px;
            letter-spacing: 0.3px;
        }
        .pb-context-menu-item {
            padding: 6px 14px;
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
            background: var(--border-card, #f0f0f0);
            margin: 4px 0;
        }
        tr.row-stok-minus {
            background: rgba(255, 77, 79, 0.05);
        }
        tr.row-stok-minus:hover {
            background: rgba(255, 77, 79, 0.12) !important;
        }
        /* Compact cell helpers (hindari inline style berulang pada ribuan baris 1D) */
        .ant-table td.c-c { text-align: center; }
        .ant-table td.c-r { text-align: right; }
        .ant-table td.c-muted { color: var(--text-muted); }
        .ant-table td.c-code { font-family: monospace; font-weight: 600; color: var(--primary); }
        .ant-table td.c-b { font-weight: 600; }
        .ant-table td.c-ptr { cursor: pointer; }
        .ant-table td.c-in { font-weight: 600; color: #52c41a; }
        .ant-table td.c-out { font-weight: 600; color: #f5222d; }
        .ant-table td.c-in a, .ant-table td.c-out a, .ant-table td.js-mut-in a, .ant-table td.js-mut-out a { text-decoration: none; color: inherit; }
        .ant-table td.c-end { font-weight: 700; color: #1890ff; }
        .ant-table td.c-end-neg { font-weight: 700; color: #f5222d; }
        .ant-table td.c-so-warn { font-weight: 700; color: #faad14; }
        .ant-table td.c-so-ok { font-weight: 700; color: #52c41a; }
        /* LOADER TARIK DATA IT INVENTORY */
        #itInvLoaderOverlay {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.38);
            backdrop-filter: blur(2px);
            z-index: 99999;
            display: none;
            align-items: center;
            justify-content: center;
        }
        #itInvLoaderOverlay.active {
            display: flex;
        }
        .it-inv-loader-box {
            background: var(--bg-card, #ffffff);
            border: 1px solid var(--border-card, #e2e8f0);
            border-radius: 10px;
            padding: 18px 26px;
            min-width: 280px;
            max-width: 90vw;
            box-shadow: 0 12px 32px rgba(15, 23, 42, 0.22);
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 10px;
            text-align: center;
        }
        .it-inv-loader-spinner {
            width: 34px;
            height: 34px;
            border: 3.5px solid #e2e8f0;
            border-top-color: #1890ff;
            border-radius: 50%;
            animation: itInvSpin 0.75s linear infinite;
        }
        @keyframes itInvSpin {
            to { transform: rotate(360deg); }
        }
        .it-inv-loader-title {
            font-size: 12.5px;
            font-weight: 700;
            color: var(--text-heading, #0f172a);
        }
        .it-inv-loader-sub {
            font-size: 10.5px;
            color: var(--text-muted, #64748b);
        }
    </style>
    <script src="assets/it_inventory_i18n.js?v=<?= @filemtime(__DIR__ . '/assets/it_inventory_i18n.js') ?: '1' ?>"></script>
</head>
<body data-theme="<?= htmlspecialchars($theme) ?>">
<div id="itInvLoaderOverlay" role="status" aria-live="polite">
    <div class="it-inv-loader-box">
        <div class="it-inv-loader-spinner"></div>
        <div class="it-inv-loader-title" id="itInvLoaderTitle" data-i18n="loader_title">Menarik Data IT Inventory...</div>
        <div class="it-inv-loader-sub" id="itInvLoaderSub" data-i18n="loader_sub">Memproses data transaksi &amp; saldo stok dari database, mohon tunggu.</div>
    </div>
</div>

<?php if ($is_inv === 0): ?>
<div style="padding:40px 20px; text-align:center;">
    <div style="max-width:480px; margin:0 auto; background:var(--bg-card); border:1px solid var(--border-card); border-radius:6px; padding:28px 24px; box-shadow:0 2px 8px rgba(0,0,0,0.05);">
        <div style="font-size:32px; margin-bottom:10px;">📦</div>
        <div style="font-size:13px; font-weight:700; color:var(--text-heading); margin-bottom:6px;" data-i18n="mod_inactive_title">Modul IT Inventory Non-Aktif</div>
        <div style="font-size:11px; color:var(--text-muted); line-height:1.5; margin-bottom:14px;" data-i18n="mod_inactive_desc">
            Fitur IT Inventory sedang dinonaktifkan untuk perusahaan ini. Untuk mengaktifkannya, silakan ubah status IT Inventory menjadi <strong>Aktif</strong> pada menu <em>Kelola Perusahaan</em>.
        </div>
    </div>
</div>
</body>
</html>
<?php exit; endif; ?>

<div class="ant-card">
    <!-- TOP TABS NAVIGATION -->
    <div class="ant-tabs-nav">
        <a href="?tab=home&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>&dec_mode=<?= urlencode($dec_mode) ?>" class="ant-tabs-tab <?= $activeTab === 'home' ? 'active' : '' ?>">
            <i class="fa-solid fa-house" style="margin-right:4px;"></i> <span data-i18n="tab_home">Dashboard Home</span>
        </a>
        <a href="?tab=1a&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>&dec_mode=<?= urlencode($dec_mode) ?>&tgl_type=<?= urlencode($tgl_type) ?>" class="ant-tabs-tab <?= $activeTab === '1a' ? 'active' : '' ?>">
            <i class="fa-solid fa-box-archive" style="margin-right:4px;"></i> <span data-i18n="tab_1a">1A - Pemasukan Barang</span>
        </a>
        <a href="?tab=1b&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>&dec_mode=<?= urlencode($dec_mode) ?>&tgl_type=<?= urlencode($tgl_type) ?>" class="ant-tabs-tab <?= $activeTab === '1b' ? 'active' : '' ?>">
            <i class="fa-solid fa-dolly" style="margin-right:4px;"></i> <span data-i18n="tab_1b">1B - Pengeluaran Barang</span>
        </a>
        <a href="?tab=1c&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>&dec_mode=<?= urlencode($dec_mode) ?>" class="ant-tabs-tab <?= $activeTab === '1c' ? 'active' : '' ?>">
            <i class="fa-solid fa-gears" style="margin-right:4px;"></i> <span data-i18n="tab_1c">1C - Posisi WIP</span>
        </a>
        <a href="?tab=1d&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>&dec_mode=<?= urlencode($dec_mode) ?>&reg_ver=<?= urlencode($mutasi_reg_ver) ?>" class="ant-tabs-tab <?= $activeTab === '1d' ? 'active' : '' ?>">
            <i class="fa-solid fa-arrows-rotate" style="margin-right:4px;"></i> <span data-i18n="tab_1d">1D - Mutasi Barang</span>
        </a>
        <a href="?tab=log&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>&dec_mode=<?= urlencode($dec_mode) ?>" class="ant-tabs-tab <?= $activeTab === 'log' ? 'active' : '' ?>">
            <i class="fa-solid fa-clock-rotate-left" style="margin-right:4px;"></i> <span data-i18n="tab_log">Log Perubahan Data</span>
        </a>
    </div>
    <?php if ($activeTab === 'home'): ?>
    <!-- ============================================================== -->
    <!-- DASHBOARD HOME CONCEPT KHUSUS PEJABAT BEA CUKAI & IT INVENTORY -->
    <!-- Sesuai Referensi Gambar PER-6/BC/2023 Tata Laksana Kawasan Berikat -->
    <!-- ============================================================== -->
    <div class="bc-home-container">
        <!-- COMPACT BANNER WITH YEAR FILTER -->
        <div class="bc-banner-card">
            <div class="bc-banner-header">
                <div class="bc-banner-left">
                    <div class="bc-banner-title-line">
                        <span class="bc-banner-badge">IT INVENTORY</span>
                        <span class="bc-banner-title" data-i18n="home_banner_title">Bea Cukai IT Inventory Report</span>
                        <span class="bc-banner-divider">&bull;</span>
                        <span class="bc-company-name"><?= htmlspecialchars($cmp_name) ?></span>
                    </div>
                    <div class="bc-compliance-desc" data-i18n="home_compliance_desc">
                        Guna memenuhi ketentuan Peraturan Direktur Jenderal Bea Dan Cukai Nomor 
                        <strong style="color:var(--primary); font-weight:700;">PER-6/BC/2023</strong> / <strong style="color:var(--primary); font-weight:700;">PER-02/BC/2019</strong> 
                        Tentang Tata Laksana Kawasan Berikat dan Tempat Penimbunan Berikat.
                    </div>
                </div>
                <div class="bc-banner-right" style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <form method="GET" action="it_inventory.php" id="formYearFilter" style="display:flex; align-items:center; gap:6px;">
                        <input type="hidden" name="tab" value="home">
                        <input type="hidden" name="theme" value="<?= htmlspecialchars($theme) ?>">
                        <input type="hidden" name="cmp_id" value="<?= htmlspecialchars($cmp_id) ?>">
                        <span style="font-size:10px; font-weight:600; color:var(--text-muted);"><i class="fa-regular fa-calendar"></i> <span data-i18n="lbl_year">Tahun:</span></span>
                        <select name="year" onchange="this.form.submit()" style="font-size:10.5px; height:24px; padding:0 8px; border-radius:4px; border:1px solid var(--border-input); background:var(--bg-input); color:var(--text-main); font-weight:700; cursor:pointer;">
                            <?php foreach ($availableYears as $yr): ?>
                                <option value="<?= $yr ?>" <?= ($dashboardYear === $yr) ? 'selected' : '' ?>><?= $yr ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="bc-reg-btn" style="height:24px; padding:0 8px; cursor:pointer;" title="Muat ulang data tahun <?= $dashboardYear ?>">
                            <i class="fa-solid fa-arrows-rotate"></i> <span data-i18n="btn_refresh">Refresh</span>
                        </button>
                    </form>
                    <div class="bc-reg-split" id="regPdfSplit">
                        <a id="btnViewRegulation" href="assets/regulasi/PER_6_BC_2023.pdf" target="_blank" rel="noopener noreferrer" class="bc-reg-split-btn" title="Buka PDF PER-6/BC/2023 (Bahasa Indonesia)" data-i18n="btn_read_reg" data-i18n-title="reg_open_title">
                            <i class="fa-regular fa-file-pdf"></i> Lihat Peraturan
                        </a>
                        <span class="bc-reg-split-sep"></span>
                        <a id="btnDownloadRegulation" href="assets/regulasi/PER_6_BC_2023.pdf" download="PER_6_BC_2023.pdf" class="bc-reg-split-btn" style="padding:0 7px;" title="Download PDF PER-6/BC/2023 (Bahasa Indonesia)" data-i18n-title="reg_dl_title">
                            <i class="fa-solid fa-download"></i>
                        </a>
                        <span class="bc-reg-split-sep"></span>
                        <button type="button" id="btnRegMenuToggle" class="bc-reg-split-btn" style="padding:0 6px;" title="Pilih Bahasa PDF (ID / EN)" onclick="toggleRegPdfMenu(event)">
                            <i class="fa-solid fa-caret-down" style="font-size:9px;"></i>
                        </button>
                        <div class="bc-reg-dropdown" id="regPdfMenu">
                            <div class="bc-reg-drop-row">
                                <span style="font-weight:600;" data-i18n="reg_menu_id">🇮🇩 Indonesia (Asli)</span>
                                <span class="bc-reg-drop-actions">
                                    <a href="assets/regulasi/PER_6_BC_2023.pdf" target="_blank" rel="noopener noreferrer" class="bc-reg-drop-link" onclick="closeRegPdfMenu()">
                                        <i class="fa-regular fa-eye"></i> <span data-i18n="reg_action_open">Buka</span>
                                    </a>
                                    <a href="assets/regulasi/PER_6_BC_2023.pdf" download="PER_6_BC_2023.pdf" class="bc-reg-drop-link" onclick="closeRegPdfMenu()">
                                        <i class="fa-solid fa-download"></i> <span data-i18n="reg_action_dl">Unduh</span>
                                    </a>
                                </span>
                            </div>
                            <div class="bc-reg-drop-row">
                                <span style="font-weight:600;" data-i18n="reg_menu_en">🇬🇧 English (Terjemahan)</span>
                                <span class="bc-reg-drop-actions">
                                    <a href="assets/regulasi/PER_6_BC_2023_EN.pdf" target="_blank" rel="noopener noreferrer" class="bc-reg-drop-link" onclick="closeRegPdfMenu()">
                                        <i class="fa-regular fa-eye"></i> <span data-i18n="reg_action_open">Buka</span>
                                    </a>
                                    <a href="assets/regulasi/PER_6_BC_2023_EN.pdf" download="PER_6_BC_2023_EN.pdf" class="bc-reg-drop-link" onclick="closeRegPdfMenu()">
                                        <i class="fa-solid fa-download"></i> <span data-i18n="reg_action_dl">Unduh</span>
                                    </a>
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="bc-instruction-text">
                <span>📋</span> <span data-i18n="home_instruction">Silahkan pilih Laporan yang ingin ditampilkan atau pantau ringkasan performa kepabeanan di bawah:</span>
            </div>
        </div>

        <!-- 7 COLORFUL TILES GRID -->
        <div class="bc-tiles-grid">
            <!-- 1. [ 1A ] PEMASUKAN BARANG -->
            <a href="?tab=1a&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>" class="bc-tile-card tile-blue">
                <div class="tile-icon-box">
                    <span class="tile-icon">📥</span>
                    <span class="tile-code">[ 1A ]</span>
                </div>
                <div class="tile-footer" data-i18n="tile_1a">Pemasukan Barang</div>
            </a>

            <!-- 2. [ 1B ] PENGELUARAN BARANG -->
            <a href="?tab=1b&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>" class="bc-tile-card tile-green">
                <div class="tile-icon-box">
                    <span class="tile-icon">📤</span>
                    <span class="tile-code">[ 1B ]</span>
                </div>
                <div class="tile-footer" data-i18n="tile_1b">Pengeluaran Barang</div>
            </a>

            <!-- 3. [ 1C ] POSISI WIP -->
            <a href="?tab=1c&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>" class="bc-tile-card tile-red">
                <div class="tile-icon-box">
                    <span class="tile-icon">🔄</span>
                    <span class="tile-code">[ 1C ]</span>
                </div>
                <div class="tile-footer" data-i18n="tile_1c">Posisi WIP</div>
            </a>

            <!-- 4. [ 1D ] MUTASI BAHAN BAKU -->
            <a href="?tab=1d&klas=Raw+Materials&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>" class="bc-tile-card tile-lime">
                <div class="tile-icon-box">
                    <span class="tile-icon">📦</span>
                    <span class="tile-code">.. 1D</span>
                </div>
                <div class="tile-footer" data-i18n="tile_1d_rm">Mutasi Bahan Baku</div>
            </a>

            <!-- 5. [ 1D ] MUTASI BARANG JADI -->
            <a href="?tab=1d&klas=Finished+Goods&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>" class="bc-tile-card tile-purple">
                <div class="tile-icon-box">
                    <span class="tile-icon">🏷️</span>
                    <span class="tile-code">.. 1D</span>
                </div>
                <div class="tile-footer" data-i18n="tile_1d_fg">Mutasi Barang Jadi</div>
            </a>

            <!-- 6. [ 1D ] MUTASI MESIN/PERALATAN -->
            <a href="?tab=1d&klas=Capital+Goods&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>" class="bc-tile-card tile-cyan">
                <div class="tile-icon-box">
                    <span class="tile-icon">⚙️</span>
                    <span class="tile-code">.. 1D</span>
                </div>
                <div class="tile-footer" data-i18n="tile_1d_cg">Mutasi Mesin/Peralatan</div>
            </a>

            <!-- 7. [ 1D ] MUTASI SCRAP -->
            <a href="?tab=1d&klas=Wastes&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>" class="bc-tile-card tile-gold">
                <div class="tile-icon-box">
                    <span class="tile-icon">♻️</span>
                    <span class="tile-code">.. 1D</span>
                </div>
                <div class="tile-footer" data-i18n="tile_1d_w">Mutasi Scrap</div>
            </a>
        </div>

        <!-- EXECUTIVE KPI METRIC CARDS -->
        <div class="bc-kpi-grid">
            <!-- KPI 1: Inbound (1A) -->
            <div class="bc-kpi-card kpi-inbound">
                <div class="bc-kpi-header">
                    <span class="bc-kpi-title"><i class="fa-solid fa-arrow-down-to-bracket" style="color:#0284c7;"></i> <span data-i18n="kpi_1a_title">Pemasukan Barang (1A)</span></span>
                    <span class="bc-kpi-badge badge-blue"><span data-i18n="badge_year_prefix">Tahun</span> <?= $dashboardYear ?></span>
                </div>
                <div class="bc-kpi-value">
                    <?= number_format($kpi1A['count_docs']) ?> <small><span data-i18n="lbl_docs">Dokumen</span> (<?= number_format($kpi1A['count_items']) ?> <span data-i18n="lbl_items">Item</span>)</small>
                </div>
                <div class="bc-kpi-details">
                    <div class="bc-kpi-row">
                        <span style="color:var(--text-muted);" data-i18n="lbl_total_vol_qty">Total Volume / Qty:</span>
                        <strong style="font-weight:700;"><?= number_format($kpi1A['total_qty'], 2) ?></strong>
                    </div>
                    <div class="bc-kpi-row">
                        <span style="color:var(--text-muted);" data-i18n="lbl_total_customs_val">Total Nilai Pabean:</span>
                        <strong style="color:#0284c7; font-weight:700;">Rp <?= number_format($kpi1A['total_nilai'], 2) ?></strong>
                    </div>
                    <?php if ($kpi1A['total_cif'] > 0): ?>
                    <div class="bc-kpi-row">
                        <span style="color:var(--text-muted);" data-i18n="lbl_total_cif_val">Total Nilai CIF:</span>
                        <strong>Rp <?= number_format($kpi1A['total_cif'], 2) ?></strong>
                    </div>
                    <?php endif; ?>
                </div>
                <a href="?tab=1a&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>&tgl1=<?= $dashboardYear ?>-01-01&tgl2=<?= $dashboardYear ?>-12-31" class="bc-kpi-link" data-i18n="link_open_1a">
                    Buka Laporan 1A Lengkap <i class="fa-solid fa-arrow-right"></i>
                </a>
            </div>

            <!-- KPI 2: Outbound (1B) -->
            <div class="bc-kpi-card kpi-outbound">
                <div class="bc-kpi-header">
                    <span class="bc-kpi-title"><i class="fa-solid fa-arrow-up-from-bracket" style="color:#10b981;"></i> <span data-i18n="kpi_1b_title">Pengeluaran Barang (1B)</span></span>
                    <span class="bc-kpi-badge badge-green"><span data-i18n="badge_year_prefix">Tahun</span> <?= $dashboardYear ?></span>
                </div>
                <div class="bc-kpi-value">
                    <?= number_format($kpi1B['count_docs']) ?> <small><span data-i18n="lbl_docs">Dokumen</span> (<?= number_format($kpi1B['count_items']) ?> <span data-i18n="lbl_items">Item</span>)</small>
                </div>
                <div class="bc-kpi-details">
                    <div class="bc-kpi-row">
                        <span style="color:var(--text-muted);" data-i18n="lbl_total_vol_qty">Total Volume / Qty:</span>
                        <strong style="font-weight:700;"><?= number_format($kpi1B['total_qty'], 2) ?></strong>
                    </div>
                    <div class="bc-kpi-row">
                        <span style="color:var(--text-muted);" data-i18n="lbl_total_customs_val">Total Nilai Pabean:</span>
                        <strong style="color:#10b981; font-weight:700;">Rp <?= number_format($kpi1B['total_nilai'], 2) ?></strong>
                    </div>
                    <?php if ($kpi1B['total_penyerahan'] > 0): ?>
                    <div class="bc-kpi-row">
                        <span style="color:var(--text-muted);" data-i18n="lbl_delivery_val">Harga Penyerahan:</span>
                        <strong>Rp <?= number_format($kpi1B['total_penyerahan'], 2) ?></strong>
                    </div>
                    <?php endif; ?>
                </div>
                <a href="?tab=1b&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>&tgl1=<?= $dashboardYear ?>-01-01&tgl2=<?= $dashboardYear ?>-12-31" class="bc-kpi-link" data-i18n="link_open_1b">
                    Buka Laporan 1B Lengkap <i class="fa-solid fa-arrow-right"></i>
                </a>
            </div>

            <!-- KPI 3: WIP (1C) -->
            <div class="bc-kpi-card kpi-wip">
                <div class="bc-kpi-header">
                    <span class="bc-kpi-title"><i class="fa-solid fa-gears" style="color:#ef4444;"></i> <span data-i18n="kpi_1c_title">Posisi Barang WIP (1C)</span></span>
                    <span class="bc-kpi-badge badge-red" data-i18n="badge_wip_floor">Lantai Produksi</span>
                </div>
                <div class="bc-kpi-value">
                    <?= number_format($kpi1C['total_sku']) ?> <small data-i18n="lbl_wip_sku">SKU / Item Dalam Proses</small>
                </div>
                <div class="bc-kpi-details">
                    <div class="bc-kpi-row">
                        <span style="color:var(--text-muted);" data-i18n="lbl_total_bal_qty">Total Kuantitas Saldo:</span>
                        <strong style="font-weight:700;"><?= number_format($kpi1C['total_qty'], 2) ?></strong>
                    </div>
                    <div class="bc-kpi-row">
                        <span style="color:var(--text-muted);" data-i18n="lbl_wip_audit_status">Status Audit WIP:</span>
                        <strong style="color:#ef4444; font-weight:700;" data-i18n="val_wip_ready"><i class="fa-solid fa-circle-check"></i> Siap Audit Fisik</strong>
                    </div>
                    <div class="bc-kpi-row">
                        <span style="color:var(--text-muted);" data-i18n="lbl_reg_rule">Ketentuan Regulasi:</span>
                        <span data-i18n="val_reg_article">PER-6/BC/2023 Pasal 14</span>
                    </div>
                </div>
                <a href="?tab=1c&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>&tgl1=<?= $dashboardYear ?>-01-01&tgl2=<?= $dashboardYear ?>-12-31" class="bc-kpi-link" data-i18n="link_open_1c">
                    Buka Posisi WIP 1C <i class="fa-solid fa-arrow-right"></i>
                </a>
            </div>

            <!-- KPI 4: Master Data Barang (1D) -->
            <div class="bc-kpi-card kpi-master">
                <div class="bc-kpi-header">
                    <span class="bc-kpi-title"><i class="fa-solid fa-boxes-stacked" style="color:#8b5cf6;"></i> <span data-i18n="kpi_1d_title">Master Barang & Mutasi (1D)</span></span>
                    <span class="bc-kpi-badge badge-purple">IT Inventory</span>
                </div>
                <div class="bc-kpi-value">
                    <?= number_format($kpi1D['total_materials']) ?> <small data-i18n="lbl_total_sku">Total SKU Terdaftar</small>
                </div>
                <div class="bc-kpi-details">
                    <div class="bc-kpi-row">
                        <span style="color:var(--text-muted);" data-i18n="lbl_rm_count">Bahan Baku (RM):</span>
                        <strong style="font-weight:700; color:#10b981;"><?= number_format($kpi1D['raw_materials']) ?></strong>
                    </div>
                    <div class="bc-kpi-row">
                        <span style="color:var(--text-muted);" data-i18n="lbl_fg_count">Barang Jadi (FG):</span>
                        <strong style="font-weight:700; color:#8b5cf6;"><?= number_format($kpi1D['finished_goods']) ?></strong>
                    </div>
                    <div class="bc-kpi-row">
                        <span style="color:var(--text-muted);" data-i18n="lbl_cg_waste_count">Mesin & Modal (CG) / Sisa:</span>
                        <strong><?= number_format($kpi1D['capital_goods']) ?> / <?= number_format($kpi1D['wastes']) ?></strong>
                    </div>
                </div>
                <a href="?tab=1d&klas=Raw+Materials&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>" class="bc-kpi-link" data-i18n="link_open_1d">
                    Buka Mutasi Persediaan 1D <i class="fa-solid fa-arrow-right"></i>
                </a>
            </div>
        </div>

        <!-- 2-COLUMN INTERACTIVE CHARTS -->
        <div class="bc-charts-grid">
            <!-- Chart 1: Tren Arus Barang Bulanan -->
            <div class="bc-chart-box">
                <div class="bc-chart-header">
                    <div class="bc-chart-title">
                        <i class="fa-solid fa-chart-column" style="color:var(--primary);"></i>
                        <span><span data-i18n="chart_trend_title">Tren Arus Dokumen Pabean Bulanan</span> (<span data-i18n="badge_year_prefix">Tahun</span> <?= $dashboardYear ?>)</span>
                    </div>
                    <div class="bc-metric-btn-group">
                        <button type="button" class="bc-metric-btn active" id="btnMetricNilai" onclick="switchChartMetric('nilai')" data-i18n="btn_metric_nilai">💰 Nilai (Rp)</button>
                        <button type="button" class="bc-metric-btn" id="btnMetricQty" onclick="switchChartMetric('qty')" data-i18n="btn_metric_qty">📦 Qty Satuan</button>
                        <button type="button" class="bc-metric-btn" id="btnMetricDocs" onclick="switchChartMetric('docs')" data-i18n="btn_metric_docs">📑 Dokumen</button>
                    </div>
                </div>
                <div class="bc-chart-body">
                    <canvas id="chartMonthlyTrend" height="230"></canvas>
                </div>
            </div>

            <!-- Chart 2: Komposisi Dokumen Pabean -->
            <div class="bc-chart-box">
                <div class="bc-chart-header">
                    <div class="bc-chart-title">
                        <i class="fa-solid fa-chart-pie" style="color:#8b5cf6;"></i>
                        <span><span data-i18n="chart_donut_title">Komposisi Dokumen Pabean</span> (<span data-i18n="badge_year_prefix">Tahun</span> <?= $dashboardYear ?>)</span>
                    </div>
                    <span style="font-size:9.5px; color:var(--text-muted); font-weight:600;">
                        <span data-i18n="lbl_total_prefix">Total:</span> <?= number_format(array_sum(array_column($docsBreakdown, 'cnt_doc'))) ?> <span data-i18n="lbl_docs">Dokumen</span>
                    </span>
                </div>
                <div class="bc-chart-body" style="display:flex; flex-direction:column; align-items:center; justify-content:center;">
                    <?php if (empty($docsBreakdown)): ?>
                        <div style="text-align:center; padding:30px; color:var(--text-muted);">
                            <i class="fa-solid fa-chart-pie" style="font-size:32px; opacity:0.3; margin-bottom:8px;"></i>
                            <div data-i18n="chart_empty_msg">Belum ada transaksi dokumen pabean pada tahun ini.</div>
                        </div>
                    <?php else: ?>
                        <div style="width:100%; max-width:280px; position:relative;">
                            <canvas id="chartDocsDonut" height="190"></canvas>
                        </div>
                        <div style="width:100%; max-height:85px; overflow-y:auto; margin-top:8px; border-top:1px dashed var(--border-card); padding-top:4px;">
                            <table style="width:100%; font-size:9px; border-collapse:collapse;">
                                <tbody>
                                    <?php foreach ($docsBreakdown as $db): ?>
                                    <tr>
                                        <td style="padding:2px 4px;">
                                            <span style="display:inline-block; width:8px; height:8px; border-radius:50%; background:<?= $db['is_inbound'] ? '#0284c7' : '#10b981' ?>; margin-right:4px;"></span>
                                            <strong><?= htmlspecialchars($db['label']) ?></strong>
                                        </td>
                                        <td style="text-align:right; padding:2px 4px; font-weight:600;"><?= number_format($db['cnt_doc']) ?> <span data-i18n="lbl_doc_unit_short">Dok</span></td>
                                        <td style="text-align:right; padding:2px 4px; color:var(--text-muted);">Rp <?= number_format($db['sum_nilai'], 0) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- 2-COLUMN RECENT TRANSACTIONS TABLES -->
        <div class="bc-tables-grid">
            <!-- 5 Dokumen Pemasukan Terkini (1A) -->
            <div class="bc-table-box">
                <div class="bc-chart-header" style="margin-bottom:6px; padding-bottom:6px;">
                    <div class="bc-chart-title">
                        <i class="fa-solid fa-truck-ramp-box" style="color:#0284c7;"></i>
                        <span data-i18n="feed_in_title">5 Dokumen Pemasukan Terkini (1A - Inbound)</span>
                    </div>
                    <a href="?tab=1a&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>" style="font-size:9.5px; font-weight:600; color:var(--primary); text-decoration:none;" data-i18n="link_view_all">
                        Lihat Semua ➔
                    </a>
                </div>
                <div style="overflow-x:auto;">
                    <table class="bc-feed-table">
                        <thead>
                            <tr>
                                <th data-i18n="th_bc_doc">Dokumen BC</th>
                                <th data-i18n="th_date">Tanggal</th>
                                <th data-i18n="th_sender_vendor">Pengirim / Vendor</th>
                                <th data-i18n="th_item_desc">Uraian Barang</th>
                                <th style="text-align:right;" data-i18n="th_unit_qty">Qty Satuan</th>
                                <th style="text-align:right;" data-i18n="th_customs_val">Nilai Pabean</th>
                                <th style="text-align:center;" data-i18n="th_action">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($recentInbound)): ?>
                                <tr><td colspan="7" style="text-align:center; padding:12px; color:var(--text-muted);" data-i18n="feed_in_empty">Belum ada data pemasukan tercatat.</td></tr>
                            <?php else: ?>
                                <?php foreach ($recentInbound as $ri): ?>
                                <tr>
                                    <td>
                                        <span class="ant-badge ant-badge-blue" style="font-size:8.5px; padding:1px 4px;">BC <?= htmlspecialchars($ri['BC']) ?></span>
                                        <strong style="margin-left:2px;"><?= htmlspecialchars($ri['NOMOR_DAFTAR']) ?></strong>
                                    </td>
                                    <td><?= htmlspecialchars($ri['TGL_PROSES'] ?: $ri['TANGGAL_DAFTAR']) ?></td>
                                    <td style="max-width:110px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="<?= htmlspecialchars($ri['NAMA_BS']) ?>">
                                        <?= htmlspecialchars($ri['NAMA_BS']) ?>
                                    </td>
                                    <td style="max-width:130px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="<?= htmlspecialchars($ri['URAIAN']) ?>">
                                        <?= htmlspecialchars($ri['URAIAN']) ?>
                                    </td>
                                    <td style="text-align:right; font-weight:600;"><?= number_format((float)$ri['QTY_AKTUAL'], 2) ?> <?= htmlspecialchars($ri['UNIT']) ?></td>
                                    <td style="text-align:right; font-weight:600; color:#0284c7;"><?= htmlspecialchars($ri['KURS']) ?> <?= number_format((float)$ri['NILAI'], 2) ?></td>
                                    <td style="text-align:center;">
                                        <a href="?tab=1a&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>&search_kw=<?= urlencode($ri['NOMOR_DAFTAR']) ?>" class="ant-btn ant-btn-sm" style="padding:1px 6px; font-size:8.5px; text-decoration:none;" data-i18n="btn_open">
                                            Buka ↗
                                        </a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- 5 Dokumen Pengeluaran Terkini (1B) -->
            <div class="bc-table-box">
                <div class="bc-chart-header" style="margin-bottom:6px; padding-bottom:6px;">
                    <div class="bc-chart-title">
                        <i class="fa-solid fa-plane-departure" style="color:#10b981;"></i>
                        <span data-i18n="feed_out_title">5 Dokumen Pengeluaran Terkini (1B - Outbound)</span>
                    </div>
                    <a href="?tab=1b&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>" style="font-size:9.5px; font-weight:600; color:#10b981; text-decoration:none;" data-i18n="link_view_all">
                        Lihat Semua ➔
                    </a>
                </div>
                <div style="overflow-x:auto;">
                    <table class="bc-feed-table">
                        <thead>
                            <tr>
                                <th data-i18n="th_bc_doc">Dokumen BC</th>
                                <th data-i18n="th_date">Tanggal</th>
                                <th data-i18n="th_recipient_buyer">Penerima / Buyer</th>
                                <th data-i18n="th_item_desc">Uraian Barang</th>
                                <th style="text-align:right;" data-i18n="th_unit_qty">Qty Satuan</th>
                                <th style="text-align:right;" data-i18n="th_customs_val">Nilai Pabean</th>
                                <th style="text-align:center;" data-i18n="th_action">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($recentOutbound)): ?>
                                <tr><td colspan="7" style="text-align:center; padding:12px; color:var(--text-muted);" data-i18n="feed_out_empty">Belum ada data pengeluaran tercatat.</td></tr>
                            <?php else: ?>
                                <?php foreach ($recentOutbound as $ro): ?>
                                <tr>
                                    <td>
                                        <span class="ant-badge ant-badge-green" style="font-size:8.5px; padding:1px 4px; background:#f6ffed; border:1px solid #b7eb8f; color:#389e0d;">BC <?= htmlspecialchars($ro['BC']) ?></span>
                                        <strong style="margin-left:2px;"><?= htmlspecialchars($ro['NOMOR_DAFTAR']) ?></strong>
                                    </td>
                                    <td><?= htmlspecialchars($ro['TGL_PROSES'] ?: $ro['TANGGAL_DAFTAR']) ?></td>
                                    <td style="max-width:110px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="<?= htmlspecialchars($ro['NAMA_BS']) ?>">
                                        <?= htmlspecialchars($ro['NAMA_BS']) ?>
                                    </td>
                                    <td style="max-width:130px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="<?= htmlspecialchars($ro['URAIAN']) ?>">
                                        <?= htmlspecialchars($ro['URAIAN']) ?>
                                    </td>
                                    <td style="text-align:right; font-weight:600;"><?= number_format((float)$ro['QTY_AKTUAL'], 2) ?> <?= htmlspecialchars($ro['UNIT']) ?></td>
                                    <td style="text-align:right; font-weight:600; color:#10b981;"><?= htmlspecialchars($ro['KURS']) ?> <?= number_format((float)$ro['NILAI'], 2) ?></td>
                                    <td style="text-align:center;">
                                        <a href="?tab=1b&cmp_id=<?= urlencode($cmp_id) ?>&theme=<?= $theme ?>&search_kw=<?= urlencode($ro['NOMOR_DAFTAR']) ?>" class="ant-btn ant-btn-sm" style="padding:1px 6px; font-size:8.5px; text-decoration:none;" data-i18n="btn_open">
                                            Buka ↗
                                        </a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- KEPATUHAN REGULASI BEA CUKAI CHECKLIST -->
        <div class="bc-compliance-bar">
            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:4px;">
                <span style="font-size:10.5px; font-weight:700; color:var(--text-heading); display:flex; align-items:center; gap:6px;">
                    <i class="fa-solid fa-shield-halved" style="color:var(--primary);"></i>
                    <span data-i18n="comp_title">Status Kepatuhan Kriteria IT Inventory (PER-6/BC/2023 &amp; PER-02/BC/2019)</span>
                </span>
                <span style="font-size:9px; font-weight:700; color:#52c41a; background:rgba(82, 196, 26, 0.1); padding:2px 8px; border-radius:3px; border:1px solid rgba(82, 196, 26, 0.3);" data-i18n="comp_badge">
                    ● 100% COMPLIANT &amp; REALTIME
                </span>
            </div>
            <div class="bc-compliance-grid">
                <div class="bc-compliance-item">
                    <span class="bc-check-icon"><i class="fa-solid fa-circle-check"></i></span>
                    <div class="bc-compliance-text">
                        <strong data-i18n="comp_1_t">Pencatatan Pemasukan Realtime</strong>
                        <span data-i18n="comp_1_d">Integrasi dokumen BC 2.3, BC 4.0, BC 2.7 terhubung langsung ke mutasi stok bahan baku.</span>
                    </div>
                </div>
                <div class="bc-compliance-item">
                    <span class="bc-check-icon"><i class="fa-solid fa-circle-check"></i></span>
                    <div class="bc-compliance-text">
                        <strong data-i18n="comp_2_t">Pencatatan Pengeluaran &amp; Ekspor</strong>
                        <span data-i18n="comp_2_d">Verifikasi dokumen BC 3.0, BC 2.5, BC 4.1 otomatis memotong saldo persediaan barang jadi.</span>
                    </div>
                </div>
                <div class="bc-compliance-item">
                    <span class="bc-check-icon"><i class="fa-solid fa-circle-check"></i></span>
                    <div class="bc-compliance-text">
                        <strong data-i18n="comp_3_t">Traceability WIP &amp; Konversi Bahan</strong>
                        <span data-i18n="comp_3_d">Pemantauan posisi barang dalam proses (WIP) dapat diaudit per batch kerja &amp; formula konversi.</span>
                    </div>
                </div>
                <div class="bc-compliance-item">
                    <span class="bc-check-icon"><i class="fa-solid fa-circle-check"></i></span>
                    <div class="bc-compliance-text">
                        <strong data-i18n="comp_4_t">Akses Khusus Pejabat Bea Cukai 24/7</strong>
                        <span data-i18n="comp_4_d">Portal Host to Host independen dan read-only siap diakses auditor kepabeanan kapan saja.</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- FOOTER -->
        <div class="bc-home-footer">
            2026 &copy; <?= htmlspecialchars($cmp_name) ?> &bull; <span data-i18n="home_footer">Portal CEISA 4.0 Host to Host IT Inventory &bull; Dikembangkan Sesuai Regulasi Ditjen Bea dan Cukai RI</span>
        </div>
    </div>

    <!-- SCRIPT INITIALIZE DASHBOARD CHARTS -->
    <script>
    (function() {
        if (typeof Chart === 'undefined') {
            console.warn('Chart.js belum termuat.');
            return;
        }

        const isDark = document.documentElement.getAttribute('data-theme') === 'dark' || document.body.getAttribute('data-theme') === 'dark';
        const textColor = isDark ? 'rgba(255,255,255,0.75)' : '#595959';
        const gridColor = isDark ? 'rgba(255,255,255,0.08)' : 'rgba(0,0,0,0.06)';

        const getLangNow = () => (window.ItInvI18n ? ItInvI18n.getLang() : (localStorage.getItem('ceisa_app_lang') === 'en' ? 'en' : 'id'));
        const getMonthlyLabels = () => getLangNow() === 'en'
            ? ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']
            : ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        const monthlyDatasets = {
            nilai: {
                unit: 'Rp ',
                in: <?= json_encode(array_values($monthlyData['in_nilai'])) ?>,
                out: <?= json_encode(array_values($monthlyData['out_nilai'])) ?>
            },
            qty: {
                unit: '',
                in: <?= json_encode(array_values($monthlyData['in_qty'])) ?>,
                out: <?= json_encode(array_values($monthlyData['out_qty'])) ?>
            },
            docs: {
                unit: ' Docs',
                in: <?= json_encode(array_values($monthlyData['in_docs'])) ?>,
                out: <?= json_encode(array_values($monthlyData['out_docs'])) ?>
            }
        };

        let currentMetric = 'nilai';
        const ctxTrend = document.getElementById('chartMonthlyTrend');
        let trendChart = null;

        if (ctxTrend) {
            trendChart = new Chart(ctxTrend, {
                type: 'bar',
                data: {
                    labels: getMonthlyLabels(),
                    datasets: [
                        {
                            label: getLangNow() === 'en' ? 'Incoming (1A)' : 'Pemasukan (1A)',
                            data: monthlyDatasets.nilai.in,
                            backgroundColor: 'rgba(2, 132, 199, 0.75)',
                            borderColor: '#0284c7',
                            borderWidth: 1,
                            borderRadius: 3
                        },
                        {
                            label: getLangNow() === 'en' ? 'Outgoing (1B)' : 'Pengeluaran (1B)',
                            data: monthlyDatasets.nilai.out,
                            backgroundColor: 'rgba(16, 185, 129, 0.75)',
                            borderColor: '#10b981',
                            borderWidth: 1,
                            borderRadius: 3
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'top',
                            labels: { boxWidth: 12, font: { family: 'Poppins', size: 10 }, color: textColor }
                        },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    let label = context.dataset.label || '';
                                    let val = context.raw || 0;
                                    let u = currentMetric === 'docs'
                                        ? (window.ItInvI18n ? ItInvI18n.t('chart_unit_docs') : ' Dokumen')
                                        : monthlyDatasets[currentMetric].unit;
                                    if (currentMetric === 'nilai') {
                                        return `${label}: ${u}${Number(val).toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
                                    }
                                    return `${label}: ${Number(val).toLocaleString('id-ID')}${u}`;
                                }
                            }
                        }
                    },
                    scales: {
                        x: {
                            grid: { color: gridColor },
                            ticks: { font: { family: 'Poppins', size: 9.5 }, color: textColor }
                        },
                        y: {
                            grid: { color: gridColor },
                            ticks: {
                                font: { family: 'Poppins', size: 9 },
                                color: textColor,
                                callback: function(val) {
                                    if (currentMetric === 'nilai') {
                                        if (val >= 1e9) return (val / 1e9).toFixed(1) + ' B';
                                        if (val >= 1e6) return (val / 1e6).toFixed(1) + ' M';
                                        if (val >= 1e3) return (val / 1e3).toFixed(0) + ' K';
                                        return val;
                                    }
                                    return Number(val).toLocaleString('id-ID');
                                }
                            }
                        }
                    }
                }
            });

            window.addEventListener('it_inv_language_changed', function() {
                if (!trendChart) return;
                const l = getLangNow();
                trendChart.data.labels = getMonthlyLabels();
                trendChart.data.datasets[0].label = (l === 'en') ? 'Incoming (1A)' : 'Pemasukan (1A)';
                trendChart.data.datasets[1].label = (l === 'en') ? 'Outgoing (1B)' : 'Pengeluaran (1B)';
                trendChart.update();
            });
        }

        window.switchChartMetric = function(metric) {
            if (!trendChart || !monthlyDatasets[metric]) return;
            currentMetric = metric;

            document.querySelectorAll('.bc-metric-btn').forEach(b => b.classList.remove('active'));
            if (metric === 'nilai') document.getElementById('btnMetricNilai')?.classList.add('active');
            if (metric === 'qty') document.getElementById('btnMetricQty')?.classList.add('active');
            if (metric === 'docs') document.getElementById('btnMetricDocs')?.classList.add('active');

            trendChart.data.datasets[0].data = monthlyDatasets[metric].in;
            trendChart.data.datasets[1].data = monthlyDatasets[metric].out;
            trendChart.update();
        };

        // Docs Donut Chart
        const ctxDocs = document.getElementById('chartDocsDonut');
        const docsData = <?= json_encode($docsBreakdown) ?>;
        if (ctxDocs && docsData && docsData.length > 0) {
            const docLabels = docsData.map(d => d.label);
            const docCounts = docsData.map(d => d.cnt_doc);
            const palette = [
                '#0284c7', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6',
                '#06b6d4', '#ec4899', '#84cc16', '#6366f1', '#14b8a6'
            ];

            new Chart(ctxDocs, {
                type: 'doughnut',
                data: {
                    labels: docLabels,
                    datasets: [{
                        data: docCounts,
                        backgroundColor: palette.slice(0, docLabels.length),
                        borderColor: isDark ? '#1f1f1f' : '#ffffff',
                        borderWidth: 2
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    const idx = context.dataIndex;
                                    const item = docsData[idx];
                                    return ` ${item.label}: ${item.cnt_doc} Dok (Rp ${Number(item.sum_nilai).toLocaleString('id-ID')})`;
                                }
                            }
                        }
                    },
                    cutout: '62%'
                }
            });
        }
    })();
    </script>
    <?php else: ?>
    <?php if (in_array($activeTab, ['1a', '1b'])): ?>
    <?php 
        $tabTitle = ($activeTab === '1a') ? '1A - Incoming Goods (Laporan Pemasukan Barang)' : '1B - Outgoing Goods (Laporan Pengeluaran Barang)';
        $reportBannerTitle = ($activeTab === '1a') ? '1A - Incoming Goods (Laporan Pemasukan Barang per Dokumen Pabean)' : '1B - Outgoing Goods (Laporan Pengeluaran Barang per Dokumen Pabean)';
        $tabIcon = ($activeTab === '1a') ? 'fa-file-import' : 'fa-file-export';
        $tabIconColor = ($activeTab === '1a') ? 'var(--primary)' : '#f5222d';
    ?>
    <!-- ============================================================== -->
    <!-- TAB 1A / 1B: LAPORAN DOKUMEN PABEAN (PEMASUKAN & PENGELUARAN)  -->
    <!-- Sesuai Desain PowerBuilder TPB-ERP & Standar CEISA 4.0        -->
    <!-- ============================================================== -->
    <!-- FILTER BAR TAB 1A & 1B (RESPONSIVE WRAP TOOLBAR - TOMBOL SELALU TERLIHAT) -->
    <form method="GET" action="it_inventory.php" id="filterForm1AB" class="filter-panel-1a filter-toolbar-wrap" onsubmit="showItInvLoader('Menarik data <?= $activeTab === '1a' ? '1A - Pemasukan Barang' : '1B - Pengeluaran Barang' ?>...');">
        <input type="hidden" name="tab" value="<?= htmlspecialchars($activeTab) ?>">
        <input type="hidden" name="theme" value="<?= htmlspecialchars($theme) ?>">
        <input type="hidden" name="cmp_id" value="<?= htmlspecialchars($cmp_id) ?>">
        <input type="hidden" id="inputGroupMode" name="group_mode" value="<?= $group_mode ? '1' : '0' ?>">
        <input type="hidden" id="inputShowExt" name="show_ext" value="<?= $show_ext ? '1' : '0' ?>">
        <input type="hidden" id="inputDocAju1AB" name="doc_aju" value="<?= htmlspecialchars($doc_aju) ?>">

        <!-- BARIS 1: FILTER UTAMA (DEPT DI PALING KANAN) + TOMBOL AKSI -->
        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px 10px; width:100%; flex-wrap:wrap;">
            <div style="display:flex; align-items:center; gap:5px 8px; flex:1 1 auto; flex-wrap:wrap; min-width:0;">
                <!-- PERIODE & ACUAN TANGGAL (TGL_PROSES vs TANGGAL_DAFTAR) -->
                <div style="display:inline-flex; align-items:center; gap:3px;">
                    <label style="font-size:9.5px; font-weight:600; color:var(--text-muted); margin:0; white-space:nowrap;" data-i18n="lbl_periode">Periode:</label>
                    <select name="tgl_type" id="selectTglType1AB" class="filter-control" style="width:90px; height:21px; font-size:9.5px; padding:0 3px; font-weight:600;" title="Acuan tanggal pencarian range periode">
                        <option value="tgl_proses" <?= $tgl_type === 'tgl_proses' ? 'selected' : '' ?>>Tgl Aktual</option>
                        <option value="tgl_daftar" <?= $tgl_type === 'tgl_daftar' ? 'selected' : '' ?>>Tgl Daftar</option>
                    </select>
                    <input type="date" name="tgl1" class="filter-control" style="width:112px; height:21px; font-size:9.5px; padding:0 3px;" value="<?= htmlspecialchars($tgl1) ?>">
                    <span style="font-size:9px; color:var(--text-muted);" data-i18n="lbl_to">-s/d-</span>
                    <input type="date" name="tgl2" class="filter-control" style="width:112px; height:21px; font-size:9.5px; padding:0 3px;" value="<?= htmlspecialchars($tgl2) ?>">
                </div>

                <!-- JENIS DOKUMEN -->
                <div style="display:inline-flex; align-items:center; gap:3px;">
                    <label style="font-size:9.5px; font-weight:600; color:var(--text-muted); margin:0; white-space:nowrap;" data-i18n="lbl_bc">BC:</label>
                    <select name="bc" id="selectBc1AB" class="filter-control" style="width:105px; height:21px; font-size:9.5px; padding:0 3px;" onchange="clearDocAjuInputOnly()">
                        <option value="%" <?= $bc_filter === '%' ? 'selected' : '' ?> data-i18n-text="opt_all_bc">- SEMUA BC -</option>
                        <?php if ($activeTab === '1a'): ?>
                            <?php if (isItDocPermitted('27')): ?><option value="27" <?= $bc_filter === '27' ? 'selected' : '' ?>>27 - BC 2.7</option><?php endif; ?>
                            <?php if (isItDocPermitted('23')): ?><option value="23" <?= $bc_filter === '23' ? 'selected' : '' ?>>23 - BC 2.3</option><?php endif; ?>
                            <?php if (isItDocPermitted('40')): ?><option value="40" <?= $bc_filter === '40' ? 'selected' : '' ?>>40 - BC 4.0</option><?php endif; ?>
                            <?php if (isItDocPermitted('20')): ?><option value="20" <?= $bc_filter === '20' ? 'selected' : '' ?>>20 - BC 2.0</option><?php endif; ?>
                            <?php if (isItDocPermitted('611')): ?><option value="611" <?= $bc_filter === '611' ? 'selected' : '' ?>>611 - PPKEK 6.1.1</option><?php endif; ?>
                            <?php if (isItDocPermitted('612')): ?><option value="612" <?= $bc_filter === '612' ? 'selected' : '' ?>>612 - PPKEK 6.1.2</option><?php endif; ?>
                            <?php if (isItDocPermitted('613')): ?><option value="613" <?= $bc_filter === '613' ? 'selected' : '' ?>>613 - PPKEK 6.1.3</option><?php endif; ?>
                            <?php if (isItDocPermitted('16')): ?><option value="16" <?= $bc_filter === '16' ? 'selected' : '' ?>>16 - BC 1.6</option><?php endif; ?>
                            <?php if (isItDocPermitted('262')): ?><option value="262" <?= $bc_filter === '262' ? 'selected' : '' ?>>262 - BC 2.6.2</option><?php endif; ?>
                            <?php if (isItDocPermitted('28')): ?><option value="28" <?= $bc_filter === '28' ? 'selected' : '' ?>>28 - BC 2.8</option><?php endif; ?>
                        <?php else: ?>
                            <?php if (isItDocPermitted('27')): ?><option value="27" <?= $bc_filter === '27' ? 'selected' : '' ?>>27 - BC 2.7</option><?php endif; ?>
                            <?php if (isItDocPermitted('30')): ?><option value="30" <?= $bc_filter === '30' ? 'selected' : '' ?>>30 - BC 3.0</option><?php endif; ?>
                            <?php if (isItDocPermitted('25')): ?><option value="25" <?= $bc_filter === '25' ? 'selected' : '' ?>>25 - BC 2.5</option><?php endif; ?>
                            <?php if (isItDocPermitted('41')): ?><option value="41" <?= $bc_filter === '41' ? 'selected' : '' ?>>41 - BC 4.1</option><?php endif; ?>
                            <?php if (isItDocPermitted('261')): ?><option value="261" <?= $bc_filter === '261' ? 'selected' : '' ?>>261 - BC 2.6.1</option><?php endif; ?>
                            <?php if (isItDocPermitted('631')): ?><option value="631" <?= $bc_filter === '631' ? 'selected' : '' ?>>631 - PPKEK 6.3.1</option><?php endif; ?>
                            <?php if (isItDocPermitted('33')): ?><option value="33" <?= $bc_filter === '33' ? 'selected' : '' ?>>33 - BC 3.3</option><?php endif; ?>
                            <?php if (isItDocPermitted('331')): ?><option value="331" <?= $bc_filter === '331' ? 'selected' : '' ?>>331 - BC 3.3.1</option><?php endif; ?>
                        <?php endif; ?>
                    </select>
                </div>

                <!-- KLASIFIKASI -->
                <div style="display:inline-flex; align-items:center; gap:3px;">
                    <label style="font-size:9.5px; font-weight:600; color:var(--text-muted); margin:0; white-space:nowrap;" data-i18n="lbl_klas">Klas:</label>
                    <select name="klas" id="selectKlas1AB" class="filter-control" style="width:115px; height:21px; font-size:9.5px; padding:0 3px;" onchange="handleKlasChange1AB(this.value)">
                        <option value="%" <?= ($klas_filter === '%' || empty($klas_filter)) ? 'selected' : '' ?> data-i18n-text="opt_all_klas">-- SEMUA KLAS --</option>
                        <option value="Raw Materials" <?= $isRawMaterials ? 'selected' : '' ?> data-i18n-text="opt_klas_rm">Raw Materials</option>
                        <option value="Finished Goods" <?= $isFinishedGoods ? 'selected' : '' ?> data-i18n-text="opt_klas_fg">Finished Goods</option>
                        <option value="Work In Progress" <?= $klas_filter === 'Work In Progress' ? 'selected' : '' ?> data-i18n-text="opt_klas_wip">Work In Progress</option>
                        <option value="Capital Goods" <?= $isCapitalGoods ? 'selected' : '' ?> data-i18n-text="opt_klas_cg">Capital Goods</option>
                        <option value="Wastes" <?= $klas_filter === 'Wastes' ? 'selected' : '' ?> data-i18n-text="opt_klas_w">Wastes</option>
                    </select>
                </div>

                <!-- SUB-KLAS (TEPAT SETELAH KLAS) -->
                <div id="subKlasContainer1AB" style="display:<?= $hasSubKlasGroup ? 'inline-flex' : 'none' ?>; align-items:center; gap:3px;">
                    <label style="font-size:9.5px; font-weight:600; color:var(--primary); margin:0; white-space:nowrap;" data-i18n="lbl_subklas">Sub-Klas:</label>
                    <select name="sub_klas" id="subKlasSelect1AB" class="filter-control" style="width:125px; height:21px; font-size:9.5px; padding:0 3px; font-weight:600;">
                        <option value="%" <?= ($sub_klas === '%' || empty($sub_klas) || $sub_klas === '-- SEMUA KLAS --') ? 'selected' : '' ?> data-i18n-text="opt_all_klas">-- SEMUA KLAS --</option>
                        <?php foreach ($activeSubKlasOptions as $sOpt): ?>
                            <option value="<?= htmlspecialchars($sOpt) ?>" <?= $sub_klas === $sOpt ? 'selected' : '' ?>><?= htmlspecialchars($sOpt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- DEPT FILTER DI PALING KANAN -->
                <?= renderItDeptSelectHtml($dept_filter, 'selectDept1AB') ?>
            </div>

            <!-- RIGHT ACTION BUTTONS -->
            <div class="toolbar-actions-group">
                <button type="submit" class="ant-btn ant-btn-primary" style="height:21px; font-size:9.5px; padding:0 8px; font-weight:600; display:inline-flex; align-items:center; gap:4px;" data-i18n="btn_show">
                    <i class="fa-solid fa-desktop"></i> Tampilkan
                </button>
                <button type="button" class="ant-btn" id="btnRekapDokumen1AB" onclick="openRekapDokumenModal()" title="Tampilkan Rekap Dokumen dalam periode terpilih &amp; klik untuk memfilter" style="height:21px; font-size:9.5px; padding:0 8px; font-weight:600; background:#722ed1; border-color:#722ed1; color:#ffffff !important; display:inline-flex; align-items:center; gap:4px;">
                    <i class="fa-solid fa-layer-group"></i> Rekap Dokumen
                </button>
                <button type="button" class="ant-btn" onclick="resetColumnWidths()" title="Kembalikan ukuran kolom ke default bawaan" style="height:21px; font-size:9.5px; padding:0 6px; display:inline-flex; align-items:center; gap:3px;" data-i18n="btn_reset_col">
                    <i class="fa-solid fa-arrows-left-right-to-line"></i> Reset Kolom
                </button>
                <button type="button" class="ant-btn" onclick="printReport()" style="height:21px; font-size:9.5px; padding:0 8px; font-weight:600; background:#d4380d; border-color:#d4380d; color:#ffffff !important; display:inline-flex; align-items:center; gap:4px;" data-i18n="btn_print_pdf">
                    <i class="fa-solid fa-file-pdf"></i> Cetak ke PDF
                </button>
                <button type="button" class="ant-btn ant-btn-success" onclick="exportToExcelCustom('<?= $activeTab ?>')" style="height:21px; font-size:9.5px; padding:0 8px; font-weight:600; display:inline-flex; align-items:center; gap:4px;" data-i18n="btn_export_xlsx">
                    <i class="fa-solid fa-file-excel"></i> Export ke XLSX
                </button>
            </div>
        </div>

        <!-- BARIS 2: PENCARIAN & OPSI TAMPILAN -->
        <div style="display:flex; align-items:center; gap:8px; width:100%; flex-wrap:wrap; padding-top:2px; border-top:1px dashed var(--border-light);">
            <div style="position:relative; display:inline-flex; align-items:center;">
                <input type="text" name="search_kw" id="filterSearchKw" class="filter-control" style="width:165px; height:21px; font-size:9.5px; padding:0 20px 0 6px;" placeholder="Filter Data / Cari Teks.." data-i18n-placeholder="ph_search_table" value="<?= htmlspecialchars($search_kw) ?>" onkeyup="filterTableInstant(this.value)">
                <i class="fa-solid fa-magnifying-glass" style="position:absolute; right:5px; top:5px; font-size:9.5px; color:var(--text-muted); pointer-events:none;"></i>
            </div>
            <?php if ($doc_aju !== ''): ?>
                <?php
                    $chipDocBc = !empty($dataRows) ? ($dataRows[0]['JENIS_DOC'] ?? $bc_filter) : ($bc_filter !== '%' ? $bc_filter : '');
                    $chipDocNo = !empty($dataRows) ? ($dataRows[0]['NO_DOC'] ?? '') : '';
                    $chipLabel = ($chipDocBc !== '' ? 'BC ' . $chipDocBc . ' · ' : '') . ($chipDocNo !== '' ? 'No. ' . $chipDocNo : 'AJU ' . substr($doc_aju, -8));
                ?>
                <span id="activeDocFilterChip" class="ant-badge" style="background:rgba(114,46,209,0.12); color:#722ed1; border:1px solid rgba(114,46,209,0.45); font-size:9.5px; padding:1px 7px; border-radius:10px; display:inline-flex; align-items:center; gap:5px; font-weight:600; height:21px;" title="Filter aktif untuk Nomor AJU: <?= htmlspecialchars($doc_aju) ?>">
                    <i class="fa-solid fa-filter"></i> <?= htmlspecialchars($chipLabel) ?>
                    <button type="button" onclick="clearDocAjuFilter()" style="background:none; border:none; color:inherit; cursor:pointer; font-weight:700; font-size:12px; line-height:1; padding:0 1px;" title="Hapus filter dokumen ini">&times;</button>
                </span>
            <?php endif; ?>
            <div style="display:inline-flex; align-items:center; gap:10px; padding-left:6px; border-left:1px solid var(--border-light);">
                <label style="display:inline-flex; align-items:center; gap:3px; font-size:9.5px; font-weight:600; color:var(--text-main); cursor:pointer; user-select:none; margin:0; white-space:nowrap;">
                    <input type="checkbox" id="chkGroupMode" value="1" <?= $group_mode ? 'checked' : '' ?> onchange="toggleGroupMode(this.checked)" style="cursor:pointer; width:12px; height:12px; margin:0;">
                    <span data-i18n="chk_group_mode">Tampilan Grup</span>
                </label>
                <label style="display:inline-flex; align-items:center; gap:3px; font-size:9.5px; font-weight:600; color:var(--text-main); cursor:pointer; user-select:none; margin:0; white-space:nowrap;">
                    <input type="checkbox" id="chkShowAjuNettoGross" value="1" <?= $show_ext ? 'checked' : '' ?> onchange="toggleAjuNettoGross(this.checked)" style="cursor:pointer; width:12px; height:12px; margin:0;">
                    <span data-i18n="chk_show_ext">Tampilkan No. AJU, Netto, Gross</span>
                </label>
            </div>
            <?= renderDecModeSelectHtml($dec_mode, 'chkDecMode1AB', $klas_filter ?? '') ?>
        </div>
    </form>

    <!-- INNER REPORT HEADER BANNER (Hanya tampil saat Print PDF & Save Excel) -->
    <div class="report-header-banner">
        <div class="banner-title" data-i18n="<?= $activeTab === '1a' ? 'rpt_1a' : 'rpt_1b' ?>"><?= $reportBannerTitle ?></div>
        <div class="banner-sub"><?= htmlspecialchars($cmp_name) ?> - <span data-i18n="lbl_periode">Periode:</span> <?= htmlspecialchars($tgl1) ?> <span data-i18n="lbl_to">s/d</span> <?= htmlspecialchars($tgl2) ?> (<?= $tgl_type === 'tgl_daftar' ? 'Acuan: Tgl Daftar' : 'Acuan: Tgl Aktual / TGL_PROSES' ?>)</div>
    </div>
    <?php elseif ($activeTab === '1d'): ?>
    <?php 
        $klasLabelTitle = 'Barang';
        $klasBannerKey  = 'rpt_1d_kla_all';
        if ($isRawMaterials) {
            $klasLabelTitle = $hasSpecificSubKlas ? ('Bahan Baku dan Bahan Penolong (' . $sub_klas . ')') : 'Bahan Baku dan Bahan Penolong';
            $klasBannerKey  = 'rpt_1d_kla_rm';
        } elseif ($isFinishedGoods) {
            $klasLabelTitle = $hasSpecificSubKlas ? ('Barang Jadi (' . $sub_klas . ')') : 'Barang Jadi';
            $klasBannerKey  = 'rpt_1d_kla_fg';
        } elseif ($isCapitalGoods) {
            $klasBannerKey  = 'rpt_1d_kla_cg';
            if ($hasSpecificSubKlas) {
                $klasLabelTitle = 'Mesin dan Peralatan (' . $sub_klas . ')';
            } else {
                $klasLabelTitle = 'Mesin dan Peralatan';
            }
        } elseif (in_array($klas_filter, ['Wastes', 'Waste', 'W'])) {
            $klasLabelTitle = 'Barang Sisa / Scrap';
            $klasBannerKey  = 'rpt_1d_kla_w';
        } elseif (in_array($klas_filter, ['Work In Progress', 'WIP', 'WI'])) {
            $klasLabelTitle = 'Barang Dalam Proses (WIP)';
            $klasBannerKey  = 'rpt_1d_kla_wip';
        }
        $reportBannerTitle = 'Laporan Pertanggungjawaban Mutasi ' . $klasLabelTitle;
        $stokI18nKey = 'stok_all';
        $stokSubAttr = '';
        if ($isRawMaterials) {
            $stokI18nKey = $hasSpecificSubKlas ? '' : 'stok_rm';
            $stokSubAttr = $hasSpecificSubKlas ? $sub_klas : '';
        } elseif ($isFinishedGoods) {
            $stokI18nKey = $hasSpecificSubKlas ? '' : 'stok_fg';
            $stokSubAttr = $hasSpecificSubKlas ? $sub_klas : '';
        } elseif ($isCapitalGoods) {
            if (!empty($sub_klas) && $sub_klas !== '%' && $sub_klas !== '-- SEMUA KLAS --') {
                $stokI18nKey = '';
                $stokSubAttr = $sub_klas;
            } else {
                $stokI18nKey = 'stok_cg';
            }
        } elseif (in_array($klas_filter, ['Wastes', 'Waste', 'W'])) {
            $stokI18nKey = 'stok_w';
        } elseif (in_array($klas_filter, ['Work In Progress', 'WIP', 'WI'])) {
            $stokI18nKey = 'stok_wip';
        }
    ?>
    <!-- ============================================================== -->
    <!-- TAB 1D: LAPORAN MUTASI BARANG (COMPACT 1-LINE TOOLBAR)         -->
    <!-- Sesuai D:\xampp\htdocs\bc3\1d_bb, 1d_bj, 1d_ma, 1d_s           -->
    <!-- ============================================================== -->
    <form method="GET" action="it_inventory.php" id="filterForm1D" class="filter-panel-1a filter-toolbar-wrap" onsubmit="showItInvLoader(window.ItInvI18n ? ItInvI18n.t('loader_data_msg') : 'Menarik data 1D - Mutasi Barang...');">
        <input type="hidden" name="tab" value="1d">
        <input type="hidden" name="theme" value="<?= htmlspecialchars($theme) ?>">
        <input type="hidden" name="cmp_id" value="<?= htmlspecialchars($cmp_id) ?>">
        <input type="hidden" name="reg_ver" id="inputRegVer1D" value="<?= htmlspecialchars($mutasi_reg_ver) ?>">

        <!-- BARIS 1: PERIODE + KLAS + SUB-KLAS + DEPT (PALING KANAN) + TOMBOL AKSI -->
        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px 10px; width:100%; flex-wrap:wrap;">
            <div style="display:flex; align-items:center; gap:5px 8px; flex:1 1 auto; flex-wrap:wrap; min-width:0;">
                <!-- PERIODE (MUTASI 1D: SELALU TGL_PROSES) -->
                <div style="display:inline-flex; align-items:center; gap:3px;">
                    <label style="font-size:9.5px; font-weight:600; color:var(--text-muted); margin:0; white-space:nowrap;" data-i18n="lbl_periode">Periode:</label>
                    <input type="date" name="tgl1" class="filter-control" style="width:112px; height:21px; font-size:9.5px; padding:0 3px;" value="<?= htmlspecialchars($tgl1) ?>">
                    <span style="font-size:9px; color:var(--text-muted);" data-i18n="lbl_to">-s/d-</span>
                    <input type="date" name="tgl2" class="filter-control" style="width:112px; height:21px; font-size:9.5px; padding:0 3px;" value="<?= htmlspecialchars($tgl2) ?>">
                </div>

                <!-- KLASIFIKASI -->
                <div style="display:inline-flex; align-items:center; gap:3px;">
                    <label style="font-size:9.5px; font-weight:600; color:var(--text-muted); margin:0; white-space:nowrap;" data-i18n="lbl_klas">Klas:</label>
                    <select name="klas" id="selectKlas1D" class="filter-control" style="width:125px; height:21px; font-size:9.5px; padding:0 3px;" onchange="handleKlasChange(this.value)">
                        <option value="Raw Materials" <?= $isRawMaterials ? 'selected' : '' ?> data-i18n-text="opt_klas_rm_full">Raw Materials (Bahan Baku &amp; Penolong)</option>
                        <option value="Finished Goods" <?= $isFinishedGoods ? 'selected' : '' ?> data-i18n-text="opt_klas_fg">Finished Goods</option>
                        <option value="Capital Goods" <?= $isCapitalGoods ? 'selected' : '' ?> data-i18n-text="opt_klas_cg">Capital Goods</option>
                        <option value="Wastes" <?= in_array($klas_filter, ['Wastes', 'Waste', 'W']) ? 'selected' : '' ?> data-i18n-text="opt_klas_w">Wastes</option>
                        <option value="Work In Progress" <?= in_array($klas_filter, ['Work In Progress', 'WIP', 'WI']) ? 'selected' : '' ?> data-i18n-text="opt_klas_wip">Work In Progress</option>
                        <option value="%" <?= ($klas_filter === '%' || empty($klas_filter)) ? 'selected' : '' ?> data-i18n-text="opt_all_klas">-- SEMUA KLAS --</option>
                    </select>
                </div>

                <!-- SUB-KLAS (TEPAT SETELAH KLAS) -->
                <div id="subKlasContainer" style="display:<?= $hasSubKlasGroup ? 'inline-flex' : 'none' ?>; align-items:center; gap:3px;">
                    <label style="font-size:9.5px; font-weight:600; color:var(--primary); margin:0; white-space:nowrap;" data-i18n="lbl_subklas">Sub-Klas:</label>
                    <select name="sub_klas" id="subKlasSelect" class="filter-control" style="width:125px; height:21px; font-size:9.5px; padding:0 3px; font-weight:600;" onchange="showItInvLoader(window.ItInvI18n ? ItInvI18n.t('loader_subklas') : 'Memfilter sub-klasifikasi...'); this.form.submit()">
                        <option value="%" <?= ($sub_klas === '%' || empty($sub_klas) || $sub_klas === '-- SEMUA KLAS --') ? 'selected' : '' ?> data-i18n-text="opt_all_klas">-- SEMUA KLAS --</option>
                        <?php foreach ($activeSubKlasOptions as $sOpt): ?>
                            <option value="<?= htmlspecialchars($sOpt) ?>" <?= $sub_klas === $sOpt ? 'selected' : '' ?>><?= htmlspecialchars($sOpt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- DEPARTEMEN FILTER (PALING KANAN) -->
                <?= renderItDeptSelectHtml($dept_filter, 'selectDept1D') ?>
            </div>

            <!-- RIGHT ACTION BUTTONS -->
            <div class="toolbar-actions-group">
                <?php if (!empty($is_admin)): ?>
                <div style="position:relative; display:inline-block;" id="adminToolsDropdownWrap">
                    <button type="button" class="ant-btn" onclick="toggleAdmin1DDropdown(event)" style="height:21px; font-size:9.5px; padding:0 8px; font-weight:700; background:#722ed1; border-color:#722ed1; color:#ffffff !important; display:inline-flex; align-items:center; gap:4px;" title="Menu Khusus Administrator (PowerBuilder Mutasi 1D)" data-i18n="btn_admin_tools">
                        <i class="fa-solid fa-wand-magic-sparkles"></i> 🛠️ Admin Tools (1D) <i class="fa-solid fa-caret-down" style="font-size:9px;"></i>
                    </button>
                    <div id="admin1DDropdownMenu" class="pb-context-menu" style="right:0; top:24px; min-width:215px;">
                        <div class="pb-context-menu-header" data-i18n="ctx_admin_hdr">Menu Khusus Admin</div>
                        <div class="pb-context-menu-item highlight" onclick="openFixStokMinusFromToolbar()" data-i18n="ctx_fix_minus_sel"><i class="fa-solid fa-circle-check"></i> Fix Stok Minus (Pilihan)</div>
                        <div class="pb-context-menu-item" onclick="batchFixAllStokMinus()" data-i18n="ctx_fix_minus_batch"><i class="fa-solid fa-bolt" style="color:#faad14;"></i> ⚡ Fix Semua Stok Minus (Batch)</div>
                        <div class="pb-context-menu-divider"></div>
                        <div class="pb-context-menu-item" onclick="openFixSalahKlasFromToolbar()" data-i18n="ctx_fix_klas"><i class="fa-solid fa-tags" style="color:#722ed1;"></i> Fix Salah Klas</div>
                        <div class="pb-context-menu-item" onclick="openFixKodeDobelFromToolbar()" data-i18n="ctx_fix_dobel"><i class="fa-solid fa-code-compare" style="color:#eb2f96;"></i> Fix Kode Dobel</div>
                        <div class="pb-context-menu-item" onclick="openFixSatuanBedaFromToolbar()" data-i18n="ctx_fix_satuan"><i class="fa-solid fa-scale-balanced" style="color:#fa8c16;"></i> Fix Satuan Beda</div>
                    </div>
                </div>
                <?php endif; ?>

                <button type="submit" class="ant-btn ant-btn-primary" style="height:21px; font-size:9.5px; padding:0 8px; font-weight:600; display:inline-flex; align-items:center; gap:4px;" data-i18n="btn_show">
                    <i class="fa-solid fa-desktop"></i> Tampilkan
                </button>
                <button type="button" class="ant-btn" onclick="resetColumnWidths()" title="Kembalikan ukuran kolom ke default bawaan" style="height:21px; font-size:9.5px; padding:0 6px; display:inline-flex; align-items:center; gap:3px;" data-i18n="btn_reset_col">
                    <i class="fa-solid fa-arrows-left-right-to-line"></i> Reset Kolom
                </button>
                <button type="button" class="ant-btn" onclick="printReport()" style="height:21px; font-size:9.5px; padding:0 8px; font-weight:600; background:#d4380d; border-color:#d4380d; color:#ffffff !important; display:inline-flex; align-items:center; gap:4px;" data-i18n="btn_print_pdf">
                    <i class="fa-solid fa-file-pdf"></i> Cetak ke PDF
                </button>
                <button type="button" class="ant-btn ant-btn-success" onclick="exportToExcelCustom('1d')" style="height:21px; font-size:9.5px; padding:0 8px; font-weight:600; display:inline-flex; align-items:center; gap:4px;" data-i18n="btn_export_xlsx">
                    <i class="fa-solid fa-file-excel"></i> Export ke XLSX
                </button>
            </div>
        </div>

        <!-- BARIS 2: PENCARIAN & CHECKBOX TAMPILKAN SEMUA STOK -->
        <div style="display:flex; align-items:center; gap:8px; width:100%; flex-wrap:wrap; padding-top:2px; border-top:1px dashed var(--border-light);">
            <div style="position:relative; display:inline-flex; align-items:center;">
                <input type="text" name="search_kw" id="filterSearchKw" class="filter-control" style="width:170px; height:21px; font-size:9.5px; padding:0 20px 0 6px;" placeholder="Filter Data / Cari Teks.." data-i18n-placeholder="ph_search_table" value="<?= htmlspecialchars($search_kw) ?>" onkeyup="filterTableInstant(this.value)">
                <i class="fa-solid fa-magnifying-glass" style="position:absolute; right:5px; top:5px; font-size:9.5px; color:var(--text-muted); pointer-events:none;"></i>
            </div>

            <div style="display:inline-flex; align-items:center; gap:4px; padding-left:6px; border-left:1px solid var(--border-light);">
                <input type="hidden" name="stok" value="N">
                <label style="display:inline-flex; align-items:center; gap:3px; font-size:9.5px; font-weight:600; color:var(--text-main); cursor:pointer; user-select:none; margin:0; white-space:nowrap;">
                    <input type="checkbox" name="stok" id="chkStok" value="Y" <?= $show_all_stok ? 'checked' : '' ?> onchange="showItInvLoader(window.ItInvI18n ? ItInvI18n.t('loader_stok') : 'Memuat ulang data stok...'); this.form.submit()" style="cursor:pointer; width:12px; height:12px; margin:0;">
                    <span <?= $stokI18nKey !== '' ? 'data-i18n="' . $stokI18nKey . '"' : 'data-i18n-stok-sub="' . htmlspecialchars($stokSubAttr) . '"' ?>><?= htmlspecialchars($stokCheckboxLabel) ?></span>
                </label>
            </div>
            <?= renderDecModeSelectHtml($dec_mode, 'chkDecMode1D', $klas_filter ?? '') ?>
            <div style="display:inline-flex; align-items:center; gap:4px; padding-left:8px; border-left:1px solid var(--border-light);">
                <label for="selRegVer1D" style="font-size:9.5px; font-weight:600; color:var(--text-muted); margin:0; white-space:nowrap;" data-i18n="lbl_reg_ver_1d">Format:</label>
                <select id="selRegVer1D" class="filter-control" style="height:21px; font-size:9.5px; font-weight:600; padding:0 5px; cursor:pointer;" onchange="toggle1DRegVersion(this.value)" title="Pilih tampilkan kolom Jumlah Barang (PER-6/BC/2023) atau sembunyikan (Versi Lama)">
                    <option value="per6" <?= $mutasi_reg_ver === 'per6' ? 'selected' : '' ?> data-i18n-text="opt_reg_per6">PER-6/BC/2023 (+ Kolom Jumlah)</option>
                    <option value="legacy" <?= $mutasi_reg_ver === 'legacy' ? 'selected' : '' ?> data-i18n-text="opt_reg_legacy">Versi Lama (Tanpa Kolom Jumlah)</option>
                </select>
            </div>
        </div>
    </form>

    <!-- INNER REPORT HEADER BANNER (Hanya tampil saat Print PDF & Save Excel) -->
    <div class="report-header-banner">
        <div class="banner-title"><span data-i18n="rpt_1d_prefix">Laporan Pertanggungjawaban Mutasi </span><span data-i18n="<?= $klasBannerKey ?>"><?= htmlspecialchars($klasLabelTitle) ?></span><?= ($hasSpecificSubKlas && !$isCapitalGoods && strpos($klasLabelTitle, $sub_klas) === false) ? ' (' . htmlspecialchars($sub_klas) . ')' : '' ?></div>
        <div class="banner-sub"><?= htmlspecialchars($cmp_name) ?> - <span data-i18n="lbl_periode">Periode:</span> <?= htmlspecialchars($tgl1) ?> <span data-i18n="lbl_to">s/d</span> <?= htmlspecialchars($tgl2) ?> (TGL_PROSES)</div>
    </div>
    <?php elseif ($activeTab === '1c'): ?>
    <?php 
        $reportBannerTitle = 'Laporan 1C - Posisi Barang Dalam Proses (WIP)';
    ?>
    <!-- ============================================================== -->
    <!-- TAB 1C: LAPORAN POSISI BARANG DALAM PROSES (WIP)               -->
    <!-- Compact 1-Line Toolbar Seragam dengan 1A, 1B, dan 1D           -->
    <!-- ============================================================== -->
    <form method="GET" action="it_inventory.php" id="filterForm1C" class="filter-panel-1a filter-toolbar-wrap" onsubmit="showItInvLoader(window.ItInvI18n ? ItInvI18n.t('loader_data_msg') : 'Menarik data 1C - Posisi Barang Dalam Proses (WIP)...');">
        <input type="hidden" name="tab" value="1c">
        <input type="hidden" name="theme" value="<?= htmlspecialchars($theme) ?>">
        <input type="hidden" name="cmp_id" value="<?= htmlspecialchars($cmp_id) ?>">

        <!-- LEFT CONTROLS -->
        <div class="toolbar-left-wrap">
            <!-- PERIODE / TANGGAL CUT-OFF -->
            <div style="display:inline-flex; align-items:center; gap:3px;">
                <label style="font-size:9.5px; font-weight:600; color:var(--text-muted); margin:0; white-space:nowrap;" data-i18n="lbl_cutoff">Tanggal Cut-off:</label>
                <input type="date" name="tgl2" class="filter-control" style="width:115px; height:21px; font-size:9.5px; padding:0 3px;" value="<?= htmlspecialchars($tgl2) ?>">
            </div>

            <!-- CARI / FILTER -->
            <div style="position:relative; display:inline-flex; align-items:center;">
                <input type="text" name="search_kw" id="filterSearchKw" class="filter-control" style="width:140px; height:21px; font-size:9.5px; padding:0 20px 0 5px;" placeholder="Filter Data / Cari Teks.." data-i18n-placeholder="ph_search_table" value="<?= htmlspecialchars($search_kw) ?>" onkeyup="filterTableInstant(this.value)">
                <i class="fa-solid fa-magnifying-glass" style="position:absolute; right:5px; top:5px; font-size:9.5px; color:var(--text-muted); pointer-events:none;"></i>
            </div>

            <!-- BADGES / CHIPS INLINE COMPACT -->
            <div style="display:inline-flex; align-items:center; gap:4px; padding-left:4px; border-left:1px solid var(--border-light);">
                <span id="rowCountBadge" class="ant-badge ant-badge-blue" style="font-size:9px;"><?= number_format($stats['total_rows']) ?> <span data-i18n="lbl_rows_unit">Baris</span></span>
                <span class="ant-badge ant-badge-green" style="font-size:9px;"><span data-i18n="lbl_wip_total_badge">Total WIP:</span> <?= fqty($stats['total_qty'], 'Work In Progress') ?></span>
            </div>
            <?= renderDecModeSelectHtml($dec_mode, 'chkDecMode1C', 'Work In Progress') ?>

            <!-- DEPT FILTER DI PALING KANAN -->
            <?= renderItDeptSelectHtml($dept_filter, 'selectDept1C') ?>
        </div>

        <!-- RIGHT ACTION BUTTONS -->
        <div class="toolbar-actions-group">
            <button type="submit" class="ant-btn ant-btn-primary" style="height:21px; font-size:9.5px; padding:0 8px; font-weight:600; display:inline-flex; align-items:center; gap:4px;" data-i18n="btn_show">
                <i class="fa-solid fa-desktop"></i> Tampilkan
            </button>
            <button type="button" class="ant-btn" onclick="resetColumnWidths()" title="Kembalikan ukuran kolom ke default bawaan" style="height:21px; font-size:9.5px; padding:0 6px; display:inline-flex; align-items:center; gap:3px;" data-i18n="btn_reset_col">
                <i class="fa-solid fa-arrows-left-right-to-line"></i> Reset Kolom
            </button>
            <button type="button" class="ant-btn" onclick="printReport()" style="height:21px; font-size:9.5px; padding:0 8px; font-weight:600; background:#d4380d; border-color:#d4380d; color:#ffffff !important; display:inline-flex; align-items:center; gap:4px;" data-i18n="btn_print_pdf">
                <i class="fa-solid fa-file-pdf"></i> Cetak ke PDF
            </button>
            <button type="button" class="ant-btn ant-btn-success" onclick="exportToExcelCustom('1c')" style="height:21px; font-size:9.5px; padding:0 8px; font-weight:600; display:inline-flex; align-items:center; gap:4px;" data-i18n="btn_export_xlsx">
                <i class="fa-solid fa-file-excel"></i> Export ke XLSX
            </button>
        </div>
    </form>

    <!-- INNER REPORT HEADER BANNER (Hanya tampil saat Print PDF & Save Excel) -->
    <div class="report-header-banner">
        <div class="banner-title" data-i18n="rpt_1c"><?= $reportBannerTitle ?></div>
        <div class="banner-sub"><?= htmlspecialchars($cmp_name) ?> - <span data-i18n="lbl_cutoff">Tanggal Cut-off:</span> <?= htmlspecialchars($tgl2) ?></div>
    </div>
    <?php else: ?>
    <!-- FILTER BAR FOR OTHER TABS (LOG) -->
    <form method="GET" action="it_inventory.php" class="filter-panel" onsubmit="showItInvLoader(window.ItInvI18n ? ItInvI18n.t('loader_data_msg') : 'Menarik data Log Perubahan...');">
        <input type="hidden" name="tab" value="<?= htmlspecialchars($activeTab) ?>">
        <input type="hidden" name="theme" value="<?= htmlspecialchars($theme) ?>">
        <input type="hidden" name="cmp_id" value="<?= htmlspecialchars($cmp_id) ?>">

        <div class="filter-col">
            <label data-i18n="lbl_req_start">Tanggal Request Awal</label>
            <input type="date" name="tgl1" class="filter-control" value="<?= htmlspecialchars($tgl1) ?>">
        </div>
        <div class="filter-col">
            <label data-i18n="lbl_req_end">Tanggal Request Akhir</label>
            <input type="date" name="tgl2" class="filter-control" value="<?= htmlspecialchars($tgl2) ?>">
        </div>

        <div class="filter-col">
            <label data-i18n="lbl_search_kw">Kata Kunci Cari</label>
            <input type="text" name="search_kw" class="filter-control" style="width: 160px;" placeholder="Ketik kata kunci..." data-i18n-placeholder="ph_search_log" value="<?= htmlspecialchars($search_kw) ?>">
        </div>

        <button type="submit" class="ant-btn ant-btn-primary" data-i18n="btn_load_data">
            <i class="fa-solid fa-magnifying-glass"></i> Muat Data
        </button>
        <a href="it_inventory.php?tab=<?= $activeTab ?>&theme=<?= $theme ?>" class="ant-btn" onclick="showItInvLoader(window.ItInvI18n ? ItInvI18n.t('loader_data_msg') : 'Memuat ulang data Log...');" data-i18n="btn_reset">
            <i class="fa-solid fa-rotate-left"></i> Reset
        </a>
        <button type="button" class="ant-btn ant-btn-success" onclick="exportToExcel('<?= $activeTab ?>')" title="Simpan sebagai file Excel (.xlsx)" data-i18n="btn_export_xlsx">
            <i class="fa-solid fa-file-excel"></i> Export ke XLSX
        </button>
        <button type="button" class="ant-btn" onclick="exportTableToCSV('<?= $activeTab ?>')" title="Unduh CSV">
            <i class="fa-solid fa-file-csv"></i> CSV
        </button>
        <button type="button" class="ant-btn" onclick="copyTableClipboard()" title="Salin data ke clipboard" data-i18n="btn_copy_grid">
            <i class="fa-solid fa-clipboard"></i> Copy Grid
        </button>
    </form>

    <!-- KPI CHIPS SUMMARY -->
    <div class="kpi-container">
        <div class="kpi-chip">
            <span class="kpi-label" data-i18n="lbl_total_data">Total Data:</span>
            <span class="kpi-val"><?= number_format($stats['total_rows']) ?> <span data-i18n="lbl_rows_unit">Baris</span></span>
        </div>
    </div>

    <!-- TABLE SEARCH & SORT TOOLBAR -->
    <div style="display:flex; justify-content:space-between; align-items:center; padding:7px 12px; background:var(--bg-filter); border:1px solid var(--border-card); border-bottom:none; border-radius:4px 4px 0 0; gap:10px; flex-wrap:wrap; margin-top:8px;">
        <div style="display:flex; align-items:center; gap:8px;">
            <i class="fa-solid fa-bolt" style="color:#faad14; font-size:12px;"></i>
            <input type="text" id="tableFilterInput" class="filter-control" placeholder="Cari instan di tabel (semua kolom)..." data-i18n-placeholder="ph_instant_search" onkeyup="filterTableInstant()" style="width: 240px; padding:3px 8px;">
            <span id="rowCountBadge" class="ant-badge ant-badge-blue"><?= count($dataRows) ?> <span data-i18n="lbl_rows_data">Baris Data</span></span>
            <button type="button" class="ant-btn" onclick="clearTableFilter()" style="height:22px; padding:0 6px; font-size:10px;">&times; Clear</button>
        </div>
        <div style="font-size:10.5px; color:var(--text-muted); display:flex; align-items:center; gap:12px;">
            <span data-i18n="lbl_sort_hint"><i class="fa-regular fa-lightbulb" style="color:#faad14;"></i> Klik judul kolom untuk mengurutkan (Sort &#9650;&#9660;)</span>
            <button type="button" class="ant-btn ant-btn-success" onclick="exportToExcel('<?= $activeTab ?>')" style="height:23px; font-weight:600; padding:0 8px;" data-i18n="btn_save_excel_sm">
                <i class="fa-solid fa-file-excel"></i> Save Excel (.xlsx)
            </button>
        </div>
    </div>
    <?php endif; ?>
    <!-- MAIN DATA TABLE -->
    <div class="ant-table-wrapper" style="border-top-left-radius:0; border-top-right-radius:0;">
        <div class="table-scroll">
            <table class="ant-table" id="mainDataTable">
                <thead>
                <?php if (in_array($activeTab, ['1a', '1b'])): ?>
                    <?php 
                        $partnerHeader = ($activeTab === '1a') ? 'Pengirim Barang' : 'Penerima Barang';
                        $buktiHeader   = ($activeTab === '1a') ? 'Bukti Penerimaan' : 'Bukti Pengeluaran';
                    ?>
                    <tr>
                        <th rowspan="2" class="th-leaf" data-col="0" style="width:32px; min-width:30px; text-align:center;" data-i18n="th_no">No.</th>
                        <th colspan="3" style="text-align:center;" data-i18n="th_customs_doc_grp">Dokumen Pabean</th>
                        <th colspan="2" style="text-align:center;" data-i18n="<?= $activeTab === '1a' ? 'th_receipt_1a' : 'th_receipt_1b' ?>"><?= $buktiHeader ?></th>
                        <th rowspan="2" class="th-leaf col-partner" data-col="6" style="width:140px; min-width:80px;" data-i18n="<?= $activeTab === '1a' ? 'th_shipper_1a' : 'th_consignee_1b' ?>"><?= $partnerHeader ?></th>
                        <th rowspan="2" class="th-leaf" data-col="7" style="width:95px; min-width:65px;" data-i18n="th_item_code">Kode Barang</th>
                        <th rowspan="2" class="th-leaf" data-col="8" style="width:72px; min-width:60px;" data-i18n="th_hs_code">HS Kode</th>
                        <th rowspan="2" class="th-leaf" data-col="9" style="width:175px; min-width:85px;" data-i18n="th_item_name">Nama Barang</th>
                        <th rowspan="2" class="th-leaf" data-col="10" style="width:96px; min-width:75px; text-align:center;" data-i18n="th_dept">Departemen</th>
                        <th rowspan="2" class="th-leaf" data-col="11" style="width:90px; min-width:80px;" data-i18n="th_klas">Klasifikasi</th>
                        <th rowspan="2" class="th-leaf" data-col="12" style="width:45px; min-width:40px; text-align:center;" data-i18n="th_sat_short">Sat</th>
                        <th rowspan="2" class="th-leaf" data-col="13" style="width:70px; min-width:60px; text-align:right;" data-i18n="th_qty_short">Jumlah</th>
                        <th rowspan="2" class="th-leaf" data-col="14" style="width:45px; min-width:40px; text-align:center;" data-i18n="th_curr">Kurs</th>
                        <th rowspan="2" class="th-leaf" data-col="15" style="width:85px; min-width:75px; text-align:right;" data-i18n="th_val">Nilai</th>
                        <th rowspan="2" class="th-leaf" data-col="16" style="width:95px; min-width:85px; text-align:right;" data-i18n="th_idr_price">Harga Rupiah</th>
                        <th rowspan="2" class="th-leaf col-ext col-ext-aju" data-col="17" style="width:180px; min-width:160px; text-align:center; <?= !$show_ext ? 'display:none;' : '' ?>" data-i18n="th_aju_no">No. AJU</th>
                        <th rowspan="2" class="th-leaf col-ext col-ext-netto" data-col="18" style="width:65px; min-width:55px; text-align:right; <?= !$show_ext ? 'display:none;' : '' ?>" data-i18n="th_netto">Netto</th>
                        <th rowspan="2" class="th-leaf col-ext col-ext-gross" data-col="19" style="width:65px; min-width:55px; text-align:right; <?= !$show_ext ? 'display:none;' : '' ?>" data-i18n="th_gross">Gross</th>
                    </tr>
                    <tr>
                        <th class="th-leaf" data-col="1" style="width:45px; min-width:40px; text-align:center;" data-i18n="th_type">Jenis</th>
                        <th class="th-leaf" data-col="2" style="width:70px; min-width:60px;" data-i18n="th_number">Nomor</th>
                        <th class="th-leaf" data-col="3" style="width:78px; min-width:70px; text-align:center;" data-i18n="th_date">Tanggal</th>
                        <th class="th-leaf col-nobukti" data-col="4" style="width:160px; min-width:110px;" data-i18n="th_number">Nomor</th>
                        <th class="th-leaf" data-col="5" style="width:78px; min-width:70px; text-align:center;" data-i18n="th_date">Tanggal</th>
                    </tr>
                <?php elseif ($activeTab === '1c'): ?>
                    <tr>
                        <th class="th-leaf" data-col="0" style="width:35px; min-width:30px; text-align:center;" data-i18n="th_no">No</th>
                        <th class="th-leaf" data-col="1" style="width:130px; min-width:95px;" data-i18n="th_item_code">Kode Barang</th>
                        <th class="th-leaf" data-col="2" style="width:240px; min-width:160px;" data-i18n="th_item_desc_1c">Uraian Barang</th>
                        <th class="th-leaf" data-col="3" style="width:105px; min-width:80px; text-align:center;" data-i18n="th_dept">Departemen</th>
                        <th class="th-leaf" data-col="4" style="width:115px; min-width:85px;" data-i18n="th_model">Model</th>
                        <th class="th-leaf" data-col="5" style="width:60px; min-width:45px; text-align:center;" data-i18n="th_unit">Satuan</th>
                        <th class="th-leaf" data-col="6" style="width:120px; min-width:85px; text-align:right;" data-i18n="th_wip_qty">Jumlah Stok WIP</th>
                        <th class="th-leaf" data-col="7" style="width:90px; min-width:70px; text-align:center;" data-i18n="th_status">Status</th>
                    </tr>
                <?php elseif ($activeTab === '1d'): ?>
                    <tr>
                        <th class="th-leaf" data-col="0" style="width:32px; min-width:28px; text-align:center;" data-i18n="th_no">No.</th>
                        <th class="th-leaf" data-col="1" style="width:95px; min-width:65px; text-align:center;" data-i18n="th_item_code">Kode Barang</th>
                        <th class="th-leaf" data-col="2" style="width:190px; min-width:85px;" data-i18n="th_item_name">Nama Barang</th>
                        <th class="th-leaf" data-col="3" style="width:96px; min-width:75px; text-align:center;" data-i18n="th_dept">Departemen</th>
                        <th class="th-leaf" data-col="4" style="width:45px; min-width:38px; text-align:center;" data-i18n="th_unit">Satuan</th>
                        <th class="th-leaf col-1d-jml" data-col="5" style="width:68px; min-width:50px; text-align:right;<?= $mutasi_reg_ver === 'legacy' ? ' display:none;' : '' ?>" data-i18n="th_1d_stok">Jumlah<br>Barang</th>
                        <th class="th-leaf" data-col="6" style="width:74px; min-width:55px; text-align:right;"><u data-i18n="th_1d_awal">Saldo Awal</u><br><span style="font-weight:normal; font-size:8.5px;"><?= htmlspecialchars($tgl1) ?></span></th>
                        <th class="th-leaf" data-col="7" style="width:68px; min-width:50px; text-align:right;" data-i18n="th_1d_masuk">Pemasukan</th>
                        <th class="th-leaf" data-col="8" style="width:68px; min-width:50px; text-align:right;" data-i18n="th_1d_keluar">Pengeluaran</th>
                        <th class="th-leaf" data-col="9" style="width:65px; min-width:50px; text-align:right;" data-i18n="th_1d_adj">Penyesuaian</th>
                        <th class="th-leaf" data-col="10" style="width:74px; min-width:55px; text-align:right;"><u data-i18n="th_1d_akhir">Saldo Akhir</u><br><span style="font-weight:normal; font-size:8.5px;"><?= htmlspecialchars($tgl2) ?></span></th>
                        <th class="th-leaf" data-col="11" style="width:68px; min-width:50px; text-align:right;" data-i18n="th_1d_so">Stok Opname</th>
                        <th class="th-leaf" data-col="12" style="width:62px; min-width:48px; text-align:right;" data-i18n="th_1d_selisih">Selisih</th>
                        <th class="th-leaf" data-col="13" style="width:82px; min-width:60px; text-align:center;" data-i18n="th_1d_ket">Keterangan</th>
                    </tr>
                <?php elseif ($activeTab === 'log'): ?>
                    <tr>
                        <th style="width:30px; text-align:center;" data-i18n="th_no">No</th>
                        <th data-i18n="log_req_date">Tgl Request</th>
                        <th data-i18n="th_bc_doc">Dokumen BC</th>
                        <th data-i18n="th_aju_no">Nomor Aju</th>
                        <th data-i18n="log_entity">Nama Entitas / Perusahaan</th>
                        <th data-i18n="log_req_user">User Request</th>
                        <th data-i18n="log_reason">Alasan Unposting</th>
                        <th style="text-align:center;" data-i18n="th_status">Status</th>
                        <th data-i18n="log_appv_user">User Appv</th>
                        <th data-i18n="log_appv_date">Tgl Appv</th>
                        <th style="text-align:center;" data-i18n="log_archive">Arsip Revisi</th>
                    </tr>
                <?php endif; ?>
                </thead>
                <tbody>
                <?php if (in_array($activeTab, ['1a', '1b'])): ?>
                    <?php if (empty($dataRows)): ?>
                        <tr>
                            <td colspan="20" style="text-align:center; padding: 24px; color: var(--text-muted);">
                                Tidak ada data yang ditemukan untuk kriteria filter ini.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php
                        $rowNo = 1;
                        $groupNo = 0;
                        $lastGroupKey = null;

                        // Hitung jumlah baris dalam setiap grup (untuk atribut rowspan merge cell)
                        $groupCounts = [];
                        foreach ($dataRows as $r) {
                            $gk = trim($r['JENIS_DOC'] ?? '') . '::' . trim($r['NO_DOC'] ?? '') . '::' . trim($r['TGL_DOC'] ?? '') . '::' . trim($r['NO_BUKTI'] ?? '') . '::' . trim($r['NO_AJU'] ?? '');
                            if (!isset($groupCounts[$gk])) {
                                $groupCounts[$gk] = 0;
                            }
                            $groupCounts[$gk]++;
                        }

                        foreach ($dataRows as $idx => $r):
                            $groupKey = trim($r['JENIS_DOC'] ?? '') . '::' . trim($r['NO_DOC'] ?? '') . '::' . trim($r['TGL_DOC'] ?? '') . '::' . trim($r['NO_BUKTI'] ?? '') . '::' . trim($r['NO_AJU'] ?? '');
                            $isFirstInGroup = ($groupKey !== $lastGroupKey);
                            if ($isFirstInGroup) {
                                $groupNo++;
                                $lastGroupKey = $groupKey;
                            }
                            $currentGroupSpan = $groupCounts[$groupKey] ?? 1;

                            $jenisDoc = htmlspecialchars($r['JENIS_DOC'] ?? '-');
                            $noDoc    = htmlspecialchars($r['NO_DOC'] ?? '-');
                            $tglDoc   = htmlspecialchars($r['TGL_DOC'] ?? '-');

                            // Nomor Bukti Penerimaan/Pengeluaran
                            $rawBukti = trim($r['NO_BUKTI'] ?? '-');
                            $noBukti = htmlspecialchars($rawBukti);

                            $tglBukti = htmlspecialchars($r['TGL_BUKTI'] ?? '-');
                            $partner  = htmlspecialchars(($activeTab === '1a') ? ($r['VENDOR'] ?? ($r['NAMA_PENERIMA_BARANG'] ?? '-')) : ($r['NAMA_PENERIMA_BARANG'] ?? ($r['VENDOR'] ?? '-')));
                            $kodeBrg  = htmlspecialchars($r['KODE_BARANG'] ?? '-');
                            $hsKode   = htmlspecialchars($r['POS_TARIF'] ?? '-');
                            $namaBrg  = htmlspecialchars($r['NAMA_BARANG'] ?? '-');
                            $lokasiDept = trim((string)($r['LOKASI'] ?? ''));
                            $klas     = htmlspecialchars($r['KLAS'] ?? '-');
                            $satuan   = htmlspecialchars($r['SATUAN'] ?? '-');
                            $kurs     = htmlspecialchars($r['KODE_VALUTA'] ?? 'IDR');
                            $noAju    = htmlspecialchars($r['NO_AJU'] ?? '-');

                            $qtyVal    = (float)($r['JUMLAH'] ?? 0);
                            $qtyDec    = resolveQtyDecimals($r['KLAS'] ?? '');
                            $qtyDisp   = fqty($qtyVal, $r['KLAS'] ?? '');
                            $qtyIsZero = isZeroQty($qtyVal);

                            $nilaiVal  = (float)($r['NILAI'] ?? 0);
                            $nilaiDisp = (fmod($nilaiVal, 1) == 0) ? number_format($nilaiVal, 0) : number_format($nilaiVal, 2);

                            $hargaPnyVal  = (float)($r['HARGA_PENYERAHAN'] ?? 0);
                            $hargaPnyDisp = (fmod($hargaPnyVal, 1) == 0) ? number_format($hargaPnyVal, 0) : number_format($hargaPnyVal, 2);

                            $nettoVal  = (float)($r['NETTO'] ?? 0);
                            $nettoDisp = number_format($nettoVal, 2);

                            $grossVal  = (float)($r['GROSS'] ?? 0);
                            $grossDisp = number_format($grossVal, 2);
                            $noUrutVal = $group_mode ? $groupNo : $rowNo;
                        ?>
                        <tr data-row-idx="<?= $idx ?>"
                            data-group-no="<?= $groupNo ?>"
                            data-row-no="<?= $rowNo ?>"
                            data-is-first="<?= $isFirstInGroup ? '1' : '0' ?>"
                            data-group-span="<?= $currentGroupSpan ?>"
                            onclick="selectReportRow(this)">

                            <!-- No. Urut (Merge Cell saat Group Mode) -->
                            <td class="col-no col-grp-no" data-orig-text="<?= $rowNo ?>" data-export-type="int" data-export-raw="<?= $noUrutVal ?>"
                                <?= ($group_mode && $currentGroupSpan > 1 && $isFirstInGroup) ? 'rowspan="' . $currentGroupSpan . '"' : '' ?>
                                style="text-align:center; color:var(--text-muted); <?= ($group_mode && !$isFirstInGroup) ? 'display:none;' : '' ?> <?= ($group_mode && $isFirstInGroup) ? 'vertical-align:top;' : '' ?>">
                                <div class="grp-sticky-inner"><?= $noUrutVal ?></div>
                            </td>

                            <!-- Dokumen Pabean: Jenis (Merge Cell saat Group Mode) -->
                            <td class="col-grp col-jenis" data-orig-text="<?= $jenisDoc ?>" data-export-type="str" data-export-raw="<?= $jenisDoc ?>"
                                <?= ($group_mode && $currentGroupSpan > 1 && $isFirstInGroup) ? 'rowspan="' . $currentGroupSpan . '"' : '' ?>
                                title="Tgl Proses Aktual: <?= htmlspecialchars($r['TGL_PROSES'] ?? '-') ?>"
                                style="text-align:center; <?= ($group_mode && !$isFirstInGroup) ? 'display:none;' : '' ?> <?= ($group_mode && $isFirstInGroup) ? 'vertical-align:top;' : '' ?>">
                                <div class="grp-sticky-inner"><?= $jenisDoc ?></div>
                            </td>

                            <!-- Dokumen Pabean: Nomor Pendaftaran (Merge Cell saat Group Mode) -->
                            <td class="col-grp col-nodoc" data-orig-text="<?= $noDoc ?>" data-export-type="str" data-export-raw="<?= $noDoc ?>"
                                <?= ($group_mode && $currentGroupSpan > 1 && $isFirstInGroup) ? 'rowspan="' . $currentGroupSpan . '"' : '' ?>
                                style="font-weight:600; <?= ($group_mode && !$isFirstInGroup) ? 'display:none;' : '' ?> <?= ($group_mode && $isFirstInGroup) ? 'vertical-align:top;' : '' ?>">
                                <div class="grp-sticky-inner"><?= $noDoc ?></div>
                            </td>

                            <!-- Dokumen Pabean: Tanggal Pendaftaran (Merge Cell saat Group Mode) -->
                            <td class="col-grp col-tgldoc" data-orig-text="<?= $tglDoc ?>" data-export-type="str" data-export-raw="<?= $tglDoc ?>"
                                <?= ($group_mode && $currentGroupSpan > 1 && $isFirstInGroup) ? 'rowspan="' . $currentGroupSpan . '"' : '' ?>
                                title="Tgl Proses Aktual: <?= htmlspecialchars($r['TGL_PROSES'] ?? '-') ?>"
                                style="text-align:center; <?= ($group_mode && !$isFirstInGroup) ? 'display:none;' : '' ?> <?= ($group_mode && $isFirstInGroup) ? 'vertical-align:top;' : '' ?>">
                                <div class="grp-sticky-inner"><?= $tglDoc ?></div>
                            </td>

                            <!-- Bukti Penerimaan/Pengeluaran: Nomor (Merge Cell saat Group Mode) -->
                            <td class="col-grp col-nobukti" data-orig-text="<?= $noBukti ?>" data-export-type="str" data-export-raw="<?= $noBukti ?>"
                                <?= ($group_mode && $currentGroupSpan > 1 && $isFirstInGroup) ? 'rowspan="' . $currentGroupSpan . '"' : '' ?>
                                style="max-width:170px; <?= ($group_mode && !$isFirstInGroup) ? 'display:none;' : '' ?> <?= ($group_mode && $isFirstInGroup) ? 'vertical-align:top;' : '' ?>" title="<?= htmlspecialchars($rawBukti) ?>">
                                <div class="grp-sticky-inner"><?= $noBukti ?></div>
                            </td>

                            <!-- Bukti Penerimaan/Pengeluaran: Tanggal (Merge Cell saat Group Mode) -->
                            <td class="col-grp col-tglbukti" data-orig-text="<?= $tglBukti ?>" data-export-type="str" data-export-raw="<?= $tglBukti ?>"
                                <?= ($group_mode && $currentGroupSpan > 1 && $isFirstInGroup) ? 'rowspan="' . $currentGroupSpan . '"' : '' ?>
                                title="Tgl Proses Aktual: <?= htmlspecialchars($r['TGL_PROSES'] ?? '-') ?>"
                                style="text-align:center; <?= ($group_mode && !$isFirstInGroup) ? 'display:none;' : '' ?> <?= ($group_mode && $isFirstInGroup) ? 'vertical-align:top;' : '' ?>">
                                <div class="grp-sticky-inner"><?= $tglBukti ?></div>
                            </td>

                            <!-- Pengirim / Penerima Barang (Merge Cell saat Group Mode) -->
                            <td class="col-grp col-partner col-wrap-text" data-col="6" data-orig-text="<?= $partner ?>" data-export-type="str" data-export-raw="<?= $partner ?>"
                                <?= ($group_mode && $currentGroupSpan > 1 && $isFirstInGroup) ? 'rowspan="' . $currentGroupSpan . '"' : '' ?>
                                style="max-width:155px; <?= ($group_mode && !$isFirstInGroup) ? 'display:none;' : '' ?> <?= ($group_mode && $isFirstInGroup) ? 'vertical-align:top;' : '' ?>" title="<?= $partner ?>">
                                <div class="grp-sticky-inner"><?= $partner ?></div>
                            </td>

                            <!-- Rincian Barang (Item Level - Selalu Tampil Tiap Baris) -->
                            <td data-col="7" class="col-wrap-text col-1d-kode" data-export-type="str" data-export-raw="<?= $kodeBrg ?>" style="font-family:monospace; font-weight:600; color:var(--primary);"><?= $kodeBrg ?></td>
                            <td data-col="8" data-export-type="str" data-export-raw="<?= $hsKode ?>"><?= $hsKode ?></td>
                            <td data-col="9" class="col-wrap-text col-1d-nama" data-export-type="str" data-export-raw="<?= $namaBrg ?>"><?= $namaBrg ?></td>
                            <td data-col="10" style="text-align:center;" data-export-type="str" data-export-raw="<?= htmlspecialchars($lokasiDept !== '' ? $lokasiDept : '-') ?>"><?= renderItDeptBadge($lokasiDept) ?></td>
                            <td data-col="11" data-export-type="str" data-export-raw="<?= $klas ?>"><?= renderKlasBadge($klas, $tipeColorMap) ?></td>
                            <td data-col="12" style="text-align:center;" data-export-type="str" data-export-raw="<?= $satuan ?>"><?= $satuan ?></td>
                            <td data-col="13" class="<?= $qtyIsZero ? 'num-zero' : '' ?>" style="text-align:right; <?= $qtyIsZero ? '' : 'font-weight:600;' ?>" data-export-type="num" data-export-raw="<?= $qtyVal ?>" data-export-decimals="<?= $qtyDec ?>"><?= $qtyDisp ?></td>
                            <td data-col="14" style="text-align:center;" data-export-type="str" data-export-raw="<?= $kurs ?>"><?= $kurs ?></td>
                            <td data-col="15" style="text-align:right; font-weight:600; color:#52c41a;" data-export-type="num" data-export-raw="<?= $nilaiVal ?>"><?= $nilaiDisp ?></td>
                            <td data-col="16" style="text-align:right; font-weight:600;" data-export-type="num" data-export-raw="<?= $hargaPnyVal ?>"><?= $hargaPnyDisp ?></td>

                            <!-- No. AJU (Merge Cell saat Group Mode & Ikut Toggle Hide) -->
                            <td data-col="17" class="col-ext col-ext-aju col-grp" data-orig-text="<?= $noAju ?>" data-export-type="str" data-export-raw="<?= $noAju ?>"
                                <?= ($group_mode && $currentGroupSpan > 1 && $isFirstInGroup) ? 'rowspan="' . $currentGroupSpan . '"' : '' ?>
                                style="text-align:center; font-family:monospace; <?= !$show_ext ? 'display:none;' : (($group_mode && !$isFirstInGroup) ? 'display:none;' : '') ?> <?= ($group_mode && $isFirstInGroup) ? 'vertical-align:top;' : '' ?>">
                                <div class="grp-sticky-inner"><?= $noAju ?></div>
                            </td>
                            <td data-col="18" class="col-ext col-ext-netto" style="text-align:right; <?= !$show_ext ? 'display:none;' : '' ?>" data-export-type="num" data-export-raw="<?= $nettoVal ?>">
                                <?= $nettoDisp ?>
                            </td>
                            <td data-col="19" class="col-ext col-ext-gross" style="text-align:right; <?= !$show_ext ? 'display:none;' : '' ?>" data-export-type="num" data-export-raw="<?= $grossVal ?>">
                                <?= $grossDisp ?>
                            </td>
                        </tr>
                        <?php $rowNo++; endforeach; ?>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if (empty($dataRows)): ?>
                        <tr>
                            <td colspan="21" style="text-align:center; padding: 24px; color: var(--text-muted);" data-i18n="empty_table">
                                Tidak ada data yang ditemukan untuk kriteria filter ini.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php $no = 1; foreach ($dataRows as $r): ?>
                            <?php if ($activeTab === '1c'): ?>
                                <?php
                                    $wipNo = $no++;
                                    $wipKode = htmlspecialchars($r['KODE_BARANG'] ?? '-');
                                    $wipNama = htmlspecialchars($r['URAIAN'] ?? '-');
                                    $wipDept = trim((string)($r['LOKASI'] ?? ''));
                                    $wipModel = htmlspecialchars($r['MODEL'] ?? '-');
                                    $wipSat = htmlspecialchars($r['KODE_SATUAN'] ?? '-');
                                    $wipQty = (float)($r['JUMLAH'] ?? 0);
                                    $wipDec = resolveQtyDecimals('Work In Progress');
                                    $wipZero = isZeroQty($wipQty);
                                ?>
                                <tr>
                                    <td data-col="0" style="text-align:center; color: var(--text-muted);" data-export-type="int" data-export-raw="<?= $wipNo ?>"><?= $wipNo ?></td>
                                    <td data-col="1" style="font-family:monospace; font-weight:600; color:var(--primary);" data-export-type="str" data-export-raw="<?= $wipKode ?>"><?= $wipKode ?></td>
                                    <td data-col="2" class="col-wrap-text" data-export-type="str" data-export-raw="<?= $wipNama ?>"><?= $wipNama ?></td>
                                    <td data-col="3" style="text-align:center;" data-export-type="str" data-export-raw="<?= htmlspecialchars($wipDept !== '' ? $wipDept : '-') ?>"><?= renderItDeptBadge($wipDept) ?></td>
                                    <td data-col="4" style="text-align:center;" data-export-type="str" data-export-raw="<?= $wipModel ?>"><?= $wipModel ?></td>
                                    <td data-col="5" style="text-align:center;" data-export-type="str" data-export-raw="<?= $wipSat ?>"><?= $wipSat ?></td>
                                    <td data-col="6" class="<?= $wipZero ? 'num-zero' : '' ?>" style="text-align:right; <?= $wipZero ? '' : 'font-weight:700; color:#1890ff;' ?>" data-export-type="num" data-export-raw="<?= $wipQty ?>" data-export-decimals="<?= $wipDec ?>"><?= fqty($wipQty, 'Work In Progress') ?></td>
                                    <td data-col="7" style="text-align:center;" data-export-type="str" data-export-raw="Aktif di WIP"><span class="ant-badge ant-badge-green" style="font-size:8.5px; padding:1px 5px;" data-i18n="badge_wip_active">Aktif di WIP</span></td>
                                </tr>
                            <?php elseif ($activeTab === '1d'): ?>
                                <?php
                                    $row1dNo  = $no++;
                                    $kodeBrg = htmlspecialchars($r['KODE_BARANG'] ?? '-');
                                    $namaBrg = htmlspecialchars($r['URAIAN'] ?? '-');
                                    $lokasiDept = trim((string)($r['LOKASI'] ?? ''));
                                    $satuan  = htmlspecialchars($r['KODE_SATUAN'] ?? '-');
                                    $stokJml = (float)($r['STOK'] ?? 0);
                                    $saldoAwal = (float)($r['AWAL'] ?? 0);
                                    $masuk     = (float)($r['MASUK'] ?? 0);
                                    $keluar    = (float)($r['KELUAR'] ?? 0);
                                    $adj       = (float)($r['ADJ'] ?? 0);
                                    $saldoAkhir = (float)($r['AKHIR'] ?? 0);
                                    $so        = (float)($r['SO'] ?? 0);
                                    $selisih   = (float)($r['SELISIH'] ?? 0);

                                    $row1dKlas = trim((string)($r['KLAS'] ?? ($klasVal ?? ($klas_filter ?? ''))));
                                    $row1dDec  = resolveQtyDecimals($row1dKlas);

                                    if (abs($selisih) < 0.0001) { $selisih = 0.0; }
                                    $ket = '';
                                    if ($selisih == 0) { $ket = 'Sesuai'; }
                                    elseif ($selisih > 0) { $ket = 'Selisih Lebih'; }
                                    elseif ($selisih < 0) { $ket = 'Selisih Kurang'; }
                                    $hasSoData = !($so == 0 && $selisih == 0 && $adj == 0);
                                    if (!$hasSoData) {
                                        $ket = '';
                                    }

                                    $stokZero    = isZeroQty($stokJml);
                                    $awalZero    = isZeroQty($saldoAwal);
                                    $masukZero   = isZeroQty($masuk);
                                    $keluarZero  = isZeroQty($keluar);
                                    $adjZero     = isZeroQty($adj);
                                    $akhirZero   = isZeroQty($saldoAkhir);
                                    $soZero      = isZeroQty($so);
                                    $selisihZero = isZeroQty($selisih);
                                    $isRowZeroAll = ($stokZero && $awalZero && $masukZero && $keluarZero && $adjZero && $akhirZero);

                                    $soDisp = $hasSoData ? fqty($so, $row1dKlas) : '';
                                    $selisihDisp = $hasSoData ? fqty($selisih, $row1dKlas) : '';
                                    $adjDisp = fqty($adj, $row1dKlas);
                                    $trClass = ($saldoAkhir < 0) ? 'row-stok-minus' : ($isRowZeroAll ? 'row-zero-all' : '');
                                    $hasDeptBadge = ($lokasiDept !== '' && $lokasiDept !== '-');
                                    $ketBadgeHtml = '-';
                                    if ($ket === 'Sesuai') {
                                        $ketBadgeHtml = '<span class="ant-badge ant-badge-green" data-i18n="badge_sesuai">Sesuai</span>';
                                    } elseif ($ket === 'Selisih Lebih') {
                                        $ketBadgeHtml = '<span class="ant-badge ant-badge-blue" data-i18n="badge_lebih">Selisih Lebih</span>';
                                    } elseif ($ket === 'Selisih Kurang') {
                                        $ketBadgeHtml = '<span class="ant-badge ant-badge-red" data-i18n="badge_kurang">Selisih Kurang</span>';
                                    }
                                ?>
                                <tr<?= $trClass !== '' ? ' class="' . $trClass . '"' : '' ?>
                                    data-kode="<?= $kodeBrg ?>"
                                    data-nama="<?= $namaBrg ?>"
                                    data-satuan="<?= htmlspecialchars($r['KODE_SATUAN'] ?? '') ?>"
                                    data-klas="<?= htmlspecialchars($row1dKlas) ?>"
                                    data-saldo-awal="<?= $saldoAwal ?>"
                                    data-masuk="<?= $masuk ?>"
                                    data-keluar="<?= $keluar ?>"
                                    data-adj="<?= $adj ?>"
                                    data-saldo-akhir="<?= $saldoAkhir ?>"
                                    data-so="<?= $so ?>"
                                    data-selisih="<?= $selisih ?>"
                                    data-is-minus="<?= ($saldoAkhir < 0) ? '1' : '0' ?>">
                                    <td data-col="0" class="c-c c-muted" data-export-type="int"><?= $row1dNo ?></td>
                                    <td data-col="1" class="col-wrap-text col-1d-kode c-code" data-export-type="str"><?= $kodeBrg ?></td>
                                    <td data-col="2" class="col-wrap-text col-1d-nama" data-export-type="str"><?= $namaBrg ?></td>
                                    <?php if ($hasDeptBadge): ?><td data-col="3" class="c-c" data-export-type="str" data-export-raw="<?= htmlspecialchars($lokasiDept) ?>"><?= renderItDeptBadge($lokasiDept) ?></td><?php else: ?><td data-col="3" class="c-c c-muted" data-export-type="str">-</td><?php endif; ?>
                                    <td data-col="4" class="c-c" data-export-type="str"><?= $satuan ?></td>
                                    <td data-col="5" class="c-r col-1d-jml <?= $stokZero ? 'num-zero' : 'c-b' ?>"<?= $mutasi_reg_ver === 'legacy' ? ' style="display:none;"' : '' ?> data-export-type="num" data-export-raw="<?= $stokJml ?>" data-export-decimals="<?= $row1dDec ?>"><?= fqty($stokJml, $row1dKlas) ?></td>
                                    <td data-col="6" class="c-r<?= $awalZero ? ' num-zero' : '' ?>" data-export-type="num" data-export-raw="<?= $saldoAwal ?>" data-export-decimals="<?= $row1dDec ?>"><?= fqty($saldoAwal, $row1dKlas) ?></td>
                                    <td data-col="7" class="c-r c-ptr js-mut-in <?= $masukZero ? 'num-zero' : 'c-in' ?>" data-export-type="num" data-export-raw="<?= $masuk ?>" data-export-decimals="<?= $row1dDec ?>"><a href="#"><?= fqty($masuk, $row1dKlas) ?></a></td>
                                    <td data-col="8" class="c-r c-ptr js-mut-out <?= $keluarZero ? 'num-zero' : 'c-out' ?>" data-export-type="num" data-export-raw="<?= $keluar ?>" data-export-decimals="<?= $row1dDec ?>"><a href="#"><?= fqty($keluar, $row1dKlas) ?></a></td>
                                    <td data-col="9" class="c-r<?= $adjZero ? ' num-zero' : '' ?>" data-export-type="num" data-export-raw="<?= $adj ?>" data-export-decimals="<?= $row1dDec ?>"><?= $adjDisp ?></td>
                                    <td data-col="10" class="c-r <?= $akhirZero ? 'num-zero' : ($saldoAkhir < 0 ? 'c-end-neg' : 'c-end') ?>" data-export-type="num" data-export-raw="<?= $saldoAkhir ?>" data-export-decimals="<?= $row1dDec ?>"<?= ($saldoAkhir < 0) ? ' title="Stok Minus! Klik kanan -> Fix Stok Minus untuk perbaiki via Issue Produksi"' : '' ?>><?= fqty($saldoAkhir, $row1dKlas) ?><?= ($saldoAkhir < 0) ? ' <i class="fa-solid fa-circle-exclamation" style="font-size:9px;margin-left:2px;color:#f5222d;"></i>' : '' ?></td>
                                    <td data-col="11" class="c-r<?= ($hasSoData && $soZero) ? ' num-zero' : '' ?>" <?= $hasSoData ? 'data-export-type="num" data-export-raw="' . $so . '" data-export-decimals="' . $row1dDec . '"' : 'data-export-type="str" data-export-raw=""' ?>><?= $soDisp ?></td>
                                    <td data-col="12" class="c-r<?= ($hasSoData && $selisihZero) ? ' num-zero' : (($hasSoData && !$selisihZero) ? ($selisih != 0 ? ' c-so-warn' : ' c-so-ok') : '') ?>" <?= $hasSoData ? 'data-export-type="num" data-export-raw="' . $selisih . '" data-export-decimals="' . $row1dDec . '"' : 'data-export-type="str" data-export-raw=""' ?>><?= $selisihDisp ?></td>
                                    <td data-col="13" class="c-c" data-export-type="str"<?= $ket !== '' ? ' data-export-raw="' . htmlspecialchars($ket) . '"' : '' ?>><?= $ketBadgeHtml ?></td>
                                </tr>
                            <?php elseif ($activeTab === 'log'): ?>
                                <?php $logNo = $no++; ?>
                                <tr>
                                    <td style="text-align:center; color: var(--text-muted);" data-export-type="int" data-export-raw="<?= $logNo ?>"><?= $logNo ?></td>
                                    <td data-export-type="str" data-export-raw="<?= htmlspecialchars($r['TGL_REQ'] ?? '-') ?>"><?= htmlspecialchars($r['TGL_REQ'] ?? '-') ?></td>
                                    <td data-export-type="str" data-export-raw="<?= htmlspecialchars($r['BC'] ?? '-') ?>"><span class="ant-badge ant-badge-blue"><?= htmlspecialchars($r['BC'] ?? '-') ?></span></td>
                                    <td style="font-family:monospace; font-weight:600;" data-export-type="str" data-export-raw="<?= htmlspecialchars($r['NOMOR_AJU'] ?? '-') ?>"><?= htmlspecialchars($r['NOMOR_AJU'] ?? '-') ?></td>
                                    <td data-export-type="str" data-export-raw="<?= htmlspecialchars($r['NAMA_BS'] ?? '-') ?>"><?= htmlspecialchars($r['NAMA_BS'] ?? '-') ?></td>
                                    <td data-export-type="str" data-export-raw="<?= htmlspecialchars($r['USER_REQ'] ?? '-') ?>"><?= htmlspecialchars($r['USER_REQ'] ?? '-') ?></td>
                                    <td data-export-type="str" data-export-raw="<?= htmlspecialchars($r['ALASAN'] ?? '-') ?>"><?= htmlspecialchars($r['ALASAN'] ?? '-') ?></td>
                                    <td style="text-align:center;" data-export-type="str" data-export-raw="<?= ($r['STATUS'] ?? '') === 'Y' ? 'Disetujui' : (($r['STATUS'] ?? '') === 'N' ? 'Ditolak' : 'Diajukan') ?>">
                                        <?php if (($r['STATUS'] ?? '') === 'Y'): ?>
                                            <span class="ant-badge ant-badge-green" data-i18n="log_approved">Disetujui</span>
                                        <?php elseif (($r['STATUS'] ?? '') === 'N'): ?>
                                            <span class="ant-badge ant-badge-red" data-i18n="log_rejected">Ditolak</span>
                                        <?php else: ?>
                                            <span class="ant-badge ant-badge-gold" data-i18n="log_submitted">Diajukan</span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-export-type="str" data-export-raw="<?= htmlspecialchars($r['USER_APPV'] ?? '-') ?>"><?= htmlspecialchars($r['USER_APPV'] ?? '-') ?></td>
                                    <td data-export-type="str" data-export-raw="<?= htmlspecialchars($r['TGL_APPV'] ?? '-') ?>"><?= htmlspecialchars($r['TGL_APPV'] ?? '-') ?></td>
                                    <td style="text-align:center;" data-export-type="str" data-export-raw="Detail (<?= (int)($r['JUMLAH_REVISI'] ?? 0) ?>)">
                                        <button type="button" class="ant-btn ant-btn-sm" onclick="showRevisiDetail('<?= htmlspecialchars($r['NOMOR_AJU']) ?>', <?= (int)$r['ROWID'] ?>)">
                                            <i class="fa-solid fa-magnifying-glass"></i> <span data-i18n="log_btn_detail">Detail</span> (<?= (int)($r['JUMLAH_REVISI'] ?? 0) ?>)
                                        </button>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                <?php endif; ?>
                </tbody>
                <?php if (!empty($dataRows)): ?>
                <tfoot>
                <?php
                    $tfootHasRawMat = isDecimalDefaultKlas($klas_filter ?? '');
                    if (!$tfootHasRawMat && !empty($dataRows)) {
                        foreach ($dataRows as $dr) {
                            if (isDecimalDefaultKlas($dr['KLAS'] ?? '')) { $tfootHasRawMat = true; break; }
                        }
                    }
                    $tfootKlas = $tfootHasRawMat ? 'Raw Materials' : ($klas_filter ?? '');
                    $tfootDec  = resolveQtyDecimals($tfootKlas);
                ?>
                <?php if (in_array($activeTab, ['1a', '1b'])): ?>
                    <tr>
                        <th colspan="13" style="text-align:right;" data-export-type="str" data-export-raw="TOTAL:" data-i18n="tfoot_total">TOTAL:</th>
                        <th class="<?= isZeroQty($stats['total_qty']) ? 'num-zero' : '' ?>" style="text-align:right; font-weight:700;" data-export-type="num" data-export-raw="<?= $stats['total_qty'] ?>" data-export-decimals="<?= $tfootDec ?>"><?= fqty($stats['total_qty'], $tfootKlas) ?></th>
                        <th style="text-align:center;" data-export-type="str" data-export-raw=""></th>
                        <th class="<?= isZeroQty($stats['total_nilai']) ? 'num-zero' : '' ?>" style="text-align:right; font-weight:700; color:#52c41a;" data-export-type="num" data-export-raw="<?= $stats['total_nilai'] ?>"><?= fnum($stats['total_nilai']) ?></th>
                        <th class="<?= isZeroQty($stats['total_harga_penyerahan']) ? 'num-zero' : '' ?>" style="text-align:right; font-weight:700;" data-export-type="num" data-export-raw="<?= $stats['total_harga_penyerahan'] ?>"><?= fnum($stats['total_harga_penyerahan']) ?></th>
                        <th class="col-ext col-ext-aju" style="<?= !$show_ext ? 'display:none;' : '' ?>" data-export-type="str" data-export-raw=""></th>
                        <th class="col-ext col-ext-netto <?= isZeroQty($stats['total_netto']) ? 'num-zero' : '' ?>" style="text-align:right; font-weight:700; <?= !$show_ext ? 'display:none;' : '' ?>" data-export-type="num" data-export-raw="<?= $stats['total_netto'] ?>"><?= fnum($stats['total_netto']) ?></th>
                        <th class="col-ext col-ext-gross <?= isZeroQty($stats['total_gross']) ? 'num-zero' : '' ?>" style="text-align:right; font-weight:700; <?= !$show_ext ? 'display:none;' : '' ?>" data-export-type="num" data-export-raw="<?= $stats['total_gross'] ?>"><?= fnum($stats['total_gross']) ?></th>
                    </tr>
                <?php elseif ($activeTab === '1c'): ?>
                    <?php $tfootWipDec = resolveQtyDecimals('Work In Progress'); ?>
                    <tr>
                        <th colspan="6" style="text-align:right;" data-export-type="str" data-export-raw="TOTAL STOK WIP:" data-i18n="tfoot_total_wip">TOTAL STOK WIP:</th>
                        <th class="<?= isZeroQty($stats['total_qty']) ? 'num-zero' : '' ?>" style="text-align:right; <?= isZeroQty($stats['total_qty']) ? '' : 'color:#1890ff;' ?>" data-export-type="num" data-export-raw="<?= $stats['total_qty'] ?>" data-export-decimals="<?= $tfootWipDec ?>"><?= fqty($stats['total_qty'], 'Work In Progress') ?></th>
                        <th data-export-type="str" data-export-raw=""></th>
                    </tr>
                <?php elseif ($activeTab === '1d'): ?>
                    <tr>
                        <th colspan="5" style="text-align:right;" data-export-type="str" data-export-raw="TOTAL:" data-i18n="tfoot_total">TOTAL:</th>
                        <th class="col-1d-jml <?= isZeroQty($stats['total_stok']) ? 'num-zero' : '' ?>" style="text-align:right; font-weight:700;<?= $mutasi_reg_ver === 'legacy' ? ' display:none;' : '' ?>" data-export-type="num" data-export-raw="<?= $stats['total_stok'] ?>" data-export-decimals="<?= $tfootDec ?>"><?= fqty($stats['total_stok'], $tfootKlas) ?></th>
                        <th class="<?= isZeroQty($stats['total_awal']) ? 'num-zero' : '' ?>" style="text-align:right; font-weight:700;" data-export-type="num" data-export-raw="<?= $stats['total_awal'] ?>" data-export-decimals="<?= $tfootDec ?>"><?= fqty($stats['total_awal'], $tfootKlas) ?></th>
                        <th class="<?= isZeroQty($stats['total_masuk']) ? 'num-zero' : '' ?>" style="text-align:right; font-weight:700; <?= isZeroQty($stats['total_masuk']) ? '' : 'color:#52c41a;' ?>" data-export-type="num" data-export-raw="<?= $stats['total_masuk'] ?>" data-export-decimals="<?= $tfootDec ?>"><?= fqty($stats['total_masuk'], $tfootKlas) ?></th>
                        <th class="<?= isZeroQty($stats['total_keluar']) ? 'num-zero' : '' ?>" style="text-align:right; font-weight:700; <?= isZeroQty($stats['total_keluar']) ? '' : 'color:#f5222d;' ?>" data-export-type="num" data-export-raw="<?= $stats['total_keluar'] ?>" data-export-decimals="<?= $tfootDec ?>"><?= fqty($stats['total_keluar'], $tfootKlas) ?></th>
                        <th class="<?= isZeroQty($stats['total_adj']) ? 'num-zero' : '' ?>" style="text-align:right; font-weight:700;" data-export-type="num" data-export-raw="<?= $stats['total_adj'] ?>" data-export-decimals="<?= $tfootDec ?>"><?= fqty($stats['total_adj'], $tfootKlas) ?></th>
                        <th class="<?= isZeroQty($stats['total_akhir']) ? 'num-zero' : '' ?>" style="text-align:right; font-weight:700; <?= isZeroQty($stats['total_akhir']) ? '' : 'color:#1890ff;' ?>" data-export-type="num" data-export-raw="<?= $stats['total_akhir'] ?>" data-export-decimals="<?= $tfootDec ?>"><?= fqty($stats['total_akhir'], $tfootKlas) ?></th>
                        <th class="<?= isZeroQty($stats['total_so']) ? 'num-zero' : '' ?>" style="text-align:right; font-weight:700;" data-export-type="num" data-export-raw="<?= $stats['total_so'] ?>" data-export-decimals="<?= $tfootDec ?>"><?= fqty($stats['total_so'], $tfootKlas) ?></th>
                        <th class="<?= isZeroQty($stats['total_selisih']) ? 'num-zero' : '' ?>" style="text-align:right; font-weight:700; <?= isZeroQty($stats['total_selisih']) ? '' : ('color:' . ($stats['total_selisih'] != 0 ? '#faad14' : '#52c41a') . ';') ?>" data-export-type="num" data-export-raw="<?= $stats['total_selisih'] ?>" data-export-decimals="<?= $tfootDec ?>"><?= fqty($stats['total_selisih'], $tfootKlas) ?></th>
                        <th data-export-type="str" data-export-raw=""></th>
                    </tr>
                <?php endif; ?>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
    </div>
    <?php endif; // Akhir dari if ($activeTab === 'home') else ?>
</div>

<!-- CONTEXT MENU POWERBUILDER (MUTASI 1D - w_rpt_1d2026.srw) -->
<div id="pb1DContextMenu" class="pb-context-menu">
    <div class="pb-context-menu-header" id="pbMenuHeader">MUTASI 1D - POWERBUILDER</div>
    <div class="pb-context-menu-item" onclick="exec1DContextAction('sort')" data-i18n="ctx_sort">
        <i class="fa-solid fa-arrow-down-a-z" style="color:#1890ff; width:16px;"></i> Sort
    </div>
    <div class="pb-context-menu-item" onclick="exec1DContextAction('filter')" data-i18n="ctx_filter">
        <i class="fa-solid fa-filter" style="color:#52c41a; width:16px;"></i> Filter
    </div>
    <div class="pb-context-menu-item" onclick="exec1DContextAction('export')" data-i18n="ctx_export">
        <i class="fa-solid fa-file-excel" style="color:#13c2c2; width:16px;"></i> Export
    </div>
    <div class="pb-context-menu-item" onclick="exec1DContextAction('copy')" data-i18n="ctx_copy">
        <i class="fa-solid fa-copy" style="color:#faad14; width:16px;"></i> Copy ke Clipboard
    </div>
    
    <?php if (!empty($is_admin)): ?>
    <div class="pb-context-menu-divider"></div>
    <div class="pb-context-menu-item" onclick="exec1DContextAction('fix_klas')" data-i18n="ctx_fix_klas">
        <i class="fa-solid fa-tags" style="color:#722ed1; width:16px;"></i> Fix Salah Klas
    </div>
    <div class="pb-context-menu-item" onclick="exec1DContextAction('fix_dobel')" data-i18n="ctx_fix_dobel">
        <i class="fa-solid fa-code-compare" style="color:#eb2f96; width:16px;"></i> Fix Kode Dobel
    </div>
    <div class="pb-context-menu-item highlight" id="pbMenuFixStokMinus" onclick="exec1DContextAction('fix_minus')" data-i18n="ctx_fix_minus">
        <i class="fa-solid fa-circle-check" style="width:16px;"></i> Fix Stok Minus
    </div>
    <div class="pb-context-menu-item" onclick="exec1DContextAction('fix_satuan')" data-i18n="ctx_fix_satuan">
        <i class="fa-solid fa-scale-balanced" style="color:#fa8c16; width:16px;"></i> Fix Satuan Beda
    </div>
    <?php endif; ?>
</div>

<script>
    // Referensi Warna RGB bc_tipe untuk Badge Klasifikasi Dinamis
    const TIPE_COLORS = <?= json_encode($tipeColorMap) ?>;

    function renderKlasBadgeJs(klas) {
        if (!klas || klas === '-') return '<span class="ant-badge" style="background:#f5f5f5; color:#8c8c8c; border:1px solid #d9d9d9; font-size:10px; padding:2px 7px; border-radius:10px;">-</span>';
        const key = String(klas).toLowerCase().trim();
        let c = TIPE_COLORS[key] || null;
        if (!c) {
            for (let tk in TIPE_COLORS) {
                if (key.indexOf(tk) !== -1 || tk.indexOf(key) !== -1) {
                    c = TIPE_COLORS[tk];
                    break;
                }
            }
        }
        if (c && c.r !== undefined) {
            const { r, g, b } = c;
            const lum = 0.299 * r + 0.587 * g + 0.114 * b;
            let tr = r, tg = g, tb = b;
            if (lum > 140) {
                tr = Math.max(0, Math.floor(r * 0.72));
                tg = Math.max(0, Math.floor(g * 0.72));
                tb = Math.max(0, Math.floor(b * 0.72));
            }
            return `<span class="ant-badge" style="background:rgba(${r},${g},${b},0.12); color:rgb(${tr},${tg},${tb}); border:1px solid rgba(${r},${g},${b},0.45); font-weight:600; font-size:10px; padding:2px 8px; border-radius:10px; display:inline-block; white-space:nowrap;">${escapeHtml(klas)}</span>`;
        }
        return `<span class="ant-badge ant-badge-gold">${escapeHtml(klas)}</span>`;
    }

    // =========================================================================
    // JAVASCRIPT POWERBUILDER CONTEXT MENU & ADMIN TOOLS (MUTASI 1D)
    // =========================================================================
    let active1DContextRow = null;

    function handle1DContextMenu(e, tr) {
        e.preventDefault();
        selectReportRow(tr);
        active1DContextRow = tr;

        const menu = document.getElementById('pb1DContextMenu');
        if (!menu) return;

        const kode = tr.getAttribute('data-kode') || '';
        const isMinus = tr.getAttribute('data-is-minus') === '1';
        const saldoAkhir = parseFloat(tr.getAttribute('data-saldo-akhir') || '0');

        const header = document.getElementById('pbMenuHeader');
        if (header) {
            header.innerHTML = `<i class="fa-solid fa-cube" style="color:#1890ff;"></i> ${escapeHtml(kode)} <span style="font-weight:normal; font-size:9px;">(Saldo: ${saldoAkhir})</span>`;
        }

        const fixMinusBtn = document.getElementById('pbMenuFixStokMinus');
        if (fixMinusBtn) {
            if (isMinus) {
                fixMinusBtn.classList.add('highlight');
                fixMinusBtn.style.display = 'flex';
            } else {
                fixMinusBtn.classList.remove('highlight');
                fixMinusBtn.style.display = 'flex';
            }
        }

        let posX = e.pageX;
        let posY = e.pageY;
        menu.style.display = 'block';
        
        const menuWidth = menu.offsetWidth || 200;
        const menuHeight = menu.offsetHeight || 250;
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

    function close1DContextMenu() {
        const menu = document.getElementById('pb1DContextMenu');
        if (menu) menu.style.display = 'none';
        const dropdown = document.getElementById('admin1DDropdownMenu');
        if (dropdown) dropdown.style.display = 'none';
    }

    document.addEventListener('click', function(e) {
        if (!e.target.closest('#pb1DContextMenu') && !e.target.closest('#adminToolsDropdownWrap')) {
            close1DContextMenu();
        }
    });
    window.addEventListener('resize', close1DContextMenu);
    window.addEventListener('scroll', close1DContextMenu, true);

    function toggleAdmin1DDropdown(e) {
        e.stopPropagation();
        const dropdown = document.getElementById('admin1DDropdownMenu');
        if (!dropdown) return;
        const isShown = (dropdown.style.display === 'block');
        close1DContextMenu();
        dropdown.style.display = isShown ? 'none' : 'block';
    }

    function exec1DContextAction(action) {
        close1DContextMenu();
        const tr = active1DContextRow;
        if (!tr) {
            Swal.fire('Info', 'Silakan klik baris barang terlebih dahulu.', 'info');
            return;
        }

        const kode = tr.getAttribute('data-kode') || '';
        const nama = tr.getAttribute('data-nama') || '';
        const satuan = tr.getAttribute('data-satuan') || 'PCE';
        const saldoAkhir = parseFloat(tr.getAttribute('data-saldo-akhir') || '0');

        if (action === 'sort') {
            Swal.fire({
                title: 'Sort DataWindow 1D',
                text: 'Klik pada header tabel (misal: Kode Barang, Saldo Akhir) untuk melakukan pengurutan data.',
                icon: 'info'
            });
        } else if (action === 'filter') {
            const input = document.getElementById('filterSearchKw');
            if (input) {
                input.value = kode;
                filterTableInstant(kode);
                input.focus();
            }
        } else if (action === 'export') {
            exportToExcelCustom('1d');
        } else if (action === 'copy') {
            const textToCopy = `${kode}\t${nama}\t${satuan}\t${saldoAkhir}`;
            navigator.clipboard.writeText(textToCopy).then(() => {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: `Baris ${kode} disalin ke Clipboard!`,
                    showConfirmButton: false,
                    timer: 2000
                });
            }).catch(() => {
                prompt('Salin data baris berikut (Ctrl+C):', textToCopy);
            });
        } else if (action === 'fix_minus') {
            openFixStokMinusModalForRow(tr);
        } else if (action === 'fix_klas') {
            openFixSalahKlasForRow(tr);
        } else if (action === 'fix_dobel') {
            const url = `index.php?tab=inv_material_similarity&search=${encodeURIComponent(kode)}`;
            window.open(url, '_blank');
        } else if (action === 'fix_satuan') {
            openFixSatuanBedaForRow(tr);
        }
    }

    function calcQtyAdjust(saldoAkhir) {
        const target = parseFloat(document.getElementById('swalTargetSaldo').value || '0');
        const qtyInput = document.getElementById('swalQtyAdjust');
        if (qtyInput) {
            const diff = target - saldoAkhir;
            qtyInput.value = (diff > 0) ? diff.toFixed(2) : '0';
        }
    }

    function openFixStokMinusModalForRow(tr) {
        const kode = tr.getAttribute('data-kode') || '';
        const nama = tr.getAttribute('data-nama') || '';
        const satuan = tr.getAttribute('data-satuan') || 'PCE';
        const klas = tr.getAttribute('data-klas') || 'Raw Materials';
        const saldoAkhir = parseFloat(tr.getAttribute('data-saldo-akhir') || '0');
        const defaultQty = (saldoAkhir < 0) ? Math.abs(saldoAkhir) : 0;
        const tglDefault = '<?= htmlspecialchars($tgl2) ?>';

        Swal.fire({
            title: '⚡ Fix Stok Minus via Issue Produksi',
            width: 520,
            html: `
                <div style="text-align:left; font-size:11px; line-height:1.6;">
                    <div style="background:rgba(24,144,255,0.08); border:1px solid #91d5ff; border-radius:5px; padding:10px; margin-bottom:12px;">
                        <div><b>Kode Barang:</b> <code style="font-size:12px; font-weight:700; color:#0050b3;">${escapeHtml(kode)}</code></div>
                        <div><b>Nama Barang:</b> ${escapeHtml(nama)}</div>
                        <div><b>Klasifikasi:</b> ${renderKlasBadgeJs(klas)} | <b>Satuan:</b> ${escapeHtml(satuan)}</div>
                        <div style="margin-top:6px; font-size:12px;">
                            <b>Saldo Akhir Saat Ini:</b> 
                            <span style="font-weight:800; color:${saldoAkhir < 0 ? '#f5222d' : '#1890ff'}; font-size:13px;">${saldoAkhir.toLocaleString('id-ID', {minimumFractionDigits:2})} ${escapeHtml(satuan)}</span>
                            ${saldoAkhir < 0 ? '<span class="ant-badge ant-badge-red" style="font-size:9px; margin-left:6px;">STOK MINUS</span>' : ''}
                        </div>
                    </div>

                    <div style="margin-bottom:10px;">
                        <label style="font-weight:600; display:block; margin-bottom:3px;">Target Saldo Akhir:</label>
                        <input type="number" step="0.01" id="swalTargetSaldo" class="swal2-input" style="width:100%; height:32px; font-size:12px; margin:0;" value="0" oninput="calcQtyAdjust(${saldoAkhir})">
                        <small style="color:var(--text-muted); font-size:9.5px;">Bernilai 0 untuk menolkan stok minus.</small>
                    </div>

                    <div style="margin-bottom:10px;">
                        <label style="font-weight:600; display:block; margin-bottom:3px;">Qty Penyesuaian Issue (AB = 'A' Pemasukan):</label>
                        <input type="number" step="0.01" id="swalQtyAdjust" class="swal2-input" style="width:100%; height:32px; font-size:12px; font-weight:700; color:#52c41a; margin:0;" value="${defaultQty}">
                        <small style="color:var(--text-muted); font-size:9.5px;">Jumlah barang yang akan dimasukkan ke Issue Produksi tipe A.</small>
                    </div>

                    <div>
                        <label style="font-weight:600; display:block; margin-bottom:3px;">Tanggal Dokumen Penyesuaian:</label>
                        <input type="date" id="swalTglAdjust" class="swal2-input" style="width:100%; height:32px; font-size:12px; margin:0;" value="${tglDefault}">
                    </div>
                </div>
            `,
            showCancelButton: true,
            confirmButtonText: '<i class="fa-solid fa-bolt"></i> Eksekusi Penyesuaian Issue',
            cancelButtonText: 'Batal',
            confirmButtonColor: '#1890ff',
            focusConfirm: false,
            preConfirm: () => {
                const qty = parseFloat(document.getElementById('swalQtyAdjust').value || '0');
                const target = parseFloat(document.getElementById('swalTargetSaldo').value || '0');
                const tgl = document.getElementById('swalTglAdjust').value;
                if (qty <= 0) {
                    Swal.showValidationMessage('Qty penyesuaian harus lebih dari 0.');
                    return false;
                }
                if (!tgl) {
                    Swal.showValidationMessage('Tanggal dokumen wajib diisi.');
                    return false;
                }
                return { qty, target, tgl };
            }
        }).then(async (result) => {
            if (!result.isConfirmed) return;
            const { qty, target, tgl } = result.value;

            Swal.fire({
                title: 'Memproses Penyesuaian...',
                text: 'Membuat bukti penyesuaian Issue Produksi...',
                allowOutsideClick: false,
                didOpen: () => { Swal.showLoading(); }
            });

            try {
                const formData = new FormData();
                formData.append('action', 'fix_stok_minus');
                formData.append('kode_barang', kode);
                formData.append('saldo_akhir', saldoAkhir);
                formData.append('target_saldo', target);
                formData.append('qty_adjust', qty);
                formData.append('tgl_adjust', tgl);
                formData.append('cmp_id', '<?= htmlspecialchars($cmp_id) ?>');

                const res = await fetch('it_inventory.php', { method: 'POST', body: formData });
                const json = await res.json();

                if (json.status === 'OK') {
                    Swal.fire({
                        icon: 'success',
                        title: 'Berhasil Disesuaikan!',
                        html: `${json.message}<br><small style="font-family:monospace; color:#52c41a;">Bukti: ${json.no_bukti} | Qty: +${json.qty_adjusted} ${escapeHtml(satuan)}</small>`
                    }).then(() => {
                        document.getElementById('filterForm1D').submit();
                    });
                } else {
                    Swal.fire('Gagal Penyesuaian', json.message || 'Terjadi kesalahan sistem.', 'error');
                }
            } catch (err) {
                Swal.fire('Error', 'Koneksi gagal: ' + err.message, 'error');
            }
        });
    }

    async function batchFixAllStokMinus() {
        const minusRows = document.querySelectorAll('#mainDataTable tbody tr[data-is-minus="1"]');
        if (minusRows.length === 0) {
            Swal.fire({
                icon: 'success',
                title: 'Semua Stok Bersih!',
                text: 'Tidak ditemukan barang dengan saldo minus pada periode dan klasifikasi yang ditampilkan.',
                confirmButtonColor: '#52c41a'
            });
            return;
        }

        const items = [];
        let totalQty = 0;
        minusRows.forEach(tr => {
            const kode = tr.getAttribute('data-kode') || '';
            const nama = tr.getAttribute('data-nama') || '';
            const sat  = tr.getAttribute('data-satuan') || 'PCE';
            const klas = tr.getAttribute('data-klas') || 'Raw Materials';
            const saldoAkhir = parseFloat(tr.getAttribute('data-saldo-akhir') || '0');
            const qty = Math.abs(saldoAkhir);
            totalQty += qty;
            items.push({ kode, nama, satuan: sat, klas, saldo_akhir: saldoAkhir, qty });
        });

        const tglDefault = '<?= htmlspecialchars($tgl2) ?>';

        Swal.fire({
            title: '⚡ Batch Fix Semua Stok Minus',
            width: 550,
            html: `
                <div style="text-align:left; font-size:11.5px; line-height:1.6;">
                    <div style="background:rgba(255,77,79,0.08); border:1px solid #ffa39e; border-radius:5px; padding:10px; margin-bottom:12px;">
                        <div style="font-size:13px; font-weight:800; color:#cf1322;">
                            <i class="fa-solid fa-triangle-exclamation"></i> Ditemukan <b>${items.length}</b> barang dengan Stok Minus!
                        </div>
                        <div style="font-size:11px; color:var(--text-muted); margin-top:4px;">
                            Total kekurangan saldo: <b>${totalQty.toLocaleString('id-ID', {minimumFractionDigits:2})}</b> unit.
                        </div>
                    </div>
                    <p>Sistem akan membuat dokumen penyesuaian Issue Produksi (AB = 'A' Pemasukan) secara otomatis untuk setiap barang di atas sehingga seluruh saldo akhir kembali menjadi <b>0</b>.</p>
                    <div>
                        <label style="font-weight:600; display:block; margin-bottom:3px;">Tanggal Dokumen Penyesuaian:</label>
                        <input type="date" id="swalBatchTgl" class="swal2-input" style="width:100%; height:32px; font-size:12px; margin:0;" value="${tglDefault}">
                    </div>
                </div>
            `,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: `<i class="fa-solid fa-bolt"></i> Eksekusi ${items.length} Barang Sekarang`,
            cancelButtonText: 'Batal',
            confirmButtonColor: '#ff4d4f'
        }).then(async (result) => {
            if (!result.isConfirmed) return;
            const tgl = document.getElementById('swalBatchTgl').value;

            Swal.fire({
                title: 'Memproses Penyesuaian Massal...',
                text: `Sedang membuat dokumen Issue untuk ${items.length} barang...`,
                allowOutsideClick: false,
                didOpen: () => { Swal.showLoading(); }
            });

            try {
                const formData = new FormData();
                formData.append('action', 'batch_fix_stok_minus');
                formData.append('items', JSON.stringify(items));
                formData.append('tgl_adjust', tgl);
                formData.append('cmp_id', '<?= htmlspecialchars($cmp_id) ?>');

                const res = await fetch('it_inventory.php', { method: 'POST', body: formData });
                const json = await res.json();

                if (json.status === 'OK') {
                    Swal.fire({
                        icon: 'success',
                        title: 'Batch Berhasil Selesai!',
                        text: json.message
                    }).then(() => {
                        document.getElementById('filterForm1D').submit();
                    });
                } else {
                    Swal.fire('Gagal Penyesuaian', json.message || 'Terjadi kesalahan sistem.', 'error');
                }
            } catch (err) {
                Swal.fire('Error', 'Koneksi gagal: ' + err.message, 'error');
            }
        });
    }

    function openFixSalahKlasForRow(tr) {
        const kode = tr.getAttribute('data-kode') || '';
        const nama = tr.getAttribute('data-nama') || '';
        const curKlas = tr.getAttribute('data-klas') || '';

        const klasOptions = [
            'Raw Materials',
            'Supporting Material',
            'Finished Goods',
            'Work In Progress',
            'Capital Goods',
            'Wastes',
            'Sparepart',
            'Tools',
            'Factory Equipment'
        ];

        let optHtml = klasOptions.map(k => `<option value="${escapeHtml(k)}" ${k === curKlas ? 'selected' : ''}>${escapeHtml(k)}</option>`).join('');

        Swal.fire({
            title: '🏷️ Fix Salah Klas',
            width: 480,
            html: `
                <div style="text-align:left; font-size:11px;">
                    <div style="margin-bottom:8px;"><b>Kode Barang:</b> <code style="font-weight:700; color:#0050b3;">${escapeHtml(kode)}</code></div>
                    <div style="margin-bottom:8px;"><b>Nama:</b> ${escapeHtml(nama)}</div>
                    <div style="margin-bottom:12px;"><b>Klas Saat Ini:</b> ${renderKlasBadgeJs(curKlas)}</div>
                    <div style="margin-bottom:10px;">
                        <label style="font-weight:600; display:block; margin-bottom:3px;">Pilih Klasifikasi Baru yang Benar:</label>
                        <select id="swalNewKlas" class="swal2-select" style="width:100%; height:34px; font-size:12px; margin:0;">
                            ${optHtml}
                        </select>
                    </div>
                    <div style="text-align:center; margin-top:10px;">
                        <a href="klas_koreksi.php?search=${encodeURIComponent(kode)}" target="_blank" style="font-size:10px; color:#1890ff; text-decoration:none;">
                            <i class="fa-solid fa-arrow-up-right-from-square"></i> Buka Halaman Khusus Analisis Koreksi KLAS
                        </a>
                    </div>
                </div>
            `,
            showCancelButton: true,
            confirmButtonText: 'Simpan Perubahan Klas',
            confirmButtonColor: '#722ed1'
        }).then(async (result) => {
            if (!result.isConfirmed) return;
            const newKlas = document.getElementById('swalNewKlas').value;
            try {
                const formData = new FormData();
                formData.append('action', 'fix_klas_fast');
                formData.append('kode_barang', kode);
                formData.append('klas_baru', newKlas);

                const res = await fetch('it_inventory.php', { method: 'POST', body: formData });
                const json = await res.json();
                if (json.status === 'OK') {
                    Swal.fire('Berhasil', json.message, 'success').then(() => {
                        document.getElementById('filterForm1D').submit();
                    });
                } else {
                    Swal.fire('Gagal', json.message, 'error');
                }
            } catch (err) {
                Swal.fire('Error', err.message, 'error');
            }
        });
    }

    function openFixSatuanBedaForRow(tr) {
        const kode = tr.getAttribute('data-kode') || '';
        const curSat = tr.getAttribute('data-satuan') || 'PCE';

        Swal.fire({
            title: '⚖️ Fix Satuan Beda',
            width: 440,
            html: `
                <div style="text-align:left; font-size:11px;">
                    <div style="margin-bottom:8px;"><b>Kode Barang:</b> <code style="font-weight:700; color:#0050b3;">${escapeHtml(kode)}</code></div>
                    <div style="margin-bottom:12px;"><b>Satuan Saat Ini:</b> <span class="ant-badge ant-badge-blue">${escapeHtml(curSat)}</span></div>
                    <div>
                        <label style="font-weight:600; display:block; margin-bottom:3px;">Satuan Baru (Standar):</label>
                        <input type="text" id="swalNewSat" class="swal2-input" style="width:100%; height:34px; font-size:12px; margin:0; text-transform:uppercase;" value="${escapeHtml(curSat)}">
                        <small style="color:var(--text-muted); font-size:9.5px;">Contoh: PCE, MTR, KGM, SET, ROLL, DZN, PRS</small>
                    </div>
                </div>
            `,
            showCancelButton: true,
            confirmButtonText: 'Simpan Satuan',
            confirmButtonColor: '#fa8c16'
        }).then(async (result) => {
            if (!result.isConfirmed) return;
            const newSat = document.getElementById('swalNewSat').value.trim();
            try {
                const formData = new FormData();
                formData.append('action', 'fix_satuan_fast');
                formData.append('kode_barang', kode);
                formData.append('satuan_baru', newSat);

                const res = await fetch('it_inventory.php', { method: 'POST', body: formData });
                const json = await res.json();
                if (json.status === 'OK') {
                    Swal.fire('Berhasil', json.message, 'success').then(() => {
                        document.getElementById('filterForm1D').submit();
                    });
                } else {
                    Swal.fire('Gagal', json.message, 'error');
                }
            } catch (err) {
                Swal.fire('Error', err.message, 'error');
            }
        });
    }

    function openFixStokMinusFromToolbar() {
        const selectedTr = document.querySelector('#mainDataTable tbody tr.row-selected');
        if (selectedTr) {
            openFixStokMinusModalForRow(selectedTr);
        } else {
            const firstMinus = document.querySelector('#mainDataTable tbody tr[data-is-minus="1"]');
            if (firstMinus) {
                selectReportRow(firstMinus);
                openFixStokMinusModalForRow(firstMinus);
            } else {
                Swal.fire('Info', 'Silakan pilih/klik baris barang yang ingin diperbaiki stok minusnya, atau gunakan tombol "⚡ Fix Semua Stok Minus (Batch)".', 'info');
            }
        }
    }
    function openFixSalahKlasFromToolbar() {
        const selectedTr = document.querySelector('#mainDataTable tbody tr.row-selected');
        if (selectedTr) {
            openFixSalahKlasForRow(selectedTr);
        } else {
            Swal.fire('Info', 'Silakan klik baris barang yang ingin diperbaiki klasifikasinya.', 'info');
        }
    }
    function openFixKodeDobelFromToolbar() {
        const selectedTr = document.querySelector('#mainDataTable tbody tr.row-selected');
        const kode = selectedTr ? (selectedTr.getAttribute('data-kode') || '') : '';
        window.open(`index.php?tab=inv_material_similarity&search=${encodeURIComponent(kode)}`, '_blank');
    }
    function openFixSatuanBedaFromToolbar() {
        const selectedTr = document.querySelector('#mainDataTable tbody tr.row-selected');
        if (selectedTr) {
            openFixSatuanBedaForRow(selectedTr);
        } else {
            Swal.fire('Info', 'Silakan klik baris barang yang ingin diperbaiki satuannya.', 'info');
        }
    }
</script>

<!-- MODAL DETAIL BREAKDOWN MUTASI (MASUK / KELUAR) -->
<div class="ant-modal-mask" id="mutasiModalMask" style="display:none; position:fixed; top:0; left:0; right:0; bottom:0; background:rgba(0,0,0,0.65); z-index:1050; align-items:center; justify-content:center; backdrop-filter:blur(2px);">
    <div class="ant-modal" style="width:94%; max-width:1150px; background:var(--bg-card); border-radius:6px; box-shadow:0 8px 32px rgba(0,0,0,0.25); display:flex; flex-direction:column; max-height:88vh; overflow:hidden; border:1px solid var(--border-card);">
        <div class="ant-modal-header" style="display:flex; justify-content:space-between; align-items:center; padding:8px 14px; background:var(--table-head-bg); border-bottom:1px solid var(--border-card);">
            <div>
                <span style="font-size:11px; font-weight:700; color:var(--text-main); display:inline-flex; align-items:center; gap:6px;">
                    <i id="mutasiModalIcon" class="fa-solid fa-arrow-down-long" style="color:#52c41a;"></i>
                    <span id="mutasiModalTitle" data-i18n="modal_mutasi_title">Detail Mutasi</span>
                </span>
                <div id="mutasiModalSub" style="font-size:9px; color:var(--text-muted); margin-top:2px;"></div>
            </div>
            <div style="display:inline-flex; align-items:center; gap:6px;">
                <button type="button" class="ant-btn ant-btn-sm" id="btnPopupExternal" onclick="openExternalMutasiWindow()" title="Buka di Jendela Baru (Pop-out)" data-i18n="btn_popout" style="height:22px; font-size:9.5px; padding:0 6px;">
                    <i class="fa-solid fa-arrow-up-right-from-square"></i> Pop-out
                </button>
                <button type="button" class="ant-btn ant-btn-sm ant-btn-success" onclick="exportMutasiModalToExcel()" title="Export ke Excel" data-i18n="btn_excel_sm" style="height:22px; font-size:9.5px; padding:0 6px;">
                    <i class="fa-solid fa-file-excel"></i> Excel
                </button>
                <button type="button" class="ant-btn ant-btn-sm" onclick="closeMutasiModal()" style="height:22px; font-size:11px; padding:0 6px; line-height:1;">✕</button>
            </div>
        </div>
        <div class="ant-modal-body" id="mutasiModalBody" style="padding:10px; overflow-y:auto; flex:1;">
            <div style="text-align:center; padding:30px; color:var(--text-muted);">
                <i class="fa-solid fa-spinner fa-spin" style="font-size:20px; color:var(--primary);"></i>
                <div style="margin-top:8px;">Memuat rincian breakdown mutasi...</div>
            </div>
        </div>
        <div class="ant-modal-footer" style="padding:6px 14px; background:var(--table-head-bg); border-top:1px solid var(--border-card); display:flex; justify-content:space-between; align-items:center;">
            <span id="mutasiModalCount" style="font-size:9.5px; color:var(--text-muted);"></span>
            <button type="button" class="ant-btn ant-btn-primary" onclick="closeMutasiModal()" data-i18n="btn_close" style="height:22px; font-size:9.5px; padding:0 12px;">Tutup</button>
        </div>
    </div>
</div>

<!-- MODAL DETAIL REVISI (bc_1ab2_revisi) -->
<div class="ant-modal-mask" id="revisiModalMask">
    <div class="ant-modal">
        <div class="ant-modal-header">
            <span><span data-i18n="modal_rev_title">Detail Arsip Revisi Data (bc_1ab2_revisi)</span> - <span id="modalAjuTitle"></span></span>
            <button type="button" class="ant-btn" onclick="closeRevisiModal()">✕</button>
        </div>
        <div class="ant-modal-body" id="modalRevisiContent" data-i18n="modal_rev_loading">
            Memuat data...
        </div>
        <div class="ant-modal-footer">
            <button type="button" class="ant-btn ant-btn-primary" onclick="closeRevisiModal()" data-i18n="btn_close">Tutup</button>
        </div>
    </div>
</div>

<!-- MODAL REKAP DOKUMEN 1A & 1B (FILTER INTERAKTIF) -->
<div class="ant-modal-mask" id="rekapDokumenModalMask" style="display:none; position:fixed; top:0; left:0; right:0; bottom:0; background:rgba(0,0,0,0.65); z-index:1060; align-items:center; justify-content:center; backdrop-filter:blur(2px);" onclick="if(event.target===this) closeRekapDokumenModal();">
    <div class="ant-modal" style="width:95%; max-width:1220px; background:var(--bg-card); border-radius:6px; box-shadow:0 8px 32px rgba(0,0,0,0.28); display:flex; flex-direction:column; max-height:90vh; overflow:hidden; border:1px solid var(--border-card);">
        <div class="ant-modal-header" style="display:flex; justify-content:space-between; align-items:center; padding:8px 14px; background:var(--table-head-bg); border-bottom:1px solid var(--border-card);">
            <div>
                <span style="font-size:11.5px; font-weight:700; color:var(--text-heading); display:inline-flex; align-items:center; gap:6px;">
                    <i class="fa-solid fa-layer-group" style="color:#722ed1;"></i>
                    <span id="rekapDokModalTitle">Rekap Dokumen</span>
                </span>
                <div id="rekapDokModalSub" style="font-size:9.5px; color:var(--text-muted); margin-top:2px;"></div>
            </div>
            <div style="display:inline-flex; align-items:center; gap:6px;">
                <button type="button" class="ant-btn ant-btn-sm" id="btnRekapResetFilter" onclick="resetRekapFilterAndSubmit()" title="Tampilkan semua BC dan reset filter dokumen" style="height:22px; font-size:9.5px; padding:0 8px; display:none; color:#cf1322; border-color:#ffa39e;">
                    <i class="fa-solid fa-filter-circle-xmark"></i> Reset Filter
                </button>
                <button type="button" class="ant-btn ant-btn-sm ant-btn-success" onclick="exportRekapDokumenToExcel()" title="Export Rekap Dokumen ke Excel" style="height:22px; font-size:9.5px; padding:0 8px;">
                    <i class="fa-solid fa-file-excel"></i> Excel
                </button>
                <button type="button" class="ant-btn ant-btn-sm" onclick="closeRekapDokumenModal()" style="height:22px; font-size:11px; padding:0 7px; line-height:1;">✕</button>
            </div>
        </div>
        <div class="ant-modal-body" id="rekapDokModalBody" style="padding:10px 12px; overflow-y:auto; flex:1; display:flex; flex-direction:column; gap:8px;">
            <div id="rekapDokLoading" style="text-align:center; padding:32px; color:var(--text-muted);">
                <i class="fa-solid fa-spinner fa-spin" style="font-size:20px; color:#722ed1;"></i>
                <div style="margin-top:8px;">Memuat rekap dokumen dalam periode terpilih...</div>
            </div>
            <div id="rekapDokContent" style="display:none; flex-direction:column; gap:8px; min-height:0;">
                <div style="display:flex; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap;">
                    <span style="font-size:10px; font-weight:700; color:var(--text-heading);">
                        <i class="fa-solid fa-tags" style="color:#722ed1; margin-right:4px;"></i>
                        Ringkasan per Jenis Dokumen (Klik kartu untuk filter Jenis BC)
                    </span>
                    <span style="font-size:9px; color:var(--text-muted);">
                        <i class="fa-regular fa-hand-pointer"></i> Klik kartu BC di atas atau baris dokumen di bawah untuk memfilter laporan
                    </span>
                </div>
                <div id="rekapBcCardsContainer" class="rekap-bc-grid"></div>

                <div style="display:flex; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap; padding:5px 8px; background:var(--bg-filter); border:1px solid var(--border-card); border-radius:4px;">
                    <div style="display:inline-flex; align-items:center; gap:6px; flex-wrap:wrap;">
                        <span style="font-size:10px; font-weight:700; color:var(--text-heading);">
                            <i class="fa-solid fa-file-lines" style="color:var(--primary); margin-right:3px;"></i>
                            Daftar Dokumen
                        </span>
                        <input type="text" id="rekapDokSearchInput" class="filter-control" placeholder="Cari No. Daftar, No. AJU, No. Bukti, Pengirim/Penerima..." onkeyup="renderRekapDokumenTable()" style="width:270px; height:22px; font-size:9.5px; padding:0 8px;">
                        <select id="rekapDokBcLocalFilter" class="filter-control" onchange="renderRekapDokumenTable()" style="width:125px; height:22px; font-size:9.5px; padding:0 4px;">
                            <option value="%">- Semua BC -</option>
                        </select>
                    </div>
                    <span id="rekapDokTableBadge" class="ant-badge ant-badge-blue" style="font-size:9.5px;">0 Dokumen</span>
                </div>

                <div class="table-scroll" style="max-height:46vh; border:1px solid var(--border-table); border-radius:4px; overflow:auto;">
                    <table class="ant-table" id="rekapDokumenTable" style="width:100%;">
                        <thead>
                            <tr>
                                <th style="width:34px; text-align:center;">No</th>
                                <th style="width:76px; text-align:center;">Jenis BC</th>
                                <th style="width:82px;">No. Daftar</th>
                                <th style="width:82px; text-align:center;">Tgl Daftar</th>
                                <th style="width:135px;">No. Bukti</th>
                                <th style="width:82px; text-align:center;">Tgl Bukti</th>
                                <th style="min-width:160px;" id="rekapThPartner">Pengirim / Penerima</th>
                                <th style="width:82px; text-align:center;">Tgl Aktual</th>
                                <th style="width:175px; text-align:center;">No. AJU</th>
                                <th style="width:52px; text-align:right;">Item</th>
                                <th style="width:85px; text-align:right;">Total Qty</th>
                                <th style="width:95px; text-align:right;">Total Nilai</th>
                                <th style="width:105px; text-align:right;">Harga Rupiah</th>
                            </tr>
                        </thead>
                        <tbody id="rekapDokumenTbody"></tbody>
                        <tfoot id="rekapDokumenTfoot"></tfoot>
                    </table>
                </div>
            </div>
        </div>
        <div class="ant-modal-footer" style="padding:6px 14px; background:var(--table-head-bg); border-top:1px solid var(--border-card); display:flex; justify-content:space-between; align-items:center;">
            <span id="rekapDokModalFooterInfo" style="font-size:9.5px; color:var(--text-muted);"></span>
            <button type="button" class="ant-btn ant-btn-primary" onclick="closeRekapDokumenModal()" data-i18n="btn_close" style="height:22px; font-size:9.5px; padding:0 12px;">Tutup</button>
        </div>
    </div>
</div>

<script>
    // =========================================================================
    // FITUR INTERAKTIF TAB 1A & 1B: PEMASUKAN & PENGELUARAN (PowerBuilder TPB-ERP)
    // =========================================================================

    // Toggle Tampilan Grup (Client-side instant zero-reload toggle dengan Merge Cell / Rowspan)
    function toggleGroupMode(isGrouped) {
        const input = document.getElementById('inputGroupMode');
        if (input) input.value = isGrouped ? '1' : '0';
        try { localStorage.setItem('it_group_mode', isGrouped ? '1' : '0'); } catch(e){}

        const rows = document.querySelectorAll('#mainDataTable tbody tr[data-row-idx]');
        rows.forEach(tr => {
            const isFirst = tr.getAttribute('data-is-first') === '1';
            const groupNo = tr.getAttribute('data-group-no');
            const rowNo   = tr.getAttribute('data-row-no');
            const span    = parseInt(tr.getAttribute('data-group-span') || '1', 10);

            const noCell = tr.querySelector('.col-no');
            const grpCells = tr.querySelectorAll('.col-grp');

            if (isGrouped) {
                if (isFirst) {
                    if (noCell) {
                        if (span > 1) {
                            noCell.setAttribute('rowspan', span);
                        } else {
                            noCell.removeAttribute('rowspan');
                        }
                        noCell.style.display = '';
                        noCell.style.verticalAlign = 'top';
                        (noCell.querySelector('.grp-sticky-inner') || noCell).innerText = groupNo;
                    }
                    grpCells.forEach(td => {
                        // Jangan tampilkan No. AJU jika show_ext sedang off
                        if (td.classList.contains('col-ext-aju')) {
                            const showExt = document.getElementById('chkShowAjuNettoGross') ? document.getElementById('chkShowAjuNettoGross').checked : true;
                            if (!showExt) {
                                td.style.display = 'none';
                                return;
                            }
                        }
                        if (span > 1) {
                            td.setAttribute('rowspan', span);
                        } else {
                            td.removeAttribute('rowspan');
                        }
                        td.style.display = '';
                        td.style.verticalAlign = 'top';
                    });
                } else {
                    if (noCell) {
                        noCell.removeAttribute('rowspan');
                        noCell.style.display = 'none';
                    }
                    grpCells.forEach(td => {
                        td.removeAttribute('rowspan');
                        td.style.display = 'none';
                    });
                }
            } else {
                // Tampilan Flat (Un-grouped)
                if (noCell) {
                    noCell.removeAttribute('rowspan');
                    noCell.style.display = '';
                    noCell.style.verticalAlign = '';
                    (noCell.querySelector('.grp-sticky-inner') || noCell).innerText = rowNo;
                }
                grpCells.forEach(td => {
                    if (td.classList.contains('col-ext-aju')) {
                        const showExt = document.getElementById('chkShowAjuNettoGross') ? document.getElementById('chkShowAjuNettoGross').checked : true;
                        if (!showExt) {
                            td.style.display = 'none';
                            return;
                        }
                    }
                    td.removeAttribute('rowspan');
                    td.style.display = '';
                    td.style.verticalAlign = '';
                });
            }
        });
    }

    // Toggle Tampilkan No. AJU, Netto, Gross (Client-side instant toggle)
    function toggleAjuNettoGross(show) {
        const input = document.getElementById('inputShowExt');
        if (input) input.value = show ? '1' : '0';
        try { localStorage.setItem('it_show_ext', show ? '1' : '0'); } catch(e){}

        const isGrouped = document.getElementById('chkGroupMode') ? document.getElementById('chkGroupMode').checked : false;

        const extCols = document.querySelectorAll('.col-ext');
        extCols.forEach(el => {
            if (isGrouped && el.classList.contains('col-ext-aju')) {
                const tr = el.closest('tr');
                if (tr && tr.getAttribute('data-is-first') !== '1') {
                    el.style.display = 'none';
                    return;
                }
            }
            el.style.display = show ? '' : 'none';
        });
    }

    // Row selection highlight (Sky Blue)
    function selectReportRow(tr) {
        document.querySelectorAll('#mainDataTable tbody tr.row-selected').forEach(r => r.classList.remove('row-selected'));
        tr.classList.add('row-selected');
    }

    // Global IT Inventory Loader Helpers
    function showItInvLoader(title, sub) {
        const ov = document.getElementById('itInvLoaderOverlay');
        if (!ov) return;
        const t = document.getElementById('itInvLoaderTitle');
        const s = document.getElementById('itInvLoaderSub');
        if (t && title) t.innerText = title;
        if (s && sub) s.innerText = sub;
        ov.classList.add('active');
    }
    function hideItInvLoader() {
        const ov = document.getElementById('itInvLoaderOverlay');
        if (ov) ov.classList.remove('active');
    }
    window.addEventListener('pageshow', function() {
        hideItInvLoader();
    });

    // Pasang loader otomatis pada perpindahan tab & navigasi link IT Inventory
    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('.ant-tabs-tab, .bc-tile-card, .bc-kpi-link').forEach(a => {
            a.addEventListener('click', function(e) {
                if (e.ctrlKey || e.metaKey || e.shiftKey || this.target === '_blank') return;
                const label = (this.innerText || '').trim().replace(/\s+/g, ' ');
                showItInvLoader('Membuka ' + (label || 'IT Inventory') + '...', 'Menarik data terbaru dari database, mohon tunggu.');
            });
        });
    });

    // Cetak ke PDF
    function printReport() {
        const prevTitle = document.title;
        const activeTab = '<?= $activeTab ?>';
        const sheetCode = (activeTab || "1A").toUpperCase();
        let tabWord = 'Pemasukan';
        if (sheetCode === '1B') tabWord = 'Pengeluaran';
        else if (sheetCode === '1C') tabWord = 'Posisi_WIP';
        else if (sheetCode === '1D') tabWord = 'Mutasi';
        const dateStr = (sheetCode === '1C') ? '<?= htmlspecialchars($tgl2) ?>' : '<?= htmlspecialchars($tgl1) ?>_sd_<?= htmlspecialchars($tgl2) ?>';
        document.title = "Laporan_" + sheetCode + "_" + tabWord + "_" + dateStr;
        window.print();
        setTimeout(() => { document.title = prevTitle; }, 1000);
    }

    // Parse angka aman tanpa tertukar koma ribuan vs desimal titik/koma
    function parseSafeExportNumber(txt) {
        if (txt === null || txt === undefined) return null;
        let s = String(txt).trim();
        if (s === '' || s === '-') return null;
        // Format US: 1,234.56 atau 1,234,567.89
        if (/^-?\d{1,3}(,\d{3})+(\.\d+)?$/.test(s)) {
            s = s.replace(/,/g, '');
        } else if (/^-?\d{1,3}(\.\d{3})+(,\d+)?$/.test(s)) {
            // Format ID: 1.234,56
            s = s.replace(/\./g, '').replace(',', '.');
        } else if (/^-?\d+,\d{1,4}$/.test(s)) {
            // Angka desimal koma sederhana mis: 12,50
            s = s.replace(',', '.');
        } else {
            s = s.replace(/,/g, '');
        }
        const n = Number(s);
        return Number.isFinite(n) ? n : null;
    }

    // Engine Bersama Export Excel Profesional (.xlsx) dengan Border, Tipe Kolom Ketat, & Auto-Width
    function exportStyledTableToXlsx(tableEl, opts) {
        if (typeof XLSX === 'undefined') {
            alert('Library Excel (XLSX) belum selesai termuat. Silakan gunakan tombol CSV.');
            return;
        }
        if (!tableEl) return;

        showItInvLoader('Menyusun File Excel (.xlsx)...', 'Memformat header, border, tipe teks/angka, dan lebar kolom...');

        setTimeout(() => {
            try {
                const clone = tableEl.cloneNode(true);
                const removeColExt = opts && opts.respectExtToggle
                    ? !(document.getElementById('chkShowAjuNettoGross') ? document.getElementById('chkShowAjuNettoGross').checked : true)
                    : false;
                if (removeColExt) {
                    clone.querySelectorAll('.col-ext').forEach(el => el.remove());
                }

                // Hapus tombol aksi/icon sort/resizer agar isi sel bersih
                clone.querySelectorAll('.sort-icon, .col-resizer, button').forEach(el => el.remove());

                // Kumpulkan baris per section (thead, visible tbody, tfoot)
                const sectionRows = [];
                const pushRows = (secName, rows) => {
                    rows.forEach((tr, rowIdxInSec) => {
                        if (secName === 'tbody' && tr.style.display === 'none') return;
                        // Skip pesan kosong tunggal colspan panjang di Excel kalau ada, tetap aman ditangani
                        const cells = [];
                        Array.from(tr.children).forEach(cell => {
                            if (cell.style.display === 'none') return;
                            cells.push(cell);
                        });
                        if (cells.length > 0) {
                            sectionRows.push({ secName, cells, rowIdxInSec });
                        }
                    });
                };

                const thead = clone.querySelector('thead');
                const tbody = clone.querySelector('tbody');
                const tfoot = clone.querySelector('tfoot');
                if (thead) pushRows('thead', Array.from(thead.rows));
                if (tbody) pushRows('tbody', Array.from(tbody.rows));
                if (tfoot) pushRows('tfoot', Array.from(tfoot.rows));

                // Tentukan jumlah kolom aktual menggunakan matriks okupansi
                const occupied = {};
                const gridData = [];
                const merges = [];
                const headerOffset = (opts && opts.title) ? 3 : 0;
                let maxCols = 0;

                sectionRows.forEach((secObj, rIdxRaw) => {
                    const r = rIdxRaw + headerOffset;
                    if (!occupied[r]) occupied[r] = {};
                    let c = 0;
                    secObj.cells.forEach(cell => {
                        while (occupied[r][c]) c++;
                        const colspan = Math.max(1, parseInt(cell.getAttribute('colspan') || '1', 10));
                        const rowspan = Math.max(1, parseInt(cell.getAttribute('rowspan') || '1', 10));

                        // Ambil teks bersih & metadata export
                        const expType = cell.getAttribute('data-export-type') || '';
                        const expDec  = cell.getAttribute('data-export-decimals');
                        const expRawAttr = cell.getAttribute('data-export-raw');
                        let textVal = (expRawAttr !== null) ? String(expRawAttr) : String(cell.innerText || '');
                        textVal = textVal.replace(/[\u2195\u25B2\u25BC↕▲▼]/g, '').replace(/\u00a0/g, ' ').replace(/\r/g, '').trim();
                        if (secObj.secName === 'thead') {
                            textVal = textVal.replace(/[ \t]+\n/g, '\n').replace(/\n[ \t]+/g, '\n').trim();
                        }

                        const alignStyle = (cell.style.textAlign || (cell.classList.contains('c-r') ? 'right' : (cell.classList.contains('c-c') ? 'center' : ''))).toLowerCase();
                        gridData.push({ r, c, colspan, rowspan, secName: secObj.secName, expType, expDec, textVal, alignStyle });

                        for (let rr = r; rr < r + rowspan; rr++) {
                            if (!occupied[rr]) occupied[rr] = {};
                            for (let cc = c; cc < c + colspan; cc++) {
                                occupied[rr][cc] = true;
                            }
                        }
                        if (colspan > 1 || rowspan > 1) {
                            merges.push({ s: { r, c }, e: { r: r + rowspan - 1, c: c + colspan - 1 } });
                        }
                        if (c + colspan > maxCols) maxCols = c + colspan;
                        c += colspan;
                    });
                });

                const totalRows = sectionRows.length + headerOffset;
                const borderAllThin = {
                    top:    { style: 'thin', color: { rgb: 'CBD5E1' } },
                    bottom: { style: 'thin', color: { rgb: 'CBD5E1' } },
                    left:   { style: 'thin', color: { rgb: 'CBD5E1' } },
                    right:  { style: 'thin', color: { rgb: 'CBD5E1' } }
                };
                const borderHead = {
                    top:    { style: 'thin', color: { rgb: '0F172A' } },
                    bottom: { style: 'medium', color: { rgb: '0F172A' } },
                    left:   { style: 'thin', color: { rgb: '334155' } },
                    right:  { style: 'thin', color: { rgb: '334155' } }
                };
                const borderFoot = {
                    top:    { style: 'thin', color: { rgb: '475569' } },
                    bottom: { style: 'double', color: { rgb: '0F172A' } },
                    left:   { style: 'thin', color: { rgb: 'CBD5E1' } },
                    right:  { style: 'thin', color: { rgb: 'CBD5E1' } }
                };

                const ws = {};
                const colMaxLen = new Array(Math.max(1, maxCols)).fill(8);
                const rowHeights = [];

                // Tambah judul laporan di baris 1..3 bila tersedia
                if (headerOffset === 3) {
                    const lastCol = Math.max(0, maxCols - 1);
                    merges.unshift({ s: { r: 2, c: 0 }, e: { r: 2, c: lastCol } });
                    merges.unshift({ s: { r: 1, c: 0 }, e: { r: 1, c: lastCol } });
                    merges.unshift({ s: { r: 0, c: 0 }, e: { r: 0, c: lastCol } });

                    ws[XLSX.utils.encode_cell({ r: 0, c: 0 })] = {
                        t: 's', v: opts.title,
                        s: { font: { name: 'Calibri', sz: 13, bold: true, color: { rgb: '0F172A' } }, alignment: { horizontal: 'center', vertical: 'center' } }
                    };
                    ws[XLSX.utils.encode_cell({ r: 1, c: 0 })] = {
                        t: 's', v: opts.subtitle || '',
                        s: { font: { name: 'Calibri', sz: 10, bold: true, color: { rgb: '475569' } }, alignment: { horizontal: 'center', vertical: 'center' } }
                    };
                    ws[XLSX.utils.encode_cell({ r: 2, c: 0 })] = { t: 's', v: '' };
                    rowHeights[0] = { hpt: 24 };
                    rowHeights[1] = { hpt: 18 };
                    rowHeights[2] = { hpt: 8 };
                }

                // Isi setiap sel + salin border ke seluruh area merge cell agar garis tabel utuh
                gridData.forEach(item => {
                    const isHead = item.secName === 'thead';
                    const isFoot = item.secName === 'tfoot';
                    const isZebra = (!isHead && !isFoot && ((item.r - headerOffset) % 2 === 1));
                    const vAlign = item.rowspan > 1 && !isHead ? 'top' : 'center';

                    let cellObj = null;
                    if (isHead) {
                        cellObj = {
                            t: 's', v: item.textVal,
                            s: {
                                font: { name: 'Calibri', sz: 10, bold: true, color: { rgb: 'FFFFFF' } },
                                fill: { patternType: 'solid', fgColor: { rgb: '1E3A5F' } },
                                border: borderHead,
                                alignment: { horizontal: 'center', vertical: 'center', wrapText: true }
                            }
                        };
                        rowHeights[item.r] = { hpt: item.textVal.includes('\n') ? 32 : 24 };
                    } else {
                        const baseFill = isFoot
                            ? { patternType: 'solid', fgColor: { rgb: 'E2E8F0' } }
                            : (isZebra ? { patternType: 'solid', fgColor: { rgb: 'F8FAFC' } } : { patternType: 'solid', fgColor: { rgb: 'FFFFFF' } });
                        const baseBorder = isFoot ? borderFoot : borderAllThin;
                        const baseFont = isFoot
                            ? { name: 'Calibri', sz: 10, bold: true, color: { rgb: '0F172A' } }
                            : { name: 'Calibri', sz: 10, bold: false, color: { rgb: '1E293B' } };

                        let wroteNum = false;
                        if (item.expType === 'int') {
                            const iv = parseInt(item.textVal.replace(/[^\d-]/g, ''), 10);
                            if (Number.isFinite(iv) && item.textVal !== '') {
                                cellObj = {
                                    t: 'n', v: iv, z: '#,##0',
                                    s: {
                                        font: baseFont, fill: baseFill, border: baseBorder, numFmt: '#,##0',
                                        alignment: { horizontal: item.alignStyle === 'right' ? 'right' : 'center', vertical: vAlign }
                                    }
                                };
                                wroteNum = true;
                            }
                        } else if (item.expType === 'num') {
                            const nv = parseSafeExportNumber(item.textVal);
                            if (nv !== null) {
                                const nf = (item.expDec === '0') ? '#,##0' : '#,##0.00';
                                cellObj = {
                                    t: 'n', v: nv, z: nf,
                                    s: {
                                        font: baseFont, fill: baseFill, border: baseBorder, numFmt: nf,
                                        alignment: { horizontal: 'right', vertical: vAlign }
                                    }
                                };
                                wroteNum = true;
                            }
                        } else if (item.expType === '' && !isFoot && item.alignStyle === 'right') {
                            // Fallback aman hanya untuk sel rata kanan tanpa tipe eksplisit (bukan Kode/HS/No AJU)
                            const nv = parseSafeExportNumber(item.textVal);
                            if (nv !== null) {
                                const nf = (item.expDec === '0') ? '#,##0' : '#,##0.00';
                                cellObj = {
                                    t: 'n', v: nv, z: nf,
                                    s: {
                                        font: baseFont, fill: baseFill, border: baseBorder, numFmt: nf,
                                        alignment: { horizontal: 'right', vertical: vAlign }
                                    }
                                };
                                wroteNum = true;
                            }
                        }

                        if (!wroteNum) {
                            const hAlign = item.alignStyle === 'right' ? 'right' : (item.alignStyle === 'center' ? 'center' : 'left');
                            cellObj = {
                                t: 's', v: item.textVal, z: '@',
                                s: {
                                    font: baseFont, fill: baseFill, border: baseBorder, numFmt: '@',
                                    alignment: { horizontal: hAlign, vertical: vAlign, wrapText: true }
                                }
                            };
                        }
                    }

                    const topLeftAddr = XLSX.utils.encode_cell({ r: item.r, c: item.c });
                    ws[topLeftAddr] = cellObj;

                    // Pastikan semua sel yang tertutup merge memiliki style border yang sama
                    for (let rr = item.r; rr < item.r + item.rowspan; rr++) {
                        for (let cc = item.c; cc < item.c + item.colspan; cc++) {
                            if (rr === item.r && cc === item.c) continue;
                            ws[XLSX.utils.encode_cell({ r: rr, c: cc })] = { t: 's', v: '', s: cellObj.s };
                        }
                    }

                    // Hitung lebar kolom otomatis (hanya untuk sel single-colspan agar judul gabungan tidak melebar berlebihan)
                    if (item.colspan === 1) {
                        const minF = (item.expType === 'int' || item.expDec === '0') ? 0 : 2;
                        const maxF = (item.expType === 'int' || item.expDec === '0') ? 0 : 2;
                        const lines = String(cellObj.t === 'n' ? cellObj.v.toLocaleString('en-US', { minimumFractionDigits: minF, maximumFractionDigits: maxF }) : item.textVal).split('\n');
                        lines.forEach(ln => {
                            const len = ln.length;
                            if (len > colMaxLen[item.c]) colMaxLen[item.c] = len;
                        });
                    }
                });

                ws['!ref'] = XLSX.utils.encode_range({
                    s: { r: 0, c: 0 },
                    e: { r: Math.max(0, totalRows - 1), c: Math.max(0, maxCols - 1) }
                });
                ws['!merges'] = merges;
                ws['!cols'] = colMaxLen.map((l, idx) => {
                    const w = Math.min(48, Math.max(idx === 0 ? 6 : 10, l + 4));
                    return { wch: w };
                });
                if (rowHeights.length > 0) ws['!rows'] = rowHeights;

                const wb = XLSX.utils.book_new();
                const sheetName = String((opts && opts.sheetName) || 'Laporan').replace(/[:\\/?*\[\]]/g, '_').substring(0, 31);
                XLSX.utils.book_append_sheet(wb, ws, sheetName);
                XLSX.writeFile(wb, (opts && opts.fileName) || 'IT_Inventory.xlsx');
            } finally {
                hideItInvLoader();
            }
        }, 40);
    }

    // Export Table Tab 1A / 1B / 1C / 1D to Excel (.xlsx)
    function exportToExcelCustom(tabName) {
        const table = document.getElementById("mainDataTable");
        if (!table) return;

        const sheetCode = (tabName || "1A").toUpperCase();
        const dateStr = new Date().toISOString().slice(0, 10);
        let tabWord = 'Pemasukan';
        if (sheetCode === '1B') tabWord = 'Pengeluaran';
        else if (sheetCode === '1C') tabWord = 'Posisi_WIP';
        else if (sheetCode === '1D') tabWord = 'Pertanggungjawaban_Mutasi';

        exportStyledTableToXlsx(table, {
            respectExtToggle: true,
            title: <?= json_encode($reportBannerTitle ?? 'Laporan IT Inventory') ?>,
            subtitle: <?= json_encode($cmp_name . ' - ' . (($activeTab === '1c') ? 'Posisi Cut-off : ' . $tgl2 : 'Periode : ' . $tgl1 . ' s/d ' . $tgl2 . (in_array($activeTab, ['1a', '1b']) ? ($tgl_type === 'tgl_daftar' ? ' (Tgl Daftar)' : ' (Tgl Aktual / TGL_PROSES)') : ' (TGL_PROSES)'))) ?>,
            sheetName: "Laporan_" + sheetCode,
            fileName: "Laporan_" + sheetCode + "_" + tabWord + "_" + dateStr + ".xlsx"
        });
    }
    function copyTableClipboard() {
        const table = document.getElementById("mainDataTable");
        let csv = [];
        for (let row of table.rows) {
            if (row.style.display === 'none') continue;
            let cols = [];
            for (let cell of row.cells) {
                if (cell.style.display === 'none') continue;
                const text = cell.innerText.replace(/[\u2195\u25B2\u25BC↕▲▼]/g, '').replace(/"/g, '""').trim();
                cols.push('"' + text + '"');
            }
            csv.push(cols.join("\t"));
        }
        navigator.clipboard.writeText(csv.join("\n")).then(() => {
            showSuccess("Tabel berhasil disalin ke clipboard!", "Tersalin");
        }).catch(() => {
            showInfo("Gagal menyalin otomatis. Silakan blok tabel dan salin secara manual.");
        });
    }

    // Export Table Log / Tab Lain ke Excel (.xlsx) dengan style profesional
    function exportToExcel(tabName) {
        const table = document.getElementById("mainDataTable");
        if (!table) return;
        const sheetName = ("IT_Inv_" + (tabName || "Data")).substring(0, 31);
        const dateStr = new Date().toISOString().slice(0, 10);
        exportStyledTableToXlsx(table, {
            respectExtToggle: false,
            title: "IT Inventory - " + (tabName || "Data").toUpperCase(),
            subtitle: <?= json_encode($cmp_name . ' - Periode : ' . $tgl1 . ' s/d ' . $tgl2) ?>,
            sheetName: sheetName,
            fileName: "IT_Inventory_" + (tabName || "Data").toUpperCase() + "_" + dateStr + ".xlsx"
        });
    }

    // Live Instant Search across all columns (mendukung filterSearchKw & tableFilterInput)
    function filterTableInstant(valOpt) {
        const input = document.getElementById("tableFilterInput") || document.getElementById("filterSearchKw");
        const rawVal = (typeof valOpt === 'string') ? valOpt : (input ? input.value : '');
        const filter = rawVal.toLowerCase().trim();
        const table = document.getElementById("mainDataTable");
        if (!table) return;
        const tbody = table.querySelector("tbody");
        if (!tbody) return;
        const rows = tbody.querySelectorAll("tr");

        let visibleCount = 0;
        rows.forEach(row => {
            if (row.cells.length <= 1) return; // message row
            const text = (row.textContent || '').toLowerCase();
            if (filter === '' || text.indexOf(filter) !== -1) {
                row.style.display = '';
                visibleCount++;
            } else {
                row.style.display = 'none';
            }
        });

        const badge = document.getElementById("rowCountBadge");
        if (badge) {
            if (filter === '') {
                badge.innerText = visibleCount + " Baris Data";
                badge.className = "ant-badge ant-badge-blue";
            } else {
                badge.innerText = visibleCount + " Ditemukan";
                badge.className = visibleCount > 0 ? "ant-badge ant-badge-green" : "ant-badge ant-badge-red";
            }
        }
    }

    function clearTableFilter() {
        const input = document.getElementById("tableFilterInput");
        if (input) {
            input.value = "";
            filterTableInstant();
        }
    }

    // Multi-type Table Header Sorting (Number, Date, Text)
    let currentSortCol = -1;
    let currentSortDir = 'asc';

    function sortTable(colIndex) {
        const table = document.getElementById("mainDataTable");
        if (!table) return;
        const tbody = table.querySelector("tbody");
        if (!tbody) return;
        const rows = Array.from(tbody.querySelectorAll("tr"));
        if (rows.length === 0 || (rows.length === 1 && rows[0].cells.length <= 1)) return;

        // Jika sedang dalam tampilan group (merge cell), kembalikan ke un-grouped dulu agar sorting baris akurat
        const chkGroup = document.getElementById('chkGroupMode');
        if (chkGroup && chkGroup.checked) {
            chkGroup.checked = false;
            toggleGroupMode(false);
        }

        if (currentSortCol === colIndex) {
            currentSortDir = (currentSortDir === 'asc') ? 'desc' : 'asc';
        } else {
            currentSortCol = colIndex;
            currentSortDir = 'asc';
        }

        // Update sort indicator icons
        const ths = table.querySelectorAll("thead th");
        ths.forEach((th, idx) => {
            const icon = th.querySelector(".sort-icon");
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

            // Try clean numeric
            const cleanA = cellA.replace(/,/g, '').replace(/[^\d.-]/g, '');
            const cleanB = cellB.replace(/,/g, '').replace(/[^\d.-]/g, '');
            const numA = parseFloat(cleanA);
            const numB = parseFloat(cleanB);

            let comp = 0;
            if (!isNaN(numA) && !isNaN(numB) && cellA !== '' && cellB !== '' && !cellA.includes('-') && !cellA.match(/^[A-Za-z]/)) {
                comp = numA - numB;
            } else if (cellA.match(/^\d{4}-\d{2}-\d{2}/) && cellB.match(/^\d{4}-\d{2}-\d{2}/)) {
                comp = Date.parse(cellA) - Date.parse(cellB);
            } else {
                comp = cellA.localeCompare(cellB, undefined, { numeric: true, sensitivity: 'base' });
            }

            return currentSortDir === 'asc' ? comp : -comp;
        });

        // Reorder rows
        rows.forEach(r => tbody.appendChild(r));

        // Renumber No column if first column is No
        let noIdx = 1;
        rows.forEach(r => {
            if (r.cells.length > 1 && r.cells[0]) {
                r.cells[0].innerText = noIdx++;
            }
        });
    }

    // -------------------------------------------------------------
    // ENTERPRISE COLUMN RESIZING ENGINE (WITH LOCALSTORAGE PERSIST)
    // -------------------------------------------------------------
    function initColumnResizing() {
        const table = document.getElementById("mainDataTable");
        if (!table) return;
        const activeTab = '<?= $activeTab ?>';
        const tabKey = 'it_inv_col_widths_v2_' + activeTab;

        const leafThs = table.querySelectorAll("thead th.th-leaf");
        if (!leafThs || leafThs.length === 0) return;

        // Restore saved widths from localStorage
        let savedWidths = {};
        try {
            const raw = localStorage.getItem(tabKey);
            if (raw) savedWidths = JSON.parse(raw);
        } catch(e) {}

        const colWidthsMap = Object.assign({}, savedWidths);
        let colStyleEl = document.getElementById('itColWidthStyle');
        if (!colStyleEl) {
            colStyleEl = document.createElement('style');
            colStyleEl.id = 'itColWidthStyle';
            document.head.appendChild(colStyleEl);
        }
        const syncColWidthCss = () => {
            let css = '';
            for (const cid in colWidthsMap) {
                const w = parseInt(colWidthsMap[cid], 10);
                if (w > 20) {
                    css += `#mainDataTable th[data-col="${cid}"],#mainDataTable td[data-col="${cid}"]{width:${w}px;max-width:${w}px;}#mainDataTable td[data-col="${cid}"].col-wrap-text{white-space:normal;}\n`;
                }
            }
            colStyleEl.textContent = css;
        };
        const applyCellColWidth = (colId, w) => {
            if (!colId) return;
            if (w > 0) {
                colWidthsMap[colId] = w;
            } else {
                delete colWidthsMap[colId];
            }
            syncColWidthCss();
        };
        syncColWidthCss();

        leafThs.forEach(th => {
            const colId = th.getAttribute('data-col');
            if (savedWidths && savedWidths[colId]) {
                const w = parseInt(savedWidths[colId], 10);
                if (w > 20) {
                    th.style.width = w + 'px';
                    th.style.minWidth = w + 'px';
                    th.style.maxWidth = w + 'px';
                }
            }

            if (th.querySelector('.col-resizer')) return;

            const resizer = document.createElement('div');
            resizer.className = 'col-resizer';
            resizer.title = 'Tarik tepi untuk mengatur lebar kolom (Dobel-klik untuk reset)';
            th.appendChild(resizer);

            let startX = 0;
            let startWidth = 0;

            const onMouseMove = (e) => {
                const diff = e.pageX - startX;
                const newW = Math.max(25, startWidth + diff);
                th.style.width = newW + 'px';
                th.style.minWidth = newW + 'px';
                th.style.maxWidth = newW + 'px';
                applyCellColWidth(colId, newW);
                resizer.classList.add('is-resizing');
            };

            const onMouseUp = () => {
                resizer.classList.remove('is-resizing');
                document.removeEventListener('mousemove', onMouseMove);
                document.removeEventListener('mouseup', onMouseUp);

                try {
                    let cur = {};
                    try {
                        const r = localStorage.getItem(tabKey);
                        if (r) cur = JSON.parse(r);
                    } catch(e) {}
                    cur[colId] = Math.round(th.getBoundingClientRect().width);
                    localStorage.setItem(tabKey, JSON.stringify(cur));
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

            // Dobel-klik resizer untuk mengembalikan kolom tersebut ke ukuran bawaan
            resizer.addEventListener('dblclick', (e) => {
                e.preventDefault();
                e.stopPropagation();
                th.style.width = '';
                th.style.minWidth = '';
                th.style.maxWidth = '';
                applyCellColWidth(colId, 0);
                try {
                    let cur = {};
                    try {
                        const r = localStorage.getItem(tabKey);
                        if (r) cur = JSON.parse(r);
                    } catch(e) {}
                    delete cur[colId];
                    localStorage.setItem(tabKey, JSON.stringify(cur));
                } catch(e) {}
            });
        });
    }

    function resetColumnWidths() {
        const activeTab = '<?= $activeTab ?>';
        const tabKey = 'it_inv_col_widths_v2_' + activeTab;
        try {
            localStorage.removeItem(tabKey);
        } catch(e) {}
        const colStyleEl = document.getElementById('itColWidthStyle');
        if (colStyleEl) colStyleEl.textContent = '';
        const table = document.getElementById("mainDataTable");
        if (!table) return;
        const leafThs = table.querySelectorAll("thead th.th-leaf");
        leafThs.forEach(th => {
            th.style.width = '';
            th.style.minWidth = '';
            th.style.maxWidth = '';
        });
        if (typeof Swal !== 'undefined') {
            Swal.fire({
                icon: 'success',
                title: window.ItInvI18n ? ItInvI18n.t('swal_col_reset_t', 'Ukuran Kolom Direset') : 'Ukuran Kolom Direset',
                text: window.ItInvI18n ? ItInvI18n.t('swal_col_reset_m', 'Lebar kolom tabel telah dikembalikan ke ukuran standar bawaan.') : 'Lebar kolom tabel telah dikembalikan ke ukuran standar bawaan.',
                timer: 1500,
                showConfirmButton: false,
                toast: true,
                position: 'top-end'
            });
        }
    }

    function initSortableTable() {
        const table = document.getElementById("mainDataTable");
        if (!table) return;
        const activeTab = '<?= $activeTab ?>';
        // Tab 1A (Pemasukan) & 1B (Pengeluaran) menggunakan urutan terstruktur dari SQL (ORDER BY Dokumen & Tanggal)
        // Header 2-tingkat dibiarkan bersih tanpa panah sort (bebas simbol ↕).
        if (activeTab === '1a' || activeTab === '1b') {
            return;
        }
        const ths = table.querySelectorAll("thead tr:last-child th");
        ths.forEach((th, idx) => {
            if (idx === 0) return; // Skip "No" column
            th.classList.add("sortable-th");
            th.title = "Klik untuk mengurutkan (Sort)";
            th.addEventListener("click", () => sortTable(idx));
        });
    }

    function syncItTheadHeight() {
        const table = document.getElementById("mainDataTable");
        const scroller = table ? table.closest(".table-scroll") : null;
        const thead = table ? table.querySelector("thead") : null;
        if (scroller && thead) {
            scroller.style.setProperty("--it-thead-h", thead.offsetHeight + "px");
        }
    }

    function init1DTableDelegation() {
        const table = document.getElementById("mainDataTable");
        const tbody = table ? table.querySelector("tbody") : null;
        if (!tbody || tbody.dataset.delegated1d === '1') return;
        tbody.dataset.delegated1d = '1';
        const t1 = <?= json_encode($tgl1) ?>;
        const t2 = <?= json_encode($tgl2) ?>;

        tbody.addEventListener("click", function(e) {
            const mutLink = e.target.closest("td.js-mut-in a, td.js-mut-out a");
            const tr = e.target.closest("tr");
            if (!tr || !tr.hasAttribute("data-kode")) return;
            selectReportRow(tr);
            if (mutLink) {
                e.preventDefault();
                const td = mutLink.closest("td");
                const ab = td.classList.contains("js-mut-in") ? "A" : "B";
                openMutasiDetail(tr.getAttribute("data-kode"), ab, t1, t2, tr.getAttribute("data-klas"));
            }
        });

        tbody.addEventListener("dblclick", function(e) {
            const mutTd = e.target.closest("td.js-mut-in, td.js-mut-out");
            if (!mutTd) return;
            const tr = mutTd.closest("tr");
            if (!tr || !tr.hasAttribute("data-kode")) return;
            const ab = mutTd.classList.contains("js-mut-in") ? "A" : "B";
            openMutasiDetail(tr.getAttribute("data-kode"), ab, t1, t2, tr.getAttribute("data-klas"));
        });

        tbody.addEventListener("contextmenu", function(e) {
            const tr = e.target.closest("tr");
            if (!tr || !tr.hasAttribute("data-kode")) return;
            handle1DContextMenu(e, tr);
        });
    }

    function toggle1DRegVersion(ver) {
        const mode = (ver === 'legacy') ? 'legacy' : 'per6';
        const input = document.getElementById('inputRegVer1D');
        const sel = document.getElementById('selRegVer1D');
        if (input) input.value = mode;
        if (sel) sel.value = mode;
        try { localStorage.setItem('it_inv_1d_reg_ver', mode); } catch (e) {}
        document.querySelectorAll('.col-1d-jml').forEach(el => {
            el.style.display = (mode === 'legacy') ? 'none' : '';
        });
        const tab1dLink = document.querySelector('a.ant-tabs-tab[href*="tab=1d"]');
        if (tab1dLink && tab1dLink.href) {
            try {
                const u = new URL(tab1dLink.href, window.location.origin);
                u.searchParams.set('reg_ver', mode);
                tab1dLink.href = u.pathname + u.search;
            } catch (e) {}
        }
        syncItTheadHeight();
    }

    document.addEventListener("DOMContentLoaded", function() {
        <?php if ($activeTab === '1d' && !$has_reg_ver_param): ?>
        try {
            const savedRegVer = localStorage.getItem('it_inv_1d_reg_ver');
            if (savedRegVer === 'legacy' || savedRegVer === 'per6') {
                toggle1DRegVersion(savedRegVer);
            }
        } catch (e) {}
        <?php endif; ?>
        initColumnResizing();
        initSortableTable();
        init1DTableDelegation();
        syncItTheadHeight();
        window.addEventListener("resize", syncItTheadHeight);
        window.addEventListener("it_inv_language_changed", () => setTimeout(syncItTheadHeight, 20));
    });

    // Export Table to CSV
    function exportTableToCSV(tabName) {
        const table = document.getElementById("mainDataTable");
        let csv = [];
        for (let row of table.rows) {
            if (row.style.display === 'none') continue;
            let cols = [];
            for (let cell of row.cells) {
                if (cell.style.display === 'none') continue;
                const text = cell.innerText.replace(/[\u2195\u25B2\u25BC↕▲▼]/g, '').replace(/"/g, '""').trim();
                cols.push('"' + text + '"');
            }
            csv.push(cols.join(","));
        }
        const blob = new Blob([csv.join("\n")], { type: 'text/csv;charset=utf-8;' });
        const link = document.createElement("a");
        link.href = URL.createObjectURL(blob);
        link.download = "IT_Inventory_" + tabName.toUpperCase() + "_" + new Date().toISOString().slice(0,10) + ".csv";
        link.click();
    }

    // Detail Breakdown Mutasi (MASUK / KELUAR) Modal & Pop-out
    let currentMutasiParams = {};

    function openMutasiDetail(kode, ab, tgl1, tgl2, klas) {
        if (!kode) return;
        currentMutasiParams = { kode, ab, tgl1, tgl2, klas };
        
        const mask = document.getElementById('mutasiModalMask');
        const title = document.getElementById('mutasiModalTitle');
        const sub = document.getElementById('mutasiModalSub');
        const icon = document.getElementById('mutasiModalIcon');
        const body = document.getElementById('mutasiModalBody');
        const countBadge = document.getElementById('mutasiModalCount');

        const t = (k, fb) => (window.ItInvI18n ? ItInvI18n.t(k, fb) : fb);
        const abLabel = (ab === 'A') ? t('mut_in_label', 'MASUK') : t('mut_out_label', 'KELUAR');
        const abColor = (ab === 'A') ? '#52c41a' : '#f5222d';
        const iconClass = (ab === 'A') ? 'fa-arrow-down-long' : 'fa-arrow-up-long';

        if (icon) {
            icon.className = `fa-solid ${iconClass}`;
            icon.style.color = abColor;
        }
        if (title) title.innerText = `${t('modal_mutasi_title', 'Detail Mutasi')} ${abLabel} - ${kode}`;
        if (sub) sub.innerText = `${t('mut_period_prefix', 'Periode:')} ${tgl1} s/d ${tgl2}...`;
        if (countBadge) countBadge.innerText = '';
        if (body) {
            body.innerHTML = `
                <div style="text-align:center; padding:30px; color:var(--text-muted);">
                    <i class="fa-solid fa-spinner fa-spin" style="font-size:20px; color:var(--primary);"></i>
                    <div style="margin-top:8px;">${t('modal_mutasi_loading', 'Memuat rincian breakdown mutasi...')}</div>
                </div>`;
        }
        if (mask) mask.style.display = 'flex';

        fetch(`it_inventory.php?action=get_mutasi_detail&kode=${encodeURIComponent(kode)}&ab=${encodeURIComponent(ab)}&awal=${encodeURIComponent(tgl1)}&akhir=${encodeURIComponent(tgl2)}&klas=${encodeURIComponent(klas)}&cmp_id=<?= urlencode($cmp_id) ?>`)
            .then(res => res.json())
            .then(res => {
                if (res.status !== 'success') {
                    body.innerHTML = `<p style="color:red; text-align:center;">${t('mut_err_load', 'Gagal memuat rincian')}: ${res.message || 'Error'}</p>`;
                    return;
                }
                const decModeCur = document.querySelector('input[name="dec_mode"]')?.value || '<?= htmlspecialchars($dec_mode) ?>';
                const mutDec = (decModeCur === 'show') ? 2 : ((decModeCur === 'hide') ? 0 : (/raw\s*material|sample\s*material|supporting\s*material|bahan\s*penolong|^rm$|waste|scrap|^w$/i.test(String(klas || '')) ? 2 : 0));
                const fmtMut = (v) => {
                    const num = Number(v || 0);
                    if (Math.abs(num) < 0.00001) return (decModeCur === 'show') ? '0.00' : '0';
                    return num.toLocaleString('en-US', { minimumFractionDigits: mutDec, maximumFractionDigits: mutDec });
                };

                const resAbLabel = (ab === 'A') ? t('mut_in_label', res.label_ab) : t('mut_out_label', res.label_ab);
                if (title) title.innerText = `${t('modal_mutasi_title', 'Detail Mutasi')} ${resAbLabel} - ${res.kode} ${res.uraian ? ' - ' + res.uraian : ''}`;
                if (sub) sub.innerText = `${t('mut_period_prefix', 'Periode:')} ${res.awal} s/d ${res.akhir} • Total Qty: ${fmtMut(res.total_qty)} • ${res.count} ${t('mut_tx_word', 'Transaksi')}`;
                if (countBadge) countBadge.innerText = `${t('mut_total_tx', 'Total Transaksi:')} ${res.count}`;

                let html = `
                <table class="ant-table" id="mutasiDetailTable" style="width:100%; border:1px solid var(--border-table); font-size:9.5px;">
                    <thead>
                        <tr>
                            <th style="width:30px; text-align:center;">${t('th_no', 'No.')}</th>
                            <th style="text-align:center;">${t('mut_th_code', 'Kode Brg')}</th>
                            <th style="text-align:center;">${t('mut_th_sat', 'Sat')}</th>
                            <th style="text-align:right;">${t('mut_th_qty', 'Jumlah')}</th>
                            <th style="text-align:center;">${t('mut_th_docdate', 'Tgl Bukti')}</th>
                            <th>${t('mut_th_docno', 'No. Bukti')}</th>
                            <th>${res.label_bs}</th>
                            <th style="text-align:center;">BC</th>
                            <th style="text-align:center;">${t('mut_th_nodaf', 'Nomor Daftar')}</th>
                            <th style="text-align:center;">${t('mut_th_tgldaf', 'Tgl Daftar')}</th>
                            <th style="text-align:center;">${t('mut_th_aju', 'Nomor AJU')}</th>
                            <th style="text-align:center;">${t('mut_th_tglproses', 'Tgl Proses')}</th>
                        </tr>
                        <tr style="background:#ffe58f; color:#000; font-weight:700;">
                            <th colspan="3" style="text-align:center; background:#ffe58f !important; color:#000 !important;">${resAbLabel}</th>
                            <td style="text-align:right; font-weight:700; background:#ffe58f !important; color:#000 !important;">${fmtMut(res.total_qty)}</td>
                            <th colspan="8" style="background:#ffe58f !important;"></th>
                        </tr>
                    </thead>
                    <tbody>`;

                if (res.data.length === 0) {
                    html += `<tr><td colspan="12" style="text-align:center; padding:16px; color:var(--text-muted);">${t('mut_empty', 'Tidak ada transaksi rincian mutasi untuk barang ini.')}</td></tr>`;
                } else {
                    res.data.forEach((r, idx) => {
                        const no = idx + 1;
                        const jmlRaw = Number(r.JUMLAH || 0);
                        const jml = fmtMut(jmlRaw);
                        const jmlZeroClass = Math.abs(jmlRaw) < 0.00001 ? 'num-zero' : '';
                        const kodeStr = String(r.KODE_BARANG || '-').replace(/"/g, '&quot;');
                        const ajuStr = String(r.NOMOR_AJU || '-').replace(/"/g, '&quot;');
                        html += `
                        <tr>
                            <td style="text-align:center; color:var(--text-muted);" data-export-type="int" data-export-raw="${no}">${no}</td>
                            <td style="font-family:monospace; font-weight:600; color:var(--primary);" data-export-type="str" data-export-raw="${kodeStr}">${r.KODE_BARANG || '-'}</td>
                            <td style="text-align:center;" data-export-type="str">${r.SATUAN || '-'}</td>
                            <td class="${jmlZeroClass}" style="text-align:right; ${jmlZeroClass ? '' : 'font-weight:600;'}" data-export-type="num" data-export-raw="${jmlRaw}" data-export-decimals="${mutDec}">${jml}</td>
                            <td style="text-align:center;" data-export-type="str">${r.TGL_BUKTI || '-'}</td>
                            <td data-export-type="str">${r.NO_BUKTI || '-'}</td>
                            <td data-export-type="str">${r.NAMA_BS || '-'}</td>
                            <td style="text-align:center;" data-export-type="str">${r.BC || '-'}</td>
                            <td style="text-align:center;" data-export-type="str">${r.NOMOR_DOK || '-'}</td>
                            <td style="text-align:center;" data-export-type="str">${r.TGL_DOK || '-'}</td>
                            <td style="text-align:center; font-family:monospace;" data-export-type="str" data-export-raw="${ajuStr}">${r.NOMOR_AJU || '-'}</td>
                            <td style="text-align:center;" data-export-type="str">${r.TGL_PROSES || '-'}</td>
                        </tr>`;
                    });
                }

                html += `</tbody></table>`;
                body.innerHTML = html;
            })
            .catch(err => {
                body.innerHTML = `<p style="color:red; text-align:center;">Gagal menghubungi server: ${err}</p>`;
            });
    }

    function closeMutasiModal() {
        const mask = document.getElementById('mutasiModalMask');
        if (mask) mask.style.display = 'none';
    }

    function openExternalMutasiWindow() {
        if (!currentMutasiParams.kode) return;
        const { kode, ab, tgl1, tgl2, klas } = currentMutasiParams;
        const url = `mutasi.php?ab=${encodeURIComponent(ab)}&kode=${encodeURIComponent(kode)}&awal=${encodeURIComponent(tgl1)}&akhir=${encodeURIComponent(tgl2)}&klas=${encodeURIComponent(klas)}&cmp_id=<?= urlencode($cmp_id) ?>`;
        window.open(url, "popup2", "width=1100,height=500,scrollbars=yes,resizable=yes");
    }

    function exportMutasiModalToExcel() {
        const table = document.getElementById('mutasiDetailTable');
        if (!table) return;
        const sheetName = `Mutasi_${currentMutasiParams.ab === 'A' ? 'MASUK' : 'KELUAR'}`;
        exportStyledTableToXlsx(table, {
            respectExtToggle: false,
            title: `Detail Mutasi ${currentMutasiParams.ab === 'A' ? 'Masuk' : 'Keluar'} - ${currentMutasiParams.kode}`,
            subtitle: `Periode: ${currentMutasiParams.tgl1} s/d ${currentMutasiParams.tgl2} (${currentMutasiParams.klas || '-'})`,
            sheetName: sheetName,
            fileName: `Detail_Mutasi_${currentMutasiParams.kode}_${currentMutasiParams.ab}.xlsx`
        });
    }

    // Peta opsi Sub-Klasifikasi untuk Raw Materials, Finished Goods, dan Capital Goods
    const SUB_KLAS_OPTIONS_MAP = {
        'Raw Materials': <?= json_encode(array_values($rmGroupTypes)) ?>,
        'Finished Goods': <?= json_encode(array_values($fgGroupTypes)) ?>,
        'Capital Goods': <?= json_encode(array_values($cgTypes)) ?>
    };

    function populateSubKlasSelect(selectEl, containerEl, klasVal) {
        if (!selectEl || !containerEl) return;
        const opts = SUB_KLAS_OPTIONS_MAP[klasVal] || null;
        if (opts && opts.length > 0) {
            selectEl.innerHTML = '<option value="%">-- SEMUA KLAS --</option>' +
                opts.map(v => `<option value="${String(v).replace(/"/g, '&quot;')}">${v}</option>`).join('');
            selectEl.value = '%';
            containerEl.style.display = 'inline-flex';
        } else {
            selectEl.innerHTML = '<option value="%">-- SEMUA KLAS --</option>';
            selectEl.value = '%';
            containerEl.style.display = 'none';
        }
    }

    function handleKlasChange1AB(val) {
        populateSubKlasSelect(
            document.getElementById('subKlasSelect1AB'),
            document.getElementById('subKlasContainer1AB'),
            val
        );
    }

    // Toggle Sub-Klasifikasi Group RM, Group FG, dan Capital Goods
    function handleKlasChange(val) {
        const subContainer = document.getElementById('subKlasContainer');
        const subSelect = document.getElementById('subKlasSelect');
        const hidDec = document.getElementById('hid_chkDecMode1D');
        if (hidDec) hidDec.value = 'auto';
        populateSubKlasSelect(subSelect, subContainer, val);
        showItInvLoader((window.ItInvI18n ? ItInvI18n.t('loader_data_msg', 'Memuat data...') : 'Memuat data...') + ' (' + (val === '%' ? 'All' : val) + ')');
        document.getElementById('filterForm1D').submit();
    }

    // Detail Revisi Modal
    function showRevisiDetail(nomorAju, rowId) {
        const loadingMsg = window.ItInvI18n ? ItInvI18n.t('modal_rev_loading', 'Memuat detail revisi...') : 'Memuat detail revisi...';
        document.getElementById('modalAjuTitle').innerText = nomorAju;
        document.getElementById('revisiModalMask').style.display = 'flex';
        document.getElementById('modalRevisiContent').innerHTML = loadingMsg;

        fetch(`it_inventory.php?action=get_revisi&aju=${encodeURIComponent(nomorAju)}&cek=${rowId}`)
            .then(res => res.text())
            .then(html => {
                document.getElementById('modalRevisiContent').innerHTML = html;
            })
            .catch(err => {
                document.getElementById('modalRevisiContent').innerHTML = `<p style="color:red;">Gagal memuat detail revisi: ${err}</p>`;
            });
    }

    function closeRevisiModal() {
        document.getElementById('revisiModalMask').style.display = 'none';
    }

    // =========================================================================
    // REKAP DOKUMEN 1A & 1B (POPUP + FILTER INTERAKTIF)
    // =========================================================================
    const rekapDokState = {
        tab: '1a',
        tgl1: '',
        tgl2: '',
        tglType: 'tgl_proses',
        cmpName: '',
        activeBc: '%',
        activeDocAju: '',
        documents: [],
        filteredDocs: [],
        bcSummary: [],
        totals: { jml_dok: 0, jml_item: 0, total_qty: 0, total_nilai: 0, total_idr: 0 }
    };

    function escRekapHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function fmtRekapNum(val, dec = 2) {
        const n = Number(val || 0);
        return n.toLocaleString('en-US', { minimumFractionDigits: dec, maximumFractionDigits: dec });
    }

    function clearDocAjuInputOnly() {
        const inp = document.getElementById('inputDocAju1AB');
        if (inp) inp.value = '';
    }

    function clearDocAjuFilter() {
        clearDocAjuInputOnly();
        const form = document.getElementById('filterForm1AB');
        if (form) {
            showItInvLoader('Menghapus filter dokumen...');
            form.submit();
        }
    }

    function resetRekapFilterAndSubmit() {
        const bcSel = document.getElementById('selectBc1AB');
        const kwInp = document.getElementById('filterSearchKw');
        if (bcSel) bcSel.value = '%';
        if (kwInp) kwInp.value = '';
        clearDocAjuInputOnly();
        closeRekapDokumenModal();
        const form = document.getElementById('filterForm1AB');
        if (form) {
            showItInvLoader('Mereset filter laporan...');
            form.submit();
        }
    }

    function closeRekapDokumenModal() {
        const mask = document.getElementById('rekapDokumenModalMask');
        if (mask) mask.style.display = 'none';
    }

    function applyRekapBcFilter(bcVal) {
        const form = document.getElementById('filterForm1AB');
        const bcSel = document.getElementById('selectBc1AB');
        if (!form || !bcSel) return;
        const targetBc = bcVal || '%';
        const hasOpt = Array.from(bcSel.options).some(o => o.value === targetBc);
        bcSel.value = hasOpt ? targetBc : '%';
        clearDocAjuInputOnly();
        closeRekapDokumenModal();
        showItInvLoader(targetBc === '%' ? 'Menampilkan semua dokumen BC...' : ('Memfilter laporan ke BC ' + targetBc + '...'));
        form.submit();
    }

    function applyRekapDocFilter(doc) {
        if (!doc) return;
        const form = document.getElementById('filterForm1AB');
        const bcSel = document.getElementById('selectBc1AB');
        const kwInp = document.getElementById('filterSearchKw');
        const docAjuInp = document.getElementById('inputDocAju1AB');
        if (!form) return;

        if (bcSel && doc.JENIS_DOC) {
            const hasOpt = Array.from(bcSel.options).some(o => o.value === String(doc.JENIS_DOC));
            bcSel.value = hasOpt ? String(doc.JENIS_DOC) : '%';
        }
        if (doc.NO_AJU && doc.NO_AJU !== '-') {
            if (docAjuInp) docAjuInp.value = doc.NO_AJU;
            if (kwInp) kwInp.value = '';
        } else {
            if (docAjuInp) docAjuInp.value = '';
            if (kwInp) kwInp.value = (doc.NO_DOC && doc.NO_DOC !== '-') ? doc.NO_DOC : (doc.NO_BUKTI || '');
        }
        closeRekapDokumenModal();
        const docTitle = (doc.BC_LABEL || ('BC ' + (doc.JENIS_DOC || ''))) + (doc.NO_DOC && doc.NO_DOC !== '-' ? (' No. ' + doc.NO_DOC) : '');
        showItInvLoader('Memfilter ' + docTitle + '...');
        form.submit();
    }

    function renderRekapBcCards() {
        const container = document.getElementById('rekapBcCardsContainer');
        if (!container) return;

        const tot = rekapDokState.totals || { jml_dok: 0, jml_item: 0, total_qty: 0, total_idr: 0 };
        const isAllActive = (rekapDokState.activeBc === '%' || !rekapDokState.activeBc) && !rekapDokState.activeDocAju;
        let html = `
            <button type="button" class="rekap-bc-card ${isAllActive ? 'active' : ''}" data-bc="%" title="Klik untuk menampilkan semua Jenis BC di tabel utama">
                <div class="rekap-bc-card-head">
                    <span class="rekap-bc-card-title">SEMUA BC</span>
                    <span class="rekap-bc-card-dok">${Number(tot.jml_dok || 0).toLocaleString('en-US')} Dok</span>
                </div>
                <div class="rekap-bc-card-meta">
                    <span>${Number(tot.jml_item || 0).toLocaleString('en-US')} Item</span>
                    <span>Qty: ${fmtRekapNum(tot.total_qty, 2)}</span>
                </div>
                <div class="rekap-bc-card-idr">Rp ${fmtRekapNum(tot.total_idr, 0)}</div>
            </button>
        `;

        (rekapDokState.bcSummary || []).forEach(item => {
            const isAct = (rekapDokState.activeBc === String(item.bc));
            html += `
                <button type="button" class="rekap-bc-card ${isAct ? 'active' : ''}" data-bc="${escRekapHtml(item.bc)}" title="Klik untuk memfilter tabel utama ke ${escRekapHtml(item.label)}">
                    <div class="rekap-bc-card-head">
                        <span class="rekap-bc-card-title">${escRekapHtml(item.label)}</span>
                        <span class="rekap-bc-card-dok">${Number(item.jml_dok || 0).toLocaleString('en-US')} Dok</span>
                    </div>
                    <div class="rekap-bc-card-meta">
                        <span>${Number(item.jml_item || 0).toLocaleString('en-US')} Item</span>
                        <span>Qty: ${fmtRekapNum(item.total_qty, 2)}</span>
                    </div>
                    <div class="rekap-bc-card-idr">Rp ${fmtRekapNum(item.total_idr, 0)}</div>
                </button>
            `;
        });

        container.innerHTML = html;
        container.querySelectorAll('.rekap-bc-card').forEach(btn => {
            btn.addEventListener('click', () => {
                applyRekapBcFilter(btn.getAttribute('data-bc') || '%');
            });
        });
    }

    function renderRekapDokumenTable() {
        const tbody = document.getElementById('rekapDokumenTbody');
        const tfoot = document.getElementById('rekapDokumenTfoot');
        const badge = document.getElementById('rekapDokTableBadge');
        const footerInfo = document.getElementById('rekapDokModalFooterInfo');
        if (!tbody || !tfoot) return;

        const kw = (document.getElementById('rekapDokSearchInput')?.value || '').toLowerCase().trim();
        const localBc = document.getElementById('rekapDokBcLocalFilter')?.value || '%';

        const filtered = (rekapDokState.documents || []).filter(d => {
            if (localBc !== '%' && String(d.JENIS_DOC) !== localBc) return false;
            if (!kw) return true;
            const hay = `${d.JENIS_DOC} ${d.BC_LABEL} ${d.NO_DOC} ${d.TGL_DOC} ${d.NO_BUKTI} ${d.PARTNER} ${d.NO_AJU} ${d.TGL_PROSES}`.toLowerCase();
            return hay.indexOf(kw) !== -1;
        });
        rekapDokState.filteredDocs = filtered;

        let sumItem = 0, sumQty = 0, sumNilai = 0, sumIdr = 0;
        if (filtered.length === 0) {
            tbody.innerHTML = '<tr><td colspan="13" style="text-align:center; padding:24px; color:var(--text-muted);">Tidak ada dokumen yang cocok pada periode/filter ini.</td></tr>';
            tfoot.innerHTML = '';
        } else {
            tbody.innerHTML = filtered.map((d, idx) => {
                const jmlItem = Number(d.JML_ITEM || 0);
                const totQty  = Number(d.TOTAL_QTY || 0);
                const totNil  = Number(d.TOTAL_NILAI || 0);
                const totIdr  = Number(d.TOTAL_IDR || 0);
                sumItem  += jmlItem;
                sumQty   += totQty;
                sumNilai += totNil;
                sumIdr   += totIdr;

                const isAct = rekapDokState.activeDocAju && d.NO_AJU === rekapDokState.activeDocAju;
                const qtyDec = Number.isInteger(totQty) ? 0 : 2;
                const nilDec = Number.isInteger(totNil) ? 0 : 2;
                const idrDec = Number.isInteger(totIdr) ? 0 : 2;

                return `
                    <tr class="rekap-doc-row ${isAct ? 'active' : ''}" data-doc-idx="${idx}" title="Klik untuk memfilter laporan utama ke dokumen ini">
                        <td style="text-align:center; color:var(--text-muted);" data-export-type="int" data-export-raw="${idx + 1}">${idx + 1}</td>
                        <td style="text-align:center;" data-export-type="str" data-export-raw="${escRekapHtml(d.BC_LABEL || d.JENIS_DOC)}">
                            <span class="ant-badge ant-badge-blue" style="font-size:9px; padding:1px 6px;">${escRekapHtml(d.BC_LABEL || d.JENIS_DOC)}</span>
                        </td>
                        <td style="font-weight:600; color:var(--primary);" data-export-type="str" data-export-raw="${escRekapHtml(d.NO_DOC)}">${escRekapHtml(d.NO_DOC)}</td>
                        <td style="text-align:center;" data-export-type="str" data-export-raw="${escRekapHtml(d.TGL_DOC || '-')}">${escRekapHtml(d.TGL_DOC || '-')}</td>
                        <td data-export-type="str" data-export-raw="${escRekapHtml(d.NO_BUKTI)}">${escRekapHtml(d.NO_BUKTI)}</td>
                        <td style="text-align:center;" data-export-type="str" data-export-raw="${escRekapHtml(d.TGL_BUKTI || '-')}">${escRekapHtml(d.TGL_BUKTI || '-')}</td>
                        <td class="col-wrap-text" data-export-type="str" data-export-raw="${escRekapHtml(d.PARTNER)}">${escRekapHtml(d.PARTNER)}</td>
                        <td style="text-align:center;" data-export-type="str" data-export-raw="${escRekapHtml(d.TGL_PROSES || '-')}">${escRekapHtml(d.TGL_PROSES || '-')}</td>
                        <td style="text-align:center; font-family:monospace; font-size:9px;" data-export-type="str" data-export-raw="${escRekapHtml(d.NO_AJU)}">${escRekapHtml(d.NO_AJU)}</td>
                        <td style="text-align:right; font-weight:600;" data-export-type="int" data-export-raw="${jmlItem}">${jmlItem.toLocaleString('en-US')}</td>
                        <td style="text-align:right; font-weight:600;" data-export-type="num" data-export-raw="${totQty}">${fmtRekapNum(totQty, qtyDec)}</td>
                        <td style="text-align:right; font-weight:600; color:#52c41a;" data-export-type="num" data-export-raw="${totNil}">${fmtRekapNum(totNil, nilDec)}</td>
                        <td style="text-align:right; font-weight:600;" data-export-type="num" data-export-raw="${totIdr}">${fmtRekapNum(totIdr, idrDec)}</td>
                    </tr>
                `;
            }).join('');

            tfoot.innerHTML = `
                <tr>
                    <th colspan="9" style="text-align:right;" data-export-type="str" data-export-raw="TOTAL:">TOTAL (${filtered.length.toLocaleString('en-US')} Dokumen):</th>
                    <th style="text-align:right;" data-export-type="int" data-export-raw="${sumItem}">${sumItem.toLocaleString('en-US')}</th>
                    <th style="text-align:right;" data-export-type="num" data-export-raw="${sumQty}">${fmtRekapNum(sumQty, 2)}</th>
                    <th style="text-align:right; color:#52c41a;" data-export-type="num" data-export-raw="${sumNilai}">${fmtRekapNum(sumNilai, 2)}</th>
                    <th style="text-align:right;" data-export-type="num" data-export-raw="${sumIdr}">${fmtRekapNum(sumIdr, 2)}</th>
                </tr>
            `;

            tbody.querySelectorAll('tr.rekap-doc-row').forEach(tr => {
                tr.addEventListener('click', () => {
                    const idx = parseInt(tr.getAttribute('data-doc-idx'), 10);
                    if (!Number.isNaN(idx) && rekapDokState.filteredDocs[idx]) {
                        applyRekapDocFilter(rekapDokState.filteredDocs[idx]);
                    }
                });
            });
        }

        if (badge) {
            badge.innerText = `${filtered.length.toLocaleString('en-US')} Dokumen · ${sumItem.toLocaleString('en-US')} Item`;
        }
        if (footerInfo) {
            const totalAll = (rekapDokState.documents || []).length;
            footerInfo.innerText = `Menampilkan ${filtered.length.toLocaleString('en-US')} dari ${totalAll.toLocaleString('en-US')} dokumen dalam periode (${rekapDokState.tgl1} s/d ${rekapDokState.tgl2})`;
        }
    }

    function openRekapDokumenModal() {
        const form = document.getElementById('filterForm1AB');
        const mask = document.getElementById('rekapDokumenModalMask');
        if (!form || !mask) return;

        const tab      = form.querySelector('input[name="tab"]')?.value || '1a';
        const cmpId    = form.querySelector('input[name="cmp_id"]')?.value || 'ALL';
        const tgl1     = form.querySelector('input[name="tgl1"]')?.value || '';
        const tgl2     = form.querySelector('input[name="tgl2"]')?.value || '';
        const tglType  = form.querySelector('select[name="tgl_type"]')?.value || 'tgl_proses';
        const bcActive = form.querySelector('select[name="bc"]')?.value || '%';
        const klas     = form.querySelector('select[name="klas"]')?.value || '%';
        const subKlas  = form.querySelector('select[name="sub_klas"]')?.value || '%';
        const dept     = form.querySelector('select[name="dept"]')?.value || '%';
        const docAju   = form.querySelector('input[name="doc_aju"]')?.value || '';

        rekapDokState.tab          = tab;
        rekapDokState.tgl1         = tgl1;
        rekapDokState.tgl2         = tgl2;
        rekapDokState.tglType      = tglType;
        rekapDokState.activeBc     = bcActive;
        rekapDokState.activeDocAju = docAju;

        const titleEl   = document.getElementById('rekapDokModalTitle');
        const subEl     = document.getElementById('rekapDokModalSub');
        const partnerTh = document.getElementById('rekapThPartner');
        const resetBtn  = document.getElementById('btnRekapResetFilter');
        const loadEl    = document.getElementById('rekapDokLoading');
        const contentEl = document.getElementById('rekapDokContent');
        const searchInp = document.getElementById('rekapDokSearchInput');

        if (titleEl) titleEl.innerText = tab === '1b' ? 'Rekap Dokumen — 1B Pengeluaran Barang' : 'Rekap Dokumen — 1A Pemasukan Barang';
        if (partnerTh) partnerTh.innerText = tab === '1b' ? 'Penerima Barang' : 'Pengirim Barang';

        const acuanLabel = tglType === 'tgl_daftar' ? 'Tgl Daftar' : 'Tgl Aktual';
        const extraFilters = [];
        if (klas && klas !== '%') extraFilters.push('Klas: ' + (subKlas && subKlas !== '%' ? subKlas : klas));
        if (dept && dept !== '%') extraFilters.push('Dept: ' + dept);
        if (bcActive && bcActive !== '%') extraFilters.push('Filter BC: ' + bcActive);
        if (docAju) extraFilters.push('Filter AJU: ' + docAju);
        if (subEl) {
            const cmpLabel = <?= json_encode($cmp_name) ?>;
            subEl.innerText = `${cmpLabel} · Periode: ${tgl1} s/d ${tgl2} (${acuanLabel})` + (extraFilters.length ? ' · ' + extraFilters.join(' · ') : '');
        }
        if (resetBtn) {
            const hasActiveFilter = (bcActive && bcActive !== '%') || !!docAju;
            resetBtn.style.display = hasActiveFilter ? 'inline-flex' : 'none';
        }
        if (searchInp) searchInp.value = '';
        if (loadEl) {
            loadEl.innerHTML = '<i class="fa-solid fa-spinner fa-spin" style="font-size:20px; color:#722ed1;"></i><div style="margin-top:8px;">Memuat rekap dokumen dalam periode terpilih...</div>';
            loadEl.style.display = 'block';
        }
        if (contentEl) contentEl.style.display = 'none';
        mask.style.display = 'flex';

        const qs = new URLSearchParams({
            action: 'get_rekap_dokumen_1ab',
            tab: tab,
            cmp_id: cmpId,
            tgl1: tgl1,
            tgl2: tgl2,
            tgl_type: tglType,
            klas: klas,
            sub_klas: subKlas,
            dept: dept
        });

        fetch('it_inventory.php?' + qs.toString())
            .then(r => r.json())
            .then(res => {
                if (!res || res.status !== 'success') {
                    throw new Error((res && res.message) ? res.message : 'Gagal memuat rekap dokumen.');
                }
                rekapDokState.cmpName   = res.cmp_name || '';
                rekapDokState.documents = Array.isArray(res.documents) ? res.documents : [];
                rekapDokState.bcSummary = Array.isArray(res.bc_summary) ? res.bc_summary : [];
                rekapDokState.totals    = res.totals || { jml_dok: 0, jml_item: 0, total_qty: 0, total_nilai: 0, total_idr: 0 };

                const bcLocalSel = document.getElementById('rekapDokBcLocalFilter');
                if (bcLocalSel) {
                    bcLocalSel.innerHTML = '<option value="%">- Semua BC -</option>' +
                        rekapDokState.bcSummary.map(b => `<option value="${escRekapHtml(b.bc)}">${escRekapHtml(b.label)} (${b.jml_dok})</option>`).join('');
                    bcLocalSel.value = '%';
                }

                renderRekapBcCards();
                renderRekapDokumenTable();
                if (loadEl) loadEl.style.display = 'none';
                if (contentEl) contentEl.style.display = 'flex';
            })
            .catch(err => {
                if (loadEl) {
                    loadEl.innerHTML = `<div style="color:#ff4d4f; font-weight:600;"><i class="fa-solid fa-triangle-exclamation"></i> ${escRekapHtml(err.message || err)}</div>`;
                    loadEl.style.display = 'block';
                }
            });
    }

    function exportRekapDokumenToExcel() {
        const table = document.getElementById('rekapDokumenTable');
        if (!table) return;
        const code = (rekapDokState.tab || '1a').toUpperCase();
        const word = code === '1B' ? 'Pengeluaran' : 'Pemasukan';
        exportStyledTableToXlsx(table, {
            respectExtToggle: false,
            title: `Rekap Dokumen ${code} - ${word} Barang`,
            subtitle: `${rekapDokState.cmpName} · Periode: ${rekapDokState.tgl1} s/d ${rekapDokState.tgl2} (${rekapDokState.tglType === 'tgl_daftar' ? 'Tgl Daftar' : 'Tgl Aktual'})`,
            sheetName: `Rekap_Dokumen_${code}`,
            fileName: `Rekap_Dokumen_${code}_${rekapDokState.tgl1}_sd_${rekapDokState.tgl2}.xlsx`
        });
    }

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            const rekapMask = document.getElementById('rekapDokumenModalMask');
            if (rekapMask && rekapMask.style.display === 'flex') {
                closeRekapDokumenModal();
            }
        }
    });

    // Sync local PER-6/BC/2023 PDF links (ID vs EN) with active UI language
    function syncRegulationPdfLinks(lang) {
        const isEn = (lang === 'en');
        const pdfUrl = isEn ? 'assets/regulasi/PER_6_BC_2023_EN.pdf' : 'assets/regulasi/PER_6_BC_2023.pdf';
        const pdfFile = isEn ? 'PER_6_BC_2023_EN.pdf' : 'PER_6_BC_2023.pdf';
        const viewBtn = document.getElementById('btnViewRegulation');
        const dlBtn = document.getElementById('btnDownloadRegulation');
        if (viewBtn) viewBtn.setAttribute('href', pdfUrl);
        if (dlBtn) {
            dlBtn.setAttribute('href', pdfUrl);
            dlBtn.setAttribute('download', pdfFile);
        }
    }

    function toggleRegPdfMenu(ev) {
        if (ev) ev.stopPropagation();
        const menu = document.getElementById('regPdfMenu');
        if (menu) menu.classList.toggle('open');
    }

    function closeRegPdfMenu() {
        const menu = document.getElementById('regPdfMenu');
        if (menu) menu.classList.remove('open');
    }

    document.addEventListener('click', (ev) => {
        const wrap = document.getElementById('regPdfSplit');
        if (wrap && !wrap.contains(ev.target)) {
            closeRegPdfMenu();
        }
    });

    window.addEventListener('it_inv_language_changed', (ev) => {
        syncRegulationPdfLinks(ev && ev.detail ? ev.detail.lang : 'id');
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => {
            syncRegulationPdfLinks(window.ItInvI18n ? ItInvI18n.getLang() : 'id');
        });
    } else {
        syncRegulationPdfLinks(window.ItInvI18n ? ItInvI18n.getLang() : 'id');
    }

        // Theme & Native Language synchronization (Tanpa Google Translator)
    window.addEventListener('message', (e) => {
        if (!e.data) return;
        if (e.data.theme) {
            document.documentElement.setAttribute('data-theme', e.data.theme);
            document.body.setAttribute('data-theme', e.data.theme);
        }
        if (e.data.type === 'SET_LANGUAGE' || e.data.type === 'CEISA_LANG_CHANGE') {
            const lang = e.data.lang;
            if (window.ItInvI18n && (lang === 'id' || lang === 'en')) {
                window.ItInvI18n.setLang(lang, false);
            }
        }
    });
</script>
</body>
</html>