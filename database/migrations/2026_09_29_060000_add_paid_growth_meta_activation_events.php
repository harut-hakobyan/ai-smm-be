<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create(
            'paid_growth_meta_activation_events',
            function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid');
                $table->foreignId('tenant_id');
                $table->foreignId('paid_growth_meta_execution_id');
                $table->foreignId('requested_by_user_id');
                $table->string('status', 32)->default('requested');
                $table->json('confirmation_snapshot');
                $table->json('preflight_snapshot');
                $table->json('remote_statuses')->nullable();
                $table->json('result')->nullable();
                $table->text('error')->nullable();
                $table->timestamp('activated_at')->nullable();
                $table->timestamp('rolled_back_at')->nullable();
                $table->timestamps();

                $table->unique(
                    ['uuid'],
                    'pg_activation_uuid_unique',
                );
                $table->foreign(
                    'tenant_id',
                    'pg_activation_tenant_fk',
                )
                    ->references('id')
                    ->on('tenants')
                    ->cascadeOnDelete();
                $table->foreign(
                    'paid_growth_meta_execution_id',
                    'pg_activation_exec_fk',
                )
                    ->references('id')
                    ->on('paid_growth_meta_executions')
                    ->cascadeOnDelete();
                $table->foreign(
                    'requested_by_user_id',
                    'pg_activation_user_fk',
                )
                    ->references('id')
                    ->on('users')
                    ->cascadeOnDelete();
                $table->index(
                    ['status'],
                    'pg_activation_status_idx',
                );
                $table->index(
                    ['tenant_id', 'paid_growth_meta_execution_id', 'id'],
                    'pg_activation_exec_idx',
                );
            },
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('paid_growth_meta_activation_events');
    }
};
