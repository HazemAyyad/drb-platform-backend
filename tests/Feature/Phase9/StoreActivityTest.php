<?php

namespace Tests\Feature\Phase9;

use App\Models\Platform\Organization;
use App\Models\Platform\Plan;
use App\Services\Platform\OrganizationRegistration;
use App\Services\Platform\StoreActivity;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\Phase8MemoryTestCase;

final class StoreActivityTest extends Phase8MemoryTestCase
{
    public function test_only_allowed_stores_receive_a_preview_workspace(): void
    {
        $store = $this->stores['a'];
        $store->update(['business_type' => 'restaurant']);
        $this->assertSame('legacy', StoreActivity::workspace($store));
        config()->set([
            'platform.activity_preview_enabled' => true,
            'platform.activity_preview_store_ids' => [$store->id],
        ]);
        $this->assertSame('restaurant', StoreActivity::workspace($store));
        $this->assertSame('legacy', StoreActivity::workspace($this->stores['b']));
        config()->set('platform.storefront_legacy_link_store_id', $store->id);
        $this->assertSame('legacy', StoreActivity::workspace($store));
    }

    public function test_verified_registration_preserves_the_activity_preference(): void
    {
        config()->set([
            'platform_account_mail.organization_signup_plan_code' => Plan::sole()->code,
            'tenant_operations.enabled' => true,
            'tenant_operations.host' => 'localhost',
            'tenant_operations.username' => 'fixture',
            'tenant_operations.password' => 'fixture',
        ]);
        $mailer = \Mockery::mock(\App\Tenancy\Runtime\AccountMail::class);
        $mailer->shouldReceive('ready')->andReturnTrue();
        $this->app->instance(\App\Tenancy\Runtime\AccountMail::class, $mailer);

        $registration = app(OrganizationRegistration::class);
        $id = $registration->start([
            'email' => 'new-shop@example.test',
            'owner_name' => 'Test owner',
            'organization_name' => 'Test company',
            'password' => 'sample-password-12',
            'preferred_business_type' => 'supermarket',
        ], '127.0.0.1');
        $row = DB::connection('platform')->table('organization_registrations')->where('id', $id);
        $code = Crypt::decryptString($row->value('encrypted_code'));
        $row->update(['status' => 'sent']);
        $registration->verify($id, $code, '127.0.0.1');

        $this->assertSame('supermarket', Organization::where('name', 'Test company')->sole()->preferred_business_type);
    }
}
