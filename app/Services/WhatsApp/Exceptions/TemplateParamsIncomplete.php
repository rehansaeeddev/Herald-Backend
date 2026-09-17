<?php

namespace App\Services\WhatsApp\Exceptions;

use RuntimeException;

/**
 * A test send was missing a param the template requires (a header media URL, a
 * body variable, or a dynamic button value). Blocked before the API call to
 * avoid Meta error 132012. Surfaced as 422 {code:"params_incomplete"}.
 */
class TemplateParamsIncomplete extends RuntimeException {}
