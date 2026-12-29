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

        @php
            $isFiltered = collect(request()->only('no_sttb', 'no_bp', 'no_dn', 'client', 'status'))->filter()->isNotEmpty();
            $stageColumns = [
                'handed_to_movers' => 'To Movers',
                'on_delivery' => 'On Delivery',
                'signed' => 'Signed',
                'returned' => 'Returned',
                'received_by_client' => 'Received',
            ];
        @endphp
        <div class="col-12">
            <div class="card">
                <div class="card-header">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <h4 class="card-title mb-0">DN List
                            <span class="text-muted fw-normal fs-13 ms-1">{{ number_format($reports->total()) }} data</span>
                        </h4>
                        <div class="d-flex gap-2">
                            <a href="{{ route('inventory.dn-report.download-excel', request()->query()) }}"
                                class="btn btn-soft-success btn-sm" title="Download Excel">
                                <i class="mdi mdi-file-excel"></i> Excel
                            </a>
                            <a href="{{ route('inventory.dn-report.download-pdf', request()->query()) }}"
                                class="btn btn-soft-danger btn-sm" title="Download PDF">
                                <i class="mdi mdi-file-pdf-box"></i> PDF
                            </a>
                            <a href="{{ route('inventory.dn-report.create') }}" class="btn btn-primary btn-sm">
                                <i class="mdi mdi-plus"></i> Create DN Report
                            </a>
                        </div>
                    </div>
                </div>
                <div class="card-body border-bottom">
                    <form action="{{ url()->current() }}" method="GET">
                        <div class="row g-2 align-items-end">
                            @foreach (['no_dn' => 'No DN', 'no_sttb' => 'No STTB', 'no_bp' => 'No BP'] as $field => $label)
                                <div class="col-6 col-md-4 col-xl-2">
                                    <label class="form-label" for="filter_{{ $field }}">{{ $label }}</label>
                                    <input type="text" class="form-control" id="filter_{{ $field }}"
                                        name="{{ $field }}" value="{{ request()->get($field) }}" placeholder="Search...">
                                </div>
                            @endforeach
                            <div class="col-6 col-md-4 col-xl-2">
                                <label class="form-label" for="filter_client">Client</label>
                                <select class="form-control select2Client" id="filter_client" name="client">
                                    <option value="">-- Select Client --</option>
                                    @foreach ($customer as $item)
                                        <option value="{{ $item->id }}"
                                            {{ $item->id == request()->get('client') ? 'selected' : '' }}>
                                            {{ $item->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-6 col-md-4 col-xl-2">
                                <label class="form-label" for="filter_status">Status</label>
                                <select class="form-select" id="filter_status" name="status">
                                    <option value="">All Status</option>
                                    @foreach (['completed' => 'Completed', 'incomplete' => 'Incomplete'] as $value => $label)
                                        <option value="{{ $value }}" {{ $activeStatus == $value ? 'selected' : '' }}>
                                            {{ $label }}</option>
                                    @endforeach
                                    <optgroup label="By stage">
                                        @foreach (\App\Models\DnReport::STATUS_LABELS as $value => $label)
                                            <option value="{{ $value }}" {{ $activeStatus == $value ? 'selected' : '' }}>
                                                {{ $label }}</option>
                                        @endforeach
                                    </optgroup>
                                </select>
                            </div>
                            <div class="col-6 col-md-4 col-xl-2 d-flex gap-2">
                                <button type="submit" class="btn btn-primary flex-grow-1">Filter</button>
                                @if ($isFiltered)
                                    <a href="{{ route('inventory.dn-report') }}" class="btn btn-light">Reset</a>
                                @endif
                            </div>
                        </div>
                    </form>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-hover align-top mb-0">
                            <thead class="table-light text-nowrap">
                                <tr>
                                    <th>#</th>
                                    <th>Document</th>
                                    <th>Client</th>
                                    <th>Status</th>
                                    @foreach ($stageColumns as $label)
                                        <th>{{ $label }}</th>
                                    @endforeach
                                    <th class="text-end position-sticky end-0">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($reports as $index => $item)
                                    <tr>
                                        <td class="text-muted">{{ $reports->firstItem() + $index }}</td>
                                        <td class="text-nowrap">
                                            <a href="{{ route('inventory.dn-report.detail', ['id' => $item->id]) }}"
                                                class="fw-semibold">{{ $item->no_dn ?: '(No DN)' }}</a>
                                            @foreach ($item->files->pluck('no_dn')->filter()->unique()->diff([$item->no_dn]) as $extraDn)
                                                <div class="fw-semibold">{{ $extraDn }}</div>
                                            @endforeach
                                            @if ($item->no_sttb)
                                                <div class="small text-muted">STTB: {{ $item->no_sttb }}</div>
                                            @endif
                                            @if ($item->no_bp)
                                                <div class="small text-muted">BP: {{ $item->no_bp }}</div>
                                            @endif
                                        </td>
                                        <td style="min-width: 110px;">
                                            {{ $item->customer->name ?? '-' }}
                                            @if ($item->city)
                                                <div class="small text-muted">{{ $item->city }}</div>
                                            @endif
                                        </td>
                                        <td class="text-nowrap">
                                            <span
                                                class="badge {{ \App\Models\DnReport::STATUS_BADGES[$item->status] ?? 'bg-secondary' }}">{{ \App\Models\DnReport::STATUS_LABELS[$item->status] ?? $item->status }}</span>
                                            @if ($item->files->isNotEmpty())
                                                <div class="small mt-1">
                                                    <a href="{{ route('inventory.dn-report.detail', ['id' => $item->id]) }}"
                                                        class="text-muted" title="View / download scan">
                                                        <i class="mdi mdi-paperclip"></i> {{ $item->files->count() }} scan
                                                    </a>
                                                </div>
                                            @endif
                                        </td>
                                        @foreach ($stageColumns as $stage => $label)
                                            @php
                                                $at = $item->{$stage . '_at'};
                                                $pic = $item->{\App\Models\DnReport::PIC_FIELDS[$stage]};
                                            @endphp
                                            <td>
                                                @if ($at)
                                                    <div class="text-nowrap" title="{{ $at->format('d M Y H:i') }}">
                                                        {{ $at->format('d M Y') }}</div>
                                                    <div class="small text-muted">{{ $at->format('H:i') }}</div>
                                                @elseif (!$pic)
                                                    <span class="text-muted">-</span>
                                                @endif
                                                @if ($pic)
                                                    <div class="small text-muted">{{ $pic }}</div>
                                                @endif
                                            </td>
                                        @endforeach
                                        <td class="position-sticky end-0" style="background-color: var(--vz-card-bg, #fff);">
                                            <div class="d-flex gap-1 justify-content-end">
                                                <a class="btn btn-soft-primary btn-sm"
                                                    href="{{ route('inventory.dn-report.detail', ['id' => $item->id]) }}"
                                                    title="Detail" aria-label="Detail">
                                                    <i class="mdi mdi-eye"></i>
                                                </a>
                                                <a class="btn btn-soft-secondary btn-sm"
                                                    href="{{ route('inventory.dn-report.edit', ['id' => $item->id]) }}"
                                                    title="Edit" aria-label="Edit">
                                                    <i class="mdi mdi-pencil"></i>
                                                </a>
                                                <button type="button" class="btn btn-soft-danger btn-sm"
                                                    onclick="deleteReport({{ $item->id }})" title="Delete"
                                                    aria-label="Delete">
                                                    <i class="mdi mdi-delete"></i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="10" class="text-center text-muted py-5">
                                            <i class="mdi mdi-file-document-outline fs-1 d-block"></i>
                                            {{ $isFiltered ? 'No DN report matches this filter' : 'No DN report data' }}
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if ($reports->hasPages())
                        <div class="mt-3">
                            {{ $reports->appends(request()->query())->links('pagination::bootstrap-5') }}
                        </div>
                    @endif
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
