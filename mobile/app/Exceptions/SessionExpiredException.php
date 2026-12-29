<?php

declare(strict_types=1);

namespace App\Exceptions;

/** The backend rejected the stored API token (HTTP 401). */
class SessionExpiredException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Session expired. Please sign in again.');
    }
}
