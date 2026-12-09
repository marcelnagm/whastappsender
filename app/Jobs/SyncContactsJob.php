<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\SyncCompleted;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Contact synchronisation with WhatsApp, in two steps so the size of the address book does not matter:
 *  1. this job reads the list from Evolution once and splits it into blocks (config sync.contacts_chunk);
 *  2. every block is its own short job (SyncContactsChunkJob) that any `default` worker can take, in parallel.
 * Nothing here loops over the whole list inside one job, so there is no 10-minute wall; and a block only writes what is
 * missing or changed, so running the synchronisation again (or retrying a block) skips what is already saved.
 */
class SyncContactsJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 280;   // reading a very large list from Evolution can take a while
    public int $uniqueFor = 900; // a second click while one run is going does nothing

    protected $userId;
    protected $instanceName;

    public function __construct($userId, $instanceName)
    {
        $this->userId = $userId;
        $this->instanceName = $instanceName;
    }

    public function uniqueId(): string
    {
        return $this->userId . ':' . $this->instanceName;
    }

    public function handle()
    {
        $config = config('services.whatsapp');
        $baseUrl = "{$config['protocol']}://{$config['url']}:{$config['port']}";
        $apiKey = $config['apikey'];
        $url = "{$baseUrl}/chat/findContacts/{$this->instanceName}";

        try {
            // Match your curl --data shape: JSON must be {"where": {}}
            $jsonPayload = json_encode([
                'where' => (object)[]
            ]);

            $response = Http::withHeaders([
                'apikey' => $apiKey,
                'Content-Type' => 'application/json'
            ])
                ->timeout(240)
                ->withBody($jsonPayload, 'application/json')
                ->post($url);
        } catch (Exception $ex) {
            Log::error("Evolution connection error: " . $ex->getMessage());
            throw $ex;
        }

        if ($response->failed()) {
            Log::error("Evolution API error {$response->status()}: " . $response->body());
            return;
        }

        $rows = [];
        foreach ((array) $response->json() as $contact) {
            // Mapeamento baseado no seu dump da v2.3
            $jid = $contact['remoteJid'] ?? $contact['id'] ?? null;

            if (!is_string($jid) || $jid === '' || str_contains($jid, '@g.us') || isset($rows[$jid])) continue;

            $rows[$jid] = [
                'lid' => $jid,
                'name' => mb_substr((string) ($contact['pushName'] ?? $contact['name'] ?? 'Sem Nome'), 0, 250),
                'contact' => explode('@', $jid)[0],
                'profile_url' => $contact['profilePicUrl'] ?? null,
            ];
        }

        $user = User::find($this->userId);
        $blocks = array_chunk(array_values($rows), (int) config('sync.contacts_chunk', 300));

        if (!$blocks) {
            $user?->notify(new SyncCompleted(0));

            return;
        }

        $run = (string) Str::uuid();
        // No plan limit here: the synchronisation always brings in every contact WhatsApp has
        Cache::put(SyncContactsChunkJob::key($run), ['pending' => count($blocks), 'saved' => 0, 'skipped' => 0, 'failed' => 0, 'user' => $this->userId], now()->addHours(12));

        foreach ($blocks as $block) {
            SyncContactsChunkJob::dispatch($run, $this->userId, $block)->onQueue('default');
        }
    }
}
