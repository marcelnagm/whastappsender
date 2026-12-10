<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Services\Analytics\PlatformRevenue;
use Illuminate\Http\Request;

/** Platform revenue and billing health. Administrators only (route group admin.api + admin tool). */
class RevenueController extends ApiController
{
    public function report(Request $r)
    {
        return $this->success(app(PlatformRevenue::class)->report((int) $r->input('months', 6)));
    }
}
