<?php

namespace OpenSID\LaravelFilemanager\Tests\Feature;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use OpenSID\LaravelFilemanager\Services\FileContentValidator;
use OpenSID\LaravelFilemanager\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class Issue45SecurityTest extends TestCase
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
}
