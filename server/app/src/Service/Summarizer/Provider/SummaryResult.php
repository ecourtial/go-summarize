<?php

declare(strict_types=1);

namespace App\Service\Summarizer\Provider;

/**
 * Result for one page of a batch: either a summary or an error.
 */
final readonly class SummaryResult
{
    public function __construct(
        public int $pageId,
        public ?string $summary,
        public ?string $error = null,
    ) {
    }
}
