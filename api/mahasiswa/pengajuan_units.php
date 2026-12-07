<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Database;
use App\Auth;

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

    // Cek periode dibuka untuk menampilkan konteks status kuota unit (informatif saja, semua unit bisa dipilih)
    $stmtPeriode = $pdo->query("
        SELECT id, nama
        FROM periode
        WHERE status = 'dibuka'
        ORDER BY id DESC
        LIMIT 1
    ");
    $periodeAktif = $stmtPeriode->fetch(PDO::FETCH_ASSOC) ?: null;
    $periodeId = $periodeAktif ? (int)$periodeAktif['id'] : 0;

    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = min(50, max(1, (int)($_GET['per_page'] ?? 15)));
    $offset = ($page - 1) * $perPage;

    $search = trim((string)($_GET['search'] ?? ''));
    $wilayahId = isset($_GET['wilayah_id']) && $_GET['wilayah_id'] !== '' ? (int)$_GET['wilayah_id'] : 0;
    $includeWilayah = !isset($_GET['include_wilayah']) || $_GET['include_wilayah'] !== '0';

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

    $whereSql = implode(' AND ', $where);

    $baseJoins = "
        FROM entitas_perusahaan e
        LEFT JOIN entitas_perusahaan p1 ON e.parent_id = p1.id
        LEFT JOIN entitas_perusahaan p2 ON p1.parent_id = p2.id
        LEFT JOIN unit_pelaksana_periode upp
            ON upp.entitas_id = e.id AND upp.periode_id = :pid
    ";

    $stmtCount = $pdo->prepare("SELECT COUNT(*) {$baseJoins} WHERE {$whereSql}");
    $stmtCount->bindValue(':pid', $periodeId, PDO::PARAM_INT);
    foreach ($params as $k => $v) {
        $stmtCount->bindValue($k, $v);
    }
    $stmtCount->execute();
    $totalItems = (int)$stmtCount->fetchColumn();

    $sql = "
        SELECT
            e.id AS entitas_id,
            e.nama,
            e.singkatan,
            e.tipe,
            e.alamat,
            p1.nama AS parent_nama,
            upp.id AS upp_id,
            upp.kuota_total,
            upp.kuota_tersisa,
            upp.aktif AS upp_aktif,
            CASE
                WHEN upp.id IS NOT NULL AND upp.aktif = 1 AND upp.kuota_total > 0 AND upp.kuota_tersisa > 0 THEN 'membuka'
                WHEN upp.id IS NOT NULL AND upp.aktif = 1 AND upp.kuota_total > 0 AND upp.kuota_tersisa <= 0 THEN 'penuh'
                ELSE 'kuota_nol'
            END AS status_periode,
            CASE
                WHEN upp.id IS NOT NULL AND upp.aktif = 1 AND upp.kuota_total > 0 AND upp.kuota_tersisa > 0 THEN 1
                WHEN upp.id IS NOT NULL AND upp.aktif = 1 AND upp.kuota_total > 0 AND upp.kuota_tersisa <= 0 THEN 2
                ELSE 3
            END AS sort_rank
        {$baseJoins}
        WHERE {$whereSql}
        ORDER BY sort_rank ASC, e.nama ASC
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':pid', $periodeId, PDO::PARAM_INT);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            'entitas_id'     => (int)$r['entitas_id'],
            'upp_id'         => !empty($r['upp_id']) ? (int)$r['upp_id'] : null,
            'nama'           => (string)$r['nama'],
            'singkatan'      => $r['singkatan'] ?: null,
            'tipe'           => (string)$r['tipe'],
            'parent_nama'    => $r['parent_nama'] ?: null,
            'alamat'         => $r['alamat'] ?: null,
            'kuota_total'    => $r['kuota_total'] !== null ? (int)$r['kuota_total'] : 0,
            'kuota_tersisa'  => $r['kuota_tersisa'] !== null ? (int)$r['kuota_tersisa'] : 0,
            'status_periode' => (string)$r['status_periode'],
        ];
    }

    $response = [
        'ok'         => true,
        'data'       => $rows,
        'pagination' => [
            'page'        => $page,
            'per_page'    => $perPage,
            'total_items' => $totalItems,
            'total_pages' => max(1, (int)ceil($totalItems / $perPage)),
        ],
    ];

    if ($includeWilayah) {
        $stmtWil = $pdo->query("
            SELECT id, nama, singkatan, tipe
            FROM entitas_perusahaan
            WHERE aktif = 1
              AND UPPER(nama) NOT LIKE '%DUMMY%'
              AND tipe IN ('holding', 'subholding', 'anak_perusahaan', 'unit_induk')
            ORDER BY FIELD(tipe, 'unit_induk', 'subholding', 'anak_perusahaan', 'holding'), nama ASC
        ");
        $wilOpts = $stmtWil->fetchAll(PDO::FETCH_ASSOC);
        foreach ($wilOpts as &$w) {
            $w['id'] = (int)$w['id'];
        }
        unset($w);
        $response['wilayah_options'] = $wilOpts;
    }

    echo json_encode($response, JSON_UNESCAPED_UNICODE);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal memuat daftar unit PLN.')]);
}
