<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_publications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('calendar_item_id')
                ->constrained('social_content_calendar_items')
                ->cascadeOnDelete();
            $table->foreignId('social_connection_id')
                ->constrained('social_connections')
                ->cascadeOnDelete();
            $table->foreignId('locked_draft_id')
                ->constrained('social_content_drafts')
                ->restrictOnDelete();
            $table->foreignId('locked_visual_asset_id')
                ->constrained('social_visual_assets')
                ->restrictOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->string('status', 40)->default('pending')->index();
            $table->timestamp('scheduled_for')->index();
            $table->unsignedTinyInteger('attempt_count')->default(0);
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->string('instagram_container_id', 191)->nullable()->index();
            $table->string('instagram_media_id', 191)->nullable()->unique();
            $table->text('permalink')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('published_at')->nullable()->index();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->unique('calendar_item_id', 'social_publication_calendar_unique');
            $table->index(
                ['tenant_id', 'status', 'scheduled_for'],
                'tenant_publication_status_schedule_index',
            );
        });

        Schema::create('social_publication_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_publication_id')
                ->constrained('social_publications')
                ->cascadeOnDelete();
            $table->string('event', 64)->index();
            $table->string('status', 40)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'social_publication_id', 'created_at'],
                'tenant_publication_event_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_publication_events');
        Schema::dropIfExists('social_publications');
    }
};
