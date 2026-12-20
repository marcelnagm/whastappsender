<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('portal_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->boolean('enabled')->default(false);
            $t->string('title', 120)->nullable();
            $t->text('welcome')->nullable();
            $t->unsignedSmallInteger('link_days')->default(30);
            $t->boolean('allow_tickets')->default(true);
            $t->timestamps();
        });
        Schema::create('portal_links', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('contact_id')->index();
            $t->string('token_hash', 64)->unique();   // the link itself is never stored
            $t->timestamp('expires_at');
            $t->timestamp('last_used_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_links');
        Schema::dropIfExists('portal_settings');
    }
};
