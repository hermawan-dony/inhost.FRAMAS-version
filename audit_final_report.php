<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
ini_set('memory_limit', '768M');
set_time_limit(180);

require_once __DIR__ . '/koneksi.php';

if (!isset($koneksi) || !($koneksi instanceof mysqli)) {
    die("Koneksi database gagal.");
}

$sessionCmpId     = trim($_GET['cmp_id'] ?? ($_SESSION['cmp_id'] ?? 'FRM-1'));
$sessionUser      = $_SESSION['username'] ?? ($_SESSION['user_id'] ?? 'admin');
$isLoggedInPortal = !empty($_SESSION['company_cmp_id']) || !empty($_SESSION['user_id']) || !empty($_SESSION['is_admin']);
$isReadOnlyMode   = (isset($_GET['readonly']) && $_GET['readonly'] == '1') || !$isLoggedInPortal;
$embedded         = isset($_GET['embedded']) ? 1 : 0;
$todayDate        = date('Y-m-d');

// Bebaskan lock file sesi PHP segera agar tab/menu lain tidak pernah ikut terkunci (Not Responding)
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// Pastikan tabel rencana penyelesaian (SOLVE) tersedia (hindari DDL lock jika tabel sudah ada)
$chkSolveTbl = $koneksi->query("SHOW TABLES LIKE 'bc_audit_solve_items'");
if (!$chkSolveTbl || $chkSolveTbl->num_rows === 0) {
    $koneksi->query("
        CREATE TABLE IF NOT EXISTS bc_audit_solve_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            poin_kode VARCHAR(30) NOT NULL,
            topik VARCHAR(255) NOT NULL,
            temuan TEXT NOT NULL,
            rencana_solve TEXT NOT NULL,
            pic VARCHAR(100) DEFAULT 'Exim / IT / Produksi',
            target_tanggal VARCHAR(50) DEFAULT '7 Desember 2026',
            status VARCHAR(40) DEFAULT 'TERJADWAL',
            urutan INT DEFAULT 10,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            updated_by VARCHAR(60) DEFAULT ''
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

// Seed & upgrade complete Customs Audit Findings Item (a) through (k) in formal executive English
$qHasItemA = $koneksi->query("SELECT COUNT(*) FROM bc_audit_solve_items WHERE poin_kode = 'Item (a)'");
if (!$qHasItemA || (int)$qHasItemA->fetch_row()[0] === 0) {
    $koneksi->query("DELETE FROM bc_audit_solve_items WHERE poin_kode LIKE 'Poin (%' OR poin_kode LIKE 'Analisa #%'");
    $defaults = [
        [
            'Item (a)',
            'Incoming Raw Material Discrepancies',
            'Discrepancies between IT Inventory incoming records and CEISA customs declarations for raw materials.',
            'Resolved through full CEISA 4.0 Host-to-Host (H2H) document synchronization into the centralized framasbc database, Winline ERP material code standardization, and KLAS normalization. All incoming raw material documents are now fully reconciled.',
            'IT / EXIM Team',
            'Completed (Dec 6, 2026)',
            'SOLVED',
            1
        ],
        [
            'Item (b)',
            'Outgoing Finished Goods Discrepancies',
            'Discrepancies in outgoing Finished Goods quantities and customs declarations (BC 2.5, BC 2.7, BC 3.0, BC 4.1) during the audit period.',
            'Resolved through full synchronization of CEISA 4.0 outbound declarations into framasbc and validation against Winline Finished Goods code standards (31.. / B31.. / D31..).',
            'IT / EXIM Team',
            'Completed (Dec 6, 2026)',
            'SOLVED',
            2
        ],
        [
            'Item (c)',
            'Incoming Machines & Equipment Discrepancies',
            'Variances in incoming capital machinery and factory equipment declarations, including Machine Serial Number variations.',
            'Resolved by reconciling incoming equipment customs declarations and implementing dedicated validation rules for Machine Serial Numbers (COST CENTER identifier) in IT Inventory.',
            'IT / Engineering / EXIM',
            'Completed (Dec 6, 2026)',
            'SOLVED',
            3
        ],
        [
            'Item (d)',
            'Reject & Scrap Discrepancies',
            'Certain categories of "iron scrap" are operationally and intentionally excluded from the current customs Reject & Scrap report.',
            'Formal clarification prepared for Indonesian Customs detailing the reporting scope (exclusion of non-bonded iron scrap) and aligning ongoing scrap reporting with the Mixing Trial Input workflow under Item (h).',
            'EXIM Team / Mixing',
            'Formal Clarification',
            'CLARIFICATION',
            4
        ],
        [
            'Item (e)',
            'Raw Material Stock Discrepancies',
            'Raw material stock balance discrepancies caused by duplicate item codes across documents and opening balance mismatches.',
            'Resolved via duplicate item code harmonization/merging (bc_code_harmonize_log) and verified opening balance reconciliation (bc_so0) with zero negative balances.',
            'IT / Warehouse',
            'Completed (Dec 6, 2026)',
            'SOLVED',
            5
        ],
        [
            'Item (f)',
            'Finished Goods Stock Discrepancies',
            'Variances in Finished Goods ending stock positions between IT Inventory movement ledgers and customs declarations.',
            'Resolved by merging duplicate Finished Goods codes, ingesting missing AJU declarations from CEISA 4.0, and reconciling inbound-outbound movements against opening balances (bc_so0).',
            'IT / Warehouse / EXIM',
            'Completed (Dec 6, 2026)',
            'SOLVED',
            6
        ],
        [
            'Item (g)',
            'Machines & Equipment Stock Discrepancies',
            'Inconsistencies in fixed machinery, mold, and equipment classification (KLAS) and stock balances across plant databases.',
            'Resolved through KLAS normalization across asset categories (Machine, Factory Equipment, Mold, Sparepart, Tools) and consolidation of all 4 plant databases into framasbc.',
            'IT / Engineering',
            'Completed (Dec 6, 2026)',
            'SOLVED',
            7
        ],
        [
            'Item (h)',
            'No Ending Balance or Stock Opname for Reject & Scrap',
            'Historically, physical stock opname and ending balance reporting focused solely on Finished Goods and Raw Materials; a dedicated Scrap stock opname had never been conducted.',
            'Starting Monday, December 7, 2026, a Trial Input workflow directly from the Mixing Division is launched alongside a dedicated Scrap Stock Opname to establish a verified ending balance. Targeted for completion this week.',
            'Mixing / Warehouse / EXIM',
            'Due This Week (Dec 2026)',
            'IN PROGRESS (DUE THIS WEEK)',
            8
        ],
        [
            'Item (i)',
            'WIP Position Menu (Work In Process Reporting)',
            'Inquiry regarding the availability and contents of the Work In Process (WIP) Position menu in IT Inventory.',
            'Per official confirmation from the EXIM Team, there is no standalone WIP inventory to report; therefore, this menu is not required. Formal documentation (supported by OMS data readiness if verification is ever requested) is being finalized this week.',
            'EXIM Team / Production / IT',
            'Due This Week (Dec 2026)',
            'IN PROGRESS (DUE THIS WEEK)',
            9
        ],
        [
            'Item (j)',
            'Activity Log (WINLINE ERP User Audit Trail)',
            'Request for granular historical records identifying who created, edited, or updated each transaction directly from the WINLINE ERP database.',
            'Technical clarification: the Activity Log feature in WINLINE ERP is currently disabled, and extracting detailed historical user-level changes across large legacy WINLINE tables would require substantial database resources and impact performance. As a compensating audit control, the CEISA 4.0 IT Inventory system maintains dedicated change logs (bc_klas_log, bc_code_harmonize_log, it_inventory_log, and CRT_USER / UPD_USER transaction stamps).',
            'IT Compliance',
            'Technical Clarification',
            'CLARIFICATION',
            10
        ],
        [
            'Item (k)',
            'Document Quantity Discrepancies (IT Inventory vs. CEISA) & Cross-Plant Duplicate Finding',
            'Document quantity discrepancies between IT Inventory and CEISA have been SOLVED (+792 missing AJUs synchronized vs. MySQL 5). However, post-reconciliation review uncovered a NEW CASE of duplicate documents recorded across multiple plants (e.g., in both FRM-1 and FRM-3).',
            'Primary IT Inventory vs. CEISA quantity reconciliation is SOLVED. For the newly identified cross-plant duplicate documents, the EXIM Team is requested to review the details in (?tab=plant_mismatch_report) to finalize plant-level cleanup.',
            'EXIM Team / IT',
            'Newly Solved • EXIM Review',
            'SOLVED (NEW DUPLICATE CASE)',
            11
        ],
    ];
    $stmt = $koneksi->prepare("INSERT INTO bc_audit_solve_items (poin_kode, topik, temuan, rencana_solve, pic, target_tanggal, status, urutan) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    if ($stmt) {
        foreach ($defaults as $d) {
            $stmt->bind_param('sssssssi', $d[0], $d[1], $d[2], $d[3], $d[4], $d[5], $d[6], $d[7]);
            $stmt->execute();
        }
        $stmt->close();
    }
}

function connectMySQL5Safe() {
    mysqli_report(MYSQLI_REPORT_OFF);
    $m5 = @new mysqli('127.0.0.1', 'beacukai', 'beacukai', '', 3306);
    if ($m5->connect_errno) {
        return null;
    }
    $m5->set_charset('utf8mb4');
    return $m5;
}

$action = $_REQUEST['action'] ?? '';

if ($action === 'generate') {
    @ini_set('display_errors', '0');
    if (php_sapi_name() !== 'cli' && !ob_get_level()) ob_start('ob_gzhandler');
    header('Content-Type: application/json; charset=utf-8');

    $force = isset($_GET['force']) && $_GET['force'] == '1';
    $chkCacheTbl = $koneksi->query("SHOW TABLES LIKE 'bc_audit_report_cache'");
    if (!$chkCacheTbl || $chkCacheTbl->num_rows === 0) {
        $koneksi->query("
            CREATE TABLE IF NOT EXISTS bc_audit_report_cache (
                cache_key VARCHAR(40) PRIMARY KEY,
                payload_json LONGTEXT NOT NULL,
                updated_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!$force) {
        $qCache = $koneksi->query("SELECT payload_json, updated_at FROM bc_audit_report_cache WHERE cache_key='final_audit_v1' AND updated_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE) LIMIT 1");
        if ($qCache && $rc = $qCache->fetch_assoc()) {
            $cached = json_decode($rc['payload_json'], true);
            if (is_array($cached) && ($cached['status'] ?? '') === 'ok') {
                // Selalu muat daftar SOLVE terbaru langsung dari DB
                $freshSolve = [];
                $qS = $koneksi->query("SELECT * FROM bc_audit_solve_items ORDER BY urutan ASC, id ASC");
                if ($qS) while ($rs = $qS->fetch_assoc()) $freshSolve[] = $rs;
                $cached['solve_items'] = $freshSolve;
                $cached['from_cache']  = true;
                $cached['cached_at']   = $rc['updated_at'];
                echo json_encode($cached);
                exit;
            }
        }
    }

    $plantMap = [
        'FRM-1' => ['db' => 'tpbdb',    'name' => 'PT Framas Indonesia - Plant 1 (MM2100 Bekasi)'],
        'FRM-2' => ['db' => 'tpbdelta', 'name' => 'PT Framas Indonesia - Plant 2 (Delta Silicon 5)'],
        'FRM-3' => ['db' => 'tpbfrm3',  'name' => 'PT Framas Indonesia - Plant 3 (Delta Silicon 6)'],
        'PDPLB' => ['db' => 'tpbplb',   'name' => 'PT Framas Indonesia - PDPLB (MM2100)']
    ];

    $m5 = connectMySQL5Safe();
    $m5Available = ($m5 !== null);

    // ------------------------------------------------------------------
    // 1. REKONSILIASI AJU BARU (MySQL 5 vs MySQL 8 framasbc)
    // ------------------------------------------------------------------
    $postedMap = [];
    $qPost = $koneksi->query("SELECT cmp_id, nomor_aju, MAX(waktu) AS waktu FROM bc_ceisa_aju_posted GROUP BY cmp_id, nomor_aju");
    if ($qPost) {
        while ($rp = $qPost->fetch_assoc()) {
            $postedMap[strtoupper(trim($rp['cmp_id'])) . '|' . trim($rp['nomor_aju'])] = $rp['waktu'];
        }
    }

    $ajuSummaryByPlant = [];
    $newAjus = [];
    $missingInM8Count = 0;
    $m5EmptyAb2Total = 0;

    // Tarik seluruh AJU MySQL 8 sekali jalan (single-pass GROUP BY cmp_id, NOMOR_AJU)
    $m8ByPlant = [];
    $r8All = $koneksi->query("
        SELECT
            cmp_id,
            NOMOR_AJU,
            MAX(BC) AS BC,
            MAX(AB) AS AB,
            MAX(NOMOR_DAFTAR) AS NOMOR_DAFTAR,
            MAX(TANGGAL_DAFTAR) AS TANGGAL_DAFTAR,
            MAX(NAMA_BS) AS NAMA_BS,
            MAX(CRT_DT) AS CRT_DT,
            MAX(CRT_USER) AS CRT_USER,
            COUNT(*) AS row_cnt,
            SUM(IFNULL(QTY, 0)) AS total_qty
        FROM bc_1ab2
        WHERE NOMOR_AJU IS NOT NULL AND NOMOR_AJU != ''
        GROUP BY cmp_id, NOMOR_AJU
        ORDER BY TANGGAL_DAFTAR DESC, NOMOR_AJU DESC
    ");
    if ($r8All) {
        while ($row = $r8All->fetch_assoc()) {
            $pKey = strtoupper(trim($row['cmp_id']));
            $m8ByPlant[$pKey][] = $row;
        }
    }

    foreach ($plantMap as $plant => $info) {
        $db5 = $info['db'];
        $m5Ajus = [];
        $m5RowCnt = 0;

        if ($m5Available) {
            $r5 = $m5->query("
                SELECT NOMOR_AJU, COUNT(*) AS rc
                FROM `$db5`.bc_1ab2
                WHERE NOMOR_AJU IS NOT NULL AND NOMOR_AJU != ''
                GROUP BY NOMOR_AJU
            ");
            if ($r5) {
                while ($row = $r5->fetch_assoc()) {
                    $aju5 = trim((string)$row['NOMOR_AJU']);
                    $rc = (int)$row['rc'];
                    $m5RowCnt += $rc;
                    $m5Ajus[$aju5] = $rc;
                }
            }
        }

        $m8Ajus = [];
        $m8RowCnt = 0;
        $plantNewCnt = 0;
        $plantNewRows = 0;

        foreach (($m8ByPlant[$plant] ?? []) as $row) {
            $aju = trim($row['NOMOR_AJU']);
            $m8Ajus[$aju] = true;
            $m8RowCnt += (int)$row['row_cnt'];

            if ($m5Available && !isset($m5Ajus[$aju])) {
                $plantNewCnt++;
                $plantNewRows += (int)$row['row_cnt'];
                $waktuPosted = $postedMap[$plant . '|' . $aju] ?? '';
                $isToday = ($waktuPosted !== '' && substr($waktuPosted, 0, 10) >= $todayDate) || ($row['CRT_DT'] >= $todayDate);
                $newAjus[] = [
                    'cmp_id'         => $plant,
                    'nomor_aju'      => $aju,
                    'bc'             => $row['BC'],
                    'ab'             => $row['AB'],
                    'nomor_daftar'   => $row['NOMOR_DAFTAR'],
                    'tanggal_daftar' => $row['TANGGAL_DAFTAR'],
                    'nama_bs'        => $row['NAMA_BS'],
                    'row_cnt'        => (int)$row['row_cnt'],
                    'total_qty'      => round((float)$row['total_qty'], 2),
                    'crt_dt'         => $row['CRT_DT'],
                    'crt_user'       => $row['CRT_USER'],
                    'waktu_posted'   => $waktuPosted,
                    'is_today'       => $isToday
                ];
            }
        }

        $plantMissingM8 = 0;
        if ($m5Available) {
            foreach ($m5Ajus as $ajuKey => $_v) {
                if (!isset($m8Ajus[$ajuKey])) $plantMissingM8++;
            }
            $missingInM8Count += $plantMissingM8;
        }

        $ajuSummaryByPlant[] = [
            'plant'        => $plant,
            'plant_name'   => $info['name'],
            'db5_name'     => $db5,
            'm5_ajus'      => count($m5Ajus),
            'm5_rows'      => $m5RowCnt,
            'm8_ajus'      => count($m8Ajus),
            'm8_rows'      => $m8RowCnt,
            'new_ajus'     => $plantNewCnt,
            'new_rows'     => $plantNewRows,
            'missing_m8'   => $plantMissingM8
        ];
    }

    // ------------------------------------------------------------------
    // 2. PERBAIKAN KLAS KODE BARANG (bc_klas_log + Diff Master MySQL 5 vs MySQL 8)
    // ------------------------------------------------------------------
    $klasLogs = [];
    $klasLogRowsAffected = 0;
    $qKlog = $koneksi->query("
        SELECT id, cmp_id, kode_barang, uraian, klas_lama, klas_baru, reason, affected_tables, total_affected_rows, scope, changed_by, created_at
        FROM bc_klas_log
        WHERE status = 'APPLIED'
        ORDER BY id DESC
    ");
    if ($qKlog) {
        while ($rk = $qKlog->fetch_assoc()) {
            $klasLogRowsAffected += (int)$rk['total_affected_rows'];
            $klasLogs[] = [
                'id'           => (int)$rk['id'],
                'cmp_id'       => $rk['cmp_id'],
                'kode_barang'  => $rk['kode_barang'],
                'uraian'       => $rk['uraian'],
                'klas_lama'    => $rk['klas_lama'] !== '' ? $rk['klas_lama'] : '(Kosong)',
                'klas_baru'    => $rk['klas_baru'],
                'reason'       => $rk['reason'],
                'scope'        => $rk['scope'],
                'rows_affected'=> (int)$rk['total_affected_rows'],
                'changed_by'   => $rk['changed_by'],
                'created_at'   => $rk['created_at']
            ];
        }
    }

    $masterKlasDiffs = [];
    if ($m5Available) {
        foreach ($plantMap as $plant => $info) {
            $db5 = $info['db'];
            $m5Mat = [];
            $rm5 = $m5->query("SELECT KODE_BARANG, IFNULL(KLAS,'') AS KLAS, IFNULL(URAIAN,'') AS URAIAN FROM `$db5`.bc_material");
            if ($rm5) {
                while ($r = $rm5->fetch_assoc()) {
                    $m5Mat[$r['KODE_BARANG']] = ['klas' => trim($r['KLAS']), 'uraian' => $r['URAIAN']];
                }
            }
            $rm8 = $koneksi->query("SELECT KODE_BARANG, IFNULL(KLAS,'') AS KLAS, IFNULL(URAIAN,'') AS URAIAN FROM bc_material WHERE cmp_id = '$plant'");
            if ($rm8) {
                while ($r = $rm8->fetch_assoc()) {
                    $kb = $r['KODE_BARANG'];
                    $newK = trim($r['KLAS']);
                    if (isset($m5Mat[$kb]) && $m5Mat[$kb]['klas'] !== $newK) {
                        $oldK = $m5Mat[$kb]['klas'];
                        $masterKlasDiffs[] = [
                            'cmp_id'      => $plant,
                            'kode_barang' => $kb,
                            'uraian'      => $r['URAIAN'] ?: $m5Mat[$kb]['uraian'],
                            'klas_m5'     => $oldK !== '' ? $oldK : '(Kosong)',
                            'klas_m8'     => $newK !== '' ? $newK : '(Kosong)',
                            'jenis_perubahan' => ($oldK === '' ? 'Belum Diset \u2192 Diisi' : 'Diperbaiki')
                        ];
                    }
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // 3. HARMONISASI / MERGE KODE BARANG (bc_code_harmonize_log)
    // ------------------------------------------------------------------
    $harmonizeLogs = [];
    $harmonizeRowsAffected = 0;
    $totalOldCodesMerged = 0;
    $qHlog = $koneksi->query("
        SELECT id, cmp_id, cluster_id, target_code, old_codes, uraian, affected_tables, total_affected_rows, changed_by, created_at
        FROM bc_code_harmonize_log
        WHERE status = 'APPLIED'
        ORDER BY id DESC
    ");
    if ($qHlog) {
        while ($rh = $qHlog->fetch_assoc()) {
            $harmonizeRowsAffected += (int)$rh['total_affected_rows'];
            $oldRaw = trim((string)$rh['old_codes']);
            $decodedOld = json_decode($oldRaw, true);
            $oldList = is_array($decodedOld) ? $decodedOld : array_filter(array_map('trim', explode(',', $oldRaw)));
            $totalOldCodesMerged += count($oldList);
            $harmonizeLogs[] = [
                'id'            => (int)$rh['id'],
                'cmp_id'        => $rh['cmp_id'],
                'target_code'   => $rh['target_code'],
                'old_codes'     => !empty($oldList) ? implode(', ', $oldList) : $oldRaw,
                'old_cnt'       => count($oldList),
                'uraian'        => $rh['uraian'],
                'affected_tbl'  => $rh['affected_tables'],
                'rows_affected' => (int)$rh['total_affected_rows'],
                'changed_by'    => $rh['changed_by'],
                'created_at'    => $rh['created_at']
            ];
        }
    }

    // ------------------------------------------------------------------
    // 4. ANALISA LIVE TEMUAN BEA CUKAI & RENCANA SOLVE
    // ------------------------------------------------------------------
    $solveItems = [];
    $qSolve = $koneksi->query("SELECT * FROM bc_audit_solve_items ORDER BY urutan ASC, id ASC");
    if ($qSolve) {
        while ($rs = $qSolve->fetch_assoc()) {
            $solveItems[] = $rs;
        }
    }

    // Metrik kesehatan database lokal fase cepat (agar halaman langsung tampil ~4 detik)
    // Cek hanya DB M5 yang sudah punya indeks kolom KLAS (tpbdb & tpbdelta); DB besar tanpa indeks diproses di action=health_extra
    if ($m5Available) {
        foreach ($plantMap as $pInfo) {
            $db5 = $pInfo['db'];
            $hasIdxK = false;
            $qIdx = $m5->query("SHOW INDEX FROM `$db5`.bc_1ab2 WHERE Column_name = 'KLAS'");
            if ($qIdx && $qIdx->num_rows > 0) $hasIdxK = true;
            if ($hasIdxK) {
                $re5 = $m5->query("SELECT COUNT(*) FROM `$db5`.bc_1ab2 WHERE KLAS IS NULL OR KLAS = ''");
                if ($re5) $m5EmptyAb2Total += (int)$re5->fetch_row()[0];
            }
        }
    }

    $m8EmptyAb2Total = 0;
    $qEmptyM8 = $koneksi->query("SELECT COUNT(*) FROM bc_1ab2 WHERE KLAS IS NULL OR TRIM(KLAS) = ''");
    if ($qEmptyM8) $m8EmptyAb2Total = (int)$qEmptyM8->fetch_row()[0];
    $ab2InvalidKlasCnt = $m8EmptyAb2Total;
    $qInvExact = $koneksi->query("SELECT COUNT(*) FROM bc_1ab2 WHERE KLAS IN ('?', '- PILIH KLAS -')");
    if ($qInvExact) $ab2InvalidKlasCnt += (int)$qInvExact->fetch_row()[0];

    $soNegCnt = 0;
    $qSo = $koneksi->query("SELECT COUNT(*) FROM bc_so0 WHERE stok_awal < 0");
    if ($qSo) $soNegCnt = (int)$qSo->fetch_row()[0];

    if ($m5) $m5->close();

    $payloadOut = [
        'status'             => 'ok',
        'm5_available'       => $m5Available,
        'from_cache'         => false,
        'generated_at'       => date('Y-m-d H:i:s'),
        'aju_summary'        => $ajuSummaryByPlant,
        'new_ajus'           => $newAjus,
        'missing_m8_cnt'     => $missingInM8Count,
        'klas_logs'          => $klasLogs,
        'klas_log_rows_sum'  => $klasLogRowsAffected,
        'master_klas_diffs'  => $masterKlasDiffs,
        'm5_empty_ab2'       => $m5EmptyAb2Total,
        'm8_empty_ab2'       => $m8EmptyAb2Total,
        'harmonize_logs'     => $harmonizeLogs,
        'harmonize_rows_sum' => $harmonizeRowsAffected,
        'old_codes_merged'   => $totalOldCodesMerged,
        'solve_items'        => $solveItems,
        'health_metrics'     => [
            'satuan_diff_items'   => null, // Diisi async oleh action=health_extra
            'satuan_diff_plants'  => [],
            'so0_negative_cnt'    => $soNegCnt,
            'ab2_invalid_klas'    => $ab2InvalidKlasCnt
        ]
    ];

    $jsonStr = json_encode($payloadOut);
    $stCache = $koneksi->prepare("REPLACE INTO bc_audit_report_cache (cache_key, payload_json, updated_at) VALUES ('final_audit_v1', ?, NOW())");
    if ($stCache) {
        $stCache->bind_param('s', $jsonStr);
        $stCache->execute();
        $stCache->close();
    }

    echo $jsonStr;
    exit;
}

if ($action === 'health_extra') {
    @ini_set('display_errors', '0');
    header('Content-Type: application/json; charset=utf-8');
    $plantMap = [
        'FRM-1' => 'tpbdb',
        'FRM-2' => 'tpbdelta',
        'FRM-3' => 'tpbfrm3',
        'PDPLB' => 'tpbplb'
    ];
    $m5EmptyAll = 0;
    $m5 = connectMySQL5Safe();
    if ($m5) {
        foreach ($plantMap as $db5) {
            $re5 = $m5->query("SELECT COUNT(*) FROM `$db5`.bc_1ab2 WHERE KLAS IS NULL OR KLAS = ''");
            if ($re5) $m5EmptyAll += (int)$re5->fetch_row()[0];
        }
        $m5->close();
    }

    $matUnitMap = [];
    $rMatU = $koneksi->query("SELECT cmp_id, KODE_BARANG, UPPER(TRIM(KODE_SATUAN)) AS u FROM bc_material WHERE KODE_SATUAN IS NOT NULL AND KODE_SATUAN != ''");
    if ($rMatU) {
        while ($ru = $rMatU->fetch_row()) {
            $matUnitMap[strtoupper(trim($ru[0])) . '|' . $ru[1]] = $ru[2];
        }
    }
    $satDiffMap = [];
    $satDiffCountByPlant = [];
    $rAb2U = $koneksi->query("SELECT DISTINCT cmp_id, KODE_BARANG, UNIT FROM bc_1ab2 WHERE TANGGAL_DAFTAR >= '2024-01-01' AND UNIT IS NOT NULL AND UNIT != ''");
    if ($rAb2U) {
        while ($ru = $rAb2U->fetch_row()) {
            $pKey = strtoupper(trim($ru[0]));
            $kKey = $pKey . '|' . $ru[1];
            $uVal = strtoupper(trim($ru[2]));
            if (isset($matUnitMap[$kKey]) && $uVal !== '' && $matUnitMap[$kKey] !== $uVal) {
                if (!isset($satDiffMap[$kKey])) {
                    $satDiffMap[$kKey] = true;
                    $satDiffCountByPlant[$pKey] = ($satDiffCountByPlant[$pKey] ?? 0) + 1;
                }
            }
        }
    }
    $satuanDiffByPlant = [];
    foreach ($satDiffCountByPlant as $pK => $cV) {
        $satuanDiffByPlant[] = ['cmp_id' => $pK, 'diff_items' => $cV];
    }

    $satCount = count($satDiffMap);
    // Perbarui snapshot cache agar buka tab berikutnya langsung lengkap tanpa hitung ulang
    $qC = $koneksi->query("SELECT payload_json FROM bc_audit_report_cache WHERE cache_key='final_audit_v1' LIMIT 1");
    if ($qC && $rc = $qC->fetch_assoc()) {
        $arr = json_decode($rc['payload_json'], true);
        if (is_array($arr)) {
            $arr['m5_empty_ab2'] = $m5EmptyAll;
            $arr['health_metrics']['satuan_diff_items']  = $satCount;
            $arr['health_metrics']['satuan_diff_plants'] = $satuanDiffByPlant;
            $upStr = json_encode($arr);
            $stUp = $koneksi->prepare("UPDATE bc_audit_report_cache SET payload_json=? WHERE cache_key='final_audit_v1'");
            if ($stUp) {
                $stUp->bind_param('s', $upStr);
                $stUp->execute();
                $stUp->close();
            }
        }
    }

    echo json_encode([
        'status'             => 'ok',
        'm5_empty_ab2'       => $m5EmptyAll,
        'satuan_diff_items'  => $satCount,
        'satuan_diff_plants' => $satuanDiffByPlant
    ]);
    exit;
}

if ($action === 'save_solve') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$isLoggedInPortal) {
        echo json_encode(['status' => 'error', 'message' => 'Unauthorized: Please login first.']);
        exit;
    }
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        echo json_encode(['status' => 'error', 'message' => 'Payload invalid']);
        exit;
    }
    $id      = (int)($input['id'] ?? 0);
    $poin    = trim($input['poin_kode'] ?? '');
    $topik   = trim($input['topik'] ?? '');
    $temuan  = trim($input['temuan'] ?? '');
    $solve   = trim($input['rencana_solve'] ?? '');
    $pic     = trim($input['pic'] ?? 'Exim / IT');
    $target  = trim($input['target_tanggal'] ?? '');
    $status  = trim($input['status'] ?? 'TERJADWAL');
    $urutan  = (int)($input['urutan'] ?? 99);
    $user    = $_SESSION['username'] ?? 'admin';

    if ($topik === '' || $solve === '') {
        echo json_encode(['status' => 'error', 'message' => 'Topik dan Rencana SOLVE wajib diisi.']);
        exit;
    }

    if ($id > 0) {
        $stmt = $koneksi->prepare("UPDATE bc_audit_solve_items SET poin_kode=?, topik=?, temuan=?, rencana_solve=?, pic=?, target_tanggal=?, status=?, urutan=?, updated_by=? WHERE id=?");
        $stmt->bind_param('sssssssisi', $poin, $topik, $temuan, $solve, $pic, $target, $status, $urutan, $user, $id);
        $ok = $stmt->execute();
        $stmt->close();
    } else {
        $stmt = $koneksi->prepare("INSERT INTO bc_audit_solve_items (poin_kode, topik, temuan, rencana_solve, pic, target_tanggal, status, urutan, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('sssssssis', $poin, $topik, $temuan, $solve, $pic, $target, $status, $urutan, $user);
        $ok = $stmt->execute();
        $stmt->close();
    }

    echo json_encode(['status' => $ok ? 'ok' : 'error']);
    exit;
}

if ($action === 'delete_solve') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$isLoggedInPortal) {
        echo json_encode(['status' => 'error', 'message' => 'Unauthorized: Please login first.']);
        exit;
    }
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) {
        $koneksi->query("DELETE FROM bc_audit_solve_items WHERE id = $id");
    }
    echo json_encode(['status' => 'ok']);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Final System Improvement &amp; Customs Audit Report (CEISA 4.0)</title>
    <script src="/assets/xlsx.full.min.js"></script>
    <style>
        :root {
            --primary: #1890ff;
            --primary-hover: #40a9ff;
            --danger: #ff4d4f;
            --warning: #faad14;
            --success: #52c41a;
            --purple: #722ed1;
            --bg-base: #f5f7fa;
            --bg-card: #ffffff;
            --text-main: #262626;
            --text-muted: #595959;
            --border-color: #d9d9d9;
            --table-hover: #f0f5ff;
            --table-head-bg: #fafafa;
        }
        [data-theme="dark"] {
            --bg-base: #141414;
            --bg-card: #1f1f1f;
            --text-main: #e8e8e8;
            --text-muted: #a6a6a6;
            --border-color: #303030;
            --table-hover: rgba(24, 144, 255, 0.12);
            --table-head-bg: #262626;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0; padding: 8px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
            font-size: 11px; background: var(--bg-base); color: var(--text-main);
        }
        .ant-card {
            background: var(--bg-card); border: 1px solid var(--border-color);
            border-radius: 3px; padding: 10px 12px;
        }
        .report-banner {
            display: flex; justify-content: space-between; align-items: flex-start;
            flex-wrap: wrap; gap: 8px; padding-bottom: 8px; margin-bottom: 8px;
            border-bottom: 2px solid var(--primary);
        }
        .report-title { font-size: 14px; font-weight: 800; margin: 0; color: var(--text-main); }
        .report-subtitle { font-size: 10.5px; color: var(--text-muted); margin-top: 2px; }
        .ant-toolbar { display: flex; gap: 5px; align-items: center; flex-wrap: wrap; }
        .ant-btn {
            display: inline-flex; align-items: center; gap: 4px; height: 24px; padding: 0 8px;
            font-size: 10.5px; font-weight: 500; border: 1px solid var(--border-color);
            border-radius: 2px; background: var(--bg-card); color: var(--text-main); cursor: pointer;
        }
        .ant-btn:hover { border-color: var(--primary); color: var(--primary); }
        .ant-btn-primary { background: var(--primary); border-color: var(--primary); color: #fff !important; }
        .ant-btn-success { background: #107c41; border-color: #107c41; color: #fff !important; }

        .kpi-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); gap: 7px; margin-bottom: 9px; }
        .kpi-card {
            background: var(--bg-base); border: 1px solid var(--border-color);
            border-radius: 3px; padding: 7px 10px; cursor: pointer; transition: .15s;
        }
        .kpi-card:hover { border-color: var(--primary); }
        .kpi-lbl { font-size: 9.5px; color: var(--text-muted); font-weight: 600; text-transform: uppercase; }
        .kpi-num { font-size: 16px; font-weight: 800; margin: 2px 0; }
        .kpi-sub { font-size: 9.5px; color: var(--text-muted); }

        .main-tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--border-color); margin-bottom: 8px; flex-wrap: wrap; }
        .tab-btn {
            padding: 6px 11px; font-size: 11px; font-weight: 600; cursor: pointer;
            border: 1px solid transparent; border-bottom: none; border-radius: 3px 3px 0 0;
            background: transparent; color: var(--text-muted); display: inline-flex; align-items: center; gap: 5px;
        }
        .tab-btn.active {
            background: var(--bg-card); color: var(--primary);
            border-color: var(--border-color); margin-bottom: -1px; padding-bottom: 7px;
        }

        .section-box { margin-bottom: 14px; }
        .section-box.hidden-tab { display: none; }
        body.print-all-mode .section-box.hidden-tab { display: block !important; page-break-inside: avoid; margin-top: 14px; }

        .section-hdr {
            font-size: 12px; font-weight: 700; padding: 5px 8px;
            background: var(--bg-base); border-left: 3px solid var(--primary);
            margin-bottom: 6px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;
        }
        .filter-bar {
            display: flex; gap: 7px; align-items: center; flex-wrap: wrap;
            margin-bottom: 6px; padding: 5px 7px; background: var(--bg-base);
            border: 1px solid var(--border-color); border-radius: 2px;
        }
        .form-control {
            height: 23px; padding: 1px 6px; font-size: 10.5px;
            border: 1px solid var(--border-color); border-radius: 2px;
            background: var(--bg-card); color: var(--text-main); outline: none;
        }
        .table-wrap {
            max-height: 450px; overflow-y: auto; overflow-x: auto;
            border: 1px solid var(--border-color); border-radius: 2px;
        }
        .ant-table {
            width: 100%; border-collapse: collapse; font-size: 10.5px;
            table-layout: auto;
        }
        .ant-table th {
            position: sticky; top: 0; background: var(--table-head-bg);
            border-bottom: 1.5px solid var(--border-color); border-right: 1px solid var(--border-color);
            padding: 6px 7px; font-weight: 700; text-align: left; z-index: 2;
            white-space: normal; word-break: break-word; line-height: 1.3;
        }
        .ant-table td {
            padding: 6px 7px; border-bottom: 1px solid var(--border-color);
            border-right: 1px solid var(--border-color); vertical-align: top;
            white-space: normal; word-break: break-word; overflow-wrap: anywhere;
            line-height: 1.45;
        }
        .ant-table td.nowrap-cell, .ant-table th.nowrap-cell {
            white-space: nowrap; word-break: normal; overflow-wrap: normal;
        }
        .ant-table tbody tr:hover td { background: var(--table-hover); }

        .ant-tag {
            display: inline-block; padding: 1.5px 6px; font-size: 9.5px; font-weight: 600;
            border-radius: 2px; border: 1px solid transparent;
            white-space: normal; word-break: break-word; overflow-wrap: anywhere;
            line-height: 1.35; max-width: 100%; vertical-align: middle;
        }
        .ant-tag-blue { background: rgba(24,144,255,0.12); color: #096dd9; border-color: rgba(24,144,255,0.3); }
        .ant-tag-green { background: rgba(82,196,26,0.12); color: #389e0d; border-color: rgba(82,196,26,0.3); }
        .ant-tag-red { background: rgba(255,77,79,0.12); color: #cf1322; border-color: rgba(255,77,79,0.3); }
        .ant-tag-gold { background: rgba(250,173,20,0.12); color: #d48806; border-color: rgba(250,173,20,0.3); }
        .ant-tag-purple { background: rgba(114,46,209,0.12); color: #531dab; border-color: rgba(114,46,209,0.3); }
        [data-theme="dark"] .ant-tag-blue { color: #69c0ff; }
        [data-theme="dark"] .ant-tag-green { color: #95de64; }
        [data-theme="dark"] .ant-tag-red { color: #ff7875; }
        [data-theme="dark"] .ant-tag-gold { color: #ffd666; }

        .code-pill-list { display: flex; flex-wrap: wrap; gap: 3px; }
        .code-pill-item {
            display: inline-block; padding: 1px 5px; font-size: 9.5px; font-family: monospace;
            background: rgba(250,173,20,0.12); color: #ad6800; border: 1px solid rgba(250,173,20,0.35);
            border-radius: 2px; word-break: break-all;
        }
        [data-theme="dark"] .code-pill-item { color: #ffd666; }

        .pager { display: flex; justify-content: space-between; align-items: center; margin-top: 6px; font-size: 10px; color: var(--text-muted); }
        .print-only { display: none; }
        .print-kop {
            border-bottom: 2.5px double #111; padding-bottom: 8px; margin-bottom: 10px;
        }
        .print-kop-top { display: flex; justify-content: space-between; align-items: flex-end; gap: 12px; }
        .print-kop-company { font-size: 15pt; font-weight: 800; letter-spacing: 0.4px; color: #0f172a; margin: 0; }
        .print-kop-sub { font-size: 8.5pt; color: #475569; margin-top: 2px; }
        .print-kop-meta {
            margin-top: 8px; display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px;
            background: #f8fafc; border: 1px solid #cbd5e1; padding: 6px 8px; font-size: 8.5pt;
        }
        .print-sign-grid { display: none; margin-top: 28px; grid-template-columns: repeat(3, 1fr); gap: 24px; text-align: center; font-size: 9pt; }
        .print-sign-line { margin-top: 52px; border-top: 1px solid #333; padding-top: 4px; font-weight: 700; display: inline-block; min-width: 170px; }

        .modal-backdrop {
            display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.55);
            z-index: 9999; align-items: center; justify-content: center; padding: 14px;
        }
        .modal-backdrop.open { display: flex; }
        .modal-box {
            background: var(--bg-card); color: var(--text-main); border: 1px solid var(--border-color);
            border-radius: 4px; width: 100%; max-width: 600px; overflow: hidden;
        }
        .modal-head { padding: 8px 12px; border-bottom: 1px solid var(--border-color); font-weight: 700; display: flex; justify-content: space-between; align-items: center; }
        .modal-body { padding: 10px 12px; display: flex; flex-direction: column; gap: 7px; }
        .form-row label { display: block; font-size: 10px; font-weight: 600; margin-bottom: 2px; color: var(--text-muted); }
        .form-row input, .form-row textarea, .form-row select {
            width: 100%; padding: 5px 7px; font-size: 11px; border: 1px solid var(--border-color);
            border-radius: 2px; background: var(--bg-card); color: var(--text-main); font-family: inherit;
        }

        /* PURE-CSS ANIMATED LOADER */
        @keyframes afr-spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }
        @keyframes afr-sweep {
            0% { transform: translateX(-100%); }
            50% { transform: translateX(60%); }
            100% { transform: translateX(220%); }
        }
        .afr-loader-box {
            display: none; align-items: center; gap: 12px;
            background: rgba(24, 144, 255, 0.08); border: 1px solid rgba(24, 144, 255, 0.35);
            border-radius: 3px; padding: 10px 14px; margin-bottom: 9px;
        }
        .afr-loader-box.active { display: flex; }
        .afr-spinner {
            width: 22px; height: 22px; flex-shrink: 0;
            border: 3px solid rgba(24, 144, 255, 0.22);
            border-top-color: var(--primary);
            border-radius: 50%;
            animation: afr-spin 0.75s linear infinite;
        }
        .afr-spinner-sm {
            display: inline-block; width: 10px; height: 10px; vertical-align: middle; margin-right: 4px;
            border: 2px solid rgba(24, 144, 255, 0.25); border-top-color: currentColor;
            border-radius: 50%; animation: afr-spin 0.7s linear infinite;
        }
        .afr-progress-track {
            width: 100%; height: 4px; background: rgba(24, 144, 255, 0.16);
            border-radius: 99px; overflow: hidden; margin-top: 5px;
        }
        .afr-progress-bar {
            width: 45%; height: 100%;
            background: linear-gradient(90deg, #1890ff, #40a9ff, #1890ff);
            border-radius: 99px;
            animation: afr-sweep 1.3s ease-in-out infinite;
        }

        @page {
            size: A4 landscape;
            margin: 11mm 11mm 13mm 11mm;
        }
        @media print {
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
            html, body { background: #ffffff !important; color: #111111 !important; padding: 0 !important; margin: 0 !important; font-size: 8.5pt !important; }
            .no-print, .screen-only-banner { display: none !important; }
            .print-only { display: block !important; }
            .ant-card { border: none !important; padding: 0 !important; background: #ffffff !important; }
            .kpi-row { grid-template-columns: repeat(4, 1fr) !important; gap: 8px !important; margin-bottom: 10px !important; page-break-inside: avoid; }
            .kpi-card { background: #f8fafc !important; border: 1px solid #94a3b8 !important; padding: 6px 8px !important; }
            .kpi-num { font-size: 13pt !important; color: #0f172a !important; }
            .section-hdr {
                background: #eef2f7 !important; color: #0f172a !important;
                border-left: 4px solid #1e40af !important; padding: 5px 8px !important;
                font-size: 9.5pt !important; margin-top: 8px !important; page-break-after: avoid;
            }
            .table-wrap { max-height: none !important; overflow: visible !important; border: none !important; }
            .ant-table { width: 100% !important; font-size: 8pt !important; }
            .ant-table thead { display: table-header-group; }
            .ant-table tr { page-break-inside: avoid; break-inside: avoid; }
            .ant-table th {
                position: static !important; background: #e2e8f0 !important; color: #0f172a !important;
                border: 1px solid #64748b !important; padding: 5px 6px !important; font-size: 8pt !important;
            }
            .ant-table td {
                border: 1px solid #94a3b8 !important; padding: 5px 6px !important;
                font-size: 8pt !important; color: #111111 !important; line-height: 1.38 !important;
                white-space: normal !important; word-break: break-word !important; overflow-wrap: anywhere !important;
            }
            .ant-tag {
                border: 1px solid #94a3b8 !important; font-size: 7.5pt !important;
                padding: 1px 4px !important; color: #111 !important; background: #f1f5f9 !important;
            }
            .ant-tag-green { background: #dcfce7 !important; border-color: #16a34a !important; color: #166534 !important; }
            .ant-tag-gold { background: #fef9c3 !important; border-color: #ca8a04 !important; color: #854d0e !important; }
            .ant-tag-red { background: #fee2e2 !important; border-color: #dc2626 !important; color: #991b1b !important; }
            .ant-tag-blue { background: #dbeafe !important; border-color: #2563eb !important; color: #1e40af !important; }
            .ant-tag-purple { background: #f3e8ff !important; border-color: #9333ea !important; color: #6b21a8 !important; }
            body.print-exec-mode #sec-aju,
            body.print-exec-mode #sec-klas,
            body.print-exec-mode #sec-harm { display: block !important; page-break-inside: auto; margin-top: 10px; }
            body.print-exec-mode .exec-hide-detail { display: none !important; }
            .print-sign-grid { display: grid !important; page-break-inside: avoid; }
        }
    </style>
</head>
<body>

<div class="ant-card">
    <!-- OFFICIAL PRINT LETTERHEAD (PRINT / PDF ONLY) -->
    <div class="print-only print-kop">
        <div class="print-kop-top">
            <div>
                <h2 class="print-kop-company">PT FRAMAS INDONESIA</h2>
                <div class="print-kop-sub">MM2100 Industrial Estate (Plant 1 &amp; PDPLB) &bull; Delta Silicon 5 (Plant 2) &bull; Delta Silicon 6 (Plant 3)</div>
                <div class="print-kop-sub" style="font-weight:700; color:#1e40af; margin-top:3px;" data-i18n="kop_doc_title">FINAL IT INVENTORY AUDIT, CEISA 4.0 RECONCILIATION &amp; REMEDIATION REPORT</div>
            </div>
            <div style="text-align:right; font-size:8pt; color:#334155;">
                <div><b data-i18n="kop_doc_no">Document No.:</b> AUDIT-BC-CEISA4/<?= date('Ymd') ?></div>
                <div><b data-i18n="kop_print_dt">Print Date:</b> <span id="lblPrintDate"><?= date('Y-m-d H:i') ?></span></div>
                <div><b data-i18n="kop_class">Classification:</b> <span data-i18n="kop_class_val">OFFICIAL (BOD &amp; CUSTOMS OFFICE)</span></div>
            </div>
        </div>
        <div class="print-kop-meta">
            <div><b data-i18n="kop_to_lbl">Addressed To:</b><br><span data-i18n="kop_to_val">Board of Directors (BOD) &amp; Indonesian Customs (KPPBC)</span></div>
            <div><b data-i18n="kop_scope_lbl">Entity Scope:</b><br>FRM-1 (tpbdb), FRM-2 (tpbdelta), FRM-3 (tpbfrm3), PDPLB (tpbplb)</div>
            <div><b data-i18n="kop_basis_lbl">Reconciliation Basis:</b><br><span data-i18n="kop_basis_val">Legacy MySQL 5 vs Consolidated MySQL 8 (framasbc)</span></div>
        </div>
    </div>

    <div class="report-banner screen-only-banner">
        <div>
            <h1 class="report-title">
                &#128737; <span data-i18n="rpt_title">FINAL SYSTEM IMPROVEMENT &amp; CUSTOMS AUDIT REPORT (CEISA 4.0)</span>
            </h1>
            <div class="report-subtitle">
                <span data-i18n="rpt_sub">PT Framas Indonesia (FRM-1, FRM-2, FRM-3, PDPLB) &bull; Official Report for BOD &amp; Indonesian Customs &bull; Legacy MySQL 5 vs Current MySQL 8 (framasbc)</span>
                <span id="lblGenTime" style="margin-left:8px; font-weight:600;"></span>
            </div>
        </div>
        <div class="ant-toolbar no-print">
            <button type="button" class="ant-btn" onclick="switchLang()" id="btnLang">
                &#127760; <span id="lblLang">EN &rarr; ID</span>
            </button>
            <button type="button" class="ant-btn" onclick="toggleTheme()">
                &#9680; <span data-i18n="btn_theme">Theme</span>
            </button>
            <button type="button" class="ant-btn" onclick="exportAllExcel()">
                &#128202; <span data-i18n="btn_excel">Export Full Excel</span>
            </button>
            <button type="button" class="ant-btn" onclick="printActiveTab()" title="Print active tab only">
                &#128424; <span data-i18n="btn_print_tab">Print Active Tab</span>
            </button>
            <button type="button" class="ant-btn ant-btn-primary" onclick="printFullReport()" title="Print Executive Summary for BOD & Customs">
                &#128196; <span data-i18n="btn_print_all">Print BOD / Customs Report</span>
            </button>
            <button type="button" class="ant-btn" id="btnReloadRpt" onclick="loadReport(true)">
                &#x21BB; <span data-i18n="btn_refresh">Reload (Fresh)</span>
            </button>
        </div>
    </div>

    <!-- REAL-TIME PROGRESS LOADER -->
    <div id="auditLoaderBox" class="afr-loader-box no-print active">
        <div class="afr-spinner"></div>
        <div style="flex:1; min-width:0;">
            <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap;">
                <span style="font-weight:700; font-size:11.5px; color:var(--primary);" id="lblLoaderTitle">Comparing Legacy MySQL 5 (:3306) vs Consolidated MySQL 8 framasbc (:3307)...</span>
                <span style="font-size:10.5px; font-weight:700; font-family:monospace; color:var(--text-main);" id="lblLoaderTimer">0.0s</span>
            </div>
            <div style="font-size:10px; color:var(--text-muted); margin-top:2px;" id="lblLoaderSub" data-i18n="loader_sub">Fetching newly added AJUs, KLAS remediation logs, and item code harmonize merges. Please wait...</div>
            <div class="afr-progress-track"><div class="afr-progress-bar"></div></div>
        </div>
    </div>

    <div id="m5WarnBanner" style="display:none; background:rgba(250,173,20,0.15); border:1px solid #faad14; padding:5px 9px; margin-bottom:8px; border-radius:2px;">
        &#9888; <span data-i18n="m5_warn"><b>Notice:</b> Connection to Legacy MySQL 5 (127.0.0.1:3306) is unavailable. Displaying remediation logs stored in MySQL 8.</span>
    </div>

    <!-- EXECUTIVE KPI CARDS -->
    <div class="kpi-row">
        <div class="kpi-card" onclick="switchTab('aju')">
            <div class="kpi-lbl" data-i18n="kpi_aju_lbl">New AJUs Added (vs MySQL 5)</div>
            <div class="kpi-num" style="color:var(--primary);" id="kpiNewAjus">-</div>
            <div class="kpi-sub" id="kpiNewAjusSub" data-i18n="kpi_loading">Comparing MySQL 5 vs MySQL 8...</div>
        </div>
        <div class="kpi-card" onclick="switchTab('klas')">
            <div class="kpi-lbl" data-i18n="kpi_klas_lbl">Item KLAS Fixes</div>
            <div class="kpi-num" style="color:var(--success);" id="kpiKlasCnt">-</div>
            <div class="kpi-sub" id="kpiKlasSub" data-i18n="kpi_klas_sub">Correction logs &amp; MySQL 5 diffs</div>
        </div>
        <div class="kpi-card" onclick="switchTab('harm')">
            <div class="kpi-lbl" data-i18n="kpi_harm_lbl">Harmonized / Merged Codes</div>
            <div class="kpi-num" style="color:var(--purple);" id="kpiHarmCnt">-</div>
            <div class="kpi-sub" id="kpiHarmSub" data-i18n="kpi_harm_sub">Synchronized rows</div>
        </div>
        <div class="kpi-card" onclick="switchTab('solve')">
            <div class="kpi-lbl" data-i18n="kpi_solve_lbl">Customs Findings &amp; SOLVE Plan</div>
            <div class="kpi-num" style="color:#d48806;" id="kpiSolveCnt">-</div>
            <div class="kpi-sub" data-i18n="kpi_solve_sub">~95% Completed (Items a–k)</div>
        </div>
    </div>

    <!-- MAIN TABS -->
    <div class="main-tabs no-print">
        <button type="button" class="tab-btn active" id="tabBtn-solve" onclick="switchTab('solve')">
            &#128203; <span data-i18n="tab_solve">1. Customs Findings SOLVE Matrix (BOD)</span>
        </button>
        <button type="button" class="tab-btn" id="tabBtn-aju" onclick="switchTab('aju')">
            &#128196; <span data-i18n="tab_aju">2. New AJUs vs MySQL 5</span> (<span id="cntTabAju">0</span>)
        </button>
        <button type="button" class="tab-btn" id="tabBtn-klas" onclick="switchTab('klas')">
            &#127991; <span data-i18n="tab_klas">3. Item KLAS Corrections</span> (<span id="cntTabKlas">0</span>)
        </button>
        <button type="button" class="tab-btn" id="tabBtn-harm" onclick="switchTab('harm')">
            &#128279; <span data-i18n="tab_harm">4. Code Harmonize Merges</span> (<span id="cntTabHarm">0</span>)
        </button>
    </div>

    <!-- SECTION 1: CUSTOMS FINDINGS SOLVE MATRIX -->
    <div class="section-box" id="sec-solve">
        <div class="section-hdr">
            <span>&#9878; <span data-i18n="sec_solve_hdr">CUSTOMS FINDINGS MATRIX, SYSTEM HEALTH ANALYSIS &amp; REMEDIATION PLAN (SOLVE)</span></span>
            <?php if (!$isReadOnlyMode): ?>
            <button type="button" class="ant-btn ant-btn-primary no-print" onclick="openSolveModal(null)">
                + <span data-i18n="btn_add_solve">Add SOLVE Item</span>
            </button>
            <?php endif; ?>
        </div>

        <div id="solveProgressSummary" style="background:var(--bg-base); border:1px solid var(--border-color); border-radius:3px; padding:7px 10px; margin-bottom:7px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:6px; margin-bottom:5px;">
                <span style="font-weight:700; font-size:11px;" id="lblOverallProgress" data-i18n="progress_title">Current IT Inventory Improvement Progress: ~95% Completed</span>
                <div style="display:flex; gap:5px; flex-wrap:wrap;" id="lblStatusCounts"></div>
            </div>
            <div style="width:100%; height:7px; background:rgba(0,0,0,0.08); border-radius:99px; overflow:hidden;">
                <div id="solveProgressBarFill" style="width:95%; height:100%; background:linear-gradient(90deg, #52c41a, #1890ff); border-radius:99px;"></div>
            </div>
        </div>

        <div id="healthSummaryStrip" style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:7px; font-size:10px;"></div>

        <div class="table-wrap" style="max-height:none;">
            <table class="ant-table">
                <thead>
                    <tr>
                        <th style="width:74px;" data-i18n="col_poin">Item</th>
                        <th style="width:185px;" data-i18n="col_topic">Finding Topic / Area</th>
                        <th data-i18n="col_finding">Condition / System Analysis</th>
                        <th data-i18n="col_action">Action Plan / Resolution (SOLVE)</th>
                        <th style="width:110px;">PIC</th>
                        <th style="width:120px;" data-i18n="col_target">Target / Timeline</th>
                        <th style="width:125px;">Status</th>
                        <?php if (!$isReadOnlyMode): ?>
                        <th class="no-print" style="width:70px;" data-i18n="col_act">Action</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody id="solveBody"></tbody>
            </table>
        </div>

        <!-- FUTURE PLAN (URGENT) — BOD APPROVAL REQUEST -->
        <div id="futurePlanBox" style="margin-top:10px; border:1.5px solid #d48806; border-left:5px solid #fa8c16; background:rgba(250, 173, 20, 0.08); border-radius:3px; padding:10px 13px; page-break-inside:avoid; break-inside:avoid;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:6px; margin-bottom:6px; border-bottom:1px solid rgba(212, 136, 6, 0.3); padding-bottom:5px;">
                <span style="font-size:12px; font-weight:800; color:#ad4e00;" data-i18n="fp_title">&#9888; FUTURE PLAN (URGENT) &mdash; BOD APPROVAL REQUEST FOR INTERIM CUSTOMS COMPLIANCE RULE</span>
                <span class="ant-tag ant-tag-red" data-i18n="fp_badge">URGENT &bull; BOD DECISION REQUIRED</span>
            </div>
            <div style="font-size:10.5px; line-height:1.55;" data-i18n="fp_body">
                <p style="margin:0 0 6px 0;"><b>1. Background &amp; Technical Constraint (WINLINE ERP):</b> To fulfill mandatory Indonesian Customs (<i>Bea Cukai</i>) IT Inventory audit obligations, full development and modification inside <b>WINLINE ERP</b> requires an extended timeline (<b>long-term target</b>) and cannot be completed immediately. Furthermore, there is no guarantee that WINLINE's native development output will fully conform to the strict regulatory reporting format required by Indonesian Customs.</p>
                <p style="margin:0 0 5px 0;"><b>2. BOD Approval Request (Interim Operational Rule):</b> Management / <b>Board of Directors (BOD)</b> is respectfully requested to approve and enforce an operational rule utilizing this <b>Integrated Customs System (CEISA 4.0 IT Inventory)</b> to manage mandatory customs movement processes that are currently unsupported in WINLINE, specifically:</p>
                <ul style="margin:0 0 6px 18px; padding:0;">
                    <li><b>Operational movement &amp; tracking of SCRAP, MOLD, MACHINES, and SPARE PARTS AUTOMATION</b>, which are currently <b>not yet available in WINLINE ERP</b>.</li>
                </ul>
                <p style="margin:0;"><b>3. Long-Term Full Integration Roadmap:</b> Once all required modules and Customs-compliant reporting formats are fully built, tested, and verified ready inside <b>WINLINE ERP</b>, operations will transition to <b>full end-to-end integration directly from WINLINE</b>.</p>
            </div>
        </div>
    </div>

    <!-- SECTION 2: NEW AJUS (MYSQL 5 VS MYSQL 8) -->
    <div class="section-box hidden-tab" id="sec-aju">
        <div class="section-hdr">
            <span>&#128451; <span data-i18n="sec_aju_hdr">AJU RECONCILIATION: LEGACY (MySQL 5) vs CURRENT (MySQL 8 framasbc)</span></span>
        </div>

        <table class="ant-table" style="margin-bottom:8px;">
            <thead>
                <tr>
                    <th>Plant</th>
                    <th data-i18n="col_entity">Entity / Plant Location</th>
                    <th data-i18n="col_db5">Legacy MySQL 5 DB</th>
                    <th data-i18n="col_m5_aju">AJUs (MySQL 5)</th>
                    <th data-i18n="col_m5_rows">Rows (MySQL 5)</th>
                    <th data-i18n="col_m8_aju">AJUs (MySQL 8)</th>
                    <th data-i18n="col_m8_rows">Rows (MySQL 8)</th>
                    <th style="color:var(--primary);" data-i18n="col_new_aju">+ New AJUs Added</th>
                    <th data-i18n="col_new_rows">+ New Rows</th>
                    <th data-i18n="col_miss_m8">Missing in M8</th>
                </tr>
            </thead>
            <tbody id="ajuSummaryBody"></tbody>
        </table>

        <div class="filter-bar no-print">
            <label data-i18n="lbl_filter">Filter:</label>
            <select class="form-control" id="fltAjuPlant" onchange="renderAjuTable(1)">
                <option value="" data-i18n-opt="opt_all_plants">All Plants</option>
                <option value="FRM-1">FRM-1</option><option value="FRM-2">FRM-2</option>
                <option value="FRM-3">FRM-3</option><option value="PDPLB">PDPLB</option>
            </select>
            <select class="form-control" id="fltAjuPeriod" onchange="renderAjuTable(1)">
                <option value="" data-i18n-opt="opt_all_periods">All (Latest &amp; Historical)</option>
                <option value="today" data-i18n-opt="opt_today_pulls">Latest Pulls (<?= htmlspecialchars($todayDate) ?>)</option>
                <option value="earlier" data-i18n-opt="opt_earlier_pulls">Earlier Follow-Up Pulls</option>
            </select>
            <input type="text" class="form-control" id="txtAjuSearch" style="width:240px;" placeholder="Search AJU No., BC, Reg No., Partner..." oninput="renderAjuTable(1)">
        </div>

        <div class="table-wrap exec-hide-detail">
            <table class="ant-table">
                <thead>
                    <tr>
                        <th style="width:36px;">#</th><th style="width:65px;">Plant</th><th style="width:90px;">Status</th>
                        <th style="width:185px;" data-i18n="col_aju_no">AJU Number</th><th style="width:55px;">BC</th><th style="width:40px;">AB</th>
                        <th style="width:120px;" data-i18n="col_reg_no">Reg No. / Date</th><th data-i18n="col_partner">Partner (NAMA_BS)</th>
                        <th style="width:95px;" data-i18n="col_rows_qty">Rows / Qty</th><th style="width:130px;" data-i18n="col_crt_dt">CRT_DT / Posted Time</th>
                    </tr>
                </thead>
                <tbody id="newAjuBody"></tbody>
            </table>
        </div>
        <div class="pager no-print" id="ajuPager"></div>
    </div>

    <!-- SECTION 3: KLAS CORRECTIONS -->
    <div class="section-box hidden-tab" id="sec-klas">
        <div class="section-hdr">
            <span>&#127991; <span data-i18n="sec_klas_hdr">ITEM CLASSIFICATION (KLAS) REMEDIATION &mdash; AUDIT LOG &amp; MySQL 5 DIFF</span></span>
            <span id="lblAb2KlasImprovement" class="ant-tag ant-tag-green"></span>
        </div>

        <div class="print-only" id="printKlasSummaryBox" style="margin-bottom:6px; font-size:8.5pt; border:1px solid #94a3b8; padding:6px 8px; background:#f8fafc;"></div>

        <div class="filter-bar no-print">
            <select class="form-control" id="selKlasMode" onchange="renderKlasTable(1)">
                <option value="log" data-i18n-opt="opt_klas_log">KLAS Correction History (bc_klas_log - Applied)</option>
                <option value="m5diff" data-i18n-opt="opt_klas_diff">Master KLAS Comparison: MySQL 5 vs MySQL 8 (bc_material)</option>
            </select>
            <select class="form-control" id="fltKlasPlant" onchange="renderKlasTable(1)">
                <option value="" data-i18n-opt="opt_all_plants">All Plants</option>
                <option value="FRM-1">FRM-1</option><option value="FRM-2">FRM-2</option>
                <option value="FRM-3">FRM-3</option><option value="PDPLB">PDPLB</option>
            </select>
            <input type="text" class="form-control" id="txtKlasSearch" style="width:240px;" placeholder="Search Item Code, Description, Old/New KLAS..." oninput="renderKlasTable(1)">
        </div>

        <div class="table-wrap exec-hide-detail">
            <table class="ant-table">
                <thead id="klasHead"></thead>
                <tbody id="klasBody"></tbody>
            </table>
        </div>
        <div class="pager no-print" id="klasPager"></div>
    </div>

    <!-- SECTION 4: MERGE HARMONIZE -->
    <div class="section-box hidden-tab" id="sec-harm">
        <div class="section-hdr">
            <span>&#128279; <span data-i18n="sec_harm_hdr">DUPLICATE ITEM CODE MERGE / HARMONIZATION LOG (bc_code_harmonize_log)</span></span>
        </div>

        <div class="print-only" id="printHarmSummaryBox" style="margin-bottom:6px; font-size:8.5pt; border:1px solid #94a3b8; padding:6px 8px; background:#f8fafc;"></div>

        <div class="filter-bar no-print">
            <select class="form-control" id="fltHarmPlant" onchange="renderHarmTable(1)">
                <option value="" data-i18n-opt="opt_all_plants">All Plants</option>
                <option value="FRM-1">FRM-1</option><option value="FRM-2">FRM-2</option>
                <option value="FRM-3">FRM-3</option><option value="PDPLB">PDPLB</option>
            </select>
            <input type="text" class="form-control" id="txtHarmSearch" style="width:250px;" placeholder="Search Target Code, Old Codes, Description..." oninput="renderHarmTable(1)">
        </div>

        <div class="table-wrap exec-hide-detail">
            <table class="ant-table">
                <thead>
                    <tr>
                        <th style="width:36px;">#</th><th style="width:65px;">Plant</th>
                        <th style="width:230px;" data-i18n="col_old_codes">Merged Old Codes</th><th style="width:155px;" data-i18n="col_target_code">&rarr; Final Target Code</th>
                        <th data-i18n="col_desc">Item Description</th><th style="width:140px;" data-i18n="col_aff_tbl">Affected Tables</th>
                        <th style="width:75px;" data-i18n="col_rows_upd">Rows Updated</th><th style="width:125px;" data-i18n="col_user_dt">By / Date</th>
                    </tr>
                </thead>
                <tbody id="harmBody"></tbody>
            </table>
        </div>
        <div class="pager no-print" id="harmPager"></div>
    </div>

    <!-- PRINT SIGNATURES -->
    <div class="print-sign-grid">
        <div><div>Bekasi, <?= date('F d, Y') ?><br><span data-i18n="sig_prep">Prepared By,</span></div><div class="print-sign-line">EXIM &amp; IT Compliance</div></div>
        <div><div><br><span data-i18n="sig_rev">Reviewed / Approved By,</span></div><div class="print-sign-line">General Manager / BOD</div></div>
        <div><div><br><span data-i18n="sig_ver">Verified / Received By,</span></div><div class="print-sign-line" data-i18n="sig_customs">Customs Officer (Bea Cukai)</div></div>
    </div>
</div>

<!-- MODAL ADD / EDIT SOLVE ITEM -->
<div class="modal-backdrop" id="modalSolve" onclick="if(event.target===this) closeSolveModal()">
    <div class="modal-box">
        <div class="modal-head">
            <span id="mdlSolveTitle" data-i18n="mdl_title">Add / Edit Customs Finding Resolution (SOLVE)</span>
            <button type="button" class="ant-btn" onclick="closeSolveModal()">&times;</button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="solId">
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
                <div class="form-row"><label data-i18n="mdl_poin">Item Code / Point</label><input type="text" id="solPoin" placeholder="e.g.: Item (l)"></div>
                <div class="form-row"><label data-i18n="mdl_order">Sort Order</label><input type="number" id="solUrut" value="12"></div>
            </div>
            <div class="form-row"><label data-i18n="mdl_topic">Finding Topic / Area</label><input type="text" id="solTopik" placeholder="e.g.: WIP Position Menu"></div>
            <div class="form-row"><label data-i18n="mdl_cond">Condition / Finding Details</label><textarea id="solTemuan" rows="2"></textarea></div>
            <div class="form-row"><label data-i18n="mdl_action">Action Plan / Resolution (SOLVE)</label><textarea id="solRencana" rows="3"></textarea></div>
            <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:8px;">
                <div class="form-row"><label>PIC</label><input type="text" id="solPic" placeholder="IT / EXIM"></div>
                <div class="form-row"><label data-i18n="mdl_target">Target / Timeline</label><input type="text" id="solTarget" placeholder="Due This Week (Dec 2026)"></div>
                <div class="form-row"><label>Status</label>
                    <select id="solStatus">
                        <option value="SOLVED">SOLVED</option>
                        <option value="SOLVED (NEW DUPLICATE CASE)">SOLVED (NEW DUPLICATE CASE)</option>
                        <option value="IN PROGRESS (DUE THIS WEEK)">IN PROGRESS (DUE THIS WEEK)</option>
                        <option value="CLARIFICATION">CLARIFICATION</option>
                        <option value="SCHEDULED">SCHEDULED</option>
                    </select>
                </div>
            </div>
            <div style="display:flex; justify-content:flex-end; gap:6px; margin-top:4px;">
                <button type="button" class="ant-btn" onclick="closeSolveModal()" data-i18n="btn_cancel">Cancel</button>
                <button type="button" class="ant-btn ant-btn-primary" onclick="saveSolveItem()" data-i18n="btn_save">Save</button>
            </div>
        </div>
    </div>
</div>

<script>
const IS_READONLY = <?= $isReadOnlyMode ? 'true' : 'false' ?>;
let rpt = null;
let curTab = 'solve';
let curLang = localStorage.getItem('framas_lang_audit') || 'en';
const PAGE_SIZE = 100;

const I18N = {
    en: {
        rpt_title: 'FINAL SYSTEM IMPROVEMENT & CUSTOMS AUDIT REPORT (CEISA 4.0)',
        rpt_sub: 'PT Framas Indonesia (FRM-1, FRM-2, FRM-3, PDPLB) \u2022 Official Report for BOD & Indonesian Customs \u2022 Legacy MySQL 5 vs Current MySQL 8 (framasbc)',
        kop_doc_title: 'FINAL IT INVENTORY AUDIT, CEISA 4.0 RECONCILIATION & REMEDIATION REPORT',
        kop_doc_no: 'Document No.:', kop_print_dt: 'Print Date:', kop_class: 'Classification:', kop_class_val: 'OFFICIAL (BOD & CUSTOMS OFFICE)',
        kop_to_lbl: 'Addressed To:', kop_to_val: 'Board of Directors (BOD) & Indonesian Customs (KPPBC)',
        kop_scope_lbl: 'Entity Scope:', kop_basis_lbl: 'Reconciliation Basis:', kop_basis_val: 'Legacy MySQL 5 vs Consolidated MySQL 8 (framasbc)',
        btn_theme: 'Theme', btn_excel: 'Export Full Excel', btn_print_tab: 'Print Active Tab', btn_print_all: 'Print BOD / Customs Report', btn_refresh: 'Reload (Fresh)',
        loader_sub: 'Fetching newly added AJUs, KLAS remediation logs, and item code harmonize merges. Please wait...',
        m5_warn: '<b>Notice:</b> Connection to Legacy MySQL 5 (127.0.0.1:3306) is unavailable. Displaying remediation logs stored in MySQL 8.',
        kpi_aju_lbl: 'New AJUs Added (vs MySQL 5)', kpi_klas_lbl: 'Item KLAS Fixes',
        kpi_harm_lbl: 'Harmonized / Merged Codes', kpi_solve_lbl: 'Customs Findings & SOLVE Plan',
        kpi_loading: 'Comparing MySQL 5 vs MySQL 8...', kpi_klas_sub: 'Correction logs & MySQL 5 diffs',
        kpi_harm_sub: 'Synchronized rows', kpi_solve_sub: '~95% Completed (Items a\u2013k)',
        tab_solve: '1. Customs Findings SOLVE Matrix (BOD)', tab_aju: '2. New AJUs vs MySQL 5',
        tab_klas: '3. Item KLAS Corrections', tab_harm: '4. Code Harmonize Merges',
        sec_solve_hdr: 'CUSTOMS FINDINGS MATRIX, SYSTEM HEALTH ANALYSIS & REMEDIATION PLAN (SOLVE)',
        sec_aju_hdr: 'AJU RECONCILIATION: LEGACY (MySQL 5) vs CURRENT (MySQL 8 framasbc)',
        sec_klas_hdr: 'ITEM CLASSIFICATION (KLAS) REMEDIATION \u2014 AUDIT LOG & MySQL 5 DIFF',
        sec_harm_hdr: 'DUPLICATE ITEM CODE MERGE / HARMONIZATION LOG (bc_code_harmonize_log)',
        progress_title: 'Current IT Inventory Improvement Progress: ~95% Completed',
        btn_add_solve: 'Add SOLVE Item', col_poin: 'Item', col_topic: 'Finding Topic / Area',
        col_finding: 'Condition / System Analysis', col_action: 'Action Plan / Resolution (SOLVE)',
        col_target: 'Target / Timeline', col_act: 'Action', lbl_filter: 'Filter:',
        col_entity: 'Entity / Plant Location', col_db5: 'Legacy MySQL 5 DB',
        col_m5_aju: 'AJUs (MySQL 5)', col_m5_rows: 'Rows (MySQL 5)',
        col_m8_aju: 'AJUs (MySQL 8)', col_m8_rows: 'Rows (MySQL 8)',
        col_new_aju: '+ New AJUs Added', col_new_rows: '+ New Rows', col_miss_m8: 'Missing in M8',
        col_aju_no: 'AJU Number', col_reg_no: 'Reg No. / Date', col_partner: 'Partner (NAMA_BS)',
        col_rows_qty: 'Rows / Qty', col_crt_dt: 'CRT_DT / Posted Time',
        col_old_codes: 'Merged Old Codes', col_target_code: '\u2192 Final Target Code',
        col_desc: 'Item Description', col_aff_tbl: 'Affected Tables', col_rows_upd: 'Rows Updated', col_user_dt: 'By / Date',
        opt_all_plants: 'All Plants', opt_all_periods: 'All (Latest & Historical)',
        opt_today_pulls: 'Latest Pulls (<?= htmlspecialchars($todayDate) ?>)', opt_earlier_pulls: 'Earlier Follow-Up Pulls',
        opt_klas_log: 'KLAS Correction History (bc_klas_log - Applied)',
        opt_klas_diff: 'Master KLAS Comparison: MySQL 5 vs MySQL 8 (bc_material)',
        ph_aju_search: 'Search AJU No., BC, Reg No., Partner...',
        ph_klas_search: 'Search Item Code, Description, Old/New KLAS...',
        ph_harm_search: 'Search Target Code, Old Codes, Description...',
        sig_prep: 'Prepared By,', sig_rev: 'Reviewed / Approved By,', sig_ver: 'Verified / Received By,', sig_customs: 'Customs Officer (Bea Cukai)',
        mdl_title: 'Add / Edit Customs Finding Resolution (SOLVE)', mdl_poin: 'Item Code / Point', mdl_order: 'Sort Order',
        mdl_topic: 'Finding Topic / Area', mdl_cond: 'Condition / Finding Details', mdl_action: 'Action Plan / Resolution (SOLVE)',
        mdl_target: 'Target / Timeline', btn_cancel: 'Cancel', btn_save: 'Save',
        fp_title: '&#9888; FUTURE PLAN (URGENT) &mdash; BOD APPROVAL REQUEST FOR INTERIM CUSTOMS COMPLIANCE RULE',
        fp_badge: 'URGENT &bull; BOD DECISION REQUIRED',
        fp_body: '<p style="margin:0 0 6px 0;"><b>1. Background &amp; Technical Constraint (WINLINE ERP):</b> To fulfill mandatory Indonesian Customs (<i>Bea Cukai</i>) IT Inventory audit obligations, full development and modification inside <b>WINLINE ERP</b> requires an extended timeline (<b>long-term target</b>) and cannot be completed immediately. Furthermore, there is no guarantee that WINLINE\'s native development output will fully conform to the strict regulatory reporting format required by Indonesian Customs.</p><p style="margin:0 0 5px 0;"><b>2. BOD Approval Request (Interim Operational Rule):</b> Management / <b>Board of Directors (BOD)</b> is respectfully requested to approve and enforce an operational rule utilizing this <b>Integrated Customs System (CEISA 4.0 IT Inventory)</b> to manage mandatory customs movement processes that are currently unsupported in WINLINE, specifically:</p><ul style="margin:0 0 6px 18px; padding:0;"><li><b>Operational movement &amp; tracking of SCRAP, MOLD, MACHINES, and SPARE PARTS AUTOMATION</b>, which are currently <b>not yet available in WINLINE ERP</b>.</li></ul><p style="margin:0;"><b>3. Long-Term Full Integration Roadmap:</b> Once all required modules and Customs-compliant reporting formats are fully built, tested, and verified ready inside <b>WINLINE ERP</b>, operations will transition to <b>full end-to-end integration directly from WINLINE</b>.</p>'
    },
    id: {
        rpt_title: 'LAPORAN FINAL AUDIT & PENINGKATAN SISTEM IT INVENTORY CEISA 4.0',
        rpt_sub: 'PT Framas Indonesia (FRM-1, FRM-2, FRM-3, PDPLB) \u2022 Pelaporan Resmi Manajemen (BOD) & Kantor Bea Cukai \u2022 Perbandingan Database Legacy MySQL 5 vs MySQL 8 (framasbc)',
        kop_doc_title: 'LAPORAN FINAL AUDIT SISTEM IT INVENTORY, REKONSILIASI CEISA 4.0 & RENCANA PENYELESAIAN (SOLVE)',
        kop_doc_no: 'No. Dokumen:', kop_print_dt: 'Tanggal Cetak:', kop_class: 'Klasifikasi:', kop_class_val: 'RESMI (BOD & BEA CUKAI)',
        kop_to_lbl: 'Ditujukan Kepada:', kop_to_val: 'Board of Directors (BOD) & Pejabat Bea Cukai (KPPBC)',
        kop_scope_lbl: 'Cakupan Entitas:', kop_basis_lbl: 'Basis Rekonsiliasi:', kop_basis_val: 'Database Legacy MySQL 5 vs Konsolidasi MySQL 8 (framasbc)',
        btn_theme: 'Tema', btn_excel: 'Ekspor Excel Lengkap', btn_print_tab: 'Cetak Tab Aktif', btn_print_all: 'Cetak Laporan BOD / BC', btn_refresh: 'Muat Ulang (Fresh)',
        loader_sub: 'Menarik daftar AJU baru, riwayat koreksi KLAS, dan log harmonisasi kode barang. Mohon tunggu sebentar...',
        m5_warn: '<b>Peringatan:</b> Koneksi ke MySQL 5 (127.0.0.1:3306) tidak tersedia saat ini. Menampilkan data log perbaikan di MySQL 8.',
        kpi_aju_lbl: 'AJU Baru Ditambahkan (vs MySQL 5)', kpi_klas_lbl: 'Perbaikan KLAS Barang',
        kpi_harm_lbl: 'Kode Barang Di-Merge (Harmonize)', kpi_solve_lbl: 'Temuan Bea Cukai & Rencana SOLVE',
        kpi_loading: 'Membandingkan MySQL 5 vs MySQL 8...', kpi_klas_sub: 'Log koreksi & selisih MySQL 5',
        kpi_harm_sub: 'Baris tersinkronisasi', kpi_solve_sub: '~95% Selesai (Poin a\u2013k)',
        tab_solve: '1. Laporan SOLVE Temuan Bea Cukai (BOD)', tab_aju: '2. AJU Baru vs MySQL 5',
        tab_klas: '3. Perbaikan KLAS Kode Barang', tab_harm: '4. Merge Harmonize Kode',
        sec_solve_hdr: 'MATRIKS TEMUAN BEA CUKAI, ANALISA LOKAL & RENCANA PENYELESAIAN (SOLVE)',
        sec_aju_hdr: 'REKONSILIASI NOMOR AJU: DATABASE LAMA (MySQL 5) vs SAAT INI (MySQL 8 framasbc)',
        sec_klas_hdr: 'PERBAIKAN KLASIFIKASI BARANG (KLAS) \u2014 LOG KOREKSI & PERBANDINGAN MYSQL 5',
        sec_harm_hdr: 'RIWAYAT MERGE / HARMONISASI KODE BARANG KEMBAR (bc_code_harmonize_log)',
        progress_title: 'Progres Penyelesaian Audit IT Inventory: ~95% Selesai',
        btn_add_solve: 'Tambah Poin SOLVE', col_poin: 'Poin', col_topic: 'Topik / Area Temuan',
        col_finding: 'Kondisi / Hasil Analisa Sistem', col_action: 'Rencana & Tindakan Penyelesaian (SOLVE)',
        col_target: 'Target / Mulai', col_act: 'Aksi', lbl_filter: 'Filter:',
        col_entity: 'Nama Entitas / Lokasi', col_db5: 'DB MySQL 5',
        col_m5_aju: 'AJU (MySQL 5)', col_m5_rows: 'Baris (MySQL 5)',
        col_m8_aju: 'AJU (MySQL 8)', col_m8_rows: 'Baris (MySQL 8)',
        col_new_aju: '+ AJU Baru Masuk', col_new_rows: '+ Baris Baru', col_miss_m8: 'Kurang di M8',
        col_aju_no: 'Nomor AJU', col_reg_no: 'No / Tgl Daftar', col_partner: 'Partner (NAMA_BS)',
        col_rows_qty: 'Baris / Qty', col_crt_dt: 'CRT_DT / Waktu Posted',
        col_old_codes: 'Kode Awal / Dilebur (Old Codes)', col_target_code: '\u2192 Kode Target',
        col_desc: 'Uraian Barang', col_aff_tbl: 'Tabel Terdampak', col_rows_upd: 'Baris Diupdate', col_user_dt: 'Oleh / Tanggal',
        opt_all_plants: 'Semua Plant', opt_all_periods: 'Semua (Hari Ini & Susulan)',
        opt_today_pulls: 'Tarikan Hari Ini (<?= htmlspecialchars($todayDate) ?>)', opt_earlier_pulls: 'Susulan Sebelumnya',
        opt_klas_log: 'Riwayat Koreksi KLAS (bc_klas_log - Applied)',
        opt_klas_diff: 'Perbandingan Master KLAS MySQL 5 vs MySQL 8 (bc_material)',
        ph_aju_search: 'Cari Nomor AJU, BC, No Daftar, Partner...',
        ph_klas_search: 'Cari Kode Barang, Uraian, KLAS Lama/Baru...',
        ph_harm_search: 'Cari Kode Target, Kode Awal/Lama, Uraian...',
        sig_prep: 'Disiapkan Oleh,', sig_rev: 'Diperiksa / Diketahui Oleh,', sig_ver: 'Diterima / Verifikasi,', sig_customs: 'Pejabat Hanggar / Bea Cukai',
        mdl_title: 'Tambah / Edit Rencana SOLVE Temuan Bea Cukai', mdl_poin: 'Kode / Poin Temuan', mdl_order: 'Urutan Tampil',
        mdl_topic: 'Topik / Area Temuan', mdl_cond: 'Kondisi / Detail Temuan', mdl_action: 'Rencana Penyelesaian (SOLVE)',
        mdl_target: 'Target / Mulai Tanggal', btn_cancel: 'Batal', btn_save: 'Simpan',
        fp_title: '&#9888; FUTURE PLAN (URGENT) &mdash; PERMOHONAN PERSETUJUAN BOD UNTUK ATURAN OPERASIONAL SEMENTARA',
        fp_badge: 'URGENT &bull; KEPUTUSAN BOD',
        fp_body: '<p style="margin:0 0 6px 0;"><b>1. Latar Belakang &amp; Kendala Pengembangan (WINLINE ERP):</b> Dalam rangka memenuhi kewajiban audit Bea Cukai, pengembangan dan perbaikan sistem di dalam <b>WINLINE ERP</b> membutuhkan waktu yang lama (<i>long-term target</i>) sehingga tidak memungkinkan selesai dalam waktu dekat, serta belum ada kepastian hasilnya dapat 100% sesuai dengan format pelaporan yang dipersyaratkan Bea Cukai.</p><p style="margin:0 0 5px 0;"><b>2. Permohonan Persetujuan BOD (Aturan Proses Sementara):</b> Dimohon persetujuan <b>Board of Directors (BOD)</b> agar aturan proses operasional perusahaan sementara dijalankan menggunakan <b>Integrated Customs System (IT Inventory CEISA 4.0)</b> ini untuk menangani alur pergerakan yang saat ini belum berjalan di WINLINE, meliputi:</p><ul style="margin:0 0 6px 18px; padding:0;"><li><b>Pencatatan &amp; pergerakan SCRAP, MOLD, MESIN, dan SPAREPART AUTOMATION</b> yang saat ini <b>BELUM TERSEDIA di WINLINE</b>.</li></ul><p style="margin:0;"><b>3. Rencana Jangka Panjang (Integrasi Penuh):</b> Nantinya apabila seluruh fitur dan format kepabeanan di <b>WINLINE ERP</b> telah siap sepenuhnya dan terverifikasi sesuai ketentuan Bea Cukai, maka akan dilakukan <b>INTEGRASI SEPENUHNYA dari WINLINE</b>.</p>'
    }
};

const SOLVE_ID_MAP = {
    'Item (a)': {
        poin: 'Poin (a)', topik: 'Selisih Pemasukan Bahan Baku (Incoming Raw Material)',
        temuan: 'Ditemukan selisih pencatatan dokumen dan kuantitas pemasukan Bahan Baku antara sistem IT Inventory dan dokumen pabean CEISA.',
        solve: 'Telah diselesaikan melalui sinkronisasi ulang CEISA 4.0 Host-to-Host ke database terpusat framasbc, standardisasi kode Winline, dan koreksi KLAS.',
        target: 'Selesai (6 Des 2026)', status: 'SOLVED'
    },
    'Item (b)': {
        poin: 'Poin (b)', topik: 'Selisih Pengeluaran Barang Jadi (Outgoing Finished Goods)',
        temuan: 'Ditemukan selisih pencatatan pengeluaran Barang Jadi (BC 2.5, BC 2.7, BC 3.0, BC 4.1) pada periode audit.',
        solve: 'Telah diselesaikan melalui sinkronisasi penuh dokumen keluar CEISA 4.0 dan validasi standar kode Barang Jadi Winline (31.. / B31.. / D31..).',
        target: 'Selesai (6 Des 2026)', status: 'SOLVED'
    },
    'Item (c)': {
        poin: 'Poin (c)', topik: 'Selisih Pemasukan Mesin & Peralatan (Machines & Equipment)',
        temuan: 'Terdapat ketidaksesuaian data pemasukan Mesin & Peralatan Pabrik, termasuk variasi pencatatan nomor seri mesin (Serial Number).',
        solve: 'Telah diselesaikan melalui rekonsiliasi dokumen pemasukan mesin beserta aturan validasi khusus Serial Number Mesin (COST CENTER) pada IT Inventory.',
        target: 'Selesai (6 Des 2026)', status: 'SOLVED'
    },
    'Item (d)': {
        poin: 'Poin (d)', topik: 'Selisih Reject & Scrap (Klarifikasi Iron Scrap)',
        temuan: 'Terdapat sebagian jenis "iron scrap" yang secara operasional memang sengaja tidak ditampilkan pada laporan berjalan.',
        solve: 'Disiapkan klarifikasi resmi kepada Kantor Bea Cukai mengenai batasan cakupan jenis scrap (pengecualian iron scrap non-pabean) selaras dengan trial Mixing Poin (h).',
        target: 'Klarifikasi Resmi', status: 'KLARIFIKASI'
    },
    'Item (e)': {
        poin: 'Poin (e)', topik: 'Selisih Saldo Stok Bahan Baku (Raw Material Stock)',
        temuan: 'Terjadi selisih saldo stok Bahan Baku akibat duplikasi kode barang antar dokumen dan ketidaksesuaian saldo awal.',
        solve: 'Telah diselesaikan melalui harmonisasi/merge kode barang kembar (bc_code_harmonize_log) dan verifikasi saldo awal tahun (bc_so0) tanpa nilai negatif.',
        target: 'Selesai (6 Des 2026)', status: 'SOLVED'
    },
    'Item (f)': {
        poin: 'Poin (f)', topik: 'Selisih Saldo Stok Barang Jadi (Finished Goods Stock)',
        temuan: 'Terjadi selisih posisi stok akhir Barang Jadi antara mutasi sistem IT Inventory dan dokumen pabean.',
        solve: 'Telah diselesaikan melalui penggabungan kode ganda Barang Jadi, penarikan AJU susulan CEISA 4.0, dan rekonsiliasi mutasi terhadap saldo awal (bc_so0).',
        target: 'Selesai (6 Des 2026)', status: 'SOLVED'
    },
    'Item (g)': {
        poin: 'Poin (g)', topik: 'Selisih Saldo Stok Mesin & Peralatan',
        temuan: 'Terdapat perbedaan klasifikasi (KLAS) dan saldo stok aktiva Mesin, Mold, serta Peralatan Pabrik antar database plant.',
        solve: 'Telah diselesaikan melalui normalisasi KLAS aktiva/peralatan (Machine, Factory Equipment, Mold, Sparepart, Tools) serta konsolidasi 4 database plant ke framasbc.',
        target: 'Selesai (6 Des 2026)', status: 'SOLVED'
    },
    'Item (h)': {
        poin: 'Poin (h)', topik: 'Belum Ada Saldo Akhir / Stock Opname Reject & Scrap',
        temuan: 'Secara historis, stock opname hanya difokuskan pada Finished Goods dan Raw Materials; stock opname Scrap belum pernah dilaksanakan.',
        solve: 'Mulai Senin, 7 Desember 2026 dijalankan Trial Input langsung dari Divisi Mixing serta dijadwalkan Stock Opname khusus Scrap untuk penetapan saldo akhir. Selesai minggu ini.',
        target: 'Minggu Ini Selesai', status: 'IN PROGRESS (MINGGU INI)'
    },
    'Item (i)': {
        poin: 'Poin (i)', topik: 'Menu Posisi WIP (Work In Process)',
        temuan: 'Permintaan verifikasi mengenai ketersediaan dan isi menu Laporan Posisi Barang Dalam Proses (WIP).',
        solve: 'Berdasarkan konfirmasi resmi Tim EXIM, tidak ada persediaan WIP yang wajib dilaporkan sehingga menu ini tidak diperlukan. Klarifikasi formal diselesaikan minggu ini.',
        target: 'Minggu Ini Selesai', status: 'IN PROGRESS (MINGGU INI)'
    },
    'Item (j)': {
        poin: 'Poin (j)', topik: 'Activity Log (Jejak Audit Transaksi WINLINE)',
        temuan: 'Permintaan penarikan histori detail pembuat, pengubah, dan pembaru setiap transaksi dari sistem WINLINE ERP.',
        solve: 'Klarifikasi teknis: fitur Activity Log pada WINLINE dalam kondisi nonaktif (disabled) dan penarikan histori rinci data WINLINE berukuran besar sangat membebani database. Sebagai pengganti, IT Inventory CEISA 4.0 merekam log perubahan penting (bc_klas_log, bc_code_harmonize_log, it_inventory_log, dan stempel user).',
        target: 'Klarifikasi Teknis', status: 'KLARIFIKASI'
    },
    'Item (k)': {
        poin: 'Poin (k)', topik: 'Selisih Kuantitas Dokumen & Temuan Baru Duplikat Lintas Plant',
        temuan: 'Selisih jumlah dokumen IT Inventory vs CEISA telah SOLVED (+792 AJU tersinkronisasi vs MySQL 5). Namun ditemukan KASUS BARU adanya dokumen ganda/duplikat lintas plant (mis. di FRM-1 dan FRM-3).',
        solve: 'Rekonsiliasi kuantitas utama sudah SOLVED. Untuk temuan baru dokumen dobel lintas plant, Tim EXIM agar memeriksa detail pada (?tab=plant_mismatch_report) guna pembersihan final.',
        target: 'Baru Di-SOLVE • Review EXIM', status: 'SOLVED (KASUS DUPLIKAT BARU)'
    }
};

function applyLang() {
    const dict = I18N[curLang] || I18N.en;
    document.documentElement.setAttribute('lang', curLang);
    document.querySelectorAll('[data-i18n]').forEach(el => {
        const k = el.getAttribute('data-i18n');
        if (dict[k]) el.innerHTML = dict[k];
    });
    document.querySelectorAll('[data-i18n-opt]').forEach(el => {
        const k = el.getAttribute('data-i18n-opt');
        if (dict[k]) el.textContent = dict[k];
    });
    document.getElementById('txtAjuSearch').placeholder  = dict.ph_aju_search;
    document.getElementById('txtKlasSearch').placeholder = dict.ph_klas_search;
    document.getElementById('txtHarmSearch').placeholder = dict.ph_harm_search;
    document.getElementById('lblLang').textContent = curLang === 'en' ? 'EN \u2192 ID' : 'ID \u2192 EN';
    if (rpt) {
        updateKpiCards();
        updateKlasAndHealthSummary();
        renderSolveSection();
        renderAjuSummary();
        renderAjuTable(1);
        renderKlasTable(1);
        renderHarmTable(1);
    }
}
function switchLang() {
    curLang = curLang === 'en' ? 'id' : 'en';
    localStorage.setItem('framas_lang_audit', curLang);
    applyLang();
}
function toggleTheme() {
    const next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-theme', next);
    localStorage.setItem('framas_theme', next);
}
window.addEventListener('message', e => {
    if (e.data && e.data.type === 'SET_THEME') {
        document.documentElement.setAttribute('data-theme', e.data.theme === 'dark' ? 'dark' : 'light');
    }
});

function escHtml(s) {
    return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function switchTab(tab) {
    curTab = tab;
    ['solve','aju','klas','harm'].forEach(t => {
        document.getElementById('tabBtn-' + t).classList.toggle('active', t === tab);
        document.getElementById('sec-' + t).classList.toggle('hidden-tab', t !== tab);
    });
}

let rptTimerHandle = null;
let rptStartTime = 0;

function startLoader(titleText) {
    const box = document.getElementById('auditLoaderBox');
    const btn = document.getElementById('btnReloadRpt');
    if (box) box.classList.add('active');
    if (btn) btn.disabled = true;
    if (titleText) document.getElementById('lblLoaderTitle').textContent = titleText;
    rptStartTime = performance.now();
    if (rptTimerHandle) clearInterval(rptTimerHandle);
    rptTimerHandle = setInterval(() => {
        const sec = ((performance.now() - rptStartTime) / 1000).toFixed(1);
        const el = document.getElementById('lblLoaderTimer');
        if (el) el.textContent = sec + (curLang === 'en' ? 's' : ' dtk');
    }, 100);
}

function stopLoader() {
    if (rptTimerHandle) { clearInterval(rptTimerHandle); rptTimerHandle = null; }
    const box = document.getElementById('auditLoaderBox');
    const btn = document.getElementById('btnReloadRpt');
    if (box) box.classList.remove('active');
    if (btn) btn.disabled = false;
}

function updateKpiCards() {
    if (!rpt) return;
    const isEn = (curLang === 'en');
    const newCount = rpt.new_ajus.length;
    const totalNewRows = rpt.aju_summary.reduce((acc, a) => acc + a.new_rows, 0);
    document.getElementById('kpiNewAjus').textContent = '+' + newCount.toLocaleString() + (isEn ? ' AJUs' : ' AJU');
    document.getElementById('kpiNewAjusSub').textContent = isEn
        ? `+${totalNewRows.toLocaleString()} item rows in bc_1ab2 (Missing M8: ${rpt.missing_m8_cnt})`
        : `+${totalNewRows.toLocaleString()} baris barang di bc_1ab2 (Kurang M8: ${rpt.missing_m8_cnt})`;
    document.getElementById('cntTabAju').textContent = newCount.toLocaleString();

    document.getElementById('kpiKlasCnt').textContent = rpt.klas_logs.length.toLocaleString() + (isEn ? ' Logs' : ' Log');
    document.getElementById('kpiKlasSub').textContent = isEn
        ? `${rpt.master_klas_diffs.length} master diffs M5 vs M8 | ${rpt.klas_log_rows_sum.toLocaleString()} rows updated`
        : `${rpt.master_klas_diffs.length} beda master M5 vs M8 | ${rpt.klas_log_rows_sum.toLocaleString()} baris log`;
    document.getElementById('cntTabKlas').textContent = rpt.klas_logs.length.toLocaleString();

    document.getElementById('kpiHarmCnt').textContent = rpt.harmonize_logs.length.toLocaleString() + (isEn ? ' Merges' : ' Merge');
    document.getElementById('kpiHarmSub').textContent = isEn
        ? `${rpt.old_codes_merged.toLocaleString()} old codes \u2192 ${rpt.harmonize_rows_sum.toLocaleString()} rows updated`
        : `${rpt.old_codes_merged.toLocaleString()} kode lama \u2192 ${rpt.harmonize_rows_sum.toLocaleString()} baris diupdate`;
    document.getElementById('cntTabHarm').textContent = rpt.harmonize_logs.length.toLocaleString();

    document.getElementById('kpiSolveCnt').textContent = rpt.solve_items.length + (isEn ? ' Items' : ' Poin');
}

function loadReport(forceFresh = false) {
    startLoader(curLang === 'en'
        ? 'Comparing Legacy MySQL 5 (:3306) vs Consolidated MySQL 8 framasbc (:3307)...'
        : 'Sedang memproses & mengomparasi MySQL 5 (:3306) vs MySQL 8 framasbc (:3307)...');
    document.getElementById('solveBody').innerHTML = `<tr><td colspan="8" style="text-align:center; padding:22px;"><span class="afr-spinner-sm"></span> ${curLang === 'en' ? 'Loading audit data...' : 'Sedang memuat data audit...'}</td></tr>`;

    fetch('audit_final_report.php?action=generate' + (forceFresh ? '&force=1' : ''))
        .then(r => r.json())
        .then(res => {
            stopLoader();
            if (res.status !== 'ok') return;
            rpt = res;
            document.getElementById('m5WarnBanner').style.display = res.m5_available ? 'none' : 'block';
            document.getElementById('lblGenTime').textContent = 'Generated: ' + res.generated_at + (res.from_cache ? ' (Snapshot Cache)' : ' (' + ((performance.now() - rptStartTime)/1000).toFixed(1) + 's)');

            updateKpiCards();
            updateKlasAndHealthSummary();
            renderSolveSection();
            renderAjuSummary();
            renderAjuTable(1);
            renderKlasTable(1);
            renderHarmTable(1);

            if (res.health_metrics && res.health_metrics.satuan_diff_items === null) {
                fetch('audit_final_report.php?action=health_extra')
                    .then(r2 => r2.json())
                    .then(extra => {
                        if (!extra || extra.status !== 'ok' || !rpt) return;
                        rpt.m5_empty_ab2 = extra.m5_empty_ab2;
                        rpt.health_metrics.satuan_diff_items = extra.satuan_diff_items;
                        rpt.health_metrics.satuan_diff_plants = extra.satuan_diff_plants;
                        updateKlasAndHealthSummary();
                        renderHealthStrip();
                    })
                    .catch(() => {});
            }
        })
        .catch(err => {
            stopLoader();
            document.getElementById('solveBody').innerHTML = '<tr><td colspan="8" style="color:var(--danger); text-align:center; padding:18px;">Error loading audit data: ' + escHtml(err.message) + '</td></tr>';
        });
}

function updateKlasAndHealthSummary() {
    if (!rpt) return;
    const isEn = (curLang === 'en');
    document.getElementById('lblAb2KlasImprovement').textContent = isEn
        ? `Empty KLAS bc_1ab2: MySQL 5 (${rpt.m5_empty_ab2.toLocaleString()}) \u2192 MySQL 8 (${rpt.m8_empty_ab2.toLocaleString()})`
        : `KLAS Kosong bc_1ab2: MySQL 5 (${rpt.m5_empty_ab2.toLocaleString()}) \u2192 MySQL 8 (${rpt.m8_empty_ab2.toLocaleString()})`;

    document.getElementById('printKlasSummaryBox').innerHTML = isEn
        ? `<b>KLAS Remediation Summary:</b> A total of <b>${rpt.klas_logs.length.toLocaleString()}</b> applied correction logs impacted <b>${rpt.klas_log_rows_sum.toLocaleString()}</b> transaction &amp; master rows, <b>${rpt.master_klas_diffs.length.toLocaleString()}</b> <code>bc_material</code> KLAS mismatches were aligned vs. MySQL 5, and empty <code>KLAS</code> rows in <code>bc_1ab2</code> decreased from <b>${rpt.m5_empty_ab2.toLocaleString()}</b> (MySQL 5) to <b>${rpt.m8_empty_ab2.toLocaleString()}</b> (MySQL 8). <i>(Item-level details are available in Excel Sheet 3A &amp; 3B).</i>`
        : `<b>Ringkasan Perbaikan KLAS:</b> Total <b>${rpt.klas_logs.length.toLocaleString()}</b> log koreksi diterapkan (berdampak pada <b>${rpt.klas_log_rows_sum.toLocaleString()}</b> baris transaksi &amp; master), <b>${rpt.master_klas_diffs.length.toLocaleString()}</b> perbedaan KLAS pada <code>bc_material</code> diselaraskan vs MySQL 5, serta baris <code>KLAS</code> kosong pada <code>bc_1ab2</code> turun dari <b>${rpt.m5_empty_ab2.toLocaleString()}</b> (MySQL 5) menjadi <b>${rpt.m8_empty_ab2.toLocaleString()}</b> (MySQL 8). <i>(Rincian per kode barang tersedia pada lampiran Excel Sheet 3A &amp; 3B).</i>`;

    document.getElementById('printHarmSummaryBox').innerHTML = isEn
        ? `<b>Item Code Harmonization Summary:</b> A total of <b>${rpt.harmonize_logs.length.toLocaleString()}</b> duplicate code merge batches have been executed, consolidating <b>${rpt.old_codes_merged.toLocaleString()}</b> legacy codes and synchronizing <b>${rpt.harmonize_rows_sum.toLocaleString()}</b> rows across master, transaction, and stock balance tables. <i>(Full merge log available in Excel Sheet 4).</i>`
        : `<b>Ringkasan Harmonisasi / Merge Kode Barang:</b> Total <b>${rpt.harmonize_logs.length.toLocaleString()}</b> penggabungan kode kembar telah diselesaikan, melebur <b>${rpt.old_codes_merged.toLocaleString()}</b> kode lama dan menyinkronkan ulang <b>${rpt.harmonize_rows_sum.toLocaleString()}</b> baris data di tabel master, transaksi, serta saldo persediaan. <i>(Rincian per kode tersedia pada lampiran Excel Sheet 4).</i>`;
}

function renderHealthStrip() {
    if (!rpt) return;
    const isEn = (curLang === 'en');
    const hm = rpt.health_metrics;
    const satTxt = hm.satuan_diff_items === null
        ? `<span class="afr-spinner-sm"></span>${isEn ? 'Calculating...' : 'Menghitung...'}`
        : `${hm.satuan_diff_items} ${isEn ? 'item codes' : 'kode barang'}`;
    const strip = isEn ? `
        <span class="ant-tag ant-tag-green">&#10003; Negative bc_so0 Opening Balance: ${hm.so0_negative_cnt} (Clean)</span>
        <span class="ant-tag ant-tag-blue">Empty KLAS in bc_1ab2: ${rpt.m5_empty_ab2.toLocaleString()} (M5) &rarr; ${rpt.m8_empty_ab2.toLocaleString()} (M8)</span>
        <span class="ant-tag ant-tag-gold">Unit Mismatch (bc_1ab2 vs bc_material): ${satTxt}</span>
        <span class="ant-tag ant-tag-purple">Non-Standard KLAS in bc_1ab2: ${hm.ab2_invalid_klas} rows</span>
    ` : `
        <span class="ant-tag ant-tag-green">&#10003; Saldo Awal bc_so0 Negatif: ${hm.so0_negative_cnt} (Bersih)</span>
        <span class="ant-tag ant-tag-blue">KLAS Kosong bc_1ab2: ${rpt.m5_empty_ab2.toLocaleString()} (M5) &rarr; ${rpt.m8_empty_ab2.toLocaleString()} (M8)</span>
        <span class="ant-tag ant-tag-gold">Beda Satuan bc_1ab2 vs bc_material: ${satTxt}</span>
        <span class="ant-tag ant-tag-purple">Sisa KLAS Non-Standar bc_1ab2: ${hm.ab2_invalid_klas} baris</span>
    `;
    document.getElementById('healthSummaryStrip').innerHTML = strip;
}

function openRelatedMenu(tabName) {
    if (window.parent && typeof window.parent.switchMainTab === 'function') {
        window.parent.switchMainTab(tabName);
    } else if (window.parent && window.parent !== window) {
        window.parent.open('index.php?tab=' + encodeURIComponent(tabName), '_blank');
    } else {
        window.open('index.php?tab=' + encodeURIComponent(tabName), '_blank');
    }
}

function formatSolveText(txt) {
    let safe = escHtml(txt);
    const linkLabel = curLang === 'en'
        ? 'Cross-Plant Duplicate Audit Report'
        : 'Laporan Audit Salah &amp; Duplikat Plant';
    safe = safe.replace(/\(\?tab=plant_mismatch_report\)/g,
        `<a href="index.php?tab=plant_mismatch_report" target="_blank" onclick="event.preventDefault(); openRelatedMenu('plant_mismatch_report')" style="color:var(--primary); font-weight:700; text-decoration:underline;">${linkLabel}</a>`);
    return safe;
}

function getDisplaySolveItem(s) {
    if (curLang === 'id' && SOLVE_ID_MAP[s.poin_kode]) {
        const m = SOLVE_ID_MAP[s.poin_kode];
        return { poin: m.poin, topik: m.topik, temuan: m.temuan, solve: m.solve, pic: s.pic, target: m.target, status: m.status };
    }
    return { poin: s.poin_kode, topik: s.topik, temuan: s.temuan, solve: s.rencana_solve, pic: s.pic, target: s.target_tanggal, status: s.status };
}

function renderSolveSection() {
    renderHealthStrip();
    const isEn = (curLang === 'en');

    let cntSolved = 0, cntInProg = 0, cntClarify = 0;
    rpt.solve_items.forEach(s => {
        const u = String(s.status || '').toUpperCase();
        if ((u.includes('SOLVED') || u.includes('SELESAI')) && !u.includes('PROGRESS')) cntSolved++;
        else if (u.includes('PROGRESS') || u.includes('TRIAL') || u.includes('TERJADWAL') || u.includes('PROSES')) cntInProg++;
        else cntClarify++;
    });
    const stHtml = isEn ? `
        <span class="ant-tag ant-tag-green">&#10003; SOLVED: ${cntSolved} Items</span>
        <span class="ant-tag ant-tag-gold">&#9203; IN PROGRESS (Due This Week): ${cntInProg} Items</span>
        <span class="ant-tag ant-tag-blue">&#8505; CLARIFICATION: ${cntClarify} Items</span>
    ` : `
        <span class="ant-tag ant-tag-green">&#10003; SOLVED: ${cntSolved} Poin</span>
        <span class="ant-tag ant-tag-gold">&#9203; IN PROGRESS (Minggu Ini): ${cntInProg} Poin</span>
        <span class="ant-tag ant-tag-blue">&#8505; KLARIFIKASI: ${cntClarify} Poin</span>
    `;
    const stBox = document.getElementById('lblStatusCounts');
    if (stBox) stBox.innerHTML = stHtml;

    const statusBadge = st => {
        const u = String(st).toUpperCase();
        if (u.includes('DUPLICATE') || u.includes('DUPLIKAT') || u.includes('KASUS BARU')) return `<span class="ant-tag ant-tag-purple">${escHtml(st)}</span>`;
        if (u.includes('PROGRESS') || u.includes('TRIAL') || u.includes('TERJADWAL') || u.includes('SCHEDULED')) return `<span class="ant-tag ant-tag-gold">${escHtml(st)}</span>`;
        if (u.includes('SOLVED') || u.includes('SELESAI')) return `<span class="ant-tag ant-tag-green">${escHtml(st)}</span>`;
        return `<span class="ant-tag ant-tag-blue">${escHtml(st)}</span>`;
    };

    let html = '';
    rpt.solve_items.forEach(s => {
        const d = getDisplaySolveItem(s);
        const actionCell = IS_READONLY ? '' : `<td class="no-print">
            <button class="ant-btn" style="height:20px; padding:0 5px;" onclick='openSolveModal(${JSON.stringify(s)})' title="Edit">&#9998;</button>
            <button class="ant-btn" style="height:20px; padding:0 5px; color:var(--danger);" onclick="deleteSolve(${s.id})" title="Delete">&#128465;</button>
        </td>`;
        html += `<tr>
            <td><b>${escHtml(d.poin)}</b></td>
            <td><b>${escHtml(d.topik)}</b></td>
            <td>${formatSolveText(d.temuan)}</td>
            <td>${formatSolveText(d.solve)}</td>
            <td>${escHtml(d.pic)}</td>
            <td><b>${escHtml(d.target)}</b></td>
            <td>${statusBadge(d.status)}</td>
            ${actionCell}
        </tr>`;
    });
    document.getElementById('solveBody').innerHTML = html;
}

function renderAjuSummary() {
    const isEn = (curLang === 'en');
    let html = '';
    let tM5A = 0, tM5R = 0, tM8A = 0, tM8R = 0, tNewA = 0, tNewR = 0, tMis = 0;
    rpt.aju_summary.forEach(s => {
        tM5A += s.m5_ajus; tM5R += s.m5_rows; tM8A += s.m8_ajus; tM8R += s.m8_rows;
        tNewA += s.new_ajus; tNewR += s.new_rows; tMis += s.missing_m8;
        html += `<tr>
            <td><span class="ant-tag ant-tag-blue">${escHtml(s.plant)}</span></td>
            <td>${escHtml(s.plant_name)}</td>
            <td><code>${escHtml(s.db5_name)}</code></td>
            <td>${s.m5_ajus.toLocaleString()}</td><td>${s.m5_rows.toLocaleString()}</td>
            <td><b>${s.m8_ajus.toLocaleString()}</b></td><td>${s.m8_rows.toLocaleString()}</td>
            <td><span class="ant-tag ant-tag-green">+${s.new_ajus.toLocaleString()}</span></td>
            <td>+${s.new_rows.toLocaleString()}</td>
            <td>${s.missing_m8 > 0 ? '<span class="ant-tag ant-tag-red">'+s.missing_m8+'</span>' : '0'}</td>
        </tr>`;
    });
    html += `<tr style="font-weight:800; background:var(--table-head-bg);">
        <td colspan="3">${isEn ? 'CONSOLIDATED TOTAL (4 PLANTS)' : 'TOTAL KONSOLIDASI 4 PLANT'}</td>
        <td>${tM5A.toLocaleString()}</td><td>${tM5R.toLocaleString()}</td>
        <td>${tM8A.toLocaleString()}</td><td>${tM8R.toLocaleString()}</td>
        <td style="color:#389e0d;">+${tNewA.toLocaleString()} ${isEn ? 'AJUs' : 'AJU'}</td><td>+${tNewR.toLocaleString()}</td>
        <td>${tMis}</td>
    </tr>`;
    document.getElementById('ajuSummaryBody').innerHTML = html;
}

function getFilteredNewAjus() {
    if (!rpt) return [];
    const p = document.getElementById('fltAjuPlant').value;
    const per = document.getElementById('fltAjuPeriod').value;
    const q = document.getElementById('txtAjuSearch').value.trim().toLowerCase();
    return rpt.new_ajus.filter(a => {
        if (p && a.cmp_id !== p) return false;
        if (per === 'today' && !a.is_today) return false;
        if (per === 'earlier' && a.is_today) return false;
        if (q) {
            const hay = `${a.nomor_aju} ${a.bc} ${a.nomor_daftar} ${a.nama_bs} ${a.cmp_id}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });
}

function renderAjuTable(page) {
    const isEn = (curLang === 'en');
    const list = getFilteredNewAjus();
    const pages = Math.max(1, Math.ceil(list.length / PAGE_SIZE));
    const p = Math.min(Math.max(1, page), pages);
    const slice = list.slice((p - 1) * PAGE_SIZE, p * PAGE_SIZE);
    let html = '';
    if (!slice.length) {
        html = `<tr><td colspan="10" style="text-align:center; padding:16px;">${isEn ? 'No new AJUs matching the active filter.' : 'Tidak ada AJU baru pada filter ini.'}</td></tr>`;
    } else {
        slice.forEach((a, i) => {
            const st = a.is_today
                ? `<span class="ant-tag ant-tag-gold">${isEn ? 'Latest Pull' : 'Baru Hari Ini'}</span>`
                : `<span class="ant-tag ant-tag-blue">${isEn ? 'Follow-Up' : 'Susulan'}</span>`;
            html += `<tr>
                <td>${(p - 1) * PAGE_SIZE + i + 1}</td>
                <td><span class="ant-tag ant-tag-blue">${escHtml(a.cmp_id)}</span></td>
                <td>${st}</td>
                <td style="font-family:monospace; font-weight:600;">${escHtml(a.nomor_aju)}</td>
                <td>BC ${escHtml(a.bc)}</td><td>${escHtml(a.ab)}</td>
                <td>${escHtml(a.nomor_daftar)} <small style="color:var(--text-muted);">(${escHtml(a.tanggal_daftar)})</small></td>
                <td>${escHtml(a.nama_bs)}</td>
                <td><b>${a.row_cnt}</b> ${isEn ? 'rows' : 'brs'} / ${Number(a.total_qty).toLocaleString()}</td>
                <td><small>${escHtml(a.waktu_posted || a.crt_dt)} (${escHtml(a.crt_user)})</small></td>
            </tr>`;
        });
    }
    document.getElementById('newAjuBody').innerHTML = html;
    renderPager('ajuPager', list.length, p, pages, 'renderAjuTable');
}

function renderKlasTable(page) {
    if (!rpt) return;
    const isEn = (curLang === 'en');
    const mode = document.getElementById('selKlasMode').value;
    const pFlt = document.getElementById('fltKlasPlant').value;
    const q = document.getElementById('txtKlasSearch').value.trim().toLowerCase();

    const list = (mode === 'log' ? rpt.klas_logs : rpt.master_klas_diffs).filter(item => {
        if (pFlt && item.cmp_id !== pFlt) return false;
        if (q) {
            const txt = JSON.stringify(item).toLowerCase();
            if (!txt.includes(q)) return false;
        }
        return true;
    });

    if (mode === 'log') {
        document.getElementById('klasHead').innerHTML = isEn
            ? '<tr><th>#</th><th>Plant</th><th>Item Code</th><th>Description</th><th>Previous KLAS</th><th>&rarr; New KLAS</th><th>Reason / Scope</th><th>Rows Affected</th><th>Timestamp / User</th></tr>'
            : '<tr><th>#</th><th>Plant</th><th>Kode Barang</th><th>Uraian</th><th>KLAS Awal (Salah/Kosong)</th><th>&rarr; KLAS Baru</th><th>Alasan / Scope</th><th>Baris Terdampak</th><th>Waktu / User</th></tr>';
    } else {
        document.getElementById('klasHead').innerHTML = isEn
            ? '<tr><th>#</th><th>Plant</th><th>Item Code</th><th>Description</th><th>MySQL 5 KLAS</th><th>&rarr; Current MySQL 8 KLAS</th><th>Change Type</th></tr>'
            : '<tr><th>#</th><th>Plant</th><th>Kode Barang</th><th>Uraian</th><th>KLAS MySQL 5</th><th>&rarr; KLAS Saat Ini (MySQL 8)</th><th>Jenis Perubahan</th></tr>';
    }

    const pages = Math.max(1, Math.ceil(list.length / PAGE_SIZE));
    const p = Math.min(Math.max(1, page), pages);
    const slice = list.slice((p - 1) * PAGE_SIZE, p * PAGE_SIZE);

    let html = '';
    slice.forEach((it, i) => {
        if (mode === 'log') {
            const oldK = (it.klas_lama === '(Kosong)' && isEn) ? '(Empty)' : it.klas_lama;
            html += `<tr>
                <td>${(p - 1) * PAGE_SIZE + i + 1}</td>
                <td><span class="ant-tag ant-tag-blue">${escHtml(it.cmp_id)}</span></td>
                <td><b>${escHtml(it.kode_barang)}</b></td>
                <td>${escHtml(it.uraian)}</td>
                <td><span class="ant-tag ant-tag-red">${escHtml(oldK)}</span></td>
                <td><span class="ant-tag ant-tag-green">${escHtml(it.klas_baru)}</span></td>
                <td><small>${escHtml(it.reason)} (${escHtml(it.scope)})</small></td>
                <td><b>${it.rows_affected.toLocaleString()}</b></td>
                <td><small>${escHtml(it.created_at)} (${escHtml(it.changed_by)})</small></td>
            </tr>`;
        } else {
            const oldK = (it.klas_m5 === '(Kosong)' && isEn) ? '(Empty)' : it.klas_m5;
            const newK = (it.klas_m8 === '(Kosong)' && isEn) ? '(Empty)' : it.klas_m8;
            const chgType = isEn ? (it.klas_m5 === '(Kosong)' ? 'Unset \u2192 Populated' : 'Corrected') : it.jenis_perubahan;
            html += `<tr>
                <td>${(p - 1) * PAGE_SIZE + i + 1}</td>
                <td><span class="ant-tag ant-tag-blue">${escHtml(it.cmp_id)}</span></td>
                <td><b>${escHtml(it.kode_barang)}</b></td>
                <td>${escHtml(it.uraian)}</td>
                <td><span class="ant-tag ant-tag-red">${escHtml(oldK)}</span></td>
                <td><span class="ant-tag ant-tag-green">${escHtml(newK)}</span></td>
                <td>${escHtml(chgType)}</td>
            </tr>`;
        }
    });
    document.getElementById('klasBody').innerHTML = html || `<tr><td colspan="9" style="text-align:center; padding:16px;">${isEn ? 'No records found.' : 'Tidak ada data.'}</td></tr>`;
    renderPager('klasPager', list.length, p, pages, 'renderKlasTable');
}

function renderHarmTable(page) {
    if (!rpt) return;
    const isEn = (curLang === 'en');
    const pFlt = document.getElementById('fltHarmPlant').value;
    const q = document.getElementById('txtHarmSearch').value.trim().toLowerCase();

    const list = rpt.harmonize_logs.filter(h => {
        if (pFlt && h.cmp_id !== pFlt) return false;
        if (q) {
            const hay = `${h.cmp_id} ${h.target_code} ${h.old_codes} ${h.uraian}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });

    const pages = Math.max(1, Math.ceil(list.length / PAGE_SIZE));
    const p = Math.min(Math.max(1, page), pages);
    const slice = list.slice((p - 1) * PAGE_SIZE, p * PAGE_SIZE);

    let html = '';
    slice.forEach((h, i) => {
        const oldParts = String(h.old_codes || '').split(',').map(s => s.trim()).filter(Boolean);
        const oldPills = oldParts.length
            ? `<div class="code-pill-list">${oldParts.map(c => `<span class="code-pill-item">${escHtml(c)}</span>`).join('')}</div>`
            : '-';
        html += `<tr>
            <td>${(p - 1) * PAGE_SIZE + i + 1}</td>
            <td><span class="ant-tag ant-tag-blue">${escHtml(h.cmp_id)}</span></td>
            <td>${oldPills}</td>
            <td><span class="ant-tag ant-tag-green" style="font-weight:700;">${escHtml(h.target_code)}</span></td>
            <td>${escHtml(h.uraian)}</td>
            <td><small>${escHtml(String(h.affected_tbl || '').replace(/,/g, ', '))}</small></td>
            <td style="text-align:right;"><b>${h.rows_affected.toLocaleString()}</b></td>
            <td><small>${escHtml(h.created_at)}<br>(${escHtml(h.changed_by)})</small></td>
        </tr>`;
    });
    document.getElementById('harmBody').innerHTML = html || `<tr><td colspan="8" style="text-align:center; padding:16px;">${isEn ? 'No records found.' : 'Tidak ada data.'}</td></tr>`;
    renderPager('harmPager', list.length, p, pages, 'renderHarmTable');
}

function renderPager(elId, total, cur, pages, fnName) {
    const isEn = (curLang === 'en');
    document.getElementById(elId).innerHTML = `
        <span>${isEn ? 'Total' : 'Total'}: <b>${total.toLocaleString()}</b> ${isEn ? 'items (Page' : 'item (Hal'} ${cur} / ${pages})</span>
        <div style="display:flex; gap:4px;">
            <button class="ant-btn" ${cur<=1?'disabled':''} onclick="${fnName}(${cur-1})">&lsaquo; Prev</button>
            <button class="ant-btn" ${cur>=pages?'disabled':''} onclick="${fnName}(${cur+1})">Next &rsaquo;</button>
        </div>`;
}

function openSolveModal(item) {
    document.getElementById('solId').value = item ? item.id : '';
    document.getElementById('solPoin').value = item ? item.poin_kode : '';
    document.getElementById('solUrut').value = item ? item.urutan : 12;
    document.getElementById('solTopik').value = item ? item.topik : '';
    document.getElementById('solTemuan').value = item ? item.temuan : '';
    document.getElementById('solRencana').value = item ? item.rencana_solve : '';
    document.getElementById('solPic').value = item ? item.pic : 'IT / EXIM Team';
    document.getElementById('solTarget').value = item ? item.target_tanggal : 'Due This Week (Dec 2026)';
    document.getElementById('solStatus').value = item ? item.status : 'SOLVED';
    document.getElementById('modalSolve').classList.add('open');
}
function closeSolveModal() { document.getElementById('modalSolve').classList.remove('open'); }

function saveSolveItem() {
    const payload = {
        id: document.getElementById('solId').value || 0,
        poin_kode: document.getElementById('solPoin').value,
        urutan: document.getElementById('solUrut').value,
        topik: document.getElementById('solTopik').value,
        temuan: document.getElementById('solTemuan').value,
        rencana_solve: document.getElementById('solRencana').value,
        pic: document.getElementById('solPic').value,
        target_tanggal: document.getElementById('solTarget').value,
        status: document.getElementById('solStatus').value
    };
    fetch('audit_final_report.php?action=save_solve', {
        method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(payload)
    }).then(r => r.json()).then(res => {
        if (res.status === 'ok') { closeSolveModal(); loadReport(); }
        else alert(res.message || 'Save failed');
    });
}
function deleteSolve(id) {
    if (!confirm(curLang === 'en' ? 'Delete this SOLVE item?' : 'Hapus poin rencana SOLVE ini?')) return;
    const fd = new FormData(); fd.append('id', id);
    fetch('audit_final_report.php?action=delete_solve', { method: 'POST', body: fd })
        .then(r => r.json()).then(() => loadReport());
}

function printActiveTab() {
    document.body.classList.remove('print-exec-mode', 'print-all-mode');
    document.getElementById('lblPrintDate').textContent = new Date().toLocaleString(curLang === 'en' ? 'en-US' : 'id-ID');
    window.print();
}

function printFullReport() {
    document.getElementById('lblPrintDate').textContent = new Date().toLocaleString(curLang === 'en' ? 'en-US' : 'id-ID');
    document.body.classList.add('print-exec-mode');
    window.print();
    setTimeout(() => document.body.classList.remove('print-exec-mode'), 800);
}

function exportAllExcel() {
    if (!rpt || typeof XLSX === 'undefined') { alert(curLang === 'en' ? 'Data is not ready yet.' : 'Data belum siap.'); return; }
    const wb = XLSX.utils.book_new();
    const isEn = (curLang === 'en');

    const sRows = rpt.solve_items.map(s => {
        const d = getDisplaySolveItem(s);
        return {
            'Item': d.poin, 'Topic': d.topik, 'Condition / Finding': d.temuan,
            'Action Plan / SOLVE': String(d.solve || '').replace(/\(\?tab=plant_mismatch_report\)/g, 'Cross-Plant Duplicate Audit Report (index.php?tab=plant_mismatch_report)'),
            'PIC': d.pic, 'Target': d.target, 'Status': d.status
        };
    });
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(sRows), '1_Customs_SOLVE');

    const fpSheet = [{
        'Category': 'FUTURE PLAN (URGENT)',
        'Subject': isEn ? 'BOD Approval Request: Interim Compliance Rule via Integrated Customs System' : 'Permohonan Persetujuan BOD: Aturan Proses via Integrated Customs System',
        'Context': isEn
            ? 'WINLINE ERP enhancement requires a long development timeline (long-term target) and cannot be completed soon with guaranteed Customs format compliance.'
            : 'Pengembangan perbaikan WINLINE membutuhkan waktu lama (long-term target) dan belum pasti sesuai format Bea Cukai.',
        'BOD Request': isEn
            ? 'Request BOD approval to enforce operational workflows in Integrated Customs System for SCRAP, MOLD, MACHINES, and SPARE PARTS AUTOMATION (not yet available in WINLINE).'
            : 'Memohon BOD mengizinkan RULE proses dengan Integrated Customs System untuk handle pergerakan SCRAP, MOLD, MESIN, dan SPAREPART AUTOMATION yang belum tersedia di WINLINE.',
        'Long-Term Roadmap': isEn
            ? 'Once all modules are ready in WINLINE ERP, full end-to-end integration from WINLINE will be executed.'
            : 'Jika sudah ready semua di WINLINE, akan dilakukan integrasi sepenuhnya dari WINLINE.'
    }];
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(fpSheet), '1B_Future_Plan_BOD');

    const sumAju = rpt.aju_summary.map(s => ({
        'Plant': s.plant, 'Entity': s.plant_name, 'Legacy DB': s.db5_name,
        'AJUs MySQL 5': s.m5_ajus, 'Rows MySQL 5': s.m5_rows,
        'AJUs MySQL 8': s.m8_ajus, 'Rows MySQL 8': s.m8_rows,
        'New AJUs Added': s.new_ajus, 'New Rows Added': s.new_rows
    }));
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(sumAju), '2A_AJU_Summary');

    const newAjuSheet = rpt.new_ajus.map((a, i) => ({
        'No': i + 1, 'Plant': a.cmp_id, 'Status': a.is_today ? 'Latest Pull' : 'Follow-Up',
        'AJU Number': a.nomor_aju, 'BC': a.bc, 'AB': a.ab,
        'Reg No': a.nomor_daftar, 'Reg Date': a.tanggal_daftar,
        'Partner': a.nama_bs, 'Rows': a.row_cnt, 'Total Qty': a.total_qty,
        'CRT_DT / Posted': a.waktu_posted || a.crt_dt
    }));
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(newAjuSheet.length ? newAjuSheet : [{'Info':'No new AJUs'}]), '2B_New_AJUs');

    const klasSheet = rpt.klas_logs.map((k, i) => ({
        'No': i + 1, 'Plant': k.cmp_id, 'Item Code': k.kode_barang, 'Description': k.uraian,
        'Previous KLAS': k.klas_lama, 'New KLAS': k.klas_baru,
        'Reason': k.reason, 'Scope': k.scope, 'Rows Affected': k.rows_affected,
        'User': k.changed_by, 'Date': k.created_at
    }));
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(klasSheet), '3A_KLAS_Logs');

    if (rpt.master_klas_diffs.length) {
        const diffSheet = rpt.master_klas_diffs.map((d, i) => ({
            'No': i + 1, 'Plant': d.cmp_id, 'Item Code': d.kode_barang, 'Description': d.uraian,
            'MySQL 5 KLAS': d.klas_m5, 'MySQL 8 KLAS': d.klas_m8
        }));
        XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(diffSheet), '3B_KLAS_M5_M8_Diff');
    }

    const harmSheet = rpt.harmonize_logs.map((h, i) => ({
        'No': i + 1, 'Plant': h.cmp_id, 'Old Merged Codes': h.old_codes, 'Target Code': h.target_code,
        'Description': h.uraian, 'Affected Tables': h.affected_tbl, 'Rows Updated': h.rows_affected,
        'User': h.changed_by, 'Date': h.created_at
    }));
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(harmSheet), '4_Harmonize_Merges');

    XLSX.writeFile(wb, (isEn ? 'Final_Audit_Report_BOD_Customs_' : 'Laporan_Final_Audit_BOD_BeaCukai_') + new Date().toISOString().slice(0,10) + '.xlsx');
}

document.addEventListener('DOMContentLoaded', () => {
    const savedTheme = localStorage.getItem('framas_theme');
    if (savedTheme) document.documentElement.setAttribute('data-theme', savedTheme);
    applyLang();
    loadReport();
});
</script>
</body>
</html>
