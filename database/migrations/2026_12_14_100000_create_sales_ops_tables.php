<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('assignment_rules', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('name', 120);
            $t->boolean('active')->default(true);
            $t->unsignedSmallInteger('priority')->default(100);
            $t->string('match_channel', 30)->nullable();   // whatsapp, telegram, sms ...
            $t->string('match_prefix', 20)->nullable();    // contact number prefix, e.g. 5592 (country + area code)
            $t->string('match_source', 60)->nullable();    // deal source / form
            $t->string('strategy', 20)->default('round_robin'); // round_robin | least_loaded
            $t->json('agents');                            // user ids
            $t->unsignedSmallInteger('fallback_hours')->nullable(); // reassign when nobody answered in this time
            $t->unsignedInteger('pointer')->default(0);
            $t->timestamps();
        });

        Schema::create('price_lists', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('name', 120);
            $t->decimal('discount_pct', 5, 2)->default(0); // on top of explicit item prices: applied to products without a row
            $t->boolean('is_default')->default(false);
            $t->timestamps();
        });
        Schema::create('price_list_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('price_list_id')->index();
            $t->unsignedBigInteger('product_id')->index();
            $t->decimal('price', 12, 2);
            $t->decimal('min_qty', 12, 2)->default(1);     // volume tier
            $t->timestamps();
            $t->unique(['price_list_id', 'product_id', 'min_qty'], 'pli_unique');
        });
        Schema::table('contacts', function (Blueprint $t) {
            $t->unsignedBigInteger('price_list_id')->nullable();
        });

        Schema::create('discount_policies', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->decimal('max_pct', 5, 2)->default(10);     // above this a proposal needs approval
            $t->timestamps();
        });
        Schema::create('discount_approvals', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();    // account owner
            $t->unsignedBigInteger('deal_id')->index();
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->decimal('discount_pct', 5, 2);
            $t->text('reason')->nullable();
            $t->string('status', 12)->default('pending');  // pending | approved | rejected
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->text('decision_note')->nullable();
            $t->timestamps();
        });

        Schema::create('tickets', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedInteger('number');
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->unsignedBigInteger('chat_id')->nullable();
            $t->unsignedBigInteger('deal_id')->nullable();
            $t->unsignedBigInteger('assigned_to')->nullable()->index();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('subject', 200);
            $t->text('description')->nullable();
            $t->string('category', 60)->nullable();
            $t->string('priority', 10)->default('normal'); // low | normal | high | urgent
            $t->string('status', 10)->default('open');     // open | pending | solved | closed
            $t->timestamp('due_at')->nullable();
            $t->timestamp('first_response_at')->nullable();
            $t->timestamp('solved_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'number']);
        });
        Schema::create('ticket_comments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('ticket_id')->index();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->text('body');
            $t->boolean('internal')->default(false);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::table('contacts', fn (Blueprint $t) => $t->dropColumn('price_list_id'));
        foreach (['ticket_comments', 'tickets', 'discount_approvals', 'discount_policies', 'price_list_items', 'price_lists', 'assignment_rules'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
