<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Database;
use App\Auth;
use App\PengajuanHelper;
use App\UserException;

$root = dirname(__DIR__, 3);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
Auth::requireBlkaApi();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan. Gunakan POST.']);
    exit;
}

Auth::requireCsrfApi();

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) {
    http_response_code(400);
    echo json_encode(['error' => 'Payload JSON tidak valid.']);
    exit;
}

$pendaftaranId = (int)($body['pendaftaran_id'] ?? 0);
$aksi = strtolower(trim((string)($body['aksi'] ?? '')));
$catatan = trim((string)($body['catatan'] ?? ''));

if ($pendaftaranId <= 0 || !in_array($aksi, ['acc', 'tolak'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Parameter pendaftaran_id dan aksi (acc/tolak) wajib diisi.']);
    exit;
}

$adminId = Auth::getAdminId();

try {
    $result = Database::transaction(function (PDO $pdo) use ($pendaftaranId, $aksi, $catatan, $adminId) {
        if ($aksi === 'acc') {
            return PengajuanHelper::accPengajuan($pdo, $pendaftaranId, $adminId, $catatan);
        }
        return PengajuanHelper::tolakPengajuan($pdo, $pendaftaranId, $adminId, $catatan);
    });

    $message = $aksi === 'acc'
        ? 'Pengajuan disetujui. Status peserta menjadi Diterima dan kuota unit bertambah +1.'
        : 'Pengajuan ditolak. Email pemberitahuan diantrekan dan mahasiswa dapat mendaftar ke unit lain.';

    echo json_encode([
        'ok'      => true,
        'aksi'    => $aksi,
        'message' => $message,
        'data'    => $result,
    ], JSON_UNESCAPED_UNICODE);
} catch (UserException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal memproses keputusan pengajuan.')]);
}
