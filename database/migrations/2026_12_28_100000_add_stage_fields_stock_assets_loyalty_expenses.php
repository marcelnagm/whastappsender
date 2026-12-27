<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('pipeline_stages', fn (Blueprint $t) => $t->json('required_fields')->nullable());
        Schema::table('products', fn (Blueprint $t) => $t->decimal('min_stock', 14, 2)->nullable());
        Schema::create('stock_movements', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('deal_id')->nullable()->index();
            $t->decimal('qty', 14, 2);
            $t->string('reason', 160)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        Schema::create('customer_assets', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('contact_id')->index();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->string('name', 160);
            $t->string('serial', 80)->nullable();
            $t->date('purchased_on')->nullable();
            $t->date('warranty_until')->nullable();
            $t->string('notes', 500)->nullable();
            $t->timestamp('notified_at')->nullable();
            $t->timestamps();
        });
        Schema::create('loyalty_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->boolean('enabled')->default(false);
            $t->decimal('points_per_unit', 8, 4)->default(1);
            $t->string('reward', 200)->nullable();
            $t->timestamps();
        });
        Schema::create('loyalty_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('contact_id')->index();
            $t->unsignedBigInteger('deal_id')->nullable()->index();
            $t->integer('points');
            $t->string('reason', 160)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        Schema::create('expenses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('deal_id')->nullable();
            $t->string('category', 40);
            $t->decimal('amount', 12, 2);
            $t->date('spent_on');
            $t->string('note', 300)->nullable();
            $t->string('status', 10)->default('pending');
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['expenses', 'loyalty_entries', 'loyalty_settings', 'customer_assets', 'stock_movements'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('min_stock'));
        Schema::table('pipeline_stages', fn (Blueprint $t) => $t->dropColumn('required_fields'));
    }
};
