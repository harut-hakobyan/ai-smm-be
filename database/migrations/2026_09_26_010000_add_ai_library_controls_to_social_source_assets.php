<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_source_assets', function (Blueprint $table): void {
            $table->boolean('ai_enabled')->default(true)->after('status')->index();
            $table->unsignedInteger('usage_count')->default(0)->after('metadata');
            $table->timestamp('last_used_at')->nullable()->after('usage_count')->index();
        });
    }

    public function down(): void
    {
        Schema::table('social_source_assets', function (Blueprint $table): void {
            $table->dropColumn(['ai_enabled', 'usage_count', 'last_used_at']);
        });
    }
};
