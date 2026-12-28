<?php
declare(strict_types=1);

namespace KCB\Tests\Unit;

use KcbBase;
use Member;
use MemberDB;
use PHPUnit\Framework\TestCase;

class MemberAuthTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $originalServer = [];
    /** @var array<string, mixed> */
    private array $originalSession = [];

    protected function setUp(): void
    {
        $this->originalServer = $_SERVER;
        $this->originalSession = $_SESSION ?? [];
        $_SESSION = [];
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->originalServer;
        $_SESSION = $this->originalSession;
    }

    public function testGetIpAddressDefaultsAndUsesRemoteAddr(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $db = $this->createMock(MemberDB::class);
        $member = new Member(false, false, $kcb, $db);

        $_SERVER['REMOTE_ADDR'] = '203.0.113.42';
        $this->assertSame('203.0.113.42', $member->getIpAddress());

        unset($_SERVER['REMOTE_ADDR']);
        $this->assertSame('127.0.0.1', $member->getIpAddress());
    }

    public function testLoginRejectsUnknownAccountAndLogsFailure(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $kcb->expects($this->once())->method('logWarning');

        $db = $this->createMock(MemberDB::class);
        $db->method('getMember')->with('nobody@example.org')->willReturn(false);
        $db->expects($this->once())->method('logLogin')->with('nobody@example.org', $this->isType('string'));

        $member = new Member(false, false, $kcb, $db);
        $response = $member->login('nobody@example.org');

        $this->assertNotSame('valid', $response);
    }

    public function testVerifyAuthCdRejectsInvalidCodeAndLogsInvalidLogin(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $db = $this->createMock(MemberDB::class);
        $db->method('getMember')->with('player@example.org')->willReturn([
            'UID' => 12,
            'uid' => 12,
            'disabled' => 0,
            'pending' => 0,
            'pending_info' => 0,
            'accountType' => 0,
            'office' => '',
            'firstName' => 'Pat',
            'lastName' => 'Player',
        ]);
        $db->method('accountLockedStatus')->with('player@example.org')->willReturn(false);
        $db->method('getAuthCd')->with('player@example.org')->willReturn(['auth_cd' => '123456']);
        $db->method('getInvalidCount')->with('player@example.org')->willReturn(0);
        $db->method('setLoginCdInvalidCount')->willReturn(true);
        $db->expects($this->once())->method('logLogin')->with('player@example.org', 'auth_invalid');

        $member = new Member(false, false, $kcb, $db);
        $result = $member->verifyAuthCd('player@example.org', '000000', 'false');

        $this->assertSame('auth_invalid', $result);
    }

    public function testVerifyAuthCdAcceptsMatchingCodeWithoutRememberMeCookie(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $kcb->expects($this->once())->method('logInfo');

        $db = $this->createMock(MemberDB::class);
        $db->method('getMember')->with('player@example.org')->willReturn([
            'UID' => 12,
            'uid' => 12,
            'disabled' => 0,
            'pending' => 0,
            'pending_info' => 0,
            'accountType' => 0,
            'office' => '',
            'firstName' => 'Pat',
            'lastName' => 'Player',
            'displayFullName' => '1',
        ]);
        $db->method('accountLockedStatus')->with('player@example.org')->willReturn(false);
        $db->method('getAuthCd')->with('player@example.org')->willReturn(['auth_cd' => '654321']);
        $db->method('getAuthCdTimestamp')->with('player@example.org')->willReturn(time());
        $db->method('setAuthCd')->willReturn(true);
        $db->method('updateLastLogin')->with('player@example.org')->willReturn(true);
        $db->expects($this->once())->method('logLogin')->with('player@example.org', 'valid');

        $member = new Member(false, false, $kcb, $db);
        $result = $member->verifyAuthCd('player@example.org', '654321', 'false');

        $this->assertSame('valid', $result);
        $this->assertSame('player@example.org', $_SESSION['email'] ?? null);
    }

    public function testVerifyAuthCdHandlesExpiredCode(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $kcb->expects($this->once())->method('logNotice');
        $kcb->expects($this->once())->method('sendEmail')->willReturn(true);

        $db = $this->createMock(MemberDB::class);
        $db->method('getMember')->with('player@example.org')->willReturn([
            'UID' => 12,
            'uid' => 12,
            'disabled' => 0,
            'pending' => 0,
            'pending_info' => 0,
            'accountType' => 0,
            'office' => '',
            'firstName' => 'Pat',
            'lastName' => 'Player',
        ]);
        $db->method('accountLockedStatus')->with('player@example.org')->willReturn(false);
        $db->method('getAuthCd')->with('player@example.org')->willReturn([
            'auth_cd' => '654321',
            'lst_tran_dt_tm' => '2020-01-01 00:00:00',
        ]);
        $db->method('getAuthCdTimestamp')->with('player@example.org')->willReturn(time() - 3600);
        $db->method('setLoginCd')->willReturn(true);
        $db->method('logLogin')->with('player@example.org', $this->isType('string'))->willReturn(true);

        $member = new Member(false, false, $kcb, $db);
        $result = $member->verifyAuthCd('player@example.org', '654321', 'false');

        $this->assertSame('auth_old', $result);
    }
}
