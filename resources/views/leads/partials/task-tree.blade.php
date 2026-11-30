{{--
    Lead tasks grouped by follow-up chain: each first task, with its
    follow-ups (#1, #2 ...) nested underneath in order.
--}}
@php
    $taskIds = $lead_tasks->pluck('id')->all();
    // A follow-up whose first task was deleted is shown as a first task.
    $isChainRoot = fn ($task) => ! $task->root_task_id || ! in_array($task->root_task_id, $taskIds);
    $taskRoots = $lead_tasks->filter($isChainRoot)->values();
    $taskFollowUps = $lead_tasks->reject($isChainRoot)->groupBy('root_task_id')
        ->map(fn ($items) => $items->sortBy('follow_up_no')->values());
    $canCloseTask = \App\Models\LeadTask::canClose(auth()->user());
@endphp
<ul class="list-group list-group-flush list-task contact-list lead-task-list">
    @foreach($taskRoots as $chainRoot)
        @php $chainFollowUps = $taskFollowUps->get($chainRoot->id, collect()); @endphp
        @include('leads.partials.task-item', ['lead_task' => $chainRoot, 'chainRoot' => $chainRoot, 'chainCount' => $chainFollowUps->count()])
        @if($chainFollowUps->isNotEmpty())
        <li class="task-chain">
            <ul class="list-unstyled m-0">
                @foreach($chainFollowUps as $followUp)
                @include('leads.partials.task-item', ['lead_task' => $followUp, 'chainRoot' => $chainRoot, 'chainCount' => 0])
                @endforeach
            </ul>
        </li>
        @endif
    @endforeach
</ul>
