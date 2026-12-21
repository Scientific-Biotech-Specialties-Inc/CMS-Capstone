<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RoleFallbackRule extends Model
{
    protected $fillable = [
        'auth_role_id',
        'role_name_snapshot',
        'fallback_role_id',
        'fallback_role_name',
        'fallback_user_id',
        'fallback_user_name',
        'is_active',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'auth_role_id' => 'integer',
            'fallback_role_id' => 'integer',
            'fallback_user_id' => 'integer',
            'is_active' => 'boolean',
            'updated_by' => 'integer',
        ];
    }
}
