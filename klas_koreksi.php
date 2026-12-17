<?php
/**
 * CEISA 4.0 - Halaman Khusus Penyelarasan & Koreksi Konflik Klasifikasi (KLAS)
 * Mendeteksi inkonsistensi KLAS lintas plant (bc_material), sinkronisasi otomatis
 * ke tabel transaksi (bc_1ab2, bc_1ab, bc_issue2, bc_issue_dept_req_dtl, bc_material_approval),
 * dan mencatat riwayat perubahan ke tabel audit log (bc_klas_log).
 * 
 * Fitur:
 * - Tab 1: Deteksi & Koreksi Konflik Multi-Plant (554 kode barang)
 * - Tab 2: Inkonsistensi Transaksi (bc_1ab2 vs bc_material)
 * - Tab 3: Riwayat Perubahan & Audit Trail (bc_klas_log)
 * - Dukungan Edit Satuan (Single) & Massal (Bulk Apply)
 * - Auto-Resolve Rekomendasi Mayoritas Plant
 * - Bilingual (English & Indonesian)
 * - Light & Dark Mode
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
@set_time_limit(300);
@ini_set('max_execution_time', '300');
@ini_set('memory_limit', '512M');

$isAjaxReq = !empty($_REQUEST['action']);
if ($isAjaxReq) {
    if (!ob_get_level()) {
        ob_start();
    }
    register_shutdown_function(function () {
        $err = error_get_last();
        if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode([
                'status'  => 'ERROR',
                'message' => 'Server error saat sinkronisasi: ' . $err['message']
            ]);
        }
    });
}
require_once __DIR__ . '/koneksi.php';

// Pastikan tabel audit log bc_klas_log ada
$koneksi->query("CREATE TABLE IF NOT EXISTS bc_klas_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    cmp_id VARCHAR(30) NOT NULL DEFAULT 'SYSTEM',
    kode_barang VARCHAR(100) NOT NULL,
    uraian VARCHAR(255) NULL,
    klas_lama TEXT NULL,
    klas_baru VARCHAR(50) NOT NULL,
    affected_tables TEXT NULL,
    total_affected_rows INT DEFAULT 0,
    scope VARCHAR(30) DEFAULT 'all_plants',
    changed_by VARCHAR(50) NOT NULL,
    user_ip VARCHAR(50) NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_kode (kode_barang),
    INDEX idx_cmp (cmp_id),
    INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Auto-migration: Pastikan kolom reason tersedia di bc_klas_log
$colCheckReason = $koneksi->query("SHOW COLUMNS FROM bc_klas_log LIKE 'reason'");
if ($colCheckReason && $colCheckReason->num_rows === 0) {
    $koneksi->query("ALTER TABLE bc_klas_log ADD COLUMN reason VARCHAR(255) NULL AFTER klas_baru");
}

// Auto-migration: Pastikan kolom Old_Klas tersedia di bc_material
$colCheckKlas = $koneksi->query("SHOW COLUMNS FROM bc_material LIKE 'Old_Klas'");
if ($colCheckKlas && $colCheckKlas->num_rows === 0) {
    $koneksi->query("ALTER TABLE bc_material ADD COLUMN Old_Klas VARCHAR(100) NULL AFTER KLAS");
}

// Identifikasi user & sesi
$currentUser = $_SESSION['user_id'] ?? ($_SESSION['user_name'] ?? ($_SESSION['username'] ?? 'SYSTEM'));
$sessionCmpId = $_SESSION['company_cmp_id'] ?? ($_SESSION['cmp_id'] ?? ($_GET['cmp_id'] ?? 'ALL'));
$clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

// Ambil referensi klasifikasi resmi dari bc_tipe
$standardKlasList = [];
$validKlasMap = [];
$qTipe = $koneksi->query("SELECT * FROM bc_tipe WHERE NOT grp IN ('FA', 'Consumables') ORDER BY idx");
if ($qTipe) {
    while ($t = $qTipe->fetch_assoc()) {
        $tipeVal = trim($t['tipe']);
        if (!empty($tipeVal) && $tipeVal !== '-- SEMUA KLAS --') {
            $standardKlasList[] = $tipeVal;
            $validKlasMap[$tipeVal] = true;
        }
    }
}
if (empty($standardKlasList)) {
    $standardKlasList = [
        'Raw Materials', 'Finished Goods', 'Work In Progress', 'Sparepart',
        'Factory Equipment', 'Mold', 'Tools', 'Machine', 'Supporting Material', 'Wastes'
    ];
    foreach ($standardKlasList as $sk) $validKlasMap[$sk] = true;
}

$action = $_REQUEST['action'] ?? '';

// =========================================================================
// 1. AJAX: GET CONFLICTS (DETEKSI KONFLIK KLAS LINTAS PLANT & TRANSAKSI)
// =========================================================================
if ($action === 'get_conflicts') {
    header('Content-Type: application/json; charset=utf-8');

    $cmpFilter = trim($_GET['cmp_id'] ?? $sessionCmpId);
    $search = trim($_GET['q'] ?? '');
    $filterKlas = trim($_GET['klas'] ?? '');

    // 1. Query kode barang yang memiliki lebih dari 1 KLAS di bc_material
    $sqlConflicts = "
        SELECT 
            m.KODE_BARANG,
            MAX(m.URAIAN) as URAIAN,
            MAX(m.KODE_SATUAN) as SATUAN,
            COUNT(DISTINCT m.KLAS) as cnt_klas,
            GROUP_CONCAT(DISTINCT m.KLAS ORDER BY m.KLAS SEPARATOR ', ') as unique_klas,
            GROUP_CONCAT(CONCAT(m.cmp_id, ':', m.KLAS) ORDER BY m.cmp_id SEPARATOR ' | ') as plant_details,
            GROUP_CONCAT(DISTINCT NULLIF(m.Old_Klas, '') SEPARATOR ', ') as old_klas_history,
            COUNT(*) as total_master_rows
        FROM bc_material m
        WHERE m.KLAS IS NOT NULL AND TRIM(m.KLAS) != '' AND TRIM(m.KLAS) != '-'
        GROUP BY m.KODE_BARANG
        HAVING cnt_klas > 1
        ORDER BY total_master_rows DESC, m.KODE_BARANG ASC
    ";

    $res = $koneksi->query($sqlConflicts);
    $items = [];
    $escapedCodes = [];

    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $kode = $r['KODE_BARANG'];

            // Parse plant details
            $plantMap = [];
            $klasFrequency = [];
            $parts = explode(' | ', $r['plant_details']);
            foreach ($parts as $p) {
                $sub = explode(':', $p, 2);
                if (count($sub) === 2) {
                    $pPlant = trim($sub[0]);
                    $pKlas = trim($sub[1]);
                    $plantMap[$pPlant] = $pKlas;
                    $klasFrequency[$pKlas] = ($klasFrequency[$pKlas] ?? 0) + 1;
                }
            }

            // Jika filter plant aktif dan kode ini tidak terdaftar di plant tersebut, lewati
            if (!empty($cmpFilter) && $cmpFilter !== 'ALL' && !isset($plantMap[$cmpFilter])) {
                continue;
            }

            // Jika filter KLAS aktif dan kode ini tidak memiliki KLAS tersebut, lewati
            if (!empty($filterKlas) && !isset($klasFrequency[$filterKlas])) {
                continue;
            }

            // Filter teks (search)
            if (!empty($search)) {
                $sLow = strtolower($search);
                if (strpos(strtolower($kode), $sLow) === false && strpos(strtolower($r['URAIAN'] ?? ''), $sLow) === false) {
                    continue;
                }
            }

            // Tentukan rekomendasi mayoritas
            arsort($klasFrequency);
            $recommendedKlas = array_key_first($klasFrequency);

            $r['plant_map'] = $plantMap;
            $r['klas_freq'] = $klasFrequency;
            $r['recommended_klas'] = $recommendedKlas;
            $r['total_1ab2'] = 0;
            $r['total_issue'] = 0;

            $items[$kode] = $r;
            $escapedCodes[] = "'" . $koneksi->real_escape_string($kode) . "'";
        }
    }

    // 2. Ambil ringkasan transaksi 1AB2 dan Issue untuk kode yang ditemukan
    if (!empty($escapedCodes)) {
        // Query bc_1ab2 count
        $codeStr = implode(',', $escapedCodes);
        $q1ab2 = $koneksi->query("
            SELECT KODE_BARANG, COUNT(*) as cnt 
            FROM bc_1ab2 
            WHERE KODE_BARANG IN ($codeStr) 
            GROUP BY KODE_BARANG
        ");
        if ($q1ab2) {
            while ($t = $q1ab2->fetch_assoc()) {
                if (isset($items[$t['KODE_BARANG']])) {
                    $items[$t['KODE_BARANG']]['total_1ab2'] = (int)$t['cnt'];
                }
            }
        }

        // Query bc_issue2 count
        $qIssue = $koneksi->query("
            SELECT kode_barang, COUNT(*) as cnt 
            FROM bc_issue2 
            WHERE kode_barang IN ($codeStr) 
            GROUP BY kode_barang
        ");
        if ($qIssue) {
            while ($t = $qIssue->fetch_assoc()) {
                if (isset($items[$t['kode_barang']])) {
                    $items[$t['kode_barang']]['total_issue'] = (int)$t['cnt'];
                }
            }
        }
    }

    $itemList = array_values($items);

    // KPI Summary
    $kpiTotalConflicts = count($itemList);
    $kpiMasterRows = array_sum(array_column($itemList, 'total_master_rows'));
    $kpiTotal1ab2 = array_sum(array_column($itemList, 'total_1ab2'));
    $kpiTotalIssue = array_sum(array_column($itemList, 'total_issue'));
    $kpiAuditCount = $koneksi->query("SELECT COUNT(*) FROM bc_klas_log")->fetch_row()[0] ?? 0;

    echo json_encode([
        'status' => 'OK',
        'count'  => $kpiTotalConflicts,
        'data'   => $itemList,
        'kpi'    => [
            'total_conflicts'  => $kpiTotalConflicts,
            'master_rows'      => $kpiMasterRows,
            'total_tx'         => $kpiTotal1ab2 + $kpiTotalIssue,
            'total_1ab2'       => $kpiTotal1ab2,
            'total_issue'      => $kpiTotalIssue,
            'total_corrected'  => (int)$kpiAuditCount
        ]
    ]);
    exit;
}

// =========================================================================
// 2. AJAX: GET 1AB2 ISSUES (INKONSISTENSI TRANSAKSI BC_1AB2)
// =========================================================================
if ($action === 'get_1ab2_issues') {
    header('Content-Type: application/json; charset=utf-8');

    $cmpFilter = trim($_GET['cmp_id'] ?? $sessionCmpId);
    $search    = trim($_GET['q'] ?? '');

    $where = ["(t.KLAS IS NULL OR TRIM(t.KLAS) = '' OR TRIM(t.KLAS) = '-' OR t.KLAS != m.KLAS)"];
    if (!empty($cmpFilter) && $cmpFilter !== 'ALL') {
        $escCmp = $koneksi->real_escape_string($cmpFilter);
        $where[] = "(t.cmp_id = '$escCmp' OR t.cmp_id = '')";
    }
    if (!empty($search)) {
        $s = $koneksi->real_escape_string($search);
        $where[] = "(t.KODE_BARANG LIKE '%$s%' OR t.URAIAN LIKE '%$s%' OR t.NOMOR_DAFTAR LIKE '%$s%')";
    }
    $whereSql = "WHERE " . implode(' AND ', $where);

    $sql = "
        SELECT 
            t.cmp_id, t.BC, t.NOMOR_DAFTAR, t.TANGGAL_DAFTAR, t.NO_BUKTI,
            t.SERI_BARANG, t.KODE_BARANG, t.URAIAN, t.POS_TARIF, t.UNIT, t.QTY,
            t.KLAS as tx_klas,
            m.KLAS as master_klas
        FROM bc_1ab2 t
        LEFT JOIN bc_material m ON t.KODE_BARANG = m.KODE_BARANG AND (t.cmp_id = m.cmp_id OR t.cmp_id = '')
        $whereSql
        ORDER BY t.TANGGAL_DAFTAR DESC, t.NOMOR_DAFTAR DESC
        LIMIT 1000
    ";

    $res = $koneksi->query($sql);
    $data = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $data[] = $r;
        }
    }

    echo json_encode([
        'status' => 'OK',
        'count'  => count($data),
        'data'   => $data
    ]);
    exit;
}

// =========================================================================
// 3. AJAX: GET AUDIT LOG (RIWAYAT PERUBAHAN BC_KLAS_LOG)
// =========================================================================
if ($action === 'get_audit_log') {
    header('Content-Type: application/json; charset=utf-8');

    $search = trim($_GET['q'] ?? '');
    $where = [];
    if (!empty($search)) {
        $s = $koneksi->real_escape_string($search);
        $where[] = "(kode_barang LIKE '%$s%' OR uraian LIKE '%$s%' OR changed_by LIKE '%$s%' OR klas_baru LIKE '%$s%' OR IFNULL(reason, '') LIKE '%$s%')";
    }
    $whereSql = !empty($where) ? "WHERE " . implode(' AND ', $where) : "";

    $sql = "SELECT * FROM bc_klas_log $whereSql ORDER BY created_at DESC LIMIT 500";
    $res = $koneksi->query($sql);
    $data = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $data[] = $r;
        }
    }

    echo json_encode([
        'status' => 'OK',
        'count'  => count($data),
        'data'   => $data
    ]);
    exit;
}

// =========================================================================
// 4. AJAX: APPLY SINGLE KLAS CORRECTION
// =========================================================================
if ($action === 'apply_single_klas') {
    header('Content-Type: application/json; charset=utf-8');

    $kodeBarang = trim($_POST['kode_barang'] ?? '');
    $newKlas    = trim($_POST['klas'] ?? '');
    $scope      = trim($_POST['scope'] ?? 'all_plants'); // 'all_plants' or specific cmp_id
    $syncTx     = intval($_POST['sync_tx'] ?? 1);

    if (empty($kodeBarang)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Kode Barang tidak boleh kosong.']);
        exit;
    }
    if (empty($newKlas) || $newKlas === '-') {
        echo json_encode(['status' => 'ERROR', 'message' => 'Pilihan Klasifikasi tidak boleh kosong atau bernilai "-".']);
        exit;
    }
    if (!isset($validKlasMap[$newKlas])) {
        echo json_encode(['status' => 'ERROR', 'message' => "Klasifikasi '$newKlas' tidak valid dalam referensi Bea Cukai (bc_tipe)."]);
        exit;
    }

    $koneksi->begin_transaction();
    try {
        // Ambil data lama bc_material
        $escKode = $koneksi->real_escape_string($kodeBarang);
        $qOld = $koneksi->query("SELECT cmp_id, KLAS, URAIAN FROM bc_material WHERE KODE_BARANG = '$escKode'");
        $oldDetails = [];
        $uraian = '';
        if ($qOld) {
            while ($ro = $qOld->fetch_assoc()) {
                $oldDetails[] = "{$ro['cmp_id']}:{$ro['KLAS']}";
                if (empty($uraian) && !empty($ro['URAIAN'])) {
                    $uraian = $ro['URAIAN'];
                }
            }
        }
        $oldKlasStr = !empty($oldDetails) ? implode(' | ', $oldDetails) : '-';

        $affectedMat = 0;
        $affected1ab2 = 0;
        $affected1ab = 0;
        $affectedIssue = 0;
        $affectedDeptReq = 0;
        $affectedAppr = 0;

        // 1. Update bc_material (simpan klas lama ke Old_Klas jika berbeda)
        if ($scope === 'all_plants') {
            $stmtMat = $koneksi->prepare("UPDATE bc_material SET Old_Klas = IF(KLAS != ? AND (Old_Klas IS NULL OR Old_Klas = ''), KLAS, Old_Klas), KLAS = ?, TGL_UPDATE = NOW(), USER_ID = ? WHERE KODE_BARANG = ?");
            $stmtMat->bind_param("ssss", $newKlas, $newKlas, $currentUser, $kodeBarang);
        } else {
            $stmtMat = $koneksi->prepare("UPDATE bc_material SET Old_Klas = IF(KLAS != ? AND (Old_Klas IS NULL OR Old_Klas = ''), KLAS, Old_Klas), KLAS = ?, TGL_UPDATE = NOW(), USER_ID = ? WHERE KODE_BARANG = ? AND cmp_id = ?");
            $stmtMat->bind_param("sssss", $newKlas, $newKlas, $currentUser, $kodeBarang, $scope);
        }
        $stmtMat->execute();
        $affectedMat = $stmtMat->affected_rows;
        $stmtMat->close();

        // 2. Sinkronisasi ke tabel transaksi jika diaktifkan
        if ($syncTx) {
            // bc_1ab2
            if ($scope === 'all_plants') {
                $stmt1ab2 = $koneksi->prepare("UPDATE bc_1ab2 SET KLAS = ? WHERE KODE_BARANG = ?");
                $stmt1ab2->bind_param("ss", $newKlas, $kodeBarang);
            } else {
                $stmt1ab2 = $koneksi->prepare("UPDATE bc_1ab2 SET KLAS = ? WHERE KODE_BARANG = ? AND cmp_id = ?");
                $stmt1ab2->bind_param("sss", $newKlas, $kodeBarang, $scope);
            }
            $stmt1ab2->execute();
            $affected1ab2 = $stmt1ab2->affected_rows;
            $stmt1ab2->close();

            // bc_1ab
            if ($scope === 'all_plants') {
                $stmt1ab = $koneksi->prepare("UPDATE bc_1ab SET KLAS = ? WHERE KODE_BARANG = ?");
                $stmt1ab->bind_param("ss", $newKlas, $kodeBarang);
            } else {
                $stmt1ab = $koneksi->prepare("UPDATE bc_1ab SET KLAS = ? WHERE KODE_BARANG = ? AND cmp_id = ?");
                $stmt1ab->bind_param("sss", $newKlas, $kodeBarang, $scope);
            }
            $stmt1ab->execute();
            $affected1ab = $stmt1ab->affected_rows;
            $stmt1ab->close();

            // bc_issue2
            if ($scope === 'all_plants') {
                $stmtIss = $koneksi->prepare("UPDATE bc_issue2 SET klas = ? WHERE kode_barang = ?");
                $stmtIss->bind_param("ss", $newKlas, $kodeBarang);
            } else {
                $stmtIss = $koneksi->prepare("UPDATE bc_issue2 SET klas = ? WHERE kode_barang = ? AND cmp_id = ?");
                $stmtIss->bind_param("sss", $newKlas, $kodeBarang, $scope);
            }
            $stmtIss->execute();
            $affectedIssue = $stmtIss->affected_rows;
            $stmtIss->close();

            // bc_issue_dept_req_dtl
            if ($scope === 'all_plants') {
                $stmtReq = $koneksi->prepare("UPDATE bc_issue_dept_req_dtl SET klas = ? WHERE kode_barang = ?");
                $stmtReq->bind_param("ss", $newKlas, $kodeBarang);
            } else {
                $stmtReq = $koneksi->prepare("UPDATE bc_issue_dept_req_dtl SET klas = ? WHERE kode_barang = ? AND cmp_id = ?");
                $stmtReq->bind_param("sss", $newKlas, $kodeBarang, $scope);
            }
            $stmtReq->execute();
            $affectedDeptReq = $stmtReq->affected_rows;
            $stmtReq->close();

            // bc_material_approval
            if ($scope === 'all_plants') {
                $stmtAppr = $koneksi->prepare("UPDATE bc_material_approval SET klas = ? WHERE kode_internal = ?");
                $stmtAppr->bind_param("ss", $newKlas, $kodeBarang);
            } else {
                $stmtAppr = $koneksi->prepare("UPDATE bc_material_approval SET klas = ? WHERE kode_internal = ? AND cmp_id = ?");
                $stmtAppr->bind_param("sss", $newKlas, $kodeBarang, $scope);
            }
            $stmtAppr->execute();
            $affectedAppr = $stmtAppr->affected_rows;
            $stmtAppr->close();
        }

        $affectedTables = [
            'bc_material' => $affectedMat,
            'bc_1ab2' => $affected1ab2,
            'bc_1ab' => $affected1ab,
            'bc_issue2' => $affectedIssue,
            'bc_issue_dept_req_dtl' => $affectedDeptReq,
            'bc_material_approval' => $affectedAppr
        ];
        $totalAffected = array_sum($affectedTables);
        $affectedJson = json_encode($affectedTables);

        // 3. Catat ke tabel audit log bc_klas_log
        $logCmp = ($scope === 'all_plants') ? 'ALL' : $scope;
        $stmtLog = $koneksi->prepare("
            INSERT INTO bc_klas_log 
            (cmp_id, kode_barang, uraian, klas_lama, klas_baru, affected_tables, total_affected_rows, scope, changed_by, user_ip, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmtLog->bind_param("ssssssisss", $logCmp, $kodeBarang, $uraian, $oldKlasStr, $newKlas, $affectedJson, $totalAffected, $scope, $currentUser, $clientIp);
        $stmtLog->execute();
        $stmtLog->close();

        $koneksi->commit();

        echo json_encode([
            'status'          => 'OK',
            'message'         => "Klasifikasi untuk item '$kodeBarang' berhasil diseragamkan menjadi '$newKlas'!",
            'kode_barang'     => $kodeBarang,
            'new_klas'        => $newKlas,
            'affected_tables' => $affectedTables,
            'total_affected'  => $totalAffected
        ]);
    } catch (Throwable $e) {
        @$koneksi->rollback();
        if (ob_get_level() > 0) ob_clean();
        echo json_encode([
            'status'  => 'ERROR',
            'message' => 'Gagal memperbarui klasifikasi: ' . $e->getMessage()
        ]);
    }
    exit;
}

// =========================================================================
// 5. AJAX: APPLY BULK KLAS CORRECTION (MASSAL TERPILIH)
// =========================================================================
if ($action === 'apply_bulk_klas') {
    header('Content-Type: application/json; charset=utf-8');

    $itemsJson  = $_POST['items'] ?? '[]'; // Array of {kode_barang, klas}
    $scope      = trim($_POST['scope'] ?? 'all_plants');
    $syncTx     = intval($_POST['sync_tx'] ?? 1);
    $itemsList  = json_decode($itemsJson, true);

    if (!is_array($itemsList) || empty($itemsList)) {
        echo json_encode(['status' => 'ERROR', 'message' => 'Tidak ada item yang dipilih untuk diperbarui.']);
        exit;
    }

    $koneksi->begin_transaction();
    $successCount = 0;
    $grandTotalRows = 0;

    try {
        foreach ($itemsList as $it) {
            $kode = trim($it['kode_barang'] ?? '');
            $targetKlas = trim($it['klas'] ?? '');

            if (empty($kode) || empty($targetKlas) || !isset($validKlasMap[$targetKlas])) {
                continue;
            }

            // Ambil data lama
            $escKode = $koneksi->real_escape_string($kode);
            $qOld = $koneksi->query("SELECT cmp_id, KLAS, URAIAN FROM bc_material WHERE KODE_BARANG = '$escKode'");
            $oldDetails = [];
            $uraian = '';
            if ($qOld) {
                while ($ro = $qOld->fetch_assoc()) {
                    $oldDetails[] = "{$ro['cmp_id']}:{$ro['KLAS']}";
                    if (empty($uraian) && !empty($ro['URAIAN'])) $uraian = $ro['URAIAN'];
                }
            }
            $oldKlasStr = !empty($oldDetails) ? implode(' | ', $oldDetails) : '-';

            // 1. Update bc_material (simpan klas lama ke Old_Klas jika berbeda)
            if ($scope === 'all_plants') {
                $stmtMat = $koneksi->prepare("UPDATE bc_material SET Old_Klas = IF(KLAS != ? AND (Old_Klas IS NULL OR Old_Klas = ''), KLAS, Old_Klas), KLAS = ?, TGL_UPDATE = NOW(), USER_ID = ? WHERE KODE_BARANG = ?");
                $stmtMat->bind_param("ssss", $targetKlas, $targetKlas, $currentUser, $kode);
            } else {
                $stmtMat = $koneksi->prepare("UPDATE bc_material SET Old_Klas = IF(KLAS != ? AND (Old_Klas IS NULL OR Old_Klas = ''), KLAS, Old_Klas), KLAS = ?, TGL_UPDATE = NOW(), USER_ID = ? WHERE KODE_BARANG = ? AND cmp_id = ?");
                $stmtMat->bind_param("sssss", $targetKlas, $targetKlas, $currentUser, $kode, $scope);
            }
            $stmtMat->execute();
            $matRows = $stmtMat->affected_rows;
            $stmtMat->close();

            $ab2Rows = 0;
            $abRows = 0;
            $issueRows = 0;

            if ($syncTx) {
                // bc_1ab2
                if ($scope === 'all_plants') {
                    $stmt1ab2 = $koneksi->prepare("UPDATE bc_1ab2 SET KLAS = ? WHERE KODE_BARANG = ?");
                    $stmt1ab2->bind_param("ss", $targetKlas, $kode);
                } else {
                    $stmt1ab2 = $koneksi->prepare("UPDATE bc_1ab2 SET KLAS = ? WHERE KODE_BARANG = ? AND cmp_id = ?");
                    $stmt1ab2->bind_param("sss", $targetKlas, $kode, $scope);
                }
                $stmt1ab2->execute();
                $ab2Rows = $stmt1ab2->affected_rows;
                $stmt1ab2->close();

                // bc_1ab
                if ($scope === 'all_plants') {
                    $stmt1ab = $koneksi->prepare("UPDATE bc_1ab SET KLAS = ? WHERE KODE_BARANG = ?");
                    $stmt1ab->bind_param("ss", $targetKlas, $kode);
                } else {
                    $stmt1ab = $koneksi->prepare("UPDATE bc_1ab SET KLAS = ? WHERE KODE_BARANG = ? AND cmp_id = ?");
                    $stmt1ab->bind_param("sss", $targetKlas, $kode, $scope);
                }
                $stmt1ab->execute();
                $abRows = $stmt1ab->affected_rows;
                $stmt1ab->close();

                // bc_issue2
                if ($scope === 'all_plants') {
                    $stmtIss = $koneksi->prepare("UPDATE bc_issue2 SET klas = ? WHERE kode_barang = ?");
                    $stmtIss->bind_param("ss", $targetKlas, $kode);
                } else {
                    $stmtIss = $koneksi->prepare("UPDATE bc_issue2 SET klas = ? WHERE kode_barang = ? AND cmp_id = ?");
                    $stmtIss->bind_param("sss", $targetKlas, $kode, $scope);
                }
                $stmtIss->execute();
                $issueRows = $stmtIss->affected_rows;
                $stmtIss->close();
            }

            $affectedTables = [
                'bc_material' => $matRows,
                'bc_1ab2'     => $ab2Rows,
                'bc_1ab'      => $abRows,
                'bc_issue2'   => $issueRows
            ];
            $itemTotal = array_sum($affectedTables);
            $grandTotalRows += $itemTotal;

            // Log
            $logCmp = ($scope === 'all_plants') ? 'ALL' : $scope;
            $affectedJson = json_encode($affectedTables);
            $stmtLog = $koneksi->prepare("
                INSERT INTO bc_klas_log 
                (cmp_id, kode_barang, uraian, klas_lama, klas_baru, affected_tables, total_affected_rows, scope, changed_by, user_ip, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmtLog->bind_param("ssssssisss", $logCmp, $kode, $uraian, $oldKlasStr, $targetKlas, $affectedJson, $itemTotal, $scope, $currentUser, $clientIp);
            $stmtLog->execute();
            $stmtLog->close();

            $successCount++;
        }

        $koneksi->commit();

        echo json_encode([
            'status'         => 'OK',
            'updated_items'  => $successCount,
            'affected_rows'  => $grandTotalRows,
            'message'        => "Koreksi massal berhasil! Sebanyak $successCount item kode barang dan $grandTotalRows baris data terkait telah diperbarui!"
        ]);
    } catch (Throwable $e) {
        @$koneksi->rollback();
        if (ob_get_level() > 0) ob_clean();
        echo json_encode([
            'status'  => 'ERROR',
            'message' => 'Gagal update massal: ' . $e->getMessage()
        ]);
    }
    exit;
}

// =========================================================================
// 6. AJAX: SINKRONKAN SEMUA TRANSAKSI BC_1AB2 DARI MASTER BC_MATERIAL
// =========================================================================
if ($action === 'sync_1ab2_from_master') {
    if (ob_get_level() > 0) ob_clean();
    header('Content-Type: application/json; charset=utf-8');

    try {
        // 1. Muat map KLAS master per (cmp_id, KODE_BARANG) secara cepat tanpa mengunci tabel bc_1ab2
        $masterMap = [];
        $fallbackPlants = ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'];
        $qMat = $koneksi->query("SELECT cmp_id, KODE_BARANG, TRIM(COALESCE(KLAS,'')) AS KLAS FROM bc_material WHERE KLAS IS NOT NULL AND TRIM(KLAS) != '' AND TRIM(KLAS) != '-'");
        if ($qMat) {
            while ($rm = $qMat->fetch_assoc()) {
                $masterMap[$rm['cmp_id'] . '||' . $rm['KODE_BARANG']] = $rm['KLAS'];
            }
            $qMat->free();
        }

        // 2. Scan read-only (tanpa lock) pasangan (cmp_id, KODE_BARANG, KLAS) di bc_1ab2 yang berbeda dengan master
        $updates = [];
        $seenUpdateKey = [];
        $qDiff = $koneksi->query("SELECT cmp_id, KODE_BARANG, COALESCE(KLAS,'') AS KLAS FROM bc_1ab2 GROUP BY cmp_id, KODE_BARANG, COALESCE(KLAS,'')");
        if (!$qDiff) {
            throw new Exception("Gagal membaca bc_1ab2: " . $koneksi->error);
        }
        while ($rt = $qDiff->fetch_assoc()) {
            $tCmp  = (string)$rt['cmp_id'];
            $tKode = (string)$rt['KODE_BARANG'];
            $tKlas = (string)$rt['KLAS'];
            $key   = $tCmp . '||' . $tKode;

            $targetKlas = null;
            if (isset($masterMap[$key])) {
                $targetKlas = $masterMap[$key];
            } elseif ($tCmp === '') {
                foreach ($fallbackPlants as $fp) {
                    if (isset($masterMap[$fp . '||' . $tKode])) {
                        $targetKlas = $masterMap[$fp . '||' . $tKode];
                        break;
                    }
                }
            }

            if ($targetKlas !== null && (trim($tKlas) === '' || trim($tKlas) === '-' || $tKlas !== $targetKlas)) {
                $uKey = $tCmp . '||' . $tKode . '||' . $targetKlas;
                if (!isset($seenUpdateKey[$uKey])) {
                    $seenUpdateKey[$uKey] = true;
                    $updates[] = ['cmp' => $tCmp, 'kode' => $tKode, 'klas' => $targetKlas];
                }
            }
        }
        $qDiff->free();
        unset($masterMap, $seenUpdateKey);

        // 3. Eksekusi UPDATE per micro-batch (50 item/transaksi + auto-retry deadlock) agar bebas lock contention & timeout
        $updatedRows = 0;
        $stmtUpd = $koneksi->prepare("UPDATE bc_1ab2 SET KLAS = ? WHERE KODE_BARANG = ? AND cmp_id = ? AND (KLAS IS NULL OR KLAS <> ?)");
        if (!$stmtUpd) {
            throw new Exception("Gagal prepare update bc_1ab2: " . $koneksi->error);
        }

        foreach (array_chunk($updates, 50) as $batch) {
            $attempt = 0;
            while (true) {
                $attempt++;
                $batchUpdated = 0;
                $koneksi->begin_transaction();
                try {
                    foreach ($batch as $u) {
                        $stmtUpd->bind_param("ssss", $u['klas'], $u['kode'], $u['cmp'], $u['klas']);
                        $stmtUpd->execute();
                        $batchUpdated += max(0, (int)$stmtUpd->affected_rows);
                    }
                    $koneksi->commit();
                    $updatedRows += $batchUpdated;
                    break;
                } catch (Throwable $txErr) {
                    @$koneksi->rollback();
                    $isDeadlock = (stripos($txErr->getMessage(), 'Deadlock') !== false || stripos($txErr->getMessage(), 'Lock wait timeout') !== false);
                    if ($isDeadlock && $attempt < 4) {
                        usleep(120000 * $attempt);
                        continue;
                    }
                    throw $txErr;
                }
            }
        }
        $stmtUpd->close();

        // 4. Catat di log audit
        $stmtLog = $koneksi->prepare("
            INSERT INTO bc_klas_log 
            (cmp_id, kode_barang, uraian, klas_lama, klas_baru, affected_tables, total_affected_rows, scope, changed_by, user_ip, created_at)
            VALUES ('ALL', 'SYNC_ALL_1AB2', 'Sinkronisasi Otomatis Transaksi bc_1ab2 dari Master Data Barang', 'Inkonsisten / Kosong', 'Sesuai bc_material', ?, ?, 'all_plants', ?, ?, NOW())
        ");
        if ($stmtLog) {
            $affJson = json_encode(['bc_1ab2' => $updatedRows]);
            $stmtLog->bind_param("siss", $affJson, $updatedRows, $currentUser, $clientIp);
            $stmtLog->execute();
            $stmtLog->close();
        }

        if (ob_get_level() > 0) ob_clean();
        echo json_encode([
            'status'       => 'OK',
            'updated_rows' => $updatedRows,
            'matched_items'=> count($updates),
            'message'      => "Sinkronisasi berhasil! Sebanyak " . number_format($updatedRows, 0, ',', '.') . " baris transaksi di bc_1ab2 telah disesuaikan dengan master barang."
        ]);
    } catch (Throwable $e) {
        @$koneksi->rollback();
        if (ob_get_level() > 0) ob_clean();
        echo json_encode(['status' => 'ERROR', 'message' => 'Gagal sinkronisasi: ' . $e->getMessage()]);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Harmonisasi & Koreksi Konflik Klasifikasi (KLAS) IT Inventory</title>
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
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="/assets/sweetalert2.all.min.js"></script>
    <script src="/assets/sweetalert-theme.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
    <script>if (typeof XLSX === 'undefined') { document.write('<script src="/assets/xlsx.full.min.js"><\/script>'); }</script>
    <style>
        :root, html[data-theme='light'], body[data-theme='light'] {
            --bg-base: #f8fafc;
            --bg-card: #ffffff;
            --border-color: #e2e8f0;
            --border-hover: #cbd5e1;
            --text-heading: #0f172a;
            --text-body: #334155;
            --text-muted: #64748b;
            --primary: #2563eb;
            --primary-hover: #1d4ed8;
            --primary-light: #eff6ff;
            --success: #16a34a;
            --success-light: #f0fdf4;
            --warning: #d97706;
            --warning-light: #fffbeb;
            --danger: #dc2626;
            --danger-light: #fef2f2;
            --purple: #7c3aed;
            --purple-light: #f5f3ff;
            --table-head-bg: #f1f5f9;
            --table-hover: #f8fafc;
            --bg-input: #ffffff;
            --border-input: #cbd5e1;
            --shadow-sm: 0 1px 3px rgba(0,0,0,0.06);
            --shadow-md: 0 4px 6px -1px rgba(0,0,0,0.08), 0 2px 4px -2px rgba(0,0,0,0.06);
            --shadow-lg: 0 10px 15px -3px rgba(0,0,0,0.08);
            color-scheme: light;
        }

        [data-theme='dark'], html[data-theme='dark'], body[data-theme='dark'] {
            --bg-base: #0b1120;
            --bg-card: #1e293b;
            --border-color: #334155;
            --border-hover: #475569;
            --text-heading: #f8fafc;
            --text-body: #cbd5e1;
            --text-muted: #94a3b8;
            --primary: #3b82f6;
            --primary-hover: #60a5fa;
            --primary-light: rgba(59, 130, 246, 0.15);
            --success: #22c55e;
            --success-light: rgba(34, 197, 94, 0.15);
            --warning: #f59e0b;
            --warning-light: rgba(245, 158, 11, 0.15);
            --danger: #ef4444;
            --danger-light: rgba(239, 68, 68, 0.15);
            --purple: #a855f7;
            --purple-light: rgba(168, 85, 247, 0.15);
            --table-head-bg: #162032;
            --table-hover: #243248;
            --bg-input: #0f172a;
            --border-input: #475569;
            --shadow-sm: 0 1px 3px rgba(0,0,0,0.3);
            --shadow-md: 0 4px 6px -1px rgba(0,0,0,0.4);
            --shadow-lg: 0 10px 15px -3px rgba(0,0,0,0.5);
            color-scheme: dark;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: 'Poppins', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
        }

        body {
            background-color: var(--bg-base);
            color: var(--text-body);
            font-size: 11.5px;
            line-height: 1.5;
            padding: 16px;
            overflow-x: hidden;
        }

        /* Top Header Card */
        .header-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 12px;
            padding: 18px 22px;
            box-shadow: var(--shadow-sm);
            margin-bottom: 16px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 14px;
        }

        .header-left {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .header-icon {
            width: 44px;
            height: 44px;
            border-radius: 10px;
            background: linear-gradient(135deg, #7c3aed, #2563eb);
            display: flex;
            align-items: center;
            justify-content: center;
            color: #fff;
            font-size: 20px;
            box-shadow: 0 4px 10px rgba(124, 58, 237, 0.3);
        }

        .header-title-box h1 {
            font-size: 16px;
            font-weight: 700;
            color: var(--text-heading);
            margin-bottom: 2px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .header-title-box p {
            font-size: 11px;
            color: var(--text-muted);
            margin: 0;
        }

        .header-controls {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        /* Lang & Theme toggles */
        .btn-toggle-grp {
            display: inline-flex;
            border-radius: 8px;
            border: 1px solid var(--border-color);
            overflow: hidden;
            background: var(--bg-card);
        }
        .btn-toggle {
            padding: 5px 10px;
            font-size: 10.5px;
            font-weight: 600;
            border: none;
            background: transparent;
            color: var(--text-muted);
            cursor: pointer;
            transition: all 0.2s;
        }
        .btn-toggle.active {
            background: var(--primary);
            color: #ffffff;
        }

        /* KPI Cards Grid */
        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 12px;
            margin-bottom: 16px;
        }

        .kpi-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 10px;
            padding: 14px 16px;
            box-shadow: var(--shadow-sm);
            display: flex;
            align-items: center;
            gap: 14px;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        .kpi-card:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-md);
        }

        .kpi-icon-box {
            width: 42px;
            height: 42px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            flex-shrink: 0;
        }
        .kpi-icon-danger { background: var(--danger-light); color: var(--danger); }
        .kpi-icon-warning { background: var(--warning-light); color: var(--warning); }
        .kpi-icon-primary { background: var(--primary-light); color: var(--primary); }
        .kpi-icon-success { background: var(--success-light); color: var(--success); }

        .kpi-details {
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .kpi-value {
            font-size: 20px;
            font-weight: 700;
            color: var(--text-heading);
            line-height: 1.1;
        }
        .kpi-label {
            font-size: 10.5px;
            font-weight: 600;
            color: var(--text-body);
            margin-top: 2px;
        }
        .kpi-sub {
            font-size: 9.5px;
            color: var(--text-muted);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        /* Main Navigation Tabs */
        .nav-tabs-wrapper {
            display: flex;
            align-items: center;
            gap: 6px;
            border-bottom: 1px solid var(--border-color);
            margin-bottom: 16px;
            padding-bottom: 2px;
        }
        .tab-btn {
            background: transparent;
            border: none;
            outline: none;
            padding: 9px 16px;
            font-size: 11.5px;
            font-weight: 600;
            color: var(--text-muted);
            cursor: pointer;
            border-radius: 8px 8px 0 0;
            display: flex;
            align-items: center;
            gap: 7px;
            position: relative;
            transition: all 0.2s;
        }
        .tab-btn:hover {
            color: var(--primary);
            background: var(--primary-light);
        }
        .tab-btn.active {
            color: var(--primary);
            font-weight: 700;
        }
        .tab-btn.active::after {
            content: '';
            position: absolute;
            bottom: -3px;
            left: 0;
            right: 0;
            height: 3px;
            background: var(--primary);
            border-radius: 3px 3px 0 0;
        }
        .tab-badge {
            background: var(--danger-light);
            color: var(--danger);
            padding: 1px 6px;
            border-radius: 10px;
            font-size: 9.5px;
            font-weight: 700;
        }
        .tab-badge.blue {
            background: var(--primary-light);
            color: var(--primary);
        }

        /* Filter Toolbar Card */
        .filter-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 10px;
            padding: 12px 16px;
            box-shadow: var(--shadow-sm);
            margin-bottom: 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
        }

        .filter-left {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
            flex: 1;
        }

        .search-box {
            position: relative;
            min-width: 240px;
            flex: 1;
            max-width: 360px;
        }
        .search-box i {
            position: absolute;
            left: 10px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--text-muted);
            font-size: 11px;
        }
        .search-input {
            width: 100%;
            padding: 6px 10px 6px 30px;
            border-radius: 6px;
            border: 1px solid var(--border-input);
            background: var(--bg-input);
            color: var(--text-heading);
            font-size: 11px;
            outline: none;
            transition: border-color 0.2s;
        }
        .search-input:focus {
            border-color: var(--primary);
        }

        .select-filter {
            padding: 6px 10px;
            border-radius: 6px;
            border: 1px solid var(--border-input);
            background: var(--bg-input);
            color: var(--text-heading);
            font-size: 11px;
            outline: none;
            cursor: pointer;
        }

        /* Bulk Action Bar */
        .bulk-bar {
            display: none;
            align-items: center;
            justify-content: space-between;
            background: linear-gradient(135deg, rgba(37, 99, 235, 0.08), rgba(124, 58, 237, 0.08));
            border: 1px solid rgba(37, 99, 235, 0.25);
            border-radius: 10px;
            padding: 10px 16px;
            margin-bottom: 14px;
            animation: fadeIn 0.2s ease-in-out;
        }
        .bulk-bar.visible {
            display: flex;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(-4px); }
            to { opacity: 1; transform: translateY(0); }
        }

        /* Table Card & Elements */
        .table-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 12px;
            overflow: hidden;
            box-shadow: var(--shadow-sm);
            margin-bottom: 20px;
        }

        .table-responsive {
            width: 100%;
            overflow-x: auto;
        }

        table.custom-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
        }

        table.custom-table th {
            background: var(--table-head-bg);
            color: var(--text-muted);
            font-weight: 600;
            text-transform: uppercase;
            font-size: 10px;
            letter-spacing: 0.4px;
            padding: 10px 12px;
            border-bottom: 1px solid var(--border-color);
            text-align: left;
            white-space: nowrap;
        }

        table.custom-table td {
            padding: 10px 12px;
            border-bottom: 1px solid var(--border-color);
            color: var(--text-body);
            vertical-align: middle;
        }

        table.custom-table tbody tr:hover {
            background-color: var(--table-hover);
        }

        /* Badges */
        .badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 2.5px 7px;
            border-radius: 5px;
            font-size: 9.5px;
            font-weight: 600;
            white-space: nowrap;
        }
        .badge-code {
            font-family: 'Consolas', 'Fira Code', monospace;
            background: var(--primary-light);
            color: var(--primary);
            font-weight: 700;
            font-size: 11px;
            padding: 3px 8px;
            border-radius: 4px;
            border: 1px solid rgba(37, 99, 235, 0.2);
        }
        .badge-plant {
            background: var(--table-head-bg);
            border: 1px solid var(--border-color);
            color: var(--text-body);
            font-size: 9.5px;
            padding: 2px 6px;
            border-radius: 4px;
            margin: 2px 2px 2px 0;
            display: inline-block;
        }
        .badge-plant strong {
            color: var(--primary);
        }

        /* Dynamic KLAS Badge Colors */
        .badge-klas {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 9.5px;
            font-weight: 600;
            margin: 1.5px 0;
        }
        .klas-raw { background: rgba(56,158,13,0.12); color: #389e0d; border: 1px solid rgba(56,158,13,0.4); }
        .klas-finished { background: rgba(24,144,255,0.12); color: #1890ff; border: 1px solid rgba(24,144,255,0.4); }
        .klas-wip { background: rgba(114,46,209,0.12); color: #722ed1; border: 1px solid rgba(114,46,209,0.4); }
        .klas-part, .klas-equip, .klas-mold, .klas-tools, .klas-machine { background: rgba(250,140,22,0.12); color: #d46b08; border: 1px solid rgba(250,140,22,0.45); }
        .klas-sample { background: rgba(56,158,13,0.12); color: #389e0d; border: 1px solid rgba(56,158,13,0.4); }
        .klas-waste { background: rgba(108,117,125,0.12); color: #6c757d; border: 1px solid rgba(108,117,125,0.4); }
        .klas-unclass { background: rgba(225,29,72,0.12); color: #e11d48; border: 1px solid rgba(225,29,72,0.4); }

        [data-theme='dark'] .klas-raw { background: rgba(56,158,13,0.2); color: #95de64; border-color: rgba(56,158,13,0.45); }
        [data-theme='dark'] .klas-finished { background: rgba(24,144,255,0.2); color: #69c0ff; border-color: rgba(24,144,255,0.45); }
        [data-theme='dark'] .klas-wip { background: rgba(114,46,209,0.2); color: #b37feb; border-color: rgba(114,46,209,0.45); }
        [data-theme='dark'] .klas-part, [data-theme='dark'] .klas-equip, [data-theme='dark'] .klas-mold, [data-theme='dark'] .klas-tools, [data-theme='dark'] .klas-machine { background: rgba(250,140,22,0.2); color: #ffd591; border-color: rgba(250,140,22,0.45); }
        [data-theme='dark'] .klas-sample { background: rgba(56,158,13,0.2); color: #95de64; border-color: rgba(56,158,13,0.45); }

        .badge-tx {
            background: var(--warning-light);
            color: var(--warning);
            border: 1px solid rgba(217, 119, 6, 0.25);
            font-size: 9.5px;
            font-weight: 600;
            padding: 1.5px 6px;
            border-radius: 4px;
        }

        /* Buttons */
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 6px 12px;
            font-size: 11px;
            font-weight: 600;
            border-radius: 6px;
            border: 1px solid transparent;
            cursor: pointer;
            transition: all 0.2s;
            text-decoration: none;
            white-space: nowrap;
        }
        .btn-primary { background: var(--primary); color: #ffffff; }
        .btn-primary:hover { background: var(--primary-hover); }
        .btn-success { background: var(--success); color: #ffffff; }
        .btn-success:hover { filter: brightness(0.9); }
        .btn-danger { background: var(--danger); color: #ffffff; }
        .btn-danger:hover { filter: brightness(0.9); }
        .btn-purple { background: var(--purple); color: #ffffff; }
        .btn-purple:hover { filter: brightness(0.9); }
        .btn-outline {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            color: var(--text-body);
        }
        .btn-outline:hover {
            background: var(--table-head-bg);
            border-color: var(--border-hover);
        }
        .btn-sm {
            padding: 4px 8px;
            font-size: 10px;
            border-radius: 4px;
        }

        /* Form elements inside table */
        .select-klas-cell {
            padding: 4px 8px;
            border-radius: 6px;
            border: 1px solid var(--border-input);
            background: var(--bg-input);
            color: var(--text-heading);
            font-size: 11px;
            font-weight: 500;
            outline: none;
            width: 100%;
            min-width: 170px;
            cursor: pointer;
        }
        .select-klas-cell:focus {
            border-color: var(--primary);
        }

        /* Empty state */
        .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: var(--text-muted);
        }
        .empty-state i {
            font-size: 40px;
            margin-bottom: 12px;
            opacity: 0.6;
        }
        .empty-state h3 {
            font-size: 14px;
            font-weight: 700;
            color: var(--text-heading);
            margin-bottom: 4px;
        }

        /* Loading Spinner */
        .spinner-box {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            padding: 30px;
            font-size: 12px;
            color: var(--text-muted);
        }
    </style>
</head>
<body>

    <!-- TOP HEADER -->
    <div class="header-card">
        <div class="header-left">
            <div class="header-icon">
                <i class="fa-solid fa-shapes"></i>
            </div>
            <div class="header-title-box">
                <h1 id="lbl_header_title">
                    Harmonisasi & Koreksi Konflik Klasifikasi (KLAS)
                    <span class="badge badge-tx" id="badge_version">CEISA 4.0 Pro</span>
                </h1>
                <p id="lbl_header_subtitle">
                    Deteksi inkonsistensi klasifikasi Bea Cukai antar plant (bc_material), seragamkan ke data transaksi (bc_1ab2, bc_issue2), dan pantau riwayat audit log.
                </p>
            </div>
        </div>
        <div class="header-controls">
            <!-- Plant Selector -->
            <label style="font-weight:600; font-size:11px; color:var(--text-muted);" id="lbl_plant_filter">Plant:</label>
            <select class="select-filter" id="sel_plant" onchange="loadActiveTabData()">
                <option value="ALL">🏢 SEMUA PLANT (FRAMAS)</option>
                <option value="FRM-1">FRM-1 (Kenari / Cikarang)</option>
                <option value="FRM-2">FRM-2 (Delta Silicon MM2100)</option>
                <option value="FRM-3">FRM-3 (Plant 3 Delta Silicon 6)</option>
                <option value="PDPLB">PDPLB (PLB MM2100)</option>
            </select>

            <!-- Language Toggle -->
            <div class="btn-toggle-grp">
                <button type="button" class="btn-toggle" id="btn_lang_en" onclick="setLanguage('en')">EN</button>
                <button type="button" class="btn-toggle active" id="btn_lang_id" onclick="setLanguage('id')">ID</button>
            </div>

            <!-- Refresh Button -->
            <button type="button" class="btn btn-outline btn-sm" onclick="loadActiveTabData()" title="Muat Ulang Data">
                <i class="fa-solid fa-rotate-right"></i> <span id="btn_lbl_refresh">Refresh</span>
            </button>
        </div>
    </div>

    <!-- 4 KPI SUMMARY CARDS -->
    <div class="kpi-grid">
        <div class="kpi-card">
            <div class="kpi-icon-box kpi-icon-danger">
                <i class="fa-solid fa-triangle-exclamation"></i>
            </div>
            <div class="kpi-details">
                <div class="kpi-value" id="kpi_conflicts">0</div>
                <div class="kpi-label" id="lbl_kpi_1">Konflik Klasifikasi</div>
                <div class="kpi-sub" id="sub_kpi_1">Kode barang dengan KLAS berbeda antar plant</div>
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-icon-box kpi-icon-warning">
                <i class="fa-solid fa-boxes-stacked"></i>
            </div>
            <div class="kpi-details">
                <div class="kpi-value" id="kpi_master_rows">0</div>
                <div class="kpi-label" id="lbl_kpi_2">Master Terdampak</div>
                <div class="kpi-sub" id="sub_kpi_2">Total baris bc_material lintas plant</div>
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-icon-box kpi-icon-primary">
                <i class="fa-solid fa-receipt"></i>
            </div>
            <div class="kpi-details">
                <div class="kpi-value" id="kpi_tx_rows">0</div>
                <div class="kpi-label" id="lbl_kpi_3">Transaksi Terdampak</div>
                <div class="kpi-sub" id="sub_kpi_3">Baris di bc_1ab2 & bc_issue2</div>
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-icon-box kpi-icon-success">
                <i class="fa-solid fa-clock-rotate-left"></i>
            </div>
            <div class="kpi-details">
                <div class="kpi-value" id="kpi_corrected">0</div>
                <div class="kpi-label" id="lbl_kpi_4">Audit Log Koreksi</div>
                <div class="kpi-sub" id="sub_kpi_4">Riwayat perubahan klasifikasi tersimpan</div>
            </div>
        </div>
    </div>

    <!-- MAIN NAVIGATION TABS -->
    <div class="nav-tabs-wrapper">
        <button type="button" class="tab-btn active" id="tab_btn_conflicts" onclick="switchTab('conflicts')">
            <i class="fa-solid fa-scale-unbalanced"></i>
            <span id="tab_lbl_conflicts">Penyelarasan Konflik Multi-Plant</span>
            <span class="tab-badge" id="tab_badge_conflicts">0</span>
        </button>
        <button type="button" class="tab-btn" id="tab_btn_1ab2" onclick="switchTab('1ab2')">
            <i class="fa-solid fa-file-invoice"></i>
            <span id="tab_lbl_1ab2">Inkonsistensi Transaksi (bc_1ab2)</span>
            <span class="tab-badge blue" id="tab_badge_1ab2">0</span>
        </button>
        <button type="button" class="tab-btn" id="tab_btn_audit" onclick="switchTab('audit')">
            <i class="fa-solid fa-clipboard-list"></i>
            <span id="tab_lbl_audit">Riwayat Perubahan & Audit Trail</span>
            <span class="tab-badge blue" id="tab_badge_audit">0</span>
        </button>
    </div>

    <!-- ========================================================================= -->
    <!-- TAB 1 CONTENT: PENYELARASAN KONFLIK MULTI-PLANT (FOKUS UTAMA USER) -->
    <!-- ========================================================================= -->
    <div id="tab_content_conflicts">
        <!-- Filter Toolbar -->
        <div class="filter-card">
            <div class="filter-left">
                <!-- Search Box -->
                <div class="search-box">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" class="search-input" id="search_conflicts" placeholder="Cari Kode Barang / Uraian..." onkeyup="filterConflictsTable()">
                </div>

                <!-- Filter KLAS -->
                <select class="select-filter" id="filter_klas" onchange="filterConflictsTable()">
                    <option value="">-- Semua Klasifikasi --</option>
                    <?php foreach ($standardKlasList as $sk): ?>
                        <option value="<?= htmlspecialchars($sk) ?>"><?= htmlspecialchars($sk) ?></option>
                    <?php endforeach; ?>
                </select>

                <!-- Filter Transaksi Ada / Tidak -->
                <select class="select-filter" id="filter_tx_status" onchange="filterConflictsTable()">
                    <option value="all">Semua Status Transaksi</option>
                    <option value="has_tx">Terdapat Transaksi (&gt;0 tx)</option>
                    <option value="zero_tx">Tanpa Transaksi (0 tx)</option>
                </select>
            </div>

            <div style="display:flex; align-items:center; gap:8px;">
                <!-- Tombol Ekspor Excel -->
                <button type="button" class="btn btn-success btn-sm" onclick="exportConflictsToExcel()">
                    <i class="fa-solid fa-file-excel"></i> <span id="btn_lbl_exp_conflicts">Ekspor Excel</span>
                </button>
                <!-- Tombol Auto Resolve Semua Rekomendasi Mayoritas -->
                <button type="button" class="btn btn-purple btn-sm" onclick="autoResolveAllMajority()">
                    <i class="fa-solid fa-wand-magic-sparkles"></i>
                    <span id="btn_lbl_auto_resolve">Harmonisasi Otomatis Semua Mayoritas</span>
                </button>
            </div>
        </div>

        <!-- Bulk Action Bar (Muncul bila ada checkbox dicentang) -->
        <div class="bulk-bar" id="bulk_bar">
            <div style="display:flex; align-items:center; gap:10px;">
                <span style="font-weight:700; color:var(--primary); font-size:12px;">
                    <i class="fa-solid fa-check-double"></i> <span id="selected_count">0</span> item dipilih
                </span>
                <span style="color:var(--text-muted); font-size:10.5px;">| Terapkan Klasifikasi Baru:</span>
                <select class="select-filter" id="bulk_target_klas" style="font-weight:600;">
                    <option value="use_recommendation">✨ Gunakan Rekomendasi Mayoritas Tiap Item</option>
                    <?php foreach ($standardKlasList as $sk): ?>
                        <option value="<?= htmlspecialchars($sk) ?>"><?= htmlspecialchars($sk) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display:flex; align-items:center; gap:8px;">
                <button type="button" class="btn btn-primary btn-sm" onclick="applyBulkCorrection()">
                    <i class="fa-solid fa-bolt"></i> Terapkan ke Item Terpilih
                </button>
                <button type="button" class="btn btn-outline btn-sm" onclick="clearSelection()">
                    Batal
                </button>
            </div>
        </div>

        <!-- Table Card -->
        <div class="table-card">
            <div class="table-responsive">
                <table class="custom-table" id="table_conflicts">
                    <thead>
                        <tr>
                            <th style="width:36px; text-align:center;">
                                <input type="checkbox" id="cb_all" onchange="toggleSelectAll(this)">
                            </th>
                            <th style="width:40px; text-align:center;">#</th>
                            <th style="width:160px;" id="th_code">Kode Barang</th>
                            <th id="th_uraian">Uraian / Deskripsi Barang</th>
                            <th style="width:320px;" id="th_current_klas">Variasi KLAS Saat Ini (Per Plant)</th>
                            <th style="width:230px;" id="th_correct_klas">Pilih KLAS yang Benar</th>
                            <th style="width:110px; text-align:center;" id="th_action">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="tbody_conflicts">
                        <tr>
                            <td colspan="7">
                                <div class="spinner-box">
                                    <i class="fa-solid fa-spinner fa-spin"></i>
                                    <span>Memuat daftar konflik klasifikasi...</span>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ========================================================================= -->
    <!-- TAB 2 CONTENT: INKONSISTENSI TRANSAKSI BC_1AB2 -->
    <!-- ========================================================================= -->
    <div id="tab_content_1ab2" style="display:none;">
        <div class="filter-card">
            <div class="filter-left">
                <div class="search-box">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" class="search-input" id="search_1ab2" placeholder="Cari Dokumen / Kode / Bukti..." onkeyup="filter1ab2Table()">
                </div>
            </div>
            <div style="display:flex; align-items:center; gap:8px;">
                <button type="button" class="btn btn-outline btn-sm" onclick="export1ab2ToExcel()">
                    <i class="fa-solid fa-file-excel"></i> <span id="btn_lbl_exp_1ab2">Ekspor Excel</span>
                </button>
                <button type="button" class="btn btn-success btn-sm" onclick="sync1ab2FromMaster()">
                    <i class="fa-solid fa-arrows-rotate"></i>
                    <span id="btn_lbl_sync_1ab2">Sinkronkan Semua Transaksi dari Master Data</span>
                </button>
            </div>
        </div>

        <div class="table-card">
            <div class="table-responsive">
                <table class="custom-table" id="table_1ab2">
                    <thead>
                        <tr>
                            <th style="width:40px; text-align:center;">#</th>
                            <th style="width:60px;">Plant</th>
                            <th style="width:60px;">BC</th>
                            <th style="width:110px;">Nomor Daftar</th>
                            <th style="width:80px;">Tgl Daftar</th>
                            <th style="width:140px;">Kode Barang</th>
                            <th>Uraian Barang</th>
                            <th style="width:120px;">KLAS Transaksi</th>
                            <th style="width:130px;">KLAS Master (Rujukan)</th>
                            <th style="width:100px; text-align:center;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="tbody_1ab2">
                        <tr>
                            <td colspan="10">
                                <div class="spinner-box">
                                    <i class="fa-solid fa-spinner fa-spin"></i>
                                    <span>Memuat transaksi tidak konsisten...</span>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ========================================================================= -->
    <!-- TAB 3 CONTENT: RIWAYAT PERUBAHAN & AUDIT TRAIL -->
    <!-- ========================================================================= -->
    <div id="tab_content_audit" style="display:none;">
        <div class="filter-card">
            <div class="filter-left">
                <div class="search-box">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" class="search-input" id="search_audit" placeholder="Cari Kode Barang / User / Log..." onkeyup="filterAuditTable()">
                </div>
            </div>
            <div style="display:flex; align-items:center; gap:8px;">
                <button type="button" class="btn btn-success btn-sm" onclick="exportAuditLogToExcel()">
                    <i class="fa-solid fa-file-excel"></i> <span id="btn_lbl_exp_audit">Ekspor Log ke Excel</span>
                </button>
                <button type="button" class="btn btn-outline btn-sm" onclick="loadAuditLog()">
                    <i class="fa-solid fa-rotate"></i> Refresh Log
                </button>
            </div>
        </div>

        <div class="table-card">
            <div class="table-responsive">
                <table class="custom-table" id="table_audit">
                    <thead>
                        <tr>
                            <th style="width:40px; text-align:center;">#</th>
                            <th style="width:130px;">Waktu & Tanggal</th>
                            <th style="width:90px;">User</th>
                            <th style="width:140px;">Kode Barang</th>
                            <th>Uraian Barang</th>
                            <th style="width:240px;">Klasifikasi Lama &rarr; Baru</th>
                            <th style="width:140px;">Tabel Terdampak</th>
                            <th style="width:80px; text-align:center;">Total Baris</th>
                        </tr>
                    </thead>
                    <tbody id="tbody_audit">
                        <tr>
                            <td colspan="8">
                                <div class="spinner-box">
                                    <i class="fa-solid fa-spinner fa-spin"></i>
                                    <span>Memuat riwayat audit log...</span>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- JAVASCRIPT LOGIC -->
    <script>
        // Data State
        let rawConflicts = [];
        let raw1ab2 = [];
        let rawAudit = [];
        let currentTab = 'conflicts';
        let currentLang = localStorage.getItem('ceisa_klas_lang') || 'en'; // default English
        const standardKlasList = <?= json_encode($standardKlasList) ?>;

        function escapeHtml(str) {
            if (str === null || str === undefined) return '';
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        // Dictionaries
        const i18n = {
            en: {
                title: "Classification (KLAS) Conflict Correction & Audit Trail",
                subtitle: "Detect Bea Cukai classification discrepancies across plants (bc_material), unify transaction records (bc_1ab2, bc_issue2), and maintain complete audit logs.",
                kpi_1: "Classification Conflicts",
                sub_kpi_1: "Item codes with differing KLAS across plants",
                kpi_2: "Affected Master Rows",
                sub_kpi_2: "Total rows in bc_material across plants",
                kpi_3: "Affected Transactions",
                sub_kpi_3: "Rows in bc_1ab2 & bc_issue2",
                kpi_4: "Audit Log Records",
                sub_kpi_4: "Successfully logged classification adjustments",
                tab_conflicts: "Multi-Plant Conflict Resolution",
                tab_1ab2: "Transaction Inconsistencies (bc_1ab2)",
                tab_audit: "Audit Trail & Change History",
                th_code: "Item Code",
                th_uraian: "Item Description & Unit",
                th_current_klas: "Current KLAS per Plant & Transactions",
                th_correct_klas: "Select Standard KLAS",
                th_action: "Action",
                btn_auto_resolve: "Auto-Harmonize All Majority",
                btn_sync_1ab2: "Synchronize All Transactions from Master",
                search_placeholder: "Search Item Code / Description...",
                apply_single: "Apply",
                apply_bulk: "Apply to Selected",
                rec_label: "(Majority Recommended)",
                empty_conflicts: "Great news! No multi-plant classification conflicts found.",
                confirm_single: "Update classification for {code} to {klas} across all plants and transactions?",
                confirm_bulk: "Update classification for {count} selected items?",
                confirm_auto: "Automatically resolve all {count} items using majority recommendations across all plants and transactions?",
                confirm_sync_1ab2: "Synchronize all mismatched transaction rows in bc_1ab2 with master bc_material?"
            },
            id: {
                title: "Harmonisasi & Koreksi Konflik Klasifikasi (KLAS)",
                subtitle: "Deteksi inkonsistensi klasifikasi Bea Cukai antar plant (bc_material), seragamkan ke data transaksi (bc_1ab2, bc_issue2), dan pantau riwayat audit log.",
                kpi_1: "Konflik Klasifikasi",
                sub_kpi_1: "Kode barang dengan KLAS berbeda antar plant",
                kpi_2: "Master Terdampak",
                sub_kpi_2: "Total baris bc_material lintas plant",
                kpi_3: "Transaksi Terdampak",
                sub_kpi_3: "Baris di bc_1ab2 & bc_issue2",
                kpi_4: "Audit Log Koreksi",
                sub_kpi_4: "Riwayat perubahan klasifikasi tersimpan",
                tab_conflicts: "Penyelarasan Konflik Multi-Plant",
                tab_1ab2: "Inkonsistensi Transaksi (bc_1ab2)",
                tab_audit: "Riwayat Perubahan & Audit Trail",
                th_code: "Kode Barang",
                th_uraian: "Uraian / Deskripsi Barang",
                th_current_klas: "Variasi KLAS Saat Ini (Per Plant)",
                th_correct_klas: "Pilih KLAS yang Benar",
                th_action: "Aksi",
                btn_auto_resolve: "Harmonisasi Otomatis Semua Mayoritas",
                btn_sync_1ab2: "Sinkronkan Semua Transaksi dari Master Data",
                search_placeholder: "Cari Kode Barang / Uraian...",
                apply_single: "Terapkan",
                apply_bulk: "Terapkan ke Terpilih",
                rec_label: "(Rekomendasi Mayoritas)",
                empty_conflicts: "Luar biasa! Tidak ada konflik klasifikasi antar plant yang ditemukan.",
                confirm_single: "Seragamkan klasifikasi item {code} menjadi {klas} di seluruh plant dan transaksi terkait?",
                confirm_bulk: "Terapkan pembaruan klasifikasi untuk {count} item terpilih?",
                confirm_auto: "Harmonisasi otomatis seluruh {count} item sesuai rekomendasi mayoritas di semua plant dan transaksi?",
                confirm_sync_1ab2: "Sinkronkan seluruh data transaksi bc_1ab2 yang tidak konsisten dengan data master bc_material?"
            }
        };

        function t(key, vars = {}) {
            let str = (i18n[currentLang] && i18n[currentLang][key]) || i18n['id'][key] || key;
            for (const [k, v] of Object.entries(vars)) {
                str = str.replace(new RegExp(`\\{${k}\\}`, 'g'), v);
            }
            return str;
        }

        function setLanguage(lang) {
            currentLang = lang;
            localStorage.setItem('ceisa_klas_lang', lang);
            document.getElementById('btn_lang_en').classList.toggle('active', lang === 'en');
            document.getElementById('btn_lang_id').classList.toggle('active', lang === 'id');

            // Apply translations to static labels
            document.getElementById('lbl_header_title').childNodes[0].nodeValue = t('title') + ' ';
            document.getElementById('lbl_header_subtitle').innerText = t('subtitle');
            document.getElementById('lbl_kpi_1').innerText = t('kpi_1');
            document.getElementById('sub_kpi_1').innerText = t('sub_kpi_1');
            document.getElementById('lbl_kpi_2').innerText = t('kpi_2');
            document.getElementById('sub_kpi_2').innerText = t('sub_kpi_2');
            document.getElementById('lbl_kpi_3').innerText = t('kpi_3');
            document.getElementById('sub_kpi_3').innerText = t('sub_kpi_3');
            document.getElementById('lbl_kpi_4').innerText = t('kpi_4');
            document.getElementById('sub_kpi_4').innerText = t('sub_kpi_4');
            document.getElementById('tab_lbl_conflicts').innerText = t('tab_conflicts');
            document.getElementById('tab_lbl_1ab2').innerText = t('tab_1ab2');
            document.getElementById('tab_lbl_audit').innerText = t('tab_audit');
            document.getElementById('th_code').innerText = t('th_code');
            document.getElementById('th_uraian').innerText = t('th_uraian');
            document.getElementById('th_current_klas').innerText = t('th_current_klas');
            document.getElementById('th_correct_klas').innerText = t('th_correct_klas');
            document.getElementById('th_action').innerText = t('th_action');
            document.getElementById('btn_lbl_auto_resolve').innerText = t('btn_auto_resolve');
            document.getElementById('btn_lbl_sync_1ab2').innerText = t('btn_sync_1ab2');
            document.getElementById('search_conflicts').placeholder = t('search_placeholder');

            // Re-render active table
            if (currentTab === 'conflicts') renderConflictsTable(rawConflicts);
            else if (currentTab === '1ab2') render1ab2Table(raw1ab2);
            else if (currentTab === 'audit') renderAuditTable(rawAudit);
        }

        function switchTab(tab) {
            currentTab = tab;
            document.getElementById('tab_btn_conflicts').classList.toggle('active', tab === 'conflicts');
            document.getElementById('tab_btn_1ab2').classList.toggle('active', tab === '1ab2');
            document.getElementById('tab_btn_audit').classList.toggle('active', tab === 'audit');

            document.getElementById('tab_content_conflicts').style.display = (tab === 'conflicts') ? 'block' : 'none';
            document.getElementById('tab_content_1ab2').style.display = (tab === '1ab2') ? 'block' : 'none';
            document.getElementById('tab_content_audit').style.display = (tab === 'audit') ? 'block' : 'none';

            loadActiveTabData();
        }

        function loadActiveTabData() {
            if (currentTab === 'conflicts') loadConflicts();
            else if (currentTab === '1ab2') load1ab2Issues();
            else if (currentTab === 'audit') loadAuditLog();
        }

        function getKlasBadgeClass(klas) {
            if (!klas) return 'klas-waste';
            const k = klas.toLowerCase().trim();
            if (k.includes('raw') || k.includes('sample material') || k.includes('supporting')) return 'klas-raw';
            if (k.includes('finish') || k === 'sample fg' || k === 'claim fg') return 'klas-finished';
            if (k.includes('wip') || k.includes('progress')) return 'klas-wip';
            if (k.includes('part') || k.includes('spare') || k.includes('equip') || k.includes('fact') || k.includes('mold') || k.includes('mould') || k.includes('tool') || k.includes('machine') || k.includes('robot')) return 'klas-mold';
            if (k.includes('unclass')) return 'klas-unclass';
            return 'klas-waste';
        }

        // =========================================================================
        // 1. CONFLICTS RESOLUTION (TAB 1)
        // =========================================================================
        async function loadConflicts() {
            const tbody = document.getElementById('tbody_conflicts');
            tbody.innerHTML = `<tr><td colspan="7"><div class="spinner-box"><i class="fa-solid fa-spinner fa-spin"></i><span>Memuat data konflik...</span></div></td></tr>`;
            
            const plant = document.getElementById('sel_plant').value;
            try {
                const res = await fetch(`klas_koreksi.php?action=get_conflicts&cmp_id=${encodeURIComponent(plant)}&_t=${Date.now()}`);
                const json = await res.json();
                if (json.status === 'OK') {
                    rawConflicts = json.data || [];
                    document.getElementById('kpi_conflicts').innerText = Number(json.kpi.total_conflicts).toLocaleString();
                    document.getElementById('kpi_master_rows').innerText = Number(json.kpi.master_rows).toLocaleString();
                    document.getElementById('kpi_tx_rows').innerText = Number(json.kpi.total_tx).toLocaleString();
                    document.getElementById('kpi_corrected').innerText = Number(json.kpi.total_corrected).toLocaleString();
                    document.getElementById('tab_badge_conflicts').innerText = json.count;

                    renderConflictsTable(rawConflicts);
                } else {
                    tbody.innerHTML = `<tr><td colspan="7" class="empty-state"><i class="fa-solid fa-triangle-exclamation" style="color:var(--danger)"></i><h3>Error</h3><p>${json.message}</p></td></tr>`;
                }
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="7" class="empty-state"><i class="fa-solid fa-circle-exclamation" style="color:var(--danger)"></i><h3>Network Error</h3><p>${err.message}</p></td></tr>`;
            }
        }

        function renderConflictsTable(items) {
            const tbody = document.getElementById('tbody_conflicts');
            if (!items || items.length === 0) {
                tbody.innerHTML = `
                    <tr>
                        <td colspan="7" class="empty-state">
                            <i class="fa-solid fa-circle-check" style="color:var(--success)"></i>
                            <h3>${t('empty_conflicts')}</h3>
                            <p style="font-size:11px;">Semua data klasifikasi kode barang di master telah konsisten dan selaras.</p>
                        </td>
                    </tr>
                `;
                return;
            }

            let html = '';
            items.forEach((it, idx) => {
                const kode = it.KODE_BARANG;
                const uraian = it.URAIAN || '-';
                const satuan = it.SATUAN ? `<span class="badge" style="background:var(--table-head-bg); color:var(--text-muted); font-size:9px;">${it.SATUAN}</span>` : '';
                const recKlas = it.recommended_klas || 'Raw Materials';

                // Plant badges with their respective KLAS
                let plantHtml = '<div style="display:flex; flex-direction:column; gap:2.5px;">';
                for (const [pPlant, pKlas] of Object.entries(it.plant_map || {})) {
                    const badgeClass = getKlasBadgeClass(pKlas);
                    plantHtml += `
                        <div style="display:flex; align-items:center; gap:6px;">
                            <span class="badge-plant"><strong>${pPlant}</strong></span>
                            <span class="badge-klas ${badgeClass}">${pKlas}</span>
                        </div>
                    `;
                }
                plantHtml += '</div>';

                // Transaksi Badge
                let txHtml = '';
                const totalTx = (it.total_1ab2 || 0) + (it.total_issue || 0);
                if (totalTx > 0) {
                    txHtml = `<div style="margin-top:4px;"><span class="badge-tx" title="Total Transaksi Terdampak"><i class="fa-solid fa-receipt"></i> 1AB2: ${Number(it.total_1ab2).toLocaleString()} tx</span></div>`;
                } else {
                    txHtml = `<div style="margin-top:4px;"><span class="badge" style="background:var(--table-head-bg); color:var(--text-muted); font-size:9px;"><i class="fa-solid fa-ban"></i> Belum ada transaksi</span></div>`;
                }

                // Options for target KLAS dropdown
                let optionsHtml = '';
                standardKlasList.forEach(sk => {
                    const isSelected = (sk === recKlas) ? 'selected' : '';
                    const recTag = (sk === recKlas) ? ` ${t('rec_label')}` : '';
                    optionsHtml += `<option value="${sk}" ${isSelected}>${sk}${recTag}</option>`;
                });

                html += `
                    <tr id="row_conf_${idx}">
                        <td style="text-align:center;">
                            <input type="checkbox" class="cb-item" data-code="${kode}" onchange="updateSelectedCount()">
                        </td>
                        <td style="text-align:center; color:var(--text-muted); font-weight:600;">${idx + 1}</td>
                        <td>
                            <div style="display:flex; align-items:center; gap:6px;">
                                <span class="badge-code">${kode}</span>
                                <button type="button" class="btn btn-outline btn-sm" style="padding:2px 5px;" onclick="copyToClipboard('${kode}')" title="Salin Kode">
                                    <i class="fa-regular fa-copy" style="font-size:9px;"></i>
                                </button>
                            </div>
                        </td>
                        <td>
                            <div style="font-weight:600; color:var(--text-heading); font-size:11px;">${uraian}</div>
                            <div style="margin-top:2px;">${satuan}</div>
                        </td>
                        <td>
                            ${plantHtml}
                            ${it.old_klas_history ? `<div style="font-size:9px; color:var(--text-muted); margin-top:3px;" title="Riwayat Klasifikasi Lama"><i class="fa-solid fa-clock-rotate-left"></i> Eks: ${escapeHtml(it.old_klas_history)}</div>` : ''}
                            ${txHtml}
                        </td>
                        <td>
                            <select class="select-klas-cell" id="sel_klas_${idx}">
                                ${optionsHtml}
                            </select>
                            <div style="font-size:9px; color:var(--text-muted); margin-top:3px;">
                                <i class="fa-solid fa-arrows-to-circle"></i> Seragamkan ke semua plant & transaksi
                            </div>
                        </td>
                        <td style="text-align:center;">
                            <button type="button" class="btn btn-primary btn-sm" onclick="applySingleCorrection('${kode}', 'sel_klas_${idx}', ${idx})">
                                <i class="fa-solid fa-check"></i> ${t('apply_single')}
                            </button>
                        </td>
                    </tr>
                `;
            });

            tbody.innerHTML = html;
            updateSelectedCount();
        }

        function filterConflictsTable() {
            const q = document.getElementById('search_conflicts').value.toLowerCase().trim();
            const klas = document.getElementById('filter_klas').value;
            const txStatus = document.getElementById('filter_tx_status').value;

            const filtered = rawConflicts.filter(it => {
                // Search query
                if (q) {
                    const matchCode = it.KODE_BARANG.toLowerCase().includes(q);
                    const matchDesc = (it.URAIAN || '').toLowerCase().includes(q);
                    if (!matchCode && !matchDesc) return false;
                }
                // Klas filter
                if (klas) {
                    const hasKlas = Object.values(it.plant_map || {}).includes(klas);
                    if (!hasKlas) return false;
                }
                // Tx filter
                const totalTx = (it.total_1ab2 || 0) + (it.total_issue || 0);
                if (txStatus === 'has_tx' && totalTx === 0) return false;
                if (txStatus === 'zero_tx' && totalTx > 0) return false;

                return true;
            });

            renderConflictsTable(filtered);
        }

        function toggleSelectAll(masterCb) {
            const checkboxes = document.querySelectorAll('.cb-item');
            checkboxes.forEach(cb => { cb.checked = masterCb.checked; });
            updateSelectedCount();
        }

        function updateSelectedCount() {
            const checked = document.querySelectorAll('.cb-item:checked');
            const count = checked.length;
            document.getElementById('selected_count').innerText = count;
            document.getElementById('bulk_bar').classList.toggle('visible', count > 0);
        }

        function clearSelection() {
            document.querySelectorAll('.cb-item').forEach(cb => { cb.checked = false; });
            document.getElementById('cb_all').checked = false;
            updateSelectedCount();
        }

        // Apply Single
        async function applySingleCorrection(code, selectId, rowIdx) {
            const targetKlas = document.getElementById(selectId).value;

            const confirmMsg = t('confirm_single', {code: code, klas: targetKlas});
            const ask = await Swal.fire({
                title: 'Konfirmasi Penyelarasan KLAS',
                html: `Apakah Anda yakin ingin menyeragamkan klasifikasi item <br><strong style="color:var(--primary); font-family:monospace; font-size:14px;">${code}</strong><br>menjadi <strong style="color:var(--success); font-size:14px;">${targetKlas}</strong> di seluruh plant dan transaksi terkait?`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: '<i class="fa-solid fa-check"></i> Ya, Terapkan!',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#2563eb'
            });

            if (!ask.isConfirmed) return;

            Swal.fire({
                title: 'Sedang Memperbarui...',
                html: `Menyelaraskan data master & transaksi untuk <strong>${code}</strong>...`,
                allowOutsideClick: false,
                didOpen: () => { Swal.showLoading(); }
            });

            try {
                const fd = new FormData();
                fd.append('action', 'apply_single_klas');
                fd.append('kode_barang', code);
                fd.append('klas', targetKlas);
                fd.append('scope', 'all_plants');
                fd.append('sync_tx', '1');

                const res = await fetch('klas_koreksi.php', { method: 'POST', body: fd });
                const json = await res.json();

                if (json.status === 'OK') {
                    await Swal.fire({
                        title: 'Berhasil!',
                        html: `
                            <p>${json.message}</p>
                            <div style="margin-top:10px; font-size:11.5px; text-align:left; background:var(--table-head-bg); padding:10px; border-radius:8px;">
                                <strong>Rincian Pembaruan:</strong>
                                <ul>
                                    <li>bc_material: <b>${json.affected_tables.bc_material}</b> baris</li>
                                    <li>bc_1ab2: <b>${json.affected_tables.bc_1ab2}</b> baris</li>
                                    <li>bc_issue2: <b>${json.affected_tables.bc_issue2}</b> baris</li>
                                </ul>
                                <em>Perubahan telah dicatat lengkap di Audit Log.</em>
                            </div>
                        `,
                        icon: 'success'
                    });
                    loadConflicts();
                } else {
                    Swal.fire('Gagal!', json.message, 'error');
                }
            } catch (err) {
                Swal.fire('Error!', err.message, 'error');
            }
        }

        // Apply Bulk
        async function applyBulkCorrection() {
            const checkedBoxes = Array.from(document.querySelectorAll('.cb-item:checked'));
            if (checkedBoxes.length === 0) return;

            const bulkTargetKlas = document.getElementById('bulk_target_klas').value;
            const itemsToUpdate = [];

            checkedBoxes.forEach(cb => {
                const code = cb.getAttribute('data-code');
                let klas = bulkTargetKlas;
                if (bulkTargetKlas === 'use_recommendation') {
                    const found = rawConflicts.find(c => c.KODE_BARANG === code);
                    klas = found ? found.recommended_klas : 'Raw Materials';
                }
                itemsToUpdate.push({ kode_barang: code, klas: klas });
            });

            const ask = await Swal.fire({
                title: 'Konfirmasi Pembaruan Massal',
                html: `Apakah Anda yakin ingin memperbarui klasifikasi untuk <strong>${itemsToUpdate.length} item</strong> terpilih sekaligus ke seluruh plant dan transaksi?`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: `<i class="fa-solid fa-bolt"></i> Ya, Terapkan ke ${itemsToUpdate.length} Item!`,
                cancelButtonText: 'Batal',
                confirmButtonColor: '#2563eb'
            });

            if (!ask.isConfirmed) return;

            Swal.fire({
                title: 'Memproses Pembaruan Massal...',
                html: `Menyelaraskan ${itemsToUpdate.length} item...`,
                allowOutsideClick: false,
                didOpen: () => { Swal.showLoading(); }
            });

            try {
                const fd = new FormData();
                fd.append('action', 'apply_bulk_klas');
                fd.append('items', JSON.stringify(itemsToUpdate));
                fd.append('scope', 'all_plants');
                fd.append('sync_tx', '1');

                const res = await fetch('klas_koreksi.php', { method: 'POST', body: fd });
                const json = await res.json();

                if (json.status === 'OK') {
                    await Swal.fire({
                        title: 'Pembaruan Massal Berhasil!',
                        text: json.message,
                        icon: 'success'
                    });
                    clearSelection();
                    loadConflicts();
                } else {
                    Swal.fire('Gagal!', json.message, 'error');
                }
            } catch (err) {
                Swal.fire('Error!', err.message, 'error');
            }
        }

        // Auto Resolve All Majority
        async function autoResolveAllMajority() {
            if (!rawConflicts || rawConflicts.length === 0) return;

            const ask = await Swal.fire({
                title: 'Harmonisasi Otomatis Rekomendasi Mayoritas',
                html: `
                    <div style="font-size:12px; text-align:left; line-height:1.6;">
                        Sistem akan secara cerdas menyeragamkan seluruh <strong style="color:var(--primary);">${rawConflicts.length} item kode barang</strong> yang berkonflik ke klasifikasi mayoritasnya masing-masing.
                        <br><br>
                        <strong>Tindakan yang akan dieksekusi:</strong>
                        <ol style="margin-left:18px;">
                            <li>Update kolom KLAS di tabel master <code>bc_material</code> seluruh plant.</li>
                            <li>Sinkronisasi ke tabel transaksi <code>bc_1ab2</code>, <code>bc_1ab</code>, dan <code>bc_issue2</code>.</li>
                            <li>Mencatat riwayat lengkap masing-masing item ke <code>bc_klas_log</code>.</li>
                        </ol>
                    </div>
                `,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: '<i class="fa-solid fa-wand-magic-sparkles"></i> Ya, Harmonisasi Semua Sekarang!',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#7c3aed'
            });

            if (!ask.isConfirmed) return;

            // Prepare all items using their respective recommended_klas
            const allItems = rawConflicts.map(c => ({
                kode_barang: c.KODE_BARANG,
                klas: c.recommended_klas || 'Raw Materials'
            }));

            Swal.fire({
                title: 'Sedang Menyelaraskan Seluruh Item...',
                html: `Memproses ${allItems.length} item secara massal... Mohon tunggu sebentar.`,
                allowOutsideClick: false,
                didOpen: () => { Swal.showLoading(); }
            });

            try {
                const fd = new FormData();
                fd.append('action', 'apply_bulk_klas');
                fd.append('items', JSON.stringify(allItems));
                fd.append('scope', 'all_plants');
                fd.append('sync_tx', '1');

                const res = await fetch('klas_koreksi.php', { method: 'POST', body: fd });
                const json = await res.json();

                if (json.status === 'OK') {
                    await Swal.fire({
                        title: 'Harmonisasi Tuntas!',
                        html: `
                            <p>${json.message}</p>
                            <div style="margin-top:10px; font-size:11.5px; text-align:left; background:var(--table-head-bg); padding:10px; border-radius:8px;">
                                Total item terselesaikan: <b>${json.updated_items}</b><br>
                                Total baris data terupdate: <b>${json.affected_rows}</b>
                            </div>
                        `,
                        icon: 'success'
                    });
                    loadConflicts();
                } else {
                    Swal.fire('Gagal!', json.message, 'error');
                }
            } catch (err) {
                Swal.fire('Error!', err.message, 'error');
            }
        }

        // =========================================================================
        // 2. TRANSACTION ISSUES (TAB 2)
        // =========================================================================
        async function load1ab2Issues() {
            const tbody = document.getElementById('tbody_1ab2');
            tbody.innerHTML = `<tr><td colspan="10"><div class="spinner-box"><i class="fa-solid fa-spinner fa-spin"></i><span>Memuat transaksi tidak konsisten...</span></div></td></tr>`;
            
            const plant = document.getElementById('sel_plant').value;
            try {
                const res = await fetch(`klas_koreksi.php?action=get_1ab2_issues&cmp_id=${encodeURIComponent(plant)}&_t=${Date.now()}`);
                const json = await res.json();
                if (json.status === 'OK') {
                    raw1ab2 = json.data || [];
                    document.getElementById('tab_badge_1ab2').innerText = json.count;
                    render1ab2Table(raw1ab2);
                } else {
                    tbody.innerHTML = `<tr><td colspan="10" class="empty-state"><i class="fa-solid fa-triangle-exclamation" style="color:var(--danger)"></i><h3>Error</h3><p>${json.message}</p></td></tr>`;
                }
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="10" class="empty-state"><i class="fa-solid fa-circle-exclamation" style="color:var(--danger)"></i><h3>Network Error</h3><p>${err.message}</p></td></tr>`;
            }
        }

        function render1ab2Table(items) {
            const tbody = document.getElementById('tbody_1ab2');
            if (!items || items.length === 0) {
                tbody.innerHTML = `
                    <tr>
                        <td colspan="10" class="empty-state">
                            <i class="fa-solid fa-circle-check" style="color:var(--success)"></i>
                            <h3>Semua Data Transaksi Telah Sinkron!</h3>
                            <p style="font-size:11px;">Tidak ditemukan data transaksi bc_1ab2 dengan KLAS kosong atau tidak cocok dengan master.</p>
                        </td>
                    </tr>
                `;
                return;
            }

            let html = '';
            items.forEach((it, idx) => {
                const txKlas = it.tx_klas ? `<span class="badge-klas ${getKlasBadgeClass(it.tx_klas)}">${it.tx_klas}</span>` : '<span class="badge badge-tx">Kosong / -</span>';
                const matKlas = it.master_klas ? `<span class="badge-klas ${getKlasBadgeClass(it.master_klas)}">${it.master_klas}</span>` : '<span style="color:var(--text-muted);">-</span>';

                html += `
                    <tr>
                        <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                        <td><span class="badge-plant">${it.cmp_id || '-'}</span></td>
                        <td><span class="badge" style="background:var(--primary-light); color:var(--primary); font-weight:700;">BC ${it.BC}</span></td>
                        <td><strong>${it.NOMOR_DAFTAR}</strong></td>
                        <td style="color:var(--text-muted);">${it.TANGGAL_DAFTAR}</td>
                        <td><span class="badge-code">${it.KODE_BARANG}</span></td>
                        <td>${it.URAIAN}</td>
                        <td>${txKlas}</td>
                        <td>${matKlas}</td>
                        <td style="text-align:center;">
                            <button type="button" class="btn btn-outline btn-sm" onclick="syncSingle1ab2Row('${it.KODE_BARANG}', '${it.master_klas || 'Raw Materials'}')">
                                <i class="fa-solid fa-rotate"></i> Sinkron
                            </button>
                        </td>
                    </tr>
                `;
            });

            tbody.innerHTML = html;
        }

        function filter1ab2Table() {
            const q = document.getElementById('search_1ab2').value.toLowerCase().trim();
            if (!q) {
                render1ab2Table(raw1ab2);
                return;
            }
            const filtered = raw1ab2.filter(it => {
                return (it.KODE_BARANG || '').toLowerCase().includes(q) ||
                       (it.URAIAN || '').toLowerCase().includes(q) ||
                       (it.NOMOR_DAFTAR || '').toLowerCase().includes(q);
            });
            render1ab2Table(filtered);
        }

        async function sync1ab2FromMaster() {
            const ask = await Swal.fire({
                title: 'Sinkronisasi Seluruh Transaksi bc_1ab2',
                html: 'Apakah Anda yakin ingin menyinkronkan seluruh nilai KLAS di tabel transaksi <code>bc_1ab2</code> agar sesuai dengan master data <code>bc_material</code>?',
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: '<i class="fa-solid fa-arrows-rotate"></i> Ya, Sinkronkan!',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#16a34a'
            });

            if (!ask.isConfirmed) return;

            Swal.fire({
                title: 'Sedang Sinkronisasi...',
                text: 'Menyelaraskan data transaksi bc_1ab2 dengan master...',
                allowOutsideClick: false,
                didOpen: () => { Swal.showLoading(); }
            });

            try {
                const fd = new FormData();
                fd.append('action', 'sync_1ab2_from_master');
                const res = await fetch('klas_koreksi.php', { method: 'POST', body: fd });
                const rawText = await res.text();
                let json = null;
                try {
                    json = JSON.parse(rawText);
                } catch (parseErr) {
                    const plain = rawText.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
                    throw new Error(`Respon server bukan JSON valid (HTTP ${res.status}): ${plain.slice(0, 220) || parseErr.message}`);
                }

                if (json.status === 'OK') {
                    await Swal.fire('Sinkronisasi Sukses!', json.message, 'success');
                    load1ab2Issues();
                    loadConflicts();
                } else {
                    Swal.fire('Gagal!', json.message, 'error');
                }
            } catch (err) {
                Swal.fire('Error!', err.message, 'error');
            }
        }

        async function syncSingle1ab2Row(kode, targetKlas) {
            applySingleCorrection(kode, null, null);
        }

        // =========================================================================
        // 3. AUDIT LOG (TAB 3)
        // =========================================================================
        async function loadAuditLog() {
            const tbody = document.getElementById('tbody_audit');
            tbody.innerHTML = `<tr><td colspan="8"><div class="spinner-box"><i class="fa-solid fa-spinner fa-spin"></i><span>Memuat riwayat log...</span></div></td></tr>`;
            
            try {
                const res = await fetch(`klas_koreksi.php?action=get_audit_log&_t=${Date.now()}`);
                const json = await res.json();
                if (json.status === 'OK') {
                    rawAudit = json.data || [];
                    document.getElementById('tab_badge_audit').innerText = json.count;
                    renderAuditTable(rawAudit);
                } else {
                    tbody.innerHTML = `<tr><td colspan="8" class="empty-state"><i class="fa-solid fa-triangle-exclamation" style="color:var(--danger)"></i><h3>Error</h3><p>${json.message}</p></td></tr>`;
                }
            } catch (err) {
                tbody.innerHTML = `<tr><td colspan="8" class="empty-state"><i class="fa-solid fa-circle-exclamation" style="color:var(--danger)"></i><h3>Network Error</h3><p>${err.message}</p></td></tr>`;
            }
        }

        function renderAuditTable(items) {
            const tbody = document.getElementById('tbody_audit');
            if (!items || items.length === 0) {
                tbody.innerHTML = `
                    <tr>
                        <td colspan="8" class="empty-state">
                            <i class="fa-solid fa-clock-rotate-left"></i>
                            <h3>Belum Ada Riwayat Perubahan</h3>
                            <p style="font-size:11px;">Semua penyesuaian klasifikasi yang dilakukan pengguna akan otomatis tercatat di sini.</p>
                        </td>
                    </tr>
                `;
                return;
            }

            let html = '';
            items.forEach((it, idx) => {
                let affInfo = '-';
                if (it.affected_tables) {
                    try {
                        const parsed = JSON.parse(it.affected_tables);
                        const parts = [];
                        for (const [tbl, cnt] of Object.entries(parsed)) {
                            if (cnt > 0) parts.push(`${escapeHtml(tbl)}: <b>${cnt}</b>`);
                        }
                        affInfo = parts.join(', ') || '-';
                    } catch(e) { affInfo = escapeHtml(it.affected_tables); }
                }

                html += `
                    <tr>
                        <td style="text-align:center; color:var(--text-muted);">${idx + 1}</td>
                        <td style="color:var(--text-body); font-size:10.5px;">${escapeHtml(it.created_at)}</td>
                        <td><span class="badge" style="background:var(--primary-light); color:var(--primary); font-weight:700;"><i class="fa-solid fa-user"></i> ${escapeHtml(it.changed_by)}</span></td>
                        <td><span class="badge-code">${escapeHtml(it.kode_barang)}</span></td>
                        <td>${escapeHtml(it.uraian || '-')}</td>
                        <td>
                            <div style="font-size:9.5px; color:var(--text-muted);">${escapeHtml(it.klas_lama || '-')}</div>
                            <div style="font-size:11px; font-weight:700; color:var(--success); margin-top:2px;">
                                &rarr; <span class="badge-klas ${getKlasBadgeClass(it.klas_baru)}">${escapeHtml(it.klas_baru)}</span>
                            </div>
                            ${it.reason ? `<div style="font-size:9.5px; color:#08979c; margin-top:2px;">${escapeHtml(it.reason)}</div>` : ''}
                        </td>
                        <td style="font-size:10px;">${affInfo}</td>
                        <td style="text-align:center;"><span class="badge-tx">${Number(it.total_affected_rows).toLocaleString()}</span></td>
                    </tr>
                `;
            });

            tbody.innerHTML = html;
        }

        function filterAuditTable() {
            const q = document.getElementById('search_audit').value.toLowerCase().trim();
            if (!q) {
                renderAuditTable(rawAudit);
                return;
            }
            const filtered = rawAudit.filter(it => {
                return (it.kode_barang || '').toLowerCase().includes(q) ||
                       (it.uraian || '').toLowerCase().includes(q) ||
                       (it.changed_by || '').toLowerCase().includes(q) ||
                       (it.klas_baru || '').toLowerCase().includes(q);
            });
            renderAuditTable(filtered);
        }

        function copyToClipboard(text) {
            navigator.clipboard.writeText(text).then(() => {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: `Kode '${text}' disalin!`,
                    showConfirmButton: false,
                    timer: 1500
                });
            });
        }

        // Export Conflicts to Excel
        function exportConflictsToExcel() {
            if (typeof XLSX === 'undefined') {
                Swal.fire('Info', 'Pustaka Excel sedang dimuat, silakan coba 2 detik lagi.', 'info');
                return;
            }
            if (!rawConflicts || rawConflicts.length === 0) {
                Swal.fire('Info', 'Tidak ada data konflik untuk diekspor.', 'info');
                return;
            }

            const dataRows = rawConflicts.map((c, idx) => {
                const plantDetails = [];
                for (const [p, k] of Object.entries(c.plant_map || {})) {
                    plantDetails.push(`${p}: ${k}`);
                }
                return {
                    'No': idx + 1,
                    'Kode Barang': c.KODE_BARANG,
                    'Uraian / Deskripsi': c.URAIAN || '-',
                    'Satuan': c.SATUAN || '-',
                    'Jumlah KLAS Berbeda': c.cnt_klas,
                    'Daftar KLAS Unik': c.unique_klas,
                    'Rincian Plant & KLAS': plantDetails.join(' | '),
                    'Rekomendasi Mayoritas': c.recommended_klas,
                    'Transaksi bc_1ab2': c.total_1ab2 || 0,
                    'Transaksi Issue': c.total_issue || 0,
                    'Total Transaksi': (c.total_1ab2 || 0) + (c.total_issue || 0)
                };
            });

            const ws = XLSX.utils.json_to_sheet(dataRows);
            ws['!cols'] = [
                {wch: 6}, {wch: 22}, {wch: 45}, {wch: 8}, {wch: 18},
                {wch: 35}, {wch: 55}, {wch: 22}, {wch: 16}, {wch: 16}, {wch: 16}
            ];
            const wb = XLSX.utils.book_new();
            XLSX.utils.book_append_sheet(wb, ws, 'Konflik Klasifikasi');

            const plant = document.getElementById('sel_plant').value;
            const filename = `Konflik_Klasifikasi_KLAS_${plant}_${new Date().toISOString().slice(0, 10)}.xlsx`;
            
            const wbout = XLSX.write(wb, { bookType: 'xlsx', type: 'array' });
            const blob = new Blob([wbout], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
            const blobUrl = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = blobUrl;
            a.download = filename;
            document.body.appendChild(a);
            a.click();
            setTimeout(() => { document.body.removeChild(a); URL.revokeObjectURL(blobUrl); }, 500);

            Swal.fire({
                title: 'Ekspor Berhasil!',
                text: 'File Excel berhasil diunduh: ' + filename,
                icon: 'success',
                timer: 2000,
                showConfirmButton: false
            });
        }

        // Export 1AB2 Inconsistencies to Excel
        function export1ab2ToExcel() {
            if (typeof XLSX === 'undefined') {
                Swal.fire('Info', 'Pustaka Excel sedang dimuat, silakan coba 2 detik lagi.', 'info');
                return;
            }
            if (!raw1ab2 || raw1ab2.length === 0) {
                Swal.fire('Info', 'Tidak ada data transaksi untuk diekspor.', 'info');
                return;
            }

            const dataRows = raw1ab2.map((it, idx) => ({
                'No': idx + 1,
                'Plant': it.cmp_id || '-',
                'Jenis BC': it.BC,
                'Nomor Daftar': it.NOMOR_DAFTAR,
                'Tanggal Daftar': it.TANGGAL_DAFTAR,
                'No Bukti': it.NO_BUKTI || '-',
                'Seri': it.SERI_BARANG,
                'Kode Barang': it.KODE_BARANG,
                'Uraian': it.URAIAN,
                'Pos Tarif / HS': it.POS_TARIF,
                'Satuan': it.UNIT,
                'Jumlah (QTY)': it.QTY,
                'KLAS Transaksi': it.tx_klas || 'KOSONG / -',
                'KLAS Master (Rujukan)': it.master_klas || '-'
            }));

            const ws = XLSX.utils.json_to_sheet(dataRows);
            ws['!cols'] = [
                {wch: 6}, {wch: 10}, {wch: 10}, {wch: 15}, {wch: 14},
                {wch: 18}, {wch: 6}, {wch: 22}, {wch: 45}, {wch: 14},
                {wch: 8}, {wch: 12}, {wch: 18}, {wch: 22}
            ];
            const wb = XLSX.utils.book_new();
            XLSX.utils.book_append_sheet(wb, ws, 'Transaksi Inkonsisten');

            const plant = document.getElementById('sel_plant').value;
            const filename = `Inkonsistensi_Transaksi_1AB2_${plant}_${new Date().toISOString().slice(0, 10)}.xlsx`;
            
            const wbout = XLSX.write(wb, { bookType: 'xlsx', type: 'array' });
            const blob = new Blob([wbout], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
            const blobUrl = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = blobUrl;
            a.download = filename;
            document.body.appendChild(a);
            a.click();
            setTimeout(() => { document.body.removeChild(a); URL.revokeObjectURL(blobUrl); }, 500);

            Swal.fire({
                title: 'Ekspor Berhasil!',
                text: 'File Excel berhasil diunduh: ' + filename,
                icon: 'success',
                timer: 2000,
                showConfirmButton: false
            });
        }

        // Export Audit Log to Excel
        function exportAuditLogToExcel() {
            if (typeof XLSX === 'undefined') {
                Swal.fire('Info', 'Pustaka Excel sedang dimuat, silakan coba 2 detik lagi.', 'info');
                return;
            }
            if (!rawAudit || rawAudit.length === 0) {
                Swal.fire('Info', 'Tidak ada data audit log untuk diekspor.', 'info');
                return;
            }

            const dataRows = rawAudit.map((it, idx) => ({
                'No': idx + 1,
                'Waktu & Tanggal': it.created_at,
                'User': it.changed_by,
                'Plant Scope': it.cmp_id,
                'Kode Barang': it.kode_barang,
                'Uraian': it.uraian || '-',
                'Klasifikasi Lama': it.klas_lama,
                'Klasifikasi Baru': it.klas_baru,
                'Alasan / Keterangan': it.reason || it.scope || '-',
                'Rincian Tabel Terdampak': it.affected_tables,
                'Total Baris Terupdate': it.total_affected_rows,
                'IP Address': it.user_ip
            }));

            const ws = XLSX.utils.json_to_sheet(dataRows);
            ws['!cols'] = [
                {wch: 6}, {wch: 20}, {wch: 15}, {wch: 12}, {wch: 22},
                {wch: 40}, {wch: 30}, {wch: 20}, {wch: 36}, {wch: 40}, {wch: 18}, {wch: 16}
            ];
            const wb = XLSX.utils.book_new();
            XLSX.utils.book_append_sheet(wb, ws, 'Audit Log Koreksi KLAS');

            const filename = `Audit_Log_Koreksi_KLAS_${new Date().toISOString().slice(0, 10)}.xlsx`;
            
            const wbout = XLSX.write(wb, { bookType: 'xlsx', type: 'array' });
            const blob = new Blob([wbout], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
            const blobUrl = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = blobUrl;
            a.download = filename;
            document.body.appendChild(a);
            a.click();
            setTimeout(() => { document.body.removeChild(a); URL.revokeObjectURL(blobUrl); }, 500);

            Swal.fire({
                title: 'Ekspor Berhasil!',
                text: 'File Excel audit log berhasil diunduh: ' + filename,
                icon: 'success',
                timer: 2000,
                showConfirmButton: false
            });
        }

        // On Page Load
        document.addEventListener('DOMContentLoaded', () => {
            // Check if search query passed via URL
            const urlParams = new URLSearchParams(window.location.search);
            const qParam = urlParams.get('q');
            if (qParam) {
                document.getElementById('search_conflicts').value = qParam;
            }

            setLanguage(currentLang);
            loadConflicts();
        });
    </script>
</body>
</html>
