<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_publications', function (Blueprint $table): void {
            $table->json('carousel_state')
                ->nullable()
                ->after('instagram_container_id');
        });
    }

    public function down(): void
    {
        Schema::table('social_publications', function (Blueprint $table): void {
            $table->dropColumn('carousel_state');
        });
    }
};
