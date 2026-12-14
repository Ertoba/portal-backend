<?php

namespace Tests\Unit;

use App\Http\Resources\Vendor\Item\CategoryResource;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

class VendorCategoryCountResourceTest extends TestCase
{
    public function test_counts_are_identical_for_current_and_older_apps(): void
    {
        $category = (object) [
            'id' => 10, 'name' => 'ტელეფონის აქსესუარები', 'slug' => 'accessories',
            'image_full_url' => null, 'parent_id' => 0, 'priority' => 1, 'featured' => 0,
            'products_count' => 18, 'childs_count' => 4,
        ];
        $result = (new CategoryResource($category))->toArray(Request::create('/'));
        $this->assertSame(18, $result['products_count']);
        $this->assertSame(18, $result['items_count']);
        $this->assertSame(4, $result['childs_count']);
        $this->assertSame(4, $result['childes_count']);
    }
}
