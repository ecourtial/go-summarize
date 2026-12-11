<?php

declare(strict_types=1);

namespace App\Service\Summarizer\Provider;

final readonly class SummaryRequest
{
    public function __construct(
        public int $pageId,
        public string $title,
        public string $url,
        public string $content,
    ) {
    }
}
