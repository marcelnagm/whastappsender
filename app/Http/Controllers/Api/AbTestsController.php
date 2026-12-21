<?php

namespace App\Http\Controllers\Api;

use App\Models\AbTest;
use App\Services\Campaigns\AbTests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** A/B tests of campaign messages. */
class AbTestsController extends ApiController
{
    public function __construct(private AbTests $svc)
    {
    }

    private function find(int $id): AbTest
    {
        return AbTest::where('user_id', Auth::id())->findOrFail($id);
    }

    public function index()
    {
        return $this->success(['tests' => AbTest::where('user_id', Auth::id())->orderByDesc('id')->limit(100)->get()->map(fn ($t) => $this->svc->present($t, false))->all()]);
    }

    public function show(int $id)
    {
        return $this->success($this->svc->present($this->find($id)));
    }

    public function store(Request $request)
    {
        $d = $request->only(['name', 'variants', 'audience', 'sample_pct', 'metric', 'window_hours']);
        if ($request->has('auto_send_winner')) {
            $d['auto_send_winner'] = $request->boolean('auto_send_winner');
        }

        return $this->success($this->svc->present($this->svc->create(Auth::user(), $d), false), '', 201);
    }

    public function start(int $id)
    {
        return $this->success($this->svc->present($this->svc->start($this->find($id))));
    }

    public function winner(Request $request, int $id)
    {
        $d = $request->validate(['item_id' => 'nullable|integer']);

        return $this->success($this->svc->present($this->svc->sendWinner($this->find($id), $d['item_id'] ?? null)));
    }

    public function cancel(int $id)
    {
        return $this->success($this->svc->present($this->svc->cancel($this->find($id)), false));
    }
}
