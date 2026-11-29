<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Services\Platform\EmployeePrivateMedia;
use Illuminate\Http\Request;

final class EmployeePrivateMediaController extends Controller
{
    public function show(Request $request, EmployeePrivateMedia $media): mixed
    {
        return $media->read($request);
    }
}
