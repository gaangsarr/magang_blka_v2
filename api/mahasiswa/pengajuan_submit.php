<?php
declare(strict_types=1);
ob_start();
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Database;
use App\Auth;
use App\PengajuanHelper;
use App\PeriodeHelper;
use App\EmailQueue;
use App\NotifikasiHelper;
use App\UserException;

$root = dirname(__DIR__, 2);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
Auth::requireMahasiswaApi();
Auth::requireCsrfApi();
Auth::rateLimit('pengajuan_submit', 5, 60);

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

$required = [
    'periode_id', 'program', 'nama', 'jenis_kelamin', 'ipk', 'jumlah_sks',
    'no_hp', 'lat', 'lng', 'rt', 'rw', 'kelurahan', 'kecamatan',
    'kota_kabupaten', 'provinsi', 'alamat_lengkap',
    'pengajuan_pic_nama', 'pengajuan_pic_kontak', 'pengajuan_bukti_link'
];
foreach ($required as $req) {
    if (!isset($body[$req]) || trim((string)$body[$req]) === '') {
        http_response_code(400);
        echo json_encode(['error' => "Kolom {$req} wajib diisi."]);
        exit;
    }
}

$mahasiswaId = Auth::getMahasiswaId();
$periodeId = (int)$body['periode_id'];
$program = trim((string)$body['program']);
$peminatanIds = isset($body['peminatan']) && is_array($body['peminatan'])
    ? array_values(array_unique(array_filter(array_map('intval', $body['peminatan']))))
    : [];

if (!in_array($program, ['1_bulan', '3_bulan', '4_bulan', '5_bulan'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Pilihan program magang tidak valid.']);
    exit;
}

if (count($peminatanIds) === 0 || count($peminatanIds) > 3) {
    http_response_code(400);
    echo json_encode(['error' => 'Pilih minimal 1 dan maksimal 3 bidang peminatan.']);
    exit;
}

$ipkVal = (float)$body['ipk'];
$sksVal = (int)$body['jumlah_sks'];
if ($ipkVal < 0 || $ipkVal > 4.0) {
    http_response_code(400);
    echo json_encode(['error' => 'Nilai IPK harus berada di antara 0.00 sampai 4.00.']);
    exit;
}
if ($sksVal < 0 || $sksVal > 200) {
    http_response_code(400);
    echo json_encode(['error' => 'Jumlah SKS tidak valid.']);
    exit;
}
if ($program === '5_bulan' && ($ipkVal < 3.0 || $sksVal < 110)) {
    http_response_code(400);
    echo json_encode(['error' => 'Magang 5 Bulan mensyaratkan IPK minimal 3.00 dan minimal 110 SKS.']);
    exit;
}

// Validasi pilihan unit (entitas existing ATAU unit baru)
$unitMode = trim((string)($body['unit_mode'] ?? 'existing'));
$entitasId = isset($body['entitas_id']) && $body['entitas_id'] !== '' ? (int)$body['entitas_id'] : 0;
$unitBaruNama = trim((string)($body['unit_baru_nama'] ?? ''));
$unitBaruAlamat = trim((string)($body['unit_baru_alamat'] ?? ''));

if ($unitMode === 'baru') {
    $entitasId = 0;
    if (mb_strlen($unitBaruNama) < 3 || mb_strlen($unitBaruNama) > 255) {
        http_response_code(400);
        echo json_encode(['error' => 'Nama unit/kantor baru wajib diisi (3 sampai 255 karakter).']);
        exit;
    }
    if (mb_strlen($unitBaruAlamat) < 8) {
        http_response_code(400);
        echo json_encode(['error' => 'Alamat lengkap kantor unit baru wajib diisi agar memudahkan verifikasi BLKA.']);
        exit;
    }
} else {
    $unitMode = 'existing';
    $unitBaruNama = '';
    $unitBaruAlamat = '';
    if ($entitasId <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'Silakan pilih unit PLN tujuan atau gunakan opsi Buat Unit Baru.']);
        exit;
    }
}

// Validasi data PIC & bukti rekomendasi
$picNama = trim((string)$body['pengajuan_pic_nama']);
$picKontak = PengajuanHelper::normalizeKontak((string)$body['pengajuan_pic_kontak']);
$picJabatan = trim((string)($body['pengajuan_pic_jabatan'] ?? '')) ?: null;
$buktiLink = trim((string)$body['pengajuan_bukti_link']);
$catatan = trim((string)($body['pengajuan_catatan'] ?? '')) ?: null;

if (mb_strlen($picNama) < 3) {
    http_response_code(400);
    echo json_encode(['error' => 'Nama PIC unit wajib diisi minimal 3 karakter.']);
    exit;
}
if (!preg_match('/^08[0-9]{8,13}$/', $picKontak)) {
    http_response_code(400);
    echo json_encode(['error' => 'Nomor HP/WhatsApp PIC tidak valid (gunakan format 08... atau 628..., 10-15 digit).']);
    exit;
}
if (!preg_match('#^https?://#i', $buktiLink)) {
    $buktiLink = 'https://' . $buktiLink;
}
if (!filter_var($buktiLink, FILTER_VALIDATE_URL)) {
    http_response_code(400);
    echo json_encode(['error' => 'Tautan bukti persetujuan dari unit PLN terkait tidak valid. Pastikan memakai URL Google Drive / OneDrive yang benar.']);
    exit;
}

$pdoEarly = Database::getInstance();

// Cek toggle global fitur Pengajuan
$pengCfg = PengajuanHelper::getSettings($pdoEarly);
if (!$pengCfg['aktif']) {
    http_response_code(403);
    echo json_encode(['error' => 'Halaman Pengajuan Mandiri sedang dinonaktifkan oleh Admin BLKA.']);
    exit;
}

$stmtPCheck = $pdoEarly->prepare("
    SELECT id, nama, status, angkatan_eligible, tanggal_selesai, jam_selesai,
           program_1_bulan, program_3_bulan, program_4_bulan, program_5_bulan,
           syarat_transkrip, syarat_cv, syarat_porto, syarat_linkedin
    FROM periode
    WHERE id = :pid
    LIMIT 1
");
$stmtPCheck->execute([':pid' => $periodeId]);
$periodeData = $stmtPCheck->fetch(PDO::FETCH_ASSOC);

if (!$periodeData || $periodeData['status'] !== 'dibuka') {
    http_response_code(400);
    echo json_encode(['error' => 'Periode magang ini tidak sedang dibuka.']);
    exit;
}
if (PeriodeHelper::isPeriodeExpired($periodeData)) {
    PeriodeHelper::closeExpiredPeriodes($pdoEarly);
    http_response_code(400);
    echo json_encode(['error' => 'Periode pendaftaran magang telah ditutup.']);
    exit;
}

$progKey = 'program_' . $program;
if (empty($periodeData[$progKey])) {
    http_response_code(400);
    echo json_encode(['error' => 'Program magang yang dipilih tidak dibuka pada periode ini.']);
    exit;
}

$mhsAuth = Auth::getMahasiswa();
if (!empty($periodeData['angkatan_eligible'])) {
    $mhsAngkatan = (int)($mhsAuth['angkatan'] ?? 0);
    $fullAngkatan = $mhsAngkatan < 100 ? (2000 + $mhsAngkatan) : $mhsAngkatan;
    $eligibleList = array_map('trim', explode(',', (string)$periodeData['angkatan_eligible']));
    if (!in_array((string)$fullAngkatan, $eligibleList, true) && !in_array((string)$mhsAngkatan, $eligibleList, true)) {
        http_response_code(403);
        echo json_encode(['error' => "Pengajuan periode {$periodeData['nama']} dikhususkan untuk Angkatan " . implode(', ', $eligibleList) . "."]);
        exit;
    }
}

$validateUrlField = static function (?string $raw, string $label, bool $mandatory): ?string {
    $val = trim((string)$raw);
    if ($val === '') {
        if ($mandatory) {
            http_response_code(400);
            echo json_encode(['error' => "Tautan {$label} wajib diisi."]);
            exit;
        }
        return null;
    }
    if (!preg_match('#^https?://#i', $val)) {
        $val = 'https://' . $val;
    }
    if (!filter_var($val, FILTER_VALIDATE_URL)) {
        http_response_code(400);
        echo json_encode(['error' => "Format tautan {$label} tidak valid."]);
        exit;
    }
    return $val;
};

$transkripPath = $validateUrlField($body['transkrip_path'] ?? null, 'Transkrip Nilai', !empty($periodeData['syarat_transkrip']));
$cvPath = $validateUrlField($body['cv_path'] ?? null, 'Curriculum Vitae (CV)', !empty($periodeData['syarat_cv']));
$portoPath = $validateUrlField($body['porto_path'] ?? null, 'Portofolio', !empty($periodeData['syarat_porto']));
$linkedinLink = $validateUrlField($body['linkedin_link'] ?? null, 'LinkedIn', !isset($periodeData['syarat_linkedin']) || !empty($periodeData['syarat_linkedin']));

$pendaftaranId = 0;

try {
    Database::transaction(function (PDO $pdo) use (
        $mahasiswaId, $periodeId, $program, $body, $peminatanIds,
        $unitMode, $entitasId, $unitBaruNama, $unitBaruAlamat,
        $picNama, $picKontak, $picJabatan, $buktiLink, $catatan,
        $transkripPath, $cvPath, $portoPath, $linkedinLink,
        $ipkVal, $sksVal, &$pendaftaranId
    ) {
        // 1. Kunci baris mahasiswa agar tidak race dengan pendaftaran reguler atau double-submit
        $pdo->prepare("SELECT id FROM mahasiswa WHERE id = ? FOR UPDATE")->execute([$mahasiswaId]);

        // 2. Batalkan reservasi reguler yang masih ditahan (jika ada) & hitung ulang kuota unitnya
        $stmtRes = $pdo->prepare("
            SELECT id, unit_pelaksana_periode_id
            FROM reservasi
            WHERE mahasiswa_id = ? AND status = 'ditahan'
            FOR UPDATE
        ");
        $stmtRes->execute([$mahasiswaId]);
        $heldRes = $stmtRes->fetchAll(PDO::FETCH_ASSOC);
        foreach ($heldRes as $hr) {
            $pdo->prepare("UPDATE reservasi SET status = 'dibatalkan' WHERE id = ?")->execute([(int)$hr['id']]);
            if (!empty($hr['unit_pelaksana_periode_id'])) {
                PengajuanHelper::recalculateUnitQuota($pdo, (int)$hr['unit_pelaksana_periode_id']);
            }
        }

        // 3. Validasi entitas existing & cari UPP jika kebetulan sudah ada di periode ini (tidak wajib ada!)
        $resolvedUppId = null;
        $resolvedEntitasId = null;

        if ($unitMode === 'existing') {
            $stmtEnt = $pdo->prepare("SELECT id, nama FROM entitas_perusahaan WHERE id = ? AND aktif = 1 LIMIT 1");
            $stmtEnt->execute([$entitasId]);
            $ent = $stmtEnt->fetch(PDO::FETCH_ASSOC);
            if (!$ent) {
                throw new UserException('Unit PLN yang dipilih tidak ditemukan atau tidak aktif.');
            }
            $resolvedEntitasId = (int)$ent['id'];

            $stmtUpp = $pdo->prepare("
                SELECT id FROM unit_pelaksana_periode
                WHERE periode_id = ? AND entitas_id = ?
                LIMIT 1
            ");
            $stmtUpp->execute([$periodeId, $resolvedEntitasId]);
            $uppFound = $stmtUpp->fetchColumn();
            if ($uppFound) {
                $resolvedUppId = (int)$uppFound;
            }
        }

        // 4. Cek pendaftaran existing pada periode ini (1 jalur aktif per periode)
        $stmtCek = $pdo->prepare("
            SELECT id, status, unit_pelaksana_periode_id, catatan_admin, submitted_at
            FROM pendaftaran
            WHERE mahasiswa_id = ? AND periode_id = ?
            FOR UPDATE
        ");
        $stmtCek->execute([$mahasiswaId, $periodeId]);
        $existing = $stmtCek->fetch(PDO::FETCH_ASSOC);

        $nowStr = date('Y-m-d H:i:s');

        if ($existing) {
            if (!in_array($existing['status'], ['ditolak', 'dibatalkan'], true)) {
                throw new UserException('Anda sudah memiliki pendaftaran atau pengajuan aktif pada periode ini.');
            }
            $pendaftaranId = (int)$existing['id'];

            if ($existing['status'] === 'ditolak' && !empty($existing['unit_pelaksana_periode_id'])) {
                $pdo->prepare("
                    INSERT INTO pendaftaran_histori_penolakan (
                        pendaftaran_id, mahasiswa_id, periode_id, unit_pelaksana_periode_id, catatan_admin, ditolak_pada, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, NOW())
                ")->execute([
                    $pendaftaranId,
                    $mahasiswaId,
                    $periodeId,
                    (int)$existing['unit_pelaksana_periode_id'],
                    $existing['catatan_admin'],
                    $existing['submitted_at'] ?? $nowStr,
                ]);
            }

            $pdo->prepare("
                UPDATE pendaftaran SET
                    reservasi_id = NULL,
                    unit_pelaksana_periode_id = :upp_id,
                    program = :prog,
                    nama_snapshot = :nama,
                    jenis_kelamin = :jk,
                    ipk = :ipk,
                    jumlah_sks = :sks,
                    no_hp = :hp,
                    alamat = :almt,
                    rt = :rt,
                    rw = :rw,
                    kelurahan = :kel,
                    kecamatan = :kec,
                    kota_kabupaten = :kota,
                    provinsi = :prov,
                    latitude = :lat,
                    longitude = :lng,
                    transkrip_path = :transkrip_path,
                    transkrip_uploaded_at = :transkrip_uploaded_at,
                    cv_path = :cv_path,
                    cv_uploaded_at = :cv_uploaded_at,
                    porto_path = :porto_path,
                    porto_uploaded_at = :porto_uploaded_at,
                    linkedin_link = :linkedin_link,
                    status = 'pengajuan',
                    catatan_admin = NULL,
                    is_dipindahkan = 0,
                    unit_pelaksana_periode_asal_id = NULL,
                    is_pengajuan = 1,
                    pengajuan_pic_nama = :pic_nama,
                    pengajuan_pic_kontak = :pic_kontak,
                    pengajuan_pic_jabatan = :pic_jabatan,
                    pengajuan_bukti_link = :bukti_link,
                    pengajuan_catatan = :catatan,
                    pengajuan_entitas_id = :peng_entitas_id,
                    pengajuan_unit_baru_nama = :unit_baru_nama,
                    pengajuan_unit_baru_alamat = :unit_baru_alamat,
                    pengajuan_diproses_oleh = NULL,
                    pengajuan_diproses_at = NULL,
                    submitted_at = NOW(),
                    updated_at = NOW()
                WHERE id = :id
            ")->execute([
                ':id'                    => $pendaftaranId,
                ':upp_id'                => $resolvedUppId,
                ':prog'                  => $program,
                ':nama'                  => trim((string)$body['nama']),
                ':jk'                    => trim((string)$body['jenis_kelamin']),
                ':ipk'                   => $ipkVal,
                ':sks'                   => $sksVal,
                ':hp'                    => trim((string)$body['no_hp']),
                ':almt'                  => trim((string)$body['alamat_lengkap']),
                ':rt'                    => trim((string)$body['rt']),
                ':rw'                    => trim((string)$body['rw']),
                ':kel'                   => trim((string)$body['kelurahan']),
                ':kec'                   => trim((string)$body['kecamatan']),
                ':kota'                  => trim((string)$body['kota_kabupaten']),
                ':prov'                  => trim((string)$body['provinsi']),
                ':lat'                   => (float)$body['lat'],
                ':lng'                   => (float)$body['lng'],
                ':transkrip_path'        => $transkripPath,
                ':transkrip_uploaded_at' => $transkripPath ? $nowStr : null,
                ':cv_path'               => $cvPath,
                ':cv_uploaded_at'        => $cvPath ? $nowStr : null,
                ':porto_path'            => $portoPath,
                ':porto_uploaded_at'     => $portoPath ? $nowStr : null,
                ':linkedin_link'         => $linkedinLink,
                ':pic_nama'              => $picNama,
                ':pic_kontak'            => $picKontak,
                ':pic_jabatan'           => $picJabatan,
                ':bukti_link'            => $buktiLink,
                ':catatan'               => $catatan,
                ':peng_entitas_id'       => $resolvedEntitasId,
                ':unit_baru_nama'        => $unitMode === 'baru' ? $unitBaruNama : null,
                ':unit_baru_alamat'      => $unitMode === 'baru' ? $unitBaruAlamat : null,
            ]);

            $pdo->prepare("DELETE FROM pendaftaran_peminatan WHERE pendaftaran_id = ?")->execute([$pendaftaranId]);
        } else {
            $pdo->prepare("
                INSERT INTO pendaftaran (
                    mahasiswa_id, periode_id, reservasi_id, unit_pelaksana_periode_id,
                    program, nama_snapshot, jenis_kelamin, ipk, jumlah_sks, no_hp,
                    alamat, rt, rw, kelurahan, kecamatan, kota_kabupaten, provinsi, latitude, longitude,
                    transkrip_path, transkrip_uploaded_at,
                    cv_path, cv_uploaded_at,
                    porto_path, porto_uploaded_at,
                    linkedin_link,
                    status, is_pengajuan,
                    pengajuan_pic_nama, pengajuan_pic_kontak, pengajuan_pic_jabatan,
                    pengajuan_bukti_link, pengajuan_catatan,
                    pengajuan_entitas_id, pengajuan_unit_baru_nama, pengajuan_unit_baru_alamat
                ) VALUES (
                    :mid, :pid, NULL, :upp_id,
                    :prog, :nama, :jk, :ipk, :sks, :hp,
                    :almt, :rt, :rw, :kel, :kec, :kota, :prov, :lat, :lng,
                    :transkrip_path, :transkrip_uploaded_at,
                    :cv_path, :cv_uploaded_at,
                    :porto_path, :porto_uploaded_at,
                    :linkedin_link,
                    'pengajuan', 1,
                    :pic_nama, :pic_kontak, :pic_jabatan,
                    :bukti_link, :catatan,
                    :peng_entitas_id, :unit_baru_nama, :unit_baru_alamat
                )
            ")->execute([
                ':mid'                   => $mahasiswaId,
                ':pid'                   => $periodeId,
                ':upp_id'                => $resolvedUppId,
                ':prog'                  => $program,
                ':nama'                  => trim((string)$body['nama']),
                ':jk'                    => trim((string)$body['jenis_kelamin']),
                ':ipk'                   => $ipkVal,
                ':sks'                   => $sksVal,
                ':hp'                    => trim((string)$body['no_hp']),
                ':almt'                  => trim((string)$body['alamat_lengkap']),
                ':rt'                    => trim((string)$body['rt']),
                ':rw'                    => trim((string)$body['rw']),
                ':kel'                   => trim((string)$body['kelurahan']),
                ':kec'                   => trim((string)$body['kecamatan']),
                ':kota'                  => trim((string)$body['kota_kabupaten']),
                ':prov'                  => trim((string)$body['provinsi']),
                ':lat'                   => (float)$body['lat'],
                ':lng'                   => (float)$body['lng'],
                ':transkrip_path'        => $transkripPath,
                ':transkrip_uploaded_at' => $transkripPath ? $nowStr : null,
                ':cv_path'               => $cvPath,
                ':cv_uploaded_at'        => $cvPath ? $nowStr : null,
                ':porto_path'            => $portoPath,
                ':porto_uploaded_at'     => $portoPath ? $nowStr : null,
                ':linkedin_link'         => $linkedinLink,
                ':pic_nama'              => $picNama,
                ':pic_kontak'            => $picKontak,
                ':pic_jabatan'           => $picJabatan,
                ':bukti_link'            => $buktiLink,
                ':catatan'               => $catatan,
                ':peng_entitas_id'       => $resolvedEntitasId,
                ':unit_baru_nama'        => $unitMode === 'baru' ? $unitBaruNama : null,
                ':unit_baru_alamat'      => $unitMode === 'baru' ? $unitBaruAlamat : null,
            ]);

            $pendaftaranId = (int)$pdo->lastInsertId();
        }

        // 5. Simpan peminatan
        $stmtInsPem = $pdo->prepare("INSERT IGNORE INTO pendaftaran_peminatan (pendaftaran_id, peminatan_id) VALUES (?, ?)");
        foreach ($peminatanIds as $pemId) {
            $stmtInsPem->execute([$pendaftaranId, $pemId]);
        }

        // 6. Sinkronkan profil mahasiswa
        $pdo->prepare("
            UPDATE mahasiswa SET
                nama = COALESCE(NULLIF(:nama, ''), nama),
                jenis_kelamin = COALESCE(NULLIF(:jk, ''), jenis_kelamin),
                no_hp = COALESCE(NULLIF(:no_hp, ''), no_hp),
                ipk = :ipk,
                jumlah_sks = :sks,
                transkrip_link = COALESCE(NULLIF(:transkrip, ''), transkrip_link),
                cv_link = COALESCE(NULLIF(:cv, ''), cv_link),
                porto_link = COALESCE(NULLIF(:porto, ''), porto_link),
                linkedin_link = COALESCE(NULLIF(:linkedin, ''), linkedin_link),
                alamat = COALESCE(NULLIF(:alamat, ''), alamat),
                rt = COALESCE(NULLIF(:rt, ''), rt),
                rw = COALESCE(NULLIF(:rw, ''), rw),
                kelurahan = COALESCE(NULLIF(:kel, ''), kelurahan),
                kecamatan = COALESCE(NULLIF(:kec, ''), kecamatan),
                kota_kabupaten = COALESCE(NULLIF(:kota, ''), kota_kabupaten),
                provinsi = COALESCE(NULLIF(:prov, ''), provinsi),
                latitude = :lat,
                longitude = :lng,
                draft_data = NULL
            WHERE id = :mid
        ")->execute([
            ':nama'      => trim((string)$body['nama']),
            ':jk'        => trim((string)$body['jenis_kelamin']),
            ':no_hp'     => trim((string)$body['no_hp']),
            ':ipk'       => $ipkVal,
            ':sks'       => $sksVal,
            ':transkrip' => $transkripPath ?? '',
            ':cv'        => $cvPath ?? '',
            ':porto'     => $portoPath ?? '',
            ':linkedin'  => $linkedinLink ?? '',
            ':alamat'    => trim((string)$body['alamat_lengkap']),
            ':rt'        => trim((string)$body['rt']),
            ':rw'        => trim((string)$body['rw']),
            ':kel'       => trim((string)$body['kelurahan']),
            ':kec'       => trim((string)$body['kecamatan']),
            ':kota'      => trim((string)$body['kota_kabupaten']),
            ':prov'      => trim((string)$body['provinsi']),
            ':lat'       => (float)$body['lat'],
            ':lng'       => (float)$body['lng'],
            ':mid'       => $mahasiswaId,
        ]);

        // 7. Antrekan email & notifikasi in-app
        EmailQueue::pushBuktiPendaftaran($pdo, $pendaftaranId);
        try {
            NotifikasiHelper::pushBuktiPendaftaran($pdo, $pendaftaranId);
        } catch (\Throwable $e) {
            error_log('[pengajuan_submit] Gagal buat notifikasi in-app: ' . $e->getMessage());
        }
    });

    if (ob_get_length()) ob_clean();
    echo json_encode([
        'ok'      => true,
        'message' => 'Pengajuan Mandiri berhasil dikirim dan menunggu verifikasi Admin BLKA.',
        'data'    => [
            'pendaftaran_id' => $pendaftaranId,
            'status'         => 'pengajuan',
        ],
    ], JSON_UNESCAPED_UNICODE);
} catch (UserException $e) {
    if (ob_get_length()) ob_clean();
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (\Throwable $e) {
    if (ob_get_length()) ob_clean();
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal mengirim pengajuan magang.')]);
}
