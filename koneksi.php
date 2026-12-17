<?php
/**
 * CEISA 4.0 Database Connection
 * Terhubung ke Alibaba Cloud RDS MySQL (ceisa0400db) atau database lokal cPanel
 */

// Polyfill untuk kompatibilitas ke PHP 7.4 jika hosting masih menggunakan PHP 7
if (!function_exists('str_starts_with')) {
    function str_starts_with(?string $haystack, ?string $needle): bool {
        return (string)$needle !== '' && strncmp((string)$haystack, (string)$needle, strlen((string)$needle)) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with(?string $haystack, ?string $needle): bool {
        return (string)$needle === '' || $needle === substr((string)$haystack, -strlen((string)$needle));
    }
}
if (!function_exists('str_contains')) {
    function str_contains(?string $haystack, ?string $needle): bool {
        return (string)$needle !== '' && mb_strpos((string)$haystack, (string)$needle) !== false;
    }
}

// Polyfill ZipArchive universal jika ekstensi PHP 'zip' belum aktif
require_once __DIR__ . '/zip_archive_polyfill.php';

// Deteksi Otomatis Lingkungan Server (Windows lokal / VPS Bekasi / cPanel inhost.id)
$isWindowsLocal = (
    strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' ||
    (isset($_SERVER['DOCUMENT_ROOT']) && (
        stripos($_SERVER['DOCUMENT_ROOT'], 'xampp') !== false ||
        stripos($_SERVER['DOCUMENT_ROOT'], 'inhost-web-id') !== false
    ))
);
$isVpsBekasi = file_exists('/var/www/inhost');
$isCpanel    = (
    !$isVpsBekasi && !$isWindowsLocal && (
        (isset($_SERVER['DOCUMENT_ROOT']) && strpos($_SERVER['DOCUMENT_ROOT'], 'bc2faktur') !== false) ||
        (isset($_SERVER['HTTP_HOST']) && strpos($_SERVER['HTTP_HOST'], 'inhost.id') !== false) ||
        (isset($_SERVER['SERVER_NAME']) && strpos($_SERVER['SERVER_NAME'], 'inhost.id') !== false) ||
        (isset($_SERVER['HOME']) && strpos($_SERVER['HOME'], 'bc2faktur') !== false) ||
        file_exists('/home/bc2faktur')
    )
);

if ($isWindowsLocal) {
    // 0. WINDOWS / XAMPP LOKAL: MySQL 8.0.45 (port 3307) database multi-tenant framasbc
    $user     = 'beacukai';
    $password = 'beacukai';
    $database = 'framasbc';

    $koneksi = @mysqli_connect('127.0.0.1', $user, $password, $database, 3307);
    if (!$koneksi) {
        $koneksi = @mysqli_connect('localhost', $user, $password, $database, 3307);
    }
} elseif ($isVpsBekasi) {
    // 1. VPS BEKASI (DCI CIBITUNG): Prioritaskan 'localhost' UNIX Socket untuk latensi 0 ms
    $user     = 'bc2faktur_root';
    $password = '@combro#';
    $database = 'bc2faktur_inhost';

    $koneksi = @mysqli_connect('localhost', $user, $password, $database);
    if (!$koneksi) {
        $koneksi = @mysqli_connect('127.0.0.1', $user, $password, $database, 3306);
    }
} elseif ($isCpanel) {
    // 2. CPANEL HOSTING (inhost.id): Terhubung langsung ke Database Terpusat VPS Bekasi (202.10.35.199)
    $user     = 'bc2faktur_root';
    $password = '@combro#';
    $database = 'bc2faktur_inhost';

    $koneksi = @mysqli_connect('202.10.35.199', $user, $password, $database, 3306);
    // Fallback darurat ke MariaDB lokal cPanel jika jaringan WAN terputus
    if (!$koneksi) {
        $koneksi = @mysqli_connect('localhost', $user, $password, $database);
    }
    if (!$koneksi) {
        $koneksi = @mysqli_connect('127.0.0.1', $user, $password, $database, 3306);
    }
} else {
    // 3. Kredensial Standar Server Alibaba Cloud RDS MySQL / Lingkungan Lokal
    $host     = 'rm-d9j4584f890612j7vro.mysql.ap-southeast-5.rds.aliyuncs.com';
    $port     = 63306;
    $user     = 'ceisarwuser';
    $password = 'CiT8T2#h4Jd#3wer$9d36hd';
    $database = 'ceisa0400db';

    $koneksi = @mysqli_connect($host, $user, $password, $database, $port);

    // Fallback 1: VPS Bekasi / cPanel
    if (!$koneksi) {
        $koneksi = @mysqli_connect('202.10.35.199', 'bc2faktur_root', '@combro#', 'bc2faktur_inhost', 3306);
        if ($koneksi) {
            $database = 'bc2faktur_inhost';
        }
    }
    if (!$koneksi) {
        $koneksi = @mysqli_connect('localhost', 'bc2faktur_root', '@combro#', 'bc2faktur_inhost');
        if ($koneksi) {
            $database = 'bc2faktur_inhost';
        }
    }
    // Fallback 2: Windows lokal multi-tenant (MySQL 8.0.45 :3307)
    if (!$koneksi) {
        $koneksi = @mysqli_connect('127.0.0.1', 'beacukai', 'beacukai', 'framasbc', 3307);
        if ($koneksi) {
            $database = 'framasbc';
        }
    }
}

if (!$koneksi) {
    die('Connection Error: ' . mysqli_connect_error());
}

mysqli_set_charset($koneksi, "utf8mb4");
@mysqli_query($koneksi, "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");

// Standarisasi Waktu ke Waktu Indonesia Barat (WIB, Asia/Jakarta / UTC+7)
if (function_exists('date_default_timezone_set')) {
    date_default_timezone_set('Asia/Jakarta');
}
@mysqli_query($koneksi, "SET time_zone = '+07:00'");

if (!defined('CEISA_MASTER_DB')) {
    define('CEISA_MASTER_DB', !empty($database) ? $database : 'framasbc');
}

/**
 * Switch Database Perusahaan Secara Dinamis (Dedicated Client DB vs Global Shared DB)
 */
if (!function_exists('ceisa_switch_company_db')) {
    function ceisa_switch_company_db($target = null) {
        global $koneksi;
        if (!$koneksi) return defined('CEISA_MASTER_DB') ? CEISA_MASTER_DB : 'framasbc';

        $masterDb = defined('CEISA_MASTER_DB') ? CEISA_MASTER_DB : 'framasbc';
        $dbName = $masterDb;

        // 1. Cek parameter langsung ($target bisa berupa cmp_id, db_name, atau subdomain)
        if (!empty($target)) {
            $clean = trim((string)$target);
            if (strtoupper($clean) === 'SNUDB' || strtolower($clean) === 'snu') {
                $dbName = 'SNUDB';
            } else {
                try {
                    $stmt = @mysqli_prepare($koneksi, "SELECT db_mode, db_name FROM `$masterDb`.`bc_ceisa_company` WHERE (cmp_id = ? OR db_name = ? OR LOWER(subdomain) = LOWER(?)) AND is_active = 1 LIMIT 1");
                    if ($stmt) {
                        mysqli_stmt_bind_param($stmt, "sss", $clean, $clean, $clean);
                        mysqli_stmt_execute($stmt);
                        $q = mysqli_stmt_get_result($stmt);
                        if ($q && $r = mysqli_fetch_assoc($q)) {
                            if (($r['db_mode'] ?? '') === 'dedicated' && !empty($r['db_name'])) {
                                $dbName = $r['db_name'];
                            }
                        }
                        mysqli_stmt_close($stmt);
                    }
                } catch (Throwable $e) {
                    // Fallback to master DB if query fails
                    $dbName = $masterDb;
                }
            }
        } else {
            // 2. Cek request query string / post parameter cmp_id
            $reqCmp = trim($_REQUEST['cmp_id'] ?? '');
            if (!empty($reqCmp)) {
                return ceisa_switch_company_db($reqCmp);
            }

            // 3. Cek session jika aktif
            $sessMode = $_SESSION['db_mode'] ?? '';
            $sessDb   = $_SESSION['db_name'] ?? '';
            $sessCmp  = $_SESSION['company_cmp_id'] ?? ($_SESSION['cmp_id'] ?? '');

            if ($sessMode === 'dedicated' && !empty($sessDb)) {
                $dbName = $sessDb;
            } elseif (!empty($sessCmp)) {
                return ceisa_switch_company_db($sessCmp);
            } else {
                // 4. Cek subdomain host (contoh: snu.inhost.id)
                $httpHost = strtolower($_SERVER['HTTP_HOST'] ?? '');
                $parts = explode('.', $httpHost);
                if (count($parts) > 2) {
                    $sub = preg_replace('/[^a-zA-Z0-9_-]/', '', $parts[0]);
                    if (!in_array($sub, ['www', 'mail', 'cpanel', 'webmail', 'inhost'])) {
                        return ceisa_switch_company_db($sub);
                    }
                }
            }
        }

        @mysqli_select_db($koneksi, $dbName);
        return $dbName;
    }
}

// Inisialisasi awal database perusahaan sesuai konteks request / host / session
ceisa_switch_company_db();

/**
 * Master Katalog Dokumen Kepabeanan CEISA 4.0 / INSW
 */
if (!function_exists('ceisa_doc_catalog')) {
    function ceisa_doc_catalog() {
        return [
            // GRUP PEMASUKAN (INBOUND)
            '16'  => ['label' => 'BC 1.6 — Pemasukan ke PLB',                              'type' => 'inbound',  'group' => 'plb',   'short' => 'BC 1.6',       'color' => '#52c41a'],
            '20'  => ['label' => 'BC 2.0 — Impor Non-Fasilitas (PIB)',                    'type' => 'inbound',  'group' => 'pib',   'short' => 'BC 2.0',       'color' => '#2f54eb'],
            '23'  => ['label' => 'BC 2.3 — Impor ke Kawasan Berikat (TPB)',               'type' => 'inbound',  'group' => 'tpb',   'short' => 'BC 2.3',       'color' => '#1890ff'],
            '262' => ['label' => 'BC 2.6.2 — Pemasukan Subcon Kembali',                   'type' => 'inbound',  'group' => 'tpb',   'short' => 'BC 2.6.2',     'color' => '#a0d911'],
            '27IN'=> ['label' => 'BC 2.7 IN — Pemasukan dari TPB Lain',                   'type' => 'inbound',  'group' => 'tpb',   'short' => 'BC 2.7 IN',    'color' => '#13c2c2'],
            '28'  => ['label' => 'BC 2.8 — Impor dari PLB',                               'type' => 'inbound',  'group' => 'plb',   'short' => 'BC 2.8',       'color' => '#13c2c2'],
            '40'  => ['label' => 'BC 4.0 — Pemasukan dari Lokal ke TPB',                  'type' => 'inbound',  'group' => 'tpb',   'short' => 'BC 4.0',       'color' => '#13c2c2'],
            '611' => ['label' => 'PPKEK 6.1.1 — Pemasukan ke KEK dari Luar Negeri',        'type' => 'inbound',  'group' => 'ppkek', 'short' => 'PPKEK 6.1.1', 'color' => '#722ed1'],
            '612' => ['label' => 'PPKEK 6.1.2 — Pemasukan ke KEK dari TPB / Bebas',        'type' => 'inbound',  'group' => 'ppkek', 'short' => 'PPKEK 6.1.2', 'color' => '#722ed1'],
            '613' => ['label' => 'PPKEK 6.1.3 — Pemasukan ke KEK dari Lokal',              'type' => 'inbound',  'group' => 'ppkek', 'short' => 'PPKEK 6.1.3', 'color' => '#722ed1'],

            // GRUP PENGELUARAN (OUTBOUND)
            '25'  => ['label' => 'BC 2.5 — Pengeluaran ke Lokal (Asal Impor / BC 2.3)',         'type' => 'outbound', 'group' => 'tpb',   'short' => 'BC 2.5',       'color' => '#fa8c16'],
            '261' => ['label' => 'BC 2.6.1 — Pengeluaran Subcon',                         'type' => 'outbound', 'group' => 'tpb',   'short' => 'BC 2.6.1',     'color' => '#eb2f96'],
            '27'  => ['label' => 'BC 2.7 — Pengeluaran ke TPB Lain',                       'type' => 'outbound', 'group' => 'tpb',   'short' => 'BC 2.7',       'color' => '#2f54eb'],
            '30'  => ['label' => 'BC 3.0 — Ekspor Barang (PEB)',                           'type' => 'outbound', 'group' => 'peb',   'short' => 'BC 3.0',       'color' => '#fa8c16'],
            '33'  => ['label' => 'BC 3.3 — Ekspor dari PLB',                              'type' => 'outbound', 'group' => 'plb',   'short' => 'BC 3.3',       'color' => '#fa541c'],
            '331' => ['label' => 'BC 3.3.1 — P3BET PLB',                                 'type' => 'outbound', 'group' => 'plb',   'short' => 'BC 3.3.1',     'color' => '#fa8c16'],
            '41'  => ['label' => 'BC 4.1 — Pengeluaran ke Lokal (Asal Lokal / BC 4.0)',         'type' => 'outbound', 'group' => 'tpb',   'short' => 'BC 4.1',       'color' => '#faad14'],
            '631' => ['label' => 'PPKEK 6.3.1 — Pengeluaran dari KEK ke Luar Negeri',      'type' => 'outbound', 'group' => 'ppkek', 'short' => 'PPKEK 6.3.1', 'color' => '#722ed1'],
        ];
    }
}

/**
 * Resolusi Hak Akses Dokumen BC Perusahaan
 * Mengutamakan allowed_docs kustom (bila sudah diset di kelola perusahaan),
 * atau menggunakan Preset Otomatis sesuai Role perusahaan:
 * - PPKEK/KEK: PPKEK (611, 613, 631) serta BC 2.5 dan BC 4.1
 * - TPB: Seluruh dokumen khusus TPB murni (23, 25, 261, 262, 27, 40, 41)
 *   Catatan: BC 1.6 & 2.8 (Masuk PLB) serta BC 3.3 & 3.3.1 (Keluar PLB) dikecualikan dari TPB standar.
 * - PLB: Dokumen khusus PLB / PDPLB (16, 28, 33, 331)
 * - PIB: Hanya BC 2.0
 * - PEB: Hanya BC 3.0
 * - Manifest: Kosong (tidak ada dokumen pabean default)
 */
if (!function_exists('ceisa_resolve_allowed_docs')) {
    function ceisa_resolve_allowed_docs($rolesStr, $allowedDocsStr = null) {
        $roles = array_filter(array_map('trim', explode(',', strtolower((string)$rolesStr))));
        if (empty($roles)) {
            $roles = ['tpb'];
        }

        // Jika sudah diatur secara manual / eksplisit di kelola perusahaan
        if ($allowedDocsStr !== null && trim((string)$allowedDocsStr) !== '' && trim((string)$allowedDocsStr) !== '*') {
            $val = trim((string)$allowedDocsStr);
            if (strtoupper($val) === 'NONE' || $val === '-') {
                return [];
            }
            $parsed = array_values(array_filter(array_map('trim', explode(',', $val))));
            return $parsed;
        }

        $docs = [];
        // 1. PPKEK / KEK: Dokumen PPKEK (611, 613, 631) serta BC 2.5 dan BC 4.1
        if (in_array('ppkek', $roles) || in_array('kek', $roles)) {
            $docs = array_merge($docs, ['611', '612', '613', '631', '25', '41']);
        }
        // 2. TPB: Dokumen TPB standar (16, 28, 33, 331 dikecualikan karena dokumen PLB / PDPLB)
        if (in_array('tpb', $roles)) {
            $docs = array_merge($docs, ['23', '25', '261', '262', '27', '40', '41']);
        }
        // 3. PLB / PDPLB: Dokumen khusus PLB (BC 1.6, 2.8, 3.3, 3.3.1, 2.7)
        if (in_array('plb', $roles)) {
            $docs = array_merge($docs, ['16', '28', '33', '331', '27']);
        }
        // 4. PIB: hanya BC 2.0
        if (in_array('pib', $roles)) {
            $docs = array_merge($docs, ['20']);
        }
        // 5. PEB: hanya BC 3.0
        if (in_array('peb', $roles)) {
            $docs = array_merge($docs, ['30']);
        }
        // 6. Manifest murni: tidak ada dokumen pabean yang tampil
        if (in_array('manifest', $roles) && count($roles) === 1) {
            return [];
        }

        return array_values(array_unique($docs));
    }
}

if (!function_exists('ceisa_parse_docs')) {
    function ceisa_parse_docs($rawDocs) {
        if ($rawDocs === '*' || empty($rawDocs) || $rawDocs === 'ALL') {
            return ['*'];
        }
        if (is_array($rawDocs)) {
            return array_values(array_filter(array_map('strval', $rawDocs)));
        }
        $rawStr = trim((string)$rawDocs);
        if ($rawStr === '' || $rawStr === '*' || strtoupper($rawStr) === 'ALL') {
            return ['*'];
        }
        if (strtoupper($rawStr) === 'NONE' || $rawStr === '-') {
            return [];
        }
        $decoded = json_decode($rawStr, true);
        if (is_array($decoded)) {
            return array_values(array_filter(array_map('strval', $decoded)));
        }
        return array_values(array_filter(array_map('trim', explode(',', $rawStr))));
    }
}

if (!function_exists('ceisa_get_effective_allowed_docs')) {
    function ceisa_get_effective_allowed_docs($companyAllowedDocs = null) {
        $isSuperAdmin = !empty($_SESSION['is_super_admin']);
        if ($isSuperAdmin) {
            return ['*'];
        }
        if ($companyAllowedDocs === null) {
            $companyRoles = $_SESSION['company_roles'] ?? 'tpb';
            $companyAllowedDocs = $_SESSION['company_allowed_docs'] ?? ceisa_resolve_allowed_docs($companyRoles, null);
        }
        $rawUserDocs = $_SESSION['user_allowed_docs'] ?? ($_SESSION['allowed_docs'] ?? ['*']);
        $userDocs = ceisa_parse_docs($rawUserDocs);

        if (in_array('*', $userDocs) || in_array('ALL', $userDocs)) {
            return (array)$companyAllowedDocs;
        }
        return array_values(array_intersect($userDocs, (array)$companyAllowedDocs));
    }
}

if (!function_exists('ceisa_ensure_user_dept_pref_columns')) {
    function ceisa_ensure_user_dept_pref_columns($koneksi) {
        static $done = false;
        if ($done || !$koneksi) return;
        $done = true;
        foreach (['last_dept', 'last_dept_material'] as $col) {
            $q = @$koneksi->query("SHOW COLUMNS FROM bc_ceisa_login LIKE '{$col}'");
            if ($q && $q->num_rows === 0) {
                @$koneksi->query("ALTER TABLE bc_ceisa_login ADD COLUMN `{$col}` VARCHAR(60) NULL DEFAULT NULL");
            }
        }
    }
}

if (!function_exists('ceisa_get_user_last_dept')) {
    function ceisa_get_user_last_dept($koneksi, $userId, $scope = 'stock_transfer') {
        $col = ($scope === 'material') ? 'last_dept_material' : 'last_dept';
        $uid = strtolower(trim((string)$userId));
        if ($uid !== '' && $koneksi) {
            ceisa_ensure_user_dept_pref_columns($koneksi);
            $stmt = $koneksi->prepare("SELECT `{$col}` AS d FROM bc_ceisa_login WHERE LOWER(user_id) = ? AND `{$col}` IS NOT NULL ORDER BY updated_at DESC, (cmp_id != '*') DESC LIMIT 1");
            if ($stmt) {
                $stmt->bind_param("s", $uid);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res && ($row = $res->fetch_assoc())) {
                    $stmt->close();
                    return (string)($row['d'] ?? '');
                }
                $stmt->close();
            }
        }
        $cookieKey = 'ceisa_last_dept_' . $scope . '_' . ($uid ?: 'guest');
        if (isset($_COOKIE[$cookieKey])) {
            return (string)$_COOKIE[$cookieKey];
        }
        if (isset($_SESSION['last_dept_' . $scope])) {
            return (string)$_SESSION['last_dept_' . $scope];
        }
        return '';
    }
}

if (!function_exists('ceisa_set_user_last_dept')) {
    function ceisa_set_user_last_dept($koneksi, $userId, $dept, $scope = 'stock_transfer') {
        $col = ($scope === 'material') ? 'last_dept_material' : 'last_dept';
        $uid = strtolower(trim((string)$userId));
        $val = trim((string)$dept);
        if ($uid !== '' && $koneksi) {
            ceisa_ensure_user_dept_pref_columns($koneksi);
            $stmt = $koneksi->prepare("UPDATE bc_ceisa_login SET `{$col}` = ?, updated_at = NOW() WHERE LOWER(user_id) = ?");
            if ($stmt) {
                $stmt->bind_param("ss", $val, $uid);
                $stmt->execute();
                $stmt->close();
            }
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['last_dept_' . $scope] = $val;
        }
        if (!headers_sent()) {
            $cookieKey = 'ceisa_last_dept_' . $scope . '_' . ($uid ?: 'guest');
            @setcookie($cookieKey, $val, time() + (365 * 86400 * 5), '/');
        }
    }
}
