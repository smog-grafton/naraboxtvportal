<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreatorProgramSetting extends Model
{
    protected $fillable = ['key', 'label', 'value', 'description', 'group_name'];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
