import { computed, ref } from 'vue';
import api from '@/services/api';

const DISMISS_STORAGE_KEY = 'staff_push_banner_dismissed_at';
const DISMISS_DURATION_MS = 24 * 60 * 60 * 1000;

const isLoaded = ref(false);
const isLoading = ref(false);
const isBusy = ref(false);
const isSendingTest = ref(false);
const serverEnabled = ref(false);
const publicKey = ref('');
const isSubscribed = ref(false);
const subscriptionCount = ref(0);
const permissionState = ref(typeof Notification !== 'undefined' ? Notification.permission : 'unsupported');
const isBannerDismissed = ref(false);

function urlBase64ToUint8Array(base64String) {
  const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
  const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
  const rawData = window.atob(base64);
  const outputArray = new Uint8Array(rawData.length);
  for (let i = 0; i < rawData.length; ++i) {
    outputArray[i] = rawData.charCodeAt(i);
  }
  return outputArray;
}

function checkDismissed() {
  if (typeof window === 'undefined') return false;
  const raw = window.localStorage.getItem(DISMISS_STORAGE_KEY);
  if (!raw) return false;
  const ts = Number(raw);
  if (Number.isNaN(ts)) return false;
  return Date.now() - ts < DISMISS_DURATION_MS;
}

function detectIosStandaloneRequired() {
  if (typeof window === 'undefined' || typeof navigator === 'undefined') return false;
  const ua = navigator.userAgent || '';
  const isIos = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  if (!isIos) return false;
  const isStandalone = window.matchMedia?.('(display-mode: standalone)').matches || window.navigator.standalone === true;
  return !isStandalone;
}

function checkBrowserSupport() {
  if (typeof window === 'undefined') return false;
  return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
}

export function useStaffPush() {
  const isSupported = computed(() => checkBrowserSupport());
  const isIosNeedsInstall = computed(() => detectIosStandaloneRequired());

  const loadStatus = async (force = false) => {
    if (isLoaded.value && !force) return;
    isLoading.value = true;
    isBannerDismissed.value = checkDismissed();
    if (typeof Notification !== 'undefined') {
      permissionState.value = Notification.permission;
    }

    try {
      const res = await api.get('/staff-push/status');
      if (res.data?.success && res.data?.data) {
        serverEnabled.value = Boolean(res.data.data.enabled);
        publicKey.value = res.data.data.public_key || '';
        isSubscribed.value = Boolean(res.data.data.subscribed);
        subscriptionCount.value = Number(res.data.data.subscription_count) || 0;
      }

      // Sinkronkan dengan subscription aktif pada browser ini bila izin sudah diberikan
      if (isSupported.value && Notification.permission === 'granted') {
        const reg = await navigator.serviceWorker.getRegistration();
        const existingSub = reg ? await reg.pushManager.getSubscription() : null;
        if (!existingSub) {
          isSubscribed.value = false;
        }
      }
      isLoaded.value = true;
    } catch (e) {
      serverEnabled.value = false;
    } finally {
      isLoading.value = false;
    }
  };

  const subscribe = async () => {
    if (!serverEnabled.value || !publicKey.value) {
      return { success: false, message: 'Notifikasi push belum dikonfigurasi di server.' };
    }
    if (isIosNeedsInstall.value) {
      return { success: false, message: 'Di iPhone/iPad, silakan install aplikasi ke Layar Utama terlebih dahulu melalui menu Bagikan Safari.' };
    }
    if (!isSupported.value) {
      return { success: false, message: 'Browser ini belum mendukung Push Notification.' };
    }

    isBusy.value = true;
    try {
      const perm = await Notification.requestPermission();
      permissionState.value = perm;

      if (perm !== 'granted') {
        return {
          success: false,
          message: perm === 'denied'
            ? 'Izin notifikasi diblokir browser. Aktifkan kembali melalui pengaturan situs browser.'
            : 'Izin notifikasi dibatalkan.',
        };
      }

      let registration = await navigator.serviceWorker.getRegistration();
      if (!registration) {
        registration = await navigator.serviceWorker.register('/sw.js', { scope: '/' });
      }
      registration = await navigator.serviceWorker.ready;

      let subscription = await registration.pushManager.getSubscription();
      if (!subscription) {
        subscription = await registration.pushManager.subscribe({
          userVisibleOnly: true,
          applicationServerKey: urlBase64ToUint8Array(publicKey.value),
        });
      }

      const json = subscription.toJSON();
      const res = await api.post('/staff-push/subscribe', {
        endpoint: json.endpoint,
        keys: {
          p256dh: json.keys?.p256dh,
          auth: json.keys?.auth,
        },
      });

      if (res.data?.success) {
        isSubscribed.value = true;
        subscriptionCount.value = Math.max(1, subscriptionCount.value);
        return { success: true, message: res.data.message || 'Notifikasi push berhasil diaktifkan.' };
      }

      return { success: false, message: res.data?.message || 'Gagal menyimpan langganan notifikasi.' };
    } catch (err) {
      const msg = err?.response?.data?.message || err?.message || 'Gagal mengaktifkan notifikasi push.';
      return { success: false, message: msg };
    } finally {
      isBusy.value = false;
    }
  };

  const unsubscribe = async () => {
    isBusy.value = true;
    try {
      let endpoint = null;
      if (isSupported.value) {
        const reg = await navigator.serviceWorker.getRegistration();
        const existing = reg ? await reg.pushManager.getSubscription() : null;
        if (existing) {
          endpoint = existing.endpoint;
          await existing.unsubscribe().catch(() => {});
        }
      }

      await api.post('/staff-push/unsubscribe', endpoint ? { endpoint } : {});
      isSubscribed.value = false;
      subscriptionCount.value = Math.max(0, subscriptionCount.value - 1);
      return { success: true, message: 'Notifikasi push dinonaktifkan untuk perangkat ini.' };
    } catch (err) {
      return { success: false, message: err?.response?.data?.message || 'Gagal menonaktifkan notifikasi.' };
    } finally {
      isBusy.value = false;
    }
  };

  const sendTestNotification = async () => {
    isSendingTest.value = true;
    try {
      const res = await api.post('/staff-push/test');
      return {
        success: Boolean(res.data?.success),
        message: res.data?.message || 'Notifikasi tes dikirim.',
      };
    } catch (err) {
      return {
        success: false,
        message: err?.response?.data?.message || 'Gagal mengirim notifikasi tes.',
      };
    } finally {
      isSendingTest.value = false;
    }
  };

  const dismissBanner = () => {
    isBannerDismissed.value = true;
    if (typeof window !== 'undefined') {
      window.localStorage.setItem(DISMISS_STORAGE_KEY, String(Date.now()));
    }
  };

  const resetState = () => {
    isLoaded.value = false;
    isSubscribed.value = false;
    subscriptionCount.value = 0;
  };

  return {
    isLoaded,
    isLoading,
    isBusy,
    isSendingTest,
    serverEnabled,
    isSupported,
    isIosNeedsInstall,
    isSubscribed,
    subscriptionCount,
    permissionState,
    isBannerDismissed,
    loadStatus,
    subscribe,
    unsubscribe,
    sendTestNotification,
    dismissBanner,
    resetState,
  };
}
