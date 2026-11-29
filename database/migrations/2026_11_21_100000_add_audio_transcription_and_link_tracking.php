<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('copilot_settings', function (Blueprint $t) {
            $t->boolean('auto_transcribe')->default(false); // transcribe inbound WhatsApp voice notes on arrival
            $t->boolean('track_links')->default(false);     // replace links in messages sent by campaigns and the copilot by tracked short links
        });

        Schema::table('chat_messages', function (Blueprint $t) {
            $t->timestamp('transcript_at')->nullable();     // set when the body of an audio message is its transcription
        });

        Schema::create('tracked_links', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('code', 12)->unique();
            $t->text('url');
            $t->string('label', 120)->nullable();
            $t->unsignedBigInteger('campaign_id')->nullable()->index();
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->unsignedBigInteger('chat_id')->nullable();
            $t->unsignedInteger('clicks')->default(0);
            $t->timestamp('first_clicked_at')->nullable();
            $t->timestamp('last_clicked_at')->nullable();
            $t->timestamps();
        });

        // One row per click. Only a keyed hash of the address is kept (to count distinct visitors), never the address itself.
        Schema::create('link_clicks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('link_id')->index();
            $t->string('visitor', 64)->nullable();
            $t->string('agent', 120)->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('link_clicks');
        Schema::dropIfExists('tracked_links');
        Schema::table('chat_messages', fn (Blueprint $t) => $t->dropColumn('transcript_at'));
        Schema::table('copilot_settings', fn (Blueprint $t) => $t->dropColumn(['auto_transcribe', 'track_links']));
    }
};
