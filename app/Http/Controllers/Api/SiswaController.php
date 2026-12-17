<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSiswaRequest;
use App\Http\Requests\UpdateSiswaRequest;
use App\Models\ActivityLog;
use App\Models\Kelas;
use App\Models\Pengaturan;
use App\Models\Siswa;
use App\Services\GoogleSheetSyncService;
use App\Services\SppBillingService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SiswaController extends Controller
{
    /**
     * Cek apakah NISN sudah terdaftar (validasi realtime frontend)
     */
    public function checkNisn(Request $request): JsonResponse
    {
        $nisn = trim((string) $request->input('nisn', ''));
        $exceptId = $request->input('except_id') ? (int) $request->input('except_id') : null;

        if ($nisn === '') {
            return response()->json([
                'exists' => false,
                'message' => '',
            ]);
        }

        $query = Siswa::where('nisn', $nisn);
        if ($exceptId) {
            $query->where('id', '!=', $exceptId);
        }

        $siswa = $query->first(['id', 'nama_lengkap', 'nisn']);

        return response()->json([
            'exists' => ! is_null($siswa),
            'nama_santri' => $siswa?->nama_lengkap,
            'message' => $siswa ? "NIS sudah terdaftar atas nama {$siswa->nama_lengkap}." : '',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = Siswa::with('kelas');
        $user = $request->user();

        // Guru hanya dapat melihat santri di kelas binaannya
        if ($user && $user->role === 'guru' && $user->id_kelas) {
            $query->where('id_kelas', $user->id_kelas);
        } elseif ($request->filled('id_kelas')) {
            $query->where('id_kelas', $request->input('id_kelas'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('nama_lengkap', 'like', "%{$search}%")
                    ->orWhere('nisn', 'like', "%{$search}%")
                    ->orWhere('nama_ortu', 'like', "%{$search}%")
                    ->orWhereHas('kelas', function ($qk) use ($search) {
                        $qk->where('nama_kelas', 'like', "%{$search}%");
                    });
            });
        }

        $siswa = $query->orderBy('id_kelas')->orderBy('nama_lengkap')->get();

        return response()->json([
            'success' => true,
            'data' => $siswa,
        ]);
    }

    public function store(StoreSiswaRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $siswa = Siswa::create($validated);

        try {
            app(SppBillingService::class)->sinkronkanTagihanUntukSantri($siswa);
        } catch (\Throwable $e) {
            Log::warning('Isolasi kegagalan sinkron SPP (store siswa): '.$e->getMessage());
        }

        ActivityLog::record(
            modul: 'santri',
            aksi: 'tambah',
            deskripsi: "Menambahkan santri baru: {$siswa->nama_lengkap} (NISN: {$siswa->nisn})",
            properties: [
                'id_siswa' => $siswa->id,
                'nisn' => $siswa->nisn,
                'nama_lengkap' => $siswa->nama_lengkap,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Data santri berhasil ditambahkan',
            'data' => $siswa->load('kelas'),
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $query = Siswa::with(['kelas', 'absensi' => function ($q) {
            $q->orderBy('tanggal', 'desc')->limit(30);
        }]);

        if ($user && $user->role === 'guru' && $user->id_kelas) {
            $query->where('id_kelas', $user->id_kelas);
        }

        $siswa = $query->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $siswa,
        ]);
    }

    public function update(UpdateSiswaRequest $request, int $id): JsonResponse
    {
        $siswa = Siswa::findOrFail($id);
        $validated = $request->validated();

        $siswa->update($validated);

        try {
            app(SppBillingService::class)->sinkronkanTagihanUntukSantri($siswa->fresh());
        } catch (\Throwable $e) {
            Log::warning('Isolasi kegagalan sinkron SPP (update siswa): '.$e->getMessage());
        }

        ActivityLog::record(
            modul: 'santri',
            aksi: 'ubah',
            deskripsi: "Memperbarui data santri: {$siswa->nama_lengkap} (NISN: {$siswa->nisn})",
            properties: [
                'id_siswa' => $siswa->id,
                'nisn' => $siswa->nisn,
                'nama_lengkap' => $siswa->nama_lengkap,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Data santri berhasil diperbarui',
            'data' => $siswa->fresh()->load('kelas'),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $siswa = Siswa::findOrFail($id);
        $namaSantri = $siswa->nama_lengkap;
        $nisnSantri = $siswa->nisn;
        $siswa->delete();

        ActivityLog::record(
            modul: 'santri',
            aksi: 'hapus',
            deskripsi: "Menghapus data santri: {$namaSantri} (NISN: {$nisnSantri})",
            properties: [
                'id_siswa' => $id,
                'nisn' => $nisnSantri,
                'nama_lengkap' => $namaSantri,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Data santri berhasil dihapus',
        ]);
    }

    /**
     * Import massal data santri dari array data (Excel/CSV)
     */
    public function importBulk(Request $request): JsonResponse
    {
        $request->validate([
            'items' => 'required|array|min:1',
            'items.*.nisn' => 'required|string',
            'items.*.nama_lengkap' => 'required|string',
            'items.*.kelas' => 'required|string',
            'items.*.tanggal_masuk' => 'nullable|date',
        ]);

        $imported = 0;
        $errors = [];
        $importedModels = [];

        DB::transaction(function () use ($request, &$imported, &$errors, &$importedModels) {
            $kelases = Kelas::all()->keyBy(function ($k) {
                return strtoupper(trim($k->nama_kelas));
            });

            $items = $request->input('items');

            foreach ($items as $idx => $item) {
                $rawKelas = strtoupper(trim($item['kelas'] ?? ''));
                $kelas = $kelases[$rawKelas] ?? null;

                if (! $kelas) {
                    $errors[] = "Baris #{$idx}: Jilid '{$item['kelas']}' tidak ditemukan.";

                    continue;
                }

                $nisn = trim((string) $item['nisn']);
                $jk = strtoupper(trim($item['jenis_kelamin'] ?? 'L')) === 'P' ? 'P' : 'L';
                $rawTanggalMasuk = trim((string) ($item['tanggal_masuk'] ?? ''));

                $attributes = [
                    'nama_lengkap' => trim($item['nama_lengkap']),
                    'jenis_kelamin' => $jk,
                    'id_kelas' => $kelas->id,
                    'no_hp_ortu' => $item['no_hp_ortu'] ?? null,
                    'nama_ortu' => $item['nama_ortu'] ?? null,
                    'alamat' => $item['alamat'] ?? null,
                    'status' => 'aktif',
                ];

                if ($rawTanggalMasuk !== '') {
                    $attributes['tanggal_masuk'] = Carbon::parse($rawTanggalMasuk)->format('Y-m-d');
                }

                $importedModels[] = Siswa::updateOrCreate(
                    ['nisn' => $nisn],
                    $attributes
                );

                $imported++;
            }
        });

        foreach ($importedModels as $importedStudent) {
            try {
                app(SppBillingService::class)->sinkronkanTagihanUntukSantri($importedStudent);
            } catch (\Throwable $e) {
                Log::warning('Isolasi kegagalan sinkron SPP (import siswa): '.$e->getMessage());
            }
        }

        if ($imported > 0) {
            ActivityLog::record(
                modul: 'santri',
                aksi: 'tambah',
                deskripsi: "Impor massal data santri: {$imported} santri berhasil diimpor",
                properties: ['imported_count' => $imported]
            );
        }

        return response()->json([
            'success' => true,
            'message' => "Berhasil mengimpor {$imported} data santri.",
            'errors' => $errors,
        ]);
    }

    /**
     * Dapatkan URL spreadsheet yang tersimpan
     */
    public function getSpreadsheetInfo(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'spreadsheet_url' => Pengaturan::getValue('spreadsheet_santri_url', ''),
                'auto_create_kelas' => Pengaturan::getValue('spreadsheet_auto_create_kelas', '1') === '1',
            ],
        ]);
    }

    /**
     * Sinkronisasi data santri langsung dari Google Sheets
     */
    public function syncSpreadsheet(Request $request, GoogleSheetSyncService $syncService): JsonResponse
    {
        $validated = $request->validate([
            'spreadsheet_url' => 'required|url',
            'auto_create_kelas' => 'nullable|boolean',
            'save_as_default' => 'nullable|boolean',
        ]);

        $url = $validated['spreadsheet_url'];
        $autoCreateKelas = $request->boolean('auto_create_kelas', true);
        $saveAsDefault = $request->boolean('save_as_default', true);

        if ($saveAsDefault) {
            Pengaturan::setValue('spreadsheet_santri_url', $url);
            Pengaturan::setValue('spreadsheet_auto_create_kelas', $autoCreateKelas ? '1' : '0');
        }

        try {
            $rows = $syncService->fetchAndParse($url);
            $result = $syncService->syncData($rows, $autoCreateKelas);

            $msg = "Sinkronisasi selesai! {$result['created']} data baru ditambahkan, {$result['updated']} diperbarui.";
            if ($result['failed'] > 0) {
                $msg .= " ({$result['failed']} baris perlu diperiksa).";
            }

            ActivityLog::record(
                modul: 'santri',
                aksi: 'ubah',
                deskripsi: "Sinkronisasi data santri dari Google Spreadsheet ({$result['created']} baru, {$result['updated']} diperbarui)",
                properties: $result
            );

            return response()->json([
                'success' => true,
                'message' => $msg,
                'data' => $result,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
