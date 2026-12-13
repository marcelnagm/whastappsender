<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Viber, VK, WeChat, MAX and RCS accounts are instances too (channel = viber|vk|wechat|max|rcs); one generic set of credential columns. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('instances', function (Blueprint $table) {
            $table->text('ext_token')->nullable();       // encrypted by the model (bot token / app secret / API key)
            $table->string('ext_secret', 80)->nullable(); // webhook secret we generate
            $table->string('ext_id', 120)->nullable();    // account id (bot / group / appid / sender)
            $table->string('ext_username', 120)->nullable();
            $table->text('ext_extra')->nullable();        // json (encrypted): confirmation code, base url ...
        });
    }

    public function down(): void
    {
        Schema::table('instances', function (Blueprint $table) {
            $table->dropColumn(['ext_token', 'ext_secret', 'ext_id', 'ext_username', 'ext_extra']);
        });
    }
};
