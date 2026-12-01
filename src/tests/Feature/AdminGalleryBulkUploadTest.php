<?php

namespace Tests\Feature;

use App\Models\GalleryAlbum;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * POST /admin/gallery/{album}/file backs the browser-side bulk uploader:
 * one image per request, JSON in and out.
 */
class AdminGalleryBulkUploadTest extends TestCase
{
    protected function album(): GalleryAlbum
    {
        return GalleryAlbum::forceCreate(['name' => 'Photos', 'slug' => 'bulk-upload-photos', 'event_id' => 0]);
    }

    public function testGuestsAreRedirectedAway()
    {
        $album = $this->album();

        // The admin group has no auth middleware of its own: Admin redirects
        // anyone who is not an admin, signed in or not, to the home page.
        $this->post('/admin/gallery/' . $album->slug . '/file', [
            'image' => UploadedFile::fake()->image('photo.jpg'),
        ])->assertRedirect('/');

        $this->assertSame(0, $album->getMedia('images')->count());
    }

    public function testNonAdminsCannotUpload()
    {
        $album = $this->album();

        $this->actingAs($this->createUser())
            ->post('/admin/gallery/' . $album->slug . '/file', [
                'image' => UploadedFile::fake()->image('photo.jpg'),
            ])->assertRedirect('/');

        $this->assertSame(0, $album->getMedia('images')->count());
    }

    public function testAdminCanUploadOneImage()
    {
        $album = $this->album();

        $response = $this->actingAs($this->createUser(['admin' => 1]))
            ->withHeader('Accept', 'application/json')
            ->post('/admin/gallery/' . $album->slug . '/file', [
                'image' => UploadedFile::fake()->image('photo.jpg', 800, 600),
            ]);

        $response->assertCreated()
            ->assertJsonStructure(['id', 'file_name'])
            ->assertJsonPath('file_name', 'photo.jpg');

        $images = $album->getMedia('images');
        $this->assertCount(1, $images);
        $this->assertSame('photo.jpg', $images->first()->file_name);
        $this->assertSame($images->first()->id, $response->json('id'));
    }

    public function testEachRequestAddsOneMoreImage()
    {
        $album = $this->album();
        $admin = $this->createUser(['admin' => 1]);

        foreach (['one.jpg', 'two.jpg', 'three.jpg'] as $name) {
            $this->actingAs($admin)
                ->withHeader('Accept', 'application/json')
                ->post('/admin/gallery/' . $album->slug . '/file', [
                    'image' => UploadedFile::fake()->image($name, 640, 480),
                ])->assertCreated();
        }

        $this->assertSame(3, $album->getMedia('images')->count());
    }

    public function testNonImagesAreRejectedWithAReadableMessage()
    {
        $album = $this->album();

        $this->actingAs($this->createUser(['admin' => 1]))
            ->withHeader('Accept', 'application/json')
            ->post('/admin/gallery/' . $album->slug . '/file', [
                'image' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'),
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.image.0', 'Gallery Image must be of Image type');

        $this->assertSame(0, $album->getMedia('images')->count());
    }

    public function testImagesOverTwentyMegabytesAreRejected()
    {
        $album = $this->album();

        $this->actingAs($this->createUser(['admin' => 1]))
            ->withHeader('Accept', 'application/json')
            ->post('/admin/gallery/' . $album->slug . '/file', [
                'image' => UploadedFile::fake()->image('huge.jpg', 100, 100)->size(21000),
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.image.0', 'Gallery Image must be no larger than 20 MB');

        $this->assertSame(0, $album->getMedia('images')->count());
    }
}
