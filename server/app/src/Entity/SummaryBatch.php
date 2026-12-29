<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Trait\DatedResourceTrait;
use App\Repository\SummaryBatchRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A batch of summarization requests sent to the summarizer provider (e.g. an OpenAI Batch).
 * Pages point to their batch through Page::$summaryBatch.
 */
#[ORM\HasLifecycleCallbacks]
#[ORM\Entity(repositoryClass: SummaryBatchRepository::class)]
#[ORM\Table(name: 'summary_batches')]
class SummaryBatch
{
    use DatedResourceTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT, unique: true, nullable: false)]
    public ?int $id = null {
        get => $this->id;
        set {
            if (null !== $this->id) {
                throw new \LogicException('ID is already set and cannot be changed.');
            }

            $this->id = $value;
        }
    }

    /** Name of the provider that holds the batch (e.g. "openai"). */
    #[ORM\Column(type: Types::STRING, length: 50, nullable: false)]
    public string $provider;

    #[ORM\Column(type: Types::STRING, unique: true, nullable: false)]
    public string $providerBatchId;

    #[ORM\Column(type: Types::STRING, nullable: false)]
    public string $inputFileId;

    /** Raw status as reported by the provider (e.g. "in_progress", "completed"). */
    #[ORM\Column(type: Types::STRING, length: 50, nullable: false)]
    public string $status;

    #[ORM\Column(type: Types::INTEGER, nullable: false)]
    public int $pageCount;

    /** Set once the provider reports a final status and the results have been applied. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    public ?\DateTime $finishedAt = null;
}
