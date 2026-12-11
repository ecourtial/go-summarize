<?php

declare(strict_types=1);

namespace App\Service\Summarizer\Provider;

final readonly class BatchCheckResult
{
    /**
     * @param bool                $finished      true when the provider will not process the batch any further
     * @param list<SummaryResult> $results       only filled when $finished is true
     * @param string|null         $errorMessage  batch-level error (e.g. validation failure), if any
     * @param list<string>        $resultFileIds provider files holding the results (to delete once processed)
     */
    public function __construct(
        public string $status,
        public bool $finished,
        public array $results = [],
        public ?string $errorMessage = null,
        public array $resultFileIds = [],
    ) {
    }
}
