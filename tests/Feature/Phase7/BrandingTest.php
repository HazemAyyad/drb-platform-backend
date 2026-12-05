<?php

namespace Tests\Feature\Phase7;

use App\Models\Platform\PlatformAuditLog;
use App\Models\Platform\StoreBranding;
use App\Services\Platform\Branding;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Phase3\TenantRuntimeTest;

class BrandingTest extends TenantRuntimeTest
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        if ((new \ReflectionMethod($this, $this->name()))->getDeclaringClass()->getName() === self::class) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.19.'.random_int(0, 250).'.'.random_int(1, 250)]);
        }
    }

    private function login(): string
    {
        return $this->postJson('/api/platform/auth/login', ['email' => $this->owner->email,
            'password' => 'disposable-password'])->assertOk()->json('platform_token');
    }

    private function body(array $overrides = []): array
    {
        return array_replace(['expected_version' => 1, 'display_name' => 'متجر الاختبار A',
            'primary_color' => '#00796B', 'secondary_color' => '#172B4D',
            'customized' => true, 'invoice_label' => 'متجر الاختبار - الاسم التجاري'], $overrides);
    }

    public function test_picker_uses_the_store_profile_logo_without_changing_public_branding(): void
    {
        $response = $this->withToken($this->login())->getJson('/api/platform/stores')->assertOk();
        $response->assertJsonPath('stores.0.branding.logo_base64',
            base64_encode(file_get_contents(resource_path('branding/store-picker/store-a.png'))));
        $response->assertJsonPath('stores.1.branding', null);
        $this->withoutHeader('Authorization')->getJson('/api/platform/public/stores/store-a/branding')->assertOk()
            ->assertJsonPath('branding.logo_base64', null);
    }

    public function test_default_brand_preserves_doctor_bike_and_never_opens_a_tenant_database(): void
    {
        StoreBranding::create(['store_id' => $this->stores['a']->id, 'display_name' => 'Old provisioned name']);
        $this->queries = [];
        $response = $this->getJson('/api/platform/public/stores/store-a/branding')->assertOk()
            ->assertJsonPath('branding.primary_color', Branding::PRIMARY)
            ->assertJsonPath('branding.customized', false)
            ->assertJsonPath('branding.splash_policy', 'preserve_original');
        $this->assertSame(['branding'], array_keys($response->json()));
        $this->assertArrayNotHasKey('connection_config', $response->json('branding'));
        foreach ($this->queries as $query) {
            $this->assertSame('platform', $query['connection']);
        }
    }

    public function test_owner_updates_only_its_store_versions_etags_and_audit(): void
    {
        $token = $this->login();
        $url = '/api/platform/stores/'.$this->stores['a']->id.'/branding';
        $this->withToken($token)->patchJson($url, $this->body())->assertOk()->assertJsonPath('branding.version', 2);
        $this->withToken($token)->getJson($url)->assertOk()->assertJsonPath('branding.display_name', 'متجر الاختبار A');
        $this->withToken($token)->getJson('/api/platform/stores')->assertOk()
            ->assertJsonPath('stores.0.display_name', 'متجر الاختبار A')
            ->assertJsonPath('stores.1.display_name', 'Store b');
        $a = $this->withoutHeader('Authorization')->getJson('/api/platform/public/stores/store-a/branding')->assertOk();
        $this->withHeader('If-None-Match', $a->headers->get('ETag'))->getJson('/api/platform/public/stores/store-a/branding')->assertStatus(304);
        $this->withoutHeader('If-None-Match')->getJson('/api/platform/public/stores/store-b/branding')
            ->assertOk()->assertJsonPath('branding.customized', false);
        $this->withToken($token)->patchJson($url, $this->body())->assertStatus(409)->assertJsonPath('code', 'branding_version_conflict');
        $this->assertSame(1, PlatformAuditLog::where('action', 'branding.updated')->count());
    }

    public function test_manager_and_nonmember_cannot_write_or_read_private_branding(): void
    {
        $this->memberships['b']->update(['role' => 'manager']);
        $token = $this->login();
        $url = '/api/platform/stores/'.$this->stores['b']->id.'/branding';
        $this->withToken($token)->getJson($url)->assertOk();
        $this->withToken($token)->patchJson($url, $this->body())->assertForbidden();
        $this->memberships['b']->delete();
        $this->withToken($token)->getJson($url)->assertForbidden();
        $this->withToken($this->tokens['a'])->patchJson('/api/platform/stores/'.$this->stores['a']->id.'/branding', $this->body())->assertUnauthorized();
    }

    public function test_colors_images_and_arbitrary_urls_are_validated(): void
    {
        $token = $this->login();
        $url = '/api/platform/stores/'.$this->stores['a']->id.'/branding';
        foreach ([['primary_color' => '#FFFFFF'], ['secondary_color' => '#CCCCCC'],
            ['primary_color' => 'red'], ['logo_base64' => base64_encode('<svg onload="alert(1)"/>')],
            ['logo_base64' => 'https://dr-bike.shop/logo.png']] as $bad) {
            $this->withToken($token)->patchJson($url, $this->body($bad))->assertUnprocessable();
        }
        $image = imagecreatetruecolor(4, 4);
        imagealphablending($image, false);
        imagesetpixel($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);
        $logo = base64_encode(ob_get_clean());
        imagedestroy($image);
        $this->withToken($token)->patchJson($url, $this->body(['logo_base64' => $logo]))
            ->assertOk()->assertJsonPath('branding.version', 2);
        $this->assertNotEmpty(StoreBranding::first()->logo_base64);
        $this->withToken($token)->getJson('/api/platform/stores')->assertOk()
            ->assertJsonPath('stores.0.branding.logo_base64', StoreBranding::first()->logo_base64)
            ->assertJsonPath('stores.1.branding', null);
        $normalized = imagecreatefromstring(base64_decode(StoreBranding::first()->logo_base64));
        $this->assertSame(127, imagecolorsforindex($normalized, imagecolorat($normalized, 0, 0))['alpha']);
        imagedestroy($normalized);
        $this->withToken($token)->patchJson($url, $this->body(['expected_version' => 2, 'remove_logo' => true]))
            ->assertOk()->assertJsonPath('branding.logo_base64', null);
    }

    public function test_suspended_store_cannot_reuse_a_public_etag(): void
    {
        $etag = $this->getJson('/api/platform/public/stores/store-a/branding')->assertOk()->headers->get('ETag');
        $this->stores['a']->forceFill(['status' => 'suspended'])->save();
        $this->withHeader('If-None-Match', $etag)->getJson('/api/platform/public/stores/store-a/branding')->assertForbidden();
        $this->getJson('/api/platform/public/stores/missing-store/branding')->assertNotFound();
    }

    public function test_failed_audit_rolls_back_branding_update(): void
    {
        $token = $this->login();
        Event::listen('eloquent.creating: '.PlatformAuditLog::class, function ($audit): void {
            if ($audit->action === 'branding.updated') {
                throw new \RuntimeException('synthetic audit failure');
            }
        });
        $this->withToken($token)->patchJson('/api/platform/stores/'.$this->stores['a']->id.'/branding', $this->body())->assertStatus(500);
        $this->assertNull(StoreBranding::where('store_id', $this->stores['a']->id)->first());
    }
}
