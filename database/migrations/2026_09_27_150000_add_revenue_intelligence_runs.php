<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('smm_director_sessions', function (Blueprint $table): void {
            $table->unsignedSmallInteger('schema_version')->default(1)->index();
        });

        Schema::create('social_revenue_intelligence_runs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_autopilot_run_id')
                ->nullable()
                ->constrained('social_autopilot_runs')
                ->nullOnDelete();
            $table->string('status', 32)->default('queued')->index();
            $table->json('request')->nullable();
            $table->json('context_snapshot')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable()->index();
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'status', 'id'],
                'tenant_revenue_intelligence_status_index',
            );
        });

        Schema::table('social_campaign_items', function (Blueprint $table): void {
            $table->string('revenue_opportunity_id', 191)->nullable()->after('sequence');
            $table->string('commercial_goal', 32)->nullable()->index()->after('revenue_opportunity_id');
            $table->string('primary_kpi', 64)->nullable()->after('commercial_goal');
            $table->text('offer_angle')->nullable()->after('primary_kpi');
        });
    }

    public function down(): void
    {
        Schema::table('social_campaign_items', function (Blueprint $table): void {
            $table->dropColumn([
                'revenue_opportunity_id',
                'commercial_goal',
                'primary_kpi',
                'offer_angle',
            ]);
        });

        Schema::dropIfExists('social_revenue_intelligence_runs');

        Schema::table('smm_director_sessions', function (Blueprint $table): void {
            $table->dropColumn('schema_version');
        });
    }
};
