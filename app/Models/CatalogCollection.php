<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Str;

class CatalogCollection extends Model
{
    protected $fillable = ['name', 'slug', 'description', 'image', 'sort_order', 'is_active', 'platform_visibility'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'is_active' => 'boolean', 'platform_visibility' => 'array'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $collection): void {
            if (! $collection->slug) {
                $collection->slug = Str::slug($collection->name);
            }
        });
    }

    public function movies(): MorphToMany
    {
        return $this->morphedByMany(Movie::class, 'collectable', 'catalog_collectionables')->withTimestamps();
    }

    public function tvShows(): MorphToMany
    {
        return $this->morphedByMany(TVShow::class, 'collectable', 'catalog_collectionables')->withTimestamps();
    }
}
