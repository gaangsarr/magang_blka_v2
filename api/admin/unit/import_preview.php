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

Auth::requireBlkaApi();
Auth::requireCsrfApi();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

$periodeId = isset($_POST['periode_id']) ? (int)$_POST['periode_id'] : 0;
if ($periodeId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Periode magang wajib dipilih.']);
    exit;
}

if (empty($_FILES['file']) || ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo json_encode(['error' => 'File Excel wajib diunggah.']);
    exit;
}

$file = $_FILES['file'];
$maxBytes = 10 * 1024 * 1024; // 10 MB
if (($file['size'] ?? 0) <= 0 || $file['size'] > $maxBytes) {
    http_response_code(400);
    echo json_encode(['error' => 'Ukuran file maksimal 10 MB dan tidak boleh kosong.']);
    exit;
}

$ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
if (!in_array($ext, ['xlsx', 'xls', 'csv'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Format file harus .xlsx, .xls, atau .csv.']);
    exit;
}

$tmpPath = (string)$file['tmp_name'];
$head = (string)file_get_contents($tmpPath, false, null, 0, 8);
if ($ext === 'xlsx' && !str_starts_with($head, "PK\x03\x04")) {
    http_response_code(400);
    echo json_encode(['error' => 'File .xlsx tidak valid atau rusak.']);
    exit;
}
if ($ext === 'xls' && !str_starts_with($head, "\xD0\xCF\x11\xE0")) {
    http_response_code(400);
    echo json_encode(['error' => 'File .xls tidak valid atau rusak.']);
    exit;
}

try {
    $pdo = Database::getInstance();
    $preview = KuotaExcelHelper::parseAndPreview($pdo, $tmpPath, $periodeId, $ext);

    echo json_encode(array_merge(['ok' => true], $preview));
} catch (UserException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal memproses file Excel.')]);
}
