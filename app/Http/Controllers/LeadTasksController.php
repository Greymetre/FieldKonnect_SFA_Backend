<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

use DataTables;
use Auth;

use App\Exports\ExcelExport;
use Excel;

use App\Models\Lead;
use Illuminate\Support\Str;

use App\Models\LeadTask;

class LeadTasksController extends Controller
{



    public function index(Request $request)
    {
        abort_if(Gate::denies('lead_access'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        // User filter: everyone whose tasks this user can see (team + tasks they created).
        $taskUsers = \App\Models\User::whereIn('id', $this->visibleTasks('all')->whereNotNull('lead_tasks.assigned_to')->select('lead_tasks.assigned_to')->distinct())
            ->orderBy('name')->get(['id', 'name']);

        return view('lead-tasks.index', compact('taskUsers'));
    }

    /**
     * Tasks the current user may see.
     *  - "all": everything for superadmin, else the team's tasks (users reporting
     *    to them) plus tasks they created for anyone else.
     *  - "mine": only the tasks assigned to the current user.
     */
    private function visibleTasks(?string $scope = null)
    {
        $query = LeadTask::query();
        if ($scope === 'mine') {
            return $query->where('lead_tasks.assigned_to', auth()->id());
        }
        if (!auth()->user()->hasRole('superadmin')) {
            // Team's tasks, plus tasks the user created for anyone else.
            $query->where(function ($scope) {
                $scope->whereIn('lead_tasks.assigned_to', getUsersReportingToAuth())
                    ->orWhere('lead_tasks.created_by', auth()->id());
            });
        }

        return $query;
    }

    /** Due date range; either end may be left empty. */
    private function applyDateFilter($query, Request $request): void
    {
        if ($request->filled('start_date')) {
            $query->whereDate('lead_tasks.date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('lead_tasks.date', '<=', $request->end_date);
        }
    }

    /** Tasks assigned to one user (only within the "All tasks" view). */
    private function applyUserFilter($query, Request $request): void
    {
        if ($request->input('scope') !== 'mine' && $request->filled('user_id')) {
            $query->where('lead_tasks.assigned_to', (int) $request->user_id);
        }
    }

    /**
     * Completed follow-up tasks leave the task list; they stay on the lead's
     * detail page (task chain) only.
     */
    private function hideCompletedFollowUps($query, ?string $status = null): void
    {
        if (! $status) {
            return; // "All" tab: every task, completed follow-ups included.
        }
        $query->where(function ($q) {
            $q->where('lead_tasks.kind', '!=', LeadTask::KIND_FOLLOW_UP)
                ->orWhereNull('lead_tasks.kind')
                ->orWhere('lead_tasks.status', '!=', 'completed');
        });
    }

    private function applyStatusFilter($query, ?string $status): void
    {
        if ($status === 'follow_up') {
            // Follow-ups tab: auto-created follow-up tasks still open (completed ones are hidden).
            $query->where('lead_tasks.kind', LeadTask::KIND_FOLLOW_UP);
        } elseif ($status === 'overdue') {
            $query->where('lead_tasks.status', '!=', 'completed')->where('lead_tasks.date', '<', now()->toDateString());
        } elseif ($status) {
            $query->where('lead_tasks.status', $status);
        }
    }

    public function getLeadTasks(Request $request)
    {
        $lead_tasks = $this->visibleTasks($request->input('scope'))->with(['lead:id,company_name,external_lead_id', 'assignUser:id,name', 'rootTask:id,description,status,completed_at,follow_ups_stopped_at']);

        if ($request->filled('search')) {
            $search = $request->search;
            $lead_tasks->where(function ($query) use ($search) {
                $query->where('description', 'like', '%'.$search.'%')
                    ->orWhere('priority', 'like', '%'.$search.'%')
                    ->orWhereHas('lead', fn ($subQuery) => $subQuery->where('company_name', 'like', '%'.$search.'%'))
                    ->orWhereHas('assignUser', fn ($subQuery) => $subQuery->where('name', 'like', '%'.$search.'%'));
            });
        }
        $this->applyDateFilter($lead_tasks, $request);
        $this->applyUserFilter($lead_tasks, $request);
        // "All" shows every task; the other tabs hide completed follow-ups.
        $allCount = (clone $lead_tasks)->setEagerLoads([])->count();

        // Counts for the other tabs (same filters, without the status filter,
        // completed follow-ups always left out so the numbers never jump).
        $countsBase = (clone $lead_tasks)->setEagerLoads([]);
        $this->hideCompletedFollowUps($countsBase, 'tabs');
        $this->hideCompletedFollowUps($lead_tasks, $request->status);
        $statusCounts = (clone $countsBase)->toBase()->reorder()
            ->selectRaw('lead_tasks.status, COUNT(*) as total')->groupBy('lead_tasks.status')->pluck('total', 'status');
        $overdueCount = (clone $countsBase)->where('lead_tasks.status', '!=', 'completed')->where('lead_tasks.date', '<', now()->toDateString())->count();
        $followUpCount = (clone $countsBase)->where('lead_tasks.kind', LeadTask::KIND_FOLLOW_UP)->count();

        $this->applyStatusFilter($lead_tasks, $request->status);

        $lead_tasks = $lead_tasks->orderByRaw("
                CASE
                    WHEN lead_tasks.status = 'pending' THEN 0
                    WHEN lead_tasks.status = 'open' THEN 1
                    WHEN lead_tasks.status = 'in_progress' THEN 2
                    ELSE 3
                END
            ")
            ->orderBy('lead_tasks.date', 'asc')->orderBy('lead_tasks.time', 'asc')
            ->select('lead_tasks.*');

        $today = now()->startOfDay();

        // Plain values only; the page builds (and escapes) the HTML.
        return DataTables::of($lead_tasks)
            ->addColumn('company', fn ($task) => $task->lead->company_name ?? '')
            ->addColumn('lead_code', fn ($task) => $task->lead->external_lead_id ?? '')
            ->addColumn('lead_url', fn ($task) => $task->lead_id ? route('leads.show', $task->lead_id) : null)
            ->addColumn('assignee', fn ($task) => $task->assignUser->name ?? '')
            ->addColumn('status_label', fn ($task) => $task->statusLabel())
            ->addColumn('due_date', fn ($task) => $task->date ? date('d M Y', strtotime($task->date)) : '')
            ->addColumn('due_time', fn ($task) => $task->time ? date('h:i A', strtotime($task->time)) : '')
            ->addColumn('overdue_days', function ($task) use ($today) {
                if ($task->status === 'completed' || ! $task->date) {
                    return 0;
                }
                $due = \Carbon\Carbon::parse($task->date)->startOfDay();
                return $due->lt($today) ? $due->diffInDays($today) : 0;
            })
            ->addColumn('is_follow_up', fn ($task) => $task->isFollowUp())
            ->addColumn('follow_up_no', fn ($task) => (int) $task->follow_up_no)
            ->addColumn('parent_title', fn ($task) => $task->rootTask ? trim(html_entity_decode(strip_tags((string) $task->rootTask->description))) : null)
            ->addColumn('parent_done', fn ($task) => $task->rootTask?->completed_at?->format('d M Y'))
            // Closed for good: no more follow-ups (stored on the chain's first task).
            ->addColumn('follow_ups_stopped', fn ($task) => (bool) ($task->root_task_id ? $task->rootTask?->follow_ups_stopped_at : $task->follow_ups_stopped_at))
            ->with('can_close', LeadTask::canClose(auth()->user()))
            ->addColumn('seen', fn ($task) => $task->seen_at?->format('d M, h:i A'))
            ->addColumn('opened', fn ($task) => $task->opened_at?->format('d M, h:i A') ?? ($task->open_date ? date('d M', strtotime($task->open_date)) : null))
            ->addColumn('completed', fn ($task) => $task->completed_at?->format('d M, h:i A') ?? ($task->status === 'completed' && $task->close_date ? date('d M', strtotime($task->close_date)) : null))
            ->editColumn('description', fn ($task) => trim(html_entity_decode(strip_tags((string) $task->description))))
            ->with('status_counts', [
                'all' => (int) $allCount,
                'pending' => (int) ($statusCounts['pending'] ?? 0),
                'open' => (int) ($statusCounts['open'] ?? 0),
                'in_progress' => (int) ($statusCounts['in_progress'] ?? 0),
                'completed' => (int) ($statusCounts['completed'] ?? 0),
                'overdue' => $overdueCount,
                'follow_up' => $followUpCount,
            ])
            ->escapeColumns([])
            ->make(true);
    }

    function exportTasks(Request $request)
    {
        $filename = 'tasks.xlsx';

        $results_per_page = 8000;
        $page_number = intval($request->input('page_number'));
        $page_result = ($page_number - 1) * $results_per_page;

        $lead_tasks = $this->visibleTasks($request->input('scope'))->with(['lead', 'createdby', 'assignUser']);
        $this->applyStatusFilter($lead_tasks, $request->status);
        $this->applyDateFilter($lead_tasks, $request);
        $this->applyUserFilter($lead_tasks, $request);
        $this->hideCompletedFollowUps($lead_tasks, $request->status);
        $lead_tasks = $lead_tasks->orderByRaw("
                CASE 
                    WHEN lead_tasks.status = 'pending' THEN 0
                    WHEN lead_tasks.status = 'open' THEN 1
                    WHEN lead_tasks.status = 'in_progress' THEN 2
                    ELSE 3
                END
            ")
            ->orderBy('date', 'asc')
            ->orderBy('time', 'asc')->orderBy('lead_tasks.date', 'asc')->orderBy('lead_tasks.time', 'asc')->get();
        $data = $lead_tasks->map(function ($item, $key) {

            return [
                $item->id,
                $item->lead->company_name ?? '',
                $item->description,
                $item->priority,
                ucwords(str_replace('_', ' ', $item->status)),
                date("M d,Y", strtotime($item->created_at)),
                date("M d,Y", strtotime($item->date)),
                $item->close_date ? date("M d,Y", strtotime($item->close_date)) : '',
                $item->remark,
                $item->createdby->name ?? '',
                $item->assignUser->name ?? '',
            ];
        })->toArray();

        $export = new ExcelExport([
            'Id',
            'Name',
            'Description',
            'Priority',
            'Task Status',
            'Open Date',
            'Due Date',
            'Close Date',
            'Remarks',
            'Created By',
            'Assign to',
        ], $data);

        return Excel::download($export, $filename);
    }


    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $rules = [
            'lead_id' => 'required',
            'assigned_to' => 'required',
            'description' => 'required',
            'date' => 'required',
            'priority' => 'required',
            'status' => 'required',
        ];

        $request->validate($rules);
        $created_by = Auth::id();
        $task_id = $request->task_id;
        $lead_task = LeadTask::where(['id' => $task_id])->first();
        if (!$request->status && empty($request->status)) {
            $request->status = 'open';
        }
        if ($lead_task) {
            if ($request->status == 'completed' && $lead_task->status != 'completed') {
                $lead_task->update(['close_date' => date('Y-m-d')]);

                $msg = '📝 Your assigned task ' . $lead_task->description .
                    ' related to lead: ' . Str::limit($lead_task->lead->company_name, 10, '...') .
                    ' has been completed.';


                SendPushNotification($lead_task->created_by, $msg, 'task');
                StoreLeadNotification($lead_task->id, 'Assigned Task', $msg, $lead_task->created_by, 'task');
            }

            $lead_task->update(['assigned_to' => $request->assigned_to, 'lead_id' => $request->lead_id, 'created_by' => $created_by, 'description' => $request->description, 'date' => $request->date, 'time' => $request->time, 'priority' => $request->priority, 'status' => $request->status]);
            $request->session()->flash('message_success', __('Lead Task Update successfully.'));
        } else {
            $lead_task = LeadTask::create(['assigned_to' => $request->assigned_to, 'lead_id' => $request->lead_id, 'created_by' => $created_by, 'description' => $request->description, 'date' => $request->date, 'time' => $request->time, 'priority' => $request->priority, 'status' => $request->status]);
            $request->session()->flash('message_success', __('Lead Task Added successfully.'));

            SendPushNotification($request->assigned_to, '📝 A new task has been assigned to you.', 'task');
            StoreLeadNotification($lead_task->id, 'Assigned Task', '📝 A new task has been assigned to you.', $request->assigned_to, 'task');
        }
        if ($request->status == 'open') {
            $lead_task->update(['open_date' => date('Y-m-d')]);
        }
        if ($request->status == 'completed') {
            $lead_task->update(['close_date' => date('Y-m-d')]);
        }

        return redirect()->back();
    }




    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Lead  $lead
     * @return \Illuminate\Http\Response
     */
    // public function update(Request $request, LeadTask $leadTask)
    // {
    //     $rules = [
    //         'lead_id'=>'required',
    //         'assigned_to'=>'required',
    //         'description'=>'required',
    //         'date'=>'required',
    //         'time'=>'required',

    //     ];

    //     $request->validate($rules);
    //     $data = $request->all();
    //     $created_by = Auth::id(); 
    //     $lead_task = LeadTask::where(['id'=>$leadTask->id])->first();
    //     if($lead_task){
    //         $lead_task->update(['assigned_to'=>$request->assigned_to,'lead_id'=>$request->lead_id,'created_by'=>$created_by,'description'=>$request->description,'date'=>$request->date,'time'=>$request->time]);
    //          $request->session()->flash('message_success',__('Lead Task Added successfully.'));
    //     }else{
    //          $request->session()->flash('message_info',__('something went wrong.'));

    //     }

    //     return redirect()->back();
    // }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Lead  $lead
     * @return \Illuminate\Http\Response
     */
    public function destroy(Request $request, LeadTask $leadTask)
    {
        $leadTask->delete();
        $request->session()->flash('message_success', __('Lead Task deleted successfully.'));
        return redirect()->back();
    }

    public function checkboxAction(Request $request)
    {
        $taskIds = array_filter(array_map('intval', explode(',', (string) $request->lead_ids)));
        if (empty($taskIds)) {
            return redirect()->back();
        }
        // Only tasks the user can see may be deleted.
        $deleted = $this->visibleTasks()->whereIn('lead_tasks.id', $taskIds)->delete();
        $request->session()->flash('message_success', $deleted.' task(s) deleted successfully.');
        return redirect()->back();
    }

    public function change_status(Request $request)
    {
        $request->validate(['status' => 'required|in:'.implode(',', array_keys(LeadTask::STATUS_LABELS))]);
        // Visible team tasks, or a task the user created themselves.
        $lead_task = $this->visibleTasks()->whereKey($request->task_id)->first()
            ?? LeadTask::whereKey($request->task_id)->where('created_by', auth()->id())->first();
        if (! $lead_task) {
            return response()->json(['status' => 'error']);
        }

        $lead_task->applyStatus($request->status, $request->remark, Auth::user());
        $request->session()->flash('message_success', __('Lead Task status changed successfully.'));

        return response()->json(['status' => 'success']);
    }

    /**
     * Close a task for good (superadmin / lead_task_close): completes every
     * open task of its follow-up chain and stops new follow-ups.
     */
    public function close(Request $request, LeadTask $leadTask)
    {
        abort_unless(LeadTask::canClose(Auth::user()), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $request->validate(['remark' => 'nullable|string|max:255']);

        $completed = $leadTask->closeChain(Auth::user(), $request->remark);
        $message = 'Task closed — no more follow-ups will be created'.($completed ? ' ('.$completed.' open task(s) completed).' : '.');

        if ($request->expectsJson()) {
            return response()->json(['status' => 'success', 'message' => $message]);
        }
        $request->session()->flash('message_success', $message);

        return redirect()->back();
    }
}
