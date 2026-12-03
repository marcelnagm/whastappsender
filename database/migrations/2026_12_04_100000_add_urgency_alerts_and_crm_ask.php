<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('copilot_settings', function (Blueprint $t) {
            $t->boolean('urgency_alerts')->default(false); // flag angry / legal / cancelling customers for a person the moment they write
        });

        Schema::create('urgency_alerts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('chat_id')->index();
            $t->unsignedBigInteger('message_id')->nullable();
            $t->unsignedTinyInteger('score');
            $t->string('level', 8);                  // medium | high
            $t->json('reasons')->nullable();
            $t->timestamp('handled_at')->nullable();
            $t->timestamps();
        });

        Schema::create('crm_questions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('asked_by')->nullable();
            $t->text('question');
            $t->json('queries')->nullable();
            $t->text('answer')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_questions');
        Schema::dropIfExists('urgency_alerts');
        Schema::table('copilot_settings', function (Blueprint $t) {
            $t->dropColumn('urgency_alerts');
        });
    }
};
