<?php

declare(strict_types=1);

namespace App\Exception;

use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * An outgoing HTTP request was refused or aborted for security reasons (forbidden URL, response too large...).
 *
 * Implements the HttpClient TransportExceptionInterface so that callers handle it like any other transport error.
 */
final class UnsafeHttpRequestException extends \RuntimeException implements TransportExceptionInterface
{
}
