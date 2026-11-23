<?php

namespace Tests\Feature\Phase8;

use App\Http\Requests\OnlineStore\ManageListingRequest;
use Illuminate\Support\Facades\Validator;
use Tests\Support\Phase8OrdersTestCase;

class MinimumSaleQuantityTest extends Phase8OrdersTestCase
{
    public function test_default_one_and_store_specific_minimum_are_public_without_price_leaks(): void
    {
        $this->getStore('a', 'catalog')->assertOk()->assertJsonPath('rows.0.minimum_sale_quantity', 1);
        $this->anchors['a']->exec('UPDATE online_store_listings SET minimum_sale_quantity=5');
        $this->getStore('a', 'catalog')->assertOk()->assertJsonPath('rows.0.minimum_sale_quantity', 5)->assertJsonMissingPath('rows.0.wholesalePrice');
        $this->getStore('b', 'catalog')->assertOk()->assertJsonPath('rows.0.minimum_sale_quantity', 1);
    }

    public function test_four_is_rejected_and_cart_can_be_corrected_to_five_or_six(): void
    {
        $token = $this->ready();
        $this->anchors['a']->exec('UPDATE online_store_listings SET minimum_sale_quantity=5');
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id'=>1,'quantity'=>4])->assertOk()->assertJsonPath('totals.all_lines_available', false);
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['city_id'=>1,'address'=>'Synthetic street'])->assertUnprocessable();
        foreach ([5,6] as $quantity) {
            $this->collection('PUT', 'a', 'cart', $token, ['listing_id'=>1,'quantity'=>$quantity])->assertOk()->assertJsonPath('totals.all_lines_available', true);
            $this->quote($token)->assertJsonPath('quote.items.0.quantity', $quantity);
        }
        $this->assertSame(0, (int)$this->anchors['a']->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
    }

    public function test_minimum_changed_after_review_prevents_confirmation_without_side_effects(): void
    {
        $token = $this->ready();
        $quote = $this->quote($token)->json('quote.id');
        $this->anchors['a']->exec('UPDATE online_store_listings SET minimum_sale_quantity=5');
        $this->orderCall('POST','a','checkout/confirm',$token,['quote_id'=>$quote])->assertUnprocessable();
        foreach (['sales_orders','sales_order_items','document_serials'] as $table) {
            $this->assertSame(0,(int)$this->anchors['a']->query('SELECT COUNT(*) FROM '.$table)->fetchColumn());
        }
        $this->assertSame(1,(int)$this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_cart_lines')->fetchColumn());
    }

    public function test_exact_minimum_and_one_more_both_confirm_and_reserve_the_actual_quantity(): void
    {
        foreach (['a'=>5,'b'=>6] as $shop=>$quantity) {
            $token=$this->ready($shop);
            $this->anchors[$shop]->exec('UPDATE online_store_listings SET minimum_sale_quantity=5');
            $this->collection('PUT',$shop,'cart',$token,['listing_id'=>1,'quantity'=>$quantity])->assertOk();
            $quote=$this->quote($token,$shop)->json('quote.id');
            $this->orderCall('POST',$shop,'checkout/confirm',$token,['quote_id'=>$quote])->assertCreated()->assertJsonPath('order.items.0.quantity',$quantity);
            $this->assertSame($quantity,(int)$this->anchors[$shop]->query('SELECT reserved_qty FROM sales_order_items')->fetchColumn());
        }
    }

    public function test_stock_below_minimum_is_visible_but_not_purchasable_or_available_filtered(): void
    {
        $this->anchors['a']->exec('UPDATE online_store_listings SET minimum_sale_quantity=8');
        $this->getStore('a','catalog')->assertOk()->assertJsonPath('rows.0.purchasable',false)->assertJsonPath('rows.0.stock',7);
        $this->getStore('a','catalog?availableOnly=true')->assertOk()->assertJsonCount(0,'rows');
        $this->getStore('b','catalog?availableOnly=true')->assertOk()->assertJsonCount(1,'rows');
    }

    public function test_product_minimum_combines_variants_without_requiring_multiples(): void
    {
        $token=$this->ready();
        $db=$this->anchors['a'];
        $db->exec('UPDATE online_store_listings SET minimum_sale_quantity=5');
        $db->exec("INSERT INTO sizes(id,itemId,size) VALUES(1,1,'M')");
        $db->exec("INSERT INTO size_colors(id,sizeId,colorAr,normailPrice,wholesalePrice,stock) VALUES(1,1,'Black',50,12,3),(2,1,'White',50,12,4)");
        $this->collection('PUT','a','cart',$token,['listing_id'=>1,'quantity'=>0])->assertOk();
        $this->collection('PUT','a','cart',$token,['listing_id'=>1,'quantity'=>2,'size_id'=>1,'size_color_id'=>1])->assertOk()->assertJsonPath('totals.all_lines_available',false);
        $this->collection('PUT','a','cart',$token,['listing_id'=>1,'quantity'=>3,'size_id'=>1,'size_color_id'=>2])->assertOk()->assertJsonPath('totals.all_lines_available',true);
        $quote=$this->quote($token)->json('quote.id');
        $this->orderCall('POST','a','checkout/confirm',$token,['quote_id'=>$quote])->assertCreated()->assertJsonCount(2,'order.items');
        $this->assertSame(5,(int)$db->query('SELECT SUM(reserved_qty) FROM sales_order_items')->fetchColumn());
    }

    public function test_merchant_validation_rejects_invalid_minimum_without_relaxing_permission(): void
    {
        $request=new ManageListingRequest;
        $this->assertSame('Online Store Products Manage',ManageListingRequest::PERMISSION);
        $this->assertFalse($request->authorize());
        foreach ([0,-1,1000,2.5,null,'five'] as $value) {
            $this->assertTrue(Validator::make(['minimum_sale_quantity'=>$value],$request->rules())->fails());
        }
        foreach ([1,5,6,999] as $value) {
            $this->assertFalse(Validator::make(['minimum_sale_quantity'=>$value],$request->rules())->fails());
        }
    }
}
