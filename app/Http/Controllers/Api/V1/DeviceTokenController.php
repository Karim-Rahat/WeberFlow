<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use App\Services\Push\FcmSender;
use App\Services\Push\WebPushSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The phones and browsers a person gets push notifications on.
 */
class DeviceTokenController extends Controller
{
    /**
     * What this server can push to, and the key browsers subscribe with.
     */
    public function config(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'web_public_key' => WebPushSender::publicKey(),
            'android' => FcmSender::isConfigured(),
            'devices' => $request->user()->deviceTokens()->latest('updated_at')->get(['id', 'platform', 'label', 'last_used_at', 'created_at']),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'platform' => ['required', Rule::in(DeviceToken::PLATFORMS)],
            'token' => ['required', 'string', 'max:2000', Rule::when($request->input('platform') === 'web', ['url:https'])],
            'keys' => [Rule::requiredIf($request->input('platform') === 'web'), 'nullable', 'array'],
            'keys.p256dh' => [Rule::requiredIf($request->input('platform') === 'web'), 'string', 'max:200'],
            'keys.auth' => [Rule::requiredIf($request->input('platform') === 'web'), 'string', 'max:100'],
            'label' => ['nullable', 'string', 'max:120'],
        ]);

        // A browser or phone belongs to whoever signed in on it last.
        $device = DeviceToken::query()->updateOrCreate(
            ['token_hash' => DeviceToken::hashFor($validated['token'])],
            [...$validated, 'user_id' => $request->user()->id, 'keys' => $validated['keys'] ?? null],
        );

        return response()->json(['data' => $device->only(['id', 'platform', 'label', 'last_used_at', 'created_at'])], $device->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Stop pushing to one device: by its id from Settings, or by its token when signing out on it.
     */
    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate(['id' => ['required_without:token', 'integer'], 'token' => ['required_without:id', 'string']]);
        $request->user()->deviceTokens()
            ->when($validated['id'] ?? null, fn ($query, $id) => $query->whereKey($id))
            ->when($validated['token'] ?? null, fn ($query, $token) => $query->where('token_hash', DeviceToken::hashFor($token)))
            ->delete();

        return response()->json(status: 204);
    }
}
