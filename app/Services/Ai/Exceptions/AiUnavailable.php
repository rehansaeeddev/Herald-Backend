<?php

namespace App\Services\Ai\Exceptions;

/**
 * The AI is temporarily unusable — not configured (no key/model), or the
 * provider couldn't be reached. This is the "degrade gracefully" case: a
 * feature should fall back (e.g. offer no suggestion) rather than 500. It is
 * distinct from {@see AiException}, which is an unexpected provider error.
 */
class AiUnavailable extends AiException {}
