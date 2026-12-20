<?php

namespace App\Http\Controllers\Api;

use App\Models\CustomReport;
use App\Services\Reports\ReportBuilder;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Custom reports: build a one-off report, save it, run it again, export CSV. */
class CustomReportsController extends ApiController
{
    private function def(Request $request): array
    {
        try {
            return ReportBuilder::normalize($request->all());
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
    }

    public function index()
    {
        return $this->success(['reports' => CustomReport::where('user_id', Auth::id())->orderBy('name')->get(['id', 'name', 'definition', 'updated_at']), 'options' => ReportBuilder::meta()]);
    }

    /** Runs a definition without saving it. */
    public function preview(Request $request, ReportBuilder $b)
    {
        return $this->success($b->run(Auth::id(), $this->def($request)));
    }

    public function store(Request $request)
    {
        $request->validate(['name' => 'required|string|max:120']);
        $r = CustomReport::create(['user_id' => Auth::id(), 'name' => $request->input('name'), 'definition' => $this->def($request), 'created_by' => TeamContext::actor($request)?->id]);

        return $this->success($r, '', 201);
    }

    public function update(Request $request, int $report)
    {
        $r = CustomReport::where('user_id', Auth::id())->findOrFail($report);
        $request->validate(['name' => 'sometimes|string|max:120']);
        $r->update(['name' => $request->input('name', $r->name)] + ($request->has('entity') ? ['definition' => $this->def($request)] : []));

        return $this->success($r->fresh());
    }

    public function destroy(int $report)
    {
        CustomReport::where('user_id', Auth::id())->findOrFail($report)->delete();

        return $this->success(null, __('Report deleted.'));
    }

    /** Runs a saved report (format=csv downloads it). */
    public function run(Request $request, ReportBuilder $b, int $report)
    {
        $r = CustomReport::where('user_id', Auth::id())->findOrFail($report);
        $res = $b->run(Auth::id(), $r->definition);
        if ($request->query('format') === 'csv') {
            return response(ReportBuilder::csv($res), 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="report-' . $r->id . '.csv"']);
        }

        return $this->success($res + ['name' => $r->name]);
    }
}
