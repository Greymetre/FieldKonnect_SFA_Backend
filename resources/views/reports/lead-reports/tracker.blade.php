<x-app-layout>
  @php
    $initials = fn ($name) => strtoupper(collect(preg_split('/\s+/', trim((string) $name)))->filter()->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('')) ?: '?';
    $query = request()->except(['page', 'export']);
    $activityUrl = fn ($value) => route('reports.lead-tracker', array_filter(['activity' => $value] + \Illuminate\Support\Arr::except($query, 'activity')));
    $outcomeTone = fn ($label) => match (true) {
      $label === null => 'is-muted',
      str_contains(strtolower($label), 'done') || $label === 'Connected' => 'is-good',
      str_contains(strtolower($label), 'wrong') => 'is-bad',
      str_contains(strtolower($label), 'not connected') || str_contains(strtolower($label), 'no response') || str_contains(strtolower($label), 'switch') => 'is-warn',
      default => 'is-info',
    };
  @endphp

  @include('reports.lead-reports._styles')

  <section class="fk-manual-listing lrp">
    <div class="fk-list-page-head">
      <div class="fk-list-heading-block">
        <div class="fk-list-breadcrumb">
          <span>Reports</span><span>&rsaquo;</span><span>User</span><span>&rsaquo;</span><span class="fk-current">Lead Tracker</span>
        </div>
        <div class="fk-list-title-row">
          <h1 class="fk-list-title">Lead Tracker Report</h1>
          <span class="fk-list-count is-visible">{{ number_format($paginator->total()) }} leads</span>
        </div>
      </div>
      <div class="fk-list-actions">
        <a href="{{ route('reports.lead-emp-performance', array_filter(['user_id' => $userId])) }}" class="lrp-btn"><span class="material-icons">insights</span><span>Emp Performance</span></a>
        <a href="{{ route('reports.lead-tracker', $query + ['export' => 'csv']) }}" class="lrp-btn"><span class="material-icons">cloud_download</span><span>Export</span></a>
      </div>
    </div>

    <form method="GET" action="{{ route('reports.lead-tracker') }}" class="lrp-panel lrp-filters">
      <div class="lrp-field is-wide">
        <label for="lrpSearch">Search</label>
        <input type="text" class="form-control" id="lrpSearch" name="search" value="{{ request('search') }}" placeholder="Company or lead ID">
      </div>
      <div class="lrp-field">
        <label for="lrpUser">Assigned to</label>
        <select class="form-control" id="lrpUser" name="user_id">
          <option value="">All users</option>
          @foreach($filterUsers as $user)
          <option value="{{ $user->id }}" {{ (int) $userId === (int) $user->id ? 'selected' : '' }}>{{ $user->name }}</option>
          @endforeach
        </select>
      </div>
      <div class="lrp-field">
        <label for="lrpAssigned">Assignment</label>
        <select class="form-control" id="lrpAssigned" name="assigned">
          <option value="">Any</option>
          <option value="assigned" {{ request('assigned') === 'assigned' ? 'selected' : '' }}>Assigned</option>
          <option value="unassigned" {{ request('assigned') === 'unassigned' ? 'selected' : '' }}>Unassigned</option>
        </select>
      </div>
      <div class="lrp-field">
        <label for="lrpStatus">Lead type</label>
        <select class="form-control" id="lrpStatus" name="status">
          <option value="">All types</option>
          <option value="0" {{ request('status') === '0' ? 'selected' : '' }}>Pending</option>
          @foreach($types as $id => $name)
          <option value="{{ $id }}" {{ (string) request('status') === (string) $id ? 'selected' : '' }}>{{ $name }}</option>
          @endforeach
        </select>
      </div>
      <div class="lrp-field">
        <label for="lrpActivity">Work</label>
        <select class="form-control" id="lrpActivity" name="activity">
          <option value="">All leads</option>
          <option value="worked" {{ $activity === 'worked' ? 'selected' : '' }}>Worked</option>
          <option value="not_worked" {{ $activity === 'not_worked' ? 'selected' : '' }}>Not worked yet</option>
          <option value="idle" {{ $activity === 'idle' ? 'selected' : '' }}>No activity in 7 days</option>
          <option value="overdue" {{ $activity === 'overdue' ? 'selected' : '' }}>Has overdue task</option>
        </select>
      </div>
      <div class="lrp-field">
        <label for="lrpDateBy">Date by</label>
        <select class="form-control" id="lrpDateBy" name="date_by">
          <option value="activity" {{ $dateBy === 'activity' ? 'selected' : '' }}>Activity in period</option>
          <option value="created" {{ $dateBy === 'created' ? 'selected' : '' }}>Lead created</option>
        </select>
      </div>
      <div class="lrp-field">
        <label for="lrpFrom">From</label>
        <input type="date" class="form-control" id="lrpFrom" name="from" value="{{ $from?->toDateString() }}">
      </div>
      <div class="lrp-field">
        <label for="lrpTo">To</label>
        <input type="date" class="form-control" id="lrpTo" name="to" value="{{ $to?->toDateString() }}">
      </div>
      <div class="lrp-field">
        <label for="lrpSort">Sort</label>
        <select class="form-control" id="lrpSort" name="sort">
          <option value="">Newest leads</option>
          <option value="recent" {{ request('sort') === 'recent' ? 'selected' : '' }}>Recent activity</option>
          <option value="calls" {{ request('sort') === 'calls' ? 'selected' : '' }}>Most calls</option>
          <option value="tasks" {{ request('sort') === 'tasks' ? 'selected' : '' }}>Most tasks</option>
          <option value="overdue" {{ request('sort') === 'overdue' ? 'selected' : '' }}>Most overdue</option>
          <option value="company" {{ request('sort') === 'company' ? 'selected' : '' }}>Company A–Z</option>
        </select>
      </div>
      <button type="submit" class="lrp-apply">Apply</button>
      <a href="{{ route('reports.lead-tracker') }}" class="lrp-reset">Reset</a>
    </form>

    <div class="lrp-kpis">
      <a href="{{ $activityUrl(null) }}" class="lrp-panel lrp-kpi {{ ! $activity ? 'is-active' : '' }}" style="--kpi: var(--lrp-blue)"><small>Leads</small><b>{{ number_format($summary['leads']) }}</b><span>matching filters</span></a>
      <a href="{{ $activityUrl('worked') }}" class="lrp-panel lrp-kpi {{ $activity === 'worked' ? 'is-active' : '' }}" style="--kpi: var(--lrp-good)"><small>Worked</small><b>{{ number_format($summary['worked']) }}</b><span>call, task done or note</span></a>
      <a href="{{ $activityUrl('not_worked') }}" class="lrp-panel lrp-kpi {{ $activity === 'not_worked' ? 'is-active' : '' }}" style="--kpi: var(--lrp-warn)"><small>Not worked</small><b>{{ number_format($summary['untouched']) }}</b><span>nothing done yet</span></a>
      <a href="{{ $activityUrl('overdue') }}" class="lrp-panel lrp-kpi {{ $activity === 'overdue' ? 'is-active' : '' }}" style="--kpi: var(--lrp-bad)"><small>Overdue</small><b>{{ number_format($summary['overdue']) }}</b><span>leads with an overdue task</span></a>
      <div class="lrp-panel lrp-kpi" style="--kpi: var(--lrp-violet)"><small>Converted</small><b>{{ number_format($summary['converted']) }}</b><span>became customers</span></div>
    </div>

    <div class="lrp-panel">
      <div class="lrp-table-wrap">
        <table class="lrp-table">
          <thead>
            <tr>
              <th rowspan="2">Lead</th>
              <th rowspan="2">Assigned to</th>
              <th rowspan="2">Type</th>
              <th colspan="3" class="is-group is-sep">Calls</th>
              <th colspan="5" class="is-group is-sep">Tasks</th>
              <th colspan="3" class="is-group is-sep">Other</th>
              <th rowspan="2" class="is-sep">Last activity</th>
            </tr>
            <tr>
              <th class="is-num is-sep">Contacts</th>
              <th class="is-num">Calls</th>
              <th>Last outcome</th>
              <th class="is-num is-sep">Total</th>
              <th class="is-num">Done</th>
              <th class="is-num">Pending</th>
              <th class="is-num">Overdue</th>
              <th>Next due</th>
              <th class="is-num is-sep">Notes</th>
              <th class="is-num">Drafts</th>
              <th class="is-num">Opps.</th>
            </tr>
          </thead>
          <tbody>
            @forelse($rows as $row)
            <tr>
              <td>
                <a href="{{ route('leads.show', $row['id']) }}" style="font-weight:600;color:var(--fk-list-heading)">{{ $row['company'] ?: 'Lead #'.$row['id'] }}</a>
                <span class="lrp-sub">{{ $row['code'] ?: '#'.$row['id'] }} · added {{ $row['created_at']?->format('d M Y') }}@if($row['source']) · {{ $row['source'] }}@endif</span>
              </td>
              <td>
                @if($row['assignee'])
                <div class="lrp-name"><span class="lrp-avatar">{{ $initials($row['assignee']) }}</span><strong>{{ $row['assignee'] }}</strong></div>
                @else
                <span class="lrp-tag is-muted">Unassigned</span>
                @endif
              </td>
              <td>
                <span class="lrp-tag {{ $row['status'] === 'Pending' ? 'is-warn' : 'is-info' }}">{{ $row['status'] }}</span>
                @if($row['converted'])<span class="lrp-tag is-good">Customer</span>@endif
              </td>
              <td class="is-num is-sep">{{ $row['contacts'] }}</td>
              <td class="is-num">{{ $row['calls'] }}
                @if($row['calls'])<span class="lrp-sub">{{ $row['connected'] }} connected</span>@endif</td>
              <td>
                @if($row['last_outcome'])
                <span class="lrp-tag {{ $outcomeTone($row['last_outcome']) }}">{{ $row['last_outcome'] }}</span>
                <span class="lrp-sub">{{ \Carbon\Carbon::parse($row['last_call_at'])->format('d M, h:i A') }}</span>
                @else
                <span class="lrp-dim">Not called</span>
                @endif
              </td>
              <td class="is-num is-sep">{{ $row['tasks'] }}
                @if($row['follow_ups'])<span class="lrp-sub">{{ $row['follow_ups'] }} follow-ups</span>@endif</td>
              <td class="is-num lrp-good">{{ $row['tasks_completed'] }}</td>
              <td class="is-num">{{ $row['tasks_pending'] }}</td>
              <td class="is-num">@if($row['tasks_overdue'])<span class="lrp-bad">{{ $row['tasks_overdue'] }}</span>@else<span class="lrp-dim">0</span>@endif</td>
              <td>
                @if($row['next_task'])
                  @php $next = \Carbon\Carbon::parse($row['next_task']); @endphp
                  <span class="{{ $next->lt(today()) ? 'lrp-bad' : '' }}">{{ $next->format('d M Y') }}</span>
                @else
                  <span class="lrp-dim">—</span>
                @endif
              </td>
              <td class="is-num is-sep">{{ $row['notes'] }}</td>
              <td class="is-num">{{ $row['drafts'] }}</td>
              <td class="is-num">{{ $row['opportunities'] }}</td>
              <td class="is-sep">
                @if($row['last_activity'])
                  <span class="{{ $row['last_activity']->lt(now()->subDays(7)) ? 'lrp-bad' : '' }}">{{ $row['last_activity']->diffForHumans() }}</span>
                  <span class="lrp-sub">{{ $row['last_activity']->format('d M Y, h:i A') }}</span>
                @else
                  <span class="lrp-tag is-warn">Not worked</span>
                @endif
              </td>
            </tr>
            @empty
            <tr><td colspan="15" class="lrp-empty">No leads match these filters.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      <div class="lrp-foot">
        <span>
          @if($paginator->total())
          Showing {{ $paginator->firstItem() }}–{{ $paginator->lastItem() }} of {{ number_format($paginator->total()) }} leads
          @else
          No leads
          @endif
        </span>
        @if($paginator->hasPages())
        <div class="lrp-pager">
          @if($paginator->onFirstPage())<span class="is-disabled">&lsaquo;</span>@else<a href="{{ $paginator->previousPageUrl() }}">&lsaquo;</a>@endif
          <span class="is-current">{{ $paginator->currentPage() }} / {{ $paginator->lastPage() }}</span>
          @if($paginator->hasMorePages())<a href="{{ $paginator->nextPageUrl() }}">&rsaquo;</a>@else<span class="is-disabled">&rsaquo;</span>@endif
        </div>
        @endif
      </div>
    </div>
  </section>
</x-app-layout>
