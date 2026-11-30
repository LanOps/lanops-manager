<?php

namespace Tests\Feature;

use App\Models\EventParticipant;
use App\Models\EventTicket;
use App\Models\EventTimetable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The Discord bot is told about new tickets, gifts and timetables through
 * spatie/laravel-webhook-server. These pin down what the bot receives.
 */
class DiscordWebhookTest extends TestCase
{
    public function testPublishingATimetableSendsASignedWebhookToTheDiscordBot()
    {
        config([
            'app.discord_bot_url'    => 'https://bot.example.test',
            'app.discord_bot_secret' => 'bot-secret',
        ]);
        Http::fake();

        $event = $this->createEventWithTicket([
            'discord_link_enabled' => true,
            'discord_channel_id'   => '1234',
        ])->event;
        $timetable = EventTimetable::factory()->make(['status' => 'draft']);
        $timetable->event_id = $event->id;
        $timetable->save();

        $timetable->status = 'PUBLISHED';
        $timetable->save();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($event) {
            $body = $request->body();

            return $request->url() === 'https://bot.example.test/message/channel'
                && $request->method() === 'POST'
                && $request['channel_id'] === '1234'
                && str_contains($request['message'], $event->display_name)
                && $request->header('Authorization')[0] === config('webhook-server.headers.Authorization')
                && $request->header('Signature')[0] === hash_hmac('sha256', $body, 'bot-secret');
        });
    }

    protected function botConfigured(): void
    {
        config([
            'app.discord_bot_url'    => 'https://bot.example.test',
            'app.discord_bot_secret' => 'bot-secret',
        ]);
        Http::fake();
    }

    /**
     * @return array<int, Request>
     */
    protected function newParticipantWebhooks(): array
    {
        return Http::recorded(fn (Request $request) => $request->url() === 'https://bot.example.test/participants/new')
            ->map(fn ($pair) => $pair[0])
            ->values()
            ->all();
    }

    public function testFreeOrderPostsOneAnnouncementNamingEveryTicketType()
    {
        $this->botConfigured();
        $user = $this->createUser(['discord_id' => '555']);
        $weekend = $this->createEventWithTicket([
            'discord_link_enabled' => true,
            'discord_channel_id'   => '1234',
            'discord_role_id'      => '999',
        ], ['price' => 0, 'name' => 'Weekend']);
        $day = EventTicket::factory()->make();
        $day->forceFill(['event_id' => $weekend->event_id, 'price' => 0, 'name' => 'Day Pass'])->save();

        $this->actingAs($user)->withSession([
            config('app.basket_name') => [
                'tickets'           => [$weekend->id => 2, $day->id => 1],
                'referral_discount' => false,
            ],
            'payment_terms_accepted' => true,
            'free_checkout_token'    => 'free-token-1',
        ])->post('/payment/post', ['gateway' => 'free', 'accept_terms' => '1']);

        $this->assertSame(3, EventParticipant::where('user_id', $user->id)->count());
        $webhooks = $this->newParticipantWebhooks();
        $this->assertCount(1, $webhooks, 'A basket of tickets is announced once, not once per ticket');
        $this->assertSame($user->username, $webhooks[0]['username']);
        $this->assertSame('2x Weekend, Day Pass', $webhooks[0]['ticket_name']);
        $this->assertSame('1234', $webhooks[0]['channel_id']);
        $this->assertSame('999', $webhooks[0]['role_id']);
        $this->assertSame('555', $webhooks[0]['discord_id']);
    }

    public function testOrderAcrossTwoEventsPostsToEachEventsChannel()
    {
        $this->botConfigured();
        $user = $this->createUser();
        $first = $this->createEventWithTicket(['discord_link_enabled' => true, 'discord_channel_id' => '1'], ['price' => 0, 'name' => 'LAN']);
        $second = $this->createEventWithTicket(['discord_link_enabled' => true, 'discord_channel_id' => '2'], ['price' => 0, 'name' => 'Tabletop']);

        $this->actingAs($user)->withSession([
            config('app.basket_name') => [
                'tickets'           => [$first->id => 1, $second->id => 1],
                'referral_discount' => false,
            ],
            'payment_terms_accepted' => true,
            'free_checkout_token'    => 'free-token-1',
        ])->post('/payment/post', ['gateway' => 'free', 'accept_terms' => '1']);

        $sent = collect($this->newParticipantWebhooks())->mapWithKeys(fn ($r) => [$r['channel_id'] => $r['ticket_name']])->all();
        $this->assertSame(['1' => 'LAN', '2' => 'Tabletop'], $sent);
    }

    public function testAdminAddedStaffTicketIsAnnouncedAsStaff()
    {
        $this->botConfigured();
        $event = $this->createEventWithTicket(['discord_link_enabled' => true, 'discord_channel_id' => '1234'])->event;
        $participant = new EventParticipant();
        $participant->user_id = $this->createUser()->id;
        $participant->event_id = $event->id;
        $participant->staff = 1;
        $participant->save();

        $webhooks = $this->newParticipantWebhooks();
        $this->assertCount(1, $webhooks);
        $this->assertSame('Staff', $webhooks[0]['ticket_name']);
    }

    public function testNoAnnouncementWhenTheEventIsNotLinkedToDiscord()
    {
        $this->botConfigured();
        $ticket = $this->createEventWithTicket(['discord_link_enabled' => false], ['price' => 0]);

        $this->actingAs($this->createUser())->withSession($this->basketFor($ticket) + [
            'payment_terms_accepted' => true,
            'free_checkout_token'    => 'free-token-1',
        ])->post('/payment/post', ['gateway' => 'free', 'accept_terms' => '1']);

        $this->assertCount(0, $this->newParticipantWebhooks());
    }

    public function testTicketTypeSummary()
    {
        $this->assertSame('Weekend', EventParticipant::summariseTicketTypes(['Weekend']));
        $this->assertSame('3x Weekend', EventParticipant::summariseTicketTypes(['Weekend', 'Weekend', 'Weekend']));
        $this->assertSame('Day, 2x Weekend', EventParticipant::summariseTicketTypes(['Day', 'Weekend', null, 'Weekend']));
        $this->assertSame('', EventParticipant::summariseTicketTypes([null, '']));
    }
}
