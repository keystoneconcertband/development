<?php
declare(strict_types=1);

namespace KCB\Tests\Unit;

use ExchangeContactService;
use KcbBase;
use MemberDB;
use PHPUnit\Framework\TestCase;
use ProtectedMember;

class ProtectedMemberTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $originalSession = [];

    protected function setUp(): void
    {
        $this->originalSession = $_SESSION ?? [];
        $_SESSION = [
            'email' => 'admin@example.org',
            'accountType' => 1,
            'uid' => 2,
        ];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->originalSession;
    }

    public function testAddMemberRejectsDuplicateEmailOwnedByExistingMember(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $kcb->expects($this->once())->method('logWarning');

        $db = $this->createMock(MemberDB::class);
        $db->expects($this->once())
            ->method('emailBelongsToOtherMember')
            ->with('existing@example.org', 0)
            ->willReturn(true);
        $db->expects($this->never())->method('insertMember');
        $db->expects($this->never())->method('beginTransaction');

        $exo = $this->createMock(ExchangeContactService::class);
        $protectedMember = new ProtectedMember(false, $kcb, $db, $exo);

        $result = $protectedMember->addMember([
            'firstName' => 'Test',
            'lastName' => 'User',
            'address1' => '123 Main St',
            'city' => 'Mechanicsburg',
            'zip' => '17055',
            'email' => ['  existing@example.org ', 'EXISTING@example.org'],
            'instrument' => ['clarinet'],
        ]);

        $this->assertSame(
            'The email address "existing@example.org" is already associated with another member account.',
            $result
        );
    }

    public function testUpdateMemberRejectsEmailOwnedByAnotherMember(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $kcb->expects($this->once())->method('logWarning');

        $db = $this->createMock(MemberDB::class);
        $db->expects($this->once())
            ->method('emailBelongsToOtherMember')
            ->with('other@example.org', 1)
            ->willReturn(true);
        $db->expects($this->never())->method('updateMember');
        $db->expects($this->never())->method('beginTransaction');

        $exo = $this->createMock(ExchangeContactService::class);
        $protectedMember = new ProtectedMember(false, $kcb, $db, $exo);

        $result = $protectedMember->updateMember(1, [
            'firstName' => 'Alex',
            'lastName' => 'Musician',
            'address1' => '100 Band Way',
            'city' => 'Mechanicsburg',
            'zip' => '17055',
            'email' => ['other@example.org'],
            'instrument' => ['clarinet'],
        ]);

        $this->assertSame(
            'The email address "other@example.org" is already associated with another member account.',
            $result
        );
    }

    public function testReactivateMemberRejectsEmailOwnedByAnotherMember(): void
    {
        $kcb = $this->createMock(KcbBase::class);
        $kcb->expects($this->once())->method('logWarning');

        $db = $this->createMock(MemberDB::class);
        $db->expects($this->once())
            ->method('emailBelongsToOtherMember')
            ->with('other@example.org', 4)
            ->willReturn(true);
        $db->expects($this->never())->method('reactivateMember');

        $exo = $this->createMock(ExchangeContactService::class);
        $protectedMember = new ProtectedMember(false, $kcb, $db, $exo);

        $result = $protectedMember->reactivateMember(4, [
            'firstName' => 'Morgan',
            'lastName' => 'Former',
            'address1' => '400 Old Rd',
            'city' => 'Mechanicsburg',
            'zip' => '17055',
            'email' => ['other@example.org'],
        ]);

        $this->assertSame(
            'The email address "other@example.org" is already associated with another member account.',
            $result
        );
    }
}
