<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/** A record found by its id is only the signed-in account's own (or any, for a platform admin); anything else looks like it does not exist. */
trait ChecksOwnership
{
    protected function owned(?Model $model): Model
    {
        abort_if($model === null, 404);
        $ok = (int) $model->user_id === (int) Auth::id() || (Auth::user() && Auth::user()->isAdmin());
        abort_unless($ok, 404);

        return $model;
    }

    /** The campaign a new or edited message points to must be the account's own. */
    protected function ownedCampaignId(mixed $campaignId): void
    {
        if ($campaignId !== null && $campaignId !== '') {
            \Illuminate\Support\Facades\Validator::make(['campaign_id' => $campaignId], ['campaign_id' => [\Illuminate\Validation\Rule::exists((new \App\Models\Campaign)->getTable(), 'id')->where('user_id', Auth::id())]])->validate();
        }
    }
}
