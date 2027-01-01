<?php
declare(strict_types=1);

namespace KCB\Tests\Integration;

use KCBPublicDb;
use KcbDatabase;
use MemberDB;
use MusicDB;
use DB;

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

    public function testKcbDatabaseAndDbFacadeFeatures(): void
    {
        $kcbDb = KcbDatabase::getInstance();
        $db = new DB();
        $this->assertSame($kcbDb, $db->getDatabase());

        // Schema introspection via DBAL SchemaManager
        $this->assertTrue($db->hasColumn('kcb_members', 'UID'));
        $this->assertTrue($db->hasColumn('kcb_members', 'firstName'));
        $this->assertFalse($db->hasColumn('kcb_members', 'nonexistent_column_xyz'));

        // Array IN (...) expansion via DBAL
        $rows = $kcbDb->fetchAll(
            'SELECT UID FROM kcb_members WHERE UID IN (:ids) ORDER BY UID',
            ['ids' => [1, 2]]
        );
        $this->assertCount(2, $rows);

        // CloseConnection() allows transparent reconnect on next query
        $db->CloseConnection();
        $this->assertSame(1, (int)$db->single('SELECT 1'));

        // column() returns [] when no rows match
        $this->assertSame([], $db->column('SELECT email_address FROM kcb_email_address WHERE member_uid = :uid', ['uid' => -1]));

        // transactional() rolls back cleanly when an exception is thrown
        $initialCount = (int)$kcbDb->fetchOne('SELECT COUNT(*) FROM lkp_music_genre');
        try {
            $kcbDb->transactional(function () use ($kcbDb): void {
                $kcbDb->execute("INSERT INTO lkp_music_genre (genre, sort_order) VALUES ('TempRollbackGenre', 999)");
                throw new \RuntimeException('Force rollback');
            });
            $this->fail('Expected RuntimeException to propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('Force rollback', $e->getMessage());
        }
        $this->assertSame($initialCount, (int)$kcbDb->fetchOne('SELECT COUNT(*) FROM lkp_music_genre'));
    }
}
