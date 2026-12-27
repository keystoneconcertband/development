<?php
declare(strict_types=1);

namespace KCB\Tests\Unit;

use ExchangeContactService;
use KcbBase;
use KcbLogger;
use MemberDB;
use PHPUnit\Framework\TestCase;

class ExchangeContactServiceTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $originalEnv = [];
    /** @var array<string, mixed> */
    private array $originalServer = [];
    private string $tempLogDir = '';

    protected function setUp(): void
    {
        $keys = [
            'APPSETTING_EXO_CONTACT_SYNC_ENABLED',
            'EXO_CONTACT_SYNC_ENABLED',
            'APPSETTING_EXO_CONTACT_WEBHOOK_URL',
            'EXO_CONTACT_WEBHOOK_URL',
            'APPSETTING_EXO_CONTACT_WEBHOOK_ALLOWED_DOMAINS',
            'EXO_CONTACT_WEBHOOK_ALLOWED_DOMAINS',
            'APP_ENV',
            'APPSETTING_APP_ENV',
        ];
        foreach ($keys as $key) {
            $this->originalEnv[$key] = getenv($key);
        }
        $this->originalServer = $_SERVER;
        $_SERVER['SERVER_NAME'] = 'www.keystoneconcertband.com';

        $this->tempLogDir = sys_get_temp_dir() . '/kcb-exo-test-' . bin2hex(random_bytes(4)) . '/';
        @mkdir($this->tempLogDir, 0775, true);
        KcbLogger::getInstance()->setLogDir($this->tempLogDir);
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $key => $val) {
            if ($val === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $val);
            }
        }
        $_SERVER = $this->originalServer;

        if (is_dir($this->tempLogDir)) {
            foreach (glob($this->tempLogDir . '*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tempLogDir);
        }
    }

    public function testValidateSafeWebhookUrlBlocksUnsafeUrls(): void
    {
        putenv('APPSETTING_EXO_CONTACT_WEBHOOK_ALLOWED_DOMAINS');
        putenv('EXO_CONTACT_WEBHOOK_ALLOWED_DOMAINS');

        // Reject HTTP outside localhost
        $this->assertNull(ExchangeContactService::validateSafeWebhookUrl('http://example.com/hook', false, false));
        // Reject embedded credentials
        $this->assertNull(ExchangeContactService::validateSafeWebhookUrl('https://user:pass@example.com/hook', false, false));
        // Reject private/loopback IP literals
        $this->assertNull(ExchangeContactService::validateSafeWebhookUrl('https://127.0.0.1/hook', false, false));
        $this->assertNull(ExchangeContactService::validateSafeWebhookUrl('https://10.0.0.1/hook', false, false));
        $this->assertNull(ExchangeContactService::validateSafeWebhookUrl('https://169.254.169.254/latest/meta-data/', false, false));
        // Allow localhost HTTP only in local dev
        $this->assertSame(
            'http://localhost/hook',
            ExchangeContactService::validateSafeWebhookUrl('http://localhost/hook', true, false)
        );
        // Allow public HTTPS domain without DNS resolution in unit test
        $this->assertSame(
            'https://prod-00.eastus.logic.azure.com/workflows/abc',
            ExchangeContactService::validateSafeWebhookUrl('https://prod-00.eastus.logic.azure.com/workflows/abc', false, false)
        );
    }

    public function testValidateSafeWebhookUrlHonorsAllowedDomainsSetting(): void
    {
        putenv('APPSETTING_EXO_CONTACT_WEBHOOK_ALLOWED_DOMAINS=logic.azure.com');

        $this->assertSame(
            'https://prod-01.eastus.logic.azure.com/invoke',
            ExchangeContactService::validateSafeWebhookUrl('https://prod-01.eastus.logic.azure.com/invoke', false, false)
        );
        $this->assertNull(
            ExchangeContactService::validateSafeWebhookUrl('https://evil.example.org/invoke', false, false)
        );
    }

    public function testIsEnabledRequiresFlagAndValidWebhook(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $db = $this->createMock(MemberDB::class);
        $service = new ExchangeContactService($kcb, $db);

        putenv('APPSETTING_EXO_CONTACT_WEBHOOK_URL');
        putenv('EXO_CONTACT_WEBHOOK_URL');
        $this->assertFalse($service->isEnabled());

        putenv('APPSETTING_EXO_CONTACT_WEBHOOK_URL=https://prod-00.eastus.logic.azure.com/workflows/abc');
        putenv('APPSETTING_EXO_CONTACT_SYNC_ENABLED=false');
        $this->assertFalse($service->isEnabled());

        putenv('APPSETTING_EXO_CONTACT_SYNC_ENABLED=true');
        $this->assertTrue($service->isEnabled());
    }

    public function testIsMemberActiveChecksDisabledAndPendingFlags(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $db = $this->createMock(MemberDB::class);
        $service = new ExchangeContactService($kcb, $db);

        $this->assertFalse($service->isMemberActive(null));
        $this->assertFalse($service->isMemberActive(['disabled' => 1, 'accountType' => 0, 'pending_info' => 0]));
        $this->assertFalse($service->isMemberActive(['disabled' => 0, 'accountType' => 3, 'pending_info' => 0]));
        $this->assertFalse($service->isMemberActive(['disabled' => 0, 'accountType' => 0, 'pending_info' => 1]));
        $this->assertTrue($service->isMemberActive(['disabled' => 0, 'accountType' => 0, 'pending_info' => 0]));
    }

    public function testSyncMemberByUidHandlesInvalidAndInactiveRecords(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $db = $this->createMock(MemberDB::class);
        $db->method('getMemberRecord')->willReturnMap([
            [99, false],
            [10, ['uid' => 10, 'firstName' => 'Jane', 'lastName' => 'Doe', 'disabled' => 1, 'pending' => 0]],
        ]);

        $service = new ExchangeContactService($kcb, $db);

        $invalid = $service->syncMemberByUid(0, 'add');
        $this->assertFalse($invalid['success']);
        $this->assertSame('Invalid member UID.', $invalid['message']);

        $missing = $service->syncMemberByUid(99, 'add');
        $this->assertFalse($missing['success']);
        $this->assertSame('Member record not found.', $missing['message']);

        $inactive = $service->syncMemberByUid(10, 'add');
        $this->assertTrue($inactive['success']);
        $this->assertTrue($inactive['skipped']);
    }

    public function testSyncOperationsDeduplicatesAndReturnsNoOpWhenEmpty(): void
    {
        putenv('APPSETTING_EXO_CONTACT_WEBHOOK_URL');
        $kcb = $this->createMock(KcbBase::class);
        $db = $this->createMock(MemberDB::class);
        $service = new ExchangeContactService($kcb, $db);

        $result = $service->syncOperations([], 'admin@example.org', true);
        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['operations_count']);
    }

    public function testCheckRateLimitEnforcesHourlyThreshold(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $db = $this->createMock(MemberDB::class);
        $service = new ExchangeContactService($kcb, $db);

        $this->assertTrue($service->checkRateLimit('198.51.100.10', 2));
        $this->assertTrue($service->checkRateLimit('198.51.100.10', 2));
        $this->assertFalse($service->checkRateLimit('198.51.100.10', 2));
    }
}
