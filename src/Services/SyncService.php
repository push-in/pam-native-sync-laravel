<?php

declare(strict_types=1);

namespace Pam\Native\LaravelSync\Services;

use Illuminate\Contracts\Debug\ExceptionHandler;
use InvalidArgumentException;
use LogicException;
use Pam\Native\LaravelSync\CursorCodec;
use Pam\Native\LaravelSync\Domain\AppliedChange;
use Pam\Native\LaravelSync\Domain\IncomingOperation;
use Pam\Native\LaravelSync\Domain\OperationStatus;
use Pam\Native\LaravelSync\Domain\PushOutcome;
use Pam\Native\LaravelSync\Domain\SyncConflictException;
use Pam\Native\LaravelSync\Domain\SyncEnvelope;
use Pam\Native\LaravelSync\Domain\SyncOperationKind;
use Pam\Native\LaravelSync\Domain\SyncRejectedException;
use Pam\Native\LaravelSync\Repositories\SyncRepository;
use Pam\Native\LaravelSync\SyncCollectionRegistry;
use Throwable;

final readonly class SyncService
{
    /** Outcome message for failures whose details must stay on the server. */
    public const string REJECTED_MESSAGE = 'The operation was rejected.';

    private const int MESSAGE_BYTES = 1_024;

    public function __construct(
        private SyncRepository $repository,
        private SyncCollectionRegistry $registry,
        private CursorCodec $cursor,
        private ExceptionHandler $exceptions,
    ) {}

    /** @param list<array<string, mixed>> $rawOperations */
    public function synchronize(
        string $subject,
        string $client,
        array $rawOperations,
        ?string $cursor,
        int $limit,
    ): SyncEnvelope {
        if ($subject === '') {
            throw new InvalidArgumentException('An authenticated sync subject is required.');
        }

        $outcomes = [];
        foreach ($rawOperations as $raw) {
            $operation = new IncomingOperation(
                (string) $raw['id'],
                $client,
                (string) $raw['collection'],
                (string) $raw['recordId'],
                SyncOperationKind::from((int) $raw['kind']),
                (array) ($raw['payload'] ?? []),
                (int) $raw['baseVersion'],
                (int) $raw['clientTimestampMillis'],
            );
            $existing = $this->repository->outcome(
                $subject,
                $client,
                $operation->identifier,
            );
            if ($existing !== null && $existing->status !== OperationStatus::Processing) {
                $outcomes[] = $existing;

                continue;
            }

            $outcomes[] = $this->applyOperation($subject, $operation);
        }

        $after = $this->cursor->decode($cursor, $subject);
        $rows = $this->repository->changes($subject, $after, $limit + 1);
        $hasMore = count($rows) > $limit;
        $changes = array_slice($rows, 0, $limit);
        $sequence = $this->repository->lastSequence($subject, $after, count($changes));

        return new SyncEnvelope(
            $outcomes,
            $changes,
            $this->cursor->encode($sequence, $subject),
            $hasMore,
        );
    }

    private function applyOperation(string $subject, IncomingOperation $operation): PushOutcome
    {
        return $this->repository->transaction(function () use ($subject, $operation): PushOutcome {
            if (!$this->repository->claim($subject, $operation)) {
                $existing = $this->repository->lockedOutcome(
                    $subject,
                    $operation->clientIdentifier,
                    $operation->identifier,
                );
                if ($existing === null || $existing->status === OperationStatus::Processing) {
                    throw new LogicException('A claimed sync operation has no completed outcome.');
                }

                return $existing;
            }

            try {
                $change = $this->repository->transaction(
                    fn (): AppliedChange => $this->applyHandler($subject, $operation),
                );
                $outcome = new PushOutcome(
                    $operation->identifier,
                    OperationStatus::Applied,
                );
            } catch (SyncConflictException $error) {
                $outcome = new PushOutcome(
                    $operation->identifier,
                    OperationStatus::Conflict,
                    self::clientMessage($error->getMessage()),
                );
            } catch (SyncRejectedException $error) {
                $outcome = new PushOutcome(
                    $operation->identifier,
                    OperationStatus::Rejected,
                    self::clientMessage($error->getMessage()),
                );
            } catch (Throwable $error) {
                // Database and handler errors carry SQL, bindings and other
                // server data: log them, never send or store them.
                $this->exceptions->report($error);
                $outcome = new PushOutcome(
                    $operation->identifier,
                    OperationStatus::Rejected,
                    self::REJECTED_MESSAGE,
                );
            }

            $this->repository->completeOutcome($subject, $operation, $outcome);

            return $outcome;
        });
    }

    private function applyHandler(string $subject, IncomingOperation $operation): AppliedChange
    {
        try {
            $handler = $this->registry->get($operation->collection);
        } catch (InvalidArgumentException) {
            // The collection name comes from the client and passed validation.
            throw new SyncRejectedException(
                "No sync handler registered for {$operation->collection}.",
            );
        }
        $change = $handler->apply($subject, $operation);
        if ($change->collection !== $operation->collection
            || $change->recordIdentifier !== $operation->recordIdentifier) {
            throw new InvalidArgumentException('Handler returned a change for a different record.');
        }
        $this->repository->append($subject, $change);

        return $change;
    }

    /** Keeps a client-facing message valid UTF-8 within the stored column size. */
    private static function clientMessage(string $message): string
    {
        return mb_strcut(mb_scrub($message, 'UTF-8'), 0, self::MESSAGE_BYTES, 'UTF-8');
    }
}
