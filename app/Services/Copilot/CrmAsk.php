<?php

namespace App\Services\Copilot;

use App\Models\CrmQuestion;
use App\Models\User;
use App\Services\AI\AiUsageLog;
use App\Services\AI\Llm\LlmClient;
use App\Services\AI\Llm\LlmException;
use App\Services\Insights\InsightGenerator;

/**
 * "Ask the CRM": a question in plain language answered from the account's own numbers. Two small AI calls around a fixed list of read-only
 * queries (CrmQueries): the first only CHOOSES which queries to run, the code runs them, and the second only PHRASES the result. The AI never
 * writes SQL, never changes anything and sees only what those queries return (personal identifiers masked). Every question is logged.
 */
class CrmAsk
{
    public function __construct(private LlmClient $llm, private InsightGenerator $agents, private CrmQueries $queries)
    {
    }

    /** @return array{answer:string,queries:array<int,string>,data:array<string,mixed>} */
    public function ask(User $owner, string $question): array
    {
        $question = trim(mb_substr($question, 0, 500));
        if ($question === '') {
            throw new LlmException(__('Write a question.'));
        }
        if (!($profile = $this->agents->profileFor($owner))) {
            throw new LlmException(__('Create and turn on an AI agent (with its API key) to ask questions.'));
        }

        $catalog = collect(CrmQueries::catalog())->map(fn ($c, $n) => "- {$n}" . ($c['params'] ? ' (' . implode(', ', array_map(fn ($k, $s) => "{$k}: {$s['min']}-{$s['max']}", array_keys($c['params']), $c['params'])) . ')' : '') . ': ' . $c['description'])->implode("\n");
        $max = (int) config('copilot.ask.max_queries', 3);
        $plan = $this->llm->chat($profile, "You pick which read-only queries answer a business question. Today is " . now()->toDateString() . ". Answer ONLY with JSON: "
            . "{\"queries\":[{\"name\":\"query_name\",\"params\":{\"days\":30}}]} using at most {$max} queries from this list and only the listed parameters. "
            . "If no query can answer, return {\"queries\":[]}.\n\nQueries:\n{$catalog}", [['role' => 'user', 'content' => $question]]);
        AiUsageLog::record($owner->id, 'copilot_ask_plan', $profile, $profile->provider, $profile->model, $plan['tokens_in'] ?? null, $plan['tokens_out'] ?? null);

        $chosen = self::parsePlan((string) $plan['reply'], $max);
        $data = [];
        foreach ($chosen as $q) {
            $data[$q['name']] = ['params' => CrmQueries::cleanParams($q['name'], $q['params'])] + ['result' => $this->queries->run($q['name'], (int) $owner->id, $q['params'])];
        }
        if (!$data) {
            $answer = __('I cannot answer that with the data available. Try a question about deals, leads, customers at risk, waiting conversations, tasks, campaigns, satisfaction or conversation quality.');
            $this->log($owner, $question, [], $answer);

            return ['answer' => $answer, 'queries' => [], 'data' => []];
        }

        $json = PiiMasker::mask((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))[0];
        $json = mb_substr($json, 0, (int) config('copilot.ask.max_data_chars', 6000));
        $r = $this->llm->chat($profile, 'You answer a business question using ONLY the JSON data given. Write in the language of the question, short and direct (max 6 sentences), with the numbers. '
            . 'Never invent figures or facts that are not in the data; if the data does not contain the answer, say so. Money has no currency symbol in the data: do not add one.',
            [['role' => 'user', 'content' => "Question: {$question}\n\nData:\n{$json}"]]);
        AiUsageLog::record($owner->id, 'copilot_ask_answer', $profile, $profile->provider, $profile->model, $r['tokens_in'] ?? null, $r['tokens_out'] ?? null);

        $answer = trim((string) $r['reply']);
        $this->log($owner, $question, array_keys($data), $answer);

        return ['answer' => $answer, 'queries' => array_keys($data), 'data' => $data];
    }

    /** Tolerant reader: only names of the list survive, at most `$max`, without repeats. @return array<int,array{name:string,params:array}> */
    public static function parsePlan(string $reply, int $max = 3): array
    {
        if (!preg_match('/\{.*\}/s', $reply, $m) || !is_array($j = json_decode($m[0], true)) || !is_array($j['queries'] ?? null)) {
            return [];
        }
        $out = [];
        foreach ($j['queries'] as $q) {
            $name = is_array($q) ? ($q['name'] ?? null) : (is_string($q) ? $q : null);
            if (!is_string($name) || !isset(CrmQueries::catalog()[$name]) || isset($out[$name])) {
                continue;
            }
            $out[$name] = ['name' => $name, 'params' => is_array($q['params'] ?? null) ? $q['params'] : []];
            if (count($out) >= $max) {
                break;
            }
        }

        return array_values($out);
    }

    private function log(User $owner, string $question, array $queries, string $answer): void
    {
        CrmQuestion::create(['user_id' => $owner->id, 'asked_by' => $owner->id, 'question' => $question, 'queries' => $queries, 'answer' => mb_substr($answer, 0, 3000)]);
    }
}
