<?php

namespace Tests\Feature;

use App\Models\GalleryAlbum;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * POST /admin/gallery/{album}/upload with no usable file used to 500
 * (Spatie RequestDoesNotHaveFile, Sentry LANOPS-MANAGER-P).
 */
class AdminGalleryUploadTest extends TestCase
{
    protected function album(): GalleryAlbum
    {
        return GalleryAlbum::forceCreate(['name' => 'Photos', 'slug' => 'upload-photos', 'event_id' => 0]);
    }

    public function testUploadWithNoFilesShowsAnErrorInsteadOf500()
    {
        $album = $this->album();

        $this->actingAs($this->createUser(['admin' => 1]))
            ->from('/admin/gallery/' . $album->slug)
            ->post('/admin/gallery/' . $album->slug . '/upload', [])
            ->assertRedirect('/admin/gallery/' . $album->slug)
            ->assertSessionHasErrors(['images' => 'Choose at least one image to upload']);

        $this->assertSame(0, $album->getMedia('images')->count());
    }

    public function testUploadWhereEveryFileFailedShowsAnErrorInsteadOf500()
    {
        $album = $this->album();
        // What PHP hands over when a file is over upload_max_filesize
        $failed = new UploadedFile(__FILE__, 'huge.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true);

        $this->actingAs($this->createUser(['admin' => 1]))
            ->from('/admin/gallery/' . $album->slug)
            ->post('/admin/gallery/' . $album->slug . '/upload', ['images' => [$failed]])
            ->assertRedirect('/admin/gallery/' . $album->slug)
            ->assertSessionHasErrors('images.0');

        $this->assertSame(0, $album->getMedia('images')->count());
    }

    public function testUploadErrorsShowOnTheGalleryPage()
    {
        $album = $this->album();
        $admin = $this->createUser(['admin' => 1]);

        $this->actingAs($admin)
            ->from('/admin/gallery/' . $album->slug)
            ->followingRedirects()
            ->post('/admin/gallery/' . $album->slug . '/upload', [])
            ->assertOk()
            ->assertSee('Choose at least one image to upload');
    }
}
