<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('access_profiles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('name', 60);
            $t->json('permissions');
            $t->timestamps();
            $t->unique(['user_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_profiles');
    }
};
