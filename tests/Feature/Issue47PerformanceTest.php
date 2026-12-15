<?php

namespace OpenSID\LaravelFilemanager\Tests\Feature;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Storage;
use OpenSID\LaravelFilemanager\Services\FileContentValidator;
use OpenSID\LaravelFilemanager\Services\FilesystemManager;
use OpenSID\LaravelFilemanager\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class Issue47PerformanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('filemanager');
        Storage::fake('filemanager_thumbs');

        $this->actingAsUser();
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    #[Test]
    public function directory_stats_memoizes_and_invalidates_on_mutations(): void
    {
        $files = app(FilesystemManager::class);
        $files->put('a.txt', 'hello');

        $first = $files->directoryStats('');
        $this->assertSame([5, 1, 0], $first);

        $files->put('b.txt', 'world!');
        $second = $files->directoryStats('');
        $this->assertSame([11, 2, 0], $second);

        $files->deleteFile('a.txt');
        $third = $files->directoryStats('');
        $this->assertSame([6, 1, 0], $third);
    }

    #[Test]
    public function content_validator_returns_rejected_dimensions_when_pixel_limit_exceeded(): void
    {
        config([
            'filemanager.extensions.image' => ['png'],
            'filemanager.max_image_pixels' => 100,
        ]);

        $tmp = (string) tempnam(sys_get_temp_dir(), 'dim');
        imagepng(imagecreatetruecolor(20, 20), $tmp); // 400 pixels > 100

        $validator = new FileContentValidator;
        $this->assertSame(FileContentValidator::REJECTED_DIMENSIONS, $validator->rejectionReason($tmp, 'png'));

        @unlink($tmp);
    }

    #[Test]
    public function grid_renders_lazy_loading_on_thumbnails(): void
    {
        $this->allowAllFilemanagerAbilities();
        Storage::disk('filemanager')->put('photo.jpg', 'img');

        $response = $this->get(route('filemanager.dialog'));

        $response->assertOk();
        $response->assertSee('loading="lazy"', false);
    }
}
