<?php

namespace Tests\Feature;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PurchaseOrderGrUploadTest extends TestCase
{
    use RefreshDatabase;

    private function upload(array ...$rows): TestResponse
    {
        $user = User::first() ?? User::factory()->create(['username' => 'user', 'role' => 'admin']);

        return $this->actingAs($user)->postJson(route('inbound.purchase-order-upload-gr-process'), [
            'purchaseOrder' => array_map(fn($row) => [
                'purc_doc' => '4501828511',
                'sales_doc' => '988632',
                'item' => '60',
                'material' => '210-BNWX.',
                'po_item_desc' => 'PowerEdge R770 Server',
                'gr_qty' => 9,
                'customer_name' => 'PT Customer',
                'vendor_name' => 'PT Vendor',
                ...$row,
            ], $rows),
        ]);
    }

    public function test_creates_po_using_gr_qty(): void
    {
        $this->upload([], ['item' => '70', 'gr_qty' => 2, 'material' => '321-BLKP'])
            ->assertCreated()
            ->assertJsonPath('result.created', 2);

        $po = PurchaseOrder::with('customer', 'vendor')->sole();
        $this->assertSame(['PT Customer', 'PT Vendor', 'new'], [$po->customer->name, $po->vendor->name, $po->status]);
        $this->assertEquals([11, 2, 1], [$po->item_qty, $po->material_qty, $po->sales_doc_qty]);

        $detail = PurchaseOrderDetail::where('item', 60)->sole();
        $this->assertSame('210-BNWX', $detail->material);
        $this->assertSame('PT Customer', $detail->customer_name);
        $this->assertEquals([9, 0], [$detail->po_item_qty, $detail->net_order_price]);
    }

    public function test_new_po_requires_customer_and_vendor(): void
    {
        $this->upload(['customer_name' => ''])->assertStatus(422);
        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_rejects_zero_gr_qty(): void
    {
        $this->upload(['gr_qty' => 0])->assertStatus(422);
        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_reupload_increases_qty_and_reopens_finished_po(): void
    {
        $this->upload(['gr_qty' => 3]);
        PurchaseOrderDetail::query()->update(['qty_qc' => 3, 'status' => 'qc']);
        PurchaseOrder::query()->update(['status' => 'done']);

        // Customer dan vendor tidak perlu dikirim lagi untuk PO yang sudah ada.
        $this->upload(['gr_qty' => 9, 'customer_name' => null, 'vendor_name' => null])
            ->assertCreated()
            ->assertJsonPath('result.updated', 1);

        $detail = PurchaseOrderDetail::sole();
        $this->assertEquals([9, 3, 'new'], [$detail->po_item_qty, $detail->qty_qc, $detail->status]);
        $po = PurchaseOrder::sole();
        $this->assertEquals([9, 'process'], [$po->item_qty, $po->status]);
    }

    public function test_reupload_never_lowers_qty(): void
    {
        $this->upload(['gr_qty' => 9]);
        PurchaseOrder::query()->update(['status' => 'done']);

        $this->upload(['gr_qty' => 4])->assertCreated()->assertJsonPath('result.unchanged', 1);

        $this->assertEquals(9, PurchaseOrderDetail::sole()->po_item_qty);
        $this->assertSame('done', PurchaseOrder::sole()->status);
    }

    public function test_cancelled_po_is_skipped(): void
    {
        $this->upload([]);
        PurchaseOrder::query()->update(['status' => 'cancel']);

        $this->upload(['item' => '70'])->assertCreated()->assertJsonPath('result.cancelled', 1);
        $this->assertSame(1, PurchaseOrderDetail::count());
    }

    public function test_existing_lookup_returns_customer_and_vendor(): void
    {
        $this->upload([]);

        $this->postJson(route('inbound.purchase-order-upload-gr-existing'), ['purc_docs' => ['4501828511', '999']])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.customer', 'PT Customer');
    }
}
