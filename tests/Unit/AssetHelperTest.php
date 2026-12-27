<?php
declare(strict_types=1);

namespace KCB\Tests\Unit;

use PHPUnit\Framework\TestCase;

class AssetHelperTest extends TestCase
{
    public function testExistingAssetAppendsVersionAndPopulatesSriIntegrity(): void
    {
        $integrity = null;
        $url = asset('/assets/css/site.css', $integrity);

        $this->assertMatchesRegularExpression('#^/assets/css/site\.css\?v=\d+$#', $url);
        $this->assertIsString($integrity);
        $this->assertMatchesRegularExpression('#^sha384-[A-Za-z0-9+/=]+$#', $integrity);
    }

    public function testLegacyAssetPathResolvesWithCacheBustingAndSri(): void
    {
        $integrity = null;
        $url = asset('/css/site.css', $integrity);

        $this->assertMatchesRegularExpression('#^/assets/css/site\.css\?v=\d+$#', $url);
        $this->assertIsString($integrity);
        $this->assertStringStartsWith('sha384-', $integrity);
    }

    public function testMissingAssetReturnsOriginalPathAndNullIntegrity(): void
    {
        $integrity = 'stale-value';
        $url = asset('/assets/css/does-not-exist-anywhere.css', $integrity);

        $this->assertSame('/assets/css/does-not-exist-anywhere.css', $url);
        $this->assertNull($integrity);
    }

    public function testRelativeAssetPathIsNormalizedWithLeadingSlash(): void
    {
        $integrity = null;
        $url = asset('assets/css/member.css', $integrity);

        $this->assertMatchesRegularExpression('#^/assets/css/member\.css\?v=\d+$#', $url);
        $this->assertIsString($integrity);
        $this->assertStringStartsWith('sha384-', $integrity);
    }
}
