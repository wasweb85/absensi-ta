<template>
  <!-- Backdrop Overlay untuk Bottom Sheet Menu Lainnya -->
  <Transition
    enter-active-class="transition-opacity duration-200 ease-out"
    enter-from-class="opacity-0"
    enter-to-class="opacity-100"
    leave-active-class="transition-opacity duration-150 ease-in"
    leave-from-class="opacity-100"
    leave-to-class="opacity-0"
  >
    <div
      v-if="isMoreOpen"
      aria-hidden="true"
      class="fixed inset-0 z-[38] bg-black/40 backdrop-blur-[1px] lg:hidden print:hidden"
      @click="closeMoreSheet()"
    />
  </Transition>

  <!-- Bottom Sheet: Menu Lainnya (Dinamis dari Konfigurasi Navigasi & Izin Role) -->
  <Transition
    enter-active-class="transition-transform duration-250 ease-out"
    enter-from-class="translate-y-full"
    enter-to-class="translate-y-0"
    leave-active-class="transition-transform duration-200 ease-in"
    leave-from-class="translate-y-0"
    leave-to-class="translate-y-full"
  >
    <div
      v-if="isMoreOpen"
      ref="sheetRef"
      role="dialog"
      aria-modal="true"
      aria-label="Menu Lainnya"
      class="fixed inset-x-0 bottom-0 z-[39] mx-auto max-w-lg rounded-t-3xl border-t border-border/60 bg-white shadow-[0_-10px_40px_-10px_rgba(15,23,42,0.18)] lg:hidden print:hidden dark:bg-card dark:shadow-[0_-10px_40px_-10px_rgba(0,0,0,0.6)]"
      :class="isDraggingSheet ? '' : 'transition-transform duration-200 ease-out'"
      :style="sheetInlineStyle"
      @touchstart.passive="onSheetTouchStart"
      @touchmove="onSheetTouchMove"
      @touchend="onSheetTouchEnd"
      @touchcancel="onSheetTouchEnd"
    >
      <!-- Drag Handle Indicator -->
      <div class="flex justify-center pt-3 pb-2">
        <span class="h-1.5 w-11 rounded-full bg-muted-foreground/30" />
      </div>

      <!-- Sheet Header -->
      <div class="flex items-center justify-between px-5 pb-3 pt-0.5">
        <h2 class="text-base font-bold tracking-tight text-foreground">Menu Lainnya</h2>
        <button
          type="button"
          aria-label="Tutup Menu Lainnya"
          class="flex size-8 items-center justify-center rounded-full text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
          @click="closeMoreSheet()"
        >
          <X class="size-4.5" />
        </button>
      </div>

      <!-- Dynamic 3-Column Menu Grid -->
      <div
        class="max-h-[58vh] overflow-y-auto px-4 pt-1"
        :style="{ paddingBottom: hasElevatedCenter ? 'calc(6.25rem + env(safe-area-inset-bottom, 0px))' : 'calc(5.25rem + env(safe-area-inset-bottom, 0px))' }"
      >
        <div v-if="overflowItems.length > 0" class="grid grid-cols-3 gap-2.5 sm:gap-3">
          <router-link
            v-for="item in overflowItems"
            :key="item.to"
            :to="item.to"
            class="group flex min-h-[88px] flex-col items-center justify-center gap-2 rounded-2xl border px-2 py-3 text-center transition-all active:scale-[0.97]"
            :class="isActive(item.to)
              ? 'border-blue-200/90 bg-blue-50/90 text-blue-700 shadow-2xs dark:border-sky-400/40 dark:bg-sky-500/15 dark:text-sky-300'
              : 'border-border/45 bg-slate-50/90 text-foreground hover:bg-slate-100/90 dark:border-border/50 dark:bg-muted/35 dark:hover:bg-muted/65'"
            @click="closeMoreSheetForNavigation()"
          >
            <span
              class="flex size-10 shrink-0 items-center justify-center rounded-xl transition-transform duration-150 group-hover:scale-105"
              :class="getOverflowIconClass(item)"
            >
              <component :is="item.icon" class="size-5.5" :stroke-width="2" />
            </span>
            <span class="line-clamp-2 text-[11px] font-medium leading-tight sm:text-xs">
              {{ item.label }}
            </span>
          </router-link>
        </div>

        <div
          v-else
          class="rounded-2xl border border-dashed border-border/70 bg-muted/20 px-4 py-6 text-center text-xs text-muted-foreground"
        >
          Tidak ada menu tambahan lainnya.
        </div>
      </div>
    </div>
  </Transition>

  <!-- Fixed Bottom Navigation Bar (Maksimal 5 Posisi) -->
  <nav
    aria-label="Navigasi utama mobile"
    class="fixed inset-x-0 bottom-0 z-40 lg:hidden print:hidden will-change-transform transition-all duration-300 ease-out"
    :class="isNavVisible || isMoreOpen
      ? 'translate-y-0 opacity-100 pointer-events-auto'
      : 'translate-y-[calc(100%+2rem)] opacity-0 pointer-events-none'"
  >
    <div
      class="mx-auto max-w-lg rounded-t-2xl border-t border-border/70 bg-background/95 shadow-[0_-4px_24px_-6px_rgba(15,23,42,0.10)] backdrop-blur-md dark:bg-card/95 dark:shadow-[0_-4px_24px_-6px_rgba(0,0,0,0.45)]"
      style="padding-bottom: env(safe-area-inset-bottom, 0px);"
    >
      <div
        class="grid h-16 items-end px-1.5 pb-1.5 pt-1"
        :style="{ gridTemplateColumns: `repeat(${totalSlots}, minmax(0, 1fr))` }"
      >
        <!-- Primary Navigation Slots (Berdasarkan Role & Izin Akses) -->
        <template v-for="slot in primarySlots" :key="slot.to">
          <!-- Tombol Aksi Utama Elevated (Posisi Tengah, mis. Scan QR untuk Guru & Bendahara) -->
          <router-link
            v-if="slot.elevated"
            :to="slot.to"
            :aria-label="slot.ariaLabel || slot.label"
            class="group relative flex flex-col items-center justify-end pb-1"
            @click="closeMoreSheetForNavigation()"
          >
            <span
              class="-mt-7 mb-1 flex size-14 items-center justify-center rounded-full border-4 border-background bg-blue-600 text-white shadow-lg shadow-blue-600/30 transition-all duration-200 group-hover:bg-blue-700 group-active:scale-95 dark:border-card dark:bg-sky-500 dark:text-slate-950 dark:shadow-sky-500/25"
              :class="!isMoreOpen && isActive(slot.to) ? 'ring-2 ring-blue-500/40 dark:ring-sky-400/50 scale-[1.03]' : ''"
            >
              <component :is="slot.icon" class="size-6.5" :stroke-width="2.1" />
            </span>
            <span
              class="max-w-full truncate text-[10px] leading-tight tracking-tight"
              :class="!isMoreOpen && isActive(slot.to)
                ? 'font-semibold text-blue-600 dark:text-sky-400'
                : 'font-semibold text-foreground'"
            >
              {{ slot.label }}
            </span>
          </router-link>

          <!-- Tab Navigasi Standar -->
          <router-link
            v-else
            :to="slot.to"
            class="group relative flex h-full flex-col items-center justify-end gap-0.5 rounded-xl px-1 pb-1 transition-colors"
            :class="!isMoreOpen && isActive(slot.to)
              ? 'text-blue-600 dark:text-sky-400'
              : 'text-muted-foreground hover:text-foreground'"
            @click="closeMoreSheetForNavigation()"
          >
            <component
              :is="slot.icon"
              class="size-5 shrink-0 transition-transform duration-150 group-active:scale-95"
              :stroke-width="!isMoreOpen && isActive(slot.to) ? 2.25 : 1.85"
            />
            <span
              class="max-w-full truncate text-[10px] leading-tight tracking-tight"
              :class="!isMoreOpen && isActive(slot.to) ? 'font-semibold' : 'font-medium'"
            >
              {{ slot.label }}
            </span>
            <span
              v-if="!isMoreOpen && isActive(slot.to)"
              class="absolute bottom-0 h-0.5 w-7 rounded-full bg-blue-600 dark:bg-sky-400"
            />
          </router-link>
        </template>

        <!-- Posisi Kelima: Tombol Lainnya (Otomatis Muncul Jika Ada Menu Tambahan) -->
        <button
          v-if="showMoreButton"
          type="button"
          aria-haspopup="dialog"
          :aria-expanded="isMoreOpen"
          aria-label="Menu Lainnya"
          class="group relative flex h-full cursor-pointer flex-col items-center justify-end gap-0.5 rounded-xl px-1 pb-1 transition-colors"
          :class="isMoreTabActive
            ? 'text-blue-600 dark:text-sky-400'
            : 'text-muted-foreground hover:text-foreground'"
          @click="toggleMoreSheet"
        >
          <LayoutGrid
            class="size-5 shrink-0 transition-transform duration-150 group-active:scale-95"
            :stroke-width="isMoreTabActive ? 2.25 : 1.85"
          />
          <span
            class="max-w-full truncate text-[10px] leading-tight tracking-tight"
            :class="isMoreTabActive ? 'font-semibold' : 'font-medium'"
          >
            Lainnya
          </span>
          <span
            v-if="isMoreTabActive"
            class="absolute bottom-0 h-0.5 w-7 rounded-full bg-blue-600 dark:bg-sky-400"
          />
        </button>
      </div>
    </div>
  </nav>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import {
  Activity,
  BarChart3,
  FileText,
  Home,
  LayoutGrid,
  QrCode,
  Wallet,
  X,
} from '@lucide/vue';
import { useAuth } from '@/composables/useAuth';
import { useNavigationMenu } from '@/composables/useNavigationMenu';

const route = useRoute();
const { role } = useAuth();
const { canOpen, visibleMenuItems } = useNavigationMenu();

/**
 * Konfigurasi 4 menu utama spesifik per role (posisi ke-5 otomatis "Lainnya").
 * Setiap item tetap divalidasi terhadap izin akses router (`canOpen`),
 * dan seluruh menu terotorisasi sisanya otomatis masuk ke Bottom Sheet "Menu Lainnya".
 */
const ROLE_PRIMARY_SLOTS = {
  guru: [
    { to: '/dashboard', label: 'Beranda', icon: Home },
    { to: '/absensi/monitoring', label: 'Monitoring', icon: Activity },
    { to: '/absensi/scanner', label: 'Scan QR', ariaLabel: 'Scan QR Presensi', icon: QrCode, elevated: true },
    { to: '/absensi/rekap', label: 'Rekap', icon: BarChart3 },
  ],
  bendahara: [
    { to: '/dashboard', label: 'Beranda', icon: Home },
    { to: '/absensi/monitoring', label: 'Monitoring', icon: Activity },
    { to: '/absensi/scanner', label: 'Scan QR', ariaLabel: 'Scan QR Presensi', icon: QrCode, elevated: true },
    { to: '/spp/input-cepat', label: 'Bayar SPP', icon: Wallet },
  ],
  kepala: [
    { to: '/dashboard', label: 'Beranda', icon: Home },
    { to: '/absensi/monitoring', label: 'Monitoring', icon: Activity },
    { to: '/spp/tagihan', label: 'Tagihan', icon: FileText },
    { to: '/absensi/rekap', label: 'Rekap', icon: BarChart3 },
  ],
  sekretaris: [
    { to: '/dashboard', label: 'Beranda', icon: Home },
    { to: '/absensi/monitoring', label: 'Monitoring', icon: Activity },
    { to: '/absensi/scanner', label: 'Scan QR', ariaLabel: 'Scan QR Presensi', icon: QrCode, elevated: true },
    { to: '/spp/input-cepat', label: 'Bayar SPP', icon: Wallet },
  ],
};

const primarySlots = computed(() => {
  const configured = ROLE_PRIMARY_SLOTS[role.value] || [];
  return configured.filter((slot) => canOpen(slot.to));
});

const primaryPathSet = computed(() => new Set(primarySlots.value.map((slot) => slot.to)));

const hasElevatedCenter = computed(() => primarySlots.value.some((slot) => slot.elevated));

// Seluruh menu terotorisasi selain menu utama otomatis masuk ke Bottom Sheet Menu Lainnya
const overflowItems = computed(() =>
  visibleMenuItems.value.filter((item) => !primaryPathSet.value.has(item.to))
);

const showMoreButton = computed(() => overflowItems.value.length > 0);

const totalSlots = computed(() => primarySlots.value.length + (showMoreButton.value ? 1 : 0));

const isMoreOpen = ref(false);
const isNavVisible = ref(true);
const sheetRef = ref(null);

// State gesture swipe-down untuk menutup Bottom Sheet
const dragOffsetY = ref(0);
const isDraggingSheet = ref(false);
let touchStartY = 0;
let hasPushedHistoryMarker = false;

const TOP_ALWAYS_VISIBLE_Y = 24;
const HIDE_START_Y = 64;
const SCROLL_DELTA_THRESHOLD = 14;
const SWIPE_CLOSE_THRESHOLD = 64;

let lastScrollY = 0;
let accumulatedDelta = 0;
let rafId = null;
let isFormInputFocused = false;
let baselineViewportHeight = 0;

function isActive(path) {
  return route.path === path || route.path.startsWith(`${path}/`);
}

const isOverflowRouteActive = computed(() =>
  overflowItems.value.some((item) => isActive(item.to))
);

const isMoreTabActive = computed(() => isMoreOpen.value || isOverflowRouteActive.value);

const sheetInlineStyle = computed(() => {
  if (dragOffsetY.value <= 0) return {};
  return {
    transform: `translateY(${dragOffsetY.value}px)`,
  };
});

function getOverflowIconClass(item) {
  if (item.to.startsWith('/absensi/agenda-libur')) {
    return 'bg-blue-500/12 text-blue-600 dark:bg-blue-500/20 dark:text-sky-400';
  }
  if (item.to.startsWith('/absensi/rekap')) {
    return 'bg-indigo-500/12 text-indigo-600 dark:bg-indigo-500/20 dark:text-indigo-400';
  }
  if (item.to.startsWith('/absensi/siswa')) {
    return 'bg-cyan-500/12 text-cyan-600 dark:bg-cyan-500/20 dark:text-cyan-400';
  }
  if (item.to.startsWith('/guru')) {
    return 'bg-violet-500/12 text-violet-600 dark:bg-violet-500/20 dark:text-violet-400';
  }
  if (item.to.startsWith('/spp/tagihan')) {
    return 'bg-amber-500/15 text-amber-600 dark:bg-amber-500/20 dark:text-amber-400';
  }
  if (item.to.startsWith('/spp/riwayat')) {
    return 'bg-teal-500/12 text-teal-600 dark:bg-teal-500/20 dark:text-teal-400';
  }
  if (item.to.startsWith('/spp')) {
    return 'bg-emerald-500/12 text-emerald-600 dark:bg-emerald-500/20 dark:text-emerald-400';
  }
  if (item.to.startsWith('/capaian/ujian')) {
    return 'bg-amber-500/15 text-amber-600 dark:bg-amber-500/20 dark:text-amber-400';
  }
  if (item.to.startsWith('/capaian')) {
    return 'bg-emerald-500/12 text-emerald-600 dark:bg-emerald-500/20 dark:text-emerald-400';
  }
  if (item.to.startsWith('/wa')) {
    return 'bg-green-500/12 text-green-600 dark:bg-green-500/20 dark:text-green-400';
  }
  return 'bg-blue-500/12 text-blue-600 dark:bg-sky-500/20 dark:text-sky-400';
}

function lockBodyScroll(locked) {
  if (typeof document === 'undefined') return;
  document.body.style.overflow = locked ? 'hidden' : '';
}

function openMoreSheet() {
  if (isMoreOpen.value) return;
  isMoreOpen.value = true;
  isNavVisible.value = true;
  dragOffsetY.value = 0;
  lockBodyScroll(true);

  if (typeof window !== 'undefined' && window.history?.pushState) {
    window.history.pushState({ ...(window.history.state || {}), __mobileMoreSheet: true }, '');
    hasPushedHistoryMarker = true;
  }
}

function closeMoreSheetForNavigation() {
  if (!isMoreOpen.value) return;
  isMoreOpen.value = false;
  dragOffsetY.value = 0;
  isDraggingSheet.value = false;
  hasPushedHistoryMarker = false;
  lockBodyScroll(false);
}

function closeMoreSheet(fromPopState = false) {
  if (!isMoreOpen.value) return;
  isMoreOpen.value = false;
  dragOffsetY.value = 0;
  isDraggingSheet.value = false;
  lockBodyScroll(false);

  if (!fromPopState && hasPushedHistoryMarker && typeof window !== 'undefined') {
    hasPushedHistoryMarker = false;
    if (window.history.state?.__mobileMoreSheet) {
      window.history.back();
    }
  } else {
    hasPushedHistoryMarker = false;
  }
}

function toggleMoreSheet() {
  if (isMoreOpen.value) {
    closeMoreSheet();
  } else {
    openMoreSheet();
  }
}

function onSheetTouchStart(event) {
  if (!event.touches?.length) return;
  touchStartY = event.touches[0].clientY;
  isDraggingSheet.value = true;
  dragOffsetY.value = 0;
}

function onSheetTouchMove(event) {
  if (!isDraggingSheet.value || !event.touches?.length) return;
  const deltaY = event.touches[0].clientY - touchStartY;
  if (deltaY > 0) {
    dragOffsetY.value = Math.min(deltaY, 260);
    if (event.cancelable) {
      event.preventDefault();
    }
  } else {
    dragOffsetY.value = 0;
  }
}

function onSheetTouchEnd() {
  if (!isDraggingSheet.value) return;
  isDraggingSheet.value = false;
  if (dragOffsetY.value >= SWIPE_CLOSE_THRESHOLD) {
    closeMoreSheet();
  } else {
    dragOffsetY.value = 0;
  }
}

function onKeyDown(event) {
  if (event.key === 'Escape' && isMoreOpen.value) {
    closeMoreSheet();
  }
}

function onPopState() {
  if (isMoreOpen.value) {
    closeMoreSheet(true);
  }
}

function isEditableElement(el) {
  if (!el || el === document.body) return false;
  const tag = el.tagName?.toLowerCase();
  if (tag === 'input' || tag === 'textarea' || tag === 'select') {
    const type = el.getAttribute('type')?.toLowerCase();
    return !['button', 'submit', 'reset', 'checkbox', 'radio'].includes(type || '');
  }
  return Boolean(el.isContentEditable);
}

function isVirtualKeyboardOpen() {
  if (isFormInputFocused) return true;
  if (typeof window !== 'undefined' && window.visualViewport && baselineViewportHeight > 0) {
    const heightDrop = baselineViewportHeight - window.visualViewport.height;
    if (heightDrop > 140) return true;
  }
  return false;
}

function isDialogOpen() {
  if (isMoreOpen.value) return true;
  if (typeof document === 'undefined') return false;
  return Boolean(
    document.querySelector('[role="dialog"], [role="alertdialog"], [data-slot="dialog-content"]')
  );
}

function evaluateScroll() {
  rafId = null;
  const currentY = Math.max(0, window.scrollY || document.documentElement.scrollTop || 0);

  if (currentY <= TOP_ALWAYS_VISIBLE_Y || isVirtualKeyboardOpen() || isDialogOpen()) {
    isNavVisible.value = true;
    accumulatedDelta = 0;
    lastScrollY = currentY;
    return;
  }

  const diff = currentY - lastScrollY;
  lastScrollY = currentY;

  if ((diff > 0 && accumulatedDelta < 0) || (diff < 0 && accumulatedDelta > 0)) {
    accumulatedDelta = 0;
  }

  accumulatedDelta += diff;

  if (accumulatedDelta > SCROLL_DELTA_THRESHOLD && currentY > HIDE_START_Y) {
    isNavVisible.value = false;
    accumulatedDelta = 0;
  } else if (accumulatedDelta < -SCROLL_DELTA_THRESHOLD) {
    isNavVisible.value = true;
    accumulatedDelta = 0;
  }
}

function onScroll() {
  if (rafId !== null) return;
  rafId = window.requestAnimationFrame(evaluateScroll);
}

function onFocusIn(event) {
  if (isEditableElement(event.target)) {
    isFormInputFocused = true;
    isNavVisible.value = true;
  }
}

function onFocusOut() {
  window.setTimeout(() => {
    isFormInputFocused = isEditableElement(document.activeElement);
  }, 50);
}

function onResize() {
  if (typeof window !== 'undefined' && !isFormInputFocused) {
    baselineViewportHeight = Math.max(baselineViewportHeight, window.innerHeight || 0);
  }
  if (typeof window !== 'undefined' && window.innerWidth >= 1024 && isMoreOpen.value) {
    closeMoreSheet();
  }
}

watch(
  () => route.fullPath,
  () => {
    if (isMoreOpen.value) {
      closeMoreSheetForNavigation();
    }
    isNavVisible.value = true;
    accumulatedDelta = 0;
    lastScrollY = typeof window !== 'undefined' ? (window.scrollY || 0) : 0;
  }
);

onMounted(() => {
  lastScrollY = window.scrollY || 0;
  baselineViewportHeight = window.innerHeight || 0;
  window.addEventListener('scroll', onScroll, { passive: true });
  window.addEventListener('resize', onResize, { passive: true });
  window.addEventListener('keydown', onKeyDown);
  window.addEventListener('popstate', onPopState);
  document.addEventListener('focusin', onFocusIn, true);
  document.addEventListener('focusout', onFocusOut, true);
});

onUnmounted(() => {
  lockBodyScroll(false);
  window.removeEventListener('scroll', onScroll);
  window.removeEventListener('resize', onResize);
  window.removeEventListener('keydown', onKeyDown);
  window.removeEventListener('popstate', onPopState);
  document.removeEventListener('focusin', onFocusIn, true);
  document.removeEventListener('focusout', onFocusOut, true);
  if (rafId !== null) {
    window.cancelAnimationFrame(rafId);
    rafId = null;
  }
});
</script>
