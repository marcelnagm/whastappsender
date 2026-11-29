<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // How the account's own customers pay (Pix copy-and-paste, payment link...) and the payment reminders
        Schema::create('commerce_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->text('payment_instructions')->nullable();
            $t->boolean('dunning_enabled')->default(false);
            $t->string('dunning_days', 40)->default('-2,0,3,7'); // days from the renewal date: negative = before, positive = overdue
            $t->timestamps();
        });

        Schema::create('dunning_notices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('deal_id');
            $t->date('renews_at');
            $t->smallInteger('day');                             // the offset of the step that was sent or skipped
            $t->string('status', 10)->default('sent');           // sent | skipped
            $t->unsignedBigInteger('message_id')->nullable();
            $t->timestamps();
            $t->unique(['deal_id', 'renews_at', 'day']);
        });

        Schema::create('privacy_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->unsignedSmallInteger('message_retention_months')->nullable();   // null = keep
            $t->unsignedSmallInteger('inactive_contact_months')->nullable();    // null = keep
            $t->boolean('mask_pii_for_ai')->default(false);
            $t->timestamps();
        });

        // What left the system towards an AI provider (sizes and masking, never the content)
        Schema::create('ai_disclosures', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('provider', 40)->nullable();
            $t->string('model', 80)->nullable();
            $t->unsignedInteger('chars')->default(0);
            $t->unsignedInteger('masked')->default(0);
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('coaching_reports', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->unsignedSmallInteger('period_days')->default(30);
            $t->json('metrics')->nullable();
            $t->json('tips')->nullable();
            $t->text('ai_text')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['coaching_reports', 'ai_disclosures', 'privacy_settings', 'dunning_notices', 'commerce_settings'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
