<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ab_tests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->json('audience')->nullable();
            $t->json('variants'); // campaign_item ids
            $t->unsignedTinyInteger('sample_pct')->default(20);
            $t->string('metric', 12)->default('reply'); // delivered | read | reply | conversion
            $t->unsignedSmallInteger('window_hours')->default(24);
            $t->boolean('auto_send_winner')->default(false);
            $t->string('status', 12)->default('draft'); // draft | running | completed | cancelled
            $t->timestamp('started_at')->nullable();
            $t->unsignedBigInteger('winner_item_id')->nullable();
            $t->unsignedBigInteger('rest_item_id')->nullable();
            $t->unsignedInteger('rest_count')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('ab_assignments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('ab_test_id')->index();
            $t->unsignedBigInteger('contact_id');
            $t->unsignedBigInteger('item_id');
            $t->unique(['ab_test_id', 'contact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ab_assignments');
        Schema::dropIfExists('ab_tests');
    }
};
