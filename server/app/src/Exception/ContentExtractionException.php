<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * The content of a page could not be extracted (unsupported content type, no readable article...).
 */
final class ContentExtractionException extends \RuntimeException
{
}
