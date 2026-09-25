<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->boolean('reply_sending_enabled')
                ->default(false)
                ->after('reply_drafts_enabled');
        });

        Schema::create('social_reply_sends', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_inbound_event_id')
                ->unique()
                ->constrained('social_inbound_events')
                ->cascadeOnDelete();
            $table->foreignId('social_reply_draft_id')
                ->nullable()
                ->constrained('social_reply_drafts')
                ->nullOnDelete();
            $table->foreignId('social_connection_id')
                ->constrained('social_connections')
                ->cascadeOnDelete();
            $table->foreignId('approved_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('channel', 32);
            $table->string('status', 32)->default('pending')->index();
            $table->text('body_snapshot');
            $table->unsignedInteger('attempt_count')->default(0);
            $table->string('external_reply_id', 191)->nullable()->index();
            $table->text('last_error')->nullable();
            $table->timestamp('sent_at')->nullable()->index();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'status', 'created_at'],
                'tenant_reply_send_status_index',
            );
        });

        Schema::create('social_reply_send_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_reply_send_id')
                ->constrained('social_reply_sends')
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('event', 48);
            $table->string('status', 32);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'social_reply_send_id', 'created_at'],
                'tenant_reply_send_event_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_reply_send_events');
        Schema::dropIfExists('social_reply_sends');

        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->dropColumn('reply_sending_enabled');
        });
    }
};
