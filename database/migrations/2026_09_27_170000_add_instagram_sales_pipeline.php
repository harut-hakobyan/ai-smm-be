<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tenant_settings', 'instagram_sales_pipeline_enabled')) {
            Schema::table('tenant_settings', function (Blueprint $table): void {
                $table->boolean('instagram_sales_pipeline_enabled')
                    ->default(true)
                    ->after('conversation_intelligence_enabled');
            });
        }

        $this->ensureConversationSignalColumns();

        if (! Schema::hasTable('social_instagram_sales_conversations')) {
            $this->createSalesConversationsTable();
        } else {
            $this->repairPartialMysqlTable();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('social_instagram_sales_conversations');

        $columns = [
            'sales_stage',
            'sales_confidence',
            'explicit_order',
            'explicit_cancellation',
            'detected_order_amount',
            'detected_order_currency',
            'sales_evidence_summary',
        ];

        $existing = array_values(array_filter(
            $columns,
            static fn (string $column): bool =>
                Schema::hasColumn('social_conversation_signals', $column),
        ));

        if ($existing !== []) {
            Schema::table('social_conversation_signals', function (Blueprint $table) use ($existing): void {
                $table->dropColumn($existing);
            });
        }

        if (Schema::hasColumn('tenant_settings', 'instagram_sales_pipeline_enabled')) {
            Schema::table('tenant_settings', function (Blueprint $table): void {
                $table->dropColumn('instagram_sales_pipeline_enabled');
            });
        }
    }

    private function ensureConversationSignalColumns(): void
    {
        $missing = [
            'sales_stage' => ! Schema::hasColumn('social_conversation_signals', 'sales_stage'),
            'sales_confidence' => ! Schema::hasColumn('social_conversation_signals', 'sales_confidence'),
            'explicit_order' => ! Schema::hasColumn('social_conversation_signals', 'explicit_order'),
            'explicit_cancellation' => ! Schema::hasColumn('social_conversation_signals', 'explicit_cancellation'),
            'detected_order_amount' => ! Schema::hasColumn('social_conversation_signals', 'detected_order_amount'),
            'detected_order_currency' => ! Schema::hasColumn('social_conversation_signals', 'detected_order_currency'),
            'sales_evidence_summary' => ! Schema::hasColumn('social_conversation_signals', 'sales_evidence_summary'),
        ];

        if (! in_array(true, $missing, true)) {
            return;
        }

        Schema::table('social_conversation_signals', function (Blueprint $table) use ($missing): void {
            if ($missing['sales_stage']) {
                $table->string('sales_stage', 32)
                    ->default('none')
                    ->index();
            }

            if ($missing['sales_confidence']) {
                $table->string('sales_confidence', 16)->default('low');
            }

            if ($missing['explicit_order']) {
                $table->boolean('explicit_order')->default(false);
            }

            if ($missing['explicit_cancellation']) {
                $table->boolean('explicit_cancellation')->default(false);
            }

            if ($missing['detected_order_amount']) {
                $table->decimal('detected_order_amount', 14, 2)->nullable();
            }

            if ($missing['detected_order_currency']) {
                $table->char('detected_order_currency', 3)->nullable();
            }

            if ($missing['sales_evidence_summary']) {
                $table->text('sales_evidence_summary')->nullable();
            }
        });
    }

    private function createSalesConversationsTable(): void
    {
        Schema::create('social_instagram_sales_conversations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('social_connection_id');
            $table->char('participant_hash', 64);
            $table->string('status', 32)->default('new');
            $table->string('status_source', 32)->default('ai');
            $table->string('confidence', 16)->default('low');
            $table->string('native_label', 128)->nullable();
            $table->unsignedBigInteger('first_inbound_event_id')->nullable();
            $table->unsignedBigInteger('last_inbound_event_id')->nullable();
            $table->unsignedBigInteger('last_signal_id')->nullable();
            $table->unsignedBigInteger('social_sales_order_id')->nullable();
            $table->string('latest_intent', 64)->nullable();
            $table->string('latest_planning_stage', 64)->nullable();
            $table->decimal('detected_order_amount', 14, 2)->nullable();
            $table->char('detected_order_currency', 3)->nullable();
            $table->text('evidence_summary')->nullable();
            $table->unsignedInteger('event_count')->default(0);
            $table->timestamp('lead_at')->nullable();
            $table->timestamp('high_intent_at')->nullable();
            $table->timestamp('order_candidate_at')->nullable();
            $table->timestamp('order_placed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();

            $table->index('status', 'ig_sales_status_idx');
            $table->index('last_activity_at', 'ig_sales_activity_idx');
            $table->unique(
                ['tenant_id', 'social_connection_id', 'participant_hash'],
                'tenant_ig_sales_participant_unique',
            );
            $table->index(
                ['tenant_id', 'status', 'last_activity_at'],
                'tenant_ig_sales_status_activity_index',
            );

            $table->foreign('tenant_id', 'ig_sales_tenant_fk')
                ->references('id')
                ->on('tenants')
                ->cascadeOnDelete();
            $table->foreign('social_connection_id', 'ig_sales_conn_fk')
                ->references('id')
                ->on('social_connections')
                ->cascadeOnDelete();
            $table->foreign('first_inbound_event_id', 'ig_sales_first_event_fk')
                ->references('id')
                ->on('social_inbound_events')
                ->nullOnDelete();
            $table->foreign('last_inbound_event_id', 'ig_sales_last_event_fk')
                ->references('id')
                ->on('social_inbound_events')
                ->nullOnDelete();
            $table->foreign('last_signal_id', 'ig_sales_signal_fk')
                ->references('id')
                ->on('social_conversation_signals')
                ->nullOnDelete();
            $table->foreign('social_sales_order_id', 'ig_sales_order_fk')
                ->references('id')
                ->on('social_sales_orders')
                ->nullOnDelete();
        });
    }

    private function repairPartialMysqlTable(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        $this->ensureMysqlIndex(
            'ig_sales_status_idx',
            static fn (Blueprint $table) => $table->index(
                'status',
                'ig_sales_status_idx',
            ),
        );
        $this->ensureMysqlIndex(
            'ig_sales_activity_idx',
            static fn (Blueprint $table) => $table->index(
                'last_activity_at',
                'ig_sales_activity_idx',
            ),
        );
        $this->ensureMysqlIndex(
            'tenant_ig_sales_participant_unique',
            static fn (Blueprint $table) => $table->unique(
                ['tenant_id', 'social_connection_id', 'participant_hash'],
                'tenant_ig_sales_participant_unique',
            ),
        );
        $this->ensureMysqlIndex(
            'tenant_ig_sales_status_activity_index',
            static fn (Blueprint $table) => $table->index(
                ['tenant_id', 'status', 'last_activity_at'],
                'tenant_ig_sales_status_activity_index',
            ),
        );

        $this->ensureMysqlForeignKey(
            'social_connection_id',
            'ig_sales_conn_fk',
            'social_connections',
            'cascade',
        );
        $this->ensureMysqlForeignKey(
            'first_inbound_event_id',
            'ig_sales_first_event_fk',
            'social_inbound_events',
            'null',
        );
        $this->ensureMysqlForeignKey(
            'last_inbound_event_id',
            'ig_sales_last_event_fk',
            'social_inbound_events',
            'null',
        );
        $this->ensureMysqlForeignKey(
            'last_signal_id',
            'ig_sales_signal_fk',
            'social_conversation_signals',
            'null',
        );
        $this->ensureMysqlForeignKey(
            'social_sales_order_id',
            'ig_sales_order_fk',
            'social_sales_orders',
            'null',
        );
    }

    private function ensureMysqlIndex(
        string $name,
        callable $create,
    ): void {
        $exists = DB::table('information_schema.STATISTICS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'social_instagram_sales_conversations')
            ->where('INDEX_NAME', $name)
            ->exists();

        if ($exists) {
            return;
        }

        Schema::table(
            'social_instagram_sales_conversations',
            $create,
        );
    }

    private function ensureMysqlForeignKey(
        string $column,
        string $name,
        string $referencedTable,
        string $deleteAction,
    ): void {
        $exists = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'social_instagram_sales_conversations')
            ->where('COLUMN_NAME', $column)
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->exists();

        if ($exists) {
            return;
        }

        Schema::table(
            'social_instagram_sales_conversations',
            static function (Blueprint $table) use (
                $column,
                $name,
                $referencedTable,
                $deleteAction,
            ): void {
                $foreign = $table->foreign($column, $name)
                    ->references('id')
                    ->on($referencedTable);

                if ($deleteAction === 'cascade') {
                    $foreign->cascadeOnDelete();
                } else {
                    $foreign->nullOnDelete();
                }
            },
        );
    }
};

[executed on device: ip-172-26-12-213 (81a426aa-9ab9-4729-ada1-4b1f7b2caaa7)]