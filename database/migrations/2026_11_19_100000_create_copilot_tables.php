<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Guard-rails of the autonomous follow-up agent (one row per account)
        Schema::create('copilot_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->boolean('followup_enabled')->default(false);
            $t->boolean('require_approval')->default(true);        // a person approves every message until this is turned off
            $t->unsignedSmallInteger('max_per_day')->default(20);   // messages the agent may send per day (all chats)
            $t->unsignedSmallInteger('max_per_contact')->default(2); // follow-ups in a row without an answer from the customer
            $t->unsignedSmallInteger('min_silence_hours')->default(24);
            $t->unsignedTinyInteger('quiet_start')->default(20);    // no messages from this hour...
            $t->unsignedTinyInteger('quiet_end')->default(8);       // ...until this hour
            $t->unsignedTinyInteger('max_discount_pct')->default(0); // 0 = the agent may not mention discounts
            $t->unsignedTinyInteger('min_chance')->default(20);     // only deals with at least this chance to close
            $t->text('forbidden_words')->nullable();                // comma separated; a draft with one of them is blocked
            $t->text('instructions')->nullable();                   // extra tone/offer guidance written by the owner
            $t->timestamps();
        });

        // Every message the agent drafted: waiting for approval, sent, rejected or blocked by a guard-rail
        Schema::create('copilot_actions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('chat_id')->index();
            $t->unsignedBigInteger('deal_id')->nullable();
            $t->string('kind', 20)->default('followup');
            $t->text('body');
            $t->string('status', 12)->default('pending');           // pending | sent | rejected | blocked | expired
            $t->string('reason', 200)->nullable();
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->unsignedBigInteger('message_id')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'status']);
        });

        // Cached AI summary of a conversation and the suggested next action
        Schema::create('chat_summaries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('chat_id')->unique();
            $t->text('summary')->nullable();
            $t->string('sentiment', 10)->nullable();                // positive | neutral | negative
            $t->json('objections')->nullable();
            $t->text('next_action')->nullable();
            $t->text('suggested_reply')->nullable();
            $t->unsignedBigInteger('last_message_id')->nullable();  // the summary is stale when a newer message exists
            $t->timestamp('generated_at')->nullable();
            $t->timestamps();
        });

        Schema::table('contacts', function (Blueprint $t) {
            $t->unsignedTinyInteger('churn_risk')->nullable();      // 0-100, null = not enough history
            $t->json('churn_reasons')->nullable();
            $t->timestamp('churn_updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contacts', fn (Blueprint $t) => $t->dropColumn(['churn_risk', 'churn_reasons', 'churn_updated_at']));
        Schema::dropIfExists('chat_summaries');
        Schema::dropIfExists('copilot_actions');
        Schema::dropIfExists('copilot_settings');
    }
};
