<?php

declare(strict_types=1);

namespace App\Service\Summarizer\Provider;

final readonly class SubmittedBatch
{
    public function __construct(
        public string $providerBatchId,
        public string $inputFileId,
        public string $status,
    ) {
    }
}
