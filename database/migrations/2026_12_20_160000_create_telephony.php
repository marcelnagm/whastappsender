<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('telephony_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->boolean('enabled')->default(false);
            $t->string('webhook_token', 64);
            $t->string('dial_template', 200)->default('tel:{phone}');   // {phone} = digits with country code
            $t->boolean('create_contacts')->default(true);             // unknown inbound callers become contacts
            $t->boolean('task_on_missed')->default(true);              // missed inbound call = "call back" task
            $t->timestamps();
        });
        Schema::create('phone_calls', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->string('direction', 3);                                 // in | out
            $t->string('status', 10);                                   // answered | missed | busy | failed
            $t->string('number', 30);                                   // the other party
            $t->unsignedInteger('duration_sec')->default(0);
            $t->timestamp('started_at')->nullable()->index();
            $t->string('recording_url', 500)->nullable();
            $t->string('provider_id', 80)->nullable();
            $t->string('source', 10)->default('webhook');               // webhook | manual
            $t->string('notes', 500)->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'provider_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_calls');
        Schema::dropIfExists('telephony_settings');
    }
};
