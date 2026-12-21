<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CurrencySetting extends Model
{
    protected $fillable = ['user_id', 'base'];

    public static function baseFor(int $uid): string
    {
        return self::where('user_id', $uid)->value('base') ?: strtoupper((string) config('billing.currency', 'BRL'));
    }
}
