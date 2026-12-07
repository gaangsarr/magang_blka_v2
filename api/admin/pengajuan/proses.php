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
$resolvedEntitasId = isset($body['resolved_entitas_id']) && (int)$body['resolved_entitas_id'] > 0
    ? (int)$body['resolved_entitas_id']
    : null;

if ($pendaftaranId <= 0 || !in_array($aksi, ['acc', 'tolak'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Parameter pendaftaran_id dan aksi (acc/tolak) wajib diisi.']);
    exit;
}

$adminId = Auth::getAdminId();

try {
    $result = Database::transaction(function (PDO $pdo) use ($pendaftaranId, $aksi, $catatan, $adminId, $resolvedEntitasId) {
        if ($aksi === 'acc') {
            return PengajuanHelper::accPengajuan($pdo, $pendaftaranId, $adminId, $catatan, $resolvedEntitasId);
        }
        return PengajuanHelper::tolakPengajuan($pdo, $pendaftaranId, $adminId, $catatan);
    });

    if ($aksi === 'acc') {
        $totalUsed = (int)($result['total_used'] ?? 0);
        $kuotaTotal = (int)($result['kuota_total'] ?? 0);
        $kuotaTersisa = (int)($result['kuota_tersisa'] ?? 0);
        $overKuota = (int)($result['over_kuota'] ?? 0);

        if (!empty($result['unit_auto_activated'])) {
            $message = "Pengajuan disetujui. Status peserta menjadi Diterima dan unit diaktifkan pada periode ini (Terisi {$totalUsed}/{$kuotaTotal}).";
        } elseif ($overKuota > 0) {
            $message = "Pengajuan disetujui. Status peserta menjadi Diterima. Perhatian: Unit kini Over Kuota (Terisi {$totalUsed}/{$kuotaTotal}, Over +{$overKuota}); pendaftar reguler dapat dipindahkan melalui menu Penetapan.";
        } else {
            $message = "Pengajuan disetujui. Status peserta menjadi Diterima (Sisa kuota unit: {$kuotaTersisa}/{$kuotaTotal}).";
        }
    } else {
        $message = 'Pengajuan ditolak. Email pemberitahuan diantrekan dan mahasiswa dapat mendaftar kembali selama periode dibuka.';
    }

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
