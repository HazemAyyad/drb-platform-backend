<?php

namespace Tests\Feature\Phase8;

use Illuminate\Support\Str;
use Tests\Support\Phase8OrdersTestCase;

class GuestCartMergeTest extends Phase8OrdersTestCase
{
    public function test_explicit_merge_adds_to_existing_cart_and_retries_never_duplicate_even_after_checkout(): void
    {
        $token = $this->ready();
        $body = ['client_request_id'=>(string) Str::uuid(), 'items'=>[['listing_id'=>1,'quantity'=>3]]];
        $this->collection('POST','a','cart/merge',$token,$body)->assertOk()->assertJsonPath('cart.0.quantity',5);
        $this->collection('POST','a','cart/merge',$token,$body)->assertOk()->assertJsonPath('cart.0.quantity',5);
        $quote=$this->quote($token)->json('quote.id');
        $this->orderCall('POST','a','checkout/confirm',$token,['quote_id'=>$quote])->assertCreated();
        $this->collection('POST','a','cart/merge',$token,$body)->assertOk()->assertJsonCount(0,'cart');
        $this->assertSame(1,(int)$this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_cart_merges')->fetchColumn());
    }

    public function test_changed_retry_is_rejected_and_a_failed_batch_leaves_no_partial_lines_or_receipt(): void
    {
        $token=$this->ready();
        $id=(string) Str::uuid();
        $this->collection('POST','a','cart/merge',$token,['client_request_id'=>$id,'items'=>[['listing_id'=>1,'quantity'=>1]]])->assertOk();
        $this->collection('POST','a','cart/merge',$token,['client_request_id'=>$id,'items'=>[['listing_id'=>1,'quantity'=>2]]])->assertStatus(409);
        $this->collection('POST','a','cart/merge',$token,['client_request_id'=>(string) Str::uuid(),'items'=>[['listing_id'=>1,'quantity'=>1],['listing_id'=>999,'quantity'=>1]]])->assertNotFound();
        $this->collection('GET','a','collections',$token)->assertOk()->assertJsonPath('cart.0.quantity',3)->assertJsonCount(1,'cart');
        $this->assertSame(1,(int)$this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_cart_merges')->fetchColumn());
    }

    public function test_stock_hidden_product_duplicates_and_forged_prices_are_revalidated(): void
    {
        $token=$this->ready();
        foreach ([
            [['listing_id'=>1,'quantity'=>6]],
            [['listing_id'=>1,'quantity'=>1],['listing_id'=>1,'quantity'=>1]],
            [['listing_id'=>1,'quantity'=>1,'price'=>1]],
            [['listing_id'=>1,'quantity'=>1,'size_id'=>999,'size_color_id'=>999]],
        ] as $items) {
            $this->collection('POST','a','cart/merge',$token,['client_request_id'=>(string) Str::uuid(),'items'=>$items])->assertUnprocessable();
        }
        $this->anchors['a']->exec("UPDATE online_store_listings SET status='hidden'");
        $this->collection('POST','a','cart/merge',$token,['client_request_id'=>(string) Str::uuid(),'items'=>[['listing_id'=>1,'quantity'=>1]]])->assertNotFound();
        $this->assertSame(2,(int)$this->anchors['a']->query('SELECT quantity FROM online_store_customer_cart_lines')->fetchColumn());
        $this->assertSame(0,(int)$this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_cart_merges')->fetchColumn());
    }

    public function test_receipt_and_cart_are_isolated_between_shops_and_guests_are_denied(): void
    {
        $a=$this->ready('a'); $b=$this->ready('b');
        $body=['client_request_id'=>(string) Str::uuid(),'items'=>[['listing_id'=>1,'quantity'=>1]]];
        $this->collection('POST','a','cart/merge',null,$body)->assertUnauthorized();
        $this->collection('POST','b','cart/merge',$a,$body)->assertUnauthorized();
        $this->collection('POST','a','cart/merge',$a,$body)->assertOk()->assertJsonPath('cart.0.quantity',3);
        $this->collection('POST','b','cart/merge',$b,$body)->assertOk()->assertJsonPath('cart.0.quantity',3);
        $this->assertSame(0,(int)$this->anchors['a']->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
        $this->assertSame(0,(int)$this->anchors['a']->query('SELECT COUNT(*) FROM sales_order_items')->fetchColumn());
    }
}
