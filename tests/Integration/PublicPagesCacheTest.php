<?php
declare(strict_types=1);

namespace KCB\Tests\Integration;

class PublicPagesCacheTest extends IntegrationTestCase
{
    public function testAnonymousPublicPagesReturn200WithCacheHeadersAndNoSessionCookie(): void
    {
        $pages = [
            '/index.php',
            '/concerts.php',
            '/conductors.php',
            '/donate.php',
            '/roster.php',
            '/music.php',
            '/privacy.php',
        ];

        foreach ($pages as $path) {
            $res = $this->httpRequest('GET', $path);
            $this->assertSame(200, $res['status'], "Expected HTTP 200 for {$path}");
            $this->assertStringNotContainsString('Fatal error', $res['body'], "Unexpected PHP Fatal error on {$path}");
            $this->assertStringNotContainsString('Uncaught ', $res['body'], "Unexpected uncaught exception on {$path}");

            $cacheControl = strtolower(implode('; ', $res['headers']['cache-control'] ?? []));
            $this->assertStringContainsString('public', $cacheControl, "Missing public Cache-Control on {$path}");
            $this->assertStringContainsString('max-age=3600', $cacheControl, "Missing max-age=3600 on {$path}");
            $this->assertArrayNotHasKey('set-cookie', $res['headers'], "Public page {$path} should not set session cookies");
        }
    }

    public function testPublicPagesRenderSeededDatabaseContent(): void
    {
        $home = $this->httpRequest('GET', '/index.php');
        $this->assertStringContainsString('Rehearsal Reminder', $home['body']);
        $this->assertStringContainsString('/concerts.php', $home['body']);

        $concerts = $this->httpRequest('GET', '/concerts.php');
        $this->assertStringContainsString('Upcoming Summer Concert', $concerts['body']);
    }

    public function testLegacyMembersPageReturns301RedirectToRoster(): void
    {
        $res = $this->httpRequest('GET', '/members.php');
        $this->assertSame(301, $res['status']);
        $location = $res['headers']['location'][0] ?? '';
        $this->assertSame('/roster.php', $location);
    }
}
