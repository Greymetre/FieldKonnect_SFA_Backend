<?php

namespace App\Http\Controllers;

use App\Models\CallLog;
use App\Models\Lead;
use App\Models\LeadNote;
use App\Models\LeadOpportunity;
use App\Models\LeadTask;
use App\Models\Status;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Reports > User:
 *  - Lead Tracker Report: one row per lead — who it is assigned to and what
 *    has been done on it (calls, tasks, follow-ups, notes, drafts).
 *  - Lead Emp Performance Report: one row per assigned user — how many leads
 *    they worked, tasks created / completed, calls, and a performance score.
 * Both need the "lead_report" permission. Admins see everyone; other users
 * see their team (users reporting to them).
 */
class LeadReportController extends Controller
{
    public const PERMISSION = 'lead_report';

    /** Performance score weights (only the parts that have data are used). */
    private const WEIGHTS = ['completion' => 35, 'on_time' => 20, 'coverage' => 25, 'connect' => 20];

    // =========================================================================
    // Lead Emp Performance Report
    // =========================================================================

    public function performance(Request $request)
    {
        $this->authorizeReport();
        [$from, $to] = $this->range($request, now()->startOfMonth());
        $teamIds = $this->teamIds();
        $userId = $this->userFilter($request, $teamIds);
        $today = now()->toDateString();

        // Restrict any query to the users this viewer may see (and the user filter).
        $scope = fn ($query, string $column) => $query
            ->when($teamIds !== null, fn ($q) => $q->whereIn($column, $teamIds))
            ->when($userId, fn ($q) => $q->where($column, $userId));

        // ---- Leads (lifetime, by current assignee) -----------------------------
        $leadBase = $scope(Lead::query()->whereNotNull('assign_to'), 'assign_to');
        $leadStats = (clone $leadBase)->toBase()
            ->selectRaw('assign_to as user_id, COUNT(*) as assigned')
            ->selectRaw('SUM(CASE WHEN created_at BETWEEN ? AND ? THEN 1 ELSE 0 END) as new_leads', [$from, $to])
            ->selectRaw('SUM(CASE WHEN customer_id IS NOT NULL THEN 1 ELSE 0 END) as converted')
            ->groupBy('assign_to')->get()->keyBy('user_id');

        // Assigned leads nobody has touched yet: no call, no completed task, no note.
        $untouched = $this->untouched(clone $leadBase)->toBase()
            ->selectRaw('assign_to as user_id, COUNT(*) as total')->groupBy('assign_to')->pluck('total', 'user_id');

        // ---- Leads worked in the period (any call, task done/created, note) ----
        $activity = DB::table('call_logs')->select('user_id', 'lead_id')
            ->whereNotNull('lead_id')->whereNull('call_management_entry_id')->whereBetween('started_at', [$from, $to])
            ->unionAll(DB::table('lead_tasks')->select('assigned_to as user_id', 'lead_id')->whereBetween('completed_at', [$from, $to]))
            ->unionAll(DB::table('lead_tasks')->select('created_by as user_id', 'lead_id')->whereBetween('created_at', [$from, $to]))
            ->unionAll(DB::table('lead_notes')->select('created_by as user_id', 'lead_id')->whereBetween('created_at', [$from, $to]));
        $worked = $scope(DB::query()->fromSub($activity, 'activity')->whereNotNull('user_id')->whereNotNull('lead_id'), 'user_id')
            ->selectRaw('user_id, COUNT(DISTINCT lead_id) as total')->groupBy('user_id')->pluck('total', 'user_id');

        // ---- Calls in the period ---------------------------------------------
        $calls = $scope(CallLog::query()->whereNotNull('lead_id')->whereNull('call_management_entry_id')
            ->whereBetween('started_at', [$from, $to]), 'user_id')->toBase()
            ->selectRaw('user_id, COUNT(*) as calls')
            ->selectRaw('SUM(CASE WHEN connected_at IS NOT NULL THEN 1 ELSE 0 END) as connected')
            ->selectRaw('SUM(CASE WHEN connected_at IS NOT NULL THEN duration ELSE 0 END) as talk_seconds')
            ->selectRaw('COUNT(DISTINCT lead_id) as leads_called')
            ->selectRaw('SUM(CASE WHEN feedback_status_id IS NULL THEN 1 ELSE 0 END) as no_remark')
            ->groupBy('user_id')->get()->keyBy('user_id');

        // ---- Tasks assigned to the user, due in the period ---------------------
        $tasks = $scope(LeadTask::query()->whereBetween('date', [$from->toDateString(), $to->toDateString()]), 'assigned_to')->toBase()
            ->selectRaw('assigned_to as user_id, COUNT(*) as due')
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN status = 'completed' AND (completed_at IS NULL OR DATE(completed_at) <= date) THEN 1 ELSE 0 END) as on_time")
            ->selectRaw("SUM(CASE WHEN status != 'completed' THEN 1 ELSE 0 END) as pending")
            ->selectRaw("SUM(CASE WHEN status != 'completed' AND date < ? THEN 1 ELSE 0 END) as overdue", [$today])
            ->selectRaw('SUM(CASE WHEN kind = ? THEN 1 ELSE 0 END) as follow_ups', [LeadTask::KIND_FOLLOW_UP])
            ->selectRaw("SUM(CASE WHEN kind = ? AND status = 'completed' THEN 1 ELSE 0 END) as follow_ups_done", [LeadTask::KIND_FOLLOW_UP])
            ->groupBy('assigned_to')->get()->keyBy('user_id');

        // Tasks the user created (for anyone, incl. themselves) in the period.
        $tasksCreated = $scope(LeadTask::query()->whereBetween('created_at', [$from, $to]), 'created_by')->toBase()
            ->selectRaw('created_by as user_id, COUNT(*) as total')->groupBy('created_by')->pluck('total', 'user_id');

        // ---- Notes & drafts written in the period -----------------------------
        $notes = $scope(LeadNote::query()->whereBetween('created_at', [$from, $to]), 'created_by')->toBase()
            ->selectRaw('created_by as user_id')
            ->selectRaw('SUM(CASE WHEN type = ? THEN 1 ELSE 0 END) as notes', [LeadNote::TYPE_NOTE])
            ->selectRaw('SUM(CASE WHEN type != ? THEN 1 ELSE 0 END) as drafts', [LeadNote::TYPE_NOTE])
            ->selectRaw('SUM(CASE WHEN type != ? AND approved_at IS NOT NULL THEN 1 ELSE 0 END) as drafts_approved', [LeadNote::TYPE_NOTE])
            ->groupBy('created_by')->get()->keyBy('user_id');

        $opportunities = $scope(LeadOpportunity::query()->whereBetween('created_at', [$from, $to]), 'created_by')->toBase()
            ->selectRaw('created_by as user_id, COUNT(*) as total')->groupBy('created_by')->pluck('total', 'user_id');

        // ---- Last activity (lifetime) ----------------------------------------
        $lastCall = $scope(CallLog::query()->whereNotNull('lead_id'), 'user_id')->toBase()
            ->selectRaw('user_id, MAX(started_at) as at')->groupBy('user_id')->pluck('at', 'user_id');
        $lastTask = $scope(LeadTask::query()->whereNotNull('completed_at'), 'assigned_to')->toBase()
            ->selectRaw('assigned_to as user_id, MAX(completed_at) as at')->groupBy('assigned_to')->pluck('at', 'user_id');
        $lastNote = $scope(LeadNote::query(), 'created_by')->toBase()
            ->selectRaw('created_by as user_id, MAX(created_at) as at')->groupBy('created_by')->pluck('at', 'user_id');

        // ---- One row per user ---------------------------------------------------
        $ids = collect()
            ->merge($leadStats->keys())->merge($worked->keys())->merge($calls->keys())
            ->merge($tasks->keys())->merge($tasksCreated->keys())->merge($notes->keys())
            ->filter()->map(fn ($id) => (int) $id)->unique();
        $users = User::with('roles:id,name')->whereIn('id', $ids)
            ->whereDoesntHave('roles', fn ($q) => $q->whereIn('id', config('constants.customer_roles')))
            ->get(['id', 'name', 'active'])->keyBy('id');

        $rows = $users->map(function (User $user) use ($leadStats, $untouched, $worked, $calls, $tasks, $tasksCreated, $notes, $opportunities, $lastCall, $lastTask, $lastNote) {
            $id = $user->id;
            $lead = $leadStats[$id] ?? null;
            $call = $calls[$id] ?? null;
            $task = $tasks[$id] ?? null;
            $note = $notes[$id] ?? null;

            $row = [
                'id' => $id,
                'name' => $user->name,
                'role' => $user->roles->pluck('name')->implode(', '),
                'active' => $user->active === 'Y',
                'assigned' => (int) ($lead->assigned ?? 0),
                'new_leads' => (int) ($lead->new_leads ?? 0),
                'converted' => (int) ($lead->converted ?? 0),
                'untouched' => (int) ($untouched[$id] ?? 0),
                'worked' => (int) ($worked[$id] ?? 0),
                'calls' => (int) ($call->calls ?? 0),
                'connected' => (int) ($call->connected ?? 0),
                'talk_seconds' => (int) ($call->talk_seconds ?? 0),
                'leads_called' => (int) ($call->leads_called ?? 0),
                'no_remark' => (int) ($call->no_remark ?? 0),
                'tasks_created' => (int) ($tasksCreated[$id] ?? 0),
                'tasks_due' => (int) ($task->due ?? 0),
                'tasks_completed' => (int) ($task->completed ?? 0),
                'tasks_on_time' => (int) ($task->on_time ?? 0),
                'tasks_pending' => (int) ($task->pending ?? 0),
                'tasks_overdue' => (int) ($task->overdue ?? 0),
                'follow_ups' => (int) ($task->follow_ups ?? 0),
                'follow_ups_done' => (int) ($task->follow_ups_done ?? 0),
                'notes' => (int) ($note->notes ?? 0),
                'drafts' => (int) ($note->drafts ?? 0),
                'drafts_approved' => (int) ($note->drafts_approved ?? 0),
                'opportunities' => (int) ($opportunities[$id] ?? 0),
                'last_activity' => collect([$lastCall[$id] ?? null, $lastTask[$id] ?? null, $lastNote[$id] ?? null])->filter()->max(),
            ];

            return $row + $this->score($row);
        })->sortByDesc(fn ($row) => [$row['score'] ?? -1, $row['worked']])->values();

        if ($request->input('export') === 'csv') {
            return $this->csv('lead-emp-performance-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv', [
                'User', 'Role', 'Leads Assigned', 'New Leads (period)', 'Leads Worked (period)', 'Untouched Leads', 'Converted',
                'Calls', 'Connected', 'Connect %', 'Talk Time', 'Leads Called', 'Calls Without Remark',
                'Tasks Created', 'Tasks Due', 'Tasks Completed', 'Completed On Time', 'Pending', 'Overdue', 'Completion %',
                'Follow-ups', 'Follow-ups Done', 'Notes', 'Drafts', 'Drafts Approved', 'Opportunities', 'Score', 'Grade', 'Last Activity',
            ], $rows->map(fn ($r) => [
                $r['name'], $r['role'], $r['assigned'], $r['new_leads'], $r['worked'], $r['untouched'], $r['converted'],
                $r['calls'], $r['connected'], $r['connect_rate'] ?? '', $this->duration($r['talk_seconds']), $r['leads_called'], $r['no_remark'],
                $r['tasks_created'], $r['tasks_due'], $r['tasks_completed'], $r['tasks_on_time'], $r['tasks_pending'], $r['tasks_overdue'], $r['completion_rate'] ?? '',
                $r['follow_ups'], $r['follow_ups_done'], $r['notes'], $r['drafts'], $r['drafts_approved'], $r['opportunities'],
                $r['score'] ?? '', $r['grade'], $r['last_activity'] ? Carbon::parse($r['last_activity'])->format('d-m-Y h:i A') : '',
            ]));
        }

        $totals = [
            'users' => $rows->count(),
            'assigned' => $rows->sum('assigned'),
            'worked' => $rows->sum('worked'),
            'untouched' => $rows->sum('untouched'),
            'calls' => $rows->sum('calls'),
            'connected' => $rows->sum('connected'),
            'tasks_created' => $rows->sum('tasks_created'),
            'tasks_due' => $rows->sum('tasks_due'),
            'tasks_completed' => $rows->sum('tasks_completed'),
            'tasks_overdue' => $rows->sum('tasks_overdue'),
            'avg_score' => ($scored = $rows->whereNotNull('score'))->count() ? (int) round($scored->avg('score')) : null,
        ];

        return view('reports.lead-reports.performance', [
            'rows' => $rows, 'totals' => $totals, 'from' => $from, 'to' => $to,
            'userId' => $userId, 'filterUsers' => $this->filterUsers($teamIds), 'weights' => self::WEIGHTS,
        ]);
    }

    // =========================================================================
    // Lead Tracker Report
    // =========================================================================

    public function tracker(Request $request)
    {
        $this->authorizeReport();
        $teamIds = $this->teamIds();
        $userId = $this->userFilter($request, $teamIds);
        $from = $this->date($request->input('from'))?->startOfDay();
        $to = $this->date($request->input('to'))?->endOfDay();
        if ($from && $to && $from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }
        $dateBy = $request->input('date_by') === 'created' ? 'created' : 'activity';
        $activityFilter = in_array($request->input('activity'), ['worked', 'not_worked', 'idle', 'overdue'], true) ? $request->input('activity') : null;
        $today = now()->toDateString();
        $idleSince = now()->subDays(7);

        $leads = Lead::query()
            ->with(['assign_user:id,name', 'status_is:id,display_name,status_name'])
            ->when($teamIds !== null, fn ($q) => $q->where(fn ($s) => $s->whereIn('assign_to', $teamIds)->orWhereIn('created_by', $teamIds)))
            ->when($userId, fn ($q) => $q->where('assign_to', $userId))
            ->when($request->input('assigned') === 'unassigned', fn ($q) => $q->whereNull('assign_to'))
            ->when($request->input('assigned') === 'assigned', fn ($q) => $q->whereNotNull('assign_to'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', (int) $request->status))
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = trim($request->search);
                $q->where(fn ($s) => $s->where('company_name', 'like', "%{$search}%")->orWhere('external_lead_id', 'like', "%{$search}%"));
            });

        // Date range: leads created in it, or leads that had any activity in it.
        if ($from || $to) {
            $between = fn ($q, string $column) => $q
                ->when($from, fn ($q) => $q->where($column, '>=', $from))
                ->when($to, fn ($q) => $q->where($column, '<=', $to));
            if ($dateBy === 'created') {
                $between($leads, 'leads.created_at');
            } else {
                $leads->where(fn ($s) => $s
                    ->whereHas('callLogs', fn ($q) => $between($q, 'started_at'))
                    ->orWhereHas('tasks', fn ($q) => $between($q, 'completed_at'))
                    ->orWhereHas('tasks', fn ($q) => $between($q, 'created_at'))
                    ->orWhereHas('notes', fn ($q) => $between($q, 'created_at'))
                    ->orWhereHas('drafts', fn ($q) => $between($q, 'created_at')));
            }
        }

        if ($activityFilter === 'not_worked') {
            $this->untouched($leads);
        } elseif ($activityFilter === 'worked') {
            $this->worked($leads);
        } elseif ($activityFilter === 'idle') {
            // Worked before, but nothing in the last 7 days.
            $this->worked($leads);
            $leads->whereDoesntHave('callLogs', fn ($q) => $q->where('started_at', '>=', $idleSince))
                ->whereDoesntHave('tasks', fn ($q) => $q->where('completed_at', '>=', $idleSince))
                ->whereDoesntHave('notes', fn ($q) => $q->where('created_at', '>=', $idleSince));
        } elseif ($activityFilter === 'overdue') {
            $leads->whereHas('tasks', fn ($q) => $q->where('status', '!=', 'completed')->where('date', '<', $today));
        }

        // KPI strip (same filters, before paging).
        $summaryBase = (clone $leads)->setEagerLoads([]);
        $summary = [
            'leads' => (clone $summaryBase)->count(),
            'worked' => $this->worked(clone $summaryBase)->count(),
            'untouched' => $this->untouched(clone $summaryBase)->count(),
            'overdue' => (clone $summaryBase)->whereHas('tasks', fn ($q) => $q->where('status', '!=', 'completed')->where('date', '<', $today))->count(),
            'converted' => (clone $summaryBase)->whereNotNull('customer_id')->count(),
        ];

        $leads->withCount([
            'contacts',
            'callLogs as calls_count',
            'callLogs as connected_count' => fn ($q) => $q->whereNotNull('connected_at'),
            'tasks as tasks_count',
            'tasks as tasks_completed_count' => fn ($q) => $q->where('status', 'completed'),
            'tasks as tasks_pending_count' => fn ($q) => $q->where('status', '!=', 'completed'),
            'tasks as tasks_overdue_count' => fn ($q) => $q->where('status', '!=', 'completed')->where('date', '<', $today),
            'tasks as follow_ups_count' => fn ($q) => $q->where('kind', LeadTask::KIND_FOLLOW_UP),
            'notes as notes_count',
            'drafts as drafts_count',
            'opportunities',
        ])
            ->withMax('callLogs as last_call_at', 'started_at')
            ->withMax('tasks as last_task_done_at', 'completed_at')
            ->withMax('notes as last_note_at', 'created_at')
            ->withMin(['tasks as next_task_date' => fn ($q) => $q->where('status', '!=', 'completed')], 'date');

        $sort = $request->input('sort');
        match ($sort) {
            'calls' => $leads->orderByDesc('calls_count'),
            'tasks' => $leads->orderByDesc('tasks_count'),
            'overdue' => $leads->orderByDesc('tasks_overdue_count'),
            'company' => $leads->orderBy('company_name'),
            'recent' => $leads->orderByRaw("GREATEST(COALESCE(last_call_at, '1970-01-01'), COALESCE(last_task_done_at, '1970-01-01'), COALESCE(last_note_at, '1970-01-01')) DESC"),
            default => $leads->orderByDesc('leads.id'),
        };

        $typeNames = Status::where('module', 'LeadStatus')->orderBy('id')->pluck('display_name', 'id');
        $lastCallOutcome = fn (Lead $lead) => $lead->callLogs()->with('feedbackStatus:id,display_name,status_name,module')->latest('started_at')->first();

        $mapRow = function (Lead $lead) use ($typeNames) {
            $last = collect([$lead->last_call_at, $lead->last_task_done_at, $lead->last_note_at])->filter()->max();

            return [
                'id' => $lead->id,
                'company' => $lead->company_name,
                'code' => $lead->external_lead_id,
                'assignee' => $lead->assign_user?->name,
                'status' => (int) $lead->status === 0 ? 'Pending' : ($lead->status_is?->display_name ?? $typeNames[$lead->status] ?? '—'),
                'source' => $lead->lead_source,
                'converted' => (bool) $lead->customer_id,
                'created_at' => $lead->created_at,
                'contacts' => (int) $lead->contacts_count,
                'calls' => (int) $lead->calls_count,
                'connected' => (int) $lead->connected_count,
                'tasks' => (int) $lead->tasks_count,
                'tasks_completed' => (int) $lead->tasks_completed_count,
                'tasks_pending' => (int) $lead->tasks_pending_count,
                'tasks_overdue' => (int) $lead->tasks_overdue_count,
                'follow_ups' => (int) $lead->follow_ups_count,
                'notes' => (int) $lead->notes_count,
                'drafts' => (int) $lead->drafts_count,
                'opportunities' => (int) $lead->opportunities_count,
                'next_task' => $lead->next_task_date,
                'last_call_at' => $lead->last_call_at,
                'last_activity' => $last ? Carbon::parse($last) : null,
            ];
        };

        if ($request->input('export') === 'csv') {
            $rows = $leads->limit(20000)->get()->map($mapRow);

            return $this->csv('lead-tracker-'.now()->format('Ymd-His').'.csv', [
                'Lead ID', 'Company', 'Assigned To', 'Lead Type', 'Source', 'Converted', 'Created',
                'Contacts', 'Calls', 'Connected', 'Tasks', 'Tasks Completed', 'Tasks Pending', 'Tasks Overdue', 'Follow-ups',
                'Notes', 'Drafts', 'Opportunities', 'Next Task Due', 'Last Call', 'Last Activity',
            ], $rows->map(fn ($r) => [
                $r['code'], $r['company'], $r['assignee'] ?? 'Unassigned', $r['status'], $r['source'], $r['converted'] ? 'Yes' : 'No',
                $r['created_at']?->format('d-m-Y'),
                $r['contacts'], $r['calls'], $r['connected'], $r['tasks'], $r['tasks_completed'], $r['tasks_pending'], $r['tasks_overdue'], $r['follow_ups'],
                $r['notes'], $r['drafts'], $r['opportunities'],
                $r['next_task'] ? Carbon::parse($r['next_task'])->format('d-m-Y') : '',
                $r['last_call_at'] ? Carbon::parse($r['last_call_at'])->format('d-m-Y h:i A') : '',
                $r['last_activity']?->format('d-m-Y h:i A') ?? '',
            ]));
        }

        $paginator = $leads->paginate(min(200, max(10, (int) $request->input('per_page', 50))))->withQueryString();
        $rows = $paginator->getCollection()->map(function (Lead $lead) use ($mapRow, $lastCallOutcome) {
            $row = $mapRow($lead);
            $call = $row['calls'] ? $lastCallOutcome($lead) : null;
            $row['last_outcome'] = $call?->feedbackStatus?->module === Status::MODULE_LEAD_CALL_FEEDBACK
                ? ($call->feedbackStatus->display_name ?: $call->feedbackStatus->status_name)
                : ($call ? ($call->connected_at ? 'Connected' : 'Not connected') : null);

            return $row;
        });

        return view('reports.lead-reports.tracker', [
            'rows' => $rows, 'paginator' => $paginator, 'summary' => $summary,
            'from' => $from, 'to' => $to, 'dateBy' => $dateBy, 'activity' => $activityFilter,
            'userId' => $userId, 'filterUsers' => $this->filterUsers($teamIds), 'types' => $typeNames,
        ]);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function authorizeReport(): void
    {
        $user = Auth::user();
        abort_unless($user && ($user->hasRole('superadmin') || $user->can(self::PERMISSION)), Response::HTTP_FORBIDDEN, '403 Forbidden');
    }

    /** null = can see everyone; otherwise the ids of the viewer's team (incl. self). */
    private function teamIds(): ?array
    {
        $user = Auth::user();
        if ($user->hasRole('superadmin') || $user->hasRole('Admin')) {
            return null;
        }

        return array_values(array_unique(array_map('intval', array_merge(getUsersReportingToAuth(), [$user->id]))));
    }

    private function userFilter(Request $request, ?array $teamIds): ?int
    {
        $userId = $request->filled('user_id') ? (int) $request->user_id : null;

        return $userId && ($teamIds === null || in_array($userId, $teamIds, true)) ? $userId : null;
    }

    private function filterUsers(?array $teamIds)
    {
        return User::where('active', 'Y')
            ->whereDoesntHave('roles', fn ($q) => $q->whereIn('id', config('constants.customer_roles')))
            ->when($teamIds !== null, fn ($q) => $q->whereIn('id', $teamIds))
            ->orderBy('name')->get(['id', 'name']);
    }

    /** Leads with any work done: a call, a completed task or a note/draft. */
    private function worked($query)
    {
        return $query->where(fn ($s) => $s->has('callLogs')
            ->orWhereHas('tasks', fn ($q) => $q->where('status', 'completed'))
            ->orWhereExists(fn ($q) => $q->from('lead_notes')->whereColumn('lead_notes.lead_id', 'leads.id')->selectRaw('1')));
    }

    /** Leads nobody has worked on yet (opposite of worked()). */
    private function untouched($query)
    {
        return $query->doesntHave('callLogs')
            ->whereDoesntHave('tasks', fn ($q) => $q->where('status', 'completed'))
            ->whereNotExists(fn ($q) => $q->from('lead_notes')->whereColumn('lead_notes.lead_id', 'leads.id')->selectRaw('1'));
    }

    /**
     * Performance score 0-100 = weighted average of the parts that have data:
     * task completion, on-time completion, lead coverage, call connect rate.
     */
    private function score(array $row): array
    {
        $pct = fn ($part, $whole) => $whole > 0 ? round($part * 100 / $whole) : null;
        $parts = [
            'completion' => $pct($row['tasks_completed'], $row['tasks_due']),
            'on_time' => $pct($row['tasks_on_time'], $row['tasks_completed']),
            'coverage' => $pct($row['assigned'] - $row['untouched'], $row['assigned']),
            'connect' => $pct($row['connected'], $row['calls']),
        ];
        $weight = 0;
        $sum = 0;
        foreach ($parts as $key => $value) {
            if ($value !== null) {
                $weight += self::WEIGHTS[$key];
                $sum += $value * self::WEIGHTS[$key];
            }
        }
        $score = $weight > 0 ? (int) round($sum / $weight) : null;
        $grade = match (true) {
            $score === null => 'No data',
            $score >= 80 => 'Excellent',
            $score >= 60 => 'Good',
            $score >= 40 => 'Average',
            default => 'Needs attention',
        };

        return [
            'completion_rate' => $parts['completion'],
            'on_time_rate' => $parts['on_time'],
            'coverage_rate' => $parts['coverage'],
            'connect_rate' => $parts['connect'],
            'score' => $score,
            'grade' => $grade,
        ];
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function range(Request $request, Carbon $defaultFrom): array
    {
        $to = ($this->date($request->input('to')) ?? now())->copy()->endOfDay();
        $from = ($this->date($request->input('from')) ?? $defaultFrom)->copy()->startOfDay();
        if ($from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        return [$from, $to];
    }

    private function date($value): ?Carbon
    {
        if (! $value) {
            return null;
        }
        try {
            return Carbon::createFromFormat('Y-m-d', $value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function duration(int $seconds): string
    {
        return sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }

    private function csv(string $filename, array $header, $rows)
    {
        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows names correctly
            fputcsv($out, $header);
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
