<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->text('description')->nullable();
            $t->string('image_url', 500)->nullable();
        });
        Schema::create('catalog_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->boolean('enabled')->default(false);
            $t->string('slug', 40)->unique();
            $t->string('title', 120)->default('Catalog');
            $t->text('intro')->nullable();
            $t->boolean('ask_address')->default(false);
            $t->decimal('min_order', 12, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedInteger('number');
            $t->string('token', 40)->unique();
            $t->unsignedBigInteger('deal_id')->nullable()->index();
            $t->unsignedBigInteger('proposal_id')->nullable();
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->string('status', 12)->default('new'); // new | paid | fulfilled | cancelled
            $t->decimal('total', 12, 2)->default(0);
            $t->string('customer_name', 120);
            $t->string('customer_phone', 30);
            $t->string('customer_email', 160)->nullable();
            $t->text('address')->nullable();
            $t->text('note')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
        Schema::dropIfExists('catalog_settings');
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['description', 'image_url']));
    }
};
