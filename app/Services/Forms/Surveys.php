<?php

namespace App\Services\Forms;

use App\Models\Survey;
use App\Models\SurveyResponse;
use Illuminate\Support\Str;

/** Custom surveys with a public link. A question is "text", "rating" (1-5) or "choice". */
class Surveys
{
    /** Question lines: "Text?", "Rate us? | rating" or "Which one? | A; B; C". */
    public function save(int $userId, array $input, ?int $id = null): Survey
    {
        $d = validator($input, ['title' => 'required|string|max:160', 'questions' => 'required|array|min:1|max:20', 'questions.*' => 'required|string|max:400', 'active' => 'sometimes|boolean'])->validate();
        $d['questions'] = array_map(function (string $line) {
            [$q, $kind] = array_pad(array_map('trim', explode('|', $line, 2)), 2, '');
            $options = str_contains($kind, ';') ? array_values(array_filter(array_map('trim', explode(';', $kind)))) : [];

            return ['q' => $q, 'type' => $options ? 'choice' : ($kind === 'rating' ? 'rating' : 'text'), 'options' => $options];
        }, array_values($d['questions']));
        $s = $id ? Survey::where('user_id', $userId)->findOrFail($id) : new Survey(['user_id' => $userId, 'token' => Str::random(32), 'active' => true]);
        abort_if($id && $s->questions !== $d['questions'] && SurveyResponse::where('survey_id', $id)->exists(), 422, __('A survey with answers cannot change its questions.'));
        $s->fill($d)->save();

        return $s;
    }

    public function answer(Survey $survey, array $answers): void
    {
        abort_unless($survey->active, 404);
        $clean = [];
        foreach ($survey->questions as $i => $q) {
            $a = $answers[$i] ?? null;
            $a = is_scalar($a) ? mb_substr(trim((string) $a), 0, 1000) : '';
            abort_if($a === '' && $q['type'] !== 'text', 422, __('Answer all the questions.'));
            abort_if($q['type'] === 'rating' && !in_array($a, ['1', '2', '3', '4', '5'], true), 422, __('Answer all the questions.'));
            abort_if($q['type'] === 'choice' && !in_array($a, $q['options'], true), 422, __('Answer all the questions.'));
            $clean[$i] = $a;
        }
        SurveyResponse::create(['survey_id' => $survey->id, 'answers' => $clean]);
    }

    public function list(int $userId): array
    {
        return Survey::where('user_id', $userId)->latest('id')->limit(50)->get()->map(function (Survey $s) {
            $rows = SurveyResponse::where('survey_id', $s->id)->latest('id')->limit(1000)->pluck('answers');
            $results = collect($s->questions)->map(function ($q, $i) use ($rows) {
                $values = $rows->map(fn ($a) => $a[$i] ?? '')->filter(fn ($v) => $v !== '');

                return ['question' => $q['q'], 'type' => $q['type'], 'average' => $q['type'] === 'rating' && $values->count() ? round($values->avg(), 2) : null,
                    'counts' => $q['type'] === 'choice' ? $values->countBy()->all() : null, 'latest' => $q['type'] === 'text' ? $values->take(10)->values()->all() : null];
            })->all();

            return ['id' => $s->id, 'title' => $s->title, 'active' => $s->active, 'url' => route('surveys.public', $s->token), 'responses' => SurveyResponse::where('survey_id', $s->id)->count(), 'results' => $results];
        })->all();
    }
}
