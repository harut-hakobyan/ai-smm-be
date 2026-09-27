<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_asset_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_autopilot_run_id')
                ->nullable()->constrained('social_autopilot_runs')->cascadeOnDelete();
            $table->foreignId('smm_director_run_id')
                ->nullable()->constrained('smm_director_runs')->nullOnDelete();
            $table->string('status', 32)->default('waiting')->index();
            $table->string('asset_type', 16)->default('image');
            $table->string('subject', 191);
            $table->unsignedTinyInteger('quantity')->default(1);
            $table->text('rationale')->nullable();
            $table->json('match_terms')->nullable();
            $table->json('strategy_context')->nullable();
            $table->json('fulfilled_asset_ids')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('fulfilled_at')->nullable();
            $table->timestamp('declined_at')->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'social_autopilot_run_id', 'status'],
                'asset_requests_tenant_run_status_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_asset_requests');
    }
};
