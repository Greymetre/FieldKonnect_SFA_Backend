<x-app-layout>
  @php
    $initials = fn ($name) => strtoupper(collect(preg_split('/\s+/', trim((string) $name)))->filter()->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('')) ?: '?';
    $query = request()->except(['page', 'export']);
    $healthUrl = fn ($value) => route('reports.lead-tracker', array_filter(['health' => $value] + \Illuminate\Support\Arr::except($query, 'health'), fn ($v) => $v !== null && $v !== ''));
    $healthTone = ['in_progress' => 'is-good', 'stuck' => 'is-bad', 'not_started' => 'is-warn', 'converted' => 'is-info', 'closed' => 'is-muted'];
    $healthColor = ['in_progress' => 'var(--lrp-good)', 'stuck' => 'var(--lrp-bad)', 'not_started' => 'var(--lrp-warn)', 'converted' => 'var(--lrp-info)', 'closed' => '#94a3b8'];
    $healthHint = [
      'in_progress' => 'Worked, moving, nothing overdue',
      'stuck' => 'Overdue / idle / no answer / draft waiting',
      'not_started' => 'No call, task or draft yet',
      'converted' => 'Became a customer',
      'closed' => 'Rejected / lost',
    ];
    $steps = array_slice($stages, 1, null, true); // Calling … Converted
  @endphp

  @include('reports.lead-reports._styles')
  <style>
    .lrp-tabs { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 10px; margin-bottom: 14px; }
    @media (max-width: 1199px) { .lrp-tabs { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
    @media (max-width: 575px) { .lrp-tabs { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    .lrp-steps { display: flex; align-items: center; gap: 3px; margin-bottom: 5px; }
    .lrp-steps i { display: block; width: 22px; height: 6px; border-radius: 3px; background: var(--lrp-muted-fill); }
    .lrp-steps i.is-done { background: var(--fk-list-accent); }
    .lrp-steps i.is-converted { background: var(--lrp-info); }
    .lrp-cell-main { font-size: 13px; font-weight: 600; color: var(--fk-list-heading); white-space: normal; max-width: 320px; }
    .lrp-cell-sub { display: block; margin-top: 2px; font-size: 11.5px; color: var(--fk-list-muted); white-space: normal; max-width: 320px; }
    .lrp-reasons { margin: 5px 0 0; padding: 0; list-style: none; }
    .lrp-reasons li { position: relative; padding-left: 12px; font-size: 11.5px; line-height: 1.45; white-space: normal; max-width: 300px; color: var(--fk-list-text); }
    .lrp-reasons li::before { content: ''; position: absolute; left: 2px; top: 7px; width: 5px; height: 5px; border-radius: 50%; background: var(--lrp-bad); }
    .lrp-reasons li.is-hint { color: var(--fk-list-muted); }
    .lrp-reasons li.is-hint::before { background: var(--lrp-warn); }
    .lrp-table tbody tr.is-stuck td:first-child { box-shadow: inset 3px 0 0 var(--lrp-bad); }
  </style>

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
        <a href="{{ route('reports.lead-tracker', $query + ['export' => 1]) }}" class="lrp-btn" title="Excel: lead summary, agent summary, full activity timeline and open tasks"><span class="material-icons">cloud_download</span><span>Export Excel</span></a>
      </div>
    </div>

    <form method="GET" action="{{ route('reports.lead-tracker') }}" class="lrp-panel lrp-filters">
      @if($health)<input type="hidden" name="health" value="{{ $health }}">@endif
      <div class="lrp-field is-wide">
        <label for="lrpSearch">Search</label>
        <input type="text" class="form-control" id="lrpSearch" name="search" value="{{ request('search') }}" placeholder="Company or lead ID">
      </div>
      <div class="lrp-field">
        <label for="lrpUser">Assigned to</label>
        <select class="form-control" id="lrpUser" name="user_id">
          <option value="">All users</option>
          <option value="unassigned" {{ $unassigned ? 'selected' : '' }}>Unassigned</option>
          @foreach($filterUsers as $user)
          <option value="{{ $user->id }}" {{ (int) $userId === (int) $user->id ? 'selected' : '' }}>{{ $user->name }}</option>
          @endforeach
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
        <label for="lrpDateBy">Date by</label>
        <select class="form-control" id="lrpDateBy" name="date_by">
          <option value="activity" {{ $dateBy === 'activity' ? 'selected' : '' }}>Worked in period</option>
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
          <option value="recent" {{ $sort === 'recent' ? 'selected' : '' }}>Recently worked</option>
          <option value="overdue" {{ $sort === 'overdue' ? 'selected' : '' }}>Oldest overdue first</option>
          <option value="company" {{ $sort === 'company' ? 'selected' : '' }}>Company A–Z</option>
        </select>
      </div>
      <button type="submit" class="lrp-apply">Apply</button>
      <a href="{{ route('reports.lead-tracker') }}" class="lrp-reset">Reset</a>
    </form>

    <div class="lrp-tabs">
      <a href="{{ $healthUrl(null) }}" class="lrp-panel lrp-kpi {{ ! $health ? 'is-active' : '' }}" style="--kpi: var(--lrp-blue)">
        <small>All leads</small><b>{{ number_format($counts['all']) }}</b><span>matching filters</span>
      </a>
      @foreach($healthLabels as $key => $label)
      <a href="{{ $healthUrl($key) }}" class="lrp-panel lrp-kpi {{ $health === $key ? 'is-active' : '' }}" style="--kpi: {{ $healthColor[$key] }}">
        <small>{{ $label }}</small><b>{{ number_format($counts[$key]) }}</b><span>{{ $healthHint[$key] }}</span>
      </a>
      @endforeach
    </div>

    <div class="lrp-panel">
      <div class="lrp-table-wrap">
        <table class="lrp-table">
          <thead>
            <tr>
              <th>Lead</th>
              <th>Progress</th>
              <th>Last activity</th>
              <th>Next step</th>
              <th>Health</th>
            </tr>
          </thead>
          <tbody>
            @forelse($rows as $row)
            <tr class="{{ $row['health'] === 'stuck' ? 'is-stuck' : '' }}">
              {{-- Lead --}}
              <td>
                <a href="{{ route('leads.show', $row['id']) }}" class="lrp-cell-main" style="display:block">{{ $row['company'] ?: 'Lead #'.$row['id'] }}</a>
                <span class="lrp-cell-sub">{{ $row['code'] ?: '#'.$row['id'] }} · {{ $row['type'] }}</span>
                <div class="lrp-name" style="margin-top:6px">
                  @if($row['assignee'])
                  <span class="lrp-avatar" style="flex-basis:22px;width:22px;height:22px;font-size:9px">{{ $initials($row['assignee']) }}</span>
                  <span style="font-size:12px">{{ $row['assignee'] }}</span>
                  @else
                  <span class="lrp-tag is-muted">Unassigned</span>
                  @endif
                </div>
              </td>

              {{-- Progress --}}
              <td>
                <div class="lrp-steps" title="{{ implode(' → ', $steps) }}">
                  @foreach($steps as $index => $step)
                  <i class="{{ $row['stage'] >= $index ? ($row['stage'] === 6 ? 'is-converted' : 'is-done') : '' }}" title="{{ $step }}"></i>
                  @endforeach
                </div>
                <span class="lrp-cell-main">{{ $row['stage_label'] }}</span>
                <span class="lrp-cell-sub">
                  {{ $row['calls'] }} {{ \Illuminate\Support\Str::plural('call', $row['calls']) }} · {{ $row['connected'] }} connected · {{ $row['tasks_completed'] }}/{{ $row['tasks'] }} tasks done
                </span>
              </td>

              {{-- Last activity --}}
              <td>
                @if($row['last_event'])
                  @php $event = $row['last_event']; @endphp
                  <span class="lrp-cell-main">{{ $event['type'] }}@if($event['result']) · {{ $event['result'] }}@endif</span>
                  <span class="lrp-cell-sub">
                    {{ $event['at']->diffForHumans() }}@if($event['by']) · {{ $event['by'] }}@endif
                  </span>
                  @if($event['remark'] || ($event['kind'] !== 'call' && $event['detail']))
                  <span class="lrp-cell-sub" style="font-style:italic">“{{ \Illuminate\Support\Str::limit($event['remark'] ?: $event['detail'], 70) }}”</span>
                  @endif
                @else
                  <span class="lrp-dim">No activity yet</span>
                @endif
              </td>

              {{-- Next step --}}
              <td>
                @if($row['next_task'])
                  @php $next = $row['next_task']; @endphp
                  <span class="lrp-cell-main">{{ \Illuminate\Support\Str::limit(app(\App\Services\LeadTracker::class)->clean($next->description), 60) }}</span>
                  <span class="lrp-cell-sub">
                    <span class="{{ $row['next_overdue'] ? 'lrp-bad' : '' }}">
                      {{ $row['next_overdue'] ? 'Overdue · ' : 'Due ' }}{{ \Carbon\Carbon::parse($next->date)->format('d M') }}{{ $next->time ? ', '.\Carbon\Carbon::parse($next->time)->format('h:i A') : '' }}
                    </span>
                    @if($row['tasks_open'] > 1) · +{{ $row['tasks_open'] - 1 }} more @endif
                  </span>
                @elseif(in_array($row['health'], ['converted', 'closed'], true))
                  <span class="lrp-dim">—</span>
                @else
                  <span class="lrp-tag is-warn">No next step</span>
                @endif
              </td>

              {{-- Health --}}
              <td>
                <span class="lrp-tag {{ $healthTone[$row['health']] }}">{{ $row['health_label'] }}</span>
                @if($row['reasons'] || $row['hints'])
                <ul class="lrp-reasons">
                  @foreach($row['reasons'] as $reason)<li>{{ $reason }}</li>@endforeach
                  @foreach($row['hints'] as $hint)<li class="is-hint">{{ $hint }}</li>@endforeach
                </ul>
                @endif
              </td>
            </tr>
            @empty
            <tr><td colspan="5" class="lrp-empty">No leads match these filters.</td></tr>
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
