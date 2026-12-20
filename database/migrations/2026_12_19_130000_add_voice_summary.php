<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('copilot_settings', function (Blueprint $t) {
            $t->boolean('voice_summary')->default(false); // summary + tasks from long inbound voice notes
        });
    }

    public function down(): void
    {
        Schema::table('copilot_settings', function (Blueprint $t) {
            $t->dropColumn('voice_summary');
        });
    }
};
