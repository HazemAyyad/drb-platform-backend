<?php

namespace Tests\Feature\Phase8;

use Tests\Support\Phase8OrdersTestCase;

class DirectPurchaseTest extends Phase8OrdersTestCase
{
    private function direct(string $token, int $quantity = 1)
    {
        return $this->orderCall('POST','a','checkout/quote',$token,[
            'city_id'=>1,'address'=>'Synthetic street','items'=>[['listing_id'=>1,'quantity'=>$quantity]],
        ]);
    }

    public function test_direct_purchase_never_replaces_clears_or_depends_on_the_saved_cart(): void
    {
        $token=$this->ready();
        $quote=$this->direct($token)->assertOk()->assertJsonPath('quote.source','direct')->assertJsonPath('quote.subtotal',100)->json('quote.id');
        $this->collection('PUT','a','cart',$token,['listing_id'=>1,'quantity'=>4])->assertOk();
        $first=$this->orderCall('POST','a','checkout/confirm',$token,['quote_id'=>$quote])->assertCreated()->assertJsonPath('order.items.0.quantity',1);
        $this->collection('GET','a','collections',$token)->assertOk()->assertJsonPath('cart.0.quantity',4);
        $this->orderCall('POST','a','checkout/confirm',$token,['quote_id'=>$quote])->assertOk()->assertJsonPath('replayed',true)->assertJsonPath('order.id',$first->json('order.id'));
        $this->assertSame(4,(int)$this->anchors['a']->query('SELECT quantity FROM online_store_customer_cart_lines')->fetchColumn());
        $this->assertSame(1,(int)$this->anchors['a']->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
    }

    public function test_empty_cart_supports_direct_purchase_and_merchant_minimum_is_authoritative(): void
    {
        $token=$this->ready();
        $this->collection('DELETE','a','cart',$token)->assertOk();
        $this->anchors['a']->exec('UPDATE online_store_listings SET minimum_sale_quantity=5');
        $this->direct($token,4)->assertUnprocessable();
        $quote=$this->direct($token,6)->assertOk()->assertJsonPath('quote.items.0.quantity',6)->json('quote.id');
        $this->assertSame(0,(int)$this->anchors['a']->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
        $this->assertSame(0,(int)$this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_cart_lines')->fetchColumn());
        $this->orderCall('POST','a','checkout/confirm',$token,['quote_id'=>$quote])->assertCreated()->assertJsonPath('order.items.0.quantity',6);
    }

    public function test_direct_quote_is_revalidated_at_confirmation_without_cart_or_order_effects(): void
    {
        $token=$this->ready();
        $quote=$this->direct($token)->assertOk()->json('quote.id');
        $this->anchors['a']->exec('UPDATE products SET normailPrice=110');
        $this->orderCall('POST','a','checkout/confirm',$token,['quote_id'=>$quote])->assertStatus(409);
        $quote=$this->direct($token)->assertOk()->json('quote.id');
        $this->anchors['a']->exec('UPDATE online_store_listings SET minimum_sale_quantity=5');
        $this->orderCall('POST','a','checkout/confirm',$token,['quote_id'=>$quote])->assertUnprocessable();
        $this->assertSame(0,(int)$this->anchors['a']->query('SELECT COUNT(*) FROM sales_order_items')->fetchColumn());
        $this->assertSame(2,(int)$this->anchors['a']->query('SELECT quantity FROM online_store_customer_cart_lines')->fetchColumn());
    }

    public function test_invalid_or_priced_direct_intents_and_foreign_quotes_fail_closed(): void
    {
        $token=$this->ready(); $b=$this->ready('b');
        foreach ([[],[['listing_id'=>1,'quantity'=>0]],[['listing_id'=>1,'quantity'=>1,'unit_price'=>1]],
            [['listing_id'=>1,'quantity'=>1,'size_id'=>999,'size_color_id'=>999]]] as $items) {
            $this->orderCall('POST','a','checkout/quote',$token,['city_id'=>1,'address'=>'Synthetic street','items'=>$items])->assertUnprocessable();
        }
        $quote=$this->direct($token)->assertOk()->json('quote.id');
        $this->orderCall('POST','b','checkout/confirm',$b,['quote_id'=>$quote])->assertNotFound();
    }
}
