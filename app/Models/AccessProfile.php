<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A named set of permissions an account owner defines and gives to team members (team_role = "profile:<id>"). */
class AccessProfile extends Model
{
    protected $fillable = ['user_id', 'name', 'permissions'];
    protected $casts = ['permissions' => 'array'];

    /** @var array<int,array|null> */
    private static array $memo = [];

    protected static function booted(): void
    {
        $flush = fn () => self::$memo = [];
        static::saved($flush);
        static::deleted($flush);
    }

    /** Permissions of profile id, or null when it does not exist. */
    public static function permsFor(int $id): ?array
    {
        if (!array_key_exists($id, self::$memo)) {
            self::$memo[$id] = optional(self::find($id))->permissions;
        }

        return self::$memo[$id];
    }
}
