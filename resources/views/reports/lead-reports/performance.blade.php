<x-app-layout>
  @php
    $fmtDuration = fn ($seconds) => sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    $initials = fn ($name) => strtoupper(collect(preg_split('/\s+/', trim((string) $name)))->filter()->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('')) ?: '?';
    $gradeTone = ['Excellent' => 'is-good', 'Good' => 'is-info', 'Average' => 'is-warn', 'Needs attention' => 'is-bad', 'No data' => 'is-muted'];
    $scoreColor = fn ($score) => $score === null ? '#94a3b8' : ($score >= 80 ? 'var(--lrp-good)' : ($score >= 60 ? 'var(--lrp-info)' : ($score >= 40 ? 'var(--lrp-warn)' : 'var(--lrp-bad)')));
    $bar = fn ($value) => $value === null ? '<span class="lrp-dim">—</span>' : '<span class="lrp-mini"><span style="width:'.$value.'%"></span></span>'.$value.'%';
    $filters = array_filter(['from' => $from->toDateString(), 'to' => $to->toDateString(), 'user_id' => $userId]);
    $periodDays = $from->diffInDays($to) + 1;
    $trackerUrl = fn (array $params) => route('reports.lead-tracker').'?'.http_build_query($params);
  @endphp

  @include('reports.lead-reports._styles')

  <section class="fk-manual-listing lrp">
    <div class="fk-list-page-head">
      <div class="fk-list-heading-block">
        <div class="fk-list-breadcrumb">
          <span>Reports</span><span>&rsaquo;</span><span>User</span><span>&rsaquo;</span><span class="fk-current">Lead Emp Performance</span>
        </div>
        <div class="fk-list-title-row">
          <h1 class="fk-list-title">Lead Emp Performance Report</h1>
          <span class="fk-list-count is-visible">{{ $totals['users'] }} users</span>
        </div>
      </div>
      <div class="fk-list-actions">
        <a href="{{ route('reports.lead-tracker') }}" class="lrp-btn"><span class="material-icons">track_changes</span><span>Lead Tracker</span></a>
        <a href="{{ route('reports.lead-emp-performance', $filters + ['export' => 1]) }}" class="lrp-btn" title="Excel: performance summary, daily activity, call outcomes, stuck leads and tasks"><span class="material-icons">cloud_download</span><span>Export Excel</span></a>
      </div>
    </div>

    <form method="GET" action="{{ route('reports.lead-emp-performance') }}" class="lrp-panel lrp-filters" id="lrpFilters">
      <div class="lrp-field">
        <label for="lrpFrom">From</label>
        <input type="date" class="form-control" id="lrpFrom" name="from" value="{{ $from->toDateString() }}">
      </div>
      <div class="lrp-field">
        <label for="lrpTo">To</label>
        <input type="date" class="form-control" id="lrpTo" name="to" value="{{ $to->toDateString() }}">
      </div>
      <div style="display:flex;gap:6px">
        <button type="button" class="lrp-chip-btn" data-range="today">Today</button>
        <button type="button" class="lrp-chip-btn" data-range="7">7 days</button>
        <button type="button" class="lrp-chip-btn" data-range="month">This month</button>
        <button type="button" class="lrp-chip-btn" data-range="30">30 days</button>
      </div>
      <div class="lrp-field is-wide">
        <label for="lrpUser">User</label>
        <select class="form-control" id="lrpUser" name="user_id">
          <option value="">All users</option>
          @foreach($filterUsers as $user)
          <option value="{{ $user->id }}" {{ (int) $userId === (int) $user->id ? 'selected' : '' }}>{{ $user->name }}</option>
          @endforeach
        </select>
      </div>
      <button type="submit" class="lrp-apply">Apply</button>
      <a href="{{ route('reports.lead-emp-performance') }}" class="lrp-reset">Reset</a>
      <span class="lrp-range">{{ $from->format('d M Y') }} – {{ $to->format('d M Y') }} · {{ $periodDays }} {{ \Illuminate\Support\Str::plural('day', $periodDays) }}</span>
    </form>

    <div class="lrp-kpis">
      <div class="lrp-panel lrp-kpi" style="--kpi: var(--lrp-blue)"><small>Leads assigned</small><b>{{ number_format($totals['assigned']) }}</b><span>{{ number_format($totals['untouched']) }} not worked yet</span></div>
      <div class="lrp-panel lrp-kpi" style="--kpi: var(--lrp-good)"><small>Leads worked</small><b>{{ number_format($totals['worked']) }}</b><span>in this period</span></div>
      <div class="lrp-panel lrp-kpi" style="--kpi: var(--lrp-info)"><small>Calls</small><b>{{ number_format($totals['calls']) }}</b><span>{{ number_format($totals['connected']) }} connected</span></div>
      <div class="lrp-panel lrp-kpi" style="--kpi: var(--lrp-violet)"><small>Tasks created</small><b>{{ number_format($totals['tasks_created']) }}</b><span>in this period</span></div>
      <div class="lrp-panel lrp-kpi" style="--kpi: var(--lrp-good)"><small>Tasks completed</small><b>{{ number_format($totals['tasks_completed']) }}<span style="font-size:14px"> / {{ number_format($totals['tasks_due']) }}</span></b><span>of tasks due</span></div>
      <div class="lrp-panel lrp-kpi" style="--kpi: var(--lrp-bad)"><small>Overdue tasks</small><b>{{ number_format($totals['tasks_overdue']) }}</b><span>due in period, still open</span></div>
      <div class="lrp-panel lrp-kpi" style="--kpi: var(--lrp-warn)"><small>Avg. score</small><b>{{ $totals['avg_score'] ?? '—' }}</b><span>out of 100</span></div>
    </div>

    <p class="lrp-note">
      <b>Score (0–100)</b> = task completion {{ $weights['completion'] }}% + on-time completion {{ $weights['on_time'] }}% + lead coverage {{ $weights['coverage'] }}% + call connect rate {{ $weights['connect'] }}%.
      Only the parts that have data count. <b>Leads worked</b> = leads with a call, a task done or created, or an email/LinkedIn draft in the period. <b>Not worked</b> = assigned leads with no call, completed task or draft yet.
      <b>Tasks</b> = tasks assigned to the user that are due in the period.
    </p>

    <div class="lrp-panel">
      <div class="lrp-table-wrap">
        <table class="lrp-table">
          <thead>
            <tr>
              <th rowspan="2">#</th>
              <th rowspan="2">User</th>
              <th rowspan="2" class="is-num">Score</th>
              <th colspan="4" class="is-group is-sep">Leads</th>
              <th colspan="4" class="is-group is-sep">Calls</th>
              <th colspan="6" class="is-group is-sep">Tasks</th>
              <th colspan="3" class="is-group is-sep">Other work</th>
              <th rowspan="2" class="is-sep">Last activity</th>
            </tr>
            <tr>
              <th class="is-num is-sep">Assigned</th>
              <th class="is-num">Worked</th>
              <th class="is-num">Not worked</th>
              <th class="is-num">Converted</th>
              <th class="is-num is-sep">Calls</th>
              <th class="is-num">Connected</th>
              <th>Connect %</th>
              <th class="is-num">Talk time</th>
              <th class="is-num is-sep">Created</th>
              <th class="is-num">Due</th>
              <th class="is-num">Done</th>
              <th>Completion</th>
              <th class="is-num">Overdue</th>
              <th class="is-num">Follow-ups</th>
              <th class="is-num is-sep">Notes</th>
              <th class="is-num">Drafts</th>
              <th class="is-num">Opps.</th>
            </tr>
          </thead>
          <tbody>
            @forelse($rows as $index => $row)
            <tr>
              <td class="lrp-dim">{{ $index + 1 }}</td>
              <td>
                <div class="lrp-name">
                  <span class="lrp-avatar">{{ $initials($row['name']) }}</span>
                  <div>
                    <a href="{{ $trackerUrl(['user_id' => $row['id']]) }}" title="Open this user's leads in Lead Tracker">{{ $row['name'] }}</a>
                    <span class="lrp-sub">{{ $row['role'] ?: '—' }}@unless($row['active']) · inactive @endunless</span>
                  </div>
                </div>
              </td>
              <td class="is-num">
                <div style="display:flex;align-items:center;gap:8px;justify-content:flex-end">
                  <span class="lrp-tag {{ $gradeTone[$row['grade']] }}">{{ $row['grade'] }}</span>
                  <span class="lrp-score" style="color: {{ $scoreColor($row['score']) }}"
                    title="Completion {{ $row['completion_rate'] ?? '—' }}% · On time {{ $row['on_time_rate'] ?? '—' }}% · Coverage {{ $row['coverage_rate'] ?? '—' }}% · Connect {{ $row['connect_rate'] ?? '—' }}%">{{ $row['score'] ?? '—' }}</span>
                </div>
              </td>
              <td class="is-num is-sep"><a href="{{ $trackerUrl(['user_id' => $row['id']]) }}">{{ number_format($row['assigned']) }}</a>
                @if($row['new_leads'])<span class="lrp-sub">+{{ $row['new_leads'] }} new</span>@endif</td>
              <td class="is-num lrp-good">{{ number_format($row['worked']) }}</td>
              <td class="is-num">@if($row['untouched'])<a class="lrp-bad" href="{{ $trackerUrl(['user_id' => $row['id'], 'health' => 'not_started']) }}">{{ number_format($row['untouched']) }}</a>@else<span class="lrp-dim">0</span>@endif</td>
              <td class="is-num">{{ number_format($row['converted']) }}</td>
              <td class="is-num is-sep">{{ number_format($row['calls']) }}
                @if($row['no_remark'])<span class="lrp-sub" title="Calls without a saved outcome">{{ $row['no_remark'] }} no remark</span>@endif</td>
              <td class="is-num">{{ number_format($row['connected']) }}</td>
              <td>{!! $bar($row['connect_rate']) !!}</td>
              <td class="is-num">{{ $fmtDuration($row['talk_seconds']) }}</td>
              <td class="is-num is-sep">{{ number_format($row['tasks_created']) }}</td>
              <td class="is-num">{{ number_format($row['tasks_due']) }}</td>
              <td class="is-num">{{ number_format($row['tasks_completed']) }}
                @if($row['tasks_completed'])<span class="lrp-sub">{{ $row['tasks_on_time'] }} on time</span>@endif</td>
              <td>{!! $bar($row['completion_rate']) !!}</td>
              <td class="is-num">@if($row['tasks_overdue'])<span class="lrp-bad">{{ $row['tasks_overdue'] }}</span>@else<span class="lrp-dim">0</span>@endif</td>
              <td class="is-num">{{ $row['follow_ups_done'] }}/{{ $row['follow_ups'] }}</td>
              <td class="is-num is-sep">{{ number_format($row['notes']) }}</td>
              <td class="is-num">{{ number_format($row['drafts']) }}
                @if($row['drafts'])<span class="lrp-sub">{{ $row['drafts_approved'] }} approved</span>@endif</td>
              <td class="is-num">{{ number_format($row['opportunities']) }}</td>
              <td class="is-sep">
                @if($row['last_activity'])
                  @php $last = \Carbon\Carbon::parse($row['last_activity']); @endphp
                  <span class="{{ $last->lt(now()->subDays(3)) ? 'lrp-bad' : '' }}">{{ $last->diffForHumans() }}</span>
                  <span class="lrp-sub">{{ $last->format('d M Y, h:i A') }}</span>
                @else
                  <span class="lrp-dim">Never</span>
                @endif
              </td>
            </tr>
            @empty
            <tr><td colspan="21" class="lrp-empty">No lead activity for these filters.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </div>
  </section>

  <script>
    (function () {
      var pad = function (n) { return (n < 10 ? '0' : '') + n; };
      var fmt = function (d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); };
      document.querySelectorAll('[data-range]').forEach(function (button) {
        button.addEventListener('click', function () {
          var range = button.getAttribute('data-range'), to = new Date(), from = new Date();
          if (range === 'month') { from = new Date(to.getFullYear(), to.getMonth(), 1); }
          else if (range !== 'today') { from.setDate(to.getDate() - (parseInt(range, 10) - 1)); }
          document.getElementById('lrpFrom').value = fmt(from);
          document.getElementById('lrpTo').value = fmt(to);
          document.getElementById('lrpFilters').submit();
        });
      });
    })();
  </script>
</x-app-layout>
