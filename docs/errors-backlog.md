# Error-message backlog (reference, not loaded)

These merchant-facing error strings come from an **earlier draft** of
`lang/en/errors.php` (found in the abandoned `herald backend laravel` scaffold
folder, dated 2026-09-17). **None of these keys are wired up in the current
code** — the current `lang/en/errors.php` is a restructured, flat subset. They
read as "dead" only because the features they belong to aren't built yet: media
outcomes, WhatsApp connection edge cases, template limits, and some segment /
campaign / cart gates.

**Reuse this wording when the matching feature lands** rather than writing it
from scratch — it already follows the house style (problem + fix, names the
screen, never blames the merchant). This is a Markdown doc so Laravel never
loads it; copy the keys you need into `lang/en/errors.php` when you wire the
feature.

```php
<?php

return [

    // General
    'session_expired' => 'Your session has expired. Reload this page to carry on.',
    'shopify_reauth' => 'Herald lost access to your store. Reload this page — if it keeps happening, reinstall Herald from the Shopify admin.',
    'not_found' => "We couldn't find that. It may have been deleted.",
    'server_error' => 'Something went wrong on our side. Try again in a minute — if it keeps failing, contact support.',
    'rate_limited' => 'That was a lot of requests at once. Wait :seconds seconds and try again.',
    'validation_failed' => 'Some details need fixing before this can be saved.',

    // WhatsApp connection
    'connection' => [
        'not_connected' => 'WhatsApp is not connected yet. Open the Connection page and connect your WhatsApp Business number.',
        'reauth_required' => 'WhatsApp needs you to sign in again. Open the Connection page and reconnect — queued messages are on hold, not lost.',
        'number_taken' => 'That number is already connected to another store. Disconnect it there first, or connect a different number.',
        'no_business_selected' => 'No WhatsApp Business account came back from that sign-in. Start the connection again and choose a business and a number.',
        'registration_failed' => "WhatsApp couldn't finish setting up this number. Check the 6-digit PIN for it and try again.",
        'pin_incorrect' => "That PIN doesn't match the one set on this number in WhatsApp Manager. Enter the correct PIN, or reset it there and try again.",
        'signup_expired' => 'That sign-in took too long and expired. Click Connect and finish the WhatsApp steps within a minute.',
        'phone_number_missing' => 'This connection has no phone number yet. Reconnect and choose the number you want to send from.',
    ],

    // Inbox and sending
    'inbox' => [
        'window_closed' => "This customer hasn't replied in the last 24 hours. WhatsApp only allows an approved template now, so pick a template instead of typing a message.",
        'not_opted_in' => "This customer hasn't agreed to receive messages from you yet, so nothing can be sent. Customers opt in by messaging you first, or by ticking the WhatsApp box at checkout.",
        'consent_withdrawn' => 'This customer asked to stop receiving messages, so marketing messages are off for them. They can opt in again by replying START.',
        'category_disabled' => 'Marketing messages are switched off for this customer. You can still reply to them when they message you.',
        'template_not_approved' => 'The template ":template" is not approved by WhatsApp yet, so it cannot be sent. Check its status on the Templates page.',
        'invalid_phone' => ':value is not a phone number WhatsApp recognises. Use the full international format, like +92 300 1234567.',
        // Wire these with item 54 (inbound media rendering):
        'media_unsupported' => "WhatsApp doesn't accept that kind of file. Send a photo, video, PDF or audio file instead.",
        'media_too_large' => 'That file is too big for WhatsApp. Send a smaller file — up to 5 MB for photos and 16 MB for video.',
        'media_expired' => 'This file is no longer available from WhatsApp. Ask the customer to send it again.',
    ],

    // Templates
    'templates' => [
        'needs_variables' => 'The template ":template" has blanks to fill in, and campaigns cannot fill them yet. Choose a template with no blanks.',
        'sync_failed' => "We couldn't load your templates from WhatsApp. Try again — if it keeps failing, reconnect on the Connection page.",
        'test_number_only' => 'Test messages only go to the test numbers listed on this page. Add the number there first.',
        'test_send_throttled' => 'You have sent several test messages already. Wait :seconds seconds and try again.',
        'limit_reached' => 'Your WhatsApp Business account has reached its limit of 250 templates. Delete one you no longer use, then try again.',
    ],

    // Contacts and CSV import
    'contacts' => [
        'file_type' => 'Upload a .csv file. If your list is in Excel, save it as CSV first.',
        'file_empty' => 'That file has no rows in it. Check the file and upload it again.',
        'phone_column_missing' => "We couldn't find a phone column in that file. Name one column \"phone\" and upload it again.",
        'row_invalid_phone' => 'Row :row: ":value" is not a phone number WhatsApp recognises. Use the full international format, like +92 300 1234567.',
        'row_duplicate' => 'Row :row: this number is already in your contacts, so it was skipped.',
        'row_missing_phone' => 'Row :row has no phone number, so it was skipped.',
        'too_many_rows' => 'That file has more than :max rows. Split it into smaller files and upload them one by one.',
    ],

    // Segments
    'segments' => [
        'system_segment' => "This is a built-in segment, so it can't be deleted or renamed. Create your own segment instead.",
        'not_configured' => 'Add at least one condition before saving this segment.',
        'in_use' => 'This segment is used by :count scheduled campaign(s). Cancel them first, then delete the segment.',
    ],

    // Automations
    'automations' => [
        'trigger_not_supported' => 'The ":trigger" trigger is not available yet, so this automation cannot be turned on.',
        'not_configured' => 'Choose a template and a delay before turning this automation on.',
        'template_not_approved' => 'The template ":template" is not approved by WhatsApp yet, so this automation cannot be turned on. Check its status on the Templates page.',
    ],

    // Carts, orders and campaigns
    'checkouts' => [
        'not_open' => 'This cart has already been bought or has expired, so there is nothing to recover.',
        'already_contacted' => 'A reminder has already gone out for this cart.',
    ],

    'orders' => [
        'cod_already_confirmed' => 'This order has already been confirmed by the customer.',
        'cod_not_pending' => 'This order is not waiting for confirmation.',
    ],

    'campaigns' => [
        'not_a_draft' => 'Only draft campaigns can be deleted. Cancel this campaign first, then delete it.',
        'campaign_not_draft' => 'This campaign has already been sent or scheduled. Duplicate it if you want to send it again.',
        'no_recipients' => 'Nobody in this segment has agreed to receive messages, so there is nobody to send to.',
        'template_not_approved' => 'The template ":template" is not approved by WhatsApp yet, so this campaign cannot be sent. Check its status on the Templates page.',
        'scheduled_in_past' => 'Pick a time in the future for this campaign.',
    ],

    // What happened to a queued message — `label` (table status) + `detail` (line under it).
    // Most of these already exist in the current errors.php under 'send'.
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
```
