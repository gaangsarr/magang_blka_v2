<?php
declare(strict_types=1);

namespace App;

use PDO;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Layanan template Excel, parsing preview, pencocokan entitas, dan commit import kuota BLKA.
 */
class KuotaExcelHelper
{
    public const VALID_TIPES = [
        'holding',
        'subholding',
        'anak_perusahaan',
        'unit_induk',
        'unit_pelaksana',
        'unit_layanan',
    ];

    public const PARENT_RULES = [
        'holding'         => [],
        'subholding'      => ['holding'],
        'anak_perusahaan' => ['holding', 'subholding'],
        'unit_induk'      => ['holding', 'subholding', 'anak_perusahaan'],
        'unit_pelaksana'  => ['unit_induk'],
        'unit_layanan'    => ['unit_pelaksana'],
    ];

    /**
     * Singkatan prodi ITPLN yang tidak ambigu (kode 2 digit -> alias).
     * Singkatan ambigu seperti TI (31/42), TM (12/72), TL (23/71) sengaja dipisah dengan jenjang/kode.
     */
    private const PRODI_ALIASES = [
        '11' => ['te', 's1te', 'elektro'],
        '12' => ['s1tm', 'mesin s1'],
        '14' => ['ttl', 'tenaga listrik'],
        '15' => ['tse', 'sistem energi'],
        '21' => ['ts', 'sipil'],
        '22' => ['tg', 'geografi'],
        '23' => ['s1tl', 'lingkungan'],
        '31' => ['if', 's1if', 'informatika', 's1ti'],
        '32' => ['si', 's1si'],
        '33' => ['ds', 's1ds'],
        '41' => ['be', 's1be'],
        '42' => ['industri', 'tind'],
        '71' => ['d3tl', 'd3 listrik'],
        '72' => ['d3tm', 'd3 mesin'],
    ];

    private const AMBIGUOUS_PRODI_SHORTCUTS = [
        'ti' => 'Teknik Informatika (31) atau Teknik Industri (42)',
        'tm' => 'S1 Teknik Mesin (12) atau D3 Teknik Mesin (72)',
        'tl' => 'S1 Teknik Lingkungan (23) atau D3 Teknologi Listrik (71)',
    ];

    public static function normalizeText(string $value): string
    {
        $clean = strtolower(trim($value));
        $clean = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $clean) ?? $clean;
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;
        return trim($clean);
    }

    public static function stripPlnPrefix(string $normalized): string
    {
        $stripped = preg_replace('/^(?:pt\s+)?pln\s+(?:persero\s+)?/u', '', $normalized) ?? $normalized;
        return trim($stripped);
    }

    /**
     * Generate workbook template Excel 2 sheet:
     * - Sheet 1 (Kuota Magang): seluruh entitas aktif terdata + kolom kuota/prodi/peminatan kosong
     * - Sheet 2 (Referensi Prodi & Peminatan): daftar resmi prodi, peminatan, dan contoh pengisian
     */
    public static function generateTemplateSpreadsheet(PDO $pdo): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('INTERN ITPLN - BLKA')
            ->setTitle('Template Import Kuota Magang PLN');

        // ── Sheet 1: Kuota Magang ────────────────────────────────────────────
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('Kuota Magang');

        $sheet1->mergeCells('A1:E1');
        $sheet1->setCellValue(
            'A1',
            'PETUNJUK: Isi kolom Jumlah Kuota untuk unit yang membuka magang (baris kosong dilewati otomatis). '
            . 'Kolom Induk / Parent membedakan ULP bernama sama lintas wilayah (opsional untuk entitas baru). '
            . 'Jika Prodi/Peminatan dikosongkan, sistem membuka unit untuk semua Prodi & Peminatan aktif. '
            . 'Tambahkan perusahaan/unit baru langsung di baris paling bawah.'
        );
        $sheet1->getStyle('A1')->applyFromArray([
            'font' => ['size' => 9, 'italic' => true, 'color' => ['rgb' => '334155']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
            'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet1->getRowDimension(1)->setRowHeight(36);

        $headers = ['Nama Perusahaan', 'Induk / Parent', 'Jumlah Kuota', 'Prodi', 'Peminatan'];
        foreach ($headers as $idx => $label) {
            $col = chr(65 + $idx);
            $sheet1->setCellValue($col . '2', $label);
        }

        $sheet1->getStyle('A2:E2')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0B192C']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'horizontal' => Alignment::HORIZONTAL_LEFT],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']]],
        ]);
        $sheet1->getStyle('C2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet1->getRowDimension(2)->setRowHeight(24);
        $sheet1->freezePane('A3');

        $entities = $pdo->query("
            SELECT ep.nama, COALESCE(parent.nama, '-') AS nama_parent
            FROM entitas_perusahaan ep
            LEFT JOIN entitas_perusahaan parent ON ep.parent_id = parent.id
            WHERE ep.aktif = 1
              AND UPPER(ep.nama) NOT LIKE '%DUMMY%'
              AND (parent.id IS NULL OR UPPER(parent.nama) NOT LIKE '%DUMMY%')
            ORDER BY FIELD(ep.tipe, 'holding', 'subholding', 'anak_perusahaan', 'unit_induk', 'unit_pelaksana', 'unit_layanan'),
                     parent.nama ASC, ep.nama ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $rowNum = 3;
        foreach ($entities as $ent) {
            $sheet1->setCellValueExplicit("A{$rowNum}", (string)$ent['nama'], DataType::TYPE_STRING);
            $sheet1->setCellValueExplicit("B{$rowNum}", (string)$ent['nama_parent'], DataType::TYPE_STRING);
            $rowNum++;
        }

        $lastRow = max(3, $rowNum - 1);
        $sheet1->getStyle("A3:E{$lastRow}")->applyFromArray([
            'font' => ['size' => 10, 'color' => ['rgb' => '0F172A']],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']]],
        ]);
        $sheet1->getStyle("B3:B{$lastRow}")->getFont()->getColor()->setRGB('475569');
        $sheet1->getStyle("C3:C{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet1->getColumnDimension('A')->setWidth(46);
        $sheet1->getColumnDimension('B')->setWidth(36);
        $sheet1->getColumnDimension('C')->setWidth(15);
        $sheet1->getColumnDimension('D')->setWidth(40);
        $sheet1->getColumnDimension('E')->setWidth(36);

        // ── Sheet 2: Referensi Prodi & Peminatan ─────────────────────────────
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Referensi Prodi & Peminatan');

        $sheet2->setCellValue('A1', 'CARA PENGISIAN KOLOM PRODI & PEMINATAN');
        $sheet2->getStyle('A1:D1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '005082']],
        ]);
        $sheet2->mergeCells('A1:D1');

        $examples = [
            ['Mode', 'Contoh Isi Kolom Prodi', 'Contoh Isi Kolom Peminatan', 'Keterangan'],
            ['Semua Prodi (Default)', '(kosongkan)', '(kosongkan)', 'Otomatis membuka untuk semua Prodi & Peminatan aktif'],
            ['Keseluruhan (Pool)', 'Teknik Informatika, Sistem Informasi', 'Teknologi Informasi & Sistem', 'Prodi terpilih bersaing dalam 1 total kuota'],
            ['Keseluruhan (Kode)', '31, 32, 11', '(kosongkan)', 'Peminatan otomatis diisi sesuai prodi terpilih'],
            ['Breakdown per Prodi', 'Teknik Informatika: 3, Sistem Informasi: 2', '(kosongkan)', 'Total angka prodi wajib sama dengan Jumlah Kuota (5)'],
            ['Breakdown (Kurung)', 'IF (2), SI (3)', 'Teknologi Informasi & Sistem', 'Format alternatif dengan tanda kurung'],
        ];

        $r = 2;
        foreach ($examples as $i => $line) {
            $sheet2->fromArray($line, null, "A{$r}");
            if ($i === 0) {
                $sheet2->getStyle("A{$r}:D{$r}")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => '0F172A']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2E8F0']],
                ]);
            }
            $r++;
        }

        $r += 1;
        $sheet2->setCellValue("A{$r}", 'DAFTAR PROGRAM STUDI RESMI ITPLN');
        $sheet2->mergeCells("A{$r}:D{$r}");
        $sheet2->getStyle("A{$r}:D{$r}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0B192C']],
        ]);
        $r++;

        $sheet2->fromArray(['Kode', 'Jenjang', 'Nama Program Studi', 'Singkatan Dikenali'], null, "A{$r}");
        $sheet2->getStyle("A{$r}:D{$r}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 9],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
        ]);
        $r++;

        $jurusans = $pdo->query("SELECT kode, jenjang, nama_jurusan FROM jurusan WHERE aktif = 1 ORDER BY jenjang ASC, kode ASC")
            ->fetchAll(PDO::FETCH_ASSOC);
        foreach ($jurusans as $j) {
            $kode = (string)$j['kode'];
            $aliases = isset(self::PRODI_ALIASES[$kode]) ? strtoupper(implode(', ', self::PRODI_ALIASES[$kode])) : '-';
            $sheet2->setCellValueExplicit("A{$r}", $kode, DataType::TYPE_STRING);
            $sheet2->setCellValue("B{$r}", (string)($j['jenjang'] ?? 'S1'));
            $sheet2->setCellValue("C{$r}", (string)$j['nama_jurusan']);
            $sheet2->setCellValue("D{$r}", $aliases);
            $r++;
        }

        $r += 1;
        $sheet2->setCellValue("A{$r}", 'DAFTAR PEMINATAN AKTIF');
        $sheet2->mergeCells("A{$r}:D{$r}");
        $sheet2->getStyle("A{$r}:D{$r}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0B192C']],
        ]);
        $r++;

        $sheet2->fromArray(['Nama Peminatan', 'Program Studi Terkait', '', ''], null, "A{$r}");
        $sheet2->mergeCells("B{$r}:D{$r}");
        $sheet2->getStyle("A{$r}:D{$r}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 9],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
        ]);
        $r++;

        $peminatans = $pdo->query("
            SELECT p.nama, GROUP_CONCAT(CONCAT(j.jenjang, ' ', j.nama_jurusan) ORDER BY j.kode SEPARATOR ', ') AS prodi_list
            FROM peminatan p
            LEFT JOIN peminatan_jurusan pj ON p.id = pj.peminatan_id
            LEFT JOIN jurusan j ON pj.jurusan_id = j.id
            WHERE p.aktif = 1
            GROUP BY p.id, p.nama
            ORDER BY p.nama ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($peminatans as $p) {
            $sheet2->setCellValue("A{$r}", (string)$p['nama']);
            $sheet2->setCellValue("B{$r}", (string)($p['prodi_list'] ?: 'Semua Prodi'));
            $sheet2->mergeCells("B{$r}:D{$r}");
            $r++;
        }

        $sheet2->getColumnDimension('A')->setWidth(32);
        $sheet2->getColumnDimension('B')->setWidth(38);
        $sheet2->getColumnDimension('C')->setWidth(32);
        $sheet2->getColumnDimension('D')->setWidth(46);

        $spreadsheet->setActiveSheetIndex(0);
        return $spreadsheet;
    }

    /**
     * Cocokkan 1 nama perusahaan dari Excel terhadap seluruh entitas aktif di DB.
     * Jika ada unit bernama kembar (mis. ULP Martapura di 2 UP3), kolom $rawParent dipakai untuk disambiguasi otomatis.
     * @param array<int, array<string, mixed>> $entities
     */
    public static function matchEntity(string $rawName, array $entities, string $rawParent = ''): array
    {
        $normInput = self::normalizeText($rawName);
        $strippedInput = self::stripPlnPrefix($normInput);
        $normParentInput = self::normalizeText($rawParent);
        $strippedParentInput = self::stripPlnPrefix($normParentInput);

        if ($normInput === '') {
            return ['status' => 'new', 'entitas_id' => null, 'candidates' => []];
        }

        $exactMatches = [];
        $scoredCandidates = [];

        foreach ($entities as $e) {
            $normName = $e['_norm_nama'] ?? self::normalizeText((string)$e['nama']);
            $strippedName = $e['_stripped_nama'] ?? self::stripPlnPrefix($normName);

            if ($normInput === $normName) {
                $exactMatches[] = $e;
                continue;
            }

            $score = 0.0;
            if ($strippedInput !== '' && $strippedInput === $strippedName) {
                $score = 96.0;
            } elseif (
                $strippedInput !== '' && strlen($strippedInput) >= 5
                && $strippedName !== '' && strlen($strippedName) >= 5
                && (str_contains($strippedName, $strippedInput) || str_contains($strippedInput, $strippedName))
            ) {
                $ratio = min(strlen($strippedInput), strlen($strippedName)) / max(strlen($strippedInput), strlen($strippedName));
                $score = 78.0 + ($ratio * 15.0);
            } else {
                similar_text($strippedInput !== '' ? $strippedInput : $normInput, $strippedName !== '' ? $strippedName : $normName, $pct);
                $score = (float)$pct;
            }

            if ($score >= 76.0) {
                $scoredCandidates[] = [
                    'entitas_id'  => (int)$e['id'],
                    'nama'        => (string)$e['nama'],
                    'tipe'        => (string)$e['tipe'],
                    'nama_parent' => (string)($e['nama_parent'] ?? ''),
                    'score'       => round($score, 1),
                ];
            }
        }

        if (count($exactMatches) > 1 && $normParentInput !== '') {
            $parentFiltered = array_values(array_filter($exactMatches, static function (array $m) use ($normParentInput, $strippedParentInput): bool {
                $np = $m['_norm_parent'] ?? self::normalizeText((string)($m['nama_parent'] ?? ''));
                $sp = $m['_stripped_parent'] ?? self::stripPlnPrefix($np);
                return $np === $normParentInput || ($strippedParentInput !== '' && $sp === $strippedParentInput);
            }));
            if (count($parentFiltered) === 1) {
                $exactMatches = $parentFiltered;
            }
        }

        if (count($exactMatches) === 1) {
            $m = $exactMatches[0];
            return [
                'status'     => 'matched',
                'entitas_id' => (int)$m['id'],
                'candidates' => [[
                    'entitas_id'  => (int)$m['id'],
                    'nama'        => (string)$m['nama'],
                    'tipe'        => (string)$m['tipe'],
                    'nama_parent' => (string)($m['nama_parent'] ?? ''),
                    'score'       => 100.0,
                ]],
            ];
        }

        if (count($exactMatches) > 1) {
            return [
                'status'     => 'ambiguous',
                'entitas_id' => null,
                'candidates' => array_map(static fn(array $m): array => [
                    'entitas_id'  => (int)$m['id'],
                    'nama'        => (string)$m['nama'],
                    'tipe'        => (string)$m['tipe'],
                    'nama_parent' => (string)($m['nama_parent'] ?? ''),
                    'score'       => 100.0,
                ], $exactMatches),
            ];
        }

        if (!empty($scoredCandidates)) {
            usort($scoredCandidates, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
            return [
                'status'     => 'fuzzy',
                'entitas_id' => null,
                'candidates' => array_slice($scoredCandidates, 0, 5),
            ];
        }

        return ['status' => 'new', 'entitas_id' => null, 'candidates' => []];
    }

    /**
     * Tebak tingkat hierarki entitas dari pola nama kantor PLN (fallback jika parent belum ada di DB).
     */
    private static function inferTipeFromName(string $rawNama): string
    {
        $upper = strtoupper(trim($rawNama));
        if ($upper === '') {
            return '';
        }
        if (preg_match('/\bULP\b|\bUNIT LAYANAN\b|\bPB\./i', $upper)) {
            return 'unit_layanan';
        }
        if (preg_match('/\b(UP3|UP2D|UP2K|UP2B|UP3B|UPT|UPD|UPK|ULTG|UNIT PELAKSANA)\b/i', $upper)) {
            return 'unit_pelaksana';
        }
        if (preg_match('/\b(UNIT INDUK|UID|UIW|UIP|UIK|UIP3B|UIP2B)\b/i', $upper)) {
            return 'unit_induk';
        }
        if (str_starts_with($upper, 'PT ')) {
            return 'anak_perusahaan';
        }
        return '';
    }

    /**
     * Cocokkan kolom Induk / Parent dari Excel untuk prefill otomatis modal Entitas Baru,
     * sekaligus menebak tingkat hierarki anak yang sah sesuai PARENT_RULES.
     * @param array<int, array<string, mixed>> $entities
     * @return array{parent: ?array{id: int, nama: string, tipe: string}, suggested_tipe: string}
     */
    public static function resolveSuggestedParent(string $rawParent, string $rawNama, array $entities): array
    {
        $fallbackTipe = self::inferTipeFromName($rawNama);
        $trimmedParent = trim($rawParent);
        if ($trimmedParent === '' || $trimmedParent === '-') {
            return ['parent' => null, 'suggested_tipe' => $fallbackTipe];
        }

        // Hanya entitas yang boleh menjadi parent sesuai PARENT_RULES (selain unit_layanan)
        $parentEligible = array_values(array_filter(
            $entities,
            static fn(array $e): bool => ($e['tipe'] ?? '') !== 'unit_layanan'
        ));
        if (empty($parentEligible)) {
            return ['parent' => null, 'suggested_tipe' => $fallbackTipe];
        }

        $match = self::matchEntity($trimmedParent, $parentEligible);
        $matchedId = null;

        if ($match['status'] === 'matched' && !empty($match['entitas_id'])) {
            $matchedId = (int)$match['entitas_id'];
        } elseif (!empty($match['candidates'])) {
            $top = $match['candidates'][0];
            if ($match['status'] === 'ambiguous' || (int)($top['score'] ?? 0) >= 85) {
                $matchedId = (int)$top['entitas_id'];
            }
        }

        if ($matchedId === null) {
            return ['parent' => null, 'suggested_tipe' => $fallbackTipe];
        }

        $parentEnt = null;
        foreach ($parentEligible as $e) {
            if ((int)$e['id'] === $matchedId) {
                $parentEnt = $e;
                break;
            }
        }
        if (!$parentEnt) {
            return ['parent' => null, 'suggested_tipe' => $fallbackTipe];
        }

        $pTipe = (string)$parentEnt['tipe'];
        $upperNama = strtoupper(trim($rawNama));
        $suggestedTipe = match ($pTipe) {
            'unit_pelaksana'  => 'unit_layanan',
            'unit_induk'      => 'unit_pelaksana',
            'anak_perusahaan' => 'unit_induk',
            'subholding'      => str_starts_with($upperNama, 'PT ') ? 'anak_perusahaan' : 'unit_induk',
            'holding'         => (str_contains($upperNama, 'UNIT INDUK') || str_contains($upperNama, 'UID ') || str_contains($upperNama, 'UIW ') || str_contains($upperNama, 'UIP ') || str_contains($upperNama, 'UIK '))
                ? 'unit_induk'
                : (str_starts_with($upperNama, 'PT ') ? 'anak_perusahaan' : 'unit_induk'),
            default           => $fallbackTipe,
        };

        return [
            'parent' => [
                'id'   => (int)$parentEnt['id'],
                'nama' => (string)$parentEnt['nama'],
                'tipe' => $pTipe,
            ],
            'suggested_tipe' => $suggestedTipe,
        ];
    }

    /**
     * Parse kolom Prodi menjadi mode 'keseluruhan' atau 'breakdown'.
     * @param array<int, array<string, mixed>> $allJurusan
     */
    public static function parseProdiCell(string $raw, int $kuotaTotal, array $allJurusan): array
    {
        $trimmed = trim($raw);
        $activeJurusans = array_values(array_filter($allJurusan, static fn(array $j): bool => (int)($j['aktif'] ?? 1) === 1));
        $allActiveIds = array_map(static fn(array $j): int => (int)$j['id'], $activeJurusans);

        $normTrimmed = self::normalizeText($trimmed);
        if ($trimmed === '' || $normTrimmed === '' || in_array($normTrimmed, ['semua', 'semua prodi', 'semua jurusan', 'all', 'umum', 'bebas', 'na', 'n a', 'tidak dibatasi'], true)) {
            return [
                'tipe_kuota'        => 'keseluruhan',
                'is_all_prodi'      => true,
                'prodi_ids'         => $allActiveIds,
                'prodi_allocations' => [],
                'errors'            => [],
            ];
        }

        // Bangun lookup prodi: kode, nama, jenjang+nama, dan alias unik
        $lookup = [];
        $nameCount = [];
        foreach ($activeJurusans as $j) {
            $n = self::normalizeText((string)$j['nama_jurusan']);
            $nameCount[$n] = ($nameCount[$n] ?? 0) + 1;
        }

        foreach ($activeJurusans as $j) {
            $jid = (int)$j['id'];
            $kode = strtolower(trim((string)$j['kode']));
            $jenjang = strtolower(trim((string)($j['jenjang'] ?? 'S1')));
            $normNama = self::normalizeText((string)$j['nama_jurusan']);

            if ($kode !== '') {
                $lookup[$kode] = $jid;
            }
            $lookup["{$jenjang} {$normNama}"] = $jid;
            $lookup["{$normNama} {$jenjang}"] = $jid;
            if (($nameCount[$normNama] ?? 0) === 1) {
                $lookup[$normNama] = $jid;
            }
            foreach (self::PRODI_ALIASES[$kode] ?? [] as $alias) {
                $lookup[self::normalizeText($alias)] = $jid;
            }
        }

        $tokens = preg_split('/[,;\r\n]+/', $trimmed) ?: [];
        $tokens = array_values(array_filter(array_map('trim', $tokens), static fn(string $t): bool => $t !== ''));

        $prodiIds = [];
        $allocations = [];
        $hasNumeric = false;
        $hasNonNumeric = false;
        $errors = [];

        foreach ($tokens as $token) {
            $labelPart = $token;
            $qty = null;

            // Deteksi format breakdown: "Nama: 3", "Nama = 3", "Nama (3)"
            if (preg_match('/^(.+?)\s*(?::|=)\s*(\d+)$/u', $token, $m)) {
                $labelPart = trim($m[1]);
                $qty = (int)$m[2];
                $hasNumeric = true;
            } elseif (preg_match('/^(.+?)\s*\(\s*(\d+)\s*\)$/u', $token, $m)) {
                $labelPart = trim($m[1]);
                $qty = (int)$m[2];
                $hasNumeric = true;
            } else {
                $hasNonNumeric = true;
            }

            $normKey = self::normalizeText($labelPart);
            if ($normKey === '') {
                continue;
            }

            if (isset(self::AMBIGUOUS_PRODI_SHORTCUTS[$normKey])) {
                $errors[] = "Singkatan prodi '{$labelPart}' ambigu (" . self::AMBIGUOUS_PRODI_SHORTCUTS[$normKey] . '). Gunakan nama lengkap atau kode 2 digit.';
                continue;
            }

            if (!isset($lookup[$normKey])) {
                // Khusus "Teknik Mesin" tanpa jenjang (ada S1 & D3)
                if (($nameCount[$normKey] ?? 0) > 1) {
                    $errors[] = "Prodi '{$labelPart}' memiliki lebih dari satu jenjang (S1/D3). Cantumkan jenjang, misal 'S1 {$labelPart}' atau 'D3 {$labelPart}'.";
                } else {
                    $errors[] = "Program studi '{$labelPart}' tidak ditemukan di master jurusan.";
                }
                continue;
            }

            $jid = $lookup[$normKey];
            if (!in_array($jid, $prodiIds, true)) {
                $prodiIds[] = $jid;
            }
            if ($qty !== null) {
                if ($qty <= 0) {
                    $errors[] = "Alokasi prodi '{$labelPart}' pada mode breakdown minimal 1.";
                } else {
                    $allocations[$jid] = ($allocations[$jid] ?? 0) + $qty;
                }
            }
        }

        if ($hasNumeric && $hasNonNumeric) {
            $errors[] = 'Format kolom Prodi bercampur antara angka (breakdown) dan tanpa angka (keseluruhan).';
        }

        $tipeKuota = ($hasNumeric && !$hasNonNumeric) ? 'breakdown' : 'keseluruhan';
        if ($tipeKuota === 'breakdown' && empty($errors) && $kuotaTotal > 0) {
            $sum = array_sum($allocations);
            if ($sum !== $kuotaTotal) {
                $errors[] = "Jumlah alokasi prodi ({$sum}) tidak sama dengan Jumlah Kuota ({$kuotaTotal}).";
            }
        }

        if ($kuotaTotal > 0 && empty($prodiIds) && empty($errors)) {
            $errors[] = 'Program studi tidak dikenali atau kosong. Kosongkan sel atau isi "Semua Prodi" untuk membuka bagi semua program studi.';
        }

        return [
            'tipe_kuota'        => $tipeKuota,
            'is_all_prodi'      => false,
            'prodi_ids'         => $prodiIds,
            'prodi_allocations' => $tipeKuota === 'breakdown' ? $allocations : [],
            'errors'            => $errors,
        ];
    }

    /**
     * Parse kolom Peminatan atau isi default otomatis berdasarkan Prodi terpilih.
     * @param array<int, int> $prodiIds
     * @param array<int, array<string, mixed>> $allPeminatan
     */
    public static function parsePeminatanCell(string $raw, array $prodiIds, bool $isAllProdi, array $allPeminatan): array
    {
        $trimmed = trim($raw);
        $activePem = array_values(array_filter($allPeminatan, static fn(array $p): bool => (int)($p['aktif'] ?? 1) === 1));
        $allActivePemIds = array_map(static fn(array $p): int => (int)$p['id'], $activePem);

        $normTrimmed = self::normalizeText($trimmed);
        if ($trimmed === '' || $normTrimmed === '' || in_array($normTrimmed, ['semua', 'semua peminatan', 'all', 'umum', 'bebas', 'na', 'n a', 'tidak dibatasi'], true)) {
            if ($isAllProdi || empty($prodiIds)) {
                return ['peminatan_ids' => $allActivePemIds, 'is_auto' => true, 'errors' => []];
            }

            $matched = [];
            foreach ($activePem as $p) {
                $jIds = array_map('intval', $p['jurusan_ids'] ?? []);
                if (empty($jIds) || !empty(array_intersect($prodiIds, $jIds))) {
                    $matched[] = (int)$p['id'];
                }
            }

            return [
                'peminatan_ids' => !empty($matched) ? $matched : $allActivePemIds,
                'is_auto'       => true,
                'errors'        => [],
            ];
        }

        $lookup = [];
        foreach ($activePem as $p) {
            $lookup[self::normalizeText((string)$p['nama'])] = (int)$p['id'];
        }

        $tokens = preg_split('/[,;\r\n]+/', $trimmed) ?: [];
        $tokens = array_values(array_filter(array_map('trim', $tokens), static fn(string $t): bool => $t !== ''));

        $ids = [];
        $errors = [];
        foreach ($tokens as $token) {
            $key = self::normalizeText($token);
            if ($key === '') {
                continue;
            }
            if (isset($lookup[$key])) {
                if (!in_array($lookup[$key], $ids, true)) {
                    $ids[] = $lookup[$key];
                }
            } else {
                $errors[] = "Peminatan '{$token}' tidak ditemukan di master peminatan.";
            }
        }

        return ['peminatan_ids' => $ids, 'is_auto' => false, 'errors' => $errors];
    }

    /**
     * Parse file Excel upload & susun data Preview 2-Tahap.
     */
    public static function parseAndPreview(PDO $pdo, string $filePath, int $periodeId, string $ext = ''): array
    {
        $stmtPeriode = $pdo->prepare("SELECT id, nama, status FROM periode WHERE id = ?");
        $stmtPeriode->execute([$periodeId]);
        $periode = $stmtPeriode->fetch(PDO::FETCH_ASSOC);
        if (!$periode) {
            throw new UserException('Periode tidak ditemukan. Pilih periode terlebih dahulu.');
        }

        $isPeriodeDibuka = ($periode['status'] === 'dibuka');

        // Load spreadsheet (handle temp file tanpa ekstensi secara eksplisit)
        $extLower = strtolower($ext ?: pathinfo($filePath, PATHINFO_EXTENSION));
        if ($extLower === 'csv') {
            $reader = IOFactory::createReader('Csv');
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($filePath);
        } elseif ($extLower === 'xlsx') {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($filePath);
        } elseif ($extLower === 'xls') {
            $reader = IOFactory::createReader('Xls');
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($filePath);
        } else {
            $spreadsheet = IOFactory::load($filePath);
        }
        $sheet = $spreadsheet->getSheet(0);
        $highestRow = $sheet->getHighestDataRow();
        $highestColIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn());

        // Cari baris header pada 10 baris pertama
        $headerRowIdx = null;
        $colMap = ['nama' => null, 'parent' => null, 'kuota' => null, 'prodi' => null, 'peminatan' => null];

        for ($r = 1; $r <= min(10, $highestRow); $r++) {
            $foundNama = null;
            $foundParent = null;
            $foundKuota = null;
            $foundProdi = null;
            $foundPem = null;

            for ($c = 1; $c <= min(20, $highestColIndex); $c++) {
                $val = self::normalizeText((string)($sheet->getCell([$c, $r])->getFormattedValue() ?? ''));
                if ($val === '') {
                    continue;
                }
                if ($foundNama === null && (str_contains($val, 'nama perusahaan') || str_contains($val, 'nama unit') || str_contains($val, 'nama kantor') || $val === 'perusahaan' || $val === 'unit')) {
                    $foundNama = $c;
                } elseif ($foundParent === null && (str_contains($val, 'parent') || str_contains($val, 'induk') || str_contains($val, 'wilayah'))) {
                    $foundParent = $c;
                } elseif ($foundKuota === null && (str_contains($val, 'jumlah kuota') || $val === 'kuota' || str_contains($val, 'kuota total') || str_contains($val, 'kuota magang'))) {
                    $foundKuota = $c;
                } elseif ($foundProdi === null && (str_contains($val, 'prodi') || str_contains($val, 'program studi') || str_contains($val, 'jurusan'))) {
                    $foundProdi = $c;
                } elseif ($foundPem === null && str_contains($val, 'peminatan')) {
                    $foundPem = $c;
                }
            }

            if ($foundNama !== null && $foundKuota !== null) {
                $headerRowIdx = $r;
                $colMap = ['nama' => $foundNama, 'parent' => $foundParent, 'kuota' => $foundKuota, 'prodi' => $foundProdi, 'peminatan' => $foundPem];
                break;
            }
        }

        if ($headerRowIdx === null) {
            throw new UserException(
                'Header kolom tidak ditemukan. Pastikan file memiliki kolom "Nama Perusahaan" dan "Jumlah Kuota" pada 10 baris pertama.'
            );
        }

        // Load master entitas aktif
        $entities = $pdo->query("
            SELECT ep.id, ep.tipe, ep.parent_id, ep.nama, ep.singkatan, parent.nama AS nama_parent
            FROM entitas_perusahaan ep
            LEFT JOIN entitas_perusahaan parent ON ep.parent_id = parent.id
            WHERE ep.aktif = 1
            ORDER BY ep.nama ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $entityById = [];
        foreach ($entities as &$e) {
            $e['_norm_nama'] = self::normalizeText((string)$e['nama']);
            $e['_stripped_nama'] = self::stripPlnPrefix($e['_norm_nama']);
            $e['_norm_parent'] = self::normalizeText((string)($e['nama_parent'] ?? ''));
            $e['_stripped_parent'] = self::stripPlnPrefix($e['_norm_parent']);
            $entityById[(int)$e['id']] = $e;
        }
        unset($e);

        // Load master jurusan & peminatan
        $allJurusan = $pdo->query("SELECT id, kode, jenjang, nama_jurusan, aktif FROM jurusan WHERE aktif = 1 ORDER BY jenjang ASC, kode ASC")
            ->fetchAll(PDO::FETCH_ASSOC);
        $jurusanNameById = [];
        foreach ($allJurusan as $j) {
            $jurusanNameById[(int)$j['id']] = ($j['jenjang'] === 'D3' ? 'D3 ' : '') . $j['nama_jurusan'];
        }

        $stmtPem = $pdo->query("
            SELECT p.id, p.nama, p.aktif, GROUP_CONCAT(pj.jurusan_id) AS jids
            FROM peminatan p
            LEFT JOIN peminatan_jurusan pj ON p.id = pj.peminatan_id
            WHERE p.aktif = 1
            GROUP BY p.id, p.nama, p.aktif
            ORDER BY p.nama ASC
        ");
        $allPeminatan = [];
        while ($row = $stmtPem->fetch(PDO::FETCH_ASSOC)) {
            $allPeminatan[] = [
                'id'          => (int)$row['id'],
                'nama'        => (string)$row['nama'],
                'aktif'       => (int)$row['aktif'],
                'jurusan_ids' => !empty($row['jids']) ? array_map('intval', explode(',', $row['jids'])) : [],
            ];
        }

        // Load kuota existing periode ini & jumlah terpakai
        $existingUppByEntitas = [];
        $stmtUpp = $pdo->prepare("
            SELECT id, entitas_id, tipe_kuota, kuota_total, kuota_tersisa, aktif
            FROM unit_pelaksana_periode
            WHERE periode_id = ?
        ");
        $stmtUpp->execute([$periodeId]);
        $uppIds = [];
        foreach ($stmtUpp->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $existingUppByEntitas[(int)$u['entitas_id']] = $u;
            $uppIds[] = (int)$u['id'];
        }

        $usedByUpp = [];
        $usedByUppJurusan = [];
        $oldUpjByUpp = [];
        if (!empty($uppIds)) {
            $inUpp = implode(',', $uppIds);
            foreach ($pdo->query("
                SELECT p.unit_pelaksana_periode_id AS upp_id, m.jurusan_id, COUNT(*) AS jml
                FROM pendaftaran p
                JOIN mahasiswa m ON p.mahasiswa_id = m.id
                WHERE p.unit_pelaksana_periode_id IN ({$inUpp}) AND p.status NOT IN ('ditolak', 'pengajuan', 'dibatalkan')
                GROUP BY p.unit_pelaksana_periode_id, m.jurusan_id
            ")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $uid = (int)$row['upp_id'];
                $jid = (int)$row['jurusan_id'];
                $cnt = (int)$row['jml'];
                $usedByUpp[$uid] = ($usedByUpp[$uid] ?? 0) + $cnt;
                $usedByUppJurusan[$uid][$jid] = ($usedByUppJurusan[$uid][$jid] ?? 0) + $cnt;
            }

            foreach ($pdo->query("
                SELECT r.unit_pelaksana_periode_id AS upp_id, IFNULL(r.jurusan_id, m.jurusan_id) AS jurusan_id, COUNT(*) AS jml
                FROM reservasi r
                JOIN mahasiswa m ON r.mahasiswa_id = m.id
                WHERE r.unit_pelaksana_periode_id IN ({$inUpp}) AND r.is_pengajuan = 0 AND r.status = 'ditahan' AND r.expired_at > NOW()
                GROUP BY r.unit_pelaksana_periode_id, jurusan_id
            ")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $uid = (int)$row['upp_id'];
                $jid = (int)$row['jurusan_id'];
                $cnt = (int)$row['jml'];
                $usedByUpp[$uid] = ($usedByUpp[$uid] ?? 0) + $cnt;
                $usedByUppJurusan[$uid][$jid] = ($usedByUppJurusan[$uid][$jid] ?? 0) + $cnt;
            }

            foreach ($pdo->query("
                SELECT pp.unit_asal_id AS upp_id, m.jurusan_id, COUNT(*) AS jml
                FROM pemindahan_peserta pp
                JOIN mahasiswa m ON pp.mahasiswa_id = m.id
                WHERE pp.unit_asal_id IN ({$inUpp}) AND pp.status_approval = 'menunggu_approval'
                GROUP BY pp.unit_asal_id, m.jurusan_id
            ")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $uid = (int)$row['upp_id'];
                $jid = (int)$row['jurusan_id'];
                $cnt = (int)$row['jml'];
                $usedByUpp[$uid] = ($usedByUpp[$uid] ?? 0) + $cnt;
                $usedByUppJurusan[$uid][$jid] = ($usedByUppJurusan[$uid][$jid] ?? 0) + $cnt;
            }

            foreach ($pdo->query("
                SELECT unit_pelaksana_periode_id AS upp_id, jurusan_id, kuota_total
                FROM unit_periode_jurusan
                WHERE unit_pelaksana_periode_id IN ({$inUpp})
            ")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $oldUpjByUpp[(int)$row['upp_id']][(int)$row['jurusan_id']] = $row['kuota_total'] !== null ? (int)$row['kuota_total'] : 0;
            }
        }

        // Parse baris data
        $rows = [];
        $skippedEmpty = 0;
        $seenEntityIds = [];
        $seenAmbiguousCounts = [];
        $seenRawKeys = [];

        for ($r = $headerRowIdx + 1; $r <= $highestRow; $r++) {
            $rawNama = trim((string)($sheet->getCell([$colMap['nama'], $r])->getFormattedValue() ?? ''));
            $kuotaCell = $sheet->getCell([$colMap['kuota'], $r]);
            try {
                $rawKuotaVal = $kuotaCell->getCalculatedValue();
            } catch (\Throwable $_) {
                $rawKuotaVal = $kuotaCell->getValue();
            }
            $rawKuotaStr = is_string($rawKuotaVal) ? trim($rawKuotaVal) : ($rawKuotaVal === null ? '' : (string)$rawKuotaVal);

            // Lewati baris kosong atau kuota tidak diisi
            if ($rawNama === '' || $rawKuotaStr === '') {
                $skippedEmpty++;
                continue;
            }

            $rawParent = $colMap['parent'] ? trim((string)($sheet->getCell([$colMap['parent'], $r])->getFormattedValue() ?? '')) : '';
            if ($rawParent === '-') {
                $rawParent = '';
            }
            $rawProdi = $colMap['prodi'] ? trim((string)($sheet->getCell([$colMap['prodi'], $r])->getFormattedValue() ?? '')) : '';
            $rawPem = $colMap['peminatan'] ? trim((string)($sheet->getCell([$colMap['peminatan'], $r])->getFormattedValue() ?? '')) : '';

            $errors = [];
            $kuotaInt = 0;
            if (!is_numeric($rawKuotaStr) || (float)$rawKuotaStr < 0 || floor((float)$rawKuotaStr) != (float)$rawKuotaStr) {
                $errors[] = "Nilai Jumlah Kuota '{$rawKuotaStr}' harus berupa bilangan bulat >= 0.";
            } else {
                $kuotaInt = (int)$rawKuotaStr;
            }

            $match = self::matchEntity($rawNama, $entities, $rawParent);
            $normNama = self::normalizeText($rawNama);
            $normParent = self::normalizeText($rawParent);

            // Cek duplikat cerdas: izinkan unit bernama kembar beda parent jika belum melebihi jumlah kandidat DB
            if ($match['status'] === 'matched' && $match['entitas_id'] !== null) {
                $eid = (int)$match['entitas_id'];
                if (isset($seenEntityIds[$eid])) {
                    $errors[] = "Entitas yang sama muncul lebih dari sekali di Excel (sudah ada di baris {$seenEntityIds[$eid]}).";
                } else {
                    $seenEntityIds[$eid] = $r;
                }
            } elseif ($match['status'] === 'ambiguous') {
                $seenAmbiguousCounts[$normNama] = ($seenAmbiguousCounts[$normNama] ?? 0) + 1;
                if ($seenAmbiguousCounts[$normNama] > count($match['candidates'])) {
                    $errors[] = "Jumlah kemunculan '{$rawNama}' di Excel melebihi jumlah unit terdaftar di database (" . count($match['candidates']) . ').';
                }
            } else {
                $rawKey = $normNama . '|' . $normParent;
                if (isset($seenRawKeys[$rawKey])) {
                    $errors[] = "Nama perusahaan duplikat di dalam file Excel (sudah muncul di baris {$seenRawKeys[$rawKey]}).";
                } else {
                    $seenRawKeys[$rawKey] = $r;
                }
            }

            $prodiParsed = self::parseProdiCell($rawProdi, $kuotaInt, $allJurusan);
            $pemParsed = self::parsePeminatanCell($rawPem, $prodiParsed['prodi_ids'], $prodiParsed['is_all_prodi'], $allPeminatan);

            $errors = array_merge($errors, $prodiParsed['errors'], $pemParsed['errors']);

            // Evaluasi aturan kuota eksisting & periode dibuka untuk entitas yang sudah cocok
            $existingInfo = null;
            if ($match['status'] === 'matched' && $match['entitas_id'] !== null) {
                $eid = (int)$match['entitas_id'];
                $upp = $existingUppByEntitas[$eid] ?? null;
                if ($upp) {
                    $uppId = (int)$upp['id'];
                    $oldTotal = (int)$upp['kuota_total'];
                    $oldTipe = (string)($upp['tipe_kuota'] ?? 'keseluruhan');
                    $oldAktif = (int)$upp['aktif'];
                    $usedTotal = $usedByUpp[$uppId] ?? 0;

                    $existingInfo = [
                        'upp_id'        => $uppId,
                        'kuota_total'   => $oldTotal,
                        'kuota_tersisa' => (int)$upp['kuota_tersisa'],
                        'tipe_kuota'    => $oldTipe,
                        'aktif'         => $oldAktif,
                        'used_total'    => $usedTotal,
                    ];

                    if ($kuotaInt < $usedTotal) {
                        $errors[] = "Kuota ({$kuotaInt}) kurang dari jumlah pendaftar/reservasi aktif ({$usedTotal}).";
                    }

                    if ($isPeriodeDibuka && $oldTotal > 0) {
                        if ($kuotaInt === 0 && $oldAktif === 1) {
                            $errors[] = 'Unit aktif tidak boleh dinonaktifkan (kuota 0) saat periode DIBUKA.';
                        } elseif ($kuotaInt < $oldTotal) {
                            $errors[] = "Kuota tidak boleh dikurangi saat periode DIBUKA (sebelumnya {$oldTotal} slot).";
                        }
                        if ($prodiParsed['tipe_kuota'] !== $oldTipe) {
                            $errors[] = "Metode kuota tidak dapat diubah dari '{$oldTipe}' saat periode DIBUKA.";
                        }
                        $newProdiIds = $prodiParsed['prodi_ids'] ?? [];
                        foreach ($oldUpjByUpp[$uppId] ?? [] as $oldJid => $oldJQuota) {
                            $jLabel = $jurusanNameById[$oldJid] ?? "ID {$oldJid}";
                            if (!in_array((int)$oldJid, $newProdiIds, true)) {
                                $errors[] = "Program studi {$jLabel} yang sudah dibuka tidak boleh dihapus saat periode DIBUKA.";
                                continue;
                            }
                            if ($prodiParsed['tipe_kuota'] === 'breakdown' && $oldTipe === 'breakdown' && $oldJQuota > 0) {
                                $newJQuota = $prodiParsed['prodi_allocations'][$oldJid] ?? 0;
                                if ($newJQuota < $oldJQuota) {
                                    $errors[] = "Alokasi {$jLabel} tidak boleh dikurangi saat periode DIBUKA (sebelumnya {$oldJQuota}).";
                                }
                            }
                        }
                    }

                    if ($prodiParsed['tipe_kuota'] === 'breakdown') {
                        foreach ($prodiParsed['prodi_allocations'] as $jid => $alloc) {
                            $usedJ = $usedByUppJurusan[$uppId][$jid] ?? 0;
                            if ($alloc < $usedJ) {
                                $jLabel = $jurusanNameById[$jid] ?? "ID {$jid}";
                                $errors[] = "Alokasi {$jLabel} ({$alloc}) kurang dari pendaftar aktif ({$usedJ}).";
                            }
                        }
                    }
                }
            }

            $prodiSummaryLabels = [];
            if ($prodiParsed['is_all_prodi']) {
                $prodiSummaryLabels[] = 'Semua Prodi (' . count($prodiParsed['prodi_ids']) . ')';
            } else {
                foreach ($prodiParsed['prodi_ids'] as $jid) {
                    $lbl = $jurusanNameById[$jid] ?? "ID {$jid}";
                    if ($prodiParsed['tipe_kuota'] === 'breakdown') {
                        $lbl .= ' (' . ($prodiParsed['prodi_allocations'][$jid] ?? 0) . ')';
                    }
                    $prodiSummaryLabels[] = $lbl;
                }
            }

            $suggestedParentInfo = self::resolveSuggestedParent($rawParent, $rawNama, $entities);

            $rows[] = [
                'row_number'         => $r,
                'raw_nama'           => $rawNama,
                'raw_parent'         => $rawParent,
                'suggested_parent'   => $suggestedParentInfo['parent'],
                'suggested_tipe'     => $suggestedParentInfo['suggested_tipe'],
                'kuota_total'        => $kuotaInt,
                'raw_prodi'          => $rawProdi,
                'raw_peminatan'      => $rawPem,
                'match_status'       => $match['status'], // matched | ambiguous | fuzzy | new
                'entitas_id'         => $match['entitas_id'],
                'matched_entity'     => ($match['entitas_id'] && isset($entityById[$match['entitas_id']]))
                    ? [
                        'id'          => (int)$entityById[$match['entitas_id']]['id'],
                        'nama'        => (string)$entityById[$match['entitas_id']]['nama'],
                        'tipe'        => (string)$entityById[$match['entitas_id']]['tipe'],
                        'nama_parent' => (string)($entityById[$match['entitas_id']]['nama_parent'] ?? ''),
                    ]
                    : null,
                'candidates'         => $match['candidates'],
                'existing_kuota'     => $existingInfo,
                'tipe_kuota'         => $prodiParsed['tipe_kuota'],
                'is_all_prodi'       => $prodiParsed['is_all_prodi'],
                'prodi_ids'          => $prodiParsed['prodi_ids'],
                'prodi_allocations'  => $prodiParsed['prodi_allocations'],
                'prodi_labels'       => $prodiSummaryLabels,
                'peminatan_ids'      => $pemParsed['peminatan_ids'],
                'peminatan_count'    => count($pemParsed['peminatan_ids']),
                'peminatan_is_auto'  => $pemParsed['is_auto'],
                'errors'             => $errors,
            ];
        }

        if (empty($rows)) {
            throw new UserException('Tidak ada baris dengan Jumlah Kuota terisi pada file Excel.');
        }

        $summary = [
            'total_rows'    => count($rows),
            'matched'       => 0,
            'needs_confirm' => 0,
            'new_entities'  => 0,
            'with_errors'   => 0,
            'skipped_empty' => $skippedEmpty,
        ];

        foreach ($rows as $row) {
            if ($row['match_status'] === 'matched') {
                $summary['matched']++;
            } elseif ($row['match_status'] === 'fuzzy' || $row['match_status'] === 'ambiguous') {
                $summary['needs_confirm']++;
            } else {
                $summary['new_entities']++;
            }
            if (!empty($row['errors'])) {
                $summary['with_errors']++;
            }
        }

        return [
            'periode'      => $periode,
            'summary'      => $summary,
            'rows'         => $rows,
            'parent_rules' => self::PARENT_RULES,
        ];
    }

    /**
     * Eksekusi commit seluruh baris terpilih secara atomik dalam 1 transaksi database.
     * @param array<int, array<string, mixed>> $items
     */
    public static function commitImport(PDO $pdo, int $periodeId, array $items, int $adminId): array
    {
        if (empty($items)) {
            throw new UserException('Tidak ada baris yang dipilih untuk disimpan.');
        }

        $stats = [
            'entities_created' => 0,
            'kuota_created'    => 0,
            'kuota_updated'    => 0,
            'kuota_deactivated'=> 0,
        ];

        Database::transaction(function (PDO $pdo) use ($periodeId, $items, $adminId, &$stats) {
            $stmtPeriode = $pdo->prepare("SELECT id, nama, status FROM periode WHERE id = ?");
            $stmtPeriode->execute([$periodeId]);
            $periode = $stmtPeriode->fetch(PDO::FETCH_ASSOC);
            if (!$periode) {
                throw new UserException('Periode magang tidak ditemukan.');
            }
            $isPeriodeDibuka = ($periode['status'] === 'dibuka');

            $processedEntityIds = [];
            $createdByRowNumber = [];
            $jurusanNames = [];
            foreach ($pdo->query("SELECT id, nama_jurusan FROM jurusan")->fetchAll(PDO::FETCH_ASSOC) as $j) {
                $jurusanNames[(int)$j['id']] = (string)$j['nama_jurusan'];
            }

            $allActivePeminatan = [];
            foreach ($pdo->query("
                SELECT p.id, p.nama, p.aktif, GROUP_CONCAT(pj.jurusan_id) AS jids
                FROM peminatan p
                LEFT JOIN peminatan_jurusan pj ON p.id = pj.peminatan_id
                WHERE p.aktif = 1
                GROUP BY p.id, p.nama, p.aktif
            ")->fetchAll(PDO::FETCH_ASSOC) as $pmRow) {
                $allActivePeminatan[] = [
                    'id'          => (int)$pmRow['id'],
                    'nama'        => (string)$pmRow['nama'],
                    'aktif'       => (int)$pmRow['aktif'],
                    'jurusan_ids' => !empty($pmRow['jids']) ? array_map('intval', explode(',', $pmRow['jids'])) : [],
                ];
            }

            // Urutkan agar new_entity berhierarki lebih tinggi (mis. Unit Induk -> UP3 -> ULP) dibuat lebih dulu
            $tipeRank = array_flip(self::VALID_TIPES);
            $orderedItems = array_values($items);
            usort($orderedItems, static function (array $a, array $b) use ($tipeRank): int {
                $aNew = (($a['action'] ?? 'existing') === 'new_entity') ? 0 : 1;
                $bNew = (($b['action'] ?? 'existing') === 'new_entity') ? 0 : 1;
                if ($aNew !== $bNew) {
                    return $aNew <=> $bNew;
                }
                if ($aNew === 0) {
                    $ra = $tipeRank[(string)($a['new_entity']['tipe'] ?? '')] ?? 99;
                    $rb = $tipeRank[(string)($b['new_entity']['tipe'] ?? '')] ?? 99;
                    if ($ra !== $rb) {
                        return $ra <=> $rb;
                    }
                }
                return ((int)($a['row_number'] ?? 0)) <=> ((int)($b['row_number'] ?? 0));
            });

            foreach ($orderedItems as $idx => $item) {
                $rowLabel = isset($item['row_number']) ? "Baris {$item['row_number']}" : 'Item #' . ($idx + 1);
                $action = (string)($item['action'] ?? 'existing');
                $kuotaBaru = isset($item['kuota_total']) ? (int)$item['kuota_total'] : -1;
                if ($kuotaBaru < 0) {
                    throw new UserException("{$rowLabel}: Jumlah kuota tidak valid.");
                }

                $tipeKuota = in_array($item['tipe_kuota'] ?? '', ['keseluruhan', 'breakdown'], true)
                    ? (string)$item['tipe_kuota']
                    : 'keseluruhan';
                $prodiIds = array_values(array_unique(array_filter(array_map('intval', $item['prodi_ids'] ?? []))));
                $peminatanIds = array_values(array_unique(array_filter(array_map('intval', $item['peminatan_ids'] ?? []))));
                $allocMap = [];
                foreach (($item['prodi_allocations'] ?? []) as $k => $v) {
                    $allocMap[(int)$k] = (int)$v;
                }

                if ($kuotaBaru > 0 && empty($prodiIds)) {
                    throw new UserException("{$rowLabel}: Minimal 1 program studi wajib terpilih.");
                }

                // Fallback aman: bila kuota > 0 tetapi peminatan_ids kosong, auto-isi dari peminatan yang cocok dengan prodi terpilih
                if ($kuotaBaru > 0 && empty($peminatanIds) && !empty($allActivePeminatan)) {
                    $autoPem = self::parsePeminatanCell('', $prodiIds, false, $allActivePeminatan);
                    $peminatanIds = $autoPem['peminatan_ids'] ?? [];
                }

                if ($kuotaBaru > 0 && $tipeKuota === 'breakdown') {
                    $sum = 0;
                    foreach ($prodiIds as $jid) {
                        $q = $allocMap[$jid] ?? 0;
                        if ($q <= 0) {
                            throw new UserException("{$rowLabel}: Setiap prodi pada mode breakdown wajib memiliki kuota minimal 1.");
                        }
                        $sum += $q;
                    }
                    if ($sum !== $kuotaBaru) {
                        throw new UserException("{$rowLabel}: Jumlah alokasi breakdown ({$sum}) harus sama dengan kuota total ({$kuotaBaru}).");
                    }
                }

                // ── 1. Resolve atau Buat Entitas Baru ────────────────────────
                if ($action === 'new_entity') {
                    $newEnt = $item['new_entity'] ?? [];
                    $entNama = trim((string)($newEnt['nama'] ?? ''));
                    $entTipe = trim((string)($newEnt['tipe'] ?? ''));
                    $rawParentVal = $newEnt['parent_id'] ?? null;
                    $entParentId = null;
                    if (is_string($rawParentVal) && str_starts_with($rawParentVal, 'batch:')) {
                        $refRowNum = (int)substr($rawParentVal, 6);
                        if (!isset($createdByRowNumber[$refRowNum])) {
                            throw new UserException("{$rowLabel}: Parent dari baris #{$refRowNum} belum dibuat. Pastikan baris induk tersebut dicentang dan bertingkat lebih tinggi.");
                        }
                        $entParentId = $createdByRowNumber[$refRowNum];
                    } elseif ($rawParentVal !== '' && $rawParentVal !== null) {
                        $entParentId = (int)$rawParentVal;
                    }
                    $entSingkatan = trim((string)($newEnt['singkatan'] ?? '')) ?: null;
                    $entAlamat = trim((string)($newEnt['alamat'] ?? ''));
                    $entLat = isset($newEnt['latitude']) && $newEnt['latitude'] !== '' ? (float)$newEnt['latitude'] : null;
                    $entLng = isset($newEnt['longitude']) && $newEnt['longitude'] !== '' ? (float)$newEnt['longitude'] : null;

                    if ($entNama === '') {
                        throw new UserException("{$rowLabel}: Nama entitas baru wajib diisi.");
                    }
                    if (!in_array($entTipe, self::VALID_TIPES, true)) {
                        throw new UserException("{$rowLabel}: Tipe hierarki entitas baru tidak valid.");
                    }
                    if ($entTipe === 'holding' && $entParentId !== null) {
                        throw new UserException("{$rowLabel}: Holding tidak boleh memiliki parent.");
                    }
                    if ($entTipe !== 'holding' && $entParentId === null) {
                        throw new UserException("{$rowLabel}: Entitas bertipe '{$entTipe}' wajib memiliki parent.");
                    }
                    if ($entAlamat === '') {
                        throw new UserException("{$rowLabel}: Alamat entitas baru '{$entNama}' wajib diisi.");
                    }
                    if ($entLat === null || $entLng === null || $entLat < -90 || $entLat > 90 || $entLng < -180 || $entLng > 180) {
                        throw new UserException("{$rowLabel}: Koordinat (latitude & longitude) entitas baru '{$entNama}' wajib valid.");
                    }

                    if ($entParentId !== null) {
                        $stmtP = $pdo->prepare("SELECT tipe FROM entitas_perusahaan WHERE id = ? AND aktif = 1");
                        $stmtP->execute([$entParentId]);
                        $parentTipe = $stmtP->fetchColumn();
                        if (!$parentTipe) {
                            throw new UserException("{$rowLabel}: Parent entitas tidak ditemukan atau tidak aktif.");
                        }
                        $allowedParents = self::PARENT_RULES[$entTipe] ?? [];
                        if (!in_array($parentTipe, $allowedParents, true)) {
                            throw new UserException("{$rowLabel}: Tipe '{$entTipe}' tidak boleh berada di bawah '{$parentTipe}'.");
                        }
                    }

                    $stmtInsEnt = $pdo->prepare("
                        INSERT INTO entitas_perusahaan
                            (tipe, parent_id, nama, singkatan, alamat, latitude, longitude, aktif, menerima_magang)
                        VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)
                    ");
                    $stmtInsEnt->execute([
                        $entTipe,
                        $entParentId,
                        $entNama,
                        $entSingkatan,
                        $entAlamat,
                        $entLat,
                        $entLng,
                        $kuotaBaru > 0 ? 1 : 0,
                    ]);
                    $entitasId = (int)$pdo->lastInsertId();
                    if (!empty($item['row_number'])) {
                        $createdByRowNumber[(int)$item['row_number']] = $entitasId;
                    }
                    $stats['entities_created']++;
                } else {
                    $entitasId = (int)($item['entitas_id'] ?? 0);
                    if ($entitasId <= 0) {
                        throw new UserException("{$rowLabel}: Entitas tujuan belum dipilih.");
                    }
                    $stmtExistEnt = $pdo->prepare("SELECT id FROM entitas_perusahaan WHERE id = ? AND aktif = 1");
                    $stmtExistEnt->execute([$entitasId]);
                    if (!$stmtExistEnt->fetchColumn()) {
                        throw new UserException("{$rowLabel}: Entitas ID {$entitasId} tidak ditemukan.");
                    }
                }

                if (isset($processedEntityIds[$entitasId])) {
                    throw new UserException("{$rowLabel}: Entitas yang sama dipetakan lebih dari satu kali dalam satu import.");
                }
                $processedEntityIds[$entitasId] = true;

                // ── 2. Upsert Kuota unit_pelaksana_periode ───────────────────
                $aktif = $kuotaBaru > 0 ? 1 : 0;
                $stmtCek = $pdo->prepare("
                    SELECT id, tipe_kuota, kuota_total, kuota_tersisa, aktif
                    FROM unit_pelaksana_periode
                    WHERE entitas_id = ? AND periode_id = ?
                    FOR UPDATE
                ");
                $stmtCek->execute([$entitasId, $periodeId]);
                $existing = $stmtCek->fetch(PDO::FETCH_ASSOC);

                $usedPerJurusan = [];
                $totalUsed = 0;

                if ($existing) {
                    $uppId = (int)$existing['id'];
                    $oldTotal = (int)$existing['kuota_total'];
                    $oldTipe = (string)($existing['tipe_kuota'] ?? 'keseluruhan');
                    $oldAktif = (int)$existing['aktif'];

                    if ($isPeriodeDibuka && $oldTotal > 0) {
                        if ($aktif === 0 && $oldAktif === 1) {
                            throw new UserException("{$rowLabel}: Unit aktif tidak dapat dinonaktifkan saat periode DIBUKA.");
                        }
                        if ($kuotaBaru < $oldTotal) {
                            throw new UserException("{$rowLabel}: Kuota tidak boleh dikurangi saat periode DIBUKA (sebelumnya {$oldTotal}).");
                        }
                        if ($tipeKuota !== $oldTipe) {
                            throw new UserException("{$rowLabel}: Metode kuota tidak dapat diubah saat periode DIBUKA.");
                        }
                        $stmtOldUpj = $pdo->prepare("SELECT jurusan_id, kuota_total FROM unit_periode_jurusan WHERE unit_pelaksana_periode_id = ?");
                        $stmtOldUpj->execute([$uppId]);
                        foreach ($stmtOldUpj->fetchAll(PDO::FETCH_ASSOC) as $ou) {
                            $ojid = (int)$ou['jurusan_id'];
                            $oqty = (int)($ou['kuota_total'] ?? 0);
                            $jName = $jurusanNames[$ojid] ?? "ID {$ojid}";
                            if (!in_array($ojid, $prodiIds, true)) {
                                throw new UserException("{$rowLabel}: Program studi {$jName} yang sudah dibuka tidak boleh dihapus saat periode DIBUKA.");
                            }
                            if ($tipeKuota === 'breakdown' && $oqty > 0 && ($allocMap[$ojid] ?? 0) < $oqty) {
                                throw new UserException("{$rowLabel}: Alokasi {$jName} tidak boleh dikurangi saat periode DIBUKA (sebelumnya {$oqty}).");
                            }
                        }
                    }

                    // Tandai reservasi kadaluarsa milik unit ini lebih dulu agar cleanupExpired() tidak double-add +1
                    $pdo->prepare("
                        UPDATE reservasi
                        SET status = 'kadaluarsa'
                        WHERE unit_pelaksana_periode_id = ? AND status = 'ditahan' AND expired_at <= NOW()
                    ")->execute([$uppId]);

                    $stmtUsedP = $pdo->prepare("
                        SELECT m.jurusan_id, COUNT(*) AS jml
                        FROM pendaftaran p
                        JOIN mahasiswa m ON p.mahasiswa_id = m.id
                        WHERE p.unit_pelaksana_periode_id = ? AND p.status NOT IN ('ditolak', 'pengajuan', 'dibatalkan')
                        GROUP BY m.jurusan_id
                    ");
                    $stmtUsedP->execute([$uppId]);
                    foreach ($stmtUsedP->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $usedPerJurusan[(int)$row['jurusan_id']] = (int)$row['jml'];
                        $totalUsed += (int)$row['jml'];
                    }

                    $stmtUsedR = $pdo->prepare("
                        SELECT IFNULL(r.jurusan_id, m.jurusan_id) AS jurusan_id, COUNT(*) AS jml
                        FROM reservasi r
                        JOIN mahasiswa m ON r.mahasiswa_id = m.id
                        WHERE r.unit_pelaksana_periode_id = ? AND r.is_pengajuan = 0 AND r.status = 'ditahan' AND r.expired_at > NOW()
                        GROUP BY jurusan_id
                    ");
                    $stmtUsedR->execute([$uppId]);
                    foreach ($stmtUsedR->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $jid = (int)$row['jurusan_id'];
                        $usedPerJurusan[$jid] = ($usedPerJurusan[$jid] ?? 0) + (int)$row['jml'];
                        $totalUsed += (int)$row['jml'];
                    }

                    // Pemindahan keluar yang masih menunggu approval tetap menahan slot unit asal
                    $stmtUsedPem = $pdo->prepare("
                        SELECT m.jurusan_id, COUNT(*) AS jml
                        FROM pemindahan_peserta pp
                        JOIN mahasiswa m ON pp.mahasiswa_id = m.id
                        WHERE pp.unit_asal_id = ? AND pp.status_approval = 'menunggu_approval'
                        GROUP BY m.jurusan_id
                    ");
                    $stmtUsedPem->execute([$uppId]);
                    foreach ($stmtUsedPem->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $jid = (int)$row['jurusan_id'];
                        $usedPerJurusan[$jid] = ($usedPerJurusan[$jid] ?? 0) + (int)$row['jml'];
                        $totalUsed += (int)$row['jml'];
                    }

                    if ($kuotaBaru < $totalUsed) {
                        throw new UserException("{$rowLabel}: Kuota ({$kuotaBaru}) tidak boleh kurang dari jumlah pendaftar/reservasi aktif ({$totalUsed}).");
                    }

                    if ($tipeKuota === 'breakdown') {
                        foreach ($prodiIds as $jid) {
                            $usedJ = $usedPerJurusan[$jid] ?? 0;
                            if (($allocMap[$jid] ?? 0) < $usedJ) {
                                $jName = $jurusanNames[$jid] ?? "ID {$jid}";
                                throw new UserException("{$rowLabel}: Alokasi {$jName} kurang dari jumlah terpakai ({$usedJ}).");
                            }
                        }
                    }

                    $kuotaTersisaBaru = max(0, $kuotaBaru - $totalUsed);
                    $stmtUpd = $pdo->prepare("
                        UPDATE unit_pelaksana_periode
                        SET tipe_kuota = ?, kuota_total = ?, kuota_tersisa = ?, aktif = ?, updated_at = NOW()
                        WHERE id = ?
                    ");
                    $stmtUpd->execute([$tipeKuota, $kuotaBaru, $kuotaTersisaBaru, $aktif, $uppId]);

                    if ($aktif === 0) {
                        $stats['kuota_deactivated']++;
                    } else {
                        $stats['kuota_updated']++;
                    }
                } else {
                    if ($aktif === 0) {
                        $stats['kuota_deactivated']++;
                        continue;
                    }
                    $stmtIns = $pdo->prepare("
                        INSERT INTO unit_pelaksana_periode
                            (entitas_id, periode_id, tipe_kuota, kuota_total, kuota_tersisa, aktif, created_at, updated_at)
                        VALUES (?, ?, ?, ?, ?, 1, NOW(), NOW())
                    ");
                    $stmtIns->execute([$entitasId, $periodeId, $tipeKuota, $kuotaBaru, $kuotaBaru]);
                    $uppId = (int)$pdo->lastInsertId();
                    $stats['kuota_created']++;
                }

                // Pastikan entitas aktif menerima magang saat kuota > 0
                if ($aktif === 1) {
                    $pdo->prepare("UPDATE entitas_perusahaan SET menerima_magang = 1 WHERE id = ?")->execute([$entitasId]);
                }

                // ── 3. Sync Prodi & Peminatan (Multi-Row Batch Insert: Periode + Master)
                if ($aktif === 1) {
                    $pdo->prepare("DELETE FROM unit_periode_jurusan WHERE unit_pelaksana_periode_id = ?")->execute([$uppId]);
                    $pdo->prepare("DELETE FROM unit_jurusan WHERE entitas_id = ?")->execute([$entitasId]);

                    if (!empty($prodiIds)) {
                        $upjPlaceholders = [];
                        $upjParams = [];
                        $ujPlaceholders = [];
                        $ujParams = [];

                        foreach ($prodiIds as $jid) {
                            $kt = ($tipeKuota === 'breakdown') ? ($allocMap[$jid] ?? 0) : null;
                            $ks = ($tipeKuota === 'breakdown') ? max(0, ($allocMap[$jid] ?? 0) - ($usedPerJurusan[$jid] ?? 0)) : null;
                            $upjPlaceholders[] = '(?, ?, ?, ?)';
                            array_push($upjParams, $uppId, $jid, $kt, $ks);

                            $ujPlaceholders[] = '(?, ?)';
                            array_push($ujParams, $entitasId, $jid);
                        }

                        $pdo->prepare(
                            'INSERT INTO unit_periode_jurusan (unit_pelaksana_periode_id, jurusan_id, kuota_total, kuota_tersisa) VALUES '
                            . implode(',', $upjPlaceholders)
                        )->execute($upjParams);

                        $pdo->prepare(
                            'INSERT INTO unit_jurusan (entitas_id, jurusan_id) VALUES '
                            . implode(',', $ujPlaceholders)
                        )->execute($ujParams);
                    }

                    $pdo->prepare("DELETE FROM unit_periode_peminatan WHERE unit_pelaksana_periode_id = ?")->execute([$uppId]);
                    $pdo->prepare("DELETE FROM unit_peminatan WHERE entitas_id = ?")->execute([$entitasId]);

                    if (!empty($peminatanIds)) {
                        $uppemPlaceholders = [];
                        $uppemParams = [];
                        $upPlaceholders = [];
                        $upParams = [];

                        foreach ($peminatanIds as $pid) {
                            $uppemPlaceholders[] = '(?, ?)';
                            array_push($uppemParams, $uppId, $pid);

                            $upPlaceholders[] = '(?, ?)';
                            array_push($upParams, $entitasId, $pid);
                        }

                        $pdo->prepare(
                            'INSERT INTO unit_periode_peminatan (unit_pelaksana_periode_id, peminatan_id) VALUES '
                            . implode(',', $uppemPlaceholders)
                        )->execute($uppemParams);

                        $pdo->prepare(
                            'INSERT INTO unit_peminatan (entitas_id, peminatan_id) VALUES '
                            . implode(',', $upPlaceholders)
                        )->execute($upParams);
                    }
                }
            }

            // Audit log
            $stmtLog = $pdo->prepare("
                INSERT INTO log_aktivitas (admin_id, aksi, entitas_tipe, entitas_id, detail_json, ip_address)
                VALUES (?, 'import_kuota_excel', 'periode', ?, ?, ?)
            ");
            $stmtLog->execute([
                $adminId,
                $periodeId,
                json_encode(array_merge(['periode_id' => $periodeId, 'total_items' => count($items)], $stats)),
                Auth::getClientIp(),
            ]);
        });

        return $stats;
    }
}
