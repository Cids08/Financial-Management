<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class RolePermission extends Model
{
    public function getConnectionName()
    {
        return config('database_domains.security', parent::getConnectionName());
    }

    use HasFactory, SoftDeletes;

    protected $fillable = [
        'permission_name',
        'display_name',
        'module',
        'description',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class, 'role_permissions');
    }
}