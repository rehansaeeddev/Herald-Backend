<?php

namespace App\Services\Contacts\Exceptions;

use RuntimeException;

/** The CSV exceeds the maximum number of rows we import in one run. */
class ImportTooLarge extends RuntimeException {}
