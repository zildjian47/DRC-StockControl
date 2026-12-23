<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExcelExportService
{
    private const COLOR_NAVY       = '0F1E33';
    private const COLOR_SUB_TEXT   = '475569';
    private const COLOR_ZEBRA      = 'F8FAFC';
    private const COLOR_GROUP_BG   = 'DBEAFE';
    private const COLOR_SUBTOT_BG  = 'F1F5F9';
    private const COLOR_SUBTOT_BRD = '94A3B8';
    private const COLOR_TOTAL_BG   = 'E2E8F0';
    private const COLOR_BORDER     = 'CBD5E1';

    /**
     * Unduh file .xlsx 1 sheet dengan tabel asli berformat (bukan CSV).
     *
     * @param  array<int, array{label:string, type?:string, width?:int}>  $columns
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<int, mixed>|null  $totalsRow
     */
    public function downloadSingleSheet(
        string $filename,
        string $sheetTitle,
        string $reportTitle,
        string $filterSummary,
        array $columns,
        array $rows,
        ?array $totalsRow = null,
        ?string $sourceFeature = null
    ): StreamedResponse {
        return $this->downloadMultiSheet($filename, [
            [
                'sheet_title'    => $sheetTitle,
                'report_title'   => $reportTitle,
                'source_feature' => $sourceFeature,
                'filter_summary' => $filterSummary,
                'columns'        => $columns,
                'rows'           => $rows,
                'totals_row'     => $totalsRow,
            ],
        ]);
    }

    /**
     * Unduh file .xlsx multi-sheet.
     *
     * @param  array<int, array{
     *     sheet_title:string,
     *     report_title:string,
     *     source_feature?:string|null,
     *     filter_summary?:string,
     *     columns:array<int, array{label:string, type?:string, width?:int}>,
     *     rows:array<int, array<int, mixed>>,
     *     row_meta?:array<int, string>,
     *     data_count?:int|null,
     *     totals_row?:array<int, mixed>|null
     * }>  $sheets
     */
    public function downloadMultiSheet(string $filename, array $sheets): StreamedResponse
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('DRC Stock Control')
            ->setCompany('PT. Dian Raya Cipta')
            ->setTitle(pathinfo($filename, PATHINFO_FILENAME));

        $spreadsheet->getDefaultStyle()->getFont()
            ->setName('Calibri')
            ->setSize(10);

        $exportedAt = Carbon::now()->format('d M Y, H:i') . ' WIB';
        $exportedBy = Auth::user()?->name ?? 'PPIC';

        foreach ($sheets as $index => $def) {
            $sheet = $index === 0
                ? $spreadsheet->getActiveSheet()
                : $spreadsheet->createSheet();

            $this->populateSheet(
                $sheet,
                $def['sheet_title'] ?? ('Sheet ' . ($index + 1)),
                $def['report_title'] ?? 'Laporan DRC Stock Control',
                $def['filter_summary'] ?? 'Semua Data (Tanpa Filter)',
                $def['columns'] ?? [],
                $def['rows'] ?? [],
                $def['totals_row'] ?? null,
                $exportedAt,
                $exportedBy,
                $def['source_feature'] ?? null,
                $def['row_meta'] ?? [],
                $def['data_count'] ?? null
            );
        }

        $spreadsheet->setActiveSheetIndex(0);

        $safeName = $this->sanitizeDownloadFilename($filename, 'xlsx');

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $safeName, [
            'Content-Type'  => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0, no-cache, no-store, must-revalidate',
            'Pragma'        => 'public',
        ]);
    }

    private function sanitizeDownloadFilename(string $filename, string $ext): string
    {
        $clean = preg_replace('/["\\\\\/\r\n\x00-\x1F]+/', '_', trim($filename)) ?: 'laporan';
        $clean = trim($clean, ' .');
        if ($clean === '') {
            $clean = 'laporan';
        }
        $suffix = '.' . ltrim(strtolower($ext), '.');

        return str_ends_with(strtolower($clean), $suffix) ? $clean : ($clean . $suffix);
    }

    /**
     * Kompres daftar nomor baris berurutan menjadi rentang (mis. [6,7,8,12] -> [[6,8],[12,12]])
     * untuk meminimalkan jumlah panggilan getStyle() pada PhpSpreadsheet.
     *
     * @param  array<int, int>  $rowNums
     * @return array<int, array{0:int, 1:int}>
     */
    private function compressRowRanges(array $rowNums): array
    {
        if (empty($rowNums)) {
            return [];
        }

        $ranges = [];
        $start  = $rowNums[0];
        $prev   = $rowNums[0];
        $count  = count($rowNums);

        for ($k = 1; $k < $count; $k++) {
            $curr = $rowNums[$k];
            if ($curr === $prev + 1) {
                $prev = $curr;
            } else {
                $ranges[] = [$start, $prev];
                $start    = $curr;
                $prev     = $curr;
            }
        }
        $ranges[] = [$start, $prev];

        return $ranges;
    }

    /**
     * @param  array<int, array{label:string, type?:string, width?:int}>  $columns
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<int, mixed>|null  $totalsRow
     * @param  array<int, string>  $rowMeta
     */
    private function populateSheet(
        Worksheet $sheet,
        string $sheetTitle,
        string $reportTitle,
        string $filterSummary,
        array $columns,
        array $rows,
        ?array $totalsRow,
        string $exportedAt,
        string $exportedBy,
        ?string $sourceFeature = null,
        array $rowMeta = [],
        ?int $dataCount = null
    ): void {
        $cleanTitle = preg_replace('/[\\\\\/\?\*\[\]\:]/', ' ', $sheetTitle) ?: 'Data';
        $sheet->setTitle(mb_substr(trim($cleanTitle), 0, 31));

        // Tinggi baris data baku (menghindari ribuan objek RowDimension di memori PHP)
        $sheet->getDefaultRowDimension()->setRowHeight(19);

        $colCount = max(1, count($columns));
        $lastCol  = Coordinate::stringFromColumnIndex($colCount);

        // Baris 1-3: Judul, Metadata (termasuk Sumber Fitur), & Filter Aktif
        $sheet->setCellValueExplicit('A1', $reportTitle, DataType::TYPE_STRING);
        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->getStyle('A1')->applyFromArray([
            'font' => [
                'bold'  => true,
                'size'  => 13,
                'color' => ['rgb' => self::COLOR_NAVY],
            ],
            'alignment' => [
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);

        $metaParts = ['PT. Dian Raya Cipta'];
        if ($sourceFeature !== null && trim($sourceFeature) !== '') {
            $metaParts[] = 'Sumber Fitur: ' . trim($sourceFeature);
        }
        $metaParts[] = "Diekspor: {$exportedAt}";
        $metaParts[] = "Oleh: {$exportedBy}";
        $metaParts[] = 'Total Baris: ' . ($dataCount !== null ? $dataCount : count($rows));

        $sheet->setCellValueExplicit('A2', implode('  ·  ', $metaParts), DataType::TYPE_STRING);
        $sheet->mergeCells("A2:{$lastCol}2");
        $sheet->getStyle('A2')->applyFromArray([
            'font' => [
                'size'  => 9.5,
                'color' => ['rgb' => self::COLOR_SUB_TEXT],
            ],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(15);

        $sheet->setCellValueExplicit('A3', 'Filter Aktif: ' . $filterSummary, DataType::TYPE_STRING);
        $sheet->mergeCells("A3:{$lastCol}3");
        $sheet->getStyle('A3')->applyFromArray([
            'font' => [
                'italic' => true,
                'size'   => 9.5,
                'color'  => ['rgb' => self::COLOR_SUB_TEXT],
            ],
        ]);
        $sheet->getRowDimension(3)->setRowHeight(15);

        $sheet->getRowDimension(4)->setRowHeight(8);

        // Baris 5: Header Tabel
        $headerRow  = 5;
        $maxLens    = [];
        $colLetters = [];
        $colTypes   = [];

        foreach ($columns as $i => $col) {
            $colLetter      = Coordinate::stringFromColumnIndex($i + 1);
            $colLetters[$i] = $colLetter;
            $label          = (string) ($col['label'] ?? '');
            $type           = (string) ($col['type'] ?? 'text');
            $colTypes[$i]   = $type;

            $sheet->setCellValueExplicit("{$colLetter}{$headerRow}", $label, DataType::TYPE_STRING);
            $maxLens[$i] = mb_strlen($label, 'UTF-8') + 4;

            $hAlign = match ($type) {
                'number', 'int' => Alignment::HORIZONTAL_RIGHT,
                'center'        => Alignment::HORIZONTAL_CENTER,
                default         => Alignment::HORIZONTAL_LEFT,
            };

            $sheet->getStyle("{$colLetter}{$headerRow}")->getAlignment()->setHorizontal($hAlign);
        }

        $sheet->getStyle("A{$headerRow}:{$lastCol}{$headerRow}")->applyFromArray([
            'font' => [
                'bold'  => true,
                'size'  => 10,
                'color' => ['rgb' => 'FFFFFF'],
            ],
            'fill' => [
                'fillType'   => Fill::FILL_SOLID,
                'startColor' => ['rgb' => self::COLOR_NAVY],
            ],
            'alignment' => [
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color'       => ['rgb' => self::COLOR_NAVY],
                ],
            ],
        ]);
        $sheet->getRowDimension($headerRow)->setRowHeight(24);

        // Baris 6..N: Data
        $firstDataRow = $headerRow + 1;
        $currentRow   = $firstDataRow;

        if (empty($rows)) {
            $sheet->setCellValueExplicit("A{$currentRow}", 'Tidak ada data yang cocok dengan filter yang dipilih.', DataType::TYPE_STRING);
            $sheet->mergeCells("A{$currentRow}:{$lastCol}{$currentRow}");
            $sheet->getStyle("A{$currentRow}:{$lastCol}{$currentRow}")->applyFromArray([
                'font' => [
                    'italic' => true,
                    'color'  => ['rgb' => self::COLOR_SUB_TEXT],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical'   => Alignment::VERTICAL_CENTER,
                ],
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color'       => ['rgb' => self::COLOR_BORDER],
                    ],
                ],
            ]);
            $sheet->getRowDimension($currentRow)->setRowHeight(22);
        } else {
            $intRowsByCol    = [];
            $decRowsByCol    = [];
            $groupRowNums    = [];
            $subtotalRowNums = [];
            $specialRowSet   = [];

            foreach ($rows as $rowIdx => $rowValues) {
                $metaKind = $rowMeta[$rowIdx] ?? null;

                if ($metaKind === 'group') {
                    $sheet->setCellValueExplicit("A{$currentRow}", (string) ($rowValues[0] ?? ''), DataType::TYPE_STRING);
                    $sheet->mergeCells("A{$currentRow}:{$lastCol}{$currentRow}");
                    $groupRowNums[]              = $currentRow;
                    $specialRowSet[$currentRow]  = true;
                    $currentRow++;
                    continue;
                }

                if ($metaKind === 'subtotal') {
                    $subtotalRowNums[]          = $currentRow;
                    $specialRowSet[$currentRow] = true;
                }

                foreach ($columns as $i => $col) {
                    $colLetter = $colLetters[$i];
                    $coord     = "{$colLetter}{$currentRow}";
                    $type      = $colTypes[$i];
                    $val       = $rowValues[$i] ?? '';

                    if (($type === 'number' || $type === 'int') && $val !== '' && $val !== null && is_numeric($val)) {
                        $numVal = $type === 'int' ? (int) $val : (float) $val;
                        $sheet->setCellValueExplicit($coord, $numVal, DataType::TYPE_NUMERIC);

                        if ($type === 'number') {
                            if (abs($numVal - round($numVal)) < 0.0001) {
                                $intRowsByCol[$i][] = $currentRow;
                            } else {
                                $decRowsByCol[$i][] = $currentRow;
                            }
                        }

                        $len = strlen((string) $numVal) + 3;
                    } else {
                        if ($metaKind === 'subtotal' && ($val === null || $val === '')) {
                            $strVal = '';
                        } else {
                            $strVal = ($val === null || $val === '') ? '-' : (string) $val;
                        }
                        // TYPE_STRING mencegah angka panjang Part No menjadi notasi ilmiah & mencegah formula injection
                        $sheet->setCellValueExplicit($coord, $strVal, DataType::TYPE_STRING);
                        $len = mb_strlen($strVal, 'UTF-8');
                    }

                    if ($metaKind !== 'subtotal' && $len > ($maxLens[$i] ?? 0)) {
                        $maxLens[$i] = $len;
                    }
                }

                $currentRow++;
            }

            $lastDataRow = $currentRow - 1;

            // Terapkan border & perataan vertikal sekali pada seluruh rentang tabel data
            $sheet->getStyle("A{$firstDataRow}:{$lastCol}{$lastDataRow}")->applyFromArray([
                'alignment' => [
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color'       => ['rgb' => self::COLOR_BORDER],
                    ],
                ],
            ]);

            // Terapkan perataan horizontal & format angka per rentang kolom (bukan per sel)
            foreach ($columns as $i => $col) {
                $colLetter = $colLetters[$i];
                $type      = $colTypes[$i];
                $colRange  = "{$colLetter}{$firstDataRow}:{$colLetter}{$lastDataRow}";

                $hAlign = match ($type) {
                    'number', 'int' => Alignment::HORIZONTAL_RIGHT,
                    'center'        => Alignment::HORIZONTAL_CENTER,
                    default         => Alignment::HORIZONTAL_LEFT,
                };
                $sheet->getStyle($colRange)->getAlignment()->setHorizontal($hAlign);

                if ($type === 'int') {
                    $sheet->getStyle($colRange)->getNumberFormat()->setFormatCode('#,##0');
                } elseif ($type === 'number') {
                    $intRows = $intRowsByCol[$i] ?? [];
                    $decRows = $decRowsByCol[$i] ?? [];

                    if (empty($decRows)) {
                        $sheet->getStyle($colRange)->getNumberFormat()->setFormatCode('#,##0');
                    } elseif (empty($intRows)) {
                        $sheet->getStyle($colRange)->getNumberFormat()->setFormatCode('#,##0.00');
                    } elseif (count($decRows) <= count($intRows)) {
                        $sheet->getStyle($colRange)->getNumberFormat()->setFormatCode('#,##0');
                        foreach ($this->compressRowRanges($decRows) as [$rStart, $rEnd]) {
                            $rRange = $rStart === $rEnd ? "{$colLetter}{$rStart}" : "{$colLetter}{$rStart}:{$colLetter}{$rEnd}";
                            $sheet->getStyle($rRange)->getNumberFormat()->setFormatCode('#,##0.00');
                        }
                    } else {
                        $sheet->getStyle($colRange)->getNumberFormat()->setFormatCode('#,##0.00');
                        foreach ($this->compressRowRanges($intRows) as [$rStart, $rEnd]) {
                            $rRange = $rStart === $rEnd ? "{$colLetter}{$rStart}" : "{$colLetter}{$rStart}:{$colLetter}{$rEnd}";
                            $sheet->getStyle($rRange)->getNumberFormat()->setFormatCode('#,##0');
                        }
                    }
                }
            }

            // Terapkan latar zebra hanya pada baris data biasa (lewati baris grup & subtotal)
            $zebraFill = [
                'fill' => [
                    'fillType'   => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => self::COLOR_ZEBRA],
                ],
            ];
            $plainRowIdx = 0;
            for ($r = $firstDataRow; $r <= $lastDataRow; $r++) {
                if (isset($specialRowSet[$r])) {
                    $plainRowIdx = 0;
                    continue;
                }
                if ($plainRowIdx % 2 === 1) {
                    $sheet->getStyle("A{$r}:{$lastCol}{$r}")->applyFromArray($zebraFill);
                }
                $plainRowIdx++;
            }

            // Gaya baris header grup perusahaan
            if (!empty($groupRowNums)) {
                $groupStyle = [
                    'font' => [
                        'bold'  => true,
                        'size'  => 10,
                        'color' => ['rgb' => self::COLOR_NAVY],
                    ],
                    'fill' => [
                        'fillType'   => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => self::COLOR_GROUP_BG],
                    ],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_LEFT,
                        'vertical'   => Alignment::VERTICAL_CENTER,
                    ],
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color'       => ['rgb' => self::COLOR_SUBTOT_BRD],
                        ],
                    ],
                ];
                foreach ($groupRowNums as $gr) {
                    $sheet->getStyle("A{$gr}:{$lastCol}{$gr}")->applyFromArray($groupStyle);
                    $sheet->getRowDimension($gr)->setRowHeight(21);
                }
            }

            // Gaya baris subtotal per perusahaan
            if (!empty($subtotalRowNums)) {
                $subStyle = [
                    'font' => [
                        'bold'  => true,
                        'color' => ['rgb' => self::COLOR_NAVY],
                    ],
                    'fill' => [
                        'fillType'   => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => self::COLOR_SUBTOT_BG],
                    ],
                    'borders' => [
                        'top' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color'       => ['rgb' => self::COLOR_SUBTOT_BRD],
                        ],
                        'bottom' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color'       => ['rgb' => self::COLOR_SUBTOT_BRD],
                        ],
                    ],
                ];
                foreach ($subtotalRowNums as $sr) {
                    $sheet->getStyle("A{$sr}:{$lastCol}{$sr}")->applyFromArray($subStyle);
                    $sheet->getRowDimension($sr)->setRowHeight(20);
                }
            }

            // Opsional Baris Total / Ringkasan
            if ($totalsRow !== null) {
                foreach ($columns as $i => $col) {
                    $colLetter = $colLetters[$i];
                    $coord     = "{$colLetter}{$currentRow}";
                    $type      = $colTypes[$i];
                    $val       = $totalsRow[$i] ?? '';

                    if (($type === 'number' || $type === 'int') && $val !== '' && $val !== null && is_numeric($val)) {
                        $numVal = $type === 'int' ? (int) $val : (float) $val;
                        $sheet->setCellValueExplicit($coord, $numVal, DataType::TYPE_NUMERIC);
                        $fmt = ($type === 'int' || abs($numVal - round($numVal)) < 0.0001)
                            ? '#,##0'
                            : '#,##0.00';
                        $sheet->getStyle($coord)->getNumberFormat()->setFormatCode($fmt);
                        $sheet->getStyle($coord)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    } else {
                        $sheet->setCellValueExplicit($coord, (string) $val, DataType::TYPE_STRING);
                        $hAlign = $type === 'center' ? Alignment::HORIZONTAL_CENTER : Alignment::HORIZONTAL_LEFT;
                        $sheet->getStyle($coord)->getAlignment()->setHorizontal($hAlign);
                    }
                }

                $sheet->getStyle("A{$currentRow}:{$lastCol}{$currentRow}")->applyFromArray([
                    'font' => [
                        'bold'  => true,
                        'color' => ['rgb' => self::COLOR_NAVY],
                    ],
                    'fill' => [
                        'fillType'   => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => self::COLOR_TOTAL_BG],
                    ],
                    'alignment' => [
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color'       => ['rgb' => self::COLOR_NAVY],
                        ],
                    ],
                ]);
                $sheet->getRowDimension($currentRow)->setRowHeight(21);
            }
        }

        // Lebar Kolom Minimum Otomatis (menjamin seluruh teks judul header terbaca utuh) + Freeze Header
        // AutoFilter bawaan sengaja dinonaktifkan agar panah filter tidak menutupi teks header
        foreach ($columns as $i => $col) {
            $colLetter   = $colLetters[$i];
            $labelLen    = mb_strlen((string) ($col['label'] ?? ''), 'UTF-8');
            $minHdrWidth = max(7, $labelLen + 4);
            $width       = isset($col['width'])
                ? max((int) $col['width'], $minHdrWidth)
                : min(46, max($minHdrWidth, (int) (($maxLens[$i] ?? 12) + 3)));
            $sheet->getColumnDimension($colLetter)->setWidth($width);
        }

        $sheet->freezePane('A' . ($headerRow + 1));

        $sheet->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)
            ->setFitToHeight(0);
    }
}