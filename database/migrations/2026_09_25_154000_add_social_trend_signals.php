<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_trend_signals', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('topic_key', 191);
            $table->string('topic', 191);
            $table->string('category', 64)->index();
            $table->text('summary');
            $table->text('angle_hint')->nullable();
            $table->json('queries')->nullable();
            $table->json('source_domains')->nullable();
            $table->json('evidence')->nullable();
            $table->unsignedSmallInteger('evidence_count')->default(0);
            $table->unsignedSmallInteger('source_count')->default(0);
            $table->unsignedTinyInteger('freshness_score')->default(0);
            $table->unsignedTinyInteger('momentum_score')->default(0);
            $table->unsignedTinyInteger('relevance_score')->default(0);
            $table->unsignedTinyInteger('overall_score')->default(0);
            $table->string('confidence', 16)->default('low')->index();
            $table->string('status', 32)->default('active')->index();
            $table->string('model', 100)->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'topic_key'],
                'tenant_social_trend_topic_unique',
            );
            $table->index(
                ['tenant_id', 'status', 'confidence', 'overall_score'],
                'tenant_social_trend_active_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_trend_signals');
    }
};
