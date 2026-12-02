<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Services\MediaUploadService;

class CommonUse extends Controller
{
    public static function handleImageUpdate(
        Request $request,
        string $field,
        string $path,
        array $currentFiles = [],
        ?array $allowedMimes = null,
    ): array
{
    $finalFiles = [];
    $keepFiles = [];
    $newFiles = [];

    // 1. Handle keeping existing images from request (they come as URLs or filenames)
    $requestItems = $request->input($field, []);
    foreach ($requestItems as $item) {
        if (is_string($item)) {
            $filename = basename(config('platform.mode') === 'platform' ? (parse_url($item, PHP_URL_PATH) ?? '') : $item);
            if (in_array($filename, $currentFiles)) {
                $keepFiles[] = $filename;
            } elseif (config('platform.mode') === 'platform' && str_contains($item, '/ImportedAssets/')) {
                foreach ($currentFiles as $current) {
                    if (app(\App\Services\Platform\ImportedMedia::class)->reference($path.'/'.$current, $field) === 'ImportedAssets/'.$filename) {
                        $keepFiles[] = $current;
                        break;
                    }
                }
            }
        }
    }

    // 2. Upload new files if any
    if ($request->hasFile($field)) {
        foreach ($request->file($field) as $file) {
            if ($file instanceof \Illuminate\Http\UploadedFile) {
                $imageName = app(MediaUploadService::class)->storePublic(
                    $file,
                    $path,
                    $allowedMimes ?? MediaUploadService::imageMimes(),
                );
                $newFiles[] = $imageName;
            }
        }
    }

    // 3. Delete removed files from filesystem
    $removedFiles = array_diff($currentFiles, $keepFiles);
    foreach ($removedFiles as $oldFile) {
        // Copies/recurrences can share a proof. Private retention removes only
        // unreferenced files later, after the database transaction commits.
        if (config('platform.mode') === 'platform') continue;
        $filePath = public_path($path . '/' . $oldFile);
        if (file_exists($filePath)) {
            unlink($filePath);
        }
    }

    // 4. Merge kept + new
    $finalFiles = array_merge($keepFiles, $newFiles);

    return $finalFiles;
}
}
