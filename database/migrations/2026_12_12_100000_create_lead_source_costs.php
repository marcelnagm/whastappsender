<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // What the account spent to get leads from a source in a month (ads, events, commissions...). Optional: without it the report shows revenue only.
        Schema::create('lead_source_costs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('source', 60);
            $t->string('month', 7); // YYYY-MM
            $t->decimal('amount', 12, 2)->default(0);
            $t->timestamps();
            $t->unique(['user_id', 'source', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_source_costs');
    }
};
