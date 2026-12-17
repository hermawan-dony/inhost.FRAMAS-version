<?php
/**
 * CEISA 4.0 - INHOST: Interface Host to Host & Data Host to Host (transfer.php)
 * Mengadopsi Layout, Menu "mn.srm", Quick Toolbar, Warna, Grid Excel, dan Fungsi Lengkap PowerBuilder
 * Sesuai screenshot menu mn.srm dan Data Host to Host CEISA 4.0
 */
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/CeisaJsonBuilder.php';
require_once __DIR__ . '/plant_validator_helper.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$isAdmin = !empty($_SESSION['is_admin']) || (isset($_GET['is_admin']) && $_GET['is_admin'] === '1');
$sessionCmpId = $_SESSION['company_cmp_id'] ?? ($_GET['cmp_id'] ?? '');

// Multi-tenant Subdomain Fallback: Jika session kosong, deteksi otomatis dari subdomain Host
if (empty($sessionCmpId) && isset($koneksi) && $koneksi) {
    $httpHost = strtolower($_SERVER['HTTP_HOST'] ?? '');
    $parts = explode('.', $httpHost);
    if (count($parts) > 2) {
        $subCandidate = preg_replace('/[^a-zA-Z0-9_-]/', '', $parts[0]);
        if (!in_array($subCandidate, ['www', 'mail', 'cpanel', 'webmail', 'inhost'])) {
            $qSub = $koneksi->query("SELECT cmp_id FROM bc_ceisa_company WHERE LOWER(subdomain) = '{$koneksi->real_escape_string($subCandidate)}' AND is_active = 1 LIMIT 1");
            if ($qSub && $rSub = $qSub->fetch_assoc()) {
                $sessionCmpId = $rSub['cmp_id'];
                $_SESSION['company_cmp_id'] = $sessionCmpId;
            }
        }
    }
}
if (!empty($sessionCmpId)) {
    ceisa_switch_company_db($sessionCmpId);
}
$companyTitle = !empty($_SESSION['company_name']) ? $_SESSION['company_name'] : 'PT. SN UNGGUL';

// Ambil daftar profil perusahaan aktif untuk filter
$targetCompanyRoles = 'tpb';
$targetCompanyAllowedDocs = null;
$companies = [];
if (isset($koneksi) && $koneksi) {
    $resComp = $koneksi->query("SELECT cmp_id, cmp_name, npwp, IFNULL(company_roles, 'tpb') AS company_roles, allowed_docs, id_user_ceisa FROM bc_ceisa_company ORDER BY cmp_name ASC");
    if ($resComp) {
        while ($r = $resComp->fetch_assoc()) {
            if ($r['cmp_id'] === $sessionCmpId) {
                $companyTitle = $r['cmp_name'];
                $targetCompanyRoles = $r['company_roles'];
                $targetCompanyAllowedDocs = $r['allowed_docs'];
            }
            $companies[] = $r;
        }
    }
}

// Resolusi Dokumen BC yang diizinkan untuk perusahaan ini (mengacu pada allowed_docs kelola perusahaan & preset role)
$companyAllowedDocs = ceisa_resolve_allowed_docs($targetCompanyRoles, $targetCompanyAllowedDocs);

// Resolusi Dokumen BC yang berhak diakses pengguna (irisan izin pengguna & perusahaan)
$effectiveAllowedDocs = ceisa_get_effective_allowed_docs($companyAllowedDocs);

if (!function_exists('isDocPermitted')) {
    function isDocPermitted($d) {
        global $isAdmin, $sessionCmpId, $companyAllowedDocs, $effectiveAllowedDocs;
        // Jika Super Admin dan TIDAK sedang memfilter perusahaan tertentu, tampilkan semua dokumen
        if (!empty($isAdmin) && empty($sessionCmpId)) {
            return true;
        }
        $targetAllowed = !empty($isAdmin) ? (array)$companyAllowedDocs : (array)$effectiveAllowedDocs;
        if ($d === '27IN') {
            return in_array('27', $targetAllowed) || in_array('27IN', $targetAllowed);
        }
        return in_array((string)$d, $targetAllowed);
    }
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// -------------------------------------------------------------
// AJAX API ENDPOINTS
// -------------------------------------------------------------
$action = $_REQUEST['action'] ?? '';

// DOWNLOAD EXCEL RESMI CEISA 4.0 (21 SHEET PERSIS PORTAL CEISA)
if ($action === 'download_excel' || $action === 'export_excel') {
    $nomorAju = trim($_REQUEST['nomor_aju'] ?? '');
    if (empty($nomorAju)) {
        die('Nomor AJU wajib disertakan.');
    }
    require_once __DIR__ . '/CeisaXlsxExporter.php';
    $exporter = new CeisaXlsxExporter($koneksi);
    $exporter->streamDownload($nomorAju);
    exit;
}

// 1. REKAP JUMLAH DOKUMEN PER PERIODE (POPUP REKAP DOKUMEN)
if ($action === 'rekap_dokumen') {
    header('Content-Type: application/json; charset=utf-8');
    $filter_cmp   = trim($_GET['cmp_id'] ?? '');
    $filter_per   = trim($_GET['periode'] ?? '');
    $filter_tgl1  = trim($_GET['tgl_awal'] ?? '');
    $filter_tgl2  = trim($_GET['tgl_akhir'] ?? '');

    if ((!$isAdmin || empty($filter_cmp)) && !empty($sessionCmpId)) {
        $filter_cmp = $sessionCmpId;
    }

    $whereKiri = [];
    if (!empty($filter_cmp)) {
        $whereKiri[] = "a.cmp_id = '" . $koneksi->real_escape_string($filter_cmp) . "'";
    }
    $whereKiri[] = "(a.user_id != 'CEISA_PORTAL' OR a.user_id IS NULL OR a.user_id = '')";

    // Penegakan Izin Jenis Dokumen Bea Cukai Pengguna
    if (!$isAdmin) {
        if (!empty($effectiveAllowedDocs) && !in_array('*', $effectiveAllowedDocs)) {
            $escapedDocs = array_map(function($d) use ($koneksi) { return "'" . $koneksi->real_escape_string($d) . "'"; }, $effectiveAllowedDocs);
            $whereKiri[] = "a.kode_dokumen IN (" . implode(',', $escapedDocs) . ")";
        } elseif (empty($effectiveAllowedDocs)) {
            $whereKiri[] = "1=0";
        }
    }

    // Filter tanggal / periode
    if (!empty($filter_tgl1) && !empty($filter_tgl2)) {
        $t1 = $koneksi->real_escape_string($filter_tgl1);
        $t2 = $koneksi->real_escape_string($filter_tgl2);
        $whereKiri[] = "((a.tanggal_pernyataan >= '$t1' AND a.tanggal_pernyataan <= '$t2') OR (a.tanggal_daftar >= '$t1' AND a.tanggal_daftar <= '$t2'))";
    } elseif (!empty($filter_per)) {
        $per = $koneksi->real_escape_string($filter_per);
        $whereKiri[] = "(a.tanggal_pernyataan LIKE '$per%' OR a.tanggal_daftar LIKE '$per%')";
    } else {
        // Default 3 hari terakhir agar respon instan & stabil sepanjang bulan
        $filter_tgl1 = date('Y-m-d', strtotime('-3 days'));
        $filter_tgl2 = date('Y-m-d');
        $t1 = $koneksi->real_escape_string($filter_tgl1);
        $t2 = $koneksi->real_escape_string($filter_tgl2);
        $whereKiri[] = "((a.tanggal_pernyataan >= '$t1' AND a.tanggal_pernyataan <= '$t2') OR (a.tanggal_daftar >= '$t1' AND a.tanggal_daftar <= '$t2'))";
    }

    $whereKiriSql = !empty($whereKiri) ? 'WHERE ' . implode(' AND ', $whereKiri) : '';

    $sql = "SELECT 
                a.kode_dokumen AS bc, 
                COUNT(1) AS jml 
            FROM bc_ceisa_header a
            $whereKiriSql
            GROUP BY a.kode_dokumen
            ORDER BY 
                CASE 
                    -- GRUP PEMASUKAN (INBOUND)
                    WHEN a.kode_dokumen = '16' THEN 10
                    WHEN a.kode_dokumen = '20' THEN 20
                    WHEN a.kode_dokumen = '23' THEN 30
                    WHEN a.kode_dokumen = '262' THEN 40
                    WHEN a.kode_dokumen = '27IN' THEN 50
                    WHEN a.kode_dokumen = '28' THEN 60
                    WHEN a.kode_dokumen = '40' THEN 70
                    WHEN a.kode_dokumen = '611' THEN 80
                    WHEN a.kode_dokumen = '613' THEN 90

                    -- GRUP PENGELUARAN (OUTBOUND)
                    WHEN a.kode_dokumen = '25' THEN 110
                    WHEN a.kode_dokumen = '261' THEN 120
                    WHEN a.kode_dokumen = '27' THEN 130
                    WHEN a.kode_dokumen = '30' THEN 140
                    WHEN a.kode_dokumen = '33' THEN 150
                    WHEN a.kode_dokumen = '331' THEN 160
                    WHEN a.kode_dokumen = '41' THEN 170
                    WHEN a.kode_dokumen = '631' THEN 180
                    ELSE 900
                END,
                a.kode_dokumen ASC";

    $res = $koneksi->query($sql);
    $rekap = [];
    $total = 0;
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $jml = (int)$r['jml'];
            $total += $jml;
            $rekap[] = [
                'bc' => (string)$r['bc'],
                'jml' => $jml
            ];
        }
    }
    echo json_encode(['status' => 'OK', 'data' => $rekap, 'total' => $total]);
    exit;
}

// 1. LIST DOKUMEN HEADER (MASTER DATAWINDOW)
if ($action === 'list') {
    header('Content-Type: application/json; charset=utf-8');
    $filter_cmp   = trim($_GET['cmp_id'] ?? '');
    $filter_bc    = trim($_GET['bc'] ?? '');
    $filter_stat  = trim($_GET['status'] ?? '');
    $search       = trim($_GET['q'] ?? '');
    $filter_per   = trim($_GET['periode'] ?? '');
    $filter_tgl1  = trim($_GET['tgl_awal'] ?? '');
    $filter_tgl2  = trim($_GET['tgl_akhir'] ?? '');

    if ((!$isAdmin || empty($filter_cmp)) && !empty($sessionCmpId)) {
        $filter_cmp = $sessionCmpId;
    }
    if (!empty($filter_cmp)) {
        ceisa_switch_company_db($filter_cmp);
    }

    $whereKiri = [];
    $whereOuter = [];

    if (!empty($filter_cmp)) {
        $whereKiri[] = "a.cmp_id = '" . $koneksi->real_escape_string($filter_cmp) . "'";
    }
    if (!empty($filter_bc)) {
        if ($filter_bc === '27IN') {
            $whereKiri[] = "(a.kode_dokumen = '27IN' OR (a.kode_dokumen = '27' AND a.kode_jenis_prosedur = '1'))";
        } else {
            $whereKiri[] = "a.kode_dokumen = '" . $koneksi->real_escape_string($filter_bc) . "'";
        }
    }
    // Pastikan Data Host to Host hanya mengambil data staging murni (bukan stub dari sinkronisasi CEISA)
    $whereKiri[] = "(a.user_id != 'CEISA_PORTAL' OR a.user_id IS NULL OR a.user_id = '')";

    // Penegakan Izin Jenis Dokumen Bea Cukai Pengguna
    if (!$isAdmin) {
        if (!empty($effectiveAllowedDocs) && !in_array('*', $effectiveAllowedDocs)) {
            $escapedDocs = array_map(function($d) use ($koneksi) { return "'" . $koneksi->real_escape_string($d) . "'"; }, $effectiveAllowedDocs);
            $whereKiri[] = "a.kode_dokumen IN (" . implode(',', $escapedDocs) . ")";
        } elseif (empty($effectiveAllowedDocs)) {
            $whereKiri[] = "1=0";
        }
    }

    // Filter tanggal / periode
    if (!empty($filter_tgl1) && !empty($filter_tgl2)) {
        $t1 = $koneksi->real_escape_string($filter_tgl1);
        $t2 = $koneksi->real_escape_string($filter_tgl2);
        $whereKiri[] = "((a.tanggal_pernyataan >= '$t1' AND a.tanggal_pernyataan <= '$t2') OR (a.tanggal_daftar >= '$t1' AND a.tanggal_daftar <= '$t2'))";
    } elseif (!empty($filter_per)) {
        $per = $koneksi->real_escape_string($filter_per);
        $whereKiri[] = "(a.tanggal_pernyataan LIKE '$per%' OR a.tanggal_daftar LIKE '$per%')";
    } else {
        // Default 3 hari terakhir agar performa loading selalu cepat & konsisten
        $filter_tgl1 = date('Y-m-d', strtotime('-3 days'));
        $filter_tgl2 = date('Y-m-d');
        $t1 = $koneksi->real_escape_string($filter_tgl1);
        $t2 = $koneksi->real_escape_string($filter_tgl2);
        $whereKiri[] = "((a.tanggal_pernyataan >= '$t1' AND a.tanggal_pernyataan <= '$t2') OR (a.tanggal_daftar >= '$t1' AND a.tanggal_daftar <= '$t2'))";
    }

    if ($filter_stat === 'posted') {
        $whereOuter[] = "posted.jml > 0";
    } elseif ($filter_stat === 'unposted') {
        $whereOuter[] = "(posted.jml IS NULL OR posted.jml = 0)";
    } elseif ($filter_stat === 'it_inv') {
        $whereOuter[] = "cekit.jml > 0";
    } elseif ($filter_stat === 'not_it_inv') {
        $whereOuter[] = "(cekit.jml IS NULL OR cekit.jml = 0) AND (kiri.nomor_daftar IS NOT NULL AND kiri.nomor_daftar != '' AND kiri.nomor_daftar != '-')";
    }

    if (!empty($search)) {
        $s = $koneksi->real_escape_string($search);
        $whereOuter[] = "(kiri.nomor_aju LIKE '%$s%' OR kiri.bs LIKE '%$s%' OR kiri.id_bs LIKE '%$s%' OR kiri.nomor_daftar LIKE '%$s%' OR doc_inv.nomor_dokumen LIKE '%$s%')";
    }

    $whereKiriSql = !empty($whereKiri) ? 'WHERE ' . implode(' AND ', $whereKiri) : '';
    $whereOuterSql = !empty($whereOuter) ? 'WHERE ' . implode(' AND ', $whereOuter) : '';

    $cmpEsc = !empty($filter_cmp) ? $koneksi->real_escape_string($filter_cmp) : '';
    $cmpWhereSub = !empty($cmpEsc) ? "WHERE cmp_id = '$cmpEsc'" : "";
    $cmpAndSub = !empty($cmpEsc) ? "AND cmp_id = '$cmpEsc'" : "";

    $sql = "SELECT
        kiri.*,
        IFNULL(jml_barang.jml, 0) AS jml_barang,
        IFNULL(posted.jml, 0) AS posted,
        IFNULL(posted.waktu, '') AS posted_waktu,
        IFNULL(posted.sppb, '') AS sppb,
        IFNULL(cekit.jml, 0) AS cekit,
        IFNULL(doc_inv.nomor_dokumen, '-') AS invoice,
        IFNULL(bcd.idHeader, '') AS idHeader,
        IFNULL(bcd.pdf, '') AS bcd_pdf,
        IFNULL(bcd.namaProses, '') AS namaProses,
        IFNULL(bcd.namaRespon, '') AS bcd_namaRespon,
        IFNULL(bcd.nomorRespon, '') AS bcd_nomorRespon,
        IFNULL(bcd.tanggalRespon, '') AS bcd_tanggalRespon,
        IFNULL(bcd.kodeJalur, '') AS bcd_kodeJalur,
        IFNULL(bcd.namaKantorPendek, '') AS bcd_namaKantorPendek,
        IFNULL(bcd.namaPerusahaan, '') AS bcd_namaPerusahaan,
        IFNULL(bcd.idPerusahaan, '') AS bcd_idPerusahaan
    FROM (
        SELECT
            a.kode_dokumen AS bc,
            a.nomor_aju,
            a.nomor_daftar,
            a.tanggal_daftar,
            IFNULL(c.nama_entitas, IFNULL(c_fb.nama_entitas, '-')) AS bs,
            IFNULL(c.nomor_identitas, IFNULL(c_fb.nomor_identitas, '')) AS id_bs,
            CASE 
                WHEN a.kode_dokumen IN ('40', '41', '261', '262', '613') THEN 'IDR'
                WHEN a.kode_valuta IS NOT NULL AND TRIM(a.kode_valuta) != '' THEN TRIM(a.kode_valuta)
                WHEN a.kode_dokumen = '25' THEN 'IDR'
                ELSE 'USD'
            END AS kode_valuta,
            IFNULL(a.bruto, 0) AS bruto,
            IFNULL(a.user_id, 'USER') AS user_id,
            a.upd_time, 
            a.tanggal_pernyataan,
            a.cmp_id,
            IFNULL(a.kode_kantor, '') AS kode_kantor,
            IFNULL(cmp.cmp_name, '') AS cmp_name,
            IFNULL(cmp.npwp, '') AS cmp_npwp,
            IFNULL(cmp.IS_INV, 1) AS is_inv
        FROM bc_ceisa_header a
        LEFT JOIN bc_ceisa_company cmp ON (a.cmp_id = cmp.cmp_id OR a.cmp_id = cmp.npwp OR (cmp.subdomain IS NOT NULL AND cmp.subdomain != '' AND a.cmp_id = cmp.subdomain))
        LEFT JOIN bc_ceisa_bs_entitas b ON a.kode_dokumen = b.kode_dokumen AND (b.cmp_id = a.cmp_id OR b.cmp_id = '' OR b.cmp_id IS NULL)
        LEFT JOIN (
            SELECT cmp_id, nomor_aju, kode_entitas, MIN(nama_entitas) AS nama_entitas, MIN(nomor_identitas) AS nomor_identitas
            FROM bc_ceisa_entitas
            $cmpWhereSub
            GROUP BY cmp_id, nomor_aju, kode_entitas
        ) c ON a.cmp_id = c.cmp_id AND a.nomor_aju = c.nomor_aju AND b.kode_entitas = c.kode_entitas
        LEFT JOIN (
            SELECT cmp_id, nomor_aju, MIN(nama_entitas) AS nama_entitas, MIN(nomor_identitas) AS nomor_identitas
            FROM bc_ceisa_entitas
            WHERE kode_entitas IN ('5', '6', '8', '9', '7', '3') $cmpAndSub
            GROUP BY cmp_id, nomor_aju
        ) c_fb ON a.cmp_id = c_fb.cmp_id AND a.nomor_aju = c_fb.nomor_aju
        $whereKiriSql
    ) AS kiri
    LEFT JOIN (
        SELECT cmp_id, nomor_aju, COUNT(1) AS jml
        FROM bc_ceisa_barang
        $cmpWhereSub
        GROUP BY cmp_id, nomor_aju
    ) jml_barang ON kiri.cmp_id = jml_barang.cmp_id AND kiri.nomor_aju = jml_barang.nomor_aju
    LEFT JOIN (
        SELECT cmp_id, nomor_aju, COUNT(1) AS jml, MAX(waktu) AS waktu, MAX(sppb) AS sppb
        FROM bc_ceisa_aju_posted
        $cmpWhereSub
        GROUP BY cmp_id, nomor_aju
    ) posted ON kiri.cmp_id = posted.cmp_id AND kiri.nomor_aju = posted.nomor_aju
    LEFT JOIN (
        SELECT cmp_id, nomor_aju, MIN(nomor_dokumen) AS nomor_dokumen
        FROM bc_ceisa_dokumen
        WHERE kode_dokumen = '380' $cmpAndSub
        GROUP BY cmp_id, nomor_aju
    ) doc_inv ON kiri.cmp_id = doc_inv.cmp_id AND kiri.nomor_aju = doc_inv.nomor_aju
    LEFT JOIN (
        SELECT cmp_id, nomor_aju, COUNT(1) AS jml
        FROM bc_1ab2
        $cmpWhereSub
        GROUP BY cmp_id, nomor_aju
    ) cekit ON kiri.cmp_id = cekit.cmp_id AND kiri.nomor_aju = cekit.nomor_aju
    LEFT JOIN bc_ceisa_data bcd ON kiri.nomor_aju = bcd.nomorAju
    $whereOuterSql
    ORDER BY kiri.tanggal_pernyataan DESC, kiri.nomor_aju DESC";

    $res = $koneksi->query($sql);
    $data = [];
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $data[] = $row;
        }
    }

    // Resolusi & deteksi salah lokasi plant untuk setiap dokumen (Multi-Tenant PT FRAMAS INDONESIA)
    if (!empty($data) && function_exists('resolveDocumentPlant')) {
        $ajus = array_unique(array_filter(array_column($data, 'nomor_aju')));
        $entitasByAju = [];
        if (!empty($ajus)) {
            $chunked = array_chunk($ajus, 300);
            foreach ($chunked as $chunk) {
                $escAjus = array_map(function($a) use ($koneksi) { return "'" . $koneksi->real_escape_string($a) . "'"; }, $chunk);
                $qEnt = $koneksi->query("SELECT nomor_aju, kode_entitas, nama_entitas, alamat_entitas, nomor_ijin_entitas 
                                          FROM bc_ceisa_entitas 
                                          WHERE nomor_aju IN (" . implode(',', $escAjus) . ")");
                if ($qEnt) {
                    while ($e = $qEnt->fetch_assoc()) {
                        $entitasByAju[$e['nomor_aju']][] = $e;
                    }
                }
            }
        }

        foreach ($data as &$row) {
            $eRows = $entitasByAju[$row['nomor_aju']] ?? [];
            $resPlant = resolveDocumentPlant($row['nomor_aju'], $row['bc'], $row['cmp_id'], $eRows);
            $row['target_cmp']      = $resPlant['plant'];
            $row['target_ab']       = $resPlant['ab'];
            $row['is_mismatch']     = $resPlant['is_mismatch'] ? 1 : 0;
            $row['mismatch_reason'] = $resPlant['reason'];
        }
        unset($row);

        if ($filter_stat === 'salah_lokasi') {
            $data = array_values(array_filter($data, function($r) {
                return !empty($r['is_mismatch']);
            }));
        }
    }
    // Ambil flag IS_INV dan alert_it_inv_unposted perusahaan yang sedang aktif / difilter
    $activeCompanyIsInv = 1;
    $activeCompanyAlertItInv = 0;
    $targetCmpCheck = !empty($filter_cmp) ? $filter_cmp : $sessionCmpId;
    if (!empty($targetCmpCheck)) {
        $resCmp = $koneksi->query("SELECT IFNULL(IS_INV, 1) AS is_inv, IFNULL(alert_it_inv_unposted, 0) AS alert_it_inv FROM bc_ceisa_company WHERE cmp_id = '" . $koneksi->real_escape_string($targetCmpCheck) . "' LIMIT 1");
        if ($resCmp && $rc = $resCmp->fetch_assoc()) {
            $activeCompanyIsInv = (int)$rc['is_inv'];
            $activeCompanyAlertItInv = (int)$rc['alert_it_inv'];
        }
    }
    echo json_encode(['status' => 'OK', 'count' => count($data), 'data' => $data, 'is_inv' => $activeCompanyIsInv, 'alert_it_inv' => $activeCompanyAlertItInv]);
    exit;
}

// 2. DETAIL TABS (BARANG, DOKUMEN, STATUS, RESPON)
if ($action === 'detail_tab') {
    header('Content-Type: application/json; charset=utf-8');
    $nomor_aju = trim($_GET['nomor_aju'] ?? '');
    $tab       = trim($_GET['tab'] ?? 'barang');
    $cmp_id    = trim($_GET['cmp_id'] ?? $sessionCmpId);

    if (empty($nomor_aju)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor AJU tidak boleh kosong.']);
        exit;
    }

    $escaped = "'" . $koneksi->real_escape_string($nomor_aju) . "'";
    $escCmp  = $koneksi->real_escape_string($cmp_id);
    $cmpFilterA = !empty($escCmp) ? "AND a.cmp_id = '$escCmp'" : "";
    $cmpFilter  = !empty($escCmp) ? "AND cmp_id = '$escCmp'" : "";

    if ($tab === 'barang') {
        $sql = "SELECT 
            a.seri_barang, 
            a.kode_barang, 
            a.uraian, 
            IFNULL(a.jumlah_satuan, 0) AS jumlah_satuan, 
            IFNULL(a.kode_satuan, '') AS kode_satuan, 
            COALESCE(
                (SELECT m.KLAS FROM bc_material m WHERE m.KODE_BARANG = a.kode_barang AND (m.cmp_id = a.cmp_id OR m.cmp_id = '' OR m.cmp_id IS NULL) AND m.KLAS IN (SELECT tipe FROM bc_tipe) LIMIT 1),
                (SELECT t.tipe FROM bc_tipe t WHERE t.tipe = a.tipe LIMIT 1),
                'Raw Materials'
            ) AS klas,
            0.00 AS stok,
            IFNULL(a.harga_penyerahan, 0) AS harga_penyerahan, 
            IFNULL(a.cif, 0) AS cif, 
            IFNULL(a.netto, 0) AS netto,
            1 AS cek
        FROM bc_ceisa_barang a
        WHERE a.nomor_aju = $escaped $cmpFilterA
        ORDER BY a.seri_barang ASC";

        $res = $koneksi->query($sql);
        $rows = [];
        $totJml = 0; $totPenyerahan = 0; $totCif = 0; $totNetto = 0;
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $totJml += floatval($r['jumlah_satuan']);
                $totPenyerahan += floatval($r['harga_penyerahan']);
                $totCif += floatval($r['cif']);
                $totNetto += floatval($r['netto']);
                $rows[] = $r;
            }
        }
        echo json_encode([
            'status' => 'OK',
            'tab' => 'barang',
            'count' => count($rows),
            'totals' => [
                'jumlah' => $totJml,
                'harga_penyerahan' => $totPenyerahan,
                'cif' => $totCif,
                'netto' => $totNetto
            ],
            'data' => $rows
        ]);
        exit;
    }

    if ($tab === 'dokumen') {
        $refMap = [
            '380' => 'Invoice',
            '217' => 'Packing List',
            '705' => 'Bill of Lading (B/L)',
            '740' => 'Air Waybill (AWB)',
            '230' => 'Surat Jalan',
            '381' => 'Commercial Invoice',
            '860' => 'SPPB (Surat Persetujuan Pengeluaran Barang)',
            '861' => 'Dokumen BC Lainnya',
            '911' => 'SKEP Fasilitas',
            '999' => 'Dokumen Lainnya'
        ];

        $sql = "SELECT seri, kode_dokumen, nomor_dokumen, tanggal_dokumen 
                FROM bc_ceisa_dokumen 
                WHERE nomor_aju = $escaped $cmpFilter
                ORDER BY seri ASC";
        $res = $koneksi->query($sql);
        $rows = [];
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $kd = trim($r['kode_dokumen']);
                $r['nama_dokumen'] = $refMap[$kd] ?? ($kd ? "Dokumen $kd" : '-');
                $rows[] = $r;
            }
        }
        echo json_encode(['status' => 'OK', 'tab' => 'dokumen', 'count' => count($rows), 'data' => $rows]);
        exit;
    }

    if ($tab === 'status') {
        $sql = "SELECT kode_dokumen, nomor_aju, nomor_daftar, tanggal_daftar, kode_proses, waktu_status, keterangan 
                FROM bc_ceisa_status 
                WHERE nomor_aju = $escaped 
                ORDER BY waktu_status DESC";
        $res = $koneksi->query($sql);
        $rows = [];
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $rows[] = $r;
            }
        }
        echo json_encode(['status' => 'OK', 'tab' => 'status', 'count' => count($rows), 'data' => $rows]);
        exit;
    }

    if ($tab === 'respon') {
        $sql = "SELECT nomor_aju, nomor_daftar, tanggal_daftar, kode_respon, nomor_respon, tanggal_respon, keterangan AS pesan 
                FROM bc_ceisa_respons 
                WHERE nomor_aju = $escaped 
                ORDER BY id DESC";
        $res = $koneksi->query($sql);
        $rows = [];
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $rows[] = $r;
            }
        }
        echo json_encode(['status' => 'OK', 'tab' => 'respon', 'count' => count($rows), 'data' => $rows]);
        exit;
    }

    echo json_encode(['status' => 'ERROR', 'message' => 'Tab tidak dikenal.']);
    exit;
}

// 3. LAPORAN IT INVENTORY (1A, 1B, 1C, 1D, LOG PERUBAHAN)
if ($action === 'report_itinv') {
    header('Content-Type: application/json; charset=utf-8');
    $type = trim($_GET['type'] ?? '1A');
    $cmp_id = trim($_GET['cmp_id'] ?? $sessionCmpId);

    $escCmp = $koneksi->real_escape_string($cmp_id);
    $cmpFilter = !empty($escCmp) ? "AND h.cmp_id = '$escCmp'" : "";

    if ($type === '1A') {
        // Laporan Pemasukan (BC 2.0, BC 2.3, BC 4.0, BC 1.6, BC 2.7 Masuk)
        $sql = "SELECT 
            h.kode_dokumen AS jenis_dok,
            IFNULL(h.nomor_daftar, '-') AS no_dok,
            IFNULL(h.tanggal_daftar, h.tanggal_pernyataan) AS tgl_dok,
            h.nomor_aju,
            IFNULL(doc_sj.nomor_dokumen, doc_inv.nomor_dokumen) AS no_bukti,
            IFNULL(doc_sj.tanggal_dokumen, h.tanggal_pernyataan) AS tgl_bukti,
            IFNULL(c.nama_entitas, '-') AS pemasok,
            b.kode_barang,
            b.uraian,
            IFNULL(b.jumlah_satuan, 0) AS jumlah,
            IFNULL(b.kode_satuan, 'PCE') AS satuan,
            IFNULL(b.cif, 0) AS nilai_cif,
            IFNULL(h.kode_valuta, IF(h.kode_dokumen IN ('40', '41', '25', '261', '262', '613'), 'IDR', 'USD')) AS valuta
        FROM bc_ceisa_header h
        JOIN bc_ceisa_barang b ON h.nomor_aju = b.nomor_aju
        LEFT JOIN (
            SELECT nomor_aju, MIN(nama_entitas) AS nama_entitas
            FROM bc_ceisa_entitas WHERE kode_entitas IN ('5', '9', '7', '1') GROUP BY nomor_aju
        ) c ON h.nomor_aju = c.nomor_aju
        LEFT JOIN (
            SELECT nomor_aju, MIN(nomor_dokumen) AS nomor_dokumen, MIN(tanggal_dokumen) AS tanggal_dokumen
            FROM bc_ceisa_dokumen WHERE kode_dokumen = '230' GROUP BY nomor_aju
        ) doc_sj ON h.nomor_aju = doc_sj.nomor_aju
        LEFT JOIN (
            SELECT nomor_aju, MIN(nomor_dokumen) AS nomor_dokumen, MIN(tanggal_dokumen) AS tanggal_dokumen
            FROM bc_ceisa_dokumen WHERE kode_dokumen = '380' GROUP BY nomor_aju
        ) doc_inv ON h.nomor_aju = doc_inv.nomor_aju
        WHERE h.kode_dokumen IN ('20', '23', '40', '16', '27', '331') $cmpFilter
        ORDER BY h.tanggal_pernyataan DESC, h.nomor_aju DESC LIMIT 100";

        $res = $koneksi->query($sql);
        $rows = [];
        if ($res) {
            while ($r = $res->fetch_assoc()) $rows[] = $r;
        }
        echo json_encode(['status' => 'OK', 'type' => '1A', 'title' => '1A - Laporan Pemasukan Barang per Dokumen Pabean', 'count' => count($rows), 'data' => $rows]);
        exit;
    }

    if ($type === '1B') {
        // Laporan Pengeluaran (BC 3.0, BC 2.5, BC 4.1, BC 2.7 Keluar)
        $sql = "SELECT 
            h.kode_dokumen AS jenis_dok,
            IFNULL(h.nomor_daftar, '-') AS no_dok,
            IFNULL(h.tanggal_daftar, h.tanggal_pernyataan) AS tgl_dok,
            h.nomor_aju,
            IFNULL(doc_inv.nomor_dokumen, '-') AS no_bukti,
            IFNULL(doc_inv.tanggal_dokumen, h.tanggal_pernyataan) AS tgl_bukti,
            IFNULL(c.nama_entitas, '-') AS penerima,
            b.kode_barang,
            b.uraian,
            IFNULL(b.jumlah_satuan, 0) AS jumlah,
            IFNULL(b.kode_satuan, 'PCE') AS satuan,
            IFNULL(b.harga_penyerahan, b.cif) AS nilai,
            IFNULL(h.kode_valuta, IF(h.kode_dokumen IN ('40', '41', '25', '261', '262', '613'), 'IDR', 'USD')) AS valuta
        FROM bc_ceisa_header h
        JOIN bc_ceisa_barang b ON h.nomor_aju = b.nomor_aju
        LEFT JOIN (
            SELECT nomor_aju, MIN(nama_entitas) AS nama_entitas
            FROM bc_ceisa_entitas WHERE kode_entitas IN ('6', '8', '2', '3') GROUP BY nomor_aju
        ) c ON h.nomor_aju = c.nomor_aju
        LEFT JOIN (
            SELECT nomor_aju, MIN(nomor_dokumen) AS nomor_dokumen, MIN(tanggal_dokumen) AS tanggal_dokumen
            FROM bc_ceisa_dokumen WHERE kode_dokumen = '380' GROUP BY nomor_aju
        ) doc_inv ON h.nomor_aju = doc_inv.nomor_aju
        WHERE h.kode_dokumen IN ('30', '25', '41', '261', '27') $cmpFilter
        ORDER BY h.tanggal_pernyataan DESC, h.nomor_aju DESC LIMIT 100";

        $res = $koneksi->query($sql);
        $rows = [];
        if ($res) {
            while ($r = $res->fetch_assoc()) $rows[] = $r;
        }
        echo json_encode(['status' => 'OK', 'type' => '1B', 'title' => '1B - Laporan Pengeluaran Barang per Dokumen Pabean', 'count' => count($rows), 'data' => $rows]);
        exit;
    }

    if ($type === '1C') {
        // Laporan WIP
        $sql = "SELECT 
            b.kode_barang,
            b.uraian,
            IFNULL(b.kode_satuan, 'PCE') AS satuan,
            IFNULL(SUM(b.jumlah_satuan), 0) AS jumlah_wip,
            'Proses Produksi' AS keterangan
        FROM bc_ceisa_barang b
        JOIN bc_ceisa_header h ON b.nomor_aju = h.nomor_aju
        WHERE 1=1 $cmpFilter
        GROUP BY b.kode_barang, b.uraian, b.kode_satuan LIMIT 100";

        $res = $koneksi->query($sql);
        $rows = [];
        if ($res) {
            while ($r = $res->fetch_assoc()) $rows[] = $r;
        }
        echo json_encode(['status' => 'OK', 'type' => '1C', 'title' => '1C - Laporan Posisi Barang dalam Proses (WIP)', 'count' => count($rows), 'data' => $rows]);
        exit;
    }

    if ($type === '1D') {
        // Laporan Mutasi Barang
        $sql = "SELECT 
            b.kode_barang,
            b.uraian,
            IFNULL(b.kode_satuan, 'PCE') AS satuan,
            0.00 AS saldo_awal,
            IFNULL(SUM(CASE WHEN h.kode_dokumen IN ('20', '23', '40', '16', '331') THEN b.jumlah_satuan ELSE 0 END), 0) AS pemasukan,
            IFNULL(SUM(CASE WHEN h.kode_dokumen IN ('30', '25', '41', '261') THEN b.jumlah_satuan ELSE 0 END), 0) AS pengeluaran,
            0.00 AS penyesuaian,
            IFNULL(SUM(CASE WHEN h.kode_dokumen IN ('20', '23', '40', '16', '331') THEN b.jumlah_satuan ELSE -b.jumlah_satuan END), 0) AS saldo_buku,
            IFNULL(SUM(CASE WHEN h.kode_dokumen IN ('20', '23', '40', '16', '331') THEN b.jumlah_satuan ELSE -b.jumlah_satuan END), 0) AS stock_opname,
            0.00 AS selisih,
            'Sesuai' AS keterangan
        FROM bc_ceisa_barang b
        JOIN bc_ceisa_header h ON b.nomor_aju = h.nomor_aju
        WHERE 1=1 $cmpFilter
        GROUP BY b.kode_barang, b.uraian, b.kode_satuan LIMIT 100";

        $res = $koneksi->query($sql);
        $rows = [];
        if ($res) {
            while ($r = $res->fetch_assoc()) $rows[] = $r;
        }
        echo json_encode(['status' => 'OK', 'type' => '1D', 'title' => '1D - Laporan Pertanggungjawaban Mutasi Barang', 'count' => count($rows), 'data' => $rows]);
        exit;
    }

    if ($type === 'log') {
        // Log Perubahan Data / Posting
        $sql = "SELECT 
            p.nomor_aju,
            p.bc,
            p.waktu,
            IFNULL(h.tanggal_pernyataan, '') AS tgl_aju,
            IFNULL(h.nomor_daftar, '') AS nomor_daftar,
            IFNULL(h.tanggal_daftar, '') AS tanggal_daftar,
            IFNULL(p.sppb, '-') AS sppb,
            'Posted IT Inventory' AS aksi,
            IFNULL(h.user_id, 'USER') AS user_id
        FROM bc_ceisa_aju_posted p
        LEFT JOIN bc_ceisa_header h ON p.nomor_aju = h.nomor_aju
        ORDER BY p.waktu DESC LIMIT 100";

        $res = $koneksi->query($sql);
        $rows = [];
        if ($res) {
            while ($r = $res->fetch_assoc()) $rows[] = $r;
        }
        echo json_encode(['status' => 'OK', 'type' => 'log', 'title' => 'Log Perubahan & Riwayat Posting IT Inventory', 'count' => count($rows), 'data' => $rows]);
        exit;
    }

    echo json_encode(['status' => 'ERROR', 'message' => 'Laporan tidak ditemukan.']);
    exit;
}

// 4. POSTING / UNPOSTING IT INVENTORY & SET H2H
if ($action === 'post_it') {
    header('Content-Type: application/json; charset=utf-8');
    $nomor_aju = trim($_POST['nomor_aju'] ?? '');
    if (empty($nomor_aju)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Pilih dokumen terlebih dahulu.']);
        exit;
    }
    $escAju = $koneksi->real_escape_string($nomor_aju);

    // Cek apakah sudah ada di bc_1ab2
    $chk = $koneksi->query("SELECT COUNT(1) FROM bc_1ab2 WHERE nomor_aju = '$escAju'")->fetch_row()[0] ?? 0;
    if ($chk > 0) {
        echo json_encode(['status' => 'ERROR', 'message' => "Dokumen AJU $nomor_aju sudah masuk ke IT Inventory!"]);
        exit;
    }

    // Ambil data header
    $hRes = $koneksi->query("SELECT * FROM bc_ceisa_header WHERE nomor_aju = '$escAju' LIMIT 1");
    if (!$hRes || $hRes->num_rows === 0) {
        echo json_encode(['status' => 'ERROR', 'message' => "Dokumen AJU $nomor_aju tidak ditemukan di database."]);
        exit;
    }
    $h = $hRes->fetch_assoc();
    $kodeBc = trim($h['kode_dokumen'] ?? '');
    $noDaftar = trim($h['nomor_daftar'] ?? '');
    $tglDaftar = trim($h['tanggal_daftar'] ?? '');

    // Validasi Mutlak: Nomor Daftar dan Tanggal Daftar TIDAK BOLEH KOSONG!
    if (empty($noDaftar) || $noDaftar === '-' || empty($tglDaftar) || $tglDaftar === '-' || strpos($tglDaftar, '0000-00-00') === 0) {
        echo json_encode([
            'status' => 'ERROR',
            'message' => "Posting IT Inventory Gagal! Dokumen AJU $nomor_aju belum memiliki Nomor Daftar atau Tanggal Daftar. Nomor Daftar dan Tanggal Daftar WAJIB terisi sebelum dapat diposting ke IT Inventory. Silakan gunakan menu 'Set Manual Respon' untuk melengkapi data terlebih dahulu."
        ]);
        exit;
    }

    // Tentukan arah AB
    // A: Inbound (20, 23, 40, 16, 262, 28, 611, 27IN)
    // B: Outbound (25, 261, 27, 30, 41, 33, 331, 613)
    // direction resolved by resolve_bc_direction_for_posting()
    $dirInfo = resolve_bc_direction_for_posting($koneksi, $nomor_aju, $kodeBc, $h['cmp_id'] ?? '');
    $ab = $dirInfo['ab'];
    $normBc = $koneksi->real_escape_string($dirInfo['norm_bc']);
    $abLabel = ($ab === 'A') ? 'Laporan 1A - Pemasukan' : 'Laporan 1B - Pengeluaran';
    $partnerName = resolve_bc_partner_name_for_posting($koneksi, $nomor_aju, $kodeBc, $ab);
    $escPartner = $koneksi->real_escape_string($partnerName);
    $namaBsExpr = ($partnerName !== '') ? "'$escPartner'" : "IFNULL(h.nama_pernyataan, 'PERUSAHAAN')";

    // Insert ke bc_1ab2 (Multi-tenancy dengan cmp_id)
    $sqlInsert = "INSERT INTO bc_1ab2 (
        cmp_id, BC, NOMOR_DAFTAR, TANGGAL_DAFTAR, NO_BUKTI, TGL_BUKTI, NAMA_BS, KODE_BARANG, POS_TARIF, URAIAN, KLAS, UNIT, QTY, KURS, NILAI, AB, ID_HEADER, SJ, INVOICE, FAKTUR, NOMOR_AJU, SERI_BARANG, HARGA_PENYERAHAN, CIF, NETTO, SESUAI, QTY_AKTUAL, TGL_PROSES, NDPBM, GROSS, NOMOR_PO
    )
    SELECT 
        IFNULL(h.cmp_id, '') AS cmp_id,
        '$normBc' AS BC,
        h.nomor_daftar AS NOMOR_DAFTAR,
        h.tanggal_daftar AS TANGGAL_DAFTAR,
        IFNULL(d.nomor_dokumen, '-') AS NO_BUKTI,
        IFNULL(d.tanggal_dokumen, h.tanggal_pernyataan) AS TGL_BUKTI,
        $namaBsExpr AS NAMA_BS,
        b.kode_barang,
        b.hs AS POS_TARIF,
        b.uraian,
        COALESCE(
            NULLIF(NULLIF(TRIM((SELECT m.KLAS FROM bc_material m WHERE m.KODE_BARANG = b.kode_barang AND (m.cmp_id = h.cmp_id OR m.cmp_id = '' OR m.cmp_id IS NULL) AND m.KLAS IN (SELECT tipe FROM bc_tipe WHERE tipe NOT IN ('', '-', '-- SEMUA KLAS --')) ORDER BY (m.cmp_id = h.cmp_id) DESC, (m.cmp_id != '') DESC LIMIT 1)), ''), '-'),
            NULLIF(NULLIF(TRIM((SELECT t.tipe FROM bc_tipe t WHERE t.tipe = b.tipe AND t.tipe NOT IN ('', '-', '-- SEMUA KLAS --') LIMIT 1)), ''), '-'),
            IF('$ab' = 'A', 'Raw Materials', 'Finished Goods')
        ) AS KLAS,
        b.kode_satuan AS UNIT,
        b.jumlah_satuan AS QTY,
        IFNULL(h.kode_valuta, 'IDR') AS KURS,
        IF(IFNULL(h.kode_valuta, 'IDR') != 'IDR', COALESCE(NULLIF(b.cif, 0), NULLIF(b.fob, 0), NULLIF(b.harga_ekspor, 0), NULLIF(b.nilai_barang, 0), b.harga_penyerahan, 0), COALESCE(NULLIF(b.harga_penyerahan, 0), NULLIF(b.cif_rupiah, 0), NULLIF(b.cif, 0), 0)) AS NILAI,
        '$ab' AS AB,
        h.nomor_aju AS ID_HEADER,
        '' AS SJ,
        IFNULL(d.nomor_dokumen, '') AS INVOICE,
        '' AS FAKTUR,
        h.nomor_aju AS NOMOR_AJU,
        b.seri_barang,
        IF(IFNULL(b.harga_penyerahan, 0) > 0, b.harga_penyerahan, IF(IFNULL(b.cif_rupiah, 0) > 0, b.cif_rupiah, COALESCE(NULLIF(b.cif, 0), NULLIF(b.fob, 0), NULLIF(b.harga_ekspor, 0), NULLIF(b.nilai_barang, 0), 0) * IFNULL(h.ndpbm, 1))) AS HARGA_PENYERAHAN,
        IFNULL(b.cif, 0) AS CIF,
        IFNULL(b.netto, 0) AS NETTO,
        'Y' AS SESUAI,
        b.jumlah_satuan AS QTY_AKTUAL,
        h.tanggal_daftar AS TGL_PROSES,
        IFNULL(h.ndpbm, 1) AS NDPBM,
        COALESCE(NULLIF(b.bruto, 0), NULLIF(h.bruto, 0), b.netto, 0) AS GROSS,
        COALESCE(dpo.po_no, '') AS NOMOR_PO
    FROM bc_ceisa_header h
    JOIN bc_ceisa_barang b ON h.nomor_aju = b.nomor_aju
    LEFT JOIN (
        SELECT nomor_aju, MIN(nomor_dokumen) AS nomor_dokumen, MIN(tanggal_dokumen) AS tanggal_dokumen
        FROM bc_ceisa_dokumen WHERE kode_dokumen IN ('380','217','230','999') GROUP BY nomor_aju
    ) d ON h.nomor_aju = d.nomor_aju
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
    ) dpo ON h.nomor_aju = dpo.nomor_aju
    LEFT JOIN (
        SELECT nomor_aju, MIN(nama_entitas) AS nama_entitas
        FROM bc_ceisa_entitas GROUP BY nomor_aju
    ) e ON h.nomor_aju = e.nomor_aju
    WHERE h.nomor_aju = '$escAju'";

    try {
        $ok = $koneksi->query($sqlInsert);
        if ($ok) {
            $koneksi->query("INSERT INTO bc_ceisa_aju_posted (cmp_id, nomor_aju, waktu, bc, nomor_daftar, tanggal_daftar) 
                             VALUES ('{$h['cmp_id']}', '$escAju', NOW(), '$kodeBc', '$noDaftar', '$tglDaftar')
                             ON DUPLICATE KEY UPDATE nomor_daftar = VALUES(nomor_daftar), tanggal_daftar = VALUES(tanggal_daftar)");
            echo json_encode([
                'status' => 'OK', 
                'message' => "Dokumen AJU $nomor_aju berhasil diposting ke IT Inventory ($abLabel).",
                'is_it_inv' => 1
            ]);
        } else {
            echo json_encode(['status' => 'ERROR', 'message' => 'Gagal posting: ' . $koneksi->error]);
        }
    } catch (Throwable $e) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal posting ke IT Inventory: ' . $e->getMessage()]);
    }
    exit;
}

// 4b. GET DATA MANUAL RESPON (Cek Header, Posted, bc_ceisa_data & History bc_ceisa_sppb)
if ($action === 'get_manual_respon') {
    header('Content-Type: application/json; charset=utf-8');
    $nomor_aju = trim($_GET['nomor_aju'] ?? '');
    if (empty($nomor_aju)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Pilih dokumen terlebih dahulu.']);
        exit;
    }
    $escAju = $koneksi->real_escape_string($nomor_aju);

    $hRes = $koneksi->query("SELECT nomor_aju, kode_dokumen, nomor_daftar, tanggal_daftar, cmp_id FROM bc_ceisa_header WHERE nomor_aju = '$escAju' LIMIT 1");
    if (!$hRes || $hRes->num_rows === 0) {
        echo json_encode(['status' => 'ERROR', 'message' => "Dokumen AJU $nomor_aju tidak ditemukan."]);
        exit;
    }
    $h = $hRes->fetch_assoc();

    // Data saat ini dari header & posted
    $curNoDaftar = trim($h['nomor_daftar'] ?? '');
    if ($curNoDaftar === '-') $curNoDaftar = '';
    $curTglDaftar = trim($h['tanggal_daftar'] ?? '');
    if ($curTglDaftar === '-' || strpos($curTglDaftar, '0000-00-00') === 0) $curTglDaftar = '';
    if (!empty($curTglDaftar) && strlen($curTglDaftar) >= 10) {
        $curTglDaftar = substr($curTglDaftar, 0, 10);
    }

    $curSppb = '';
    $qPost = $koneksi->query("SELECT sppb, nomor_daftar, tanggal_daftar FROM bc_ceisa_aju_posted WHERE nomor_aju = '$escAju' LIMIT 1");
    if ($qPost && $rPost = $qPost->fetch_assoc()) {
        $curSppb = trim($rPost['sppb'] ?? '');
        if (empty($curNoDaftar) && !empty($rPost['nomor_daftar']) && $rPost['nomor_daftar'] !== '-') {
            $curNoDaftar = trim($rPost['nomor_daftar']);
        }
        if (empty($curTglDaftar) && !empty($rPost['tanggal_daftar']) && $rPost['tanggal_daftar'] !== '-' && strpos($rPost['tanggal_daftar'], '0000-00-00') !== 0) {
            $curTglDaftar = substr(trim($rPost['tanggal_daftar']), 0, 10);
        }
    }

    // Kandidat dari bc_ceisa_sppb (History SPPB Sync CEISA)
    $candNoDaftar = '';
    $candTglDaftar = '';
    $candSppb = '';
    $candSource = '';

    $qSppb = $koneksi->query("SELECT nomorDaftar, tanggalDaftar, nomorRespon, namaRespon, tanggalRespon FROM bc_ceisa_sppb WHERE nomorAju = '$escAju' ORDER BY upd_time DESC LIMIT 1");
    if ($qSppb && $rSppb = $qSppb->fetch_assoc()) {
        if (!empty($rSppb['nomorDaftar']) && $rSppb['nomorDaftar'] !== '-') {
            $candNoDaftar = trim($rSppb['nomorDaftar']);
        }
        if (!empty($rSppb['tanggalDaftar']) && strpos((string)$rSppb['tanggalDaftar'], '0000-00-00') !== 0) {
            $candTglDaftar = substr(trim((string)$rSppb['tanggalDaftar']), 0, 10);
        }
        if (!empty($rSppb['nomorRespon'])) {
            $candSppb = trim($rSppb['nomorRespon']);
        }
        $candSource = 'bc_ceisa_sppb (History SPPB)';
    }

    // Kandidat dari bc_ceisa_data (Staging Respon CEISA)
    $qData = $koneksi->query("SELECT nomorDaftar, tanggalDaftar, nomorRespon, namaRespon, tanggalRespon FROM bc_ceisa_data WHERE nomorAju = '$escAju' ORDER BY idHeader DESC LIMIT 1");
    if ($qData && $rData = $qData->fetch_assoc()) {
        if (empty($candNoDaftar) && !empty($rData['nomorDaftar']) && $rData['nomorDaftar'] !== '-') {
            $candNoDaftar = trim($rData['nomorDaftar']);
        }
        if (empty($candTglDaftar) && !empty($rData['tanggalDaftar']) && strpos((string)$rData['tanggalDaftar'], '0000-00-00') !== 0) {
            $candTglDaftar = substr(trim((string)$rData['tanggalDaftar']), 0, 10);
        }
        if (empty($candSppb) && !empty($rData['nomorRespon']) && stripos($rData['namaRespon'] ?? '', 'SPPB') !== false) {
            $candSppb = trim($rData['nomorRespon']);
        }
        if (empty($candSource)) {
            $candSource = 'bc_ceisa_data (Staging)';
        } else {
            $candSource .= ' & bc_ceisa_data';
        }
    }

    // Cek juga dari bc_ceisa_respons jika ada respon nomor SPPB
    if (empty($candSppb)) {
        $qResp = $koneksi->query("SELECT nomor_respon, keterangan FROM bc_ceisa_respons WHERE nomor_aju = '$escAju' AND (keterangan LIKE '%SPPB%' OR kode_respon IN ('860','SPPB')) ORDER BY tanggal_respon DESC LIMIT 1");
        if ($qResp && $rResp = $qResp->fetch_assoc()) {
            if (!empty($rResp['nomor_respon'])) {
                $candSppb = trim($rResp['nomor_respon']);
                $candSource = !empty($candSource) ? ($candSource . ' & bc_ceisa_respons') : 'bc_ceisa_respons';
            }
        }
    }

    echo json_encode([
        'status' => 'OK',
        'data' => [
            'nomor_aju'     => $h['nomor_aju'],
            'kode_dokumen'  => $h['kode_dokumen'],
            'nomor_daftar'  => $curNoDaftar,
            'tanggal_daftar'=> $curTglDaftar,
            'sppb'          => $curSppb,
            'candidate'     => [
                'has_candidate'  => (!empty($candNoDaftar) || !empty($candTglDaftar) || !empty($candSppb)),
                'nomor_daftar'   => $candNoDaftar,
                'tanggal_daftar' => $candTglDaftar,
                'sppb'           => $candSppb,
                'source'         => $candSource
            ]
        ]
    ]);
    exit;
}

// 4c. SIMPAN MANUAL RESPON
if ($action === 'save_manual_respon') {
    header('Content-Type: application/json; charset=utf-8');
    $nomor_aju     = trim($_POST['nomor_aju'] ?? '');
    $nomor_daftar  = trim($_POST['nomor_daftar'] ?? '');
    $tanggal_daftar= trim($_POST['tanggal_daftar'] ?? '');
    $sppb          = trim($_POST['sppb'] ?? '');

    // Normalisasi format tanggal agar selalu tersimpan sebagai YYYY-MM-DD
    if (preg_match('/^(\d{2})[\/\-](\d{2})[\/\-](\d{4})$/', $tanggal_daftar, $m)) {
        $tanggal_daftar = $m[3] . '-' . $m[2] . '-' . $m[1];
    } elseif (preg_match('/^(\d{4})[\/\-](\d{2})[\/\-](\d{2})$/', $tanggal_daftar, $m)) {
        $tanggal_daftar = $m[1] . '-' . $m[2] . '-' . $m[3];
    }

    if (empty($nomor_aju)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor AJU tidak boleh kosong.']);
        exit;
    }
    if (empty($nomor_daftar) || $nomor_daftar === '-') {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor Daftar wajib diisi (tidak boleh kosong atau "-").']);
        exit;
    }
    if (empty($tanggal_daftar) || $tanggal_daftar === '-' || strpos($tanggal_daftar, '0000-00-00') === 0) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Tanggal Daftar wajib diisi dengan tanggal yang valid.']);
        exit;
    }

    $escAju  = $koneksi->real_escape_string($nomor_aju);
    $escNo   = $koneksi->real_escape_string($nomor_daftar);
    $escTgl  = $koneksi->real_escape_string($tanggal_daftar);
    $escSppb = $koneksi->real_escape_string($sppb);

    $hRes = $koneksi->query("SELECT nomor_aju, kode_dokumen, cmp_id FROM bc_ceisa_header WHERE nomor_aju = '$escAju' LIMIT 1");
    if (!$hRes || $hRes->num_rows === 0) {
        echo json_encode(['status' => 'ERROR', 'message' => "Dokumen AJU $nomor_aju tidak ditemukan."]);
        exit;
    }
    $h = $hRes->fetch_assoc();
    $cmpId = $h['cmp_id'] ?? '';
    $kodeBc = $h['kode_dokumen'] ?? '';

    // 1. Update bc_ceisa_header
    $koneksi->query("UPDATE bc_ceisa_header SET nomor_daftar = '$escNo', tanggal_daftar = '$escTgl' WHERE nomor_aju = '$escAju'");

    // 2. Upsert ke bc_ceisa_aju_posted
    $chkPost = $koneksi->query("SELECT nomor_aju FROM bc_ceisa_aju_posted WHERE nomor_aju = '$escAju' LIMIT 1");
    if ($chkPost && $chkPost->num_rows > 0) {
        $koneksi->query("UPDATE bc_ceisa_aju_posted SET nomor_daftar = '$escNo', tanggal_daftar = '$escTgl', sppb = '$escSppb' WHERE nomor_aju = '$escAju'");
    } else {
        $koneksi->query("INSERT INTO bc_ceisa_aju_posted (cmp_id, nomor_aju, waktu, nomor_daftar, tanggal_daftar, sppb, bc) VALUES ('$cmpId', '$escAju', NOW(), '$escNo', '$escTgl', '$escSppb', '$kodeBc')");
    }

    // 3. Upsert ke bc_ceisa_sppb jika SPPB diisi
    if (!empty($escSppb)) {
        $chkSppb = $koneksi->query("SELECT nomorAju FROM bc_ceisa_sppb WHERE nomorAju = '$escAju' LIMIT 1");
        if ($chkSppb && $chkSppb->num_rows > 0) {
            $koneksi->query("UPDATE bc_ceisa_sppb SET nomorDaftar = '$escNo', tanggalDaftar = '$escTgl', nomorRespon = '$escSppb', upd_time = NOW() WHERE nomorAju = '$escAju'");
        } else {
            $koneksi->query("INSERT INTO bc_ceisa_sppb (cmp_id, nomorAju, nomorDaftar, tanggalDaftar, kodeDokumen, namaDokumen, namaRespon, nomorRespon, created_at, upd_time) VALUES ('$cmpId', '$escAju', '$escNo', '$escTgl', '$kodeBc', 'BC $kodeBc', 'SPPB Manual', '$escSppb', NOW(), NOW())");
        }
    }

    // 4. Update ke bc_1ab2 jika dokumen sudah pernah diposting ke IT Inventory
    $koneksi->query("UPDATE bc_1ab2 SET NOMOR_DAFTAR = '$escNo', TANGGAL_DAFTAR = '$escTgl' WHERE nomor_aju = '$escAju'");

    echo json_encode([
        'status'  => 'OK',
        'message' => "Set Manual Respon berhasil disimpan! Nomor Daftar: $nomor_daftar, Tanggal: $tanggal_daftar" . (!empty($sppb) ? ", SPPB: $sppb" : "") . ".",
        'nomor_daftar'  => $nomor_daftar,
        'tanggal_daftar'=> $tanggal_daftar,
        'sppb'          => $sppb
    ]);
    exit;
}

if ($action === 'unpost_it') {
    header('Content-Type: application/json; charset=utf-8');
    $nomor_aju = trim($_POST['nomor_aju'] ?? '');
    if (empty($nomor_aju)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Pilih dokumen terlebih dahulu.']);
        exit;
    }
    $escAju = $koneksi->real_escape_string($nomor_aju);

    try {
        $cnt = 0;
        $qCnt = $koneksi->query("SELECT COUNT(1) FROM bc_1ab2 WHERE nomor_aju = '$escAju'");
        if ($qCnt && $rCnt = $qCnt->fetch_row()) {
            $cnt = (int)$rCnt[0];
        }
        if ($cnt === 0) {
            echo json_encode(['status' => 'ERROR', 'message' => "AJU $nomor_aju belum masuk ke IT Inventory."]);
            exit;
        }

        // 1. Simpan log request unposting
        $hRes = $koneksi->query("SELECT cmp_id, kode_dokumen, nama_pernyataan FROM bc_ceisa_header WHERE nomor_aju = '$escAju' LIMIT 1");
        $bc = ''; $bs = ''; $docCmpId = '';
        if ($hRes && $hr = $hRes->fetch_assoc()) {
            $bc = substr(trim($hr['kode_dokumen'] ?? ''), 0, 5);
            $docCmpId = $hr['cmp_id'] ?? '';
        }
        // Ambil nama badan usaha dari bc_1ab2 atau entitas partner
        $bRes = $koneksi->query("SELECT NAMA_BS FROM bc_1ab2 WHERE nomor_aju = '$escAju' LIMIT 1");
        if ($bRes && ($br = $bRes->fetch_assoc()) && !empty($br['NAMA_BS'])) {
            $bs = substr(trim($br['NAMA_BS']), 0, 200);
        } else {
            $eRes = $koneksi->query("SELECT nama_entitas FROM bc_ceisa_entitas WHERE nomor_aju = '$escAju' AND kode_entitas IN ('3', '7') LIMIT 1");
            if ($eRes && ($er = $eRes->fetch_assoc()) && !empty($er['nama_entitas'])) {
                $bs = substr(trim($er['nama_entitas']), 0, 200);
            } else {
                $bs = substr(trim($hr['nama_pernyataan'] ?? ''), 0, 200);
            }
        }
        if (empty($docCmpId)) {
            $docCmpId = !empty($_SESSION['company_cmp_id']) ? $_SESSION['company_cmp_id'] : ($_SESSION['cmp_id'] ?? '');
        }
        $user_req = substr(trim($_SESSION['user_name'] ?? 'USER'), 0, 30);
        $tglToday = date('Y-m-d'); // 10 karakter: YYYY-MM-DD sesuai tipe varchar(10)

        $koneksi->query("INSERT INTO bc_ceisa_req_unpost (cmp_id, NOMOR_AJU, BC, NAMA_BS, TGL_REQ, USER_REQ, ALASAN, STATUS, USER_APPV, TGL_APPV)
                         VALUES ('$docCmpId', '$escAju', '$bc', '" . $koneksi->real_escape_string($bs) . "', '$tglToday', '$user_req', 'Unposting melalui Daftar Dokumen Web', 'Y', '$user_req', '$tglToday')");
        $unpostId = (int)$koneksi->insert_id;

        // 2. Arsipkan ke bc_1ab2_revisi
        $koneksi->query("INSERT INTO bc_1ab2_revisi (cmp_id, CEK, BC, NOMOR_DAFTAR, TANGGAL_DAFTAR, NO_BUKTI, TGL_BUKTI, NAMA_BS, KODE_BARANG, POS_TARIF, URAIAN, KLAS, UNIT, QTY, KURS, NILAI, AB, ID_HEADER, SJ, INVOICE, FAKTUR, NOMOR_AJU, SERI_BARANG, HARGA_PENYERAHAN, CIF, NETTO, SESUAI, QTY_AKTUAL, TGL_PROSES)
                         SELECT '$docCmpId', $unpostId, BC, NOMOR_DAFTAR, TANGGAL_DAFTAR, NO_BUKTI, TGL_BUKTI, NAMA_BS, KODE_BARANG, POS_TARIF, URAIAN, KLAS, UNIT, QTY, KURS, NILAI, AB, ID_HEADER, SJ, INVOICE, FAKTUR, NOMOR_AJU, SERI_BARANG, HARGA_PENYERAHAN, CIF, NETTO, SESUAI, QTY_AKTUAL, TGL_PROSES
                         FROM bc_1ab2 WHERE nomor_aju = '$escAju'");

        // 3. Hapus dari bc_1ab2
        $ok = $koneksi->query("DELETE FROM bc_1ab2 WHERE nomor_aju = '$escAju'");
        if ($ok) {
            echo json_encode([
                'status' => 'OK', 
                'message' => "Dokumen AJU $nomor_aju berhasil di-unposting. Kunci edit telah dibuka.",
                'is_it_inv' => 0
            ]);
        } else {
            echo json_encode(['status' => 'ERROR', 'message' => 'Gagal unposting: ' . $koneksi->error]);
        }
    } catch (\Throwable $e) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal unposting: ' . $e->getMessage()]);
    }
    exit;
}

// =========================================================================
// 4c. POSTING ALL DOKUMEN (PEMASUKAN / PENGELUARAN DENGAN AUTO BALANCING)
// =========================================================================

// Helper Hitung Stok Realtime untuk Posting IT Inventory (PB f_stok2.srf)
// Helper Resolve Arah Pabean (Inbound='A' vs Outbound='B') & Normalisasi Kode BC (62->262, 26->261, 27IN/27)
if (!function_exists('resolve_bc_direction_for_posting')) {
    function resolve_bc_direction_for_posting($koneksi, $nomor_aju, $kodeBc, $docCmp = '') {
        $kc = strtoupper(trim((string)$kodeBc));
        if ($kc === '62' || $kc === '262') return ['ab' => 'A', 'norm_bc' => '262'];
        if ($kc === '26' || $kc === '261') return ['ab' => 'B', 'norm_bc' => '261'];
        if ($kc === '27IN') return ['ab' => 'A', 'norm_bc' => '27'];
        if (in_array($kc, ['20', '23', '40', '16', '28', '611', '613'], true)) {
            return ['ab' => 'A', 'norm_bc' => $kc];
        }
        if ($kc === '27') {
            $escAju = $koneksi->real_escape_string((string)$nomor_aju);
            $hasSender = false;
            $senderFramas = false;
            $hasReceiver = false;
            $receiverFramas = false;
            $qEnt = $koneksi->query("SELECT kode_entitas, nama_entitas FROM bc_ceisa_entitas WHERE nomor_aju = '$escAju' AND kode_entitas IN ('3','7','8')");
            if ($qEnt) {
                while ($re = $qEnt->fetch_assoc()) {
                    $ke = trim((string)($re['kode_entitas'] ?? ''));
                    $ne = strtoupper(trim((string)($re['nama_entitas'] ?? '')));
                    if ($ke === '3' || $ke === '7') {
                        $hasSender = true;
                        if (strpos($ne, 'FRAMAS') !== false) $senderFramas = true;
                    } elseif ($ke === '8') {
                        $hasReceiver = true;
                        if (strpos($ne, 'FRAMAS') !== false) $receiverFramas = true;
                    }
                }
            }
            if ($hasReceiver && $receiverFramas && $hasSender && !$senderFramas) {
                return ['ab' => 'A', 'norm_bc' => '27'];
            }
            if ($senderFramas && $receiverFramas && trim((string)$docCmp) !== '') {
                $senderPlant = '';
                if (strpos($nomor_aju, '0509270FRM01') === 0) $senderPlant = 'FRM-1';
                elseif (strpos($nomor_aju, '0509270FRM02') === 0) $senderPlant = 'FRM-2';
                elseif (strpos($nomor_aju, '0509270FRM03') === 0) $senderPlant = 'FRM-3';
                if ($senderPlant !== '' && strcasecmp($senderPlant, trim((string)$docCmp)) !== 0) {
                    return ['ab' => 'A', 'norm_bc' => '27'];
                }
            }
            return ['ab' => 'B', 'norm_bc' => '27'];
        }
        return ['ab' => 'B', 'norm_bc' => $kc];
    }
}

if (!function_exists('resolve_bc_partner_name_for_posting')) {
    function resolve_bc_partner_name_for_posting($koneksi, $nomor_aju, $kodeBc, $ab) {
        $escAju = $koneksi->real_escape_string((string)$nomor_aju);
        $kc = strtoupper(trim((string)$kodeBc));
        $isIn = (strtoupper(trim((string)$ab)) === 'A');
        $byCode = [];
        $q = $koneksi->query("SELECT kode_entitas, nama_entitas FROM bc_ceisa_entitas WHERE nomor_aju = '$escAju' ORDER BY CAST(kode_entitas AS UNSIGNED), seri");
        if ($q) {
            while ($r = $q->fetch_assoc()) {
                $ke = trim((string)($r['kode_entitas'] ?? ''));
                $ne = trim((string)($r['nama_entitas'] ?? ''));
                if ($ke !== '' && $ne !== '' && !isset($byCode[$ke])) {
                    $byCode[$ke] = $ne;
                }
            }
        }
        if ($kc === '27' || $kc === '27IN') {
            $prio = $isIn ? ['9', '5', '3', '7', '2'] : ['8', '6'];
        } elseif ($isIn) {
            $prio = ['5', '9', '6', '10'];
        } else {
            $prio = ['8', '6'];
        }
        foreach ($prio as $k) {
            if (!empty($byCode[$k])) return $byCode[$k];
        }
        return '';
    }
}

if (!function_exists('build_transfer_inbound_sql_condition')) {
    function build_transfer_inbound_sql_condition() {
        $inboundList = "'20','23','40','16','262','62','28','611','613','27IN'";
        return "(
            h.kode_dokumen IN ($inboundList)
            OR (
                h.kode_dokumen = '27'
                AND (
                    (
                        EXISTS (SELECT 1 FROM bc_ceisa_entitas er WHERE er.nomor_aju = h.nomor_aju AND er.kode_entitas = '8' AND UPPER(er.nama_entitas) LIKE '%FRAMAS%')
                        AND NOT EXISTS (SELECT 1 FROM bc_ceisa_entitas es WHERE es.nomor_aju = h.nomor_aju AND es.kode_entitas IN ('3','7') AND UPPER(es.nama_entitas) LIKE '%FRAMAS%')
                    )
                    OR (
                        EXISTS (SELECT 1 FROM bc_ceisa_entitas es2 WHERE es2.nomor_aju = h.nomor_aju AND es2.kode_entitas IN ('3','7') AND UPPER(es2.nama_entitas) LIKE '%FRAMAS%')
                        AND EXISTS (SELECT 1 FROM bc_ceisa_entitas er2 WHERE er2.nomor_aju = h.nomor_aju AND er2.kode_entitas = '8' AND UPPER(er2.nama_entitas) LIKE '%FRAMAS%')
                        AND (
                            (h.nomor_aju LIKE '0509270FRM01%' AND h.cmp_id != 'FRM-1')
                            OR (h.nomor_aju LIKE '0509270FRM02%' AND h.cmp_id != 'FRM-2')
                            OR (h.nomor_aju LIKE '0509270FRM03%' AND h.cmp_id != 'FRM-3')
                        )
                    )
                )
            )
        )";
    }
}

if (!function_exists('lookup_material_klas_and_sat')) {
    function lookup_material_klas_and_sat($koneksi, $kode_barang, $docCmp, &$cache) {
        $kd = trim((string)$kode_barang);
        $cmpKey = trim((string)$docCmp);
        $cKey = $cmpKey . '|' . strtoupper($kd);
        if (isset($cache[$cKey])) return $cache[$cKey];
        $escKd = $koneksi->real_escape_string($kd);
        $escCmp = $koneksi->real_escape_string($cmpKey);
        $cmpCond = ($escCmp !== '') ? "AND (cmp_id = '$escCmp' OR cmp_id = '' OR cmp_id IS NULL) ORDER BY (cmp_id = '$escCmp') DESC, (cmp_id != '') DESC" : "";
        $qK = $koneksi->query("SELECT KLAS, KODE_SATUAN FROM bc_material WHERE KODE_BARANG = '$escKd' $cmpCond LIMIT 1");
        $klas = 'Finished Goods';
        $sat = '';
        if ($qK && ($rK = $qK->fetch_assoc())) {
            if (!empty($rK['KLAS'])) $klas = trim($rK['KLAS']);
            if (!empty($rK['KODE_SATUAN'])) $sat = trim($rK['KODE_SATUAN']);
        }
        $cache[$cKey] = ['klas' => $klas, 'sat' => $sat];
        return $cache[$cKey];
    }
}

if (!function_exists('get_stok_material_for_posting')) {
    function get_stok_material_for_posting($koneksi, $kode_barang, $tgl = null, $cmp_id = '') {
        if (!$tgl) $tgl = date('Y-m-d');
        $yy = substr($tgl, 0, 4);
        $escKode = $koneksi->real_escape_string($kode_barang);
        $escTgl  = $koneksi->real_escape_string($tgl);
        $escCmp  = $koneksi->real_escape_string($cmp_id);
        $cmp1ab2 = !empty($escCmp) ? " AND (cmp_id = '$escCmp' OR cmp_id = '') " : "";
        $cmpIssue = !empty($escCmp) ? " AND (ni.cmp_id = '$escCmp' OR ni.cmp_id = '') " : "";
        $cmpSo0   = !empty($escCmp) ? " AND (cmp_id = '$escCmp' OR cmp_id = '') " : "";
        $targetSat = '';
        $qSat = $koneksi->query("SELECT KODE_SATUAN FROM bc_material WHERE KODE_BARANG = '$escKode' " . (!empty($escCmp) ? "AND (cmp_id = '$escCmp' OR cmp_id = '' OR cmp_id IS NULL) ORDER BY (cmp_id = '$escCmp') DESC, (cmp_id != '') DESC" : "") . " LIMIT 1");
        if ($qSat && ($rSat = $qSat->fetch_assoc())) {
            $targetSat = strtoupper(trim((string)($rSat['KODE_SATUAN'] ?? '')));
        }
        $escSat = $koneksi->real_escape_string($targetSat);
        $unit1ab2  = ($targetSat !== '') ? " AND UPPER(TRIM(COALESCE(UNIT, ''))) = '$escSat' " : "";
        $unitSo0   = ($targetSat !== '') ? " AND UPPER(TRIM(COALESCE(unit, ''))) = '$escSat' " : "";
        $unitIssue = ($targetSat !== '') ? " AND (TRIM(COALESCE(na.sat, '')) = '' OR UPPER(TRIM(na.sat)) = '$escSat') " : "";

        $sql = "SELECT COALESCE(SUM(stok), 0) AS current_stok FROM (
            SELECT SUM(CASE WHEN ab = 'A' THEN QTY_AKTUAL ELSE QTY_AKTUAL * -1 END) AS stok
            FROM bc_1ab2
            WHERE SUBSTR(DATE_FORMAT(tgl_proses, '%Y-%m'), 1, 4) = '$yy' 
              AND kode_barang = '$escKode'
              AND tgl_proses <= '$escTgl'
              $unit1ab2
              $cmp1ab2
            UNION ALL
            SELECT stok_awal AS stok
            FROM bc_so0
            WHERE tahun = '$yy' AND kode_barang = '$escKode' $cmpSo0 $unitSo0
            UNION ALL
            SELECT SUM(CASE WHEN ni.ab = 'A' THEN na.qty ELSE na.qty * -1 END) AS stok
            FROM bc_issue_hdr ni
            JOIN bc_issue_dtl na ON ni.id = na.id_hdr
            WHERE (ni.iscancel IS NULL OR ni.iscancel <> 'Y')
              AND SUBSTR(ni.tgl, 1, 4) = '$yy'
              AND na.kode_barang = '$escKode'
              AND ni.tgl <= '$escTgl'
              $cmpIssue
              $unitIssue
        ) xx";

        $res = @$koneksi->query($sql);
        if ($res && $row = $res->fetch_assoc()) {
            return floatval($row['current_stok']);
        }
        return 0;
    }
}

// Helper Post Single AJU ke bc_1ab2
if (!function_exists('post_single_aju_to_1ab2')) {
    function post_single_aju_to_1ab2($koneksi, $nomor_aju, $ab_direction = null) {
        $escAju = $koneksi->real_escape_string($nomor_aju);
        $hRes = $koneksi->query("SELECT cmp_id, kode_dokumen, nomor_daftar, tanggal_daftar, ndpbm, nama_pernyataan, tanggal_pernyataan, kode_valuta, bruto FROM bc_ceisa_header WHERE nomor_aju = '$escAju' LIMIT 1");
        if (!$hRes || $hRes->num_rows === 0) return ['status' => false, 'error' => "Dokumen AJU $nomor_aju tidak ditemukan di database."];
        $h = $hRes->fetch_assoc();
        $kodeBc = trim($h['kode_dokumen'] ?? '');
        $noDaftar = trim($h['nomor_daftar'] ?? '');
        $tglDaftar = trim($h['tanggal_daftar'] ?? '');

        if (empty($noDaftar) || $noDaftar === '-' || empty($tglDaftar) || $tglDaftar === '-' || strpos($tglDaftar, '0000-00-00') === 0) {
            return ['status' => false, 'error' => "Dokumen AJU $nomor_aju belum memiliki Nomor/Tanggal Daftar valid."];
        }

        // direction resolved by resolve_bc_direction_for_posting()
        $dirInfo = resolve_bc_direction_for_posting($koneksi, $nomor_aju, $kodeBc, $h['cmp_id'] ?? '');
        $ab = $ab_direction ? $ab_direction : $dirInfo['ab'];
        $normBc = $koneksi->real_escape_string($dirInfo['norm_bc']);
        $escDocCmp = $koneksi->real_escape_string($h['cmp_id'] ?? '');
        $partnerName = resolve_bc_partner_name_for_posting($koneksi, $nomor_aju, $kodeBc, $ab);
        $escPartner = $koneksi->real_escape_string($partnerName);
        $namaBsExpr = ($partnerName !== '') ? "'$escPartner'" : "IFNULL(h.nama_pernyataan, 'PERUSAHAAN')";

        $sqlInsert = "INSERT IGNORE INTO bc_1ab2 (
            cmp_id, BC, NOMOR_DAFTAR, TANGGAL_DAFTAR, NO_BUKTI, TGL_BUKTI, NAMA_BS, KODE_BARANG, POS_TARIF, URAIAN, KLAS, UNIT, QTY, KURS, NILAI, AB, ID_HEADER, SJ, INVOICE, FAKTUR, NOMOR_AJU, SERI_BARANG, HARGA_PENYERAHAN, CIF, NETTO, SESUAI, QTY_AKTUAL, TGL_PROSES, NDPBM, GROSS, NOMOR_PO
        )
        SELECT 
            IFNULL(h.cmp_id, '') AS cmp_id,
            '$normBc' AS BC,
            h.nomor_daftar AS NOMOR_DAFTAR,
            h.tanggal_daftar AS TANGGAL_DAFTAR,
            IFNULL(d.nomor_dokumen, '-') AS NO_BUKTI,
            IFNULL(d.tanggal_dokumen, h.tanggal_pernyataan) AS TGL_BUKTI,
            $namaBsExpr AS NAMA_BS,
            b.kode_barang,
            b.hs AS POS_TARIF,
            b.uraian,
            COALESCE(
                NULLIF(NULLIF(TRIM((SELECT m.KLAS FROM bc_material m WHERE m.KODE_BARANG = b.kode_barang AND (m.cmp_id = h.cmp_id OR m.cmp_id = '' OR m.cmp_id IS NULL) AND m.KLAS IN (SELECT tipe FROM bc_tipe WHERE tipe NOT IN ('', '-', '-- SEMUA KLAS --')) ORDER BY (m.cmp_id = h.cmp_id) DESC, (m.cmp_id != '') DESC LIMIT 1)), ''), '-'),
                NULLIF(NULLIF(TRIM((SELECT t.tipe FROM bc_tipe t WHERE t.tipe = b.tipe AND t.tipe NOT IN ('', '-', '-- SEMUA KLAS --') LIMIT 1)), ''), '-'),
                IF('$ab' = 'A', 'Raw Materials', 'Finished Goods')
            ) AS KLAS,
            b.kode_satuan AS UNIT,
            b.jumlah_satuan AS QTY,
            IFNULL(h.kode_valuta, 'IDR') AS KURS,
            IF(IFNULL(h.kode_valuta, 'IDR') != 'IDR', COALESCE(NULLIF(b.cif, 0), NULLIF(b.fob, 0), NULLIF(b.harga_ekspor, 0), NULLIF(b.nilai_barang, 0), b.harga_penyerahan, 0), COALESCE(NULLIF(b.harga_penyerahan, 0), NULLIF(b.cif_rupiah, 0), NULLIF(b.cif, 0), 0)) AS NILAI,
            '$ab' AS AB,
            h.nomor_aju AS ID_HEADER,
            '' AS SJ,
            IFNULL(d.nomor_dokumen, '') AS INVOICE,
            '' AS FAKTUR,
            h.nomor_aju AS NOMOR_AJU,
            b.seri_barang,
            IF(IFNULL(b.harga_penyerahan, 0) > 0, b.harga_penyerahan, IF(IFNULL(b.cif_rupiah, 0) > 0, b.cif_rupiah, COALESCE(NULLIF(b.cif, 0), NULLIF(b.fob, 0), NULLIF(b.harga_ekspor, 0), NULLIF(b.nilai_barang, 0), 0) * IFNULL(h.ndpbm, 1))) AS HARGA_PENYERAHAN,
            IFNULL(b.cif, 0) AS CIF,
            IFNULL(b.netto, 0) AS NETTO,
            'Y' AS SESUAI,
            b.jumlah_satuan AS QTY_AKTUAL,
            h.tanggal_daftar AS TGL_PROSES,
            IFNULL(h.ndpbm, 1) AS NDPBM,
            COALESCE(NULLIF(b.bruto, 0), NULLIF(h.bruto, 0), b.netto, 0) AS GROSS,
            COALESCE(dpo.po_no, '') AS NOMOR_PO
        FROM bc_ceisa_header h
        JOIN bc_ceisa_barang b ON h.nomor_aju = b.nomor_aju
        LEFT JOIN (
            SELECT nomor_aju, MIN(nomor_dokumen) AS nomor_dokumen, MIN(tanggal_dokumen) AS tanggal_dokumen
            FROM bc_ceisa_dokumen WHERE kode_dokumen IN ('380','217','230','999') GROUP BY nomor_aju
        ) d ON h.nomor_aju = d.nomor_aju
        LEFT JOIN (
            SELECT nomor_aju, MIN(nama_entitas) AS nama_entitas
            FROM bc_ceisa_entitas GROUP BY nomor_aju
        ) e ON h.nomor_aju = e.nomor_aju
        LEFT JOIN (
            SELECT nomor_aju,
                COALESCE(
                    MAX(CASE WHEN nomor_dokumen LIKE 'PO%' OR nomor_dokumen LIKE 'PO-%' OR nomor_dokumen LIKE 'PO/%' THEN nomor_dokumen END),
                    MAX(CASE WHEN kode_dokumen = '315' THEN nomor_dokumen END)
                ) AS po_no
            FROM bc_ceisa_dokumen
            WHERE kode_dokumen = '315' OR nomor_dokumen LIKE 'PO%' OR nomor_dokumen LIKE 'PO-%' OR nomor_dokumen LIKE 'PO/%'
            GROUP BY nomor_aju
        ) dpo ON h.nomor_aju = dpo.nomor_aju
        WHERE h.nomor_aju = '$escAju'";

        try {
            $koneksi->query("DELETE FROM bc_1ab2 WHERE nomor_aju = '$escAju'" . (!empty($escDocCmp) ? " AND cmp_id = '$escDocCmp'" : ""));
            $ok = $koneksi->query($sqlInsert);
            if ($ok) {
                $koneksi->query("INSERT INTO bc_ceisa_aju_posted (cmp_id, nomor_aju, waktu, bc, nomor_daftar, tanggal_daftar) 
                                 VALUES ('{$h['cmp_id']}', '$escAju', NOW(), '$kodeBc', '$noDaftar', '$tglDaftar')
                                 ON DUPLICATE KEY UPDATE nomor_daftar = VALUES(nomor_daftar), tanggal_daftar = VALUES(tanggal_daftar)");
                return ['status' => true, 'ab' => $ab];
            }
            return ['status' => false, 'error' => $koneksi->error];
        } catch (\Throwable $e) {
            return ['status' => false, 'error' => $e->getMessage()];
        }
    }
}

// 4c.1 PREVIEW POSTING ALL
if ($action === 'preview_post_all') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(180);
    $direction = trim($_POST['direction'] ?? 'inbound');
    $cmp_id = trim($_POST['cmp_id'] ?? $sessionCmpId);
    $escCmp = $koneksi->real_escape_string($cmp_id);
    $cmpWhere = !empty($escCmp) ? "AND (h.cmp_id = '$escCmp')" : "";

    $inboundCond = build_transfer_inbound_sql_condition();
    $dirWhere = ($direction === 'inbound') 
        ? "AND $inboundCond" 
        : "AND NOT $inboundCond";

    $sql = "
        SELECT h.nomor_aju, h.kode_dokumen, h.nomor_daftar, h.tanggal_daftar, h.nama_pernyataan, h.cmp_id,
               IFNULL(e.nama_entitas, h.nama_pernyataan) AS nama_entitas,
               (SELECT COUNT(1) FROM bc_ceisa_barang b WHERE b.nomor_aju = h.nomor_aju) AS jml_barang
        FROM bc_ceisa_header h
        LEFT JOIN bc_1ab2 a ON h.nomor_aju = a.nomor_aju AND (a.cmp_id = h.cmp_id OR h.cmp_id = '')
        LEFT JOIN (
            SELECT nomor_aju, MIN(nama_entitas) AS nama_entitas 
            FROM bc_ceisa_entitas WHERE kode_entitas IN ('3','7','8','9') 
            GROUP BY nomor_aju
        ) e ON h.nomor_aju = e.nomor_aju
        WHERE a.nomor_aju IS NULL
          $dirWhere
          $cmpWhere
        ORDER BY h.tanggal_daftar ASC, h.nomor_daftar ASC
    ";

    $res = $koneksi->query($sql);
    $ready = [];
    $skipped = [];

    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $nd = trim($r['nomor_daftar'] ?? '');
            $td = trim($r['tanggal_daftar'] ?? '');
            $isComplete = (!empty($nd) && $nd !== '-' && !empty($td) && $td !== '-' && strpos($td, '0000-00-00') !== 0);

            if ($isComplete) {
                $ready[] = $r;
            } else {
                $r['alasan_skip'] = (empty($nd) || $nd === '-') ? 'Nomor Daftar kosong' : 'Tanggal Daftar kosong';
                $skipped[] = $r;
            }
        }
    }

    $deficitItems = [];
    $totalDeficitQty = 0;

    // Khusus Outbound: Simulasikan Kebutuhan Auto Balancing Stok
    if ($direction === 'outbound' && count($ready) > 0) {
        $stockAdj = [];
        $matKlasCache = [];

        foreach ($ready as $doc) {
            $aju = $doc['nomor_aju'];
            $escAju = $koneksi->real_escape_string($aju);
            $docTgl = substr(trim($doc['tanggal_daftar']), 0, 10);
            $docCmp = trim($doc['cmp_id'] ?? $cmp_id);
            $escDocCmp = $koneksi->real_escape_string($docCmp);
            $docYr = substr($docTgl, 0, 4);

            $qItems = $koneksi->query("SELECT kode_barang, uraian, jumlah_satuan, kode_satuan, cif, harga_penyerahan FROM bc_ceisa_barang WHERE nomor_aju = '$escAju' ORDER BY seri_barang ASC");
            if ($qItems) {
                while ($it = $qItems->fetch_assoc()) {
                    $kd = trim($it['kode_barang'] ?? '');
                    if (empty($kd)) continue;
                    $qty = floatval($it['jumlah_satuan'] ?? 0);
                    if ($qty <= 0) continue;

                    $stockKey = $docCmp . '|' . $docYr . '|' . strtoupper($kd);
                    $curStok = get_stok_material_for_posting($koneksi, $kd, $docTgl, $docCmp) + ($stockAdj[$stockKey] ?? 0.0);

                    if ($curStok < $qty) {
                        $def = $qty - $curStok;
                        $matMeta = lookup_material_klas_and_sat($koneksi, $kd, $docCmp, $matKlasCache);
                        $totalDeficitQty += $def;

                        $deficitItems[] = [
                            'nomor_aju'    => $aju,
                            'nomor_daftar' => $doc['nomor_daftar'],
                            'kode_dokumen' => $doc['kode_dokumen'],
                            'tanggal'      => $docTgl,
                            'kode_barang'  => $kd,
                            'uraian'       => $it['uraian'] ?? '',
                            'satuan'       => !empty($matMeta['sat']) ? $matMeta['sat'] : ($it['kode_satuan'] ?? 'PCE'),
                            'stok_awal'    => $curStok,
                            'qty_keluar'   => $qty,
                            'defisit'      => $def,
                            'klas'         => $matMeta['klas']
                        ];

                        $stockAdj[$stockKey] = ($stockAdj[$stockKey] ?? 0.0) + $def;
                    }
                    $stockAdj[$stockKey] = ($stockAdj[$stockKey] ?? 0.0) - $qty;
                }
            }
        }
    }

    echo json_encode([
        'status'               => 'OK',
        'direction'            => $direction,
        'direction_label'      => ($direction === 'inbound') ? 'Pemasukan (Inbound)' : 'Pengeluaran (Outbound)',
        'total_found'          => count($ready) + count($skipped),
        'total_ready'          => count($ready),
        'total_skipped'        => count($skipped),
        'ready_preview'        => array_slice($ready, 0, 50),
        'skipped_preview'      => array_slice($skipped, 0, 30),
        'total_balanced_items' => count($deficitItems),
        'total_balanced_qty'   => $totalDeficitQty,
        'deficit_preview'      => array_slice($deficitItems, 0, 50)
    ]);
    exit;
}

// 4c.2 EKSEKUSI POSTING ALL
if ($action === 'exec_post_all') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(0); ini_set('max_execution_time', '0');
    ini_set('memory_limit', '512M');

    $direction = trim($_POST['direction'] ?? 'inbound');
    $cmp_id = trim($_POST['cmp_id'] ?? $sessionCmpId);
    $autoBalance = intval($_POST['auto_balance'] ?? 1);
    $escCmp = $koneksi->real_escape_string($cmp_id);
    $cmpWhere = !empty($escCmp) ? "AND (h.cmp_id = '$escCmp')" : "";

    $inboundCond = build_transfer_inbound_sql_condition();
    $dirWhere = ($direction === 'inbound') 
        ? "AND $inboundCond" 
        : "AND NOT $inboundCond";

    $sql = "
        SELECT h.nomor_aju, h.kode_dokumen, h.nomor_daftar, h.tanggal_daftar, h.cmp_id
        FROM bc_ceisa_header h
        LEFT JOIN bc_1ab2 a ON h.nomor_aju = a.nomor_aju AND (a.cmp_id = h.cmp_id OR h.cmp_id = '')
        WHERE a.nomor_aju IS NULL
          $dirWhere
          $cmpWhere
          AND (h.nomor_daftar IS NOT NULL AND h.nomor_daftar != '' AND h.nomor_daftar != '-')
          AND (h.tanggal_daftar IS NOT NULL AND h.tanggal_daftar != '' AND h.tanggal_daftar != '-' AND h.tanggal_daftar NOT LIKE '0000-00-00%')
        ORDER BY h.tanggal_daftar ASC, h.nomor_daftar ASC
    ";

    $res = $koneksi->query($sql);
    $docsToProcess = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) $docsToProcess[] = $r;
    }

    if (empty($docsToProcess)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Tidak ada dokumen yang siap diposting. Pastikan dokumen memiliki Nomor dan Tanggal Daftar.']);
        exit;
    }

    $successCount = 0;
    $errorCount = 0;
    $errors = [];
    $totalBalancedHeaders = 0;
    $totalBalancedItems = 0;
    $totalBalancedQty = 0;

    if ($direction === 'inbound') {
        foreach ($docsToProcess as $doc) {
            $pRes = post_single_aju_to_1ab2($koneksi, $doc['nomor_aju'], 'A');
            if ($pRes['status']) {
                $successCount++;
            } else {
                $errorCount++;
                if (count($errors) < 10) $errors[] = "AJU {$doc['nomor_aju']}: " . $pRes['error'];
            }
        }
    } else {
        $stockAdj = [];
        $matKlasCache = [];

        $yy = date('y');
        $prefix = 'BAL' . $yy . '-';
        $nextBalSeq = 1;
        $qMax = $koneksi->query("SELECT no_bukti FROM bc_issue_hdr WHERE no_bukti LIKE '{$prefix}%' " . ($escCmp !== '' ? "AND (cmp_id = '$escCmp' OR cmp_id = '')" : "") . " ORDER BY no_bukti DESC LIMIT 1");
        if ($qMax && $rM = $qMax->fetch_assoc()) {
            $num = intval(substr($rM['no_bukti'], strlen($prefix)));
            if ($num > 0) $nextBalSeq = $num + 1;
        }

        foreach ($docsToProcess as $doc) {
            $aju = $doc['nomor_aju'];
            $escAju = $koneksi->real_escape_string($aju);
            $docTgl = substr(trim($doc['tanggal_daftar']), 0, 10);
            $docCmp = trim($doc['cmp_id'] ?? $cmp_id);
            $escDocCmp = $koneksi->real_escape_string($docCmp);
            $docYr = substr($docTgl, 0, 4);
            $docBc = trim($doc['kode_dokumen']);
            $docNoDaftar = trim($doc['nomor_daftar']);

            $docDeficits = [];
            $stockAdj = [];

            $qItems = $koneksi->query("SELECT kode_barang, uraian, jumlah_satuan, kode_satuan, cif, harga_penyerahan, seri_barang FROM bc_ceisa_barang WHERE nomor_aju = '$escAju' ORDER BY seri_barang ASC");
            if ($qItems) {
                while ($it = $qItems->fetch_assoc()) {
                    $kd = trim($it['kode_barang'] ?? '');
                    if (empty($kd)) continue;
                    $qty = floatval($it['jumlah_satuan'] ?? 0);
                    if ($qty <= 0) continue;

                    $stockKey = $docCmp . '|' . $docYr . '|' . strtoupper($kd);
                    $curStok = get_stok_material_for_posting($koneksi, $kd, $docTgl, $docCmp) + ($stockAdj[$stockKey] ?? 0.0);

                    if ($autoBalance && $curStok < $qty) {
                        $def = $qty - $curStok;
                        $matMeta = lookup_material_klas_and_sat($koneksi, $kd, $docCmp, $matKlasCache);

                        $docDeficits[] = [
                            'kode_barang' => $kd,
                            'uraian'      => $it['uraian'] ?? '',
                            'satuan'      => !empty($matMeta['sat']) ? $matMeta['sat'] : ($it['kode_satuan'] ?? 'PCE'),
                            'deficit'     => $def,
                            'harga'       => floatval($it['harga_penyerahan'] ?? ($it['cif'] ?? 0)),
                            'klas'        => $matMeta['klas']
                        ];

                        $stockAdj[$stockKey] = ($stockAdj[$stockKey] ?? 0.0) + $def;
                    }
                    $stockAdj[$stockKey] = ($stockAdj[$stockKey] ?? 0.0) - $qty;
                }
            }

            if (!empty($docDeficits)) {
                $hdrId = bin2hex(random_bytes(16));
                $balNo = sprintf('%s%05d', $prefix, $nextBalSeq++);
                $primaryKlas = $docDeficits[0]['klas'] ?? 'Finished Goods';
                $dept = (strpos(strtolower($primaryKlas), 'finish') !== false) ? 'GUDANG_FG' : ((strpos(strtolower($primaryKlas), 'raw') !== false) ? 'GUDANG' : 'PRODUKSI');

                $insHdr = $koneksi->query("
                    INSERT INTO bc_issue_hdr (id, cmp_id, tgl, no_bukti, dept, AB, klas, pic, setby, note)
                    VALUES ('$hdrId', '$escDocCmp', '$docTgl', '$balNo', '$dept', 'A', '$primaryKlas', 'AUTO BALANCING', 'SYSTEM', 'Auto Balancing Stok BC {$docBc} No. {$docNoDaftar} AJU {$aju}')
                ");

                if ($insHdr) {
                    $totalBalancedHeaders++;
                    foreach ($docDeficits as $dIdx => $dItem) {
                        $dtlId = bin2hex(random_bytes(16));
                        $escKd = $koneksi->real_escape_string($dItem['kode_barang']);
                        $escUr = $koneksi->real_escape_string(substr((string)$dItem['uraian'], 0, 200));
                        $escSat = $koneksi->real_escape_string(substr((string)$dItem['satuan'], 0, 5));
                        $escNoteDtl = $koneksi->real_escape_string(substr('Penyeimbang defisit stok (' . number_format(floatval($dItem['deficit']), 2) . ')', 0, 60));
                        // $escSat sanitized above
                        $dQty = floatval($dItem['deficit']);
                        $dHarga = floatval($dItem['harga']);
                        $dSeq = $dIdx + 1;

                        $koneksi->query("
                            INSERT INTO bc_issue_dtl (id, id_hdr, kode_barang, nama_barang, qty, sat, note, cmp_id, setby, seq, harga)
                            VALUES ('$dtlId', '$hdrId', '$escKd', '$escUr', $dQty, '$escSat', '$escNoteDtl', '$escDocCmp', 'SYSTEM', $dSeq, $dHarga)
                        ");

                        $totalBalancedItems++;
                        $totalBalancedQty += $dQty;
                    }
                }
            }

            $pRes = post_single_aju_to_1ab2($koneksi, $aju, 'B');
            if ($pRes['status']) {
                $successCount++;
            } else {
                $errorCount++;
                if (count($errors) < 10) $errors[] = "AJU {$aju}: " . $pRes['error'];
            }
        }
    }

    echo json_encode([
        'status'                 => 'OK',
        'direction'              => $direction,
        'success_count'          => $successCount,
        'error_count'            => $errorCount,
        'errors'                 => $errors,
        'total_balanced_headers' => $totalBalancedHeaders,
        'total_balanced_items'   => $totalBalancedItems,
        'total_balanced_qty'     => $totalBalancedQty,
        'message'                => "Berhasil memposting $successCount dokumen " . (($direction === 'inbound') ? 'Pemasukan' : 'Pengeluaran') . " ke IT Inventory!" . (($totalBalancedItems > 0) ? " Dilengkapi $totalBalancedItems item penyeimbang otomatis ($totalBalancedHeaders bukti BAL) sehingga stok tidak minus." : "")
    ]);
    exit;
}


if ($action === 'set_h2h') {
    header('Content-Type: application/json; charset=utf-8');
    $nomor_aju = trim($_POST['nomor_aju'] ?? '');
    if (empty($nomor_aju)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Pilih dokumen terlebih dahulu.']);
        exit;
    }
    $escAju = $koneksi->real_escape_string($nomor_aju);

    $hRes = $koneksi->query("SELECT kode_dokumen, cmp_id FROM bc_ceisa_header WHERE nomor_aju = '$escAju' LIMIT 1");
    if (!$hRes || $hRes->num_rows === 0) {
        echo json_encode(['status' => 'ERROR', 'message' => "Dokumen AJU $nomor_aju tidak ditemukan."]);
        exit;
    }
    $h = $hRes->fetch_assoc();
    $escBc = $koneksi->real_escape_string($h['kode_dokumen']);
    $escCmp = $koneksi->real_escape_string($h['cmp_id']);

    $koneksi->query("DELETE FROM bc_ceisa_aju_posted WHERE nomor_aju = '$escAju'");
    $ok = $koneksi->query("INSERT INTO bc_ceisa_aju_posted (cmp_id, nomor_aju, waktu, bc) VALUES ('$escCmp', '$escAju', NOW(), '$escBc')");
    if ($ok) {
        echo json_encode(['status' => 'OK', 'message' => "Nomor AJU $nomor_aju berhasil diset ke H2H (Siap Kirim)."]);
    } else {
        echo json_encode(['status' => 'ERROR', 'message' => $koneksi->error]);
    }
    exit;
}

// 4c. RESET STATUS POSTED / CEISA (KEMBALIKAN WARNA MENJADI PUTIH)
if ($action === 'reset_posted') {
    header('Content-Type: application/json; charset=utf-8');
    $nomor_aju = trim($_REQUEST['nomor_aju'] ?? '');
    if (empty($nomor_aju)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor AJU tidak boleh kosong.']);
        exit;
    }
    $escAju = $koneksi->real_escape_string($nomor_aju);
    $koneksi->query("DELETE FROM bc_ceisa_aju_posted WHERE nomor_aju = '$escAju'");
    $koneksi->query("DELETE FROM bc_ceisa_data WHERE nomorAju = '$escAju'");
    $koneksi->query("DELETE FROM bc_ceisa_status WHERE nomor_aju = '$escAju'");
    $koneksi->query("DELETE FROM bc_ceisa_respons WHERE nomor_aju = '$escAju'");
    echo json_encode(['status' => 'OK', 'message' => "Status posting AJU $nomor_aju berhasil dibersihkan (warna kembali putih)."]);
    exit;
}

// 5. COPY AJU (DEDICATED)
if ($action === 'copy_aju') {
    header('Content-Type: application/json; charset=utf-8');
    $old_aju = trim($_POST['old_aju'] ?? '');
    $new_aju = trim($_POST['new_aju'] ?? '');
    $new_tgl = trim($_POST['new_tgl'] ?? date('Y-m-d'));

    if (empty($old_aju) || empty($new_aju)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor AJU asal dan Nomor AJU baru wajib diisi.']);
        exit;
    }

    $escOld = $koneksi->real_escape_string($old_aju);
    $escNew = $koneksi->real_escape_string($new_aju);
    $escTgl = $koneksi->real_escape_string($new_tgl);

    $chk = $koneksi->query("SELECT 1 FROM bc_ceisa_header WHERE nomor_aju = '$escNew'");
    if ($chk && $chk->num_rows > 0) {
        echo json_encode(['status' => 'ERROR', 'message' => "Nomor AJU $new_aju sudah digunakan. Silakan masukkan nomor AJU lainnya."]);
        exit;
    }

    $hRes = $koneksi->query("SELECT * FROM bc_ceisa_header WHERE nomor_aju = '$escOld' LIMIT 1");
    if (!$hRes || $hRes->num_rows == 0) {
        echo json_encode(['status' => 'ERROR', 'message' => "Dokumen asal $old_aju tidak ditemukan."]);
        exit;
    }
    $hdr = $hRes->fetch_assoc();
    $hdr['nomor_aju'] = $new_aju;
    $hdr['tanggal_pernyataan'] = $new_tgl;
    $hdr['nomor_daftar'] = null;
    $hdr['tanggal_daftar'] = null;

    $hdrCols = []; $hdrVals = [];
    foreach ($hdr as $k => $v) {
        $hdrCols[] = "`$k`";
        $hdrVals[] = ($v === null) ? "NULL" : "'" . $koneksi->real_escape_string($v) . "'";
    }
    $koneksi->query("INSERT INTO bc_ceisa_header (" . implode(',', $hdrCols) . ") VALUES (" . implode(',', $hdrVals) . ")");

    $childs = [
        'bc_ceisa_barang', 'bc_ceisa_entitas', 'bc_ceisa_dokumen', 'bc_ceisa_kemasan', 
        'bc_ceisa_pengangkut', 'bc_ceisa_kontainer', 'bc_ceisa_pungutan', 'bc_ceisa_bahanbaku', 
        'bc_ceisa_bankdevisa', 'bc_ceisa_barangtarif', 'bc_ceisa_bahanbakutarif', 'bc_ceisa_jaminan', 
        'bc_ceisa_kesiapanbarang', 'bc_ceisa_bahanbakudokumen', 'bc_ceisa_barangdokumen', 
        'bc_ceisa_barangentitas', 'bc_ceisa_barangspekkhusus', 'bc_ceisa_barangvd', 
        'bc_ceisa_komponenbiaya', 'bc_ceisa_versi'
    ];
    foreach ($childs as $tb) {
        $chkTable = $koneksi->query("SHOW TABLES LIKE '$tb'");
        if ($chkTable && $chkTable->num_rows > 0) {
            $cRes = $koneksi->query("SELECT * FROM $tb WHERE nomor_aju = '$escOld'");
            if ($cRes) {
                while ($row = $cRes->fetch_assoc()) {
                    $row['nomor_aju'] = $new_aju;
                    $cols = []; $vals = [];
                    foreach ($row as $k => $v) {
                        if ($v !== null && (strpos($k, 'tanggal') !== false || strpos($k, 'tgl') !== false || $k === 'jatuh_tempo')) {
                            require_once __DIR__ . '/CeisaJsonBuilder.php';
require_once __DIR__ . '/plant_validator_helper.php';
                            $v = CeisaJsonBuilder::normalizeDateStr($v);
                        }
                        $cols[] = "`$k`";
                        $vals[] = ($v === null) ? "NULL" : "'" . $koneksi->real_escape_string($v) . "'";
                    }
                    $koneksi->query("INSERT INTO $tb (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ")");
                }
            }
        }
    }

    // Normalisasi urutan seri dokumen lampiran baru sesuai standar pabean (khususnya BC 30: 380 lalu 217)
    $bcDocType = trim($hdr['kode_dokumen'] ?? '');
    if ($bcDocType === '30') {
        $qDocs = $koneksi->query("SELECT * FROM bc_ceisa_dokumen WHERE nomor_aju = '$escNew' ORDER BY IF(FIELD(kode_dokumen, '380', '217') = 0, 999, FIELD(kode_dokumen, '380', '217')), seri ASC");
        if ($qDocs && $qDocs->num_rows > 0) {
            $docsList = [];
            while ($dr = $qDocs->fetch_assoc()) {
                $docsList[] = $dr;
            }
            $koneksi->query("DELETE FROM bc_ceisa_dokumen WHERE nomor_aju = '$escNew'");
            $newSeri = 1;
            foreach ($docsList as $dr) {
                $dr['nomor_aju'] = $new_aju;
                $dr['seri'] = $newSeri++;
                $cols = []; $vals = [];
                foreach ($dr as $k => $v) {
                    $cols[] = "`$k`";
                    $vals[] = ($v === null) ? "NULL" : "'" . $koneksi->real_escape_string($v) . "'";
                }
                $koneksi->query("INSERT INTO bc_ceisa_dokumen (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ")");
            }
        }
    }

    echo json_encode(['status' => 'OK', 'message' => "Dokumen berhasil disalin ke Nomor AJU baru: $new_aju", 'new_aju' => $new_aju]);
    exit;
}

// 6. RENAME AJU (DEDICATED)
if ($action === 'rename_aju') {
    header('Content-Type: application/json; charset=utf-8');
    $old_aju = trim($_POST['old_aju'] ?? '');
    $new_aju = trim($_POST['new_aju'] ?? '');

    if (empty($old_aju) || empty($new_aju)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor AJU lama dan Nomor AJU baru wajib diisi.']);
        exit;
    }

    $escOld = $koneksi->real_escape_string($old_aju);
    $escNew = $koneksi->real_escape_string($new_aju);

    if ($escOld === $escNew) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor AJU baru harus berbeda dengan nomor AJU lama.']);
        exit;
    }

    $chk = $koneksi->query("SELECT 1 FROM bc_ceisa_header WHERE nomor_aju = '$escNew'");
    if ($chk && $chk->num_rows > 0) {
        echo json_encode(['status' => 'ERROR', 'message' => "Nomor AJU $new_aju sudah digunakan di database."]);
        exit;
    }

    $tables = [
        'bc_ceisa_header', 'bc_ceisa_barang', 'bc_ceisa_dokumen', 'bc_ceisa_entitas', 
        'bc_ceisa_bankdevisa', 'bc_ceisa_kemasan', 'bc_ceisa_pengangkut', 'bc_ceisa_kontainer', 
        'bc_ceisa_pungutan', 'bc_ceisa_barangtarif', 'bc_ceisa_bahanbakutarif', 'bc_ceisa_bahanbaku', 
        'bc_ceisa_bahanbakudokumen', 'bc_ceisa_barangdokumen', 'bc_ceisa_barangentitas', 
        'bc_ceisa_barangspekkhusus', 'bc_ceisa_barangvd', 'bc_ceisa_komponenbiaya', 'bc_ceisa_versi',
        'bc_ceisa_jaminan', 'bc_ceisa_kesiapanbarang', 'bc_ceisa_aju_posted', 'bc_1ab2', 'bc_ceisa_status', 'bc_ceisa_respons'
    ];

    foreach ($tables as $tb) {
        $chkTable = $koneksi->query("SHOW TABLES LIKE '$tb'");
        if ($chkTable && $chkTable->num_rows > 0) {
            $koneksi->query("UPDATE `$tb` SET `nomor_aju` = '$escNew' WHERE `nomor_aju` = '$escOld'");
        }
    }

    echo json_encode(['status' => 'OK', 'message' => "Nomor AJU $old_aju berhasil di-rename menjadi $new_aju", 'new_aju' => $new_aju]);
    exit;
}

// 6b. DELETE DATA AJU (HAPUS STAGING TABLES)
if ($action === 'delete_aju') {
    header('Content-Type: application/json; charset=utf-8');
    $nomor_aju = trim($_POST['nomor_aju'] ?? '');
    $confirm   = strtoupper(trim($_POST['confirm'] ?? ''));

    if (empty($nomor_aju)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor AJU tidak boleh kosong.']);
        exit;
    }

    if ($confirm !== 'YA') {
        echo json_encode(['status' => 'ERROR', 'message' => 'Konfirmasi gagal. Wajib mengetik "YA" untuk menghapus data AJU.']);
        exit;
    }

    $escAju = $koneksi->real_escape_string($nomor_aju);

    // Cek apakah dokumen sudah terkunci / masuk IT Inventory (bc_1ab2)
    $chkIt = $koneksi->query("SELECT COUNT(1) FROM bc_1ab2 WHERE nomor_aju = '$escAju'");
    if ($chkIt && ($rIt = $chkIt->fetch_row()) && (int)$rIt[0] > 0) {
        echo json_encode([
            'status' => 'ERROR',
            'message' => "Dokumen AJU $nomor_aju tidak dapat dihapus karena sudah dikunci (masuk ke IT Inventory). Silakan lakukan Unposting IT Inventory terlebih dahulu."
        ]);
        exit;
    }

    // Cek apakah dokumen ada di header atau data
    $chkHdr = $koneksi->query("SELECT nomor_aju, cmp_id, kode_dokumen FROM bc_ceisa_header WHERE nomor_aju = '$escAju' LIMIT 1");
    $hasHdr = ($chkHdr && $chkHdr->num_rows > 0);
    $chkData = $koneksi->query("SELECT nomorAju, cmp_id FROM bc_ceisa_data WHERE nomorAju = '$escAju' LIMIT 1");
    $hasData = ($chkData && $chkData->num_rows > 0);

    $stagingTables = [
        'bc_ceisa_header', 'bc_ceisa_barang', 'bc_ceisa_barangtarif', 'bc_ceisa_barangdokumen',
        'bc_ceisa_barangentitas', 'bc_ceisa_barangspekkhusus', 'bc_ceisa_barangvd', 'bc_ceisa_barangbom',
        'bc_ceisa_bahanbaku', 'bc_ceisa_bahanbakudokumen', 'bc_ceisa_bahanbakutarif', 'bc_ceisa_dokumen',
        'bc_ceisa_entitas', 'bc_ceisa_kemasan', 'bc_ceisa_pengangkut', 'bc_ceisa_kontainer',
        'bc_ceisa_bankdevisa', 'bc_ceisa_pungutan', 'bc_ceisa_jaminan', 'bc_ceisa_komponenbiaya',
        'bc_ceisa_kesiapanbarang', 'bc_ceisa_aju_posted', 'bc_ceisa_status', 'bc_ceisa_respons',
        'bc_ceisa_respon_logs', 'bc_ceisa_json', 'bc_ceisa_data_compareit', 'bc_ceisa_req_unpost',
        'bc_ceisa_docidx', 'bc_ceisa_entidx', 'bc_ceisa_scan27', 'bc_si_aju_ceisa'
    ];

    $deletedCounts = [];
    foreach ($stagingTables as $tb) {
        $chkTable = $koneksi->query("SHOW TABLES LIKE '$tb'");
        if ($chkTable && $chkTable->num_rows > 0) {
            $chkCol = $koneksi->query("SHOW COLUMNS FROM `$tb` LIKE 'nomor_aju'");
            if ($chkCol && $chkCol->num_rows > 0) {
                $koneksi->query("DELETE FROM `$tb` WHERE `nomor_aju` = '$escAju'");
                if ($koneksi->affected_rows > 0) {
                    $deletedCounts[$tb] = $koneksi->affected_rows;
                }
            }
        }
    }

    // Hapus dari bc_ceisa_data jika ada
    $chkDataTb = $koneksi->query("SHOW TABLES LIKE 'bc_ceisa_data'");
    if ($chkDataTb && $chkDataTb->num_rows > 0) {
        $koneksi->query("DELETE FROM `bc_ceisa_data` WHERE `nomorAju` = '$escAju'");
        if ($koneksi->affected_rows > 0) {
            $deletedCounts['bc_ceisa_data'] = $koneksi->affected_rows;
        }
    }

    if (!$hasHdr && !$hasData && empty($deletedCounts)) {
        echo json_encode([
            'status' => 'OK',
            'message' => "Dokumen AJU $nomor_aju sudah tidak ada di database (sudah terhapus sebelumnya)."
        ]);
        exit;
    }

    echo json_encode([
        'status' => 'OK',
        'message' => "Dokumen AJU $nomor_aju beserta seluruh data staging berhasil dihapus.",
        'deleted_details' => $deletedCounts
    ]);
    exit;
}

// 6c. PREVIEW JSON
if ($action === 'preview_json') {
    header('Content-Type: application/json; charset=utf-8');
    $nomor_aju = trim($_GET['nomor_aju'] ?? '');
    $cmp_id    = trim($_GET['cmp_id'] ?? '');

    $result = CeisaJsonBuilder::generate($nomor_aju, $cmp_id);
    echo json_encode($result);
    exit;
}

// 6b. CETAK DOKUMEN / FORMULIR RESMI CEISA 4.0
if ($action === 'cetak_formulir') {
    require_once __DIR__ . '/daftar_dokumen.php';
    exit;
}

// 6d. CEK DOKUMEN SALAH LOKASI PLANT (MULTI-TENANT VALIDATION)
if ($action === 'check_plant_mismatches') {
    header('Content-Type: application/json; charset=utf-8');
    $filter_cmp = trim($_GET['cmp_id'] ?? '');
    $filter_per = trim($_GET['periode'] ?? '');
    
    if (!$isAdmin && !empty($sessionCmpId)) {
        $filter_cmp = $sessionCmpId;
    }

    $mismatches = getPlantMismatches($koneksi, $filter_cmp, $filter_per);
    echo json_encode([
        'status' => 'OK',
        'count'  => count($mismatches),
        'data'   => $mismatches
    ]);
    exit;
}

// 6e. REVISI LOKASI PLANT DOKUMEN TUNGGAL
if ($action === 'reassign_plant') {
    header('Content-Type: application/json; charset=utf-8');
    $nomor_aju  = trim($_REQUEST['nomor_aju'] ?? '');
    $target_cmp = strtoupper(trim($_REQUEST['target_cmp'] ?? ''));

    if (empty($nomor_aju)) {
        echo json_encode(['status' => false, 'message' => 'Nomor AJU tidak boleh kosong.']);
        exit;
    }
    if (empty($target_cmp)) {
        echo json_encode(['status' => false, 'message' => 'Plant tujuan (target_cmp) tidak boleh kosong.']);
        exit;
    }

    $res = reassignDocumentPlant($koneksi, $nomor_aju, $target_cmp);
    echo json_encode($res);
    exit;
}

// 6f. REVISI SEMUA DOKUMEN SALAH LOKASI (BATCH REASSIGN)
if ($action === 'reassign_all_mismatches') {
    header('Content-Type: application/json; charset=utf-8');
    $filter_cmp = trim($_REQUEST['cmp_id'] ?? '');
    $filter_per = trim($_REQUEST['periode'] ?? '');

    if (!$isAdmin && !empty($sessionCmpId)) {
        $filter_cmp = $sessionCmpId;
    }

    $mismatches = getPlantMismatches($koneksi, $filter_cmp, $filter_per);
    $success = 0;
    $errors  = [];

    foreach ($mismatches as $m) {
        $res = reassignDocumentPlant($koneksi, $m['nomor_aju'], $m['target_cmp']);
        if ($res['status']) {
            $success++;
        } else {
            $errors[] = $m['nomor_aju'] . ': ' . ($res['message'] ?? 'Gagal');
        }
    }

    echo json_encode([
        'status'  => true,
        'total'   => count($mismatches),
        'success' => $success,
        'errors'  => $errors,
        'message' => "Berhasil memindahkan $success dari " . count($mismatches) . " dokumen salah lokasi."
    ]);
    exit;
}

// 7. TRANSFER KE CEISA 4.0
if ($action === 'transfer') {
    header('Content-Type: application/json; charset=utf-8');
    $nomor_aju = trim($_REQUEST['nomor_aju'] ?? '');
    $cmp_id    = trim($_REQUEST['cmp_id'] ?? '');

    if (empty($nomor_aju)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor AJU tidak boleh kosong.']);
        exit;
    }

    $_REQUEST['nomor_aju'] = $nomor_aju;
    $_REQUEST['cmp_id']    = $cmp_id;

    try {
        ob_start();
        include __DIR__ . '/posting.php';
        $postOutput = ob_get_clean();

        $decoded = json_decode($postOutput, true);
        if ($decoded !== null) {
            echo json_encode(['status' => 'OK', 'nomor_aju' => $nomor_aju, 'response' => $decoded]);
        } else {
            echo json_encode(['status' => 'RAW', 'nomor_aju' => $nomor_aju, 'raw_response' => $postOutput]);
        }
    } catch (\Throwable $e) {
        if (ob_get_level() > 0) ob_end_clean();
        echo json_encode(['status' => 'ERROR', 'nomor_aju' => $nomor_aju, 'message' => 'Transfer Error: ' . $e->getMessage()]);
    }
    exit;
}

// 7b. POSTING / TRANSFER KE INSW (PPKEK / PPFTZ)
if ($action === 'transfer_insw') {
    header('Content-Type: application/json; charset=utf-8');
    $nomor_aju = trim($_REQUEST['nomor_aju'] ?? '');
    $cmp_id    = trim($_REQUEST['cmp_id'] ?? '');

    if (empty($nomor_aju)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Nomor AJU tidak boleh kosong.']);
        exit;
    }

    $_REQUEST['nomor_aju'] = $nomor_aju;
    $_REQUEST['cmp_id']    = $cmp_id;

    try {
        ob_start();
        include __DIR__ . '/posting_insw.php';
        $postOutput = ob_get_clean();

        $decoded = json_decode($postOutput, true);
        if ($decoded !== null) {
            echo json_encode($decoded);
        } else {
            echo json_encode(['status' => 'RAW', 'nomor_aju' => $nomor_aju, 'raw_response' => $postOutput]);
        }
    } catch (\Throwable $e) {
        if (ob_get_level() > 0) ob_end_clean();
        echo json_encode(['status' => 'ERROR', 'nomor_aju' => $nomor_aju, 'message' => 'Transfer INSW Error: ' . $e->getMessage()]);
    }
    exit;
}

$themeParam = $_GET['theme'] ?? 'light';
if ($themeParam !== 'dark' && $themeParam !== 'light') $themeParam = 'light';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Data Host to Host - Interface Host to Host Ceisa 4.0</title>
    <script>
        (function() {
            var urlParams = new URLSearchParams(window.location.search);
            var theme = urlParams.get('theme') || localStorage.getItem('ceisa_theme') || '<?= $themeParam ?>' || 'light';
            document.documentElement.setAttribute('data-theme', theme);
            document.documentElement.style.colorScheme = theme;
        })();
    </script>
    <link rel="icon" type="image/png" href="/assets/logo.png">
    <link rel="shortcut icon" type="image/png" href="/favicon.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="/assets/sweetalert2.all.min.js"></script>
    <script src="/assets/sweetalert-theme.js?v=20261025"></script>
    <style>
        :root, html[data-theme="light"], body[data-theme="light"] {
            --bg-body: #f0f2f5;
            --bg-card: #ffffff;
            --border-card: #d9d9d9;
            --border-table: #d9d9d9;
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
            --row-selected: #bae7ff;
            --row-selected-text: #002766;
            --row-selected-border: #1890ff;
            color-scheme: light;
        }

        html[data-theme="dark"], body[data-theme="dark"] {
            --bg-body: #141414;
            --bg-card: #1f1f1f;
            --border-card: #303030;
            --border-table: #383838;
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
            --row-selected: #112a45;
            --row-selected-text: #e6f7ff;
            --row-selected-border: #177ddc;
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

        /* -------------------------------------------------------------
           SPLIT CONTAINER & SPLITBAR (RESIZABLE VERTICAL LAYOUT)
           ------------------------------------------------------------- */
        .split-container {
            display: flex;
            flex-direction: column;
            height: calc(100vh - 12px);
            width: 100%;
            overflow: hidden;
        }
        .split-pane-top {
            flex: 0 0 53%;
            min-height: 160px;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .split-divider {
            height: 8px;
            background: var(--bg-body);
            border-top: 1px solid var(--border-card);
            border-bottom: 1px solid var(--border-card);
            cursor: row-resize;
            display: flex;
            align-items: center;
            justify-content: center;
            position: relative;
            user-select: none;
            transition: background 0.15s;
            flex-shrink: 0;
            z-index: 20;
        }
        .split-divider:hover, .split-divider.dragging {
            background: var(--primary) !important;
        }
        .split-divider .split-handle {
            width: 40px;
            height: 3px;
            border-top: 1px solid var(--text-muted);
            border-bottom: 1px solid var(--text-muted);
            opacity: 0.7;
            pointer-events: none;
        }
        .split-divider:hover .split-handle, .split-divider.dragging .split-handle {
            border-color: #ffffff !important;
            opacity: 1;
        }
        .split-pane-bottom {
            flex: 1 1 0;
            min-height: 140px;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            transition: flex 0.2s ease;
        }

        /* Maximized Pane States */
        .split-container.maximized-top .split-pane-top {
            flex: 1 1 100% !important;
            height: 100% !important;
            max-height: 100% !important;
        }
        .split-container.maximized-top .split-divider,
        .split-container.maximized-top .split-pane-bottom {
            display: none !important;
        }

        .split-container.maximized-bottom .split-pane-bottom {
            flex: 1 1 100% !important;
            height: 100% !important;
            max-height: 100% !important;
        }
        .split-container.maximized-bottom .split-divider,
        .split-container.maximized-bottom .split-pane-top {
            display: none !important;
        }

        .split-divider .split-btn-collapse {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            color: var(--text-muted);
            font-size: 8px;
            line-height: 1;
            padding: 1px 5px;
            height: 14px;
            border-radius: 2px;
            cursor: pointer;
            margin: 0 4px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: all 0.15s;
            z-index: 25;
        }
        .split-divider .split-btn-collapse:hover {
            background: var(--primary);
            color: #fff;
            border-color: var(--primary);
        }

        /* -------------------------------------------------------------
           ANT DESIGN CARD (.ant-card)
           ------------------------------------------------------------- */
        .ant-card {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 4px;
            box-shadow: 0 1px 2px rgba(0,0,0,0.03);
            overflow: hidden;
        }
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
            gap: 8px;
            font-size: 11.5px;
            font-weight: 600;
            color: var(--text-heading);
        }
        .ant-card-head-actions {
            display: flex;
            align-items: center;
            gap: 5px;
            flex-wrap: wrap;
        }
        .ant-card-body {
            padding: 6px 8px;
        }

        /* -------------------------------------------------------------
           BUTTONS (.ant-btn)
           ------------------------------------------------------------- */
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
        .ant-btn-insw {
            background: linear-gradient(135deg, #722ed1 0%, #531dab 100%);
            border-color: #531dab;
            color: #ffffff !important;
            font-weight: 600;
            box-shadow: 0 2px 4px rgba(114, 46, 209, 0.2);
        }
        .ant-btn-insw:hover {
            background: linear-gradient(135deg, #9254de 0%, #722ed1 100%);
            border-color: #722ed1;
            color: #ffffff !important;
            box-shadow: 0 3px 8px rgba(114, 46, 209, 0.35);
        }
        .ant-btn-new-aju {
            background: linear-gradient(135deg, #722ed1 0%, #531dab 100%) !important;
            border-color: #391085 !important;
            color: #ffffff !important;
            font-weight: 700 !important;
            letter-spacing: 0.2px;
            box-shadow: 0 2px 6px rgba(114, 46, 209, 0.4), inset 0 1px 0 rgba(255, 255, 255, 0.25) !important;
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
        }
        .ant-btn-new-aju:hover {
            background: linear-gradient(135deg, #9254de 0%, #722ed1 100%) !important;
            border-color: #531dab !important;
            color: #ffffff !important;
            box-shadow: 0 4px 12px rgba(114, 46, 209, 0.55) !important;
            transform: translateY(-1px);
        }
        .ant-btn-new-aju:active {
            transform: translateY(0);
            box-shadow: 0 1px 3px rgba(114, 46, 209, 0.4) !important;
        }
        .ant-btn-sm {
            height: 22px;
            padding: 0 6px;
            font-size: 9.5px;
        }

        /* -------------------------------------------------------------
           FILTER PANEL (.filter-panel)
           ------------------------------------------------------------- */
        .filter-panel {
            display: flex;
            padding: 5px 8px;
            margin-bottom: 6px;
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
            border: 1px solid var(--border-color);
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

        /* Fix select options in Windows/Chromium */
        html[data-theme="light"] select.filter-control,
        body[data-theme="light"] select.filter-control,
        select.filter-control option {
            background-color: #ffffff !important;
            color: #262626 !important;
            color-scheme: light !important;
        }
        html[data-theme="dark"] select.filter-control,
        body[data-theme="dark"] select.filter-control,
        html[data-theme="dark"] select.filter-control option,
        body[data-theme="dark"] select.filter-control option {
            background-color: #1f1f1f !important;
            color: #ffffff !important;
            color-scheme: dark !important;
        }

        /* -------------------------------------------------------------
           KPI CHIPS (.kpi-chip)
           ------------------------------------------------------------- */
        .kpi-chip {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 2px;
            padding: 1px 6px;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 9.5px;
        }
        .kpi-label {
            color: var(--text-muted);
            font-weight: 500;
            font-size: 8.5px;
        }
        .kpi-val {
            font-weight: 700;
        }

        /* -------------------------------------------------------------
           EXCEL GRID DATA TABLES (.ant-table-wrapper & .ant-table)
           ------------------------------------------------------------- */
        .ant-table-wrapper {
            width: 100%;
            border: 1px solid var(--border-table);
            border-radius: 3px;
            background: var(--bg-card);
            overflow: hidden;
        }
        .table-scroll {
            width: 100%;
            height: 100%;
            overflow: auto;
        }
        .detail-scroll {
            width: 100%;
            height: 100%;
            overflow: auto;
        }

        /* Crisp Excel Table Borders & Rigid Fixed Column Layout */
        .ant-table, table.excel-grid {
            width: 100%;
            table-layout: fixed !important;
            border-collapse: collapse !important;
            border-spacing: 0;
            font-size: 10px;
            text-align: left;
            border: 1px solid var(--border-table) !important;
        }
        .ant-table-thead > tr > th,
        .ant-table th,
        table.excel-grid th {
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
        }
        .ant-table-tbody > tr > td,
        .ant-table td,
        table.excel-grid td {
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
        .ant-table-tbody > tr {
            cursor: pointer;
            transition: background 0.15s;
        }
        .ant-table-tbody > tr:hover > td:not(.cell-no-it-inv):not(.cell-it-inv) {
            background: var(--row-hover) !important;
        }

        /* Prominent Excel Row Selection (Warna konsisten tanpa mengubah font-weight atau border agar lebar kolom 100% stabil) */
        #hdrTbody tr.selected-row td:not(.cell-no-it-inv):not(.cell-it-inv),
        .ant-table-tbody tr.selected-row td:not(.cell-no-it-inv):not(.cell-it-inv),
        .ant-table tbody tr.selected-row td:not(.cell-no-it-inv):not(.cell-it-inv) {
            background: var(--row-selected) !important;
            color: var(--row-selected-text) !important;
        }
        #hdrTbody tr.selected-row td:first-child:not(.cell-no-it-inv):not(.cell-it-inv),
        .ant-table-tbody tr.selected-row td:first-child:not(.cell-no-it-inv):not(.cell-it-inv) {
            border-left: 1px solid var(--border-table) !important;
        }

        /* -------------------------------------------------------------
           POWERBUILDER CEISA COLORING RULES (Aktif HANYA JIKA IS_INV = 1)
           ------------------------------------------------------------- */
        /* 1. Baris Dokumen sudah submit ke CEISA: Warna Latar BIRU SOFT PASTEL */
        #hdrTbody tr.row-submitted-ceisa td:not(.cell-no-it-inv):not(.cell-it-inv) {
            background-color: #e6f4ff !important;
            color: #002c6a !important;
            border-color: rgba(24, 144, 255, 0.18) !important;
        }
        #hdrTbody tr.row-submitted-ceisa td:not(.cell-no-it-inv):not(.cell-it-inv) a {
            color: #0958d9 !important;
        }
        #hdrTbody tr.row-submitted-ceisa td .ant-tag {
            background: #ffffff !important;
            border-color: #adc6ff !important;
        }
        #hdrTbody tr.row-submitted-ceisa td .ant-tag-blue {
            color: #096dd9 !important;
        }
        #hdrTbody tr.row-submitted-ceisa td .ant-tag-green {
            color: #389e0d !important;
            border-color: #b7eb8f !important;
        }
        #hdrTbody tr.row-submitted-ceisa td .ant-tag-gold {
            color: #d46b08 !important;
            border-color: #ffd591 !important;
        }
        #hdrTbody tr.row-submitted-ceisa td .ant-tag-red {
            color: #cf1322 !important;
            border-color: #ffa39e !important;
        }
        #hdrTbody tr.row-submitted-ceisa:hover td:not(.cell-no-it-inv):not(.cell-it-inv) {
            background-color: #d4ecff !important;
            color: #002c6a !important;
        }
        body[data-theme="dark"] #hdrTbody tr.row-submitted-ceisa td:not(.cell-no-it-inv):not(.cell-it-inv) {
            background-color: #11253e !important;
            color: #bae7ff !important;
            border-color: rgba(23, 125, 220, 0.25) !important;
        }
        body[data-theme="dark"] #hdrTbody tr.row-submitted-ceisa td .ant-tag {
            background: #163860 !important;
            color: #e6f7ff !important;
            border-color: #177ddc !important;
        }
        body[data-theme="dark"] #hdrTbody tr.row-submitted-ceisa:hover td:not(.cell-no-it-inv):not(.cell-it-inv) {
            background-color: #163254 !important;
        }

        /* 2. Kolom Nomor AJU & nomor urut jika sudah masuk IT Inventory: KUNING (TETAP KUNING SAAT HOVER / TERPILIH) */
        #hdrTbody tr td.cell-it-inv,
        #hdrTbody tr:hover td.cell-it-inv,
        #hdrTbody tr.selected-row td.cell-it-inv,
        #hdrTbody tr.selected-row:hover td.cell-it-inv,
        #hdrTbody tr.row-submitted-ceisa td.cell-it-inv,
        #hdrTbody tr.row-submitted-ceisa:hover td.cell-it-inv,
        #hdrTbody tr.row-submitted-ceisa.selected-row td.cell-it-inv,
        .ant-table-tbody tr.selected-row td.cell-it-inv,
        .ant-table-tbody tr:hover td.cell-it-inv {
            background: #ffff88 !important;
            background-color: #ffff88 !important;
            color: #000000 !important;
            border-left: 1px solid var(--border-table) !important;
        }
        #hdrTbody tr td.cell-it-inv .ant-tag,
        #hdrTbody tr:hover td.cell-it-inv .ant-tag,
        #hdrTbody tr.selected-row td.cell-it-inv .ant-tag,
        #hdrTbody tr.row-submitted-ceisa td.cell-it-inv .ant-tag {
            background: #fffb8f !important;
            color: #000000 !important;
            border-color: #d4b106 !important;
        }

        /* 3. Nomor urut jika sudah ada nomor daftar tapi belum masuk IT Inventory: MERAH TETAP MERAH (TIDAK BERUBAH WARNA) */
        #hdrTbody tr td.cell-no-it-inv,
        #hdrTbody tr:hover td.cell-no-it-inv,
        #hdrTbody tr.selected-row td.cell-no-it-inv,
        #hdrTbody tr.selected-row:hover td.cell-no-it-inv,
        #hdrTbody tr.row-submitted-ceisa td.cell-no-it-inv,
        #hdrTbody tr.row-submitted-ceisa:hover td.cell-no-it-inv,
        #hdrTbody tr.row-submitted-ceisa.selected-row td.cell-no-it-inv,
        .ant-table-tbody tr.selected-row td.cell-no-it-inv,
        .ant-table-tbody tr:hover td.cell-no-it-inv {
            background: #ff4d4f !important;
            background-color: #ff4d4f !important;
            color: #ffffff !important;
            text-align: center !important;
            border-left: 1px solid var(--border-table) !important;
        }

        /* Baris Terpilih (Active Row Selection) dengan Outline tegas */
        #hdrTbody tr.selected-row {
            outline: 2px solid #ff7a45 !important;
            outline-offset: -2px !important;
        }

        /* Tags / Badges */
        .ant-tag {
            box-sizing: border-box;
            margin: 0;
            padding: 0 5px;
            font-size: 8.5px;
            line-height: 15px;
            height: 16px;
            display: inline-block;
            border: 1px solid var(--border-input);
            border-radius: 2px;
            background: var(--bg-filter);
            white-space: nowrap;
            font-weight: 600;
        }
        .ant-tag-green { color: #52c41a; background: #f6ffed; border-color: #b7eb8f; }
        .ant-tag-gold { color: #fa8c16; background: #fff7e6; border-color: #ffd591; }
        .ant-tag-red { color: #f5222d; background: #fff1f0; border-color: #ffa39e; }
        .ant-tag-blue { color: #1890ff; background: #e6f7ff; border-color: #91d5ff; }
        html[data-theme="dark"] .ant-tag-green { color: #49aa19; background: #162312; border-color: #274916; }
        html[data-theme="dark"] .ant-tag-gold { color: #d87a16; background: #2b1d11; border-color: #442a11; }
        html[data-theme="dark"] .ant-tag-red { color: #a61d24; background: #2a1215; border-color: #431418; }
        html[data-theme="dark"] .ant-tag-blue { color: #177ddc; background: #111d2c; border-color: #15395b; }

        /* -------------------------------------------------------------
           DETAIL TABS (Matching editor.php)
           ------------------------------------------------------------- */
        .tab-bar {
            display: flex;
            gap: 4px;
            align-items: center;
        }
        .tab-btn {
            padding: 3px 10px;
            font-size: 10px;
            font-weight: 500;
            background: transparent;
            border: 1px solid transparent;
            border-radius: 3px;
            color: var(--text-muted);
            cursor: pointer;
            transition: all 0.2s;
            font-family: inherit;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .tab-btn:hover {
            color: var(--primary);
            background: rgba(24, 144, 255, 0.06);
        }
        .tab-btn.active {
            color: var(--primary);
            font-weight: 600;
            background: var(--bg-card);
            border-color: var(--border-card);
            border-bottom-color: var(--primary);
            border-bottom-width: 2px;
        }
        .tab-panel {
            display: none;
            height: 100%;
        }
        .tab-panel.active {
            display: flex;
            flex-direction: column;
        }

        /* Summary Footer Strip */
        .summary-strip {
            display: flex;
            justify-content: flex-end;
            gap: 16px;
            padding: 4px 10px;
            background: var(--table-head-bg);
            border-top: 1px solid var(--border-table);
            font-size: 9.5px;
            font-weight: 600;
            flex-shrink: 0;
        }
        .summary-item {
            display: flex;
            gap: 4px;
            align-items: center;
        }
        .summary-label {
            color: var(--text-muted);
        }
        .summary-val {
            color: var(--primary);
        }

        /* Modal Styles */
        .modal-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.45);
            display: none;
            justify-content: center;
            align-items: center;
            z-index: 2000;
            padding: 12px;
            backdrop-filter: blur(2px);
        }
        .modal {
            background: var(--bg-card);
            border: 1px solid var(--border-card);
            border-radius: 4px;
            width: 100%;
            max-width: 720px;
            max-height: 85vh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.15);
        }
        .modal-header {
            padding: 8px 12px;
            border-bottom: 1px solid var(--border-card);
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: var(--table-head-bg);
        }
        .modal-header h3 { font-size: 11.5px; color: var(--text-heading); font-weight: 600; }
        .modal-body {
            padding: 10px 12px;
            overflow-y: auto;
            flex: 1;
        }
        .modal-footer {
            padding: 6px 12px;
            border-top: 1px solid var(--border-card);
            display: flex;
            justify-content: flex-end;
            gap: 6px;
            background: var(--table-head-bg);
        }
        pre.code-view {
            background: #0b1120;
            border: 1px solid #1e293b;
            padding: 8px 10px;
            border-radius: 3px;
            color: #38bdf8;
            font-family: monospace;
            font-size: 10px;
            white-space: pre-wrap;
            word-break: break-all;
            max-height: 400px;
            overflow-y: auto;
        }

        /* Context Menu (DataWindow Style) */
        .context-menu {
            position: fixed;
            z-index: 99999;
            background: var(--bg-card);
            border: 1px solid var(--border-input);
            border-radius: 4px;
            box-shadow: 0 6px 16px rgba(0,0,0,0.18);
            min-width: 195px;
            padding: 4px 0;
            font-size: 11px;
            display: none;
        }
        .context-menu-item {
            padding: 6px 14px;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 8px;
            color: var(--text-main);
            transition: all .15s;
            user-select: none;
        }
        .context-menu-item:hover {
            background: #e6f7ff;
            color: #1890ff;
        }
        body[data-theme="dark"] .context-menu-item:hover {
            background: #111d2c;
            color: #177ddc;
        }
        .context-menu-divider {
            height: 1px;
            background: var(--border-table);
            margin: 4px 0;
        }
        .context-kbd {
            font-size: 9.5px;
            background: rgba(0, 0, 0, 0.06);
            padding: 1px 5px;
            border-radius: 3px;
            font-family: monospace;
            color: var(--text-muted);
            font-weight: 600;
            border: 1px solid rgba(0, 0, 0, 0.08);
            line-height: 1.2;
        }
        body[data-theme="dark"] .context-kbd {
            background: rgba(255, 255, 255, 0.08);
            border-color: rgba(255, 255, 255, 0.12);
            color: var(--text-muted);
        }

        /* ========================================================
           GLOBAL MODERN LOADER & PROGRESS ANIMATIONS
           ======================================================== */
        /* ========================================================
           GLOBAL ULTRA-MODERN CYBER LOADER & PIPELINE ANIMATIONS
           ======================================================== */
        .app-loader-container {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 24px 20px 20px 20px;
            text-align: center;
            position: relative;
        }

        .app-loader-icon-wrap {
            position: relative;
            width: 86px;
            height: 86px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 18px;
        }

        .app-loader-aura {
            position: absolute;
            inset: -12px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(24, 144, 255, 0.22) 0%, rgba(0, 210, 255, 0.08) 50%, transparent 70%);
            animation: app-aura-pulse 2.2s ease-in-out infinite;
            pointer-events: none;
        }

        .app-loader-aura.insw {
            background: radial-gradient(circle, rgba(114, 46, 209, 0.22) 0%, rgba(19, 194, 194, 0.08) 50%, transparent 70%);
        }

        .app-loader-orbit {
            position: absolute;
            inset: -4px;
            border-radius: 50%;
            border: 1.5px dashed rgba(24, 144, 255, 0.35);
            animation: app-orbit 14s linear infinite;
        }

        .app-loader-orbit.insw {
            border-color: rgba(114, 46, 209, 0.35);
        }

        .app-loader-spinner {
            position: absolute;
            inset: 0;
            border-radius: 50%;
            border: 3.5px solid transparent;
            border-top-color: #1890ff;
            border-right-color: #00d2ff;
            animation: app-spin 0.9s cubic-bezier(0.45, 0.05, 0.55, 0.95) infinite;
            box-sizing: border-box;
            filter: drop-shadow(0 0 6px rgba(24, 144, 255, 0.4));
        }

        .app-loader-spinner.insw {
            border-top-color: #722ed1;
            border-right-color: #13c2c2;
            filter: drop-shadow(0 0 6px rgba(114, 46, 209, 0.4));
        }

        .app-loader-spinner.itinv {
            border-top-color: #52c41a;
            border-right-color: #faad14;
        }

        .app-loader-spinner-inner {
            position: absolute;
            inset: 7px;
            border-radius: 50%;
            border: 2.5px solid transparent;
            border-bottom-color: #52c41a;
            border-left-color: #13c2c2;
            animation: app-spin-reverse 1.3s cubic-bezier(0.45, 0.05, 0.55, 0.95) infinite;
            box-sizing: border-box;
        }

        .app-loader-spinner-inner.insw {
            border-bottom-color: #eb2f96;
            border-left-color: #722ed1;
        }

        .app-loader-center-disc {
            position: relative;
            width: 52px;
            height: 52px;
            border-radius: 50%;
            background: radial-gradient(circle at 30% 30%, #ffffff, #e6f7ff);
            box-shadow: 0 4px 14px rgba(24, 144, 255, 0.18), inset 0 1px 2px rgba(255, 255, 255, 0.9);
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 2;
        }

        html[data-theme="dark"] .app-loader-center-disc {
            background: radial-gradient(circle at 30% 30%, #1f2a37, #111827);
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.4), inset 0 1px 1px rgba(255, 255, 255, 0.1);
        }

        .app-loader-center-icon {
            font-size: 24px;
            color: #1890ff;
            animation: app-rocket-float 2s ease-in-out infinite;
            display: inline-block;
            filter: drop-shadow(0 2px 8px rgba(24, 144, 255, 0.4));
        }

        @keyframes app-spin {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }

        @keyframes app-spin-reverse {
            from { transform: rotate(360deg); }
            to { transform: rotate(0deg); }
        }

        @keyframes app-orbit {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }

        @keyframes app-aura-pulse {
            0%, 100% { transform: scale(0.95); opacity: 0.6; }
            50% { transform: scale(1.15); opacity: 1; }
        }

        @keyframes app-rocket-float {
            0%, 100% { transform: translateY(0) rotate(-4deg); }
            50% { transform: translateY(-4px) rotate(4deg); }
        }

        .app-loader-title {
            font-size: 16px;
            font-weight: 700;
            color: var(--text-heading, #1f1f1f);
            margin-bottom: 8px;
            letter-spacing: -0.3px;
        }

        .app-loader-desc {
            font-size: 12px;
            color: var(--text-muted, #595959);
            max-width: 480px;
            line-height: 1.5;
            margin-bottom: 16px;
            min-height: 20px;
            transition: all 0.3s ease;
        }

        /* Modern Document Meta Card */
        .app-loader-doc-card {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 5px 14px;
            background: rgba(24, 144, 255, 0.06);
            border: 1px solid rgba(24, 144, 255, 0.22);
            border-radius: 20px;
            margin-bottom: 16px;
            font-size: 11.5px;
        }

        html[data-theme="dark"] .app-loader-doc-card {
            background: rgba(24, 144, 255, 0.12);
            border-color: rgba(24, 144, 255, 0.3);
        }

        .app-loader-doc-card .meta-bc {
            background: #1890ff;
            color: #ffffff;
            font-weight: 700;
            font-size: 10px;
            padding: 1px 7px;
            border-radius: 10px;
            letter-spacing: 0.3px;
        }

        .app-loader-doc-card .meta-bc.insw {
            background: #722ed1;
        }

        .app-loader-doc-card .meta-aju {
            font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
            font-weight: 600;
            color: var(--text-heading, #1f1f1f);
            letter-spacing: 0.5px;
        }

        /* 3-Step Live Pipeline Visualizer */
        .app-pipeline-container {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            margin-bottom: 16px;
            max-width: 440px;
            width: 100%;
        }

        .app-pipeline-step {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 4px;
            opacity: 0.45;
            transition: all 0.4s ease;
            flex: 1;
        }

        .app-pipeline-step.active {
            opacity: 1;
            transform: scale(1.04);
        }

        .app-pipeline-step.done {
            opacity: 0.95;
        }

        .pipeline-circle {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            background: var(--bg-card, #ffffff);
            border: 2px solid #d9d9d9;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 13px;
            color: #8c8c8c;
            transition: all 0.4s ease;
        }

        .app-pipeline-step.active .pipeline-circle {
            border-color: #1890ff;
            color: #1890ff;
            box-shadow: 0 0 12px rgba(24, 144, 255, 0.45);
            background: rgba(24, 144, 255, 0.08);
            animation: pulse-ring 1.8s infinite;
        }

        .app-pipeline-step.done .pipeline-circle {
            border-color: #52c41a;
            background: #52c41a;
            color: #ffffff;
        }

        .pipeline-label {
            font-size: 10px;
            font-weight: 600;
            color: var(--text-muted, #8c8c8c);
            white-space: nowrap;
        }

        .app-pipeline-step.active .pipeline-label {
            color: #1890ff;
            font-weight: 700;
        }

        .app-pipeline-step.done .pipeline-label {
            color: #52c41a;
        }

        .app-pipeline-line {
            flex: 1;
            height: 2.5px;
            background: rgba(0, 0, 0, 0.08);
            border-radius: 2px;
            position: relative;
            overflow: hidden;
            margin-bottom: 14px;
        }

        html[data-theme="dark"] .app-pipeline-line {
            background: rgba(255, 255, 255, 0.12);
        }

        .app-pipeline-line .line-flow {
            position: absolute;
            top: 0;
            left: 0;
            height: 100%;
            width: 0%;
            background: linear-gradient(90deg, #1890ff, #52c41a);
            transition: width 0.6s ease;
        }

        .app-pipeline-line.active .line-flow {
            width: 100%;
        }

        @keyframes pulse-ring {
            0%, 100% { box-shadow: 0 0 0 0 rgba(24, 144, 255, 0.5); }
            50% { box-shadow: 0 0 0 6px rgba(24, 144, 255, 0); }
        }

        /* Glowing Progress Track */
        .app-loader-progress-track {
            width: 100%;
            max-width: 380px;
            height: 6px;
            background: rgba(0, 0, 0, 0.06);
            border-radius: 999px;
            overflow: hidden;
            position: relative;
            margin-bottom: 14px;
            box-shadow: inset 0 1px 2px rgba(0,0,0,0.06);
        }

        html[data-theme="dark"] .app-loader-progress-track {
            background: rgba(255, 255, 255, 0.1);
        }

        .app-loader-progress-bar {
            position: absolute;
            top: 0;
            left: 0;
            bottom: 0;
            width: 50%;
            background: linear-gradient(90deg, #1890ff 0%, #00d2ff 40%, #52c41a 80%, #1890ff 100%);
            background-size: 200% 100%;
            border-radius: 999px;
            animation: app-bar-indeterminate 1.4s ease-in-out infinite;
            box-shadow: 0 0 10px rgba(0, 210, 255, 0.5);
        }

        .app-loader-progress-bar.insw {
            background: linear-gradient(90deg, #722ed1 0%, #13c2c2 40%, #52c41a 80%, #722ed1 100%);
            background-size: 200% 100%;
            box-shadow: 0 0 10px rgba(114, 46, 209, 0.5);
        }

        @keyframes app-bar-indeterminate {
            0% { left: -50%; }
            50% { left: 40%; }
            100% { left: 100%; }
        }

        /* Live Cyber Timer Badge */
        .app-loader-cyber-timer {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 4px 12px;
            border-radius: 20px;
            background: rgba(0, 0, 0, 0.04);
            border: 1px solid rgba(0, 0, 0, 0.06);
            font-size: 11px;
            color: var(--text-muted, #8c8c8c);
        }

        html[data-theme="dark"] .app-loader-cyber-timer {
            background: rgba(255, 255, 255, 0.06);
            border-color: rgba(255, 255, 255, 0.1);
        }

        .live-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #52c41a;
            box-shadow: 0 0 8px #52c41a;
            animation: live-blink 1.2s ease-in-out infinite;
        }

        @keyframes live-blink {
            0%, 100% { opacity: 1; transform: scale(1); }
            50% { opacity: 0.3; transform: scale(0.7); }
        }

        /* Universal Spinner */
        .spinner, .app-spinner-sm {
            display: inline-block;
            width: 14px;
            height: 14px;
            border: 2px solid rgba(24, 144, 255, 0.25);
            border-radius: 50%;
            border-top-color: #1890ff;
            animation: app-spin 0.75s linear infinite;
            vertical-align: middle;
            box-sizing: border-box;
        }
        .ant-btn-primary .spinner, .btn-primary .spinner {
            border-color: rgba(255, 255, 255, 0.35);
            border-top-color: #ffffff;
        }

        /* -------------------------------------------------------------
           FLOATING WIDGET REKAP DOKUMEN (PowerBuilder Style)
           ------------------------------------------------------------- */
        .rekap-doc-popup {
            position: fixed;
            top: 90px;
            left: 420px;
            width: 205px;
            background: var(--bg-card, #ffffff);
            border: 1px solid #91d5ff;
            border-radius: 6px;
            box-shadow: 0 8px 30px rgba(0, 0, 0, 0.32);
            z-index: 999999;
            overflow: hidden;
            user-select: none;
            font-family: inherit;
            animation: rekapDocFadeIn 0.15s ease-out;
        }

        @keyframes rekapDocFadeIn {
            from { opacity: 0; transform: translateY(-6px); }
            to { opacity: 1; transform: translateY(0); }
        }

        html[data-theme="dark"] .rekap-doc-popup {
            background: #1f1f1f;
            border-color: #177ddc;
            box-shadow: 0 4px 18px rgba(0, 0, 0, 0.6);
        }

        .rekap-doc-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 6px 10px;
            background: #e6f7ff;
            border-bottom: 1px solid #bae7ff;
            cursor: move;
        }

        html[data-theme="dark"] .rekap-doc-header {
            background: #111d2c;
            border-bottom-color: #177ddc;
        }

        .rekap-doc-title {
            font-size: 12px;
            font-weight: 700;
            color: #003a8c;
            display: flex;
            align-items: center;
            gap: 5px;
        }

        html[data-theme="dark"] .rekap-doc-title {
            color: #69c0ff;
        }

        .rekap-doc-close {
            background: transparent;
            border: none;
            font-size: 13px;
            line-height: 1;
            color: #595959;
            cursor: pointer;
            padding: 2px 4px;
            border-radius: 3px;
            transition: all 0.2s;
        }

        .rekap-doc-close:hover {
            background: #ff4d4f;
            color: #ffffff;
        }

        .rekap-doc-body {
            max-height: 290px;
            overflow-y: auto;
            overflow-x: hidden;
        }

        .rekap-doc-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12px;
        }

        .rekap-doc-table thead th {
            background: #bae7ff;
            color: #003a8c;
            font-weight: 700;
            padding: 5px 8px;
            border: 1px solid #91d5ff;
            font-size: 12px;
        }

        html[data-theme="dark"] .rekap-doc-table thead th {
            background: #177ddc;
            color: #ffffff;
            border-color: #0958d9;
        }

        .rekap-doc-table tbody tr {
            cursor: pointer;
            transition: background 0.15s ease;
            border-bottom: 1px solid var(--border-color, #f0f0f0);
        }

        .rekap-doc-table tbody tr:hover {
            background: #e6f7ff !important;
        }

        html[data-theme="dark"] .rekap-doc-table tbody tr:hover {
            background: #112a45 !important;
        }

        .rekap-doc-table tbody tr.active-rekap-row {
            background: #fffb8f !important;
            font-weight: 700;
        }

        html[data-theme="dark"] .rekap-doc-table tbody tr.active-rekap-row {
            background: #433800 !important;
            color: #ffec3d;
        }

        .rekap-doc-table tbody td {
            padding: 5px 10px;
            border-right: 1px solid var(--border-color, #f0f0f0);
            color: var(--text-heading, #262626);
        }

        .rekap-doc-footer {
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 7px 10px;
            background: var(--bg-card, #ffffff);
            border-top: 1px solid var(--border-color, #f0f0f0);
        }

        html[data-theme="dark"] .rekap-doc-footer {
            background: #1f1f1f;
            border-top-color: #303030;
        }

        .rekap-doc-total-badge {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            min-width: 82px;
            padding: 3px 14px;
            background: #fffb8f;
            border: 1px solid #1890ff;
            border-radius: 4px;
            font-size: 12.5px;
            font-weight: 700;
            color: #262626;
            cursor: pointer;
            box-shadow: 0 1px 3px rgba(0,0,0,0.08);
            transition: all 0.2s ease;
        }

        .rekap-doc-total-badge:hover {
            background: #fff566;
            border-color: #096dd9;
            box-shadow: 0 2px 8px rgba(24, 144, 255, 0.25);
            transform: scale(1.03);
        }

        html[data-theme="dark"] .rekap-doc-total-badge {
            background: #faad14;
            color: #141414;
            border-color: #fa8c16;
        }

        .btn-rekap-active {
            border-color: #1890ff !important;
            color: #1890ff !important;
            background: #e6f7ff !important;
            box-shadow: 0 0 0 2px rgba(24, 144, 255, 0.2) !important;
        }

        html[data-theme="dark"] .btn-rekap-active {
            background: #111d2c !important;
            color: #69c0ff !important;
        }
    </style>
</head>
<body data-theme="<?= htmlspecialchars($themeParam) ?>">

    <div class="split-container" id="splitContainer">

        <!-- PANE TOP: DAFTAR DOKUMEN HEADER (MASTER GRID) -->
        <div class="split-pane-top" id="topPane">
            <div class="ant-card" style="height:100%; display:flex; flex-direction:column; margin-bottom:0;">
                <!-- Card Header with All Toolbar Buttons -->
                <div class="ant-card-head">
                    <div class="ant-card-head-title">
                        <span>&#128203;</span>
                        <span>Data Host to Host</span>
                        <div class="kpi-chip">
                            <span class="kpi-label">Total:</span>
                            <strong class="kpi-val" id="kpiTotal">0</strong>
                        </div>
                        <div class="kpi-chip">
                            <span class="kpi-label">Belum Kirim:</span>
                            <strong class="kpi-val" style="color:#fa8c16;" id="kpiUnposted">0</strong>
                        </div>
                        <div class="kpi-chip">
                            <span class="kpi-label">Sudah Kirim:</span>
                            <strong class="kpi-val" style="color:#52c41a;" id="kpiPosted">0</strong>
                        </div>
                        <button type="button" class="btn-beluminv" id="chipBelumItInv" onclick="filterBelumItInv()" style="display:none; align-items:center; gap:5px; background:#ff4d4f; color:#ffffff; border:none; padding:3px 10px; border-radius:3px; font-weight:700; font-size:11px; cursor:pointer;" title="Klik untuk menampilkan dokumen yang belum masuk IT Inventory">
                            &#9888;&#65039; <span id="cntBelumItInv">0</span> Dok Belum Masuk IT Inv !
                        </button>
                    </div>
                    <div class="ant-card-head-actions">
                        <button type="button" class="ant-btn ant-btn-primary" onclick="transferActiveAju()" title="Transfer Dokumen ke Portal CEISA 4.0">
                            <span>&#128640; Transfer CEISA</span>
                        </button>
                        <!-- Sementara di-hide karena API pembuatan dokumen INSW belum tersedia -->
                        <button type="button" class="ant-btn ant-btn-insw" id="btnPostingInsw" onclick="postInswActiveAju()" title="Posting / Transfer Dokumen ke Portal INSW (PPKEK 613/611/612 & FTZ)" style="display:none !important;">
                            <span>🌐 Posting INSW</span>
                        </button>
                        <button type="button" class="ant-btn ant-btn-success" onclick="postItInventoryActiveAju()" title="Posting Dokumen ke IT Inventory<?= $isAdmin ? ' (bc_1ab2)' : '' ?>">
                            <span>&#128229; Posting IT Inventory</span>
                        </button>
                        <button type="button" class="ant-btn ant-btn-warning" onclick="unpostItInventoryActiveAju()" title="Batalkan Posting IT Inventory untuk Membuka Kunci Edit">
                            <span>&#128228; Unposting</span>
                        </button>
                        
                        <button type="button" class="ant-btn ant-btn-new-aju" onclick="openEditorForm()" title="Buka Form Entri AJU Baru">
                            <i class="fa-solid fa-circle-plus" style="margin-right:4px; font-size:11.5px; color:#ffe58f;"></i>
                            <span>Entri AJU Baru</span>
                        </button>
                        <button type="button" class="ant-btn" id="btnValidasiPlant" onclick="openValidasiPlantModal()" title="Cek & Validasi Dokumen Salah Lokasi Plant">
                            <span>🏢 Validasi Plant</span>
                            <span class="badge-count" id="badgePlantMismatch" style="display:none; background:#ff4d4f; color:#fff; border-radius:10px; padding:1px 6px; font-size:10px; margin-left:4px; font-weight:700;">0</span>
                        </button>
                        <button type="button" class="ant-btn" id="btnRekapDokumen" onclick="toggleRekapDokumen()" title="Tampilkan Rekapitulasi Dokumen">
                            <span>📊 Rekap Dokumen</span>
                        </button>
                        <button type="button" class="ant-btn" onclick="loadList()" title="Muat Ulang Data">
                            <span>&#128259; Muat Ulang</span>
                        </button>
                        <button type="button" class="ant-btn" id="btnMaxTop" onclick="toggleMaximizePane('top')" title="Perbesar / Maximize Grid Dokumen (Layar Penuh)">
                            <i class="fa-solid fa-expand" id="iconMaxTop"></i> <span id="textMaxTop">Maximize</span>
                        </button>
                    </div>
                </div>

                <!-- Card Body -->
                <div class="ant-card-body" style="flex:1; display:flex; flex-direction:column; min-height:0; overflow:hidden; position:relative;">

                    <!-- Filter Bar -->
                    <div class="filter-panel">
                        <div class="filter-col">
                            <label>Dokumen BC</label>
                            <select id="filterBc" class="filter-control" onchange="onFilterBcChange(this.value)">
                                <option value="">Semua Dokumen</option>
                                <optgroup label="── PEMASUKAN (INBOUND) ──">
                                    <?php if (isDocPermitted('16')): ?><option value="16">BC 1.6 — Pemasukan ke PLB</option><?php endif; ?>
                                    <?php if (isDocPermitted('20')): ?><option value="20">BC 2.0 — Impor Non-Fasilitas (PIB)</option><?php endif; ?>
                                    <?php if (isDocPermitted('23')): ?><option value="23">BC 2.3 — Impor ke Kawasan Berikat (TPB)</option><?php endif; ?>
                                    <?php if (isDocPermitted('262')): ?><option value="262">BC 2.6.2 — Pemasukan Subcon Kembali</option><?php endif; ?>
                                    <?php if (isDocPermitted('27IN')): ?><option value="27IN">BC 2.7 IN — Pemasukan dari TPB Lain</option><?php endif; ?>
                                    <?php if (isDocPermitted('28')): ?><option value="28">BC 2.8 — Impor dari PLB</option><?php endif; ?>
                                    <?php if (isDocPermitted('40')): ?><option value="40">BC 4.0 — Pemasukan dari Lokal ke TPB</option><?php endif; ?>
                                    <?php if (isDocPermitted('611')): ?><option value="611">PPKEK 6.1.1 — Pemasukan ke KEK dari Luar Negeri</option><?php endif; ?>
                                    <?php if (isDocPermitted('613')): ?><option value="613">PPKEK 6.1.3 — Pemasukan ke KEK dari Lokal</option><?php endif; ?>
                                </optgroup>
                                <optgroup label="── PENGELUARAN (OUTBOUND) ──">
                                    <?php if (isDocPermitted('25')): ?><option value="25">BC 2.5 — Pengeluaran ke Lokal (Asal Impor / BC 2.3)</option><?php endif; ?>
                                    <?php if (isDocPermitted('261')): ?><option value="261">BC 2.6.1 — Pengeluaran Subcon</option><?php endif; ?>
                                    <?php if (isDocPermitted('27')): ?><option value="27">BC 2.7 — Pengeluaran ke TPB Lain</option><?php endif; ?>
                                    <?php if (isDocPermitted('30')): ?><option value="30">BC 3.0 — Ekspor Barang (PEB)</option><?php endif; ?>
                                    <?php if (isDocPermitted('33')): ?><option value="33">BC 3.3 — Ekspor dari PLB</option><?php endif; ?>
                                    <?php if (isDocPermitted('331')): ?><option value="331">BC 3.3.1 — P3BET PLB</option><?php endif; ?>
                                    <?php if (isDocPermitted('41')): ?><option value="41">BC 4.1 — Pengeluaran ke Lokal (Asal Lokal / BC 4.0)</option><?php endif; ?>
                                    <?php if (isDocPermitted('631')): ?><option value="631">PPKEK 6.3.1 — Pengeluaran dari KEK ke Luar Negeri</option><?php endif; ?>
                                </optgroup>
                                <?php if (empty($companyAllowedDocs) && !empty($sessionCmpId)): ?>
                                    <option value="" disabled>(Tidak ada dokumen pabean aktif)</option>
                                <?php endif; ?>
                            </select>
                        </div>

                        <div class="filter-col">
                            <label>Status Posting / IT Inv</label>
                            <select id="filterStatus" class="filter-control" onchange="loadList()">
                                <option value="" selected>Semua Status</option>
                                <option value="unposted">Belum Diposting (Siap Kirim)</option>
                                <option value="posted">Sudah Diposting H2H</option>
                                <option value="it_inv">Sudah Masuk IT Inventory</option>
                                <option value="not_it_inv">Belum Masuk IT Inventory</option>
                                <option value="salah_lokasi">⚠️ Salah Lokasi Plant</option>
                            </select>
                        </div>

                        <div class="filter-col">
                            <label>Periode (Bulan)</label>
                            <input type="month" id="filterPeriode" class="filter-control" value="<?= date('Y-m') ?>" onchange="onPeriodChange(this.value)">
                        </div>

                        <div class="filter-col">
                            <div style="display:flex; justify-content:space-between; align-items:center; gap:6px;">
                                <label>Rentang Tanggal</label>
                                <div class="quick-date-group">
                                    <button type="button" class="btn-quick-date" id="btnQuickToday" onclick="setQuickDate('today')" title="Hanya tampilkan dokumen hari ini">Hari Ini</button>
                                    <button type="button" class="btn-quick-date active" id="btnQuick3Days" onclick="setQuickDate('3days')" title="Tampilkan dokumen 3 hari terakhir (Cepat & Stabil)">3 Hari</button>
                                    <button type="button" class="btn-quick-date" id="btnQuick7Days" onclick="setQuickDate('7days')" title="Tampilkan dokumen 7 hari (1 minggu terakhir)">7 Hari</button>
                                    <button type="button" class="btn-quick-date" id="btnQuickMonth" onclick="setQuickDate('month')" title="Tampilkan seluruh dokumen bulan ini">Bulan Ini</button>
                                </div>
                            </div>
                            <div style="display:flex; align-items:center; gap:3px;">
                                <input type="date" id="filterTgl1" class="filter-control" value="<?= date('Y-m-d', strtotime('-3 days')) ?>">
                                <span style="color:var(--text-muted); font-size:9px;">~</span>
                                <input type="date" id="filterTgl2" class="filter-control" value="<?= date('Y-m-d') ?>">
                            </div>
                        </div>

                        <div class="filter-col" style="flex:1; min-width:180px;">
                            <label>Pencarian Global</label>
                            <input type="text" id="filterSearch" class="filter-control" placeholder="Cari No. AJU, Perusahaan, No. Daftar, Invoice..." onkeyup="if(event.key==='Enter') loadList()">
                        </div>

                        <input type="hidden" id="filterCmp" value="<?= htmlspecialchars($sessionCmpId) ?>">

                        <div>
                            <button type="button" class="ant-btn ant-btn-primary ant-btn-sm" onclick="loadList()">Cari</button>
                            <button type="button" class="ant-btn ant-btn-sm" onclick="resetFilters()">Reset</button>
                        </div>
                    </div>

                    <!-- Master Grid Table (Daftar Dokumen Header) -->
                    <div class="ant-table-wrapper" style="flex:1; min-height:0; display:flex; flex-direction:column;">
                        <div class="table-scroll" id="masterTableScroll">
                            <table class="ant-table excel-grid" id="hdrTable" style="table-layout: fixed !important; width: 100%; min-width: 1420px;">
                                <colgroup>
                                    <col style="width: 38px;">
                                    <col style="width: 65px;">
                                    <col style="width: 220px;">
                                    <col style="width: 85px;">
                                    <col style="width: 85px;">
                                    <col style="width: 85px;">
                                    <col style="width: 250px;">
                                    <col style="width: 125px;">
                                    <col style="width: 55px;">
                                    <col style="width: 65px;">
                                    <col style="width: 95px;">
                                    <col style="width: 150px;">
                                    <col style="width: 105px;">
                                </colgroup>
                                <thead class="ant-table-thead">
                                    <tr>
                                        <th style="width: 38px; text-align:center;">#</th>
                                        <th style="width: 65px; text-align:center;">Dokumen</th>
                                        <th style="width: 220px;">Nomor Pengajuan (AJU)</th>
                                        <th style="width: 85px; text-align:center;">Tgl AJU</th>
                                        <th style="width: 85px; text-align:center;">No. Daftar</th>
                                        <th style="width: 85px; text-align:center;">Tgl Daftar</th>
                                        <th style="width: 250px;">Buyer / Supplier</th>
                                        <th style="width: 125px;">Invoice</th>
                                        <th style="width: 55px; text-align:center;">Valuta</th>
                                        <th style="width: 65px; text-align:right;">Jml Brg</th>
                                        <th style="width: 95px; text-align:right;">Bruto (kg)</th>
                                        <th style="width: 150px;">SPPB</th>
                                        <th style="width: 105px; text-align:center;">Status</th>
                                    </tr>
                                </thead>
                                <tbody id="hdrTbody" class="ant-table-tbody">
                                    <tr><td colspan="13" style="text-align:center; padding: 20px; color:var(--text-muted);">Memuat data dokumen...</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- SPLITBAR (RESIZABLE HORIZONTAL DIVIDER) -->
        <div class="split-divider" id="splitbar" title="Tarik untuk mengubah ukuran tampilan, double-click untuk toggle maximize">
            <button type="button" class="split-btn-collapse" onclick="event.stopPropagation(); toggleMaximizePane('top');" title="Maximize Grid Master (Atas)">&#x25BC; Maximize Grid</button>
            <div class="split-handle"></div>
            <button type="button" class="split-btn-collapse" onclick="event.stopPropagation(); toggleMaximizePane('bottom');" title="Maximize Grid Detail (Bawah)">&#x25B2; Detail</button>
        </div>

        <!-- PANE BOTTOM: TAB DETAIL DOKUMEN (BARANG, DOKUMEN, STATUS, RESPON) -->
        <div class="split-pane-bottom" id="bottomPane">
            <div class="ant-card" style="height:100%; display:flex; flex-direction:column; margin-bottom:0;">
                <!-- Card Header: Active Document Title & Tab Switcher -->
                <div class="ant-card-head">
                    <div class="ant-card-head-title">
                        <span style="font-size:10px; color:var(--text-muted); font-weight:400;">Dokumen Terpilih:</span>
                        <span id="detailAjuTitle" style="color:var(--primary); font-weight:700;">-</span>
                    </div>
                    <div style="display:flex; align-items:center; gap:6px;">
                        <div class="tab-bar">
                            <button type="button" class="tab-btn active" data-tab="barang" onclick="switchDetailTab('barang')">
                                <span>&#128230; Data Barang</span>
                                <span class="ant-tag" id="cnt-barang" style="margin-left:2px;">0</span>
                            </button>
                            <button type="button" class="tab-btn" data-tab="dokumen" onclick="switchDetailTab('dokumen')">
                                <span>&#128196; Dokumen</span>
                                <span class="ant-tag" id="cnt-dokumen" style="margin-left:2px;">0</span>
                            </button>
                            <button type="button" class="tab-btn" data-tab="status" onclick="switchDetailTab('status')">
                                <span>&#8505;&#65039; Status</span>
                                <span class="ant-tag" id="cnt-status" style="margin-left:2px;">0</span>
                            </button>
                            <button type="button" class="tab-btn" data-tab="respon" onclick="switchDetailTab('respon')">
                                <span>&#128172; Respon</span>
                                <span class="ant-tag" id="cnt-respon" style="margin-left:2px;">0</span>
                            </button>
                        </div>
                        <button type="button" class="ant-btn ant-btn-sm" id="btnMaxBottom" onclick="toggleMaximizePane('bottom')" title="Perbesar / Maximize Grid Detail (Layar Penuh)">
                            <i class="fa-solid fa-expand" id="iconMaxBottom"></i> <span id="textMaxBottom">Maximize Detail</span>
                        </button>
                    </div>
                </div>

                <!-- Card Body: Tab Content Panels -->
                <div class="ant-card-body" style="flex:1; display:flex; flex-direction:column; min-height:0; overflow:hidden;">
                    <!-- 1. TAB PANEL: BARANG -->
                    <div class="tab-panel active" id="panel-barang">
                        <div class="ant-table-wrapper" style="flex:1; min-height:0; display:flex; flex-direction:column;">
                            <div class="detail-scroll">
                                <table class="ant-table excel-grid" id="dtlTableBarang" style="table-layout: fixed !important; width: 100%; min-width: 950px;">
                                    <colgroup>
                                        <col style="width: 35px;">
                                        <col style="width: 120px;">
                                        <col style="width: 250px;">
                                        <col style="width: 90px;">
                                        <col style="width: 55px;">
                                        <col style="width: 110px;">
                                        <col style="width: 110px;">
                                        <col style="width: 90px;">
                                        <col style="width: 90px;">
                                    </colgroup>
                                    <thead class="ant-table-thead">
                                        <tr>
                                            <th style="width: 35px; text-align:center;">#</th>
                                            <th style="width: 120px;">Kode Barang</th>
                                            <th style="width: 250px;">Uraian Barang</th>
                                            <th style="width: 90px; text-align:right;">Jumlah</th>
                                            <th style="width: 55px; text-align:center;">Satuan</th>
                                            <th style="width: 110px;">Klasifikasi</th>
                                            <th style="width: 110px; text-align:right;">Harga Penyerahan</th>
                                            <th style="width: 90px; text-align:right;">CIF</th>
                                            <th style="width: 90px; text-align:right;">Netto (kg)</th>
                                        </tr>
                                    </thead>
                                    <tbody id="dtlTbodyBarang">
                                        <tr><td colspan="9" style="text-align:center; padding: 16px; color:var(--text-muted);">Pilih salah satu dokumen di atas untuk melihat detail barang.</td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <div class="summary-strip" id="summaryBarang">
                                <div class="summary-item"><span class="summary-label">Total Jumlah:</span> <span class="summary-val" id="sumJml">0.00</span></div>
                                <div class="summary-item"><span class="summary-label">Total Penyerahan:</span> <span class="summary-val" id="sumPenyerahan">0.00</span></div>
                                <div class="summary-item"><span class="summary-label">Total CIF:</span> <span class="summary-val" id="sumCif">0.00</span></div>
                                <div class="summary-item"><span class="summary-label">Total Netto:</span> <span class="summary-val" id="sumNetto">0.0000 kg</span></div>
                            </div>
                        </div>
                    </div>

                    <!-- 2. TAB PANEL: DOKUMEN -->
                    <div class="tab-panel" id="panel-dokumen">
                        <div class="ant-table-wrapper" style="flex:1; min-height:0; display:flex; flex-direction:column;">
                            <div class="detail-scroll">
                                <table class="ant-table excel-grid" id="dtlTableDokumen" style="table-layout: fixed !important; width: 100%; min-width: 650px;">
                                    <colgroup>
                                        <col style="width: 35px;">
                                        <col style="width: 100px;">
                                        <col style="width: 220px;">
                                        <col style="width: 180px;">
                                        <col style="width: 115px;">
                                    </colgroup>
                                    <thead class="ant-table-thead">
                                        <tr>
                                            <th style="width: 35px; text-align:center;">#</th>
                                            <th style="width: 100px;">Kode Dokumen</th>
                                            <th style="width: 220px;">Nama Dokumen</th>
                                            <th style="width: 180px;">Nomor Dokumen</th>
                                            <th style="width: 115px; text-align:center;">Tanggal Dokumen</th>
                                        </tr>
                                    </thead>
                                    <tbody id="dtlTbodyDokumen">
                                        <tr><td colspan="5" style="text-align:center; padding: 16px; color:var(--text-muted);">-</td></tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <!-- 3. TAB PANEL: STATUS -->
                    <div class="tab-panel" id="panel-status">
                        <div class="ant-table-wrapper" style="flex:1; min-height:0; display:flex; flex-direction:column;">
                            <div class="detail-scroll">
                                <table class="ant-table excel-grid" id="dtlTableStatus" style="table-layout: fixed !important; width: 100%; min-width: 890px;">
                                    <colgroup>
                                        <col style="width: 70px;">
                                        <col style="width: 220px;">
                                        <col style="width: 130px;">
                                        <col style="width: 90px;">
                                        <col style="width: 130px;">
                                        <col style="width: 250px;">
                                    </colgroup>
                                    <thead class="ant-table-thead">
                                        <tr>
                                            <th style="width: 70px; text-align:center;">Kode BC</th>
                                            <th style="width: 220px;">Nomor Pengajuan (AJU)</th>
                                            <th style="width: 130px; text-align:center;">No. / Tgl Daftar</th>
                                            <th style="width: 90px; text-align:center;">Kode Proses</th>
                                            <th style="width: 130px; text-align:center;">Waktu Status</th>
                                            <th style="width: 250px;">Keterangan Status Proses</th>
                                        </tr>
                                    </thead>
                                    <tbody id="dtlTbodyStatus">
                                        <tr><td colspan="6" style="text-align:center; padding: 16px; color:var(--text-muted);">-</td></tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <!-- 4. TAB PANEL: RESPON -->
                    <div class="tab-panel" id="panel-respon">
                        <div class="ant-table-wrapper" style="flex:1; min-height:0; display:flex; flex-direction:column;">
                            <div class="detail-scroll">
                                <table class="ant-table excel-grid" id="dtlTableRespon" style="table-layout: fixed !important; width: 100%; min-width: 970px;">
                                    <colgroup>
                                        <col style="width: 220px;">
                                        <col style="width: 130px;">
                                        <col style="width: 90px;">
                                        <col style="width: 150px;">
                                        <col style="width: 130px;">
                                        <col style="width: 250px;">
                                    </colgroup>
                                    <thead class="ant-table-thead">
                                        <tr>
                                            <th style="width: 220px;">Nomor Pengajuan (AJU)</th>
                                            <th style="width: 130px; text-align:center;">No. / Tgl Daftar</th>
                                            <th style="width: 90px; text-align:center;">Kode Respon</th>
                                            <th style="width: 150px;">Nomor Respon</th>
                                            <th style="width: 130px; text-align:center;">Tanggal Respon</th>
                                            <th style="width: 250px;">Pesan / Respon Bea Cukai</th>
                                        </tr>
                                    </thead>
                                    <tbody id="dtlTbodyRespon">
                                        <tr><td colspan="6" style="text-align:center; padding: 16px; color:var(--text-muted);">-</td></tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

    </div>

    <!-- FLOATING WIDGET REKAP DOKUMEN (Always on Top / Most Paling Atas) -->
    <div id="rekapDokumenWidget" class="rekap-doc-popup" style="display:none;">
        <div class="rekap-doc-header" id="rekapDocHeader" title="Klik & seret untuk memindahkan posisi widget">
            <div class="rekap-doc-title">
                <i class="fa-solid fa-file-lines text-primary me-1"></i> Rekap Dokumen
            </div>
            <button type="button" class="rekap-doc-close" onclick="toggleRekapDokumen(false)" title="Tutup Rekap">✕</button>
        </div>
        <div class="rekap-doc-body">
            <table class="rekap-doc-table">
                <thead>
                    <tr>
                        <th style="width:50%; text-align:center;">BC</th>
                        <th style="width:50%; text-align:center;">Jml</th>
                    </tr>
                </thead>
                <tbody id="rekapDocTbody">
                    <tr>
                        <td colspan="2" style="text-align:center; padding:12px; color:var(--text-muted); font-size:11px;">
                            Memuat rekap...
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div class="rekap-doc-footer">
            <button type="button" class="rekap-doc-total-badge" id="rekapDocTotalBtn" onclick="filterByRekapDoc('')" title="Klik untuk menampilkan Semua Dokumen (Reset Filter)">
                <span id="rekapDocTotalNum">0</span>
            </button>
        </div>
    </div>

    <!-- MODAL 1: COPY AJU (DEDICATED) -->
    <div class="modal-overlay" id="modalCopyAju">
        <div class="modal" style="max-width: 480px;">
            <div class="modal-header">
                <h3>&#128203; Copy Dokumen Pabean (Salin AJU)</h3>
                <button type="button" class="ant-btn ant-btn-sm" onclick="closeModal('modalCopyAju')">&times;</button>
            </div>
            <div class="modal-body">
                <div style="display:flex; flex-direction:column; gap:8px;">
                    <div style="background:var(--bg-filter); padding:8px; border-radius:3px; border:1px solid var(--border-card);">
                        <span style="color:var(--text-muted); font-size:9.5px;">Fitur ini akan menyalin seluruh data master header dan seluruh tabel rincian (barang, entitas, dokumen, kemasan, kontainer, pungutan, jaminan, dll) ke nomor AJU baru.</span>
                    </div>
                    <div>
                        <label style="font-weight:600; font-size:9.5px; color:var(--text-muted);">NOMOR AJU ASAL:</label>
                        <input type="text" id="copyOldAju" class="filter-control" style="width:100%; font-weight:700;" readonly>
                    </div>
                    <div>
                        <label style="font-weight:600; font-size:9.5px; color:var(--text-muted);">NOMOR AJU BARU (26 Digit):</label>
                        <input type="text" id="copyNewAju" class="filter-control" style="width:100%; font-weight:700;" maxlength="26" placeholder="Contoh: 00002000000120261015000001">
                    </div>
                    <div>
                        <label style="font-weight:600; font-size:9.5px; color:var(--text-muted);">TANGGAL PERNYATAAN BARU:</label>
                        <input type="date" id="copyNewTgl" class="filter-control" style="width:100%;" value="<?= date('Y-m-d') ?>">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ant-btn" onclick="closeModal('modalCopyAju')">Batal</button>
                <button type="button" class="ant-btn ant-btn-primary" onclick="submitCopyAju()">&#128203; Proses Copy AJU</button>
            </div>
        </div>
    </div>

    <!-- MODAL 2: RENAME AJU (DEDICATED) -->
    <div class="modal-overlay" id="modalRenameAju">
        <div class="modal" style="max-width: 480px;">
            <div class="modal-header">
                <h3>&#9999;&#65039; Rename Nomor AJU (Ganti Nomor)</h3>
                <button type="button" class="ant-btn ant-btn-sm" onclick="closeModal('modalRenameAju')">&times;</button>
            </div>
            <div class="modal-body">
                <div style="display:flex; flex-direction:column; gap:8px;">
                    <div style="background:var(--bg-filter); padding:8px; border-radius:3px; border:1px solid var(--border-card);">
                        <span style="color:var(--text-muted); font-size:9.5px;">Fitur ini akan mengubah nomor pengajuan (AJU) di seluruh 18 tabel terkait dokumen ini (header, barang, dokumen, log, respons, posting, dll).</span>
                    </div>
                    <div>
                        <label style="font-weight:600; font-size:9.5px; color:var(--text-muted);">NOMOR AJU LAMA:</label>
                        <input type="text" id="renameOldAju" class="filter-control" style="width:100%; font-weight:700;" readonly>
                    </div>
                    <div>
                        <label style="font-weight:600; font-size:9.5px; color:var(--text-muted);">NOMOR AJU BARU (26 Digit):</label>
                        <input type="text" id="renameNewAju" class="filter-control" style="width:100%; font-weight:700;" maxlength="26" placeholder="Masukkan 26 digit nomor aju baru...">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ant-btn" onclick="closeModal('modalRenameAju')">Batal</button>
                <button type="button" class="ant-btn ant-btn-primary" onclick="submitRenameAju()">&#9999;&#65039; Proses Rename AJU</button>
            </div>
        </div>
    </div>

    <!-- MODAL 3: PREVIEW JSON -->
    <div class="modal-overlay" id="modalPreviewJson">
        <div class="modal" style="max-width: 760px;">
            <div class="modal-header">
                <h3>&#128065;&#65039; Preview Data JSON CEISA 4.0 (<span id="previewAjuTitle">-</span>)</h3>
                <button type="button" class="ant-btn ant-btn-sm" onclick="closeModal('modalPreviewJson')">&times;</button>
            </div>
            <div class="modal-body">
                <div id="jsonLoadingBox" style="display:none;"></div>
                <pre class="code-view" id="jsonCodeView">Memuat data JSON...</pre>
            </div>
            <div class="modal-footer">
                <button type="button" class="ant-btn" onclick="copyJsonToClipboard()">Salin JSON</button>
                <button type="button" class="ant-btn ant-btn-primary" onclick="closeModal('modalPreviewJson')">Tutup</button>
            </div>
        </div>
    </div>

    <!-- MODAL 4: HASIL TRANSFER -->
    <div class="modal-overlay" id="modalTransferResult">
        <div class="modal" style="max-width: 860px; width: 94%;">
            <div class="modal-header">
                <h3 id="modalTransferTitle">&#128640; Hasil Transfer ke Portal CEISA 4.0</h3>
                <button type="button" id="btnTransferCloseX" class="ant-btn ant-btn-sm" onclick="closeModal('modalTransferResult')">&times;</button>
            </div>
            <div class="modal-body">
                <div id="transferResultContent" style="font-size:10.5px; line-height:1.5;"></div>
            </div>
            <div class="modal-footer">
                <button type="button" id="btnTransferFinish" class="ant-btn ant-btn-primary" onclick="closeModal('modalTransferResult'); loadList();">Selesai</button>
            </div>
        </div>
    </div>

    <!-- MODAL 5: EDIT MANUAL RESPON (NOMOR DAFTAR, TANGGAL DAFTAR, SPPB) -->
    <div class="modal-overlay" id="modalManualRespon" style="z-index: 1050;">
        <div class="modal" style="max-width: 520px; box-shadow: 0 10px 25px rgba(0,0,0,0.2);">
            <div class="modal-header" style="background:#fafafa; border-bottom:1px solid #d9d9d9;">
                <h3 style="font-size:12px; font-weight:700; color:#1f1f1f; display:flex; align-items:center; gap:6px;">
                    <span>📝</span> Edit Manual Respon
                </h3>
                <button type="button" class="ant-btn ant-btn-sm" onclick="closeModal('modalManualRespon')">&times;</button>
            </div>
            <div class="modal-body" style="padding:16px 20px;">
                <!-- Kandidat Auto-Detect dari CEISA Data -->
                <div id="boxCandidateCeisa" style="display:none; background:#f6ffed; border:1px solid #b7eb8f; border-radius:4px; padding:10px 12px; margin-bottom:14px; font-size:11px;">
                    <div style="font-weight:600; color:#389e0d; display:flex; align-items:center; justify-content:space-between; margin-bottom:4px;">
                        <span><i class="fa-solid fa-circle-check"></i> Data Terdeteksi di Sinkronisasi CEISA:</span>
                        <button type="button" class="ant-btn ant-btn-sm ant-btn-primary" onclick="applyCandidateResponData()" style="height:22px; font-size:10px; padding:0 8px;">
                            ⚡ Gunakan Data Ini
                        </button>
                    </div>
                    <div id="txtCandidateCeisa" style="color:#274916; font-size:10.5px; line-height:1.4;"></div>
                </div>

                <div style="display:flex; flex-direction:column; gap:10px;">
                    <div style="display:grid; grid-template-columns: 120px 1fr; align-items:center; gap:8px;">
                        <label style="font-weight:600; font-size:11px; color:#595959;">Nomor AJU :</label>
                        <input type="text" id="manualResponAju" class="filter-control" style="background:#fffbe6; color:#874d00; font-weight:700; border-color:#ffe58f; cursor:not-allowed;" readonly>
                    </div>
                    <div style="display:grid; grid-template-columns: 120px 1fr; align-items:center; gap:8px;">
                        <label style="font-weight:600; font-size:11px; color:#595959;">Kode Dokumen :</label>
                        <input type="text" id="manualResponKodeBc" class="filter-control" style="background:#fffbe6; color:#874d00; font-weight:700; border-color:#ffe58f; width:100px; cursor:not-allowed;" readonly>
                    </div>
                    <div style="display:grid; grid-template-columns: 120px 1fr; align-items:center; gap:8px;">
                        <label style="font-weight:600; font-size:11px; color:#1f1f1f;">Nomor Daftar :</label>
                        <input type="text" id="manualResponNoDaftar" class="filter-control" placeholder="Contoh: 008487" style="font-weight:600;">
                    </div>
                    <div style="display:grid; grid-template-columns: 120px 1fr; align-items:center; gap:8px;">
                        <label style="font-weight:600; font-size:11px; color:#1f1f1f;">Tanggal Daftar :</label>
                        <div style="display:flex; align-items:center; gap:6px;">
                            <input type="date" id="manualResponTglDaftar" class="filter-control" style="font-weight:600; flex:1;">
                            <button type="button" class="ant-btn ant-btn-sm" onclick="document.getElementById('manualResponTglDaftar').value = new Date().toISOString().substring(0,10)" title="Set Tanggal Hari Ini">Hari Ini</button>
                        </div>
                    </div>
                    <div style="display:grid; grid-template-columns: 120px 1fr; align-items:center; gap:8px;">
                        <label style="font-weight:600; font-size:11px; color:#1f1f1f;">SPPB :</label>
                        <input type="text" id="manualResponSppb" class="filter-control" placeholder="Nomor Respon SPPB...">
                    </div>
                </div>

                <div style="margin-top:14px; padding-top:10px; border-top:1px dashed #e8e8e8; display:flex; align-items:center; justify-content:space-between;">
                    <button type="button" class="ant-btn ant-btn-sm" onclick="fetchCeisaCandidateData(true)" style="font-size:10px;">
                        <span>🔄</span> Periksa Ulang dari BC_CEISA_DATA
                    </button>
                    <span style="font-size:9.5px; color:#8c8c8c;">*Nomor & Tanggal Daftar wajib diisi untuk IT Inventory</span>
                </div>
            </div>
            <div class="modal-footer" style="background:#fafafa; border-top:1px solid #d9d9d9; display:flex; justify-content:flex-end; gap:8px;">
                <button type="button" class="ant-btn ant-btn-primary" onclick="submitManualRespon()" style="font-weight:600; min-width:80px;">Simpan</button>
                <button type="button" class="ant-btn" onclick="closeModal('modalManualRespon')" style="min-width:70px;">Batal</button>
            </div>
        </div>
    </div>

        <!-- MODAL 6: POSTING ALL DOKUMEN & AUTO BALANCING STOK -->
    <div class="modal-overlay" id="modalPostingAll" style="z-index: 1055;">
        <div class="modal" style="max-width: 940px; width: 95%; max-height: 90vh; display: flex; flex-direction: column; box-shadow: 0 10px 30px rgba(0,0,0,0.3);">
            <div class="modal-header" style="background:var(--bg-base); border-bottom:1px solid var(--border-color); padding:10px 16px;">
                <h3 id="paModalTitle" style="font-size:12px; font-weight:700; color:var(--text-main); display:flex; align-items:center; gap:8px;">
                    <i class="fa-solid fa-boxes-stacked" style="color:#08979c;"></i> Posting All Dokumen ke IT Inventory
                </h3>
                <button type="button" class="ant-btn ant-btn-sm" onclick="closeModal('modalPostingAll')">&times;</button>
            </div>
            
            <div class="modal-body" style="padding:14px 16px; overflow-y:auto; flex:1;">
                <!-- Loading State -->
                <div id="paLoadingArea" style="display:none; text-align:center; padding:35px 20px;">
                    <div style="font-size:26px; color:#1890ff; margin-bottom:10px;"><i class="fa-solid fa-spinner fa-spin"></i></div>
                    <div id="paLoadingText" style="font-size:11px; font-weight:600; color:var(--text-main);">Memindai status dokumen &amp; kalkulasi stok realtime...</div>
                    <div style="font-size:9.5px; color:var(--text-muted); margin-top:4px;">Mohon tunggu, proses kalkulasi audit pabean sedang berjalan.</div>
                </div>

                <!-- Main Content Area -->
                <div id="paContentArea">
                    <!-- KPI Cards Summary -->
                    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap:8px; margin-bottom:12px;">
                        <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:6px 10px; text-align:center;">
                            <div style="font-size:8.5px; color:var(--text-muted); font-weight:600; text-transform:uppercase;">Total Dokumen</div>
                            <div id="paKpiTotal" style="font-size:15px; font-weight:800; color:var(--text-main); margin-top:2px;">0</div>
                        </div>
                        <div style="background:rgba(82,196,26,0.08); border:1px solid #b7eb8f; border-radius:4px; padding:6px 10px; text-align:center;">
                            <div style="font-size:8.5px; color:#389e0d; font-weight:600; text-transform:uppercase;">Siap Diposting</div>
                            <div id="paKpiReady" style="font-size:15px; font-weight:800; color:#52c41a; margin-top:2px;">0</div>
                        </div>
                        <div style="background:rgba(250,140,22,0.08); border:1px solid #ffd591; border-radius:4px; padding:6px 10px; text-align:center;">
                            <div style="font-size:8.5px; color:#d46b08; font-weight:600; text-transform:uppercase;">Belum Respon / Dilewati</div>
                            <div id="paKpiSkipped" style="font-size:15px; font-weight:800; color:#fa8c16; margin-top:2px;">0</div>
                        </div>
                        <div id="paKpiBoxDeficit" style="display:none; background:rgba(114,46,209,0.08); border:1px solid #d3adf7; border-radius:4px; padding:6px 10px; text-align:center;">
                            <div style="font-size:8.5px; color:#722ed1; font-weight:600; text-transform:uppercase;">🛡️ Defisit Di-Balance</div>
                            <div id="paKpiDeficit" style="font-size:15px; font-weight:800; color:#722ed1; margin-top:2px;">0</div>
                        </div>
                    </div>

                    <!-- Dynamic Alert Info -->
                    <div id="paAlertBanner" style="background:#e6f7ff; border:1px solid #91d5ff; border-radius:4px; padding:8px 12px; margin-bottom:12px; font-size:10px; line-height:1.5; color:#0050b3;">
                        <span id="paAlertText">-</span>
                    </div>

                    <!-- Tabs Navigasi Preview -->
                    <div style="display:flex; gap:6px; border-bottom:1px solid var(--border-color); margin-bottom:10px;">
                        <button type="button" class="ant-btn ant-btn-sm" id="btnPaTabReady" onclick="switchPaTab('ready')" style="font-weight:600; border-bottom-left-radius:0; border-bottom-right-radius:0; border-bottom:none;">
                            <i class="fa-solid fa-list-check" style="color:#52c41a;"></i> Dokumen Siap (<span id="paBadgeReady">0</span>)
                        </button>
                        <button type="button" class="ant-btn ant-btn-sm" id="btnPaTabDeficit" onclick="switchPaTab('deficit')" style="display:none; font-weight:600; border-bottom-left-radius:0; border-bottom-right-radius:0; border-bottom:none;">
                            <i class="fa-solid fa-shield-halved" style="color:#722ed1;"></i> Penyeimbang Stok Auto Balancing (<span id="paBadgeDeficit">0</span>)
                        </button>
                        <button type="button" class="ant-btn ant-btn-sm" id="btnPaTabSkipped" onclick="switchPaTab('skipped')" style="font-weight:600; border-bottom-left-radius:0; border-bottom-right-radius:0; border-bottom:none;">
                            <i class="fa-solid fa-triangle-exclamation" style="color:#fa8c16;"></i> Dilewati (<span id="paBadgeSkipped">0</span>)
                        </button>
                    </div>

                    <!-- Tab 1: Dokumen Siap Diposting -->
                    <div id="paPaneReady" style="display:block;">
                        <div style="max-height:260px; overflow-y:auto; border:1px solid var(--border-color); border-radius:3px;">
                            <table class="ant-table" style="width:100%; font-size:9.5px; border-collapse:collapse;">
                                <thead style="position:sticky; top:0; background:var(--bg-base); z-index:2;">
                                    <tr>
                                        <th style="padding:4px 6px; width:30px; text-align:center;">#</th>
                                        <th style="padding:4px 6px;">Nomor AJU</th>
                                        <th style="padding:4px 6px; width:70px; text-align:center;">Jenis BC</th>
                                        <th style="padding:4px 6px;">No. Daftar</th>
                                        <th style="padding:4px 6px;">Tgl. Daftar</th>
                                        <th style="padding:4px 6px;">Pemasok / Pengirim / Penerima</th>
                                        <th style="padding:4px 6px; text-align:right;">Jml Barang</th>
                                    </tr>
                                </thead>
                                <tbody id="paTableReadyBody">
                                    <tr><td colspan="7" style="text-align:center; padding:10px;">Tidak ada data.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Tab 2: Detail Auto Balancing Penyeimbang Stok -->
                    <div id="paPaneDeficit" style="display:none;">
                        <div style="max-height:260px; overflow-y:auto; border:1px solid var(--border-color); border-radius:3px;">
                            <table class="ant-table" style="width:100%; font-size:9.5px; border-collapse:collapse;">
                                <thead style="position:sticky; top:0; background:var(--bg-base); z-index:2;">
                                    <tr>
                                        <th style="padding:4px 6px; width:30px; text-align:center;">#</th>
                                        <th style="padding:4px 6px;">Kode Barang</th>
                                        <th style="padding:4px 6px;">Uraian Barang</th>
                                        <th style="padding:4px 6px; width:65px;">Satuan</th>
                                        <th style="padding:4px 6px; text-align:right;">Stok Saat Ini</th>
                                        <th style="padding:4px 6px; text-align:right;">Qty Keluar</th>
                                        <th style="padding:4px 6px; text-align:right; color:#722ed1; font-weight:700;">Defisit (Di-Balance)</th>
                                        <th style="padding:4px 6px;">Ref. Dokumen AJU</th>
                                    </tr>
                                </thead>
                                <tbody id="paTableDeficitBody">
                                    <tr><td colspan="8" style="text-align:center; padding:10px;">Tidak ada defisit stok.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Tab 3: Dokumen Dilewati / Belum Lengkap -->
                    <div id="paPaneSkipped" style="display:none;">
                        <div style="max-height:260px; overflow-y:auto; border:1px solid var(--border-color); border-radius:3px;">
                            <table class="ant-table" style="width:100%; font-size:9.5px; border-collapse:collapse;">
                                <thead style="position:sticky; top:0; background:var(--bg-base); z-index:2;">
                                    <tr>
                                        <th style="padding:4px 6px; width:30px; text-align:center;">#</th>
                                        <th style="padding:4px 6px;">Nomor AJU</th>
                                        <th style="padding:4px 6px; width:70px; text-align:center;">Jenis BC</th>
                                        <th style="padding:4px 6px;">Pemasok / Penerima</th>
                                        <th style="padding:4px 6px; color:#d46b08; font-weight:600;">Keterangan / Alasan Dilewati</th>
                                    </tr>
                                </thead>
                                <tbody id="paTableSkippedBody">
                                    <tr><td colspan="5" style="text-align:center; padding:10px;">Tidak ada dokumen dilewati.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Auto Balancing Toggle for Outbound -->
                    <div id="paOptionArea" style="margin-top:10px; display:none;">
                        <label style="display:inline-flex; align-items:center; gap:6px; font-size:10px; cursor:pointer; font-weight:600; color:var(--text-main);">
                            <input type="checkbox" id="chkPaAutoBalance" checked style="cursor:pointer;">
                            <span>Aktifkan <strong>Auto Balancing Penyeimbang Stok</strong> (Otomatis buat bukti penerimaan penyeimbang <code>bc_issue_hdr AB='A'</code> jika ada defisit)</span>
                        </label>
                    </div>
                </div>
            </div>

            <div class="modal-footer" style="background:var(--bg-base); border-top:1px solid var(--border-color); padding:10px 16px; display:flex; justify-content:space-between; align-items:center;">
                <div style="font-size:9.5px; color:var(--text-muted);">
                    <i class="fa-solid fa-circle-info"></i> Seluruh data transaksi yang diposting akan langsung tersinkron ke Laporan IT Inventory CEISA 4.0.
                </div>
                <div style="display:flex; gap:8px;">
                    <button type="button" class="ant-btn" onclick="closeModal('modalPostingAll')" style="min-width:70px;">Batal</button>
                    <button type="button" class="ant-btn ant-btn-primary" id="btnPaExecute" onclick="confirmExecPostAll()" style="font-weight:700; min-width:140px;">
                        <i class="fa-solid fa-play" style="margin-right:4px;"></i> Eksekusi Posting
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL: VALIDASI LOKASI PLANT DOKUMEN (MULTI-TENANT) -->
    <div class="modal-overlay" id="modalValidasiPlant" style="z-index: 1060; display:none;">
        <div class="modal" style="max-width: 1000px; width: 95%; max-height: 90vh; display: flex; flex-direction: column; box-shadow: 0 10px 30px rgba(0,0,0,0.3); border-radius: 6px; background: var(--bg-card);">
            <div class="modal-header" style="background:var(--bg-base); border-bottom:1px solid var(--border-color); padding:10px 16px; display:flex; justify-content:space-between; align-items:center;">
                <h3 style="font-size:12.5px; font-weight:700; color:var(--text-main); display:flex; align-items:center; gap:8px; margin:0;">
                    <i class="fa-solid fa-building-circle-check" style="color:#d4380d;"></i> Validasi &amp; Rekonsiliasi Lokasi Dokumen (Multi-Plant PT FRAMAS INDONESIA)
                </h3>
                <button type="button" class="ant-btn ant-btn-sm" onclick="closeModal('modalValidasiPlant')">&times;</button>
            </div>
            
            <div class="modal-body" style="padding:14px 16px; overflow-y:auto; flex:1; display:flex; flex-direction:column; gap:12px;">
                <!-- Filter Bar Dalam Modal -->
                <div style="display:flex; flex-wrap:wrap; gap:10px; align-items:center; background:var(--bg-base); padding:10px 14px; border-radius:4px; border:1px solid var(--border-color);">
                    <div style="display:flex; align-items:center; gap:6px;">
                        <label style="font-size:11px; font-weight:600; color:var(--text-muted); margin:0;">Plant Dokumen:</label>
                        <select id="vpFilterCmp" class="filter-control" style="width:140px; font-size:11px;" onchange="loadValidasiPlantData()">
                            <option value="">Semua Plant</option>
                            <option value="FRM-1">FRM-1 (Kenari MM2100)</option>
                            <option value="FRM-2">FRM-2 (Delta Silicon 5)</option>
                            <option value="FRM-3">FRM-3 (Delta Silicon 6)</option>
                            <option value="PDPLB">PDPLB (PLB MM2100)</option>
                        </select>
                    </div>
                    <div style="display:flex; align-items:center; gap:6px;">
                        <label style="font-size:11px; font-weight:600; color:var(--text-muted); margin:0;">Periode:</label>
                        <input type="month" id="vpFilterPeriode" class="filter-control" style="width:130px; font-size:11px;" onchange="loadValidasiPlantData()">
                        <button type="button" class="ant-btn ant-btn-sm" onclick="document.getElementById('vpFilterPeriode').value=''; loadValidasiPlantData();" title="Semua Periode">Semua</button>
                    </div>
                    <button type="button" class="ant-btn ant-btn-primary ant-btn-sm" onclick="loadValidasiPlantData()" style="font-weight:600;">
                        <i class="fa-solid fa-magnifying-glass"></i> Scan Ulang
                    </button>
                </div>

                <!-- KPI Summary Cards -->
                <div style="display:grid; grid-template-columns: repeat(3, 1fr); gap:10px;">
                    <div style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:4px; padding:8px 12px; text-align:center;">
                        <div style="font-size:9.5px; color:var(--text-muted); font-weight:600; text-transform:uppercase;">Total Discan</div>
                        <div id="vpKpiTotal" style="font-size:18px; font-weight:800; color:var(--text-main); margin-top:2px;">-</div>
                    </div>
                    <div style="background:rgba(255,77,79,0.08); border:1px solid #ffa39e; border-radius:4px; padding:8px 12px; text-align:center;">
                        <div style="font-size:9.5px; color:#cf1322; font-weight:600; text-transform:uppercase;">Salah Lokasi</div>
                        <div id="vpKpiMismatch" style="font-size:18px; font-weight:800; color:#cf1322; margin-top:2px;">0</div>
                    </div>
                    <div style="background:rgba(82,196,26,0.08); border:1px solid #b7eb8f; border-radius:4px; padding:8px 12px; text-align:center;">
                        <div style="font-size:9.5px; color:#389e0d; font-weight:600; text-transform:uppercase;">Sesuai / Valid</div>
                        <div id="vpKpiValid" style="font-size:18px; font-weight:800; color:#52c41a; margin-top:2px;">-</div>
                    </div>
                </div>

                <!-- Alert Information -->
                <div style="background:#fffbe6; border:1px solid #ffe58f; border-radius:4px; padding:8px 12px; font-size:10.5px; color:#d46b08; line-height:1.5;">
                    <i class="fa-solid fa-circle-exclamation" style="margin-right:4px;"></i> 
                    Dokumen salah lokasi terjadi ketika data teralokasikan ke plant yang salah (misal dokumen Plant 3 masuk ke Plant 1). 
                    Sistem mendeteksi berdasarkan pola Nomor AJU (<code>FRM01</code>, <code>FRM02</code>, <code>FRM03</code>, <code>PDPLB</code>) serta alamat dan ijin TPB di entitas.
                </div>

                <!-- Table List Mismatches -->
                <div style="flex:1; border:1px solid var(--border-color); border-radius:4px; overflow:auto; max-height:400px; background:var(--bg-card);">
                    <table class="ant-table" style="width:100%; font-size:11px; border-collapse:collapse;">
                        <thead>
                            <tr style="background:var(--bg-header); position:sticky; top:0; z-index:2;">
                                <th style="width:35px; text-align:center;">#</th>
                                <th style="width:55px; text-align:center;">BC</th>
                                <th style="width:210px;">Nomor AJU</th>
                                <th style="width:90px; text-align:center;">No Daftar</th>
                                <th style="width:85px; text-align:center;">Tgl Daftar</th>
                                <th style="width:75px; text-align:center;">Saat Ini</th>
                                <th style="width:85px; text-align:center;">Seharusnya</th>
                                <th>Alasan / Indikator</th>
                                <th style="width:65px; text-align:center;">Status</th>
                                <th style="width:90px; text-align:center;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="vpTableBody">
                            <tr>
                                <td colspan="10" style="text-align:center; padding:30px; color:var(--text-muted);">
                                    <i class="fa-solid fa-spinner fa-spin" style="margin-right:6px;"></i> Memindai database...
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="modal-footer" style="background:var(--bg-base); border-top:1px solid var(--border-color); padding:10px 16px; display:flex; justify-content:space-between; align-items:center;">
                <div style="font-size:10px; color:var(--text-muted);">
                    <i class="fa-solid fa-database"></i> Memindahkan dokumen akan otomatis memperbarui seluruh tabel staging, posting CEISA, dan sinkronisasi IT Inventory (MySQL 8 &amp; MySQL 5).
                </div>
                <div style="display:flex; gap:8px;">
                    <button type="button" class="ant-btn" onclick="openPlantReportFull()" style="font-weight:600; color:var(--primary); border-color:var(--primary);">
                        <i class="fa-solid fa-arrow-up-right-from-square"></i> Buka Halaman Laporan Khusus
                    </button>
                    <button type="button" class="ant-btn" onclick="closeModal('modalValidasiPlant')">Tutup</button>
                    <button type="button" class="ant-btn ant-btn-primary" id="btnVpFixAll" onclick="reassignAllMismatches()" style="background:#cf1322; border-color:#cf1322; font-weight:700;" disabled>
                        <i class="fa-solid fa-bolt"></i> Revisi Semua Dokumen
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- CONTEXT MENU (DATAWINDOW STYLE) -->
    <div id="rowContextMenu" class="context-menu">
        <div class="context-menu-item" onclick="contextAction('edit')" style="display:flex; justify-content:space-between; align-items:center;">
            <span><i class="fa-solid fa-pen-to-square" style="color:#1890ff; width:16px;"></i> Edit Dokumen</span>
            <kbd class="context-kbd">F2</kbd>
        </div>
        <div class="context-menu-item" onclick="contextAction('delete')" style="display:flex; justify-content:space-between; align-items:center;">
            <span><i class="fa-solid fa-trash-can" style="color:#ff4d4f; width:16px;"></i> Hapus AJU</span>
            <kbd class="context-kbd">Del</kbd>
        </div>
        <div class="context-menu-divider"></div>
        <div class="context-menu-item" onclick="contextAction('transfer_ceisa')" style="display:flex; justify-content:space-between; align-items:center;">
            <span><i class="fa-solid fa-rocket" style="color:#1890ff; width:16px;"></i> Transfer CEISA</span>
            <kbd class="context-kbd">F3</kbd>
        </div>
        <!-- Sementara di-hide karena API pembuatan dokumen INSW belum tersedia -->
        <div class="context-menu-item" onclick="contextAction('post_insw')" style="color:#722ed1; font-weight:600; display:none !important;"><i class="fa-solid fa-globe" style="color:#722ed1; width:16px;"></i> Posting INSW</div>
        <div class="context-menu-divider"></div>
        <div class="context-menu-item" onclick="contextAction('sync')"><i class="fa-solid fa-cloud-arrow-down" style="color:#52c41a; width:16px;"></i> Tarik / Sync Respon</div>
        <div class="context-menu-item" onclick="contextAction('set_h2h')"><i class="fa-solid fa-bolt" style="color:#faad14; width:16px;"></i> Set H2H</div>
        <div class="context-menu-item" onclick="contextAction('reset_posted')"><i class="fa-solid fa-rotate-left" style="color:#fa8c16; width:16px;"></i> Reset Status Kirim (Putih)</div>
        <div class="context-menu-item" onclick="contextAction('manual_respon')" style="font-weight:600; color:#1890ff;"><i class="fa-solid fa-file-pen" style="color:#1890ff; width:16px;"></i> Set Manual Respon</div>
        <div class="context-menu-divider"></div>
        <div class="context-menu-item" onclick="contextAction('post_it')"><i class="fa-solid fa-box-archive" style="color:#faad14; width:16px;"></i> Posting IT Inventory</div>
        <div class="context-menu-item" onclick="contextAction('unpost_it')"><i class="fa-solid fa-rotate-left" style="color:#ff7a45; width:16px;"></i> Unposting IT Inventory</div>
        <div class="context-menu-divider"></div>
        <div class="context-menu-item" onclick="openPostingAllModal('inbound')"><i class="fa-solid fa-cloud-arrow-down" style="color:#08979c; width:16px;"></i> Posting All Pemasukan</div>
        <div class="context-menu-item" onclick="openPostingAllModal('outbound')"><i class="fa-solid fa-scale-balanced" style="color:#722ed1; width:16px;"></i> Posting All Pengeluaran (Auto Balancing)</div>
        <div class="context-menu-divider"></div>
        <div class="context-menu-item" id="ctxItemCetakDokumen" onclick="contextAction('cetak_dokumen')" style="display:none; justify-content:space-between; align-items:center;">
            <span><i class="fa-solid fa-file-lines" style="color:#1890ff; width:16px;"></i> Cetak Dokumen</span>
            <kbd class="context-kbd">F4</kbd>
        </div>
        <div class="context-menu-item" onclick="contextAction('view_json')"><i class="fa-solid fa-code" style="color:#722ed1; width:16px;"></i> View JSON</div>
        <div class="context-menu-item" onclick="contextAction('download_excel')"><i class="fa-solid fa-file-excel" style="color:#107c41; width:16px;"></i> Unduh Excel</div>
        <div class="context-menu-item" onclick="contextAction('copy_aju')"><i class="fa-solid fa-copy" style="color:#13c2c2; width:16px;"></i> Copy AJU</div>
        <div class="context-menu-item" onclick="contextAction('rename_aju')"><i class="fa-solid fa-i-cursor" style="color:#fa8c16; width:16px;"></i> Rename AJU</div>
        <div class="context-menu-divider"></div>
        <div class="context-menu-item" id="ctxRevisiLokasi" onclick="contextAction('revisi_lokasi')" style="display:none; color:#d4380d; font-weight:600;"><i class="fa-solid fa-building-circle-check" style="color:#d4380d; width:16px;"></i> <span id="ctxRevisiLokasiText">Revisi Lokasi Plant</span></div>
        <div class="context-menu-item" onclick="contextAction('pindah_plant')"><i class="fa-solid fa-arrows-split-up-and-left" style="color:#722ed1; width:16px;"></i> Pindahkan ke Plant Lain...</div>
    </div>

    <script>
        try {
            if (window.parent && window.parent !== window) {
                window.parent.postMessage({ type: 'IFRAME_LOADED' }, '*');
            }
        } catch(e) {}

        if (typeof window.showToast !== 'function') {
            window.showToast = function(msg, icon = 'info', duration = 2500) {
                if (typeof Swal !== 'undefined') {
                    return Swal.fire({
                        toast: true,
                        position: 'top-end',
                        icon: icon,
                        title: msg,
                        showConfirmButton: false,
                        timer: duration,
                        timerProgressBar: true
                    });
                }
            };
        }
        const isAdmin = <?= $isAdmin ? 'true' : 'false' ?>;
        const initialSessionCmpId = '<?= htmlspecialchars($sessionCmpId ?? '') ?>';
        const sessionCmpId = initialSessionCmpId;
        const companyIdUserMap = <?= json_encode(array_column($companies, 'id_user_ceisa', 'cmp_id')) ?>;

        function hasIdUserCeisa(cmpId, aju) {
            const cId = cmpId || document.getElementById('filterCmp')?.value || initialSessionCmpId;
            if (cId && companyIdUserMap && typeof companyIdUserMap[cId] !== 'undefined') {
                return !!(companyIdUserMap[cId] && companyIdUserMap[cId].trim());
            }
            if (aju && typeof rawHeaderData !== 'undefined' && Array.isArray(rawHeaderData)) {
                const item = rawHeaderData.find(d => d.nomor_aju === aju);
                if (item && item.cmp_id && companyIdUserMap && companyIdUserMap[item.cmp_id]) {
                    return !!(companyIdUserMap[item.cmp_id] && companyIdUserMap[item.cmp_id].trim());
                }
            }
            return false;
        }

        function checkIdUserCeisaOrAlert(cmpId, actionName, aju) {
            if (!hasIdUserCeisa(cmpId, aju)) {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'warning',
                        title: '<span style="font-size:15px; font-weight:700;">ID User CEISA Belum Diatur</span>',
                        html: `
                            <div style="text-align:left; font-size:12px; line-height:1.6;">
                                Fitur <b>${escapeHtml(actionName || 'ini')}</b> memerlukan integrasi <b>InitMFA</b> dengan akun pabean CEISA 4.0.<br><br>
                                Saat ini <b>ID User CEISA</b> pada profil perusahaan ini belum dikonfigurasi.<br><br>
                                <div style="background:rgba(250,173,20,0.1); border-left:3px solid #faad14; padding:8px 12px; border-radius:4px; margin:8px 0; font-size:11.5px;">
                                    📌 <b>Petunjuk Pengaturan:</b><br>
                                    Buka menu <b>Kelola Perusahaan</b> &rarr; Tab <b>Akun CEISA &amp; TOTP MFA</b> &rarr; Isi kolom <b>ID User CEISA</b>.
                                </div>
                            </div>
                        `,
                        confirmButtonText: 'Mengerti',
                        confirmButtonColor: '#1890ff'
                    });
                } else {
                    alert(`Fitur ${actionName || 'ini'} memerlukan ID User CEISA. Silakan lengkapi terlebih dahulu di menu Kelola Perusahaan (Tab Akun CEISA & TOTP MFA).`);
                }
                return false;
            }
            return true;
        }
        let rawHeaderData = [];
        let activeRowIdx = -1;
        let activeAju = '';
        let activeBc = '';
        let activeTab = 'barang';

        // -------------------------------------------------------------
        // RESIZABLE SPLITBAR LOGIC
        // -------------------------------------------------------------
        (function initSplitbar() {
            let isDragging = false;
            const splitbar = document.getElementById('splitbar');
            const topPane = document.getElementById('topPane');
            const container = document.getElementById('splitContainer');

            // Restore saved height from localStorage
            const savedH = localStorage.getItem('ceisa_transfer_top_h');
            if (savedH && topPane) {
                const parsed = parseInt(savedH, 10);
                if (parsed >= 160 && parsed <= window.innerHeight - 160) {
                    topPane.style.flex = `0 0 ${parsed}px`;
                }
            }

            if (!splitbar) return;

            splitbar.addEventListener('mousedown', function(e) {
                isDragging = true;
                splitbar.classList.add('dragging');
                document.body.style.userSelect = 'none';
                document.body.style.cursor = 'row-resize';
            });

            window.addEventListener('mousemove', function(e) {
                if (!isDragging) return;
                const containerRect = container.getBoundingClientRect();
                let newH = e.clientY - containerRect.top;
                if (newH < 160) newH = 160;
                if (newH > containerRect.height - 140) newH = containerRect.height - 140;
                topPane.style.flex = `0 0 ${newH}px`;
                localStorage.setItem('ceisa_transfer_top_h', newH);
            });

            window.addEventListener('mouseup', function() {
                if (isDragging) {
                    isDragging = false;
                    splitbar.classList.remove('dragging');
                    document.body.style.userSelect = '';
                    document.body.style.cursor = '';
                }
            });
        })();

        // -------------------------------------------------------------
        // MAXIMIZE / RESTORE PANE LOGIC
        // -------------------------------------------------------------
        let currentMaximizedPane = null; // null | 'top' | 'bottom'

        function toggleMaximizePane(pane) {
            const container = document.getElementById('splitContainer');
            const topPane = document.getElementById('topPane');
            const bottomPane = document.getElementById('bottomPane');
            const splitbar = document.getElementById('splitbar');
            const btnTop = document.getElementById('btnMaxTop');
            const btnBottom = document.getElementById('btnMaxBottom');
            const iconTop = document.getElementById('iconMaxTop');
            const textTop = document.getElementById('textMaxTop');
            const iconBottom = document.getElementById('iconMaxBottom');
            const textBottom = document.getElementById('textMaxBottom');

            if (currentMaximizedPane === pane) {
                // Restore split layout
                currentMaximizedPane = null;
                container.classList.remove('maximized-top', 'maximized-bottom');
                topPane.style.display = '';
                bottomPane.style.display = '';
                splitbar.style.display = '';

                const savedH = localStorage.getItem('ceisa_transfer_top_h');
                if (savedH && parseInt(savedH, 10) >= 160) {
                    topPane.style.flex = `0 0 ${savedH}px`;
                } else {
                    topPane.style.flex = '0 0 53%';
                }
                bottomPane.style.flex = '1 1 0';

                if (btnTop) {
                    btnTop.classList.remove('ant-btn-primary');
                    btnTop.title = 'Perbesar / Maximize Grid Dokumen (Layar Penuh)';
                    if (iconTop) iconTop.className = 'fa-solid fa-expand';
                    if (textTop) textTop.textContent = 'Maximize';
                }
                if (btnBottom) {
                    btnBottom.classList.remove('ant-btn-primary');
                    btnBottom.title = 'Perbesar / Maximize Grid Detail (Layar Penuh)';
                    if (iconBottom) iconBottom.className = 'fa-solid fa-expand';
                    if (textBottom) textBottom.textContent = 'Maximize Detail';
                }
            } else {
                // Maximize target pane
                currentMaximizedPane = pane;
                if (pane === 'top') {
                    container.classList.remove('maximized-bottom');
                    container.classList.add('maximized-top');
                    topPane.style.display = 'flex';
                    topPane.style.flex = '1 1 100%';
                    topPane.style.height = '100%';
                    bottomPane.style.display = 'none';
                    splitbar.style.display = 'none';

                    if (btnTop) {
                        btnTop.classList.add('ant-btn-primary');
                        btnTop.title = 'Kembalikan Ukuran Normal Grid Dokumen (Restore / Esc)';
                        if (iconTop) iconTop.className = 'fa-solid fa-compress';
                        if (textTop) textTop.textContent = 'Restore';
                    }
                    if (btnBottom) {
                        btnBottom.classList.remove('ant-btn-primary');
                        if (iconBottom) iconBottom.className = 'fa-solid fa-expand';
                        if (textBottom) textBottom.textContent = 'Maximize Detail';
                    }
                } else if (pane === 'bottom') {
                    container.classList.remove('maximized-top');
                    container.classList.add('maximized-bottom');
                    topPane.style.display = 'none';
                    splitbar.style.display = 'none';
                    bottomPane.style.display = 'flex';
                    bottomPane.style.flex = '1 1 100%';
                    bottomPane.style.height = '100%';

                    if (btnBottom) {
                        btnBottom.classList.add('ant-btn-primary');
                        btnBottom.title = 'Kembalikan Ukuran Normal Grid Detail (Restore / Esc)';
                        if (iconBottom) iconBottom.className = 'fa-solid fa-compress';
                        if (textBottom) textBottom.textContent = 'Restore';
                    }
                    if (btnTop) {
                        btnTop.classList.remove('ant-btn-primary');
                        if (iconTop) iconTop.className = 'fa-solid fa-expand';
                        if (textTop) textTop.textContent = 'Maximize';
                    }
                }
            }

            // Trigger window resize to adjust internal scroll & table columns
            window.dispatchEvent(new Event('resize'));
        }

        // Double-click splitbar toggles maximize
        document.addEventListener('DOMContentLoaded', function() {
            const sb = document.getElementById('splitbar');
            if (sb) {
                sb.addEventListener('dblclick', function(e) {
                    if (e.target.closest('.split-btn-collapse')) return;
                    toggleMaximizePane('top');
                });
            }
        });

        // Esc key restores maximized view
        window.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' && currentMaximizedPane) {
                toggleMaximizePane(currentMaximizedPane);
            }
        });

        // Sinkronisasi tema & interaksi parent
        window.addEventListener('message', function(e) {
            if (!e.data || typeof e.data !== 'object') return;
            if (e.data.type === 'SET_THEME') {
                const th = e.data.theme;
                document.documentElement.setAttribute('data-theme', th);
                document.documentElement.style.colorScheme = th;
                document.body.setAttribute('data-theme', th);
            }
            if (e.data.type === 'SELECT_AJU') {
                if (typeof Swal !== 'undefined' && typeof Swal.close === 'function') {
                    try { Swal.close(); } catch(err) {}
                }
                if (e.data.aju) {
                    selectRowByAju(e.data.aju);
                }
            }
            if (e.data.type === 'FILTER_STATUS') {
                if (typeof Swal !== 'undefined' && typeof Swal.close === 'function') {
                    try { Swal.close(); } catch(err) {}
                }
                const sel = document.getElementById('filterStatus');
                if (sel && e.data.status) {
                    sel.value = e.data.status;
                    hasShownItInvAlert = true;
                    loadList();
                }
            }
        });

        // -------------------------------------------------------------
        // FLOATING WIDGET REKAP DOKUMEN (PowerBuilder Style)
        // -------------------------------------------------------------
        let isRekapLoading = false;

        function toggleRekapDokumen(forceState) {
            const widget = document.getElementById('rekapDokumenWidget');
            const btn = document.getElementById('btnRekapDokumen');
            if (!widget) return;

            const shouldShow = (typeof forceState === 'boolean') ? forceState : (widget.style.display === 'none' || widget.style.display === '');
            if (shouldShow) {
                // Selalu pastikan z-index tertinggi (Most Paling Atas) dan posisi rapi di paling atas saat dibuka
                widget.style.zIndex = '999999';
                if (!widget.dataset.hasBeenMoved) {
                    if (btn) {
                        const rect = btn.getBoundingClientRect();
                        widget.style.top = Math.max(10, rect.bottom + 6) + 'px';
                        const leftPos = Math.min(window.innerWidth - 225, Math.max(10, rect.left));
                        widget.style.left = leftPos + 'px';
                    } else {
                        widget.style.top = '90px';
                        widget.style.left = '420px';
                    }
                }
                widget.style.display = 'block';
                if (btn) btn.classList.add('btn-rekap-active');
                loadRekapDokumen(true);
            } else {
                widget.style.display = 'none';
                if (btn) btn.classList.remove('btn-rekap-active');
            }
        }

        async function loadRekapDokumen(showLoading = false) {
            const tbody = document.getElementById('rekapDocTbody');
            const totalNum = document.getElementById('rekapDocTotalNum');
            if (!tbody) return;

            if (showLoading) {
                tbody.innerHTML = `
                    <tr>
                        <td colspan="2" style="text-align:center; padding:12px; color:var(--text-muted); font-size:11px;">
                            <i class="fa-solid fa-spinner fa-spin text-primary"></i> Memuat rekap...
                        </td>
                    </tr>
                `;
            }

            const tgl1 = document.getElementById('filterTgl1')?.value || '';
            const tgl2 = document.getElementById('filterTgl2')?.value || '';
            const periode = document.getElementById('filterPeriode')?.value || '';
            const cmpId = document.getElementById('filterCmp')?.value || '';
            const activeBc = document.getElementById('filterBc')?.value || '';

            const params = new URLSearchParams({
                action: 'rekap_dokumen',
                tgl_awal: tgl1,
                tgl_akhir: tgl2,
                periode: periode,
                cmp_id: cmpId
            });

            try {
                isRekapLoading = true;
                const res = await fetch(`transfer.php?${params.toString()}`);
                const json = await res.json();
                isRekapLoading = false;

                if (json.status !== 'OK') {
                    tbody.innerHTML = `<tr><td colspan="2" style="text-align:center; color:#ff4d4f; padding:8px; font-size:11px;">Gagal memuat rekap</td></tr>`;
                    return;
                }

                const list = json.data || [];
                if (totalNum) {
                    totalNum.innerText = (json.total !== undefined) ? json.total : list.reduce((acc, cur) => acc + (parseInt(cur.jml, 10) || 0), 0);
                }

                if (list.length === 0) {
                    tbody.innerHTML = `<tr><td colspan="2" style="text-align:center; padding:12px; color:var(--text-muted); font-size:11px;">Tidak ada dokumen</td></tr>`;
                    return;
                }

                tbody.innerHTML = '';
                list.forEach(row => {
                    const tr = document.createElement('tr');
                    tr.dataset.bc = String(row.bc);
                    if (String(activeBc) === String(row.bc)) {
                        tr.classList.add('active-rekap-row');
                    }
                    tr.title = `Klik untuk memfilter dokumen BC ${escapeHtml(row.bc)}`;
                    tr.innerHTML = `
                        <td style="text-align:center; font-weight:700;">${escapeHtml(row.bc)}</td>
                        <td style="text-align:center; font-weight:700;">${parseInt(row.jml, 10) || 0}</td>
                    `;
                    tr.addEventListener('click', () => filterByRekapDoc(row.bc));
                    tbody.appendChild(tr);
                });

                updateRekapActiveHighlight(activeBc);
            } catch (err) {
                isRekapLoading = false;
                tbody.innerHTML = `<tr><td colspan="2" style="text-align:center; color:#ff4d4f; padding:8px; font-size:11px;">Error koneksi rekap</td></tr>`;
            }
        }

        function filterByRekapDoc(bcCode) {
            const filterBc = document.getElementById('filterBc');
            if (filterBc) {
                filterBc.value = bcCode;
            }
            updateRekapActiveHighlight(bcCode);
            loadList();
        }

        function onFilterBcChange(bcCode) {
            updateRekapActiveHighlight(bcCode);
            if (bcCode) {
                const cmpId = document.getElementById('filterCmp')?.value || '';
                try {
                    if (cmpId) localStorage.setItem('ceisa_last_bc_' + cmpId, bcCode);
                    localStorage.setItem('ceisa_last_bc', bcCode);
                    if (cmpId) document.cookie = `ceisa_last_bc_${cmpId}=${encodeURIComponent(bcCode)}; path=/; max-age=31536000; SameSite=Lax`;
                    document.cookie = `ceisa_last_bc=${encodeURIComponent(bcCode)}; path=/; max-age=31536000; SameSite=Lax`;
                } catch(e) {}
            }
            loadList();
        }

        function updateRekapActiveHighlight(activeBc) {
            const rows = document.querySelectorAll('#rekapDocTbody tr');
            rows.forEach(tr => {
                if (activeBc && tr.dataset.bc === String(activeBc)) {
                    tr.classList.add('active-rekap-row');
                } else {
                    tr.classList.remove('active-rekap-row');
                }
            });

            const totalBtn = document.getElementById('rekapDocTotalBtn');
            if (totalBtn) {
                if (!activeBc) {
                    totalBtn.style.outline = '2px solid #1890ff';
                    totalBtn.style.outlineOffset = '1px';
                } else {
                    totalBtn.style.outline = 'none';
                }
            }
        }

        function initRekapDraggable() {
            const widget = document.getElementById('rekapDokumenWidget');
            const header = document.getElementById('rekapDocHeader');
            if (!widget || !header) return;

            let startX = 0, startY = 0, startLeft = 0, startTop = 0;
            header.onmousedown = function(e) {
                if (e.target.closest('button')) return;
                e.preventDefault();
                widget.dataset.hasBeenMoved = 'true';
                startX = e.clientX;
                startY = e.clientY;
                const rect = widget.getBoundingClientRect();
                startLeft = rect.left;
                startTop = rect.top;

                document.onmouseup = function() {
                    document.onmouseup = null;
                    document.onmousemove = null;
                };
                document.onmousemove = function(ev) {
                    ev.preventDefault();
                    const deltaX = ev.clientX - startX;
                    const deltaY = ev.clientY - startY;
                    const newTop = startTop + deltaY;
                    const newLeft = startLeft + deltaX;
                    const maxTop = Math.max(10, window.innerHeight - widget.offsetHeight - 10);
                    const maxLeft = Math.max(10, window.innerWidth - widget.offsetWidth - 10);
                    widget.style.top = Math.min(maxTop, Math.max(10, newTop)) + 'px';
                    widget.style.left = Math.min(maxLeft, Math.max(10, newLeft)) + 'px';
                    widget.style.right = 'auto';
                    widget.style.bottom = 'auto';
                };
            };
        }

        function setQuickDate(preset, triggerReload = true) {
            const tgl1 = document.getElementById('filterTgl1');
            const tgl2 = document.getElementById('filterTgl2');
            const per = document.getElementById('filterPeriode');
            if (!tgl1 || !tgl2) return;

            document.querySelectorAll('.btn-quick-date').forEach(b => b.classList.remove('active'));

            const now = new Date();
            const pad = n => String(n).padStart(2, '0');
            const fmt = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
            const todayStr = fmt(now);

            tgl2.value = todayStr;

            if (preset === 'today') {
                tgl1.value = todayStr;
                document.getElementById('btnQuickToday')?.classList.add('active');
            } else if (preset === '3days') {
                const d3 = new Date();
                d3.setDate(d3.getDate() - 3);
                tgl1.value = fmt(d3);
                document.getElementById('btnQuick3Days')?.classList.add('active');
            } else if (preset === '7days') {
                const d7 = new Date();
                d7.setDate(d7.getDate() - 7);
                tgl1.value = fmt(d7);
                document.getElementById('btnQuick7Days')?.classList.add('active');
            } else if (preset === 'month') {
                const y = now.getFullYear();
                const m = now.getMonth() + 1;
                tgl1.value = `${y}-${pad(m)}-01`;
                if (per) per.value = `${y}-${pad(m)}`;
                document.getElementById('btnQuickMonth')?.classList.add('active');
            }

            if (triggerReload) {
                const widget = document.getElementById('rekapDokumenWidget');
                if (widget && widget.style.display !== 'none') {
                    loadRekapDokumen(false);
                }
                loadList();
            }
        }

        function onPeriodChange(periodStr) {
            if (!periodStr) return;
            const parts = periodStr.split('-');
            if (parts.length === 2) {
                const y = parseInt(parts[0], 10);
                const m = parseInt(parts[1], 10);
                const lastDay = new Date(y, m, 0).getDate();
                const padM = String(m).padStart(2, '0');
                document.getElementById('filterTgl1').value = `${y}-${padM}-01`;
                document.getElementById('filterTgl2').value = `${y}-${padM}-${String(lastDay).padStart(2, '0')}`;
                
                // Cek apakah periode yang dipilih adalah bulan berjalan
                const now = new Date();
                const curY = now.getFullYear();
                const curM = now.getMonth() + 1;
                document.querySelectorAll('.btn-quick-date').forEach(b => b.classList.remove('active'));
                if (y === curY && m === curM) {
                    document.getElementById('btnQuickMonth')?.classList.add('active');
                }

                const widget = document.getElementById('rekapDokumenWidget');
                if (widget && widget.style.display !== 'none') {
                    loadRekapDokumen(false);
                }
                loadList();
            }
        }

        function resetFilters() {
            hasShownItInvAlert = false;
            document.getElementById('filterBc').value = '';
            document.getElementById('filterStatus').value = '';
            document.getElementById('filterSearch').value = '';
            updateRekapActiveHighlight('');
            const now = new Date();
            const y = now.getFullYear();
            const m = String(now.getMonth() + 1).padStart(2, '0');
            const per = document.getElementById('filterPeriode');
            if (per) per.value = `${y}-${m}`;
            setQuickDate('3days', true);
        }

        async function loadList() {
            const tbody = document.getElementById('hdrTbody');
            tbody.innerHTML = `
                <tr>
                    <td colspan="13" style="text-align:center; padding: 36px 20px;">
                        <div class="app-loader-container" style="padding:0;">
                            <div class="app-loader-icon-wrap" style="width:48px; height:48px; margin-bottom:10px;">
                                <div class="app-loader-spinner"></div>
                                <i class="fa-solid fa-database app-loader-center-icon" style="font-size:18px; color:#1890ff;"></i>
                            </div>
                            <div style="font-size:12.5px; font-weight:600; color:var(--text-heading);">Memuat Data Host to Host...</div>
                            <div style="font-size:11px; color:var(--text-muted); margin-top:3px;">Mengambil daftar dokumen staging sesuai filter...</div>
                        </div>
                    </td>
                </tr>
            `;

            const bc = document.getElementById('filterBc').value;
            const status = document.getElementById('filterStatus').value;
            const q = document.getElementById('filterSearch').value.trim();
            const periode = document.getElementById('filterPeriode').value;
            const tgl1 = document.getElementById('filterTgl1').value;
            const tgl2 = document.getElementById('filterTgl2').value;
            const cmpId = document.getElementById('filterCmp')?.value || '<?php echo htmlspecialchars($sessionCmpId, ENT_QUOTES); ?>';

            const params = new URLSearchParams({
                action: 'list',
                bc: bc,
                status: status,
                q: q,
                periode: periode,
                tgl_awal: tgl1,
                tgl_akhir: tgl2,
                cmp_id: cmpId
            });

            try {
                const res = await fetch(`transfer.php?${params.toString()}`);
                const json = await res.json();
                if (json.status !== 'OK') {
                    tbody.innerHTML = `<tr><td colspan="13" style="text-align:center; padding: 20px; color:#f5222d;">Gagal memuat data: ${json.message || 'Error'}</td></tr>`;
                    return;
                }

                rawHeaderData = json.data || [];
                activeCompanyIsInv = (json.is_inv !== undefined) ? parseInt(json.is_inv, 10) : 1;
                activeCompanyAlertItInv = (json.alert_it_inv !== undefined) ? parseInt(json.alert_it_inv, 10) : 0;
                renderHeaderTable();
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="13" style="text-align:center; padding: 20px; color:#f5222d;">Gagal memuat data: ${err.message}</td></tr>`;
            }
        }

        let activeCompanyIsInv = 1;
        let activeCompanyAlertItInv = 0;
        let hasShownItInvAlert = false;

        function renderHeaderTable() {
            const tbody = document.getElementById('hdrTbody');
            tbody.innerHTML = '';

            let cntUnposted = 0;
            let cntPosted = 0;
            let cntBelumItInvWithNoDaftar = 0;
            const shouldApplyInvColors = activeCompanyIsInv === 1;

            if (rawHeaderData.length === 0) {
                tbody.innerHTML = '<tr><td colspan="13" style="text-align:center; padding: 24px; color:var(--text-muted);">Tidak ada data dokumen yang cocok dengan filter.</td></tr>';
                document.getElementById('kpiTotal').innerText = '0';
                document.getElementById('kpiUnposted').innerText = '0';
                document.getElementById('kpiPosted').innerText = '0';
                const chipBelum = document.getElementById('chipBelumItInv');
                if (chipBelum) chipBelum.style.display = 'none';
                clearDetailView();
                return;
            }

            rawHeaderData.forEach((row, idx) => {
                const isPosted = parseInt(row.posted || 0, 10) > 0;
                const isSubmitted = isPosted || (row.posted_waktu && row.posted_waktu !== '') || (row.namaProses && row.namaProses !== '') || (row.bcd_namaRespon && row.bcd_namaRespon !== '');
                const isItInv = parseInt(row.cekit || 0, 10) > 0;
                const hasNoDaftar = row.nomor_daftar && String(row.nomor_daftar).trim() !== '' && String(row.nomor_daftar).trim() !== '-';
                const applyInvColors = (row.is_inv !== undefined ? parseInt(row.is_inv, 10) : activeCompanyIsInv) === 1;

                if (isPosted) cntPosted++; else cntUnposted++;

                const tr = document.createElement('tr');
                tr.dataset.idx = idx;
                tr.dataset.aju = row.nomor_aju;

                let numCellClass = '';
                let ajuCellClass = '';

                // Aturan pewarnaan PowerBuilder (Hanya berlaku jika IS_INV = 1)
                if (applyInvColors) {
                    // Aturan 1: Jika sudah submit ke Ceisa, warna latar jadi BIRU
                    if (isSubmitted) {
                        tr.classList.add('row-submitted-ceisa');
                    }

                    // Aturan 2: Jika sudah masuk IT Inventory, Kolom Nomor AJU & nomor urut jadi KUNING
                    if (isItInv) {
                        numCellClass = 'cell-it-inv';
                        ajuCellClass = 'cell-it-inv';
                    }

                    // Aturan 3: Jika sudah ada nomor daftar tapi belum masuk IT Inventory, nomor urut jadi warna MERAH
                    if (hasNoDaftar && !isItInv) {
                        numCellClass = 'cell-no-it-inv';
                        cntBelumItInvWithNoDaftar++;
                    }
                }

                // Kolom nomor (#)
                const numCell = `<td class="${numCellClass}" style="text-align:center;">${idx + 1}</td>`;
                let mismatchTag = '';
                if (row.is_mismatch == 1) {
                    mismatchTag = ` <span class="ant-tag ant-tag-red" style="font-size:10px; padding:0 4px; cursor:pointer;" title="Salah Lokasi! Seharusnya ${escapeHtml(row.target_cmp)} (${escapeHtml(row.mismatch_reason || '')}). Klik untuk perbaiki" onclick="event.stopPropagation(); quickReassignPlant('${escapeHtml(row.nomor_aju)}', '${escapeHtml(row.target_cmp)}')">⚠️ ${escapeHtml(row.target_cmp)}</span>`;
                }
                const ajuCell = `<td class="${ajuCellClass}" style="font-weight:600;">${escapeHtml(row.nomor_aju)}${mismatchTag}</td>`;

                // SPPB Cell Value (HANYA menampilkan nomor SPPB)
                const sppbVal = (row.sppb && String(row.sppb).trim() !== '' && String(row.sppb).trim() !== '-') 
                    ? String(row.sppb).trim() 
                    : (row.bcd_nomorRespon && String(row.bcd_nomorRespon).trim() !== '' && (row.bcd_namaRespon || '').toUpperCase().includes('SPPB') ? String(row.bcd_nomorRespon).trim() : '');
                
                const sppbDisplay = sppbVal !== '' 
                    ? `<span style="font-family:inherit; font-weight:600;">${escapeHtml(sppbVal)}</span>` 
                    : `<span style="color:inherit; opacity:0.35;">-</span>`;

                // Status Cell Value (Badge status dokumen)
                let statusBadge = '';
                if (isSubmitted) {
                    if (row.bcd_namaRespon && String(row.bcd_namaRespon).trim() !== '') {
                        const respName = String(row.bcd_namaRespon).trim();
                        let tagCls = 'ant-tag-blue';
                        const upper = respName.toUpperCase();
                        if (upper.includes('REJECT') || upper.includes('TOLAK')) {
                            tagCls = 'ant-tag-red';
                        } else if (upper.includes('SPPB') || upper.includes('SELESAI')) {
                            tagCls = 'ant-tag-green';
                        } else if (upper.includes('BILLING') || upper.includes('BAYAR')) {
                            tagCls = 'ant-tag-gold';
                        }
                        statusBadge = `<span class="ant-tag ${tagCls}" title="${escapeHtml(respName)}">${escapeHtml(respName)}</span>`;
                    } else if (row.namaProses && String(row.namaProses).trim() !== '') {
                        statusBadge = `<span class="ant-tag ant-tag-blue" title="${escapeHtml(row.namaProses)}">${escapeHtml(row.namaProses)}</span>`;
                    } else {
                        statusBadge = `<span class="ant-tag ant-tag-green">Terkirim</span>`;
                    }
                } else {
                    statusBadge = `<span class="ant-tag ant-tag-gold">Belum Kirim</span>`;
                }

                const noDaftarStr = row.nomor_daftar ? escapeHtml(row.nomor_daftar) : '-';
                const tglDaftarStr = row.tanggal_daftar ? row.tanggal_daftar.substring(0, 10) : '-';
                const tglAjuStr = row.tanggal_pernyataan ? row.tanggal_pernyataan.substring(0, 10) : '-';

                tr.innerHTML = `
                    ${numCell}
                    <td style="text-align:center;"><span class="ant-tag ant-tag-blue">BC ${escapeHtml(row.bc)}</span></td>
                    ${ajuCell}
                    <td style="text-align:center;">${tglAjuStr}</td>
                    <td style="text-align:center;">${noDaftarStr}</td>
                    <td style="text-align:center;">${tglDaftarStr}</td>
                    <td title="${escapeHtml(row.bs || '')}">${escapeHtml(row.bs || '-')}</td>
                    <td title="${escapeHtml(row.invoice || '')}">${escapeHtml(row.invoice || '-')}</td>
                    <td style="text-align:center;">${escapeHtml(row.kode_valuta || 'IDR')}</td>
                    <td style="text-align:right;">${parseInt(row.jml_barang || 0, 10)}</td>
                    <td style="text-align:right;">${parseFloat(row.bruto || 0).toLocaleString('id-ID', {minimumFractionDigits: 2, maximumFractionDigits: 4})}</td>
                    <td title="${escapeHtml(sppbVal)}">${sppbDisplay}</td>
                    <td style="text-align:center;">${statusBadge}</td>
                `;

                tr.addEventListener('click', () => selectRow(idx));
                tr.addEventListener('dblclick', () => editActiveAju());
                tr.addEventListener('contextmenu', (e) => showRowContextMenu(e, idx));

                tbody.appendChild(tr);
            });

            document.getElementById('kpiTotal').innerText = rawHeaderData.length;
            let cntMismatches = 0;
            rawHeaderData.forEach(r => { if (r.is_mismatch == 1) cntMismatches++; });
            const badgePlant = document.getElementById('badgePlantMismatch');
            if (badgePlant) {
                if (cntMismatches > 0) {
                    badgePlant.style.display = 'inline-block';
                    badgePlant.innerText = cntMismatches;
                } else {
                    badgePlant.style.display = 'none';
                }
            }
            document.getElementById('kpiUnposted').innerText = cntUnposted;
            document.getElementById('kpiPosted').innerText = cntPosted;

            const chipBelum = document.getElementById('chipBelumItInv');
            if (chipBelum) {
                if (shouldApplyInvColors && cntBelumItInvWithNoDaftar > 0) {
                    chipBelum.style.display = 'inline-flex';
                    document.getElementById('cntBelumItInv').innerText = cntBelumItInvWithNoDaftar;
                } else {
                    chipBelum.style.display = 'none';
                }
            }

            // Alert SweetAlert jika ada dokumen sudah ada nomor daftar tapi belum masuk IT Inventory
            // Default: OFF (hanya muncul jika diaktifkan di Pengaturan Perusahaan)
            if (activeCompanyAlertItInv === 1 && shouldApplyInvColors && cntBelumItInvWithNoDaftar > 0 && !hasShownItInvAlert) {
                hasShownItInvAlert = true;
                Swal.fire({
                    icon: 'warning',
                    title: 'Peringatan IT Inventory',
                    html: `Terdapat <b style="color:#ff4d4f; font-size:16px;">${cntBelumItInvWithNoDaftar}</b> dokumen sudah memiliki <b>Nomor Daftar</b> tetapi <b>belum masuk IT Inventory</b>.<br><span style="font-size:12px; color:var(--text-muted);">Nomor urut dokumen ditandai dengan warna <b style="color:#ff4d4f;">MERAH</b>.</span>`,
                    confirmButtonText: 'Saring Dokumen Ini',
                    showCancelButton: true,
                    cancelButtonText: 'Tutup',
                    confirmButtonColor: '#ff4d4f'
                }).then((result) => {
                    if (result.isConfirmed) {
                        filterBelumItInv();
                    }
                });
            }

            // Otomatis pilih baris pertama jika ada
            if (rawHeaderData.length > 0) {
                selectRow(0);
            }
        }

        function filterBelumItInv() {
            const sel = document.getElementById('filterStatus');
            if (sel) {
                sel.value = 'not_it_inv';
                hasShownItInvAlert = true;
                loadList();
            }
        }

        function selectRow(idx) {
            if (idx < 0 || idx >= rawHeaderData.length) return;
            activeRowIdx = idx;
            const row = rawHeaderData[idx];
            activeAju = row.nomor_aju;
            activeBc = row.bc;

            // Highlight baris secara serentak
            document.querySelectorAll('#hdrTbody tr').forEach(r => r.classList.remove('selected-row'));
            const activeTr = document.querySelector(`#hdrTbody tr[data-idx="${idx}"]`);
            if (activeTr) {
                activeTr.classList.add('selected-row');
            }

            // Update title dokumen terpilih
            const itTag = parseInt(row.cekit || 0, 10) > 0 ? ' [&#128994; IT Inventory - Terkunci]' : '';
            document.getElementById('detailAjuTitle').innerHTML = `[BC ${row.bc}] ${row.nomor_aju} &mdash; ${escapeHtml(row.cmp_name || row.bs || '-')}${itTag}`;

            // Panggil detail tab aktif
            loadActiveDetailTab();
        }

        function clearDetailView() {
            activeRowIdx = -1;
            activeAju = '';
            activeBc = '';
            document.getElementById('detailAjuTitle').innerText = '-';
            document.getElementById('cnt-barang').innerText = '0';
            document.getElementById('cnt-dokumen').innerText = '0';
            document.getElementById('cnt-status').innerText = '0';
            document.getElementById('cnt-respon').innerText = '0';
            document.getElementById('dtlTbodyBarang').innerHTML = '<tr><td colspan="9" style="text-align:center; padding:16px; color:var(--text-muted);">-</td></tr>';
            document.getElementById('dtlTbodyDokumen').innerHTML = '<tr><td colspan="5" style="text-align:center; padding:16px; color:var(--text-muted);">-</td></tr>';
            document.getElementById('dtlTbodyStatus').innerHTML = '<tr><td colspan="6" style="text-align:center; padding:16px; color:var(--text-muted);">-</td></tr>';
            document.getElementById('dtlTbodyRespon').innerHTML = '<tr><td colspan="6" style="text-align:center; padding:16px; color:var(--text-muted);">-</td></tr>';
        }

        function switchDetailTab(tabName) {
            activeTab = tabName;
            document.querySelectorAll('.tab-btn').forEach(btn => btn.classList.remove('active'));
            document.querySelectorAll('.tab-panel').forEach(pnl => pnl.classList.remove('active'));

            const btn = document.querySelector(`.tab-btn[data-tab="${tabName}"]`);
            if (btn) btn.classList.add('active');

            const pnl = document.getElementById(`panel-${tabName}`);
            if (pnl) pnl.classList.add('active');

            if (activeAju) {
                loadActiveDetailTab();
            }
        }

        async function loadActiveDetailTab() {
            if (!activeAju) return;

            const tabMap = {
                'barang': { tbodyId: 'dtlTbodyBarang', cols: 9, label: 'Barang' },
                'dokumen': { tbodyId: 'dtlTbodyDokumen', cols: 5, label: 'Dokumen' },
                'status': { tbodyId: 'dtlTbodyStatus', cols: 6, label: 'Status Pabean' },
                'respon': { tbodyId: 'dtlTbodyRespon', cols: 6, label: 'Respon CEISA' }
            };
            const currentTabInfo = tabMap[activeTab];
            if (currentTabInfo) {
                const tb = document.getElementById(currentTabInfo.tbodyId);
                if (tb) {
                    tb.innerHTML = `<tr><td colspan="${currentTabInfo.cols}" style="text-align:center; padding:22px 14px;"><span class="spinner"></span> <span style="margin-left:7px; font-size:11px; color:var(--text-muted);">Memuat data ${currentTabInfo.label}...</span></td></tr>`;
                }
            }

            try {
                const cmpId = document.getElementById('filterCmp')?.value || '';
                const res = await fetch(`transfer.php?action=detail_tab&nomor_aju=${encodeURIComponent(activeAju)}&tab=${encodeURIComponent(activeTab)}&cmp_id=${encodeURIComponent(cmpId)}`);
                const json = await res.json();
                if (json.status !== 'OK') return;

                const countBadge = document.getElementById(`cnt-${activeTab}`);
                if (countBadge) countBadge.innerText = json.count || 0;

                if (activeTab === 'barang') {
                    renderDetailBarang(json.data || [], json.totals);
                } else if (activeTab === 'dokumen') {
                    renderDetailDokumen(json.data || []);
                } else if (activeTab === 'status') {
                    renderDetailStatus(json.data || []);
                } else if (activeTab === 'respon') {
                    renderDetailRespon(json.data || []);
                }
            } catch (err) {
                console.error("Gagal load detail tab:", err);
            }
        }

        function renderDetailBarang(data, totals) {
            const tbody = document.getElementById('dtlTbodyBarang');
            tbody.innerHTML = '';
            if (data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:16px; color:var(--text-muted);">Tidak ada data barang pada dokumen ini.</td></tr>';
            } else {
                data.forEach((r, idx) => {
                    const tr = document.createElement('tr');
                    tr.innerHTML = `
                        <td style="text-align:center; color:var(--text-muted);">${r.seri_barang || idx + 1}</td>
                        <td style="font-weight:600;" title="${escapeHtml(r.kode_barang || '')}">${escapeHtml(r.kode_barang || '-')}</td>
                        <td title="${escapeHtml(r.uraian || '')}">${escapeHtml(r.uraian || '-')}</td>
                        <td style="text-align:right; font-weight:600;">${parseFloat(r.jumlah_satuan || 0).toLocaleString('id-ID', {minimumFractionDigits: 2, maximumFractionDigits: 4})}</td>
                        <td style="text-align:center;">${escapeHtml(r.kode_satuan || '-')}</td>
                        <td><span class="ant-tag">${escapeHtml(r.klas || 'Finished Goods')}</span></td>
                        <td style="text-align:right;">${parseFloat(r.harga_penyerahan || 0).toLocaleString('id-ID', {minimumFractionDigits: 2})}</td>
                        <td style="text-align:right;">${parseFloat(r.cif || 0).toLocaleString('id-ID', {minimumFractionDigits: 2})}</td>
                        <td style="text-align:right;">${parseFloat(r.netto || 0).toLocaleString('id-ID', {minimumFractionDigits: 2, maximumFractionDigits: 4})}</td>
                    `;
                    tbody.appendChild(tr);
                });
            }

            if (totals) {
                document.getElementById('sumJml').innerText = parseFloat(totals.jumlah || 0).toLocaleString('id-ID', {minimumFractionDigits: 2, maximumFractionDigits: 4});
                document.getElementById('sumPenyerahan').innerText = parseFloat(totals.harga_penyerahan || 0).toLocaleString('id-ID', {minimumFractionDigits: 2});
                document.getElementById('sumCif').innerText = parseFloat(totals.cif || 0).toLocaleString('id-ID', {minimumFractionDigits: 2});
                document.getElementById('sumNetto').innerText = parseFloat(totals.netto || 0).toLocaleString('id-ID', {minimumFractionDigits: 2, maximumFractionDigits: 4}) + ' kg';
            }
        }

        function renderDetailDokumen(data) {
            const tbody = document.getElementById('dtlTbodyDokumen');
            tbody.innerHTML = '';
            if (data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; padding:16px; color:var(--text-muted);">Tidak ada dokumen pelengkap.</td></tr>';
                return;
            }
            data.forEach((r, idx) => {
                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td style="text-align:center; color:var(--text-muted);">${r.seri || idx + 1}</td>
                    <td style="text-align:center;"><span class="ant-tag ant-tag-blue">${escapeHtml(r.kode_dokumen || '-')}</span></td>
                    <td style="font-weight:600;" title="${escapeHtml(r.nama_dokumen || '')}">${escapeHtml(r.nama_dokumen || '-')}</td>
                    <td title="${escapeHtml(r.nomor_dokumen || '')}">${escapeHtml(r.nomor_dokumen || '-')}</td>
                    <td style="text-align:center;">${r.tanggal_dokumen ? r.tanggal_dokumen.substring(0, 10) : '-'}</td>
                `;
                tbody.appendChild(tr);
            });
        }

        function renderDetailStatus(data) {
            const tbody = document.getElementById('dtlTbodyStatus');
            tbody.innerHTML = '';
            if (data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:16px; color:var(--text-muted);">Belum ada catatan status pabean.</td></tr>';
                return;
            }
            data.forEach(r => {
                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td style="text-align:center;"><span class="ant-tag">BC ${escapeHtml(r.kode_dokumen || '-')}</span></td>
                    <td title="${escapeHtml(r.nomor_aju || '')}">${escapeHtml(r.nomor_aju || '-')}</td>
                    <td style="text-align:center;">${escapeHtml(r.nomor_daftar || '-')}</td>
                    <td style="text-align:center;"><span class="ant-tag ant-tag-gold">${escapeHtml(r.kode_proses || '-')}</span></td>
                    <td style="text-align:center;">${escapeHtml(r.waktu_status || '-')}</td>
                    <td title="${escapeHtml(r.keterangan || '')}">${escapeHtml(r.keterangan || '-')}</td>
                `;
                tbody.appendChild(tr);
            });
        }

        function renderDetailRespon(data) {
            const tbody = document.getElementById('dtlTbodyRespon');
            tbody.innerHTML = '';
            if (data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:16px; color:var(--text-muted);">Belum ada respon resmi CEISA.</td></tr>';
                return;
            }
            data.forEach(r => {
                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td title="${escapeHtml(r.nomor_aju || '')}">${escapeHtml(r.nomor_aju || '-')}</td>
                    <td style="text-align:center;">${escapeHtml(r.nomor_daftar || '-')}</td>
                    <td style="text-align:center;"><span class="ant-tag ant-tag-blue">${escapeHtml(r.kode_respon || '-')}</span></td>
                    <td style="font-weight:600;" title="${escapeHtml(r.nomor_respon || '')}">${escapeHtml(r.nomor_respon || '-')}</td>
                    <td style="text-align:center;">${escapeHtml(r.tanggal_respon || '-')}</td>
                    <td title="${escapeHtml(r.pesan || '')}">${escapeHtml(r.pesan || '-')}</td>
                `;
                tbody.appendChild(tr);
            });
        }

        // Navigasi Keyboard Arrow Up & Down & Shortcut Delete / Enter
        window.addEventListener('keydown', function(e) {
            if (e.target.tagName === 'INPUT' || e.target.tagName === 'SELECT' || e.target.tagName === 'TEXTAREA' || e.target.isContentEditable) return;
            // Abaikan jika modal/popup SweetAlert sedang aktif
            if (document.querySelector('.swal2-container') || document.querySelector('.modal.show, .modal.active')) return;

            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (activeRowIdx < rawHeaderData.length - 1) {
                    selectRow(activeRowIdx + 1);
                    scrollActiveRowIntoView();
                }
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (activeRowIdx > 0) {
                    selectRow(activeRowIdx - 1);
                    scrollActiveRowIntoView();
                }
            } else if (e.key === 'F2') {
                const targetAju = activeAju || contextTargetAju;
                if (targetAju) {
                    e.preventDefault();
                    closeRowContextMenu();
                    openEditorForm(targetAju);
                }
            } else if (e.key === 'F3') {
                const targetAju = activeAju || contextTargetAju;
                if (targetAju) {
                    e.preventDefault();
                    closeRowContextMenu();
                    if (targetAju !== activeAju) {
                        selectRowByAju(targetAju);
                    }
                    transferActiveAju();
                }
            } else if (e.key === 'F4') {
                const targetAju = activeAju || contextTargetAju;
                if (targetAju) {
                    e.preventDefault();
                    closeRowContextMenu();
                    const row = rawHeaderData.find(r => r.nomor_aju === targetAju);
                    const isPosted = parseInt(row?.posted || 0, 10) > 0;
                    const hasWaktu = row?.posted_waktu && String(row.posted_waktu).trim() !== '';
                    const hasProses = row?.namaProses && String(row.namaProses).trim() !== '';
                    const hasRespon = row?.bcd_namaRespon && String(row.bcd_namaRespon).trim() !== '';
                    const hasIdHeader = row?.idHeader && String(row.idHeader).trim() !== '';
                    const isSubmitted = isPosted || hasWaktu || hasProses || hasRespon || hasIdHeader;
                    if (isSubmitted) {
                        cetakDokumenAju(targetAju);
                    } else {
                        showWarning('Fitur Cetak Dokumen hanya berlaku untuk dokumen yang sudah perekaman atau transfer ke CEISA.');
                    }
                }
            } else if (e.key === 'Delete' || e.key === 'Del') {
                const targetAju = activeAju || contextTargetAju;
                if (targetAju) {
                    e.preventDefault();
                    closeRowContextMenu();
                    deleteActiveAju(targetAju);
                }
            } else if (e.key === 'Enter') {
                const targetAju = activeAju || contextTargetAju;
                if (targetAju) {
                    e.preventDefault();
                    closeRowContextMenu();
                    openEditorForm(targetAju);
                }
            }
        });

        function scrollActiveRowIntoView() {
            const tr = document.querySelector(`#hdrTbody tr[data-idx="${activeRowIdx}"]`);
            if (tr) {
                tr.scrollIntoView({ block: 'nearest' });
            }
        }

        function selectRowByAju(nomorAju) {
            if (!nomorAju || !Array.isArray(rawHeaderData)) return;
            const idx = rawHeaderData.findIndex(r => String(r.nomor_aju || '').trim() === String(nomorAju || '').trim());
            if (idx !== -1) {
                selectRow(idx);
                scrollActiveRowIntoView();
            }
        }

        // -------------------------------------------------------------
        // ACTION BUTTON HANDLERS
        // -------------------------------------------------------------
        function editActiveAju() {
            if (!activeAju) {
                showWarning('Silakan pilih salah satu dokumen terlebih dahulu.');
                return;
            }
            openEditorForm(activeAju);
        }

        function openEditorForm(nomorAju) {
            if (typeof Swal !== 'undefined' && typeof Swal.close === 'function') {
                try { Swal.close(); } catch(err) {}
            }
            if (window.parent && typeof window.parent.switchMainTab === 'function') {
                window.parent.switchMainTab('editor', nomorAju || '');
                if (!nomorAju) {
                    try {
                        const edIfrm = window.parent.tabIframes && window.parent.tabIframes['editor'];
                        if (edIfrm && edIfrm.contentWindow) {
                            if (typeof edIfrm.contentWindow.openNewAjuSetup === 'function') {
                                edIfrm.contentWindow.openNewAjuSetup();
                            } else if (typeof edIfrm.contentWindow.toggleEntryPanel === 'function') {
                                edIfrm.contentWindow.toggleEntryPanel(true);
                            }
                            edIfrm.contentWindow.postMessage({ type: 'OPEN_NEW_AJU_SETUP' }, '*');
                        }
                    } catch(err) {}
                }
            } else {
                const url = nomorAju ? `/editor.php?nomor_aju=${encodeURIComponent(nomorAju)}` : '/editor.php';
                window.location.href = url;
            }
        }

        async function setH2HActiveAju(targetAju) {
            const aju = targetAju || activeAju;
            if (!aju) {
                showWarning('Silakan pilih salah satu dokumen terlebih dahulu.');
                return;
            }
            const ok = await showConfirm(
                `Apakah Anda yakin ingin mengatur status dokumen AJU <strong>${escapeHtml(aju)}</strong> ke H2H (Siap Kirim)?`,
                'Konfirmasi Set H2H',
                'Ya, Set H2H',
                'Batal',
                'question'
            );
            if (!ok) return;

            Swal.fire({
                title: 'Mengatur Status H2H...',
                html: `
                    <div class="app-loader-container" style="padding:15px 0;">
                        <div class="app-loader-icon-wrap" style="width:52px; height:52px; margin-bottom:12px;">
                            <div class="app-loader-spinner" style="border-top-color:#faad14; border-right-color:#faad14;"></div>
                            <i class="fa-solid fa-bolt app-loader-center-icon" style="font-size:20px; color:#faad14;"></i>
                        </div>
                        <div style="font-size:12px; color:var(--text-muted); line-height:1.5;">
                            Menandai dokumen <b>${escapeHtml(aju)}</b> siap untuk ditransfer ke CEISA...
                        </div>
                        <div class="app-loader-progress-track" style="margin-top:12px; max-width:240px;">
                            <div class="app-loader-progress-bar"></div>
                        </div>
                    </div>
                `,
                allowOutsideClick: false,
                showConfirmButton: false
            });

            const formData = new FormData();
            formData.append('action', 'set_h2h');
            formData.append('nomor_aju', aju);
            try {
                const res = await fetch('transfer.php', { method: 'POST', body: formData });
                const json = await res.json();
                Swal.close();
                if (json.status === 'OK') {
                    showSuccess(json.message);
                    loadList();
                } else {
                    showError(json.message);
                }
            } catch (err) {
                Swal.close();
                showError('Koneksi gagal: ' + err.message);
            }
        }

        async function postItInventoryActiveAju(targetAju) {
            const ajuToPost = targetAju || activeAju;
            if (!ajuToPost) {
                showWarning('Silakan pilih salah satu dokumen terlebih dahulu.');
                return;
            }

            // Validasi: Nomor Daftar dan Tanggal Daftar WAJIB TERISI!
            const activeItem = rawHeaderData.find(d => d.nomor_aju === ajuToPost);
            const noDaftar = activeItem ? (activeItem.nomor_daftar || '').trim() : '';
            const tglDaftar = activeItem ? (activeItem.tanggal_daftar || '').trim() : '';

            if (!noDaftar || noDaftar === '-' || !tglDaftar || tglDaftar === '-' || tglDaftar.startsWith('0000-00-00')) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Nomor / Tanggal Daftar Belum Terisi!',
                    html: `Dokumen AJU <strong>${escapeHtml(ajuToPost)}</strong> belum memiliki <b>Nomor Daftar</b> dan/atau <b>Tanggal Daftar</b>.<br><br>` +
                          `Sesuai ketentuan, Nomor Daftar dan Tanggal Daftar <b>WAJIB</b> terisi sebelum dapat diposting ke IT Inventory.<br><br>` +
                          `Apakah Anda ingin mengisi manual sekarang?`,
                    showCancelButton: true,
                    confirmButtonText: '📝 Ya, Buka Set Manual Respon',
                    cancelButtonText: 'Batal',
                    confirmButtonColor: '#1890ff',
                    cancelButtonColor: '#8c8c8c'
                }).then((res) => {
                    if (res.isConfirmed) {
                        openManualResponModal(ajuToPost);
                    }
                });
                return;
            }

            const ok = await showConfirm(
                `Apakah Anda yakin ingin melakukan Posting dokumen AJU <strong>${escapeHtml(ajuToPost)}</strong> ke IT Inventory${isAdmin ? ' (bc_1ab2)' : ''}?<br><br><small style="color:var(--text-muted);">Setelah diposting, dokumen akan terkunci dari pengeditan (Read-Only).</small>`,
                'Konfirmasi Posting IT Inventory',
                'Ya, Posting Sekarang',
                'Batal',
                'question'
            );
            if (!ok) return;

            Swal.fire({
                title: 'Posting ke IT Inventory...',
                html: `
                    <div class="app-loader-container" style="padding:15px 0;">
                        <div class="app-loader-icon-wrap" style="width:52px; height:52px; margin-bottom:12px;">
                            <div class="app-loader-spinner itinv"></div>
                            <i class="fa-solid fa-box-archive app-loader-center-icon" style="font-size:20px; color:#52c41a;"></i>
                        </div>
                        <div style="font-size:12px; color:var(--text-muted); line-height:1.5;">
                            Memproses mutasi stok barang dan mengunci dokumen AJU <b>${escapeHtml(ajuToPost)}</b>...
                        </div>
                        <div class="app-loader-progress-track" style="margin-top:12px; max-width:240px;">
                            <div class="app-loader-progress-bar"></div>
                        </div>
                    </div>
                `,
                allowOutsideClick: false,
                showConfirmButton: false
            });

            const formData = new FormData();
            formData.append('action', 'post_it');
            formData.append('nomor_aju', ajuToPost);
            try {
                const res = await fetch('transfer.php', { method: 'POST', body: formData });
                const text = await res.text();
                let json;
                try {
                    json = JSON.parse(text);
                } catch (e) {
                    json = { status: 'ERROR', message: text.replace(/<[^>]*>/g, '').trim() || 'Respon server tidak valid' };
                }
                Swal.close();
                if (json.status === 'OK') {
                    showSuccess(json.message, 'Berhasil Diposting');
                    loadList();
                } else {
                    showError(json.message);
                }
            } catch (err) {
                Swal.close();
                showError('Koneksi gagal: ' + err.message);
            }
        }

        // -------------------------------------------------------------
        // CONTEXT MENU (DATAWINDOW / POWERBUILDER STYLE)
        // -------------------------------------------------------------
        let contextTargetIdx = -1;
        let contextTargetAju = '';

        function showRowContextMenu(e, idx) {
            e.preventDefault();
            selectRow(idx);
            contextTargetIdx = idx;
            const row = rawHeaderData[idx] || null;
            contextTargetAju = row ? row.nomor_aju : '';

            // Saring tombol Cetak Dokumen: KHUSUS YANG SUDAH PEREKAMAN DOKUMEN / SUDAH TRANSFER KIRIM KE CEISA
            const ctxCetak = document.getElementById('ctxItemCetakDokumen');
            if (ctxCetak) {
                const isPosted = parseInt(row?.posted || 0, 10) > 0;
                const hasWaktu = row?.posted_waktu && String(row.posted_waktu).trim() !== '';
                const hasProses = row?.namaProses && String(row.namaProses).trim() !== '';
                const hasRespon = row?.bcd_namaRespon && String(row.bcd_namaRespon).trim() !== '';
                const hasIdHeader = row?.idHeader && String(row.idHeader).trim() !== '';
                const isSubmitted = isPosted || hasWaktu || hasProses || hasRespon || hasIdHeader;

                ctxCetak.style.display = isSubmitted ? 'flex' : 'none';
            }
            const ctxRevisi = document.getElementById('ctxRevisiLokasi');
            const ctxRevisiText = document.getElementById('ctxRevisiLokasiText');
            if (ctxRevisi) {
                if (row && row.is_mismatch == 1) {
                    ctxRevisi.style.display = 'flex';
                    ctxRevisiText.innerText = `Revisi Lokasi ke ${row.target_cmp}`;
                } else {
                    ctxRevisi.style.display = 'none';
                }
            }

            const menu = document.getElementById('rowContextMenu');
            if (!menu) return;

            menu.style.display = 'block';
            const menuRect = menu.getBoundingClientRect();
            let posX = e.clientX;
            let posY = e.clientY;

            if (posX + menuRect.width > window.innerWidth) {
                posX = window.innerWidth - menuRect.width - 10;
            }
            if (posY + menuRect.height > window.innerHeight) {
                posY = window.innerHeight - menuRect.height - 10;
            }

            menu.style.left = `${posX}px`;
            menu.style.top = `${posY}px`;
        }

        function closeRowContextMenu() {
            const menu = document.getElementById('rowContextMenu');
            if (menu) {
                menu.style.display = 'none';
            }
        }

        document.addEventListener('click', function(e) {
            const menu = document.getElementById('rowContextMenu');
            if (menu && menu.style.display === 'block') {
                if (!menu.contains(e.target)) {
                    closeRowContextMenu();
                }
            }
        });

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closeRowContextMenu();
            }
        });

        function contextAction(action) {
            closeRowContextMenu();
            const targetAju = contextTargetAju || activeAju;
            if (!targetAju) {
                showWarning('Silakan pilih salah satu dokumen terlebih dahulu.');
                return;
            }
            const row = rawHeaderData.find(r => r.nomor_aju === targetAju);
            if (action === 'revisi_lokasi') {
                if (row && row.target_cmp) {
                    executeReassignPlant(targetAju, row.target_cmp);
                } else {
                    showWarning('Dokumen ini tidak memiliki rekomendasi revisi lokasi.');
                }
                return;
            } else if (action === 'pindah_plant') {
                openPindahPlantPrompt(targetAju);
                return;
            }

            switch(action) {
                case 'edit':
                    openEditorForm(targetAju);
                    break;
                case 'delete':
                    deleteActiveAju();
                    break;
                case 'transfer_ceisa':
                    transferActiveAju();
                    break;
                case 'post_insw':
                    postInswActiveAju();
                    break;
                case 'sync':
                    syncActiveAju(targetAju);
                    break;
                case 'set_h2h':
                    setH2HActiveAju(targetAju);
                    break;
                case 'reset_posted':
                    resetPostedAju(targetAju);
                    break;
                case 'manual_respon':
                    openManualResponModal(targetAju);
                    break;
                case 'post_it':
                    postItInventoryActiveAju(targetAju);
                    break;
                case 'unpost_it':
                    unpostItInventoryActiveAju();
                    break;
                case 'cetak_dokumen':
                    cetakDokumenAju(targetAju);
                    break;
                case 'view_json':
                    viewJsonActiveAju();
                    break;
                case 'download_excel':
                    downloadCeisaExcel(targetAju);
                    break;
                case 'copy_aju':
                    openCopyModal();
                    break;
                case 'rename_aju':
                    openRenameModal();
                    break;
            }
        }

        function cetakDokumenAju(targetAju) {
            const aju = targetAju || activeAju;
            if (!aju) {
                showWarning('Silakan pilih salah satu dokumen terlebih dahulu.');
                return;
            }
            const row = (contextTargetIdx >= 0 && rawHeaderData[contextTargetIdx]) 
                ? rawHeaderData[contextTargetIdx] 
                : rawHeaderData.find(d => d.nomor_aju === aju);
            const cmpId = row ? (row.cmp_id || '') : (document.getElementById('filterCmp')?.value || '');

            if (typeof checkIdUserCeisaOrAlert === 'function') {
                if (!checkIdUserCeisaOrAlert(cmpId, 'Cetak Dokumen', aju)) return;
            }

            const url = `daftar_dokumen.php?action=cetak_formulir&nomor_aju=${encodeURIComponent(aju)}&cmp_id=${encodeURIComponent(cmpId)}`;
            window.open(url, '_blank');
        }

        function downloadCeisaExcel(targetAju) {
            const aju = targetAju || activeAju;
            if (!aju) {
                showWarning('Silakan pilih salah satu dokumen terlebih dahulu.');
                return;
            }
            if (typeof showToast === 'function') {
                showToast(`Mengunduh Excel CEISA 4.0 untuk AJU ${aju}...`, 'success');
            }
            const link = document.createElement('a');
            link.href = `export_ceisa_excel.php?nomor_aju=${encodeURIComponent(aju)}`;
            link.download = `${aju}.xlsx`;
            document.body.appendChild(link);
            link.click();
            setTimeout(() => {
                if (link.parentNode) link.parentNode.removeChild(link);
            }, 100);
        }

        async function resetPostedAju(targetAju) {
            const aju = targetAju || activeAju;
            if (!aju) return;
            const ok = await showConfirm(
                `Apakah Anda yakin ingin mereset status pengiriman untuk dokumen AJU <strong>${escapeHtml(aju)}</strong>?<br><br>Status tanda kirim (H2H) akan dihapus dan warna baris tabel kembali menjadi <b>putih</b>.`,
                'Reset Status Kirim (Kembali Putih)',
                'Ya, Reset ke Putih',
                'Batal',
                'warning'
            );
            if (!ok) return;

            try {
                const fd = new FormData();
                fd.append('action', 'reset_posted');
                fd.append('nomor_aju', aju);
                const res = await fetch('transfer.php', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.status === 'OK') {
                    showSuccess(json.message || 'Status berhasil direset.');
                    loadList();
                    if (activeAju === aju) loadActiveDetailTab();
                } else {
                    showError(json.message || 'Gagal mereset status.');
                }
            } catch (err) {
                showError('Terjadi kesalahan: ' + err.message);
            }
        }

        async function syncActiveAju(targetAju) {
            const aju = targetAju || activeAju;
            if (!aju) {
                showWarning('Pilih dokumen terlebih dahulu.');
                return;
            }
            Swal.fire({
                title: 'Tarik / Sync Respon CEISA',
                html: `Menghubungi portal CEISA untuk memeriksa respon dokumen AJU:<br><b style="font-family:monospace; color:var(--primary); font-size:14px;">${escapeHtml(aju)}</b>...`,
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });
            try {
                const res = await fetch(`statusaju.php?aju=${encodeURIComponent(aju)}`);
                const text = await res.text();
                if (text.trim() === 'OK') {
                    Swal.fire({
                        icon: 'success',
                        title: 'Sinkronisasi Berhasil!',
                        html: `<div style="font-size:13px; color:#374151;">Status dan respon kepabeanan untuk dokumen <br><b style="font-family:monospace; color:#1890ff;">${escapeHtml(aju)}</b><br>berhasil diselaraskan dari CEISA 4.0.</div>`,
                        timer: 2500,
                        showConfirmButton: false
                    });
                    loadList();
                    if (activeAju === aju) {
                        loadActiveDetailTab();
                    }
                } else {
                    let parsed = null;
                    try {
                        parsed = JSON.parse(text);
                    } catch (e) {
                        parsed = null;
                    }

                    const rawMsg = (parsed && (parsed.message || parsed.status)) ? (parsed.message || parsed.status) : text;
                    const isNotFound = (
                        text.toLowerCase().includes('tidak ditemukan') ||
                        (parsed && typeof parsed.message === 'string' && parsed.message.toLowerCase().includes('tidak ditemukan')) ||
                        (parsed && typeof parsed.status === 'string' && parsed.status.toLowerCase() === 'failed' && (parsed.message || '').toLowerCase().includes('tidak ditemukan'))
                    );

                    if (isNotFound) {
                        // Pastikan di sisi backend status posted telah dibersihkan
                        try {
                            const fd = new FormData();
                            fd.append('action', 'reset_posted');
                            fd.append('nomor_aju', aju);
                            await fetch('transfer.php', { method: 'POST', body: fd });
                        } catch (e) {
                            console.warn('Fallback reset_posted error:', e);
                        }

                        Swal.fire({
                            icon: 'warning',
                            title: '<span style="font-size:18px; font-weight:700; color:#d97706;">Data Tidak Ditemukan di CEISA 4.0</span>',
                            html: `
                                <div style="text-align:center; margin-bottom:14px;">
                                    <div style="display:inline-block; padding:5px 14px; background:#f1f5f9; border:1px solid #cbd5e1; border-radius:6px; font-family:monospace; font-size:13px; font-weight:700; color:#1e293b; letter-spacing:0.5px;">
                                        ${escapeHtml(aju)}
                                    </div>
                                </div>
                                <div style="font-size:13px; color:#475569; line-height:1.6; margin-bottom:14px; text-align:left;">
                                    Portal CEISA 4.0 menyatakan dokumen pengajuan ini <b>tidak ditemukan</b> dalam database server Bea Cukai. Hal ini menunjukkan dokumen belum pernah berhasil dikirim atau proses transfer sebelumnya belum tercatat.
                                </div>
                                <div style="background:#eff6ff; border:1px solid #bfdbfe; border-left:4px solid #3b82f6; border-radius:6px; padding:12px 14px; text-align:left; font-size:12px; color:#1e40af; margin-bottom:14px; line-height:1.5;">
                                    <div style="font-weight:700; margin-bottom:4px; display:flex; align-items:center; gap:6px;">
                                        <i class="fas fa-undo-alt" style="color:#2563eb;"></i> Status Pengiriman Telah Direset
                                    </div>
                                    Data pada <code>bc_ceisa_aju_posted</code> telah dibersihkan otomatis. Warna baris dokumen pada tabel kini telah <b>kembali menjadi putih</b> (status Belum Kirim). Anda dapat memeriksa kembali kelengkapan dokumen lalu mengirim ulang via <b>Transfer CEISA</b>.
                                </div>
                                <details style="text-align:left; font-size:11px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:8px 12px; cursor:pointer;">
                                    <summary style="font-weight:600; color:#64748b; outline:none; user-select:none;">Detail Respon Mentah CEISA</summary>
                                    <pre style="margin:8px 0 0 0; padding:8px; background:#ffffff; border:1px solid #e2e8f0; border-radius:4px; font-family:monospace; font-size:11px; color:#334155; white-space:pre-wrap; word-break:break-all; max-height:140px; overflow-y:auto;">${escapeHtml(text)}</pre>
                                </details>
                            `,
                            confirmButtonText: '<i class="fas fa-check" style="margin-right:6px;"></i> Mengerti',
                            confirmButtonColor: '#3b82f6',
                            width: '540px'
                        });
                    } else {
                        Swal.fire({
                            icon: 'error',
                            title: '<span style="font-size:18px; font-weight:700; color:#dc2626;">Respon Gagal dari CEISA 4.0</span>',
                            html: `
                                <div style="text-align:center; margin-bottom:14px;">
                                    <div style="display:inline-block; padding:5px 14px; background:#fef2f2; border:1px solid #fecaca; border-radius:6px; font-family:monospace; font-size:13px; font-weight:700; color:#991b1b; letter-spacing:0.5px;">
                                        ${escapeHtml(aju)}
                                    </div>
                                </div>
                                <div style="font-size:13px; color:#475569; line-height:1.6; margin-bottom:14px; text-align:left;">
                                    ${escapeHtml(rawMsg || 'Terjadi kesalahan saat memeriksa status ke server Bea Cukai.')}
                                </div>
                                <details style="text-align:left; font-size:11px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:8px 12px; cursor:pointer;">
                                    <summary style="font-weight:600; color:#64748b; outline:none; user-select:none;">Detail Respon Teknis</summary>
                                    <pre style="margin:8px 0 0 0; padding:8px; background:#ffffff; border:1px solid #e2e8f0; border-radius:4px; font-family:monospace; font-size:11px; color:#334155; white-space:pre-wrap; word-break:break-all; max-height:140px; overflow-y:auto;">${escapeHtml(text)}</pre>
                                </details>
                            `,
                            confirmButtonText: 'Tutup',
                            confirmButtonColor: '#4b5563',
                            width: '540px'
                        });
                    }
                    loadList();
                    if (activeAju === aju) {
                        loadActiveDetailTab();
                    }
                }
            } catch (err) {
                showError('Terjadi kesalahan jaringan: ' + err.message);
            }
        }

        // -------------------------------------------------------------
        // SET MANUAL RESPON & UPDATE DARI CEISA
        // -------------------------------------------------------------
        let currentResponCandidate = null;

        function openManualResponModal(targetAju) {
            const aju = targetAju || activeAju;
            if (!aju) {
                showWarning('Silakan pilih salah satu dokumen terlebih dahulu.');
                return;
            }

            // Reset modal values
            document.getElementById('manualResponAju').value = aju;
            document.getElementById('manualResponKodeBc').value = activeBc ? `BC ${activeBc}` : '-';
            document.getElementById('manualResponNoDaftar').value = '';
            document.getElementById('manualResponTglDaftar').value = '';
            document.getElementById('manualResponSppb').value = '';
            document.getElementById('boxCandidateCeisa').style.display = 'none';
            document.getElementById('txtCandidateCeisa').innerHTML = '';
            currentResponCandidate = null;

            document.getElementById('modalManualRespon').style.display = 'flex';
            fetchManualRespon(aju);
        }

        async function fetchManualRespon(aju, manualCheck = false) {
            try {
                const res = await fetch(`transfer.php?action=get_manual_respon&nomor_aju=${encodeURIComponent(aju)}`);
                const json = await res.json();
                if (json.status !== 'OK') {
                    if (manualCheck) showError(json.message);
                    return;
                }

                const d = json.data;
                document.getElementById('manualResponAju').value = d.nomor_aju || aju;
                document.getElementById('manualResponKodeBc').value = d.kode_dokumen ? `BC ${d.kode_dokumen}` : '-';
                
                // Jika input masih kosong, isi dengan data saat ini
                if (!document.getElementById('manualResponNoDaftar').value) {
                    document.getElementById('manualResponNoDaftar').value = d.nomor_daftar || '';
                }
                if (!document.getElementById('manualResponTglDaftar').value) {
                    document.getElementById('manualResponTglDaftar').value = d.tanggal_daftar || '';
                }
                if (!document.getElementById('manualResponSppb').value) {
                    document.getElementById('manualResponSppb').value = d.sppb || '';
                }

                // Cek kandidat dari sync CEISA
                if (d.candidate && d.candidate.has_candidate) {
                    currentResponCandidate = d.candidate;
                    const c = d.candidate;
                    const box = document.getElementById('boxCandidateCeisa');
                    const txt = document.getElementById('txtCandidateCeisa');
                    
                    txt.innerHTML = `
                        No. Daftar: <b>${escapeHtml(c.nomor_daftar || '-')}</b> &nbsp;|&nbsp; 
                        Tgl Daftar: <b>${escapeHtml(c.tanggal_daftar || '-')}</b> &nbsp;|&nbsp; 
                        SPPB: <b>${escapeHtml(c.sppb || '-')}</b><br>
                        <span style="font-size:9.5px; opacity:0.8;">Sumber: ${escapeHtml(c.source || 'Sinkronisasi CEISA')}</span>
                    `;
                    box.style.display = 'block';

                    if (manualCheck) {
                        showSuccess('Data respon terdeteksi dari tabel CEISA!', 'Ditemukan');
                    }
                } else {
                    document.getElementById('boxCandidateCeisa').style.display = 'none';
                    if (manualCheck) {
                        showInfo('Tidak ada data respon tambahan di bc_ceisa_data atau riwayat SPPB untuk AJU ini.', 'Info');
                    }
                }
            } catch (err) {
                if (manualCheck) showError('Gagal mengambil data respon: ' + err.message);
            }
        }

        function fetchCeisaCandidateData(manualClick = false) {
            const aju = document.getElementById('manualResponAju').value.trim();
            if (aju) {
                fetchManualRespon(aju, manualClick);
            }
        }

        function applyCandidateResponData() {
            if (!currentResponCandidate) return;
            if (currentResponCandidate.nomor_daftar) {
                document.getElementById('manualResponNoDaftar').value = currentResponCandidate.nomor_daftar;
            }
            if (currentResponCandidate.tanggal_daftar) {
                document.getElementById('manualResponTglDaftar').value = currentResponCandidate.tanggal_daftar;
            }
            if (currentResponCandidate.sppb) {
                document.getElementById('manualResponSppb').value = currentResponCandidate.sppb;
            }
            showSuccess('Data respon CEISA telah dimasukkan ke formulir input. Silakan klik "Simpan".', 'Data Diterapkan');
        }

        async function submitManualRespon() {
            const nomor_aju = document.getElementById('manualResponAju').value.trim();
            const nomor_daftar = document.getElementById('manualResponNoDaftar').value.trim();
            const tanggal_daftar = document.getElementById('manualResponTglDaftar').value.trim();
            const sppb = document.getElementById('manualResponSppb').value.trim();

            if (!nomor_aju) {
                showWarning('Nomor AJU tidak valid.');
                return;
            }
            if (!nomor_daftar || nomor_daftar === '-') {
                showWarning('Nomor Daftar wajib diisi (tidak boleh kosong atau "-").');
                document.getElementById('manualResponNoDaftar').focus();
                return;
            }
            if (!tanggal_daftar || tanggal_daftar === '-' || tanggal_daftar.startsWith('0000-00-00')) {
                showWarning('Tanggal Daftar wajib diisi dengan tanggal yang valid.');
                document.getElementById('manualResponTglDaftar').focus();
                return;
            }

            Swal.fire({
                title: 'Menyimpan Manual Respon...',
                html: `
                    <div class="app-loader-container" style="padding:15px 0;">
                        <div class="app-loader-icon-wrap" style="width:52px; height:52px; margin-bottom:12px;">
                            <div class="app-loader-spinner"></div>
                            <i class="fa-solid fa-file-signature app-loader-center-icon" style="font-size:20px; color:#1890ff;"></i>
                        </div>
                        <div style="font-size:12px; color:var(--text-muted); line-height:1.5;">
                            Menyimpan Nomor & Tanggal Daftar / SPPB ke database...
                        </div>
                        <div class="app-loader-progress-track" style="margin-top:12px; max-width:240px;">
                            <div class="app-loader-progress-bar"></div>
                        </div>
                    </div>
                `,
                allowOutsideClick: false,
                showConfirmButton: false
            });

            const formData = new FormData();
            formData.append('action', 'save_manual_respon');
            formData.append('nomor_aju', nomor_aju);
            formData.append('nomor_daftar', nomor_daftar);
            formData.append('tanggal_daftar', tanggal_daftar);
            formData.append('sppb', sppb);

            try {
                const res = await fetch('transfer.php', { method: 'POST', body: formData });
                const json = await res.json();
                Swal.close();
                if (json.status === 'OK') {
                    showSuccess(json.message, 'Manual Respon Disimpan');
                    closeModal('modalManualRespon');
                    loadList();
                    if (activeAju === nomor_aju) {
                        loadActiveDetailTab();
                    }
                } else {
                    showError(json.message);
                }
            } catch (err) {
                Swal.close();
                showError('Koneksi gagal: ' + err.message);
            }
        }

        async function unpostItInventoryActiveAju() {
            if (!activeAju) {
                showWarning('Silakan pilih salah satu dokumen terlebih dahulu.');
                return;
            }
            const ok = await showConfirm(
                `Lakukan Unposting dokumen AJU <strong>${escapeHtml(activeAju)}</strong> dari IT Inventory?<br><br><small style="color:var(--text-muted);">Data akan diarsipkan ke riwayat revisi${isAdmin ? ' (bc_1ab2_revisi)' : ''} dan kunci edit dokumen akan dibuka kembali.</small>`,
                'Konfirmasi Unposting IT Inventory',
                'Ya, Unposting Dokumen',
                'Batal',
                'warning'
            );
            if (!ok) return;

            Swal.fire({
                title: 'Unposting Dokumen...',
                html: `
                    <div class="app-loader-container" style="padding:15px 0;">
                        <div class="app-loader-icon-wrap" style="width:52px; height:52px; margin-bottom:12px;">
                            <div class="app-loader-spinner" style="border-top-color:#faad14; border-right-color:#faad14;"></div>
                            <i class="fa-solid fa-lock-open app-loader-center-icon" style="font-size:20px; color:#faad14;"></i>
                        </div>
                        <div style="font-size:12px; color:var(--text-muted); line-height:1.5;">
                            Membuka kunci pengeditan dan mengarsipkan mutasi revisi dokumen AJU <b>${escapeHtml(activeAju)}</b>...
                        </div>
                        <div class="app-loader-progress-track" style="margin-top:12px; max-width:240px;">
                            <div class="app-loader-progress-bar"></div>
                        </div>
                    </div>
                `,
                allowOutsideClick: false,
                showConfirmButton: false
            });

            const formData = new FormData();
            formData.append('action', 'unpost_it');
            formData.append('nomor_aju', activeAju);
            try {
                const res = await fetch('transfer.php', { method: 'POST', body: formData });
                const json = await res.json();
                Swal.close();
                if (json.status === 'OK') {
                    showSuccess(json.message, 'Berhasil Unposting');
                    loadList();
                } else {
                    showError(json.message);
                }
            } catch (err) {
                Swal.close();
                showError('Koneksi gagal: ' + err.message);
            }
        }

        async function viewJsonActiveAju() {
            if (!activeAju) {
                showWarning('Silakan pilih salah satu dokumen terlebih dahulu.');
                return;
            }
            document.getElementById('previewAjuTitle').innerText = activeAju;
            const loadingBox = document.getElementById('jsonLoadingBox');
            const codeView = document.getElementById('jsonCodeView');
            if (loadingBox && codeView) {
                loadingBox.innerHTML = `
                    <div class="app-loader-container" style="padding: 28px 10px;">
                        <div class="app-loader-icon-wrap" style="width:50px; height:50px; margin-bottom:12px;">
                            <div class="app-loader-spinner"></div>
                            <i class="fa-solid fa-code app-loader-center-icon" style="font-size:18px; color:#1890ff;"></i>
                        </div>
                        <div class="app-loader-title" style="font-size:13.5px;">Menyiapkan Dokumen JSON CEISA 4.0...</div>
                        <div class="app-loader-desc" style="font-size:11px; margin-bottom:10px;">Mengompilasi header, barang, entitas, dan tarif bahan baku dari database...</div>
                        <div class="app-loader-progress-track" style="max-width:260px; height:4px;">
                            <div class="app-loader-progress-bar"></div>
                        </div>
                    </div>
                `;
                loadingBox.style.display = 'block';
                codeView.style.display = 'none';
            }
            document.getElementById('modalPreviewJson').style.display = 'flex';

            const cmpId = document.getElementById('filterCmp')?.value || '';
            try {
                const res = await fetch(`transfer.php?action=preview_json&nomor_aju=${encodeURIComponent(activeAju)}&cmp_id=${encodeURIComponent(cmpId)}`);
                const json = await res.json();
                if (codeView) {
                    codeView.innerText = JSON.stringify(json, null, 2);
                }
            } catch (err) {
                if (codeView) {
                    codeView.innerText = 'Gagal memuat JSON: ' + err.message;
                }
            } finally {
                if (loadingBox && codeView) {
                    loadingBox.style.display = 'none';
                    codeView.style.display = 'block';
                }
            }
        }

        function copyJsonToClipboard() {
            const txt = document.getElementById('jsonCodeView').innerText;
            navigator.clipboard.writeText(txt).then(() => {
                showSuccess('Data JSON berhasil disalin ke clipboard!', 'Tersalin');
            }).catch(() => {
                showInfo('Salin teks JSON secara manual dari kotak preview.');
            });
        }

        // Modal Copy AJU (Dedicated)
        function openCopyModal() {
            if (!activeAju) {
                showWarning('Silakan pilih salah satu dokumen yang akan di-copy.');
                return;
            }
            document.getElementById('copyOldAju').value = activeAju;
            document.getElementById('copyNewAju').value = '';
            document.getElementById('modalCopyAju').style.display = 'flex';
        }

        async function submitCopyAju() {
            const oldAju = document.getElementById('copyOldAju').value;
            const newAju = document.getElementById('copyNewAju').value.trim();
            const newTgl = document.getElementById('copyNewTgl').value;

            if (!newAju) {
                showWarning('Nomor AJU baru harus diisi.');
                return;
            }
            if (newAju === oldAju) {
                showWarning('Nomor AJU baru harus berbeda dari nomor AJU asal.');
                return;
            }

            Swal.fire({
                title: 'Menyalin Dokumen AJU...',
                html: `
                    <div class="app-loader-container" style="padding:15px 0;">
                        <div class="app-loader-icon-wrap" style="width:52px; height:52px; margin-bottom:12px;">
                            <div class="app-loader-spinner"></div>
                            <i class="fa-solid fa-copy app-loader-center-icon" style="font-size:20px; color:#1890ff;"></i>
                        </div>
                        <div style="font-size:12px; color:var(--text-muted); line-height:1.5;">
                            Menduplikasi seluruh data header, barang, bahan baku, tarif, dan dokumen ke:<br>
                            <b style="color:var(--text-heading); font-size:13px;">${escapeHtml(newAju)}</b>
                        </div>
                        <div class="app-loader-progress-track" style="margin-top:12px; max-width:260px;">
                            <div class="app-loader-progress-bar"></div>
                        </div>
                    </div>
                `,
                allowOutsideClick: false,
                showConfirmButton: false
            });

            const formData = new FormData();
            formData.append('action', 'copy_aju');
            formData.append('old_aju', oldAju);
            formData.append('new_aju', newAju);
            formData.append('new_tgl', newTgl);

            try {
                const res = await fetch('transfer.php', { method: 'POST', body: formData });
                const json = await res.json();
                Swal.close();
                if (json.status === 'OK') {
                    showSuccess(json.message);
                    closeModal('modalCopyAju');
                    loadList();
                } else {
                    showError(json.message);
                }
            } catch (err) {
                Swal.close();
                showError('Terjadi kesalahan: ' + err.message);
            }
        }

        // Modal Rename AJU (Dedicated)
        function openRenameModal() {
            if (!activeAju) {
                showWarning('Silakan pilih salah satu dokumen yang akan di-rename.');
                return;
            }
            document.getElementById('renameOldAju').value = activeAju;
            document.getElementById('renameNewAju').value = '';
            document.getElementById('modalRenameAju').style.display = 'flex';
        }

        async function submitRenameAju() {
            const oldAju = document.getElementById('renameOldAju').value;
            const newAju = document.getElementById('renameNewAju').value.trim();

            if (!newAju) {
                showWarning('Nomor AJU baru harus diisi.');
                return;
            }
            if (newAju === oldAju) {
                showWarning('Nomor AJU baru harus berbeda dari nomor AJU lama.');
                return;
            }

            const ok = await showConfirm(
                `Yakin ingin mengubah Nomor AJU dari:<br><code>${escapeHtml(oldAju)}</code><br>menjadi:<br><code>${escapeHtml(newAju)}</code>?`,
                'Konfirmasi Rename AJU',
                'Ya, Ganti Nomor AJU',
                'Batal',
                'warning'
            );
            if (!ok) return;

            Swal.fire({
                title: 'Mengubah Nomor AJU...',
                html: `
                    <div class="app-loader-container" style="padding:15px 0;">
                        <div class="app-loader-icon-wrap" style="width:52px; height:52px; margin-bottom:12px;">
                            <div class="app-loader-spinner"></div>
                            <i class="fa-solid fa-pen app-loader-center-icon" style="font-size:20px; color:#1890ff;"></i>
                        </div>
                        <div style="font-size:12px; color:var(--text-muted); line-height:1.5;">
                            Memperbarui nomor AJU di seluruh tabel staging database...<br>
                            <b style="color:var(--text-heading); font-size:13px;">${escapeHtml(newAju)}</b>
                        </div>
                        <div class="app-loader-progress-track" style="margin-top:12px; max-width:260px;">
                            <div class="app-loader-progress-bar"></div>
                        </div>
                    </div>
                `,
                allowOutsideClick: false,
                showConfirmButton: false
            });

            const formData = new FormData();
            formData.append('action', 'rename_aju');
            formData.append('old_aju', oldAju);
            formData.append('new_aju', newAju);

            try {
                const res = await fetch('transfer.php', { method: 'POST', body: formData });
                const json = await res.json();
                Swal.close();
                if (json.status === 'OK') {
                    showSuccess(json.message);
                    closeModal('modalRenameAju');
                    loadList();
                } else {
                    showError(json.message);
                }
            } catch (err) {
                Swal.close();
                showError('Terjadi kesalahan: ' + err.message);
            }
        }

        async function deleteActiveAju(targetAju = null) {
            const ajuToDelete = targetAju || contextTargetAju || activeAju;
            if (!ajuToDelete) {
                showWarning('Silakan pilih salah satu dokumen AJU yang akan dihapus.');
                return;
            }

            // Validasi apakah dokumen sudah terkunci (masuk IT Inventory)
            const activeItem = rawHeaderData.find(d => d.nomor_aju === ajuToDelete);
            if (activeItem && parseInt(activeItem.cekit || 0, 10) > 0) {
                showWarning(
                    `Dokumen AJU <strong>${escapeHtml(ajuToDelete)}</strong> tidak dapat dihapus karena sudah dikunci (masuk ke IT Inventory).<br><br><small style="color:var(--text-muted);">Silakan lakukan <strong>Unposting IT Inventory</strong> terlebih dahulu untuk membuka kunci dokumen ini.</small>`,
                    'AJU Terkunci (IT Inventory)'
                );
                return;
            }

            const jmlBarang = parseInt(activeItem?.jml_barang ?? activeItem?.jml_brg ?? 0, 10);

            const resetGridAndRefresh = () => {
                activeAju = null;
                contextTargetAju = '';
                const gridDetail = document.getElementById('gridDetail');
                if (gridDetail) gridDetail.innerHTML = '<div class="empty-state">Pilih dokumen pabean untuk melihat rincian</div>';
                const selBanner = document.getElementById('selectedDocBanner');
                if (selBanner) selBanner.innerHTML = 'Dokumen Terpilih: <em>Belum ada yang dipilih</em>';
                loadList();
            };

            let confirmResult;
            if (jmlBarang > 0) {
                // Jika memiliki data barang: WAJIB konfirmasi dengan mengetik "YA"
                confirmResult = await Swal.fire({
                    title: 'Hapus Data Dokumen AJU?',
                    html: `
                        <div style="font-size:13px; text-align:left; line-height:1.5;">
                            <p>Apakah Anda yakin ingin menghapus data dokumen pengajuan ini?</p>
                            <div style="background:#fffbe6; padding:8px 12px; border-radius:6px; border:1px solid #ffe58f; margin:10px 0; font-family:monospace; font-size:13px; font-weight:700; color:#d46b08;">
                                AJU: ${escapeHtml(ajuToDelete)}
                            </div>
                            <div style="background:rgba(255, 77, 79, 0.08); padding:8px 12px; border-radius:6px; border:1px solid rgba(255, 77, 79, 0.2); margin:10px 0; font-size:12px; color:#cf1322;">
                                ⚠️ Dokumen ini memiliki <strong>${jmlBarang} data barang</strong>.
                            </div>
                            <p style="color:var(--text-muted, #8c8c8c); font-size:11.5px; margin-top:8px;">Data header, barang, entitas, dokumen, dan respon pabean pada staging database akan dibersihkan.</p>
                            <div style="margin-top:12px; font-weight:600; color:#ff4d4f;">
                                Ketik <span style="background:#ff4d4f; color:#fff; padding:1px 6px; border-radius:3px; letter-spacing:1px;">YA</span> untuk mengonfirmasi:
                            </div>
                        </div>
                    `,
                    input: 'text',
                    inputPlaceholder: 'Ketik YA di sini...',
                    inputAttributes: {
                        autocapitalize: 'characters',
                        autocomplete: 'off',
                        spellcheck: 'false'
                    },
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#ff4d4f',
                    cancelButtonColor: '#8c8c8c',
                    confirmButtonText: '🗑️ Ya, Hapus',
                    cancelButtonText: 'Batal',
                    reverseButtons: true,
                    inputValidator: (val) => {
                        if (!val || val.trim().toUpperCase() !== 'YA') {
                            return 'Wajib mengetik "YA" (huruf besar) untuk mengonfirmasi penghapusan.';
                        }
                    }
                });
            } else {
                // Dokumen tanpa barang: konfirmasi Yes / No langsung
                confirmResult = await Swal.fire({
                    title: 'Hapus Data Dokumen AJU?',
                    html: `
                        <div style="font-size:13px; text-align:left; line-height:1.5;">
                            <p>Apakah Anda yakin ingin menghapus data dokumen pengajuan ini?</p>
                            <div style="background:#fffbe6; padding:8px 12px; border-radius:6px; border:1px solid #ffe58f; margin:10px 0; font-family:monospace; font-size:13px; font-weight:700; color:#d46b08;">
                                AJU: ${escapeHtml(ajuToDelete)}
                            </div>
                            <div style="background:#f5f5f5; padding:6px 10px; border-radius:4px; margin:10px 0; font-size:12px; color:#595959;">
                                ℹ️ Dokumen ini tidak memiliki rincian barang (0 barang).
                            </div>
                            <p style="color:var(--text-muted, #8c8c8c); font-size:11.5px; margin-top:8px;">Data header, barang, entitas, dokumen, dan respon pabean pada staging database akan dibersihkan.</p>
                        </div>
                    `,
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonColor: '#ff4d4f',
                    cancelButtonColor: '#8c8c8c',
                    confirmButtonText: '🗑️ Ya, Hapus',
                    cancelButtonText: 'Batal',
                    reverseButtons: true
                });
            }

            if (!confirmResult.isConfirmed) return;

            Swal.fire({
                title: 'Menghapus Data AJU...',
                html: `Menghapus dokumen <strong>${escapeHtml(ajuToDelete)}</strong>...`,
                allowOutsideClick: false,
                showConfirmButton: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });

            try {
                const formData = new FormData();
                formData.append('action', 'delete_aju');
                formData.append('nomor_aju', ajuToDelete);
                formData.append('confirm', 'YA');

                const r = await fetch('transfer.php', { method: 'POST', body: formData });
                const res = await r.json();
                Swal.close();

                if (res.status === 'OK') {
                    showSuccess(res.message || `Data dokumen AJU ${ajuToDelete} berhasil dihapus.`);
                    resetGridAndRefresh();
                } else {
                    showError(res.message || 'Gagal menghapus data AJU.');
                }
            } catch (err) {
                Swal.close();
                showError('Terjadi kesalahan saat menghapus: ' + err.message);
            }
        }

        // -------------------------------------------------------------
        // RENDER CEISA GATEWAY RESPONSE (USER FRIENDLY & ERROR TABLE)
        // -------------------------------------------------------------
        function renderCeisaGatewayResponse(data, nomorAju, activeBc) {
            let payload = data;
            if (data && typeof data === 'object' && data.response !== undefined && data.response !== null) {
                payload = data.response;
            }

            // Status check
            let isSuccess = false;
            let statusBadgeText = 'UNKNOWN';

            // Check if inner payload has status
            const innerStatus = (payload && typeof payload === 'object' && payload.status) ? String(payload.status).toLowerCase().trim() : '';
            const outerStatus = (data && typeof data === 'object' && data.status) ? String(data.status).toLowerCase().trim() : '';

            if (innerStatus === 'ok' || innerStatus === 'success' || innerStatus === 'saved' || innerStatus === 'receive') {
                isSuccess = true;
                statusBadgeText = (payload.status || 'BERHASIL').toUpperCase();
            } else if (innerStatus === 'failed' || innerStatus === 'reject' || innerStatus === 'error' || outerStatus === 'error') {
                isSuccess = false;
                statusBadgeText = (payload?.status || data?.status || 'GAGAL / REJECT').toUpperCase();
            } else if (outerStatus === 'ok' && !innerStatus) {
                const msgStr = JSON.stringify(payload || '');
                if (msgStr.includes('invalid') || msgStr.includes('error') || msgStr.includes('failed') || msgStr.includes('is required')) {
                    isSuccess = false;
                    statusBadgeText = 'DITOLAK';
                } else {
                    isSuccess = true;
                    statusBadgeText = 'BERHASIL';
                }
            } else if (outerStatus === 'raw') {
                isSuccess = false;
                statusBadgeText = 'RESPON MENTAH';
            }

            // Extract message(s)
            let rawMessages = [];
            if (payload && payload.message) {
                if (Array.isArray(payload.message)) {
                    rawMessages = payload.message;
                } else {
                    rawMessages = [String(payload.message)];
                }
            } else if (data && data.message) {
                if (Array.isArray(data.message)) {
                    rawMessages = data.message;
                } else {
                    rawMessages = [String(data.message)];
                }
            } else if (data && data.raw_response) {
                rawMessages = [String(data.raw_response)];
            }

            if (rawMessages.length === 0) {
                rawMessages = [isSuccess ? 'Dokumen berhasil diterima oleh CEISA 4.0' : 'Tidak ada rincian pesan dari server.'];
            }

            // Dictionary for CEISA fields -> Indonesian
            const fieldDict = {
                'tanggalDaftarDokAsal': 'Tanggal Daftar Dok Asal',
                'nomorDaftarDokAsal': 'Nomor Daftar Dok Asal',
                'kodeDokumenAsal': 'Kode Dokumen Asal',
                'nomorAjuDokAsal': 'Nomor AJU Dok Asal',
                'seriBahanBaku': 'Seri Bahan Baku',
                'seriBarang': 'Seri Barang',
                'seri': 'Nomor Seri',
                'kodeBarang': 'Kode Barang',
                'uraianBarang': 'Uraian Barang',
                'uraian': 'Uraian Barang',
                'posTarif': 'HS Code / Pos Tarif',
                'kodeSatuanBarang': 'Kode Satuan Barang',
                'kodeSatuan': 'Kode Satuan',
                'jumlahSatuan': 'Jumlah Satuan',
                'hargaPenyerahan': 'Harga Penyerahan',
                'hargaCif': 'Nilai CIF',
                'cif': 'Nilai CIF',
                'fob': 'Nilai FOB',
                'asuransi': 'Nilai Asuransi',
                'freight': 'Nilai Freight',
                'nilaiBarang': 'Nilai Barang',
                'nomorDokumen': 'Nomor Dokumen',
                'tanggalDokumen': 'Tanggal Dokumen',
                'kodeDokumen': 'Jenis / Kode Dokumen',
                'kodeEntitas': 'Kode Peran Entitas',
                'nomorIdentitas': 'Nomor NPWP / NIK Entitas',
                'namaEntitas': 'Nama Perusahaan / Entitas',
                'alamatEntitas': 'Alamat Entitas',
                'kodeKantor': 'Kantor Bea Cukai',
                'kodeKantorBongkar': 'Kantor Bongkar',
                'kodeKantorTujuan': 'Kantor Tujuan',
                'kodeValuta': 'Valuta / Mata Uang',
                'ndpbm': 'Kurs NDPBM',
                'bruto': 'Berat Kotor (Bruto)',
                'netto': 'Berat Bersih (Netto)',
                'volume': 'Volume',
                'kodeNegara': 'Negara',
                'kodeCaraAngkut': 'Cara Pengangkutan',
                'namaPengangkut': 'Nama Sarana Pengangkut',
                'nomorPengangkut': 'Nomor Pengangkut (Voyage/Flight)'
            };

            function humanizeField(f) {
                if (!f) return '-';
                if (fieldDict[f]) return fieldDict[f];
                return f.replace(/([A-Z])/g, ' $1').replace(/^./, str => str.toUpperCase());
            }

            function humanizePath(pathStr) {
                if (!pathStr || pathStr === '$') return 'Dokumen Utama (Header)';
                let clean = pathStr.replace(/^\$\.?/, '');
                let parts = clean.split('.');
                let labels = [];
                for (let p of parts) {
                    let m = p.match(/^([a-zA-Z0-9_]+)(?:\[(\d+)\])?$/);
                    if (m) {
                        let name = m[1];
                        let idx = m[2] !== undefined ? (parseInt(m[2]) + 1) : null;
                        let lbl = name;
                        if (name === 'barang') lbl = 'Barang #' + idx;
                        else if (name === 'bahanBaku') lbl = 'Bahan Baku #' + idx;
                        else if (name === 'dokumen') lbl = 'Dokumen #' + idx;
                        else if (name === 'entitas') lbl = 'Entitas #' + idx;
                        else if (name === 'kemasan') lbl = 'Kemasan #' + idx;
                        else if (name === 'kontainer') lbl = 'Kontainer #' + idx;
                        else if (name === 'pengangkut') lbl = 'Pengangkut #' + idx;
                        else if (name === 'header') lbl = 'Header';
                        else lbl = humanizeField(name) + (idx ? ' #' + idx : '');
                        labels.push(lbl);
                    } else {
                        labels.push(p);
                    }
                }
                return labels.join(' <span style="color:#bfbfbf;">➔</span> ');
            }

            function parseMessage(raw) {
                let text = String(raw).trim();
                let m = text.match(/^\$?\.?([a-zA-Z0-9_\[\].]+?)(?:\.([a-zA-Z0-9_]+))?:\s*(.*)$/);
                if (m) {
                    let path = m[1];
                    let field = m[2] || '';
                    let detail = m[3] || '';
                    if (!field && !path.endsWith(']')) {
                        let parts = path.split('.');
                        field = parts.pop();
                        path = parts.join('.');
                    }
                    return {
                        location: humanizePath(path),
                        fieldRaw: field,
                        fieldName: humanizeField(field),
                        detail: detail
                    };
                }
                return {
                    location: 'Gateway CEISA',
                    fieldRaw: '',
                    fieldName: '-',
                    detail: text
                };
            }

            function analyzeSolution(issue) {
                let d = issue.detail.toLowerCase();
                let f = (issue.fieldRaw || '').toLowerCase();

                if (d.includes('invalid date')) {
                    let dateMatch = issue.detail.match(/(\d{4})-(\d{1,2})-(\d{1,2})/);
                    if (dateMatch && parseInt(dateMatch[2]) > 12) {
                        return `<span style="color:#cf1322; font-weight:600;"><i class="fa-solid fa-triangle-exclamation"></i> Format Tanggal Terbalik:</span> Posisi Bulan & Hari tertukar (<code>${dateMatch[0]}</code>). Seharusnya <code>${dateMatch[1]}-${dateMatch[3].padStart(2,'0')}-${dateMatch[2].padStart(2,'0')}</code>. Tanggal di database telah dinormalisasi secara otomatis.`;
                    }
                    return '<span style="color:#cf1322; font-weight:600;">Format Tanggal Salah:</span> Gunakan format standar <code>YYYY-MM-DD</code> (contoh: <code>2026-08-31</code>).';
                }
                if (d.includes('is missing but it is required') || d.includes('is required')) {
                    return `Kolom <strong>${issue.fieldName}</strong> wajib diisi dan tidak boleh dikosongkan.`;
                }
                if (d.includes('kodedokumen tidak dikenali') && (activeBc === '613' || activeBc === '611' || activeBc === '612')) {
                    return `<strong>Khusus Dokumen PPKEK (${activeBc}):</strong> CEISA OpenAPI hanya menerima BC standar. Gunakan menu <strong>Posting INSW</strong> untuk dokumen ini.`;
                }
                if (d.includes('unauthorized') || d.includes('token expired') || d.includes('invalid token')) {
                    return 'Token sesi Bea Cukai telah kedaluwarsa. Sistem perlu melakukan refresh token login CEISA.';
                }
                if (d.includes('enum') || d.includes('is not one of')) {
                    return `Nilai pada kolom <strong>${issue.fieldName}</strong> tidak sesuai dengan tabel referensi resmi Bea Cukai.`;
                }
                return 'Periksa kembali data pada tab terkait di Editor AJU.';
            }

            // Build HTML
            let html = '';

            if (isSuccess) {
                html += `
                    <div style="background:#f6ffed; border:1px solid #b7eb8f; border-radius:8px; padding:16px 18px; margin-bottom:14px; display:flex; align-items:flex-start; gap:12px;">
                        <div style="font-size:26px; line-height:1; color:#52c41a;">&#9989;</div>
                        <div style="flex:1;">
                            <div style="font-size:14px; font-weight:700; color:#276722; margin-bottom:4px;">Berhasil Terkirim ke Portal CEISA 4.0!</div>
                            <div style="font-size:11.5px; color:#595959; margin-bottom:6px;">
                                <strong>Nomor AJU:</strong> <code style="color:#096dd9; font-size:12px;">${escapeHtml(nomorAju || '-')}</code>
                                &nbsp;&nbsp;|&nbsp;&nbsp; <strong>Status:</strong> <span style="background:#52c41a; color:#fff; padding:1px 6px; border-radius:4px; font-size:10px; font-weight:600;">${statusBadgeText}</span>
                            </div>
                            <div style="font-size:11.5px; color:#389e0d; background:#fff; border:1px solid #d9f7be; border-radius:4px; padding:8px 10px;">
                                ${escapeHtml(rawMessages.join(' | '))}
                            </div>
                        </div>
                    </div>
                `;
            } else {
                html += `
                    <div style="background:#fff2f0; border:1px solid #ffccc7; border-radius:8px; padding:16px 18px; margin-bottom:14px; display:flex; align-items:flex-start; gap:12px;">
                        <div style="font-size:26px; line-height:1; color:#ff4d4f;">&#10060;</div>
                        <div style="flex:1;">
                            <div style="font-size:14px; font-weight:700; color:#cf1322; margin-bottom:4px;">Validasi Ditolak oleh Gateway CEISA 4.0</div>
                            <div style="font-size:11.5px; color:#595959; margin-bottom:6px;">
                                <strong>Nomor AJU:</strong> <code style="color:#d4380d; font-size:12px;">${escapeHtml(nomorAju || '-')}</code>
                                &nbsp;&nbsp;|&nbsp;&nbsp; <strong>Respon Gateway:</strong> <span style="background:#ff4d4f; color:#fff; padding:1px 6px; border-radius:4px; font-size:10px; font-weight:600;">${statusBadgeText}</span>
                            </div>
                            <div style="font-size:11px; color:#8c8c8c;">
                                Ditemukan <strong style="color:#cf1322;">${rawMessages.length} kendala validasi data</strong> yang belum memenuhi aturan skema Bea Cukai.
                            </div>
                        </div>
                    </div>
                `;

                // Render error table
                html += `
                    <div style="border:1px solid #f0f0f0; border-radius:6px; overflow:hidden; margin-bottom:12px; box-shadow:0 1px 2px rgba(0,0,0,0.03);">
                        <div style="background:#fafafa; padding:8px 12px; border-bottom:1px solid #e8e8e8; font-weight:700; font-size:11.5px; color:#262626; display:flex; align-items:center; justify-content:space-between;">
                            <span><i class="fa-solid fa-list-check" style="color:#1890ff; margin-right:5px;"></i> Rincian Kesalahan Validasi (${rawMessages.length} Item)</span>
                            <span style="font-size:10.5px; color:#8c8c8c; font-weight:normal;">Periksa dan perbaiki kolom di bawah ini</span>
                        </div>
                        <div style="max-height:260px; overflow-y:auto;">
                            <table style="width:100%; border-collapse:collapse; font-size:11px; text-align:left;">
                                <thead>
                                    <tr style="background:#f5f5f5; color:#595959; border-bottom:1px solid #e8e8e8;">
                                        <th style="padding:6px 8px; width:30px; text-align:center;">#</th>
                                        <th style="padding:6px 8px; width:160px;">Lokasi Data</th>
                                        <th style="padding:6px 8px; width:140px;">Kolom / Field</th>
                                        <th style="padding:6px 8px;">Pesan Validasi</th>
                                        <th style="padding:6px 8px; width:240px;">Saran Solusi & Penjelasan</th>
                                    </tr>
                                </thead>
                                <tbody>
                `;

                rawMessages.forEach((msg, idx) => {
                    const parsed = parseMessage(msg);
                    const solution = analyzeSolution(parsed);
                    const rowBg = idx % 2 === 0 ? '#ffffff' : '#fafafa';
                    html += `
                        <tr style="background:${rowBg}; border-bottom:1px solid #f0f0f0; vertical-align:top;">
                            <td style="padding:7px 8px; text-align:center; color:#8c8c8c; font-weight:600;">${idx + 1}</td>
                            <td style="padding:7px 8px; font-weight:600; color:#1890ff;">${parsed.location}</td>
                            <td style="padding:7px 8px;">
                                <div style="font-weight:600; color:#262626;">${escapeHtml(parsed.fieldName)}</div>
                                ${parsed.fieldRaw ? `<code style="font-size:9.5px; color:#8c8c8c;">${escapeHtml(parsed.fieldRaw)}</code>` : ''}
                            </td>
                            <td style="padding:7px 8px; color:#cf1322; word-break:break-word;">
                                ${escapeHtml(parsed.detail)}
                            </td>
                            <td style="padding:7px 8px; color:#595959; line-height:1.4;">
                                ${solution}
                            </td>
                        </tr>
                    `;
                });

                html += `
                                </tbody>
                            </table>
                        </div>
                    </div>
                `;

                html += `
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
                        <a href="editor.php?nomor_aju=${encodeURIComponent(nomorAju || '')}" target="_blank" class="ant-btn ant-btn-sm" style="display:inline-flex; align-items:center; gap:5px; background:#1890ff; color:#fff; border:none; text-decoration:none; padding:4px 10px; border-radius:4px; font-size:11px; font-weight:600;">
                            <i class="fa-solid fa-pen-to-square"></i> Buka di Editor AJU
                        </a>
                        <span style="font-size:10.5px; color:#8c8c8c;">💡 Setelah diedit, simpan lalu ulangi proses transfer.</span>
                    </div>
                `;
            }

            // Collapsible raw JSON
            const rawDisplay = typeof payload === 'object' ? JSON.stringify(payload, null, 2) : String(payload);
            html += `
                <details style="background:#f9f9f9; border:1px solid #e8e8e8; border-radius:6px; padding:6px 10px; margin-top:8px;">
                    <summary style="cursor:pointer; font-size:11px; font-weight:600; color:#595959; outline:none;">
                        <i class="fa-solid fa-code" style="color:#8c8c8c; margin-right:4px;"></i> Lihat Respon Teknis Asli (JSON Gateway)
                    </summary>
                    <pre class="code-view" style="margin-top:6px; max-height:200px; font-size:10.5px; background:#1e1e1e; color:#d4d4d4; padding:8px; border-radius:4px; overflow-x:auto;">${escapeHtml(rawDisplay)}</pre>
                </details>
            `;

            return html;
        }

        async function transferActiveAju() {
            if (!activeAju) {
                showWarning('Silakan pilih salah satu dokumen yang akan ditransfer.');
                return;
            }

            // Peringatan otomatis jika dokumen bertipe PPKEK / KPBPB (Sementara dinonaktifkan karena API INSW belum tersedia)
            /*
            if (activeBc === '613' || activeBc === '611' || activeBc === '612') {
                const swalCheck = await Swal.fire({
                    title: 'Dokumen PPKEK Terdeteksi',
                    html: `Dokumen <strong>${escapeHtml(activeAju)}</strong> adalah jenis <strong>PPKEK [${escapeHtml(activeBc)}]</strong>.<br><br>` +
                          `Dokumen ini diproses melalui <strong>Lembaga National Single Window (INSW / LNSW)</strong>, bukan API CEISA 4.0 biasa.<br><br>` +
                          `Apakah Anda ingin beralih ke <strong>Posting INSW</strong>?`,
                    icon: 'info',
                    showCancelButton: true,
                    confirmButtonText: '🌐 Ya, Posting INSW',
                    cancelButtonText: 'Tetap Transfer CEISA 4.0',
                    confirmButtonColor: '#722ed1',
                    cancelButtonColor: '#8c8c8c'
                });
                if (swalCheck.isConfirmed) {
                    postInswActiveAju();
                    return;
                }
            }
            */

            const ok = await showConfirm(
                `Apakah Anda yakin ingin mentransfer dokumen AJU <strong>${escapeHtml(activeAju)}</strong> ke Portal CEISA 4.0?`,
                'Konfirmasi Transfer CEISA 4.0',
                'Ya, Transfer Sekarang',
                'Batal',
                'info'
            );
            if (!ok) return;

            const modal = document.getElementById('modalTransferResult');
            const content = document.getElementById('transferResultContent');
            const headerTitle = modal.querySelector('.modal-header h3');
            const btnFinish = document.getElementById('btnTransferFinish');
            const btnCloseX = document.getElementById('btnTransferCloseX');

            if (headerTitle) {
                headerTitle.innerHTML = '&#128640; Transfer Dokumen ke Portal CEISA 4.0';
            }

            // Atur status loading pada tombol modal agar tidak bisa ditutup sebelum respon selesai
            if (btnFinish) {
                btnFinish.disabled = true;
                btnFinish.style.opacity = '0.65';
                btnFinish.style.cursor = 'not-allowed';
                btnFinish.innerHTML = '<span class="spinner"></span> Memproses Transfer...';
            }
            if (btnCloseX) {
                btnCloseX.disabled = true;
                btnCloseX.style.opacity = '0.35';
                btnCloseX.style.pointerEvents = 'none';
            }

            // Timer aktif detik berjalan & Live Pipeline Stage Updater
            let elapsedSec = 0;
            let currentStage = 1;
            const timerInterval = setInterval(() => {
                elapsedSec++;
                const mm = String(Math.floor(elapsedSec / 60)).padStart(2, '0');
                const ss = String(elapsedSec % 60).padStart(2, '0');
                const timerEl = document.getElementById('transferTimerCounter');
                if (timerEl) timerEl.innerText = `${mm}:${ss}`;

                // Live dynamic pipeline stages
                const statusMsg = document.getElementById('transferStatusMessage');
                const step1 = document.getElementById('pipeStep1');
                const line1 = document.getElementById('pipeLine1');
                const step2 = document.getElementById('pipeStep2');
                const line2 = document.getElementById('pipeLine2');
                const step3 = document.getElementById('pipeStep3');

                if (elapsedSec >= 1 && currentStage === 1) {
                    currentStage = 2;
                    if (step1) { step1.classList.remove('active'); step1.classList.add('done'); }
                    if (line1) line1.classList.add('active');
                    if (step2) step2.classList.add('active');
                    if (statusMsg) statusMsg.innerHTML = 'Melakukan otentikasi Bearer Token & enkripsi sesi Bea Cukai...';
                }
                if (elapsedSec >= 2 && currentStage === 2) {
                    currentStage = 3;
                    if (step2) { step2.classList.remove('active'); step2.classList.add('done'); }
                    if (line2) line2.classList.add('active');
                    if (step3) step3.classList.add('active');
                    if (statusMsg) statusMsg.innerHTML = 'Mengirim transmisi ke API Gateway Bea Cukai & memverifikasi respon...';
                }
            }, 1000);

            content.innerHTML = `
                <div class="app-loader-container">
                    <div class="app-loader-icon-wrap">
                        <div class="app-loader-aura"></div>
                        <div class="app-loader-orbit"></div>
                        <div class="app-loader-spinner"></div>
                        <div class="app-loader-spinner-inner"></div>
                        <div class="app-loader-center-disc">
                            <i class="fa-solid fa-rocket app-loader-center-icon"></i>
                        </div>
                    </div>

                    <div class="app-loader-title">Transmisi Dokumen ke Portal CEISA 4.0</div>

                    <div class="app-loader-doc-card">
                        <span class="meta-bc">BC ${escapeHtml(activeBc || '25')}</span>
                        <span class="meta-aju">${escapeHtml(activeAju)}</span>
                    </div>

                    <div class="app-pipeline-container">
                        <div class="app-pipeline-step active" id="pipeStep1">
                            <div class="pipeline-circle"><i class="fa-solid fa-file-shield"></i></div>
                            <span class="pipeline-label">1. Validasi Data</span>
                        </div>
                        <div class="app-pipeline-line" id="pipeLine1">
                            <div class="line-flow"></div>
                        </div>
                        <div class="app-pipeline-step" id="pipeStep2">
                            <div class="pipeline-circle"><i class="fa-solid fa-key"></i></div>
                            <span class="pipeline-label">2. Otentikasi Sesi</span>
                        </div>
                        <div class="app-pipeline-line" id="pipeLine2">
                            <div class="line-flow"></div>
                        </div>
                        <div class="app-pipeline-step" id="pipeStep3">
                            <div class="pipeline-circle"><i class="fa-solid fa-satellite-dish"></i></div>
                            <span class="pipeline-label">3. Transmisi Gateway</span>
                        </div>
                    </div>

                    <div class="app-loader-desc" id="transferStatusMessage">
                        Mempersiapkan struktur data dokumen, verifikasi entitas & tarif pabean...
                    </div>

                    <div class="app-loader-progress-track">
                        <div class="app-loader-progress-bar"></div>
                    </div>

                    <div class="app-loader-cyber-timer">
                        <span class="live-dot"></span>
                        <span style="font-size:10px; font-weight:700; letter-spacing:0.5px;">LIVE TRANSMISSION</span>
                        <span style="opacity:0.4;">|</span>
                        <i class="fa-regular fa-clock" style="font-size:11px;"></i>
                        <span id="transferTimerCounter" style="font-family:ui-monospace,SFMono-Regular,Consolas,monospace; font-weight:700;">00:00</span>
                    </div>
                </div>
            `;
            modal.style.display = 'flex';

            const cmpId = document.getElementById('filterCmp')?.value || '';
            const formData = new FormData();
            formData.append('action', 'transfer');
            formData.append('nomor_aju', activeAju);
            formData.append('cmp_id', cmpId);

            try {
                const res = await fetch('transfer.php', { method: 'POST', body: formData });
                const text = await res.text();
                let json;
                try {
                    json = JSON.parse(text);
                } catch (e) {
                    json = { status: 'ERROR', message: text || 'Respon server tidak valid' };
                }
                content.innerHTML = renderCeisaGatewayResponse(json, activeAju, activeBc);
            } catch (err) {
                content.innerHTML = renderCeisaGatewayResponse({ status: 'ERROR', message: err.message }, activeAju, activeBc);
            } finally {
                clearInterval(timerInterval);
                if (btnFinish) {
                    btnFinish.disabled = false;
                    btnFinish.style.opacity = '1';
                    btnFinish.style.cursor = 'pointer';
                    btnFinish.innerHTML = 'Selesai';
                }
                if (btnCloseX) {
                    btnCloseX.disabled = false;
                    btnCloseX.style.opacity = '1';
                    btnCloseX.style.pointerEvents = 'auto';
                }
            }
        }

        async function postInswActiveAju() {
            if (!activeAju) {
                showWarning('Silakan pilih salah satu dokumen yang akan diposting ke INSW.');
                return;
            }

            let confirmMsg = `Apakah Anda yakin ingin memposting dokumen AJU <strong>${escapeHtml(activeAju)}</strong> (PPKEK [${escapeHtml(activeBc || '613')}]) ke <strong>Portal INSW / LNSW</strong>?`;
            let confirmTitle = 'Konfirmasi Posting INSW (PPKEK)';
            let confirmIcon = 'question';

            if (activeBc && activeBc !== '613' && activeBc !== '611' && activeBc !== '612') {
                confirmMsg = `Dokumen <strong>${escapeHtml(activeAju)}</strong> adalah jenis <strong>BC ${escapeHtml(activeBc)}</strong> (umumnya diproses melalui Transfer CEISA 4.0).<br><br>Apakah Anda yakin tetap ingin memposting ke gateway INSW?`;
                confirmTitle = 'Perhatian: Bukan Dokumen KEK';
                confirmIcon = 'warning';
            }

            const ok = await showConfirm(
                confirmMsg,
                confirmTitle,
                '🌐 Ya, Posting INSW',
                'Batal',
                confirmIcon
            );
            if (!ok) return;

            const modal = document.getElementById('modalTransferResult');
            const content = document.getElementById('transferResultContent');
            const headerTitle = modal.querySelector('.modal-header h3');
            const btnFinish = document.getElementById('btnTransferFinish');
            const btnCloseX = document.getElementById('btnTransferCloseX');

            if (headerTitle) {
                headerTitle.innerHTML = '&#127760; Hasil Posting Dokumen ke Portal INSW (PPKEK / LNSW)';
            }

            // Atur status loading pada tombol modal agar tidak bisa ditutup sebelum respon selesai
            if (btnFinish) {
                btnFinish.disabled = true;
                btnFinish.style.opacity = '0.65';
                btnFinish.style.cursor = 'not-allowed';
                btnFinish.innerHTML = '<span class="spinner"></span> Menghubungi INSW...';
            }
            if (btnCloseX) {
                btnCloseX.disabled = true;
                btnCloseX.style.opacity = '0.35';
                btnCloseX.style.pointerEvents = 'none';
            }

            let elapsedInswSec = 0;
            const timerInswInterval = setInterval(() => {
                elapsedInswSec++;
                const mm = String(Math.floor(elapsedInswSec / 60)).padStart(2, '0');
                const ss = String(elapsedInswSec % 60).padStart(2, '0');
                const timerEl = document.getElementById('inswTimerCounter');
                if (timerEl) timerEl.innerText = `${mm}:${ss}`;
            }, 1000);

            content.innerHTML = `
                <div class="app-loader-container">
                    <div class="app-loader-icon-wrap">
                        <div class="app-loader-aura insw"></div>
                        <div class="app-loader-orbit insw"></div>
                        <div class="app-loader-spinner insw"></div>
                        <div class="app-loader-spinner-inner insw"></div>
                        <div class="app-loader-center-disc">
                            <i class="fa-solid fa-globe app-loader-center-icon" style="color:#722ed1;"></i>
                        </div>
                    </div>

                    <div class="app-loader-title" style="color:#722ed1;">Transmisi Dokumen ke Portal INSW (LNSW)</div>

                    <div class="app-loader-doc-card">
                        <span class="meta-bc insw">PPKEK ${escapeHtml(activeBc || '613')}</span>
                        <span class="meta-aju">${escapeHtml(activeAju)}</span>
                    </div>

                    <div class="app-pipeline-container">
                        <div class="app-pipeline-step active" id="inswPipeStep1">
                            <div class="pipeline-circle"><i class="fa-solid fa-file-invoice"></i></div>
                            <span class="pipeline-label">1. Validasi PPKEK</span>
                        </div>
                        <div class="app-pipeline-line active" id="inswPipeLine1">
                            <div class="line-flow" style="width:100%; background:linear-gradient(90deg, #722ed1, #13c2c2);"></div>
                        </div>
                        <div class="app-pipeline-step active" id="inswPipeStep2">
                            <div class="pipeline-circle" style="border-color:#722ed1; color:#722ed1;"><i class="fa-solid fa-network-wired"></i></div>
                            <span class="pipeline-label" style="color:#722ed1;">2. Gateway LNSW</span>
                        </div>
                    </div>

                    <div class="app-loader-desc">
                        Sedang memvalidasi struktur dokumen PPKEK/FTZ dan transmisi ke API Gateway INSW...
                    </div>

                    <div class="app-loader-progress-track">
                        <div class="app-loader-progress-bar insw"></div>
                    </div>

                    <div class="app-loader-cyber-timer">
                        <span class="live-dot" style="background:#722ed1; box-shadow:0 0 8px #722ed1;"></span>
                        <span style="font-size:10px; font-weight:700; letter-spacing:0.5px;">INSW GATEWAY</span>
                        <span style="opacity:0.4;">|</span>
                        <i class="fa-regular fa-clock" style="font-size:11px;"></i>
                        <span id="inswTimerCounter" style="font-family:ui-monospace,SFMono-Regular,Consolas,monospace; font-weight:700;">00:00</span>
                    </div>
                </div>
            `;
            modal.style.display = 'flex';

            const cmpId = document.getElementById('filterCmp')?.value || '';
            const formData = new FormData();
            formData.append('action', 'transfer_insw');
            formData.append('nomor_aju', activeAju);
            formData.append('cmp_id', cmpId);

            try {
                const res = await fetch('transfer.php', { method: 'POST', body: formData });
                const text = await res.text();
                let json;
                try {
                    json = JSON.parse(text);
                } catch (e) {
                    json = { status: 'ERROR', message: text || 'Respon server tidak valid' };
                }

                if (json.status === 'OK') {
                    content.innerHTML = `
                        <div style="background:#f6ffed; border:1px solid #b7eb8f; border-radius:6px; padding:12px; margin-bottom:12px;">
                            <div style="color:#52c41a; font-weight:700; font-size:13px; margin-bottom:4px;">&#9989; Berhasil Ditransfer ke Gateway INSW!</div>
                            <div style="font-size:11px; color:#595959;">Dokumen PPKEK [${escapeHtml(json.kode_dokumen || activeBc)}] berhasil diterima oleh gateway LNSW.</div>
                        </div>
                        <p><strong>Nomor AJU:</strong> ${escapeHtml(json.nomor_aju || activeAju)}</p>
                        <pre class="code-view" style="max-height:260px;">${JSON.stringify(json.response || json, null, 2)}</pre>
                    `;
                } else if (json.status === 'READY_INSW') {
                    const rawJsonStr = json.raw_json || JSON.stringify(json.json_payload || {}, null, 2);
                    window._lastInswJson = rawJsonStr;
                    window._lastInswAju = json.nomor_aju || activeAju;

                    content.innerHTML = `
                        <div style="background:#f9f0ff; border:1px solid #d3adf7; border-radius:6px; padding:12px; margin-bottom:12px;">
                            <div style="color:#722ed1; font-weight:700; font-size:12.5px; margin-bottom:4px;">
                                🌐 Dokumen PPKEK [${escapeHtml(json.kode_dokumen || '613')}] Siap untuk INSW
                            </div>
                            <div style="font-size:11px; color:#595959; line-height:1.5;">
                                Dokumen ini dikelola langsung oleh <strong>Lembaga National Single Window (LNSW)</strong>.<br>
                                Data JSON resmi PPKEK telah berhasil dibangun langsung dari database.
                            </div>
                        </div>

                        <div style="background:#fffbe6; border:1px solid #ffe58f; border-radius:6px; padding:10px; margin-bottom:12px; font-size:11px; line-height:1.5;">
                            <strong>💡 Catatan Akun & Transmisi INSW:</strong>
                            <ul style="margin:4px 0 0 16px; padding:0;">
                                <li><strong>Akun Portal Web (kek.insw.go.id):</strong> Dapat menggunakan akun SSO Kemenkeu / NPWP yang sama dengan CEISA 4.0.</li>
                                <li><strong>Akun API Host-to-Host (H2H):</strong> Memerlukan <em>Client ID & Secret</em> atau Bearer Token terdaftar di LNSW (terpisah dari OpenApi Bea Cukai).</li>
                            </ul>
                        </div>

                        <div style="display:flex; gap:8px; margin-bottom:10px; flex-wrap:wrap;">
                            <button type="button" class="ant-btn ant-btn-insw ant-btn-sm" onclick="copyInswPayload()">
                                📋 Salin JSON INSW
                            </button>
                            <button type="button" class="ant-btn ant-btn-sm" onclick="downloadInswPayload()">
                                📥 Unduh File JSON
                            </button>
                            <a href="https://kek.insw.go.id" target="_blank" class="ant-btn ant-btn-sm" style="display:inline-flex; align-items:center; gap:4px; text-decoration:none; color:inherit;">
                                ↗️ Buka Portal KEK INSW
                            </a>
                        </div>

                        <p style="margin-bottom:4px;"><strong>Preview Data JSON PPKEK (${escapeHtml(json.nomor_aju || activeAju)}):</strong></p>
                        <pre class="code-view" style="max-height:220px; font-size:10px;">${escapeHtml(rawJsonStr)}</pre>
                    `;
                } else {
                    content.innerHTML = `
                        <div style="background:#fff2f0; border:1px solid #ffccc7; border-radius:6px; padding:12px; margin-bottom:12px;">
                            <div style="color:#f5222d; font-weight:700; font-size:12.5px; margin-bottom:4px;">&#9888;&#65039; Respon Gateway INSW:</div>
                            <div style="font-size:11px; color:#595959;">${escapeHtml(json.message || 'Gagal memproses pengiriman ke INSW.')}</div>
                        </div>
                        <p><strong>Nomor AJU:</strong> ${escapeHtml(json.nomor_aju || activeAju)}</p>
                        <pre class="code-view" style="max-height:260px;">${escapeHtml(json.raw_response || JSON.stringify(json, null, 2))}</pre>
                    `;
                }
            } catch (err) {
                content.innerHTML = `
                    <div style="background:#fff2f0; border:1px solid #ffccc7; border-radius:6px; padding:12px; margin-bottom:12px;">
                        <div style="color:#f5222d; font-weight:700;">&#10060; Terjadi Kesalahan Jaringan / Server:</div>
                        <p style="margin-top:4px;">${escapeHtml(err.message)}</p>
                    </div>
                `;
            } finally {
                clearInterval(timerInswInterval);
                if (btnFinish) {
                    btnFinish.disabled = false;
                    btnFinish.style.opacity = '1';
                    btnFinish.style.cursor = 'pointer';
                    btnFinish.innerHTML = 'Selesai';
                }
                if (btnCloseX) {
                    btnCloseX.disabled = false;
                    btnCloseX.style.opacity = '1';
                    btnCloseX.style.pointerEvents = 'auto';
                }
            }
        }

        function copyInswPayload() {
            if (!window._lastInswJson) return;
            navigator.clipboard.writeText(window._lastInswJson).then(() => {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: 'JSON Dokumen INSW disalin ke clipboard!',
                    showConfirmButton: false,
                    timer: 2000
                });
            }).catch(() => {
                showWarning('Gagal menyalin ke clipboard.');
            });
        }

        function downloadInswPayload() {
            if (!window._lastInswJson) return;
            const filename = (window._lastInswAju ? 'PPKEK_' + window._lastInswAju : 'PPKEK_613') + '.json';
            const blob = new Blob([window._lastInswJson], { type: 'application/json' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = filename;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
        }

        function closeModal(id) {
            document.getElementById(id).style.display = 'none';
        }

        function escapeHtml(text) {
            if (!text) return '';
            return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        window.onload = function() {
            initRekapDraggable();
            const tgl1 = document.getElementById('filterTgl1');
            const tgl2 = document.getElementById('filterTgl2');
            if (tgl1) {
                tgl1.addEventListener('input', () => {
                    document.querySelectorAll('.btn-quick-date').forEach(b => b.classList.remove('active'));
                });
            }
            if (tgl2) {
                tgl2.addEventListener('input', () => {
                    document.querySelectorAll('.btn-quick-date').forEach(b => b.classList.remove('active'));
                });
            }
            loadList();
        };
    
        // =========================================================================
        // POSTING ALL DOKUMEN & AUTO BALANCING STOK
        // =========================================================================
        function getBcBadgeClass(bc) { return ''; }
        let currentPaDirection = 'inbound';
        let currentPaData = null;

        async function openPostingAllModal(direction = 'inbound') {
            closeRowContextMenu();
            currentPaDirection = direction;
            const modal = document.getElementById('modalPostingAll');
            const title = document.getElementById('paModalTitle');
            const loading = document.getElementById('paLoadingArea');
            const content = document.getElementById('paContentArea');
            const btnExec = document.getElementById('btnPaExecute');
            const optArea = document.getElementById('paOptionArea');
            const boxDeficit = document.getElementById('paKpiBoxDeficit');
            const tabDeficit = document.getElementById('btnPaTabDeficit');

            modal.style.display = 'flex';
            loading.style.display = 'block';
            content.style.display = 'none';
            btnExec.disabled = true;

            if (direction === 'inbound') {
                title.innerHTML = '<i class="fa-solid fa-cloud-arrow-down" style="color:#08979c;"></i> Posting All Dokumen Pemasukan ke IT Inventory (1A)';
                btnExec.className = 'ant-btn';
                btnExec.style.background = '#08979c';
                btnExec.style.borderColor = '#08979c';
                btnExec.style.color = '#fff';
                btnExec.innerHTML = '<i class="fa-solid fa-cloud-arrow-down" style="margin-right:4px;"></i> Jalankan Posting All Pemasukan';
                optArea.style.display = 'none';
                boxDeficit.style.display = 'none';
                tabDeficit.style.display = 'none';
            } else {
                title.innerHTML = '<i class="fa-solid fa-scale-balanced" style="color:#722ed1;"></i> Posting All Dokumen Pengeluaran (Auto Balancing Stok)';
                btnExec.className = 'ant-btn';
                btnExec.style.background = '#722ed1';
                btnExec.style.borderColor = '#722ed1';
                btnExec.style.color = '#fff';
                btnExec.innerHTML = '<i class="fa-solid fa-scale-balanced" style="margin-right:4px;"></i> Jalankan Posting All Pengeluaran';
                optArea.style.display = 'block';
                boxDeficit.style.display = 'block';
                tabDeficit.style.display = 'inline-flex';
            }

            switchPaTab('ready');

            try {
                const formData = new FormData();
                formData.append('action', 'preview_post_all');
                formData.append('direction', direction);
                const curCmp = document.getElementById('filterCmp')?.value || initialSessionCmpId || '';
                formData.append('cmp_id', curCmp);

                const res = await fetch('transfer.php', { method: 'POST', body: formData });
                const json = await res.json();

                if (json.status !== 'OK') {
                    showError(json.message || 'Gagal memindai dokumen', 'Error Scan');
                    closeModal('modalPostingAll');
                    return;
                }

                currentPaData = json;
                renderPaPreview(json);

                loading.style.display = 'none';
                content.style.display = 'block';
                btnExec.disabled = (json.total_ready === 0);
            } catch (err) {
                showError(err.message, 'Network Error');
                closeModal('modalPostingAll');
            }
        }

        function renderPaPreview(data) {
            document.getElementById('paKpiTotal').textContent = Number(data.total_found || 0).toLocaleString('id-ID');
            document.getElementById('paKpiReady').textContent = Number(data.total_ready || 0).toLocaleString('id-ID');
            document.getElementById('paKpiSkipped').textContent = Number(data.total_skipped || 0).toLocaleString('id-ID');
            document.getElementById('paBadgeReady').textContent = data.total_ready || 0;
            document.getElementById('paBadgeSkipped').textContent = data.total_skipped || 0;

            const alertText = document.getElementById('paAlertText');
            if (data.direction === 'inbound') {
                alertText.innerHTML = `<strong>💡 Ketentuan Pemasukan:</strong> Ditemukan <strong>${data.total_ready} dokumen</strong> yang siap diposting ke IT Inventory (Laporan 1A - Pemasukan / <code>bc_1ab2 AB='A'</code>). Dokumen yang belum memiliki nomor atau tanggal daftar (${data.total_skipped} dok) akan dilewati secara aman.`;
            } else {
                const defCnt = data.total_balanced_items || 0;
                document.getElementById('paKpiDeficit').textContent = Number(defCnt).toLocaleString('id-ID');
                document.getElementById('paBadgeDeficit').textContent = defCnt;

                if (defCnt > 0) {
                    alertText.innerHTML = `<strong>🛡️ Proteksi Auto Balancing Aktif:</strong> Ditemukan <strong>${defCnt} item barang</strong> dengan defisit stok. Sistem akan <strong>otomatis menerbitkan Bukti Penerimaan Penyeimbang (<code>bc_issue_hdr AB='A'</code>)</strong> pada tanggal pendaftaran dokumen terkait sehingga stok IT Inventory <strong>dijamin aman dan TIDAK AKAN MINUS</strong>.`;
                } else {
                    alertText.innerHTML = `<strong>✅ Stok Mencukupi:</strong> Seluruh item pada <strong>${data.total_ready} dokumen</strong> pengeluaran memiliki stok yang mencukupi di IT Inventory.`;
                }
            }

            // Render Table Ready
            const tbodyReady = document.getElementById('paTableReadyBody');
            const readyList = data.ready_preview || [];
            if (readyList.length === 0) {
                tbodyReady.innerHTML = '<tr><td colspan="7" style="text-align:center; padding:12px; color:var(--text-muted);">Tidak ada dokumen yang siap diposting.</td></tr>';
            } else {
                tbodyReady.innerHTML = readyList.map((d, i) => `
                    <tr>
                        <td style="text-align:center; padding:3px 6px;">${i + 1}</td>
                        <td style="font-weight:600; padding:3px 6px;"><code>${escapeHtml(d.nomor_aju)}</code></td>
                        <td style="text-align:center; padding:3px 6px;"><span style="background:rgba(24,144,255,0.1); border:1px solid rgba(24,144,255,0.3); color:#1890ff; padding:1px 6px; border-radius:2px; font-weight:700; font-size:9.5px;">BC ${escapeHtml(d.kode_dokumen)}</span></td>
                        <td style="padding:3px 6px;">${escapeHtml(d.nomor_daftar || '-')}</td>
                        <td style="padding:3px 6px;">${escapeHtml(d.tanggal_daftar ? d.tanggal_daftar.substr(0,10) : '-')}</td>
                        <td style="padding:3px 6px;">${escapeHtml(d.nama_entitas || '-')}</td>
                        <td style="text-align:right; font-weight:600; padding:3px 6px;">${Number(d.jml_barang || 0).toLocaleString('id-ID')}</td>
                    </tr>
                `).join('') + ((data.total_ready > readyList.length) ? `<tr><td colspan="7" style="text-align:center; padding:6px; color:var(--text-muted); font-style:italic;">... dan ${data.total_ready - readyList.length} dokumen lainnya ...</td></tr>` : '');
            }

            // Render Table Deficit (Outbound only)
            const tbodyDeficit = document.getElementById('paTableDeficitBody');
            const defItems = data.deficit_preview || [];
            if (defItems.length === 0) {
                tbodyDeficit.innerHTML = '<tr><td colspan="8" style="text-align:center; padding:12px; color:var(--text-muted);">Tidak ada item defisit stok.</td></tr>';
            } else {
                tbodyDeficit.innerHTML = defItems.map((it, i) => `
                    <tr>
                        <td style="text-align:center; padding:3px 6px;">${i + 1}</td>
                        <td style="font-weight:700; color:var(--primary); padding:3px 6px;"><code>${escapeHtml(it.kode_barang)}</code></td>
                        <td style="padding:3px 6px;">${escapeHtml(it.uraian || '-')}</td>
                        <td style="padding:3px 6px;">${escapeHtml(it.satuan || 'PCE')}</td>
                        <td style="text-align:right; padding:3px 6px;">${Number(it.stok_awal || 0).toLocaleString('id-ID')}</td>
                        <td style="text-align:right; padding:3px 6px; color:#ff4d4f; font-weight:600;">${Number(it.qty_keluar || 0).toLocaleString('id-ID')}</td>
                        <td style="text-align:right; padding:3px 6px; color:#722ed1; font-weight:800;">+${Number(it.defisit || 0).toLocaleString('id-ID')}</td>
                        <td style="padding:3px 6px;"><small><code>${escapeHtml(it.nomor_aju)}</code> (${it.tanggal})</small></td>
                    </tr>
                `).join('') + ((data.total_balanced_items > defItems.length) ? `<tr><td colspan="8" style="text-align:center; padding:6px; color:var(--text-muted); font-style:italic;">... dan ${data.total_balanced_items - defItems.length} item defisit lainnya ...</td></tr>` : '');
            }

            // Render Table Skipped
            const tbodySkipped = document.getElementById('paTableSkippedBody');
            const skippedList = data.skipped_preview || [];
            if (skippedList.length === 0) {
                tbodySkipped.innerHTML = '<tr><td colspan="5" style="text-align:center; padding:12px; color:var(--text-muted);">Tidak ada dokumen yang dilewati.</td></tr>';
            } else {
                tbodySkipped.innerHTML = skippedList.map((d, i) => `
                    <tr>
                        <td style="text-align:center; padding:3px 6px;">${i + 1}</td>
                        <td style="font-weight:600; padding:3px 6px;"><code>${escapeHtml(d.nomor_aju)}</code></td>
                        <td style="text-align:center; padding:3px 6px;"><span style="background:rgba(24,144,255,0.1); border:1px solid rgba(24,144,255,0.3); color:#1890ff; padding:1px 6px; border-radius:2px; font-weight:700; font-size:9.5px;">BC ${escapeHtml(d.kode_dokumen)}</span></td>
                        <td style="padding:3px 6px;">${escapeHtml(d.nama_entitas || '-')}</td>
                        <td style="color:#d46b08; font-weight:600; padding:3px 6px;">${escapeHtml(d.alasan_skip || 'Data pendaftaran belum lengkap')}</td>
                    </tr>
                `).join('') + ((data.total_skipped > skippedList.length) ? `<tr><td colspan="5" style="text-align:center; padding:6px; color:var(--text-muted); font-style:italic;">... dan ${data.total_skipped - skippedList.length} dokumen lainnya ...</td></tr>` : '');
            }
        }

        function switchPaTab(tabName) {
            const btnReady = document.getElementById('btnPaTabReady');
            const btnDeficit = document.getElementById('btnPaTabDeficit');
            const btnSkipped = document.getElementById('btnPaTabSkipped');
            const paneReady = document.getElementById('paPaneReady');
            const paneDeficit = document.getElementById('paPaneDeficit');
            const paneSkipped = document.getElementById('paPaneSkipped');

            btnReady.className = 'ant-btn ant-btn-sm' + (tabName === 'ready' ? ' ant-btn-primary' : '');
            btnDeficit.className = 'ant-btn ant-btn-sm' + (tabName === 'deficit' ? ' ant-btn-primary' : '');
            btnSkipped.className = 'ant-btn ant-btn-sm' + (tabName === 'skipped' ? ' ant-btn-primary' : '');

            paneReady.style.display = (tabName === 'ready') ? 'block' : 'none';
            paneDeficit.style.display = (tabName === 'deficit') ? 'block' : 'none';
            paneSkipped.style.display = (tabName === 'skipped') ? 'block' : 'none';
        }

        async function confirmExecPostAll() {
            if (!currentPaData || currentPaData.total_ready === 0) return;

            const isOut = (currentPaDirection === 'outbound');
            const autoBal = isOut && document.getElementById('chkPaAutoBalance').checked ? 1 : 0;
            const dirLabel = isOut ? 'Pengeluaran (Outbound)' : 'Pemasukan (Inbound)';

            let confirmText = `Anda akan memposting sebanyak <strong>${currentPaData.total_ready} Dokumen ${dirLabel}</strong> ke IT Inventory (<code>bc_1ab2</code>).`;
            if (isOut && autoBal) {
                confirmText += `<br><br><span style="color:#722ed1; font-weight:600;">🛡️ Proteksi Auto Balancing AKTIF:</span> Sistem akan otomatis membuat bukti penerimaan penyeimbang stok di tanggal yang sama jika ada item defisit agar stok tidak minus.`;
            }

            const ok = await showConfirm(
                confirmText,
                `Konfirmasi Posting All ${dirLabel}`,
                'Ya, Eksekusi Sekarang',
                'Batal',
                'question'
            );
            if (!ok) return;

            const loading = document.getElementById('paLoadingArea');
            const content = document.getElementById('paContentArea');
            const btnExec = document.getElementById('btnPaExecute');
            const loadText = document.getElementById('paLoadingText');

            loading.style.display = 'block';
            content.style.display = 'none';
            btnExec.disabled = true;
            loadText.innerHTML = `Sedang memposting <strong>${currentPaData.total_ready} dokumen</strong> ke IT Inventory...<br><small style="color:#8c8c8c;">Mohon jangan menutup jendela ini.</small>`;

            try {
                const formData = new FormData();
                formData.append('action', 'exec_post_all');
                formData.append('direction', currentPaDirection);
                const curCmp = document.getElementById('filterCmp')?.value || initialSessionCmpId || '';
                formData.append('cmp_id', curCmp);
                formData.append('auto_balance', autoBal);

                const res = await fetch('transfer.php', { method: 'POST', body: formData });
                const json = await res.json();

                if (json.status === 'OK') {
                    closeModal('modalPostingAll');
                    await Swal.fire({
                        title: 'Posting All Berhasil!',
                        html: `
                            <div style="font-size:11px; text-align:left; line-height:1.6;">
                                <div style="color:#52c41a; font-weight:700; font-size:12px; margin-bottom:8px;">
                                    ✅ ${json.success_count} Dokumen Berhasil Diposting ke IT Inventory
                                </div>
                                ${json.total_balanced_items > 0 ? `
                                <div style="background:#f9f0ff; border:1px solid #d3adf7; border-radius:4px; padding:8px 10px; margin-bottom:8px; color:#722ed1;">
                                    <strong>🛡️ Auto Balancing Dijalankan:</strong><br>
                                    - Sebanyak <strong>${json.total_balanced_items} item barang</strong> diseimbangkan otomatis.<br>
                                    - Diterbitkan <strong>${json.total_balanced_headers} bukti penerimaan penyeimbang (BAL)</strong>.<br>
                                    - Stok IT Inventory 100% aman dan tidak minus.
                                </div>` : ''}
                                ${json.error_count > 0 ? `<div style="color:#ff4d4f;">⚠️ ${json.error_count} dokumen gagal.</div>` : ''}
                            </div>
                        `,
                        icon: 'success',
                        confirmButtonText: 'Tutup & Perbarui Data'
                    });
                    loadList();
                } else {
                    showError(json.message || 'Gagal mengeksekusi posting all', 'Error Posting All');
                    loading.style.display = 'none';
                    content.style.display = 'block';
                    btnExec.disabled = false;
                }
            } catch (err) {
                showError(err.message, 'Network Error');
                loading.style.display = 'none';
                content.style.display = 'block';
                btnExec.disabled = false;
            }
        }
    
        // -------------------------------------------------------------
        // VALIDASI & REKONSILIASI LOKASI PLANT DOKUMEN (MULTI-TENANT)
        // -------------------------------------------------------------
        let currentMismatchesList = [];

        function openPlantReportFull() {
            closeModal('modalValidasiPlant');
            if (window.parent && typeof window.parent.switchMainTab === 'function') {
                window.parent.switchMainTab('plant_validation_report');
            } else {
                window.open('plant_validation_report.php', '_blank');
            }
        }

        function openValidasiPlantModal() {
            const modal = document.getElementById("modalValidasiPlant");
            if (!modal) return;
            modal.style.display = "flex";
            const mainCmp = document.getElementById("filterPerusahaan") ? document.getElementById("filterPerusahaan").value : "";
            const mainPer = document.getElementById("filterPeriode") ? document.getElementById("filterPeriode").value : "";
            if (mainCmp) document.getElementById("vpFilterCmp").value = mainCmp;
            if (mainPer) document.getElementById("vpFilterPeriode").value = mainPer;
            loadValidasiPlantData();
        }

        async function loadValidasiPlantData() {
            const tbody = document.getElementById("vpTableBody");
            const cmp = document.getElementById("vpFilterCmp").value;
            const per = document.getElementById("vpFilterPeriode").value;
            tbody.innerHTML = '<tr><td colspan="10" style="text-align:center; padding:30px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin" style="margin-right:6px;"></i> Memindai database...</td></tr>';
            document.getElementById("btnVpFixAll").disabled = true;

            try {
                const url = `transfer.php?action=check_plant_mismatches&cmp_id=${encodeURIComponent(cmp)}&periode=${encodeURIComponent(per)}`;
                const res = await fetch(url);
                const json = await res.json();

                if (json.status !== "OK") {
                    tbody.innerHTML = `<tr><td colspan="10" style="text-align:center; padding:20px; color:#ff4d4f;">Gagal: ${json.message || "Terjadi kesalahan"}</td></tr>`;
                    return;
                }

                currentMismatchesList = json.data || [];
                document.getElementById("vpKpiMismatch").innerText = currentMismatchesList.length;
                document.getElementById("vpKpiTotal").innerText = currentMismatchesList.length;

                if (currentMismatchesList.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="10" style="text-align:center; padding:30px; color:#52c41a; font-weight:600;"><i class="fa-solid fa-circle-check" style="font-size:16px; margin-right:6px;"></i> Seluruh dokumen pabean sudah berada pada lokasi plant yang tepat. Tidak ditemukan dokumen salah lokasi.</td></tr>';
                    document.getElementById("btnVpFixAll").disabled = true;
                    return;
                }

                document.getElementById("btnVpFixAll").disabled = false;
                document.getElementById("btnVpFixAll").innerHTML = `<i class="fa-solid fa-bolt"></i> Revisi Semua Dokumen (${currentMismatchesList.length})`;

                let rowsHtml = "";
                currentMismatchesList.forEach((m, idx) => {
                    let statBadges = [];
                    if (m.is_posted) statBadges.push('<span class="ant-tag ant-tag-blue" style="font-size:9.5px; padding:0 3px;">H2H</span>');
                    if (m.in_it_inv) statBadges.push('<span class="ant-tag ant-tag-green" style="font-size:9.5px; padding:0 3px;">IT-Inv</span>');
                    if (statBadges.length === 0) statBadges.push('<span class="ant-tag" style="font-size:9.5px; padding:0 3px; color:#999;">Draft</span>');

                    rowsHtml += `
                        <tr>
                            <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                            <td style="text-align:center;"><span class="ant-tag ant-tag-blue">BC ${escapeHtml(m.kode_dokumen)}</span></td>
                            <td style="font-weight:600; font-family:monospace;">${escapeHtml(m.nomor_aju)}</td>
                            <td style="text-align:center;">${escapeHtml(m.nomor_daftar)}</td>
                            <td style="text-align:center;">${escapeHtml(m.tanggal_daftar)}</td>
                            <td style="text-align:center;"><span class="ant-tag ant-tag-red" style="font-weight:700;">${escapeHtml(m.current_cmp)}</span></td>
                            <td style="text-align:center;"><span class="ant-tag ant-tag-green" style="font-weight:700;">${escapeHtml(m.target_cmp)}</span></td>
                            <td style="font-size:10.5px; color:var(--text-main);">${escapeHtml(m.reason)}</td>
                            <td style="text-align:center;">${statBadges.join(' ')}</td>
                            <td style="text-align:center;">
                                <button type="button" class="ant-btn ant-btn-sm" style="font-size:10px; padding:2px 8px; color:#1890ff; border-color:#1890ff; font-weight:600;" onclick="executeReassignPlant('${escapeHtml(m.nomor_aju)}', '${escapeHtml(m.target_cmp)}')">
                                    Revisi
                                </button>
                            </td>
                        </tr>
                    `;
                });
                tbody.innerHTML = rowsHtml;
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="10" style="text-align:center; padding:20px; color:#ff4d4f;">Network Error: ${err.message}</td></tr>`;
            }
        }

        async function executeReassignPlant(nomor_aju, target_cmp) {
            if (!confirm(`Revisi dokumen AJU ${nomor_aju} ke plant ${target_cmp}? Seluruh data staging, posting, dan IT Inventory akan disinkronkan.`)) {
                return;
            }
            if (typeof showToast === "function") showToast("Memproses pemindahan plant...", "info", 1500);

            try {
                const formData = new FormData();
                formData.append("nomor_aju", nomor_aju);
                formData.append("target_cmp", target_cmp);

                const res = await fetch("transfer.php?action=reassign_plant", {
                    method: "POST",
                    body: formData
                });
                const json = await res.json();

                if (json.status) {
                    if (typeof showToast === "function") showToast(`Dokumen berhasil dipindahkan ke ${target_cmp}!`, "success", 2500);
                    loadValidasiPlantData();
                    loadList();
                } else {
                    showError(json.message || "Gagal merevisi dokumen", "Gagal Revisi");
                }
            } catch (err) {
                showError(err.message, "Network Error");
            }
        }

        async function quickReassignPlant(nomor_aju, target_cmp) {
            await executeReassignPlant(nomor_aju, target_cmp);
        }

        async function reassignAllMismatches() {
            if (currentMismatchesList.length === 0) return;
            const cnt = currentMismatchesList.length;
            if (!confirm(`Apakah Anda yakin ingin memindahkan seluruh ${cnt} dokumen salah lokasi ke plant yang seharusnya secara otomatis?`)) {
                return;
            }

            const btn = document.getElementById("btnVpFixAll");
            btn.disabled = true;
            btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Memproses Pemindahan...';

            const cmp = document.getElementById("vpFilterCmp").value;
            const per = document.getElementById("vpFilterPeriode").value;

            try {
                const formData = new FormData();
                formData.append("cmp_id", cmp);
                formData.append("periode", per);

                const res = await fetch("transfer.php?action=reassign_all_mismatches", {
                    method: "POST",
                    body: formData
                });
                const json = await res.json();

                if (json.status) {
                    if (typeof Swal !== "undefined") {
                        Swal.fire({
                            icon: "success",
                            title: "Revisi Berhasil!",
                            text: json.message
                        });
                    } else {
                        alert(json.message);
                    }
                    loadValidasiPlantData();
                    loadList();
                } else {
                    showError(json.message || "Gagal memproses batch reassign", "Gagal");
                }
            } catch (err) {
                showError(err.message, "Network Error");
            } finally {
                btn.disabled = false;
                btn.innerHTML = `<i class="fa-solid fa-bolt"></i> Revisi Semua Dokumen (${currentMismatchesList.length})`;
            }
        }

        async function openPindahPlantPrompt(nomor_aju) {
            const plants = {
                "FRM-1": "FRM-1 (Plant 1 Kenari MM2100)",
                "FRM-2": "FRM-2 (Plant 2 Kenari Delta Silicon 5)",
                "FRM-3": "FRM-3 (Plant 3 Ramin Delta Silicon 6)",
                "PDPLB": "PDPLB (PLB MM2100 Blok O)"
            };
            if (typeof Swal !== "undefined") {
                const { value: targetPlant } = await Swal.fire({
                    title: "Pindahkan Dokumen ke Plant Lain",
                    html: `<div style="font-size:12px; margin-bottom:10px; text-align:left;">Pilih plant tujuan untuk AJU: <b>${escapeHtml(nomor_aju)}</b></div>`,
                    input: "select",
                    inputOptions: plants,
                    inputPlaceholder: "-- Pilih Plant Tujuan --",
                    showCancelButton: true,
                    confirmButtonText: "Pindahkan",
                    cancelButtonText: "Batal",
                    inputValidator: (value) => {
                        if (!value) return "Anda harus memilih plant tujuan!";
                    }
                });

                if (targetPlant) {
                    executeReassignPlant(nomor_aju, targetPlant);
                }
            } else {
                const targetPlant = prompt("Ketik kode plant tujuan (FRM-1, FRM-2, FRM-3, PDPLB):", "FRM-1");
                if (targetPlant && plants[targetPlant]) {
                    executeReassignPlant(nomor_aju, targetPlant);
                }
            }
        }

</script>
</body>
</html>
