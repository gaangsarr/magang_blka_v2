<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Database;
use App\Auth;

$root = dirname(__DIR__, 2);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
Auth::requireMahasiswaApi();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON']);
    exit;
}

$lat = isset($body['lat']) ? (float)$body['lat'] : null;
$lng = isset($body['lng']) ? (float)$body['lng'] : null;
$periodeId = isset($body['periode_id']) ? (int)$body['periode_id'] : null;
$peminatanIds = isset($body['peminatan_ids']) && is_array($body['peminatan_ids']) ? array_map('intval', $body['peminatan_ids']) : [];
$page = isset($body['page']) ? max(1, (int)$body['page']) : 1;
$search = isset($body['search']) ? trim((string)$body['search']) : '';
$wilayahId = isset($body['wilayah_id']) && $body['wilayah_id'] !== '' ? (int)$body['wilayah_id'] : 0;
$includeWilayah = !empty($body['include_wilayah']);
$limit = 10;
$offset = ($page - 1) * $limit;

if ($lat === null || $lng === null || !$periodeId) {
    http_response_code(400);
    echo json_encode(['error' => 'Parameter lat, lng, dan periode_id wajib diisi.']);
    exit;
}

try {
    $pdo = Database::getInstance();
    
    // Auto-cleanup reservasi kadaluarsa agar kuota yang ditampilkan selalu fresh & akurat
    \App\ReservasiHelper::cleanupExpired($pdo);
    
    // Validasi periode aktif & angkatan eligible
    $stmtP = $pdo->prepare("SELECT angkatan_eligible, nama, status FROM periode WHERE id = :pid");
    $stmtP->execute([':pid' => $periodeId]);
    $periodeData = $stmtP->fetch(PDO::FETCH_ASSOC);
    if (!$periodeData || $periodeData['status'] !== 'dibuka') {
        http_response_code(400);
        echo json_encode(['error' => 'Periode magang ini tidak sedang dibuka.']);
        exit;
    }
    
    $mhsData = Auth::getMahasiswa();
    $mhsId = Auth::getMahasiswaId();
    $mhsJurusanId = (int)($mhsData['jurusan_id'] ?? 0);
    if (!$mhsJurusanId && $mhsId) {
        $stmtM = $pdo->prepare("SELECT jurusan_id FROM mahasiswa WHERE id = ?");
        $stmtM->execute([$mhsId]);
        $mhsJurusanId = (int)$stmtM->fetchColumn();
    }

    if (!empty($periodeData['angkatan_eligible'])) {
        $mhsAngkatan = (int)($mhsData['angkatan'] ?? 0);
        $fullAngkatan = $mhsAngkatan < 100 ? (2000 + $mhsAngkatan) : $mhsAngkatan;
        $eligibleList = array_map('trim', explode(',', $periodeData['angkatan_eligible']));
        if (!in_array((string)$fullAngkatan, $eligibleList, true) && !in_array((string)$mhsAngkatan, $eligibleList, true)) {
            http_response_code(403);
            echo json_encode(['error' => "Pendaftaran periode {$periodeData['nama']} dikhususkan untuk Angkatan " . implode(', ', $eligibleList) . "."]);
            exit;
        }
    }

    // Pengaturan fitur pengajuan tambahan kuota
    $pengajuanCfg = \App\PengajuanHelper::getSettings($pdo);
    $pengajuanAktifInt = $pengajuanCfg['aktif'] ? 1 : 0;
    $pengajuanPersen = (int)$pengajuanCfg['persen'];

    // Kumpulkan semua unit yang pernah menolak mahasiswa ini pada periode aktif
    $rejectedUppIds = [];
    if ($mhsId) {
        $stmtRej = $pdo->prepare("
            SELECT unit_pelaksana_periode_id FROM pendaftaran
            WHERE mahasiswa_id = ? AND periode_id = ? AND status = 'ditolak'
            UNION
            SELECT unit_pelaksana_periode_id FROM pendaftaran_histori_penolakan
            WHERE mahasiswa_id = ? AND periode_id = ?
        ");
        $stmtRej->execute([$mhsId, $periodeId, $mhsId, $periodeId]);
        $rejectedUppIds = array_map('intval', $stmtRej->fetchAll(PDO::FETCH_COLUMN));
    }

    // Siapkan klausa IN untuk peminatan
    $inClause = '0';
    if (!empty($peminatanIds)) {
        $inClause = implode(',', $peminatanIds);
    }

    // Search filter
    $searchWhere = '';
    $queryParams = [
        ':lat1'          => $lat,
        ':lat2'          => $lat,
        ':lng'           => $lng,
        ':periode_id'    => $periodeId,
        ':mhs_jurusan_id'=> $mhsJurusanId,
        ':mhs_jur_p1'    => $mhsJurusanId,
        ':mhs_jur_p2'    => $mhsJurusanId,
        ':mhs_jur_r1'    => $mhsJurusanId,
        ':peng_aktif'    => $pengajuanAktifInt,
        ':peng_persen1'  => $pengajuanPersen,
        ':peng_persen2'  => $pengajuanPersen,
    ];
    $countParams = [];

    if ($search !== '') {
        $searchWhere .= ' AND (e.nama LIKE :s1 OR e.singkatan LIKE :s2 OR e.alamat LIKE :s3 OR parent.nama LIKE :s4)';
        $searchVal = "%{$search}%";
        $queryParams[':s1'] = $searchVal;
        $queryParams[':s2'] = $searchVal;
        $queryParams[':s3'] = $searchVal;
        $queryParams[':s4'] = $searchVal;
        $countParams[':s1'] = $searchVal;
        $countParams[':s2'] = $searchVal;
        $countParams[':s3'] = $searchVal;
        $countParams[':s4'] = $searchVal;
    }

    if ($wilayahId > 0) {
        $searchWhere .= ' AND (e.id = :w1 OR e.parent_id = :w2 OR parent.parent_id = :w3 OR parent2.parent_id = :w4)';
        $queryParams[':w1'] = $wilayahId;
        $queryParams[':w2'] = $wilayahId;
        $queryParams[':w3'] = $wilayahId;
        $queryParams[':w4'] = $wilayahId;
        $countParams[':w1'] = $wilayahId;
        $countParams[':w2'] = $wilayahId;
        $countParams[':w3'] = $wilayahId;
        $countParams[':w4'] = $wilayahId;
    }

    // 1. Hitung total item untuk pagination
    $countSql = "
        SELECT COUNT(*) AS total
        FROM entitas_perusahaan e
        LEFT JOIN entitas_perusahaan parent ON e.parent_id = parent.id
        LEFT JOIN entitas_perusahaan parent2 ON parent.parent_id = parent2.id
        WHERE e.aktif = 1 {$searchWhere}
    ";
    $stmtCount = $pdo->prepare($countSql);
    $stmtCount->execute($countParams);
    $totalItems = (int)$stmtCount->fetchColumn();
    $totalPages = max(1, (int)ceil($totalItems / $limit));

    // 2. Query data halaman saat ini (4-tier sort: tersedia -> bisa_pengajuan -> penuh -> tidak_menerima)
    $sql = "
        SELECT
            e.id AS entitas_id,
            e.tipe,
            e.nama AS nama_unit,
            e.singkatan,
            e.alamat,
            e.latitude,
            e.longitude,
            parent.nama AS nama_parent,

            upp.id AS upp_id,
            upp.tipe_kuota,
            upp.kuota_tersisa,
            upp.kuota_total,
            upp.aktif AS upp_aktif,

            upj.jurusan_id    AS upj_jurusan_id,
            upj.kuota_tersisa AS kuota_prodi_tersisa,
            upj.kuota_total   AS kuota_prodi_total,

            COALESCE(pp.used_all, 0)   AS peng_used_all,
            COALESCE(pp.acc_all, 0)    AS peng_acc_all,
            COALESCE(pp.used_prodi, 0) AS peng_used_prodi,
            COALESCE(pp.acc_prodi, 0)  AS peng_acc_prodi,
            COALESCE(rp.res_all, 0)    AS peng_res_all,
            COALESCE(rp.res_prodi, 0)  AS peng_res_prodi,

            CASE WHEN e.latitude IS NOT NULL AND e.longitude IS NOT NULL THEN
                6371 * ACOS(LEAST(1.0, GREATEST(-1.0,
                    COS(RADIANS(:lat1)) * COS(RADIANS(e.latitude)) *
                    COS(RADIANS(e.longitude) - RADIANS(:lng)) +
                    SIN(RADIANS(:lat2)) * SIN(RADIANS(e.latitude))
                )))
            ELSE NULL END AS jarak,

            CASE WHEN upp.id IS NOT NULL THEN
                CASE
                    WHEN EXISTS (SELECT 1 FROM unit_periode_peminatan uppem
                                 WHERE uppem.unit_pelaksana_periode_id = upp.id)
                    THEN (SELECT COUNT(*) FROM unit_periode_peminatan uppem2
                          WHERE uppem2.unit_pelaksana_periode_id = upp.id
                          AND uppem2.peminatan_id IN ({$inClause}))
                    ELSE (SELECT COUNT(*) FROM unit_peminatan up
                          WHERE up.entitas_id = e.id
                          AND up.peminatan_id IN ({$inClause}))
                END
            ELSE 0 END AS kecocokan,

            CASE
                WHEN upp.id IS NOT NULL
                     AND upp.aktif = 1
                     AND e.aktif = 1
                     AND upp.kuota_total > 0
                     AND upj.jurusan_id IS NOT NULL
                     AND (
                         CASE WHEN upp.tipe_kuota = 'breakdown'
                              THEN LEAST(IFNULL(upj.kuota_tersisa, 0), upp.kuota_tersisa)
                              ELSE upp.kuota_tersisa
                         END
                     ) > 0
                THEN 1
                ELSE 0
            END AS can_select,

            CASE
                WHEN upp.id IS NOT NULL
                     AND upp.aktif = 1
                     AND e.aktif = 1
                     AND upp.kuota_total > 0
                     AND upj.jurusan_id IS NOT NULL
                     AND (
                         CASE WHEN upp.tipe_kuota = 'breakdown'
                              THEN LEAST(IFNULL(upj.kuota_tersisa, 0), upp.kuota_tersisa)
                              ELSE upp.kuota_tersisa
                         END
                     ) > 0
                THEN 1
                WHEN :peng_aktif = 1
                     AND upp.id IS NOT NULL
                     AND upp.aktif = 1
                     AND e.aktif = 1
                     AND upp.kuota_total > 0
                     AND (
                         GREATEST(1, FLOOR(GREATEST(0, upp.kuota_total - COALESCE(pp.acc_all, 0)) * :peng_persen1 / 100))
                         - (COALESCE(pp.used_all, 0) + COALESCE(rp.res_all, 0))
                     ) > 0
                     AND (
                         upp.tipe_kuota != 'breakdown'
                         OR upj.jurusan_id IS NULL
                         OR (
                             GREATEST(1, FLOOR(GREATEST(0, IFNULL(upj.kuota_total, 0) - COALESCE(pp.acc_prodi, 0)) * :peng_persen2 / 100))
                             - (COALESCE(pp.used_prodi, 0) + COALESCE(rp.res_prodi, 0))
                         ) > 0
                     )
                THEN 2
                WHEN upp.id IS NOT NULL AND upp.aktif = 1 AND upp.kuota_total > 0
                THEN 3
                ELSE 4
            END AS sort_tier

        FROM entitas_perusahaan e
        LEFT JOIN entitas_perusahaan parent ON e.parent_id = parent.id
        LEFT JOIN entitas_perusahaan parent2 ON parent.parent_id = parent2.id
        LEFT JOIN unit_pelaksana_periode upp
            ON upp.entitas_id = e.id AND upp.periode_id = :periode_id
        LEFT JOIN unit_periode_jurusan upj
            ON upj.unit_pelaksana_periode_id = upp.id
            AND upj.jurusan_id = :mhs_jurusan_id
        LEFT JOIN (
            SELECT
                p.unit_pelaksana_periode_id AS upp_id,
                COUNT(*) AS used_all,
                SUM(CASE WHEN p.status != 'pengajuan' THEN 1 ELSE 0 END) AS acc_all,
                SUM(CASE WHEN m.jurusan_id = :mhs_jur_p1 THEN 1 ELSE 0 END) AS used_prodi,
                SUM(CASE WHEN m.jurusan_id = :mhs_jur_p2 AND p.status != 'pengajuan' THEN 1 ELSE 0 END) AS acc_prodi
            FROM pendaftaran p
            JOIN mahasiswa m ON p.mahasiswa_id = m.id
            WHERE p.is_pengajuan = 1 AND p.status != 'ditolak'
            GROUP BY p.unit_pelaksana_periode_id
        ) pp ON pp.upp_id = upp.id
        LEFT JOIN (
            SELECT
                r.unit_pelaksana_periode_id AS upp_id,
                COUNT(*) AS res_all,
                SUM(CASE WHEN IFNULL(r.jurusan_id, m.jurusan_id) = :mhs_jur_r1 THEN 1 ELSE 0 END) AS res_prodi
            FROM reservasi r
            LEFT JOIN mahasiswa m ON r.mahasiswa_id = m.id
            WHERE r.is_pengajuan = 1 AND r.status = 'ditahan' AND r.expired_at > NOW()
            GROUP BY r.unit_pelaksana_periode_id
        ) rp ON rp.upp_id = upp.id

        WHERE e.aktif = 1 {$searchWhere}

        ORDER BY
            sort_tier ASC,
            (CASE WHEN e.latitude IS NOT NULL AND e.longitude IS NOT NULL THEN 0 ELSE 1 END) ASC,
            jarak ASC,
            kecocokan DESC,
            (CASE WHEN upp.tipe_kuota = 'breakdown'
                  THEN LEAST(IFNULL(upj.kuota_tersisa,0), IFNULL(upp.kuota_tersisa,0))
                  ELSE IFNULL(upp.kuota_tersisa,0) END) DESC,
            e.nama ASC

        LIMIT " . (int)$limit . " OFFSET " . (int)$offset . "
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($queryParams);
    $units = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($units as &$u) {
        $uppIdInt = !empty($u['upp_id']) ? (int)$u['upp_id'] : 0;
        $isRejectedBefore = ($uppIdInt > 0 && in_array($uppIdInt, $rejectedUppIds, true));
        $unitMenerima = ($uppIdInt > 0 && (int)($u['upp_aktif'] ?? 0) === 1 && (int)($u['kuota_total'] ?? 0) > 0);
        $canSelect = (((int)($u['can_select'] ?? 0)) === 1) && !$isRejectedBefore;

        $u['kuota_tersisa'] = (int)($u['kuota_tersisa'] ?? 0);
        $u['kuota_total']   = (int)($u['kuota_total'] ?? 0);
        $u['tipe_kuota']    = $u['tipe_kuota'] ?? 'keseluruhan';

        $prodiSisa  = $u['kuota_prodi_tersisa'] !== null ? (int)$u['kuota_prodi_tersisa'] : null;
        $prodiTotal = $u['kuota_prodi_total'] !== null ? (int)$u['kuota_prodi_total'] : null;
        $hasProdi   = !empty($u['upj_jurusan_id']);

        if ($hasProdi) {
            $totalEfektif = ($u['tipe_kuota'] === 'breakdown' && $prodiTotal !== null) ? $prodiTotal : $u['kuota_total'];
            $sisaEfektif  = ($u['tipe_kuota'] === 'breakdown' && $prodiSisa !== null)
                ? max(0, min($prodiSisa, $u['kuota_tersisa']))
                : max(0, $u['kuota_tersisa']);
        } else {
            $totalEfektif = $u['kuota_total'];
            $sisaEfektif  = 0;
        }

        // Hitung kuota pengajuan 50% berbasis kuota asli
        $maxPengajuan = 0;
        $sisaPengajuan = 0;
        if ($unitMenerima && $pengajuanCfg['aktif']) {
            $kuotaAsliUnit = max(0, $u['kuota_total'] - (int)$u['peng_acc_all']);
            $maxUnit = \App\PengajuanHelper::computeMaxPengajuan($kuotaAsliUnit, $pengajuanPersen);
            $usedUnit = (int)$u['peng_used_all'] + (int)$u['peng_res_all'];
            $sisaUnit = max(0, $maxUnit - $usedUnit);

            if ($u['tipe_kuota'] === 'breakdown' && $hasProdi) {
                $kuotaAsliProdi = max(0, ($prodiTotal ?? 0) - (int)$u['peng_acc_prodi']);
                $maxProdi = \App\PengajuanHelper::computeMaxPengajuan($kuotaAsliProdi, $pengajuanPersen);
                $usedProdi = (int)$u['peng_used_prodi'] + (int)$u['peng_res_prodi'];
                $sisaProdi = max(0, $maxProdi - $usedProdi);
                $maxPengajuan = min($maxProdi, $maxUnit);
                $sisaPengajuan = min($sisaProdi, $sisaUnit);
            } else {
                $maxPengajuan = $maxUnit;
                $sisaPengajuan = $sisaUnit;
            }
        }

        $canPengajuan = (!$canSelect && !$isRejectedBefore && $unitMenerima && $pengajuanCfg['aktif'] && $sisaPengajuan > 0);

        if ($isRejectedBefore) {
            $statusKuota = 'ditolak_sebelumnya';
        } elseif ($canSelect) {
            $statusKuota = 'tersedia';
        } elseif (!$unitMenerima) {
            $statusKuota = 'tidak_menerima';
        } elseif ($canPengajuan) {
            $statusKuota = 'bisa_pengajuan';
        } elseif ($pengajuanCfg['aktif']) {
            $statusKuota = 'pengajuan_penuh';
        } else {
            $statusKuota = $hasProdi ? 'penuh' : 'prodi_tidak_sesuai';
        }

        $u['can_select']          = $canSelect ? 1 : 0;
        $u['can_pengajuan']       = $canPengajuan ? 1 : 0;
        $u['is_prodi_luar']       = ($unitMenerima && !$hasProdi);
        $u['is_rejected_before']  = $isRejectedBefore;
        $u['unit_menerima']       = $unitMenerima;
        $u['sisa_kuota_efektif']  = $sisaEfektif;
        $u['total_kuota_efektif'] = $totalEfektif;
        $u['max_pengajuan']       = $maxPengajuan;
        $u['sisa_pengajuan']      = $sisaPengajuan;
        $u['status_kuota']        = $statusKuota;

        $showMeta = ($canSelect || $canPengajuan);
        $u['jarak'] = ($showMeta && $u['jarak'] !== null) ? round((float)$u['jarak'], 2) : null;
        $u['kecocokan'] = $showMeta ? (int)($u['kecocokan'] ?? 0) : 0;

        unset(
            $u['upp_aktif'], $u['peng_used_all'], $u['peng_acc_all'],
            $u['peng_used_prodi'], $u['peng_acc_prodi'], $u['peng_res_all'],
            $u['peng_res_prodi'], $u['sort_tier']
        );
    }
    unset($u);

    $payload = [
        'ok' => true,
        'pengajuan_config' => $pengajuanCfg,
        'data' => $units,
        'pagination' => [
            'current_page' => $page,
            'total_pages'  => $totalPages,
            'total_items'  => $totalItems,
            'per_page'     => $limit
        ]
    ];

    if ($includeWilayah) {
        $stmtWil = $pdo->query("
            SELECT id, nama, singkatan, tipe
            FROM entitas_perusahaan
            WHERE aktif = 1
              AND UPPER(nama) NOT LIKE '%DUMMY%'
              AND tipe IN ('holding', 'subholding', 'anak_perusahaan', 'unit_induk')
            ORDER BY FIELD(tipe, 'unit_induk', 'subholding', 'anak_perusahaan', 'holding'), nama ASC
        ");
        $wilOpts = $stmtWil->fetchAll(PDO::FETCH_ASSOC);
        foreach ($wilOpts as &$w) {
            $w['id'] = (int)$w['id'];
        }
        unset($w);
        $payload['wilayah_options'] = $wilOpts;
    }

    echo json_encode($payload);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal memuat rekomendasi unit.')]);
}
