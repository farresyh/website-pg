<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-148 PR 1 (2026-12-01 addendum): PekanClip clipper accounts. A clipper is the third
 * `affiliate_users` owner type; its profile lives here. `email_verified_at` is on the clipper,
 * not on `affiliate_users`: partners are invite-only and never need it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clippers', function (Blueprint $table) {
            $table->id();
            $table->string('display_name', 80);
            $table->char('country', 2);
            $table->string('language', 2);
            $table->string('phone', 32);
            // App\Support\PhoneNumber's canonical form; one number, one clipper (S6).
            $table->string('phone_normalized', 15)->unique();
            $table->date('date_of_birth');
            $table->string('status', 16)->default('active');
            $table->string('status_reason')->nullable();
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('cross_border_consent_at');
            $table->timestamps();
        });

        Schema::create('clipper_terms_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clipper_id')->constrained('clippers')->restrictOnDelete();
            $table->unsignedSmallInteger('terms_version');
            $table->string('ip', 45)->nullable();
            $table->timestamp('accepted_at');
            $table->timestamps();

            $table->unique(['clipper_id', 'terms_version']);
        });

        Schema::table('platform_settings', function (Blueprint $table) {
            $table->boolean('clipper_signups_open')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('clipper_signups_open');
        });
        Schema::dropIfExists('clipper_terms_acceptances');
        Schema::dropIfExists('clippers');
    }
};
