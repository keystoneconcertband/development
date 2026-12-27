<?php
declare(strict_types=1);

namespace KCB\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ProtectedAdmin;

class ProtectedAdminTest extends TestCase
{
    public function testFormatLoginStatusReturnsExpectedStructureForKnownStatuses(): void
    {
        $dbError = ProtectedAdmin::formatLoginStatus('db_error');
        $this->assertSame('Database Error', $dbError['label']);
        $this->assertSame('danger', $dbError['badge']);
        $this->assertNotEmpty($dbError['description']);

        foreach (['valid', 'locked', 'invalid_cd', 'auth_invalid', 'pending'] as $status) {
            $formatted = ProtectedAdmin::formatLoginStatus($status);
            $this->assertArrayHasKey('label', $formatted);
            $this->assertArrayHasKey('badge', $formatted);
            $this->assertArrayHasKey('description', $formatted);
            $this->assertNotSame('', $formatted['label']);
            $this->assertNotSame('', $formatted['badge']);
        }
    }

    public function testFormatLoginStatusHandlesEmptyAndUnknownValues(): void
    {
        $empty = ProtectedAdmin::formatLoginStatus('');
        $this->assertSame('Unknown', $empty['label']);
        $this->assertSame('secondary', $empty['badge']);
        $this->assertSame('Unknown status', $empty['description']);

        $custom = ProtectedAdmin::formatLoginStatus('custom_code');
        $this->assertSame('custom_code', $custom['label']);
        $this->assertSame('secondary', $custom['badge']);
        $this->assertSame('custom_code', $custom['description']);
    }
}
