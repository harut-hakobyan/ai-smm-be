<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class MetaAdsConnection extends Model
{
    protected $fillable = [
        'tenant_id',
        'oauth_mode',
        'oauth_app_name',
        'oauth_client_id',
        'oauth_client_secret',
        'status',
        'meta_user_id',
        'meta_user_name',
        'access_token',
        'token_type',
        'token_expires_at',
        'requested_scopes',
        'permissions',
        'available_ad_accounts',
        'selected_ad_account_id',
        'selected_ad_account_name',
        'selected_ad_account_currency',
        'selected_ad_account_timezone',
        'selected_ad_account_status',
        'available_pages',
        'selected_page_id',
        'selected_page_name',
        'selected_instagram_actor_id',
        'selected_instagram_username',
        'available_pixels',
        'selected_pixel_id',
        'selected_pixel_name',
        'asset_capabilities',
        'assets_last_verified_at',
        'capabilities',
        'diagnostics',
        'last_error',
        'connected_at',
        'last_verified_at',
    ];

    protected $hidden = ['access_token', 'oauth_client_secret'];

    protected function casts(): array
    {
        return [
            'oauth_client_secret' => 'encrypted',
            'access_token' => 'encrypted',
            'token_expires_at' => 'immutable_datetime',
            'requested_scopes' => 'array',
            'permissions' => 'array',
            'available_ad_accounts' => 'array',
            'selected_ad_account_status' => 'integer',
            'available_pages' => 'array',
            'available_pixels' => 'array',
            'asset_capabilities' => 'array',
            'assets_last_verified_at' => 'immutable_datetime',
            'capabilities' => 'array',
            'diagnostics' => 'array',
            'connected_at' => 'immutable_datetime',
            'last_verified_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
