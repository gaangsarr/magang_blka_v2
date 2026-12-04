<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/vendor/autoload.php';

use App\Auth;
use App\Database;
use App\KuotaExcelHelper;
use Dotenv\Dotenv;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

Dotenv::createImmutable($root)->safeLoad();

Auth::requireBlkaApi();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

try {
    $pdo = Database::getInstance();
    $spreadsheet = KuotaExcelHelper::generateTemplateSpreadsheet($pdo);

    $filename = 'Template_Kuota_Magang_PLN_' . date('Ymd') . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $writer = new Xlsx($spreadsheet);
    $writer->save('php://output');
    exit;
} catch (\Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal membuat template Excel.')]);
}
