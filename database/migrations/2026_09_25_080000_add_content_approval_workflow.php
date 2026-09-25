<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_content_calendar_items', function (Blueprint $table): void {
            $table->string('approval_status', 32)
                ->default('pending')
                ->index()
                ->after('status');
            $table->foreignId('locked_draft_id')
                ->nullable()
                ->after('social_content_draft_id')
                ->constrained('social_content_drafts')
                ->nullOnDelete();
            $table->foreignId('locked_visual_asset_id')
                ->nullable()
                ->after('locked_draft_id')
                ->constrained('social_visual_assets')
                ->nullOnDelete();
            $table->foreignId('approved_by_user_id')
                ->nullable()
                ->after('locked_visual_asset_id')
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by_user_id');
            $table->timestamp('ready_to_publish_at')->nullable()->after('approved_at');

            $table->index(
                ['tenant_id', 'approval_status', 'planned_for'],
                'tenant_calendar_approval_time_index',
            );
        });

        Schema::create('social_content_approval_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('calendar_item_id')
                ->constrained('social_content_calendar_items')
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('action', 32)->index();
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            $table->foreignId('locked_draft_id')
                ->nullable()
                ->constrained('social_content_drafts')
                ->nullOnDelete();
            $table->foreignId('locked_visual_asset_id')
                ->nullable()
                ->constrained('social_visual_assets')
                ->nullOnDelete();
            $table->text('comment')->nullable();
            $table->json('snapshot')->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'calendar_item_id', 'created_at'],
                'tenant_calendar_approval_event_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_content_approval_events');

        Schema::table('social_content_calendar_items', function (Blueprint $table): void {
            $table->dropIndex('tenant_calendar_approval_time_index');
            $table->dropConstrainedForeignId('locked_draft_id');
            $table->dropConstrainedForeignId('locked_visual_asset_id');
            $table->dropConstrainedForeignId('approved_by_user_id');
            $table->dropColumn([
                'approval_status',
                'approved_at',
                'ready_to_publish_at',
            ]);
        });
    }
};
