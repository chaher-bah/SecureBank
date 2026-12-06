<?php

namespace App\Controller;

use App\Enum\UserStatus;
use App\Repository\CustomerRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class ProfileController extends AbstractController
{
    #[Route('/dashboard/profile', name: 'app_profile_update', methods: ['POST'])]
    public function update(
        Request $request,
        CustomerRepository $customers,
        UserRepository $users,
        EntityManagerInterface $em,
        Security $security,
    ): Response {
        $back = $this->redirectToRoute('app_dashboard', ['tab' => 'profile']);

        if (!$this->isCsrfTokenValid('dash', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Invalid form, please try again.');
            return $back;
        }

        /** @var \App\Entity\User $user */
        $user = $this->getUser();
        $customer = $customers->findOneBy(['user' => $user]);

        $firstName = trim((string) $request->request->get('first_name'));
        $lastName  = trim((string) $request->request->get('last_name'));
        $email     = trim((string) $request->request->get('email'));
        $phone     = trim((string) $request->request->get('phone'));
        $address   = trim((string) $request->request->get('address'));

        $emailChanged = $email !== $user->getEmail();

        $error = null;
        if (!$customer) {
            $error = 'No customer profile found.';
        } elseif ($firstName === '') {
            $error = 'First name is required.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Invalid email address.';
        } elseif ($emailChanged && $users->findOneBy(['email' => $email])) {
            $error = 'This email is already used.';
        }

        if ($error) {
            $this->addFlash('error', $error);
            return $back;
        }

        $customer->setFirstName($firstName);
        $customer->setLastName($lastName ?: null);
        $customer->setPhone($phone ?: null);
        $customer->setAddress($address ?: null);

        if ($emailChanged) {
            $user->setEmail($email);
            $user->setStatus(UserStatus::PENDING);
            $user->setDecidedAt(null);
        }

        $em->flush();

        if ($emailChanged) {
            // Log out first (this wipes the session), then add the flash to the new session.
            $security->logout(false);
            $this->addFlash('warning', 'Your email was changed. Your profile is now pending until an admin approves it again.');

            return $this->redirectToRoute('app_login');
        }

        $this->addFlash('success', 'Profile updated.');

        return $back;
    }
}