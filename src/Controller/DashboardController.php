<?php

namespace App\Controller;

use App\Enum\AccountType;
use App\Repository\CustomerRepository;
use App\Repository\LoanRepository;
use App\Repository\TransactionRepository;
use App\Service\LoanPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class DashboardController extends AbstractController
{
    #[Route('/', name: 'app_home')]
    public function home(): Response
    {
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard', name: 'app_dashboard')]
    public function index(
        Request $request,
        CustomerRepository $customers,
        TransactionRepository $transactions,
        LoanRepository $loans,
        LoanPolicy $policy,
    ): Response {
        if ($this->isGranted('ROLE_ADMIN')) {
            return $this->redirectToRoute('app_admin');
        }

        $tab = (string) $request->query->get('tab', 'profile');
        if (!in_array($tab, ['profile', 'accounts', 'transactions', 'loans'], true)) {
            $tab = 'profile';
        }

        $customer = $customers->findOneBy(['user' => $this->getUser()]);
        $accounts = $customer ? $customer->getAccounts()->toArray() : [];

        $totalBalance = array_sum(array_map(fn ($a) => (float) $a->getBalance(), $accounts));

        $loanChecks = [];
        foreach ($accounts as $a) {
            $loanChecks[$a->getId()] = $policy->check($a);
        }

        return $this->render('dashboard/index.html.twig', [
            'tab'          => $tab,
            'customer'     => $customer,
            'accounts'     => $accounts,
            'accountTypes' => AccountType::cases(),
            'totalBalance' => $totalBalance,
            'transactions' => $accounts ? $transactions->findForAccounts($accounts) : [],
            'loans'        => $accounts ? $loans->findBy(['account' => $accounts], ['requestedAt' => 'DESC']) : [],
            'loanChecks'   => $loanChecks,
            'minMonths'    => LoanPolicy::MIN_MONTHS,
            'maxMonths'    => LoanPolicy::MAX_MONTHS,
        ]);
    }
}