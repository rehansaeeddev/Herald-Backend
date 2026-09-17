<?php

namespace App\Services\Contacts\Exceptions;

use RuntimeException;

/** The CSV had a header but no data rows. */
class EmptyImport extends RuntimeException {}
