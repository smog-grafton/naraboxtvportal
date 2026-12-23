<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

class Genre extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'description',
    ];

    protected static function boot()
    {
        parent::boot();
        
        static::creating(function ($genre) {
            if (empty($genre->slug)) {
                $genre->slug = Str::slug($genre->name);
            }
        });
    }

    public function movies(): BelongsToMany
    {
        return $this->belongsToMany(Movie::class, 'media_genre', 'genre_id', 'media_id');
    }

    public function tvShows(): BelongsToMany
    {
        return $this->belongsToMany(TVShow::class, 'tv_show_genre', 'genre_id', 'tv_show_id');
    }

    public function vjs(): BelongsToMany
    {
        return $this->belongsToMany(VJ::class, 'vj_genre', 'genre_id', 'vj_id');
    }
}
