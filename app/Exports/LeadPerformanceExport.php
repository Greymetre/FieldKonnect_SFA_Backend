<?php

namespace App\Exports;

use App\Models\CallLog;
use App\Models\Lead;
use App\Models\LeadNote;
use App\Models\LeadTask;
use App\Models\Status;
use App\Services\LeadTracker;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Lead Emp Performance export (xlsx):
 *  1. Performance Summary – one row per user: score + its parts, lead health,
 *                           calls, tasks, drafts, where they are stuck.
 *  2. Daily Activity      – per user per day: calls, connects, tasks, drafts.
 *  3. Call Outcomes       – per user, how their calls ended.
 *  4. Stuck Leads         – every stuck lead of each user, with the reason and next step.
 *  5. Tasks               – every task due in the period: on time, late, overdue.
 */
class LeadPerformanceExport implements WithMultipleSheets
{
    private const GRADE_COLORS = [
        'Excellent' => 'D1FAE5', 'Good' => 'DBEAFE', 'Average' => 'FEF3C7', 'Needs attention' => 'FEE2E2', 'No data' => 'E5E7EB',
    ];

    /**
     * @param  Collection  $rows     rows built by LeadReportController::performance()
     * @param  array|null  $teamIds  null = every user
     */
    public function __construct(
        private Collection $rows,
        private Carbon $from,
        private Carbon $to,
        private ?array $teamIds,
        private ?int $userId,
        private array $weights,
        private array $filterText = [],
    ) {
    }

    /** Limit a query to the users in this report. */
    private function scope($query, string $column)
    {
        return $query
            ->when($this->teamIds !== null, fn ($q) => $q->whereIn($column, $this->teamIds))
            ->when($this->userId, fn ($q) => $q->where($column, $this->userId));
    }

    public function sheets(): array
    {
        $tracker = app(LeadTracker::class);
        $names = $this->rows->pluck('name', 'id');
        $nameOf = fn ($id) => $names[$id] ?? \App\Models\User::whereKey($id)->value('name') ?? 'User #'.$id;
        $fmtDate = fn ($at, $time = true) => $at ? Carbon::parse($at)->format($time ? 'd-m-Y h:i A' : 'd-m-Y') : '';
        $pct = fn ($part, $whole) => $whole > 0 ? round($part * 100 / $whole).'%' : '';
        $today = now()->startOfDay();
        [$from, $to] = [$this->from, $this->to];

        // ---- Lead health per assignee (same rules as Lead Tracker) -------------
        $health = [];
        foreach (array_keys(LeadTracker::HEALTH) as $key) {
            $tracker->applyHealth($this->scope(Lead::query()->whereNotNull('leads.assign_to'), 'leads.assign_to'), $key)
                ->toBase()->selectRaw('leads.assign_to as user_id, COUNT(*) as total')->groupBy('leads.assign_to')
                ->pluck('total', 'user_id')
                ->each(function ($total, $userId) use (&$health, $key) {
                    $health[$userId][$key] = (int) $total;
                });
        }

        // ---- Stuck leads with reasons ------------------------------------------
        $stuckRows = [];
        $stuckReasons = [];
        $stuckIds = $tracker->applyHealth($this->scope(Lead::query()->whereNotNull('leads.assign_to'), 'leads.assign_to'), 'stuck')
            ->orderBy('leads.assign_to')->orderBy('leads.company_name')->limit(5000)->pluck('leads.id')->all();
        foreach (array_chunk($stuckIds, 200) as $chunk) {
            $leads = Lead::whereIn('id', $chunk)->get()->sortBy(fn ($lead) => array_search($lead->id, $chunk))->values();
            $tracker->load($leads);
            foreach ($leads as $lead) {
                $r = $tracker->build($lead);
                $event = $r['last_event'];
                $next = $r['next_task'];
                foreach ($r['reasons'] as $reason) {
                    $key = match (true) {
                        str_starts_with($reason, 'Task overdue') => 'Overdue task',
                        str_starts_with($reason, 'No work') => 'No work 7+ days',
                        str_starts_with($reason, 'Not connected') => 'Never connected',
                        str_starts_with($reason, 'Draft') => 'Draft waiting',
                        default => 'Other',
                    };
                    $stuckReasons[$lead->assign_to][$key] = ($stuckReasons[$lead->assign_to][$key] ?? 0) + 1;
                }
                $stuckRows[] = [
                    $r['assignee'], $r['code'] ?: '#'.$r['id'], $r['company'], $r['type'], $r['stage'].'. '.$r['stage_label'],
                    implode("\n", array_merge($r['reasons'], $r['hints'])),
                    $event ? $fmtDate($event['at']) : '',
                    $event ? $event['type'].($event['result'] ? ' – '.$event['result'] : '').($event['by'] ? ' (by '.$event['by'].')' : '') : '',
                    $r['last_work_at'] ? $r['last_work_at']->diffInDays(now()) : '',
                    $next ? $tracker->taskLabel($next).': '.$tracker->clean($next->description) : 'No next step planned',
                    $next ? $fmtDate($next->date, false) : '',
                    $r['calls'], $r['connected'], $r['tasks_open'], $r['tasks_overdue'],
                ];
            }
        }

        // ---- Daily activity ----------------------------------------------------
        $daily = [];
        $put = function ($rows, array $fields) use (&$daily) {
            foreach ($rows as $row) {
                if (! $row->user_id || ! $row->day) {
                    continue;
                }
                foreach ($fields as $field) {
                    $daily[$row->user_id][$row->day][$field] = (int) $row->{$field};
                }
            }
        };
        $put($this->scope(CallLog::query()->whereNotNull('lead_id')->whereNull('call_management_entry_id')->whereBetween('started_at', [$from, $to]), 'user_id')->toBase()
            ->selectRaw('user_id, DATE(started_at) as day, COUNT(*) as calls')
            ->selectRaw('SUM(CASE WHEN connected_at IS NOT NULL THEN 1 ELSE 0 END) as connected')
            ->selectRaw('SUM(CASE WHEN connected_at IS NOT NULL THEN duration ELSE 0 END) as talk')
            ->selectRaw('COUNT(DISTINCT lead_id) as leads_called')
            ->groupBy('user_id', 'day')->get(), ['calls', 'connected', 'talk', 'leads_called']);
        $put($this->scope(LeadTask::query()->whereBetween('completed_at', [$from, $to]), 'assigned_to')->toBase()
            ->selectRaw('assigned_to as user_id, DATE(completed_at) as day, COUNT(*) as tasks_done')
            ->groupBy('assigned_to', 'day')->get(), ['tasks_done']);
        $put($this->scope(LeadTask::query()->whereBetween('created_at', [$from, $to]), 'created_by')->toBase()
            ->selectRaw('created_by as user_id, DATE(created_at) as day, COUNT(*) as tasks_created')
            ->groupBy('created_by', 'day')->get(), ['tasks_created']);
        $put($this->scope(LeadNote::query()->where('type', '!=', LeadNote::TYPE_NOTE)->whereBetween('created_at', [$from, $to]), 'created_by')->toBase()
            ->selectRaw('created_by as user_id, DATE(created_at) as day, COUNT(*) as drafts')
            ->groupBy('created_by', 'day')->get(), ['drafts']);
        $activity = DB::table('call_logs')->selectRaw('user_id, lead_id, DATE(started_at) as day')
            ->whereNotNull('lead_id')->whereNull('call_management_entry_id')->whereBetween('started_at', [$from, $to])
            ->unionAll(DB::table('lead_tasks')->selectRaw('assigned_to as user_id, lead_id, DATE(completed_at) as day')->whereBetween('completed_at', [$from, $to]))
            ->unionAll(DB::table('lead_tasks')->selectRaw('created_by as user_id, lead_id, DATE(created_at) as day')->whereBetween('created_at', [$from, $to]))
            ->unionAll(DB::table('lead_notes')->selectRaw('created_by as user_id, lead_id, DATE(created_at) as day')->where('type', '!=', LeadNote::TYPE_NOTE)->whereBetween('created_at', [$from, $to]));
        $put($this->scope(DB::query()->fromSub($activity, 'activity')->whereNotNull('lead_id'), 'user_id')
            ->selectRaw('user_id, day, COUNT(DISTINCT lead_id) as leads_worked')->groupBy('user_id', 'day')->get(), ['leads_worked']);

        $dailyRows = [];
        $activeDays = [];
        foreach ($daily as $userId => $days) {
            ksort($days);
            $activeDays[$userId] = count($days);
            foreach ($days as $day => $d) {
                $calls = $d['calls'] ?? 0;
                $dailyRows[] = [
                    $nameOf($userId), Carbon::parse($day)->format('d-m-Y'), Carbon::parse($day)->format('D'),
                    $d['leads_worked'] ?? 0, $calls, $d['connected'] ?? 0, $pct($d['connected'] ?? 0, $calls), $tracker->duration($d['talk'] ?? 0), $d['leads_called'] ?? 0,
                    $d['tasks_done'] ?? 0, $d['tasks_created'] ?? 0, $d['drafts'] ?? 0,
                ];
            }
        }
        usort($dailyRows, fn ($a, $b) => [$a[0], Carbon::createFromFormat('d-m-Y', $a[1])] <=> [$b[0], Carbon::createFromFormat('d-m-Y', $b[1])]);

        // ---- Call outcomes -----------------------------------------------------
        $statuses = Status::whereIn('id', $this->scope(CallLog::query()->whereNotNull('lead_id')->whereNull('call_management_entry_id')->whereBetween('started_at', [$from, $to]), 'user_id')
            ->whereNotNull('feedback_status_id')->distinct()->pluck('feedback_status_id'))->get()->keyBy('id');
        $outcomes = [];
        $this->scope(CallLog::query()->whereNotNull('lead_id')->whereNull('call_management_entry_id')->whereBetween('started_at', [$from, $to]), 'user_id')->toBase()
            ->selectRaw('user_id, feedback_status_id, (connected_at IS NOT NULL) as is_connected, COUNT(*) as total')
            ->groupBy('user_id', 'feedback_status_id', 'is_connected')->get()
            ->each(function ($row) use (&$outcomes, $statuses) {
                $status = $row->feedback_status_id ? ($statuses[$row->feedback_status_id] ?? null) : null;
                $label = $status && $status->module === Status::MODULE_LEAD_CALL_FEEDBACK
                    ? ($status->display_name ?: $status->status_name)
                    : ($row->is_connected ? 'Connected (no remark)' : 'Not connected');
                $outcomes[$row->user_id][$label] = ($outcomes[$row->user_id][$label] ?? 0) + (int) $row->total;
            });
        $outcomeLabels = collect($outcomes)->flatMap(fn ($o) => array_keys($o))->unique()->sort()->values()->all();
        $outcomeRows = collect($outcomes)->map(fn ($o, $userId) => array_merge(
            [$nameOf($userId), array_sum($o)],
            array_map(fn ($label) => $o[$label] ?? 0, $outcomeLabels)
        ))->sortBy(0)->values()->all();

        // ---- Tasks due in the period -------------------------------------------
        $taskRows = [];
        $this->scope(LeadTask::query()->whereBetween('date', [$from->toDateString(), $to->toDateString()]), 'assigned_to')
            ->with(['lead:id,company_name,external_lead_id', 'assignUser:id,name', 'createdby:id,name'])
            ->orderBy('assigned_to')->orderBy('date')->limit(20000)->get()
            ->each(function (LeadTask $task) use (&$taskRows, $tracker, $fmtDate, $today) {
                $due = $task->date ? Carbon::parse($task->date) : null;
                $done = $task->status === 'completed';
                $doneAt = $task->completed_at;
                $result = match (true) {
                    $done && (! $doneAt || ! $due || $doneAt->copy()->startOfDay()->lte($due)) => 'On time',
                    $done => 'Late by '.$due->diffInDays($doneAt->copy()->startOfDay()).' days',
                    $due && $due->lt($today) => 'Overdue '.$due->diffInDays($today).' days',
                    default => 'Open',
                };
                $taskRows[] = [
                    $task->assignUser?->name, $task->lead?->external_lead_id ?: ($task->lead_id ? '#'.$task->lead_id : ''), $task->lead?->company_name,
                    $tracker->taskLabel($task), $tracker->clean($task->description), ucfirst((string) $task->priority),
                    $task->createdby?->name, $fmtDate($task->created_at),
                    $fmtDate($task->date, false), $task->time ? Carbon::parse($task->time)->format('h:i A') : '',
                    ucwords(str_replace('_', ' ', $task->status)), $fmtDate($doneAt), $result, $tracker->clean($task->remark),
                ];
            });

        // ---- Summary -----------------------------------------------------------
        $summaryRows = $this->rows->values()->map(function ($r, $index) use ($health, $stuckReasons, $activeDays, $pct, $tracker, $fmtDate) {
            $h = $health[$r['id']] ?? [];
            $days = $activeDays[$r['id']] ?? 0;
            $late = $r['tasks_completed'] - $r['tasks_on_time'];

            return [
                $index + 1, $r['name'], $r['role'], $r['active'] ? 'Yes' : 'No',
                $r['score'] ?? '', $r['grade'],
                $r['completion_rate'] !== null ? $r['completion_rate'].'%' : '', $r['on_time_rate'] !== null ? $r['on_time_rate'].'%' : '',
                $r['coverage_rate'] !== null ? $r['coverage_rate'].'%' : '', $r['connect_rate'] !== null ? $r['connect_rate'].'%' : '',

                $r['assigned'], $r['new_leads'], $r['worked'],
                $h['in_progress'] ?? 0, $h['stuck'] ?? 0, $h['not_started'] ?? 0, $h['converted'] ?? 0, $h['closed'] ?? 0,
                collect($stuckReasons[$r['id']] ?? [])->sortDesc()->map(fn ($count, $reason) => $reason.': '.$count)->implode("\n"),

                $days, $r['calls'], $r['connected'], $r['calls'] - $r['connected'], $pct($r['connected'], $r['calls']),
                $tracker->duration($r['talk_seconds']), $r['connected'] ? $tracker->duration(intdiv($r['talk_seconds'], $r['connected'])) : '',
                $r['leads_called'], $r['no_remark'], $days ? round($r['calls'] / $days, 1) : '',

                $r['tasks_created'], $r['tasks_due'], $r['tasks_completed'], $r['tasks_on_time'], max(0, $late), $r['tasks_pending'], $r['tasks_overdue'],
                $r['follow_ups'], $r['follow_ups_done'],

                $r['drafts'], $r['drafts_approved'], $r['notes'], $r['opportunities'],
                $fmtDate($r['last_activity']), $r['last_activity'] ? Carbon::parse($r['last_activity'])->diffInDays(now()) : '',
            ];
        })->all();

        $w = $this->weights;
        $title = 'Lead Emp Performance – '.$from->format('d M Y').' to '.$to->format('d M Y')
            .($this->filterText ? ' – '.implode(' · ', $this->filterText) : '')
            .' – Score = completion '.$w['completion'].'% + on time '.$w['on_time'].'% + coverage '.$w['coverage'].'% + connect '.$w['connect'].'%'
            .' – exported '.now()->format('d M Y h:i A');

        return [
            new LeadTrackerSheet('Performance Summary', $title, [
                'Rank', 'User', 'Role', 'Active', 'Score', 'Grade', 'Task Completion %', 'On-time %', 'Lead Coverage %', 'Call Connect %',
                'Leads Assigned', 'New Leads (period)', 'Leads Worked (period)', 'In Progress', 'Stuck', 'Not Started', 'Converted', 'Closed', 'Where Stuck',
                'Active Days', 'Calls', 'Connected', 'Not Connected', 'Connect %', 'Talk Time', 'Avg Talk / Connected Call', 'Leads Called', 'Calls Without Remark', 'Calls / Active Day',
                'Tasks Created', 'Tasks Due', 'Tasks Completed', 'Completed On Time', 'Completed Late', 'Tasks Pending', 'Tasks Overdue', 'Follow-ups', 'Follow-ups Done',
                'Drafts', 'Drafts Approved', 'Notes', 'Opportunities', 'Last Activity', 'Days Since Last Activity',
            ], $summaryRows, ['B' => 24, 'C' => 18, 'F' => 16, 'S' => 28], ['F' => self::GRADE_COLORS], 2),
            new LeadTrackerSheet('Daily Activity', $title, [
                'User', 'Date', 'Day', 'Leads Worked', 'Calls', 'Connected', 'Connect %', 'Talk Time', 'Leads Called', 'Tasks Completed', 'Tasks Created', 'Drafts',
            ], $dailyRows, ['A' => 24], [], 2),
            new LeadTrackerSheet('Call Outcomes', $title, array_merge(['User', 'Total Calls'], $outcomeLabels), $outcomeRows, ['A' => 24], [], 1),
            new LeadTrackerSheet('Stuck Leads', $title, [
                'Assigned To', 'Lead ID', 'Company', 'Lead Type', 'Stage', 'Why Stuck', 'Last Activity On', 'Last Activity', 'Days Since Last Work',
                'Next Step', 'Next Step Due', 'Calls', 'Connected', 'Open Tasks', 'Overdue Tasks',
            ], $stuckRows, ['A' => 22, 'C' => 30, 'F' => 44, 'H' => 34, 'J' => 40], [], 3),
            new LeadTrackerSheet('Tasks', $title, [
                'Assigned To', 'Lead ID', 'Company', 'Task Type', 'Task', 'Priority', 'Created By', 'Created On', 'Due Date', 'Due Time',
                'Status', 'Completed On', 'Result', 'Remark',
            ], $taskRows, ['A' => 22, 'C' => 30, 'E' => 46, 'M' => 18, 'N' => 34], ['M' => ['On time' => 'D1FAE5', 'Open' => 'DBEAFE', 'Late*' => 'FEF3C7', 'Overdue*' => 'FEE2E2']], 1),
        ];
    }
}
