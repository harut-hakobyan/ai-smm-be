<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $tenantId = DB::table('tenants')
            ->where('slug', 'muse-flower-2wfdis')
            ->value('id');

        if (! $tenantId) {
            return;
        }

        $settings = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->first();

        if (! $settings) {
            return;
        }

        $overrides = json_decode((string) ($settings->agent_overrides ?? '{}'), true);
        if (! is_array($overrides)) {
            $overrides = [];
        }

        foreach (['publisher', 'trend_intelligence', 'experiments'] as $agent) {
            $overrides[$agent] = true;
        }

        DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->update([
                'publishing_enabled' => true,
                'agent_overrides' => json_encode(
                    $overrides,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                ),
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Intentionally no-op: this migration records an explicit production setting choice.
    }
};
