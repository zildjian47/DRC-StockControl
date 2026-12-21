<?php

namespace App\Http\Controllers;

use App\Models\InventoryStock;
use App\Models\Item;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ItemPoImportController extends Controller
{
    private const SESSION_KEY   = 'po_import_preview';
    private const ALLOWED_TYPES = ['FG', 'FG/KOMPONEN', 'TRANSIT'];

    public function index(Request $request): View
    {
        $eligibleCount = Item::whereIn('type', self::ALLOWED_TYPES)->count();
        $activePoCount = Item::whereIn('type', self::ALLOWED_TYPES)->where('qty_po', '>', 0)->count();
        $preview       = $request->session()->get(self::SESSION_KEY);

        return view('items.po-import', compact('eligibleCount', 'activePoCount', 'preview'));
    }

    /**
     * Unduh Template Excel (.xlsx) pre-filled berisi seluruh item aktif bertipe
     * FG, FG/KOMPONEN, dan TRANSIT. PPIC dapat mengisi kolom I (Qty PO Baru)
     * dan/atau kolom J (WD Baru, opsional).
     */
    public function template(): StreamedResponse
    {
        $items = Item::with('company')
            ->whereIn('type', self::ALLOWED_TYPES)
            ->orderByRaw("CASE type WHEN 'FG' THEN 1 WHEN 'FG/KOMPONEN' THEN 2 ELSE 3 END")
            ->orderBy('part_name')
            ->get();

        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('DRC Stock Control')
            ->setCompany('PT. Dian Raya Cipta')
            ->setTitle('Template Import Update Qty PO & Working Days');

        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Update Qty PO & WD');
        $sheet->getDefaultRowDimension()->setRowHeight(20);

        // Judul & Panduan (Baris 1-3)
        $sheet->setCellValueExplicit('A1', 'TEMPLATE IMPORT UPDATE QTY PO & WORKING DAYS — DRC STOCK CONTROL', DataType::TYPE_STRING);
        $sheet->mergeCells('A1:J1');
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '0F1E33']],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);

        $sheet->setCellValueExplicit(
            'A2',
            'Sumber Fitur: Master Item — Import PO & WD  ·  PETUNJUK: Isi kolom I (Qty PO Baru) dan/atau kolom J (WD Baru, opsional). Kosongkan sel yang tidak ingin diubah. Jangan ubah kolom ID / Part No.',
            DataType::TYPE_STRING
        );
        $sheet->mergeCells('A2:J2');
        $sheet->getStyle('A2')->applyFromArray([
            'font' => ['italic' => true, 'size' => 9.5, 'color' => ['rgb' => '1E40AF']],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(15);

        $sheet->setCellValueExplicit(
            'A3',
            'Diunduh: ' . Carbon::now()->format('d M Y, H:i') . ' WIB  ·  Total Item Berlaku PO: ' . $items->count() . ' item (WD massal juga dapat diterapkan langsung di layar Pratinjau).',
            DataType::TYPE_STRING
        );
        $sheet->mergeCells('A3:J3');
        $sheet->getStyle('A3')->applyFromArray([
            'font' => ['size' => 9.5, 'color' => ['rgb' => '475569']],
        ]);
        $sheet->getRowDimension(3)->setRowHeight(15);
        $sheet->getRowDimension(4)->setRowHeight(8);

        // Header Baris 5
        $headers = [
            'A' => 'ID',
            'B' => 'Part No',
            'C' => 'Part Name',
            'D' => 'Tipe',
            'E' => 'Perusahaan',
            'F' => 'WD Lama',
            'G' => 'Kanban',
            'H' => 'Qty PO Lama',
            'I' => 'Qty PO Baru',
            'J' => 'WD Baru',
        ];

        foreach ($headers as $col => $text) {
            $sheet->setCellValueExplicit("{$col}5", $text, DataType::TYPE_STRING);
        }

        $sheet->getStyle('A5:H5')->applyFromArray([
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F1E33']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'horizontal' => Alignment::HORIZONTAL_CENTER],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '0F1E33']]],
        ]);
        $sheet->getStyle('I5:J5')->applyFromArray([
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '15803D']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'horizontal' => Alignment::HORIZONTAL_CENTER],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '15803D']]],
        ]);
        $sheet->getRowDimension(5)->setRowHeight(24);

        // Isi Item Aktif (Baris 6..N)
        $row = 6;
        foreach ($items as $it) {
            $sheet->setCellValueExplicit("A{$row}", $it->id, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit("B{$row}", $it->part_no ?: '-', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("C{$row}", $it->part_name, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("D{$row}", $it->type, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("E{$row}", $it->company->company_code ?? 'INTERNAL', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("F{$row}", (int) $it->working_days, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit("G{$row}", (float) $it->qty_kanban, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit("H{$row}", (float) $it->qty_po, DataType::TYPE_NUMERIC);
            $sheet->setCellValue("I{$row}", null);
            $sheet->setCellValue("J{$row}", null);
            $row++;
        }

        // Terapkan gaya & format angka sekaligus pada rentang kolom penuh (hemat RAM)
        $lastDataRow = $row - 1;
        if ($lastDataRow >= 6) {
            $sheet->getStyle("A6:H{$lastDataRow}")->applyFromArray([
                'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
                'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']]],
            ]);
            $sheet->getStyle("I6:J{$lastDataRow}")->applyFromArray([
                'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F0FDF4']],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'horizontal' => Alignment::HORIZONTAL_RIGHT],
                'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '86EFAC']]],
            ]);

            $sheet->getStyle("A6:A{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("D6:D{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("F6:H{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->getStyle("G6:I{$lastDataRow}")->getNumberFormat()->setFormatCode('#,##0.##');
            $sheet->getStyle("F6:F{$lastDataRow}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("J6:J{$lastDataRow}")->getNumberFormat()->setFormatCode('#,##0');
        }

        $widths = [
            'A' => 8,
            'B' => 18,
            'C' => 32,
            'D' => 14,
            'E' => 16,
            'F' => 11,
            'G' => 11,
            'H' => 15,
            'I' => 16,
            'J' => 12,
        ];
        foreach ($widths as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        $sheet->freezePane('A6');

        $filename = 'DRC_Template-ImportPoWd_' . Carbon::now()->format('d-m-Y') . '.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $filename, [
            'Content-Type'  => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0, no-cache, no-store, must-revalidate',
        ]);
    }

    /**
     * Parsing file .xlsx unggahan PPIC & susun layar Preview perbandingan
     * Qty PO Lama vs Baru, WD Lama vs Baru (opsional), serta dampak Std Day 1 sebelum disimpan.
     */
    public function preview(Request $request): RedirectResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx|max:5120',
        ], [
            'file.required' => 'Pilih file Excel (.xlsx) terlebih dahulu.',
            'file.mimes'    => 'Format file wajib Excel (.xlsx), bukan CSV atau format lain.',
            'file.max'      => 'Ukuran file maksimal 5 MB.',
        ]);

        $uploaded = $request->file('file');

        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($uploaded->getRealPath());
        } catch (Throwable $e) {
            Log::warning('Gagal membaca file Excel Import PO & WD.', [
                'user_id'  => Auth::id(),
                'filename' => $uploaded->getClientOriginalName(),
                'error'    => $e->getMessage(),
            ]);

            return back()->with('error', 'File Excel tidak dapat dibaca. Pastikan file .xlsx valid dan tidak terproteksi password.');
        }

        $sheet      = $spreadsheet->getActiveSheet();
        $highestRow = $sheet->getHighestDataRow();
        $highestCol = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());

        // Cari baris header (mendukung template resmi di baris 5 maupun sheet sederhana di baris 1)
        $headerRow = null;
        $colId     = null;
        $colPartNo = null;
        $colNewPo  = null;
        $colNewWd  = null;

        $scanMax = min(10, $highestRow);
        for ($r = 1; $r <= $scanMax; $r++) {
            $foundId     = null;
            $foundPartNo = null;
            $foundNewPo  = null;
            $foundNewWd  = null;

            for ($c = 1; $c <= $highestCol; $c++) {
                $colLetter = Coordinate::stringFromColumnIndex($c);
                $label     = mb_strtolower(trim((string) $sheet->getCell("{$colLetter}{$r}")->getValue()), 'UTF-8');
                $label     = preg_replace('/\s+/', ' ', $label);

                if ($label === 'id' || $label === 'item id') {
                    $foundId = $colLetter;
                } elseif (in_array($label, ['part no', 'part_no', 'partno'], true)) {
                    $foundPartNo = $colLetter;
                } elseif (in_array($label, ['qty po baru', 'qty_po_baru', 'qty po', 'qty_po'], true)) {
                    $foundNewPo = $colLetter;
                } elseif (in_array($label, ['wd baru', 'wd_baru', 'working days baru', 'working_days_baru'], true)) {
                    $foundNewWd = $colLetter;
                }
            }

            if (($foundNewPo !== null || $foundNewWd !== null) && ($foundId !== null || $foundPartNo !== null)) {
                $headerRow = $r;
                $colId     = $foundId;
                $colPartNo = $foundPartNo;
                $colNewPo  = $foundNewPo;
                $colNewWd  = $foundNewWd;
                break;
            }
        }

        if ($headerRow === null) {
            $spreadsheet->disconnectWorksheets();
            return back()->with(
                'error',
                'Header tabel tidak dikenali. Gunakan Template Excel resmi (memuat kolom ID / Part No dan kolom "Qty PO Baru" / "WD Baru").'
            );
        }

        // Preload seluruh item aktif untuk pencocokan cepat tanpa N+1
        $activeItems   = Item::with('company')->get();
        $itemsById     = $activeItems->keyBy('id');
        $itemsByPartNo = $activeItems
            ->filter(fn ($it) => !empty($it->part_no))
            ->keyBy(fn ($it) => mb_strtoupper(trim((string) $it->part_no), 'UTF-8'));

        $changes      = [];
        $unchanged    = [];
        $errors       = [];
        $seenItemIds  = [];
        $blankSkipped = 0;

        for ($r = $headerRow + 1; $r <= $highestRow; $r++) {
            $rawId     = $colId ? trim((string) $sheet->getCell("{$colId}{$r}")->getValue()) : '';
            $rawPartNo = $colPartNo ? trim((string) $sheet->getCell("{$colPartNo}{$r}")->getValue()) : '';

            // Lindungi pembacaan sel formula rusak pada kolom Qty PO Baru
            $rawPoVal = null;
            if ($colNewPo !== null) {
                try {
                    $rawPoVal = $sheet->getCell("{$colNewPo}{$r}")->getCalculatedValue();
                } catch (Throwable $e) {
                    $errors[] = [
                        'row'     => $r,
                        'ref'     => $rawPartNo ?: ($rawId !== '' ? ('ID #' . $rawId) : "Baris {$r}"),
                        'message' => 'Formula pada kolom Qty PO Baru tidak valid atau menghasilkan error Excel.',
                    ];
                    continue;
                }
            }

            // Lindungi pembacaan sel formula rusak pada kolom WD Baru (opsional)
            $rawWdVal = null;
            if ($colNewWd !== null) {
                try {
                    $rawWdVal = $sheet->getCell("{$colNewWd}{$r}")->getCalculatedValue();
                } catch (Throwable $e) {
                    $errors[] = [
                        'row'     => $r,
                        'ref'     => $rawPartNo ?: ($rawId !== '' ? ('ID #' . $rawId) : "Baris {$r}"),
                        'message' => 'Formula pada kolom WD Baru tidak valid atau menghasilkan error Excel.',
                    ];
                    continue;
                }
            }

            $rawPoStr = $rawPoVal === null ? '' : trim((string) $rawPoVal);
            $rawWdStr = $rawWdVal === null ? '' : trim((string) $rawWdVal);

            // Lewati baris kosong total
            if ($rawId === '' && $rawPartNo === '' && $rawPoStr === '' && $rawWdStr === '') {
                continue;
            }

            // Jika kolom Qty PO Baru & WD Baru sama-sama dikosongkan -> lewati aman
            if ($rawPoStr === '' && $rawWdStr === '') {
                $blankSkipped++;
                continue;
            }

            // 1. Cocokkan Item Aktif
            $item = null;
            if ($rawId !== '') {
                if (!ctype_digit($rawId)) {
                    $errors[] = [
                        'row'     => $r,
                        'ref'     => $rawPartNo ?: $rawId,
                        'message' => "Kolom ID \"{$rawId}\" tidak valid (wajib angka bulat).",
                    ];
                    continue;
                }

                $item = $itemsById->get((int) $rawId);
                if (!$item) {
                    $errors[] = [
                        'row'     => $r,
                        'ref'     => $rawPartNo ?: ('ID #' . $rawId),
                        'message' => "Item ID #{$rawId} tidak ditemukan atau sudah dinonaktifkan.",
                    ];
                    continue;
                }

                // Verifikasi silang Part No bila kolom Part No juga terisi agar tidak salah geser baris
                if ($rawPartNo !== '' && $rawPartNo !== '-' && !empty($item->part_no)) {
                    if (mb_strtoupper($rawPartNo, 'UTF-8') !== mb_strtoupper((string) $item->part_no, 'UTF-8')) {
                        $errors[] = [
                            'row'     => $r,
                            'ref'     => "{$rawId} / {$rawPartNo}",
                            'message' => "Ketidakcocokan baris: ID #{$rawId} milik {$item->part_no}, bukan {$rawPartNo}.",
                        ];
                        continue;
                    }
                }
            } elseif ($rawPartNo !== '' && $rawPartNo !== '-') {
                $item = $itemsByPartNo->get(mb_strtoupper($rawPartNo, 'UTF-8'));
                if (!$item) {
                    $errors[] = [
                        'row'     => $r,
                        'ref'     => $rawPartNo,
                        'message' => "Part No \"{$rawPartNo}\" tidak ditemukan pada Master Item aktif.",
                    ];
                    continue;
                }
            } else {
                $errors[] = [
                    'row'     => $r,
                    'ref'     => '-',
                    'message' => 'Kolom ID dan Part No kosong padahal Qty PO Baru / WD Baru terisi.',
                ];
                continue;
            }

            // 2. Tolak item bertipe RM / KOMPONEN (mengikuti BOM, bukan Qty PO / WD)
            if (!in_array($item->type, self::ALLOWED_TYPES, true)) {
                $errors[] = [
                    'row'     => $r,
                    'ref'     => $item->part_no ?: $item->part_name,
                    'message' => "Item bertipe {$item->type} mengikuti perhitungan BOM, tidak menggunakan Qty PO / WD.",
                ];
                continue;
            }

            // 3. Cek duplikasi item dalam 1 file unggahan
            if (isset($seenItemIds[$item->id])) {
                $errors[] = [
                    'row'     => $r,
                    'ref'     => $item->part_no ?: $item->part_name,
                    'message' => "Item duplikat dalam file (sudah muncul di baris {$seenItemIds[$item->id]}).",
                ];
                continue;
            }
            $seenItemIds[$item->id] = $r;

            // 4. Validasi angka Qty PO Baru (jika diisi)
            $oldQtyPo = round((float) $item->qty_po, 2);
            $newQtyPo = $oldQtyPo;

            if ($rawPoStr !== '') {
                $normalized = $this->parseNumericPo($rawPoVal);
                if ($normalized === null || $normalized < 0) {
                    $errors[] = [
                        'row'     => $r,
                        'ref'     => $item->part_no ?: $item->part_name,
                        'message' => "Nilai Qty PO Baru \"{$rawPoStr}\" tidak valid (wajib angka >= 0).",
                    ];
                    continue;
                }

                if ($normalized > Item::MAX_QTY) {
                    $errors[] = [
                        'row'     => $r,
                        'ref'     => $item->part_no ?: $item->part_name,
                        'message' => "Nilai Qty PO Baru \"{$rawPoStr}\" melebihi batas maksimal 99.999.999,99.",
                    ];
                    continue;
                }

                $newQtyPo = round($normalized, 2);
            }

            // 5. Validasi angka WD Baru (opsional, bilangan bulat 0..366)
            $oldWd = (int) $item->working_days;
            $newWd = $oldWd;

            if ($rawWdStr !== '') {
                $parsedWd = $this->parseIntegerWd($rawWdVal);
                if ($parsedWd === null || $parsedWd < 0 || $parsedWd > 366) {
                    $errors[] = [
                        'row'     => $r,
                        'ref'     => $item->part_no ?: $item->part_name,
                        'message' => "Nilai WD Baru \"{$rawWdStr}\" tidak valid (wajib bilangan bulat antara 0 sampai 366).",
                    ];
                    continue;
                }

                $newWd = $parsedWd;
            }

            $kanban  = (float) $item->qty_kanban;
            $oldCalc = Item::calculatePoKanbanStd($oldQtyPo, $oldWd, $kanban);
            $newCalc = Item::calculatePoKanbanStd($newQtyPo, $newWd, $kanban);

            $rowPayload = [
                'row'                => $r,
                'item_id'            => $item->id,
                'part_no'            => $item->part_no ?: '-',
                'part_name'          => $item->part_name,
                'type'               => $item->type,
                'uom'                => $item->uom,
                'company_code'       => $item->company->company_code ?? 'INTERNAL',
                'working_days'       => $newWd,
                'old_working_days'   => $oldWd,
                'new_working_days'   => $newWd,
                'diff_wd'            => $newWd - $oldWd,
                'qty_kanban'         => $kanban,
                'old_qty_po'         => $oldQtyPo,
                'new_qty_po'         => $newQtyPo,
                'diff_qty_po'        => round($newQtyPo - $oldQtyPo, 2),
                'old_std_1'          => $oldCalc['std_day_1'],
                'new_std_1'          => $newCalc['std_day_1'],
                'change_source'      => 'excel',
                'excel_has_po'       => $rawPoStr !== '',
                'excel_qty_po'       => $rawPoStr !== '' ? $newQtyPo : null,
                'excel_has_wd'       => $rawWdStr !== '',
                'excel_working_days' => $rawWdStr !== '' ? $newWd : null,
            ];

            $poChanged = abs($newQtyPo - $oldQtyPo) >= 0.0001;
            $wdChanged = $newWd !== $oldWd;

            if (!$poChanged && !$wdChanged) {
                $unchanged[] = $rowPayload;
            } else {
                $changes[] = $rowPayload;
            }
        }

        $spreadsheet->disconnectWorksheets();

        $request->session()->put(self::SESSION_KEY, [
            'token'           => (string) Str::uuid(),
            'filename'        => $uploaded->getClientOriginalName(),
            'uploaded_at'     => Carbon::now()->format('d M Y, H:i') . ' WIB',
            'is_wd_only'      => false,
            'bulk_wd_applied' => null,
            'changes'         => $changes,
            'unchanged'       => $unchanged,
            'errors'          => $errors,
            'blank_skipped'   => $blankSkipped,
        ]);

        return redirect()->route('items.po_import.index');
    }

    /**
     * Terapkan perubahan Working Days (WD) massal ke layar Pratinjau —
     * baik digabungkan di atas Pratinjau Import Excel yang sedang terbuka (tetap mempertahankan
     * nilai PO Baru & WD Baru asli per baris dari Excel) maupun langsung tanpa unggah Excel.
     */
    public function previewWd(Request $request): RedirectResponse
    {
        $request->validate([
            'bulk_wd' => 'required|integer|min:1|max:366',
        ], [
            'bulk_wd.required' => 'Jumlah Working Days (WD) wajib diisi.',
            'bulk_wd.integer'  => 'Working Days (WD) wajib bilangan bulat.',
            'bulk_wd.min'      => 'Working Days (WD) minimal 1 hari.',
            'bulk_wd.max'      => 'Working Days (WD) maksimal 366 hari.',
        ]);

        $bulkWd        = (int) $request->input('bulk_wd');
        $includeZeroPo = $request->boolean('include_zero_po');
        $applyOnActive = $request->boolean('apply_to_preview');
        $existing      = $applyOnActive ? $request->session()->get(self::SESSION_KEY) : null;

        // Kumpulkan nilai asli Qty PO & WD dari pratinjau Excel sebelumnya (jika sedang digabungkan)
        $excelRowsByItem = [];
        $excelErrors     = [];
        $blankSkipped    = 0;
        $baseFilename    = "Update Working Days Massal ({$bulkWd} Hari)";
        $isWdOnly        = true;

        if (is_array($existing) && empty($existing['is_wd_only'])) {
            $isWdOnly     = false;
            $baseFilename = (string) ($existing['filename'] ?? $baseFilename);
            $excelErrors  = $existing['errors'] ?? [];
            $blankSkipped = (int) ($existing['blank_skipped'] ?? 0);

            foreach (array_merge($existing['changes'] ?? [], $existing['unchanged'] ?? []) as $row) {
                $iid = (int) ($row['item_id'] ?? 0);
                if ($iid <= 0) {
                    continue;
                }

                $hasExcelPo = array_key_exists('excel_has_po', $row)
                    ? (bool) $row['excel_has_po']
                    : (($row['row'] ?? 'WD') !== 'WD');
                $hasExcelWd = array_key_exists('excel_has_wd', $row)
                    ? (bool) $row['excel_has_wd']
                    : false;

                if (!$hasExcelPo && !$hasExcelWd) {
                    continue;
                }

                $excelRowsByItem[$iid] = [
                    'row'                => $row['row'] ?? null,
                    'excel_has_po'       => $hasExcelPo,
                    'excel_qty_po'       => $hasExcelPo ? (float) ($row['excel_qty_po'] ?? $row['new_qty_po'] ?? $row['old_qty_po'] ?? 0) : null,
                    'excel_has_wd'       => $hasExcelWd,
                    'excel_working_days' => $hasExcelWd ? (int) ($row['excel_working_days'] ?? $row['new_working_days'] ?? $row['old_working_days'] ?? 0) : null,
                ];
            }
        }

        $eligibleItems = Item::with('company')
            ->whereIn('type', self::ALLOWED_TYPES)
            ->orderByRaw("CASE type WHEN 'FG' THEN 1 WHEN 'FG/KOMPONEN' THEN 2 ELSE 3 END")
            ->orderBy('part_name')
            ->get();

        $changes   = [];
        $unchanged = [];

        foreach ($eligibleItems as $item) {
            $oldQtyPo = round((float) $item->qty_po, 2);
            $oldWd    = (int) $item->working_days;
            $kanban   = (float) $item->qty_kanban;

            $excelMeta   = $excelRowsByItem[$item->id] ?? null;
            $hasExcelRow = $excelMeta !== null;
            $hasExcelPo  = $hasExcelRow && !empty($excelMeta['excel_has_po']);
            $hasExcelWd  = $hasExcelRow && !empty($excelMeta['excel_has_wd']);

            $newQtyPo = $hasExcelPo ? round((float) $excelMeta['excel_qty_po'], 2) : $oldQtyPo;

            // Terapkan WD massal ke item yang memiliki PO > 0 (atau semua item eligible jika dicentang);
            // untuk item di luar cakupan WD massal yang memiliki WD Baru di Excel, tetap pertahankan nilai Excel-nya
            $qualifiesForBulkWd = $includeZeroPo || ($newQtyPo > 0);
            if ($qualifiesForBulkWd) {
                $newWd = $bulkWd;
            } elseif ($hasExcelWd) {
                $newWd = (int) $excelMeta['excel_working_days'];
            } else {
                $newWd = $oldWd;
            }

            $poChanged = abs($newQtyPo - $oldQtyPo) >= 0.0001;
            $wdChanged = $newWd !== $oldWd;

            // Lewati item yang tidak disentuh Excel dan juga tidak masuk cakupan WD massal
            if (!$hasExcelRow && !$qualifiesForBulkWd) {
                continue;
            }

            $oldCalc = Item::calculatePoKanbanStd($oldQtyPo, $oldWd, $kanban);
            $newCalc = Item::calculatePoKanbanStd($newQtyPo, $newWd, $kanban);

            $sourceTag = ($hasExcelRow && $qualifiesForBulkWd)
                ? 'excel_and_wd'
                : ($hasExcelRow ? 'excel' : 'bulk_wd');

            $rowPayload = [
                'row'                => $excelMeta['row'] ?? 'WD',
                'item_id'            => $item->id,
                'part_no'            => $item->part_no ?: '-',
                'part_name'          => $item->part_name,
                'type'               => $item->type,
                'uom'                => $item->uom,
                'company_code'       => $item->company->company_code ?? 'INTERNAL',
                'working_days'       => $newWd,
                'old_working_days'   => $oldWd,
                'new_working_days'   => $newWd,
                'diff_wd'            => $newWd - $oldWd,
                'qty_kanban'         => $kanban,
                'old_qty_po'         => $oldQtyPo,
                'new_qty_po'         => $newQtyPo,
                'diff_qty_po'        => round($newQtyPo - $oldQtyPo, 2),
                'old_std_1'          => $oldCalc['std_day_1'],
                'new_std_1'          => $newCalc['std_day_1'],
                'change_source'      => $sourceTag,
                'excel_has_po'       => $hasExcelPo,
                'excel_qty_po'       => $hasExcelPo ? $excelMeta['excel_qty_po'] : null,
                'excel_has_wd'       => $hasExcelWd,
                'excel_working_days' => $hasExcelWd ? $excelMeta['excel_working_days'] : null,
            ];

            if ($poChanged || $wdChanged) {
                $changes[] = $rowPayload;
            } else {
                $unchanged[] = $rowPayload;
            }
        }

        $request->session()->put(self::SESSION_KEY, [
            'token'           => (string) Str::uuid(),
            'filename'        => $baseFilename,
            'uploaded_at'     => Carbon::now()->format('d M Y, H:i') . ' WIB',
            'is_wd_only'      => $isWdOnly,
            'bulk_wd_applied' => [
                'wd'              => $bulkWd,
                'include_zero_po' => $includeZeroPo,
            ],
            'changes'         => $changes,
            'unchanged'       => $unchanged,
            'errors'          => $excelErrors,
            'blank_skipped'   => $blankSkipped,
        ]);

        $scopeText = $includeZeroPo
            ? 'seluruh item aktif FG, FG/KOMPONEN, & TRANSIT'
            : 'seluruh item aktif FG, FG/KOMPONEN, & TRANSIT yang memiliki Qty PO > 0';

        return redirect()->route('items.po_import.index')
            ->with('success', "Pratinjau diperbarui: Working Days {$bulkWd} hari diterapkan ke {$scopeText}. Periksa tabel di bawah sebelum menyimpan.");
    }

    /**
     * Eksekusi simpan perubahan Qty PO & Working Days secara atomik
     * lalu menyegarkan status stok seluruh item aktif (termasuk RM & KOMPONEN via BOM).
     */
    public function commit(Request $request): RedirectResponse
    {
        $preview = $request->session()->get(self::SESSION_KEY);
        $token   = (string) $request->input('preview_token', '');

        if (!$preview || empty($preview['token']) || !hash_equals((string) $preview['token'], $token)) {
            return redirect()->route('items.po_import.index')
                ->with('error', 'Sesi pratinjau import sudah kedaluwarsa. Unggah ulang file Excel atau buat pratinjau ulang.');
        }

        $changes = $preview['changes'] ?? [];
        if (empty($changes)) {
            $request->session()->forget(self::SESSION_KEY);
            return redirect()->route('items.po_import.index')
                ->with('error', 'Tidak ada perubahan Qty PO maupun Working Days yang perlu disimpan.');
        }

        if (!empty($preview['errors']) && !$request->boolean('ignore_errors')) {
            return redirect()->route('items.po_import.index')
                ->with('error', 'Masih terdapat baris error pada file Excel. Perbaiki file atau centang opsi lewati baris error untuk melanjutkan.');
        }

        // Urutkan item_id menaik sebelum lockForUpdate() untuk mencegah deadlock lintas transaksi
        $orderedChanges = array_values($changes);
        usort($orderedChanges, fn (array $a, array $b): int => ((int) ($a['item_id'] ?? 0)) <=> ((int) ($b['item_id'] ?? 0)));

        $updatedCount = 0;

        try {
            DB::transaction(function () use ($orderedChanges, &$updatedCount) {
                $updatedCount = 0;

                foreach ($orderedChanges as $row) {
                    $item = Item::lockForUpdate()->find((int) $row['item_id']);
                    if (!$item || !in_array($item->type, self::ALLOWED_TYPES, true)) {
                        continue;
                    }

                    $newQtyPo = min(Item::MAX_QTY, max(0, round((float) $row['new_qty_po'], 2)));
                    $newWd    = isset($row['new_working_days'])
                        ? max(0, min(366, (int) $row['new_working_days']))
                        : (int) $item->working_days;

                    $calc = Item::calculatePoKanbanStd(
                        $newQtyPo,
                        $newWd,
                        (float) $item->qty_kanban
                    );

                    $item->update([
                        'qty_po'          => $newQtyPo,
                        'working_days'    => $newWd,
                        'std_day_1_po_wd' => $calc['std_day_1_po_wd'],
                        'std_day_1'       => $calc['std_day_1'],
                    ]);

                    $updatedCount++;
                }

                InventoryStock::refreshAllActiveStatuses();
            }, 3);
        } catch (Throwable $e) {
            Log::error('Gagal menyimpan hasil import Qty PO & WD.', [
                'user_id'       => Auth::id(),
                'changes_count' => count($orderedChanges),
                'error'         => $e->getMessage(),
            ]);

            return redirect()->route('items.po_import.index')
                ->with('error', 'Terjadi kesalahan sistem saat menyimpan perubahan Qty PO & WD. Silakan coba lagi.');
        }

        $request->session()->forget(self::SESSION_KEY);

        return redirect()->route('items.index')
            ->with('success', "Berhasil memperbarui Qty PO / Working Days pada {$updatedCount} item. Standar stok harian (Std Day 1/2/3) dan status seluruh item telah dihitung ulang.");
    }

    public function cancel(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SESSION_KEY);

        return redirect()->route('items.po_import.index')
            ->with('success', 'Pratinjau import Qty PO & WD dibatalkan.');
    }

    private function parseNumericPo(mixed $raw): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            return is_finite((float) $raw) ? (float) $raw : null;
        }

        $str = trim((string) $raw);
        if ($str === '') {
            return null;
        }

        $str = str_replace(' ', '', $str);

        if (is_numeric($str)) {
            return (float) $str;
        }

        // Format Indonesia: 1.500,50 -> 1500.50
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $str)) {
            $str = str_replace('.', '', $str);
            $str = str_replace(',', '.', $str);
            return is_numeric($str) ? (float) $str : null;
        }

        // Format koma desimal tunggal: 1500,5 -> 1500.5
        if (preg_match('/^\d+,\d+$/', $str)) {
            $str = str_replace(',', '.', $str);
            return is_numeric($str) ? (float) $str : null;
        }

        // Format ribuan koma: 1,500.50 -> 1500.50
        if (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $str)) {
            $str = str_replace(',', '', $str);
            return is_numeric($str) ? (float) $str : null;
        }

        return null;
    }

    private function parseIntegerWd(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw;
        }

        if (is_float($raw)) {
            if (!is_finite($raw) || abs($raw - round($raw)) > 0.00001) {
                return null;
            }
            return (int) round($raw);
        }

        $str = trim((string) $raw);
        if ($str === '' || !preg_match('/^\d+$/', $str)) {
            return null;
        }

        return (int) $str;
    }
}