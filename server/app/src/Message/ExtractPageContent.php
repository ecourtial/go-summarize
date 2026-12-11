<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Asks the worker to fetch the page and extract its readable content (routed to the "async" transport).
 */
final readonly class ExtractPageContent
{
    public function __construct(public int $pageId)
    {
    }
}
