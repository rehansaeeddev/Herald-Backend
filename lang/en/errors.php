<?php

/*
|--------------------------------------------------------------------------
| Merchant-facing error messages
|--------------------------------------------------------------------------
|
| Every message: what went wrong, then what the merchant can do about it.
| Written for a shop owner, not a developer — no "API", "token", "webhook",
| "WABA", "HTTP" or Meta error numbers.
| 1. One sentence for the problem, one for the fix.
| 2. Name the screen they should go to ("Connection", "Templates").
| 3. Never blame the merchant, and never say "invalid" — say what's expected.
| 4. The array key stays identical to the `code` the API returns.
| 5. Placeholders (:template, :row) come from the caller — never a customer
|    name or phone number.
|
*/

return [
    // Orders / cash on delivery
    'not_cod' => 'This order is not cash on delivery.',

    // Sending — recipient / consent / connection
    'no_phone' => "There's no phone number on file to message.",
    'not_opted_in' => "This customer hasn't agreed to receive messages from you yet, so nothing can be sent. Customers opt in by messaging you first, or by ticking the WhatsApp box at checkout.",
    'category_disabled' => 'That message category is turned off for this store.',
    'country_code_required' => "Set the store's country first so phone numbers can be read correctly.",
    'invalid_phone' => ':value is not a phone number WhatsApp recognises. Use the full international format, like +92 300 1234567.',
    'reauth_required' => 'WhatsApp needs you to sign in again. Open the Connection page and reconnect — queued messages are on hold, not lost.',
    'not_connected' => 'WhatsApp is not connected yet. Open the Connection page and connect your WhatsApp Business number.',
    'number_taken' => 'That number is already connected to another store. Disconnect it there first, or connect a different number.',

    // Connection — onboarding outcomes shown on the Connection page.
    'connection' => [
        'pin_incorrect' => "This number has a two-step verification PIN, and the one we tried didn't match. Enter the PIN set for this number in WhatsApp Manager and try again, or turn two-step verification off there first.",
        'registration_failed' => "We couldn't finish setting up this number with WhatsApp. Please try again — if it keeps happening, contact support.",
    ],
    'send_failed' => "The message couldn't be sent. Please try again.",
    'window_closed' => "This customer hasn't replied in the last 24 hours. WhatsApp only allows an approved template now, so pick a template instead of typing a message.",
    'invalid_media' => "That media file can't be sent.",
    'media_unavailable' => 'This file is no longer available from WhatsApp. WhatsApp only keeps media for a limited time, and this one has passed that.',

    // AI assistant
    'ai_model_unavailable' => "The AI model set for this store isn't available. Replies are being handed to your team until it's fixed.",
    'invalid_ai_mode' => 'Choose Off, Suggestions, or Auto-reply for the assistant.',
    'invalid_ai_confidence' => 'Choose Cautious, Balanced, or Confident.',
    'invalid_business_hours' => 'Business hours need a start and end time like 09:00 and 18:00.',

    // Settings — messaging policy
    'invalid_quiet_hours' => 'Quiet hours need a start and end time like 22:00-08:00. Enter both in 24-hour time, or leave it blank for no quiet hours.',
    'invalid_expiry' => 'Message expiry must be a whole number of hours between 1 and 72.',
    'unknown_settings_category' => "That settings section can't be changed here.",

    // Analytics
    'invalid_range_days' => 'Choose a range of 7, 30 or 90 days.',

    // Billing
    'plan_unavailable' => "That plan isn't available yet. Choose a plan from the Billing page.",
    'billing_failed' => "Shopify couldn't start the subscription. Please try again in a moment.",

    // Templates
    'template_not_approved' => 'The template ":template" is not approved by WhatsApp yet, so it cannot be sent. Check its status on the Templates page.',
    'template_rejected' => 'WhatsApp wouldn\'t send with the template ":template" — it may not be approved. Check its status on the Templates page.',
    'template_needs_variables' => 'The template ":template" has blanks to fill in, and campaigns cannot fill them yet. Choose a template with no blanks.',
    'not_a_draft' => 'Only drafts can be edited directly. Submit a new version to change an approved template.',
    'name_taken' => 'A template with that name and language already exists.',
    'invalid_body' => "The message can't start or end with a variable. Add words before the first and after the last {{variable}}.",
    'params_incomplete' => 'Fill in every value the template needs before sending.',
    'not_a_test_number' => 'You can only test-send to one of your saved test numbers.',
    'sync_failed' => "Couldn't sync templates from Meta. Please try again.",
    'delete_failed' => "Couldn't delete the template. Please try again.",
    'template_write_failed' => "Couldn't save the template. Please check the details and try again.",
    'template_delete_confirm' => 'Deleting this template needs your confirmation — review what it affects below.',
    'template_shared' => 'That template is shared with other stores on this WhatsApp account — deleting it removes it for them too. Confirm to proceed.',
    'template_in_use' => 'This template is used by automations or campaigns. Deleting it pauses them and cancels their queued sends. Confirm to proceed.',
    'rate_limited' => 'Too many test sends. Wait a moment and try again.',

    // Contacts / import
    'import_in_progress' => 'An import is already running for this store. Wait for it to finish.',
    'no_phone_column' => 'The file needs a phone number column.',
    'empty_file' => 'That file is empty.',
    'consent_confirmation_required' => 'Confirm you have proof these contacts opted in before subscribing them.',
    'row_invalid_phone' => 'Row :row: ":value" is not a phone number WhatsApp recognises. Use the full international format, like +92 300 1234567.',

    // Segments
    'system_segment' => "This is a built-in segment, so it can't be deleted or renamed. Create your own segment instead.",

    // Automations
    'trigger_not_supported' => 'The ":trigger" trigger is not available yet, so this automation cannot be turned on.',
    'not_configured' => 'Choose a template and a delay before turning this automation on.',
    'automation_active_trigger' => 'Turn this automation off before changing its trigger, so messages already queued under the old trigger are not left to send.',

    // Campaigns
    'campaign_not_draft' => 'This campaign has already been sent or scheduled. Duplicate it if you want to send it again.',
    'campaign_not_deletable' => 'Only draft or cancelled campaigns can be deleted — cancel it first.',
    'campaign_variables_unmapped' => 'Fill in every variable before sending: :vars.',
    'campaign_fixed_value_invalid' => 'The value for ":variable" cannot be sent — remove :problems.',

    // Dashboard — date range / activity filters
    'invalid_date' => 'Dates must be formatted as YYYY-MM-DD.',
    'invalid_range' => '"from" must be on or before "to".',
    'invalid_category' => 'Unknown activity category.',

    /*
    | Scheduled-send outcomes (item 34/35). Each is one row in the sends table:
    | a short `label` for the status column and one line of `detail` underneath.
    | Keys match the row's status/reason code. :time / :hours come from the row.
    */
    'send' => [
        'sent' => ['label' => 'Sent', 'detail' => 'Delivered to WhatsApp.'],
        'pending' => ['label' => 'Waiting', 'detail' => 'Goes out at :time.'],
        'quiet_hours' => ['label' => 'Quiet hours', 'detail' => 'Held until :time, so your customer is not messaged late at night.'],
        'not_connected' => ['label' => 'On hold', 'detail' => 'WhatsApp is not connected. This sends as soon as you reconnect.'],
        'reauth_required' => ['label' => 'On hold', 'detail' => 'WhatsApp needs you to sign in again. This sends as soon as you reconnect.'],
        'expired' => ['label' => 'Too old', 'detail' => 'This waited longer than :hours hours, so it was not sent — a message this late would confuse your customer.'],
        'cart_recovered' => ['label' => 'Not needed', 'detail' => 'The customer completed the order, so no reminder was sent.'],
        'consent_withdrawn' => ['label' => 'Unsubscribed', 'detail' => 'The customer opted out before this went out.'],
        'campaign_cancelled' => ['label' => 'Cancelled', 'detail' => 'You cancelled this campaign before it went out.'],
        'automation_paused' => ['label' => 'Cancelled', 'detail' => 'You turned this automation off before this went out.'],
        'template_not_approved' => ['label' => 'Not sent', 'detail' => 'The template was no longer approved when this was due. Check the Templates page.'],
        'ambiguous_timeout' => ['label' => 'Unconfirmed', 'detail' => 'WhatsApp never confirmed this one. Open the conversation to check before sending it again.'],
        'send_failed' => ['label' => 'Failed', 'detail' => 'WhatsApp could not deliver this one.'],
        'undeliverable' => ['label' => 'Not on WhatsApp', 'detail' => 'This number is not on WhatsApp, or it cannot receive messages from businesses.'],
        'marketing_limit' => ['label' => 'Limited by WhatsApp', 'detail' => 'WhatsApp is limiting marketing messages to this customer for now. Try again in a few days.'],
        'template_paused' => ['label' => 'Template paused', 'detail' => 'WhatsApp paused this template because customers marked it as unwanted. Edit the wording or use another template.'],
        'template_disabled' => ['label' => 'Template blocked', 'detail' => 'WhatsApp has blocked this template. Create a new one on the Templates page.'],
        'throttled' => ['label' => 'Sending slowly', 'detail' => 'WhatsApp limits how fast messages go out. The rest of this batch is on its way.'],
    ],
];
