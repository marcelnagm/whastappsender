<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('assignment_rules', function (Blueprint $t) {
            $t->json('match_regions')->nullable();             // values of the contact field below (states, cities, ...)
            $t->string('region_field', 40)->nullable();         // key of a contact custom field; default "state"
            $t->unsignedBigInteger('match_segment_id')->nullable();
            $t->decimal('match_min_value', 14, 2)->nullable();  // deals only
            $t->decimal('match_max_value', 14, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('assignment_rules', fn (Blueprint $t) => $t->dropColumn(['match_regions', 'region_field', 'match_segment_id', 'match_min_value', 'match_max_value']));
    }
};
