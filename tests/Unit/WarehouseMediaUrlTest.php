<?php

namespace Tests\Unit;

use App\Models\Warehouse\Image;
use App\Models\Warehouse\Pdf;
use Tests\TestCase;

class WarehouseMediaUrlTest extends TestCase
{
    public function test_warehouse_media_urls_use_laravel_configuration(): void
    {
        config()->set('services.megabag.base_url', 'https://warehouse.example.test/megabag/');

        $image = new Image(['file_path' => '/uploads/products/part.webp']);
        $pdf = new Pdf(['file_path' => '/uploads/datasheets/part.pdf']);

        $this->assertSame('https://warehouse.example.test/megabag/uploads/products/part.webp', $image->url);
        $this->assertSame('https://warehouse.example.test/megabag/uploads/datasheets/part.pdf', $pdf->url);
    }
}
