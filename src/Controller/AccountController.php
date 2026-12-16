<?php

namespace App\Controller;

use App\Entity\Account;
use App\Entity\Transaction;
use App\Repository\TransactionRepository;
use App\Enum\AccountStatus;
use App\Enum\AccountType;
use App\Enum\LoanStatus;
use App\Enum\TransactionStatus;
use App\Enum\TransactionType;
use App\Repository\CustomerRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/dashboard/accounts')]
class AccountController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private CustomerRepository $customers,
        private TransactionRepository $transactions
    ) {
    }

    #[Route('/new', name: 'app_account_new', methods: ['POST'])]
    public function new(Request $r): Response
    {
        if (!$this->csrfOk($r)) {
            return $this->fail('Invalid form, please try again.');
        }

        $customer = $this->customers->findOneBy(['user' => $this->getUser()]);
        $type = AccountType::tryFrom((string) $r->request->get('type'));
        if (!$customer || !$type) {
            return $this->fail('Invalid request.');
        }

        // A new account starts with the same score as the customer's first account
        $first = $customer->getAccounts()->first();

        $account = new Account();
        $account->setIban(sprintf('TN59%08d%08d', random_int(0, 99999999), random_int(0, 99999999)));
        $account->setType($type);
        $account->setStatus(AccountStatus::PENDING);
        $account->setBalance('0.00');
        $account->setScore($first ? $first->getScore() : 500);
        $account->setScoreUpdatedAt(new \DateTimeImmutable());

        if ($error = $this->applyBusiness($account, $r)) {
            return $this->fail($error);
        }

        $customer->addAccount($account);
        $this->em->persist($account);
        $this->em->flush();

        return $this->ok('Account request sent. It becomes active once an admin approves it.');
    }

    #[Route('/type', name: 'app_account_type', methods: ['POST'])]
    public function changeType(Request $r): Response
    {
        if (!$this->csrfOk($r)) {
            return $this->fail('Invalid form, please try again.');
        }

        $account = $this->ownAccount($r);
        $type = AccountType::tryFrom((string) $r->request->get('type'));
        if (!$account || !$type) {
            return $this->fail('Invalid request.');
        }
        if ($account->getStatus() !== AccountStatus::ACTIVE) {
            return $this->fail('Only an active account can change type.');
        }
        if ($account->getType() === $type) {
            return $this->fail('The account already has this type.');
        }

        $account->setType($type);
        if ($error = $this->applyBusiness($account, $r)) {
            return $this->fail($error);
        }

        $account->setStatus(AccountStatus::FROZEN);
        $this->em->flush();

        $this->addFlash('warning', 'Account type changed. The account is frozen until an admin reviews the change.');

        return $this->back();
    }

    #[Route('/close', name: 'app_account_close', methods: ['POST'])]
    public function close(Request $r): Response
    {
        if (!$this->csrfOk($r)) {
            return $this->fail('Invalid form, please try again.');
        }

        $account = $this->ownAccount($r);
        if (!$account || $account->getStatus() !== AccountStatus::ACTIVE) {
            return $this->fail('Only an active account can be closed.');
        }

        foreach ($account->getLoans() as $loan) {
            if (in_array($loan->getStatus(), [LoanStatus::PENDING, LoanStatus::ACTIVE], true)) {
                return $this->fail('This account has a pending or active loan.');
            }
        }

        $account->setStatus(AccountStatus::CLOSURE_REQUESTED);
        $this->em->flush();

        return $this->ok('Closure request sent. An admin will review it.');
    }

    #[Route('/deposit', name: 'app_account_deposit', methods: ['POST'])]
    public function deposit(Request $r): Response
    {
        if (!$this->csrfOk($r)) {
            return $this->fail('Invalid form, please try again.');
        }

        $account = $this->ownAccount($r);
        if (!$account || $account->getStatus() !== AccountStatus::ACTIVE) {
            return $this->fail('Choose an active account.');
        }

        $amount = (float) str_replace(',', '.', (string) $r->request->get('amount'));
        if ($amount <= 0 || $amount > 100000) {
            return $this->fail('Enter an amount between 0.01 and 100 000 TND.');
        }

        $tx = new Transaction();
        $tx->setAmount(number_format($amount, 2, '.', ''));
        $tx->setType(TransactionType::DEPOSIT);
        $tx->setStatus(TransactionStatus::PENDING);
        $tx->setLabel('Deposit');
        $tx->setSourceAccount($account);
        $tx->setDestinationAccount($account);
        $tx->setCreatedAt(new \DateTimeImmutable());

        $this->em->persist($tx);
        $this->em->flush();

        return $this->ok('Deposit request sent. The balance is updated once an admin confirms it.');
    }
        #[Route('/withdraw', name: 'app_account_withdraw', methods: ['POST'])]
    public function withdraw(Request $r): Response
    {
        if (!$this->csrfOk($r)) {
            return $this->fail('Invalid form, please try again.');
        }

        $account = $this->ownAccount($r);
        if (!$account || $account->getStatus() !== AccountStatus::ACTIVE) {
            return $this->fail('Choose an active account.');
        }

        $amount = $this->readAmount($r);
        if ($amount === null) {
            return $this->fail('Enter an amount between 0.01 and 100 000 TND.');
        }

        $reason = $this->readText($r, 'reason', 120);
        if ($reason === '') {
            return $this->fail('Please give the reason of the withdrawal (rent, hospital...).');
        }

        if (!$this->hasFunds($account, $amount)) {
            return $this->fail('Insufficient balance (your pending requests are taken into account).');
        }

        $tx = new Transaction();
        $tx->setAmount(number_format($amount, 2, '.', ''));
        $tx->setType(TransactionType::WITHDRAWAL);
        $tx->setStatus(TransactionStatus::PENDING);
        $tx->setLabel($reason);
        $tx->setSourceAccount($account);
        $tx->setDestinationAccount($account);
        $tx->setCreatedAt(new \DateTimeImmutable());

        $this->em->persist($tx);
        $this->em->flush();

        return $this->ok('Withdrawal request sent. The balance is updated once an admin confirms it.');
    }

    #[Route('/transfer', name: 'app_account_transfer', methods: ['POST'])]
    public function transfer(Request $r): Response
    {
        if (!$this->csrfOk($r)) {
            return $this->fail('Invalid form, please try again.');
        }

        $source = $this->ownAccount($r);
        if (!$source || $source->getStatus() !== AccountStatus::ACTIVE) {
            return $this->fail('Choose an active account.');
        }

        $amount = $this->readAmount($r);
        if ($amount === null) {
            return $this->fail('Enter an amount between 0.01 and 100 000 TND.');
        }

        $iban = strtoupper((string) preg_replace('/\s+/', '', (string) $r->request->get('iban')));
        if ($iban === '') {
            return $this->fail('Enter the IBAN of the recipient.');
        }

        $dest = $this->em->getRepository(Account::class)->findOneBy(['iban' => $iban]);
        if (!$dest || $dest->getStatus() !== AccountStatus::ACTIVE) {
            return $this->fail('Recipient account not found or not active.');
        }
        if ($dest->getId() === $source->getId()) {
            return $this->fail('Choose a different recipient account.');
        }

        if (!$this->hasFunds($source, $amount)) {
            return $this->fail('Insufficient balance (your pending requests are taken into account).');
        }

        $owner = $dest->getCustomer();

        $tx = new Transaction();
        $tx->setAmount(number_format($amount, 2, '.', ''));
        $tx->setType(TransactionType::TRANSFER);
        $tx->setStatus(TransactionStatus::PENDING);
        $tx->setLabel($this->readText($r, 'reason', 120) ?: 'Transfer');
        $tx->setSourceAccount($source);
        $tx->setDestinationAccount($dest);
        $tx->setCounterpartyIban($dest->getIban());
        $tx->setCounterpartyName($owner ? trim($owner->getFirstName() . ' ' . $owner->getLastName()) : null);
        $tx->setCounterpartyBank('SecureBank');
        $tx->setCreatedAt(new \DateTimeImmutable());

        $this->em->persist($tx);
        $this->em->flush();

        return $this->ok('Transfer request sent. It is executed once an admin approves it.');
    }

    // ---------- helpers ----------

    private function csrfOk(Request $r): bool
    {
        return $this->isCsrfTokenValid('dash', (string) $r->request->get('_token'));
    }

    private function ownAccount(Request $r): ?Account
    {
        $account = $this->em->getRepository(Account::class)->find((int) $r->request->get('account_id'));

        /** @var \App\Entity\User $me */
        $me = $this->getUser();

        return ($account && $account->getCustomer()?->getUser()?->getId() === $me->getId()) ? $account : null;
    }

        private function readAmount(Request $r): ?float
    {
        $amount = round((float) str_replace(',', '.', (string) $r->request->get('amount')), 2);

        return ($amount > 0 && $amount <= 100000) ? $amount : null;
    }

    private function readText(Request $r, string $key, int $max): string
    {
        return mb_substr(trim((string) $r->request->get($key)), 0, $max);
    }

    /** Balance minus what the customer already asked to withdraw/transfer. */
    private function hasFunds(Account $account, float $amount): bool
    {
        $available = (float) $account->getBalance() - $this->transactions->pendingOutgoing($account);

        return round($available - $amount, 2) >= 0;
    }
    /** Sets or clears the company fields. Returns an error message, or null if OK. */
    private function applyBusiness(Account $account, Request $r): ?string
    {
        if ($account->getType() !== AccountType::BUSINESS) {
            $account->setCompanyName(null);
            $account->setFiscalMatricule(null);

            return null;
        }

        $company   = trim((string) $r->request->get('company_name'));
        $matricule = trim((string) $r->request->get('fiscal_matricule'));
        if ($company === '' || $matricule === '') {
            return 'A business account needs the company name and the fiscal matricule.';
        }

        $account->setCompanyName($company);
        $account->setFiscalMatricule($matricule);

        return null;
    }

    private function back(): Response
    {
        return $this->redirectToRoute('app_dashboard', ['tab' => 'accounts']);
    }

    private function ok(string $message): Response
    {
        $this->addFlash('success', $message);

        return $this->back();
    }

    private function fail(string $message): Response
    {
        $this->addFlash('error', $message);

        return $this->back();
    }
}