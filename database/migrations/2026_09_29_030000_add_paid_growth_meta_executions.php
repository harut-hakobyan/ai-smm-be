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
                ->unique()
                ->constrained('paid_growth_execution_packages')
                ->cascadeOnDelete();
            $table->foreignId('created_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('status', 32)->default('pending')->index();
            $table->char('idempotency_key', 64)->unique();
            $table->string('graph_version', 16);
            $table->string('ad_account_id', 64);
            $table->foreignId('source_asset_id')
                ->nullable()
                ->constrained('social_source_assets')
                ->nullOnDelete();
            $table->string('image_hash', 191)->nullable();
            $table->string('campaign_id', 64)->nullable()->index();
            $table->string('adset_id', 64)->nullable()->index();
            $table->string('creative_id', 64)->nullable()->index();
            $table->string('ad_id', 64)->nullable()->index();
            $table->json('remote_statuses')->nullable();
            $table->json('request_snapshot');
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable()->index();
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'status', 'id'],
                'paid_growth_meta_exec_tenant_status_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paid_growth_meta_executions');
    }
};
