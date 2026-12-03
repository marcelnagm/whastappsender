<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('copilot_settings', function (Blueprint $t) {
            $t->boolean('read_proofs')->default(false); // read inbound images as possible payment proofs
        });

        Schema::create('payment_proofs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('chat_id')->index();
            $t->unsignedBigInteger('message_id')->unique();
            $t->boolean('is_proof')->default(false);
            $t->decimal('amount', 12, 2)->nullable();
            $t->string('currency', 8)->nullable();
            $t->string('paid_on', 40)->nullable();      // as printed on the image
            $t->string('payer', 120)->nullable();
            $t->string('bank', 80)->nullable();
            $t->string('reference', 120)->nullable();
            $t->string('confidence', 8)->nullable();    // high | medium | low, as judged by the model
            $t->unsignedBigInteger('deal_id')->nullable()->index();
            $t->string('match', 10)->default('none');   // exact | multiple | none
            $t->string('status', 10)->default('pending'); // pending | confirmed | dismissed
            $t->timestamp('decided_at')->nullable();
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamps();
        });

        Schema::create('call_notes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->unsignedBigInteger('chat_id')->nullable();
            $t->string('title', 160);
            $t->string('source', 8);                    // audio | text
            $t->longText('transcript');
            $t->text('summary')->nullable();
            $t->json('decisions')->nullable();
            $t->json('action_items')->nullable();
            $t->unsignedSmallInteger('tasks_created')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_notes');
        Schema::dropIfExists('payment_proofs');
        Schema::table('copilot_settings', function (Blueprint $t) {
            $t->dropColumn('read_proofs');
        });
    }
};
