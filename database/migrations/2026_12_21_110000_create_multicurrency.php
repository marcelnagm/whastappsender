<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('currency_settings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('base', 3)->default('BRL');
            $t->timestamps();
        });
        Schema::create('exchange_rates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('currency', 3);
            $t->decimal('rate', 18, 8); // units of the base currency for 1 unit of this currency
            $t->date('effective_on');
            $t->timestamps();
            $t->unique(['user_id', 'currency', 'effective_on']);
        });
        Schema::table('deals', function (Blueprint $t) {
            $t->string('currency', 3)->nullable();
            $t->decimal('original_value', 14, 2)->nullable();
            $t->decimal('fx_rate', 18, 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('deals', fn (Blueprint $t) => $t->dropColumn(['currency', 'original_value', 'fx_rate']));
        Schema::dropIfExists('exchange_rates');
        Schema::dropIfExists('currency_settings');
    }
};
