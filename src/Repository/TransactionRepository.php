<?php

namespace App\Repository;

use App\Entity\Transaction;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use App\Entity\Account;
use App\Enum\TransactionStatus;
use App\Enum\TransactionType;

/**
 * @extends ServiceEntityRepository<Transaction>
 */
class TransactionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Transaction::class);
    }
    public function findForAccounts(array $accounts): array
{
    return $this->createQueryBuilder('t')
        ->andWhere('t.sourceAccount IN (:accounts) OR t.destinationAccount IN (:accounts)')
        ->setParameter('accounts', $accounts)
        ->orderBy('t.createdAt', 'DESC')
        ->getQuery()
        ->getResult();
}
    /** Total of the account's pending withdrawals and transfers (money already "promised"). */
    public function pendingOutgoing(Account $account): float
    {
        $sum = $this->createQueryBuilder('t')
            ->select('COALESCE(SUM(t.amount), 0)')
            ->andWhere('t.sourceAccount = :a')
            ->andWhere('t.status = :s')
            ->andWhere('t.type IN (:types)')
            ->setParameter('a', $account)
            ->setParameter('s', TransactionStatus::PENDING->value)
            ->setParameter('types', [TransactionType::WITHDRAWAL->value, TransactionType::TRANSFER->value])
            ->getQuery()
            ->getSingleScalarResult();

        return (float) $sum;
    }

//    /**
//     * @return Transaction[] Returns an array of Transaction objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('t')
//            ->andWhere('t.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('t.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField($value): ?Transaction
//    {
//        return $this->createQueryBuilder('t')
//            ->andWhere('t.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}
