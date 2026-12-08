<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Database;
use App\Auth;

$root = dirname(__DIR__, 3);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');

Auth::requirePerusahaanApi();
Auth::requireCsrfApi();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true) ?? [];

$periodeId = (int)($input['periode_id'] ?? 0);
$menerimaMagang = !empty($input['menerima_magang']);
$tipeKuota = in_array(($input['tipe_kuota'] ?? ''), ['keseluruhan', 'breakdown'], true) ? $input['tipe_kuota'] : 'keseluruhan';
$kuotaTotal = max(0, (int)($input['kuota_total'] ?? 0));
$jurusanIds = array_values(array_unique(array_filter(array_map('intval', (array)($input['jurusan_ids'] ?? [])))));
$peminatanIds = array_values(array_unique(array_filter(array_map('intval', (array)($input['peminatan_ids'] ?? [])))));

$rawAllocations = $input['jurusan_allocations'] ?? [];
$allocMap = [];
if (is_array($rawAllocations)) {
    foreach ($rawAllocations as $k => $v) {
        if (is_array($v) && isset($v['jurusan_id'], $v['kuota'])) {
            $allocMap[(int)$v['jurusan_id']] = max(0, (int)$v['kuota']);
        } elseif (is_numeric($k)) {
            $allocMap[(int)$k] = max(0, (int)$v);
        }
    }
}

if ($periodeId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Periode magang wajib dipilih.']);
    exit;
}

$pdo = Database::getInstance();
$entitasId = Auth::getPerusahaanEntitasId();
$admin = Auth::getAdmin();

if (!$entitasId) {
    http_response_code(400);
    echo json_encode(['error' => 'Entitas unit tidak terhubung ke akun ini.']);
    exit;
}

try {
    // 1. Cek status periode
    $stmtP = $pdo->prepare("SELECT id, nama, status FROM periode WHERE id = ? LIMIT 1");
    $stmtP->execute([$periodeId]);
    $periode = $stmtP->fetch(PDO::FETCH_ASSOC);

    if (!$periode) {
        http_response_code(404);
        echo json_encode(['error' => 'Periode magang tidak ditemukan.']);
        exit;
    }

    $isSuperAdmin = ($admin && ($admin['role'] === 'super_admin' || $admin['role'] === 'superadmin'));

    // Jika bukan Super Admin, hanya boleh edit di status persiapan, draft, atau dibuka (hanya boleh tambah kuota saat dibuka)
    if (!$isSuperAdmin && !in_array($periode['status'], ['persiapan', 'draft', 'dibuka'], true)) {
        http_response_code(403);
        echo json_encode(['error' => "Pengaturan kuota periode '{$periode['nama']}' sudah dikunci karena status periode saat ini adalah '" . strtoupper($periode['status']) . "'. Hubungi Super Admin BLKA jika butuh penyesuaian."]);
        exit;
    }

    if ($menerimaMagang && $kuotaTotal <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'Jika menerima magang, jumlah kuota total minimal harus 1 mahasiswa.']);
        exit;
    }

    if ($menerimaMagang && empty($jurusanIds)) {
        http_response_code(400);
        echo json_encode(['error' => 'Silakan pilih minimal 1 Program Studi yang diterima di unit Anda.']);
        exit;
    }

    if ($menerimaMagang && empty($peminatanIds)) {
        http_response_code(400);
        echo json_encode(['error' => 'Silakan pilih minimal 1 Bidang Peminatan / Penempatan yang dibuka di unit Anda.']);
        exit;
    }

    // Validasi mode breakdown
    if ($menerimaMagang && $tipeKuota === 'breakdown') {
        $sumBreakdown = 0;
        foreach ($jurusanIds as $jid) {
            $q = $allocMap[$jid] ?? 0;
            if ($q <= 0) {
                http_response_code(400);
                echo json_encode(['error' => 'Pada mode Kuota Terbagi per Prodi (Breakdown), setiap program studi yang dipilih wajib memiliki jatah minimal 1 mahasiswa.']);
                exit;
            }
            $sumBreakdown += $q;
        }

        if ($sumBreakdown !== $kuotaTotal) {
            http_response_code(400);
            echo json_encode(['error' => "Jumlah total alokasi per prodi ($sumBreakdown) harus sama persis dengan Total Kuota yang disediakan ($kuotaTotal)."]);
            exit;
        }
    }

    // Cek entitas eksisting UPP
    // Mulai transaksi + kunci baris kuota unit SEBELUM membaca kuota_tersisa, agar reservasi mahasiswa
    // yang masuk bersamaan tidak tertimpa (lost update) oleh perhitungan kuota_tersisa basi.
    $pdo->beginTransaction();
    register_shutdown_function(static function () use ($pdo): void {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    });

    $stmtUppCheck = $pdo->prepare("SELECT id, tipe_kuota, kuota_total, kuota_tersisa, aktif FROM unit_pelaksana_periode WHERE entitas_id = :eid AND periode_id = :pid LIMIT 1 FOR UPDATE");
    $stmtUppCheck->execute([':eid' => $entitasId, ':pid' => $periodeId]);
    $existingUpp = $stmtUppCheck->fetch(PDO::FETCH_ASSOC);
    $uppId = $existingUpp ? (int)$existingUpp['id'] : 0;

    $isPeriodeDibuka = ($periode['status'] === 'dibuka');
    if ($existingUpp && $isPeriodeDibuka) {
        $oldTotal = (int)$existingUpp['kuota_total'];
        $oldTipeKuota = $existingUpp['tipe_kuota'] ?? 'keseluruhan';
        $oldAktif = (int)$existingUpp['aktif'];

        // 1. Metode alokasi kuota terkunci
        if ($tipeKuota !== $oldTipeKuota && $oldTotal > 0) {
            $metodeLamaText = ($oldTipeKuota === 'breakdown') ? 'Breakdown per Program Studi' : 'Kuota Gabungan (Pool)';
            http_response_code(400);
            echo json_encode(['error' => "Metode alokasi kuota tidak dapat diubah dari $metodeLamaText saat periode pendaftaran sedang dibuka."]);
            exit;
        }

        // 2. Kuota total tidak boleh dikurangi
        if ($menerimaMagang && $kuotaTotal < $oldTotal) {
            http_response_code(400);
            echo json_encode(['error' => "Total kuota tidak dapat dikurangi saat status periode sedang dibuka (sebelumnya $oldTotal slot, kuota hanya dapat ditambah atau tetap)."]);
            exit;
        }

        // 3. Unit yang sudah aktif membuka kuota tidak boleh dinonaktifkan
        if ($oldAktif === 1 && $oldTotal > 0 && !$menerimaMagang) {
            http_response_code(400);
            echo json_encode(['error' => "Unit yang telah memiliki alokasi kuota aktif tidak dapat dinonaktifkan saat periode sedang dibuka."]);
            exit;
        }

        // 4. Program studi yang sudah ditetapkan pada status Persiapan TIDAK BOLEH dihapus saat periode dibuka
        $stmtOldUpj = $pdo->prepare("
            SELECT upj.jurusan_id, upj.kuota_total, j.nama_jurusan, j.jenjang 
            FROM unit_periode_jurusan upj
            JOIN jurusan j ON upj.jurusan_id = j.id
            WHERE upj.unit_pelaksana_periode_id = ?
        ");
        $stmtOldUpj->execute([$uppId]);
        $oldProdiRows = $stmtOldUpj->fetchAll(PDO::FETCH_ASSOC);

        if ($menerimaMagang && !empty($oldProdiRows)) {
            $deletedProdiNames = [];
            foreach ($oldProdiRows as $op) {
                $oldJid = (int)$op['jurusan_id'];
                if (!in_array($oldJid, $jurusanIds, true)) {
                    $prefix = $op['jenjang'] ? "{$op['jenjang']} - " : '';
                    $deletedProdiNames[] = $prefix . $op['nama_jurusan'];
                }
            }

            if (!empty($deletedProdiNames)) {
                $deletedStr = implode(', ', $deletedProdiNames);
                http_response_code(400);
                echo json_encode([
                    'error' => "Program studi ($deletedStr) yang sudah ditetapkan pada status Persiapan tidak dapat dihapus saat status periode DIBUKA. Anda hanya dapat menambah program studi baru atau menambah kuota."
                ]);
                exit;
            }
        }

        // 5. Bidang peminatan yang sudah ditetapkan pada status Persiapan TIDAK BOLEH dihapus saat periode dibuka
        $stmtOldUppem = $pdo->prepare("
            SELECT uppem.peminatan_id, p.nama AS nama_peminatan
            FROM unit_periode_peminatan uppem
            JOIN peminatan p ON uppem.peminatan_id = p.id
            WHERE uppem.unit_pelaksana_periode_id = ? AND p.aktif = 1
        ");
        $stmtOldUppem->execute([$uppId]);
        $oldPemRows = $stmtOldUppem->fetchAll(PDO::FETCH_ASSOC);

        if ($menerimaMagang && !empty($oldPemRows)) {
            $deletedPemNames = [];
            foreach ($oldPemRows as $opm) {
                $oldPemId = (int)$opm['peminatan_id'];
                if (!in_array($oldPemId, $peminatanIds, true)) {
                    $deletedPemNames[] = $opm['nama_peminatan'];
                }
            }

            if (!empty($deletedPemNames)) {
                $deletedPemStr = implode(', ', $deletedPemNames);
                http_response_code(400);
                echo json_encode([
                    'error' => "Bidang peminatan ($deletedPemStr) yang sudah ditetapkan pada status Persiapan tidak dapat dihapus saat status periode DIBUKA. Anda hanya dapat menambah bidang peminatan baru."
                ]);
                exit;
            }
        }

        // 6. Jika mode breakdown, kuota tiap prodi tidak boleh dikurangi dari alokasi sebelumnya
        if ($menerimaMagang && $tipeKuota === 'breakdown') {
            foreach ($oldProdiRows as $op) {
                $oldJid = (int)$op['jurusan_id'];
                $oldJQuota = (int)($op['kuota_total'] ?? 0);
                if ($oldJQuota > 0) {
                    $newJQuota = $allocMap[$oldJid] ?? 0;
                    if ($newJQuota < $oldJQuota) {
                        $jName = ($op['jenjang'] ? "{$op['jenjang']} - " : '') . $op['nama_jurusan'];
                        http_response_code(400);
                        echo json_encode([
                            'error' => "Alokasi kuota untuk program studi $jName tidak boleh dikurangi saat periode sedang dibuka (sebelumnya $oldJQuota slot, kuota hanya dapat ditambah atau tetap)."
                        ]);
                        exit;
                    }
                }
            }
        }
    }

    // Periksa mahasiswa terdaftar / reservasi jika UPP sudah ada
    $usedPerJurusan = [];
    $totalUsed = 0;
    if ($uppId > 0) {
        // Tandai reservasi kadaluarsa unit ini lebih dulu agar cron cleanup tidak double-add +1
        $pdo->prepare("
            UPDATE reservasi
            SET status = 'kadaluarsa'
            WHERE unit_pelaksana_periode_id = ? AND status = 'ditahan' AND expired_at <= NOW()
        ")->execute([$uppId]);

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

        if ($menerimaMagang && $kuotaTotal < $totalUsed) {
            http_response_code(400);
            echo json_encode(['error' => "Total kuota tidak boleh kurang dari $totalUsed karena saat ini sudah ada $totalUsed mahasiswa yang terdaftar/mereservasi."]);
            exit;
        }

        if ($menerimaMagang && $tipeKuota === 'breakdown') {
            foreach ($jurusanIds as $jid) {
                $used = $usedPerJurusan[$jid] ?? 0;
                $prodiAlloc = $allocMap[$jid] ?? 0;
                if ($prodiAlloc < $used) {
                    $stmtJn = $pdo->prepare("SELECT nama_jurusan FROM jurusan WHERE id = ?");
                    $stmtJn->execute([$jid]);
                    $jName = $stmtJn->fetchColumn() ?: "ID $jid";
                    http_response_code(400);
                    echo json_encode(['error' => "Kuota untuk $jName tidak boleh kurang dari $used karena sudah ada $used mahasiswa yang terdaftar/mereservasi."]);
                    exit;
                }
            }
        }
    }

    // (transaksi sudah dimulai di atas bersamaan dengan penguncian baris unit)

    // 2. Update master entitas_perusahaan
    $stmtUpdE = $pdo->prepare("UPDATE entitas_perusahaan SET menerima_magang = :m, updated_at = NOW() WHERE id = :eid");
    $stmtUpdE->execute([':m' => $menerimaMagang ? 1 : 0, ':eid' => $entitasId]);

    // 3. Upsert tabel unit_pelaksana_periode
    if ($existingUpp) {
        $newTersisa = max(0, $kuotaTotal - $totalUsed);

        $stmtUppUpd = $pdo->prepare("
            UPDATE unit_pelaksana_periode 
            SET tipe_kuota = :tk, kuota_total = :kt, kuota_tersisa = :ks, aktif = :aktif, updated_at = NOW()
            WHERE id = :id
        ");
        $stmtUppUpd->execute([
            ':tk'    => $tipeKuota,
            ':kt'    => $kuotaTotal,
            ':ks'    => $newTersisa,
            ':aktif' => $menerimaMagang ? 1 : 0,
            ':id'    => $uppId,
        ]);
    } else {
        $stmtUppIns = $pdo->prepare("
            INSERT INTO unit_pelaksana_periode (entitas_id, periode_id, tipe_kuota, kuota_total, kuota_tersisa, aktif, created_at, updated_at)
            VALUES (:eid, :pid, :tk, :kt, :ks, :aktif, NOW(), NOW())
        ");
        $stmtUppIns->execute([
            ':eid'   => $entitasId,
            ':pid'   => $periodeId,
            ':tk'    => $tipeKuota,
            ':kt'    => $kuotaTotal,
            ':ks'    => $kuotaTotal,
            ':aktif' => $menerimaMagang ? 1 : 0,
        ]);
        $uppId = (int)$pdo->lastInsertId();
    }

    // 4. Sinkronisasi Program Studi (unit_periode_jurusan)
    $stmtDelJ = $pdo->prepare("DELETE FROM unit_periode_jurusan WHERE unit_pelaksana_periode_id = ?");
    $stmtDelJ->execute([$uppId]);

    if ($menerimaMagang && !empty($jurusanIds)) {
        $stmtInsJ = $pdo->prepare("
            INSERT INTO unit_periode_jurusan (unit_pelaksana_periode_id, jurusan_id, kuota_total, kuota_tersisa)
            VALUES (:upp_id, :jid, :kt, :ks)
        ");
        foreach ($jurusanIds as $jid) {
            $kt = ($tipeKuota === 'breakdown') ? ($allocMap[$jid] ?? 0) : null;
            $used = $usedPerJurusan[$jid] ?? 0;
            $ks = ($tipeKuota === 'breakdown') ? max(0, ($allocMap[$jid] ?? 0) - $used) : null;
            $stmtInsJ->execute([
                ':upp_id' => $uppId,
                ':jid'    => $jid,
                ':kt'     => $kt,
                ':ks'     => $ks,
            ]);
        }
    }

    // 5. Sinkronisasi Peminatan (unit_periode_peminatan)
    $stmtDelPem = $pdo->prepare("DELETE FROM unit_periode_peminatan WHERE unit_pelaksana_periode_id = ?");
    $stmtDelPem->execute([$uppId]);

    if ($menerimaMagang && !empty($peminatanIds)) {
        $stmtInsPem = $pdo->prepare("INSERT INTO unit_periode_peminatan (unit_pelaksana_periode_id, peminatan_id) VALUES (:upp_id, :pid)");
        foreach ($peminatanIds as $pid) {
            $stmtInsPem->execute([':upp_id' => $uppId, ':pid' => $pid]);
        }
    }

    $pdo->commit();

    echo json_encode([
        'ok'      => true,
        'message' => 'Pengaturan kuota, program studi, dan peminatan periode berhasil disimpan.',
        'upp_id'  => $uppId,
    ]);

} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal menyimpan pengaturan kuota.')]);
}
