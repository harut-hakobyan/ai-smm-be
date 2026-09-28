<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create(
            'paid_growth_meta_performance_snapshots',
            function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id');
                $table->foreignId('paid_growth_meta_execution_id');
                $table->string('campaign_status', 32)->nullable();
                $table->string('campaign_effective_status', 64)->nullable();
                $table->string('adset_status', 32)->nullable();
                $table->string('adset_effective_status', 64)->nullable();
                $table->string('ad_status', 32)->nullable();
                $table->string('ad_effective_status', 64)->nullable();
                $table->string('account_currency', 8)->nullable();
                $table->decimal('spend', 16, 4)->default(0);
                $table->unsignedBigInteger('impressions')->default(0);
                $table->unsignedBigInteger('clicks')->default(0);
                $table->unsignedBigInteger('reach')->default(0);
                $table->decimal('frequency', 12, 4)->nullable();
                $table->json('actions')->nullable();
                $table->json('action_values')->nullable();
                $table->json('derived_metrics')->nullable();
                $table->json('raw_insights')->nullable();
                $table->text('insights_error')->nullable();
                $table->timestamp('observed_at');
                $table->timestamps();

                $table->foreign(
                    'tenant_id',
                    'pg_perf_snapshot_tenant_fk',
                )
                    ->references('id')
                    ->on('tenants')
                    ->cascadeOnDelete();

                $table->foreign(
                    'paid_growth_meta_execution_id',
                    'pg_perf_snapshot_exec_fk',
                )
                    ->references('id')
                    ->on('paid_growth_meta_executions')
                    ->cascadeOnDelete();

                $table->index(
                    ['tenant_id', 'paid_growth_meta_execution_id', 'observed_at'],
                    'pg_perf_snapshot_exec_time_idx',
                );
                $table->index(
                    ['paid_growth_meta_execution_id', 'observed_at'],
                    'pg_perf_snapshot_time_idx',
                );
            },
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('paid_growth_meta_performance_snapshots');
    }
};
