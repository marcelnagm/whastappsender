<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\CustomReportsController as Api;
use App\Models\CustomReport;
use App\Services\Reports\ReportBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Screen of the custom report builder; every action calls the same API controller as REST and MCP. */
class CustomReportsPageController extends Controller
{
    public function index()
    {
        return view('custom-reports.index', ['reports' => CustomReport::where('user_id', Auth::id())->orderBy('name')->get(['id', 'name', 'definition']), 'meta' => ReportBuilder::meta()]);
    }

    private function json($res)
    {
        return response()->json(json_decode($res->getContent(), true), $res->getStatusCode());
    }

    public function preview()
    {
        return $this->json(app()->call(Api::class . '@preview'));
    }

    public function store()
    {
        return $this->json(app()->call(Api::class . '@store'));
    }

    public function destroy(int $report)
    {
        return $this->json(app()->call(Api::class . '@destroy', ['report' => $report]));
    }

    public function csv(int $report)
    {
        return app()->call(Api::class . '@run', ['report' => $report]);
    }
}
