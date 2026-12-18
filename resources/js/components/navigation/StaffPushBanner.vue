<template>
  <div
    v-if="shouldShowBanner"
    role="region"
    aria-label="Aktivasi notifikasi push"
    class="mb-4 flex items-center justify-between gap-3 rounded-2xl border border-blue-200/80 bg-blue-50/80 px-3.5 py-2.5 text-foreground shadow-2xs dark:border-sky-500/25 dark:bg-sky-950/35 print:hidden"
  >
    <div class="flex min-w-0 items-center gap-2.5">
      <span class="flex size-8.5 shrink-0 items-center justify-center rounded-xl bg-blue-600/12 text-blue-600 dark:bg-sky-400/15 dark:text-sky-400">
        <BellRing class="size-4" />
      </span>
      <div class="min-w-0">
        <p class="truncate text-xs font-semibold text-foreground sm:text-sm">
          Aktifkan Notifikasi TPQ
        </p>
        <p v-if="isIosNeedsInstall" class="text-[11px] leading-snug text-muted-foreground">
          Di iPhone/iPad, pilih <b>Bagikan &rarr; Tambahkan ke Layar Utama</b> dulu agar notifikasi bisa aktif.
        </p>
        <p v-else-if="permissionState === 'denied'" class="text-[11px] leading-snug text-muted-foreground">
          Izin notifikasi diblokir browser. Izinkan notifikasi lewat pengaturan situs browser Anda.
        </p>
        <p v-else class="truncate text-[11px] text-muted-foreground">
          Terima pengingat mengaji, info izin santri, dan agenda terbaru langsung di HP.
        </p>
      </div>
    </div>

    <div class="flex shrink-0 items-center gap-1.5">
      <Button
        v-if="!isIosNeedsInstall && permissionState !== 'denied'"
        type="button"
        size="sm"
        class="h-8 rounded-lg bg-blue-600 px-3 text-xs font-semibold text-white hover:bg-blue-700 dark:bg-sky-500 dark:text-slate-950 dark:hover:bg-sky-600"
        :disabled="isBusy"
        @click="handleActivate"
      >
        <LoaderCircle v-if="isBusy" class="mr-1 size-3.5 animate-spin" />
        <span>{{ isBusy ? 'Memproses...' : 'Aktifkan' }}</span>
      </Button>
      <button
        type="button"
        aria-label="Tutup banner notifikasi"
        class="flex size-7 items-center justify-center rounded-lg text-muted-foreground transition-colors hover:bg-blue-100/80 hover:text-foreground dark:hover:bg-sky-900/50"
        @click="dismissBanner"
      >
        <X class="size-4" />
      </button>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { BellRing, LoaderCircle, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { useStaffPush } from '@/composables/useStaffPush';
import { useToast } from '@/composables/useToast';

const toast = useToast();
const {
  isLoaded,
  isBusy,
  serverEnabled,
  isSupported,
  isIosNeedsInstall,
  isSubscribed,
  permissionState,
  isBannerDismissed,
  subscribe,
  dismissBanner,
} = useStaffPush();

const shouldShowBanner = computed(() => {
  if (!isLoaded.value || !serverEnabled.value) return false;
  if (isSubscribed.value || isBannerDismissed.value) return false;
  return isSupported.value || isIosNeedsInstall.value;
});

async function handleActivate() {
  const result = await subscribe();
  if (result.success) {
    toast.success(result.message);
  } else {
    toast.warning(result.message);
  }
}
</script>
