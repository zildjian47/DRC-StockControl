<?php

namespace App\Http\Controllers;

use App\Models\BoxType;
use App\Models\Item;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

class BoxTypeController extends Controller
{
    private function normalizeName(?string $raw): string
    {
        $clean = preg_replace('/\s+/', ' ', trim((string) $raw));
        return mb_strtoupper((string) $clean, 'UTF-8');
    }

    public function store(Request $request)
    {
        $request->merge([
            'name' => $this->normalizeName($request->input('name')),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('box_types', 'name')],
        ], [
            'name.required' => 'Nama Tipe Box wajib diisi.',
            'name.max'      => 'Nama Tipe Box maksimal 100 karakter.',
            'name.unique'   => "Tipe Box {$request->name} sudah terdaftar.",
        ]);

        try {
            $boxType = BoxType::create([
                'name' => $validated['name'],
            ]);
        } catch (Throwable $e) {
            Log::error('Gagal menyimpan Tipe Box baru.', [
                'user_id' => Auth::id(),
                'name'    => $validated['name'],
                'error'   => $e->getMessage(),
            ]);

            if ($request->expectsJson()) {
                return response()->json([
                    'ok'      => false,
                    'message' => 'Terjadi kesalahan sistem saat menyimpan Tipe Box. Silakan coba lagi.',
                ], 500);
            }

            return back()->with('error', 'Terjadi kesalahan sistem saat menyimpan Tipe Box. Silakan coba lagi.');
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok'       => true,
                'message'  => "Tipe Box {$boxType->name} berhasil ditambahkan.",
                'box_type' => [
                    'id'          => (int) $boxType->id,
                    'name'        => $boxType->name,
                    'items_count' => 0,
                ],
            ], 201);
        }

        return redirect()->route('items.index')
            ->with('success', "Tipe Box {$boxType->name} berhasil ditambahkan.");
    }

    public function update(Request $request, BoxType $boxType)
    {
        $request->merge([
            'name' => $this->normalizeName($request->input('name')),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('box_types', 'name')->ignore($boxType->id)],
        ], [
            'name.required' => 'Nama Tipe Box wajib diisi.',
            'name.max'      => 'Nama Tipe Box maksimal 100 karakter.',
            'name.unique'   => "Tipe Box {$request->name} sudah terdaftar.",
        ]);

        try {
            $boxType->update([
                'name' => $validated['name'],
            ]);
        } catch (Throwable $e) {
            Log::error('Gagal memperbarui Tipe Box.', [
                'user_id'     => Auth::id(),
                'box_type_id' => $boxType->id,
                'error'       => $e->getMessage(),
            ]);

            if ($request->expectsJson()) {
                return response()->json([
                    'ok'      => false,
                    'message' => 'Terjadi kesalahan sistem saat memperbarui Tipe Box. Silakan coba lagi.',
                ], 500);
            }

            return back()->with('error', 'Terjadi kesalahan sistem saat memperbarui Tipe Box. Silakan coba lagi.');
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok'       => true,
                'message'  => "Tipe Box berhasil diubah menjadi {$boxType->name}.",
                'box_type' => [
                    'id'          => (int) $boxType->id,
                    'name'        => $boxType->name,
                    'items_count' => (int) $boxType->items()->count(),
                ],
            ]);
        }

        return redirect()->route('items.index')
            ->with('success', "Tipe Box berhasil diubah menjadi {$boxType->name}.");
    }

    public function destroy(Request $request, BoxType $boxType)
    {
        $name        = $boxType->name;
        $activeCount = (int) $boxType->items()->count();

        try {
            DB::transaction(function () use ($boxType) {
                Item::withTrashed()
                    ->where('box_type_id', $boxType->id)
                    ->update(['box_type_id' => null]);

                $boxType->delete();
            }, 3);
        } catch (Throwable $e) {
            Log::error('Gagal menghapus Tipe Box.', [
                'user_id'     => Auth::id(),
                'box_type_id' => $boxType->id,
                'error'       => $e->getMessage(),
            ]);

            if ($request->expectsJson()) {
                return response()->json([
                    'ok'      => false,
                    'message' => 'Terjadi kesalahan sistem saat menghapus Tipe Box. Silakan coba lagi.',
                ], 500);
            }

            return back()->with('error', 'Terjadi kesalahan sistem saat menghapus Tipe Box. Silakan coba lagi.');
        }

        $msg = $activeCount > 0
            ? "Tipe Box {$name} berhasil dihapus. Tipe Box pada {$activeCount} item aktif telah dikosongkan."
            : "Tipe Box {$name} berhasil dihapus.";

        if ($request->expectsJson()) {
            return response()->json([
                'ok'      => true,
                'message' => $msg,
            ]);
        }

        return redirect()->route('items.index')->with('success', $msg);
    }
}