<?php

namespace App\Tenancy\Runtime;

use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Connection;

/** Expiring reminder markers in the same tenant transaction as inbox/outbox.
 *
 * The original cron log is the receipt journal. Its reserved command name and
 * hashed marker names never read or replace the original commands' log rows.
 */
final class ScheduledReminderReceipts implements Store
{
    private const COMMAND = 'platform.runtime.notification-marker';

    public function __construct(private Connection $connection, private string $storeId, private string $environment) {}

    private function query($key)
    {
        $context = app(TenantContext::class);
        if (! $context->active() || $context->store()->id !== $this->storeId
            || $context->connectionName() !== $this->connection->getName()
            || $this->connection->transactionLevel() < 1) {
            throw new OperationFailed('notification_receipt_context_required');
        }

        return $this->connection->table('cron_job_logs')->where('command_name', self::COMMAND)
            ->where('job_name', $this->getPrefix().hash('sha256', (string) $key));
    }

    public function get($key)
    {
        $row = $this->query($key)->orderByDesc('id')->first();
        if (! $row || $row->status !== 'success') {
            return null;
        }
        $payload = json_decode($row->payload, true, 32, JSON_THROW_ON_ERROR);

        return ($payload['marker_schema'] ?? null) === 1 && ($payload['expires_at'] ?? 0) > now()->timestamp
            ? ($payload['value'] ?? null) : null;
    }

    public function many(array $keys)
    {
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->get($key);
        }

        return $values;
    }

    public function put($key, $value, $seconds)
    {
        if ((! is_scalar($value) && $value !== null) || ! is_int($seconds) || $seconds < 1 || $seconds > 8 * 86400) {
            throw new OperationFailed('unsupported_notification_receipt');
        }
        $query = $this->query($key);
        $prior = (clone $query)->orderByDesc('id')->first();
        $values = ['status' => 'success', 'started_at' => now(), 'finished_at' => now(), 'duration_seconds' => 0,
            'payload' => json_encode(['marker_schema' => 1, 'expires_at' => now()->timestamp + $seconds, 'value' => $value], JSON_THROW_ON_ERROR),
            'updated_at' => now()];
        if ($prior) {
            (clone $query)->where('id', $prior->id)->update($values);
        } else {
            $this->connection->table('cron_job_logs')->insert($values + ['command_name' => self::COMMAND,
                'job_name' => $this->getPrefix().hash('sha256', (string) $key), 'created_at' => now()]);
        }

        return true;
    }

    public function putMany(array $values, $seconds)
    {
        foreach ($values as $key => $value) {
            $this->put($key, $value, $seconds);
        }

        return true;
    }

    public function forget($key)
    {
        return $this->query($key)->update(['payload' => json_encode(['marker_schema' => 1, 'expires_at' => 0]), 'updated_at' => now()]) > 0;
    }

    public function touch($key, $seconds)
    {
        $value = $this->get($key);

        return $value === null ? false : $this->put($key, $value, $seconds);
    }

    public function increment($key, $value = 1)
    {
        throw new OperationFailed('unsupported_notification_receipt');
    }

    public function decrement($key, $value = 1)
    {
        throw new OperationFailed('unsupported_notification_receipt');
    }

    public function forever($key, $value)
    {
        throw new OperationFailed('unsupported_notification_receipt');
    }

    public function flush()
    {
        throw new OperationFailed('notification_receipt_flush_forbidden');
    }

    public function getPrefix()
    {
        return 'platform:reminder:'.$this->environment.':';
    }
}
