<?php

namespace App\Controller;

use App\Entity\Account;
use App\Entity\Loan;
use App\Enum\LoanStatus;
use App\Service\LoanPolicy;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class LoanController extends AbstractController
{
    #[Route('/dashboard/loans/request', name: 'app_loan_request', methods: ['POST'])]
    public function request(Request $r, EntityManagerInterface $em, LoanPolicy $policy): Response
    {
        $back = $this->redirectToRoute('app_dashboard', ['tab' => 'loans']);

        if (!$this->isCsrfTokenValid('dash', (string) $r->request->get('_token'))) {
            $this->addFlash('error', 'Invalid form, please try again.');
            return $back;
        }

        /** @var \App\Entity\User $me */
        $me = $this->getUser();
        $account = $em->getRepository(Account::class)->find((int) $r->request->get('account_id'));
        if (!$account || $account->getCustomer()?->getUser()?->getId() !== $me->getId()) {
            $this->addFlash('error', 'Invalid account.');
            return $back;
        }

        $check = $policy->check($account);
        if (!$check['eligible']) {
            $this->addFlash('error', 'Not eligible: ' . $check['reason'] . '.');
            return $back;
        }

        $amount = (float) str_replace(',', '.', (string) $r->request->get('amount'));
        $months = (int) $r->request->get('months');

        if ($amount <= 0 || $amount > $check['max']) {
            $this->addFlash('error', sprintf('Amount must be between 1 and %d TND for your score.', $check['max']));
            return $back;
        }
        if ($months < LoanPolicy::MIN_MONTHS || $months > LoanPolicy::MAX_MONTHS) {
            $this->addFlash('error', sprintf('Duration must be between %d and %d months.', LoanPolicy::MIN_MONTHS, LoanPolicy::MAX_MONTHS));
            return $back;
        }

        $loan = new Loan();
        $loan->setAmount(number_format($amount, 2, '.', ''));
        $loan->setInterestRate(number_format($check['rate'], 2, '.', ''));
        $loan->setDurationMonths($months);
        $loan->setScoreAtRequest((int) $account->getScore());
        $loan->setStatus(LoanStatus::PENDING);
        $loan->setRequestedAt(new \DateTimeImmutable());

        $account->addLoan($loan);
        $em->persist($loan);
        $em->flush();

        $this->addFlash('success', 'Loan request sent. An admin will review it.');

        return $back;
    }
}