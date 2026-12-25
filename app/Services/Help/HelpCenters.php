<?php

namespace App\Services\Help;

use App\Models\HelpCenter;
use App\Models\User;
use Illuminate\Support\Str;

/** Settings of the public help center: only articles that are active AND marked public are ever shown. */
class HelpCenters
{
    public function for(User $owner): HelpCenter
    {
        return HelpCenter::where('user_id', $owner->id)->first()
            ?? new HelpCenter(['user_id' => $owner->id, 'enabled' => false, 'title' => __('Help center'), 'slug' => Str::lower(Str::random(10))]);
    }

    public function update(User $owner, array $input): HelpCenter
    {
        $center = $this->for($owner);
        $data = validator($input, [
            'enabled' => 'sometimes|boolean', 'title' => 'sometimes|required|string|max:120', 'intro' => 'nullable|string|max:500',
            'slug' => ['sometimes', 'required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', \Illuminate\Validation\Rule::unique('help_centers', 'slug')->ignore($center->id)],
        ])->validate();
        $center->fill($data)->save();

        return $center;
    }

    public function present(HelpCenter $c): array
    {
        return ['enabled' => (bool) $c->enabled, 'slug' => $c->slug, 'title' => $c->title, 'intro' => $c->intro, 'url' => route('help.index', $c->slug),
            'public_articles' => \App\Models\KbArticle::where('user_id', $c->user_id)->where('active', true)->where('public', true)->count()];
    }
}
