<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('field_visits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('contact_id')->index();
            $t->unsignedBigInteger('assigned_to');
            $t->dateTime('planned_at');
            $t->dateTime('checked_in_at')->nullable();
            $t->dateTime('checked_out_at')->nullable();
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lng', 10, 7)->nullable();
            $t->string('notes', 1000)->nullable();
            $t->timestamps();
        });
        Schema::create('project_templates', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('name', 120);
            $t->json('steps');
            $t->boolean('auto_on_won')->default(false);
            $t->timestamps();
        });
        Schema::create('projects', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('template_id')->nullable();
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->unsignedBigInteger('deal_id')->nullable()->index();
            $t->string('name', 190);
            $t->timestamps();
        });
        Schema::table('tasks', fn (Blueprint $t) => $t->unsignedBigInteger('project_id')->nullable()->index());
        Schema::create('events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('token', 40)->unique();
            $t->string('name', 160);
            $t->text('description')->nullable();
            $t->dateTime('starts_at');
            $t->string('location', 255)->nullable();
            $t->unsignedInteger('capacity')->nullable();
            $t->boolean('open')->default(true);
            $t->timestamps();
        });
        Schema::create('event_registrations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('event_id')->index();
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->string('name', 120);
            $t->string('email', 160);
            $t->string('phone', 30)->nullable();
            $t->dateTime('attended_at')->nullable();
            $t->timestamps();
        });
        Schema::create('surveys', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('token', 40)->unique();
            $t->string('title', 160);
            $t->json('questions');
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('survey_responses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('survey_id')->index();
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->json('answers');
            $t->timestamps();
        });
        Schema::create('shared_documents', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('name', 190);
            $t->string('path', 255);
            $t->string('mime', 100);
            $t->unsignedInteger('size');
            $t->timestamps();
        });
        Schema::create('document_links', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('document_id')->index();
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('token', 40)->unique();
            $t->unsignedInteger('views')->default(0);
            $t->dateTime('first_viewed_at')->nullable();
            $t->dateTime('last_viewed_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['document_links', 'shared_documents', 'survey_responses', 'surveys', 'event_registrations', 'events', 'projects', 'project_templates', 'field_visits'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('tasks', fn (Blueprint $t) => $t->dropColumn('project_id'));
    }
};
