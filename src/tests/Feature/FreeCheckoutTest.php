<?php

namespace Tests\Feature;

use App\Models\EventParticipant;
use App\Models\EventTicket;
use App\Models\Purchase;
use Illuminate\Support\Facades\DB;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeApi;
use Tests\TestCase;

/**
 * A basket that costs nothing (a £0 ticket, or a referral discount covering
 * the whole price) skips the card step: Stripe won't take a £0 payment.
 * Every test fakes Stripe with no answers set, so any call to it fails.
 */
class FreeCheckoutTest extends TestCase
{
    protected FakeStripeApi $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stripe = new FakeStripeApi();
        ApiRequestor::setHttpClient($this->stripe);
    }

    protected function tearDown(): void
    {
        $this->assertSame([], $this->stripe->requests, 'A free order must never call Stripe');
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    protected function freeTicket(array $attributes = []): EventTicket
    {
        return $this->createEventWithTicket([], array_merge(['price' => 0], $attributes));
    }

    /**
     * Session after the buyer has seen the free review page and ticked the box
     */
    protected function readyToConfirm(EventTicket $ticket, int $quantity = 1, string $token = 'free-token-1'): array
    {
        return $this->basketFor($ticket, $quantity) + [
            'payment_terms_accepted' => true,
            'free_checkout_token'    => $token,
        ];
    }

    protected function assertPostsFreeGateway($response): void
    {
        $this->assertMatchesRegularExpression('/<input[^>]*name="gateway"[^>]*value="free"/', $response->getContent());
    }

    public function testCheckoutOffersNoCardPaymentForAFreeBasket()
    {
        $user = $this->createUser();
        $ticket = $this->freeTicket();

        $this->actingAs($user)->withSession($this->basketFor($ticket))
            ->get('/payment/checkout')
            ->assertOk()
            ->assertSee('/payment/review/free')
            ->assertSee('Get Tickets')
            ->assertDontSee('Pay by');
    }

    public function testCheckoutStillOffersCardPaymentForAPaidBasket()
    {
        $user = $this->createUser();
        $ticket = $this->createEventWithTicket([], ['price' => 30]);

        $this->actingAs($user)->withSession($this->basketFor($ticket))
            ->get('/payment/checkout')
            ->assertOk()
            ->assertSee('Pay by')
            ->assertDontSee('/payment/review/free');
    }

    public function testFreeReviewPageNeedsTheTermsBoxAndStartsAFreshOrder()
    {
        $user = $this->createUser();
        $ticket = $this->freeTicket();

        $response = $this->actingAs($user)->withSession($this->basketFor($ticket) + ['payment_terms_accepted' => true])
            ->get('/payment/review/free')
            ->assertOk()
            ->assertSee('name="accept_terms"', false)
            ->assertSessionMissing('payment_terms_accepted')
            ->assertSessionHas('free_checkout_token');
        $this->assertPostsFreeGateway($response);

        $first = session('free_checkout_token');
        $this->get('/payment/review/free');
        $this->assertNotSame($first, session('free_checkout_token'));
    }

    public function testConfirmingAFreeOrderIssuesTicketsWithoutAPayment()
    {
        $user = $this->createUser();
        $ticket = $this->freeTicket();

        $response = $this->actingAs($user)
            ->withSession($this->basketFor($ticket, 2) + ['free_checkout_token' => 'free-token-1'])
            ->post('/payment/post', ['gateway' => 'free', 'accept_terms' => '1']);

        $purchase = Purchase::first();
        $this->assertNotNull($purchase);
        $response->assertRedirect('/payment/successful/' . $purchase->id);
        $this->assertSame('Free', $purchase->type);
        $this->assertSame('Success', $purchase->status);
        $this->assertSame('free-token-1', $purchase->token);
        $this->assertSame($user->id, $purchase->user_id);
        $this->assertEquals(0, $purchase->total);
        $this->assertSame(0, $purchase->getPaidTotalInPence());

        $participants = EventParticipant::where('purchase_id', $purchase->id)->get();
        $this->assertCount(2, $participants);
        foreach ($participants as $participant) {
            $this->assertSame($user->id, $participant->user_id);
            $this->assertSame($ticket->event_id, $participant->event_id);
            $this->assertSame($ticket->id, $participant->ticket_id);
        }

        $this->get('/payment/successful/' . $purchase->id)
            ->assertOk()
            ->assertSee('Thank you for your Order!')
            ->assertSee('Free')
            ->assertSessionMissing(config('app.basket_name'))
            ->assertSessionMissing('free_checkout_token');
    }

    public function testFreeOrderWorksWithoutStripeConfigured()
    {
        config(['payments.available_gateways' => []]);
        $user = $this->createUser();
        $ticket = $this->freeTicket();

        $this->actingAs($user)->withSession($this->basketFor($ticket));
        $this->get('/payment/checkout')->assertOk()->assertSee('/payment/review/free');
        $this->get('/payment/review/free')->assertOk();
        $this->post('/payment/post', ['gateway' => 'free', 'accept_terms' => '1'])
            ->assertRedirect('/payment/successful/' . Purchase::first()->id);
        $this->assertSame(1, EventParticipant::count());
    }

    public function testFreeOrderNeedsTheTermsTicked()
    {
        $user = $this->createUser();
        $ticket = $this->freeTicket();

        $this->actingAs($user)
            ->withSession($this->basketFor($ticket) + ['free_checkout_token' => 'free-token-1'])
            ->post('/payment/post', ['gateway' => 'free'])
            ->assertRedirect('/payment/review/free');

        $this->assertSame(0, Purchase::count());
        $this->assertSame(0, EventParticipant::count());
    }

    public function testFreeOrderWithoutAReviewTokenGoesBackToReview()
    {
        $user = $this->createUser();
        $ticket = $this->freeTicket();

        $this->actingAs($user)
            ->withSession($this->basketFor($ticket) + ['payment_terms_accepted' => true])
            ->post('/payment/post', ['gateway' => 'free'])
            ->assertRedirect('/payment/review/free');

        $this->assertSame(0, Purchase::count());
    }

    public function testSendingTheSameFreeOrderTwiceMakesOneOrder()
    {
        $user = $this->createUser();
        $ticket = $this->freeTicket();

        $this->actingAs($user)->withSession($this->readyToConfirm($ticket, 2))
            ->post('/payment/post', ['gateway' => 'free']);
        $purchase = Purchase::first();

        // A double click: the second request still has the same session
        $this->withSession($this->readyToConfirm($ticket, 2))
            ->post('/payment/post', ['gateway' => 'free'])
            ->assertRedirect('/payment/successful/' . $purchase->id);

        $this->assertSame(1, Purchase::count());
        $this->assertSame(2, EventParticipant::count());
    }

    public function testFreeOrderLocksTheBuyerBeforeLookingForAnEarlierOrder()
    {
        $user = $this->createUser();
        $ticket = $this->freeTicket();

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });

        $this->actingAs($user)->withSession($this->readyToConfirm($ticket))
            ->post('/payment/post', ['gateway' => 'free']);

        $lock = array_key_first(array_filter($queries, fn ($sql) => str_contains($sql, 'from `users`') && str_contains($sql, 'for update')));
        $check = array_key_first(array_filter($queries, fn ($sql) => str_contains($sql, 'from `purchases`') && str_contains($sql, '`token`')));
        $this->assertNotNull($lock);
        $this->assertNotNull($check);
        $this->assertLessThan($check, $lock);
    }

    public function testSoldOutFreeTicketIsNotIssued()
    {
        $user = $this->createUser();
        $ticket = $this->freeTicket(['quantity' => 1]);
        EventParticipant::create([
            'user_id'   => $this->createUser()->id,
            'event_id'  => $ticket->event_id,
            'ticket_id' => $ticket->id,
        ]);

        $this->actingAs($user)->withSession($this->readyToConfirm($ticket))
            ->post('/payment/post', ['gateway' => 'free'])
            ->assertSessionHas('alert-danger', $ticket->name . ' has sold out!');

        $this->assertSame(0, Purchase::count());
        $this->assertSame(1, EventParticipant::count());
    }

    public function testFreeEventAtCapacityIsNotIssued()
    {
        $user = $this->createUser();
        $ticket = $this->createEventWithTicket(['capacity' => 1], ['price' => 0]);
        EventParticipant::create([
            'user_id'   => $this->createUser()->id,
            'event_id'  => $ticket->event_id,
            'ticket_id' => $ticket->id,
        ]);

        $this->actingAs($user)->withSession($this->readyToConfirm($ticket))
            ->post('/payment/post', ['gateway' => 'free']);

        $this->assertSame(0, Purchase::count());
        $this->assertSame(1, EventParticipant::count());
    }

    public function testPaidBasketCannotUseTheFreeCheckout()
    {
        $user = $this->createUser();
        $ticket = $this->createEventWithTicket([], ['price' => 30]);

        $this->actingAs($user)->withSession($this->readyToConfirm($ticket));

        $this->get('/payment/review/free')->assertRedirect();
        $this->post('/payment/post', ['gateway' => 'free', 'accept_terms' => '1'])
            ->assertSessionHas('alert-danger', 'This order has to be paid for.');

        $this->assertSame(0, Purchase::count());
        $this->assertSame(0, EventParticipant::count());
    }

    public function testFreeBasketSentToTheCardGatewayIsNeverCharged()
    {
        $user = $this->createUser();
        $ticket = $this->freeTicket();

        $this->actingAs($user)->withSession($this->basketFor($ticket));

        // Old links and bookmarks still land on the free checkout
        $this->assertPostsFreeGateway($this->get('/payment/review/stripe')->assertOk());
        $this->get('/payment/details/stripe')->assertRedirect('/payment/review/free');

        $this->post('/payment/post', [
            'gateway'         => 'stripe',
            'accept_terms'    => '1',
            'card_first_name' => 'Test',
            'card_last_name'  => 'Buyer',
            'stripe_token'    => 'pm_card_visa',
        ]);

        // Stripe was not called (checked in tearDown); the ticket was issued free
        $this->assertSame('Free', Purchase::first()->type);
        $this->assertSame(1, EventParticipant::count());
    }

    public function testTicketPriceRisingAfterReviewStopsTheFreeOrder()
    {
        $user = $this->createUser();
        $ticket = $this->freeTicket();

        $this->actingAs($user)->withSession($this->readyToConfirm($ticket));
        $ticket->forceFill(['price' => 10])->save();

        $this->post('/payment/post', ['gateway' => 'free'])
            ->assertSessionHas('alert-danger', 'This order has to be paid for.');

        $this->assertSame(0, Purchase::count());
    }

    public function testReferralDiscountCoveringTheWholePriceMakesAFreeOrder()
    {
        config(['app.refer_a_friend_discount' => 10]);
        $user = $this->createUser();
        $buyer = $this->createUser();
        Purchase::withoutEvents(function () use ($user, $buyer) {
            (new Purchase())->forceFill([
                'user_id'                 => $buyer->id,
                'type'                    => 'Stripe',
                'transaction_id'          => 'tx_referral',
                'token'                   => 'pi_referral',
                'status'                  => 'Success',
                'basket'                  => [],
                'total'                   => 30,
                'total_before_discount'   => 30,
                'referral_discount_total' => 0,
                'referral_code_user_id'   => $user->id,
            ])->save();
        });
        $referral = Purchase::first();
        $ticket = $this->createEventWithTicket([], ['price' => 4]);

        $session = $this->readyToConfirm($ticket);
        $session[config('app.basket_name')]['referral_discount'] = true;

        $this->actingAs($user)->withSession($session)
            ->get('/payment/checkout')
            ->assertSee('/payment/review/free');

        $this->post('/payment/post', ['gateway' => 'free']);

        $purchase = Purchase::where('type', 'Free')->first();
        $this->assertNotNull($purchase);
        $this->assertEquals(0, $purchase->total);
        $this->assertEquals(4, $purchase->referral_discount_total);
        // The referral is used up, and nothing paid means nothing to refund
        $this->assertSame($purchase->id, $referral->fresh()->referral_code_discount_redeemed_purchase_id);
        $this->assertSame(0, $purchase->getPaidTotalInPence());
        $this->assertSame(1, EventParticipant::count());
    }
}
