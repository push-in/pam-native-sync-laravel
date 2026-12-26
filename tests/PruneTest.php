<?php

declare(strict_types=1);

namespace Pam\Native\LaravelSync\Tests;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Pam\Native\LaravelSync\Domain\OperationStatus;
use Pam\Native\LaravelSync\Repositories\SyncRepository;

final class PruneTest extends TestCase
{
    public function testPruneKeepsTheLatestChangeOfEveryRecord(): void
    {
        $old = now()->subDays(40);
        $recent = now()->subDays(5);
        $this->change('user-1', 'notes', 'a', 1, $old);      // superseded by a/2 -> pruned
        $this->change('user-1', 'notes', 'b', 1, $old);      // superseded by the recent b/2 -> pruned
        $this->change('user-1', 'notes', 'a', 2, $old);      // superseded by a/3 -> pruned
        $this->change('user-1', 'notes', 'c', 1, $old);      // superseded by the deletion -> pruned
        $this->change('user-1', 'notes', 'c', 2, $old, 2);   // tombstone, latest of c -> kept
        $this->change('user-2', 'notes', 'b', 1, $old);      // other subject: user-1's b is not newer
        $this->change('user-1', 'tasks', 'a', 1, $old);      // other collection, same id -> kept
        $this->change('user-1', 'notes', 'a', 3, $recent);   // latest of a -> kept
        $this->change('user-1', 'notes', 'b', 2, $recent);   // latest of b -> kept
        $this->change('user-1', 'notes', 'd', 1, $recent);   // recent, superseded below -> kept (inside retention)
        $this->change('user-1', 'notes', 'd', 2, $recent);

        $this->artisan('pam-native-sync:prune')
            ->expectsOutputToContain('0 operation outcomes and 4 superseded changes older than 30 days')
            ->assertSuccessful();

        $this->assertSame([
            'user-1 notes c 2',
            'user-2 notes b 1',
            'user-1 tasks a 1',
            'user-1 notes a 3',
            'user-1 notes b 2',
            'user-1 notes d 1',
            'user-1 notes d 2',
        ], $this->remainingChanges());
    }

    public function testAFreshClientStillReceivesEveryRecordAfterPruning(): void
    {
        $old = now()->subDays(40);
        $this->change('user-1', 'notes', 'n-1', 1, $old);
        $this->change('user-1', 'notes', 'n-2', 1, $old);
        $this->change('user-1', 'notes', 'n-1', 2, $old);

        $this->artisan('pam-native-sync:prune')->assertSuccessful();

        $this->postJson('/pam-native/sync', ['clientId' => 'new-device', 'operations' => []])
            ->assertOk()
            ->assertJsonCount(2, 'changes')
            ->assertJsonPath('changes.0.recordId', 'n-2')
            ->assertJsonPath('changes.1.recordId', 'n-1')
            ->assertJsonPath('changes.1.version', 2);
    }

    public function testPruneDeletesOnlyOldCompletedOperations(): void
    {
        $this->operation('old-applied', OperationStatus::Applied, now()->subDays(31));
        $this->operation('old-rejected', OperationStatus::Rejected, now()->subDays(90));
        $this->operation('old-processing', OperationStatus::Processing, now()->subDays(90));
        $this->operation('recent', OperationStatus::Applied, now()->subDays(29));

        $this->artisan('pam-native-sync:prune')
            ->expectsOutputToContain('Pruned 2 operation outcomes and 0 superseded changes')
            ->assertSuccessful();

        $this->assertSame(
            ['old-processing', 'recent'],
            DB::table('pam_sync_operations')->orderBy('operation_id')->pluck('operation_id')->all(),
        );
    }

    public function testRepositoryPrunesAcrossChunks(): void
    {
        $old = now()->subDays(40);
        for ($version = 1; $version <= 7; $version++) {
            $this->change('user-1', 'notes', 'a', $version, $old);
            $this->operation("op-{$version}", OperationStatus::Applied, $old);
        }
        $repository = $this->app->make(SyncRepository::class);

        $this->assertSame(7, $repository->pruneOperations(now()->subDays(30), 2));
        $this->assertSame(6, $repository->pruneSupersededChanges(now()->subDays(30), 2));
        $this->assertSame(['user-1 notes a 7'], $this->remainingChanges());
    }

    public function testDaysOptionOverridesTheConfiguration(): void
    {
        $this->change('user-1', 'notes', 'a', 1, now()->subDays(10));
        $this->change('user-1', 'notes', 'a', 2, now());

        $this->artisan('pam-native-sync:prune')->assertSuccessful();
        $this->assertCount(2, $this->remainingChanges());

        $this->artisan('pam-native-sync:prune', ['--days' => '7'])
            ->expectsOutputToContain('1 superseded changes older than 7 days')
            ->assertSuccessful();
        $this->assertSame(['user-1 notes a 2'], $this->remainingChanges());
    }

    public function testNullRetentionDisablesPruning(): void
    {
        config(['pam-native-sync.retention_days' => null]);
        $this->change('user-1', 'notes', 'a', 1, now()->subYears(2));
        $this->change('user-1', 'notes', 'a', 2, now()->subYears(2));

        $this->artisan('pam-native-sync:prune')
            ->expectsOutputToContain('Sync retention is disabled')
            ->assertSuccessful();
        $this->assertCount(2, $this->remainingChanges());
    }

    public function testInvalidRetentionIsRefused(): void
    {
        $this->change('user-1', 'notes', 'a', 1, now()->subDays(40));
        $this->change('user-1', 'notes', 'a', 2, now()->subDays(40));

        foreach (['0', '-3', 'abc', '1.5'] as $days) {
            $this->artisan('pam-native-sync:prune', ['--days' => $days])
                ->expectsOutputToContain('at least 1')
                ->assertExitCode(2);
        }
        config(['pam-native-sync.retention_days' => 0]);
        $this->artisan('pam-native-sync:prune')->assertExitCode(2);
        $this->assertCount(2, $this->remainingChanges());
    }

    private function change(string $subject, string $collection, string $record, int $version, Carbon $at, int $kind = 1): void
    {
        DB::table('pam_sync_changes')->insert([
            'subject_id' => $subject,
            'collection_name' => $collection,
            'record_id' => $record,
            'operation_kind' => $kind,
            'payload' => $kind === 2 ? '[]' : json_encode(['v' => $version]),
            'record_version' => $version,
            'server_timestamp_ms' => $at->getTimestampMs(),
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function operation(string $id, OperationStatus $status, Carbon $at): void
    {
        DB::table('pam_sync_operations')->insert([
            'subject_id' => 'user-1',
            'client_id' => 'device-1',
            'operation_id' => $id,
            'collection_name' => 'notes',
            'record_id' => 'a',
            'operation_kind' => 1,
            'operation_status' => $status->value,
            'message' => null,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    /** @return list<string> */
    private function remainingChanges(): array
    {
        return DB::table('pam_sync_changes')->orderBy('sequence')->get()
            ->map(static fn (object $row): string => "{$row->subject_id} {$row->collection_name} {$row->record_id} {$row->record_version}")
            ->all();
    }
}
