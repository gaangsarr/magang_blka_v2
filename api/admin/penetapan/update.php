<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Database;
use App\Auth;
use App\PenetapanHelper;
use App\UserException;

$root = dirname(__DIR__, 3);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
Auth::requireAdminApi();
Auth::requireCsrfApi(); // BLOCKER-05: CSRF protection

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true) ?? [];

$pendaftaranId = isset($input['pendaftaran_id']) ? (int)$input['pendaftaran_id'] : 0;
$statusTarget = trim((string)($input['status'] ?? '')); // 'diterima', 'dipindahkan', 'ditolak', 'diajukan'
$newUppId = isset($input['new_unit_pelaksana_periode_id']) ? (int)$input['new_unit_pelaksana_periode_id'] : null;
$catatanAdmin = trim((string)($input['catatan_admin'] ?? $input['alasan_penolakan'] ?? $input['alasan_pemindahan'] ?? $input['catatan'] ?? $input['alasan'] ?? ''));

if ($pendaftaranId <= 0 || $statusTarget === '') {
    http_response_code(400);
    echo json_encode(['error' => 'ID Pendaftaran dan status wajib diisi.']);
    exit;
}

$validStatuses = ['diajukan', 'diverifikasi', 'diterima', 'dipindahkan', 'ditolak', 'dibatalkan'];
if (!in_array($statusTarget, $validStatuses, true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Status tidak valid.']);
    exit;
}

try {
    $admin = Auth::getAdmin();
    $adminId = (int)($admin['id'] ?? 0);
    $actionResult = null;

    Database::transaction(function (PDO $pdo) use ($pendaftaranId, $statusTarget, $newUppId, $catatanAdmin, $adminId, &$actionResult) {
        if ($statusTarget === 'diterima') {
            PenetapanHelper::terimaPeserta($pdo, $pendaftaranId, $catatanAdmin, $adminId, 'admin_blka');
        } elseif ($statusTarget === 'ditolak') {
            PenetapanHelper::tolakPeserta($pdo, $pendaftaranId, $catatanAdmin, $adminId, 'admin_blka');
        } elseif ($statusTarget === 'dipindahkan') {
            if (!$newUppId || $newUppId <= 0) {
                throw new UserException("Unit pelaksana tujuan wajib dipilih untuk pemindahan paksa.");
            }
            PenetapanHelper::ajukanPemindahan($pdo, $pendaftaranId, $newUppId, $catatanAdmin, $adminId, 'admin_blka');
        } elseif ($statusTarget === 'dibatalkan') {
            $actionResult = PenetapanHelper::batalkanPendaftaran($pdo, $pendaftaranId, $adminId, 'admin_blka', $catatanAdmin);
        } elseif ($statusTarget === 'diajukan') {
            $actionResult = PenetapanHelper::resetStatusKeMenunggu($pdo, $pendaftaranId, $adminId, $catatanAdmin);
        } else {
            // Status biasa (diverifikasi)
            $stmtUpd = $pdo->prepare("
                UPDATE pendaftaran 
                SET status = :status,
                    catatan_admin = :catatan,
                    updated_at = NOW()
                WHERE id = :id
            ");
            $stmtUpd->execute([
                ':status'  => $statusTarget,
                ':catatan' => $catatanAdmin,
                ':id'      => $pendaftaranId
            ]);
        }
    });

    $msg = 'Status penetapan berhasil diperbarui.';
    if ($statusTarget === 'dibatalkan') {
        $msg = 'Pendaftaran berhasil dibatalkan dan kuota unit telah disinkronkan.';
    } elseif ($statusTarget === 'diajukan') {
        $msg = !empty($actionResult['over_kuota'])
            ? 'Aksi berhasil di-reset ke antrean menunggu. Perhatian: unit terkait saat ini dalam kondisi Over Kuota.'
            : 'Aksi penetapan berhasil di-reset ke antrean menunggu.';
    }

    echo json_encode([
        'ok'      => true,
        'message' => $msg,
        'data'    => $actionResult,
    ]);
} catch (UserException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (\Throwable $e) {
    http_response_code(400);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Terjadi kesalahan saat memperbarui penetapan.')]);
}
