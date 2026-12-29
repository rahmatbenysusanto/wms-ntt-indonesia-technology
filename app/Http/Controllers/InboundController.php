<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Inventory;
use App\Models\InventoryDetail;
use App\Models\InventoryHistory;
use App\Models\InventoryItem;
use App\Models\InventoryPackage;
use App\Models\InventoryPackageItem;
use App\Models\InventoryPackageItemSN;
use App\Models\Product;
use App\Models\ProductPackage;
use App\Models\ProductPackageItem;
use App\Models\ProductPackageItemSN;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderDetail;
use App\Models\PurchaseOrderEditReq;
use App\Models\SerialNumber;
use App\Models\Storage;
use App\Models\Vendor;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InboundController extends Controller
{
    public function purchaseOrder(Request $request): View
    {
        $purchaseOrder = PurchaseOrder::with('vendor', 'customer', 'user');

        if ($request->query('purcDoc') != null) {
            $purchaseOrder = $purchaseOrder->where('purc_doc', $request->query('purcDoc'));
        }

        if ($request->query('vendor') != null) {
            $purchaseOrder = $purchaseOrder->where('vendor_id', $request->query('vendor'));
        }

        if ($request->query('customer') != null) {
            $purchaseOrder = $purchaseOrder->where('customer_id', $request->query('customer'));
        }

        if ($request->query('date') != null) {
            $purchaseOrder = $purchaseOrder->where('created_at', $request->query('date'));
        }

        $purchaseOrder = $purchaseOrder->latest()->paginate(10);

        foreach ($purchaseOrder as $po) {
            $po->total_qc = PurchaseOrderDetail::where('purchase_order_id', $po->id)->sum('qty_qc');
            $po->total_pa = InventoryHistory::where('purchase_order_id', $po->id)->where('type', 'inbound')->sum('qty');
        }

        $vendor = Vendor::all();
        $customer = Customer::all();

        $title = "Purchase Order";
        return view('inbound.purchase-order.index', compact('title', 'purchaseOrder', 'customer', 'vendor'));
    }

    public function purchaseOrderUpload(): View
    {
        $title = "Purchase Order";
        $vendors = Vendor::orderBy('name')->pluck('name')->unique()->values();
        $customers = Customer::orderBy('name')->pluck('name')->unique()->values();
        return view('inbound.purchase-order.upload', compact('title', 'vendors', 'customers'));
    }

    public function purchaseOrderManualCreate(): View
    {
        $title = "Create Purchase Order (Manual)";
        $vendors = Vendor::orderBy('name')->get();
        $customers = Customer::orderBy('name')->get();
        return view('inbound.purchase-order.create', compact('title', 'vendors', 'customers'));
    }

    /**
     * @throws GuzzleException
     */
    public function purchaseOrderUploadProcess(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('inbound_po')->info('PO Upload Process Started', ['user_id' => Auth::id()]);

            // 1) Mapping & normalisasi DI AWAL
            $rows = collect($request->post('purchaseOrder', []))
                ->map(function ($r) {
                    // pastikan key ada & tipe aman
                    return [
                        'purc_doc'        => trim((string)($r['purc_doc'] ?? '')),
                        'sales_doc'       => !empty($r['sales_doc']) ? trim((string)$r['sales_doc']) : null,
                        'item'            => trim((string)($r['item'] ?? '')),
                        'material'        => trim((string)($r['material'] ?? '')),
                        'po_item_desc'    => trim((string)($r['po_item_desc'] ?? '')),
                        'prod_hierarchy_desc' => $r['prod_hierarchy_desc'] ?? null,
                        'acc_ass_cat'     => $r['acc_ass_cat'] ?? null,
                        'vendor_name'     => trim((string)($r['vendor_name'] ?? '')),
                        'customer_name'   => isset($r['customer_name']) ? trim((string)$r['customer_name']) : null,
                        'stor_loc'        => $r['stor_loc'] ?? null,
                        'sloc_desc'       => $r['sloc_desc'] ?? null,
                        'valuation'       => $r['valuation'] ?? null,
                        'po_item_qty'     => (float)($r['po_item_qty'] ?? 0),
                        'net_order_price' => (float)($r['net_order_price'] ?? 0),
                        'currency'        => trim((string)($r['currency'] ?? 'IDR')),
                        'date'            => $r['date'] ?? null,
                    ];
                })
                ->filter(fn($r) => $r['purc_doc'] !== '' && $r['item'] !== '');

            if ($rows->isEmpty()) {
                DB::commit();
                return response()->json(['status' => true], 201);
            }

            // 2) Kelompokkan lebih dulu berdasarkan customer_name
            $groups = $rows->groupBy(fn($r) => $r['customer_name'] ?? '__NO_CUSTOMER__');

            // Cache sederhana agar hemat query
            $vendorCache   = [];
            $customerCache = [];
            $poCache       = [];

            $resolveVendor = function (string $name) use (&$vendorCache) {
                if ($name === '') return null;
                if (isset($vendorCache[$name])) return $vendorCache[$name];
                $vendor = Vendor::firstOrCreate(['name' => $name]);
                return $vendorCache[$name] = $vendor;
            };

            $resolveCustomer = function (?string $name) use (&$customerCache) {
                if (!$name) return null; // biarkan null kalau tidak ada customer
                if (isset($customerCache[$name])) return $customerCache[$name];
                $customer = Customer::firstOrCreate(['name' => $name]);
                return $customerCache[$name] = $customer;
            };

            foreach ($groups as $customerKey => $itemsByCustomer) {
                $customerName = $customerKey === '__NO_CUSTOMER__' ? null : $customerKey;
                $customer     = $resolveCustomer($customerName);

                foreach ($itemsByCustomer as $item) {
                    // --- Ambil/Buat PO (cache per purc_doc) ---
                    $purcDoc = $item['purc_doc'];
                    if (!isset($poCache[$purcDoc])) {
                        // Cek PO ada?
                        $checkPO = PurchaseOrder::where('purc_doc', $purcDoc)->lockForUpdate()->first();

                        if ($checkPO) {
                            $poCache[$purcDoc] = $checkPO;
                        } else {
                            // Buat vendor lebih dulu
                            $vendor = $resolveVendor($item['vendor_name']);

                            // NOTE:
                            // Jika skema kamu mewajibkan purchase_orders.customer_id, kita isi dengan customer pertama
                            // di grup ini. Jika tidak wajib, kamu bisa set null.
                            $purchaseOrder = PurchaseOrder::create([
                                'purc_doc'      => $purcDoc,
                                'vendor_id'     => $vendor?->id,
                                'customer_id'   => $customer?->id, // jika nantinya multi-customer per PO, kamu bisa jadikan nullable
                                'sales_doc_qty' => 0,
                                'material_qty'  => 0,
                                'item_qty'      => 0,
                                'status'        => 'new',
                                'created_by'    => Auth::id() ?? 1,
                            ]);
                            $poCache[$purcDoc] = $purchaseOrder;
                        }
                    }

                    /** @var \App\Models\PurchaseOrder $po */
                    $po = $poCache[$purcDoc];

                    // --- Cek detail item sudah ada? ---
                    $existsDetail = PurchaseOrderDetail::where('purchase_order_id', $po->id)
                        ->where('item', $item['item'])
                        ->first();

                    if ($existsDetail) {
                        continue; // skip jika sudah ada
                    }

                    // Opsional: sisipkan customer_id ke payload detail (jika storePurchaseOrderDetail butuh)
                    $item['__resolved_customer_id'] = $customer?->id;

                    // Simpan detail
                    $this->storePurchaseOrderDetail($po, $item);
                }
            }

            DB::commit();
            return response()->json(['status' => true], 201);
        } catch (\Throwable $err) {
            DB::rollBack();
            Log::channel('inbound_po')->error('PO Upload Process Failed: ' . $err->getMessage(), ['trace' => $err->getTraceAsString()]);
            Log::error($err->getMessage(), ['line' => $err->getLine(), 'trace' => $err->getTraceAsString()]);

            // Pesan yang aman & mudah dipahami user; detail teknis tetap di log
            $message = $err instanceof \RuntimeException
                ? $err->getMessage()
                : 'Terjadi kesalahan tidak terduga saat memproses data. Tidak ada data yang disimpan. Coba lagi atau hubungi admin.';

            $response = ['status' => 'error', 'message' => $message];

            // AI penjelasan = lapisan tipis OPSIONAL. Hanya aktif jika AI_API_KEY terisi;
            // kalau AI gagal → dilewati diam-diam, pesan deterministik tetap tampil ke user.
            if (!empty(config('services.ai.api_key'))) {
                try {
                    $response['ai_message'] = app(\App\Services\AiChatService::class)->explainError(
                        $err->getMessage(),
                        ['rows' => is_array($request->post('purchaseOrder')) ? count($request->post('purchaseOrder')) : 0]
                    );
                } catch (\Throwable $aiErr) {
                    Log::channel('inbound_po')->warning('AI explain skipped: ' . $aiErr->getMessage());
                }
            }

            return response()->json($response, 400);
        }
    }

    /**
     * PO dari daftar yang sudah ada di WMS, supaya customer & vendor tidak perlu dipilih ulang.
     */
    public function purchaseOrderUploadGrExisting(Request $request): \Illuminate\Http\JsonResponse
    {
        $request->validate(['purc_docs' => 'required|array', 'purc_docs.*' => 'string']);

        $purchaseOrders = PurchaseOrder::with('customer', 'vendor')
            ->whereIn('purc_doc', $request->post('purc_docs'))
            ->get()
            ->map(fn($po) => [
                'purc_doc' => $po->purc_doc,
                'customer' => $po->customer?->name,
                'vendor'   => $po->vendor?->name,
                'status'   => $po->status,
            ]);

        return response()->json(['status' => true, 'data' => $purchaseOrders]);
    }

    /**
     * Import format baru (GR/IR). File tidak punya qty PO, harga, customer, dan vendor:
     * qty memakai GR Itm Qty, customer & vendor dipilih per PO di halaman upload.
     */
    public function purchaseOrderUploadGrProcess(Request $request): \Illuminate\Http\JsonResponse
    {
        $request->validate([
            'purchaseOrder'                 => 'required|array',
            'purchaseOrder.*.purc_doc'      => 'required|string|max:255',
            'purchaseOrder.*.item'          => 'required|integer',
            'purchaseOrder.*.material'      => 'required|string|max:255',
            'purchaseOrder.*.po_item_desc'  => 'nullable|string|max:255',
            'purchaseOrder.*.sales_doc'     => 'nullable|string|max:255',
            'purchaseOrder.*.gr_qty'        => 'required|integer|min:1',
            'purchaseOrder.*.customer_name' => 'nullable|string|max:255',
            'purchaseOrder.*.vendor_name'   => 'nullable|string|max:255',
        ]);

        try {
            $result = DB::transaction(fn() => $this->importGrRows(collect($request->post('purchaseOrder'))));
            Log::channel('inbound_po')->info('PO GR Upload Processed', ['user_id' => Auth::id(), ...$result]);

            return response()->json(['status' => true, 'result' => $result], 201);
        } catch (ValidationException $err) {
            throw $err;
        } catch (\Throwable $err) {
            Log::channel('inbound_po')->error('PO GR Upload Failed: ' . $err->getMessage(), ['trace' => $err->getTraceAsString()]);

            return response()->json([
                'status'  => false,
                'message' => 'Terjadi kesalahan saat memproses data. Coba lagi atau hubungi admin.',
            ], 500);
        }
    }

    private function importGrRows(Collection $rows): array
    {
        $result = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'cancelled' => 0];

        foreach ($rows->groupBy('purc_doc') as $purcDoc => $items) {
            $purcDoc = (string) $purcDoc;
            $po = PurchaseOrder::where('purc_doc', $purcDoc)->lockForUpdate()->first();

            if ($po?->status === 'cancel') {
                $result['cancelled'] += $items->count();
                continue;
            }

            if (!$po) {
                $customerName = trim((string) ($items->first()['customer_name'] ?? ''));
                $vendorName = trim((string) ($items->first()['vendor_name'] ?? ''));
                if ($customerName === '' || $vendorName === '') {
                    throw ValidationException::withMessages([
                        'purchaseOrder' => "Customer dan vendor untuk PO {$purcDoc} belum dipilih.",
                    ]);
                }

                $po = PurchaseOrder::create([
                    'purc_doc'    => $purcDoc,
                    'customer_id' => Customer::firstOrCreate(['name' => $customerName])->id,
                    'vendor_id'   => Vendor::firstOrCreate(['name' => $vendorName])->id,
                    'status'      => 'new',
                    'created_by'  => Auth::id(),
                ]);
            }

            $hasNewQty = false;
            foreach ($items as $item) {
                $grQty = (int) $item['gr_qty'];
                $detail = PurchaseOrderDetail::where('purchase_order_id', $po->id)->where('item', $item['item'])->first();

                if (!$detail) {
                    $this->storePurchaseOrderDetail($po, [
                        'sales_doc'           => $item['sales_doc'] ?? null,
                        'item'                => $item['item'],
                        'material'            => str_replace('.', '', trim($item['material'])),
                        'po_item_desc'        => trim((string) ($item['po_item_desc'] ?? '')) ?: '-',
                        'prod_hierarchy_desc' => '-',
                        'vendor_name'         => $po->vendor?->name,
                        'customer_name'       => $po->customer?->name,
                        'po_item_qty'         => $grQty,
                        'without_price'       => true,
                        'net_order_price'     => 0,
                    ]);
                    $result['created']++;
                    $hasNewQty = true;
                } elseif ($grQty > $detail->po_item_qty) {
                    // GR bertambah: buka lagi item-nya agar selisih qty bisa di-QC.
                    // Qty tidak pernah diturunkan, karena bisa jadi sudah di-QC / put away.
                    $detail->update(['po_item_qty' => $grQty, 'status' => 'new']);
                    $result['updated']++;
                    $hasNewQty = true;
                } else {
                    $result['unchanged']++;
                }
            }

            if ($hasNewQty) {
                $this->refreshPurchaseOrderTotals($po->id);
                // PO yang sudah selesai harus muncul lagi di daftar QC
                if ($po->status === 'done') {
                    $po->update(['status' => 'process']);
                }
            }
        }

        return $result;
    }

    /**
     * Generate random 6-digit Sales Doc yang unik
     */
    private function generateSalesDoc(): string
    {
        do {
            $salesDoc = str_pad((string) rand(0, 999999), 6, '0', STR_PAD_LEFT);
        } while (PurchaseOrderDetail::where('sales_doc', $salesDoc)->exists());

        return $salesDoc;
    }

    private function storePurchaseOrderDetail($checkPO, mixed $item): void
    {
        $checkProduct = Product::where('material', $item['material'])->first();
        $productId = $checkProduct?->id ?? Product::create([
            'material'            => $item['material'],
            'po_item_desc'        => $item['po_item_desc'] ?? null,
            'prod_hierarchy_desc' => $item['prod_hierarchy_desc'] ?? null,
        ])->id;

        $formattedDate = !empty($item['date']) ? Carbon::createFromFormat('Y-m-d', $item['date'])->format('Y-m-d') : Carbon::now()->format('Y-m-d');

        $checkCurrencyDate = DB::table('currency')
            ->where('date', $formattedDate)
            ->first();

        if ($item['without_price'] ?? false) {
            $usdToIdr = 1.0; // tidak ada harga, jadi tidak perlu ambil kurs
        } elseif ($checkCurrencyDate === null) {
            $client = new Client([
                'base_uri'        => 'https://api.frankfurter.app/',
                'timeout'         => 5, // batasi tunggu respons — tanpa ini request bisa hang selamanya
                'connect_timeout' => 5, // batasi koneksi (DNS/handshake)
            ]);

            try {
                $res = $client->get($formattedDate, [
                    'query' => [
                        'base'    => 'USD',
                        'symbols' => 'IDR',
                    ]
                ]);
            } catch (\Throwable $e) {
                Log::channel('inbound_po')->warning('Frankfurter FX fetch failed: ' . $e->getMessage(), ['date' => $formattedDate]);
                throw new \RuntimeException("Gagal mendapatkan kurs USD/IDR untuk tanggal {$formattedDate} dari API kurs. Coba lagi nanti.");
            }

            $payload = json_decode((string) $res->getBody(), true);

            if (!isset($payload['rates']['IDR'])) {
                throw new \RuntimeException("Kurs USD/IDR tidak tersedia untuk tanggal {$formattedDate} di API kurs. Periksa kembali tanggal di file Excel.");
            }

            $usdToIdr = (float) $payload['rates']['IDR'];

            DB::table('currency')->insert([
                'price' => $usdToIdr,
                'date'  => $formattedDate,
            ]);
        } else {
            $usdToIdr = (float) $checkCurrencyDate->price;
        }

        if (($item['currency'] ?? 'IDR') === 'IDR') {
            $netOrderPrice = (float) $item['net_order_price'] / $usdToIdr;
            $priceIDR      = (float) $item['net_order_price'];
        } else {
            $netOrderPrice = (float) $item['net_order_price'];
            $priceIDR      = (float) $item['net_order_price'] * $usdToIdr;
        }

        PurchaseOrderDetail::create([
            'purchase_order_id'     => $checkPO->id,
            'product_id'            => $productId,
            'status'                => 'new',
            'qty_quality_control'   => 0,
            'sales_doc'             => !empty($item['sales_doc']) ? $item['sales_doc'] : $this->generateSalesDoc(),
            'item'                  => $item['item'] ?? null,
            'material'              => $item['material'] ?? null,
            'po_item_desc'          => $item['po_item_desc'] ?? null,
            'prod_hierarchy_desc'   => $item['prod_hierarchy_desc'] ?? null,
            'acc_ass_cat'           => $item['acc_ass_cat'] ?? null,
            'vendor_name'           => $item['vendor_name'] ?? null,
            'customer_name'         => $item['customer_name'] ?? null,
            'stor_loc'              => $item['stor_loc'] ?? null,
            'sloc_desc'             => $item['sloc_desc'] ?? null,
            'valuation'             => $item['valuation'] ?? null,
            'po_item_qty'           => $item['po_item_qty'] ?? null,
            'net_order_price'       => $netOrderPrice,
            'currency'              => 'USD',
            'price_idr'             => $priceIDR,
            'price_date'            => $formattedDate,
        ]);

        $this->refreshPurchaseOrderTotals($checkPO->id);
    }

    private function refreshPurchaseOrderTotals(int $purchaseOrderId): void
    {
        $query        = PurchaseOrderDetail::where('purchase_order_id', $purchaseOrderId);
        $salesDocsQty = (clone $query)->distinct('sales_doc')->count();
        $materialQty  = (clone $query)->distinct('material')->count();
        $itemQty      = (clone $query)->sum('po_item_qty');

        PurchaseOrder::where('id', $purchaseOrderId)->update([
            'sales_doc_qty' => $salesDocsQty,
            'material_qty'  => $materialQty,
            'item_qty'      => $itemQty,
        ]);
    }

    public function changeStatusPurchaseOrder(Request $request): \Illuminate\Http\JsonResponse
    {
        if ($request->post('type') == 'approved') {
            PurchaseOrder::find($request->post('id'))->update([
                'status' => 'open'
            ]);
        } else {
            PurchaseOrder::find($request->post('id'))->update([
                'status' => 'cancel'
            ]);
        }

        return response()->json([
            'status' => true
        ]);
    }

    public function purchaseOrderDetail(Request $request): View
    {
        $purchaseOrder = PurchaseOrder::with('user')->find($request->query('id'));
        $products = PurchaseOrderDetail::where('purchase_order_id', $request->query('id'))->get();

        $title = 'Purchase Order';
        return view('inbound.purchase-order.detail', compact('title', 'products', 'purchaseOrder'));
    }

    public function qualityControl(Request $request): View
    {
        $purchaseOrder = PurchaseOrder::with('vendor', 'customer', 'user');

        if ($request->query('purcDoc') != null) {
            $purchaseOrder = $purchaseOrder->where('purc_doc', $request->query('purcDoc'));
        }

        if ($request->query('vendor') != null) {
            $purchaseOrder = $purchaseOrder->where('vendor_id', $request->query('vendor'));
        }

        if ($request->query('customer') != null) {
            $purchaseOrder = $purchaseOrder->where('customer_id', $request->query('customer'));
        }

        if ($request->query('date') != null) {
            $purchaseOrder = $purchaseOrder->where('created_at', $request->query('date'));
        }

        $purchaseOrder = $purchaseOrder->latest()
            ->whereIn('status', ['open', 'process'])
            ->paginate(10);

        foreach ($purchaseOrder as $po) {
            $po->total_qc = PurchaseOrderDetail::where('purchase_order_id', $po->id)->sum('qty_qc');
        }

        $vendor = Vendor::all();
        $customer = Customer::all();

        $title = "Quality Control";
        return view('inbound.quality-control.index', compact('title', 'purchaseOrder', 'vendor', 'customer'));
    }

    public function qualityControlList(Request $request): View
    {
        $purchaseOrder = PurchaseOrder::find($request->query('id'));
        $sales_doc = PurchaseOrderDetail::where('purchase_order_id', $request->query('id'))
            ->groupBy('sales_doc')
            ->select([
                'sales_doc',
            ])
            ->get();

        foreach ($sales_doc as $doc) {
            $doc->product_qty = PurchaseOrderDetail::where('purchase_order_id', $request->query('id'))
                ->where('sales_doc', $doc->sales_doc)
                ->count();
            $doc->item_qty = PurchaseOrderDetail::where('purchase_order_id', $request->query('id'))
                ->where('sales_doc', $doc->sales_doc)
                ->sum('po_item_qty');

            $doc->qc_qty = PurchaseOrderDetail::where('purchase_order_id', $request->query('id'))
                ->where('sales_doc', $doc->sales_doc)
                ->sum('qty_qc');

            $status = PurchaseOrderDetail::where('purchase_order_id', $request->query('id'))
                ->where('sales_doc', $doc->sales_doc)
                ->where('status', 'new')
                ->count();

            $doc->status = $status == 0 ? 'done' : 'process';
        }

        $title = "Quality Control";
        return view('inbound.quality-control.process', compact('title', 'sales_doc', 'purchaseOrder'));
    }

    public function qualityControlProcess(Request $request): View
    {
        $purchaseOrder = PurchaseOrder::find($request->query('id'));
        $data = PurchaseOrderDetail::where('purchase_order_id', $purchaseOrder->id)
            ->where('status', 'new')
            ->orderBy('product_id')
            ->get();

        $products = [];
        foreach ($data as $item) {
            if ($item->po_item_qty > $item->qty_qc) {
                $products[] = [
                    'id'        => $item->id,
                    'sku'       => $item->material,
                    'name'      => $item->po_item_desc,
                    'type'      => $item->prod_hierarchy_desc,
                    'qty'       => $item->po_item_qty - $item->qty_qc,
                    'item'      => $item->item,
                    'qty_qc'    => 0,
                    'qty_qc_done' => $item->qty_qc,
                    'sales_doc' => $item->sales_doc,
                ];
            }
        }

        $title = "Quality Control";
        return view('inbound.quality-control.qc', compact('title', 'request', 'products', 'purchaseOrder'));
    }

    public function qualityControlStoreProcess(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('inbound_qc_process')->info('QC Store Process Started', ['po_id' => $request->post('purchaseOrderId'), 'user_id' => Auth::id()]);

            $purchaseOrder = PurchaseOrder::find($request->post('purchaseOrderId'));

            foreach ($request->post('qualityControl') as $products) {
                $directOutbound = false;

                $productPackage = ProductPackage::create([
                    'purchase_order_id' => $request->post('purchaseOrderId'),
                    'qty_item'          => count($products),
                    'qty'               => 0,
                    'status'            => 'open',
                    'note'              => $request->post('note'),
                    'created_by'        => Auth::id(),
                ]);

                $qty = 0;
                foreach ($products as $product) {
                    $purchaseOrderDetail = PurchaseOrderDetail::where('id', $product['id'])->first();
                    $productPackageItem = ProductPackageItem::create([
                        'product_package_id'        => $productPackage->id,
                        'product_id'                => $purchaseOrderDetail->product_id,
                        'purchase_order_detail_id'  => $product['id'],
                        'is_parent'                 => $product['parent'],
                        'qty'                       => $product['qty'] - $product['qtyDirect'],
                        'note'                      => $product['note'] ?? null,
                    ]);

                    foreach ($product['serialNumber'] ?? [] as $serialNumber) {
                        ProductPackageItemSN::create([
                            'product_package_item_id'   => $productPackageItem->id,
                            'serial_number'             => $serialNumber,
                        ]);
                    }

                    PurchaseOrderDetail::where('id', $product['id'])->increment('qty_qc', $product['qty']);
                    $purchaseOrderDetail = PurchaseOrderDetail::where('id', $product['id'])->first();
                    if ($purchaseOrderDetail->qty_qc == $purchaseOrderDetail->po_item_qty) {
                        $status = 'qc';
                    } else {
                        $status = 'new';
                    }
                    PurchaseOrderDetail::where('id', $product['id'])->update(['status' => $status]);

                    $qty += $product['qty'];

                    if ($product['putAwayStep'] == 0) {
                        $directOutbound = true;

                        if (count($product['SnDirect']) == $product['qty']) {
                            ProductPackage::where('id', $productPackage->id)->update(['status' => 'done']);
                        }
                    }
                }

                ProductPackage::where('id', $productPackage->id)->update([
                    'qty' => $qty,
                ]);


                // Create Direct Outbound langsung di inventory
                if ($directOutbound) {
                    $inventoryPackage = InventoryPackage::create([
                        'purchase_order_id' => $request->post('purchaseOrderId'),
                        'storage_id'        => 1,
                        'number'            => 'PA-' . date('YmdHis') . rand(100, 999),
                        'reff_number'       => 'Cross Docking',
                        'qty_item'          => 0,
                        'qty'               => 0,
                        'sales_docs'        => json_encode([]),
                        'product_package_id' => $productPackage->id,
                        'created_by'        => Auth::id(),
                    ]);

                    $qtyItemDirect = 0;
                    $qtyDirect = 0;
                    $salesDocsDirect = [];

                    // Insert Inventory Package Item
                    foreach ($products as $product) {
                        if ($product['putAwayStep'] == 0) {
                            $purchaseOrderDetail = PurchaseOrderDetail::where('id', $product['id'])->first();

                            $qtyDirectSN = count($product['SnDirect'] ?? []);

                            $productPackageItem = ProductPackageItem::create([
                                'product_package_id'        => $productPackage->id,
                                'product_id'                => $purchaseOrderDetail->product_id,
                                'purchase_order_detail_id'  => $product['id'],
                                'is_parent'                 => $product['parent'],
                                'direct_outbound'           => 1,
                                'qty'                       => $qtyDirectSN,
                                'note'                      => $product['note'] ?? null,
                            ]);

                            $inventoryPackageItem = InventoryPackageItem::create([
                                'inventory_package_id'      => $inventoryPackage->id,
                                'product_id'                => $purchaseOrderDetail->product_id,
                                'purchase_order_detail_id'  => $purchaseOrderDetail->id,
                                'is_parent'                 => $product['parent'],
                                'direct_outbound'           => 1,
                                'qty'                       => $qtyDirectSN,
                            ]);

                            // Insert Inventory Package Item SN
                            foreach ($product['SnDirect'] ?? [] as $snDirect) {
                                InventoryPackageItemSN::create([
                                    'inventory_package_item_id' => $inventoryPackageItem->id,
                                    'serial_number'             => $snDirect,
                                    'qty'                       => 1
                                ]);

                                ProductPackageItemSN::create([
                                    'product_package_item_id'   => $productPackageItem->id,
                                    'serial_number'             => $snDirect,
                                ]);
                            }

                            // Tambah Stock Inventory
                            $checkInventory = Inventory::where('purchase_order_id', $request->post('purchaseOrderId'))->where('type', 'inv')->first();
                            if ($checkInventory != null) {
                                Inventory::where('id', $checkInventory->id)->increment('stock', $qtyDirectSN);
                                $inventoryId = $checkInventory->id;
                            } else {
                                $inventory = Inventory::create([
                                    'purchase_order_id' => $request->post('purchaseOrderId'),
                                    'stock'             => $qtyDirectSN,
                                    'type'              => 'inv'
                                ]);
                                $inventoryId = $inventory->id;
                            }

                            InventoryDetail::create([
                                'inventory_id'              => $inventoryId,
                                'purchase_order_detail_id'  => $purchaseOrderDetail->id,
                                'storage_id'                => 1,
                                'inventory_package_item_id' => $inventoryPackageItem->id,
                                'sales_doc'                 => $purchaseOrderDetail->sales_doc,
                                'qty'                       => $qtyDirectSN,
                            ]);

                            $checkInventoryItem = InventoryItem::where('purc_doc', $purchaseOrder->purc_doc)
                                ->where('sales_doc', $purchaseOrderDetail->sales_doc)
                                ->where('product_id', $purchaseOrderDetail->product_id)
                                ->where('storage_id', 1)
                                ->where('type', 'inv')
                                ->first();
                            if ($checkInventoryItem != null) {
                                InventoryItem::where('id', $checkInventoryItem->id)->increment('stock', $qtyDirectSN);
                            } else {
                                InventoryItem::create([
                                    'purc_doc'      => $purchaseOrder->purc_doc,
                                    'sales_doc'     => $purchaseOrderDetail->sales_doc,
                                    'product_id'    => $purchaseOrderDetail->product_id,
                                    'storage_id'    => 1,
                                    'stock'         => $qtyDirectSN,
                                    'type'          => 'inv'
                                ]);
                            }

                            // Inventory History
                            InventoryHistory::create([
                                'purchase_order_id'             => $purchaseOrder->id,
                                'purchase_order_detail_id'      => $purchaseOrderDetail->id,
                                'inventory_package_item_id'     => $inventoryPackageItem->id,
                                'qty'                           => $qtyDirectSN,
                                'type'                          => 'inbound',
                                'serial_number'                 => json_encode($product['SnDirect']),
                                'created_by'                    => Auth::id()
                            ]);

                            $qtyItemDirect++;
                            $qtyDirect += $qtyDirectSN;
                            $salesDocsDirect[] = $purchaseOrderDetail->sales_doc;
                        }
                    }

                    InventoryPackage::where('id', $inventoryPackage->id)->update([
                        'qty_item'          => $qtyItemDirect,
                        'qty'               => $qtyDirect,
                        'sales_docs'        => json_encode(array_values(array_unique($salesDocsDirect))),
                    ]);
                }
            }

            // Check Purchase Order
            $checkPO = PurchaseOrderDetail::where('purchase_order_id', $request->post('purchaseOrderId'))
                ->where('status', 'new')
                ->count();
            if ($checkPO == 0) {
                $status = 'done';
            } else {
                $status = 'process';
            }

            PurchaseOrder::where('id', $request->post('purchaseOrderId'))->update([
                'status' => $status
            ]);

            DB::commit();
            return response()->json([
                'status' => true,
            ]);
        } catch (\Exception $err) {
            DB::rollBack();
            Log::channel('inbound_qc_process')->error('QC Store Process Failed: ' . $err->getMessage());
            Log::error($err->getMessage());
            Log::error($err->getLine());
            return response()->json([
                'status' => false,
            ]);
        }
    }

    public function putAway(Request $request): View
    {
        $putAway = ProductPackage::with('productPackageItem', 'purchaseOrder', 'purchaseOrder.customer', 'purchaseOrder.purchaseOrderDetail')
            ->whereHas('purchaseOrder', function ($query) use ($request) {
                if ($request->query('purcDoc') != null) {
                    $query->where('purc_doc', $request->query('purcDoc'));
                }
            })
            ->whereHas('purchaseOrder.purchaseOrderDetail', function ($query) use ($request) {
                if ($request->query('salesDoc') != null) {
                    $query->where('sales_doc', $request->query('salesDoc'));
                }
            })
            ->when($request->query('status'), function ($query) use ($request) {
                if ($request->query('status') == 'Put Away') {
                    $status = 'process';
                } elseif ($request->query('status') == 'In Progress') {
                    $status = 'inprogress';
                } else {
                    $status = 'done';
                }
                $query->where('status', $status);
            })
            ->where('qty_item', '!=', 0)
            ->latest()
            ->paginate(10);

        foreach ($putAway as $product) {
            $productPackageItemParent = ProductPackageItem::with('product')
                ->where('product_package_id', $product->id)
                ->where('is_parent', 1)
                ->where(function ($q) {
                    $q->whereNull('direct_outbound')->orWhere('direct_outbound', 0);
                })
                ->first();

            if (!$productPackageItemParent) {
                $productPackageItemParent = ProductPackageItem::with('product')
                    ->where('product_package_id', $product->id)
                    ->first();
            }

            $productPackageItem = ProductPackageItem::with('purchaseOrderDetail')
                ->where('product_package_id', $product->id)
                ->get();

            $sales_docs = [];
            foreach ($productPackageItem as $item) {
                $sales_docs[] = $item->purchaseOrderDetail->sales_doc;
            }

            $product->purchase_order = '';
            $product->sales_doc = array_unique($sales_docs);
            $product->product = $productPackageItemParent;

            // Only count items that need Put Away (exclude direct_outbound / cross-docking)
            $product->parent = ProductPackageItem::where('product_package_id', $product->id)
                ->where('is_parent', 1)
                ->where(function ($q) {
                    $q->whereNull('direct_outbound')->orWhere('direct_outbound', 0);
                })
                ->sum('qty');

            // Total qty yang perlu di-PA (exclude direct outbound)
            $product->pa_qty_total = ProductPackageItem::where('product_package_id', $product->id)
                ->where(function ($q) {
                    $q->whereNull('direct_outbound')->orWhere('direct_outbound', 0);
                })
                ->sum('qty');

            // Total qty yang sudah di-PA (exclude direct outbound)
            $product->qty_pa = ProductPackageItem::where('product_package_id', $product->id)
                ->where(function ($q) {
                    $q->whereNull('direct_outbound')->orWhere('direct_outbound', 0);
                })
                ->sum('qty_pa');
        }

        $title = 'Put Away';
        return view('inbound.put-away.index', compact('title', 'putAway'));
    }

    public function putAwayDetail(Request $request): View
    {
        $products = InventoryPackage::with('inventoryPackageItem', 'inventoryPackageItem.purchaseOrderDetail', 'storage', 'purchaseOrder', 'purchaseOrder.customer')->where('product_package_id', $request->query('id'))->get();

        $title = 'Put Away';
        return view('inbound.put-away.detail', compact('title', 'products'));
    }

    public function putAwayDetailOpen(Request $request): View
    {
        $products = ProductPackage::with('productPackageItem', 'productPackageItem.purchaseOrderDetail', 'productPackageItem.productPackageItemSn', 'purchaseOrder')->where('id', $request->query('id'))->get();

        // Load InventoryPackage notes yang sudah dibuat untuk PA ini
        $inventoryPackages = InventoryPackage::where('product_package_id', $request->query('id'))->get();

        $title = 'Put Away';
        return view('inbound.put-away.detail-open', compact('title', 'products', 'inventoryPackages'));
    }

    public function putAwayProcess(Request $request): View
    {
        $products = ProductPackageItem::with([
            'purchaseOrderDetail' => function ($purchaseOrderDetail) {
                $purchaseOrderDetail->select([
                    'id',
                    'item',
                    'material',
                    'po_item_desc',
                    'prod_hierarchy_desc',
                    'sales_doc'
                ]);
            },
            // Hanya load SN yang belum diproses (status != 1)
            'productPackageItemSn' => function ($query) {
                $query->where(function ($q) {
                    $q->where('status', '!=', 1)
                        ->orWhereNull('status');
                });
            }
        ])->where('product_package_id', $request->query('id'))
            // Hanya ambil item yang masih ada sisa QTY yang belum di-PA
            ->whereRaw('qty > COALESCE(qty_pa, 0)')
            // Exclude direct outbound items (cross-docking) — sudah masuk inventory via QC
            ->where(function ($q) {
                $q->whereNull('direct_outbound')->orWhere('direct_outbound', 0);
            })
            ->get();

        $storage = Storage::whereNotNull('raw')->whereNotNull('area')->whereNotNull('rak')->whereNotNull('bin')->whereNull('deleted_at')->get();

        $title = 'Put Away';
        return view('inbound.put-away.process', compact('title', 'products', 'storage'));
    }

    public function putAwayEdit(Request $request): View
    {
        $products = ProductPackageItem::with('productPackageItemSn', 'purchaseOrderDetail')
            ->where('product_package_id', $request->query('id'))
            ->orderBy('is_parent', 'desc')
            ->get();

        $title = 'Put Away';
        return view('inbound.put-away.edit', compact('title', 'products'));
    }

    public function findSerialNumber(Request $request): \Illuminate\Http\JsonResponse
    {
        if ($request->get('type') == 'parent') {
            $serialNumber = SerialNumber::where('product_parent_id', $request->get('id'))->where('product_parent_detail_id', $request->get('detail'))->select(['id', 'serial_number'])->get();
        } else {
            $serialNumber = SerialNumber::where('product_child_id', $request->get('id'))->where('product_child_detail_id', $request->get('detail'))->select(['id', 'serial_number'])->get();
        }

        return response()->json([
            'data' => $serialNumber
        ]);
    }

    public function findSNInventory(Request $request): \Illuminate\Http\JsonResponse
    {
        $serialNumber = InventoryPackageItemSN::where('inventory_package_item_id', $request->get('id'))->get();

        return response()->json([
            'data' => $serialNumber
        ]);
    }

    public function purchaseOrderSerialNumber(Request $request): View
    {
        $purchaseOrder = PurchaseOrder::find($request->query('id'));

        $title = 'Purchase Order';
        return view('inbound.purchase-order.serial-number', compact('title', 'purchaseOrder'));
    }

    public function putAwayStore(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('inbound_put_away_store')->info('Put Away Store Process Started', ['package_id' => $request->post('productPackageId'), 'user_id' => Auth::id(), 'note' => $request->post('note')]);

            $listBox = $request->post('box');
            $putAwayNumber = 'PA-' . date('ymdHis') . rand(111, 999);
            $numberBox = 1;
            $totalBox = count($listBox);
            $stock = 0;

            $productPackage = ProductPackage::find($request->post('productPackageId'));
            $checkInventory = Inventory::where('purchase_order_id', $productPackage->purchase_order_id)->where('type', 'inv')->first();
            if ($checkInventory == null) {
                $inventory = Inventory::create([
                    'purchase_order_id'     => $productPackage->purchase_order_id,
                    'stock'                 => 0,
                    'type'                  => 'inv',
                ]);

                $inventoryId = $inventory->id;
            } else {
                $inventoryId = $checkInventory->id;
            }

            foreach ($listBox as $box) {
                $salesDocs = [];
                $qtyItem = 0;
                $qty = 0;

                $inventoryPackage = InventoryPackage::create([
                    'purchase_order_id'     => $productPackage->purchase_order_id,
                    'storage_id'            => $box['location'],
                    'number'                => $putAwayNumber . '-' . $numberBox,
                    'reff_number'           => $numberBox . ' of ' . $totalBox,
                    'qty_item'              => 0,
                    'qty'                   => 0,
                    'sales_docs'            => json_encode([]),
                    'product_package_id'    => $productPackage->id,
                    'note'                  => $request->post('note'),
                    'created_by'            => Auth::id()
                ]);

                foreach ($box['parent'] ?? [] as $parent) {
                    $inventoryPackageItem = InventoryPackageItem::create([
                        'inventory_package_id'      => $inventoryPackage->id,
                        'product_id'                => $parent['productId'],
                        'purchase_order_detail_id'  => $parent['purchaseOrderDetailId'],
                        'is_parent'                 => 1,
                        'qty'                       => $parent['qtySelect'],
                        'note'                      => $request->post('note')
                    ]);

                    foreach ($parent['serialNumber'] ?? [] as $serialNumber) {
                        InventoryPackageItemSN::create([
                            'inventory_package_item_id' => $inventoryPackageItem->id,
                            'serial_number'             => $serialNumber,
                            'qty'                       => 1
                        ]);
                    }

                    InventoryDetail::create([
                        'inventory_id'              => $inventoryId,
                        'purchase_order_detail_id'  => $parent['purchaseOrderDetailId'],
                        'storage_id'                => $box['location'],
                        'inventory_package_item_id' => $inventoryPackageItem->id,
                        'sales_doc'                 => $parent['salesDoc'],
                        'qty'                       => $parent['qtySelect'],
                        'aging_date'                => date('Y-m-d H:i:s'),
                    ]);

                    InventoryHistory::create([
                        'purchase_order_id'             => $productPackage->purchase_order_id,
                        'purchase_order_detail_id'      => $parent['purchaseOrderDetailId'],
                        'inventory_package_item_id'     => $inventoryPackageItem->id,
                        'qty'                           => $parent['qtySelect'],
                        'type'                          => 'inbound',
                        'serial_number'                 => json_encode($parent['serialNumber']),
                        'created_by'                    => Auth::id()
                    ]);

                    $salesDocs[] = $parent['salesDoc'];
                    $stock += $parent['qtySelect'];
                    $qtyItem++;
                    $qty += $parent['qtySelect'];

                    // Update Product Package Item QTY PA (dengan safety guard)
                    $ppiParent = ProductPackageItem::find($parent['productPackageItemId']);
                    if ($ppiParent) {
                        $maxIncrement = max(0, ($ppiParent->qty ?? 0) - ($ppiParent->qty_pa ?? 0));
                        $safeQty = min($parent['qtySelect'], $maxIncrement);

                        if ($safeQty > 0) {
                            ProductPackageItem::where('id', $parent['productPackageItemId'])
                                ->increment('qty_pa', $safeQty);

                            // Update Status Serial Number — hanya SN yang masih belum diproses
                            if (!empty($parent['snIds'])) {
                                ProductPackageItemSn::whereIn('id', $parent['snIds'])
                                    ->where(function ($q) {
                                        $q->where('status', '!=', 1)
                                            ->orWhereNull('status');
                                    })
                                    ->update(['status' => 1]);
                            }
                        }

                        if ($safeQty < $parent['qtySelect']) {
                            Log::channel('inbound_put_away_store')->warning('Parent qty_pa capped', [
                                'productPackageItemId' => $parent['productPackageItemId'],
                                'requested' => $parent['qtySelect'],
                                'applied'   => $safeQty,
                                'max_qty'   => $ppiParent->qty,
                                'curr_pa'   => $ppiParent->qty_pa
                            ]);
                        }
                    }
                }

                foreach ($box['child'] ?? [] as $child) {
                    $inventoryPackageItem = InventoryPackageItem::create([
                        'inventory_package_id'      => $inventoryPackage->id,
                        'product_id'                => $child['productId'],
                        'purchase_order_detail_id'  => $child['purchaseOrderDetailId'],
                        'is_parent'                 => 0,
                        'qty'                       => $child['qtySelect'],
                        'note'                      => $request->post('note')
                    ]);

                    foreach ($child['serialNumber'] ?? [] as $serialNumber) {
                        InventoryPackageItemSN::create([
                            'inventory_package_item_id' => $inventoryPackageItem->id,
                            'serial_number'             => $serialNumber,
                            'qty'                       => 1
                        ]);
                    }

                    InventoryDetail::create([
                        'inventory_id'              => $inventoryId,
                        'purchase_order_detail_id'  => $child['purchaseOrderDetailId'],
                        'storage_id'                => $box['location'],
                        'inventory_package_item_id' => $inventoryPackageItem->id,
                        'sales_doc'                 => $child['salesDoc'],
                        'qty'                       => $child['qtySelect'],
                        'aging_date'                => date('Y-m-d H:i:s'),
                    ]);

                    InventoryHistory::create([
                        'purchase_order_id'             => $productPackage->purchase_order_id,
                        'purchase_order_detail_id'      => $child['purchaseOrderDetailId'],
                        'inventory_package_item_id'     => $inventoryPackageItem->id,
                        'qty'                           => $child['qtySelect'],
                        'type'                          => 'inbound',
                        'serial_number'                 => json_encode($child['serialNumber']),
                        'created_by'                    => Auth::id()
                    ]);

                    $salesDocs[] = $child['salesDoc'];
                    $stock += $child['qtySelect'];
                    $qtyItem++;
                    $qty += $child['qtySelect'];

                    // Update Product Package Item QTY PA (dengan safety guard)
                    $ppiChild = ProductPackageItem::find($child['productPackageItemId']);
                    if ($ppiChild) {
                        $maxIncrement = max(0, ($ppiChild->qty ?? 0) - ($ppiChild->qty_pa ?? 0));
                        $safeQty = min($child['qtySelect'], $maxIncrement);

                        if ($safeQty > 0) {
                            ProductPackageItem::where('id', $child['productPackageItemId'])
                                ->increment('qty_pa', $safeQty);

                            // Update Status Serial Number — hanya SN yang masih belum diproses
                            if (!empty($child['snIds'])) {
                                ProductPackageItemSn::whereIn('id', $child['snIds'])
                                    ->where(function ($q) {
                                        $q->where('status', '!=', 1)
                                            ->orWhereNull('status');
                                    })
                                    ->update(['status' => 1]);
                            }
                        }

                        if ($safeQty < $child['qtySelect']) {
                            Log::channel('inbound_put_away_store')->warning('Child qty_pa capped', [
                                'productPackageItemId' => $child['productPackageItemId'],
                                'requested' => $child['qtySelect'],
                                'applied'   => $safeQty,
                                'max_qty'   => $ppiChild->qty,
                                'curr_pa'   => $ppiChild->qty_pa
                            ]);
                        }
                    }
                }

                InventoryPackage::where('id', $inventoryPackage->id)->update([
                    'sales_docs'            => json_encode(array_values(array_unique($salesDocs))),
                    'qty_item'              => $qtyItem,
                    'qty'                   => $qty
                ]);

                $numberBox++;
            }

            // Inventory
            Inventory::where('id', $inventoryId)->increment('stock', $stock);

            // Calculate total QTY yang perlu di-PA (exclude direct_outbound karena itu sudah langsung ke inventory)
            $totalQtyPackage = ProductPackageItem::where('product_package_id', $productPackage->id)
                ->where(function($q) {
                    $q->whereNull('direct_outbound')->orWhere('direct_outbound', 0);
                })->sum('qty');

            // Total QTY yang sudah berhasil di-PA (pakai qty_pa sebagai sumber kebenaran)
            $processedQty = ProductPackageItem::where('product_package_id', $productPackage->id)
                ->where(function($q) {
                    $q->whereNull('direct_outbound')->orWhere('direct_outbound', 0);
                })->sum('qty_pa');

            // If processed QTY >= Total Package QTY, mark as done.
            if ($totalQtyPackage > 0 && $processedQty >= $totalQtyPackage) {
                ProductPackage::where('id', $productPackage->id)->update([
                    'status'    => 'done'
                ]);
            } elseif ($processedQty > 0) {
                // Partial PA
                ProductPackage::where('id', $productPackage->id)->update([
                    'status'    => 'inprogress'
                ]);
            } else {
                ProductPackage::where('id', $productPackage->id)->update([
                    'status'    => 'process' // Or 'open' depending on your flow, but let's stick to 'process' as active
                ]);
            }

            DB::commit();
            return response()->json([
                'status'    => true,
                'data'      => $request->post('productPackageId')
            ]);
        } catch (\Exception $err) {
            DB::rollBack();
            Log::channel('inbound_put_away_store')->error('Put Away Store Process Failed: ' . $err->getMessage());
            Log::error($err->getMessage());
            Log::error($err->getLine());
            return response()->json([
                'status' => false,
            ]);
        }
    }

    public function putAwayCancel(Request $request): \Illuminate\Http\RedirectResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('inbound_put_away_process')->info('Put Away Cancel Process Started', ['id' => $request->query('id'), 'user_id' => Auth::id()]);

            $id = $request->query('id');
            $productPackage = ProductPackage::find($id);

            if (!$productPackage) {
                return back()->with('error', 'Put Away not found');
            }

            // Get items
            $items = ProductPackageItem::where('product_package_id', $productPackage->id)->get();
            $hasProcessedAny = false;

            foreach ($items as $item) {
                // Skip direct outbound items — they bypass PA and already in inventory
                if ($item->direct_outbound) {
                    continue;
                }

                // Calculate quantity to cancel (Total assigned - Already Put Away)
                $qtyToCancel = $item->qty - $item->qty_pa;

                if ($qtyToCancel > 0) {
                    // Revert QC Qty in PurchaseOrderDetail
                    $poDetail = PurchaseOrderDetail::find($item->purchase_order_detail_id);
                    if ($poDetail) {
                        $poDetail->qty_qc -= $qtyToCancel;
                        if ($poDetail->qty_qc < 0) $poDetail->qty_qc = 0;

                        // Update status: If QC count drops below PO qty, it's not fully QC'd anymore
                        if ($poDetail->qty_qc < $poDetail->po_item_qty) {
                            $poDetail->status = 'new';
                        }
                        $poDetail->save();
                    }

                    // Delete unused SNs (status != 1 means not processed yet)
                    ProductPackageItemSN::where('product_package_item_id', $item->id)
                        ->where(function ($query) {
                            $query->where('status', '!=', 1)
                                ->orWhereNull('status');
                        })
                        ->delete();

                    // Update Item Qty to match what was actually processed
                    $item->qty = $item->qty_pa;
                    $item->save();
                }

                if ($item->qty_pa > 0) {
                    $hasProcessedAny = true;
                }

                // If item ends up with 0 qty (completely cancelled), delete it
                if ($item->qty == 0) {
                    $item->delete();
                }
            }

            // Recalculate Package Totals
            $totalQty = ProductPackageItem::where('product_package_id', $id)->sum('qty');
            $totalItems = ProductPackageItem::where('product_package_id', $id)->count();

            $productPackage->qty = $totalQty;
            $productPackage->qty_item = $totalItems;

            $msg = '';

            // Determine Package Status
            if ($totalQty == 0) {
                // Completely Cancelled
                $productPackage->delete();
                $msg = 'Put Away Cancelled Successfully. Products are available for QC again.';
            } else {
                // Partially Processed -> Mark remainder as cancelled, so this package is now 'done' with what it has.
                $productPackage->status = 'done';
                $productPackage->save();
                $msg = 'Unprocessed Put Away items cancelled. Processed items remain in inventory.';
            }

            // Re-evaluate Purchase Order Status
            $poId = $productPackage->purchase_order_id;
            $poDetailsCount = PurchaseOrderDetail::where('purchase_order_id', $poId)->count();
            $poDetailsNewCount = PurchaseOrderDetail::where('purchase_order_id', $poId)->where('status', 'new')->count();

            if ($poDetailsNewCount == $poDetailsCount) {
                PurchaseOrder::where('id', $poId)->update(['status' => 'open']);
            } else {
                PurchaseOrder::where('id', $poId)->update(['status' => 'process']);
            }

            DB::commit();
            return back()->with('success', $msg);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::channel('inbound_put_away_process')->error('Put Away Cancel Process Failed: ' . $e->getMessage());
            Log::error($e->getMessage());
            return back()->with('error', 'Failed to cancel Put Away');
        }
    }

    public function qualityControlCancel(Request $request): \Illuminate\Http\RedirectResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('inbound_qc_process')->info('Quality Control Cancel Process Started', ['id' => $request->query('id'), 'user_id' => Auth::id()]);

            $id = $request->query('id');
            $purchaseOrder = PurchaseOrder::find($id);

            if (!$purchaseOrder) {
                return back()->with('error', 'Purchase Order not found');
            }

            // Return status to 'new' (sent back to PO list for re-approval)
            // Existing 'qty_qc' in PurchaseOrderDetail remains as is (partial receipt remains)
            $purchaseOrder->status = 'new';
            $purchaseOrder->save();

            DB::commit();
            return back()->with('success', 'Quality Control cancelled and returned to Purchase Order');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::channel('inbound_qc_process')->error('Quality Control Cancel Process Failed: ' . $e->getMessage());
            Log::error($e->getMessage());
            return back()->with('error', 'Failed to cancel Quality Control');
        }
    }

    public function qualityControlProcessCcw(Request $request): View
    {
        $purcDocDetail = PurchaseOrderDetail::where('purchase_order_id', $request->query('id'))
            ->where(function ($query) {
                $query->where('status', 'new')
                    ->orWhereRaw('qty_qc < po_item_qty');
            })
            ->get();

        $title = 'Quality Control';
        return view('inbound.quality-control.ccw.index', compact('title', 'purcDocDetail'));
    }

    public function qualityControlStoreProcessCcw(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('inbound_qc_process')->info('QC CCW Store Process Started', ['po_id' => $request->post('purchaseOrderId'), 'user_id' => Auth::id()]);

            $fileName = $request->post('fileName');
            if (empty($fileName)) {
                throw new \Exception('File data QC tidak ditemukan. Silakan upload file CCW terlebih dahulu.');
            }
            // Security: pastikan file benar-benar ada di direktori json_uploads
            $safeName = basename($fileName);
            $path = storage_path('app/private/json_uploads/' . $safeName);
            if (!file_exists($path)) {
                throw new \Exception('File JSON tidak ditemukan. Silakan upload ulang file CCW.');
            }
            $compare = json_decode(file_get_contents($path), true);
            if (empty($compare)) {
                throw new \Exception('Data file CCW kosong. Tidak ada item yang bisa diproses.');
            }

            $purchaseOrder = PurchaseOrder::find($request->post('purchaseOrderId'));
            if (!$purchaseOrder) {
                throw new \Exception('Purchase Order tidak ditemukan. Silakan refresh halaman.');
            }

            foreach ($compare as $i => $item) {
                foreach ($item['salesDoc'] as $j => $so) {
                    if ($so['manual'] === true || $so['manual'] === 'true') {
                        $product = Product::where('material', $so['sap']['material'] ?? null)->first();
                        if ($product === null) {
                            $product = Product::create([
                                'material'            => $so['sap']['material'] ?? null,
                                'po_item_desc'        => $so['sap']['poItemDesc'] ?? null,
                                'prod_hierarchy_desc' => '-',
                            ]);
                        }

                        $createSO = PurchaseOrderDetail::create([
                            'purchase_order_id' => $request->post('purchaseOrderId'),
                            'product_id'        => $product->id,
                            'status'            => 'new',
                            'sales_doc'         => !empty($so['salesDoc']) ? $so['salesDoc'] : $this->generateSalesDoc(),
                            'item'              => 0,
                            'material'          => $so['sap']['material'] ?? null,
                            'po_item_desc'      => $so['sap']['poItemDesc'] ?? null,
                        ]);

                        $compare[$i]['salesDoc'][$j]['id'] = $createSO->id;
                    }
                }
            }

            $productPackage = ProductPackage::create([
                'purchase_order_id' => $request->post('purchaseOrderId'),
                'qty_item'          => 0,
                'qty'               => 0,
                'status'            => 'open',
                'note'              => $request->post('note'),
                'created_by'        => Auth::id()
            ]);

            $qty_item = 0;
            $qty = 0;
            $directOutbound = false;

            // Preload PurchaseOrderDetail (N+1 → 1 query) — setelah manual SO dibuat
            $poDetailIds = [];
            foreach ($compare as $item) {
                if (empty($item['salesDoc'])) continue;
                foreach ($item['salesDoc'] as $so) {
                    if (!empty($so['id'])) $poDetailIds[] = $so['id'];
                }
            }
            $poDetails = PurchaseOrderDetail::whereIn('id', array_unique($poDetailIds))->get()->keyBy('id');

            foreach ($compare as $item) {
                if ((int)($item['qty'] ?? 0) !== (int)($item['qtyAdd'] ?? 0) || empty($item['salesDoc'])) {
                    continue;
                }
                if ($item['putAwayStep'] == 0) {
                    $directOutbound = true;
                }

                $isParent = preg_match('/^\d+\.0$/', $item['lineNumber']);

                foreach ($item['salesDoc'] as $so) {
                    $purchaseOrderDetail = $poDetails->get($so['id']);
                    if (!$purchaseOrderDetail) continue;
                    $productPackageItem = ProductPackageItem::create([
                        'product_package_id'        => $productPackage->id,
                        'product_id'                => $purchaseOrderDetail->product_id,
                        'purchase_order_detail_id'  => $so['id'],
                        'is_parent'                 => $isParent ? 1 : 0,
                        'qty'                       => $so['qty'],
                        'note'                      => $item['note'] ?? null,
                    ]);

                    $snBulkData = [];
                    foreach ($so['serialNumber'] ?? [] as $serialNumber) {
                        $snBulkData[] = [
                            'product_package_item_id'  => $productPackageItem->id,
                            'serial_number'            => !empty($serialNumber) ? $serialNumber : "N/A",
                            'created_at'               => now(),
                            'updated_at'               => now(),
                        ];
                    }
                    if (!empty($snBulkData)) {
                        ProductPackageItemSN::insert($snBulkData);
                    }

                    $newQtyQc = ($purchaseOrderDetail->qty_qc ?? 0) + $so['qty'];
                    $status = $newQtyQc >= $purchaseOrderDetail->po_item_qty ? 'qc' : 'new';

                    PurchaseOrderDetail::where('id', $so['id'])
                        ->update([
                            'status' => $status,
                            'qty_qc' => $newQtyQc,
                        ]);

                    $qty_item++;
                    $qty += $so['qty'];
                }
            }

            if ($qty_item === 0) {
                throw new \Exception('Tidak ada item yang dapat diproses. Pastikan setiap item sudah memiliki Sales Doc dan QTY terisi dengan benar.');
            }

            ProductPackage::where('id', $productPackage->id)->update([
                'qty_item'  => $qty_item,
                'qty'       => $qty,
            ]);

            // Direct Outbound
            if ($directOutbound) {
                $inventoryPackage = InventoryPackage::create([
                    'purchase_order_id' => $request->post('purchaseOrderId'),
                    'storage_id'        => 1,
                    'number'            => 'PA-' . date('YmdHis') . rand(100, 999),
                    'reff_number'       => 'Cross Docking',
                    'qty_item'          => 0,
                    'qty'               => 0,
                    'sales_docs'        => json_encode([]),
                    'product_package_id' => $productPackage->id,
                    'created_by'        => Auth::id(),
                ]);

                $qtyItemDirect = 0;
                $qtyDirect = 0;
                $salesDocsDirect = [];

                foreach ($compare as $item) {
                    if ((int)($item['qty'] ?? 0) !== (int)($item['qtyAdd'] ?? 0) || empty($item['salesDoc'])) {
                        continue;
                    }
                    if ($item['putAwayStep'] == 0) {
                        foreach ($item['salesDoc'] as $salesDoc) {
                            if ($salesDoc['qtyDirect'] != 0) {

                                $purchaseOrderDetail = PurchaseOrderDetail::find($salesDoc['id']);
                                $inventoryPackageItem = InventoryPackageItem::create([
                                    'inventory_package_id'      => $inventoryPackage->id,
                                    'product_id'                => $purchaseOrderDetail->product_id,
                                    'purchase_order_detail_id'  => $purchaseOrderDetail->id,
                                    'is_parent'                 => 0,
                                    'direct_outbound'           => 1,
                                    'qty'                       => $salesDoc['qtyDirect'],
                                    'note'                      => $item['note'] ?? null,
                                ]);

                                // Serial Number (bulk insert)
                                $snDirectBulk = [];
                                foreach ($salesDoc['snDirect'] ?? [] as $serialNumber) {
                                    $snDirectBulk[] = [
                                        'inventory_package_item_id' => $inventoryPackageItem->id,
                                        'serial_number'             => $serialNumber,
                                        'qty'                       => 1,
                                        'created_at'                => now(),
                                        'updated_at'                => now(),
                                    ];
                                }
                                if (!empty($snDirectBulk)) {
                                    InventoryPackageItemSN::insert($snDirectBulk);
                                }

                                // Inventory
                                $checkInventory = Inventory::where('purchase_order_id', $purchaseOrderDetail->purchase_order_id)->where('type', 'inv')->first();
                                if ($checkInventory != null) {
                                    Inventory::where('id', $checkInventory->id)->increment('stock', $salesDoc['qtyDirect']);
                                    $inventoryId = $checkInventory->id;
                                } else {
                                    $inventory = Inventory::create([
                                        'purchase_order_id' => $purchaseOrderDetail->purchase_order_id,
                                        'stock'             => $salesDoc['qtyDirect'],
                                        'type'              => 'inv'
                                    ]);
                                    $inventoryId = $inventory->id;
                                }

                                InventoryDetail::create([
                                    'inventory_id'              => $inventoryId,
                                    'purchase_order_detail_id'  => $purchaseOrderDetail->id,
                                    'storage_id'                => 1,
                                    'inventory_package_item_id' => $inventoryPackageItem->id,
                                    'sales_doc'                 => $purchaseOrderDetail->sales_doc,
                                    'qty'                       => $salesDoc['qtyDirect'],
                                ]);

                                $checkInventoryItem = InventoryItem::where('purc_doc', $purchaseOrder->purc_doc)
                                    ->where('sales_doc', $purchaseOrderDetail->sales_doc)
                                    ->where('product_id', $purchaseOrderDetail->product_id)
                                    ->where('storage_id', 1)
                                    ->where('type', 'inv')
                                    ->first();
                                if ($checkInventoryItem != null) {
                                    InventoryItem::where('id', $checkInventoryItem->id)->increment('stock', $salesDoc['qtyDirect']);
                                } else {
                                    InventoryItem::create([
                                        'purc_doc'      => $purchaseOrder->purc_doc,
                                        'sales_doc'     => $purchaseOrderDetail->sales_doc,
                                        'product_id'    => $purchaseOrderDetail->product_id,
                                        'storage_id'    => 1,
                                        'stock'         => $salesDoc['qtyDirect'],
                                        'type'          => 'inv'
                                    ]);
                                }

                                // Inventory History
                                InventoryHistory::create([
                                    'purchase_order_id'             => $purchaseOrder->id,
                                    'purchase_order_detail_id'      => $purchaseOrderDetail->id,
                                    'inventory_package_item_id'     => $inventoryPackageItem->id,
                                    'qty'                           => $salesDoc['qtyDirect'],
                                    'type'                          => 'inbound',
                                    'serial_number'                 => json_encode($salesDoc['snDirect']),
                                    'created_by'                    => Auth::id()
                                ]);

                                $qtyDirect += $salesDoc['qtyDirect'];
                                $qtyItemDirect++;
                                $salesDocsDirect[] = $salesDoc['salesDoc'];
                            }
                        }
                    }
                }

                InventoryPackage::where('id', $inventoryPackage->id)->update([
                    'qty_item'  => $qtyItemDirect,
                    'qty'       => $qtyDirect,
                    'sales_docs' => json_encode(array_values(array_unique($salesDocsDirect))),
                ]);
            }

            // Check Purchase Order
            $checkPO = PurchaseOrderDetail::where('purchase_order_id', $request->post('purchaseOrderId'))
                ->where('status', 'new')
                ->count();
            if ($checkPO == 0) {
                $status = 'done';
            } else {
                $status = 'process';
            }

            PurchaseOrder::where('id', $request->post('purchaseOrderId'))->update([
                'status' => $status
            ]);

            DB::commit();
            return response()->json([
                'status' => true
            ]);
        } catch (\Exception $err) {
            DB::rollBack();
            Log::channel('inbound_qc_process')->error('QC CCW Store Process Failed: ' . $err->getMessage());
            Log::error($err->getMessage());
            Log::error($err->getLine());
            return response()->json([
                'status' => false,
                'message' => $err->getMessage(),
            ]);
        }
    }

    public function uploadFileCCW(Request $request): \Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse
    {
        $file = $request->file('json_file');

        if (!$file || !$file->isValid()) {
            return back()->withErrors(['json_file' => 'File tidak valid.']);
        }

        $fileName = time() . rand(1000, 9999) . '.json';

        $file->storeAs('json_uploads', $fileName);

        return response()->json([
            'fileName'  => $fileName,
        ]);
    }

    public function editPurchaseOrder(Request $request): View
    {
        $purchaseOrder = PurchaseOrderEditReq::with('requestBy', 'approvedBy')->latest()->paginate(10);

        $title = 'Purchase Order';
        return view('inbound.purchase-order.edit.index', compact('title', 'purchaseOrder'));
    }

    public function editPurchaseOrderProduct(): View
    {
        $purchaseOrder = PurchaseOrder::whereIn('status', ['new', 'open', 'process'])->get();

        $title = 'Purchase Order';
        return view('inbound.purchase-order.edit.product', compact('title', 'purchaseOrder'));
    }

    public function listMaterialEditPO(Request $request): \Illuminate\Http\JsonResponse
    {
        $purchaseOrderDetail = PurchaseOrderDetail::where('purchase_order_id', $request->get('id'))->where('status', 'new')->get();

        return response()->json([
            'data' => $purchaseOrderDetail
        ]);
    }

    public function editPurchaseOrderRequestEdit(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('inbound_po')->info('PO Request Edit Started', ['user_id' => Auth::id()]);

            foreach ($request->post('editProducts') as $requestEdit) {
                PurchaseOrderEditReq::create([
                    'purchase_order_id' => $requestEdit['data']['purchase_order_id'],
                    'request_by'        => Auth::id(),
                    'type'              => $requestEdit['ket'],
                    'note'              => $requestEdit['data']['note'],
                    'status'            => 'pending',
                    'details'           => json_encode($requestEdit['data'])
                ]);
            }

            DB::commit();
            return response()->json([
                'status' => true
            ]);
        } catch (\Exception $err) {
            DB::rollBack();
            Log::channel('inbound_po')->error('PO Request Edit Failed: ' . $err->getMessage());
            Log::error($err->getMessage());
            Log::error($err->getLine());
            return response()->json([
                'status' => false
            ]);
        }
    }

    public function editPurchaseOrderDetail(Request $request): View
    {
        $purchaseOrder = PurchaseOrderEditReq::with('requestBy', 'approvedBy')->find($request->query('id'));

        $title = 'Purchase Order';
        return view('inbound.purchase-order.edit.detail', compact('title', 'purchaseOrder'));
    }

    public function editPurchaseOrderApproved(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            DB::beginTransaction();
            Log::channel('inbound_po')->info('PO Edit Approved Started', ['id' => $request->get('id'), 'user_id' => Auth::id()]);

            PurchaseOrderEditReq::where('id', $request->get('id'))->update([
                'status'        => 'approved',
                'approved_by'   => Auth::id(),
                'approved_at'   => date('Y-m-d H:i:s'),
            ]);

            // Simpan hasil perubahan
            $detail = PurchaseOrderEditReq::find($request->get('id'));

            if ($detail->type == 'delete') {
                PurchaseOrderDetail::where('id', $detail->id)->delete();
            } else {
                $data = json_decode($detail->details, true);
                unset($data['note'], $data['created_at'], $data['updated_at']);

                if (!empty($data['price_date'])) {
                    $data['price_date'] = Carbon::parse($data['price_date'])->format('Y-m-d H:i:s');
                }

                PurchaseOrderDetail::where('id', $data['id'])->update($data);
                $purchaseOrderDetail = PurchaseOrderDetail::find($data['id']);

                $dateForRate = Carbon::parse($purchaseOrderDetail->price_date)->format('Y-m-d');

                $rate = Cache::remember("fx2:USD:IDR:{$dateForRate}", 86400, function () use ($dateForRate) {
                    $resp = Http::get("https://api.frankfurter.dev/v1/{$dateForRate}", [
                        'base' => 'USD',
                        'symbols' => 'IDR'
                    ]);

                    if ($resp->failed()) {
                        $resp = Http::get('https://api.frankfurter.dev/v1/latest', [
                            'base' => 'USD',
                            'symbols' => 'IDR'
                        ]);
                    }

                    $json = $resp->json() ?? [];
                    return (float)($json['rates']['IDR'] ?? 0);  // <-- simpan FLOAT, bukan array
                });

                $usd = (float)($data['net_order_price'] ?? $purchaseOrderDetail->net_order_price);
                $priceIdr = $rate > 0 ? $usd * $rate : 0.0;

                $purchaseOrderDetail->update([
                    'price_idr' => $priceIdr,
                ]);
            }

            $query = PurchaseOrderDetail::where('purchase_order_id', $detail->purchase_order_id);
            $salesDocsQty = (clone $query)->distinct('sales_doc')->count();
            $materialQty  = (clone $query)->distinct('material')->count();
            $itemQty = (clone $query)->sum('po_item_qty');

            PurchaseOrder::where('id', $detail->purchase_order_id)->update([
                'sales_doc_qty'  => $salesDocsQty,
                'material_qty'   => $materialQty,
                'item_qty'       => $itemQty,
            ]);

            DB::commit();
            return response()->json([
                'status' => true
            ]);
        } catch (\Exception $err) {
            DB::rollBack();
            Log::channel('inbound_po')->error('PO Edit Approved Failed: ' . $err->getMessage());
            Log::error($err->getMessage());
            Log::error($err->getLine());
            return response()->json([
                'status' => false
            ]);
        }
    }

    public function editPurchaseOrderCancel(Request $request): \Illuminate\Http\JsonResponse
    {
        PurchaseOrderEditReq::where('id', $request->get('id'))->update([
            'status' => 'cancel'
        ]);

        return response()->json([
            'status' => true
        ]);
    }

    public function indexMobile(Request $request): View
    {
        $purchaseOrder = PurchaseOrder::with('customer', 'user', 'purchaseOrderDetail')
            ->when($request->query('purcDoc'), function ($q) use ($request) {
                $q->where('purc_doc', 'LIKE', '%' . $request->query('purcDoc') . '%');
            })
            ->whereHas('customer', function ($customer) use ($request) {
                if ($request->query('customer') != null) {
                    $customer->where('name', 'LIKE', '%' . $request->query('customer') . '%');
                }
            })
            ->whereHas('purchaseOrderDetail', function ($purchaseOrderDetail) use ($request) {
                if ($request->query('salesDoc') != null) {
                    $purchaseOrderDetail->where('sales_doc', 'LIKE', '%' . $request->query('salesDoc') . '%');
                }

                if ($request->query('material') != null) {
                    $purchaseOrderDetail->where('material', 'LIKE', '%' . $request->query('material') . '%');
                }
            })
            ->latest()
            ->paginate(10)
            ->appends([
                'purcDoc'   => $request->query('purcDoc'),
                'salesDoc'  => $request->query('salesDoc'),
                'material'  => $request->query('material'),
                'customer'  => $request->query('customer'),
                'search'    => $request->query('search')
            ]);

        $customer = Customer::all();
        $products = Product::all();

        return view('mobile.inbound.index', compact('purchaseOrder', 'customer', 'products'));
    }

    public function indexDetailMobile(Request $request): View
    {
        $purchaseOrder = PurchaseOrder::with('customer', 'user')->where('id', $request->query('id'))->first();
        $purchaseOrderDetail = PurchaseOrderDetail::where('purchase_order_id', $request->query('id'))
            ->when($request->query('salesDoc'), function ($q) use ($request) {
                $q->where('sales_doc', 'LIKE', '%' . $request->query('salesDoc') . '%');
            })
            ->when($request->query('material'), function ($q) use ($request) {
                $q->where('material', 'LIKE', '%' . $request->query('material') . '%');
            })
            ->select([
                'sales_doc',
                DB::raw('SUM(po_item_qty) as qty'),
                DB::raw('count(sales_doc) as qtyProduct'),
                DB::raw('SUM(qty_qc) as qtyQc')
            ])
            ->groupBy('sales_doc')
            ->get();

        return view('mobile.inbound.detail', compact('purchaseOrderDetail', 'purchaseOrder'));
    }

    public function indexDetailSoMobile(Request $request): View
    {
        $salesDoc = $request->query('so');
        $purchaseOrderId = $request->query('po');

        $purchaseOrderDetail = PurchaseOrderDetail::where('purchase_order_id', $purchaseOrderId)
            ->where('sales_doc', $salesDoc)
            ->when($request->query('material'), function ($q) use ($request) {
                $q->where('material', 'LIKE', '%' . $request->query('material') . '%');
            })
            ->get();

        return view('mobile.inbound.detail-so', compact('purchaseOrderDetail', 'purchaseOrderId'));
    }

    public function purchaseOrderDownloadExcel(Request $request): StreamedResponse|\Illuminate\Http\RedirectResponse
    {
        $purchaseOrder = PurchaseOrder::with('customer', 'user', 'vendor')->where('id', $request->query('id'))->first();

        if (!$purchaseOrder) {
            return back()->with('error', 'Purchase Order not found');
        }

        $purchaseOrderDetail = PurchaseOrderDetail::where('purchase_order_id', $request->query('id'))->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $sheet->setCellValue('A1', 'Purc Doc');
        $sheet->setCellValue('A2', 'Vendor');
        $sheet->setCellValue('A3', 'Customer');
        $sheet->setCellValue('A4', 'Date');
        $sheet->setCellValue('A5', 'Created By');

        $sheet->setCellValue('B1', $purchaseOrder->purc_doc);
        $sheet->setCellValue('B2', $purchaseOrder->vendor?->name ?? '-');
        $sheet->setCellValue('B3', $purchaseOrder->customer?->name ?? '-');
        $sheet->setCellValue('B4', $purchaseOrder->created_at);
        $sheet->setCellValue('B5', $purchaseOrder->user?->name ?? '-');

        $sheet->setCellValue('A7', 'Sales Doc');
        $sheet->setCellValue('B7', 'Item');
        $sheet->setCellValue('C7', 'Material');
        $sheet->setCellValue('D7', 'PO Item Desc');
        $sheet->setCellValue('E7', 'Prod Hierarchy Desc');
        $sheet->setCellValue('F7', 'PO Item QTY');
        $sheet->setCellValue('G7', 'Net Order Price');
        $sheet->setCellValue('H7', 'QTY Quality Control');
        $sheet->setCellValue('I7', 'Serial Number');

        $column = 8;
        foreach ($purchaseOrderDetail as $detail) {
            if ($detail->qty_qc == 0) {
                $this->extracted($sheet, $column, $detail);

                $column++;
            } else {
                $serialNumber = DB::table('product_package_item')
                    ->leftJoin('product_package_item_sn', 'product_package_item_sn.product_package_item_id', '=', 'product_package_item.id')
                    ->where('product_package_item.purchase_order_detail_id', $detail->id)
                    ->select([
                        'product_package_item_sn.serial_number'
                    ])
                    ->get();

                foreach ($serialNumber as $index => $item) {
                    if ($index == 0) {
                        $this->extracted($sheet, $column, $detail);
                    } else {
                        $sheet->setCellValue('A' . $column, '');
                        $sheet->setCellValue('B' . $column, '');
                        $sheet->setCellValue('C' . $column, '');
                        $sheet->setCellValue('D' . $column, '');
                        $sheet->setCellValue('E' . $column, '');
                        $sheet->setCellValue('F' . $column, '');
                        $sheet->setCellValue('G' . $column, '');
                        $sheet->setCellValue('H' . $column, '');
                    }
                    $sheet->setCellValue('I' . $column, $item->serial_number);
                    $column++;
                }
            }
        }

        $writer = new Xlsx($spreadsheet);

        $response = new StreamedResponse(function () use ($writer) {
            $writer->save('php://output');
        });

        $fileName = 'Report Purchase Order ' . $purchaseOrder->purc_doc . ' ' . date('Y-m-d') . '.xlsx';
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', "attachment;filename=\"$fileName\"");
        $response->headers->set('Cache-Control', 'max-age=0');

        return $response;
    }

    public function indexDetailSoSnMobile(Request $request): View
    {
        $serialNumber = DB::table('inventory_package')
            ->leftJoin('inventory_package_item', 'inventory_package_item.inventory_package_id', '=', 'inventory_package.id')
            ->leftJoin('inventory_package_item_sn', 'inventory_package_item_sn.inventory_package_item_id', '=', 'inventory_package_item.id')
            ->where('inventory_package_item.purchase_order_detail_id', $request->query('id'))
            ->whereNotIn('inventory_package.storage_id', [1, 2, 3, 4])
            ->where('inventory_package_item.qty', '!=', 0)
            ->where('inventory_package_item_sn.qty', '!=', 0)
            ->select([
                'inventory_package_item_sn.serial_number'
            ])
            ->get();

        return view('mobile.inbound.sn', compact('request', 'serialNumber'));
    }

    /**
     * @param Worksheet $sheet
     * @param int $column
     * @param mixed $detail
     * @return void
     */
    public function extracted(Worksheet $sheet, int $column, mixed $detail): void
    {
        $sheet->setCellValue('A' . $column, $detail->sales_doc);
        $sheet->setCellValue('B' . $column, $detail->item);
        $sheet->setCellValue('C' . $column, $detail->material);
        $sheet->setCellValue('D' . $column, $detail->po_item_desc);
        $sheet->setCellValue('E' . $column, $detail->prod_hierarchy_desc);
        $sheet->setCellValue('F' . $column, $detail->po_item_qty);
        if (!shouldHidePrices()) {
            $sheet->setCellValue('G' . $column, $detail->net_order_price);
        }
        $sheet->setCellValue('H' . $column, $detail->qty_qc);
    }

    public function purchaseOrderDownloadPdf(Request $request): \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
    {
        $purchaseOrder = PurchaseOrder::with('customer', 'user', 'vendor')->where('id', $request->query('id'))->first();

        if (!$purchaseOrder) {
            return back()->with('error', 'Purchase Order not found');
        }

        $purchaseOrderDetail = PurchaseOrderDetail::where('purchase_order_id', $request->query('id'))->get();

        foreach ($purchaseOrderDetail as $detail) {
            $serials = DB::table('product_package_item')
                ->leftJoin('product_package_item_sn', 'product_package_item_sn.product_package_item_id', '=', 'product_package_item.id')
                ->where('product_package_item.purchase_order_detail_id', $detail->id)
                ->pluck('product_package_item_sn.serial_number')
                ->filter()
                ->values();

            $found = $serials->count();
            $qtyQc = $detail->qty_qc ?? 0;

            if ($found < $qtyQc) {
                $missing = $qtyQc - $found;
                for ($i = 0; $i < $missing; $i++) {
                    $serials->push("N/A");
                }
            }

            if ($found === 0 && $qtyQc > 0) {
                $serials = collect(array_fill(0, $qtyQc, "N/A"));
            }

            $detail->serialNumber = $serials;
        }

        $data = [
            'purchaseOrder'          => $purchaseOrder,
            'purchaseOrderDetail'    => $purchaseOrderDetail,
        ];

        $pdf = Pdf::loadView('pdf.inbound', $data)->setPaper('a4', 'landscape');;
        return $pdf->stream('Purchase Order ' . $purchaseOrder->purc_doc . '.pdf');
    }

    public function ccwDraftSave(Request $request)
    {
        try {
            DB::beginTransaction();

            $sap = $request->input('sap', []);
            $ccw = $request->input('ccw', []);
            $compare = $request->input('compare', []);

            PurchaseOrder::where('id', $request->input('purchaseOrderId'))
                ->update([
                    'sap'       => json_encode($sap, JSON_UNESCAPED_UNICODE),
                    'ccw'       => json_encode($ccw, JSON_UNESCAPED_UNICODE),
                    'compare'   => json_encode($compare, JSON_UNESCAPED_UNICODE),
                ]);

            DB::commit();

            return response()->json(['ok' => true, 'message' => 'saved']);
        } catch (\Exception $err) {
            DB::rollBack();
        }
    }

    public function updateKoli(Request $request): \Illuminate\Http\JsonResponse
    {
        $po = PurchaseOrder::find($request->post('id'));
        if ($po) {
            $po->update(['koli' => $request->post('koli')]);
            return response()->json(['status' => true]);
        }
        return response()->json(['status' => false], 404);
    }

    public function ccwDraftLoad(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = PurchaseOrder::where('id', $request->input('purchaseOrderId'))->first();

        return response()->json([
            'sap'           => json_decode($data->sap ?? '[]', true),
            'ccw'           => json_decode($data->ccw ?? '[]', true),
            'compare'       => json_decode($data->compare ?? '[]', true),
            'updated_at'    => $data->updated_at,
        ]);
    }
}
