<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Database;
use App\Auth;
use App\PengajuanHelper;
use App\PeriodeHelper;
use App\ReservasiHelper;

$root = dirname(__DIR__, 2);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
Auth::requireMahasiswaApi();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan. Gunakan GET.']);
    exit;
}

try {
    $pdo = Database::getInstance();
    $mhs = Auth::getMahasiswa();
    $mhsId = (int)(Auth::getMahasiswaId() ?? 0);
    $mhsJurusanId = (int)($mhs['jurusan_id'] ?? 0);
    if (!$mhsJurusanId && $mhsId > 0) {
        $stmtM = $pdo->prepare("SELECT jurusan_id FROM mahasiswa WHERE id = ?");
        $stmtM->execute([$mhsId]);
        $mhsJurusanId = (int)$stmtM->fetchColumn();
    }

    $hasDomisili = isset($mhs['latitude'], $mhs['longitude'])
        && $mhs['latitude'] !== '' && $mhs['longitude'] !== ''
        && is_numeric($mhs['latitude']) && is_numeric($mhs['longitude'])
        && !((float)$mhs['latitude'] === 0.0 && (float)$mhs['longitude'] === 0.0);
    $mhsLat = $hasDomisili ? (float)$mhs['latitude'] : null;
    $mhsLng = $hasDomisili ? (float)$mhs['longitude'] : null;

    // 1. Hanya gunakan periode yang benar-benar sedang 'dibuka' dan belum kedaluwarsa (jangan bocorkan draft 'persiapan')
    $stmtPeriode = $pdo->query("
        SELECT id, nama, status, tanggal_mulai, tanggal_selesai, jam_selesai
        FROM periode
        WHERE status = 'dibuka'
        ORDER BY id DESC
        LIMIT 1
    ");
    $periodeAktif = $stmtPeriode->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($periodeAktif && PeriodeHelper::isPeriodeExpired([
        'tanggal_selesai' => $periodeAktif['tanggal_selesai'] ?? null,
        'jam_selesai'     => $periodeAktif['jam_selesai'] ?? null,
    ])) {
        PeriodeHelper::closeExpiredPeriodes($pdo);
        $periodeAktif = null;
    }
    $periodeId = $periodeAktif ? (int)$periodeAktif['id'] : 0;

    // Bersihkan reservasi kadaluarsa (maks 1x tiap 15 detik) agar sisa kuota live akurat
    if ($periodeId > 0) {
        try {
            ReservasiHelper::cleanupExpiredIfDue($pdo, 15);
        } catch (\Throwable $_) {}
    }

    // Kumpulkan unit yang pernah menolak mahasiswa ini pada periode aktif
    $rejectedUppIds = [];
    if ($periodeId > 0 && $mhsId > 0) {
        $stmtRej = $pdo->prepare("
            SELECT unit_pelaksana_periode_id FROM pendaftaran
            WHERE mahasiswa_id = ? AND periode_id = ? AND status = 'ditolak' AND unit_pelaksana_periode_id IS NOT NULL
            UNION
            SELECT unit_pelaksana_periode_id FROM pendaftaran_histori_penolakan
            WHERE mahasiswa_id = ? AND periode_id = ? AND unit_pelaksana_periode_id IS NOT NULL
        ");
        $stmtRej->execute([$mhsId, $periodeId, $mhsId, $periodeId]);
        $rejectedUppIds = array_map('intval', $stmtRej->fetchAll(PDO::FETCH_COLUMN));
    }

    $pengajuanSettings = PengajuanHelper::getSettings($pdo);
    $pengajuanAktif = (bool)$pengajuanSettings['aktif'];

    // 2. Parameter filter & pagination
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = min(50, max(1, (int)($_GET['per_page'] ?? 20)));
    $offset = ($page - 1) * $perPage;

    $search = trim((string)($_GET['search'] ?? ''));
    $wilayahId = isset($_GET['wilayah_id']) && $_GET['wilayah_id'] !== '' ? (int)$_GET['wilayah_id'] : 0;
    $tipe = trim((string)($_GET['tipe'] ?? ''));
    $statusPeriode = trim((string)($_GET['status_periode'] ?? 'all'));
    $includeWilayah = !isset($_GET['include_wilayah']) || $_GET['include_wilayah'] !== '0';

    $allowedTipe = ['holding', 'subholding', 'anak_perusahaan', 'unit_induk', 'unit_pelaksana', 'unit_layanan'];
    if ($tipe !== '' && !in_array($tipe, $allowedTipe, true)) {
        $tipe = '';
    }

    // 3. WHERE clauses (selalu sembunyikan entitas uji coba DUMMY)
    $where = [
        'e.aktif = 1',
        "UPPER(e.nama) NOT LIKE '%DUMMY%'",
        "(p1.id IS NULL OR UPPER(p1.nama) NOT LIKE '%DUMMY%')",
    ];
    $params = [];

    if ($search !== '') {
        $where[] = '(e.nama LIKE :s1 OR e.singkatan LIKE :s2 OR e.alamat LIKE :s3 OR p1.nama LIKE :s4)';
        $wild = '%' . $search . '%';
        $params[':s1'] = $wild;
        $params[':s2'] = $wild;
        $params[':s3'] = $wild;
        $params[':s4'] = $wild;
    }

    if ($wilayahId > 0) {
        $where[] = '(e.id = :w1 OR e.parent_id = :w2 OR p1.parent_id = :w3 OR p2.parent_id = :w4)';
        $params[':w1'] = $wilayahId;
        $params[':w2'] = $wilayahId;
        $params[':w3'] = $wilayahId;
        $params[':w4'] = $wilayahId;
    }

    if ($tipe !== '') {
        $where[] = 'e.tipe = :tipe';
        $params[':tipe'] = $tipe;
    }

    $sisaEfektifExpr = "CASE WHEN upp.tipe_kuota = 'breakdown'
        THEN LEAST(IFNULL(upj.kuota_tersisa, 0), IFNULL(upp.kuota_tersisa, 0))
        ELSE IFNULL(upp.kuota_tersisa, 0) END";

    if ($periodeId > 0) {
        if ($statusPeriode === 'tersedia' || $statusPeriode === 'membuka') {
            $where[] = "(upp.id IS NOT NULL AND upp.kuota_total > 0 AND upj.jurusan_id IS NOT NULL AND ({$sisaEfektifExpr}) > 0)";
        } elseif ($statusPeriode === 'penuh') {
            $where[] = "(upp.id IS NOT NULL AND upp.kuota_total > 0 AND upj.jurusan_id IS NOT NULL AND ({$sisaEfektifExpr}) <= 0)";
        } elseif ($statusPeriode === 'prodi_tidak_sesuai') {
            $where[] = '(upp.id IS NOT NULL AND upp.kuota_total > 0 AND upj.jurusan_id IS NULL)';
        } elseif ($statusPeriode === 'tidak_menerima') {
            $where[] = '(upp.id IS NULL OR upp.kuota_total <= 0)';
        }
    }

    $whereSql = implode(' AND ', $where);

    $baseJoins = "
        FROM entitas_perusahaan e
        LEFT JOIN entitas_perusahaan p1 ON e.parent_id = p1.id
        LEFT JOIN entitas_perusahaan p2 ON p1.parent_id = p2.id
        LEFT JOIN unit_pelaksana_periode upp
            ON upp.entitas_id = e.id AND upp.periode_id = :pid AND upp.aktif = 1
        LEFT JOIN unit_periode_jurusan upj
            ON upj.unit_pelaksana_periode_id = upp.id AND upj.jurusan_id = :mhs_jur_id
    ";

    // 4. Total filtered count
    $stmtCount = $pdo->prepare("SELECT COUNT(*) {$baseJoins} WHERE {$whereSql}");
    $stmtCount->bindValue(':pid', $periodeId, PDO::PARAM_INT);
    $stmtCount->bindValue(':mhs_jur_id', $mhsJurusanId, PDO::PARAM_INT);
    foreach ($params as $k => $v) {
        $stmtCount->bindValue($k, $v);
    }
    $stmtCount->execute();
    $totalItems = (int)$stmtCount->fetchColumn();

    // 5. Fetch paginated rows (urutan: Membuka -> Kuota Penuh -> Tidak Menerima, lalu jarak terdekat jika domisili terisi)
    $jarakSelectSql = $hasDomisili
        ? "CASE WHEN e.latitude IS NOT NULL AND e.longitude IS NOT NULL THEN
                6371 * ACOS(LEAST(1.0, GREATEST(-1.0,
                    COS(RADIANS(:lat1)) * COS(RADIANS(e.latitude)) *
                    COS(RADIANS(e.longitude) - RADIANS(:lng)) +
                    SIN(RADIANS(:lat2)) * SIN(RADIANS(e.latitude))
                )))
            ELSE NULL END AS jarak_km,
            CASE WHEN e.latitude IS NOT NULL AND e.longitude IS NOT NULL THEN 0 ELSE 1 END AS jarak_null_rank,"
        : "NULL AS jarak_km,
            1 AS jarak_null_rank,";

    $orderBySql = $hasDomisili
        ? "ORDER BY status_rank ASC, jarak_null_rank ASC, jarak_km ASC, sisa_efektif_sort DESC, e.nama ASC"
        : "ORDER BY status_rank ASC, sisa_efektif_sort DESC, e.nama ASC";

    $sql = "
        SELECT
            e.id,
            e.nama,
            e.singkatan,
            e.tipe,
            e.alamat,
            p1.nama AS parent_nama,
            p1.tipe AS parent_tipe,
            p2.nama AS grandparent_nama,
            p2.tipe AS grandparent_tipe,
            upp.id AS upp_id,
            upp.tipe_kuota,
            upp.kuota_total,
            upp.kuota_tersisa,
            upj.jurusan_id AS upj_jurusan_id,
            upj.kuota_total AS kuota_prodi_total,
            upj.kuota_tersisa AS kuota_prodi_tersisa,
            {$jarakSelectSql}
            CASE
                WHEN :pid_rank = 0 THEN 3
                WHEN upp.id IS NOT NULL AND upp.kuota_total > 0 AND upj.jurusan_id IS NOT NULL AND ({$sisaEfektifExpr}) > 0 THEN 1
                WHEN upp.id IS NOT NULL AND upp.kuota_total > 0 THEN 2
                ELSE 3
            END AS status_rank,
            CASE
                WHEN :pid_sort = 0 THEN 0
                WHEN upp.id IS NOT NULL AND upp.kuota_total > 0 AND upj.jurusan_id IS NOT NULL THEN GREATEST(0, {$sisaEfektifExpr})
                ELSE 0
            END AS sisa_efektif_sort
        {$baseJoins}
        WHERE {$whereSql}
        {$orderBySql}
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':pid', $periodeId, PDO::PARAM_INT);
    $stmt->bindValue(':pid_rank', $periodeId, PDO::PARAM_INT);
    $stmt->bindValue(':pid_sort', $periodeId, PDO::PARAM_INT);
    $stmt->bindValue(':mhs_jur_id', $mhsJurusanId, PDO::PARAM_INT);
    if ($hasDomisili) {
        $stmt->bindValue(':lat1', (string)$mhsLat);
        $stmt->bindValue(':lat2', (string)$mhsLat);
        $stmt->bindValue(':lng', (string)$mhsLng);
    }
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $formatted = [];
    foreach ($rows as $r) {
        // Tampilkan grandparent (Unit Induk/Subholding) hanya jika berbeda dari parent langsung & bukan root PT PLN (Persero) biasa
        $naungan = null;
        if (!empty($r['grandparent_nama']) && in_array($r['grandparent_tipe'], ['unit_induk', 'subholding', 'anak_perusahaan'], true)) {
            $naungan = $r['grandparent_nama'];
        }

        if ($periodeId === 0) {
            $formatted[] = [
                'id'                  => (int)$r['id'],
                'upp_id'              => null,
                'nama'                => (string)$r['nama'],
                'singkatan'           => $r['singkatan'] ?: null,
                'tipe'                => (string)$r['tipe'],
                'parent_nama'         => $r['parent_nama'] ?: null,
                'naungan_nama'        => $naungan,
                'alamat'              => $r['alamat'] ?: null,
                'jarak_km'            => ($hasDomisili && $r['jarak_km'] !== null) ? round((float)$r['jarak_km'], 2) : null,
                'status_periode'      => 'belum_ada_periode',
                'status_kuota'        => 'belum_ada_periode',
                'unit_menerima'       => false,
                'is_prodi_luar'       => false,
                'is_rejected_before'  => false,
                'sisa_kuota_efektif'  => null,
                'total_kuota_efektif' => null,
            ];
            continue;
        }

        $uppIdInt = !empty($r['upp_id']) ? (int)$r['upp_id'] : 0;
        $kuotaTotal = (int)($r['kuota_total'] ?? 0);
        $kuotaTersisa = (int)($r['kuota_tersisa'] ?? 0);
        $tipeKuota = (string)($r['tipe_kuota'] ?? 'keseluruhan');
        $unitMenerima = ($uppIdInt > 0 && $kuotaTotal > 0);
        $hasProdi = !empty($r['upj_jurusan_id']);
        $isRejectedBefore = ($uppIdInt > 0 && in_array($uppIdInt, $rejectedUppIds, true));

        $prodiTotal = $r['kuota_prodi_total'] !== null ? (int)$r['kuota_prodi_total'] : null;
        $prodiSisa = $r['kuota_prodi_tersisa'] !== null ? (int)$r['kuota_prodi_tersisa'] : null;

        if ($unitMenerima && $hasProdi) {
            $totalEfektif = ($tipeKuota === 'breakdown' && $prodiTotal !== null) ? $prodiTotal : $kuotaTotal;
            $sisaEfektif = ($tipeKuota === 'breakdown' && $prodiSisa !== null)
                ? max(0, min($prodiSisa, $kuotaTersisa))
                : max(0, $kuotaTersisa);
        } elseif ($unitMenerima) {
            $totalEfektif = $kuotaTotal;
            $sisaEfektif = 0;
        } else {
            $totalEfektif = 0;
            $sisaEfektif = 0;
        }

        if ($isRejectedBefore) {
            $statusKuota = 'ditolak_sebelumnya';
        } elseif (!$unitMenerima) {
            $statusKuota = 'tidak_menerima';
        } elseif (!$hasProdi) {
            $statusKuota = 'prodi_tidak_sesuai';
        } elseif ($sisaEfektif > 0) {
            $statusKuota = 'tersedia';
        } else {
            $statusKuota = 'penuh';
        }

        $formatted[] = [
            'id'                  => (int)$r['id'],
            'upp_id'              => $uppIdInt > 0 ? $uppIdInt : null,
            'nama'                => (string)$r['nama'],
            'singkatan'           => $r['singkatan'] ?: null,
            'tipe'                => (string)$r['tipe'],
            'parent_nama'         => $r['parent_nama'] ?: null,
            'naungan_nama'        => $naungan,
            'alamat'              => $r['alamat'] ?: null,
            'jarak_km'            => ($hasDomisili && $r['jarak_km'] !== null) ? round((float)$r['jarak_km'], 2) : null,
            'status_periode'      => $statusKuota,
            'status_kuota'        => $statusKuota,
            'unit_menerima'       => $unitMenerima,
            'is_prodi_luar'       => ($unitMenerima && !$hasProdi),
            'is_rejected_before'  => $isRejectedBefore,
            'sisa_kuota_efektif'  => $sisaEfektif,
            'total_kuota_efektif' => $totalEfektif,
        ];
    }

    // 6. Opsi dropdown Wilayah Kerja / Unit Induk (hanya dikirim saat diminta agar hemat payload)
    $wilayahOptions = null;
    if ($includeWilayah) {
        $stmtWil = $pdo->query("
            SELECT id, nama, singkatan, tipe
            FROM entitas_perusahaan
            WHERE aktif = 1
              AND UPPER(nama) NOT LIKE '%DUMMY%'
              AND tipe IN ('holding', 'subholding', 'anak_perusahaan', 'unit_induk')
            ORDER BY FIELD(tipe, 'unit_induk', 'subholding', 'anak_perusahaan', 'holding'), nama ASC
        ");
        $wilayahOptions = $stmtWil->fetchAll(PDO::FETCH_ASSOC);
        foreach ($wilayahOptions as &$w) {
            $w['id'] = (int)$w['id'];
        }
        unset($w);
    }

    $response = [
        'ok'              => true,
        'periode_aktif'   => $periodeAktif ? [
            'id'     => (int)$periodeAktif['id'],
            'nama'   => (string)$periodeAktif['nama'],
            'status' => (string)$periodeAktif['status'],
        ] : null,
        'pengajuan_aktif' => $pengajuanAktif,
        'has_domisili'    => $hasDomisili,
        'data'            => $formatted,
        'pagination'      => [
            'page'        => $page,
            'per_page'    => $perPage,
            'total_items' => $totalItems,
            'total_pages' => max(1, (int)ceil($totalItems / $perPage)),
        ],
    ];

    if ($wilayahOptions !== null) {
        $response['wilayah_options'] = $wilayahOptions;
    }

    echo json_encode($response, JSON_UNESCAPED_UNICODE);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal memuat direktori unit PLN.')]);
}
