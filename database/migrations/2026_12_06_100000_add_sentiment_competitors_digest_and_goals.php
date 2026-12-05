<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('copilot_settings', function (Blueprint $t) {
            $t->boolean('sentiment_alerts')->default(false);   // daily sentiment reading of active chats, warns when a customer gets worse
            $t->text('competitors')->nullable();               // competitor names, one per line or comma separated
            $t->string('digest_frequency', 10)->nullable();    // daily | weekly | null (off)
        });

        Schema::create('chat_sentiments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('chat_id')->unique();
            $t->tinyInteger('score');                          // -2 very negative .. +2 very positive
            $t->tinyInteger('previous_score')->nullable();
            $t->string('trend', 8)->default('flat');           // up | down | flat
            $t->string('summary', 300)->nullable();
            $t->unsignedBigInteger('last_message_id')->nullable();
            $t->timestamp('alerted_at')->nullable();
            $t->timestamps();
        });

        Schema::create('competitor_mentions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('chat_id')->index();
            $t->unsignedBigInteger('message_id');
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->string('competitor', 80);
            $t->string('snippet', 200)->nullable();
            $t->timestamps();
            $t->unique(['message_id', 'competitor']);
        });

        Schema::create('digests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('period', 10);
            $t->json('data');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digests');
        Schema::dropIfExists('competitor_mentions');
        Schema::dropIfExists('chat_sentiments');
        Schema::table('copilot_settings', function (Blueprint $t) {
            $t->dropColumn(['sentiment_alerts', 'competitors', 'digest_frequency']);
        });
    }
};
