<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StaffPushSubscription;
use App\Services\StaffPushNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StaffPushController extends Controller
{
    public function __construct(
        protected StaffPushNotificationService $pushService
    ) {}

    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        $activeCount = StaffPushSubscription::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->count();

        return response()->json([
            'success' => true,
            'data' => [
                'enabled' => $this->pushService->isConfigured(),
                'public_key' => $this->pushService->getPublicKey(),
                'subscribed' => $activeCount > 0,
                'subscription_count' => $activeCount,
            ],
        ]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        if (! $this->pushService->isConfigured()) {
            return response()->json([
                'success' => false,
                'message' => 'Push notification belum dikonfigurasi di server.',
            ], 503);
        }

        $validated = $request->validate([
            'endpoint' => 'required|url|max:2048',
            'keys' => 'required|array',
            'keys.p256dh' => 'required|string|max:255',
            'keys.auth' => 'required|string|max:255',
        ]);

        $user = $request->user();
        $endpoint = trim((string) $validated['endpoint']);
        $endpointHash = hash('sha256', $endpoint);

        $subscription = StaffPushSubscription::updateOrCreate(
            ['endpoint_hash' => $endpointHash],
            [
                'user_id' => $user->id,
                'endpoint' => $endpoint,
                'public_key' => trim((string) $validated['keys']['p256dh']),
                'auth_token' => trim((string) $validated['keys']['auth']),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                'is_active' => true,
                'last_used_at' => now(),
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Notifikasi push berhasil diaktifkan pada perangkat ini.',
            'data' => [
                'id' => $subscription->id,
                'subscribed' => true,
            ],
        ]);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => 'nullable|url|max:2048',
        ]);

        $user = $request->user();
        $query = StaffPushSubscription::query()->where('user_id', $user->id);

        if (! empty($validated['endpoint'])) {
            $query->where('endpoint_hash', hash('sha256', trim((string) $validated['endpoint'])));
        }

        $query->update(['is_active' => false]);

        return response()->json([
            'success' => true,
            'message' => 'Notifikasi push berhasil dinonaktifkan.',
        ]);
    }

    public function sendTest(Request $request): JsonResponse
    {
        $result = $this->pushService->sendTestToUser($request->user());

        return response()->json([
            'success' => $result['sent'] > 0,
            'message' => $result['message'],
            'data' => $result,
        ], $result['sent'] > 0 ? 200 : 422);
    }

    /**
     * Endpoint Cron aman untuk memicu pengingat jadwal mengaji, cek belum presensi, dan pengingat H-1.
     */
    public function runCron(Request $request): JsonResponse
    {
        $configuredSecret = trim((string) config('services.webpush.cron_secret', ''));
        if ($configuredSecret === '') {
            return response()->json([
                'success' => false,
                'message' => 'CRON_SECRET belum dikonfigurasi di server.',
            ], 503);
        }

        $providedSecret = (string) (
            $request->header('X-Cron-Secret')
            ?: $request->bearerToken()
            ?: $request->query('token', '')
        );

        if ($providedSecret === '' || ! hash_equals($configuredSecret, $providedSecret)) {
            return response()->json([
                'success' => false,
                'message' => 'Token cron tidak valid.',
            ], 401);
        }

        $report = $this->pushService->runScheduledDispatches();

        return response()->json([
            'success' => true,
            'message' => 'Pengecekan jadwal push notification selesai dijalankan.',
            'data' => $report,
        ]);
    }
}
