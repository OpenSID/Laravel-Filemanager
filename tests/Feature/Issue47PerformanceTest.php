<?php

namespace OpenSID\LaravelFilemanager\Tests\Feature;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\UploadedFile;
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
    public function multi_file_upload_cannot_exceed_total_size(): void
    {
        $this->allowAllFilemanagerAbilities();
        config(['filemanager.max_total_size' => 1]); // 1 MB

        $png = UploadedFile::fake()->image('x.png', 10, 10)->getContent().str_repeat("\0", 700 * 1024);

        $response = $this->post(route('filemanager.upload'), ['fldr' => '', 'files' => [
            UploadedFile::fake()->createWithContent('a.png', $png),
            UploadedFile::fake()->createWithContent('b.png', $png),
        ]]);

        $response->assertOk();
        Storage::disk('filemanager')->assertExists('a.png');
        Storage::disk('filemanager')->assertMissing('b.png');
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
