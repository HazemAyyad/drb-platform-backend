<?php

namespace App\Services\Platform;

use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

/** Existing controller enforces note ownership and collaborator view/edit rights. */
final class NotesWorkspace
{
    public static function action(Request $request): ?string
    {
        $route = $request->method().' '.$request->path();
        if (preg_match('~^GET api/notes(?:/users|/[1-9][0-9]{0,17})?$~D', $route)) {
            return 'notes_read';
        }
        if (preg_match('~^(?:POST api/notes(?:/[1-9][0-9]{0,17}/(?:sharing|attachments))?|PUT api/notes/[1-9][0-9]{0,17}|DELETE api/notes/[1-9][0-9]{0,17}(?:/attachments/[1-9][0-9]{0,17})?)$~D', $route)) {
            return 'notes_write';
        }

        return null;
    }

    public function authorize(Request $request): void
    {
        if (self::action($request) === null || ! in_array($request->user()?->type, ['admin', 'employee'], true)) {
            throw new TenantAccessDenied('notes_staff_required');
        }
    }

    public static function upload(Request $request): bool
    {
        return $request->isMethod('POST') && (bool) preg_match('~^api/notes/[1-9][0-9]{0,17}/attachments$~D', $request->path());
    }
}
