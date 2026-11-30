<?php

namespace OpenSID\LaravelFilemanager\Tests\Feature;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use OpenSID\LaravelFilemanager\Http\Controllers\UploadController;
use OpenSID\LaravelFilemanager\Jobs\GenerateThumbnail;
use OpenSID\LaravelFilemanager\Services\ThumbnailGenerator;
use OpenSID\LaravelFilemanager\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;

class UploadRouteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('filemanager');
        Storage::fake('filemanager_thumbs');

        $this->actingAsUser();
        $this->allowAllFilemanagerAbilities();
        $this->withoutMiddleware(VerifyCsrfToken::class);

        config([
            'filemanager.extensions.image' => ['jpg', 'jpeg', 'png'],
            'filemanager.max_upload_size' => 8,
        ]);
    }

    #[Test]
    public function uploads_an_allowed_file_and_returns_its_url(): void
    {
        $file = UploadedFile::fake()->image('photo.jpg', 400, 300);

        $response = $this->post(route('filemanager.upload'), [
            'fldr' => '',
            'files' => [$file],
        ]);

        $response->assertOk();
        $body = $response->json();

        $this->assertArrayHasKey('files', $body);
        $this->assertSame('photo.jpg', $body['files'][0]['name']);
        $this->assertArrayHasKey('url', $body['files'][0]);

        Storage::disk('filemanager')->assertExists('photo.jpg');
    }

    #[Test]
    public function reports_the_actual_size_limit_when_a_file_is_too_large(): void
    {
        // Regression: max_size_reached used to be an untranslated stock
        // string with a raw "%d" that trans() never substitutes, so the
        // user saw the literal text "...maximale size of %d MB." instead
        // of the configured limit. 'id' is the locale OpenSID host apps
        // actually run under (config/app.php: APP_LOCALE default 'id').
        app()->setLocale('id');
        config(['filemanager.max_upload_size' => 2]);

        $file = UploadedFile::fake()->create('big.jpg', 3 * 1024)->size(3 * 1024 * 1024);

        $response = $this->post(route('filemanager.upload'), [
            'fldr' => '',
            'files' => [$file],
        ]);

        $response->assertOk();
        $error = $response->json()['files'][0]['error'];

        $this->assertStringContainsString('2', $error);
        $this->assertStringNotContainsString('%d', $error);
        $this->assertStringNotContainsString(':size', $error);
    }

    #[Test]
    public function rejects_a_disallowed_extension_without_storing_anything(): void
    {
        $file = UploadedFile::fake()->create('shell.php', 10);

        $response = $this->post(route('filemanager.upload'), [
            'fldr' => '',
            'files' => [$file],
        ]);

        $response->assertOk();
        $body = $response->json();

        $this->assertArrayHasKey('error', $body['files'][0]);
        Storage::disk('filemanager')->assertMissing('shell.php');
    }

    #[Test]
    public function rejects_a_php_webshell_disguised_as_a_jpg_even_though_the_extension_is_allowed(): void
    {
        // shell.php gets caught by the extension blacklist alone; the real
        // point of this test is that renaming it to an *allowed* extension
        // doesn't let it through — the content itself has to be validated.
        $tmp = tempnam(sys_get_temp_dir(), 'shell');
        file_put_contents($tmp, "<?php system(\$_GET['cmd']); ?>");
        $file = new UploadedFile($tmp, 'photo.jpg', 'image/jpeg', null, true);

        $response = $this->post(route('filemanager.upload'), [
            'fldr' => '',
            'files' => [$file],
        ]);

        $response->assertOk();
        $this->assertArrayHasKey('error', $response->json()['files'][0]);
        Storage::disk('filemanager')->assertMissing('photo.jpg');
    }

    #[Test]
    public function rejects_a_double_extension_that_embeds_a_blacklisted_extension(): void
    {
        $file = UploadedFile::fake()->create('shell.php.jpg', 10);

        $response = $this->post(route('filemanager.upload'), [
            'fldr' => '',
            'files' => [$file],
        ]);

        $body = $response->json();

        $this->assertArrayHasKey('error', $body['files'][0]);
        Storage::disk('filemanager')->assertMissing('shell.php.jpg');
    }

    #[Test]
    public function rejects_a_path_traversal_attempt_in_the_target_folder(): void
    {
        $file = UploadedFile::fake()->image('photo.jpg');

        $response = $this->post(route('filemanager.upload'), [
            'fldr' => '../../etc',
            'files' => [$file],
        ]);

        $response->assertOk();
        $this->assertArrayHasKey('error', $response->json()['files'][0]);
    }

    #[Test]
    public function strips_the_disk_root_prefix_from_fldr_only_on_whole_segments(): void
    {
        // Regression: a plain str_starts_with() turned 'media-extra' into '-extra'
        // when the disk root is base_path('media').
        config(['filesystems.disks.filemanager.root' => base_path('media')]);
        // Uploads only go into folders that already exist (#14).
        Storage::disk('filemanager')->makeDirectory('media-extra');
        Storage::disk('filemanager')->makeDirectory('sub');

        $this->post(route('filemanager.upload'), [
            'fldr' => 'media-extra',
            'files' => [UploadedFile::fake()->image('a.jpg')],
        ])->assertOk();

        $this->post(route('filemanager.upload'), [
            'fldr' => 'media/sub',
            'files' => [UploadedFile::fake()->image('b.jpg')],
        ])->assertOk();

        Storage::disk('filemanager')->assertExists('media-extra/a.jpg');
        Storage::disk('filemanager')->assertMissing('-extra/a.jpg');
        Storage::disk('filemanager')->assertExists('sub/b.jpg');
    }

    #[Test]
    public function a_second_upload_with_the_same_name_gets_a_unique_filename_instead_of_overwriting(): void
    {
        Storage::disk('filemanager')->put('photo.jpg', 'existing content');

        $file = UploadedFile::fake()->image('photo.jpg');

        $response = $this->post(route('filemanager.upload'), [
            'fldr' => '',
            'files' => [$file],
        ]);

        $storedName = $response->json()['files'][0]['name'];

        $this->assertNotSame('photo.jpg', $storedName);
        $this->assertSame('existing content', Storage::disk('filemanager')->get('photo.jpg'));
    }

    #[Test]
    public function a_colliding_name_gets_the_lowest_free_suffix(): void
    {
        foreach (['album/photo.jpg', 'album/photo_1.jpg', 'album/Photo_2.jpg', 'album/photo_4.jpg'] as $existing) {
            Storage::disk('filemanager')->put($existing, 'existing');
        }

        $response = $this->post(route('filemanager.upload'), [
            'fldr' => 'album',
            'files' => [UploadedFile::fake()->image('photo.jpg')],
        ]);

        // photo_2 is taken case-insensitively ("Photo_2.jpg"), so _3 is the first free one.
        $this->assertSame('photo_3.jpg', $response->json()['files'][0]['name']);
        $this->assertSame('existing', Storage::disk('filemanager')->get('album/photo_1.jpg'));
    }

    #[Test]
    public function unique_path_lists_the_folder_once_instead_of_probing_exists_per_candidate(): void
    {
        // Regression (#12): on a remote disk every exists() is a network
        // round-trip; the old loop called it once per "_N" candidate.
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->once()->with('album/photo.jpg')->andReturnTrue();
        $disk->shouldReceive('files')->once()->with('album')->andReturn(
            array_merge(['album/photo.jpg'], array_map(fn ($i) => "album/photo_{$i}.jpg", range(1, 50))),
        );

        $controller = app(UploadController::class);
        $uniquePath = (new ReflectionMethod($controller, 'uniquePath'))->getClosure($controller);

        $this->assertSame('album/photo_51.jpg', $uniquePath($disk, 'album/photo.jpg'));
    }

    #[Test]
    public function the_name_pick_and_write_run_under_a_per_path_cache_lock_that_is_released_afterwards(): void
    {
        // Regression (#12): uniquePath() + put() is check-then-act, so two
        // parallel uploads of the same name could overwrite each other.
        $key = 'filemanager:upload:'.sha1('filemanager|album/photo.jpg');

        $controller = app(UploadController::class);
        $withPathLock = (new ReflectionMethod($controller, 'withPathLock'))->getClosure($controller);

        $heldInside = $withPathLock('album/Photo.jpg', fn () => ! Cache::lock($key, 1)->get());

        $this->assertTrue($heldInside, 'a concurrent upload must not be able to take the lock meanwhile');
        $this->assertTrue(Cache::lock($key, 1)->get(), 'the lock must be released after the write');
    }

    #[Test]
    public function reassembles_a_chunked_upload_across_two_requests(): void
    {
        $bytes = "PK\x03\x04".str_repeat('A', 3 * 1024 * 1024 - 4); // 3MB, valid zip signature
        $chunk1 = substr($bytes, 0, 2 * 1024 * 1024);
        $chunk2 = substr($bytes, 2 * 1024 * 1024);

        config(['filemanager.extensions.archive' => ['zip']]);
        config(['filemanager.extensions' => array_merge(config('filemanager.extensions'), ['archive' => ['zip']])]);

        $tmp1 = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp1, $chunk1);
        $file1 = new UploadedFile($tmp1, 'bigfile.zip', 'application/zip', null, true);

        $tmp2 = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp2, $chunk2);
        $file2 = new UploadedFile($tmp2, 'bigfile.zip', 'application/zip', null, true);

        // A real browser carries its session cookie on every chunk; staging
        // is keyed by that session, so the test must do the same.
        $cookies = $this->sessionCookie(str_repeat('a', 40));

        $this->call('POST', route('filemanager.upload'), ['fldr' => ''], $cookies, ['files' => [$file1]], [
            'HTTP_Content-Range' => 'bytes 0-2097151/3145728',
        ])->assertOk();

        Storage::disk('filemanager')->assertMissing('bigfile.zip');

        $final = $this->call('POST', route('filemanager.upload'), ['fldr' => ''], $cookies, ['files' => [$file2]], [
            'HTTP_Content-Range' => 'bytes 2097152-3145727/3145728',
        ]);

        $final->assertOk();
        Storage::disk('filemanager')->assertExists('bigfile.zip');
        $this->assertSame($bytes, Storage::disk('filemanager')->get('bigfile.zip'));
    }

    #[Test]
    public function chunked_upload_rejects_chunks_whose_total_bytes_exceed_the_declared_size(): void
    {
        config(['filemanager.max_upload_size' => 8]);
        config(['filemanager.extensions.archive' => ['zip']]);
        config(['filemanager.extensions' => array_merge(config('filemanager.extensions'), ['archive' => ['zip']])]);

        // Declares total = 1 MB, then tries to stream a 2 MB chunk into staging.
        $oversized = "PK\x03\x04".str_repeat('A', 2 * 1024 * 1024);
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, $oversized);
        $file = new UploadedFile($tmp, 'bomb.zip', 'application/zip', null, true);

        $response = $this->call('POST', route('filemanager.upload'), ['fldr' => ''], [], ['files' => [$file]], [
            'HTTP_Content-Range' => 'bytes 0-2097156/1048576',
        ]);

        $response->assertOk();
        $this->assertArrayHasKey('error', $response->json()['files'][0]);
        Storage::disk('filemanager')->assertMissing('bomb.zip');
    }

    #[Test]
    public function chunked_upload_rejects_a_non_contiguous_chunk(): void
    {
        config(['filemanager.extensions.archive' => ['zip']]);
        config(['filemanager.extensions' => array_merge(config('filemanager.extensions'), ['archive' => ['zip']])]);

        // Second chunk (offset 2 MB) with no first chunk ever sent.
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, str_repeat('B', 1024));
        $file = new UploadedFile($tmp, 'gappy.zip', 'application/zip', null, true);

        $response = $this->call('POST', route('filemanager.upload'), ['fldr' => ''], [], ['files' => [$file]], [
            'HTTP_Content-Range' => 'bytes 2097152-2098175/3145728',
        ]);

        $response->assertOk();
        $this->assertArrayHasKey('error', $response->json()['files'][0]);
        Storage::disk('filemanager')->assertMissing('gappy.zip');
    }

    #[Test]
    public function reports_a_php_level_upload_error_instead_of_dropping_the_file(): void
    {
        // e.g. the file exceeded php.ini upload_max_filesize: PHP hands the
        // request an UploadedFile with an error code and no usable content.
        app()->setLocale('id');

        $tmp = tempnam(sys_get_temp_dir(), 'up');
        $file = new UploadedFile($tmp, 'big.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true);

        $response = $this->call('POST', route('filemanager.upload'), ['fldr' => ''], [], ['files' => [$file]]);

        $response->assertOk();
        $files = $response->json('files');

        $this->assertCount(1, $files);
        $this->assertSame('big.jpg', $files[0]['name']);
        $this->assertSame('The uploaded file exceeds the upload_max_filesize directive in php.ini', $files[0]['error']);
        Storage::disk('filemanager')->assertMissing('big.jpg');

        @unlink($tmp);
    }

    #[Test]
    public function rejects_an_upload_into_a_folder_that_does_not_exist(): void
    {
        // The local driver would otherwise create media/baru/sub on put(),
        // without the .htaccess/index.html that makeDirectory() stamps.
        $file = UploadedFile::fake()->image('photo.jpg');

        $response = $this->post(route('filemanager.upload'), [
            'fldr' => 'baru/sub',
            'files' => [$file],
        ]);

        $response->assertOk();
        $this->assertSame(trans('filemanager::filemanager.wrong path'), $response->json('files.0.error'));
        $this->assertFalse(Storage::disk('filemanager')->directoryExists('baru'));
    }

    #[Test]
    public function uploads_into_an_existing_subfolder(): void
    {
        Storage::disk('filemanager')->makeDirectory('album');

        $file = UploadedFile::fake()->image('photo.jpg');

        $response = $this->post(route('filemanager.upload'), [
            'fldr' => 'album',
            'files' => [$file],
        ]);

        $response->assertOk();
        $this->assertArrayNotHasKey('error', $response->json('files.0'));
        Storage::disk('filemanager')->assertExists('album/photo.jpg');
    }

    #[Test]
    public function falls_back_to_symfonys_message_for_a_locale_the_package_does_not_ship(): void
    {
        app()->setLocale('xx');

        $tmp = tempnam(sys_get_temp_dir(), 'up');
        $file = new UploadedFile($tmp, 'part.jpg', 'image/jpeg', UPLOAD_ERR_PARTIAL, true);

        $response = $this->call('POST', route('filemanager.upload'), ['fldr' => ''], [], ['files' => [$file]]);

        $this->assertStringContainsString('partially uploaded', $response->json('files.0.error'));

        @unlink($tmp);
    }

    #[Test]
    public function generates_the_thumbnail_synchronously_by_default(): void
    {
        $response = $this->post(route('filemanager.upload'), [
            'fldr' => '',
            'files' => [UploadedFile::fake()->image('sync.jpg', 400, 300)],
        ]);

        $this->assertArrayHasKey('thumbnailUrl', $response->json()['files'][0]);
        Storage::disk('filemanager_thumbs')->assertExists('sync.jpg');
    }

    #[Test]
    public function queues_the_thumbnail_when_thumbnail_queue_is_enabled(): void
    {
        // #9: thumbnail work moved out of the upload request on demand.
        Queue::fake();
        config(['filemanager.thumbnail_queue' => 'thumbnails']);

        $response = $this->post(route('filemanager.upload'), [
            'fldr' => '',
            'files' => [UploadedFile::fake()->image('queued.jpg', 400, 300)],
        ]);

        $response->assertOk();
        $this->assertArrayNotHasKey('thumbnailUrl', $response->json()['files'][0]);
        Storage::disk('filemanager')->assertExists('queued.jpg');
        Storage::disk('filemanager_thumbs')->assertMissing('queued.jpg');

        Queue::assertPushedOn('thumbnails', GenerateThumbnail::class, function (GenerateThumbnail $job) {
            return $job->sourcePath === 'queued.jpg' && $job->thumbPath === 'queued.jpg';
        });
    }

    #[Test]
    public function the_queued_thumbnail_job_writes_the_thumbnail(): void
    {
        Storage::disk('filemanager')->put('job.jpg', UploadedFile::fake()->image('job.jpg', 400, 300)->getContent());

        (new GenerateThumbnail('filemanager', 'job.jpg', 'filemanager_thumbs', 'job.jpg'))
            ->handle(app(ThumbnailGenerator::class));

        Storage::disk('filemanager_thumbs')->assertExists('job.jpg');
    }

    #[Test]
    public function a_chunk_from_another_session_cannot_continue_someone_elses_staging_file(): void
    {
        // Regression (#8): staging used to be sha1(folder|name) only, so a
        // second operator uploading the same filename into the same folder
        // appended into — and corrupted or hijacked — the first one's file.
        config(['filemanager.extensions' => array_merge(config('filemanager.extensions'), ['archive' => ['zip']])]);

        $tmp1 = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp1, "PK\x03\x04".str_repeat('A', 2 * 1024 * 1024 - 4));
        $file1 = new UploadedFile($tmp1, 'shared.zip', 'application/zip', null, true);

        $this->call('POST', route('filemanager.upload'), ['fldr' => ''], $this->sessionCookie(str_repeat('a', 40)), ['files' => [$file1]], [
            'HTTP_Content-Range' => 'bytes 0-2097151/3145728',
        ])->assertOk();

        $tmp2 = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp2, str_repeat('B', 1024 * 1024));
        $file2 = new UploadedFile($tmp2, 'shared.zip', 'application/zip', null, true);

        $response = $this->call('POST', route('filemanager.upload'), ['fldr' => ''], $this->sessionCookie(str_repeat('b', 40)), ['files' => [$file2]], [
            'HTTP_Content-Range' => 'bytes 2097152-3145727/3145728',
        ]);

        $response->assertOk();
        $this->assertArrayHasKey('error', $response->json()['files'][0]);
        Storage::disk('filemanager')->assertMissing('shared.zip');
    }

    #[Test]
    public function max_total_size_is_enforced_on_upload(): void
    {
        // Regression (#8): max_total_size existed in config but was never read.
        config(['filemanager.max_total_size' => 1]);
        Storage::disk('filemanager')->put('existing.jpg', str_repeat('x', 900 * 1024));

        $file = UploadedFile::fake()->image('photo.jpg', 400, 300)->size(200);

        $response = $this->post(route('filemanager.upload'), ['fldr' => '', 'files' => [$file]]);

        $response->assertOk();
        $this->assertArrayHasKey('error', $response->json()['files'][0]);
        Storage::disk('filemanager')->assertMissing('photo.jpg');
    }

    #[Test]
    public function max_total_size_is_checked_on_the_first_chunk_before_anything_is_staged(): void
    {
        config(['filemanager.max_total_size' => 2]);
        config(['filemanager.extensions' => array_merge(config('filemanager.extensions'), ['archive' => ['zip']])]);

        $tmp = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, "PK\x03\x04".str_repeat('A', 1024));
        $file = new UploadedFile($tmp, 'big.zip', 'application/zip', null, true);

        $response = $this->call('POST', route('filemanager.upload'), ['fldr' => ''], [], ['files' => [$file]], [
            'HTTP_Content-Range' => 'bytes 0-1027/3145728',
        ]);

        $this->assertArrayHasKey('error', $response->json()['files'][0]);
        $this->assertSame([], glob(storage_path('app/filemanager-chunks/*')) ?: []);
    }

    #[Test]
    public function an_image_over_the_pixel_limit_is_rejected_before_it_is_stored_or_thumbnailed(): void
    {
        // Image bomb (#8): a small file can declare a huge canvas; GD would
        // then fatal with out-of-memory while making the thumbnail.
        config(['filemanager.max_image_pixels' => 100 * 100]);

        $file = UploadedFile::fake()->image('huge.png', 200, 200);

        $response = $this->post(route('filemanager.upload'), ['fldr' => '', 'files' => [$file]]);

        $response->assertOk();
        $this->assertArrayHasKey('error', $response->json()['files'][0]);
        Storage::disk('filemanager')->assertMissing('huge.png');
        Storage::disk('filemanager_thumbs')->assertMissing('huge.png');
    }

    #[Test]
    public function the_upload_route_is_rate_limited(): void
    {
        $route = app('router')->getRoutes()->getByName('filemanager.upload');

        $this->assertContains(ThrottleRequests::class.':120,1', $route->gatherMiddleware());
    }

    /**
     * Encrypted session cookie pinning the request to a fixed session id,
     * the way a browser's cookie does across chunk requests.
     */
    protected function sessionCookie(string $sessionId): array
    {
        return [
            config('session.cookie') => encrypt(CookieValuePrefix::create(config('session.cookie'), app('encrypter')->getKey()).$sessionId, false),
        ];
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/filemanager-chunks'));

        parent::tearDown();
    }
}
