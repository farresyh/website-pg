<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-151 decisions 12–14: server-side purchase for owned brands.
 *
 * - `tracking_credentials`: each owned brand's vendor API secrets
 *   (encrypted casts on the model), edited under /middleware.
 * - `tracking_contexts`: the attribution context the checkout browser sent
 *   (vendor cookie IDs, page path) plus the request's IP and user agent,
 *   one row per order or membership attempt, pruned after 30 days.
 * - `tracking_deliveries`: one row per (subject, vendor, event). The unique
 *   key makes a replayed webhook, a reconcile sweep or a retried listener a
 *   no-op (the ADR-084 reseller-webhook pattern).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tracking_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('affiliate_id')->unique()->constrained('affiliates')->cascadeOnDelete();
            $table->text('ga4_api_secret')->nullable();
            $table->text('meta_capi_token')->nullable();
            $table->text('tiktok_events_token')->nullable();
            $table->timestamps();
        });

        Schema::create('tracking_contexts', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id');
            $table->string('ga_client_id', 64)->nullable();
            $table->string('ga_session_id', 32)->nullable();
            $table->string('fbp', 255)->nullable();
            $table->string('fbc', 255)->nullable();
            $table->string('ttp', 255)->nullable();
            $table->string('ttclid', 255)->nullable();
            $table->string('page_path', 512)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('created_at')->nullable()->index();
            $table->unique(['subject_type', 'subject_id']);
        });

        Schema::create('tracking_deliveries', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id');
            $table->foreignId('affiliate_id')->constrained('affiliates')->cascadeOnDelete();
            $table->string('vendor', 20);
            $table->string('event', 30);
            $table->string('status', 20);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['subject_type', 'subject_id', 'vendor', 'event'], 'tracking_deliveries_subject_vendor_event_unique');
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tracking_deliveries');
        Schema::dropIfExists('tracking_contexts');
        Schema::dropIfExists('tracking_credentials');
    }
};
