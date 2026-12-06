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
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdminController extends AbstractController
{
    #[Route('/admin', name: 'app_admin')]
    public function index(Request $request, CustomerRepository $customers, EntityManagerInterface $em): Response
    {
        $tab = (string) $request->query->get('tab', 'users');
        if (!in_array($tab, ['users', 'accounts', 'transactions', 'loans'], true)) {
            $tab = 'users';
        }

        return $this->render('admin/index.html.twig', [
            'tab'          => $tab,
            'pendingUsers' => $customers->findByUserStatus(UserStatus::PENDING),
            'accounts'     => $em->getRepository(Account::class)->findBy([
                'status' => [
                    AccountStatus::PENDING->value,
                    AccountStatus::FROZEN->value,
                    AccountStatus::CLOSURE_REQUESTED->value,
                ],
            ]),
            'transactions' => $em->getRepository(Transaction::class)->findBy(
                ['status' => TransactionStatus::PENDING->value], ['createdAt' => 'ASC']
            ),
            'loans'        => $em->getRepository(Loan::class)->findBy(
                ['status' => LoanStatus::PENDING->value], ['requestedAt' => 'ASC']
            ),
        ]);
    }

    // ---------------- users ----------------

    #[Route('/admin/users/{id}/approve', name: 'app_admin_user_approve', methods: ['POST'])]
    public function approveUser(User $user, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        $user->setStatus(UserStatus::ACTIVE);
        $user->setDecidedAt(new \DateTimeImmutable());

        // First account is created when the user is approved
        $customer = $em->getRepository(Customer::class)->findOneBy(['user' => $user]);
        if ($customer && $customer->getAccounts()->isEmpty()) {
            $account = new Account();
            $account->setIban(sprintf('TN59%08d%08d', random_int(0, 99999999), random_int(0, 99999999)));
            $account->setType(AccountType::CHECKING);
            $account->setStatus(AccountStatus::ACTIVE);
            $account->setBalance('0.00');
            $account->setScore(500);
            $account->setScoreUpdatedAt(new \DateTimeImmutable());
            $customer->addAccount($account);
            $em->persist($account);
        }

        $em->flush();
        $this->addFlash('success', $user->getEmail() . ' approved.');

        return $this->back('users');
    }

    #[Route('/admin/users/{id}/reject', name: 'app_admin_user_reject', methods: ['POST'])]
    public function rejectUser(User $user, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        $user->setStatus(UserStatus::REJECTED);
        $user->setDecidedAt(new \DateTimeImmutable());
        $em->flush();
        $this->addFlash('success', $user->getEmail() . ' rejected.');

        return $this->back('users');
    }

    // ---------------- accounts ----------------

    #[Route('/admin/accounts/{id}/{status}', name: 'app_admin_account_status',
        requirements: ['id' => '\d+', 'status' => 'active|closed'], methods: ['POST'])]
    public function accountStatus(Account $account, string $status, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        $account->setStatus(AccountStatus::from($status));
        $em->flush();
        $this->addFlash('success', 'Account ' . $account->getIban() . ' is now ' . $status . '.');

        return $this->back('accounts');
    }

    // ---------------- transactions ----------------

    #[Route('/admin/transactions/{id}/approve', name: 'app_admin_tx_approve', methods: ['POST'])]
    public function approveTx(Transaction $tx, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        if ($tx->getStatus() !== TransactionStatus::PENDING) {
            return $this->back('transactions');
        }
        if ($tx->getType() !== TransactionType::DEPOSIT) {
            $this->addFlash('error', 'Only deposits can be approved for now (transfers come next).');
            return $this->back('transactions');
        }

        $this->credit($tx->getDestinationAccount(), $tx->getAmount());

        $tx->setStatus(TransactionStatus::COMPLETED);
        $tx->setDecidedAt(new \DateTimeImmutable());
        $tx->setDecidedBy($this->getUser());
        $em->flush();

        $this->addFlash('success', 'Deposit approved, balance updated.');

        return $this->back('transactions');
    }

    #[Route('/admin/transactions/{id}/reject', name: 'app_admin_tx_reject', methods: ['POST'])]
    public function rejectTx(Transaction $tx, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        if ($tx->getStatus() === TransactionStatus::PENDING) {
            $tx->setStatus(TransactionStatus::REJECTED);
            $tx->setRejectionReason(trim((string) $request->request->get('reason')) ?: null);
            $tx->setDecidedAt(new \DateTimeImmutable());
            $tx->setDecidedBy($this->getUser());
            $em->flush();
            $this->addFlash('success', 'Transaction rejected.');
        }

        return $this->back('transactions');
    }

    // ---------------- loans ----------------

    #[Route('/admin/loans/{id}/approve', name: 'app_admin_loan_approve', methods: ['POST'])]
    public function approveLoan(Loan $loan, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        if ($loan->getStatus() !== LoanStatus::PENDING) {
            return $this->back('loans');
        }

        $account = $loan->getAccount();
        $now = new \DateTimeImmutable();

        $loan->setStatus(LoanStatus::ACTIVE);
        $loan->setDecidedAt($now);
        $loan->setDecidedBy($this->getUser());

        // Pay out the loan on the account and keep a trace in the transactions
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

        $em->flush();
        $this->addFlash('success', 'Loan approved and paid out.');

        return $this->back('loans');
    }

    #[Route('/admin/loans/{id}/reject', name: 'app_admin_loan_reject', methods: ['POST'])]
    public function rejectLoan(Loan $loan, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);

        if ($loan->getStatus() === LoanStatus::PENDING) {
            $loan->setStatus(LoanStatus::REJECTED);
            $loan->setDecidedAt(new \DateTimeImmutable());
            $loan->setDecidedBy($this->getUser());
            $em->flush();
            $this->addFlash('success', 'Loan rejected.');
        }

        return $this->back('loans');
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

    private function credit(Account $account, string $amount): void
    {
        $account->setBalance(number_format(round((float) $account->getBalance() + (float) $amount, 2), 2, '.', ''));
    }
}   