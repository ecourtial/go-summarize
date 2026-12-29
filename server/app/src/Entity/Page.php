<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\DateFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExistsFilter;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Entity\Trait\DatedResourceTrait;
use App\Enum\PageStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\HasLifecycleCallbacks]
#[ORM\Entity()]
#[ORM\Table(name: 'pages')]
#[ORM\Index(columns: ['status'])]
#[UniqueEntity(
    fields: ['url'],
    message: 'This URL already exists.'
)]
#[ApiResource(
    shortName: 'Page',
    operations: [
        new Get(security: 'is_granted("ROLE_USER")'),
        new GetCollection(security: 'is_granted("ROLE_USER")'),
        new Post(security: 'is_granted("ROLE_USER")'),
        new Patch(security: 'is_granted("ROLE_USER")'),
        new Delete(security: 'is_granted("ROLE_USER")'),
    ],
    extraProperties: ['standard_put' => true]
)]
#[ApiFilter(SearchFilter::class, properties: ['status'])]
#[ApiFilter(DateFilter::class, properties: ['processedAt'])]
#[ApiFilter(ExistsFilter::class, properties: ['processedAt'])]
class Page
{
    use DatedResourceTrait;

    public const int PAGE_LIMIT_AGE = 90;
    public const int MAX_PROCESSING_ATTEMPTS = 3;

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

    #[ORM\ManyToOne(targetEntity: Feed::class, inversedBy: 'pages')]
    #[ApiProperty(readable: true, writable: true)]
    public Feed $feed;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: false)]
    #[ApiProperty(readable: true, writable: true)]
    public \DateTime $publishedAt;

    #[ORM\Column(type: Types::STRING, unique: true, nullable: false)]
    #[ApiProperty(readable: true, writable: true)]
    #[Assert\Url(protocols: ['http', 'https'], requireTld: true)]
    public string $url;

    #[ORM\Column(type: Types::STRING, unique: false, nullable: false)]
    #[ApiProperty(readable: true, writable: true)]
    public string $title;

    #[ORM\Column(type: Types::STRING, nullable: false)]
    #[ApiProperty(readable: true, writable: true)]
    public string $description;

    #[ORM\Column(type: Types::ENUM, nullable: false, enumType: PageStatus::class)]
    #[Assert\NotNull]
    public PageStatus $status;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    #[ApiProperty(readable: true, writable: true)]
    public \DateTime $processedAt;

    /** Readable text extracted from the page (article + reader comments), sent to the summarizer. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[ApiProperty(readable: false, writable: false)]
    public ?string $content = null;

    /** Markdown summary produced by the summarizer. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[ApiProperty(readable: true, writable: false)]
    public ?string $summary = null;

    /** Number of failed attempts (extraction or summarization). */
    #[ORM\Column(type: Types::INTEGER, nullable: false, options: ['default' => 0])]
    #[ApiProperty(readable: true, writable: false)]
    public int $processingAttempts = 0;

    #[ORM\Column(type: Types::STRING, nullable: true)]
    #[ApiProperty(readable: true, writable: false)]
    public ?string $lastError = null;

    /** When the summary was sent by email (app:summarizer:send-digest). Null = not sent yet. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    #[ApiProperty(readable: false, writable: false)]
    public ?\DateTime $summaryEmailedAt = null;

    #[ORM\ManyToOne(targetEntity: SummaryBatch::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[ApiProperty(readable: false, writable: false)]
    public ?SummaryBatch $summaryBatch = null;

    /**
     * Sends the page back to $retryStatus, or to SUMMARY_FAILED once the maximum number of attempts is reached.
     */
    public function recordProcessingFailure(string $error, PageStatus $retryStatus): void
    {
        ++$this->processingAttempts;
        $this->lastError = mb_substr($error, 0, 255);
        $this->status = $this->processingAttempts >= self::MAX_PROCESSING_ATTEMPTS ? PageStatus::SUMMARY_FAILED : $retryStatus;
    }
}
