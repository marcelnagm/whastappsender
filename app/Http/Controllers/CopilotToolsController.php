<?php

namespace App\Http\Controllers;

use App\Models\CommerceSetting;
use App\Models\PrivacySetting;
use App\Services\Copilot\AiDisclosure;
use App\Services\Copilot\CampaignRoi;
use App\Services\Copilot\CrmAsk;
use App\Services\Copilot\UrgencyWatch;
use App\Services\AI\Llm\LlmException;
use App\Services\Copilot\IdentityResolver;
use App\Services\Copilot\OutcomeMeter;
use App\Services\Copilot\PaymentReminders;
use App\Services\Copilot\RetentionRunner;
use App\Services\Copilot\SalesCoach;
use App\Services\Copilot\VerticalPacks;
use Illuminate\Http\Request;

/** Screen of the copilot tools of phase two: payment reminders, privacy, identities, campaign return, coaching, packs and outcomes. */
class CopilotToolsController extends Controller
{
    public function index(Request $request)
    {
        $u = $request->user();

        return view('copilot.tools', [
            'commerce' => CommerceSetting::for($u->id), 'privacy' => PrivacySetting::for($u->id), 'reminders' => app(PaymentReminders::class)->upcoming($u),
            'roi' => app(CampaignRoi::class)->report($u->id), 'coaching' => app(SalesCoach::class)->team($u), 'suggestions' => app(IdentityResolver::class)->suggestions($u->id, 20),
            'packs' => app(VerticalPacks::class)->all(), 'outcomes' => app(OutcomeMeter::class)->usage($u), 'disclosure' => app(AiDisclosure::class)->summary($u->id),
            'urgent' => app(UrgencyWatch::class)->list($u->id, 7, true, 20),
        ]);
    }

    /** "Ask the CRM": the answer comes back in the flash message of the same page. */
    public function ask(Request $request)
    {
        $d = $request->validate(['question' => 'required|string|max:500']);
        try {
            $r = app(CrmAsk::class)->ask($request->user(), $d['question']);
        } catch (LlmException $e) {
            return back()->withInput()->withErrors(['question' => $e->getMessage()]);
        }

        return back()->withInput()->with('ask_answer', $r['answer']);
    }

    public function handleUrgent(Request $request, int $alert)
    {
        $a = \App\Models\UrgencyAlert::where('user_id', $request->user()->id)->findOrFail($alert);
        app(UrgencyWatch::class)->handle($a);

        return back()->with('success', __('Alert marked as handled.'));
    }

    public function payments(Request $request)
    {
        $d = $request->validate(['payment_instructions' => 'nullable|string|max:1500', 'dunning_days' => ['required', 'string', 'max:40', 'regex:/^-?\d{1,3}(,-?\d{1,3}){0,5}$/']]);
        CommerceSetting::updateOrCreate(['user_id' => $request->user()->id], $d + ['dunning_enabled' => $request->boolean('dunning_enabled')]);

        return back()->with('success', __('Payment settings saved.'));
    }

    public function privacy(Request $request)
    {
        $d = $request->validate(['message_retention_months' => 'nullable|integer|min:1|max:120', 'inactive_contact_months' => 'nullable|integer|min:6|max:240']);
        PrivacySetting::updateOrCreate(['user_id' => $request->user()->id], $d + ['mask_pii_for_ai' => $request->boolean('mask_pii_for_ai')]);

        return back()->with('success', __('Privacy settings saved.'));
    }

    public function retentionPreview(Request $request)
    {
        $r = app(RetentionRunner::class)->run(PrivacySetting::for($request->user()->id), true);

        return back()->with('success', __('If the policy ran now: :m message text(s) wiped and :c contact(s) anonymised.', ['m' => $r['messages'], 'c' => $r['contacts']]));
    }

    public function pack(Request $request, string $key)
    {
        $r = app(VerticalPacks::class)->apply($request->user(), $key);

        return back()->with('success', __('Pack applied: :f field(s), :q quick reply(ies) added.', ['f' => $r['fields'], 'q' => $r['quick_replies']]));
    }

    public function link(Request $request)
    {
        $d = $request->validate(['channel_contact_id' => 'required|integer', 'whatsapp_contact_id' => 'required|integer']);
        app(IdentityResolver::class)->apply($request->user()->id, $d['channel_contact_id'], $d['whatsapp_contact_id']);

        return back()->with('success', __('Contacts linked.'));
    }
}
