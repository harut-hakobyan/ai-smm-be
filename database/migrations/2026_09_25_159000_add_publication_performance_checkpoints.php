<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('social_publications', 'social_media_item_id')) {
            Schema::table('social_publications', function (Blueprint $table): void {
                $table->foreignId('social_media_item_id')
                    ->nullable()
                    ->after('instagram_media_id')
                    ->constrained('social_media_items')
                    ->nullOnDelete();

                $table->index(
                    ['tenant_id', 'social_media_item_id'],
                    'publication_media_item_index',
                );
            });
        }

        if (! Schema::hasTable('social_publication_performance_snapshots')) {
            Schema::create(
                'social_publication_performance_snapshots',
                function (Blueprint $table): void {
                    $table->id();
                    $table->unsignedBigInteger('tenant_id');
                    $table->unsignedBigInteger('social_publication_id');
                    $table->unsignedBigInteger('social_media_item_id');

                    $table->string('checkpoint', 16);
                    $table->timestamp('target_at');
                    $table->timestamp('captured_at');
                    $table->timestamp('insight_snapshot_hour')->nullable();
                    $table->unsignedInteger('age_minutes')->nullable();

                    $table->unsignedBigInteger('views')->nullable();
                    $table->unsignedBigInteger('reach')->nullable();
                    $table->unsignedBigInteger('likes')->nullable();
                    $table->unsignedBigInteger('comments')->nullable();
                    $table->unsignedBigInteger('saved')->nullable();
                    $table->unsignedBigInteger('shares')->nullable();
                    $table->unsignedBigInteger('total_interactions')->nullable();
                    $table->unsignedBigInteger('avg_watch_time_ms')->nullable();
                    $table->unsignedBigInteger('total_watch_time_ms')->nullable();

                    $table->decimal('engagement_rate', 12, 6)->nullable();
                    $table->decimal('save_rate', 12, 6)->nullable();
                    $table->decimal('share_rate', 12, 6)->nullable();
                    $table->decimal('signal_score', 18, 6)->nullable();

                    $table->json('delta')->nullable();
                    $table->json('lineage')->nullable();
                    $table->timestamps();

                    $table->foreign('tenant_id', 'spps_tenant_fk')
                        ->references('id')
                        ->on('tenants')
                        ->cascadeOnDelete();
                    $table->foreign('social_publication_id', 'spps_publication_fk')
                        ->references('id')
                        ->on('social_publications')
                        ->cascadeOnDelete();
                    $table->foreign('social_media_item_id', 'spps_media_item_fk')
                        ->references('id')
                        ->on('social_media_items')
                        ->cascadeOnDelete();

                    $table->unique(
                        ['social_publication_id', 'checkpoint'],
                        'publication_checkpoint_unique',
                    );
                    $table->index(
                        ['tenant_id', 'checkpoint', 'captured_at'],
                        'tenant_publication_checkpoint_index',
                    );
                },
            );

            return;
        }

        // Recovery path for MySQL DDL that may have partially committed before
        // an earlier migration attempt failed on an overlong constraint name.
        Schema::table(
            'social_publication_performance_snapshots',
            function (Blueprint $table): void {
                $table->foreign('social_publication_id', 'spps_publication_fk')
                    ->references('id')
                    ->on('social_publications')
                    ->cascadeOnDelete();
                $table->foreign('social_media_item_id', 'spps_media_item_fk')
                    ->references('id')
                    ->on('social_media_items')
                    ->cascadeOnDelete();

                $table->unique(
                    ['social_publication_id', 'checkpoint'],
                    'publication_checkpoint_unique',
                );
                $table->index(
                    ['tenant_id', 'checkpoint', 'captured_at'],
                    'tenant_publication_checkpoint_index',
                );
            },
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('social_publication_performance_snapshots');

        if (Schema::hasColumn('social_publications', 'social_media_item_id')) {
            Schema::table('social_publications', function (Blueprint $table): void {
                $table->dropForeign(['social_media_item_id']);
                $table->dropIndex('publication_media_item_index');
                $table->dropColumn('social_media_item_id');
            });
        }
    }
};
