<?php

namespace OpenSID\LaravelFilemanager\Tests\Feature;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use OpenSID\LaravelFilemanager\Support\FilemanagerConfig;
use OpenSID\LaravelFilemanager\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class SecurityHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('filemanager');
        Storage::fake('filemanager_thumbs');

        $this->actingAsUser();
        $this->allowAllFilemanagerAbilities();
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/filemanager-chunks'));

        parent::tearDown();
    }

    #[Test]
    public function the_access_gate_receives_the_module_context_from_the_session(): void
    {
        $received = [];
        Gate::define('filemanager.access', function ($user = null, ?string $context = null) use (&$received) {
            $received[] = $context;

            return $context === 'artikel';
        });

        $this->withSession(['filemanager.context' => 'artikel'])
            ->get(route('filemanager.dialog'))
            ->assertOk();

        $this->assertSame(['artikel'], array_slice($received, 0, 1));

        $this->withSession(['filemanager.context' => 'lain'])
            ->get(route('filemanager.dialog'))
            ->assertForbidden();
    }

    #[Test]
    public function hidden_names_match_case_insensitively_and_ignore_trailing_dots_and_spaces(): void
    {
        $config = new FilemanagerConfig;

        foreach (['.htaccess', '.HTACCESS', '.htaccess.', '.htaccess ', 'INDEX.HTML', 'index.html.'] as $name) {
            $this->assertTrue($config->isHiddenFile($name), $name);
        }

        $this->assertFalse($config->isHiddenFile('htaccess.txt'));
        $this->assertFalse($config->isHiddenFile('foto.jpg'));
    }

    #[Test]
    public function a_protective_file_cannot_be_deleted_through_a_case_variant_of_its_name(): void
    {
        $this->allowAllFilemanagerAbilities();
        Storage::disk('filemanager')->put('.htaccess', 'Require all denied');

        $this->post(route('filemanager.execute'), ['action' => 'delete_file', 'path' => '.HTACCESS'])->assertOk();
        $this->post(route('filemanager.execute'), ['action' => 'delete_files', 'paths' => ['.htaccess.']])->assertOk();

        Storage::disk('filemanager')->assertExists('.htaccess');
    }

    #[Test]
    public function create_folder_and_create_file_refuse_a_containing_folder_that_does_not_exist(): void
    {
        $this->allowAllFilemanagerAbilities();
        config(['filemanager.text_editing_enabled' => true]);

        $this->post(route('filemanager.execute'), ['action' => 'create_folder', 'path' => 'tidak/ada', 'name' => 'baru'])->assertOk();
        $this->post(route('filemanager.execute'), ['action' => 'create_file', 'path' => 'tidak/ada', 'name' => 'a.txt', 'new_content' => 'x'])->assertOk();

        Storage::disk('filemanager')->assertMissing('tidak');
    }

    #[Test]
    public function paste_refuses_a_destination_folder_that_does_not_exist(): void
    {
        $this->allowAllFilemanagerAbilities();
        Storage::disk('filemanager')->put('a.jpg', 'x');
        session(['filemanager.clipboard' => ['path' => 'a.jpg', 'action' => 'copy']]);

        $this->post(route('filemanager.execute'), ['action' => 'paste_clipboard', 'path' => 'tujuan/baru'])->assertOk();

        Storage::disk('filemanager')->assertMissing('tujuan');
        Storage::disk('filemanager')->assertExists('a.jpg');
    }

    #[Test]
    public function an_out_of_order_chunk_is_rejected_without_destroying_the_staging_file(): void
    {
        config(['filemanager.extensions' => array_merge(config('filemanager.extensions'), ['archive' => ['zip']])]);

        $first = $this->chunk('part.zip', "PK\x03\x04".str_repeat('A', 1020), 'bytes 0-1023/4096');
        $first->assertOk();

        $staging = glob(storage_path('app/filemanager-chunks/*'));
        $this->assertCount(1, $staging);

        // Retried/duplicated request that starts at the wrong offset.
        $retry = $this->chunk('part.zip', str_repeat('B', 1024), 'bytes 2048-3071/4096');
        $this->assertArrayHasKey('error', $retry->json('files.0'));

        $this->assertSame($staging, glob(storage_path('app/filemanager-chunks/*')));
        $this->assertSame(1024, filesize($staging[0]));
    }

    #[Test]
    public function new_chunked_uploads_are_refused_once_the_staging_cap_is_reached(): void
    {
        config([
            'filemanager.extensions' => array_merge(config('filemanager.extensions'), ['archive' => ['zip']]),
            'filemanager.max_staging_files' => 2,
        ]);

        $this->chunk('a.zip', "PK\x03\x04".str_repeat('A', 1020), 'bytes 0-1023/4096')->assertOk();
        $this->chunk('b.zip', "PK\x03\x04".str_repeat('A', 1020), 'bytes 0-1023/4096')->assertOk();

        $third = $this->chunk('c.zip', "PK\x03\x04".str_repeat('A', 1020), 'bytes 0-1023/4096');

        $this->assertSame(trans('filemanager::filemanager.too_many_uploads'), $third->json('files.0.error'));
        $this->assertCount(2, glob(storage_path('app/filemanager-chunks/*')));
    }

    #[Test]
    public function one_user_cannot_use_up_the_staging_allowance_of_others(): void
    {
        config([
            'filemanager.extensions' => array_merge(config('filemanager.extensions'), ['archive' => ['zip']]),
            'filemanager.max_staging_files_per_user' => 1,
        ]);
        $content = "PK\x03\x04".str_repeat('A', 1020);

        $this->chunk('a.zip', $content, 'bytes 0-1023/4096')->assertOk();
        $second = $this->chunk('b.zip', $content, 'bytes 0-1023/4096');

        $this->assertSame(trans('filemanager::filemanager.too_many_uploads'), $second->json('files.0.error'));

        $this->actingAsUser()->id = 2;
        $other = $this->chunk('b.zip', $content, 'bytes 0-1023/4096');

        $this->assertArrayNotHasKey('error', $other->json('files.0'));
        $this->assertCount(2, glob(storage_path('app/filemanager-chunks/*')));
    }

    #[Test]
    public function the_default_image_pixel_limit_fits_a_128mb_memory_limit(): void
    {
        $this->assertLessThanOrEqual(12_000_000, (new FilemanagerConfig)->maxImagePixels());
    }

    #[Test]
    public function harden_refuses_to_run_when_the_disk_root_is_the_application_root(): void
    {
        config([
            'filemanager.base_folder' => '',
            'filesystems.disks.filemanager.root' => base_path(),
        ]);

        $this->assertSame(1, Artisan::call('filemanager:harden'));
        $this->assertStringContainsString('berakar di base_path()', Artisan::output());
    }

    protected function chunk(string $name, string $content, string $range): TestResponse
    {
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, $content);
        $file = new UploadedFile($tmp, $name, 'application/zip', null, true);

        return $this->call('POST', route('filemanager.upload'), ['fldr' => ''], [], ['files' => [$file]], [
            'HTTP_Content-Range' => $range,
        ]);
    }
}
