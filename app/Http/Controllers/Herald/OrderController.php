<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Http\Resources\MessageResource;
use App\Models\Shop;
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
 * Orders — cash-on-delivery confirmation (item 30). Sends the COD confirm
 * template and moves the order to cod_status=pending; the customer's YES/NO reply
 * is handled by CodKeywords off the inbound webhook.
 */
class OrderController extends Controller
{
    public function __construct(private readonly Inbox $inbox) {}

    /** POST /api/herald/orders/{order}/cod/confirm — send the COD confirmation. */
    public function codConfirm(Request $request, string $order): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->orders()->findOrFail($order);

        if (! $model->is_cod) {
            return $this->error('not_cod', 'This order is not cash on delivery.', 422);
        }
        if (blank($model->wa_id)) {
            return $this->error('no_phone', 'This order has no phone number to message.', 422);
        }

        $data = $request->validate([
            'template' => ['required', 'string', 'max:512'],
            'language' => ['required', 'string', 'max:10'],
            'components' => ['nullable', 'array'],
        ]);

        try {
            $conversation = $this->inbox->start($shop, [
                'wa_id' => '+'.$model->wa_id,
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

        $model->forceFill(['cod_status' => 'pending'])->save();

        return response()->json(['message' => new MessageResource($message), 'cod_status' => 'pending'], 201);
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
