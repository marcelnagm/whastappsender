<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Guard-rails of the autonomous follow-up agent. Safe by default: off, with human approval. */
class CopilotSetting extends Model
{
    protected $fillable = ['user_id', 'followup_enabled', 'require_approval', 'max_per_day', 'max_per_contact', 'min_silence_hours', 'quiet_start', 'quiet_end',
        'max_discount_pct', 'min_chance', 'forbidden_words', 'instructions', 'auto_transcribe', 'track_links', 'agent_language', 'smart_timing', 'urgency_alerts', 'read_proofs', 'sentiment_alerts', 'competitors', 'digest_frequency', 'track_objections', 'voice_summary'];

    protected $casts = ['followup_enabled' => 'boolean', 'require_approval' => 'boolean', 'auto_transcribe' => 'boolean', 'track_links' => 'boolean', 'smart_timing' => 'boolean', 'urgency_alerts' => 'boolean', 'read_proofs' => 'boolean', 'sentiment_alerts' => 'boolean', 'track_objections' => 'boolean', 'voice_summary' => 'boolean', 'max_per_day' => 'integer', 'max_per_contact' => 'integer',
        'min_silence_hours' => 'integer', 'quiet_start' => 'integer', 'quiet_end' => 'integer', 'max_discount_pct' => 'integer', 'min_chance' => 'integer'];

    public static function for(int $userId): self
    {
        return static::firstOrNew(['user_id' => $userId], ['followup_enabled' => false, 'require_approval' => true, 'max_per_day' => 20, 'max_per_contact' => 2,
            'min_silence_hours' => 24, 'quiet_start' => 20, 'quiet_end' => 8, 'max_discount_pct' => 0, 'min_chance' => 20]);
    }

    /** @return array<int,string> lower-case forbidden words/phrases */
    public function forbidden(): array
    {
        return array_values(array_filter(array_map(fn ($w) => mb_strtolower(trim($w)), preg_split('/[,\n]/', (string) $this->forbidden_words))));
    }

    public function isQuietHour(?\Carbon\CarbonInterface $at = null): bool
    {
        $h = (int) ($at ?? now())->format('G');
        $s = (int) $this->quiet_start;
        $e = (int) $this->quiet_end;

        return $s === $e ? false : ($s < $e ? ($h >= $s && $h < $e) : ($h >= $s || $h < $e));
    }
}
