<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('paid_growth_meta_executions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('paid_growth_execution_package_id')
                ->constrained('paid_growth_execution_packages')
                ->cascadeOnDelete();
            $table->foreignId('created_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('status', 32)->default('queued')->index();
            $table->string('mode', 32)->default('paused_create');
            $table->string('graph_version', 16);
            $table->string('ad_account_id', 64);
            $table->string('source_asset_id', 64)->nullable();
            $table->string('image_hash', 191)->nullable();
            $table->string('campaign_id', 64)->nullable()->index();
            $table->string('adset_id', 64)->nullable()->index();
            $table->string('creative_id', 64)->nullable()->index();
            $table->string('ad_id', 64)->nullable()->index();
            $table->string('package_snapshot_hash', 64);
            $table->json('preflight')->nullable();
            $table->json('responses')->nullable();
            $table->json('rollback')->nullable();
            $table->json('safety_snapshot');
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'paid_growth_execution_package_id', 'created_at'],
                'paid_growth_meta_exec_package_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paid_growth_meta_executions');
    }
};
