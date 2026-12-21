<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Outbound;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderDetail;
use App\Models\Storage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardCustomerController extends Controller
{
    public function index(): View
    {
        $customer = Customer::all();

        $title = 'Dashboard';
        return view('dashboard-customer.index', compact('title', 'customer'));
    }

    public function monthlyStock(): JsonResponse
    {
        $start = now()->subMonths(11)->startOfMonth();
        $end   = now()->endOfMonth();

        $inbound = DB::table('purchase_order')
            ->selectRaw('DATE_FORMAT(created_at, "%Y-%m") as ym, SUM(item_qty) as total')
            ->whereBetween('created_at', [$start, $end])
            ->groupBy('ym')
            ->pluck('total', 'ym')
            ->toArray();

        $outbound = DB::table('outbound')
            ->selectRaw('DATE_FORMAT(created_at, "%Y-%m") as ym, SUM(qty) as total')
            ->whereBetween('created_at', [$start, $end])
            ->groupBy('ym')
            ->pluck('total', 'ym')
            ->toArray();

        $data = [];
        $cursor = $start->copy();

        for ($i = 0; $i < 12; $i++) {
            $ym = $cursor->format('Y-m');

            $data[] = [
                'label'    => $cursor->format('M y'),
                'date_key' => $ym,
                'inbound'  => $inbound[$ym] ?? 0,
                'outbound' => $outbound[$ym] ?? 0,
            ];

            $cursor->addMonth();
        }

        return response()->json([
            'start' => $start->format('Y-m-d'),
            'end'   => $end->format('Y-m-d'),
            'data'  => $data
        ]);
    }

    public function cardJson(Request $request): JsonResponse
    {
        $customerId = $request->get('customer');

        $totalPO = PurchaseOrder::whereIn('status', ['new', 'open'])
            ->when($customerId, fn($q) => $q->where('customer_id', $customerId))
            ->count();

        $totalParent = DB::table('inventory_package_item')
            ->leftJoin('inventory_package', 'inventory_package_item.inventory_package_id', '=', 'inventory_package.id')
            ->leftJoin('purchase_order', 'purchase_order.id', '=', 'inventory_package.purchase_order_id')
            ->when($customerId, fn($q) => $q->where('purchase_order.customer_id', $customerId))
            ->where('inventory_package_item.is_parent', 1)
            ->sum('inventory_package_item.qty');

        $totalSO = DB::table('purchase_order')
            ->leftJoin('purchase_order_detail', 'purchase_order_detail.purchase_order_id', '=', 'purchase_order.id')
            ->whereIn('purchase_order.status', ['new', 'open'])
            ->where('purchase_order_detail.status', 'new')
            ->when($customerId, fn($q) => $q->where('purchase_order.customer_id', $customerId))
            ->count();

        $totalStock = DB::table('inventory')
            ->leftJoin('purchase_order', 'purchase_order.id', '=', 'inventory.purchase_order_id')
            ->where('inventory.type', 'inv')
            ->when($customerId, fn($q) => $q->where('purchase_order.customer_id', $customerId))
            ->sum('stock');

        $totalPrice = DB::table('inventory_detail as idt')
            ->leftJoin('purchase_order_detail as pod', 'pod.id', '=', 'idt.purchase_order_detail_id')
            ->leftJoin('purchase_order as po', 'po.id', '=', 'pod.purchase_order_id')
            ->whereNotIn('idt.storage_id', [1,2,3,4])
            ->where('idt.qty', '!=', 0)
            ->when($customerId, fn($q) => $q->where('po.customer_id', $customerId))
            ->selectRaw(shouldHidePrices() 
                ? '0 as total'
                : 'COALESCE(SUM(idt.qty * COALESCE(pod.net_order_price,0)),0) as total'
            )
            ->value('total');

        // Additional stats
        $totalCustomers = Customer::count();
        $totalStorageBins = Storage::whereNotNull('raw')->whereNotNull('area')->whereNotNull('rak')->whereNotNull('bin')->count();
        $totalOutboundMonth = DB::table('outbound')
            ->where('type', 'outbound')
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->when($customerId, fn($q) => $q->where('customer_id', $customerId))
            ->sum('qty');

        $totalVendors = DB::table('vendor')->count();

        return response()->json([
            'status'    => true,
            'data'      => [
                'totalPO'           => $totalPO,
                'totalSO'           => $totalSO,
                'totalStock'        => $totalStock,
                'totalPrice'        => $totalPrice,
                'totalParent'       => $totalParent,
                'totalCustomers'    => $totalCustomers,
                'totalVendors'      => $totalVendors,
                'totalStorageBins'  => $totalStorageBins,
                'totalOutboundMonth' => $totalOutboundMonth,
            ]
        ]);
    }

    public function topCustomersJson(): JsonResponse
    {
        $topCustomers = DB::table('inventory_detail as idt')
            ->leftJoin('purchase_order_detail as pod', 'pod.id', '=', 'idt.purchase_order_detail_id')
            ->leftJoin('purchase_order as po', 'po.id', '=', 'pod.purchase_order_id')
            ->leftJoin('customer as c', 'c.id', '=', 'po.customer_id')
            ->whereNotIn('idt.storage_id', [1,2,3,4])
            ->where('idt.qty', '!=', 0)
            ->selectRaw(shouldHidePrices()
                ? 'c.name, 0 as total_value'
                : 'c.name, COALESCE(SUM(idt.qty * COALESCE(pod.net_order_price,0)),0) as total_value'
            )
            ->groupBy('c.id', 'c.name')
            ->orderByDesc('total_value')
            ->limit(10)
            ->get();

        return response()->json([
            'status' => true,
            'data'   => $topCustomers,
        ]);
    }

    public function recentOutboundJson(): JsonResponse
    {
        $recent = Outbound::with('customer:id,name')
            ->where('type', 'outbound')
            ->latest()
            ->limit(8)
            ->get(['id', 'purc_doc', 'delivery_note_number', 'sales_doc', 'customer_id', 'qty', 'delivery_date', 'created_at']);

        return response()->json([
            'status' => true,
            'data'   => $recent,
        ]);
    }

    public function inbound(Request $request): View
    {
        $customer = Customer::all();

        $purchaseOrder = PurchaseOrder::with('customer:id,name', 'vendor:id,name', 'user:id,name')->paginate(10);

        $title = 'Dashboard Customer';
        return view('dashboard-customer.inbound', compact('title', 'customer', 'purchaseOrder'));
    }

    public function inboundDetail(Request $request): View
    {
        $purchaseOrder = PurchaseOrder::with('customer:id,name', 'vendor:id,name', 'user:id,name')->where('id', $request->query('id'))->first();
        $purchaseOrderDetail = PurchaseOrderDetail::where('purchase_order_id', $request->query('id'))->get();

        $title = 'Dashboard Customer';
        return view('dashboard-customer.inbound-detail', compact('title', 'purchaseOrder', 'purchaseOrderDetail'));
    }

    public function aging(): View
    {
        $customer = Customer::all();

        $title = 'Dashboard Customer';
        return view('dashboard-customer.aging', compact('title', 'customer'));
    }

    public function agingChartQty(): JsonResponse
    {
        $aging = DB::table('inventory_detail')
            ->whereNotIn('storage_id', [1,2,3,4])
            ->selectRaw("
                SUM(CASE WHEN DATEDIFF(CURDATE(), aging_date) BETWEEN 0 AND 90 THEN qty ELSE 0 END) AS day_1_90,
                SUM(CASE WHEN DATEDIFF(CURDATE(), aging_date) BETWEEN 91 AND 180 THEN qty ELSE 0 END) AS day_91_180,
                SUM(CASE WHEN DATEDIFF(CURDATE(), aging_date) BETWEEN 181 AND 365 THEN qty ELSE 0 END) AS day_181_365,
                SUM(CASE WHEN DATEDIFF(CURDATE(), aging_date) > 365 THEN qty ELSE 0 END) AS day_gt_365
            ")
            ->first();

        $series = [
            (int) $aging->day_1_90,
            (int) $aging->day_91_180,
            (int) $aging->day_181_365,
            (int) $aging->day_gt_365,
        ];

        return response()->json($series);
    }

    public function agingChartPrice(): JsonResponse
    {
        $aging = DB::table('inventory_detail')
            ->whereNotIn('storage_id', [1,2,3,4])
            ->leftJoin('purchase_order_detail', 'purchase_order_detail.id', '=', 'inventory_detail.purchase_order_detail_id')
            ->selectRaw(shouldHidePrices()
                ? "0 AS day_1_90, 0 AS day_91_180, 0 AS day_181_365, 0 AS day_gt_365"
                : "
                SUM(
                    CASE
                        WHEN DATEDIFF(CURDATE(), inventory_detail.aging_date) BETWEEN 0 AND 90
                            THEN inventory_detail.qty * COALESCE(purchase_order_detail.net_order_price, 0)
                        ELSE 0
                    END
                ) AS day_1_90,

                SUM(
                    CASE
                        WHEN DATEDIFF(CURDATE(), inventory_detail.aging_date) BETWEEN 91 AND 180
                            THEN inventory_detail.qty * COALESCE(purchase_order_detail.net_order_price, 0)
                        ELSE 0
                    END
                ) AS day_91_180,

                SUM(
                    CASE
                        WHEN DATEDIFF(CURDATE(), inventory_detail.aging_date) BETWEEN 181 AND 365
                            THEN inventory_detail.qty * COALESCE(purchase_order_detail.net_order_price, 0)
                        ELSE 0
                    END
                ) AS day_181_365,

                SUM(
                    CASE
                        WHEN DATEDIFF(CURDATE(), inventory_detail.aging_date) > 365
                            THEN inventory_detail.qty * COALESCE(purchase_order_detail.net_order_price, 0)
                        ELSE 0
                    END
                ) AS day_gt_365
            ")
            ->first();

        $series = [
            (float) $aging->day_1_90,
            (float) $aging->day_91_180,
            (float) $aging->day_181_365,
            (float) $aging->day_gt_365,
        ];


        return response()->json($series);
    }

    public function agingChartTable(): JsonResponse
    {
        $storage = Storage::whereNotNull('raw')->whereNotNull('area')->whereNotNull('rak')->whereNotNull('bin')->whereNull('deleted_at')->get();

        foreach ($storage as $item) {
            $aging = DB::table('inventory_detail')
                ->leftJoin('purchase_order_detail', 'purchase_order_detail.id', '=', 'inventory_detail.purchase_order_detail_id')
                ->where('inventory_detail.storage_id', $item->id)
                ->selectRaw(shouldHidePrices()
                ? "0 AS day_1_90, 0 AS day_91_180, 0 AS day_181_365, 0 AS day_gt_365"
                : "
                SUM(
                    CASE
                        WHEN DATEDIFF(CURDATE(), inventory_detail.aging_date) BETWEEN 0 AND 90
                            THEN inventory_detail.qty * COALESCE(purchase_order_detail.net_order_price, 0)
                        ELSE 0
                    END
                ) AS day_1_90,

                SUM(
                    CASE
                        WHEN DATEDIFF(CURDATE(), inventory_detail.aging_date) BETWEEN 91 AND 180
                            THEN inventory_detail.qty * COALESCE(purchase_order_detail.net_order_price, 0)
                        ELSE 0
                    END
                ) AS day_91_180,

                SUM(
                    CASE
                        WHEN DATEDIFF(CURDATE(), inventory_detail.aging_date) BETWEEN 181 AND 365
                            THEN inventory_detail.qty * COALESCE(purchase_order_detail.net_order_price, 0)
                        ELSE 0
                    END
                ) AS day_181_365,

                SUM(
                    CASE
                        WHEN DATEDIFF(CURDATE(), inventory_detail.aging_date) > 365
                            THEN inventory_detail.qty * COALESCE(purchase_order_detail.net_order_price, 0)
                        ELSE 0
                    END
                ) AS day_gt_365
            ")
                ->first();

            $item->aging1 = $aging->day_1_90;
            $item->aging2 = $aging->day_91_180;
            $item->aging3 = $aging->day_181_365;
            $item->aging4 = $aging->day_gt_365;
        }

        return response()->json([
            'data' => $storage,
        ]);
    }

    public function outbound(Request $request): View
    {
        $customer = Customer::all();

        $outbound = Outbound::with('customer', 'user')
            ->where('type', 'outbound')
            ->when($request->query('purcDoc'), function ($q) use ($request) {
                $q->where('purc_doc', $request->query('purcDoc'));
            })
            ->when($request->query('salesDoc'), function ($q) use ($request) {
                $q->where('sales_doc', 'LIKE', '%'.$request->query('salesDoc').'%');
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
                    DB::raw('SUM(outbound_detail.qty * purchase_order_detail.net_order_price) as price'),
                ])
                ->value('price');
        }

        $title = 'Dashboard Customer';
        return view('dashboard-customer.outbound', compact('title', 'customer', 'outbound'));
    }
}
