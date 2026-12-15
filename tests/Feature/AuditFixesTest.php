<?php

namespace OpenSID\LaravelFilemanager\Tests\Feature;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use OpenSID\LaravelFilemanager\Services\FileContentValidator;
use OpenSID\LaravelFilemanager\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class AuditFixesTest extends TestCase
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
    public function require_context_blocks_null_context_when_access_level_is_configured(): void
    {
        config([
            'filemanager.permissions.access' => 'b',
            'filemanager.permissions.require_context' => true,
        ]);

        $this->assertFalse(Gate::allows('filemanager.access', null));
    }

    #[Test]
    public function duplicate_file_enforces_max_total_size(): void
    {
        $this->allowAllFilemanagerAbilities();
        config([
            'filemanager.max_total_size' => 1, // 1 MB
            'filemanager.extensions.image' => ['jpg'],
        ]);

        // 700 KB file: duplicating it would reach 1.4 MB > 1 MB.
        Storage::disk('filemanager')->put('photo.jpg', str_repeat('A', 700 * 1024));

        $response = $this->post(route('filemanager.execute'), [
            'action' => 'duplicate_file',
            'path' => 'photo.jpg',
            'name' => 'photo_copy',
        ]);

        $response->assertOk();
        $this->assertSame(
            trans('filemanager::filemanager.max_total_size_reached', ['size' => 1]),
            $response->getContent()
        );
        Storage::disk('filemanager')->assertMissing('photo_copy.jpg');
    }

    #[Test]
    public function paste_copy_enforces_max_total_size(): void
    {
        $this->allowAllFilemanagerAbilities();
        config([
            'filemanager.max_total_size' => 1, // 1 MB
            'filemanager.extensions.image' => ['jpg'],
        ]);

        Storage::disk('filemanager')->makeDirectory('dest');
        Storage::disk('filemanager')->put('photo.jpg', str_repeat('A', 700 * 1024));

        $this->post(route('filemanager.ajax'), [
            'action' => 'copy_cut',
            'sub_action' => 'copy',
            'path' => 'photo.jpg',
        ])->assertOk();

        $response = $this->post(route('filemanager.execute'), [
            'action' => 'paste_clipboard',
            'path' => 'dest',
        ]);

        $response->assertOk();
        $this->assertSame(
            trans('filemanager::filemanager.max_total_size_reached', ['size' => 1]),
            $response->getContent()
        );
        Storage::disk('filemanager')->assertMissing('dest/photo.jpg');
    }

    #[Test]
    public function content_validator_rejects_mismatched_image_type(): void
    {
        config(['filemanager.extensions.image' => ['jpg', 'png']]);

        $tmp = (string) tempnam(sys_get_temp_dir(), 'mismatch');
        imagepng(imagecreatetruecolor(16, 16), $tmp);

        $validator = new FileContentValidator;
        $this->assertSame(FileContentValidator::REJECTED_SIGNATURE, $validator->rejectionReason($tmp, 'jpg'));
        $this->assertNull($validator->rejectionReason($tmp, 'png'));

        @unlink($tmp);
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
