<?php
declare(strict_types=1);

namespace KCB\Tests\Integration;

use KCBPublicDb;
use MemberDB;
use MusicDB;

class DatabaseModelsIntegrationTest extends IntegrationTestCase
{
    public function testKcbPublicDbReadsConcertsAndHomepageMessages(): void
    {
        $publicDb = new KCBPublicDb();

        $current = $publicDb->getCurrentConcert();
        $this->assertIsArray($current);
        $this->assertSame('Upcoming Summer Concert', $current['Title'] ?? null);

        $allSchedule = $publicDb->getConcertSchedule();
        $this->assertNotEmpty($allSchedule);
        $scheduleTitles = array_column($allSchedule, 'Title');
        $this->assertContains('Upcoming Summer Concert', $scheduleTitles);

        $messages = $publicDb->getHomepageMessages();
        $this->assertNotEmpty($messages);
        $msgTitles = array_column($messages, 'title');
        $this->assertContains('Rehearsal Reminder', $msgTitles);
        $this->assertContains('Urgent Weather Notice', $msgTitles);
    }

    public function testMemberDbRosterQueriesAndEmailTriggerHash(): void
    {
        $memberDb = new MemberDB();

        $clarinets = $memberDb->getMembers('clarinet');
        $this->assertNotEmpty($clarinets);
        $firstNames = array_column($clarinets, 'firstName');
        $this->assertContains('Alex', $firstNames);
        $this->assertNotContains('Casey', $firstNames);
        $this->assertNotContains('Morgan', $firstNames);

        $member = $memberDb->getMember('musician@test.example');
        $this->assertIsArray($member);
        $this->assertSame(1, (int)$member['UID']);
        $this->assertSame('Alex', $member['firstName']);

        $added = $memberDb->addEmail('alex.alt@test.example', 1, 'integration_test');
        $this->assertNotFalse($added);

        $stmt = self::$pdo->prepare('SELECT email_hash FROM kcb_email_address WHERE member_uid = 1 AND email_address = :email');
        $stmt->execute(['email' => 'alex.alt@test.example']);
        $hash = $stmt->fetchColumn();
        $this->assertSame(hash('sha256', 'alex.alt@test.example'), $hash);
    }

    public function testPendingMemberOnboardingLifecycleInDatabase(): void
    {
        $memberDb = new MemberDB();
        $this->assertTrue($memberDb->ensurePendingOnboardingSchema());

        $token = bin2hex(random_bytes(32));
        $activated = $memberDb->activatePendingMemberForOnboarding(3, $token, 'admin@test.example');
        $this->assertTrue($activated);

        $pendingRecord = $memberDb->getPendingMemberByToken($token);
        $this->assertIsArray($pendingRecord);
        $this->assertSame(3, (int)($pendingRecord['uid'] ?? $pendingRecord['UID']));
        $this->assertSame(1, (int)$pendingRecord['pending_info']);

        $completed = $memberDb->markPendingInfoCompleted(3, 'pending@test.example');
        $this->assertTrue($completed);
        $this->assertEmpty($memberDb->getPendingMemberByToken($token));
    }

    public function testMusicDbCrudAndGenres(): void
    {
        $musicDb = new MusicDB();

        $genres = $musicDb->getGenres();
        $this->assertNotEmpty($genres);

        $tracks = $musicDb->getMusic();
        $this->assertCount(1, $tracks);
        $this->assertSame('Stars and Stripes Test March', $tracks[0]['title']);

        $this->assertSame(0, $musicDb->checkDupMusic('Brand New Symphony'));
        $added = $musicDb->addMusic('Brand New Symphony', 'Test notes', '/assets/docs/new.pdf', 'Classical', 'admin@test.example');
        $this->assertSame(1, $added);
        $this->assertSame(1, $musicDb->checkDupMusic('Brand New Symphony'));

        $updatedTracks = $musicDb->getMusic();
        $this->assertCount(2, $updatedTracks);

        $newUid = null;
        foreach ($updatedTracks as $track) {
            if ($track['title'] === 'Brand New Symphony') {
                $newUid = (int)($track['uid'] ?? $track['UID']);
                break;
            }
        }
        $this->assertNotNull($newUid);
        $this->assertSame(1, $musicDb->deleteMusic($newUid, 'admin@test.example'));
        $this->assertCount(1, $musicDb->getMusic());
    }
}
