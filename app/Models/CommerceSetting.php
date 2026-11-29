<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommerceSetting extends Model
{
    protected $fillable = ['user_id', 'payment_instructions', 'dunning_enabled', 'dunning_days'];
    protected $casts = ['dunning_enabled' => 'boolean'];

    public static function for(int $userId): self
    {
        return static::firstOrNew(['user_id' => $userId], ['dunning_enabled' => false, 'dunning_days' => '-2,0,3,7']);
    }

    /** @return array<int,int> ascending day offsets from the renewal date */
    public function days(): array
    {
        $d = array_values(array_unique(array_map('intval', array_filter(explode(',', (string) $this->dunning_days), fn ($v) => trim($v) !== ''))));
        sort($d);

        return array_slice($d ?: [0], 0, 6);
    }
}
