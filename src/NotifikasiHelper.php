<?php

declare(strict_types=1);

namespace App;

use PDO;

/**
 * Pusat logika Notifikasi Mahasiswa (pengumuman manual Admin BLKA & event otomatis sistem).
 * Menjamin sinkronisasi aturan kerahasiaan pengumuman_dibuka, anti-duplikat via ref_hash,
 * normalisasi angkatan 2/4 digit, serta sanitasi tautan aksi.
 */
class NotifikasiHelper
{
    public const CATEGORIES = ['penting', 'pendaftaran', 'pengumuman', 'dokumen', 'umum'];

    public const CATEGORY_LABELS = [
        'penting'     => 'Penting',
        'pendaftaran' => 'Pendaftaran',
        'pengumuman'  => 'Pengumuman',
        'dokumen'     => 'Surat & Dokumen',
        'umum'        => 'Umum',
    ];

    public const TARGET_TYPES = ['semua', 'angkatan', 'jurusan', 'periode', 'mahasiswa'];

    public const STATUSES = ['draft', 'tayang', 'nonaktif'];

    public const PERIODE_STATUS_FILTERS = [
        ''                     => 'Semua Pendaftar Periode',
        'diajukan'             => 'Status: Diajukan',
        'pengajuan'            => 'Status: Menunggu Verifikasi Pengajuan',
        'diterima_dipindahkan' => 'Status: Diterima & Dipindahkan',
        'diterima'             => 'Status: Diterima Saja',
        'dipindahkan'          => 'Status: Dipindahkan Saja',
        'ditolak'              => 'Status: Ditolak',
    ];

    /**
     * Normalisasi angkatan mahasiswa ke tahun 4 digit (mis. 23 -> 2023).
     */
    public static function normalizeAngkatan(mixed $raw): int
    {
        $n = (int)preg_replace('/\D+/', '', (string)$raw);
        if ($n <= 0) {
            return 0;
        }
        return $n < 100 ? (2000 + $n) : $n;
    }

    /**
     * Validasi URL tautan aksi: hanya izinkan path internal (/...) non-// atau http(s)://.
     */
    public static function sanitizeActionUrl(?string $url): ?string
    {
        $trimmed = trim((string)$url);
        if ($trimmed === '') {
            return null;
        }
        if (strlen($trimmed) > 500) {
            throw new UserException('URL tautan maksimal 500 karakter.');
        }

        // Tolak karakter kontrol atau spasi berbahaya
        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed)) {
            throw new UserException('URL tautan mengandung karakter tidak valid.');
        }

        // Izinkan path internal yang diawali / tunggal (bukan //protocol-relative)
        if (str_starts_with($trimmed, '/')) {
            if (str_starts_with($trimmed, '//')) {
                throw new UserException('URL tautan internal tidak boleh diawali "//".');
            }
            return $trimmed;
        }

        // Normalisasi jika admin mengetik domain portal tanpa skema (mis. intern.itpln.ac.id/daftar.html)
        if (preg_match('/^intern\.itpln\.ac\.id(\/.*)?$/i', $trimmed)) {
            $trimmed = 'https://' . $trimmed;
        }

        // Izinkan URL penuh http atau https
        if (preg_match('/^https?:\/\/.+/i', $trimmed) && filter_var($trimmed, FILTER_VALIDATE_URL)) {
            return $trimmed;
        }

        throw new UserException('URL tautan harus diawali https://, http://, atau path internal seperti /status.html.');
    }

    /**
     * Validasi kategori notifikasi.
     */
    public static function validateCategory(string $kategori): string
    {
        $k = strtolower(trim($kategori));
        if (!in_array($k, self::CATEGORIES, true)) {
            throw new UserException('Kategori notifikasi tidak valid.');
        }
        return $k;
    }

    /**
     * Konversi pilihan filter status periode ke array status pendaftaran aktual.
     *
     * @return string[]
     */
    public static function expandPeriodeStatusFilter(string $filterKey): array
    {
        return match (trim($filterKey)) {
            ''                     => [],
            'diajukan'             => ['diajukan'],
            'pengajuan'            => ['pengajuan'],
            'diterima'             => ['diterima'],
            'dipindahkan'          => ['dipindahkan'],
            'diterima_dipindahkan' => ['diterima', 'dipindahkan'],
            'ditolak'              => ['ditolak'],
            default                => throw new UserException('Filter status peserta periode tidak valid.'),
        };
    }

    /**
     * Buat sidik jari unik hasil penetapan (status + unit pelaksana periode).
     */
    public static function buildPenetapanRefHash(string $status, int $uppId, bool $isDipindahkan = false): string
    {
        $effStatus = ($isDipindahkan || $status === 'dipindahkan') ? 'dipindahkan' : $status;
        return $effStatus . ':' . $uppId;
    }

    /**
     * Ringkasan label target yang rapi untuk tampilan tabel Admin BLKA.
     */
    public static function formatTargetSummary(string $targetTipe, ?string $targetNilai): string
    {
        $decoded = $targetNilai ? json_decode($targetNilai, true) : null;
        if (!is_array($decoded)) {
            $decoded = [];
        }

        return match ($targetTipe) {
            'semua' => 'Semua Mahasiswa',
            'angkatan' => !empty($decoded['angkatan'])
                ? 'Angkatan ' . implode(', ', array_map('strval', (array)$decoded['angkatan']))
                : 'Angkatan Tertentu',
            'jurusan' => !empty($decoded['jurusan_labels'])
                ? 'Prodi: ' . implode(', ', (array)$decoded['jurusan_labels'])
                : 'Program Studi Tertentu',
            'periode' => (static function (array $d): string {
                $base = 'Periode: ' . (string)($d['periode_nama'] ?? '#' . ($d['periode_id'] ?? ''));
                $filterKey = (string)($d['status_filter'] ?? '');
                if ($filterKey !== '' && isset(self::PERIODE_STATUS_FILTERS[$filterKey])) {
                    $label = str_replace('Status: ', '', self::PERIODE_STATUS_FILTERS[$filterKey]);
                    return $base . ' (' . $label . ')';
                }
                return $base;
            })($decoded),
            'mahasiswa' => !empty($decoded['nim'])
                ? 'NIM ' . $decoded['nim'] . (!empty($decoded['nama']) ? ' (' . $decoded['nama'] . ')' : '')
                : 'Mahasiswa Tertentu',
            default => ucfirst($targetTipe),
        };
    }

    /**
     * Normalisasi & validasi target penerima pengumuman manual Admin BLKA.
     *
     * @return array{target_tipe:string, target_nilai:?string, mahasiswa_id:?int, periode_id:?int}
     */
    public static function resolveAdminTarget(PDO $pdo, string $targetTipe, array $payload): array
    {
        $tipe = strtolower(trim($targetTipe));
        if (!in_array($tipe, self::TARGET_TYPES, true)) {
            throw new UserException('Tipe target penerima tidak valid.');
        }

        if ($tipe === 'semua') {
            return [
                'target_tipe'  => 'semua',
                'target_nilai' => null,
                'mahasiswa_id' => null,
                'periode_id'   => null,
            ];
        }

        if ($tipe === 'angkatan') {
            $rawList = $payload['target_angkatan'] ?? [];
            if (is_string($rawList)) {
                $rawList = array_filter(array_map('trim', explode(',', $rawList)));
            }
            if (!is_array($rawList) || empty($rawList)) {
                throw new UserException('Pilih minimal satu angkatan target.');
            }
            $cleanYears = [];
            foreach ($rawList as $yr) {
                $norm = self::normalizeAngkatan($yr);
                if ($norm >= 2000 && $norm <= 2100) {
                    $cleanYears[] = (string)$norm;
                }
            }
            $cleanYears = array_values(array_unique($cleanYears));
            sort($cleanYears);
            if (empty($cleanYears)) {
                throw new UserException('Format tahun angkatan tidak valid.');
            }
            return [
                'target_tipe'  => 'angkatan',
                'target_nilai' => json_encode(['angkatan' => $cleanYears], JSON_UNESCAPED_UNICODE),
                'mahasiswa_id' => null,
                'periode_id'   => null,
            ];
        }

        if ($tipe === 'jurusan') {
            $rawIds = $payload['target_jurusan_ids'] ?? [];
            if (!is_array($rawIds)) {
                $rawIds = [$rawIds];
            }
            $ids = array_values(array_unique(array_filter(array_map('intval', $rawIds), fn($v) => $v > 0)));
            if (empty($ids)) {
                throw new UserException('Pilih minimal satu Program Studi target.');
            }
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("SELECT id, jenjang, nama_jurusan FROM jurusan WHERE id IN ({$placeholders}) ORDER BY nama_jurusan ASC");
            $stmt->execute($ids);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($rows)) {
                throw new UserException('Program Studi yang dipilih tidak ditemukan.');
            }
            $validIds = [];
            $labels = [];
            foreach ($rows as $r) {
                $validIds[] = (string)$r['id'];
                $labels[] = trim(($r['jenjang'] ?? '') . ' ' . ($r['nama_jurusan'] ?? ''));
            }
            return [
                'target_tipe'  => 'jurusan',
                'target_nilai' => json_encode([
                    'jurusan_ids'    => $validIds,
                    'jurusan_labels' => $labels,
                ], JSON_UNESCAPED_UNICODE),
                'mahasiswa_id' => null,
                'periode_id'   => null,
            ];
        }

        if ($tipe === 'periode') {
            $periodeId = (int)($payload['target_periode_id'] ?? 0);
            if ($periodeId <= 0) {
                throw new UserException('Pilih periode magang target terlebih dahulu.');
            }
            $stmtP = $pdo->prepare("SELECT id, nama FROM periode WHERE id = ?");
            $stmtP->execute([$periodeId]);
            $per = $stmtP->fetch(PDO::FETCH_ASSOC);
            if (!$per) {
                throw new UserException('Periode magang target tidak ditemukan.');
            }
            $statusFilter = trim((string)($payload['target_periode_status'] ?? ''));
            $statusList = self::expandPeriodeStatusFilter($statusFilter);

            return [
                'target_tipe'  => 'periode',
                'target_nilai' => json_encode([
                    'periode_id'    => $periodeId,
                    'periode_nama'  => $per['nama'],
                    'status_filter' => $statusFilter,
                    'status_list'   => $statusList,
                ], JSON_UNESCAPED_UNICODE),
                'mahasiswa_id' => null,
                'periode_id'   => $periodeId,
            ];
        }

        // target_tipe === 'mahasiswa'
        $nim = trim((string)($payload['target_nim'] ?? ''));
        if ($nim === '') {
            throw new UserException('Masukkan NIM mahasiswa tujuan.');
        }
        $stmtM = $pdo->prepare("SELECT id, nim, nama FROM mahasiswa WHERE nim = ? LIMIT 1");
        $stmtM->execute([$nim]);
        $mhs = $stmtM->fetch(PDO::FETCH_ASSOC);
        if (!$mhs) {
            throw new UserException("Mahasiswa dengan NIM {$nim} tidak ditemukan di sistem.");
        }

        return [
            'target_tipe'  => 'mahasiswa',
            'target_nilai' => json_encode([
                'nim'  => $mhs['nim'],
                'nama' => $mhs['nama'],
            ], JSON_UNESCAPED_UNICODE),
            'mahasiswa_id' => (int)$mhs['id'],
            'periode_id'   => null,
        ];
    }

    /**
     * Ambil konteks profil mahasiswa (angkatan 4 digit & jurusan_id) dari DB.
     */
    public static function getMahasiswaContext(PDO $pdo, int $mahasiswaId): array
    {
        $stmt = $pdo->prepare("SELECT id, nim, angkatan, jurusan_id FROM mahasiswa WHERE id = ? LIMIT 1");
        $stmt->execute([$mahasiswaId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'id'         => $mahasiswaId,
            'angkatan'   => self::normalizeAngkatan($row['angkatan'] ?? 0),
            'jurusan_id' => (int)($row['jurusan_id'] ?? 0),
        ];
    }

    /**
     * Bangun klausa WHERE visibilitas notifikasi untuk seorang mahasiswa.
     * Menggunakan alias tabel `n` (notifikasi) dan `pr_gate` (LEFT JOIN periode ON n.periode_id = pr_gate.id).
     */
    public static function buildVisibilityWhere(array $mhsCtx, array &$params): string
    {
        $mid = (int)($mhsCtx['id'] ?? 0);
        $angkatan = (int)($mhsCtx['angkatan'] ?? 0);
        $jurusanId = (int)($mhsCtx['jurusan_id'] ?? 0);

        $params[':vis_mid1'] = $mid;
        $params[':vis_mid2'] = $mid;

        $targetClauses = [
            "n.target_tipe = 'semua'",
            "(n.target_tipe = 'mahasiswa' AND n.mahasiswa_id = :vis_mid1)",
            "(n.target_tipe = 'periode' AND n.periode_id IS NOT NULL AND (
                n.target_nilai IS NULL
                OR (n.target_nilai NOT LIKE '%\"diterima\"%' AND n.target_nilai NOT LIKE '%\"dipindahkan\"%')
                OR COALESCE(pr_gate.pengumuman_dibuka, 0) = 1
            ) AND EXISTS (
                SELECT 1 FROM pendaftaran p_tgt
                WHERE p_tgt.mahasiswa_id = :vis_mid2
                  AND p_tgt.periode_id = n.periode_id
                  AND (
                      (
                          (n.target_nilai IS NULL OR n.target_nilai NOT LIKE '%\"status_list\":[\"%')
                          AND p_tgt.status != 'dibatalkan'
                      )
                      OR n.target_nilai LIKE CONCAT('%\"', p_tgt.status, '\"%')
                  )
            ))",
        ];

        if ($angkatan > 0) {
            $params[':vis_angk_like'] = '%"' . $angkatan . '"%';
            $targetClauses[] = "(n.target_tipe = 'angkatan' AND n.target_nilai LIKE :vis_angk_like)";
        }

        if ($jurusanId > 0) {
            $params[':vis_jur_like'] = '%"' . $jurusanId . '"%';
            $targetClauses[] = "(n.target_tipe = 'jurusan' AND n.target_nilai LIKE :vis_jur_like)";
        }

        $targetSql = '(' . implode(' OR ', $targetClauses) . ')';

        return "
            n.status = 'tayang'
            AND (n.published_at IS NULL OR n.published_at <= NOW())
            AND (n.expired_at IS NULL OR n.expired_at > NOW())
            AND (
                n.ref_tipe IS NULL
                OR n.ref_tipe != 'pengumuman_penetapan'
                OR COALESCE(pr_gate.pengumuman_dibuka, 0) = 1
            )
            AND {$targetSql}
        ";
    }

    /**
     * Ringkasan badge unread + 1 banner penting yang di-Pin & belum dibaca untuk navbar mahasiswa.
     */
    public static function getUnreadSummary(PDO $pdo, int $mahasiswaId): array
    {
        $ctx = self::getMahasiswaContext($pdo, $mahasiswaId);
        $params = [':read_mid' => $mahasiswaId];
        $where = self::buildVisibilityWhere($ctx, $params);

        $sqlCount = "
            SELECT COUNT(*) AS unread_count
            FROM notifikasi n
            LEFT JOIN periode pr_gate ON n.periode_id = pr_gate.id
            LEFT JOIN notifikasi_baca nb ON nb.notifikasi_id = n.id AND nb.mahasiswa_id = :read_mid
            WHERE {$where}
              AND nb.notifikasi_id IS NULL
        ";
        $stmtC = $pdo->prepare($sqlCount);
        $stmtC->execute($params);
        $unreadCount = (int)$stmtC->fetchColumn();

        $urgentBanner = null;
        $urgentExtraCount = 0;

        if ($unreadCount > 0) {
            $paramsUrg = [':read_mid_u' => $mahasiswaId];
            $whereUrg = self::buildVisibilityWhere($ctx, $paramsUrg);
            $sqlUrg = "
                SELECT n.id, n.judul, n.isi, n.tautan_label, n.tautan_url,
                       COALESCE(n.published_at, n.created_at) AS waktu_tayang
                FROM notifikasi n
                LEFT JOIN periode pr_gate ON n.periode_id = pr_gate.id
                LEFT JOIN notifikasi_baca nb ON nb.notifikasi_id = n.id AND nb.mahasiswa_id = :read_mid_u
                WHERE {$whereUrg}
                  AND nb.notifikasi_id IS NULL
                  AND n.kategori = 'penting'
                  AND n.is_pinned = 1
                ORDER BY COALESCE(n.published_at, n.created_at) DESC, n.id DESC
                LIMIT 5
            ";
            $stmtU = $pdo->prepare($sqlUrg);
            $stmtU->execute($paramsUrg);
            $urgRows = $stmtU->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($urgRows)) {
                $first = $urgRows[0];
                $isiRingkas = trim((string)preg_replace('/\s+/', ' ', (string)$first['isi']));
                if (mb_strlen($isiRingkas) > 140) {
                    $isiRingkas = mb_substr($isiRingkas, 0, 137) . '...';
                }
                $urgentBanner = [
                    'id'           => (int)$first['id'],
                    'judul'        => $first['judul'],
                    'ringkasan'    => $isiRingkas,
                    'tautan_label' => $first['tautan_label'],
                    'tautan_url'   => $first['tautan_url'],
                    'waktu_tayang' => $first['waktu_tayang'],
                ];
                $urgentExtraCount = max(0, count($urgRows) - 1);
            }
        }

        return [
            'unread_count'       => $unreadCount,
            'urgent_banner'      => $urgentBanner,
            'urgent_extra_count' => $urgentExtraCount,
        ];
    }

    /**
     * Tandai 1 notifikasi sebagai sudah dibaca (hanya jika memang visible bagi mahasiswa tersebut).
     */
    public static function markAsRead(PDO $pdo, int $mahasiswaId, int $notifikasiId): bool
    {
        if ($notifikasiId <= 0) {
            return false;
        }
        $ctx = self::getMahasiswaContext($pdo, $mahasiswaId);
        $params = [':nid_check' => $notifikasiId];
        $where = self::buildVisibilityWhere($ctx, $params);

        $stmtCheck = $pdo->prepare("
            SELECT n.id
            FROM notifikasi n
            LEFT JOIN periode pr_gate ON n.periode_id = pr_gate.id
            WHERE n.id = :nid_check AND {$where}
            LIMIT 1
        ");
        $stmtCheck->execute($params);
        if (!$stmtCheck->fetchColumn()) {
            return false;
        }

        $stmt = $pdo->prepare("
            INSERT IGNORE INTO notifikasi_baca (notifikasi_id, mahasiswa_id, read_at)
            VALUES (?, ?, NOW())
        ");
        $stmt->execute([$notifikasiId, $mahasiswaId]);
        return true;
    }

    /**
     * Tandai seluruh notifikasi yang terlihat oleh mahasiswa sebagai sudah dibaca.
     */
    public static function markAllAsRead(PDO $pdo, int $mahasiswaId): int
    {
        $ctx = self::getMahasiswaContext($pdo, $mahasiswaId);
        $params = [':ins_mid' => $mahasiswaId, ':read_mid' => $mahasiswaId];
        $where = self::buildVisibilityWhere($ctx, $params);

        $sql = "
            INSERT IGNORE INTO notifikasi_baca (notifikasi_id, mahasiswa_id, read_at)
            SELECT n.id, :ins_mid, NOW()
            FROM notifikasi n
            LEFT JOIN periode pr_gate ON n.periode_id = pr_gate.id
            LEFT JOIN notifikasi_baca nb ON nb.notifikasi_id = n.id AND nb.mahasiswa_id = :read_mid
            WHERE {$where}
              AND nb.notifikasi_id IS NULL
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /**
     * Insert internal untuk notifikasi personal dari sistem.
     */
    private static function insertSystemNotif(
        PDO $pdo,
        int $mahasiswaId,
        string $kategori,
        string $judul,
        string $isi,
        ?string $tautanLabel = null,
        ?string $tautanUrl = null,
        ?int $periodeId = null,
        ?string $refTipe = null,
        ?int $refId = null,
        ?string $refHash = null
    ): int {
        $stmt = $pdo->prepare("
            INSERT INTO notifikasi (
                sumber, kategori, judul, isi,
                tautan_label, tautan_url, is_pinned, status,
                target_tipe, target_nilai, mahasiswa_id, periode_id,
                ref_tipe, ref_id, ref_hash,
                published_at, created_at, updated_at
            ) VALUES (
                'sistem', :kategori, :judul, :isi,
                :tautan_label, :tautan_url, 0, 'tayang',
                'mahasiswa', NULL, :mahasiswa_id, :periode_id,
                :ref_tipe, :ref_id, :ref_hash,
                NOW(), NOW(), NOW()
            )
        ");
        $stmt->execute([
            ':kategori'     => $kategori,
            ':judul'        => mb_substr($judul, 0, 180),
            ':isi'          => $isi,
            ':tautan_label' => $tautanLabel ? mb_substr($tautanLabel, 0, 80) : null,
            ':tautan_url'   => $tautanUrl,
            ':mahasiswa_id' => $mahasiswaId,
            ':periode_id'   => $periodeId,
            ':ref_tipe'     => $refTipe,
            ':ref_id'       => $refId,
            ':ref_hash'     => $refHash,
        ]);

        return (int)$pdo->lastInsertId();
    }

    /**
     * Event 1: Mahasiswa berhasil submit pendaftaran reguler atau pengajuan tambahan kuota.
     */
    public static function pushBuktiPendaftaran(PDO $pdo, int $pendaftaranId): void
    {
        $stmt = $pdo->prepare("
            SELECT p.id, p.mahasiswa_id, p.periode_id, p.is_pengajuan, p.status,
                   COALESCE(e.nama, e_peng.nama, p.pengajuan_unit_baru_nama, 'Unit Tujuan') AS nama_unit,
                   pr.nama AS nama_periode
            FROM pendaftaran p
            LEFT JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
            LEFT JOIN entitas_perusahaan e ON upp.entitas_id = e.id
            LEFT JOIN entitas_perusahaan e_peng ON p.pengajuan_entitas_id = e_peng.id
            JOIN periode pr ON p.periode_id = pr.id
            WHERE p.id = ?
            LIMIT 1
        ");
        $stmt->execute([$pendaftaranId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }

        $regNo = 'REG-' . str_pad((string)$row['id'], 6, '0', STR_PAD_LEFT);
        $isPengajuan = (int)($row['is_pengajuan'] ?? 0) === 1 || $row['status'] === 'pengajuan';

        if ($isPengajuan) {
            $judul = "Pengajuan Mandiri Terkirim ({$regNo})";
            $isi = "Pengajuan mandiri magang Anda ke {$row['nama_unit']} pada periode {$row['nama_periode']} telah tercatat. Admin BLKA akan memverifikasi bukti persetujuan dari unit PLN terkait dan kontak PIC yang Anda lampirkan. Pantau pembaruan status pada halaman Riwayat.";
            $refTipe = 'pengajuan_masuk';
        } else {
            $judul = "Pendaftaran Magang Berhasil Dikirim ({$regNo})";
            $isi = "Pendaftaran magang Anda ke {$row['nama_unit']} pada periode {$row['nama_periode']} telah diterima sistem. Silakan pantau tahapan seleksi dan publikasi pengumuman resmi secara berkala.";
            $refTipe = 'bukti_daftar';
        }

        self::insertSystemNotif(
            $pdo,
            (int)$row['mahasiswa_id'],
            'pendaftaran',
            $judul,
            $isi,
            'Lihat Riwayat Pendaftaran',
            '/status.html',
            (int)$row['periode_id'],
            $refTipe,
            (int)$row['id'],
            $row['status'] . ':' . $row['id']
        );
    }

    /**
     * Event 2: Pendaftaran reguler atau pengajuan tambahan kuota ditolak (realtime).
     */
    public static function pushPenolakan(PDO $pdo, int $pendaftaranId, string $alasan = '', bool $isPengajuan = false): void
    {
        $stmt = $pdo->prepare("
            SELECT p.id, p.mahasiswa_id, p.periode_id, p.is_pengajuan,
                   COALESCE(e.nama, e_peng.nama, p.pengajuan_unit_baru_nama, 'Unit Tujuan') AS nama_unit,
                   pr.nama AS nama_periode, pr.status AS periode_status
            FROM pendaftaran p
            LEFT JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
            LEFT JOIN entitas_perusahaan e ON upp.entitas_id = e.id
            LEFT JOIN entitas_perusahaan e_peng ON p.pengajuan_entitas_id = e_peng.id
            JOIN periode pr ON p.periode_id = pr.id
            WHERE p.id = ?
            LIMIT 1
        ");
        $stmt->execute([$pendaftaranId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }

        $isPeng = $isPengajuan || (int)($row['is_pengajuan'] ?? 0) === 1;
        $alasanClean = trim($alasan) !== '' ? trim($alasan) : 'Formasi belum memenuhi kebutuhan unit saat ini.';
        $bisaDaftarUlang = ($row['periode_status'] === 'dibuka');

        $judul = $isPeng
            ? "Pengajuan Magang Belum Dapat Disetujui ({$row['nama_unit']})"
            : "Pendaftaran di {$row['nama_unit']} Belum Dapat Diterima";

        $isi = "Status pendaftaran Anda pada periode {$row['nama_periode']} di {$row['nama_unit']} dinyatakan ditolak.\nCatatan: {$alasanClean}";
        if ($bisaDaftarUlang) {
            $isi .= "\n\nPeriode pendaftaran masih dibuka. Anda dapat segera memilih unit PLN lain yang masih memiliki kuota tersedia.";
        }

        self::insertSystemNotif(
            $pdo,
            (int)$row['mahasiswa_id'],
            'pengumuman',
            $judul,
            $isi,
            $bisaDaftarUlang ? 'Daftar Ulang ke Unit Lain' : 'Lihat Riwayat',
            $bisaDaftarUlang ? '/daftar.html' : '/status.html',
            (int)$row['periode_id'],
            'penolakan',
            (int)$row['id'],
            'ditolak:' . time()
        );
    }

    /**
     * Event 3: Pengajuan tambahan kuota di-ACC oleh Admin BLKA.
     * Menjaga kerahasiaan bila pengumuman_dibuka masih 0.
     */
    public static function pushPengajuanDisetujui(PDO $pdo, int $pendaftaranId, string $catatan = ''): void
    {
        $stmt = $pdo->prepare("
            SELECT p.id, p.mahasiswa_id, p.periode_id, p.unit_pelaksana_periode_id,
                   e.nama AS nama_unit, pr.nama AS nama_periode, pr.pengumuman_dibuka
            FROM pendaftaran p
            JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
            JOIN entitas_perusahaan e ON upp.entitas_id = e.id
            JOIN periode pr ON p.periode_id = pr.id
            WHERE p.id = ?
            LIMIT 1
        ");
        $stmt->execute([$pendaftaranId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }

        $pengumumanDibuka = (int)($row['pengumuman_dibuka'] ?? 0) === 1;
        $catatanText = trim($catatan) !== '' ? "\nCatatan BLKA: " . trim($catatan) : '';

        if ($pengumumanDibuka) {
            self::syncPenetapanForRow($pdo, [
                'id'                        => (int)$row['id'],
                'mahasiswa_id'              => (int)$row['mahasiswa_id'],
                'periode_id'                => (int)$row['periode_id'],
                'status'                    => 'diterima',
                'is_dipindahkan'            => 0,
                'unit_pelaksana_periode_id' => (int)$row['unit_pelaksana_periode_id'],
                'nama_unit'                 => $row['nama_unit'],
                'nama_unit_asal'            => null,
                'nama_periode'              => $row['nama_periode'],
            ]);
            return;
        }

        $judul = "Pengajuan Magang Lolos Verifikasi BLKA";
        $isi = "Pengajuan magang Anda untuk {$row['nama_unit']} pada periode {$row['nama_periode']} telah diverifikasi oleh Admin BLKA dan masuk ke daftar penetapan. Silakan tunggu publikasi pengumuman resmi untuk melihat detail penempatan serta mengunduh Surat Pengantar.{$catatanText}";

        self::insertSystemNotif(
            $pdo,
            (int)$row['mahasiswa_id'],
            'pendaftaran',
            $judul,
            $isi,
            'Lihat Status Pendaftaran',
            '/status.html',
            (int)$row['periode_id'],
            'pengajuan_acc',
            (int)$row['id'],
            'pengajuan_acc:' . $row['unit_pelaksana_periode_id']
        );
    }

    /**
     * Event 4: Publikasi pengumuman resmi periode (independen dari toggle SMTP Email).
     * Mengirim notifikasi baru untuk diterima/dipindahkan, atau notifikasi pembaruan bila
     * status/unit berubah dibanding notifikasi penetapan terakhir mahasiswa.
     *
     * @return array{new_count:int, update_count:int, skipped_count:int, total_sent:int}
     */
    public static function pushPengumumanPeriode(PDO $pdo, int $periodeId): array
    {
        $stats = [
            'new_count'     => 0,
            'update_count'  => 0,
            'skipped_count' => 0,
            'total_sent'    => 0,
        ];

        $stmt = $pdo->prepare("
            SELECT p.id, p.mahasiswa_id, p.periode_id, p.status, p.is_dipindahkan,
                   p.unit_pelaksana_periode_id,
                   e.nama AS nama_unit,
                   e_asal.nama AS nama_unit_asal,
                   pr.nama AS nama_periode
            FROM pendaftaran p
            JOIN periode pr ON p.periode_id = pr.id
            JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
            JOIN entitas_perusahaan e ON upp.entitas_id = e.id
            LEFT JOIN unit_pelaksana_periode upp_asal ON p.unit_pelaksana_periode_asal_id = upp_asal.id
            LEFT JOIN entitas_perusahaan e_asal ON upp_asal.entitas_id = e_asal.id
            WHERE p.periode_id = ?
              AND pr.pengumuman_dibuka = 1
              AND p.status IN ('diterima', 'dipindahkan')
        ");
        $stmt->execute([$periodeId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $outcome = self::syncPenetapanForRow($pdo, $row);
            if ($outcome === 'new') {
                $stats['new_count']++;
                $stats['total_sent']++;
            } elseif ($outcome === 'update') {
                $stats['update_count']++;
                $stats['total_sent']++;
            } else {
                $stats['skipped_count']++;
            }
        }

        return $stats;
    }

    /**
     * Event 5: Sinkronisasi notifikasi penetapan untuk 1 pendaftaran apabila pengumuman periode SUDAH dibuka.
     * Aman dipanggil dari PenetapanHelper (diam total bila pengumuman_dibuka = 0).
     */
    public static function syncPenetapanJikaPengumumanDibuka(PDO $pdo, int $pendaftaranId): string
    {
        $stmt = $pdo->prepare("
            SELECT p.id, p.mahasiswa_id, p.periode_id, p.status, p.is_dipindahkan,
                   p.unit_pelaksana_periode_id,
                   e.nama AS nama_unit,
                   e_asal.nama AS nama_unit_asal,
                   pr.nama AS nama_periode,
                   pr.pengumuman_dibuka
            FROM pendaftaran p
            JOIN periode pr ON p.periode_id = pr.id
            JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
            JOIN entitas_perusahaan e ON upp.entitas_id = e.id
            LEFT JOIN unit_pelaksana_periode upp_asal ON p.unit_pelaksana_periode_asal_id = upp_asal.id
            LEFT JOIN entitas_perusahaan e_asal ON upp_asal.entitas_id = e_asal.id
            WHERE p.id = ?
            LIMIT 1
        ");
        $stmt->execute([$pendaftaranId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || (int)($row['pengumuman_dibuka'] ?? 0) !== 1) {
            return 'gated';
        }
        if (!in_array($row['status'], ['diterima', 'dipindahkan'], true)) {
            return 'skipped';
        }

        return self::syncPenetapanForRow($pdo, $row);
    }

    /**
     * Bandingkan ref_hash penetapan terakhir; buat notifikasi baru / pembaruan jika belum ada atau berubah.
     */
    private static function syncPenetapanForRow(PDO $pdo, array $row): string
    {
        $pendaftaranId = (int)$row['id'];
        $mahasiswaId = (int)$row['mahasiswa_id'];
        $periodeId = (int)$row['periode_id'];
        $uppId = (int)$row['unit_pelaksana_periode_id'];
        $status = (string)$row['status'];
        $isDipindah = ((int)($row['is_dipindahkan'] ?? 0) === 1) || $status === 'dipindahkan';

        $newHash = self::buildPenetapanRefHash($status, $uppId, $isDipindah);

        $stmtLast = $pdo->prepare("
            SELECT ref_hash
            FROM notifikasi
            WHERE mahasiswa_id = ?
              AND ref_tipe = 'pengumuman_penetapan'
              AND ref_id = ?
              AND status = 'tayang'
            ORDER BY id DESC
            LIMIT 1
        ");
        $stmtLast->execute([$mahasiswaId, $pendaftaranId]);
        $lastHash = $stmtLast->fetchColumn();

        if ($lastHash !== false && $lastHash === $newHash) {
            return 'skipped';
        }

        $isUpdate = ($lastHash !== false);
        $namaUnit = (string)($row['nama_unit'] ?? '-');
        $namaAsal = trim((string)($row['nama_unit_asal'] ?? ''));
        $namaPeriode = (string)($row['nama_periode'] ?? 'Periode Aktif');

        if ($isDipindah) {
            $judul = $isUpdate
                ? "Pembaruan Penempatan Magang: Dipindahkan ke {$namaUnit}"
                : "Pengumuman Magang: Anda Ditempatkan di {$namaUnit}";
            $asalNote = ($namaAsal !== '' && $namaAsal !== $namaUnit)
                ? " (sebelumnya mendaftar di {$namaAsal})"
                : '';
            $isi = "Penetapan magang Anda pada periode {$namaPeriode} telah dipublikasikan. Anda ditempatkan di {$namaUnit}{$asalNote}.\n\nSilakan buka halaman Riwayat & Pengumuman untuk melihat kontak PIC Narahubung dan mengunduh Surat Pengantar Mahasiswa.";
        } else {
            $judul = $isUpdate
                ? "Pembaruan Penetapan Magang: Diterima di {$namaUnit}"
                : "Selamat, Anda Diterima Magang di {$namaUnit}";
            $isi = "Hasil seleksi magang periode {$namaPeriode} telah resmi dipublikasikan. Anda ditetapkan diterima di {$namaUnit}.\n\nBuka halaman Riwayat & Pengumuman untuk melihat kontak PIC Narahubung dan mengunduh Surat Pengantar Mahasiswa.";
        }

        self::insertSystemNotif(
            $pdo,
            $mahasiswaId,
            'pengumuman',
            $judul,
            $isi,
            'Buka Pengumuman & Surat Pengantar',
            '/status.html',
            $periodeId,
            'pengumuman_penetapan',
            $pendaftaranId,
            $newHash
        );

        return $isUpdate ? 'update' : 'new';
    }
}
