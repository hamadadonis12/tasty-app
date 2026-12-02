<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Providers\EventPublisher;
use Closure;

/**
 * Stands in for Kafka in the outbox tests: keeps what it was given, and fails
 * the messages a test says should fail.
 */
final class RecordingEventPublisher implements EventPublisher
{
    /** @var list<array{topic: string, key: string, value: string, headers: array<string, string>}> */
    public array $published = [];

    /** @var (Closure(array{topic: string, key: string, value: string, headers: array<string, string>}): ?string)|null */
    public ?Closure $failWhen = null;

    public ?\Throwable $throw = null;

    public function publish(array $messages): array
    {
        if ($this->throw !== null) {
            throw $this->throw;
        }

        $failures = [];

        foreach ($messages as $i => $message) {
            $reason = $this->failWhen === null ? null : ($this->failWhen)($message);

            if ($reason !== null) {
                $failures[$i] = $reason;

                continue;
            }

            $this->published[] = $message;
        }

        return $failures;
    }

    public function name(): string
    {
        return 'recording';
    }

    /** @return list<string> the event types published, in order */
    public function types(): array
    {
        return array_map(fn (array $m): string => (string) json_decode($m['value'], true)['type'], $this->published);
    }
}
