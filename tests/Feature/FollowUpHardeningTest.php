<?php

namespace OpenSID\LaravelFilemanager\Tests\Feature;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Storage;
use OpenSID\LaravelFilemanager\Exceptions\UnsafePathException;
use OpenSID\LaravelFilemanager\Services\FilesystemManager;
use OpenSID\LaravelFilemanager\Services\PathGuard;
use OpenSID\LaravelFilemanager\Support\FilemanagerConfig;
use OpenSID\LaravelFilemanager\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class FollowUpHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('filemanager', ['url' => 'http://localhost/storage']);
        Storage::fake('filemanager_thumbs', ['url' => 'http://localhost/thumbs']);

        $this->actingAsUser();
        $this->allowAllFilemanagerAbilities();
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    #[Test]
    public function a_hidden_folder_cannot_be_browsed_or_acted_on_by_typing_its_path(): void
    {
        Storage::disk('filemanager')->put('.git/config.txt', 'secret');
        Storage::disk('filemanager')->put('.git/sub/a.jpg', 'x');

        $this->post(route('filemanager.execute'), ['action' => 'delete_file', 'path' => '.git/config.txt'])->assertOk();
        $this->post(route('filemanager.execute'), ['action' => 'delete_folder', 'path' => '.git'])->assertOk();
        $this->post(route('filemanager.download'), ['path' => '.git', 'name' => 'config.txt'])->assertStatus(400);

        Storage::disk('filemanager')->assertExists('.git/config.txt');
        Storage::disk('filemanager')->assertExists('.git/sub/a.jpg');

        $html = $this->get(route('filemanager.dialog', ['fldr' => '.git']))->assertOk()->getContent();
        $this->assertStringNotContainsString('config.txt', $html);
    }

    #[Test]
    public function a_symlink_that_points_outside_the_base_folder_is_refused(): void
    {
        $root = Storage::disk('filemanager')->path('');
        $outside = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fm-outside-'.uniqid();
        mkdir($outside);
        file_put_contents($outside.DIRECTORY_SEPARATOR.'rahasia.txt', 'x');

        $link = rtrim($root, '/\\').DIRECTORY_SEPARATOR.'link';
        $made = @symlink($outside, $link);

        // Windows without symlink privilege: a directory junction resolves the same way.
        if (! $made && DIRECTORY_SEPARATOR === '\\') {
            exec('mklink /J '.escapeshellarg($link).' '.escapeshellarg($outside).' 2>NUL');
            $made = is_dir($link);
        }

        if (! $made) {
            @unlink($outside.DIRECTORY_SEPARATOR.'rahasia.txt');
            @rmdir($outside);
            $this->markTestSkipped('Symbolic links are not available on this system.');
        }

        try {
            $this->expectException(UnsafePathException::class);
            (new FilemanagerConfig)->assertAccessiblePath('link/rahasia.txt');
        } finally {
            @unlink(rtrim($root, '/\\').DIRECTORY_SEPARATOR.'link');
            @rmdir(rtrim($root, '/\\').DIRECTORY_SEPARATOR.'link');
            @unlink($outside.DIRECTORY_SEPARATOR.'rahasia.txt');
            @rmdir($outside);
        }
    }

    #[Test]
    public function an_ordinary_nested_path_passes_the_accessibility_check(): void
    {
        Storage::disk('filemanager')->put('album/2026/foto.jpg', 'x');

        (new FilemanagerConfig)->assertAccessiblePath('album/2026/foto.jpg');
        (new FilemanagerConfig)->assertAccessiblePath('album/baru/belum-ada');

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function a_windows_drive_prefix_is_rejected_by_the_path_guard(): void
    {
        $this->assertFalse(PathGuard::isSafe('C:/Windows/win.ini'));
        $this->assertFalse(PathGuard::isSafe('media/C:/x'));
        $this->assertTrue(PathGuard::isSafe('media/album'));
    }

    #[Test]
    public function text_files_larger_than_the_edit_limit_are_refused(): void
    {
        config(['filemanager.text_editing_enabled' => true, 'filemanager.max_text_edit_size_kb' => 1]);
        Storage::disk('filemanager')->put('besar.txt', str_repeat('a', 2048));

        $this->post(route('filemanager.execute'), ['action' => 'create_file', 'path' => '', 'name' => 'baru.txt', 'new_content' => str_repeat('a', 2048)])
            ->assertSee(trans('filemanager::filemanager.file_too_large_to_edit'), false);
        $this->post(route('filemanager.execute'), ['action' => 'save_text_file', 'path' => 'besar.txt', 'new_content' => str_repeat('b', 2048)])
            ->assertSee(trans('filemanager::filemanager.file_too_large_to_edit'), false);
        $this->get(route('filemanager.ajax', ['action' => 'get_file', 'sub_action' => 'edit', 'path' => 'besar.txt']))
            ->assertSee(trans('filemanager::filemanager.file_too_large_to_edit'), false);

        Storage::disk('filemanager')->assertMissing('baru.txt');
        $this->assertSame(str_repeat('a', 2048), Storage::disk('filemanager')->get('besar.txt'));
    }

    #[Test]
    public function local_file_urls_encode_characters_that_would_break_the_link(): void
    {
        Storage::disk('filemanager')->put('a b?c%d.jpg', 'x');

        $url = app(FilesystemManager::class)->url('a b?c%d.jpg');

        $this->assertStringContainsString('a%20b%3Fc%25d.jpg', $url);
        $this->assertStringNotContainsString('?', $url);
    }

    #[Test]
    public function asset_urls_follow_app_url_when_use_app_url_is_enabled(): void
    {
        config(['app.url' => 'https://desa.example', 'filemanager.use_app_url' => true, 'filemanager.asset_version' => '']);

        $this->assertSame('https://desa.example/assets/vendor/filemanager/js/include.js', filemanager_asset('js/include.js'));
    }

    #[Test]
    public function the_routes_contain_no_closures_so_route_cache_works(): void
    {
        foreach (app('router')->getRoutes() as $route) {
            if (str_starts_with((string) $route->getName(), 'filemanager.')) {
                $this->assertIsString($route->getAction('uses'), $route->getName());
            }
        }
    }

    #[Test]
    public function a_move_onto_an_existing_target_is_refused_and_leaves_both_files(): void
    {
        Storage::disk('filemanager')->put('a.txt', 'A');
        Storage::disk('filemanager')->put('b.txt', 'B');

        $this->assertFalse(app(FilesystemManager::class)->move('a.txt', 'b.txt'));
        $this->assertFalse(app(FilesystemManager::class)->copy('a.txt', 'b.txt'));

        $this->assertSame('B', Storage::disk('filemanager')->get('b.txt'));
        $this->assertTrue(app(FilesystemManager::class)->move('a.txt', 'c.txt'));
    }
}
