<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('bot_flows', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('name', 120);
            $t->boolean('active')->default(false);
            $t->string('trigger', 12)->default('keyword');   // keyword | first | manual
            $t->string('keywords', 300)->nullable();         // comma separated, any of them inside the message
            $t->string('start', 40)->nullable();
            $t->json('nodes');                               // id => {type, ...}
            $t->timestamps();
        });
        Schema::create('bot_flow_sessions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('chat_id')->unique();
            $t->unsignedBigInteger('flow_id')->index();
            $t->string('node', 40)->nullable();              // the question waiting for the answer
            $t->json('vars')->nullable();
            $t->string('status', 10)->default('active');     // active | done | handoff
            $t->unsignedTinyInteger('retries')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_flow_sessions');
        Schema::dropIfExists('bot_flows');
    }
};
