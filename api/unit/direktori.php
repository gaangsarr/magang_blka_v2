<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Database;
use App\Auth;
use App\PengajuanHelper;

$root = dirname(__DIR__, 2);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
Auth::requireMahasiswaApi();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan. Gunakan GET.']);
    exit;
}

try {
    $pdo = Database::getInstance();
    $mhs = Auth::getMahasiswa();
    $mhsJurusanId = (int)($mhs['jurusan_id'] ?? 0);

    $hasDomisili = isset($mhs['latitude'], $mhs['longitude'])
        && $mhs['latitude'] !== '' && $mhs['longitude'] !== ''
        && is_numeric($mhs['latitude']) && is_numeric($mhs['longitude'])
        && !((float)$mhs['latitude'] === 0.0 && (float)$mhs['longitude'] === 0.0);
    $mhsLat = $hasDomisili ? (float)$mhs['latitude'] : null;
    $mhsLng = $hasDomisili ? (float)$mhs['longitude'] : null;

    // 1. Hanya gunakan periode yang benar-benar sedang 'dibuka' (jangan bocorkan draft 'persiapan')
    $stmtPeriode = $pdo->query("
        SELECT id, nama, status, tanggal_mulai, tanggal_selesai
        FROM periode
        WHERE status = 'dibuka'
        ORDER BY id DESC
        LIMIT 1
    ");
    $periodeAktif = $stmtPeriode->fetch(PDO::FETCH_ASSOC) ?: null;
    $periodeId = $periodeAktif ? (int)$periodeAktif['id'] : 0;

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

    if ($periodeId > 0) {
        if ($statusPeriode === 'membuka') {
            $where[] = '(upp.id IS NOT NULL AND upp.kuota_total > 0 AND upp.kuota_tersisa > 0)';
        } elseif ($statusPeriode === 'penuh') {
            $where[] = '(upp.id IS NOT NULL AND upp.kuota_total > 0 AND upp.kuota_tersisa <= 0)';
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
        ? "ORDER BY status_rank ASC, jarak_null_rank ASC, jarak_km ASC, e.nama ASC"
        : "ORDER BY status_rank ASC, e.nama ASC";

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
            {$jarakSelectSql}
            CASE
                WHEN :pid_status = 0 THEN 'belum_ada_periode'
                WHEN upp.id IS NOT NULL AND upp.kuota_total > 0 AND upp.kuota_tersisa > 0 THEN 'membuka'
                WHEN upp.id IS NOT NULL AND upp.kuota_total > 0 AND upp.kuota_tersisa <= 0 THEN 'penuh'
                ELSE 'tidak_menerima'
            END AS status_periode,
            CASE
                WHEN :pid_rank = 0 THEN 3
                WHEN upp.id IS NOT NULL AND upp.kuota_total > 0 AND upp.kuota_tersisa > 0 THEN 1
                WHEN upp.id IS NOT NULL AND upp.kuota_total > 0 AND upp.kuota_tersisa <= 0 THEN 2
                ELSE 3
            END AS status_rank,
            CASE WHEN upj.jurusan_id IS NOT NULL THEN 1 ELSE 0 END AS prodi_cocok
        {$baseJoins}
        WHERE {$whereSql}
        {$orderBySql}
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':pid', $periodeId, PDO::PARAM_INT);
    $stmt->bindValue(':pid_status', $periodeId, PDO::PARAM_INT);
    $stmt->bindValue(':pid_rank', $periodeId, PDO::PARAM_INT);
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

        $st = (string)$r['status_periode'];
        $prodiCocok = ((int)$r['prodi_cocok']) === 1;

        $formatted[] = [
            'id'                => (int)$r['id'],
            'nama'              => (string)$r['nama'],
            'singkatan'         => $r['singkatan'] ?: null,
            'tipe'              => (string)$r['tipe'],
            'parent_nama'       => $r['parent_nama'] ?: null,
            'naungan_nama'      => $naungan,
            'alamat'            => $r['alamat'] ?: null,
            'jarak_km'          => ($hasDomisili && $r['jarak_km'] !== null) ? round((float)$r['jarak_km'], 2) : null,
            'status_periode'    => $st,
            'hanya_prodi_lain'  => ($st === 'membuka' && !$prodiCocok),
            'bisa_pengajuan'    => ($st === 'penuh' && $pengajuanAktif),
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
