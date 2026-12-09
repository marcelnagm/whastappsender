<?php

namespace App\Jobs;

use App\Models\Contact;
use App\Models\User;
use App\Notifications\SyncCompleted;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** One block of a contact synchronisation (see SyncContactsJob). Short, idempotent, safe to retry and to run in parallel. */
class SyncContactsChunkJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 80; // below the queue's retry_after, so a slow block is never handed to a second worker
    public array $backoff = [10, 60];

    /** @param array<int, array{lid:string,name:string,contact:string,profile_url:?string}> $rows */
    public function __construct(public string $run, public int $userId, public array $rows)
    {
    }

    public static function key(string $run): string
    {
        return 'contact-sync:' . $run;
    }

    public function handle(): void
    {
        $lids = array_column($this->rows, 'lid');
        $phones = array_column($this->rows, 'contact');

        // what is already saved: by WhatsApp id, or by number (a contact typed or imported by hand has no id yet)
        $byLid = Contact::where('user_id', $this->userId)->whereIn('lid', $lids)->get(['id', 'lid', 'name', 'profile_url', 'contact'])->keyBy('lid');
        $byPhone = Contact::where('user_id', $this->userId)->whereNull('lid')->whereIn('contact', $phones)->get(['id', 'lid', 'name', 'profile_url', 'contact'])->keyBy('contact');

        $new = [];
        $updated = 0;
        $skipped = 0;
        foreach ($this->rows as $row) {
            $existing = $byLid->get($row['lid']) ?? $byPhone->get($row['contact']);

            if (!$existing) {
                $new[] = $row;
                continue;
            }

            $changes = [];
            if ($existing->lid === null) {
                $changes['lid'] = $row['lid'];
            }
            if ($row['name'] !== '' && $row['name'] !== 'Sem Nome' && $row['name'] !== $existing->name) {
                $changes['name'] = $row['name'];
            }
            if ($row['profile_url'] && $row['profile_url'] !== $existing->profile_url) {
                $changes['profile_url'] = $row['profile_url'];
            }

            if ($changes) {
                Contact::whereKey($existing->id)->update($changes + ['updated_at' => now()]);
                $updated++;
            } else {
                $skipped++; // already saved and unchanged: nothing to write
            }
        }

        $created = 0;
        if ($new) {
            $stamp = now();
            $insert = array_map(fn ($r) => ['user_id' => $this->userId, 'lid' => $r['lid'], 'name' => $r['name'], 'contact' => $r['contact'], 'profile_url' => $r['profile_url'], 'created_at' => $stamp, 'updated_at' => $stamp], $new);
            $created = Contact::insertOrIgnore($insert);
        }

        $this->finish($created + $updated, $skipped, 0);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('SyncContactsChunkJob failed: ' . $e->getMessage(), ['run' => $this->run]);
        // the run must still end (and tell the user), with this block counted as not done
        $this->finish(0, 0, count($this->rows));
    }

    private function finish(int $saved, int $skipped, int $failed): void
    {
        $final = $this->withRun(function (array &$state) use ($saved, $skipped, $failed) {
            $state['saved'] += $saved;
            $state['skipped'] += $skipped;
            $state['failed'] += $failed;
            $state['pending']--;

            return $state['pending'] <= 0 ? $state : null;
        });

        if ($final) {
            Cache::forget(self::key($this->run));
            Log::info('Contact sync finished', ['run' => $this->run] + $final);
            User::find($this->userId)?->notify(new SyncCompleted($final['saved'], $final['skipped'], $final['failed']));
        }
    }

    /** Read-modify-write of the run's shared counters, one block at a time. */
    private function withRun(callable $fn)
    {
        return Cache::lock(self::key($this->run) . ':lock', 15)->block(10, function () use ($fn) {
            $state = Cache::get(self::key($this->run));
            if (!is_array($state)) {
                return null; // the run expired or was already closed
            }
            $result = $fn($state);
            Cache::put(self::key($this->run), $state, now()->addHours(12));

            return $result;
        });
    }
}
