<?php

namespace App\Http\Controllers;

use App\Services\Analytics\ReportCatalog;
use Illuminate\Http\Request;

/** The Reports page: every card starts hidden and loads its data only when it is opened. */
class ReportsController extends Controller
{
    public function index(Request $request)
    {
        $days = in_array((int) $request->query('days'), [7, 30, 90, 180, 365], true) ? (int) $request->query('days') : 90;

        return view('reports.index', ['days' => $days, 'cards' => ReportCatalog::visibleTo($request->user()), 'sections' => ReportCatalog::SECTIONS]);
    }

    public function data(Request $request, string $key, ReportCatalog $catalog)
    {
        abort_unless(ReportCatalog::has($key) && isset(ReportCatalog::visibleTo($request->user())[$key]), 404);

        return response()->json($catalog->build($key, $request->user(), $request->filled('days') ? (int) $request->query('days') : null));
    }
}
