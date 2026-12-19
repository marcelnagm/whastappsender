<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class CatalogSetting extends Model
{
    protected $fillable = ['user_id', 'enabled', 'slug', 'title', 'intro', 'ask_address', 'min_order'];

    protected $casts = ['enabled' => 'boolean', 'ask_address' => 'boolean', 'min_order' => 'decimal:2'];

    public static function for(int $userId): self
    {
        return static::firstOrNew(['user_id' => $userId], ['enabled' => false, 'slug' => Str::lower(Str::random(10)), 'title' => 'Catalog', 'ask_address' => false, 'min_order' => 0]);
    }
}
