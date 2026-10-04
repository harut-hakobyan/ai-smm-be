<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('social_conversation_signals', function (Blueprint $table): void {
            if (! Schema::hasColumn('social_conversation_signals', 'commercial_quality_score')) {
                $table->unsignedTinyInteger('commercial_quality_score')->nullable();
            }
            if (! Schema::hasColumn('social_conversation_signals', 'commercial_quality_band')) {
                $table->string('commercial_quality_band', 24)->nullable()->index();
            }
            if (! Schema::hasColumn('social_conversation_signals', 'lost_sale_reason')) {
                $table->string('lost_sale_reason', 64)->nullable()->index();
            }
            if (! Schema::hasColumn('social_conversation_signals', 'lost_sale_confidence')) {
                $table->string('lost_sale_confidence', 16)->nullable();
            }
            if (! Schema::hasColumn('social_conversation_signals', 'lost_sale_evidence_summary')) {
                $table->text('lost_sale_evidence_summary')->nullable();
            }
        });

        Schema::table('social_instagram_sales_conversations', function (Blueprint $table): void {
            if (! Schema::hasColumn('social_instagram_sales_conversations', 'quality_score')) {
                $table->unsignedTinyInteger('quality_score')->nullable();
            }
            if (! Schema::hasColumn('social_instagram_sales_conversations', 'quality_band')) {
                $table->string('quality_band', 24)->nullable()->index();
            }
            if (! Schema::hasColumn('social_instagram_sales_conversations', 'last_lost_sale_reason')) {
                $table->string('last_lost_sale_reason', 64)->nullable()->index();
            }
            if (! Schema::hasColumn('social_instagram_sales_conversations', 'lost_sale_confidence')) {
                $table->string('lost_sale_confidence', 16)->nullable();
            }
            if (! Schema::hasColumn('social_instagram_sales_conversations', 'lost_sale_evidence_summary')) {
                $table->text('lost_sale_evidence_summary')->nullable();
            }
            if (! Schema::hasColumn('social_instagram_sales_conversations', 'lost_sale_at')) {
                $table->timestamp('lost_sale_at')->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('social_instagram_sales_conversations', function (Blueprint $table): void {
            foreach ([
                'quality_score', 'quality_band', 'last_lost_sale_reason',
                'lost_sale_confidence', 'lost_sale_evidence_summary', 'lost_sale_at',
            ] as $column) {
                if (Schema::hasColumn('social_instagram_sales_conversations', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('social_conversation_signals', function (Blueprint $table): void {
            foreach ([
                'commercial_quality_score', 'commercial_quality_band', 'lost_sale_reason',
                'lost_sale_confidence', 'lost_sale_evidence_summary',
            ] as $column) {
                if (Schema::hasColumn('social_conversation_signals', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
