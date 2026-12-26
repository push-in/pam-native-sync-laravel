<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Lets pam-native-sync:prune find the newer change of a record by index. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pam_sync_changes', function (Blueprint $table): void {
            $table->index(
                ['subject_id', 'collection_name', 'record_id', 'sequence'],
                'pam_sync_record_sequence',
            );
        });
    }

    public function down(): void
    {
        Schema::table('pam_sync_changes', function (Blueprint $table): void {
            $table->dropIndex('pam_sync_record_sequence');
        });
    }
};
