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

try {
    $pdo = Database::getInstance();
    $mahasiswaId = Auth::getMahasiswaId();
    $summary = NotifikasiHelper::getUnreadSummary($pdo, $mahasiswaId);

    echo json_encode([
        'ok'                 => true,
        'unread_count'       => $summary['unread_count'],
        'urgent_banner'      => $summary['urgent_banner'],
        'urgent_extra_count' => $summary['urgent_extra_count'],
        'csrf_token'         => Auth::generateCsrfToken(),
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal memuat ringkasan notifikasi.')]);
}
