<?php

namespace App\Services\Invoices;

use RuntimeException;

/**
 * A problem with an invoice or its assignment, with a message meant to be
 * shown to the person importing.
 */
class InvoiceImportException extends RuntimeException {}
