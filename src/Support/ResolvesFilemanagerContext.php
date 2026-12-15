<?php

namespace OpenSID\LaravelFilemanager\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Session;

/**
 * Reads the calling module's slug that DialogController stashed in the
 * session (see its resolveContext()) so ajax_calls.php/execute.php/
 * upload.php — which never receive ?modul=... directly — can still pass
 * the right context into Gate::allows('filemanager.*', $context) checks.
 */
trait ResolvesFilemanagerContext
{
    protected function filemanagerContext(): ?string
    {
        return Session::get('filemanager.context');
    }

    protected function filemanagerUser(): ?Authenticatable
    {
        return Auth::guard(config('filemanager.guard'))->user();
    }

    protected function filemanagerAllows(string $ability): bool
    {
        return Gate::forUser($this->filemanagerUser())->allows($ability, $this->filemanagerContext());
    }

    protected function filemanagerAuthorize(string $ability): void
    {
        Gate::forUser($this->filemanagerUser())->authorize($ability, $this->filemanagerContext());
    }
}
