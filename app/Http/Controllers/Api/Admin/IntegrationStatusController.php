<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Services\Diagnostics\IntegrationCheck;
use Illuminate\Http\Request;

/** Status of the external services, for platform admins (route group admin.api + admin tool). */
class IntegrationStatusController extends ApiController
{
    public function index(Request $r, IntegrationCheck $check)
    {
        return $this->success($check->run($r->input('only') ? (string) $r->input('only') : null));
    }
}
