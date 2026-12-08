<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Auth;
use App\Database;
use App\MahasiswaProfileHelper;
use App\NotifikasiHelper;
use App\PeriodeHelper;
use App\ReservasiHelper;

$root = dirname(__DIR__, 2);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

Auth::requireMahasiswaApi();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

try {
    $pdo = Database::getInstance();
    $mid = Auth::getMahasiswaId();
    $mhs = Auth::getMahasiswa();

    if (!$mhs || $mid <= 0) {
        http_response_code(401);
        echo json_encode(['error' => 'Sesi mahasiswa tidak valid.']);
        exit;
    }

    // Auto-cleanup reservasi kedaluwarsa & tutup periode lewat batas waktu (throttled agar ringan saat trafik tinggi)
    try {
        ReservasiHelper::cleanupExpiredIfDue($pdo, 15);
        PeriodeHelper::closeExpiredPeriodes($pdo);
    } catch (\Throwable $_) {}

    // 1. Periode aktif (status = 'dibuka')
    $stmtPer = $pdo->query("
        SELECT id, nama, tanggal_mulai, tanggal_selesai, jam_selesai, status,
               pengumuman_dibuka, angkatan_eligible,
               syarat_transkrip, syarat_cv, syarat_porto, syarat_linkedin
        FROM periode
        WHERE status = 'dibuka'
        ORDER BY id DESC
        LIMIT 1
    ");
    $activePeriode = $stmtPer ? ($stmtPer->fetch(PDO::FETCH_ASSOC) ?: null) : null;

    // Cek kelayakan angkatan pada periode dibuka
    $isEligibleAngkatan = true;
    $angkatanEligibleText = null;
    $fullAngkatan = NotifikasiHelper::normalizeAngkatan($mhs['angkatan'] ?? 0);
    if ($activePeriode && !empty($activePeriode['angkatan_eligible'])) {
        $eligibleList = array_filter(array_map('trim', explode(',', (string)$activePeriode['angkatan_eligible'])));
        if (!empty($eligibleList)) {
            $angkatanEligibleText = implode(', ', $eligibleList);
            $normList = array_map(fn($x) => NotifikasiHelper::normalizeAngkatan($x), $eligibleList);
            if ($fullAngkatan > 0 && !in_array($fullAngkatan, $normList, true)) {
                $isEligibleAngkatan = false;
            }
        }
    }

    // 2. Kelengkapan profil & berkas
    $kelengkapan = MahasiswaProfileHelper::computeReadiness($mhs, $activePeriode);

    // 3. Cek reservasi aktif (timer sedang berjalan)
    $stmtRes = $pdo->prepare("
        SELECT r.id AS reservasi_id, r.expired_at, r.is_pengajuan, e.nama AS nama_unit
        FROM reservasi r
        JOIN unit_pelaksana_periode upp ON r.unit_pelaksana_periode_id = upp.id
        JOIN entitas_perusahaan e ON upp.entitas_id = e.id
        WHERE r.mahasiswa_id = ? AND r.status = 'ditahan' AND r.expired_at > NOW()
        ORDER BY r.id DESC
        LIMIT 1
    ");
    $stmtRes->execute([$mid]);
    $activeReservasi = $stmtRes->fetch(PDO::FETCH_ASSOC) ?: null;

    // 4. Ambil pendaftaran terbaru (prioritaskan periode dibuka; fallback ke pendaftaran terbaru mahasiswa)
    $stmtReg = $pdo->prepare("
        SELECT p.id, p.periode_id, p.status, p.is_dipindahkan, p.is_pengajuan, p.program,
               p.catatan_admin, p.submitted_at,
               pr.nama AS periode_nama, pr.status AS periode_status, pr.pengumuman_dibuka,
               COALESCE(e.nama, e_peng.nama, p.pengajuan_unit_baru_nama, 'Unit Usulan') AS unit_nama,
               COALESCE(e.alamat, e_peng.alamat, p.pengajuan_unit_baru_alamat) AS unit_alamat,
               e_asal.nama AS unit_asal_nama,
               e_asal.alamat AS unit_asal_alamat
        FROM pendaftaran p
        JOIN periode pr ON p.periode_id = pr.id
        LEFT JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
        LEFT JOIN entitas_perusahaan e ON upp.entitas_id = e.id
        LEFT JOIN entitas_perusahaan e_peng ON p.pengajuan_entitas_id = e_peng.id
        LEFT JOIN unit_pelaksana_periode upp_asal ON p.unit_pelaksana_periode_asal_id = upp_asal.id
        LEFT JOIN entitas_perusahaan e_asal ON upp_asal.entitas_id = e_asal.id
        WHERE p.mahasiswa_id = ?
        ORDER BY (CASE WHEN pr.status = 'dibuka' THEN 0 ELSE 1 END) ASC, p.id DESC
        LIMIT 1
    ");
    $stmtReg->execute([$mid]);
    $latestReg = $stmtReg->fetch(PDO::FETCH_ASSOC) ?: null;

    $regForDashboard = null;
    $isPengumumanBukaReg = false;
    if ($latestReg) {
        $isPengumumanBukaReg = (int)($latestReg['pengumuman_dibuka'] ?? 0) === 1;
        $isDitolak = ($latestReg['status'] === 'ditolak');
        $isDibatalkan = ($latestReg['status'] === 'dibatalkan');
        $isPengMenunggu = ($latestReg['status'] === 'pengajuan');
        $displayStatus = $latestReg['status'];
        if (!$isPengumumanBukaReg && !$isDitolak && !$isDibatalkan && !$isPengMenunggu) {
            $displayStatus = 'menunggu_pengumuman';
        }
        $isInActivePeriode = ($activePeriode && (int)$latestReg['periode_id'] === (int)$activePeriode['id']);
        $isPeriodeOpen = $activePeriode && !PeriodeHelper::isPeriodeExpired([
            'tanggal_selesai' => $activePeriode['tanggal_selesai'] ?? null,
            'jam_selesai'     => $activePeriode['jam_selesai'] ?? null,
        ]);
        $canDownloadSurat = $isPengumumanBukaReg && in_array($latestReg['status'], ['diterima', 'dipindahkan'], true);
        $bisaDibatalkan = ($isInActivePeriode && $isPeriodeOpen && in_array($latestReg['status'], ['diajukan', 'pengajuan'], true));

        $regForDashboard = [
            'id'                     => (int)$latestReg['id'],
            'periode_id'             => (int)$latestReg['periode_id'],
            'periode_nama'           => $latestReg['periode_nama'],
            'is_periode_aktif'       => $isInActivePeriode,
            'is_menunggu_pengumuman' => (!$isPengumumanBukaReg && !$isDitolak && !$isDibatalkan),
            'display_status'         => $displayStatus,
            'is_pengajuan'           => (int)($latestReg['is_pengajuan'] ?? 0) === 1,
            'is_dipindahkan'         => $isPengumumanBukaReg && (int)($latestReg['is_dipindahkan'] ?? 0) === 1,
            'unit_nama'              => ($isPengumumanBukaReg || $isDitolak || $isDibatalkan)
                ? $latestReg['unit_nama']
                : ($latestReg['unit_asal_nama'] ?: $latestReg['unit_nama']),
            'unit_alamat'            => ($isPengumumanBukaReg || $isDitolak || $isDibatalkan)
                ? ($latestReg['unit_alamat'] ?? null)
                : (($latestReg['unit_asal_alamat'] ?? null) ?: ($latestReg['unit_alamat'] ?? null)),
            'catatan_admin'          => ($isDitolak || $isDibatalkan || $isPengumumanBukaReg) ? $latestReg['catatan_admin'] : null,
            'bisa_daftar_ulang'      => ($isInActivePeriode && ($isDitolak || $isDibatalkan) && $isPeriodeOpen),
            'bisa_dibatalkan'        => $bisaDibatalkan,
            'can_download_surat'     => $canDownloadSurat,
            'submitted_at'           => $latestReg['submitted_at'],
        ];
    }

    // 5. Stepper 4 Tahapan hanya tampil saat ada periode pendaftaran yang sedang DIBUKA & angkatan eligible
    //    Saat periode ditutup (termasuk masa tunggu pengumuman), Dashboard tampil fresh tanpa Stepper;
    //    informasi tahap pengumuman ditampilkan terpusat pada kartu Hero Status.
    $showStepper = ($activePeriode !== null && $isEligibleAngkatan);
    $regForStepper = null;
    if ($showStepper && $latestReg && (int)$latestReg['periode_id'] === (int)$activePeriode['id']) {
        $regForStepper = $latestReg;
    }
    $stepper = MahasiswaProfileHelper::deriveJourneyStage(
        $kelengkapan,
        $regForStepper,
        $regForStepper ? ((int)($regForStepper['pengumuman_dibuka'] ?? 0) === 1) : false
    );

    // 6. 3 Notifikasi terbaru + unread count
    $notifSummary = NotifikasiHelper::getUnreadSummary($pdo, $mid);
    $ctx = NotifikasiHelper::getMahasiswaContext($pdo, $mid);
    $nParams = [':read_mid_d' => $mid];
    $nWhere = NotifikasiHelper::buildVisibilityWhere($ctx, $nParams);

    $stmtNotif = $pdo->prepare("
        SELECT n.id, n.kategori, n.judul, n.isi, n.is_pinned, n.sumber,
               COALESCE(n.published_at, n.created_at) AS waktu_tayang,
               nb.read_at
        FROM notifikasi n
        LEFT JOIN periode pr_gate ON n.periode_id = pr_gate.id
        LEFT JOIN notifikasi_baca nb ON nb.notifikasi_id = n.id AND nb.mahasiswa_id = :read_mid_d
        WHERE {$nWhere}
        ORDER BY n.is_pinned DESC, COALESCE(n.published_at, n.created_at) DESC, n.id DESC
        LIMIT 3
    ");
    $stmtNotif->execute($nParams);
    $recentNotifs = [];
    foreach ($stmtNotif->fetchAll(PDO::FETCH_ASSOC) as $nr) {
        $snip = trim((string)preg_replace('/\s+/', ' ', (string)$nr['isi']));
        if (mb_strlen($snip) > 110) {
            $snip = mb_substr($snip, 0, 107) . '...';
        }
        $recentNotifs[] = [
            'id'             => (int)$nr['id'],
            'kategori'       => $nr['kategori'],
            'kategori_label' => NotifikasiHelper::CATEGORY_LABELS[$nr['kategori']] ?? ucfirst($nr['kategori']),
            'judul'          => $nr['judul'],
            'ringkasan'      => $snip,
            'is_pinned'      => (int)$nr['is_pinned'] === 1,
            'is_read'        => !empty($nr['read_at']),
            'waktu_tayang'   => $nr['waktu_tayang'],
        ];
    }

    // 7. Dokumen panduan (Pedoman & Log Book) dengan validasi skema URL aman
    $safeDocUrl = static function (?string $raw, string $fallback): string {
        $u = trim((string)$raw);
        if ($u === '' || preg_match('/[\x00-\x1F\x7F]/', $u)) {
            return $fallback;
        }
        if (str_starts_with($u, '/') && !str_starts_with($u, '//')) {
            return $u;
        }
        if (preg_match('/^https?:\/\/.+/i', $u) && filter_var($u, FILTER_VALIDATE_URL)) {
            return $u;
        }
        return $fallback;
    };

    $docRows = $pdo->query("SELECT kunci, nilai FROM pengaturan WHERE kunci LIKE 'doc_%'")->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    $pedomanTipe = $docRows['doc_pedoman_tipe'] ?? 'file';
    $rawPedoman  = ($pedomanTipe === 'url' && !empty($docRows['doc_pedoman_url']))
        ? $docRows['doc_pedoman_url']
        : (!empty($docRows['doc_pedoman_file']) ? $docRows['doc_pedoman_file'] : '');
    $pedomanUrl  = $safeDocUrl($rawPedoman, '/assets/docs/pedoman-magang.pdf');

    $logbookTipe = $docRows['doc_logbook_tipe'] ?? 'file';
    $rawLogbook  = ($logbookTipe === 'url' && !empty($docRows['doc_logbook_url']))
        ? $docRows['doc_logbook_url']
        : (!empty($docRows['doc_logbook_file']) ? $docRows['doc_logbook_file'] : '');
    $logbookUrl  = $safeDocUrl($rawLogbook, '/assets/docs/logbook.docx');

    echo json_encode([
        'ok'   => true,
        'user' => [
            'nim'        => $mhs['nim'],
            'nama'       => $mhs['nama'],
            'email'      => $mhs['email'],
            'angkatan'   => $fullAngkatan ?: $mhs['angkatan'],
            'jurusan'    => $mhs['jurusan_nama'] ?? '-',
            'needs_nama' => (bool)($mhs['needs_nama'] ?? false),
        ],
        'kelengkapan'      => $kelengkapan,
        'periode_aktif'    => $activePeriode ? [
            'id'                     => (int)$activePeriode['id'],
            'nama'                   => $activePeriode['nama'],
            'tanggal_selesai'        => $activePeriode['tanggal_selesai'],
            'jam_selesai'            => $activePeriode['jam_selesai'],
            'is_eligible_angkatan'   => $isEligibleAngkatan,
            'angkatan_eligible_text' => $angkatanEligibleText,
        ] : null,
        'active_reservasi' => $activeReservasi ? [
            'reservasi_id' => (int)$activeReservasi['reservasi_id'],
            'nama_unit'    => $activeReservasi['nama_unit'],
            'expired_at'   => $activeReservasi['expired_at'],
            'is_pengajuan' => (int)($activeReservasi['is_pengajuan'] ?? 0) === 1,
        ] : null,
        'pendaftaran_terbaru' => $regForDashboard,
        'pengajuan_aktif'     => \App\PengajuanHelper::getSettings($pdo)['aktif'],
        'show_stepper'        => $showStepper,
        'stepper'             => $stepper,
        'notifikasi'          => [
            'unread_count' => $notifSummary['unread_count'],
            'recent'       => $recentNotifs,
        ],
        'dokumen' => [
            'pedoman' => [
                'judul'        => $docRows['doc_pedoman_judul'] ?? 'Buku Pedoman Magang',
                'deskripsi'    => $docRows['doc_pedoman_deskripsi'] ?? 'Panduan lengkap alur pendaftaran, persyaratan berkas, dan tata tertib magang PLN.',
                'badge'        => $docRows['doc_pedoman_badge'] ?? ($pedomanTipe === 'url' ? 'Tautan' : 'PDF'),
                'btn_text'     => $docRows['doc_pedoman_btn_text'] ?? 'Buka Pedoman',
                'download_url' => $pedomanUrl,
            ],
            'logbook' => [
                'judul'        => $docRows['doc_logbook_judul'] ?? 'Format Log Book Magang',
                'deskripsi'    => $docRows['doc_logbook_deskripsi'] ?? 'Format resmi pencatatan aktivitas harian dan bimbingan mentor selama magang.',
                'badge'        => $docRows['doc_logbook_badge'] ?? ($logbookTipe === 'url' ? 'Tautan' : 'Dokumen'),
                'btn_text'     => $docRows['doc_logbook_btn_text'] ?? 'Buka Log Book',
                'download_url' => $logbookUrl,
            ],
        ],
        'csrf_token' => Auth::generateCsrfToken(),
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal memuat data dashboard mahasiswa.')]);
}
