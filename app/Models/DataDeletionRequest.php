<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class DataDeletionRequest extends Model
{
    protected $fillable = [
        'public_id',
        'email',
        'instagram_username',
        'details',
        'status',
        'source_ip_hash',
        'submitted_at',
        'processed_at',
    ];

    protected $hidden = [
        'email',
        'instagram_username',
        'details',
        'source_ip_hash',
    ];

    protected function casts(): array
    {
        return [
            'email' => 'encrypted',
            'instagram_username' => 'encrypted',
            'details' => 'encrypted',
            'submitted_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }
}
