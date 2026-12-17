<?php
/**
 * CEISA 4.0 - Winline ERP Integration: Purchase Order
 * Porting resmi dari PowerBuilder: w_custom_find_po.srw
 * 
 * DataWindows:
 * - d_custom_find_po2.srd      (Master PO List: t025, t002)
 * - d_custom_find_po_dtl3.srd  (Detail PO Items: t026, t025, t002)
 * 
 * Fitur Utama:
 * - Filter Rentang Tanggal PO (c028 BETWEEN FromDate AND ToDate) default awal bulan s/d hari ini
 * - Pencarian Nomor PO spesifik (sle_po LIKE %...%)
 * - Filter Plant / mesocomp (All, 05FI, 0FSN)
 * - Live Query SQL Server Winline ERP (cwldata..t025, cwldata..t026, cwldata..t002)
 * - Resizable Splitbar (Top: Master PO, Bottom: Detail Items) dengan penyimpanan posisi di localStorage
 * - Validasi Kode Barang ke Master IT Inventory (bc_material) per Plant Aktif
 * - Highlight Cell MERAH jika belum terdaftar di Master IT Inventory
 * - Rekomendasi otomatis tingkatan kode (L3: Full, L2: Main+Size, L1: Main Code)
 * - Single Item Picker & Modal Edit Massal Kode Barang
 * - Edit Qty Aktual Masuk & Otomatis Hitung Total Nilai (Qty x Price)
 * - Multi-selection detail item: Select ALL (cb_3) & Reset Selection (cb_2)
 * - Pencarian / filter teks pada rincian barang (sle_1)
 * - Proteksi pra-transfer (H2H Integration Blocked jika ada barang belum terdaftar)
 * - Smart Grouping Kode Barang + Satuan saat transfer ke CEISA Staging (BC 2.3, BC 4.0, BC 1.6)
 * - Otomasi Dokumen Pabean, Dokumen Pelengkap (999/PO), Kemasan, Pengangkut, & Entitas resmi
 * - Otomasi pencatatan ke IT Inventory Masuk (bc_1ab2)
 * - Auto-buka / tautan langsung ke Form Editor Dokumen AJU
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/app_settings_helper.php';
require_once __DIR__ . '/winline_helper.php';

$isAdmin = !empty($_SESSION['is_admin']) || (isset($_GET['is_admin']) && $_GET['is_admin'] === '1');
$sessionCmpId = $_POST['cmp_id'] ?? ($_GET['cmp_id'] ?? ($_SESSION['company_cmp_id'] ?? 'FRM-1'));
$escCmp = $koneksi->real_escape_string($sessionCmpId);

// Profil Perusahaan Aktif
$compProfile = [];
$resCmp = $koneksi->query("SELECT * FROM bc_ceisa_company WHERE cmp_id = '$escCmp' LIMIT 1");
if ($resCmp && $rC = $resCmp->fetch_assoc()) {
    $compProfile = $rC;
}

$theme = $_GET['theme'] ?? 'light';
$isEmbedded = isset($_GET['embedded']) && $_GET['embedded'] === '1';

// Default rentang tanggal: tanggal 1 awal bulan ini s/d hari ini
$defaultFromDate = date('Y-m-01');
$defaultToDate   = date('Y-m-d');

$fromDate = $_GET['tgl_from'] ?? ($_POST['tgl_from'] ?? $defaultFromDate);
$toDate   = $_GET['tgl_to']   ?? ($_POST['tgl_to']   ?? $defaultToDate);

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) $fromDate = $defaultFromDate;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate))   $toDate   = $defaultToDate;

// -------------------------------------------------------------------------
// AJAX HANDLERS
// -------------------------------------------------------------------------
$action = $_REQUEST['action'] ?? ($_GET['action'] ?? ($_POST['action'] ?? ''));

if (!empty($action)) {
    header('Content-Type: application/json; charset=utf-8');
    $conn = getWinlineDb();

    // 1. Ambil Dokumen PO (d_custom_find_po2.srd)
    if ($action === 'get_documents') {
        if (!$conn) {
            echo json_encode(['success' => false, 'message' => 'Koneksi Winline SQL Server tidak tersedia', 'data' => []]);
            exit;
        }

        $fFrom = $_POST['tgl_from'] ?? $fromDate;
        $fTo   = $_POST['tgl_to']   ?? $toDate;
        $poSearch = trim($_POST['po_search'] ?? '');
        $compCd   = trim($_POST['mesocomp'] ?? '');

        // Query sesuai d_custom_find_po2.srd
        // SELECT t025.c044, t025.c010, t025.c011, t025.c012, t025.c014, t025.c021, t025.c022, t025.c055, t025.c029, t025.c000, t025.c064, t002.c000, t025.c028, t025.c154, 'N' cek
        // FROM t025, t002 WHERE t025.c044 LIKE 'PO%' AND t025.c045 is null
        $sqlPo = "SELECT 
                    RTRIM(t025.c044) AS po_number, 
                    RTRIM(t025.c010) AS splr_name, 
                    RTRIM(t025.c011) AS contact_person, 
                    RTRIM(t025.c012) AS splr_address, 
                    RTRIM(t025.c014) AS splr_city, 
                    RTRIM(t025.c021) AS splr_cd, 
                    RTRIM(t025.c022) AS c022, 
                    t025.c055, 
                    CONVERT(VARCHAR(10), t025.c029, 120) AS delivery_date, 
                    RTRIM(t025.c000) AS doc_prefix, 
                    RTRIM(t025.c064) AS remarks, 
                    ISNULL(RTRIM(t002.c000), 'IDR') AS valuta, 
                    CONVERT(VARCHAR(10), t025.c028, 120) AS po_date, 
                    CAST(ISNULL(t025.c154, 0) AS FLOAT) AS total_amount,
                    RTRIM(t025.mesocomp) AS mesocomp
                  FROM cwldata..t025 t025 WITH (NOLOCK)
                  LEFT JOIN cwldata..t002 t002 WITH (NOLOCK) ON 
                      (CASE t025.c041 WHEN 0 THEN 1 ELSE t025.c041 END) = t002.c017
                      AND t025.mesoyear = t002.mesoyear
                      AND t025.mesocomp = t002.mesocomp
                  WHERE t025.c044 LIKE 'PO%'
                    AND t025.c045 IS NULL";

        $params = [];

        if (!empty($poSearch)) {
            $sqlPo .= " AND t025.c044 LIKE ?";
            $params[] = '%' . $poSearch . '%';
        } else {
            $sqlPo .= " AND t025.c028 >= ? AND t025.c028 <= ?";
            $params[] = $fFrom . ' 00:00:00';
            $params[] = $fTo . ' 23:59:59';
        }

        if (!empty($compCd) && $compCd !== 'ALL') {
            $sqlPo .= " AND t025.mesocomp = ?";
            $params[] = $compCd;
        }

        $sqlPo .= " ORDER BY t025.c028 DESC, t025.c044 DESC";

        $stmt = @sqlsrv_query($conn, $sqlPo, $params);
        if ($stmt === false) {
            $err = sqlsrv_errors();
            $msg = isset($err[0]['message']) ? $err[0]['message'] : 'Query failed';
            echo json_encode(['success' => false, 'message' => $msg, 'data' => []]);
            exit;
        }

        $list = [];
        $poNumbers = [];
        while ($r = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
            $poNum = trim($r['po_number']);
            $valuta = strtoupper(trim($r['valuta'] ?? 'IDR'));
            $isForeign = ($valuta !== 'IDR' && $valuta !== 'RP' && !empty($valuta));
            $targetBc = $isForeign ? '23' : '40';
            if ($sessionCmpId === 'PDPLB') {
                $targetBc = '16';
            }

            $list[] = [
                'po_number'      => $poNum,
                'po_date'        => $r['po_date'],
                'splr_cd'        => trim($r['splr_cd'] ?? ''),
                'splr_name'      => trim($r['splr_name'] ?? ''),
                'contact_person' => trim($r['contact_person'] ?? ''),
                'splr_address'   => trim($r['splr_address'] ?? ''),
                'splr_city'      => trim($r['splr_city'] ?? ''),
                'delivery_date'  => $r['delivery_date'] ?? '',
                'valuta'         => $valuta,
                'total_amount'   => (float)$r['total_amount'],
                'mesocomp'       => trim($r['mesocomp'] ?? ''),
                'target_bc'      => $targetBc,
                'is_foreign'     => $isForeign,
                'has_h2h'        => false,
                'nomor_aju'      => null
            ];
            $poNumbers[] = $poNum;
        }
        @sqlsrv_free_stmt($stmt);

        // Cek status integrasi H2H pada database lokal bc_ceisa_dokumen & bc_ceisa_header
        if (!empty($poNumbers)) {
            $escapedPos = array_map(function($p) use ($koneksi) {
                return "'" . $koneksi->real_escape_string($p) . "'";
            }, array_slice($poNumbers, 0, 500));
            $inClause = implode(',', $escapedPos);

            $qH2h = $koneksi->query("SELECT nomor_dokumen, nomor_aju 
                                    FROM bc_ceisa_dokumen 
                                    WHERE nomor_dokumen IN ($inClause)");
            $h2hMap = [];
            if ($qH2h) {
                while ($h = $qH2h->fetch_assoc()) {
                    $docClean = trim($h['nomor_dokumen']);
                    if (!empty($docClean)) {
                        $h2hMap[$docClean] = $h['nomor_aju'];
                    }
                }
            }

            foreach ($list as &$item) {
                if (isset($h2hMap[$item['po_number']])) {
                    $item['has_h2h'] = true;
                    $item['nomor_aju'] = $h2hMap[$item['po_number']];
                }
            }
        }

        echo json_encode([
            'success' => true,
            'count'   => count($list),
            'data'    => $list
        ]);
        exit;
    }

    // 2. Ambil Rincian Item PO (d_custom_find_po_dtl3.srd) & Validasi Master bc_material
    if ($action === 'get_details') {
        if (!$conn) {
            echo json_encode(['success' => false, 'message' => 'Koneksi Winline tidak tersedia', 'data' => []]);
            exit;
        }

        $poNo = trim($_POST['po_number'] ?? ($_GET['po_number'] ?? ''));
        if (empty($poNo)) {
            echo json_encode(['success' => false, 'message' => 'Nomor PO tidak boleh kosong', 'data' => []]);
            exit;
        }

        // Ambil data master bc_material untuk validasi plant aktif
        $masterMaterials = [];
        $qMat = $koneksi->query("SELECT KODE_BARANG, URAIAN, POS_TARIF, KODE_SATUAN FROM bc_material WHERE cmp_id = '$escCmp' OR cmp_id = ''");
        if ($qMat) {
            while ($m = $qMat->fetch_assoc()) {
                $k = strtoupper(trim($m['KODE_BARANG']));
                if (!isset($masterMaterials[$k])) {
                    $masterMaterials[$k] = [
                        'kode'   => trim($m['KODE_BARANG']),
                        'uraian' => trim($m['URAIAN']),
                        'hs'     => trim($m['POS_TARIF']),
                        'satuan' => trim($m['KODE_SATUAN'])
                    ];
                }
            }
        }
        if (empty($masterMaterials)) {
            $qMat = $koneksi->query("SELECT KODE_BARANG, URAIAN, POS_TARIF, KODE_SATUAN FROM bc_material LIMIT 10000");
            if ($qMat) {
                while ($m = $qMat->fetch_assoc()) {
                    $k = strtoupper(trim($m['KODE_BARANG']));
                    if (!isset($masterMaterials[$k])) {
                        $masterMaterials[$k] = [
                            'kode'   => trim($m['KODE_BARANG']),
                            'uraian' => trim($m['URAIAN']),
                            'hs'     => trim($m['POS_TARIF']),
                            'satuan' => trim($m['KODE_SATUAN'])
                        ];
                    }
                }
            }
        }

        // Query rincian sesuai d_custom_find_po_dtl3.srd
        $sqlDtl = "SELECT 
                    RIGHT('000000'+ CAST(t026.c114 AS VARCHAR(6)), 6) AS srno,
                    RTRIM(t026.c003) AS item_code,
                    RTRIM(t026.c004) AS item_name,
                    CAST(ISNULL(t026.c005, 0) AS FLOAT) AS qty,
                    CAST(ISNULL(t026.c007, 0) AS FLOAT) AS price,
                    CAST(ISNULL(t026.c031, 0) AS FLOAT) AS total,
                    RTRIM(t025.c044) AS po_number,
                    SUBSTRING(t026.c000, 1, CASE WHEN LEN(t026.c000) > 7 THEN LEN(t026.c000) - 7 ELSE LEN(t026.c000) END) AS doc_no,
                    ISNULL(RTRIM(t026.c015), 'PCE') AS sat,
                    ISNULL(RTRIM(t002.c000), 'IDR') AS valuta
                   FROM cwldata..t026 t026 WITH (NOLOCK)
                   JOIN cwldata..t025 t025 WITH (NOLOCK) ON 
                       t025.c021 = t026.c044 
                       AND t025.c022 = t026.c045 
                       AND t025.mesocomp = t026.mesocomp
                   LEFT JOIN cwldata..t002 t002 WITH (NOLOCK) ON 
                       (CASE t025.c041 WHEN 0 THEN 1 ELSE t025.c041 END) = t002.c017
                       AND t025.mesoyear = t002.mesoyear
                       AND t025.mesocomp = t002.mesocomp
                   WHERE t025.c044 = ?
                     AND t026.c055 <> 13 
                     AND t026.c003 <> 'TEXT'
                     AND (t025.c023 + t025.c024 + t025.c025 + t025.c026) <> 'MMAA'
                   ORDER BY srno ASC";

        $stmt = @sqlsrv_query($conn, $sqlDtl, [$poNo]);
        if ($stmt === false) {
            $err = sqlsrv_errors();
            $msg = isset($err[0]['message']) ? $err[0]['message'] : 'Query detail failed';
            echo json_encode(['success' => false, 'message' => $msg, 'data' => []]);
            exit;
        }

        $items = [];
        $unregisteredCount = 0;
        $totalQty = 0;
        $totalAmount = 0;

        while ($r = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
            $itemCode = trim($r['item_code']);
            $qty = (float)$r['qty'];
            $price = (float)$r['price'];
            $total = (float)$r['total'];
            if ($total <= 0 && $qty > 0 && $price > 0) {
                $total = round($qty * $price, 4);
            }

            // Dekonstruksi segmen kode Winline (format: Main - Size - Color)
            $parts = explode('-', $itemCode);
            $candidates = [];
            if (count($parts) >= 3) {
                $candidates[3] = $parts[0] . '-' . $parts[1] . '-' . $parts[2];
                $candidates[2] = $parts[0] . '-' . $parts[1];
                $candidates[1] = $parts[0];
            } elseif (count($parts) === 2) {
                $candidates[2] = $parts[0] . '-' . $parts[1];
                $candidates[1] = $parts[0];
            } else {
                $candidates[1] = $itemCode;
            }

            $candList = [];
            foreach ([3, 2, 1] as $lvl) {
                if (isset($candidates[$lvl])) {
                    $cCode = $candidates[$lvl];
                    $cUpper = strtoupper($cCode);
                    $isReg = isset($masterMaterials[$cUpper]);
                    $mInfo = $isReg ? $masterMaterials[$cUpper] : null;
                    $candList[] = [
                        'level'      => $lvl,
                        'code'       => $cCode,
                        'is_reg'     => $isReg,
                        'descr'      => $mInfo ? $mInfo['uraian'] : '',
                        'hs'         => $mInfo ? $mInfo['hs'] : '',
                        'satuan'     => $mInfo ? $mInfo['satuan'] : ''
                    ];
                }
            }

            // Pengecekan pendaftaran langsung ke master
            $upperNr = strtoupper($itemCode);
            $isDirectReg = isset($masterMaterials[$upperNr]);

            $effectiveCode = $itemCode;
            $isRegistered = $isDirectReg;
            $matchedLevel = 0;

            if ($isDirectReg) {
                $matchedLevel = count(explode('-', $itemCode));
                $masterInfo = $masterMaterials[$upperNr];
                $hsCode = !empty($masterInfo['hs']) ? $masterInfo['hs'] : lookupItemHsCode($conn, $koneksi, $itemCode);
                $descr  = !empty($masterInfo['uraian']) ? $masterInfo['uraian'] : trim($r['item_name'] ?? '');
                $satuan = !empty($masterInfo['satuan']) ? $masterInfo['satuan'] : trim($r['sat'] ?? 'PCE');
            } else {
                $bestCand = null;
                $bestLvl = 0;
                foreach ([2, 1, 3] as $tryLvl) {
                    if (isset($candidates[$tryLvl]) && isset($masterMaterials[strtoupper($candidates[$tryLvl])])) {
                        $bestCand = $candidates[$tryLvl];
                        $bestLvl = $tryLvl;
                        break;
                    }
                }
                if ($bestCand) {
                    $effectiveCode = $bestCand;
                    $isRegistered = true;
                    $matchedLevel = $bestLvl;
                    $masterInfo = $masterMaterials[strtoupper($bestCand)];
                    $hsCode = !empty($masterInfo['hs']) ? $masterInfo['hs'] : lookupItemHsCode($conn, $koneksi, $bestCand);
                    $descr  = !empty($masterInfo['uraian']) ? $masterInfo['uraian'] : trim($r['item_name'] ?? '');
                    $satuan = !empty($masterInfo['satuan']) ? $masterInfo['satuan'] : trim($r['sat'] ?? 'PCE');
                } else {
                    $isRegistered = false;
                    $unregisteredCount++;
                    $hsCode = lookupItemHsCode($conn, $koneksi, $itemCode);
                    $descr  = trim($r['item_name'] ?? '');
                    $satuan = trim($r['sat'] ?? 'PCE');
                }
            }

            $items[] = [
                'srno'             => trim($r['srno']),
                'raw_code'         => $itemCode,
                'effective_code'   => $effectiveCode,
                'is_registered'    => $isRegistered,
                'matched_level'    => $matchedLevel,
                'suggested_code'   => isset($bestCand) ? $bestCand : null,
                'candidates'       => $candList,
                'hs'               => $hsCode,
                'descr'            => $descr,
                'qty_po'           => $qty,
                'qty_masuk'        => $qty, // Default masuk = Qty PO (user bisa edit aktual masuk)
                'unit_price'       => $price,
                'total_amount'     => $total,
                'uom'              => $satuan,
                'valuta'           => trim($r['valuta'] ?? 'IDR'),
                'selected'         => true // Default terpilih untuk transfer
            ];

            $totalQty += $qty;
            $totalAmount += $total;
        }
        @sqlsrv_free_stmt($stmt);

        echo json_encode([
            'success'            => true,
            'count'              => count($items),
            'unregistered_count' => $unregisteredCount,
            'total_qty'          => $totalQty,
            'total_amount'       => $totalAmount,
            'data'               => $items
        ]);
        exit;
    }

    // 3. Autocomplete / Pencarian Master Barang (bc_material)
    if ($action === 'search_material') {
        $q = trim($_GET['q'] ?? '');
        $limit = 25;
        if (strlen($q) < 1) {
            echo json_encode(['success' => true, 'data' => []]);
            exit;
        }
        $escQ = $koneksi->real_escape_string($q);
        $sqlM = "SELECT KODE_BARANG, URAIAN, POS_TARIF, KODE_SATUAN 
                 FROM bc_material 
                 WHERE (cmp_id = '$escCmp' OR cmp_id = '') 
                   AND (KODE_BARANG LIKE '%$escQ%' OR URAIAN LIKE '%$escQ%')
                 ORDER BY 
                   CASE WHEN KODE_BARANG = '$escQ' THEN 1 
                        WHEN KODE_BARANG LIKE '$escQ%' THEN 2 
                        ELSE 3 END, 
                   KODE_BARANG ASC 
                 LIMIT $limit";
        $res = $koneksi->query($sqlM);
        $resList = [];
        if ($res) {
            while ($rm = $res->fetch_assoc()) {
                $resList[] = [
                    'kode'   => trim($rm['KODE_BARANG']),
                    'uraian' => trim($rm['URAIAN']),
                    'hs'     => trim($rm['POS_TARIF']),
                    'satuan' => trim($rm['KODE_SATUAN'])
                ];
            }
        }
        echo json_encode(['success' => true, 'data' => $resList]);
        exit;
    }

    // 4. Verifikasi Pra-Transfer Seluruh Item
    if ($action === 'check_master_materials') {
        $poNo = trim($_POST['po_number'] ?? '');
        $itemMappings = $_POST['item_mappings'] ?? [];
        if (is_string($itemMappings)) {
            $itemMappings = json_decode($itemMappings, true) ?: [];
        }

        // Ambil data master bc_material
        $masterMaterials = [];
        $qMat = $koneksi->query("SELECT KODE_BARANG FROM bc_material WHERE cmp_id = '$escCmp' OR cmp_id = ''");
        if ($qMat) {
            while ($m = $qMat->fetch_assoc()) {
                $masterMaterials[strtoupper(trim($m['KODE_BARANG']))] = true;
            }
        }

        $unregistered = [];
        foreach ($itemMappings as $it) {
            $code = strtoupper(trim($it['effective_code'] ?? $it['raw_code']));
            if (!isset($masterMaterials[$code])) {
                $unregistered[] = [
                    'srno'     => $it['srno'] ?? '-',
                    'raw_code' => $it['raw_code'] ?? $code,
                    'code'     => $code
                ];
            }
        }

        echo json_encode([
            'success'            => true,
            'is_valid'           => empty($unregistered),
            'unregistered_count' => count($unregistered),
            'unregistered_items' => $unregistered
        ]);
        exit;
    }

    // 5. Transfer ke CEISA 4.0 Staging & IT Inventory
    if ($action === 'create_ceisa_doc') {
        $poNo = trim($_POST['po_number'] ?? '');
        if (empty($poNo)) {
            echo json_encode(['success' => false, 'message' => 'Nomor PO tidak boleh kosong!']);
            exit;
        }

        $targetBc = trim($_POST['target_bc'] ?? '23');
        if (!in_array($targetBc, ['23', '40', '16'])) {
            $targetBc = '23';
        }

        $itemMappings = $_POST['item_mappings'] ?? [];
        if (is_string($itemMappings)) {
            $itemMappings = json_decode($itemMappings, true) ?: [];
        }

        if (empty($itemMappings)) {
            echo json_encode(['success' => false, 'message' => 'Tidak ada item yang dipilih untuk ditransfer!']);
            exit;
        }

        // Jalankan eksekusi integrasi Winline H2H
        $res = executeWinlineH2hIntegration(
            $koneksi, 
            $sessionCmpId, 
            '', 
            [$poNo], 
            'purchase_order', 
            $targetBc, 
            null, 
            true, 
            $itemMappings
        );

        echo json_encode($res);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Unknown action']);
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Winline ERP — Purchase Order (BC 2.3, BC 4.0, BC 1.6)</title>
    <link rel="stylesheet" href="assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="assets/css/font-awesome.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="assets/js/sweetalert2.all.min.js"></script>
    <style>
        :root {
            --bg-body: <?= ($theme === 'dark') ? '#1e1e2d' : '#f4f6f9' ?>;
            --bg-card: <?= ($theme === 'dark') ? '#2b2b40' : '#ffffff' ?>;
            --bg-header: <?= ($theme === 'dark') ? '#252538' : '#f8fafc' ?>;
            --text-main: <?= ($theme === 'dark') ? '#e2e8f0' : '#1e293b' ?>;
            --text-muted: <?= ($theme === 'dark') ? '#94a3b8' : '#64748b' ?>;
            --border-color: <?= ($theme === 'dark') ? '#383854' : '#e2e8f0' ?>;
            --primary: #2563eb;
            --primary-hover: #1d4ed8;
            --success: #10b981;
            --warning: #f59e0b;
            --danger: #ef4444;
            --info: #06b6d4;
            --row-hover: <?= ($theme === 'dark') ? '#32324d' : '#f1f5f9' ?>;
            --row-selected: <?= ($theme === 'dark') ? '#1e3a5f' : '#e0e7ff' ?>;
            --badge-po: #0284c7;
            --danger-bg: <?= ($theme === 'dark') ? 'rgba(239, 68, 68, 0.2)' : '#fee2e2' ?>;
            --danger-text: <?= ($theme === 'dark') ? '#fca5a5' : '#b91c1c' ?>;
        }

        * { box-sizing: border-box; }
        body {
            background-color: var(--bg-body);
            color: var(--text-main);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 11px;
            margin: 0;
            padding: 8px;
            height: 100vh;
            overflow: hidden;
            display: flex;
            flex-direction: column;
        }

        /* Top Toolbar / Filter Header */
        .header-toolbar {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 6px;
            padding: 8px 12px;
            margin-bottom: 8px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
        }

        .title-area {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .title-area h5 {
            margin: 0;
            font-size: 13px;
            font-weight: 700;
            color: var(--text-main);
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .badge-po {
            background-color: var(--badge-po);
            color: #fff;
            padding: 2px 7px;
            border-radius: 4px;
            font-size: 10px;
            font-weight: 600;
        }

        .filters-area {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .filter-item {
            display: flex;
            align-items: center;
            gap: 4px;
        }

        .filter-label {
            font-size: 10px;
            font-weight: 600;
            color: var(--text-muted);
            white-space: nowrap;
        }

        .form-control-xs {
            height: 25px;
            padding: 2px 7px;
            font-size: 10.5px;
            border-radius: 4px;
            border: 1px solid var(--border-color);
            background: var(--bg-card);
            color: var(--text-main);
        }

        .form-control-xs:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.15);
        }

        .btn-xs {
            height: 25px;
            padding: 2px 9px;
            font-size: 10.5px;
            font-weight: 600;
            border-radius: 4px;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            cursor: pointer;
            border: 1px solid transparent;
            transition: all 0.15s;
        }

        .btn-primary-custom { background: var(--primary); color: #fff; }
        .btn-primary-custom:hover { background: var(--primary-hover); }
        .btn-success-custom { background: var(--success); color: #fff; }
        .btn-success-custom:hover { background: #059669; }
        .btn-secondary-custom { background: var(--border-color); color: var(--text-main); }
        .btn-secondary-custom:hover { background: #cbd5e1; }

        /* Main Workspace: Split Pane */
        .workspace-container {
            flex: 1;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            position: relative;
        }

        .pane {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 6px;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
        }

        .pane-top {
            min-height: 120px;
            height: 48%;
        }

        .pane-bottom {
            min-height: 120px;
            flex: 1;
        }

        .pane-header {
            background: var(--bg-header);
            border-bottom: 1px solid var(--border-color);
            padding: 5px 10px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-weight: 600;
            font-size: 10.5px;
            flex-shrink: 0;
        }

        .pane-header-title {
            display: flex;
            align-items: center;
            gap: 6px;
            color: var(--text-main);
        }

        .pane-header-actions {
            display: flex;
            align-items: center;
            gap: 6px;
        }

        /* Resizable Splitbar Divider */
        .splitbar {
            height: 7px;
            background: var(--border-color);
            cursor: row-resize;
            position: relative;
            z-index: 10;
            display: flex;
            align-items: center;
            justify-content: center;
            user-select: none;
            margin: 2px 0;
            border-radius: 3px;
            transition: background 0.15s;
        }

        .splitbar:hover, .splitbar.dragging {
            background: var(--primary);
        }

        .splitbar-handle {
            width: 32px;
            height: 3px;
            background: #94a3b8;
            border-radius: 2px;
        }

        .splitbar:hover .splitbar-handle {
            background: #ffffff;
        }

        /* DataGrid Tables */
        .grid-wrap {
            flex: 1;
            overflow: auto;
            position: relative;
        }

        table.datagrid {
            width: 100%;
            border-collapse: collapse;
            font-size: 10px;
            white-space: nowrap;
        }

        table.datagrid th {
            background: var(--bg-header);
            color: var(--text-muted);
            font-weight: 700;
            padding: 5px 8px;
            text-align: left;
            border-bottom: 1px solid var(--border-color);
            border-right: 1px solid var(--border-color);
            position: sticky;
            top: 0;
            z-index: 5;
        }

        table.datagrid th.text-right { text-align: right; }
        table.datagrid th.text-center { text-align: center; }

        table.datagrid td {
            padding: 4px 8px;
            border-bottom: 1px solid var(--border-color);
            border-right: 1px solid var(--border-color);
            vertical-align: middle;
            color: var(--text-main);
        }

        table.datagrid tbody tr {
            cursor: pointer;
            transition: background 0.1s;
        }

        table.datagrid tbody tr:hover {
            background-color: var(--row-hover);
        }

        table.datagrid tbody tr.selected {
            background-color: var(--row-selected) !important;
            font-weight: 600;
        }

        /* Red Unregistered Material Code Warning */
        .cell-unregistered {
            background-color: var(--danger-bg) !important;
            color: var(--danger-text) !important;
            font-weight: 700 !important;
            position: relative;
        }

        .badge-warning-custom {
            background: var(--warning);
            color: #000;
            font-size: 8.5px;
            padding: 1px 4px;
            border-radius: 3px;
            font-weight: 700;
            margin-left: 4px;
        }

        .badge-danger-custom {
            background: var(--danger);
            color: #fff;
            font-size: 8.5px;
            padding: 1px 4px;
            border-radius: 3px;
            font-weight: 700;
            margin-left: 4px;
        }

        .badge-success-custom {
            background: var(--success);
            color: #fff;
            font-size: 8.5px;
            padding: 1px 4px;
            border-radius: 3px;
            font-weight: 700;
        }

        /* In-grid inputs */
        .cell-input-qty {
            width: 75px;
            height: 22px;
            text-align: right;
            padding: 1px 4px;
            font-size: 10px;
            font-weight: 700;
            border: 1px solid var(--border-color);
            border-radius: 3px;
            background: var(--bg-card);
            color: var(--text-main);
        }

        .cell-input-qty:focus {
            border-color: var(--primary);
            outline: none;
        }

        .cell-select-code {
            height: 22px;
            font-size: 9.5px;
            padding: 0 4px;
            border-radius: 3px;
            border: 1px solid var(--border-color);
            background: var(--bg-card);
            color: var(--text-main);
            max-width: 170px;
        }

        /* Target BC Radio Tabs */
        .target-bc-group {
            display: inline-flex;
            background: var(--bg-body);
            border: 1px solid var(--border-color);
            border-radius: 4px;
            padding: 1px;
        }

        .target-bc-btn {
            padding: 2px 8px;
            font-size: 9.5px;
            font-weight: 700;
            cursor: pointer;
            border-radius: 3px;
            border: none;
            background: transparent;
            color: var(--text-muted);
            transition: all 0.15s;
        }

        .target-bc-btn.active {
            background: var(--primary);
            color: #ffffff;
        }

        /* Modal Styles */
        .custom-modal-overlay {
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0, 0, 0, 0.5);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 1000;
        }

        .custom-modal {
            background: var(--bg-card);
            border-radius: 6px;
            border: 1px solid var(--border-color);
            width: 90%;
            max-width: 580px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.25);
            overflow: hidden;
            display: flex;
            flex-direction: column;
        }

        .custom-modal-header {
            padding: 10px 14px;
            background: var(--bg-header);
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-weight: 700;
            font-size: 12px;
        }

        .custom-modal-body {
            padding: 14px;
            font-size: 11px;
            overflow-y: auto;
            max-height: 400px;
        }

        .custom-modal-footer {
            padding: 8px 14px;
            background: var(--bg-header);
            border-top: 1px solid var(--border-color);
            display: flex;
            justify-content: flex-end;
            gap: 8px;
        }
    </style>
</head>
<body>

    <!-- 1. Top Filter Toolbar (w_custom_find_po.srw cb_1 & filters) -->
    <div class="header-toolbar">
        <div class="title-area">
            <h5>
                <span>🛒</span>
                <span data-i18n="po_title">Winline ERP — Purchase Order</span>
                <span class="badge-po">BC 2.3, BC 4.0, BC 1.6</span>
            </h5>
            <span style="font-size: 9.5px; color: var(--text-muted);">
                <span data-i18n="plant">Plant</span>: <strong><?= htmlspecialchars($compProfile['cmp_name'] ?? $sessionCmpId) ?></strong> (<?= htmlspecialchars($sessionCmpId) ?>)
            </span>
        </div>

        <div class="filters-area">
            <!-- Filter Tanggal PO (c028 Between) -->
            <div class="filter-item">
                <span class="filter-label">Tgl PO:</span>
                <input type="date" id="filterFromDate" class="form-control-xs" value="<?= $fromDate ?>" title="Tanggal Awal PO">
                <span class="filter-label">s/d</span>
                <input type="date" id="filterToDate" class="form-control-xs" value="<?= $toDate ?>" title="Tanggal Akhir PO">
            </div>

            <!-- Filter Nomor PO (sle_po) -->
            <div class="filter-item">
                <span class="filter-label">Cari PO:</span>
                <input type="text" id="filterPoSearch" class="form-control-xs" placeholder="Nomor PO (e.g. POSC...)" style="width: 130px;" onkeydown="if(event.key==='Enter') loadPoHeaders()">
            </div>

            <!-- Filter Plant / mesocomp -->
            <div class="filter-item">
                <span class="filter-label">Plant:</span>
                <select id="filterMesocomp" class="form-control-xs" onchange="loadPoHeaders()">
                    <option value="ALL">Semua Plant Winline</option>
                    <option value="05FI" selected>05FI — PT Framas Indonesia</option>
                    <option value="0FSN">0FSN — PT Framas Subang</option>
                </select>
            </div>

            <!-- Tombol Refresh (cb_1) -->
            <button type="button" class="btn-xs btn-primary-custom" onclick="loadPoHeaders()" id="btnRefresh">
                <i class="fa fa-sync-alt" id="iconRefresh"></i> Refresh
            </button>
        </div>
    </div>

    <!-- 2. Main Workspace Split: Master PO (Top) & Detail Items (Bottom) -->
    <div class="workspace-container">
        
        <!-- Top Pane: PO Headers List (dw_maintenance / d_custom_find_po2) -->
        <div class="pane pane-top" id="topPane">
            <div class="pane-header">
                <div class="pane-header-title">
                    <span>📋 Daftar Pesanan Pembelian (PO Master)</span>
                    <span id="badgePoCount" class="badge bg-secondary" style="font-size: 9px; padding: 2px 6px;">0 PO</span>
                </div>
                <div class="pane-header-actions">
                    <span style="font-size: 9.5px; color: var(--text-muted);">
                        Klik baris PO untuk melihat rincian item & edit penerimaan
                    </span>
                </div>
            </div>
            <div class="grid-wrap">
                <table class="datagrid" id="tablePoHeaders">
                    <thead>
                        <tr>
                            <th style="width: 30px;" class="text-center">No</th>
                            <th style="width: 105px;">Nomor PO</th>
                            <th style="width: 75px;" class="text-center">Tgl PO</th>
                            <th style="width: 80px;">Kd Supplier</th>
                            <th style="min-width: 180px;">Nama Supplier</th>
                            <th style="width: 120px;">Kontak</th>
                            <th style="width: 100px;">Kota</th>
                            <th style="width: 75px;" class="text-center">Tgl Delivery</th>
                            <th style="width: 50px;" class="text-center">Valuta</th>
                            <th style="width: 105px;" class="text-right">Total Nilai</th>
                            <th style="width: 90px;" class="text-center">Status H2H</th>
                            <th style="width: 80px;" class="text-center">Target Dok</th>
                        </tr>
                    </thead>
                    <tbody id="tbodyPoHeaders">
                        <tr>
                            <td colspan="12" style="text-align: center; padding: 25px; color: var(--text-muted);">
                                Klik <strong>Refresh</strong> untuk memuat data PO dari Winline ERP...
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Draggable Splitbar Divider -->
        <div class="splitbar" id="dragSplitbar" title="Geser ke atas/bawah untuk mengubah tinggi pane, dobel-klik untuk reset tengah">
            <div class="splitbar-handle"></div>
        </div>

        <!-- Bottom Pane: PO Detail Items (dw_det / d_custom_find_po_dtl3) -->
        <div class="pane pane-bottom" id="bottomPane">
            <div class="pane-header">
                <div class="pane-header-title">
                    <span>📦 Rincian Barang PO: <strong id="lblActivePo" style="color: var(--primary);">-</strong></span>
                    <span id="badgeItemCount" class="badge bg-info text-dark" style="font-size: 9px; padding: 2px 6px;">0 Item</span>
                    <span id="badgeUnregWarn" class="badge-danger-custom" style="display: none;">⚠️ 0 Item Belum Terdaftar</span>
                </div>

                <div class="pane-header-actions">
                    <!-- Quick Search Filter in Detail Items (sle_1) -->
                    <input type="text" id="filterDetailText" class="form-control-xs" placeholder="🔍 Cari item di PO (sle_1)..." style="width: 160px;" oninput="filterDetailGrid()">

                    <!-- Tombol Select ALL (cb_3) -->
                    <button type="button" class="btn-xs btn-secondary-custom" onclick="toggleSelectAllItems(true)" title="Pilih Semua Item (cb_3)">
                        <i class="fa fa-check-square"></i> Select ALL
                    </button>

                    <!-- Tombol Reset Selection (cb_2) -->
                    <button type="button" class="btn-xs btn-secondary-custom" onclick="toggleSelectAllItems(false)" title="Batal Pilih Semua (cb_2)">
                        <i class="fa fa-square"></i> Reset
                    </button>

                    <!-- Tombol Edit Massal Kode Barang -->
                    <button type="button" class="btn-xs btn-secondary-custom" onclick="openMassEditModal()" id="btnMassEdit" style="display: none;" title="Samakan Kode Barang yang belum terdaftar ke Master bc_material">
                        <i class="fa fa-edit"></i> Edit Massal
                    </button>

                    <!-- Target Dokumen Pabean (BC 2.3, 4.0, 1.6) -->
                    <div class="target-bc-group" title="Tentukan target jenis dokumen pabean">
                        <button type="button" class="target-bc-btn active" data-bc="23" onclick="setTargetBc('23')">BC 2.3</button>
                        <button type="button" class="target-bc-btn" data-bc="40" onclick="setTargetBc('40')">BC 4.0</button>
                        <button type="button" class="target-bc-btn" data-bc="16" onclick="setTargetBc('16')">BC 1.6</button>
                    </div>

                    <!-- Tombol Transfer ke CEISA 4.0 (pb_1 confirm) -->
                    <button type="button" class="btn-xs btn-success-custom" onclick="transferToStagingCeisa()" id="btnTransferStaging">
                        <i class="fa fa-paper-plane"></i> Transfer Staging H2H
                    </button>
                </div>
            </div>

            <div class="grid-wrap">
                <table class="datagrid" id="tablePoDetails">
                    <thead>
                        <tr>
                            <th style="width: 30px;" class="text-center">
                                <input type="checkbox" id="chkMasterDetail" onchange="toggleSelectAllItems(this.checked)" checked>
                            </th>
                            <th style="width: 45px;" class="text-center">SrNo</th>
                            <th style="width: 140px;">Kode Winline Asli</th>
                            <th style="width: 170px;">Kode IT Inv (bc_material)</th>
                            <th style="min-width: 200px;">Deskripsi / Uraian Barang</th>
                            <th style="width: 80px;" class="text-center">HS Code</th>
                            <th style="width: 75px;" class="text-right">Qty PO</th>
                            <th style="width: 85px;" class="text-right">Qty Masuk</th>
                            <th style="width: 50px;" class="text-center">Satuan</th>
                            <th style="width: 80px;" class="text-right">Harga</th>
                            <th style="width: 95px;" class="text-right">Total Nilai</th>
                            <th style="width: 110px;" class="text-center">Status Master</th>
                        </tr>
                    </thead>
                    <tbody id="tbodyPoDetails">
                        <tr>
                            <td colspan="12" style="text-align: center; padding: 25px; color: var(--text-muted);">
                                Belum ada PO yang dipilih. Silakan klik salah satu baris PO di tabel atas.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

    </div>

    <!-- Modal Edit Massal Kode Barang -->
    <div class="custom-modal-overlay" id="modalMassEdit">
        <div class="custom-modal">
            <div class="custom-modal-header">
                <span><i class="fa fa-tags"></i> Edit Massal Kode Barang ke Master IT Inventory</span>
                <button type="button" class="btn-close" style="font-size: 10px;" onclick="closeMassEditModal()"></button>
            </div>
            <div class="custom-modal-body">
                <p style="margin-top: 0; color: var(--text-muted); font-size: 10.5px;">
                    Ubah seluruh kode barang yang belum terdaftar dengan awalan (prefix) tertentu ke format kode master IT Inventory yang aktif:
                </p>

                <div class="mb-2">
                    <label style="font-weight: 600; font-size: 10px;">Kode Master Tujuan (bc_material):</label>
                    <input type="text" id="massTargetCode" class="form-control form-control-xs" placeholder="Ketik kode atau uraian barang..." oninput="searchMasterAutocomplete(this.value)">
                    <div id="autocompleteResults" style="max-height: 120px; overflow-y: auto; border: 1px solid var(--border-color); border-radius: 4px; display: none; margin-top: 2px;"></div>
                </div>

                <div class="mb-2">
                    <label style="font-weight: 600; font-size: 10px;">Terapkan Pada:</label>
                    <div style="display: flex; gap: 12px; margin-top: 2px;">
                        <label style="cursor: pointer;"><input type="radio" name="massScope" value="all_unreg" checked> Semua item belum terdaftar</label>
                        <label style="cursor: pointer;"><input type="radio" name="massScope" value="selected_only"> Hanya item yang dicentang</label>
                    </div>
                </div>
            </div>
            <div class="custom-modal-footer">
                <button type="button" class="btn-xs btn-secondary-custom" onclick="closeMassEditModal()">Batal</button>
                <button type="button" class="btn-xs btn-primary-custom" onclick="applyMassEdit()">Terapkan Kode</button>
            </div>
        </div>
    </div>

    <script>
        // State Global
        let currentPoHeaders = [];
        let activePoNumber = null;
        let activePoRecord = null;
        let currentDetailItems = [];
        let currentTargetBc = '23';

        // -------------------------------------------------------------
        // Splitbar Dragging & Resizing Logic
        // -------------------------------------------------------------
        const splitbar = document.getElementById('dragSplitbar');
        const topPane = document.getElementById('topPane');
        const container = document.querySelector('.workspace-container');
        let isDragging = false;

        // Restore splitbar position from localStorage
        const savedSplitPos = localStorage.getItem('winline_po_split_pos');
        if (savedSplitPos) {
            topPane.style.height = savedSplitPos + 'px';
        }

        splitbar.addEventListener('mousedown', (e) => {
            isDragging = true;
            splitbar.classList.add('dragging');
            document.body.style.cursor = 'row-resize';
            e.preventDefault();
        });

        document.addEventListener('mousemove', (e) => {
            if (!isDragging) return;
            const containerRect = container.getBoundingClientRect();
            let newHeight = e.clientY - containerRect.top;
            if (newHeight < 100) newHeight = 100;
            if (newHeight > containerRect.height - 120) newHeight = containerRect.height - 120;
            topPane.style.height = newHeight + 'px';
            localStorage.setItem('winline_po_split_pos', newHeight);
        });

        document.addEventListener('mouseup', () => {
            if (isDragging) {
                isDragging = false;
                splitbar.classList.remove('dragging');
                document.body.style.cursor = '';
            }
        });

        // Double-click splitbar: Reset to 50%
        splitbar.addEventListener('dblclick', () => {
            topPane.style.height = '48%';
            localStorage.removeItem('winline_po_split_pos');
        });

        // -------------------------------------------------------------
        // Load PO Headers (d_custom_find_po2)
        // -------------------------------------------------------------
        async function loadPoHeaders() {
            const btn = document.getElementById('btnRefresh');
            const icon = document.getElementById('iconRefresh');
            const fromDate = document.getElementById('filterFromDate').value;
            const toDate = document.getElementById('filterToDate').value;
            const poSearch = document.getElementById('filterPoSearch').value.trim();
            const mesocomp = document.getElementById('filterMesocomp').value;

            btn.disabled = true;
            icon.classList.add('fa-spin');

            const tbody = document.getElementById('tbodyPoHeaders');
            tbody.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:25px; color:var(--text-muted);"><i class="fa fa-spinner fa-spin"></i> Mengambil data Purchase Order Winline ERP...</td></tr>`;

            try {
                const fd = new FormData();
                fd.append('action', 'get_documents');
                fd.append('tgl_from', fromDate);
                fd.append('tgl_to', toDate);
                fd.append('po_search', poSearch);
                fd.append('mesocomp', mesocomp);

                const res = await fetch('winline_purchase_order.php', { method: 'POST', body: fd });
                const json = await res.json();

                if (!json.success) {
                    tbody.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:20px; color:var(--danger);"><i class="fa fa-exclamation-triangle"></i> Gagal: ${escapeHtml(json.message)}</td></tr>`;
                    return;
                }

                currentPoHeaders = json.data || [];
                document.getElementById('badgePoCount').innerText = `${currentPoHeaders.length} PO`;

                if (currentPoHeaders.length === 0) {
                    tbody.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:25px; color:var(--text-muted);"><i class="fa fa-info-circle"></i> Tidak ditemukan PO pada kriteria pencarian ini.</td></tr>`;
                    resetDetailGrid();
                    return;
                }

                renderPoHeadersTable();

                // Auto-select first PO if available
                if (currentPoHeaders.length > 0) {
                    selectPoRow(0);
                }

            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:20px; color:var(--danger);"><i class="fa fa-exclamation-triangle"></i> Error Jaringan: ${escapeHtml(err.message)}</td></tr>`;
            } finally {
                btn.disabled = false;
                icon.classList.remove('fa-spin');
            }
        }

        function renderPoHeadersTable() {
            const tbody = document.getElementById('tbodyPoHeaders');
            let html = '';

            currentPoHeaders.forEach((po, idx) => {
                const isSelected = (activePoNumber === po.po_number);
                const h2hBadge = po.has_h2h 
                    ? `<span class="badge bg-success" style="font-size:8.5px;" title="Sudah di-transfer: ${escapeHtml(po.nomor_aju)}">✓ H2H (${escapeHtml(po.nomor_aju.substring(po.nomor_aju.length - 6))})</span>`
                    : `<span class="badge bg-secondary" style="font-size:8.5px; opacity:0.7;">Belum H2H</span>`;

                const targetBadge = `<span class="badge" style="background:#2563eb; color:#fff; font-size:8.5px;">BC ${po.target_bc}</span>`;

                html += `
                    <tr class="${isSelected ? 'selected' : ''}" onclick="selectPoRow(${idx})">
                        <td class="text-center" style="color:var(--text-muted);">${idx + 1}</td>
                        <td style="font-weight:700; color:var(--primary); font-family:monospace;">${escapeHtml(po.po_number)}</td>
                        <td class="text-center">${escapeHtml(po.po_date)}</td>
                        <td>${escapeHtml(po.splr_cd)}</td>
                        <td style="font-weight:600;" title="${escapeHtml(po.splr_address)}">${escapeHtml(po.splr_name)}</td>
                        <td style="color:var(--text-muted);">${escapeHtml(po.contact_person)}</td>
                        <td>${escapeHtml(po.splr_city)}</td>
                        <td class="text-center">${escapeHtml(po.delivery_date || '-')}</td>
                        <td class="text-center" style="font-weight:600;">${escapeHtml(po.valuta)}</td>
                        <td class="text-right" style="font-weight:700; font-family:monospace;">${Number(po.total_amount).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}</td>
                        <td class="text-center">${h2hBadge}</td>
                        <td class="text-center">${targetBadge}</td>
                    </tr>
                `;
            });

            tbody.innerHTML = html;
        }

        function selectPoRow(idx) {
            if (!currentPoHeaders[idx]) return;
            activePoRecord = currentPoHeaders[idx];
            activePoNumber = activePoRecord.po_number;

            // Highlight selected row
            const rows = document.querySelectorAll('#tbodyPoHeaders tr');
            rows.forEach((r, i) => {
                if (i === idx) r.classList.add('selected');
                else r.classList.remove('selected');
            });

            // Set Target BC button active
            setTargetBc(activePoRecord.target_bc, false);

            // Load detail items (d_custom_find_po_dtl3)
            loadPoDetails(activePoNumber);
        }

        // -------------------------------------------------------------
        // Load PO Details (d_custom_find_po_dtl3)
        // -------------------------------------------------------------
        async function loadPoDetails(poNo) {
            document.getElementById('lblActivePo').innerText = poNo;
            const tbody = document.getElementById('tbodyPoDetails');
            tbody.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:25px; color:var(--text-muted);"><i class="fa fa-spinner fa-spin"></i> Memuat rincian barang PO ${escapeHtml(poNo)} & validasi master bc_material...</td></tr>`;

            try {
                const fd = new FormData();
                fd.append('action', 'get_details');
                fd.append('po_number', poNo);

                const res = await fetch('winline_purchase_order.php', { method: 'POST', body: fd });
                const json = await res.json();

                if (!json.success) {
                    tbody.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:20px; color:var(--danger);"><i class="fa fa-exclamation-triangle"></i> Gagal: ${escapeHtml(json.message)}</td></tr>`;
                    return;
                }

                currentDetailItems = json.data || [];
                document.getElementById('badgeItemCount').innerText = `${currentDetailItems.length} Item`;

                // Cek status belum terdaftar
                const unregCount = json.unregistered_count || 0;
                const unregBadge = document.getElementById('badgeUnregWarn');
                const btnMassEdit = document.getElementById('btnMassEdit');

                if (unregCount > 0) {
                    unregBadge.innerText = `⚠️ ${unregCount} Item Belum Terdaftar`;
                    unregBadge.style.display = 'inline-block';
                    btnMassEdit.style.display = 'inline-flex';
                } else {
                    unregBadge.style.display = 'none';
                    btnMassEdit.style.display = 'none';
                }

                renderDetailGrid();

            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:20px; color:var(--danger);"><i class="fa fa-exclamation-triangle"></i> Error Jaringan: ${escapeHtml(err.message)}</td></tr>`;
            }
        }

        function resetDetailGrid() {
            activePoNumber = null;
            activePoRecord = null;
            currentDetailItems = [];
            document.getElementById('lblActivePo').innerText = '-';
            document.getElementById('badgeItemCount').innerText = '0 Item';
            document.getElementById('badgeUnregWarn').style.display = 'none';
            document.getElementById('btnMassEdit').style.display = 'none';
            document.getElementById('tbodyPoDetails').innerHTML = `<tr><td colspan="12" style="text-align:center; padding:25px; color:var(--text-muted);">Belum ada PO yang dipilih.</td></tr>`;
        }

        function renderDetailGrid() {
            const tbody = document.getElementById('tbodyPoDetails');
            const filterText = document.getElementById('filterDetailText').value.toUpperCase().trim();

            if (currentDetailItems.length === 0) {
                tbody.innerHTML = `<tr><td colspan="12" style="text-align:center; padding:20px; color:var(--text-muted);">PO ini tidak memiliki rincian barang.</td></tr>`;
                return;
            }

            let html = '';
            currentDetailItems.forEach((it, idx) => {
                // Filter teks sle_1
                if (filterText) {
                    const textCombined = (it.raw_code + ' ' + it.effective_code + ' ' + it.descr + ' ' + it.hs).toUpperCase();
                    if (!textCombined.includes(filterText)) return;
                }

                const isUnreg = !it.is_registered;
                const unregClass = isUnreg ? 'cell-unregistered' : '';

                // Opsi kandidat tingkatan kode
                let optHtml = `<option value="${escapeHtml(it.effective_code)}">${escapeHtml(it.effective_code)} ${isUnreg ? '(Belum Terdaftar)' : '✓ (Aktif)'}</option>`;
                if (it.candidates && it.candidates.length > 0) {
                    it.candidates.forEach(c => {
                        if (c.code !== it.effective_code) {
                            const lbl = c.is_reg ? `✓ L${c.level}: ${c.code}` : `✗ L${c.level}: ${c.code}`;
                            optHtml += `<option value="${escapeHtml(c.code)}">${lbl}</option>`;
                        }
                    });
                }

                const statusBadge = isUnreg 
                    ? `<span class="badge-danger-custom" title="Kode ini tidak ditemukan di tabel master bc_material plant ini!">⚠️ Belum Terdaftar</span>`
                    : `<span class="badge-success-custom">✓ Terdaftar (L${it.matched_level || 'ok'})</span>`;

                html += `
                    <tr>
                        <td class="text-center">
                            <input type="checkbox" onchange="toggleItemSelect(${idx}, this.checked)" ${it.selected ? 'checked' : ''}>
                        </td>
                        <td class="text-center" style="font-family:monospace; color:var(--text-muted);">${escapeHtml(it.srno)}</td>
                        <td style="font-family:monospace; font-weight:600;" title="Kode asli dari Winline ERP">${escapeHtml(it.raw_code)}</td>
                        <td class="${unregClass}">
                            <div style="display:flex; align-items:center; gap:4px;">
                                <select class="cell-select-code" onchange="changeItemEffectiveCode(${idx}, this.value)">
                                    ${optHtml}
                                </select>
                            </div>
                        </td>
                        <td title="${escapeHtml(it.descr)}">${escapeHtml(it.descr)}</td>
                        <td class="text-center" style="font-family:monospace;">${escapeHtml(it.hs || '-')}</td>
                        <td class="text-right" style="font-family:monospace;">${Number(it.qty_po).toLocaleString()}</td>
                        <td class="text-right">
                            <input type="number" step="any" min="0" class="cell-input-qty" value="${it.qty_masuk}" oninput="updateItemQtyMasuk(${idx}, this.value)">
                        </td>
                        <td class="text-center" style="font-weight:600;">${escapeHtml(it.uom)}</td>
                        <td class="text-right" style="font-family:monospace;">${Number(it.unit_price).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 4})}</td>
                        <td class="text-right" style="font-family:monospace; font-weight:700;">${Number(it.total_amount).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}</td>
                        <td class="text-center">${statusBadge}</td>
                    </tr>
                `;
            });

            tbody.innerHTML = html;
        }

        function filterDetailGrid() {
            renderDetailGrid();
        }

        function toggleItemSelect(idx, checked) {
            if (currentDetailItems[idx]) {
                currentDetailItems[idx].selected = checked;
            }
        }

        function toggleSelectAllItems(selectAll) {
            document.getElementById('chkMasterDetail').checked = selectAll;
            currentDetailItems.forEach(it => {
                it.selected = selectAll;
            });
            renderDetailGrid();
        }

        function updateItemQtyMasuk(idx, val) {
            const it = currentDetailItems[idx];
            if (!it) return;
            const q = parseFloat(val) || 0;
            it.qty_masuk = q;
            it.total_amount = roundNumber(q * it.unit_price, 4);
            renderDetailGrid();
        }

        function changeItemEffectiveCode(idx, newCode) {
            const it = currentDetailItems[idx];
            if (!it) return;
            it.effective_code = newCode;
            // Check if this candidate is registered
            const cand = (it.candidates || []).find(c => c.code === newCode);
            if (cand && cand.is_reg) {
                it.is_registered = true;
                it.matched_level = cand.level;
                if (cand.descr) it.descr = cand.descr;
                if (cand.hs) it.hs = cand.hs;
                if (cand.satuan) it.uom = cand.satuan;
            }
            renderDetailGrid();
        }

        function setTargetBc(bc, updateRecord = true) {
            currentTargetBc = bc;
            document.querySelectorAll('.target-bc-btn').forEach(btn => {
                if (btn.dataset.bc === bc) btn.classList.add('active');
                else btn.classList.remove('active');
            });
            if (updateRecord && activePoRecord) {
                activePoRecord.target_bc = bc;
            }
        }

        // -------------------------------------------------------------
        // Modal Edit Massal
        // -------------------------------------------------------------
        function openMassEditModal() {
            document.getElementById('modalMassEdit').style.display = 'flex';
            document.getElementById('massTargetCode').value = '';
            document.getElementById('autocompleteResults').style.display = 'none';
        }

        function closeMassEditModal() {
            document.getElementById('modalMassEdit').style.display = 'none';
        }

        let searchTimer = null;
        async function searchMasterAutocomplete(query) {
            clearTimeout(searchTimer);
            const box = document.getElementById('autocompleteResults');
            if (query.trim().length < 1) {
                box.style.display = 'none';
                return;
            }

            searchTimer = setTimeout(async () => {
                try {
                    const res = await fetch(`winline_purchase_order.php?action=search_material&q=${encodeURIComponent(query)}`);
                    const json = await res.json();
                    if (json.success && json.data.length > 0) {
                        let h = '';
                        json.data.forEach(m => {
                            h += `
                                <div style="padding:4px 8px; border-bottom:1px solid var(--border-color); cursor:pointer;" onclick="selectMasterItem('${escapeHtml(m.kode)}')">
                                    <strong>${escapeHtml(m.kode)}</strong> — <span style="color:var(--text-muted); font-size:9.5px;">${escapeHtml(m.uraian)}</span>
                                </div>
                            `;
                        });
                        box.innerHTML = h;
                        box.style.display = 'block';
                    } else {
                        box.innerHTML = `<div style="padding:6px; color:var(--text-muted); text-align:center;">Tidak ada kode barang yang cocok</div>`;
                        box.style.display = 'block';
                    }
                } catch(e){}
            }, 250);
        }

        function selectMasterItem(code) {
            document.getElementById('massTargetCode').value = code;
            document.getElementById('autocompleteResults').style.display = 'none';
        }

        function applyMassEdit() {
            const targetCode = document.getElementById('massTargetCode').value.trim();
            if (!targetCode) {
                Swal.fire({ icon: 'warning', title: 'Kode Kosong', text: 'Silakan pilih kode master bc_material!' });
                return;
            }

            const scope = document.querySelector('input[name="massScope"]:checked').value;
            let count = 0;

            currentDetailItems.forEach(it => {
                if (scope === 'all_unreg' && !it.is_registered) {
                    it.effective_code = targetCode;
                    it.is_registered = true;
                    it.matched_level = 'custom';
                    count++;
                } else if (scope === 'selected_only' && it.selected) {
                    it.effective_code = targetCode;
                    it.is_registered = true;
                    it.matched_level = 'custom';
                    count++;
                }
            });

            closeMassEditModal();
            renderDetailGrid();
            Swal.fire({ icon: 'success', title: 'Berhasil', text: `${count} item telah disesuaikan ke kode: ${targetCode}` });
        }

        // -------------------------------------------------------------
        // Transfer ke CEISA Staging (pb_1 confirm)
        // -------------------------------------------------------------
        async function transferToStagingCeisa() {
            if (!activePoNumber) {
                Swal.fire({ icon: 'warning', title: 'Pilih PO', text: 'Pilih salah satu nomor PO terlebih dahulu!' });
                return;
            }

            const selectedItems = currentDetailItems.filter(it => it.selected);
            if (selectedItems.length === 0) {
                Swal.fire({ icon: 'warning', title: 'Item Kosong', text: 'Pilih minimal 1 item barang untuk ditransfer!' });
                return;
            }

            // 1. Validasi Proteksi: Apakah ada item yang belum terdaftar di master bc_material?
            const unregSelected = selectedItems.filter(it => !it.is_registered);
            if (unregSelected.length > 0) {
                const unregListStr = unregSelected.slice(0, 5).map(u => `• ${u.effective_code || u.raw_code}`).join('<br>');
                const extraMsg = unregSelected.length > 5 ? `<br>...dan ${unregSelected.length - 5} item lainnya` : '';

                Swal.fire({
                    icon: 'error',
                    title: 'Transfer Ditolak: Kode Belum Terdaftar',
                    html: `
                        <div style="text-align:left; font-size:11px;">
                            Ditemukan <strong>${unregSelected.length} item</strong> yang belum terdaftar pada Master IT Inventory (<code>bc_material</code>):<br><br>
                            ${unregListStr}${extraMsg}<br><br>
                            Silakan sesuaikan kode barang dengan memilih varian level kode yang tersedia atau gunakan fitur <strong>Edit Massal</strong> sebelum transfer!
                        </div>
                    `,
                    confirmButtonText: 'Tutup & Perbaiki'
                });
                return;
            }

            // Konfirmasi Transfer
            const confirmRes = await Swal.fire({
                icon: 'question',
                title: `Transfer PO ${activePoNumber}?`,
                html: `
                    <div style="text-align:left; font-size:11px;">
                        • Nomor PO: <strong>${escapeHtml(activePoNumber)}</strong><br>
                        • Supplier: <strong>${escapeHtml(activePoRecord.splr_name)}</strong><br>
                        • Target Dokumen: <span class="badge bg-primary">BC ${currentTargetBc}</span><br>
                        • Jumlah Item Dipilih: <strong>${selectedItems.length} baris</strong><br><br>
                        Item dengan kode barang & satuan yang sama akan <strong>di-grouping secara otomatis</strong> ke Staging CEISA 4.0 & dicatat ke IT Inventory Masuk (<code>bc_1ab2</code>).
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: '⚡ Ya, Transfer Sekarang',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#10b981'
            });

            if (!confirmRes.isConfirmed) return;

            // Eksekusi Transfer ke Staging
            Swal.fire({
                title: 'Sedang Mengintegrasikan...',
                html: 'Membuat dokumen AJU di staging CEISA 4.0 dan memperbarui IT Inventory...',
                allowOutsideClick: false,
                didOpen: () => { Swal.showLoading(); }
            });

            try {
                // Siapkan mappings item (dengan custom Qty Masuk & Grouping Key)
                const mappingsPayload = selectedItems.map(it => ({
                    srno: it.srno,
                    raw_code: it.raw_code,
                    effective_code: it.effective_code,
                    qty: it.qty_masuk,
                    price: it.unit_price,
                    total: it.total_amount,
                    uom: it.uom,
                    hs: it.hs,
                    descr: it.descr
                }));

                const fd = new FormData();
                fd.append('action', 'create_ceisa_doc');
                fd.append('po_number', activePoNumber);
                fd.append('target_bc', currentTargetBc);
                fd.append('item_mappings', JSON.stringify(mappingsPayload));

                const res = await fetch('winline_purchase_order.php', { method: 'POST', body: fd });
                const json = await res.json();

                if (json.success || json.status === 'OK') {
                    const noAju = json.nomor_aju;
                    Swal.fire({
                        icon: 'success',
                        title: 'Integrasi Staging Berhasil!',
                        html: `
                            <div style="text-align:left; font-size:11.5px;">
                                Dokumen berhasil dibuat di CEISA 4.0 Staging & IT Inventory:<br><br>
                                • Nomor AJU: <strong style="color:#2563eb; font-size:12px;">${escapeHtml(noAju)}</strong><br>
                                • Jenis Dokumen: <strong>BC ${json.kode_bc || currentTargetBc}</strong><br>
                                • Total Item Grouping: <strong>${json.item_count || json.total_items || '-'} item</strong><br><br>
                                Klik tombol di bawah untuk langsung membuka Form Editor AJU:
                            </div>
                        `,
                        showCancelButton: true,
                        confirmButtonText: '📋 Buka Form Editor AJU',
                        cancelButtonText: 'Tetap di Halaman Ini',
                        confirmButtonColor: '#2563eb'
                    }).then((result) => {
                        if (result.isConfirmed) {
                            if (window.parent && typeof window.parent.switchMainTab === 'function') {
                                window.parent.switchMainTab('editor', { nomor_aju: noAju });
                            } else {
                                window.location.href = `index.php?tab=editor&nomor_aju=${encodeURIComponent(noAju)}`;
                            }
                        } else {
                            loadPoHeaders();
                        }
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Gagal Integrasi Staging',
                        text: json.message || 'Terjadi kesalahan sistem saat membuat dokumen staging.'
                    });
                }
            } catch (err) {
                Swal.fire({
                    icon: 'error',
                    title: 'Kesalahan Jaringan',
                    text: err.message
                });
            }
        }

        // Helpers
        function escapeHtml(str) {
            if (!str) return '';
            return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        function roundNumber(num, dec) {
            const factor = Math.pow(10, dec);
            return Math.round(num * factor) / factor;
        }

        // Auto load on init
        window.addEventListener('DOMContentLoaded', () => {
            loadPoHeaders();
        });
    </script>
    <script src="/assets/winline_i18n.js"></script>
</body>
</html>
