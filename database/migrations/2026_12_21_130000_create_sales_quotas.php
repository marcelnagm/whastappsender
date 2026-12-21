<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sales_quotas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('member_id')->default(0); // 0 = the whole team
            $t->string('period', 8); // 2026-12 or 2026-Q4
            $t->decimal('target', 14, 2);
            $t->timestamps();
            $t->unique(['user_id', 'member_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_quotas');
    }
};
