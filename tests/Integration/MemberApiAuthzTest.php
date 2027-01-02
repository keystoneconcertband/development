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

    public function testAdminAddAndEditMemberRejectsDuplicateEmailAcrossAccounts(): void
    {
        $cookies = $this->loginAs('admin@test.example', 2);

        $initialMembers = (int)self::$pdo->query('SELECT COUNT(*) FROM kcb_members')->fetchColumn();

        // Adding a new member with an existing member's email (different casing) must fail without creating a duplicate
        $dupAdd = $this->httpRequest('POST', '/members/api/members.php', [
            'cookies' => $cookies,
            'form' => [
                'type' => 'add',
                'firstName' => 'Duplicate',
                'lastName' => 'Person',
                'address1' => '999 Test Ave',
                'city' => 'Mechanicsburg',
                'zip' => '17055',
                'email' => ['MUSICIAN@test.example'],
                'instrument' => ['clarinet'],
            ],
        ]);
        $this->assertSame(200, $dupAdd['status']);
        $this->assertSame(
            'The email address "MUSICIAN@test.example" is already associated with another member account.',
            json_decode($dupAdd['body'], true)
        );
        $this->assertSame($initialMembers, (int)self::$pdo->query('SELECT COUNT(*) FROM kcb_members')->fetchColumn());

        // Editing member 1 to use member 2's email must fail
        $dupEdit = $this->httpRequest('POST', '/members/api/members.php', [
            'cookies' => $cookies,
            'form' => [
                'type' => 'edit',
                'uid' => '1',
                'firstName' => 'Alex',
                'lastName' => 'Musician',
                'address1' => '100 Band Way',
                'city' => 'Mechanicsburg',
                'zip' => '17055',
                'email' => ['admin@test.example'],
                'instrument' => ['clarinet'],
            ],
        ]);
        $this->assertSame(200, $dupEdit['status']);
        $this->assertSame(
            'The email address "admin@test.example" is already associated with another member account.',
            json_decode($dupEdit['body'], true)
        );

        // Adding a member with a unique email succeeds
        $validAdd = $this->httpRequest('POST', '/members/api/members.php', [
            'cookies' => $cookies,
            'form' => [
                'type' => 'add',
                'firstName' => 'Taylor',
                'lastName' => 'Unique',
                'address1' => '500 Band Way',
                'city' => 'Mechanicsburg',
                'zip' => '17055',
                'email' => ['taylor.unique@test.example'],
                'instrument' => ['flute'],
            ],
        ]);
        $this->assertSame(200, $validAdd['status']);
        $this->assertSame('success', json_decode($validAdd['body'], true));
        $this->assertSame($initialMembers + 1, (int)self::$pdo->query('SELECT COUNT(*) FROM kcb_members')->fetchColumn());
    }
}
