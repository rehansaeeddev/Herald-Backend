<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\WhatsApp\Connector;
use App\Services\WhatsApp\Exceptions\CategoryDisabled;
use App\Services\WhatsApp\Exceptions\CountryCodeRequired;
use App\Services\WhatsApp\Exceptions\InvalidPhoneNumber;
use App\Services\WhatsApp\Exceptions\NotOptedIn;
use App\Services\WhatsApp\Exceptions\TemplateNotApproved;
use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\Exceptions\WhatsAppForeignToken;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConfigured;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConnected;
use App\Services\WhatsApp\Exceptions\WhatsAppNumberTaken;
use App\Services\WhatsApp\Exceptions\WhatsAppReauthRequired;
use App\Services\WhatsApp\Inbox;
use App\Services\WhatsApp\PhoneNumber;
use App\Support\PhoneMask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class WhatsAppConnectionController extends Controller
{
    /** At most this many saved test numbers per connection. */
    private const MAX_TEST_NUMBERS = 5;

    /** Test-message sends allowed per shop per hour. */
    private const MAX_TEST_SENDS_PER_HOUR = 5;

    /** Meta's pre-approved sample template used for the connection test. */
    private const TEST_TEMPLATE = 'hello_world';

    private const TEST_TEMPLATE_LANG = 'en_US';

    public function __construct(
        private readonly Connector $connector,
        private readonly PhoneNumber $phoneNumber,
        private readonly Inbox $inbox,
    ) {}

    /** Current connection (token hidden), plus the public Embedded Signup config. */
    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'connection' => $this->shop($request)->whatsappConnection,
            // Public-safe ids the Connection page needs to launch the Meta popup.
            // Null when unset → the page shows a "contact support" message, not a
            // dead button.
            'signup' => [
                'app_id' => config('whatsapp.app_id') ?: null,
                'config_id' => config('whatsapp.embedded_signup_config_id') ?: null,
            ],
        ]);
    }

    /**
     * Send the pre-approved hello_world template to confirm sending works. Routed
     * through the Inbox (start + reply) so it creates a real conversation + message
     * row — its delivery status and any reply have something to attach to, not a
     * ghost. The caller supplies a client_message_id so a double-click can't send
     * twice.
     */
    public function testMessage(Request $request): JsonResponse
    {
        $data = $request->validate([
            'to' => ['required', 'string', 'max:32'],
            'client_message_id' => ['nullable', 'string', 'max:100'],
        ]);

        $shop = $this->shop($request);

        $key = 'wa-connection-test:'.$shop->id;
        if (RateLimiter::tooManyAttempts($key, self::MAX_TEST_SENDS_PER_HOUR)) {
            return response()->json([
                'code' => 'rate_limited',
                'message' => __('errors.rate_limited'),
                'retry_after' => RateLimiter::availableIn($key),
            ], 429);
        }

        // Validate the number up front so a bad one is a clean invalid_phone
        // before we spend a rate-limit slot.
        try {
            $to = $this->phoneNumber->normalize($shop, $data['to']);
        } catch (CountryCodeRequired) {
            return $this->error('country_code_required', 422);
        } catch (InvalidPhoneNumber $e) {
            return $this->error('invalid_phone', 422, ['value' => $e->value ?? $data['to']]);
        }

        RateLimiter::hit($key, 3600);

        try {
            $conversation = $this->inbox->start($shop, ['wa_id' => $to]);
            $message = $this->inbox->reply($shop, $conversation, [
                'type' => 'template',
                'template' => self::TEST_TEMPLATE,
                'language' => self::TEST_TEMPLATE_LANG,
                'client_message_id' => $data['client_message_id'] ?? null,
            ]);
        } catch (TemplateNotApproved) {
            return $this->error('template_not_approved', 422, ['template' => self::TEST_TEMPLATE]);
        } catch (CategoryDisabled) {
            return $this->error('category_disabled', 422);
        } catch (NotOptedIn) {
            return $this->error('not_opted_in', 422);
        } catch (WhatsAppReauthRequired) {
            return $this->error('reauth_required', 409);
        } catch (WhatsAppNotConnected) {
            return $this->error('not_connected', 422);
        } catch (WhatsAppApiException) {
            return $this->error('send_failed', 502);
        }

        // Ids-only audit; the recipient is masked, never logged in full.
        $shop->activityEvents()->create([
            'category' => 'system',
            'tone' => 'info',
            'text' => 'Test message sent from the Connection page.',
            'meta' => [
                'type' => 'connection_test_send',
                'message_id' => $message->id,
                'to' => PhoneMask::mask($to),
            ],
        ]);

        return response()->json(['ok' => true, 'message_id' => $message->id]);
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

    /**
     * Retry registration with the two-step PIN the merchant set on the number in
     * WhatsApp Manager. Recovers a pin_incorrect connection. The PIN is validated
     * to exactly 6 digits and never logged or echoed back.
     */
    public function registerPin(Request $request): JsonResponse
    {
        $data = $request->validate(
            ['pin' => ['required', 'string', 'regex:/^\d{6}$/']],
            ['pin.regex' => 'Enter the 6-digit PIN.', 'pin.required' => 'Enter the 6-digit PIN.'],
        );

        $connection = $this->shop($request)->whatsappConnection;

        if ($connection === null) {
            return response()->json(['message' => 'There is no WhatsApp connection to set up.'], 404);
        }

        return $this->attempt(fn () => $this->connector->registerWithPin($connection, $data['pin']));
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
            return response()->json(['code' => 'not_connected', 'message' => __('errors.not_connected')], 422);
        }

        $normalized = [];
        foreach ($data['numbers'] as $number) {
            try {
                $e164 = $this->phoneNumber->normalize($shop, $number);
            } catch (CountryCodeRequired|InvalidPhoneNumber) {
                return response()->json([
                    'code' => 'invalid_phone',
                    'message' => __('errors.invalid_phone', ['value' => $number]),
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
            return response()->json(['code' => 'number_taken', 'message' => __('errors.number_taken')], 409);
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

    /** @param array<string, string> $replace */
    private function error(string $code, int $status = 422, array $replace = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => __("errors.{$code}", $replace)], $status);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
