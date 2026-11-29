<?php

namespace App\Services\Copilot;

use App\Models\Chat;
use App\Models\Contact;
use App\Services\Channels\ContactLinks;
use App\Services\Contacts\ContactDuplicates;
use Illuminate\Support\Str;

/**
 * One customer, many channels: finds Telegram / Instagram / Facebook / TikTok / e-mail contacts that are probably the same person as a
 * WhatsApp contact. Signals: same e-mail (strong), same phone number known from the chat (strong), same full name (weak: only suggested).
 * Strong matches that point to exactly ONE WhatsApp contact can be linked automatically; everything else is a suggestion a person
 * confirms. Linking uses ContactLinks, so the person then has a single timeline, score and set of deals across channels.
 */
class IdentityResolver
{
    /** @return array<int,array{channel_contact_id:int,channel_contact:string,channel:string,whatsapp_contact_id:int,whatsapp_contact:string,confidence:string,reasons:array<int,string>}> */
    public function suggestions(int $userId, int $limit = 100): array
    {
        $all = Contact::where('user_id', $userId)->whereNull('linked_contact_id')->get(['id', 'name', 'contact', 'email', 'user_id', 'linked_contact_id']);
        [$channels, $whats] = $all->partition(fn ($c) => ContactLinks::isChannelContact($c));
        if ($channels->isEmpty() || $whats->isEmpty()) {
            return [];
        }

        $byEmail = $whats->filter(fn ($c) => $c->email)->groupBy(fn ($c) => Str::lower(trim($c->email)));
        $byPhone = [];
        foreach ($whats as $w) {
            if ($k = ContactDuplicates::phoneKey($w->contact)) {
                $byPhone[$k][] = $w;
            }
        }
        $byName = $whats->filter(fn ($c) => $this->fullName($c->name))->groupBy(fn ($c) => $this->fullName($c->name));
        $phones = Chat::where('user_id', $userId)->whereIn('contact_id', $channels->pluck('id'))->whereNotNull('phone')->pluck('phone', 'contact_id');

        $out = [];
        foreach ($channels as $c) {
            $found = [];
            $email = $c->email ?: (str_starts_with((string) $c->contact, 'em:') ? substr($c->contact, 3) : null);
            if ($email && isset($byEmail[Str::lower(trim($email))])) {
                foreach ($byEmail[Str::lower(trim($email))] as $w) {
                    $found[$w->id] = ['w' => $w, 'strong' => true, 'reasons' => [__('Same e-mail address')]];
                }
            }
            if (($k = ContactDuplicates::phoneKey($phones[$c->id] ?? null)) && isset($byPhone[$k])) {
                foreach ($byPhone[$k] as $w) {
                    $found[$w->id] = ['w' => $w, 'strong' => true, 'reasons' => array_merge($found[$w->id]['reasons'] ?? [], [__('Same phone number')])];
                }
            }
            if (($n = $this->fullName($c->name)) && isset($byName[$n])) {
                foreach ($byName[$n] as $w) {
                    $found[$w->id] ??= ['w' => $w, 'strong' => false, 'reasons' => []];
                    $found[$w->id]['reasons'][] = __('Same name');
                }
            }
            foreach ($found as $f) {
                $unique = count(array_filter($found, fn ($x) => $x['strong'])) === 1;
                $out[] = ['channel_contact_id' => $c->id, 'channel_contact' => (string) ($c->name ?: $c->contact), 'channel' => ContactLinks::channelOf($c),
                    'whatsapp_contact_id' => $f['w']->id, 'whatsapp_contact' => (string) ($f['w']->name ?: $f['w']->contact),
                    'confidence' => $f['strong'] && $unique ? 'high' : 'medium', 'reasons' => $f['reasons']];
            }
        }
        usort($out, fn ($a, $b) => [$a['confidence'] === 'high' ? 0 : 1] <=> [$b['confidence'] === 'high' ? 0 : 1]);

        return array_slice($out, 0, $limit);
    }

    /** A person confirms one suggestion. */
    public function apply(int $userId, int $channelContactId, int $whatsappContactId): void
    {
        $a = Contact::where('user_id', $userId)->findOrFail($channelContactId);
        $b = Contact::where('user_id', $userId)->findOrFail($whatsappContactId);
        try {
            ContactLinks::link($a, $b);
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
    }

    /** Links every high-confidence suggestion. @return int how many */
    public function autoLink(?int $userId = null): int
    {
        $n = 0;
        $users = $userId ? [$userId] : Contact::whereNull('linked_contact_id')->distinct()->pluck('user_id')->filter()->all();
        foreach ($users as $uid) {
            foreach ($this->suggestions((int) $uid, 500) as $s) {
                if ($s['confidence'] === 'high') {
                    $this->apply((int) $uid, $s['channel_contact_id'], $s['whatsapp_contact_id']);
                    $n++;
                }
            }
        }

        return $n;
    }

    private function fullName(?string $name): ?string
    {
        $n = Str::lower(Str::ascii(trim((string) $name)));

        return count(preg_split('/\s+/', $n)) >= 2 && mb_strlen($n) >= 7 ? $n : null;
    }
}
