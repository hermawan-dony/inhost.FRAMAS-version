<?php
/**
 * CEISA 4.0 - Winline ERP Integration: Sales Invoice (Find Invoice)
 * Porting dari PowerBuilder: w_custom_find_invoice3.srw
 * 
 * DataWindows:
 * - d_custom_o2c_cust.srd       (dw_a: Customer List & unlinked AJU count)
 * - d_custom_o2c_category.srd   (dw_b: Category List & unlinked AJU count)
 * - d_custom_find_invoice_new.srd (dw_maintenance: Invoices Master List)
 * - d_custom_find_invoice_dtl27.srd (dw_det: Detail Items List)
 * 
 * Fitur:
 * - Filter per Tanggal Pengiriman (delivery_dt)
 * - Live query SQL Server Winline ERP (pur_order2cash_sales, t025, t026, t301, t024)
 * - MERGE Category execution saat :: Refresh ::
 * - Filter bertingkat: Cari Cust -> Customer (dw_a) -> Category (dw_b) -> Invoice (dw_maintenance)
 * - Preview Detail Item (dw_det) saat baris invoice diklik
 * - Multi-select dengan tombol [A] (Select All unassigned AJU)
 * - Pembuatan Dokumen Pabean Host to Host (BC 2.7 / BC 3.0) ke CEISA 4.0 Staging & update nomor_aju di Winline
 * - Export Excel / CSV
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

// Default tanggal: hari ini atau parameter tgl
$selectedDate = $_GET['tgl'] ?? ($_POST['tgl'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = date('Y-m-d');
}

// -------------------------------------------------------------------------
// AJAX HANDLERS
// -------------------------------------------------------------------------
$action = $_REQUEST['action'] ?? ($_GET['action'] ?? ($_POST['action'] ?? ''));

if (!empty($action)) {
    header('Content-Type: application/json; charset=utf-8');
    $conn = getWinlineDb();

    if ($action === 'refresh_merge') {
        // Adaptasi logic PB open & refresh clicked event:
        // UPDATE s SET s.category = 'MERGE' FROM pur_order2cash_sales s WHERE ...
        if (!$conn) {
            echo json_encode(['success' => false, 'message' => 'Gagal terkoneksi ke SQL Server Winline ERP']);
            exit;
        }

        $targetDate = $_POST['date'] ?? $selectedDate;
        $sqlMerge = "UPDATE s
        SET s.category = 'MERGE'
        FROM pur_order2cash_sales s
        WHERE s.delivery_dt = ? 
          AND s.inv_no IN (
                SELECT inv_no
                FROM pur_order2cash_sales
                WHERE delivery_dt = ? 
                GROUP BY inv_no
                HAVING COUNT(1) > 1
          )";
        
        $stmt = sqlsrv_query($conn, $sqlMerge, [$targetDate, $targetDate]);
        if ($stmt === false) {
            echo json_encode(['success' => false, 'message' => 'Gagal melakukan merge kategori: ' . print_r(sqlsrv_errors(), true)]);
            exit;
        }

        echo json_encode(['success' => true, 'message' => 'Merge kategori berhasil']);
        exit;
    }

    if ($action === 'get_customers') {
        if (!$conn) {
            echo json_encode(['success' => false, 'message' => 'Koneksi Winline tidak tersedia', 'data' => []]);
            exit;
        }
        $targetDate = $_GET['date'] ?? $selectedDate;
        
        // PB d_custom_o2c_cust:
        // SELECT cust_cd, customer, sum(CASE WHEN nomor_aju IS NULL THEN 1 ELSE 0 END) cek 
        // FROM pur_order2cash_sales WHERE delivery_dt = :a GROUP BY cust_cd, customer ORDER BY cek DESC, customer ASC
        $sql = "SELECT cust_cd, customer, SUM(CASE WHEN nomor_aju IS NULL OR RTRIM(nomor_aju) = '' THEN 1 ELSE 0 END) AS cek
                FROM pur_order2cash_sales WITH (NOLOCK)
                WHERE delivery_dt = ?
                GROUP BY cust_cd, customer
                ORDER BY cek DESC, customer ASC";

        $res = sqlsrv_query($conn, $sql, [$targetDate]);
        $rows = [];
        if ($res) {
            while ($r = sqlsrv_fetch_array($res, SQLSRV_FETCH_ASSOC)) {
                $rows[] = [
                    'cust_cd'  => trim($r['cust_cd'] ?? ''),
                    'customer' => trim($r['customer'] ?? ''),
                    'cek'      => (int)($r['cek'] ?? 0)
                ];
            }
        }
        echo json_encode(['success' => true, 'data' => $rows]);
        exit;
    }

    if ($action === 'get_categories') {
        if (!$conn) {
            echo json_encode(['success' => false, 'message' => 'Koneksi Winline tidak tersedia', 'data' => []]);
            exit;
        }
        $targetDate = $_GET['date'] ?? $selectedDate;
        $custCd = trim($_GET['cust_cd'] ?? '');

        // PB d_custom_o2c_category:
        // SELECT category, sum(CASE WHEN nomor_aju IS NULL THEN 1 ELSE 0 END) cek FROM pur_order2cash_sales WHERE delivery_dt = :a and cust_cd = :b GROUP BY category UNION ALL SELECT '-ALL-', 999
        $sql = "SELECT category, SUM(CASE WHEN nomor_aju IS NULL OR RTRIM(nomor_aju) = '' THEN 1 ELSE 0 END) AS cek
                FROM pur_order2cash_sales WITH (NOLOCK)
                WHERE delivery_dt = ? AND cust_cd = ?
                GROUP BY category
                UNION ALL
                SELECT '-ALL-' AS category, 999 AS cek
                ORDER BY cek DESC, category ASC";

        $res = sqlsrv_query($conn, $sql, [$targetDate, $custCd]);
        $rows = [];
        if ($res) {
            while ($r = sqlsrv_fetch_array($res, SQLSRV_FETCH_ASSOC)) {
                $rows[] = [
                    'category' => trim($r['category'] ?? ''),
                    'cek'      => (int)($r['cek'] ?? 0)
                ];
            }
        }
        echo json_encode(['success' => true, 'data' => $rows]);
        exit;
    }

    if ($action === 'get_invoices') {
        if (!$conn) {
            echo json_encode(['success' => false, 'message' => 'Koneksi Winline tidak tersedia', 'data' => []]);
            exit;
        }
        $targetDate = $_GET['date'] ?? $selectedDate;

        // PB d_custom_find_invoice_new:
        // Join cwldata..t025 a with pur_order2cash_sales b, and left join CUSTOM_D1TRN / D0TRN
        $sql = "SELECT DISTINCT kiri.*, COALESCE(kiri.nomor_aju, kanan.no_aju) AS no_aju
        FROM (
            SELECT 'N' AS cek, a.c029, a.c055, a.c045, a.c010, a.c065, a.c011, a.c012, a.c014, a.c021, a.c022, a.c044, a.c000,
                   'O' AS stat, a.c028 AS oc_dt, a.c029 AS dn_dt, a.c103 AS inv_dt, b.category, b.dn_pass, b.cust_cd, b.customer, b.nomor_aju
            FROM cwldata..t025 a WITH (NOLOCK)
            JOIN pur_order2cash_sales b WITH (NOLOCK) ON a.c045 = b.dn_no
            WHERE b.delivery_dt = ?
        ) kiri
        LEFT JOIN (
            SELECT dn_ref, inv_ref, b.no_aju
            FROM CUSTOM_D1TRN a WITH (NOLOCK)
            JOIN CUSTOM_D0TRN b WITH (NOLOCK) ON a.FORM_NO = b.FORM_NO
        ) kanan ON kiri.c045 = kanan.dn_ref
        WHERE (NOT kiri.c045 IS NULL)
        ORDER BY kiri.category ASC, kiri.c055 ASC, kiri.c010 ASC";

        $res = sqlsrv_query($conn, $sql, [$targetDate]);
        $rows = [];
        if ($res) {
            while ($r = sqlsrv_fetch_array($res, SQLSRV_FETCH_ASSOC)) {
                $ocDt = ($r['oc_dt'] instanceof DateTime) ? $r['oc_dt']->format('Y-m-d') : ($r['oc_dt'] ? substr($r['oc_dt'], 0, 10) : '-');
                $dnDt = ($r['dn_dt'] instanceof DateTime) ? $r['dn_dt']->format('Y-m-d') : ($r['dn_dt'] ? substr($r['dn_dt'], 0, 10) : '-');
                $invDt = ($r['inv_dt'] instanceof DateTime) ? $r['inv_dt']->format('Y-m-d') : ($r['inv_dt'] ? substr($r['inv_dt'], 0, 10) : '-');

                $noAju = trim($r['no_aju'] ?? '');

                $rows[] = [
                    'category' => trim($r['category'] ?? '-'),
                    'c055'     => trim($r['c055'] ?? ''),       // IN Number
                    'c045'     => trim($r['c045'] ?? ''),       // DN Number
                    'dn_pass'  => trim($r['dn_pass'] ?? 'N'),   // Check WH
                    'c010'     => trim($r['c010'] ?? '-'),      // PO Number / Partner Info
                    'oc_dt'    => $ocDt,
                    'dn_dt'    => $dnDt,
                    'inv_dt'   => $invDt,
                    'no_aju'   => $noAju,
                    'cust_cd'  => trim($r['cust_cd'] ?? ''),
                    'customer' => trim($r['customer'] ?? ''),
                    'c000'     => trim($r['c000'] ?? ''),
                    'has_aju'  => !empty($noAju)
                ];
            }
        }
        echo json_encode(['success' => true, 'data' => $rows]);
        exit;
    }

    if ($action === 'get_details') {
        if (!$conn) {
            echo json_encode(['success' => false, 'message' => 'Koneksi Winline tidak tersedia', 'data' => []]);
            exit;
        }

        $invNo = trim($_GET['inv_no'] ?? '');
        $c000  = trim($_GET['c000'] ?? '');

        if (empty($invNo) && empty($c000)) {
            echo json_encode(['success' => false, 'message' => 'Parameter invoice tidak valid', 'data' => []]);
            exit;
        }

        // Auto-lookup c000 dari t025 jika c000 kosong
        if (empty($c000) && !empty($invNo)) {
            $qLookup = sqlsrv_query($conn, "SELECT TOP 1 c000 FROM cwldata..t025 WITH (NOLOCK) WHERE c055 = ? OR c045 = ?", [$invNo, $invNo]);
            if ($qLookup && $rL = sqlsrv_fetch_array($qLookup, SQLSRV_FETCH_ASSOC)) {
                $c000 = trim($rL['c000'] ?? '');
            }
        }

        // Match key
        $matchKey = !empty($c000) ? $c000 : $invNo;

        // Ambil data master bc_material untuk validasi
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
                        'sat'    => trim($m['KODE_SATUAN'])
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
                            'sat'    => trim($m['KODE_SATUAN'])
                        ];
                    }
                }
            }
        }

        $sqlDtl = "SELECT
            LEFT(t26.c003, 
                 CASE 
                     WHEN CHARINDEX('-', t26.c003, CHARINDEX('-', t26.c003) + 1) <= 0 THEN LEN(t26.c003) 
                     ELSE CHARINDEX('-', t26.c003, CHARINDEX('-', t26.c003) + 1) - 1 
                 END) AS item_nr,
            MAX(t26.c003) AS raw_code,
            COALESCE(t24_descr.c003, t26.c003) AS descr, 
            COALESCE(t301.c002, '-') AS warna,  
            SUM(t26.c006) AS quantity,  
            t26.c007 AS unit_price,  
            SUM(t26.c031) AS amount, 
            t26.c067 AS oc_no,  
            t26.c015 AS uom, 
            t26.c076 AS spek_lain
        FROM cwldata..t026 AS t26 WITH (NOLOCK)
        LEFT JOIN cwldata..t301 WITH (NOLOCK) ON 
            t26.mesocomp = t301.mesocomp 
            AND t26.mesoyear = t301.mesoyear 
            AND t301.c001 = SUBSTRING(t26.c003, CHARINDEX('-', t26.c003, 1) + 1, 4) 
            AND LEFT(t301.c000, 1) = '1' 
        LEFT JOIN cwldata..t024 AS t24_descr WITH (NOLOCK) ON 
            t26.mesocomp = t24_descr.mesocomp 
            AND t26.mesoyear = t24_descr.mesoyear 
            AND t24_descr.c002 = t26.c003
        WHERE (t26.c005 > 0) 
          AND (t26.c006 > 0) 
          AND (t26.c003 <> 'TEXT')
          AND (t26.c055 <> 13)
          AND (t26.c000 LIKE ? OR t26.c000 LIKE ?)";

        $p1 = $matchKey . '%';
        $p2 = (!empty($invNo) ? $invNo : $matchKey) . '%';
        $res = sqlsrv_query($conn, $sqlDtl . " GROUP BY 
            t26.c000, 
            t26.mesoyear,  
            LEFT(t26.c003, 
                 CASE 
                     WHEN CHARINDEX('-', t26.c003, CHARINDEX('-', t26.c003) + 1) <= 0 THEN LEN(t26.c003) 
                     ELSE CHARINDEX('-', t26.c003, CHARINDEX('-', t26.c003) + 1) - 1 
                 END),
            t24_descr.c003, 
            t26.c003,
            t301.c002, 
            t26.c007, 
            t26.c067, 
            t26.c015, 
            t26.c076
        ORDER BY item_nr ASC", [$p1, $p2]);

        $items = [];
        $totQty = 0;
        $totAmt = 0;
        $unregCount = 0;

        if ($res) {
            while ($r = sqlsrv_fetch_array($res, SQLSRV_FETCH_ASSOC)) {
                $qty = (float)($r['quantity'] ?? 0);
                $prc = (float)($r['unit_price'] ?? 0);
                $amt = (float)($r['amount'] ?? 0);
                $totQty += $qty;
                $totAmt += $amt;

                $itemNr  = trim($r['item_nr'] ?? '');
                $rawCode = trim($r['raw_code'] ?? $itemNr);

                // Buat kandidat tingkatan kode (L3, L2, L1)
                $parts = explode('-', $rawCode ?: $itemNr);
                $candidates = [];
                if (count($parts) >= 3) {
                    $candidates[3] = $parts[0] . '-' . $parts[1] . '-' . $parts[2];
                    $candidates[2] = $parts[0] . '-' . $parts[1];
                    $candidates[1] = $parts[0];
                } elseif (count($parts) == 2) {
                    $candidates[2] = $parts[0] . '-' . $parts[1];
                    $candidates[1] = $parts[0];
                } else {
                    $candidates[1] = $rawCode ?: $itemNr;
                }

                $candList = [];
                $bestCand = null;
                $bestLvl  = 0;
                foreach ([3, 2, 1] as $lvl) {
                    if (isset($candidates[$lvl])) {
                        $cCode = $candidates[$lvl];
                        $cUpper = strtoupper($cCode);
                        $isReg = isset($masterMaterials[$cUpper]);
                        $mInfo = $isReg ? $masterMaterials[$cUpper] : null;
                        $candList[] = [
                            'level'      => $lvl,
                            'code'       => $cCode,
                            'registered' => $isReg,
                            'uraian'     => $mInfo['uraian'] ?? '',
                            'hs'         => $mInfo['hs'] ?? '',
                            'sat'        => $mInfo['sat'] ?? ''
                        ];
                        if ($isReg && $bestCand === null) {
                            $bestCand = $cCode;
                            $bestLvl  = $lvl;
                        }
                    }
                }

                // Cek apakah itemNr langsung terdaftar di bc_material
                $upperNr = strtoupper($itemNr);
                $isDirectReg = isset($masterMaterials[$upperNr]);

                $effectiveCode = $itemNr;
                $isRegistered = $isDirectReg;
                $matchedLevel = 0;

                if ($isDirectReg) {
                    $matchedLevel = count(explode('-', $itemNr));
                    $masterInfo = $masterMaterials[$upperNr];
                    $hsCode = !empty($masterInfo['hs']) ? $masterInfo['hs'] : lookupItemHsCode($conn, $koneksi, $itemNr);
                    $descr  = !empty($masterInfo['uraian']) ? $masterInfo['uraian'] : trim($r['descr'] ?? '');
                } else {
                    $unregCount++;
                    $hsCode = lookupItemHsCode($conn, $koneksi, $itemNr);
                    $descr  = trim($r['descr'] ?? '');
                }

                $items[] = [
                    'item_nr'          => $itemNr,
                    'raw_code'         => $rawCode,
                    'effective_code'   => $effectiveCode,
                    'is_registered'    => $isRegistered,
                    'matched_level'    => $matchedLevel,
                    'suggested_code'   => $bestCand,
                    'suggested_level'  => $bestLvl,
                    'suggested_master' => ($bestCand && isset($masterMaterials[strtoupper($bestCand)])) ? $masterMaterials[strtoupper($bestCand)] : null,
                    'candidates'       => $candList,
                    'hs'               => $hsCode,
                    'descr'            => $descr,
                    'warna'            => trim($r['warna'] ?? '-'),
                    'quantity'         => $qty,
                    'unit_price'       => $prc,
                    'amount'           => $amt,
                    'oc_no'            => trim($r['oc_no'] ?? '-'),
                    'uom'              => trim($r['uom'] ?? 'PR'),
                    'spek_lain'        => trim($r['spek_lain'] ?? '-')
                ];
            }
        }

        echo json_encode([
            'success'            => true,
            'data'               => $items,
            'total_qty'          => $totQty,
            'total_amt'          => $totAmt,
            'unregistered_count' => $unregCount,
            'all_registered'     => ($unregCount === 0)
        ]);
        exit;
    }

    if ($action === 'search_material') {
        $q = trim($_GET['q'] ?? '');
        $limit = 25;
        if (strlen($q) < 1) {
            echo json_encode(['success' => true, 'data' => []]);
            exit;
        }
        $escQ = $koneksi->real_escape_string($q);
        $sql = "SELECT KODE_BARANG, URAIAN, POS_TARIF, KODE_SATUAN, cmp_id
                FROM bc_material 
                WHERE (cmp_id = '$escCmp' OR cmp_id = '') 
                  AND (KODE_BARANG LIKE '%$escQ%' OR URAIAN LIKE '%$escQ%' OR POS_TARIF LIKE '%$escQ%')
                ORDER BY CASE WHEN KODE_BARANG LIKE '$escQ%' THEN 1 ELSE 2 END, KODE_BARANG ASC 
                LIMIT $limit";
        $res = $koneksi->query($sql);
        $rows = [];
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $rows[] = [
                    'kode'   => trim($r['KODE_BARANG']),
                    'uraian' => trim($r['URAIAN']),
                    'hs'     => trim($r['POS_TARIF']),
                    'sat'    => trim($r['KODE_SATUAN']),
                    'cmp_id' => trim($r['cmp_id'])
                ];
            }
        }
        echo json_encode(['success' => true, 'data' => $rows]);
        exit;
    }

    if ($action === 'check_master_materials') {
        $rawDocs = $_POST['doc_nos'] ?? ($_GET['doc_nos'] ?? []);
        if (is_string($rawDocs)) {
            $rawDocs = json_decode($rawDocs, true) ?: [$rawDocs];
        }
        $itemMappings = $_POST['item_mappings'] ?? [];
        if (is_string($itemMappings)) {
            $itemMappings = json_decode($itemMappings, true) ?: [];
        }

        if (empty($rawDocs)) {
            echo json_encode(['success' => false, 'message' => 'Tidak ada invoice yang dipilih']);
            exit;
        }

        // Ambil item dari Winline
        $winlineRes = getWinlineDocumentItems($conn, 'sales_invoice', $rawDocs, $koneksi);
        $items = $winlineRes['items'] ?? [];

        // Load master bc_material
        $masterMaterials = [];
        $qMat = $koneksi->query("SELECT KODE_BARANG, URAIAN, POS_TARIF, KODE_SATUAN FROM bc_material WHERE cmp_id = '$escCmp' OR cmp_id = ''");
        if ($qMat) {
            while ($m = $qMat->fetch_assoc()) {
                $masterMaterials[strtoupper(trim($m['KODE_BARANG']))] = true;
            }
        }
        if (empty($masterMaterials)) {
            $qMat = $koneksi->query("SELECT KODE_BARANG FROM bc_material LIMIT 10000");
            if ($qMat) {
                while ($m = $qMat->fetch_assoc()) {
                    $masterMaterials[strtoupper(trim($m['KODE_BARANG']))] = true;
                }
            }
        }

        $unregistered = [];
        foreach ($items as $it) {
            $code = trim($it['kode']);
            $targetCode = $code;

            // Cek explicit mapping dari client
            if (!empty($itemMappings)) {
                if (isset($itemMappings[$code])) {
                    $targetCode = trim($itemMappings[$code]);
                } elseif (isset($itemMappings[strtoupper($code)])) {
                    $targetCode = trim($itemMappings[strtoupper($code)]);
                }
            }

            // Jika belum di master, cek candidate L3 -> L2 -> L1
            if (!isset($masterMaterials[strtoupper($targetCode)])) {
                $parts = explode('-', $targetCode);
                if (count($parts) >= 3) {
                    $candL3 = $parts[0] . '-' . $parts[1] . '-' . $parts[2];
                    $candL2 = $parts[0] . '-' . $parts[1];
                    $candL1 = $parts[0];
                    if (isset($masterMaterials[strtoupper($candL3)])) {
                        $targetCode = $candL3;
                    } elseif (isset($masterMaterials[strtoupper($candL2)])) {
                        $targetCode = $candL2;
                    } elseif (isset($masterMaterials[strtoupper($candL1)])) {
                        $targetCode = $candL1;
                    }
                } elseif (count($parts) == 2) {
                    $candL2 = $parts[0] . '-' . $parts[1];
                    $candL1 = $parts[0];
                    if (isset($masterMaterials[strtoupper($candL2)])) {
                        $targetCode = $candL2;
                    } elseif (isset($masterMaterials[strtoupper($candL1)])) {
                        $targetCode = $candL1;
                    }
                }
            }

            if (!isset($masterMaterials[strtoupper($targetCode)])) {
                $unregistered[] = [
                    'doc_no'    => $it['doc_no'] ?? '',
                    'item_code' => $code,
                    'uraian'    => $it['uraian'] ?? ''
                ];
            }
        }

        if (!empty($unregistered)) {
            echo json_encode([
                'success'            => false,
                'valid'              => false,
                'unregistered_count' => count($unregistered),
                'unregistered_items' => $unregistered,
                'message'            => 'Terdapat ' . count($unregistered) . ' kode barang belum terdaftar di Master IT Inventory (bc_material)!'
            ]);
            exit;
        }

        echo json_encode([
            'success' => true,
            'valid'   => true,
            'message' => 'Semua kode barang valid dan terdaftar di Master IT Inventory'
        ]);
        exit;
    }

    if ($action === 'create_ceisa_doc') {
        $rawDocs = $_POST['doc_nos'] ?? [];
        if (is_string($rawDocs)) {
            $rawDocs = json_decode($rawDocs, true) ?: [$rawDocs];
        }
        $targetBc = trim($_POST['target_bc'] ?? '27');
        $itemMappings = $_POST['item_mappings'] ?? [];
        if (is_string($itemMappings)) {
            $itemMappings = json_decode($itemMappings, true) ?: [];
        }

        if (empty($rawDocs)) {
            echo json_encode(['success' => false, 'message' => 'Tidak ada invoice yang dipilih!']);
            exit;
        }

        // Panggil engine integrasi Winline H2H dengan parameter $itemMappings
        $res = executeWinlineH2hIntegration($koneksi, $sessionCmpId, '', $rawDocs, 'sales_invoice', $targetBc, null, true, $itemMappings);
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
    <title>Winline ERP — Sales Invoice (Find Invoice)</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <script src="/assets/sweetalert2.all.min.js"></script>
    <script src="/assets/sweetalert-theme.js"></script>
    <script>
        if (typeof Swal === 'undefined') {
            document.write('<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"><\/script>');
        }
    </script>
    <style>
        :root {
            --bg-page: #f0f2f5;
            --bg-card: #ffffff;
            --border-color: #e8e8e8;
            --text-main: #262626;
            --text-muted: #8c8c8c;
            --primary: #1890ff;
            --primary-hover: #40a9ff;
            --primary-active: #096dd9;
            --success: #52c41a;
            --warning: #faad14;
            --danger: #f5222d;
            --cyan-highlight: #e0f7fa;
            --cyan-accent: #00bcd4;
            --row-selected: #e6f7ff;
            --table-header-bg: #fafafa;
        }
        body.theme-dark {
            --bg-page: #141414;
            --bg-card: #1f1f1f;
            --border-color: #303030;
            --text-main: #e0e0e0;
            --text-muted: #808080;
            --primary: #177ddc;
            --primary-hover: #3c9ae8;
            --primary-active: #1765ad;
            --success: #49aa19;
            --warning: #d89614;
            --danger: #a61d24;
            --cyan-highlight: #133a40;
            --cyan-accent: #13c2c2;
            --row-selected: #113550;
            --table-header-bg: #262626;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; font-size: 11px; }
        body { background-color: var(--bg-page); color: var(--text-main); height: 100vh; overflow: hidden; display: flex; flex-direction: column; }
        
        /* HEADER APP */
        .app-topbar {
            height: 38px;
            background: var(--bg-card);
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 12px;
            flex-shrink: 0;
        }
        .app-title-area {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .app-title {
            font-size: 12.5px;
            font-weight: 700;
            color: var(--text-main);
        }
        .app-company-badge {
            background: rgba(24, 144, 255, 0.1);
            color: var(--primary);
            padding: 2px 7px;
            border-radius: 10px;
            font-size: 10px;
            font-weight: 600;
        }

        /* MAIN CONTAINER (SPLIT PANE) */
        .pb-workspace {
            display: flex;
            flex: 1;
            overflow: hidden;
        }

        /* LEFT SIDEBAR: Customer & Category */
        .pb-left-pane {
            width: 290px;
            background: var(--bg-card);
            border-right: 1px solid var(--border-color);
            display: flex;
            flex-direction: column;
            flex-shrink: 0;
            overflow: hidden;
        }
        .left-search-box {
            padding: 6px 8px;
            border-bottom: 1px solid var(--border-color);
            background: var(--bg-card);
        }
        .left-search-input {
            width: 100%;
            height: 28px;
            padding: 0 8px 0 28px;
            border: 1px solid var(--border-color);
            border-radius: 4px;
            background: var(--bg-page);
            color: var(--text-main);
            outline: none;
            font-size: 10.5px;
        }
        .left-search-wrap {
            position: relative;
        }
        .left-search-wrap i {
            position: absolute;
            left: 9px;
            top: 8px;
            color: var(--text-muted);
            font-size: 11px;
        }

        .dw-panel-header {
            background: var(--table-header-bg);
            padding: 5px 10px;
            font-weight: 700;
            font-size: 11px;
            color: var(--text-main);
            border-bottom: 1px solid var(--border-color);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .dw-panel-header span.badge {
            font-size: 9.5px;
            font-weight: 600;
            padding: 1px 5px;
            border-radius: 8px;
            background: var(--primary);
            color: #fff;
        }

        /* Customer List */
        .dw-customer-scroll {
            height: 48%;
            overflow-y: auto;
            border-bottom: 2px solid var(--border-color);
        }
        /* Category List */
        .dw-category-scroll {
            flex: 1;
            overflow-y: auto;
        }

        .dw-table {
            width: 100%;
            border-collapse: collapse;
        }
        .dw-table th {
            position: sticky;
            top: 0;
            background: var(--table-header-bg);
            color: var(--text-muted);
            font-size: 10px;
            text-align: left;
            padding: 4px 8px;
            border-bottom: 1px solid var(--border-color);
            z-index: 10;
        }
        .dw-table td {
            padding: 5px 8px;
            border-bottom: 1px solid var(--border-color);
            cursor: pointer;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 190px;
            font-size: 10.5px;
        }
        .dw-table td strong {
            font-size: 10.5px;
        }
        .dw-table td div {
            font-size: 9.5px;
        }
        .dw-table tr:hover td {
            background: rgba(24, 144, 255, 0.06);
        }
        .dw-table tr.active td {
            background: var(--row-selected) !important;
            font-weight: 700;
            color: var(--primary);
        }
        /* Highlight Cyan if cek = 0 */
        .dw-table tr.all-done td {
            background: var(--cyan-highlight);
        }
        .dw-table tr.all-done:hover td {
            background: #b2ebf2;
        }

        /* RIGHT MAIN PANE */
        .pb-right-pane {
            flex: 1;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            background: var(--bg-page);
        }

        /* TOOLBAR */
        .pb-toolbar {
            background: var(--bg-card);
            border-bottom: 1px solid var(--border-color);
            padding: 5px 12px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            flex-wrap: wrap;
        }
        .pb-toolbar-left {
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .pb-toolbar-right {
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .filter-label {
            font-weight: 700;
            color: var(--text-main);
            font-size: 10.5px;
        }
        .date-control {
            height: 26px;
            padding: 0 6px;
            border: 1px solid var(--border-color);
            border-radius: 4px;
            background: var(--bg-card);
            color: var(--text-main);
            outline: none;
            font-weight: 600;
            font-size: 10.5px;
        }

        /* BUTTONS */
        .btn {
            height: 26px;
            padding: 0 10px;
            border-radius: 4px;
            border: 1px solid var(--border-color);
            background: var(--bg-card);
            color: var(--text-main);
            cursor: pointer;
            font-weight: 600;
            font-size: 10.5px;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            transition: all 0.2s;
        }
        .btn:hover {
            border-color: var(--primary);
            color: var(--primary);
        }
        .btn-primary {
            background: var(--primary);
            color: #fff;
            border-color: var(--primary);
        }
        .btn-primary:hover {
            background: var(--primary-hover);
            color: #fff;
            border-color: var(--primary-hover);
        }
        .btn-success {
            background: var(--success);
            color: #fff;
            border-color: var(--success);
        }
        .btn-success:hover {
            opacity: 0.9;
        }
        .btn-refresh {
            background: linear-gradient(135deg, #1890ff, #096dd9);
            color: #fff;
            border: none;
            font-weight: 700;
            font-size: 10.5px;
            box-shadow: 0 1px 3px rgba(24, 144, 255, 0.2);
        }
        .btn-refresh:hover {
            opacity: 0.95;
            color: #fff;
        }
        .btn-all-toggle {
            height: 20px;
            width: 22px;
            padding: 0;
            display: inline-flex;
            justify-content: center;
            align-items: center;
            border-radius: 3px;
            border: 1px solid #1890ff;
            background: #e6f7ff;
            color: #1890ff;
            font-weight: 700;
            cursor: pointer;
            font-size: 10px;
        }

        /* TOP MASTER TABLE */
        .dw-master-container {
            height: 52%;
            display: flex;
            flex-direction: column;
            background: var(--bg-card);
            margin: 5px 10px 3px 10px;
            border: 1px solid var(--border-color);
            border-radius: 6px;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
        }
        .dw-master-titlebar {
            padding: 4px 10px;
            background: var(--table-header-bg);
            border-bottom: 1px solid var(--border-color);
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 11px;
        }
        .dw-master-titlebar strong {
            font-size: 11px;
        }
        .dw-master-scroll {
            flex: 1;
            overflow: auto;
        }

        /* BOTTOM DETAIL TABLE */
        .dw-detail-container {
            flex: 1;
            display: flex;
            flex-direction: column;
            background: var(--bg-card);
            margin: 3px 10px 5px 10px;
            border: 1px solid var(--border-color);
            border-radius: 6px;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
        }
        .dw-detail-titlebar {
            padding: 4px 10px;
            background: var(--table-header-bg);
            border-bottom: 1px solid var(--border-color);
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 11px;
        }
        .dw-detail-titlebar strong {
            font-size: 11px;
        }
        .dw-detail-scroll {
            flex: 1;
            overflow: auto;
        }

        /* DATA TABLES GRID */
        .grid-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            font-size: 10.5px;
        }
        .grid-table th {
            position: sticky;
            top: 0;
            background: var(--table-header-bg);
            color: var(--text-main);
            font-weight: 600;
            font-size: 10px;
            padding: 5px 7px;
            border-bottom: 1px solid var(--border-color);
            border-right: 1px solid var(--border-color);
            white-space: nowrap;
            z-index: 5;
        }
        .grid-table td {
            padding: 4px 7px;
            border-bottom: 1px solid var(--border-color);
            border-right: 1px solid var(--border-color);
            white-space: nowrap;
            font-size: 10.5px;
        }
        .grid-table tr:hover td {
            background: rgba(24, 144, 255, 0.05);
        }
        .grid-table tr.active td {
            background: var(--row-selected) !important;
        }
        .grid-table tr.has-aju td.col-aju {
            background: var(--cyan-highlight);
            font-weight: 700;
            color: #00796b;
        }
        body.theme-dark .grid-table tr.has-aju td.col-aju {
            color: #80deea;
        }

        /* BADGES */
        .badge-wh {
            display: inline-block;
            padding: 0 4px;
            border-radius: 3px;
            font-size: 9px;
            font-weight: 700;
            text-align: center;
        }
        .badge-wh-y {
            background: #e6ffed;
            color: #389e0d;
            border: 1px solid #b7eb8f;
        }
        .badge-wh-n {
            background: #f5f5f5;
            color: #8c8c8c;
            border: 1px solid #d9d9d9;
        }

        .badge-aju {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            background: rgba(0, 188, 212, 0.15);
            color: #00838f;
            border: 1px solid rgba(0, 188, 212, 0.3);
            padding: 1px 6px;
            border-radius: 4px;
            font-family: monospace;
            font-weight: 700;
            font-size: 10px;
            text-decoration: none;
        }
        .badge-aju:hover {
            background: rgba(0, 188, 212, 0.25);
            color: #006064;
        }

        /* HORIZONTAL RESIZABLE SPLITBAR */
        .dw-splitbar-h {
            height: 9px;
            margin: 1px 10px;
            cursor: row-resize;
            display: flex;
            align-items: center;
            justify-content: center;
            background: transparent;
            position: relative;
            z-index: 20;
            user-select: none;
            transition: background 0.15s ease;
        }
        .dw-splitbar-h:hover, .dw-splitbar-h.dragging {
            background: rgba(24, 144, 255, 0.12);
        }
        .dw-splitbar-handle {
            width: 44px;
            height: 4px;
            background: #bfbfbf;
            border-radius: 2px;
            transition: background 0.15s ease, width 0.15s ease;
        }
        .dw-splitbar-h:hover .dw-splitbar-handle, .dw-splitbar-h.dragging .dw-splitbar-handle {
            background: var(--primary);
            width: 64px;
        }
        body.theme-dark .dw-splitbar-handle {
            background: #555555;
        }
        body.theme-dark .dw-splitbar-h:hover .dw-splitbar-handle, body.theme-dark .dw-splitbar-h.dragging .dw-splitbar-handle {
            background: var(--primary);
        }

        /* STATUS BADGES IN DETAIL TITLEBAR */
        .badge-status {
            padding: 2px 7px;
            border-radius: 10px;
            font-size: 10px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .badge-status-ok {
            background: #e6f7ff;
            color: #0284c7;
            border: 1px solid #bae0ff;
        }
        body.theme-dark .badge-status-ok {
            background: #082f49;
            color: #38bdf8;
            border-color: #0369a1;
        }
        .badge-status-err {
            background: #fee2e2;
            color: #b91c1c;
            border: 1px solid #fecaca;
        }
        body.theme-dark .badge-status-err {
            background: #450a0a;
            color: #fca5a5;
            border-color: #7f1d1d;
        }

        /* RED CELL FOR UNREGISTERED ITEMS */
        td.cell-unregistered {
            background-color: #fee2e2 !important;
            color: #991b1b !important;
            border-color: #fca5a5 !important;
            font-weight: 700;
        }
        body.theme-dark td.cell-unregistered {
            background-color: #450a0a !important;
            color: #fca5a5 !important;
            border-color: #991b1b !important;
        }

        /* QUICK BUTTONS IN CELLS */
        .btn-cell-quick {
            padding: 1px 6px;
            font-size: 9px;
            font-weight: 600;
            border-radius: 3px;
            cursor: pointer;
            border: 1px solid;
            display: inline-flex;
            align-items: center;
            gap: 3px;
            margin-left: 4px;
            line-height: 1.3;
        }
        .btn-cand-apply {
            background: #ecfdf5;
            color: #047857;
            border-color: #a7f3d0;
        }
        .btn-cand-apply:hover {
            background: #10b981;
            color: #ffffff;
        }
        body.theme-dark .btn-cand-apply {
            background: #064e3b;
            color: #6ee7b7;
            border-color: #047857;
        }
        .btn-item-pick {
            background: #eff6ff;
            color: #1d4ed8;
            border-color: #bfdbfe;
        }
        .btn-item-pick:hover {
            background: #2563eb;
            color: #ffffff;
        }
        body.theme-dark .btn-item-pick {
            background: #1e3a8a;
            color: #93c5fd;
            border-color: #1d4ed8;
        }

        /* FOOTER SUMMARY */
        .grid-summary-footer {
            background: var(--table-header-bg);
            border-top: 1px solid var(--border-color);
            padding: 4px 12px;
            display: flex;
            justify-content: flex-end;
            gap: 16px;
            font-weight: 700;
            font-size: 11px;
            flex-shrink: 0;
        }

        /* EMPTY STATES */
        .empty-placeholder {
            padding: 18px;
            text-align: center;
            color: var(--text-muted);
            font-size: 10.5px;
        }

        /* MODAL */
        .modal-overlay {
            display: none;
            position: fixed;
            top: 0; left: 0; width: 100vw; height: 100vh;
            background: rgba(0,0,0,0.5);
            z-index: 1000;
            align-items: center;
            justify-content: center;
        }
        .modal-card {
            background: var(--bg-card);
            border-radius: 8px;
            width: 480px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.2);
            overflow: hidden;
            display: flex;
            flex-direction: column;
        }
        .modal-header {
            padding: 12px 16px;
            border-bottom: 1px solid var(--border-color);
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-weight: 700;
            font-size: 14px;
        }
        .modal-body {
            padding: 16px;
        }
        .modal-footer {
            padding: 10px 16px;
            border-top: 1px solid var(--border-color);
            display: flex;
            justify-content: flex-end;
            gap: 8px;
            background: var(--table-header-bg);
        }
        .form-group {
            margin-bottom: 14px;
        }
        .form-group label {
            display: block;
            margin-bottom: 5px;
            font-weight: 600;
        }
        .form-control {
            width: 100%;
            height: 34px;
            padding: 0 10px;
            border: 1px solid var(--border-color);
            border-radius: 4px;
            background: var(--bg-card);
            color: var(--text-main);
        }

        /* SWEETALERT2 STYLING CUSTOM */
        .swal-custom-details {
            text-align: left;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 12px 16px;
            margin: 12px 0 6px 0;
            font-size: 13px;
        }
        body.theme-dark .swal-custom-details {
            background: #1e293b !important;
            border-color: #334155 !important;
            color: #e2e8f0 !important;
        }
        .swal-custom-doclist {
            max-height: 85px;
            overflow-y: auto;
            font-family: monospace;
            font-size: 11.5px;
            color: #334155;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 4px;
            padding: 6px 10px;
            line-height: 1.5;
            word-break: break-all;
        }
        body.theme-dark .swal-custom-doclist {
            background: #0f172a !important;
            border-color: #334155 !important;
            color: #94a3b8 !important;
        }
        .swal-timer-countdown {
            font-size: 13px;
            color: #475569;
            margin-top: 10px;
            text-align: center;
        }
        body.theme-dark .swal-timer-countdown {
            color: #94a3b8 !important;
        }
    </style>
</head>
<body class="<?= ($theme === 'dark') ? 'theme-dark' : '' ?>">

    <!-- TOPBAR -->
    <header class="app-topbar">
        <div class="app-title-area">
            <span class="app-title"><i class="fa-solid fa-file-invoice-dollar" style="color: var(--primary); margin-right: 4px;"></i> <span data-i18n="si_title">Winline ERP — Sales Invoice</span></span>
            <span class="app-company-badge"><i class="fa-solid fa-building"></i> <?= htmlspecialchars($sessionCmpId) ?> (<?= htmlspecialchars($compProfile['company_name'] ?? 'PT FRAMAS INDONESIA') ?>)</span>
        </div>
        <div class="header-actions" style="display: flex; align-items: center; gap: 8px;">
            <button class="btn btn-refresh" id="btnRefreshMerge" onclick="executeRefreshMerge()" title="Klik untuk melakukan rekonsiliasi kategori MERGE dan memuat data Winline">
                <i class="fa-solid fa-arrows-rotate" id="refreshMergeIcon"></i> <span data-i18n="btn_refresh">:: Refresh ::</span>
            </button>
        </div>
    </header>

    <!-- WORKSPACE (SPLIT VIEW) -->
    <main class="pb-workspace">
        
        <!-- LEFT PANEL: CUSTOMER & CATEGORY LIST -->
        <aside class="pb-left-pane">
            <!-- Search Cust (sle_1) -->
            <div class="left-search-box">
                <div class="left-search-wrap">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" id="sleCust" class="left-search-input" placeholder="Cari Cust (Ketik kode / nama)..." data-i18n-placeholder="search_placeholder" oninput="filterCustomerList()">
                </div>
            </div>

            <!-- Customer List -->
            <div class="dw-panel-header">
                <span><i class="fa-solid fa-users"></i> Customer</span>
                <span id="custCountBadge" class="badge">0</span>
            </div>
            <div class="dw-customer-scroll">
                <table class="dw-table" id="dwCustomerTable">
                    <thead>
                        <tr>
                            <th>Customer</th>
                            <th style="width: 50px; text-align: center;">Cek</th>
                        </tr>
                    </thead>
                    <tbody id="dwCustomerBody">
                        <tr><td colspan="2" class="empty-placeholder">Memuat customer...</td></tr>
                    </tbody>
                </table>
            </div>

            <!-- Category List -->
            <div class="dw-panel-header">
                <span><i class="fa-solid fa-layer-group"></i> Category</span>
                <span id="catCountBadge" class="badge">0</span>
            </div>
            <div class="dw-category-scroll">
                <table class="dw-table" id="dwCategoryTable">
                    <thead>
                        <tr>
                            <th>Category</th>
                            <th style="width: 50px; text-align: center;">Cek</th>
                        </tr>
                    </thead>
                    <tbody id="dwCategoryBody">
                        <tr><td colspan="2" class="empty-placeholder">Pilih customer di atas</td></tr>
                    </tbody>
                </table>
            </div>
        </aside>

        <!-- RIGHT PANEL: TOOLBAR + Invoices Master + Detail Items -->
        <section class="pb-right-pane">
            
            <!-- TOOLBAR -->
            <div class="pb-toolbar">
                <div class="pb-toolbar-left">
                    <span class="filter-label"><i class="fa-solid fa-calendar-day"></i> Date :</span>
                    <input type="date" id="datePicker" class="date-control" value="<?= htmlspecialchars($selectedDate) ?>" onchange="onDateChange()">
                    <button class="btn" onclick="stepDate(-1)" title="Hari Sebelumnya"><i class="fa-solid fa-chevron-left"></i></button>
                    <button class="btn" onclick="setDateToday()" title="Hari Ini">Hari Ini</button>
                    <button class="btn" onclick="stepDate(1)" title="Hari Berikutnya"><i class="fa-solid fa-chevron-right"></i></button>
                </div>
                <div class="pb-toolbar-right">
                    <button class="btn btn-primary" id="btnCreateDoc" onclick="openCreateDocModal()" disabled>
                        <i class="fa-solid fa-file-circle-plus"></i> Buat Dokumen Pabean (<span id="selectedCount">0</span>)
                    </button>
                    <button class="btn" onclick="exportInvoicesCsv()" title="Export tabel ke file CSV">
                        <i class="fa-solid fa-file-excel"></i> Export Excel
                    </button>
                </div>
            </div>

            <!-- TOP MASTER TABLE -->
            <div class="dw-master-container" id="dwMasterContainer">
                <div class="dw-master-titlebar">
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <strong><i class="fa-solid fa-file-invoice"></i> Invoices Master</strong>
                        <span id="invoiceFilterInfo" style="color: var(--text-muted); font-size: 10px;">(Semua Data)</span>
                    </div>
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <input type="text" id="sleSearchMaster" placeholder="Cari di tabel (IN / DN / PO)..." class="date-control" style="height:22px; font-size:10px; padding: 0 6px;" oninput="renderInvoicesTable()">
                        <span id="masterTotalBadge" style="font-weight: 600; color: var(--text-muted); font-size: 10px;">0 Baris</span>
                    </div>
                </div>
                <div class="dw-master-scroll">
                    <table class="grid-table" id="dwMaintenanceTable">
                        <thead>
                            <tr>
                                <th style="width: 30px; text-align: center;">
                                    <button class="btn-all-toggle" id="btnToggleAll" onclick="toggleSelectAllUnassigned()" title="Toggle Select All unassigned AJU [A]">A</button>
                                </th>
                                <th>Category</th>
                                <th>IN Number</th>
                                <th>DN Number</th>
                                <th style="text-align: center;">Check WH</th>
                                <th>PO Number / Partner</th>
                                <th>Oc Dt</th>
                                <th>Dn Dt</th>
                                <th>Inv Dt</th>
                                <th>No Aju</th>
                            </tr>
                        </thead>
                        <tbody id="dwMaintenanceBody">
                            <tr><td colspan="10" class="empty-placeholder">Memuat data invoice...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- HORIZONTAL RESIZABLE SPLITBAR -->
            <div class="dw-splitbar-h" id="splitbarH" title="Geser ke atas/bawah untuk mengatur tinggi Invoices Master dan Detail Items (Double-click untuk reset 50%)">
                <div class="dw-splitbar-handle"></div>
            </div>

            <!-- BOTTOM DETAIL TABLE -->
            <div class="dw-detail-container" id="dwDetailContainer">
                <div class="dw-detail-titlebar">
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <strong><i class="fa-solid fa-box-open"></i> Detail Items</strong>
                        <span id="detailActiveDoc" style="font-weight: 600; color: var(--primary); font-size: 10.5px;">- Belum ada invoice dipilih -</span>
                        <span id="detailValidationBadge" class="badge-status badge-status-ok" style="display:none;"><i class="fa-solid fa-circle-check"></i> Semua Terdaftar</span>
                        <span id="detailValidationWarn" class="badge-status badge-status-err" style="display:none;"><i class="fa-solid fa-triangle-exclamation"></i> <b id="unregisteredCountText">0</b> Belum Terdaftar</span>
                    </div>
                    <div style="display: flex; align-items: center; gap: 6px;">
                        <button class="btn btn-sm" id="btnAutoMapMaster" onclick="autoMapAllDetails()" title="Otomatis petakan item belum terdaftar ke kandidat Master (L1/L2) yang cocok"><i class="fa-solid fa-wand-magic-sparkles" style="color: #1890ff;"></i> Auto-Map Master</button>
                        <button class="btn btn-sm" id="btnBulkEditModal" onclick="openBulkEditModal()" title="Buka dialog edit massal kode barang sesuai Master IT Inventory"><i class="fa-solid fa-tags" style="color: #722ed1;"></i> Edit Massal Kode Barang</button>
                        <span id="detailItemCount" style="font-weight: 600; color: var(--text-muted); font-size: 10px; margin-left: 4px;">0 Item</span>
                    </div>
                </div>
                <div class="dw-detail-scroll">
                    <table class="grid-table" id="dwDetailTable">
                        <thead>
                            <tr>
                                <th style="width: 35px; text-align: center;">No</th>
                                <th style="width: 85px;">No HS</th>
                                <th style="min-width: 170px;">Item Code</th>
                                <th>Description</th>
                                <th>Color</th>
                                <th style="text-align: right;">Quantity</th>
                                <th style="text-align: right;">Unit Price</th>
                                <th style="text-align: right;">Amount</th>
                                <th style="text-align: center;">UOM</th>
                                <th>Spek Lain</th>
                            </tr>
                        </thead>
                        <tbody id="dwDetailBody">
                            <tr><td colspan="10" class="empty-placeholder">Klik salah satu invoice di tabel atas untuk melihat rincian barang</td></tr>
                        </tbody>
                    </table>
                </div>
                <!-- Total summary footer -->
                <div class="grid-summary-footer">
                    <span>Total Qty: <strong id="sumFooterQty" style="color: var(--primary);">0.00</strong></span>
                    <span>Total Amount: <strong id="sumFooterAmt" style="color: var(--success);">$0.00</strong></span>
                </div>
            </div>

        </section>
    </main>

    <!-- MODAL SINGLE ITEM PICKER / GANTI KODE BARANG -->
    <div class="modal-overlay" id="singleItemPickerModal">
        <div class="modal-card" style="width: 580px; max-width: 95vw;">
            <div class="modal-header">
                <span><i class="fa-solid fa-pen-to-square"></i> Pilih / Ganti Kode Barang Master</span>
                <span style="cursor: pointer;" onclick="closeSingleItemPickerModal()"><i class="fa-solid fa-xmark"></i></span>
            </div>
            <div class="modal-body">
                <div style="background: var(--table-header-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 8px 12px; margin-bottom: 12px;">
                    <div style="display: flex; justify-content: space-between; margin-bottom: 4px;">
                        <span style="color: var(--text-muted);">Kode Asal Winline:</span>
                        <strong id="sipRawCode" style="font-family: monospace; font-size: 11.5px; color: var(--primary);">-</strong>
                    </div>
                    <div style="display: flex; justify-content: space-between;">
                        <span style="color: var(--text-muted);">Uraian Winline:</span>
                        <span id="sipRawDescr" style="font-weight: 600;">-</span>
                    </div>
                </div>

                <!-- Detected Candidates Section -->
                <div style="margin-bottom: 14px;">
                    <div style="font-weight: 700; margin-bottom: 6px; display: flex; align-items: center; gap: 5px;">
                        <i class="fa-solid fa-layer-group" style="color: var(--primary);"></i> Kandidat Tingkat Kode (Main Code / Size / Full):
                    </div>
                    <div id="sipCandidatesList" style="display: flex; flex-direction: column; gap: 6px;">
                        <!-- Generated by JS -->
                    </div>
                </div>

                <!-- Search bc_material Section -->
                <div>
                    <div style="font-weight: 700; margin-bottom: 6px; display: flex; align-items: center; gap: 5px;">
                        <i class="fa-solid fa-magnifying-glass" style="color: var(--primary);"></i> Cari Manual di Master IT Inventory (bc_material):
                    </div>
                    <div style="position: relative; margin-bottom: 8px;">
                        <input type="text" id="sipSearchInput" class="form-control" style="height: 30px; font-size: 11px;" placeholder="Ketik Kode Barang / Uraian / Pos Tarif HS..." oninput="onSipSearchInput()">
                    </div>
                    <div id="sipSearchResults" style="max-height: 160px; overflow-y: auto; border: 1px solid var(--border-color); border-radius: 4px; background: var(--bg-card);">
                        <table class="grid-table" style="width: 100%;">
                            <thead>
                                <tr>
                                    <th>Kode Barang</th>
                                    <th>Uraian</th>
                                    <th>No HS</th>
                                    <th style="width: 40px; text-align: center;">Sat</th>
                                    <th style="width: 50px; text-align: center;">Aksi</th>
                                </tr>
                            </thead>
                            <tbody id="sipSearchResultsBody">
                                <tr><td colspan="5" class="empty-placeholder">Ketik kata kunci untuk mencari di Master Barang</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="modal-footer" style="justify-content: space-between;">
                <div>
                    <label style="font-size: 10.5px; cursor: pointer; display: flex; align-items: center; gap: 4px;">
                        <input type="checkbox" id="sipApplyToAllMatching" checked> Terapkan ke semua item dengan kode asal ini
                    </label>
                </div>
                <div style="display: flex; gap: 8px;">
                    <button class="btn" onclick="closeSingleItemPickerModal()">Batal</button>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL BULK EDIT KODE BARANG -->
    <div class="modal-overlay" id="bulkEditModal">
        <div class="modal-card" style="width: 800px; max-width: 95vw;">
            <div class="modal-header">
                <span><i class="fa-solid fa-tags" style="color: #722ed1;"></i> Edit Massal Kode Barang (Master IT Inventory)</span>
                <span style="cursor: pointer;" onclick="closeBulkEditModal()"><i class="fa-solid fa-xmark"></i></span>
            </div>
            <div class="modal-body" style="max-height: 70vh; overflow-y: auto;">
                <div style="background: rgba(24, 144, 255, 0.08); border-left: 3px solid var(--primary); padding: 8px 12px; margin-bottom: 12px; font-size: 11px;">
                    <div style="font-weight: 700; margin-bottom: 3px; color: var(--primary);"><i class="fa-solid fa-circle-info"></i> Petunjuk Pemetaan & Grouping:</div>
                    Item Winline dengan format lengkap (Main Code + Size + Color) yang dipetakan ke Kode Barang Master yang sama akan <b>otomatis di-GROUPING</b> saat transfer ke CEISA 4.0 Staging H2H (Quantity & FOB diakumulasikan, harga satuan dihitung otomatis).
                </div>

                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; gap: 10px; flex-wrap: wrap;">
                    <div style="display: flex; align-items: center; gap: 6px;">
                        <button class="btn btn-primary" onclick="autoMapAllInBulkModal()" title="Otomatis gunakan kandidat master L1/L2 untuk semua baris yang belum terdaftar">
                            <i class="fa-solid fa-wand-magic-sparkles"></i> Auto-Map Semua ke Master
                        </button>
                    </div>
                    <div style="display: flex; align-items: center; gap: 6px;">
                        <span style="color: var(--text-muted); font-size: 10.5px;">Filter:</span>
                        <input type="text" id="bemSearchInput" placeholder="Filter kode / uraian..." class="date-control" style="height: 24px; font-size: 10.5px;" oninput="filterBulkEditRows()">
                    </div>
                </div>

                <div style="border: 1px solid var(--border-color); border-radius: 6px; overflow: hidden;">
                    <table class="grid-table" id="bemTable">
                        <thead>
                            <tr>
                                <th style="width: 30px; text-align: center;">No</th>
                                <th style="width: 140px;">Kode Winline</th>
                                <th>Uraian Winline</th>
                                <th style="width: 90px; text-align: center;">Status Master</th>
                                <th style="width: 180px;">Target Master (bc_material)</th>
                                <th style="width: 140px;">Opsi Cepat</th>
                            </tr>
                        </thead>
                        <tbody id="bemTableBody">
                            <tr><td colspan="6" class="empty-placeholder">Memuat data...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button class="btn" onclick="closeBulkEditModal()">Batal</button>
                <button class="btn btn-primary" onclick="applyBulkEditChanges()">
                    <i class="fa-solid fa-check"></i> Terapkan Pemetaan ke Detail
                </button>
            </div>
        </div>
    </div>

        </section>
    </main>

    <!-- MODAL GENERATE DOKUMEN PABEAN -->
    <div class="modal-overlay" id="createDocModal">
        <div class="modal-card">
            <div class="modal-header">
                <span><i class="fa-solid fa-file-signature"></i> Buat Dokumen Pabean (CEISA 4.0)</span>
                <span style="cursor: pointer;" onclick="closeCreateDocModal()"><i class="fa-solid fa-xmark"></i></span>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label>Jenis Dokumen Pabean (BC)</label>
                    <select id="modalTargetBc" class="form-control">
                        <option value="27">BC 2.7 — Pengeluaran Barang Antar TPB / Kawasan Berikat</option>
                        <option value="30">BC 3.0 — Pemberitahuan Ekspor Barang (PEB Ekspor)</option>
                        <option value="41">BC 4.1 — Pengeluaran ke TLDDP (Lokal)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Invoice yang Dipilih (<span id="modalDocCount">0</span> Dokumen)</label>
                    <div id="modalDocList" style="max-height: 120px; overflow-y: auto; background: var(--bg-page); border: 1px solid var(--border-color); border-radius: 4px; padding: 6px 10px; font-family: monospace; font-size: 11px;"></div>
                </div>
                <div style="font-size: 11px; color: var(--text-muted); background: rgba(24, 144, 255, 0.08); padding: 8px; border-radius: 4px;">
                    <i class="fa-solid fa-circle-info"></i> Sistem akan secara otomatis mengompilasi item barang dari Winline ERP, menghitung total FOB & berat, menyusun entitas Pemberitahu/Pengusaha/Penerima, mengunggah ke staging CEISA 4.0, dan memperbarui nomor AJU pada database Winline.
                </div>
            </div>
            <div class="modal-footer">
                <button class="btn" onclick="closeCreateDocModal()">Batal</button>
                <button class="btn btn-primary" id="btnSubmitCreate" onclick="submitCreateDoc()">
                    <i class="fa-solid fa-check"></i> Proses Pembuatan Dokumen
                </button>
            </div>
        </div>
    </div>

    <script>
        // State Management
        let allCustomers = [];
        let allCategories = [];
        let allInvoices = [];
        let currentCustCd = '';
        let currentCategory = '-ALL-';
        let selectedInvoices = new Set();
        let activeInvoiceRow = null;
        let isSelectAllMode = false;

        // Detail Items & Master Mapping State
        let activeInvoiceDetails = [];
        let customItemMappings = {}; // { [originalCode]: targetCode }
        let currentSinglePickerItem = null;
        let sipDebounceTimer = null;

        document.addEventListener('DOMContentLoaded', () => {
            initHorizontalSplitbar();
            loadAllData();
        });

        // =========================================================================
        // RESIZABLE HORIZONTAL SPLITBAR
        // =========================================================================
        function initHorizontalSplitbar() {
            const splitbar = document.getElementById('splitbarH');
            const masterContainer = document.getElementById('dwMasterContainer');
            const rightPane = document.querySelector('.pb-right-pane');
            if (!splitbar || !masterContainer || !rightPane) return;

            // Load saved height from localStorage
            const savedH = localStorage.getItem('winline_sales_inv_split_h');
            if (savedH) {
                const hVal = parseInt(savedH, 10);
                if (!isNaN(hVal) && hVal >= 100) {
                    masterContainer.style.height = hVal + 'px';
                    masterContainer.style.flex = 'none';
                }
            }

            let isDragging = false;
            let startY = 0;
            let startH = 0;

            splitbar.addEventListener('mousedown', function(e) {
                isDragging = true;
                startY = e.clientY;
                startH = masterContainer.getBoundingClientRect().height;
                splitbar.classList.add('dragging');
                document.body.style.cursor = 'row-resize';
                document.body.style.userSelect = 'none';

                function onMouseMove(e) {
                    if (!isDragging) return;
                    const deltaY = e.clientY - startY;
                    const paneH = rightPane.getBoundingClientRect().height;
                    const minH = 110;
                    const maxH = Math.max(minH + 50, paneH - 140);
                    let newH = startH + deltaY;
                    if (newH < minH) newH = minH;
                    if (newH > maxH) newH = maxH;

                    masterContainer.style.height = newH + 'px';
                    masterContainer.style.flex = 'none';
                }

                function onMouseUp() {
                    if (!isDragging) return;
                    isDragging = false;
                    splitbar.classList.remove('dragging');
                    document.body.style.cursor = '';
                    document.body.style.userSelect = '';
                    document.removeEventListener('mousemove', onMouseMove);
                    document.removeEventListener('mouseup', onMouseUp);

                    const finalH = parseInt(masterContainer.style.height, 10);
                    if (!isNaN(finalH)) {
                        localStorage.setItem('winline_sales_inv_split_h', finalH);
                    }
                }

                document.addEventListener('mousemove', onMouseMove);
                document.addEventListener('mouseup', onMouseUp);
            });

            // Double-click splitbar untuk reset ke 50%
            splitbar.addEventListener('dblclick', function() {
                masterContainer.style.height = '50%';
                masterContainer.style.flex = '';
                localStorage.removeItem('winline_sales_inv_split_h');
            });
        }

        // 1. Load All Data (Customer & Invoices)
        async function loadAllData() {
            const date = document.getElementById('datePicker').value;
            setLoadingState(true);

            try {
                // Fetch Customers
                const resCust = await fetch(`winline_sales_invoice.php?action=get_customers&date=${encodeURIComponent(date)}&cmp_id=<?= urlencode($sessionCmpId) ?>`);
                const dataCust = await resCust.json();
                allCustomers = dataCust.success ? dataCust.data : [];
                renderCustomerList();

                // Fetch Invoices
                const resInv = await fetch(`winline_sales_invoice.php?action=get_invoices&date=${encodeURIComponent(date)}&cmp_id=<?= urlencode($sessionCmpId) ?>`);
                const dataInv = await resInv.json();
                allInvoices = dataInv.success ? dataInv.data : [];

                // Reset filter
                currentCustCd = '';
                currentCategory = '-ALL-';
                selectedInvoices.clear();
                updateSelectedCount();

                // Auto select first customer if available
                if (allCustomers.length > 0) {
                    selectCustomer(allCustomers[0].cust_cd);
                } else {
                    renderCategoryList([]);
                    renderInvoicesTable();
                }
            } catch (err) {
                console.error("Error loading Winline data:", err);
            } finally {
                setLoadingState(false);
            }
        }

        // 2. Render Customer List (dw_a)
        function renderCustomerList() {
            const tbody = document.getElementById('dwCustomerBody');
            const searchKw = document.getElementById('sleCust').value.toLowerCase().trim();
            const badgeCount = document.getElementById('custCountBadge');

            const filtered = allCustomers.filter(c => {
                if (!searchKw) return true;
                return (c.customer && c.customer.toLowerCase().includes(searchKw)) ||
                       (c.cust_cd && c.cust_cd.toLowerCase().includes(searchKw));
            });

            badgeCount.innerText = filtered.length;

            if (filtered.length === 0) {
                tbody.innerHTML = `<tr><td colspan="2" class="empty-placeholder">Tidak ada customer ditemukan</td></tr>`;
                return;
            }

            let html = '';
            filtered.forEach(c => {
                const isAllDone = (c.cek === 0);
                const isActive = (c.cust_cd === currentCustCd);
                const trClass = [
                    isActive ? 'active' : '',
                    isAllDone ? 'all-done' : ''
                ].filter(Boolean).join(' ');

                html += `<tr class="${trClass}" onclick="selectCustomer('${escapeHtml(c.cust_cd)}')">
                    <td title="${escapeHtml(c.customer)} (${escapeHtml(c.cust_cd)})">
                        <strong>${escapeHtml(c.customer || '-')}</strong>
                        <div style="font-size:10px; color:var(--text-muted);">${escapeHtml(c.cust_cd)}</div>
                    </td>
                    <td style="text-align:center;">
                        <span class="badge ${isAllDone ? 'badge-wh-y' : ''}" style="${isAllDone ? 'font-size:11px;' : 'background:#ff4d4f; color:#fff; border-radius:10px; padding:1px 6px; font-size:10px;'}">
                            ${c.cek}
                        </span>
                    </td>
                </tr>`;
            });
            tbody.innerHTML = html;
        }

        function filterCustomerList() {
            renderCustomerList();
        }

        // 3. Select Customer & Load Categories (dw_b)
        async function selectCustomer(custCd) {
            currentCustCd = custCd;
            currentCategory = '-ALL-';
            renderCustomerList();

            const date = document.getElementById('datePicker').value;
            const tbodyCat = document.getElementById('dwCategoryBody');
            tbodyCat.innerHTML = `<tr><td colspan="2" class="empty-placeholder">Memuat kategori...</td></tr>`;

            try {
                const res = await fetch(`winline_sales_invoice.php?action=get_categories&date=${encodeURIComponent(date)}&cust_cd=${encodeURIComponent(custCd)}&cmp_id=<?= urlencode($sessionCmpId) ?>`);
                const data = await res.json();
                allCategories = data.success ? data.data : [];
                renderCategoryList(allCategories);
            } catch (err) {
                console.error("Error loading categories:", err);
            }

            renderInvoicesTable();
        }

        // 4. Render Category List (dw_b)
        function renderCategoryList(cats) {
            const tbody = document.getElementById('dwCategoryBody');
            const badgeCount = document.getElementById('catCountBadge');
            badgeCount.innerText = cats.length;

            if (cats.length === 0) {
                tbody.innerHTML = `<tr><td colspan="2" class="empty-placeholder">Tidak ada kategori</td></tr>`;
                return;
            }

            let html = '';
            cats.forEach(c => {
                const isActive = (c.category === currentCategory);
                const isAllDone = (c.cek === 0);
                const trClass = [
                    isActive ? 'active' : '',
                    (isAllDone && c.category !== '-ALL-') ? 'all-done' : ''
                ].filter(Boolean).join(' ');

                html += `<tr class="${trClass}" onclick="selectCategory('${escapeHtml(c.category)}')">
                    <td title="${escapeHtml(c.category)}">
                        <strong>${escapeHtml(c.category)}</strong>
                    </td>
                    <td style="text-align:center;">
                        <span style="font-size:10px; font-weight:700; color:var(--text-muted);">${c.cek === 999 ? 'ALL' : c.cek}</span>
                    </td>
                </tr>`;
            });
            tbody.innerHTML = html;
        }

        function selectCategory(cat) {
            currentCategory = cat;
            renderCategoryList(allCategories);
            renderInvoicesTable();
        }

        // 5. Render Invoices Master Table (dw_maintenance)
        function renderInvoicesTable() {
            const tbody = document.getElementById('dwMaintenanceBody');
            const searchKw = document.getElementById('sleSearchMaster').value.toLowerCase().trim();
            const filterInfo = document.getElementById('invoiceFilterInfo');
            const totalBadge = document.getElementById('masterTotalBadge');

            let filtered = allInvoices.filter(inv => {
                if (currentCustCd && inv.cust_cd !== currentCustCd) return false;
                if (currentCategory && currentCategory !== '-ALL-' && inv.category !== currentCategory) return false;
                if (searchKw) {
                    const match = (inv.c055 && inv.c055.toLowerCase().includes(searchKw)) ||
                                  (inv.c045 && inv.c045.toLowerCase().includes(searchKw)) ||
                                  (inv.c010 && inv.c010.toLowerCase().includes(searchKw)) ||
                                  (inv.no_aju && inv.no_aju.toLowerCase().includes(searchKw)) ||
                                  (inv.category && inv.category.toLowerCase().includes(searchKw));
                    if (!match) return false;
                }
                return true;
            });

            totalBadge.innerText = `${filtered.length} Baris`;
            const custObj = allCustomers.find(c => c.cust_cd === currentCustCd);
            filterInfo.innerText = custObj ? `(${custObj.customer} | ${currentCategory})` : `(${currentCategory})`;

            if (filtered.length === 0) {
                tbody.innerHTML = `<tr><td colspan="10" class="empty-placeholder">Tidak ada invoice untuk filter yang dipilih</td></tr>`;
                clearDetailsView();
                return;
            }

            let html = '';
            filtered.forEach((inv, idx) => {
                const hasAju = Boolean(inv.has_aju);
                const isChecked = selectedInvoices.has(inv.c055);
                const isSelectedRow = (activeInvoiceRow === inv.c055);

                const trClass = [
                    hasAju ? 'has-aju' : '',
                    isSelectedRow ? 'active' : ''
                ].filter(Boolean).join(' ');

                const ajuHtml = hasAju 
                    ? `<a href="javascript:void(0)" onclick="event.stopPropagation(); openEditorForm('${escapeHtml(inv.no_aju)}')" class="badge-aju" title="Buka Dokumen di Form Editor">
                         <i class="fa-solid fa-arrow-up-right-from-square"></i> ${escapeHtml(inv.no_aju)}
                       </a>`
                    : `<span style="color:var(--text-muted);">-</span>`;

                const whBadge = (inv.dn_pass === 'Y') 
                    ? `<span class="badge-wh badge-wh-y">Y</span>` 
                    : `<span class="badge-wh badge-wh-n">N</span>`;

                html += `<tr class="${trClass}" onclick="onRowClickInvoice('${escapeHtml(inv.c055)}', '${escapeHtml(inv.c045)}', '${escapeHtml(inv.c000)}')">
                    <td style="text-align:center;" onclick="event.stopPropagation()">
                        <input type="checkbox" ${isChecked ? 'checked' : ''} onchange="toggleSelectInvoice('${escapeHtml(inv.c055)}', this.checked)">
                    </td>
                    <td><strong>${escapeHtml(inv.category)}</strong></td>
                    <td style="font-weight:700; color:var(--primary); font-family:monospace;">${escapeHtml(inv.c055)}</td>
                    <td style="font-family:monospace;">${escapeHtml(inv.c045)}</td>
                    <td style="text-align:center;">${whBadge}</td>
                    <td title="${escapeHtml(inv.c010)}">${escapeHtml(inv.c010)}</td>
                    <td>${escapeHtml(inv.oc_dt)}</td>
                    <td>${escapeHtml(inv.dn_dt)}</td>
                    <td>${escapeHtml(inv.inv_dt)}</td>
                    <td class="col-aju">${ajuHtml}</td>
                </tr>`;
            });
            tbody.innerHTML = html;

            // Auto-load details of first row if none active
            if (filtered.length > 0 && !activeInvoiceRow) {
                onRowClickInvoice(filtered[0].c055, filtered[0].c045, filtered[0].c000);
            }
        }

        // 6. Selection & Toggle All [A] (PB clicked event b_1)
        function toggleSelectInvoice(invNo, isChecked) {
            if (isChecked) {
                selectedInvoices.add(invNo);
            } else {
                selectedInvoices.delete(invNo);
            }
            updateSelectedCount();
        }

        function toggleSelectAllUnassigned() {
            const btn = document.getElementById('btnToggleAll');
            const searchKw = document.getElementById('sleSearchMaster').value.toLowerCase().trim();

            let visibleInvs = allInvoices.filter(inv => {
                if (currentCustCd && inv.cust_cd !== currentCustCd) return false;
                if (currentCategory && currentCategory !== '-ALL-' && inv.category !== currentCategory) return false;
                if (searchKw) {
                    const match = (inv.c055 && inv.c055.toLowerCase().includes(searchKw)) ||
                                  (inv.c045 && inv.c045.toLowerCase().includes(searchKw)) ||
                                  (inv.c010 && inv.c010.toLowerCase().includes(searchKw));
                    if (!match) return false;
                }
                return true;
            });

            if (!isSelectAllMode) {
                // Select all invoices where AJU is empty
                visibleInvs.forEach(inv => {
                    if (!inv.has_aju && inv.c055) {
                        selectedInvoices.add(inv.c055);
                    }
                });
                btn.innerText = '-';
                isSelectAllMode = true;
            } else {
                // Unselect all
                visibleInvs.forEach(inv => {
                    selectedInvoices.delete(inv.c055);
                });
                btn.innerText = 'A';
                isSelectAllMode = false;
            }

            updateSelectedCount();
            renderInvoicesTable();
        }

        function updateSelectedCount() {
            const count = selectedInvoices.size;
            document.getElementById('selectedCount').innerText = count;
            document.getElementById('btnCreateDoc').disabled = (count === 0);
        }

        // 7. Load Invoice Details (dw_det)
        async function onRowClickInvoice(invNo, dnNo, c000) {
            activeInvoiceRow = invNo;
            document.getElementById('detailActiveDoc').innerText = `Invoice: ${invNo} | DN: ${dnNo}`;

            // Highlight row visually
            const rows = document.querySelectorAll('#dwMaintenanceBody tr');
            rows.forEach(r => r.classList.remove('active'));
            event?.currentTarget?.classList.add('active');

            const tbodyDtl = document.getElementById('dwDetailBody');
            tbodyDtl.innerHTML = `<tr><td colspan="10" class="empty-placeholder"><i class="fa-solid fa-spinner fa-spin"></i> Memuat detail item...</td></tr>`;

            try {
                const res = await fetch(`winline_sales_invoice.php?action=get_details&inv_no=${encodeURIComponent(invNo)}&c000=${encodeURIComponent(c000)}&cmp_id=<?= urlencode($sessionCmpId) ?>`);
                const data = await res.json();
                
                if (!data.success || !data.data || data.data.length === 0) {
                    activeInvoiceDetails = [];
                    tbodyDtl.innerHTML = `<tr><td colspan="10" class="empty-placeholder">Tidak ada detail item untuk invoice ini</td></tr>`;
                    document.getElementById('detailItemCount').innerText = '0 Item';
                    document.getElementById('sumFooterQty').innerText = '0.00';
                    document.getElementById('sumFooterAmt').innerText = '$0.00';
                    document.getElementById('detailValidationBadge').style.display = 'none';
                    document.getElementById('detailValidationWarn').style.display = 'none';
                    return;
                }

                activeInvoiceDetails = data.data;
                renderDetailsTable();
            } catch (err) {
                console.error("Error loading details:", err);
                tbodyDtl.innerHTML = `<tr><td colspan="10" class="empty-placeholder" style="color:var(--danger);">Gagal memuat rincian barang</td></tr>`;
            }
        }

        // Render Detail Items Table with Master Status & Mappings
        function renderDetailsTable() {
            const tbodyDtl = document.getElementById('dwDetailBody');
            if (!activeInvoiceDetails || activeInvoiceDetails.length === 0) {
                clearDetailsView();
                return;
            }

            let totalQty = 0;
            let totalAmt = 0;
            let unregCount = 0;

            let html = '';
            activeInvoiceDetails.forEach((it, idx) => {
                totalQty += it.quantity;
                totalAmt += it.amount;

                // Cek apakah item ini dipetakan manual oleh pengguna
                const isExplicitlyMapped = Boolean(customItemMappings[it.item_nr] || customItemMappings[it.raw_code]);
                const effectiveCode = customItemMappings[it.item_nr] || customItemMappings[it.raw_code] || it.effective_code;

                // Tentukan status registrasi efektif
                let isRegistered = it.is_registered;
                let hsCode = it.hs;
                let descr = it.descr;

                if (isExplicitlyMapped) {
                    isRegistered = true; // Dipetakan ke master
                }

                if (!isRegistered) {
                    unregCount++;
                }

                const hsBadge = `<span class="badge" style="background:#e0f2fe; color:#0369a1; padding:2px 6px; border-radius:4px; font-size:10.5px;">${escapeHtml(hsCode || '-')}</span>`;

                // Render cell Item Code
                let codeCellHtml = '';
                if (!isRegistered) {
                    codeCellHtml = `<td class="cell-unregistered" title="Kode barang belum terdaftar di Master IT Inventory (bc_material)">
                        <div style="display:flex; align-items:center; gap:4px; flex-wrap:wrap;">
                            <span style="font-family:monospace; font-weight:700;"><i class="fa-solid fa-triangle-exclamation" style="color:#ef4444; margin-right:3px;"></i>${escapeHtml(effectiveCode)}</span>
                            <span style="background:#ef4444; color:#fff; font-size:8.5px; padding:1px 4px; border-radius:3px; font-weight:700;">BELUM ADA</span>
                            ${it.suggested_code ? `<button type="button" class="btn-cell-quick btn-cand-apply" onclick="applySingleCandidate('${escapeHtml(it.item_nr)}', '${escapeHtml(it.suggested_code)}', ${it.suggested_level})" title="Klik untuk langsung menggunakan master terdaftar L${it.suggested_level}: ${escapeHtml(it.suggested_code)}"><i class="fa-solid fa-wand-magic-sparkles"></i> Gunakan L${it.suggested_level}: ${escapeHtml(it.suggested_code)}</button>` : ''}
                            <button type="button" class="btn-cell-quick btn-item-pick" onclick="openSingleItemPicker('${escapeHtml(it.item_nr)}')" title="Cari di Master Barang"><i class="fa-solid fa-magnifying-glass"></i> Ganti</button>
                        </div>
                    </td>`;
                } else {
                    codeCellHtml = `<td>
                        <div style="display:flex; align-items:center; gap:4px; flex-wrap:wrap;">
                            <i class="fa-solid fa-circle-check" style="color:#10b981;" title="Terdaftar di Master Barang IT Inventory"></i>
                            <span style="font-weight:700; font-family:monospace; color:var(--primary);">${escapeHtml(effectiveCode)}</span>
                            ${isExplicitlyMapped ? `<span style="background:#e0f2fe; color:#0369a1; font-size:8.5px; padding:1px 4px; border-radius:3px; font-weight:600;" title="Dipetakan dari ${escapeHtml(it.item_nr)}">[Dipetakan]</span>` : ''}
                            <button type="button" class="btn-cell-quick btn-item-pick" onclick="openSingleItemPicker('${escapeHtml(it.item_nr)}')" title="Ganti Kode Master"><i class="fa-solid fa-pen"></i></button>
                        </div>
                    </td>`;
                }

                html += `<tr>
                    <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                    <td style="font-weight:700; font-family:monospace; color:var(--text-main);">${hsBadge}</td>
                    ${codeCellHtml}
                    <td title="${escapeHtml(descr)}">${escapeHtml(descr)}</td>
                    <td>${escapeHtml(it.warna)}</td>
                    <td style="text-align:right; font-weight:700;">${formatNum(it.quantity)}</td>
                    <td style="text-align:right;">${formatNum(it.unit_price)}</td>
                    <td style="text-align:right; font-weight:700; color:var(--success);">$${formatNum(it.amount)}</td>
                    <td style="text-align:center;">${escapeHtml(it.uom)}</td>
                    <td style="font-size:11px; color:var(--text-muted);">${escapeHtml(it.spek_lain)}</td>
                </tr>`;
            });

            tbodyDtl.innerHTML = html;
            document.getElementById('detailItemCount').innerText = `${activeInvoiceDetails.length} Item`;
            document.getElementById('sumFooterQty').innerText = formatNum(totalQty);
            document.getElementById('sumFooterAmt').innerText = `$${formatNum(totalAmt)}`;

            // Update Status Badges in Detail Titlebar
            const badgeOk = document.getElementById('detailValidationBadge');
            const badgeWarn = document.getElementById('detailValidationWarn');
            const warnText = document.getElementById('unregisteredCountText');

            if (unregCount === 0) {
                badgeOk.style.display = 'inline-flex';
                badgeWarn.style.display = 'none';
            } else {
                badgeOk.style.display = 'none';
                badgeWarn.style.display = 'inline-flex';
                warnText.innerText = unregCount;
            }
        }

        // Apply Candidate Master to Single Item (1-Click)
        function applySingleCandidate(itemNr, candCode, candLvl) {
            customItemMappings[itemNr] = candCode;
            renderDetailsTable();

            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'success',
                title: `Kode ${itemNr} dipetakan ke ${candCode} (L${candLvl})`,
                showConfirmButton: false,
                timer: 2000
            });
        }

        // Auto-Map All Unregistered Details to Best Candidate
        function autoMapAllDetails() {
            if (!activeInvoiceDetails || activeInvoiceDetails.length === 0) {
                Swal.fire({
                    icon: 'info',
                    title: 'Tidak Ada Detail Item',
                    text: 'Pilih salah satu invoice di tabel atas terlebih dahulu.',
                    confirmButtonColor: '#1890ff'
                });
                return;
            }

            let mappedCount = 0;
            activeInvoiceDetails.forEach(it => {
                const isExplicitlyMapped = Boolean(customItemMappings[it.item_nr] || customItemMappings[it.raw_code]);
                if (!it.is_registered && !isExplicitlyMapped && it.suggested_code) {
                    customItemMappings[it.item_nr] = it.suggested_code;
                    mappedCount++;
                }
            });

            renderDetailsTable();

            if (mappedCount > 0) {
                Swal.fire({
                    icon: 'success',
                    title: 'Auto-Map Berhasil!',
                    text: `Sebanyak ${mappedCount} kode barang berhasil dipetakan ke Master IT Inventory (bc_material).`,
                    timer: 2500,
                    showConfirmButton: false
                });
            } else {
                Swal.fire({
                    icon: 'info',
                    title: 'Informasi',
                    text: 'Semua item yang memiliki kandidat terdaftar sudah dipetakan atau sudah terdaftar.',
                    confirmButtonColor: '#1890ff'
                });
            }
        }

        // =========================================================================
        // SINGLE ITEM PICKER MODAL
        // =========================================================================
        function openSingleItemPicker(itemNr) {
            const item = activeInvoiceDetails.find(i => i.item_nr === itemNr);
            if (!item) return;

            currentSinglePickerItem = item;
            document.getElementById('sipRawCode').innerText = item.raw_code || item.item_nr;
            document.getElementById('sipRawDescr').innerText = item.descr || '-';

            // Render Candidate List
            const candDiv = document.getElementById('sipCandidatesList');
            if (item.candidates && item.candidates.length > 0) {
                let cHtml = '';
                item.candidates.forEach(c => {
                    const statusBadge = c.registered
                        ? `<span style="background:#e6ffed; color:#389e0d; border:1px solid #b7eb8f; padding:1px 6px; border-radius:3px; font-weight:700; font-size:9.5px;"><i class="fa-solid fa-check"></i> Terdaftar</span>`
                        : `<span style="background:#fff1f0; color:#cf1322; border:1px solid #ffa39e; padding:1px 6px; border-radius:3px; font-weight:700; font-size:9.5px;"><i class="fa-solid fa-xmark"></i> Tidak Ada</span>`;
                    
                    const btnPick = c.registered
                        ? `<button class="btn btn-sm btn-primary" onclick="selectMaterialForSingleItem('${escapeHtml(c.code)}', '${escapeHtml(c.uraian)}', '${escapeHtml(c.hs)}', '${escapeHtml(c.sat)}')"><i class="fa-solid fa-check"></i> Pilih</button>`
                        : `<button class="btn btn-sm" disabled style="opacity:0.5;">Tidak Terdaftar</button>`;

                    cHtml += `<div style="display:flex; justify-content:space-between; align-items:center; background:var(--bg-card); border:1px solid var(--border-color); border-radius:4px; padding:6px 10px;">
                        <div>
                            <span style="font-weight:700; font-family:monospace; font-size:11px;">[L${c.level}] ${escapeHtml(c.code)}</span>
                            <div style="font-size:10px; color:var(--text-muted);">${escapeHtml(c.uraian || 'Tanpa keterangan')} ${c.hs ? `| HS: ${c.hs}` : ''}</div>
                        </div>
                        <div style="display:flex; align-items:center; gap:8px;">
                            ${statusBadge}
                            ${btnPick}
                        </div>
                    </div>`;
                });
                candDiv.innerHTML = cHtml;
            } else {
                candDiv.innerHTML = `<div class="empty-placeholder">Tidak ada kandidat tingkat kode terdeteksi</div>`;
            }

            // Reset search input & results
            document.getElementById('sipSearchInput').value = '';
            document.getElementById('sipSearchResultsBody').innerHTML = `<tr><td colspan="5" class="empty-placeholder">Ketik kata kunci untuk mencari di Master Barang</td></tr>`;

            document.getElementById('singleItemPickerModal').style.display = 'flex';
        }

        function closeSingleItemPickerModal() {
            document.getElementById('singleItemPickerModal').style.display = 'none';
            currentSinglePickerItem = null;
        }

        function onSipSearchInput() {
            clearTimeout(sipDebounceTimer);
            const q = document.getElementById('sipSearchInput').value.trim();
            const tbody = document.getElementById('sipSearchResultsBody');

            if (q.length === 0) {
                tbody.innerHTML = `<tr><td colspan="5" class="empty-placeholder">Ketik kata kunci untuk mencari di Master Barang</td></tr>`;
                return;
            }

            tbody.innerHTML = `<tr><td colspan="5" class="empty-placeholder"><i class="fa-solid fa-spinner fa-spin"></i> Mencari di Master bc_material...</td></tr>`;

            sipDebounceTimer = setTimeout(async () => {
                try {
                    const res = await fetch(`winline_sales_invoice.php?action=search_material&q=${encodeURIComponent(q)}&cmp_id=<?= urlencode($sessionCmpId) ?>`);
                    const data = await res.json();

                    if (!data.success || !data.data || data.data.length === 0) {
                        tbody.innerHTML = `<tr><td colspan="5" class="empty-placeholder">Tidak ada barang cocok di Master bc_material</td></tr>`;
                        return;
                    }

                    let html = '';
                    data.data.forEach(m => {
                        html += `<tr>
                            <td style="font-weight:700; font-family:monospace; color:var(--primary);">${escapeHtml(m.kode)}</td>
                            <td title="${escapeHtml(m.uraian)}">${escapeHtml(m.uraian)}</td>
                            <td style="font-family:monospace;">${escapeHtml(m.hs || '-')}</td>
                            <td style="text-align:center;">${escapeHtml(m.sat || 'PR')}</td>
                            <td style="text-align:center;">
                                <button class="btn btn-sm btn-primary" onclick="selectMaterialForSingleItem('${escapeHtml(m.kode)}', '${escapeHtml(m.uraian)}', '${escapeHtml(m.hs)}', '${escapeHtml(m.sat)}')">
                                    <i class="fa-solid fa-check"></i> Pilih
                                </button>
                            </td>
                        </tr>`;
                    });
                    tbody.innerHTML = html;
                } catch (err) {
                    console.error("Search error:", err);
                    tbody.innerHTML = `<tr><td colspan="5" class="empty-placeholder" style="color:var(--danger);">Gagal mencari master barang</td></tr>`;
                }
            }, 300);
        }

        function selectMaterialForSingleItem(selectedCode, selectedDescr, selectedHs, selectedSat) {
            if (!currentSinglePickerItem) return;

            const applyToAll = document.getElementById('sipApplyToAllMatching').checked;
            const targetKey = currentSinglePickerItem.item_nr;

            customItemMappings[targetKey] = selectedCode;
            if (applyToAll && currentSinglePickerItem.raw_code) {
                customItemMappings[currentSinglePickerItem.raw_code] = selectedCode;
            }

            closeSingleItemPickerModal();
            renderDetailsTable();

            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'success',
                title: `Kode berhasil diubah ke ${selectedCode}`,
                showConfirmButton: false,
                timer: 2000
            });
        }

        // =========================================================================
        // BULK EDIT MODAL
        // =========================================================================
        function openBulkEditModal() {
            if (!activeInvoiceDetails || activeInvoiceDetails.length === 0) {
                Swal.fire({
                    icon: 'info',
                    title: 'Pilih Invoice',
                    text: 'Pilih salah satu invoice di tabel atas untuk melihat detail dan melakukan edit massal kode barang.',
                    confirmButtonColor: '#1890ff'
                });
                return;
            }

            // Kumpulkan distinct items
            const distinctMap = new Map();
            activeInvoiceDetails.forEach(it => {
                if (!distinctMap.has(it.item_nr)) {
                    distinctMap.set(it.item_nr, {
                        item_nr: it.item_nr,
                        raw_code: it.raw_code,
                        descr: it.descr,
                        is_registered: it.is_registered,
                        effective_code: customItemMappings[it.item_nr] || it.effective_code,
                        suggested_code: it.suggested_code,
                        suggested_level: it.suggested_level,
                        candidates: it.candidates || []
                    });
                }
            });

            const tbody = document.getElementById('bemTableBody');
            let html = '';
            let rowIdx = 1;

            distinctMap.forEach(it => {
                const isReg = it.is_registered || Boolean(customItemMappings[it.item_nr]);
                const statusBadge = isReg
                    ? `<span style="background:#e6ffed; color:#389e0d; border:1px solid #b7eb8f; padding:2px 6px; border-radius:3px; font-weight:700; font-size:9.5px;"><i class="fa-solid fa-check"></i> Terdaftar</span>`
                    : `<span style="background:#fff1f0; color:#cf1322; border:1px solid #ffa39e; padding:2px 6px; border-radius:3px; font-weight:700; font-size:9.5px;"><i class="fa-solid fa-triangle-exclamation"></i> Belum Ada</span>`;

                const quickCandBtn = it.suggested_code
                    ? `<button type="button" class="btn btn-sm btn-cand-apply" onclick="setBulkRowTarget('${escapeHtml(it.item_nr)}', '${escapeHtml(it.suggested_code)}')"><i class="fa-solid fa-wand-magic-sparkles"></i> L${it.suggested_level}: ${escapeHtml(it.suggested_code)}</button>`
                    : `<span style="color:var(--text-muted); font-size:10px;">-</span>`;

                html += `<tr data-item-nr="${escapeHtml(it.item_nr)}">
                    <td style="text-align:center; color:var(--text-muted);">${rowIdx++}</td>
                    <td style="font-weight:700; font-family:monospace; color:var(--primary);">${escapeHtml(it.item_nr)}</td>
                    <td title="${escapeHtml(it.descr)}">${escapeHtml(it.descr)}</td>
                    <td style="text-align:center;">${statusBadge}</td>
                    <td>
                        <input type="text" class="date-control bem-target-input" data-orig="${escapeHtml(it.item_nr)}" value="${escapeHtml(it.effective_code)}" style="width:100%; height:26px; font-family:monospace; font-weight:700;" placeholder="Kode Target Master...">
                    </td>
                    <td style="text-align:center;">${quickCandBtn}</td>
                </tr>`;
            });

            tbody.innerHTML = html;
            document.getElementById('bulkEditModal').style.display = 'flex';
        }

        function closeBulkEditModal() {
            document.getElementById('bulkEditModal').style.display = 'none';
        }

        function setBulkRowTarget(itemNr, targetCode) {
            const row = document.querySelector(`#bemTableBody tr[data-item-nr="${itemNr}"]`);
            if (row) {
                const inp = row.querySelector('.bem-target-input');
                if (inp) {
                    inp.value = targetCode;
                    inp.style.backgroundColor = '#ecfdf5';
                }
            }
        }

        function autoMapAllInBulkModal() {
            const rows = document.querySelectorAll('#bemTableBody tr');
            let count = 0;
            rows.forEach(r => {
                const itemNr = r.getAttribute('data-item-nr');
                const it = activeInvoiceDetails.find(i => i.item_nr === itemNr);
                if (it && it.suggested_code) {
                    const inp = r.querySelector('.bem-target-input');
                    if (inp) {
                        inp.value = it.suggested_code;
                        inp.style.backgroundColor = '#ecfdf5';
                        count++;
                    }
                }
            });

            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'success',
                title: `${count} target baris diisi dengan kandidat Master`,
                showConfirmButton: false,
                timer: 2000
            });
        }

        function filterBulkEditRows() {
            const kw = document.getElementById('bemSearchInput').value.toLowerCase().trim();
            const rows = document.querySelectorAll('#bemTableBody tr');
            rows.forEach(r => {
                const text = r.innerText.toLowerCase();
                r.style.display = text.includes(kw) ? '' : 'none';
            });
        }

        function applyBulkEditChanges() {
            const inputs = document.querySelectorAll('.bem-target-input');
            let updatedCount = 0;

            inputs.forEach(inp => {
                const orig = inp.getAttribute('data-orig');
                const target = inp.value.trim();
                if (orig && target) {
                    customItemMappings[orig] = target;
                    updatedCount++;
                }
            });

            closeBulkEditModal();
            renderDetailsTable();

            Swal.fire({
                icon: 'success',
                title: 'Pemetaan Diterapkan!',
                text: `${updatedCount} kode barang berhasil diperbarui untuk invoice ini.`,
                timer: 2500,
                showConfirmButton: false
            });
        }

        function clearDetailsView() {
            activeInvoiceDetails = [];
            document.getElementById('detailActiveDoc').innerText = '- Belum ada invoice dipilih -';
            document.getElementById('detailItemCount').innerText = '0 Item';
            document.getElementById('sumFooterQty').innerText = '0.00';
            document.getElementById('sumFooterAmt').innerText = '$0.00';
            document.getElementById('detailValidationBadge').style.display = 'none';
            document.getElementById('detailValidationWarn').style.display = 'none';
            document.getElementById('dwDetailBody').innerHTML = `<tr><td colspan="10" class="empty-placeholder">Klik salah satu invoice di tabel atas untuk melihat rincian barang</td></tr>`;
        }

        // 8. Execute Refresh Merge (PB :: Refresh :: Button)
        async function executeRefreshMerge() {
            const icon = document.getElementById('refreshMergeIcon');
            icon.classList.add('fa-spin');

            const date = document.getElementById('datePicker').value;
            const formData = new FormData();
            formData.append('date', date);

            try {
                await fetch('winline_sales_invoice.php?action=refresh_merge', {
                    method: 'POST',
                    body: formData
                });
                await loadAllData();
            } catch (err) {
                console.error("Refresh merge error:", err);
            } finally {
                icon.classList.remove('fa-spin');
            }
        }

        // 9. Date Navigation
        function onDateChange() {
            loadAllData();
        }

        function setDateToday() {
            const today = new Date().toISOString().slice(0, 10);
            document.getElementById('datePicker').value = today;
            loadAllData();
        }

        function stepDate(days) {
            const dp = document.getElementById('datePicker');
            const d = new Date(dp.value || Date.now());
            d.setDate(d.getDate() + days);
            dp.value = d.toISOString().slice(0, 10);
            loadAllData();
        }

        // 10. Modal Create Customs Doc & PRE-TRANSFER PROTECTION
        async function openCreateDocModal() {
            const count = selectedInvoices.size;
            if (count === 0) {
                Swal.fire({
                    icon: 'info',
                    title: 'Pilih Invoice',
                    text: 'Silakan pilih setidaknya satu invoice menggunakan checkbox [ ] atau tombol [A] terlebih dahulu.',
                    confirmButtonColor: '#1890ff'
                });
                return;
            }

            const selArray = Array.from(selectedInvoices);

            // =========================================================================
            // PRE-TRANSFER PROTECTION: Validasi Kode Barang ke Master bc_material
            // =========================================================================
            Swal.fire({
                title: 'Memvalidasi Master Barang...',
                html: 'Memeriksa pendaftaran kode barang ke Master IT Inventory (bc_material)...',
                allowOutsideClick: false,
                allowEscapeKey: false,
                showConfirmButton: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });

            try {
                const chkFormData = new FormData();
                chkFormData.append('doc_nos', JSON.stringify(selArray));
                chkFormData.append('item_mappings', JSON.stringify(customItemMappings));
                chkFormData.append('cmp_id', '<?= urlencode($sessionCmpId) ?>');

                const resChk = await fetch('winline_sales_invoice.php?action=check_master_materials', {
                    method: 'POST',
                    body: chkFormData
                });
                const dataChk = await resChk.json();

                if (!dataChk.valid) {
                    Swal.fire({
                        icon: 'error',
                        title: 'Transfer H2H Ditolak!',
                        html: `
                            <div style="text-align:left; font-size:12.5px; line-height:1.5;">
                                <b>Terdapat ${dataChk.unregistered_count} kode barang yang BELUM TERDAFTAR di Master IT Inventory (bc_material) untuk plant <?= htmlspecialchars($sessionCmpId) ?>:</b>
                                <div style="background:#fee2e2; border:1px solid #ef4444; border-radius:6px; padding:10px; margin-top:8px; max-height:140px; overflow-y:auto; font-family:monospace; color:#991b1b; font-size:11px;">
                                    ${dataChk.unregistered_items.map(u => `• <b>${escapeHtml(u.item_code)}</b> — ${escapeHtml(u.uraian || u.doc_no)}`).join('<br>')}
                                </div>
                                <div style="margin-top:12px; font-size:11.5px; color:var(--text-muted);">
                                    <i class="fa-solid fa-shield-halved" style="color:#ef4444;"></i> <b>Proteksi Transfer Aktif:</b> Semua barang wajib terdaftar di Master IT Inventory sebelum dapat ditransfer ke CEISA Staging.<br>
                                    Silakan petakan kode barang di tabel <b>Detail Items</b> atau gunakan tombol <b>Edit Massal Kode Barang</b>.
                                </div>
                            </div>
                        `,
                        confirmButtonText: '<i class="fa-solid fa-pen-to-square"></i> Mengerti, Saya Petakan Dulu',
                        confirmButtonColor: '#ef4444'
                    });
                    return;
                }

                Swal.close();
            } catch (err) {
                console.error("Master check error:", err);
            }

            document.getElementById('modalDocCount').innerText = count;
            const docListDiv = document.getElementById('modalDocList');
            docListDiv.innerHTML = selArray.map(doc => `<div>• <strong>${escapeHtml(doc)}</strong></div>`).join('');

            // Auto-detect BC 3.0 jika kategori ekspor
            const firstInv = allInvoices.find(i => i.c055 === selArray[0]);
            const isExport = firstInv && ((firstInv.customer && firstInv.customer.includes('EXPORT')) || (firstInv.category && firstInv.category.includes('EXP')));
            document.getElementById('modalTargetBc').value = isExport ? '30' : '27';

            document.getElementById('createDocModal').style.display = 'flex';
        }

        function closeCreateDocModal() {
            document.getElementById('createDocModal').style.display = 'none';
        }

        async function submitCreateDoc() {
            const btn = document.getElementById('btnSubmitCreate');
            btn.disabled = true;
            btn.innerHTML = `<i class="fa-solid fa-spinner fa-spin"></i> Memproses...`;

            const targetBc = document.getElementById('modalTargetBc').value;
            const docNos = Array.from(selectedInvoices);

            closeCreateDocModal();

            // Tampilkan SweetAlert Loading
            Swal.fire({
                title: 'Memproses Dokumen Pabean...',
                html: `Sedang mengompilasi <b>${docNos.length} invoice</b> ke staging CEISA 4.0 (grouping item master) dan memperbarui nomor AJU di database Winline ERP...`,
                allowOutsideClick: false,
                allowEscapeKey: false,
                showConfirmButton: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });

            const formData = new FormData();
            formData.append('target_bc', targetBc);
            formData.append('doc_nos', JSON.stringify(docNos));
            formData.append('item_mappings', JSON.stringify(customItemMappings));
            formData.append('cmp_id', '<?= urlencode($sessionCmpId) ?>');

            try {
                const res = await fetch('winline_sales_invoice.php?action=create_ceisa_doc', {
                    method: 'POST',
                    body: formData
                });
                const data = await res.json();

                if (data.success) {
                    await loadAllData();

                    let timerInterval;
                    Swal.fire({
                        icon: 'success',
                        title: 'Dokumen Pabean Berhasil Dibuat!',
                        html: `
                            <div class="swal-custom-details">
                                <div style="margin-bottom: 8px; display: flex; justify-content: space-between; align-items: center; gap: 8px;">
                                    <span style="color: var(--text-muted, #64748b); font-weight: 600;">Nomor AJU:</span>
                                    <span style="font-family: monospace; font-weight: 700; color: #0284c7; background: #e0f2fe; padding: 3px 8px; border-radius: 4px; font-size: 13px; word-break: break-all;">${escapeHtml(data.nomor_aju)}</span>
                                </div>
                                <div style="margin-bottom: 8px; display: flex; justify-content: space-between; align-items: center;">
                                    <span style="color: var(--text-muted, #64748b); font-weight: 600;">Jenis Dokumen:</span>
                                    <span style="font-weight: 700; color: var(--text-main, #0f172a); background: rgba(0,0,0,0.06); padding: 2px 8px; border-radius: 4px;">BC ${escapeHtml(data.kode_bc)}</span>
                                </div>
                                <div style="margin-bottom: 5px; color: var(--text-muted, #64748b); font-weight: 600;">Dokumen Terintegrasi (${docNos.length} Invoice):</div>
                                <div class="swal-custom-doclist">
                                    ${docNos.map(d => escapeHtml(d)).join(', ')}
                                </div>
                            </div>
                            <div class="swal-timer-countdown">
                                Membuka <strong>Form Editor</strong> dalam <b id="swal-timer-sec" style="color: #0284c7; font-size: 14px;">3</b> detik...
                            </div>
                        `,
                        timer: 3500,
                        timerProgressBar: true,
                        showCancelButton: true,
                        confirmButtonText: '<i class="fa-solid fa-arrow-up-right-from-square"></i> Buka Form Editor Sekarang',
                        cancelButtonText: 'Tetap di Halaman Ini',
                        confirmButtonColor: '#1890ff',
                        cancelButtonColor: '#64748b',
                        reverseButtons: true,
                        didOpen: () => {
                            const b = document.getElementById('swal-timer-sec');
                            timerInterval = setInterval(() => {
                                if (b && Swal.getTimerLeft) {
                                    const left = Math.ceil(Swal.getTimerLeft() / 1000);
                                    b.textContent = left > 0 ? left : 0;
                                }
                            }, 100);
                        },
                        willClose: () => {
                            clearInterval(timerInterval);
                        }
                    }).then((result) => {
                        // Buka Form Editor jika klik tombol confirm atau timer habis otomatis
                        if (result.isConfirmed || result.dismiss === Swal.DismissReason.timer) {
                            openEditorForm(data.nomor_aju);
                        }
                    });

                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Gagal Membuat Dokumen',
                        text: data.message || 'Terjadi kesalahan sistem saat membuat dokumen pabean.',
                        confirmButtonColor: '#1890ff'
                    });
                }
            } catch (err) {
                console.error("Error creating CEISA doc:", err);
                Swal.fire({
                    icon: 'error',
                    title: 'Kesalahan Jaringan',
                    text: 'Gagal terhubung ke server saat memproses dokumen pabean. Silakan coba beberapa saat lagi.',
                    confirmButtonColor: '#1890ff'
                });
            } finally {
                btn.disabled = false;
                btn.innerHTML = `<i class="fa-solid fa-check"></i> Proses Pembuatan Dokumen`;
            }
        }

        // Buka Form Editor Dokumen di Parent atau Standalone
        function openEditorForm(nomorAju) {
            if (!nomorAju) return;
            const cleanAju = String(nomorAju).trim();
            if (window.parent && typeof window.parent.switchMainTab === 'function') {
                window.parent.switchMainTab('editor', cleanAju);
            } else {
                window.location.href = `editor.php?nomor_aju=${encodeURIComponent(cleanAju)}&cmp_id=<?= urlencode($sessionCmpId) ?>`;
            }
        }

        // 11. Export Excel / CSV
        function exportInvoicesCsv() {
            if (allInvoices.length === 0) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Data Kosong',
                    text: 'Tidak ada data invoice untuk diekspor pada tanggal ini.',
                    confirmButtonColor: '#1890ff'
                });
                return;
            }

            const headers = ["Category", "IN Number", "DN Number", "Check WH", "PO / Partner", "Oc Dt", "Dn Dt", "Inv Dt", "No Aju"];
            const csvRows = [headers.join(",")];

            allInvoices.forEach(inv => {
                csvRows.push([
                    `"${(inv.category || '').replace(/"/g, '""')}"`,
                    `"${(inv.c055 || '').replace(/"/g, '""')}"`,
                    `"${(inv.c045 || '').replace(/"/g, '""')}"`,
                    `"${inv.dn_pass || 'N'}"`,
                    `"${(inv.c010 || '').replace(/"/g, '""')}"`,
                    `"${inv.oc_dt || ''}"`,
                    `"${inv.dn_dt || ''}"`,
                    `"${inv.inv_dt || ''}"`,
                    `"${(inv.no_aju || '').replace(/"/g, '""')}"`
                ].join(","));
            });

            const blob = new Blob([csvRows.join("\n")], { type: 'text/csv;charset=utf-8;' });
            const link = document.createElement("a");
            link.href = URL.createObjectURL(blob);
            link.setAttribute("download", `Winline_Sales_Invoices_${document.getElementById('datePicker').value}.csv`);
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }

        // Helpers
        function formatNum(val) {
            return Number(val || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
        function escapeHtml(str) {
            if (!str) return '';
            return String(str).replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m]);
        }
        function setLoadingState(isLoading) {
            // Optional progress indicator
        }
    </script>
    <script src="/assets/winline_i18n.js"></script>
</body>
</html>
