<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The admin tickets table tracks free and staff tickets alongside the paid
 * ticket types, as summary rows at the bottom.
 */
class AdminTicketSummaryTest extends TestCase
{
    public function testTicketTableShowsFreeAndStaffTicketTotals()
    {
        $admin = $this->createUser(['admin' => 1]);
        $member = $this->createUser();
        $ticket = $this->createEventWithTicket();
        $event = $ticket->event;
        $now = now();

        $participant = fn (array $attributes) => DB::table('event_participants')->insert($attributes + [
            'user_id'    => $member->id,
            'event_id'   => $event->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $participant(['free' => 1]);
        $participant(['free' => 1]);
        $participant(['staff' => 1]);
        $participant(['staff' => 1]);
        // Refunded tickets are soft deleted, so they are no longer issued
        $participant(['free' => 1, 'deleted_at' => $now]);
        // A bought ticket must not be counted as free or staff
        $participant(['ticket_id' => $ticket->id]);

        $response = $this->actingAs($admin)->get('/admin/events/' . $event->slug . '/tickets');

        $response->assertOk()
            ->assertViewHas('freeTickets', 2)
            ->assertViewHas('staffTickets', 2);

        $html = $response->getContent();
        $this->assertMatchesRegularExpression(
            '/<tr class="fw-semibold">\s*<td class="text-nowrap">Free Tickets<\/td>\s*<td colspan="3"><\/td>\s*<td>2<\/td>/s',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<tr class="fw-semibold">\s*<td class="text-nowrap">Staff Tickets<\/td>\s*<td colspan="3"><\/td>\s*<td>2<\/td>/s',
            $html
        );
    }
}
