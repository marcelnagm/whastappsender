<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('web_trackers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->string('key', 40)->unique();
            $t->boolean('enabled')->default(false);
            $t->string('domain', 160)->nullable();
            $t->timestamps();
        });
        Schema::create('web_visitors', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('uid', 40);
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->unsignedInteger('pageviews')->default(0);
            $t->unsignedInteger('visits')->default(0);
            $t->timestamp('first_seen_at')->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->unique(['user_id', 'uid']);
        });
        Schema::create('web_views', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('visitor_id')->index();
            $t->string('url', 500);
            $t->string('title', 200)->nullable();
            $t->string('referrer', 500)->nullable();
            $t->timestamp('created_at')->nullable()->index();
        });
        Schema::create('social_posts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('instance_id');
            $t->text('text');
            $t->string('image_url', 800)->nullable();
            $t->string('link', 800)->nullable();
            $t->timestamp('scheduled_at')->nullable();
            $t->string('status', 12)->default('scheduled'); // scheduled | publishing | published | failed | canceled
            $t->string('external_id', 100)->nullable();
            $t->string('error', 300)->nullable();
            $t->unsignedInteger('likes')->nullable();
            $t->unsignedInteger('comments')->nullable();
            $t->timestamp('metrics_at')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        Schema::table('companies', function (Blueprint $t) {
            $t->string('tax_id', 20)->nullable();
            $t->string('address', 255)->nullable();
            $t->string('city', 120)->nullable();
        });
        Schema::create('ai_visibility_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->string('brand', 80);
            $t->json('competitors')->nullable();
            $t->json('questions');
            $t->boolean('weekly')->default(false);
            $t->boolean('run_requested')->default(false);
            $t->timestamp('last_run_at')->nullable();
            $t->timestamps();
        });
        Schema::create('ai_visibility_checks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('question', 300);
            $t->string('provider', 30);
            $t->string('model', 120)->nullable();
            $t->boolean('mentioned')->default(false);
            $t->json('competitors')->nullable();
            $t->text('answer')->nullable();
            $t->string('error', 300)->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['ai_visibility_checks', 'ai_visibility_settings', 'social_posts', 'web_views', 'web_visitors', 'web_trackers'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['tax_id', 'address', 'city']));
    }
};
