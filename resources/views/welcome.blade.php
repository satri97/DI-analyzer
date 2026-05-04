<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Laravel DI Analyzer</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        body { background: #1e1e1e; color: #d4d4d4; font-family: 'Segoe UI', system-ui, sans-serif; font-size: 14px; min-height: 100vh; }

        /* ── Top bar ── */
        .topbar { background: #252526; border-bottom: 1px solid #3c3c3c; padding: 12px 24px; display: flex; align-items: center; gap: 16px; flex-wrap: wrap; }
        .topbar h1 { font-size: 16px; font-weight: 600; color: #4ec9b0; white-space: nowrap; }
        .topbar .controls { display: flex; align-items: center; gap: 8px; flex: 1; flex-wrap: wrap; }
        input[type="text"] { background: #3c3c3c; border: 1px solid #555; color: #d4d4d4; padding: 6px 10px; border-radius: 4px; font-size: 13px; flex: 1; min-width: 280px; outline: none; }
        input[type="text"]:focus { border-color: #4ec9b0; }
        label.checkbox { display: flex; align-items: center; gap: 6px; cursor: pointer; color: #aaa; font-size: 13px; white-space: nowrap; }
        button { padding: 7px 16px; border: none; border-radius: 4px; font-size: 13px; cursor: pointer; font-weight: 500; transition: opacity .15s; }
        button:disabled { opacity: .4; cursor: not-allowed; }
        .btn-run  { background: #4ec9b0; color: #1e1e1e; }
        .btn-run:hover:not(:disabled) { opacity: .85; }
        .btn-stop { background: #c586c0; color: #1e1e1e; }
        .btn-exp  { background: #3c3c3c; color: #d4d4d4; border: 1px solid #555; }
        .btn-exp:hover:not(:disabled) { background: #4a4a4a; }

        /* ── Stats ── */
        .stats { display: flex; gap: 12px; padding: 14px 24px; flex-wrap: wrap; }
        .stat-card { background: #252526; border: 1px solid #3c3c3c; border-radius: 6px; padding: 10px 20px; text-align: center; min-width: 100px; }
        .stat-card .val { font-size: 26px; font-weight: 700; }
        .stat-card .lbl { font-size: 11px; color: #858585; margin-top: 2px; }
        .c-total  { color: #4ec9b0; }
        .c-ctor   { color: #4ec9b0; }
        .c-method { color: #ce9178; }
        .c-prop   { color: #6a9955; }
        .c-files  { color: #dcdcaa; }

        /* ── Filters ── */
        .filters { display: flex; align-items: center; gap: 10px; padding: 8px 24px; background: #252526; border-bottom: 1px solid #3c3c3c; flex-wrap: wrap; }
        .filters label { color: #858585; font-size: 12px; }
        select { background: #3c3c3c; border: 1px solid #555; color: #d4d4d4; padding: 5px 8px; border-radius: 4px; font-size: 12px; outline: none; }
        .search-box { background: #3c3c3c; border: 1px solid #555; color: #d4d4d4; padding: 5px 10px; border-radius: 4px; font-size: 12px; width: 220px; outline: none; }
        .search-box:focus { border-color: #4ec9b0; }
        .result-count { margin-left: auto; color: #858585; font-size: 12px; }

        /* ── Table ── */
        .table-wrap { overflow: auto; padding: 0 24px 80px; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        thead th { background: #2d2d2d; color: #858585; font-size: 12px; font-weight: 600; padding: 8px 10px; text-align: left; position: sticky; top: 0; cursor: pointer; user-select: none; white-space: nowrap; border-bottom: 1px solid #3c3c3c; }
        thead th:hover { color: #d4d4d4; }
        tbody tr { border-bottom: 1px solid #2a2a2a; cursor: pointer; }
        tbody tr:hover { background: #2a2a2a; }
        tbody td { padding: 7px 10px; font-size: 13px; white-space: nowrap; max-width: 260px; overflow: hidden; text-overflow: ellipsis; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 11px; font-weight: 700; letter-spacing: .5px; }
        .badge-constructor { background: #0d2e33; color: #4ec9b0; }
        .badge-method      { background: #2e1508; color: #ce9178; }
        .badge-property    { background: #172808; color: #6a9955; }
        .conf-high   { color: #6a9955; }
        .conf-medium { color: #dcdcaa; }
        .conf-low    { color: #858585; }

        /* ── Detail strip ── */
        .detail { position: fixed; bottom: 0; left: 0; right: 0; background: #252526; border-top: 1px solid #3c3c3c; padding: 8px 24px; font-family: 'Consolas', monospace; font-size: 12px; color: #d4d4d4; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

        /* ── Progress ── */
        .progress-bar { height: 2px; background: #4ec9b0; width: 0; transition: width .3s; position: fixed; top: 0; left: 0; right: 0; z-index: 100; }

        /* ── Empty state ── */
        .empty { text-align: center; color: #555; padding: 60px 0; font-size: 14px; }
    </style>
</head>
<body>

<div class="progress-bar" id="progress"></div>

<!-- Top bar -->
<div class="topbar">
    <h1>🔍 Laravel DI Analyzer</h1>
    <div class="controls">
        <input type="text" id="scanPath" placeholder="/absolute/path/to/laravel/project" />
        <label class="checkbox">
            <input type="checkbox" id="skipVendor" checked> Skip vendor/
        </label>
        <button class="btn-run" id="btnRun" onclick="runScan()">▶ Run</button>
        <button class="btn-stop" id="btnStop" onclick="stopScan()" disabled>■ Stop</button>
    </div>
</div>

<!-- Stats -->
<div class="stats">
    <div class="stat-card"><div class="val c-total"  id="s-total">—</div><div class="lbl">Total DI</div></div>
    <div class="stat-card"><div class="val c-ctor"   id="s-ctor">—</div><div class="lbl">Constructor</div></div>
    <div class="stat-card"><div class="val c-method" id="s-method">—</div><div class="lbl">Method</div></div>
    <div class="stat-card"><div class="val c-prop"   id="s-prop">—</div><div class="lbl">Property</div></div>
    <div class="stat-card"><div class="val c-files"  id="s-files">—</div><div class="lbl">Files w/ DI</div></div>
</div>

<!-- Filters -->
<div class="filters">
    <label>Type:</label>
    <select id="filterType" onchange="applyFilters()">
        <option value="">All</option>
        <option value="constructor">Constructor</option>
        <option value="method">Method</option>
        <option value="property">Property</option>
    </select>
    <label>Confidence:</label>
    <select id="filterConf" onchange="applyFilters()">
        <option value="">All</option>
        <option value="high">High</option>
        <option value="medium">Medium</option>
        <option value="low">Low</option>
    </select>
    <input class="search-box" id="searchBox" placeholder="Search class, type, file..." oninput="applyFilters()">
    <span class="result-count" id="resultCount"></span>
    <button class="btn-exp" onclick="exportData('csv')" id="btnCsv" disabled>⬇ CSV</button>
    <button class="btn-exp" onclick="exportData('json')" id="btnJson" disabled>⬇ JSON</button>
</div>

<!-- Table -->
<div class="table-wrap">
    <table id="resultsTable">
        <thead>
            <tr>
                <th onclick="sortBy('type')">Type</th>
                <th onclick="sortBy('class')">Class</th>
                <th onclick="sortBy('method_prop')">Method / Property</th>
                <th onclick="sortBy('injected_type')">Injected Type</th>
                <th onclick="sortBy('variable')">Variable</th>
                <th onclick="sortBy('file')">File</th>
                <th onclick="sortBy('line')">Line</th>
                <th onclick="sortBy('confidence')">Confidence</th>
            </tr>
        </thead>
        <tbody id="tableBody">
            <tr><td colspan="8" class="empty">Enter a path and click Run to start.</td></tr>
        </tbody>
    </table>
</div>

<!-- Detail strip -->
<div class="detail" id="detailStrip">Select a row to see the matched line.</div>

<script>
    let allMatches  = [];
    let sortCol     = null;
    let sortAsc     = true;
    let abortCtrl   = null;

    // ── Scan ──────────────────────────────────────────────────────────────

    async function runScan() {
        const path = document.getElementById('scanPath').value.trim();
        if (!path) { alert('Please enter a path.'); return; }

        abortCtrl = new AbortController();
        setRunning(true);
        setProgress(30);

        try {
            const res = await fetch('{{ route("di-analyzer.scan") }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json',
                },
                body: JSON.stringify({
                    path,
                    skip_vendor: document.getElementById('skipVendor').checked,
                }),
                signal: abortCtrl.signal,
            });

            setProgress(80);
            const data = await res.json();

            if (!res.ok) {
                alert(data.error ?? 'Scan failed.');
                return;
            }

            allMatches = data.matches ?? [];
            updateStats(data.stats ?? {});
            applyFilters();
            document.getElementById('btnCsv').disabled  = false;
            document.getElementById('btnJson').disabled = false;
            setProgress(100);
        } catch (e) {
            if (e.name !== 'AbortError') alert('Error: ' + e.message);
            setProgress(0);
        } finally {
            setRunning(false);
        }
    }

    function stopScan() {
        abortCtrl?.abort();
        setRunning(false);
        setProgress(0);
    }

    // ── Stats ─────────────────────────────────────────────────────────────

    function updateStats(s) {
        document.getElementById('s-total').textContent  = s.total  ?? 0;
        document.getElementById('s-ctor').textContent   = s.constructor ?? 0;
        document.getElementById('s-method').textContent = s.method ?? 0;
        document.getElementById('s-prop').textContent   = s.property ?? 0;
        document.getElementById('s-files').textContent  = s.files  ?? 0;
    }

    // ── Filters ───────────────────────────────────────────────────────────

    function applyFilters() {
        const type   = document.getElementById('filterType').value;
        const conf   = document.getElementById('filterConf').value;
        const search = document.getElementById('searchBox').value.toLowerCase();

        let filtered = allMatches.filter(m =>
            (!type   || m.type === type) &&
            (!conf   || m.confidence === conf) &&
            (!search || [m.class, m.injected_type, m.file, m.variable, m.method_prop]
                .some(v => v.toLowerCase().includes(search)))
        );

        if (sortCol) {
            filtered.sort((a, b) => {
                const av = String(a[sortCol] ?? '');
                const bv = String(b[sortCol] ?? '');
                return sortAsc ? av.localeCompare(bv) : bv.localeCompare(av);
            });
        }

        renderTable(filtered);
        document.getElementById('resultCount').textContent = filtered.length + ' result(s)';
    }

    // ── Render ────────────────────────────────────────────────────────────

    function renderTable(rows) {
        const tbody = document.getElementById('tableBody');
        if (!rows.length) {
            tbody.innerHTML = '<tr><td colspan="8" class="empty">No results match the current filters.</td></tr>';
            return;
        }

        tbody.innerHTML = rows.map(m => `
            <tr onclick="showDetail(${JSON.stringify(m).replace(/"/g, '&quot;')})">
                <td><span class="badge badge-${m.type}">${m.type.toUpperCase()}</span></td>
                <td title="${m.class}">${m.class}</td>
                <td title="${m.method_prop}">${m.method_prop}</td>
                <td title="${m.injected_type}">${m.injected_type}</td>
                <td>${m.variable}</td>
                <td title="${m.file}">${m.file.split(/[\\/]/).pop()}</td>
                <td>${m.line}</td>
                <td class="conf-${m.confidence}">${m.confidence}</td>
            </tr>
        `).join('');
    }

    // ── Detail ────────────────────────────────────────────────────────────

    function showDetail(m) {
        document.getElementById('detailStrip').textContent =
            `Line ${m.line}  [${m.file}]    ${m.snippet}`;
    }

    // ── Sort ──────────────────────────────────────────────────────────────

    function sortBy(col) {
        if (sortCol === col) sortAsc = !sortAsc;
        else { sortCol = col; sortAsc = true; }
        applyFilters();
    }

    // ── Export ────────────────────────────────────────────────────────────

    async function exportData(format) {
        const type   = document.getElementById('filterType').value;
        const conf   = document.getElementById('filterConf').value;
        const search = document.getElementById('searchBox').value.toLowerCase();

        const visible = allMatches.filter(m =>
            (!type   || m.type === type) &&
            (!conf   || m.confidence === conf) &&
            (!search || [m.class, m.injected_type, m.file, m.variable, m.method_prop]
                .some(v => v.toLowerCase().includes(search)))
        );

        const res = await fetch('{{ route("di-analyzer.export") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            body: JSON.stringify({ matches: visible, format }),
        });

        const blob = await res.blob();
        const url  = URL.createObjectURL(blob);
        const a    = Object.assign(document.createElement('a'), {
            href: url,
            download: `di_analysis.${format}`,
        });
        a.click();
        URL.revokeObjectURL(url);
    }

    // ── UI helpers ────────────────────────────────────────────────────────

    function setRunning(on) {
        document.getElementById('btnRun').disabled  =  on;
        document.getElementById('btnStop').disabled = !on;
    }

    function setProgress(pct) {
        const bar = document.getElementById('progress');
        bar.style.width = pct + '%';
        if (pct >= 100) setTimeout(() => bar.style.width = '0', 800);
    }
</script>
</body>
</html>