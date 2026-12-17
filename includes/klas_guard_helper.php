<?php
/**
 * Shared Klasifikasi Guard & Deterministic Resolver for bc_1ab2 / bc_material.
 * Guarantees KLAS is never NULL, empty, '-', '-- SEMUA KLAS --', or legacy Indonesian aliases.
 */

if (!function_exists('getAllowedBcKlasMap')) {
    function getAllowedBcKlasMap(): array {
        return [
            'RAW MATERIALS'        => 'Raw Materials',
            'RAW MATERIAL'         => 'Raw Materials',
            'BAHAN BAKU'           => 'Raw Materials',
            'RM'                   => 'Raw Materials',
            'SAMPLE MATERIAL'      => 'Sample Material',
            'SAMPLE MATERIALS'     => 'Sample Material',
            'SUPPORTING MATERIAL'  => 'Supporting Material',
            'SUPPORTING MATERIALS' => 'Supporting Material',
            'BAHAN PENOLONG'       => 'Supporting Material',
            'SM'                   => 'Supporting Material',
            'FINISHED GOODS'       => 'Finished Goods',
            'FINISHED GOOD'        => 'Finished Goods',
            'BARANG JADI'          => 'Finished Goods',
            'FG'                   => 'Finished Goods',
            'SAMPLE FG'            => 'Sample FG',
            'PRODUCT SAMPLE'       => 'Sample FG',
            'CLAIM FG'             => 'Claim FG',
            'WORK IN PROGRESS'     => 'Work In Progress',
            'WIP'                  => 'Work In Progress',
            'MOLD'                 => 'Mold',
            'MOULD'                => 'Mold',
            'MOLD / CETAKAN'       => 'Mold',
            'MACHINE'              => 'Machine',
            'MESIN'                => 'Machine',
            'SPAREPART'            => 'Sparepart',
            'SPAREPARTS'           => 'Sparepart',
            'SPARE PART'           => 'Sparepart',
            'PART MACHINE'         => 'Sparepart',
            'ROBOT'                => 'Robot',
            'TOOLS'                => 'Tools',
            'TOOL'                 => 'Tools',
            'FACTORY EQUIPMENT'    => 'Factory Equipment',
            'WASTES'               => 'Wastes',
            'WASTE'                => 'Wastes',
            'SCRAP'                => 'Wastes',
            'UNCLASSIFIED'         => 'Unclassified',
            'OFFICE EQUIPMENTS'    => 'Office Equipments',
            'LAND'                 => 'Land',
            'BUILDINGS'            => 'Buildings',
            'VEHICLES'             => 'Vehicles',
        ];
    }
}

if (!function_exists('normalizeValidKlas')) {
    function normalizeValidKlas(?string $raw): string {
        $v = strtoupper(trim((string)$raw));
        if ($v === '' || $v === '-' || $v === '-- SEMUA KLAS --' || $v === 'NULL') {
            return '';
        }
        $map = getAllowedBcKlasMap();
        return $map[$v] ?? '';
    }
}

if (!function_exists('classifyKlasRule')) {
    function classifyKlasRule(
        string $kode,
        string $uraian = '',
        string $hs = '',
        string $unit = '',
        string $ab = '',
        string $bc = '',
        string $namaBs = ''
    ): array {
        $kUp = strtoupper(trim($kode));
        $uUp = strtoupper(trim($uraian));
        $hsClean = preg_replace('/[^0-9]/', '', $hs);
        $unitUp = strtoupper(trim($unit));
        $abUp = strtoupper(trim($ab));
        $bcUp = strtoupper(trim($bc));
        $bsUp = strtoupper(trim($namaBs));

        // 1. Wastes / Scrap
        if (preg_match('/^(SCRAP|BSR|RONGSOK|EXK|SCB|SC EX|SC)\b/', $kUp) || preg_match('/\b(SCRAP|WASTE|AFVAL|ABU CRUSERAN)\b/', $uUp)) {
            return ['klas' => 'Wastes', 'lokasi' => ''];
        }

        // 2. Mold vs FI85 Sparepart (Moldshop)
        if (preg_match('/^(PARTMOLD|BR26|T31[0-9]|FI85MOLD)/', $kUp)) {
            $lok = (strpos($kUp, 'FI85') !== false || strpos($kUp, 'PARTMOLD') !== false) ? 'Moldshop' : '';
            return ['klas' => 'Mold', 'lokasi' => $lok];
        }
        if (preg_match('/^(FI85MA|FI85MB|FI85INSE|FI85)/', $kUp)) {
            return ['klas' => 'Sparepart', 'lokasi' => 'Moldshop'];
        }
        if (preg_match('/\b(MOLD|MOULD|CETAKAN)\b/', $uUp) && !preg_match('/\b(INSERT|PIN|BOLT|SPRING|BEARING|SPARE|REPAIR)\b/', $uUp)) {
            return ['klas' => 'Mold', 'lokasi' => ''];
        }

        // 3. Automation & Maintenance Spareparts
        if (preg_match('/^FI96/', $kUp)) {
            return ['klas' => 'Sparepart', 'lokasi' => 'Automation'];
        }
        if (preg_match('/^FI86/', $kUp)) {
            return ['klas' => 'Sparepart', 'lokasi' => 'Maintenance'];
        }

        // 4. Factory Equipment vs Tools (FI94*)
        if (preg_match('/\b(HAND PALLET|PALLET TRUCK|CHILLER|COMPRESSOR|CRANE|HOIST|BLOWER|TANK)\b/', $uUp) || strpos($kUp, 'FI94HAND') === 0) {
            return ['klas' => 'Factory Equipment', 'lokasi' => 'Maintenance'];
        }
        if (preg_match('/^FI94/', $kUp)) {
            return ['klas' => 'Tools', 'lokasi' => 'Dev'];
        }

        // 5. Sample Material / Sample FG
        if (preg_match('/^(ELASTOLLAN|CX14|SAMPLE|SMPL)/', $kUp) || preg_match('/\b(SAMPLE|CONTOH)\b/', $uUp)) {
            if ($abUp === 'B' && (in_array($unitUp, ['PR', 'NPR'], true) || strpos($hsClean, '6406') === 0)) {
                return ['klas' => 'Sample FG', 'lokasi' => ''];
            }
            return ['klas' => 'Sample Material', 'lokasi' => ''];
        }

        // 6. Claim FG (BC 27 IN non-Framas outsole/component claims)
        if ($bcUp === '27' && $abUp === 'A' && $bsUp !== '' && strpos($bsUp, 'FRAMAS') === false) {
            if (preg_match('/^(RON|D-RON|D-NOS|LHC)/', $kUp) || in_array($unitUp, ['PR', 'NPR'], true) || strpos($hsClean, '6406') === 0) {
                return ['klas' => 'Claim FG', 'lokasi' => ''];
            }
        }
        if (preg_match('/^(RON|D-RON|D-NOS|LHC)[0-9]/', $kUp)) {
            return ['klas' => 'Claim FG', 'lokasi' => ''];
        }

        // 7. Finished Goods
        if (preg_match('/^(30|31)[0-9]{6,}/', $kUp) || ($abUp === 'B' && (in_array($unitUp, ['PR', 'NPR'], true) || strpos($hsClean, '6406') === 0))) {
            return ['klas' => 'Finished Goods', 'lokasi' => ''];
        }

        // 8. Raw Materials
        if (preg_match('/^(RMB|RCP|RMT|RMD)/', $kUp) || strpos($hsClean, '320') === 0 || strpos($hsClean, '390') === 0) {
            return ['klas' => 'Raw Materials', 'lokasi' => ''];
        }
        if ($abUp === 'A' && in_array($unitUp, ['KGM', 'LTR', 'DMT'], true)) {
            return ['klas' => 'Raw Materials', 'lokasi' => ''];
        }

        // 9. Supporting Material
        if ($abUp === 'A' && preg_match('/\b(CARTON|BOX|TAPE|LABEL|POLYBAG|GLUE|ADHESIVE|SOLVENT|PACKING)\b/', $uUp)) {
            return ['klas' => 'Supporting Material', 'lokasi' => ''];
        }

        // 10. Guaranteed fallback (never empty / never '-')
        return ['klas' => 'Unclassified', 'lokasi' => ''];
    }
}

if (!function_exists('resolveSafeKlasFor1ab2')) {
    function resolveSafeKlasFor1ab2(
        mysqli $koneksi,
        string $kode,
        string $cmpId = '',
        string $uraian = '',
        string $hs = '',
        string $unit = '',
        string $ab = '',
        string $bc = '',
        string $namaBs = '',
        string $candidateKlas = ''
    ): string {
        $norm = normalizeValidKlas($candidateKlas);
        if ($norm !== '') {
            return $norm;
        }

        $escK = $koneksi->real_escape_string(trim($kode));
        $escC = $koneksi->real_escape_string(trim($cmpId));
        if ($escK !== '') {
            $sqlM = "SELECT KLAS FROM bc_material WHERE KODE_BARANG = '$escK' AND (cmp_id = '$escC' OR cmp_id = '' OR cmp_id IS NULL) AND KLAS IS NOT NULL AND TRIM(KLAS) NOT IN ('', '-', '-- SEMUA KLAS --') ORDER BY (cmp_id = '$escC') DESC, (cmp_id != '') DESC LIMIT 1";
            $resM = @$koneksi->query($sqlM);
            if ($resM && ($rowM = $resM->fetch_assoc())) {
                $mNorm = normalizeValidKlas($rowM['KLAS']);
                if ($mNorm !== '') {
                    return $mNorm;
                }
            }
        }

        $rule = classifyKlasRule($kode, $uraian, $hs, $unit, $ab, $bc, $namaBs);
        return $rule['klas'] ?: 'Unclassified';
    }
}
