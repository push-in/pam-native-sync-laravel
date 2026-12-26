<?php

declare(strict_types=1);

namespace Pam\Native\LaravelSync\Tests;

use InvalidArgumentException;
use Pam\Native\LaravelSync\CursorCodec;
use Pam\Native\LaravelSync\Domain\OperationStatus;
use Pam\Native\LaravelSync\Domain\SyncOperationKind;
use Pam\Native\LaravelSync\SyncCollectionRegistry;

final class SyncEndpointTest extends TestCase
{
    private NotesHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->handler = new NotesHandler();
        $this->app->make(SyncCollectionRegistry::class)->register($this->handler);
    }

    public function testPushPullAndIdempotency(): void
    {
        $first = $this->postJson('/pam-native/sync', $this->payload())
            ->assertOk()
            ->assertJsonPath('outcomes.0.status', OperationStatus::Applied->value)
            ->assertJsonPath('changes.0.version', 1);
        $cursor = $first->json('cursor');

        $this->postJson('/pam-native/sync', $this->payload())
            ->assertOk()
            ->assertJsonCount(1, 'outcomes');
        $this->assertSame(1, $this->handler->calls);

        $this->postJson('/pam-native/sync', [
            'clientId' => 'device-1',
            'cursor' => $cursor,
            'operations' => [],
        ])->assertOk()->assertJsonCount(0, 'changes');
    }

    public function testConflictIsTypedIdempotentAndNotLoggedAsChange(): void
    {
        $payload = $this->payload('op-conflict', 99);
        $this->postJson('/pam-native/sync', $payload)
            ->assertOk()
            ->assertJsonPath('outcomes.0.status', OperationStatus::Conflict->value)
            ->assertJsonCount(0, 'changes');
        $this->postJson('/pam-native/sync', $payload)
            ->assertOk()
            ->assertJsonPath('outcomes.0.status', OperationStatus::Conflict->value)
            ->assertJsonCount(0, 'changes');

        $this->assertSame(1, $this->handler->calls);
        $this->assertDatabaseHas('pam_sync_operations', [
            'operation_id' => 'op-conflict',
            'operation_status' => OperationStatus::Conflict->value,
        ]);
        $this->assertDatabaseMissing('pam_sync_operations', [
            'operation_status' => OperationStatus::Processing->value,
        ]);
    }

    public function testDeletePayloadAndTamperedCursorAreRejected(): void
    {
        $delete = $this->payload('op-delete');
        $delete['operations'][0]['kind'] = SyncOperationKind::Delete->value;
        $this->postJson('/pam-native/sync', $delete)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('operations.0.payload');
        $this->postJson('/pam-native/sync', [
            'clientId' => 'device-1',
            'cursor' => 'tampered.cursor',
            'operations' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('cursor');
    }

    public function testPayloadSizeIsBounded(): void
    {
        config(['pam-native-sync.max_payload_bytes' => 64]);
        // {"title":"…"} is 12 bytes of JSON around the title.
        $atLimit = $this->payload('op-limit');
        $atLimit['operations'][0]['payload'] = ['title' => str_repeat('x', 52)];
        $this->postJson('/pam-native/sync', $atLimit)
            ->assertOk()
            ->assertJsonPath('outcomes.0.status', OperationStatus::Applied->value);

        $tooLarge = $this->payload('op-large');
        $tooLarge['operations'][0]['payload'] = ['title' => str_repeat('x', 53)];
        $this->postJson('/pam-native/sync', $tooLarge)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['operations.0.payload' => 'larger than 64 bytes']);

        // Escaped characters count as stored: "é" is 6 bytes (\u00e9) of JSON.
        $escaped = $this->payload('op-escaped');
        $escaped['operations'][0]['payload'] = ['title' => str_repeat('é', 9)];
        $this->postJson('/pam-native/sync', $escaped)->assertUnprocessable();
        $this->assertSame(1, $this->handler->calls);
    }

    public function testSubjectsAreIsolated(): void
    {
        $response = $this->postJson('/pam-native/sync', $this->payload())->assertOk();
        $this->actingAs(new TestUser('user-2'));
        $this->postJson('/pam-native/sync', [
            'clientId' => 'device-2',
            'cursor' => null,
            'operations' => [],
        ])->assertOk()->assertJsonCount(0, 'changes')->assertJsonMissing([
            'title' => 'Offline',
        ]);
        $this->assertNotSame($response->json('cursor'), '');
    }

    public function testCursorOfAnotherSubjectIsRejectedAndTheFeedRestarts(): void
    {
        $this->actingAs(new TestUser('user-2'));
        $this->postJson('/pam-native/sync', $this->payload('op-bob', 0, 'bob-note'))->assertOk();
        $this->actingAs(new TestUser('user-1'));
        $alice = $this->postJson('/pam-native/sync', $this->payload('op-alice', 0, 'alice-note'))
            ->assertOk()
            ->assertJsonPath('changes.0.recordId', 'alice-note');

        // Bob signs in on Alice's device without clearing her cursor. His
        // change sits below her position in the global sequence.
        $this->actingAs(new TestUser('user-2'));
        $this->postJson('/pam-native/sync', [
            'clientId' => 'device-1',
            'cursor' => $alice->json('cursor'),
            'operations' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('cursor');

        $this->postJson('/pam-native/sync', [
            'clientId' => 'device-1',
            'cursor' => null,
            'operations' => [],
        ])->assertOk()
            ->assertJsonCount(1, 'changes')
            ->assertJsonPath('changes.0.recordId', 'bob-note');
    }

    public function testUnboundCursorIsAnsweredWithABoundOneDuringTheTransition(): void
    {
        $this->postJson('/pam-native/sync', $this->payload())->assertOk();

        $cursor = $this->postJson('/pam-native/sync', [
            'clientId' => 'device-1',
            'cursor' => $this->unboundCursor(0),
            'operations' => [],
        ])->assertOk()->assertJsonCount(1, 'changes')->json('cursor');

        $codec = new CursorCodec('test-secret-key');
        $this->assertSame(1, $codec->decode($cursor, 'user-1'));
        $this->expectException(InvalidArgumentException::class);
        $codec->decode($cursor, 'user-2');
    }

    public function testUnboundCursorIsRejectedOnceTheTransitionEnds(): void
    {
        $this->app['config']->set('pam-native-sync.accept_unbound_cursors', false);
        $this->app->forgetInstance(CursorCodec::class);

        $this->postJson('/pam-native/sync', [
            'clientId' => 'device-1',
            'cursor' => $this->unboundCursor(0),
            'operations' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('cursor');
    }

    /** A cursor as releases without subject binding signed it. */
    private function unboundCursor(int $sequence): string
    {
        $payload = rtrim(strtr(base64_encode((string) $sequence), '+/', '-_'), '=');

        return $payload.'.'.rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, 'test-secret-key', true)), '+/', '-_'), '=');
    }

    public function testOperationStatusProtocolIsSequential(): void
    {
        $this->assertSame([1, 2, 3, 4], array_column(OperationStatus::cases(), 'value'));
        $this->assertSame([1, 2], array_column(SyncOperationKind::cases(), 'value'));
    }

    /** @return array<string, mixed> */
    private function payload(string $identifier = 'op-1', int $baseVersion = 0, string $record = 'note-1'): array
    {
        return [
            'clientId' => 'device-1',
            'operations' => [[
                'id' => $identifier,
                'collection' => 'notes',
                'recordId' => $record,
                'kind' => 1,
                'payload' => ['title' => 'Offline'],
                'baseVersion' => $baseVersion,
                'clientTimestampMillis' => 1_000,
            ]],
            'limit' => 100,
        ];
    }
}
