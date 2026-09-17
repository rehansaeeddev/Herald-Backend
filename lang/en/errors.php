<?php

/*
|--------------------------------------------------------------------------
| Merchant-facing error messages
|--------------------------------------------------------------------------
|
| Every API error returns a machine-readable `code` plus a plain-English
| `message` for the merchant. The codes are the stable contract (never change
| them); the messages live here, keyed by code, so they read consistently and
| can be translated. Controllers resolve them via __('errors.{code}').
|
*/

return [
    // Orders / cash on delivery
    'not_cod' => 'This order is not cash on delivery.',

    // Sending — recipient / consent / connection
    'no_phone' => "There's no phone number on file to message.",
    'not_opted_in' => "This contact hasn't opted in to messages.",
    'category_disabled' => 'That message category is turned off for this store.',
    'country_code_required' => "Set the store's country first so phone numbers can be read correctly.",
    'invalid_phone' => "That phone number doesn't look valid — use the full international format, e.g. +923001234567.",
    'reauth_required' => 'WhatsApp needs to be reconnected before you can do that.',
    'not_connected' => "WhatsApp isn't connected for this store.",
    'send_failed' => "The message couldn't be sent. Please try again.",
    'window_closed' => 'The 24-hour reply window has closed. Send a template instead.',
    'invalid_media' => "That media file can't be sent.",

    // Templates
    'template_not_approved' => "That template isn't approved yet, so it can't be sent.",
    'template_needs_variables' => "That template needs variables or media a campaign can't fill yet — pick one with no placeholders.",
    'not_a_draft' => 'Only drafts can be edited directly. Submit a new version to change an approved template.',
    'name_taken' => 'A template with that name and language already exists.',
    'invalid_body' => "The message can't start or end with a variable. Add words before the first and after the last {{variable}}.",
    'params_incomplete' => 'Fill in every value the template needs before sending.',
    'not_a_test_number' => 'You can only test-send to one of your saved test numbers.',
    'sync_failed' => "Couldn't sync templates from Meta. Please try again.",
    'delete_failed' => "Couldn't delete the template. Please try again.",
    'template_write_failed' => "Couldn't save the template. Please check the details and try again.",

    // Contacts / import
    'import_in_progress' => 'An import is already running for this store. Wait for it to finish.',
    'no_phone_column' => 'The file needs a phone number column.',
    'empty_file' => 'That file is empty.',

    // Segments
    'system_segment' => "This is a built-in segment and can't be deleted.",

    // Automations
    'trigger_not_supported' => 'Herald can\'t run ":trigger" automations yet — there\'s no Shopify event for them.',
    'not_configured' => 'Add at least one message with a template before turning this on.',

    // Campaigns
    'campaign_not_draft' => 'This campaign can no longer be sent or scheduled.',
    'campaign_not_deletable' => 'Only draft or cancelled campaigns can be deleted — cancel it first.',

    // Contacts — bulk consent
    'consent_confirmation_required' => 'Confirm you have proof these contacts opted in before subscribing them.',

    // Templates — shared / throttled
    'template_shared' => 'That template is shared with other stores on this WhatsApp account — deleting it removes it for them too. Confirm to proceed.',
    'rate_limited' => 'Too many test sends. Wait a moment and try again.',

    // Dashboard — date range / activity filters
    'invalid_date' => 'Dates must be formatted as YYYY-MM-DD.',
    'invalid_range' => '"from" must be on or before "to".',
    'invalid_category' => 'Unknown activity category.',
];
