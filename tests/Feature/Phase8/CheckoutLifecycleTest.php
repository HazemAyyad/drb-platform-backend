<?php

namespace Tests\Feature\Phase8;

use App\Tenancy\TenantContext;
use Tests\Support\Phase8OrdersTestCase;

class CheckoutLifecycleTest extends Phase8OrdersTestCase
{
    public function test_store_closure_between_review_and_confirmation_preserves_both_shops_and_the_quote(): void
    {
        $token = $this->ready('a');
        $other = $this->ready('b');
        $store = $this->stores['a'];
        $before = $this->businessState();
        $quote = null;

        foreach (['suspended', 'subscription', 'disabled', 'maintenance'] as $reason) {
            $quote = $this->quote($token)->json('quote.id');
            match ($reason) {
                'suspended' => $store->forceFill(['status' => 'suspended'])->save(),
                'subscription' => $store->subscriptions()->update(['status' => 'expired']),
                'disabled' => $this->anchors['a']->exec('UPDATE online_store_settings SET store_enabled=0'),
                'maintenance' => $this->anchors['a']->exec('UPDATE online_store_settings SET maintenance_mode=1'),
            };
            try {
                $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertForbidden();
                $this->assertSame($before, $this->businessState(), $reason);
                $statement = $this->anchors['a']->prepare('SELECT sales_order_id FROM online_store_customer_checkout_quotes WHERE id=?');
                $statement->execute([$quote]);
                $this->assertNull($statement->fetchColumn());
                $statement->closeCursor();
                $this->assertFalse(app(TenantContext::class)->active());
                $this->orderCall('GET', 'b', 'checkout/options', $other)->assertOk();
            } finally {
                $store->forceFill(['status' => 'active'])->save();
                $store->subscriptions()->update(['status' => 'active']);
                $this->anchors['a']->exec('UPDATE online_store_settings SET store_enabled=1,maintenance_mode=0');
            }
        }

        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertCreated();
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
        $this->assertSame($before['b'], $this->businessState()['b']);
    }

    public function test_expired_session_cannot_confirm_a_saved_review_and_requires_a_fresh_session(): void
    {
        $token = $this->ready('a');
        $this->ready('b');
        $quote = $this->quote($token)->json('quote.id');
        $before = $this->businessState();
        $this->anchors['a']->exec("UPDATE online_store_customer_sessions SET expires_at='2000-01-01 00:00:00'");
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertUnauthorized();
        $this->assertSame($before, $this->businessState());
        $newSession = $this->login('a');
        $this->assertNotSame($token, $newSession);
        $this->orderCall('POST', 'a', 'checkout/confirm', $newSession, ['quote_id' => $quote])->assertCreated();
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertUnauthorized();
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
        $this->assertSame($before['b'], $this->businessState()['b']);
    }

    private function businessState(): array
    {
        $result = [];
        foreach (['a', 'b'] as $shop) {
            $pdo = $this->anchors[$shop];
            $result[$shop] = [
                'orders' => $pdo->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn(),
                'order_lines' => $pdo->query('SELECT COUNT(*) FROM sales_order_items')->fetchColumn(),
                'stock' => $pdo->query('SELECT SUM(stock) FROM products')->fetchColumn(),
                'cart_quantity' => $pdo->query('SELECT SUM(quantity) FROM online_store_customer_cart_lines')->fetchColumn(),
            ];
        }

        return $result;
    }
}
