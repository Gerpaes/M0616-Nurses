<?php

namespace App\Repository;

use App\Entity\Nurse;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Nurse>
 */
class NurseRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Nurse::class);
    }

    /**
     * Partial, case-insensitive match on first name, last name or "firstName lastName",
     * plus an optional exact shift. Empty criteria are ignored.
     *
     * @return Nurse[]
     */
    public function search(?string $name, ?string $shift): array
    {
        $qb = $this->createQueryBuilder('n')
            ->orderBy('n.lastName', 'ASC')
            ->addOrderBy('n.firstName', 'ASC');

        $name = trim($name ?? '');
        if ($name !== '') {
            // "!" is the LIKE escape character, so "%" and "_" are searched literally
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $name);

            $qb->andWhere($qb->expr()->orX(
                "LOWER(n.firstName) LIKE LOWER(:name) ESCAPE '!'",
                "LOWER(n.lastName) LIKE LOWER(:name) ESCAPE '!'",
                "LOWER(CONCAT(n.firstName, ' ', n.lastName)) LIKE LOWER(:name) ESCAPE '!'",
            ))
                ->setParameter('name', '%'.$escaped.'%');
        }

        if ($shift !== null && $shift !== '') {
            $qb->andWhere('n.shift = :shift')
                ->setParameter('shift', $shift);
        }

        return $qb->getQuery()->getResult();
    }

//    /**
//     * @return Nurse[] Returns an array of Nurse objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('n')
//            ->andWhere('n.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('n.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField($value): ?Nurse
//    {
//        return $this->createQueryBuilder('n')
//            ->andWhere('n.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}
