import { ref } from 'vue';

const toasts = ref([]);
const recentToastMap = new Map();
const DEDUP_WINDOW_MS = 2000;
let toastId = 0;

export function useToast() {
    const show = (message, type = 'info', duration = 3500) => {
        const text = String(message ?? '').trim();
        if (!text) return;

        const key = `${type}:${text}`;
        const now = Date.now();
        const lastShownAt = recentToastMap.get(key) || 0;
        if (now - lastShownAt < DEDUP_WINDOW_MS) {
            return;
        }
        recentToastMap.set(key, now);

        const id = ++toastId;
        toasts.value.push({ id, message: text, type });

        setTimeout(() => {
            remove(id);
        }, duration);
    };

    const success = (msg, duration) => show(msg, 'success', duration);
    const error = (msg, duration) => show(msg, 'error', duration || 4500);
    const warning = (msg, duration) => show(msg, 'warning', duration);
    const info = (msg, duration) => show(msg, 'info', duration);

    const remove = (id) => {
        toasts.value = toasts.value.filter(t => t.id !== id);
    };

    return {
        toasts,
        show,
        success,
        error,
        warning,
        info,
        remove,
    };
}
