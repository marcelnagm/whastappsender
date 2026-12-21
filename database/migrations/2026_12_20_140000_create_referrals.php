<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('referral_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->boolean('enabled')->default(false);
            $t->string('title', 120)->nullable();
            $t->text('terms')->nullable();
            $t->string('reward_type', 8)->default('fixed');   // fixed | percent | text
            $t->decimal('reward_value', 12, 2)->default(0);
            $t->string('reward_text', 200)->nullable();
            $t->timestamps();
        });
        Schema::create('referral_codes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('contact_id')->index();
            $t->string('code', 16)->unique();
            $t->timestamps();
        });
        Schema::create('referrals', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('referrer_contact_id')->index();
            $t->unsignedBigInteger('referred_contact_id')->unique();
            $t->unsignedBigInteger('deal_id')->nullable();
            $t->string('status', 10)->default('new');         // new | qualified | rewarded | rejected
            $t->decimal('reward_amount', 12, 2)->nullable();
            $t->string('reward_text', 200)->nullable();
            $t->timestamp('qualified_at')->nullable();
            $t->timestamp('rewarded_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referrals');
        Schema::dropIfExists('referral_codes');
        Schema::dropIfExists('referral_settings');
    }
};
