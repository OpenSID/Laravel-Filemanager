<?php

namespace OpenSID\LaravelFilemanager\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use OpenSID\LaravelFilemanager\Jobs\GenerateThumbnail;
use OpenSID\LaravelFilemanager\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Images that reached the disk without the upload route (FTP, restore, other
 * modules) get their thumbnail when the folder is listed.
 */
class ThumbnailBackfillTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('filemanager');
        Storage::fake('filemanager_thumbs');

        $this->actingAsUser();
        $this->allowAllFilemanagerAbilities();
    }

    #[Test]
    public function listing_a_folder_creates_missing_thumbnails(): void
    {
        $this->putImage('album/foto.jpg');

        $response = $this->get(route('filemanager.dialog', ['fldr' => 'album']));

        $response->assertOk();
        Storage::disk('filemanager_thumbs')->assertExists('album/foto.jpg');
        $response->assertSee(Storage::disk('filemanager_thumbs')->url('album/foto.jpg'), false);
    }

    #[Test]
    public function the_number_of_thumbnails_per_listing_is_limited(): void
    {
        config(['filemanager.thumbnail_backfill_limit' => 2]);
        $this->putImage('a.jpg');
        $this->putImage('b.jpg');
        $this->putImage('c.jpg');

        $this->get(route('filemanager.dialog'))->assertOk();
        $this->assertCount(2, Storage::disk('filemanager_thumbs')->files());

        $this->get(route('filemanager.dialog'))->assertOk();
        $this->assertCount(3, Storage::disk('filemanager_thumbs')->files());
    }

    #[Test]
    public function an_unreadable_image_does_not_use_up_the_limit_again(): void
    {
        config(['filemanager.thumbnail_backfill_limit' => 1]);
        Storage::disk('filemanager')->put('z-rusak.jpg', 'bukan gambar');
        $this->putImage('a.jpg');

        // Default order is by name, descending: the broken file comes first.
        $this->get(route('filemanager.dialog'))->assertOk();
        $this->get(route('filemanager.dialog'))->assertOk();

        Storage::disk('filemanager_thumbs')->assertExists('a.jpg');
        Storage::disk('filemanager_thumbs')->assertMissing('z-rusak.jpg');
    }

    #[Test]
    public function a_zero_limit_disables_the_backfill(): void
    {
        config(['filemanager.thumbnail_backfill_limit' => 0]);
        $this->putImage('foto.jpg');

        $this->get(route('filemanager.dialog'))->assertOk();

        Storage::disk('filemanager_thumbs')->assertMissing('foto.jpg');
    }

    #[Test]
    public function queued_thumbnails_are_dispatched_once(): void
    {
        Queue::fake();
        config(['filemanager.thumbnail_queue' => true]);
        $this->putImage('foto.jpg');

        $this->get(route('filemanager.dialog'))->assertOk();
        $this->get(route('filemanager.dialog'))->assertOk();

        Queue::assertPushed(GenerateThumbnail::class, 1);
    }

    private function putImage(string $path): void
    {
        Storage::disk('filemanager')->put($path, UploadedFile::fake()->image(basename($path), 300, 200)->getContent());
    }
}
