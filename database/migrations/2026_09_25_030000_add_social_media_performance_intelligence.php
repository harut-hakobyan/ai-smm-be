<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_media_items', function (Blueprint $table): void {
            $table->string('media_product_type', 32)->nullable()->after('media_type');
            $table->unsignedBigInteger('like_count')->nullable()->after('published_at');
            $table->unsignedBigInteger('comments_count')->nullable()->after('like_count');
        });

        Schema::create('social_media_insight_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_connection_id')->constrained('social_connections')->cascadeOnDelete();
            $table->foreignId('social_media_item_id')->constrained('social_media_items')->cascadeOnDelete();
            $table->timestamp('snapshot_hour');
            $table->unsignedBigInteger('views')->nullable();
            $table->unsignedBigInteger('reach')->nullable();
            $table->unsignedBigInteger('likes')->nullable();
            $table->unsignedBigInteger('comments')->nullable();
            $table->unsignedBigInteger('saved')->nullable();
            $table->unsignedBigInteger('shares')->nullable();
            $table->unsignedBigInteger('total_interactions')->nullable();
            $table->unsignedBigInteger('avg_watch_time_ms')->nullable();
            $table->unsignedBigInteger('total_watch_time_ms')->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->unique(
                ['social_media_item_id', 'snapshot_hour'],
                'social_media_insight_item_hour_unique',
            );
            $table->index(
                ['tenant_id', 'social_connection_id', 'snapshot_hour'],
                'social_media_insight_tenant_connection_hour_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_media_insight_snapshots');

        Schema::table('social_media_items', function (Blueprint $table): void {
            $table->dropColumn(['media_product_type', 'like_count', 'comments_count']);
        });
    }
};
