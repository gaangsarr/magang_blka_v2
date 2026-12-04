<?php
declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use App\GeocodeHelper;

class GeocodeHelperTest extends TestCase
{
    public function testCleanIndonesianAddressStripsNoise(): void
    {
        $raw = 'Jl. Laboratorium No.1, RT.7/RW.1, Kel. Duren Tiga, Kec. Pancoran, Kota Jakarta Selatan, DKI Jakarta 12760';
        $clean = GeocodeHelper::cleanIndonesianAddress($raw);

        $this->assertStringContainsString('Jalan Laboratorium No.1', $clean);
        $this->assertStringNotContainsString('RT.7', $clean);
        $this->assertStringNotContainsString('12760', $clean);
        $this->assertSame('Jakarta Selatan', GeocodeHelper::extractCityHint($raw));
    }

    public function testClassifyPrecisionDistinguishesLevels(): void
    {
        $this->assertSame('high', GeocodeHelper::classifyPrecision('nominatim_poi', ['class' => 'office', 'type' => 'company']));
        $this->assertSame('medium', GeocodeHelper::classifyPrecision('nominatim_addr', ['class' => 'highway', 'type' => 'primary']));
        $this->assertSame('low', GeocodeHelper::classifyPrecision('nominatim_addr', ['class' => 'boundary', 'type' => 'administrative']));

        $this->assertSame('high', GeocodeHelper::classifyPrecision('photon', ['osm_key' => 'building', 'type' => 'house']));
        $this->assertSame('medium', GeocodeHelper::classifyPrecision('photon', ['osm_key' => 'highway', 'type' => 'street']));
        $this->assertSame('low', GeocodeHelper::classifyPrecision('photon', ['osm_key' => 'place', 'type' => 'city']));

        $this->assertSame('high', GeocodeHelper::classifyPrecision('arcgis', ['Addr_type' => 'POI', 'score' => 92]));
        $this->assertSame('medium', GeocodeHelper::classifyPrecision('arcgis', ['Addr_type' => 'StreetName', 'score' => 88]));
        $this->assertSame('low', GeocodeHelper::classifyPrecision('arcgis', ['Addr_type' => 'Locality', 'score' => 99]));
        $this->assertSame('low', GeocodeHelper::classifyPrecision('arcgis', ['Addr_type' => 'POI', 'score' => 60]));
    }

    public function testEvaluateCandidatesAppliesQualityGateAndConsensus(): void
    {
        // 1. Tolak low precision (pusat kota) agar tidak merusak koordinat lama
        $lowOnly = GeocodeHelper::evaluateCandidates([
            ['source' => 'nominatim_addr', 'lat' => -6.2000, 'lng' => 106.8200, 'precision' => 'low', 'display_name' => 'Jakarta'],
        ], -6.2433, 106.8019);
        $this->assertSame('low_precision_skipped', $lowOnly['decision']);
        $this->assertSame('NO', $lowOnly['apply']);

        // 2. Konsensus 2 sumber berbeda (< 1 km) & geser wajar (~2 km) => auto_accept_high
        $consensus = GeocodeHelper::evaluateCandidates([
            ['source' => 'nominatim_poi', 'lat' => -6.2600, 'lng' => 106.8019, 'precision' => 'high', 'display_name' => 'PLN Office'],
            ['source' => 'photon', 'lat' => -6.2605, 'lng' => 106.8021, 'precision' => 'medium', 'display_name' => 'Jalan PLN'],
        ], -6.2433, 106.8019);
        $this->assertSame('auto_accept_high', $consensus['decision']);
        $this->assertSame('YES', $consensus['apply']);
        $this->assertSame('nominatim_poi', $consensus['best']['source']);

        // 3. Loncat > 25 km (mis. salah kota) => needs_review & apply=NO
        $jump = GeocodeHelper::evaluateCandidates([
            ['source' => 'arcgis', 'lat' => -6.9175, 'lng' => 107.6191, 'precision' => 'high', 'display_name' => 'Bandung'],
        ], -6.2433, 106.8019);
        $this->assertSame('needs_review', $jump['decision']);
        $this->assertSame('NO', $jump['apply']);

        // 4. Selisih < 0.15 km => unchanged
        $same = GeocodeHelper::evaluateCandidates([
            ['source' => 'nominatim_poi', 'lat' => -6.2434, 'lng' => 106.8019, 'precision' => 'high', 'display_name' => 'PLN Pusat'],
        ], -6.2433, 106.8019);
        $this->assertSame('unchanged', $same['decision']);
        $this->assertSame('NO', $same['apply']);

        // 5. Luar Indonesia => not_found
        $foreign = GeocodeHelper::evaluateCandidates([
            ['source' => 'arcgis', 'lat' => 35.6762, 'lng' => 139.6503, 'precision' => 'high', 'display_name' => 'Tokyo'],
        ], -6.2433, 106.8019);
        $this->assertSame('not_found', $foreign['decision']);
        $this->assertSame('NO', $foreign['apply']);
    }
}
