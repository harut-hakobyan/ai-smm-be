<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_campaign_plan_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('smm_director_run_id')
                ->nullable()
                ->constrained('smm_director_runs')
                ->nullOnDelete();
            $table->foreignId('social_campaign_plan_id')
                ->nullable()
                ->constrained('social_campaign_plans')
                ->nullOnDelete();
            $table->string('status', 32)->default('queued')->index();
            $table->json('request')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'status', 'id'],
                'tenant_campaign_run_status_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_campaign_plan_runs');
    }
};
