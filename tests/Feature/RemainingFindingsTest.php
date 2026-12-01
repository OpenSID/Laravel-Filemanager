<?php

namespace OpenSID\LaravelFilemanager\Tests\Feature;

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use OpenSID\LaravelFilemanager\Services\FileContentValidator;
use OpenSID\LaravelFilemanager\Services\FilesystemManager;
use OpenSID\LaravelFilemanager\Services\ThumbnailGenerator;
use OpenSID\LaravelFilemanager\Support\FilemanagerConfig;
use OpenSID\LaravelFilemanager\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class RemainingFindingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('filemanager', ['url' => 'http://localhost/storage']);
        Storage::fake('filemanager_thumbs', ['url' => 'http://localhost/thumbs']);
    }

    #[Test]
    public function a_folder_containing_a_symbolic_link_can_still_be_listed(): void
    {
        $this->actingAsUser();
        $this->allowAllFilemanagerAbilities();
        Storage::disk('filemanager')->put('ada.jpg', 'x');

        $root = rtrim(Storage::disk('filemanager')->path(''), '/\\');
        $outside = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fmo'.uniqid();
        mkdir($outside);
        $link = $root.DIRECTORY_SEPARATOR.'tautan';

        if (! @symlink($outside, $link)) {
            @rmdir($outside);
            $this->markTestSkipped('Symbolic links are not available on this system.');
        }

        try {
            $names = array_column(app(FilesystemManager::class)->list(''), 'name');

            $this->assertContains('ada.jpg', $names);
            $this->assertNotContains('tautan', $names);
        } finally {
            @unlink($link);
            @rmdir($outside);
        }
    }

    #[Test]
    public function the_configured_guard_decides_who_is_a_guest(): void
    {
        if (version_compare(app()->version(), '11.0.0', '<')) {
            $this->markTestSkipped('withoutMiddleware() does not skip the auth alias before Laravel 11.');
        }

        config([
            'auth.guards.admin' => ['driver' => 'session', 'provider' => 'users'],
            'filemanager.guard' => 'admin',
        ]);
        $this->withoutMiddleware(Authenticate::class);
        $this->allowAllFilemanagerAbilities();

        // Signed in on the default guard only: not an admin as far as the filemanager is concerned.
        $this->actingAsUser();
        $this->get(route('filemanager.dialog'))->assertStatus(401);

        // Signed in on the configured guard only.
        Auth::guard('web')->logout();
        Auth::guard('admin')->setUser($this->actingAsUser());
        Auth::guard('web')->forgetUser();
        $this->get(route('filemanager.dialog'))->assertOk();
    }

    #[Test]
    public function the_application_root_warning_is_logged_when_the_filemanager_is_used_not_at_boot(): void
    {
        Cache::flush();
        Log::spy();
        config(['filemanager.base_folder' => '', 'filesystems.disks.filemanager.root' => base_path()]);

        Log::shouldNotHaveReceived('warning');

        $this->actingAsUser();
        $this->allowAllFilemanagerAbilities();
        $this->get(route('filemanager.dialog'));
        $this->get(route('filemanager.dialog'));

        Log::shouldHaveReceived('warning')->once();
    }

    #[Test]
    public function only_a_front_controller_segment_is_removed_from_urls(): void
    {
        $this->assertSame('https://desa.test/media/a.jpg', FilemanagerConfig::withoutIndexPhp('https://desa.test/index.php/media/a.jpg'));
        $this->assertSame('https://desa.test', FilemanagerConfig::withoutIndexPhp('https://desa.test/index.php'));
        $this->assertSame('https://desa.test/media/index.php.jpg', FilemanagerConfig::withoutIndexPhp('https://desa.test/media/index.php.jpg'));
        $this->assertSame('https://desa.test/a/index.php/b', FilemanagerConfig::withoutIndexPhp('https://desa.test/a/index.php/b'));
    }

    #[Test]
    public function the_validator_tells_a_wrong_signature_from_hidden_content(): void
    {
        config(['filemanager.extensions' => array_merge(config('filemanager.extensions'), ['archive' => ['zip']])]);
        $validator = new FileContentValidator;
        $path = tempnam(sys_get_temp_dir(), 'val');

        file_put_contents($path, 'not a zip at all');
        $this->assertSame(FileContentValidator::REJECTED_SIGNATURE, $validator->rejectionReason($path, 'zip'));

        file_put_contents($path, "PK\x03\x04".'<?php system($_GET["x"]); ?>'.str_repeat(' ', 40));
        $this->assertSame(FileContentValidator::REJECTED_CONTENT, $validator->rejectionReason($path, 'zip'));

        file_put_contents($path, "PK\x03\x04".str_repeat("\x00", 64));
        $this->assertNull($validator->rejectionReason($path, 'zip'));

        @unlink($path);
    }

    #[Test]
    public function an_upload_with_hidden_script_content_gets_the_dangerous_content_message(): void
    {
        $this->actingAsUser();
        $this->allowAllFilemanagerAbilities();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        config(['filemanager.extensions' => array_merge(config('filemanager.extensions'), ['archive' => ['zip']])]);

        $tmp = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, "PK\x03\x04".'<?php system($_GET["x"]); ?>'.str_repeat(' ', 40));
        $file = new UploadedFile($tmp, 'x.zip', 'application/zip', null, true);

        $response = $this->call('POST', route('filemanager.upload'), ['fldr' => ''], [], ['files' => [$file]]);

        $this->assertSame(trans('filemanager::filemanager.file_dangerous'), $response->json('files.0.error'));
    }

    #[Test]
    public function a_stale_thumbnail_is_removed_when_crop_cannot_rebuild_it(): void
    {
        $this->actingAsUser();
        $this->allowAllFilemanagerAbilities();
        $this->withoutMiddleware(VerifyCsrfToken::class);

        $png = UploadedFile::fake()->image('a.png', 40, 40)->getContent();
        Storage::disk('filemanager')->put('a.png', $png);
        Storage::disk('filemanager_thumbs')->put('a.png', 'STALE');

        $this->mock(ThumbnailGenerator::class, function ($mock) {
            $mock->shouldReceive('make')->andReturn(false);
        });

        $this->post(route('filemanager.execute'), [
            'action' => 'crop_image',
            'path' => 'a.png',
            'image_data' => 'data:image/png;base64,'.base64_encode($png),
        ])->assertOk();

        Storage::disk('filemanager_thumbs')->assertMissing('a.png');
    }

    #[Test]
    public function csrf_is_enforced_on_the_execute_route_outside_of_the_test_bypass(): void
    {
        $this->actingAsUser();
        $this->allowAllFilemanagerAbilities();

        // VerifyCsrfToken skips verification whenever the app environment is "testing".
        $this->app['env'] = 'production';

        $this->post(route('filemanager.execute'), ['action' => 'create_folder', 'path' => '', 'name' => 'x'])
            ->assertStatus(419);

        $this->withSession(['_token' => 'abc'])
            ->post(route('filemanager.execute'), ['_token' => 'abc', 'action' => 'create_folder', 'path' => '', 'name' => 'x'])
            ->assertOk();

        Storage::disk('filemanager')->assertExists('x');
    }

    #[Test]
    public function a_get_cannot_change_the_clipboard_even_with_a_valid_session(): void
    {
        $this->actingAsUser();
        $this->allowAllFilemanagerAbilities();
        Storage::disk('filemanager')->put('a.jpg', 'x');

        $this->get(route('filemanager.ajax', ['action' => 'copy_cut', 'sub_action' => 'cut', 'path' => 'a.jpg']))->assertStatus(405);

        $this->assertNull(session('filemanager.clipboard'));
    }
}
