<?php

namespace PHPNomad\SafeMySql\Integration\Tests\Unit;

use PHPNomad\Di\Interfaces\CanReset;
use PHPNomad\Logger\Interfaces\LoggerStrategy;
use PHPNomad\SafeMySql\Integration\Strategies\SafeMySqlAtomicOperationStrategy;
use PHPNomad\SafeMySql\Integration\Strategies\SafeMySqlCoordinatedDatabaseStrategy;
use PHPNomad\SafeMySql\Integration\Strategies\SafeMySqlDatabaseStrategy;
use PHPUnit\Framework\TestCase;
use SafeMySQL;

/**
 * reset() runs between requests in a long-running worker. Reconnecting needs
 * a live MySQL server, so these tests skip when TEST_MYSQL_DSN is not set.
 */
class SafeMySqlDatabaseStrategyResetTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $options = [];

    public function test_it_implements_can_reset(): void
    {
        $this->assertInstanceOf(CanReset::class, new SafeMySqlDatabaseStrategy(new SafeMySQL(['mysqli' => $this->unconnected()])));
    }

    public function test_reset_keeps_a_healthy_connection(): void
    {
        $strategy = $this->strategy();
        $before = $this->connectionId($strategy);

        $strategy->reset();

        $this->assertSame($before, $this->connectionId($strategy));
    }

    public function test_reset_reopens_a_connection_the_server_killed(): void
    {
        $strategy = $this->strategy($logger = new ResetRecordingLogger());
        $before = $this->connectionId($strategy);

        $this->kill($before);
        $strategy->reset();

        $this->assertNotSame($before, $this->connectionId($strategy));
        $this->assertCount(1, $logger->warnings);
    }

    public function test_reset_rolls_back_an_open_transaction_and_logs_it(): void
    {
        $strategy = $this->strategy($logger = new ResetRecordingLogger());
        $before = $this->connectionId($strategy);
        $strategy->query('SET autocommit = 0');
        $strategy->query('START TRANSACTION');
        $strategy->query('SELECT 1');

        $strategy->reset();

        $this->assertSame($before, $this->connectionId($strategy));
        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('transaction', $logger->warnings[0]);
    }

    public function test_reset_clears_the_query_log(): void
    {
        $db = new SafeMySQL($this->requireOptions());
        $strategy = new SafeMySqlDatabaseStrategy($db, $this->options);
        $strategy->query('SELECT 1');
        $this->assertNotEmpty($db->getStats());

        $strategy->reset();

        $this->assertEmpty($db->getStats());
    }

    public function test_a_dropped_connection_without_options_stays_dropped_and_reset_does_not_throw(): void
    {
        $db = new SafeMySQL($this->requireOptions());
        $strategy = new SafeMySqlDatabaseStrategy($db, null, $logger = new ResetRecordingLogger());
        $this->kill($this->connectionId($strategy));

        $strategy->reset();

        $this->assertCount(2, $logger->warnings);
    }

    public function test_reconnect_is_visible_to_every_holder_of_the_safemysql_object(): void
    {
        $db = new SafeMySQL($this->requireOptions());
        $strategy = new SafeMySqlDatabaseStrategy($db, $this->options);
        $atomic = new SafeMySqlAtomicOperationStrategy($db);
        $this->kill($this->connectionId($strategy));

        $strategy->reset();

        $this->assertSame(1, $atomic->atomic(fn () => 1));
        $this->assertSame(1, (int) $db->getOne('SELECT 1'));
    }

    public function test_coordinated_strategy_reconnect_is_visible_to_other_holders(): void
    {
        $db = new SafeMySQL($this->requireOptions());
        $strategy = new SafeMySqlCoordinatedDatabaseStrategy($db, new ResetRecordingLogger(), $this->options);
        $atomic = new SafeMySqlAtomicOperationStrategy($db);
        $this->kill($this->connectionId($strategy));

        $strategy->reset();

        $this->assertSame('ok', $atomic->atomic(fn () => 'ok'));
    }

    private function strategy(?LoggerStrategy $logger = null): SafeMySqlDatabaseStrategy
    {
        return new SafeMySqlDatabaseStrategy(new SafeMySQL($this->requireOptions()), $this->options, $logger);
    }

    private function connectionId(SafeMySqlDatabaseStrategy $strategy): int
    {
        $rows = $strategy->query('SELECT CONNECTION_ID() AS id');

        return (int) $rows[0]['id'];
    }

    private function kill(int $id): void
    {
        $admin = new SafeMySQL($this->requireOptions());
        $admin->query('KILL ?i', $id);
        usleep(100000);
    }

    /** @return array<string, mixed> */
    private function requireOptions(): array
    {
        $dsn = getenv('TEST_MYSQL_DSN');
        if (!$dsn) {
            $this->markTestSkipped('TEST_MYSQL_DSN is not set.');
        }

        $parts = [];
        foreach (explode(';', substr($dsn, strlen('mysql:'))) as $pair) {
            [$key, $value] = explode('=', $pair, 2) + [1 => ''];
            $parts[$key] = $value;
        }

        $this->options = [
            'host' => $parts['host'] ?? '127.0.0.1',
            'port' => (int) ($parts['port'] ?? 3306),
            'db' => $parts['dbname'] ?? '',
            'user' => getenv('TEST_MYSQL_USER') ?: 'root',
            'pass' => getenv('TEST_MYSQL_PASS') ?: 'root',
            'errmode' => 'exception',
        ];

        try {
            new SafeMySQL($this->options);
        } catch (\Throwable) {
            $this->markTestSkipped('The test MySQL server is not reachable.');
        }

        return $this->options;
    }

    private function unconnected(): \mysqli
    {
        return (new \ReflectionClass(\mysqli::class))->newInstanceWithoutConstructor();
    }
}

final class ResetRecordingLogger implements LoggerStrategy
{
    /** @var list<string> */
    public array $warnings = [];

    public function emergency(string $message, array $context = []): void {}
    public function alert(string $message, array $context = []): void {}
    public function critical(string $message, array $context = []): void {}
    public function error(string $message, array $context = []): void {}
    public function warning(string $message, array $context = []): void { $this->warnings[] = $message; }
    public function notice(string $message, array $context = []): void {}
    public function info(string $message, array $context = []): void {}
    public function debug(string $message, array $context = []): void {}
    public function logException(\Exception $e, string $message = '', array $context = [], string $level = null) {}
}
