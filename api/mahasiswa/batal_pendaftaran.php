<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Database;
use App\Auth;
use App\PenetapanHelper;
use App\UserException;

$root = dirname(__DIR__, 2);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

Auth::requireMahasiswaApi();
Auth::requireCsrfApi();
Auth::rateLimit('batal_pendaftaran', 5, 300);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan. Gunakan POST.']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) {
    http_response_code(400);
    echo json_encode(['error' => 'Payload JSON tidak valid.']);
    exit;
}

$pendaftaranId = isset($body['pendaftaran_id']) ? (int)$body['pendaftaran_id'] : 0;
if ($pendaftaranId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'ID pendaftaran wajib diisi.']);
    exit;
}

$mahasiswaId = Auth::getMahasiswaId();

try {
    $result = Database::transaction(function (PDO $pdo) use ($pendaftaranId, $mahasiswaId) {
        return PenetapanHelper::batalkanPendaftaran($pdo, $pendaftaranId, $mahasiswaId, 'mahasiswa');
    });

    echo json_encode([
        'ok'      => true,
        'message' => 'Pendaftaran berhasil dibatalkan. Kuota unit telah dikembalikan dan Anda dapat mendaftar ulang.',
        'data'    => $result,
    ]);
} catch (UserException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Terjadi kesalahan sistem saat membatalkan pendaftaran.')]);
}
