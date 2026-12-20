<?php

namespace App\Http\Controllers\Api;

use App\Models\BotFlow;
use App\Models\Chat;
use App\Services\Flows\FlowEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Chatbot flows (blocks: message, question, condition, tag, deal, ai, handoff, end) over REST, MCP and the visual editor. */
class FlowController extends ApiController
{
    private function own(int $id): BotFlow
    {
        return BotFlow::where('user_id', Auth::id())->findOrFail($id);
    }

    public function index()
    {
        return $this->success(['flows' => BotFlow::where('user_id', Auth::id())->orderBy('id')->get(['id', 'name', 'active', 'trigger', 'keywords', 'updated_at']), 'block_types' => FlowEngine::TYPES]);
    }

    public function show(int $flow)
    {
        return $this->success($this->own($flow));
    }

    public function store(Request $request)
    {
        return $this->save($request, new BotFlow(['user_id' => Auth::id()]), true);
    }

    public function update(Request $request, int $flow)
    {
        return $this->save($request, $this->own($flow), false);
    }

    private function save(Request $request, BotFlow $f, bool $new)
    {
        $d = $request->validate([
            'name' => ($new ? 'required' : 'sometimes') . '|string|max:120', 'active' => 'sometimes|boolean', 'trigger' => 'sometimes|in:keyword,first,manual',
            'keywords' => 'nullable|string|max:300', 'start' => 'sometimes|nullable|string|max:40', 'nodes' => ($new ? 'required' : 'sometimes') . '|array',
        ]);
        if (isset($d['nodes'])) {
            $d['nodes'] = FlowEngine::clean($d['nodes']);
        }
        $f->fill($d);
        if (!$f->nodes) {
            $f->nodes = [];
        }
        $errors = FlowEngine::validate($f->nodes, $f->start);
        if ($f->active && $errors) {
            return $this->error(implode(' ', $errors), 422);
        }
        if (($d['trigger'] ?? $f->trigger ?? 'keyword') === 'keyword' && $f->active && trim((string) $f->keywords) === '') {
            return $this->error(__('Add at least one keyword to start the flow.'), 422);
        }
        $f->save();

        return $this->success(['flow' => $f->fresh(), 'problems' => $errors], '', $new ? 201 : 200);
    }

    public function destroy(int $flow)
    {
        $f = $this->own($flow);
        \App\Models\BotFlowSession::where('flow_id', $f->id)->delete();
        $f->delete();

        return $this->success(null, __('Flow deleted.'));
    }

    /** Starts the flow on a conversation by hand. */
    public function run(int $flow, Chat $chat)
    {
        $f = $this->own($flow);
        abort_unless((int) $chat->user_id === (int) Auth::id(), 404);
        abort_if(FlowEngine::validate($f->nodes ?? [], $f->start), 422, __('The flow has problems: open it and fix them.'));
        $s = app(FlowEngine::class)->start($f, $chat, Auth::user());

        return $this->success(['status' => $s->status, 'waiting_at' => $s->node], '', 201);
    }
}
