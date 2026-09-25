<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_media_video_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_media_item_id')
                ->unique()
                ->constrained('social_media_items')
                ->cascadeOnDelete();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('orientation', 24)->default('unknown')->index();
            $table->boolean('has_audio')->default(false);
            $table->string('opening_scene_type', 32)->index();
            $table->string('dominant_scene_type', 32)->index();
            $table->string('human_presence', 32)->index();
            $table->string('lighting', 32)->index();
            $table->string('visual_energy', 32)->index();
            $table->string('scene_variety', 32)->index();
            $table->string('authenticity', 32)->index();
            $table->text('summary')->nullable();
            $table->json('tags')->nullable();
            $table->string('confidence', 16)->default('low')->index();
            $table->string('model', 100)->nullable();
            $table->string('source_hash', 64);
            $table->timestamp('analyzed_at')->index();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'orientation', 'analyzed_at'],
                'tenant_video_orientation_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_media_video_profiles');
    }
};
