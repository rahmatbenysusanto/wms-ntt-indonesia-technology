@extends('layout.index')
@section('title', 'DN Report')

@section('content')
    @php
        $next = $report->nextStatus();
        $stages = [
            'released' => ['at' => $report->released_at, 'by' => $report->releasedBy],
            'handed_to_movers' => ['at' => $report->handed_to_movers_at, 'by' => $report->handedToMoversBy],
            'signed' => ['at' => $report->signed_at, 'by' => $report->signedBy],
            'returned' => ['at' => $report->returned_at, 'by' => $report->returnedBy],
        ];
    @endphp

    <div class="row">
        <div class="col-12">
            <div class="page-title-box d-sm-flex align-items-center justify-content-between">
                <h4 class="mb-sm-0">Detail DN Report</h4>
                <div class="page-title-right">
                    <ol class="breadcrumb m-0">
                        <li class="breadcrumb-item"><a href="{{ route('inventory.dn-report') }}">DN Report</a></li>
                        <li class="breadcrumb-item active">Detail</li>
                    </ol>
                </div>
            </div>
        </div>

        {{-- Header Info --}}
        <div class="col-12">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h4 class="card-title mb-0">Info DN</h4>
                    <span
                        class="badge fs-6 {{ match ($report->status) {
                            'released' => 'bg-secondary',
                            'handed_to_movers' => 'bg-warning',
                            'signed' => 'bg-info',
                            'returned' => 'bg-success',
                            default => 'bg-secondary',
                        } }}">{{ \App\Models\DnReport::STATUS_LABELS[$report->status] ?? $report->status }}</span>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-3 mb-2">
                            <label class="text-muted d-block">No STTB</label>
                            <strong>{{ $report->no_sttb ?? '-' }}</strong>
                        </div>
                        <div class="col-md-3 mb-2">
                            <label class="text-muted d-block">No BP</label>
                            <strong>{{ $report->no_bp ?? '-' }}</strong>
                        </div>
                        <div class="col-md-3 mb-2">
                            <label class="text-muted d-block">No DN</label>
                            <strong>{{ $report->no_dn ?? '-' }}</strong>
                        </div>
                        <div class="col-md-3 mb-2">
                            <label class="text-muted d-block">Client</label>
                            <strong>{{ $report->customer->name ?? '-' }}</strong>
                        </div>
                        <div class="col-md-3 mb-2">
                            <label class="text-muted d-block">City</label>
                            <strong>{{ $report->city ?? '-' }}</strong>
                        </div>
                        <div class="col-md-3 mb-2">
                            <label class="text-muted d-block">Created By</label>
                            <strong>{{ $report->createdBy->name ?? '-' }}</strong>
                        </div>
                        <div class="col-md-3 mb-2">
                            <label class="text-muted d-block">Created At</label>
                            <strong>{{ $report->created_at->format('d M Y H:i') }}</strong>
                        </div>
                        <div class="col-md-3 mb-2">
                            <label class="text-muted d-block">Updated By</label>
                            <strong>{{ $report->updatedBy->name ?? '-' }}</strong>
                        </div>
                        <div class="col-12 mb-2">
                            <label class="text-muted d-block">Note</label>
                            <strong>{{ $report->note ?? '-' }}</strong>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Timeline --}}
        <div class="col-md-7">
            <div class="card">
                <div class="card-header">
                    <h4 class="card-title mb-0">DN Flow</h4>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Stage</th>
                                    <th>Date</th>
                                    <th>By</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach (\App\Models\DnReport::STATUS_LABELS as $key => $label)
                                    <tr class="{{ $stages[$key]['at'] ? '' : 'text-muted' }}">
                                        <td>
                                            <i
                                                class="mdi {{ $stages[$key]['at'] ? 'mdi-check-circle text-success' : 'mdi-circle-outline' }}"></i>
                                            {{ $label }}
                                        </td>
                                        <td>{{ $stages[$key]['at']?->format('d M Y H:i') ?? '-' }}</td>
                                        <td>
                                            {{ $stages[$key]['by']->name ?? '-' }}
                                            @if ($key === 'handed_to_movers' && $report->handed_to_movers_pic)
                                                <div class="small text-muted">PIC: {{ $report->handed_to_movers_pic }}</div>
                                            @endif
                                            @if ($key === 'returned' && $report->received_by_name)
                                                <div class="small text-muted">Received by: {{ $report->received_by_name }}</div>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if ($next)
                        <div class="mt-3">
                            <button class="btn btn-success" onclick="advanceStatus('{{ $next }}')">
                                <i class="mdi mdi-arrow-right-circle"></i>
                                Advance to {{ \App\Models\DnReport::STATUS_LABELS[$next] }}
                            </button>
                            <div class="form-text">You can edit the date/time in the confirmation dialog if you forgot or updated late.</div>
                            @if ($next === 'signed' && !$report->scan_file)
                                <span class="text-muted ms-2 small">Scan belum diupload — boleh lanjut, upload kapan saja.</span>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </div>

        {{-- Scan --}}
        <div class="col-md-5">
            <div class="card">
                <div class="card-header">
                    <h4 class="card-title mb-0">Signed DN Scan</h4>
                </div>
                <div class="card-body">
                    @if ($report->scan_file)
                        <div class="mb-3">
                            <a href="{{ route('inventory.dn-report.download-scan', ['id' => $report->id]) }}"
                                class="btn btn-outline-primary btn-sm">
                                <i class="mdi mdi-download"></i> Download Scan
                            </a>
                        </div>
                    @endif

                    <form id="scanForm" action="{{ route('inventory.dn-report.upload-scan') }}" method="POST"
                        enctype="multipart/form-data">
                        @csrf
                        <input type="hidden" name="id" value="{{ $report->id }}">
                        <div class="mb-3">
                            <label class="form-label">Upload Scan (PDF/JPG/PNG, max 5MB)</label>
                            <input type="file" class="form-control" name="file" accept=".pdf,.jpg,.jpeg,.png"
                                required>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm">
                            <i class="mdi mdi-upload"></i> Upload
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-12">
            <a href="{{ route('inventory.dn-report') }}" class="btn btn-light">
                <i class="mdi mdi-arrow-left"></i> Kembali
            </a>
        </div>
    </div>
@endsection

@section('js')
    <script>
        function advanceStatus(status) {
            const now = new Date();
            const localNow = new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
            const picLabel = status === 'handed_to_movers'
                ? 'PIC yang menyerahkan ke mover'
                : (status === 'returned' ? 'Nama PIC / client yang menerima DN' : 'PIC (opsional)');

            Swal.fire({
                title: 'Advance status?',
                html: `
                    <input type="datetime-local" id="swalAt" class="form-control mb-2" value="${localNow}">
                    <input type="text" id="swalPic" class="form-control" placeholder="${picLabel}">
                `,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Yes',
                cancelButtonText: 'No',
                preConfirm: () => ({
                    at: document.getElementById('swalAt').value,
                    pic: document.getElementById('swalPic').value
                })
            }).then((result) => {
                if (!result.value) return;
                $.ajax({
                    url: '{{ route('inventory.dn-report.status') }}',
                    method: 'POST',
                    data: {
                        _token: $('meta[name="csrf-token"]').attr('content'),
                        id: '{{ $report->id }}',
                        status,
                        at: result.value.at,
                        pic: result.value.pic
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

        $('#scanForm').on('submit', function(e) {
            e.preventDefault();
            const $btn = $(this).find('button[type="submit"]');
            $btn.prop('disabled', true);

            $.ajax({
                url: this.action,
                method: 'POST',
                data: new FormData(this),
                processData: false,
                contentType: false,
                success: (res) => {
                    if (res?.status) {
                        Swal.fire({ title: 'Success', text: res.message, icon: 'success' })
                            .then(() => location.reload());
                    } else {
                        Swal.fire({ title: 'Error', text: res.message, icon: 'error' });
                        $btn.prop('disabled', false);
                    }
                },
                error: (xhr) => {
                    const msg = xhr.responseJSON?.message
                        || Object.values(xhr.responseJSON?.errors || {}).flat().join('\n')
                        || 'Request failed';
                    Swal.fire({ title: 'Error', text: msg, icon: 'error' });
                    $btn.prop('disabled', false);
                }
            });
        });
    </script>
@endsection
