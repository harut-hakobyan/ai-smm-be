<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('paid_growth_meta_executions', function (Blueprint $table): void {
            $table->json('remote_status')->nullable()->after('responses');
            $table->timestamp('last_remote_synced_at')->nullable()
                ->after('remote_status');
            $table->timestamp('safety_violation_at')->nullable()
                ->after('last_remote_synced_at');
            $table->foreignId('remote_delete_requested_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('remote_deleted_at')->nullable()
                ->after('remote_delete_requested_by_user_id');
            $table->json('remote_delete_audit')->nullable()
                ->after('remote_deleted_at');
        });
    }

    public function down(): void
    {
        Schema::table('paid_growth_meta_executions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId(
                'remote_delete_requested_by_user_id',
            );
            $table->dropColumn([
                'remote_status',
                'last_remote_synced_at',
                'safety_violation_at',
                'remote_deleted_at',
                'remote_delete_audit',
            ]);
        });
    }
};
