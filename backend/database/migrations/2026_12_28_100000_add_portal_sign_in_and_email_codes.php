<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-159 step 2: what a portal sign-in has proven by email, the codes themselves, and the wait after a password reset. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            // The first code accepted in this sign-in; ordering needs one.
            $table->timestamp('email_code_at')->nullable();
            // A code not spent yet; a key or webhook change spends it.
            $table->timestamp('fresh_code_at')->nullable();
        });

        Schema::table('affiliate_users', function (Blueprint $table) {
            $table->timestamp('actions_held_until')->nullable();
        });

        Schema::create('portal_email_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('personal_access_token_id')->constrained('personal_access_tokens')->cascadeOnDelete();
            $table->string('code_hash');
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_email_codes');
        Schema::table('affiliate_users', fn (Blueprint $table) => $table->dropColumn('actions_held_until'));
        Schema::table('personal_access_tokens', fn (Blueprint $table) => $table->dropColumn(['email_code_at', 'fresh_code_at']));
    }
};
