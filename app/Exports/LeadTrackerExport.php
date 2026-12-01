<?php

namespace App\Exports;

use App\Models\Lead;
use App\Services\LeadTracker;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Lead Tracker export (xlsx), four sheets:
 *  1. Lead Summary      – one row per lead, everything about it.
 *  2. Agent Summary     – per assigned user: how many leads are moving / stuck.
 *  3. Activity Timeline – every call, task, draft, note, opportunity, in order.
 *  4. Open Tasks        – every task still open, oldest due first.
 */
class LeadTrackerExport implements WithMultipleSheets
{
    private const HEALTH_COLORS = [
        'In progress' => 'D1FAE5', 'Stuck' => 'FEE2E2', 'Not started' => 'FEF3C7', 'Converted' => 'DBEAFE', 'Closed' => 'E5E7EB',
    ];

    public function __construct(private array $leadIds, private array $filterText = [])
    {
    }

    public function sheets(): array
    {
        $tracker = app(LeadTracker::class);
        $now = now();
        $summary = [];
        $timeline = [];
        $openTasks = [];
        $agents = [];

        foreach (array_chunk($this->leadIds, 200) as $chunk) {
            $leads = Lead::whereIn('id', $chunk)->get()->sortBy(fn ($lead) => array_search($lead->id, $chunk))->values();
            $tracker->load($leads);

            foreach ($leads as $lead) {
                $r = $tracker->build($lead);
                $code = $r['code'] ?: '#'.$r['id'];
                $assignee = $r['assignee'] ?? 'Unassigned';
                $date = fn ($at, $withTime = true) => $at ? Carbon::parse($at)->format($withTime ? 'd-m-Y h:i A' : 'd-m-Y') : '';
                $lastEvent = $r['last_event'];
                $next = $r['next_task'];

                $summary[] = $this->summaryRow($tracker, $lead, $r);

                // Agent summary
                $agent = &$agents[$assignee];
                $agent ??= ['leads' => 0, 'in_progress' => 0, 'stuck' => 0, 'not_started' => 0, 'converted' => 0, 'closed' => 0,
                    'calls' => 0, 'connected' => 0, 'tasks_open' => 0, 'tasks_overdue' => 0, 'no_next' => 0, 'reasons' => []];
                $agent['leads']++;
                $agent[$r['health']]++;
                $agent['calls'] += $r['calls'];
                $agent['connected'] += $r['connected'];
                $agent['tasks_open'] += $r['tasks_open'];
                $agent['tasks_overdue'] += $r['tasks_overdue'];
                $agent['no_next'] += ($r['health'] === 'in_progress' || $r['health'] === 'stuck') && ! $next ? 1 : 0;
                foreach ($r['reasons'] as $reason) {
                    $key = match (true) {
                        str_starts_with($reason, 'Task overdue') => 'Overdue task',
                        str_starts_with($reason, 'No work') => 'No work 7+ days',
                        str_starts_with($reason, 'Not connected') => 'Never connected',
                        str_starts_with($reason, 'Draft') => 'Draft waiting',
                        default => 'Other',
                    };
                    $agent['reasons'][$key] = ($agent['reasons'][$key] ?? 0) + 1;
                }
                unset($agent);

                // Timeline
                foreach ($r['events'] as $event) {
                    $timeline[] = [
                        $code, $r['company'], $assignee,
                        $event['at']->format('d-m-Y'), $event['at']->format('h:i A'),
                        $event['kind'] === 'note_initial' ? 'Note (added with lead)' : $event['type'],
                        $event['by'], $event['detail'], $event['result'], $event['remark'],
                    ];
                }

                // Open tasks
                foreach ($r['open_tasks'] as $task) {
                    $overdueDays = $task->date && Carbon::parse($task->date)->lt($now->copy()->startOfDay()) ? Carbon::parse($task->date)->diffInDays($now->copy()->startOfDay()) : 0;
                    $openTasks[] = [
                        $code, $r['company'], $assignee, $tracker->taskLabel($task), $tracker->clean($task->description),
                        ucfirst((string) $task->priority), ucwords(str_replace('_', ' ', $task->status)),
                        $date($task->date, false), $task->time ? Carbon::parse($task->time)->format('h:i A') : '',
                        $overdueDays ?: '', $task->assignUser?->name, $task->createdby?->name, $date($task->created_at), $r['health_label'],
                    ];
                }
            }
        }

        usort($openTasks, fn ($a, $b) => ((int) $b[9]) <=> ((int) $a[9]));

        $agentRows = collect($agents)->map(fn ($a, $name) => [
            $name, $a['leads'], $a['in_progress'], $a['stuck'], $a['not_started'], $a['converted'], $a['closed'],
            $a['leads'] ? round(($a['leads'] - $a['not_started']) * 100 / $a['leads']).'%' : '',
            $a['calls'], $a['connected'], $a['tasks_open'], $a['tasks_overdue'], $a['no_next'],
            collect($a['reasons'])->sortDesc()->map(fn ($count, $reason) => $reason.': '.$count)->implode("\n"),
        ])->sortByDesc(fn ($row) => $row[3])->values()->all();

        $title = 'Lead Tracker – exported '.$now->format('d M Y h:i A').($this->filterText ? ' – '.implode(' · ', $this->filterText) : '');

        return [
            new LeadTrackerSheet('Lead Summary', $title, [
                'Lead ID', 'Company', 'Website', 'Lead Type', 'Source', 'Assigned To', 'Created By', 'Created On', 'Days Since Created', 'Location', 'Revenue (Cr)',
                'Health', 'Why Stuck / Attention', 'Stage', 'Last Activity On', 'Last Activity', 'Days Since Last Work',
                'Next Step', 'Next Step Due', 'Next Step For', 'Next Step Overdue',
                'Contacts', 'Contact Details', 'Contacts With Phone', 'Contacts Called',
                'Total Calls', 'Connected', 'Not Connected', 'Calls Without Remark', 'Talk Time', 'First Call', 'Last Call', 'Last Call By', 'Last Call Outcome', 'Last Call Remark', 'Call Outcomes',
                'Total Tasks', 'Tasks Completed', 'Tasks Open', 'Tasks Overdue', 'Follow-ups', 'Follow-ups Done', 'Follow-ups Closed', 'Last Completed Task', 'Last Completed On', 'Last Task Remark', 'Open Tasks',
                'Email Drafts', 'LinkedIn Drafts', 'Drafts Approved', 'Drafts Awaiting Approval', 'Drafts Changes Requested', 'Drafts Rejected', 'Last Draft Status', 'Last Draft',
                'Notes', 'Latest Note',
                'Opportunities', 'Opportunity Amount', 'Latest Opportunity',
                'Converted',
            ], $summary, [
                'B' => 32, 'C' => 24, 'J' => 28, 'M' => 42, 'P' => 36, 'R' => 40, 'W' => 44, 'AI' => 30, 'AJ' => 28, 'AR' => 36, 'AT' => 30, 'AU' => 50, 'BC' => 50, 'BE' => 40, 'BH' => 30,
            ], ['L' => self::HEALTH_COLORS], 2),
            new LeadTrackerSheet('Agent Summary', $title, [
                'Assigned To', 'Leads', 'In Progress', 'Stuck', 'Not Started', 'Converted', 'Closed', 'Started %',
                'Calls', 'Connected', 'Open Tasks', 'Overdue Tasks', 'Active Leads Without Next Step', 'Where Stuck',
            ], $agentRows, ['A' => 26, 'N' => 40], [], 1),
            new LeadTrackerSheet('Activity Timeline', $title, [
                'Lead ID', 'Company', 'Assigned To', 'Date', 'Time', 'Activity', 'By', 'Details', 'Result / Status', 'Remark',
            ], $timeline, ['B' => 30, 'F' => 26, 'H' => 60, 'I' => 22, 'J' => 40], [], 2),
            new LeadTrackerSheet('Open Tasks', $title, [
                'Lead ID', 'Company', 'Lead Assigned To', 'Task Type', 'Task', 'Priority', 'Status', 'Due Date', 'Due Time', 'Overdue Days',
                'Task For', 'Created By', 'Created On', 'Lead Health',
            ], $openTasks, ['B' => 30, 'E' => 50], ['N' => self::HEALTH_COLORS], 2),
        ];
    }

    /** One "Lead Summary" row (same order as the headings). */
    public function summaryRow(LeadTracker $tracker, Lead $lead, array $r): array
    {
        $now = now();
        $code = $r['code'] ?: '#'.$r['id'];
        $assignee = $r['assignee'] ?? 'Unassigned';
        $date = fn ($at, $withTime = true) => $at ? Carbon::parse($at)->format($withTime ? 'd-m-Y h:i A' : 'd-m-Y') : '';
        $lastEvent = $r['last_event'];
        $next = $r['next_task'];

        return [
                $code, $r['company'], $lead->company_url, $r['type'], $lead->lead_source, $assignee, $r['created_by'],
                $date($lead->created_at, false), $lead->created_at ? $lead->created_at->diffInDays($now) : '',
                $tracker->clean($lead->location_address), $lead->revenue_rs_cr,

                $r['health_label'],
                implode("\n", array_merge($r['reasons'], $r['hints'])),
                $r['stage'].'. '.$r['stage_label'],
                $lastEvent ? $date($lastEvent['at']) : '',
                $lastEvent ? $lastEvent['type'].($lastEvent['result'] ? ' – '.$lastEvent['result'] : '').($lastEvent['by'] ? ' (by '.$lastEvent['by'].')' : '') : 'No activity',
                $r['last_work_at'] ? $r['last_work_at']->diffInDays($now) : '',

                $next ? $tracker->taskLabel($next).': '.$tracker->clean($next->description) : 'No next step planned',
                $next && $next->date ? $date($next->date.' '.($next->time ?: '00:00'), (bool) $next->time) : '',
                $next?->assignUser?->name,
                $next ? ($r['next_overdue'] ? 'Yes' : 'No') : '',

                $r['contacts']->count(),
                $r['contacts']->map(fn ($c) => collect([$c->name, $c->title, $c->phone_number, $c->email])->filter()->implode(' | '))->implode("\n"),
                $r['dialable'],
                $r['contacts_called'],

                $r['calls'], $r['connected'], $r['calls'] - $r['connected'], $r['no_remark'], $tracker->duration($r['talk_seconds']),
                $r['first_call'] ? $date($r['first_call']->started_at) : '',
                $r['last_call'] ? $date($r['last_call']->started_at) : '',
                $r['last_call']?->user?->name,
                $r['last_outcome'],
                $r['last_call'] ? $tracker->clean($r['last_call']->remark) : '',
                $r['outcomes']->map(fn ($count, $label) => $label.': '.$count)->implode("\n"),

                $r['tasks'], $r['tasks_completed'], $r['tasks_open'], $r['tasks_overdue'],
                $r['follow_ups'], $r['follow_ups_done'], $r['follow_ups_stopped'] ? 'Yes' : 'No',
                $r['last_completed_task'] ? $tracker->taskLabel($r['last_completed_task']).': '.$tracker->clean($r['last_completed_task']->description) : '',
                $r['last_completed_task'] ? $date($r['last_completed_task']->completed_at) : '',
                $r['last_completed_task'] ? $tracker->clean($r['last_completed_task']->remark) : '',
                $r['open_tasks']->map(fn ($t) => $tracker->taskLabel($t).': '.$tracker->clean($t->description, 80).' – due '.$date($t->date, false).' ('.($t->assignUser?->name ?? '—').')')->implode("\n"),

                $r['email_drafts'], $r['linkedin_drafts'], $r['drafts_approved'], $r['drafts_waiting'], $r['drafts_changes'], $r['drafts_rejected'],
                $r['last_draft'] ? ucwords(str_replace('_', ' ', $r['last_draft']->draftState())) : '',
                $r['last_draft'] ? $tracker->clean($r['last_draft']->note, 500) : '',

                $r['notes'],
                $r['last_note'] ? $tracker->clean($r['last_note']->note, 500) : '',

                $r['opportunities'], $r['opportunity_amount'] ?: '',
                $r['last_opportunity'] ? trim(($r['last_opportunity']->type ?: 'Opportunity').' · '.($r['last_opportunity']->status ?: '—').' · '.(int) $r['last_opportunity']->confidence.'%') : '',

                $r['converted'] ? 'Yes' : 'No',
        ];
    }
}
