<?php

namespace App\Http\Controllers;

use App\Models\ContactForm;
use App\Models\LandingPage;
use App\Models\User;
use App\Services\Landing\LandingPages;
use Illuminate\Http\Request;

/** The public landing page: no login, visits counted, the form is the account's own embeddable form. */
class PublicLandingController extends Controller
{
    public function show(Request $request, string $slug, LandingPages $svc)
    {
        $page = LandingPage::where('slug', $slug)->where('active', true)->firstOrFail();
        $form = ContactForm::where('user_id', $page->user_id)->where('active', true)->find($page->contact_form_id);
        abort_unless($form, 404);
        $svc->record($page, $request);
        $company = (string) (User::whereKey($page->user_id)->value('name') ?: config('app.name'));

        return response()->view('landing.show', ['p' => $page, 'form' => $form, 'company' => $company, 'accent' => preg_match('/^#[0-9a-fA-F]{3,8}$/', (string) $page->accent_color) ? $page->accent_color : '#0d6efd'])
            ->header('Referrer-Policy', 'strict-origin-when-cross-origin');
    }
}
