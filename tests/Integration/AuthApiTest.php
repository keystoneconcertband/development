<?php
declare(strict_types=1);

namespace KCB\Tests\Integration;

class AuthApiTest extends IntegrationTestCase
{
    public function testAuthApiRejectsMissingAndUnknownEmails(): void
    {
        $missing = $this->httpRequest('POST', '/api/auth.php', [
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            'body' => json_encode(['email' => '']),
        ]);
        $this->assertSame(200, $missing['status']);
        $missingJson = json_decode($missing['body'], true);
        $this->assertSame('invalid_request', $missingJson['status'] ?? null);

        $unknown = $this->httpRequest('POST', '/api/auth.php', [
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            'body' => json_encode(['email' => 'nobody@test.example']),
        ]);
        $unknownJson = json_decode($unknown['body'], true);
        $this->assertSame('invalid', $unknownJson['status'] ?? null);

        $auditCount = (int)self::$pdo->query("SELECT COUNT(*) FROM kcb_logon_audit WHERE logonValue = 'nobody@test.example'")->fetchColumn();
        $this->assertGreaterThanOrEqual(1, $auditCount);
    }

    public function testAuthApiIssuesOtpAndVerifiesWithOpenRedirectProtection(): void
    {
        $step1 = $this->httpRequest('POST', '/api/auth.php', [
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            'body' => json_encode(['email' => 'musician@test.example']),
        ]);

        $step1Json = json_decode($step1['body'], true);
        $this->assertSame('auth_required', $step1Json['status'] ?? null);
        $this->assertSame(60, $step1Json['cooldown'] ?? null);

        $stmt = self::$pdo->prepare('SELECT auth_cd FROM kcb_login_cd WHERE KCB_Members_UID = 1');
        $stmt->execute();
        $otp = (string)$stmt->fetchColumn();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $otp);

        // Verify with malicious external redirect -> must sanitize to /members/index.php
        $step2 = $this->httpRequest('POST', '/api/auth.php', [
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            'body' => json_encode([
                'email' => 'musician@test.example',
                'auth_cd' => $otp,
                'auth_remember' => false,
                'redirect' => 'https://evil.example/phish',
            ]),
        ]);

        $step2Json = json_decode($step2['body'], true);
        $this->assertSame('valid', $step2Json['status'] ?? null);
        $this->assertSame('/members/index.php', $step2Json['redirect'] ?? null);
        $this->assertArrayHasKey('PHPSESSID', $step2['cookies']);

        // Confirm authenticated session accesses /members/index.php cleanly
        $memberHome = $this->httpRequest('GET', '/members/index.php', [
            'cookies' => $step2['cookies'],
        ]);
        $this->assertSame(200, $memberHome['status']);
    }

    public function testAuthApiPreservesSafeRelativeMemberRedirect(): void
    {
        $this->httpRequest('POST', '/api/auth.php', [
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            'body' => json_encode(['email' => 'musician@test.example']),
        ]);

        $otp = (string)self::$pdo->query('SELECT auth_cd FROM kcb_login_cd WHERE KCB_Members_UID = 1')->fetchColumn();

        $step2 = $this->httpRequest('POST', '/api/auth.php', [
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            'body' => json_encode([
                'email' => 'musician@test.example',
                'auth_cd' => $otp,
                'auth_remember' => false,
                'redirect' => '/members/music.php',
            ]),
        ]);

        $step2Json = json_decode($step2['body'], true);
        $this->assertSame('valid', $step2Json['status'] ?? null);
        $this->assertSame('/members/music.php', $step2Json['redirect'] ?? null);
    }
}
