<?php

namespace App\Services\WhatsApp\Exceptions;

use RuntimeException;

/**
 * A template test-send was aimed at a number that isn't one of the merchant's
 * saved test numbers. Test sends skip the consent gate, so they're restricted to
 * the merchant's own numbers. Surfaced as 422 {code:"not_a_test_number"}.
 */
class NotATestNumber extends RuntimeException {}
