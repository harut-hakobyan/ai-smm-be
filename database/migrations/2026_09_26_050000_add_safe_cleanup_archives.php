<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_content_calendar_items', function (Blueprint $table): void {
            $table->timestamp('calendar_archived_at')->nullable()->after('ready_to_publish_at')->index();
            $table->timestamp('approval_archived_at')->nullable()->after('calendar_archived_at')->index();
            $table->timestamp('publisher_archived_at')->nullable()->after('approval_archived_at')->index();
        });

        Schema::table('social_visual_assets', function (Blueprint $table): void {
            $table->timestamp('archived_at')->nullable()->after('approved_at')->index();
        });

        Schema::table('social_publications', function (Blueprint $table): void {
            $table->timestamp('archived_at')->nullable()->after('failed_at')->index();
        });

        Schema::table('social_content_generation_runs', function (Blueprint $table): void {
            $table->timestamp('manual_archived_at')->nullable()->after('completed_at')->index();
        });
    }

    public function down(): void
    {
        Schema::table('social_content_calendar_items', function (Blueprint $table): void {
            $table->dropColumn([
                'calendar_archived_at',
                'approval_archived_at',
                'publisher_archived_at',
            ]);
        });

        Schema::table('social_visual_assets', function (Blueprint $table): void {
            $table->dropColumn('archived_at');
        });

        Schema::table('social_publications', function (Blueprint $table): void {
            $table->dropColumn('archived_at');
        });

        Schema::table('social_content_generation_runs', function (Blueprint $table): void {
            $table->dropColumn('manual_archived_at');
        });
    }
};
