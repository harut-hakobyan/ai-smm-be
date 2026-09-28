<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('paid_growth_meta_activation_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('paid_growth_meta_execution_id')
                ->constrained('paid_growth_meta_executions')
                ->cascadeOnDelete();
            $table->foreignId('requested_by_user_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->string('status', 32)->default('requested')->index();
            $table->json('confirmation_snapshot');
            $table->json('preflight_snapshot');
            $table->json('remote_statuses')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('rolled_back_at')->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'paid_growth_meta_execution_id', 'id'],
                'paid_growth_activation_exec_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paid_growth_meta_activation_events');
    }
};
