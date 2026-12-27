<?php
declare(strict_types=1);

namespace KCB\Tests\Integration;

class HealthEndpointTest extends IntegrationTestCase
{
    public function testApiHealthEndpointReturnsHealthyJsonAndNoCacheHeaders(): void
    {
        $res = $this->httpRequest('GET', '/api/health.php');

        $this->assertSame(200, $res['status']);
        $cacheControl = strtolower(implode('; ', $res['headers']['cache-control'] ?? []));
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);

        $payload = json_decode($res['body'], true);
        $this->assertIsArray($payload);
        $this->assertSame('healthy', $payload['status'] ?? null);
    }

    public function testHealthJsonOnLocalDevHostAndWithCronKey(): void
    {
        $res = $this->httpRequest('GET', '/health.php?format=json', [
            'headers' => ['Host' => 'www.keystoneconcertband.com'],
        ]);

        $this->assertSame(200, $res['status']);
        $payload = json_decode($res['body'], true);
        $this->assertIsArray($payload);
        $this->assertSame('healthy', $payload['status'] ?? null);
        // Built-in test server binds 127.0.0.1, which health.php treats as local dev
        $this->assertSame(PHP_VERSION, $payload['checks']['php']['version'] ?? null);
        $this->assertSame('kcb_test', $payload['checks']['database']['database'] ?? null);
    }

    public function testHealthJsonRevealsDetailsWithValidCronKey(): void
    {
        $res = $this->httpRequest('GET', '/health.php?format=json&key=kcb-integration-cron-secret', [
            'headers' => ['Host' => 'www.keystoneconcertband.com'],
        ]);

        $this->assertSame(200, $res['status']);
        $payload = json_decode($res['body'], true);
        $this->assertIsArray($payload);
        $this->assertSame('healthy', $payload['status'] ?? null);
        $this->assertSame(PHP_VERSION, $payload['checks']['php']['version'] ?? null);
        $this->assertNotSame('Protected', $payload['checks']['database']['host'] ?? null);
        $this->assertNotSame('Protected', $payload['checks']['database']['database'] ?? null);
    }
}
