<?php

namespace App\Services\Mail;

use RuntimeException;

/** Thrown when the mail API's send call fails — network error or a non-2xx response. */
final class MailSendException extends RuntimeException
{
}
