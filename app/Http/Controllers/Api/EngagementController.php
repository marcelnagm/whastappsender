<?php

namespace App\Http\Controllers\Api;

use App\Services\SalesOps\FieldVisits;
use App\Services\Tasks\Projects;
use App\Services\Forms\Events;
use App\Services\Forms\Surveys;
use App\Services\SalesOps\SharedDocuments;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Field visits, projects, events, surveys and shared documents. */
class EngagementController extends ApiController
{
    private function uid(): int
    {
        return (int) Auth::id();
    }

    public function visits(FieldVisits $s)
    {
        return $this->success(['visits' => $s->list($this->uid())]);
    }

    public function planVisit(Request $r, FieldVisits $s)
    {
        return $this->success(['id' => $s->plan($this->uid(), TeamContext::actor($r), $r->all())->id], 'Created.', 201);
    }

    public function checkIn(Request $r, FieldVisits $s, int $visit)
    {
        return $this->success($s->checkIn($this->uid(), $visit, $r->all()));
    }

    public function checkOut(Request $r, FieldVisits $s, int $visit)
    {
        return $this->success($s->checkOut($this->uid(), $visit, $r->input('notes')));
    }

    public function projects(Projects $s)
    {
        return $this->success($s->report($this->uid()));
    }

    public function saveTemplate(Request $r, Projects $s, ?int $template = null)
    {
        return $this->success(['id' => $s->saveTemplate($this->uid(), $r->all(), $template)->id], 'Saved.', $template ? 200 : 201);
    }

    public function startProject(Request $r, Projects $s)
    {
        $d = $r->validate(['template_id' => 'required|integer', 'contact' => 'nullable|string|max:160']);

        return $this->success(['id' => $s->start($this->uid(), (int) $d['template_id'], $d['contact'] ?? null)->id], 'Created.', 201);
    }

    public function toggleStep(Request $r, Projects $s, int $task)
    {
        return $this->success(['done' => $s->toggle($this->uid(), $task, TeamContext::actor($r)->id)]);
    }

    public function events(Events $s)
    {
        return $this->success(['events' => $s->list($this->uid())]);
    }

    public function saveEvent(Request $r, Events $s, ?int $event = null)
    {
        $e = $s->save($this->uid(), $r->all(), $event);

        return $this->success(['id' => $e->id, 'url' => route('events.public', $e->token)], 'Saved.', $event ? 200 : 201);
    }

    public function attend(Events $s, int $registration)
    {
        $s->attend($this->uid(), $registration);

        return $this->success(['id' => $registration]);
    }

    public function surveys(Surveys $s)
    {
        return $this->success(['surveys' => $s->list($this->uid())]);
    }

    public function saveSurvey(Request $r, Surveys $s, ?int $survey = null)
    {
        $row = $s->save($this->uid(), $r->all(), $survey);

        return $this->success(['id' => $row->id, 'url' => route('surveys.public', $row->token)], 'Saved.', $survey ? 200 : 201);
    }

    public function documents(SharedDocuments $s)
    {
        return $this->success(['documents' => $s->list($this->uid())]);
    }

    public function upload(Request $r, SharedDocuments $s)
    {
        return $this->success(['id' => $s->upload($this->uid(), $r->file('file'))->id], 'Created.', 201);
    }

    public function documentLink(Request $r, SharedDocuments $s, int $document)
    {
        $l = $s->link($this->uid(), $document, $r->input('contact'), TeamContext::actor($r)->id);

        return $this->success(['url' => route('documents.public', $l->token)], 'Created.', 201);
    }

    public function deleteDocument(SharedDocuments $s, int $document)
    {
        $s->delete($this->uid(), $document);

        return $this->success(['id' => $document]);
    }
}
