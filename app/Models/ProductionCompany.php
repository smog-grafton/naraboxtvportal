<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Str;

class ProductionCompany extends Model
{
    protected $fillable = ['name', 'slug', 'country_code', 'logo', 'description', 'contact_email', 'website', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $company): void {
            if (! $company->slug) {
                $company->slug = Str::slug($company->name);
            }
        });
    }

    public function movies(): MorphToMany
    {
        return $this->morphedByMany(Movie::class, 'content', 'production_companyables')->withTimestamps();
    }

    public function tvShows(): MorphToMany
    {
        return $this->morphedByMany(TVShow::class, 'content', 'production_companyables')->withTimestamps();
    }
}
