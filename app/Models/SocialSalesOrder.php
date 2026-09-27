<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

final class SocialSalesOrder extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'order_number', 'external_order_id', 'status',
        'source', 'currency', 'subtotal', 'total_amount', 'customer_name',
        'customer_phone', 'notes', 'ordered_at', 'completed_at', 'cancelled_at',
    ];

    protected static function booted(): void
    {
        self::creating(static function (SocialSalesOrder $order): void {
            $order->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'customer_name' => 'encrypted',
            'customer_phone' => 'encrypted',
            'notes' => 'encrypted',
            'ordered_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function attributions(): HasMany
    {
        return $this->hasMany(
            SocialSalesOrderAttribution::class,
            'social_sales_order_id',
        );
    }
}
