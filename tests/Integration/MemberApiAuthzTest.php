<?php
declare(strict_types=1);

namespace KCB\Tests\Integration;

class MemberApiAuthzTest extends IntegrationTestCase
{
    /**
     * @return array<string, string>
     */
    private function loginAs(string $email, int $uid): array
    {
        $this->httpRequest('POST', '/api/auth.php', [
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            'body' => json_encode(['email' => $email]),
        ]);

        $stmt = self::$pdo->prepare('SELECT auth_cd FROM kcb_login_cd WHERE KCB_Members_UID = :uid');
        $stmt->execute(['uid' => $uid]);
        $otp = (string)$stmt->fetchColumn();

        $step2 = $this->httpRequest('POST', '/api/auth.php', [
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            'body' => json_encode([
                'email' => $email,
                'auth_cd' => $otp,
                'auth_remember' => false,
            ]),
        ]);

        $this->assertSame(200, $step2['status']);
        $this->assertArrayHasKey('PHPSESSID', $step2['cookies']);
        return $step2['cookies'];
    }

    public function testUnauthenticatedRequestsRedirectToReauth(): void
    {
        foreach (['/members/api/members.php', '/members/api/loginStats.php', '/members/api/music.php'] as $path) {
            $res = $this->httpRequest('GET', $path);
            $this->assertSame(302, $res['status'], "Expected 302 redirect on unauthenticated {$path}");
            $location = $res['headers']['location'][0] ?? '';
            $this->assertStringContainsString('/members/reauth.php', $location);
        }
    }

    public function testRegularMusicianCanQueryRosterButIsDeniedAdminStats(): void
    {
        $cookies = $this->loginAs('musician@test.example', 1);

        $roster = $this->httpRequest('GET', '/members/api/members.php?instrument=all', [
            'cookies' => $cookies,
        ]);
        $this->assertSame(200, $roster['status']);
        $rosterData = json_decode($roster['body'], true);
        $this->assertIsArray($rosterData);

        $stats = $this->httpRequest('GET', '/members/api/loginStats.php', [
            'cookies' => $cookies,
        ]);
        $this->assertSame(302, $stats['status']);
        $location = $stats['headers']['location'][0] ?? '';
        $this->assertStringContainsString('/members/adminAccess.php', $location);
    }

    public function testAdminCanFetchLoginStats(): void
    {
        $cookies = $this->loginAs('admin@test.example', 2);

        $stats = $this->httpRequest('GET', '/members/api/loginStats.php', [
            'cookies' => $cookies,
        ]);
        $this->assertSame(200, $stats['status']);
        $payload = json_decode($stats['body'], true);
        $this->assertIsArray($payload);
        $this->assertNotEmpty($payload);
    }
}
