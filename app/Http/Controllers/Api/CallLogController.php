<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CallLog;
use App\Models\Lead;
use App\Models\LeadLog;
use App\Models\Status;
use App\Models\User;
use App\Services\LeadCallService;
use App\Services\CallTranscriptionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Throwable;

class CallLogController extends Controller
{
    private const MOBILE_CALL_RELATIONS = [
        'user:id,name',
        'lead:id,company_name',
        'lead.contacts:id,lead_id,name,phone_number',
        'contact:id,name',
        'feedbackStatus:id,status_name,display_name',
    ];

    /**
     * Statuses offered after a lead call: the lead statuses themselves, so the
     * agent updates the lead's status while recording the call outcome.
     */
    public function feedbackStatuses()
    {
        $statuses = Status::query()
            ->where('module', 'LeadStatus')
            ->where('active', 'Y')
            ->select('id', 'status_name', 'display_name', 'status_message')
            ->orderBy('id')
            ->get();
        $pending = ['id' => 0, 'status_name' => 'pending', 'display_name' => 'Pending', 'status_message' => null];

        return response()->json([
            'success' => true,
            'data' => collect([$pending])->merge($statuses->toArray())->values(),
        ]);
    }

    public function submitFeedback(Request $request)
    {
        $user = $request->user('users');

        // New app (same as CRM): call_status (outcome) + status (lead type) + remark,
        // with follow-up date/time for "Call Back" / "Call Done" details.
        if ($request->has('call_status') || $request->has('remark')) {
            $request->validate(['call_log_id' => ['required', 'integer']]);
            $callLog = CallLog::query()
                ->whereKey($request->call_log_id)
                ->where('user_id', $user->id)
                ->firstOrFail();
            // Remark already saved (e.g. in the CRM while the app sheet was open): keep it.
            if (trim((string) $callLog->remark) !== '') {
                return response()->json([
                    'success' => false,
                    'already_saved' => true,
                    'message' => 'The remark for this call was already saved.',
                ], 409);
            }
            $service = app(LeadCallService::class);
            $next = $service->recordOutcome($callLog, $service->validatedOutcome($request, (bool) $callLog->lead_id), $user);

            return response()->json([
                'success' => true,
                'message' => 'Call remark saved.',
                'data' => ['call_log_id' => $callLog->id, 'message' => $callLog->remark],
                'next_contact' => $next,
            ]);
        }

        // Older app builds: feedback_status_id (lead type) + message.
        $validated = $request->validate([
            'call_log_id' => ['required', 'integer'],
            'feedback_status_id' => ['required', 'integer', 'min:0'],
            'message' => ['required', 'string', 'max:1000'],
        ]);

        $callLog = CallLog::query()
            ->whereKey($validated['call_log_id'])
            ->where('user_id', $user->id)
            ->firstOrFail();

        $status = app(LeadCallService::class)->saveFeedback($callLog, (int) $validated['feedback_status_id'], $validated['message'], $user);

        return response()->json([
            'success' => true,
            'message' => 'Call feedback saved successfully.',
            'data' => [
                'call_log_id' => $callLog->id,
                'feedback_status' => $status ? $status->only(['id', 'status_name', 'display_name']) : ['id' => 0, 'status_name' => 'pending', 'display_name' => 'Pending'],
                'message' => $callLog->remark,
            ],
        ]);
    }

    /**
     * Latest finished lead call (outbound or answered inbound) that still needs
     * feedback. The app checks this when it returns to the foreground, which
     * covers inbound callbacks and calls whose status polling was interrupted.
     */
    public function pendingFeedback(Request $request)
    {
        $user = $request->user('users');

        // Only the user's most recent lead call is ever prompted, and only while it
        // has no remark. Older calls without a remark are not prompted one after
        // another, and a call whose remark was saved (in the app or the CRM) is
        // never prompted again.
        $latest = CallLog::with(['lead:id,company_name,status', 'lead.contacts:id,lead_id,name', 'contact:id,name'])
            ->where('user_id', $user->id)
            ->whereNotNull('lead_id')
            ->whereNull('call_management_entry_id')
            ->latest('started_at')
            ->latest('id')
            ->first();
        $callLog = $latest
            && trim((string) $latest->remark) === ''
            && $latest->completed_at
            && $latest->completed_at->gte(now()->subHours(6))
            && ($latest->direction === 'outbound' || $latest->answered_at)
            ? $latest : null;

        return response()->json([
            'success' => true,
            'data' => $callLog ? [
                'call_log_id' => $callLog->id,
                'lead_id' => $callLog->lead_id,
                'lead_status_id' => (int) ($callLog->lead?->status ?? 0),
                'direction' => $callLog->direction,
                'customer_name' => $callLog->contact?->name ?: $callLog->lead?->contacts->first()?->name ?: $callLog->lead?->company_name ?: 'Customer',
                'lead_contact_id' => $callLog->lead_contact_id,
                'company_name' => $callLog->lead?->company_name,
                'number' => $callLog->number,
                'duration' => (int) $callLog->duration,
            ] : null,
        ]);
    }

    /** One lead call in the same shape as the mobile call history, for opening Call Details directly. */
    public function showMobileCall(Request $request, CallLog $callLog)
    {
        $this->authorizeMobileCall($request, $callLog);
        $callLog->load(self::MOBILE_CALL_RELATIONS);

        return response()->json(['success' => true, 'data' => $this->mobileCallItem($callLog)]);
    }

    private function mobileCallItem(CallLog $log): array
    {
        // A call log can remain after its lead/contact has been deleted.
        // Do not let an orphaned log fail the complete mobile listing.
        $contact = $this->contactFor($log);
        // Connected = agent and customer actually talked; the recording link is separate.
        $connected = $log->isConnected();

        $recordingPlayUrl = null;
        if (!empty($log->recording_url)) {
            try {
                $recordingPlayUrl = URL::temporarySignedRoute(
                    'api.call-recordings.play',
                    now()->addHour(),
                    ['callLog' => $log->id]
                );
            } catch (Throwable $exception) {
                Log::warning('Could not generate call recording URL.', [
                    'call_log_id' => $log->id,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        return [
            'id' => $log->id,
            'lead_id' => $log->lead_id,
            'agent_name' => $log->user?->name,
            'direction' => $log->direction ?: 'outbound',
            'customer_name' => $contact?->name ?: $log->lead?->company_name ?: 'Unknown customer',
            'company_name' => $log->lead?->company_name,
            'number' => $log->number,
            'started_at' => optional($log->started_at)->toIso8601String(),
            'duration' => (int) $log->duration,
            'recording_duration' => $log->recording_duration,
            'connected' => $connected,
            'remark' => $log->remark,
            'feedback_status' => $log->feedbackStatus,
            'recording_play_url' => $recordingPlayUrl,
        ];
    }

    /** The dialled contact, falling back to a number match, then the first contact (same as the web). */
    private function contactFor(CallLog $log)
    {
        if ($log->contact) {
            return $log->contact;
        }
        $contacts = $log->lead?->contacts ?? collect();
        $target = substr(preg_replace('/\D+/', '', (string) $log->number), -10);

        return $contacts->first(fn ($contact) => $target !== '' && substr(preg_replace('/\D+/', '', (string) $contact->phone_number), -10) === $target)
            ?? $contacts->first();
    }

    /**
     * Agents whose lead calls the user may see: null = everyone (admins),
     * otherwise their own calls plus everyone reporting to them, at any level.
     */
    private function visibleCallUserIds(User $user): ?array
    {
        if ($user->hasRole('superadmin') || $user->hasRole('Admin')) {
            return null;
        }

        return array_values(array_unique(array_map('intval', [$user->id, ...getUsersReportingToAuth($user->id)])));
    }

    /** Transcript for one lead call; checks a running job once per request. */
    public function transcript(Request $request, CallLog $callLog, CallTranscriptionService $transcription)
    {
        $this->authorizeMobileCall($request, $callLog);
        $transcription->sync($callLog);

        return response()->json(['success' => true, 'data' => $this->transcriptPayload($callLog, $transcription)]);
    }

    public function generateTranscript(Request $request, CallLog $callLog, CallTranscriptionService $transcription)
    {
        $this->authorizeMobileCall($request, $callLog);
        $user = $request->user('users');
        // Transcribing another agent's call needs the same permission as on the web.
        abort_unless(
            (int) $callLog->user_id === (int) $user->id || $user->hasRole('superadmin') || $user->can('call_management_transcribe'),
            403,
            'You cannot generate a transcript for this call.'
        );
        if (empty($callLog->recording_url)) {
            return response()->json(['success' => false, 'message' => 'Recording is not available for this call.'], 422);
        }

        $running = $callLog->transcription_status === 'processing' && $callLog->sarvam_job_id
            && $callLog->updated_at?->gt(now()->subMinutes(15));
        if (! $running && ($callLog->transcription_status !== 'completed' || $request->boolean('regenerate'))) {
            $transcription->start($callLog);
        }

        return response()->json([
            'success' => $callLog->transcription_status !== 'failed',
            'message' => $callLog->transcription_status === 'failed' ? 'Transcript could not be generated. Please try again.' : 'Generating transcript.',
            'data' => $this->transcriptPayload($callLog, $transcription),
        ]);
    }

    private function authorizeMobileCall(Request $request, CallLog $callLog): void
    {
        $user = $request->user('users');
        abort_unless($callLog->lead_id && ! $callLog->call_management_entry_id, 404);
        $userIds = $this->visibleCallUserIds($user);
        abort_unless($userIds === null || in_array((int) $callLog->user_id, $userIds, true), 403, 'You cannot access this call.');
    }

    private function transcriptPayload(CallLog $callLog, CallTranscriptionService $transcription): array
    {
        $status = $callLog->transcription_status;
        if ($status === 'processing' && ! ($callLog->sarvam_job_id && $callLog->updated_at?->gt(now()->subMinutes(15)))) {
            $status = 'failed';
        }

        return [
            'status' => $status ?: 'not_requested',
            'recording_available' => ! empty($callLog->recording_url),
            'conversation' => $status === 'completed' ? $transcription->conversation($callLog) : [],
            'transcript' => $status === 'completed' ? $callLog->transcript : null,
        ];
    }

    public function mobileHistory(Request $request)
    {
        try {
            return $this->mobileHistoryResponse($request);
        } catch (Throwable $exception) {
            $reference = (string) \Illuminate\Support\Str::uuid();

            Log::error('Mobile call history failed.', [
                'reference' => $reference,
                'user_id' => $request->user('users')?->id,
                'exception' => $exception,
            ]);

            // A listing failure must never be interpreted by the app as an
            // expired login. Keep the authenticated session/token untouched.
            return response()->json([
                'success' => false,
                'status' => false,
                'message' => 'Call history is temporarily unavailable.',
                'data' => [],
                'summary' => [
                    'attempts' => 0,
                    'connected' => 0,
                    'not_connected' => 0,
                    'duration' => 0,
                ],
                'pagination' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => min(100, max(1, (int) $request->input('page_size', 30))),
                    'total' => 0,
                ],
                'error_reference' => $reference,
            ], 200);
        }
    }

    private function mobileHistoryResponse(Request $request)
    {
        $user = $request->user('users');
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated. Please login again.',
            ], 401);
        }

        if (!$user->call_management) {
            return response()->json([
                'success' => false,
                'message' => 'Call history is not enabled for this user.',
            ], 403);
        }

        // "all" (no date limit) is used by the current app; older builds send today/weekly/monthly.
        $period = $request->input('period', 'weekly');
        // Lead calls only, like the web Lead Call History. Call Management calls
        // have no lead and used to show here as "Unknown customer".
        $query = CallLog::with(self::MOBILE_CALL_RELATIONS)
            ->whereNotNull('lead_id')
            ->whereNull('call_management_entry_id');

        $userIds = $this->visibleCallUserIds($user);
        if ($userIds !== null) {
            $query->whereIn('user_id', $userIds);
        }
        // One agent, within the calls visible above.
        if ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->user_id);
        }

        if ($period === 'today') {
            $query->whereDate('started_at', today());
        } elseif ($period === 'monthly') {
            $query->where('started_at', '>=', now()->startOfMonth());
        } elseif ($period !== 'all') {
            $query->where('started_at', '>=', now()->startOfWeek());
        }

        // Optional date range (Y-m-d), inclusive of both days.
        foreach (['start_date' => '>=', 'end_date' => '<='] as $key => $operator) {
            $date = (string) $request->input($key, '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $query->whereDate('started_at', $operator, $date);
            }
        }

        if (in_array($request->input('direction'), ['inbound', 'outbound'], true)) {
            $query->where('direction', $request->input('direction'));
        }

        $search = trim((string) $request->input('q', $request->input('search', '')));
        if ($search !== '') {
            $query->where(function ($searchQuery) use ($search) {
                $searchQuery->where('number', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($userQuery) => $userQuery->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('lead', function ($leadQuery) use ($search) {
                        $leadQuery->where('company_name', 'like', "%{$search}%")
                            ->orWhereHas('contacts', function ($contactQuery) use ($search) {
                                $contactQuery->where('name', 'like', "%{$search}%");
                            });
                    });
            });
        }

        $summaryQuery = clone $query;
        // Connection filter is applied after the summary so the cards keep counting all calls.
        $listQuery = clone $query;
        if ($request->input('status') === 'connected') {
            $listQuery->whereNotNull('connected_at');
        } elseif ($request->input('status') === 'not_connected') {
            $listQuery->whereNull('connected_at');
        } elseif ($request->input('status') === 'no_remark') {
            $listQuery->whereNull('feedback_status_id');
        }
        $attempts = (clone $summaryQuery)->count();
        $connected = (clone $summaryQuery)->whereNotNull('connected_at')->count();
        $duration = (clone $summaryQuery)->whereNotNull('connected_at')->sum('duration');
        $pageSize = min(100, max(1, (int) $request->input('page_size', 30)));
        $logs = $listQuery->latest('started_at')->latest('id')->paginate($pageSize);

        $items = $logs->getCollection()->map(fn (CallLog $log) => $this->mobileCallItem($log))->values();

        return response()->json([
            'success' => true,
            'data' => $items,
            'summary' => [
                'attempts' => $attempts,
                'connected' => $connected,
                'not_connected' => max(0, $attempts - $connected),
                'duration' => (int) $duration,
            ],
            'pagination' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
            ],
        ]);
    }

    public function playRecording(CallLog $callLog)
    {
        abort_if(empty($callLog->recording_url), 404, 'Recording not available.');

        $recording = Http::withBasicAuth(
            config('services.plivo.auth_id'),
            config('services.plivo.auth_token')
        )->timeout(30)->get($callLog->recording_url);

        abort_unless($recording->successful(), 502, 'Unable to load recording.');

        return response($recording->body(), 200, [
            'Content-Type' => $recording->header('Content-Type') ?: 'audio/mpeg',
            'Content-Disposition' => 'inline; filename="call-'.$callLog->id.'.mp3"',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * Store a new call log.
     */
    public function store(Request $request)
    {
        try {
            $validator = \Validator::make($request->all(), [
                'lead_id'    => 'required|exists:leads,id',
                'started_at' => 'required|date',
                'duration'   => 'required|integer|min:0',
                'status'     => 'required|in:0,1', // 0 = No Response, 1 = Received
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors'  => $validator->errors(),
                ], 422); // 422 Unprocessable Entity
            }

            $callLog = CallLog::create([
                'user_id'    => $request->user()->id,
                'lead_id'    => $request->lead_id,
                'number'     => $request->number,
                'started_at' => date('Y-m-d H:i:s', strtotime($request->started_at)),
                'duration'   => $request->duration ?? 0,
                'status'     => $request->status,
            ]);
            return response()->json([
                'success' => true,
                'message' => 'Call log created successfully',
                'data'    => $callLog,
            ], 200);
        } catch (\Exception $e) {
            Log::info($e);
            return response()->json([
                'success' => false,
                'message' => 'Call log created successfully',
                'data'    => [],
            ], 200);
        }
    }

    /**
     * Get call logs (optionally filter by user or lead).
     */
    public function index(Request $request)
    {
        $user = $request->user('users');
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated. Please login again.',
            ], 401);
        }

        $user_ids = getUsersReportingToAuth($user->id);
        $users = User::select('id', 'name')->where('active', 'Y');
        $pageSize = min(100, max(1, (int) $request->input('page_size', 20)));

        if (!$user->hasRole('superadmin') && !$user->hasRole('Admin')) {
            $users = $users->whereIn('id', $user_ids);
        }
        $users = $users->get();

        // Base query
        $query = CallLog::with(['user:id,name', 'lead:id,company_name', 'lead.contacts:id,lead_id,name']);

        if ($request->has('user_id') && !empty($request->user_id)) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->has('date') && !empty($request->date)) {
            $query->whereDate('started_at', $request->date);
        }

        if (!$user->hasRole('superadmin') && !$user->hasRole('Admin')) {
            $query->whereIn('user_id', $user_ids); // ✅ should be user_id not id
        }

        if ($request->has('lead_id')) {
            $query->where('lead_id', $request->lead_id);
        }

        $summaryQuery = clone $query;
        $totalDuration = (int) (clone $summaryQuery)->sum('duration');
        $callDialed = (clone $summaryQuery)->count();
        $connected = (clone $summaryQuery)->where('status', 1)->count();
        $noResponse = (clone $summaryQuery)->where('status', 0)->count();
        $logs = $query->latest('started_at')->paginate($pageSize);

        $items = $logs->getCollection()->map(function (CallLog $log) {
            $contact = $log->lead?->contacts->first();
            $duration = max(0, (int) $log->duration);

            return array_merge($log->toArray(), [
                'contact_name' => $contact?->name ?: '',
                'duration' => sprintf('%02d:%02d', intdiv($duration, 60), $duration % 60),
            ]);
        })->values();

        return response()->json([
            'success' => true,
            'data'    => $items,
            'users'   => $users,
            'call_dialted'   => $callDialed,
            'connected'      => $connected,
            'no_response'    => $noResponse,
            'total_duration' => gmdate('H:i:s', $totalDuration),
        ]);
    }

    public function last_call(Request $request)
    {
        $user = $request->user('users');
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated. Please login again.',
            ], 401);
        }

        $user_id = $user->id;
        $last_call = CallLog::where('user_id', $user_id)->latest()->first();
        $data['last_call_id'] = $last_call ? $last_call->id : '';
        $data['last_call_remark'] = $last_call ? ($last_call->remark ? true : false) : true;
        $data['lead_type'] = $last_call?->lead?->status_is?->status_name ?? ($last_call ? 'lead not found' : '');
        $data['lead_type_id'] = $last_call ? ($last_call->lead ? $last_call->lead->status : 'lead not found') : '';
        $data['all_types'] = Status::where('module', 'LeadStatus')->select('id', 'display_name')->get();
        return response()->json([
            'success' => true,
            'data'    => $data,
        ]);
    }

    public function update_remark(Request $request)
    {
        $validator = \Validator::make($request->all(), [
            'id' => 'required',
            'remark' => 'required',
            'lead_type_id' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'data'    => $validator->errors(),
            ]);
        }

        $last_call = CallLog::with('lead')->findOrFail($request->id);

        if (!$last_call) {
            return response()->json([
                'success' => false,
                'data'    => 'Call log not found',
            ]);
        }

        $last_call->remark = $request->remark;
        $last_call->save();

        // Update the related lead status
        if ($last_call->lead) {
            $old_status = Status::where('id', $last_call->lead->status)->first();
            $last_call->lead->status = $request->lead_type_id;
            $last_call->lead->save();
            $new_status = Status::where('id', $request->lead_type_id)->first();
            $msg = 'Lead move from ' . $old_status->display_name . ' to ' . $new_status->display_name .
                ' by ' . Auth::user()->name;
            LeadLog::create([
                'lead_id' => $last_call->lead->id,
                'message' => $msg,
                'created_by' => Auth::id(),
            ]);
        }
        return response()->json([
            'success' => true,
            'data'    => $last_call,
        ]);
    }
}
