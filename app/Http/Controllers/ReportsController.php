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

        $compare = in_array($request->query('compare'), ReportCatalog::COMPARE_WITH, true) ? $request->query('compare') : '';

        return view('reports.index', ['days' => $days, 'compare' => $compare, 'cards' => ReportCatalog::visibleTo($request->user()), 'schedules' => \App\Models\ReportSchedule::where('user_id', $request->user()->id)->orderBy('id')->get(), 'sections' => ReportCatalog::SECTIONS]);
    }

    public function data(Request $request, string $key, ReportCatalog $catalog)
    {
        abort_unless(ReportCatalog::has($key) && isset(ReportCatalog::visibleTo($request->user())[$key]), 404);

        $days = $request->filled('days') ? (int) $request->query('days') : null;
        $with = (string) $request->query('compare');
        if (ReportCatalog::comparable($key) && in_array($with, ReportCatalog::COMPARE_WITH, true)) {
            $c = $catalog->compare($key, $request->user(), $days, $with);

            return response()->json($c['current'] + ['compare' => ['with' => $with, 'previous' => $c['headline']['previous'], 'change_pct' => $c['headline']['change_pct'], 'trend' => $c['headline']['trend'], 'window' => $c['previous_window']]]);
        }

        return response()->json($catalog->build($key, $request->user(), $days));
    }

    public function export(Request $request, string $key, \App\Services\Analytics\ReportExport $export)
    {
        $f = $export->make($key, $request->user(), (string) $request->query('format', 'csv'), $request->filled('days') ? (int) $request->query('days') : null, $request->query('compare'));

        return response($f['content'], 200, ['Content-Type' => $f['mime'], 'Content-Disposition' => 'attachment; filename="' . $f['filename'] . '"']);
    }

    public function storeSchedule(Request $request, \App\Services\Analytics\ReportScheduler $scheduler)
    {
        $d = $request->only(['report', 'frequency', 'format', 'days', 'compare']);
        $d['recipients'] = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) $request->input('recipients')))));
        $scheduler->create($request->user(), $d);

        return redirect()->route('reports.index')->with('status', __('Scheduled.'));
    }

    public function destroySchedule(Request $request, int $schedule)
    {
        \App\Models\ReportSchedule::where('user_id', $request->user()->id)->findOrFail($schedule)->delete();

        return redirect()->route('reports.index');
    }

    /** Meeting mode: big numbers, the change of each, talking points; prints cleanly */
    public function weekly(Request $request, \App\Services\Analytics\WeeklyReview $review)
    {
        $days = in_array((int) $request->query('days'), [7, 14, 28], true) ? (int) $request->query('days') : 7;

        return view('reports.weekly', ['r' => $review->report($request->user(), $days)]);
    }
}
