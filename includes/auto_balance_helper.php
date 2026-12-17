<?php
/**
 * Chronological Auto-Balance Engine (Anti-Minus & Stock Opname Reconciliation)
 *
 * Aturan Mutlak:
 *  - bc_1ab2 TIDAK PERNAH diubah (read-only).
 *  - Penyeimbangan stok per tanggal dilakukan via bc_issue_hdr & bc_issue_dtl
 *    (no_bukti diawali 'AUTO-BAL-' agar 100% idempoten dan terlacak).
 *  - Tabel beginning balance (bc_so0) dipastikan >= 0 dari tahun awal hingga tahun berjalan
 *    dan konsisten terhadap saldo akhir tahun sebelumnya.
 *  - Pada setiap tanggal Stok Opname (bc_so.tgl_so), saldo sistem direkonsiliasi
 *    agar sama persis dengan bc_so.aktual.
 */

function runChronologicalAutoBalance($koneksi, $plants = ['FRM-1', 'FRM-2', 'FRM-3', 'PDPLB'], $dryRun = false, $actor = 'AUTO-BAL') {
    $curMaxYear = max((int)date('Y'), 2026);
    $report = [];

    if (!$dryRun) {
        // Pastikan presisi bc_issue_dtl.qty 4 desimal agar selaras dengan bc_1ab2 & bc_so0 (DECIMAL 18,4)
        $colQty = $koneksi->query("SHOW COLUMNS FROM bc_issue_dtl LIKE 'qty'");
        if ($colQty && ($cq = $colQty->fetch_assoc())) {
            if (stripos($cq['Type'], ',2)') !== false) {
                $koneksi->query("ALTER TABLE bc_issue_dtl MODIFY COLUMN qty DECIMAL(18,4) NULL");
            }
        }
        $colQtr = $koneksi->query("SHOW COLUMNS FROM bc_issue_dtl LIKE 'qty_trace'");
        if ($colQtr && ($ct = $colQtr->fetch_assoc())) {
            if (stripos($ct['Type'], ',2)') !== false) {
                $koneksi->query("ALTER TABLE bc_issue_dtl MODIFY COLUMN qty_trace DECIMAL(18,4) NULL");
            }
        }
    }

    foreach ($plants as $cmp) {
        $escCmp = $koneksi->real_escape_string($cmp);

        // 1. Master barang per plant
        $matInfo  = [];
        $dispKode = [];
        $qMat = $koneksi->query("SELECT KODE_BARANG, URAIAN, KODE_SATUAN, KLAS FROM bc_material WHERE cmp_id = '$escCmp'");
        if ($qMat) {
            while ($rm = $qMat->fetch_assoc()) {
                $rawK = trim((string)$rm['KODE_BARANG'], ' ');
                $k    = strtoupper($rawK);
                if ($k === '') continue;
                $dispKode[$k] = $rawK;
                $rawSat = trim((string)($rm['KODE_SATUAN'] ?? ''));
                $matInfo[$k]  = [
                    'uraian'  => $rm['URAIAN'] ?: $rawK,
                    'sat'     => $rawSat !== '' ? $rawSat : 'PCE',
                    'sat_raw' => strtoupper($rawSat),
                    'klas'    => trim($rm['KLAS'] ?: 'Raw Materials'),
                ];
            }
        }

        // 2. Align sat di bc_issue_dtl non-AUTO-BAL ke bc_material.KODE_SATUAN (tanpa ubah bc_1ab2)
        $alignedDtlSat = 0;
        if (!$dryRun) {
            $koneksi->query("
                UPDATE bc_issue_dtl d
                JOIN bc_issue_hdr h ON h.id = d.id_hdr AND (h.cmp_id = d.cmp_id OR d.cmp_id = '')
                JOIN bc_material m ON m.cmp_id = h.cmp_id AND m.KODE_BARANG = d.kode_barang
                SET d.sat = m.KODE_SATUAN
                WHERE h.cmp_id = '$escCmp'
                  AND (h.no_bukti NOT LIKE 'AUTO-BAL-%' OR h.no_bukti LIKE 'AUTO-BAL-SM-%')
                  AND m.KODE_SATUAN IS NOT NULL AND TRIM(m.KODE_SATUAN) != ''
                  AND (d.sat IS NULL OR d.sat != m.KODE_SATUAN)
            ");
            $alignedDtlSat = max(0, (int)$koneksi->affected_rows);
        }

        // 3. Cari tahun mulai paling awal
        $minYr1 = (int)($koneksi->query("SELECT COALESCE(MIN(YEAR(TGL_PROSES)), $curMaxYear) FROM bc_1ab2 WHERE cmp_id='$escCmp' AND TGL_PROSES IS NOT NULL AND YEAR(TGL_PROSES) >= 2017")->fetch_row()[0]);
        $minYr2 = (int)($koneksi->query("SELECT COALESCE(MIN(CAST(tahun AS UNSIGNED)), $curMaxYear) FROM bc_so0 WHERE cmp_id='$escCmp' AND tahun >= '2017'")->fetch_row()[0]);
        $startYr = min($minYr1, $minYr2);

        // 4. Ambil bc_so0 existing per [tahun][UPPER(TRIM(kode_barang))]
        //    Selaraskan dengan join 1D it_inventory.php: abaikan baris beda satuan jika master punya KODE_SATUAN
        $so0Val   = [];
        $so0Unit  = [];
        $so0SetBy = [];
        $q0 = $koneksi->query("SELECT tahun, kode_barang, unit, stok_awal, set_by FROM bc_so0 WHERE cmp_id='$escCmp'");
        if ($q0) {
            while ($r = $q0->fetch_assoc()) {
                $y    = (int)$r['tahun'];
                $rawK = trim((string)$r['kode_barang'], ' ');
                $k    = strtoupper($rawK);
                if ($k === '') continue;
                $u         = strtoupper(trim((string)($r['unit'] ?? '')));
                $masterSat = isset($matInfo[$k]) ? $matInfo[$k]['sat_raw'] : '';
                if ($masterSat !== '' && $u !== $masterSat) {
                    continue;
                }
                if (!isset($dispKode[$k])) $dispKode[$k] = $rawK;
                $so0Val[$y][$k]   = ($so0Val[$y][$k] ?? 0.0) + (float)$r['stok_awal'];
                $so0Unit[$y][$k]  = trim($r['unit'] ?? '');
                $so0SetBy[$y][$k] = trim($r['set_by'] ?? '');
            }
        }

        // 5. Ambil mutasi bc_1ab2 harian (READ-ONLY) - match UNIT dengan KODE_SATUAN master (identik dengan 1D)
        $events   = [];
        $unitHint = [];
        $allKodes = [];

        $q1 = $koneksi->query("
            SELECT KODE_BARANG, DATE_FORMAT(TGL_PROSES, '%Y-%m-%d') dt, AB, UPPER(TRIM(COALESCE(UNIT, ''))) u, SUM(QTY_AKTUAL) q
            FROM bc_1ab2
            WHERE cmp_id = '$escCmp' AND TGL_PROSES IS NOT NULL AND YEAR(TGL_PROSES) BETWEEN 2017 AND $curMaxYear
            GROUP BY UPPER(TRIM(KODE_BARANG)), dt, AB, UPPER(TRIM(COALESCE(UNIT, '')))
        ");
        if ($q1) {
            while ($r = $q1->fetch_assoc()) {
                $dt   = $r['dt'];
                $yr   = (int)substr($dt, 0, 4);
                $rawK = trim((string)$r['KODE_BARANG'], ' ');
                $k    = strtoupper($rawK);
                if ($k === '') continue;
                $u         = strtoupper(trim((string)($r['u'] ?? '')));
                $masterSat = isset($matInfo[$k]) ? $matInfo[$k]['sat_raw'] : '';
                if ($masterSat !== '' && $u !== $masterSat) {
                    continue;
                }
                if (!isset($dispKode[$k])) $dispKode[$k] = $rawK;
                $allKodes[$k] = true;
                if ($u !== '' && !isset($unitHint[$k])) $unitHint[$k] = $u;
                if (!isset($events[$yr][$k][$dt])) $events[$yr][$k][$dt] = ['in' => 0.0, 'out' => 0.0];
                if ($r['AB'] === 'A') $events[$yr][$k][$dt]['in']  += (float)$r['q'];
                else                  $events[$yr][$k][$dt]['out'] += (float)$r['q'];
            }
        }

        // 6. Ambil bc_issue_hdr + bc_issue_dtl yang bukan AUTO-BAL-%
        $q2 = $koneksi->query("
            SELECT d.kode_barang, h.tgl dt, h.AB, MAX(d.sat) u, SUM(d.qty) q
            FROM bc_issue_hdr h
            JOIN bc_issue_dtl d ON h.id = d.id_hdr AND (h.cmp_id = d.cmp_id OR d.cmp_id = '')
            WHERE h.cmp_id = '$escCmp'
              AND (h.iscancel IS NULL OR h.iscancel != 'Y')
              AND h.tgl BETWEEN '2017-01-01' AND '$curMaxYear-12-31'
              AND (h.no_bukti NOT LIKE 'AUTO-BAL-%' OR h.no_bukti LIKE 'AUTO-BAL-SM-%')
            GROUP BY UPPER(TRIM(d.kode_barang)), dt, h.AB
        ");
        if ($q2) {
            while ($r = $q2->fetch_assoc()) {
                $dt   = $r['dt'];
                $yr   = (int)substr($dt, 0, 4);
                $rawK = trim((string)$r['kode_barang'], ' ');
                $k    = strtoupper($rawK);
                if ($k === '') continue;
                if (!isset($dispKode[$k])) $dispKode[$k] = $rawK;
                $allKodes[$k] = true;
                if (!empty($r['u']) && !isset($unitHint[$k])) $unitHint[$k] = trim($r['u']);
                if (!isset($events[$yr][$k][$dt])) $events[$yr][$k][$dt] = ['in' => 0.0, 'out' => 0.0];
                if ($r['AB'] === 'A') $events[$yr][$k][$dt]['in']  += (float)$r['q'];
                else                  $events[$yr][$k][$dt]['out'] += (float)$r['q'];
            }
        }

        // 7. Ambil data Stock Opname (bc_so)
        $soMap = [];
        $q3 = $koneksi->query("SELECT tgl_so, kode_barang, MAX(unit) u, MAX(aktual) akt FROM bc_so WHERE cmp_id='$escCmp' GROUP BY tgl_so, UPPER(TRIM(kode_barang))");
        if ($q3) {
            while ($r = $q3->fetch_assoc()) {
                $dt   = $r['tgl_so'];
                $yr   = (int)substr($dt, 0, 4);
                $rawK = trim((string)$r['kode_barang'], ' ');
                $k    = strtoupper($rawK);
                if ($k === '') continue;
                if (!isset($dispKode[$k])) $dispKode[$k] = $rawK;
                $allKodes[$k] = true;
                if (!empty($r['u']) && !isset($unitHint[$k])) $unitHint[$k] = trim($r['u']);
                $soMap[$yr][$k][$dt] = max(0.0, (float)$r['akt']);
            }
        }

        foreach ($so0Val as $y => $arr) {
            foreach ($arr as $k => $v) $allKodes[$k] = true;
        }
        foreach ($matInfo as $k => $_) {
            $allKodes[$k] = true;
        }

        // 8. Simulasi kronologis tahun demi tahun, tanggal demi tanggal
        $issueBuckets = []; // [tgl][AB][klas] => [ ['kode'=>..., 'nama'=>..., 'qty'=>..., 'sat'=>..., 'note'=>...], ... ]
        $so0Upserts   = []; // [ ['tahun'=>..., 'kode'=>..., 'unit'=>..., 'stok_awal'=>..., 'set_by'=>...], ... ]

        $statBalInCnt = 0; $statBalInQty = 0.0;
        $statSoInCnt  = 0; $statSoInQty  = 0.0;
        $statSoOutCnt = 0; $statSoOutQty = 0.0;
        $statSo0Neg   = 0; $statSo0Fixed = 0;

        $prevEnd  = [];
        $hadPrior = [];

        for ($yr = $startYr; $yr <= $curMaxYear; $yr++) {
            foreach ($allKodes as $k => $_) {
                $outKode   = $dispKode[$k] ?? $k;
                $origVal   = $so0Val[$yr][$k]   ?? null;
                $origSetBy = $so0SetBy[$yr][$k] ?? '';
                $origU     = $so0Unit[$yr][$k]  ?? '';
                if ($origVal !== null && $origVal < -0.00005) $statSo0Neg++;

                $meta = $matInfo[$k] ?? [
                    'uraian' => $outKode,
                    'sat'    => $unitHint[$k] ?? ($origU ?: 'PCE'),
                    'klas'   => 'Raw Materials',
                ];
                $targetUnit = substr($meta['sat'] ?: 'PCE', 0, 5);
                $targetKlas = substr($meta['klas'] ?: 'Raw Materials', 0, 30);

                // Aset Mesin (KLAS = 'Machine') dikecualikan dari Auto-Balance (tidak boleh ada dummy bc_issue_dtl)
                if (strcasecmp(trim($targetKlas), 'Machine') === 0) {
                    continue;
                }

                // Tentukan saldo awal (beginning) tahun $yr >= 0
                if ($origSetBy === 'IMPORT_MTC_XLSX' && $origVal !== null && $origVal >= 0) {
                    $open = round(((float)($prevEnd[$k] ?? 0.0)) + (float)$origVal, 4);
                } elseif ($yr === $startYr) {
                    $open = max(0.0, round((float)($origVal ?? 0.0), 4));
                } elseif (empty($hadPrior[$k]) && $origVal !== null && $origVal > 0) {
                    // Pertahankan saldo awal manual tahun tsb jika tahun sebelumnya benar-benar 0 aktivitas
                    $open = round((float)$origVal, 4);
                } else {
                    $open = max(0.0, round((float)($prevEnd[$k] ?? 0.0), 4));
                }

                // Cek apakah perlu simpan / perbaiki ke bc_so0
                $needSaveSo0 = false;
                if ($origVal === null && $open > 0.00005) {
                    $needSaveSo0 = true;
                } elseif ($origVal !== null) {
                    if (abs($open - (float)$origVal) > 0.00005 || $origVal < -0.00005 || ($origU !== $targetUnit && $targetUnit !== '')) {
                        $needSaveSo0 = true;
                    }
                }
                if ($needSaveSo0) {
                    $statSo0Fixed++;
                    $so0Upserts[] = [
                        'tahun'     => (string)$yr,
                        'kode'      => $outKode,
                        'unit'      => $targetUnit,
                        'stok_awal' => $open,
                        'set_by'    => ($origSetBy === 'IMPORT_MTC_XLSX' && $origVal >= 0 && $open == $origVal) ? 'IMPORT_MTC_XLSX' : substr($actor, 0, 30),
                    ];
                }

                // Kumpulkan seluruh tanggal kejadian di tahun $yr
                $dates = array_unique(array_merge(
                    array_keys($events[$yr][$k] ?? []),
                    array_keys($soMap[$yr][$k] ?? [])
                ));
                sort($dates);

                if ($open > 0 || !empty($dates)) {
                    $hadPrior[$k] = true;
                }

                $bal = $open;
                foreach ($dates as $dt) {
                    $inQ  = $events[$yr][$k][$dt]['in']  ?? 0.0;
                    $outQ = $events[$yr][$k][$dt]['out'] ?? 0.0;
                    $bal  = round($bal + $inQ - $outQ, 4);

                    // Cegah minus pada tanggal $dt
                    if ($bal < -0.00005) {
                        $need = round(-$bal, 4);
                        $statBalInCnt++;
                        $statBalInQty += $need;
                        $issueBuckets[$dt]['A'][$targetKlas][] = [
                            'kode' => $outKode,
                            'nama' => substr($meta['uraian'], 0, 200),
                            'qty'  => $need,
                            'sat'  => $targetUnit,
                            'note' => substr("Auto Balance ($dt) def $bal -> 0", 0, 60),
                        ];
                        $bal = 0.0;
                    } elseif ($bal < 0) {
                        $bal = 0.0;
                    }

                    // Rekonsiliasi tepat ke bc_so.aktual pada tanggal SO
                    if (isset($soMap[$yr][$k][$dt])) {
                        $targetSo = $soMap[$yr][$k][$dt];
                        $diff = round($targetSo - $bal, 4);
                        if ($diff > 0.00005) {
                            $statSoInCnt++;
                            $statSoInQty += $diff;
                            $issueBuckets[$dt]['A'][$targetKlas][] = [
                                'kode' => $outKode,
                                'nama' => substr($meta['uraian'], 0, 200),
                                'qty'  => $diff,
                                'sat'  => $targetUnit,
                                'note' => substr("Auto Balance SO $dt ($bal -> $targetSo)", 0, 60),
                            ];
                            $bal = $targetSo;
                        } elseif ($diff < -0.00005) {
                            $outNeed = round(-$diff, 4);
                            $statSoOutCnt++;
                            $statSoOutQty += $outNeed;
                            $issueBuckets[$dt]['B'][$targetKlas][] = [
                                'kode' => $outKode,
                                'nama' => substr($meta['uraian'], 0, 200),
                                'qty'  => $outNeed,
                                'sat'  => $targetUnit,
                                'note' => substr("Auto Balance SO $dt ($bal -> $targetSo)", 0, 60),
                            ];
                            $bal = $targetSo;
                        }
                    }
                }
                $prevEnd[$k] = $bal;
            }
        }

        // 9. Tulis perubahan ke DB (bc_issue_hdr, bc_issue_dtl, bc_so0) jika bukan dryRun
        $hdrInserted = 0;
        $dtlInserted = 0;
        if (!$dryRun) {
            $koneksi->begin_transaction();
            try {
                // Hapus run AUTO-BAL-% sebelumnya saja (idempoten, tetap pertahankan AUTO-BAL-SM-% Sample Material)
                $koneksi->query("
                    DELETE d FROM bc_issue_dtl d
                    JOIN bc_issue_hdr h ON h.id = d.id_hdr AND (h.cmp_id = d.cmp_id OR d.cmp_id = '')
                    WHERE h.cmp_id = '$escCmp' AND h.no_bukti LIKE 'AUTO-BAL-%' AND h.no_bukti NOT LIKE 'AUTO-BAL-SM-%'
                ");
                $koneksi->query("DELETE FROM bc_issue_hdr WHERE cmp_id = '$escCmp' AND no_bukti LIKE 'AUTO-BAL-%' AND no_bukti NOT LIKE 'AUTO-BAL-SM-%'");

                // Upsert bc_so0
                if (!empty($so0Upserts)) {
                    $stmtSo0 = $koneksi->prepare("
                        INSERT INTO bc_so0 (cmp_id, tahun, kode_barang, unit, stok_awal, set_by)
                        VALUES (?, ?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE unit = VALUES(unit), stok_awal = VALUES(stok_awal), set_by = VALUES(set_by)
                    ");
                    foreach ($so0Upserts as $u) {
                        $stmtSo0->bind_param("ssssds", $cmp, $u['tahun'], $u['kode'], $u['unit'], $u['stok_awal'], $u['set_by']);
                        $stmtSo0->execute();
                    }
                    $stmtSo0->close();
                }

                // Insert bc_issue_hdr & batch bc_issue_dtl
                ksort($issueBuckets);
                $seqPerDay = 0;
                $stmtHdr = $koneksi->prepare("
                    INSERT INTO bc_issue_hdr (cmp_id, id, tgl, no_bukti, dept, AB, klas, pic, setby, iscancel, note)
                    VALUES (?, ?, ?, ?, 'AUTO-BAL', ?, ?, 'SYSTEM', ?, 'N', ?)
                ");
                $stmtDtl = $koneksi->prepare("
                    INSERT INTO bc_issue_dtl (cmp_id, id, id_hdr, kode_barang, nama_barang, qty, sat, note, setby, seq)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");

                foreach ($issueBuckets as $dt => $byAb) {
                    $ymd = str_replace('-', '', $dt);
                    foreach ($byAb as $ab => $byKlas) {
                        foreach ($byKlas as $klas => $lines) {
                            $seqPerDay++;
                            $hdrId   = 'ABAL-' . substr(md5("$cmp|$dt|$ab|$klas|$seqPerDay"), 0, 20);
                            $noBukti = "AUTO-BAL-$ymd-$ab-" . str_pad((string)$seqPerDay, 4, '0', STR_PAD_LEFT);
                            $hdrNote = "Auto Balance Anti-Minus & SO [$cmp] ($dt | $ab | $klas)";

                            $stmtHdr->bind_param("ssssssss", $cmp, $hdrId, $dt, $noBukti, $ab, $klas, $actor, $hdrNote);
                            $stmtHdr->execute();
                            $hdrInserted++;

                            $seqD = 0;
                            foreach ($lines as $ln) {
                                $seqD++;
                                $dtlId = 'ABD-' . substr(md5($hdrId . '|' . $ln['kode'] . '|' . $seqD), 0, 22);
                                $stmtDtl->bind_param(
                                    "sssssdsssi",
                                    $cmp, $dtlId, $hdrId, $ln['kode'], $ln['nama'], $ln['qty'], $ln['sat'], $ln['note'], $actor, $seqD
                                );
                                $stmtDtl->execute();
                                $dtlInserted++;
                            }
                        }
                    }
                }
                $stmtHdr->close();
                $stmtDtl->close();

                $koneksi->commit();
            } catch (\Throwable $e) {
                $koneksi->rollback();
                throw $e;
            }
        }

        $report[$cmp] = [
            'years'            => "$startYr..$curMaxYear",
            'total_items'      => count($allKodes),
            'aligned_dtl_sat'  => $alignedDtlSat,
            'so0_neg_found'    => $statSo0Neg,
            'so0_fixed'        => $statSo0Fixed,
            'bal_in_items'     => $statBalInCnt,
            'bal_in_qty'       => round($statBalInQty, 4),
            'so_in_items'      => $statSoInCnt,
            'so_in_qty'        => round($statSoInQty, 4),
            'so_out_items'     => $statSoOutCnt,
            'so_out_qty'       => round($statSoOutQty, 4),
            'hdr_inserted'     => $hdrInserted,
            'dtl_inserted'     => $dtlInserted,
        ];
    }

    return $report;
}
