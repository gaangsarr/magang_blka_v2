<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Auth;
use App\Database;
use App\MahasiswaProfileHelper;

$root = dirname(__DIR__, 2);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

Auth::requireMahasiswaApi();

try {
    $mahasiswa = Auth::getMahasiswa();

    if (!$mahasiswa) {
        http_response_code(401);
        echo json_encode(['error' => 'Data mahasiswa tidak ditemukan.']);
        exit;
    }

    $pdo = Database::getInstance();
    $stmtPer = $pdo->query("
        SELECT id, nama, syarat_transkrip, syarat_cv, syarat_porto, syarat_linkedin
        FROM periode
        WHERE status = 'dibuka'
        ORDER BY id DESC
        LIMIT 1
    ");
    $activePeriode = $stmtPer ? ($stmtPer->fetch(PDO::FETCH_ASSOC) ?: null) : null;

    $kelengkapan = MahasiswaProfileHelper::computeReadiness($mahasiswa, $activePeriode);

    echo json_encode([
        'ok'   => true,
        'data' => [
            'nim'            => $mahasiswa['nim'],
            'nama'           => $mahasiswa['nama'],
            'email'          => $mahasiswa['email'],
            'angkatan'       => $mahasiswa['angkatan'],
            'jurusan'        => $mahasiswa['jurusan_nama'],
            'needs_nama'     => (bool)$mahasiswa['needs_nama'],
            'jenis_kelamin'  => $mahasiswa['jenis_kelamin'] ?? null,
            'no_hp'          => $mahasiswa['no_hp'] ?? null,
            'ipk'            => $mahasiswa['ipk'] !== null ? number_format((float)$mahasiswa['ipk'], 2, '.', '') : null,
            'jumlah_sks'     => $mahasiswa['jumlah_sks'] !== null ? (int)$mahasiswa['jumlah_sks'] : null,
            'transkrip_link' => $mahasiswa['transkrip_link'] ?? null,
            'cv_link'        => $mahasiswa['cv_link'] ?? null,
            'porto_link'     => $mahasiswa['porto_link'] ?? null,
            'linkedin_link'  => $mahasiswa['linkedin_link'] ?? null,
            'alamat_lengkap' => $mahasiswa['alamat'] ?? null,
            'rt'             => $mahasiswa['rt'] ?? null,
            'rw'             => $mahasiswa['rw'] ?? null,
            'kelurahan'      => $mahasiswa['kelurahan'] ?? null,
            'kecamatan'      => $mahasiswa['kecamatan'] ?? null,
            'kota_kabupaten' => $mahasiswa['kota_kabupaten'] ?? null,
            'provinsi'       => $mahasiswa['provinsi'] ?? null,
            'lat'            => isset($mahasiswa['latitude']) && $mahasiswa['latitude'] !== null ? number_format((float)$mahasiswa['latitude'], 7, '.', '') : null,
            'lng'            => isset($mahasiswa['longitude']) && $mahasiswa['longitude'] !== null ? number_format((float)$mahasiswa['longitude'], 7, '.', '') : null,
        ],
        'kelengkapan' => $kelengkapan,
        'syarat_periode_aktif' => [
            'syarat_transkrip' => $activePeriode ? (bool)$activePeriode['syarat_transkrip'] : true,
            'syarat_cv'        => $activePeriode ? (bool)$activePeriode['syarat_cv'] : true,
            'syarat_porto'     => $activePeriode ? (bool)$activePeriode['syarat_porto'] : false,
            'syarat_linkedin'  => $activePeriode ? (!isset($activePeriode['syarat_linkedin']) || (bool)$activePeriode['syarat_linkedin']) : true,
        ],
        'csrf_token' => Auth::generateCsrfToken(),
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Terjadi kesalahan sistem.')]);
}
