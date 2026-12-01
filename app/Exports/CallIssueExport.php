<?php

namespace App\Exports;

use App\Models\CallManagementEntry;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class CallIssueExport implements FromCollection, WithHeadings, WithMapping, ShouldAutoSize
{
    public function __construct(private Collection $issues)
    {
    }

    public function collection(): Collection
    {
        return $this->issues;
    }

    public function headings(): array
    {
        return [
            'Project Name', 'Issue ID', 'Issue Date & Time', 'Issue Status',
            'Calling Type', 'Call ID', 'Call Date & Time', 'Duration', 'Call Status',
            'Agent Status', 'Issue / Remark', 'Raised By',
            'Caller ID', 'Parent Name', 'Firm Name', 'Contact Person Name',
            'Mobile Number', 'Customer Type', 'Assigned To',
            'Address', 'Pincode', 'City', 'District', 'State',
            'Point Column 1', 'Point Column 2', 'Point Column 3', 'Point Column 4',
            'Resolution Note', 'Resolved By', 'Resolved At',
        ];
    }

    public function map($issue): array
    {
        $entry = $issue->entry;
        $isClient = $issue->calling_type === CallManagementEntry::TYPE_CLIENT_CALLING;
        $log = $isClient ? $issue->clientCallLog : $issue->callLog;
        $duration = (int) $issue->duration;

        return [
            $issue->project_name ?: optional($entry)->project_name,
            $issue->id,
            optional($issue->created_at)->format('d/m/Y h:i A'),
            $issue->statusLabel(),
            $isClient ? 'Client Calling' : 'Customer Calling',
            $log ? ($log->public_id ?? $log->id) : null,
            optional($issue->call_started_at)->format('d/m/Y h:i A'),
            sprintf('%02d:%02d:%02d', intdiv($duration, 3600), intdiv($duration % 3600, 60), $duration % 60),
            $issue->callStatusLabel(),
            optional($issue->feedbackStatus)->display_name ?: optional($issue->feedbackStatus)->status_name,
            $issue->remark,
            optional($issue->raisedBy)->name,
            optional($entry)->caller_id,
            optional($entry)->parent_name,
            optional($entry)->firm_name,
            optional($entry)->contact_person_name,
            optional($entry)->mobile_number ?: ($isClient ? optional($log)->customer_number : optional($log)->number),
            optional($entry)->customer_type,
            optional(optional($entry)->assignedUser)->name,
            optional($entry)->address,
            optional($entry)->pincode,
            optional($entry)->city,
            optional($entry)->district,
            optional($entry)->state,
            optional($entry)->custom_column_1,
            optional($entry)->custom_column_2,
            optional($entry)->custom_column_3,
            optional($entry)->custom_column_4,
            $issue->resolution_note,
            optional($issue->resolvedBy)->name,
            optional($issue->resolved_at)->format('d/m/Y h:i A'),
        ];
    }
}
