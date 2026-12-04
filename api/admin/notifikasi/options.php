<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Auth;
use App\Database;
use App\NotifikasiHelper;

$root = dirname(__DIR__, 3);
Dotenv::createImmutable($root)->safeLoad();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

Auth::requireBlkaApi();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method tidak diizinkan.']);
    exit;
}

try {
    $pdo = Database::getInstance();

    // Mode lookup NIM cepat untuk verifikasi target mahasiswa tunggal
    if (isset($_GET['lookup_nim'])) {
        $nim = trim((string)$_GET['lookup_nim']);
        if ($nim === '') {
            echo json_encode(['ok' => true, 'found' => false]);
            exit;
        }
        $stmtM = $pdo->prepare("
            SELECT m.id, m.nim, m.nama, m.angkatan, j.jenjang, j.nama_jurusan
            FROM mahasiswa m
            LEFT JOIN jurusan j ON m.jurusan_id = j.id
            WHERE m.nim = ?
            LIMIT 1
        ");
        $stmtM->execute([$nim]);
        $m = $stmtM->fetch(PDO::FETCH_ASSOC);

        if (!$m) {
            echo json_encode(['ok' => true, 'found' => false, 'message' => "Mahasiswa dengan NIM {$nim} tidak ditemukan."]);
            exit;
        }

        echo json_encode([
            'ok'    => true,
            'found' => true,
            'mahasiswa' => [
                'id'       => (int)$m['id'],
                'nim'      => $m['nim'],
                'nama'     => $m['nama'],
                'angkatan' => NotifikasiHelper::normalizeAngkatan($m['angkatan']),
                'jurusan'  => trim(($m['jenjang'] ?? '') . ' ' . ($m['nama_jurusan'] ?? '')),
            ],
        ]);
        exit;
    }

    // 1. Daftar Jurusan / Program Studi
    $jurusans = $pdo->query("
        SELECT id, kode, jenjang, nama_jurusan
        FROM jurusan
        ORDER BY jenjang ASC, nama_jurusan ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // 2. Daftar Periode beserta status pengumuman_dibuka
    $periodes = $pdo->query("
        SELECT id, nama, status, pengumuman_dibuka
        FROM periode
        ORDER BY id DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // 3. Daftar Angkatan unik dari tabel mahasiswa (dinormalisasi 4 digit)
    $rawAngkatan = $pdo->query("SELECT DISTINCT angkatan FROM mahasiswa WHERE angkatan IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    $angkatanSet = [];
    foreach ($rawAngkatan as $a) {
        $norm = NotifikasiHelper::normalizeAngkatan($a);
        if ($norm >= 2015 && $norm <= 2100) {
            $angkatanSet[$norm] = $norm;
        }
    }
    // Tambahkan rentang wajar tahun aktif bila belum ada data mahasiswa di DB lokal
    $curYear = (int)date('Y');
    for ($y = $curYear - 4; $y <= $curYear; $y++) {
        $angkatanSet[$y] = $y;
    }
    krsort($angkatanSet);

    echo json_encode([
        'ok'       => true,
        'jurusan'  => array_map(fn($j) => [
            'id'    => (int)$j['id'],
            'label' => trim(($j['jenjang'] ?? '') . ' ' . ($j['nama_jurusan'] ?? '')),
        ], $jurusans),
        'periode'  => array_map(fn($p) => [
            'id'                => (int)$p['id'],
            'nama'              => $p['nama'],
            'status'            => $p['status'],
            'pengumuman_dibuka' => (int)($p['pengumuman_dibuka'] ?? 0) === 1,
        ], $periodes),
        'angkatan' => array_values($angkatanSet),
        'periode_status_filters' => NotifikasiHelper::PERIODE_STATUS_FILTERS,
        'csrf_token' => Auth::generateCsrfToken(),
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => Auth::safeErrorMessage($e, 'Gagal memuat opsi target notifikasi.')]);
}
