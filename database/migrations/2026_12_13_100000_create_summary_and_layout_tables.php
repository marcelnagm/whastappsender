<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // What the owner wants to be told without opening the system: a daily summary and alerts when something slips
        Schema::create('owner_notification_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->boolean('daily_enabled')->default(false);
            $t->unsignedTinyInteger('daily_hour')->default(8);
            $t->boolean('daily_email')->default(true);
            $t->boolean('daily_whatsapp')->default(false);
            $t->string('whatsapp_to', 30)->nullable();
            $t->date('daily_last_on')->nullable();
            $t->text('daily_last_error')->nullable();
            $t->boolean('alerts_enabled')->default(false);
            $t->boolean('alerts_email')->default(false);
            $t->unsignedSmallInteger('alert_cold_over')->default(10);
            $t->json('alert_state')->nullable();
            $t->timestamps();
        });
        // Which dashboard blocks a person sees and in which order (per signed-in person, not per account)
        Schema::create('dashboard_prefs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->json('hidden')->nullable();
            $t->json('sections')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_prefs');
        Schema::dropIfExists('owner_notification_settings');
    }
};
