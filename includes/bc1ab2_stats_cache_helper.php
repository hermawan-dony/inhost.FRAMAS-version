<?php
/**
 * Shared Pre-Aggregated Cache Helper untuk Statistik Kode Barang pada bc_1ab2.
 * Menghindari full/multi-chunk scan 900rb+ baris bc_1ab2 di setiap muat halaman,
 * sembari menjaga sinkronisasi otomatis lewat pengecekan cepat jumlah baris (COUNT).
 */

if (!function_exists('ensureBc1ab2StatsCacheTables')) {
    function ensureBc1ab2StatsCacheTables($koneksi) {
        static $done = false;
        if ($done || !$koneksi) return;
        $done = true;

        @$koneksi->query("CREATE TABLE IF NOT EXISTS `bc_1ab2_kode_stats_cache` (
            `KODE_BARANG` varchar(100) NOT NULL,
            `cmp_id` varchar(30) NOT NULL DEFAULT '',
            `tx_cnt` int NOT NULL DEFAULT 0,
            `tx_in` int NOT NULL DEFAULT 0,
            `tx_out` int NOT NULL DEFAULT 0,
            `last_dt` varchar(10) NOT NULL DEFAULT '',
            PRIMARY KEY (`KODE_BARANG`, `cmp_id`),
            KEY `idx_cache_kb_upper` (`KODE_BARANG`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        @$koneksi->query("CREATE TABLE IF NOT EXISTS `bc_1ab2_kode_stats_meta` (
            `id` tinyint NOT NULL,
            `total_rows` bigint NOT NULL DEFAULT 0,
            `updated_at` datetime DEFAULT NULL,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
}

if (!function_exists('ensureFreshBc1ab2StatsCache')) {
    function ensureFreshBc1ab2StatsCache($koneksi, $forceRebuild = false) {
        ensureBc1ab2StatsCacheTables($koneksi);

        $liveCount = (int)($koneksi->query("SELECT COUNT(1) FROM bc_1ab2")->fetch_row()[0] ?? 0);
        $metaRow = null;
        $qMeta = @$koneksi->query("SELECT total_rows, updated_at FROM bc_1ab2_kode_stats_meta WHERE id = 1 LIMIT 1");
        if ($qMeta) {
            $metaRow = $qMeta->fetch_assoc();
            $qMeta->free();
        }
        $cachedRowsCnt = (int)($koneksi->query("SELECT COUNT(1) FROM bc_1ab2_kode_stats_cache")->fetch_row()[0] ?? 0);

        if (!$forceRebuild && $metaRow !== null && (int)$metaRow['total_rows'] === $liveCount && ($liveCount === 0 || $cachedRowsCnt > 0)) {
            return true;
        }

        // Rebuild ringkasan memakai covering index idx_1ab2_kode_cov agar tidak menyentuh data row utama
        $koneksi->query("TRUNCATE TABLE bc_1ab2_kode_stats_cache");
        $sqlRebuild = "INSERT INTO bc_1ab2_kode_stats_cache (KODE_BARANG, cmp_id, tx_cnt, tx_in, tx_out, last_dt)
                       SELECT
                           UPPER(TRIM(KODE_BARANG)) AS kb,
                           UPPER(TRIM(IFNULL(cmp_id, ''))) AS cmp,
                           COUNT(1) AS tx_cnt,
                           SUM(CASE WHEN AB = 'A' THEN 1 ELSE 0 END) AS tx_in,
                           SUM(CASE WHEN AB = 'B' THEN 1 ELSE 0 END) AS tx_out,
                           SUBSTRING(IFNULL(MAX(TANGGAL_DAFTAR), ''), 1, 10) AS last_dt
                       FROM bc_1ab2 FORCE INDEX (idx_1ab2_kode_cov)
                       WHERE KODE_BARANG > ''
                       GROUP BY UPPER(TRIM(KODE_BARANG)), UPPER(TRIM(IFNULL(cmp_id, '')))
                       ORDER BY NULL
                       ON DUPLICATE KEY UPDATE
                           tx_cnt  = bc_1ab2_kode_stats_cache.tx_cnt + VALUES(tx_cnt),
                           tx_in   = bc_1ab2_kode_stats_cache.tx_in + VALUES(tx_in),
                           tx_out  = bc_1ab2_kode_stats_cache.tx_out + VALUES(tx_out),
                           last_dt = GREATEST(bc_1ab2_kode_stats_cache.last_dt, VALUES(last_dt))";
        $ok = false;
        try {
            $ok = (bool)$koneksi->query($sqlRebuild);
        } catch (\Throwable $e) {
            try {
                $koneksi->query("TRUNCATE TABLE bc_1ab2_kode_stats_cache");
                $sqlFallback = str_replace(" FORCE INDEX (idx_1ab2_kode_cov)", "", $sqlRebuild);
                $ok = (bool)$koneksi->query($sqlFallback);
            } catch (\Throwable $e2) {
                $ok = false;
            }
        }

        if ($ok) {
            $koneksi->query("INSERT INTO bc_1ab2_kode_stats_meta (id, total_rows, updated_at)
                             VALUES (1, $liveCount, NOW())
                             ON DUPLICATE KEY UPDATE total_rows = VALUES(total_rows), updated_at = NOW()");
            return true;
        }
        return false;
    }
}

if (!function_exists('loadAllBc1ab2StatsFromCache')) {
    function loadAllBc1ab2StatsFromCache($koneksi, $withPerPlant = true) {
        if (!ensureFreshBc1ab2StatsCache($koneksi)) {
            return null;
        }
        $q = $koneksi->query("SELECT KODE_BARANG, cmp_id, tx_cnt, tx_in, tx_out, last_dt FROM bc_1ab2_kode_stats_cache");
        if (!$q) return null;

        $byPlantKode = [];
        $byKodeAll   = [];
        while ($t = $q->fetch_row()) {
            $kbKey  = strtolower($t[0]);
            $cmp    = $t[1];
            $cnt    = (int)$t[2];
            $inC    = (int)$t[3];
            $outC   = (int)$t[4];
            $lastDt = $t[5];

            if ($withPerPlant && $cmp !== '') {
                $byPlantKode[$cmp . '|' . $kbKey] = [
                    'cnt'     => $cnt,
                    'in'      => $inC,
                    'out'     => $outC,
                    'last_dt' => $lastDt,
                ];
            }
            if (!isset($byKodeAll[$kbKey])) {
                $byKodeAll[$kbKey] = ['cnt' => 0, 'in' => 0, 'out' => 0, 'last_dt' => '', 'plants' => []];
            }
            $byKodeAll[$kbKey]['cnt'] += $cnt;
            $byKodeAll[$kbKey]['in']  += $inC;
            $byKodeAll[$kbKey]['out'] += $outC;
            if ($lastDt !== '' && $lastDt > $byKodeAll[$kbKey]['last_dt']) {
                $byKodeAll[$kbKey]['last_dt'] = $lastDt;
            }
            if ($cmp !== '') {
                $byKodeAll[$kbKey]['plants'][$cmp] = ($byKodeAll[$kbKey]['plants'][$cmp] ?? 0) + $cnt;
            }
        }
        $q->free();

        return ['byPlantKode' => $byPlantKode, 'byKodeAll' => $byKodeAll];
    }
}
