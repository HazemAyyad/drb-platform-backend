<?php

namespace App\Tenancy\Operations;

use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class TenantFiles
{
    public function root(string $setting): string
    {
        if (! in_array($setting, ['files_root', 'backup_root'], true)) {
            throw new OperationFailed('invalid_private_root');
        }
        $path = config('tenant_operations.'.$setting);
        if (! is_string($path)) {
            throw new OperationFailed('absolute_private_root_required');
        }
        $path = str_replace('\\', '/', $path);
        if ($path === '' || ! preg_match('~^(?:[A-Za-z]:/|/)~', $path)) {
            throw new OperationFailed('absolute_private_root_required');
        }
        // Refuse symbolic links in every existing path component.
        $current = $path;
        while ($current !== dirname($current)) {
            if (is_link($current)) {
                throw new OperationFailed('symbolic_links_not_allowed');
            }
            $current = dirname($current);
        }
        if (! is_dir($path) && ! mkdir($path, 0700, true) && ! is_dir($path)) {
            throw new OperationFailed('private_directory_unavailable');
        }
        $path = str_replace('\\', '/', realpath($path));
        $public = str_replace('\\', '/', realpath(public_path()));
        if (str_starts_with(strtolower($path).'/', strtolower($public).'/')) {
            throw new OperationFailed('public_storage_forbidden');
        }
        $otherSetting = $setting === 'files_root' ? 'backup_root' : 'files_root';
        $other = str_replace('\\', '/', (string) config('tenant_operations.'.$otherSetting));
        $other = is_dir($other) ? str_replace('\\', '/', realpath($other)) : rtrim($other, '/');
        if ($other !== '' && (str_starts_with(strtolower($path).'/', strtolower($other).'/')
            || str_starts_with(strtolower($other).'/', strtolower($path).'/'))) {
            throw new OperationFailed('tenant_and_backup_roots_must_be_separate');
        }

        return $path;
    }

    public function namespace(string $storeId): string
    {
        if (! Str::isUuid($storeId)) {
            throw new OperationFailed('invalid_store_identifier');
        }
        $path = $this->root('files_root').'/tenants/'.strtolower($storeId);
        $this->assertNoLinks($path);
        if (! is_dir($path) && ! mkdir($path, 0700, true) && ! is_dir($path)) {
            throw new OperationFailed('tenant_directory_unavailable');
        }

        return $path;
    }

    public function path(string $relative): string
    {
        return $this->within($this->namespace(app(TenantContext::class)->store()->id), $relative);
    }

    public function within(string $root, string $relative): string
    {
        if ($relative === '' || str_contains($relative, '\\') || str_contains($relative, ':') || str_contains($relative, "\0")) {
            throw new OperationFailed('invalid_relative_path');
        }
        foreach (explode('/', $relative) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new OperationFailed('invalid_relative_path');
            }
        }
        $path = $root.'/'.$relative;
        $this->assertNoLinks($path);

        return $path;
    }

    public function manifest(string $root): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $this->assertNoLinks($file->getPathname());
            if (! $file->isFile()) {
                throw new OperationFailed('unsupported_tenant_file');
            }
            $name = substr(str_replace('\\', '/', $file->getPathname()), strlen(str_replace('\\', '/', $root)) + 1);
            $this->within($root, $name);
            $files[$name] = ['sha256' => hash_file('sha256', $file->getPathname()), 'bytes' => $file->getSize()];
        }
        ksort($files);

        return $files;
    }

    public function workspace(): string
    {
        $path = $this->root('backup_root').'/.work/'.Str::uuid();
        if (! mkdir($path, 0700, true)) {
            throw new OperationFailed('private_workspace_unavailable');
        }

        return $path;
    }

    public function cleanup(string $workspace): void
    {
        $root = $this->root('backup_root').'/.work/';
        $resolved = realpath($workspace);
        if ($resolved === false || ! str_starts_with(str_replace('\\', '/', $resolved), $root)
            || ! Str::isUuid(basename($resolved))) {
            throw new OperationFailed('unsafe_workspace_cleanup');
        }
        $this->manifest($resolved);
        File::deleteDirectory($resolved);
    }

    private function assertNoLinks(string $path): void
    {
        while ($path !== dirname($path)) {
            if (is_link($path)) {
                throw new OperationFailed('symbolic_links_not_allowed');
            }
            $path = dirname($path);
        }
    }
}
