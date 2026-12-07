<?php
declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use App\PengajuanHelper;

class PengajuanHelperTest extends TestCase
{
    public function testNormalizeKontak(): void
    {
        $this->assertSame('081234567890', PengajuanHelper::normalizeKontak('0812-3456-7890'));
        $this->assertSame('081234567890', PengajuanHelper::normalizeKontak('+62 812 3456 7890'));
        $this->assertSame('081234567890', PengajuanHelper::normalizeKontak('6281234567890'));
        $this->assertSame('081234567890', PengajuanHelper::normalizeKontak('81234567890'));
        $this->assertSame('', PengajuanHelper::normalizeKontak('   '));
    }

    public function testFormatWaUrl(): void
    {
        $this->assertSame(
            'https://wa.me/6281234567890',
            PengajuanHelper::formatWaUrl('0812-3456-7890')
        );
        $this->assertSame(
            'https://wa.me/6281234567890?text=Halo%20PIC',
            PengajuanHelper::formatWaUrl('+62 812 3456 7890', 'Halo PIC')
        );
        $this->assertSame('', PengajuanHelper::formatWaUrl('   '));
    }
}
