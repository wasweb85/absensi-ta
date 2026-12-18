<template>
  <div class="min-h-screen bg-muted/40 font-sans text-foreground antialiased print:bg-white print:text-black">
    <aside class="fixed inset-y-0 left-0 z-30 hidden w-64 border-r border-sidebar-border lg:block print:hidden">
      <AppSidebar />
    </aside>

    <Sheet v-if="!usesMobileBottomNav" v-model:open="mobileMenuOpen">
      <SheetContent side="left" class="w-72 gap-0 p-0 sm:max-w-72 print:hidden">
        <SheetTitle class="sr-only">Menu navigasi</SheetTitle>
        <SheetDescription class="sr-only">Daftar halaman aplikasi</SheetDescription>
        <AppSidebar @navigate="mobileMenuOpen = false" />
      </SheetContent>
    </Sheet>

    <div class="flex min-h-screen min-w-0 flex-col lg:pl-64 print:pl-0">
      <header
        class="sticky top-0 z-20 flex h-16 items-center border-b bg-background/90 backdrop-blur-md print:hidden"
        :class="usesMobileBottomNav ? 'gap-2 px-3 sm:gap-3 sm:px-6' : 'gap-3 px-4 sm:px-6'"
      >
        <template v-if="usesMobileBottomNav">
          <!-- Brand Header Mobile untuk Role dengan Bottom Navigation (Guru, Bendahara, Kepala, Sekretaris) -->
          <router-link to="/dashboard" class="flex min-w-0 flex-1 items-center gap-2 sm:gap-2.5 lg:hidden">
            <div class="flex size-8.5 shrink-0 items-center justify-center overflow-hidden rounded-full border border-border/60 bg-background shadow-2xs min-[360px]:size-9 sm:size-10">
              <img v-if="appLogo" :src="appLogo" :alt="appName || 'Logo TPQ'" class="size-full object-cover" />
              <QrCode v-else class="size-4.5 text-primary sm:size-5" />
            </div>
            <div class="min-w-0 leading-tight">
              <p class="truncate text-[13px] font-bold tracking-tight text-foreground min-[360px]:text-sm sm:text-base">
                {{ appName || "TPQ Nurul Mun'im" }}
              </p>
              <p class="truncate text-[10px] text-muted-foreground min-[360px]:text-[11px]">
                Presensi QR &amp; Notifikasi WA
              </p>
            </div>
          </router-link>

          <!-- Spacer / Info Ringkas Desktop Role Guru -->
          <div class="hidden min-w-0 flex-1 items-center lg:flex">
            <p class="flex items-center gap-1.5 text-xs text-muted-foreground tabular-nums">
              <Clock class="size-3.5" />
              <span>{{ serverClock }} WIB</span>
            </p>
          </div>

          <Button
            v-if="isInstallable && !isInstalled"
            variant="outline"
            size="sm"
            class="hidden h-8 gap-1.5 px-2.5 text-xs border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-400 hover:bg-emerald-500/20 shadow-2xs sm:inline-flex"
            title="Install Aplikasi ke Layar Utama"
            @click="installApp"
          >
            <Download class="size-3.5" />
            <span class="font-semibold">Install App</span>
          </Button>

          <Button
            variant="ghost"
            size="icon"
            class="size-9 shrink-0 rounded-full bg-muted/60 hover:bg-muted lg:bg-transparent"
            :aria-label="isDark ? 'Ganti ke tema terang' : 'Ganti ke tema gelap'"
            title="Ganti Tema Gelap/Terang"
            @click="toggleDarkMode"
          >
            <Sun v-if="isDark" class="size-4.5" />
            <Moon v-else class="size-4.5" />
          </Button>

          <DropdownMenu>
            <DropdownMenuTrigger as-child>
              <Button
                variant="ghost"
                class="size-9 shrink-0 rounded-full p-0 hover:bg-muted/70 lg:h-10 lg:w-auto lg:gap-2 lg:px-2"
                aria-label="Menu pengguna"
              >
                <Avatar class="size-8 shrink-0">
                  <AvatarFallback class="bg-emerald-500/15 text-xs font-semibold text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300">
                    {{ userInitial }}
                  </AvatarFallback>
                </Avatar>
                <span class="hidden max-w-44 truncate text-sm font-medium text-foreground lg:inline">
                  {{ user?.name }}
                </span>
                <ChevronDown class="hidden size-3.5 shrink-0 text-muted-foreground lg:block" />
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" class="w-60">
              <DropdownMenuLabel class="font-normal">
                <p class="truncate text-sm font-medium text-foreground">{{ user?.name || 'User' }}</p>
                <p class="truncate text-xs text-muted-foreground">
                  {{ roleLabel }}<template v-if="user?.nama_kelas"> &bull; Wali {{ user.nama_kelas }}</template>
                </p>
              </DropdownMenuLabel>
              <template v-if="pushServerEnabled">
                <DropdownMenuSeparator />
                <DropdownMenuItem :disabled="pushBusy" @select.prevent="handleTogglePush">
                  <BellOff v-if="pushSubscribed" class="text-muted-foreground" />
                  <BellRing v-else class="text-blue-600 dark:text-sky-400" />
                  <span>{{ pushSubscribed ? 'Matikan Notifikasi Push' : 'Aktifkan Notifikasi Push' }}</span>
                </DropdownMenuItem>
                <DropdownMenuItem v-if="pushSubscribed" :disabled="pushSendingTest" @select.prevent="handleSendTestPush">
                  <Send class="text-emerald-600 dark:text-emerald-400" />
                  <span>{{ pushSendingTest ? 'Mengirim Tes...' : 'Kirim Tes Notifikasi' }}</span>
                </DropdownMenuItem>
              </template>
              <DropdownMenuSeparator />
              <DropdownMenuItem variant="destructive" @select="logout">
                <LogOut />
                Keluar (Logout)
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
        </template>

        <template v-else>
          <Button variant="ghost" size="icon" class="lg:hidden" aria-label="Buka menu" @click="mobileMenuOpen = true">
            <Menu />
          </Button>

          <div class="min-w-0 flex-1">
            <p class="flex items-center gap-1.5 text-xs text-muted-foreground tabular-nums">
              <Clock class="size-3.5" />
              <span>{{ serverClock }} WIB</span>
            </p>
          </div>

          <!-- Tombol Install PWA di Topbar Header -->
          <Button
            v-if="isInstallable && !isInstalled"
            variant="outline"
            size="sm"
            class="h-8 gap-1.5 px-2.5 text-xs border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-400 hover:bg-emerald-500/20 shadow-2xs"
            title="Install Aplikasi ke Layar Utama"
            @click="installApp"
          >
            <Download class="size-3.5" />
            <span class="hidden sm:inline font-semibold">Install App</span>
          </Button>

          <Button
            variant="ghost"
            size="icon"
            :aria-label="isDark ? 'Ganti ke tema terang' : 'Ganti ke tema gelap'"
            title="Ganti Tema Gelap/Terang"
            @click="toggleDarkMode"
          >
            <Sun v-if="isDark" />
            <Moon v-else />
          </Button>

          <DropdownMenu>
            <DropdownMenuTrigger as-child>
              <Button variant="ghost" class="h-10 gap-2 px-2" aria-label="Menu pengguna">
                <Avatar class="size-8">
                  <AvatarFallback class="bg-primary/10 text-xs font-semibold text-primary">
                    {{ userInitial }}
                  </AvatarFallback>
                </Avatar>
                <span class="hidden max-w-40 truncate text-sm font-medium md:inline">{{ user?.name }}</span>
                <ChevronsUpDown class="hidden text-muted-foreground md:block" />
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" class="w-60">
              <DropdownMenuLabel class="font-normal">
                <p class="truncate text-sm font-medium text-foreground">{{ user?.name || 'User' }}</p>
                <p class="truncate text-xs text-muted-foreground">
                  {{ roleLabel }}<template v-if="user?.nama_kelas"> &bull; Wali {{ user.nama_kelas }}</template>
                </p>
              </DropdownMenuLabel>
              <template v-if="pushServerEnabled">
                <DropdownMenuSeparator />
                <DropdownMenuItem :disabled="pushBusy" @select.prevent="handleTogglePush">
                  <BellOff v-if="pushSubscribed" class="text-muted-foreground" />
                  <BellRing v-else class="text-blue-600 dark:text-sky-400" />
                  <span>{{ pushSubscribed ? 'Matikan Notifikasi Push' : 'Aktifkan Notifikasi Push' }}</span>
                </DropdownMenuItem>
                <DropdownMenuItem v-if="pushSubscribed" :disabled="pushSendingTest" @select.prevent="handleSendTestPush">
                  <Send class="text-emerald-600 dark:text-emerald-400" />
                  <span>{{ pushSendingTest ? 'Mengirim Tes...' : 'Kirim Tes Notifikasi' }}</span>
                </DropdownMenuItem>
              </template>
              <DropdownMenuSeparator />
              <DropdownMenuItem variant="destructive" @select="logout">
                <LogOut />
                Keluar (Logout)
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
        </template>
      </header>

      <main
        class="flex-1 overflow-x-clip px-4 pt-2.5 sm:px-6 lg:px-8 print:p-0 print:overflow-visible"
        :class="usesMobileBottomNav ? 'pt-3.5 pb-24 lg:pt-4 lg:pb-6' : 'pb-6'"
      >
        <StaffPushBanner v-if="showStaffPushBanner" />
        <router-view />
      </main>
    </div>

    <MobileBottomNav v-if="usesMobileBottomNav" />
    <ToastContainer class="print:hidden" />
    <ConfirmDialog class="print:hidden" />
  </div>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { BellOff, BellRing, ChevronDown, ChevronsUpDown, Clock, Download, LogOut, Menu, Moon, QrCode, Send, Sun } from '@lucide/vue';
import AppSidebar from '@/components/AppSidebar.vue';
import MobileBottomNav from '@/components/navigation/MobileBottomNav.vue';
import StaffPushBanner from '@/components/navigation/StaffPushBanner.vue';
import ToastContainer from '@/components/ToastContainer.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Sheet, SheetContent, SheetDescription, SheetTitle } from '@/components/ui/sheet';
import { useAuth } from '@/composables/useAuth';
import { useAppConfig } from '@/composables/useAppConfig';
import { usePwa } from '@/composables/usePwa';
import { useStaffPush } from '@/composables/useStaffPush';
import { useToast } from '@/composables/useToast';

const route = useRoute();
const toast = useToast();
const { user, roleLabel, isGuru, isBendahara, isKepala, isSekretaris, logout } = useAuth();
const { appName, appLogo, loadAppConfig } = useAppConfig();
const { isInstallable, isInstalled, installApp } = usePwa();
const {
  serverEnabled: pushServerEnabled,
  isSubscribed: pushSubscribed,
  isBusy: pushBusy,
  isSendingTest: pushSendingTest,
  loadStatus: loadStaffPushStatus,
  subscribe: subscribeStaffPush,
  unsubscribe: unsubscribeStaffPush,
  sendTestNotification: sendTestStaffPush,
} = useStaffPush();

const usesMobileBottomNav = computed(() => isGuru.value || isBendahara.value || isKepala.value || isSekretaris.value);
const showStaffPushBanner = computed(() => usesMobileBottomNav.value && route.path === '/dashboard');

async function handleTogglePush() {
  const result = pushSubscribed.value
    ? await unsubscribeStaffPush()
    : await subscribeStaffPush();
  if (result.success) {
    toast.success(result.message);
  } else {
    toast.warning(result.message);
  }
}

async function handleSendTestPush() {
  const result = await sendTestStaffPush();
  if (result.success) {
    toast.success(result.message);
  } else {
    toast.warning(result.message);
  }
}

const mobileMenuOpen = ref(false);
const isDark = ref(false);
const serverClock = ref('');
let clockInterval = null;

const userInitial = computed(() => user.value?.name?.charAt(0)?.toUpperCase() || 'U');

const toggleDarkMode = () => {
  isDark.value = !isDark.value;
  document.documentElement.classList.toggle('dark', isDark.value);
  localStorage.setItem('theme', isDark.value ? 'dark' : 'light');
};

const updateClock = () => {
  serverClock.value = new Date().toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
};

onMounted(() => {
  loadAppConfig();
  loadStaffPushStatus();

  const savedTheme = localStorage.getItem('theme');
  isDark.value = savedTheme === 'dark' || (!savedTheme && window.matchMedia('(prefers-color-scheme: dark)').matches);
  document.documentElement.classList.toggle('dark', isDark.value);

  updateClock();
  clockInterval = setInterval(updateClock, 1000);
});

onUnmounted(() => {
  if (clockInterval) {
    clearInterval(clockInterval);
  }
});
</script>
