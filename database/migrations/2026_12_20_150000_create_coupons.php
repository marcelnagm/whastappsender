<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('code', 32);
            $t->string('description', 160)->nullable();
            $t->string('type', 8)->default('percent');       // percent | fixed
            $t->decimal('value', 12, 2);
            $t->decimal('min_total', 12, 2)->default(0);
            $t->unsignedInteger('max_uses')->nullable();
            $t->unsignedInteger('used_count')->default(0);
            $t->unsignedSmallInteger('per_contact')->default(1);
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['user_id', 'code']);
        });
        Schema::create('coupon_redemptions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('coupon_id')->index();
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->unsignedBigInteger('deal_id')->nullable();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->decimal('amount', 12, 2);
            $t->timestamp('created_at')->nullable();
        });
        Schema::table('orders', function (Blueprint $t) {
            $t->string('coupon_code', 32)->nullable();
            $t->decimal('discount', 12, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['coupon_code', 'discount']));
        Schema::dropIfExists('coupon_redemptions');
        Schema::dropIfExists('coupons');
    }
};
