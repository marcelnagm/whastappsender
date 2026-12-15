<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('erp_connections', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->string('type', 20)->default('sap_b1');
            $t->string('base_url', 255);
            $t->string('company_db', 80);
            $t->string('username', 80);
            $t->text('password');
            $t->boolean('push_orders')->default(true);
            $t->string('status', 20)->default('connected'); // connected | error
            $t->text('last_error')->nullable();
            $t->timestamp('last_sync_at')->nullable();
            $t->json('last_result')->nullable();
            $t->timestamps();
        });
        Schema::table('products', function (Blueprint $t) {
            $t->decimal('stock', 14, 2)->nullable();
        });
        Schema::table('contacts', function (Blueprint $t) {
            $t->string('erp_code', 40)->nullable()->index();
        });
        Schema::table('deals', function (Blueprint $t) {
            $t->string('erp_order_ref', 40)->nullable();
            $t->text('erp_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('deals', fn (Blueprint $t) => $t->dropColumn(['erp_order_ref', 'erp_error']));
        Schema::table('contacts', fn (Blueprint $t) => $t->dropColumn('erp_code'));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('stock'));
        Schema::dropIfExists('erp_connections');
    }
};
