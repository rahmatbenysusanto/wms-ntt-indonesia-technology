@extends('layout.index')
@section('title', 'DN Report')

@section('content')
    <div class="row">
        <div class="col-12">
            <div class="page-title-box d-sm-flex align-items-center justify-content-between">
                <h4 class="mb-sm-0">DN Report</h4>
                <div class="page-title-right">
                    <ol class="breadcrumb m-0">
                        <li class="breadcrumb-item"><a href="javascript: void(0);">Inventory</a></li>
                        <li class="breadcrumb-item active">DN Report</li>
                    </ol>
                </div>
            </div>
        </div>

        {{-- Dashboard --}}
        @php
            $activeStatus = request()->get('status');
            $statusUrl = fn($status) => route('inventory.dn-report', array_filter([
                ...request()->except('page', 'status'),
                'status' => $status,
            ]));
            $cards = [
                ['status' => null, 'label' => 'Total DN', 'value' => $summary['total'], 'icon' => 'mdi-file-document-outline', 'color' => 'primary', 'note' => 'All DN reports'],
                ['status' => 'completed', 'label' => 'Completed', 'value' => $summary['completed'], 'icon' => 'mdi-check-circle-outline', 'color' => 'success', 'note' => $summary['completed_percent'] . '% - received by client'],
                ['status' => 'incomplete', 'label' => 'Incomplete', 'value' => $summary['incomplete'], 'icon' => 'mdi-progress-clock', 'color' => 'warning', 'note' => $summary['incomplete_percent'] . '% - still in process'],
            ];
            $maxStage = max(1, ...array_values($summary['stages']));
        @endphp
        <div class="col-xl-4">
            @foreach ($cards as $card)
                <a href="{{ $statusUrl($card['status']) }}" title="Show {{ $card['label'] }}">
                    <div
                        class="card card-animate mb-3 border {{ $activeStatus == $card['status'] ? 'border-' . $card['color'] : 'border-transparent' }}">
                        <div class="card-body py-3">
                            <div class="d-flex align-items-center">
                                <div class="avatar-sm flex-shrink-0">
                                    <span
                                        class="avatar-title bg-{{ $card['color'] }}-subtle text-{{ $card['color'] }} rounded-2 fs-2">
                                        <i class="mdi {{ $card['icon'] }}"></i>
                                    </span>
                                </div>
                                <div class="flex-grow-1 ms-3">
                                    <p class="fw-medium text-muted mb-1">{{ $card['label'] }}</p>
                                    <h4 class="fs-4 mb-0">{{ number_format($card['value']) }}</h4>
                                </div>
                                <div class="text-muted small text-end">{{ $card['note'] }}</div>
                            </div>
                        </div>
                    </div>
                </a>
            @endforeach
        </div>
        <div class="col-xl-8 d-flex">
            <div class="card flex-grow-1 mb-3">
                <div class="card-header">
                    <h4 class="card-title mb-0">DN by Current Status</h4>
                </div>
                <div class="card-body d-flex flex-column justify-content-between">
                    @foreach ($summary['stages'] as $status => $count)
                        <a href="{{ $statusUrl($status) }}"
                            class="row g-2 align-items-center py-1 text-body {{ $activeStatus === $status ? 'fw-bold' : '' }}"
                            title="{{ \App\Models\DnReport::STATUS_LABELS[$status] }}: {{ number_format($count) }} DN">
                            <div class="col-5 col-md-4">{{ \App\Models\DnReport::STATUS_LABELS[$status] }}</div>
                            <div class="col">
                                <div class="bg-primary rounded-end"
                                    style="height: 12px; width: {{ round($count / $maxStage * 100, 2) }}%;"></div>
                            </div>
                            <div class="col-2 col-md-1 text-end">{{ number_format($count) }}</div>
                        </a>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="col-12">
            <div class="card">
                <div class="card-header">
                    <div class="d-flex justify-content-between align-items-center">
                        <h4 class="card-title mb-0">DN Report</h4>
                        <div class="d-flex gap-2">
                            <a href="{{ route('inventory.dn-report.download-excel', request()->query()) }}"
                                class="btn btn-success btn-sm">
                                <i class="mdi mdi-file-excel"></i> Download Excel
                            </a>
                            <a href="{{ route('inventory.dn-report.download-pdf', request()->query()) }}"
                                class="btn btn-danger btn-sm">
                                <i class="mdi mdi-file-pdf-box"></i> Download PDF
                            </a>
                            <a href="{{ route('inventory.dn-report.create') }}" class="btn btn-primary btn-sm">
                                <i class="mdi mdi-plus"></i> Create DN Report
                            </a>
                        </div>
                    </div>
                </div>
                <div class="card-body">
                    <form action="{{ url()->current() }}" method="GET">
                        <div class="row g-2">
                            <div class="col-md-2">
                                <label class="form-label">No STTB</label>
                                <input type="text" class="form-control" name="no_sttb"
                                    value="{{ request()->get('no_sttb') }}" placeholder="No STTB">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">No BP</label>
                                <input type="text" class="form-control" name="no_bp"
                                    value="{{ request()->get('no_bp') }}" placeholder="No BP">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">No DN</label>
                                <input type="text" class="form-control" name="no_dn"
                                    value="{{ request()->get('no_dn') }}" placeholder="No DN">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Client</label>
                                <select class="form-control select2Client" name="client">
                                    <option value="">-- Select Client --</option>
                                    @foreach ($customer as $item)
                                        <option value="{{ $item->id }}"
                                            {{ $item->id == request()->get('client') ? 'selected' : '' }}>
                                            {{ $item->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Status</label>
                                <select class="form-control" name="status">
                                    <option value="">-- All Status --</option>
                                    <option value="completed" {{ request()->get('status') == 'completed' ? 'selected' : '' }}>
                                        Completed</option>
                                    <option value="incomplete" {{ request()->get('status') == 'incomplete' ? 'selected' : '' }}>
                                        Incomplete</option>
                                    @foreach (\App\Models\DnReport::STATUS_LABELS as $value => $label)
                                        <option value="{{ $value }}"
                                            {{ request()->get('status') == $value ? 'selected' : '' }}>{{ $label }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-2 d-flex align-items-end">
                                <button type="submit" class="btn btn-primary w-100">Filter</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-12">
            <div class="card">
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-striped align-middle">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>No STTB</th>
                                    <th>No BP</th>
                                    <th>No DN</th>
                                    <th>Client</th>
                                    <th>City</th>
                                    <th class="text-center">Status</th>
                                    <th>Mover PIC</th>
                                    <th>On Delivery</th>
                                    <th>Signed At</th>
                                    <th>Returned At</th>
                                    <th>Received by Client</th>
                                    <th>Scan</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($reports as $index => $item)
                                    <tr>
                                        <td>{{ $reports->firstItem() + $index }}</td>
                                        <td>{{ $item->no_sttb ?? '-' }}</td>
                                        <td>{{ $item->no_bp ?? '-' }}</td>
                                        <td>
                                            {{ $item->no_dn ?? '-' }}
                                            @foreach ($item->files->pluck('no_dn')->filter()->unique()->diff([$item->no_dn]) as $extraDn)
                                                <div>{{ $extraDn }}</div>
                                            @endforeach
                                        </td>
                                        <td>{{ $item->customer->name ?? '-' }}</td>
                                        <td>{{ $item->city ?? '-' }}</td>
                                        <td class="text-center">
                                            @php
                                                $badge = match ($item->status) {
                                                    'released' => 'bg-secondary',
                                                    'handed_to_movers' => 'bg-warning',
                                                    'on_delivery' => 'bg-primary',
                                                    'signed' => 'bg-info',
                                                    'returned' => 'bg-success',
                                                    'received_by_client' => 'bg-success',
                                                    default => 'bg-secondary',
                                                };
                                            @endphp
                                            <span
                                                class="badge {{ $badge }}">{{ \App\Models\DnReport::STATUS_LABELS[$item->status] ?? $item->status }}</span>
                                        </td>
                                        <td>{{ $item->handed_to_movers_pic ?? '-' }}</td>
                                        <td>
                                            {{ $item->on_delivery_at?->format('d M Y H:i') ?? '-' }}
                                            @if ($item->on_delivery_pic)
                                                <div class="small text-muted">PIC: {{ $item->on_delivery_pic }}</div>
                                            @endif
                                        </td>
                                        <td>
                                            {{ $item->signed_at?->format('d M Y H:i') ?? '-' }}
                                            @if ($item->signed_pic)
                                                <div class="small text-muted">Signed By: {{ $item->signed_pic }}</div>
                                            @endif
                                        </td>
                                        <td>{{ $item->returned_at?->format('d M Y H:i') ?? '-' }}</td>
                                        <td>
                                            @if ($item->status === 'received_by_client')
                                                <span class="badge bg-success-subtle text-success">Received by client</span>
                                                <div class="small text-muted">
                                                    {{ $item->received_by_client_at?->format('d M Y H:i') ?? '-' }}</div>
                                                @if ($item->received_by_client_pic)
                                                    <div class="small text-muted">PIC: {{ $item->received_by_client_pic }}</div>
                                                @endif
                                            @elseif ($item->status === 'returned')
                                                <span class="badge bg-success-subtle text-success">Returned to Jakarta</span>
                                                @if ($item->received_by_name)
                                                    <div class="small text-muted">PIC: {{ $item->received_by_name }}</div>
                                                @endif
                                            @else
                                                -
                                            @endif
                                        </td>
                                        <td>
                                            @if ($item->files->isNotEmpty())
                                                <a class="btn btn-outline-secondary btn-sm"
                                                    href="{{ route('inventory.dn-report.detail', ['id' => $item->id]) }}"
                                                    title="Lihat / download scan">
                                                    <i class="mdi mdi-download"></i> {{ $item->files->count() }}
                                                </a>
                                            @else
                                                -
                                            @endif
                                        </td>
                                        <td>
                                            <div class="d-flex gap-1">
                                                <a class="btn btn-secondary btn-sm"
                                                    href="{{ route('inventory.dn-report.detail', ['id' => $item->id]) }}"
                                                    title="Detail">
                                                    <i class="mdi mdi-eye"></i> Detail
                                                </a>
                                                <a class="btn btn-warning btn-sm"
                                                    href="{{ route('inventory.dn-report.edit', ['id' => $item->id]) }}"
                                                    title="Edit">
                                                    <i class="mdi mdi-pencil"></i>
                                                </a>
                                                <a class="btn btn-danger btn-sm"
                                                    onclick="deleteReport({{ $item->id }})" title="Delete">
                                                    <i class="mdi mdi-delete"></i>
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="14" class="text-center py-4">
                                            <div class="text-muted">
                                                <i class="mdi mdi-file-document-outline fs-3 d-block mb-2"></i>
                                                No DN report data
                                            </div>
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div class="mt-3">
                        {{ $reports->appends(request()->query())->links() }}
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('js')
    <script>
        $(document).ajaxError(function(event, xhr) {
            if (xhr.status === 419) {
                Swal.fire({
                    title: 'Sesi Habis',
                    text: 'Token keamanan kadaluarsa. Halaman akan di-refresh.',
                    icon: 'warning',
                    confirmButtonText: 'OK'
                }).then(() => location.reload());
            }
        });

        $(document).ready(function() {
            $('.select2Client').select2({
                placeholder: '-- Select Client --',
                allowClear: true,
                width: '100%'
            });
        });

        function deleteReport(id) {
            Swal.fire({
                title: 'Delete this DN Report?',
                text: 'The uploaded scan will also be deleted.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Yes, Delete it!',
                cancelButtonText: 'No'
            }).then((result) => {
                if (!result.value) return;
                $.ajax({
                    url: '{{ route('inventory.dn-report.destroy') }}',
                    method: 'DELETE',
                    data: {
                        _token: $('meta[name="csrf-token"]').attr('content'),
                        id
                    },
                    success: (res) => {
                        if (res?.status) {
                            Swal.fire({ title: 'Success', text: res.message, icon: 'success' })
                                .then(() => location.reload());
                        } else {
                            Swal.fire({ title: 'Error', text: res.message, icon: 'error' });
                        }
                    },
                    error: () => Swal.fire({ title: 'Error', text: 'Request failed', icon: 'error' })
                });
            });
        }
    </script>
@endsection
