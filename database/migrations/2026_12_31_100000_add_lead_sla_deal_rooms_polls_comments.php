<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('lead_sla_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->boolean('enabled')->default(false);
            $t->unsignedSmallInteger('hours')->default(4);
            $t->timestamps();
        });
        Schema::table('deals', fn (Blueprint $t) => $t->dateTime('sla_alerted_at')->nullable());
        Schema::create('deal_rooms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('deal_id')->unique();
            $t->string('token', 40)->unique();
            $t->text('message')->nullable();
            $t->json('steps');
            $t->json('links')->nullable();
            $t->boolean('active')->default(true);
            $t->unsignedInteger('views')->default(0);
            $t->dateTime('last_viewed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('meeting_polls', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('token', 40)->unique();
            $t->string('title', 160);
            $t->json('options');
            $t->dateTime('chosen')->nullable();
            $t->timestamps();
        });
        Schema::create('poll_votes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('poll_id')->index();
            $t->string('name', 120);
            $t->json('choices');
            $t->unique(['poll_id', 'name']);
            $t->timestamps();
        });
        Schema::create('deal_comments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('deal_id')->index();
            $t->unsignedBigInteger('author_id');
            $t->text('body');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['deal_comments', 'poll_votes', 'meeting_polls', 'deal_rooms', 'lead_sla_settings'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('deals', fn (Blueprint $t) => $t->dropColumn('sla_alerted_at'));
    }
};
