<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->boolean('allow_ai_story_images')
                ->default(false)
                ->after('publishing_enabled');
            $table->string('story_visual_mode', 32)
                ->default('smart_real_media')
                ->after('allow_ai_story_images');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'allow_ai_story_images',
                'story_visual_mode',
            ]);
        });
    }
};
