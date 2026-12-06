<?php

namespace App\Service;

use App\Entity\Account;
use App\Enum\AccountStatus;
use App\Enum\LoanStatus;

class LoanPolicy
{
    public const MIN_MONTHS = 6;
    public const MAX_MONTHS = 60;

    /** @return array{max: int, rate: float}|null */
    public function offerFor(int $score): ?array
    {
        return match (true) {
            $score >= 800 => ['max' => 50000, 'rate' => 6.0],
            $score >= 600 => ['max' => 20000, 'rate' => 9.0],
            $score >= 400 => ['max' => 5000,  'rate' => 12.0],
            default       => null,
        };
    }

    /** @return array{eligible: bool, reason: ?string, max: ?int, rate: ?float} */
    public function check(Account $account): array
    {
        $offer = $this->offerFor((int) $account->getScore());
        $reason = null;

        if ($account->getStatus() !== AccountStatus::ACTIVE) {
            $reason = 'Account is not active';
        } elseif ($offer === null) {
            $reason = 'Score too low (minimum 400)';
        } else {
            foreach ($account->getLoans() as $loan) {
                if (in_array($loan->getStatus(), [LoanStatus::PENDING, LoanStatus::ACTIVE], true)) {
                    $reason = 'A loan is already pending or active';
                    break;
                }
            }
        }

        return [
            'eligible' => $reason === null,
            'reason'   => $reason,
            'max'      => $offer['max'] ?? null,
            'rate'     => $offer['rate'] ?? null,
        ];
    }
}