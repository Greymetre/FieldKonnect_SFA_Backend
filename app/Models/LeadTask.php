<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LeadTask extends Model
{
    use HasFactory;

    protected $fillable = [
        'lead_id',
        'assigned_to',
        'created_by',
        'description',
        'date',
        'time',
        'priority',
        'status',
        'open_date',
        'due_date',
        'close_date',
        'seen_at',
        'opened_at',
        'completed_at',
        'remark',
        'kind',
        'parent_task_id',
        'root_task_id',
        'follow_up_no',
        'follow_ups_stopped_at',
        'follow_ups_stopped_by',
    ];

    protected $casts = [
        'seen_at' => 'datetime',
        'opened_at' => 'datetime',
        'completed_at' => 'datetime',
        'follow_ups_stopped_at' => 'datetime',
        'follow_up_no' => 'integer',
    ];

    /** What the task is for (null = manual task). */
    public const KIND_SEND_DETAILS = 'send_details';
    public const KIND_CALL_BACK = 'call_back';
    public const KIND_FOLLOW_UP = 'follow_up';

    /** Completing any lead task creates a follow-up task this many days later. */
    public const FOLLOW_UP_AFTER_DAYS = 3;

    /** Permission to close a task for good (no more follow-ups). */
    public const CLOSE_PERMISSION = 'lead_task_close';

    protected static function booted(): void
    {
        // Any path that completes the task (web status change, edit form, app).
        static::updated(function (LeadTask $task) {
            if ($task->wasChanged('status') && $task->status === 'completed') {
                $task->createFollowUp();
            }
        });
    }

    public function isFollowUp(): bool
    {
        return $this->kind === self::KIND_FOLLOW_UP;
    }

    /**
     * Tasks a user may see (same rule as CRM > Lead Management > Tasks).
     *  - "mine": only tasks assigned to them.
     *  - "all": everything for superadmin, else their team's tasks (users
     *    reporting to them, at any level) plus tasks they created.
     */
    public function scopeVisibleTo($query, User $user, string $scope = 'all')
    {
        if ($scope === 'mine') {
            return $query->where('lead_tasks.assigned_to', $user->id);
        }
        if ($user->hasRole('superadmin')) {
            return $query;
        }

        return $query->where(fn ($q) => $q->whereIn('lead_tasks.assigned_to', getUsersReportingToAuth($user->id))
            ->orWhere('lead_tasks.assigned_to', $user->id)
            ->orWhere('lead_tasks.created_by', $user->id));
    }

    /** May this user close a task so that no more follow-ups are created? */
    public static function canClose(?User $user): bool
    {
        return $user && ($user->hasRole('superadmin') || $user->can(self::CLOSE_PERMISSION));
    }

    /** The first task of this follow-up chain (the task itself if it is the first). */
    public function chainRoot(): self
    {
        if (! $this->root_task_id) {
            return $this;
        }

        return $this->relationLoaded('rootTask') && $this->rootTask
            ? $this->rootTask
            : (static::find($this->root_task_id) ?? $this);
    }

    /** The chain was closed: completing its tasks no longer creates follow-ups. */
    public function followUpsStopped(): bool
    {
        return (bool) $this->chainRoot()->follow_ups_stopped_at;
    }

    /**
     * The task was completed: give the lead's assigned user a task to follow
     * up FOLLOW_UP_AFTER_DAYS days later. Completing that follow-up creates the
     * next one, and so on, until someone with CLOSE_PERMISSION closes the task.
     * Only once per task, even if it is re-opened and completed again.
     */
    public function createFollowUp(): ?self
    {
        if (! $this->lead_id || ! $this->assigned_to
            || static::where('parent_task_id', $this->id)->exists()) {
            return null;
        }
        // Fresh from the database: the chain may have just been closed.
        $root = $this->root_task_id ? (static::find($this->root_task_id) ?? $this) : $this->fresh();
        if (! $root || $root->follow_ups_stopped_at) {
            return null;
        }

        // Follow-ups go to the user the lead is assigned to (the task may have
        // been for someone else); if the lead has no owner, to the task's assignee.
        $assignee = (int) (Lead::whereKey($this->lead_id)->value('assign_to') ?: $this->assigned_to);

        $number = (int) $this->follow_up_no + 1;
        $due = now()->addDays(self::FOLLOW_UP_AFTER_DAYS);
        $rootText = trim(strip_tags((string) $root->description));
        if (preg_match('/^Send details on (.+?) to (.+)$/i', $rootText, $match)) {
            $description = 'Follow up with '.$match[2].' on the details sent on '.$match[1];
        } elseif ($root->isFollowUp() || stripos($rootText, 'Follow up') === 0) {
            $description = $rootText;
        } else {
            $description = 'Follow up: '.\Illuminate\Support\Str::limit($rootText, 200);
        }

        $followUp = static::create([
            'lead_id' => $this->lead_id,
            'assigned_to' => $assignee,
            'created_by' => $this->created_by ?: $this->assigned_to,
            'description' => $description,
            'date' => $due->toDateString(),
            'time' => $this->time ?: '11:00:00',
            'priority' => $this->priority ?: 'high',
            'status' => 'pending',
            'kind' => self::KIND_FOLLOW_UP,
            'parent_task_id' => $this->id,
            'root_task_id' => $root->id,
            'follow_up_no' => $number,
        ]);

        LeadLog::create([
            'lead_id' => $this->lead_id,
            'message' => 'Follow-up #'.$number.' created for '.$due->format('d M Y').': '.$description,
            'created_by' => $this->assigned_to,
        ]);

        $msg = '🔁 Follow-up #'.$number.': '.$description.' — due on '.$due->format('d M').'.';
        SendPushNotification($assignee, $msg, 'task');
        StoreLeadNotification($followUp->id, 'Follow-up Task', $msg, $assignee, 'task');

        return $followUp;
    }

    /**
     * Close the whole chain: mark every open task in it completed and stop
     * creating follow-ups. Works from the first task or any follow-up.
     */
    public function closeChain(User $by, ?string $remark = null): int
    {
        $remark = trim((string) $remark) ?: 'Closed by '.$by->name.' — no more follow-ups';

        return \Illuminate\Support\Facades\DB::transaction(function () use ($by, $remark) {
            $root = $this->root_task_id ? (static::find($this->root_task_id) ?? $this) : $this;
            if (! $root->follow_ups_stopped_at) {
                $root->update(['follow_ups_stopped_at' => now(), 'follow_ups_stopped_by' => $by->id]);
            }

            $open = static::where(fn ($q) => $q->whereKey($root->id)->orWhere('root_task_id', $root->id))
                ->where('status', '!=', 'completed')->get();
            foreach ($open as $task) {
                $task->applyStatus('completed', $remark, $by);
            }

            if ($root->lead_id) {
                LeadLog::create([
                    'lead_id' => $root->lead_id,
                    'message' => 'Task "'.\Illuminate\Support\Str::limit(strip_tags((string) $root->description), 60).'" closed by '
                        .$by->name.' — no more follow-ups'.($open->count() ? ' ('.$open->count().' open task(s) completed)' : ''),
                    'created_by' => $by->id,
                ]);
            }

            return $open->count();
        });
    }

    /** The task this follow-up was created from. */
    public function parentTask()
    {
        return $this->belongsTo(self::class, 'parent_task_id');
    }

    /** The first task of the chain. */
    public function rootTask()
    {
        return $this->belongsTo(self::class, 'root_task_id');
    }

    /** All follow-ups of this (first) task, in order. */
    public function followUps()
    {
        return $this->hasMany(self::class, 'root_task_id')->orderBy('follow_up_no');
    }

    public function stoppedBy()
    {
        return $this->belongsTo(User::class, 'follow_ups_stopped_by');
    }

    public const STATUS_LABELS = [
        'pending' => 'Pending',
        'open' => 'Open',
        'in_progress' => 'In Progress',
        'completed' => 'Completed',
    ];

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ucwords(str_replace('_', ' ', (string) $this->status));
    }

    /** The assignee looked at the task (lead page or app) for the first time. */
    public function markSeenBy(?int $userId): void
    {
        if ($userId && ! $this->seen_at && (int) $this->assigned_to === (int) $userId) {
            $this->update(['seen_at' => now()]);
        }
    }

    /**
     * Change the status (web + app share this): records opened / completed
     * time, logs it on the lead's Activities and tells the creator on completion.
     */
    public function applyStatus(string $status, ?string $remark, ?User $by): void
    {
        $previous = $this->status;
        $updates = ['status' => $status, 'remark' => $remark];

        if (in_array($status, ['open', 'in_progress', 'completed'], true) && ! $this->opened_at) {
            $updates['opened_at'] = now();
            $updates['open_date'] = $this->open_date ?: now()->toDateString();
        }
        if ($status === 'completed') {
            $updates['completed_at'] = now();
            $updates['close_date'] = now()->toDateString();
        } elseif ($previous === 'completed') {
            // Re-opened after completion.
            $updates['completed_at'] = null;
            $updates['close_date'] = null;
        }
        if (! $this->seen_at && $by && (int) $this->assigned_to === (int) $by->id) {
            $updates['seen_at'] = now();
        }
        $this->update($updates);

        if ($previous !== $status && $this->lead_id) {
            LeadLog::create([
                'lead_id' => $this->lead_id,
                'message' => 'Task "'.\Illuminate\Support\Str::limit(strip_tags((string) $this->description), 60).'" marked '
                    .$this->statusLabel().' by '.($by->name ?? 'system')
                    .($status === 'completed' && $remark ? ' — '.$remark : ''),
                'created_by' => $by?->id,
            ]);
        }

        if ($status === 'completed' && $previous !== 'completed' && $this->created_by) {
            $msg = '📝 Your assigned task '.$this->description.
                ' related to lead: '.\Illuminate\Support\Str::limit($this->lead->company_name ?? '', 10, '...').
                ' has been completed.';
            SendPushNotification($this->created_by, $msg, 'task');
            StoreLeadNotification($this->id, 'Assigned Task', $msg, $this->created_by, 'task');
        }
    }

    
    public function lead(){
        return $this->belongsTo(Lead::class);
    }

    public function assignUser(){
        return $this->belongsTo(User::class,'assigned_to');
    }


    public function createdby(){
        return $this->belongsTo(User::class,'created_by');
    }
}
