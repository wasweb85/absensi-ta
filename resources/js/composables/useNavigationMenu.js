import { computed } from 'vue';
import { useRouter } from 'vue-router';
import {
  Activity,
  Bot,
  CalendarDays,
  FileText,
  GraduationCap,
  History,
  Layers,
  LayoutDashboard,
  MessageSquare,
  MessageSquareShare,
  ReceiptText,
  ScanLine,
  Send,
  Settings,
  TableProperties,
  UserCog,
  Wallet,
} from '@lucide/vue';
import { useAuth } from '@/composables/useAuth';

/**
 * Konfigurasi navigasi terpusat aplikasi.
 * Visibilitas setiap item mengikuti `meta.roles` pada router,
 * sehingga sidebar desktop maupun navigasi mobile selalu sinkron tanpa duplikasi.
 */
export const NAVIGATION_SECTIONS = [
  {
    title: null,
    items: [{ to: '/dashboard', label: 'Dashboard', icon: LayoutDashboard }],
  },
  {
    title: 'Presensi',
    icon: ScanLine,
    items: [
      { to: '/absensi/scanner', label: 'Scanner', icon: ScanLine },
      { to: '/absensi/monitoring', label: 'Monitoring', icon: Activity },
      { to: '/absensi/rekap', label: 'Rekap', icon: TableProperties },
      { to: '/absensi/agenda-libur', label: 'Agenda & Libur', icon: CalendarDays },
    ],
  },
  {
    title: 'Keuangan SPP',
    icon: Wallet,
    items: [
      { to: '/spp/input-cepat', label: 'Input Pembayaran', icon: Wallet },
      { to: '/spp/tagihan', label: 'Data Tagihan', icon: FileText },
      { to: '/spp/riwayat', label: 'Riwayat Transaksi', icon: ReceiptText },
      { to: '/spp/pengingat-wa', label: 'Himbauan WA', icon: MessageSquareShare },
    ],
  },
  {
    title: 'Data Master',
    icon: Layers,
    items: [
      { to: '/absensi/siswa', label: 'Data Santri', icon: GraduationCap },
      { to: '/guru', label: 'Data Guru', icon: UserCog },
      { to: '/kelas', label: 'Data Jilid', icon: Layers },
    ],
  },
  {
    title: 'WhatsApp',
    icon: MessageSquare,
    items: [
      { to: '/wa/delivery-log', label: 'Delivery Log', icon: Send },
      { to: '/chatbot', label: 'Chatbot', icon: Bot },
    ],
  },
  {
    title: 'Sistem',
    icon: Settings,
    items: [
      { to: '/log-aktivitas', label: 'Log Aktivitas', icon: History },
      { to: '/pengaturan', label: 'Pengaturan', icon: Settings },
    ],
  },
];

export function useNavigationMenu() {
  const router = useRouter();
  const { role } = useAuth();

  const canOpen = (path) => {
    const resolved = router.resolve(path);
    const allowedRoles = resolved?.meta?.roles;

    return !allowedRoles?.length || allowedRoles.includes(role.value);
  };

  const visibleSections = computed(() =>
    NAVIGATION_SECTIONS
      .map((section) => ({
        ...section,
        items: section.items.filter((item) => canOpen(item.to)),
      }))
      .filter((section) => section.items.length > 0),
  );

  const visibleMenuItems = computed(() => {
    const seen = new Set();
    const flat = [];

    for (const section of visibleSections.value) {
      for (const item of section.items) {
        if (!seen.has(item.to)) {
          seen.add(item.to);
          flat.push({
            ...item,
            sectionTitle: section.title,
          });
        }
      }
    }

    return flat;
  });

  return {
    sections: NAVIGATION_SECTIONS,
    canOpen,
    visibleSections,
    visibleMenuItems,
  };
}
