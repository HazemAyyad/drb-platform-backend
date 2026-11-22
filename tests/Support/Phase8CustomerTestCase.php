<?php

namespace Tests\Support;

use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

abstract class Phase8CustomerTestCase extends Phase8StorefrontTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_auth_enabled', true);
        foreach ($this->stores as $key => $store) {
            Phase8CustomerSchema::create($this->anchors[$key]);
            // Apply the actual new migration, exclusively to anchored RAM PDOs.
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                (require base_path('database/migrations/2026_11_22_000001_create_online_store_customer_sessions.php'))->up();
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
        }
    }

    protected function account(array $replace = []): array
    {
        return array_replace(['email' => 'customer@example.test', 'phone_number' => '+970599000111',
            'password' => 'sample-password', 'password_confirmation' => 'sample-password'], $replace);
    }

    protected function callStore(string $key, string $action, array $body = [], ?string $token = null)
    {
        $headers = ['X-Store-ID' => $this->stores[$key]->id];
        if ($token) {
            $headers['Authorization'] = 'Bearer '.$token;
        }
        $this->flushHeaders();
        $uri = '/api/platform/customer/stores/store-'.$key.'/'.$action;

        return strtok($action, '?') === 'me' ? $this->getJson($uri, $headers) : $this->postJson($uri, $body, $headers);
    }

    protected function login(string $key = 'a'): string
    {
        return $this->callStore($key, 'login', ['email' => 'customer@example.test', 'password' => 'sample-password'])->assertOk()->json('token');
    }

    protected function create(string $key = 'a'): void
    {
        $this->callStore($key, 'register', $this->account())->assertCreated()->assertJsonPath('registered', true);
    }
}
