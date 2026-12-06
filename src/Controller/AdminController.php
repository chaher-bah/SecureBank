<?php

namespace App\Controller;

use App\Entity\Account;
use App\Entity\Customer;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\AccountType;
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
    public function index(CustomerRepository $customers): Response
    {
        return $this->render('admin/index.html.twig', [
            'pending' => $customers->findByUserStatus(UserStatus::PENDING),
        ]);
    }

    #[Route('/admin/users/{id}/approve', name: 'app_admin_user_approve', methods: ['POST'])]
    public function approve(User $user, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request, $user);

        $user->setStatus(UserStatus::ACTIVE);
        $user->setDecidedAt(new \DateTimeImmutable());

        // Create the first account if the customer has none yet
        $customer = $em->getRepository(Customer::class)->findOneBy(['user' => $user]);
        if ($customer && $customer->getAccounts()->isEmpty()) {
            $account = new Account();
            $account->setIban(sprintf('TN59%08d%08d', random_int(0, 99999999), random_int(0, 99999999)));
            $account->setType(AccountType::CHECKING);
            $account->setStatus(AccountStatus::ACTIVE);
            $account->setBalance('0.00');
            $account->setScore(500); // default starting score, admin can change it later
            $account->setScoreUpdatedAt(new \DateTimeImmutable());
            $customer->addAccount($account);
            $em->persist($account);
        }

        $em->flush();
        $this->addFlash('success', $user->getEmail() . ' approved, account created.');

        return $this->redirectToRoute('app_admin');
    }

    #[Route('/admin/users/{id}/reject', name: 'app_admin_user_reject', methods: ['POST'])]
    public function reject(User $user, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request, $user);

        $user->setStatus(UserStatus::REJECTED);
        $user->setDecidedAt(new \DateTimeImmutable());
        $em->flush();

        $this->addFlash('success', $user->getEmail() . ' rejected.');

        return $this->redirectToRoute('app_admin');
    }

    private function checkToken(Request $request, User $user): void
    {
        if (!$this->isCsrfTokenValid('review' . $user->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid token.');
        }
    }
}