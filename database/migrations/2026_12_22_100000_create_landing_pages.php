<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('landing_pages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('slug', 60)->unique();
            $t->string('name', 120);
            $t->string('headline', 160);
            $t->string('subheadline', 300)->nullable();
            $t->text('body')->nullable();
            $t->string('image_url', 500)->nullable();
            $t->string('accent_color', 9)->nullable();
            $t->unsignedBigInteger('contact_form_id');
            $t->boolean('active')->default(true);
            $t->unsignedInteger('views_count')->default(0);
            $t->timestamps();
        });
        Schema::create('landing_visits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('landing_page_id')->index();
            $t->string('visitor', 40); // daily hash of ip + browser: no IP is stored
            $t->string('utm_source', 80)->nullable();
            $t->string('utm_medium', 80)->nullable();
            $t->string('utm_campaign', 80)->nullable();
            $t->string('referrer_host', 120)->nullable();
            $t->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('landing_visits');
        Schema::dropIfExists('landing_pages');
    }
};
