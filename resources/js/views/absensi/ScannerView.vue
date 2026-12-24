<template>
  <div class="space-y-6">
    <!-- Header Halaman -->
    <div class="flex flex-col gap-2.5 sm:flex-row sm:items-center sm:justify-between pb-2 border-b">
      <div class="flex items-center gap-2">
        <h2 class="text-lg font-semibold tracking-tight text-foreground">
          Scanner
        </h2>
        <Badge variant="outline" class="font-normal text-xs text-muted-foreground">
          QR &amp; Barcode
        </Badge>
      </div>

      <!-- Jadwal Presensi Badges -->
      <div class="flex items-center gap-2 text-xs flex-wrap">
        <Badge variant="outline" class="gap-1 font-normal text-xs py-1">
          <span class="text-muted-foreground">Buka:</span>
          <strong class="font-semibold text-foreground">{{ configData.jam_masuk || '-' }}</strong>
        </Badge>
        <Badge variant="secondary" class="gap-1 font-normal text-xs py-1 border-amber-500/20 bg-amber-500/10 text-amber-700 dark:text-amber-400">
          <Clock class="size-3" />
          <span>Batas Terlambat:</span>
          <strong class="font-semibold">{{ configData.jam_terlambat || '-' }}</strong>
        </Badge>
        <Badge variant="outline" class="gap-1 font-normal text-xs py-1 border-rose-500/30 bg-rose-500/5 text-rose-700 dark:text-rose-400">
          <span class="text-muted-foreground">Tutup Scan:</span>
          <strong class="font-semibold">{{ configData.jam_tutup_scan || configData.jam_pulang || '-' }}</strong>
        </Badge>
        <!-- Status Operasional Realtime -->
        <Badge
          variant="outline"
          class="gap-1.5 font-medium text-xs py-1 transition-colors"
          :class="[scanStatusInfo.classes, configStatus === 'error' ? 'cursor-pointer hover:opacity-80' : '']"
          :title="configError || (isUsingCachedConfig ? 'Menampilkan jadwal terakhir tersimpan (belum tersinkron ulang)' : '')"
          @click="configStatus === 'error' ? loadConfig() : null"
        >
          <span class="size-2 rounded-full" :class="scanStatusInfo.dotClass"></span>
          <span>{{ scanStatusInfo.label }}</span>
        </Badge>
      </div>
    </div>

    <!-- Main Scanner Grid -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
      
      <!-- LEFT: Camera Scanner & Manual Input (7 Cols) -->
      <div class="lg:col-span-7 space-y-6">
        
        <!-- Camera Scanner Card -->
        <Card class="overflow-hidden">
          <!-- Compact Single-Row Toolbar (Sejajar & Bersih) -->
          <div class="px-3 py-2 border-b bg-muted/20 flex items-center justify-between gap-2">
            <!-- Pilihan Kamera (Depan / Belakang) -->
            <div class="relative flex-1 min-w-0 max-w-[240px] sm:max-w-xs">
              <select
                v-model="selectedCameraMode"
                class="w-full h-8 rounded-lg border border-input bg-background pl-2.5 pr-7 text-xs font-medium text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring cursor-pointer shadow-2xs appearance-none truncate"
                title="Pilih Kamera Depan atau Belakang"
                :disabled="cameraLoading"
                @change="onCameraModeChange"
              >
                <option value="environment">📷 Kamera Belakang (Utama)</option>
                <option value="user">🤳 Kamera Depan (Selfie)</option>
                <optgroup v-if="cameras.length > 1" label="Daftar Perangkat Terdeteksi">
                  <option v-for="cam in cameras" :key="cam.id" :value="cam.id">
                    {{ cam.label || 'Kamera ' + cam.id.slice(0, 5) }}
                  </option>
                </optgroup>
              </select>
              <ChevronDown class="size-3.5 opacity-50 absolute right-2 top-1/2 -translate-y-1/2 pointer-events-none" />
            </div>

            <!-- Tombol Aksi Kamera (Sejajar dengan Pilihan Kamera, Cukup Icon Saja) -->
            <div class="flex items-center gap-1.5 shrink-0">
              <!-- Tombol Tes Suara (Ting!) -->
              <Button
                type="button"
                variant="outline"
                size="sm"
                class="size-8 p-0 shrink-0 shadow-2xs text-muted-foreground hover:text-emerald-600 hover:border-emerald-500/50"
                title="Tes Suara Scan (Ting!)"
                @click="testSound"
              >
                <Volume2 class="size-4" />
                <span class="sr-only">Tes Suara Scan</span>
              </Button>

              <!-- Tombol Balik Kamera (Icon Saja) -->
              <Button
                v-if="cameraActive"
                type="button"
                variant="outline"
                size="sm"
                class="size-8 p-0 shrink-0 shadow-2xs"
                :disabled="cameraLoading"
                title="Balik Kamera (Depan / Belakang)"
                @click="flipCamera"
              >
                <SwitchCamera class="size-4" />
                <span class="sr-only">Balik Kamera</span>
              </Button>

              <!-- Tombol Matikan / Nyalakan Kamera (Icon Saja) -->
              <Button
                size="sm"
                :variant="cameraActive ? 'destructive' : 'default'"
                class="size-8 p-0 shrink-0 shadow-2xs"
                :disabled="cameraLoading"
                :title="cameraActive ? 'Matikan Kamera' : 'Nyalakan Kamera'"
                @click="toggleCamera"
              >
                <LoaderCircle v-if="cameraLoading" class="size-4 animate-spin" />
                <VideoOff v-else-if="cameraActive" class="size-4 text-destructive-foreground" />
                <Camera v-else class="size-4" />
                <span class="sr-only">{{ cameraActive ? 'Matikan Kamera' : 'Nyalakan Kamera' }}</span>
              </Button>
            </div>
          </div>

          <CardContent class="p-3">
            <!-- Video Reader Container with Overlay -->
            <div
              class="relative bg-zinc-950 rounded-xl overflow-hidden min-h-[320px] flex items-center justify-center border transition-all duration-300"
              :class="{
                'border-emerald-500 ring-4 ring-emerald-500/20': isScanSuccessFlash,
                'border-rose-500 ring-4 ring-rose-500/20': isScanErrorFlash,
                'border-border': !isScanSuccessFlash && !isScanErrorFlash
              }"
            >
              <!-- HTML5 QR Container -->
              <div id="reader" class="w-full min-h-[300px] max-w-md mx-auto"></div>

              <!-- Viewfinder Laser & Corners when active -->
              <div v-if="cameraActive && !cameraLoading" class="absolute inset-0 pointer-events-none flex items-center justify-center">
                <div class="relative size-56 border-2 border-emerald-400/50 rounded-2xl shadow-sm">
                  <!-- Corner Accents -->
                  <div class="absolute -top-1 -left-1 size-5 border-t-3 border-l-3 border-emerald-400 rounded-tl"></div>
                  <div class="absolute -top-1 -right-1 size-5 border-t-3 border-r-3 border-emerald-400 rounded-tr"></div>
                  <div class="absolute -bottom-1 -left-1 size-5 border-b-3 border-l-3 border-emerald-400 rounded-bl"></div>
                  <div class="absolute -bottom-1 -right-1 size-5 border-b-3 border-r-3 border-emerald-400 rounded-br"></div>
                  
                  <!-- Animated Scanning Laser Bar -->
                  <div class="w-full h-0.5 bg-gradient-to-r from-transparent via-emerald-400 to-transparent shadow-[0_0_10px_rgba(52,211,153,0.9)] animate-laser"></div>
                </div>
              </div>

              <!-- Loading overlay when camera is starting -->
              <div v-if="cameraLoading" class="absolute inset-0 flex flex-col items-center justify-center p-6 text-center text-zinc-300 bg-zinc-950/80 backdrop-blur-xs z-10">
                <LoaderCircle class="size-8 text-primary animate-spin mb-3" />
                <p class="text-xs font-medium">Menghubungkan Kamera...</p>
              </div>

              <!-- Standby Overlay when inactive -->
              <div v-if="!cameraActive && !cameraLoading" class="absolute inset-0 flex flex-col items-center justify-center p-6 text-center text-zinc-400 bg-zinc-950/90 backdrop-blur-xs">
                <div class="size-14 rounded-2xl bg-zinc-900 border border-zinc-800 flex items-center justify-center mb-3 text-zinc-400">
                  <Camera class="size-7" />
                </div>
                <p class="text-sm font-semibold text-zinc-200">Kamera Siap Dinyalakan</p>
                <p class="text-xs text-zinc-400 mt-1 max-w-xs">
                  Gunakan kamera ponsel atau webcam laptop untuk memindai kartu presensi santri.
                </p>
                <Button
                  size="sm"
                  class="mt-4 gap-2 text-xs"
                  :disabled="cameraLoading"
                  @click="startCamera()"
                >
                  <Camera class="size-3.5" />
                  <span>Nyalakan Kamera Sekarang</span>
                </Button>
              </div>

              <!-- Non-blocking Kiosk Status Pill (Kamera tetap menyala jernih tanpa layar hitam) -->
              <div
                v-if="isProcessing"
                class="absolute top-3 inset-x-0 mx-auto w-fit bg-zinc-950/85 border border-emerald-500/40 text-emerald-400 backdrop-blur-md px-3.5 py-1.5 rounded-full flex items-center gap-2 shadow-lg z-20 pointer-events-none transition-all duration-200"
              >
                <LoaderCircle class="size-3.5 animate-spin text-emerald-400" />
                <span class="text-[11px] font-semibold tracking-wide">Mencatat Presensi...</span>
              </div>
            </div>

            <!-- Error Alert if camera fails -->
            <div
              v-if="cameraError"
              class="mt-3 p-3.5 rounded-lg border border-destructive/30 bg-destructive/10 text-xs text-destructive flex items-start gap-2.5"
            >
              <AlertCircle class="size-4 shrink-0 mt-0.5" />
              <div class="flex-1">
                <p class="font-semibold">Kendala Kamera:</p>
                <p class="mt-0.5 text-muted-foreground">{{ cameraError }}</p>
                <div class="mt-2.5">
                  <Button
                    variant="outline"
                    size="sm"
                    class="h-7 text-xs border-destructive/40 hover:bg-destructive/10"
                    @click="startCamera()"
                  >
                    Coba Sambungkan Lagi
                  </Button>
                </div>
              </div>
            </div>
          </CardContent>
        </Card>

      </div>

      <!-- RIGHT: Last Scan Result & Scan Logs (5 Cols) -->
      <div class="lg:col-span-5 space-y-6">
        
        <!-- Live Scan Result Feedback Box -->
        <Card
          v-if="lastResult"
          class="transition-all duration-300"
          :class="{
            'border-emerald-500/50 bg-emerald-500/5': lastResult.success && lastResult.status === 'Hadir',
            'border-amber-500/50 bg-amber-500/5': lastResult.success && lastResult.status === 'Terlambat',
            'border-destructive/50 bg-destructive/5': !lastResult.success
          }"
        >
          <CardContent class="p-5">
            <div class="flex items-start gap-4">
              <div
                class="flex size-11 shrink-0 items-center justify-center rounded-xl text-white shadow-xs"
                :class="{
                  'bg-emerald-600': lastResult.success && lastResult.status === 'Hadir',
                  'bg-amber-600': lastResult.success && lastResult.status === 'Terlambat',
                  'bg-destructive': !lastResult.success
                }"
              >
                <X v-if="!lastResult.success" class="size-5" />
                <Check v-else class="size-5" />
              </div>

              <div class="min-w-0 flex-1">
                <div class="flex items-center gap-2">
                  <Badge
                    :variant="lastResult.success ? (lastResult.status === 'Terlambat' ? 'secondary' : 'default') : 'destructive'"
                    class="text-[10px] font-semibold uppercase tracking-wider"
                  >
                    {{ lastResult.success ? 'Presensi Masuk' : 'Scan Ditolak' }}
                  </Badge>
                  <span v-if="lastResult.data?.status" class="text-xs font-semibold text-foreground">
                    {{ lastResult.data.status }}
                  </span>
                </div>

                <h4 class="text-base font-semibold text-foreground mt-1.5 truncate">
                  {{ lastResult.data?.nama_lengkap || 'Gagal Memproses' }}
                </h4>
                <p class="text-xs text-muted-foreground mt-0.5">
                  {{ lastResult.message }}
                </p>

                <!-- Student Details Grid -->
                <div v-if="lastResult.data" class="grid grid-cols-2 gap-2 mt-3 pt-3 border-t text-xs">
                  <div>
                    <span class="text-[10px] text-muted-foreground block">NISN / Jilid</span>
                    <span class="font-semibold text-foreground">{{ lastResult.data.nisn }} / {{ lastResult.data.kelas || '-' }}</span>
                  </div>
                  <div>
                    <span class="text-[10px] text-muted-foreground block">Waktu Presensi</span>
                    <span class="font-semibold text-foreground">
                      {{ lastResult.data.waktu_masuk || '-' }} WIB
                    </span>
                  </div>
                </div>

                <!-- WhatsApp Notification Status Banner -->
                <div v-if="lastResult.data?.wa_status" class="mt-2.5 pt-2 border-t flex items-center justify-between gap-2 text-[11px]">
                  <div class="flex items-center gap-1.5">
                    <span
                      class="size-2 rounded-full shrink-0"
                      :class="{
                        'bg-emerald-500 animate-pulse': lastResult.data.wa_status === 'sent',
                        'bg-amber-500': lastResult.data.wa_status === 'no_phone',
                        'bg-rose-500': lastResult.data.wa_status === 'failed' || lastResult.data.wa_status === 'error',
                        'bg-muted-foreground/40': lastResult.data.wa_status === 'disabled' || lastResult.data.wa_status === 'no_token',
                      }"
                    ></span>
                    <span class="font-medium text-foreground">
                      <template v-if="lastResult.data.wa_status === 'sent'">
                        Notifikasi WA Terjadwal (Anti-Spam)
                      </template>
                      <template v-else-if="lastResult.data.wa_status === 'no_phone'">
                        No. WA Wali Belum Ada
                      </template>
                      <template v-else-if="lastResult.data.wa_status === 'disabled'">
                        Notifikasi WA Nonaktif
                      </template>
                      <template v-else>
                        WA Gateway: {{ lastResult.data.wa_status }}
                      </template>
                    </span>
                  </div>
                  <span v-if="lastResult.data.wa_target" class="font-mono text-muted-foreground text-[10px]">
                    {{ lastResult.data.wa_target }}
                  </span>
                </div>
              </div>
            </div>
          </CardContent>
        </Card>

        <!-- Recent Scans History in this Session -->
        <Card>
          <CardHeader class="pb-3 border-b">
            <div class="flex items-center justify-between">
              <CardTitle class="text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                Riwayat Scan Sesi Ini
              </CardTitle>
              <Badge variant="secondary" class="text-xs font-semibold">
                {{ scanLogs.length }} Santri
              </Badge>
            </div>
          </CardHeader>

          <CardContent class="p-0">
            <div v-if="scanLogs.length === 0" class="py-8 text-center text-xs text-muted-foreground">
              Belum ada santri yang discan pada sesi ini.
            </div>

            <div v-else class="divide-y max-h-72 overflow-y-auto px-4 py-1">
              <div
                v-for="(log, idx) in scanLogs"
                :key="idx"
                class="py-2.5 flex items-center justify-between gap-3 text-xs transition-colors hover:bg-muted/40 rounded-lg px-2"
              >
                <div class="flex items-center gap-2.5 min-w-0">
                  <span
                    class="size-2 rounded-full shrink-0"
                    :class="{
                      'bg-emerald-500': log.status === 'Hadir',
                      'bg-amber-500': log.status === 'Terlambat',
                      'bg-destructive': !log.success
                    }"
                  ></span>
                  <div class="min-w-0 truncate">
                    <div class="flex items-center gap-1.5">
                      <p class="font-medium text-foreground truncate">{{ log.nama }}</p>
                      <span
                        v-if="log.wa_status === 'sent'"
                        class="text-[9px] font-semibold text-emerald-600 dark:text-emerald-400 bg-emerald-500/10 px-1 py-0.2 rounded"
                        title="Notifikasi WA terkirim/terjadwal ke orang tua"
                      >
                        WA
                      </span>
                    </div>
                    <p class="text-[10px] text-muted-foreground">NISN: {{ log.nisn }} &bull; {{ log.kelas }}</p>
                  </div>
                </div>
                <div class="text-right shrink-0">
                  <span class="font-mono font-medium text-foreground">{{ log.waktu }}</span>
                  <span class="block text-[10px] text-muted-foreground capitalize">{{ log.status }}</span>
                </div>
              </div>
            </div>
          </CardContent>
        </Card>

      </div>

    </div>

  </div>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted, nextTick } from 'vue';
import { Html5Qrcode, Html5QrcodeSupportedFormats } from 'html5-qrcode';
import {
  Camera,
  VideoOff,
  Clock,
  ScanLine,
  Check,
  X,
  LoaderCircle,
  AlertCircle,
  ChevronDown,
  SwitchCamera,
  Volume2,
} from '@lucide/vue';
import { Card, CardHeader, CardTitle, CardDescription, CardContent } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import api from '@/services/api';
import { useAuth } from '@/composables/useAuth';
import { useToast } from '@/composables/useToast';

const { role, user, isGuru, kelasBinaan } = useAuth();
const toast = useToast();

const isProcessing = ref(false);
const cameraActive = ref(false);
const cameraLoading = ref(false);
const cameraError = ref('');
const cameras = ref([]);
const selectedCameraMode = ref('environment'); // 'environment' (belakang) | 'user' (depan) | specific deviceId

const isScanSuccessFlash = ref(false);
const isScanErrorFlash = ref(false);

const lastScannedCode = ref('');
const lastScannedTime = ref(0);
const lastResult = ref(null);
const scanLogs = ref([]);

const CONFIG_CACHE_KEY = 'scanner_last_valid_config';
const CONFIG_RETRY_DELAYS_MS = [1500, 3000];

const configStatus = ref('loading'); // 'loading' | 'ready' | 'error'
const configError = ref('');
const isUsingCachedConfig = ref(false);
const configData = ref({
  jam_masuk: '',
  jam_terlambat: '',
  jam_pulang: '',
  jam_tutup_scan: '',
});

let isScanLocked = false;
let isLoadingConfig = false;
let isUnmounted = false;
let configRetryTimer = null;
let serverTimeOffsetMs = 0;

function readCachedConfig() {
  try {
    const raw = localStorage.getItem(CONFIG_CACHE_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw);
    if (parsed && parsed.jam_masuk && (parsed.jam_tutup_scan || parsed.jam_pulang)) {
      return {
        jam_masuk: String(parsed.jam_masuk),
        jam_terlambat: String(parsed.jam_terlambat || ''),
        jam_pulang: String(parsed.jam_pulang || parsed.jam_tutup_scan),
        jam_tutup_scan: String(parsed.jam_tutup_scan || parsed.jam_pulang),
      };
    }
  } catch (e) {}
  return null;
}

function saveCachedConfig(cfg) {
  try {
    localStorage.setItem(CONFIG_CACHE_KEY, JSON.stringify({
      ...cfg,
      saved_at: Date.now(),
    }));
  } catch (e) {}
}

function getCurrentServerShort() {
  const adjusted = new Date(Date.now() + serverTimeOffsetMs);
  return `${String(adjusted.getHours()).padStart(2, '0')}:${String(adjusted.getMinutes()).padStart(2, '0')}`;
}

const scanStatusInfo = computed(() => {
  if (configStatus.value === 'loading') {
    return {
      label: 'Memuat Jadwal...',
      classes: 'border-border bg-muted/40 text-muted-foreground',
      dotClass: 'bg-muted-foreground animate-pulse',
    };
  }

  if (configStatus.value === 'error') {
    return {
      label: isUsingCachedConfig.value
        ? 'Koneksi Bermasalah (Jadwal Terakhir)'
        : 'Jadwal Gagal Dimuat • Coba Lagi',
      classes: 'border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-400',
      dotClass: 'bg-amber-500',
    };
  }

  const buka = configData.value.jam_masuk;
  const tutup = configData.value.jam_tutup_scan || configData.value.jam_pulang;
  if (!buka || !tutup) {
    return {
      label: 'Jadwal Belum Tersedia',
      classes: 'border-border bg-muted/40 text-muted-foreground',
      dotClass: 'bg-muted-foreground',
    };
  }

  const currentShort = getCurrentServerShort();

  if (currentShort < buka) {
    return {
      label: `Belum Buka (Buka ${buka})`,
      classes: 'border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-400',
      dotClass: 'bg-amber-500',
    };
  }
  if (currentShort > tutup) {
    return {
      label: `Scan Ditutup (${tutup})`,
      classes: 'border-rose-500/30 bg-rose-500/10 text-rose-700 dark:text-rose-400',
      dotClass: 'bg-rose-500',
    };
  }
  return {
    label: 'Scan Aktif',
    classes: 'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-400',
    dotClass: 'bg-emerald-500 animate-pulse',
  };
});

let html5QrCode = null;

let audioCtx = null;
let tingAudioBlobUrl = null;
let tingAudioElement = null;

// Menghasilkan audio WAV murni 16-bit PCM (Suara "TING!" lonceng kasir/scanner jernih & nyaring)
function getTingAudioElement() {
  if (!tingAudioElement && typeof window !== 'undefined') {
    try {
      if (!tingAudioBlobUrl) {
        const sampleRate = 44100;
        const duration = 0.7;
        const numSamples = Math.floor(sampleRate * duration);
        const buffer = new ArrayBuffer(44 + numSamples * 2);
        const view = new DataView(buffer);

        function writeString(offset, string) {
          for (let i = 0; i < string.length; i++) {
            view.setUint8(offset + i, string.charCodeAt(i));
          }
        }

        writeString(0, 'RIFF');
        view.setUint32(4, 36 + numSamples * 2, true);
        writeString(8, 'WAVE');
        writeString(12, 'fmt ');
        view.setUint32(16, 16, true);
        view.setUint16(20, 1, true); // PCM format
        view.setUint16(22, 1, true); // Mono
        view.setUint32(24, sampleRate, true);
        view.setUint32(28, sampleRate * 2, true);
        view.setUint16(32, 2, true);
        view.setUint16(34, 16, true);
        writeString(36, 'data');
        view.setUint32(40, numSamples * 2, true);

        for (let i = 0; i < numSamples; i++) {
          const t = i / sampleRate;
          const env = Math.exp(-t * 4.0);
          // Lonceng "TING!": Harmonik A6 (1760 Hz) + E7 (2640 Hz) + A7 (3520 Hz)
          const val = (0.58 * Math.sin(2 * Math.PI * 1760 * t) +
                       0.28 * Math.sin(2 * Math.PI * 2640 * t) +
                       0.14 * Math.sin(2 * Math.PI * 3520 * t)) * env;
          const clamped = Math.max(-1, Math.min(1, val));
          view.setInt16(44 + i * 2, clamped < 0 ? clamped * 0x8000 : clamped * 0x7FFF, true);
        }

        const blob = new Blob([buffer], { type: 'audio/wav' });
        tingAudioBlobUrl = URL.createObjectURL(blob);
      }
      tingAudioElement = new Audio(tingAudioBlobUrl);
      tingAudioElement.volume = 1.0;
    } catch (e) {
      console.warn('Gagal inisialisasi audio ting:', e);
    }
  }
  return tingAudioElement;
}

function getAudioContext() {
  if (!audioCtx) {
    const AudioContextClass = window.AudioContext || window.webkitAudioContext;
    if (AudioContextClass) {
      audioCtx = new AudioContextClass();
    }
  }
  if (audioCtx && audioCtx.state === 'suspended') {
    audioCtx.resume().catch(() => {});
  }
  return audioCtx;
}

function unlockAudio() {
  const ctx = getAudioContext();
  if (ctx && ctx.state === 'suspended') {
    ctx.resume().catch(() => {});
  }
  const audio = getTingAudioElement();
  if (audio && audio.paused) {
    audio.load();
  }
}

// Audio Synthesis & Playback (Suara "TING!" lonceng jernih saat scan berhasil)
const playSound = (isSuccess) => {
  try {
    if (isSuccess) {
      // 1. Putar melalui HTML5 Audio Element (WAV Chime)
      const audio = getTingAudioElement();
      if (audio) {
        audio.currentTime = 0;
        audio.play().catch(() => {});
      }

      // 2. Putar melalui Web Audio API Oscillator (Multi-Harmonik Lonceng)
      const ctx = getAudioContext();
      if (ctx && ctx.state === 'running') {
        const now = ctx.currentTime;
        const osc1 = ctx.createOscillator();
        const osc2 = ctx.createOscillator();
        const osc3 = ctx.createOscillator();
        const gain1 = ctx.createGain();
        const gain2 = ctx.createGain();
        const gain3 = ctx.createGain();

        osc1.type = 'sine';
        osc1.frequency.setValueAtTime(1760, now); // A6 (1760 Hz)

        osc2.type = 'sine';
        osc2.frequency.setValueAtTime(2640, now); // E7 (2640 Hz)

        osc3.type = 'sine';
        osc3.frequency.setValueAtTime(3520, now); // A7 (3520 Hz)

        gain1.gain.setValueAtTime(0.001, now);
        gain1.gain.linearRampToValueAtTime(1.95, now + 0.003);
        gain1.gain.exponentialRampToValueAtTime(0.0001, now + 0.7);

        gain2.gain.setValueAtTime(0.001, now);
        gain2.gain.linearRampToValueAtTime(0.70, now + 0.003);
        gain2.gain.exponentialRampToValueAtTime(0.0001, now + 0.5);

        gain3.gain.setValueAtTime(0.001, now);
        gain3.gain.linearRampToValueAtTime(0.50, now + 0.003);
        gain3.gain.exponentialRampToValueAtTime(0.0001, now + 0.35);

        osc1.connect(gain1);
        osc2.connect(gain2);
        osc3.connect(gain3);

        gain1.connect(ctx.destination);
        gain2.connect(ctx.destination);
        gain3.connect(ctx.destination);

        osc1.start(now);
        osc2.start(now);
        osc3.start(now);

        osc1.stop(now + 0.75);
        osc2.stop(now + 0.55);
        osc3.stop(now + 0.4);
      }
    } else {
      // Suara peringatan scan gagal / ditolak (buzz tone)
      const ctx = getAudioContext();
      if (ctx && ctx.state === 'running') {
        const now = ctx.currentTime;
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();

        osc.type = 'sawtooth';
        osc.frequency.setValueAtTime(220, now);
        osc.frequency.linearRampToValueAtTime(140, now + 0.25);

        gain.gain.setValueAtTime(0.35, now);
        gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.25);

        osc.connect(gain);
        gain.connect(ctx.destination);

        osc.start(now);
        osc.stop(now + 0.25);
      }
    }
  } catch (e) {
    console.warn('Audio playback error:', e);
  }
};

const testSound = () => {
  unlockAudio();
  playSound(true);
  toast.info('Suara scan aktif (Ting!)');
};

function extractNisn(raw) {
  if (!raw) return '';
  let str = String(raw).trim();

  if (str.startsWith('{') && str.endsWith('}')) {
    try {
      const p = JSON.parse(str);
      if (p.nisn) return String(p.nisn).trim();
      if (p.id) return String(p.id).trim();
    } catch (e) {}
  }

  if (str.includes('/')) {
    const parts = str.split('?')[0].split('/');
    const last = parts[parts.length - 1];
    if (last && /^[a-zA-Z0-9_-]+$/.test(last)) {
      return last;
    }
  }

  if (str.toLowerCase().startsWith('nisn:')) {
    return str.substring(5).trim();
  }

  return str;
}

const executeScan = async (rawCode, metode = 'qr_kamera') => {
  const nisnToScan = extractNisn(rawCode);
  if (!nisnToScan || isProcessing.value || isScanLocked) return;

  // Kunci proses dan catat cooldown di awal agar pembacaan frame berulang tidak pernah memicu request/notifikasi ganda
  isScanLocked = true;
  isProcessing.value = true;
  lastScannedCode.value = nisnToScan;
  lastScannedTime.value = Date.now();

  try {
    // Backend Laravel (Carbon Asia/Jakarta + TiDB) adalah satu-satunya sumber kebenaran validasi waktu scan
    const response = await api.post('/absensi/scan', {
      nisn: nisnToScan,
      scanner_role: role.value || 'guru',
      scanner_kelas: user.value?.nama_kelas || null,
      restrict_kelas: false,
      metode_scan: metode,
    });

    const res = response.data;
    lastResult.value = res;
    playSound(true);

    isScanSuccessFlash.value = true;
    setTimeout(() => { isScanSuccessFlash.value = false; }, 500);

    scanLogs.value.unshift({
      nama: res.data?.nama_lengkap || nisnToScan,
      nisn: res.data?.nisn || nisnToScan,
      kelas: res.data?.kelas || '-',
      waktu: new Date().toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }),
      status: res.status,
      success: true,
      wa_status: res.data?.wa_status,
      wa_target: res.data?.wa_target,
    });

    toast.success(res.message);
  } catch (err) {
    const isNetworkError = !err.response;
    const msg = isNetworkError
      ? 'Koneksi ke server gagal. Absensi belum dicatat, silakan coba scan kembali saat jaringan stabil.'
      : (err.response?.data?.message || 'Gagal memproses absensi.');
    const data = err.response?.data?.data || null;

    lastResult.value = {
      success: false,
      message: msg,
      data: data,
    };
    playSound(false);

    isScanErrorFlash.value = true;
    setTimeout(() => { isScanErrorFlash.value = false; }, 500);

    toast.error(msg);

    if (isNetworkError && configStatus.value === 'ready') {
      configStatus.value = 'error';
      configError.value = 'Koneksi ke server sempat terputus.';
      isUsingCachedConfig.value = Boolean(configData.value.jam_masuk);
    }
  } finally {
    isProcessing.value = false;
    isScanLocked = false;
  }
};

const handleCameraScan = (decodedText) => {
  if (isProcessing.value || isScanLocked) return;

  const code = extractNisn(decodedText);
  if (!code) return;

  const now = Date.now();
  // Anti double-scan untuk kartu santri yang sama (jeda 2.5 detik)
  if (code === lastScannedCode.value && (now - lastScannedTime.value) < 2500) {
    return;
  }
  // Cooldown antar kartu santri berbeda (200 ms untuk alur antrean super cepat)
  if (code !== lastScannedCode.value && (now - lastScannedTime.value) < 200) {
    return;
  }

  executeScan(code, 'qr_kamera');
};

let isStartingCamera = false;

const refreshCameraDevices = async () => {
  try {
    if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) return;
    const allDevices = await navigator.mediaDevices.enumerateDevices();
    const videoDevices = allDevices
      .filter((d) => d.kind === 'videoinput' && d.deviceId)
      .map((d, idx) => ({
        id: d.deviceId,
        label: d.label || `Kamera ${idx + 1}`,
      }));
    if (videoDevices.length > 0) {
      cameras.value = videoDevices;
    }
  } catch (e) {
    console.warn('Gagal membaca daftar perangkat kamera:', e);
  }
};

const cleanHtml5QrCode = async () => {
  let hadActiveStream = false;

  const readerEl = document.getElementById('reader');
  if (readerEl) {
    const videos = readerEl.querySelectorAll('video');
    videos.forEach((v) => {
      if (v.srcObject) {
        try {
          const tracks = v.srcObject.getTracks();
          tracks.forEach((t) => {
            t.enabled = false;
            t.stop();
          });
          v.srcObject = null;
          hadActiveStream = true;
        } catch (e) {}
      }
    });
  }

  if (html5QrCode) {
    try {
      if (html5QrCode.isScanning) {
        hadActiveStream = true;
        await html5QrCode.stop();
      }
      html5QrCode.clear();
    } catch (e) {
      console.warn('Gagal membersihkan scanner:', e);
    }
    html5QrCode = null;
  }

  if (readerEl) {
    readerEl.innerHTML = '';
  }

  // Beri jeda agar driver hardware kamera pada HP Android/iOS benar-benar melepaskan lock
  if (hadActiveStream) {
    await new Promise((resolve) => setTimeout(resolve, 300));
  }
};

const startCamera = async (forceMode = null) => {
  if (isStartingCamera) return;
  isStartingCamera = true;

  cameraError.value = '';
  cameraLoading.value = true;
  cameraActive.value = true;

  try {
    // Pastikan forceMode hanya dipakai jika benar-benar bertipe string (bukan PointerEvent dari @click)
    if (typeof forceMode === 'string' && forceMode.length > 0) {
      selectedCameraMode.value = forceMode;
    } else if (typeof selectedCameraMode.value !== 'string' || !selectedCameraMode.value) {
      selectedCameraMode.value = 'environment';
    }

    await nextTick();
    await cleanHtml5QrCode();

    if (!window.isSecureContext && location.hostname !== 'localhost' && location.hostname !== '127.0.0.1') {
      throw new Error('HTTPS_REQUIRED');
    }

    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      throw new Error('MEDIA_DEVICES_UNSUPPORTED');
    }

    // Baca daftar perangkat secara pasif (tanpa membuka stream kamera terlebih dahulu!)
    await refreshCameraDevices();

    const mode = selectedCameraMode.value || 'environment';
    const strategies = [];

    const isSpecificDevice = mode !== 'environment' && mode !== 'user';
    if (isSpecificDevice) {
      strategies.push({ name: 'specific_device_exact', camera: { deviceId: { exact: mode } } });
      strategies.push({ name: 'specific_device_id', camera: mode });
      strategies.push({ name: 'fallback_environment', camera: { facingMode: 'environment' } });
      strategies.push({ name: 'fallback_user', camera: { facingMode: 'user' } });
    } else if (mode === 'environment') {
      // 1. Prioritas utama: langsung buka facingMode 'environment' tanpa getCameras() agar tidak bentrok lock hardware
      strategies.push({ name: 'facingMode_environment', camera: { facingMode: 'environment' } });

      // 2. Jika ada daftar kamera terdeteksi, cari kamera belakang
      const backCam = cameras.value.find((c) => {
        const l = (c.label || '').toLowerCase();
        return l.includes('back') || l.includes('rear') || l.includes('environment') || l.includes('belakang') || l.includes('0, facing back');
      });
      if (backCam) {
        strategies.push({ name: 'device_back', camera: backCam.id });
      }

      // 3. Fallback ke kamera depan atau kamera pertama yang tersedia
      strategies.push({ name: 'facingMode_user_fallback', camera: { facingMode: 'user' } });
      if (cameras.value.length > 0) {
        strategies.push({ name: 'device_first_fallback', camera: cameras.value[cameras.value.length - 1].id });
      }
    } else {
      // mode === 'user' (kamera depan)
      strategies.push({ name: 'facingMode_user', camera: { facingMode: 'user' } });

      const frontCam = cameras.value.find((c) => {
        const l = (c.label || '').toLowerCase();
        return l.includes('front') || l.includes('user') || l.includes('depan') || l.includes('facing front');
      });
      if (frontCam) {
        strategies.push({ name: 'device_front', camera: frontCam.id });
      }

      strategies.push({ name: 'facingMode_environment_fallback', camera: { facingMode: 'environment' } });
      if (cameras.value.length > 0) {
        strategies.push({ name: 'device_first_fallback', camera: cameras.value[0].id });
      }
    }

    const qrConfig = {
      fps: 15,
      disableFlip: false,
    };

    let success = false;
    let lastErr = null;

    for (let i = 0; i < strategies.length; i++) {
      const strat = strategies[i];
      try {
        if (i > 0) {
          await cleanHtml5QrCode();
          await new Promise((resolve) => setTimeout(resolve, 250));
        }

        const scanner = new Html5Qrcode('reader', {
          formatsToSupport: [Html5QrcodeSupportedFormats.QR_CODE],
          verbose: false,
          experimentalFeatures: {
            useBarCodeDetectorIfSupported: true,
          },
        });

        await scanner.start(
          strat.camera,
          qrConfig,
          handleCameraScan,
          () => {}
        );

        html5QrCode = scanner;
        success = true;
        cameraActive.value = true;

        // Coba aktifkan continuous autofocus jika didukung oleh lensa kamera
        try {
          const capabilities = scanner.getRunningTrackCapabilities();
          if (capabilities && capabilities.focusMode && capabilities.focusMode.includes('continuous')) {
            await scanner.applyVideoConstraints({
              advanced: [{ focusMode: 'continuous' }],
            });
          }
        } catch (focusErr) {}

        // Perbarui daftar kamera secara pasif (tanpa memanggil Html5Qrcode.getCameras() yang membuka stream ganda!)
        await refreshCameraDevices();

        break;
      } catch (err) {
        lastErr = err;
        console.warn(`Percobaan kamera [${strat.name}] gagal:`, err);

        // Jika gagal karena izin kamera ditolak oleh pengguna, jangan ulangi strategi lain
        const errText = String(err?.message || err?.name || err || '');
        if (errText.includes('NotAllowedError') || errText.includes('Permission denied') || errText.includes('Permission dismissed')) {
          break;
        }
      }
    }

    if (!success) {
      await cleanHtml5QrCode();
      cameraActive.value = false;

      const errStr = String(lastErr?.message || lastErr?.name || lastErr || '');
      let errMsg = 'Kamera gagal diaktifkan.';

      if (errStr.includes('HTTPS_REQUIRED')) {
        errMsg = 'Akses kamera mewajibkan koneksi aman (HTTPS). Pastikan membuka website melalui https://';
      } else if (errStr.includes('MEDIA_DEVICES_UNSUPPORTED')) {
        errMsg = 'Browser ini tidak mendukung akses kamera. Silakan buka menggunakan Google Chrome atau Safari.';
      } else if (errStr.includes('NotAllowedError') || errStr.includes('Permission denied') || errStr.includes('Permission dismissed')) {
        errMsg = 'Izin kamera ditolak atau diblokir. Klik ikon gembok/pengaturan di samping alamat website (URL) di atas, lalu ubah izin Kamera menjadi "Izinkan" (Allow).';
      } else if (errStr.includes('NotFoundError') || errStr.includes('DevicesNotFoundError')) {
        errMsg = 'Perangkat kamera tidak ditemukan pada ponsel atau komputer ini.';
      } else if (errStr.includes('NotReadableError') || errStr.includes('Could not start video source') || errStr.includes('TrackStartError')) {
        errMsg = 'Kamera sedang sibuk atau digunakan oleh aplikasi lain. Tutup aplikasi kamera/WhatsApp lain, lalu tekan tombol Coba Sambungkan Lagi.';
      } else if (errStr.includes('OverconstrainedError')) {
        errMsg = 'Mode kamera yang dipilih tidak didukung oleh perangkat ini. Silakan ganti pilihan kamera depan/belakang.';
      }

      cameraError.value = errMsg;
      toast.error(errMsg);
    }
  } catch (outerErr) {
    await cleanHtml5QrCode();
    cameraActive.value = false;
    const outerStr = String(outerErr?.message || outerErr || '');
    let errMsg = 'Kamera gagal diaktifkan.';
    if (outerStr.includes('HTTPS_REQUIRED')) {
      errMsg = 'Akses kamera mewajibkan koneksi aman (HTTPS). Pastikan membuka website melalui https://';
    } else if (outerStr.includes('MEDIA_DEVICES_UNSUPPORTED')) {
      errMsg = 'Browser ini tidak mendukung akses kamera. Silakan gunakan Google Chrome atau Safari.';
    }
    cameraError.value = errMsg;
    toast.error(errMsg);
  } finally {
    cameraLoading.value = false;
    isStartingCamera = false;
  }
};

const stopCamera = async () => {
  await cleanHtml5QrCode();
  cameraActive.value = false;
};

const toggleCamera = async () => {
  if (cameraActive.value) {
    await stopCamera();
  } else {
    await startCamera();
  }
};

const onCameraModeChange = async () => {
  if (selectedCameraMode.value) {
    await startCamera(selectedCameraMode.value);
  }
};

const flipCamera = async () => {
  const newMode = selectedCameraMode.value === 'environment' ? 'user' : 'environment';
  selectedCameraMode.value = newMode;
  toast.info(newMode === 'environment' ? 'Beralih ke Kamera Belakang...' : 'Beralih ke Kamera Depan...');
  await startCamera(newMode);
};

const loadConfig = async (attempt = 0) => {
  if (isLoadingConfig || isUnmounted) return;
  isLoadingConfig = true;

  if (configRetryTimer) {
    clearTimeout(configRetryTimer);
    configRetryTimer = null;
  }

  if (attempt === 0 && configStatus.value !== 'ready') {
    configStatus.value = 'loading';
    configError.value = '';
  }

  try {
    const res = await api.get('/absensi/config', { timeout: 10000 });
    const data = res.data;
    const jamMasuk = data?.jam_masuk ? String(data.jam_masuk).trim() : '';
    const jamTutup = String(data?.jam_tutup_scan || data?.jam_pulang || '').trim();

    if (!data?.success || !jamMasuk || !jamTutup) {
      throw new Error('Respons konfigurasi jadwal tidak lengkap.');
    }

    const validConfig = {
      jam_masuk: jamMasuk,
      jam_terlambat: String(data.jam_terlambat || '').trim(),
      jam_pulang: String(data.jam_pulang || jamTutup).trim(),
      jam_tutup_scan: jamTutup,
    };

    if (data.server_date && data.server_time_short) {
      const serverTs = Date.parse(`${data.server_date}T${data.server_time_short}:00+07:00`);
      if (!Number.isNaN(serverTs)) {
        serverTimeOffsetMs = serverTs - Date.now();
      }
    }

    configData.value = validConfig;
    configStatus.value = 'ready';
    configError.value = '';
    isUsingCachedConfig.value = false;
    saveCachedConfig(validConfig);
  } catch (e) {
    const nextDelay = CONFIG_RETRY_DELAYS_MS[attempt];
    if (!isUnmounted && typeof nextDelay === 'number') {
      configRetryTimer = setTimeout(() => {
        isLoadingConfig = false;
        loadConfig(attempt + 1);
      }, nextDelay);
      return;
    }

    const cached = readCachedConfig();
    if (cached) {
      configData.value = cached;
      isUsingCachedConfig.value = true;
    } else {
      isUsingCachedConfig.value = false;
    }
    configStatus.value = 'error';
    configError.value = 'Gagal memuat jadwal dari server. Validasi tetap diproses langsung oleh server.';
  } finally {
    if (!configRetryTimer) {
      isLoadingConfig = false;
    }
  }
};

const handleOnline = () => {
  loadConfig(0);
};

onMounted(() => {
  isUnmounted = false;
  window.addEventListener('pointerdown', unlockAudio, { passive: true });
  window.addEventListener('touchstart', unlockAudio, { passive: true });
  window.addEventListener('keydown', unlockAudio, { passive: true });
  window.addEventListener('click', unlockAudio, { passive: true });
  window.addEventListener('online', handleOnline);
  loadConfig();
  startCamera();
});

onUnmounted(() => {
  isUnmounted = true;
  if (configRetryTimer) {
    clearTimeout(configRetryTimer);
    configRetryTimer = null;
  }
  window.removeEventListener('pointerdown', unlockAudio);
  window.removeEventListener('touchstart', unlockAudio);
  window.removeEventListener('keydown', unlockAudio);
  window.removeEventListener('click', unlockAudio);
  window.removeEventListener('online', handleOnline);
  stopCamera();
});
</script>

<style scoped>
@keyframes laser {
  0% { transform: translateY(0); }
  50% { transform: translateY(220px); }
  100% { transform: translateY(0); }
}
.animate-laser {
  animation: laser 2s ease-in-out infinite;
}

:deep(#reader video) {
  width: 100% !important;
  height: 100% !important;
  object-fit: cover !important;
  border-radius: 0.75rem;
}
</style>
