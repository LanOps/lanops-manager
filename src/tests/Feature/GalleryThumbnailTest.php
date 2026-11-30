<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\GalleryAlbum;
use Tests\TestCase;

/**
 * Admins pick which photo is an album's thumbnail; albums are listed
 * newest event first on both the public and admin gallery.
 */
class GalleryThumbnailTest extends TestCase
{
    protected function albumWithImages(string $slug = 'thumb-album', int $count = 3): array
    {
        $album = GalleryAlbum::forceCreate(['name' => 'Album ' . $slug, 'slug' => $slug, 'status' => 'PUBLISHED', 'event_id' => 0]);
        $images = collect(range(1, $count))->map(fn ($i) => $album->addMediaFromString('not really an image')
            ->usingFileName($slug . '-photo' . $i . '.txt')
            ->toMediaCollection('images'));
        return [$album, $images];
    }

    /**
     * A draft event; visitors cannot load it through the ticket's relation
     */
    protected function hiddenEvent(array $attributes): Event
    {
        $ticket = $this->createEventWithTicket($attributes);
        return Event::withoutGlobalScopes()->findOrFail($ticket->event_id);
    }

    public function testFirstImageIsTheThumbnailUntilOneIsPicked()
    {
        [$album, $images] = $this->albumWithImages();

        $this->get('/gallery')
            ->assertOk()
            ->assertSee($images[0]->getUrl('thumb'))
            ->assertDontSee($images[2]->getUrl('thumb'));
    }

    public function testAdminCanPickTheThumbnailAndItShowsOnThePublicGallery()
    {
        [$album, $images] = $this->albumWithImages();
        $admin = $this->createUser(['admin' => 1]);

        $this->actingAs($admin)
            ->post('/admin/gallery/' . $album->slug . '/' . $images[2]->id . '/cover')
            ->assertRedirect('/admin/gallery/' . $album->slug);
        $this->assertEquals($images[2]->id, $album->fresh()->album_cover_id);

        $this->actingAs($admin)
            ->get('/admin/gallery/' . $album->slug)
            ->assertOk()
            ->assertSee('Use the first image instead');

        auth()->logout();
        $this->get('/gallery')
            ->assertOk()
            ->assertSee($images[2]->getUrl('thumb'))
            ->assertDontSee($images[0]->getUrl('thumb'));
    }

    public function testAdminCanGoBackToTheFirstImage()
    {
        [$album, $images] = $this->albumWithImages();
        $album->setAlbumCover($images[1]->id);

        $this->actingAs($this->createUser(['admin' => 1]))
            ->delete('/admin/gallery/' . $album->slug . '/cover')
            ->assertRedirect('/admin/gallery/' . $album->slug);

        $this->assertNull($album->fresh()->album_cover_id);
        $this->assertSame($images[0]->id, $album->fresh()->getAlbumCover()->id);
    }

    public function testCannotPickAnImageFromAnotherAlbum()
    {
        [$album] = $this->albumWithImages('thumb-a', 1);
        [, $otherImages] = $this->albumWithImages('thumb-b', 1);

        $this->actingAs($this->createUser(['admin' => 1]))
            ->post('/admin/gallery/' . $album->slug . '/' . $otherImages[0]->id . '/cover')
            ->assertNotFound();
        $this->assertNull($album->fresh()->album_cover_id);
    }

    public function testNonAdminCannotPickTheThumbnail()
    {
        [$album, $images] = $this->albumWithImages();

        $this->actingAs($this->createUser())
            ->post('/admin/gallery/' . $album->slug . '/' . $images[1]->id . '/cover');
        $this->assertNull($album->fresh()->album_cover_id);
    }

    public function testDeletingThePickedThumbnailFallsBackToTheFirstImage()
    {
        [$album, $images] = $this->albumWithImages();
        $album->setAlbumCover($images[1]->id);

        $this->actingAs($this->createUser(['admin' => 1]))
            ->delete('/admin/gallery/' . $album->slug . '/' . $images[1]->id);

        $this->assertNull($album->fresh()->album_cover_id);
        $this->assertSame($images[0]->id, $album->fresh()->getAlbumCover()->id);
    }

    public function testAdminGalleryListIsNewestEventFirst()
    {
        $older = $this->createEventWithTicket(['nice_name' => 'admin-gallery-older', 'display_name' => 'Older LAN', 'status' => 'PUBLISHED', 'start' => '2020-01-01 10:00:00', 'end' => '2020-01-02 18:00:00'])->event;
        $newer = $this->hiddenEvent(['nice_name' => 'admin-gallery-newer', 'display_name' => 'Newer LAN', 'status' => 'DRAFT', 'start' => '2030-01-01 10:00:00', 'end' => '2030-01-02 18:00:00']);

        // Created in the "wrong" order, so id order would differ
        GalleryAlbum::forceCreate(['name' => 'Album Older', 'slug' => 'admin-album-older', 'event_id' => $older->id]);
        GalleryAlbum::forceCreate(['name' => 'Album No Event', 'slug' => 'admin-album-no-event', 'event_id' => 0, 'created_at' => '2025-06-01 00:00:00']);
        GalleryAlbum::forceCreate(['name' => 'Album Newer', 'slug' => 'admin-album-newer', 'event_id' => $newer->id]);

        $this->actingAs($this->createUser(['admin' => 1]))
            ->get('/admin/gallery')
            ->assertOk()
            ->assertSeeInOrder(['<td>Album Newer</td>', '<td>Album No Event</td>', '<td>Album Older</td>'], false);
    }

    public function testPublicGalleryOrdersByEventEvenWhenTheEventIsHidden()
    {
        // A private/draft event is hidden from visitors, but its date still places the album
        $hidden = $this->hiddenEvent(['nice_name' => 'gallery-hidden', 'status' => 'DRAFT', 'start' => '2030-01-01 10:00:00', 'end' => '2030-01-02 18:00:00']);
        $older = $this->createEventWithTicket(['nice_name' => 'gallery-old', 'status' => 'PUBLISHED', 'start' => '2024-01-01 10:00:00', 'end' => '2024-01-02 18:00:00'])->event;

        GalleryAlbum::forceCreate(['name' => 'Album Old', 'slug' => 'album-old', 'status' => 'PUBLISHED', 'event_id' => $older->id]);
        GalleryAlbum::forceCreate(['name' => 'Album Hidden Event', 'slug' => 'album-hidden', 'status' => 'PUBLISHED', 'event_id' => $hidden->id, 'created_at' => '2020-01-01 00:00:00']);

        $this->get('/gallery')
            ->assertOk()
            ->assertSeeInOrder(['Album Hidden Event', 'Album Old']);
    }
}
