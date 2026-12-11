<?php

declare(strict_types=1);

namespace Misaf\VendraReseller\Listeners;

use Misaf\VendraReseller\Notifications\StoresSuspendedNotification;
use Misaf\VendraReseller\Support\ResellerStoreSuspender;
use Misaf\VendraSubscription\Contracts\SubscriptionSubscriber;
use Misaf\VendraSubscription\Events\SubscriptionCancelled;
use Misaf\VendraSubscription\Events\SubscriptionGraceExpired;
use Misaf\VendraSubscription\Models\Subscription;

final readonly class SuspendSubscriberStores
{
    public function __construct(private ResellerStoreSuspender $storeSuspender) {}

    public function handle(SubscriptionCancelled|SubscriptionGraceExpired $event): void
    {
        $subscriber = $event->subscription->subscriber;

        // Cancelling a pending plan change must not suspend stores the current plan still pays for.
        if (! $subscriber instanceof SubscriptionSubscriber || $subscriber->activeSubscription() instanceof Subscription) {
            return;
        }

        $count = $this->storeSuspender->suspendActiveUnits($subscriber);

        if ($count > 0) {
            $subscriber->notifyContact(new StoresSuspendedNotification($count));
        }
    }
}
