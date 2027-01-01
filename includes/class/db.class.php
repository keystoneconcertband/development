<?php
/**
 * DB
 *
 * Backward-compatible facade over the modern Doctrine DBAL-powered KcbDatabase engine.
 * Preserves legacy bind()/query()/row()/single()/transaction calls while routing all
 * database operations through a shared, exception-safe, utf8mb4 DBAL connection.
 */

require_once __DIR__ . '/kcbDatabase.class.php';

use Doctrine\DBAL\Connection;

class DB
{
    private KcbDatabase $database;

    /** @var array<int|string, mixed> */
    private array $parameters = [];

    public function __construct(?KcbDatabase $database = null)
    {
        $this->database = $database ?? KcbDatabase::getInstance();
    }

    public function getDatabase(): KcbDatabase
    {
        return $this->database;
    }

    public function getConnection(): Connection
    {
        return $this->database->getConnection();
    }

    public function CloseConnection(): void
    {
        $this->database->close();
    }

    /**
     * Add a named parameter to the pending parameter array.
     *
     * @param string|int $para
     * @param mixed      $value
     */
    public function bind($para, $value): void
    {
        $key = is_string($para) ? ltrim($para, ':') : $para;
        $this->parameters[$key] = $value;
    }

    /**
     * Add multiple parameters to the pending parameter array.
     *
     * @param array<int|string, mixed> $parray
     */
    public function bindMore($parray): void
    {
        if (!is_array($parray)) {
            return;
        }

        foreach ($parray as $column => $value) {
            $this->bind($column, $value);
        }
    }

    /**
     * Executes a SQL query.
     * Returns result rows for SELECT/SHOW/WITH/DESCRIBE/EXPLAIN, affected row count
     * for INSERT/UPDATE/DELETE/REPLACE, or null for other statements.
     *
     * @param string                   $query
     * @param array<int|string, mixed>|string|null $params
     * @param int                      $fetchmode
     * @return mixed
     */
    public function query($query, $params = null, $fetchmode = PDO::FETCH_ASSOC)
    {
        $normalizedQuery = trim(str_replace("\r", ' ', (string)$query));
        $boundParams = $this->consumeParameters($params);
        $statement = $this->extractSqlVerb($normalizedQuery);

        if (in_array($statement, ['select', 'show', 'with', 'describe', 'desc', 'explain'], true)) {
            if ($fetchmode === PDO::FETCH_NUM) {
                return $this->database->fetchAllNumeric($normalizedQuery, $boundParams);
            }
            if ($fetchmode === PDO::FETCH_ASSOC) {
                return $this->database->fetchAll($normalizedQuery, $boundParams);
            }

            $rows = $this->database->fetchAll($normalizedQuery, $boundParams);
            if ($fetchmode === PDO::FETCH_OBJ) {
                return array_map(static fn(array $row): object => (object)$row, $rows);
            }
            return $rows;
        }

        if (in_array($statement, ['insert', 'update', 'delete', 'replace'], true)) {
            return $this->database->execute($normalizedQuery, $boundParams);
        }

        $this->database->execute($normalizedQuery, $boundParams);
        return null;
    }

    /**
     * Returns the last inserted ID.
     *
     * @return string|int
     */
    public function lastInsertId()
    {
        return $this->database->lastInsertId();
    }

    /**
     * Starts a transaction.
     */
    public function beginTransaction(): bool
    {
        return $this->database->beginTransaction();
    }

    /**
     * Commits the active transaction.
     */
    public function executeTransaction(): bool
    {
        return $this->database->commit();
    }

    /**
     * Rolls back the active transaction if one is active.
     */
    public function rollBack(): bool
    {
        return $this->database->rollBack();
    }

    /**
     * Returns a list of values from the first column of the result set.
     *
     * @param string                   $query
     * @param array<int|string, mixed>|string|null $params
     * @return list<mixed>
     */
    public function column($query, $params = null): array
    {
        $boundParams = $this->consumeParameters($params);
        return $this->database->fetchColumn((string)$query, $boundParams);
    }

    /**
     * Returns the first row from the result set, or false if not found.
     *
     * @param string                   $query
     * @param array<int|string, mixed>|string|null $params
     * @param int                      $fetchmode
     * @return array<mixed>|object|false
     */
    public function row($query, $params = null, $fetchmode = PDO::FETCH_ASSOC)
    {
        $boundParams = $this->consumeParameters($params);

        if ($fetchmode === PDO::FETCH_NUM) {
            return $this->database->fetchRowNumeric((string)$query, $boundParams) ?? false;
        }

        $row = $this->database->fetchRow((string)$query, $boundParams);
        if ($row === null) {
            return false;
        }
        if ($fetchmode === PDO::FETCH_OBJ) {
            return (object)$row;
        }

        return $row;
    }

    /**
     * Returns the value of the first column of the first row, or false if not found.
     *
     * @param string                   $query
     * @param array<int|string, mixed>|string|null $params
     * @return mixed
     */
    public function single($query, $params = null)
    {
        $boundParams = $this->consumeParameters($params);
        return $this->database->fetchOne((string)$query, $boundParams);
    }

    /**
     * Returns the affected/result row count for a statement.
     *
     * @param string                   $query
     * @param array<int|string, mixed>|string|null $params
     */
    public function resultCount($query, $params = null): int
    {
        $boundParams = $this->consumeParameters($params);
        return $this->database->executeQuery((string)$query, $boundParams)->rowCount();
    }

    /**
     * Checks whether a column exists on a table in the active database schema.
     *
     * @param string $table
     * @param string $column
     */
    public function hasColumn($table, $column): bool
    {
        return $this->database->hasColumn((string)$table, (string)$column);
    }

    /**
     * Checks whether an index exists on a table in the active database schema.
     *
     * @param string $table
     * @param string $indexName
     */
    public function hasIndex($table, $indexName): bool
    {
        return $this->database->hasIndex((string)$table, (string)$indexName);
    }

    /**
     * Executes a DDL/non-fatal SQL statement without throwing on failure.
     *
     * @param string $sql
     */
    public function tryExec($sql): bool
    {
        return $this->database->tryExec((string)$sql);
    }

    /**
     * Atomically consumes pending bound parameters and merges any inline parameters.
     *
     * @param array<int|string, mixed>|string|null $params
     * @return array<int|string, mixed>
     */
    private function consumeParameters($params): array
    {
        $bound = $this->parameters;
        $this->parameters = [];

        if (is_array($params)) {
            foreach ($params as $key => $value) {
                $normKey = is_string($key) ? ltrim($key, ':') : $key;
                $bound[$normKey] = $value;
            }
        }

        return $bound;
    }

    private function extractSqlVerb(string $query): string
    {
        $stripped = preg_replace('/^(?:\s+|\/\*[\s\S]*?\*\/|--[^\n]*(?:\n|$)|#[^\n]*(?:\n|$)|\(+)+/', '', $query) ?? $query;
        if (preg_match('/^([a-zA-Z]+)/', $stripped, $matches)) {
            return strtolower($matches[1]);
        }

        return '';
    }
}
