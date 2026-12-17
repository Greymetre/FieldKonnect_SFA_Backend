<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LeadTask;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mobile version of CRM > Lead Management > Tasks. Keep the visibility, tab
 * and count rules in step with App\Http\Controllers\LeadTasksController.
 * Status changes and closing use api/changeTaskStatus and api/closeTask.
 */
class LeadTaskController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'scope' => ['nullable', 'in:all,mine'],
            'status' => ['nullable', 'in:pending,open,in_progress,completed,overdue,follow_up'],
            'user_id' => ['nullable', 'integer'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);
        $user = $request->user();
        $scope = $request->input('scope', 'mine');
        $status = $request->input('status');

        $base = LeadTask::query()->visibleTo($user, $scope)
            ->when($scope === 'all' && $request->filled('user_id'), fn ($q) => $q->where('lead_tasks.assigned_to', (int) $request->user_id))
            ->when($request->filled('start_date'), fn ($q) => $q->whereDate('lead_tasks.date', '>=', $request->start_date))
            ->when($request->filled('end_date'), fn ($q) => $q->whereDate('lead_tasks.date', '<=', $request->end_date))
            ->when($request->filled('search'), function ($q) use ($request) {
                $like = '%'.$request->search.'%';
                $q->where(fn ($inner) => $inner->where('lead_tasks.description', 'like', $like)
                    ->orWhere('lead_tasks.priority', 'like', $like)
                    ->orWhereHas('lead', fn ($lead) => $lead->where('company_name', 'like', $like))
                    ->orWhereHas('assignUser', fn ($assignee) => $assignee->where('name', 'like', $like)));
            });

        // "All" shows every task; the other tabs leave out completed follow-ups.
        $tabs = (clone $base)->where(fn ($q) => $q->where('lead_tasks.kind', '!=', LeadTask::KIND_FOLLOW_UP)
            ->orWhereNull('lead_tasks.kind')
            ->orWhere('lead_tasks.status', '!=', 'completed'));
        $overdue = fn ($q) => $q->where('lead_tasks.status', '!=', 'completed')->where('lead_tasks.date', '<', now()->toDateString());

        $byStatus = (clone $tabs)->toBase()->selectRaw('lead_tasks.status, COUNT(*) as total')
            ->groupBy('lead_tasks.status')->pluck('total', 'status');
        $counts = [
            'all' => (clone $base)->count(),
            'pending' => (int) ($byStatus['pending'] ?? 0),
            'open' => (int) ($byStatus['open'] ?? 0),
            'in_progress' => (int) ($byStatus['in_progress'] ?? 0),
            'completed' => (int) ($byStatus['completed'] ?? 0),
            'overdue' => $overdue(clone $tabs)->count(),
            'follow_up' => (clone $tabs)->where('lead_tasks.kind', LeadTask::KIND_FOLLOW_UP)->count(),
        ];

        $list = $status ? clone $tabs : clone $base;
        if ($status === 'overdue') {
            $overdue($list);
        } elseif ($status === 'follow_up') {
            $list->where('lead_tasks.kind', LeadTask::KIND_FOLLOW_UP);
        } elseif ($status) {
            $list->where('lead_tasks.status', $status);
        }

        $page = $list->with(['lead:id,company_name,external_lead_id', 'assignUser:id,name', 'createdby:id,name', 'rootTask'])
            ->orderByRaw("CASE WHEN lead_tasks.status = 'pending' THEN 0 WHEN lead_tasks.status = 'open' THEN 1 WHEN lead_tasks.status = 'in_progress' THEN 2 ELSE 3 END")
            ->orderBy('lead_tasks.date')->orderBy('lead_tasks.time')->orderBy('lead_tasks.id')
            ->paginate(min(100, max(1, (int) $request->input('page_size', 20))));

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (LeadTask $task) => $this->taskPayload($task))->values(),
            'counts' => $counts,
            'can_close' => LeadTask::canClose($user),
            // User filter: everyone who has a task this user can see.
            'users' => $scope === 'all' && $page->currentPage() === 1
                ? User::whereIn('id', LeadTask::query()->visibleTo($user, 'all')->whereNotNull('lead_tasks.assigned_to')->select('lead_tasks.assigned_to'))
                    ->orderBy('name')->get(['id', 'name'])
                : null,
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ]);
    }

    private function taskPayload(LeadTask $task): array
    {
        $plain = fn ($html) => trim(html_entity_decode(strip_tags((string) $html)));
        $completed = $task->status === 'completed';
        $due = $task->date ? Carbon::parse($task->date)->startOfDay() : null;
        $today = now()->startOfDay();

        return [
            'id' => $task->id,
            'description' => $plain($task->description),
            'lead_id' => $task->lead_id,
            'company_name' => $task->lead?->company_name,
            'lead_code' => $task->lead?->external_lead_id,
            'assigned_to' => $task->assignUser?->name,
            'created_by' => $task->createdby?->name,
            'priority' => $task->priority ? strtolower($task->priority) : null,
            'status' => $task->status,
            'status_label' => $task->statusLabel(),
            'due_date' => $due?->format('d M Y'),
            'due_time' => $task->time ? date('h:i A', strtotime($task->time)) : null,
            'overdue_days' => ! $completed && $due && $due->lt($today) ? (int) $due->diffInDays($today) : 0,
            'remark' => $task->remark,
            'is_follow_up' => $task->isFollowUp(),
            'follow_up_no' => (int) $task->follow_up_no,
            'main_task' => $task->rootTask ? $plain($task->rootTask->description) : null,
            'main_task_done' => $task->rootTask?->completed_at?->format('d M Y'),
            'follow_ups_stopped' => $task->followUpsStopped(),
            'seen_at' => $task->seen_at?->format('d M, h:i A'),
            'opened_at' => $task->opened_at?->format('d M, h:i A') ?? ($task->open_date ? date('d M', strtotime($task->open_date)) : null),
            'completed_at' => $task->completed_at?->format('d M, h:i A') ?? ($completed && $task->close_date ? date('d M', strtotime($task->close_date)) : null),
        ];
    }
}
