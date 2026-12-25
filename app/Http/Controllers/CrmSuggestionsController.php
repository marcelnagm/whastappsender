<?php

namespace App\Http\Controllers;

use App\Models\Chat;
use App\Models\CrmSuggestion;
use App\Models\User;
use App\Services\AI\Llm\LlmException;
use App\Services\Copilot\CrmSuggester;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;

/** Screen "CRM suggestions": read a conversation, review the proposed changes, apply or reject. */
class CrmSuggestionsController extends Controller
{
    public function index(Request $request, CrmSuggester $suggester)
    {
        $uid = $request->user()->id;
        $actor = TeamContext::actor($request);
        $rows = CrmSuggestion::where('user_id', $uid)->where('status', 'pending')->latest('id')->limit(30)->get();
        $chats = Chat::where('user_id', $uid)->with('contact')->orderByDesc('last_message_at')->limit(50)->get();
        $names = Chat::where('user_id', $uid)->whereIn('id', $rows->pluck('chat_id'))->with('contact')->get()->keyBy('id');

        return view('crm-suggestions.index', ['rows' => $rows->map(fn ($r) => ['model' => $r, 'items' => $suggester->visible($actor, $r), 'chat' => $names->get($r->chat_id)]), 'chats' => $chats]);
    }

    public function store(Request $request, CrmSuggester $suggester)
    {
        $d = $request->validate(['chat_id' => 'required|integer']);
        try {
            $suggester->suggest(User::findOrFail($request->user()->id), (int) $d['chat_id']);
        } catch (LlmException $e) {
            return back()->withErrors([$e->getMessage()]);
        }

        return back()->with('success', __('Review the suggested changes below.'));
    }

    public function decide(Request $request, CrmSuggester $suggester, int $suggestion)
    {
        $row = CrmSuggestion::where('user_id', $request->user()->id)->where('status', 'pending')->findOrFail($suggestion);
        $actor = TeamContext::actor($request);
        if ($request->input('action') === 'reject') {
            $row->update(['status' => 'rejected', 'decided_by' => $actor->id, 'decided_at' => now()]);

            return back()->with('success', __('Suggestion discarded.'));
        }
        $suggester->apply(User::findOrFail($request->user()->id), $actor, $row, (array) $request->input('fields', []));

        return back()->with('success', __('CRM updated.'));
    }
}
