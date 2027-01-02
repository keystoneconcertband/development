<?php
declare(strict_types=1);

namespace KCB\Tests\Integration;

class BookAndJoinApiTest extends IntegrationTestCase
{
    public function testBookApiRejectsGetAndMissingCsrfAndAcceptsValidSubmission(): void
    {
        $getRes = $this->httpRequest('GET', '/api/book.php');
        $this->assertSame(200, $getRes['status']);
        $this->assertSame('invalid_request', json_decode($getRes['body'], true));

        $noCsrf = $this->httpRequest('POST', '/api/book.php', [
            'form' => ['txtName' => 'Test User'],
        ]);
        $this->assertSame('Invalid form submission.', json_decode($noCsrf['body'], true));

        // Fetch book.php to obtain session cookie + CSRF token
        $formPage = $this->httpRequest('GET', '/book.php');
        $this->assertSame(200, $formPage['status']);
        $this->assertMatchesRegularExpression('/name="csrf_token"\s+value="([a-f0-9]+)"/i', $formPage['body'], 'CSRF token not found in book.php');
        preg_match('/name="csrf_token"\s+value="([a-f0-9]+)"/i', $formPage['body'], $m);
        $csrfToken = $m[1];

        $submit = $this->httpRequest('POST', '/api/book.php', [
            'cookies' => $formPage['cookies'],
            'form' => [
                'csrf_token' => $csrfToken,
                'honeypot' => '',
                'jsCheck' => 'enabled',
                'formCreatedAt' => (string)(time() - 10),
                'txtName' => 'Festival Organizer',
                'txtPhone' => '7175550133',
                'txtEmail' => 'organizer@test.example',
                'txtComments' => 'July concert inquiry',
            ],
        ]);

        $this->assertSame(200, $submit['status']);
        $this->assertSame('success', json_decode($submit['body'], true));
    }

    public function testJoinApiRejectsGetAndPersistsValidPendingMemberThenBlocksDuplicates(): void
    {
        $getRes = $this->httpRequest('GET', '/api/join.php');
        $this->assertSame(200, $getRes['status']);
        $this->assertSame('invalid_request', json_decode($getRes['body'], true));

        $formPage = $this->httpRequest('GET', '/join.php');
        $this->assertSame(200, $formPage['status']);
        $this->assertMatchesRegularExpression('/name="csrf_token"\s+value="([a-f0-9]+)"/i', $formPage['body'], 'CSRF token not found in join.php');
        preg_match('/name="csrf_token"\s+value="([a-f0-9]+)"/i', $formPage['body'], $m);
        $csrfToken = $m[1];

        $submit = $this->httpRequest('POST', '/api/join.php', [
            'cookies' => $formPage['cookies'],
            'form' => [
                'csrf_token' => $csrfToken,
                'honeypot' => '',
                'jsCheck' => 'enabled',
                'formCreatedAt' => (string)(time() - 10),
                'txtName' => 'Dana Newcomer',
                'txtPhone' => '7175550155',
                'txtEmail' => 'dana.newcomer@test.example',
                'txtPlayLength' => '6 years',
                'chkInstrument' => ['clarinet'],
            ],
        ]);

        $this->assertSame(200, $submit['status']);
        $this->assertSame('success', json_decode($submit['body'], true));

        $stmt = self::$pdo->prepare(
            'SELECT m.accountType, m.firstName, m.lastName, m.disabled, e.email_hash
             FROM kcb_members m
             JOIN kcb_email_address e ON e.member_uid = m.UID
             WHERE e.email_address = :email'
        );
        $stmt->execute(['email' => 'dana.newcomer@test.example']);
        $row = $stmt->fetch();

        $this->assertIsArray($row);
        $this->assertSame(3, (int)$row['accountType']);
        $this->assertSame('Dana', $row['firstName']);
        $this->assertSame('Newcomer', $row['lastName']);
        $this->assertSame(0, (int)$row['disabled']);
        $this->assertSame(hash('sha256', 'dana.newcomer@test.example'), $row['email_hash']);

        // Second submission with the same pending email (case-insensitive) is blocked as duplicate
        $dupSubmit = $this->httpRequest('POST', '/api/join.php', [
            'cookies' => $formPage['cookies'],
            'form' => [
                'csrf_token' => $csrfToken,
                'honeypot' => '',
                'jsCheck' => 'enabled',
                'formCreatedAt' => (string)(time() - 10),
                'txtName' => 'Dana Newcomer',
                'txtPhone' => '7175550155',
                'txtEmail' => 'DANA.NEWCOMER@TEST.EXAMPLE',
                'txtPlayLength' => '6 years',
                'chkInstrument' => ['clarinet'],
            ],
        ]);

        $this->assertSame(
            'Looks like you already submitted a request to join.',
            json_decode($dupSubmit['body'], true)
        );
    }
}
