<?php

namespace PHPNomad\SafeMySql\Integration\Strategies;

use PHPNomad\Datastore\Exceptions\DatastoreErrorException;
use PHPNomad\Di\Interfaces\CanReset;
use PHPNomad\Logger\Interfaces\LoggerStrategy;
use PHPNomad\MySql\Integration\Interfaces\DatabaseStrategy;
use mysqli;
use SafeMySQL;
use Throwable;

class SafeMySqlDatabaseStrategy implements DatabaseStrategy, CanReset
{
    /** Server error numbers that mean the connection is gone: server gone away, lost connection, connection killed. */
    private const CONNECTION_LOST_CODES = [2006, 2013, 2055, 1927];

    /**
     * @param SafeMySQL $db The open connection.
     * @param array<string, mixed>|null $options The options the SafeMySQL object was built with. reset() uses them
     *                                          to reopen the connection when the server drops it. Without them, a
     *                                          dropped connection cannot be reopened.
     * @param LoggerStrategy|null $logger Receives a warning when reset() reconnects or rolls back a transaction.
     */
    public function __construct(
        protected SafeMySQL $db,
        protected ?array $options = null,
        protected ?LoggerStrategy $resetLogger = null
    ) {
    }

    /**
     * Prepares the connection for the next request in a long-running worker.
     *
     * One query checks that the connection is alive and whether a transaction
     * is open. A healthy connection is kept. An open transaction is rolled
     * back and logged. A dropped connection is reopened from the options this
     * strategy was given. The query log SafeMySQL keeps, which holds the last
     * request's SQL, is cleared.
     */
    public function reset(): void
    {
        try {
            $state = $this->probe($this->rawMysqli());
        } catch (Throwable $failure) {
            $state = $this->isConnectionLost($failure) ? 'lost' : 'unknown';
        }

        if ($state === 'lost') {
            $this->warn('Database connection was lost between requests. Reopening it.');
            $this->reconnect();

            return;
        }

        if ($state === 'ACTIVE' || $state === 'unknown') {
            try {
                if ($state === 'ACTIVE') {
                    $this->warn('A database transaction was still open when the request ended. Rolling it back.');
                }
                $this->rawMysqli()->rollback();
            } catch (Throwable $failure) {
                if ($this->isConnectionLost($failure)) {
                    $this->reconnect();

                    return;
                }
            }
        }

        $this->clearStats();
    }

    /**
     * @return string 'ACTIVE' when a transaction is open, 'none' when not.
     * @throws Throwable When the query fails.
     */
    private function probe(mysqli $mysqli): string
    {
        $result = $mysqli->query(
            'SELECT STATE FROM performance_schema.events_transactions_current '
            . 'WHERE THREAD_ID = (SELECT THREAD_ID FROM performance_schema.threads WHERE PROCESSLIST_ID = CONNECTION_ID())'
        );

        if ($result === false) {
            throw new \RuntimeException($mysqli->error, $mysqli->errno);
        }

        $row = $result->fetch_row();
        $result->free();

        return ($row[0] ?? 'none') === 'ACTIVE' ? 'ACTIVE' : 'none';
    }

    private function isConnectionLost(Throwable $failure): bool
    {
        return in_array((int) $failure->getCode(), self::CONNECTION_LOST_CODES, true);
    }

    private function reconnect(): void
    {
        if ($this->options === null) {
            $this->warn('Cannot reopen the database connection because no connection options were given.');

            return;
        }

        try {
            // Swap the connection inside the existing SafeMySQL object. Other
            // holders of that object, such as the atomic operation strategy
            // and the application's own binding, then see the new connection.
            $fresh = new SafeMySQL($this->options);
            \Closure::bind(static function (SafeMySQL $target, SafeMySQL $source): void {
                $old = $target->conn;
                $target->conn = $source->conn;
                $target->stats = [];
                if ($old instanceof mysqli) {
                    try {
                        $old->close();
                    } catch (Throwable) {
                        // The old connection is already dead.
                    }
                }
            }, null, SafeMySQL::class)($this->db, $fresh);
        } catch (Throwable $failure) {
            // Keep the dead connection. The next query fails with its own error.
            $this->warn('Could not reopen the database connection: ' . $failure->getMessage());
        }
    }

    private function rawMysqli(): mysqli
    {
        $reader = \Closure::bind(static fn (SafeMySQL $db) => $db->conn, null, SafeMySQL::class);
        $mysqli = $reader($this->db);

        if (!$mysqli instanceof mysqli) {
            throw new \LogicException('SafeMySQL did not expose a mysqli connection.');
        }

        return $mysqli;
    }

    /** SafeMySQL keeps its last 100 queries, which carry the last request's data. */
    private function clearStats(): void
    {
        try {
            \Closure::bind(static function (SafeMySQL $db): void {
                $db->stats = [];
            }, null, SafeMySQL::class)($this->db);
        } catch (Throwable) {
            // Stats are diagnostics only.
        }
    }

    private function warn(string $message): void
    {
        try {
            $this->resetLogger?->warning($message);
        } catch (Throwable) {
            // Logging must never break the reset.
        }
    }

    /** @inheritDoc */
    public function parse(string $query, ...$args): string
    {
        $processedArgs = [];
        foreach ($args as $arg) {
            if (is_array($arg) && !empty($arg)) {
                if (is_array(reset($arg))) {
                    $processedArgs[] = $this->convertRowTuples($arg);
                } elseif ($this->isAssociativeArray($arg)) {
                    $processedArgs[] = $this->convertRowTuples([$arg]);
                } else {
                    $processedArgs[] = $arg;
                }
            } else {
                $processedArgs[] = $arg;
            }
        }

        $needsArrayWrap = [];

        $argIndex = 0;
        $query = preg_replace_callback('/\?([ansiup])/', function ($match) use (&$argIndex, $args, $processedArgs, &$needsArrayWrap) {
            $placeholder = $match[0];
            $currentArg = $args[$argIndex] ?? null;
            $processedArg = $processedArgs[$argIndex] ?? null;
            $idx = $argIndex;
            $argIndex++;

            if ($placeholder === '?a' && is_string($processedArg) && is_array($currentArg)) {
                return '?p';
            }

            if ($placeholder === '?a' && !is_array($processedArg)) {
                $needsArrayWrap[$idx] = true;
            }

            return $placeholder;
        }, $query);

        foreach ($needsArrayWrap as $idx => $flag) {
            if ($flag && !is_array($processedArgs[$idx])) {
                $processedArgs[$idx] = [$processedArgs[$idx]];
            }
        }

        return $this->db->parse($query, ...$processedArgs);
    }

    /** @inheritDoc */
    public function query(string $query)
    {
        try {
            $result = $this->db->query("?p", $query);

            if ($result instanceof \mysqli_result) {
                return $result->fetch_all(MYSQLI_ASSOC);
            }

            if ($result === true) {
                return $this->db->affectedRows();
            }

            return $result;
        } catch (\Exception $e) {
            throw new DatastoreErrorException('Failed to execute query: ' . $e->getMessage(), 500, $e);
        }
    }

    protected function isAssociativeArray(array $arr): bool
    {
        return array_keys($arr) !== range(0, count($arr) - 1);
    }

    protected function convertRowTuples(array $tuples): string
    {
        $rows = [];
        foreach ($tuples as $tuple) {
            $values = [];
            foreach ($tuple as $value) {
                if (is_null($value)) {
                    $values[] = 'NULL';
                } elseif (is_int($value) || is_float($value)) {
                    $values[] = $value;
                } else {
                    $values[] = $this->db->parse('?s', $value);
                }
            }
            $rows[] = '(' . implode(', ', $values) . ')';
        }

        return implode(', ', $rows);
    }
}
