<?php

namespace App\Http\Controllers\Admin;

use Illuminate\Support\Facades\Session;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

use App\Models\GalleryAlbum;
use App\Models\GalleryAlbumImage;

use App\Http\Controllers\Controller;

use Illuminate\Support\Facades\Redirect;
use Illuminate\Http\Request;


use App\Jobs\ProcessUploadedImages;

class GalleryController extends Controller
{
    /**
     * Show Gallery Index Page
     * @return view
     */
    public function index()
    {
        return view('admin.gallery.index')
            ->withAlbums(
                GalleryAlbum::newestFirst()
                    ->with([
                        'event' => fn ($query) => $query->withoutGlobalScopes(),
                        'coverMedia',
                        'media' => fn ($query) => $query->where('collection_name', 'images')->orderBy('order_column')->limit(1),
                    ])
                    ->withCount(['media as images_count' => fn ($query) => $query->where('collection_name', 'images')])
                    ->paginate(20)
            )
        ;
    }
    
    /**
     * Show Gallery Page
     * @return view
     */
    public function show(GalleryAlbum $album)
    {
        return view('admin.gallery.show')
            ->withAlbum($album)
            ->withImages($album->getMedia('images'))
            ->withCover($album->getAlbumCover())
        ;
    }
    
    /**
     * Store Gallery to DB
     * @param  Request $request
     * @return Redirect
     */
    public function store(Request $request)
    {
        $rules = [
            'name'          => 'required',
            'description'   => 'required'
        ];
        $messages = [
            'name.required'         => 'Name is required',
            'description.required'  => 'Description is required'
        ];
        $this->validate($request, $rules, $messages);

        $album              = new GalleryAlbum();
        $album->name        = $request->name;
        $album->description = $request->description;

        if (!$album->save()) {
            Session::flash('alert-danger', 'Cannot save Gallery!');
            return Redirect::to('admin/gallery');
        }

        Session::flash('alert-success', 'Successfully saved Gallery!');
        return Redirect::to('admin/gallery/' . $album->slug);
    }
    
    /**
     * Update Gallery
     * @param  GalleryAlbum           $album
     * @param  Request                $request
     * @return Redirect
     */
    public function update(GalleryAlbum $album, Request $request)
    {
        $rules = [
            'name'          => 'filled',
            'description'   => 'filled',
            'status'        => 'in:draft,published',
        ];
        $messages = [
            'name.filled'           => 'Name cannot be empty',
            'description.filled'    => 'Description cannot be empty',
            'status.in'             => 'Status must be draft or published',
        ];
        $this->validate($request, $rules, $messages);

        if (isset($request->name)) {
            $album->name        = $request->name;
        }

        if (isset($request->description)) {
            $album->description = $request->description;
        }

        if (isset($request->status)) {
            $album->status      = $request->status;
        }

        if (isset($request->event_id)) {
            $album->event_id    = $request->event_id;
        }

        if (!$album->save()) {
            Session::flash('alert-danger', 'Cannot update Gallery!');
            return Redirect::back();
        }

        Session::flash('alert-success', 'Successfully updated Gallery!');
        return Redirect::back();
    }

    /**
     * Delete Gallery
     * @param  GalleryAlbum $album
     * @return Redirect
     */
    public function destroy(GalleryAlbum $album)
    {
        if (!$album->delete()) {
            Session::flash('alert-danger', 'Cannot delete Gallery!');
            return Redirect::back();
        }

        Session::flash('alert-success', 'Successfully deleted Gallery!');
        return Redirect::to('admin/gallery');
    }

    /**
     * Upload Image to Gallery
     * @param  GalleryAlbum $album
     * @param  Request      $request
     * @return Redirect
     */
    public function uploadImage(GalleryAlbum $album, Request $request)
    {
        // A missing images key means nothing was chosen, or every file was
        // dropped by PHP (e.g. bigger than upload_max_filesize)
        $rules = [
            'images'    => 'required|array',
            'images.*'  => 'required|file|image|mimes:jpeg,png,gif,webp',
        ];
        $messages = [
            'images.required' => 'Choose at least one image to upload',
            'images.array'    => 'Choose at least one image to upload',
            'images.*.required' => 'An image did not upload, it may be too large (max ' . ini_get('upload_max_filesize') . ')',
            'images.*.file'     => 'An image did not upload, it may be too large (max ' . ini_get('upload_max_filesize') . ')',
            'images.*.uploaded' => 'An image did not upload, it may be too large (max ' . ini_get('upload_max_filesize') . ')',
            'images.*.image' => 'Gallery Image must be of Image type',
            'images.*.mimes' => 'Gallery Image must be a JPEG, PNG, GIF or WebP',
        ];
        $this->validate($request, $rules, $messages);

        $fileAdders = $album->addMultipleMediaFromRequest(['images'])
            ->each(function ($fileAdder) {
                $fileAdder->toMediaCollection('images');
            });

        Session::flash('alert-success', 'Upload successful! Processing images please wait!');
        return Redirect::to('admin/gallery/' . $album->slug);
    }

    /**
     * Upload a single image to a gallery album, for the browser-side bulk
     * uploader. One request per file keeps big albums clear of post_max_size
     * and max_file_uploads, and a bad file only fails itself.
     *
     * @param  GalleryAlbum $album
     * @param  Request      $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function uploadFile(GalleryAlbum $album, Request $request)
    {
        $rules = [
            'image' => 'required|file|image|mimes:jpeg,png,gif,webp|max:20480',
        ];
        $messages = [
            'image.required'    => 'Choose an image to upload',
            'image.file'        => 'The image did not upload, it may be too large',
            'image.uploaded'    => 'The image did not upload, it may be too large',
            'image.image'       => 'Gallery Image must be of Image type',
            'image.mimes'       => 'Gallery Image must be a JPEG, PNG, GIF or WebP',
            'image.max'         => 'Gallery Image must be no larger than 20 MB',
        ];
        $this->validate($request, $rules, $messages);

        $media = $album->addMediaFromRequest('image')
            ->toMediaCollection('images');

        return response()->json([
            'id'        => $media->id,
            'file_name' => $media->file_name,
        ], 201);
    }

    /**
     * Delete Image from Gallery
     * @param  GalleryAlbum     $album
     * @param  Media            $image
     * @return Redirect
     */
    public function destroyImage(GalleryAlbum $album, Media $image)
    {
        if ($image->model_type !== $album->getMorphClass() || $image->model_id != $album->id) {
            abort(404);
        }
        $wasCover = $album->isAlbumCover($image);
        if (!$image->delete()) {
            Session::flash('alert-danger', 'Cannot delete Image!');
            return Redirect::back();
        }

        if ($wasCover) {
            $album->setAlbumCover(null);
        }

        Session::flash('alert-success', 'Successfully deleted Image!');
        return Redirect::back();
    }

    /**
     * Use an image as the album's thumbnail on the public gallery
     * @param  GalleryAlbum     $album
     * @param  Media            $image
     * @return Redirect
     */
    public function setCover(GalleryAlbum $album, Media $image)
    {
        if (!$album->ownsImage($image)) {
            abort(404);
        }
        $album->setAlbumCover($image->id);

        Session::flash('alert-success', 'Thumbnail updated!');
        return Redirect::to('admin/gallery/' . $album->slug);
    }

    /**
     * Go back to using the album's first image as its thumbnail
     * @param  GalleryAlbum     $album
     * @return Redirect
     */
    public function resetCover(GalleryAlbum $album)
    {
        $album->setAlbumCover(null);

        Session::flash('alert-success', 'Thumbnail reset to the first image!');
        return Redirect::to('admin/gallery/' . $album->slug);
    }

    /**
     * Ingest images from upload dir
     * @param  GalleryAlbum      $album
     * @return Redirect
     */
    public function ingestImages(GalleryAlbum $album)
    {
        ProcessUploadedImages::dispatch($album);
        Session::flash('alert-info', 'Upload Started! Please check back in a while...');
        return Redirect::to('admin/gallery/' . $album->slug);
    }
}
