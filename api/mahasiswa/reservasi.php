<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Database;
use App\Auth;
use App\UserException;

$root = dirname(__DIR__, 2);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
Auth::requireMahasiswaApi();
Auth::requireCsrfApi();
Auth::rateLimit('reservasi', 15, 60); // Max 15 request per menit (war kuota: unit cepat penuh, user sering coba unit lain)

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true);
if (!isset($body['upp_id'])) {
    http_response_code(400);
    echo json_encode(['error' => 'upp_id wajib diisi.']);
    exit;
}

$uppId = (int)$body['upp_id'];
$isPengajuan = !empty($body['is_pengajuan']);
if ($isPengajuan) {
    http_response_code(400);
    echo json_encode(['error' => 'Pengajuan mandiri kini dilakukan melalui menu Pengajuan Mandiri di sidebar mahasiswa.']);
    exit;
}
$mahasiswaId = Auth::getMahasiswaId();

$draftJson = null;
if (isset($body['draft']) && (is_array($body['draft']) || is_object($body['draft']))) {
    $draftJson = json_encode($body['draft'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

try {
    // 0. Throttled cleanup di luar transaksi agar tidak mengunci semua unit pada tiap klik Pilih
    \App\ReservasiHelper::cleanupExpiredIfDue(Database::getInstance(), 15);

    $result = Database::transaction(function (PDO $pdo) use ($mahasiswaId, $uppId, $isPengajuan, $draftJson) {
        // 0b. Kunci baris mahasiswa untuk mencegah 2 tab paralel dari user sama menahan 2 slot sekaligus
        $stmtLockMhs = $pdo->prepare("SELECT id FROM mahasiswa WHERE id = :mid FOR UPDATE");
        $stmtLockMhs->execute([':mid' => $mahasiswaId]);

        // 1. Batalkan reservasi sebelumnya milik mahasiswa ini yang masih 'ditahan'
        $stmtCekRes = $pdo->prepare("
            SELECT id FROM reservasi 
            WHERE mahasiswa_id = :mid AND status = 'ditahan'
            FOR UPDATE
        ");
        $stmtCekRes->execute([':mid' => $mahasiswaId]);
        $oldReservations = $stmtCekRes->fetchAll(PDO::FETCH_ASSOC);

        foreach ($oldReservations as $old) {
            \App\ReservasiHelper::batalkanReservasi($pdo, (int)$old['id'], $mahasiswaId);
        }

        // 2. Kunci row unit_pelaksana_periode untuk cek kuota dan periode
        $stmtUpp = $pdo->prepare("
            SELECT upp.id, upp.tipe_kuota, upp.kuota_tersisa, upp.kuota_total, upp.aktif AS upp_aktif, upp.periode_id, pr.nama AS nama_periode, pr.status AS status_periode, pr.angkatan_eligible, pr.tanggal_selesai, pr.jam_selesai
            FROM unit_pelaksana_periode upp 
            JOIN periode pr ON upp.periode_id = pr.id
            WHERE upp.id = :upp_id FOR UPDATE
        ");
        $stmtUpp->execute([':upp_id' => $uppId]);
        $upp = $stmtUpp->fetch(PDO::FETCH_ASSOC);

        if (!$upp) {
            throw new UserException('Unit pelaksana tidak ditemukan.');
        }

        if ($upp['status_periode'] !== 'dibuka') {
            throw new UserException('Periode magang untuk unit ini tidak sedang dibuka.');
        }

        // Failsafe pengecekan jam server
        if (\App\PeriodeHelper::isPeriodeExpired([
            'tanggal_selesai' => $upp['tanggal_selesai'] ?? null,
            'jam_selesai'     => $upp['jam_selesai'] ?? null
        ])) {
            \App\PeriodeHelper::closeExpiredPeriodes($pdo);
            throw new UserException('Periode pendaftaran magang telah ditutup.');
        }

        if (!empty($upp['angkatan_eligible'])) {
            $mhsData = Auth::getMahasiswa();
            $mhsAngkatan = (int)($mhsData['angkatan'] ?? 0);
            $fullAngkatan = $mhsAngkatan < 100 ? (2000 + $mhsAngkatan) : $mhsAngkatan;
            $eligibleList = array_map('trim', explode(',', $upp['angkatan_eligible']));
            if (!in_array((string)$fullAngkatan, $eligibleList, true) && !in_array((string)$mhsAngkatan, $eligibleList, true)) {
                throw new UserException("Pendaftaran periode {$upp['nama_periode']} dikhususkan untuk Angkatan " . implode(', ', $eligibleList) . ".");
            }
        }

        // Validasi pendaftaran aktif & pembatasan unit yang menolak mahasiswa
        $stmtCekReg = $pdo->prepare("
            SELECT id, status, unit_pelaksana_periode_id 
            FROM pendaftaran 
            WHERE mahasiswa_id = :mid AND periode_id = :pid
        ");
        $stmtCekReg->execute([':mid' => $mahasiswaId, ':pid' => (int)$upp['periode_id']]);
        $existingReg = $stmtCekReg->fetch(PDO::FETCH_ASSOC);

        if ($existingReg) {
            if (!in_array($existingReg['status'], ['ditolak', 'dibatalkan'], true)) {
                throw new UserException('Anda sudah memiliki pendaftaran aktif pada periode ini.');
            }
            // Mahasiswa berstatus ditolak tidak boleh memilih kembali unit yang sama yang menolaknya
            // (berbeda dengan status dibatalkan yang tetap diperbolehkan memilih unit yang sama)
            if ($existingReg['status'] === 'ditolak' && (int)$existingReg['unit_pelaksana_periode_id'] === $uppId) {
                throw new UserException('Anda telah ditolak dari unit ini. Silakan pilih unit pelaksana lain yang tersedia.');
            }
        }

        // Cek juga dari histori penolakan pada periode ini
        $stmtCekHistori = $pdo->prepare("
            SELECT 1 FROM pendaftaran_histori_penolakan 
            WHERE mahasiswa_id = :mid AND periode_id = :pid AND unit_pelaksana_periode_id = :upp_id 
            LIMIT 1
        ");
        $stmtCekHistori->execute([':mid' => $mahasiswaId, ':pid' => (int)$upp['periode_id'], ':upp_id' => $uppId]);
        if ($stmtCekHistori->fetch()) {
            throw new UserException('Anda telah ditolak dari unit ini. Silakan pilih unit pelaksana lain yang tersedia.');
        }

        // Validasi kesesuaian Program Studi (Prodi) mahasiswa
        $mhsData = Auth::getMahasiswa();
        $mhsJurusanId = (int)($mhsData['jurusan_id'] ?? 0);
        if (!$mhsJurusanId) {
            $stmtM = $pdo->prepare("SELECT jurusan_id FROM mahasiswa WHERE id = ?");
            $stmtM->execute([$mahasiswaId]);
            $mhsJurusanId = (int)$stmtM->fetchColumn();
        }

        // Cek penerimaan prodi di unit ini
        $stmtUpj = $pdo->prepare("
            SELECT kuota_total, kuota_tersisa 
            FROM unit_periode_jurusan 
            WHERE unit_pelaksana_periode_id = ? AND jurusan_id = ? 
            FOR UPDATE
        ");
        $stmtUpj->execute([$uppId, $mhsJurusanId]);
        $upjRow = $stmtUpj->fetch(PDO::FETCH_ASSOC);

        if ($isPengajuan) {
            if ((int)$upp['upp_aktif'] !== 1 || (int)$upp['kuota_total'] <= 0) {
                throw new UserException('Unit ini tidak menerima magang pada periode ini sehingga tidak dapat diajukan.');
            }

            $regSisa = 0;
            if ($upjRow) {
                $regSisa = (($upp['tipe_kuota'] ?? '') === 'breakdown')
                    ? min((int)($upjRow['kuota_tersisa'] ?? 0), (int)$upp['kuota_tersisa'])
                    : (int)$upp['kuota_tersisa'];
            }
            if ($upjRow && $regSisa > 0) {
                throw new UserException('Kuota reguler untuk Program Studi Anda masih tersedia. Silakan daftar langsung melalui tombol Pilih.');
            }

            $pengInfo = \App\PengajuanHelper::getUnitPengajuanQuota($pdo, $uppId, $mhsJurusanId, true);
            if (!$pengInfo['aktif']) {
                throw new UserException('Fitur pengajuan tambahan kuota sedang dinonaktifkan oleh admin BLKA.');
            }
            if ($pengInfo['sisa_pengajuan'] <= 0) {
                throw new UserException('Maaf, kuota pengajuan untuk unit ini sudah penuh.');
            }
        } else {
            if (!$upjRow) {
                throw new UserException('Unit magang ini tidak membuka kuota untuk Program Studi Anda.');
            }

            // Validasi kuota prodi jika mode breakdown
            if (($upp['tipe_kuota'] ?? '') === 'breakdown') {
                if ((int)($upjRow['kuota_tersisa'] ?? 0) <= 0) {
                    throw new UserException('Maaf, kuota untuk Program Studi Anda di unit ini sudah habis atau sedang direservasi orang lain.');
                }
            }

            // Validasi kuota total unit
            if ((int)$upp['kuota_tersisa'] <= 0) {
                throw new UserException('Maaf, kuota untuk unit pelaksana ini sudah habis atau sedang direservasi orang lain.');
            }

            // 3. Kurangi kuota reguler unit secara atomik (defense-in-depth kuota_tersisa > 0)
            $stmtDecUpp = $pdo->prepare("UPDATE unit_pelaksana_periode SET kuota_tersisa = kuota_tersisa - 1, updated_at = NOW() WHERE id = :upp_id AND kuota_tersisa > 0");
            $stmtDecUpp->execute([':upp_id' => $uppId]);
            if ($stmtDecUpp->rowCount() !== 1) {
                throw new UserException('Maaf, kuota untuk unit pelaksana ini sudah habis atau sedang direservasi orang lain.');
            }

            // Kurangi kuota prodi jika mode breakdown secara atomik
            if (($upp['tipe_kuota'] ?? '') === 'breakdown') {
                $stmtDecUpj = $pdo->prepare("UPDATE unit_periode_jurusan SET kuota_tersisa = kuota_tersisa - 1 WHERE unit_pelaksana_periode_id = ? AND jurusan_id = ? AND kuota_tersisa > 0");
                $stmtDecUpj->execute([$uppId, $mhsJurusanId]);
                if ($stmtDecUpj->rowCount() !== 1) {
                    throw new UserException('Maaf, kuota untuk Program Studi Anda di unit ini sudah habis atau sedang direservasi orang lain.');
                }
            }
        }

        // 4. Buat reservasi baru (baca durasi dari .env via ReservasiHelper)
        $reservationMinutes = \App\ReservasiHelper::getReservationMinutes();
        $expiredTimestamp = time() + ($reservationMinutes * 60);
        $expiredAt = date('Y-m-d H:i:s', $expiredTimestamp);

        $stmtInsert = $pdo->prepare("
            INSERT INTO reservasi (mahasiswa_id, unit_pelaksana_periode_id, jurusan_id, is_pengajuan, status, expired_at, draft_data, created_at) 
            VALUES (:mid, :upp_id, :jid, :is_pengajuan, 'ditahan', :expired_at, :draft_data, NOW())
        ");
        $stmtInsert->execute([
            ':mid'          => $mahasiswaId,
            ':upp_id'       => $uppId,
            ':jid'          => $mhsJurusanId,
            ':is_pengajuan' => $isPengajuan ? 1 : 0,
            ':expired_at'   => $expiredAt,
            ':draft_data'   => $draftJson
        ]);
        $reservasiId = (int)$pdo->lastInsertId();

        if ($draftJson !== null) {
            $stmtMhsDraft = $pdo->prepare("UPDATE mahasiswa SET draft_data = :draft_data, updated_at = NOW() WHERE id = :mid");
            $stmtMhsDraft->execute([
                ':draft_data' => $draftJson,
                ':mid'        => $mahasiswaId
            ]);
        }

        return [
            'reservasi_id'        => $reservasiId,
            'is_pengajuan'        => $isPengajuan,
            'expired_at'          => date('c', $expiredTimestamp), // Format ISO 8601 (e.g. 2026-09-01T23:25:00+07:00)
            'expired_at_ms'       => $expiredTimestamp * 1000,
            'expired_at_raw'      => $expiredAt,
            'reservation_minutes' => $reservationMinutes
        ];
    });

    echo json_encode([
        'ok' => true,
        'data' => $result
    ]);
} catch (UserException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Terjadi kesalahan sistem saat memproses reservasi.')]);
}
