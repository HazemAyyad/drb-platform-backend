<?php

namespace App\Services\Platform;

use App\Models\Platform\PlatformAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

final class PlatformAudit
{
    public function record(string $action, ?Model $subject = null, ?array $before = null, ?array $after = null, ?string $actorId = null): void
    {
        PlatformAuditLog::create([
            'actor_id' => $actorId ?? app(PlatformApiContext::class)->user?->id ?? Auth::guard('platform')->id(),
            'action' => $action,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'before' => $this->redact($before),
            'after' => $this->redact($after),
            'ip_address' => app()->runningInConsole() && ! app()->environment('testing') ? null : request()->ip(),
        ]);
    }

    private function redact(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }
        foreach ($data as $key => $value) {
            if (preg_match('/password|token|secret|credential|database_name|connection_config/i', (string) $key)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = $this->redact($value);
            }
        }

        return $data;
    }
}
