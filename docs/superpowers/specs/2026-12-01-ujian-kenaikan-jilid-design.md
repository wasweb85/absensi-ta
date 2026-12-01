# Desain Fitur: Form Penilaian Ujian Kenaikan Jilid

**Tanggal:** 2026-12-01  
**Proyek:** Sistem Presensi, SPP, & Capaian TPQ Nurul Mun'im  
**Status:** Draft Desain — Menunggu Review Pengguna

---

## 1. Tujuan & Latar Belakang

Selama ini penilaian ujian kenaikan jilid TPQ Nurul Mun'im dilakukan menggunakan lembar form kertas. Penguji mencatat nilai Kefasihan, Kelancaran, Materi Hafalan, dan Nilai Akhir berdasarkan tabel konversi jumlah kesalahan.

Tujuan fitur ini di dalam sistem:
1. **Berbasis data objektif, bukan ingatan guru:** kesiapan ujian santri dideteksi otomatis dari catatan capaian harian, dan kekurangan santri pada tiap aspek (Kefasihan, Kelancaran, Materi Hafalan) tersimpan terstruktur.
2. **Alur validasi berjenjang sesuai SOP TPQ:** Tahap 1 diuji dan divalidasi oleh Wali Jilid, lalu Tahap 2 diuji dan divalidasi oleh Kepala TPQ.
3. **Kenaikan jilid otomatis & aman:** begitu Kepala TPQ memvalidasi kelulusan, sistem otomatis memindahkan kelas/jilid santri ke tingkat berikutnya (atau menandai `lulus` / Khatam khusus untuk `JILID Al-Quran`), mereset capaian jilid ke halaman 1, dan mengirim notifikasi push ke wali santri.

### Ruang Lingkup (Scope)
- **Termasuk di tahap ini:**
  - Deteksi otomatis status **"Siap Ujian"** dari capaian harian.
  - Tabel dan API manajemen sesi ujian kenaikan jilid (Tahap 1 Wali Jilid, Tahap 2 Kepala, Pembatalan Admin).
  - Form penilaian ujian mobile-first dengan penghitung kesalahan per kriteria dan konversi nilai otomatis sesuai lembar form TPQ.
  - Kenaikan jilid otomatis (JILID 1 → 2 → 3 → 4 → JILID Al-Quran) serta kelulusan TPQ (`status = lulus`) untuk JILID Al-Quran.
  - Tampilan hasil ujian akhir (pasca validasi Kepala) dan notifikasi Web Push pada Portal Wali Santri.
- **Di luar ruang lingkup tahap ini (ditunda ke iterasi berikutnya):**
  - Target/perhitungan minimal hari belajar per jilid.
  - Pemecahan penilaian harian per aspek (Kefasihan/Kelancaran/Hafalan).
  - Cetak PDF sertifikat/lembar ujian.

---

## 2. Aturan Bisnis & Alur Status

### 2.1 Diagram Alur Status

```mermaid
stateDiagram-v2
    [*] --> BelumSiap
    BelumSiap --> SiapUjian: Nilai harian "Lancar" di halaman terakhir jilid
    SiapUjian --> MenungguKepala: Wali Jilid isi nilai, Lulus (<= 5 salah), validasi
    SiapUjian --> Mengulang: Wali Jilid isi nilai, Tidak Lulus (>= 6 salah)
    MenungguKepala --> Lulus: Kepala isi nilai, Lulus (<= 5 salah), validasi
    MenungguKepala --> Mengulang: Kepala isi nilai, Tidak Lulus (>= 6 salah)
    Mengulang --> SiapUjian: Percobaan baru, dimulai lagi dari Wali Jilid
    Lulus --> [*]: Naik jilid otomatis / status siswa "lulus"
```

### 2.2 Syarat "Siap Ujian"
Santri aktif (`siswa.status = 'aktif'`) berstatus **Siap Ujian** apabila memenuhi seluruh syarat berikut:
1. Jilid aktif santri memiliki konfigurasi `jumlah_halaman > 0` pada tabel `jilid_config`.
2. Santri memiliki catatan `capaian_harian` valid (aktif, tidak berstatus absen `Alpha/Izin/Sakit`, dan dicatat **setelah** tanggal kelulusan ujian terakhir jika pernah naik jilid) dengan `jenis = 'jilid'`, `halaman >= jumlah_halaman`, dan `nilai = 'Lancar'`.
3. Santri **tidak sedang** memiliki sesi `ujian_kenaikan` dengan status `menunggu_kepala`.

Form ujian **hanya dapat dibuka** untuk santri yang berstatus Siap Ujian.

### 2.3 Tabel Konversi Nilai
Kesalahan dihitung pada 3 kriteria: **Kefasihan**, **Kelancaran**, dan **Materi Hafalan**. Ketiganya **dijumlahkan menjadi `total_salah`**, lalu dikonversi secara otomatis oleh sistem berdasarkan lembar form resmi TPQ Nurul Mun'im:

| Total Kesalahan | Nilai Angka | Konversi Huruf | Keterangan | Status Lulus |
|---:|---:|:---:|---|:---:|
| 0× | 100 | A+ | Lulus | `true` |
| 1× | 90 | A | Lulus | `true` |
| 2× | 85 | B+ | Lulus | `true` |
| 3× | 80 | B | Lulus | `true` |
| 4× | 75 | B | Lulus | `true` |
| 5× | 70 | C+ | Lulus | `true` |
| 6× | 65 | C | Tidak Lulus | `false` |
| 7× | 60 | C- | Tidak Lulus | `false` |
| ≥ 8× | 55 | D | Tidak Lulus | `false` |

- Nilai angka, huruf, dan status lulus **selalu dihitung di backend** (tidak boleh di-override dari payload request).
- **Batas kelulusan:** `total_salah <= 5` (nilai ≥ 70).
- **Catatan penguji wajib diisi** (minimal 5 karakter) apabila `total_salah >= 6` (Tidak Lulus), agar wali jilid dan wali santri mengetahui penyebab ketidaklulusan secara jelas.

### 2.4 Alur 2 Tahap Penguji & Hak Akses
1. **Tahap 1 — Wali Jilid (`tahap = wali_jilid`):**
   - Dapat diisi oleh `guru` yang mengampu jilid santri tersebut (`user.id_kelas === siswa.id_kelas`, dan mengikuti aturan `gender_binaan` apabila diatur), atau `admin`.
   - Jika `lulus = true`: status sesi menjadi `menunggu_kepala` (masuk antrean Kepala TPQ).
   - Jika `lulus = false`: status sesi menjadi `mengulang`, `diselesaikan_pada = now()`. Anak tetap di jilid saat ini.
2. **Tahap 2 — Kepala TPQ (`tahap = kepala`):**
   - Hanya dapat diisi untuk sesi berstatus `menunggu_kepala`, oleh akun ber-role `kepala` atau `admin`.
   - Kepala melihat ringkasan nilai dan catatan dari Wali Jilid sebagai bahan perbandingan.
   - Jika `lulus = true`: dalam satu transaksi database:
     - Status sesi menjadi `lulus`, `diselesaikan_pada = now()`.
     - **Jilid 1–4 (masih ada jilid dengan `urutan` lebih besar di tabel `kelas`):**
       - `siswa.id_kelas` diubah ke kelas tujuan (`kelas_tujuan_id`).
       - `posisi_awal_capaian` diperbarui ke `jilid = nama_kelas_tujuan`, `halaman_berikutnya = 1` (dengan `dibuat_pada = now()`).
     - **Jilid terakhir (`JILID Al-Quran`, tidak ada kelas dengan `urutan` lebih besar):**
       - `kelas_tujuan_id = null`.
       - `siswa.status` diubah menjadi `lulus` (Khatam / Lulus TPQ).
     - Kirim notifikasi Web Push ke wali santri (setelah respons HTTP dikirim).
   - Jika `lulus = false`: status sesi menjadi `mengulang`, `diselesaikan_pada = now()`. Anak tetap di jilid saat ini. Kirim notifikasi Web Push ke wali santri.
3. **Ujian Ulang:**
   - Santri yang gagal (baik di tahap Wali Jilid maupun Kepala) tetap berada di jilidnya dan tetap berstatus Siap Ujian.
   - Saat siap diuji lagi, Wali Jilid memulai **percobaan baru** (`percobaan_ke` bertambah otomatis: 2, 3, dst.) dimulai dari Tahap 1 lagi.
4. **Imutabilitas & Pembatalan oleh Admin:**
   - Penilaian yang sudah divalidasi tidak dapat diedit ulang oleh guru/kepala.
   - Hanya `admin` yang dapat membatalkan sesi ujian dengan **alasan wajib** (`alasan_batal`).
   - Jika yang dibatalkan adalah sesi `lulus`:
     - Hanya diizinkan apabila belum ada sesi ujian baru (`ujian_kenaikan`) lain sesudahnya untuk santri tersebut.
     - Sistem mengembalikan `siswa.id_kelas` ke `kelas_id` asal, `siswa.status` ke `aktif`, dan memulihkan `posisi_awal_capaian` dari snapshot sebelum kenaikan jilid.
   - Seluruh aksi (validasi wali jilid, validasi kepala, pembatalan admin) dicatat ke `activity_logs`.

---

## 3. Desain Database & Arsitektur Backend

### 3.1 Skema Tabel Baru

#### Tabel `ujian_kenaikan`
Satu baris merepresentasikan satu percobaan ujian kenaikan jilid untuk seorang santri.

| Kolom | Tipe | Keterangan |
|---|---|---|
| `id` | `bigIncrements` | Primary key |
| `santri_id` | `foreignId -> siswa.id` (cascade delete) | Santri yang diuji |
| `kelas_id` | `foreignId -> kelas.id` | Snapshot jilid asal saat ujian dimulai |
| `kelas_tujuan_id` | `foreignId -> kelas.id` (nullable) | Jilid tujuan bila lulus; `null` untuk jilid terakhir (Al-Quran) |
| `percobaan_ke` | `unsignedInteger` | Nomor urut percobaan per `(santri_id, kelas_id)` |
| `status` | `enum('menunggu_kepala','lulus','mengulang','dibatalkan')` | Status alur sesi ujian |
| `posisi_awal_snapshot` | `json` (nullable) | Snapshot `posisi_awal_capaian` sebelum naik jilid (untuk rollback pembatalan admin) |
| `diselesaikan_pada` | `timestamp` (nullable) | Waktu sesi berstatus `lulus` atau `mengulang` |
| `dibatalkan_oleh` | `foreignId -> users.id` (nullable, nullOnDelete) | Admin yang membatalkan |
| `dibatalkan_pada` | `timestamp` (nullable) | Waktu pembatalan |
| `alasan_batal` | `text` (nullable) | Alasan pembatalan wajib |
| `created_at`, `updated_at` | `timestamps` | Standar Laravel |

Index:
- `index(['santri_id', 'status'])`
- `index(['kelas_id', 'status'])`
- `index(['santri_id', 'kelas_id', 'percobaan_ke'])`

#### Tabel `ujian_kenaikan_penilaian`
Satu baris merepresentasikan satu lembar penilaian penguji (Tahap 1 Wali Jilid atau Tahap 2 Kepala).

| Kolom | Tipe | Keterangan |
|---|---|---|
| `id` | `bigIncrements` | Primary key |
| `ujian_kenaikan_id` | `foreignId -> ujian_kenaikan.id` (cascade delete) | Induk sesi ujian |
| `tahap` | `enum('wali_jilid','kepala')` | Tahap penguji |
| `salah_kefasihan` | `unsignedInteger` | Jumlah kesalahan kefasihan (≥ 0) |
| `salah_kelancaran` | `unsignedInteger` | Jumlah kesalahan kelancaran (≥ 0) |
| `salah_hafalan` | `unsignedInteger` | Jumlah kesalahan materi hafalan (≥ 0) |
| `total_salah` | `unsignedInteger` | Hasil penjumlahan 3 kriteria |
| `nilai` | `unsignedTinyInteger` | Hasil konversi (55–100) |
| `huruf` | `string(5)` | `A+`, `A`, `B+`, `B`, `C+`, `C`, `C-`, `D` |
| `lulus` | `boolean` | `true` jika `total_salah <= 5` |
| `catatan` | `text` (nullable) | Catatan penguji (wajib jika `lulus = false`) |
| `penguji_id` | `foreignId -> users.id` (nullable, nullOnDelete) | User penguji |
| `divalidasi_pada` | `timestamp` | Waktu validasi |
| `created_at`, `updated_at` | `timestamps` | Standar Laravel |

Constraint:
- `unique(['ujian_kenaikan_id', 'tahap'])` — maksimal 1 penilaian per tahap per sesi.

### 3.2 Integrasi dengan `CapaianService` (Isolasi Riwayat Antar Jilid)
Riwayat `capaian_harian` pada jilid sebelumnya **tidak dihapus** saat santri naik jilid. Agar perhitungan `halamanDefault` dan `siap_ujian` pada jilid baru tidak menarik catatan dari jilid lama:
- `CapaianService` akan mempertimbangkan `diselesaikan_pada` dari sesi `ujian_kenaikan` terakhir yang berstatus `lulus` untuk santri terkait.
- Catatan `capaian_harian` yang memiliki `dicatat_pada` (atau `created_at`) `<= diselesaikan_pada` diabaikan saat menghitung halaman default jilid aktif saat ini, sehingga halaman otomatis dimulai dari `posisi_awal_capaian` (halaman 1 jilid baru).
- Jika admin membatalkan kelulusan (`status = 'dibatalkan'`), catatan `capaian_harian` jilid sebelumnya otomatis aktif kembali tanpa kehilangan data.

### 3.3 Pemisahan Unit Kode (Services & Requests)
- `App\Support\UjianKonversiNilai`: class murni (tanpa dependensi DB) untuk mengonversi `salah_kefasihan`, `salah_kelancaran`, `salah_hafalan` menjadi `total_salah`, `nilai`, `huruf`, `lulus`, dan `keterangan`.
- `App\Services\UjianKenaikanService`:
  - `getSiapUjianList(User $actor, array $filters): array`
  - `getUjianList(User $actor, array $filters): array`
  - `getUjianDetail(User $actor, int $ujianId): array`
  - `submitWaliJilid(User $actor, array $payload): UjianKenaikan`
  - `submitKepala(User $actor, int $ujianId, array $payload): UjianKenaikan`
  - `cancelByAdmin(User $actor, int $ujianId, string $alasan): UjianKenaikan`
  - `getWaliHistory(int $santriId): array`
  - Seluruh operasi tulis menggunakan `DB::transaction()` + `lockForUpdate()` untuk mencegah race condition / klik ganda.
- `App\Services\UjianPushNotificationService`: mengirim Web Push langsung ke seluruh `PushSubscription` aktif milik wali santri terkait melalui `WebPushVapidService` via callback `dispatchAfterResponse` saat Kepala memvalidasi ujian (baik lulus maupun mengulang). Tidak menggunakan tabel `notifikasi_capaian` agar tidak bentrok dengan constraint `unique(santri_id, tanggal)` milik notifikasi harian.
- Form Requests:
  - `SubmitUjianWaliJilidRequest` (validasi `santri_id`, `salah_*` integer `>= 0`, serta `catatan` wajib minimal 5 karakter bila `total_salah >= 6`).
  - `SubmitUjianKepalaRequest` (validasi `salah_*` integer `>= 0`, serta `catatan` wajib minimal 5 karakter bila `total_salah >= 6`).
  - `CancelUjianRequest` (validasi `alasan_batal` wajib minimal 5 karakter).

### 3.4 Daftar Endpoint API

**Di `routes/capaian.php`** (prefix `/api/capaian`, middleware `auth:sanctum`, `reject.wali`, `feature.capaian`):
- `GET /ujian/siap` — (`admin, kepala, guru`): daftar santri siap ujian + ringkasan konfigurasi jilid yang belum diatur.
- `GET /ujian` — (`admin, kepala, guru`): daftar sesi ujian berdasarkan filter `status`, `kelas_id`, `search`.
- `GET /ujian/{id}` — (`admin, kepala, guru`): detail satu sesi ujian beserta lembar penilaian wali jilid & kepala.
- `POST /ujian/wali-jilid` — (`admin, guru`): simpan & validasi penilaian Tahap 1.
- `POST /ujian/{id}/kepala` — (`admin, kepala`): simpan & validasi penilaian Tahap 2 (+ naik jilid / lulus otomatis + push wali).
- `POST /ujian/{id}/batal` — (`admin`): batalkan sesi ujian dengan alasan wajib.

**Di `routes/wali.php`** (prefix `/api/wali`, middleware `feature.login_wali`, `auth:sanctum`, `role:wali`):
- `GET /ujian?santri_id={id}` — riwayat ujian kenaikan milik anak yang sudah diputuskan Kepala (status `lulus` atau `mengulang` dan memiliki penilaian `tahap = kepala`).

---

## 4. Desain Antarmuka (UI)

### 4.1 Navigasi & Halaman Utama (`UjianKenaikanView.vue`)
- Ditempatkan di sidebar **Capaian Belajar → Ujian Kenaikan** (`/capaian/ujian`), muncul untuk role `guru`, `kepala`, dan `admin` saat `FITUR_CAPAIAN` aktif.
- Terdiri dari 3 tab dengan counter badge:
  1. **Siap Ujian** (default untuk `guru`): daftar santri siap ujian binaan dengan tombol **"Uji Santri"**. Menampilkan banner peringatan bila ada jilid yang belum memiliki `jumlah_halaman` di Konfigurasi Capaian.
  2. **Menunggu Kepala** (default untuk `kepala`): antrean santri yang telah lulus tahap Wali Jilid, menampilkan nilai & catatan Wali Jilid, dengan tombol **"Uji & Validasi"**.
  3. **Riwayat & Analisis**: riwayat ujian (`lulus`, `mengulang`, `dibatalkan`) dengan filter jilid & status. Klik baris/kartu membuka detail perbandingan 3 kriteria (Kefasihan, Kelancaran, Materi Hafalan) antara Wali Jilid dan Kepala. Role `admin` memiliki tombol **"Batalkan"** dengan modal input alasan.
- Pada `MonitoringView.vue`: santri yang berstatus Siap Ujian menampilkan badge kecil **"Siap Ujian"** yang bisa diklik langsung ke halaman `/capaian/ujian`.

### 4.2 Modal/Drawer Form Penilaian (`UjianPenilaianModal.vue`)
- Mobile-first dengan target sentuh nyaman (minimal 44px):
  - Header info santri, jilid saat ini, target jilid tujuan (atau "Lulus TPQ / Khatam"), dan `percobaan_ke`.
  - Jika dibuka oleh Kepala: panel ringkas **Hasil Wali Jilid** (total salah, rincian 3 kriteria, nilai, catatan, nama penguji).
  - 3 kontrol **Stepper Counter (`-` / angka / `+`)** untuk **Kefasihan**, **Kelancaran**, dan **Materi Hafalan**.
  - Kartu **Pratinjau Nilai Otomatis** (live): Total Salah, Nilai Angka, Huruf (`A+`..`D`), dan badge **Lulus** (hijau) / **Tidak Lulus** (merah).
  - Textarea **Catatan Penguji**: label berubah menjadi *"Catatan Penguji (Wajib diisi karena belum lulus)"* saat `total_salah >= 6`.
  - Tombol submit dinamis:
    - Lulus Tahap 1: **"Validasi Lulus & Lanjut ke Kepala"**
    - Lulus Tahap 2: **"Validasi Lulus & Naikkan Jilid"** (atau **"Validasi Lulus TPQ / Khatam"** untuk JILID Al-Quran) dengan konfirmasi sebelum simpan.
    - Tidak Lulus: **"Simpan sebagai Mengulang"**.

### 4.3 Integrasi Portal Wali Santri (`WaliDashboardView.vue`)
- Tambah kartu **"Riwayat Ujian Kenaikan"** di bawah kartu Capaian Belajar.
- Hanya menampilkan ujian yang sudah selesai diputuskan oleh Kepala (`lulus` / `mengulang`):
  - Tanggal ujian, jilid yang diuji, nilai akhir & huruf (`85 / B+`), badge status (**Naik ke JILID 3** / **Lulus TPQ (Khatam)** / **Mengulang Ujian**).
  - Rincian kesalahan pada 3 kriteria (Kefasihan, Kelancaran, Materi Hafalan) dan catatan Kepala TPQ.
- Notifikasi push otomatis diterima orang tua saat Kepala menyelesaikan validasi.

---

## 5. Penanganan Kasus Khusus & Keamanan

| Skenario | Penanganan Sistem |
|---|---|
| Guru mencoba menguji santri dari kelas/jilid atau gender binaan lain | Ditolak server dengan HTTP `403 Forbidden`. |
| Guru mencoba memanggil endpoint validasi Kepala | Ditolak middleware `role:admin,kepala` dengan HTTP `403`. |
| Penguji mencoba memulai ujian untuk santri yang belum Siap Ujian | Ditolak server dengan HTTP `422 Unprocessable Entity`. |
| Penguji submit Tidak Lulus (`total_salah >= 6`) tanpa catatan | Ditolak validasi FormRequest dengan HTTP `422`. |
| Klik ganda / dua request validasi bersamaan | Dicegah dengan `DB::transaction()` + `lockForUpdate()` dan pengecekan ulang status sesi di dalam transaksi. |
| `JilidConfig` untuk suatu jilid belum diisi | Santri di jilid tersebut tidak ditandai Siap Ujian; UI menampilkan info peringatan agar admin melengkapi konfigurasi. |
| Santri lulus `JILID Al-Quran` (`status = lulus`) | Otomatis keluar dari daftar aktif di Monitoring, Scanner, dan generator tagihan SPP bulan berikutnya (query hanya memproses `status = 'aktif'`). |
| Wali santri mencoba melihat ujian anak lain atau ujian yang masih di tahap Wali Jilid | Server memvalidasi kepemilikan via tabel `wali_santri` (`403`) dan memfilter hanya status `lulus`/`mengulang` yang memiliki penilaian `kepala`. |

---

## 6. Rencana Pengujian (PHPUnit)

1. **Unit Test — `tests/Unit/UjianKonversiNilaiTest.php`:**
   - Memverifikasi konversi seluruh jumlah kesalahan `0, 1, 2, 3, 4, 5, 6, 7, 8, 12` menghasilkan nilai angka, huruf, dan boolean `lulus` yang tepat sesuai tabel form TPQ.
2. **Feature Test — `tests/Feature/UjianKenaikanTest.php`:**
   - Deteksi otomatis `Siap Ujian` (positif: Lancar di halaman terakhir; negatif: Kurang Lancar, Ulang, belum halaman terakhir, atau `JilidConfig` belum ada).
   - Otorisasi role: guru hanya bisa menguji kelas & gender binaan sendiri; guru ditolak di endpoint kepala; kepala tidak bisa bypass tahap wali jilid; non-admin ditolak membatalkan.
   - Validasi catatan wajib saat `total_salah >= 6` (baik tahap wali jilid maupun kepala).
   - Alur penuh JILID 1–4 lulus → `siswa.id_kelas` pindah ke jilid berikutnya, `posisi_awal_capaian` reset ke halaman 1 jilid baru, dan `CapaianService` menghitung halaman default mulai dari 1 (tidak terbawa halaman jilid lama).
   - Alur JILID Al-Quran lulus → `siswa.status` berubah menjadi `lulus` dan tidak muncul lagi di daftar aktif.
   - Alur mengulang di tahap wali jilid dan di tahap kepala → santri tetap di jilid asal, percobaan berikutnya menambah `percobaan_ke`.
   - Pembatalan oleh admin pada sesi `lulus` → `siswa.id_kelas`, `siswa.status`, dan `posisi_awal_capaian` kembali seperti sebelum lulus, dan tercatat di `activity_logs`.
   - Portal Wali (`GET /api/wali/ujian`): hanya menampilkan ujian yang sudah diputuskan kepala, tidak membocorkan tahap `menunggu_kepala` atau data santri lain.
