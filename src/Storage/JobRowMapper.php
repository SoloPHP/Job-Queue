<?php

declare(strict_types=1);

namespace Solo\JobQueue\Storage;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Solo\JobQueue\ClaimedJob;
use Solo\JobQueue\JobRecord;
use Solo\JobQueue\JobStatus;
use Solo\JobQueue\RetryPolicy;

/** @internal Converts between DBAL column values and queue value objects. */
final readonly class JobRowMapper
{
    private DateTimeZone $utc;

    public function __construct()
    {
        $this->utc = new DateTimeZone('UTC');
    }

    public function format(DateTimeImmutable $date): string
    {
        return $date->setTimezone($this->utc)->format('Y-m-d H:i:s');
    }

    /** @param array<string, mixed> $row */
    public function claimed(array $row): ClaimedJob
    {
        return new ClaimedJob(
            id: $this->integer($row, 'id'),
            name: $this->string($row, 'name'),
            payload: $this->string($row, 'payload'),
            attempt: $this->integer($row, 'attempts'),
            token: $this->string($row, 'claim_token'),
            leaseUntil: $this->date($row, 'lease_until'),
            retryPolicy: new RetryPolicy(
                maxAttempts: $this->integer($row, 'max_attempts'),
                baseDelay: $this->integer($row, 'base_delay'),
                maxDelay: $this->integer($row, 'max_delay'),
            ),
            expiresAt: $this->nullableDate($row, 'expires_at'),
        );
    }

    /** @param array<string, mixed> $row */
    public function record(array $row): JobRecord
    {
        $error = $row['error'] ?? null;
        return new JobRecord(
            id: $this->integer($row, 'id'),
            name: $this->string($row, 'name'),
            type: $this->string($row, 'type'),
            status: JobStatus::from($this->string($row, 'status')),
            attempts: $this->integer($row, 'attempts'),
            maxAttempts: $this->integer($row, 'max_attempts'),
            error: is_string($error) ? $error : null,
            payload: $this->string($row, 'payload'),
            scheduledAt: $this->date($row, 'scheduled_at'),
            expiresAt: $this->nullableDate($row, 'expires_at'),
            createdAt: $this->date($row, 'created_at'),
            finishedAt: $this->nullableDate($row, 'finished_at'),
        );
    }

    /** @param array<array-key, mixed> $row */
    public function integer(array $row, string $key): int
    {
        if (!isset($row[$key]) || !is_numeric($row[$key])) {
            throw new RuntimeException("Invalid integer column {$key} in stored job.");
        }
        return (int) $row[$key];
    }

    /** @param array<string, mixed> $row */
    private function string(array $row, string $key): string
    {
        if (!isset($row[$key]) || !is_string($row[$key])) {
            throw new RuntimeException("Invalid string column {$key} in stored job.");
        }
        return $row[$key];
    }

    /** @param array<string, mixed> $row */
    private function date(array $row, string $key): DateTimeImmutable
    {
        return new DateTimeImmutable($this->string($row, $key), $this->utc);
    }

    /** @param array<string, mixed> $row */
    private function nullableDate(array $row, string $key): ?DateTimeImmutable
    {
        return ($row[$key] ?? null) === null ? null : $this->date($row, $key);
    }
}
