<?php

namespace App\Services\Dashboard;

use App\Models\DashboardPref;

/** Which dashboard blocks a person sees and in which order the four sections come. Only known names are ever stored. */
class DashboardLayout
{
    /** section => the blocks in it */
    public const SECTIONS = [
        'top' => ['briefing', 'health'],
        'kpis' => ['kpis'],
        'cards' => ['month', 'funnel', 'cold_leads', 'stale_deals', 'my_goal'],
        'activity' => ['agenda', 'recent'],
    ];

    public static function blocks(): array
    {
        return array_merge(...array_values(self::SECTIONS));
    }

    /** @return array{sections:array<int,string>,hidden:array<int,string>,available:array<string,array<int,string>>} */
    public function get(int $userId): array
    {
        $p = DashboardPref::where('user_id', $userId)->first();

        return ['sections' => $this->order($p?->sections ?? []), 'hidden' => array_values(array_intersect(self::blocks(), $p?->hidden ?? [])), 'available' => self::SECTIONS];
    }

    /** an empty list for both resets to the default */
    public function set(int $userId, array $sections, array $hidden): array
    {
        $sections = $this->order($sections);
        $hidden = array_values(array_unique(array_intersect(self::blocks(), $hidden)));
        if ($sections === array_keys(self::SECTIONS) && !$hidden) {
            DashboardPref::where('user_id', $userId)->delete();
        } else {
            DashboardPref::updateOrCreate(['user_id' => $userId], ['sections' => $sections, 'hidden' => $hidden]);
        }

        return $this->get($userId);
    }

    /** the given order first (known names, once each), then whatever is missing in default order */
    private function order(array $given): array
    {
        $known = array_keys(self::SECTIONS);
        $first = array_values(array_unique(array_filter($given, fn ($s) => in_array($s, $known, true))));

        return array_merge($first, array_values(array_diff($known, $first)));
    }
}
