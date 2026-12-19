<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('receivable_accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->string('provider', 12)->default('asaas');
            $t->text('api_key');
            $t->boolean('sandbox')->default(false);
            $t->string('webhook_token', 64);
            $t->string('status', 12)->default('connected');
            $t->text('last_error')->nullable();
            $t->timestamps();
        });
        Schema::create('charges', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('token', 40)->unique();
            $t->unsignedBigInteger('order_id')->nullable()->index();
            $t->unsignedBigInteger('deal_id')->nullable()->index();
            $t->unsignedBigInteger('contact_id')->nullable()->index();
            $t->string('method', 10);              // pix | boleto | any
            $t->decimal('amount', 12, 2);
            $t->string('description', 200)->nullable();
            $t->date('due_date');
            $t->string('status', 12)->default('pending'); // pending | paid | overdue | cancelled | refunded
            $t->string('provider_id', 60)->nullable()->index();
            $t->string('invoice_url', 500)->nullable();
            $t->string('boleto_url', 500)->nullable();
            $t->string('boleto_line', 120)->nullable();
            $t->text('pix_payload')->nullable();
            $t->mediumText('pix_qr')->nullable();   // base64 PNG
            $t->timestamp('paid_at')->nullable();
            $t->json('reminders')->nullable();      // day offsets already reminded
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('charges');
        Schema::dropIfExists('receivable_accounts');
    }
};
