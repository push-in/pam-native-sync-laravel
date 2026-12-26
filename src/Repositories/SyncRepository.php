<?php

declare(strict_types=1);

namespace Pam\Native\LaravelSync\Repositories;

use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Pam\Native\LaravelSync\Domain\AppliedChange;
use Pam\Native\LaravelSync\Domain\IncomingOperation;
use Pam\Native\LaravelSync\Domain\OperationStatus;
use Pam\Native\LaravelSync\Domain\PushOutcome;
use Pam\Native\LaravelSync\Domain\SyncOperationKind;

final readonly class SyncRepository
{
    public function __construct(private ConnectionInterface $database) {}

    public function transaction(callable $callback): mixed { return $this->database->transaction($callback); }

    public function outcome(string $subject, string $client, string $operation): ?PushOutcome
    {
        $row = $this->database->table('pam_sync_operations')->where(['subject_id'=>$subject,'client_id'=>$client,'operation_id'=>$operation])->first();
        return $row ? new PushOutcome($operation, OperationStatus::from((int)$row->operation_status), $row->message === null ? null : (string)$row->message) : null;
    }

    public function lockedOutcome(string $subject, string $client, string $operation): ?PushOutcome
    {
        $row = $this->database->table('pam_sync_operations')
            ->where([
                'subject_id' => $subject,
                'client_id' => $client,
                'operation_id' => $operation,
            ])
            ->lockForUpdate()
            ->first();

        return $row
            ? new PushOutcome(
                $operation,
                OperationStatus::from((int) $row->operation_status),
                $row->message === null ? null : (string) $row->message,
            )
            : null;
    }

    public function claim(string $subject, IncomingOperation $operation): bool
    {
        return $this->database->table('pam_sync_operations')->insertOrIgnore([
            'subject_id' => $subject,
            'client_id' => $operation->clientIdentifier,
            'operation_id' => $operation->identifier,
            'collection_name' => $operation->collection,
            'record_id' => $operation->recordIdentifier,
            'operation_kind' => $operation->kind->value,
            'operation_status' => OperationStatus::Processing->value,
            'message' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]) === 1;
    }

    public function completeOutcome(
        string $subject,
        IncomingOperation $operation,
        PushOutcome $outcome,
    ): void {
        $updated = $this->database->table('pam_sync_operations')
            ->where([
                'subject_id' => $subject,
                'client_id' => $operation->clientIdentifier,
                'operation_id' => $operation->identifier,
                'operation_status' => OperationStatus::Processing->value,
            ])
            ->update([
                'operation_status' => $outcome->status->value,
                'message' => $outcome->message,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            throw new \LogicException('The claimed sync operation could not be completed.');
        }
    }

    public function append(string $subject, AppliedChange $change): void
    {
        $this->database->table('pam_sync_changes')->insert([
            'subject_id'=>$subject,'collection_name'=>$change->collection,'record_id'=>$change->recordIdentifier,
            'operation_kind'=>$change->kind->value,'payload'=>json_encode($change->payload, JSON_THROW_ON_ERROR),
            'record_version'=>$change->version,'server_timestamp_ms'=>$change->serverTimestampMillis,
            'created_at'=>now(),'updated_at'=>now(),
        ]);
    }

    /** @return list<AppliedChange> */
    public function changes(string $subject, int $after, int $limit): array
    {
        return $this->database->table('pam_sync_changes')->where('subject_id',$subject)->where('sequence','>',$after)->orderBy('sequence')->limit($limit)->get()->map(static fn(object $row)=>new AppliedChange(
            (string)$row->collection_name,(string)$row->record_id,SyncOperationKind::from((int)$row->operation_kind),
            (array)json_decode((string)$row->payload,true,512,JSON_THROW_ON_ERROR),(int)$row->record_version,(int)$row->server_timestamp_ms
        ))->all();
    }

    public function lastSequence(string $subject, int $after, int $limit): int
    {
        $value=$this->database->table('pam_sync_changes')->where('subject_id',$subject)->where('sequence','>',$after)->orderBy('sequence')->limit($limit)->pluck('sequence')->last();
        return $value === null ? $after : (int)$value;
    }

    /**
     * Deletes completed operation outcomes last updated before the cutoff.
     * A client retrying such an operation afterwards has it applied again.
     */
    public function pruneOperations(DateTimeInterface $before, int $chunk = 1_000): int
    {
        $deleted = 0;
        $after = 0;
        do {
            $ids = $this->database->table('pam_sync_operations')
                ->where('id', '>', $after)
                ->where('updated_at', '<', $before)
                ->where('operation_status', '!=', OperationStatus::Processing->value)
                ->orderBy('id')
                ->limit($chunk)
                ->pluck('id')
                ->all();
            if ($ids === []) {
                break;
            }
            $deleted += $this->database->table('pam_sync_operations')->whereIn('id', $ids)->delete();
            $after = (int) end($ids);
        } while (count($ids) === $chunk);

        return $deleted;
    }

    /**
     * Deletes changes created before the cutoff that a newer change of the same
     * record supersedes. The latest change of every record, deletions included,
     * stays in the feed, so a client pulling from any cursor (or from none)
     * still ends with every record's current state.
     */
    public function pruneSupersededChanges(DateTimeInterface $before, int $chunk = 1_000): int
    {
        $deleted = 0;
        $after = 0;
        do {
            $sequences = $this->database->table('pam_sync_changes as old')
                ->where('old.sequence', '>', $after)
                ->where('old.created_at', '<', $before)
                ->whereExists(static function (Builder $newer): void {
                    $newer->selectRaw('1')
                        ->from('pam_sync_changes as newer')
                        ->whereColumn('newer.subject_id', 'old.subject_id')
                        ->whereColumn('newer.collection_name', 'old.collection_name')
                        ->whereColumn('newer.record_id', 'old.record_id')
                        ->whereColumn('newer.sequence', '>', 'old.sequence');
                })
                ->orderBy('old.sequence')
                ->limit($chunk)
                ->pluck('old.sequence')
                ->all();
            if ($sequences === []) {
                break;
            }
            $deleted += $this->database->table('pam_sync_changes')->whereIn('sequence', $sequences)->delete();
            $after = (int) end($sequences);
        } while (count($sequences) === $chunk);

        return $deleted;
    }
}
