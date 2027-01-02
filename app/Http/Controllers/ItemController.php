<?php

namespace App\Http\Controllers;

use App\Models\BoxType;
use App\Models\Company;
use App\Models\InventoryStock;
use App\Models\Item;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class ItemController extends Controller
{
    private const MAX_GD_IMAGE_PIXELS = 20000000;

    public function index(Request $request)
    {
        $companies = Company::orderByRaw("CASE type_company WHEN 'CUSTOMER' THEN 1 WHEN 'INTERNAL' THEN 2 ELSE 3 END")
            ->orderBy('company_code')
            ->get();
        $boxTypes  = BoxType::withCount('items')->orderBy('name')->get();
        $uoms      = ['PCS', 'KG', 'SHEET', 'BATANG', 'MTR', 'LTR', 'SET'];
        $types     = ['FG', 'FG/KOMPONEN', 'KOMPONEN', 'RM', 'TRANSIT'];

        $query = Item::with([
            'company',
            'boxType',
            'inventoryStock',
        ]);

        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('part_no', 'like', "%{$s}%")
                  ->orWhere('part_name', 'like', "%{$s}%");
            });
        }

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        $items = $query->orderBy('id', 'desc')->get();

        if ($items->isNotEmpty()) {
            $usedStats = $this->loadUsedItemStats();

            // Kirim koleksi $items langsung hanya saat tanpa filter; saat terfilter tetap hitung dari seluruh item aktif
            $isUnfiltered = !$request->filled('search') && !$request->filled('type');
            $stdMap       = Item::computeStdDay1Map($isUnfiltered ? $items : null);

            foreach ($items as $it) {
                $id    = (int) $it->id;
                $stats = $usedStats[$id] ?? null;

                $it->setCachedStdDay1((float) ($stdMap[$id] ?? 0.0));
                $it->setPreloadedHasHistory($stats !== null);

                if ($stats !== null) {
                    foreach ($stats as $attr => $cnt) {
                        $it->setAttribute($attr, $cnt);
                    }
                }
            }
        }

        $trashedCount = Item::onlyTrashed()->count();

        return view('items.index', compact('items', 'companies', 'boxTypes', 'uoms', 'types', 'trashedCount'));
    }

    public function info(Item $item)
    {
        $item->load([
            'company',
            'boxType',
            'inventoryStock',
            'bomsAsOutput.inputItem.inventoryStock',
            'bomsAsOutput.process',
            'bomsAsInput.outputItem.inventoryStock',
            'bomsAsInput.process',
        ]);

        return response()->json($item->buildMaterialInfoPayload());
    }

    /**
     * Halaman cetak Label QR Rak (Non-RM 10x5 cm & RM A4 ÷ 3) & Label Barang per Tipe Item
     * (QC PASS 10x8 cm & PRODUCT LABEL 10x6 cm) lengkap dengan pengatur Qty & muat cepat per tipe.
     */
    public function qrPrint(Request $request)
    {
        $layout = (string) $request->query('layout', 'a4_2');
        if (!in_array($layout, ['a4_2', 'a4_3', 'a4_4', 'thermal'], true)) {
            $layout = 'a4_2';
        }

        $template = (string) $request->query('template', 'rack');
        if (!in_array($template, ['rack', 'label'], true)) {
            $template = 'rack';
        }

        $ids    = [];
        $rawIds = $request->input('ids');
        if (is_array($rawIds)) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $rawIds), fn ($v) => $v > 0)));
        } elseif (is_string($rawIds) && trim($rawIds) !== '') {
            $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $rawIds)), fn ($v) => $v > 0)));
        }

        if (empty($ids) && $request->filled('item_id')) {
            $singleId = (int) $request->input('item_id');
            if ($singleId > 0) {
                $ids = [$singleId];
            }
        }

        if (empty($ids) && !$request->boolean('all')) {
            return redirect()->route('items.index')
                ->with('error', 'Pilih minimal 1 item untuk mencetak label QR.');
        }

        $eager = [
            'company',
            'boxType',
            'bomsAsOutput.inputItem',
            'bomsAsOutput.process',
            'bomsAsInput.outputItem.company',
            'bomsAsInput.process',
        ];

        $allActiveModels = Item::with($eager)
            ->orderBy('type')
            ->orderBy('part_name')
            ->get();

        $itemsById = $allActiveModels->keyBy('id');

        $stripCompanyPrefix = function (?string $code): string {
            $raw = trim((string) $code);
            if ($raw === '') {
                return '-';
            }
            $stripped = preg_replace('/^(?:CUST|CUS|SUPP|SUP|INT)[\-\s_]+/i', '', $raw);
            return ($stripped !== null && trim($stripped) !== '') ? trim($stripped) : $raw;
        };

        $shortenUom = function (?string $uom): string {
            return match (strtoupper(trim((string) $uom))) {
                'SHEET'  => 'SHT',
                'BATANG' => 'BTG',
                default  => strtoupper(trim((string) $uom)) ?: 'UNIT',
            };
        };

        $formatNumberId = function (float $val, int $maxDecimals = 3): string {
            if ($val <= 0) {
                return '-';
            }
            $rounded = round($val, $maxDecimals);
            if ($rounded <= 0.0) {
                $raw = rtrim(rtrim(number_format($val, 6, ',', '.'), '0'), ',');
                return $raw !== '' ? $raw : '-';
            }
            $formatted = number_format($rounded, $maxDecimals, ',', '.');
            if ($maxDecimals > 0) {
                $formatted = rtrim($formatted, '0');
                $formatted = rtrim($formatted, ',');
            }
            return $formatted !== '' ? $formatted : '-';
        };

        $formatRmBqEntry = function (float $qtyUsage, ?string $displayRaw, string $rmUom, string $outUom) use ($shortenUom, $formatNumberId): array {
            if ($qtyUsage <= 0) {
                return ['value' => '-', 'unit' => ''];
            }

            $rmUomUp  = strtoupper(trim($rmUom));
            $outUomUp = strtoupper(trim($outUom)) ?: 'PCS';
            $disp     = preg_replace('/\s+/', '', str_replace([',', ':'], ['.', '/'], trim((string) $displayRaw)));

            // Untuk RM non-berat/volume (SHEET, BATANG, MTR, dll.), tampilkan yield output per 1 satuan RM (misal 1/13 -> 13 PCS/SHT)
            if (!in_array($rmUomUp, ['KG', 'LTR'], true)) {
                if (preg_match('/^1\/(\d+)$/', $disp, $m)) {
                    $den = (int) $m[1];
                    if ($den > 0) {
                        return [
                            'value' => (string) $den,
                            'unit'  => $outUomUp . '/' . $shortenUom($rmUomUp),
                        ];
                    }
                }

                if ($qtyUsage < 1.0) {
                    $yield      = 1.0 / $qtyUsage;
                    $nearestInt = round($yield);
                    $valStr     = abs($yield - $nearestInt) < 0.01
                        ? (string) (int) $nearestInt
                        : $formatNumberId($yield, 2);

                    return [
                        'value' => $valStr,
                        'unit'  => $outUomUp . '/' . $shortenUom($rmUomUp),
                    ];
                }
            }

            // Default untuk COIL (KG) / LTR atau pemakaian >= 1 satuan RM per 1 output (maks 3 desimal, misal 0,227 KG)
            return [
                'value' => $formatNumberId($qtyUsage, 3),
                'unit'  => $rmUomUp,
            ];
        };

        $joinLimited = function (array $values, int $limit = 2, string $sep = ' / '): string {
            $unique = array_values(array_unique(array_filter(
                array_map(fn ($v) => trim((string) $v), $values),
                fn ($v) => $v !== '' && $v !== '-'
            )));

            $count = count($unique);
            if ($count === 0) {
                return '-';
            }
            if ($count <= $limit) {
                return implode($sep, $unique);
            }
            return implode($sep, array_slice($unique, 0, $limit)) . ' (+' . ($count - $limit) . ')';
        };

        // Telusuri BOM bertingkat ke hilir secara in-memory untuk menemukan Customer akhir dari sebuah RM
        $resolveRmCustomers = function (int $startItemId) use ($itemsById, $stripCompanyPrefix): array {
            $customers = [];
            $visited   = [];
            $queue     = [$startItemId];

            while (!empty($queue)) {
                $currId = array_shift($queue);
                if (isset($visited[$currId])) {
                    continue;
                }
                $visited[$currId] = true;

                $curr = $itemsById->get($currId);
                if (!$curr) {
                    continue;
                }

                foreach ($curr->bomsAsInput as $b) {
                    $outId = (int) $b->output_item_id;
                    $out   = $itemsById->get($outId);
                    if (!$out) {
                        continue;
                    }
                    if (($out->company->type_company ?? null) === 'CUSTOMER') {
                        $short = $stripCompanyPrefix($out->company->company_code ?? '');
                        if ($short !== '-' && !in_array($short, $customers, true)) {
                            $customers[] = $short;
                        }
                    }
                    if (!isset($visited[$outId])) {
                        $queue[] = $outId;
                    }
                }
            }

            return $customers;
        };

        $formatLabel = function (Item $it, int $qty = 1) use ($stripCompanyPrefix, $formatRmBqEntry, $joinLimited, $resolveRmCustomers): array {
            $companyCode  = $it->company->company_code ?? 'INTERNAL';
            $companyName  = $it->company->company_name ?? 'PT. Dian Raya Cipta';
            $companyType  = $it->company->type_company ?? 'INTERNAL';
            $companyShort = $stripCompanyPrefix($companyCode);
            if ($companyShort === '-') {
                $companyShort = $companyCode;
            }

            // Proses & material pembentuk (untuk Label Rak FG / FG-KOMPONEN / KOMPONEN Internal)
            $outBoms = $it->bomsAsOutput->filter(fn ($b) => $b->inputItem && !$b->inputItem->trashed());

            $processes = $outBoms
                ->map(fn ($b) => $b->process?->process_name)
                ->filter()
                ->unique()
                ->values();

            $materials = $outBoms
                ->map(function ($b) {
                    $in = $b->inputItem;
                    return ($in->part_no ? $in->part_no . ' - ' : '') . $in->part_name;
                })
                ->unique()
                ->values();

            // Tujuan produk output (untuk Label Material RM / KOMPONEN Supplier & Label Rak RM)
            $inBoms = $it->bomsAsInput->filter(fn ($b) => $b->outputItem && !$b->outputItem->trashed());

            $targetOutputs = $inBoms
                ->map(function ($b) {
                    $out = $b->outputItem;
                    return [
                        'id'                => $out->id,
                        'part_no'           => $out->part_no ?: '-',
                        'part_name'         => $out->part_name,
                        'out_uom'           => $out->uom ?: 'PCS',
                        'qty_usage'         => (float) $b->qty_usage,
                        'qty_usage_display' => $b->qty_usage_display,
                        'label'             => ($out->part_no ? $out->part_no . ' - ' : '') . $out->part_name,
                    ];
                })
                ->values();

            $uniqueTargets = $targetOutputs->unique('id')->values();
            $targetCount   = $uniqueTargets->count();
            if ($targetCount === 0) {
                $targetDisplay = '-';
            } elseif ($targetCount <= 2) {
                $targetDisplay = $uniqueTargets->pluck('label')->implode(', ');
            } else {
                $targetDisplay = $uniqueTargets->take(2)->pluck('label')->implode(', ')
                    . ' (+' . ($targetCount - 2) . ' PART LAIN)';
            }

            // Bidang khusus Label Rak Raw Material (A4 ÷ 3) — tetap "-" jika belum ada BOM
            $rmPartNo   = '-';
            $rmPartName = '-';
            $rmBq       = '-';
            $rmBqUom    = '';
            $rmCustomer = '-';
            if ($it->type === 'RM' && $targetCount > 0) {
                $rmPartNo   = $joinLimited($uniqueTargets->pluck('part_no')->all(), 2, ' / ');
                $rmPartName = $joinLimited($uniqueTargets->pluck('part_name')->all(), 2, ' / ');
                $bqEntries  = $targetOutputs->map(
                    fn ($r) => $formatRmBqEntry(
                        (float) $r['qty_usage'],
                        $r['qty_usage_display'],
                        (string) $it->uom,
                        (string) $r['out_uom']
                    )
                );
                $rmBq = $joinLimited($bqEntries->pluck('value')->all(), 2, ' / ');
                if ($rmBq !== '-') {
                    $units   = array_values(array_unique(array_filter($bqEntries->pluck('unit')->all())));
                    $rmBqUom = count($units) === 1
                        ? $units[0]
                        : (count($units) > 1 ? implode(' / ', array_slice($units, 0, 2)) : (string) $it->uom);
                }
                $rmCustomer = $joinLimited($resolveRmCustomers((int) $it->id), 2, ' / ');
            }

            $isMaterialLabel = $it->type === 'RM'
                || ($it->type === 'KOMPONEN' && $companyType === 'SUPPLIER');

            $rackTitle = match ($it->type) {
                'FG'          => 'STORE FINISH GOOD',
                'FG/KOMPONEN' => 'STORE FG / KOMPONEN',
                'KOMPONEN'    => 'STORE KOMPONEN',
                'RM'          => 'STORE RAW MATERIAL',
                'TRANSIT'     => 'STORE TRANSIT',
                default       => 'STORE STOCK',
            };

            $partyLabel = match ($companyType) {
                'CUSTOMER' => 'CUSTOMER',
                'SUPPLIER' => 'SUPPLIER',
                default    => 'INTERNAL',
            };

            $partyShort = match ($companyType) {
                'CUSTOMER' => 'CUST',
                'SUPPLIER' => 'SUPP',
                default    => 'INT',
            };

            if ($isMaterialLabel) {
                $scanChecks = ['INB', 'OUT', 'RET', 'R.SUP'];
            } else {
                $scanChecks = match ($it->type) {
                    'FG'          => ['PROD', 'DELV'],
                    'FG/KOMPONEN' => ['PROD', 'OUT', 'RET', 'DELV'],
                    'KOMPONEN'    => ['PROD', 'OUT', 'RET'],
                    'TRANSIT'     => ['INB', 'DELV'],
                    default       => ['PROD', 'DELV'],
                };
            }

            [$dateCol1, $dateCol2] = match ($it->type) {
                'TRANSIT'  => ['INBOUND DATE', 'DELIVERY DATE'],
                'KOMPONEN' => ['PRODUCTION DATE', 'OUT DATE'],
                default    => ['PRODUCTION DATE', 'DELIVERY DATE'],
            };

            return [
                'id'                    => $it->id,
                'part_no'               => $it->part_no ?: '-',
                'part_name'             => $it->part_name,
                'material_self_display' => ($it->part_no ? $it->part_no . ' - ' : '') . $it->part_name,
                'image_url'             => $it->image_url,
                'box_type'              => $it->boxType?->name ?? '',
                'type'                  => $it->type,
                'uom'                   => $it->uom,
                'qty_kanban'            => floatval($it->qty_kanban),
                'company_code'          => $companyCode,
                'company_short'         => $companyShort,
                'company_name'          => $companyName,
                'company_type'          => $companyType,
                'party_label'           => $partyLabel,
                'party_short'           => $partyShort,
                'rack_title'            => $rackTitle,
                'label_kind'            => $isMaterialLabel ? 'material' : 'product',
                'processes_text'        => $processes->isNotEmpty() ? $processes->implode(' / ') : '-',
                'materials_text'        => $materials->isNotEmpty() ? $materials->implode(', ') : '-',
                'target_display'        => $targetDisplay,
                'rm_part_no'            => $rmPartNo,
                'rm_part_name'          => $rmPartName,
                'rm_bq'                 => $rmBq,
                'rm_bq_uom'             => $rmBqUom,
                'rm_supplier'           => $companyShort,
                'rm_customer'           => $rmCustomer,
                'is_shared'             => $targetCount > 1,
                'target_count'          => $targetCount,
                'scan_checks'           => $scanChecks,
                'date_col_1'            => $dateCol1,
                'date_col_2'            => $dateCol2,
                'qr_url'                => route('item_cards.show', $it->id),
                'qty'                   => max(1, min(100, $qty)),
            ];
        };

        // Format seluruh item aktif sekali saja (0 query tambahan)
        $allActiveItems = $allActiveModels
            ->map(fn (Item $it) => $formatLabel($it, 1))
            ->values();

        if (!empty($ids)) {
            $idLookup = array_flip($ids);
            $selected = $allActiveItems->filter(fn (array $row) => isset($idLookup[$row['id']]))->values();
        } else {
            $typeFilter = $request->filled('type') ? (string) $request->query('type') : '';
            $selected   = $typeFilter !== ''
                ? $allActiveItems->filter(fn (array $row) => $row['type'] === $typeFilter)->values()
                : $allActiveItems;
        }

        if ($selected->isEmpty()) {
            return redirect()->route('items.index')
                ->with('error', 'Tidak ada item aktif yang cocok untuk dicetak.');
        }

        $rawQtys = $request->input('qtys', []);
        $labels  = $selected->map(function (array $row) use ($rawQtys) {
            if (is_array($rawQtys) && isset($rawQtys[$row['id']])) {
                $row['qty'] = max(1, min(100, (int) $rawQtys[$row['id']]));
            }
            return $row;
        })->values();

        return view('items.qr-print', [
            'labels'         => $labels,
            'allActiveItems' => $allActiveItems,
            'layout'         => $layout,
            'template'       => $template,
            'currentUrl'     => $request->getSchemeAndHttpHost(),
            'isLocalUrl'     => str_contains($request->getHost(), 'trycloudflare')
                || str_contains($request->getHost(), 'ngrok')
                || in_array($request->getHost(), ['127.0.0.1', 'localhost'], true)
                || str_ends_with($request->getHost(), '.test'),
        ]);
    }

    public function trashed(Request $request)
    {
        $query = Item::onlyTrashed()->with(['company', 'boxType', 'inventoryStock']);

        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('part_no', 'like', "%{$s}%")
                  ->orWhere('part_name', 'like', "%{$s}%");
            });
        }

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        $items = $query->orderBy('deleted_at', 'desc')->get();
        $types = ['FG', 'FG/KOMPONEN', 'KOMPONEN', 'RM', 'TRANSIT'];

        return view('items.trashed', compact('items', 'types'));
    }

    public function store(Request $request)
    {
        $request->merge([
            'part_no'   => $request->filled('part_no') ? strtoupper(trim((string) $request->part_no)) : null,
            'part_name' => strtoupper(trim((string) $request->part_name)),
        ]);

        $type         = (string) $request->input('type');
        $allowsPo     = in_array($type, ['FG', 'TRANSIT', 'FG/KOMPONEN'], true);
        $allowsKanban = in_array($type, ['FG', 'TRANSIT', 'FG/KOMPONEN', 'KOMPONEN', 'RM'], true);

        $rules = [
            'part_no' => [
                $type === 'RM' ? 'nullable' : 'required',
                'string',
                'max:100',
                Rule::unique('items', 'part_no')->whereNull('deleted_at'),
            ],
            'part_name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('items', 'part_name')->whereNull('deleted_at'),
            ],
            'image'       => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
            'box_type_id' => ['nullable', 'integer', Rule::exists('box_types', 'id')],
            'type'        => 'required|in:RM,FG,FG/KOMPONEN,KOMPONEN,TRANSIT',
            'uom'         => 'required|in:PCS,KG,SHEET,BATANG,MTR,LTR,SET',
            'company_id'  => ['required', 'integer', Rule::exists('companies', 'id')->whereNull('deleted_at')],
        ];

        if ($allowsPo) {
            $rules['qty_po']       = 'nullable|numeric|min:0|max:' . Item::MAX_QTY;
            $rules['working_days'] = 'nullable|integer|min:0|max:366';
        }
        if ($allowsKanban) {
            $rules['qty_kanban']   = 'nullable|numeric|min:0|max:' . Item::MAX_QTY;
        }

        $request->validate($rules, [
            'part_no.required'   => 'Part No wajib diisi untuk tipe item selain RM.',
            'part_no.unique'     => "Part No {$request->part_no} sudah terdaftar pada item aktif lain.",
            'part_name.unique'   => "Part Name {$request->part_name} sudah terdaftar pada item aktif lain.",
            'image.image'        => 'File foto part harus berupa gambar (JPG, PNG, atau WebP).',
            'image.mimes'        => 'Format foto part yang didukung hanya JPG, JPEG, PNG, atau WebP.',
            'image.max'          => 'Ukuran file foto part maksimal 5 MB.',
            'box_type_id.exists' => 'Tipe Box tidak ditemukan atau sudah dihapus.',
            'company_id.exists'  => 'Perusahaan tidak ditemukan atau sudah dinonaktifkan.',
            'qty_po.max'         => 'Qty PO maksimal 99.999.999,99.',
            'qty_kanban.max'     => 'Qty Kanban maksimal 99.999.999,99.',
        ]);

        // Validasi kesesuaian Type Item vs Type Company
        $company      = Company::findOrFail($request->company_id);
        $allowedTypes = Item::allowedCompanyTypesForItemType($type);

        if (!in_array($company->type_company, $allowedTypes, true)) {
            return back()->withInput()->with(
                'error',
                "Perusahaan bertipe {$company->type_company} tidak sesuai untuk item bertipe {$type}. Tipe perusahaan yang diizinkan: " . implode(' / ', $allowedTypes) . '.'
            );
        }

        $uploadedImagePath = null;
        $boxTypeId         = $request->filled('box_type_id') ? (int) $request->box_type_id : null;

        try {
            if ($request->hasFile('image')) {
                $uploadedImagePath = $this->storeOptimizedItemImage($request->file('image'));
            }

            DB::transaction(function () use ($request, $allowsPo, $allowsKanban, $uploadedImagePath, $boxTypeId) {
                $qtyPo       = ($allowsPo && $request->filled('qty_po')) ? round((float) $request->qty_po, 2) : 0;
                $workingDays = ($allowsPo && $request->filled('working_days')) ? (int) $request->working_days : 0;
                $qtyKanban   = ($allowsKanban && $request->filled('qty_kanban')) ? round((float) $request->qty_kanban, 2) : 0;

                $calc = $allowsPo
                    ? Item::calculatePoKanbanStd($qtyPo, $workingDays, $qtyKanban)
                    : ['std_day_1_po_wd' => 0, 'std_day_1' => 0];

                $item = Item::create([
                    'part_no'         => $request->part_no,
                    'part_name'       => $request->part_name,
                    'image_path'      => $uploadedImagePath,
                    'box_type_id'     => $boxTypeId,
                    'type'            => $request->type,
                    'uom'             => $request->uom,
                    'company_id'      => $request->company_id,
                    'qty_po'          => $qtyPo,
                    'working_days'    => $workingDays,
                    'qty_kanban'      => $qtyKanban,
                    'std_day_1_po_wd' => $calc['std_day_1_po_wd'],
                    'std_day_1'       => $calc['std_day_1'],
                ]);

                InventoryStock::firstOrCreate(
                    ['item_id' => $item->id],
                    ['current_stock' => 0, 'status_stock' => 'EMPTY STOCK']
                );
            }, 3);
        } catch (Throwable $e) {
            $this->deleteItemImage($uploadedImagePath);
            Log::error('Gagal menyimpan Master Item baru.', [
                'user_id'   => Auth::id(),
                'part_name' => $request->part_name,
                'error'     => $e->getMessage(),
            ]);

            return back()->withInput()->with('error', 'Terjadi kesalahan sistem saat menyimpan Master Item. Silakan coba lagi.');
        }

        return redirect()->route('items.index')->with('success', 'Master Item baru berhasil didaftarkan.');
    }

    public function update(Request $request, Item $item)
    {
        $hasHistory = $item->hasTransactionHistory();
        $oldImage   = $item->image_path;

        if (!$hasHistory) {
            $request->merge([
                'part_no'   => $request->filled('part_no') ? strtoupper(trim((string) $request->part_no)) : null,
                'part_name' => strtoupper(trim((string) $request->part_name)),
            ]);

            $type         = (string) $request->input('type', $item->type);
            $allowsPo     = in_array($type, ['FG', 'TRANSIT', 'FG/KOMPONEN'], true);
            $allowsKanban = in_array($type, ['FG', 'TRANSIT', 'FG/KOMPONEN', 'KOMPONEN', 'RM'], true);

            $rules = [
                'part_no' => [
                    $type === 'RM' ? 'nullable' : 'required',
                    'string',
                    'max:100',
                    Rule::unique('items', 'part_no')->ignore($item->id)->whereNull('deleted_at'),
                ],
                'part_name' => [
                    'required',
                    'string',
                    'max:255',
                    Rule::unique('items', 'part_name')->ignore($item->id)->whereNull('deleted_at'),
                ],
                'image'        => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
                'remove_image' => 'nullable|boolean',
                'box_type_id'  => ['nullable', 'integer', Rule::exists('box_types', 'id')],
                'type'         => 'required|in:RM,FG,FG/KOMPONEN,KOMPONEN,TRANSIT',
                'uom'          => 'required|in:PCS,KG,SHEET,BATANG,MTR,LTR,SET',
                'company_id'   => ['required', 'integer', Rule::exists('companies', 'id')->whereNull('deleted_at')],
            ];

            if ($allowsPo) {
                $rules['qty_po']       = 'nullable|numeric|min:0|max:' . Item::MAX_QTY;
                $rules['working_days'] = 'nullable|integer|min:0|max:366';
            }
            if ($allowsKanban) {
                $rules['qty_kanban']   = 'nullable|numeric|min:0|max:' . Item::MAX_QTY;
            }

            $request->validate($rules, [
                'part_no.required'   => 'Part No wajib diisi untuk tipe item selain RM.',
                'part_no.unique'     => "Part No {$request->part_no} sudah terdaftar pada item aktif lain.",
                'part_name.unique'   => "Part Name {$request->part_name} sudah terdaftar pada item aktif lain.",
                'image.image'        => 'File foto part harus berupa gambar (JPG, PNG, atau WebP).',
                'image.mimes'        => 'Format foto part yang didukung hanya JPG, JPEG, PNG, atau WebP.',
                'image.max'          => 'Ukuran file foto part maksimal 5 MB.',
                'box_type_id.exists' => 'Tipe Box tidak ditemukan atau sudah dihapus.',
                'company_id.exists'  => 'Perusahaan tidak ditemukan atau sudah dinonaktifkan.',
                'qty_po.max'         => 'Qty PO maksimal 99.999.999,99.',
                'qty_kanban.max'     => 'Qty Kanban maksimal 99.999.999,99.',
            ]);

            $company      = Company::findOrFail($request->company_id);
            $allowedTypes = Item::allowedCompanyTypesForItemType($type);

            if (!in_array($company->type_company, $allowedTypes, true)) {
                return back()->withInput()->with(
                    'error',
                    "Perusahaan bertipe {$company->type_company} tidak sesuai untuk item bertipe {$type}. Tipe perusahaan yang diizinkan: " . implode(' / ', $allowedTypes) . '.'
                );
            }

            $qtyPo       = ($allowsPo && $request->filled('qty_po')) ? round((float) $request->qty_po, 2) : 0;
            $workingDays = ($allowsPo && $request->filled('working_days')) ? (int) $request->working_days : 0;
            $qtyKanban   = ($allowsKanban && $request->filled('qty_kanban')) ? round((float) $request->qty_kanban, 2) : 0;
            $boxTypeId   = $request->has('box_type_id')
                ? ($request->filled('box_type_id') ? (int) $request->box_type_id : null)
                : $item->box_type_id;

            $calc = $allowsPo
                ? Item::calculatePoKanbanStd($qtyPo, $workingDays, $qtyKanban)
                : ['std_day_1_po_wd' => 0, 'std_day_1' => 0];

            $newImagePath   = $oldImage;
            $uploadedPath   = null;
            $shouldCleanOld = false;

            try {
                if ($request->hasFile('image')) {
                    $uploadedPath   = $this->storeOptimizedItemImage($request->file('image'));
                    $newImagePath   = $uploadedPath;
                    $shouldCleanOld = !empty($oldImage);
                } elseif ($request->boolean('remove_image')) {
                    $newImagePath   = null;
                    $shouldCleanOld = !empty($oldImage);
                }

                DB::transaction(function () use ($item, $request, $type, $qtyPo, $workingDays, $qtyKanban, $calc, $newImagePath, $boxTypeId) {
                    $item->update([
                        'part_no'         => $request->part_no,
                        'part_name'       => $request->part_name,
                        'image_path'      => $newImagePath,
                        'box_type_id'     => $boxTypeId,
                        'type'            => $type,
                        'uom'             => $request->uom,
                        'company_id'      => $request->company_id,
                        'qty_po'          => $qtyPo,
                        'working_days'    => $workingDays,
                        'qty_kanban'      => $qtyKanban,
                        'std_day_1_po_wd' => $calc['std_day_1_po_wd'],
                        'std_day_1'       => $calc['std_day_1'],
                    ]);

                    InventoryStock::refreshAllActiveStatuses();
                }, 3);
            } catch (Throwable $e) {
                $this->deleteItemImage($uploadedPath);
                Log::error('Gagal memperbarui Master Item.', [
                    'user_id' => Auth::id(),
                    'item_id' => $item->id,
                    'error'   => $e->getMessage(),
                ]);

                return back()->withInput()->with('error', 'Terjadi kesalahan sistem saat memperbarui Master Item. Silakan coba lagi.');
            }

            if ($shouldCleanOld) {
                $this->deleteItemImage($oldImage);
            }
        } else {
            $request->validate([
                'image'        => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
                'remove_image' => 'nullable|boolean',
                'box_type_id'  => ['nullable', 'integer', Rule::exists('box_types', 'id')],
                'qty_po'       => 'nullable|numeric|min:0|max:' . Item::MAX_QTY,
                'working_days' => 'nullable|integer|min:0|max:366',
                'qty_kanban'   => 'nullable|numeric|min:0|max:' . Item::MAX_QTY,
            ], [
                'image.image'        => 'File foto part harus berupa gambar (JPG, PNG, atau WebP).',
                'image.mimes'        => 'Format foto part yang didukung hanya JPG, JPEG, PNG, atau WebP.',
                'image.max'          => 'Ukuran file foto part maksimal 5 MB.',
                'box_type_id.exists' => 'Tipe Box tidak ditemukan atau sudah dihapus.',
                'qty_po.max'         => 'Qty PO maksimal 99.999.999,99.',
                'qty_kanban.max'     => 'Qty Kanban maksimal 99.999.999,99.',
            ]);

            if (in_array($item->type, ['RM', 'KOMPONEN'], true)) {
                $hasImageChange   = $request->hasFile('image') || $request->boolean('remove_image');
                $hasKanbanChange  = $request->has('qty_kanban');
                $hasBoxTypeChange = $request->has('box_type_id');

                if (!$hasImageChange && !$hasKanbanChange && !$hasBoxTypeChange) {
                    return back()->with('error', 'Parameter item bertipe ' . $item->type . ' yang sudah memiliki riwayat transaksi mengikuti perhitungan BOM secara otomatis.');
                }

                $qtyKanban = $hasKanbanChange
                    ? ($request->filled('qty_kanban') ? round((float) $request->qty_kanban, 2) : 0)
                    : (float) $item->qty_kanban;
                $boxTypeId = $hasBoxTypeChange
                    ? ($request->filled('box_type_id') ? (int) $request->box_type_id : null)
                    : $item->box_type_id;

                $newImagePath   = $oldImage;
                $uploadedPath   = null;
                $shouldCleanOld = false;

                try {
                    if ($request->hasFile('image')) {
                        $uploadedPath   = $this->storeOptimizedItemImage($request->file('image'));
                        $newImagePath   = $uploadedPath;
                        $shouldCleanOld = !empty($oldImage);
                    } elseif ($request->boolean('remove_image')) {
                        $newImagePath   = null;
                        $shouldCleanOld = !empty($oldImage);
                    }

                    DB::transaction(function () use ($item, $qtyKanban, $newImagePath, $boxTypeId) {
                        $item->update([
                            'image_path'  => $newImagePath,
                            'box_type_id' => $boxTypeId,
                            'qty_kanban'  => $qtyKanban,
                        ]);
                    }, 3);
                } catch (Throwable $e) {
                    $this->deleteItemImage($uploadedPath);
                    Log::error('Gagal memperbarui Master Item (RM/KOMPONEN).', [
                        'user_id' => Auth::id(),
                        'item_id' => $item->id,
                        'error'   => $e->getMessage(),
                    ]);

                    return back()->withInput()->with('error', 'Terjadi kesalahan sistem saat memperbarui Master Item. Silakan coba lagi.');
                }

                if ($shouldCleanOld) {
                    $this->deleteItemImage($oldImage);
                }

                return redirect()->route('items.index')->with('success', 'Data Master Item berhasil diperbarui.');
            }

            $qtyPo       = $request->filled('qty_po') ? round((float) $request->qty_po, 2) : 0;
            $workingDays = $request->filled('working_days') ? (int) $request->working_days : 0;
            $qtyKanban   = $request->filled('qty_kanban') ? round((float) $request->qty_kanban, 2) : 0;
            $boxTypeId   = $request->has('box_type_id')
                ? ($request->filled('box_type_id') ? (int) $request->box_type_id : null)
                : $item->box_type_id;

            $calc = Item::calculatePoKanbanStd($qtyPo, $workingDays, $qtyKanban);

            $newImagePath   = $oldImage;
            $uploadedPath   = null;
            $shouldCleanOld = false;

            try {
                if ($request->hasFile('image')) {
                    $uploadedPath   = $this->storeOptimizedItemImage($request->file('image'));
                    $newImagePath   = $uploadedPath;
                    $shouldCleanOld = !empty($oldImage);
                } elseif ($request->boolean('remove_image')) {
                    $newImagePath   = null;
                    $shouldCleanOld = !empty($oldImage);
                }

                DB::transaction(function () use ($item, $qtyPo, $workingDays, $qtyKanban, $calc, $newImagePath, $boxTypeId) {
                    $item->update([
                        'image_path'      => $newImagePath,
                        'box_type_id'     => $boxTypeId,
                        'qty_po'          => $qtyPo,
                        'working_days'    => $workingDays,
                        'qty_kanban'      => $qtyKanban,
                        'std_day_1_po_wd' => $calc['std_day_1_po_wd'],
                        'std_day_1'       => $calc['std_day_1'],
                    ]);

                    InventoryStock::refreshAllActiveStatuses();
                }, 3);
            } catch (Throwable $e) {
                $this->deleteItemImage($uploadedPath);
                Log::error('Gagal memperbarui parameter PO/WD Master Item.', [
                    'user_id' => Auth::id(),
                    'item_id' => $item->id,
                    'error'   => $e->getMessage(),
                ]);

                return back()->withInput()->with('error', 'Terjadi kesalahan sistem saat memperbarui Master Item. Silakan coba lagi.');
            }

            if ($shouldCleanOld) {
                $this->deleteItemImage($oldImage);
            }
        }

        return redirect()->route('items.index')->with('success', 'Data Master Item berhasil diperbarui.');
    }

    public function destroy(Item $item)
    {
        if ($item->hasTransactionHistory()) {
            try {
                DB::transaction(function () use ($item) {
                    $item->delete();
                    InventoryStock::refreshAllActiveStatuses();
                }, 3);
            } catch (Throwable $e) {
                Log::error('Gagal menonaktifkan Master Item.', [
                    'user_id' => Auth::id(),
                    'item_id' => $item->id,
                    'error'   => $e->getMessage(),
                ]);

                return back()->with('error', 'Terjadi kesalahan sistem saat menonaktifkan item. Silakan coba lagi.');
            }

            return redirect()->route('items.index')->with('success', 'Item berhasil dinonaktifkan karena sudah memiliki riwayat transaksi.');
        }

        $oldImage = $item->image_path;

        try {
            DB::transaction(function () use ($item) {
                InventoryStock::where('item_id', $item->id)->delete();
                $item->forceDelete();
            }, 3);
        } catch (Throwable $e) {
            Log::error('Gagal menghapus permanen Master Item.', [
                'user_id' => Auth::id(),
                'item_id' => $item->id,
                'error'   => $e->getMessage(),
            ]);

            return back()->with('error', 'Terjadi kesalahan sistem saat menghapus item. Silakan coba lagi.');
        }

        $this->deleteItemImage($oldImage);

        return redirect()->route('items.index')->with('success', 'Item belum memiliki riwayat transaksi dan berhasil dihapus permanen.');
    }

    public function restore($id)
    {
        $item = Item::onlyTrashed()->findOrFail($id);

        if (!empty($item->part_no) && Item::where('part_no', $item->part_no)->exists()) {
            return back()->with('error', "Gagal mengaktifkan kembali: Part No {$item->part_no} sudah digunakan oleh item aktif lain.");
        }

        if (Item::where('part_name', $item->part_name)->exists()) {
            return back()->with('error', "Gagal mengaktifkan kembali: Part Name {$item->part_name} sudah digunakan oleh item aktif lain.");
        }

        try {
            DB::transaction(function () use ($item) {
                $item->restore();

                InventoryStock::firstOrCreate(
                    ['item_id' => $item->id],
                    ['current_stock' => 0, 'status_stock' => 'EMPTY STOCK']
                );

                InventoryStock::refreshAllActiveStatuses();
            }, 3);
        } catch (Throwable $e) {
            Log::error('Gagal mengaktifkan kembali Master Item.', [
                'user_id' => Auth::id(),
                'item_id' => $item->id,
                'error'   => $e->getMessage(),
            ]);

            return back()->with('error', 'Terjadi kesalahan sistem saat mengaktifkan kembali item. Silakan coba lagi.');
        }

        return redirect()->route('items.trashed')->with('success', 'Item berhasil diaktifkan kembali.');
    }

    /**
     * Kumpulkan statistik jumlah riwayat transaksi dan resep BOM (aktif maupun arsip) per item
     * melalui agregasi GROUP BY ringan tanpa 17 subquery COUNT(*) per baris Master Item.
     *
     * @return array<int, array<string, int>>
     */
    private function loadUsedItemStats(): array
    {
        $sources = [
            ['inbounds', 'item_id', 'inbounds_count'],
            ['material_outs', 'material_item_id', 'material_outs_as_material_count'],
            ['material_outs', 'target_item_id', 'material_outs_as_target_count'],
            ['material_returns', 'material_item_id', 'material_returns_as_material_count'],
            ['material_returns', 'target_item_id', 'material_returns_as_target_count'],
            ['productions', 'item_id', 'productions_count'],
            ['production_ngs', 'item_id', 'production_ngs_count'],
            ['deliveries', 'item_id', 'deliveries_count'],
            ['return_to_suppliers', 'item_id', 'return_to_suppliers_count'],
            ['stock_adjustments', 'item_id', 'stock_adjustments_count'],
            ['problem_delays', 'item_id', 'problem_delays_count'],
            ['lot_tracers', 'material_item_id', 'lot_tracers_as_material_count'],
            ['lot_tracers', 'target_item_id', 'lot_tracers_as_target_count'],
            ['boms', 'output_item_id', 'boms_as_output_all_count'],
            ['boms', 'input_item_id', 'boms_as_input_all_count'],
        ];

        $stats = [];
        foreach ($sources as [$table, $column, $attr]) {
            $rows = DB::table($table)
                ->select($column, DB::raw('COUNT(*) as cnt'))
                ->whereNotNull($column)
                ->groupBy($column)
                ->pluck('cnt', $column);

            foreach ($rows as $itemId => $cnt) {
                $count = (int) $cnt;
                if ($itemId !== null && $count > 0) {
                    $stats[(int) $itemId][$attr] = $count;
                }
            }
        }

        return $stats;
    }

    /**
     * Resize & kompres otomatis foto part (maks sisi 600px, JPEG kualitas 75%) ke storage/app/public/items/.
     * Melewati dekompresi GD bila dimensi piksel melebihi 20 MP untuk mencegah Out-of-Memory di shared hosting.
     */
    private function storeOptimizedItemImage(UploadedFile $file): string
    {
        $filename = 'items/' . Str::uuid()->toString() . '.jpg';
        $realPath = $file->getRealPath();

        if ($realPath && function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
            $imgInfo    = @getimagesize($realPath);
            $pixelCount = (is_array($imgInfo) && isset($imgInfo[0], $imgInfo[1]))
                ? ((int) $imgInfo[0] * (int) $imgInfo[1])
                : 0;

            if ($pixelCount > 0 && $pixelCount <= self::MAX_GD_IMAGE_PIXELS) {
                $raw = @file_get_contents($realPath);
                if ($raw !== false) {
                    $src = @imagecreatefromstring($raw);
                    if ($src !== false) {
                        // Perbaiki rotasi foto HP dari EXIF JPEG jika tersedia (aman jika imagerotate mengembalikan false)
                        if (function_exists('exif_read_data') && str_contains(strtolower((string) $file->getMimeType()), 'jpeg')) {
                            $exif  = @exif_read_data($realPath);
                            $ori   = (int) ($exif['Orientation'] ?? 1);
                            $angle = match ($ori) {
                                3       => 180,
                                6       => -90,
                                8       => 90,
                                default => 0,
                            };
                            if ($angle !== 0) {
                                $rotated = @imagerotate($src, $angle, 0);
                                if ($rotated !== false) {
                                    imagedestroy($src);
                                    $src = $rotated;
                                }
                            }
                        }

                        $srcW = imagesx($src);
                        $srcH = imagesy($src);
                        $max  = 600;

                        if ($srcW > $max || $srcH > $max) {
                            $scale = min($max / max(1, $srcW), $max / max(1, $srcH));
                            $dstW  = max(1, (int) round($srcW * $scale));
                            $dstH  = max(1, (int) round($srcH * $scale));
                        } else {
                            $dstW = max(1, $srcW);
                            $dstH = max(1, $srcH);
                        }

                        $dst = imagecreatetruecolor($dstW, $dstH);
                        if ($dst !== false) {
                            $white = imagecolorallocate($dst, 255, 255, 255);
                            imagefill($dst, 0, 0, $white);
                            imagecopyresampled($dst, $src, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

                            ob_start();
                            imagejpeg($dst, null, 75);
                            $binary = ob_get_clean();

                            imagedestroy($src);
                            imagedestroy($dst);

                            if (is_string($binary) && $binary !== '') {
                                Storage::disk('public')->put($filename, $binary);
                                return $filename;
                            }
                        } else {
                            imagedestroy($src);
                        }
                    }
                }
            }
        }

        return (string) $file->store('items', 'public');
    }

    private function deleteItemImage(?string $path): void
    {
        if (!empty($path) && Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }
}