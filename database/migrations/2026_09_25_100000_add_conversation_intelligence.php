<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->boolean('conversation_intelligence_enabled')
                ->default(true)
                ->after('publishing_enabled');
            $table->boolean('reply_drafts_enabled')
                ->default(true)
                ->after('conversation_intelligence_enabled');
        });

        Schema::create('social_inbound_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_connection_id')
                ->constrained('social_connections')
                ->cascadeOnDelete();
            $table->string('platform', 32)->default('instagram');
            $table->string('source_kind', 32)->index();
            $table->string('source_hash', 64)->unique();
            $table->string('external_event_id', 191)->nullable()->index();
            $table->string('external_media_id', 191)->nullable()->index();
            $table->text('sender_external_id')->nullable();
            $table->text('sender_username')->nullable();
            $table->text('body')->nullable();
            $table->string('message_type', 64)->default('text');
            $table->json('context')->nullable();
            $table->boolean('reply_eligible')->default(false);
            $table->string('processing_status', 32)->default('queued')->index();
            $table->text('processing_error')->nullable();
            $table->timestamp('received_at')->index();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'source_kind', 'received_at'],
                'tenant_inbound_kind_received_index',
            );
        });

        Schema::create('social_conversation_signals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_inbound_event_id')
                ->unique()
                ->constrained('social_inbound_events')
                ->cascadeOnDelete();
            $table->string('source_kind', 32);
            $table->string('locale', 16)->default('other')->index();
            $table->string('intent', 64)->index();
            $table->string('planning_stage', 32)->index();
            $table->boolean('is_question')->default(false)->index();
            $table->text('canonical_question')->nullable();
            $table->text('content_opportunity')->nullable();
            $table->string('confidence', 16)->default('low')->index();
            $table->timestamp('classified_at')->index();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'intent', 'classified_at'],
                'tenant_conversation_intent_index',
            );
        });

        Schema::create('social_reply_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_inbound_event_id')
                ->unique()
                ->constrained('social_inbound_events')
                ->cascadeOnDelete();
            $table->string('channel', 32);
            $table->string('status', 32)->default('draft')->index();
            $table->string('language', 16)->default('other');
            $table->text('body')->nullable();
            $table->text('rationale')->nullable();
            $table->json('safety_flags')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_reply_drafts');
        Schema::dropIfExists('social_conversation_signals');
        Schema::dropIfExists('social_inbound_events');

        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'conversation_intelligence_enabled',
                'reply_drafts_enabled',
            ]);
        });
    }
};
