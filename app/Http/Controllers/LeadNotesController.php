<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

use DataTables;
use Auth;

use App\Models\Lead;
use App\Models\LeadLog;
use App\Models\LeadNote;
use App\Services\LeadDraftService;

class LeadNotesController extends Controller
{
    

  


    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
   public function store(Request $request)
    {
        $existing = $request->note_id ? LeadNote::where('id', $request->note_id)->first() : null;
        $type = $existing->type ?? $request->input('type', LeadNote::TYPE_NOTE);
        $isDraft = in_array($type, [LeadNote::TYPE_EMAIL, LeadNote::TYPE_LINKEDIN], true);

        $request->validate([
            'lead_id' => 'required',
            'note' => 'required',
            'type' => 'nullable|in:'.implode(',', LeadNote::TYPES),
            // Drafts go to the user picked here for approval.
            'approver_id' => [$isDraft ? 'required' : 'nullable', 'integer', 'exists:users,id'],
            // ...and are written for one contact of the lead.
            'lead_contact_id' => [$isDraft ? 'required' : 'nullable', 'integer'],
        ], [
            'approver_id.required' => 'Please choose who should approve this draft.',
            'lead_contact_id.required' => 'Please choose the contact this draft is for.',
        ]);
        $drafts = app(LeadDraftService::class);
        $contactId = $isDraft ? $drafts->validContactId($request->lead_contact_id, (int) $request->lead_id) : null;

        $labels = [
            LeadNote::TYPE_NOTE => ['Lead Note', 'notes'],
            LeadNote::TYPE_EMAIL => ['Email draft', 'email-drafts'],
            LeadNote::TYPE_LINKEDIN => ['LinkedIn draft', 'linkedin-drafts'],
        ];
        [$label, $tab] = $labels[$type] ?? $labels[LeadNote::TYPE_NOTE];

        if ($existing && ($existing->isLockedFor(Auth::user()) || $existing->isRejected())) {
            return redirect()->back()->with('lead_tab', $tab)
                ->withErrors(['note' => $existing->isRejected()
                    ? 'This draft was rejected and can no longer be edited. Please write a new draft.'
                    : 'This draft is approved and can no longer be edited.']);
        }

        $approverId = $isDraft ? (int) $request->approver_id : null;
        if ($existing) {
            $updates = ['note' => $request->note, 'lead_id' => $request->lead_id];
            if ($isDraft) {
                $updates['approver_id'] = $approverId;
                $updates['lead_contact_id'] = $contactId;
            } else {
                $updates['created_by'] = Auth::id();
            }
            $approverChanged = $isDraft && (int) $existing->approver_id !== $approverId;
            $wasSentBack = $isDraft && $existing->needsChanges();
            $existing->update($updates);
            if ($wasSentBack) {
                // Edited after the approver's feedback: back to the approver for approval.
                $drafts->afterAgentEdit($existing, Auth::user());
                $request->session()->flash('message_success', $label.' updated and sent back to '.($existing->approver->name ?? 'the approver').' for approval.');
            } else {
                $request->session()->flash('message_success', $label.' updated successfully.');
                if ($approverChanged && ! $existing->isDecided()) {
                    $this->notifyApprover($existing, $label);
                }
            }
        } else {
            $draft = LeadNote::create([
                'type' => $type,
                'note' => $request->note,
                'lead_id' => $request->lead_id,
                'lead_contact_id' => $contactId,
                'created_by' => Auth::id(),
                'approver_id' => $approverId,
            ]);
            $request->session()->flash('message_success', $isDraft
                ? $label.' sent to '.($draft->approver->name ?? 'the approver').' for approval.'
                : $label.' added successfully.');
            if ($isDraft) {
                $this->notifyApprover($draft, $label);
            }
        }

        // Reopen the tab the entry was saved from.
        return redirect()->back()->with('lead_tab', $tab);
    }

    /** Tell the chosen approver a draft is waiting for them. */
    private function notifyApprover(LeadNote $draft, string $label): void
    {
        if (! $draft->approver_id || (int) $draft->approver_id === (int) Auth::id()) {
            return;
        }
        $company = Str::limit($draft->lead->company_name ?? '', 30);
        $msg = '✉️ '.Auth::user()->name.' sent you a '.strtolower($label).' for '.$company.' to approve.';
        SendPushNotification($draft->approver_id, $msg, 'lead');
        StoreLeadNotification($draft->lead_id, 'Draft Approval', $msg, $draft->approver_id, 'lead');
    }

    // public function update(Request $request, LeadNote $leadNote)
    // {
    //      $rules = [
    //         'lead_id'=>'required',
    //         'note'=>'required',
            
    //     ];

    //     $request->validate($rules);
    //     $data = $request->all();
    //     $created_by = Auth::id(); 
    //     $lead_note = LeadNote::where(['id'=>$leadNote->id])->first();
    //     if($lead_note){
    //          $lead_note->update(['note'=>$request->note,'lead_id'=>$request->lead_id,'created_by'=>$created_by]);
    //          $request->session()->flash('message_success',__('Lead Note Added successfully.'));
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
    /**
     * Mark an approved email / LinkedIn draft as sent (or undo it). A sent draft
     * leaves the "Drafts approved" list on the agent's Lead Dashboard.
     */
    public function markSent(Request $request, LeadNote $leadNote)
    {
        abort_unless(in_array($leadNote->type, [LeadNote::TYPE_EMAIL, LeadNote::TYPE_LINKEDIN], true), Response::HTTP_NOT_FOUND);
        abort_unless($leadNote->canBeMarkedSentBy(Auth::user()), Response::HTTP_FORBIDDEN, 'Only an approved draft can be marked as sent, by its writer or an approver.');

        $undo = $request->boolean('undo');
        $label = $leadNote->type === LeadNote::TYPE_LINKEDIN ? 'LinkedIn draft' : 'Email draft';
        if ($undo !== ! $leadNote->sent_at) {
            $leadNote->update($undo ? ['sent_at' => null, 'sent_by' => null] : ['sent_at' => now(), 'sent_by' => Auth::id()]);
            if ($leadNote->lead_id) {
                LeadLog::create([
                    'lead_id' => $leadNote->lead_id,
                    'message' => $label.($leadNote->contact ? ' for '.$leadNote->contact->name : '')
                        .($undo ? ' marked as not sent' : ' marked as sent').' by '.Auth::user()->name,
                    'created_by' => Auth::id(),
                ]);
            }
        }
        $message = $undo ? $label.' marked as not sent.' : $label.' marked as sent.';

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => $message, 'sent' => ! $undo]);
        }
        $request->session()->flash('message_success', $message);

        return redirect()->back()->with('lead_tab', $leadNote->type === LeadNote::TYPE_LINKEDIN ? 'linkedin-drafts' : 'email-drafts');
    }

    public function destroy(Request $request, LeadNote $leadNote)
    {
        $type = $leadNote->type;
        if ($leadNote->isApproved() && ! $leadNote->canBeApprovedBy(Auth::user())) {
            return redirect()->back()->with('lead_tab', ['email' => 'email-drafts', 'linkedin' => 'linkedin-drafts'][$type] ?? 'notes')
                ->withErrors(['note' => 'This draft is approved and can no longer be deleted.']);
        }
        $leadNote->delete();
        $label = ['email' => 'Email draft', 'linkedin' => 'LinkedIn draft'][$type] ?? 'Lead Note';
        $request->session()->flash('message_success', $label.' deleted successfully.');
        return redirect()->back()->with('lead_tab', ['email' => 'email-drafts', 'linkedin' => 'linkedin-drafts'][$type] ?? 'notes');
    }
}
