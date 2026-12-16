<?php

namespace App\Service;

use App\Entity\Account;
use App\Entity\Transaction;
use App\Enum\TransactionType;

class ScorePolicy
{
    public const MAX_SCORE = 1000;
    private const MIN_AMOUNT = 100.0;

    /** [highest amount of the tier (inclusive), points] */
    private const DEPOSIT_TIERS = [[600, 100], [2000, 150], [PHP_INT_MAX, 200]];
    private const SPEND_TIERS   = [[600, 20],  [2000, 40],  [PHP_INT_MAX, 60]];

    /** Call once when a transaction is completed. Returns the points awarded (0 if none). */
    public function award(Transaction $tx): int
    {
        $source = $tx->getSourceAccount();
        $dest   = $tx->getDestinationAccount();

        [$account, $points] = match ($tx->getType()) {
            TransactionType::DEPOSIT    => [$dest, $this->points($tx, self::DEPOSIT_TIERS)],
            TransactionType::WITHDRAWAL => [$source, $this->points($tx, self::SPEND_TIERS)],
            TransactionType::TRANSFER   => [$source, $this->sameOwner($source, $dest) ? 0 : $this->points($tx, self::SPEND_TIERS)],
        };

        if ($account === null || $points <= 0) {
            return 0;
        }

        $account->setScore(min(self::MAX_SCORE, (int) $account->getScore() + $points));
        $account->setScoreUpdatedAt(new \DateTimeImmutable());

        return $points;
    }

    private function points(Transaction $tx, array $tiers): int
    {
        $amount = (float) $tx->getAmount();
        if ($amount < self::MIN_AMOUNT) {
            return 0;
        }
        foreach ($tiers as [$upTo, $points]) {
            if ($amount <= $upTo) {
                return $points;
            }
        }

        return 0;
    }

    private function sameOwner(?Account $a, ?Account $b): bool
    {
        return $a?->getCustomer()?->getId() !== null
            && $a->getCustomer()->getId() === $b?->getCustomer()?->getId();
    }
}