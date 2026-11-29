<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatMessage extends Model
{
    public const MEDIA_TYPES = ['image', 'video', 'audio', 'document', 'sticker'];

    protected $fillable = [
        'chat_id',
        'instance_id',
        'user_id',
        'message_id',
        'client_id',
        'from_me',
        'type',
        'body',
        'mimetype',
        'file_name',
        'media_path',
        'quoted_message_id',
        'quoted_preview',
        'reactions',
        'status',
        'error',
        'deleted',
        'message_timestamp',
        'transcript_at',
        'sent_by',
        'source',
        'ai_feedback', 'ai_feedback_note', 'ai_feedback_by',
    ];

    protected $casts = [
        'from_me' => 'boolean',
        'deleted' => 'boolean',
        'reactions' => 'array',
        'message_timestamp' => 'datetime',
        'transcript_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // a new message from the customer may distribute the conversation and open a deal (never breaks the recording)
        static::created(function (ChatMessage $m) {
            if (!$m->from_me) {
                \App\Services\Chat\InboundHooks::onInbound($m);
            } elseif ($m->source === 'human' && $m->chat) {
                // a team member answered from the CRM: the Typebot flow steps aside
                try {
                    app(\App\Services\Bots\TypebotBot::class)->humanReplied($m->chat);
                } catch (\Throwable $e) {
                }
            }
        });
    }

    public function chat()
    {
        return $this->belongsTo(Chat::class);
    }

    public function instance()
    {
        return $this->belongsTo(Instance::class);
    }

    public function hasMedia(): bool
    {
        return in_array($this->type, self::MEDIA_TYPES, true) && !$this->deleted;
    }

    /**
     * Shape consumed by public/assets/js/chat.js.
     *
     * @param array<string,bool> $quotedFromMe map of message_id => from_me for quoted messages
     */
    public function toApi(array $quotedFromMe = []): array
    {
        return [
            'id' => $this->id,
            'client_id' => $this->client_id,
            'message_id' => $this->message_id,
            'from_me' => $this->from_me,
            'type' => $this->type,
            'body' => $this->deleted ? null : $this->body,
            'mimetype' => $this->mimetype,
            'file_name' => $this->file_name,
            'media_url' => $this->hasMedia() ? route('chat.media', $this->id) : null,
            'quoted' => $this->quoted_message_id || $this->quoted_preview ? [
                'preview' => $this->quoted_preview,
                'from_me' => $quotedFromMe[$this->quoted_message_id] ?? null,
            ] : null,
            'reactions' => array_values(array_filter(array_values($this->reactions ?? []))),
            'status' => $this->status,
            'error' => $this->error,
            'deleted' => $this->deleted,
            'transcribed' => $this->transcript_at !== null,
            'ai' => $this->source === 'ai',
            'ai_feedback' => $this->ai_feedback,
            'ts' => optional($this->message_timestamp ?? $this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
