<?php

namespace App\Jobs;

use App\Jobs\Concerns\RetriesCustomerEmail;
use App\Models\MessageSubscription;
use App\Services\Mail\TransactionalMailer;
use App\Services\Region\Region;
use App\Support\BrandIdentity;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * ADR-141 decision 26: one "Night Market is open" email. Claims the week
 * on the subscription row first (an atomic update), so a rerun of the Friday
 * command, or a duplicate job, never sends a second copy; a failed send
 * releases the claim and the queue retries, then alerts
 * (`RetriesCustomerEmail`). Known ceiling, as the
 * membership reminder: a send the mail API took but whose response timed out is
 * retried once more.
 */
final class SendNightMarketOpenEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesCustomerEmail, SerializesModels;

    public function __construct(public readonly int $subscriptionId, public readonly string $week) {}

    public function handle(TransactionalMailer $mailer): void
    {
        $claimed = MessageSubscription::query()
            ->whereKey($this->subscriptionId)
            ->where('purpose', MessageSubscription::PURPOSE_NIGHT_MARKET)
            ->where('channel', MessageSubscription::CHANNEL_EMAIL)
            ->whereNull('opted_out_at')
            ->where(fn ($q) => $q->whereNull('last_sent_week')->orWhereDate('last_sent_week', '!=', $this->week))
            ->update(['last_sent_week' => $this->week]);

        if ($claimed === 0) {
            return;
        }

        $subscription = MessageSubscription::query()->with('affiliate')->findOrFail($this->subscriptionId);
        $branding = $mailer->brandingFor($subscription->affiliate);

        try {
            $mailer->sendView(
                $subscription->address,
                "Night Market is open on {$branding['storeName']}",
                'emails.night-market-open',
                [
                    'openUrl' => $branding['links'] ? BrandIdentity::pageUrlAt($branding['storeUrl'], Region::MY, BrandIdentity::NIGHT_MARKET) : null,
                    'unsubscribeUrl' => URL::signedRoute('night-market.unsubscribe', ['alert' => $subscription->id]),
                    ...$branding,
                ],
                $branding['storeName'],
            );
        } catch (Throwable $e) {
            $subscription->update(['last_sent_week' => null]);

            throw $e;
        }
    }
}
