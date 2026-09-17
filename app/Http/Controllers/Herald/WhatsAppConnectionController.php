<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\WhatsApp\Connector;
use App\Services\WhatsApp\Exceptions\CountryCodeRequired;
use App\Services\WhatsApp\Exceptions\InvalidPhoneNumber;
use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\Exceptions\WhatsAppForeignToken;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConfigured;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConnected;
use App\Services\WhatsApp\Exceptions\WhatsAppNumberTaken;
use App\Services\WhatsApp\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WhatsAppConnectionController extends Controller
{
    /** At most this many saved test numbers per connection. */
    private const MAX_TEST_NUMBERS = 5;

    public function __construct(
        private readonly Connector $connector,
        private readonly PhoneNumber $phoneNumber,
    ) {}

    /** Current connection, with the token hidden (has_token flag only). */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['connection' => $this->shop($request)->whatsappConnection]);
    }

    public function connectEmbedded(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string'],
            // IDs go straight into Graph URLs — keep them digits only.
            'phone_number_id' => ['nullable', 'string', 'regex:/^\d+$/', 'max:32'],
            'waba_id' => ['nullable', 'string', 'regex:/^\d+$/', 'max:32'],
            'coexistence' => ['sometimes', 'boolean'],
        ]);

        $shop = $this->shop($request);

        return $this->attempt(fn () => $this->connector->connectViaEmbeddedSignup(
            $shop,
            $data['code'],
            $data['phone_number_id'] ?? null,
            $data['waba_id'] ?? null,
            (bool) ($data['coexistence'] ?? false),
        ));
    }

    public function connectManual(Request $request): JsonResponse
    {
        // Manual connect is a dev tool; merchants use Embedded Signup.
        if (! config('whatsapp.manual_connect_enabled', false)) {
            return response()->json(['message' => 'Manual connect is disabled.'], 403);
        }

        $data = $request->validate([
            'phone_number_id' => ['required', 'string', 'regex:/^\d+$/', 'max:32'],
            'waba_id' => ['required', 'string', 'regex:/^\d+$/', 'max:32'],
            'access_token' => ['required', 'string'],
        ]);

        $shop = $this->shop($request);

        return $this->attempt(fn () => $this->connector->connectManually(
            $shop,
            $data['phone_number_id'],
            $data['waba_id'],
            $data['access_token'],
        ));
    }

    public function retry(Request $request): JsonResponse
    {
        $connection = $this->shop($request)->whatsappConnection;

        if ($connection === null) {
            return response()->json(['message' => 'There is no WhatsApp connection to retry.'], 404);
        }

        return $this->attempt(fn () => $this->connector->retryOnboarding($connection));
    }

    public function disconnect(Request $request): JsonResponse
    {
        $this->connector->disconnect($this->shop($request));

        return response()->json(['ok' => true]);
    }

    /** The saved test numbers a template test-send is allowed to reach. */
    public function testNumbers(Request $request): JsonResponse
    {
        $connection = $this->shop($request)->whatsappConnection;

        return response()->json(['test_numbers' => (array) ($connection?->test_numbers ?? [])]);
    }

    /** Replace the saved test numbers (normalised to E.164, deduped, capped). */
    public function setTestNumbers(Request $request): JsonResponse
    {
        $data = $request->validate([
            'numbers' => ['present', 'array', 'max:'.self::MAX_TEST_NUMBERS],
            'numbers.*' => ['string', 'max:32'],
        ]);

        $shop = $this->shop($request);
        $connection = $shop->whatsappConnection;

        if ($connection === null) {
            return response()->json(['code' => 'not_connected', 'message' => 'Connect WhatsApp before saving test numbers.'], 422);
        }

        $normalized = [];
        foreach ($data['numbers'] as $number) {
            try {
                $e164 = $this->phoneNumber->normalize($shop, $number);
            } catch (CountryCodeRequired | InvalidPhoneNumber) {
                return response()->json([
                    'code' => 'invalid_phone',
                    'message' => "“{$number}” isn’t a valid phone number. Use the full international format, e.g. +923001234567.",
                ], 422);
            }
            if (! in_array($e164, $normalized, true)) {
                $normalized[] = $e164;
            }
        }

        $connection->update(['test_numbers' => $normalized]);

        return response()->json(['test_numbers' => $normalized]);
    }

    /** Runs a connect action, mapping the WhatsApp exceptions to HTTP statuses. */
    private function attempt(callable $action): JsonResponse
    {
        try {
            $connection = $action();
        } catch (WhatsAppNumberTaken $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (WhatsAppForeignToken $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (WhatsAppNotConfigured) {
            return response()->json(['message' => 'WhatsApp is not configured on the server.'], 500);
        } catch (WhatsAppNotConnected $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (WhatsAppApiException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json(['connection' => $connection]);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
