<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Page;
use App\Entity\SummaryBatch;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SummaryBatch>
 */
class SummaryBatchRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SummaryBatch::class);
    }

    public function save(SummaryBatch $batch, bool $flush = false): void
    {
        $this->getEntityManager()->persist($batch);

        if (true === $flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * @return list<SummaryBatch>
     */
    public function findUnfinished(): array
    {
        /** @var list<SummaryBatch> $batches */
        $batches = $this->createQueryBuilder('b')
            ->where('b.finishedAt IS NULL')
            ->orderBy('b.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $batches;
    }

    /**
     * Pages referencing a deleted batch get a NULL foreign key (ON DELETE SET NULL).
     */
    public function deleteOldFinishedBatches(): void
    {
        $limitDate = new \DateTime('-'.Page::PAGE_LIMIT_AGE.' days');

        $this->createQueryBuilder('b')
            ->delete()
            ->where('b.finishedAt IS NOT NULL')
            ->andWhere('b.createdAt < :limitDate')
            ->setParameter('limitDate', $limitDate)
            ->getQuery()
            ->execute();
    }
}
