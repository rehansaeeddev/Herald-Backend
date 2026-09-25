<?php

return [
    // Auto-replies sent when a STOP/START keyword changes a contact's consent.
    'opt_out_confirmation' => "You've been unsubscribed and won't receive further messages. Reply START to opt back in.",
    'opt_in_confirmation' => "You're subscribed again. Reply STOP at any time to unsubscribe.",

    // Acknowledgements sent when a customer confirms/declines a COD order.
    'cod_confirmed' => 'Thanks! Your cash-on-delivery order is confirmed and on its way.',
    'cod_declined' => "No problem — we've cancelled your cash-on-delivery order.",

    // Sent (optionally) when a customer tries to call — we don't take calls.
    'calls_unsupported' => "We don't take calls on WhatsApp here — please send us a message and we'll help you right away.",
];
