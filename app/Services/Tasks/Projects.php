<?php

namespace App\Services\Tasks;

use App\Models\Contact;
use App\Models\Deal;
use App\Models\Project;
use App\Models\ProjectTemplate;
use App\Models\Task;
use App\Services\Contacts\ContactLookup;

/** Onboarding / delivery projects: a template of steps becomes tasks with due dates, by hand or when a deal is won. */
class Projects
{
    /** Steps come as "title | days after the start", one per line. */
    public function saveTemplate(int $userId, array $input, ?int $id = null): ProjectTemplate
    {
        $d = validator($input, ['name' => 'required|string|max:120', 'steps' => 'required|array|min:1|max:40', 'steps.*' => 'required|string|max:180', 'auto_on_won' => 'sometimes|boolean'])->validate();
        $d['steps'] = array_map(function (string $line) {
            [$title, $days] = array_pad(explode('|', $line, 2), 2, '0');

            return ['title' => trim($title), 'days' => max(0, min(730, (int) $days))];
        }, array_values($d['steps']));
        $t = $id ? ProjectTemplate::where('user_id', $userId)->findOrFail($id) : new ProjectTemplate(['user_id' => $userId]);
        $t->fill($d)->save();

        return $t;
    }

    public function start(int $userId, int $templateId, ?string $contact, ?Deal $deal = null): Project
    {
        $t = ProjectTemplate::where('user_id', $userId)->findOrFail($templateId);
        $contactId = $contact ? ContactLookup::find($userId, $contact)->id : $deal?->contact_id;
        $who = $deal?->title ?: Contact::whereKey($contactId)->value('name');
        $p = Project::create(['user_id' => $userId, 'template_id' => $t->id, 'contact_id' => $contactId, 'deal_id' => $deal?->id, 'name' => mb_substr(trim($t->name . ($who ? " — $who" : '')), 0, 190)]);
        foreach ($t->steps as $step) {
            Task::create(['user_id' => $userId, 'project_id' => $p->id, 'contact_id' => $contactId, 'deal_id' => $deal?->id, 'assigned_to' => $deal?->assigned_to,
                'title' => $step['title'], 'due_at' => now()->addDays($step['days'])->endOfDay()]);
        }

        return $p;
    }

    public function syncDeal(Deal $deal): void
    {
        if ($deal->status !== 'won') {
            return;
        }
        foreach (ProjectTemplate::where('user_id', $deal->user_id)->where('auto_on_won', true)->pluck('id') as $id) {
            if (!Project::where('deal_id', $deal->id)->where('template_id', $id)->exists()) {
                $this->start((int) $deal->user_id, $id, null, $deal);
            }
        }
    }

    public function report(int $userId): array
    {
        $projects = Project::where('user_id', $userId)->latest('id')->limit(100)->get();
        $tasks = Task::whereIn('project_id', $projects->pluck('id'))->orderBy('due_at')->get()->groupBy('project_id');

        return ['templates' => ProjectTemplate::where('user_id', $userId)->orderBy('name')->get()->map->only(['id', 'name', 'steps', 'auto_on_won'])->values()->all(),
            'projects' => $projects->map(function ($p) use ($tasks) {
                $t = $tasks[$p->id] ?? collect();

                return ['id' => $p->id, 'name' => $p->name, 'contact_id' => $p->contact_id, 'deal_id' => $p->deal_id, 'done' => $t->whereNotNull('done_at')->count(), 'total' => $t->count(),
                    'tasks' => $t->map(fn ($x) => ['id' => $x->id, 'title' => $x->title, 'due_at' => $x->due_at?->toDateString(), 'done' => (bool) $x->done_at])->values()->all()];
            })->all()];
    }

    public function toggle(int $userId, int $taskId, int $by): bool
    {
        $t = Task::where('user_id', $userId)->whereNotNull('project_id')->findOrFail($taskId);
        $t->update($t->done_at ? ['done_at' => null, 'done_by' => null] : ['done_at' => now(), 'done_by' => $by]);

        return (bool) $t->done_at;
    }
}
