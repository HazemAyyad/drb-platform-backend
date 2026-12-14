<?php

namespace Tests\Feature;

use App\Http\Controllers\API\Bills;
use App\Services\PurchasingService;
use Illuminate\Http\Request;
use Tests\TestCase;

class PurchasePriceValidationTest extends TestCase
{
    public function test_create_and_edit_accept_only_positive_prices_and_totals(): void
    {
        $controller = app(Bills::class);
        foreach (['createBill', 'updateDraftPurchase'] as $method) {
            foreach (['0.0001', '0.59', 0.72, 1, 0, -0.01] as $price) {
                // Omit the supplier and product IDs to inspect validation without writing a bill.
                $request = Request::create('/', 'POST', [
                    'products' => [['quantity' => 1, 'purchase_price' => $price]],
                    'total' => $price,
                ]);
                $response = $method === 'createBill'
                    ? $controller->createBill($request)
                    : $controller->updateDraftPurchase($request, app(PurchasingService::class));
                $errors = json_decode($response->getContent(), true)['error'];
                $this->assertArrayHasKey('seller_id', $errors);
                foreach (['products.0.purchase_price', 'total'] as $field) {
                    $this->assertSame($price <= 0, isset($errors[$field]), "$method $field $price");
                }
            }
        }
    }
}
