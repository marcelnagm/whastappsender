<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('csat_settings', function (Blueprint $t) {
            $t->boolean('on_ticket')->default(false);       // ask when a ticket is solved
            $t->boolean('on_deal_won')->default(false);     // ask when a deal is won
            $t->unsignedTinyInteger('alert_at_or_below')->nullable(); // notify when the grade is this or lower
        });
        Schema::table('csat_surveys', function (Blueprint $t) {
            $t->string('source', 12)->default('close');     // close | ticket | deal
            $t->unsignedBigInteger('ref_id')->nullable();
            $t->timestamp('alerted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('csat_settings', fn (Blueprint $t) => $t->dropColumn(['on_ticket', 'on_deal_won', 'alert_at_or_below']));
        Schema::table('csat_surveys', fn (Blueprint $t) => $t->dropColumn(['source', 'ref_id', 'alerted_at']));
    }
};
