<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('work_orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('contact_id')->index();
            $t->unsignedBigInteger('asset_id')->nullable();
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->string('title', 160);
            $t->text('description')->nullable();
            $t->string('status', 12)->default('open');
            $t->dateTime('scheduled_at')->nullable();
            $t->dateTime('done_at')->nullable();
            $t->string('solution', 1000)->nullable();
            $t->decimal('price', 12, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('time_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('created_by')->index();
            $t->unsignedBigInteger('deal_id')->nullable();
            $t->unsignedBigInteger('ticket_id')->nullable();
            $t->unsignedInteger('minutes');
            $t->date('worked_on');
            $t->boolean('billable')->default(true);
            $t->string('note', 300)->nullable();
            $t->timestamps();
        });
        Schema::create('suppliers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('name', 160);
            $t->string('email', 160)->nullable();
            $t->string('phone', 40)->nullable();
            $t->timestamps();
        });
        Schema::create('purchase_orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('supplier_id');
            $t->json('items');
            $t->decimal('total', 14, 2);
            $t->string('status', 10)->default('open');
            $t->date('expected_on')->nullable();
            $t->dateTime('received_at')->nullable();
            $t->timestamps();
        });
        Schema::create('playbooks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('title', 160);
            $t->unsignedBigInteger('stage_id')->nullable();
            $t->string('competitor', 80)->nullable();
            $t->text('content');
            $t->timestamps();
        });
        Schema::create('announcements', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('created_by');
            $t->string('title', 160);
            $t->text('body');
            $t->timestamps();
        });
        Schema::create('announcement_reads', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('announcement_id')->index();
            $t->unsignedBigInteger('reader_id');
            $t->unique(['announcement_id', 'reader_id']);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['announcement_reads', 'announcements', 'playbooks', 'purchase_orders', 'suppliers', 'time_entries', 'work_orders'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
