<?php

namespace OpenSID\LaravelFilemanager\Tests\Feature;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use OpenSID\LaravelFilemanager\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class Issue46BugFixesTest extends TestCase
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
    public function rename_file_rejects_directory_target(): void
    {
        $this->allowAllFilemanagerAbilities();
        Storage::disk('filemanager')->makeDirectory('folder_a');

        $response = $this->post(route('filemanager.execute'), [
            'action' => 'rename_file',
            'path' => 'folder_a',
            'name' => 'folder_b',
        ]);

        $response->assertOk();
        $this->assertSame(trans('filemanager::filemanager.File_Not_Found'), $response->getContent());
        Storage::disk('filemanager')->assertExists('folder_a');
    }

    #[Test]
    public function upload_rejects_malformed_content_range_bounds(): void
    {
        $this->allowAllFilemanagerAbilities();
        config(['filemanager.extensions.image' => ['jpg']]);

        $tmp = (string) tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, str_repeat('A', 100));
        $chunk = new UploadedFile($tmp, 'bad.jpg', 'image/jpeg', null, true);

        $response = $this->call('POST', route('filemanager.upload'), ['fldr' => ''], [], ['files' => [$chunk]], [
            'HTTP_Content-Range' => 'bytes 0-500/200',
        ]);

        $response->assertOk();
        $this->assertSame(trans('filemanager::filemanager.wrong path'), $response->json('files.0.error'));
        Storage::disk('filemanager')->assertMissing('bad.jpg');
    }

    #[Test]
    public function dialog_uses_normalized_base_folder_in_home_and_back_links(): void
    {
        $this->allowAllFilemanagerAbilities();

        config([
            'filesystems.disks.filemanager.root' => storage_path('framework/testing/disks/filemanager/media'),
            'filemanager.base_folder' => 'media',
        ]);

        Storage::disk('filemanager')->makeDirectory('artikel');

        $response = $this->get(route('filemanager.dialog', ['fldr' => 'artikel']));

        $response->assertOk();
        $response->assertSee('?fldr="', false);
        $response->assertDontSee('?fldr=media"', false);
    }
}
