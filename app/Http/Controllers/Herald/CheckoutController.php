<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Http\Resources\MessageResource;
use App\Models\Shop;
use App\Services\Commerce\RecoveryScheduler;
use App\Services\WhatsApp\Exceptions\CategoryDisabled;
use App\Services\WhatsApp\Exceptions\CountryCodeRequired;
use App\Services\WhatsApp\Exceptions\InvalidPhoneNumber;
use App\Services\WhatsApp\Exceptions\NotOptedIn;
use App\Services\WhatsApp\Exceptions\TemplateNotApproved;
use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConnected;
use App\Services\WhatsApp\Exceptions\WhatsAppReauthRequired;
use App\Services\WhatsApp\Inbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Abandoned checkouts — manual recovery (item 29). Automatic recovery is
 * scheduled by RecoveryScheduler off the checkout webhook; this endpoint lets a
 * merchant send a recovery template right now, reusing the Inbox so it goes
 * through the same consent gate and message recording.
 */
class CheckoutController extends Controller
{
    public function __construct(
        private readonly Inbox $inbox,
        private readonly RecoveryScheduler $recovery,
    ) {}

    /** POST /api/herald/checkouts/{checkout}/recover — send a recovery template now. */
    public function recover(Request $request, string $checkout): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->checkouts()->findOrFail($checkout);

        if (blank($model->wa_id)) {
            return $this->error('no_phone', 'This checkout has no phone number to message.', 422);
        }

        $data = $request->validate([
            'template' => ['required', 'string', 'max:512'],
            'language' => ['required', 'string', 'max:10'],
            'components' => ['nullable', 'array'],
        ]);

        try {
            $conversation = $this->inbox->start($shop, [
                'wa_id' => '+'.$model->wa_id, // already E.164 digits — force international parse
                'name' => $model->customer_name,
                'phone' => $model->phone,
                'email' => $model->email,
                'shopify_customer_id' => $model->shopify_customer_id,
            ]);

            $message = $this->inbox->reply($shop, $conversation, [
                'type' => 'template',
                'template' => $data['template'],
                'language' => $data['language'],
                'components' => $data['components'] ?? [],
            ]);
        } catch (TemplateNotApproved $e) {
            return $this->error('template_not_approved', $e->getMessage(), 422);
        } catch (NotOptedIn $e) {
            return $this->error('not_opted_in', $e->getMessage(), 403);
        } catch (CategoryDisabled $e) {
            return $this->error('category_disabled', $e->getMessage(), 403);
        } catch (CountryCodeRequired $e) {
            return $this->error('country_code_required', $e->getMessage(), 422);
        } catch (InvalidPhoneNumber $e) {
            return $this->error('invalid_phone', $e->getMessage(), 422);
        } catch (WhatsAppReauthRequired $e) {
            return $this->error('reauth_required', $e->getMessage(), 409);
        } catch (WhatsAppNotConnected $e) {
            return $this->error('not_connected', $e->getMessage(), 422);
        } catch (WhatsAppApiException $e) {
            return $this->error('send_failed', $e->getMessage(), 502);
        }

        // Mark contacted and stop any pending auto recovery so we don't double-message.
        $model->forceFill(['contacted_at' => now()])->save();
        $this->recovery->cancelForCheckout($shop, [$model->checkout_id]);

        return response()->json(['message' => new MessageResource($message)], 201);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
