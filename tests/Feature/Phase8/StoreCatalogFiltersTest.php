<?php

namespace Tests\Feature\Phase8;

use Tests\Support\Phase8StorefrontTestCase;

class StoreCatalogFiltersTest extends Phase8StorefrontTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->anchors as $key => $db) {
            $db->exec("INSERT INTO online_store_categories(id,parent_id,is_active,name_translations) VALUES(2,1,1,'{\"ar\":\"فرعي\"}'),(3,NULL,0,'{}'),(4,3,1,'{}'),(5,6,1,'{}'),(6,5,1,'{}')");
            $db->prepare('UPDATE online_store_categories SET image_path=? WHERE id=2')->execute(['tenants/'.$this->stores[$key]->id.'/public/category.png']);
            $db->exec("INSERT INTO products(id,nameAr,descriptionAr,normailPrice,wholesalePrice,stock) VALUES(2,'Second','Synthetic',50,2,0),(3,'Third','Synthetic',150,2,4)");
            foreach ([2, 3] as $id) {
                $db->exec("INSERT INTO online_store_listings(id,product_id,status,readiness_state,sort_order) VALUES($id,$id,'published','complete',$id)");
                $db->exec("INSERT INTO online_store_category_listing VALUES($id,2)");
                $db->prepare("INSERT INTO online_store_media_presentations(id,online_store_listing_id,source_type,store_media_path,is_main,is_visible) VALUES(?,?,'store_specific',?,1,1)")
                    ->execute([$id,$id,'tenants/'.$this->stores[$key]->id.'/public/item'.$id.'.png']);
            }
        }
    }

    public function test_active_tree_excludes_hidden_parent_and_cycles_and_scopes_images(): void
    {
        foreach (['a', 'b'] as $key) {
            $this->getStore($key, 'categories')->assertOk()->assertJsonCount(2, 'categories')
                ->assertJsonPath('categories.1.parent_id', 1)->assertJsonPath('categories.1.image', 'api/platform/public/stores/store-'.$key.'/media/category.png');
        }
        $this->anchors['a']->prepare('UPDATE online_store_categories SET image_path=? WHERE id=2')->execute(['tenants/'.$this->stores['b']->id.'/public/private.png']);
        $this->getStore('a', 'categories')->assertOk()->assertJsonPath('categories.1.image', '');
    }

    public function test_combined_price_stock_category_and_sort_work_in_ram_without_having_aliases(): void
    {
        $this->getStore('a', 'catalog?category_id=2&minPrice=40&maxPrice=160&availableOnly=true&sort=price_desc')->assertOk()->assertJsonCount(1,'rows')->assertJsonPath('rows.0.productId',3)->assertJsonPath('paginationInfo.totalRowsCount',1);
        $this->getStore('a', 'catalog?category_id=2&sort=price_asc&per_page=1')->assertOk()->assertJsonPath('rows.0.productId',2)->assertJsonPath('paginationInfo.hasMore',true);
        $this->getStore('a', 'catalog?category_id=2&sort=price_asc&per_page=1&page=2')->assertOk()->assertJsonPath('rows.0.productId',3);
        $this->getStore('a', 'catalog?category_id=1')->assertOk()->assertJsonCount(1,'rows');
        $this->getStore('a', 'catalog?onSale=true')->assertOk()->assertJsonCount(0,'rows');
    }

    public function test_invalid_filters_and_cross_store_selectors_fail_closed(): void
    {
        foreach (['minPrice=10&maxPrice=1','sort=sql','availableOnly=yes','minPrice=-1','q='.str_repeat('x',201),'unexpected=1'] as $query) {
            $this->getStore('a', 'catalog?'.$query)->assertUnprocessable();
        }
        $this->getStore('a', 'catalog?store_id='.$this->stores['b']->id)->assertForbidden();
    }

    public function test_tree_limit_never_returns_an_incomplete_hierarchy(): void
    {
        for ($id=10; $id<510; $id++) $this->anchors['a']->exec("INSERT INTO online_store_categories(id,is_active,name_translations) VALUES($id,1,'{}')");
        $this->getStore('a', 'categories')->assertStatus(503);
        $this->getStore('b', 'categories')->assertOk();
    }

    public function test_export_actual_synthetic_filters_and_categories(): void
    {
        $export=['synthetic'=>true,'schema_version'=>1];
        foreach (['a','b'] as $key) {
            foreach (['bootstrap','categories','catalog','catalog?category_id=2&availableOnly=true&sort=price_desc'] as $endpoint) {
                $export[$key][$endpoint]=json_decode($this->getStore($key,$endpoint)->assertOk()->getContent());
            }
        }
        if ($path=getenv('STORE_FILTERS_EXPORT')) file_put_contents($path,json_encode($export,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
    }
}
