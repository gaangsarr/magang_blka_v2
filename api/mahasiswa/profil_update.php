<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Auth;
use App\Database;
use App\MahasiswaProfileHelper;
use App\UserException;

$root = dirname(__DIR__, 2);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');

Auth::requireMahasiswaApi();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

Auth::requireCsrfApi();
Auth::rateLimit('profil_update', 20, 60);

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) {
    http_response_code(400);
    echo json_encode(['error' => 'Format payload JSON tidak valid.']);
    exit;
}

try {
    $pdo = Database::getInstance();
    $mid = Auth::getMahasiswaId();
    $existing = Auth::getMahasiswa();

    if (!$existing || $mid <= 0) {
        http_response_code(401);
        echo json_encode(['error' => 'Sesi mahasiswa tidak valid.']);
        exit;
    }

    $clean = MahasiswaProfileHelper::validateAndNormalize($body);

    // Pertahankan nama lama jika input nama dikosongkan
    $namaToSave = $clean['nama'] ?? ($existing['nama'] ?? '');
    $needsNamaToSave = (trim((string)$namaToSave) === '') ? 1 : 0;

    $stmt = $pdo->prepare("
        UPDATE mahasiswa
        SET nama = :nama,
            needs_nama = :needs_nama,
            jenis_kelamin = :jenis_kelamin,
            no_hp = :no_hp,
            ipk = :ipk,
            jumlah_sks = :jumlah_sks,
            transkrip_link = :transkrip_link,
            cv_link = :cv_link,
            porto_link = :porto_link,
            linkedin_link = :linkedin_link,
            alamat = :alamat,
            rt = :rt,
            rw = :rw,
            kelurahan = :kelurahan,
            kecamatan = :kecamatan,
            kota_kabupaten = :kota_kabupaten,
            provinsi = :provinsi,
            latitude = :latitude,
            longitude = :longitude,
            updated_at = NOW()
        WHERE id = :id
    ");
    $stmt->execute([
        ':nama'           => $namaToSave,
        ':needs_nama'     => $needsNamaToSave,
        ':jenis_kelamin'  => $clean['jenis_kelamin'],
        ':no_hp'          => $clean['no_hp'],
        ':ipk'            => $clean['ipk'],
        ':jumlah_sks'     => $clean['jumlah_sks'],
        ':transkrip_link' => $clean['transkrip_link'],
        ':cv_link'        => $clean['cv_link'],
        ':porto_link'     => $clean['porto_link'],
        ':linkedin_link'  => $clean['linkedin_link'],
        ':alamat'         => $clean['alamat'],
        ':rt'             => $clean['rt'],
        ':rw'             => $clean['rw'],
        ':kelurahan'      => $clean['kelurahan'],
        ':kecamatan'      => $clean['kecamatan'],
        ':kota_kabupaten' => $clean['kota_kabupaten'],
        ':provinsi'       => $clean['provinsi'],
        ':latitude'       => $clean['latitude'],
        ':longitude'      => $clean['longitude'],
        ':id'             => $mid,
    ]);

    $updated = Auth::getMahasiswa();

    // Sinkronkan perubahan Profil & Domisili ke draft_data aktif (di tabel mahasiswa & reservasi aktif)
    // agar pembaruan peta/alamat/berkas di Profil langsung tercermin saat membuka kembali /daftar.html
    try {
        $syncFields = [
            'nama'           => $updated['nama'] ?? '',
            'jenis_kelamin'  => $updated['jenis_kelamin'] ?? '',
            'no_hp'          => $updated['no_hp'] ?? '',
            'ipk'            => isset($updated['ipk']) && $updated['ipk'] !== null ? number_format((float)$updated['ipk'], 2, '.', '') : '',
            'jumlah_sks'     => isset($updated['jumlah_sks']) && $updated['jumlah_sks'] !== null ? (string)(int)$updated['jumlah_sks'] : '',
            'transkrip_link' => $updated['transkrip_link'] ?? '',
            'cv_link'        => $updated['cv_link'] ?? '',
            'porto_link'     => $updated['porto_link'] ?? '',
            'linkedin_link'  => $updated['linkedin_link'] ?? '',
            'alamat_lengkap' => $updated['alamat'] ?? '',
            'rt'             => $updated['rt'] ?? '',
            'rw'             => $updated['rw'] ?? '',
            'kelurahan'      => $updated['kelurahan'] ?? '',
            'kecamatan'      => $updated['kecamatan'] ?? '',
            'kota_kabupaten' => $updated['kota_kabupaten'] ?? '',
            'provinsi'       => $updated['provinsi'] ?? '',
            'lat'            => isset($updated['latitude']) && $updated['latitude'] !== null ? number_format((float)$updated['latitude'], 7, '.', '') : '',
            'lng'            => isset($updated['longitude']) && $updated['longitude'] !== null ? number_format((float)$updated['longitude'], 7, '.', '') : '',
        ];

        $mergeIntoDraftJson = static function (?string $rawJson) use ($syncFields): ?string {
            if (empty($rawJson)) return null;
            $arr = json_decode($rawJson, true);
            if (!is_array($arr)) return null;
            foreach ($syncFields as $k => $v) {
                if ($v !== '' && $v !== null) {
                    $arr[$k] = $v;
                }
            }
            return json_encode($arr, JSON_UNESCAPED_UNICODE);
        };

        $mergedMhsDraft = $mergeIntoDraftJson($updated['draft_data'] ?? null);
        if ($mergedMhsDraft !== null) {
            $pdo->prepare("UPDATE mahasiswa SET draft_data = :draft WHERE id = :id")
                ->execute([':draft' => $mergedMhsDraft, ':id' => $mid]);
        }

        $stmtActiveRes = $pdo->prepare("SELECT id, draft_data FROM reservasi WHERE mahasiswa_id = :mid AND status = 'ditahan' AND expired_at > NOW() AND draft_data IS NOT NULL");
        $stmtActiveRes->execute([':mid' => $mid]);
        foreach ($stmtActiveRes->fetchAll(PDO::FETCH_ASSOC) as $ar) {
            $mergedResDraft = $mergeIntoDraftJson($ar['draft_data']);
            if ($mergedResDraft !== null) {
                $pdo->prepare("UPDATE reservasi SET draft_data = :draft WHERE id = :rid")
                    ->execute([':draft' => $mergedResDraft, ':rid' => (int)$ar['id']]);
            }
        }
    } catch (\Throwable $e) {
        error_log('[profil_update] Gagal sinkron draft_data: ' . $e->getMessage());
    }

    $stmtPer = $pdo->query("
        SELECT id, nama, syarat_transkrip, syarat_cv, syarat_porto, syarat_linkedin
        FROM periode
        WHERE status = 'dibuka'
        ORDER BY id DESC
        LIMIT 1
    ");
    $activePeriode = $stmtPer ? ($stmtPer->fetch(PDO::FETCH_ASSOC) ?: null) : null;
    $kelengkapan = MahasiswaProfileHelper::computeReadiness($updated ?: [], $activePeriode);

    echo json_encode([
        'ok'          => true,
        'message'     => 'Profil, berkas, dan lokasi domisili berhasil disimpan. Data ini akan terisi otomatis saat Anda membuka halaman Pendaftaran.',
        'data'        => [
            'nim'            => $updated['nim'] ?? '',
            'nama'           => $updated['nama'] ?? '',
            'email'          => $updated['email'] ?? '',
            'angkatan'       => $updated['angkatan'] ?? null,
            'jurusan'        => $updated['jurusan_nama'] ?? '',
            'needs_nama'     => (bool)($updated['needs_nama'] ?? false),
            'jenis_kelamin'  => $updated['jenis_kelamin'] ?? null,
            'no_hp'          => $updated['no_hp'] ?? null,
            'ipk'            => isset($updated['ipk']) && $updated['ipk'] !== null ? number_format((float)$updated['ipk'], 2, '.', '') : null,
            'jumlah_sks'     => isset($updated['jumlah_sks']) && $updated['jumlah_sks'] !== null ? (int)$updated['jumlah_sks'] : null,
            'transkrip_link' => $updated['transkrip_link'] ?? null,
            'cv_link'        => $updated['cv_link'] ?? null,
            'porto_link'     => $updated['porto_link'] ?? null,
            'linkedin_link'  => $updated['linkedin_link'] ?? null,
            'alamat_lengkap' => $updated['alamat'] ?? null,
            'rt'             => $updated['rt'] ?? null,
            'rw'             => $updated['rw'] ?? null,
            'kelurahan'      => $updated['kelurahan'] ?? null,
            'kecamatan'      => $updated['kecamatan'] ?? null,
            'kota_kabupaten' => $updated['kota_kabupaten'] ?? null,
            'provinsi'       => $updated['provinsi'] ?? null,
            'lat'            => isset($updated['latitude']) && $updated['latitude'] !== null ? number_format((float)$updated['latitude'], 7, '.', '') : null,
            'lng'            => isset($updated['longitude']) && $updated['longitude'] !== null ? number_format((float)$updated['longitude'], 7, '.', '') : null,
        ],
        'kelengkapan' => $kelengkapan,
    ]);
} catch (UserException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal menyimpan data profil.')]);
}
