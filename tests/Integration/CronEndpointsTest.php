<?php
declare(strict_types=1);

namespace KCB\Tests\Integration;

class CronEndpointsTest extends IntegrationTestCase
{
    public function testDailyLogSummaryCronAuthAndDryRun(): void
    {
        $unauth = $this->httpRequest('GET', '/api/cron/daily_log_summary.php');
        $this->assertSame(401, $unauth['status']);

        $authorized = $this->httpRequest('GET', '/api/cron/daily_log_summary.php?key=kcb-integration-cron-secret&dry_run=1&force=1');
        $this->assertSame(200, $authorized['status']);
        $payload = json_decode($authorized['body'], true);
        $this->assertIsArray($payload);
    }

    public function testPendingMemberRemindersCronMethodAuthAndDryRun(): void
    {
        $wrongMethod = $this->httpRequest('PUT', '/api/cron/pending_member_reminders.php');
        $this->assertSame(405, $wrongMethod['status']);

        $wrongKey = $this->httpRequest('POST', '/api/cron/pending_member_reminders.php', [
            'headers' => ['Authorization' => 'Bearer invalid-token'],
        ]);
        $this->assertSame(403, $wrongKey['status']);

        $valid = $this->httpRequest('POST', '/api/cron/pending_member_reminders.php', [
            'headers' => ['Authorization' => 'Bearer kcb-integration-cron-secret'],
            'form' => ['dry_run' => '1'],
        ]);
        $this->assertSame(200, $valid['status']);
        $payload = json_decode($valid['body'], true);
        $this->assertIsArray($payload);
    }
}
