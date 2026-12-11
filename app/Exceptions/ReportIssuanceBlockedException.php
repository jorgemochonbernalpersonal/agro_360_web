<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The data does not allow issuing the report. Retrying cannot fix it, and the message is safe to show to the user.
 */
class ReportIssuanceBlockedException extends RuntimeException {}
