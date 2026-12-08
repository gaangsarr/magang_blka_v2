<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Database;
use App\Auth;
use App\PengajuanHelper;

$root = dirname(__DIR__, 3);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
Auth::requireBlkaApi();

try {
    $pdo = Database::getInstance();

    $stmtAll = $pdo->query("SELECT id, nama, status, pengumuman_dibuka FROM periode ORDER BY id DESC");
    $allPeriode = $stmtAll->fetchAll(PDO::FETCH_ASSOC);

    $requestedId = isset($_GET['periode_id']) ? (int)$_GET['periode_id'] : 0;
    $periode = null;

    if ($requestedId > 0) {
        $stmtSel = $pdo->prepare("SELECT id, nama, status, pengumuman_dibuka FROM periode WHERE id = ?");
        $stmtSel->execute([$requestedId]);
        $periode = $stmtSel->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if (!$periode) {
        $stmtAct = $pdo->query("
            SELECT id, nama, status, pengumuman_dibuka
            FROM periode
            WHERE status IN ('dibuka', 'persiapan')
            ORDER BY (status = 'dibuka') DESC, id DESC
            LIMIT 1
        ");
        $periode = $stmtAct->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if (!$periode && !empty($allPeriode)) {
        $periode = $allPeriode[0];
    }

    $pengajuanSettings = PengajuanHelper::getSettings($pdo);

    if (!$periode) {
        echo json_encode([
            'ok'                 => true,
            'periode_terpilih'   => null,
            'all_periode'        => [],
            'pengajuan_settings' => $pengajuanSettings,
            'stats'              => ['menunggu' => 0, 'disetujui' => 0, 'ditolak' => 0, 'total' => 0],
            'data'               => [],
            'pagination'         => ['total' => 0, 'page' => 1, 'per_page' => 25, 'total_pages' => 1],
        ]);
        exit;
    }

    $periodeId = (int)$periode['id'];

    // KPI ringkasan pengajuan untuk periode terpilih
    $stmtStats = $pdo->prepare("
        SELECT
            COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN status = 'pengajuan' THEN 1 ELSE 0 END), 0) AS menunggu,
            COALESCE(SUM(CASE WHEN status IN ('diterima', 'dipindahkan', 'diverifikasi') THEN 1 ELSE 0 END), 0) AS disetujui,
            COALESCE(SUM(CASE WHEN status = 'ditolak' THEN 1 ELSE 0 END), 0) AS ditolak
        FROM pendaftaran
        WHERE periode_id = ? AND is_pengajuan = 1 AND status != 'dibatalkan'
    ");
    $stmtStats->execute([$periodeId]);
    $statsRow = $stmtStats->fetch(PDO::FETCH_ASSOC) ?: [];
    $stats = [
        'total'     => (int)($statsRow['total'] ?? 0),
        'menunggu'  => (int)($statsRow['menunggu'] ?? 0),
        'disetujui' => (int)($statsRow['disetujui'] ?? 0),
        'ditolak'   => (int)($statsRow['ditolak'] ?? 0),
    ];

    // Filter & Pagination
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = min(100, max(1, (int)($_GET['per_page'] ?? 25)));
    $offset = ($page - 1) * $perPage;

    $statusFilter = trim((string)($_GET['status'] ?? 'pengajuan'));
    $search = trim((string)($_GET['search'] ?? ''));

    $where = ['p.periode_id = :pid', 'p.is_pengajuan = 1', "p.status != 'dibatalkan'"];
    $params = [':pid' => $periodeId];

    if ($statusFilter === 'pengajuan') {
        $where[] = "p.status = 'pengajuan'";
    } elseif ($statusFilter === 'disetujui' || $statusFilter === 'diterima') {
        $where[] = "p.status IN ('diterima', 'dipindahkan', 'diverifikasi')";
    } elseif ($statusFilter === 'ditolak') {
        $where[] = "p.status = 'ditolak'";
    }

    if ($search !== '') {
        $where[] = "(m.nim LIKE :s1 OR p.nama_snapshot LIKE :s2 OR COALESCE(e.nama, e_peng.nama, p.pengajuan_unit_baru_nama, '') LIKE :s3 OR p.pengajuan_pic_nama LIKE :s4 OR p.pengajuan_pic_kontak LIKE :s5)";
        $wild = '%' . $search . '%';
        $params[':s1'] = $wild;
        $params[':s2'] = $wild;
        $params[':s3'] = $wild;
        $params[':s4'] = $wild;
        $params[':s5'] = $wild;
    }

    $whereSql = implode(' AND ', $where);

    $stmtCount = $pdo->prepare("
        SELECT COUNT(*)
        FROM pendaftaran p
        JOIN mahasiswa m ON p.mahasiswa_id = m.id
        LEFT JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
        LEFT JOIN entitas_perusahaan e ON upp.entitas_id = e.id
        LEFT JOIN entitas_perusahaan e_peng ON p.pengajuan_entitas_id = e_peng.id
        WHERE {$whereSql}
    ");
    $stmtCount->execute($params);
    $totalRecords = (int)$stmtCount->fetchColumn();

    $sql = "
        SELECT
            p.id AS pendaftaran_id,
            p.mahasiswa_id,
            m.nim,
            p.nama_snapshot AS nama,
            m.email,
            p.no_hp,
            m.jurusan_id,
            j.nama_jurusan AS jurusan_nama,
            p.program,
            p.ipk,
            p.jumlah_sks,
            p.status,
            p.submitted_at,
            p.transkrip_path,
            p.cv_path,
            p.porto_path,
            p.linkedin_link,
            p.catatan_admin,
            p.pengajuan_entitas_id,
            p.pengajuan_unit_baru_nama,
            p.pengajuan_unit_baru_alamat,
            p.pengajuan_pic_nama,
            p.pengajuan_pic_kontak,
            p.pengajuan_pic_jabatan,
            p.pengajuan_bukti_link,
            p.pengajuan_catatan,
            p.pengajuan_diproses_at,
            adm.nama AS diproses_oleh_nama,
            COALESCE(upp.id, upp_ent.id) AS upp_id,
            COALESCE(upp.aktif, upp_ent.aktif, 0) AS upp_aktif,
            COALESCE(upp.tipe_kuota, upp_ent.tipe_kuota, 'keseluruhan') AS tipe_kuota,
            COALESCE(upp.kuota_total, upp_ent.kuota_total, 0) AS kuota_total,
            COALESCE(upp.kuota_tersisa, upp_ent.kuota_tersisa, 0) AS kuota_tersisa,
            COALESCE(e.id, e_peng.id) AS entitas_id,
            COALESCE(e.nama, e_peng.nama, p.pengajuan_unit_baru_nama, '-') AS unit_nama,
            COALESCE(e.alamat, e_peng.alamat, p.pengajuan_unit_baru_alamat, '') AS unit_alamat,
            ep.nama AS parent_nama,
            CASE
                WHEN COALESCE(upp.id, upp_ent.id) IS NOT NULL AND upj.jurusan_id IS NULL THEN 1
                ELSE 0
            END AS is_prodi_luar
        FROM pendaftaran p
        JOIN mahasiswa m ON p.mahasiswa_id = m.id
        LEFT JOIN jurusan j ON m.jurusan_id = j.id
        LEFT JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
        LEFT JOIN unit_pelaksana_periode upp_ent
            ON p.unit_pelaksana_periode_id IS NULL
           AND p.pengajuan_entitas_id IS NOT NULL
           AND upp_ent.entitas_id = p.pengajuan_entitas_id
           AND upp_ent.periode_id = p.periode_id
        LEFT JOIN entitas_perusahaan e ON upp.entitas_id = e.id
        LEFT JOIN entitas_perusahaan e_peng ON p.pengajuan_entitas_id = e_peng.id
        LEFT JOIN entitas_perusahaan ep ON COALESCE(e.parent_id, e_peng.parent_id) = ep.id
        LEFT JOIN admin adm ON p.pengajuan_diproses_oleh = adm.id
        LEFT JOIN unit_periode_jurusan upj
            ON upj.unit_pelaksana_periode_id = COALESCE(upp.id, upp_ent.id)
           AND upj.jurusan_id = m.jurusan_id
        WHERE {$whereSql}
        ORDER BY (p.status = 'pengajuan') DESC, p.submitted_at ASC, p.id DESC
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $pdo->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Hitung pendaftar aktif per UPP (untuk mendeteksi Over Kuota)
    $uppIds = [];
    foreach ($rows as $rowItem) {
        if (!empty($rowItem['upp_id'])) {
            $uppIds[] = (int)$rowItem['upp_id'];
        }
    }
    $uppIds = array_values(array_unique($uppIds));
    $terisiByUpp = [];
    if (!empty($uppIds)) {
        $ph = implode(',', array_fill(0, count($uppIds), '?'));
        $stmtUsed = $pdo->prepare("
            SELECT unit_pelaksana_periode_id, COUNT(*) AS cnt
            FROM pendaftaran
            WHERE unit_pelaksana_periode_id IN ({$ph})
              AND status NOT IN ('ditolak', 'pengajuan', 'dibatalkan')
            GROUP BY unit_pelaksana_periode_id
        ");
        $stmtUsed->execute($uppIds);
        while ($uRow = $stmtUsed->fetch(PDO::FETCH_ASSOC)) {
            $terisiByUpp[(int)$uRow['unit_pelaksana_periode_id']] = (int)$uRow['cnt'];
        }
    }

    foreach ($rows as &$r) {
        $r['pendaftaran_id'] = (int)$r['pendaftaran_id'];
        $uppId = !empty($r['upp_id']) ? (int)$r['upp_id'] : null;
        $entitasId = !empty($r['entitas_id']) ? (int)$r['entitas_id'] : null;
        $uppAktif = (int)($r['upp_aktif'] ?? 0);
        $kuotaTotal = (int)($r['kuota_total'] ?? 0);
        $kuotaTersisa = (int)($r['kuota_tersisa'] ?? 0);
        $terisiAktif = $uppId !== null ? ($terisiByUpp[$uppId] ?? 0) : 0;

        if ($entitasId === null && !empty($r['pengajuan_unit_baru_nama'])) {
            $unitSource = 'unit_baru';
        } elseif ($uppId !== null && $uppAktif === 1 && $kuotaTotal > 0) {
            $unitSource = 'terdaftar_aktif';
        } else {
            $unitSource = 'terdaftar_kuota_nol';
        }

        $r['upp_id'] = $uppId;
        $r['entitas_id'] = $entitasId;
        $r['unit_source'] = $unitSource;
        $r['unit_baru_nama'] = $r['pengajuan_unit_baru_nama'] ?? null;
        $r['unit_baru_alamat'] = $r['pengajuan_unit_baru_alamat'] ?? null;
        $r['kuota_total'] = $kuotaTotal;
        $r['kuota_tersisa'] = $kuotaTersisa;
        $r['terisi_aktif'] = $terisiAktif;
        $r['over_kuota'] = ($kuotaTotal > 0 && $terisiAktif > $kuotaTotal) ? ($terisiAktif - $kuotaTotal) : 0;
        $r['akan_over_kuota'] = ($unitSource === 'terdaftar_aktif' && $terisiAktif >= $kuotaTotal);
        $r['is_prodi_luar'] = ((int)$r['is_prodi_luar']) === 1 && $unitSource === 'terdaftar_aktif';

        $waMessage = sprintf(
            "Halo Bapak/Ibu %s, kami dari Admin BLKA ITPLN ingin mengonfirmasi pengajuan mandiri magang atas nama %s (NIM %s, Prodi %s) di %s.",
            (string)($r['pengajuan_pic_nama'] ?? 'PIC'),
            (string)($r['nama'] ?? ''),
            (string)($r['nim'] ?? ''),
            (string)($r['jurusan_nama'] ?? '-'),
            (string)($r['unit_nama'] ?? '')
        );
        $r['wa_url'] = PengajuanHelper::formatWaUrl((string)($r['pengajuan_pic_kontak'] ?? ''), $waMessage);
    }
    unset($r);

    echo json_encode([
        'ok'                 => true,
        'periode_id'         => $periodeId,
        'periode_terpilih'   => $periode,
        'all_periode'        => $allPeriode,
        'pengajuan_settings' => $pengajuanSettings,
        'stats'              => $stats,
        'data'               => $rows,
        'pagination'         => [
            'total'       => $totalRecords,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => max(1, (int)ceil($totalRecords / $perPage)),
        ],
    ], JSON_UNESCAPED_UNICODE);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal memuat daftar pengajuan tambahan kuota.')]);
}
