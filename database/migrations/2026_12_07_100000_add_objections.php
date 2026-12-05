<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('copilot_settings', function (Blueprint $t) {
            $t->boolean('track_objections')->default(false);
        });
        Schema::create('objections', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('chat_id')->index();
            $t->unsignedBigInteger('message_id');
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->string('category', 20);
            $t->string('snippet', 200)->nullable();
            $t->timestamps();
            $t->unique(['message_id', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('objections');
        Schema::table('copilot_settings', function (Blueprint $t) {
            $t->dropColumn('track_objections');
        });
    }
};
