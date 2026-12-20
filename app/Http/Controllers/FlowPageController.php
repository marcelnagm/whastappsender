<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\FlowController as Api;
use App\Models\BotFlow;
use App\Services\Flows\FlowEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** Visual editor of the chatbot flows. Saving runs the same API controller as REST and MCP. */
class FlowPageController extends Controller
{
    public function index()
    {
        return view('flows.index', ['flows' => BotFlow::where('user_id', Auth::id())->orderBy('id')->get()]);
    }

    public function edit(?int $flow = null)
    {
        $f = $flow ? BotFlow::where('user_id', Auth::id())->findOrFail($flow) : new BotFlow(['trigger' => 'keyword', 'nodes' => [], 'active' => false]);

        return view('flows.edit', ['flow' => $f, 'types' => FlowEngine::TYPES, 'tags' => \App\Models\ChatTag::where('user_id', Auth::id())->orderBy('name')->pluck('name')]);
    }

    public function save(Request $request, ?int $flow = null)
    {
        try {
            $res = $flow ? app()->call(Api::class . '@update', ['flow' => $flow]) : app()->call(Api::class . '@store');
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first()], 422);
        }
        $body = json_decode($res->getContent(), true);
        if ($res->getStatusCode() >= 400) {
            return response()->json(['message' => $body['message'] ?? __('Something went wrong.')], 422);
        }

        return response()->json(['id' => $body['data']['flow']['id'] ?? $flow, 'problems' => $body['data']['problems'] ?? []]);
    }

    public function destroy(int $flow)
    {
        app()->call(Api::class . '@destroy', ['flow' => $flow]);

        return redirect()->route('flows.index')->with('success', __('Flow deleted.'));
    }
}
