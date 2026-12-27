<?php

declare(strict_types=1);

namespace Rasuvaeff\Context\Db\Tests\Integration;

use Rasuvaeff\Context\Context;
use Rasuvaeff\Context\ContextExpiredException;
use Rasuvaeff\Context\Db\StatementTimeout;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Test;

/**
 * Two clients of a transaction-pooling pgbouncer with ONE server connection:
 * whatever the first leaves on the session, the second sees. Runs when
 * `CONTEXT_DB_PGBOUNCER_PORT` is set; CI supplies the pooler for pgsql.
 */
#[Test]
#[CoversNothing]
final class PgBouncerIntegrationTest
{
    public function aLimitSetInsideATransactionEndsWithIt(): void
    {
        $port = $this->port();
        if ($port === null) {
            Assert::true(actual: true);

            return;
        }

        $first = $this->connect($port);
        $second = $this->connect($port);
        $timeout = StatementTimeout::for($first);
        [$context] = Context::background()->withTimeout(5.0);

        Assert::true($timeout->transaction($context, fn(): int => $this->limitMs($first)) > 0);
        Assert::same($this->limitMs($second), 0);

        $first->beginTransaction();
        Assert::true($timeout->within($context, fn(): int => $this->limitMs($first)) > 0);
        $first->commit();
        Assert::same($this->limitMs($second), 0);
    }

    public function aFiredTimeoutLeavesNoLimitForTheNextClient(): void
    {
        $port = $this->port();
        if ($port === null) {
            Assert::true(actual: true);

            return;
        }

        $first = $this->connect($port);
        $second = $this->connect($port);
        $timeout = StatementTimeout::for($first);
        [$context] = Context::background()->withTimeout(0.3);

        try {
            $timeout->transaction($context, static fn(): \PDOStatement|false => $first->query('SELECT pg_sleep(10)'));
        } catch (\PDOException $error) {
            Assert::instanceOf($timeout->translate($error, $context), ContextExpiredException::class);
            Assert::same($this->limitMs($second), 0);

            return;
        }

        throw new \LogicException('a timeout was expected');
    }

    /** Pins the documented limitation: outside a transaction the limit is on the shared session. */
    public function outsideATransactionAnotherClientSeesTheLimit(): void
    {
        $port = $this->port();
        if ($port === null) {
            Assert::true(actual: true);

            return;
        }

        $first = $this->connect($port);
        $second = $this->connect($port);
        [$context] = Context::background()->withTimeout(5.0);

        $seen = StatementTimeout::for($first)->within($context, fn(): int => $this->limitMs($second));

        Assert::true($seen > 0);
        Assert::same($this->limitMs($second), 0);
    }

    private function port(): ?string
    {
        $port = getenv('CONTEXT_DB_PGBOUNCER_PORT');

        return getenv('CONTEXT_DB_TEST') === 'pgsql' && $port !== false && $port !== '' ? $port : null;
    }

    private function connect(string $port): \PDO
    {
        $host = getenv('CONTEXT_DB_HOST') ?: '127.0.0.1';
        $name = getenv('CONTEXT_DB_NAME') ?: 'context';
        $password = getenv('CONTEXT_DB_PASSWORD') ?: 'context';
        $pdo = new \PDO("pgsql:host={$host};port={$port};dbname={$name}", 'postgres', $password);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    private function limitMs(\PDO $pdo): int
    {
        return (int) $pdo->query("SELECT setting FROM pg_settings WHERE name = 'statement_timeout'")->fetchColumn();
    }
}
