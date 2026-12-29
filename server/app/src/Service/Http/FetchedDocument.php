<?php

declare(strict_types=1);

namespace App\Service\Http;

final readonly class FetchedDocument
{
    public function __construct(
        public string $content,
        /** Lowercase value of the Content-Type header, empty string if missing. */
        public string $contentType,
    ) {
    }
}
