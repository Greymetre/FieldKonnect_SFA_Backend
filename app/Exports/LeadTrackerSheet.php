<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * One styled sheet of the Lead Tracker export: a title line, a bold header
 * row with filters, frozen header + first columns, wrapped long text, and
 * colour-coded cells (e.g. lead health).
 *
 * @param  array  $widths  column letter => width (others get 16)
 * @param  array  $colors  column letter => [cell value (or "Prefix*") => hex fill]
 */
class LeadTrackerSheet extends DefaultValueBinder implements FromArray, WithTitle, WithEvents, WithCustomValueBinder
{
    public function __construct(
        private string $title,
        private string $caption,
        private array $headings,
        private array $rows,
        private array $widths = [],
        private array $colors = [],
        private int $freezeColumns = 1,
    ) {
    }

    /** Text stays text: a note starting with "=" or a phone number is never turned into a formula / number. */
    public function bindValue(Cell $cell, $value)
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function title(): string
    {
        return $this->title;
    }

    public function array(): array
    {
        return array_merge([[$this->caption], $this->headings], $this->rows ?: [['No data for these filters.']]);
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $lastCol = Coordinate::stringFromColumnIndex(count($this->headings));
                $lastRow = max(3, count($this->rows) + 2);

                $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
                $sheet->getStyle("A2:{$lastCol}2")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A8A']],
                    'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                ]);
                $sheet->getRowDimension(2)->setRowHeight(32);
                $sheet->setAutoFilter("A2:{$lastCol}{$lastRow}");
                $sheet->freezePane(Coordinate::stringFromColumnIndex($this->freezeColumns + 1).'3');
                $sheet->getStyle("A3:{$lastCol}{$lastRow}")->getAlignment()->setVertical(Alignment::VERTICAL_TOP)->setWrapText(true);

                for ($i = 1; $i <= count($this->headings); $i++) {
                    $letter = Coordinate::stringFromColumnIndex($i);
                    $sheet->getColumnDimension($letter)->setWidth($this->widths[$letter] ?? 16);
                }

                foreach ($this->colors as $letter => $map) {
                    for ($row = 3; $row <= $lastRow; $row++) {
                        $value = (string) $sheet->getCell($letter.$row)->getValue();
                        // Exact match, or a "Prefix*" key.
                        $color = $map[$value] ?? collect($map)->first(fn ($rgb, $key) => str_ends_with($key, '*') && str_starts_with($value, rtrim($key, '*')));
                        if ($color) {
                            $sheet->getStyle($letter.$row)->applyFromArray([
                                'font' => ['bold' => true],
                                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $color]],
                            ]);
                        }
                    }
                }
            },
        ];
    }
}
