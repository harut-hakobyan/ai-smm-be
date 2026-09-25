<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_autopilot_runs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('status', 32)->default('queued')->index();
            $table->string('trigger', 32)->default('schedule')->index();
            $table->string('mode', 32)->index();
            $table->json('capability_snapshot')->nullable();
            $table->json('request')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable()->index();
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'status', 'id'],
                'tenant_autopilot_run_status_index',
            );
        });

        Schema::create('social_autopilot_steps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_autopilot_run_id')
                ->constrained('social_autopilot_runs')
                ->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->string('stage', 64)->index();
            $table->string('status', 32)->default('pending')->index();
            $table->unsignedSmallInteger('attempt')->default(0);
            $table->json('request')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();

            $table->unique(
                ['social_autopilot_run_id', 'sequence'],
                'autopilot_run_step_sequence_unique',
            );
            $table->unique(
                ['social_autopilot_run_id', 'stage'],
                'autopilot_run_stage_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_autopilot_steps');
        Schema::dropIfExists('social_autopilot_runs');
    }
};
