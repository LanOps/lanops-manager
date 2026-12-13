<?php

namespace Tests\Feature;

use App\Models\Poll;
use App\Models\PollOption;
use App\Models\PollOptionVote;
use Tests\TestCase;

/**
 * Admin poll page: tidy percentages and a "Who Voted" list.
 */
class AdminPollVotersTest extends TestCase
{
    protected function createPoll(): Poll
    {
        $poll = new Poll();
        $poll->forceFill([
            'name'                => 'Charity ' . uniqid(),
            'status'              => 'PUBLISHED',
            'allow_options_multi' => 1,
            'user_id'             => $this->createUser()->id,
        ])->save();

        return $poll->fresh();
    }

    protected function createOption(Poll $poll, string $name): PollOption
    {
        $option = new PollOption();
        $option->forceFill(['name' => $name, 'poll_id' => $poll->id, 'user_id' => $poll->user_id])->save();

        return $option;
    }

    protected function vote(PollOption $option, $user): void
    {
        $vote = new PollOptionVote();
        $vote->forceFill(['poll_option_id' => $option->id, 'user_id' => $user->id])->save();
    }

    public function testAdminSeesRoundedPercentagesAndWhoVoted()
    {
        $poll = $this->createPoll();
        $mind = $this->createOption($poll, 'https://www.mind.org.uk/');
        $other = $this->createOption($poll, 'Something else');
        $alice = $this->createUser(['username' => 'AliceVoter', 'firstname' => 'Alice', 'surname' => 'Smith']);
        $bob = $this->createUser(['username' => 'BobVoter']);
        $carol = $this->createUser(['username' => 'CarolVoter']);
        $this->vote($mind, $alice);
        $this->vote($mind, $bob);
        $this->vote($other, $carol);
        $this->vote($other, $alice);

        $html = $this->actingAs($this->createUser(['admin' => 1]))
            ->get('/admin/polls/' . $poll->slug)
            ->assertOk()
            ->assertSee('4 votes from 3 people')
            ->assertSee('50%')
            ->assertSee('href="https://www.mind.org.uk/"', false)
            ->assertSeeInOrder(['Who Voted', 'AliceVoter', 'Alice Smith'])
            ->assertSee('BobVoter')
            ->assertSee('CarolVoter')
            ->getContent();

        $this->assertStringNotContainsString('33.333', $html);
        // Alice voted for both options, listed on her one row.
        $this->assertMatchesRegularExpression('#AliceVoter.*?mind\.org\.uk</div>.*?Something else</div>#s', $html);
    }

    public function testPercentagesAreWholeNumbers()
    {
        $poll = $this->createPoll();
        $a = $this->createOption($poll, 'A option');
        $b = $this->createOption($poll, 'B option');
        $this->vote($a, $this->createUser());
        $this->vote($a, $this->createUser());
        $this->vote($b, $this->createUser());

        $this->actingAs($this->createUser(['admin' => 1]))
            ->get('/admin/polls/' . $poll->slug)
            ->assertOk()
            ->assertSee('67%')
            ->assertSee('33%')
            ->assertDontSee('66.66', false)
            ->assertSee('3 votes from 3 people');
    }

    public function testNoVotesYet()
    {
        $poll = $this->createPoll();
        $this->createOption($poll, 'Lonely option');

        $this->actingAs($this->createUser(['admin' => 1]))
            ->get('/admin/polls/' . $poll->slug)
            ->assertOk()
            ->assertSee('Nobody has voted yet.')
            ->assertSee('0 votes from 0 people');
    }

    public function testShortNameStripsSchemeAndSlash()
    {
        $option = new PollOption();
        $option->name = 'https://www.samaritans.org/';
        $this->assertSame('samaritans.org', $option->getShortName());

        $option->name = 'Plain name';
        $this->assertNull($option->getUrl());
        $this->assertSame('Plain name', $option->getShortName());
    }
}
