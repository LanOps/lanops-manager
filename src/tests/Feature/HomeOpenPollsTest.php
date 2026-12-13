<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Poll;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Open polls get a "Poll Open" bar above the home page hero so visitors notice there is something to vote on.
 */
class HomeOpenPollsTest extends TestCase
{
    protected function createPoll(array $attributes = []): Poll
    {
        $poll = new Poll();
        $poll->forceFill(array_merge([
            'name'               => 'Poll ' . uniqid(),
            'status'             => 'PUBLISHED',
            'allow_options_user' => 0,
            'user_id'            => $this->createUser()->id,
        ], $attributes))->save();

        return $poll->fresh();
    }

    protected function bars(string $html): string
    {
        return Str::before(Str::after($html, 'class="home-bars"'), 'id="hero-section"');
    }

    public function testOpenPollShowsABarWithAVoteLink()
    {
        $poll = $this->createPoll(['name' => 'Charity Pick', 'end' => now()->addDays(5)->format('Y-m-d H:i:s')]);

        $bars = $this->bars($this->get('/')->assertOk()->getContent());

        $this->assertStringContainsString('Poll Open', $bars);
        $this->assertStringContainsString('Charity Pick', $bars);
        $this->assertStringContainsString('href="/polls/' . $poll->slug . '"', $bars);
        $this->assertStringContainsString('0 votes so far, closes ' . now()->addDays(5)->format('jS F'), $bars);
    }

    public function testEndedDraftAndHiddenEventPollsAreLeftOut()
    {
        $this->createPoll(['name' => 'Ended Poll', 'end' => now()->subHour()->format('Y-m-d H:i:s')]);
        $this->createPoll(['name' => 'Draft Poll', 'status' => 'DRAFT']);
        $privateTicket = $this->createEventWithTicket(['status' => 'PRIVATE', 'nice_name' => 'private-' . uniqid()]);
        $this->createPoll(['name' => 'Private Event Poll', 'event_id' => $privateTicket->event_id]);
        $publicTicket = $this->createEventWithTicket(['status' => 'PUBLISHED', 'nice_name' => 'public-' . uniqid()]);
        $this->createPoll(['name' => 'Public Event Poll', 'event_id' => $publicTicket->event_id]);

        // Admins too: the home page shows what visitors see
        foreach ([null, $this->createUser(['admin' => 1])] as $viewer) {
            $request = $viewer ? $this->actingAs($viewer) : $this;
            $html = $request->get('/')->assertOk()->getContent();
            $bars = $this->bars($html);

            $this->assertStringContainsString('Public Event Poll', $bars);
            $this->assertStringNotContainsString('Ended Poll', $html);
            $this->assertStringNotContainsString('Draft Poll', $html);
            $this->assertStringNotContainsString('Private Event Poll', $html);
        }
    }

    public function testNoOpenPollsMeansNoBar()
    {
        $this->createPoll(['end' => now()->subDay()->format('Y-m-d H:i:s')]);

        $this->get('/')->assertOk()->assertDontSee('home-bars');
    }
}
