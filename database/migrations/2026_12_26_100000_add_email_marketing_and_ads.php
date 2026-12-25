<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('email_campaigns', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('instance_id');
            $t->string('name', 120);
            $t->string('subject', 180);
            $t->text('body');
            $t->json('filters')->nullable();
            $t->json('links')->nullable();
            $t->string('status', 10)->default('draft'); // draft | sending | sent | canceled
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });
        Schema::create('email_recipients', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('campaign_id')->index();
            $t->unsignedBigInteger('contact_id')->index();
            $t->string('email', 190);
            $t->string('token', 40)->unique();
            $t->string('status', 10)->default('pending'); // pending | sending | sent | failed | skipped
            $t->string('error', 300)->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->timestamp('clicked_at')->nullable();
            $t->timestamp('unsubscribed_at')->nullable();
        });
        Schema::create('ad_connections', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->string('key', 48)->unique();
            $t->string('meta_verify_token', 48);
            $t->string('google_key', 48);
            $t->text('meta_app_secret')->nullable();
            $t->text('meta_page_token')->nullable();
            $t->string('meta_pixel_id', 40)->nullable();
            $t->text('meta_capi_token')->nullable();
            $t->boolean('grant_consent')->default(false);
            $t->boolean('send_conversions')->default(false);
            $t->timestamps();
        });
        Schema::create('ad_leads', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('provider', 10); // meta | google
            $t->string('external_id', 190);
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->unsignedBigInteger('deal_id')->nullable()->index();
            $t->string('click_id', 255)->nullable();
            $t->string('form_id', 60)->nullable();
            $t->boolean('test')->default(false);
            $t->string('conversion_status', 10)->nullable(); // sent | failed
            $t->string('conversion_error', 300)->nullable();
            $t->unsignedTinyInteger('conversion_attempts')->default(0);
            $t->timestamp('conversion_sent_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'provider', 'external_id']);
        });
    }

    public function down(): void
    {
        foreach (['ad_leads', 'ad_connections', 'email_recipients', 'email_campaigns'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
