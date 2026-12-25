<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('crm_suggestions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('chat_id')->index();
            $t->unsignedBigInteger('contact_id')->nullable();
            $t->unsignedBigInteger('deal_id')->nullable();
            $t->json('items');
            $t->string('status', 10)->default('pending'); // pending | applied | rejected
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
        });
        Schema::create('help_centers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->string('slug', 60)->unique();
            $t->boolean('enabled')->default(false);
            $t->string('title', 120);
            $t->string('intro', 500)->nullable();
            $t->timestamps();
        });
        Schema::table('kb_articles', function (Blueprint $t) {
            $t->boolean('public')->default(false);
            $t->unsignedInteger('views')->default(0);
            $t->unsignedBigInteger('ticket_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('kb_articles', fn (Blueprint $t) => $t->dropColumn(['public', 'views', 'ticket_id']));
        Schema::dropIfExists('help_centers');
        Schema::dropIfExists('crm_suggestions');
    }
};
