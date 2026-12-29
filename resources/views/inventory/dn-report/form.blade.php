@extends('layout.index')
@section('title', 'DN Report')

@section('content')
    @php
        $isEdit = isset($report) && $report;
    @endphp

    <div class="row">
        <div class="col-12">
            <div class="page-title-box d-sm-flex align-items-center justify-content-between">
                <h4 class="mb-sm-0">{{ $isEdit ? 'Edit' : 'Create' }} DN Report</h4>
                <div class="page-title-right">
                    <ol class="breadcrumb m-0">
                        <li class="breadcrumb-item"><a href="{{ route('inventory.dn-report') }}">DN Report</a></li>
                        <li class="breadcrumb-item active">{{ $isEdit ? 'Edit' : 'Create' }}</li>
                    </ol>
                </div>
            </div>
        </div>

        <div class="col-12">
            <div class="card">
                <div class="card-header">
                    <h4 class="card-title mb-0">DN Information</h4>
                </div>
                <div class="card-body">
                    <form id="dnForm" action="{{ $isEdit ? route('inventory.dn-report.update') : route('inventory.dn-report.store') }}"
                        method="POST">
                        @csrf
                        @if ($isEdit)
                            <input type="hidden" name="id" value="{{ $report->id }}">
                        @endif

                        <div class="row g-3">
                            <div class="col-12">
                                <h6 class="mb-0">Document Number</h6>
                                <small class="text-muted">Fill in at least one number.</small>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">No STTB</label>
                                <input type="text" class="form-control" name="no_sttb"
                                    value="{{ old('no_sttb', $report->no_sttb ?? '') }}"
                                    placeholder="Optional">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">No BP</label>
                                <input type="text" class="form-control" name="no_bp"
                                    value="{{ old('no_bp', $report->no_bp ?? '') }}"
                                    placeholder="Optional">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">No DN</label>
                                <input type="text" class="form-control" name="no_dn"
                                    value="{{ old('no_dn', $report->no_dn ?? '') }}"
                                    placeholder="Optional">
                            </div>
                            <div class="col-12 border-top pt-3">
                                <h6 class="mb-0">Destination</h6>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Client</label>
                                <select class="form-control select2Client" name="customer_id" id="customerId">
                                    <option value="">-- Select Client --</option>
                                    @foreach ($customer as $item)
                                        <option value="{{ $item->id }}" data-kota="{{ $item->kota }}"
                                            {{ old('customer_id', $report->customer_id ?? '') == $item->id ? 'selected' : '' }}>
                                            {{ $item->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">City</label>
                                <input type="text" class="form-control" name="city" id="city"
                                    value="{{ old('city', $report->city ?? '') }}" placeholder="Destination city">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Released At</label>
                                <input type="datetime-local" class="form-control" name="released_at"
                                    value="{{ old('released_at', $report?->released_at?->format('Y-m-d\TH:i')) }}">
                                @unless ($isEdit)
                                    <small class="text-muted">Leave empty to use the current time.</small>
                                @endunless
                            </div>
                            @if ($isEdit)
                                <div class="col-12 border-top pt-3">
                                    <h6 class="mb-0">PIC per Stage</h6>
                                </div>
                                @foreach ([
                                    'handed_to_movers_pic' => 'Mover PIC',
                                    'on_delivery_pic' => 'Delivery PIC / Driver',
                                    'signed_pic' => 'Signed By - Customer',
                                    'received_by_name' => 'Received By - Returned to Jakarta',
                                    'received_by_client_pic' => 'Received by Client PIC',
                                ] as $field => $label)
                                    <div class="col-md-4">
                                        <label class="form-label">{{ $label }}</label>
                                        <input type="text" class="form-control" name="{{ $field }}"
                                            value="{{ old($field, $report->$field) }}">
                                    </div>
                                @endforeach
                            @endif
                            <div class="col-12 border-top pt-3">
                                <label class="form-label">Note</label>
                                <textarea class="form-control" name="note" rows="3">{{ old('note', $report->note ?? '') }}</textarea>
                            </div>
                            <div class="col-12 d-flex gap-2">
                                <button type="submit" class="btn btn-primary">
                                    <i class="mdi mdi-content-save"></i> Save
                                </button>
                                <a href="{{ route('inventory.dn-report') }}" class="btn btn-light">Cancel</a>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('js')
    <script>
        $(document).ready(function() {
            $('.select2Client').select2({
                placeholder: '-- Select Client --',
                allowClear: true,
                width: '100%'
            });
        });

        $('#customerId').on('change', function() {
            $('#city').val($(this).find(':selected').data('kota') || '');
        });

        $('#dnForm').on('submit', function(e) {
            e.preventDefault();
            const $btn = $(this).find('button[type="submit"]');
            $btn.prop('disabled', true);

            $.ajax({
                url: this.action,
                method: 'POST',
                data: $(this).serialize(),
                success: (res) => {
                    if (res?.status) {
                        Swal.fire({ title: 'Success', text: res.message, icon: 'success' })
                            .then(() => location.href = '{{ route('inventory.dn-report') }}');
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
