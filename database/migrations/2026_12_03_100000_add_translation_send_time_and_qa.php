<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('copilot_settings', function (Blueprint $t) {
            $t->string('agent_language', 12)->nullable();     // language the team reads (translations go to it); null = the account language
            $t->boolean('smart_timing')->default(false);      // the follow-up agent waits for the hours when the customer usually writes
        });

        Schema::create('message_translations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('message_id');
            $t->string('lang', 12);
            $t->string('source_lang', 12)->nullable();
            $t->text('text');
            $t->timestamps();
            $t->unique(['message_id', 'lang']);
        });

        Schema::create('chat_qa', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('chat_id')->unique();
            $t->unsignedBigInteger('agent_id')->nullable()->index();
            $t->decimal('score', 3, 1);
            $t->unsignedTinyInteger('courtesy');
            $t->unsignedTinyInteger('clarity');
            $t->unsignedTinyInteger('resolution');
            $t->text('summary')->nullable();
            $t->json('issues')->nullable();
            $t->unsignedBigInteger('last_message_id')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_qa');
        Schema::dropIfExists('message_translations');
        Schema::table('copilot_settings', function (Blueprint $t) {
            $t->dropColumn(['agent_language', 'smart_timing']);
        });
    }
};
