<?php

namespace App\Services;

use App\Models\PembayaranSpp;
use App\Models\Pengaturan;
use App\Models\Siswa;
use App\Models\TagihanSpp;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SppBillingService
{
    private static bool $schemaChecked = false;

    /**
     * Nama-nama bulan dalam bahasa Indonesia
     */
    public const NAMA_BULAN = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

    /**
     * Awal semester ajaran berjalan (Juli 2026)
     */
    public const SEMESTER_START_BULAN = 7;

    public const SEMESTER_START_TAHUN = 2026;

    /**
     * Tarif SPP historis untuk periode Juni 2026 ke bawah (Rp 10.000)
     */
    public const TARIF_SPP_HISTORIS = 10000.0;

    /**
     * Tarif SPP standar mulai Juli 2026 ke atas (Rp 15.000)
     */
    public const TARIF_SPP_DEFAULT = 15000.0;

    /**
     * Menentukan tarif SPP berdasarkan bulan dan tahun kalender tagihan.
     * - Periode <= Juni 2026 (termasuk 2025 ke bawah): Rp 10.000
     * - Periode >= Juli 2026: Tarif kelas atau default Rp 15.000
     */
    public static function getTarifSppBulan(int $bulan, int $tahun, ?float $nominalKelas = null): float
    {
        if ($tahun < 2026 || ($tahun === 2026 && $bulan <= 6)) {
            return self::TARIF_SPP_HISTORIS;
        }

        return ($nominalKelas !== null && $nominalKelas > 0) ? (float) $nominalKelas : self::TARIF_SPP_DEFAULT;
    }

    /**
     * Mendapatkan awal semester ajaran aktif
     *
     * @return array{0: int, 1: int}
     */
    public static function getSemesterStart(): array
    {
        $startBulan = (int) Pengaturan::getValue('spp_semester_start_bulan', self::SEMESTER_START_BULAN);
        $startTahun = (int) Pengaturan::getValue('spp_semester_start_tahun', self::SEMESTER_START_TAHUN);

        return [$startBulan, $startTahun];
    }

    /**
     * Mengecek apakah periode tagihan (bulan, tahun) mendahului bulan masuk santri.
     */
    public static function isPeriodeSebelumMasuk(?Siswa $siswa, int $bulan, int $tahun): bool
    {
        if ($siswa === null || $siswa->tanggal_masuk === null) {
            return false;
        }

        $masuk = Carbon::parse($siswa->tanggal_masuk);
        $periodeYm = ($tahun * 100) + $bulan;
        $masukYm = ((int) $masuk->year * 100) + (int) $masuk->month;

        return $periodeYm < $masukYm;
    }

    /**
     * Mendapatkan periode awal perhitungan tunggakan efektif untuk seorang santri
     * (maksimum antara awal semester berjalan dengan bulan mulai masuk santri).
     *
     * @return array{0: int, 1: int}
     */
    public static function getEffectiveArrearsStart(?Siswa $siswa): array
    {
        [$semBulan, $semTahun] = self::getSemesterStart();

        if ($siswa === null || $siswa->tanggal_masuk === null) {
            return [$semBulan, $semTahun];
        }

        $masuk = Carbon::parse($siswa->tanggal_masuk);
        $masukBulan = (int) $masuk->month;
        $masukTahun = (int) $masuk->year;

        if ((($masukTahun * 100) + $masukBulan) > (($semTahun * 100) + $semBulan)) {
            return [$masukBulan, $masukTahun];
        }

        return [$semBulan, $semTahun];
    }

    /**
     * Menyelaraskan tagihan SPP seorang santri sesuai tanggal_masuk:
     * - Menghapus permanen tagihan unpaid tanpa riwayat pembayaran sebelum bulan masuk
     * - Membuat tagihan aktif yang belum ada mulai bulan efektif masuk s/d periode terakhir yang sudah terbit
     *
     * @return array{deleted: int, created: int}
     */
    public function sinkronkanTagihanUntukSantri(Siswa $siswa): array
    {
        self::ensureSppSchemaExists();

        $deletedCount = 0;
        $createdCount = 0;

        if ($siswa->tanggal_masuk !== null) {
            $masuk = Carbon::parse($siswa->tanggal_masuk);
            $masukBulan = (int) $masuk->month;
            $masukTahun = (int) $masuk->year;

            $preEntryBills = TagihanSpp::where('id_siswa', $siswa->id)
                ->where('status', 'belum_lunas')
                ->doesntHave('pembayaran')
                ->where(function ($q) use ($masukBulan, $masukTahun) {
                    $q->where('tahun', '<', $masukTahun)
                        ->orWhere(function ($sq) use ($masukBulan, $masukTahun) {
                            $sq->where('tahun', $masukTahun)
                                ->where('bulan', '<', $masukBulan);
                        });
                })
                ->get();

            foreach ($preEntryBills as $bill) {
                $bill->forceDelete();
                $deletedCount++;
            }
        }

        if ($siswa->status === 'aktif' && TagihanSpp::exists()) {
            $latest = TagihanSpp::orderByDesc('tahun')
                ->orderByDesc('bulan')
                ->first(['bulan', 'tahun']);

            [$startBulan, $startTahun] = self::getEffectiveArrearsStart($siswa);

            if ($latest !== null && ((($latest->tahun * 100) + (int) $latest->bulan) >= (($startTahun * 100) + $startBulan))) {
                $siswa->loadMissing('kelas');
                $tahunAjaran = Pengaturan::getValue('tahun_ajaran_aktif', '2026/2027');
                $nominalKelas = (float) ($siswa->kelas?->nominal_spp ?: 0);

                $existingKeys = [];
                $existingRecords = TagihanSpp::withTrashed()
                    ->where('id_siswa', $siswa->id)
                    ->get(['bulan', 'tahun']);
                foreach ($existingRecords as $rec) {
                    $existingKeys["{$rec->bulan}_{$rec->tahun}"] = true;
                }

                $currBulan = $startBulan;
                $currTahun = $startTahun;
                $endYm = ((int) $latest->tahun * 100) + (int) $latest->bulan;
                $now = Carbon::now('Asia/Jakarta')->format('Y-m-d H:i:s');
                $toInsert = [];

                while ((($currTahun * 100) + $currBulan) <= $endYm) {
                    $key = "{$currBulan}_{$currTahun}";
                    if (! isset($existingKeys[$key])) {
                        $toInsert[] = [
                            'id_siswa' => $siswa->id,
                            'bulan' => $currBulan,
                            'tahun' => $currTahun,
                            'tahun_ajaran' => $tahunAjaran,
                            'nominal_tagihan' => self::getTarifSppBulan($currBulan, $currTahun, $nominalKelas),
                            'status' => 'belum_lunas',
                            'jatuh_tempo' => Carbon::createFromDate($currTahun, $currBulan, 10)->format('Y-m-d'),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                        $createdCount++;
                    }

                    if ($currBulan === 12) {
                        $currBulan = 1;
                        $currTahun++;
                    } else {
                        $currBulan++;
                    }
                }

                if (! empty($toInsert)) {
                    foreach (array_chunk($toInsert, 200) as $chunk) {
                        TagihanSpp::insert($chunk);
                    }
                }
            }
        }

        return [
            'deleted' => $deletedCount,
            'created' => $createdCount,
        ];
    }

    /**
     * Memastikan kolom nominal_spp, tabel tagihan_spp, dan pembayaran_spp tersedia di database
     * (self-healing untuk remote cloud database jika migrasi belum sempat dijalankan).
     */
    public static function ensureSppSchemaExists(): void
    {
        if (self::$schemaChecked) {
            return;
        }
        self::$schemaChecked = true;

        try {
            if (Schema::hasTable('siswa') && ! Schema::hasColumn('siswa', 'tanggal_masuk')) {
                try {
                    Schema::table('siswa', function (Blueprint $table) {
                        $table->date('tanggal_masuk')->nullable()->after('status');
                    });
                } catch (\Throwable) {
                }
            }

            if (Schema::hasTable('kelas') && ! Schema::hasColumn('kelas', 'nominal_spp')) {
                Schema::table('kelas', function (Blueprint $table) {
                    $table->decimal('nominal_spp', 12, 2)->default(15000)->after('nama_kelas');
                });
            }

            if (! Schema::hasTable('tagihan_spp')) {
                Schema::create('tagihan_spp', function (Blueprint $table) {
                    $table->id();
                    $table->foreignId('id_siswa')->constrained('siswa')->cascadeOnDelete();
                    $table->tinyInteger('bulan')->comment('1 = Januari s/d 12 = Desember');
                    $table->year('tahun');
                    $table->string('tahun_ajaran', 20)->default('2026/2027');
                    $table->decimal('nominal_tagihan', 12, 2);
                    $table->enum('status', ['belum_lunas', 'lunas', 'kurang_bayar'])->default('belum_lunas');
                    $table->date('jatuh_tempo')->nullable();
                    $table->timestamps();
                    $table->softDeletes();

                    $table->unique(['id_siswa', 'bulan', 'tahun'], 'uniq_tagihan_siswa_periode');
                });
            }

            if (! Schema::hasTable('pembayaran_spp')) {
                Schema::create('pembayaran_spp', function (Blueprint $table) {
                    $table->id();
                    $table->foreignId('id_tagihan')->constrained('tagihan_spp')->cascadeOnDelete();
                    $table->foreignId('id_siswa')->constrained('siswa')->cascadeOnDelete();
                    $table->string('nomor_kuitansi', 50)->unique();
                    $table->dateTime('tanggal_bayar');
                    $table->decimal('jumlah_bayar', 12, 2);
                    $table->enum('metode_pembayaran', ['Tunai', 'Transfer'])->default('Tunai');
                    $table->foreignId('id_petugas')->nullable()->constrained('users')->nullOnDelete();
                    $table->enum('status_transaksi', ['valid', 'dibatalkan'])->default('valid');
                    $table->text('alasan_pembatalan')->nullable();
                    $table->string('dibatalkan_oleh', 100)->nullable();
                    $table->text('catatan')->nullable();
                    $table->string('cloudinary_public_id', 191)->nullable();
                    $table->text('cloudinary_url')->nullable();
                    $table->string('invoice_token', 64)->nullable()->unique();
                    $table->string('upload_status', 20)->default('pending');
                    $table->timestamps();
                });
            } else {
                if (! Schema::hasColumn('pembayaran_spp', 'cloudinary_public_id')) {
                    try {
                        Schema::table('pembayaran_spp', function (Blueprint $table) {
                            $table->string('cloudinary_public_id', 191)->nullable();
                        });
                    } catch (\Throwable) {
                    }
                }
                if (! Schema::hasColumn('pembayaran_spp', 'cloudinary_url')) {
                    try {
                        Schema::table('pembayaran_spp', function (Blueprint $table) {
                            $table->text('cloudinary_url')->nullable();
                        });
                    } catch (\Throwable) {
                    }
                }
                if (! Schema::hasColumn('pembayaran_spp', 'invoice_token')) {
                    try {
                        Schema::table('pembayaran_spp', function (Blueprint $table) {
                            $table->string('invoice_token', 64)->nullable()->index('idx_pembayaran_spp_invoice_token');
                        });
                    } catch (\Throwable) {
                    }
                }
                if (! Schema::hasColumn('pembayaran_spp', 'upload_status')) {
                    try {
                        Schema::table('pembayaran_spp', function (Blueprint $table) {
                            $table->string('upload_status', 20)->default('pending');
                        });
                    } catch (\Throwable) {
                    }
                }
            }
        } catch (\Throwable) {
            // Abaikan jika gagal DDL
        }
    }

    /**
     * Membuat tagihan SPP bulanan otomatis untuk seluruh santri aktif
     *
     * @return array{created: int, skipped: int, total_santri: int}
     */
    public function generateTagihanBulanan(int $bulan, int $tahun): array
    {
        self::ensureSppSchemaExists();

        $tahunAjaran = Pengaturan::getValue('tahun_ajaran_aktif', '2026/2027');
        $santriList = Siswa::with('kelas')->where('status', 'aktif')->get();

        $created = 0;
        $skipped = 0;

        foreach ($santriList as $santri) {
            if (self::isPeriodeSebelumMasuk($santri, $bulan, $tahun)) {
                $skipped++;

                continue;
            }

            $nominal = self::getTarifSppBulan($bulan, $tahun, (float) ($santri->kelas?->nominal_spp ?: 0));

            $exists = TagihanSpp::where('id_siswa', $santri->id)
                ->where('bulan', $bulan)
                ->where('tahun', $tahun)
                ->exists();

            if (! $exists) {
                TagihanSpp::create([
                    'id_siswa' => $santri->id,
                    'bulan' => $bulan,
                    'tahun' => $tahun,
                    'tahun_ajaran' => $tahunAjaran,
                    'nominal_tagihan' => $nominal,
                    'status' => 'belum_lunas',
                    'jatuh_tempo' => Carbon::createFromDate($tahun, $bulan, 10)->format('Y-m-d'),
                ]);
                $created++;
            } else {
                $skipped++;
            }
        }

        return [
            'created' => $created,
            'skipped' => $skipped,
            'total_santri' => $santriList->count(),
        ];
    }

    /**
     * Memastikan tagihan santri tersedia saat akan bertransaksi
     */
    public function ensureTagihan(int $idSiswa, int $bulan, int $tahun): TagihanSpp
    {
        self::ensureSppSchemaExists();

        $tagihan = TagihanSpp::where('id_siswa', $idSiswa)
            ->where('bulan', $bulan)
            ->where('tahun', $tahun)
            ->first();

        $isHistoris = ($tahun < 2026) || ($tahun === 2026 && $bulan <= 6);

        if (! $tagihan) {
            $siswa = Siswa::with('kelas')->findOrFail($idSiswa);
            $nominal = self::getTarifSppBulan($bulan, $tahun, (float) ($siswa->kelas?->nominal_spp ?: 0));
            $tahunAjaran = $isHistoris
                ? ($bulan >= 7 ? "{$tahun}/".($tahun + 1) : ($tahun - 1)."/{$tahun}")
                : Pengaturan::getValue('tahun_ajaran_aktif', '2026/2027');

            $tagihan = TagihanSpp::create([
                'id_siswa' => $idSiswa,
                'bulan' => $bulan,
                'tahun' => $tahun,
                'tahun_ajaran' => $tahunAjaran,
                'nominal_tagihan' => $nominal,
                'status' => 'belum_lunas',
                'jatuh_tempo' => Carbon::createFromDate($tahun, $bulan, 10)->format('Y-m-d'),
            ]);
        } elseif ($isHistoris && (float) $tagihan->nominal_tagihan !== self::TARIF_SPP_HISTORIS && $tagihan->status !== 'lunas') {
            $tagihan->update(['nominal_tagihan' => self::TARIF_SPP_HISTORIS]);
        }

        return $tagihan;
    }

    /**
     * Menghitung total tunggakan dan rincian bulan belum lunas seorang santri
     * dibatasi sampai bulan dan tahun cut-off (default: bulan sekarang)
     */
    public function hitungTunggakanSantri(int $idSiswa, ?int $cutOffBulan = null, ?int $cutOffTahun = null): array
    {
        self::ensureSppSchemaExists();

        $cutOffBulan = $cutOffBulan ?: (int) Carbon::now('Asia/Jakarta')->month;
        $cutOffTahun = $cutOffTahun ?: (int) Carbon::now('Asia/Jakarta')->year;

        // Pastikan tagihan sampai periode cut-off yang diminta tersedia di database
        $cutOffExists = TagihanSpp::where('tahun', $cutOffTahun)
            ->where('bulan', $cutOffBulan)
            ->exists();

        if (! $cutOffExists) {
            $toTahun = max(2027, $cutOffTahun);
            $toBulan = ($toTahun === 2027) ? max(6, $cutOffBulan) : $cutOffBulan;
            $this->sinkronkanTagihanSemester(7, 2026, $toBulan, $toTahun);
        }

        $siswa = Siswa::find($idSiswa);
        [$startBulan, $startTahun] = self::getEffectiveArrearsStart($siswa);

        $tagihanUnpaid = TagihanSpp::with(['pembayaran' => function ($q) {
            $q->where('status_transaksi', 'valid');
        }])
            ->where('id_siswa', $idSiswa)
            ->whereIn('status', ['belum_lunas', 'kurang_bayar'])
            ->where(function ($q) use ($startBulan, $startTahun, $cutOffBulan, $cutOffTahun) {
                // Batas awal: mulai awal semester (Juli 2026)
                $q->where(function ($sq) use ($startBulan, $startTahun) {
                    $sq->where('tahun', '>', $startTahun)
                        ->orWhere(function ($sq2) use ($startBulan, $startTahun) {
                            $sq2->where('tahun', $startTahun)
                                ->where('bulan', '>=', $startBulan);
                        });
                });

                // Batas akhir: s/d cut-off bulan & tahun
                $q->where(function ($sq) use ($cutOffBulan, $cutOffTahun) {
                    $sq->where('tahun', '<', $cutOffTahun)
                        ->orWhere(function ($sq2) use ($cutOffBulan, $cutOffTahun) {
                            $sq2->where('tahun', $cutOffTahun)
                                ->where('bulan', '<=', $cutOffBulan);
                        });
                });
            })
            ->orderBy('tahun', 'asc')
            ->orderBy('bulan', 'asc')
            ->get();

        $totalNominal = 0;
        $daftarBulan = [];

        foreach ($tagihanUnpaid as $t) {
            // Hitung sisa bayar (nominal_tagihan - sum valid pembayaran)
            $totalBayarValid = (float) $t->pembayaran->sum('jumlah_bayar');

            $sisa = max(0, $t->nominal_tagihan - $totalBayarValid);
            $totalNominal += $sisa;

            $namaBulan = self::NAMA_BULAN[$t->bulan] ?? "Bulan {$t->bulan}";
            $daftarBulan[] = [
                'id_tagihan' => $t->id,
                'bulan' => $t->bulan,
                'tahun' => $t->tahun,
                'label' => "{$namaBulan} {$t->tahun}",
                'nominal_tagihan' => (float) $t->nominal_tagihan,
                'sudah_dibayar' => (float) $totalBayarValid,
                'sisa' => (float) $sisa,
            ];
        }

        return [
            'total_tunggakan' => (float) $totalNominal,
            'total_bulan' => count($daftarBulan),
            'daftar_tunggakan' => $daftarBulan,
        ];
    }

    /**
     * Menghasilkan nomor kuitansi unik berikutnya (format: KW-YYYYMM-XXXXX)
     */
    public function generateNomorKuitansi(): string
    {
        $prefix = 'KW-'.date('Ym').'-';
        $lastPayment = PembayaranSpp::where('nomor_kuitansi', 'like', $prefix.'%')
            ->lockForUpdate()
            ->orderBy('id', 'desc')
            ->first();

        $nextNumber = 1;
        if ($lastPayment) {
            $rest = substr((string) $lastPayment->nomor_kuitansi, strlen($prefix));
            $parts = explode('-', $rest);
            $lastNumber = (int) $parts[0];
            $nextNumber = $lastNumber + 1;
        }

        do {
            $candidate = $prefix.str_pad((string) $nextNumber, 5, '0', STR_PAD_LEFT);
            $exists = PembayaranSpp::where('nomor_kuitansi', 'like', $candidate.'%')->exists();
            if ($exists) {
                $nextNumber++;
            }
        } while ($exists);

        return $candidate;
    }

    /**
     * Memproses transaksi pembayaran SPP dengan transaksi database aman
     */
    public function prosesPembayaran(array $data, int $idPetugas): array
    {
        self::ensureSppSchemaExists();

        return DB::transaction(function () use ($data, $idPetugas) {
            $idTagihan = $data['id_tagihan'];
            $tagihan = TagihanSpp::with('siswa.kelas')->findOrFail($idTagihan);

            $jumlahBayar = (float) $data['jumlah_bayar'];
            $metode = $data['metode_pembayaran'] ?? 'Tunai';
            $catatan = $data['catatan'] ?? null;

            // Generate nomor kuitansi unik: KW-YYYYMM-XXXXX
            $noKuitansi = $this->generateNomorKuitansi();

            // Simpan data pembayaran
            $pembayaran = PembayaranSpp::create([
                'id_tagihan' => $tagihan->id,
                'id_siswa' => $tagihan->id_siswa,
                'nomor_kuitansi' => $noKuitansi,
                'tanggal_bayar' => Carbon::now('Asia/Jakarta'),
                'jumlah_bayar' => $jumlahBayar,
                'metode_pembayaran' => $metode,
                'id_petugas' => $idPetugas,
                'status_transaksi' => 'valid',
                'catatan' => $catatan,
            ]);

            // Hitung ulang akumulasi pembayaran valid untuk tagihan ini
            $totalBayarValid = PembayaranSpp::where('id_tagihan', $tagihan->id)
                ->where('status_transaksi', 'valid')
                ->sum('jumlah_bayar');

            if ($totalBayarValid >= $tagihan->nominal_tagihan) {
                $tagihan->update(['status' => 'lunas']);
            } else {
                $tagihan->update(['status' => 'kurang_bayar']);
            }

            $namaBulan = self::NAMA_BULAN[$tagihan->bulan] ?? "Bulan {$tagihan->bulan}";
            $periodeStr = "{$namaBulan} {$tagihan->tahun}";

            return [
                'success' => true,
                'message' => "Pembayaran berhasil disimpan. Kuitansi: {$noKuitansi}",
                'kuitansi' => [
                    'id_pembayaran' => $pembayaran->id,
                    'nomor_kuitansi' => $noKuitansi,
                    'invoice_token' => $pembayaran->invoice_token,
                    'invoice_url' => $pembayaran->secure_invoice_url,
                    'cloudinary_url' => $pembayaran->cloudinary_url,
                    'tanggal_bayar' => $pembayaran->tanggal_bayar->format('d/m/Y H:i'),
                    'nama_santri' => $tagihan->siswa->nama_lengkap,
                    'nisn' => $tagihan->siswa->nisn,
                    'no_hp_ortu' => $tagihan->siswa->no_hp_ortu,
                    'kelas' => $tagihan->siswa->kelas?->nama_kelas,
                    'bulan' => $tagihan->bulan,
                    'tahun' => $tagihan->tahun,
                    'nama_bulan' => $namaBulan,
                    'periode' => $periodeStr,
                    'daftar_bulan_str' => $periodeStr,
                    'bulan_tagihan' => $periodeStr,
                    'pembayaran_untuk' => "SPP {$periodeStr}",
                    'jumlah_bayar' => $jumlahBayar,
                    'metode' => $metode,
                    'status_tagihan' => $tagihan->fresh()->status,
                    'catatan' => $catatan,
                    'nama_bendahara' => User::getNamaBendahara(),
                ],
            ];
        });
    }

    /**
     * Memproses pembayaran multi-bulan untuk satu santri sekaligus
     *
     * @param  array<int>  $tagihanIds
     */
    public function bayarMultiBulan(int $idSiswa, array $tagihanIds, string $metode, ?string $catatan, int $idPetugas): array
    {
        self::ensureSppSchemaExists();

        return DB::transaction(function () use ($idSiswa, $tagihanIds, $metode, $catatan, $idPetugas) {
            $siswa = Siswa::with('kelas')->findOrFail($idSiswa);

            // Ambil tagihan yang dipilih dengan eager loading pembayaran
            $tagihanList = TagihanSpp::with('pembayaran')
                ->whereIn('id', $tagihanIds)
                ->orderBy('tahun', 'asc')
                ->orderBy('bulan', 'asc')
                ->get();

            if ($tagihanList->isEmpty()) {
                return [
                    'success' => false,
                    'message' => 'Tidak ada tagihan yang dipilih.',
                ];
            }

            // Validasi kepemilikan tagihan & status
            foreach ($tagihanList as $t) {
                if ($t->id_siswa !== $idSiswa) {
                    return [
                        'success' => false,
                        'message' => "Tagihan #{$t->id} bukan milik santri {$siswa->nama_lengkap}.",
                    ];
                }

                if ($t->status === 'lunas') {
                    $namaBln = self::NAMA_BULAN[$t->bulan] ?? "Bulan {$t->bulan}";

                    return [
                        'success' => false,
                        'message' => "Tagihan {$namaBln} {$t->tahun} sudah lunas sebelumnya.",
                    ];
                }
            }

            // Generate nomor kuitansi unik bersamaan
            $baseKuitansi = $this->generateNomorKuitansi();

            $now = Carbon::now('Asia/Jakarta');
            $totalBayar = 0;
            $daftarBulan = [];
            $createdPembayaranList = [];
            $isMulti = count($tagihanList) > 1;
            $idx = 1;

            foreach ($tagihanList as $tagihan) {
                $totalBayarValid = (float) $tagihan->pembayaran->where('status_transaksi', 'valid')->sum('jumlah_bayar');
                $sisaKewajiban = max(0, (float) $tagihan->nominal_tagihan - $totalBayarValid);

                if ($sisaKewajiban <= 0) {
                    $tagihan->update(['status' => 'lunas']);

                    continue;
                }

                $itemKuitansi = $isMulti ? "{$baseKuitansi}-{$idx}" : $baseKuitansi;
                $idx++;

                $pembayaranItem = PembayaranSpp::create([
                    'id_tagihan' => $tagihan->id,
                    'id_siswa' => $idSiswa,
                    'nomor_kuitansi' => $itemKuitansi,
                    'tanggal_bayar' => $now,
                    'jumlah_bayar' => $sisaKewajiban,
                    'metode_pembayaran' => $metode,
                    'id_petugas' => $idPetugas,
                    'status_transaksi' => 'valid',
                    'catatan' => $catatan ?: "Pelunasan Multi-Bulan ({$tagihan->bulan}/{$tagihan->tahun})",
                ]);
                $createdPembayaranList[] = $pembayaranItem;

                $tagihan->update(['status' => 'lunas']);

                $namaBulan = self::NAMA_BULAN[$tagihan->bulan] ?? "Bulan {$tagihan->bulan}";
                $daftarBulan[] = [
                    'id_tagihan' => $tagihan->id,
                    'bulan' => $tagihan->bulan,
                    'tahun' => $tagihan->tahun,
                    'label' => "{$namaBulan} {$tagihan->tahun}",
                    'nominal' => $sisaKewajiban,
                    'nomor_kuitansi' => $itemKuitansi,
                ];

                $totalBayar += $sisaKewajiban;
            }

            $bulanLabels = array_column($daftarBulan, 'label');
            $bulanStr = implode(', ', $bulanLabels);
            $firstPembayaran = $createdPembayaranList[0] ?? null;

            return [
                'success' => true,
                'message' => "Pembayaran {$bulanStr} berhasil disimpan. Kuitansi: {$baseKuitansi}",
                'kuitansi' => [
                    'id_pembayaran' => $firstPembayaran?->id,
                    'nomor_kuitansi' => $baseKuitansi,
                    'invoice_token' => $firstPembayaran?->invoice_token,
                    'invoice_url' => $firstPembayaran?->secure_invoice_url,
                    'cloudinary_url' => $firstPembayaran?->cloudinary_url,
                    'pembayaran_ids' => array_map(fn ($p) => $p->id, $createdPembayaranList),
                    'tanggal_bayar' => $now->format('d/m/Y H:i'),
                    'nama_santri' => $siswa->nama_lengkap,
                    'nisn' => $siswa->nisn,
                    'no_hp_ortu' => $siswa->no_hp_ortu,
                    'kelas' => $siswa->kelas?->nama_kelas ?: '-',
                    'total_bulan' => count($daftarBulan),
                    'daftar_bulan' => $daftarBulan,
                    'daftar_bulan_str' => $bulanStr,
                    'periode' => $bulanStr,
                    'bulan_tagihan' => $bulanStr,
                    'pembayaran_untuk' => "SPP {$bulanStr}",
                    'total_bayar' => $totalBayar,
                    'jumlah_bayar' => $totalBayar,
                    'metode' => $metode,
                    'catatan' => $catatan,
                    'nama_bendahara' => User::getNamaBendahara(),
                ],
            ];
        });
    }

    /**
     * Memproses pembayaran SPP cerdas dengan alokasi otomatis untuk multi-bulan berturut-turut
     */
    public function bayarCerdasMultiBulan(
        int $idSiswa,
        int $startBulan,
        int $startTahun,
        float $totalUangBayar,
        string $metode,
        ?string $catatan,
        int $idPetugas
    ): array {
        self::ensureSppSchemaExists();

        return DB::transaction(function () use ($idSiswa, $startBulan, $startTahun, $totalUangBayar, $metode, $catatan, $idPetugas) {
            $siswa = Siswa::with('kelas')->findOrFail($idSiswa);
            $now = Carbon::now('Asia/Jakarta');

            $prefix = 'KW-'.date('Ym').'-';
            $baseKuitansi = $this->generateNomorKuitansi();

            $sisaUang = $totalUangBayar;
            $currBulan = $startBulan;
            $currTahun = $startTahun;
            $daftarBulan = [];
            $totalBayar = 0;
            $idx = 1;
            $safetyLoop = 0;
            $firstPembayaran = null;

            while ($sisaUang > 0 && $safetyLoop < 24) {
                $safetyLoop++;

                $tagihan = $this->ensureTagihan($idSiswa, $currBulan, $currTahun);

                $sudahBayar = (float) PembayaranSpp::where('id_tagihan', $tagihan->id)
                    ->where('status_transaksi', 'valid')
                    ->sum('jumlah_bayar');

                $kewajibanBulanIni = max(0, (float) $tagihan->nominal_tagihan - $sudahBayar);

                if ($kewajibanBulanIni <= 0) {
                    $tagihan->update(['status' => 'lunas']);
                    // Lanjut ke bulan berikutnya karena bulan ini sudah lunas
                    if ($currBulan === 12) {
                        $currBulan = 1;
                        $currTahun++;
                    } else {
                        $currBulan++;
                    }

                    continue;
                }

                $bayarBulanIni = min($sisaUang, $kewajibanBulanIni);
                $itemKuitansi = ($idx > 1 || $sisaUang > $bayarBulanIni) ? "{$baseKuitansi}-{$idx}" : $baseKuitansi;
                $idx++;

                $namaBln = self::NAMA_BULAN[$currBulan] ?? "Bulan {$currBulan}";

                $createdRecord = PembayaranSpp::create([
                    'id_tagihan' => $tagihan->id,
                    'id_siswa' => $idSiswa,
                    'nomor_kuitansi' => $itemKuitansi,
                    'tanggal_bayar' => $now,
                    'jumlah_bayar' => $bayarBulanIni,
                    'metode_pembayaran' => $metode,
                    'id_petugas' => $idPetugas,
                    'status_transaksi' => 'valid',
                    'catatan' => $catatan ?: "Pembayaran SPP {$namaBln} {$currTahun}",
                ]);

                if (! $firstPembayaran) {
                    $firstPembayaran = $createdRecord;
                }

                $totalValid = $sudahBayar + $bayarBulanIni;
                if ($totalValid >= $tagihan->nominal_tagihan) {
                    $tagihan->update(['status' => 'lunas']);
                } else {
                    $tagihan->update(['status' => 'kurang_bayar']);
                }

                $daftarBulan[] = [
                    'id_tagihan' => $tagihan->id,
                    'bulan' => $currBulan,
                    'tahun' => $currTahun,
                    'label' => "{$namaBln} {$currTahun}",
                    'nominal' => $bayarBulanIni,
                    'status' => ($totalValid >= $tagihan->nominal_tagihan) ? 'lunas' : 'kurang_bayar',
                    'nomor_kuitansi' => $itemKuitansi,
                ];

                $totalBayar += $bayarBulanIni;
                $sisaUang -= $bayarBulanIni;

                if ($currBulan === 12) {
                    $currBulan = 1;
                    $currTahun++;
                } else {
                    $currBulan++;
                }
            }

            // Jika karena suatu hal tidak ada bulan yang teralokasi
            if (empty($daftarBulan)) {
                $tagihan = $this->ensureTagihan($idSiswa, $startBulan, $startTahun);
                $namaBln = self::NAMA_BULAN[$startBulan] ?? "Bulan {$startBulan}";
                $daftarBulan[] = [
                    'id_tagihan' => $tagihan->id,
                    'bulan' => $startBulan,
                    'tahun' => $startTahun,
                    'label' => "{$namaBln} {$startTahun}",
                    'nominal' => $totalUangBayar,
                    'status' => $tagihan->status,
                    'nomor_kuitansi' => $baseKuitansi,
                ];
            }

            $bulanLabels = array_column($daftarBulan, 'label');
            $bulanStr = implode(', ', $bulanLabels);
            $totalBulan = count($daftarBulan);

            if ($totalBulan >= 3) {
                $periodeRingkas = "{$daftarBulan[0]['label']} – {$daftarBulan[$totalBulan - 1]['label']} ({$totalBulan} Bulan)";
            } elseif ($totalBulan === 2) {
                $periodeRingkas = "{$daftarBulan[0]['label']} & {$daftarBulan[1]['label']} (2 Bulan)";
            } else {
                $periodeRingkas = $daftarBulan[0]['label'] ?? $bulanStr;
            }
            $periodeStr = $periodeRingkas;

            return [
                'success' => true,
                'message' => "Pembayaran {$periodeStr} berhasil disimpan. Kuitansi: {$baseKuitansi}",
                'kuitansi' => [
                    'id_pembayaran' => $firstPembayaran?->id,
                    'invoice_token' => $firstPembayaran?->invoice_token,
                    'invoice_url' => $firstPembayaran?->secure_invoice_url,
                    'cloudinary_url' => $firstPembayaran?->cloudinary_url,
                    'id_siswa' => $siswa->id,
                    'nomor_kuitansi' => $baseKuitansi,
                    'tanggal_bayar' => $now->format('d/m/Y H:i'),
                    'nama_santri' => $siswa->nama_lengkap,
                    'nisn' => $siswa->nisn,
                    'no_hp_ortu' => $siswa->no_hp_ortu,
                    'kelas' => $siswa->kelas?->nama_kelas ?: '-',
                    'total_bulan' => $totalBulan,
                    'daftar_bulan' => $daftarBulan,
                    'daftar_bulan_str' => $bulanStr,
                    'periode' => $periodeRingkas,
                    'periode_ringkas' => $periodeRingkas,
                    'bulan_tagihan' => $periodeRingkas,
                    'pembayaran_untuk' => "SPP {$periodeRingkas}",
                    'total_bayar' => $totalBayar,
                    'jumlah_bayar' => $totalBayar,
                    'metode' => $metode,
                    'catatan' => $catatan,
                    'nama_bendahara' => User::getNamaBendahara(),
                ],
            ];
        });
    }

    /**
     * Mendapatkan rincian terpadu dokumen kuitansi (mendukung agregasi multi-bulan)
     * Digunakan secara konsisten oleh Modal Admin, WhatsApp PNG, dan Halaman Web Publik.
     *
     * @return array<string, mixed>
     */
    public function getDetailKuitansi(PembayaranSpp $pembayaran): array
    {
        self::ensureSppSchemaExists();

        $pembayaran->loadMissing(['siswa.kelas', 'tagihan', 'petugas']);
        $siswa = $pembayaran->siswa;
        $tagihan = $pembayaran->tagihan;

        $parts = explode('-', $pembayaran->nomor_kuitansi);
        $baseKuitansi = null;

        if (count($parts) >= 4) {
            $baseKuitansi = $parts[0].'-'.$parts[1].'-'.$parts[2];
        } else {
            $hasSubItems = PembayaranSpp::where('nomor_kuitansi', 'like', "{$pembayaran->nomor_kuitansi}-%")
                ->where('id_siswa', $pembayaran->id_siswa)
                ->where('status_transaksi', 'valid')
                ->exists();

            if ($hasSubItems) {
                $baseKuitansi = $pembayaran->nomor_kuitansi;
            }
        }

        $related = collect([$pembayaran]);

        if ($baseKuitansi !== null) {
            $foundRelated = PembayaranSpp::with(['tagihan', 'siswa.kelas', 'petugas'])
                ->where('id_siswa', $pembayaran->id_siswa)
                ->where('status_transaksi', 'valid')
                ->where(function ($q) use ($baseKuitansi) {
                    $q->where('nomor_kuitansi', $baseKuitansi)
                        ->orWhere('nomor_kuitansi', 'like', "{$baseKuitansi}-%");
                })
                ->get();

            if ($foundRelated->isNotEmpty()) {
                // Urutkan secara kronologis kalender (tahun * 100 + bulan)
                $related = $foundRelated->sortBy(function ($item) {
                    if (! $item->tagihan) {
                        return $item->id;
                    }

                    return ($item->tagihan->tahun * 100) + (int) $item->tagihan->bulan;
                })->values();
            }
        }

        $primaryPembayaran = $related->first() ?? $pembayaran;

        // Pastikan primary pembayaran memiliki invoice_token
        if (empty($primaryPembayaran->invoice_token)) {
            $token = PembayaranSpp::generateUniqueToken();
            try {
                if (Schema::hasColumn('pembayaran_spp', 'invoice_token')) {
                    $primaryPembayaran->invoice_token = $token;
                    $primaryPembayaran->saveQuietly();
                }
            } catch (\Throwable) {
            }
        }

        $daftarBulan = [];
        $totalNominal = 0;

        foreach ($related as $rel) {
            $totalNominal += (float) $rel->jumlah_bayar;
            if ($rel->tagihan) {
                $namaBln = self::NAMA_BULAN[$rel->tagihan->bulan] ?? "Bulan {$rel->tagihan->bulan}";
                $label = "{$namaBln} {$rel->tagihan->tahun}";
                $daftarBulan[] = [
                    'id_tagihan' => $rel->tagihan->id,
                    'id_pembayaran' => $rel->id,
                    'bulan' => $rel->tagihan->bulan,
                    'tahun' => $rel->tagihan->tahun,
                    'label' => $label,
                    'nominal' => (float) $rel->jumlah_bayar,
                    'nomor_kuitansi' => $rel->nomor_kuitansi,
                ];
            }
        }

        if (empty($daftarBulan) && $tagihan) {
            $namaBln = self::NAMA_BULAN[$tagihan->bulan] ?? "Bulan {$tagihan->bulan}";
            $label = "{$namaBln} {$tagihan->tahun}";
            $daftarBulan[] = [
                'id_tagihan' => $tagihan->id,
                'id_pembayaran' => $pembayaran->id,
                'bulan' => $tagihan->bulan,
                'tahun' => $tagihan->tahun,
                'label' => $label,
                'nominal' => (float) $pembayaran->jumlah_bayar,
                'nomor_kuitansi' => $pembayaran->nomor_kuitansi,
            ];
            $totalNominal = (float) $pembayaran->jumlah_bayar;
        }

        $totalBulan = count($daftarBulan);
        $bulanLabels = array_column($daftarBulan, 'label');
        $daftarBulanStr = implode(', ', $bulanLabels);

        if ($totalBulan >= 3) {
            $periodeRingkas = "{$daftarBulan[0]['label']} – {$daftarBulan[$totalBulan - 1]['label']} ({$totalBulan} Bulan)";
        } elseif ($totalBulan === 2) {
            $periodeRingkas = "{$daftarBulan[0]['label']} & {$daftarBulan[1]['label']} (2 Bulan)";
        } else {
            $periodeRingkas = $daftarBulan[0]['label'] ?? ($daftarBulanStr ?: 'SPP Bulanan');
        }

        $nomorKuitansiDisplay = $baseKuitansi ?: $pembayaran->nomor_kuitansi;
        $tanggalBayarStr = $primaryPembayaran->tanggal_bayar ? $primaryPembayaran->tanggal_bayar->format('d/m/Y H:i') : Carbon::now('Asia/Jakarta')->format('d/m/Y H:i');

        return [
            'id_pembayaran' => $primaryPembayaran->id,
            'nomor_kuitansi' => $nomorKuitansiDisplay,
            'nomor_kuitansi_asli' => $pembayaran->nomor_kuitansi,
            'base_kuitansi' => $baseKuitansi,
            'tanggal_bayar' => $tanggalBayarStr,
            'tanggal_bayar_raw' => $primaryPembayaran->tanggal_bayar,
            'nama_santri' => $siswa?->nama_lengkap ?? '-',
            'nisn' => $siswa?->nisn ?? '-',
            'kelas' => $siswa?->kelas?->nama_kelas ?? '-',
            'no_hp_ortu' => $siswa?->no_hp_ortu ?? '',
            'total_bayar' => $totalNominal,
            'jumlah_bayar' => $totalNominal,
            'total_bulan' => $totalBulan,
            'periode' => $periodeRingkas,
            'periode_ringkas' => $periodeRingkas,
            'daftar_bulan' => $daftarBulan,
            'daftar_bulan_str' => $daftarBulanStr,
            'pembayaran_untuk' => "SPP {$periodeRingkas}",
            'metode' => $pembayaran->metode_pembayaran ?: 'Tunai',
            'catatan' => $pembayaran->catatan,
            'nama_bendahara' => User::getNamaBendahara(),
            'petugas' => $pembayaran->petugas?->name,
            'invoice_token' => $primaryPembayaran->invoice_token,
            'secure_invoice_url' => $primaryPembayaran->secure_invoice_url,
            'cloudinary_url' => $primaryPembayaran->cloudinary_url,
            'is_multi_bulan' => $totalBulan > 1,
            'status_transaksi' => $pembayaran->status_transaksi,
        ];
    }

    /**
     * Membatalkan pembayaran dengan pencatatan audit trail alasan
     */
    public function batalkanPembayaran(int $idPembayaran, string $alasan, string $namaPetugas): array
    {
        self::ensureSppSchemaExists();

        return DB::transaction(function () use ($idPembayaran, $alasan, $namaPetugas) {
            $pembayaran = PembayaranSpp::with('tagihan')->findOrFail($idPembayaran);

            if ($pembayaran->status_transaksi === 'dibatalkan') {
                return [
                    'success' => false,
                    'message' => 'Transaksi pembayaran ini sudah dibatalkan sebelumnya.',
                ];
            }

            $pembayaran->update([
                'status_transaksi' => 'dibatalkan',
                'alasan_pembatalan' => $alasan,
                'dibatalkan_oleh' => $namaPetugas,
            ]);

            // Hitung ulang sisa pembayaran valid untuk tagihan
            $tagihan = $pembayaran->tagihan;
            $totalValid = PembayaranSpp::where('id_tagihan', $tagihan->id)
                ->where('status_transaksi', 'valid')
                ->sum('jumlah_bayar');

            if ($totalValid >= $tagihan->nominal_tagihan) {
                $tagihan->update(['status' => 'lunas']);
            } elseif ($totalValid > 0) {
                $tagihan->update(['status' => 'kurang_bayar']);
            } else {
                $tagihan->update(['status' => 'belum_lunas']);
            }

            return [
                'success' => true,
                'message' => "Pembayaran [{$pembayaran->nomor_kuitansi}] berhasil dibatalkan. Status tagihan disesuaikan.",
            ];
        });
    }

    /**
     * Ringkasan Dashboard Keuangan SPP & Grafik Bulanan
     */
    public function getDashboardFinansial(int $bulan, int $tahun): array
    {
        self::ensureSppSchemaExists();

        // 1. Pemasukan bulan ini
        $pemasukanBulanIni = (float) PembayaranSpp::where('status_transaksi', 'valid')
            ->whereMonth('tanggal_bayar', $bulan)
            ->whereYear('tanggal_bayar', $tahun)
            ->sum('jumlah_bayar');

        // 2. Tagihan bulan ini & status lunas (khusus santri aktif yang tidak dihapus)
        $tagihanBulanIni = TagihanSpp::with('siswa:id,tanggal_masuk')
            ->where('bulan', $bulan)
            ->where('tahun', $tahun)
            ->whereHas('siswa', function ($q) {
                $q->where('status', 'aktif');
            })
            ->get()
            ->filter(fn ($t) => ! self::isPeriodeSebelumMasuk($t->siswa, $bulan, $tahun))
            ->values();
        $totalTagihanNominal = (float) $tagihanBulanIni->sum('nominal_tagihan');
        $totalLunasCount = $tagihanBulanIni->where('status', 'lunas')->count();
        $totalBelumLunasCount = $tagihanBulanIni->whereIn('status', ['belum_lunas', 'kurang_bayar'])->count();

        // 3. Total seluruh tunggakan aktif riil (hanya tagihan santri aktif s/d bulan & tahun terpilih)
        [$startBulan, $startTahun] = self::getSemesterStart();
        $unpaidTagihan = TagihanSpp::with([
            'siswa:id,tanggal_masuk',
            'pembayaran' => function ($q) {
                $q->where('status_transaksi', 'valid');
            },
        ])
            ->whereIn('status', ['belum_lunas', 'kurang_bayar'])
            ->whereHas('siswa', function ($q) {
                $q->where('status', 'aktif');
            })
            ->where(function ($q) use ($startBulan, $startTahun, $bulan, $tahun) {
                // Batas awal: mulai Juli 2026
                $q->where(function ($sq) use ($startBulan, $startTahun) {
                    $sq->where('tahun', '>', $startTahun)
                        ->orWhere(function ($sq2) use ($startBulan, $startTahun) {
                            $sq2->where('tahun', $startTahun)
                                ->where('bulan', '>=', $startBulan);
                        });
                });

                // Batas akhir: s/d bulan & tahun terpilih
                $q->where(function ($sq) use ($bulan, $tahun) {
                    $sq->where('tahun', '<', $tahun)
                        ->orWhere(function ($sq2) use ($bulan, $tahun) {
                            $sq2->where('tahun', $tahun)
                                ->where('bulan', '<=', $bulan);
                        });
                });
            })
            ->get()
            ->filter(fn ($t) => ! self::isPeriodeSebelumMasuk($t->siswa, (int) $t->bulan, (int) $t->tahun))
            ->values();

        $totalTunggakanAktif = 0.0;
        $bulanPerSiswa = [];
        foreach ($unpaidTagihan as $t) {
            $bayarValid = (float) $t->pembayaran->sum('jumlah_bayar');
            $sisa = max(0.0, (float) $t->nominal_tagihan - $bayarValid);
            $totalTunggakanAktif += $sisa;
            $bulanPerSiswa[$t->id_siswa] = ($bulanPerSiswa[$t->id_siswa] ?? 0) + 1;
        }
        $totalSantriMenunggakAktif = count($bulanPerSiswa);
        $santriMenunggakLebih2Bulan = count(array_filter($bulanPerSiswa, fn (int $cnt) => $cnt >= 2));

        // 4. Grafik pendapatan 12 bulan di tahun terpilih (1 query efisien dengan filter range tanggal)
        $startDate = Carbon::createFromDate($tahun, 1, 1)->startOfDay();
        $endDate = Carbon::createFromDate($tahun, 12, 31)->endOfDay();

        $monthlyPayments = PembayaranSpp::where('status_transaksi', 'valid')
            ->whereBetween('tanggal_bayar', [$startDate, $endDate])
            ->get(['tanggal_bayar', 'jumlah_bayar'])
            ->groupBy(fn ($item) => (int) Carbon::parse($item->tanggal_bayar)->format('n'));

        $grafikBulanan = [];
        for ($m = 1; $m <= 12; $m++) {
            $grafikBulanan[] = [
                'bulan' => $m,
                'nama_bulan' => self::NAMA_BULAN[$m],
                'total' => (float) ($monthlyPayments->get($m)?->sum('jumlah_bayar') ?? 0),
            ];
        }

        // 5. Status tagihan & lunas SPP per jilid/kelas untuk bulan & tahun berjalan
        $kelasSppStats = TagihanSpp::with('siswa:id,id_kelas,status,tanggal_masuk')
            ->where('bulan', $bulan)
            ->where('tahun', $tahun)
            ->whereHas('siswa', function ($q) {
                $q->where('status', 'aktif');
            })
            ->get()
            ->filter(fn ($t) => ! self::isPeriodeSebelumMasuk($t->siswa, $bulan, $tahun))
            ->groupBy(fn ($t) => $t->siswa?->id_kelas)
            ->map(function ($items) {
                $total = $items->count();
                $lunas = $items->where('status', 'lunas')->count();

                return [
                    'total' => $total,
                    'lunas' => $lunas,
                    'persen' => $total > 0 ? (int) round(($lunas / $total) * 100) : 0,
                ];
            });

        // 6. Transaksi pembayaran kas SPP terbaru (5 transaksi terakhir)
        $recentPayments = PembayaranSpp::with(['siswa.kelas', 'tagihan'])
            ->where('status_transaksi', 'valid')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(function ($p) {
                $periode = '-';
                if ($p->tagihan) {
                    $namaBulan = self::NAMA_BULAN[$p->tagihan->bulan] ?? '';
                    $periode = $namaBulan.' '.$p->tagihan->tahun;
                }

                return [
                    'id' => $p->id,
                    'santri' => $p->siswa?->nama_lengkap ?? 'Santri',
                    'jilid' => $p->siswa?->kelas?->nama_kelas ?? '-',
                    'periode' => $periode,
                    'metode' => $p->metode_pembayaran ?: 'Tunai',
                    'jumlah' => 'Rp '.number_format((float) $p->jumlah_bayar, 0, ',', '.'),
                    'status' => 'Lunas',
                ];
            });

        return [
            'bulan' => $bulan,
            'tahun' => $tahun,
            'pemasukan_bulan_ini' => $pemasukanBulanIni,
            'total_tagihan_nominal' => $totalTagihanNominal,
            'total_tunggakan_aktif' => $totalTunggakanAktif,
            'santri_lunas' => $totalLunasCount,
            'santri_belum_lunas' => $totalSantriMenunggakAktif, // Jumlah santri yang memiliki tunggakan riil s/d bulan berjalan
            'santri_menunggak_2_bulan' => $santriMenunggakLebih2Bulan,
            'santri_belum_lunas_bulan_ini' => $totalBelumLunasCount,
            'persentase_lunas' => ($tagihanBulanIni->count() > 0) ? round(($totalLunasCount / $tagihanBulanIni->count()) * 100, 1) : 0,
            'grafik_bulanan' => $grafikBulanan,
            'kelas_spp_stats' => $kelasSppStats,
            'recent_payments' => $recentPayments,
            'pembayaran_menunggu_verifikasi' => 0,
        ];
    }

    /**
     * Menyinkronkan tagihan seluruh santri aktif untuk tahun ajaran aktif (Juli 2026 s/d Juni 2027 atau sesuai rentang).
     *
     * @return array{created: int, existing: int, total_santri: int}
     */
    public function sinkronkanTagihanSemester(
        int $fromBulan = 7,
        int $fromTahun = 2026,
        int $toBulan = 6,
        int $toTahun = 2027
    ): array {
        self::ensureSppSchemaExists();

        $santriList = Siswa::with('kelas')
            ->where('status', 'aktif')
            ->get();

        if ($santriList->isEmpty()) {
            return ['created' => 0, 'existing' => 0, 'total_santri' => 0];
        }

        $tahunAjaran = Pengaturan::getValue('tahun_ajaran_aktif', '2026/2027');

        $periods = [];
        for ($y = $fromTahun; $y <= $toTahun; $y++) {
            $mStart = ($y === $fromTahun) ? $fromBulan : 1;
            $mEnd = ($y === $toTahun) ? $toBulan : 12;
            for ($m = $mStart; $m <= $mEnd; $m++) {
                $periods[] = ['bulan' => $m, 'tahun' => $y];
            }
        }

        $existingRecords = TagihanSpp::withTrashed()
            ->whereIn('id_siswa', $santriList->pluck('id'))
            ->where(function ($q) use ($periods) {
                foreach ($periods as $p) {
                    $q->orWhere(function ($sub) use ($p) {
                        $sub->where('bulan', $p['bulan'])->where('tahun', $p['tahun']);
                    });
                }
            })
            ->select('id_siswa', 'bulan', 'tahun')
            ->get();

        $existingKeys = [];
        foreach ($existingRecords as $rec) {
            $existingKeys["{$rec->id_siswa}_{$rec->bulan}_{$rec->tahun}"] = true;
        }

        $now = Carbon::now('Asia/Jakarta')->format('Y-m-d H:i:s');
        $toInsert = [];
        $createdCount = 0;

        foreach ($santriList as $santri) {
            $nominalKelas = (float) ($santri->kelas?->nominal_spp ?: 0);
            foreach ($periods as $p) {
                if (self::isPeriodeSebelumMasuk($santri, (int) $p['bulan'], (int) $p['tahun'])) {
                    continue;
                }

                $key = "{$santri->id}_{$p['bulan']}_{$p['tahun']}";
                if (! isset($existingKeys[$key])) {
                    $nominal = self::getTarifSppBulan($p['bulan'], $p['tahun'], $nominalKelas);
                    $jatuhTempo = Carbon::createFromDate($p['tahun'], $p['bulan'], 10)->format('Y-m-d');
                    $toInsert[] = [
                        'id_siswa' => $santri->id,
                        'bulan' => $p['bulan'],
                        'tahun' => $p['tahun'],
                        'tahun_ajaran' => $tahunAjaran,
                        'nominal_tagihan' => $nominal,
                        'status' => 'belum_lunas',
                        'jatuh_tempo' => $jatuhTempo,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $createdCount++;
                    $existingKeys[$key] = true;
                }
            }
        }

        if (! empty($toInsert)) {
            foreach (array_chunk($toInsert, 200) as $chunk) {
                TagihanSpp::insert($chunk);
            }
        }

        return [
            'created' => $createdCount,
            'existing' => count($existingKeys) - $createdCount,
            'total_santri' => $santriList->count(),
        ];
    }

    /**
     * Rekap Akumulasi Santri Menunggak dari awal semester berjalan sampai bulan cut-off
     *
     * @return array{summary: array, santri: array}
     */
    public function getRekapTunggakanSantri(
        ?int $idKelas = null,
        ?int $cutOffBulan = null,
        ?int $cutOffTahun = null,
        ?string $search = null
    ): array {
        self::ensureSppSchemaExists();

        $cutOffBulan = $cutOffBulan ?: (int) Carbon::now('Asia/Jakarta')->month;
        $cutOffTahun = $cutOffTahun ?: (int) Carbon::now('Asia/Jakarta')->year;

        // Pastikan tagihan sampai periode cut-off yang diminta tersedia di database
        $cutOffExists = TagihanSpp::where('tahun', $cutOffTahun)
            ->where('bulan', $cutOffBulan)
            ->exists();

        if (! $cutOffExists) {
            $toTahun = max(2027, $cutOffTahun);
            $toBulan = ($toTahun === 2027) ? max(6, $cutOffBulan) : $cutOffBulan;
            $this->sinkronkanTagihanSemester(7, 2026, $toBulan, $toTahun);
        }

        [$startBulan, $startTahun] = self::getSemesterStart();

        // Ambil semua tagihan unpaid mulai semester berjalan (Juli 2026) sampai dengan cut-off bulan & tahun
        $query = TagihanSpp::with([
            'siswa.kelas',
            'pembayaran' => function ($q) {
                $q->where('status_transaksi', 'valid');
            },
        ])
            ->whereIn('status', ['belum_lunas', 'kurang_bayar'])
            ->where(function ($q) use ($startBulan, $startTahun, $cutOffBulan, $cutOffTahun) {
                // Batas awal: mulai Juli 2026 (awal semester ajaran aktif)
                $q->where(function ($sq) use ($startBulan, $startTahun) {
                    $sq->where('tahun', '>', $startTahun)
                        ->orWhere(function ($sq2) use ($startBulan, $startTahun) {
                            $sq2->where('tahun', $startTahun)
                                ->where('bulan', '>=', $startBulan);
                        });
                });

                // Batas akhir: s/d cut-off bulan & tahun
                $q->where(function ($sq) use ($cutOffBulan, $cutOffTahun) {
                    $sq->where('tahun', '<', $cutOffTahun)
                        ->orWhere(function ($sq2) use ($cutOffBulan, $cutOffTahun) {
                            $sq2->where('tahun', $cutOffTahun)
                                ->where('bulan', '<=', $cutOffBulan);
                        });
                });
            })
            ->whereHas('siswa', function ($q) use ($idKelas, $search) {
                $q->where('status', 'aktif');
                if ($idKelas) {
                    $q->where('id_kelas', $idKelas);
                }
                if (! empty($search)) {
                    $q->where(function ($sq) use ($search) {
                        $sq->where('nama_lengkap', 'like', "%{$search}%")
                            ->orWhere('nisn', 'like', "%{$search}%");
                    });
                }
            })
            ->orderBy('tahun', 'asc')
            ->orderBy('bulan', 'asc');

        $tagihanList = $query->get();

        // Group per id_siswa
        $grouped = $tagihanList->groupBy('id_siswa');
        $rekapList = [];
        $totalNominalSemua = 0;

        foreach ($grouped as $idSiswa => $items) {
            $siswa = $items->first()->siswa;
            if (! $siswa) {
                continue;
            }

            $daftarBulan = [];
            $totalSiswa = 0;

            foreach ($items as $t) {
                if (self::isPeriodeSebelumMasuk($siswa, (int) $t->bulan, (int) $t->tahun)) {
                    continue;
                }

                $totalBayarValid = (float) $t->pembayaran->sum('jumlah_bayar');
                $sisa = max(0, (float) $t->nominal_tagihan - $totalBayarValid);
                if ($sisa > 0) {
                    $totalSiswa += $sisa;
                    $namaBln = self::NAMA_BULAN[$t->bulan] ?? "Bln {$t->bulan}";
                    $daftarBulan[] = [
                        'id_tagihan' => $t->id,
                        'bulan' => $t->bulan,
                        'tahun' => $t->tahun,
                        'nama_bulan' => $namaBln,
                        'label' => "{$namaBln} {$t->tahun}",
                        'nominal_tagihan' => (float) $t->nominal_tagihan,
                        'sisa' => $sisa,
                    ];
                }
            }

            if ($totalSiswa > 0) {
                $totalNominalSemua += $totalSiswa;
                $daftarBulanStr = implode(', ', array_map(fn ($b) => $b['nama_bulan'], $daftarBulan));
                $tahunStr = count($daftarBulan) > 0 ? $daftarBulan[0]['tahun'] : $cutOffTahun;

                $rekapList[] = [
                    'id_siswa' => $siswa->id,
                    'nama_lengkap' => $siswa->nama_lengkap,
                    'nisn' => $siswa->nisn,
                    'id_kelas' => $siswa->id_kelas,
                    'nama_kelas' => $siswa->kelas?->nama_kelas ?: '-',
                    'no_hp_ortu' => $siswa->no_hp_ortu,
                    'tanggal_masuk' => $siswa->tanggal_masuk?->format('Y-m-d'),
                    'total_bulan' => count($daftarBulan),
                    'daftar_bulan' => $daftarBulan,
                    'daftar_bulan_str' => "{$daftarBulanStr} {$tahunStr}",
                    'total_tunggakan' => $totalSiswa,
                ];
            }
        }

        // Urutkan dari jumlah bulan tunggakan terbanyak, lalu nominal terbesar
        usort($rekapList, function ($a, $b) {
            if ($b['total_bulan'] === $a['total_bulan']) {
                return $b['total_tunggakan'] <=> $a['total_tunggakan'];
            }

            return $b['total_bulan'] <=> $a['total_bulan'];
        });

        $totalSantri = count($rekapList);
        $avgBulan = $totalSantri > 0 ? round(array_sum(array_column($rekapList, 'total_bulan')) / $totalSantri, 1) : 0;

        return [
            'summary' => [
                'total_santri_menunggak' => $totalSantri,
                'total_nominal_tunggakan' => $totalNominalSemua,
                'rata_rata_bulan' => $avgBulan,
                'cut_off_bulan' => $cutOffBulan,
                'cut_off_tahun' => $cutOffTahun,
                'nama_bulan_cut_off' => self::NAMA_BULAN[$cutOffBulan] ?? "Bulan {$cutOffBulan}",
            ],
            'santri' => $rekapList,
        ];
    }

    /**
     * Rekap daftar santri aktif yang sudah melunasi SPP pada tahun/bulan tertentu,
     * termasuk informasi batas bulan lunas terjauh (bisa lintas tahun berikutnya).
     *
     * @return array{summary: array<string, mixed>, santri: array<int, array<string, mixed>>}
     */
    public function getRekapLunasSantri(
        ?int $idKelas = null,
        ?int $bulan = null,
        ?int $tahun = null,
        ?string $search = null
    ): array {
        self::ensureSppSchemaExists();

        $now = Carbon::now('Asia/Jakarta');
        $tahun = $tahun ?: (int) $now->year;
        $bulan = ($bulan !== null && $bulan >= 1 && $bulan <= 12) ? $bulan : null;

        $totalSantriAktifQuery = Siswa::where('status', 'aktif');
        if ($idKelas) {
            $totalSantriAktifQuery->where('id_kelas', $idKelas);
        }
        $totalSantriAktif = $totalSantriAktifQuery->count();

        $query = TagihanSpp::with([
            'siswa.kelas',
            'pembayaran' => function ($q) {
                $q->where('status_transaksi', 'valid')
                    ->orderByDesc('tanggal_bayar')
                    ->orderByDesc('id');
            },
        ])
            ->where('status', 'lunas')
            ->where('tahun', $tahun)
            ->when($bulan !== null, fn ($q) => $q->where('bulan', $bulan))
            ->whereHas('siswa', function ($q) use ($idKelas, $search) {
                $q->where('status', 'aktif');
                if ($idKelas) {
                    $q->where('id_kelas', $idKelas);
                }
                if (! empty($search)) {
                    $q->where(function ($sq) use ($search) {
                        $sq->where('nama_lengkap', 'like', "%{$search}%")
                            ->orWhere('nisn', 'like', "%{$search}%");
                    });
                }
            })
            ->orderBy('tahun', 'asc')
            ->orderBy('bulan', 'asc');

        $lunasTagihanList = $query->get();
        $grouped = $lunasTagihanList->groupBy('id_siswa');

        // Ambil periode lunas terjauh lintas tahun untuk setiap santri dalam hasil
        $siswaIds = $grouped->keys()->all();
        $furthestLunasBySiswa = [];
        if (! empty($siswaIds)) {
            $allLunasPeriods = TagihanSpp::whereIn('id_siswa', $siswaIds)
                ->where('status', 'lunas')
                ->orderByDesc('tahun')
                ->orderByDesc('bulan')
                ->get(['id_siswa', 'bulan', 'tahun']);

            foreach ($allLunasPeriods as $periodRow) {
                if (! isset($furthestLunasBySiswa[$periodRow->id_siswa])) {
                    $namaBln = self::NAMA_BULAN[(int) $periodRow->bulan] ?? "Bln {$periodRow->bulan}";
                    $furthestLunasBySiswa[$periodRow->id_siswa] = [
                        'bulan' => (int) $periodRow->bulan,
                        'tahun' => (int) $periodRow->tahun,
                        'ym' => ((int) $periodRow->tahun * 100) + (int) $periodRow->bulan,
                        'label' => "{$namaBln} {$periodRow->tahun}",
                    ];
                }
            }
        }

        $rekapList = [];
        $totalNominalSemua = 0.0;
        $totalBulanSemua = 0;

        foreach ($grouped as $idSiswa => $items) {
            $siswa = $items->first()?->siswa;
            if (! $siswa) {
                continue;
            }

            $daftarBulan = [];
            $totalNominalSiswa = 0.0;
            $latestPayment = null;

            foreach ($items as $t) {
                $nominal = (float) $t->nominal_tagihan;
                $totalNominalSiswa += $nominal;
                $namaBln = self::NAMA_BULAN[(int) $t->bulan] ?? "Bln {$t->bulan}";
                $firstValidPayment = $t->pembayaran->first();

                if ($firstValidPayment) {
                    if (
                        $latestPayment === null
                        || ($firstValidPayment->tanggal_bayar && $latestPayment->tanggal_bayar && $firstValidPayment->tanggal_bayar->gt($latestPayment->tanggal_bayar))
                        || ($firstValidPayment->id > $latestPayment->id)
                    ) {
                        $latestPayment = $firstValidPayment;
                    }
                }

                $daftarBulan[] = [
                    'id_tagihan' => $t->id,
                    'bulan' => (int) $t->bulan,
                    'tahun' => (int) $t->tahun,
                    'nama_bulan' => $namaBln,
                    'label' => "{$namaBln} {$t->tahun}",
                    'nominal_tagihan' => $nominal,
                    'id_pembayaran' => $firstValidPayment?->id,
                    'nomor_kuitansi' => $firstValidPayment?->nomor_kuitansi,
                ];
            }

            $totalNominalSemua += $totalNominalSiswa;
            $totalBulanSemua += count($daftarBulan);

            $furthest = $furthestLunasBySiswa[$siswa->id] ?? [
                'bulan' => $daftarBulan[count($daftarBulan) - 1]['bulan'],
                'tahun' => $daftarBulan[count($daftarBulan) - 1]['tahun'],
                'ym' => ($daftarBulan[count($daftarBulan) - 1]['tahun'] * 100) + $daftarBulan[count($daftarBulan) - 1]['bulan'],
                'label' => $daftarBulan[count($daftarBulan) - 1]['label'],
            ];

            $rekapList[] = [
                'id_siswa' => $siswa->id,
                'nama_lengkap' => $siswa->nama_lengkap,
                'nisn' => $siswa->nisn,
                'id_kelas' => $siswa->id_kelas,
                'nama_kelas' => $siswa->kelas?->nama_kelas ?: '-',
                'no_hp_ortu' => $siswa->no_hp_ortu,
                'total_bulan' => count($daftarBulan),
                'total_nominal' => $totalNominalSiswa,
                'daftar_bulan' => $daftarBulan,
                'lunas_sampai_bulan' => $furthest['bulan'],
                'lunas_sampai_tahun' => $furthest['tahun'],
                'lunas_sampai_label' => $furthest['label'],
                'lunas_sampai_ym' => $furthest['ym'],
                'bayar_tahun_berikutnya' => $furthest['tahun'] > (int) $now->year,
                'pembayaran_terakhir' => $latestPayment ? [
                    'id_pembayaran' => $latestPayment->id,
                    'nomor_kuitansi' => $latestPayment->nomor_kuitansi,
                    'tanggal_bayar' => $latestPayment->tanggal_bayar?->format('d/m/Y H:i'),
                    'metode' => $latestPayment->metode_pembayaran ?: 'Tunai',
                ] : null,
            ];
        }

        // Urutkan dari batas lunas terjauh, lalu jumlah bulan lunas terbanyak, lalu nama A-Z
        usort($rekapList, function (array $a, array $b): int {
            if ($b['lunas_sampai_ym'] !== $a['lunas_sampai_ym']) {
                return $b['lunas_sampai_ym'] <=> $a['lunas_sampai_ym'];
            }
            if ($b['total_bulan'] !== $a['total_bulan']) {
                return $b['total_bulan'] <=> $a['total_bulan'];
            }

            return strcmp((string) $a['nama_lengkap'], (string) $b['nama_lengkap']);
        });

        $maxPaidYear = (int) (TagihanSpp::where('status', 'lunas')->max('tahun') ?: $now->year);
        $maxYear = max((int) $now->year + 2, $maxPaidYear, $tahun);
        $availableYears = range(2024, $maxYear);

        return [
            'summary' => [
                'total_santri_lunas' => count($rekapList),
                'total_nominal_lunas' => $totalNominalSemua,
                'total_bulan_lunas' => $totalBulanSemua,
                'total_santri_aktif' => $totalSantriAktif,
                'bulan' => $bulan,
                'tahun' => $tahun,
                'nama_bulan' => $bulan !== null ? (self::NAMA_BULAN[$bulan] ?? "Bulan {$bulan}") : 'Semua Bulan',
                'available_years' => $availableYears,
            ],
            'santri' => $rekapList,
        ];
    }
}
