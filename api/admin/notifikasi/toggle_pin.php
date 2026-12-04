<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Auth;
use App\Database;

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

if ($id <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'ID pengumuman wajib diisi.']);
    exit;
}

try {
    $pdo = Database::getInstance();

    $stmt = $pdo->prepare("SELECT id, sumber, judul, is_pinned FROM notifikasi WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row || $row['sumber'] !== 'admin') {
        http_response_code(404);
        echo json_encode(['error' => 'Pengumuman tidak ditemukan.']);
        exit;
    }

    $nextPin = ((int)$row['is_pinned'] === 1) ? 0 : 1;
    $pdo->prepare("UPDATE notifikasi SET is_pinned = ?, updated_at = NOW() WHERE id = ?")
        ->execute([$nextPin, $id]);

    $adminId = Auth::getAdminId();
    $pdo->prepare("
        INSERT INTO log_aktivitas (admin_id, aksi, entitas_tipe, entitas_id, detail_json, ip_address, created_at)
        VALUES (?, 'toggle_pin_notifikasi', 'notifikasi', ?, ?, ?, NOW())
    ")->execute([
        $adminId > 0 ? $adminId : null,
        $id,
        json_encode(['judul' => $row['judul'], 'is_pinned' => (bool)$nextPin], JSON_UNESCAPED_UNICODE),
        Auth::getClientIp(),
    ]);

    echo json_encode([
        'ok'        => true,
        'id'        => $id,
        'is_pinned' => (bool)$nextPin,
        'message'   => $nextPin === 1 ? 'Pengumuman disematkan di urutan teratas.' : 'Sematkan dilepas dari pengumuman.',
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal mengubah status sematkan.')]);
}
