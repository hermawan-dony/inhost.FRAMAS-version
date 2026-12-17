<?php
/**
 * Helper Validasi & Penentuan Lokasi Plant Dokumen Pabean (Multi-Tenant PT FRAMAS INDONESIA)
 * Mendukung identifikasi dan resolusi lokasi plant (FRM-1, FRM-2, FRM-3, PDPLB)
 * berdasarkan Nomor Pengajuan (AJU), data staging bc_ceisa_entitas, serta arah arus BC 2.7.
 */

if (!function_exists('detectPlantFromAju')) {
    function detectPlantFromAju($aju) {
        $cleanAju = strtoupper(trim((string)$aju));
        if (strpos($cleanAju, 'FRM01') !== false) return 'FRM-1';
        if (strpos($cleanAju, 'FRM02') !== false) return 'FRM-2';
        if (strpos($cleanAju, 'FRM03') !== false) return 'FRM-3';
        if (strpos($cleanAju, 'PDPLB') !== false || strpos($cleanAju, 'FPDPLB') !== false) return 'PDPLB';
        return null;
    }
}

if (!function_exists('detectPlantFromText')) {
    function detectPlantFromText($text) {
        $t = strtoupper(trim((string)$text));
        if (empty($t)) return null;

        // Plant 3: Ramin / Delta Silicon 6
        if (strpos($t, 'RAMIN') !== false || 
            strpos($t, 'G6A') !== false || 
            strpos($t, 'SILICON 6') !== false || 
            strpos($t, 'SILICON VI') !== false || 
            strpos($t, 'JAYAMUKTI') !== false || 
            strpos($t, '248/KM.4/WBC.08') !== false) {
            return 'FRM-3';
        }

        // Plant 2: Kenari / Delta Silicon 5
        if (strpos($t, 'KENARI') !== false || 
            strpos($t, 'DS5') !== false || 
            strpos($t, 'SILICON 5') !== false || 
            strpos($t, 'CICAU') !== false || 
            strpos($t, '249/MK/WBC.08') !== false || 
            strpos($t, 'KEP-774/WBC.09') !== false) {
            return 'FRM-2';
        }

        // PDPLB: Kawasan Berikat PLB Blok O MM2100
        if (strpos($t, 'BLOK O') !== false || 
            strpos($t, 'O-1-2') !== false || 
            strpos($t, 'PDPLB') !== false ||
            (strpos($t, 'PLB') !== false && strpos($t, 'FRAMAS') !== false)) {
            return 'PDPLB';
        }

        // Plant 1: Kenari/Sulawesi MM2100 Blok M
        if (strpos($t, 'MM 2100') !== false || 
            strpos($t, 'MM2100') !== false || 
            strpos($t, 'SULAWESI') !== false || 
            strpos($t, 'BLOK M') !== false || 
            strpos($t, 'GANDAMEKAR') !== false || 
            strpos($t, 'GANDA MEKAR') !== false || 
            strpos($t, '241/MK/WBC.08') !== false || 
            strpos($t, '838/KM.4/2012') !== false) {
            return 'FRM-1';
        }

        return null;
    }
}

if (!function_exists('getBc1ab2PlantsMap')) {
    /**
     * Mengambil pemetaan NOMOR_AJU => daftar cmp_id valid yang tercatat di bc_1ab2 (acuan utama plant)
     */
    function getBc1ab2PlantsMap($koneksi, array $ajus) {
        $map = [];
        if (!$koneksi || empty($ajus)) return $map;

        $uniqueAjus = array_values(array_unique(array_filter(array_map('trim', $ajus))));
        if (empty($uniqueAjus)) return $map;

        foreach (array_chunk($uniqueAjus, 400) as $chunk) {
            $escChunk = array_map(function($a) use ($koneksi) {
                return "'" . $koneksi->real_escape_string($a) . "'";
            }, $chunk);
            $q = $koneksi->query("SELECT NOMOR_AJU, GROUP_CONCAT(DISTINCT cmp_id ORDER BY cmp_id) AS cmps
                                  FROM bc_1ab2
                                  WHERE cmp_id IN ('FRM-1', 'FRM-2', 'FRM-3', 'PDPLB')
                                    AND NOMOR_AJU IN (" . implode(',', $escChunk) . ")
                                  GROUP BY NOMOR_AJU");
            if ($q) {
                while ($r = $q->fetch_assoc()) {
                    $ajuKey = trim((string)($r['NOMOR_AJU'] ?? ''));
                    $plants = array_values(array_filter(array_map('trim', explode(',', (string)($r['cmps'] ?? '')))));
                    if ($ajuKey !== '' && !empty($plants)) {
                        $map[$ajuKey] = $plants;
                    }
                }
            }
        }
        return $map;
    }
}

if (!function_exists('getBc1ab2PlantsForAju')) {
    function getBc1ab2PlantsForAju($koneksi, $aju) {
        $cleanAju = trim((string)$aju);
        if (!$koneksi || $cleanAju === '') return [];
        $map = getBc1ab2PlantsMap($koneksi, [$cleanAju]);
        return $map[$cleanAju] ?? [];
    }
}

if (!function_exists('resolveDocumentPlant')) {
    /**
     * Menentukan cmp_id (plant) yang seharusnya untuk suatu dokumen pabean
     * Prioritas Utama: acuan bc_1ab2 -> fallback bc_ceisa_entitas + pola Nomor AJU + arah arus BC 2.7
     *
     * @param string $aju Nomor AJU
     * @param string $docType Jenis Dokumen (23, 40, 27, 27IN, 30, dsb.)
     * @param string $currentCmp cmp_id saat ini di header
     * @param array $entitasRows Daftar baris bc_ceisa_entitas
     * @param array|null $bc1ab2Plants Daftar cmp_id di bc_1ab2 (null = lookup otomatis via global $koneksi)
     * @return array ['plant' => string, 'ab' => 'A'|'B', 'is_mismatch' => bool, 'reason' => string]
     */
    function resolveDocumentPlant($aju, $docType, $currentCmp, $entitasRows = [], $bc1ab2Plants = null) {
        $cleanAju = trim((string)$aju);
        $cleanDoc = strtoupper(trim((string)$docType));
        $numDoc   = preg_replace('/[^0-9]/', '', $cleanDoc);
        $is27In   = ($cleanDoc === '27IN');
        $currentCmp = strtoupper(trim((string)$currentCmp));

        $validPlants = ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'];
        if ($bc1ab2Plants === null && $cleanAju !== '') {
            global $koneksi;
            if (isset($koneksi) && $koneksi) {
                $bc1ab2Plants = getBc1ab2PlantsForAju($koneksi, $cleanAju);
            } else {
                $bc1ab2Plants = [];
            }
        }
        $ab2Plants = [];
        if (is_array($bc1ab2Plants)) {
            foreach ($bc1ab2Plants as $p) {
                $pUp = strtoupper(trim((string)$p));
                if (in_array($pUp, $validPlants, true) && !in_array($pUp, $ab2Plants, true)) {
                    $ab2Plants[] = $pUp;
                }
            }
        }

        $ajuPlant = detectPlantFromAju($cleanAju);

        // Petakan entitas berdasarkan kode_entitas
        // 3: Pengusaha TPB / Pemilik Ijin
        // 7: Pengirim
        // 8: Penerima
        // 5: Pemasok LN / Luar
        // 6: Pembeli LN / Luar
        $pengusahaPlant = null;
        $pengirimPlant  = null;
        $penerimaPlant  = null;
        $penerimaIsFramas = false;
        $pengirimIsFramas = false;

        foreach ($entitasRows as $e) {
            $kode = trim((string)($e['kode_entitas'] ?? ''));
            $nama = strtoupper(trim((string)($e['nama_entitas'] ?? '')));
            $alamat = strtoupper(trim((string)($e['alamat_entitas'] ?? '')));
            $ijin = strtoupper(trim((string)($e['nomor_ijin_entitas'] ?? '')));
            $text = "$nama $alamat $ijin";

            $isFramas = (strpos($nama, 'FRAMAS') !== false);
            $detected = detectPlantFromText($text);

            if ($kode === '3') {
                if ($detected) $pengusahaPlant = $detected;
                elseif ($isFramas && $ajuPlant) $pengusahaPlant = $ajuPlant;
            } elseif ($kode === '7') {
                if ($isFramas) $pengirimIsFramas = true;
                if ($detected) $pengirimPlant = $detected;
                elseif ($isFramas && $ajuPlant) $pengirimPlant = $ajuPlant;
            } elseif ($kode === '8') {
                if ($isFramas) $penerimaIsFramas = true;
                if ($detected) $penerimaPlant = $detected;
            }
        }

        $outboundDocs = ['30', '25', '41', '261', '33', '331', '631'];
        $defaultAb = $is27In ? 'A' : (in_array($numDoc, $outboundDocs) ? 'B' : ($numDoc === '27' ? 'B' : 'A'));

        // =========================================================================
        // ACUAN UTAMA: DATA RIIL IT INVENTORY (bc_1ab2)
        // =========================================================================
        if (!empty($ab2Plants)) {
            $abForDoc = $defaultAb;
            if ($numDoc === '27' && !$is27In && $penerimaIsFramas && $penerimaPlant && $currentCmp === $penerimaPlant) {
                $abForDoc = 'A';
            }

            if (count($ab2Plants) === 1) {
                $refPlant = $ab2Plants[0];
                return [
                    'plant'       => $refPlant,
                    'ab'          => $abForDoc,
                    'is_mismatch' => ($currentCmp !== $refPlant),
                    'reason'      => "Acuan bc_1ab2 ($refPlant)"
                ];
            }

            // Dokumen tercatat di >1 plant pada bc_1ab2 (misal PIB/BC23 gabungan atau transfer antar plant)
            if ($currentCmp !== '' && in_array($currentCmp, $ab2Plants, true)) {
                return [
                    'plant'       => $currentCmp,
                    'ab'          => $abForDoc,
                    'is_mismatch' => false,
                    'reason'      => "Sesuai bc_1ab2 Multi-Plant (" . implode(', ', $ab2Plants) . ")"
                ];
            }

            // currentCmp tidak tercatat di bc_1ab2: pilih target dari entitas/AJU yang cocok dengan daftar bc_1ab2, atau yang pertama
            $candPlant = $pengusahaPlant ?: (($abForDoc === 'B' ? $pengirimPlant : $penerimaPlant) ?: $ajuPlant);
            $refPlant  = ($candPlant && in_array($candPlant, $ab2Plants, true)) ? $candPlant : $ab2Plants[0];
            return [
                'plant'       => $refPlant,
                'ab'          => $abForDoc,
                'is_mismatch' => true,
                'reason'      => "Acuan bc_1ab2 (" . implode(', ', $ab2Plants) . ")"
            ];
        }

        // =========================================================================
        // SKENARIO 1: DOKUMEN BC 2.7 / BC 2.7 IN (TRANSFER / SUBCON ANTAR TPB)
        // =========================================================================
        if ($numDoc === '27') {
            // Jika dokumen adalah 27IN (Inbound / Pemasukan ke Plant Penerima)
            if ($is27In) {
                $target = $penerimaPlant ?: $currentCmp;
                $isMis = ($target !== $currentCmp);
                return [
                    'plant'       => $target,
                    'ab'          => 'A',
                    'is_mismatch' => $isMis,
                    'reason'      => $penerimaPlant ? "Penerima Pemasukan 27IN ($target)" : "Pemasukan 27IN ($currentCmp)"
                ];
            }

            // BC 27 Regular (Keluar atau Antar Plant)
            $sender = $pengirimPlant ?: ($pengusahaPlant ?: $ajuPlant);
            $receiver = $penerimaPlant;

            // Jika transfer antar plant sesama Framas (misal FRM-1 kirim ke FRM-3)
            if ($sender && $receiver && $sender !== $receiver && $penerimaIsFramas) {
                // Dokumen ini berlaku di kedua plant:
                // Di plant penerima -> Masuk (AB = 'A')
                // Di plant pengirim -> Keluar (AB = 'B')
                if ($currentCmp === $receiver) {
                    return [
                        'plant'       => $receiver,
                        'ab'          => 'A',
                        'is_mismatch' => false,
                        'reason'      => "Transfer Antar Plant: Penerima ($receiver)"
                    ];
                } else {
                    $isMis = ($currentCmp !== $sender);
                    return [
                        'plant'       => $sender,
                        'ab'          => 'B',
                        'is_mismatch' => $isMis,
                        'reason'      => "Transfer Antar Plant: Pengirim ($sender)"
                    ];
                }
            }

            // Jika kirim ke TPB luar (Pengeluaran)
            if ($sender) {
                $isMis = ($currentCmp !== $sender);
                return [
                    'plant'       => $sender,
                    'ab'          => 'B',
                    'is_mismatch' => $isMis,
                    'reason'      => "Pengirim Dokumen BC 2.7 ($sender)"
                ];
            }
        }

        // =========================================================================
        // SKENARIO 2: DOKUMEN NON-TRANSFER (BC 20, 23, 40, 30, 25, 261, 262, 16, 28)
        // =========================================================================
        // Tentukan AB
        $outboundDocs = ['30', '25', '41', '261', '33', '331', '631'];
        $ab = in_array($numDoc, $outboundDocs) ? 'B' : 'A';

        // 1. Cek Pengusaha TPB / Alamat di bc_ceisa_entitas (Akurasi Tertinggi)
        if ($pengusahaPlant) {
            $isMis = ($currentCmp !== $pengusahaPlant);
            return [
                'plant'       => $pengusahaPlant,
                'ab'          => $ab,
                'is_mismatch' => $isMis,
                'reason'      => "Alamat Pengusaha TPB di bc_ceisa_entitas ($pengusahaPlant)"
            ];
        }

        // 2. Cek Pengirim (untuk ekspor/keluar) atau Penerima (untuk impor/masuk)
        if ($ab === 'B' && $pengirimPlant) {
            $isMis = ($currentCmp !== $pengirimPlant);
            return [
                'plant'       => $pengirimPlant,
                'ab'          => $ab,
                'is_mismatch' => $isMis,
                'reason'      => "Alamat Pengirim di bc_ceisa_entitas ($pengirimPlant)"
            ];
        }
        if ($ab === 'A' && $penerimaPlant) {
            $isMis = ($currentCmp !== $penerimaPlant);
            return [
                'plant'       => $penerimaPlant,
                'ab'          => $ab,
                'is_mismatch' => $isMis,
                'reason'      => "Alamat Penerima di bc_ceisa_entitas ($penerimaPlant)"
            ];
        }

        // 3. Fallback: Kode Plant pada Nomor AJU
        if ($ajuPlant) {
            $isMis = ($currentCmp !== $ajuPlant);
            return [
                'plant'       => $ajuPlant,
                'ab'          => $ab,
                'is_mismatch' => $isMis,
                'reason'      => "Pola Kode Plant pada Nomor AJU ($ajuPlant)"
            ];
        }

        // Default: Sesuai current
        return [
            'plant'       => $currentCmp,
            'ab'          => $ab,
            'is_mismatch' => false,
            'reason'      => 'Sesuai / Tidak ada pola khusus'
        ];
    }
}

if (!function_exists('getPlantMismatches')) {
    /**
     * Memindai seluruh dokumen di bc_ceisa_header untuk menemukan dokumen salah lokasi
     */
    function getPlantMismatches($koneksi, $filterCmp = null, $filterPeriode = null) {
        $where = ["h.nomor_aju != ''"];
        if (!empty($filterCmp)) {
            $where[] = "h.cmp_id = '" . $koneksi->real_escape_string($filterCmp) . "'";
        }
        if (!empty($filterPeriode)) {
            $per = $koneksi->real_escape_string($filterPeriode);
            $where[] = "(h.tanggal_pernyataan LIKE '$per%' OR h.tanggal_daftar LIKE '$per%')";
        }

        $sql = "
            SELECT h.cmp_id, h.nomor_aju, h.kode_dokumen, h.nomor_daftar, h.tanggal_daftar, h.tanggal_pernyataan,
                   EXISTS(SELECT 1 FROM bc_ceisa_aju_posted p WHERE p.nomor_aju = h.nomor_aju) AS is_posted,
                   EXISTS(SELECT 1 FROM bc_1ab2 it WHERE it.nomor_aju = h.nomor_aju) AS in_it_inv
            FROM bc_ceisa_header h
            WHERE " . implode(' AND ', $where) . "
            ORDER BY h.tanggal_pernyataan DESC, h.nomor_aju DESC
        ";

        $res = $koneksi->query($sql);
        if (!$res) return [];

        $headers = [];
        $ajus = [];
        while ($h = $res->fetch_assoc()) {
            $headers[] = $h;
            if (!empty($h['nomor_aju'])) {
                $ajus[] = $h['nomor_aju'];
            }
        }

        // Batch fetch entitas untuk performa tinggi (menghindari query N+1)
        $entitasByAju = [];
        $uniqueAjus = array_values(array_unique($ajus));
        $ab2ByAju = getBc1ab2PlantsMap($koneksi, $uniqueAjus);
        if (!empty($uniqueAjus)) {
            $chunks = array_chunk($uniqueAjus, 400);
            foreach ($chunks as $chunk) {
                $escChunk = array_map(function($a) use ($koneksi) { return "'" . $koneksi->real_escape_string($a) . "'"; }, $chunk);
                $qEnt = $koneksi->query("SELECT nomor_aju, kode_entitas, nama_entitas, alamat_entitas, nomor_ijin_entitas 
                                          FROM bc_ceisa_entitas 
                                          WHERE nomor_aju IN (" . implode(',', $escChunk) . ")");
                if ($qEnt) {
                    while ($e = $qEnt->fetch_assoc()) {
                        $entitasByAju[$e['nomor_aju']][] = $e;
                    }
                }
            }
        }

        $mismatches = [];
        foreach ($headers as $h) {
            $ents = $entitasByAju[$h['nomor_aju']] ?? [];
            $ab2Plants = $ab2ByAju[$h['nomor_aju']] ?? [];
            $resolved = resolveDocumentPlant($h['nomor_aju'], $h['kode_dokumen'], $h['cmp_id'], $ents, $ab2Plants);
            if ($resolved['is_mismatch']) {
                $mismatches[] = [
                    'nomor_aju'          => $h['nomor_aju'],
                    'kode_dokumen'       => $h['kode_dokumen'],
                    'nomor_daftar'       => $h['nomor_daftar'] ?: '-',
                    'tanggal_daftar'     => $h['tanggal_daftar'] ? substr($h['tanggal_daftar'], 0, 10) : '-',
                    'tanggal_pernyataan' => $h['tanggal_pernyataan'] ? substr($h['tanggal_pernyataan'], 0, 10) : '-',
                    'current_cmp'        => $h['cmp_id'],
                    'target_cmp'         => $resolved['plant'],
                    'target_ab'          => $resolved['ab'],
                    'reason'             => $resolved['reason'],
                    'is_posted'          => (int)$h['is_posted'] > 0,
                    'in_it_inv'          => (int)$h['in_it_inv'] > 0
                ];
            }
        }
        return $mismatches;
    }
}

if (!function_exists('reassignDocumentPlant')) {
    /**
     * Memindahkan / merevisi cmp_id suatu dokumen pabean ke plant yang benar
     * Aman terhadap duplikat PK: jika target_cmp sudah memiliki baris pada tabel tersebut,
     * baris wrong/old cmp dihapus (dedup); jika belum, cmp_id diperbarui ke new_cmp_id.
     */
    function reassignDocumentPlant($koneksi, $nomor_aju, $new_cmp_id, $old_cmp_id = '', $syncBc1ab2 = true) {
        $cleanAju = trim((string)$nomor_aju);
        $newCmp   = strtoupper(trim((string)$new_cmp_id));
        $oldCmpIn = strtoupper(trim((string)$old_cmp_id));
        $validPlants = ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'];

        if (!in_array($newCmp, $validPlants)) {
            return ['status' => false, 'message' => "Plant target '$newCmp' tidak valid. Pilihan: " . implode(', ', $validPlants)];
        }

        $escAju = $koneksi->real_escape_string($cleanAju);
        $escNew = $koneksi->real_escape_string($newCmp);

        // Cari cmp_id lama yang berbeda dari target
        $oldCmp = $oldCmpIn;
        if ($oldCmp === '' || $oldCmp === $newCmp) {
            $qOld = $koneksi->query("SELECT cmp_id, kode_dokumen FROM bc_ceisa_header WHERE nomor_aju = '$escAju' AND cmp_id != '$escNew' LIMIT 1");
            $oldRow = $qOld ? $qOld->fetch_assoc() : null;
            $oldCmp = $oldRow['cmp_id'] ?? '';
        }

        $stagingTables = [
            'bc_ceisa_header', 'bc_ceisa_barang', 'bc_ceisa_barangtarif', 'bc_ceisa_barangdokumen',
            'bc_ceisa_barangentitas', 'bc_ceisa_barangspekkhusus', 'bc_ceisa_barangvd', 'bc_ceisa_barangbom',
            'bc_ceisa_bahanbaku', 'bc_ceisa_bahanbakudokumen', 'bc_ceisa_bahanbakutarif', 'bc_ceisa_dokumen',
            'bc_ceisa_entitas', 'bc_ceisa_kemasan', 'bc_ceisa_pengangkut', 'bc_ceisa_kontainer',
            'bc_ceisa_bankdevisa', 'bc_ceisa_pungutan', 'bc_ceisa_jaminan', 'bc_ceisa_komponenbiaya',
            'bc_ceisa_kesiapanbarang', 'bc_ceisa_aju_posted', 'bc_ceisa_versi',
            'bc_ceisa_respons', 'bc_ceisa_respon_logs', 'bc_ceisa_status', 'bc_ceisa_data', 'bc_ceisa_sppb'
        ];

        $updatedTables = [];
        $srcCond = ($oldCmpIn !== '' && $oldCmpIn !== $newCmp)
            ? "cmp_id = '" . $koneksi->real_escape_string($oldCmpIn) . "'"
            : "cmp_id != '$escNew'";

        foreach ($stagingTables as $tb) {
            $chkCol = @$koneksi->query("SHOW COLUMNS FROM `$tb` LIKE 'cmp_id'");
            if ($chkCol && $chkCol->num_rows > 0) {
                $ajuCol = 'nomor_aju';
                if ($tb === 'bc_ceisa_data' || $tb === 'bc_ceisa_sppb') $ajuCol = 'nomorAju';
                elseif ($tb === 'bc_ceisa_barangbom') $ajuCol = 'aju';

                $chkAju = @$koneksi->query("SHOW COLUMNS FROM `$tb` LIKE '$ajuCol'");
                if ($chkAju && $chkAju->num_rows > 0) {
                    $chkTgt = @$koneksi->query("SELECT 1 FROM `$tb` WHERE `$ajuCol` = '$escAju' AND cmp_id = '$escNew' LIMIT 1");
                    $targetHasRows = ($chkTgt && $chkTgt->num_rows > 0);

                    if ($targetHasRows) {
                        @$koneksi->query("DELETE FROM `$tb` WHERE `$ajuCol` = '$escAju' AND ($srcCond)");
                        if ($koneksi->affected_rows > 0) {
                            $updatedTables[$tb . '_dedup'] = $koneksi->affected_rows;
                        }
                    } else {
                        @$koneksi->query("UPDATE IGNORE `$tb` SET cmp_id = '$escNew' WHERE `$ajuCol` = '$escAju' AND ($srcCond)");
                        $updCnt = max(0, $koneksi->affected_rows);
                        // Bersihkan sisa baris yang bertabrakan jika ada
                        @$koneksi->query("DELETE FROM `$tb` WHERE `$ajuCol` = '$escAju' AND ($srcCond)");
                        $delCnt = max(0, $koneksi->affected_rows);
                        if ($updCnt + $delCnt > 0) {
                            $updatedTables[$tb] = $updCnt + $delCnt;
                        }
                    }
                }
            }
        }

        if (!$syncBc1ab2) {
            return [
                'status'         => true,
                'nomor_aju'      => $cleanAju,
                'old_cmp'        => $oldCmp,
                'new_cmp'        => $newCmp,
                'updated_tables' => $updatedTables,
                'message'        => "Dokumen $cleanAju berhasil disinkronkan ke plant $newCmp."
            ];
        }

        // Perbarui bc_1ab2 di MySQL 8 (framasbc) hanya jika masih berbeda
        $qIt8 = $koneksi->query("SELECT COUNT(1) FROM bc_1ab2 WHERE nomor_aju = '$escAju' AND cmp_id != '$escNew'");
        $inIt8 = ($qIt8 && ($r = $qIt8->fetch_row()) && (int)$r[0] > 0);
        if ($inIt8) {
            @$koneksi->query("UPDATE IGNORE bc_1ab2 SET cmp_id = '$escNew' WHERE nomor_aju = '$escAju' AND cmp_id != '$escNew'");
            $updatedTables['bc_1ab2_mysql8'] = $koneksi->affected_rows;
        }

        // Sinkronisasi perpindahan di MySQL 5 plant databases
        $plantDbMap = [
            'FRM-1' => 'tpbdb',
            'FRM-2' => 'tpbdelta',
            'FRM-3' => 'tpbfrm3',
            'PDPLB' => 'tpbplb'
        ];
        $oldDb = $plantDbMap[$oldCmp] ?? null;
        $newDb = $plantDbMap[$newCmp] ?? null;

        if ($oldDb && $newDb && $oldDb !== $newDb) {
            $cOld = @mysqli_connect('127.0.0.1', 'beacukai', 'beacukai', $oldDb, 3306);
            $cNew = @mysqli_connect('127.0.0.1', 'beacukai', 'beacukai', $newDb, 3306);

            if ($cOld && $cNew) {
                // Ambil baris bc_1ab2 dari database lama
                $qOldRows = mysqli_query($cOld, "SELECT * FROM bc_1ab2 WHERE nomor_aju = '$escAju'");
                if ($qOldRows && mysqli_num_rows($qOldRows) > 0) {
                    $cols = [];
                    $valsList = [];
                    while ($row = mysqli_fetch_assoc($qOldRows)) {
                        unset($row['cmp_id']); // MySQL 5 tidak memiliki cmp_id
                        if (empty($cols)) $cols = array_keys($row);
                        $escapedVals = array_map(function($v) use ($cNew) {
                            if (is_null($v)) return "NULL";
                            return "'" . mysqli_real_escape_string($cNew, (string)$v) . "'";
                        }, array_values($row));
                        $valsList[] = "(" . implode(',', $escapedVals) . ")";
                    }
                    if (!empty($valsList)) {
                        $colsStr = implode(',', $cols);
                        $insertSql = "INSERT IGNORE INTO bc_1ab2 ($colsStr) VALUES " . implode(',', $valsList);
                        mysqli_query($cNew, $insertSql);
                        // Hapus dari database lama
                        mysqli_query($cOld, "DELETE FROM bc_1ab2 WHERE nomor_aju = '$escAju'");
                        $updatedTables["mysql5_transfer_{$oldDb}_to_{$newDb}"] = count($valsList);
                    }
                }
                mysqli_close($cOld);
                mysqli_close($cNew);
            }
        }

        return [
            'status'         => true,
            'nomor_aju'      => $cleanAju,
            'old_cmp'        => $oldCmp,
            'new_cmp'        => $newCmp,
            'updated_tables' => $updatedTables,
            'message'        => "Dokumen $cleanAju berhasil direvisi dari $oldCmp ke $newCmp."
        ];
    }
}
