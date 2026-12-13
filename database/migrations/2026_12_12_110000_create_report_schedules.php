<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // A report sent by e-mail on a rhythm: daily, every Monday, or the 1st of the month
        Schema::create('report_schedules', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('report', 40);
            $t->unsignedSmallInteger('days')->default(30);
            $t->string('compare', 10)->nullable();   // previous | year
            $t->string('frequency', 10);             // daily | weekly | monthly
            $t->string('format', 4)->default('pdf'); // csv | pdf
            $t->json('recipients');
            $t->boolean('active')->default(true);
            $t->timestamp('last_sent_at')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_schedules');
    }
};
