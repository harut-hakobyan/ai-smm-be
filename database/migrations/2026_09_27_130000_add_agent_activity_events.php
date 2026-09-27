<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_agent_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_autopilot_run_id')
                ->constrained('social_autopilot_runs')
                ->cascadeOnDelete();
            $table->foreignId('social_autopilot_step_id')
                ->nullable()
                ->constrained('social_autopilot_steps')
                ->nullOnDelete();
            $table->string('agent_key', 64)->index();
            $table->string('event_type', 48)->index();
            $table->string('title', 180);
            $table->text('message')->nullable();
            $table->json('input_summary')->nullable();
            $table->json('output_summary')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at')->index();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'social_autopilot_run_id', 'id'],
                'agent_events_tenant_run_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_agent_events');
    }
};
