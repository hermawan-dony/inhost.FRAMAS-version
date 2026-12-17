<?php
/**
 * CEISA 4.0 - Winline ERP Integration: Warehouse DN Transfer (BC 2.7 Antar Plant / PLB)
 * Sumber: OMS Warehouse > Print DN Transfer (cwldata..t025, t026, framasdb..ms_location_trn, sp_whs_rpt_xtrns_doc)
 * 
 * Fitur:
 * - Filter Rentang Tanggal Dokumen (c029 BETWEEN FromDate AND ToDate)
 * - Pilihan Product Type: Raw Material (RM) [Default] vs Finish Good (FG)
 * - Pilihan Delivery From & Delivery To (ms_location_trn)
 * - Live Query SQL Server Winline ERP (cwldata..t025, cwldata..t026)
 * - Resizable Splitbar (Top: Master Dokumen, Bottom: Detail Items) dengan penyimpanan posisi di localStorage
 * - Validasi Kode Barang ke Master IT Inventory (bc_material) per Plant Aktif
 * - Highlight Cell MERAH jika belum terdaftar di Master IT Inventory
 * - Rekomendasi otomatis tingkatan kode (L3: Full, L2: Main+Size, L1: Main Code)
 * - Single Item Picker & Modal Edit Massal Kode Barang
 * - Proteksi pra-transfer (H2H Integration Blocked jika ada barang belum terdaftar)
 * - Smart Grouping Kode Barang + Satuan saat transfer ke CEISA Staging (BC 2.7)
 * - Otomasi Entitas Pengirim (Seri 1) dan Penerima (Seri 3) berdasarkan Delivery From/To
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

// Default tanggal: 7 hari terakhir s/d hari ini
$today = date('Y-m-d');
$defaultFrom = date('Y-m-d', strtotime('-14 days'));

$dateFrom = $_GET['tgl_from'] ?? ($_POST['tgl_from'] ?? $defaultFrom);
$dateTo   = $_GET['tgl_to']   ?? ($_POST['tgl_to']   ?? $today);

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = $defaultFrom;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo))   $dateTo   = $today;

// -------------------------------------------------------------------------
// AJAX HANDLERS
// -------------------------------------------------------------------------
$action = $_REQUEST['action'] ?? ($_GET['action'] ?? ($_POST['action'] ?? ''));

if (!empty($action)) {
    header('Content-Type: application/json; charset=utf-8');
    $conn = getWinlineDb();

    if ($action === 'get_locations') {
        // Rute transfer antar plant internal Framas: FRM-1, FRM-2, FRM-3, PDPLB
        $sqlLoc = "SELECT cmp_id, cmp_name, alamat, npwp, npwp16, nitku, kode_kantor, nomor_skep, tanggal_skep 
                   FROM bc_ceisa_company 
                   WHERE cmp_id IN ('FRM-1', 'FRM-2', 'FRM-3', 'PDPLB') 
                   ORDER BY FIELD(cmp_id, 'FRM-1', 'FRM-2', 'FRM-3', 'PDPLB')";
        $stmt = $koneksi->query($sqlLoc);
        $locs = [];
        if ($stmt) {
            while ($r = $stmt->fetch_assoc()) {
                $cid   = trim($r['cmp_id']);
                $cname = trim($r['cmp_name']);

                // Format label yang jelas dan mudah dipahami user
                $label = $cid . ' — ' . $cname;
                if ($cid === 'FRM-1') {
                    $label = 'FRM-1 — PT FRAMAS INDONESIA (Plant 1 / MM2100)';
                } elseif ($cid === 'FRM-2') {
                    $label = 'FRM-2 — PT FRAMAS INDONESIA (Plant 2 / Kenari DS5)';
                } elseif ($cid === 'FRM-3') {
                    $label = 'FRM-3 — PT FRAMAS INDONESIA (Plant 3 / DS6)';
                } elseif ($cid === 'PDPLB') {
                    $label = 'PDPLB — PT FRAMAS INDONESIA (PLB / PDPLB)';
                }

                $locs[] = [
                    'cd'          => $cid,
                    'cmp_id'      => $cid,
                    'name'        => $cname,
                    'alamat'      => trim($r['alamat']),
                    'npwp'        => trim($r['npwp']),
                    'nitku'       => trim($r['nitku'] ?: ($r['npwp16'] ?: $r['npwp'])),
                    'kode_kantor' => trim($r['kode_kantor']),
                    'nomor_skep'  => trim($r['nomor_skep']),
                    'tanggal_skep'=> trim($r['tanggal_skep']),
                    'label'       => $label
                ];
            }
        }
        echo json_encode(['success' => true, 'data' => $locs]);
        exit;
    }

    if ($action === 'get_documents') {
        if (!$conn) {
            echo json_encode(['success' => false, 'message' => 'Koneksi Winline SQL Server tidak tersedia', 'data' => []]);
            exit;
        }

        $dFrom = trim($_GET['tgl_from'] ?? $dateFrom);
        $dTo   = trim($_GET['tgl_to'] ?? $dateTo) . ' 23:59:59';

        // Query Master Documents: c004 = 'Warehouse Transfer'
        $sqlDocs = "SELECT
            RTRIM(b.c045) AS doc_no,
            b.c029 AS doc_date,
            b.c004 AS doc_type,
            b.c010 AS partner_name,
            b.c021 AS partner_cd,
            b.c000 AS c000,
            b.mesocomp,
            COUNT(a.c003) AS total_items,
            SUM(CASE WHEN a.c005 > 0 THEN a.c005 ELSE 0 END) AS total_qty
        FROM cwldata..t025 b WITH (NOLOCK)
        LEFT JOIN cwldata..t026 a WITH (NOLOCK)
            ON a.c044 = b.c021 AND a.c045 = b.c022 AND a.c055 <> 13 AND a.c003 <> 'TEXT' AND a.c005 > 0
        WHERE b.c004 = 'Warehouse Transfer'
          AND b.c045 IS NOT NULL
          AND RTRIM(b.c045) <> ''
          AND b.c029 BETWEEN ? AND ?
        GROUP BY b.c045, b.c029, b.c004, b.c010, b.c021, b.c000, b.mesocomp
        ORDER BY b.c029 DESC, b.c045 DESC";

        $stmt = sqlsrv_query($conn, $sqlDocs, [$dFrom, $dTo]);
        $rows = [];
        $docNos = [];

        if ($stmt) {
            while ($r = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
                $docDt = ($r['doc_date'] instanceof DateTime) ? $r['doc_date']->format('Y-m-d') : ($r['doc_date'] ? substr($r['doc_date'], 0, 10) : '-');
                $dNo   = trim($r['doc_no'] ?? '');
                if (!empty($dNo)) $docNos[] = $dNo;

                $rows[] = [
                    'doc_no'      => $dNo,
                    'doc_date'    => $docDt,
                    'doc_type'    => trim($r['doc_type'] ?? 'Warehouse Transfer'),
                    'partner_name'=> trim($r['partner_name'] ?? '-'),
                    'partner_cd'  => trim($r['partner_cd'] ?? ''),
                    'c000'        => trim($r['c000'] ?? ''),
                    'mesocomp'    => trim($r['mesocomp'] ?? ''),
                    'total_items' => (int)($r['total_items'] ?? 0),
                    'total_qty'   => (float)($r['total_qty'] ?? 0),
                    'no_aju'      => '',
                    'has_aju'     => false
                ];
            }
        }

        // Cek status AJU dari MySQL bc_ceisa_dokumen
        if (!empty($docNos)) {
            $inEsc = "'" . implode("','", array_map([$koneksi, 'real_escape_string'], $docNos)) . "'";
            $qAju = $koneksi->query("SELECT nomor_dokumen, nomor_aju FROM bc_ceisa_dokumen WHERE nomor_dokumen IN ($inEsc) GROUP BY nomor_dokumen");
            $ajuMap = [];
            if ($qAju) {
                while ($ra = $qAju->fetch_assoc()) {
                    $ajuMap[trim($ra['nomor_dokumen'])] = trim($ra['nomor_aju']);
                }
            }

            // Juga cek Winline CUSTOM_D1TRN / D0TRN
            $placeholders = implode(',', array_fill(0, count($docNos), '?'));
            $sqlWlAju = "SELECT a.dn_ref, b.no_aju
                         FROM CUSTOM_D1TRN a WITH (NOLOCK)
                         JOIN CUSTOM_D0TRN b WITH (NOLOCK) ON a.FORM_NO = b.FORM_NO
                         WHERE a.dn_ref IN ($placeholders)";
            $stmtWl = @sqlsrv_query($conn, $sqlWlAju, $docNos);
            if ($stmtWl) {
                while ($rw = sqlsrv_fetch_array($stmtWl, SQLSRV_FETCH_ASSOC)) {
                    $dnR = trim($rw['dn_ref'] ?? '');
                    $noA = trim($rw['no_aju'] ?? '');
                    if (!empty($dnR) && !empty($noA) && empty($ajuMap[$dnR])) {
                        $ajuMap[$dnR] = $noA;
                    }
                }
            }

            foreach ($rows as &$rw) {
                if (isset($ajuMap[$rw['doc_no']])) {
                    $rw['no_aju']  = $ajuMap[$rw['doc_no']];
                    $rw['has_aju'] = true;
                }
            }
            unset($rw);
        }

        echo json_encode(['success' => true, 'data' => $rows]);
        exit;
    }

    if ($action === 'get_details') {
        if (!$conn) {
            echo json_encode(['success' => false, 'message' => 'Koneksi Winline tidak tersedia', 'data' => []]);
            exit;
        }

        $docNo    = trim($_GET['doc_no'] ?? '');
        $prodType = strtoupper(trim($_GET['prod_type'] ?? 'RM'));
        if (!in_array($prodType, ['RM', 'FG'])) $prodType = 'RM';

        if (empty($docNo)) {
            echo json_encode(['success' => false, 'message' => 'Parameter nomor dokumen tidak valid', 'data' => []]);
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

        // Query Detail Items berdasarkan Product Type (RM vs FG)
        if ($prodType === 'FG') {
            $sqlDtl = "SELECT 
                CASE WHEN CHARINDEX('-', a.c003) > 1 THEN SUBSTRING(a.c003, 1, CHARINDEX('-', a.c003) - 1) ELSE a.c003 END AS item_nr, 
                MAX(a.c003) AS raw_code,
                (SELECT MAX(c.co_desc) FROM framasdb..v_cost_objective c WITH (NOLOCK)
                 WHERE c.co_code = ISNULL(a.c049, CASE WHEN CHARINDEX('-', a.c003) > 1 THEN SUBSTRING(a.c003, 1, CHARINDEX('-', a.c003) - 1) ELSE a.c003 END)) AS descr, 
                SUM(a.c005) AS quantity, 
                a.c007 AS unit_price, 
                SUM(a.c031) AS amount, 
                UPPER(CASE LEN(a.c084)
                    WHEN 1 THEN (SELECT MAX(c.uom_desc) FROM framasdb..v_uom_mas c WITH (NOLOCK) WHERE c.uom_cd = a.c084)
                    ELSE a.c084
                END) AS uom,
                a.c076 AS bc_no
            FROM cwldata..t026 a WITH (NOLOCK)
            JOIN cwldata..t025 b WITH (NOLOCK) 
                ON a.c044 = b.c021 AND a.c045 = b.c022 
            WHERE (b.c045 = ? OR b.c055 = ? OR b.c044 = ?) 
              AND a.c004 IS NOT NULL
              AND a.c055 <> 13 
              AND (a.c005 > 0 AND a.c003 <> 'TEXT')
            GROUP BY CASE WHEN CHARINDEX('-', a.c003) > 1 THEN SUBSTRING(a.c003, 1, CHARINDEX('-', a.c003) - 1) ELSE a.c003 END,
                     a.c049, a.c007, a.c084, a.c076
            ORDER BY item_nr ASC";
        } else {
            // Raw Material (RM)
            $sqlDtl = "SELECT 
                a.c003 AS item_nr, 
                a.c003 AS raw_code,
                a.c004 AS descr, 
                SUM(a.c005) AS quantity, 
                a.c007 AS unit_price, 
                SUM(a.c031) AS amount, 
                UPPER(CASE LEN(a.c084)
                    WHEN 1 THEN (SELECT MAX(c.uom_desc) FROM framasdb..v_uom_mas c WITH (NOLOCK) WHERE c.uom_cd = a.c084)
                    ELSE a.c084
                END) AS uom,
                (SELECT MAX(cat_mas.no_hs) FROM framasdb..prd_category_mas cat_mas WITH (NOLOCK)
                 INNER JOIN cwldata..t023 AS c WITH (NOLOCK)
                    ON cat_mas.cat_cd = c.c005
                   AND c.c010 = a.c003
                   AND c.mesoyear = a.mesoyear) AS hs_no,
                a.c076 AS bc_no
            FROM cwldata..t026 a WITH (NOLOCK)
            JOIN cwldata..t025 b WITH (NOLOCK) 
                ON a.c044 = b.c021 AND a.c045 = b.c022 
            WHERE (b.c045 = ? OR b.c055 = ? OR b.c044 = ?) 
              AND a.c004 IS NOT NULL
              AND a.c055 <> 13 
              AND (a.c005 > 0 AND a.c003 <> 'TEXT')
            GROUP BY a.c003, a.c004, a.c007, a.c084, a.mesoyear, a.c076
            ORDER BY a.c003 ASC";
        }

        $res = sqlsrv_query($conn, $sqlDtl, [$docNo, $docNo, $docNo]);
        $items = [];
        $totQty = 0;
        $totAmt = 0;
        $unregCount = 0;

        if ($res) {
            while ($r = sqlsrv_fetch_array($res, SQLSRV_FETCH_ASSOC)) {
                $qty = (float)($r['quantity'] ?? 0);
                $prc = (float)($r['unit_price'] ?? 0);
                $amt = (float)($r['amount'] ?? 0);
                if ($amt == 0 && $qty > 0 && $prc > 0) $amt = round($qty * $prc, 2);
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

                // Pengecekan pendaftaran langsung ke master
                $upperNr = strtoupper($itemNr);
                $isDirectReg = isset($masterMaterials[$upperNr]);

                $effectiveCode = $itemNr;
                $isRegistered = $isDirectReg;
                $matchedLevel = 0;

                if ($isDirectReg) {
                    $matchedLevel = count(explode('-', $itemNr));
                    $masterInfo = $masterMaterials[$upperNr];
                    $hsCode = !empty($masterInfo['hs']) ? $masterInfo['hs'] : (!empty($r['hs_no']) ? trim($r['hs_no']) : lookupItemHsCode($conn, $koneksi, $itemNr));
                    $descr  = !empty($masterInfo['uraian']) ? $masterInfo['uraian'] : trim($r['descr'] ?? '');
                } else {
                    $unregCount++;
                    $hsCode = !empty($r['hs_no']) ? trim($r['hs_no']) : lookupItemHsCode($conn, $koneksi, $itemNr);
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
                    'quantity'         => $qty,
                    'unit_price'       => $prc,
                    'amount'           => $amt,
                    'uom'              => trim($r['uom'] ?: 'PRS'),
                    'bc_no'            => trim($r['bc_no'] ?? '')
                ];
            }
        }

        echo json_encode([
            'success'            => true,
            'data'               => $items,
            'total_qty'          => $totQty,
            'total_amt'          => $totAmt,
            'unregistered_count' => $unregCount,
            'all_registered'     => ($unregCount === 0),
            'prod_type'          => $prodType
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
        $prodType = strtoupper(trim($_POST['prod_type'] ?? 'RM'));
        $itemMappings = $_POST['item_mappings'] ?? [];
        if (is_string($itemMappings)) {
            $itemMappings = json_decode($itemMappings, true) ?: [];
        }

        if (empty($rawDocs)) {
            echo json_encode(['success' => false, 'message' => 'Tidak ada dokumen yang dipilih']);
            exit;
        }

        // Ambil item dari Winline
        $winlineRes = getWinlineDocumentItems($conn, 'dn_transfer', $rawDocs, $koneksi, ['prod_type' => $prodType]);
        $items = $winlineRes['items'] ?? [];

        // Load master bc_material
        $masterMaterials = [];
        $qMat = $koneksi->query("SELECT KODE_BARANG FROM bc_material WHERE cmp_id = '$escCmp' OR cmp_id = ''");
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
        $targetBc     = '27'; // Mutlak BC 2.7 Antar Plant
        $prodType     = strtoupper(trim($_POST['prod_type'] ?? 'RM'));
        $fromLocCd    = trim($_POST['from_loc'] ?? $sessionCmpId);
        if (empty($fromLocCd)) $fromLocCd = $sessionCmpId;
        $toLocCd      = trim($_POST['to_loc'] ?? 'FRM-2');

        $itemMappings = $_POST['item_mappings'] ?? [];
        if (is_string($itemMappings)) {
            $itemMappings = json_decode($itemMappings, true) ?: [];
        }

        if (empty($rawDocs)) {
            echo json_encode(['success' => false, 'message' => 'Tidak ada dokumen DN yang dipilih!']);
            exit;
        }

        // Ambil data profil perusahaan From dan To dari bc_ceisa_company
        $fromCmp = null;
        $toCmp   = null;

        $escFrom = $koneksi->real_escape_string($fromLocCd);
        $escTo   = $koneksi->real_escape_string($toLocCd);

        $qF = $koneksi->query("SELECT * FROM bc_ceisa_company WHERE cmp_id = '$escFrom' LIMIT 1");
        if ($qF && $rF = $qF->fetch_assoc()) {
            $fromCmp = $rF;
        }
        $qT = $koneksi->query("SELECT * FROM bc_ceisa_company WHERE cmp_id = '$escTo' LIMIT 1");
        if ($qT && $rT = $qT->fetch_assoc()) {
            $toCmp = $rT;
        }

        $fromName    = $fromCmp['cmp_name'] ?? 'PT FRAMAS INDONESIA';
        $fromAddr    = $fromCmp['alamat'] ?? '';
        $fromNpwp    = $fromCmp['nitku'] ?: ($fromCmp['npwp16'] ?: ($fromCmp['npwp'] ?? '010816064431000'));
        $fromSkep    = $fromCmp['nomor_skep'] ?? '';
        $fromTglSkep = $fromCmp['tanggal_skep'] ?? '';
        $fromKantor  = $fromCmp['kode_kantor'] ?? '050900';

        $toName      = $toCmp['cmp_name'] ?? 'PT FRAMAS INDONESIA';
        $toAddr      = $toCmp['alamat'] ?? '';
        $toNpwp      = $toCmp['nitku'] ?: ($toCmp['npwp16'] ?: ($toCmp['npwp'] ?? '010816064431000'));
        $toSkep      = $toCmp['nomor_skep'] ?? '';
        $toTglSkep   = $toCmp['tanggal_skep'] ?? '';
        $toKantor    = $toCmp['kode_kantor'] ?? '050900';

        $extraOptions = [
            'prod_type'            => $prodType,
            'from_loc_cd'          => $fromLocCd,
            'from_loc_name'        => $fromName,
            'from_loc_addr'        => $fromAddr,
            'from_loc_npwp'        => $fromNpwp,
            'from_loc_skep'        => $fromSkep,
            'from_loc_tgl_skep'    => $fromTglSkep,
            'from_loc_kode_kantor' => $fromKantor,
            'to_loc_cd'            => $toLocCd,
            'to_loc_name'          => $toName,
            'to_loc_addr'          => $toAddr,
            'to_loc_npwp'          => $toNpwp,
            'to_loc_skep'          => $toSkep,
            'to_loc_tgl_skep'      => $toTglSkep,
            'to_loc_kode_kantor'   => $toKantor
        ];

        // Eksekusi integrasi Winline H2H
        $res = executeWinlineH2hIntegration($koneksi, $sessionCmpId, '', $rawDocs, 'dn_transfer', $targetBc, null, true, $itemMappings, $extraOptions);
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
    <title>Winline ERP — Warehouse DN Transfer (BC 2.7 Antar Plant)</title>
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
            height: 40px;
            background: var(--bg-card);
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 14px;
            flex-shrink: 0;
            gap: 12px;
        }
        .app-title-area {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-shrink: 0;
        }
        .app-title {
            font-size: 13px;
            font-weight: 700;
            color: var(--text-main);
            display: flex;
            align-items: center;
            gap: 7px;
        }
        .app-company-badge {
            background: rgba(24, 144, 255, 0.1);
            color: var(--primary);
            padding: 2px 8px;
            border-radius: 10px;
            font-size: 10.5px;
            font-weight: 600;
        }

        /* PARAMETER TOOLBAR */
        .app-filter-toolbar {
            height: 44px;
            background: var(--bg-card);
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 14px;
            flex-shrink: 0;
            gap: 12px;
        }
        .toolbar-left {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: nowrap;
        }
        .toolbar-right {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-shrink: 0;
        }
        .toolbar-group {
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .toolbar-sep {
            width: 1px;
            height: 22px;
            background: var(--border-color);
        }
        .filter-title {
            font-size: 11px;
            font-weight: 600;
            color: var(--text-muted);
            display: flex;
            align-items: center;
            gap: 5px;
            white-space: nowrap;
        }
        .date-control {
            border: 1px solid var(--border-color);
            border-radius: 4px;
            padding: 3px 6px;
            background: var(--bg-page);
            color: var(--text-main);
            font-size: 11px;
            height: 26px;
            outline: none;
            transition: border-color 0.2s;
        }
        .date-control:focus {
            border-color: var(--primary);
        }
        .select-control {
            border: 1px solid var(--border-color);
            border-radius: 4px;
            padding: 3px 6px;
            background: var(--bg-page);
            color: var(--text-main);
            font-size: 11px;
            height: 26px;
            outline: none;
            min-width: 210px;
            max-width: 260px;
            transition: border-color 0.2s;
        }
        .select-control:focus {
            border-color: var(--primary);
        }

        /* QUICK DATE BUTTONS */
        .quick-date-group {
            display: flex;
            align-items: center;
            gap: 3px;
            margin-left: 2px;
        }
        .btn-quick {
            padding: 2px 7px;
            border-radius: 3px;
            font-size: 10px;
            font-weight: 600;
            border: 1px solid var(--border-color);
            background: var(--bg-page);
            color: var(--text-muted);
            cursor: pointer;
            transition: all 0.15s;
        }
        .btn-quick:hover {
            border-color: var(--primary);
            color: var(--primary);
            background: var(--bg-card);
        }

        /* PRODUCT TYPE TOGGLE */
        .prod-type-toggle {
            display: inline-flex;
            border: 1px solid var(--border-color);
            border-radius: 4px;
            background: var(--bg-page);
            padding: 2px;
            gap: 2px;
        }
        .prod-type-btn {
            padding: 3px 10px;
            font-size: 11px;
            font-weight: 600;
            border: none;
            border-radius: 3px;
            cursor: pointer;
            background: transparent;
            color: var(--text-muted);
            transition: all 0.2s;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            white-space: nowrap;
        }
        .prod-type-btn.active {
            background: var(--primary);
            color: #ffffff;
            box-shadow: 0 1px 3px rgba(0,0,0,0.12);
        }

        /* SEARCH INPUT WITH ICON */
        .search-box-wrap {
            position: relative;
            display: flex;
            align-items: center;
        }
        .search-box-wrap i {
            position: absolute;
            left: 8px;
            color: var(--text-muted);
            font-size: 11px;
            pointer-events: none;
        }
        .search-control {
            border: 1px solid var(--border-color);
            border-radius: 4px;
            padding: 3px 8px 3px 26px;
            background: var(--bg-page);
            color: var(--text-main);
            font-size: 11px;
            height: 26px;
            outline: none;
            width: 175px;
            transition: all 0.2s;
        }
        .search-control:focus {
            border-color: var(--primary);
            width: 215px;
        }

        /* ACTION BUTTONS */
        .btn {
            height: 26px;
            padding: 0 10px;
            border-radius: 4px;
            border: 1px solid var(--border-color);
            background: var(--bg-card);
            color: var(--text-main);
            cursor: pointer;
            font-size: 11px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            transition: all 0.2s;
            white-space: nowrap;
        }
        .btn:hover {
            border-color: var(--primary);
            color: var(--primary);
        }
        .btn-primary {
            background: var(--primary);
            border-color: var(--primary);
            color: #fff;
        }
        .btn-primary:hover {
            background: var(--primary-hover);
            color: #fff;
        }
        .btn-success {
            background: var(--success);
            border-color: var(--success);
            color: #fff;
        }
        .btn-success:hover {
            background: #73d13d;
            color: #fff;
        }
        .btn-warning {
            background: #fa8c16;
            border-color: #fa8c16;
            color: #fff;
        }
        .btn-warning:hover {
            background: #ffa940;
            color: #fff;
        }
        .btn-sm {
            height: 22px;
            padding: 0 6px;
            font-size: 10px;
        }

        /* WORKSPACE & SPLITBAR */
        .workspace-split {
            flex: 1;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            position: relative;
        }
        .pane-top {
            min-height: 120px;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            background: var(--bg-card);
        }
        .pane-bottom {
            flex: 1;
            min-height: 120px;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            background: var(--bg-card);
        }

        /* SPLITBAR RESIZE HANDLE */
        .split-divider {
            height: 6px;
            background: var(--border-color);
            cursor: row-resize;
            position: relative;
            user-select: none;
            transition: background 0.15s ease;
            z-index: 10;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .split-divider:hover, .split-divider.dragging {
            background: var(--primary);
        }
        .split-divider::after {
            content: '';
            width: 36px;
            height: 2px;
            background: #ffffff;
            border-radius: 1px;
            opacity: 0.8;
        }

        /* PANEL HEADERS */
        .panel-header {
            height: 32px;
            padding: 0 10px;
            background: var(--table-header-bg);
            border-bottom: 1px solid var(--border-color);
            border-top: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-shrink: 0;
            font-weight: 700;
        }
        .panel-title {
            display: flex;
            align-items: center;
            gap: 6px;
            color: var(--text-main);
        }
        .panel-actions {
            display: flex;
            align-items: center;
            gap: 6px;
        }

        /* TABLES */
        .table-container {
            flex: 1;
            overflow: auto;
        }
        table.data-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
        }
        table.data-table th {
            position: sticky;
            top: 0;
            background: var(--table-header-bg);
            padding: 5px 8px;
            text-align: left;
            font-weight: 700;
            color: var(--text-main);
            border-bottom: 1px solid var(--border-color);
            border-right: 1px solid var(--border-color);
            white-space: nowrap;
            z-index: 2;
        }
        table.data-table td {
            padding: 4px 8px;
            border-bottom: 1px solid var(--border-color);
            border-right: 1px solid var(--border-color);
            white-space: nowrap;
        }
        table.data-table tbody tr {
            cursor: pointer;
            transition: background 0.15s;
        }
        table.data-table tbody tr:hover {
            background-color: rgba(24, 144, 255, 0.05);
        }
        table.data-table tbody tr.selected {
            background-color: var(--row-selected) !important;
        }

        /* UNREGISTERED HIGHLIGHT */
        tr.row-unregistered td.cell-unregistered,
        td.cell-unregistered {
            background-color: #fee2e2 !important;
            color: #991b1b !important;
            font-weight: 700;
        }
        body.theme-dark tr.row-unregistered td.cell-unregistered,
        body.theme-dark td.cell-unregistered {
            background-color: #4c1d1d !important;
            color: #fca5a5 !important;
        }

        /* BADGES */
        .badge {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            padding: 1px 6px;
            border-radius: 10px;
            font-size: 9.5px;
            font-weight: 600;
        }
        .badge-success { background: #e6ffed; color: #389e0d; border: 1px solid #b7eb8f; }
        .badge-danger  { background: #fff1f0; color: #cf1322; border: 1px solid #ffa39e; }
        .badge-primary { background: #e6f7ff; color: #096dd9; border: 1px solid #91d5ff; }
        .badge-warning { background: #fffbe6; color: #d46b08; border: 1px solid #ffe58f; }
        body.theme-dark .badge-success { background: #135200; color: #95de64; border-color: #237804; }
        body.theme-dark .badge-danger  { background: #5c0011; color: #ff7875; border-color: #820014; }
        body.theme-dark .badge-primary { background: #111d2c; color: #69c0ff; border-color: #15395b; }
        body.theme-dark .badge-warning { background: #613400; color: #ffd666; border-color: #874d00; }

        /* QUICK CANDIDATE BUTTONS */
        .btn-cand {
            padding: 1px 5px;
            border-radius: 3px;
            font-size: 9.5px;
            font-weight: 600;
            border: 1px solid #91d5ff;
            background: #e6f7ff;
            color: #096dd9;
            cursor: pointer;
            margin-right: 3px;
            transition: all 0.15s;
        }
        .btn-cand:hover {
            background: #1890ff;
            color: #fff;
            border-color: #1890ff;
        }

        /* MODALS */
        .modal-overlay {
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0, 0, 0, 0.5);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 1000;
        }
        .modal-box {
            background: var(--bg-card);
            border-radius: 6px;
            width: 720px;
            max-width: 95vw;
            max-height: 85vh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            box-shadow: 0 10px 25px rgba(0,0,0,0.25);
            border: 1px solid var(--border-color);
        }
        .modal-header {
            padding: 10px 14px;
            background: var(--table-header-bg);
            border-bottom: 1px solid var(--border-color);
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 13px;
            font-weight: 700;
        }
        .modal-body {
            padding: 12px 14px;
            overflow-y: auto;
            flex: 1;
        }
        .modal-footer {
            padding: 8px 14px;
            background: var(--table-header-bg);
            border-top: 1px solid var(--border-color);
            display: flex;
            justify-content: flex-end;
            gap: 8px;
        }

        .empty-placeholder {
            text-align: center;
            padding: 30px;
            color: var(--text-muted);
            font-style: italic;
        }
    </style>
</head>
<body class="<?= ($theme === 'dark') ? 'theme-dark' : '' ?>">

    <!-- 1. TOPBAR APP & ACTION BUTTONS -->
    <div class="app-topbar">
        <div class="app-title-area">
            <span class="app-title">
                <i class="fa-solid fa-truck-ramp-box" style="color:var(--primary);"></i>
                <span data-i18n="dn_title">Winline ERP — Warehouse DN Transfer</span>
            </span>
            <span class="app-company-badge"><i class="fa-solid fa-building"></i> <?= htmlspecialchars($sessionCmpId) ?></span>
            <span class="badge badge-primary" style="font-size:10px;"><i class="fa-solid fa-file-contract"></i> BC 2.7 Antar Plant</span>
        </div>

        <div class="header-actions" style="display:flex; align-items:center; gap:8px;">
            <button type="button" class="btn btn-primary" onclick="loadDocuments()">
                <i class="fa-solid fa-rotate" id="refreshIcon"></i> <span data-i18n="btn_display">Muat Data</span>
            </button>
            <button type="button" class="btn btn-warning" onclick="autoMapAllCandidates()" title="Petakan semua kode barang yang memiliki kandidat di Master IT Inventory">
                <i class="fa-solid fa-wand-magic-sparkles"></i> Auto-Map Master
            </button>
            <button type="button" class="btn" onclick="openBulkEditModal()" title="Buka modal mapping massal kode barang">
                <i class="fa-solid fa-pen-to-square"></i> Edit Massal
            </button>
            <button type="button" class="btn btn-success" onclick="openCreateDocModal()" title="Transfer Dokumen Terpilih ke CEISA 4.0 Staging BC 2.7">
                <i class="fa-solid fa-file-export"></i> <span data-i18n="btn_create_ceisa">Buat Dokumen BC 2.7</span>
            </button>
        </div>
    </div>

    <!-- 2. PARAMETER TOOLBAR (RAPID & SPACIOUS) -->
    <div class="app-filter-toolbar">
        <div class="toolbar-left">
            <!-- RENTANG TANGGAL DOKUMEN -->
            <div class="toolbar-group">
                <span class="filter-title"><i class="fa-regular fa-calendar-days" style="color:var(--primary);"></i> Periode:</span>
                <input type="date" id="dateFrom" class="date-control" value="<?= htmlspecialchars($dateFrom) ?>" onchange="loadDocuments()">
                <span style="color:var(--text-muted); font-size:10px;">s/d</span>
                <input type="date" id="dateTo" class="date-control" value="<?= htmlspecialchars($dateTo) ?>" onchange="loadDocuments()">
                <div class="quick-date-group">
                    <button type="button" class="btn-quick" onclick="setQuickDate('today')">Hari Ini</button>
                    <button type="button" class="btn-quick" onclick="setQuickDate('7d')">7 Hari</button>
                    <button type="button" class="btn-quick" onclick="setQuickDate('30d')">30 Hari</button>
                    <button type="button" class="btn-quick" onclick="setQuickDate('month')">Bulan Ini</button>
                </div>
            </div>

            <div class="toolbar-sep"></div>

            <!-- PRODUCT TYPE (RM vs FG) -->
            <div class="toolbar-group">
                <span class="filter-title"><i class="fa-solid fa-layer-group" style="color:var(--cyan-accent);"></i> Product:</span>
                <div class="prod-type-toggle">
                    <button type="button" class="prod-type-btn active" id="btnTypeRm" onclick="setProductType('RM')">
                        <i class="fa-solid fa-cubes-stacked"></i> Raw Material (RM)
                    </button>
                    <button type="button" class="prod-type-btn" id="btnTypeFg" onclick="setProductType('FG')">
                        <i class="fa-solid fa-shoe-prints"></i> Finish Good (FG)
                    </button>
                </div>
            </div>

            <div class="toolbar-sep"></div>

            <!-- DELIVERY FROM & TO -->
            <div class="toolbar-group">
                <span class="filter-title"><i class="fa-solid fa-truck" style="color:#fa8c16;"></i> Rute:</span>
                <div style="display:inline-flex; align-items:center; gap:6px;">
                    <span style="font-size:11px; font-weight:600; color:var(--text-muted); display:inline-flex; align-items:center; gap:3px;">
                        <i class="fa-solid fa-lock" style="font-size:10px; color:#fa8c16;" title="Sumber Terkunci ke Plant Aktif"></i> Sumber:
                    </span>
                    <div style="position:relative; display:inline-flex; align-items:center;">
                        <select id="selectFromLoc" class="select-control" disabled style="background:var(--bg-card); color:var(--text-color); cursor:not-allowed; opacity:0.9; padding-right:26px; font-weight:600; border-color:var(--border-color);" title="Pabrik / Lokasi Pengirim (Terkunci Otomatis ke Plant Aktif)"></select>
                        <i class="fa-solid fa-lock" style="position:absolute; right:8px; font-size:10px; color:var(--text-muted); pointer-events:none;"></i>
                    </div>

                    <i class="fa-solid fa-arrow-right-long" style="color:var(--primary); font-size:13px; margin:0 3px;"></i>

                    <span style="font-size:11px; font-weight:600; color:var(--text-muted);">Tujuan:</span>
                    <select id="selectToLoc" class="select-control" title="Pabrik / Lokasi Penerima" style="font-weight:600; min-width:210px;"></select>
                </div>
            </div>
        </div>

        <div class="toolbar-right">
            <!-- PENCARIAN DOKUMEN -->
            <div class="search-box-wrap">
                <i class="fa-solid fa-magnifying-glass"></i>
                <input type="text" id="docSearchInput" class="search-control" placeholder="Cari Dokumen..." oninput="filterDocTable()">
            </div>
        </div>
    </div>

    <!-- 3. MAIN WORKSPACE WITH SPLITBAR -->
    <div class="workspace-split" id="workspaceSplit">
        
        <!-- PANE TOP: DAFTAR DOKUMEN DN TRANSFER -->
        <div class="pane-top" id="paneTop" style="height: 45%;">
            <div class="panel-header">
                <div class="panel-title">
                    <i class="fa-solid fa-table-list" style="color:var(--primary);"></i>
                    <span>Daftar Dokumen Warehouse Transfer</span>
                    <span class="badge badge-primary" id="docCountBadge">0 Dokumen</span>
                </div>
                <div class="panel-actions">
                    <button type="button" class="btn btn-sm" onclick="selectAllDocs(true)" title="Pilih Semua Dokumen yang Belum Dibuat AJU">
                        <i class="fa-solid fa-square-check"></i> Pilih Semua [A]
                    </button>
                    <button type="button" class="btn btn-sm" onclick="selectAllDocs(false)" title="Batal Pilih Semua">
                        <i class="fa-regular fa-square"></i> Bersihkan
                    </button>
                </div>
            </div>

            <div class="table-container">
                <table class="data-table" id="docTable">
                    <thead>
                        <tr>
                            <th style="width:32px; text-align:center;">
                                <input type="checkbox" id="chkAllDocs" onchange="toggleSelectAllDocs(this.checked)">
                            </th>
                            <th style="width:36px; text-align:center;">No</th>
                            <th>Nomor Dokumen</th>
                            <th>Tanggal Dokumen</th>
                            <th style="text-align:right;">Total Item</th>
                            <th style="text-align:right;">Total Qty</th>
                            <th>Status CEISA / AJU</th>
                            <th style="text-align:center; width:80px;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="docTableBody">
                        <tr><td colspan="8" class="empty-placeholder">Memuat data dokumen...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- RESIZABLE SPLIT DIVIDER -->
        <div class="split-divider" id="splitDivider" title="Geser untuk mengubah ukuran panel (Klik 2x untuk 50/50)"></div>

        <!-- PANE BOTTOM: DETAIL ITEMS DOKUMEN AKTIF -->
        <div class="pane-bottom" id="paneBottom">
            <div class="panel-header">
                <div class="panel-title">
                    <i class="fa-solid fa-boxes-stacked" style="color:var(--cyan-accent);"></i>
                    <span>Rincian Barang Dokumen: <strong id="activeDocTitle" style="color:var(--primary);">- Belum ada dokumen dipilih -</strong></span>
                    <span class="badge badge-primary" id="itemCountBadge">0 Item</span>
                    <span class="badge badge-warning" id="activeProdTypeBadge">RM</span>
                </div>
                <div class="panel-actions" id="validationStatusArea" style="display:flex; align-items:center; gap:6px;">
                    <span class="badge badge-success" id="badgeAllReg" style="display:none;">
                        <i class="fa-solid fa-circle-check"></i> Semua Terdaftar di Master
                    </span>
                    <span class="badge badge-danger" id="badgeUnregWarn" style="display:none;">
                        <i class="fa-solid fa-triangle-exclamation"></i> <span id="unregCountText">0</span> Item Belum Terdaftar
                    </span>
                </div>
            </div>

            <div class="table-container">
                <table class="data-table" id="itemTable">
                    <thead>
                        <tr>
                            <th style="width:36px; text-align:center;">No</th>
                            <th>Kode Barang Asal (Winline)</th>
                            <th>Kode Terdaftar / Kandidat (bc_material)</th>
                            <th style="text-align:center; width:90px;">Status Master</th>
                            <th>Pos Tarif (HS)</th>
                            <th>Uraian Barang</th>
                            <th style="text-align:right;">Qty</th>
                            <th>Satuan</th>
                            <th style="text-align:right;">Harga</th>
                            <th style="text-align:right;">Total Nilai</th>
                            <th>No BC Asal</th>
                            <th style="text-align:center; width:90px;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="itemTableBody">
                        <tr><td colspan="12" class="empty-placeholder">Klik salah satu dokumen di atas untuk melihat rincian barang</td></tr>
                    </tbody>
                    <tfoot id="itemTableFoot" style="display:none; font-weight:700; background:var(--table-header-bg);">
                        <tr>
                            <td colspan="6" style="text-align:right;">TOTAL:</td>
                            <td style="text-align:right;" id="footTotQty">0.00</td>
                            <td id="footUom">PRS</td>
                            <td></td>
                            <td style="text-align:right;" id="footTotAmt">$0.00</td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

    </div>

    <!-- 3. MODAL EDIT MASSAL KODE BARANG -->
    <div class="modal-overlay" id="bulkEditModal">
        <div class="modal-box" style="width:820px;">
            <div class="modal-header">
                <div><i class="fa-solid fa-pen-to-square"></i> Edit Massal Kode Barang (bc_material)</div>
                <button type="button" class="btn btn-sm" onclick="closeBulkEditModal()"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="modal-body">
                <div style="margin-bottom:10px; display:flex; justify-content:space-between; align-items:center;">
                    <input type="text" id="bemSearchInput" class="date-control" placeholder="Cari kode / uraian..." oninput="filterBulkEditRows()" style="width:240px;">
                    <button type="button" class="btn btn-sm btn-primary" onclick="autoMapAllInBulkModal()">
                        <i class="fa-solid fa-wand-magic-sparkles"></i> Terapkan Semua Rekomendasi
                    </button>
                </div>
                <div style="max-height:420px; overflow-y:auto; border:1px solid var(--border-color); border-radius:4px;">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th style="width:36px; text-align:center;">No</th>
                                <th>Kode Barang Winline</th>
                                <th>Uraian Barang</th>
                                <th style="text-align:center; width:90px;">Status</th>
                                <th style="width:230px;">Kode Target Master (bc_material)</th>
                                <th style="text-align:center; width:120px;">Rekomendasi</th>
                            </tr>
                        </thead>
                        <tbody id="bemTableBody">
                            <tr><td colspan="6" class="empty-placeholder">Tidak ada data</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" onclick="closeBulkEditModal()">Batal</button>
                <button type="button" class="btn btn-primary" onclick="applyBulkEditChanges()">
                    <i class="fa-solid fa-check"></i> Simpan & Terapkan Pemetaan
                </button>
            </div>
        </div>
    </div>

    <!-- 4. MODAL SINGLE ITEM PICKER -->
    <div class="modal-overlay" id="singlePickerModal">
        <div class="modal-box" style="width:650px;">
            <div class="modal-header">
                <div><i class="fa-solid fa-magnifying-glass"></i> Pilih Kode Barang Master IT Inventory</div>
                <button type="button" class="btn btn-sm" onclick="closeSinglePickerModal()"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="modal-body">
                <div style="margin-bottom:8px;">
                    <input type="text" id="spmSearchInput" class="date-control" placeholder="Ketik minimal 2 karakter kode barang, uraian, atau HS..." oninput="onSearchPickerInput()" style="width:100%; height:28px;">
                </div>
                <div style="max-height:360px; overflow-y:auto; border:1px solid var(--border-color); border-radius:4px;">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Kode Barang</th>
                                <th>Pos Tarif (HS)</th>
                                <th>Uraian</th>
                                <th>Satuan</th>
                                <th style="text-align:center; width:70px;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="spmTableBody">
                            <tr><td colspan="5" class="empty-placeholder">Ketik untuk mencari master barang...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" onclick="closeSinglePickerModal()">Tutup</button>
            </div>
        </div>
    </div>

    <!-- 5. JAVASCRIPT APP LOGIC -->
    <script>
        const CMP_ID = '<?= htmlspecialchars($sessionCmpId) ?>';
        let currentProdType = 'RM'; // Default RM
        let documentsList = [];
        let selectedDocNos = new Set();
        let activeDocNo = null;
        let activeDocDetails = [];
        let customItemMappings = {}; // Map orig_code -> target_code
        let locationsList = [];
        let singlePickerTargetItemNr = null;

        // -------------------------------------------------------------
        // INITIALIZATION
        // -------------------------------------------------------------
        document.addEventListener('DOMContentLoaded', async () => {
            initSplitbar();
            await loadLocations();
            await loadDocuments();
        });

        // -------------------------------------------------------------
        // SPLITBAR RESIZING & LOCALSTORAGE PERSISTENCE
        // -------------------------------------------------------------
        function initSplitbar() {
            const splitDivider = document.getElementById('splitDivider');
            const paneTop = document.getElementById('paneTop');
            const workspace = document.getElementById('workspaceSplit');

            // Restore saved height
            const savedHeight = localStorage.getItem('winline_dn_split_height');
            if (savedHeight) {
                paneTop.style.height = savedHeight;
            }

            let isDragging = false;

            splitDivider.addEventListener('mousedown', (e) => {
                isDragging = true;
                splitDivider.classList.add('dragging');
                document.body.style.cursor = 'row-resize';
                e.preventDefault();
            });

            document.addEventListener('mousemove', (e) => {
                if (!isDragging) return;
                const rect = workspace.getBoundingClientRect();
                const newHeight = e.clientY - rect.top;
                if (newHeight >= 100 && newHeight <= (rect.height - 100)) {
                    const heightPercent = ((newHeight / rect.height) * 100).toFixed(2) + '%';
                    paneTop.style.height = heightPercent;
                    localStorage.setItem('winline_dn_split_height', heightPercent);
                }
            });

            document.addEventListener('mouseup', () => {
                if (isDragging) {
                    isDragging = false;
                    splitDivider.classList.remove('dragging');
                    document.body.style.cursor = '';
                }
            });

            // Double click to reset 50%
            splitDivider.addEventListener('dblclick', () => {
                paneTop.style.height = '50%';
                localStorage.setItem('winline_dn_split_height', '50%');
            });
        }

        // -------------------------------------------------------------
        // LOCATIONS LOADER (bc_ceisa_company plants: FRM-1, FRM-2, FRM-3, PDPLB)
        // -------------------------------------------------------------
        async function loadLocations() {
            try {
                const res = await fetch(`winline_dn_transfer.php?action=get_locations&cmp_id=${encodeURIComponent(CMP_ID)}`);
                const data = await res.json();
                if (data.success && data.data) {
                    locationsList = data.data;
                    const selFrom = document.getElementById('selectFromLoc');
                    const selTo   = document.getElementById('selectToLoc');

                    let fromHtml = '';
                    let toHtml   = '';

                    // Default tujuan transfer:
                    // Jika sumber FRM-1 -> Tujuan default FRM-2
                    // Jika sumber FRM-2 -> Tujuan default FRM-1
                    // Jika sumber FRM-3 -> Tujuan default FRM-1
                    // Jika sumber PDPLB -> Tujuan default FRM-1
                    let defaultTo = 'FRM-2';
                    if (CMP_ID === 'FRM-2' || CMP_ID === 'FRM-3' || CMP_ID === 'PDPLB') {
                        defaultTo = 'FRM-1';
                    }

                    locationsList.forEach(loc => {
                        const isCurrent = (loc.cmp_id === CMP_ID);
                        fromHtml += `<option value="${escapeHtml(loc.cmp_id)}" ${isCurrent ? 'selected' : ''}>${escapeHtml(loc.label)}</option>`;

                        // Rute tujuan hanya perusahaan lain di list internal Framas
                        if (!isCurrent) {
                            const isDef = (loc.cmp_id === defaultTo);
                            toHtml += `<option value="${escapeHtml(loc.cmp_id)}" ${isDef ? 'selected' : ''}>${escapeHtml(loc.label)}</option>`;
                        }
                    });

                    // Sumber terkunci otomatis ke plant aktif
                    selFrom.innerHTML = fromHtml;
                    selFrom.value = CMP_ID;
                    selFrom.disabled = true;

                    // Tujuan diisi list plant tujuan
                    selTo.innerHTML = toHtml || fromHtml;
                    if (defaultTo && [...selTo.options].some(o => o.value === defaultTo)) {
                        selTo.value = defaultTo;
                    }
                }
            } catch (err) {
                console.error("Load locations error:", err);
            }
        }

        // -------------------------------------------------------------
        // PRODUCT TYPE TOGGLE (RM vs FG)
        // -------------------------------------------------------------
        function setProductType(type) {
            currentProdType = type;
            document.getElementById('btnTypeRm').classList.toggle('active', type === 'RM');
            document.getElementById('btnTypeFg').classList.toggle('active', type === 'FG');
            document.getElementById('activeProdTypeBadge').innerText = type;

            // Jika ada dokumen yang aktif, muat ulang detailnya dengan type baru
            if (activeDocNo) {
                loadDocumentDetails(activeDocNo);
            }
        }

        // -------------------------------------------------------------
        // QUICK DATE PRESETS
        // -------------------------------------------------------------
        function setQuickDate(preset) {
            const now = new Date();
            const toStr = now.toISOString().slice(0, 10);
            let fromStr = toStr;

            if (preset === 'today') {
                fromStr = toStr;
            } else if (preset === '7d') {
                const d = new Date();
                d.setDate(d.getDate() - 7);
                fromStr = d.toISOString().slice(0, 10);
            } else if (preset === '30d') {
                const d = new Date();
                d.setDate(d.getDate() - 30);
                fromStr = d.toISOString().slice(0, 10);
            } else if (preset === 'month') {
                const d = new Date(now.getFullYear(), now.getMonth(), 1);
                fromStr = d.toISOString().slice(0, 10);
            }

            document.getElementById('dateFrom').value = fromStr;
            document.getElementById('dateTo').value = toStr;
            loadDocuments();
        }

        // -------------------------------------------------------------
        // LOAD DOCUMENTS (cwldata..t025)
        // -------------------------------------------------------------
        async function loadDocuments() {
            const refreshIcon = document.getElementById('refreshIcon');
            refreshIcon.classList.add('fa-spin');

            const tglFrom = document.getElementById('dateFrom').value;
            const tglTo   = document.getElementById('dateTo').value;

            try {
                const res = await fetch(`winline_dn_transfer.php?action=get_documents&tgl_from=${encodeURIComponent(tglFrom)}&tgl_to=${encodeURIComponent(tglTo)}&cmp_id=${encodeURIComponent(CMP_ID)}`);
                const data = await res.json();
                if (data.success) {
                    documentsList = data.data || [];
                    renderDocTable();
                    document.getElementById('docCountBadge').innerText = `${documentsList.length} Dokumen`;
                } else {
                    Swal.fire('Error', data.message || 'Gagal memuat dokumen', 'error');
                }
            } catch (err) {
                console.error("Load documents error:", err);
            } finally {
                refreshIcon.classList.remove('fa-spin');
            }
        }

        function renderDocTable() {
            const tbody = document.getElementById('docTableBody');
            if (documentsList.length === 0) {
                tbody.innerHTML = `<tr><td colspan="8" class="empty-placeholder">Tidak ditemukan dokumen transfer pada rentang tanggal ini</td></tr>`;
                clearDetailsView();
                return;
            }

            const kw = document.getElementById('docSearchInput').value.toLowerCase().trim();
            let html = '';
            let rowIdx = 1;

            documentsList.forEach(d => {
                const match = !kw || d.doc_no.toLowerCase().includes(kw);
                if (!match) return;

                const isChecked = selectedDocNos.has(d.doc_no);
                const isSelected = activeDocNo === d.doc_no;

                const ajuBadge = d.has_aju
                    ? `<a href="javascript:void(0)" onclick="openEditorForm('${escapeHtml(d.no_aju)}'); event.stopPropagation();" class="badge badge-success" title="Klik untuk membuka Form Editor dokumen"><i class="fa-solid fa-file-invoice"></i> ${escapeHtml(d.no_aju)}</a>`
                    : `<span class="badge badge-warning"><i class="fa-regular fa-clock"></i> Belum Dibuat</span>`;

                html += `
                <tr class="${isSelected ? 'selected' : ''}" onclick="onDocRowClick('${escapeHtml(d.doc_no)}', event)" data-doc-no="${escapeHtml(d.doc_no)}">
                    <td style="text-align:center;" onclick="event.stopPropagation()">
                        <input type="checkbox" class="chk-doc" data-doc-no="${escapeHtml(d.doc_no)}" ${isChecked ? 'checked' : ''} onchange="toggleSelectDoc('${escapeHtml(d.doc_no)}', this.checked)">
                    </td>
                    <td style="text-align:center; color:var(--text-muted);">${rowIdx++}</td>
                    <td style="font-weight:700; color:var(--primary); font-family:monospace; font-size:11.5px;">${escapeHtml(d.doc_no)}</td>
                    <td>${escapeHtml(d.doc_date)}</td>
                    <td style="text-align:right; font-weight:600;">${d.total_items}</td>
                    <td style="text-align:right; font-weight:700;">${Number(d.total_qty).toLocaleString('id-ID')}</td>
                    <td>${ajuBadge}</td>
                    <td style="text-align:center;">
                        <button type="button" class="btn btn-sm" onclick="loadDocumentDetails('${escapeHtml(d.doc_no)}'); event.stopPropagation();">
                            <i class="fa-solid fa-eye"></i> Item
                        </button>
                    </td>
                </tr>`;
            });

            tbody.innerHTML = html;
        }

        function filterDocTable() {
            renderDocTable();
        }

        function onDocRowClick(docNo, event) {
            loadDocumentDetails(docNo);
        }

        // -------------------------------------------------------------
        // SELECTION LOGIC [A]
        // -------------------------------------------------------------
        function toggleSelectDoc(docNo, isChecked) {
            if (isChecked) {
                selectedDocNos.add(docNo);
            } else {
                selectedDocNos.delete(docNo);
            }
        }

        function toggleSelectAllDocs(isChecked) {
            documentsList.forEach(d => {
                if (isChecked) {
                    selectedDocNos.add(d.doc_no);
                } else {
                    selectedDocNos.delete(d.doc_no);
                }
            });
            renderDocTable();
        }

        function selectAllDocs(selectUnassignedOnly) {
            selectedDocNos.clear();
            if (selectUnassignedOnly) {
                documentsList.forEach(d => {
                    if (!d.has_aju) {
                        selectedDocNos.add(d.doc_no);
                    }
                });
            }
            renderDocTable();
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'info',
                title: `${selectedDocNos.size} dokumen terpilih`,
                showConfirmButton: false,
                timer: 1500
            });
        }

        // -------------------------------------------------------------
        // LOAD DOCUMENT DETAILS & MASTER CHECK
        // -------------------------------------------------------------
        async function loadDocumentDetails(docNo) {
            activeDocNo = docNo;
            document.getElementById('activeDocTitle').innerText = docNo;

            // Highlight selected row in top table
            document.querySelectorAll('#docTableBody tr').forEach(r => {
                r.classList.toggle('selected', r.getAttribute('data-doc-no') === docNo);
            });

            const tbody = document.getElementById('itemTableBody');
            tbody.innerHTML = `<tr><td colspan="12" class="empty-placeholder"><i class="fa-solid fa-spinner fa-spin"></i> Memuat detail item dokumen ${escapeHtml(docNo)}...</td></tr>`;

            try {
                const res = await fetch(`winline_dn_transfer.php?action=get_details&doc_no=${encodeURIComponent(docNo)}&prod_type=${encodeURIComponent(currentProdType)}&cmp_id=${encodeURIComponent(CMP_ID)}`);
                const data = await res.json();
                if (data.success) {
                    activeDocDetails = data.data || [];
                    renderDetailsTable();
                } else {
                    tbody.innerHTML = `<tr><td colspan="12" class="empty-placeholder" style="color:var(--danger);">${escapeHtml(data.message || 'Gagal memuat detail barang')}</td></tr>`;
                }
            } catch (err) {
                console.error("Load details error:", err);
                tbody.innerHTML = `<tr><td colspan="12" class="empty-placeholder" style="color:var(--danger);">Terjadi kesalahan koneksi</td></tr>`;
            }
        }

        function renderDetailsTable() {
            const tbody = document.getElementById('itemTableBody');
            const tfoot = document.getElementById('itemTableFoot');

            if (activeDocDetails.length === 0) {
                tbody.innerHTML = `<tr><td colspan="12" class="empty-placeholder">Tidak ada rincian barang untuk dokumen ini</td></tr>`;
                tfoot.style.display = 'none';
                document.getElementById('itemCountBadge').innerText = '0 Item';
                document.getElementById('badgeAllReg').style.display = 'none';
                document.getElementById('badgeUnregWarn').style.display = 'none';
                return;
            }

            let html = '';
            let rowIdx = 1;
            let totQty = 0;
            let totAmt = 0;
            let unregCount = 0;
            let sampleUom = 'PRS';

            activeDocDetails.forEach(it => {
                totQty += Number(it.quantity);
                totAmt += Number(it.amount);
                sampleUom = it.uom || sampleUom;

                const effCode = customItemMappings[it.item_nr] || it.effective_code;
                const isReg = it.is_registered || Boolean(customItemMappings[it.item_nr]);
                if (!isReg) unregCount++;

                // Status Badge
                const statusBadge = isReg
                    ? `<span class="badge badge-success"><i class="fa-solid fa-check"></i> Terdaftar</span>`
                    : `<span class="badge badge-danger"><i class="fa-solid fa-triangle-exclamation"></i> Belum Ada</span>`;

                // Candidate Quick Buttons (L3, L2, L1)
                let candButtons = '';
                if (it.candidates && it.candidates.length > 0) {
                    it.candidates.forEach(c => {
                        if (c.registered) {
                            candButtons += `<button type="button" class="btn-cand" onclick="applySingleCandidate('${escapeHtml(it.item_nr)}', '${escapeHtml(c.code)}')">L${c.level}: ${escapeHtml(c.code)}</button>`;
                        }
                    });
                }

                html += `
                <tr class="${!isReg ? 'row-unregistered' : ''}">
                    <td style="text-align:center; color:var(--text-muted);">${rowIdx++}</td>
                    <td style="font-family:monospace; font-weight:700;">${escapeHtml(it.item_nr)}</td>
                    <td class="${!isReg ? 'cell-unregistered' : ''}">
                        <div style="display:flex; align-items:center; gap:4px; flex-wrap:wrap;">
                            <span style="font-family:monospace; font-weight:700; color:var(--primary);">${escapeHtml(effCode)}</span>
                            ${candButtons}
                        </div>
                    </td>
                    <td style="text-align:center;">${statusBadge}</td>
                    <td style="font-family:monospace;">${escapeHtml(it.hs || '-')}</td>
                    <td title="${escapeHtml(it.descr)}">${escapeHtml(it.descr)}</td>
                    <td style="text-align:right; font-weight:700;">${Number(it.quantity).toLocaleString('id-ID')}</td>
                    <td>${escapeHtml(it.uom)}</td>
                    <td style="text-align:right;">${Number(it.unit_price).toFixed(2)}</td>
                    <td style="text-align:right; font-weight:700;">${Number(it.amount).toLocaleString('id-ID', {minimumFractionDigits: 2})}</td>
                    <td>${escapeHtml(it.bc_no || '-')}</td>
                    <td style="text-align:center;">
                        <button type="button" class="btn btn-sm" onclick="openSinglePicker('${escapeHtml(it.item_nr)}')">
                            <i class="fa-solid fa-pen"></i> Ganti
                        </button>
                    </td>
                </tr>`;
            });

            tbody.innerHTML = html;
            tfoot.style.display = '';

            document.getElementById('footTotQty').innerText = totQty.toLocaleString('id-ID');
            document.getElementById('footUom').innerText = sampleUom;
            document.getElementById('footTotAmt').innerText = totAmt.toLocaleString('id-ID', {minimumFractionDigits: 2});
            document.getElementById('itemCountBadge').innerText = `${activeDocDetails.length} Item`;

            // Validation Badges
            const badgeAll = document.getElementById('badgeAllReg');
            const badgeWarn = document.getElementById('badgeUnregWarn');
            if (unregCount === 0) {
                badgeAll.style.display = 'inline-flex';
                badgeWarn.style.display = 'none';
            } else {
                badgeAll.style.display = 'none';
                badgeWarn.style.display = 'inline-flex';
                document.getElementById('unregCountText').innerText = unregCount;
            }
        }

        function clearDetailsView() {
            activeDocNo = null;
            activeDocDetails = [];
            document.getElementById('activeDocTitle').innerText = '- Belum ada dokumen dipilih -';
            document.getElementById('itemCountBadge').innerText = '0 Item';
            document.getElementById('badgeAllReg').style.display = 'none';
            document.getElementById('badgeUnregWarn').style.display = 'none';
            document.getElementById('itemTableBody').innerHTML = `<tr><td colspan="12" class="empty-placeholder">Klik salah satu dokumen di atas untuk melihat rincian barang</td></tr>`;
            document.getElementById('itemTableFoot').style.display = 'none';
        }

        // -------------------------------------------------------------
        // CANDIDATE MAPPING & AUTO-MAP
        // -------------------------------------------------------------
        function applySingleCandidate(itemNr, targetCode) {
            customItemMappings[itemNr] = targetCode;
            renderDetailsTable();
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'success',
                title: `Kode barang diganti ke ${targetCode}`,
                showConfirmButton: false,
                timer: 1500
            });
        }

        function autoMapAllCandidates() {
            if (activeDocDetails.length === 0) {
                Swal.fire('Info', 'Pilih dokumen terlebih dahulu untuk melakukan Auto-Map', 'info');
                return;
            }

            let mapped = 0;
            activeDocDetails.forEach(it => {
                if (!it.is_registered && it.suggested_code) {
                    customItemMappings[it.item_nr] = it.suggested_code;
                    mapped++;
                }
            });

            renderDetailsTable();
            Swal.fire({
                icon: 'success',
                title: 'Auto-Map Selesai!',
                text: `${mapped} kode barang berhasil dipetakan ke Master IT Inventory (bc_material).`,
                timer: 2000,
                showConfirmButton: false
            });
        }

        // -------------------------------------------------------------
        // MODAL EDIT MASSAL KODE BARANG
        // -------------------------------------------------------------
        function openBulkEditModal() {
            if (activeDocDetails.length === 0) {
                Swal.fire('Info', 'Pilih dokumen terlebih dahulu untuk melihat rincian barang', 'info');
                return;
            }

            const tbody = document.getElementById('bemTableBody');
            let html = '';
            let rowIdx = 1;

            activeDocDetails.forEach(it => {
                const isReg = it.is_registered || Boolean(customItemMappings[it.item_nr]);
                const effCode = customItemMappings[it.item_nr] || it.effective_code;

                const statusBadge = isReg
                    ? `<span class="badge badge-success"><i class="fa-solid fa-check"></i> Terdaftar</span>`
                    : `<span class="badge badge-danger"><i class="fa-solid fa-triangle-exclamation"></i> Belum Ada</span>`;

                const quickCandBtn = it.suggested_code
                    ? `<button type="button" class="btn btn-sm" onclick="setBulkRowTarget('${escapeHtml(it.item_nr)}', '${escapeHtml(it.suggested_code)}')"><i class="fa-solid fa-wand-magic-sparkles"></i> L${it.suggested_level}: ${escapeHtml(it.suggested_code)}</button>`
                    : `<span style="color:var(--text-muted); font-size:10px;">-</span>`;

                html += `
                <tr data-item-nr="${escapeHtml(it.item_nr)}">
                    <td style="text-align:center; color:var(--text-muted);">${rowIdx++}</td>
                    <td style="font-weight:700; font-family:monospace; color:var(--primary);">${escapeHtml(it.item_nr)}</td>
                    <td title="${escapeHtml(it.descr)}">${escapeHtml(it.descr)}</td>
                    <td style="text-align:center;">${statusBadge}</td>
                    <td>
                        <input type="text" class="date-control bem-target-input" data-orig="${escapeHtml(it.item_nr)}" value="${escapeHtml(effCode)}" style="width:100%; font-family:monospace; font-weight:700;" placeholder="Kode Target Master...">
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
                const it = activeDocDetails.find(i => i.item_nr === itemNr);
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
                timer: 1500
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
                text: `${updatedCount} kode barang berhasil diperbarui untuk dokumen ini.`,
                timer: 2000,
                showConfirmButton: false
            });
        }

        // -------------------------------------------------------------
        // SINGLE ITEM PICKER MODAL
        // -------------------------------------------------------------
        function openSinglePicker(itemNr) {
            singlePickerTargetItemNr = itemNr;
            document.getElementById('spmSearchInput').value = itemNr;
            document.getElementById('singlePickerModal').style.display = 'flex';
            searchPickerMaterials(itemNr);
        }

        function closeSinglePickerModal() {
            document.getElementById('singlePickerModal').style.display = 'none';
            singlePickerTargetItemNr = null;
        }

        let searchDebounce = null;
        function onSearchPickerInput() {
            clearTimeout(searchDebounce);
            searchDebounce = setTimeout(() => {
                const q = document.getElementById('spmSearchInput').value.trim();
                searchPickerMaterials(q);
            }, 300);
        }

        async function searchPickerMaterials(keyword) {
            const tbody = document.getElementById('spmTableBody');
            if (keyword.length < 1) {
                tbody.innerHTML = `<tr><td colspan="5" class="empty-placeholder">Ketik minimal 2 karakter...</td></tr>`;
                return;
            }

            try {
                const res = await fetch(`winline_dn_transfer.php?action=search_material&q=${encodeURIComponent(keyword)}&cmp_id=${encodeURIComponent(CMP_ID)}`);
                const data = await res.json();
                if (data.success && data.data && data.data.length > 0) {
                    let html = '';
                    data.data.forEach(m => {
                        html += `
                        <tr onclick="selectPickerMaterial('${escapeHtml(m.kode)}')">
                            <td style="font-weight:700; font-family:monospace; color:var(--primary);">${escapeHtml(m.kode)}</td>
                            <td style="font-family:monospace;">${escapeHtml(m.hs || '-')}</td>
                            <td>${escapeHtml(m.uraian)}</td>
                            <td>${escapeHtml(m.sat)}</td>
                            <td style="text-align:center;">
                                <button type="button" class="btn btn-sm btn-primary">Pilih</button>
                            </td>
                        </tr>`;
                    });
                    tbody.innerHTML = html;
                } else {
                    tbody.innerHTML = `<tr><td colspan="5" class="empty-placeholder">Tidak ditemukan data di Master IT Inventory</td></tr>`;
                }
            } catch (err) {
                console.error("Search error:", err);
            }
        }

        function selectPickerMaterial(code) {
            if (singlePickerTargetItemNr) {
                customItemMappings[singlePickerTargetItemNr] = code;
                renderDetailsTable();
                closeSinglePickerModal();
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: `Kode barang diganti ke ${code}`,
                    showConfirmButton: false,
                    timer: 1500
                });
            }
        }

        // -------------------------------------------------------------
        // PRE-TRANSFER PROTECTION & CREATE CEISA BC 2.7
        // -------------------------------------------------------------
        async function openCreateDocModal() {
            const selArray = Array.from(selectedDocNos);
            if (selArray.length === 0) {
                if (activeDocNo) {
                    selArray.push(activeDocNo);
                } else {
                    Swal.fire({
                        icon: 'info',
                        title: 'Pilih Dokumen',
                        text: 'Silakan pilih setidaknya satu dokumen DN Transfer dengan mencentang checkbox atau tombol [A].',
                        confirmButtonColor: '#1890ff'
                    });
                    return;
                }
            }

            // =========================================================================
            // PRE-TRANSFER PROTECTION: Validasi Kode Barang ke Master IT Inventory
            // =========================================================================
            Swal.fire({
                title: 'Memvalidasi Master Barang...',
                html: 'Memeriksa pendaftaran kode barang ke Master IT Inventory (bc_material)...',
                allowOutsideClick: false,
                allowEscapeKey: false,
                showConfirmButton: false,
                didOpen: () => { Swal.showLoading(); }
            });

            try {
                const chkFormData = new FormData();
                chkFormData.append('doc_nos', JSON.stringify(selArray));
                chkFormData.append('prod_type', currentProdType);
                chkFormData.append('item_mappings', JSON.stringify(customItemMappings));
                chkFormData.append('cmp_id', CMP_ID);

                const resChk = await fetch('winline_dn_transfer.php?action=check_master_materials', {
                    method: 'POST',
                    body: chkFormData
                });
                const dataChk = await resChk.json();

                if (!dataChk.valid) {
                    Swal.fire({
                        icon: 'error',
                        title: 'Transfer H2H Ditolak!',
                        html: `
                            <div style="text-align:left; font-size:12px; line-height:1.5;">
                                <b>Terdapat ${dataChk.unregistered_count} kode barang yang BELUM TERDAFTAR di Master IT Inventory (bc_material) untuk plant ${escapeHtml(CMP_ID)}:</b>
                                <div style="background:#fee2e2; border:1px solid #ef4444; border-radius:6px; padding:10px; margin-top:8px; max-height:140px; overflow-y:auto; font-family:monospace; color:#991b1b; font-size:11px;">
                                    ${dataChk.unregistered_items.map(u => `• <b>${escapeHtml(u.item_code)}</b> — ${escapeHtml(u.uraian || u.doc_no)}`).join('<br>')}
                                </div>
                                <div style="margin-top:12px; font-size:11.5px; color:var(--text-muted);">
                                    <i class="fa-solid fa-shield-halved" style="color:#ef4444;"></i> <b>Proteksi Transfer Aktif:</b> Semua barang wajib terdaftar di Master IT Inventory sebelum dapat ditransfer ke CEISA Staging.<br>
                                    Silakan petakan kode barang di tabel <b>Detail Items</b> atau gunakan tombol <b>Edit Massal Kode Barang</b>.
                                </div>
                            </div>
                        `,
                        showCancelButton: true,
                        cancelButtonText: 'Tutup',
                        confirmButtonText: '<i class="fa-solid fa-pen-to-square"></i> Buka Edit Massal',
                        confirmButtonColor: '#ef4444'
                    }).then((result) => {
                        if (result.isConfirmed) {
                            openBulkEditModal();
                        }
                    });
                    return;
                }

                Swal.close();
            } catch (err) {
                console.error("Master check error:", err);
            }

            // Lokasi From & To
            const selFrom = document.getElementById('selectFromLoc');
            const selTo   = document.getElementById('selectToLoc');
            const fromText = selFrom.options[selFrom.selectedIndex]?.text || CMP_ID;
            const toText   = selTo.options[selTo.selectedIndex]?.text || (selTo.value || 'Penerima');

            const confirmResult = await Swal.fire({
                title: 'Konfirmasi Buat Dokumen BC 2.7',
                html: `
                    <div style="text-align:left; font-size:12px; line-height:1.6;">
                        <p>Apakah Anda yakin ingin mentransfer <b>${selArray.length} dokumen DN Transfer</b> ke CEISA 4.0 Staging BC 2.7 (Antar Plant)?</p>
                        <div style="background:var(--bg-page); border:1px solid var(--border-color); border-radius:6px; padding:10px; margin-top:10px;">
                            <div><b>Dokumen:</b> ${selArray.slice(0, 3).join(', ')}${selArray.length > 3 ? '...' : ''}</div>
                            <div><b>Product Type:</b> ${currentProdType === 'RM' ? 'Raw Material (RM)' : 'Finish Good (FG)'}</div>
                            <div><b>Pengirim (Dari):</b> ${escapeHtml(fromText)}</div>
                            <div><b>Penerima (Ke):</b> ${escapeHtml(toText)}</div>
                            <div style="color:var(--success); font-weight:700; margin-top:4px;"><i class="fa-solid fa-check"></i> Kode barang akan otomatis di-GROUPING berdasarkan Master bc_material</div>
                        </div>
                    </div>
                `,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: '<i class="fa-solid fa-file-export"></i> Ya, Transfer ke Staging',
                confirmButtonColor: '#52c41a',
                cancelButtonText: 'Batal'
            });

            if (!confirmResult.isConfirmed) return;

            // Eksekusi Pembuatan Dokumen
            Swal.fire({
                title: 'Memproses Transfer H2H...',
                html: 'Menyusun header, entitas, kemasan, dan grouping barang ke staging CEISA 4.0...',
                allowOutsideClick: false,
                allowEscapeKey: false,
                showConfirmButton: false,
                didOpen: () => { Swal.showLoading(); }
            });

            try {
                const formData = new FormData();
                formData.append('doc_nos', JSON.stringify(selArray));
                formData.append('prod_type', currentProdType);
                formData.append('from_loc', selFrom.value || CMP_ID);
                formData.append('to_loc', selTo.value);
                formData.append('item_mappings', JSON.stringify(customItemMappings));
                formData.append('cmp_id', CMP_ID);

                const res = await fetch('winline_dn_transfer.php?action=create_ceisa_doc', {
                    method: 'POST',
                    body: formData
                });
                const data = await res.json();

                if (data.success) {
                    const totalItemCount = data.total_items || data.item_count || 1;
                    let timerInterval;

                    Swal.fire({
                        icon: 'success',
                        title: 'Dokumen BC 2.7 Berhasil Dibuat!',
                        html: `
                            <div style="text-align:left; font-size:12.5px; line-height:1.6;">
                                <div style="background:#e6ffed; border:1px solid #b7eb8f; border-radius:6px; padding:12px; margin-bottom:12px;">
                                    <b>Nomor AJU:</b> <span style="font-family:monospace; font-weight:700; color:#389e0d; font-size:13.5px;">${escapeHtml(data.nomor_aju)}</span><br>
                                    <b>Total Barang:</b> ${totalItemCount} item (setelah grouping)<br>
                                    <b>Total Qty:</b> ${Number(data.total_qty).toLocaleString('id-ID')}
                                </div>
                                <p style="font-size:11px; color:var(--text-muted); margin-bottom:4px;">Dokumen kini tersimpan di Staging CEISA 4.0 dan siap dikirim ke Host-to-Host Bea Cukai.</p>
                                <p style="font-size:11px; color:var(--primary); margin:0;">Membuka form editor dokumen dalam <b><span id="swalTimer">3</span> detik</b>...</p>
                            </div>
                        `,
                        timer: 3500,
                        timerProgressBar: true,
                        showCancelButton: true,
                        confirmButtonText: '<i class="fa-solid fa-pen-to-square"></i> Buka Dokumen di Editor',
                        cancelButtonText: 'Tetap di Sini',
                        confirmButtonColor: '#1890ff',
                        didOpen: () => {
                            const b = Swal.getHtmlContainer().querySelector('#swalTimer');
                            timerInterval = setInterval(() => {
                                if (b && Swal.getTimerLeft) {
                                    b.textContent = Math.ceil(Swal.getTimerLeft() / 1000);
                                }
                            }, 100);
                        },
                        willClose: () => {
                            clearInterval(timerInterval);
                        }
                    }).then((r) => {
                        if (r.isConfirmed || r.dismiss === Swal.DismissReason.timer) {
                            openEditorForm(data.nomor_aju);
                        }
                    });

                    // Refresh daftar dokumen
                    await loadDocuments();
                    if (activeDocNo) {
                        await loadDocumentDetails(activeDocNo);
                    }
                } else {
                    Swal.fire('Gagal', data.message || 'Gagal membuat dokumen BC 2.7', 'error');
                }
            } catch (err) {
                console.error("Create doc error:", err);
                Swal.fire('Error', 'Terjadi kesalahan sistem saat integrasi', 'error');
            }
        }

        // Buka Form Editor Dokumen di Portal Utama (index.php) atau Standalone
        function openEditorForm(nomorAju) {
            if (!nomorAju) return;
            const cleanAju = String(nomorAju).trim();
            if (window.parent && typeof window.parent.switchMainTab === 'function') {
                window.parent.switchMainTab('editor', cleanAju);
            } else {
                window.location.href = `/editor.php?nomor_aju=${encodeURIComponent(cleanAju)}&cmp_id=${encodeURIComponent(CMP_ID)}`;
            }
        }

        // Helper escape HTML
        function escapeHtml(str) {
            if (str === null || str === undefined) return '';
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }
    </script>
    <script src="/assets/winline_i18n.js"></script>
</body>
</html>
