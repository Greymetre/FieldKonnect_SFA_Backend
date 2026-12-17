<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\LeadDashboardController as WebLeadDashboardController;
use App\Models\CallLog;
use App\Models\LeadTask;
use App\Models\Status;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mobile version of CRM > Lead Management > Lead Dashboard. The permission,
 * reporting scope and every number come from the CRM controller.
 */
class LeadDashboardController extends WebLeadDashboardController
{
    public function show(Request $request): JsonResponse
    {
        $data = $this->dashboardData($request);
        $previous = $data['previous'];
        $connectRate = $data['callsMade'] > 0 ? (int) round($data['callsConnected'] * 100 / $data['callsMade']) : 0;
        $actions = collect($data['actions'])->pluck('total', 'key');

        return response()->json(['success' => true, 'data' => [
            'from' => $data['from']->toDateString(),
            'to' => $data['to']->toDateString(),
            'today' => $data['today'],
            'user_id' => $data['userId'],
            'users' => $data['users']->map->only(['id', 'name'])->values(),
            'can_approve_drafts' => $request->user()->can('draft_approval'),
            'today_stats' => [
                'calls' => $data['todayStats']['calls'],
                'connected' => $data['todayStats']['connected'],
                'new_leads' => $data['todayStats']['newLeads'],
                'tasks_due' => $data['todayStats']['tasksDue'],
            ],
            'kpis' => [
                'total_leads' => $data['totalLeads'],
                'converted_leads' => $data['convertedLeads'],
                'new_leads' => $data['newLeads'],
                'new_leads_delta' => $this->delta($data['newLeads'], $previous['newLeads']),
                'calls_made' => $data['callsMade'],
                'calls_made_delta' => $this->delta($data['callsMade'], $previous['callsMade']),
                'calls_connected' => $data['callsConnected'],
                'connect_rate' => $connectRate,
                'connect_rate_delta' => $previous['connectRate'] === null ? null : $this->signed((int) ($connectRate - $previous['connectRate']), ' pts'),
                'talk_seconds' => $data['talkSeconds'],
                'open_tasks' => $data['openTasks'],
                'overdue_tasks' => $data['overdueTasks'],
                'pending_drafts' => $data['pendingDrafts'],
            ],
            'actions' => $actions->put('need_changes', $data['feedbackCount']),
            'trend' => $data['trend'],
            'funnel' => $data['funnel'],
            'progress' => $data['progress'],
            'outcomes' => $data['outcomes'],
            'by_type' => $data['byType']->take(7)->values(),
            'agents' => $data['agents'],
            'recent_calls' => $data['recentCalls']->map(fn (CallLog $call) => $this->callPayload($call, $data['outcomeTones']))->values(),
            'follow_ups' => $data['followUps']->map(fn (LeadTask $task) => [
                'id' => $task->id,
                'description' => trim(html_entity_decode(strip_tags((string) $task->description))),
                'lead_id' => $task->lead_id,
                'company_name' => $task->lead?->company_name,
                'assigned_to' => $task->assignUser?->name,
                'day' => $task->date ? Carbon::parse($task->date)->format('d') : null,
                'month' => $task->date ? Carbon::parse($task->date)->format('M') : null,
                'time' => $task->time ? Carbon::parse($task->time)->format('h:i A') : null,
                'overdue' => $task->date && $task->date < $data['today'],
            ])->values(),
            'follow_up_total' => $data['followUpTotal'],
            'approved_drafts' => $this->drafts($data['approvedDrafts']),
            'feedback_drafts' => $this->drafts($data['feedbackDrafts']),
        ]]);
    }

    /** Change against the previous period of the same length, as shown in the CRM. */
    private function delta(int $now, int $before): ?array
    {
        if ($before === 0) {
            return $now > 0 ? ['direction' => 'up', 'label' => 'new'] : null;
        }

        return $this->signed((int) round(($now - $before) * 100 / $before), '%');
    }

    private function signed(int $change, string $suffix): array
    {
        return ['direction' => $change >= 0 ? 'up' : 'down', 'label' => ($change >= 0 ? '+' : '').$change.$suffix];
    }

    private function callPayload(CallLog $call, array $tones): array
    {
        $feedback = $call->feedbackStatus;
        if ($feedback && $feedback->module === Status::MODULE_LEAD_CALL_FEEDBACK) {
            [$label, $tone] = [$feedback->display_name ?: $feedback->status_name, $tones[$feedback->status_name] ?? 'info'];
        } else {
            [$label, $tone] = $call->isConnected() ? ['Connected', 'good'] : ['Not connected', 'muted'];
        }

        return [
            'id' => $call->id,
            'name' => $call->contact?->name ?: $call->number,
            'company_name' => $call->lead?->company_name,
            'agent' => $call->user?->name,
            'label' => $label,
            'tone' => $tone,
            'ago' => $call->started_at?->diffForHumans(),
        ];
    }

    /** The CRM links are of no use in the app; it opens the lead by ID. */
    private function drafts($drafts)
    {
        return $drafts->map(fn (array $draft) => collect($draft)->except('url'))->values();
    }
}
