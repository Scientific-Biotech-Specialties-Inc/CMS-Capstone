<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class BackupSetting extends Model
{
    protected $table = 'backup_settings';

    protected $fillable = [
        'enabled',
        'full_backup_day',
        'full_backup_time',
        'differential_enabled',
        'differential_time',
        'retention_days',
        'timezone',
        'updated_by',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'full_backup_day' => 'integer',
        'differential_enabled' => 'boolean',
        'retention_days' => 'integer',
        'updated_by' => 'integer',
    ];

    public static function current(): self
    {
        return self::query()->first() ?? self::create([
            'enabled' => true,
            'full_backup_day' => 1,
            'full_backup_time' => '02:00',
            'differential_enabled' => true,
            'differential_time' => '02:00',
            'retention_days' => 90,
            'timezone' => 'Asia/Manila',
        ]);
    }
}
