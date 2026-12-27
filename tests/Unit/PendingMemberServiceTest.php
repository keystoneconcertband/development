<?php
declare(strict_types=1);

namespace KCB\Tests\Unit;

use ExchangeContactService;
use KcbBase;
use KcbLogger;
use MemberDB;
use PendingMemberService;
use PHPUnit\Framework\TestCase;

class PendingMemberServiceTest extends TestCase
{
    private string $tempLogDir = '';

    protected function setUp(): void
    {
        $this->tempLogDir = sys_get_temp_dir() . '/kcb-pending-test-' . bin2hex(random_bytes(4)) . '/';
        @mkdir($this->tempLogDir, 0775, true);
        KcbLogger::getInstance()->setLogDir($this->tempLogDir);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempLogDir)) {
            foreach (glob($this->tempLogDir . '*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tempLogDir);
        }
    }

    private function createService(?KcbBase $kcb = null, ?MemberDB $db = null, ?ExchangeContactService $exo = null): PendingMemberService
    {
        return new PendingMemberService(
            $kcb ?? $this->createMock(KcbBase::class),
            $db ?? $this->createMock(MemberDB::class),
            $exo ?? $this->createMock(ExchangeContactService::class)
        );
    }

    public function testGetInstrumentOptionsReturnsNonEmptyList(): void
    {
        $service = $this->createService();
        $options = $service->getInstrumentOptions();

        $this->assertIsArray($options);
        $this->assertNotEmpty($options);
        $this->assertContains('Clarinet', $options);
    }

    public function testValidatePendingCompletionInputNormalizesValidSubmission(): void
    {
        $service = $this->createService();
        $result = $service->validatePendingCompletionInput([
            'firstName' => '  Alex ',
            'lastName' => ' Musician ',
            'address1' => ' 123 Main St ',
            'address2' => ' Apt 4B ',
            'city' => ' Mechanicsburg ',
            'zip' => '17055',
            'text' => '(717) 555-0199',
            'emergency_contact_name' => 'Pat Musician',
            'emergency_contact_phone' => '717-555-0100',
            'displayFullName' => '1',
            'email' => ['alex@example.org', 'ALEX@example.org', 'alt@example.org'],
            'instrument' => ['clarinet', 'bassClarinet', 'clarinet'],
        ]);

        $this->assertTrue($result['valid']);
        $this->assertSame('', $result['error']);
        $this->assertSame('Alex', $result['data']['firstName']);
        $this->assertSame('Musician', $result['data']['lastName']);
        $this->assertSame(['ALEX@example.org', 'alt@example.org'], $result['data']['email']);
        $this->assertSame(['clarinet', 'bassClarinet'], $result['data']['instrument']);
    }

    public function testValidatePendingCompletionInputRejectsInvalidFields(): void
    {
        $service = $this->createService();

        $missingFirst = $service->validatePendingCompletionInput([]);
        $this->assertFalse($missingFirst['valid']);
        $this->assertSame('First name is required (max 50 characters).', $missingFirst['error']);

        $badZip = $service->validatePendingCompletionInput([
            'firstName' => 'Alex',
            'lastName' => 'Musician',
            'address1' => '123 Main St',
            'city' => 'Mechanicsburg',
            'zip' => '1234',
        ]);
        $this->assertFalse($badZip['valid']);
        $this->assertSame('A valid 5-digit Zip Code is required.', $badZip['error']);

        $badEmail = $service->validatePendingCompletionInput([
            'firstName' => 'Alex',
            'lastName' => 'Musician',
            'address1' => '123 Main St',
            'city' => 'Mechanicsburg',
            'zip' => '17055',
            'emergency_contact_name' => 'Pat',
            'emergency_contact_phone' => '7175550100',
            'email' => ['not-an-email'],
            'instrument' => ['Clarinet'],
        ]);
        $this->assertFalse($badEmail['valid']);
        $this->assertSame('Please enter valid email address(es) (max 100 characters).', $badEmail['error']);
    }

    public function testBuildCompletionAndDeclineUrls(): void
    {
        $service = $this->createService();
        $token = str_repeat('a', 64);

        $completeUrl = $service->buildCompletionUrl($token, 'https://www.keystoneconcertband.com/');
        $declineUrl = $service->buildDeclineUrl($token, 'https://www.keystoneconcertband.com');

        $this->assertStringStartsWith('https://www.keystoneconcertband.com/', $completeUrl);
        $this->assertStringContainsString('token=' . $token, $completeUrl);
        $this->assertStringStartsWith('https://www.keystoneconcertband.com/', $declineUrl);
        $this->assertStringContainsString('token=' . $token, $declineUrl);
    }

    public function testActivatePendingMemberHandlesGuardsAndSuccess(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $kcb->expects($this->once())
            ->method('sendEmail')
            ->willReturn(true);

        $db = $this->createMock(MemberDB::class);
        $db->method('ensurePendingOnboardingSchema')->willReturn(true);
        $db->method('getMemberRecord')->willReturnMap([
            [50, false],
            [51, ['UID' => 51, 'accountType' => 0, 'pending_info' => 0, 'disabled' => 0, 'firstName' => 'Sam', 'lastName' => 'Active', 'email' => 'sam@example.org']],
            [52, ['UID' => 52, 'accountType' => 3, 'pending_info' => 0, 'disabled' => 0, 'firstName' => 'Taylor', 'lastName' => 'Player', 'email' => 'taylor@example.org']],
        ]);
        $db->expects($this->once())
            ->method('activatePendingMemberForOnboarding')
            ->willReturn(true);

        $exo = $this->createMock(ExchangeContactService::class);
        $exo->method('syncMemberByUid')->willReturn([
            'configured' => false,
            'success' => true,
            'operations_count' => 0,
        ]);

        $service = $this->createService($kcb, $db, $exo);

        $invalid = $service->activatePendingMember(0, 'admin@example.org');
        $this->assertSame('error', $invalid['status']);
        $this->assertSame('Invalid member identifier.', $invalid['message']);

        $notFound = $service->activatePendingMember(50, 'admin@example.org');
        $this->assertSame('error', $notFound['status']);
        $this->assertSame('Pending member record was not found.', $notFound['message']);

        $alreadyActive = $service->activatePendingMember(51, 'admin@example.org');
        $this->assertSame('error', $alreadyActive['status']);
        $this->assertSame('This member is already active and has completed onboarding.', $alreadyActive['message']);

        $ok = $service->activatePendingMember(52, 'admin@example.org', 'https://www.keystoneconcertband.com');
        $this->assertNotSame('error', $ok['status']);
    }

    public function testCheckRateLimitEnforcesHourlyMax(): void
    {
        $service = $this->createService();

        $this->assertTrue($service->checkRateLimit('192.0.2.55', 2));
        $this->assertTrue($service->checkRateLimit('192.0.2.55', 2));
        $this->assertFalse($service->checkRateLimit('192.0.2.55', 2));
    }
}
