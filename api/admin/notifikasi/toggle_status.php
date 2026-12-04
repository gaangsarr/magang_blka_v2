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

Auth::requireBlkaApi();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

Auth::requireCsrfApi();

$body = json_decode(file_get_contents('php://input'), true);
$id = is_array($body) ? (int)($body['id'] ?? 0) : 0;
$nextStatus = is_array($body) ? strtolower(trim((string)($body['status'] ?? ''))) : '';

if ($id <= 0 || !in_array($nextStatus, NotifikasiHelper::STATUSES, true)) {
    http_response_code(400);
    echo json_encode(['error' => 'ID pengumuman dan status baru yang valid wajib diisi.']);
    exit;
}

try {
    $pdo = Database::getInstance();

    $stmt = $pdo->prepare("SELECT id, sumber, judul, status, published_at FROM notifikasi WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row || $row['sumber'] !== 'admin') {
        http_response_code(404);
        echo json_encode(['error' => 'Pengumuman tidak ditemukan.']);
        exit;
    }

    $publishedAt = $row['published_at'];
    if ($nextStatus === 'tayang' && empty($publishedAt)) {
        $publishedAt = date('Y-m-d H:i:s');
    }

    $pdo->prepare("UPDATE notifikasi SET status = ?, published_at = ?, updated_at = NOW() WHERE id = ?")
        ->execute([$nextStatus, $publishedAt, $id]);

    $adminId = Auth::getAdminId();
    $pdo->prepare("
        INSERT INTO log_aktivitas (admin_id, aksi, entitas_tipe, entitas_id, detail_json, ip_address, created_at)
        VALUES (?, 'toggle_status_notifikasi', 'notifikasi', ?, ?, ?, NOW())
    ")->execute([
        $adminId > 0 ? $adminId : null,
        $id,
        json_encode([
            'judul'       => $row['judul'],
            'status_lama' => $row['status'],
            'status_baru' => $nextStatus,
        ], JSON_UNESCAPED_UNICODE),
        Auth::getClientIp(),
    ]);

    $label = match ($nextStatus) {
        'tayang'   => 'ditayangkan',
        'nonaktif' => 'dinonaktifkan',
        default    => 'dipindahkan ke draft',
    };

    echo json_encode([
        'ok'      => true,
        'id'      => $id,
        'status'  => $nextStatus,
        'message' => "Pengumuman berhasil {$label}.",
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal mengubah status pengumuman.')]);
}
