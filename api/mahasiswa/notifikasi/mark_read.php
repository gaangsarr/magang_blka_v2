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

Auth::requireMahasiswaApi();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

Auth::requireCsrfApi();

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) {
    http_response_code(400);
    echo json_encode(['error' => 'Format JSON tidak valid.']);
    exit;
}

try {
    $pdo = Database::getInstance();
    $mahasiswaId = Auth::getMahasiswaId();

    $markedCount = 0;
    if (!empty($body['all'])) {
        $markedCount = NotifikasiHelper::markAllAsRead($pdo, $mahasiswaId);
    } else {
        $id = (int)($body['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Parameter id notifikasi atau all wajib diisi.']);
            exit;
        }
        $marked = NotifikasiHelper::markAsRead($pdo, $mahasiswaId, $id);
        $markedCount = $marked ? 1 : 0;
    }

    $summary = NotifikasiHelper::getUnreadSummary($pdo, $mahasiswaId);

    echo json_encode([
        'ok'                 => true,
        'marked_count'       => $markedCount,
        'unread_count'       => $summary['unread_count'],
        'urgent_banner'      => $summary['urgent_banner'],
        'urgent_extra_count' => $summary['urgent_extra_count'],
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal memperbarui status baca notifikasi.')]);
}
