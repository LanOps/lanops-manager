<?php

namespace App\Models;

use Illuminate\Support\Facades\Auth;
use BaconQrCode\Renderer\Image\ImagickImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Str;

use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\WebhookServer\WebhookCall;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class EventParticipant extends Model implements HasMedia
{
    use InteractsWithMedia;
    // A refunded ticket is cancelled by soft deleting it (see cancel())
    use SoftDeletes;

    /**
     * The name of the table.
     *
     * @var string
     */
    protected $table = 'event_participants';

    /**
     * The attributes excluded from the model's JSON form.
     *
     * @var array
     */
    protected $hidden = array(
        'created_at',
        'updated_at',
        'qr_token',
    );

    protected $fillable = [
        'user_id',
        'event_id',
        'ticket_id',
        'purchase_id',
    ];

    /**
     * While true, new tickets do not post to Discord on their own. Use
     * withoutDiscordAnnouncements() rather than setting it directly.
     */
    protected static bool $holdDiscordAnnouncements = false;

    /**
     * Create tickets without each one posting to Discord, so the caller can
     * announce them together with announceNewTickets().
     */
    public static function withoutDiscordAnnouncements(callable $callback)
    {
        $previous = static::$holdDiscordAnnouncements;
        static::$holdDiscordAnnouncements = true;
        try {
            return $callback();
        } finally {
            static::$holdDiscordAnnouncements = $previous;
        }
    }

    /**
     * Send the Discord bot one "New Attendee" post for a user's new tickets to
     * an event, naming the ticket types (e.g. "2x Weekend, Day Pass").
     *
     * @param  array<int, string|null> $ticketTypeNames one entry per ticket
     */
    public static function announceNewTickets(?User $user, ?Event $event, array $ticketTypeNames): void
    {
        if (config('app.discord_bot_url') == '' || !$user || !$event || !$event->discord_link_enabled) {
            return;
        }
        WebhookCall::create()
            ->url(config('app.discord_bot_url') . '/participants/new')
            ->payload([
                'username' => $user->username,
                'discord_id' => $user->discord_id,
                'channel_id' => $event->discord_channel_id,
                'role_id' => $event->discord_role_id,
                'ticket_name' => static::summariseTicketTypes($ticketTypeNames),
            ])
            ->useSecret(config('app.discord_bot_secret'))
            ->dispatch();
    }

    /**
     * "Weekend" for one ticket, "2x Weekend, Day Pass" for several.
     * Unnamed entries are left out; an empty string means nothing to show.
     *
     * @param  array<int, string|null> $ticketTypeNames
     */
    public static function summariseTicketTypes(array $ticketTypeNames): string
    {
        $counts = [];
        foreach ($ticketTypeNames as $name) {
            $name = trim((string) $name);
            if ($name === '') {
                continue;
            }
            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }
        $parts = [];
        foreach ($counts as $name => $count) {
            $parts[] = $count > 1 ? $count . 'x ' . $name : $name;
        }
        return implode(', ', $parts);
    }

    /**
     * What kind of ticket this is: the ticket type's name, or Staff / Free for
     * tickets added by an admin (same labels as the event page attendees list).
     */
    public function getTicketTypeName(): ?string
    {
        if ($this->ticket) {
            return $this->ticket->name;
        }
        if ($this->staff) {
            return 'Staff';
        }
        if ($this->free) {
            return 'Free';
        }
        return null;
    }

    public static function boot()
    {
        parent::boot();
        self::creating(function ($model) {
            if (empty($model->qr_token)) {
                $model->qr_token = Str::random(40);
            }
        });
        self::created(function ($model) {
            if (!$model->generateQRCode()) {
                return false;
            }
            // Tell the Discord bot. A purchase announces its whole basket in one
            // go once every ticket exists (see announceNewTickets), so skip it here.
            if (!static::$holdDiscordAnnouncements) {
                static::announceNewTickets($model->user, $model->event, [$model->getTicketTypeName()]);
            }
            return true;
        });
        self::updated(function ($model) {
            if (config('app.discord_bot_url') != '' &&
                array_key_exists('user_id', $model->getDirty()) &&
                array_key_exists('gift_accepted', $model->getDirty()) &&
                $model->getDirty()['gift_accepted']
            ) {
                $newUser = User::find($model->getOriginal('user_id'));
                WebhookCall::create()
                    ->url(config('app.discord_bot_url') . '/participants/gifted')
                    ->payload([
                        'gifted_by' => ($newUser->username),
                        'username' => ($model->user->username),
                        'discord_id' => $model->user->discord_id,
                        'channel_id' => $model->event->discord_channel_id,
                        'role_id' => $model->event->discord_role_id
                    ])
                    ->useSecret(config('app.discord_bot_secret'))
                    ->dispatch();
            };
            if (config('app.discord_bot_url') != '' &&
                array_key_exists('user_id', $model->getDirty()) &&
                array_key_exists('transferred', $model->getDirty()) &&
                $model->getDirty()['transferred']
            ) {
                WebhookCall::create()
                ->url(config('app.discord_bot_url') . '/participants/gifted')
                ->payload([
                    'username' => ($model->user->username),
                    'discord_id' => $model->user->discord_id,
                    'channel_id' => $model->event->discord_channel_id,
                    'role_id' => $model->event->discord_role_id
                ])
                ->useSecret(config('app.discord_bot_secret'))
                ->
                dispatch();
            };
            if (array_key_exists('event_id', $model->getDirty()) &&
                $model->seat
            ) {
                $model->seat->event_participant_id = null;
                $model->seat->save();
            }
            return true;
        });
    }

    /*
     * Relationships
     */
    public function event()
    {
        // A ticket holder always gets their ticket's event, even if it is not
        // published (draft, preview or private). The event page itself is still
        // hidden; this only stops their tickets, account page and Discord sync
        // crashing on a missing event.
        return $this->belongsTo('App\Models\Event')->withoutGlobalScopes(['statusDraft', 'statusPublished']);
    }
    public function user()
    {
        return $this->belongsTo('App\Models\User');
    }
    public function ticket()
    {
        return $this->belongsTo('App\Models\EventTicket', 'ticket_id');
    }
    public function purchase()
    {
        return $this->belongsTo('App\Models\Purchase', 'purchase_id');
    }
    public function seat()
    {
        return $this->hasOne('App\Models\EventSeating');
    }
    public function refund()
    {
        return $this->belongsTo('App\Models\PurchaseRefund', 'purchase_refund_id');
    }

    /**
     * Cancel this ticket after a refund: free its seat, stop its QR code
     * working and give its place back to the event. The row is soft
     * deleted so the purchase still shows what was bought.
     * @param PurchaseRefund $refund
     */
    public function cancel(PurchaseRefund $refund)
    {
        $this->purchase_refund_id = $refund->id;
        $this->save();
        EventSeating::where('event_participant_id', $this->id)->update(['event_participant_id' => null]);
        $this->delete();

        $user = $this->user;
        $event = $this->event;
        // Take them out of the event's Discord role, unless they still hold another ticket for it
        if (config('app.discord_bot_url') != '' &&
            $user && $user->discord_id &&
            $event && $event->discord_link_enabled &&
            !self::where('event_id', $event->id)->where('user_id', $user->id)->exists()
        ) {
            DB::afterCommit(function () use ($user, $event) {
                WebhookCall::create()
                    ->url(config('app.discord_bot_url') . '/participants/remove')
                    ->payload([
                        'username' => $user->username,
                        'discord_id' => $user->discord_id,
                        'channel_id' => $event->discord_channel_id,
                        'role_id' => $event->discord_role_id,
                    ])
                    ->useSecret(config('app.discord_bot_secret'))
                    ->dispatch();
            });
        }
    }

    /**
     * Set Event Participant as Signed in
     * @param Boolean $bool
     */
    public function setSignIn($bool = true)
    {
        $this->signed_in = true;
        if (!$bool) {
            $this->signed_in = false;
        }
        if (!$this->save()) {
            return false;
        }
        return true;
    }

    /**
     * Get User that Assigned Ticket
     * @return User
     */
    public function getAssignedByUser()
    {
        return User::where(['id' => $this->staff_free_assigned_by])->first();
    }

    /**
     * Get User that Assigned Ticket
     * @return User
     */
    public function getGiftedByUser()
    {
        return User::where(['id' => $this->gift_sendee])->first();
    }

    /**
     * Get the ticket retrieve URL encoded in the QR Code
     * @return string
     */
    public function getTicketUrl()
    {
        $baseUrl = rtrim(config('app.url'), '/');
        if (!preg_match('#^https?://#i', $baseUrl)) {
            $baseUrl = 'https://' . $baseUrl;
        }
        // A random token rather than the id, so a QR code can't be made for someone else's ticket
        if (empty($this->qr_token)) {
            $this->qr_token = Str::random(40);
            if ($this->exists) {
                $this->saveQuietly();
            }
        }
        return $baseUrl . '/tickets/retrieve/' . $this->qr_token;
    }

    /**
     * Generate QR Code
     * @return boolean
     */
    public function generateQRCode()
    {
        // 300px PNG with no quiet zone, as simple-qrcode made them before
        $writer = new Writer(new ImageRenderer(new RendererStyle(300, 0), new ImagickImageBackEnd()));
        $qr = $writer->writeString($this->getTicketUrl(), 'UTF-8');
        if ($this->hasMedia('qr')) {
            $this->clearMediaCollection('qr');
        }
        $randomNameSuffix = substr(str_shuffle(str_repeat($x='0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ', ceil(5/strlen($x)))), 1, 5);
        if (!$this->addMediaFromString($qr)->usingFileName($randomNameSuffix . 'qr.png')->toMediaCollection('qr')) {
            return false;
        }
        return true;
    }

    /**
     * Transfer Participant to another Event
     * @param $type
     * @return boolean
     */
    public function transfer($eventId)
    {
        $this->transferred = true;
        $this->transferred_event_id = $this->event_id;
        $this->event_id = $eventId;
        if (!$this->save()) {
            return false;
        }
        return true;
    }

    /**
     * Get New Participants
     * @param $type
     * @return EventParticipant
     */
    public static function getNewParticipants($type = 'all')
    {
        if (!$user = Auth::user()) {
            $type = 'all';
        }
        switch ($type) {
            case 'login':
                $particpants = self::where('created_at', '>=', $user->last_login)->get();
                break;
            default:
                $particpants = self::where('created_at', '>=', date('now - 1 day'))->get();
                break;
        }
        return $particpants;
    }
}
