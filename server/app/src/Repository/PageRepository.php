<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Page;
use App\Entity\SummaryBatch;
use App\Enum\PageStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Page>
 */
class PageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Page::class);
    }

    public function findOneByUrl(string $url): ?Page
    {
        return $this->findOneBy(['url' => $url]);
    }

    public function save(Page $page, bool $flush = false): void
    {
        $this->getEntityManager()->persist($page);

        if (true === $flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Pages waiting for content extraction: the ones marked TO_SUMMARIZE, plus the ones stuck in
     * PENDING_CONTENT_EXTRACTION since before $stuckBefore (e.g. message lost or worker down).
     *
     * @return list<Page>
     */
    public function findPagesToExtract(\DateTimeInterface $stuckBefore, int $limit): array
    {
        /** @var list<Page> $pages */
        $pages = $this->createQueryBuilder('p')
            ->where('p.status = :toSummarize')
            ->orWhere('(p.status = :pendingExtraction AND p.updatedAt < :stuckBefore)')
            ->setParameter('toSummarize', PageStatus::TO_SUMMARIZE)
            ->setParameter('pendingExtraction', PageStatus::PENDING_CONTENT_EXTRACTION)
            ->setParameter('stuckBefore', $stuckBefore)
            ->orderBy('p.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $pages;
    }

    /**
     * @return list<Page>
     */
    public function findByStatus(PageStatus $status, ?int $limit = null): array
    {
        /** @var list<Page> $pages */
        $pages = $this->findBy(['status' => $status], ['id' => 'ASC'], $limit);

        return $pages;
    }

    /**
     * @return list<Page>
     */
    public function findPendingSummaryInBatch(SummaryBatch $batch): array
    {
        /** @var list<Page> $pages */
        $pages = $this->findBy(['summaryBatch' => $batch, 'status' => PageStatus::PENDING_SUMMARY], ['id' => 'ASC']);

        return $pages;
    }

    /**
     * Summarized pages whose summary has not been emailed yet, oldest summary first.
     *
     * @return list<Page>
     */
    public function findSummariesToEmail(int $limit): array
    {
        /** @var list<Page> $pages */
        $pages = $this->createQueryBuilder('p')
            ->where('p.status = :done')
            ->andWhere('p.summary IS NOT NULL')
            ->andWhere('p.summaryEmailedAt IS NULL')
            ->setParameter('done', PageStatus::DONE)
            ->orderBy('p.processedAt', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $pages;
    }

    public function deleteOldPages(): void
    {
        $now = new \DateTimeImmutable();
        $limitDate = $now->modify('-'.Page::PAGE_LIMIT_AGE.'days');

        $this->createQueryBuilder('p')
            ->delete()
            ->where('p.createdAt < :now')
            ->setParameter('now', $limitDate)
            ->getQuery()
            ->execute();
    }
}
