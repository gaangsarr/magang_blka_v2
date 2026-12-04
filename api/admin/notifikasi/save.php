<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Auth;
use App\Database;
use App\NotifikasiHelper;
use App\UserException;

$root = dirname(__DIR__, 3);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');

Auth::requireBlkaApi();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

Auth::requireCsrfApi();

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) {
    http_response_code(400);
    echo json_encode(['error' => 'Format payload JSON tidak valid.']);
    exit;
}

try {
    $pdo = Database::getInstance();

    $id = isset($body['id']) ? (int)$body['id'] : 0;
    $judul = trim((string)($body['judul'] ?? ''));
    $isi = trim((string)($body['isi'] ?? ''));
    $kategori = NotifikasiHelper::validateCategory((string)($body['kategori'] ?? 'umum'));
    $status = strtolower(trim((string)($body['status'] ?? 'tayang')));
    $isPinned = !empty($body['is_pinned']) ? 1 : 0;
    $tautanLabel = trim((string)($body['tautan_label'] ?? ''));
    $tautanUrl = NotifikasiHelper::sanitizeActionUrl(isset($body['tautan_url']) ? (string)$body['tautan_url'] : null);
    $expiredRaw = trim((string)($body['expired_at'] ?? ''));

    if ($judul === '' || mb_strlen($judul) < 4) {
        throw new UserException('Judul pengumuman minimal 4 karakter.');
    }
    if (mb_strlen($judul) > 180) {
        throw new UserException('Judul pengumuman maksimal 180 karakter.');
    }
    if ($isi === '' || mb_strlen($isi) < 10) {
        throw new UserException('Isi pengumuman minimal 10 karakter.');
    }
    if (mb_strlen($isi) > 5000) {
        throw new UserException('Isi pengumuman maksimal 5.000 karakter.');
    }
    if (!in_array($status, NotifikasiHelper::STATUSES, true)) {
        throw new UserException('Status pengumuman tidak valid.');
    }
    if ($tautanUrl !== null && $tautanLabel === '') {
        $tautanLabel = 'Buka Tautan';
    }
    if ($tautanUrl === null) {
        $tautanLabel = '';
    }
    if (mb_strlen($tautanLabel) > 80) {
        throw new UserException('Label tombol tautan maksimal 80 karakter.');
    }

    $expiredAt = null;
    if ($expiredRaw !== '') {
        // Mendukung input HTML datetime-local (YYYY-MM-DDTHH:MM) atau YYYY-MM-DD HH:MM:SS
        $normalizedDate = str_replace('T', ' ', $expiredRaw);
        $ts = strtotime($normalizedDate);
        if ($ts === false) {
            throw new UserException('Format tanggal kadaluarsa tidak valid.');
        }
        $expiredAt = date('Y-m-d H:i:s', $ts);
    }

    $target = NotifikasiHelper::resolveAdminTarget($pdo, (string)($body['target_tipe'] ?? 'semua'), $body);
    $adminId = Auth::getAdminId();

    if ($id > 0) {
        // Edit pengumuman manual
        $stmtCheck = $pdo->prepare("SELECT id, sumber, status, published_at FROM notifikasi WHERE id = ? LIMIT 1");
        $stmtCheck->execute([$id]);
        $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);

        if (!$existing || $existing['sumber'] !== 'admin') {
            throw new UserException('Pengumuman tidak ditemukan atau bukan pengumuman manual Admin.');
        }

        $publishedAt = $existing['published_at'];
        if ($status === 'tayang' && empty($publishedAt)) {
            $publishedAt = date('Y-m-d H:i:s');
        }

        $stmtUpd = $pdo->prepare("
            UPDATE notifikasi
            SET kategori = :kategori,
                judul = :judul,
                isi = :isi,
                tautan_label = :tautan_label,
                tautan_url = :tautan_url,
                is_pinned = :is_pinned,
                status = :status,
                target_tipe = :target_tipe,
                target_nilai = :target_nilai,
                mahasiswa_id = :mahasiswa_id,
                periode_id = :periode_id,
                expired_at = :expired_at,
                published_at = :published_at,
                updated_at = NOW()
            WHERE id = :id
        ");
        $stmtUpd->execute([
            ':kategori'     => $kategori,
            ':judul'        => $judul,
            ':isi'          => $isi,
            ':tautan_label' => $tautanLabel !== '' ? $tautanLabel : null,
            ':tautan_url'   => $tautanUrl,
            ':is_pinned'    => $isPinned,
            ':status'       => $status,
            ':target_tipe'  => $target['target_tipe'],
            ':target_nilai' => $target['target_nilai'],
            ':mahasiswa_id' => $target['mahasiswa_id'],
            ':periode_id'   => $target['periode_id'],
            ':expired_at'   => $expiredAt,
            ':published_at' => $publishedAt,
            ':id'           => $id,
        ]);

        $aksi = 'update_notifikasi';
        $savedId = $id;
        $message = 'Pengumuman berhasil diperbarui.';
    } else {
        // Buat pengumuman manual baru
        $publishedAt = ($status === 'tayang') ? date('Y-m-d H:i:s') : null;

        $stmtIns = $pdo->prepare("
            INSERT INTO notifikasi (
                sumber, kategori, judul, isi,
                tautan_label, tautan_url, is_pinned, status,
                target_tipe, target_nilai, mahasiswa_id, periode_id,
                expired_at, created_by, published_at, created_at, updated_at
            ) VALUES (
                'admin', :kategori, :judul, :isi,
                :tautan_label, :tautan_url, :is_pinned, :status,
                :target_tipe, :target_nilai, :mahasiswa_id, :periode_id,
                :expired_at, :created_by, :published_at, NOW(), NOW()
            )
        ");
        $stmtIns->execute([
            ':kategori'     => $kategori,
            ':judul'        => $judul,
            ':isi'          => $isi,
            ':tautan_label' => $tautanLabel !== '' ? $tautanLabel : null,
            ':tautan_url'   => $tautanUrl,
            ':is_pinned'    => $isPinned,
            ':status'       => $status,
            ':target_tipe'  => $target['target_tipe'],
            ':target_nilai' => $target['target_nilai'],
            ':mahasiswa_id' => $target['mahasiswa_id'],
            ':periode_id'   => $target['periode_id'],
            ':expired_at'   => $expiredAt,
            ':created_by'   => $adminId > 0 ? $adminId : null,
            ':published_at' => $publishedAt,
        ]);

        $aksi = 'create_notifikasi';
        $savedId = (int)$pdo->lastInsertId();
        $message = $status === 'tayang'
            ? 'Pengumuman berhasil dipublikasikan ke mahasiswa target.'
            : 'Pengumuman berhasil disimpan sebagai ' . ucfirst($status) . '.';
    }

    $pdo->prepare("
        INSERT INTO log_aktivitas (admin_id, aksi, entitas_tipe, entitas_id, detail_json, ip_address, created_at)
        VALUES (?, ?, 'notifikasi', ?, ?, ?, NOW())
    ")->execute([
        $adminId > 0 ? $adminId : null,
        $aksi,
        $savedId,
        json_encode([
            'judul'       => $judul,
            'kategori'    => $kategori,
            'status'      => $status,
            'is_pinned'   => (bool)$isPinned,
            'target_tipe' => $target['target_tipe'],
            'target_info' => NotifikasiHelper::formatTargetSummary($target['target_tipe'], $target['target_nilai']),
        ], JSON_UNESCAPED_UNICODE),
        Auth::getClientIp(),
    ]);

    echo json_encode([
        'ok'      => true,
        'id'      => $savedId,
        'message' => $message,
    ]);
} catch (UserException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal menyimpan pengumuman.')]);
}
