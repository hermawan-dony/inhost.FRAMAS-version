<?php
/**
 * CEISA 4.0 - Shared Winline ERP Integration Helper
 * File: winline_helper.php
 * 
 * Digunakan bersama oleh:
 *   - winline_erp.php (Modul Standalone Winline ERP Multi-Select)
 *   - editor.php (Modal Integrasi ERP pada Form Editor)
 *   - erp/drivers/FramasDriver.php (Driver ERP Perusahaan Framas)
 */

if (!function_exists('loadEncryptedFramasDbConfig')) {
    /**
     * Memuat & mendekripsi konfigurasi koneksi SQL Server FRAMASDB dari vault terenkripsi di luar webroot.
     * Tidak ada kredensial maupun kunci enkripsi yang disimpan di dalam file PHP.
     */
    function loadEncryptedFramasDbConfig() {
        $candidates = [];
        $envDir = getenv('FRAMASDB_SECRET_DIR');
        if (is_string($envDir) && trim($envDir) !== '') {
            $candidates[] = rtrim(trim($envDir), "/\\");
        }
        $candidates[] = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'secrets';
        $candidates[] = 'D:' . DIRECTORY_SEPARATOR . 'xampp' . DIRECTORY_SEPARATOR . 'secrets';

        $secretDir = null;
        foreach (array_unique($candidates) as $dir) {
            if (is_file($dir . DIRECTORY_SEPARATOR . 'framasdb.enc') && is_file($dir . DIRECTORY_SEPARATOR . 'framasdb.key')) {
                $secretDir = $dir;
                break;
            }
        }
        if ($secretDir === null) {
            return null;
        }

        $keyHex = @file_get_contents($secretDir . DIRECTORY_SEPARATOR . 'framasdb.key');
        $encRaw = @file_get_contents($secretDir . DIRECTORY_SEPARATOR . 'framasdb.enc');
        if (!is_string($keyHex) || !is_string($encRaw)) {
            return null;
        }

        $masterKey = @hex2bin(trim($keyHex));
        if ($masterKey === false || strlen($masterKey) !== 32) {
            return null;
        }

        $env = json_decode($encRaw, true);
        if (!is_array($env) || (int)($env['v'] ?? 0) !== 1 || ($env['alg'] ?? '') !== 'HMAC-SHA256-CTR-ETM') {
            return null;
        }

        $iv  = base64_decode((string)($env['iv'] ?? ''), true);
        $ct  = base64_decode((string)($env['ct'] ?? ''), true);
        $tag = base64_decode((string)($env['tag'] ?? ''), true);
        if ($iv === false || $ct === false || $tag === false || strlen($iv) !== 16) {
            return null;
        }

        $macKey = hash_hmac('sha256', 'framasdb-mac-v1', $masterKey, true);
        $expectedTag = hash_hmac('sha256', 'v1|' . $iv . $ct, $macKey, true);
        if (!hash_equals($expectedTag, $tag)) {
            return null;
        }

        $encKey = hash_hmac('sha256', 'framasdb-enc-v1', $masterKey, true);
        $len = strlen($ct);
        $pt = '';
        $counter = 0;
        for ($offset = 0; $offset < $len; $offset += 32) {
            $block = hash_hmac('sha256', $iv . pack('N', $counter), $encKey, true);
            $chunk = substr($ct, $offset, 32);
            $pt .= $chunk ^ substr($block, 0, strlen($chunk));
            $counter++;
        }

        $cfg = json_decode($pt, true);
        unset($masterKey, $encKey, $macKey, $pt, $ct, $iv, $tag, $expectedTag, $keyHex, $encRaw);

        if (!is_array($cfg) || empty($cfg['server']) || empty($cfg['database']) || empty($cfg['uid']) || !isset($cfg['pwd'])) {
            return null;
        }
        return $cfg;
    }
}

if (!function_exists('getWinlineDb')) {
    function getWinlineDb() {
        static $conn = null;
        if ($conn !== null) return $conn;

        $cfg = loadEncryptedFramasDbConfig();
        if (!$cfg) {
            return null;
        }

        $serverName = (string)$cfg['server'];
        $connectionInfo = [
            "Database"               => (string)$cfg['database'],
            "UID"                    => (string)$cfg['uid'],
            "PWD"                    => (string)$cfg['pwd'],
            "CharacterSet"           => "UTF-8",
            "TrustServerCertificate" => true,
            "LoginTimeout"           => 4
        ];

        if (function_exists('sqlsrv_connect')) {
            $conn = @sqlsrv_connect($serverName, $connectionInfo);
        }
        unset($cfg, $connectionInfo, $serverName);
        return $conn ?: null;
    }
}

if (!function_exists('getWinlinePartnerInfo')) {
    function getWinlinePartnerInfo($conn, $type, $codeOrName, $docNo = null) {
        if (!$conn) return null;
        $term = trim($codeOrName ?? '');

        if ($type === 'purchase_order') {
            if (!empty($term)) {
                $sql = "SELECT TOP 1 splr_cd, splr_desc, contact_person, add1, add2, npwp, country 
                        FROM v_supplier_mas WITH (NOLOCK)
                        WHERE splr_cd = ? OR splr_desc LIKE ?";
                $stmt = sqlsrv_query($conn, $sql, [$term, "%$term%"]);
                if ($stmt && $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
                    return [
                        'code'    => trim($row['splr_cd']),
                        'name'    => trim($row['splr_desc']),
                        'npwp'    => preg_replace('/[^0-9]/', '', $row['npwp']),
                        'address' => trim($row['add1'] . ' ' . $row['add2']),
                        'country' => trim($row['country'] ?: 'ID')
                    ];
                }
            }

            // Fallback via docNo or term ke t025
            $whereT25 = !empty($docNo) ? "c044 = ?" : "(c021 = ? OR c010 LIKE ?)";
            $paramT25 = !empty($docNo) ? [$docNo] : [$term, "%$term%"];
            $sqlT25 = "SELECT TOP 1 c021 AS code, c010 AS name, c012 AS add1, c014 AS city FROM cwldata..t025 WITH (NOLOCK) WHERE $whereT25 ORDER BY c028 DESC";
            $stmtT25 = sqlsrv_query($conn, $sqlT25, $paramT25);
            if ($stmtT25 && $r25 = sqlsrv_fetch_array($stmtT25, SQLSRV_FETCH_ASSOC)) {
                $pName = trim($r25['name']);
                if (!empty($pName)) {
                    return [
                        'code'    => trim($r25['code']),
                        'name'    => $pName,
                        'npwp'    => '',
                        'address' => trim(($r25['city'] ? $r25['city'] . ', ' : '') . $r25['add1']),
                        'country' => 'ID'
                    ];
                }
            }
        } elseif ($type === 'dn_transfer') {
            $whereT25 = !empty($docNo) ? "(c045 = ? OR c044 = ?)" : "(c021 = ? OR c004 LIKE ?)";
            $paramT25 = !empty($docNo) ? [$docNo, $docNo] : [$term, "%$term%"];
            $sqlT25 = "SELECT TOP 1 c021 AS code, c004 AS cust_name, c010 AS supplier_name, mesocomp FROM cwldata..t025 WITH (NOLOCK) WHERE $whereT25 ORDER BY c028 DESC";
            $stmtT25 = sqlsrv_query($conn, $sqlT25, $paramT25);
            if ($stmtT25 && $r25 = sqlsrv_fetch_array($stmtT25, SQLSRV_FETCH_ASSOC)) {
                $pName = trim($r25['cust_name'] ?: ($r25['supplier_name'] ?: 'PT FRAMAS INDONESIA'));
                return [
                    'code'    => trim($r25['code'] ?: 'FRAMAS-DS'),
                    'name'    => $pName,
                    'npwp'    => '',
                    'address' => 'Plant: ' . ($r25['mesocomp'] ?: 'DELTA SILICON 5'),
                    'country' => 'ID'
                ];
            }
        } else {
            // Sales Invoice
            if (!empty($term)) {
                $sql = "SELECT TOP 1 cust_cd, cust_desc, add1, add2, add3, add4, npwp, country 
                        FROM v_customer_mas WITH (NOLOCK)
                        WHERE cust_cd = ? OR cust_desc LIKE ?";
                $stmt = sqlsrv_query($conn, $sql, [$term, "%$term%"]);
                if ($stmt && $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
                    return [
                        'code'    => trim($row['cust_cd']),
                        'name'    => trim($row['cust_desc']),
                        'npwp'    => preg_replace('/[^0-9]/', '', $row['npwp']),
                        'address' => trim($row['add1'] . ' ' . $row['add2'] . ' ' . $row['add3'] . ' ' . $row['add4']),
                        'country' => trim($row['country'] ?: 'ID')
                    ];
                }
            }

            // Fallback via docNo atau term ke pur_order2cash_sales
            $whereSales = !empty($docNo) ? "(inv_no = ? OR dn_no = ?)" : "(cust_cd = ? OR customer LIKE ?)";
            $paramSales = !empty($docNo) ? [$docNo, $docNo] : [$term, "%$term%"];
            $sqlSales = "SELECT TOP 1 cust_cd, customer FROM pur_order2cash_sales WITH (NOLOCK) WHERE $whereSales";
            $stmtSales = sqlsrv_query($conn, $sqlSales, $paramSales);
            if ($stmtSales && $rSales = sqlsrv_fetch_array($stmtSales, SQLSRV_FETCH_ASSOC)) {
                return [
                    'code'    => trim($rSales['cust_cd']),
                    'name'    => trim($rSales['customer']),
                    'npwp'    => '',
                    'address' => 'INDONESIA',
                    'country' => 'ID'
                ];
            }
        }
        return null;
    }
}

if (!function_exists('normalizeIsoCountryCode')) {
    /**
     * Normalisasi nama negara ke kode ISO 3166-1 alpha-2 (2 huruf)
     * Contoh: 'Vietnam' / 'Viet Nam' -> 'VN', 'China' -> 'CN', 'USA' -> 'US'
     */
    function normalizeIsoCountryCode($input, $koneksi = null) {
        $raw = strtoupper(trim($input ?? ''));
        if (empty($raw)) return 'ID';

        // Jika sudah 2 huruf kapital
        if (preg_match('/^[A-Z]{2}$/', $raw)) {
            return $raw;
        }

        static $map = [
            'INDONESIA'       => 'ID',
            'VIETNAM'         => 'VN',
            'VIET NAM'        => 'VN',
            'VIETNAM CO'      => 'VN',
            'CHINA'           => 'CN',
            'P.R.C.'          => 'CN',
            'PRC'             => 'CN',
            'TIONGKOK'        => 'CN',
            'USA'             => 'US',
            'UNITED STATES'   => 'US',
            'TAIWAN'          => 'TW',
            'TAIWAN ROC'      => 'TW',
            'TAIWAN (ROC)'    => 'TW',
            'TAIWAN (R.O.C.)' => 'TW',
            'KOREA'           => 'KR',
            'SOUTH KOREA'     => 'KR',
            'REPUBLIC OF KOREA' => 'KR',
            'JAPAN'           => 'JP',
            'GERMANY'         => 'DE',
            'GERMAN'          => 'DE',
            'DEUTSCHLAND'     => 'DE',
            'SINGAPORE'       => 'SG',
            'MALAYSIA'        => 'MY',
            'THAILAND'        => 'TH',
            'BANGKOK'         => 'TH',
            'CAMBODIA'        => 'KH',
            'PHILIPPINES'     => 'PH',
            'INDIA'           => 'IN',
            'HONG KONG'       => 'HK',
            'HONGKONG'        => 'HK',
            'KOWLOON'         => 'HK',
            'AUSTRALIA'       => 'AU',
            'AUSTRIA'         => 'AT',
            'DENMARK'         => 'DK',
            'FINLAND'         => 'FI',
            'ITALY'           => 'IT',
            'SPAIN'           => 'ES',
            'BRAZIL'          => 'BR',
            'ALGERIA'         => 'DZ',
            'HOLLAND'         => 'NL',
            'NETHERLANDS'     => 'NL',
            'MYANMAR'         => 'MM',
            'BURMA'           => 'MM',
            'YANGON'          => 'MM',
            'TURKEY'          => 'TR',
            'TURKIYE'         => 'TR',
            'TURKY'           => 'TR',
            'CANADA'          => 'CA',
            'UK'              => 'GB',
            'UNITED KINGDOM'  => 'GB',
            'ENGLAND'         => 'GB'
        ];

        if (isset($map[$raw])) {
            return $map[$raw];
        }

        // Cek kecocokan parsial dari map
        foreach ($map as $key => $code) {
            if (strpos($raw, $key) !== false) {
                return $code;
            }
        }

        // Fallback: cari di tabel referensi bc_ceisa_reff (reff = 'NEGARA')
        if (!$koneksi && isset($GLOBALS['koneksi']) && $GLOBALS['koneksi'] instanceof mysqli) {
            $koneksi = $GLOBALS['koneksi'];
        }
        if ($koneksi) {
            $esc = $koneksi->real_escape_string($raw);
            $q = $koneksi->query("SELECT kode FROM bc_ceisa_reff WHERE reff = 'NEGARA' AND (teks LIKE '%$esc%' OR kode = '$esc') LIMIT 1");
            if ($q && $r = $q->fetch_assoc()) {
                return trim($r['kode']);
            }
        }

        // Fallback pengaman: ambil 2 huruf pertama alfabet atau default 'ID'
        $cleaned = preg_replace('/[^A-Z]/', '', $raw);
        return (!empty($cleaned)) ? substr($cleaned, 0, 2) : 'ID';
    }
}

if (!function_exists('autoGenerateCeisaEntitas')) {
    function autoGenerateCeisaEntitas($nomorAju, $cleanBc, $company, $partnerData, $type, $koneksi, array $extraOptions = []) {
        $escAju = $koneksi->real_escape_string($nomorAju);
        $cmpId = $company['cmp_id'] ?? 'FRM-1';
        $escCmp = $koneksi->real_escape_string($cmpId);

        // Hapus entitas lama untuk nomor_aju ini jika ada
        $koneksi->query("DELETE FROM bc_ceisa_entitas WHERE nomor_aju = '$escAju'");

        // Profil Framas (Perusahaan Sendiri)
        $npwpFramas = preg_replace('/[^0-9]/', '', $company['npwp'] ?? '010816064431000');
        $namaFramas = trim($company['cmp_name'] ?? ($company['nama_perusahaan'] ?? 'PT FRAMAS INDONESIA'));
        $alamatFramas1 = trim($company['alamat'] ?? 'KAWASAN INDUSTRI MM 2100 JL.SULAWESI BLOK M 33-34, GANDAMEKAR, CIKARANG BARAT, BEKASI');
        $alamatFramas2 = 'JL. KENARI RAYA BLOK G2 KAV 08B-09A DELTA SILICON 5, LIPPO CIKARANG, BEKASI';
        $ijinTpb = trim($company['nomor_ijin_tpb'] ?? '000001/TPB/2020');
        $tglIjinTpb = trim($company['tanggal_ijin_tpb'] ?? '2020-01-01');

        // Profil Partner
        $partnerName = trim($partnerData['name'] ?? 'PARTNER WINLINE');
        $partnerNpwp = preg_replace('/[^0-9]/', '', $partnerData['npwp'] ?? '');
        $partnerAddr = trim($partnerData['address'] ?? 'INDONESIA');
        $partnerCountry = normalizeIsoCountryCode($partnerData['country'] ?? '', $koneksi);
        if ($partnerCountry === 'ID' && $cleanBc === '30') {
            $partnerCountry = 'US'; // Default ekspor jika tidak ada negara tujuan
        }

        $entitasRows = [];

        if ($type === 'purchase_order') {
            if ($cleanBc === '23') {
                // BC 2.3: Impor TPB (Pemasukan Bahan Baku Luar Daerah Pabean)
                $entitasRows[] = [
                    'seri' => 1, 'kode_entitas' => '3', 'kode_jenis_identitas' => '5',
                    'nomor_identitas' => $npwpFramas, 'nama_entitas' => $namaFramas, 'alamat_entitas' => $alamatFramas1,
                    'nomor_ijin_entitas' => $ijinTpb, 'tanggal_ijin_entitas' => $tglIjinTpb, 'kode_negara' => 'ID'
                ];
                $entitasRows[] = [
                    'seri' => 2, 'kode_entitas' => '7', 'kode_jenis_identitas' => '5',
                    'nomor_identitas' => $npwpFramas, 'nama_entitas' => $namaFramas, 'alamat_entitas' => $alamatFramas1,
                    'nomor_ijin_entitas' => '', 'tanggal_ijin_entitas' => '', 'kode_negara' => 'ID'
                ];
                $entitasRows[] = [
                    'seri' => 3, 'kode_entitas' => '5', 'kode_jenis_identitas' => '0',
                    'nomor_identitas' => '', 'nama_entitas' => $partnerName, 'alamat_entitas' => $partnerAddr,
                    'nomor_ijin_entitas' => '', 'tanggal_ijin_entitas' => '', 'kode_negara' => ($partnerCountry !== 'ID' ? $partnerCountry : 'CN')
                ];
            } elseif ($cleanBc === '40') {
                // BC 4.0: Pemasukan Lokal TLDDP
                $entitasRows[] = [
                    'seri' => 1, 'kode_entitas' => '3', 'kode_jenis_identitas' => '5',
                    'nomor_identitas' => $npwpFramas, 'nama_entitas' => $namaFramas, 'alamat_entitas' => $alamatFramas1,
                    'nomor_ijin_entitas' => $ijinTpb, 'tanggal_ijin_entitas' => $tglIjinTpb, 'kode_negara' => 'ID'
                ];
                $entitasRows[] = [
                    'seri' => 2, 'kode_entitas' => '7', 'kode_jenis_identitas' => '5',
                    'nomor_identitas' => $npwpFramas, 'nama_entitas' => $namaFramas, 'alamat_entitas' => $alamatFramas1,
                    'nomor_ijin_entitas' => '', 'tanggal_ijin_entitas' => '', 'kode_negara' => 'ID'
                ];
                $entitasRows[] = [
                    'seri' => 3, 'kode_entitas' => '9', 'kode_jenis_identitas' => !empty($partnerNpwp) ? '5' : '0',
                    'nomor_identitas' => $partnerNpwp, 'nama_entitas' => $partnerName, 'alamat_entitas' => $partnerAddr,
                    'nomor_ijin_entitas' => '', 'tanggal_ijin_entitas' => '', 'kode_negara' => 'ID'
                ];
            } else {
                // BC 1.6: Pemasukan dari PLB
                $entitasRows[] = [
                    'seri' => 1, 'kode_entitas' => '3', 'kode_jenis_identitas' => '5',
                    'nomor_identitas' => $npwpFramas, 'nama_entitas' => $namaFramas, 'alamat_entitas' => $alamatFramas1,
                    'nomor_ijin_entitas' => $ijinTpb, 'tanggal_ijin_entitas' => $tglIjinTpb, 'kode_negara' => 'ID'
                ];
                $entitasRows[] = [
                    'seri' => 2, 'kode_entitas' => '7', 'kode_jenis_identitas' => '5',
                    'nomor_identitas' => $npwpFramas, 'nama_entitas' => $namaFramas, 'alamat_entitas' => $alamatFramas1,
                    'nomor_ijin_entitas' => '', 'tanggal_ijin_entitas' => '', 'kode_negara' => 'ID'
                ];
                $entitasRows[] = [
                    'seri' => 3, 'kode_entitas' => '8', 'kode_jenis_identitas' => !empty($partnerNpwp) ? '5' : '0',
                    'nomor_identitas' => $partnerNpwp, 'nama_entitas' => $partnerName, 'alamat_entitas' => $partnerAddr,
                    'nomor_ijin_entitas' => '', 'tanggal_ijin_entitas' => '', 'kode_negara' => 'ID'
                ];
            }
        } elseif ($type === 'dn_transfer') {
            // BC 2.7: Perpindahan Antar Plant Framas / Lokasi
            $fromName = !empty($extraOptions['from_loc_name']) ? trim($extraOptions['from_loc_name']) : ($namaFramas . ' (PLANT MM2100)');
            $fromAddr = !empty($extraOptions['from_loc_addr']) ? trim($extraOptions['from_loc_addr']) : $alamatFramas1;
            $fromNpwp = !empty($extraOptions['from_loc_npwp']) ? trim($extraOptions['from_loc_npwp']) : $npwpFramas;
            $fromSkep = !empty($extraOptions['from_loc_skep']) ? trim($extraOptions['from_loc_skep']) : $ijinTpb;
            $fromTgl  = !empty($extraOptions['from_loc_tgl_skep']) ? trim($extraOptions['from_loc_tgl_skep']) : $tglIjinTpb;

            $toName   = !empty($extraOptions['to_loc_name'])   ? trim($extraOptions['to_loc_name'])   : ($namaFramas . ' (PLANT DELTA SILICON 5)');
            $toAddr   = !empty($extraOptions['to_loc_addr'])   ? trim($extraOptions['to_loc_addr'])   : $alamatFramas2;
            $toNpwp   = !empty($extraOptions['to_loc_npwp'])   ? trim($extraOptions['to_loc_npwp'])   : $npwpFramas;
            $toSkep   = !empty($extraOptions['to_loc_skep'])   ? trim($extraOptions['to_loc_skep'])   : $ijinTpb;
            $toTgl    = !empty($extraOptions['to_loc_tgl_skep']) ? trim($extraOptions['to_loc_tgl_skep']) : $tglIjinTpb;

            $entitasRows[] = [
                'seri' => 1, 'kode_entitas' => '3', 'kode_jenis_identitas' => '5',
                'nomor_identitas' => $fromNpwp, 'nama_entitas' => $fromName, 'alamat_entitas' => $fromAddr,
                'nomor_ijin_entitas' => $fromSkep, 'tanggal_ijin_entitas' => $fromTgl, 'kode_negara' => 'ID'
            ];
            $entitasRows[] = [
                'seri' => 2, 'kode_entitas' => '7', 'kode_jenis_identitas' => '5',
                'nomor_identitas' => $fromNpwp, 'nama_entitas' => 'PT FRAMAS INDONESIA', 'alamat_entitas' => $fromAddr,
                'nomor_ijin_entitas' => '', 'tanggal_ijin_entitas' => '', 'kode_negara' => 'ID'
            ];
            $entitasRows[] = [
                'seri' => 3, 'kode_entitas' => '8', 'kode_jenis_identitas' => '5',
                'nomor_identitas' => $toNpwp, 'nama_entitas' => $toName, 'alamat_entitas' => $toAddr,
                'nomor_ijin_entitas' => $toSkep, 'tanggal_ijin_entitas' => $toTgl, 'kode_negara' => 'ID'
            ];
        } else {
            // Sales Invoice: BC 2.7 (TPB Lain) atau BC 3.0 (PEB Ekspor)
            if ($cleanBc === '30') {
                $entitasRows[] = [
                    'seri' => 1, 'kode_entitas' => '2', 'kode_jenis_identitas' => '5',
                    'nomor_identitas' => $npwpFramas, 'nama_entitas' => $namaFramas, 'alamat_entitas' => $alamatFramas1,
                    'nomor_ijin_entitas' => $ijinTpb, 'tanggal_ijin_entitas' => $tglIjinTpb, 'kode_negara' => 'ID'
                ];
                $entitasRows[] = [
                    'seri' => 2, 'kode_entitas' => '7', 'kode_jenis_identitas' => '5',
                    'nomor_identitas' => $npwpFramas, 'nama_entitas' => $namaFramas, 'alamat_entitas' => $alamatFramas1,
                    'nomor_ijin_entitas' => '', 'tanggal_ijin_entitas' => '', 'kode_negara' => 'ID'
                ];
                $entitasRows[] = [
                    'seri' => 3, 'kode_entitas' => '6', 'kode_jenis_identitas' => '0',
                    'nomor_identitas' => '', 'nama_entitas' => $partnerName, 'alamat_entitas' => $partnerAddr,
                    'nomor_ijin_entitas' => '', 'tanggal_ijin_entitas' => '', 'kode_negara' => ($partnerCountry !== 'ID' ? $partnerCountry : 'US')
                ];
                $entitasRows[] = [
                    'seri' => 4, 'kode_entitas' => '8', 'kode_jenis_identitas' => '0',
                    'nomor_identitas' => '', 'nama_entitas' => $partnerName, 'alamat_entitas' => $partnerAddr,
                    'nomor_ijin_entitas' => '', 'tanggal_ijin_entitas' => '', 'kode_negara' => ($partnerCountry !== 'ID' ? $partnerCountry : 'US')
                ];
            } else {
                $entitasRows[] = [
                    'seri' => 1, 'kode_entitas' => '3', 'kode_jenis_identitas' => '5',
                    'nomor_identitas' => $npwpFramas, 'nama_entitas' => $namaFramas, 'alamat_entitas' => $alamatFramas1,
                    'nomor_ijin_entitas' => $ijinTpb, 'tanggal_ijin_entitas' => $tglIjinTpb, 'kode_negara' => 'ID'
                ];
                $entitasRows[] = [
                    'seri' => 2, 'kode_entitas' => '7', 'kode_jenis_identitas' => '5',
                    'nomor_identitas' => $npwpFramas, 'nama_entitas' => $namaFramas, 'alamat_entitas' => $alamatFramas1,
                    'nomor_ijin_entitas' => '', 'tanggal_ijin_entitas' => '', 'kode_negara' => 'ID'
                ];
                $entitasRows[] = [
                    'seri' => 3, 'kode_entitas' => '8', 'kode_jenis_identitas' => !empty($partnerNpwp) ? '5' : '0',
                    'nomor_identitas' => $partnerNpwp, 'nama_entitas' => $partnerName, 'alamat_entitas' => $partnerAddr,
                    'nomor_ijin_entitas' => '', 'tanggal_ijin_entitas' => '', 'kode_negara' => 'ID'
                ];
            }
        }

        foreach ($entitasRows as $row) {
            $seri = (int)$row['seri'];
            $kdEnt = $koneksi->real_escape_string($row['kode_entitas']);
            $kdJnsId = $koneksi->real_escape_string($row['kode_jenis_identitas']);
            $noId = $koneksi->real_escape_string($row['nomor_identitas']);
            $namaEnt = $koneksi->real_escape_string($row['nama_entitas']);
            $almtEnt = $koneksi->real_escape_string($row['alamat_entitas']);
            $noIjin = $koneksi->real_escape_string($row['nomor_ijin_entitas']);
            $tglIjin = $koneksi->real_escape_string($row['tanggal_ijin_entitas']);
            $rawNeg = trim($row['kode_negara'] ?? 'ID');
            $kdNeg = $koneksi->real_escape_string(substr(normalizeIsoCountryCode($rawNeg, $koneksi), 0, 2));

            $insSql = "INSERT INTO bc_ceisa_entitas (
                cmp_id, nomor_aju, seri, kode_entitas, kode_jenis_identitas,
                nomor_identitas, nama_entitas, alamat_entitas, nomor_ijin_entitas,
                tanggal_ijin_entitas, kode_negara, user_id, upd_time
            ) VALUES (
                '$escCmp', '$escAju', $seri, '$kdEnt', '$kdJnsId',
                '$noId', '$namaEnt', '$almtEnt', '$noIjin',
                '$tglIjin', '$kdNeg', 'WINLINE', NOW()
            )";
            $koneksi->query($insSql);
        }
        return count($entitasRows);
    }
}

if (!function_exists('lookupItemHsCode')) {
    /**
     * Cari HS Code dari Winline SQL Server atau MySQL bc_material
     * Porting dari PowerBuilder w_custom_form_trn / d_custom_trn_detail_new
     * 
     * @param resource $conn Koneksi SQL Server Winline
     * @param mysqli|null $koneksi Koneksi MySQL framasbc
     * @param string $itemCode Kode Barang (misal: 3111011502-0003-2555 atau 3112012402)
     * @return string HS Code (angka saja, misal 64069051)
     */
    function lookupItemHsCode($conn, $koneksi = null, $itemCode = '') {
        static $hsCache = [];
        $itemCode = trim($itemCode ?? '');
        if (empty($itemCode)) return '';

        if (isset($hsCache[$itemCode])) {
            return $hsCache[$itemCode];
        }

        // Ambil main item code sebelum tanda hubung '-' (seperti di PB w_custom_form_trn)
        $mainItemCd = (strpos($itemCode, '-') !== false) ? substr($itemCode, 0, strpos($itemCode, '-')) : $itemCode;

        // Fallback koneksi MySQL jika tidak disertakan
        if (!$koneksi && isset($GLOBALS['koneksi']) && $GLOBALS['koneksi'] instanceof mysqli) {
            $koneksi = $GLOBALS['koneksi'];
        }

        // 1. Winline V_MAIN_PRODUCT + prd_category_mas (Metode Utama di PB w_custom_form_trn)
        if ($conn) {
            $sql = "SELECT DISTINCT TOP 1 b.no_hs 
                    FROM V_MAIN_PRODUCT a WITH (NOLOCK)
                    JOIN prd_category_mas b WITH (NOLOCK) ON a.cat_cd = b.cat_cd
                    WHERE a.main_item_cd = ? AND b.no_hs IS NOT NULL AND RTRIM(b.no_hs) <> ''";
            $stmt = @sqlsrv_query($conn, $sql, [$mainItemCd]);
            if ($stmt && $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
                $hs = trim($row['no_hs'] ?? '');
                if (!empty($hs)) {
                    $cleanHs = preg_replace('/[^0-9]/', '', $hs);
                    $hsCache[$itemCode] = $cleanHs;
                    return $cleanHs;
                }
            }

            // Cek sekali lagi dengan full itemCode jika berbeda dengan mainItemCd
            if ($mainItemCd !== $itemCode) {
                $stmt2 = @sqlsrv_query($conn, $sql, [$itemCode]);
                if ($stmt2 && $row2 = sqlsrv_fetch_array($stmt2, SQLSRV_FETCH_ASSOC)) {
                    $hs = trim($row2['no_hs'] ?? '');
                    if (!empty($hs)) {
                        $cleanHs = preg_replace('/[^0-9]/', '', $hs);
                        $hsCache[$itemCode] = $cleanHs;
                        return $cleanHs;
                    }
                }
            }

            // 2. Winline CUSTOM_D1TRN fallback (riwayat transaksi ekspor sebelumnya)
            $sqlTrn = "SELECT TOP 1 NO_HS FROM CUSTOM_D1TRN WITH (NOLOCK) 
                       WHERE (ITEM_CD = ? OR ITEM_CD LIKE ?) AND NO_HS IS NOT NULL AND RTRIM(NO_HS) <> ''
                       ORDER BY FORM_NO DESC";
            $stmtTrn = @sqlsrv_query($conn, $sqlTrn, [$itemCode, $mainItemCd . '%']);
            if ($stmtTrn && $rowTrn = sqlsrv_fetch_array($stmtTrn, SQLSRV_FETCH_ASSOC)) {
                $hs = trim($rowTrn['NO_HS'] ?? '');
                if (!empty($hs)) {
                    $cleanHs = preg_replace('/[^0-9]/', '', $hs);
                    $hsCache[$itemCode] = $cleanHs;
                    return $cleanHs;
                }
            }
        }

        // 3. MySQL bc_material fallback (POS_TARIF)
        if ($koneksi) {
            $escCode = $koneksi->real_escape_string($itemCode);
            $escMain = $koneksi->real_escape_string($mainItemCd);
            $qMat = $koneksi->query("SELECT POS_TARIF FROM bc_material 
                                    WHERE (KODE_BARANG = '$escCode' OR KODE_BARANG LIKE '$escMain%') 
                                      AND POS_TARIF IS NOT NULL AND POS_TARIF <> '' 
                                    LIMIT 1");
            if ($qMat && $rMat = $qMat->fetch_assoc()) {
                $hs = trim($rMat['POS_TARIF'] ?? '');
                if (!empty($hs)) {
                    $cleanHs = preg_replace('/[^0-9]/', '', $hs);
                    $hsCache[$itemCode] = $cleanHs;
                    return $cleanHs;
                }
            }

            // 4. MySQL bc_ceisa_barang fallback (riwayat dokumen sebelumnya)
            $qBrg = $koneksi->query("SELECT hs FROM bc_ceisa_barang 
                                     WHERE (kode_barang = '$escCode' OR kode_barang LIKE '$escMain%') 
                                       AND hs IS NOT NULL AND hs <> '' 
                                     ORDER BY seri_barang DESC LIMIT 1");
            if ($qBrg && $rBrg = $qBrg->fetch_assoc()) {
                $hs = trim($rBrg['hs'] ?? '');
                if (!empty($hs)) {
                    $cleanHs = preg_replace('/[^0-9]/', '', $hs);
                    $hsCache[$itemCode] = $cleanHs;
                    return $cleanHs;
                }
            }
        }

        $hsCache[$itemCode] = '';
        return '';
    }
}

if (!function_exists('getWinlineDocumentItems')) {
    function getWinlineDocumentItems($conn, $type, array $docNos, $koneksi = null, array $extraOptions = []) {
        $items = [];
        $valuta = 'USD';
        $partnerData = null;
        if (!$conn || empty($docNos)) {
            return ['items' => $items, 'valuta' => $valuta, 'partner' => $partnerData];
        }

        $seri = 1;
        foreach ($docNos as $docNo) {
            $docNo = trim($docNo);
            if (empty($docNo)) continue;

            if ($type === 'purchase_order') {
                $sqlPoDtl = "SELECT
                    RIGHT('000000' + CAST(t026.c114 AS VARCHAR(6)), 6) AS srno, 	
                    t026.c003 AS item_code, 	
                    t026.c004 AS item_name, 
                    t026.c005 AS qty,
                    t026.c007 AS price, 	
                    t026.c031 AS total, 	
                    t026.c015 AS uom,
                    t002.c000 AS valuta,
                    t025.c010 AS partner_name,
                    t025.c021 AS partner_cd
                FROM cwldata..t025 t025 WITH (NOLOCK)
                JOIN cwldata..t026 t026 WITH (NOLOCK) ON 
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
                ORDER BY srno ASC";

                $resDtl = @sqlsrv_query($conn, $sqlPoDtl, [$docNo]);
                if ($resDtl) {
                    while ($rd = sqlsrv_fetch_array($resDtl, SQLSRV_FETCH_ASSOC)) {
                        if (!empty($rd['valuta'])) $valuta = trim($rd['valuta']);
                        if (!$partnerData && !empty($rd['partner_cd'])) {
                            $partnerData = getWinlinePartnerInfo($conn, 'purchase_order', $rd['partner_cd'], $docNo);
                        }
                        $qVal = (float)$rd['qty'];
                        $pVal = (float)$rd['price'];
                        $tVal = (float)$rd['total'];
                        if ($tVal == 0 && $qVal > 0 && $pVal > 0) $tVal = $qVal * $pVal;

                        $itemCode = trim($rd['item_code']);
                        $hsCode = lookupItemHsCode($conn, $koneksi, $itemCode);

                        $items[] = [
                            'seri'     => $seri++,
                            'doc_no'   => $docNo,
                            'kode'     => $itemCode,
                            'hs'       => $hsCode,
                            'uraian'   => trim($rd['item_name']),
                            'sat'      => trim($rd['uom'] ?: 'PCE'),
                            'qty_po'   => $qVal,
                            'qty'      => $qVal,
                            'kem'      => 'CT',
                            'jml_kem'  => max(1, (int)ceil($qVal / 50)),
                            'net'      => round($qVal * 0.2, 2),
                            'brt'      => round($qVal * 0.22, 2),
                            'hrg'      => $pVal,
                            'fob'      => $tVal
                        ];
                    }
                }
            } elseif ($type === 'dn_transfer') {
                // OMS Warehouse Print DN Transfer (cwldata..t025 + t026)
                $prodType = !empty($extraOptions['prod_type']) ? strtoupper($extraOptions['prod_type']) : 'RM';

                if ($prodType === 'FG') {
                    $sqlDn = "SELECT 
                        CASE WHEN CHARINDEX('-', a.c003) > 1 THEN SUBSTRING(a.c003, 1, CHARINDEX('-', a.c003) - 1) ELSE a.c003 END AS item_code, 
                        (SELECT MAX(c.co_desc) FROM framasdb..v_cost_objective c WITH (NOLOCK)
                         WHERE c.co_code = ISNULL(a.c049, CASE WHEN CHARINDEX('-', a.c003) > 1 THEN SUBSTRING(a.c003, 1, CHARINDEX('-', a.c003) - 1) ELSE a.c003 END)) AS item_name, 
                        SUM(a.c005) AS qty, 
                        a.c007 AS price, 
                        SUM(a.c031) AS total, 
                        UPPER(CASE LEN(a.c084)
                            WHEN 1 THEN (SELECT MAX(c.uom_desc) FROM framasdb..v_uom_mas c WITH (NOLOCK) WHERE c.uom_cd = a.c084)
                            ELSE a.c084
                        END) AS sat,
                        MAX(b.c010) AS partner_name,
                        MAX(b.c021) AS partner_cd,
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
                    ORDER BY item_code ASC";
                } else {
                    // Raw Material (RM)
                    $sqlDn = "SELECT 
                        a.c003 AS item_code, 
                        a.c004 AS item_name, 
                        SUM(a.c005) AS qty, 
                        a.c007 AS price, 
                        SUM(a.c031) AS total, 
                        UPPER(CASE LEN(a.c084)
                            WHEN 1 THEN (SELECT MAX(c.uom_desc) FROM framasdb..v_uom_mas c WITH (NOLOCK) WHERE c.uom_cd = a.c084)
                            ELSE a.c084
                        END) AS sat,
                        MAX(b.c010) AS partner_name,
                        MAX(b.c021) AS partner_cd,
                        (SELECT MAX(cat_mas.no_hs) FROM framasdb..prd_category_mas cat_mas WITH (NOLOCK)
                         INNER JOIN cwldata..t023 AS c WITH (NOLOCK)
                            ON cat_mas.cat_cd = c.c005
                           AND c.c010 = a.c003
                           AND c.mesoyear = a.mesoyear) AS hs_code,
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

                $resDtl = @sqlsrv_query($conn, $sqlDn, [$docNo, $docNo, $docNo]);
                if ($resDtl) {
                    while ($rd = sqlsrv_fetch_array($resDtl, SQLSRV_FETCH_ASSOC)) {
                        if (!$partnerData && !empty($rd['partner_cd'])) {
                            $partnerData = getWinlinePartnerInfo($conn, $type, $rd['partner_cd'], $docNo);
                        }
                        $qVal = (float)$rd['qty'];
                        $pVal = (float)$rd['price'];
                        $tVal = (float)$rd['total'];
                        if ($tVal == 0 && $qVal > 0 && $pVal > 0) $tVal = $qVal * $pVal;

                        $itemCode = trim($rd['item_code']);
                        $hsCode = !empty($rd['hs_code']) ? trim($rd['hs_code']) : lookupItemHsCode($conn, $koneksi, $itemCode);

                        $items[] = [
                            'seri'     => $seri++,
                            'doc_no'   => $docNo,
                            'kode'     => $itemCode,
                            'hs'       => $hsCode,
                            'uraian'   => trim($rd['item_name']),
                            'sat'      => trim($rd['sat'] ?: 'PRS'),
                            'qty_po'   => $qVal,
                            'qty'      => $qVal,
                            'kem'      => 'BX',
                            'jml_kem'  => max(1, (int)ceil($qVal / 40)),
                            'net'      => round($qVal * 0.15, 2),
                            'brt'      => round($qVal * 0.17, 2),
                            'hrg'      => $pVal,
                            'fob'      => $tVal,
                            'bc_no'    => trim($rd['bc_no'] ?? '')
                        ];
                    }
                }
            } else {
                // Sales Invoice
                $sqlDtl = "SELECT 
                    t26.c003 AS item_code, 
                    MAX(t26.c004) AS item_name, 
                    SUM(t26.c005) AS qty, 
                    t26.c007 AS price, 
                    SUM(t26.c031) AS total, 
                    MAX(t26.c015) AS sat,
                    MAX(t25.c010) AS partner_name,
                    MAX(t25.c021) AS partner_cd
                FROM cwldata..t025 t25 WITH (NOLOCK) 
                JOIN cwldata..t026 t26 WITH (NOLOCK) 
                    ON t25.c021 = t26.c044 
                    AND t25.c022 = t26.c045 
                    AND t25.mesocomp = t26.mesocomp 
                WHERE (t25.c045 = ? OR t25.c055 = ? OR t25.c044 = ?) 
                  AND t26.c055 <> 13 
                  AND t26.c003 <> 'TEXT'
                GROUP BY t26.c003, t26.c007
                ORDER BY t26.c003";

                $foundInT25 = false;
                $resDtl = @sqlsrv_query($conn, $sqlDtl, [$docNo, $docNo, $docNo]);
                if ($resDtl) {
                    while ($rd = sqlsrv_fetch_array($resDtl, SQLSRV_FETCH_ASSOC)) {
                        $foundInT25 = true;
                        if (!$partnerData && !empty($rd['partner_cd'])) {
                            $partnerData = getWinlinePartnerInfo($conn, $type, $rd['partner_cd'], $docNo);
                        }
                        $qVal = (float)$rd['qty'];
                        $pVal = (float)$rd['price'];
                        $tVal = (float)$rd['total'];
                        if ($tVal == 0 && $qVal > 0 && $pVal > 0) $tVal = $qVal * $pVal;

                        $itemCode = trim($rd['item_code']);
                        $hsCode = lookupItemHsCode($conn, $koneksi, $itemCode);

                        $items[] = [
                            'seri'     => $seri++,
                            'doc_no'   => $docNo,
                            'kode'     => $itemCode,
                            'hs'       => $hsCode,
                            'uraian'   => trim($rd['item_name']),
                            'sat'      => trim($rd['sat'] ?: ($type === 'sales_invoice' ? 'PR' : 'PCE')),
                            'qty_po'   => $qVal,
                            'qty'      => $qVal,
                            'kem'      => ($type === 'dn_transfer') ? 'BX' : 'CT',
                            'jml_kem'  => max(1, (int)ceil($qVal / 40)),
                            'net'      => round($qVal * 0.15, 2),
                            'brt'      => round($qVal * 0.17, 2),
                            'hrg'      => $pVal,
                            'fob'      => $tVal
                        ];
                    }
                }

                // Fallback jika tidak ditemukan di t025 tetapi ada di pur_order2cash_sales
                if (!$foundInT25 && $type === 'sales_invoice') {
                    $sqlSales = "SELECT inv_no, dn_no, customer, cust_cd, ctn, qty, gw, nw, category 
                                 FROM pur_order2cash_sales WITH (NOLOCK) 
                                 WHERE inv_no = ? OR dn_no = ?";
                    $resSales = @sqlsrv_query($conn, $sqlSales, [$docNo, $docNo]);
                    if ($resSales) {
                        while ($rs = sqlsrv_fetch_array($resSales, SQLSRV_FETCH_ASSOC)) {
                            if (!$partnerData && !empty($rs['cust_cd'])) {
                                $partnerData = getWinlinePartnerInfo($conn, 'sales_invoice', $rs['cust_cd'], $docNo);
                            }
                            $qVal = (float)($rs['qty'] ?: 1);
                            $nw   = (float)($rs['nw'] ?: ($qVal * 0.15));
                            $gw   = (float)($rs['gw'] ?: ($nw * 1.1));
                            $ctn  = max(1, (int)($rs['ctn'] ?: ceil($qVal / 40)));
                            $pVal = 1.0;
                            $tVal = $qVal * $pVal;

                            $itemCode = trim($rs['dn_no'] ?: 'ITEM-' . $seri);
                            $hsCode = lookupItemHsCode($conn, $koneksi, $itemCode);

                            $items[] = [
                                'seri'     => $seri++,
                                'doc_no'   => $docNo,
                                'kode'     => $itemCode,
                                'hs'       => $hsCode,
                                'uraian'   => 'PRODUCT ' . trim($rs['category'] ?: 'FINISHED GOODS'),
                                'sat'      => 'PR',
                                'qty_po'   => $qVal,
                                'qty'      => $qVal,
                                'kem'      => 'CT',
                                'jml_kem'  => $ctn,
                                'net'      => round($nw, 2),
                                'brt'      => round($gw, 2),
                                'hrg'      => $pVal,
                                'fob'      => $tVal
                            ];
                        }
                    }
                }
            }
        }

        if (empty($partnerData) && !empty($docNos)) {
            $partnerData = getWinlinePartnerInfo($conn, $type, '', $docNos[0]);
        }

        return [
            'items'   => $items,
            'valuta'  => $valuta,
            'partner' => $partnerData
        ];
    }
}

if (!function_exists('executeWinlineH2hIntegration')) {
    function executeWinlineH2hIntegration($koneksi, $cmpId, $nomorAju, array $docNos, $type = 'sales_invoice', $targetBc = '27', $customItems = null, $createHeaderIfMissing = true, array $itemMappings = [], array $extraOptions = []) {
        $escCmp = $koneksi->real_escape_string($cmpId);
        $cleanBc = preg_replace('/[^0-9]/', '', $targetBc);
        if (empty($cleanBc)) $cleanBc = '27';

        // 1. Ambil Profil Perusahaan
        $company = [];
        $resCmp = $koneksi->query("SELECT * FROM bc_ceisa_company WHERE cmp_id = '$escCmp' LIMIT 1");
        if ($resCmp && $rC = $resCmp->fetch_assoc()) {
            $company = $rC;
        }

        // Auto-generate Nomor AJU jika belum disediakan
        if (empty($nomorAju)) {
            $kodeDok6 = str_pad($cleanBc, 6, '0', STR_PAD_LEFT);
            $kdCmp6   = substr(preg_replace('/[^0-9]/', '', $company['npwp'] ?? '010816000000000'), 0, 6);
            if (strlen($kdCmp6) < 6) $kdCmp6 = str_pad($kdCmp6, 6, '0', STR_PAD_RIGHT);
            $tgl8     = date('Ymd');
            $prefixAju = $kodeDok6 . $kdCmp6 . $tgl8;

            $qSeq = $koneksi->query("SELECT nomor_aju FROM bc_ceisa_header WHERE nomor_aju LIKE '{$prefixAju}%' ORDER BY nomor_aju DESC LIMIT 1");
            $lastSeq = 0;
            if ($qSeq && $rSeq = $qSeq->fetch_assoc()) {
                $lastSeq = (int)substr($rSeq['nomor_aju'], -6);
            }
            $newSeq = str_pad($lastSeq + 1, 6, '0', STR_PAD_LEFT);
            $nomorAju = $prefixAju . $newSeq;
        }
        $escAju = $koneksi->real_escape_string($nomorAju);

        $conn = getWinlineDb();
        $combinedItems = [];
        $valuta = in_array($cleanBc, ['40']) ? 'IDR' : 'USD';
        $partnerData = null;

        // Cek Custom Items (misal dari Prorata Qty Modal)
        if (!empty($customItems) && is_array($customItems)) {
            $sr = 1;
            foreach ($customItems as $ci) {
                $actualQty = (float)($ci['jumlah_satuan'] ?? ($ci['qty_actual'] ?? ($ci['qty'] ?? 1)));
                $origQty   = (float)($ci['qty_po'] ?? $actualQty);
                $ratio     = ($origQty > 0) ? ($actualQty / $origQty) : 1;
                $hrg       = (float)($ci['harga_satuan'] ?? ($ci['hrg'] ?? 0));
                $fob       = isset($ci['total_fob']) ? (float)$ci['total_fob'] : round($actualQty * $hrg, 2);
                $net       = isset($ci['netto']) ? (float)$ci['netto'] : round(((float)($origQty * 0.2)) * $ratio, 2);
                $brt       = isset($ci['bruto']) ? (float)$ci['bruto'] : round(((float)($origQty * 0.22)) * $ratio, 2);

                $itemCode  = trim($ci['kode_barang'] ?? ($ci['kode'] ?? ''));
                $itemHs    = trim($ci['hs'] ?? ($ci['no_hs'] ?? ($ci['pos_tarif'] ?? '')));
                if (empty($itemHs)) {
                    $itemHs = lookupItemHsCode($conn, $koneksi, $itemCode);
                }

                $combinedItems[] = [
                    'seri'     => $sr++,
                    'kode'     => $itemCode,
                    'hs'       => $itemHs,
                    'uraian'   => trim($ci['uraian'] ?? 'Barang Winline ERP'),
                    'sat'      => trim($ci['kode_satuan'] ?? ($ci['sat'] ?? 'PCE')),
                    'qty_po'   => $origQty,
                    'qty'      => $actualQty,
                    'kem'      => trim($ci['kode_kemasan'] ?? 'CT'),
                    'jml_kem'  => max(1, (int)ceil($actualQty / 50)),
                    'net'      => $net,
                    'brt'      => $brt,
                    'hrg'      => $hrg,
                    'fob'      => $fob
                ];
            }
        } else {
            // Tarik otomatis dari SQL Server Winline
            $winlineRes = getWinlineDocumentItems($conn, $type, $docNos, $koneksi, $extraOptions);
            $combinedItems = $winlineRes['items'];
            if (!empty($winlineRes['valuta'])) $valuta = $winlineRes['valuta'];
            $partnerData = $winlineRes['partner'];
        }

        if (empty($partnerData) && $conn && !empty($docNos)) {
            $partnerData = getWinlinePartnerInfo($conn, $type, '', $docNos[0]);
        }

        if (empty($combinedItems)) {
            // Fallback default sample item jika offline / data kosong
            $combinedItems = [
                ['seri' => 1, 'kode' => 'SH-OUT-001', 'hs' => '64062020', 'uraian' => 'OUTSOLE TPU ADIDAS PREDATOR FG SIZE 42', 'sat' => 'PR', 'qty_po' => 600, 'qty' => 600, 'kem' => 'CT', 'jml_kem' => 30, 'net' => 180, 'brt' => 195, 'hrg' => ($valuta === 'IDR' ? 75000 : 5.25), 'fob' => ($valuta === 'IDR' ? 45000000 : 3150.00)]
            ];
        }

        // =========================================================================
        // MASTER BARANG RESOLUTION & GROUPING (bc_material)
        // =========================================================================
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
        // Fallback master jika plant aktif belum terdata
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

        // 1. Terapkan pemetaan manual atau auto-match candidate level (L3 -> L2 -> L1)
        foreach ($combinedItems as &$it) {
            $rawCode = trim($it['kode']);
            $upperCode = strtoupper($rawCode);
            $targetCode = $rawCode;

            // Prioritas 1: Mappings eksplisit dari client (Edit Massal / Manual)
            if (!empty($itemMappings)) {
                if (isset($itemMappings[$rawCode])) {
                    $targetCode = trim($itemMappings[$rawCode]);
                } elseif (isset($itemMappings[$upperCode])) {
                    $targetCode = trim($itemMappings[$upperCode]);
                } else {
                    // Cari case-insensitive
                    foreach ($itemMappings as $mk => $mv) {
                        if (strcasecmp(trim($mk), $rawCode) === 0) {
                            $targetCode = trim($mv);
                            break;
                        }
                    }
                }
            }

            // Prioritas 2: Jika belum terdaftar di bc_material, cek candidate hierarchy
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

            $it['kode'] = $targetCode;
            $targetUpper = strtoupper($targetCode);
            if (isset($masterMaterials[$targetUpper])) {
                $mInfo = $masterMaterials[$targetUpper];
                if (!empty($mInfo['uraian'])) $it['uraian'] = $mInfo['uraian'];
                if (!empty($mInfo['hs']))     $it['hs']     = $mInfo['hs'];
                if (!empty($mInfo['sat']))    $it['sat']    = $mInfo['sat'];
            }
        }
        unset($it);

        // 2. PROTEKSI H2H: Validasi apakah semua item terdaftar di bc_material
        $unregisteredList = [];
        foreach ($combinedItems as $it) {
            $k = strtoupper(trim($it['kode']));
            if (!isset($masterMaterials[$k])) {
                $unregisteredList[] = $it['kode'];
            }
        }
        if (!empty($unregisteredList)) {
            $uniqueUnreg = array_values(array_unique($unregisteredList));
            return [
                'success'      => false,
                'status'       => 'VALIDATION_ERROR',
                'message'      => 'Transfer H2H Ditolak! Terdapat ' . count($uniqueUnreg) . ' kode barang yang BELUM TERDAFTAR di Master IT Inventory (bc_material) untuk plant ' . $cmpId . ': ' . implode(', ', $uniqueUnreg) . '. Harap lakukan pemetaan kode barang terlebih dahulu.',
                'unregistered' => $uniqueUnreg
            ];
        }

        // 3. GROUPING: Konsolidasi item dengan kode barang & satuan yang sama
        $groupedItems = [];
        foreach ($combinedItems as $it) {
            $cleanKode = strtoupper(trim($it['kode']));
            $cleanSat  = strtoupper(trim($it['sat']));
            if ($cleanSat === 'PRS') $cleanSat = 'PR';
            $gKey = $cleanKode . '||' . $cleanSat;

            if (!isset($groupedItems[$gKey])) {
                $groupedItems[$gKey] = $it;
                $groupedItems[$gKey]['kode'] = $cleanKode;
                $groupedItems[$gKey]['sat']  = $cleanSat;
            } else {
                $groupedItems[$gKey]['qty']     += (float)$it['qty'];
                $groupedItems[$gKey]['qty_po']  += (float)($it['qty_po'] ?? $it['qty']);
                $groupedItems[$gKey]['fob']     += (float)$it['fob'];
                $groupedItems[$gKey]['net']     += (float)$it['net'];
                $groupedItems[$gKey]['brt']     += (float)$it['brt'];
                $groupedItems[$gKey]['jml_kem'] += (int)$it['jml_kem'];
            }
        }

        $finalItems = [];
        $sr = 1;
        foreach ($groupedItems as $g) {
            $g['seri'] = $sr++;
            $g['hrg']  = ($g['qty'] > 0) ? round($g['fob'] / $g['qty'], 5) : 0;
            $finalItems[] = $g;
        }
        $combinedItems = $finalItems;

        // Akumulasi total
        $totFob = 0; $totNet = 0; $totBrt = 0; $totQty = 0; $totKem = 0;
        foreach ($combinedItems as $it) {
            $totFob += $it['fob'];
            $totNet += $it['net'];
            $totBrt += $it['brt'];
            $totQty += $it['qty'];
            $totKem += $it['jml_kem'];
        }

        $koneksi->begin_transaction();
        try {
            $kodeKantor = $company['kode_kantor'] ?? '050900';

            // 1. Cek Header Staging
            $chkH = $koneksi->query("SELECT nomor_aju, ndpbm FROM bc_ceisa_header WHERE nomor_aju = '$escAju' LIMIT 1");
            $headerExists = ($chkH && $chkH->num_rows > 0);
            $ndpbm = 1.0;
            if ($headerExists) {
                $rH = $chkH->fetch_assoc();
                $ndpbm = floatval($rH['ndpbm'] ?: 1.0);
            }

            $hargaPenyerahan = ($valuta === 'IDR') ? $totFob : round($totFob * $ndpbm, 2);
            $partnerCountryIso = normalizeIsoCountryCode($partnerData['country'] ?? '', $koneksi);
            $escNegTujuan = ($cleanBc === '30' && $partnerCountryIso !== 'ID') ? $partnerCountryIso : '';
            $kodeKantorTujuan = !empty($extraOptions['to_loc_kode_kantor']) ? $koneksi->real_escape_string($extraOptions['to_loc_kode_kantor']) : $kodeKantor;
            $kodeJenisTpb = ($cleanBc === '27') ? '1' : '';
            $kodeTujuanPengiriman = ($cleanBc === '27') ? '1' : '';

            // Cari default TTD & kantor dari bc_ceisa_setaju
            $escBc = $koneksi->real_escape_string($cleanBc);
            $escBc2 = $koneksi->real_escape_string(substr(str_pad($cleanBc, 2, '0', STR_PAD_LEFT), 0, 2));
            $qSet = $koneksi->query("SELECT * FROM bc_ceisa_setaju WHERE cmp_id = '$escCmp' AND (bc = '$escBc' OR bc = '$escBc2') ORDER BY IF(bc = '$escBc', 0, 1) LIMIT 1");
            $rSet = ($qSet && $qSet->num_rows > 0) ? array_change_key_case($qSet->fetch_assoc(), CASE_LOWER) : [];

            $defNamaTtd = !empty($rSet['nama_ttd']) ? $koneksi->real_escape_string($rSet['nama_ttd']) : '';
            $defJabTtd  = !empty($rSet['jabatan_ttd']) ? $koneksi->real_escape_string($rSet['jabatan_ttd']) : '';
            $defKotaTtd = !empty($rSet['kota_ttd']) ? $koneksi->real_escape_string($rSet['kota_ttd']) : '';
            if (!empty($rSet['kode_kantor'])) {
                $kodeKantor = $koneksi->real_escape_string($rSet['kode_kantor']);
            }

            if ($headerExists) {
                $koneksi->query("UPDATE bc_ceisa_header SET
                    kode_dokumen = '$cleanBc',
                    kode_kantor = IF(kode_kantor IS NULL OR kode_kantor = '', '$kodeKantor', kode_kantor),
                    kode_kantor_tujuan = IF('$cleanBc' = '27', '$kodeKantorTujuan', kode_kantor_tujuan),
                    kode_jenis_tpb = IF('$cleanBc' = '27', '$kodeJenisTpb', kode_jenis_tpb),
                    kode_tujuan_pengiriman = IF('$cleanBc' = '27', '$kodeTujuanPengiriman', kode_tujuan_pengiriman),
                    kode_valuta = '$valuta',
                    kode_negara_tujuan = '$escNegTujuan',
                    nama_pernyataan = IF(nama_pernyataan IS NULL OR nama_pernyataan = '', '$defNamaTtd', nama_pernyataan),
                    jabatan_pernyataan = IF(jabatan_pernyataan IS NULL OR jabatan_pernyataan = '', '$defJabTtd', jabatan_pernyataan),
                    kota_pernyataan = IF(kota_pernyataan IS NULL OR kota_pernyataan = '', '$defKotaTtd', kota_pernyataan),
                    fob = $totFob,
                    cif = $totFob,
                    harga_penyerahan = $hargaPenyerahan,
                    netto = $totNet,
                    bruto = $totBrt,
                    upd_time = NOW(),
                    user_id = 'WINLINE'
                    WHERE nomor_aju = '$escAju'");
            } elseif ($createHeaderIfMissing) {
                $koneksi->query("INSERT INTO bc_ceisa_header (
                    cmp_id, nomor_aju, kode_dokumen, kode_kantor, kode_kantor_tujuan, kode_jenis_tpb, kode_tujuan_pengiriman,
                    kode_valuta, kode_negara_tujuan, fob, cif, harga_penyerahan, netto, bruto,
                    nama_pernyataan, jabatan_pernyataan, kota_pernyataan,
                    tanggal_pernyataan, user_id, upd_time
                ) VALUES (
                    '$escCmp', '$escAju', '$cleanBc', '$kodeKantor', '$kodeKantorTujuan', '$kodeJenisTpb', '$kodeTujuanPengiriman',
                    '$valuta', '$escNegTujuan', $totFob, $totFob, $hargaPenyerahan, $totNet, $totBrt,
                    '$defNamaTtd', '$defJabTtd', '$defKotaTtd',
                    CURDATE(), 'WINLINE', NOW()
                )");
            }

            // 2. Refresh Staging Barang
            $koneksi->query("DELETE FROM bc_ceisa_barang WHERE nomor_aju = '$escAju'");
            $seriBarang = 1;
            foreach ($combinedItems as $it) {
                $escKode = $koneksi->real_escape_string($it['kode']);
                $escHs   = $koneksi->real_escape_string($it['hs'] ?? '');
                if (empty($escHs)) {
                    $escHs = $koneksi->real_escape_string(lookupItemHsCode($conn, $koneksi, $it['kode']));
                }
                $escUraian = $koneksi->real_escape_string($it['uraian']);
                $escSat = $koneksi->real_escape_string($it['sat']);
                if ($escSat === 'PRS') $escSat = 'PR'; // Normalisasi PRS -> PR CEISA
                $escKem = $koneksi->real_escape_string($it['kem']);
                $itemHrgPenyerahan = ($valuta === 'IDR') ? $it['fob'] : round($it['fob'] * $ndpbm, 2);

                $koneksi->query("INSERT INTO bc_ceisa_barang (
                    cmp_id, nomor_aju, seri_barang, hs, kode_barang, uraian, kode_satuan, jumlah_satuan,
                    kode_kemasan, jumlah_kemasan, netto, bruto, harga_satuan, fob, cif, cif_rupiah,
                    harga_penyerahan, user_id, upd_time
                ) VALUES (
                    '$escCmp', '$escAju', $seriBarang, '$escHs', '$escKode', '$escUraian', '$escSat', {$it['qty']},
                    '$escKem', {$it['jml_kem']}, {$it['net']}, {$it['brt']}, {$it['hrg']}, {$it['fob']}, {$it['fob']}, {$itemHrgPenyerahan},
                    {$itemHrgPenyerahan}, 'WINLINE', NOW()
                )");

                // IT Inventory (bc_1ab2) jika tipe Purchase Order
                if ($type === 'purchase_order') {
                    $chk1ab = $koneksi->query("SHOW TABLES LIKE 'bc_1ab2'");
                    if ($chk1ab && $chk1ab->num_rows > 0) {
                        $poDocFirst = $docNos[0] ?? '';
                        $vendorName = $koneksi->real_escape_string($partnerData['name'] ?? 'SUPPLIER WINLINE');
                        $vendorNpwp = $koneksi->real_escape_string($partnerData['npwp'] ?? '');

                        require_once __DIR__ . '/includes/klas_guard_helper.php'; $wlKlas = $koneksi->real_escape_string(resolveSafeKlasFor1ab2($koneksi, (string)$it['kode'], (string)$cmpId, (string)$it['uraian'], (string)$it['hs'], (string)$it['sat'], 'A', (string)$cleanBc, (string)($partnerData['name'] ?? ''))); $koneksi->query("INSERT INTO bc_1ab2 (
                            cmp_id, BC, NOMOR_DAFTAR, TANGGAL_DAFTAR, NO_BUKTI, TGL_BUKTI,
                            NOMOR_AJU, NOMOR_PO, SERI_BARANG, KODE_BARANG, POS_TARIF, URAIAN, KLAS, UNIT,
                            QTY, QTY_AKTUAL, NILAI, CIF, NETTO, GROSS, AB, NAMA_BS, NPWP_BS, TGL_PROSES, CRT_DT, CRT_USER
                        ) VALUES (
                            '$escCmp', '$cleanBc', '-', CURDATE(), '$poDocFirst', CURDATE(),
                            '$escAju', '$poDocFirst', $seriBarang, '$escKode', '$escHs', '$escUraian', '$wlKlas', '$escSat',
                            {$it['qty_po']}, {$it['qty']}, {$it['fob']}, {$it['fob']}, {$it['net']}, {$it['brt']}, 'A',
                            '$vendorName', '$vendorNpwp', CURDATE(), CURDATE(), 'WINLINE'
                        ) ON DUPLICATE KEY UPDATE
                            POS_TARIF = VALUES(POS_TARIF), KLAS = VALUES(KLAS),
                            QTY_AKTUAL = VALUES(QTY_AKTUAL),
                            NILAI = VALUES(NILAI),
                            CIF = VALUES(CIF),
                            NETTO = VALUES(NETTO),
                            GROSS = VALUES(GROSS),
                            NOMOR_AJU = VALUES(NOMOR_AJU),
                            NAMA_BS = VALUES(NAMA_BS),
                            NPWP_BS = VALUES(NPWP_BS),
                            TGL_PROSES = VALUES(TGL_PROSES)");
                    }
                }
                $seriBarang++;
            }

            // 3. Refresh Dokumen Pelengkap
            $kodeDokPelengkap = ($type === 'purchase_order') ? '999' : (($type === 'dn_transfer') ? '217' : '380');
            $koneksi->query("DELETE FROM bc_ceisa_dokumen WHERE nomor_aju = '$escAju' AND kode_dokumen IN ('380', '217', '999')");
            
            $maxDocSeri = 0;
            $qMaxDoc = $koneksi->query("SELECT MAX(seri) AS m FROM bc_ceisa_dokumen WHERE nomor_aju = '$escAju'");
            if ($qMaxDoc && $rMax = $qMaxDoc->fetch_assoc()) {
                $maxDocSeri = (int)($rMax['m'] ?? 0);
            }

            foreach ($docNos as $dn) {
                $maxDocSeri++;
                $escDn = $koneksi->real_escape_string($dn);
                $koneksi->query("INSERT INTO bc_ceisa_dokumen (
                    cmp_id, nomor_aju, seri, kode_dokumen, nomor_dokumen, tanggal_dokumen, user_id, upd_time
                ) VALUES (
                    '$escCmp', '$escAju', $maxDocSeri, '$kodeDokPelengkap', '$escDn', CURDATE(), 'WINLINE', NOW()
                )");
            }

            // Khusus BC 3.0 (PEB): CEISA 4.0 mewajibkan ada Dokumen 380 (Invoice) dan 217 (Packing List)
            if ($cleanBc === '30') {
                $chkPl = $koneksi->query("SELECT 1 FROM bc_ceisa_dokumen WHERE nomor_aju = '$escAju' AND kode_dokumen = '217' LIMIT 1");
                if ($chkPl && $chkPl->num_rows === 0) {
                    $maxDocSeri++;
                    $invDoc = $docNos[0] ?? 'INVOICE';
                    $plDoc = $koneksi->real_escape_string('PL-' . $invDoc);
                    $koneksi->query("INSERT INTO bc_ceisa_dokumen (
                        cmp_id, nomor_aju, seri, kode_dokumen, nomor_dokumen, tanggal_dokumen, user_id, upd_time
                    ) VALUES (
                        '$escCmp', '$escAju', $maxDocSeri, '217', '$plDoc', CURDATE(), 'WINLINE', NOW()
                    )");
                }
            }

            // 4. Refresh Kemasan Staging
            $koneksi->query("DELETE FROM bc_ceisa_kemasan WHERE nomor_aju = '$escAju'");
            $koneksi->query("INSERT INTO bc_ceisa_kemasan (
                cmp_id, nomor_aju, seri, kode_kemasan, jumlah_kemasan, merek, user_id, upd_time
            ) VALUES (
                '$escCmp', '$escAju', 1, 'CT', $totKem, 'FRAMAS', 'WINLINE', NOW()
            )");

            // 4b. Refresh Pengangkut Staging (Minimal 1 sarana pengangkut agar valid di CEISA 4.0)
            $chkPengangkut = $koneksi->query("SELECT 1 FROM bc_ceisa_pengangkut WHERE nomor_aju = '$escAju' LIMIT 1");
            if ($chkPengangkut && $chkPengangkut->num_rows === 0) {
                $caraAngkut = ($cleanBc === '30') ? '1' : '1';
                $koneksi->query("INSERT INTO bc_ceisa_pengangkut (
                    cmp_id, nomor_aju, seri, kode_cara_angkut, nama_pengangkut, nomor_pengangkut, kode_bendera, user_id, upd_time
                ) VALUES (
                    '$escCmp', '$escAju', 1, '$caraAngkut', '-', '-', 'ID', 'WINLINE', NOW()
                )");
            }

            // 5. Otomasi Entitas CEISA 4.0
            autoGenerateCeisaEntitas($nomorAju, $cleanBc, $company, $partnerData ?: ['name' => 'PARTNER WINLINE'], $type, $koneksi, $extraOptions);

            // 6. Update status nomor_aju balik ke Winline jika Sales Invoice
            if ($conn && $type === 'sales_invoice') {
                foreach ($docNos as $dn) {
                    @sqlsrv_query($conn, "UPDATE pur_order2cash_sales SET nomor_aju = ? WHERE inv_no = ? OR dn_no = ?", [$nomorAju, $dn, $dn]);
                }
            }

            $koneksi->commit();

            $docCount = count($docNos);
            $docSummary = ($docCount > 1) ? "$docCount dokumen (" . implode(', ', array_slice($docNos, 0, 3)) . "...)" : ($docNos[0] ?? '-');

            return [
                'success'     => true,
                'status'      => 'OK',
                'nomor_aju'   => $nomorAju,
                'kode_bc'     => $cleanBc,
                'doc_count'   => $docCount,
                'total_items' => count($combinedItems),
                'item_count'  => count($combinedItems),
                'partner'     => $partnerData['name'] ?? '',
                'total_qty'   => $totQty,
                'total_fob'   => $totFob,
                'valuta'      => $valuta,
                'message'     => "Berhasil mengintegrasikan $docSummary dari Winline ERP ke Staging BC $cleanBc! ($seriBarang item barang & entitas resmi)."
            ];
        } catch (\Throwable $e) {
            $koneksi->rollback();
            return [
                'success' => false,
                'status'  => 'ERROR',
                'message' => 'Gagal integrasi Winline ERP: ' . $e->getMessage()
            ];
        }
    }
}
