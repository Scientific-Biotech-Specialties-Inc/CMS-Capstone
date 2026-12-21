<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class DatabaseBackup extends Model
{
    protected $table = 'database_backups';

    protected $fillable = [
        'uuid',
        'type',
        'trigger',
        'status',
        'base_backup_id',
        'storage_disk',
        'file_path',
        'file_name',
        'file_size',
        'sha256',
        'tables_included',
        'record_count',
        'error_message',
        'created_by',
        'completed_at',
    ];

    protected $casts = [
        'base_backup_id' => 'integer',
        'file_size' => 'integer',
        'tables_included' => 'array',
        'record_count' => 'integer',
        'created_by' => 'integer',
        'completed_at' => 'datetime',
    ];

    public function baseBackup(): BelongsTo
    {
        return $this->belongsTo(self::class, 'base_backup_id');
    }

    public function differentials(): HasMany
    {
        return $this->hasMany(self::class, 'base_backup_id');
    }
}
