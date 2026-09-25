<?php
declare(strict_types=1);
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class BusinessProfile extends Model
{
    protected $fillable = [
        'tenant_id', 'business_name', 'industry', 'description', 'website',
        'phone', 'city', 'languages', 'goals', 'brand_tone', 'ai_instructions',
    ];

    protected function casts(): array { return ['languages' => 'array', 'goals' => 'array']; }
    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
}
