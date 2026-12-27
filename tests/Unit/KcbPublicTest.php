<?php
declare(strict_types=1);

namespace KCB\Tests\Unit;

use KcbBase;
use KCBPublic;
use KCBPublicDb;
use PHPUnit\Framework\TestCase;

class KcbPublicTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $originalSession = [];
    /** @var array<string, mixed> */
    private array $originalServer = [];

    protected function setUp(): void
    {
        $this->originalSession = $_SESSION ?? [];
        $this->originalServer = $_SERVER;
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_HOST'] = 'www.keystoneconcertband.com';
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->originalSession;
        $_SERVER = $this->originalServer;
    }

    public function testValidateFormSubmissionRejectsInvalidCsrfAndSpamChecks(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $db = $this->createMock(KCBPublicDb::class);
        $public = new KCBPublic($kcb, $db);

        $_SESSION['join_csrf'] = 'expected-token';

        // Missing/wrong CSRF token
        $this->assertSame(
            'Invalid form submission.',
            $public->validateFormSubmission(['csrf_token' => 'wrong'], 'join_csrf')
        );

        // Honeypot filled
        $this->assertSame(
            'Invalid request.',
            $public->validateFormSubmission([
                'csrf_token' => 'expected-token',
                'honeypot' => 'bot-value',
            ], 'join_csrf')
        );

        // Missing jsCheck
        $this->assertSame(
            'Please enable JavaScript to submit this form.',
            $public->validateFormSubmission([
                'csrf_token' => 'expected-token',
                'jsCheck' => '',
            ], 'join_csrf')
        );

        // Submitted too quickly (< min seconds)
        $this->assertSame(
            'Please take a moment to complete the form before submitting.',
            $public->validateFormSubmission([
                'csrf_token' => 'expected-token',
                'jsCheck' => 'enabled',
                'formCreatedAt' => (string)time(),
            ], 'join_csrf')
        );
    }

    public function testValidateFormSubmissionPassesWithValidTokenAndTiming(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $db = $this->createMock(KCBPublicDb::class);
        $public = new KCBPublic($kcb, $db);

        $_SESSION['book_csrf'] = 'valid-token-123';

        $result = $public->validateFormSubmission([
            'csrf_token' => 'valid-token-123',
            'honeypot' => '',
            'jsCheck' => 'enabled',
            'formCreatedAt' => (string)(time() - 10),
        ], 'book_csrf');

        $this->assertSame('', $result);
    }

    public function testSendBookingRequestEmailFormatsHtmlAndReturnsSuccess(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $kcb->expects($this->once())
            ->method('sendEmail')
            ->with(
                $this->anything(),
                $this->stringContains('Event Organizer'),
                $this->isType('string'),
                true,
                $this->anything(),
                'organizer@example.org',
                'Event Organizer'
            )
            ->willReturn(true);
        $db = $this->createMock(KCBPublicDb::class);
        $public = new KCBPublic($kcb, $db);

        $succeeded = $public->sendBookingRequestEmail([
            'txtName' => 'Event Organizer',
            'txtEmail' => 'organizer@example.org',
            'txtPhone' => '717-555-0144',
            'txtComments' => 'Outdoor summer concert inquiry.',
        ]);

        $this->assertSame('success', $succeeded);
    }

    public function testSendBookingRequestEmailReturnsFailureMessageWhenMailerFails(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $kcb->expects($this->once())->method('sendEmail')->willReturn(false);
        $db = $this->createMock(KCBPublicDb::class);
        $public = new KCBPublic($kcb, $db);

        $failed = $public->sendBookingRequestEmail([
            'txtName' => 'Event Organizer',
            'txtEmail' => 'invalid-email',
            'txtPhone' => '',
            'txtComments' => '',
        ]);

        $this->assertSame('Unable to send email. Please try again later.', $failed);
    }
}
