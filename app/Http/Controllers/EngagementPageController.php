<?php

namespace App\Http\Controllers;

use App\Services\SalesOps\FieldVisits;
use App\Services\Tasks\Projects;
use App\Services\Forms\Events;
use App\Services\Forms\Surveys;
use App\Services\SalesOps\SharedDocuments;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;

/** Screens "Visits", "Projects", "Events", "Surveys" and "Documents". */
class EngagementPageController extends Controller
{
    private function lines(Request $r, string $key): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $r->input($key)))));
    }

    private function done()
    {
        return back()->with('success', __('Saved.'));
    }

    public function visits(Request $r, FieldVisits $s)
    {
        return view('engagement.visits', ['visits' => $s->list($r->user()->id)]);
    }

    public function planVisit(Request $r, FieldVisits $s)
    {
        $s->plan($r->user()->id, TeamContext::actor($r), $r->all());

        return $this->done();
    }

    public function checkIn(Request $r, FieldVisits $s, int $visit)
    {
        $s->checkIn($r->user()->id, $visit, $r->all());

        return $this->done();
    }

    public function checkOut(Request $r, FieldVisits $s, int $visit)
    {
        $s->checkOut($r->user()->id, $visit, $r->input('notes'));

        return $this->done();
    }

    public function projects(Request $r, Projects $s)
    {
        return view('engagement.projects', ['report' => $s->report($r->user()->id)]);
    }

    public function saveTemplate(Request $r, Projects $s)
    {
        $s->saveTemplate($r->user()->id, ['name' => $r->input('name'), 'steps' => $this->lines($r, 'steps'), 'auto_on_won' => $r->boolean('auto_on_won')]);

        return $this->done();
    }

    public function startProject(Request $r, Projects $s)
    {
        $s->start($r->user()->id, $r->integer('template_id'), $r->input('contact'));

        return $this->done();
    }

    public function toggleStep(Request $r, Projects $s, int $task)
    {
        $s->toggle($r->user()->id, $task, TeamContext::actor($r)->id);

        return back();
    }

    public function events(Request $r, Events $s)
    {
        return view('engagement.events', ['events' => $s->list($r->user()->id)]);
    }

    public function saveEvent(Request $r, Events $s)
    {
        $s->save($r->user()->id, $r->all());

        return $this->done();
    }

    public function attend(Request $r, Events $s, int $registration)
    {
        $s->attend($r->user()->id, $registration);

        return back();
    }

    public function surveys(Request $r, Surveys $s)
    {
        return view('engagement.surveys', ['surveys' => $s->list($r->user()->id)]);
    }

    public function saveSurvey(Request $r, Surveys $s)
    {
        $s->save($r->user()->id, ['title' => $r->input('title'), 'questions' => $this->lines($r, 'questions')]);

        return $this->done();
    }

    public function documents(Request $r, SharedDocuments $s)
    {
        return view('engagement.documents', ['documents' => $s->list($r->user()->id)]);
    }

    public function upload(Request $r, SharedDocuments $s)
    {
        $s->upload($r->user()->id, $r->file('file'));

        return $this->done();
    }

    public function documentLink(Request $r, SharedDocuments $s, int $document)
    {
        $s->link($r->user()->id, $document, $r->input('contact'), TeamContext::actor($r)->id);

        return $this->done();
    }

    public function deleteDocument(Request $r, SharedDocuments $s, int $document)
    {
        $s->delete($r->user()->id, $document);

        return back()->with('success', __('Removed.'));
    }
}
