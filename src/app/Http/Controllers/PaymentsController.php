<?php

namespace App\Http\Controllers;

use App\Libraries\Helpers;
use Illuminate\Support\Facades\Auth;

use App\Models\User;
use App\Models\Purchase;
use App\Models\Event;
use App\Models\EventTicket;
use App\Models\EventParticipant;

use App\Http\Controllers\Controller;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;
use Stripe\PaymentIntent;
use Stripe\StripeClient;

class PaymentsController extends Controller
{
    /**
     * Checkout Page
     * @return View
     */
    public function showCheckout()
    {
        if (!Session::has(config('app.basket_name'))) {
            return Redirect::to('/');
        }
        $basket = Helpers::formatBasket(Session::get(config('app.basket_name')));
        return view('payments.checkout')
            ->withBasket($basket)
            ->withActivePaymentGateways(config('payments.available_gateways'))
            // Nothing to pay: no card step, Stripe won't take a £0 payment
            ->withFreeCheckout($basket && $basket->total <= 0)
        ;
    }

    /**
     * Review Terms and Conditions of Purchase Page
     * @return View
     */
    public function showReview($paymentGateway)
    {
        if (!$paymentGateway = $this->checkParams($paymentGateway, $basket = Session::get(config('app.basket_name')))) {
            return Redirect::back();
        }
        // The terms have to be ticked again each time the review page is shown
        Session::forget('payment_terms_accepted');
        // A free order is recorded under this token, so a double click or a
        // resend of the form finds the order it already made instead of a second one
        Session::forget('free_checkout_token');
        if ($paymentGateway === 'free') {
            Session::put('free_checkout_token', (string) Str::uuid());
        }
        $nextEventFlag = true;
        if (array_key_exists('tickets', $basket)) {
            $nextEvent = Event::where('end', '>=', \Carbon\Carbon::now())
                ->orderBy(DB::raw('ABS(DATEDIFF(events.end, NOW()))'))
                ->first();
            foreach ($basket['tickets'] as $ticketId => $quantity) {
                // Either can be missing (no upcoming event, or the ticket's event
                // is hidden from visitors), which used to crash the review page
                $ticketEventId = EventTicket::where('id', $ticketId)->value('event_id');
                if (!$nextEvent || $ticketEventId != $nextEvent->id) {
                    $nextEventFlag = false;
                }
            }
        }
        return view('payments.review')
            ->withPaymentGateway($paymentGateway)
            ->withBasket(Helpers::formatBasket($basket))
            ->withNextEventFlag($nextEventFlag)
        ;
    }

    /**
     * Payment Details Page
     * @param  $paymentGateway
     * @return View
     */
    public function showDetails($paymentGateway)
    {
        if (!$paymentGateway = $this->checkParams($paymentGateway, $basket = Session::get(config('app.basket_name')))) {
            return Redirect::back();
        }
        if ($paymentGateway === 'free') {
            return Redirect::to('/payment/review/free');
        }
        $delivery = false;
        $deliveryDetails = false;
        if (array_key_exists('shop', $basket)) {
            $delivery = true;
            if (array_key_exists('delivery', $basket)) {
                $deliveryDetails = $basket['delivery'];
            }
        }
        return view('payments.details')
            ->withPaymentGateway($paymentGateway)
            ->withBasket(Helpers::formatBasket($basket))
            ->withDelivery($delivery)
            ->withDeliveryDetails($deliveryDetails)
        ;
    }

    /**
     * Post Payment to Gateway
     * @param  Request $request
     * @return Redirect
     */
    public function postPayment(Request $request)
    {
        if (!$paymentGateway = $this->checkParams($request->gateway, $basket = Session::get(config('app.basket_name')))) {
            return Redirect::back();
        }
        // The terms tick box on the review page must be ticked before any payment
        if ($request->boolean('accept_terms')) {
            Session::put('payment_terms_accepted', true);
        }
        if (!Session::get('payment_terms_accepted')) {
            Session::flash('alert-danger', 'Please tick the box to agree to the Terms and Conditions');
            return Redirect::to('/payment/review/' . $paymentGateway);
        }
        if (array_key_exists('tickets', $basket)) {
            foreach ($basket['tickets'] as $ticketId => $quantity) {
                $ticket = EventTicket::where('id', $ticketId)->first();
                if ($soldOut = $ticket->soldOutMessage($quantity)) {
                    Session::flash('alert-danger', $soldOut);
                    return Redirect::back();
                }
            }
        }
        if ((array_key_exists('codes', $basket) && array_key_exists('referral', $basket['codes']) && !Auth::user()->isReferrable()) ||
            $basket['referral_discount'] && !Auth::user()->getAvailableReferralPurchase()
            ) {
            Session::flash('alert-danger', 'Basket has changed');
            return Redirect::to('/payment/checkout');
        }

        if ($paymentGateway === 'free') {
            return $this->processFreeCheckout();
        }

        // Check if the card details have been submitted
        if (!isset($request->card_first_name) &&
            !isset($request->card_last_name) &&
            !isset($request->stripe_token)
        ) {
            return Redirect::to('/payment/details/' . $paymentGateway);
        }

        // Stripe Post Params
        $rules = [
            'card_first_name'   => 'required',
            'card_last_name'    => 'required',
            'stripe_token'      => 'required|filled',
        ];
        $messages = [
            'card_first_name.required'      => 'Card First Name is Required',
            'card_last_name.required'       => 'Card Last Name is Required',
            'stripe_token.required'         => 'Stripe Token is Required',
            'stripe_token.filled'           => 'Stripe Token cannot be empty',
        ];
        $this->validate($request, $rules, $messages);
        // Kept in the session: the 3D Secure return checks Stripe charged this amount
        $params = [
            'amount'   => (float) Helpers::formatBasket($basket)->total,
            'currency' => config('app.currency'),
        ];
        Session::put('params', $params);
        // Tickets are issued from this copy of the basket, so changing the
        // basket in another tab during 3D Secure changes nothing
        Session::put('payment_basket', $basket);
        Session::forget('payment_intent');
        Session::save();

        // Charge the card: create the PaymentIntent and confirm it in one call
        try {
            $paymentIntent = app(StripeClient::class)->paymentIntents->create([
                'amount'               => (int) round($params['amount'] * 100),
                'currency'             => strtolower($params['currency']),
                'payment_method'       => $request->stripe_token,
                'confirm'              => true,
                'description'          => 'Purchase for ' . config('app.name'),
                'return_url'           => $this->getCallbackReturnUrl($paymentGateway),
                'metadata'             => ['user_id' => Auth::id()],
            ]);
        } catch (CardException $e) {
            // Declined: Stripe answers with an error rather than a failed PaymentIntent
            Session::flash('alert-danger', 'Payment was UNSUCCESSFUL! - Please try again. ' . $this->stripeErrorMessage($e));
            return Redirect::to('/payment/failed');
        } catch (ApiErrorException $e) {
            Session::flash('alert-danger', $this->stripeErrorMessage($e));
            return Redirect::back();
        }

        if ($paymentIntent->status === PaymentIntent::STATUS_SUCCEEDED) {
            $purchase = Purchase::create($this->stripePurchaseParams($paymentIntent, $basket));
            $this->processBasket($basket, $purchase->id);
            return Redirect::to('/payment/successful/' . $purchase->id);
        }
        if ($paymentIntent->status === PaymentIntent::STATUS_REQUIRES_ACTION &&
            ($paymentIntent->next_action->type ?? null) === 'redirect_to_url'
        ) {
            // 3D Secure: off to the bank; only this payment may complete on return
            Session::put('payment_intent', $paymentIntent->id);
            Session::save();
            return Redirect::away($paymentIntent->next_action->redirect_to_url->url);
        }

        //Failed transaction
        $message = $paymentIntent->last_payment_error->message ?? '';
        Session::flash('alert-danger', 'Payment was UNSUCCESSFUL! - Please try again. ' . $message);
        return Redirect::to('/payment/failed');
    }

    /**
     * Process Callback Payment
     * @param  Request $request
     * @return Redirect
     */
    public function processCallback(Request $request)
    {
        // A basket changed to free in another tab during 3D Secure must not turn
        // this return into a free order: the Stripe payment is what counts here
        if (!$paymentGateway = $this->checkParams($request->gate, $basket = Session::get(config('app.basket_name')), false)) {
            return Redirect::back();
        }
        if ($request->input('type') == 'cancel') {
            Session::flash('alert-danger', 'Payment was CANCELLED!');
            return Redirect::to('/payment/cancelled');
        }
        if (!Session::has('params') || !Session::has('payment_basket')) {
            Session::flash('alert-danger', 'Payment was UNSUCCESSFUL!');
            return Redirect::to('/payment/failed');
        }
        $params = Session::get('params');
        $basket = Session::get('payment_basket');
        // The same return can arrive several times at once (double click, reload,
        // or on purpose). Lock the buyer's row so only one request at a time can
        // check, confirm and record the payment; the rest then see it recorded.
        // Tickets are issued after the lock, so a ticket error can't undo the record.
        $purchase = DB::transaction(function () use ($request, $paymentGateway, $params, $basket) {
            User::whereKey(Auth::id())->lockForUpdate()->first();
            return $this->recordCallbackPayment($request, $paymentGateway, $params, $basket);
        });
        if ($purchase) {
            $this->processBasket($basket, $purchase->id);
            return Redirect::to('/payment/successful/' . $purchase->id);
        }
        //Failed transaction
        Session::flash('alert-danger', 'Payment was UNSUCCESSFUL! - Please try again.');
        return Redirect::to('/payment/failed');
    }

    /**
     * Confirm a returning payment with the gateway and record its purchase
     * @param  Request $request
     * @param  $paymentGateway
     * @param  $params
     * @param  $basket
     * @return Purchase|null
     */
    private function recordCallbackPayment(Request $request, $paymentGateway, $params, $basket)
    {
        $paymentIntentId = $request->get('payment_intent');
        if ($paymentGateway !== 'stripe' ||
            !$paymentIntentId ||
            $paymentIntentId !== Session::get('payment_intent') ||
            Purchase::where('token', $paymentIntentId)->exists()
        ) {
            return null;
        }
        try {
            $stripe = app(StripeClient::class);
            $paymentIntent = $stripe->paymentIntents->retrieve($paymentIntentId);
            // Payments started before the move off Omnipay used manual confirmation,
            // so after 3D Secure they still need confirming here
            if ($paymentIntent->status === PaymentIntent::STATUS_REQUIRES_CONFIRMATION) {
                $paymentIntent = $stripe->paymentIntents->confirm($paymentIntentId, [
                    'return_url' => $this->getCallbackReturnUrl($paymentGateway),
                ]);
            }
        } catch (ApiErrorException $e) {
            return null;
        }
        if ($paymentIntent->status !== PaymentIntent::STATUS_SUCCEEDED ||
            !$this->chargedAmountMatches($paymentIntent, $params)
        ) {
            return null;
        }
        return Purchase::create($this->stripePurchaseParams($paymentIntent, $basket));
    }

    /**
     * Record a basket that costs nothing: no payment, straight to tickets
     * @return Redirect
     */
    private function processFreeCheckout()
    {
        $token = Session::get('free_checkout_token');
        if (!$token) {
            return Redirect::to('/payment/review/free');
        }
        // Tickets are issued from this copy, like a card payment
        $basket = Session::get(config('app.basket_name'));
        // Lock the buyer's row so a double click can only make one order: the
        // second request waits here, then finds the order the first one made
        $result = DB::transaction(function () use ($token, $basket) {
            User::whereKey(Auth::id())->lockForUpdate()->first();
            if ($purchase = Purchase::where('user_id', Auth::id())->where('token', $token)->first()) {
                return $purchase;
            }
            // Checked again under the lock: the price or stock may have changed
            if (Helpers::formatBasket($basket)->total > 0) {
                return 'This order is no longer free. Please check out again.';
            }
            foreach ($basket['tickets'] as $ticketId => $quantity) {
                $ticket = EventTicket::where('id', $ticketId)->first();
                if (!$ticket) {
                    return 'Basket has changed';
                }
                if ($soldOut = $ticket->soldOutMessage($quantity)) {
                    return $soldOut;
                }
            }
            $purchase = Purchase::create([
                'user_id'        => Auth::id(),
                'type'           => 'Free',
                'transaction_id' => $token,
                'token'          => $token,
                'status'         => 'Success',
                'basket'         => $basket,
            ]);
            // Nothing was charged, so tickets and order stand or fall together
            $this->processBasket($basket, $purchase->id);
            return $purchase;
        });
        if (!$result instanceof Purchase) {
            Session::flash('alert-danger', $result);
            return Redirect::to('/payment/checkout');
        }
        // The successful page expects these, as after a card payment
        Session::put('params', ['amount' => 0, 'currency' => config('app.currency')]);
        return Redirect::to('/payment/successful/' . $result->id);
    }

    /**
     * Purchase record for a successful Stripe PaymentIntent
     * @param  PaymentIntent $paymentIntent
     * @param  array $basket
     * @return array
     */
    private function stripePurchaseParams(PaymentIntent $paymentIntent, $basket)
    {
        $charge = $paymentIntent->latest_charge;
        return [
            'user_id'        => Auth::id(),
            'type'           => 'Stripe',
            'transaction_id' => is_string($charge) ? $charge : ($charge->id ?? $paymentIntent->id),
            'token'          => $paymentIntent->id,
            'status'         => 'Success',
            'basket'         => $basket,
        ];
    }

    /**
     * Successful Payment Page
     * @param  Purchase $purchase
     * @return View
     */
    public function showSuccessful(Purchase $purchase)
    {
        if (!Session::has('params') || $purchase->user_id != Auth::id()) {
            return Redirect::to('/');
        }
        $basket = $purchase->basket;
        $type = 'tickets';
        if (array_key_exists('shop', $basket)) {
            $type = 'shop';
        }
        $basket = Helpers::formatBasket($basket, null, $purchase->referral_discount_total, true);
        Session::forget('params');
        Session::forget(config('app.basket_name'));
        Session::forget('payment_terms_accepted');
        Session::forget(['payment_basket', 'payment_intent', 'free_checkout_token']);
        return view('payments.successful')
            ->withType($type)
            ->withBasket($basket)
            ->withPurchase($purchase)
        ;
    }

    /**
     * Failed Payment Page
     * @param  Purchase $purchase
     * @return View
     */
    public function showFailed()
    {
        Session::forget('params');
        Session::forget(config('app.basket_name'));
        Session::forget('payment_terms_accepted');
        Session::forget(['payment_basket', 'payment_intent', 'free_checkout_token']);
        return view('payments.failed');
    }

    /**
     * Cancelled Payment Page
     * @param  Purchase $purchase
     * @return View
     */
    public function showCancelled()
    {
        Session::forget('params');
        Session::forget(config('app.basket_name'));
        Session::forget('payment_terms_accepted');
        Session::forget(['payment_basket', 'payment_intent', 'free_checkout_token']);
        return view('payments.cancelled');
    }

    /**
     * Process Basket for Successful Order
     * @param  $basket
     * @param  $purchaseId
     */
    private function processBasket($basket, $purchaseId)
    {
        $user = Auth::user();
        if (!array_key_exists('tickets', $basket)) {
            return;
        }
        // One Discord post per event for the whole order, naming the ticket types,
        // rather than one post per ticket
        $newTickets = EventParticipant::withoutDiscordAnnouncements(function () use ($basket, $user, $purchaseId) {
            $newTickets = [];
            foreach ($basket['tickets'] as $ticketId => $quantity) {
                $ticket = EventTicket::where('id', $ticketId)->first();
                for ($i = 1; $i <= $quantity; $i++) {
                    //Add Participant to database
                    $participant = [
                        'user_id'       => $user->id,
                        // event_id, not event->id: the event may have been hidden since the
                        // basket was filled, and the payment has already been taken by now
                        'event_id'      => $ticket->event_id,
                        'ticket_id'     => $ticket->id,
                        'purchase_id'   => $purchaseId,
                    ];
                    EventParticipant::create($participant);
                    $newTickets[$ticket->event_id][] = $ticket->name;
                }
            }
            return $newTickets;
        });
        foreach ($newTickets as $eventId => $ticketNames) {
            // withoutGlobalScopes: same reason as event_id above
            EventParticipant::announceNewTickets($user, Event::withoutGlobalScopes()->find($eventId), $ticketNames);
        }
    }

    /**
     * Check Params for the Order are correct
     *
     * A basket that costs nothing always goes through the 'free' checkout, whatever
     * gateway was asked for, so it never reaches Stripe (which won't take £0).
     * 'free' is refused for a basket that has to be paid for.
     *
     * @param  $paymentGateway
     * @param  $basket
     * @param  bool $routeFreeBaskets Send a free basket to the free checkout
     * @return string|false The gateway to use
     */
    private function checkParams($paymentGateway, $basket, $routeFreeBaskets = true)
    {
        $acceptedPaymentGateways = config('payments.available_gateways') ?: [];
        if (strtolower((string) $paymentGateway) === 'free' || ($routeFreeBaskets && in_array(strtolower((string) $paymentGateway), $acceptedPaymentGateways))) {
            $basket = Session::get(config('app.basket_name'));
            $formattedBasket = $basket ? Helpers::formatBasket($basket) : false;
            if ($formattedBasket && $formattedBasket->total <= 0) {
                return $routeFreeBaskets ? 'free' : false;
            }
            if (strtolower((string) $paymentGateway) === 'free') {
                Session::flash('alert-danger', $formattedBasket ? 'This order has to be paid for.' : 'No Basket was found. Please try again');
                return false;
            }
        }
        if (in_array(strtolower($paymentGateway), $acceptedPaymentGateways)) {
            $paymentGateway = strtolower($paymentGateway);
        } else {
            Session::flash('alert-danger', 'A Payment Gateway is required: ' . implode(" ", $acceptedPaymentGateways));
            return false;
        }
        if (!$basket = Session::get(config('app.basket_name'))) {
            Session::flash('alert-danger', 'No Basket was found. Please try again');
            return false;
        }
        if (!isset($paymentGateway)) {
            Session::flash('alert-danger', 'A Payment Gateway is required: ' . implode(" ", $acceptedPaymentGateways));
            return false;
        }

        return $paymentGateway;
    }

    /**
     * Get Callback Return Url
     * @param  $paymentGateway
     * @return String
     */
    private function getCallbackReturnUrl($paymentGateway)
    {
        return rtrim(config('app.url'), '/') . '/payment/callback?gate=' . $paymentGateway . '&type=return';
    }

    /**
     * Check Stripe charged the amount and currency this payment was started for
     * @param  PaymentIntent $paymentIntent
     * @param  array $params
     * @return Boolean
     */
    private function chargedAmountMatches($paymentIntent, $params)
    {
        return isset($paymentIntent->amount, $paymentIntent->currency) &&
            (int) $paymentIntent->amount === (int) round($params['amount'] * 100) &&
            strtolower($paymentIntent->currency) === strtolower($params['currency']);
    }

    public function applyDiscountCode(Request $request)
    {
        $rules = [
            'referral_code'     => 'filled',
        ];
        $messages = [
            'referral_code.filled'      => 'Referral Code Cannot be blank.',
        ];
        $this->validate($request, $rules, $messages);
        if (!User::isValidReferralCode($request->referral_code, Auth::user())) {
            Session::flash('alert-danger', 'Referral Code is not valid');
            return Redirect::back();
        }

        $basket = Session::get(config('app.basket_name'));
        $basket['codes']['referral'] = $request->referral_code;
        Session::put(config('app.basket_name'), $basket);

        Session::flash('alert-success', 'Referral Code applied');
        return Redirect::back();
    }

    /**
     * Stripe's own error text for the visitor. stripe-php 24 puts "[req_xxx] "
     * in front of getMessage(), which is only useful in logs.
     */
    private function stripeErrorMessage(ApiErrorException $e): string
    {
        return $e->getError()?->message ?? $e->getMessage();
    }
}
