<?php

namespace App\Http\Controllers\Api;

use App\Models\CrmSuggestion;
use App\Models\KbArticle;
use App\Models\User;
use App\Services\AI\Llm\LlmException;
use App\Services\Copilot\CrmSuggester;
use App\Services\Help\HelpCenters;
use App\Services\SalesOps\TicketArticleDrafter;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** CRM suggestions read from conversations, knowledge-base articles and the public help center. */
class HelpController extends ApiController
{
    private function owner(): User
    {
        return User::findOrFail(Auth::id());
    }

    public function suggest(Request $r, CrmSuggester $s)
    {
        $d = $r->validate(['chat_id' => 'required|integer']);
        try {
            $row = $s->suggest($this->owner(), (int) $d['chat_id']);
        } catch (LlmException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($this->suggestion($s, $r, $row), 'Created.', 201);
    }

    public function suggestions(Request $r, CrmSuggester $s)
    {
        $status = in_array($r->input('status'), ['pending', 'applied', 'rejected'], true) ? $r->input('status') : 'pending';
        $rows = CrmSuggestion::where('user_id', Auth::id())->where('status', $status)->latest('id')->limit(50)->get();

        return $this->success(['suggestions' => $rows->map(fn ($x) => $this->suggestion($s, $r, $x))->all()]);
    }

    public function apply(Request $r, CrmSuggester $s, int $suggestion)
    {
        $d = $r->validate(['fields' => 'nullable|array', 'fields.*' => 'string|max:60']);
        $row = CrmSuggestion::where('user_id', Auth::id())->findOrFail($suggestion);

        return $this->success(['applied' => $s->apply($this->owner(), TeamContext::actor($r), $row, $d['fields'] ?? null)]);
    }

    public function reject(Request $r, int $suggestion)
    {
        $row = CrmSuggestion::where('user_id', Auth::id())->findOrFail($suggestion);
        abort_unless($row->status === 'pending', 422, __('This suggestion was already decided.'));
        $row->update(['status' => 'rejected', 'decided_by' => TeamContext::actor($r)->id, 'decided_at' => now()]);

        return $this->success(['id' => $row->id, 'status' => 'rejected']);
    }

    private function suggestion(CrmSuggester $s, Request $r, CrmSuggestion $row): array
    {
        return ['id' => $row->id, 'chat_id' => $row->chat_id, 'contact_id' => $row->contact_id, 'deal_id' => $row->deal_id, 'status' => $row->status,
            'items' => $s->visible(TeamContext::actor($r), $row), 'created_at' => $row->created_at?->toIso8601String()];
    }

    public function articles()
    {
        return $this->success(['articles' => KbArticle::where('user_id', Auth::id())->latest('id')->limit(200)->get()]);
    }

    private function articleData(Request $r, bool $create): array
    {
        $need = $create ? 'required' : 'sometimes|required';

        return $r->validate(['title' => "$need|string|max:160", 'body' => "$need|string|max:4000", 'keywords' => 'nullable|string|max:255',
            'active' => 'sometimes|boolean', 'public' => 'sometimes|boolean']);
    }

    public function createArticle(Request $r)
    {
        $row = KbArticle::create($this->articleData($r, true) + ['user_id' => Auth::id(), 'created_by' => TeamContext::actor($r)->id, 'active' => true, 'public' => false]);

        return $this->success($row->fresh(), 'Created.', 201);
    }

    public function updateArticle(Request $r, int $article)
    {
        $row = KbArticle::where('user_id', Auth::id())->findOrFail($article);
        $row->update($this->articleData($r, false));

        return $this->success($row->fresh());
    }

    public function deleteArticle(int $article)
    {
        KbArticle::where('user_id', Auth::id())->findOrFail($article)->delete();

        return $this->success(['id' => $article]);
    }

    public function helpCenter(HelpCenters $h)
    {
        return $this->success($h->present($h->for($this->owner())));
    }

    public function updateHelpCenter(Request $r, HelpCenters $h)
    {
        return $this->success($h->present($h->update($this->owner(), $r->only(['enabled', 'slug', 'title', 'intro']))));
    }

    public function draftFromTicket(Request $r, TicketArticleDrafter $drafter, int $ticket)
    {
        try {
            $row = $drafter->draft($this->owner(), TeamContext::actor($r), $ticket);
        } catch (LlmException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success($row->fresh(), 'Created.', 201);
    }
}
