<?php

namespace App\Http\Controllers\Api;

use App\Models\SalesQuota;
use App\Services\Copilot\SalesQuotas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Sales quotas per person and period, attainment and forecast against them. */
class QuotasController extends ApiController
{
    public function __construct(private SalesQuotas $svc)
    {
    }

    public function index(Request $request)
    {
        return $this->success(['quotas' => $this->svc->list(Auth::user(), $request->query('period'))]);
    }

    public function attainment(Request $request)
    {
        $period = (string) ($request->query('period') ?: SalesQuotas::current());
        $out = $this->svc->attainment(Auth::user(), $period);
        if ($request->boolean('history')) {
            $out['history'] = $this->svc->history(Auth::user(), $request->filled('member_id') ? (int) $request->query('member_id') : null);
        }

        return $this->success($out);
    }

    public function set(Request $request)
    {
        $d = $request->validate(['member_id' => 'nullable|integer|min:0', 'period' => 'required|string|max:8', 'target' => 'required|numeric']);
        $q = $this->svc->set(Auth::user(), (int) ($d['member_id'] ?? 0), $d['period'], (float) $d['target']);

        return $this->success($q->only(['id', 'member_id', 'period', 'target']), '', 201);
    }

    public function destroy(int $id)
    {
        SalesQuota::where('user_id', Auth::id())->findOrFail($id)->delete();

        return $this->success(['deleted' => true]);
    }
}
