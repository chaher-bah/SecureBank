<?php

namespace App\Controller;

use App\Entity\Account;
use App\Entity\Customer;
use App\Entity\Loan;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\AccountType;
use App\Enum\LoanStatus;
use App\Enum\TransactionStatus;
use App\Enum\TransactionType;
use App\Enum\UserStatus;
use App\Repository\CustomerRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\ScorePolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdminController extends AbstractController
{
    private const TABS = ['users', 'customers', 'accounts', 'transactions', 'loans', 'history'];
    private const MAX_SCORE = 1000;

    #[Route('/admin', name: 'app_admin')]
    public function index(Request $request, CustomerRepository $customers, EntityManagerInterface $em): Response
    {
        $tab = (string) $request->query->get('tab', 'users');
        if (!in_array($tab, self::TABS, true)) {
            $tab = 'users';
        }

        $accountRepo = $em->getRepository(Account::class);
        $txRepo      = $em->getRepository(Transaction::class);
        $loanRepo    = $em->getRepository(Loan::class);

        return $this->render('admin/index.html.twig', [
            'tab'          => $tab,
            'pendingUsers' => $customers->findByUserStatus(UserStatus::PENDING),
            'allCustomers' => $customers->findBy([], ['id' => 'DESC']),
            // review queue
            'accounts'     => $accountRepo->findBy([
                'status' => [
                    AccountStatus::PENDING->value,
                    AccountStatus::FROZEN->value,
                    AccountStatus::CLOSURE_REQUESTED->value,
                ],
            ]),
            'allAccounts'  => $accountRepo->findBy([], ['id' => 'DESC']),
            'transactions' => $txRepo->findBy(['status' => TransactionStatus::PENDING->value], ['createdAt' => 'ASC']),
            'loans'        => $loanRepo->findBy(['status' => LoanStatus::PENDING->value], ['requestedAt' => 'ASC']),
            'activeLoans'  => $loanRepo->findBy(['status' => LoanStatus::ACTIVE->value], ['requestedAt' => 'ASC']),
            // history (last 50 decisions)
            'historyTx'    => $txRepo->createQueryBuilder('t')
                ->andWhere('t.status != :p')->setParameter('p', TransactionStatus::PENDING->value)
                ->orderBy('t.decidedAt', 'DESC')->setMaxResults(50)
                ->getQuery()->getResult(),
            'historyLoans' => $loanRepo->createQueryBuilder('l')
                ->andWhere('l.status != :p')->setParameter('p', LoanStatus::PENDING->value)
                ->orderBy('l.requestedAt', 'DESC')->setMaxResults(50)
                ->getQuery()->getResult(),
        ]);
    }

    // ---------------- users ----------------

    #[Route('/admin/users/{id}/approve', name: 'app_admin_user_approve', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function approveUser(User $user, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        if ($user->getStatus() !== UserStatus::PENDING) {
            return $this->flashBack('error', 'This registration was already processed.', 'users');
        }
        $score = $this->readScore($request);
        if ($score === null) {
            return $this->flashBack('error', 'Enter a score between 0 and ' . self::MAX_SCORE . '.', 'users');
        }

        $now = new \DateTimeImmutable();
        $user->setStatus(UserStatus::ACTIVE);
        $user->setDecidedAt($now);

        // First approval: activate the account created at registration (or create one)
        $customer = $em->getRepository(Customer::class)->findOneBy(['user' => $user]);
        if ($customer && !$this->hasLiveAccount($customer)) {
            $pending = null;
            foreach ($customer->getAccounts() as $a) {
                if ($a->getStatus() === AccountStatus::PENDING) {
                    $pending = $a;
                    break;
                }
            }

            if ($pending) {
                $this->activate($pending, $score, $now);
            } else {
                $account = new Account();
                $account->setIban($this->newIban());
                $account->setType(AccountType::CHECKING);
                $account->setBalance('0.00');
                $this->activate($account, $score, $now);
                $customer->addAccount($account);
                $em->persist($account);
            }
        }

        $em->flush();

        return $this->flashBack('success', $user->getEmail() . ' approved.', 'users');
    }

    #[Route('/admin/users/{id}/reject', name: 'app_admin_user_reject', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function rejectUser(User $user, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        if ($user->getStatus() !== UserStatus::PENDING) {
            return $this->flashBack('error', 'This registration was already processed.', 'users');
        }

        $user->setStatus(UserStatus::REJECTED);
        $user->setDecidedAt(new \DateTimeImmutable());
        $em->flush();

        return $this->flashBack('success', $user->getEmail() . ' rejected.', 'users');
    }

    #[Route('/admin/users/{id}/block', name: 'app_admin_user_block', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function blockUser(User $user, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        if ($user->getStatus() !== UserStatus::ACTIVE || in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return $this->flashBack('error', 'Only active customers can be blocked.', 'customers');
        }

        $user->setStatus(UserStatus::BLOCKED);
        $user->setDecidedAt(new \DateTimeImmutable());
        $em->flush();

        return $this->flashBack('success', $user->getEmail() . ' blocked.', 'customers');
    }


    /** Blocked -> active. Rejected -> pending again (goes back to the Users tab). */
    #[Route('/admin/users/{id}/reactivate', name: 'app_admin_user_reactivate', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function reactivateUser(User $user, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        $new = match ($user->getStatus()) {
            UserStatus::BLOCKED  => UserStatus::ACTIVE,
            UserStatus::REJECTED => UserStatus::PENDING,
            default              => null,
        };
        if ($new === null) {
            return $this->flashBack('error', 'Nothing to reactivate.', 'customers');
        }

        $user->setStatus($new);
        $user->setDecidedAt($new === UserStatus::ACTIVE ? new \DateTimeImmutable() : null);
        $em->flush();

        return $this->flashBack('success', $user->getEmail() . ' is now ' . $new->value . '.', 'customers');
    }

        // ---------------- delete customer (hard delete) ----------------

    #[Route('/admin/customers/{id}/delete', name: 'app_admin_customer_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function deleteCustomer(Customer $customer, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        $user = $customer->getUser();

        // never delete an admin or yourself
        if ($user && ($user === $this->getUser() || in_array('ROLE_ADMIN', $user->getRoles(), true))) {
            return $this->flashBack('error', 'An admin account cannot be deleted here.', 'customers');
        }

        // typed confirmation: the customer's email (or DELETE if there is no login attached)
        $expected = $user ? (string) $user->getEmail() : 'DELETE';
        if (strcasecmp(trim((string) $request->request->get('confirm_email')), $expected) !== 0) {
            return $this->flashBack('error', 'Confirmation text does not match. Nothing was deleted.', 'customers');
        }

        $name       = trim($customer->getFirstName() . ' ' . $customer->getLastName());
        $customerId = $customer->getId();
        $userId     = $user?->getId();
        $accountIds = array_map(fn (Account $a) => $a->getId(), $customer->getAccounts()->toArray());

        $counts = $em->wrapInTransaction(function () use ($em, $accountIds, $customerId, $userId): array {
            $tx = $loans = 0;

            if ($accountIds) {
                $tx = $em->createQuery(
                    'DELETE FROM App\Entity\Transaction t
                     WHERE t.sourceAccount IN (:ids) OR t.destinationAccount IN (:ids)'
                )->setParameter('ids', $accountIds)->execute();

                $loans = $em->createQuery('DELETE FROM App\Entity\Loan l WHERE l.account IN (:ids)')
                    ->setParameter('ids', $accountIds)->execute();

                $em->createQuery('DELETE FROM App\Entity\Account a WHERE a.id IN (:ids)')
                    ->setParameter('ids', $accountIds)->execute();
            }

            $em->createQuery('DELETE FROM App\Entity\Customer c WHERE c.id = :id')
                ->setParameter('id', $customerId)->execute();

            if ($userId !== null) {
                $em->createQuery('DELETE FROM App\Entity\User u WHERE u.id = :id')
                    ->setParameter('id', $userId)->execute();
            }

            return ['tx' => $tx, 'loans' => $loans];
        });

        $em->clear(); // bulk DQL bypassed the unit of work

        return $this->flashBack('success', sprintf(
            '%s deleted with %d account(s), %d transaction(s) and %d loan(s).',
            $name, count($accountIds), $counts['tx'], $counts['loans']
        ), 'customers');
    }
    // ---------------- accounts ----------------

    #[Route('/admin/accounts/{id}/{status}', name: 'app_admin_account_status',
        requirements: ['id' => '\d+', 'status' => 'active|frozen|closed'], methods: ['POST'])]
    public function accountStatus(Account $account, string $status, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        $from = $account->getStatus();
        $to   = AccountStatus::from($status);

        $allowed = match ($from) {
            AccountStatus::PENDING, AccountStatus::CLOSURE_REQUESTED => [AccountStatus::ACTIVE, AccountStatus::CLOSED],
            AccountStatus::ACTIVE => [AccountStatus::FROZEN, AccountStatus::CLOSED],
            AccountStatus::FROZEN => [AccountStatus::ACTIVE, AccountStatus::CLOSED],
            default               => [],
        };
        if (!in_array($to, $allowed, true)) {
            return $this->flashBack('error', 'This change is not allowed.', 'accounts');
        }

        if ($to === AccountStatus::CLOSED) {
            if ((float) $account->getBalance() > 0) {
                return $this->flashBack('error', 'The balance must be 0 before closing the account.', 'accounts');
            }
            foreach ($account->getLoans() as $loan) {
                if (in_array($loan->getStatus(), [LoanStatus::PENDING, LoanStatus::ACTIVE], true)) {
                    return $this->flashBack('error', 'The account still has a pending or active loan.', 'accounts');
                }
            }
        }

        if ($from === AccountStatus::PENDING && $to === AccountStatus::ACTIVE) {
            if ($account->getCustomer()?->getUser()?->getStatus() !== UserStatus::ACTIVE) {
                return $this->flashBack('error', 'Approve the customer first (Users tab).', 'accounts');
            }
            $score = $this->readScore($request) ?? ((int) $account->getScore() > 0 ? (int) $account->getScore() : null);
            if ($score === null) {
                return $this->flashBack('error', 'Enter a score between 0 and ' . self::MAX_SCORE . '.', 'accounts');
            }
            $account->setScore($score);
            $account->setScoreUpdatedAt(new \DateTimeImmutable());
        }

        $account->setStatus($to);
        $em->flush();

        return $this->flashBack('success', 'Account ' . $account->getIban() . ' is now ' . $to->value . '.', 'accounts');
    }

    #[Route('/admin/accounts/{id}/score', name: 'app_admin_account_score', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function accountScore(Account $account, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        $score = $this->readScore($request);
        if ($score === null) {
            return $this->flashBack('error', 'Enter a score between 0 and ' . self::MAX_SCORE . '.', 'accounts');
        }
        if ($account->getStatus() === AccountStatus::CLOSED) {
            return $this->flashBack('error', 'A closed account cannot be changed.', 'accounts');
        }

        $account->setScore($score);
        $account->setScoreUpdatedAt(new \DateTimeImmutable());
        $em->flush();

        return $this->flashBack('success', 'Score of ' . $account->getIban() . ' set to ' . $score . '.', 'accounts');
    }

    // ---------------- transactions ----------------
    #[Route('/admin/transactions/{id}/approve', name: 'app_admin_tx_approve', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function approveTx(Transaction $tx, Request $request, EntityManagerInterface $em, ScorePolicy $scores): Response
    {
        $this->checkToken($request);

        [$type, $message] = $em->wrapInTransaction(function () use ($tx, $em, $scores): array {
            $em->refresh($tx, LockMode::PESSIMISTIC_WRITE);
            if ($tx->getStatus() !== TransactionStatus::PENDING) {
                return ['error', 'This transaction was already processed.'];
            }

            $source = $tx->getSourceAccount();
            $dest   = $tx->getDestinationAccount();

            // lock accounts in id order to avoid deadlocks
            $toLock = $source === $dest ? [$source] : [$source, $dest];
            usort($toLock, fn (Account $a, Account $b) => $a->getId() <=> $b->getId());
            foreach ($toLock as $acc) {
                $em->refresh($acc, LockMode::PESSIMISTIC_WRITE);
                if ($acc->getStatus() !== AccountStatus::ACTIVE) {
                    return ['error', 'Account ' . $acc->getIban() . ' is not active.'];
                }
            }

            $amount = (string) $tx->getAmount();
            switch ($tx->getType()) {
                case TransactionType::DEPOSIT:
                    $this->credit($dest, $amount);
                    break;
                case TransactionType::WITHDRAWAL:
                    if (!$this->debit($source, $amount)) {
                        return ['error', 'Insufficient balance on ' . $source->getIban() . '.'];
                    }
                    break;
                case TransactionType::TRANSFER:
                    if (!$this->debit($source, $amount)) {
                        return ['error', 'Insufficient balance on ' . $source->getIban() . '.'];
                    }
                    $this->credit($dest, $amount);
                    break;
            }

            $points = $scores->award($tx);

            $tx->setStatus(TransactionStatus::COMPLETED);
            $tx->setDecidedAt(new \DateTimeImmutable());
            $tx->setDecidedBy($this->getUser());

            return ['success', ucfirst($tx->getType()->value) . ' approved, balance updated.'
                . ($points > 0 ? ' Score +' . $points . '.' : '')];
        });

        return $this->flashBack($type, $message, 'transactions');
    }
    #[Route('/admin/transactions/{id}/reject', name: 'app_admin_tx_reject', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function rejectTx(Transaction $tx, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        if ($tx->getStatus() !== TransactionStatus::PENDING) {
            return $this->flashBack('error', 'This transaction was already processed.', 'transactions');
        }

        $tx->setStatus(TransactionStatus::REJECTED);
        $tx->setRejectionReason(trim((string) $request->request->get('reason')) ?: null);
        $tx->setDecidedAt(new \DateTimeImmutable());
        $tx->setDecidedBy($this->getUser());
        $em->flush();

        return $this->flashBack('success', 'Transaction rejected.', 'transactions');
    }

    // ---------------- loans ----------------

    #[Route('/admin/loans/{id}/approve', name: 'app_admin_loan_approve', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function approveLoan(Loan $loan, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        [$type, $message] = $em->wrapInTransaction(function () use ($loan, $em): array {
            $em->refresh($loan, LockMode::PESSIMISTIC_WRITE);
            if ($loan->getStatus() !== LoanStatus::PENDING) {
                return ['error', 'This loan was already processed.'];
            }

            $account = $loan->getAccount();
            if ($account === null) {
                return ['error', 'This loan has no account.'];
            }
            $em->refresh($account, LockMode::PESSIMISTIC_WRITE);
            if ($account->getStatus() !== AccountStatus::ACTIVE) {
                return ['error', 'The account is not active.'];
            }

            $now = new \DateTimeImmutable();
            $loan->setStatus(LoanStatus::ACTIVE);
            $loan->setDecidedAt($now);
            $loan->setDecidedBy($this->getUser());

            // Pay out the loan and keep a trace in the transactions
            $this->credit($account, $loan->getAmount());

            $tx = new Transaction();
            $tx->setAmount($loan->getAmount());
            $tx->setType(TransactionType::DEPOSIT);
            $tx->setStatus(TransactionStatus::COMPLETED);
            $tx->setLabel('Loan disbursement');
            $tx->setSourceAccount($account);
            $tx->setDestinationAccount($account);
            $tx->setCreatedAt($now);
            $tx->setDecidedAt($now);
            $tx->setDecidedBy($this->getUser());
            $em->persist($tx);

            return ['success', 'Loan approved and paid out.'];
        });

        return $this->flashBack($type, $message, 'loans');
    }

    #[Route('/admin/loans/{id}/reject', name: 'app_admin_loan_reject', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function rejectLoan(Loan $loan, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        if ($loan->getStatus() !== LoanStatus::PENDING) {
            return $this->flashBack('error', 'This loan was already processed.', 'loans');
        }

        $loan->setStatus(LoanStatus::REJECTED);
        $loan->setDecidedAt(new \DateTimeImmutable());
        $loan->setDecidedBy($this->getUser());
        $em->flush();

        return $this->flashBack('success', 'Loan rejected.', 'loans');
    }

    #[Route('/admin/loans/{id}/payoff', name: 'app_admin_loan_payoff', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function payOffLoan(Loan $loan, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        if ($loan->getStatus() !== LoanStatus::ACTIVE) {
            return $this->flashBack('error', 'Only an active loan can be marked as paid off.', 'loans');
        }

        $loan->setStatus(LoanStatus::PAID_OFF);
        $em->flush();

        return $this->flashBack('success', 'Loan marked as paid off.', 'loans');
    }

    // ---------------- helpers ----------------

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid('admin_action', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid token.');
        }
    }

    private function back(string $tab): Response
    {
        return $this->redirectToRoute('app_admin', ['tab' => $tab]);
    }

    private function flashBack(string $type, string $message, string $tab): Response
    {
        $this->addFlash($type, $message);

        return $this->back($tab);
    }

    /** Returns the posted score (0..MAX_SCORE) or null if missing/invalid. */
    private function readScore(Request $request): ?int
    {
        $raw = trim((string) $request->request->get('score'));
        if ($raw === '' || !ctype_digit($raw)) {
            return null;
        }
        $score = (int) $raw;

        return $score <= self::MAX_SCORE ? $score : null;
    }

    private function activate(Account $account, int $score, \DateTimeImmutable $now): void
    {
        $account->setStatus(AccountStatus::ACTIVE);
        $account->setScore($score);
        $account->setScoreUpdatedAt($now);
    }

    private function hasLiveAccount(Customer $customer): bool
    {
        foreach ($customer->getAccounts() as $a) {
            if (in_array($a->getStatus(), [AccountStatus::ACTIVE, AccountStatus::FROZEN, AccountStatus::CLOSURE_REQUESTED], true)) {
                return true;
            }
        }

        return false;
    }

    private function newIban(): string
    {
        return sprintf('TN59%08d%08d', random_int(0, 99999999), random_int(0, 99999999));
    }

    private function credit(Account $account, string $amount): void
    {
        $account->setBalance(number_format(round((float) $account->getBalance() + (float) $amount, 2), 2, '.', ''));
    }

    private function debit(Account $account, string $amount): bool
    {
        $new = round((float) $account->getBalance() - (float) $amount, 2);
        if ($new < 0) {
            return false;
        }
        $account->setBalance(number_format($new, 2, '.', ''));

        return true;
    }
}