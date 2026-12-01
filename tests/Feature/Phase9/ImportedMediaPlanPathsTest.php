<?php

namespace Tests\Feature\Phase9;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3).'/deployment/retail-staging/snapshot_media.php';

class ImportedMediaPlanPathsTest extends TestCase
{
    public function test_reference_normalization_matches_owned_source_paths_without_fetching_urls(): void
    {
        $this->assertSame('Images/example.png', \lmReference('https://dr-bike.shop/public/Images/example.png?cache=123'));
        $this->assertSame('Images/proof ٢٠٢٦.png', \lmReference('public/Images/proof%20%D9%A2%D9%A0%D9%A2%D9%A6.png'));
        $this->assertSame('Images/example.png', \lmReference('Images/example.png'));
    }

    public function test_external_hosts_filesystem_paths_and_traversal_are_not_catalog_references(): void
    {
        foreach (['https://other.example/Images/example.png', 'https://dr-bike.shop.other.example/Images/example.png',
            'file:///etc/passwd', 'ftp://dr-bike.shop/Images/example.png', 'C:/Windows/secret.png',
            'public/Images/../secret.png', 'public/Images/%2e%2e/secret.png', 'public/Images/%5csecret.png',
            'public/Images/a%00.png', 'https://dr-bike.shop'] as $value) {
            $this->assertNull(\lmReference($value));
        }
    }

    public function test_quarantine_rewrite_allowlist_is_limited_to_catalog_media_columns(): void
    {
        $fields = \lmPublicFields();
        $this->assertContains('normal_image_products.imageUrl', $fields);
        $this->assertContains('online_store_banners.image_path', $fields);
        foreach (['sales.total', 'users.password', 'incoming_checks.front_image', 'employee_details.salary',
            'products.stock', 'size_colors.quantity', 'online_store_listings.minimum_sale_quantity'] as $field) {
            $this->assertNotContains($field, $fields);
        }
    }
}
