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
            $table->boolean('critic_auto_mode')
                ->default(true)
                ->after('story_visual_mode');
            $table->unsignedTinyInteger('critic_approval_threshold')
                ->default(85)
                ->after('critic_auto_mode');
            $table->unsignedTinyInteger('critic_max_revisions')
                ->default(1)
                ->after('critic_approval_threshold');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'critic_auto_mode',
                'critic_approval_threshold',
                'critic_max_revisions',
            ]);
        });
    }
};