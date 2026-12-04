<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Auth;
use App\Database;
use App\NotifikasiHelper;

$root = dirname(__DIR__, 3);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

Auth::requireMahasiswaApi();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

$kategori   = strtolower(trim((string)($_GET['kategori'] ?? 'all')));
$onlyUnread = !empty($_GET['only_unread']) && $_GET['only_unread'] !== '0';
$search     = trim((string)($_GET['search'] ?? ''));
$page       = max(1, (int)($_GET['page'] ?? 1));
$limit      = 15;
$offset     = ($page - 1) * $limit;

if ($kategori !== 'all' && !in_array($kategori, NotifikasiHelper::CATEGORIES, true)) {
    $kategori = 'all';
}

try {
    $pdo = Database::getInstance();
    $mahasiswaId = Auth::getMahasiswaId();
    $ctx = NotifikasiHelper::getMahasiswaContext($pdo, $mahasiswaId);

    // 1. Hitung ringkasan per kategori & total belum dibaca (sebelum filter kategori/search)
    $baseParams = [':read_mid_s' => $mahasiswaId];
    $baseWhere = NotifikasiHelper::buildVisibilityWhere($ctx, $baseParams);

    $sqlCat = "
        SELECT n.kategori,
               COUNT(*) AS total_cnt,
               SUM(CASE WHEN nb.notifikasi_id IS NULL THEN 1 ELSE 0 END) AS unread_cnt
        FROM notifikasi n
        LEFT JOIN periode pr_gate ON n.periode_id = pr_gate.id
        LEFT JOIN notifikasi_baca nb ON nb.notifikasi_id = n.id AND nb.mahasiswa_id = :read_mid_s
        WHERE {$baseWhere}
        GROUP BY n.kategori
    ";
    $stmtCat = $pdo->prepare($sqlCat);
    $stmtCat->execute($baseParams);
    $catRows = $stmtCat->fetchAll(PDO::FETCH_ASSOC);

    $categoryCounts = ['all' => 0];
    foreach (NotifikasiHelper::CATEGORIES as $c) {
        $categoryCounts[$c] = 0;
    }
    $totalAll = 0;
    $unreadAll = 0;
    foreach ($catRows as $cr) {
        $k = $cr['kategori'];
        $cnt = (int)$cr['total_cnt'];
        $unc = (int)$cr['unread_cnt'];
        $categoryCounts[$k] = $cnt;
        $totalAll += $cnt;
        $unreadAll += $unc;
    }
    $categoryCounts['all'] = $totalAll;

    // 2. Bangun filter query daftar utama
    $listParams = [':read_mid_l' => $mahasiswaId];
    $listWhere = NotifikasiHelper::buildVisibilityWhere($ctx, $listParams);
    $extraSql = '';

    if ($kategori !== 'all') {
        $extraSql .= ' AND n.kategori = :f_kat';
        $listParams[':f_kat'] = $kategori;
    }
    if ($onlyUnread) {
        $extraSql .= ' AND nb.notifikasi_id IS NULL';
    }
    if ($search !== '') {
        $extraSql .= ' AND (n.judul LIKE :f_s1 OR n.isi LIKE :f_s2)';
        $listParams[':f_s1'] = "%{$search}%";
        $listParams[':f_s2'] = "%{$search}%";
    }

    $sqlCount = "
        SELECT COUNT(*)
        FROM notifikasi n
        LEFT JOIN periode pr_gate ON n.periode_id = pr_gate.id
        LEFT JOIN notifikasi_baca nb ON nb.notifikasi_id = n.id AND nb.mahasiswa_id = :read_mid_l
        WHERE {$listWhere} {$extraSql}
    ";
    $stmtCount = $pdo->prepare($sqlCount);
    $stmtCount->execute($listParams);
    $filteredTotal = (int)$stmtCount->fetchColumn();
    $totalPages = max(1, (int)ceil($filteredTotal / $limit));
    if ($page > $totalPages) {
        $page = $totalPages;
        $offset = ($page - 1) * $limit;
    }

    $sqlData = "
        SELECT n.id, n.sumber, n.kategori, n.judul, n.isi,
               n.tautan_label, n.tautan_url, n.is_pinned,
               COALESCE(n.published_at, n.created_at) AS waktu_tayang,
               n.expired_at,
               nb.read_at
        FROM notifikasi n
        LEFT JOIN periode pr_gate ON n.periode_id = pr_gate.id
        LEFT JOIN notifikasi_baca nb ON nb.notifikasi_id = n.id AND nb.mahasiswa_id = :read_mid_l
        WHERE {$listWhere} {$extraSql}
        ORDER BY n.is_pinned DESC, COALESCE(n.published_at, n.created_at) DESC, n.id DESC
        LIMIT {$limit} OFFSET {$offset}
    ";
    $stmtData = $pdo->prepare($sqlData);
    $stmtData->execute($listParams);
    $rows = $stmtData->fetchAll(PDO::FETCH_ASSOC);

    $items = [];
    foreach ($rows as $r) {
        $items[] = [
            'id'             => (int)$r['id'],
            'sumber'         => $r['sumber'],
            'sumber_label'   => $r['sumber'] === 'admin' ? 'BLKA ITPLN' : 'Sistem INTERN',
            'kategori'       => $r['kategori'],
            'kategori_label' => NotifikasiHelper::CATEGORY_LABELS[$r['kategori']] ?? ucfirst($r['kategori']),
            'judul'          => $r['judul'],
            'isi'            => $r['isi'],
            'tautan_label'   => $r['tautan_label'],
            'tautan_url'     => $r['tautan_url'],
            'is_pinned'      => (int)$r['is_pinned'] === 1,
            'is_read'        => !empty($r['read_at']),
            'read_at'        => $r['read_at'],
            'waktu_tayang'   => $r['waktu_tayang'],
            'expired_at'     => $r['expired_at'],
        ];
    }

    echo json_encode([
        'ok'              => true,
        'unread_count'    => $unreadAll,
        'total_all'       => $totalAll,
        'category_counts' => $categoryCounts,
        'data'            => $items,
        'pagination'      => [
            'current_page' => $page,
            'total_pages'  => $totalPages,
            'total_items'  => $filteredTotal,
            'per_page'     => $limit,
        ],
        'csrf_token'      => Auth::generateCsrfToken(),
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal memuat daftar notifikasi.')]);
}
