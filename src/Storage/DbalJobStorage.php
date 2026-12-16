<?php

declare(strict_types=1);

namespace Solo\JobQueue\Storage;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use InvalidArgumentException;
use RuntimeException;
use Solo\JobQueue\ClaimedJob;
use Solo\JobQueue\JobRecord;
use Solo\JobQueue\JobStatus;
use Solo\JobQueue\RetryPolicy;

/**
 * Doctrine DBAL persistence. Consumer transitions are single conditional statements fenced by
 * the attempt token. Statements aborted by transient lock conflicts are retried.
 */
final class DbalJobStorage implements JobStorageInterface
{
    private const MAX_TRIES = 5;
    private const PRUNE_BATCH = 1000;
    private const INSERT = '(name, payload, type, scheduled_at, expires_at, max_attempts, base_delay, max_delay, '
        . 'created_at) VALUES ';
    private const ROW_PLACEHOLDERS = '(?, ?, ?, ?, ?, ?, ?, ?, ?)';
    private const ATTEMPT_COLUMNS = 'id, name, payload, attempts, max_attempts, base_delay, max_delay, expires_at';
    private const CLAIM_COLUMNS = self::ATTEMPT_COLUMNS . ', claim_token, lease_until';
    private const RECORD_COLUMNS = 'id, name, type, status, attempts, max_attempts, error, payload, '
        . 'scheduled_at, expires_at, created_at, finished_at';

    private readonly JobRowMapper $mapper;
    private ?string $quotedTable = null;

    public function __construct(private readonly Connection $connection, private readonly string $table = 'jobs')
    {
        Schema::assertValidTableName($table);
        $this->mapper = new JobRowMapper();
    }

    public function insert(
        string $name,
        string $type,
        string $payload,
        DateTimeImmutable $scheduledAt,
        ?DateTimeImmutable $expiresAt,
        RetryPolicy $retryPolicy,
        DateTimeImmutable $now,
    ): int {
        $sql = "INSERT INTO {$this->table()} " . self::INSERT . self::ROW_PLACEHOLDERS;
        $shared = $this->sharedInsertValues($type, $scheduledAt, $expiresAt, $retryPolicy, $now);
        $params = [$name, $payload, ...$shared];

        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $id = $this->connection->fetchOne($sql . ' RETURNING id', $params);
            return $this->mapper->integer(['id' => $id], 'id');
        }

        $this->connection->executeStatement($sql, $params);
        return (int) $this->connection->lastInsertId();
    }

    public function insertMany(
        array $rows,
        string $type,
        DateTimeImmutable $scheduledAt,
        ?DateTimeImmutable $expiresAt,
        RetryPolicy $retryPolicy,
        DateTimeImmutable $now,
    ): int {
        if ($rows === []) {
            return 0;
        }
        $shared = $this->sharedInsertValues($type, $scheduledAt, $expiresAt, $retryPolicy, $now);
        $params = [];
        foreach ($rows as [$name, $payload]) {
            array_push($params, $name, $payload, ...$shared);
        }
        return (int) $this->connection->executeStatement(
            "INSERT INTO {$this->table()} " . self::INSERT
            . implode(', ', array_fill(0, count($rows), self::ROW_PLACEHOLDERS)),
            $params,
        );
    }

    public function claim(?string $type, DateTimeImmutable $now, DateTimeImmutable $leaseUntil): ?ClaimedJob
    {
        $lease = $this->leaseTime($now, $leaseUntil);
        [$ready, $params] = $this->readyJobs($type, $now, 1);
        $token = bin2hex(random_bytes(16));
        $platform = $this->connection->getDatabasePlatform();
        $start = "UPDATE {$this->table()} SET status = 'in_progress', attempts = attempts + 1, "
            . 'claim_token = ?, lease_until = ?';

        if ($platform instanceof AbstractMySQLPlatform) {
            $row = $this->retrying(fn() => $this->claimMySql($ready, $params, $start, $token, $lease));
        } else {
            // PostgreSQL row locks or the SQLite write lock make the single statement atomic.
            $lock = $platform instanceof PostgreSQLPlatform ? ' FOR UPDATE SKIP LOCKED' : '';
            $row = $this->retrying(fn() => $this->connection->fetchAssociative(
                "{$start} WHERE id = (SELECT id {$ready}{$lock}) AND status = 'pending' "
                . 'RETURNING ' . self::CLAIM_COLUMNS,
                [$token, $lease, ...$params],
            ));
        }

        return $row === false ? null : $this->mapper->claimed($row);
    }

    public function complete(ClaimedJob $job, DateTimeImmutable $now, bool $delete): bool
    {
        [$owned, $ownedParams] = $this->owned($job);
        [$sql, $params] = $delete
            ? ["DELETE FROM {$this->table()}", []]
            : ["UPDATE {$this->table()} SET status = 'completed', error = NULL, claim_token = NULL, "
                . 'lease_until = NULL, finished_at = ?', [$this->mapper->format($now)]];
        return $this->retrying(fn(): int => (int) $this->connection->executeStatement(
            $sql . $owned,
            [...$params, ...$ownedParams],
        )) > 0;
    }

    public function fail(
        ClaimedJob $job,
        JobStatus $status,
        string $error,
        DateTimeImmutable $now,
        ?DateTimeImmutable $runAt,
    ): bool {
        return $this->release($job, $status, $error, $now, $runAt, reclaim: false);
    }

    public function reclaim(
        ClaimedJob $job,
        JobStatus $status,
        string $error,
        DateTimeImmutable $now,
        ?DateTimeImmutable $runAt,
    ): bool {
        return $this->release($job, $status, $error, $now, $runAt, reclaim: true);
    }

    public function renew(ClaimedJob $job, DateTimeImmutable $now, DateTimeImmutable $leaseUntil): bool
    {
        $lease = $this->leaseTime($now, $leaseUntil);
        [$owned, $params] = $this->owned($job);
        $owned .= ' AND lease_until > ?';
        $params[] = $this->mapper->format($now);
        return $this->retrying(function () use ($owned, $lease, $params): bool {
            $updated = $this->connection->executeStatement(
                "UPDATE {$this->table()} SET lease_until = CASE WHEN lease_until < ? THEN ? ELSE lease_until END"
                . $owned,
                [$lease, $lease, ...$params],
            );
            // MySQL reports changed rows, so an idempotent renewal may return zero despite ownership.
            return $updated > 0
                || $this->connection->fetchOne("SELECT id FROM {$this->table()}" . $owned, $params) !== false;
        });
    }

    public function expiredLeases(DateTimeImmutable $now, int $limit): array
    {
        $rows = $this->retrying(fn() => $this->connection->fetchAllAssociative(
            'SELECT ' . self::CLAIM_COLUMNS . " FROM {$this->table()} "
            . "WHERE status = 'in_progress' AND lease_until <= ? ORDER BY lease_until, id LIMIT " . max(0, $limit),
            [$this->mapper->format($now)],
        ));
        return array_map($this->mapper->claimed(...), $rows);
    }

    public function expirePending(DateTimeImmutable $now, string $error): int
    {
        $time = $this->mapper->format($now);
        return $this->retrying(fn(): int => (int) $this->connection->executeStatement(
            "UPDATE {$this->table()} SET status = 'expired', error = ?, finished_at = ? "
            . "WHERE status = 'pending' AND expires_at <= ?",
            [$error, $time, $time],
        ));
    }

    public function retry(int $id, DateTimeImmutable $now, ?DateTimeImmutable $expiresAt): bool
    {
        $sql = "UPDATE {$this->table()} SET status = 'pending', attempts = 0, error = NULL, finished_at = NULL, "
            . 'scheduled_at = ?';
        $time = $this->mapper->format($now);
        $params = [$time];
        if ($expiresAt === null) {
            $sql .= " WHERE id = ? AND status = 'failed' AND (expires_at IS NULL OR expires_at > ?)";
            array_push($params, $id, $time);
        } else {
            $sql .= ", expires_at = ? WHERE id = ? AND status IN ('failed', 'expired')";
            array_push($params, $this->mapper->format($expiresAt), $id);
        }
        return $this->connection->executeStatement($sql, $params) > 0;
    }

    public function pending(int $limit, ?string $type, DateTimeImmutable $now): array
    {
        [$ready, $params] = $this->readyJobs($type, $now, $limit);
        return $this->records('SELECT ' . self::RECORD_COLUMNS . ' ' . $ready, $params);
    }

    public function failed(int $limit, ?string $type): array
    {
        $sql = 'SELECT ' . self::RECORD_COLUMNS . " FROM {$this->table()} WHERE status = 'failed'";
        $params = [];
        if ($type !== null) {
            [$match, $params] = $this->exactMatch('type', $type);
            $sql .= " AND {$match}";
        }
        return $this->records($sql . ' ORDER BY id DESC LIMIT ' . max(0, $limit), $params);
    }

    public function countByStatus(?string $type): array
    {
        $stats = [];
        foreach (JobStatus::cases() as $status) {
            $stats[$status->value] = 0;
        }
        $sql = "SELECT status, COUNT(*) AS count FROM {$this->table()}";
        $params = [];
        if ($type !== null) {
            [$match, $params] = $this->exactMatch('type', $type);
            $sql .= " WHERE {$match}";
        }
        foreach ($this->connection->fetchAllAssociative($sql . ' GROUP BY status', $params) as $row) {
            $status = $row['status'] ?? null;
            if (is_string($status) && isset($stats[$status])) {
                $stats[$status] = $this->mapper->integer($row, 'count');
            }
        }
        /** @var array{pending: int, in_progress: int, completed: int, failed: int, expired: int} $stats */
        return $stats;
    }

    public function prune(DateTimeImmutable $finishedBefore, array $statuses): int
    {
        $filter = 'status IN (' . implode(', ', array_fill(0, count($statuses), '?')) . ') AND finished_at < ?';
        $params = [...array_map(static fn(JobStatus $status): string => $status->value, $statuses),
            $this->mapper->format($finishedBefore)];
        $deleted = 0;
        do {
            // Bounded batches keep each delete short instead of locking the whole history at once.
            $ids = $this->retrying(fn() => $this->connection->fetchFirstColumn(
                "SELECT id FROM {$this->table()} WHERE {$filter} LIMIT " . self::PRUNE_BATCH,
                $params,
            ));
            if ($ids === []) {
                break;
            }
            $deleted += $this->retrying(fn(): int => (int) $this->connection->executeStatement(
                "DELETE FROM {$this->table()} WHERE id IN (" . implode(', ', array_fill(0, count($ids), '?'))
                . ") AND {$filter}",
                [...$ids, ...$params],
            ));
        } while (count($ids) === self::PRUNE_BATCH);
        return $deleted;
    }

    /** @return array{string, list<string>} The same selection and order for inspection and claims. */
    private function readyJobs(?string $type, DateTimeImmutable $now, int $limit): array
    {
        $time = $this->mapper->format($now);
        $sql = "FROM {$this->table()} WHERE status = 'pending' AND scheduled_at <= ? "
            . 'AND (expires_at IS NULL OR expires_at > ?) AND attempts < max_attempts';
        $params = [$time, $time];
        if ($type !== null) {
            [$match, $typeParams] = $this->exactMatch('type', $type);
            $sql .= " AND {$match}";
            array_push($params, ...$typeParams);
        }
        return [$sql . ' ORDER BY scheduled_at, id LIMIT ' . max(0, $limit), $params];
    }

    /**
     * @param list<string> $params
     * @return array<string, mixed>|false
     */
    private function claimMySql(string $ready, array $params, string $start, string $token, string $lease): array|false
    {
        // Apply only to this transaction. REPEATABLE READ gap locks can deadlock concurrent claims.
        $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        return $this->connection->transactional(function () use ($ready, $params, $start, $token, $lease) {
            $row = $this->connection->fetchAssociative(
                'SELECT ' . self::ATTEMPT_COLUMNS . " {$ready} FOR UPDATE SKIP LOCKED",
                $params,
            );
            if ($row === false) {
                return false;
            }
            $this->connection->executeStatement("{$start} WHERE id = ?", [$token, $lease, $row['id']]);
            $row['attempts'] = $this->mapper->integer($row, 'attempts') + 1;
            $row['claim_token'] = $token;
            $row['lease_until'] = $lease;
            return $row;
        });
    }

    private function leaseTime(DateTimeImmutable $now, DateTimeImmutable $leaseUntil): string
    {
        if ($leaseUntil->getTimestamp() <= $now->getTimestamp()) {
            throw new InvalidArgumentException('The lease deadline must be later than now.');
        }
        return $this->mapper->format($leaseUntil);
    }

    /** @return array{string, list<int|string>} */
    private function owned(ClaimedJob $job): array
    {
        [$token, $params] = $this->exactMatch('claim_token', $job->token);
        return [" WHERE id = ? AND status = 'in_progress' AND {$token}", [$job->id, ...$params]];
    }

    /**
     * @param 'type'|'claim_token' $column
     * @return array{string, list<string>}
     */
    private function exactMatch(string $column, string $value): array
    {
        if (!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return ["{$column} = ?", [$value]];
        }
        // MySQL's default collation ignores case, accents and sometimes trailing spaces. The binary
        // comparison makes the match exact; the collated one keeps the column's index usable for order.
        // Casting the column, not only the value, stops the optimizer from merging the two equalities.
        // The value arrives in the connection charset: compare its bytes in the table's utf8mb4.
        return [
            "{$column} = ? AND CAST({$column} AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)",
            [$value, $value],
        ];
    }

    private function release(
        ClaimedJob $job,
        JobStatus $status,
        string $error,
        DateTimeImmutable $now,
        ?DateTimeImmutable $runAt,
        bool $reclaim,
    ): bool {
        $finished = match ($status) {
            JobStatus::Pending => false,
            JobStatus::Failed, JobStatus::Expired => true,
            default => throw new InvalidArgumentException("An attempt cannot be released as {$status->value}."),
        };
        if ($finished === ($runAt !== null)) {
            throw new InvalidArgumentException('Exactly the pending state requires a next run time.');
        }
        [$owned, $ownedParams] = $this->owned($job);
        $sql = "UPDATE {$this->table()} SET status = ?, error = ?, scheduled_at = COALESCE(?, scheduled_at), "
            . 'finished_at = ?, claim_token = NULL, lease_until = NULL' . $owned;
        $params = [
            $status->value,
            $error,
            $runAt === null ? null : $this->mapper->format($runAt),
            $finished ? $this->mapper->format($now) : null,
            ...$ownedParams,
        ];
        if ($reclaim) {
            // Reclaim only the exact expired lease we read. A concurrent renewal wins.
            $sql .= ' AND lease_until = ? AND lease_until <= ?';
            array_push($params, $this->mapper->format($job->leaseUntil), $this->mapper->format($now));
        }
        return $this->retrying(fn(): int => (int) $this->connection->executeStatement($sql, $params)) > 0;
    }

    /**
     * Repeat a statement the database aborted for a transient lock conflict (deadlock, lock wait
     * timeout, busy SQLite). Only for consumer operations: they must run in autocommit, which this
     * enforces, and repeating a token-guarded transition cannot apply it twice.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function retrying(callable $operation): mixed
    {
        $this->assertAutocommit();
        for ($try = 1;; ++$try) {
            try {
                return $operation();
            } catch (RetryableException $error) {
                if ($try >= self::MAX_TRIES) {
                    throw $error;
                }
                usleep(10_000 * $try);
            }
        }
    }

    private function assertAutocommit(): void
    {
        if ($this->connection->isTransactionActive() || !$this->connection->isAutoCommit()) {
            throw new RuntimeException(
                'Queue consumers require a connection in autocommit without an active transaction.',
            );
        }
    }

    /** Resolved on first use: detecting the platform may open a connection. */
    private function table(): string
    {
        return $this->quotedTable ??= Schema::quoteTable($this->connection, $this->table);
    }

    /** @return list<int|string|null> */
    private function sharedInsertValues(
        string $type,
        DateTimeImmutable $scheduledAt,
        ?DateTimeImmutable $expiresAt,
        RetryPolicy $retryPolicy,
        DateTimeImmutable $now,
    ): array {
        return [
            $type,
            $this->mapper->format($scheduledAt),
            $expiresAt === null ? null : $this->mapper->format($expiresAt),
            $retryPolicy->maxAttempts,
            $retryPolicy->baseDelay,
            $retryPolicy->maxDelay,
            $this->mapper->format($now),
        ];
    }

    /**
     * @param list<mixed> $params
     * @return list<JobRecord>
     */
    private function records(string $sql, array $params): array
    {
        return array_map($this->mapper->record(...), $this->connection->fetchAllAssociative($sql, $params));
    }
}
