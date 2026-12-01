<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CallIssue extends Model
{
    public const STATUS_OPEN = 'open';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_RESOLVED = 'resolved';

    public const STATUSES = [
        self::STATUS_OPEN => 'Open',
        self::STATUS_IN_PROGRESS => 'In Progress',
        self::STATUS_RESOLVED => 'Resolved',
    ];

    protected $fillable = [
        'call_management_entry_id', 'call_log_id', 'client_call_log_id',
        'calling_type', 'project_name', 'feedback_status_id', 'remark',
        'duration', 'call_started_at', 'raised_by', 'status',
        'resolution_note', 'resolved_by', 'resolved_at',
    ];

    protected $casts = [
        'duration' => 'integer',
        'call_started_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    /**
     * Create (or refresh) the issue for a call whose feedback the agent
     * flagged. Re-saving feedback for the same call updates the same issue
     * instead of creating a duplicate; the issue's workflow status is kept.
     */
    public static function raiseFromCall(CallLog|ClientCallLog $callLog, Status $feedbackStatus, string $remark): self
    {
        $isClient = $callLog instanceof ClientCallLog;
        $entry = CallManagementEntry::find($callLog->call_management_entry_id);

        return static::updateOrCreate(
            $isClient ? ['client_call_log_id' => $callLog->id] : ['call_log_id' => $callLog->id],
            [
                'call_management_entry_id' => $callLog->call_management_entry_id,
                'calling_type' => $isClient ? CallManagementEntry::TYPE_CLIENT_CALLING : CallManagementEntry::TYPE_CUSTOMER_CALLING,
                'project_name' => optional($entry)->project_name,
                'feedback_status_id' => $feedbackStatus->id,
                'remark' => $remark,
                'duration' => (int) $callLog->duration,
                'call_started_at' => $callLog->started_at,
                'raised_by' => auth()->id(),
            ]
        );
    }

    public function entry()
    {
        return $this->belongsTo(CallManagementEntry::class, 'call_management_entry_id');
    }

    public function callLog()
    {
        return $this->belongsTo(CallLog::class, 'call_log_id');
    }

    public function clientCallLog()
    {
        return $this->belongsTo(ClientCallLog::class, 'client_call_log_id');
    }

    public function feedbackStatus()
    {
        return $this->belongsTo(Status::class, 'feedback_status_id');
    }

    public function raisedBy()
    {
        return $this->belongsTo(User::class, 'raised_by');
    }

    public function resolvedBy()
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst(str_replace('_', ' ', (string) $this->status));
    }

    public function callStatusLabel(): string
    {
        if ($this->client_call_log_id) {
            return ucfirst(str_replace(['_', '-'], ' ', optional($this->clientCallLog)->status ?: 'initiated'));
        }
        $log = $this->callLog;
        if (! $log) return '—';

        return ((int) $log->duration > 0 || $log->recording_url || (int) $log->status === 1)
            ? 'Completed'
            : ucfirst(str_replace(['_', '-'], ' ', $log->plivo_status ?: 'initiated'));
    }
}
