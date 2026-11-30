<?php

namespace App\Models;

use App\Models\Concerns\HidesFromNonAdmins;
use Illuminate\Support\Facades\Auth;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

use Cviebrock\EloquentSluggable\Sluggable;

use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class GalleryAlbum extends Model implements HasMedia
{
    use HidesFromNonAdmins;
    use Sluggable;
    use InteractsWithMedia;

    /**
     * The name of the table.
     *
     * @var string
     */
    protected $table = 'gallery_albums';


    /**
    * The attributes excluded from the model's JSON form.
    *
    * @var array
    */
    protected $hidden = array(
        'created_at',
        'updated_at'
    );

    protected static function boot()
    {
        parent::boot();
        static::addNonAdminScope('statusDraft', function (Builder $builder) {
            $builder->where('status', '!=', 'DRAFT');
        });
        static::addNonAdminScope('statusPublished', function (Builder $builder) {
            $builder->where('status', 'PUBLISHED');
        });
    }

    /*
    * Relationships
    */
    public function event()
    {
        return $this->belongsTo('App\Models\Event', 'event_id');
    }

    /**
     * The photo an admin picked as the album's thumbnail, if any
     */
    public function coverMedia()
    {
        return $this->belongsTo(Media::class, 'album_cover_id');
    }

    /*
    * Scopes
    */

    /**
     * Newest first, by the start of the album's event, or the album's own
     * created date when it has no event (event_id 0). Done in SQL so it also
     * works with pagination, and sees draft/private events for everyone.
     */
    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query
            ->orderByRaw(
                'COALESCE((SELECT events.start FROM events WHERE events.id = gallery_albums.event_id), '
                . 'gallery_albums.created_at) DESC'
            )
            ->orderByDesc('gallery_albums.id');
    }

    /**
     * Return the sluggable configuration array for this model.
     *
     * @return array
     */
    public function sluggable(): array
    {
        return [
            'slug' => [
                'source' => 'name'
            ]
        ];
    }

    /**
     * Get the route key for the model.
     *
     * @return string
     */
    public function getRouteKeyName()
    {
        return 'slug';
    }

    /**
     * Set Album Cover
     * @param int|null $imageId null goes back to the first photo
     */
    public function setAlbumCover($imageId)
    {
        $this->album_cover_id = $imageId;
        $this->save();
    }

    /**
     * Whether this media item is one of this album's photos
     */
    public function ownsImage(?Media $image): bool
    {
        return $image
            && $image->model_type === $this->getMorphClass()
            && $image->model_id == $this->id
            && $image->collection_name === 'images';
    }

    /**
     * The photo used as the album's thumbnail: the one an admin picked,
     * otherwise the first photo in the album
     * @return Media|null
     */
    public function getAlbumCover()
    {
        if ($this->album_cover_id && $this->ownsImage($this->coverMedia)) {
            return $this->coverMedia;
        }
        return $this->getFirstMedia('images');
    }

    /**
     * Whether an admin picked this photo as the thumbnail
     */
    public function isAlbumCover(Media $image): bool
    {
        return $this->album_cover_id && $this->album_cover_id == $image->id;
    }

    /**
     * Get Album Cover Path
     * @return string|null
     */
    public function getAlbumCoverImageUrl()
    {
        return $this->getAlbumCover()?->getUrl('thumb');
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this
            ->addMediaConversion('thumb')
            ->fit(Fit::Crop, 300, 300)
            ->queued();
        $this
            ->addMediaConversion('optimized')
            ->fit(Fit::Max, 2000, 2000)
            ->optimize()
            ->queued();
    }
}
