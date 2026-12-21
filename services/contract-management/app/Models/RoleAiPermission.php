<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RoleAiPermission extends Model
{
    public const ALLOWED_SLUGS = [
        'cms.ai.risk_assessment',
        'cms.ai.vendor_suggestions',
        'cms.ai.ocr',
        'cms.ai.contract_generator',
    ];

    protected $table = 'role_ai_permissions';

    protected $fillable = [
        'role_name',
        'permission_slug',
    ];
}
