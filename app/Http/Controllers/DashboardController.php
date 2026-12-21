<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\GeneralRoom;
use App\Models\Inventory;
use App\Models\InventoryDetail;
use App\Models\Outbound;
use App\Models\OutboundDetail;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderDetail;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DashboardController extends Controller
{
    public function index(): View
    {
        $customer = Customer::all();

        $title = 'Dashboard';
        return view('dashboard-customer.index', compact('title', 'customer'));
    }

    public function dashboardPo(Request $request): View
    {
        $listPO = PurchaseOrder::with('customer')
            ->whereIn('status', ['process', 'done', 'close', 'open'])
            ->when($request->query('purcDoc'), function ($query) use ($request) {
                $query->where('purc_doc', 'LIKE', '%' . $request->query('purcDoc') . '%');
            })
            ->when($request->query('client'), function ($query) use ($request) {
                $query->whereHas('customer', function ($q) use ($request) {
                    $q->where('name', 'LIKE', '%' . $request->query('client') . '%');
                });
            })
            ->latest()
            ->paginate(10);

        foreach ($listPO as $po) {
            $po->qty_po = DB::table('purchase_order_detail')->where('purchase_order_id', $po->id)->sum('qty_qc');
            $po->stock = DB::table('inventory')
                ->where('purchase_order_id', $po->id)
                ->where('type', 'inv')
                ->value('stock');
            $po->qty_outbound = DB::table('outbound_detail')
                ->leftJoin('inventory_package_item', 'inventory_package_item.id', '=', 'outbound_detail.inventory_package_item_id')
                ->leftJoin('purchase_order_detail', 'purchase_order_detail.id', '=', 'inventory_package_item.purchase_order_detail_id')
                ->where('purchase_order_detail.purchase_order_id', $po->id)
                ->sum('outbound_detail.qty');
        }

        $customer = Customer::all();

        // Summary data
        $totalPO = PurchaseOrder::whereIn('status', ['process', 'done', 'close', 'open'])->count();
        $totalQtyPO = DB::table('purchase_order_detail')->sum('qty_qc');
        $totalQtyPOAll = DB::table('purchase_order_detail')->sum('po_item_qty');
        $totalStockAll = DB::table('inventory')->where('type', 'inv')->sum('stock');

        // PO by Customer chart data
        $poByCustomer = PurchaseOrder::selectRaw('c.name, COUNT(po.id) as total_po, SUM(pod.qty_qc) as total_qty')
            ->from('purchase_order as po')
            ->leftJoin('customer as c', 'c.id', '=', 'po.customer_id')
            ->leftJoin('purchase_order_detail as pod', 'pod.purchase_order_id', '=', 'po.id')
            ->whereIn('po.status', ['process', 'done', 'close', 'open'])
            ->groupBy('c.id', 'c.name')
            ->orderByDesc('total_po')
            ->limit(10)
            ->get();

        $title = 'Dashboard PO';
        return view('dashboard.po.index', compact('title', 'listPO', 'customer', 'totalPO', 'totalQtyPO', 'totalQtyPOAll', 'totalStockAll', 'poByCustomer'));
    }

    public function dashboardDetail(Request $request): View
    {
        $purchaseOrder = PurchaseOrder::with('customer')->where('id', $request->query('id'))->first();

        $purchaseOrderDetail = PurchaseOrderDetail::where('purchase_order_id', $request->query('id'))
            ->select([
                'sales_doc',
                DB::raw('SUM(qty_qc) as qty_qc'),
                DB::raw('SUM(po_item_qty) as qty'),
            ])
            ->orderBy('sales_doc')
            ->groupBy([
                'sales_doc'
            ])
            ->get();

        foreach ($purchaseOrderDetail as $detail) {
            $detail->stock = DB::table('inventory_detail')
                ->where('sales_doc', $detail->sales_doc)
                ->whereNotIn('storage_id', [1, 2, 3, 4])
                ->sum('qty');

            $detail->qty_outbound = DB::table('outbound_detail')
                ->leftJoin('outbound', 'outbound_detail.outbound_id', '=', 'outbound.id')
                ->leftJoin('inventory_package_item', 'inventory_package_item.id', '=', 'outbound_detail.inventory_package_item_id')
                ->leftJoin('purchase_order_detail', 'purchase_order_detail.id', '=', 'inventory_package_item.purchase_order_detail_id')
                ->where('purchase_order_detail.sales_doc', $detail->sales_doc)
                ->where('outbound.type', 'outbound')
                ->sum('outbound_detail.qty');
        }

        $title = 'Dashboard PO';
        return view('dashboard.po.detail', compact('title', 'purchaseOrder', 'purchaseOrderDetail'));
    }

    public function dashboardSoDetail(Request $request): View
    {
        $purchaseOrderDetail = PurchaseOrderDetail::where('purchase_order_id', $request->query('po'))
            ->where('sales_doc', $request->query('so'))
            ->orderBy('sales_doc')
            ->get();

        foreach ($purchaseOrderDetail as $detail) {
            $detail->stock = DB::table('inventory_detail')->where('purchase_order_detail_id', $detail->id)->sum('qty');
            $detail->qty_outbound = DB::table('outbound_detail')
                ->leftJoin('inventory_package_item', 'inventory_package_item.id', '=', 'outbound_detail.inventory_package_item_id')
                ->where('inventory_package_item.purchase_order_detail_id', $detail->id)
                ->sum('outbound_detail.qty');
        }

        $title = 'Dashboard PO';
        return view('dashboard.po.detail-so', compact('title', 'purchaseOrderDetail'));
    }

    public function dashboardStockSN(Request $request): View
    {
        $serialNumber = DB::table('inventory_package_item')
            ->leftJoin('inventory_package', 'inventory_package_item.inventory_package_id', '=', 'inventory_package.id')
            ->leftJoin('inventory_package_item_sn', 'inventory_package_item_sn.inventory_package_item_id', '=', 'inventory_package_item.id')
            ->where('purchase_order_detail_id', $request->query('id'))
            ->whereNotIn('inventory_package.storage_id', [1, 2, 3, 4])
            ->where('inventory_package_item.qty', '!=', 0)
            ->where('inventory_package_item_sn.qty', '!=', 0)
            ->select([
                'inventory_package_item_sn.serial_number',
            ])
            ->get();

        $title = 'Dashboard PO';
        $purchaseOrderDetailId = $request->query('id');

        return view('dashboard.po.sn', compact('title', 'serialNumber', 'purchaseOrderDetailId'));
    }

    public function dashboardStockSnDownloadExcel(Request $request): StreamedResponse
    {
        $serialNumber = DB::table('inventory_package_item')
            ->leftJoin('inventory_package', 'inventory_package_item.inventory_package_id', '=', 'inventory_package.id')
            ->leftJoin('inventory_package_item_sn', 'inventory_package_item_sn.inventory_package_item_id', '=', 'inventory_package_item.id')
            ->leftJoin('purchase_order_detail', 'inventory_package_item.purchase_order_detail_id', '=', 'purchase_order_detail.id')
            ->leftJoin('purchase_order', 'purchase_order_detail.purchase_order_id', '=', 'purchase_order.id')
            ->where('purchase_order_detail_id', $request->query('id'))
            ->whereNotIn('inventory_package.storage_id', [1, 2, 3, 4])
            ->where('inventory_package_item.qty', '!=', 0)
            ->where('inventory_package_item_sn.qty', '!=', 0)
            ->select([
                'inventory_package_item_sn.serial_number',
                'purchase_order.purc_doc',
                'purchase_order_detail.sales_doc',
                'purchase_order_detail.material',
                'purchase_order_detail.po_item_desc',
            ])
            ->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $sheet->setCellValue('A1', 'Purc Doc');
        $sheet->setCellValue('B1', 'Sales Doc');
        $sheet->setCellValue('C1', 'Material');
        $sheet->setCellValue('D1', 'PO Item Desc');
        $sheet->setCellValue('E1', 'Serial Number');

        $row = 2;
        foreach ($serialNumber as $item) {
            $sheet->setCellValue('A' . $row, $item->purc_doc);
            $sheet->setCellValue('B' . $row, $item->sales_doc);
            $sheet->setCellValue('C' . $row, $item->material);
            $sheet->setCellValue('D' . $row, $item->po_item_desc);
            $sheet->setCellValue('E' . $row, $item->serial_number);
            $row++;
        }

        $writer = new Xlsx($spreadsheet);

        $response = new StreamedResponse(function () use ($writer) {
            $writer->save('php://output');
        });

        $fileName = 'Report Serial Number ' . date('Y-m-d_H-i-s') . '.xlsx';
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', "attachment;filename=\"$fileName\"");
        $response->headers->set('Cache-Control', 'max-age=0');

        return $response;
    }

    public function dashboardOutboundSN(Request $request): View
    {
        $serialNumber = DB::table('outbound')
            ->leftJoin('outbound_detail', 'outbound_detail.outbound_id', '=', 'outbound.id')
            ->leftJoin('inventory_package_item', 'inventory_package_item.id', '=', 'outbound_detail.inventory_package_item_id')
            ->leftJoin('outbound_detail_sn', 'outbound_detail_sn.outbound_detail_id', '=', 'outbound_detail.id')
            ->where('inventory_package_item.purchase_order_detail_id', $request->query('id'))
            ->where('type', 'outbound')
            ->where('status', 'outbound')
            ->select([
                'outbound_detail_sn.serial_number',
            ])
            ->get();

        $title = 'Dashboard PO';
        return view('dashboard.po.sn', compact('title', 'serialNumber'));
    }

    public function dashboardAging(): View
    {
        $queryAging = DB::table('inventory_detail')
            ->leftJoin('purchase_order_detail', 'purchase_order_detail.id', '=', 'inventory_detail.purchase_order_detail_id')
            ->where('inventory_detail.qty', '!=', 0);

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

        // Summary stats
        $totalAgingQty = ($agingType1->qty ?? 0) + ($agingType2->qty ?? 0) + ($agingType3->qty ?? 0) + ($agingType4->qty ?? 0);
        $totalAgingValue = ($agingType1->total ?? 0) + ($agingType2->total ?? 0) + ($agingType3->total ?? 0) + ($agingType4->total ?? 0);

        // Aging trend by month (last 12 months)
        $agingTrend = DB::table('inventory_detail')
            ->leftJoin('purchase_order_detail', 'purchase_order_detail.id', '=', 'inventory_detail.purchase_order_detail_id')
            ->where('inventory_detail.qty', '!=', 0)
            ->where('inventory_detail.aging_date', '>=', now()->subMonths(12))
            ->selectRaw("
                DATE_FORMAT(inventory_detail.aging_date, '%Y-%m') as month,
                SUM(inventory_detail.qty) as total_qty,
                " . (shouldHidePrices() ? '0' : 'SUM(inventory_detail.qty * purchase_order_detail.net_order_price)') . " as total_value
            ")
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        // Storage aging breakdown
        $storageAging = DB::table('inventory_detail')
            ->leftJoin('purchase_order_detail', 'purchase_order_detail.id', '=', 'inventory_detail.purchase_order_detail_id')
            ->leftJoin('storage', 'storage.id', '=', 'inventory_detail.storage_id')
            ->where('inventory_detail.qty', '!=', 0)
            ->whereNotNull('storage.raw')
            ->selectRaw("
                CONCAT(storage.raw, ' - ', storage.area, ' - ', storage.rak, ' - ', storage.bin) as storage_name,
                SUM(inventory_detail.qty) as total_qty,
                " . (shouldHidePrices() ? '0' : 'SUM(inventory_detail.qty * purchase_order_detail.net_order_price)') . " as total_value
            ")
            ->groupBy('storage.id', 'storage.raw', 'storage.area', 'storage.rak', 'storage.bin')
            ->orderByDesc('total_value')
            ->limit(10)
            ->get();

        $title = 'Dashboard Aging';
        return view('dashboard.aging.index', compact('title', 'agingType1', 'agingType2', 'agingType3', 'agingType4', 'totalAgingQty', 'totalAgingValue', 'agingTrend', 'storageAging'));
    }

    public function dashboardAgingDetail(Request $request): View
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
                    ->when($request->query('purcDoc'), function ($query) use ($request) {
                        $query->where('purchase_order.purc_doc', $request->query('purcDoc'));
                    })
                    ->when($request->query('salesDoc'), function ($query) use ($request) {
                        $query->where('inventory_detail.sales_doc', $request->query('salesDoc'));
                    })
                    ->when($request->query('material'), function ($query) use ($request) {
                        $query->where('purchase_order_detail.material', $request->query('material'));
                    })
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
                        'type'      => $request->query('type'),
                        'purcDoc'   => $request->query('purcDoc'),
                        'salesDoc'  => $request->query('salesDoc'),
                        'material'  => $request->query('material'),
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
                    ->when($request->query('purcDoc'), function ($query) use ($request) {
                        $query->where('purchase_order.purc_doc', $request->query('purcDoc'));
                    })
                    ->when($request->query('salesDoc'), function ($query) use ($request) {
                        $query->where('inventory_detail.sales_doc', $request->query('salesDoc'));
                    })
                    ->when($request->query('material'), function ($query) use ($request) {
                        $query->where('purchase_order_detail.material', $request->query('material'));
                    })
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
                        'type'      => $request->query('type'),
                        'purcDoc'   => $request->query('purcDoc'),
                        'salesDoc'  => $request->query('salesDoc'),
                        'material'  => $request->query('material'),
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
                    ->when($request->query('purcDoc'), function ($query) use ($request) {
                        $query->where('purchase_order.purc_doc', $request->query('purcDoc'));
                    })
                    ->when($request->query('salesDoc'), function ($query) use ($request) {
                        $query->where('inventory_detail.sales_doc', $request->query('salesDoc'));
                    })
                    ->when($request->query('material'), function ($query) use ($request) {
                        $query->where('purchase_order_detail.material', $request->query('material'));
                    })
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
                        'type'      => $request->query('type'),
                        'purcDoc'   => $request->query('purcDoc'),
                        'salesDoc'  => $request->query('salesDoc'),
                        'material'  => $request->query('material'),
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
                    ->when($request->query('purcDoc'), function ($query) use ($request) {
                        $query->where('purchase_order.purc_doc', $request->query('purcDoc'));
                    })
                    ->when($request->query('salesDoc'), function ($query) use ($request) {
                        $query->where('inventory_detail.sales_doc', $request->query('salesDoc'));
                    })
                    ->when($request->query('material'), function ($query) use ($request) {
                        $query->where('purchase_order_detail.material', $request->query('material'));
                    })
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
                        'type'      => $request->query('type'),
                        'purcDoc'   => $request->query('purcDoc'),
                        'salesDoc'  => $request->query('salesDoc'),
                        'material'  => $request->query('material'),
                    ]);
                break;
        }

        $material = Product::all();

        $title = 'Dashboard Aging';
        return view('dashboard.aging.detail', compact('title', 'text', 'inventoryDetail', 'material'));
    }

    public function dashboardOutbound(Request $request): View
    {
        $outbound = Outbound::with('customer', 'user')
            ->where('type', 'outbound')
            ->when($request->query('purcDoc'), function ($q) use ($request) {
                $q->where('purc_doc', $request->query('purcDoc'));
            })
            ->when($request->query('salesDoc'), function ($q) use ($request) {
                $q->where('sales_doc', 'LIKE', '%' . $request->query('salesDoc') . '%');
            })
            ->when($request->query('customer'), function ($q) use ($request) {
                $q->where('customer_id', $request->query('customer'));
            })
            ->when($request->query('number'), function ($q) use ($request) {
                $q->where('delivery_note_number', $request->query('number'));
            })
            ->latest()
            ->paginate(10)
            ->appends([
                'purcDoc'   => $request->query('purcDoc'),
                'salesDoc'  => $request->query('salesDoc'),
                'customer'  => $request->query('customer'),
                'number'    => $request->query('number'),
            ]);

        foreach ($outbound as $item) {
            $item->price = DB::table('outbound_detail')
                ->leftJoin('inventory_package_item', 'inventory_package_item.id', '=', 'outbound_detail.inventory_package_item_id')
                ->leftJoin('purchase_order_detail', 'purchase_order_detail.id', '=', 'inventory_package_item.purchase_order_detail_id')
                ->where('outbound_detail.outbound_id', $item->id)
                ->select([
                    (shouldHidePrices() ? DB::raw('0 as price') : DB::raw('SUM(outbound_detail.qty * purchase_order_detail.net_order_price) as price')),
                ])
                ->value('price');
        }

        $customers = Customer::all();

        // Summary stats
        $totalOutbound = Outbound::where('type', 'outbound')->count();
        $totalOutboundQty = Outbound::where('type', 'outbound')->sum('qty');
        $outboundThisMonth = Outbound::where('type', 'outbound')
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->count();
        $outboundValueThisMonth = DB::table('outbound')
            ->leftJoin('outbound_detail', 'outbound_detail.outbound_id', '=', 'outbound.id')
            ->leftJoin('inventory_package_item', 'inventory_package_item.id', '=', 'outbound_detail.inventory_package_item_id')
            ->leftJoin('purchase_order_detail', 'purchase_order_detail.id', '=', 'inventory_package_item.purchase_order_detail_id')
            ->where('outbound.type', 'outbound')
            ->whereMonth('outbound.created_at', now()->month)
            ->whereYear('outbound.created_at', now()->year)
            ->sum(shouldHidePrices() ? DB::raw('0') : DB::raw('outbound_detail.qty * purchase_order_detail.net_order_price'));

        // Monthly outbound trend
        $monthlyOutbound = DB::table('outbound')
            ->where('type', 'outbound')
            ->where('created_at', '>=', now()->subMonths(11))
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as month, SUM(qty) as total_qty, COUNT(*) as total_orders")
            ->groupBy('month')
            ->orderBy('month')
            ->get()
            ->keyBy('month');

        // Fill missing months
        $monthlyTrend = [];
        $cursor = now()->subMonths(11)->startOfMonth();
        for ($i = 0; $i < 12; $i++) {
            $ym = $cursor->format('Y-m');
            $data = $monthlyOutbound->get($ym);
            $monthlyTrend[] = [
                'month'       => $cursor->format('M y'),
                'ym'          => $ym,
                'total_qty'   => (int) ($data->total_qty ?? 0),
                'total_orders' => (int) ($data->total_orders ?? 0),
            ];
            $cursor->addMonth();
        }

        // Outbound by destination
        $byDestination = DB::table('outbound')
            ->where('type', 'outbound')
            ->selectRaw('deliv_dest, COUNT(*) as total, SUM(qty) as total_qty')
            ->groupBy('deliv_dest')
            ->get();

        // Outbound by customer (top 10)
        $byCustomer = DB::table('outbound')
            ->leftJoin('customer', 'customer.id', '=', 'outbound.customer_id')
            ->where('outbound.type', 'outbound')
            ->selectRaw('customer.name, COUNT(*) as total_orders, SUM(outbound.qty) as total_qty')
            ->groupBy('customer.id', 'customer.name')
            ->orderByDesc('total_qty')
            ->limit(10)
            ->get();

        $title = 'Dashboard Outbound';
        return view('dashboard.outbound.index', compact('title', 'outbound', 'customers', 'totalOutbound', 'totalOutboundQty', 'outboundThisMonth', 'outboundValueThisMonth', 'monthlyTrend', 'byDestination', 'byCustomer'));
    }

    public function dashboardOutboundDetail(Request $request): View
    {
        $outbound = Outbound::with('customer', 'user')->where('id', $request->query('id'))->first();
        $outboundDetail = OutboundDetail::with('inventoryPackageItem', 'inventoryPackageItem.purchaseOrderDetail', 'outboundDetailSn')->where('outbound_id', $request->query('id'))->get();

        $title = 'Dashboard Outbound';
        return view('dashboard.outbound.detail', compact('title', 'outbound', 'outboundDetail'));
    }

    public function dashboardAgingDownloadPDF(Request $request): \Illuminate\Http\Response
    {
        switch ($request->query('type')) {
            case 1:
                $productAging = InventoryDetail::with('inventoryPackageItem', 'inventoryPackageItem.inventoryPackageItemSN', 'purchaseOrderDetail', 'purchaseOrderDetail.purchaseOrder')
                    ->where('qty', '!=', 0)
                    ->whereHas('inventoryPackageItem.inventoryPackageItemSN', function ($query) {
                        $query->where('qty', '!=', 0);
                    })
                    ->whereBetween('aging_date', [Carbon::now()->subDays(90)->startOfDay(), Carbon::now()->subDays(0)->endOfDay()])
                    ->get();
                break;
            case 2:
                $productAging = InventoryDetail::with('inventoryPackageItem', 'inventoryPackageItem.inventoryPackageItemSN', 'purchaseOrderDetail', 'purchaseOrderDetail.purchaseOrder')
                    ->where('qty', '!=', 0)
                    ->whereHas('inventoryPackageItem.inventoryPackageItemSN', function ($query) {
                        $query->where('qty', '!=', 0);
                    })
                    ->whereBetween('inventory_detail.aging_date', [Carbon::now()->subDays(180)->startOfDay(), Carbon::now()->subDays(91)->endOfDay()])
                    ->get();
                break;
            case 3:
                $productAging = InventoryDetail::with('inventoryPackageItem', 'inventoryPackageItem.inventoryPackageItemSN', 'purchaseOrderDetail', 'purchaseOrderDetail.purchaseOrder')
                    ->where('qty', '!=', 0)
                    ->whereHas('inventoryPackageItem.inventoryPackageItemSN', function ($query) {
                        $query->where('qty', '!=', 0);
                    })
                    ->whereBetween('inventory_detail.aging_date', [Carbon::now()->subDays(365)->startOfDay(), Carbon::now()->subDays(181)->endOfDay()])
                    ->get();
                break;
            case 4:
                $productAging = InventoryDetail::with('inventoryPackageItem', 'inventoryPackageItem.inventoryPackageItemSN', 'purchaseOrderDetail', 'purchaseOrderDetail.purchaseOrder')
                    ->where('qty', '!=', 0)
                    ->whereHas('inventoryPackageItem.inventoryPackageItemSN', function ($query) {
                        $query->where('qty', '!=', 0);
                    })
                    ->where('inventory_detail.aging_date', '<', Carbon::now()->subDays(365)->startOfDay())
                    ->get();
                break;
        }

        $data = [
            'productAging' => $productAging,
        ];

        $pdf = Pdf::loadView('pdf.dashboard-aging', $data)->setPaper('a4', 'landscape');;
        return $pdf->stream('Report Dashboard Aging.pdf');
    }

    public function dashboardAgingDownloadExcel(Request $request)
    {
        switch ($request->query('type')) {
            case 1:
                $productAging = InventoryDetail::with('inventoryPackageItem', 'inventoryPackageItem.inventoryPackageItemSN', 'purchaseOrderDetail', 'purchaseOrderDetail.purchaseOrder')
                    ->where('qty', '!=', 0)
                    ->whereHas('inventoryPackageItem.inventoryPackageItemSN', function ($query) {
                        $query->where('qty', '!=', 0);
                    })
                    ->whereBetween('aging_date', [Carbon::now()->subDays(90)->startOfDay(), Carbon::now()->subDays(0)->endOfDay()])
                    ->get();
                break;
            case 2:
                $productAging = InventoryDetail::with('inventoryPackageItem', 'inventoryPackageItem.inventoryPackageItemSN', 'purchaseOrderDetail', 'purchaseOrderDetail.purchaseOrder')
                    ->where('qty', '!=', 0)
                    ->whereHas('inventoryPackageItem.inventoryPackageItemSN', function ($query) {
                        $query->where('qty', '!=', 0);
                    })
                    ->whereBetween('inventory_detail.aging_date', [Carbon::now()->subDays(180)->startOfDay(), Carbon::now()->subDays(91)->endOfDay()])
                    ->get();
                break;
            case 3:
                $productAging = InventoryDetail::with('inventoryPackageItem', 'inventoryPackageItem.inventoryPackageItemSN', 'purchaseOrderDetail', 'purchaseOrderDetail.purchaseOrder')
                    ->where('qty', '!=', 0)
                    ->whereHas('inventoryPackageItem.inventoryPackageItemSN', function ($query) {
                        $query->where('qty', '!=', 0);
                    })
                    ->whereBetween('inventory_detail.aging_date', [Carbon::now()->subDays(365)->startOfDay(), Carbon::now()->subDays(181)->endOfDay()])
                    ->get();
                break;
            case 4:
                $productAging = InventoryDetail::with('inventoryPackageItem', 'inventoryPackageItem.inventoryPackageItemSN', 'purchaseOrderDetail', 'purchaseOrderDetail.purchaseOrder')
                    ->where('qty', '!=', 0)
                    ->whereHas('inventoryPackageItem.inventoryPackageItemSN', function ($query) {
                        $query->where('qty', '!=', 0);
                    })
                    ->where('inventory_detail.aging_date', '<', Carbon::now()->subDays(365)->startOfDay())
                    ->get();
                break;
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $sheet->setCellValue('A1', 'Purc Doc');
        $sheet->setCellValue('B1', 'Sales Doc');
        $sheet->setCellValue('C1', 'Material');
        $sheet->setCellValue('D1', 'PO Item Desc');
        $sheet->setCellValue('E1', 'Prod Hierarchy Desc');
        $sheet->setCellValue('F1', 'Stock');
        $sheet->setCellValue('G1', 'Nominal USD');
        $sheet->setCellValue('H1', 'Nominal IDR');
        $sheet->setCellValue('I1', 'Aging Date');
        $sheet->setCellValue('J1', 'Serial Number');

        $column = 2;
        foreach ($productAging as $product) {
            $sheet->setCellValue("A" . $column, $product->purchaseOrderDetail->purchaseOrder->purc_doc);
            $sheet->setCellValue("B" . $column, $product->purchaseOrderDetail->sales_doc);
            $sheet->setCellValue("C" . $column, $product->purchaseOrderDetail->material);
            $sheet->setCellValue("D" . $column, $product->purchaseOrderDetail->po_item_desc);
            $sheet->setCellValue("E" . $column, $product->purchaseOrderDetail->prod_hierarchy_desc);
            $sheet->setCellValue("F" . $column, $product->qty);
            $sheet->setCellValue("G" . $column, $product->purchaseOrderDetail->net_order_price * $product->qty);
            $sheet->setCellValue("H" . $column, $product->purchaseOrderDetail->price_idr * $product->qty);
            $sheet->setCellValue("I" . $column, $product->aging_date);

            foreach ($product->inventoryPackageItem->inventoryPackageItemSN as $serialNumber) {
                $sheet->setCellValue("J" . $column, $serialNumber->serial_number);
                $column++;
            }
        }

        $writer = new Xlsx($spreadsheet);

        $response = new StreamedResponse(function () use ($writer) {
            $writer->save('php://output');
        });

        $fileName = 'Report Dashboard Aging.xlsx';
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', "attachment;filename=\"$fileName\"");
        $response->headers->set('Cache-Control', 'max-age=0');

        return $response;
    }

    // Mobile APP
    public function dashboardMobile(): View
    {
        $title = 'Dashboard';
        return view('mobile.dashboard.index', compact('title'));
    }
}
