<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_content_drafts', function (Blueprint $table): void {
            $table->timestamp('archived_at')->nullable()->after('approved_at')->index();
        });
    }

    public function down(): void
    {
        Schema::table('social_content_drafts', function (Blueprint $table): void {
            $table->dropColumn('archived_at');
        });
    }
};
