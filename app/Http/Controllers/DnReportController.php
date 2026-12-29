<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\DnReport;
use App\Models\DnReportFile;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DnReportController extends Controller
{
    public function index(Request $request): View
    {
        $reports = $this->filteredQuery($request)
            ->with('customer', 'createdBy', 'files')
            ->latest()
            ->paginate($request->get('per_page', 10))
            ->appends($request->query());

        $summary = $this->statusSummary($request);
        $customer = Customer::all();
        $title = 'DN Report';

        return view('inventory.dn-report.index', compact('title', 'reports', 'customer', 'summary'));
    }

    public function create(): View
    {
        $customer = Customer::all();
        $report = null;
        $title = 'DN Report';

        return view('inventory.dn-report.form', compact('title', 'customer', 'report'));
    }

    public function edit(Request $request): View
    {
        $report = DnReport::findOrFail($request->get('id'));
        $customer = Customer::all();
        $title = 'DN Report';

        return view('inventory.dn-report.form', compact('title', 'customer', 'report'));
    }

    public function detail(Request $request): View
    {
        $report = DnReport::with(['customer', 'createdBy', 'updatedBy', 'releasedBy', 'handedToMoversBy', 'onDeliveryBy', 'signedBy', 'returnedBy', 'receivedByClientBy', 'files.createdBy'])
            ->findOrFail($request->get('id'));
        $title = 'DN Report';

        return view('inventory.dn-report.detail', compact('title', 'report'));
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'no_sttb' => 'required_without_all:no_bp,no_dn|nullable|string|max:255',
            'no_bp' => 'required_without_all:no_sttb,no_dn|nullable|string|max:255',
            'no_dn' => 'required_without_all:no_sttb,no_bp|nullable|string|max:255',
            'customer_id' => 'nullable|exists:customer,id',
            'city' => 'nullable|string|max:255',
            'note' => 'nullable|string',
            'released_at' => 'nullable|date',
        ]);

        $report = DnReport::create([
            ...$request->only('no_sttb', 'no_bp', 'no_dn', 'customer_id', 'city', 'note'),
            'status' => 'released',
            'released_by' => Auth::id(),
            'released_at' => $request->post('released_at') ?: now(),
            'created_by' => Auth::id(),
        ]);

        return response()->json([
            'status' => true,
            'message' => 'DN Report saved',
            'id' => $report->id,
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $request->validate([
            'id' => 'required|integer',
            'no_sttb' => 'required_without_all:no_bp,no_dn|nullable|string|max:255',
            'no_bp' => 'required_without_all:no_sttb,no_dn|nullable|string|max:255',
            'no_dn' => 'required_without_all:no_sttb,no_bp|nullable|string|max:255',
            'customer_id' => 'nullable|exists:customer,id',
            'city' => 'nullable|string|max:255',
            'note' => 'nullable|string',
            'released_at' => 'nullable|date',
            'handed_to_movers_pic' => 'nullable|string|max:255',
            'on_delivery_pic' => 'nullable|string|max:255',
            'signed_pic' => 'nullable|string|max:255',
            'received_by_name' => 'nullable|string|max:255',
            'received_by_client_pic' => 'nullable|string|max:255',
        ]);

        $report = DnReport::findOrFail($request->post('id'));
        $report->update([
            ...$request->only('no_sttb', 'no_bp', 'no_dn', 'customer_id', 'city', 'note', 'released_at'),
            ...$request->only('handed_to_movers_pic', 'on_delivery_pic', 'signed_pic', 'received_by_name', 'received_by_client_pic'),
            'updated_by' => Auth::id(),
        ]);

        return response()->json([
            'status' => true,
            'message' => 'DN Report updated',
            'id' => $report->id,
        ]);
    }

    public function advanceStatus(Request $request): JsonResponse
    {
        $request->validate([
            'id' => 'required|integer',
            'status' => 'required|string',
            'at' => 'nullable|date',
            'pic' => 'nullable|string|max:255',
        ]);

        $report = DnReport::findOrFail($request->post('id'));
        $next = $report->nextStatus();

        if ($next === null || $request->post('status') !== $next) {
            return response()->json(['status' => false, 'message' => 'Invalid status transition']);
        }

        $extra = [];
        if ($next === 'handed_to_movers' && $request->post('pic')) {
            $extra['handed_to_movers_pic'] = $request->post('pic');
        }
        if ($next === 'on_delivery' && $request->post('pic')) {
            $extra['on_delivery_pic'] = $request->post('pic');
        }
        if ($next === 'returned' && $request->post('pic')) {
            $extra['received_by_name'] = $request->post('pic');
        }
        if ($next === 'signed' && $request->post('pic')) {
            $extra['signed_pic'] = $request->post('pic');
        }
        if ($next === 'received_by_client') {
            $extra['received_by_client_pic'] = $request->post('pic') ?: $report->received_by_name;
        }

        $report->update([
            'status' => $next,
            "{$next}_by" => Auth::id(),
            "{$next}_at" => $request->post('at') ?: now(),
            'updated_by' => Auth::id(),
            ...$extra,
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Status updated to ' . DnReport::STATUS_LABELS[$next],
        ]);
    }

    public function uploadScan(Request $request): JsonResponse
    {
        $request->validate([
            'id' => 'required|integer',
            'no_dn' => 'nullable|string|max:255',
            'file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        $report = DnReport::findOrFail($request->post('id'));
        $file = $request->file('file');
        $name = time() . '_' . $report->id . '_' . $file->hashName();

        $file->storeAs('dn_scans', $name, 'local');

        $report->files()->create([
            'no_dn' => $request->post('no_dn') ?: $report->no_dn,
            'scan_file' => $name,
            'created_by' => Auth::id(),
        ]);
        $report->update(['updated_by' => Auth::id()]);

        return response()->json(['status' => true, 'message' => 'Scan uploaded']);
    }

    public function downloadScan(Request $request)
    {
        $dnFile = DnReportFile::findOrFail($request->get('id'));
        $name = basename($dnFile->scan_file ?? '');
        $path = 'dn_scans/' . $name;

        abort_unless($name !== '' && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, 'DN-' . ($dnFile->no_dn ?: $dnFile->id) . '.' . pathinfo($name, PATHINFO_EXTENSION));
    }

    public function destroyScan(Request $request): JsonResponse
    {
        $dnFile = DnReportFile::findOrFail($request->get('id'));

        Storage::disk('local')->delete('dn_scans/' . basename($dnFile->scan_file ?? ''));
        $dnFile->delete();

        return response()->json(['status' => true, 'message' => 'Scan deleted']);
    }

    public function destroy(Request $request): JsonResponse
    {
        $report = DnReport::with('files')->findOrFail($request->get('id'));

        foreach ($report->files as $dnFile) {
            Storage::disk('local')->delete('dn_scans/' . basename($dnFile->scan_file ?? ''));
        }

        if ($report->scan_file) {
            Storage::disk('local')->delete('dn_scans/' . basename($report->scan_file));
        }

        $report->delete();

        return response()->json(['status' => true, 'message' => 'DN Report deleted']);
    }

    public function downloadExcel(Request $request): StreamedResponse
    {
        $reports = $this->filteredQuery($request)->with('customer', 'files')->latest()->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $headers = [
            'No', 'No STTB', 'No BP', 'No DN', 'Client', 'City', 'Status',
            'Released At', 'Handed to Movers At', 'Mover PIC', 'On Delivery At', 'Delivery PIC',
            'Signed At', 'Signed By', 'Returned At', 'Received By',
            'Received by Client At', 'Received by Client PIC', 'Note',
        ];
        foreach ($headers as $i => $header) {
            $sheet->setCellValue([$i + 1, 1], $header);
        }

        $row = 2;
        $no = 1;
        foreach ($reports as $report) {
            $sheet->setCellValue('A' . $row, $no);
            $sheet->setCellValue('B' . $row, $report->no_sttb);
            $sheet->setCellValue('C' . $row, $report->no_bp);
            $sheet->setCellValue('D' . $row, collect([$report->no_dn])->merge($report->files->pluck('no_dn'))->filter()->unique()->implode(', '));
            $sheet->setCellValue('E' . $row, $report->customer->name ?? '-');
            $sheet->setCellValue('F' . $row, $report->city);
            $sheet->setCellValue('G' . $row, DnReport::STATUS_LABELS[$report->status] ?? $report->status);
            $sheet->setCellValue('H' . $row, $report->released_at?->format('Y-m-d H:i'));
            $sheet->setCellValue('I' . $row, $report->handed_to_movers_at?->format('Y-m-d H:i'));
            $sheet->setCellValue('J' . $row, $report->handed_to_movers_pic);
            $sheet->setCellValue('K' . $row, $report->on_delivery_at?->format('Y-m-d H:i'));
            $sheet->setCellValue('L' . $row, $report->on_delivery_pic);
            $sheet->setCellValue('M' . $row, $report->signed_at?->format('Y-m-d H:i'));
            $sheet->setCellValue('N' . $row, $report->signed_pic);
            $sheet->setCellValue('O' . $row, $report->returned_at?->format('Y-m-d H:i'));
            $sheet->setCellValue('P' . $row, $report->received_by_name);
            $sheet->setCellValue('Q' . $row, $report->received_by_client_at?->format('Y-m-d H:i'));
            $sheet->setCellValue('R' . $row, $report->received_by_client_pic);
            $sheet->setCellValue('S' . $row, $report->note);
            $row++;
            $no++;
        }

        $writer = new Xlsx($spreadsheet);
        $fileName = 'DN Report ' . date('Y-m-d_H-i-s') . '.xlsx';

        $response = new StreamedResponse(function () use ($writer) {
            if (ob_get_length()) {
                @ob_end_clean();
            }
            $writer->save('php://output');
        });
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $fileName . '"');
        $response->headers->set('Cache-Control', 'max-age=0');

        return $response;
    }

    public function downloadPdf(Request $request)
    {
        $reports = $this->filteredQuery($request)->with('customer', 'files')->latest()->get();

        $pdf = Pdf::loadView('pdf.dn-report', compact('reports'))->setPaper('a4', 'landscape');

        return $pdf->stream('DN Report.pdf');
    }

    /**
     * Dashboard counts. Follows the client / number filters but not the status filter,
     * so the cards keep showing the full split while one of them is selected.
     */
    private function statusSummary(Request $request): array
    {
        $counts = $this->baseQuery($request)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $total = (int) $counts->sum();
        $completed = (int) $counts->get(DnReport::COMPLETED_STATUS, 0);
        // Floored so 100% only shows when nothing is outstanding.
        $completedPercent = $total > 0 ? (int) floor($completed / $total * 100) : 0;

        return [
            'total' => $total,
            'completed' => $completed,
            'incomplete' => $total - $completed,
            'completed_percent' => $completedPercent,
            'incomplete_percent' => $total > 0 ? 100 - $completedPercent : 0,
            'stages' => collect(DnReport::STATUS_FLOW)
                ->mapWithKeys(fn($status) => [$status => (int) $counts->get($status, 0)])
                ->all(),
        ];
    }

    private function filteredQuery(Request $request)
    {
        return $this->baseQuery($request)
            ->when($request->get('status'), fn($q, $v) => match ($v) {
                'completed' => $q->where('status', DnReport::COMPLETED_STATUS),
                'incomplete' => $q->where('status', '!=', DnReport::COMPLETED_STATUS),
                default => $q->where('status', $v),
            });
    }

    private function baseQuery(Request $request)
    {
        return DnReport::query()
            ->when($request->get('client'), fn($q, $v) => $q->where('customer_id', $v))
            ->when($request->get('no_sttb'), fn($q, $v) => $q->where('no_sttb', 'like', "%{$v}%"))
            ->when($request->get('no_bp'), fn($q, $v) => $q->where('no_bp', 'like', "%{$v}%"))
            ->when($request->get('no_dn'), fn($q, $v) => $q->where(
                fn($q) => $q->where('no_dn', 'like', "%{$v}%")
                    ->orWhereHas('files', fn($f) => $f->where('no_dn', 'like', "%{$v}%"))
            ));
    }
}
