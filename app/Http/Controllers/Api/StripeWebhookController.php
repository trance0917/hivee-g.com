<?php

namespace App\Http\Controllers\Api;

use App\Services\StripeCheckout;
use Illuminate\Http\Request;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;

final class StripeWebhookController
{
    // 新規販売の停止後も、決済済み注文の確定通知は受信できるようにする。
    public function __invoke(Request $request, StripeCheckout $checkout)
    {
        $secret = config('shop.stripe.webhook');
        abort_unless(filled($secret), 503);
        try {
            $event = Webhook::constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'), $secret);
        } catch (SignatureVerificationException|\UnexpectedValueException) {
            return response('Invalid event', 400);
        }
        if (in_array($event->type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.expired'], true)) {
            $session = $event->data->object->toArray();
            if (isset($session['metadata']['hivee_order'])) {
                $checkout->reconcile($session);
            }
        }

        return response()->noContent();
    }
}
