<?php
declare(strict_types=1);

namespace KCB\Tests\Unit;

use DB;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use KcbDatabase;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2) . '/includes/class/db.class.php';

class KcbDatabaseTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'MYSQL_HOST',
            'MYSQL_DATABASE',
            'MYSQL_USER',
            'MYSQL_PASSWORD',
            'MYSQL_PORT',
            'MYSQL_SSL',
            'MYSQL_SSL_CA',
            'MYSQL_SSL_VERIFY_SERVER_CERT',
            'DB_HOST',
            'DB_NAME',
            'DB_USER',
            'DB_PASSWORD',
            'DB_PORT',
            'DB_SSL',
        ] as $key) {
            $this->savedEnv[$key] = getenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
        parent::tearDown();
    }

    public function testResolveConfigReadsIniAndOverridesWithEnvAndUtf8mb4(): void
    {
        $tmpIni = tempnam(sys_get_temp_dir(), 'kcb_ini_');
        $this->assertNotFalse($tmpIni);
        file_put_contents($tmpIni, "host=ini-host\ndbname=ini_db\nuser=ini_user\npassword=ini_pass\nport=3307\nssl=false\n");

        try {
            putenv('MYSQL_HOST=env-host');
            putenv('MYSQL_DATABASE');
            putenv('DB_NAME');
            putenv('MYSQL_USER');
            putenv('DB_USER');
            putenv('MYSQL_PASSWORD');
            putenv('DB_PASSWORD');
            putenv('MYSQL_PORT');
            putenv('DB_PORT');
            putenv('MYSQL_SSL');
            putenv('DB_SSL');

            $config = KcbDatabase::resolveConfig($tmpIni);

            $this->assertSame('pdo_mysql', $config['driver']);
            $this->assertSame('env-host', $config['host']);
            $this->assertSame('ini_db', $config['dbname']);
            $this->assertSame('ini_user', $config['user']);
            $this->assertSame('ini_pass', $config['password']);
            $this->assertSame(3307, $config['port']);
            $this->assertSame('utf8mb4', $config['charset']);
            $this->assertSame(3, $config['driverOptions'][PDO::ATTR_TIMEOUT]);
            $this->assertSame(PDO::ERRMODE_EXCEPTION, $config['driverOptions'][PDO::ATTR_ERRMODE]);
            $this->assertFalse($config['driverOptions'][PDO::ATTR_EMULATE_PREPARES]);
        } finally {
            @unlink($tmpIni);
        }
    }

    public function testBindAndQueryNormalizeKeysInferTypesAndClearStateOnFailure(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('fetchAllAssociative')
            ->with(
                'SELECT * FROM kcb_members WHERE UID = :uid AND disabled = :disabled AND note IS :note',
                ['uid' => 42, 'disabled' => false, 'note' => null],
                [
                    'uid' => ParameterType::INTEGER,
                    'disabled' => ParameterType::BOOLEAN,
                    'note' => ParameterType::NULL,
                ]
            )
            ->willReturn([['UID' => 42]]);

        $db = new DB(new KcbDatabase($conn));
        $db->bind(':uid', 42);
        $db->bind('disabled', false);
        $rows = $db->query('SELECT * FROM kcb_members WHERE UID = :uid AND disabled = :disabled AND note IS :note', ['note' => null]);

        $this->assertSame([['UID' => 42]], $rows);
    }

    public function testQueryThrowsInsteadOfCallingDieAndClearsPendingBindings(): void
    {
        $conn = $this->createMock(Connection::class);
        $call = 0;
        $conn->expects($this->exactly(2))
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params) use (&$call): int {
                $call++;
                if ($call === 1) {
                    $this->assertSame(['stale' => 'value'], $params);
                    throw new RuntimeException('Simulated SQL error');
                }
                // Stale parameter from failed query must not leak into subsequent query
                $this->assertSame(['fresh' => 1], $params);
                return 1;
            });

        $db = new DB(new KcbDatabase($conn));
        $db->bind('stale', 'value');

        try {
            $db->query('INSERT INTO t (a) VALUES (:stale)');
            $this->fail('Expected exception to propagate');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated SQL error', $e->getMessage());
        }

        $affected = $db->query('UPDATE t SET a = :fresh', ['fresh' => 1]);
        $this->assertSame(1, $affected);
    }

    public function testQuerySupportsCommentedAndCteSelectsAndColumnReturnsEmptyArray(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('fetchAllAssociative')
            ->with('/* lead comment */ WITH cte AS (SELECT 1 AS n) SELECT n FROM cte', [], [])
            ->willReturn([['n' => 1]]);
        $conn->expects($this->once())
            ->method('fetchFirstColumn')
            ->with('SELECT email_address FROM kcb_email_address WHERE member_uid = :uid', ['uid' => 999], ['uid' => ParameterType::INTEGER])
            ->willReturn([]);
        $conn->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn(false);

        $db = new DB(new KcbDatabase($conn));
        $cteRows = $db->query('/* lead comment */ WITH cte AS (SELECT 1 AS n) SELECT n FROM cte');
        $this->assertSame([['n' => 1]], $cteRows);

        $col = $db->column('SELECT email_address FROM kcb_email_address WHERE member_uid = :uid', ['uid' => 999]);
        $this->assertSame([], $col);

        $this->assertFalse($db->row('SELECT 1 WHERE 1=0'));
    }

    public function testRollBackNoopsSafelyWhenNoTransactionIsActive(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())->method('isTransactionActive')->willReturn(false);
        $conn->expects($this->never())->method('rollBack');

        $db = new DB(new KcbDatabase($conn));
        $this->assertFalse($db->rollBack());
    }

    public function testArrayParameterInferenceUsesArrayParameterType(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('fetchAllAssociative')
            ->with(
                'SELECT UID FROM kcb_members WHERE UID IN (:ids)',
                ['ids' => [1, 2, 3]],
                ['ids' => ArrayParameterType::INTEGER]
            )
            ->willReturn([['UID' => 1]]);

        $kcbDb = new KcbDatabase($conn);
        $this->assertSame([['UID' => 1]], $kcbDb->fetchAll('SELECT UID FROM kcb_members WHERE UID IN (:ids)', ['ids' => [1, 2, 3]]));
    }
}
