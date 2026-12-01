<x-app-layout>
    @php
        $totalRecords = $issues->total();
        $issueStatuses = \App\Models\CallIssue::STATUSES;
        $filterKeys = ['search', 'project_name', 'status', 'calling_type', 'agent_id', 'from_date', 'to_date'];
    @endphp
    <style>
        .call-issues { color:#c5d2f3; }
        .call-issues-breadcrumb { margin-bottom:8px;color:#7185bd;font-size:11px;font-weight:800;letter-spacing:.22em;text-transform:uppercase; }
        .call-issues-breadcrumb span { margin-left:8px;color:#35ccef; }
        .call-issues-heading { display:flex;align-items:center;justify-content:space-between;gap:20px;margin-bottom:18px; }
        .call-issues-heading-main { display:flex;align-items:center;gap:12px; }
        .call-issues-heading h1 { margin:0;color:#f7f9ff;font-size:25px;font-weight:800; }
        .call-issues-count { display:inline-flex;align-items:center;min-height:31px;padding:0 16px;border:1px solid rgba(34,211,238,.48);border-radius:999px;background:rgba(34,211,238,.08);color:#28d7f4;font-size:13px;font-weight:800; }
        .call-issues-actions { display:flex;align-items:center;gap:10px; }
        .call-issues-btn { display:inline-flex;align-items:center;justify-content:center;gap:9px;height:44px;padding:0 20px;border:1px solid rgba(85,126,218,.38);border-radius:12px;background:rgba(7,20,49,.62);color:#c7d5f5;font-size:14px;font-weight:700;text-decoration:none; }
        .call-issues-btn:hover { border-color:rgba(34,211,238,.5);color:#2dd4ee;text-decoration:none; }
        .call-issues-btn.is-active::after { content:'';width:7px;height:7px;border-radius:50%;background:#2dd4ee;box-shadow:0 0 10px rgba(45,212,238,.8); }
        .call-issues-btn .material-icons { font-size:20px; }
        .call-issues-tabs { display:flex;flex-wrap:wrap;gap:10px;margin:-4px 0 18px; }
        .call-issues-tab { display:inline-flex;align-items:center;gap:9px;height:40px;padding:0 16px;border:1px solid rgba(85,126,218,.28);border-radius:10px;background:rgba(7,20,49,.48);color:#91a3ce;font-size:13px;font-weight:800;text-decoration:none; }
        .call-issues-tab:hover { color:#d6e3ff;text-decoration:none; }
        .call-issues-tab.is-active { border-color:rgba(34,211,238,.48);background:linear-gradient(135deg,rgba(43,209,232,.2),rgba(67,143,240,.22));color:#43dcf3; }
        .call-issues-tab b { display:inline-flex;align-items:center;justify-content:center;min-width:24px;height:22px;padding:0 7px;border-radius:999px;background:rgba(85,126,218,.22);font-size:11px; }
        .call-issues-alert { margin-bottom:14px;padding:12px 16px;border:1px solid rgba(52,211,153,.4);border-radius:11px;background:rgba(52,211,153,.08);color:#6ee7b7;font-size:13px;font-weight:700; }
        .call-issues-card { overflow:hidden;border:1px solid rgba(85,126,218,.27);border-radius:14px;background:rgba(7,20,49,.54); }
        .call-issues-scroll { overflow-x:auto;scrollbar-width:thin;scrollbar-color:#17386f #04112d; }
        .call-issues-table { width:100%;min-width:1350px;border-collapse:collapse; }
        .call-issues-table th { padding:14px;border-bottom:1px solid rgba(85,126,218,.24);color:#8395c4;font-size:11px;font-weight:800;letter-spacing:.09em;text-align:left;text-transform:uppercase;white-space:nowrap; }
        .call-issues-table td { height:62px;padding:12px 14px;border-bottom:1px solid rgba(85,126,218,.18);color:#adbee6;font-size:13px;vertical-align:middle; }
        .call-issues-table tbody tr:last-child td { border-bottom:0; }
        .call-issues-project { color:#eef3ff;font-weight:800;white-space:nowrap; }
        .call-issues-sub { display:block;margin-top:3px;color:#7184b4;font-size:11px; }
        .call-issues-note { width:240px;max-height:42px;overflow-y:auto;line-height:21px;white-space:pre-wrap;word-break:break-word;scrollbar-width:thin;scrollbar-color:#17386f transparent; }
        .call-issues-pill { display:inline-flex;padding:6px 11px;border:1px solid rgba(34,211,238,.34);border-radius:999px;color:#45d6ef;font-size:11px;font-weight:800;text-transform:uppercase;white-space:nowrap; }
        .call-issues-pill.is-open { border-color:rgba(248,113,113,.45);color:#fca5a5;background:rgba(248,113,113,.08); }
        .call-issues-pill.is-in_progress { border-color:rgba(251,191,36,.45);color:#fcd34d;background:rgba(251,191,36,.08); }
        .call-issues-pill.is-resolved { border-color:rgba(52,211,153,.45);color:#6ee7b7;background:rgba(52,211,153,.08); }
        .call-issues-link,.call-issues-update { display:inline-flex;align-items:center;justify-content:center;width:36px;height:36px;padding:0;border:1px solid rgba(34,211,238,.45);border-radius:10px;background:rgba(34,211,238,.09);color:#35d2ed;text-decoration:none; }
        .call-issues-link:hover,.call-issues-update:hover { background:rgba(34,211,238,.17);color:#35d2ed;text-decoration:none; }
        .call-issues-link .material-icons,.call-issues-update .material-icons { font-size:19px; }
        .call-issues-row-actions { display:flex;gap:8px; }
        .call-issues-empty { padding:38px 20px!important;color:#7d8fbd!important;text-align:center; }
        .call-issues-footer { display:flex;align-items:center;justify-content:space-between;gap:18px;min-height:60px;padding:12px 18px;border-top:1px solid rgba(85,126,218,.22);color:#8193c2;font-size:13px; }
        .call-issues-pagination { display:flex;align-items:center;gap:6px; }
        .call-issues-page { display:inline-flex;align-items:center;justify-content:center;min-width:34px;height:34px;padding:0 10px;border:1px solid rgba(85,126,218,.34);border-radius:9px;background:#081a3e;color:#91a3ce;font-size:12px;font-weight:800;text-decoration:none; }
        .call-issues-page:hover { border-color:rgba(34,211,238,.5);color:#35d2ed;text-decoration:none; }
        .call-issues-page.is-current { border-color:#2dd4ee;background:linear-gradient(135deg,#2bd1e8,#438ff0);color:#061329; }
        .call-issues-page.is-disabled { cursor:not-allowed;opacity:.4; }
        .call-issues-page .material-icons { font-size:18px; }
        .call-issues-overlay { position:fixed;inset:0;z-index:4500;visibility:hidden;background:rgba(1,8,24,.68);opacity:0;transition:opacity .22s ease,visibility .22s ease;backdrop-filter:blur(3px); }
        .call-issues-overlay.show { visibility:visible;opacity:1; }
        .call-issues-drawer { position:absolute;top:0;right:0;display:flex;flex-direction:column;width:min(560px,100%);height:100%;border-left:1px solid rgba(85,126,218,.36);background:#081b42;transform:translateX(100%);transition:transform .25s ease; }
        .call-issues-overlay.show .call-issues-drawer { transform:translateX(0); }
        .call-issues-drawer-head { display:flex;align-items:center;justify-content:space-between;gap:20px;padding:22px 28px;border-bottom:1px solid rgba(85,126,218,.28); }
        .call-issues-drawer-head strong { display:block;color:#f5f8ff;font-size:20px;font-weight:800; }
        .call-issues-drawer-head small { display:block;margin-top:3px;color:#8395c4;font-size:13px; }
        .call-issues-close { display:inline-flex;align-items:center;justify-content:center;width:42px;height:42px;border:1px solid rgba(85,126,218,.36);border-radius:11px;background:transparent;color:#aebfe7; }
        .call-issues-form { display:flex;flex:1;flex-direction:column;min-height:0; }
        .call-issues-form-body { flex:1;overflow-y:auto;padding:28px; }
        .call-issues-grid { display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:20px 18px; }
        .call-issues-field.is-wide { grid-column:1/-1; }
        .call-issues-field label { display:block;margin-bottom:8px;color:#91a3ce;font-size:11px;font-weight:800;letter-spacing:.14em;text-transform:uppercase; }
        .call-issues-field input,.call-issues-field select,.call-issues-field textarea { width:100%;height:46px;padding:0 14px;border:1px solid rgba(85,126,218,.38);border-radius:11px;outline:0;background:#071938;color:#d5e0fa;font-size:14px; }
        .call-issues-field textarea { height:auto;min-height:110px;padding:12px 14px;resize:vertical; }
        .call-issues-form-actions { display:grid;grid-template-columns:132px 1fr;gap:12px;padding:18px 28px 24px;border-top:1px solid rgba(85,126,218,.28);background:#071837; }
        .call-issues-apply,.call-issues-reset { display:inline-flex;align-items:center;justify-content:center;height:46px;padding:0 18px;border-radius:11px;font-size:14px;font-weight:800;text-decoration:none; }
        .call-issues-apply { border:0;background:linear-gradient(135deg,#2bd1e8,#438ff0);color:#061329; }
        .call-issues-reset { border:1px solid rgba(85,126,218,.38);background:transparent;color:#aebfe7; }
        .call-issues-issue-text { margin:0 0 20px;padding:12px 14px;border:1px solid rgba(85,126,218,.28);border-radius:11px;background:#071938;color:#c5d2f3;font-size:13px;line-height:20px;white-space:pre-wrap; }
        @media (max-width:640px) { .call-issues-heading { align-items:flex-start; } .call-issues-btn span:not(.material-icons) { display:none; } .call-issues-btn { width:44px;padding:0; } .call-issues-grid { grid-template-columns:1fr; } .call-issues-field.is-wide { grid-column:auto; } .call-issues-footer { align-items:flex-start;flex-direction:column; } }
    </style>

    <div class="call-issues">
        <div class="call-issues-breadcrumb">Call Management <span>› &nbsp; Calling Issues</span></div>
        <div class="call-issues-heading">
            <div class="call-issues-heading-main"><h1>Calling Issues</h1><span class="call-issues-count">{{ $totalRecords }} {{ $totalRecords === 1 ? 'issue' : 'issues' }}</span></div>
            <div class="call-issues-actions">
                <button class="call-issues-btn {{ request()->hasAny(array_diff($filterKeys, ['status'])) ? 'is-active' : '' }}" id="openIssueFilters" type="button"><span class="material-icons">tune</span><span>Filters</span></button>
                <a class="call-issues-btn" href="{{ route('calling-issues.export', request()->query()) }}"><span class="material-icons">download</span><span>Export Excel</span></a>
            </div>
        </div>

        @if(session('success'))
            <div class="call-issues-alert">{{ session('success') }}</div>
        @endif

        <nav class="call-issues-tabs" aria-label="Issue status">
            <a class="call-issues-tab {{ !request('status') ? 'is-active' : '' }}" href="{{ route('calling-issues.index', request()->except(['page', 'status'])) }}">All <b>{{ $statusCounts->sum() }}</b></a>
            @foreach($issueStatuses as $value => $label)
                <a class="call-issues-tab {{ request('status') === $value ? 'is-active' : '' }}" href="{{ route('calling-issues.index', array_merge(request()->except(['page', 'status']), ['status' => $value])) }}">{{ $label }} <b>{{ $statusCounts[$value] ?? 0 }}</b></a>
            @endforeach
        </nav>

        <section class="call-issues-card">
            <div class="call-issues-scroll">
                <table class="call-issues-table">
                    <thead><tr><th>Project Name</th><th>Issue ID</th><th>Raised On</th><th>Caller ID</th><th>Firm / Contact</th><th>Mobile</th><th>Raised By</th><th>Calling Type</th><th>Duration</th><th>Call Status</th><th>Agent Status</th><th>Issue</th><th>Issue Status</th><th>Action</th></tr></thead>
                    <tbody>
                        @forelse($issues as $issue)
                            @php
                                $entry = $issue->entry;
                                $isClient = $issue->calling_type === \App\Models\CallManagementEntry::TYPE_CLIENT_CALLING;
                                $log = $isClient ? $issue->clientCallLog : $issue->callLog;
                                $duration = (int) $issue->duration;
                                $detailUrl = $log ? ($isClient ? route('client-call-history.show', $log) : route('customer-call-history.show', $log)) : null;
                            @endphp
                            <tr>
                                <td><span class="call-issues-project">{{ $issue->project_name ?: optional($entry)->project_name ?: '—' }}</span></td>
                                <td>#{{ $issue->id }}</td>
                                <td>{{ optional($issue->created_at)->format('d/m/Y h:i A') }}<span class="call-issues-sub">Call: {{ optional($issue->call_started_at)->format('d/m/Y h:i A') ?: '—' }}</span></td>
                                <td>{{ optional($entry)->caller_id ?: '—' }}</td>
                                <td>{{ optional($entry)->firm_name ?: '—' }}<span class="call-issues-sub">{{ optional($entry)->contact_person_name ?: '' }}</span></td>
                                <td>{{ optional($entry)->mobile_number ?: ($isClient ? optional($log)->customer_number : optional($log)->number) ?: '—' }}</td>
                                <td>{{ optional($issue->raisedBy)->name ?: '—' }}</td>
                                <td>{{ $isClient ? 'Client Calling' : 'Customer Calling' }}</td>
                                <td>{{ sprintf('%02d:%02d:%02d', intdiv($duration, 3600), intdiv($duration % 3600, 60), $duration % 60) }}</td>
                                <td><span class="call-issues-pill">{{ $issue->callStatusLabel() }}</span></td>
                                <td>{{ optional($issue->feedbackStatus)->display_name ?: optional($issue->feedbackStatus)->status_name ?: '—' }}</td>
                                <td><div class="call-issues-note" title="{{ $issue->remark }}">{{ $issue->remark ?: '—' }}</div></td>
                                <td>
                                    <span class="call-issues-pill is-{{ $issue->status }}">{{ $issue->statusLabel() }}</span>
                                    @if($issue->status === \App\Models\CallIssue::STATUS_RESOLVED && $issue->resolvedBy)
                                        <span class="call-issues-sub">by {{ $issue->resolvedBy->name }}</span>
                                    @endif
                                </td>
                                <td>
                                    <div class="call-issues-row-actions">
                                        @if($detailUrl)
                                            <a class="call-issues-link" href="{{ $detailUrl }}" title="View call details"><i class="material-icons">visibility</i></a>
                                        @endif
                                        @if($canManage)
                                            <button class="call-issues-update open-issue-status" type="button" title="Update issue status"
                                                data-url="{{ route('calling-issues.status', $issue) }}"
                                                data-status="{{ $issue->status }}"
                                                data-remark="{{ $issue->remark }}"
                                                data-resolution="{{ $issue->resolution_note }}"
                                                data-title="{{ ($issue->project_name ?: 'Issue') . ' · #' . $issue->id }}"><i class="material-icons">edit</i></button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td class="call-issues-empty" colspan="14">No calling issues found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <footer class="call-issues-footer">
                <span>
                    @if($totalRecords)
                        Showing {{ $issues->firstItem() }}–{{ $issues->lastItem() }} of {{ $totalRecords }} issues
                    @else
                        Showing 0 issues
                    @endif
                </span>
                @if($issues->lastPage() > 1)
                    <nav class="call-issues-pagination" aria-label="Calling issue pages">
                        @if($issues->onFirstPage())
                            <span class="call-issues-page is-disabled"><i class="material-icons">chevron_left</i></span>
                        @else
                            <a class="call-issues-page" href="{{ $issues->previousPageUrl() }}" rel="prev"><i class="material-icons">chevron_left</i></a>
                        @endif
                        @for($page = max(1, $issues->currentPage() - 2); $page <= min($issues->lastPage(), $issues->currentPage() + 2); $page++)
                            <a class="call-issues-page {{ $page === $issues->currentPage() ? 'is-current' : '' }}" href="{{ $issues->url($page) }}">{{ $page }}</a>
                        @endfor
                        @if($issues->hasMorePages())
                            <a class="call-issues-page" href="{{ $issues->nextPageUrl() }}" rel="next"><i class="material-icons">chevron_right</i></a>
                        @else
                            <span class="call-issues-page is-disabled"><i class="material-icons">chevron_right</i></span>
                        @endif
                    </nav>
                @endif
            </footer>
        </section>
    </div>

    {{-- Filters drawer --}}
    <div class="call-issues-overlay" id="issueFilterOverlay" aria-hidden="true">
        <aside class="call-issues-drawer" role="dialog" aria-modal="true" aria-labelledby="issueFilterTitle">
            <div class="call-issues-drawer-head">
                <div><strong id="issueFilterTitle">Advanced Filters</strong><small>Filter calling issues</small></div>
                <button class="call-issues-close" data-close-overlay type="button" aria-label="Close filters"><i class="material-icons">close</i></button>
            </div>
            <form class="call-issues-form" method="GET" action="{{ route('calling-issues.index') }}">
                <div class="call-issues-form-body">
                    <div class="call-issues-grid">
                        <div class="call-issues-field is-wide">
                            <label for="issueSearch">Search</label>
                            <input id="issueSearch" type="search" name="search" value="{{ request('search') }}" placeholder="Search project, firm, contact, mobile, caller ID or issue">
                        </div>
                        <div class="call-issues-field is-wide">
                            <label for="issueProject">Project</label>
                            <select id="issueProject" name="project_name"><option value="">All projects</option>@foreach($projects as $project)<option value="{{ $project }}" @selected(request('project_name') === $project)>{{ $project }}</option>@endforeach</select>
                        </div>
                        @if($canManage)
                            <div class="call-issues-field is-wide">
                                <label for="issueAgent">Raised By</label>
                                <select id="issueAgent" name="agent_id"><option value="">All agents</option>@foreach($agents as $agent)<option value="{{ $agent->id }}" @selected((string) request('agent_id') === (string) $agent->id)>{{ $agent->name }}</option>@endforeach</select>
                            </div>
                        @endif
                        <div class="call-issues-field">
                            <label for="issueStatusFilter">Issue Status</label>
                            <select id="issueStatusFilter" name="status"><option value="">All statuses</option>@foreach($issueStatuses as $value => $label)<option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>@endforeach</select>
                        </div>
                        <div class="call-issues-field">
                            <label for="issueCallingType">Calling Type</label>
                            <select id="issueCallingType" name="calling_type">
                                <option value="">All types</option>
                                <option value="customer_calling" @selected(request('calling_type') === 'customer_calling')>Customer Calling</option>
                                <option value="client_calling" @selected(request('calling_type') === 'client_calling')>Client Calling</option>
                            </select>
                        </div>
                        <div class="call-issues-field">
                            <label for="issueFromDate">From Date</label>
                            <input id="issueFromDate" type="date" name="from_date" value="{{ request('from_date') }}">
                        </div>
                        <div class="call-issues-field">
                            <label for="issueToDate">To Date</label>
                            <input id="issueToDate" type="date" name="to_date" value="{{ request('to_date') }}">
                        </div>
                    </div>
                </div>
                <div class="call-issues-form-actions">
                    <a class="call-issues-reset" href="{{ route('calling-issues.index') }}">Reset</a>
                    <button class="call-issues-apply" type="submit">Apply Filters</button>
                </div>
            </form>
        </aside>
    </div>

    @if($canManage)
        {{-- Status update drawer --}}
        <div class="call-issues-overlay" id="issueStatusOverlay" aria-hidden="true">
            <aside class="call-issues-drawer" role="dialog" aria-modal="true" aria-labelledby="issueStatusTitle">
                <div class="call-issues-drawer-head">
                    <div><strong id="issueStatusTitle">Update Issue</strong><small id="issueStatusSubtitle">—</small></div>
                    <button class="call-issues-close" data-close-overlay type="button" aria-label="Close"><i class="material-icons">close</i></button>
                </div>
                <form class="call-issues-form" method="POST" id="issueStatusForm">
                    @csrf
                    <div class="call-issues-form-body">
                        <div class="call-issues-field"><label>Issue</label></div>
                        <p class="call-issues-issue-text" id="issueStatusRemark"></p>
                        <div class="call-issues-grid">
                            <div class="call-issues-field is-wide">
                                <label for="issueStatusSelect">Issue Status</label>
                                <select id="issueStatusSelect" name="status" required>@foreach($issueStatuses as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select>
                            </div>
                            <div class="call-issues-field is-wide">
                                <label for="issueResolutionNote">Resolution / Action Note</label>
                                <textarea id="issueResolutionNote" name="resolution_note" maxlength="1000" placeholder="What was done about this issue?"></textarea>
                            </div>
                        </div>
                    </div>
                    <div class="call-issues-form-actions">
                        <button class="call-issues-reset" data-close-overlay type="button">Cancel</button>
                        <button class="call-issues-apply" type="submit">Save</button>
                    </div>
                </form>
            </aside>
        </div>
    @endif

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            function setOpen(overlay, isOpen) {
                if (!overlay) return;
                overlay.classList.toggle('show', isOpen);
                overlay.setAttribute('aria-hidden', isOpen ? 'false' : 'true');
                document.body.style.overflow = isOpen ? 'hidden' : '';
            }

            const filterOverlay = document.getElementById('issueFilterOverlay');
            const statusOverlay = document.getElementById('issueStatusOverlay');

            document.getElementById('openIssueFilters').addEventListener('click', function () { setOpen(filterOverlay, true); });
            document.querySelectorAll('.call-issues-overlay').forEach(function (overlay) {
                overlay.addEventListener('click', function (event) {
                    if (event.target === overlay || event.target.closest('[data-close-overlay]')) setOpen(overlay, false);
                });
            });
            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') document.querySelectorAll('.call-issues-overlay.show').forEach(function (overlay) { setOpen(overlay, false); });
            });

            document.querySelectorAll('.open-issue-status').forEach(function (button) {
                button.addEventListener('click', function () {
                    document.getElementById('issueStatusForm').action = button.dataset.url;
                    document.getElementById('issueStatusSubtitle').textContent = button.dataset.title || '—';
                    document.getElementById('issueStatusRemark').textContent = button.dataset.remark || '—';
                    document.getElementById('issueStatusSelect').value = button.dataset.status || 'open';
                    document.getElementById('issueResolutionNote').value = button.dataset.resolution || '';
                    setOpen(statusOverlay, true);
                });
            });
        });
    </script>
</x-app-layout>
