<template>
  <div class="space-y-4 lg:space-y-6">
    <!-- Desktop Header Bar (Single Primary Scan QR Access, No Duplicates) -->
    <div class="hidden lg:flex lg:items-center lg:justify-between gap-4 pb-3 border-b border-border/70">
      <div class="min-w-0">
        <div class="flex items-center gap-2.5">
          <h2 class="text-2xl font-bold tracking-tight text-foreground">Dashboard</h2>
          <Badge
            variant="outline"
            class="inline-flex items-center gap-1.5 text-[11px] font-medium text-emerald-600 dark:text-emerald-400 px-2.5 py-0.5 border-emerald-500/25 bg-emerald-500/10"
          >
            <span class="size-1.5 rounded-full bg-emerald-500 animate-pulse" />
            <span>Live 5d</span>
          </Badge>
        </div>
        <div class="mt-1 flex items-center gap-2 text-xs text-muted-foreground">
          <Calendar class="size-3.5 text-blue-600 dark:text-sky-400" />
          <span>Hari ini, {{ formattedDate }}</span>
          <span class="inline-flex items-center gap-1 rounded-md bg-muted px-2 py-0.5 text-[11px] font-medium text-foreground/80">
            {{ formattedWeekday }}
          </span>
        </div>
      </div>

      <Button
        v-if="canScanQr && showDesktopScanButton"
        as-child
        size="sm"
        class="h-10 rounded-xl px-4 text-sm font-semibold bg-blue-600 hover:bg-blue-700 text-white shadow-xs gap-2 dark:bg-sky-500 dark:hover:bg-sky-600 dark:text-slate-950"
      >
        <router-link to="/absensi/scanner">
          <QrCode class="size-4" />
          <span>Scan QR Presensi</span>
        </router-link>
      </Button>
    </div>

    <!-- Skeleton Loading State -->
    <div v-if="isLoading && !hasDataLoaded" class="space-y-4 lg:space-y-6">
      <div class="rounded-2xl border border-border/60 bg-card p-3.5 sm:p-4 lg:border-0 lg:bg-transparent lg:p-0">
        <div class="mb-3 flex items-center justify-between lg:hidden">
          <Skeleton class="h-4 w-44 rounded-md" />
          <Skeleton class="h-6 w-16 rounded-lg" />
        </div>
        <div class="grid grid-cols-2 gap-2.5 sm:gap-3 lg:grid-cols-4 lg:gap-4">
          <Skeleton v-for="i in 4" :key="i" class="h-20 sm:h-24 w-full rounded-2xl" />
        </div>
      </div>
      <div class="grid grid-cols-1 gap-4 lg:grid-cols-12 lg:gap-6">
        <Skeleton class="h-80 rounded-2xl lg:col-span-7" />
        <Skeleton class="h-56 rounded-2xl lg:col-span-5 lg:h-80" />
      </div>
    </div>

    <!-- Main Dashboard Content -->
    <template v-else>
      <!-- Tanggal & 4 Kartu Statistik Utama -->
      <section
        aria-label="Ringkasan presensi hari ini"
        class="rounded-2xl border border-border/60 bg-card p-3.5 shadow-2xs sm:p-4 lg:border-0 lg:bg-transparent lg:p-0 lg:shadow-none"
      >
        <!-- Baris Tanggal (Mobile & Tablet; Desktop sudah ada di header atas) -->
        <div class="mb-3 flex items-center justify-between gap-2 lg:hidden">
          <div class="flex min-w-0 items-center gap-1.5 min-[360px]:gap-2">
            <span class="flex size-6.5 shrink-0 items-center justify-center rounded-lg bg-blue-50 text-blue-600 min-[360px]:size-7 dark:bg-blue-950/60 dark:text-sky-400">
              <Calendar class="size-3.5 min-[360px]:size-4" />
            </span>
            <p class="truncate text-[11px] font-medium text-foreground min-[360px]:text-xs sm:text-sm">
              Hari ini, {{ formattedDate }}
            </p>
          </div>
          <span class="inline-flex shrink-0 items-center gap-1 rounded-lg border border-border/60 bg-muted/60 px-2 py-0.5 text-[11px] font-medium text-foreground/85 min-[360px]:gap-1.5 min-[360px]:px-2.5 min-[360px]:py-1 min-[360px]:text-xs">
            <CalendarDays class="size-3 text-muted-foreground min-[360px]:size-3.5" />
            <span>{{ formattedWeekday }}</span>
          </span>
        </div>

        <!-- 4 Kartu Statistik: 2 kolom (mobile) -> 4 kolom (desktop) -->
        <div class="grid grid-cols-2 gap-2 min-[360px]:gap-2.5 sm:gap-3 lg:grid-cols-4 lg:gap-4">
          <!-- 1. Total Santri -->
          <router-link
            to="/absensi/monitoring"
            class="group flex items-center gap-2 rounded-2xl border border-blue-100/90 bg-blue-50/75 p-2.5 transition-all hover:border-blue-300/80 hover:shadow-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500/40 min-[360px]:gap-2.5 min-[360px]:p-3 sm:gap-3.5 sm:p-4 dark:border-blue-900/50 dark:bg-blue-950/30 dark:hover:border-blue-700/60"
          >
            <div class="flex size-8 shrink-0 items-center justify-center rounded-full bg-blue-100 text-blue-600 transition-transform duration-150 group-hover:scale-105 min-[360px]:size-9 sm:size-11 dark:bg-blue-900/60 dark:text-blue-300">
              <Users class="size-4 min-[360px]:size-4.5 sm:size-5" />
            </div>
            <div class="min-w-0">
              <p class="text-lg font-bold leading-tight tracking-tight text-foreground tabular-nums min-[360px]:text-xl sm:text-2xl">
                {{ safeStats.total }}
              </p>
              <p class="mt-0.5 text-[10.5px] font-medium leading-tight text-muted-foreground min-[360px]:text-[11px] sm:text-xs">
                Total Santri
              </p>
            </div>
          </router-link>

          <!-- 2. Hadir -->
          <router-link
            to="/absensi/monitoring"
            class="group flex items-center gap-2 rounded-2xl border border-emerald-100/90 bg-emerald-50/75 p-2.5 transition-all hover:border-emerald-300/80 hover:shadow-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/40 min-[360px]:gap-2.5 min-[360px]:p-3 sm:gap-3.5 sm:p-4 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:hover:border-emerald-700/60"
          >
            <div class="flex size-8 shrink-0 items-center justify-center rounded-full bg-emerald-500/15 text-emerald-600 transition-transform duration-150 group-hover:scale-105 min-[360px]:size-9 sm:size-11 dark:bg-emerald-900/60 dark:text-emerald-300">
              <span class="flex size-5.5 items-center justify-center rounded-full bg-emerald-500 text-white min-[360px]:size-6 sm:size-7">
                <Check class="size-3 min-[360px]:size-3.5 sm:size-4" :stroke-width="2.75" />
              </span>
            </div>
            <div class="min-w-0">
              <p class="text-lg font-bold leading-tight tracking-tight text-foreground tabular-nums min-[360px]:text-xl sm:text-2xl">
                {{ safeStats.hadir }}
              </p>
              <p class="mt-0.5 text-[10.5px] font-medium leading-tight text-muted-foreground min-[360px]:text-[11px] sm:text-xs">
                Hadir
              </p>
            </div>
          </router-link>

          <!-- 3. Izin / Sakit -->
          <router-link
            to="/absensi/monitoring"
            class="group flex items-center gap-2 rounded-2xl border border-amber-100/90 bg-amber-50/80 p-2.5 transition-all hover:border-amber-300/80 hover:shadow-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-500/40 min-[360px]:gap-2.5 min-[360px]:p-3 sm:gap-3.5 sm:p-4 dark:border-amber-900/50 dark:bg-amber-950/30 dark:hover:border-amber-700/60"
          >
            <div class="flex size-8 shrink-0 items-center justify-center rounded-full bg-amber-500/15 text-amber-600 transition-transform duration-150 group-hover:scale-105 min-[360px]:size-9 sm:size-11 dark:bg-amber-900/60 dark:text-amber-300">
              <span class="flex size-5.5 items-center justify-center rounded-full bg-amber-500 text-white min-[360px]:size-6 sm:size-7">
                <Plus class="size-3 min-[360px]:size-3.5 sm:size-4" :stroke-width="2.75" />
              </span>
            </div>
            <div class="min-w-0">
              <p class="text-lg font-bold leading-tight tracking-tight text-foreground tabular-nums min-[360px]:text-xl sm:text-2xl">
                {{ izinSakitCount }}
              </p>
              <p class="mt-0.5 text-[10.5px] font-medium leading-tight text-muted-foreground min-[360px]:text-[11px] sm:text-xs">
                Izin / Sakit
              </p>
            </div>
          </router-link>

          <!-- 4. Belum Presensi -->
          <router-link
            to="/absensi/monitoring"
            class="group flex items-center gap-2 rounded-2xl border border-rose-100/90 bg-rose-50/75 p-2.5 transition-all hover:border-rose-300/80 hover:shadow-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-500/40 min-[360px]:gap-2.5 min-[360px]:p-3 sm:gap-3.5 sm:p-4 dark:border-rose-900/50 dark:bg-rose-950/30 dark:hover:border-rose-700/60"
          >
            <div class="flex size-8 shrink-0 items-center justify-center rounded-full bg-rose-500/15 text-rose-600 transition-transform duration-150 group-hover:scale-105 min-[360px]:size-9 sm:size-11 dark:bg-rose-900/60 dark:text-rose-300">
              <span class="flex size-5.5 items-center justify-center rounded-full bg-rose-500 text-white min-[360px]:size-6 sm:size-7">
                <AlertCircle class="size-3 min-[360px]:size-3.5 sm:size-4" :stroke-width="2.5" />
              </span>
            </div>
            <div class="min-w-0">
              <p class="text-lg font-bold leading-tight tracking-tight text-foreground tabular-nums min-[360px]:text-xl sm:text-2xl">
                {{ safeStats.belum_absen }}
              </p>
              <p class="mt-0.5 text-[10.5px] font-medium leading-tight text-muted-foreground min-[360px]:text-[11px] sm:text-xs">
                Belum Presensi
              </p>
            </div>
          </router-link>
        </div>
      </section>

      <!-- Slot Tambahan Tepat di Bawah Statistik Presensi (mis. Ringkasan SPP Bendahara) -->
      <slot name="after-stats" />

      <!-- Rasio Presensi (Donut Chart) & Agenda Libur -->
      <div class="grid grid-cols-1 gap-4 lg:grid-cols-12 lg:gap-6">
        <!-- Rasio Presensi Donut Chart -->
        <section
          aria-label="Rasio presensi"
          class="flex flex-col justify-between rounded-2xl border border-border/60 bg-card p-4 shadow-2xs sm:p-5 lg:col-span-7"
        >
          <div class="flex items-start justify-between gap-3">
            <div class="flex min-w-0 items-center gap-2.5">
              <span class="flex size-8 shrink-0 items-center justify-center rounded-xl bg-emerald-500/10 text-emerald-600 dark:text-emerald-400">
                <Target class="size-4.5" />
              </span>
              <div class="min-w-0">
                <h3 class="truncate text-sm font-semibold text-foreground sm:text-base">
                  Rasio Presensi {{ displayKelasLabel }}
                </h3>
                <p class="hidden text-xs text-muted-foreground sm:block">
                  Distribusi status presensi santri hari ini
                </p>
              </div>
            </div>
            <Badge
              variant="secondary"
              class="hidden shrink-0 rounded-lg px-2.5 py-1 text-xs font-medium tabular-nums sm:inline-flex"
            >
              {{ recordedCount }}/{{ safeStats.total }} Tercatat
            </Badge>
          </div>

          <div class="my-5 flex flex-col items-center justify-center gap-5 sm:my-6 lg:flex-row lg:gap-8">
            <!-- SVG Donut Chart -->
            <div class="relative flex size-44 shrink-0 items-center justify-center sm:size-48">
              <svg
                viewBox="0 0 160 160"
                class="size-full -rotate-90"
                role="img"
                :aria-label="`Grafik rasio presensi ${displayKelasLabel}: ${safeStats.total} santri`"
              >
                <!-- Ring latar belakang (merepresentasikan total atau kondisi nol) -->
                <circle
                  cx="80"
                  cy="80"
                  :r="DONUT_RADIUS"
                  fill="none"
                  class="stroke-muted/75 dark:stroke-muted/45"
                  stroke-width="20"
                />

                <!-- Segmen kategori tercatat -->
                <circle
                  v-for="seg in donutSegments"
                  :key="seg.key"
                  cx="80"
                  cy="80"
                  :r="DONUT_RADIUS"
                  fill="none"
                  :stroke="seg.color"
                  stroke-width="20"
                  :stroke-dasharray="`${seg.dash} ${DONUT_CIRCUMFERENCE}`"
                  :stroke-dashoffset="-seg.offset"
                  class="transition-all duration-500 ease-out"
                >
                  <title>{{ seg.label }}: {{ seg.count }} santri ({{ seg.percent }}%)</title>
                </circle>
              </svg>

              <!-- Label Tengah Donut -->
              <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center px-5 text-center">
                <span class="text-lg font-bold leading-tight tracking-tight text-foreground tabular-nums sm:text-xl">
                  {{ safeStats.total }} Santri
                </span>
                <span
                  v-if="safeStats.total === 0"
                  class="mt-0.5 text-[11px] font-medium text-muted-foreground"
                >
                  Belum ada data
                </span>
                <span
                  v-else-if="recordedCount === 0"
                  class="mt-0.5 text-[11px] font-medium text-muted-foreground"
                >
                  Belum tercatat
                </span>
                <span
                  v-else
                  class="mt-0.5 text-[11px] font-medium text-emerald-600 dark:text-emerald-400 tabular-nums"
                >
                  {{ presentPercentage }}% hadir
                </span>
              </div>
            </div>

            <!-- Legenda 4 Kategori (Hadir, Terlambat, Izin/Sakit, Alpa) -->
            <div class="w-full max-w-xs lg:max-w-sm">
              <div class="grid grid-cols-2 gap-x-4 gap-y-2.5 lg:gap-3">
                <div
                  v-for="item in legendItems"
                  :key="item.key"
                  class="flex items-center justify-between gap-2 rounded-xl px-2 py-1.5 lg:border lg:border-border/60 lg:bg-muted/20 lg:px-3 lg:py-2.5"
                >
                  <div class="flex min-w-0 items-center gap-2">
                    <span
                      class="size-2.5 shrink-0 rounded-full"
                      :style="{ backgroundColor: item.color }"
                    />
                    <span class="truncate text-xs font-medium text-muted-foreground">
                      {{ item.label }}
                      <span class="font-semibold text-foreground lg:hidden">({{ item.count }})</span>
                    </span>
                  </div>
                  <div class="hidden shrink-0 items-baseline gap-1 lg:flex">
                    <span class="text-sm font-bold text-foreground tabular-nums">{{ item.count }}</span>
                    <span class="text-[11px] text-muted-foreground tabular-nums">{{ item.percent }}%</span>
                  </div>
                </div>
              </div>

              <!-- Penjelasan status Belum Presensi agar tidak dianggap Alpa -->
              <p
                v-if="safeStats.total > 0 && recordedCount === 0"
                class="mt-3 text-center text-xs text-muted-foreground lg:text-left"
              >
                Belum ada presensi tercatat hari ini. Seluruh {{ safeStats.belum_absen }} santri berstatus belum presensi.
              </p>
              <p
                v-else-if="safeStats.belum_absen > 0"
                class="mt-3 text-center text-xs text-muted-foreground lg:text-left"
              >
                <span class="font-medium text-foreground">{{ safeStats.belum_absen }} santri</span> belum presensi (terpisah dari Alpa).
              </p>
            </div>
          </div>
        </section>

        <!-- Agenda & Libur -->
        <section
          aria-label="Agenda dan hari libur"
          class="flex flex-col rounded-2xl border border-border/60 bg-card p-4 shadow-2xs sm:p-5 lg:col-span-5"
        >
          <div class="mb-3.5 flex items-center justify-between gap-2">
            <div class="flex min-w-0 items-center gap-2.5">
              <span class="flex size-8 shrink-0 items-center justify-center rounded-xl bg-blue-500/10 text-blue-600 dark:text-sky-400">
                <CalendarDays class="size-4.5" />
              </span>
              <h3 class="truncate text-sm font-semibold text-foreground sm:text-base">
                Agenda &amp; Libur
              </h3>
            </div>
            <router-link
              to="/absensi/agenda-libur"
              class="inline-flex shrink-0 items-center gap-0.5 text-xs font-semibold text-emerald-600 transition-colors hover:text-emerald-700 dark:text-emerald-400 dark:hover:text-emerald-300 sm:text-sm"
            >
              <span>Lihat Semua</span>
              <ChevronRight class="size-4" />
            </router-link>
          </div>

          <!-- Daftar Agenda / Hari Libur Aktual dari Database -->
          <div v-if="displayedAgendaItems.length > 0" class="flex-1 space-y-2.5">
            <router-link
              v-for="item in displayedAgendaItems"
              :key="item.id"
              to="/absensi/agenda-libur"
              class="group flex items-center justify-between gap-3 rounded-xl border border-border/60 bg-muted/20 p-3 transition-all hover:border-border hover:bg-muted/40"
            >
              <div class="flex min-w-0 items-center gap-3">
                <span
                  class="flex size-10 shrink-0 items-center justify-center rounded-xl"
                  :class="item.type === 'libur'
                    ? 'bg-rose-500/10 text-rose-600 dark:text-rose-400'
                    : 'bg-amber-500/15 text-amber-600 dark:text-amber-400'"
                >
                  <CalendarOff v-if="item.type === 'libur'" class="size-5" />
                  <Calendar v-else class="size-5" />
                </span>
                <div class="min-w-0">
                  <p class="truncate text-sm font-semibold text-foreground group-hover:text-primary transition-colors">
                    {{ item.title }}
                  </p>
                  <p class="mt-0.5 truncate text-xs text-muted-foreground">
                    {{ item.description }}
                  </p>
                </div>
              </div>

              <span
                class="shrink-0 rounded-lg px-2.5 py-1 text-xs font-semibold tabular-nums whitespace-nowrap"
                :class="item.type === 'libur'
                  ? 'bg-rose-50 text-rose-700 dark:bg-rose-950/60 dark:text-rose-300'
                  : 'bg-blue-50 text-slate-700 dark:bg-blue-950/60 dark:text-blue-200'"
              >
                {{ item.dateLabel }}
              </span>
            </router-link>
          </div>

          <!-- Empty State Informatif (Tanpa Data Dummy) -->
          <div
            v-else
            class="flex flex-1 flex-col items-center justify-center rounded-xl border border-dashed border-border/70 bg-muted/15 px-4 py-7 text-center"
          >
            <span class="mb-2 flex size-10 items-center justify-center rounded-full bg-muted text-muted-foreground">
              <CalendarDays class="size-5" />
            </span>
            <p class="text-sm font-medium text-foreground">Belum ada agenda terjadwal</p>
            <p class="mt-0.5 text-xs text-muted-foreground">
              Jadwal kegiatan dan hari libur TPQ akan tampil otomatis di sini.
            </p>
          </div>
        </section>
      </div>

      <!-- Slot Konten Lanjutan di Bawah Rasio Presensi & Agenda (mis. Panel Keuangan Bendahara) -->
      <slot name="below-main" />
    </template>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import {
  AlertCircle,
  Calendar,
  CalendarDays,
  CalendarOff,
  Check,
  ChevronRight,
  Plus,
  QrCode,
  Target,
  Users,
} from '@lucide/vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';

const props = defineProps({
  stats: {
    type: Object,
    default: () => ({
      total: 0,
      hadir: 0,
      terlambat: 0,
      izin: 0,
      sakit: 0,
      alpa: 0,
      belum_absen: 0,
    }),
  },
  kelasLabel: {
    type: String,
    default: 'Jilid',
  },
  agendas: {
    type: Array,
    default: () => [],
  },
  holidays: {
    type: Array,
    default: () => [],
  },
  isLoading: {
    type: Boolean,
    default: false,
  },
  hasDataLoaded: {
    type: Boolean,
    default: false,
  },
  canScanQr: {
    type: Boolean,
    default: true,
  },
  showDesktopScanButton: {
    type: Boolean,
    default: true,
  },
});

const DONUT_RADIUS = 58;
const DONUT_CIRCUMFERENCE = Number((2 * Math.PI * DONUT_RADIUS).toFixed(2));

const todayDate = computed(() => new Date());

const formattedDate = computed(() =>
  new Intl.DateTimeFormat('id-ID', {
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  }).format(todayDate.value)
);

const formattedWeekday = computed(() =>
  new Intl.DateTimeFormat('id-ID', { weekday: 'long' }).format(todayDate.value)
);

const displayKelasLabel = computed(() => props.kelasLabel?.trim() || 'Jilid');

const safeStats = computed(() => ({
  total: Number(props.stats?.total) || 0,
  hadir: Number(props.stats?.hadir) || 0,
  terlambat: Number(props.stats?.terlambat) || 0,
  izin: Number(props.stats?.izin) || 0,
  sakit: Number(props.stats?.sakit) || 0,
  alpa: Number(props.stats?.alpa) || 0,
  belum_absen: Number(props.stats?.belum_absen) || 0,
}));

const izinSakitCount = computed(() => safeStats.value.izin + safeStats.value.sakit);

const recordedCount = computed(
  () =>
    safeStats.value.hadir +
    safeStats.value.terlambat +
    izinSakitCount.value +
    safeStats.value.alpa
);

function calcPercent(count) {
  if (safeStats.value.total <= 0) return 0;
  return Math.round((count / safeStats.value.total) * 100);
}

const presentPercentage = computed(() =>
  calcPercent(safeStats.value.hadir + safeStats.value.terlambat)
);

const legendItems = computed(() => [
  {
    key: 'hadir',
    label: 'Hadir',
    count: safeStats.value.hadir,
    percent: calcPercent(safeStats.value.hadir),
    color: '#10b981',
  },
  {
    key: 'terlambat',
    label: 'Terlambat',
    count: safeStats.value.terlambat,
    percent: calcPercent(safeStats.value.terlambat),
    color: '#f97316',
  },
  {
    key: 'izin_sakit',
    label: 'Izin / Sakit',
    count: izinSakitCount.value,
    percent: calcPercent(izinSakitCount.value),
    color: '#3b82f6',
  },
  {
    key: 'alpa',
    label: 'Alpa',
    count: safeStats.value.alpa,
    percent: calcPercent(safeStats.value.alpa),
    color: '#f43f5e',
  },
]);

const donutSegments = computed(() => {
  const total = safeStats.value.total;
  if (total <= 0 || recordedCount.value <= 0) return [];

  const activeItems = legendItems.value.filter((item) => item.count > 0);
  if (activeItems.length === 0) return [];

  const needsGap = activeItems.length > 1 || recordedCount.value < total;
  const gapSize = needsGap ? 2.5 : 0;

  let accumulatedOffset = 0;

  return activeItems.map((item) => {
    const rawDash = (item.count / total) * DONUT_CIRCUMFERENCE;
    const visualDash = gapSize > 0 && rawDash > gapSize + 2
      ? Number((rawDash - gapSize).toFixed(2))
      : Number(rawDash.toFixed(2));

    const segment = {
      ...item,
      dash: visualDash,
      offset: Number(accumulatedOffset.toFixed(2)),
    };

    accumulatedOffset += rawDash;
    return segment;
  });
});

function formatShortDate(dateStr) {
  if (!dateStr) return '-';
  const parsed = new Date(`${String(dateStr).slice(0, 10)}T00:00:00`);
  if (Number.isNaN(parsed.getTime())) return String(dateStr).slice(0, 10);
  return new Intl.DateTimeFormat('id-ID', {
    day: 'numeric',
    month: 'short',
  }).format(parsed);
}

function formatDateRangeLabel(startStr, endStr) {
  const start = String(startStr || '').slice(0, 10);
  const end = String(endStr || startStr || '').slice(0, 10);
  if (!start) return '-';
  if (!end || start === end) return formatShortDate(start);

  const sDate = new Date(`${start}T00:00:00`);
  const eDate = new Date(`${end}T00:00:00`);
  if (Number.isNaN(sDate.getTime()) || Number.isNaN(eDate.getTime())) {
    return formatShortDate(start);
  }

  if (sDate.getMonth() === eDate.getMonth() && sDate.getFullYear() === eDate.getFullYear()) {
    const monthShort = new Intl.DateTimeFormat('id-ID', { month: 'short' }).format(sDate);
    return `${sDate.getDate()}–${eDate.getDate()} ${monthShort}`;
  }
  return `${formatShortDate(start)} – ${formatShortDate(end)}`;
}

const displayedAgendaItems = computed(() => {
  const now = new Date();
  const todayYmd = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;

  const normalized = [
    ...(props.agendas || []).map((a) => ({
      id: `agenda-${a.id}`,
      type: 'agenda',
      title: a.judul || 'Agenda TPQ',
      description: a.keterangan?.trim() || (a.kategori ? `Kategori: ${a.kategori}` : 'Agenda kegiatan TPQ'),
      startDate: String(a.tanggal || '').slice(0, 10),
      endDate: String(a.tanggal_selesai || a.tanggal || '').slice(0, 10),
      dateLabel: formatDateRangeLabel(a.tanggal, a.tanggal_selesai),
    })),
    ...(props.holidays || []).map((h) => ({
      id: `libur-${h.id}`,
      type: 'libur',
      title: h.keterangan || 'Hari Libur TPQ',
      description: 'Hari libur / kegiatan belajar ditiadakan',
      startDate: String(h.tanggal_mulai || '').slice(0, 10),
      endDate: String(h.tanggal_selesai || h.tanggal_mulai || '').slice(0, 10),
      dateLabel: formatDateRangeLabel(h.tanggal_mulai, h.tanggal_selesai),
    })),
  ].filter((item) => item.startDate);

  if (normalized.length === 0) return [];

  // Prioritaskan agenda/libur hari ini & mendatang (terdekat lebih dulu)
  const upcoming = normalized
    .filter((item) => item.endDate >= todayYmd)
    .sort((a, b) => a.startDate.localeCompare(b.startDate));

  if (upcoming.length > 0) {
    return upcoming.slice(0, 3);
  }

  // Jika belum ada agenda mendatang, tampilkan yang terbaru
  return [...normalized]
    .sort((a, b) => b.startDate.localeCompare(a.startDate))
    .slice(0, 3);
});
</script>
