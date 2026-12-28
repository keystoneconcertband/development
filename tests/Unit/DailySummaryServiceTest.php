<?php
declare(strict_types=1);

namespace KCB\Tests\Unit;

use DailySummaryService;
use Exception;
use KcbBase;
use KcbLogger;
use MemberDB;
use PHPUnit\Framework\TestCase;

class DailySummaryServiceTest extends TestCase
{
    private string $tempLogDir = '';
    /** @var array<string, string|false> */
    private array $originalEnv = [];

    protected function setUp(): void
    {
        foreach ([
            'DISABLE_DAILY_SUMMARY_EMAIL',
            'SEND_DAILY_SUMMARY_EMAIL',
            'APPSETTING_SEND_DAILY_SUMMARY_EMAIL',
            'ENABLE_DAILY_SUMMARY_EMAIL',
        ] as $key) {
            $this->originalEnv[$key] = getenv($key);
            putenv($key);
        }
        $this->tempLogDir = sys_get_temp_dir() . '/kcb-summary-test-' . bin2hex(random_bytes(4)) . '/';
        @mkdir($this->tempLogDir, 0775, true);

        KcbLogger::resetInstance();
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

        if (is_dir($this->tempLogDir)) {
            foreach (glob($this->tempLogDir . '{.*,*}', GLOB_BRACE) ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($this->tempLogDir);
        }
        KcbLogger::resetInstance();
    }

    public function testIsEmailEnabledRespectsDisableFlag(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $db = $this->createMock(MemberDB::class);
        $service = new DailySummaryService($kcb, KcbLogger::getInstance(), $db);

        putenv('DISABLE_DAILY_SUMMARY_EMAIL=true');
        $this->assertFalse($service->isEmailEnabled());

        putenv('DISABLE_DAILY_SUMMARY_EMAIL=false');
        $this->assertTrue($service->isEmailEnabled());
    }

    public function testGetLoginStatsForDateAggregatesDatabaseRows(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $db = $this->createMock(MemberDB::class);
        $db->method('getDailyLoginStats')->with('2026-10-15')->willReturn([
            ['logonValue' => 'a@example.org', 'valid' => 'valid', 'estbd_dt_tm' => '2026-10-15 09:00:00'],
            ['logonValue' => 'a@example.org', 'valid' => 'valid', 'estbd_dt_tm' => '2026-10-15 10:00:00'],
            ['logonValue' => 'b@example.org', 'valid' => 'invalid_cd', 'estbd_dt_tm' => '2026-10-15 10:05:00'],
        ]);

        $service = new DailySummaryService($kcb, KcbLogger::getInstance(), $db);
        $stats = $service->getLoginStatsForDate('2026-10-15');

        $this->assertSame(3, $stats['total_attempts']);
        $this->assertSame(2, $stats['successful_logins']);
        $this->assertSame(1, $stats['unique_users']);
        $this->assertSame(1, $stats['failed_attempts']);
        $this->assertCount(3, $stats['recent_logins']);
    }

    public function testGetLoginStatsForDateFallsBackToDailyLogWhenDbThrows(): void
    {
        $date = '2026-10-16';
        file_put_contents(
            $this->tempLogDir . "kcb-{$date}.log",
            "[{$date} 12:00:00] [kcb.INFO] Member login succeeded {\"email\":\"user@example.org\"} []\n"
        );

        $kcb = $this->createMock(KcbBase::class);
        $db = $this->createMock(MemberDB::class);
        $db->method('getDailyLoginStats')->willThrowException(new Exception('Simulated DB offline'));

        $service = new DailySummaryService($kcb, KcbLogger::getInstance(), $db);
        $stats = $service->getLoginStatsForDate($date);

        $this->assertIsArray($stats);
        $this->assertArrayHasKey('total_attempts', $stats);
        $this->assertArrayHasKey('successful_logins', $stats);
    }

    public function testRunDryRunProcessesSyntheticLogWithoutSendingEmail(): void
    {
        $date = '2026-10-17';
        $logContent = implode("\n", [
            "[{$date} 08:00:00] [kcb.WARNING] Repeated invalid auth code attempts detected {\"email\":\"test@example.org\"} []",
            "[{$date} 08:05:00] [kcb.ERROR] Email delivery failed {\"to\":\"bad@example.org\"} []",
            "[{$date} 08:10:00] [kcb.CRITICAL] Unhandled Exception: Boom [] []",
        ]) . "\n";
        file_put_contents($this->tempLogDir . "kcb-{$date}.log", $logContent);

        $kcb = $this->createMock(KcbBase::class);
        $kcb->expects($this->never())->method('sendEmail');

        $db = $this->createMock(MemberDB::class);
        $db->method('getDailyLoginStats')->willReturn([]);

        $service = new DailySummaryService($kcb, KcbLogger::getInstance(), $db);
        $result = $service->run($date, true, true);

        $this->assertIsArray($result);
        $this->assertSame('dry_run', $result['status'] ?? null);
    }

    public function testCheckRateLimitBlocksExcessiveCalls(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $db = $this->createMock(MemberDB::class);
        $service = new DailySummaryService($kcb, KcbLogger::getInstance(), $db);

        $this->assertTrue($service->checkRateLimit('203.0.113.9', 2));
        $this->assertTrue($service->checkRateLimit('203.0.113.9', 2));
        $this->assertFalse($service->checkRateLimit('203.0.113.9', 2));
    }
}
