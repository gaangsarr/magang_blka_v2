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

Auth::requireBlkaApi();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

$status   = strtolower(trim((string)($_GET['status'] ?? 'all')));
$kategori = strtolower(trim((string)($_GET['kategori'] ?? 'all')));
$search   = trim((string)($_GET['search'] ?? ''));
$page     = max(1, (int)($_GET['page'] ?? 1));
$limit    = 15;
$offset   = ($page - 1) * $limit;

if ($status !== 'all' && !in_array($status, NotifikasiHelper::STATUSES, true)) {
    $status = 'all';
}
if ($kategori !== 'all' && !in_array($kategori, NotifikasiHelper::CATEGORIES, true)) {
    $kategori = 'all';
}

try {
    $pdo = Database::getInstance();

    // 1. KPI ringkas untuk pengumuman manual Admin BLKA
    $kpiRow = $pdo->query("
        SELECT
            COUNT(*) AS total_all,
            SUM(CASE WHEN status = 'tayang' AND (expired_at IS NULL OR expired_at > NOW()) THEN 1 ELSE 0 END) AS tayang_aktif,
            SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) AS total_draft,
            SUM(CASE WHEN status = 'nonaktif' THEN 1 ELSE 0 END) AS total_nonaktif,
            SUM(CASE WHEN is_pinned = 1 AND status = 'tayang' THEN 1 ELSE 0 END) AS total_pinned
        FROM notifikasi
        WHERE sumber = 'admin'
    ")->fetch(PDO::FETCH_ASSOC);

    $totalDibaca = (int)$pdo->query("
        SELECT COUNT(*)
        FROM notifikasi_baca nb
        JOIN notifikasi n ON nb.notifikasi_id = n.id
        WHERE n.sumber = 'admin'
    ")->fetchColumn();

    // 2. Query filter tabel
    $where = ["n.sumber = 'admin'"];
    $params = [];

    if ($status !== 'all') {
        $where[] = 'n.status = :status';
        $params[':status'] = $status;
    }
    if ($kategori !== 'all') {
        $where[] = 'n.kategori = :kategori';
        $params[':kategori'] = $kategori;
    }
    if ($search !== '') {
        $where[] = '(n.judul LIKE :s1 OR n.isi LIKE :s2 OR COALESCE(n.target_nilai, \'\') LIKE :s3)';
        $params[':s1'] = "%{$search}%";
        $params[':s2'] = "%{$search}%";
        $params[':s3'] = "%{$search}%";
    }

    $whereSql = implode(' AND ', $where);

    $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM notifikasi n WHERE {$whereSql}");
    $stmtCount->execute($params);
    $totalItems = (int)$stmtCount->fetchColumn();
    $totalPages = max(1, (int)ceil($totalItems / $limit));
    if ($page > $totalPages) {
        $page = $totalPages;
        $offset = ($page - 1) * $limit;
    }

    $sql = "
        SELECT n.*,
               a.nama AS author_nama,
               COALESCE(rc.read_count, 0) AS read_count
        FROM notifikasi n
        LEFT JOIN admin a ON n.created_by = a.id
        LEFT JOIN (
            SELECT notifikasi_id, COUNT(*) AS read_count
            FROM notifikasi_baca
            GROUP BY notifikasi_id
        ) rc ON rc.notifikasi_id = n.id
        WHERE {$whereSql}
        ORDER BY n.is_pinned DESC, COALESCE(n.published_at, n.created_at) DESC, n.id DESC
        LIMIT {$limit} OFFSET {$offset}
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $nowTs = time();
    $items = [];
    foreach ($rows as $r) {
        $isExpired = !empty($r['expired_at']) && strtotime((string)$r['expired_at']) <= $nowTs;
        $targetDecoded = !empty($r['target_nilai']) ? json_decode((string)$r['target_nilai'], true) : null;
        $items[] = [
            'id'              => (int)$r['id'],
            'kategori'        => $r['kategori'],
            'kategori_label'  => NotifikasiHelper::CATEGORY_LABELS[$r['kategori']] ?? ucfirst($r['kategori']),
            'judul'           => $r['judul'],
            'isi'             => $r['isi'],
            'tautan_label'    => $r['tautan_label'],
            'tautan_url'      => $r['tautan_url'],
            'is_pinned'       => (int)$r['is_pinned'] === 1,
            'status'          => $r['status'],
            'is_expired'      => $isExpired,
            'target_tipe'     => $r['target_tipe'],
            'target_payload'  => is_array($targetDecoded) ? $targetDecoded : null,
            'target_summary'  => NotifikasiHelper::formatTargetSummary($r['target_tipe'], $r['target_nilai']),
            'periode_id'      => $r['periode_id'] !== null ? (int)$r['periode_id'] : null,
            'mahasiswa_id'    => $r['mahasiswa_id'] !== null ? (int)$r['mahasiswa_id'] : null,
            'expired_at'      => $r['expired_at'],
            'published_at'    => $r['published_at'],
            'created_at'      => $r['created_at'],
            'author_nama'     => $r['author_nama'] ?: 'Admin BLKA',
            'read_count'      => (int)$r['read_count'],
        ];
    }

    echo json_encode([
        'ok'  => true,
        'kpi' => [
            'total_all'      => (int)($kpiRow['total_all'] ?? 0),
            'tayang_aktif'   => (int)($kpiRow['tayang_aktif'] ?? 0),
            'total_draft'    => (int)($kpiRow['total_draft'] ?? 0),
            'total_nonaktif' => (int)($kpiRow['total_nonaktif'] ?? 0),
            'total_pinned'   => (int)($kpiRow['total_pinned'] ?? 0),
            'total_dibaca'   => $totalDibaca,
        ],
        'data' => $items,
        'pagination' => [
            'current_page' => $page,
            'total_pages'  => $totalPages,
            'total_items'  => $totalItems,
            'per_page'     => $limit,
        ],
        'csrf_token' => Auth::generateCsrfToken(),
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal memuat daftar pengumuman.')]);
}
