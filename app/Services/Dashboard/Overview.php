<?php

namespace App\Services\Dashboard;

use App\Models\User;
use App\Services\Chat\ChatAssignment;
use App\Services\Team\TeamContext;

/** The whole dashboard for the signed-in person: Mission Control (what is happening) plus the insights (what it means), limited to what their role may see. */
class Overview
{
    public function for(User $owner): array
    {
        $team = app(TeamContext::class);
        $can = ['chat' => $team->can('chat'), 'deals' => $team->can('deals'), 'tasks' => $team->can('tasks'), 'contacts' => $team->can('contacts.view'), 'campaigns' => $team->can('campaigns.view')];
        $only = app(ChatAssignment::class)->restrictedTo($owner);
        $mc = app(MissionControl::class)->build($owner, $only, $can);
        $mc['insights'] = app(DashboardInsights::class)->build($owner, $can, $mc, $only);

        return $mc;
    }
}
