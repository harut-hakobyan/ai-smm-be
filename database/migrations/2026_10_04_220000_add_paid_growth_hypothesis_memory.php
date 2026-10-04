<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('paid_growth_hypotheses', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('hypothesis_key', 64)->unique();
            $table->string('product_key', 191)->nullable()->index();
            $table->string('field_key', 64)->index();
            $table->text('control_value');
            $table->text('challenger_value');
            $table->string('status', 32)->default('untested')->index();
            $table->string('outcome_metric', 64)->default('commercial_signal');
            $table->unsignedInteger('control_trials')->default(0);
            $table->unsignedInteger('control_successes')->default(0);
            $table->unsignedInteger('challenger_trials')->default(0);
            $table->unsignedInteger('challenger_successes')->default(0);
            $table->decimal('control_alpha', 12, 4)->default(1);
            $table->decimal('control_beta', 12, 4)->default(1);
            $table->decimal('challenger_alpha', 12, 4)->default(1);
            $table->decimal('challenger_beta', 12, 4)->default(1);
            $table->decimal('probability_challenger_better', 8, 6)->default(0.5);
            $table->decimal('expected_lift_percent', 12, 2)->nullable();
            $table->string('confidence', 16)->default('low')->index();
            $table->unsignedInteger('evidence_count')->default(0);
            $table->timestamp('last_evidence_at')->nullable()->index();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'product_key', 'field_key', 'status'],
                'paid_hypothesis_scope_status_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paid_growth_hypotheses');
    }
};
