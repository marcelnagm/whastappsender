<?php

namespace App\Http\Controllers;

use App\Models\DocumentLink;
use App\Models\Event;
use App\Models\SharedDocument;
use App\Models\Survey;
use App\Services\Forms\Events;
use App\Services\Forms\Surveys;
use App\Services\SalesOps\SharedDocuments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Pages anyone with the link can open: event sign-up, survey and shared document. */
class PublicPagesController extends Controller
{
    public function event(string $token)
    {
        return view('public-pages.event', ['event' => Event::where('token', $token)->firstOrFail()]);
    }

    public function register(Request $r, Events $events, string $token)
    {
        $events->register(Event::where('token', $token)->firstOrFail(), $r->all());

        return back()->with('done', true);
    }

    public function survey(string $token)
    {
        return view('public-pages.survey', ['survey' => Survey::where('token', $token)->where('active', true)->firstOrFail()]);
    }

    public function answer(Request $r, Surveys $surveys, string $token)
    {
        $surveys->answer(Survey::where('token', $token)->firstOrFail(), (array) $r->input('a', []));

        return back()->with('done', true);
    }

    public function document(SharedDocuments $docs, string $token)
    {
        $link = DocumentLink::where('token', $token)->firstOrFail();
        $d = SharedDocument::findOrFail($link->document_id);
        abort_unless(Storage::disk('local')->exists($d->path), 404);
        $docs->open($link, $d);
        $headers = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];
        // only types a browser can show without running anything are opened in place
        $inline = in_array($d->mime, ['application/pdf', 'image/png', 'image/jpeg'], true);

        return $inline ? Storage::disk('local')->response($d->path, $d->name, $headers + ['Content-Type' => $d->mime]) : Storage::disk('local')->download($d->path, $d->name, $headers);
    }
}
