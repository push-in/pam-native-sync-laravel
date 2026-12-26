<?php

declare(strict_types=1);

namespace Pam\Native\LaravelSync\Tests;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Pam\Native\LaravelSync\Contracts\SyncCollectionHandler;
use Pam\Native\LaravelSync\Domain\AppliedChange;
use Pam\Native\LaravelSync\Domain\IncomingOperation;
use Pam\Native\LaravelSync\Domain\OperationStatus;
use Pam\Native\LaravelSync\Domain\SyncRejectedException;
use Pam\Native\LaravelSync\Services\SyncService;
use Pam\Native\LaravelSync\SyncCollectionRegistry;
use RuntimeException;

final class RejectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant');
            $table->string('email')->unique();
            $table->string('api_secret');
        });
        DB::table('accounts')->insert([
            'tenant' => 'acme-internal',
            'email' => 'victim@example.test',
            'api_secret' => 'sk_live_SERVER_SIDE',
        ]);
        $registry = $this->app->make(SyncCollectionRegistry::class);
        $registry->register(new AccountsHandler());
        $registry->register(new ThrowingHandler());
    }

    public function testDatabaseErrorIsReportedButNeverSentOrStored(): void
    {
        Exceptions::fake();
        $payload = $this->operation('accounts', ['email' => 'victim@example.test']);

        foreach ([1, 2] as $attempt) {
            $response = $this->postJson('/pam-native/sync', $payload)
                ->assertOk()
                ->assertJsonPath('outcomes.0.status', OperationStatus::Rejected->value)
                ->assertJsonPath('outcomes.0.message', SyncService::REJECTED_MESSAGE)
                ->assertJsonCount(0, 'changes');
            foreach (['sk_live_SERVER_SIDE', 'acme-internal', 'victim@', 'SQLSTATE', 'insert into'] as $secret) {
                $this->assertStringNotContainsString($secret, $response->getContent(), "attempt {$attempt}");
            }
        }

        Exceptions::assertReported(fn (UniqueConstraintViolationException $error): bool => str_contains($error->getMessage(), 'sk_live_SERVER_SIDE'));
        Exceptions::assertReportedCount(1);
        $this->assertDatabaseHas('pam_sync_operations', [
            'operation_id' => 'op-1',
            'operation_status' => OperationStatus::Rejected->value,
            'message' => SyncService::REJECTED_MESSAGE,
        ]);
        $this->assertSame(1, DB::table('accounts')->count());
    }

    public function testAnyOtherHandlerErrorGetsTheFixedMessage(): void
    {
        Exceptions::fake();
        $this->postJson('/pam-native/sync', $this->operation('throwing', ['mode' => 'runtime']))
            ->assertOk()
            ->assertJsonPath('outcomes.0.status', OperationStatus::Rejected->value)
            ->assertJsonPath('outcomes.0.message', SyncService::REJECTED_MESSAGE);

        Exceptions::assertReported(fn (RuntimeException $error): bool => $error->getMessage() === 'internal path /srv/app/secret.php');
    }

    public function testSyncRejectedExceptionMessageReachesTheClient(): void
    {
        Exceptions::fake();
        $this->postJson('/pam-native/sync', $this->operation('throwing', ['mode' => 'rejected']))
            ->assertOk()
            ->assertJsonPath('outcomes.0.status', OperationStatus::Rejected->value)
            ->assertJsonPath('outcomes.0.message', 'Title is required.');

        Exceptions::assertNothingReported();
    }

    public function testUnknownCollectionIsRejectedWithItsName(): void
    {
        Exceptions::fake();
        $this->postJson('/pam-native/sync', $this->operation('tasks', ['title' => 'x']))
            ->assertOk()
            ->assertJsonPath('outcomes.0.status', OperationStatus::Rejected->value)
            ->assertJsonPath('outcomes.0.message', 'No sync handler registered for tasks.');

        Exceptions::assertNothingReported();
    }

    public function testClientMessagesAreCutAsValidUtf8WithinTheColumn(): void
    {
        $this->postJson('/pam-native/sync', $this->operation('throwing', ['mode' => 'long']))
            ->assertOk();

        $message = (string) DB::table('pam_sync_operations')->value('message');
        $this->assertTrue(mb_check_encoding($message, 'UTF-8'));
        $this->assertLessThanOrEqual(1_024, strlen($message));
        $this->assertGreaterThan(1_020, strlen($message));
        $this->assertStringStartsWith('ab€€', $message);
    }

    public function testUpgradeMigrationRedactsStoredRejections(): void
    {
        $row = [
            'subject_id' => 'user-1',
            'client_id' => 'device-1',
            'collection_name' => 'accounts',
            'record_id' => 'r-1',
            'operation_kind' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        DB::table('pam_sync_operations')->insert([
            $row + ['operation_id' => 'leaked', 'operation_status' => OperationStatus::Rejected->value, 'message' => 'SQLSTATE[23000] ... sk_live_SERVER_SIDE'],
            $row + ['operation_id' => 'conflict', 'operation_status' => OperationStatus::Conflict->value, 'message' => 'Version conflict.'],
            $row + ['operation_id' => 'applied', 'operation_status' => OperationStatus::Applied->value, 'message' => null],
        ]);

        (require __DIR__.'/../database/migrations/2026_12_26_000000_redact_pam_sync_rejected_messages.php')->up();

        $messages = DB::table('pam_sync_operations')->orderBy('id')->pluck('message', 'operation_id')->all();
        $this->assertSame([
            'leaked' => SyncService::REJECTED_MESSAGE,
            'conflict' => 'Version conflict.',
            'applied' => null,
        ], $messages);
        $this->postJson('/pam-native/sync', $this->operation('accounts', ['email' => 'new@example.test'], 'leaked', 'r-1'))
            ->assertOk()
            ->assertJsonPath('outcomes.0.message', SyncService::REJECTED_MESSAGE);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function operation(string $collection, array $payload, string $id = 'op-1', string $record = 'r-1'): array
    {
        return [
            'clientId' => 'device-1',
            'operations' => [[
                'id' => $id,
                'collection' => $collection,
                'recordId' => $record,
                'kind' => 1,
                'payload' => $payload,
                'baseVersion' => 0,
                'clientTimestampMillis' => 1_000,
            ]],
        ];
    }
}

/** An ordinary handler: copies server-side fields and inserts the client's e-mail. */
final class AccountsHandler implements SyncCollectionHandler
{
    public function collection(): string
    {
        return 'accounts';
    }

    public function apply(string $subjectIdentifier, IncomingOperation $operation): AppliedChange
    {
        DB::table('accounts')->insert([
            'tenant' => 'acme-internal',
            'email' => (string) $operation->payload['email'],
            'api_secret' => 'sk_live_SERVER_SIDE',
        ]);

        return new AppliedChange('accounts', $operation->recordIdentifier, $operation->kind, [], 1, 1);
    }
}

final class ThrowingHandler implements SyncCollectionHandler
{
    public function collection(): string
    {
        return 'throwing';
    }

    public function apply(string $subjectIdentifier, IncomingOperation $operation): AppliedChange
    {
        throw match ($operation->payload['mode']) {
            'rejected' => new SyncRejectedException('Title is required.'),
            'long' => new SyncRejectedException('ab'.str_repeat('€', 400)."\xFF"),
            default => new RuntimeException('internal path /srv/app/secret.php'),
        };
    }
}
