<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CreatorAssistanceService extends Model
{
    protected $fillable = ['name', 'slug', 'fee_minor', 'is_enabled', 'description', 'metadata'];

    protected function casts(): array
    {
        return ['fee_minor' => 'integer', 'is_enabled' => 'boolean', 'metadata' => 'array'];
    }

    public function requests(): HasMany
    {
        return $this->hasMany(CreatorAssistanceRequest::class);
    }
}
