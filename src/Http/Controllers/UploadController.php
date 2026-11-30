<?php

namespace OpenSID\LaravelFilemanager\Http\Controllers;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use OpenSID\LaravelFilemanager\Exceptions\UnsafePathException;
use OpenSID\LaravelFilemanager\Services\FileContentValidator;
use OpenSID\LaravelFilemanager\Services\FilenameSanitizer;
use OpenSID\LaravelFilemanager\Services\FilesystemManager;
use OpenSID\LaravelFilemanager\Services\PathGuard;
use OpenSID\LaravelFilemanager\Services\ThumbnailGenerator;
use OpenSID\LaravelFilemanager\Support\FilemanagerConfig;
use OpenSID\LaravelFilemanager\Support\ResolvesFilemanagerContext;

/**
 * Replaces rfm/upload.php + rfm/UploadHandler.php (the 1600-line blueimp
 * jQuery-File-Upload PHP handler). Returns the same blueimp-compatible JSON
 * shape ({"files": [{name, size, url, thumbnailUrl, error?}]}) so the
 * existing jquery.fileupload-ui.js widget (unchanged) renders results as-is.
 *
 * The legacy JS bundle initialises the widget with maxChunkSize:2097152
 * (rfm/js/include.js, makeUploader()) — any file over 2MB arrives as a
 * sequence of Content-Range chunked requests, not a single upload. Since
 * that bundle is kept unmodified (see routes/filemanager.php), this
 * controller has to speak that chunk protocol: chunks are appended to a
 * local staging file keyed by folder+filename and only handed to
 * Storage/ThumbnailGenerator once the final chunk lands.
 *
 * Dropped vs. upstream: URL-based upload is only wired up if a host app
 * opts in via config('filemanager.url_upload_enabled') — it defaults to
 * false, matching this app's existing rfm/config/config.php ('url_upload'
 * was already false there), and the upload panel view doesn't render the
 * URL-upload tab unless it's enabled.
 */
class UploadController extends Controller
{
    use ResolvesFilemanagerContext;

    public function __construct(
        protected FilesystemManager $files,
        protected FilenameSanitizer $names,
        protected ThumbnailGenerator $thumbnails,
        protected FilemanagerConfig $config,
        protected FileContentValidator $contentValidator,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['files' => []]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('filemanager.upload', $this->filemanagerContext());

        try {
            $folder = trim(str_replace('\\', '/', (string) $request->input('fldr', '')), '/');

            // Strip absolute disk root / media path prefix if mistakenly passed
            $diskConfig = config('filesystems.disks.'.$this->config->disk(), []);
            $diskRoot = trim(str_replace('\\', '/', (string) ($diskConfig['root'] ?? '')), '/');
            $basePath = trim(str_replace('\\', '/', (string) base_path()), '/');
            $relativeDiskRoot = str_starts_with($diskRoot, $basePath)
                ? trim(substr($diskRoot, strlen($basePath)), '/')
                : $diskRoot;

            if ($relativeDiskRoot !== '' && str_starts_with($folder, $relativeDiskRoot)) {
                $folder = trim(substr($folder, strlen($relativeDiskRoot)), '/');
            }

            PathGuard::assertSafe($folder);
            PathGuard::assertInsideBaseFolder($folder, $this->config->baseFolder());
        } catch (UnsafePathException) {
            return response()->json(['files' => [['error' => trans('filemanager::filemanager.wrong path')]]]);
        }

        // The local Flysystem driver creates missing parent directories on
        // put(), so an upload to fldr=media/new/sub would silently create
        // folders that never got protectDirectory()'s .htaccess/index.html
        // (only makeDirectory() stamps those). Folders must be created
        // through the "new folder" action first.
        if ($folder !== '' && ! $this->files->isDirectory($folder)) {
            return response()->json(['files' => [['error' => trans('filemanager::filemanager.wrong path')]]]);
        }

        $uploaded = $request->file('files', []);
        $results = [];

        foreach ((is_array($uploaded) ? $uploaded : [$uploaded]) as $file) {
            if (! $file) {
                continue;
            }

            // A file PHP itself rejected (upload_max_filesize, partial
            // upload, no tmp dir, ...) used to be dropped from the response,
            // leaving the widget with files: [] and no reason why.
            if (! $file->isValid()) {
                $results[] = [
                    'name' => $this->names->sanitize($file->getClientOriginalName()),
                    'error' => $this->uploadErrorMessage($file),
                ];

                continue;
            }

            $results[] = $this->handleUpload($request, $file, $folder);
        }

        return response()->json(['files' => $results]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function handleUpload(Request $request, UploadedFile $file, string $folder): array
    {
        $originalName = $this->names->sanitize($file->getClientOriginalName());
        $extension = mb_strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        $type = $request->filled('type') ? (int) $request->input('type') : null;
        $allowedExtensions = $this->config->allowedExtensionsForType($type);

        if (! in_array($extension, $allowedExtensions, true) || ! $this->config->isExtensionAllowed($extension) || ! $this->config->isFilenameSafe($originalName)) {
            return ['name' => $originalName, 'error' => trans('filemanager::filemanager.wrong extension')];
        }

        $range = $this->parseContentRange($request);

        if ($range === null) {
            if ($file->getSize() > $this->config->maxUploadSizeBytes()) {
                return ['name' => $originalName, 'error' => trans('filemanager::filemanager.max_size_reached', ['size' => $this->config->maxUploadSizeMb()])];
            }

            return $this->finalize($file->getRealPath(), $originalName, $folder);
        }

        [$start, $end, $total] = $range;

        if ($total > $this->config->maxUploadSizeBytes()) {
            return ['name' => $originalName, 'error' => trans('filemanager::filemanager.max_size_reached', ['size' => $this->config->maxUploadSizeMb()])];
        }

        $stagingPath = $this->stagingPath($folder, $originalName);
        File::ensureDirectoryExists(dirname($stagingPath));

        // Chunks must arrive in order and be contiguous: the new chunk has
        // to start exactly where the staging file currently ends. This
        // stops a client from (a) piling far more bytes into staging than
        // `total` claims — an 8 MB "total" streamed as 50×8 MB chunks would
        // otherwise fill the disk — and (b) rewinding/overlapping an
        // already-validated region.
        clearstatcache(true, $stagingPath);
        $currentSize = ($start > 0 && is_file($stagingPath)) ? (int) filesize($stagingPath) : 0;

        if ($start !== $currentSize) {
            @unlink($stagingPath);

            return ['name' => $originalName, 'error' => trans('filemanager::filemanager.wrong path')];
        }

        $chunk = fopen($stagingPath, $start === 0 ? 'wb' : 'ab');
        fwrite($chunk, file_get_contents($file->getRealPath()));
        fclose($chunk);

        clearstatcache(true, $stagingPath);
        if (filesize($stagingPath) > min($total, $this->config->maxUploadSizeBytes())) {
            @unlink($stagingPath);

            return ['name' => $originalName, 'error' => trans('filemanager::filemanager.max_size_reached', ['size' => $this->config->maxUploadSizeMb()])];
        }

        if ($end + 1 < $total) {
            return ['name' => $originalName, 'size' => $end + 1];
        }

        $result = $this->finalize($stagingPath, $originalName, $folder);
        @unlink($stagingPath);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    protected function finalize(string $localPath, string $originalName, string $folder): array
    {
        $extension = mb_strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        // The filename-only checks in handleUpload() happen before a
        // chunked upload's bytes even exist locally — this is the one
        // place both the single-shot and chunked paths converge with the
        // full file on disk, so it's the only place content can actually
        // be verified against what the extension claims.
        if (! $this->contentValidator->isValidUpload($localPath, $extension)) {
            return ['name' => $originalName, 'error' => trans('filemanager::filemanager.wrong extension')];
        }

        $disk = $this->files->disk();
        $target = trim($folder.'/'.$originalName, '/');

        // uniquePath() + put() is check-then-act: two parallel uploads of
        // the same name could both see "free" and overwrite each other.
        // Serialise them per target path so the second one sees the first
        // one's file and picks the next "_N" suffix instead.
        $path = $this->withPathLock($target, function () use ($disk, $target, $localPath) {
            $path = $this->uniquePath($disk, $target);

            $stream = fopen($localPath, 'r');
            $disk->put($path, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }

            return $path;
        });

        $entry = [
            'name' => basename($path),
            'size' => filesize($localPath),
            'url' => $this->files->url($path),
        ];

        if ($this->thumbnails->isImage($path)
            && $this->thumbnails->make($this->config->disk(), $path, $this->config->thumbsDisk(), $path)
        ) {
            $entry['thumbnailUrl'] = $this->files->thumbUrl($path);
        }

        return $entry;
    }

    protected function uploadErrorMessage(UploadedFile $file): string
    {
        $key = 'filemanager::filemanager.Upload_error_messages.'.$file->getError();

        return Lang::has($key) ? trans($key) : $file->getErrorMessage();
    }

    /**
     * @return array{int, int, int}|null
     */
    protected function parseContentRange(Request $request): ?array
    {
        $header = $request->header('Content-Range');

        if (! $header || ! preg_match('/bytes\s+(\d+)-(\d+)\/(\d+)/', $header, $matches)) {
            return null;
        }

        return [(int) $matches[1], (int) $matches[2], (int) $matches[3]];
    }

    protected function stagingPath(string $folder, string $name): string
    {
        return storage_path('app/filemanager-chunks/'.sha1($folder.'|'.$name));
    }

    /**
     * Runs $callback while holding a cache lock on $path when the default
     * cache store supports atomic locks (file, redis, database, array…).
     * If the store can't lock, or the lock can't be acquired in time, the
     * callback still runs — unlocked, i.e. the pre-existing behaviour —
     * rather than failing an otherwise valid upload.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function withPathLock(string $path, callable $callback): mixed
    {
        $store = Cache::getStore();

        if (! $store instanceof LockProvider) {
            return $callback();
        }

        $lock = $store->lock('filemanager:upload:'.sha1($this->config->disk().'|'.mb_strtolower($path)), 30);

        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            return $callback();
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /**
     * Free name for $path: itself, or "name_N.ext" with the lowest free N.
     * One exists() for the common no-collision case; on a collision the
     * folder is listed once instead of probing exists() per candidate,
     * which on a remote disk (S3/FTP) was one round-trip per "_N" tried.
     */
    protected function uniquePath(Filesystem $disk, string $path): string
    {
        if (! $disk->exists($path)) {
            return $path;
        }

        $info = pathinfo($path);
        $dir = $info['dirname'] === '.' ? '' : $info['dirname'].'/';
        $extension = isset($info['extension']) ? '.'.$info['extension'] : '';

        // Compared case-insensitively so a case-insensitive disk (Windows,
        // macOS) never gets "Foto_1.jpg" when "foto_1.jpg" already exists.
        $taken = array_flip(array_map('mb_strtolower', $disk->files(rtrim($dir, '/'))));
        $i = 1;

        do {
            $candidate = "{$dir}{$info['filename']}_{$i}{$extension}";
            $i++;
        } while (isset($taken[mb_strtolower($candidate)]));

        return $candidate;
    }
}
