<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\GeneralRoom;
use App\Models\GeneralRoomDetail;
use App\Models\Inventory;
use App\Models\InventoryChild;
use App\Models\InventoryChildDetail;
use App\Models\InventoryDetail;
use App\Models\InventoryHistory;
use App\Models\InventoryItem;
use App\Models\InventoryItemSN;
use App\Models\InventoryPackage;
use App\Models\InventoryPackageItem;
use App\Models\InventoryPackageItemSN;
use App\Models\InventoryParent;
use App\Models\InventoryParentDetail;
use App\Models\Outbound;
use App\Models\PackingList;
use App\Models\PackingListDetail;
use App\Models\PackingListRepack;
use App\Models\OutboundDetail;
use App\Models\OutboundDetailSN;
use App\Models\OutboundSerialNumber;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderDetail;
use App\Models\SerialNumber;
use App\Models\Storage;
use App\Services\GrRoomService;
use App\Services\PmRoomService;
use App\Services\SpareRoomService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OutboundController extends Controller
{
    protected $grRoomService;
    protected $pmRoomService;
    protected $spareRoomService;

    public function __construct(
        GrRoomService $grRoomService,
        PmRoomService $pmRoomService,
        SpareRoomService $spareRoomService
    ) {
        $this->grRoomService = $grRoomService;
        $this->pmRoomService = $pmRoomService;
        $this->spareRoomService = $spareRoomService;
    }

    public function index(Request $request): View
    {
        $outbound = Outbound::with('user', 'customer')
            ->where('type', 'outbound')
            ->when($request->query('purcDoc'), function ($query) use ($request) {
                $query->where('purc_doc', 'like', '%' . $request->query('purcDoc') . '%');
            })
            ->when($request->query('salesDoc'), function ($query) use ($request) {
                $query->where('sales_doc', 'like', '%' . $request->query('salesDoc') . '%');
            })
            ->when($request->query('client'), function ($query) use ($request) {
                $query->where('customer_id', $request->query('client'));
            })
            ->when($request->query('serialNumber'), function ($query) use ($request) {
                $query->whereHas('outboundDetail.outboundDetailSN', function ($q) use ($request) {
                    $q->where('serial_number', 'LIKE', '%' . $request->query('serialNumber') . '%');
                });
            })
            ->when($request->query('start'), function ($query) use ($request) {
                $query->whereBetween('outbound_date', [$request->query('start'), $request->query('end')]);
            })
            ->latest()
            ->paginate(10)
            ->appends([
                'start'         => $request->query('start'),
                'end'           => $request->query('end'),
                'purcDoc'       => $request->query('purcDoc'),
                'salesDoc'      => $request->query('salesDoc'),
                'client'        => $request->query('client'),
                'serialNumber'  => $request->query('serialNumber'),
            ]);

        $customer = Customer::all();

        $title = 'Outbound';
        return view('outbound.index', compact('title', 'outbound', 'customer'));
    }

    public function create(): View
    {
        $salesDoc = InventoryPackage::with('purchaseOrder', 'storage', 'purchaseOrder.customer')
            ->where('qty', '!=', 0)
            ->whereNotIn('storage_id', [2, 3, 4])
            ->get();

        $customer = Customer::all();

        $title = 'Outbound';
        return view('outbound.create', compact('title', 'customer', 'salesDoc'));
    }

    public function getItemBySalesDoc(Request $request): \Illuminate\Http\JsonResponse
    {
        $products = InventoryPackage::with('storage', 'inventoryPackageItem', 'inventoryPackageItem.purchaseOrderDetail', 'inventoryPackageItem.inventoryPackageItemSn', 'purchaseOrder')
            ->where('id', $request->get('id'))
            ->first();

        return response()->json([
            'data' => $products
        ]);
    }

    public function getItemByInventoryDetail(Request $request): \Illuminate\Http\JsonResponse
    {
        if ($request->get('type') == 'parent') {
            $product = InventoryDetail::with('purchaseOrderDetail', 'inventory.storage')->where('id', $request->get('id'))->where('type', 'parent')->first();
            $product->child = InventoryDetail::with('purchaseOrderDetail', 'inventory.storage')
                ->where('parent_id', $product->id)
                ->where('type', 'child')
                ->get();
        } else {
            $product = InventoryDetail::with('purchaseOrderDetail', 'inventory.storage')
                ->where('id', $request->get('idChild'))
                ->where('type', 'child')
                ->first();
        }

        return response()->json([
            'data' => $product
        ]);
    }

    public function getItemByProduct(Request $request): \Illuminate\Http\JsonResponse
    {
        $products = [];
        $inventoryParent = InventoryParent::where('id', $request->get('id'))->first();
        $storage = Storage::where('id', $inventoryParent->storage_id)->first();

        $parent = DB::table('inventory_parent_detail')
            ->leftJoin('purchase_order_detail', 'purchase_order_detail.id', '=', 'inventory_parent_detail.purchase_order_detail_id')
            ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
            ->where('inventory_parent_detail.inventory_parent_id', $request->get('id'))
            ->select([
                'inventory_parent_detail.id',
                'purchase_order_detail.sales_doc',
                'purchase_order_detail.material',
                'purchase_order_detail.po_item_desc',
                'purchase_order_detail.prod_hierarchy_desc',
                'inventory_parent_detail.product_id',
                'inventory_parent_detail.qty',
                'purchase_order_detail.id AS purchase_order_detail_id',
                'purchase_order_detail.item',
                'purchase_order.purc_doc'
            ])
            ->get();

        foreach ($parent as $item) {
            $serialNumber = SerialNumber::where('inventory_parent_detail_id', $item->id)
                ->where('qty', '!=', 0)
                ->get();

            $products[] = [
                'id'            => $item->id,
                'sales_doc'     => $item->sales_doc,
                'material'      => $item->material,
                'po_item_desc'  => $item->po_item_desc,
                'prod_hierarchy' => $item->prod_hierarchy_desc,
                'qty'           => $item->qty,
                'qty_select'    => $item->qty,
                'type'          => 'parent',
                'purchase_order_detail_id' => $item->purchase_order_detail_id,
                'pa_number'     => $inventoryParent->pa_reff_number ?? $inventoryParent->pa_number,
                'item'          => $item->item,
                'purc_doc'      => $item->purc_doc,
                'storage'       => $storage->id == 1 ? '-' : ($storage->raw . ' - ' . $storage->area . ' - ' . $storage->rak . ' - ' . $storage->bin),
                'storage_id'    => $storage->id,
                'serial_number' => $serialNumber,
                'sn_select'     => [],
                'inventory_parent_id'   => $inventoryParent->id,
                'inventory_parent_detail_id' => $item->id,
                'product_id'    => $item->product_id
            ];
        }

        $child = DB::table('inventory_child')
            ->leftJoin('inventory_child_detail', 'inventory_child.id', '=', 'inventory_child_detail.inventory_child_id')
            ->leftJoin('purchase_order_detail', 'purchase_order_detail.id', '=', 'inventory_child_detail.purchase_order_detail_id')
            ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
            ->where('inventory_child.inventory_parent_id', $request->get('id'))
            ->select([
                'inventory_child.id AS child_id',
                'inventory_child_detail.id AS child_detail_id',
                'purchase_order_detail.sales_doc',
                'purchase_order_detail.material',
                'purchase_order_detail.po_item_desc',
                'purchase_order_detail.prod_hierarchy_desc',
                'inventory_child_detail.qty',
                'purchase_order_detail.id AS purchase_order_detail_id',
                'purchase_order_detail.item',
                'purchase_order.purc_doc',
                'inventory_child_detail.product_id'
            ])
            ->get();
        foreach ($child as $item) {
            $serialNumber = SerialNumber::where('inventory_child_detail_id', $item->child_detail_id)
                ->where('qty', '!=', 0)
                ->get();

            $products[] = [
                'id'            => $item->child_detail_id,
                'sales_doc'     => $item->sales_doc,
                'material'      => $item->material,
                'po_item_desc'  => $item->po_item_desc,
                'prod_hierarchy' => $item->prod_hierarchy_desc,
                'qty'           => $item->qty,
                'qty_select'    => $item->qty,
                'type'          => 'child',
                'purchase_order_detail_id' => $item->purchase_order_detail_id,
                'pa_number'     => $inventoryParent->pa_reff_number ?? $inventoryParent->pa_number,
                'item'          => $item->item,
                'purc_doc'      => $item->purc_doc,
                'storage'       => $storage->id == 1 ? '-' : ($storage->raw . ' - ' . $storage->area . ' - ' . $storage->rak . ' - ' . $storage->bin),
                'storage_id'    => $storage->id,
                'serial_number' => $serialNumber,
                'sn_select'     => [],
                'inventory_parent_id'   => $inventoryParent->id,
                'child_id'          => $item->child_id,
                'child_detail_id'   => $item->child_detail_id,
                'product_id'    => $item->product_id
            ];
        }

        return response()->json([
            'data' => $products
        ]);
    }

    public function store(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('outbound')->info('Outbound Store Process Started', ['user_id' => Auth::id()]);

            $products = $request->post('products');
            $customerId = $request->post('customerId');
            $customer = $customerId ? Customer::find($customerId) : null;

            if (!$customer) {
                return response()->json([
                    'status' => false,
                    'message' => 'Customer non-existent or not selected'
                ]);
            }

            if (empty($products)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Product list cannot be empty'
                ]);
            }

            $qty_item = 0;
            $qty = 0;
            $salesDocs = [];

            $deliveryNoteNumber = $request->post('deliveryNoteNumber');
            if (empty($deliveryNoteNumber)) {
                $deliveryNoteNumber = $this->generateDeliveryNoteNumber();
            }

            $outbound = Outbound::create([
                'customer_id'   => $customer->id,
                'purc_doc'      => $products[0]['purcDoc'] ?? '',
                'sales_docs'    => json_encode([]),
                'outbound_date' => $request->post('deliveryDate'),
                'number'        => 'INV-' . date('ymdHis') . str_pad(rand(0, 999), 3, '0', STR_PAD_LEFT),
                'qty_item'      => 0,
                'qty'           => 0,
                'type'          => 'outbound',
                'status'        => 'outbound',
                'deliv_loc'     => $request->post('delivLocation'),
                'deliv_dest'    => $request->post('deliveryDest'),
                'delivery_date' => $request->post('deliveryDate'),
                'delivery_note_number' => $deliveryNoteNumber,
                'ntt_dn'        => $request->post('nttDn'),
                'koli'          => $request->post('koli'),
                'created_by'    => Auth::id()
            ]);

            foreach ($products as $product) {
                $prodDisable = (int)($product['disable'] ?? 1);
                $prodQtySelect = (int)($product['qtySelect'] ?? 0);
                $prodQty = (int)($product['qty'] ?? 0);
                if ($prodDisable === 0 && $prodQtySelect > 0 && $prodQtySelect <= $prodQty) {
                    // Insert Outbound Detail
                    $outboundDetail = OutboundDetail::create([
                        'outbound_id'               => $outbound->id,
                        'inventory_package_item_id' => $product['inventoryPackageItemId'],
                        'qty'                       => $product['qtySelect'],
                    ]);

                    $serialNumber = [];
                    $snBulkData = [];
                    $snBulkIds = [];
                    $now = now();
                    foreach ($product['serialNumber'] ?? [] as $sn) {
                        $snBulkData[] = [
                            'outbound_detail_id'        => $outboundDetail->id,
                            'inventory_package_item_id' => $product['inventoryPackageItemId'],
                            'serial_number'             => $sn['serialNumber'],
                            'created_at'                => $now,
                            'updated_at'                => $now,
                        ];
                        $snBulkIds[] = $sn['id'];
                        $serialNumber[] = $sn['serialNumber'];
                    }

                    // Bulk insert OutboundDetailSN
                    if (!empty($snBulkData)) {
                        OutboundDetailSN::insert($snBulkData);
                    }

                    // Bulk update InventoryPackageItemSN → qty = 0
                    if (!empty($snBulkIds)) {
                        InventoryPackageItemSN::whereIn('id', $snBulkIds)
                            ->where('inventory_package_item_id', $product['inventoryPackageItemId'])
                            ->update(['qty' => 0]);
                    }

                    // Decrement Stock
                    InventoryPackage::where('id', $product['inventoryPackageId'])->decrement('qty', $product['qtySelect']);
                    InventoryPackageItem::where('id', $product['inventoryPackageItemId'])->decrement('qty', $product['qtySelect']);

                    // Decrement Inventory
                    $inventory = Inventory::where('purchase_order_id', $product['purchaseOrderId'])->where('type', 'inv')->first();
                    if ($inventory) {
                        Inventory::where('id', $inventory->id)->decrement('stock', $product['qtySelect']);
                        InventoryDetail::where('inventory_package_item_id', $product['inventoryPackageItemId'])->where('inventory_id', $inventory->id)->decrement('qty', $product['qtySelect']);
                    }

                    // Inventory History
                    $inventoryHistory = InventoryHistory::create([
                        'purchase_order_id'         => $product['purchaseOrderId'],
                        'purchase_order_detail_id'  => $product['purchaseOrderDetailId'],
                        'outbound_id'               => $outbound->id,
                        'inventory_package_item_id' => $product['inventoryPackageItemId'],
                        'qty'                       => $product['qtySelect'],
                        'type'                      => 'outbound',
                        'serial_number'             => json_encode($serialNumber),
                        'created_by'                => Auth::id(),
                        'note'                      => 'Outbound From Inventory',
                    ]);

                    $qty_item++;
                    $qty += $product['qtySelect'];
                    $salesDocs[] = $product['salesDoc'];
                }
            }

            if ($qty_item == 0) {
                throw new \Exception('No valid products with qty > 0 to process');
            }

            Outbound::where('id', $outbound->id)->update([
                'qty_item'      => $qty_item,
                'qty'           => $qty,
                'sales_docs'    => json_encode(array_values(array_unique($salesDocs))),
            ]);

            if ($request->post('deliveryDest') != 'client') {
                $type = '';
                $storage = null;
                switch ($request->post('deliveryDest')) {
                    case 'general room':
                        $type = 'gr';
                        $storage = 2;
                        break;
                    case 'pm room':
                        $type = 'pm';
                        $storage = 3;
                        break;
                    case 'spare room':
                        $type = 'spare';
                        $storage = 4;
                        break;
                    default:
                        throw new \Exception('Invalid delivery destination: ' . $request->post('deliveryDest'));
                }

                // Cari produk valid pertama untuk referensi room inventory
                $firstValidProduct = collect($products)->first(fn($p) =>
                    ($p['disable'] ?? 1) == 0 && ($p['qtySelect'] ?? 0) > 0
                );
                if (!$firstValidProduct) {
                    throw new \Exception('No valid product found for room inventory reference');
                }

                $checkInventory = Inventory::where('purchase_order_id', $firstValidProduct['purchaseOrderId'])->where('type', $type)->first();
                if ($checkInventory == null) {
                    Inventory::create([
                        'purchase_order_id' => $firstValidProduct['purchaseOrderId'],
                        'stock'             => $qty,
                        'type'              => $type,
                    ]);
                } else {
                    Inventory::where('id', $checkInventory->id)->increment('stock', $qty);
                }

                $purchaseOrder = PurchaseOrder::find($firstValidProduct['purchaseOrderId']);
                if (!$purchaseOrder) {
                    throw new \Exception('PurchaseOrder not found: ' . $firstValidProduct['purchaseOrderId']);
                }
                // Store Inventory Package
                $findInventoryPackage = InventoryPackage::find($firstValidProduct['inventoryPackageId']);
                $inventoryPackage = InventoryPackage::create([
                    'purchase_order_id'         => $purchaseOrder->id,
                    'storage_id'                => $storage,
                    'number'                    => strtoupper($type) . '-' . date('ymdHis') . rand(100, 999),
                    'reff_number'               => '',
                    'qty_item'                  => $qty_item,
                    'qty'                       => $qty,
                    'sales_docs'                => json_encode(array_values(array_unique($salesDocs))),
                    'product_package_id'        => $findInventoryPackage?->product_package_id,
                    'created_by'                => Auth::id()
                ]);

                foreach ($products as $product) {
                    $prodDisable = (int)($product['disable'] ?? 1);
                    $prodQtySelect = (int)($product['qtySelect'] ?? 0);
                    $prodQty = (int)($product['qty'] ?? 0);
                    if ($prodDisable === 0 && $prodQtySelect > 0 && $prodQtySelect <= $prodQty) {
                        $oldPackageItem = InventoryPackageItem::find($product['inventoryPackageItemId']);
                        if (!$oldPackageItem) {
                            throw new \Exception('InventoryPackageItem not found: ' . $product['inventoryPackageItemId']);
                        }
                        $purchaseOrderDetail = PurchaseOrderDetail::find($oldPackageItem->purchase_order_detail_id);
                        if (!$purchaseOrderDetail) {
                            throw new \Exception('PurchaseOrderDetail not found: ' . $oldPackageItem->purchase_order_detail_id);
                        }

                        $inventoryPackageItem = InventoryPackageItem::create([
                            'inventory_package_id'      => $inventoryPackage->id,
                            'product_id'                => $oldPackageItem->product_id,
                            'purchase_order_detail_id'  => $purchaseOrderDetail->id,
                            'is_parent'                 => $oldPackageItem->is_parent,
                            'direct_outbound'           => 0,
                            'qty'                       => $product['qtySelect']
                        ]);

                        $snBulkData = [];
                        $now = now();
                        foreach ($product['serialNumber'] ?? [] as $serialNumber) {
                            $snBulkData[] = [
                                'inventory_package_item_id' => $inventoryPackageItem->id,
                                'serial_number'             => $serialNumber['serialNumber'],
                                'qty'                       => 1,
                                'created_at'                => $now,
                                'updated_at'                => $now,
                            ];
                        }
                        // Bulk insert InventoryPackageItemSN
                        if (!empty($snBulkData)) {
                            InventoryPackageItemSN::insert($snBulkData);
                        }

                        // Inventory Detail
                        $productAging = InventoryDetail::where('inventory_package_item_id', $product['inventoryPackageItemId'])
                            ->where('purchase_order_detail_id', $product['purchaseOrderDetailId'])
                            ->first();
                        if (!$productAging) {
                            throw new \Exception('Inventory detail (aging) not found for purchase_order_detail_id: ' . $product['purchaseOrderDetailId']);
                        }
                        $checkInventoryDetail = InventoryDetail::where('storage_id', $storage)
                            ->where('purchase_order_detail_id', $product['purchaseOrderDetailId'])
                            ->where('inventory_package_item_id', $inventoryPackageItem->id)
                            ->whereDate('aging_date', Carbon::parse($productAging->aging_date)->format('Y-m-d'))
                            ->first();
                        if ($checkInventoryDetail == null) {
                            // Cari/cek inventory room — reuse dari atas jika PO-nya sama
                            $roomInventory = Inventory::firstOrCreate(
                                ['purchase_order_id' => $product['purchaseOrderId'], 'type' => $type],
                                ['stock' => 0]
                            );
                            InventoryDetail::create([
                                'inventory_id'              => $roomInventory->id,
                                'purchase_order_detail_id'  => $product['purchaseOrderDetailId'],
                                'storage_id'                => $storage,
                                'inventory_package_item_id' => $inventoryPackageItem->id,
                                'sales_doc'                 => $product['salesDoc'],
                                'qty'                       => $product['qtySelect'],
                                'aging_date'                => $productAging->aging_date,
                            ]);
                        } else {
                            InventoryDetail::where('id', $checkInventoryDetail->id)->increment('qty', $product['qtySelect']);
                        }
                    }
                }
            }

            DB::commit();

            return response()->json([
                'status' => true,
            ]);
        } catch (\Exception $err) {
            DB::rollBack();
            Log::channel('outbound')->error('Outbound Store Process Failed: ' . $err->getMessage());
            Log::error($err->getMessage());
            Log::error($err->getLine());
            return response()->json([
                'status' => false,
                'message' => $err->getMessage(),
            ]);
        }
    }
    public function cancel(Request $request): \Illuminate\Http\RedirectResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('outbound')->info('Outbound Cancel Process Started', ['id' => $request->query('id'), 'user_id' => Auth::id()]);

            $id = $request->query('id');
            $outbound = Outbound::find($id);

            if (!$outbound) {
                return back()->with('error', 'Outbound not found');
            }

            // Get Outbound Details
            $outboundDetails = OutboundDetail::where('outbound_id', $id)->get();

            foreach ($outboundDetails as $detail) {
                // Restore Stock
                // 1. InventoryPackageItem
                InventoryPackageItem::where('id', $detail->inventory_package_item_id)->increment('qty', $detail->qty);

                // 2. InventoryPackage
                $invPackageItem = InventoryPackageItem::find($detail->inventory_package_item_id);
                if ($invPackageItem) {
                    InventoryPackage::where('id', $invPackageItem->inventory_package_id)->increment('qty', $detail->qty);

                    $invPackage = InventoryPackage::find($invPackageItem->inventory_package_id);
                    $inventory = Inventory::where('purchase_order_id', $invPackage->purchase_order_id)->where('type', 'inv')->first();

                    if ($inventory) {
                        // 3. Inventory
                        Inventory::where('id', $inventory->id)->increment('stock', $detail->qty);

                        // 4. InventoryDetail
                        InventoryDetail::where('inventory_package_item_id', $detail->inventory_package_item_id)
                            ->where('inventory_id', $inventory->id)
                            ->increment('qty', $detail->qty);
                    }

                    // Restore Serial Numbers
                    $sns = OutboundDetailSN::where('outbound_detail_id', $detail->id)->get();
                    $snList = [];
                    foreach ($sns as $sn) {
                        InventoryPackageItemSN::where('inventory_package_item_id', $detail->inventory_package_item_id)
                            ->where('serial_number', $sn->serial_number)
                            ->update(['qty' => 1]);
                        $snList[] = $sn->serial_number;
                    }

                    // Log History
                    InventoryHistory::create([
                        'purchase_order_id'         => $invPackage->purchase_order_id,
                        'purchase_order_detail_id'  => $invPackageItem->purchase_order_detail_id,
                        'outbound_id'               => $outbound->id,
                        'inventory_package_item_id' => $detail->inventory_package_item_id,
                        'qty'                       => $detail->qty,
                        'type'                      => 'inbound', // Back to inventory
                        'serial_number'             => json_encode($snList),
                        'created_by'                => Auth::id(),
                        'note'                      => 'Outbound ' . $outbound->number . ' Cancelled',
                    ]);
                }

                // Delete SNs from Outbound
                OutboundDetailSN::where('outbound_detail_id', $detail->id)->delete();

                // Delete Detail
                $detail->delete();
            }

            // Delete Outbound
            $outbound->delete();

            DB::commit();
            return back()->with('success', 'Outbound Cancelled Successfully');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::channel('outbound')->error('Outbound Cancel Process Failed: ' . $e->getMessage());
            Log::error($e->getMessage());
            return back()->with('error', 'Failed to cancel Outbound');
        }
    }
    public function detail(Request $request): View
    {
        $outbound = Outbound::with('user', 'customer')->where('id', $request->query('id'))->first();
        $outboundDetail = OutboundDetail::with('inventoryPackageItem', 'inventoryPackageItem.purchaseOrderDetail', 'outboundDetailSN', 'inventoryPackageItem.inventoryPackage', 'inventoryPackageItem.inventoryPackage.storage')->where('outbound_id', $outbound->id)->get();

        $title = 'Outbound';
        return view('outbound.detail', compact('title', 'outboundDetail', 'outbound'));
    }

    public function return(): View
    {
        $outbound = Outbound::where('type', 'outbound')->where('status', 'outbound')->get();

        $storageRaw = Storage::whereNotIn('id', [1, 2, 3, 4])
            ->where('raw', '!=', '-')
            ->whereNull('area')
            ->whereNull('rak')
            ->whereNull('bin')
            ->whereNull('deleted_at')
            ->select('raw')
            ->distinct()
            ->get();

        $dataMasterBox = InventoryPackage::whereNotIn('storage_id', [1, 2, 3, 4])
            ->where('qty', '!=', 0)
            ->get();

        $masterBox = [];
        foreach ($dataMasterBox as $box) {
            $explode = explode("-", $box->number);
            $masterBox[] = $explode[0] . '-' . $explode[1];
        }
        $masterBox = array_unique($masterBox);

        $title = 'Outbound';
        return view('outbound.return', compact('title', 'storageRaw', 'masterBox', 'outbound'));
    }

    public function returnGetProducts(Request $request): \Illuminate\Http\JsonResponse
    {
        $outboundDetail = OutboundDetail::with('inventoryPackageItem', 'inventoryPackageItem.purchaseOrderDetail', 'outboundDetailSN')->where('outbound_id', $request->get('id'))->get();

        return response()->json([
            'data' => $outboundDetail,
        ]);
    }

    public function returnStore(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('outbound')->info('Outbound Return Process Started', ['user_id' => Auth::id()]);

            $products = $request->post('products');

            $returnOutbound = Outbound::find($products[0]['outboundId']);
            $purchaseOrder = PurchaseOrder::where('purc_doc', $returnOutbound->purc_doc)->first();

            $deliveryNoteNumber = $request->post('reffNumber');
            if (empty($deliveryNoteNumber)) {
                $deliveryNoteNumber = $this->generateDeliveryNoteNumber();
            }

            $outbound = Outbound::create([
                'customer_id'   => $returnOutbound->customer_id,
                'purc_doc'      => $returnOutbound->purc_doc,
                'sales_docs'    => json_encode([]),
                'outbound_date' => $request->post('outboundDate') ?? date('Y-m-d H:i:s'),
                'number'        => 'inv-' . date('YmdHis') . rand(111, 999),
                'qty_item'      => 0,
                'qty'           => 0,
                'type'          => 'outbound',
                'status'        => 'return',
                'deliv_loc'     => '-',
                'deliv_dest'    => '-',
                'note'          => $request->post('note'),
                'delivery_date' => $request->post('outboundDate') ?? date('Y-m-d H:i:s'),
                'delivery_note_number' => $deliveryNoteNumber,
                'created_by'    => Auth::id(),
            ]);

            $inventoryPackage = InventoryPackage::create([
                'purchase_order_id' => $purchaseOrder->id,
                'storage_id'        => $request->post('bin'),
                'number'            => $request->post('masterBox') != null ? $request->post('masterBox') : 'PA-' . date('YmdHis') . rand(111, 999),
                'reff_number'       => $request->post('boxName'),
                'qty'               => 0,
                'qty_item'          => 0,
                'sales_docs'        => json_encode([]),
                'note'              => $request->post('note'),
                'return'            => 1,
                'return_from'       => 'outbound',
                'created_by'        => Auth::id(),
            ]);

            $qty = 0;
            $salesDocs = [];
            $qtyItem = [];
            foreach ($products as $product) {
                $outboundDetail = OutboundDetail::create([
                    'outbound_id'               => $outbound->id,
                    'inventory_package_item_id' => $product['inventoryPackageItemId'],
                    'qty'                       => $product['qtySelect'],
                ]);

                // Insert to Inventory
                Inventory::where('purchase_order_id', $purchaseOrder->id)->where('type', 'inv')->increment('stock', $product['qtySelect']);
                // InventoryDetail
                $inventory = Inventory::where('purchase_order_id', $purchaseOrder->id)->where('type', 'inv')->first();

                $inventoryPackageItem = InventoryPackageItem::create([
                    'inventory_package_id'      => $inventoryPackage->id,
                    'product_id'                => $product['productId'],
                    'purchase_order_detail_id'  => $product['purchaseOrderDetailId'],
                    'is_parent'                 => $product['isParent'],
                    'qty'                       => $product['qtySelect'],
                ]);

                InventoryDetail::create([
                    'inventory_id'              => $inventory->id,
                    'purchase_order_detail_id'  => $product['purchaseOrderDetailId'],
                    'storage_id'                => $request->post('bin'),
                    'inventory_package_item_id' => $inventoryPackageItem->id,
                    'sales_doc'                 => $product['salesDoc'],
                    'qty'                       => $product['qtySelect'],
                    'aging_date'                => date('Y-m-d'),
                ]);

                foreach ($product['serialNumber'] ?? [] as $serialNumber) {
                    InventoryPackageItemSN::create([
                        'inventory_package_item_id' => $inventoryPackageItem->id,
                        'serial_number'             => $serialNumber['serialNumber'],
                        'qty'                       => 1,
                    ]);

                    OutboundDetailSN::create([
                        'outbound_detail_id'        => $outboundDetail->id,
                        'inventory_package_item_id' => $product['inventoryPackageItemId'],
                        'serial_number'             => $serialNumber['serialNumber'],
                    ]);
                }

                $qty += $product['qtySelect'];
                $salesDocs[] = $product['salesDoc'];
                $qtyItem[] = $product['productId'];
            }

            Outbound::where('id', $outbound->id)->update([
                'qty_item'      => count(array_unique($qtyItem)),
                'qty'           => $qty,
                'sales_docs'    => json_encode($salesDocs),
            ]);

            InventoryPackage::where('id', $inventoryPackage->id)->update([
                'qty_item'      => count(array_unique($qtyItem)),
                'qty'           => $qty,
                'sales_docs'    => json_encode($salesDocs),
            ]);

            DB::commit();
            return response()->json([
                'status' => true,
            ]);
        } catch (\Exception $err) {
            DB::rollBack();
            Log::channel('outbound')->error('Outbound Return Process Failed: ' . $err->getMessage());
            Log::error($err->getMessage());
            Log::error($err->getLine());
            return response()->json([
                'status' => false,
            ]);
        }
    }

    public function downloadPdf(Request $request): \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
    {
        $outbound = Outbound::with('customer', 'inventoryPackageItem', 'inventoryPackageItem.inventoryPackage', 'inventoryPackageItem.inventoryPackage.storage')->where('id', $request->query('id'))->first();

        if (!$outbound) {
            return back()->with('error', 'Outbound not found');
        }

        $outboundDetail = OutboundDetail::with('inventoryPackageItem', 'inventoryPackageItem.purchaseOrderDetail', 'outboundDetailSN')->where('outbound_id', $request->query('id'))->get();

        $data = [
            'outbound'          => $outbound,
            'outboundDetail'    => $outboundDetail,
        ];

        $pdf = Pdf::loadView('pdf.outbound', $data)->setPaper('A4', 'landscape')->setOption('isPhpEnabled', true);
        return $pdf->stream('outbound ' . $outbound->delivery_note_number . '.pdf');
    }

    public function downloadExcel(Request $request): StreamedResponse|\Illuminate\Http\RedirectResponse
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $outbound = Outbound::with('customer')
            ->where('id', $request->query('id'))
            ->first();

        if (!$outbound) {
            return back()->with('error', 'Outbound not found');
        }

        $sheet->setCellValue('A1', 'From');
        $sheet->setCellValue('A2', 'NTT Global Technology');

        $sheet->setCellValue('C1', 'To');
        $sheet->setCellValue('C2', $outbound->customer->name);

        $sheet->setCellValue('E1', 'No : ' . $outbound->delivery_note_number);
        $sheet->setCellValue('E2', $outbound->created_at);

        $outboundDetail = OutboundDetail::with([
            'inventoryPackageItem',
            'inventoryPackageItem.purchaseOrderDetail',
            'outboundDetailSN'
        ])
            ->where('outbound_id', $request->query('id'))
            ->get();

        $sheet->setCellValue('A7', 'No');
        $sheet->setCellValue('B7', 'Product');
        $sheet->setCellValue('C7', 'Description');
        $sheet->setCellValue('D7', 'QTY');
        $sheet->setCellValue('E7', 'Serial Number');

        $row = 8;
        $no  = 1;

        foreach ($outboundDetail as $detail) {
            $pod = optional(optional($detail->inventoryPackageItem)->purchaseOrderDetail);

            $sheet->setCellValue('A' . $row, $no);
            $sheet->setCellValue('B' . $row, (string) $pod->sales_doc);

            $descLines = [
                'Material: ' . (string) $pod->material,
                'PO Item Desc: ' . (string) $pod->po_item_desc,
                'Hierarchy Desc: ' . (string) $pod->prod_hierarchy_desc,
            ];
            $sheet->setCellValue('C' . $row, implode("\n", $descLines));
            $sheet->getStyle('C' . $row)->getAlignment()->setWrapText(true);
            $sheet->setCellValue('D' . $row, (float) $detail->qty);
            $snList = [];
            foreach ($detail->outboundDetailSN as $sn) {
                $snList[] = (string) $sn->serial_number;
            }
            $sheet->setCellValue('E' . $row, implode("\n", $snList));
            $sheet->getStyle('E' . $row)->getAlignment()->setWrapText(true);

            $row++;
            $no++;
        }

        $writer = new Xlsx($spreadsheet);

        $response = new StreamedResponse(function () use ($writer) {
            if (ob_get_length()) {
                @ob_end_clean();
            }
            $writer->save('php://output');
        });

        $fileName = 'Report Outbound' . date('Y-m-d_H-i-s') . '.xlsx';
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $fileName . '"');
        $response->headers->set('Cache-Control', 'max-age=0');

        return $response;
    }

    // Mobile APP
    public function indexMobile(Request $request): View
    {
        $outbound = DB::table('outbound')
            ->leftJoin('outbound_detail', 'outbound_detail.outbound_id', '=', 'outbound.id')
            ->leftJoin('inventory_package_item', 'inventory_package_item.id', '=', 'outbound_detail.inventory_package_item_id')
            ->leftJoin('purchase_order_detail', 'purchase_order_detail.id', '=', 'inventory_package_item.purchase_order_detail_id')
            ->leftJoin('customer', 'customer.id', '=', 'outbound.customer_id')
            ->when($request->query('purcDoc'), function ($query) use ($request) {
                $query->where('outbound.purc_doc', 'LIKE', '%' . $request->query('purcDoc') . '%');
            })
            ->when($request->query('salesDoc'), function ($query) use ($request) {
                $query->where('outbound.sales_docs', 'LIKE', '%' . $request->query('salesDoc') . '%');
            })
            ->when($request->query('material'), function ($query) use ($request) {
                $query->where('purchase_order_detail.material', 'LIKE', '%' . $request->query('material') . '%');
            })
            ->when($request->query('customer'), function ($query) use ($request) {
                $query->where('customer.name', 'LIKE', '%' . $request->query('customer') . '%');
            })
            ->select([
                'outbound.id',
                'outbound.number',
                'outbound.purc_doc',
                'outbound.sales_docs',
                'outbound.delivery_date',
                'outbound.qty',
                'outbound.status',
                'outbound.deliv_loc',
                'outbound.deliv_dest',
                'outbound.delivery_note_number',
                (shouldHidePrices() ? DB::raw('0 as nominal') : DB::raw('SUM(outbound_detail.qty * purchase_order_detail.net_order_price) as nominal'))
            ])
            ->groupBy([
                'outbound.id',
                'outbound.number',
                'outbound.purc_doc',
                'outbound.sales_docs',
                'outbound.delivery_date',
                'outbound.qty',
                'outbound.status',
                'outbound.deliv_loc',
                'outbound.deliv_dest',
                'outbound.delivery_note_number',
            ])
            ->latest('outbound.delivery_date')
            ->paginate(5)
            ->appends([
                'purcDoc'   => $request->query('purcDoc'),
                'salesDoc'  => $request->query('salesDoc'),
                'material'  => $request->query('material'),
                'customer'  => $request->query('customer'),
                'search'    =>  $request->query('search'),
            ]);

        $customer = Customer::all();
        $products = Product::all();

        return view('mobile.outbound.index', compact('outbound', 'customer', 'products'));
    }

    public function indexDetailMobile(Request $request): View
    {
        $outbound = Outbound::with('user', 'customer')->where('id', $request->query('id'))->first();
        $outboundDetail = OutboundDetail::with('inventoryPackageItem', 'inventoryPackageItem.purchaseOrderDetail', 'inventoryPackageItem.purchaseOrderDetail.purchaseOrder')->where('outbound_id', $request->query('id'))->get();

        return view('mobile.outbound.detail', compact('request', 'outbound', 'outboundDetail'));
    }

    public function indexDetailSnMobile(Request $request): View
    {
        $outboundId = $request->query('outbound');
        $serialNumber = OutboundDetailSN::where('outbound_detail_id', $request->query('id'))->get();

        return view('mobile.outbound.sn', compact('request', 'serialNumber', 'outboundId'));
    }

    public function reportDownloadPdf(Request $request): \Illuminate\Http\Response
    {
        $outbound = Outbound::with('outboundDetail', 'outboundDetail.outboundDetailSN', 'outboundDetail.inventoryPackageItem', 'outboundDetail.inventoryPackageItem.purchaseOrderDetail', 'customer')
            ->when($request->query('purcDoc'), function ($query) use ($request) {
                $query->where('purc_doc', 'LIKE', '%' . $request->query('purcDoc') . '%');
            })->when($request->query('salesDoc'), function ($query) use ($request) {
                $query->where('sales_docs', 'LIKE', '%' . $request->query('salesDoc') . '%');
            })->when($request->query('client'), function ($query) use ($request) {
                $query->where('customer_id', $request->query('client'));
            })
            ->whereBetween('delivery_date', [$request->query('start'), $request->query('end')])
            ->where('type', 'outbound')
            ->get();

        $data = [
            'outbound'          => $outbound,
        ];

        $pdf = Pdf::loadView('pdf.outbound-list', $data)->setPaper('a4', 'landscape');
        return $pdf->stream('Report Outbound.pdf');
    }

    public function reportDownloadExcel(Request $request) {}

    public function updateKoli(Request $request): \Illuminate\Http\JsonResponse
    {
        $outbound = Outbound::find($request->post('id'));
        if ($outbound) {
            $outbound->update(['koli' => $request->post('koli')]);
            return response()->json(['status' => true]);
        }
        return response()->json(['status' => false], 404);
    }

    private function generateDeliveryNoteNumber()
    {
        $now = Carbon::now();
        $monthShort = strtoupper($now->format('M'));
        $romanMonth = $this->getRomanMonth($now->month);
        $year = $now->year;

        // Find the count of outbounds in the current month with this pattern
        $pattern = "%-TKS-WMS-INV-{$monthShort}-{$romanMonth}-{$year}";
        $count = Outbound::where('delivery_note_number', 'like', $pattern)->count();
        $nextNumber = $count + 1;

        return str_pad($nextNumber, 3, '0', STR_PAD_LEFT) . "-TKS-WMS-INV-{$monthShort}-{$romanMonth}-{$year}";
    }

    private function getRomanMonth($month)
    {
        $romans = [
            1 => 'I',
            2 => 'II',
            3 => 'III',
            4 => 'IV',
            5 => 'V',
            6 => 'VI',
            7 => 'VII',
            8 => 'VIII',
            9 => 'IX',
            10 => 'X',
            11 => 'XI',
            12 => 'XII'
        ];
        return $romans[$month] ?? $month;
    }

    // ==================== PENDING OUTBOUND ====================

    public function pendingIndex(Request $request): View
    {
        $pendingOutbounds = \App\Models\PendingOutbound::with('customer', 'createdBy')
            ->where('status', 'pending')
            ->when($request->query('purcDoc'), function ($query) use ($request) {
                $query->where('purc_doc', 'like', '%' . $request->query('purcDoc') . '%');
            })
            ->when($request->query('client'), function ($query) use ($request) {
                $query->where('customer_id', $request->query('client'));
            })
            ->latest()
            ->paginate(10)
            ->appends($request->query());

        $customer = Customer::all();
        $title = 'Pending Outbound';
        return view('outbound.pending.index', compact('title', 'pendingOutbounds', 'customer'));
    }

    public function pendingCreate(): View
    {
        $salesDoc = InventoryPackage::with('purchaseOrder', 'storage', 'purchaseOrder.customer')
            ->where('qty', '!=', 0)
            ->whereNotIn('storage_id', [2, 3, 4])
            ->get();

        $customer = Customer::all();
        $title = 'Pending Outbound';
        return view('outbound.pending.create', compact('title', 'customer', 'salesDoc'));
    }

    public function packagingList(Request $request): View
    {
        $packingLists = PackingList::with('customer', 'createdBy', 'updatedBy', 'releasedBy')
            ->when($request->get('client'), fn($q, $v) => $q->where('customer_id', $v))
            ->when($request->get('status'), fn($q, $v) => $q->where('status', $v))
            ->latest()
            ->paginate($request->get('per_page', 10))
            ->appends($request->query());

        $customer = Customer::all();
        $title = 'Packing List';
        return view('outbound.packaging-list', compact('title', 'packingLists', 'customer'));
    }

    public function packagingListCreate(Request $request): View
    {
        // Outbound yang sudah ter-outbound dan belum dibuatkan PL
        $outbounds = Outbound::with('customer')
            ->where('type', 'outbound')
            ->where('status', 'outbound')
            ->whereDoesntHave('packingList')
            ->latest()
            ->get()
            ->map(fn($o) => [
                'source'        => 'outbound',
                'id'            => $o->id,
                'label'         => $o->number,
                'sub'           => $o->purc_doc,
                'date'          => $o->outbound_date,
                'customer_id'   => $o->customer_id,
                'customer_name' => $o->customer->name ?? '',
                'qty'           => $o->qty,
            ]);

        // InventoryPackage (barang di BO/inventory, qty > 0, bukan storage khusus)
        $inventoryItems = InventoryPackage::with('purchaseOrder.customer')
            ->where('qty', '!=', 0)
            ->whereNotIn('storage_id', [2, 3, 4])
            ->latest()
            ->get()
            ->map(fn($ip) => [
                'source'        => 'inventory',
                'id'            => $ip->id,
                'label'         => $ip->number,
                'sub'           => $ip->purchaseOrder->purc_doc ?? '',
                'date'          => $ip->created_at,
                'customer_id'   => $ip->purchaseOrder->customer_id ?? null,
                'customer_name' => $ip->purchaseOrder->customer->name ?? '',
                'qty'           => $ip->qty,
            ]);

        $sourceList = $outbounds->concat($inventoryItems)->sortByDesc('date')->values();

        $customer = Customer::all();

        $packingList = null;
        if ($request->get('id')) {
            $packingList = PackingList::with('details.inventoryPackageItem')
                ->where('id', $request->get('id'))
                ->where('status', 'draft')
                ->firstOrFail();

            // Jika edit, tambahkan kembali outbound milik PL ini (sudah ter-exclude)
            if ($packingList->outbound_id) {
                $currentOutbound = Outbound::with('customer')->find($packingList->outbound_id);
                if ($currentOutbound) {
                    $entry = [
                        'source'        => 'outbound',
                        'id'            => $currentOutbound->id,
                        'label'         => $currentOutbound->number,
                        'sub'           => $currentOutbound->purc_doc,
                        'date'          => $currentOutbound->outbound_date,
                        'customer_id'   => $currentOutbound->customer_id,
                        'customer_name' => $currentOutbound->customer->name ?? '',
                        'qty'           => $currentOutbound->qty,
                    ];
                    if (!$sourceList->contains(fn($v) => $v['source'] === 'outbound' && $v['id'] === $currentOutbound->id)) {
                        $sourceList->prepend($entry);
                    }
                }
            }
        }

        $title = 'Packing List';
        return view('outbound.packaging-list-create', compact('title', 'customer', 'sourceList', 'packingList'));
    }

    public function packagingListDetail(Request $request): View
    {
        $packingList = PackingList::with([
            'customer',
            'createdBy',
            'updatedBy',
            'releasedBy',
            'repackedBy',
            'details.inventoryPackageItem',
            'details.purchaseOrderDetail.purchaseOrder',
            'details.repack',
            'repacks.details',
            'outbound',
        ])->where('id', $request->query('id'))->firstOrFail();

        $title = 'Detail Packing List';
        return view('outbound.packaging-list-detail', compact('title', 'packingList'));
    }

    public function packagingListOutboundItems(Request $request): \Illuminate\Http\JsonResponse
    {
        $outbound = Outbound::with([
            'customer',
            'outboundDetail.inventoryPackageItem.purchaseOrderDetail',
        ])->find($request->get('id'));

        if (!$outbound) {
            return response()->json(['data' => null]);
        }

        return response()->json(['data' => $outbound]);
    }

    public function packagingListInventoryItems(Request $request): \Illuminate\Http\JsonResponse
    {
        $ip = InventoryPackage::with([
            'inventoryPackageItem.purchaseOrderDetail',
            'purchaseOrder.customer',
        ])->find($request->get('id'));

        return response()->json(['data' => $ip]);
    }

    /**
     * Build packing_list_details rows from posted products (shared by store/update).
     */
    private function buildPackagingDetails(array $products): array
    {
        $rows = [];
        foreach ($products as $p) {
            if ((int)($p['disable'] ?? 1) !== 0) continue;
            $qty = (int)($p['qtySelect'] ?? 0);
            if ($qty <= 0) continue;

            $rows[] = [
                'purchase_order_detail_id' => $p['purchaseOrderDetailId'] ?? null,
                'inventory_package_item_id' => $p['inventoryPackageItemId'] ?? null,
                'product_id' => $p['productId'] ?? null,
                'sales_doc' => $p['salesDoc'] ?? null,
                'material' => $p['material'] ?? null,
                'item' => $p['item'] ?? null,
                'po_item_desc' => $p['poItemDesc'] ?? null,
                'part_number' => $p['material'] ?? null, // Material is Part Number
                'hs_code' => $p['hsCode'] ?? null,
                'qty' => $qty,
                'gross_weight' => $p['grossWeight'] ?? null,
                'measurement' => $p['measurement'] ?? null,
            ];
        }
        return $rows;
    }

    public function packagingListStore(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('outbound')->info('Packing List Store Started', ['user_id' => Auth::id()]);

            $request->validate([
                'customerId' => 'nullable|integer',
                'products' => 'required|array',
            ]);

            $customer = $request->post('customerId') ? Customer::find($request->post('customerId')) : null;
            if (!$customer) {
                return response()->json(['status' => false, 'message' => 'Customer non-existent or not selected']);
            }

            $rows = $this->buildPackagingDetails($request->post('products') ?? []);
            if (empty($rows)) {
                return response()->json(['status' => false, 'message' => 'Product list cannot be empty']);
            }

            $packingList = PackingList::create([
                'outbound_id' => $request->post('outboundId') ?: null,
                'customer_id' => $customer->id,
                'sales_docs' => json_encode(collect($rows)->pluck('sales_doc')->filter()->unique()->values()->all()),
                'qty_item' => count($rows),
                'qty' => collect($rows)->sum('qty'),
                'delivery_date' => $request->post('deliveryDate') ?: null,
                'deliv_loc' => $request->post('delivLocation'),
                'deliv_dest' => $request->post('deliveryDest'),
                'dn_no' => $request->post('dnNo'),
                'cust_po_no' => $request->post('custPoNo'),
                'pic' => $request->post('pic'),
                'ship_via' => $request->post('shipVia'),
                'note' => $request->post('note'),
                'status' => 'draft',
                'created_by' => Auth::id(),
            ]);

            $packingList->details()->createMany($rows);

            DB::commit();
            Log::channel('outbound')->info('Packing List Store Success', ['id' => $packingList->id]);

            return response()->json([
                'status' => true,
                'message' => 'Packing List saved as draft',
                'id' => $packingList->id,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::channel('outbound')->error('Packing List Store Failed', ['error' => $e->getMessage()]);
            return response()->json(['status' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function packagingListUpdate(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('outbound')->info('Packing List Update Started', ['user_id' => Auth::id()]);

            $packingList = PackingList::where('id', $request->post('packing_id'))
                ->where('status', 'draft')
                ->first();
            if (!$packingList) {
                return response()->json(['status' => false, 'message' => 'Packing list not found or already released']);
            }

            $request->validate([
                'customerId' => 'nullable|integer',
                'products' => 'required|array',
            ]);

            $customer = $request->post('customerId') ? Customer::find($request->post('customerId')) : null;
            if (!$customer) {
                return response()->json(['status' => false, 'message' => 'Customer non-existent or not selected']);
            }

            $rows = $this->buildPackagingDetails($request->post('products') ?? []);
            if (empty($rows)) {
                return response()->json(['status' => false, 'message' => 'Product list cannot be empty']);
            }

            $packingList->details()->delete();
            $packingList->details()->createMany($rows);

            $packingList->update([
                'outbound_id' => $request->post('outboundId') ?: $packingList->outbound_id,
                'customer_id' => $customer->id,
                'sales_docs' => json_encode(collect($rows)->pluck('sales_doc')->filter()->unique()->values()->all()),
                'qty_item' => count($rows),
                'qty' => collect($rows)->sum('qty'),
                'delivery_date' => $request->post('deliveryDate') ?: null,
                'deliv_loc' => $request->post('delivLocation'),
                'deliv_dest' => $request->post('deliveryDest'),
                'dn_no' => $request->post('dnNo'),
                'cust_po_no' => $request->post('custPoNo'),
                'pic' => $request->post('pic'),
                'ship_via' => $request->post('shipVia'),
                'note' => $request->post('note'),
                'updated_by' => Auth::id(),
            ]);

            DB::commit();
            Log::channel('outbound')->info('Packing List Update Success', ['id' => $packingList->id]);

            return response()->json([
                'status' => true,
                'message' => 'Packing List draft updated',
                'id' => $packingList->id,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::channel('outbound')->error('Packing List Update Failed', ['error' => $e->getMessage()]);
            return response()->json(['status' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Sequential doc number, e.g. No.05/PL-NTTIT/X/2026. Generated once at release.
     */
    private function packingListDocNo(PackingList $packingList): string
    {
        $roman = ['I','II','III','IV','V','VI','VII','VIII','IX','X','XI','XII'];
        $date = $packingList->delivery_date ?? $packingList->created_at;
        $suffix = '/PL-NTTIT/' . $roman[$date->month - 1] . '/' . $date->year;

        $last = PackingList::whereNotNull('doc_no')
            ->where('doc_no', 'like', 'No.%' . $suffix)
            ->lockForUpdate()
            ->pluck('doc_no')
            ->map(fn ($no) => (int) substr($no, 3, strpos($no, '/') - 3))
            ->max() ?? 0;

        return 'No.' . str_pad((string) ($last + 1), 2, '0', STR_PAD_LEFT) . $suffix;
    }

    public function packagingListRelease(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            $packingList = PackingList::where('id', $request->post('id'))
                ->where('status', 'draft')
                ->first();
            if (!$packingList) {
                DB::rollBack();
                return response()->json(['status' => false, 'message' => 'Packing list not found or already released']);
            }

            $packingList->update([
                'doc_no' => $packingList->doc_no ?: $this->packingListDocNo($packingList),
                'status' => 'released',
                'released_by' => Auth::id(),
                'released_at' => now(),
            ]);

            DB::commit();
            Log::channel('outbound')->info('Packing List Released', ['id' => $packingList->id, 'user_id' => Auth::id()]);

            return response()->json(['status' => true, 'message' => 'Packing List released successfully']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['status' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function packagingListRepackStore(Request $request): \Illuminate\Http\JsonResponse
    {
        $request->validate([
            'id' => 'required|integer',
            'repacks' => 'required|array|min:1',
            'repacks.*.koli_no' => 'nullable|string|max:100',
            'repacks.*.length' => 'required|numeric|min:0.01',
            'repacks.*.width' => 'required|numeric|min:0.01',
            'repacks.*.height' => 'required|numeric|min:0.01',
            'repacks.*.weight' => 'required|numeric|min:0.01',
            'repacks.*.note' => 'nullable|string|max:255',
            'repacks.*.detail_ids' => 'nullable|array',
            'repacks.*.detail_ids.*' => 'integer',
            'repacks.*.qty_box' => 'nullable|integer|min:1',
        ]);

        try {
            DB::beginTransaction();
            Log::channel('outbound')->info('Packing List Repack Started', ['user_id' => Auth::id()]);

            $packingList = PackingList::where('id', $request->post('id'))
                ->whereIn('status', ['draft', 'released'])
                ->first();
            if (!$packingList) {
                DB::rollBack();
                return response()->json(['status' => false, 'message' => 'Packing list not found']);
            }

            $repacks = collect($request->post('repacks'));

            $packingList->details()->update(['packing_list_repack_id' => null]);
            $packingList->repacks()->delete();

            $detailIds = $packingList->details()->pluck('id')->all();
            $assignedIds = [];

            foreach ($repacks as $i => $row) {
                $repack = $packingList->repacks()->create([
                    'koli_no' => $row['koli_no'] ?? 'Koli ' . ($i + 1),
                    'qty_box' => $row['qty_box'] ?? 1,
                    'length' => $row['length'],
                    'width' => $row['width'],
                    'height' => $row['height'],
                    'weight' => $row['weight'],
                    'note' => $row['note'] ?? null,
                ]);

                $ids = array_intersect($detailIds, $row['detail_ids'] ?? []);
                if ($ids) {
                    $packingList->details()->whereIn('id', $ids)->update(['packing_list_repack_id' => $repack->id]);
                    $assignedIds = array_merge($assignedIds, $ids);
                }
            }

            // Item yang tidak dicentang tetap masuk koli pertama supaya dokumen selalu satu tabel.
            $leftover = array_diff($detailIds, $assignedIds);
            if ($leftover && $packingList->repacks()->exists()) {
                $packingList->details()->whereIn('id', $leftover)
                    ->update(['packing_list_repack_id' => $packingList->repacks()->orderBy('id')->value('id')]);
            }

            $packingList->update([
                'koli_qty' => $repacks->count(),
                'repack_length' => $repacks->max('length'),
                'repack_width' => $repacks->max('width'),
                'repack_height' => $repacks->sum('height'),
                'repack_weight' => $repacks->sum('weight'),
                'repacked_at' => now(),
                'repacked_by' => Auth::id(),
            ]);

            DB::commit();
            Log::channel('outbound')->info('Packing List Repacked', ['id' => $packingList->id, 'koli' => $repacks->count(), 'user_id' => Auth::id()]);

            return response()->json(['status' => true, 'message' => 'Repack data saved']);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::channel('outbound')->error('Packing List Repack Failed', ['error' => $e->getMessage()]);
            return response()->json(['status' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function packagingListDestroy(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            $packingList = PackingList::where('id', $request->get('id'))
                ->where('status', 'draft')
                ->first();
            if (!$packingList) {
                return response()->json(['status' => false, 'message' => 'Packing list not found or already released']);
            }

            $packingList->details()->delete();
            $packingList->delete();

            return response()->json(['status' => true, 'message' => 'Packing List draft deleted']);
        } catch (\Exception $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function packagingListDownloadPdf(Request $request): \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
    {
        $packingList = PackingList::with(
            'customer',
            'details.inventoryPackageItem.inventoryPackageItemSn',
            'details.purchaseOrderDetail.purchaseOrder',
            'details.repack',
            'createdBy',
            'releasedBy',
            'repackedBy',
            'repacks'
        )
            ->where('id', $request->query('id'))
            ->first();

        if (!$packingList) {
            return back()->with('error', 'Packing List not found');
        }

        $mode = $request->query('mode') === 'final' ? 'final' : 'original';

        $pdf = Pdf::loadView('pdf.packing-list', compact('packingList', 'mode'))
            ->setPaper('a4', 'portrait');

        return $pdf->stream('packing-list-' . $packingList->id . ($mode === 'final' ? '-final' : '') . '.pdf');
    }

    public function pendingStore(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('outbound')->info('Pending Outbound Store Started', ['user_id' => Auth::id()]);

            $products = $request->post('products');
            $customerId = $request->post('customerId');
            $customer = $customerId ? Customer::find($customerId) : null;

            if (!$customer) {
                return response()->json([
                    'status' => false,
                    'message' => 'Customer non-existent or not selected'
                ]);
            }

            if (empty($products)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Product list cannot be empty'
                ]);
            }

            $qty_item = 0;
            $qty = 0;
            $salesDocs = [];

            $pendingOutbound = \App\Models\PendingOutbound::create([
                'customer_id'           => $customer->id,
                'purc_doc'              => $products[0]['purcDoc'] ?? '',
                'sales_docs'            => json_encode([]),
                'qty_item'              => 0,
                'qty'                   => 0,
                'delivery_date'         => $request->post('deliveryDate'),
                'delivery_note_number'  => $request->post('deliveryNoteNumber'),
                'ntt_dn'                => $request->post('nttDn'),
                'deliv_loc'             => $request->post('delivLocation'),
                'deliv_dest'            => $request->post('deliveryDest'),
                'koli'                  => $request->post('koli'),
                'note'                  => $request->post('note'),
                'status'                => 'pending',
                'created_by'            => Auth::id(),
            ]);

            foreach ($products as $product) {
                $prodDisable = (int)($product['disable'] ?? 1);
                $prodQtySelect = (int)($product['qtySelect'] ?? 0);
                $prodQty = (int)($product['qty'] ?? 0);

                if ($prodDisable === 0 && $prodQtySelect > 0 && $prodQtySelect <= $prodQty) {
                    \App\Models\PendingOutboundDetail::create([
                        'pending_outbound_id'       => $pendingOutbound->id,
                        'purchase_order_detail_id'  => $product['purchaseOrderDetailId'] ?? null,
                        'inventory_package_item_id' => $product['inventoryPackageItemId'] ?? null,
                        'product_id'                => $product['productId'] ?? null,
                        'sales_doc'                 => $product['salesDoc'] ?? '',
                        'material'                  => $product['material'] ?? '',
                        'item'                      => $product['item'] ?? '',
                        'po_item_desc'              => $product['poItemDesc'] ?? '',
                        'qty'                       => $prodQtySelect,
                    ]);

                    $qty_item++;
                    $qty += $prodQtySelect;
                    $salesDocs[] = $product['salesDoc'];
                }
            }

            if ($qty_item == 0) {
                throw new \Exception('No valid products with qty > 0 to process');
            }

            \App\Models\PendingOutbound::where('id', $pendingOutbound->id)->update([
                'qty_item'   => $qty_item,
                'qty'        => $qty,
                'sales_docs' => json_encode(array_values(array_unique($salesDocs))),
            ]);

            DB::commit();
            Log::channel('outbound')->info('Pending Outbound Stored', ['id' => $pendingOutbound->id]);

            return response()->json([
                'status'  => true,
                'message' => 'Pending outbound saved successfully',
                'data'    => $pendingOutbound,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::channel('outbound')->error('Pending Outbound Store Failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'status'  => false,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function pendingEdit(Request $request): View
    {
        $pendingOutbound = \App\Models\PendingOutbound::with('details')
            ->where('id', $request->get('id'))
            ->where('status', 'pending')
            ->firstOrFail();

        $salesDoc = InventoryPackage::with('purchaseOrder', 'storage', 'purchaseOrder.customer')
            ->where('qty', '!=', 0)
            ->whereNotIn('storage_id', [2, 3, 4])
            ->get();

        $customer = Customer::all();
        $title = 'Pending Outbound';
        return view('outbound.pending.create', compact('title', 'customer', 'salesDoc', 'pendingOutbound'));
    }

    public function pendingUpdate(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('outbound')->info('Pending Outbound Update Started', ['user_id' => Auth::id()]);

            $pendingId = $request->post('pending_id');
            $pendingOutbound = \App\Models\PendingOutbound::where('id', $pendingId)
                ->where('status', 'pending')
                ->first();

            if (!$pendingOutbound) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Pending outbound not found or already processed',
                ]);
            }

            $products = $request->post('products');
            $customerId = $request->post('customerId');
            $customer = $customerId ? Customer::find($customerId) : null;

            if (!$customer) {
                return response()->json([
                    'status' => false,
                    'message' => 'Customer non-existent or not selected'
                ]);
            }

            if (empty($products)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Product list cannot be empty'
                ]);
            }

            $qty_item = 0;
            $qty = 0;
            $salesDocs = [];

            // Update header
            $pendingOutbound->update([
                'customer_id'           => $customer->id,
                'purc_doc'              => $products[0]['purcDoc'] ?? '',
                'delivery_date'         => $request->post('deliveryDate'),
                'delivery_note_number'  => $request->post('deliveryNoteNumber'),
                'ntt_dn'                => $request->post('nttDn'),
                'deliv_loc'             => $request->post('delivLocation'),
                'deliv_dest'            => $request->post('deliveryDest'),
                'koli'                  => $request->post('koli'),
                'note'                  => $request->post('note'),
            ]);

            // Delete old details
            \App\Models\PendingOutboundDetail::where('pending_outbound_id', $pendingOutbound->id)->delete();

            // Insert new details
            foreach ($products as $product) {
                $prodDisable = (int)($product['disable'] ?? 1);
                $prodQtySelect = (int)($product['qtySelect'] ?? 0);
                $prodQty = (int)($product['qty'] ?? 0);

                if ($prodDisable === 0 && $prodQtySelect > 0 && $prodQtySelect <= $prodQty) {
                    \App\Models\PendingOutboundDetail::create([
                        'pending_outbound_id'       => $pendingOutbound->id,
                        'purchase_order_detail_id'  => $product['purchaseOrderDetailId'] ?? null,
                        'inventory_package_item_id' => $product['inventoryPackageItemId'] ?? null,
                        'product_id'                => $product['productId'] ?? null,
                        'sales_doc'                 => $product['salesDoc'] ?? '',
                        'material'                  => $product['material'] ?? '',
                        'item'                      => $product['item'] ?? '',
                        'po_item_desc'              => $product['poItemDesc'] ?? '',
                        'qty'                       => $prodQtySelect,
                    ]);

                    $qty_item++;
                    $qty += $prodQtySelect;
                    $salesDocs[] = $product['salesDoc'];
                }
            }

            if ($qty_item == 0) {
                throw new \Exception('No valid products with qty > 0 to process');
            }

            $pendingOutbound->update([
                'qty_item'   => $qty_item,
                'qty'        => $qty,
                'sales_docs' => json_encode(array_values(array_unique($salesDocs))),
            ]);

            DB::commit();
            Log::channel('outbound')->info('Pending Outbound Updated', ['id' => $pendingOutbound->id]);

            return response()->json([
                'status'  => true,
                'message' => 'Pending outbound updated successfully',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::channel('outbound')->error('Pending Outbound Update Failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'status'  => false,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function pendingDetail(Request $request): \Illuminate\Http\JsonResponse
    {
        $pendingOutbound = \App\Models\PendingOutbound::with('details', 'customer', 'createdBy')
            ->where('id', $request->get('id'))
            ->first();

        if (!$pendingOutbound) {
            return response()->json([
                'status'  => false,
                'message' => 'Pending outbound not found',
            ]);
        }

        return response()->json([
            'status' => true,
            'data'   => $pendingOutbound,
        ]);
    }

    public function pendingDestroy(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            $pendingOutbound = \App\Models\PendingOutbound::find($request->get('id'));

            if (!$pendingOutbound) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Pending outbound not found',
                ]);
            }

            if ($pendingOutbound->status !== 'pending') {
                return response()->json([
                    'status'  => false,
                    'message' => 'Only pending items can be cancelled',
                ]);
            }

            $pendingOutbound->update([
                'status' => 'cancelled',
            ]);

            Log::channel('outbound')->info('Pending Outbound Cancelled', [
                'id'     => $pendingOutbound->id,
                'user_id' => Auth::id(),
            ]);

            return response()->json([
                'status'  => true,
                'message' => 'Pending outbound cancelled successfully',
            ]);
        } catch (\Exception $e) {
            Log::channel('outbound')->error('Pending Outbound Cancel Failed', [
                'error' => $e->getMessage(),
            ]);
            return response()->json([
                'status'  => false,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function pendingConvert(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();

            $pendingOutbound = \App\Models\PendingOutbound::with('details')
                ->where('id', $request->get('id'))
                ->where('status', 'pending')
                ->first();

            if (!$pendingOutbound) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Pending outbound not found or already converted',
                ]);
            }

            // Not actually converting here — just pass the data to the frontend.
            // The frontend will redirect to outbound.create with the data pre-filled.
            // Actual conversion (status → 'converted') happens after the real outbound is created.
            // For now, mark it so the frontend knows it can proceed.

            return response()->json([
                'status' => true,
                'message' => 'Ready to convert',
                'data'   => [
                    'pending_id'             => $pendingOutbound->id,
                    'customer_id'            => $pendingOutbound->customer_id,
                    'deliv_loc'              => $pendingOutbound->deliv_loc,
                    'deliv_dest'             => $pendingOutbound->deliv_dest,
                    'delivery_date'          => $pendingOutbound->delivery_date?->format('Y-m-d\TH:i'),
                    'delivery_note_number'   => $pendingOutbound->delivery_note_number,
                    'ntt_dn'                 => $pendingOutbound->ntt_dn,
                    'koli'                   => $pendingOutbound->koli,
                    'details'                => $pendingOutbound->details->map(function ($d) {
                        return [
                            'inventory_package_item_id' => $d->inventory_package_item_id,
                            'sales_doc'                 => $d->sales_doc,
                            'material'                  => $d->material,
                            'item'                      => $d->item,
                            'po_item_desc'              => $d->po_item_desc,
                            'qty'                       => $d->qty,
                            'product_id'                => $d->product_id,
                            'purchase_order_detail_id'  => $d->purchase_order_detail_id,
                        ];
                    }),
                ],
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::channel('outbound')->error('Pending Outbound Convert Failed', [
                'error' => $e->getMessage(),
            ]);
            return response()->json([
                'status'  => false,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function pendingConverted(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            $pendingOutbound = \App\Models\PendingOutbound::find($request->get('id'));

            if (!$pendingOutbound) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Pending outbound not found',
                ]);
            }

            $pendingOutbound->update([
                'status'       => 'converted',
                'converted_by' => Auth::id(),
                'converted_at' => now(),
            ]);

            Log::channel('outbound')->info('Pending Outbound Marked as Converted', [
                'id'     => $pendingOutbound->id,
                'user_id' => Auth::id(),
            ]);

            return response()->json([
                'status'  => true,
                'message' => 'Pending outbound marked as converted',
            ]);
        } catch (\Exception $e) {
            Log::channel('outbound')->error('Pending Outbound Converted Failed', [
                'error' => $e->getMessage(),
            ]);
            return response()->json([
                'status'  => false,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
