@extends('layout.index')
@section('title', 'Purchase Order')

@section('content')
    <div class="row">
        <div class="col-12">
            <div class="page-title-box d-sm-flex align-items-center justify-content-between">
                <h4 class="mb-sm-0">Upload PO</h4>
                <div class="page-title-right">
                    <ol class="breadcrumb m-0">
                        <li class="breadcrumb-item"><a href="javascript: void(0);">Inbound</a></li>
                        <li class="breadcrumb-item">Purchase Order</li>
                        <li class="breadcrumb-item active">Upload</li>
                    </ol>
                </div>
            </div>
        </div>

        <div class="col-lg-12">
            <div class="card">
                <div class="card-header">
                    <h4 class="card-title mb-0">Upload File</h4>
                </div>
                <div class="card-body">
                    <label class="form-label">Format file</label>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="border rounded p-3 d-flex gap-2 h-100 mb-0" role="button">
                                <input class="form-check-input flex-shrink-0" type="radio" name="uploadFormat" value="sap" checked>
                                <span>
                                    <span class="fw-semibold d-block">Format Lama (SAP lengkap)</span>
                                    <span class="small text-muted">Ada kolom Pur. Doc., PO Itm Qty, Vendor name, dan Customer name.</span>
                                </span>
                            </label>
                        </div>
                        <div class="col-md-6">
                            <label class="border rounded p-3 d-flex gap-2 h-100 mb-0" role="button">
                                <input class="form-check-input flex-shrink-0" type="radio" name="uploadFormat" value="gr">
                                <span>
                                    <span class="fw-semibold d-block">Format Baru (GR/IR)</span>
                                    <span class="small text-muted">Ada kolom Purchasing Document, Mat Description, dan GR Itm Qty. Qty memakai GR Itm Qty; baris GR 0 tidak di-import.</span>
                                </span>
                            </label>
                        </div>
                    </div>
                    <div class="mb-3">
                        <input type="file" class="form-control" id="excelFile">
                    </div>
                    <div class="d-flex justify-content-end">
                        <a class="btn btn-info" id="uploadBtn">Upload File</a>
                    </div>
                </div>
            </div>
        </div>

        {{-- Khusus format baru: customer & vendor tidak ada di file --}}
        <div class="col-12 d-none" id="grPartyCard">
            <div class="card">
                <div class="card-header">
                    <h4 class="card-title mb-0">Customer &amp; Vendor per PO</h4>
                </div>
                <div class="card-body">
                    <p class="text-muted">Pilih dari daftar, atau ketik nama baru lalu Enter. PO yang sudah ada di WMS terisi otomatis.</p>
                    <div class="row g-2 align-items-end mb-3">
                        <div class="col-md-4">
                            <label class="form-label" for="grAllCustomer">Customer untuk semua PO</label>
                            <select class="form-control" id="grAllCustomer"></select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="grAllVendor">Vendor untuk semua PO</label>
                            <select class="form-control" id="grAllVendor"></select>
                        </div>
                        <div class="col-md-4">
                            <button type="button" class="btn btn-light" id="grApplyAll">Terapkan ke semua</button>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Purc Doc</th>
                                    <th class="text-end">Item</th>
                                    <th class="text-end">Qty GR</th>
                                    <th style="min-width: 240px;">Customer</th>
                                    <th style="min-width: 240px;">Vendor</th>
                                </tr>
                            </thead>
                            <tbody id="grPartyBody"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12">
            <div class="card">
                <div class="card-header">
                    <div class="d-flex justify-content-between align-items-center">
                        <h4 class="card-title mb-0">List Data Upload</h4>
                        <a class="btn btn-primary" onclick="processImport()">Import Purchase Order</a>
                    </div>
                </div>
                <div class="card-body">
                    <div class="alert alert-info d-none" id="grSummary"></div>
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead id="theadGr" class="d-none">
                                <tr>
                                    <th>#</th>
                                    <th>Purc Doc</th>
                                    <th>Sales Doc</th>
                                    <th>Item</th>
                                    <th>Material</th>
                                    <th>Mat Description</th>
                                    <th class="text-end">GR Itm Qty</th>
                                    <th>Keterangan</th>
                                </tr>
                            </thead>
                            <thead id="theadSap">
                                <tr>
                                    <th>#</th>
                                    <th>Purc Doc</th>
                                    <th>Sales Doc</th>
                                    <th>Item</th>
                                    <th>Material</th>
                                    <th>PO Item Desc</th>
                                    <th>Prod Hierarchy Desc</th>
                                    <th>Acc Ass Cat</th>
                                    <th>Vendor name</th>
                                    <th>Customer name</th>
                                    <th>Stor Loc</th>
                                    <th>SLoc Desc</th>
                                    <th>Valuation</th>
                                    <th>PO Itm Qty</th>
                                    <th>Net Order Price</th>
                                    <th>Currency</th>
                                </tr>
                            </thead>
                            <tbody id="dataUploadFile">

                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('js')
    {{-- Pastikan Swal ada --}}
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js"></script>

    {{-- Penting: JANGAN pakai defer, biar XLSX siap sebelum dipakai --}}
    <script src="{{ asset('assets/js/xlsx.full.min.js') }}"></script>

    {{-- Pembersih baris kosong file SAP (harus dimuat setelah xlsx, sebelum dipakai) --}}
    <script src="{{ asset('assets/js/excel-trim.js') }}"></script>

    <script>
        /* ================= Storage helper (Memory instead of sessionStorage) ================= */
        // SessionStorage memiliki limit (5-10MB). Untuk file besar, gunakan variabel global.
        window.GLOBAL_UPLOAD_DATA = [];

        const DATA_STORE = {
            set(val) {
                window.GLOBAL_UPLOAD_DATA = val;
            },
            get() {
                return window.GLOBAL_UPLOAD_DATA;
            },
            clear() {
                window.GLOBAL_UPLOAD_DATA = [];
            }
        };
        DATA_STORE.clear(); // clear di awal

        /* ================= Modal helpers ================= */
        function showBusyModal(msg = 'Membaca & menyiapkan file…') {
            if (window.Swal && Swal.isVisible()) {
                // kalau sudah ada swal terbuka, update saja
                Swal.update({
                    title: msg,
                    html: `
                        <div class="d-flex align-items-center gap-2">
                          <div class="spinner-border" role="status" aria-hidden="true"></div>
                          <span class="small text-muted">Mohon tunggu…</span>
                        </div>
                    `,
                    showConfirmButton: false
                });
                return;
            }
            Swal.fire({
                title: msg,
                html: `
                    <div class="d-flex align-items-center gap-2">
                      <div class="spinner-border" role="status" aria-hidden="true"></div>
                      <span class="small text-muted">Mohon tunggu…</span>
                    </div>
                `,
                allowOutsideClick: false,
                allowEscapeKey: false,
                showConfirmButton: false
            });
        }

        function showProgressModal(title) {
            if (window.Swal && Swal.isVisible()) {
                Swal.update({
                    title,
                    html: `
                        <div id="parseText" class="text-start small mb-2">Starting…</div>
                        <div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" style="height:12px">
                          <div id="parseBar" class="progress-bar progress-bar-striped progress-bar-animated" style="width:0%"></div>
                        </div>
                    `,
                    showConfirmButton: false
                });
            } else {
                Swal.fire({
                    title,
                    html: `
                        <div id="parseText" class="text-start small mb-2">Starting…</div>
                        <div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" style="height:12px">
                          <div id="parseBar" class="progress-bar progress-bar-striped progress-bar-animated" style="width:0%"></div>
                        </div>
                    `,
                    allowOutsideClick: false,
                    allowEscapeKey: false,
                    showConfirmButton: false,
                    didOpen: () => Swal.showLoading(),
                });
            }
        }

        function upgradeToProgressModal(title, total) {
            showProgressModal(title); // pastikan struktur bar ada
            const txt = document.getElementById('parseText');
            if (txt) txt.textContent = `Processed 0/${total} rows (0%)`;
        }

        function updateProgressModal(done, total) {
            const pct = total ? Math.floor((done / total) * 100) : 0;
            const bar = document.getElementById('parseBar');
            const txt = document.getElementById('parseText');
            if (bar) {
                bar.style.width = pct + '%';
                bar.setAttribute('aria-valuenow', pct);
                bar.textContent = pct + '%';
            }
            if (txt) txt.textContent = `Processed ${done}/${total} rows (${pct}%)`;
        }

        function closeProgressModal() {
            if (window.Swal && Swal.isVisible()) Swal.close();
        }
        const nextFrame = () => new Promise(r => requestAnimationFrame(r)); // repaint-friendly

        /* ================= Konfigurasi preview (0 = tampilkan semua) ================= */
        const PREVIEW_LIMIT = 0;

        /* ================= Batas keamanan parsing & import ================= */
        const MAX_ROWS = 10000;         // baris maksimum yang diproses dari file Excel
        const BATCH_TIMEOUT_MS = 120000; // timeout per batch ke server (ms)

        /* ================= Table render ================= */
        function renderTable(rows) {
            const tbody = document.getElementById("dataUploadFile");
            const frag = document.createDocumentFragment();
            let n = 1;
            const limit = PREVIEW_LIMIT ? Math.min(PREVIEW_LIMIT, rows.length) : rows.length;
            for (let i = 0; i < limit; i++) {
                const r = rows[i];
                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td>${n++}</td>
                    <td>${r.purc_doc ?? ''}</td>
                    <td>${r.sales_doc ?? ''}</td>
                    <td>${r.item ?? ''}</td>
                    <td>${r.material ?? ''}</td>
                    <td>${r.po_item_desc ?? ''}</td>
                    <td>${r.prod_hierarchy_desc ?? ''}</td>
                    <td>${r.acc_ass_cat ?? ''}</td>
                    <td>${r.vendor_name ?? ''}</td>
                    <td>${r.customer_name ?? ''}</td>
                    <td>${r.stor_loc ?? ''}</td>
                    <td>${r.sloc_desc ?? ''}</td>
                    <td>${r.valuation ?? ''}</td>
                    <td>${r.po_item_qty ?? ''}</td>
                    @if (!shouldHidePrices())
                    <td>${r.net_order_price ?? ''}</td>
                    @endif
                    <td>${r.currency ?? ''}</td>`;
                frag.appendChild(tr);
            }
            tbody.innerHTML = '';
            tbody.appendChild(frag);
        }

        /* ================= Utils ================= */
        function toNumber(val) {
            if (val == null) return 0;
            if (typeof val === 'number') return val;
            if (typeof val === 'string') {
                const n = parseFloat(val.replace(/\./g, '').replace(/,/g, '.'));
                return isNaN(n) ? 0 : n;
            }
            return 0;
        }

        function excelDateToISO(v) {
            if (typeof v === 'number') {
                const d = new Date((Math.floor(v - 25569) * 86400) * 1000);
                return d.toISOString().split('T')[0];
            }
            if (typeof v === 'string' && v.trim() !== '') {
                const d = new Date(v);
                if (!isNaN(d)) return d.toISOString().split('T')[0];
                const m = v.match(/^(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})$/);
                if (m) {
                    const dd = new Date(+m[3], +m[2] - 1, +m[1]);
                    if (!isNaN(dd)) return dd.toISOString().split('T')[0];
                }
            }
            return '';
        }

        /* Aman untuk disisipkan ke Swal html — jangan pernah render data user tanpa ini */
        function escapeHtml(s) {
            return String(s ?? '').replace(/[&<>"']/g, (ch) => ({
                '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
            })[ch]);
        }

        function colToNum(a) { let n = 0; for (const ch of a) n = n * 26 + (ch.charCodeAt(0) - 64); return n; }
        function numToCol(n) { let s = ''; while (n > 0) { n--; s = String.fromCharCode(65 + (n % 26)) + s; n = Math.floor(n / 26); } return s; }

        /* Potong ws['!ref'] ke batas sel yang benar-benar berisi data (scan key sel, instan) */
        function trimSheetRef(ws) {
            let maxR = 0, maxC = 0;
            for (const k of Object.keys(ws)) {
                if (k[0] === '!') continue; // skip '!ref', '!cols', '!merges', dll.
                const m = k.match(/^([A-Z]+)(\d+)$/);
                if (!m) continue;
                const c = colToNum(m[1]), r = +m[2];
                if (r > maxR) maxR = r;
                if (c > maxC) maxC = c;
            }
            if (maxR > 0 && maxC > 0) ws['!ref'] = 'A1:' + numToCol(maxC) + maxR;
            return ws;
        }

        function mapRowByIndex(row, idx) {
            const materialRaw = row[idx['Material']];
            return {
                purc_doc: row[idx['Pur. Doc.']],
                sales_doc: row[idx['Sales Doc']],
                item: row[idx['Item']],
                material: String(materialRaw ?? '').replace(/\./g, ''),
                po_item_desc: row[idx['PO Item Desc']],
                prod_hierarchy_desc: row[idx['Prod Hierarchy Desc']],
                acc_ass_cat: row[idx['Acc Ass Cat']],
                vendor_name: row[idx['Vendor name']],
                customer_name: row[idx['Customer name']],
                stor_loc: row[idx['Stor Loc']],
                sloc_desc: row[idx['SLoc Desc']],
                valuation: row[idx['Valuation']],
                po_item_qty: parseInt(toNumber(row[idx['PO Itm Qty']])) || 0,
                net_order_price: toNumber(row[idx['Net Price']]),
                currency: row[idx['Crcy']],
                date: excelDateToISO(row[idx['Created On']])
            };
        }

        /* ================= Format baru (GR/IR) ================= */
        const CUSTOMER_NAMES = @json($customers);
        const VENDOR_NAMES = @json($vendors);
        const GR_COLUMNS = {
            purc_doc: 'Purchasing Document',
            item: 'Item',
            material: 'Material',
            po_item_desc: 'Mat Description',
            sales_doc: 'Sales Doc',
            gr_qty: 'GR Itm Qty'
        };
        let grParties = []; // [{purc_doc, items, qty, existing, status}]

        const normHeader = (s) => String(s ?? '').trim().replace(/\s+/g, ' ').toLowerCase();
        const uploadFormat = () => document.querySelector('input[name="uploadFormat"]:checked').value;

        function resetUpload() {
            DATA_STORE.clear();
            grParties = [];
            const isGr = uploadFormat() === 'gr';
            document.getElementById('dataUploadFile').innerHTML = '';
            document.getElementById('grPartyBody').innerHTML = '';
            document.getElementById('grPartyCard').classList.add('d-none');
            document.getElementById('grSummary').classList.add('d-none');
            document.getElementById('theadGr').classList.toggle('d-none', !isGr);
            document.getElementById('theadSap').classList.toggle('d-none', isGr);
        }
        document.querySelectorAll('input[name="uploadFormat"]').forEach(el => el.addEventListener('change', resetUpload));

        function fillNameSelect(select, names, selected) {
            select.replaceChildren(new Option('', ''));
            const all = selected && !names.includes(selected) ? [selected, ...names] : names;
            all.forEach(name => select.add(new Option(name, name, false, name === selected)));
            $(select).select2({ placeholder: '-- Pilih / ketik nama --', allowClear: true, tags: true, width: '100%' });
        }

        async function postJson(url, payload) {
            const res = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify(payload)
            });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            return res.json();
        }

        async function handleGrFile(json) {
            const headers = Object.keys(json[0] || {});
            const H = {};
            for (const key in GR_COLUMNS) H[key] = headers.find(h => normHeader(h) === normHeader(GR_COLUMNS[key]));

            const missing = Object.keys(GR_COLUMNS).filter(key => !H[key]).map(key => GR_COLUMNS[key]);
            if (missing.length) {
                closeProgressModal();
                Swal.fire({
                    title: 'File bukan Format Baru (GR/IR)',
                    html: `<div class="text-start">Kolom tidak ditemukan: <b>${escapeHtml(missing.join(', '))}</b>.<br>
                           Jika ini file SAP lengkap, pilih <b>Format Lama</b> lalu upload lagi.</div>`,
                    icon: 'error'
                });
                return;
            }

            const text = (row, key) => String(row[H[key]] ?? '').trim();
            let skippedNoKey = 0;
            const rows = [];
            for (const row of json) {
                const data = {
                    purc_doc: text(row, 'purc_doc'),
                    sales_doc: text(row, 'sales_doc'),
                    item: text(row, 'item'),
                    material: text(row, 'material'),
                    po_item_desc: text(row, 'po_item_desc'),
                    gr_qty: Math.trunc(toNumber(row[H.gr_qty]))
                };
                if (!data.purc_doc || !data.item || !data.material) { skippedNoKey++; continue; }
                rows.push(data);
            }
            const importRows = rows.filter(r => r.gr_qty > 0);

            const byPo = new Map();
            importRows.forEach(r => {
                const po = byPo.get(r.purc_doc) || { purc_doc: r.purc_doc, items: 0, qty: 0 };
                po.items++;
                po.qty += r.gr_qty;
                byPo.set(r.purc_doc, po);
            });
            const parties = [...byPo.values()];

            if (parties.length) {
                const res = await postJson('{{ route('inbound.purchase-order-upload-gr-existing') }}', {
                    purc_docs: parties.map(p => p.purc_doc)
                });
                const existing = Object.fromEntries(res.data.map(po => [po.purc_doc, po]));
                parties.forEach(p => { p.existing = existing[p.purc_doc] || null; });
            }

            grParties = parties;
            DATA_STORE.set(importRows);
            renderGrTable(rows);
            renderGrParties();

            const held = rows.length - importRows.length;
            const summary = document.getElementById('grSummary');
            summary.textContent = `${importRows.length} baris dari ${parties.length} PO siap di-import. ${held} baris ditahan karena GR Itm Qty 0; upload lagi setelah GR terisi.`
                + (skippedNoKey ? ` ${skippedNoKey} baris dilewati karena nomor PO, item, atau material kosong.` : '');
            summary.classList.remove('d-none');
            closeProgressModal();
        }

        function renderGrTable(rows) {
            // Baris yang akan di-import ditampilkan lebih dulu
            const sorted = [...rows.filter(r => r.gr_qty > 0), ...rows.filter(r => r.gr_qty <= 0)];
            document.getElementById('dataUploadFile').innerHTML = sorted.map((r, i) => `
                <tr class="${r.gr_qty > 0 ? '' : 'text-muted'}">
                    <td>${i + 1}</td>
                    <td>${escapeHtml(r.purc_doc)}</td>
                    <td>${escapeHtml(r.sales_doc)}</td>
                    <td>${escapeHtml(r.item)}</td>
                    <td>${escapeHtml(r.material)}</td>
                    <td>${escapeHtml(r.po_item_desc)}</td>
                    <td class="text-end">${r.gr_qty}</td>
                    <td>${r.gr_qty > 0
                        ? '<span class="badge bg-success-subtle text-success">Di-import</span>'
                        : '<span class="badge bg-light text-muted">Ditahan - GR 0</span>'}</td>
                </tr>`).join('');
        }

        function renderGrParties() {
            const body = document.getElementById('grPartyBody');
            body.innerHTML = grParties.map((p, i) => `
                <tr>
                    <td class="fw-semibold">${escapeHtml(p.purc_doc)}
                        ${p.existing ? `<div class="small fw-normal ${p.existing.status === 'cancel' ? 'text-danger' : 'text-muted'}">${p.existing.status === 'cancel' ? 'PO sudah di-cancel, akan dilewati' : 'Sudah ada di WMS'}</div>` : ''}</td>
                    <td class="text-end">${p.items}</td>
                    <td class="text-end">${p.qty.toLocaleString('id-ID')}</td>
                    ${p.existing
                        ? `<td>${escapeHtml(p.existing.customer || '-')}</td><td>${escapeHtml(p.existing.vendor || '-')}</td>`
                        : `<td><select class="form-control" data-party="customer" data-index="${i}"></select></td>
                           <td><select class="form-control" data-party="vendor" data-index="${i}"></select></td>`}
                </tr>`).join('');
            body.querySelectorAll('select').forEach(el =>
                fillNameSelect(el, el.dataset.party === 'customer' ? CUSTOMER_NAMES : VENDOR_NAMES));
            document.getElementById('grPartyCard').classList.toggle('d-none', grParties.length === 0);
            fillNameSelect(document.getElementById('grAllCustomer'), CUSTOMER_NAMES);
            fillNameSelect(document.getElementById('grAllVendor'), VENDOR_NAMES);
        }

        document.getElementById('grApplyAll').addEventListener('click', () => {
            const chosen = {
                customer: document.getElementById('grAllCustomer').value,
                vendor: document.getElementById('grAllVendor').value
            };
            document.querySelectorAll('#grPartyBody select').forEach(el => {
                const name = chosen[el.dataset.party];
                if (!name) return;
                if (![...el.options].some(o => o.value === name)) el.add(new Option(name, name));
                $(el).val(name).trigger('change');
            });
        });

        /* Gabungkan customer & vendor pilihan ke tiap baris. null = masih ada PO yang belum diisi. */
        function buildGrPayload() {
            const names = {};
            document.querySelectorAll('#grPartyBody select').forEach(el => {
                const purcDoc = grParties[el.dataset.index].purc_doc;
                names[purcDoc] = { ...names[purcDoc], [`${el.dataset.party}_name`]: el.value.trim() };
            });
            const incomplete = Object.keys(names).filter(po => !names[po].customer_name || !names[po].vendor_name);
            if (incomplete.length) {
                Swal.fire('Customer / vendor belum lengkap', 'Lengkapi untuk PO: ' + escapeHtml(incomplete.join(', ')), 'warning');
                return null;
            }
            return DATA_STORE.get().map(row => ({ ...row, ...names[row.purc_doc] }));
        }

        /* ================= Upload / Parse flow (2 tahap modal) ================= */
        DATA_STORE.clear();

        document.getElementById('uploadBtn').addEventListener('click', async function(evt) {
            evt.preventDefault(); // kalau tombolnya <a>, cegah navigasi
            const fileInput = document.getElementById('excelFile');
            const file = fileInput.files[0];
            if (!file) {
                Swal.fire('File belum dipilih', 'Silakan pilih file Excel terlebih dahulu.', 'warning');
                return;
            }

            resetUpload();

            // Tahap 1: Tampilkan spinner, lalu beri waktu browser untuk render
            showBusyModal('Membaca & menyiapkan file…');
            await nextFrame(); // 1 frame
            await nextFrame(); // +1 frame (beberapa browser butuh 2 frame utk render modal)

            // Mulai baca file (asinkron, tidak menghambat render spinner)
            const reader = new FileReader();
            reader.onerror = (e) => {
                console.error('FileReader error', e);
                closeProgressModal();
                Swal.fire('Gagal', 'Tidak bisa membaca file. Coba ulangi.', 'error');
            };
            reader.onload = async (e) => {
                try {
                    // beri napas 1 frame biar spinner terlihat
                    await nextFrame();

                    // === 0) Bersihkan baris kosong file SAP + deteksi ukuran (cepat, non-blocking) ===
                    // File export SAP sering mengklaim 1 juta baris padahal data hanya puluhan baris;
                    // ExcelTrim membuang baris kosong itu dari XML SEBELUM parse → SheetJS jadi instan.
                    let capInfo = null;
                    try {
                        capInfo = await ExcelTrim.prepare(e.target.result, MAX_ROWS);
                    } catch (err) {
                        console.warn('ExcelTrim.prepare gagal, lanjut parse langsung:', err);
                    }

                    let fileBuffer = e.target.result;
                    if (capInfo && capInfo.firstDataRowBeyondCap) {
                        closeProgressModal();
                        const keep = await Swal.fire({
                            title: 'File terlalu besar',
                            html: `File memiliki data nyata sampai baris <b>${capInfo.firstDataRowBeyondCap.toLocaleString('id-ID')}</b>
                                   (dimensi diklaim ${capInfo.declaredRows.toLocaleString('id-ID')} baris).<br>
                                   Hanya <b>${MAX_ROWS.toLocaleString('id-ID')}</b> baris pertama yang akan diproses.<br>
                                   <small>Jika ini bukan yang diinginkan, pilih Batal dan minta file dari SAP dengan data lebih sedikit.</small>`,
                            icon: 'warning',
                            showCancelButton: true,
                            confirmButtonText: 'Lanjutkan',
                            cancelButtonText: 'Batal',
                            customClass: { confirmButton: "btn btn-primary w-xs me-2 mt-2", cancelButton: "btn btn-danger w-xs mt-2" },
                            buttonsStyling: false
                        });
                        if (!keep.value) return;
                        showBusyModal('Membaca & menyiapkan file…');
                        await nextFrame();
                    }
                    if (capInfo) fileBuffer = capInfo.buffer;

                    // === 1) Parse workbook — DIBATASI agar file dengan jutaan baris kosong tidak menggantung ===
                    const wb = XLSX.read(new Uint8Array(fileBuffer), {
                        type: 'array',
                        sheetRows: MAX_ROWS // hentikan pembacaan baris di MAX_ROWS
                    });
                    const ws = wb.Sheets[wb.SheetNames[0]];

                    // === 1b) Potong !ref ke batas sel nyata (membuat sheet_to_json instan) ===
                    trimSheetRef(ws);

                    // === 1c) Baca sebagai JSON baris-objek (stabil), JANGAN 2D-array
                    const json = XLSX.utils.sheet_to_json(ws, {
                        defval: "", // kosong jadi string kosong (bukan undefined)
                        raw: true, // angka/tanggal tetap mentah, kita olah sendiri
                        blankrows: false
                    });

                    if (uploadFormat() === 'gr') {
                        await handleGrFile(json);
                        return;
                    }

                    // === 2) Helper: normalisasi & ambil kolom (toleran variasi header)
                    const norm = s => String(s || "").trim().replace(/\s+/g, ' ').replace(/\.$/, '')
                        .toLowerCase();
                    const aliases = {
                        "pur. doc.": ["pur. doc.", "pur. doc", "pur doc", "purchase doc",
                            "purch doc"
                        ],
                        "sales doc": ["sales doc", "sales document"],
                        "item": ["item", "itm"],
                        "material": ["material", "material no", "material number"],
                        "po item desc": ["po item desc", "po item description", "description"],
                        "prod hierarchy desc": ["prod hierarchy desc", "product hierarchy desc"],
                        "acc ass cat": ["acc ass cat", "account assignment cat",
                            "account assignment"
                        ],
                        "vendor name": ["vendor name", "vendor", "supp name", "supplier name"],
                        "customer name": ["customer name", "customer", "sold-to name"],
                        "stor loc": ["stor loc", "storage loc", "storage location", "sloc"],
                        "sloc desc": ["sloc desc", "storage location desc"],
                        "valuation": ["valuation"],
                        "po itm qty": ["po itm qty", "po item qty", "quantity", "qty"],
                        "net price": ["net price", "net order price", "price"],
                        "crcy": ["crcy", "currency"],
                        "created on": ["created on", "creation date", "date"]
                    };
                    // buat peta dari header normalisasi -> header asli yang ada di file
                    const headerSet = new Set(Object.keys(json[0] || {}).map(norm));
                    const pickHeader = (key) => {
                        const list = aliases[key] || [key];
                        for (const cand of list) {
                            // coba cocokkan langsung
                            for (const real in (json[0] || {})) {
                                if (norm(real) === norm(cand))
                                    return real; // kembalikan nama kolom asli
                            }
                        }
                        return null;
                    };

                    const H = {
                        purc_doc: pickHeader("pur. doc."),
                        sales_doc: pickHeader("sales doc"),
                        item: pickHeader("item"),
                        material: pickHeader("material"),
                        po_item_desc: pickHeader("po item desc"),
                        prod_hier: pickHeader("prod hierarchy desc"),
                        acc_ass_cat: pickHeader("acc ass cat"),
                        vendor_name: pickHeader("vendor name"),
                        customer_name: pickHeader("customer name"),
                        stor_loc: pickHeader("stor loc"),
                        sloc_desc: pickHeader("sloc desc"),
                        valuation: pickHeader("valuation"),
                        po_itm_qty: pickHeader("po itm qty"),
                        net_price: pickHeader("net price"),
                        crcy: pickHeader("crcy"),
                        created_on: pickHeader("created on")
                    };

                    // === 2b) Validasi kolom WAJIB — dulu gagal diam-diam (nilai kosong), sekarang pesan jelas ===
                    const REQUIRED_COLUMNS = [
                        { key: 'purc_doc', label: 'Pur. Doc.', aliases: aliases['pur. doc.'] },
                        { key: 'item', label: 'Item', aliases: aliases['item'] },
                        { key: 'material', label: 'Material', aliases: aliases['material'] },
                    ];
                    const missing = REQUIRED_COLUMNS.filter(c => !H[c.key]);
                    if (missing.length) {
                        closeProgressModal();
                        const foundHeaders = Object.keys(json[0] || {});
                        const isGrFile = foundHeaders.some(h => normHeader(h) === normHeader(GR_COLUMNS.gr_qty));
                        const detail = (isGrFile ? '<div class="text-start mb-2">File ini sepertinya <b>Format Baru (GR/IR)</b>. Ganti pilihan format lalu upload lagi.</div>' : '') + missing.map(c =>
                            `<div class="text-start mb-1">• Kolom <b>${escapeHtml(c.label)}</b> tidak ditemukan — nama yang diterima: ${c.aliases.map(a => `"${escapeHtml(a)}"`).join(', ')}</div>`
                        ).join('');
                        Swal.fire({
                            title: 'Kolom wajib tidak ditemukan di file',
                            html: `${detail}<hr class="my-2"><div class="text-start small text-muted">Header yang ditemukan di file:<br>${escapeHtml(foundHeaders.join(', ')) || '(tidak ada)'}</div>`,
                            icon: 'error',
                            confirmButtonText: 'OK',
                            customClass: { confirmButton: "btn btn-primary w-xs mt-2" },
                            buttonsStyling: false
                        });
                        return;
                    }

                    // === 3) Baris valid = minimal ada isi di salah satu kolom KUNCI
                    const hasAny = (row, keys) => keys.some(k => {
                        const h = H[k];
                        if (!h) return false;
                        return String(row[h] ?? "").trim() !== "";
                    });

                    const dataRows = json.filter(r =>
                        hasAny(r, ["purc_doc", "sales_doc", "item", "material", "po_item_desc"])
                    );

                    const total = dataRows.length;

                    // === 4) Ubah modal menjadi progress bar
                    upgradeToProgressModal('Parsing Excel', total);

                    // === 5) Map + progress (chunked)
                    const poCache = [];
                    const CHUNK = 1000;
                    const STEP_UPDATE = 200;
                    let done = 0;
                    let skippedNoKey = 0, emptyMaterial = 0, badDates = 0;

                    for (let i = 0; i < dataRows.length; i++) {
                        const r = dataRows[i];
                        const get = (h) => (h && r[h] != null) ? r[h] : "";

                        const purcDoc = get(H.purc_doc);
                        const item = get(H.item);
                        const matRaw = String(get(H.material)).replace(/\./g, "");
                        const dateRaw = get(H.created_on);
                        const isoDate = excelDateToISO(dateRaw);

                        // Sama dengan filter server (baris tanpa Pur. Doc./Item dibuang) —
                        // sekarang dihitung & dilaporkan, bukan dibuang diam-diam
                        if (purcDoc === '' || item === '') { skippedNoKey++; continue; }
                        if (matRaw === '') emptyMaterial++;
                        if (String(dateRaw ?? '').trim() !== '' && isoDate === '') badDates++;

                        poCache.push({
                            purc_doc: purcDoc,
                            sales_doc: get(H.sales_doc),
                            item: item,
                            material: matRaw,
                            po_item_desc: get(H.po_item_desc),
                            prod_hierarchy_desc: get(H.prod_hier),
                            acc_ass_cat: get(H.acc_ass_cat),
                            vendor_name: get(H.vendor_name),
                            customer_name: get(H.customer_name),
                            stor_loc: get(H.stor_loc),
                            sloc_desc: get(H.sloc_desc),
                            valuation: get(H.valuation),
                            po_item_qty: parseInt((() => {
                                const v = get(H.po_itm_qty);
                                if (typeof v === "number") return v;
                                return toNumber(v);
                            })()) || 0,
                            net_order_price: (() => {
                                const v = get(H.net_price);
                                if (typeof v === "number") return v;
                                return toNumber(v);
                            })(),
                            currency: get(H.crcy),
                            date: isoDate
                        });

                        done++;
                        if (done % STEP_UPDATE === 0) updateProgressModal(done, total);
                        if (done % CHUNK === 0) await nextFrame();
                    }
                    updateProgressModal(total, total);

                    // === 6) Simpan SEKALI ke Memory + render
                    DATA_STORE.set(poCache);
                    renderTable(poCache);
                    closeProgressModal();

                    // === 7) Warning baris yang dilewati / nilai bermasalah (bukan diam-diam) ===
                    const warnings = [];
                    if (skippedNoKey) warnings.push(`${skippedNoKey.toLocaleString('id-ID')} baris dilewati karena kolom "Pur. Doc." atau "Item" kosong`);
                    if (emptyMaterial) warnings.push(`${emptyMaterial.toLocaleString('id-ID')} baris memiliki kolom "Material" kosong — produk tidak akan dibuat`);
                    if (badDates) warnings.push(`${badDates.toLocaleString('id-ID')} baris memiliki tanggal yang tidak terbaca — tanggal hari ini akan dipakai`);
                    if (warnings.length) {
                        Swal.fire({
                            title: 'Perhatian sebelum import',
                            html: warnings.map(w => `<div class="text-start mb-1">• ${escapeHtml(w)}</div>`).join(''),
                            icon: 'warning',
                            confirmButtonText: 'Lanjutkan Import',
                            customClass: { confirmButton: "btn btn-primary w-xs mt-2" },
                            buttonsStyling: false
                        });
                    }

                } catch (err) {
                    console.error(err);
                    closeProgressModal();
                    Swal.fire('Gagal',
                        'Parsing gagal. Pastikan format Excel benar.'
                        + (err && err.message ? ' Detail: ' + err.message : ''),
                        'error');
                }
            };

            // Mulai benar-benar membaca file SETELAH spinner tampil & dirender
            reader.readAsArrayBuffer(file);
        });

        /* ================= Import: kirim per-batch dari sessionStorage ================= */
        async function sendBatchAjax(batch, batchNumber, url) {
            const controller = new AbortController();
            const timer = setTimeout(() => controller.abort(), BATCH_TIMEOUT_MS);
            try {
                const res = await fetch(url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}'
                    },
                    body: JSON.stringify({
                        purchaseOrder: batch
                    }),
                    signal: controller.signal
                });
                if (!res.ok) {
                    // Ambil pesan error dari server (message + ai_message) — kini server mengirimkannya
                    let message = `HTTP ${res.status}`;
                    let aiMessage = null;
                    try {
                        const body = await res.json();
                        if (body && body.message) message = body.message;
                        if (body && body.ai_message) aiMessage = body.ai_message;
                    } catch (ignored) { /* respons bukan JSON — pakai pesan default */ }
                    const err = new Error(message);
                    err.userMessage = message;
                    err.aiMessage = aiMessage;
                    throw err;
                }
                return res.json();
            } catch (err) {
                if (err.name === 'AbortError') {
                    err.userMessage = `Batas waktu (${BATCH_TIMEOUT_MS / 1000} detik) terlampaui pada batch ${batchNumber}. Coba lagi.`;
                } else if (!err.userMessage) {
                    err.userMessage = `Koneksi terputus pada batch ${batchNumber}. Coba lagi.`;
                }
                throw err;
            } finally {
                clearTimeout(timer);
            }
        }

        window.processImport = function() {
            Swal.fire({
                title: "Are you sure?",
                text: "Import Purchase Order",
                icon: "warning",
                showCancelButton: true,
                customClass: {
                    confirmButton: "btn btn-primary w-xs me-2 mt-2",
                    cancelButton: "btn btn-danger w-xs mt-2"
                },
                confirmButtonText: "Yes, Import it!",
                buttonsStyling: false,
                showCloseButton: true
            }).then(async (t) => {
                if (!t.value) return;

                const isGr = uploadFormat() === 'gr';
                let allData = DATA_STORE.get() || [];
                if (!allData.length) {
                    Swal.fire('Tidak ada data', isGr
                        ? 'Upload file terlebih dahulu. Baris dengan GR Itm Qty 0 tidak di-import.'
                        : 'Silakan upload & parse file terlebih dahulu.', 'info');
                    return;
                }
                if (isGr) {
                    allData = buildGrPayload();
                    if (!allData) return;
                }
                const url = isGr
                    ? '{{ route('inbound.purchase-order-upload-gr-process') }}'
                    : '{{ route('inbound.purchase-order-upload-process') }}';
                const result = { created: 0, updated: 0, unchanged: 0, cancelled: 0 };

                const total = allData.length;
                const batchSize = 250; // Kurangi dari 1000 ke 250 agar server tidak timeout
                let sent = 0;

                showProgressModal('Importing to Server');
                updateProgressModal(0, total);

                try {
                    for (let i = 0; i < total; i += batchSize) {
                        const batch = allData.slice(i, i + batchSize);
                        const res = await sendBatchAjax(batch, Math.floor(i / batchSize) + 1, url);
                        for (const key in result) result[key] += res.result?.[key] ?? 0;
                        sent += batch.length;
                        updateProgressModal(sent, total);
                        await nextFrame();
                    }
                    closeProgressModal();
                    Swal.fire({
                        title: 'Success!',
                        text: isGr
                            ? `${result.created} item baru, ${result.updated} item qty bertambah, ${result.unchanged} item tidak berubah`
                                + (result.cancelled ? `, ${result.cancelled} item dilewati karena PO sudah di-cancel` : '') + '.'
                            : 'Import Purchase Order successfully!',
                        icon: 'success',
                        confirmButtonText: 'OK',
                        customClass: {
                            confirmButton: "btn btn-primary w-xs mt-2"
                        },
                        buttonsStyling: false
                    }).then(() => {
                        DATA_STORE.clear();
                        window.location.href = '{{ route('inbound.purchase-order') }}';
                    });
                } catch (err) {
                    console.error(err);
                    closeProgressModal(); // selalu tutup modal progress pada error
                    Swal.fire({
                        title: 'Import Gagal',
                        html: `<div class="text-start">${escapeHtml(err.userMessage || 'Import gagal pada salah satu batch.')}` +
                            (err.aiMessage ? `<hr class="my-2"><div class="text-start small text-muted" style="white-space:pre-wrap">${escapeHtml(err.aiMessage)}</div>` : '') +
                            `</div>`,
                        icon: 'error',
                        confirmButtonText: 'OK',
                        customClass: { confirmButton: "btn btn-primary w-xs mt-2" },
                        buttonsStyling: false
                    });
                }
            });
        };
    </script>
@endsection
