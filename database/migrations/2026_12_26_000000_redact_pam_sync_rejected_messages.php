<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Pam\Native\LaravelSync\Domain\OperationStatus;
use Pam\Native\LaravelSync\Services\SyncService;

/*
 * Before 0.3.3 a rejected outcome stored the raw exception message (for a
 * database error: the SQL with its bindings) and replayed it to the client on
 * every retry. No earlier version had a client-facing rejection, so every
 * stored rejection message is replaced by the fixed one.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('pam_sync_operations')
            ->where('operation_status', OperationStatus::Rejected->value)
            ->whereNotNull('message')
            ->update(['message' => SyncService::REJECTED_MESSAGE]);
    }

    public function down(): void {}
};
