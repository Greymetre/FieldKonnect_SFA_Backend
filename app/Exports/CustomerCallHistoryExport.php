<?php

namespace App\Exports;

use App\Models\CallManagementEntry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Events\AfterSheet;

class CustomerCallHistoryExport implements FromCollection, WithHeadings, WithMapping, ShouldAutoSize, WithEvents
{
    private const RECORDING_COLUMN = 'Z';

    public function __construct(private Collection $callLogs, private string $historyType = CallManagementEntry::TYPE_CUSTOMER_CALLING)
    {
    }

    public function collection(): Collection
    {
        return $this->callLogs;
    }

    public function headings(): array
    {
        return [
            'Call ID', 'Project Name', 'Caller ID', 'Parent Name', 'Firm Name',
            'Contact Person Name', 'Mobile Number', 'Customer Type',
            'Address', 'Pincode', 'City', 'District', 'State',
            'Point Column 1', 'Point Column 2', 'Point Column 3',
            'Point Column 4', 'Status', 'Direction', 'Agent', 'Date & Time',
            'Duration', 'Call Status', 'Agent Status', 'Notes', 'Call Recording',
        ];
    }

    public function map($callLog): array
    {
        $isClient = $this->historyType === CallManagementEntry::TYPE_CLIENT_CALLING;
        $duration = (int) $callLog->duration;
        $callStatus = $isClient
            ? ($callLog->status ?: 'Initiated')
            : ($duration > 0 || $callLog->recording_url || (int) $callLog->status === 1
                ? 'Completed'
                : ($callLog->plivo_status ?: 'Initiated'));
        $entry = $isClient ? $callLog->entry : $callLog->callManagementEntry;
        $agent = $isClient ? $callLog->assignedAgent : $callLog->user;

        return [
            $callLog->public_id ?? $callLog->id,
            optional($entry)->project_name,
            optional($entry)->caller_id,
            optional($entry)->parent_name,
            optional($entry)->firm_name,
            optional($entry)->contact_person_name,
            optional($entry)->mobile_number ?: ($isClient ? $callLog->customer_number : $callLog->number),
            optional($entry)->customer_type,
            optional($entry)->address,
            optional($entry)->pincode,
            optional($entry)->city,
            optional($entry)->district,
            optional($entry)->state,
            optional($entry)->custom_column_1,
            optional($entry)->custom_column_2,
            optional($entry)->custom_column_3,
            optional($entry)->custom_column_4,
            optional($entry)->status,
            $isClient ? ucfirst($callLog->direction) : 'Outbound',
            optional($agent)->name,
            optional($callLog->started_at)->format('d/m/Y h:i A'),
            sprintf('%02d:%02d:%02d', intdiv($duration, 3600), intdiv($duration % 3600, 60), $duration % 60),
            $callStatus,
            optional($callLog->feedbackStatus)->display_name ?: optional($callLog->feedbackStatus)->status_name,
            $callLog->remark,
            $this->recordingUrl($callLog, $isClient),
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $lastRow = $sheet->getHighestRow();

                for ($row = 2; $row <= $lastRow; $row++) {
                    $cell = $sheet->getCell(self::RECORDING_COLUMN.$row);
                    $url = (string) $cell->getValue();

                    if (str_starts_with($url, 'http')) {
                        $cell->getHyperlink()->setUrl($url);
                        $sheet->getStyle(self::RECORDING_COLUMN.$row)->getFont()->setUnderline(true)->getColor()->setRGB('0563C1');
                    }
                }
            },
        ];
    }

    private function recordingUrl($callLog, bool $isClient): string
    {
        if (empty($callLog->recording_url)) {
            return 'Not available';
        }

        // Signed, login-free link: playable in any browser by anyone who has it.
        $path = $isClient
            ? URL::signedRoute('public.call-recording.client', ['clientCallLog' => $callLog], null, false)
            : URL::signedRoute('public.call-recording.customer', ['callLog' => $callLog], null, false);

        return url($path);
    }
}
