<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->boolean('instagram_sales_pipeline_enabled')
                ->default(true)
                ->after('conversation_intelligence_enabled');
        });

        Schema::table('social_conversation_signals', function (Blueprint $table): void {
            $table->string('sales_stage', 32)->default('none')->index();
            $table->string('sales_confidence', 16)->default('low');
            $table->boolean('explicit_order')->default(false);
            $table->boolean('explicit_cancellation')->default(false);
            $table->decimal('detected_order_amount', 14, 2)->nullable();
            $table->char('detected_order_currency', 3)->nullable();
            $table->text('sales_evidence_summary')->nullable();
        });

        Schema::create('social_instagram_sales_conversations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_connection_id')
                ->constrained('social_connections')
                ->cascadeOnDelete();
            $table->char('participant_hash', 64);
            $table->string('status', 32)->default('new')->index();
            $table->string('status_source', 32)->default('ai');
            $table->string('confidence', 16)->default('low');
            $table->string('native_label', 128)->nullable();
            $table->foreignId('first_inbound_event_id')
                ->nullable()
                ->constrained('social_inbound_events')
                ->nullOnDelete();
            $table->foreignId('last_inbound_event_id')
                ->nullable()
                ->constrained('social_inbound_events')
                ->nullOnDelete();
            $table->foreignId('last_signal_id')
                ->nullable()
                ->constrained('social_conversation_signals')
                ->nullOnDelete();
            $table->foreignId('social_sales_order_id')
                ->nullable()
                ->constrained('social_sales_orders')
                ->nullOnDelete();
            $table->string('latest_intent', 64)->nullable();
            $table->string('latest_planning_stage', 64)->nullable();
            $table->decimal('detected_order_amount', 14, 2)->nullable();
            $table->char('detected_order_currency', 3)->nullable();
            $table->text('evidence_summary')->nullable();
            $table->unsignedInteger('event_count')->default(0);
            $table->timestamp('lead_at')->nullable();
            $table->timestamp('high_intent_at')->nullable();
            $table->timestamp('order_candidate_at')->nullable();
            $table->timestamp('order_placed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('last_activity_at')->nullable()->index();
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'social_connection_id', 'participant_hash'],
                'tenant_ig_sales_participant_unique',
            );
            $table->index(
                ['tenant_id', 'status', 'last_activity_at'],
                'tenant_ig_sales_status_activity_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_instagram_sales_conversations');

        Schema::table('social_conversation_signals', function (Blueprint $table): void {
            $table->dropColumn([
                'sales_stage',
                'sales_confidence',
                'explicit_order',
                'explicit_cancellation',
                'detected_order_amount',
                'detected_order_currency',
                'sales_evidence_summary',
            ]);
        });

        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->dropColumn('instagram_sales_pipeline_enabled');
        });
    }
};
