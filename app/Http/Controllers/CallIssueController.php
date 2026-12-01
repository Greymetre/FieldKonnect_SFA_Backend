<?php

namespace App\Http\Controllers;

use App\Exports\CallIssueExport;
use App\Models\CallIssue;
use App\Models\CallManagementEntry;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class CallIssueController extends Controller
{
    public function index(Request $request)
    {
        abort_if(Gate::denies('call_management_access'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $issues = $this->issueQuery($request)
            ->latest('created_at')
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        $visibleIssues = CallIssue::query();
        if (! $this->canManage()) $visibleIssues->where('raised_by', auth()->id());

        $projects = (clone $visibleIssues)->whereNotNull('project_name')->where('project_name', '!=', '')
            ->distinct()->orderBy('project_name')->pluck('project_name');
        $agents = $this->canManage()
            ? User::whereIn('id', CallIssue::query()->select('raised_by'))->orderBy('name')->get(['id', 'name'])
            : collect();
        $statusCounts = (clone $visibleIssues)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $canManage = $this->canManage();

        return view('calls.issues', compact('issues', 'projects', 'agents', 'statusCounts', 'canManage'));
    }

    public function export(Request $request)
    {
        abort_if(Gate::denies('call_management_access'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $issues = $this->issueQuery($request)->latest('created_at')->latest('id')->get();

        return Excel::download(new CallIssueExport($issues), 'calling-issues-'.now()->format('Y-m-d').'.xlsx');
    }

    public function updateStatus(Request $request, CallIssue $callIssue)
    {
        abort_if(Gate::denies('call_management_access'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        abort_unless($this->canManage(), Response::HTTP_FORBIDDEN, 'You cannot update calling issues.');

        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(CallIssue::STATUSES))],
            'resolution_note' => ['nullable', 'string', 'max:1000'],
        ]);
        $isResolved = $validated['status'] === CallIssue::STATUS_RESOLVED;

        $callIssue->update([
            'status' => $validated['status'],
            'resolution_note' => $validated['resolution_note'] ?? null,
            'resolved_by' => $isResolved ? ($callIssue->resolved_by ?: auth()->id()) : null,
            'resolved_at' => $isResolved ? ($callIssue->resolved_at ?: now()) : null,
        ]);

        return back()->with('success', 'Issue status updated.');
    }

    /** Superadmin/Admin see and manage every issue; agents see the issues they raised. */
    private function canManage(): bool
    {
        return auth()->user()->hasRole('superadmin') || auth()->user()->hasRole('Admin');
    }

    private function issueQuery(Request $request)
    {
        $query = CallIssue::with([
            'entry.assignedUser:id,name', 'callLog', 'clientCallLog',
            'feedbackStatus:id,status_name,display_name',
            'raisedBy:id,name', 'resolvedBy:id,name',
        ]);

        if (! $this->canManage()) {
            $query->where('raised_by', auth()->id());
        } elseif ($request->filled('agent_id')) {
            $query->where('raised_by', $request->input('agent_id'));
        }

        if ($request->filled('project_name')) {
            $query->where('project_name', $request->input('project_name'));
        }
        if ($request->filled('status') && array_key_exists($request->input('status'), CallIssue::STATUSES)) {
            $query->where('status', $request->input('status'));
        }
        if (in_array($request->input('calling_type'), [CallManagementEntry::TYPE_CUSTOMER_CALLING, CallManagementEntry::TYPE_CLIENT_CALLING], true)) {
            $query->where('calling_type', $request->input('calling_type'));
        }
        if ($search = trim((string) $request->input('search'))) {
            $query->where(function ($searchQuery) use ($search) {
                $searchQuery->where('remark', 'like', '%'.$search.'%')
                    ->orWhere('project_name', 'like', '%'.$search.'%')
                    ->orWhereHas('entry', function ($entryQuery) use ($search) {
                        $entryQuery->where('firm_name', 'like', '%'.$search.'%')
                            ->orWhere('contact_person_name', 'like', '%'.$search.'%')
                            ->orWhere('mobile_number', 'like', '%'.$search.'%')
                            ->orWhere('caller_id', 'like', '%'.$search.'%');
                    });
            });
        }
        if ($request->filled('from_date') && preg_match('/^\d{4}-\d{2}-\d{2}$/', $request->input('from_date'))) {
            $query->whereDate('created_at', '>=', $request->input('from_date'));
        }
        if ($request->filled('to_date') && preg_match('/^\d{4}-\d{2}-\d{2}$/', $request->input('to_date'))) {
            $query->whereDate('created_at', '<=', $request->input('to_date'));
        }

        return $query;
    }
}
