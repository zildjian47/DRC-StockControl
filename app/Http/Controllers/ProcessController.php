<?php

namespace App\Http\Controllers;

use App\Models\Bom;
use App\Models\LotTracer;
use App\Models\Process;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class ProcessController extends Controller
{
    public function index(Request $request)
    {
        $query = Process::withCount('lotTracers');

        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('process_name', 'like', "%{$s}%")
                  ->orWhere('process_code', 'like', "%{$s}%");
            });
        }

        $processes = $query->orderBy('process_name')->get();
        return view('processes.index', compact('processes'));
    }

    public function store(Request $request)
    {
        $request->merge([
            'process_name' => strtoupper(trim((string) $request->process_name)),
            'process_code' => strtoupper(trim((string) $request->process_code)),
        ]);

        $request->validate([
            'process_name' => 'required|string|max:255|unique:processes,process_name',
            'process_code' => ['required', 'string', 'size:1', 'regex:/^[A-Z]$/', 'unique:processes,process_code'],
        ], [
            'process_name.unique'   => 'Nama proses tersebut sudah terdaftar.',
            'process_code.required' => 'Kode proses (1 huruf) wajib diisi.',
            'process_code.size'     => 'Kode proses wajib tepat 1 huruf kapital.',
            'process_code.regex'    => 'Kode proses wajib berupa 1 huruf kapital (A–Z).',
            'process_code.unique'   => 'Kode proses tersebut sudah digunakan oleh proses lain.',
        ]);

        try {
            Process::create([
                'process_name' => $request->process_name,
                'process_code' => $request->process_code,
            ]);
        } catch (\Throwable $e) {
            Log::error('Gagal menyimpan proses manufaktur baru.', [
                'user_id'      => Auth::id(),
                'process_name' => $request->process_name,
                'error'        => $e->getMessage(),
            ]);

            return back()->withInput()->with('error', 'Terjadi kesalahan sistem saat menyimpan proses manufaktur. Silakan coba lagi.');
        }

        return redirect()->route('processes.index')->with('success', 'Proses manufaktur berhasil ditambahkan.');
    }

    public function update(Request $request, Process $process)
    {
        $request->merge([
            'process_name' => strtoupper(trim((string) $request->process_name)),
            'process_code' => strtoupper(trim((string) $request->process_code)),
        ]);

        $request->validate([
            'process_name' => 'required|string|max:255|unique:processes,process_name,' . $process->id,
            'process_code' => ['required', 'string', 'size:1', 'regex:/^[A-Z]$/', 'unique:processes,process_code,' . $process->id],
        ], [
            'process_name.unique'   => 'Nama proses tersebut sudah terdaftar.',
            'process_code.required' => 'Kode proses (1 huruf) wajib diisi.',
            'process_code.size'     => 'Kode proses wajib tepat 1 huruf kapital.',
            'process_code.regex'    => 'Kode proses wajib berupa 1 huruf kapital (A–Z).',
            'process_code.unique'   => 'Kode proses tersebut sudah digunakan oleh proses lain.',
        ]);

        // Kunci kode huruf Lot jika proses sudah memiliki riwayat Lot Tracer agar konsisten
        $oldCode = strtoupper(trim((string) $process->process_code));
        if ($request->process_code !== $oldCode && LotTracer::where('process_id', $process->id)->exists()) {
            return back()->withInput()->with('error', 'Kode proses tidak dapat diubah karena sudah digunakan pada riwayat Lot Tracer.');
        }

        try {
            $process->update([
                'process_name' => $request->process_name,
                'process_code' => $request->process_code,
            ]);
        } catch (\Throwable $e) {
            Log::error('Gagal memperbarui proses manufaktur.', [
                'user_id'    => Auth::id(),
                'process_id' => $process->id,
                'error'      => $e->getMessage(),
            ]);

            return back()->withInput()->with('error', 'Terjadi kesalahan sistem saat memperbarui proses manufaktur. Silakan coba lagi.');
        }

        return redirect()->route('processes.index')->with('success', 'Data proses berhasil diperbarui.');
    }

    public function destroy(Process $process)
    {
        // Sertakan BOM arsip (withTrashed) karena FK boms.process_id memakai onDelete('restrict')
        $isUsed = Bom::withTrashed()->where('process_id', $process->id)->exists()
            || LotTracer::where('process_id', $process->id)->exists();

        if ($isUsed) {
            return back()->with('error', 'Proses tidak dapat dihapus karena sudah digunakan pada BOM (aktif/arsip) atau Lot Tracer.');
        }

        try {
            $process->delete();
        } catch (\Throwable $e) {
            Log::error('Gagal menghapus proses manufaktur.', [
                'user_id'    => Auth::id(),
                'process_id' => $process->id,
                'error'      => $e->getMessage(),
            ]);

            return back()->with('error', 'Terjadi kesalahan sistem saat menghapus proses manufaktur. Silakan coba lagi.');
        }

        return redirect()->route('processes.index')->with('success', 'Proses berhasil dihapus.');
    }
}