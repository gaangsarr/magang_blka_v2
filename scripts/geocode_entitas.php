<?php
declare(strict_types=1);

/**
 * CLI Tool Batch Geocoding 4-Lapis Gratis (OSM Nominatim POI + Nominatim Alamat + Photon Location Bias + ArcGIS Public)
 * dengan Quality Gate Anti-Regresi & Alur 2-Tahap:
 *
 *   Tahap 1 (Scan read-only ke CSV + checkpoint resumable):
 *     php scripts/geocode_entitas.php --scan [--limit=15] [--only-active] [--reset]
 *
 *   Tahap 2 (Buat Phinx migration reversible + update seeds/entitas_perusahaan.sql dari baris apply=YES):
 *     php scripts/geocode_entitas.php --generate-migration [--csv=scripts/output/geocode_report.csv]
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Script ini hanya boleh dijalankan lewat CLI.\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Database;
use App\GeocodeHelper;

Dotenv::createImmutable($root)->safeLoad();

$opts = getopt('', ['scan', 'generate-migration', 'limit::', 'only-active', 'only-high', 'reset', 'csv::']);
$isScan = isset($opts['scan']);
$isGen = isset($opts['generate-migration']);

if (!$isScan && !$isGen) {
    echo "Penggunaan:\n";
    echo "  php scripts/geocode_entitas.php --scan [--limit=15] [--only-active] [--reset]\n";
    echo "  php scripts/geocode_entitas.php --generate-migration [--csv=scripts/output/geocode_report.csv]\n";
    exit(0);
}

$outDir = $root . '/scripts/output';
if (!is_dir($outDir)) {
    mkdir($outDir, 0775, true);
}
$checkpointPath = $outDir . '/geocode_checkpoint.json';
$defaultCsvPath = $outDir . '/geocode_report.csv';

/**
 * HTTP GET helper memakai cURL IPv4 (menghindari delay fallback IPv6 di Windows).
 */
function httpGetJson(string $url, int $timeoutSec = 8): ?array
{
    $results = httpMultiGetJson(['single' => $url], $timeoutSec);
    return $results['single'] ?? null;
}

/**
 * Jalankan beberapa HTTP GET JSON secara paralel dengan cURL multi + IPv4.
 * @param array<string, string> $urls
 * @return array<string, ?array>
 */
function httpMultiGetJson(array $urls, int $timeoutSec = 8): array
{
    $out = [];
    foreach ($urls as $k => $_) {
        $out[$k] = null;
    }
    if (empty($urls)) {
        return $out;
    }

    if (!extension_loaded('curl')) {
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'timeout'       => $timeoutSec,
                'ignore_errors' => true,
                'header'        => "User-Agent: INTERN-ITPLN-Geocoder/1.0 (cdc@itpln.ac.id)\r\nAccept: application/json\r\n",
            ],
        ]);
        foreach ($urls as $k => $url) {
            if (trim($url) === '') continue;
            $raw = @file_get_contents($url, false, $ctx);
            if ($raw !== false && $raw !== '') {
                $dec = json_decode($raw, true);
                if (is_array($dec)) $out[$k] = $dec;
            }
        }
        return $out;
    }

    $mh = curl_multi_init();
    $handles = [];
    foreach ($urls as $k => $url) {
        if (trim($url) === '') {
            continue;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $timeoutSec,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_HTTPHEADER     => [
                'User-Agent: INTERN-ITPLN-Geocoder/1.0 (cdc@itpln.ac.id)',
                'Accept: application/json',
            ],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$k] = $ch;
    }

    do {
        $status = curl_multi_exec($mh, $active);
        if ($active) {
            curl_multi_select($mh, 1.0);
        }
    } while ($active && $status === CURLM_OK);

    foreach ($handles as $k => $ch) {
        $raw = curl_multi_getcontent($ch);
        if (is_string($raw) && $raw !== '') {
            $dec = json_decode($raw, true);
            if (is_array($dec)) {
                $out[$k] = $dec;
            }
        }
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);

    return $out;
}

function queryNominatim(string $query, string $sourceTag, float &$lastNomTs): ?array
{
    if (trim($query) === '') {
        return null;
    }
    // Hormati rate limit Nominatim OSM (>= 1.1 detik antar request)
    $elapsed = microtime(true) - $lastNomTs;
    if ($lastNomTs > 0 && $elapsed < 1.15) {
        usleep((int)((1.15 - $elapsed) * 1_000_000));
    }
    $url = 'https://nominatim.openstreetmap.org/search?format=jsonv2&countrycodes=id&limit=3&q=' . rawurlencode($query);
    $lastNomTs = microtime(true);
    $res = httpGetJson($url, 10);
    if (!is_array($res) || empty($res)) {
        return null;
    }

    // Pilih kandidat berpresisi terbaik dari 3 hasil teratas
    $best = null;
    $rank = ['high' => 1, 'medium' => 2, 'low' => 3];
    foreach ($res as $hit) {
        if (!isset($hit['lat'], $hit['lon'])) {
            continue;
        }
        $prec = GeocodeHelper::classifyPrecision($sourceTag, [
            'class'       => $hit['category'] ?? ($hit['class'] ?? ''),
            'type'        => $hit['type'] ?? '',
            'addresstype' => $hit['addresstype'] ?? '',
        ]);
        $cand = [
            'source'       => $sourceTag,
            'lat'          => (float)$hit['lat'],
            'lng'          => (float)$hit['lon'],
            'precision'    => $prec,
            'display_name' => (string)($hit['display_name'] ?? ''),
        ];
        if ($best === null || ($rank[$prec] ?? 3) < ($rank[$best['precision']] ?? 3)) {
            $best = $cand;
        }
    }
    return $best;
}

function parsePhotonResponse(?array $res): ?array
{
    if (!is_array($res) || empty($res['features'])) {
        return null;
    }

    $best = null;
    $rank = ['high' => 1, 'medium' => 2, 'low' => 3];
    foreach ($res['features'] as $feat) {
        $coords = $feat['geometry']['coordinates'] ?? null;
        $props = $feat['properties'] ?? [];
        if (!is_array($coords) || count($coords) < 2) {
            continue;
        }
        $cc = strtoupper((string)($props['countrycode'] ?? ''));
        if ($cc !== '' && $cc !== 'ID') {
            continue;
        }
        $prec = GeocodeHelper::classifyPrecision('photon', $props);
        $nameParts = array_filter([
            $props['name'] ?? '',
            $props['street'] ?? '',
            $props['city'] ?? ($props['county'] ?? ''),
            $props['state'] ?? '',
        ]);
        $cand = [
            'source'       => 'photon',
            'lat'          => (float)$coords[1],
            'lng'          => (float)$coords[0],
            'precision'    => $prec,
            'display_name' => implode(', ', $nameParts),
        ];
        if ($best === null || ($rank[$prec] ?? 3) < ($rank[$best['precision']] ?? 3)) {
            $best = $cand;
        }
    }
    return $best;
}

function parseArcGisResponse(?array $res): ?array
{
    if (!is_array($res) || empty($res['candidates'])) {
        return null;
    }

    $best = null;
    $rank = ['high' => 1, 'medium' => 2, 'low' => 3];
    foreach ($res['candidates'] as $hit) {
        $loc = $hit['location'] ?? null;
        if (!is_array($loc) || !isset($loc['y'], $loc['x'])) {
            continue;
        }
        $prec = GeocodeHelper::classifyPrecision('arcgis', [
            'Addr_type' => $hit['attributes']['Addr_type'] ?? '',
            'score'     => $hit['score'] ?? 0,
        ]);
        $cand = [
            'source'       => 'arcgis',
            'lat'          => (float)$loc['y'],
            'lng'          => (float)$loc['x'],
            'precision'    => $prec,
            'display_name' => (string)($hit['address'] ?? ''),
        ];
        if ($best === null || ($rank[$prec] ?? 3) < ($rank[$best['precision']] ?? 3)) {
            $best = $cand;
        }
    }
    return $best;
}

function queryPhotonAndArcGisParallel(string $photonQ, string $arcQ, ?float $biasLat, ?float $biasLng): array
{
    $urls = [];
    if (trim($photonQ) !== '') {
        $pUrl = 'https://photon.komoot.io/api/?limit=3&q=' . rawurlencode($photonQ);
        if ($biasLat !== null && $biasLng !== null && GeocodeHelper::isInIndonesia($biasLat, $biasLng)) {
            $pUrl .= '&lat=' . $biasLat . '&lon=' . $biasLng;
        }
        $urls['photon'] = $pUrl;
    }
    if (trim($arcQ) !== '') {
        $aUrl = 'https://geocode.arcgis.com/arcgis/rest/services/World/GeocodeServer/findAddressCandidates?f=json&sourceCountry=IDN&maxLocations=3&outFields=Addr_type,Match_addr&SingleLine=' . rawurlencode($arcQ);
        if ($biasLat !== null && $biasLng !== null && GeocodeHelper::isInIndonesia($biasLat, $biasLng)) {
            $aUrl .= '&location=' . rawurlencode($biasLng . ',' . $biasLat);
        }
        $urls['arcgis'] = $aUrl;
    }

    $res = httpMultiGetJson($urls, 8);
    return [
        'photon' => parsePhotonResponse($res['photon'] ?? null),
        'arcgis' => parseArcGisResponse($res['arcgis'] ?? null),
    ];
}

function writeReportCsv(string $csvPath, array $results, bool $isFinal = false): string
{
    $tmpPath = $csvPath . '.tmp';
    $fp = @fopen($tmpPath, 'wb');
    if (!$fp) {
        if ($isFinal) {
            throw new RuntimeException("Gagal menulis file sementara CSV: {$tmpPath}");
        }
        return '';
    }
    // UTF-8 BOM agar karakter rapi saat dibuka di Microsoft Excel
    fwrite($fp, "\xEF\xBB\xBF");
    fputcsv($fp, [
        'id', 'nama', 'tipe', 'parent_nama', 'alamat',
        'old_lat', 'old_lng', 'new_lat', 'new_lng', 'shift_km',
        'precision', 'source', 'consensus_sources', 'decision', 'apply',
        'old_maps_url', 'new_maps_url', 'matched_display_name',
    ]);
    foreach ($results as $r) {
        fputcsv($fp, [
            $r['id'], $r['nama'], $r['tipe'], $r['parent_nama'], $r['alamat'],
            $r['old_lat'], $r['old_lng'], $r['new_lat'], $r['new_lng'], $r['shift_km'],
            $r['precision'], $r['source'], $r['consensus_sources'], $r['decision'], $r['apply'],
            $r['old_maps_url'], $r['new_maps_url'], $r['matched_display_name'],
        ]);
    }
    fclose($fp);

    if (@rename($tmpPath, $csvPath)) {
        return $csvPath;
    }
    if (@copy($tmpPath, $csvPath)) {
        @unlink($tmpPath);
        return $csvPath;
    }

    // Jika file CSV sedang dikunci Excel di Windows, jangan hentikan proses scan
    if ($isFinal) {
        $fallbackPath = preg_replace('/\.csv$/i', '_' . date('Ymd_His') . '.csv', $csvPath) ?? ($csvPath . '.new.csv');
        @rename($tmpPath, $fallbackPath);
        return $fallbackPath;
    }

    @unlink($tmpPath);
    return '';
}

// =========================================================================
// TAHAP 1: --scan (100% READ-ONLY terhadap DB)
// =========================================================================
if ($isScan) {
    $pdo = Database::getInstance();
    $limit = isset($opts['limit']) ? max(1, (int)$opts['limit']) : 0;
    $onlyActive = isset($opts['only-active']);
    $reset = isset($opts['reset']);

    if ($reset && is_file($checkpointPath)) {
        unlink($checkpointPath);
    }

    $checkpoint = [];
    if (is_file($checkpointPath)) {
        $loaded = json_decode((string)file_get_contents($checkpointPath), true);
        if (is_array($loaded)) {
            $checkpoint = $loaded;
        }
    }

    $sql = "
        SELECT e.id, e.nama, e.tipe, COALESCE(p.nama, '-') AS parent_nama, e.alamat, e.latitude, e.longitude
        FROM entitas_perusahaan e
        LEFT JOIN entitas_perusahaan p ON e.parent_id = p.id
        WHERE e.aktif = 1
          AND UPPER(e.nama) NOT LIKE '%DUMMY%'
    ";
    if ($onlyActive) {
        $sql .= " AND EXISTS (SELECT 1 FROM unit_pelaksana_periode upp WHERE upp.entitas_id = e.id AND upp.aktif = 1 AND upp.kuota_total > 0)";
    }
    $sql .= " ORDER BY FIELD(e.tipe, 'holding', 'subholding', 'anak_perusahaan', 'unit_induk', 'unit_pelaksana', 'unit_layanan'), e.id ASC";
    if ($limit > 0) {
        $sql .= " LIMIT {$limit}";
    }

    $entities = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $total = count($entities);
    echo "Memulai scan {$total} entitas (sudah di checkpoint: " . count($checkpoint) . ")...\n";

    $lastNomTs = 0.0;
    $doneCount = 0;

    foreach ($entities as $ent) {
        $id = (int)$ent['id'];
        $idKey = (string)$id;
        $doneCount++;

        if (isset($checkpoint[$idKey])) {
            continue;
        }

        $oldLat = $ent['latitude'] !== null ? (float)$ent['latitude'] : null;
        $oldLng = $ent['longitude'] !== null ? (float)$ent['longitude'] : null;
        $queries = GeocodeHelper::buildQueryCandidates((string)$ent['nama'], (string)($ent['alamat'] ?? ''));

        $candidates = [];

        // Tahap cepat paralel: Photon (location-biased) + ArcGIS Public secara bersamaan
        $photonQ = $queries['short_address'] ?: $queries['poi_query'];
        $arcQ = $queries['clean_address'] ?: $queries['poi_query'];
        $fastRes = queryPhotonAndArcGisParallel($photonQ, $arcQ, $oldLat, $oldLng);
        if ($fastRes['photon']) {
            $candidates[] = $fastRes['photon'];
        }
        if ($fastRes['arcgis']) {
            $candidates[] = $fastRes['arcgis'];
        }

        // Cek apakah Photon + ArcGIS sudah membentuk konsensus 2 sumber presisi tinggi/sedang (< 1 km)
        $hasFastConsensus = false;
        if ($fastRes['photon'] && $fastRes['arcgis']
            && in_array($fastRes['photon']['precision'], ['high', 'medium'], true)
            && in_array($fastRes['arcgis']['precision'], ['high', 'medium'], true)
            && GeocodeHelper::isInIndonesia((float)$fastRes['photon']['lat'], (float)$fastRes['photon']['lng'])
            && GeocodeHelper::isInIndonesia((float)$fastRes['arcgis']['lat'], (float)$fastRes['arcgis']['lng'])
        ) {
            $pairDist = GeocodeHelper::haversineKm(
                (float)$fastRes['photon']['lat'], (float)$fastRes['photon']['lng'],
                (float)$fastRes['arcgis']['lat'], (float)$fastRes['arcgis']['lng']
            );
            $hasFastConsensus = ($pairDist <= GeocodeHelper::CONSENSUS_MAX_KM);
        }

        // Jika belum ada konsensus 2 sumber, lanjut ke OSM Nominatim (POI lalu Alamat Bersih)
        if (!$hasFastConsensus) {
            $c1 = queryNominatim($queries['poi_query'], 'nominatim_poi', $lastNomTs);
            if ($c1) {
                $candidates[] = $c1;
            }
            if (!$c1 || $c1['precision'] !== 'high') {
                $addrQ = $queries['clean_address'] ?: $queries['short_address'];
                $c2 = queryNominatim($addrQ, 'nominatim_addr', $lastNomTs);
                if ($c2) {
                    $candidates[] = $c2;
                }
            }
        }

        $eval = GeocodeHelper::evaluateCandidates($candidates, $oldLat, $oldLng);
        $best = $eval['best'];

        $row = [
            'id'                   => $id,
            'nama'                 => (string)$ent['nama'],
            'tipe'                 => (string)$ent['tipe'],
            'parent_nama'          => (string)$ent['parent_nama'],
            'alamat'               => (string)($ent['alamat'] ?? ''),
            'old_lat'              => $oldLat !== null ? number_format($oldLat, 7, '.', '') : '',
            'old_lng'              => $oldLng !== null ? number_format($oldLng, 7, '.', '') : '',
            'new_lat'              => $best ? number_format((float)$best['lat'], 7, '.', '') : '',
            'new_lng'              => $best ? number_format((float)$best['lng'], 7, '.', '') : '',
            'shift_km'             => $eval['shift_km'] !== null ? number_format((float)$eval['shift_km'], 3, '.', '') : '',
            'precision'            => $best ? (string)$best['precision'] : '',
            'source'               => $best ? (string)$best['source'] : '',
            'consensus_sources'    => $eval['consensus_sources'],
            'decision'             => $eval['decision'],
            'apply'                => $eval['apply'],
            'old_maps_url'         => ($oldLat !== null && $oldLng !== null) ? "https://www.google.com/maps?q={$oldLat},{$oldLng}" : '',
            'new_maps_url'         => $best ? "https://www.google.com/maps?q={$best['lat']},{$best['lng']}" : '',
            'matched_display_name' => $best ? (string)$best['display_name'] : '',
        ];

        $checkpoint[$idKey] = $row;
        file_put_contents($checkpointPath, json_encode($checkpoint, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        // Tulis CSV berkala tiap 25 baris agar progress bisa dipantau langsung
        if ($doneCount % 25 === 0) {
            $orderedSnap = array_values($checkpoint);
            usort($orderedSnap, static fn(array $a, array $b): int => ((int)$a['id']) <=> ((int)$b['id']));
            writeReportCsv($defaultCsvPath, $orderedSnap);
        }

        echo sprintf(
            "[%d/%d] #%d %-38s => %-21s apply=%-3s shift=%6skm src=%s\n",
            $doneCount,
            $total,
            $id,
            mb_strimwidth((string)$ent['nama'], 0, 38, '...'),
            $row['decision'],
            $row['apply'],
            $row['shift_km'] !== '' ? $row['shift_km'] : '-',
            $row['consensus_sources'] ?: '-'
        );
        if (function_exists('flush')) {
            flush();
        }
    }

    // Urutkan hasil sesuai ID untuk laporan CSV
    $ordered = array_values($checkpoint);
    usort($ordered, static fn(array $a, array $b): int => ((int)$a['id']) <=> ((int)$b['id']));
    $savedCsvPath = writeReportCsv($defaultCsvPath, $ordered, true);

    $summary = [];
    $applyYes = 0;
    foreach ($ordered as $r) {
        $d = $r['decision'];
        $summary[$d] = ($summary[$d] ?? 0) + 1;
        if (strtoupper($r['apply']) === 'YES') {
            $applyYes++;
        }
    }

    echo "\n=== RINGKASAN SCAN ===\n";
    foreach ($summary as $k => $v) {
        echo "  {$k}: {$v}\n";
    }
    echo "  Total siap apply (apply=YES): {$applyYes}\n";
    echo "Laporan CSV tersimpan di: {$savedCsvPath}\n";
    exit(0);
}

// =========================================================================
// TAHAP 2: --generate-migration (Buat Phinx Migration + Update Seeder)
// =========================================================================
if ($isGen) {
    $csvPath = isset($opts['csv']) && trim((string)$opts['csv']) !== ''
        ? (string)$opts['csv']
        : $defaultCsvPath;
    if (!is_file($csvPath)) {
        fwrite(STDERR, "File CSV tidak ditemukan: {$csvPath}\n");
        exit(1);
    }

    $fp = fopen($csvPath, 'rb');
    $header = fgetcsv($fp);
    if (!$header) {
        fwrite(STDERR, "Header CSV kosong.\n");
        exit(1);
    }
    // Strip UTF-8 BOM pada kolom pertama bila ada
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);
    $colIdx = array_flip($header);

    $onlyHigh = isset($opts['only-high']);
    $updates = [];
    while (($row = fgetcsv($fp)) !== false) {
        $apply = strtoupper(trim((string)($row[$colIdx['apply'] ?? -1] ?? '')));
        if ($apply !== 'YES') {
            continue;
        }
        $decision = trim((string)($row[$colIdx['decision'] ?? -1] ?? ''));
        if ($onlyHigh && $decision !== 'auto_accept_high') {
            continue;
        }
        $id = (int)($row[$colIdx['id']] ?? 0);
        $newLat = (float)($row[$colIdx['new_lat']] ?? 0);
        $newLng = (float)($row[$colIdx['new_lng']] ?? 0);
        $oldLat = (float)($row[$colIdx['old_lat']] ?? 0);
        $oldLng = (float)($row[$colIdx['old_lng']] ?? 0);

        if ($id <= 0 || !GeocodeHelper::isInIndonesia($newLat, $newLng)) {
            continue;
        }
        $updates[$id] = [
            'id'      => $id,
            'nama'    => (string)($row[$colIdx['nama']] ?? ''),
            'old_lat' => number_format($oldLat, 7, '.', ''),
            'old_lng' => number_format($oldLng, 7, '.', ''),
            'new_lat' => number_format($newLat, 7, '.', ''),
            'new_lng' => number_format($newLng, 7, '.', ''),
        ];
    }
    fclose($fp);

    if (empty($updates)) {
        echo "Tidak ada baris dengan apply=YES yang valid di CSV. Tidak ada migrasi yang dibuat.\n";
        exit(0);
    }

    // 1. Tulis file Phinx migration reversible (up & down) dengan guard id + nama agar aman lintas server
    $ts = date('YmdHis');
    $className = 'UpdateGeocodedEntitasCoords';
    $migFile = $root . "/migrations/{$ts}_update_geocoded_entitas_coords.php";

    $upLines = [];
    $downLines = [];
    foreach ($updates as $u) {
        $sqlNama = str_replace(["\\", "'", '"', '$'], ["\\\\", "\\'", '\\"', '\\$'], $u['nama']);
        $upLines[] = "        \$this->execute(\"UPDATE entitas_perusahaan SET latitude = {$u['new_lat']}, longitude = {$u['new_lng']}, updated_at = NOW() WHERE id = {$u['id']} AND nama = '{$sqlNama}'\");";
        $downLines[] = "        \$this->execute(\"UPDATE entitas_perusahaan SET latitude = {$u['old_lat']}, longitude = {$u['old_lng']}, updated_at = NOW() WHERE id = {$u['id']} AND nama = '{$sqlNama}'\");";
    }

    $migContent = "<?php\ndeclare(strict_types=1);\n\nuse Phinx\\Migration\\AbstractMigration;\n\nfinal class {$className} extends AbstractMigration\n{\n    public function up(): void\n    {\n"
        . implode("\n", $upLines)
        . "\n    }\n\n    public function down(): void\n    {\n"
        . implode("\n", $downLines)
        . "\n    }\n}\n";

    file_put_contents($migFile, $migContent);

    // 2. Perbarui seeds/entitas_perusahaan.sql berdasarkan ID
    $seedPath = $root . '/seeds/entitas_perusahaan.sql';
    $seedUpdated = 0;
    if (is_file($seedPath)) {
        $seedContent = (string)file_get_contents($seedPath);
        foreach ($updates as $u) {
            $pattern = '/(\(' . $u['id'] . ',\s*\'[^\']+\',\s*(?:NULL|\d+),\s*\'(?:[^\'\\\\]|\\\\.)*\',\s*(?:NULL|\'[^\']*\'),\s*(?:NULL|\'(?:[^\'\\\\]|\\\\.)*\'),\s*)(?:NULL|-?\d+(?:\.\d+)?)(,\s*)(?:NULL|-?\d+(?:\.\d+)?)(,\s*\d+,\s*\d+\))/';
            $replaced = preg_replace($pattern, '${1}' . $u['new_lat'] . '${2}' . $u['new_lng'] . '${3}', $seedContent, 1, $cnt);
            if ($replaced !== null && $cnt > 0) {
                $seedContent = $replaced;
                $seedUpdated++;
            }
        }
        file_put_contents($seedPath, $seedContent);
    }

    echo "Berhasil membuat migrasi Phinx: {$migFile}\n";
    echo "Total entitas diperbarui: " . count($updates) . " (seeder ter-update: {$seedUpdated})\n";
    echo "Jalankan 'php vendor/bin/phinx migrate' untuk menerapkan ke database.\n";
    exit(0);
}
