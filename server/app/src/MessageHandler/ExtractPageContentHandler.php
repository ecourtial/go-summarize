<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ExtractPageContent;
use App\Service\Summarizer\SummarizationWorkflow;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ExtractPageContentHandler
{
    public function __construct(private SummarizationWorkflow $workflow)
    {
    }

    public function __invoke(ExtractPageContent $message): void
    {
        $this->workflow->extractContent($message->pageId);
    }
}
