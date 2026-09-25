<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_deletion_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->text('email')->nullable();
            $table->text('instagram_username')->nullable();
            $table->text('details')->nullable();
            $table->string('status', 32)->default('pending')->index();
            $table->string('source_ip_hash', 64)->nullable()->index();
            $table->timestamp('submitted_at')->index();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_deletion_requests');
    }
};
