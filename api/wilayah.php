<?php
declare(strict_types=1);

error_reporting(0);
ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');

$endpoint = (string)($_GET['endpoint'] ?? '');
$rawParam = trim((string)($_GET['param'] ?? ''));
$limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 100;
if ($limit < 1) {
    $limit = 100;
} elseif ($limit > 500) {
    $limit = 500;
}

$allowedEndpoints = ['provinces', 'regencies', 'districts', 'villages'];
if (!in_array($endpoint, $allowedEndpoints, true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Endpoint tidak valid.']);
    exit;
}

// Normalisasi parameter kode Kemendagri (mendukung format "637204" maupun "63.72.04")
$digits = '';
$dottedCode = '';
if ($endpoint !== 'provinces') {
    if ($rawParam === '' || !preg_match('/^[0-9.]+$/', $rawParam)) {
        http_response_code(400);
        echo json_encode(['error' => 'Parameter ID wilayah tidak valid.']);
        exit;
    }
    $digits = str_replace('.', '', $rawParam);
    $expectedLen = match ($endpoint) {
        'regencies' => 2,
        'districts' => 4,
        'villages'  => 6,
    };
    if (strlen($digits) !== $expectedLen) {
        http_response_code(400);
        echo json_encode(['error' => 'Panjang kode wilayah tidak sesuai.']);
        exit;
    }
    $dottedCode = match ($endpoint) {
        'regencies' => $digits,
        'districts' => substr($digits, 0, 2) . '.' . substr($digits, 2, 2),
        'villages'  => substr($digits, 0, 2) . '.' . substr($digits, 2, 2) . '.' . substr($digits, 4, 2),
    };
}

/**
 * Validasi payload JSON wilayah agar tidak pernah membaca atau menyimpan data kosong [] (anti cache-poisoning).
 */
function normalizeWilayahItems(?string $rawJson, string $source): ?string
{
    if ($rawJson === null || $rawJson === '') {
        return null;
    }
    $decoded = json_decode($rawJson, true);
    if (!is_array($decoded) || !isset($decoded['data']) || !is_array($decoded['data']) || count($decoded['data']) === 0) {
        return null;
    }

    $items = [];
    foreach ($decoded['data'] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $rawCode = trim((string)($row['code'] ?? ''));
        $name = trim((string)($row['name'] ?? ''));
        if ($rawCode === '' || $name === '') {
            continue;
        }
        $cleanCode = str_replace('.', '', $rawCode);
        $items[] = [
            'code'           => $cleanCode,
            'formatted_code' => $rawCode,
            'name'           => $name,
        ];
    }

    if (count($items) === 0) {
        return null;
    }

    return json_encode([
        'status' => 'success',
        'source' => $source,
        'data'   => $items,
        'meta'   => [
            'total' => count($items),
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function fetchRemoteUrl(string $url, int $timeoutSec = 8): ?string
{
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeoutSec);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) ITPLN-MagangApp/2.2');
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $httpCode !== 200) {
        return null;
    }
    return (string)$response;
}

// Setup Cache Directory (kompatibel dengan key lama agar cache kosong [] otomatis tertimpa)
$cacheDir = dirname(__DIR__) . '/cache/wilayah';
if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0755, true);
}

$cacheKey = $endpoint . '_' . ($digits !== '' ? $digits : 'all') . '_lim' . $limit . '.json';
$cacheFile = $cacheDir . '/' . $cacheKey;
$cacheLifetime = 30 * 86400; // 30 hari

// 1. Cek cache yang valid DAN tidak kosong (otomatis abaikan cache kosong [] bekas gangguan wilayah.web.id)
if (is_file($cacheFile) && (time() - (int)filemtime($cacheFile) < $cacheLifetime)) {
    $cachedRaw = @file_get_contents($cacheFile);
    $validCached = normalizeWilayahItems($cachedRaw !== false ? $cachedRaw : null, 'cache');
    if ($validCached !== null) {
        header('X-Cache: HIT');
        echo $validCached;
        exit;
    }
}

// 2. Upstream utama: wilayah.id (data resmi Kepmendagri 2025, 38 provinsi)
$primaryUrl = ($endpoint === 'provinces')
    ? 'https://wilayah.id/api/provinces.json'
    : "https://wilayah.id/api/{$endpoint}/{$dottedCode}.json";

$normalized = normalizeWilayahItems(fetchRemoteUrl($primaryUrl, 8), 'wilayah.id');

// 3. Fallback sekunder: wilayah.web.id (jika suatu saat wilayah.id sedang tidak dapat diakses)
if ($normalized === null) {
    $fallbackUrl = ($endpoint === 'provinces')
        ? "https://wilayah.web.id/api/provinces?limit={$limit}"
        : "https://wilayah.web.id/api/{$endpoint}/{$digits}?limit={$limit}";
    $normalized = normalizeWilayahItems(fetchRemoteUrl($fallbackUrl, 8), 'wilayah.web.id');
}

// 4. Fallback terakhir: stale cache yang valid (hanya jika tidak kosong)
if ($normalized === null) {
    if (is_file($cacheFile)) {
        $staleRaw = @file_get_contents($cacheFile);
        $validStale = normalizeWilayahItems($staleRaw !== false ? $staleRaw : null, 'stale-cache');
        if ($validStale !== null) {
            header('X-Cache: STALE');
            echo $validStale;
            exit;
        }
    }
    http_response_code(502);
    echo json_encode([
        'status' => 'error',
        'error'  => 'Gagal mengambil data wilayah dari server. Silakan coba lagi atau ketik kelurahan secara manual.',
        'data'   => [],
    ]);
    exit;
}

// Simpan hanya payload non-kosong ke cache
@file_put_contents($cacheFile, $normalized, LOCK_EX);

header('X-Cache: MISS');
echo $normalized;
