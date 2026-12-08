<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Database;
use App\Auth;
use App\UserException;

$root = dirname(__DIR__, 3);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');

Auth::requireAdminApi(); // QUALITY-01: standardisasi auth guard
Auth::requireCsrfApi();  // BLOCKER-05: CSRF protection

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true);

if (empty($body['entitas_id']) || !isset($body['kuota_total'])) {
    http_response_code(400);
    echo json_encode(['error' => 'ID Entitas dan Kuota Total wajib diisi.']);
    exit;
}

$entitasId = (int)$body['entitas_id'];
$kuotaBaru = (int)$body['kuota_total'];
$tipeKuota = in_array($body['tipe_kuota'] ?? '', ['keseluruhan', 'breakdown'], true) ? $body['tipe_kuota'] : 'keseluruhan';
$aktif = isset($body['aktif']) ? (int)(bool)$body['aktif'] : 1;
$requestedPeriodeId = isset($body['periode_id']) ? (int)$body['periode_id'] : 0;
$adminId = Auth::getAdminId();

$hasProdiPayload = isset($body['prodi_ids']) && is_array($body['prodi_ids']);
$prodiIds = $hasProdiPayload
    ? array_values(array_unique(array_filter(array_map('intval', $body['prodi_ids']))))
    : [];

$prodiAllocations = (isset($body['prodi_allocations']) && is_array($body['prodi_allocations'])) ? $body['prodi_allocations'] : [];
$allocMap = [];
foreach ($prodiAllocations as $k => $v) {
    $allocMap[(int)$k] = (int)$v;
}

$hasPeminatanPayload = isset($body['peminatan_ids']) && is_array($body['peminatan_ids']);
$peminatanIds = $hasPeminatanPayload
    ? array_values(array_unique(array_filter(array_map('intval', $body['peminatan_ids']))))
    : [];

if ($kuotaBaru < 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Kuota total tidak boleh bernilai negatif.']);
    exit;
}

if ($aktif === 1 && $kuotaBaru > 0) {
    if ($hasProdiPayload && empty($prodiIds)) {
        http_response_code(400);
        echo json_encode(['error' => 'Unit aktif dengan kuota > 0 wajib memilih minimal 1 Program Studi agar dapat dipilih oleh mahasiswa.']);
        exit;
    }

    if ($hasPeminatanPayload && empty($peminatanIds)) {
        http_response_code(400);
        echo json_encode(['error' => 'Unit aktif dengan kuota > 0 wajib memilih minimal 1 Bidang Peminatan.']);
        exit;
    }
}

if ($aktif === 1 && $tipeKuota === 'breakdown') {
    if (empty($prodiIds)) {
        http_response_code(400);
        echo json_encode(['error' => 'Pada mode Kuota Terbagi per Prodi (Breakdown), silakan pilih minimal 1 Program Studi.']);
        exit;
    }

    $sumBreakdown = 0;
    foreach ($prodiIds as $jid) {
        $q = $allocMap[$jid] ?? 0;
        if ($q <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Pada mode breakdown, setiap program studi yang dipilih wajib memiliki kuota minimal 1.']);
            exit;
        }
        $sumBreakdown += $q;
    }

    if ($sumBreakdown !== $kuotaBaru) {
        http_response_code(400);
        echo json_encode(['error' => "Jumlah alokasi per prodi ($sumBreakdown) harus sama persis dengan Total Kuota ($kuotaBaru)."]);
        exit;
    }
}

try {
    $pdo = Database::getInstance();
    
    $periodeId = null;
    if ($requestedPeriodeId > 0) {
        $stmtCheck = $pdo->prepare("SELECT id FROM periode WHERE id = ?");
        $stmtCheck->execute([$requestedPeriodeId]);
        $periodeId = $stmtCheck->fetchColumn();
    }

    if (!$periodeId) {
        // Cari periode aktif (dibuka atau persiapan)
        $stmtPeriode = $pdo->query("SELECT id FROM periode WHERE status IN ('dibuka', 'persiapan') ORDER BY (status = 'dibuka') DESC, id DESC LIMIT 1");
        $periodeId = $stmtPeriode->fetchColumn();
    }

    if (!$periodeId) {
        // Fallback periode terbaru
        $stmtPeriode = $pdo->query("SELECT id FROM periode ORDER BY id DESC LIMIT 1");
        $periodeId = $stmtPeriode->fetchColumn();
    }
    
    if (!$periodeId) {
        http_response_code(400);
        echo json_encode(['error' => 'Tidak ada periode yang ditemukan. Silakan buat periode terlebih dahulu.']);
        exit;
    }

    $periodeId = (int)$periodeId;
    
    Database::transaction(function (PDO $pdo) use (
        $entitasId, $periodeId, $kuotaBaru, $tipeKuota, $aktif, $adminId, 
        $hasProdiPayload, $prodiIds, $allocMap, $hasPeminatanPayload, $peminatanIds
    ) {
        // Ambil info status periode
        $stmtPeriode = $pdo->prepare("SELECT id, nama, status FROM periode WHERE id = ?");
        $stmtPeriode->execute([$periodeId]);
        $periodeData = $stmtPeriode->fetch(PDO::FETCH_ASSOC);
        $isPeriodeDibuka = ($periodeData && $periodeData['status'] === 'dibuka');

        // Cek apakah sudah ada di unit_pelaksana_periode
        $stmtCek = $pdo->prepare("SELECT id, tipe_kuota, kuota_total, kuota_tersisa, aktif FROM unit_pelaksana_periode WHERE entitas_id = ? AND periode_id = ? FOR UPDATE");
        $stmtCek->execute([$entitasId, $periodeId]);
        $existing = $stmtCek->fetch(PDO::FETCH_ASSOC);
        
        $usedPerJurusan = [];
        $totalUsed = 0;

        if ($existing) {
            $uppId = (int)$existing['id'];
            $oldKuotaTotal = (int)$existing['kuota_total'];
            $oldTipeKuota = $existing['tipe_kuota'] ?? 'keseluruhan';
            $oldAktif = (int)$existing['aktif'];

            // ATURAN KETAT SAAT PERIODE SEDANG DIBUKA
            if ($isPeriodeDibuka) {
                // 1. Metode alokasi kuota terkunci, tidak boleh diubah
                if ($tipeKuota !== $oldTipeKuota && $oldKuotaTotal > 0) {
                    $metodeLamaText = ($oldTipeKuota === 'breakdown') ? 'Breakdown per Program Studi' : 'Kuota Gabungan (Pool)';
                    throw new UserException("Metode alokasi kuota tidak dapat diubah dari $metodeLamaText saat periode pendaftaran sedang dibuka.");
                }

                // 2. Kuota total tidak boleh dikurangi
                if ($kuotaBaru < $oldKuotaTotal) {
                    throw new UserException("Total kuota tidak dapat dikurangi saat status periode sedang dibuka (sebelumnya $oldKuotaTotal slot, kuota hanya dapat ditambah atau tetap).");
                }

                // 3. Unit yang sudah aktif membuka kuota tidak boleh dinonaktifkan
                if ($oldAktif === 1 && $oldKuotaTotal > 0 && (int)$aktif === 0) {
                    throw new UserException("Unit yang telah memiliki alokasi kuota aktif tidak dapat dinonaktifkan saat periode sedang dibuka.");
                }

                // 4. Prodi & peminatan eksisting tidak boleh dihapus saat periode dibuka; pada breakdown kuota tiap prodi tidak boleh dikurangi
                $stmtOldUpj = $pdo->prepare("
                    SELECT upj.jurusan_id, upj.kuota_total, j.nama_jurusan
                    FROM unit_periode_jurusan upj
                    LEFT JOIN jurusan j ON upj.jurusan_id = j.id
                    WHERE upj.unit_pelaksana_periode_id = ?
                ");
                $stmtOldUpj->execute([$uppId]);
                $oldUpjRows = $stmtOldUpj->fetchAll(PDO::FETCH_ASSOC);

                if ($aktif === 1 && $hasProdiPayload && !empty($oldUpjRows)) {
                    foreach ($oldUpjRows as $ou) {
                        $oldJid = (int)$ou['jurusan_id'];
                        $oldJQuota = (int)($ou['kuota_total'] ?? 0);
                        $jName = $ou['nama_jurusan'] ?: "ID $oldJid";
                        if (!in_array($oldJid, $prodiIds, true)) {
                            throw new UserException("Program studi $jName yang sudah dibuka tidak dapat dihapus saat periode pendaftaran sedang dibuka.");
                        }
                        if ($tipeKuota === 'breakdown' && $oldJQuota > 0 && ($allocMap[$oldJid] ?? 0) < $oldJQuota) {
                            throw new UserException("Alokasi kuota untuk program studi $jName tidak boleh dikurangi saat periode sedang dibuka (sebelumnya $oldJQuota slot).");
                        }
                    }
                }

                if ($aktif === 1 && $hasPeminatanPayload) {
                    $stmtOldPem = $pdo->prepare("
                        SELECT uppem.peminatan_id, pm.nama
                        FROM unit_periode_peminatan uppem
                        JOIN peminatan pm ON uppem.peminatan_id = pm.id
                        WHERE uppem.unit_pelaksana_periode_id = ? AND pm.aktif = 1
                    ");
                    $stmtOldPem->execute([$uppId]);
                    foreach ($stmtOldPem->fetchAll(PDO::FETCH_ASSOC) as $opm) {
                        $oldPid = (int)$opm['peminatan_id'];
                        if (!in_array($oldPid, $peminatanIds, true)) {
                            $pName = $opm['nama'] ?: "ID $oldPid";
                            throw new UserException("Bidang peminatan $pName yang sudah dibuka tidak dapat dihapus saat periode pendaftaran sedang dibuka.");
                        }
                    }
                }
            }

            // Tandai reservasi kadaluarsa unit ini sebelum hitung ulang kuota agar cron cleanup tidak double-add +1
            $pdo->prepare("
                UPDATE reservasi
                SET status = 'kadaluarsa'
                WHERE unit_pelaksana_periode_id = ? AND status = 'ditahan' AND expired_at <= NOW()
            ")->execute([$uppId]);

            // Cek pendaftaran dan reservasi aktif
            $stmtUsedP = $pdo->prepare("
                SELECT m.jurusan_id, COUNT(*) as jml
                FROM pendaftaran p
                JOIN mahasiswa m ON p.mahasiswa_id = m.id
                WHERE p.unit_pelaksana_periode_id = ? AND p.status NOT IN ('ditolak', 'pengajuan', 'dibatalkan')
                GROUP BY m.jurusan_id
            ");
            $stmtUsedP->execute([$uppId]);
            foreach ($stmtUsedP->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $usedPerJurusan[(int)$row['jurusan_id']] = (int)$row['jml'];
                $totalUsed += (int)$row['jml'];
            }

            $stmtUsedR = $pdo->prepare("
                SELECT IFNULL(r.jurusan_id, m.jurusan_id) as jurusan_id, COUNT(*) as jml
                FROM reservasi r
                JOIN mahasiswa m ON r.mahasiswa_id = m.id
                WHERE r.unit_pelaksana_periode_id = ? AND r.is_pengajuan = 0 AND r.status = 'ditahan' AND r.expired_at > NOW()
                GROUP BY jurusan_id
            ");
            $stmtUsedR->execute([$uppId]);
            foreach ($stmtUsedR->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $jid = (int)$row['jurusan_id'];
                $usedPerJurusan[$jid] = ($usedPerJurusan[$jid] ?? 0) + (int)$row['jml'];
                $totalUsed += (int)$row['jml'];
            }

            // Pemindahan keluar yang masih menunggu approval tetap menahan slot unit asal
            $stmtUsedPem = $pdo->prepare("
                SELECT m.jurusan_id, COUNT(*) as jml
                FROM pemindahan_peserta pp
                JOIN mahasiswa m ON pp.mahasiswa_id = m.id
                WHERE pp.unit_asal_id = ? AND pp.status_approval = 'menunggu_approval'
                GROUP BY m.jurusan_id
            ");
            $stmtUsedPem->execute([$uppId]);
            foreach ($stmtUsedPem->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $jid = (int)$row['jurusan_id'];
                $usedPerJurusan[$jid] = ($usedPerJurusan[$jid] ?? 0) + (int)$row['jml'];
                $totalUsed += (int)$row['jml'];
            }

            if ($kuotaBaru < $totalUsed) {
                throw new UserException("Total kuota tidak boleh kurang dari $totalUsed karena saat ini sudah ada $totalUsed mahasiswa yang terdaftar/mereservasi.");
            }

            if ($tipeKuota === 'breakdown') {
                foreach ($prodiIds as $jid) {
                    $used = $usedPerJurusan[$jid] ?? 0;
                    $prodiAlloc = $allocMap[$jid] ?? 0;
                    if ($prodiAlloc < $used) {
                        $stmtJn = $pdo->prepare("SELECT nama_jurusan FROM jurusan WHERE id = ?");
                        $stmtJn->execute([$jid]);
                        $jName = $stmtJn->fetchColumn() ?: "ID $jid";
                        throw new UserException("Kuota untuk $jName tidak boleh kurang dari $used karena sudah ada $used mahasiswa yang terdaftar/mereservasi.");
                    }
                }
            }

            // Update (hitung ulang kuota_tersisa dari total - terpakai agar sinkron dengan unit_periode_jurusan)
            $kuotaTersisaBaru = max(0, $kuotaBaru - $totalUsed);
            
            $stmtUpdate = $pdo->prepare("UPDATE unit_pelaksana_periode SET tipe_kuota = ?, kuota_total = ?, kuota_tersisa = ?, aktif = ?, updated_at = NOW() WHERE id = ?");
            $stmtUpdate->execute([$tipeKuota, $kuotaBaru, $kuotaTersisaBaru, $aktif, $uppId]);
            $isNew = false;
        } else {
            // Insert
            $stmtInsert = $pdo->prepare("INSERT INTO unit_pelaksana_periode (entitas_id, periode_id, tipe_kuota, kuota_total, kuota_tersisa, aktif, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())");
            $stmtInsert->execute([$entitasId, $periodeId, $tipeKuota, $kuotaBaru, $kuotaBaru, $aktif]);
            $uppId = (int)$pdo->lastInsertId();
            $isNew = true;
        }

        // Sinkronkan flag menerima_magang di master entitas saat unit dibuka aktif dengan kuota > 0
        if ($aktif === 1 && $kuotaBaru > 0) {
            $pdo->prepare("UPDATE entitas_perusahaan SET menerima_magang = 1, updated_at = NOW() WHERE id = ?")->execute([$entitasId]);
        }

        // 1. Sync Prodi (unit_periode_jurusan & master unit_jurusan)
        if ($hasProdiPayload) {
            $stmtDel = $pdo->prepare("DELETE FROM unit_periode_jurusan WHERE unit_pelaksana_periode_id = ?");
            $stmtDel->execute([$uppId]);

            if (!empty($prodiIds)) {
                $stmtIns = $pdo->prepare("INSERT INTO unit_periode_jurusan (unit_pelaksana_periode_id, jurusan_id, kuota_total, kuota_tersisa) VALUES (?, ?, ?, ?)");
                foreach ($prodiIds as $jid) {
                    $kt = ($tipeKuota === 'breakdown') ? ($allocMap[$jid] ?? 0) : null;
                    $used = $usedPerJurusan[$jid] ?? 0;
                    $ks = ($tipeKuota === 'breakdown') ? max(0, ($allocMap[$jid] ?? 0) - $used) : null;
                    $stmtIns->execute([$uppId, $jid, $kt, $ks]);
                }
            }

            // Sync Master unit_jurusan
            $stmtDelMasterJur = $pdo->prepare("DELETE FROM unit_jurusan WHERE entitas_id = ?");
            $stmtDelMasterJur->execute([$entitasId]);

            if (!empty($prodiIds)) {
                $stmtInsMasterJur = $pdo->prepare("INSERT INTO unit_jurusan (entitas_id, jurusan_id) VALUES (?, ?)");
                foreach ($prodiIds as $jid) {
                    $stmtInsMasterJur->execute([$entitasId, $jid]);
                }
            }
        } elseif ($isNew) {
            // Jika row baru dan payload prodi tidak dikirim, copy default dari master unit_jurusan
            $stmtCopyJur = $pdo->prepare("
                INSERT IGNORE INTO unit_periode_jurusan (unit_pelaksana_periode_id, jurusan_id)
                SELECT ?, jurusan_id FROM unit_jurusan WHERE entitas_id = ?
            ");
            $stmtCopyJur->execute([$uppId, $entitasId]);
        }

        // 2. Sync Peminatan (unit_periode_peminatan & master unit_peminatan)
        if ($hasPeminatanPayload) {
            $stmtDel = $pdo->prepare("DELETE FROM unit_periode_peminatan WHERE unit_pelaksana_periode_id = ?");
            $stmtDel->execute([$uppId]);

            if (!empty($peminatanIds)) {
                $stmtIns = $pdo->prepare("INSERT INTO unit_periode_peminatan (unit_pelaksana_periode_id, peminatan_id) VALUES (?, ?)");
                foreach ($peminatanIds as $pid) {
                    $stmtIns->execute([$uppId, $pid]);
                }
            }

            // Sync Master unit_peminatan
            $stmtDelMasterPem = $pdo->prepare("DELETE FROM unit_peminatan WHERE entitas_id = ?");
            $stmtDelMasterPem->execute([$entitasId]);

            if (!empty($peminatanIds)) {
                $stmtInsMasterPem = $pdo->prepare("INSERT INTO unit_peminatan (entitas_id, peminatan_id) VALUES (?, ?)");
                foreach ($peminatanIds as $pid) {
                    $stmtInsMasterPem->execute([$entitasId, $pid]);
                }
            }
        } elseif ($isNew) {
            // Jika row baru dan payload peminatan tidak dikirim, copy default dari master unit_peminatan
            $stmtCopyPem = $pdo->prepare("
                INSERT IGNORE INTO unit_periode_peminatan (unit_pelaksana_periode_id, peminatan_id)
                SELECT ?, peminatan_id FROM unit_peminatan WHERE entitas_id = ?
            ");
            $stmtCopyPem->execute([$uppId, $entitasId]);
        }
        
        // Log Aktivitas
        $stmtLog = $pdo->prepare("INSERT INTO log_aktivitas (admin_id, aksi, entitas_tipe, entitas_id, detail_json, ip_address) VALUES (?, 'ubah_kuota_unit', 'unit_pelaksana_periode', ?, ?, '127.0.0.1')");
        $stmtLog->execute([
            $adminId, 
            $uppId, 
            json_encode([
                'kuota_baru' => $kuotaBaru, 
                'tipe_kuota' => $tipeKuota,
                'prodi_allocations' => $allocMap,
                'aktif' => $aktif, 
                'periode_id' => $periodeId,
                'prodi_ids' => $prodiIds,
                'peminatan_ids' => $peminatanIds
            ])
        ]);
    });
    
    echo json_encode([
        'ok' => true,
        'message' => 'Kuota berhasil diperbarui.'
    ]);
} catch (UserException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal memperbarui kuota unit.')]);
}

