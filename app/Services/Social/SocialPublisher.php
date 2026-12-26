<?php

namespace App\Services\Social;

use App\Models\Instance;
use App\Models\SocialPost;
use App\Models\User;
use Illuminate\Support\Facades\Http;

/** Schedules posts to the connected Facebook Pages and Instagram professional accounts and reads their likes and comments. */
class SocialPublisher
{
    public function accounts(int $userId)
    {
        return Instance::where('user_id', $userId)->whereIn('channel', ['facebook', 'instagram'])->get();
    }

    public function schedule(User $owner, User $actor, array $input): SocialPost
    {
        $d = validator($input, ['instance_id' => 'required|integer', 'text' => 'required|string|max:2200', 'image_url' => 'nullable|url|starts_with:https://|max:800',
            'link' => 'nullable|url|max:800', 'scheduled_at' => 'nullable|date'])->validate();
        $account = $this->accounts($owner->id)->firstWhere('id', (int) $d['instance_id']);
        abort_unless($account, 422, __('Choose a connected Facebook Page or Instagram account.'));
        abort_if($account->channel === 'instagram' && empty($d['image_url']), 422, __('Instagram posts need an image.'));
        $at = empty($d['scheduled_at']) ? now() : \Illuminate\Support\Carbon::parse($d['scheduled_at'])->setTimezone(config('app.timezone'));

        return SocialPost::create(['user_id' => $owner->id, 'instance_id' => $account->id, 'text' => $d['text'], 'image_url' => $d['image_url'] ?? null,
            'link' => $account->channel === 'facebook' ? ($d['link'] ?? null) : null, 'scheduled_at' => $at, 'status' => 'scheduled', 'created_by' => $actor->id])->fresh();
    }

    public function cancel(SocialPost $p): void
    {
        abort_unless(SocialPost::whereKey($p->id)->where('status', 'scheduled')->update(['status' => 'canceled']), 422, __('This post can no longer be canceled.'));
    }

    public function publishDue(): int
    {
        $n = 0;
        foreach (SocialPost::where('status', 'scheduled')->where('scheduled_at', '<=', now())->orderBy('id')->limit(20)->get() as $p) {
            if (!SocialPost::whereKey($p->id)->where('status', 'scheduled')->update(['status' => 'publishing'])) {
                continue;
            }
            try {
                $id = $this->publish($p);
                $p->update(['status' => 'published', 'external_id' => $id, 'published_at' => now(), 'error' => null]);
                $n++;
            } catch (\Throwable $e) {
                $p->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }

        return $n;
    }

    /** @return array{0:Instance,1:string,2:string} account, API base, token */
    private function api(SocialPost $p): array
    {
        $a = Instance::where('user_id', $p->user_id)->findOrFail($p->instance_id);
        $net = $a->channel === 'instagram' ? 'instagram' : 'facebook';

        return [$a, config("$net.graph_url") . '/' . config("$net.api_version") . '/', (string) $a->{$net . '_token'}];
    }

    private function call(string $method, string $url, string $token, array $data): array
    {
        $http = Http::timeout(30)->withToken($token);
        $res = $method === 'post' ? $http->asForm()->post($url, $data) : $http->get($url, $data);
        if (!$res->successful()) {
            throw new \RuntimeException(str_replace($token, '***', (string) $res->json('error.message', 'HTTP ' . $res->status())));
        }

        return (array) $res->json();
    }

    private function publish(SocialPost $p): string
    {
        [$a, $base, $token] = $this->api($p);
        if ($a->channel === 'instagram') {
            $container = $this->call('post', $base . $a->instagram_id . '/media', $token, ['image_url' => $p->image_url, 'caption' => $p->text]);
            $done = $this->call('post', $base . $a->instagram_id . '/media_publish', $token, ['creation_id' => $container['id'] ?? '']);
        } elseif ($p->image_url) {
            $done = $this->call('post', $base . $a->facebook_page_id . '/photos', $token, ['url' => $p->image_url, 'caption' => trim($p->text . "\n" . $p->link)]);
            $done['id'] = $done['post_id'] ?? $done['id'] ?? '';
        } else {
            $done = $this->call('post', $base . $a->facebook_page_id . '/feed', $token, array_filter(['message' => $p->text, 'link' => $p->link]));
        }

        return (string) ($done['id'] ?? '');
    }

    /** Likes and comments of posts from the last 30 days, at most once an hour each. */
    public function refreshMetrics(int $limit = 20): void
    {
        $posts = SocialPost::where('status', 'published')->where('published_at', '>=', now()->subDays(30))
            ->where(fn ($q) => $q->whereNull('metrics_at')->orWhere('metrics_at', '<', now()->subHour()))->limit($limit)->get();
        foreach ($posts as $p) {
            try {
                [$a, $base, $token] = $this->api($p);
                if ($a->channel === 'instagram') {
                    $r = $this->call('get', $base . $p->external_id, $token, ['fields' => 'like_count,comments_count']);
                    $p->likes = $r['like_count'] ?? null;
                    $p->comments = $r['comments_count'] ?? null;
                } else {
                    $r = $this->call('get', $base . $p->external_id, $token, ['fields' => 'likes.summary(true),comments.summary(true)']);
                    $p->likes = $r['likes']['summary']['total_count'] ?? null;
                    $p->comments = $r['comments']['summary']['total_count'] ?? null;
                }
            } catch (\Throwable $e) {
                // metrics need an extra permission on some apps: try again later
            }
            $p->metrics_at = now();
            $p->save();
        }
    }
}
