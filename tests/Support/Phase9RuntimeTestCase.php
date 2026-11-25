<?php

namespace Tests\Support;

use App\Tenancy\Runtime\IntegrationConnections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

abstract class Phase9RuntimeTestCase extends Phase8CustomerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform_runtime.enabled', true);
        config()->set('platform_runtime.environment', 'testing');
        config()->set('platform_runtime.external_delivery_enabled', false);
        foreach ($this->stores as $key => $store) {
            $this->anchors[$key]->exec('CREATE TABLE _retail_platform_identity (store_uuid TEXT, resource_uuid TEXT)');
            $statement = $this->anchors[$key]->prepare('INSERT INTO _retail_platform_identity VALUES(?,?)');
            $statement->execute([$store->id, (string) Str::uuid()]);
            $this->anchors[$key]->exec('CREATE TABLE runtime_markers (id INTEGER PRIMARY KEY, value TEXT)');
            $this->anchors[$key]->exec("INSERT INTO runtime_markers VALUES(1,'".$key."')");
            DB::connection('platform')->table('platform_runtime_stores')->insert([
                'store_id' => $store->id, 'enabled' => true, 'tasks' => json_encode(['online-store:purge-checkout-attempts']),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    protected function firebase(string $key = 'a'): void
    {
        app(IntegrationConnections::class)->save($this->stores[$key]->id, 'fcm', [
            'project_id' => 'project-'.$key.'-testing',
            'service_account' => ['type' => 'service_account', 'project_id' => 'project-'.$key.'-testing',
                'private_key' => '-----BEGIN PRIVATE KEY----- synthetic-test-only', 'client_email' => 'sender@example.test'],
        ], true);
    }

    protected function pushApp(string $key = 'a', string $kind = 'customer'): string
    {
        $id = (string) Str::uuid();
        DB::connection('platform')->table('platform_push_apps')->insert([
            'id' => $id, 'store_id' => $kind === 'customer' ? $this->stores[$key]->id : null,
            'environment' => 'testing', 'audience' => $kind, 'platform' => 'android',
            'application_id' => 'com.example.'.($kind === 'customer' ? $key : 'admin'),
            'firebase_project_id' => 'project-'.$key.'-testing', 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    protected function device(string $key = 'a', array $replace = []): array
    {
        return array_replace(['installation_id' => (string) Str::uuid(), 'application_id' => 'com.example.'.$key,
            'platform' => 'android', 'token' => 'synthetic-fcm-token-'.$key.'-'.Str::uuid()], $replace);
    }
}
