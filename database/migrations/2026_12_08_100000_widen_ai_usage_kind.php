<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    // "kind" was 12 characters: names such as copilot_followup or copilot_sentiment did not fit, so MySQL refused the row and the usage log (best effort) silently lost it
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE ai_usage MODIFY kind VARCHAR(40) NOT NULL');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE ai_usage MODIFY kind VARCHAR(12) NOT NULL');
        }
    }
};
