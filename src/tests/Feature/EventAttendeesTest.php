<?php

namespace Tests\Feature;

use App\Models\EventParticipant;
use Tests\TestCase;

/**
 * The attendee list on the public event page shows each attendee's ticket
 * type instead of their first name.
 */
class EventAttendeesTest extends TestCase
{
    public function testAttendeeListShowsTicketTypeNotFirstName()
    {
        $ticket = $this->createEventWithTicket([], ['name' => 'Weekend Pass']);
        $user = $this->createUser(['firstname' => 'Zebedee']);
        EventParticipant::withoutEvents(fn () => EventParticipant::create([
            'user_id'   => $user->id,
            'event_id'  => $ticket->event_id,
            'ticket_id' => $ticket->id,
        ]));

        $response = $this->get('/events/' . $ticket->event->slug);

        $response->assertOk();
        $response->assertSee('<th>Ticket</th>', false);
        $response->assertSee('Weekend Pass');
        $response->assertDontSee('Zebedee');
    }

    public function testStaffAndFreeAttendeesWithoutTicketAreLabelled()
    {
        $ticket = $this->createEventWithTicket();
        $admin = $this->createUser();
        foreach (['staff', 'free'] as $kind) {
            $participant = new EventParticipant();
            $participant->forceFill([
                'user_id'                => $this->createUser()->id,
                'event_id'               => $ticket->event_id,
                $kind                    => true,
                'staff_free_assigned_by' => $admin->id,
            ]);
            EventParticipant::withoutEvents(fn () => $participant->save());
        }

        $response = $this->get('/events/' . $ticket->event->slug);

        $response->assertOk();
        $response->assertSeeInOrder(['Attendees', 'Staff']);
        $response->assertSeeInOrder(['Attendees', 'Free']);
    }
}
