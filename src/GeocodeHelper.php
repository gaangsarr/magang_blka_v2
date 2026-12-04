<?php
declare(strict_types=1);

namespace App;

/**
 * Pure helper untuk normalisasi alamat Indonesia, klasifikasi tingkat presisi hasil geocoding,
 * perhitungan Haversine, dan Quality Gate konsensus anti-regresi koordinat kantor PLN.
 */
class GeocodeHelper
{
    public const INDO_MIN_LAT = -11.5;
    public const INDO_MAX_LAT = 6.5;
    public const INDO_MIN_LNG = 94.5;
    public const INDO_MAX_LNG = 141.5;

    public const UNCHANGED_MAX_KM = 0.15;
    public const AUTO_ACCEPT_MAX_KM = 25.0;
    public const CONSENSUS_MAX_KM = 1.0;

    public static function isInIndonesia(float $lat, float $lng): bool
    {
        if ($lat == 0.0 && $lng == 0.0) {
            return false;
        }
        return $lat >= self::INDO_MIN_LAT
            && $lat <= self::INDO_MAX_LAT
            && $lng >= self::INDO_MIN_LNG
            && $lng <= self::INDO_MAX_LNG;
    }

    public static function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return $r * 2.0 * asin(min(1.0, sqrt($a)));
    }

    /**
     * Bersihkan noise alamat Indonesia (RT/RW, Gedung, Lantai, Blok, Km, kode pos)
     * agar geocoder OSM/Photon/ArcGIS tidak gagal karena token terlalu spesifik.
     */
    public static function cleanIndonesianAddress(string $alamat): string
    {
        $s = trim($alamat);
        if ($s === '') {
            return '';
        }

        // Hapus RT/RW seperti "RT.11/RW.4", "RT 01 / RW 09", "RT. 01"
        $s = preg_replace('/\bRT\.?\s*\d+\s*(?:\/\s*RW\.?\s*\d+)?/i', '', $s) ?? $s;
        $s = preg_replace('/\bRW\.?\s*\d+/i', '', $s) ?? $s;
        // Hapus gedung / lantai / kav / blok / km
        $s = preg_replace('/\b(?:Gedung|Lantai|Lt\.?|Blok|Kav\.?|Komplek|Kompleks)\s+[A-Za-z0-9\-\/]+(?:\s*&\s*\d+)?/i', '', $s) ?? $s;
        $s = preg_replace('/\bKm\.?\s*\d+(?:[.,]\d+)?/i', '', $s) ?? $s;
        // Normalisasi singkatan jalan & administratif
        $s = preg_replace('/\bJl\.?\s+/i', 'Jalan ', $s) ?? $s;
        $s = preg_replace('/\bJend\.?\s+/i', 'Jenderal ', $s) ?? $s;
        $s = preg_replace('/\bKec\.?\s+/i', '', $s) ?? $s;
        $s = preg_replace('/\bKel\.?\s+/i', '', $s) ?? $s;
        $s = preg_replace('/\bKab\.?\s+/i', 'Kabupaten ', $s) ?? $s;
        // Hapus kode pos 5 digit
        $s = preg_replace('/\b\d{5}\b/', '', $s) ?? $s;
        // Rapikan koma & spasi berlebih
        $s = preg_replace('/\s*,\s*(?:,\s*)+/', ', ', $s) ?? $s;
        $s = preg_replace('/\s+/', ' ', $s) ?? $s;
        $s = trim($s, " ,.-");

        return $s;
    }

    /**
     * Ekstrak petunjuk kota/kabupaten terakhir dari alamat untuk mempersempit pencarian POI.
     */
    public static function extractCityHint(string $alamat): string
    {
        if (preg_match('/\b(?:Kota|Kabupaten|Kab\.?)\s+([A-Za-z\s]{3,30}?)(?:,|\d|$)/i', $alamat, $m)) {
            return trim($m[1]);
        }
        $clean = self::cleanIndonesianAddress($alamat);
        $parts = array_values(array_filter(array_map('trim', explode(',', $clean))));
        if (count($parts) >= 2) {
            // Biasanya bagian ke-2 dari belakang adalah kota/kabupaten sebelum provinsi
            return $parts[count($parts) - 2];
        }
        return $parts[0] ?? '';
    }

    /**
     * Susun daftar query terurut untuk 4 lapis pencarian gratis.
     * @return array{poi_query: string, clean_address: string, short_address: string}
     */
    public static function buildQueryCandidates(string $nama, string $alamat): array
    {
        $cleanAddr = self::cleanIndonesianAddress($alamat);
        $cityHint = self::extractCityHint($alamat);

        $poiQuery = trim($nama);
        if ($cityHint !== '' && stripos($poiQuery, $cityHint) === false) {
            $poiQuery .= ' ' . $cityHint;
        }
        $poiQuery .= ', Indonesia';

        // Alamat ringkas: ambil bagian jalan pertama + 2 bagian belakang (kota/provinsi)
        $parts = array_values(array_filter(array_map('trim', explode(',', $cleanAddr))));
        if (count($parts) > 3) {
            $shortAddr = implode(', ', [$parts[0], $parts[count($parts) - 2], $parts[count($parts) - 1]]);
        } else {
            $shortAddr = $cleanAddr;
        }

        return [
            'poi_query'     => $poiQuery,
            'clean_address' => $cleanAddr !== '' ? ($cleanAddr . ', Indonesia') : '',
            'short_address' => $shortAddr !== '' ? ($shortAddr . ', Indonesia') : '',
        ];
    }

    /**
     * Klasifikasi tingkat presisi hasil geocoder agar titik pusat kota/provinsi TIDAK menimpa koordinat lama.
     * @return 'high'|'medium'|'low'
     */
    public static function classifyPrecision(string $source, array $meta): string
    {
        if ($source === 'nominatim_poi' || $source === 'nominatim_addr') {
            $class = strtolower((string)($meta['class'] ?? ''));
            $type = strtolower((string)($meta['type'] ?? ''));
            $addresstype = strtolower((string)($meta['addresstype'] ?? ''));

            if (in_array($class, ['office', 'building', 'amenity', 'shop', 'power', 'industrial', 'tourism'], true)
                || in_array($type, ['house', 'building', 'office', 'company', 'government', 'substation'], true)) {
                return 'high';
            }
            if ($class === 'highway' || in_array($addresstype, ['road', 'building', 'house', 'office', 'amenity'], true)) {
                return 'medium';
            }
            return 'low';
        }

        if ($source === 'photon') {
            $type = strtolower((string)($meta['type'] ?? ''));
            $osmKey = strtolower((string)($meta['osm_key'] ?? ''));
            if (in_array($type, ['house', 'building'], true)
                || in_array($osmKey, ['office', 'building', 'amenity', 'power', 'shop'], true)) {
                return 'high';
            }
            if ($type === 'street' || $osmKey === 'highway') {
                return 'medium';
            }
            return 'low';
        }

        if ($source === 'arcgis') {
            $addrType = strtolower((string)($meta['Addr_type'] ?? ''));
            $score = (float)($meta['score'] ?? 0);
            if ($score < 75.0) {
                return 'low';
            }
            if (in_array($addrType, ['poi', 'pointaddress', 'subaddress', 'streetaddress', 'streetaddressrange'], true)) {
                return 'high';
            }
            if (in_array($addrType, ['streetname', 'streetint'], true)) {
                return 'medium';
            }
            return 'low';
        }

        return 'low';
    }

    /**
     * Evaluasi kandidat dari berbagai sumber gratis dengan Quality Gate & Consensus Check.
     *
     * @param array<int, array{source: string, lat: float, lng: float, precision: string, display_name: string}> $candidates
     * @return array{
     *   decision: string,
     *   apply: string,
     *   best: ?array{source: string, lat: float, lng: float, precision: string, display_name: string},
     *   shift_km: ?float,
     *   consensus_sources: string
     * }
     */
    public static function evaluateCandidates(array $candidates, ?float $oldLat, ?float $oldLng): array
    {
        if (empty($candidates)) {
            return [
                'decision'          => 'not_found',
                'apply'             => 'NO',
                'best'              => null,
                'shift_km'          => null,
                'consensus_sources' => '',
            ];
        }

        // Filter kandidat valid dalam batas Indonesia
        $inIndo = array_values(array_filter(
            $candidates,
            static fn(array $c): bool => self::isInIndonesia((float)$c['lat'], (float)$c['lng'])
        ));

        if (empty($inIndo)) {
            return [
                'decision'          => 'not_found',
                'apply'             => 'NO',
                'best'              => null,
                'shift_km'          => null,
                'consensus_sources' => '',
            ];
        }

        // Pisahkan kandidat presisi tinggi/sedang dari kandidat presisi rendah (pusat kota/provinsi)
        $usable = array_values(array_filter(
            $inIndo,
            static fn(array $c): bool => in_array($c['precision'], ['high', 'medium'], true)
        ));

        if (empty($usable)) {
            $fallback = $inIndo[0];
            $shift = ($oldLat !== null && $oldLng !== null)
                ? round(self::haversineKm($oldLat, $oldLng, (float)$fallback['lat'], (float)$fallback['lng']), 3)
                : null;
            return [
                'decision'          => 'low_precision_skipped',
                'apply'             => 'NO',
                'best'              => $fallback,
                'shift_km'          => $shift,
                'consensus_sources' => $fallback['source'],
            ];
        }

        // Cari pasangan konsensus lintas sumber berbeda dengan jarak <= CONSENSUS_MAX_KM (1 km)
        $bestConsensusGroup = [];
        foreach ($usable as $i => $ci) {
            $group = [$ci];
            $seenSources = [$ci['source'] => true];
            foreach ($usable as $j => $cj) {
                if ($i === $j || isset($seenSources[$cj['source']])) {
                    continue;
                }
                if (self::haversineKm((float)$ci['lat'], (float)$ci['lng'], (float)$cj['lat'], (float)$cj['lng']) <= self::CONSENSUS_MAX_KM) {
                    $group[] = $cj;
                    $seenSources[$cj['source']] = true;
                }
            }
            if (count($group) > count($bestConsensusGroup)) {
                $bestConsensusGroup = $group;
            }
        }

        $hasConsensus = count($bestConsensusGroup) >= 2;

        // Pilih kandidat terbaik: prioritas konsensus + presisi 'high', lalu terdekat dengan koordinat lama bila ada
        $pool = $hasConsensus ? $bestConsensusGroup : $usable;
        usort($pool, static function (array $a, array $b) use ($oldLat, $oldLng): int {
            $pRank = ['high' => 1, 'medium' => 2, 'low' => 3];
            $pa = $pRank[$a['precision']] ?? 3;
            $pb = $pRank[$b['precision']] ?? 3;
            if ($pa !== $pb) {
                return $pa <=> $pb;
            }
            if ($oldLat !== null && $oldLng !== null) {
                $da = self::haversineKm($oldLat, $oldLng, (float)$a['lat'], (float)$a['lng']);
                $db = self::haversineKm($oldLat, $oldLng, (float)$b['lat'], (float)$b['lng']);
                return $da <=> $db;
            }
            return 0;
        });

        $best = $pool[0];
        $consensusSources = implode('+', array_values(array_unique(array_column($pool, 'source'))));

        $shiftKm = ($oldLat !== null && $oldLng !== null && ($oldLat != 0.0 || $oldLng != 0.0))
            ? round(self::haversineKm($oldLat, $oldLng, (float)$best['lat'], (float)$best['lng']), 3)
            : null;

        if ($shiftKm !== null && $shiftKm < self::UNCHANGED_MAX_KM) {
            return [
                'decision'          => 'unchanged',
                'apply'             => 'NO',
                'best'              => $best,
                'shift_km'          => $shiftKm,
                'consensus_sources' => $consensusSources,
            ];
        }

        if ($shiftKm !== null && $shiftKm > self::AUTO_ACCEPT_MAX_KM) {
            return [
                'decision'          => 'needs_review',
                'apply'             => 'NO',
                'best'              => $best,
                'shift_km'          => $shiftKm,
                'consensus_sources' => $consensusSources,
            ];
        }

        $decision = $hasConsensus ? 'auto_accept_high' : 'auto_accept_medium';
        return [
            'decision'          => $decision,
            'apply'             => 'YES',
            'best'              => $best,
            'shift_km'          => $shiftKm,
            'consensus_sources' => $consensusSources,
        ];
    }
}
