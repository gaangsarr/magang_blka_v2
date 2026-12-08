<?php
/**
 * api/auth/status.php
 *
 * Endpoint: GET /api/auth/status.php
 *
 * Digunakan oleh auth.js di login.html untuk mengecek apakah
 * sudah ada session aktif sebelum menampilkan tombol login.
 *
 * Response:
 *   { "authenticated": true,  "role": "mahasiswa", "sudah_mendaftar": true/false, "is_eligible_angkatan": true/false }
 *   { "authenticated": false }
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Auth;
use App\Database;

$dotenv = Dotenv::createImmutable($root);
$dotenv->safeLoad();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

Auth::startSession(startPHP: true);
$csrfToken = Auth::generateCsrfToken();

// 1. Cek jika sudah login sebagai Admin
if (Auth::isLoggedInAdmin()) {
    $admin = Auth::getAdmin();
    $adminRole = Auth::getAdminRole();
    echo json_encode([
        'authenticated' => true,
        'role'          => 'admin',
        'admin_role'    => $adminRole,
        'admin_nama'    => $admin['nama'] ?? ($_SESSION['admin_nama'] ?? 'Admin'),
        'redirect_to'   => $adminRole === 'admin_perusahaan' ? '/perusahaan/index.html' : ($adminRole === 'admin_prodi' ? '/admin/prodi/index.html' : '/admin/index.html'),
        'csrf_token'    => $csrfToken,
    ]);
    exit;
}

// 2. Cek jika login sebagai Mahasiswa
if (Auth::isLoggedInMahasiswa()) {
    $mahasiswa = Auth::getMahasiswa();
    $mid = Auth::getMahasiswaId();
    $pdo = Database::getInstance();

    // CEK KRUSIAL: Apakah mahasiswa ini sudah didaftarkan sebagai Admin oleh Super Admin?
    $stmtCheckAdmin = $pdo->prepare(
        "SELECT id, nama, role, entitas_id, force_password_change, aktif 
         FROM admin 
         WHERE (LOWER(TRIM(email)) = :email OR (mahasiswa_id IS NOT NULL AND mahasiswa_id = :mid)) 
           AND aktif = 1 
         LIMIT 1"
    );
    $stmtCheckAdmin->execute([
        ':email' => strtolower(trim($mahasiswa['email'] ?? '')),
        ':mid'   => $mid
    ]);
    $adminFound = $stmtCheckAdmin->fetch(PDO::FETCH_ASSOC);

    if ($adminFound) {
        // Otomatis naikkan hak akses sesi ke Admin
        Auth::setAdminSession(
            (int)$adminFound['id'],
            $adminFound['nama'] ?: ($mahasiswa['nama'] ?? 'Admin'),
            $adminFound['role'] ?? 'admin_blka',
            !empty($adminFound['entitas_id']) ? (int)$adminFound['entitas_id'] : null,
            (bool)($adminFound['force_password_change'] ?? false)
        );

        echo json_encode([
            'authenticated' => true,
            'role'          => 'admin',
            'admin_role'    => $adminFound['role'] ?? 'admin_blka',
            'admin_nama'    => $adminFound['nama'] ?: ($mahasiswa['nama'] ?? 'Admin'),
            'redirect_to'   => $adminFound['role'] === 'admin_perusahaan' ? '/perusahaan/index.html' : ($adminFound['role'] === 'admin_prodi' ? '/admin/prodi/index.html' : '/admin/index.html'),
            'csrf_token'    => $csrfToken,
        ]);
        exit;
    }

    // 1. Cek apakah ada pendaftaran di periode dibuka
    $stmt = $pdo->prepare(
        "SELECT p.id, p.status, p.is_pengajuan, p.program, p.unit_pelaksana_periode_id, p.catatan_admin,
                COALESCE(upp.entitas_id, p.pengajuan_entitas_id) AS entitas_id,
                COALESCE(e.nama, e_peng.nama, p.pengajuan_unit_baru_nama, 'Unit Tujuan') AS nama_unit,
                pr.nama AS nama_periode,
                pr.pengumuman_dibuka,
                pr.tanggal_selesai,
                pr.jam_selesai
         FROM pendaftaran p
         JOIN periode pr ON p.periode_id = pr.id
         LEFT JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
         LEFT JOIN entitas_perusahaan e ON upp.entitas_id = e.id
         LEFT JOIN entitas_perusahaan e_peng ON p.pengajuan_entitas_id = e_peng.id
         WHERE p.mahasiswa_id = :mid AND pr.status = 'dibuka'
         LIMIT 1"
    );
    $stmt->execute([':mid' => $mid]);
    $pendaftaranAktif = $stmt->fetch(PDO::FETCH_ASSOC);

    $isDitolakPeriodeAktif = ($pendaftaranAktif && $pendaftaranAktif['status'] === 'ditolak');
    $isDibatalkanPeriodeAktif = ($pendaftaranAktif && $pendaftaranAktif['status'] === 'dibatalkan');
    // Jika ditolak atau dibatalkan, mahasiswa TIDAK dianggap sudah terkunci mendaftar (bisa mendaftar ulang)
    $sudahMendaftar = ($pendaftaranAktif && !in_array($pendaftaranAktif['status'], ['ditolak', 'dibatalkan'], true));

    $pendaftaranAktifSummary = null;
    if ($sudahMendaftar && $pendaftaranAktif) {
        $stRaw = (string)$pendaftaranAktif['status'];
        $isPub = (int)($pendaftaranAktif['pengumuman_dibuka'] ?? 0) === 1;
        $isPeng = (int)($pendaftaranAktif['is_pengajuan'] ?? 0) === 1;
        $isPeriodeStillOpen = !\App\PeriodeHelper::isPeriodeExpired([
            'tanggal_selesai' => $pendaftaranAktif['tanggal_selesai'] ?? null,
            'jam_selesai'     => $pendaftaranAktif['jam_selesai'] ?? null,
        ]);
        $bisaDibatalkan = $isPeriodeStillOpen && in_array($stRaw, ['diajukan', 'pengajuan'], true);

        if ($stRaw === 'pengajuan') {
            $statusLabel = 'Menunggu Verifikasi Pengajuan Mandiri';
            $statusTone = 'wait';
        } elseif (!$isPub) {
            $statusLabel = 'Dalam Proses Seleksi / Menunggu Pengumuman';
            $statusTone = 'wait';
        } elseif ($stRaw === 'diterima') {
            $statusLabel = 'Diterima Magang';
            $statusTone = 'open';
        } elseif ($stRaw === 'dipindahkan') {
            $statusLabel = 'Diterima (Dipindahkan)';
            $statusTone = 'open';
        } else {
            $statusLabel = 'Menunggu Penetapan';
            $statusTone = 'wait';
        }

        $pendaftaranAktifSummary = [
            'id'              => (int)$pendaftaranAktif['id'],
            'nama_periode'    => (string)$pendaftaranAktif['nama_periode'],
            'nama_unit'       => (string)$pendaftaranAktif['nama_unit'],
            'program'         => (string)($pendaftaranAktif['program'] ?? ''),
            'is_pengajuan'    => $isPeng,
            'status'          => $stRaw,
            'status_label'    => $statusLabel,
            'status_tone'     => $statusTone,
            'bisa_dibatalkan' => $bisaDibatalkan,
        ];
    }

    // 1b. Cek apakah pernah mendaftar di periode manapun (riwayat) & apakah ada pengumuman hasil dibuka
    $stmtRiwayat = $pdo->prepare("SELECT COUNT(*) FROM pendaftaran WHERE mahasiswa_id = :mid");
    $stmtRiwayat->execute([':mid' => $mid]);
    $hasRiwayat = (int) $stmtRiwayat->fetchColumn() > 0;

    $stmtLatestPeng = $pdo->prepare("
        SELECT p.id, p.status, p.unit_pelaksana_periode_id, pr.pengumuman_dibuka, pr.status AS periode_status
        FROM pendaftaran p
        JOIN periode pr ON p.periode_id = pr.id
        WHERE p.mahasiswa_id = :mid
        ORDER BY p.id DESC
        LIMIT 1
    ");
    $stmtLatestPeng->execute([':mid' => $mid]);
    $latestPeng = $stmtLatestPeng->fetch(PDO::FETCH_ASSOC) ?: null;
    $adaPengumumanHasil = false;
    $pengumumanHasilKey = null;
    if ($latestPeng) {
        $isPubLatest = (int)($latestPeng['pengumuman_dibuka'] ?? 0) === 1;
        if ($isPubLatest && in_array($latestPeng['status'], ['diterima', 'dipindahkan'], true)) {
            $adaPengumumanHasil = true;
        } elseif ($latestPeng['status'] === 'ditolak' && ($latestPeng['periode_status'] ?? '') === 'dibuka') {
            $adaPengumumanHasil = true;
        }
        if ($adaPengumumanHasil) {
            $pengumumanHasilKey = $latestPeng['id'] . ':' . $latestPeng['status'] . ':' . $latestPeng['unit_pelaksana_periode_id'];
        }
    }

    // 2. Cek kelayakan angkatan (eligible cohorts) & status periode dibuka
    $stmtP = $pdo->query("SELECT id, nama, angkatan_eligible FROM periode WHERE status = 'dibuka' LIMIT 1");
    $activePeriode = $stmtP->fetch(PDO::FETCH_ASSOC) ?: null;

    $isEligibleAngkatan = true;
    $angkatanEligibleText = null;

    $mhsAngkatan = (int)($mahasiswa['angkatan'] ?? 0);
    $fullAngkatan = $mhsAngkatan < 100 ? (2000 + $mhsAngkatan) : $mhsAngkatan;

    if ($activePeriode && !empty($activePeriode['angkatan_eligible'])) {
        $eligibleList = array_map('trim', explode(',', $activePeriode['angkatan_eligible']));
        $angkatanEligibleText = implode(', ', $eligibleList);

        $isEligibleAngkatan = in_array((string)$fullAngkatan, $eligibleList, true) || in_array((string)$mhsAngkatan, $eligibleList, true);
    }

    // 3. Cek reservasi aktif yang masih ditahan
    $stmtActiveRes = $pdo->prepare(
        "SELECT r.id AS reservasi_id, r.unit_pelaksana_periode_id AS upp_id, r.is_pengajuan, r.expired_at, r.draft_data, e.nama AS nama_unit, e.alamat AS alamat_unit
         FROM reservasi r
         JOIN unit_pelaksana_periode upp ON r.unit_pelaksana_periode_id = upp.id
         JOIN entitas_perusahaan e ON upp.entitas_id = e.id
         WHERE r.mahasiswa_id = :mid AND r.status = 'ditahan' AND r.expired_at > NOW()
         ORDER BY r.id DESC LIMIT 1"
    );
    $stmtActiveRes->execute([':mid' => $mid]);
    $activeReservasi = $stmtActiveRes->fetch(PDO::FETCH_ASSOC) ?: null;

    $draftData = null;
    if ($activeReservasi && !empty($activeReservasi['draft_data'])) {
        $draftData = json_decode($activeReservasi['draft_data'], true);
    }
    if (!$draftData && !empty($mahasiswa['draft_data'])) {
        $draftData = json_decode($mahasiswa['draft_data'], true);
    }

    if ($activeReservasi) {
        $activeReservasi['is_pengajuan'] = (bool)($activeReservasi['is_pengajuan'] ?? false);
        unset($activeReservasi['draft_data']);
    }

    if ($activeReservasi && !empty($activeReservasi['expired_at'])) {
        $expTs = strtotime($activeReservasi['expired_at']);
        $activeReservasi['expired_at_iso'] = date('c', $expTs);
        $activeReservasi['expired_at_ms']  = $expTs * 1000;
    }

    echo json_encode([
        'authenticated'          => true,
        'role'                   => 'mahasiswa',
        'ada_periode_dibuka'     => (bool)$activePeriode,
        'periode_aktif'          => $activePeriode ? [
            'id'   => (int)$activePeriode['id'],
            'nama' => $activePeriode['nama'],
        ] : null,
        'sudah_mendaftar'          => $sudahMendaftar,
        'pendaftaran_aktif'        => $pendaftaranAktifSummary,
        'is_ditolak_periode_aktif' => $isDitolakPeriodeAktif,
        'is_dibatalkan_periode_aktif' => $isDibatalkanPeriodeAktif,
        'bisa_daftar_ulang'        => ($isDitolakPeriodeAktif || $isDibatalkanPeriodeAktif) && (bool)$activePeriode,
        'unit_ditolak_sebelumnya_upp_id' => $isDitolakPeriodeAktif ? (int)$pendaftaranAktif['unit_pelaksana_periode_id'] : null,
        'unit_ditolak_nama'      => $isDitolakPeriodeAktif ? $pendaftaranAktif['nama_unit'] : null,
        'alasan_penolakan'       => $isDitolakPeriodeAktif ? $pendaftaranAktif['catatan_admin'] : null,
        'periode_ditolak_nama'   => $isDitolakPeriodeAktif ? ($pendaftaranAktif['nama_periode'] ?? ($activePeriode['nama'] ?? null)) : null,
        'has_riwayat_pendaftaran'=> $hasRiwayat,
        'ada_pengumuman_hasil'   => $adaPengumumanHasil,
        'pengumuman_hasil_key'   => $pengumumanHasilKey,
        'is_eligible_pendaftaran_aktif' => $isEligibleAngkatan,
        'is_eligible_angkatan'   => $isEligibleAngkatan,
        'angkatan_eligible'      => $angkatanEligibleText,
        'mhs_angkatan'           => $fullAngkatan,

        'pengajuan_aktif'        => \App\PengajuanHelper::getSettings($pdo)['aktif'],
        'active_reservasi'       => $activeReservasi,
        'draft_data'             => $draftData,
        'reservation_minutes'    => \App\ReservasiHelper::getReservationMinutes(),
        'csrf_token'             => $csrfToken,
        'user'                   => [
            'nama'     => $mahasiswa['nama'] ?? '-',
            'nim'      => $mahasiswa['nim'] ?? '-',
            'email'    => $mahasiswa['email'] ?? '-',
            'jurusan'  => $mahasiswa['jurusan_nama'] ?? '-',
            'angkatan' => $fullAngkatan,
        ]
    ]);
    exit;

}

http_response_code(200);
echo json_encode([
    'authenticated' => false,
    'csrf_token'    => $csrfToken
]);
