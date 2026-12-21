<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Inventory;
use App\Models\InventoryDetail;
use App\Models\InventoryHistory;
use App\Models\InventoryPackage;
use App\Models\InventoryPackageItem;
use App\Models\InventoryPackageItemSN;
use App\Models\Product;
use App\Models\PurchaseOrderDetail;
use App\Models\Storage;
use App\Models\TransferLocation;
use App\Models\SnChangeLog;
use App\Models\SwapSnLog;
use Barryvdh\DomPDF\Facade\Pdf;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Jenssegers\Agent\Agent;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InventoryController extends Controller
{
    public function index(Request $request): View
    {
        $inventory = InventoryDetail::with('purchaseOrderDetail', 'purchaseOrderDetail.purchaseOrder')
            ->whereNotIn('storage_id', [1, 2, 3, 4])
            ->where('qty', '!=', 0)
            ->whereHas('purchaseOrderDetail', function ($query) use ($request) {
                if ($request->query('material') != null) {
                    $query->where('material', $request->query('material'));
                }
            })
            ->whereHas('purchaseOrderDetail.purchaseOrder', function ($query) use ($request) {
                if ($request->query('purcDoc') != null) {
                    $query->where('purc_doc', $request->query('purcDoc'));
                }
            })
            ->when($request->query('salesDoc'), function ($query) use ($request) {
                $query->where('sales_doc', $request->query('salesDoc'));
            })
            ->when($request->query('serialNumber'), function ($query) use ($request) {
                $query->whereHas('inventoryPackageItem.inventoryPackageItemSn', function ($q) use ($request) {
                    $q->where('serial_number', 'LIKE', '%' . $request->query('serialNumber') . '%');
                });
            })
            ->when($request->query('category') && in_array($request->query('category'), ['parent', 'child']), function ($query) use ($request) {
                $isParent = $request->query('category') == 'parent' ? 1 : 0;
                $query->whereHas('inventoryPackageItem', function ($q) use ($isParent) {
                    $q->where('is_parent', $isParent);
                });
            })
            ->select([
                'sales_doc',
                'purchase_order_detail_id'
            ])
            ->groupBy('sales_doc', 'purchase_order_detail_id')
            ->paginate(10)
            ->appends($request->query());

        foreach ($inventory as $inv) {
            $queryInv = DB::table('inventory_detail')
                ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                ->leftJoin('purchase_order', 'purchase_order_detail.purchase_order_id', '=', 'purchase_order.id')
                ->leftJoin('customer', 'purchase_order.customer_id', '=', 'customer.id')
                ->leftJoin('inventory_package_item', 'inventory_detail.inventory_package_item_id', '=', 'inventory_package_item.id')
                ->where('inventory_detail.qty', '!=', 0)
                ->where('inventory_detail.sales_doc', $inv->sales_doc)
                ->where('inventory_detail.purchase_order_detail_id', $inv->purchase_order_detail_id)
                ->select([
                    'purchase_order.purc_doc',
                    'purchase_order_detail.item',
                    'purchase_order_detail.material',
                    'purchase_order_detail.po_item_desc',
                    'purchase_order_detail.prod_hierarchy_desc',
                    'purchase_order_detail.product_id',
                    'inventory_detail.qty',
                    'inventory_package_item.is_parent',
                    'customer.name as client'
                ])
                ->get();

            $qty = 0;
            foreach ($queryInv as $item) {
                $qty += $item->qty;
            }

            $inv->qty = $qty;
            $inv->purc_doc = $queryInv[0]->purc_doc;
            $inv->material = $queryInv[0]->material;
            $inv->po_item_desc = $queryInv[0]->po_item_desc;
            $inv->prod_hierarchy_desc = $queryInv[0]->prod_hierarchy_desc;
            $inv->product_id = $queryInv[0]->product_id;
            $inv->client = $queryInv[0]->client;
            $inv->is_parent = $queryInv[0]->is_parent ?? 0;
        }

        $products = Product::all();

        $title = 'Inventory';
        return view('inventory.index', compact('title', 'inventory', 'products'));
    }

    public function indexDetail(Request $request): View
    {
        $salesDoc = $request->query('salesDoc');
        $productId = $request->query('id');

        $product = DB::table('purchase_order_detail')
            ->leftJoin('purchase_order', 'purchase_order_detail.purchase_order_id', '=', 'purchase_order.id')
            ->leftJoin('customer', 'customer.id', '=', 'purchase_order.customer_id')
            ->where('sales_doc', $salesDoc)
            ->where('product_id', $productId)
            ->select([
                'customer.name as client_name',
                'purchase_order.purc_doc',
                'purchase_order_detail.sales_doc',
                'purchase_order_detail.material',
                'purchase_order_detail.po_item_desc',
                'purchase_order_detail.prod_hierarchy_desc',
            ])
            ->first();

        // Box
        $dataBox = DB::table('inventory_package_item')
            ->leftJoin('purchase_order_detail', 'inventory_package_item.purchase_order_detail_id', '=', 'purchase_order_detail.id')
            ->leftJoin('inventory_package', 'inventory_package_item.inventory_package_id', '=', 'inventory_package.id')
            ->leftJoin('storage', 'storage.id', '=', 'inventory_package.storage_id')
            ->where('purchase_order_detail.sales_doc', $salesDoc)
            ->where('inventory_package_item.product_id', $productId)
            ->where('inventory_package_item.qty', '!=', 0)
            ->whereNotIn('storage.id', [1, 2, 3, 4])
            ->select([
                'inventory_package.number',
                'inventory_package.reff_number',
                'inventory_package.return',
                'inventory_package.return_from',
                'storage.raw',
                'storage.area',
                'storage.rak',
                'storage.bin',
                'inventory_package_item.id AS inventory_package_item_id',
                'inventory_package_item.qty',
            ])
            ->get();

        foreach ($dataBox as $item) {
            $item->serial_number = DB::table('inventory_package_item_sn')
                ->where('inventory_package_item_id', $item->inventory_package_item_id)
                ->where('qty', '!=', 0)
                ->get();
        }

        // Outbound
        $dataOutbound = DB::table('outbound_detail')
            ->leftJoin('outbound', 'outbound.id', '=', 'outbound_detail.outbound_id')
            ->leftJoin('inventory_package_item', 'inventory_package_item.id', '=', 'outbound_detail.inventory_package_item_id')
            ->leftJoin('purchase_order_detail', 'inventory_package_item.purchase_order_detail_id', '=', 'purchase_order_detail.id')
            ->leftJoin('users', 'users.id', '=', 'outbound.created_by')
            ->where('purchase_order_detail.sales_doc', $salesDoc)
            ->where('purchase_order_detail.product_id', $productId)
            ->latest('outbound.delivery_date')
            ->select([
                'outbound.purc_doc',
                'outbound.number',
                'outbound.type',
                'outbound.deliv_loc',
                'outbound.deliv_dest',
                'outbound.delivery_date',
                'outbound.delivery_note_number',
                'outbound_detail.qty',
                'outbound_detail.id AS outbound_detail_id',
                'users.name'
            ])
            ->get();

        foreach ($dataOutbound as $item) {
            $item->serial_number = DB::table('outbound_detail_sn')
                ->where('outbound_detail_id', $item->outbound_detail_id)
                ->get();
        }

        $title = 'Inventory';
        return view('inventory.index-detail', compact('title', 'dataOutbound', 'dataBox', 'product'));
    }

    public function aging(Request $request): View
    {
        $inventory = InventoryDetail::with('purchaseOrderDetail.purchaseOrder.customer', 'purchaseOrderDetail', 'storage', 'inventoryPackageItem', 'inventoryPackageItem.inventoryPackage')
            ->where('qty', '!=', 0)
            ->whereHas('purchaseOrderDetail.purchaseOrder', function ($purchaseOrder) use ($request) {
                if ($request->query('purc_doc')) {
                    $purchaseOrder->where('purc_doc', $request->query('purc_doc'));
                }
            })
            ->whereHas('purchaseOrderDetail', function ($purchaseOrderDetail) use ($request) {
                if ($request->query('material')) {
                    $purchaseOrderDetail->where('material', $request->query('material'));
                }
            })
            ->whereHas('storage', function ($storage) {
                $storage->whereNotIn('id', [1, 2, 3, 4]);
            })
            ->when($request->query('sales_doc'), function ($q) use ($request) {
                $q->where('sales_doc', $request->query('sales_doc'));
            })
            ->latest()
            ->paginate(10)
            ->appends([
                'purc_doc'  => $request->query('purc_doc'),
                'sales_doc' => $request->query('sales_doc'),
                'material'  => $request->query('material'),
            ]);

        $products = Product::all();

        $title = 'Inventory Aging';
        return view('inventory.aging', compact('title', 'inventory', 'products'));
    }

    public function box(Request $request): View
    {
        $box = InventoryPackage::with('purchaseOrder.customer', 'user', 'storage')
            ->whereNotIn('storage_id', [1, 2, 3, 4])
            ->where('qty', '!=', 0)
            ->whereHas('purchaseOrder', function ($purchaseOrder) use ($request) {
                if ($request->query('purcDoc')) {
                    $purchaseOrder->where('purc_doc', $request->query('purc_doc'));
                }
            })
            ->when($request->query('salesDoc'), function ($q) use ($request) {
                $q->where('purc_doc', '%' . $request->query('salesDoc') . '%');
            })
            ->when($request->query('paNumber'), function ($q) use ($request) {
                $q->where('number', $request->query('paNumber'));
            })
            ->latest()
            ->paginate(10);

        $title = "Inventory Box";
        return view('inventory.box.index', compact('title', 'box'));
    }

    public function boxDetail(Request $request): View
    {
        $products = InventoryPackage::with('inventoryPackageItem', 'inventoryPackageItem.purchaseOrderDetail', 'storage', 'purchaseOrder', 'purchaseOrder.customer')->where('id', $request->query('id'))->get();

        $title = "Inventory Box";
        return view('inventory.box.detail', compact('title', 'products'));
    }

    public function storageInventory(Request $request): View
    {
        $storage = Storage::query()
            ->whereNotIn('id', [1, 2, 3, 4])
            ->whereNull('deleted_at')
            ->when($request->query('raw'), function ($q) use ($request) {
                $q->where('raw', 'LIKE', '%' . $request->query('raw') . '%');
            })
            ->when($request->query('area'), function ($q) use ($request) {
                $q->where('area', 'LIKE', '%' . $request->query('area') . '%');
            })
            ->when($request->query('rak'), function ($q) use ($request) {
                $q->where('rak', 'LIKE', '%' . $request->query('rak') . '%');
            })
            ->when($request->query('bin'), function ($q) use ($request) {
                $q->where('bin', 'LIKE', '%' . $request->query('bin') . '%');
            })
            ->orderBy('raw')
            ->orderBy('area')
            ->orderBy('rak')
            ->orderBy('bin')
            ->paginate(10);

        foreach ($storage as $s) {
            $s->total_qty = DB::table('inventory_detail')
                ->where('storage_id', $s->id)
                ->sum('qty');
        }

        $title = 'Storage Inventory';
        return view('inventory.storage-inventory', compact('title', 'storage'));
    }

    public function storageInventoryDetail(Request $request): View
    {
        $storageId = $request->query('id');
        $storage = Storage::find($storageId);

        $inventory = InventoryDetail::with(['purchaseOrderDetail.purchaseOrder.customer', 'inventoryPackageItem.inventoryPackage'])
            ->where('storage_id', $storageId)
            ->where('qty', '>', 0)
            ->get();

        $title = 'Storage Inventory Detail';
        return view('inventory.storage-inventory-detail', compact('title', 'inventory', 'storage'));
    }

    public function detail(Request $request): View
    {
        $inventoryDetail = DB::table('inventory_detail')
            ->leftJoin('inventory_package_item', 'inventory_detail.inventory_package_item_id', '=', 'inventory_package_item.id')
            ->leftJoin('inventory_package', 'inventory_package_item.inventory_package_id', '=', 'inventory_package.id')
            ->leftJoin('inventory_package_item_sn', 'inventory_package_item_sn.inventory_package_item_id', '=', 'inventory_package_item.id')
            ->where('inventory_detail.id', $request->query('id'))
            ->select([
                'inventory_package_item_sn.serial_number',
                'inventory_package.number',
                'inventory_package.reff_number'
            ])
            ->get();

        $title = 'Inventory Aging';
        return view('inventory.detail', compact('title', 'inventoryDetail'));
    }

    public function cycleCount(Request $request): View
    {
        $dateRange = $request->query('date_range');
        $startDate = null;
        $endDate = null;

        if ($dateRange) {
            $dates = explode(' to ', $dateRange);
            $startDate = $dates[0];
            $endDate = isset($dates[1]) ? $dates[1] : $dates[0];
        } else {
            $startDate = $request->query('startDate', $request->query('date', date('Y-m-d')));
            $endDate = $request->query('endDate', $request->query('date', date('Y-m-d')));
        }

        $cycleCount = InventoryHistory::with('purchaseOrder.customer', 'purchaseOrderDetail', 'user', 'inventoryPackageItem.inventoryPackage', 'inventoryPackageItem.inventoryPackage.storage')
            ->whereHas('purchaseOrder', function ($purchaseOrder) use ($request) {
                if ($request->query('purcDoc')) {
                    $purchaseOrder->where('purc_doc', $request->query('purcDoc'));
                }
            })
            ->whereHas('purchaseOrderDetail', function ($purchaseOrderDetail) use ($request) {
                if ($request->query('purcDoc')) {
                    $purchaseOrderDetail->where('sales_doc', $request->query('salesDoc'));
                }

                if ($request->query('material')) {
                    $purchaseOrderDetail->where('product_id', $request->query('material'));
                }
            })
            ->when($request->query('type') && $request->query('type') != 'all', function ($q) use ($request) {
                $q->where('type',  $request->query('type'));
            })
            ->whereBetween('created_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->latest()
            ->paginate(10)
            ->appends([
                'purcDoc'    => $request->query('purcDoc'),
                'salesDoc'   => $request->query('salesDoc'),
                'material'   => $request->query('material'),
                'type'       => $request->query('type'),
                'date_range' => $dateRange,
                'startDate'  => $startDate,
                'endDate'    => $endDate
            ]);

        $products = Product::all();

        $title = 'Cycle Count';
        return view('inventory.cycle-count', compact('title', 'cycleCount', 'products', 'startDate', 'endDate', 'dateRange'));
    }

    public function cycleCountDetail(Request $request): View
    {
        $cycleCount = InventoryHistory::with('purchaseOrder.customer', 'purchaseOrderDetail', 'user', 'outbound', 'inventoryPackageItem.inventoryPackage', 'inventoryPackageItem.inventoryPackage.storage')->where('id', $request->query('id'))->first();

        $title = 'Cycle Count';
        return view('inventory.cycle-count-detail', compact('title', 'cycleCount'));
    }

    public function cycleCountDownloadPDF(Request $request): \Illuminate\Http\Response
    {
        $cycleCount = InventoryHistory::with('purchaseOrder.customer', 'purchaseOrderDetail', 'inventoryPackageItem.inventoryPackage', 'inventoryPackageItem.inventoryPackage.storage')
            ->whereBetween('created_at', [$request->get('startDate') . ' 00:00:00', $request->get('endDate') . ' 23:59:59']);

        if ($request->get('type') != 'all') {
            $cycleCount = $cycleCount->where('type', $request->get('type'));
        }

        $cycleCount = $cycleCount->get();

        $data = [
            'cycleCount' => $cycleCount
        ];

        $pdf = Pdf::loadView('pdf.cycle-count', $data)->setPaper('a4', 'landscape');;
        return $pdf->stream('Cycle Count.pdf');
    }

    public function cycleCountDownloadExcel(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $cycleCount = InventoryHistory::with('purchaseOrder.customer', 'purchaseOrder.vendor', 'purchaseOrderDetail.purchaseOrder', 'outbound', 'inventoryPackageItem.inventoryPackage', 'inventoryPackageItem.inventoryPackage.storage')
            ->whereBetween('created_at', [$request->get('startDate') . ' 00:00:00', $request->get('endDate') . ' 23:59:59']);

        if ($request->get('type') != 'all') {
            $cycleCount = $cycleCount->where('type', $request->get('type'));
        }

        $cycleCount = $cycleCount->get();

        $sheet->setCellValue('A1', 'Customer name');
        $sheet->setCellValue('B1', 'Vendor name');
        $sheet->setCellValue('C1', 'Pur. Doc.');
        $sheet->setCellValue('D1', 'Sales Doc');
        $sheet->setCellValue('E1', 'Item');
        $sheet->setCellValue('F1', 'Material');
        $sheet->setCellValue('G1', 'PO Item Desc');
        $sheet->setCellValue('H1', 'Prod Hierarchy Desc');
        $sheet->setCellValue('I1', 'Acc Ass Cat');
        $sheet->setCellValue('J1', 'Stor Loc');
        $sheet->setCellValue('K1', 'SLoc Desc');
        $sheet->setCellValue('L1', 'Valuation');
        $sheet->setCellValue('M1', 'PO Itm Qty');
        $sheet->setCellValue('N1', 'Net Price');
        $sheet->setCellValue('O1', 'Crcy');
        $sheet->setCellValue('P1', 'Created On');
        $sheet->setCellValue('Q1', 'QTY');
        $sheet->setCellValue('R1', 'Storage Location');
        $sheet->setCellValue('S1', 'Type');
        $sheet->setCellValue('T1', 'Category');
        $sheet->setCellValue('U1', 'Date');
        $sheet->setCellValue('V1', 'Serial Number');
        $sheet->setCellValue('W1', 'Ref Number');
        $sheet->setCellValue('X1', 'Deliv Loc');
        $sheet->setCellValue('Y1', 'Deliv Dest');
        $sheet->setCellValue('Z1', 'Delivery Note Number');

        $column = 2;
        foreach ($cycleCount as $item) {
            if (in_array($item->inventoryPackageItem?->inventoryPackage?->storage?->id, [2, 3, 4])) {
                $storage = $item->inventoryPackageItem?->inventoryPackage?->storage?->raw;
            } else if ($item->inventoryPackageItem?->inventoryPackage?->storage?->id == 1) {
                $storage = 'Cross Docking';
            } else {
                $storage = $item->inventoryPackageItem?->inventoryPackage?->storage?->raw . ' - ' . $item->inventoryPackageItem?->inventoryPackage?->storage?->area . ' - ' . $item->inventoryPackageItem?->inventoryPackage?->storage?->rak . ' - ' . $item->inventoryPackageItem?->inventoryPackage?->storage?->bin;
            }

            if ($item->type == 'inbound') {
                $refNumber = $item->inventoryPackageItem?->inventoryPackage?->number ?? '-';
                $delivLoc = '-';
                $delivDest = '-';
                $deliveryNoteNumber = '-';
            } elseif ($item->type == 'outbound') {
                $refNumber = $item->outbound?->number ?? '-';
                $delivLoc = $item->outbound?->deliv_loc ?? '-';
                $delivDest = $item->outbound?->deliv_dest ?? '-';
                $deliveryNoteNumber = $item->outbound?->delivery_note_number ?? '-';
            } else {
                $refNumber = '-';
                $delivLoc = '-';
                $delivDest = '-';
                $deliveryNoteNumber = '-';
            }

            $serials = json_decode($item->serial_number ?: '[]', true) ?: [];
            $snList = count($serials) > 0 ? $serials : ['-'];

            $customerName = data_get($item, 'purchaseOrderDetail.customer_name');
            if (!$customerName || $customerName == '-') {
                $customerName = data_get($item, 'purchaseOrder.customer.name', '-');
            }

            $vendorName = data_get($item, 'purchaseOrderDetail.vendor_name');
            if (!$vendorName || $vendorName == '-') {
                $vendorName = data_get($item, 'purchaseOrder.vendor.name', '-');
            }

            foreach ($snList as $sn) {
                $sheet->setCellValue('A' . $column, (string)$customerName);
                $sheet->setCellValue('B' . $column, (string)$vendorName);
                $sheet->setCellValue('C' . $column, data_get($item, 'purchaseOrderDetail.purchaseOrder.purc_doc', '-'));
                $sheet->setCellValue('D' . $column, data_get($item, 'purchaseOrderDetail.sales_doc', '-'));
                $sheet->setCellValue('E' . $column, data_get($item, 'purchaseOrderDetail.item', '-'));
                $sheet->setCellValue('F' . $column, data_get($item, 'purchaseOrderDetail.material', '-'));
                $sheet->setCellValue('G' . $column, data_get($item, 'purchaseOrderDetail.po_item_desc', '-'));
                $sheet->setCellValue('H' . $column, data_get($item, 'purchaseOrderDetail.prod_hierarchy_desc', '-'));
                $sheet->setCellValue('I' . $column, data_get($item, 'purchaseOrderDetail.acc_ass_cat', '-'));
                $sheet->setCellValue('J' . $column, data_get($item, 'purchaseOrderDetail.stor_loc', '-'));
                $sheet->setCellValue('K' . $column, data_get($item, 'purchaseOrderDetail.sloc_desc', '-'));
                $sheet->setCellValue('L' . $column, data_get($item, 'purchaseOrderDetail.valuation', '-'));
                $sheet->setCellValue('M' . $column, (string) data_get($item, 'purchaseOrderDetail.po_item_qty', 0));
                $sheet->setCellValue('N' . $column, (string) data_get($item, 'purchaseOrderDetail.net_order_price', 0));
                $sheet->setCellValue('O' . $column, data_get($item, 'purchaseOrderDetail.currency', '-'));
                $sheet->setCellValue('P' . $column, data_get($item, 'purchaseOrderDetail.price_date', '-'));
                $sheet->setCellValue('Q' . $column, (string) $item->qty);
                $sheet->setCellValue('R' . $column, $storage);
                $sheet->setCellValue('S' . $column, (string) $item->type);
                $sheet->setCellValue('T' . $column, $item->inventoryPackageItem?->is_parent ? 'Parent' : 'Child');
                $sheet->setCellValue('U' . $column, optional($item->created_at)->format('Y-m-d H:i:s') ?? '');
                $sheet->setCellValue('V' . $column, (string) $sn);
                $sheet->setCellValue('W' . $column, $refNumber);
                $sheet->setCellValue('X' . $column, $delivLoc);
                $sheet->setCellValue('Y' . $column, $delivDest);
                $sheet->setCellValue('Z' . $column, $deliveryNoteNumber);
                $column++;
            }
        }

        $writer = new Xlsx($spreadsheet);

        $fileName = 'Report Cycle Count ' . date('Y-m-d H_i_s') . '.xlsx';
        $tempFile = tempnam(sys_get_temp_dir(), 'cycle_count_') . '.xlsx';
        $writer->save($tempFile);

        $response = response()->download($tempFile, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment;filename=\"$fileName\"",
            'Cache-Control' => 'max-age=0',
        ]);

        register_shutdown_function(function () use ($tempFile) {
            if (file_exists($tempFile)) {
                unlink($tempFile);
            }
        });

        return $response;
    }

    public function transferLocation(Request $request): View
    {
        $transfer = TransferLocation::with('inventoryPackage', 'oldLocation', 'newLocation', 'user')->latest()->paginate(10);

        $title = 'Transfer Location';
        return view('inventory.transfer-location.index', compact('title', 'transfer'));
    }

    public function transferLocationCreate(): View
    {
        $listBox = InventoryPackage::where('qty', '!=', 0)
            ->whereNotIn('storage_id', [1, 2, 3, 4])
            ->get();

        $storageRaw = Storage::whereNull('area')->whereNull('rak')->whereNull('bin')->whereNotIn('id', [1, 2, 3, 4])->whereNull('deleted_at')->select('raw')->distinct()->get();

        $title = 'Transfer Location';
        return view('inventory.transfer-location.create', compact('title', 'listBox', 'storageRaw'));
    }

    public function transferLocationFindNumber(Request $request): \Illuminate\Http\JsonResponse
    {
        $package = InventoryPackage::with('purchaseOrder')->where('number', $request->get('paNumber'))->first();
        $products = InventoryPackageItem::with('purchaseOrderDetail')->where('inventory_package_id', $package->id)->get();

        return response()->json([
            'status'    => true,
            'data'      => $products
        ]);
    }

    public function transferLocationStore(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('inventory_transfer_location')->info('Transfer Location Started', ['user_id' => Auth::id()]);

            $inventoryPackage = InventoryPackage::where('number', $request->post('paNumber'))->first();
            $inventoryPackageItem = InventoryPackageItem::where('inventory_package_id', $inventoryPackage->id)->get();

            TransferLocation::create([
                'inventory_package_id'  => $inventoryPackage->id,
                'old_storage'           => $inventoryPackage->storage_id,
                'new_storage'           => $request->post('storageId'),
                'created_by'            => Auth::id()
            ]);

            InventoryPackage::where('number', $request->post('paNumber'))
                ->update([
                    'storage_id' => $request->post('storageId'),
                ]);

            foreach ($inventoryPackageItem as $item) {
                InventoryDetail::where('inventory_package_item_id', $item->id)
                    ->update([
                        'storage_id' => $request->post('storageId'),
                    ]);
            }

            DB::commit();
            return response()->json([
                'status'    => true,
            ]);
        } catch (\Exception $err) {
            DB::rollBack();
            Log::channel('inventory_transfer_location')->error('Transfer Location Failed: ' . $err->getMessage());
            Log::error($err->getMessage());
            Log::error($err->getLine());
            return response()->json([
                'status'    => false,
            ]);
        }
    }

    public function changeTypeProduct(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            Log::channel('inventory_change_type')->info('Change Type Product Started', ['id' => $request->post('id'), 'user_id' => Auth::id()]);
            InventoryPackageItem::where('id', $request->post('id'))->update([
                'is_parent' => $request->post('isParent') == 1 ? 0 : 1,
            ]);
            Log::channel('inventory_change_type')->info('Change Type Product Success', ['id' => $request->post('id')]);

            return response()->json([
                'status'    => true,
            ]);
        } catch (\Exception $e) {
            Log::channel('inventory_change_type')->error('Change Type Product Failed: ' . $e->getMessage());
            return response()->json([
                'status'    => false,
            ]);
        }
    }

    public function changeNewBox(Request $request): View
    {
        $inventoryPackage = InventoryPackage::with('storage', 'purchaseOrder')->find($request->query('packageId'));
        $listBox = InventoryPackage::whereNotIn('storage_id', [1, 2, 3, 4])->whereNot('id', $request->query('packageId'))->get();
        $products = DB::table('inventory_package_item')
            ->leftJoin('inventory_package_item_sn', 'inventory_package_item_sn.inventory_package_item_id', '=', 'inventory_package_item.id')
            ->leftJoin('purchase_order_detail', 'inventory_package_item.purchase_order_detail_id', '=', 'purchase_order_detail.id')
            ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
            ->where('inventory_package_item.inventory_package_id', $inventoryPackage->id)
            ->where('inventory_package_item.qty', '!=', 0)
            ->select([
                'inventory_package_item.id',
                'inventory_package_item.inventory_package_id',
                'inventory_package_item.product_id',
                'inventory_package_item.is_parent',
                'inventory_package_item.inventory_item_id',
                'purchase_order.purc_doc',
                'purchase_order_detail.id AS purchase_order_detail_id',
                'purchase_order_detail.item',
                'purchase_order_detail.sales_doc',
                'purchase_order_detail.material',
                'purchase_order_detail.po_item_desc',
                'purchase_order_detail.prod_hierarchy_desc',
                'inventory_package_item_sn.id AS sn_id',
                'inventory_package_item_sn.serial_number',
                'purchase_order_detail.purchase_order_id'
            ])
            ->get();

        $storageRaw = Storage::where('raw', '!=', '-')
            ->whereNull('area')
            ->whereNull('rak')
            ->whereNull('bin')
            ->whereNotIn('id', [1, 2, 3, 4])
            ->whereNull('deleted_at')
            ->select('raw')
            ->distinct()
            ->get();

        $title = 'Inventory Box';
        return view('inventory.box.change-new-box', compact('title', 'inventoryPackage', 'listBox', 'products', 'storageRaw'));
    }

    public function changeNewBoxStore(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('inventory_change_box')->info('Change New Box Started', ['user_id' => Auth::id()]);

            $inventoryPackage = InventoryPackage::create([
                'purchase_order_id' => $request->post('purchaseOrderId'),
                'storage_id'        => $request->post('storageId'),
                'number'            => 'PA-' . date('YmdHis') . rand(100, 999),
                'reff_number'       => $request->post('reffNumber'),
                'qty_item'          => 0,
                'qty'               => 0,
                'sales_docs'        => json_encode([]),
                'created_by'        => Auth::id()
            ]);

            $qtyItem = 0;
            foreach ($request->post('changeProducts') as $product) {
                $checkInventoryPackageItem = InventoryPackageItem::where('inventory_package_id', $inventoryPackage->id)
                    ->where('product_id', $product['product_id'])
                    ->where('purchase_order_detail_id', $product['purchase_order_detail_id'])
                    ->first();

                if ($checkInventoryPackageItem == null) {
                    $inventoryPackageItem = InventoryPackageItem::create([
                        'inventory_package_id'      => $inventoryPackage->id,
                        'product_id'                => $product['product_id'],
                        'purchase_order_detail_id'  => $product['purchase_order_detail_id'],
                        'is_parent'                 => $product['is_parent'],
                        'qty'                       => 1,
                    ]);

                    $inventory = Inventory::where('purchase_order_id', $product['purchase_order_id'])->where('type', 'inv')->first();
                    $productAging = InventoryDetail::where('inventory_package_item_id', $product['id'])
                        ->where('purchase_order_detail_id', $product['purchase_order_detail_id'])
                        ->first();

                    InventoryDetail::create([
                        'inventory_id'              => $inventory->id,
                        'purchase_order_detail_id'  => $product['purchase_order_detail_id'],
                        'storage_id'                => $inventoryPackage->storage_id,
                        'inventory_package_item_id' => $inventoryPackageItem->id,
                        'sales_doc'                 => $product['sales_doc'],
                        'qty'                       => 1,
                        'aging_date'                => $productAging->aging_date,
                    ]);

                    $inventoryPackageItemId = $inventoryPackageItem->id;
                } else {
                    $productAging = InventoryDetail::where('inventory_package_item_id', $product['id'])
                        ->where('purchase_order_detail_id', $product['purchase_order_detail_id'])
                        ->first();
                    $checkInventoryDetail = InventoryDetail::where('storage_id', $inventoryPackage->storage_id)
                        ->where('purchase_order_detail_id', $product['purchase_order_detail_id'])
                        ->where('inventory_package_item_id', $checkInventoryPackageItem->id)
                        ->whereDate('aging_date', Carbon::parse($productAging->aging_date)->format('Y-m-d'))
                        ->first();
                    if ($checkInventoryDetail == null) {
                        $inventory = Inventory::where('purchase_order_id', $product['purchase_order_id'])->where('type', 'inv')->first();
                        InventoryDetail::create([
                            'inventory_id'              => $inventory->id,
                            'purchase_order_detail_id'  => $product['purchase_order_detail_id'],
                            'storage_id'                => $inventoryPackage->storage_id,
                            'inventory_package_item_id' => $checkInventoryPackageItem->id,
                            'sales_doc'                 => $product['sales_doc'],
                            'qty'                       => 1,
                            'aging_date'                => $productAging->aging_date,
                        ]);
                    } else {
                        InventoryDetail::where('id', $checkInventoryDetail->id)->increment('qty', 1);
                    }

                    InventoryPackageItem::where('id', $checkInventoryPackageItem->id)->increment('qty', 1);
                    $inventoryPackageItemId = $checkInventoryPackageItem->id;
                }

                InventoryPackageItemSN::create([
                    'inventory_package_item_id' => $inventoryPackageItemId,
                    'serial_number'             => $product['serial_number'],
                    'qty'                       => 1
                ]);

                // Decrement Inventory Package
                InventoryPackage::where('id', $product['inventory_package_id'])->decrement('qty', 1);
                InventoryPackageItem::where('id', $product['id'])->decrement('qty', 1);
                InventoryPackageItemSN::where('id', $product['sn_id'])->delete();
            }

            // Update QTY Inv Package
            InventoryPackage::where('id', $inventoryPackage->id)->update([
                'qty_item'  => $qtyItem,
                'qty'       => count($request->post('changeProducts'))
            ]);

            DB::commit();
            return response()->json([
                'status'    => true,
            ]);
        } catch (\Exception $err) {
            DB::rollBack();
            Log::channel('inventory_change_box')->error('Change New Box Failed: ' . $err->getMessage());
            Log::error($err->getMessage());
            Log::error($err->getLine());
            return response()->json([
                'status'    => false,
            ]);
        }
    }

    public function changeBox(Request $request): View
    {
        $inventoryPackage = InventoryPackage::with('storage', 'purchaseOrder')->find($request->query('packageId'));
        $listBox = InventoryPackage::whereNotIn('storage_id', [1, 2, 3, 4])->whereNot('id', $request->query('packageId'))->get();
        $products = DB::table('inventory_package_item')
            ->leftJoin('inventory_package_item_sn', 'inventory_package_item_sn.inventory_package_item_id', '=', 'inventory_package_item.id')
            ->leftJoin('purchase_order_detail', 'inventory_package_item.purchase_order_detail_id', '=', 'purchase_order_detail.id')
            ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
            ->where('inventory_package_item.inventory_package_id', $inventoryPackage->id)
            ->where('inventory_package_item.qty', '!=', 0)
            ->select([
                'inventory_package_item.id',
                'inventory_package_item.inventory_package_id',
                'inventory_package_item.product_id',
                'inventory_package_item.is_parent',
                'inventory_package_item.inventory_item_id',
                'purchase_order.purc_doc',
                'purchase_order_detail.id AS purchase_order_detail_id',
                'purchase_order_detail.item',
                'purchase_order_detail.sales_doc',
                'purchase_order_detail.material',
                'purchase_order_detail.po_item_desc',
                'purchase_order_detail.prod_hierarchy_desc',
                'inventory_package_item_sn.id AS sn_id',
                'inventory_package_item_sn.serial_number',
                'purchase_order_detail.purchase_order_id'
            ])
            ->get();

        $title = 'Inventory Box';
        return view('inventory.box.change', compact('title', 'inventoryPackage', 'listBox', 'products'));
    }

    public function changeBoxStore(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('inventory_change_box')->info('Change Box Started', ['user_id' => Auth::id()]);

            $inventoryPackage = InventoryPackage::find($request->post('newBox'));

            foreach ($request->post('changeProducts') as $product) {
                $checkPackageItem = InventoryPackageItem::where('inventory_package_id', $inventoryPackage->id)
                    ->where('purchase_order_detail_id', $product['purchase_order_detail_id'])
                    ->first();

                if ($checkPackageItem == null) {
                    $newInventoryPackageItem = InventoryPackageItem::where('inventory_package_id', $inventoryPackage->id)
                        ->where('product_id', $product['product_id'])
                        ->where('purchase_order_detail_id', $product['purchase_order_detail_id'])
                        ->where('type', 'inv')
                        ->first();

                    if ($newInventoryPackageItem == null) {
                        $inventoryPackageItem = InventoryPackageItem::create([
                            'inventory_package_id'      => $inventoryPackage->id,
                            'product_id'                => $product['product_id'],
                            'purchase_order_detail_id'  => $product['purchase_order_detail_id'],
                            'is_parent'                 => $product['is_parent'],
                            'qty'                       => 1,
                        ]);
                        $inventoryPackageItemId = $inventoryPackageItem->id;
                    } else {
                        InventoryPackageItem::where('id', $newInventoryPackageItem->id)->increment('qty', 1);
                        $inventoryPackageItemId = $newInventoryPackageItem->id;
                    }

                    $productAging = InventoryDetail::where('inventory_package_item_id', $product['id'])
                        ->where('purchase_order_detail_id', $product['purchase_order_detail_id'])
                        ->first();
                    $checkInventoryDetail = InventoryDetail::where('storage_id', $inventoryPackage->storage_id)
                        ->where('purchase_order_detail_id', $product['purchase_order_detail_id'])
                        ->where('inventory_package_item_id', $inventoryPackageItemId)
                        ->whereDate('aging_date', Carbon::parse($productAging->aging_date)->format('Y-m-d'))
                        ->first();
                    if ($checkInventoryDetail == null) {
                        $inventory = Inventory::where('purchase_order_id', $product['purchase_order_id'])->where('type', 'inv')->first();
                        InventoryDetail::create([
                            'inventory_id'              => $inventory->id,
                            'purchase_order_detail_id'  => $product['purchase_order_detail_id'],
                            'storage_id'                => $inventoryPackage->storage_id,
                            'inventory_package_item_id' => $inventoryPackageItemId,
                            'sales_doc'                 => $product['sales_doc'],
                            'qty'                       => 1,
                            'aging_date'                => $productAging->aging_date,
                        ]);
                    } else {
                        InventoryDetail::where('id', $checkInventoryDetail->id)->increment('qty', 1);
                    }

                    // Decrement Inventory Detail
                    InventoryDetail::where('id', $productAging->id)->decrement('qty', 1);
                } else {
                    $productAging = InventoryDetail::where('inventory_package_item_id', $product['id'])
                        ->where('purchase_order_detail_id', $product['purchase_order_detail_id'])
                        ->first();
                    $checkInventoryDetail = InventoryDetail::where('storage_id', $inventoryPackage->storage_id)
                        ->where('purchase_order_detail_id', $product['purchase_order_detail_id'])
                        ->where('inventory_package_item_id', $checkPackageItem->id)
                        ->whereDate('aging_date', Carbon::parse($productAging->aging_date)->format('Y-m-d'))
                        ->first();
                    if ($checkInventoryDetail == null) {
                        $inventory = Inventory::where('purchase_order_id', $product['purchase_order_id'])->where('type', 'inv')->first();
                        $inventoryPackageItem = InventoryPackageItem::create([
                            'inventory_package_id'      => $inventoryPackage->id,
                            'product_id'                => $product['product_id'],
                            'purchase_order_detail_id'  => $product['purchase_order_detail_id'],
                            'is_parent'                 => $product['is_parent'],
                            'qty'                       => 1,
                        ]);
                        InventoryDetail::create([
                            'inventory_id'              => $inventory->id,
                            'purchase_order_detail_id'  => $product['purchase_order_detail_id'],
                            'storage_id'                => $inventoryPackage->storage_id,
                            'inventory_package_item_id' => $inventoryPackageItem->id,
                            'sales_doc'                 => $product['sales_doc'],
                            'qty'                       => 1,
                            'aging_date'                => $productAging->aging_date,
                        ]);
                        $inventoryPackageItemId = $inventoryPackageItem->id;
                    } else {
                        InventoryPackageItem::where('id', $checkPackageItem->id)->increment('qty', 1);
                        InventoryDetail::where('id', $checkInventoryDetail->id)->increment('qty', 1);
                        $inventoryPackageItemId = $checkPackageItem->id;
                    }

                    // Decrement Inventory Detail
                    InventoryDetail::where('id', $productAging->id)->decrement('qty', 1);
                }

                InventoryPackageItemSN::where('id', $product['sn_id'])->update(['inventory_package_item_id' => $inventoryPackageItemId]);

                // Increment
                InventoryPackage::where('id', $inventoryPackage->id)->increment('qty', 1);

                // Decrement
                InventoryPackage::where('id', $product['inventory_package_id'])->decrement('qty', 1);
                InventoryPackageItem::where('id', $product['id'])->decrement('qty', 1);
            }

            DB::commit();
            return response()->json([
                'status'    => true,
            ]);
        } catch (\Exception $err) {
            DB::rollBack();
            Log::channel('inventory_change_box')->error('Change Box Failed: ' . $err->getMessage());
            Log::error($err->getMessage());
            Log::error($err->getLine());
            return response()->json([
                'status'    => false,
            ]);
        }
    }

    // Mobile App
    public function indexMobile(Request $request): View
    {
        $inventory = DB::table('inventory')
            ->leftJoin('inventory_detail', 'inventory_detail.inventory_id', '=', 'inventory.id')
            ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
            ->leftJoin('purchase_order', 'purchase_order.id', '=', 'inventory.purchase_order_id')
            ->leftJoin('customer', 'customer.id', '=', 'purchase_order.customer_id')
            ->leftJoin('inventory_package_item', 'inventory_package_item.id', '=', 'inventory_detail.inventory_package_item_id')
            ->where('inventory.type', 'inv')
            ->where('inventory_detail.qty', '!=', 0)
            ->when($request->query('purcDoc'), function ($query) use ($request) {
                $query->where('purchase_order.purc_doc', 'LIKE', '%' . $request->query('purcDoc') . '%');
            })
            ->when($request->query('salesDoc'), function ($query) use ($request) {
                $query->where('purchase_order_detail.sales_doc', 'LIKE', '%' . $request->query('salesDoc') . '%');
            })
            ->when($request->query('material'), function ($query) use ($request) {
                $query->where('purchase_order_detail.material', 'LIKE', '%' . $request->query('material') . '%');
            })
            ->when($request->query('customer'), function ($query) use ($request) {
                $query->where('customer.name', 'LIKE', '%' . $request->query('customer') . '%');
            })
            ->select([
                'purchase_order.purc_doc',
                'purchase_order_detail.sales_doc',
                'purchase_order_detail.product_id',
                'purchase_order_detail.material',
                'purchase_order_detail.po_item_desc',
                'purchase_order_detail.prod_hierarchy_desc',
                'inventory_package_item.is_parent',
                'customer.name as client_name',
                DB::raw('SUM(inventory_detail.qty) AS qty'),
                (shouldHidePrices() ? DB::raw('0 AS nominal') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) AS nominal')),
            ])
            ->groupBy([
                'purchase_order.purc_doc',
                'purchase_order_detail.sales_doc',
                'purchase_order_detail.material',
                'purchase_order_detail.product_id',
                'purchase_order_detail.po_item_desc',
                'purchase_order_detail.prod_hierarchy_desc',
                'inventory_package_item.is_parent',
                'customer.name',
            ])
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

        return view('mobile.inventory.index', compact('inventory', 'customer', 'products'));
    }

    public function indexDetailMobile(Request $request): View
    {
        $purcDoc = $request->query('po');
        $salesDoc = $request->query('so');
        $productId = $request->query('id');

        $product = Product::find($productId);
        $purchaseOrderDetailArray = PurchaseOrderDetail::where('sales_doc', $salesDoc)->where('product_id', $productId)->pluck('id');

        $inventoryPackageItem = InventoryPackageItem::with('inventoryPackage')
            ->whereIn('purchase_order_detail_id', $purchaseOrderDetailArray)
            ->whereHas('inventoryPackage', function ($query) {
                $query->whereNotIn('storage_id', [1, 2, 3, 4]);
            })
            ->sum('qty');

        $purchaseOrderDetail = PurchaseOrderDetail::where('sales_doc', $salesDoc)->where('product_id', $productId)->first();

        $inventoryNominal = shouldHidePrices() ? 0 : ($inventoryPackageItem * $purchaseOrderDetail->net_order_price);

        $outboundDetail = DB::table('outbound_detail')
            ->leftJoin('outbound', 'outbound.id', '=', 'outbound_detail.outbound_id')
            ->leftJoin('inventory_package_item', 'inventory_package_item.id', '=', 'outbound_detail.inventory_package_item_id')
            ->where('inventory_package_item.purchase_order_detail_id', $purchaseOrderDetail->id)
            ->where('outbound.type', 'outbound')
            ->sum('outbound_detail.qty');
        $outboundNominal = shouldHidePrices() ? 0 : ($outboundDetail * $purchaseOrderDetail->net_order_price);

        $serialNumberOutbound = DB::table('outbound')
            ->leftJoin('outbound_detail', 'outbound_detail.outbound_id', '=', 'outbound.id')
            ->leftJoin('inventory_package_item', 'inventory_package_item.id', '=', 'outbound_detail.inventory_package_item_id')
            ->leftJoin('outbound_detail_sn', 'outbound_detail_sn.outbound_detail_id', '=', 'outbound_detail.id')
            ->where('outbound.type', 'outbound')
            ->where('outbound.status', 'outbound')
            ->where('inventory_package_item.purchase_order_detail_id', $purchaseOrderDetail->id)
            ->select([
                'outbound_detail_sn.serial_number'
            ])
            ->get();

        $serialNumberStock = DB::table('inventory_package')
            ->leftJoin('inventory_package_item', 'inventory_package_item.inventory_package_id', '=', 'inventory_package.id')
            ->leftJoin('inventory_package_item_sn', 'inventory_package_item_sn.inventory_package_item_id', '=', 'inventory_package_item.id')
            ->whereNotIn('inventory_package.storage_id', [1, 2, 3, 4])
            ->where('inventory_package_item.qty', '!=', 0)
            ->where('inventory_package_item_sn.qty', '!=', 0)
            ->whereIn('inventory_package_item.purchase_order_detail_id', $purchaseOrderDetailArray)
            ->select([
                'serial_number',
            ])
            ->get();

        return view('mobile.inventory.detail', compact('product', 'inventoryPackageItem', 'inventoryNominal', 'outboundDetail', 'outboundNominal', 'serialNumberStock', 'serialNumberOutbound'));
    }

    public function boxMobile(): View
    {
        $box = InventoryPackage::with('purchaseOrder', 'storage')->whereNotIn('storage_id', [1, 2, 3, 4])->latest()->paginate(5);

        return view('mobile.inventory.box', compact('box'));
    }

    public function boxDetailMobile(Request $request): View
    {
        $box = InventoryPackage::with('purchaseOrder', 'storage')->where('id', $request->query('id'))->first();
        $detail = InventoryPackageItem::with('purchaseOrderDetail')->where('inventory_package_id', $request->query('id'))->get();

        return view('mobile.inventory.box-detail', compact('box', 'detail'));
    }

    public function agingMobile(): View
    {
        $queryAging = DB::table('inventory_detail')
            ->leftJoin('purchase_order_detail', 'purchase_order_detail.id', '=', 'inventory_detail.purchase_order_detail_id')
            ->where('qty', '!=', 0);

        $agingType1 = (clone $queryAging)->whereBetween('inventory_detail.aging_date', [Carbon::now()->subDays(90)->startOfDay(), Carbon::now()->subDays(0)->endOfDay()])
            ->select([
                (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total')),
                DB::raw('SUM(inventory_detail.qty) as qty'),
            ])
            ->first();

        $agingType2 = (clone $queryAging)->whereBetween('inventory_detail.aging_date', [Carbon::now()->subDays(180)->startOfDay(), Carbon::now()->subDays(91)->endOfDay()])
            ->select([
                (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total')),
                DB::raw('SUM(inventory_detail.qty) as qty'),
            ])
            ->first();

        $agingType3 = (clone $queryAging)->whereBetween('inventory_detail.aging_date', [Carbon::now()->subDays(365)->startOfDay(), Carbon::now()->subDays(181)->endOfDay()])
            ->select([
                (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total')),
                DB::raw('SUM(inventory_detail.qty) as qty'),
            ])
            ->first();

        $agingType4 = (clone $queryAging)->where('inventory_detail.aging_date', '<', Carbon::now()->subDays(365)->startOfDay())
            ->select([
                (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total')),
                DB::raw('SUM(inventory_detail.qty) as qty'),
            ])
            ->first();

        return view('mobile.inventory.aging', compact('agingType1', 'agingType2', 'agingType3', 'agingType4'));
    }

    public function agingDetailMobile(Request $request): View
    {
        switch ($request->query('type')) {
            case 1:
                $text = '1 - 90 Day';
                $start = Carbon::now()->subDays(90)->startOfDay();
                $end = Carbon::now()->subDays(1)->endOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->leftJoin('customer', 'customer.id', '=', 'purchase_order.customer_id')
                    ->leftJoin('vendor', 'vendor.id', '=', 'purchase_order.vendor_id')
                    ->whereBetween('inventory_detail.aging_date', [$start, $end])
                    ->where('inventory_detail.qty', '!=', 0)
                    ->select([
                        'purchase_order.purc_doc',
                        'customer.name AS customer_name',
                        'vendor.name AS vendor_name',
                    ])
                    ->groupBy([
                        'purchase_order.purc_doc',
                        'customer.name',
                        'vendor.name',
                    ])
                    ->paginate(10)
                    ->appends([
                        'type' => $request->query('type')
                    ]);

                break;
            case 2:
                $text = '91 - 180 Day';
                $start = Carbon::now()->subDays(180)->startOfDay();
                $end = Carbon::now()->subDays(91)->endOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->whereBetween('inventory_detail.aging_date', [$start, $end])
                    ->leftJoin('customer', 'customer.id', '=', 'purchase_order.customer_id')
                    ->leftJoin('vendor', 'vendor.id', '=', 'purchase_order.vendor_id')
                    ->whereBetween('inventory_detail.aging_date', [$start, $end])
                    ->where('inventory_detail.qty', '!=', 0)
                    ->select([
                        'purchase_order.purc_doc',
                        'customer.name AS customer_name',
                        'vendor.name AS vendor_name',
                    ])
                    ->groupBy([
                        'purchase_order.purc_doc',
                        'customer.name',
                        'vendor.name',
                    ])
                    ->paginate(10)
                    ->appends([
                        'type' => $request->query('type')
                    ]);

                break;
            case 3:
                $text = '181 - 365 Day';
                $start = Carbon::now()->subDays(365)->startOfDay();
                $end = Carbon::now()->subDays(181)->endOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->whereBetween('inventory_detail.aging_date', [$start, $end])
                    ->leftJoin('customer', 'customer.id', '=', 'purchase_order.customer_id')
                    ->leftJoin('vendor', 'vendor.id', '=', 'purchase_order.vendor_id')
                    ->whereBetween('inventory_detail.aging_date', [$start, $end])
                    ->where('inventory_detail.qty', '!=', 0)
                    ->select([
                        'purchase_order.purc_doc',
                        'customer.name AS customer_name',
                        'vendor.name AS vendor_name',
                    ])
                    ->groupBy([
                        'purchase_order.purc_doc',
                        'customer.name',
                        'vendor.name',
                    ])
                    ->paginate(10)
                    ->appends([
                        'type' => $request->query('type')
                    ]);
                break;
            case 4:
                $text = '> 365 Day';
                $start = Carbon::now()->subDays(365)->startOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->where('inventory_detail.aging_date', '<', $start)
                    ->leftJoin('customer', 'customer.id', '=', 'purchase_order.customer_id')
                    ->leftJoin('vendor', 'vendor.id', '=', 'purchase_order.vendor_id')
                    ->where('inventory_detail.qty', '!=', 0)
                    ->select([
                        'purchase_order.purc_doc',
                        'customer.name AS customer_name',
                        'vendor.name AS vendor_name',
                    ])
                    ->groupBy([
                        'purchase_order.purc_doc',
                        'customer.name',
                        'vendor.name',
                    ])
                    ->paginate(10)
                    ->appends([
                        'type' => $request->query('type')
                    ]);
                break;
        }

        $type = $request->query('type');
        return view('mobile.inventory.aging-detail', compact('text', 'inventoryDetail', 'type'));
    }

    public function agingDetailListMobile(Request $request): View
    {
        switch ($request->query('type')) {
            case 1:
                $text = '1 - 90 Day';
                $start = Carbon::now()->subDays(90)->startOfDay();
                $end = Carbon::now()->subDays(1)->endOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->whereBetween('inventory_detail.aging_date', [$start, $end])
                    ->where('inventory_detail.qty', '!=', 0)
                    ->where('purchase_order.purc_doc', $request->query('po'))
                    ->select([
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc',
                        'inventory_detail.aging_date',
                        DB::raw('SUM(inventory_detail.qty) as qty'),
                        (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total'))
                    ])
                    ->groupBy(
                        'purchase_order.purc_doc',
                        'inventory_detail.aging_date',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc'
                    )
                    ->paginate(10)
                    ->appends([
                        'type'  => $request->query('type'),
                        'po'    => $request->query('po')
                    ]);

                break;
            case 2:
                $text = '91 - 180 Day';
                $start = Carbon::now()->subDays(180)->startOfDay();
                $end = Carbon::now()->subDays(91)->endOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->whereBetween('inventory_detail.aging_date', [$start, $end])
                    ->where('inventory_detail.qty', '!=', 0)
                    ->where('purchase_order.purc_doc', $request->query('po'))
                    ->select([
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc',
                        'inventory_detail.aging_date',
                        DB::raw('SUM(inventory_detail.qty) as qty'),
                        (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total'))
                    ])
                    ->groupBy(
                        'purchase_order.purc_doc',
                        'inventory_detail.aging_date',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc'
                    )
                    ->paginate(10)
                    ->appends([
                        'type'  => $request->query('type'),
                        'po'    => $request->query('po')
                    ]);

                break;
            case 3:
                $text = '181 - 365 Day';
                $start = Carbon::now()->subDays(365)->startOfDay();
                $end = Carbon::now()->subDays(181)->endOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->whereBetween('inventory_detail.aging_date', [$start, $end])
                    ->where('inventory_detail.qty', '!=', 0)
                    ->where('purchase_order.purc_doc', $request->query('po'))
                    ->select([
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc',
                        'inventory_detail.aging_date',
                        DB::raw('SUM(inventory_detail.qty) as qty'),
                        (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total'))
                    ])
                    ->groupBy(
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'inventory_detail.aging_date',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc'
                    )
                    ->paginate(10)
                    ->appends([
                        'type'  => $request->query('type'),
                        'po'    => $request->query('po')
                    ]);
                break;
            case 4:
                $text = '> 365 Day';
                $start = Carbon::now()->subDays(365)->startOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->where('inventory_detail.aging_date', '<', $start)
                    ->where('inventory_detail.qty', '!=', 0)
                    ->where('purchase_order.purc_doc', $request->query('po'))
                    ->select([
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc',
                        'inventory_detail.aging_date',
                        DB::raw('SUM(inventory_detail.qty) as qty'),
                        (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total'))
                    ])
                    ->groupBy(
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'inventory_detail.aging_date',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc'
                    )
                    ->paginate(10)
                    ->appends([
                        'type'  => $request->query('type'),
                        'po'    => $request->query('po')
                    ]);
                break;
        }

        $type = $request->query('type');
        return view('mobile.inventory.aging-detail-list', compact('text', 'inventoryDetail', 'type'));
    }

    public function downloadExcel(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $sheet->setCellValue('A1', 'Client');
        $sheet->setCellValue('B1', 'Purc Doc');
        $sheet->setCellValue('C1', 'Sales Doc');
        $sheet->setCellValue('D1', 'Material');
        $sheet->setCellValue('E1', 'PO Item Desc');
        $sheet->setCellValue('F1', 'Prod Hierarchy Desc');
        $sheet->setCellValue('G1', 'Category');
        $sheet->setCellValue('H1', 'Stock');
        $sheet->setCellValue('I1', 'Nominal USD');
        $sheet->setCellValue('J1', 'Nominal IDR');
        $sheet->setCellValue('K1', 'Serial Number');

        $inventoryDetail = DB::table('inventory_detail')
            ->leftJoin('purchase_order_detail', 'purchase_order_detail.id', '=', 'inventory_detail.purchase_order_detail_id')
            ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
            ->leftJoin('customer', 'customer.id', '=', 'purchase_order.customer_id')
            ->leftJoin('inventory_package_item', 'inventory_package_item.id', '=', 'inventory_detail.inventory_package_item_id')
            ->where('inventory_detail.qty', '!=', 0)
            ->whereNotIn('inventory_detail.storage_id', [1, 2, 3, 4])
            ->when($request->query('material'), function ($query) use ($request) {
                $query->where('purchase_order_detail.material', $request->query('material'));
            })
            ->when($request->query('purcDoc'), function ($query) use ($request) {
                $query->where('purchase_order.purc_doc', $request->query('purcDoc'));
            })
            ->when($request->query('salesDoc'), function ($query) use ($request) {
                $query->where('purchase_order_detail.sales_doc', $request->query('salesDoc'));
            })
            ->when($request->query('serialNumber'), function ($query) use ($request) {
                $query->whereExists(function ($q) use ($request) {
                    $q->select(DB::raw(1))
                        ->from('inventory_package_item as ipi')
                        ->join('inventory_package_item_sn', 'inventory_package_item_sn.inventory_package_item_id', '=', 'ipi.id')
                        ->whereColumn('ipi.id', 'inventory_detail.inventory_package_item_id')
                        ->where('inventory_package_item_sn.serial_number', 'LIKE', '%' . $request->query('serialNumber') . '%');
                });
            })
            ->when($request->query('category') && in_array($request->query('category'), ['parent', 'child']), function ($query) use ($request) {
                $isParent = $request->query('category') == 'parent' ? 1 : 0;
                $query->where('inventory_package_item.is_parent', $isParent);
            })
            ->select([
                'customer.name as client_name',
                'purchase_order.purc_doc',
                'purchase_order_detail.id',
                'purchase_order_detail.sales_doc',
                'purchase_order_detail.material',
                'purchase_order_detail.po_item_desc',
                'purchase_order_detail.prod_hierarchy_desc',
                DB::raw('MAX(inventory_package_item.is_parent) as is_parent'),
                DB::raw('SUM(inventory_detail.qty) as qty'),
                DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as nominal'),
                DB::raw('SUM(inventory_detail.qty * purchase_order_detail.price_idr) as nominalIDR'),
            ])
            ->groupBy([
                'customer.name',
                'purchase_order.purc_doc',
                'purchase_order_detail.id',
                'purchase_order_detail.sales_doc',
                'purchase_order_detail.material',
                'purchase_order_detail.po_item_desc',
                'purchase_order_detail.prod_hierarchy_desc',
            ])
            ->get();

        $column = 2;
        foreach ($inventoryDetail as $detail) {
            $serialNumber = DB::table('inventory_package_item')
                ->leftJoin('inventory_package_item_sn', 'inventory_package_item_sn.inventory_package_item_id', '=', 'inventory_package_item.id')
                ->where('inventory_package_item.purchase_order_detail_id', $detail->id)
                ->where('inventory_package_item_sn.qty', '!=', 0)
                ->select([
                    'inventory_package_item_sn.serial_number',
                ])
                ->get();

            $category = $detail->is_parent ? 'Parent' : 'Child';

            $sheet->setCellValue('A' . $column, $detail->client_name);
            $sheet->setCellValue('B' . $column, $detail->purc_doc);
            $sheet->setCellValue('C' . $column, $detail->sales_doc);
            $sheet->setCellValue('D' . $column, $detail->material);
            $sheet->setCellValue('E' . $column, $detail->po_item_desc);
            $sheet->setCellValue('F' . $column, $detail->prod_hierarchy_desc);
            $sheet->setCellValue('G' . $column, $category);
            $sheet->setCellValue('H' . $column, $detail->qty);
            $sheet->setCellValue('I' . $column, $detail->nominal);
            $sheet->setCellValue('J' . $column, $detail->nominalIDR);

            foreach ($serialNumber as $index => $serial) {
                if ($index != 0) {
                    $sheet->setCellValue('A' . $column, '');
                    $sheet->setCellValue('B' . $column, '');
                    $sheet->setCellValue('C' . $column, '');
                    $sheet->setCellValue('D' . $column, '');
                    $sheet->setCellValue('E' . $column, '');
                    $sheet->setCellValue('F' . $column, '');
                    $sheet->setCellValue('G' . $column, '');
                    $sheet->setCellValue('H' . $column, '');
                    $sheet->setCellValue('I' . $column, '');
                    $sheet->setCellValue('J' . $column, '');
                }
                $sheet->setCellValue('K' . $column, $serial->serial_number);
                $column++;
            }
        }

        $writer = new Xlsx($spreadsheet);

        $fileName = 'Report Inventory ' . date('Y-m-d H_i_s') . '.xlsx';
        $tempFile = tempnam(sys_get_temp_dir(), 'inventory_report_') . '.xlsx';
        $writer->save($tempFile);

        $response = response()->download($tempFile, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment;filename=\"$fileName\"",
            'Cache-Control' => 'max-age=0',
        ]);

        register_shutdown_function(function () use ($tempFile) {
            if (file_exists($tempFile)) {
                unlink($tempFile);
            }
        });

        return $response;
    }

    public function downloadExcelAging(): StreamedResponse
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $sheet->setCellValue('A1', 'Client');
        $sheet->setCellValue('B1', 'Purc Doc');
        $sheet->setCellValue('C1', 'Sales Doc');
        $sheet->setCellValue('D1', 'Material');
        $sheet->setCellValue('E1', 'PO Item Desc');
        $sheet->setCellValue('F1', 'Prod Hierarchy Desc');
        $sheet->setCellValue('G1', 'Stock');
        $sheet->setCellValue('H1', 'Nominal');
        $sheet->setCellValue('I1', 'Aging Date');
        $sheet->setCellValue('J1', 'Serial Number');

        $inventoryAging = InventoryDetail::with('purchaseOrderDetail.purchaseOrder.customer', 'purchaseOrderDetail', 'storage', 'inventoryPackageItem', 'inventoryPackageItem.inventoryPackageItemSN', 'inventoryPackageItem.inventoryPackage')
            ->where('qty', '!=', 0)
            ->whereHas('storage', function ($storage) {
                $storage->whereNotIn('id', [1, 2, 3, 4]);
            })
            ->whereHas('inventoryPackageItem.inventoryPackageItemSN', function ($inventoryPackageItemSn) {
                $inventoryPackageItemSn->where('qty', '!=', 0);
            })
            ->latest()
            ->get();

        $column = 2;
        foreach ($inventoryAging as $detail) {
            $sheet->setCellValue('A' . $column, $detail->purchaseOrderDetail->purchaseOrder->customer->name ?? '-');
            $sheet->setCellValue('B' . $column, $detail->purchaseOrderDetail->purchaseOrder->purc_doc);
            $sheet->setCellValue('C' . $column, $detail->purchaseOrderDetail->sales_doc);
            $sheet->setCellValue('D' . $column, $detail->purchaseOrderDetail->material);
            $sheet->setCellValue('E' . $column, $detail->purchaseOrderDetail->po_item_desc);
            $sheet->setCellValue('F' . $column, $detail->purchaseOrderDetail->prod_hierarchy_desc);
            $sheet->setCellValue('G' . $column, $detail->qty);
            $sheet->setCellValue('H' . $column, $detail->qty * $detail->purchaseOrderDetail->net_order_price);
            $sheet->setCellValue('I' . $column, $detail->aging_date);

            foreach ($detail->inventoryPackageItem->inventoryPackageItemSN ?? [] as $index => $inventoryPackageItemSN) {
                if ($index != 0) {
                    $sheet->setCellValue('A' . $column, '');
                    $sheet->setCellValue('B' . $column, '');
                    $sheet->setCellValue('C' . $column, '');
                    $sheet->setCellValue('D' . $column, '');
                    $sheet->setCellValue('E' . $column, '');
                    $sheet->setCellValue('F' . $column, '');
                    $sheet->setCellValue('G' . $column, '');
                    $sheet->setCellValue('H' . $column, '');
                    $sheet->setCellValue('I' . $column, '');
                }
                $sheet->setCellValue('J' . $column, $inventoryPackageItemSN->serial_number);
                $column++;
            }
        }

        $writer = new Xlsx($spreadsheet);

        $response = new StreamedResponse(function () use ($writer) {
            $writer->save('php://output');
        });

        $fileName = 'Report Aging ' . date('Y-m-d H:i:s') . '.xlsx';
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', "attachment;filename=\"$fileName\"");
        $response->headers->set('Cache-Control', 'max-age=0');

        return $response;
    }

    public function downloadPdfAging(): \Illuminate\Http\Response
    {
        $inventoryAging = InventoryDetail::with('purchaseOrderDetail.purchaseOrder.customer', 'purchaseOrderDetail', 'storage', 'inventoryPackageItem', 'inventoryPackageItem.inventoryPackageItemSN', 'inventoryPackageItem.inventoryPackage')
            ->where('qty', '!=', 0)
            ->whereHas('storage', function ($storage) {
                $storage->whereNotIn('id', [1, 2, 3, 4]);
            })
            ->withWhereHas('inventoryPackageItem.inventoryPackageItemSN', function ($q) {
                $q->where('qty', '!=', 0);
            })
            ->latest()
            ->get();

        $data = [
            'inventoryAging' => $inventoryAging,
        ];

        $pdf = Pdf::loadView('pdf.aging', $data)->setPaper('a4', 'landscape');
        $agent = new Agent();
        if ($agent->isDesktop()) {
            return $pdf->stream('Product Aging.pdf');
        } else {
            return $pdf->download('Product Aging.pdf');
        }
    }

    public function downloadExcelBox(): StreamedResponse
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $listBox = InventoryPackage::with('purchaseOrder.customer', 'user', 'storage', 'inventoryPackageItem', 'inventoryPackageItem.inventoryPackageItemSN', 'inventoryPackageItem.purchaseOrderDetail')
            ->whereNotIn('storage_id', [1, 2, 3, 4])
            ->where('qty', '!=', 0)
            ->withWhereHas('inventoryPackageItem.inventoryPackageItemSN', function ($q) {
                $q->where('qty', '!=', 0);
            })
            ->get();

        $sheet->setCellValue('A1', 'Client');
        $sheet->setCellValue('B1', 'PA Number');
        $sheet->setCellValue('C1', 'Reff Number');
        $sheet->setCellValue('D1', 'Storage');
        $sheet->setCellValue('E1', 'Purc Doc');
        $sheet->setCellValue('F1', 'Sales Doc');
        $sheet->setCellValue('G1', 'Item');
        $sheet->setCellValue('H1', 'Material');
        $sheet->setCellValue('I1', 'PO Item Desc');
        $sheet->setCellValue('J1', 'Prod Hierarchy Desc');
        $sheet->setCellValue('K1', 'QTY');
        $sheet->setCellValue('L1', 'Serial Number');
        $sheet->setCellValue('M1', 'Note Return');

        $column = 2;
        foreach ($listBox as $detail) {
            foreach ($detail->inventoryPackageItem as $index => $item) {
                if ($index == 0) {
                    $sheet->setCellValue('A' . $column, $detail->purchaseOrder->customer->name ?? '-');
                    $sheet->setCellValue('B' . $column, $detail->number);
                    $sheet->setCellValue('C' . $column, $detail->reff_number);
                    $sheet->setCellValue('D' . $column, $detail->storage->raw . '-' . $detail->storage->area . '-' . $detail->storage->rak . '-' . $detail->storage->bin);
                    $sheet->setCellValue('E' . $column, $detail->purchaseOrder->purc_doc);
                    $sheet->setCellValue('F' . $column, $item->purchaseOrderDetail->sales_doc);
                    $sheet->setCellValue('G' . $column, $item->purchaseOrderDetail->item);
                    $sheet->setCellValue('H' . $column, $item->purchaseOrderDetail->material);
                    $sheet->setCellValue('I' . $column, $item->purchaseOrderDetail->po_item_desc);
                    $sheet->setCellValue('J' . $column, $item->purchaseOrderDetail->prod_hierarchy_desc);
                    $sheet->setCellValue('K' . $column, $item->qty);
                    $sheet->setCellValue('M' . $column, $detail->note);
                } else {
                    $sheet->setCellValue('A' . $column, $detail->purchaseOrder->customer->name ?? '-');
                    $sheet->setCellValue('E' . $column, $detail->purchaseOrder->purc_doc);
                    $sheet->setCellValue('F' . $column, $item->purchaseOrderDetail->sales_doc);
                    $sheet->setCellValue('G' . $column, $item->purchaseOrderDetail->item);
                    $sheet->setCellValue('H' . $column, $item->purchaseOrderDetail->material);
                    $sheet->setCellValue('I' . $column, $item->purchaseOrderDetail->po_item_desc);
                    $sheet->setCellValue('J' . $column, $item->purchaseOrderDetail->prod_hierarchy_desc);
                    $sheet->setCellValue('K' . $column, $item->qty);
                }

                foreach ($item->inventoryPackageItemSN as $serialNumber) {
                    $sheet->setCellValue('L' . $column, $serialNumber->serial_number);
                    $column++;
                }
            }
        }

        $writer = new Xlsx($spreadsheet);

        $response = new StreamedResponse(function () use ($writer) {
            $writer->save('php://output');
        });

        $fileName = 'Report Box Inventory ' . date('Y-m-d H:i:s') . '.xlsx';
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', "attachment;filename=\"$fileName\"");
        $response->headers->set('Cache-Control', 'max-age=0');

        return $response;
    }

    public function downloadPdfBox(Request $request): \Illuminate\Http\Response
    {
        $listBox = InventoryPackage::with('purchaseOrder.customer', 'user', 'storage', 'inventoryPackageItem', 'inventoryPackageItem.inventoryPackageItemSN', 'inventoryPackageItem.purchaseOrderDetail')
            ->whereNotIn('storage_id', [1, 2, 3, 4])
            ->where('qty', '!=', 0)
            ->withWhereHas('inventoryPackageItem.inventoryPackageItemSN', function ($q) {
                $q->where('qty', '!=', 0);
            })
            ->get();

        $data = [
            'listBox' => $listBox,
        ];

        $pdf = Pdf::loadView('pdf.box', $data)->setPaper('a4', 'landscape');;
        return $pdf->stream('Box Product.pdf');
    }

    public function downloadPdf(Request $request): \Illuminate\Http\Response
    {
        $inventoryDetail = DB::table('inventory_detail')
            ->leftJoin('purchase_order_detail', 'purchase_order_detail.id', '=', 'inventory_detail.purchase_order_detail_id')
            ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
            ->leftJoin('customer', 'customer.id', '=', 'purchase_order.customer_id')
            ->leftJoin('inventory_package_item', 'inventory_package_item.id', '=', 'inventory_detail.inventory_package_item_id')
            ->where('inventory_detail.qty', '!=', 0)
            ->whereNotIn('inventory_detail.storage_id', [1, 2, 3, 4])
            ->when($request->query('material'), function ($query) use ($request) {
                $query->where('purchase_order_detail.material', $request->query('material'));
            })
            ->when($request->query('purcDoc'), function ($query) use ($request) {
                $query->where('purchase_order.purc_doc', $request->query('purcDoc'));
            })
            ->when($request->query('salesDoc'), function ($query) use ($request) {
                $query->where('purchase_order_detail.sales_doc', $request->query('salesDoc'));
            })
            ->when($request->query('serialNumber'), function ($query) use ($request) {
                $query->whereExists(function ($q) use ($request) {
                    $q->select(DB::raw(1))
                        ->from('inventory_package_item as ipi')
                        ->join('inventory_package_item_sn', 'inventory_package_item_sn.inventory_package_item_id', '=', 'ipi.id')
                        ->whereColumn('ipi.id', 'inventory_detail.inventory_package_item_id')
                        ->where('inventory_package_item_sn.serial_number', 'LIKE', '%' . $request->query('serialNumber') . '%');
                });
            })
            ->when($request->query('category') && in_array($request->query('category'), ['parent', 'child']), function ($query) use ($request) {
                $isParent = $request->query('category') == 'parent' ? 1 : 0;
                $query->where('inventory_package_item.is_parent', $isParent);
            })
            ->select([
                'customer.name as client_name',
                'purchase_order.purc_doc',
                'purchase_order_detail.id',
                'purchase_order_detail.sales_doc',
                'purchase_order_detail.material',
                'purchase_order_detail.po_item_desc',
                'purchase_order_detail.prod_hierarchy_desc',
                DB::raw('MAX(inventory_package_item.is_parent) as is_parent'),
                DB::raw('SUM(inventory_detail.qty) as stock'),
                DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as nominal'),
                DB::raw('SUM(inventory_detail.qty * purchase_order_detail.price_idr) as nominalIDR'),
            ])
            ->groupBy([
                'customer.name',
                'purchase_order.purc_doc',
                'purchase_order_detail.id',
                'purchase_order_detail.sales_doc',
                'purchase_order_detail.material',
                'purchase_order_detail.po_item_desc',
                'purchase_order_detail.prod_hierarchy_desc',
            ])
            ->get();

        foreach ($inventoryDetail as $detail) {
            $detail->serialNumber = DB::table('inventory_package_item')
                ->leftJoin('inventory_package_item_sn', 'inventory_package_item_sn.inventory_package_item_id', '=', 'inventory_package_item.id')
                ->where('inventory_package_item.purchase_order_detail_id', $detail->id)
                ->where('inventory_package_item_sn.qty', '!=', 0)
                ->select([
                    'inventory_package_item_sn.serial_number',
                ])
                ->get();
        }

        $data = [
            'inventoryDetail' => $inventoryDetail,
        ];

        $pdf = Pdf::loadView('pdf.product-list', $data)->setPaper('a4', 'landscape');;
        return $pdf->stream('Product List.pdf');
    }

    public function agingDetailPdf(Request $request): \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
    {
        switch ($request->query('type')) {
            case 1:
                $start = Carbon::now()->subDays(90)->startOfDay();
                $end = Carbon::now()->subDays(1)->endOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->whereBetween('inventory_detail.aging_date', [$start, $end])
                    ->where('inventory_detail.qty', '!=', 0)
                    ->select([
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc',
                        'inventory_detail.aging_date',
                        DB::raw('SUM(inventory_detail.qty) as qty'),
                        (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total'))
                    ])
                    ->groupBy(
                        'purchase_order.purc_doc',
                        'inventory_detail.aging_date',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc'
                    )
                    ->get();

                break;
            case 2:
                $start = Carbon::now()->subDays(180)->startOfDay();
                $end = Carbon::now()->subDays(91)->endOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->whereBetween('inventory_detail.aging_date', [$start, $end])
                    ->where('inventory_detail.qty', '!=', 0)
                    ->select([
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc',
                        'inventory_detail.aging_date',
                        DB::raw('SUM(inventory_detail.qty) as qty'),
                        (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total'))
                    ])
                    ->groupBy(
                        'purchase_order.purc_doc',
                        'inventory_detail.aging_date',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc'
                    )
                    ->get();

                break;
            case 3:
                $start = Carbon::now()->subDays(365)->startOfDay();
                $end = Carbon::now()->subDays(181)->endOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->whereBetween('inventory_detail.aging_date', [$start, $end])
                    ->where('inventory_detail.qty', '!=', 0)
                    ->select([
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc',
                        'inventory_detail.aging_date',
                        DB::raw('SUM(inventory_detail.qty) as qty'),
                        (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total'))
                    ])
                    ->groupBy(
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'inventory_detail.aging_date',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc'
                    )
                    ->get();
                break;
            case 4:
                $start = Carbon::now()->subDays(365)->startOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->where('inventory_detail.aging_date', '<', $start)
                    ->where('inventory_detail.qty', '!=', 0)
                    ->select([
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc',
                        'inventory_detail.aging_date',
                        DB::raw('SUM(inventory_detail.qty) as qty'),
                        (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total'))
                    ])
                    ->groupBy(
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'inventory_detail.aging_date',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc'
                    )
                    ->get();
                break;
            default:
                return back()->with('error', 'Invalid aging type');
        }

        $data = [
            'inventoryDetail' => $inventoryDetail,
        ];

        $pdf = Pdf::loadView('pdf.aging-detail', $data)->setPaper('a4', 'landscape');;
        return $pdf->stream('Produk Aging.pdf');
    }

    public function agingDetailExcel(Request $request): StreamedResponse|\Illuminate\Http\RedirectResponse
    {
        switch ($request->query('type')) {
            case 1:
                $start = Carbon::now()->subDays(90)->startOfDay();
                $end = Carbon::now()->subDays(1)->endOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->whereBetween('inventory_detail.aging_date', [$start, $end])
                    ->where('inventory_detail.qty', '!=', 0)
                    ->select([
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc',
                        'inventory_detail.aging_date',
                        DB::raw('SUM(inventory_detail.qty) as qty'),
                        (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total'))
                    ])
                    ->groupBy(
                        'purchase_order.purc_doc',
                        'inventory_detail.aging_date',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc'
                    )
                    ->get();

                break;
            case 2:
                $start = Carbon::now()->subDays(180)->startOfDay();
                $end = Carbon::now()->subDays(91)->endOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->whereBetween('inventory_detail.aging_date', [$start, $end])
                    ->where('inventory_detail.qty', '!=', 0)
                    ->select([
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc',
                        'inventory_detail.aging_date',
                        DB::raw('SUM(inventory_detail.qty) as qty'),
                        (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total'))
                    ])
                    ->groupBy(
                        'purchase_order.purc_doc',
                        'inventory_detail.aging_date',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc'
                    )
                    ->get();

                break;
            case 3:
                $start = Carbon::now()->subDays(365)->startOfDay();
                $end = Carbon::now()->subDays(181)->endOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->whereBetween('inventory_detail.aging_date', [$start, $end])
                    ->where('inventory_detail.qty', '!=', 0)
                    ->select([
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc',
                        'inventory_detail.aging_date',
                        DB::raw('SUM(inventory_detail.qty) as qty'),
                        (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total'))
                    ])
                    ->groupBy(
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'inventory_detail.aging_date',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc'
                    )
                    ->get();
                break;
            case 4:
                $start = Carbon::now()->subDays(365)->startOfDay();

                $inventoryDetail = DB::table('inventory_detail')
                    ->leftJoin('purchase_order_detail', 'inventory_detail.purchase_order_detail_id', '=', 'purchase_order_detail.id')
                    ->leftJoin('purchase_order', 'purchase_order.id', '=', 'purchase_order_detail.purchase_order_id')
                    ->where('inventory_detail.aging_date', '<', $start)
                    ->where('inventory_detail.qty', '!=', 0)
                    ->select([
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc',
                        'inventory_detail.aging_date',
                        DB::raw('SUM(inventory_detail.qty) as qty'),
                        (shouldHidePrices() ? DB::raw('0 as total') : DB::raw('SUM(inventory_detail.qty * purchase_order_detail.net_order_price) as total'))
                    ])
                    ->groupBy(
                        'purchase_order.purc_doc',
                        'inventory_detail.sales_doc',
                        'inventory_detail.aging_date',
                        'purchase_order_detail.material',
                        'purchase_order_detail.po_item_desc',
                        'purchase_order_detail.prod_hierarchy_desc'
                    )
                    ->get();
                break;
            default:
                return back()->with('error', 'Invalid aging type');
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $sheet->setCellValue('A1', 'Purc Doc');
        $sheet->setCellValue('B1', 'Sales Doc');
        $sheet->setCellValue('C1', 'Material');
        $sheet->setCellValue('D1', 'PO Item Desc');
        $sheet->setCellValue('E1', 'Prod Hierarchy Desc');
        $sheet->setCellValue('F1', 'Aging Date');
        $sheet->setCellValue('G1', 'Stock');
        $sheet->setCellValue('H1', 'Nominal');

        $column = 2;
        foreach ($inventoryDetail as $detail) {
            $sheet->setCellValue('A' . $column, $detail->purc_doc);
            $sheet->setCellValue('B' . $column, $detail->sales_doc);
            $sheet->setCellValue('C' . $column, $detail->material);
            $sheet->setCellValue('D' . $column, $detail->po_item_desc);
            $sheet->setCellValue('E' . $column, $detail->prod_hierarchy_desc);
            $sheet->setCellValue('F' . $column, $detail->aging_date);
            $sheet->setCellValue('G' . $column, $detail->qty);
            $sheet->setCellValue('H' . $column, $detail->total);
            $column++;
        }

        $writer = new Xlsx($spreadsheet);

        $response = new StreamedResponse(function () use ($writer) {
            $writer->save('php://output');
        });

        $fileName = 'Report Aging Detail ' . date('Y-m-d H:i:s') . '.xlsx';
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', "attachment;filename=\"$fileName\"");
        $response->headers->set('Cache-Control', 'max-age=0');

        return $response;
    }

    public function indexMovementMobile(Request $request): View
    {
        $inventory = InventoryHistory::with('purchaseOrder', 'purchaseOrderDetail')
            ->whereHas('purchaseOrder', function ($purchaseOrder) use ($request) {
                if ($request->query('purcDoc')) {
                    $purchaseOrder->where('purc_doc', $request->query('purcDoc'));
                }

                if ($request->query('customer')) {
                    $purchaseOrder->where('customer_id', $request->query('customer'));
                }
            })
            ->whereHas('purchaseOrderDetail', function ($purchaseOrderDetail) use ($request) {
                if ($request->query('purcDoc')) {
                    $purchaseOrderDetail->where('sales_doc', $request->query('salesDoc'));
                }

                if ($request->query('material')) {
                    $purchaseOrderDetail->where('product_id', $request->query('material'));
                }
            })
            ->when($request->query('type'), function ($q) use ($request) {
                $q->where('type',  $request->query('type'));
            })
            ->latest()
            ->paginate(10);

        $customer = Customer::all();
        $products = Product::all();

        return view('mobile.inventory.movement', compact('customer', 'products', 'inventory'));
    }

    public function indexDetailMovementMobile(Request $request): View|\Illuminate\Http\RedirectResponse
    {
        $cycleCount = InventoryHistory::with('purchaseOrder', 'purchaseOrderDetail', 'user', 'outbound', 'inventoryPackageItem.inventoryPackage', 'inventoryPackageItem.inventoryPackage.storage')->where('id', $request->query('id'))->first();

        if (!$cycleCount) {
            return redirect()->route('inventory.index.movement.mobile')->with('error', 'Data tidak ditemukan');
        }

        return view('mobile.inventory.movement-detail', compact('cycleCount'));
    }

    public function downloadProductPdf(Request $request)
    {
        $id = $request->query('id'); // purchase_order_detail_id
        $salesDoc = $request->query('salesDoc');

        $item = DB::table('purchase_order_detail')
            ->leftJoin('purchase_order', 'purchase_order_detail.purchase_order_id', '=', 'purchase_order.id')
            ->leftJoin('customer', 'purchase_order.customer_id', '=', 'customer.id')
            ->where('purchase_order_detail.id', $id)
            ->where('purchase_order_detail.sales_doc', $salesDoc)
            ->select([
                'purchase_order_detail.*',
                'purchase_order.purc_doc',
                'customer.name as client_name'
            ])
            ->first();

        if (!$item) {
            return redirect()->back()->with('error', 'Data not found');
        }

        $url = route('inventory.show-material', ['id' => $id]);
        $qrcode = base64_encode(QrCode::format('png')->size(200)->margin(1)->generate($url));

        $data = [
            'item' => $item,
            'qrcode' => $qrcode
        ];

        $pdf = Pdf::loadView('pdf.product-qr', $data)->setPaper([0, 0, 300, 300], 'portrait');
        return $pdf->stream('QR-Code-' . $item->material . '.pdf');
    }

    public function showMaterial($id)
    {
        $item = DB::table('purchase_order_detail')
            ->leftJoin('purchase_order', 'purchase_order_detail.purchase_order_id', '=', 'purchase_order.id')
            ->leftJoin('customer', 'purchase_order.customer_id', '=', 'customer.id')
            ->where('purchase_order_detail.id', $id)
            ->select([
                'purchase_order_detail.*',
                'purchase_order.purc_doc',
                'customer.name as client_name'
            ])
            ->first();

        if (!$item) {
            abort(404, 'Material data not found');
        }

        $stock = DB::table('inventory_detail')
            ->where('purchase_order_detail_id', $id)
            ->whereNotIn('storage_id', [1, 2, 3, 4])
            ->sum('qty');

        $serialNumbers = DB::table('inventory_package_item_sn')
            ->join('inventory_package_item', 'inventory_package_item_sn.inventory_package_item_id', '=', 'inventory_package_item.id')
            ->join('inventory_package', 'inventory_package_item.inventory_package_id', '=', 'inventory_package.id')
            ->where('inventory_package_item.purchase_order_detail_id', $id)
            ->where('inventory_package_item_sn.qty', '>', 0)
            ->whereNotIn('inventory_package.storage_id', [1, 2, 3, 4])
            ->pluck('inventory_package_item_sn.serial_number');

        return view('inventory.show-material', compact('item', 'stock', 'serialNumbers'));
    }

    public function reportPo(Request $request): View
    {
        $purcDoc = $request->query('purcDoc');
        $report = collect();
        $summary = null;

        if ($purcDoc) {
            $query = DB::table('purchase_order_detail')
                ->leftJoin('purchase_order', 'purchase_order_detail.purchase_order_id', '=', 'purchase_order.id')
                ->leftJoin('customer', 'purchase_order.customer_id', '=', 'customer.id')
                ->where('purchase_order.purc_doc', $purcDoc);

            $report = $query->select([
                'purchase_order.purc_doc',
                'purchase_order_detail.id as po_detail_id',
                'purchase_order_detail.material',
                'purchase_order_detail.po_item_desc',
                'purchase_order_detail.po_item_qty',
                'customer.name as customer_name'
            ])
                ->get();

            foreach ($report as $item) {
                // Count In Stock (Total in inventory_detail)
                $item->in_stock = DB::table('inventory_detail')
                    ->where('purchase_order_detail_id', $item->po_detail_id)
                    ->sum('qty');

                // Count Out Stock (Outbound)
                $item->out_stock = DB::table('inventory_history')
                    ->where('purchase_order_detail_id', $item->po_detail_id)
                    ->where('type', 'outbound')
                    ->sum('qty');
            }

            $summary = [
                'total_po' => $report->sum('po_item_qty'),
                'total_stock' => $report->sum('in_stock'),
                'total_outbound' => $report->sum('out_stock'),
            ];
        }

        $purchaseOrders = DB::table('purchase_order')->select('id', 'purc_doc')->orderBy('purc_doc', 'asc')->get();
        $title = 'Report PO';
        return view('inventory.report-po', compact('title', 'report', 'purchaseOrders', 'purcDoc', 'summary'));
    }

    public function reportPoDownloadExcel(Request $request): StreamedResponse
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $purcDoc = $request->query('purcDoc');

        $query = DB::table('purchase_order_detail')
            ->leftJoin('purchase_order', 'purchase_order_detail.purchase_order_id', '=', 'purchase_order.id')
            ->leftJoin('customer', 'purchase_order.customer_id', '=', 'customer.id');

        if ($purcDoc) {
            $query->where('purchase_order.purc_doc', $purcDoc);
        }

        $report = $query->select([
            'purchase_order.purc_doc',
            'purchase_order_detail.id as po_detail_id',
            'purchase_order_detail.material',
            'purchase_order_detail.po_item_desc',
            'purchase_order_detail.po_item_qty',
            'customer.name as customer_name'
        ])
            ->latest('purchase_order_detail.created_at')
            ->get();

        $sheet->setCellValue('A1', 'No');
        $sheet->setCellValue('B1', 'Purc Doc');
        $sheet->setCellValue('C1', 'Material');
        $sheet->setCellValue('D1', 'PO Item Desc');
        $sheet->setCellValue('E1', 'PO Qty');
        $sheet->setCellValue('F1', 'In Stock');
        $sheet->setCellValue('G1', 'Outbound');

        $column = 2;
        foreach ($report as $index => $item) {
            $in_stock = DB::table('inventory_detail')
                ->where('purchase_order_detail_id', $item->po_detail_id)
                ->sum('qty');

            $out_stock = DB::table('inventory_history')
                ->where('purchase_order_detail_id', $item->po_detail_id)
                ->where('type', 'outbound')
                ->sum('qty');

            $sheet->setCellValue('A' . $column, $index + 1);
            $sheet->setCellValue('B' . $column, $item->purc_doc);
            $sheet->setCellValue('C' . $column, $item->material);
            $sheet->setCellValue('D' . $column, $item->po_item_desc);
            $sheet->setCellValue('E' . $column, $item->po_item_qty);
            $sheet->setCellValue('F' . $column, (string)$in_stock);
            $sheet->setCellValue('G' . $column, (string)$out_stock);
            $column++;
        }

        $writer = new Xlsx($spreadsheet);

        $response = new StreamedResponse(function () use ($writer) {
            $writer->save('php://output');
        });

        $fileName = 'Report PO ' . date('Y-m-d H:i:s') . '.xlsx';
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', "attachment;filename=\"$fileName\"");
        $response->headers->set('Cache-Control', 'max-age=0');

        return $response;
    }

    public function reportPoDetailInStock(Request $request): \Illuminate\Http\JsonResponse
    {
        $id = $request->get('id');
        $data = DB::table('inventory_package_item_sn')
            ->join('inventory_package_item', 'inventory_package_item_sn.inventory_package_item_id', '=', 'inventory_package_item.id')
            ->join('inventory_package', 'inventory_package_item.inventory_package_id', '=', 'inventory_package.id')
            ->where('inventory_package_item.purchase_order_detail_id', $id)
            ->where('inventory_package_item_sn.qty', '>', 0)
            ->whereNotIn('inventory_package.storage_id', [1, 2, 3, 4])
            ->select([
                'inventory_package_item_sn.serial_number',
                'inventory_package_item_sn.qty'
            ])
            ->get();

        return response()->json([
            'status' => true,
            'data'   => $data
        ]);
    }

    public function reportPoDetailOutStock(Request $request): \Illuminate\Http\JsonResponse
    {
        $id = $request->get('id');
        $data = DB::table('inventory_history')
            ->where('purchase_order_detail_id', $id)
            ->where('type', 'outbound')
            ->select('serial_number', 'qty')
            ->get();

        $result = [];
        foreach ($data as $row) {
            $serials = json_decode($row->serial_number ?: '[]', true) ?: [];
            if (!is_array($serials)) {
                $serials = [$serials];
            }
            $serials = array_filter($serials);

            if (count($serials) > 0) {
                // If there are specific SNs, we list them (usually 1 qty each if listed)
                // But to be safe and match quantity, we'll group them.
                // In this system, usually if SNs are provided, they match the movement.
                foreach ($serials as $sn) {
                    $result[] = [
                        'serial_number' => $sn,
                        'qty' => 1
                    ];
                }

                // If reported qty is more than SNs provided
                if ($row->qty > count($serials)) {
                    $result[] = [
                        'serial_number' => 'N/A (No SN recorded)',
                        'qty' => $row->qty - count($serials)
                    ];
                }
            } else {
                // No SNs at all for this movement
                $result[] = [
                    'serial_number' => 'N/A',
                    'qty' => $row->qty
                ];
            }
        }

        return response()->json([
            'status' => true,
            'data'   => $result
        ]);
    }

    // =====================================================
    // FITUR: UPDATE SERIAL NUMBER N/A
    // =====================================================

    /**
     * Tampilkan daftar box (InventoryPackage) yang memiliki SN N/A.
     */
    public function snUpdate(Request $request): View
    {
        $query = InventoryPackage::select([
                'id', 'number', 'reff_number', 'purchase_order_id', 'storage_id', 'qty', 'created_at',
            ])
            ->with([
                'purchaseOrder' => fn($q) => $q->select('id', 'purc_doc', 'customer_id'),
                'purchaseOrder.customer' => fn($q) => $q->select('id', 'name'),
                'storage' => fn($q) => $q->select('id', 'raw', 'area', 'rak', 'bin'),
            ])
            // Flat EXISTS dengan JOIN — bukan nested subquery
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))
                  ->from('inventory_package_item')
                  ->join('inventory_package_item_sn', 'inventory_package_item_sn.inventory_package_item_id', '=', 'inventory_package_item.id')
                  ->whereColumn('inventory_package_item.inventory_package_id', 'inventory_package.id')
                  ->whereIn('inventory_package_item_sn.serial_number', ['N/A', 'n/a', 'N/a', 'n/A']);
            })
            // Count N/A per package — flat join, bukan correlated subquery
            ->addSelect([
                'na_count' => InventoryPackageItemSN::query()
                    ->selectRaw('COUNT(*)')
                    ->join('inventory_package_item', 'inventory_package_item_sn.inventory_package_item_id', '=', 'inventory_package_item.id')
                    ->whereColumn('inventory_package_item.inventory_package_id', 'inventory_package.id')
                    ->whereIn('inventory_package_item_sn.serial_number', ['N/A', 'n/a', 'N/a', 'n/A']),
            ])
            ->whereNotIn('storage_id', [1, 2, 3, 4])
            ->where('qty', '!=', 0);

        if ($request->query('paNumber')) {
            $query->where('number', 'LIKE', '%' . $request->query('paNumber') . '%');
        }

        if ($request->query('purcDoc')) {
            $query->whereHas('purchaseOrder', function ($q) use ($request) {
                $q->where('purc_doc', 'LIKE', '%' . $request->query('purcDoc') . '%');
            });
        }

        $boxes = $query->latest()->paginate(15)->appends($request->query());

        $title = 'Update Serial Number';
        return view('inventory.sn-update.index', compact('title', 'boxes'));
    }

    /**
     * Tampilkan detail box beserta semua SN-nya untuk diedit.
     */
    public function snUpdateDetail(Request $request): View
    {
        $inventoryPackage = InventoryPackage::with([
            'purchaseOrder' => fn($q) => $q->select('id', 'purc_doc', 'customer_id'),
            'purchaseOrder.customer' => fn($q) => $q->select('id', 'name'),
            'storage' => fn($q) => $q->select('id', 'raw', 'area', 'rak', 'bin'),
            'inventoryPackageItem' => fn($q) => $q->select('id', 'inventory_package_id', 'purchase_order_detail_id', 'is_parent'),
            'inventoryPackageItem.purchaseOrderDetail' => fn($q) => $q->select('id', 'material', 'po_item_desc', 'sales_doc'),
            'inventoryPackageItem.inventoryPackageItemSn' => fn($q) => $q->select('id', 'inventory_package_item_id', 'serial_number', 'qty'),
        ])->findOrFail($request->query('id'), ['id', 'number', 'purchase_order_id', 'storage_id', 'qty']);

        $items = $inventoryPackage->inventoryPackageItem;

        // Hitung total SN N/A di box ini (dari data yg sudah di-load)
        $naCount = $items->sum(fn($item) => $item->inventoryPackageItemSn->filter(
            fn($sn) => strtoupper(trim($sn->serial_number)) === 'N/A'
        )->count());

        // Ambil semua SN ID dari relasi yang sudah di-load (tanpa query tambahan)
        $snIds = $items->flatMap(fn($item) => $item->inventoryPackageItemSn->pluck('id'));

        $changeLogs = SnChangeLog::with([
            'user' => fn($q) => $q->select('id', 'name'),
        ])
            ->whereIn('inventory_package_item_sn_id', $snIds)
            ->latest()
            ->get();

        $title = 'Update Serial Number';
        return view('inventory.sn-update.detail', compact(
            'title', 'inventoryPackage', 'items', 'naCount', 'changeLogs'
        ));
    }

    /**
     * Simpan perubahan SN N/A dan rekam ke log.
     */
    public function snUpdateStore(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('inventory_sn_update')->info('SN Update Started', [
                'inventory_package_id' => $request->post('inventory_package_id'),
                'user_id' => Auth::id(),
            ]);

            $updates = $request->post('sn_updates', []);
            $inventoryPackageId = $request->post('inventory_package_id');
            $updatedCount = 0;

            foreach ($updates as $snId => $data) {
                $newSN = trim($data['new_serial_number'] ?? '');
                $oldSN = $data['old_serial_number'] ?? 'N/A';
                $inventoryPackageItemId = $data['inventory_package_item_id'] ?? null;
                $notes = $data['notes'] ?? null;

                if (empty($newSN)) continue;

                // Update SN di inventory_package_item_sn
                InventoryPackageItemSN::where('id', $snId)->update([
                    'serial_number' => $newSN,
                ]);

                // Rekam log perubahan
                SnChangeLog::create([
                    'inventory_package_item_sn_id' => $snId,
                    'inventory_package_id'          => $inventoryPackageId,
                    'inventory_package_item_id'     => $inventoryPackageItemId,
                    'old_serial_number'             => $oldSN,
                    'new_serial_number'             => $newSN,
                    'notes'                         => $notes,
                    'changed_by'                    => Auth::id(),
                ]);

                $updatedCount++;
            }

            DB::commit();
            Log::channel('inventory_sn_update')->info('SN Update Success', [
                'updated_count' => $updatedCount,
                'user_id' => Auth::id(),
            ]);

            return response()->json([
                'status'  => true,
                'message' => "$updatedCount Serial Number berhasil diperbarui.",
            ]);
        } catch (\Exception $err) {
            DB::rollBack();
            Log::channel('inventory_sn_update')->error('SN Update Failed: ' . $err->getMessage());
            Log::error($err->getMessage());
            return response()->json([
                'status'  => false,
                'message' => 'Terjadi kesalahan: ' . $err->getMessage(),
            ]);
        }
    }

    // =====================================================
    // FITUR: SWAP SERIAL NUMBER (RMA)
    // =====================================================

    /**
     * Halaman utama Swap SN — menampilkan riwayat swap + tombol buat swap baru.
     */
    public function swapSn(Request $request): View
    {
        $query = SwapSnLog::select(
                'id', 'old_serial_number', 'new_serial_number', 'reason',
                'changed_by', 'inventory_package_id', 'inventory_package_item_id', 'created_at'
            )
            ->with([
                'user' => fn($q) => $q->select('id', 'name'),
                'inventoryPackage' => fn($q) => $q->select('id', 'number'),
                'inventoryPackageItem' => fn($q) => $q->select('id', 'purchase_order_detail_id', 'inventory_package_id'),
                'inventoryPackageItem.purchaseOrderDetail' => fn($q) => $q->select('id', 'material'),
            ]);

        if ($request->query('paNumber')) {
            $query->whereHas('inventoryPackage', function ($q) use ($request) {
                $q->where('number', 'LIKE', '%' . $request->query('paNumber') . '%');
            });
        }

        if ($request->query('purcDoc')) {
            $query->whereHas('inventoryPackage.purchaseOrder', function ($q) use ($request) {
                $q->where('purc_doc', 'LIKE', '%' . $request->query('purcDoc') . '%');
            });
        }

        if ($request->query('oldSn')) {
            $query->where('old_serial_number', 'LIKE', '%' . $request->query('oldSn') . '%');
        }

        if ($request->query('newSn')) {
            $query->where('new_serial_number', 'LIKE', '%' . $request->query('newSn') . '%');
        }

        if ($request->query('date_range')) {
            $dates = explode(' to ', $request->query('date_range'));
            $startDate = trim($dates[0]) . ' 00:00:00';
            $endDate = (isset($dates[1]) ? trim($dates[1]) : trim($dates[0])) . ' 23:59:59';
            $query->whereBetween('created_at', [$startDate, $endDate]);
        }

        $logs = $query->latest()->paginate(15)->appends($request->query());

        $title = 'Swap Serial Number';
        return view('inventory.swap-sn.index', compact('title', 'logs'));
    }

    /**
     * AJAX: Cari detail barang berdasarkan serial number.
     */
    public function swapSnFindSn(Request $request): \Illuminate\Http\JsonResponse
    {
        $serialNumber = $request->query('serial_number');
        if (empty($serialNumber)) {
            return response()->json(['status' => false, 'message' => 'Serial number tidak boleh kosong.']);
        }

        $sn = InventoryPackageItemSN::where('serial_number', $serialNumber)->first();
        if (!$sn) {
            return response()->json(['status' => false, 'message' => 'Serial number tidak ditemukan di sistem.']);
        }

        if ($sn->qty == 0) {
            return response()->json(['status' => false, 'message' => 'Serial number ini sudah tidak aktif (qty 0).']);
        }

        $item = InventoryPackageItem::with([
            'purchaseOrderDetail',
            'inventoryPackage.purchaseOrder.customer',
            'inventoryPackage.storage'
        ])->where('id', $sn->inventory_package_item_id)->first();

        if (!$item || !$item->inventoryPackage) {
            return response()->json(['status' => false, 'message' => 'Data produk tidak ditemukan.']);
        }

        $storage = $item->inventoryPackage->storage
            ? ($item->inventoryPackage->storage->raw . ' | ' . $item->inventoryPackage->storage->area . ' | ' . $item->inventoryPackage->storage->rak . ' | ' . $item->inventoryPackage->storage->bin)
            : '-';

        return response()->json([
            'status' => true,
            'data' => [
                'sn_id'                      => $sn->id,
                'serial_number'              => $sn->serial_number,
                'inventory_package_item_id'  => $item->id,
                'inventory_package_id'       => $item->inventory_package_id,
                'material'                   => $item->purchaseOrderDetail->material ?? '-',
                'po_item_desc'               => $item->purchaseOrderDetail->po_item_desc ?? '-',
                'pa_number'                  => $item->inventoryPackage->number ?? '-',
                'purc_doc'                   => $item->inventoryPackage->purchaseOrder->purc_doc ?? '-',
                'customer'                   => $item->inventoryPackage->purchaseOrder->customer->name ?? '-',
                'storage'                    => $storage,
                'is_parent'                  => $item->is_parent,
                'sales_doc'                  => $item->purchaseOrderDetail->sales_doc ?? '-',
            ]
        ]);
    }

    /**
     * Simpan swap SN dan rekam ke log.
     */
    public function swapSnStore(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();

            $snId = $request->post('sn_id');
            $newSN = trim($request->post('new_serial_number', ''));
            $oldSN = $request->post('old_serial_number', '');
            $inventoryPackageItemId = $request->post('inventory_package_item_id');
            $inventoryPackageId = $request->post('inventory_package_id');
            $reason = $request->post('reason');

            if (empty($newSN)) {
                return response()->json(['status' => false, 'message' => 'Serial number baru tidak boleh kosong.']);
            }

            if ($newSN === $oldSN) {
                return response()->json(['status' => false, 'message' => 'SN baru sama dengan SN lama, tidak ada perubahan.']);
            }

            // Cek duplikat SN
            $exists = InventoryPackageItemSN::where('serial_number', $newSN)
                ->where('id', '!=', $snId)
                ->exists();
            if ($exists) {
                return response()->json([
                    'status'  => false,
                    'message' => "Serial Number '$newSN' sudah digunakan oleh produk lain."
                ]);
            }

            // Update SN
            InventoryPackageItemSN::where('id', $snId)->update([
                'serial_number' => $newSN,
            ]);

            // Rekam log
            SwapSnLog::create([
                'inventory_package_item_sn_id' => $snId,
                'inventory_package_id'         => $inventoryPackageId,
                'inventory_package_item_id'    => $inventoryPackageItemId,
                'old_serial_number'            => $oldSN,
                'new_serial_number'            => $newSN,
                'reference_serial_number'      => $oldSN,
                'reason'                       => $reason,
                'changed_by'                   => Auth::id(),
            ]);

            DB::commit();

            Log::channel('inventory_sn_update')->info('Swap SN Success', [
                'sn_id' => $snId,
                'old_sn' => $oldSN,
                'new_sn' => $newSN,
                'user_id' => Auth::id(),
            ]);

            return response()->json([
                'status'  => true,
                'message' => "Serial Number berhasil di-swap dari <strong>$oldSN</strong> ke <strong>$newSN</strong>.",
            ]);
        } catch (\Exception $err) {
            DB::rollBack();
            Log::channel('inventory_sn_update')->error('Swap SN Failed: ' . $err->getMessage());
            return response()->json([
                'status'  => false,
                'message' => 'Terjadi kesalahan: ' . $err->getMessage(),
            ]);
        }
    }

    public function inventoryHistory(Request $request): View
    {
        $dateRange = $request->query('date_range');
        $startDate = null;
        $endDate = null;

        if ($dateRange) {
            $dates = explode(' to ', $dateRange);
            $startDate = $dates[0];
            $endDate = isset($dates[1]) ? $dates[1] : $dates[0];
        } else {
            $startDate = $request->query('startDate', date('Y-m-01'));
            $endDate = $request->query('endDate', date('Y-m-d'));
        }

        $history = InventoryHistory::with(['purchaseOrder.customer', 'purchaseOrderDetail', 'user', 'outbound', 'inventoryPackageItem.inventoryPackage.storage'])
            ->where('type', 'outbound')
            ->whereHas('purchaseOrder', function ($query) use ($request) {
                if ($request->query('purcDoc')) {
                    $query->where('purc_doc', 'LIKE', '%' . $request->query('purcDoc') . '%');
                }
            })
            ->whereHas('purchaseOrderDetail', function ($query) use ($request) {
                if ($request->query('salesDoc')) {
                    $query->where('sales_doc', 'LIKE', '%' . $request->query('salesDoc') . '%');
                }
                if ($request->query('material')) {
                    $query->where('product_id', $request->query('material'));
                }
            })
            ->when($request->query('serialNumber'), function ($query) use ($request) {
                $query->where('serial_number', 'LIKE', '%' . $request->query('serialNumber') . '%');
            })
            ->whereBetween('created_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->latest()
            ->paginate(10)
            ->appends([
                'purcDoc'      => $request->query('purcDoc'),
                'salesDoc'     => $request->query('salesDoc'),
                'material'     => $request->query('material'),
                'serialNumber' => $request->query('serialNumber'),
                'date_range'   => $request->query('date_range'),
                'startDate'    => $startDate,
                'endDate'      => $endDate,
            ]);

        $products = Product::all();
        $title = 'Inventory History';
        return view('inventory.inventory-history', compact('title', 'history', 'products', 'startDate', 'endDate', 'dateRange'));
    }
}
