<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Database;
use App\Auth;
use App\Models\PicNarahubung;

$root = dirname(__DIR__, 2);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
Auth::requireMahasiswaApi();

try {
    $mahasiswaId = Auth::getMahasiswaId();
    $pdo = Database::getInstance();
    
    // 1. Cek apakah ada periode yang sedang DIBUKA saat ini
    $stmtActive = $pdo->query("SELECT id, nama, status, pengumuman_dibuka, angkatan_eligible, tanggal_selesai, jam_selesai FROM periode WHERE status = 'dibuka' LIMIT 1");
    $activePeriode = $stmtActive->fetch(PDO::FETCH_ASSOC) ?: null;
    $isActivePeriodeOpen = $activePeriode && !\App\PeriodeHelper::isPeriodeExpired([
        'tanggal_selesai' => $activePeriode['tanggal_selesai'] ?? null,
        'jam_selesai'     => $activePeriode['jam_selesai'] ?? null,
    ]);

    // 2. Ambil seluruh riwayat pendaftaran mahasiswa
    $stmtAllReg = $pdo->prepare("
        SELECT 
            p.id AS pendaftaran_id,
            p.status, 
            p.submitted_at, 
            p.program,
            p.transkrip_path,
            p.transkrip_uploaded_at,
            p.cv_path,
            p.cv_uploaded_at,
            p.porto_path,
            p.porto_uploaded_at,
            p.linkedin_link,
            p.nama_snapshot AS nama,
            m.nim,
            m.jurusan_id,
            j.nama_jurusan AS jurusan_nama,
            p.is_dipindahkan,
            p.is_pengajuan,
            p.pengajuan_pic_nama,
            p.pengajuan_pic_kontak,
            p.pengajuan_pic_jabatan,
            p.pengajuan_bukti_link,
            p.pengajuan_catatan,
            p.pengajuan_unit_baru_nama,
            p.pengajuan_unit_baru_alamat,
            p.catatan_admin,
            upp.kuota_tersisa,
            COALESCE(upp.entitas_id, p.pengajuan_entitas_id) AS entitas_id,
            COALESCE(e.nama, e_peng.nama, p.pengajuan_unit_baru_nama, 'Unit Usulan') AS nama_unit,
            COALESCE(e.alamat, e_peng.alamat, p.pengajuan_unit_baru_alamat) AS alamat_unit,
            e_asal.nama AS nama_unit_asal,
            e_asal.alamat AS alamat_unit_asal,
            pr.id AS periode_id,
            pr.nama AS nama_periode,
            pr.status AS status_periode,
            pr.pengumuman_dibuka
        FROM pendaftaran p
        JOIN mahasiswa m ON p.mahasiswa_id = m.id
        LEFT JOIN jurusan j ON m.jurusan_id = j.id
        JOIN periode pr ON p.periode_id = pr.id
        LEFT JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
        LEFT JOIN entitas_perusahaan e ON upp.entitas_id = e.id
        LEFT JOIN entitas_perusahaan e_peng ON p.pengajuan_entitas_id = e_peng.id
        LEFT JOIN unit_pelaksana_periode upp_asal ON p.unit_pelaksana_periode_asal_id = upp_asal.id
        LEFT JOIN entitas_perusahaan e_asal ON upp_asal.entitas_id = e_asal.id
        WHERE p.mahasiswa_id = :mid
        ORDER BY p.id DESC
    ");
    $stmtAllReg->execute([':mid' => $mahasiswaId]);
    $rawList = $stmtAllReg->fetchAll(PDO::FETCH_ASSOC);

    $isRegisteredInActive = false;
    $isDitolakInActive = false;
    $isDibatalkanInActive = false;
    $bisaDaftarUlangActive = false;
    $processedList = [];

    foreach ($rawList as $row) {
        $isPengumumanBuka = (bool)($row['pengumuman_dibuka'] ?? false);
        $isThisPeriodActive = ($activePeriode && (int)$row['periode_id'] === (int)$activePeriode['id']);
        $isDitolak = ($row['status'] === 'ditolak');
        $isDibatalkan = ($row['status'] === 'dibatalkan');
        $isPengajuanMenunggu = ($row['status'] === 'pengajuan');
        $bisaDibatalkan = ($isThisPeriodActive && $isActivePeriodeOpen && in_array($row['status'], ['diajukan', 'pengajuan'], true));

        if ($isThisPeriodActive) {
            if ($isDitolak) {
                $isDitolakInActive = true;
                $bisaDaftarUlangActive = $isActivePeriodeOpen;
                $isRegisteredInActive = false; // Mahasiswa ditolak bisa mendaftar ulang
            } elseif ($isDibatalkan) {
                $isDibatalkanInActive = true;
                $bisaDaftarUlangActive = $isActivePeriodeOpen;
                $isRegisteredInActive = false; // Mahasiswa yang membatalkan bisa mendaftar ulang
            } else {
                $isRegisteredInActive = true;
            }
        }

        $displayStatus = $row['status'];
        // Jika ditolak, dibatalkan, atau masih menunggu verifikasi pengajuan, langsung tampilkan statusnya
        if (!$isPengumumanBuka && !$isDitolak && !$isDibatalkan && !$isPengajuanMenunggu) {
            $displayStatus = 'menunggu_pengumuman';
        }

        // Resolusi PIC Narahubung jika pengumuman dibuka dan diterima / dipindahkan
        $picNarahubung = null;
        if ($isPengumumanBuka && !empty($row['entitas_id']) && ($row['status'] === 'diterima' || $row['status'] === 'dipindahkan' || (bool)$row['is_dipindahkan'])) {
            $picData = PicNarahubung::resolveForUnit((int)$row['entitas_id']);
            if ($picData) {
                $picNarahubung = [
                    'nama_pic'     => $picData['nama_pic'],
                    'area_hcbp'    => $picData['area_hcbp'],
                    'no_wa'        => $picData['no_wa'],
                    'email'        => $picData['email'],
                    'nama_entitas' => $picData['nama_entitas'],
                    'keterangan'   => $picData['keterangan']
                ];
            }
        }

        $processedList[] = [
            'pendaftaran_id'    => (int)$row['pendaftaran_id'],
            'periode_id'        => (int)$row['periode_id'],
            'periode_nama'      => $row['nama_periode'],
            'periode_status'    => $row['status_periode'],
            'is_periode_aktif'  => $isThisPeriodActive,
            'pengumuman_dibuka' => $isPengumumanBuka,
            'status'            => $displayStatus,
            'raw_status'        => $displayStatus,
            'bisa_daftar_ulang' => ($isThisPeriodActive && ($isDitolak || $isDibatalkan) && $isActivePeriodeOpen),
            'bisa_dibatalkan'   => $bisaDibatalkan,
            'program'           => $row['program'],
            'nama'              => $row['nama'],
            'nim'               => $row['nim'],
            'jurusan'           => $row['jurusan_nama'] ?? '-',
            'nama_unit'         => ($isPengumumanBuka || $isDitolak || $isDibatalkan) ? $row['nama_unit'] : ($row['nama_unit_asal'] ?: $row['nama_unit']),
            'alamat_unit'       => ($isPengumumanBuka || $isDitolak || $isDibatalkan) ? ($row['alamat_unit'] ?? null) : (($row['alamat_unit_asal'] ?? null) ?: ($row['alamat_unit'] ?? null)),
            'nama_unit_asal'    => ($isPengumumanBuka || $isDitolak) ? $row['nama_unit_asal'] : null,
            'alamat_unit_asal'  => ($isPengumumanBuka || $isDitolak) ? ($row['alamat_unit_asal'] ?? null) : null,
            'is_dipindahkan'    => $isPengumumanBuka ? (bool)$row['is_dipindahkan'] : false,
            'is_pengajuan'      => (bool)($row['is_pengajuan'] ?? false),
            'pengajuan_info'    => !empty($row['is_pengajuan']) ? [
                'pic_nama'     => $row['pengajuan_pic_nama'] ?? null,
                'pic_kontak'   => $row['pengajuan_pic_kontak'] ?? null,
                'pic_jabatan'  => $row['pengajuan_pic_jabatan'] ?? null,
                'bukti_link'   => $row['pengajuan_bukti_link'] ?? null,
                'catatan'      => $row['pengajuan_catatan'] ?? null,
                'is_unit_baru' => !empty($row['pengajuan_unit_baru_nama']) && empty($row['entitas_id']),
            ] : null,
            'catatan_admin'     => ($isDitolak || $isDibatalkan || $isPengumumanBuka) ? $row['catatan_admin'] : null,
            'pic_narahubung'    => $picNarahubung,
            'submitted_at'      => $row['submitted_at'],
            'id'                => (int)$row['pendaftaran_id'],
            'transkrip_path'    => $row['transkrip_path'] ?? null,
            'transkrip_uploaded_at' => $row['transkrip_uploaded_at'] ?? null,
            'transkrip_filename'=> !empty($row['transkrip_path']) ? (str_starts_with((string)$row['transkrip_path'], 'http') ? 'Tautan Transkrip Nilai' : basename((string)$row['transkrip_path'])) : null,
            'cv_path'           => $row['cv_path'] ?? null,
            'cv_uploaded_at'    => $row['cv_uploaded_at'] ?? null,
            'cv_filename'       => !empty($row['cv_path']) ? (str_starts_with((string)$row['cv_path'], 'http') ? 'Tautan Curriculum Vitae (CV)' : basename((string)$row['cv_path'])) : null,
            'porto_path'        => $row['porto_path'] ?? null,
            'porto_uploaded_at' => $row['porto_uploaded_at'] ?? null,
            'porto_filename'    => !empty($row['porto_path']) ? (str_starts_with((string)$row['porto_path'], 'http') ? 'Tautan Portofolio' : basename((string)$row['porto_path'])) : null,
            'linkedin_link'     => $row['linkedin_link'] ?? null
        ];
    }

    echo json_encode([
        'ok'                           => true,
        'has_registrations'            => count($processedList) > 0,
        'terdaftar'                    => count($processedList) > 0,
        'total'                        => count($processedList),
        'ada_periode_dibuka'           => (bool)$activePeriode,
        'sudah_mendaftar_periode_aktif'=> $isRegisteredInActive,
        'is_ditolak_periode_aktif'     => $isDitolakInActive,
        'is_dibatalkan_periode_aktif'  => $isDibatalkanInActive,
        'bisa_daftar_ulang'            => $bisaDaftarUlangActive,
        'pengajuan_aktif'              => \App\PengajuanHelper::getSettings($pdo)['aktif'],
        'periode_aktif_saat_ini'       => $activePeriode ? [
            'id'   => (int)$activePeriode['id'],
            'nama' => $activePeriode['nama'],
        ] : null,
        'data'                         => $processedList
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal memuat riwayat pendaftaran.')]);
}
