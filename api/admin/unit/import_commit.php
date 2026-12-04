<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/vendor/autoload.php';

use App\Auth;
use App\Database;
use App\KuotaExcelHelper;
use App\UserException;
use Dotenv\Dotenv;

Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
set_time_limit(180);

Auth::requireBlkaApi();
Auth::requireCsrfApi();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

$body = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($body)) {
    http_response_code(400);
    echo json_encode(['error' => 'Payload JSON tidak valid.']);
    exit;
}

$periodeId = isset($body['periode_id']) ? (int)$body['periode_id'] : 0;
$items = isset($body['items']) && is_array($body['items']) ? $body['items'] : [];

if ($periodeId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Periode magang wajib dipilih.']);
    exit;
}

try {
    $pdo = Database::getInstance();
    $adminId = (int)(Auth::getAdminId() ?? 0);
    $stats = KuotaExcelHelper::commitImport($pdo, $periodeId, $items, $adminId);

    $parts = [];
    if ($stats['entities_created'] > 0) {
        $parts[] = "{$stats['entities_created']} entitas baru dibuat";
    }
    if ($stats['kuota_created'] > 0) {
        $parts[] = "{$stats['kuota_created']} alokasi kuota baru";
    }
    if ($stats['kuota_updated'] > 0) {
        $parts[] = "{$stats['kuota_updated']} kuota diperbarui";
    }
    if ($stats['kuota_deactivated'] > 0) {
        $parts[] = "{$stats['kuota_deactivated']} unit dinonaktifkan";
    }

    echo json_encode([
        'ok'      => true,
        'message' => 'Import kuota selesai: ' . (!empty($parts) ? implode(', ', $parts) : 'tidak ada perubahan') . '.',
        'stats'   => $stats,
    ]);
} catch (UserException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal menyimpan hasil import kuota.')]);
}
