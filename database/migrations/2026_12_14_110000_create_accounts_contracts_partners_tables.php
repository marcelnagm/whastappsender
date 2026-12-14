<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->unsignedBigInteger('parent_id')->nullable()->index());
        Schema::table('contacts', fn (Blueprint $t) => $t->string('buying_role', 20)->nullable());

        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('deal_id')->nullable()->index();
            $t->unsignedBigInteger('contact_id')->nullable();
            $t->unsignedInteger('number');
            $t->string('token', 40)->unique();
            $t->string('title', 200);
            $t->longText('body');
            $t->decimal('total', 14, 2)->default(0);
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->unsignedSmallInteger('term_months')->default(12);
            $t->boolean('auto_renew')->default(false);
            $t->decimal('adjustment_pct', 5, 2)->default(0);   // applied to the total at each renewal
            $t->unsignedSmallInteger('notice_days')->default(30);
            $t->string('status', 12)->default('draft');        // draft | sent | signed | declined | expired | cancelled
            $t->timestamp('sent_at')->nullable();
            $t->string('signed_name', 120)->nullable();
            $t->string('signed_ip', 45)->nullable();
            $t->string('signed_hash', 64)->nullable();         // sha256 of the text the customer saw
            $t->timestamp('signed_at')->nullable();
            $t->timestamp('notified_at')->nullable();
            $t->unsignedSmallInteger('renewals')->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'number']);
        });

        Schema::create('custom_objects', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('key', 40);
            $t->string('name', 80);
            $t->json('fields');                                // [{key,label,type,required,options}]
            $t->timestamps();
            $t->unique(['user_id', 'key']);
        });
        Schema::create('custom_records', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('object_id')->index();
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('title', 200);
            $t->json('data');
            $t->timestamps();
        });
        Schema::create('field_permissions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('entity', 60);                          // contact | custom:<key>
            $t->string('field', 60);
            $t->json('hidden_for');                            // team roles that must not see it
            $t->timestamps();
            $t->unique(['user_id', 'entity', 'field']);
        });

        Schema::create('calendar_feeds', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->string('token', 40)->unique();
            $t->timestamps();
        });

        Schema::create('partners', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('name', 120);
            $t->string('email', 160)->nullable();
            $t->string('api_key', 64)->unique();
            $t->decimal('commission_pct', 5, 2)->default(10);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('partner_registrations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('partner_id')->index();
            $t->string('name', 120);
            $t->string('phone', 30);
            $t->string('company', 120)->nullable();
            $t->text('notes')->nullable();
            $t->string('status', 12)->default('pending');      // pending | approved | rejected | conflict
            $t->unsignedBigInteger('deal_id')->nullable();
            $t->timestamp('protected_until')->nullable();
            $t->timestamps();
        });
        Schema::table('deals', fn (Blueprint $t) => $t->unsignedBigInteger('partner_id')->nullable()->index());
        Schema::create('commission_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->decimal('seller_pct', 5, 2)->default(0);       // commission of the seller (deal owner) on won deals
            $t->timestamps();
        });
        Schema::create('commissions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('deal_id')->index();
            $t->unsignedBigInteger('partner_id')->nullable()->index();
            $t->unsignedBigInteger('seller_id')->nullable()->index();
            $t->decimal('base', 14, 2);
            $t->decimal('pct', 5, 2);
            $t->decimal('amount', 14, 2);
            $t->string('status', 10)->default('pending');      // pending | paid | cancelled
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::table('deals', fn (Blueprint $t) => $t->dropColumn('partner_id'));
        Schema::table('contacts', fn (Blueprint $t) => $t->dropColumn('buying_role'));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('parent_id'));
        foreach (['commissions', 'commission_settings', 'partner_registrations', 'partners', 'calendar_feeds', 'field_permissions', 'custom_records', 'custom_objects', 'contracts'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
