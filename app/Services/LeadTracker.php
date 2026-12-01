<?php

namespace App\Services;

use App\Models\CallLog;
use App\Models\Lead;
use App\Models\LeadNote;
use App\Models\LeadTask;
use App\Models\Status;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Where each lead stands: progress stage, health (in progress / stuck / not
 * started / converted / closed), why it is stuck, last activity and next step.
 *
 * "Work" on a lead = a call, a completed task, or an email/LinkedIn draft.
 * Plain notes do not count: lead import writes one note on every lead.
 *
 * The SQL scopes below and build() use the same rules, so the KPI counts,
 * the health filter and the rows always agree.
 */
class LeadTracker
{
    /** Worked, but no work in this many days and nothing scheduled ahead. */
    public const IDLE_DAYS = 7;
    /** Draft waiting (approval or changes) longer than this. */
    public const DRAFT_WAIT_DAYS = 2;
    /** This many calls and never connected. */
    public const NO_ANSWER_CALLS = 3;

    public const STAGES = [
        0 => 'Not started',
        1 => 'Calling',
        2 => 'Connected',
        3 => 'Details sent',
        4 => 'Following up',
        5 => 'Opportunity',
        6 => 'Converted',
    ];

    public const HEALTH = [
        'in_progress' => 'In progress',
        'stuck' => 'Stuck',
        'not_started' => 'Not started',
        'converted' => 'Converted',
        'closed' => 'Closed',
    ];

    private ?array $closedIds = null;
    private ?Collection $leadTypes = null;
    private ?Collection $userNames = null;

    // =========================================================================
    // SQL scopes (on a Lead query)
    // =========================================================================

    /** Lead types that mean the lead is finished (rejected / lost / dead ...). */
    public function closedStatusIds(): array
    {
        return $this->closedIds ??= $this->leadTypes()
            ->filter(fn ($status) => preg_match('/reject|lost|dead|junk|closed|not\s*interested|disqualif/i', $status->status_name.' '.$status->display_name))
            ->keys()->map(fn ($id) => (int) $id)->all();
    }

    public function leadTypes(): Collection
    {
        return $this->leadTypes ??= Status::where('module', 'LeadStatus')->orderBy('id')->get(['id', 'status_name', 'display_name'])->keyBy('id');
    }

    public function worked($query)
    {
        return $query->where(fn ($s) => $s->has('callLogs')
            ->orWhereHas('tasks', fn ($q) => $q->where('status', 'completed'))
            ->orWhereHas('drafts'));
    }

    public function notStarted($query)
    {
        return $query->doesntHave('callLogs')
            ->whereDoesntHave('tasks', fn ($q) => $q->where('status', 'completed'))
            ->doesntHave('drafts');
    }

    /** Not converted and not closed. */
    public function open($query)
    {
        $closed = $this->closedStatusIds();

        return $query->whereNull('leads.customer_id')
            ->when($closed, fn ($q) => $q->where(fn ($s) => $s->whereNull('leads.status')->orWhereNotIn('leads.status', $closed)));
    }

    /** The "stuck" rules, as one where-group. */
    public function stuckCondition(): \Closure
    {
        $today = now()->toDateString();
        $idleSince = now()->subDays(self::IDLE_DAYS);
        $draftSince = now()->subDays(self::DRAFT_WAIT_DAYS);

        return fn ($s) => $s
            // 1. An open task is past its due date.
            ->whereHas('tasks', fn ($q) => $q->where('status', '!=', 'completed')->where('date', '<', $today))
            // 2. No work for IDLE_DAYS and nothing scheduled ahead.
            ->orWhere(fn ($q) => $q
                ->whereDoesntHave('callLogs', fn ($c) => $c->where('started_at', '>=', $idleSince))
                ->whereDoesntHave('tasks', fn ($t) => $t->where('completed_at', '>=', $idleSince))
                ->whereDoesntHave('drafts', fn ($d) => $d->where('created_at', '>=', $idleSince))
                ->whereDoesntHave('tasks', fn ($t) => $t->where('status', '!=', 'completed')->where('date', '>=', $today)))
            // 3. Called several times, never connected.
            ->orWhere(fn ($q) => $q->has('callLogs', '>=', self::NO_ANSWER_CALLS)
                ->whereDoesntHave('callLogs', fn ($c) => $c->whereNotNull('connected_at')))
            // 4. A draft has been waiting (approval or changes) too long.
            ->orWhereHas('drafts', fn ($d) => $d->whereNull('approved_at')->whereNull('rejected_at')->where('created_at', '<', $draftSince));
    }

    public function applyHealth($query, ?string $health)
    {
        $closed = $this->closedStatusIds();

        return match ($health) {
            'converted' => $query->whereNotNull('leads.customer_id'),
            'closed' => $query->whereNull('leads.customer_id')->when($closed, fn ($q) => $q->whereIn('leads.status', $closed), fn ($q) => $q->whereRaw('0 = 1')),
            'not_started' => $this->notStarted($this->open($query)),
            'stuck' => $this->worked($this->open($query))->where($this->stuckCondition()),
            'in_progress' => $this->worked($this->open($query))->whereNot($this->stuckCondition()),
            default => $query,
        };
    }

    /** Lead count per health bucket for the same base query. */
    public function healthCounts($base): array
    {
        $counts = ['all' => (clone $base)->count()];
        foreach (array_keys(self::HEALTH) as $health) {
            $counts[$health] = $this->applyHealth(clone $base, $health)->count();
        }

        return $counts;
    }

    // =========================================================================
    // Per-lead detail
    // =========================================================================

    /** Load everything build() needs onto the given leads. */
    public function load(Collection $leads): Collection
    {
        $leads->load([
            'assign_user:id,name',
            'createdby:id,name',
            'contacts:id,lead_id,name,title,phone_number,email',
            'callLogs' => fn ($q) => $q->select(['id', 'lead_id', 'lead_contact_id', 'user_id', 'number', 'direction', 'started_at', 'duration', 'connected_at', 'feedback_status_id', 'remark', 'follow_up_at', 'status'])
                ->with(['user:id,name', 'feedbackStatus:id,display_name,status_name,module'])->orderBy('started_at'),
            'tasks' => fn ($q) => $q->with(['assignUser:id,name', 'createdby:id,name'])->orderBy('created_at'),
            'notes:id,lead_id,type,note,created_by,created_at',
            'drafts' => fn ($q) => $q->select(['id', 'lead_id', 'lead_contact_id', 'type', 'note', 'created_by', 'approved_by', 'approved_at', 'changes_requested_at', 'rejected_at', 'rejected_by', 'rejection_reason', 'created_at'])
                ->orderBy('created_at'),
            'opportunities',
        ]);

        $userIds = $leads->flatMap(fn (Lead $lead) => $lead->drafts->pluck('created_by')
            ->merge($lead->drafts->pluck('approved_by'))->merge($lead->drafts->pluck('rejected_by'))
            ->merge($lead->notes->pluck('created_by'))->merge($lead->opportunities->pluck('created_by')))
            ->filter()->unique();
        $this->userNames = User::whereIn('id', $userIds)->pluck('name', 'id');

        return $leads;
    }

    /** Everything known about one lead (call load() first). */
    public function build(Lead $lead): array
    {
        $now = now();
        $today = $now->copy()->startOfDay();
        $idleSince = $now->copy()->subDays(self::IDLE_DAYS);

        $calls = $lead->callLogs;
        $connected = $calls->whereNotNull('connected_at');
        $tasks = $lead->tasks;
        $completed = $tasks->where('status', 'completed');
        $open = $tasks->where('status', '!=', 'completed')->sortBy(fn ($t) => ($t->date ?? '9999-12-31').' '.($t->time ?? ''));
        $overdue = $open->filter(fn ($t) => $t->date && Carbon::parse($t->date)->lt($today));
        $drafts = $lead->drafts;
        $waitingDrafts = $drafts->filter(fn (LeadNote $d) => ! $d->isDecided());

        $converted = (bool) $lead->customer_id;
        $closed = in_array((int) $lead->status, $this->closedStatusIds(), true);
        $worked = $calls->isNotEmpty() || $completed->isNotEmpty() || $drafts->isNotEmpty();

        // ---- Stage: the furthest step reached -------------------------------
        $stage = match (true) {
            $converted => 6,
            $lead->opportunities->isNotEmpty() => 5,
            $tasks->contains(fn ($t) => $t->kind === LeadTask::KIND_FOLLOW_UP) => 4,
            $drafts->contains(fn ($d) => $d->approved_at) || $completed->contains(fn ($t) => $t->kind === LeadTask::KIND_SEND_DETAILS) => 3,
            $connected->isNotEmpty() => 2,
            $calls->isNotEmpty() => 1,
            default => 0,
        };

        // ---- Events (used for last activity and the timeline sheet) ---------
        $events = $this->events($lead);
        $workEvents = $events->whereIn('kind', ['call', 'task_done', 'draft', 'draft_decision', 'task_created', 'opportunity', 'note']);
        $lastEvent = $workEvents->sortByDesc('at')->first();

        // Last "work" (same signals as the SQL idle rule).
        $lastWork = collect([
            $calls->max('started_at'),
            $completed->max('completed_at'),
            $drafts->max('created_at'),
        ])->filter()->map(fn ($at) => Carbon::parse($at))->max();

        // ---- Why stuck --------------------------------------------------------
        $reasons = [];
        if ($worked && ! $converted && ! $closed) {
            if ($overdue->isNotEmpty()) {
                $oldest = $overdue->sortBy('date')->first();
                $days = Carbon::parse($oldest->date)->diffInDays($today);
                $reasons[] = 'Task overdue '.$days.' '.($days === 1 ? 'day' : 'days').': '.$this->clean($oldest->description, 60)
                    .($overdue->count() > 1 ? ' (+'.($overdue->count() - 1).' more)' : '');
            }
            $hasUpcoming = $open->contains(fn ($t) => $t->date && Carbon::parse($t->date)->gte($today));
            if ($lastWork && $lastWork->lt($idleSince) && ! $hasUpcoming) {
                $reasons[] = 'No work for '.$lastWork->diffInDays($now).' days, nothing planned';
            }
            if ($calls->count() >= self::NO_ANSWER_CALLS && $connected->isEmpty()) {
                $reasons[] = 'Not connected in '.$calls->count().' calls';
            }
            foreach ($waitingDrafts as $draft) {
                if ($draft->created_at && $draft->created_at->lt($now->copy()->subDays(self::DRAFT_WAIT_DAYS))) {
                    $reasons[] = ($draft->needsChanges() ? 'Draft changes pending ' : 'Draft awaiting approval ').$draft->created_at->diffInDays($now).' days';
                    break;
                }
            }
        }

        $health = match (true) {
            $converted => 'converted',
            $closed => 'closed',
            ! $worked => 'not_started',
            count($reasons) > 0 => 'stuck',
            default => 'in_progress',
        };

        // Hints that do not change the health but help the manager.
        $hints = [];
        $lastCall = $calls->last();
        $lastOutcome = $lastCall ? $this->callOutcome($lastCall) : null;
        if ($lastOutcome && stripos($lastOutcome, 'wrong') !== false) {
            $hints[] = 'Last call: wrong number';
        }
        if ($health === 'in_progress' && $open->isEmpty()) {
            $hints[] = 'No next step planned';
        }
        if ($health === 'not_started') {
            $hints[] = $lead->assign_to
                ? 'Assigned '.$lead->created_at?->diffInDays($now).' days ago, no work yet'
                : 'Not assigned to anyone';
            if ($lead->contacts->filter(fn ($c) => trim((string) $c->phone_number) !== '')->isEmpty()) {
                $hints[] = 'No phone number on contacts';
            }
        }

        $next = $open->first();
        $dialable = $lead->contacts->filter(fn ($c) => trim((string) $c->phone_number) !== '');
        $calledContactIds = $calls->pluck('lead_contact_id')->filter()->unique();
        $completedLast = $completed->sortByDesc('completed_at')->first();
        $lastNote = $lead->notes->sortByDesc('created_at')->first();
        $lastDraft = $drafts->last();
        $opportunity = $lead->opportunities->sortByDesc('created_at')->first();
        $type = $this->leadTypes()[$lead->status] ?? null;

        return [
            'lead' => $lead,
            'id' => $lead->id,
            'code' => $lead->external_lead_id,
            'company' => $lead->company_name,
            'type' => (int) $lead->status === 0 ? 'Pending' : ($type?->display_name ?? '—'),
            'assignee' => $lead->assign_user?->name,
            'created_by' => $lead->createdby?->name,
            'converted' => $converted,
            'closed' => $closed,
            'stage' => $stage,
            'stage_label' => self::STAGES[$stage],
            'health' => $health,
            'health_label' => self::HEALTH[$health],
            'reasons' => $reasons,
            'hints' => $hints,

            'contacts' => $lead->contacts,
            'dialable' => $dialable->count(),
            'contacts_called' => $calledContactIds->count(),

            'calls' => $calls->count(),
            'connected' => $connected->count(),
            'no_remark' => $calls->whereNull('feedback_status_id')->count(),
            'talk_seconds' => (int) $connected->sum('duration'),
            'first_call' => $calls->first(),
            'last_call' => $lastCall,
            'last_outcome' => $lastOutcome,
            'outcomes' => $calls->groupBy(fn ($c) => $this->callOutcome($c))->map->count()->sortDesc(),

            'tasks' => $tasks->count(),
            'tasks_completed' => $completed->count(),
            'tasks_open' => $open->count(),
            'tasks_overdue' => $overdue->count(),
            'follow_ups' => $tasks->where('kind', LeadTask::KIND_FOLLOW_UP)->count(),
            'follow_ups_done' => $completed->where('kind', LeadTask::KIND_FOLLOW_UP)->count(),
            'follow_ups_stopped' => $tasks->contains(fn ($t) => $t->follow_ups_stopped_at),
            'open_tasks' => $open,
            'last_completed_task' => $completedLast,
            'next_task' => $next,
            'next_overdue' => $next && $next->date && Carbon::parse($next->date)->lt($today),

            'email_drafts' => $drafts->where('type', LeadNote::TYPE_EMAIL)->count(),
            'linkedin_drafts' => $drafts->where('type', LeadNote::TYPE_LINKEDIN)->count(),
            'drafts_approved' => $drafts->filter->isApproved()->count(),
            'drafts_waiting' => $waitingDrafts->reject->needsChanges()->count(),
            'drafts_changes' => $waitingDrafts->filter->needsChanges()->count(),
            'drafts_rejected' => $drafts->filter->isRejected()->count(),
            'last_draft' => $lastDraft,

            'notes' => $lead->notes->count(),
            'last_note' => $lastNote,

            'opportunities' => $lead->opportunities->count(),
            'opportunity_amount' => (float) $lead->opportunities->sum('amount'),
            'last_opportunity' => $opportunity,

            'last_event' => $lastEvent,
            'last_work_at' => $lastWork,
            'events' => $events,
        ];
    }

    /** Every dated thing that happened on the lead, oldest first. */
    public function events(Lead $lead): Collection
    {
        $events = collect();
        $add = function (string $kind, $at, string $type, ?string $by, string $detail, ?string $result = null, ?string $remark = null) use (&$events) {
            if ($at) {
                $events->push(compact('kind', 'type', 'by', 'detail', 'result', 'remark') + ['at' => Carbon::parse($at)]);
            }
        };
        $contactName = fn ($id) => $id ? $lead->contacts->firstWhere('id', $id)?->name : null;

        $add('created', $lead->created_at, 'Lead created', $lead->createdby?->name,
            trim('Source: '.($lead->lead_source ?: '—').($lead->assign_user ? ' · Assigned to '.$lead->assign_user->name : '')));

        foreach ($lead->callLogs as $call) {
            $who = $contactName($call->lead_contact_id) ?: $call->number;
            $add('call', $call->started_at, 'Call', $call->user?->name,
                'Call'.($who ? ' to '.$who : '').($call->connected_at ? ' · talked '.$this->duration((int) $call->duration) : ''),
                $this->callOutcome($call),
                trim($this->clean($call->remark).($call->follow_up_at ? ' · Follow-up '.Carbon::parse($call->follow_up_at)->format('d M Y h:i A') : ''), ' ·'));
        }

        foreach ($lead->tasks as $task) {
            $label = $this->taskLabel($task);
            $due = $task->date ? Carbon::parse($task->date)->format('d M Y').($task->time ? ' '.Carbon::parse($task->time)->format('h:i A') : '') : '—';
            $add('task_created', $task->created_at, $label.' created', $task->createdby?->name,
                $this->clean($task->description),
                'Due '.$due.' · '.ucfirst((string) $task->priority).' · for '.($task->assignUser?->name ?? '—'));
            if ($task->status === 'completed') {
                $add('task_done', $task->completed_at ?? ($task->close_date ?: null), $label.' completed', $task->assignUser?->name,
                    $this->clean($task->description), 'Completed', $this->clean($task->remark));
            }
            if ($task->follow_ups_stopped_at) {
                $add('task_closed', $task->follow_ups_stopped_at, 'Follow-ups closed', null, $this->clean($task->description), 'No more follow-ups');
            }
        }

        foreach ($lead->drafts as $draft) {
            $channel = $draft->type === LeadNote::TYPE_LINKEDIN ? 'LinkedIn' : 'Email';
            $to = $contactName($draft->lead_contact_id);
            $add('draft', $draft->created_at, $channel.' draft', $this->userName($draft->created_by),
                ($to ? 'To '.$to.': ' : '').$this->clean($draft->note, 300), ucwords(str_replace('_', ' ', $draft->draftState())));
            if ($draft->changes_requested_at) {
                $add('draft_decision', $draft->changes_requested_at, $channel.' draft: changes requested', null, ($to ? 'To '.$to : ''), 'Changes requested');
            }
            if ($draft->approved_at) {
                $add('draft_decision', $draft->approved_at, $channel.' draft approved', $this->userName($draft->approved_by), ($to ? 'To '.$to : ''), 'Approved');
            } elseif ($draft->rejected_at) {
                $add('draft_decision', $draft->rejected_at, $channel.' draft rejected', $this->userName($draft->rejected_by), ($to ? 'To '.$to : ''), 'Rejected', $this->clean($draft->rejection_reason));
            }
        }

        foreach ($lead->notes as $note) {
            // The import / create-lead note is written with the lead itself.
            $kind = $note->created_at && $lead->created_at && abs($note->created_at->diffInMinutes($lead->created_at)) <= 10 ? 'note_initial' : 'note';
            $add($kind, $note->created_at, 'Note', $this->userName($note->created_by), $this->clean($note->note, 300));
        }

        foreach ($lead->opportunities as $opportunity) {
            $add('opportunity', $opportunity->created_at, 'Opportunity', $this->userName($opportunity->created_by),
                trim(($opportunity->type ?: 'Opportunity').' · Rs '.number_format((float) $opportunity->amount, 2).' · '.(int) $opportunity->confidence.'% confidence'
                    .($opportunity->estimated_close_date ? ' · close by '.Carbon::parse($opportunity->estimated_close_date)->format('d M Y') : '')),
                $opportunity->status ? ucwords(str_replace('_', ' ', $opportunity->status)) : null, $this->clean($opportunity->note));
        }

        return $events->sortBy('at')->values();
    }

    // =========================================================================
    // Small helpers
    // =========================================================================

    public function callOutcome(CallLog $call): string
    {
        $status = $call->feedbackStatus;
        if ($status && $status->module === Status::MODULE_LEAD_CALL_FEEDBACK) {
            return $status->display_name ?: $status->status_name;
        }

        return $call->connected_at ? 'Connected (no remark)' : 'Not connected';
    }

    public function taskLabel(LeadTask $task): string
    {
        return match ($task->kind) {
            LeadTask::KIND_FOLLOW_UP => 'Follow-up #'.max(1, (int) $task->follow_up_no),
            LeadTask::KIND_SEND_DETAILS => 'Send details task',
            LeadTask::KIND_CALL_BACK => 'Call back task',
            default => 'Task',
        };
    }

    public function userName($id): ?string
    {
        return $id ? ($this->userNames[$id] ?? null) : null;
    }

    public function clean($text, ?int $limit = null): string
    {
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $text), ENT_QUOTES)));

        return $limit ? \Illuminate\Support\Str::limit($text, $limit) : $text;
    }

    public function duration(int $seconds): string
    {
        return sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
}
