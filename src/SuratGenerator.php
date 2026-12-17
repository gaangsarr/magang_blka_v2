<?php

declare(strict_types=1);

namespace App;

use PDO;
use ZipArchive;

/**
 * Class SuratGenerator
 * Menangani logika ekstraksi data dan pembuatan dokumen Word (.docx) penempatan mahasiswa magang.
 */
class SuratGenerator
{
    /**
     * Konversi angka ke kalimat terbilang bahasa Indonesia
     */
    public static function terbilang(int $angka): string
    {
        $bilangan = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];
        if ($angka < 12) {
            return $bilangan[$angka] ?? (string)$angka;
        } elseif ($angka < 20) {
            return self::terbilang($angka - 10) . ' belas';
        } elseif ($angka < 100) {
            return self::terbilang((int)($angka / 10)) . ' puluh' . ($angka % 10 > 0 ? ' ' . self::terbilang($angka % 10) : '');
        } elseif ($angka < 200) {
            return 'seratus' . ($angka - 100 > 0 ? ' ' . self::terbilang($angka - 100) : '');
        } elseif ($angka < 1000) {
            return self::terbilang((int)($angka / 100)) . ' ratus' . ($angka % 100 > 0 ? ' ' . self::terbilang($angka % 100) : '');
        }
        return (string)$angka;
    }

    /**
     * Format tanggal Indonesia, misal: 29 Agustus 2026
     */
    public static function formatIndonesianDate(string $dateStr): string
    {
        $months = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
        ];
        $time = strtotime($dateStr) ?: time();
        $day = date('j', $time);
        $month = (int)date('n', $time);
        $year = date('Y', $time);
        return $day . ' ' . ($months[$month] ?? '') . ' ' . $year;
    }

    /**
     * Escape XML string untuk OpenXML
     */
    public static function escapeXml(?string $text): string
    {
        if ($text === null) {
            return '';
        }
        return htmlspecialchars($text, ENT_XML1 | ENT_COMPAT, 'UTF-8');
    }

    /**
     * Domain statis resmi untuk tautan rekapitulasi penempatan data publik
     */
    public const PUBLIC_PORTAL_URL = 'https://intern.itpln.ac.id';

    /**
     * Bangun tautan publik rekapitulasi penempatan berdasarkan token otentikasi periode
     */
    public static function buildPublicPlacementUrl(string $token): string
    {
        return self::PUBLIC_PORTAL_URL . '/penempatan.html?token=' . $token;
    }

    /**
     * Dapatkan Base URL aplikasi (Memprioritaskan APP_URL dari .env, dengan fallback ke host request)
     */
    public static function getBaseUrl(): string
    {
        $envUrl = trim((string)($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''));
        if (
            $envUrl !== ''
            && !preg_match('/[\[\]\(\)\s]/', $envUrl)
            && preg_match('/^https?:\/\/.+/i', $envUrl)
            && filter_var($envUrl, FILTER_VALIDATE_URL)
        ) {
            return rtrim($envUrl, '/');
        }

        return self::PUBLIC_PORTAL_URL;
    }

    /**
     * Ambil atau buat konfigurasi default untuk periode tertentu
     */
    public static function getConfig(PDO $pdo, int $periodeId): array
    {
        $stmt = $pdo->prepare("SELECT * FROM konfigurasi_surat WHERE periode_id = ?");
        $stmt->execute([$periodeId]);
        $cfg = $stmt->fetch(PDO::FETCH_ASSOC);

        // Ambil info periode
        $stmtP = $pdo->prepare("SELECT nama, program_1_bulan, program_3_bulan, program_4_bulan, program_5_bulan FROM periode WHERE id = ?");
        $stmtP->execute([$periodeId]);
        $periode = $stmtP->fetch(PDO::FETCH_ASSOC) ?: ['nama' => 'Periode Magang', 'program_1_bulan' => 0, 'program_3_bulan' => 0, 'program_4_bulan' => 0, 'program_5_bulan' => 1];

        $currentYear = (int)date('Y');
        $nextYear = $currentYear + 1;
        $tahunAkademikDefault = $currentYear . '/' . $nextYear;
        
        $progs = [];
        if (!empty($periode['program_1_bulan'])) $progs[] = '1 Bulan';
        if (!empty($periode['program_3_bulan'])) $progs[] = '3 Bulan';
        if (!empty($periode['program_4_bulan'])) $progs[] = '4 Bulan';
        if (!empty($periode['program_5_bulan'])) $progs[] = '5 Bulan';
        $progText = !empty($progs) ? implode(' & ', $progs) : '5 Bulan';

        $token = $cfg['public_token'] ?? null;
        if (empty($token)) {
            $token = bin2hex(random_bytes(16));
        }

        $defaultPublicUrl = self::buildPublicPlacementUrl($token);
        $tglDefault = 'Jakarta, ' . self::formatIndonesianDate(date('Y-m-d'));
        $perihalDefault = "Penyampaian Penempatan Mahasiswa\nMagang " . $progText . " PLN Group Tahun Ajaran " . $tahunAkademikDefault;

        if (!$cfg) {
            // Langsung simpan baris konfigurasi default ke database agar token publik segera terdaftar & valid diakses
            $stmtInsert = $pdo->prepare("
                INSERT INTO konfigurasi_surat (
                    periode_id, public_token, nomor_surat_template, nomor_surat_start,
                    tanggal_surat, tahun_akademik, perihal, jabatan_tujuan, jabatan_penandatangan,
                    nama_penandatangan, tembusan, link_data_publik, updated_at
                ) VALUES (
                    :pid, :token, :tpl, 1,
                    :tgl, :thn, :perihal, :jabatan_tujuan, :jabatan,
                    :nama, :tembusan, :link, NOW()
                )
                ON DUPLICATE KEY UPDATE
                    public_token = COALESCE(konfigurasi_surat.public_token, VALUES(public_token))
            ");
            $stmtInsert->execute([
                ':pid' => $periodeId,
                ':token' => $token,
                ':tpl' => '{nomor}/Srt/1/D0/' . date('m') . '/' . $currentYear,
                ':tgl' => $tglDefault,
                ':thn' => $tahunAkademikDefault,
                ':perihal' => $perihalDefault,
                ':jabatan_tujuan' => 'General Manager',
                ':jabatan' => 'Wakil Rektor III Bidang Kemahasiswaan',
                ':nama' => 'Ir. Purnomo, S.T., M.T.',
                ':tembusan' => "1.  HTD PLN Pusat",
                ':link' => $defaultPublicUrl
            ]);

            return [
                'periode_id' => $periodeId,
                'public_token' => $token,
                'nomor_surat_template' => '{nomor}/Srt/1/D0/' . date('m') . '/' . $currentYear,
                'nomor_surat_start' => 1,
                'tanggal_surat' => $tglDefault,
                'perihal' => $perihalDefault,
                'jabatan_tujuan' => 'General Manager',
                'tahun_akademik' => $tahunAkademikDefault,
                'program_text' => $progText,
                'jabatan_penandatangan' => 'Wakil Rektor III Bidang Kemahasiswaan',
                'nama_penandatangan' => 'Ir. Purnomo, S.T., M.T.',
                'tembusan' => "1.  HTD PLN Pusat",
                'link_data_publik' => $defaultPublicUrl,
                'is_default' => true
            ];
        }

        if (empty($cfg['public_token'])) {
            $pdo->prepare("UPDATE konfigurasi_surat SET public_token = :token WHERE periode_id = :pid")->execute([':token' => $token, ':pid' => $periodeId]);
            $cfg['public_token'] = $token;
        }

        if (!array_key_exists('jabatan_tujuan', $cfg) || $cfg['jabatan_tujuan'] === null) {
            $cfg['jabatan_tujuan'] = 'General Manager';
        }

        // Tautan data publik selalu menggunakan domain statis https://intern.itpln.ac.id
        $cfg['link_data_publik'] = self::buildPublicPlacementUrl($token);

        $cfg['public_token'] = $token;
        $cfg['program_text'] = $progText;
        $cfg['is_default'] = false;
        return $cfg;
    }

    /**
     * Cari periode dan konfigurasi berdasarkan token publik yang valid (1 token permanen per periode)
     */
    public static function getPeriodeByToken(PDO $pdo, string $token): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        $sql = "
            SELECT 
                p.id,
                p.nama,
                p.status,
                p.program_1_bulan,
                p.program_3_bulan,
                p.program_4_bulan,
                p.program_5_bulan,
                p.pengumuman_dibuka,
                ks.public_token,
                ks.tahun_akademik,
                ks.perihal,
                ks.tanggal_surat
            FROM konfigurasi_surat ks
            JOIN periode p ON ks.periode_id = p.id
            WHERE ks.public_token = :token
            LIMIT 1
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':token' => $token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Simpan / update konfigurasi surat ke database
     */
    public static function saveConfig(PDO $pdo, int $periodeId, array $data): bool
    {
        $token = !empty($data['public_token']) ? trim((string)$data['public_token']) : null;
        if (empty($token)) {
            $stmtToken = $pdo->prepare("SELECT public_token FROM konfigurasi_surat WHERE periode_id = ?");
            $stmtToken->execute([$periodeId]);
            $existingToken = $stmtToken->fetchColumn();
            $token = !empty($existingToken) ? $existingToken : bin2hex(random_bytes(16));
        }

        // Tautan data publik selalu menggunakan domain statis https://intern.itpln.ac.id
        $linkDataPublik = self::buildPublicPlacementUrl($token);

        $sql = "
            INSERT INTO konfigurasi_surat (
                periode_id,
                public_token,
                nomor_surat_template,
                nomor_surat_start,
                tanggal_surat,
                perihal,
                jabatan_tujuan,
                tahun_akademik,
                jabatan_penandatangan,
                nama_penandatangan,
                tembusan,
                link_data_publik,
                updated_at
            ) VALUES (
                :periode_id,
                :public_token,
                :nomor_surat_template,
                :nomor_surat_start,
                :tanggal_surat,
                :perihal,
                :jabatan_tujuan,
                :tahun_akademik,
                :jabatan_penandatangan,
                :nama_penandatangan,
                :tembusan,
                :link_data_publik,
                NOW()
            )
            ON DUPLICATE KEY UPDATE
                public_token = COALESCE(VALUES(public_token), public_token),
                nomor_surat_template = VALUES(nomor_surat_template),
                nomor_surat_start = VALUES(nomor_surat_start),
                tanggal_surat = VALUES(tanggal_surat),
                perihal = VALUES(perihal),
                jabatan_tujuan = VALUES(jabatan_tujuan),
                tahun_akademik = VALUES(tahun_akademik),
                jabatan_penandatangan = VALUES(jabatan_penandatangan),
                nama_penandatangan = VALUES(nama_penandatangan),
                tembusan = VALUES(tembusan),
                link_data_publik = VALUES(link_data_publik),
                updated_at = NOW()
        ";

        $stmt = $pdo->prepare($sql);
        $jabatanTujuan = array_key_exists('jabatan_tujuan', $data)
            ? trim((string)$data['jabatan_tujuan'])
            : 'General Manager';

        return $stmt->execute([
            ':periode_id' => $periodeId,
            ':public_token' => $token,
            ':nomor_surat_template' => isset($data['nomor_surat_template']) ? rtrim((string)$data['nomor_surat_template'], "\r\n") : '',
            ':nomor_surat_start' => !empty($data['nomor_surat_start']) ? (int)$data['nomor_surat_start'] : 1,
            ':tanggal_surat' => $data['tanggal_surat'] ?? null,
            ':perihal' => $data['perihal'] ?? null,
            ':jabatan_tujuan' => $jabatanTujuan,
            ':tahun_akademik' => $data['tahun_akademik'] ?? null,
            ':jabatan_penandatangan' => $data['jabatan_penandatangan'] ?? null,
            ':nama_penandatangan' => $data['nama_penandatangan'] ?? null,
            ':tembusan' => $data['tembusan'] ?? null,
            ':link_data_publik' => $linkDataPublik,
        ]);
    }

    /**
     * Muat seluruh peta entitas_perusahaan dalam satu query ringan untuk resolusi hierarki PLN Group
     */
    public static function loadEntitasMap(PDO $pdo): array
    {
        $stmt = $pdo->query("SELECT id, tipe, parent_id, nama, singkatan, alamat FROM entitas_perusahaan");
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int)$row['id'];
            $map[$id] = [
                'id' => $id,
                'tipe' => (string)($row['tipe'] ?? ''),
                'parent_id' => ($row['parent_id'] !== null && $row['parent_id'] !== '') ? (int)$row['parent_id'] : null,
                'nama' => (string)($row['nama'] ?? ''),
                'singkatan' => (string)($row['singkatan'] ?? ''),
                'alamat' => (string)($row['alamat'] ?? ''),
            ];
        }
        return $map;
    }

    /**
     * Temukan entitas kanonik Holding PT PLN (Persero) / PLN Pusat
     */
    public static function findCanonicalPlnHolding(array $entitasMap): ?array
    {
        foreach ($entitasMap as $entity) {
            if (($entity['tipe'] ?? '') !== 'holding') {
                continue;
            }
            $singkatan = trim((string)($entity['singkatan'] ?? ''));
            $nama = trim((string)($entity['nama'] ?? ''));
            if (strcasecmp($singkatan, 'PLN Pusat') === 0 || strcasecmp($nama, 'PT PLN (Persero)') === 0) {
                return $entity;
            }
        }

        if (isset($entitasMap[1]) && ($entitasMap[1]['tipe'] ?? '') === 'holding') {
            return $entitasMap[1];
        }

        foreach ($entitasMap as $entity) {
            if (($entity['tipe'] ?? '') === 'holding' && preg_match('/^(PT\s+)?PLN\s*\(Persero\)/i', trim((string)($entity['nama'] ?? '')))) {
                return $entity;
            }
        }

        return null;
    }

    /**
     * Tentukan apakah sebuah entitas bertipe 'holding' merupakan bagian dari Holding PT PLN (Persero)
     * (termasuk 5 Pusat: Pusdiklat, Pusertif, Pusharlis, Puslitbang, Pusmanpro, serta UIK/UID/UIW/UIP/UIT/UP3B
     * yang di database ber-tipe 'holding' dengan parent_id NULL)
     */
    public static function isPlnHoldingEntity(array $entity, ?array $canonicalPlnHolding = null): bool
    {
        if (($entity['tipe'] ?? '') !== 'holding') {
            return false;
        }
        if ($canonicalPlnHolding !== null && (int)$entity['id'] === (int)$canonicalPlnHolding['id']) {
            return true;
        }

        $nama = trim((string)($entity['nama'] ?? ''));
        $singkatan = strtoupper(trim((string)($entity['singkatan'] ?? '')));

        $plnHoldingPattern = '/^(?:(?:PT\s+)?PLN(?:\b|\s)|UIK\b|UID\b|UIW\b|UIP\b|UIT\b|UIP2B\b|UIP3B\b|UP3B\b|UNIT\s+INDUK\b|PUSDIKLAT\b|PUSERTIF\b|PUSHARLIS\b|PUSMANPRO\b|PUSLITBANG\b)/i';

        if ($nama !== '' && preg_match($plnHoldingPattern, $nama)) {
            return true;
        }

        if ($singkatan !== '' && preg_match($plnHoldingPattern, $singkatan)) {
            return true;
        }

        return false;
    }

    /**
     * Metadata kategori dan urutan tampil berdasarkan Struktur PLN Group
     */
    public static function getCategoryMeta(string $tipe, bool $isPlnGroup = true): array
    {
        if ($tipe === 'holding') {
            return $isPlnGroup
                ? ['label' => 'Holding', 'rank' => 1]
                : ['label' => 'Mitra Lainnya', 'rank' => 4];
        }
        if ($tipe === 'subholding') {
            return ['label' => 'Sub Holding', 'rank' => 2];
        }
        if ($tipe === 'anak_perusahaan') {
            return ['label' => 'Anak Perusahaan', 'rank' => 3];
        }
        return ['label' => 'Unit', 'rank' => 4];
    }

    /**
     * Petakan sebuah entitas penempatan ke:
     * 1) target: Entitas penerima surat (PT PLN Persero, Subholding, atau Anak Perusahaan langsung)
     * 2) lampiran_group: Grup sub-tabel Unit Induk / Divisi di dalam lampiran surat
     */
    public static function resolvePlacementHierarchy(int $entitasId, array $entitasMap, ?array $canonicalPlnHolding = null): ?array
    {
        if (!isset($entitasMap[$entitasId])) {
            return null;
        }

        if ($canonicalPlnHolding === null) {
            $canonicalPlnHolding = self::findCanonicalPlnHolding($entitasMap);
        }

        // Telusuri parent_id ke atas sampai root dengan proteksi cycle
        $chainLeafToRoot = [];
        $visited = [];
        $cursorId = $entitasId;

        while ($cursorId !== null && isset($entitasMap[$cursorId]) && !isset($visited[$cursorId])) {
            $visited[$cursorId] = true;
            $node = $entitasMap[$cursorId];
            $chainLeafToRoot[] = $node;
            $parentId = $node['parent_id'] ?? null;
            $cursorId = ($parentId !== null && $parentId !== '' && isset($entitasMap[(int)$parentId]))
                ? (int)$parentId
                : null;
        }

        $chainFromRoot = array_reverse($chainLeafToRoot);

        // 1. Cek apakah ada node subholding di dalam chain (menang atas anak_perusahaan seperti NPC di bawah Nusantara Power)
        $subholdingIdx = null;
        $anakPerusahaanIdx = null;
        foreach ($chainFromRoot as $idx => $node) {
            if ($node['tipe'] === 'subholding' && $subholdingIdx === null) {
                $subholdingIdx = $idx;
                break;
            }
            if ($node['tipe'] === 'anak_perusahaan' && $anakPerusahaanIdx === null) {
                $anakPerusahaanIdx = $idx;
            }
        }

        $isPlnGroup = true;
        $isDirectTarget = false;

        if ($subholdingIdx !== null) {
            $target = $chainFromRoot[$subholdingIdx];
            if (isset($chainFromRoot[$subholdingIdx + 1])) {
                $lampiranGroup = $chainFromRoot[$subholdingIdx + 1];
            } else {
                $lampiranGroup = $target;
                $isDirectTarget = true;
            }
        } elseif ($anakPerusahaanIdx !== null) {
            $target = $chainFromRoot[$anakPerusahaanIdx];
            if (isset($chainFromRoot[$anakPerusahaanIdx + 1])) {
                $lampiranGroup = $chainFromRoot[$anakPerusahaanIdx + 1];
            } else {
                $lampiranGroup = $target;
                $isDirectTarget = true;
            }
        } else {
            $root = $chainFromRoot[0];
            $isPlnHolding = ($root['tipe'] === 'holding') && self::isPlnHoldingEntity($root, $canonicalPlnHolding);

            if ($isPlnHolding && $canonicalPlnHolding !== null) {
                $target = $canonicalPlnHolding;
                if ((int)$root['id'] !== (int)$canonicalPlnHolding['id']) {
                    // 5 Pusat (Pusdiklat, Pusertif, Pusharlis, Puslitbang, Pusmanpro) dan turunannya
                    $lampiranGroup = $root;
                } elseif (isset($chainFromRoot[1])) {
                    // Unit Induk (UID, UIW, UIP, UIT, UIP2B, UIP3B, UIK Dwipantara) dan turunannya
                    $lampiranGroup = $chainFromRoot[1];
                } else {
                    // Penempatan langsung di PT PLN (Persero) Kantor Pusat
                    $lampiranGroup = $canonicalPlnHolding;
                    $isDirectTarget = true;
                }
            } else {
                $isPlnGroup = false;
                $target = $root;
                if (isset($chainFromRoot[1])) {
                    $lampiranGroup = $chainFromRoot[1];
                } else {
                    $lampiranGroup = $root;
                    $isDirectTarget = true;
                }
            }
        }

        $meta = self::getCategoryMeta((string)$target['tipe'], $isPlnGroup);

        return [
            'target' => [
                'id' => (int)$target['id'],
                'tipe' => (string)$target['tipe'],
                'nama' => (string)$target['nama'],
                'singkatan' => (string)($target['singkatan'] ?? ''),
                'alamat' => (string)($target['alamat'] ?? ''),
                'kategori_label' => $meta['label'],
                'sort_rank' => $meta['rank'],
            ],
            'lampiran_group' => [
                'id' => (int)$lampiranGroup['id'],
                'nama' => (string)$lampiranGroup['nama'],
                'singkatan' => (string)($lampiranGroup['singkatan'] ?? ''),
                'is_direct_target' => $isDirectTarget,
            ],
        ];
    }

    /**
     * Ambil daftar tujuan surat gabungan (Holding PLN Pusat, Sub Holding, Anak Perusahaan)
     * yang memiliki mahasiswa diterima pada periode ini beserta rekap prodi dan cakupan unit
     */
    public static function getUnitsSummary(PDO $pdo, int $periodeId): array
    {
        $entitasMap = self::loadEntitasMap($pdo);
        $canonicalPlnHolding = self::findCanonicalPlnHolding($entitasMap);

        $sql = "
            SELECT
                p.id AS pendaftaran_id,
                upp.entitas_id,
                e.nama AS lokasi_nama,
                COALESCE(j.nama_jurusan, 'Program Studi Lain') AS prodi
            FROM pendaftaran p
            JOIN mahasiswa m ON p.mahasiswa_id = m.id
            LEFT JOIN jurusan j ON m.jurusan_id = j.id
            JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
            JOIN entitas_perusahaan e ON upp.entitas_id = e.id
            WHERE p.periode_id = :pid AND p.status IN ('diterima', 'dipindahkan')
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':pid' => $periodeId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $grouped = [];

        foreach ($rows as $row) {
            $entitasId = (int)$row['entitas_id'];
            $resolved = self::resolvePlacementHierarchy($entitasId, $entitasMap, $canonicalPlnHolding);
            if ($resolved === null) {
                continue;
            }

            $target = $resolved['target'];
            $lampiranGroup = $resolved['lampiran_group'];
            $targetId = $target['id'];
            $groupId = $lampiranGroup['id'];
            $prodi = (string)$row['prodi'];
            $lokasiNama = (string)$row['lokasi_nama'];

            if (!isset($grouped[$targetId])) {
                $grouped[$targetId] = [
                    'unit_id' => $targetId,
                    'unit_nama' => $target['nama'],
                    'unit_singkatan' => $target['singkatan'],
                    'unit_alamat' => $target['alamat'],
                    'target_tipe' => $target['tipe'],
                    'kategori_label' => $target['kategori_label'],
                    'sort_rank' => $target['sort_rank'],
                    'total_mahasiswa' => 0,
                    'prodi_map' => [],
                    'lokasi_map' => [],
                    'sub_groups' => [],
                ];
            }

            $grouped[$targetId]['total_mahasiswa']++;
            $grouped[$targetId]['prodi_map'][$prodi] = ($grouped[$targetId]['prodi_map'][$prodi] ?? 0) + 1;
            $grouped[$targetId]['lokasi_map'][$entitasId] = $lokasiNama;

            if (!isset($grouped[$targetId]['sub_groups'][$groupId])) {
                $grouped[$targetId]['sub_groups'][$groupId] = [
                    'id' => $groupId,
                    'nama' => $lampiranGroup['nama'],
                    'singkatan' => $lampiranGroup['singkatan'],
                    'is_direct_target' => $lampiranGroup['is_direct_target'],
                    'jumlah_mahasiswa' => 0,
                    'lokasi_map' => [],
                ];
            }

            $grouped[$targetId]['sub_groups'][$groupId]['jumlah_mahasiswa']++;
            $grouped[$targetId]['sub_groups'][$groupId]['lokasi_map'][$entitasId] = $lokasiNama;
        }

        $units = [];
        foreach ($grouped as $item) {
            $prodiBreakdown = [];
            foreach ($item['prodi_map'] as $prodiName => $jumlah) {
                $prodiBreakdown[] = [
                    'prodi' => $prodiName,
                    'jumlah' => $jumlah,
                ];
            }
            usort($prodiBreakdown, static function (array $a, array $b): int {
                if ($b['jumlah'] !== $a['jumlah']) {
                    return $b['jumlah'] <=> $a['jumlah'];
                }
                return strcasecmp($a['prodi'], $b['prodi']);
            });

            $cakupanUnit = [];
            foreach ($item['sub_groups'] as $sg) {
                $lokasiList = array_values($sg['lokasi_map']);
                sort($lokasiList, SORT_NATURAL | SORT_FLAG_CASE);
                $cakupanUnit[] = [
                    'id' => $sg['id'],
                    'nama' => $sg['nama'],
                    'singkatan' => $sg['singkatan'],
                    'is_direct_target' => $sg['is_direct_target'],
                    'jumlah_mahasiswa' => $sg['jumlah_mahasiswa'],
                    'jumlah_lokasi' => count($lokasiList),
                    'lokasi_list' => $lokasiList,
                ];
            }
            usort($cakupanUnit, static function (array $a, array $b): int {
                if ($a['is_direct_target'] !== $b['is_direct_target']) {
                    return $a['is_direct_target'] ? -1 : 1;
                }
                return strcasecmp($a['nama'], $b['nama']);
            });

            $units[] = [
                'unit_id' => $item['unit_id'],
                'unit_nama' => $item['unit_nama'],
                'unit_singkatan' => $item['unit_singkatan'],
                'unit_alamat' => $item['unit_alamat'],
                'target_tipe' => $item['target_tipe'],
                'kategori_label' => $item['kategori_label'],
                'sort_rank' => $item['sort_rank'],
                'total_mahasiswa' => $item['total_mahasiswa'],
                'total_prodi' => count($prodiBreakdown),
                'total_sub_unit' => count($cakupanUnit),
                'total_lokasi' => count($item['lokasi_map']),
                'prodi_breakdown' => $prodiBreakdown,
                'cakupan_unit' => $cakupanUnit,
            ];
        }

        usort($units, static function (array $a, array $b): int {
            if ($a['sort_rank'] !== $b['sort_rank']) {
                return $a['sort_rank'] <=> $b['sort_rank'];
            }
            return strcasecmp($a['unit_nama'], $b['unit_nama']);
        });

        return $units;
    }

    /**
     * Ambil daftar detail mahasiswa diterima untuk satu entitas target surat gabungan
     * beserta metadata grup sub-tabel Unit Induk untuk lampiran DOCX
     */
    public static function getStudentsForUnit(PDO $pdo, int $periodeId, int $targetEntitasId): array
    {
        $entitasMap = self::loadEntitasMap($pdo);
        $canonicalPlnHolding = self::findCanonicalPlnHolding($entitasMap);

        $sql = "
            SELECT 
                p.id AS pendaftaran_id,
                upp.entitas_id,
                m.nim,
                p.nama_snapshot AS nama,
                p.jenis_kelamin,
                p.no_hp,
                CONCAT_WS(', ', p.alamat, CONCAT('RT ', p.rt, '/RW ', p.rw), p.kelurahan, p.kecamatan, p.kota_kabupaten, p.provinsi) AS alamat_domisili,
                p.ipk,
                p.jumlah_sks,
                COALESCE(GROUP_CONCAT(DISTINCT pem.nama SEPARATOR ', '), '-') AS peminatan,
                COALESCE(j.nama_jurusan, 'Program Studi Lain') AS prodi,
                e.nama AS lokasi_magang,
                p.program
            FROM pendaftaran p
            JOIN mahasiswa m ON p.mahasiswa_id = m.id
            LEFT JOIN jurusan j ON m.jurusan_id = j.id
            JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
            JOIN entitas_perusahaan e ON upp.entitas_id = e.id
            LEFT JOIN pendaftaran_peminatan pp ON p.id = pp.pendaftaran_id
            LEFT JOIN peminatan pem ON pp.peminatan_id = pem.id
            WHERE p.periode_id = :pid AND p.status IN ('diterima', 'dipindahkan')
            GROUP BY p.id, upp.entitas_id, m.nim, p.nama_snapshot, p.jenis_kelamin, p.no_hp, p.alamat, p.rt, p.rw, p.kelurahan, p.kecamatan, p.kota_kabupaten, p.provinsi, p.ipk, p.jumlah_sks, j.nama_jurusan, e.nama, p.program
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':pid' => $periodeId]);
        $allRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $students = [];
        foreach ($allRows as $row) {
            $resolved = self::resolvePlacementHierarchy((int)$row['entitas_id'], $entitasMap, $canonicalPlnHolding);
            if ($resolved === null || $resolved['target']['id'] !== $targetEntitasId) {
                continue;
            }
            $row['lampiran_group_id'] = $resolved['lampiran_group']['id'];
            $row['lampiran_group_nama'] = $resolved['lampiran_group']['nama'];
            $row['lampiran_group_is_direct'] = $resolved['lampiran_group']['is_direct_target'];
            $students[] = $row;
        }

        usort($students, static function (array $a, array $b): int {
            if ($a['lampiran_group_is_direct'] !== $b['lampiran_group_is_direct']) {
                return $a['lampiran_group_is_direct'] ? -1 : 1;
            }
            $cmpGroup = strcasecmp((string)$a['lampiran_group_nama'], (string)$b['lampiran_group_nama']);
            if ($cmpGroup !== 0) {
                return $cmpGroup;
            }
            $cmpLokasi = strcasecmp((string)$a['lokasi_magang'], (string)$b['lokasi_magang']);
            if ($cmpLokasi !== 0) {
                return $cmpLokasi;
            }
            $cmpProdi = strcasecmp((string)$a['prodi'], (string)$b['prodi']);
            if ($cmpProdi !== 0) {
                return $cmpProdi;
            }
            return strcasecmp((string)$a['nama'], (string)$b['nama']);
        });

        return $students;
    }

    /**
     * Format nomor surat dengan increment sequence
     */
    public static function formatNomorSurat(string $template, int $number): string
    {
        if (trim($template) === '') {
            return '';
        }
        $formattedNum = str_pad((string)$number, 3, '0', STR_PAD_LEFT);
        if (str_contains($template, '{nomor}')) {
            return str_replace('{nomor}', $formattedNum, $template);
        }
        if (str_contains($template, '{00x}')) {
            return str_replace('{00x}', $formattedNum, $template);
        }
        if (str_contains($template, '{no}')) {
            return str_replace('{no}', (string)$number, $template);
        }
        // Template tanpa placeholder nomor urut (misal: "      /Srt/1/D0/09/2026"),
        // biarkan apa adanya tanpa memaksa nomor urut di depannya.
        return $template;
    }

    /**
     * Format Judul Lampiran agar DI PLN tidak turun ke baris baru dan tidak dobel PLN/PT
     */
    public static function formatLampiranTitle(string $unitNama): array
    {
        $cleanUnit = trim($unitNama);

        // Jika unit diawali dengan "PLN " (misal: "PLN Unit Induk Distribusi Jawa Barat")
        if (preg_match('/^PLN\s+(.+)$/i', $cleanUnit, $m)) {
            $line1 = "DAFTAR NAMA MAHASISWA MAGANG MBKM PLN GROUP DI PLN";
            $line2 = strtoupper($m[1]);
        } elseif (preg_match('/^PT\s+/i', $cleanUnit)) {
            // Mencakup "PT PLN (Persero)", "PT PLN Indonesia Power", "PT Haleyora Power", "PT Energi Manajemen Indonesia", dll.
            $line1 = "DAFTAR NAMA MAHASISWA MAGANG MBKM PLN GROUP DI";
            $line2 = strtoupper($cleanUnit);
        } else {
            $line1 = "DAFTAR NAMA MAHASISWA MAGANG MBKM PLN GROUP DI PLN";
            $line2 = strtoupper($cleanUnit);
        }

        return [$line1, $line2];
    }

    /**
     * Render Tabel Header Surat 4-Kolom Flat (Nomor | : | Nilai | Tanggal & Kepada Yth.)
     * Menggunakan tabel datar standar OpenXML agar 100% valid dan tidak memicu pesan error unreadable content di MS Word.
     */
    public static function buildHeaderTableXml(
        string $nomorSurat,
        string $tanggalSurat,
        string $perihal,
        string $unitNama,
        string $unitAlamat,
        string $jabatanTujuan = 'General Manager'
    ): string {
        $perihalLines = explode("\n", str_replace("\r", "", $perihal));
        $perihalXml = '';
        foreach ($perihalLines as $pIdx => $pLine) {
            $pLine = trim($pLine);
            if ($pLine !== '') {
                $perihalXml .= ($pIdx > 0 ? '<w:br/>' : '') . self::escapeXml($pLine);
            }
        }

        $cleanUnit = preg_replace('/^General Manager\s+/i', '', trim($unitNama));
        $cleanJabatanTujuan = trim($jabatanTujuan);
        $jabatanTujuanXml = $cleanJabatanTujuan !== ''
            ? '<w:p><w:pPr><w:jc w:val="left"/><w:spacing w:line="240" w:lineRule="auto"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="22"/></w:rPr><w:t>' . self::escapeXml($cleanJabatanTujuan) . '</w:t></w:r></w:p>'
            : '';

        $xml = '<w:tbl xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
          <w:tblPr>
            <w:tblW w:w="9775" w:type="dxa"/>
            <w:jc w:val="center"/>
            <w:tblBorders>
              <w:top w:val="none"/>
              <w:left w:val="none"/>
              <w:bottom w:val="none"/>
              <w:right w:val="none"/>
              <w:insideH w:val="none"/>
              <w:insideV w:val="none"/>
            </w:tblBorders>
            <w:tblCellMar>
              <w:top w:w="0" w:type="dxa"/>
              <w:left w:w="0" w:type="dxa"/>
              <w:bottom w:w="40" w:type="dxa"/>
              <w:right w:w="0" w:type="dxa"/>
            </w:tblCellMar>
          </w:tblPr>
          <w:tblGrid>
            <w:gridCol w:w="1250"/>
            <w:gridCol w:w="180"/>
            <w:gridCol w:w="3870"/>
            <w:gridCol w:w="4475"/>
          </w:tblGrid>
          <!-- Row 1: Nomor & Tanggal Surat -->
          <w:tr>
            <w:tc>
              <w:tcPr><w:tcW w:w="1250" w:type="dxa"/><w:vAlign w:val="top"/></w:tcPr>
              <w:p><w:pPr><w:spacing w:line="240" w:lineRule="auto"/></w:pPr><w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>Nomor</w:t></w:r></w:p>
            </w:tc>
            <w:tc>
              <w:tcPr><w:tcW w:w="180" w:type="dxa"/><w:vAlign w:val="top"/></w:tcPr>
              <w:p><w:pPr><w:spacing w:line="240" w:lineRule="auto"/></w:pPr><w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>:</w:t></w:r></w:p>
            </w:tc>
            <w:tc>
              <w:tcPr><w:tcW w:w="3870" w:type="dxa"/><w:vAlign w:val="top"/></w:tcPr>
              <w:p><w:pPr><w:spacing w:line="240" w:lineRule="auto"/></w:pPr><w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t xml:space="preserve">' . self::escapeXml($nomorSurat) . '</w:t></w:r></w:p>
            </w:tc>
            <w:tc>
              <w:tcPr><w:tcW w:w="4475" w:type="dxa"/><w:vAlign w:val="top"/></w:tcPr>
              <w:p><w:pPr><w:jc w:val="left"/><w:spacing w:line="240" w:lineRule="auto"/></w:pPr><w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>' . self::escapeXml($tanggalSurat) . '</w:t></w:r></w:p>
            </w:tc>
          </w:tr>
          <!-- Row 2: Lampiran & Kepada Yth. -->
          <w:tr>
            <w:tc>
              <w:tcPr><w:tcW w:w="1250" w:type="dxa"/><w:vAlign w:val="top"/></w:tcPr>
              <w:p><w:pPr><w:spacing w:line="240" w:lineRule="auto"/></w:pPr><w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>Lampiran</w:t></w:r></w:p>
            </w:tc>
            <w:tc>
              <w:tcPr><w:tcW w:w="180" w:type="dxa"/><w:vAlign w:val="top"/></w:tcPr>
              <w:p><w:pPr><w:spacing w:line="240" w:lineRule="auto"/></w:pPr><w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>:</w:t></w:r></w:p>
            </w:tc>
            <w:tc>
              <w:tcPr><w:tcW w:w="3870" w:type="dxa"/><w:vAlign w:val="top"/></w:tcPr>
              <w:p><w:pPr><w:spacing w:line="240" w:lineRule="auto"/></w:pPr><w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>1 (Satu) Set</w:t></w:r></w:p>
            </w:tc>
            <w:tc>
              <w:tcPr><w:tcW w:w="4475" w:type="dxa"/><w:vAlign w:val="top"/></w:tcPr>
              <w:p><w:pPr><w:jc w:val="left"/><w:spacing w:line="240" w:lineRule="auto" w:before="60"/></w:pPr><w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>Kepada Yth.</w:t></w:r></w:p>
            </w:tc>
          </w:tr>
          <!-- Row 3: Perihal & Tujuan Surat + Alamat -->
          <w:tr>
            <w:tc>
              <w:tcPr><w:tcW w:w="1250" w:type="dxa"/><w:vAlign w:val="top"/></w:tcPr>
              <w:p><w:pPr><w:spacing w:line="240" w:lineRule="auto"/></w:pPr><w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>Perihal</w:t></w:r></w:p>
            </w:tc>
            <w:tc>
              <w:tcPr><w:tcW w:w="180" w:type="dxa"/><w:vAlign w:val="top"/></w:tcPr>
              <w:p><w:pPr><w:spacing w:line="240" w:lineRule="auto"/></w:pPr><w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>:</w:t></w:r></w:p>
            </w:tc>
            <w:tc>
              <w:tcPr><w:tcW w:w="3870" w:type="dxa"/><w:vAlign w:val="top"/></w:tcPr>
              <w:p><w:pPr><w:spacing w:line="240" w:lineRule="auto"/></w:pPr><w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>' . $perihalXml . '</w:t></w:r></w:p>
            </w:tc>
            <w:tc>
              <w:tcPr><w:tcW w:w="4475" w:type="dxa"/><w:vAlign w:val="top"/></w:tcPr>
              ' . $jabatanTujuanXml . '
              <w:p><w:pPr><w:jc w:val="left"/><w:spacing w:line="240" w:lineRule="auto"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="22"/></w:rPr><w:t>' . self::escapeXml($cleanUnit) . '</w:t></w:r></w:p>
              <w:p><w:pPr><w:jc w:val="left"/><w:spacing w:line="240" w:lineRule="auto"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="22"/></w:rPr><w:t>' . self::escapeXml($unitAlamat) . '</w:t></w:r></w:p>
            </w:tc>
          </w:tr>
        </w:tbl>';

        return $xml;
    }

    /**
     * Render Tabel Ringkasan Prodi (OpenXML)
     */
    public static function buildProdiTableXml(array $prodiCounts, int $totalMahasiswa): string
    {
        $xml = '<w:tbl xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
          <w:tblPr>
            <w:tblW w:w="7229" w:type="dxa"/>
            <w:jc w:val="left"/>
            <w:tblInd w:w="1735" w:type="dxa"/>
            <w:tblBorders>
              <w:top w:val="single" w:sz="6" w:space="0" w:color="000000"/>
              <w:left w:val="single" w:sz="6" w:space="0" w:color="000000"/>
              <w:bottom w:val="single" w:sz="6" w:space="0" w:color="000000"/>
              <w:right w:val="single" w:sz="6" w:space="0" w:color="000000"/>
              <w:insideH w:val="single" w:sz="4" w:space="0" w:color="000000"/>
              <w:insideV w:val="single" w:sz="4" w:space="0" w:color="000000"/>
            </w:tblBorders>
            <w:tblLayout w:type="fixed"/>
          </w:tblPr>
          <w:tblGrid>
            <w:gridCol w:w="4800"/>
            <w:gridCol w:w="2429"/>
          </w:tblGrid>
          <w:tr>
            <w:trPr><w:trHeight w:val="320" w:hRule="atLeast"/></w:trPr>
            <w:tc>
              <w:tcPr>
                <w:tcW w:w="4800" w:type="dxa"/>
                <w:shd w:val="clear" w:color="auto" w:fill="F2F2F2"/>
                <w:vAlign w:val="center"/>
              </w:tcPr>
              <w:p>
                <w:pPr><w:jc w:val="center"/><w:rPr><w:b/><w:sz w:val="22"/></w:rPr></w:pPr>
                <w:r><w:rPr><w:b/><w:sz w:val="22"/></w:rPr><w:t>Prodi</w:t></w:r>
              </w:p>
            </w:tc>
            <w:tc>
              <w:tcPr>
                <w:tcW w:w="2429" w:type="dxa"/>
                <w:shd w:val="clear" w:color="auto" w:fill="F2F2F2"/>
                <w:vAlign w:val="center"/>
              </w:tcPr>
              <w:p>
                <w:pPr><w:jc w:val="center"/><w:rPr><w:b/><w:sz w:val="22"/></w:rPr></w:pPr>
                <w:r><w:rPr><w:b/><w:sz w:val="22"/></w:rPr><w:t>Jumlah</w:t></w:r>
              </w:p>
            </w:tc>
          </w:tr>';

        foreach ($prodiCounts as $row) {
            $prodiName = self::escapeXml($row['prodi']);
            $count = (int)$row['jumlah'];
            $xml .= '
          <w:tr>
            <w:trPr><w:trHeight w:val="300" w:hRule="atLeast"/></w:trPr>
            <w:tc>
              <w:tcPr><w:tcW w:w="4800" w:type="dxa"/><w:vAlign w:val="center"/></w:tcPr>
              <w:p>
                <w:pPr><w:ind w:left="120"/><w:jc w:val="left"/><w:rPr><w:sz w:val="22"/></w:rPr></w:pPr>
                <w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>' . $prodiName . '</w:t></w:r>
              </w:p>
            </w:tc>
            <w:tc>
              <w:tcPr><w:tcW w:w="2429" w:type="dxa"/><w:vAlign w:val="center"/></w:tcPr>
              <w:p>
                <w:pPr><w:jc w:val="center"/><w:rPr><w:sz w:val="22"/></w:rPr></w:pPr>
                <w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>' . $count . '</w:t></w:r>
              </w:p>
            </w:tc>
          </w:tr>';
        }

        // Total Row
        $xml .= '
          <w:tr>
            <w:trPr><w:trHeight w:val="320" w:hRule="atLeast"/></w:trPr>
            <w:tc>
              <w:tcPr><w:tcW w:w="4800" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="F9F9F9"/><w:vAlign w:val="center"/></w:tcPr>
              <w:p>
                <w:pPr><w:ind w:left="120"/><w:jc w:val="left"/><w:rPr><w:b/><w:sz w:val="22"/></w:rPr></w:pPr>
                <w:r><w:rPr><w:b/><w:sz w:val="22"/></w:rPr><w:t>Total</w:t></w:r>
              </w:p>
            </w:tc>
            <w:tc>
              <w:tcPr><w:tcW w:w="2429" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="F9F9F9"/><w:vAlign w:val="center"/></w:tcPr>
              <w:p>
                <w:pPr><w:jc w:val="center"/><w:rPr><w:b/><w:sz w:val="22"/></w:rPr></w:pPr>
                <w:r><w:rPr><w:b/><w:sz w:val="22"/></w:rPr><w:t>' . $totalMahasiswa . '</w:t></w:r>
              </w:p>
            </w:tc>
          </w:tr>
        </w:tbl>';

        return $xml;
    }

    /**
     * Render Tabel Lampiran Mahasiswa (OpenXML Landscape)
     */
    public static function buildLampiranTableXml(array $students): string
    {
        $cols = [
            ['title' => 'No', 'w' => 550, 'align' => 'center'],
            ['title' => 'NIM', 'w' => 1200, 'align' => 'center'],
            ['title' => 'Nama Mahasiswa', 'w' => 2200, 'align' => 'left'],
            ['title' => 'L/P', 'w' => 550, 'align' => 'center'],
            ['title' => 'No. HP', 'w' => 1400, 'align' => 'center'],
            ['title' => 'Alamat Domisili', 'w' => 2500, 'align' => 'left'],
            ['title' => 'IPK', 'w' => 700, 'align' => 'center'],
            ['title' => 'SKS', 'w' => 600, 'align' => 'center'],
            ['title' => 'Peminatan', 'w' => 2000, 'align' => 'left'],
            ['title' => 'Lokasi Magang', 'w' => 2740, 'align' => 'left'],
        ];

        $totalW = array_sum(array_column($cols, 'w'));

        $xml = '<w:tbl xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
          <w:tblPr>
            <w:tblW w:w="' . $totalW . '" w:type="dxa"/>
            <w:jc w:val="center"/>
            <w:tblBorders>
              <w:top w:val="single" w:sz="6" w:space="0" w:color="000000"/>
              <w:left w:val="single" w:sz="6" w:space="0" w:color="000000"/>
              <w:bottom w:val="single" w:sz="6" w:space="0" w:color="000000"/>
              <w:right w:val="single" w:sz="6" w:space="0" w:color="000000"/>
              <w:insideH w:val="single" w:sz="4" w:space="0" w:color="000000"/>
              <w:insideV w:val="single" w:sz="4" w:space="0" w:color="000000"/>
            </w:tblBorders>
            <w:tblLayout w:type="fixed"/>
          </w:tblPr>
          <w:tblGrid>';
        foreach ($cols as $c) {
            $xml .= '<w:gridCol w:w="' . $c['w'] . '"/>';
        }
        $xml .= '</w:tblGrid>
          <w:tr>
            <w:trPr><w:trHeight w:val="380" w:hRule="atLeast"/><w:tblHeader/></w:trPr>';

        foreach ($cols as $c) {
            $xml .= '
            <w:tc>
              <w:tcPr>
                <w:tcW w:w="' . $c['w'] . '" w:type="dxa"/>
                <w:shd w:val="clear" w:color="auto" w:fill="D9E1F2"/>
                <w:vAlign w:val="center"/>
              </w:tcPr>
              <w:p>
                <w:pPr><w:jc w:val="center"/><w:rPr><w:b/><w:sz w:val="18"/></w:rPr></w:pPr>
                <w:r><w:rPr><w:b/><w:sz w:val="18"/></w:rPr><w:t>' . self::escapeXml($c['title']) . '</w:t></w:r>
              </w:p>
            </w:tc>';
        }
        $xml .= '</w:tr>';

        foreach ($students as $idx => $s) {
            $no = $idx + 1;
            $nim = self::escapeXml((string)($s['nim'] ?? '-'));
            $nama = self::escapeXml((string)($s['nama'] ?? '-'));
            $jk = self::escapeXml((string)($s['jenis_kelamin'] ?? '-'));
            $hp = self::escapeXml((string)($s['no_hp'] ?? '-'));
            $domisili = self::escapeXml((string)($s['alamat_domisili'] ?? '-'));
            $ipk = self::escapeXml((string)($s['ipk'] ?? '-'));
            $sks = self::escapeXml((string)($s['jumlah_sks'] ?? '-'));
            $peminatan = self::escapeXml((string)($s['peminatan'] ?? '-'));
            $lokasi = self::escapeXml((string)($s['lokasi_magang'] ?? '-'));

            $rowVals = [
                ['val' => (string)$no, 'w' => $cols[0]['w'], 'align' => 'center'],
                ['val' => $nim, 'w' => $cols[1]['w'], 'align' => 'center'],
                ['val' => $nama, 'w' => $cols[2]['w'], 'align' => 'left'],
                ['val' => $jk, 'w' => $cols[3]['w'], 'align' => 'center'],
                ['val' => $hp, 'w' => $cols[4]['w'], 'align' => 'center'],
                ['val' => $domisili, 'w' => $cols[5]['w'], 'align' => 'left'],
                ['val' => $ipk, 'w' => $cols[6]['w'], 'align' => 'center'],
                ['val' => $sks, 'w' => $cols[7]['w'], 'align' => 'center'],
                ['val' => $peminatan, 'w' => $cols[8]['w'], 'align' => 'left'],
                ['val' => $lokasi, 'w' => $cols[9]['w'], 'align' => 'left'],
            ];

            $bg = ($no % 2 === 0) ? 'F9FAFB' : 'FFFFFF';

            $xml .= '
          <w:tr>
            <w:trPr><w:trHeight w:val="300" w:hRule="atLeast"/></w:trPr>';
            foreach ($rowVals as $rv) {
                $ind = ($rv['align'] === 'left') ? '<w:ind w:left="60" w:right="60"/>' : '';
                $xml .= '
            <w:tc>
              <w:tcPr>
                <w:tcW w:w="' . $rv['w'] . '" w:type="dxa"/>
                <w:shd w:val="clear" w:color="auto" w:fill="' . $bg . '"/>
                <w:vAlign w:val="center"/>
              </w:tcPr>
              <w:p>
                <w:pPr>' . $ind . '<w:jc w:val="' . $rv['align'] . '"/><w:rPr><w:sz w:val="17"/></w:rPr></w:pPr>
                <w:r><w:rPr><w:sz w:val="17"/></w:rPr><w:t>' . $rv['val'] . '</w:t></w:r>
              </w:p>
            </w:tc>';
            }
            $xml .= '</w:tr>';
        }

        $xml .= '</w:tbl>';
        return $xml;
    }

    /**
     * Render Lampiran dalam bentuk sub-tabel per Unit Induk / Divisi dengan page break antar sub-tabel
     * dan penomoran (kolom No) mulai dari 1 pada setiap sub-tabel.
     */
    public static function buildLampiranSectionsXml(array $students): string
    {
        if (empty($students)) {
            return '';
        }

        $groups = [];
        foreach ($students as $s) {
            $hasGroupMeta = array_key_exists('lampiran_group_id', $s) || array_key_exists('lampiran_group_nama', $s);
            $key = $hasGroupMeta
                ? (string)($s['lampiran_group_id'] ?? $s['lampiran_group_nama'] ?? 'default')
                : 'default';

            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'nama' => (string)($s['lampiran_group_nama'] ?? $s['lokasi_magang'] ?? 'Unit Penempatan'),
                    'is_direct_target' => $hasGroupMeta ? !empty($s['lampiran_group_is_direct']) : true,
                    'students' => [],
                ];
            }
            $groups[$key]['students'][] = $s;
        }

        $groupList = array_values($groups);

        // Jika seluruh peserta ditempatkan langsung di entitas target tanpa unit bawahan, cetak 1 tabel polos tanpa sub-judul duplikat
        if (count($groupList) === 1 && $groupList[0]['is_direct_target']) {
            return self::buildLampiranTableXml($groupList[0]['students']);
        }

        $sectionsXml = '';
        foreach ($groupList as $idx => $group) {
            $groupTitle = $group['is_direct_target']
                ? ($group['nama'] . ' (Kantor Pusat)')
                : $group['nama'];
            $count = count($group['students']);
            $headingText = ($idx + 1) . '. ' . $groupTitle . ' (' . $count . ' Mahasiswa)';
            $pageBreakXml = ($idx > 0) ? "\n        <w:pageBreakBefore/>" : '';

            $sectionsXml .= '
    <w:p>
      <w:pPr>
        <w:keepNext/>' . $pageBreakXml . '
        <w:spacing w:before="60" w:after="80" w:line="260" w:lineRule="auto"/>
        <w:ind w:left="0" w:right="0"/>
        <w:jc w:val="left"/>
        <w:rPr><w:b/><w:color w:val="0B3D6B"/><w:sz w:val="22"/></w:rPr>
      </w:pPr>
      <w:r><w:rPr><w:b/><w:color w:val="0B3D6B"/><w:sz w:val="22"/></w:rPr><w:t>' . self::escapeXml($headingText) . '</w:t></w:r>
    </w:p>
    ' . self::buildLampiranTableXml($group['students']);
        }

        return $sectionsXml;
    }

    /**
     * Generate file DOCX untuk satu unit tertentu
     */
    public static function generateDocxForUnit(array $config, array $unitData, array $students, int $unitIndex): string
    {
        $templatePath = dirname(__DIR__) . '/docs/Contoh Surat.docx';
        if (!file_exists($templatePath)) {
            throw new \RuntimeException('File template docx tidak ditemukan di: ' . $templatePath);
        }

        $tempDir = sys_get_temp_dir() . '/intern_surat_' . uniqid();
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0777, true);
        }

        $safeUnitName = preg_replace('/[^A-Za-z0-9_\-]/', '_', $unitData['unit_nama'] ?? 'Unit');
        $outPath = $tempDir . '/Surat_Penempatan_' . $safeUnitName . '.docx';

        copy($templatePath, $outPath);

        $zip = new ZipArchive();
        if ($zip->open($outPath) !== true) {
            throw new \RuntimeException('Gagal membuka template docx untuk penulisan.');
        }

        // 1. Inject Landscape Header (header2.xml & header2.xml.rels)
        $header2Rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image1.jpeg"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="mailto:rektorat@itpln.ac.id" TargetMode="External"/>
  <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="mailto:humas@itpln.ac.id" TargetMode="External"/>
  <Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="https://www.itpln.ac.id/" TargetMode="External"/>
</Relationships>';

        $header2Xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">
  <w:tbl>
    <w:tblPr>
      <w:tblW w:w="14440" w:type="dxa"/>
      <w:jc w:val="center"/>
      <w:tblBorders>
        <w:top w:val="none"/>
        <w:left w:val="none"/>
        <w:bottom w:val="single" w:sz="12" w:space="0" w:color="0B3D6B"/>
        <w:right w:val="none"/>
        <w:insideH w:val="none"/>
        <w:insideV w:val="none"/>
      </w:tblBorders>
      <w:tblCellMar>
        <w:top w:w="0" w:type="dxa"/>
        <w:left w:w="0" w:type="dxa"/>
        <w:bottom w:w="120" w:type="dxa"/>
        <w:right w:w="0" w:type="dxa"/>
      </w:tblCellMar>
    </w:tblPr>
    <w:tblGrid>
      <w:gridCol w:w="4200"/>
      <w:gridCol w:w="10240"/>
    </w:tblGrid>
    <w:tr>
      <w:trPr><w:trHeight w:val="1100" w:hRule="atLeast"/></w:trPr>
      <w:tc>
        <w:tcPr>
          <w:tcW w:w="4200" w:type="dxa"/>
          <w:tcBorders>
            <w:right w:val="single" w:sz="6" w:space="0" w:color="0B3D6B"/>
          </w:tcBorders>
          <w:vAlign w:val="center"/>
        </w:tcPr>
        <w:p>
          <w:pPr><w:jc w:val="left"/></w:pPr>
          <w:r>
            <w:drawing>
              <wp:inline distT="0" distB="0" distL="0" distR="0">
                <wp:extent cx="2286000" cy="742950"/>
                <wp:effectExtent l="0" t="0" r="0" b="0"/>
                <wp:docPr id="101" name="Logo ITPLN"/>
                <wp:cNvGraphicFramePr><a:graphicFrameLocks noChangeAspect="1"/></wp:cNvGraphicFramePr>
                <a:graphic>
                  <a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">
                    <pic:pic>
                      <pic:nvPicPr>
                        <pic:cNvPr id="101" name="Logo ITPLN"/>
                        <pic:cNvPicPr/>
                      </pic:nvPicPr>
                      <pic:blipFill>
                        <a:blip r:embed="rId1"/>
                        <a:stretch><a:fillRect/></a:stretch>
                      </pic:blipFill>
                      <pic:spPr>
                        <a:xfrm><a:off x="0" y="0"/><a:ext cx="2286000" cy="742950"/></a:xfrm>
                        <a:prstGeom prst="rect"><a:avLst/></a:prstGeom>
                      </pic:spPr>
                    </pic:pic>
                  </a:graphicData>
                </a:graphic>
              </wp:inline>
            </w:drawing>
          </w:r>
        </w:p>
      </w:tc>
      <w:tc>
        <w:tcPr>
          <w:tcW w:w="10240" w:type="dxa"/>
          <w:vAlign w:val="center"/>
        </w:tcPr>
        <w:p>
          <w:pPr><w:ind w:left="180"/><w:jc w:val="left"/><w:spacing w:line="220" w:lineRule="auto"/></w:pPr>
          <w:r><w:rPr><w:sz w:val="17"/><w:color w:val="333333"/></w:rPr><w:t>Kampus: Jl. Lingkar Luar Barat, Kelurahan Duri Kosambi, Kecamatan Cengkareng, Kota Jakarta Barat, DKI Jakarta, 11750</w:t></w:r>
        </w:p>
        <w:p>
          <w:pPr><w:ind w:left="180"/><w:jc w:val="left"/><w:spacing w:line="220" w:lineRule="auto"/></w:pPr>
          <w:r><w:rPr><w:sz w:val="17"/><w:color w:val="333333"/></w:rPr><w:t>Telp. +62 21 5440342, 5440344 | Fax. +62 21 5440343</w:t></w:r>
        </w:p>
        <w:p>
          <w:pPr><w:ind w:left="180"/><w:jc w:val="left"/><w:spacing w:line="220" w:lineRule="auto"/></w:pPr>
          <w:r><w:rPr><w:sz w:val="17"/><w:color w:val="333333"/></w:rPr><w:t>Email: rektorat@itpln.ac.id, humas@itpln.ac.id | Website: https://www.itpln.ac.id</w:t></w:r>
        </w:p>
      </w:tc>
    </w:tr>
  </w:tbl>
</w:hdr>';

        $zip->addFromString('word/header2.xml', $header2Xml);
        $zip->addFromString('word/_rels/header2.xml.rels', $header2Rels);

        $startNum = (int)($config['nomor_surat_start'] ?? 1);
        $currentSeq = $startNum + $unitIndex;
        $nomorSurat = self::formatNomorSurat($config['nomor_surat_template'] ?? '', $currentSeq);
        $tanggalSurat = $config['tanggal_surat'] ?? ('Jakarta, ' . self::formatIndonesianDate(date('Y-m-d')));
        $perihal = $config['perihal'] ?? 'Penyampaian Penempatan Mahasiswa Magang PLN Group';
        $jabatanTujuan = array_key_exists('jabatan_tujuan', $config) && $config['jabatan_tujuan'] !== null
            ? (string)$config['jabatan_tujuan']
            : 'General Manager';
        $tahunAkademik = $config['tahun_akademik'] ?? (date('Y') . '/' . (date('Y') + 1));
        $programText = $config['program_text'] ?? '5 Bulan';
        $jabatanTtd = $config['jabatan_penandatangan'] ?? 'Wakil Rektor III Bidang Kemahasiswaan';
        $namaTtd = $config['nama_penandatangan'] ?? 'Ir. Purnomo, S.T., M.T.';
        $pubToken = $config['public_token'] ?? '';
        $linkData = !empty($pubToken) ? self::buildPublicPlacementUrl($pubToken) : ($config['link_data_publik'] ?? '');

        $unitNama = $unitData['unit_nama'] ?? 'Kantor Unit PLN';
        $unitAlamat = !empty($unitData['unit_alamat']) ? $unitData['unit_alamat'] : 'Kantor PLN Unit Terkait';

        $totalMahasiswa = count($students);
        $prodiCounts = $unitData['prodi_breakdown'] ?? [];
        $totalProdi = count($prodiCounts);

        $prodiTableXml = self::buildProdiTableXml($prodiCounts, $totalMahasiswa);
        $lampiranTableXml = self::buildLampiranSectionsXml($students);
        $headerTableXml = self::buildHeaderTableXml($nomorSurat, $tanggalSurat, $perihal, $unitNama, $unitAlamat, $jabatanTujuan);
        [$lampiranTitle1, $lampiranTitle2] = self::formatLampiranTitle($unitNama);

        $tembusanRaw = $config['tembusan'] ?? "1.  HTD PLN Pusat";
        $tembusanLines = explode("\n", str_replace("\r", "", $tembusanRaw));
        $tembusanXml = '';
        foreach ($tembusanLines as $t) {
            $t = trim($t);
            if ($t !== '') {
                $tembusanXml .= '<w:p><w:pPr><w:pStyle w:val="BodyText"/><w:ind w:left="2084"/></w:pPr><w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>' . self::escapeXml($t) . '</w:t></w:r></w:p>';
            }
        }

        $docXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" xmlns:ve="http://schemas.openxmlformats.org/markup-compatibility/2006" xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:w10="urn:schemas-microsoft-com:office:word" xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:wne="http://schemas.microsoft.com/office/word/2006/wordml" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture" xmlns:wpg="http://schemas.microsoft.com/office/word/2010/wordprocessingGroup" xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape" xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml" mc:Ignorable="w14" xml:space="preserve">
  <w:body>
    <!-- Section 1 Header Table: Nomor, Lampiran, Perihal, Tanggal, Kepada Yth. GM [Unit] + Alamat -->
    ' . $headerTableXml . '

    <!-- Spacing -->
    <w:p><w:pPr><w:pStyle w:val="BodyText"/><w:spacing w:before="140"/></w:pPr></w:p>

    <!-- Salam Pembuka -->
    <w:p>
      <w:pPr>
        <w:pStyle w:val="BodyText"/>
        <w:spacing w:before="20"/>
        <w:ind w:left="1724"/>
      </w:pPr>
      <w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>Dengan hormat,</w:t></w:r>
    </w:p>
    <w:p>
      <w:pPr>
        <w:pStyle w:val="BodyText"/>
        <w:spacing w:before="43"/>
        <w:ind w:left="1724" w:right="52"/>
        <w:jc w:val="both"/>
      </w:pPr>
      <w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>Semoga Bapak/Ibu beserta seluruh jajaran ' . self::escapeXml($unitNama) . ' senantiasa dalam keadaan sehat dan berada dalam lindungan Tuhan Yang Maha Esa.</w:t></w:r>
    </w:p>
    <w:p>
      <w:pPr>
        <w:pStyle w:val="BodyText"/>
        <w:spacing w:before="100"/>
        <w:ind w:left="1724" w:right="52"/>
        <w:jc w:val="both"/>
      </w:pPr>
      <w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>Merujuk pada hasil koordinasi dan diskusi penyesuaian penempatan magang antara ITPLN, HTD PLN Pusat, Subholding, dan Anak Perusahaan di lingkungan PLN Group, bersama ini kami menyampaikan data penempatan mahasiswa Program Magang ' . self::escapeXml($programText) . ' PLN Group Tahun Akademik ' . self::escapeXml($tahunAkademik) . ' yang telah difinalkan berdasarkan hasil koordinasi dan kesepakatan bersama.</w:t></w:r>
    </w:p>
    <w:p>
      <w:pPr>
        <w:pStyle w:val="BodyText"/>
        <w:spacing w:before="100"/>
        <w:ind w:left="1724" w:right="53"/>
        <w:jc w:val="both"/>
      </w:pPr>
      <w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>Data penempatan tersebut mencakup sebanyak ' . $totalMahasiswa . ' (' . self::terbilang($totalMahasiswa) . ') mahasiswa yang berasal dari ' . $totalProdi . ' (' . self::terbilang($totalProdi) . ') Program Studi di ITPLN, dengan rincian sebagaimana terlampir dalam surat ini. Data tersebut merupakan hasil penyesuaian antara kebutuhan dan ketersediaan tempat magang pada masing-masing unit, Subholding, dan Anak Perusahaan PLN Group dengan bidang keilmuan mahasiswa.</w:t></w:r>
    </w:p>
    <w:p>
      <w:pPr>
        <w:pStyle w:val="BodyText"/>
        <w:spacing w:before="33" w:after="1"/>
      </w:pPr>
    </w:p>
    ' . $prodiTableXml . '
    <w:p>
      <w:pPr>
        <w:pStyle w:val="BodyText"/>
        <w:spacing w:before="60"/>
      </w:pPr>
    </w:p>

    <!-- Public Link: Titik dua rapat dan link rapi tanpa perenggangan spasi -->
    <w:p>
      <w:pPr>
        <w:pStyle w:val="BodyText"/>
        <w:ind w:left="1724" w:right="54"/>
        <w:jc w:val="both"/>
      </w:pPr>
      <w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>Rincian daftar peserta magang dapat dilihat pada berkas yang disediakan melalui tautan:</w:t></w:r>
    </w:p>
    <w:p>
      <w:pPr>
        <w:pStyle w:val="BodyText"/>
        <w:spacing w:before="40" w:after="60"/>
        <w:ind w:left="1724" w:right="54"/>
        <w:jc w:val="left"/>
      </w:pPr>
      <w:r><w:rPr><w:color w:val="0563C1"/><w:u w:val="single" w:color="0563C1"/><w:sz w:val="22"/></w:rPr><w:t>' . self::escapeXml($linkData) . '</w:t></w:r>
    </w:p>

    <w:p>
      <w:pPr>
        <w:pStyle w:val="BodyText"/>
        <w:spacing w:before="80"/>
        <w:ind w:left="1724" w:right="55"/>
        <w:jc w:val="both"/>
      </w:pPr>
      <w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t>Demikian surat ini kami sampaikan. Atas perhatian dan kerja sama yang baik, kami mengucapkan terima kasih.</w:t></w:r>
    </w:p>

    <!-- Tanda Tangan Pejabat -->
    <w:p>
      <w:pPr>
        <w:spacing w:line="278" w:lineRule="auto" w:before="120"/>
        <w:ind w:left="6500" w:right="342"/>
        <w:jc w:val="left"/>
        <w:rPr><w:b/><w:sz w:val="22"/></w:rPr>
      </w:pPr>
      <w:r><w:rPr><w:b/><w:sz w:val="22"/></w:rPr><w:t>' . self::escapeXml($jabatanTtd) . '</w:t></w:r>
    </w:p>
    <w:p><w:pPr><w:pStyle w:val="BodyText"/><w:rPr><w:b/></w:rPr></w:pPr></w:p>
    <w:p><w:pPr><w:pStyle w:val="BodyText"/><w:rPr><w:b/></w:rPr></w:pPr></w:p>
    <w:p><w:pPr><w:pStyle w:val="BodyText"/><w:rPr><w:b/></w:rPr></w:pPr></w:p>
    <w:p>
      <w:pPr>
        <w:spacing w:before="0"/>
        <w:ind w:left="6500" w:right="342"/>
        <w:jc w:val="left"/>
        <w:rPr><w:b/><w:sz w:val="22"/></w:rPr>
      </w:pPr>
      <w:r><w:rPr><w:b/><w:sz w:val="22"/></w:rPr><w:t>' . self::escapeXml($namaTtd) . '</w:t></w:r>
    </w:p>

    <!-- Tembusan -->
    <w:p>
      <w:pPr>
        <w:spacing w:before="120"/>
        <w:ind w:left="1724" w:right="0" w:firstLine="0"/>
        <w:jc w:val="left"/>
        <w:rPr><w:b/><w:sz w:val="22"/></w:rPr>
      </w:pPr>
      <w:r><w:rPr><w:b/><w:sz w:val="22"/></w:rPr><w:t>Tembusan:</w:t></w:r>
    </w:p>
    ' . $tembusanXml . '
    <w:p>
      <w:pPr>
        <w:pStyle w:val="BodyText"/>
        <w:spacing w:after="0"/>
        <w:sectPr>
          <w:headerReference w:type="default" r:id="rId5"/>
          <w:pgSz w:w="11900" w:h="16840"/>
          <w:pgMar w:header="473" w:footer="0" w:top="2200" w:bottom="280" w:left="992" w:right="1133"/>
        </w:sectPr>
      </w:pPr>
    </w:p>

    <!-- SECTION 2: LAMPIRAN (LANDSCAPE) -->
    <w:p>
      <w:pPr>
        <w:spacing w:line="276" w:lineRule="auto" w:before="120" w:after="40"/>
        <w:ind w:left="0" w:right="0" w:firstLine="0"/>
        <w:jc w:val="center"/>
        <w:rPr><w:b/><w:sz w:val="24"/></w:rPr>
      </w:pPr>
      <w:r><w:rPr><w:b/><w:sz w:val="24"/></w:rPr><w:t>' . self::escapeXml($lampiranTitle1) . '</w:t></w:r>
    </w:p>
    <w:p>
      <w:pPr>
        <w:spacing w:line="300" w:lineRule="auto" w:before="0" w:after="160"/>
        <w:ind w:left="0" w:right="0" w:firstLine="0"/>
        <w:jc w:val="center"/>
        <w:rPr><w:b/><w:sz w:val="26"/></w:rPr>
      </w:pPr>
      <w:r><w:rPr><w:b/><w:sz w:val="26"/></w:rPr><w:t>' . self::escapeXml($lampiranTitle2) . '</w:t></w:r>
    </w:p>
    ' . $lampiranTableXml . '
    <w:sectPr>
      <w:headerReference w:type="default" r:id="rId7"/>
      <w:pgSz w:w="16840" w:h="11900" w:orient="landscape"/>
      <w:pgMar w:header="400" w:footer="0" w:top="2200" w:bottom="720" w:left="1200" w:right="1200"/>
    </w:sectPr>
  </w:body>
</w:document>';

        $zip->addFromString('word/document.xml', $docXml);
        $zip->close();

        return $outPath;
    }

    /**
     * Generate arsip ZIP berisi surat seluruh unit
     */
    public static function generateAllZip(PDO $pdo, int $periodeId): string
    {
        $config = self::getConfig($pdo, $periodeId);
        $units = self::getUnitsSummary($pdo, $periodeId);

        if (empty($units)) {
            throw new \RuntimeException('Tidak ada unit dengan mahasiswa berstatus diterima pada periode ini.');
        }

        $tempDir = sys_get_temp_dir() . '/intern_zip_' . uniqid();
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0777, true);
        }

        $zipPath = $tempDir . '/Surat_Penempatan_PLN_Group_Periode_' . $periodeId . '.zip';
        $zipArchive = new ZipArchive();
        if ($zipArchive->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Gagal membuat arsip ZIP.');
        }

        $usedNames = [];
        $tempDocxPaths = [];
        foreach ($units as $index => $u) {
            $students = self::getStudentsForUnit($pdo, $periodeId, (int)$u['unit_id']);
            if (empty($students)) {
                continue;
            }
            $docxPath = self::generateDocxForUnit($config, $u, $students, $index);
            $tempDocxPaths[] = $docxPath;
            $fileName = basename($docxPath);
            if (isset($usedNames[$fileName])) {
                $usedNames[$fileName]++;
                $fileName = preg_replace('/\.docx$/i', '_' . $usedNames[$fileName] . '.docx', $fileName);
            } else {
                $usedNames[$fileName] = 1;
            }
            $zipArchive->addFile($docxPath, $fileName);
        }

        $zipArchive->close();

        foreach ($tempDocxPaths as $docxPath) {
            @unlink($docxPath);
            @rmdir(dirname($docxPath));
        }

        return $zipPath;
    }
}
