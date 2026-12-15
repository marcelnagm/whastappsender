<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('calendar_connections', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('provider', 12); // google | microsoft
            $t->string('account_email', 160)->nullable();
            $t->text('access_token')->nullable();
            $t->text('refresh_token')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->boolean('sync_out')->default(true);   // CRM items become calendar events
            $t->boolean('sync_in')->default(true);    // calendar events block booking slots
            $t->boolean('video_meetings')->default(true); // bookings get a Teams / Meet link
            $t->string('status', 12)->default('connected');
            $t->text('last_error')->nullable();
            $t->timestamp('last_sync_at')->nullable();
            $t->json('last_result')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'provider']);
        });
        Schema::create('calendar_links', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('provider', 12);
            $t->string('kind', 12);          // task | booking | deal
            $t->unsignedBigInteger('ref_id');
            $t->string('external_id', 255);
            $t->string('hash', 32);
            $t->timestamps();
            $t->unique(['user_id', 'provider', 'kind', 'ref_id']);
        });
        Schema::create('calendar_busy', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('provider', 12);
            $t->string('external_id', 255);
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->timestamps();
        });
        Schema::table('bookings', function (Blueprint $t) {
            $t->string('meeting_url', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', fn (Blueprint $t) => $t->dropColumn('meeting_url'));
        Schema::dropIfExists('calendar_busy');
        Schema::dropIfExists('calendar_links');
        Schema::dropIfExists('calendar_connections');
    }
};
