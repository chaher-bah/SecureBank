<?php

namespace App\Controller;

use App\Entity\{Account, Customer, User};
use App\Enum\{AccountStatus, AccountType, UserStatus};
use App\Form\RegistrationFormType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

class RegistrationController extends AbstractController
{
    #[Route('/register', name: 'app_register')]
    public function register(Request $request, UserPasswordHasherInterface $hasher, EntityManagerInterface $em): Response
    {
        $user = new User();
        $form = $this->createForm(RegistrationFormType::class, $user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $user->setRoles(['ROLE_CUSTOMER']);
            $user->setStatus(UserStatus::PENDING);
            $user->setPassword($hasher->hashPassword($user, $form->get('plainPassword')->getData()));

            $customer = new Customer();
            $customer->setFirstName($form->get('firstName')->getData());
            $customer->setLastName($form->get('lastName')->getData());
            $customer->setBirthDate($form->get('birthDate')->getData());
            $customer->setPhone($form->get('phone')->getData());
            $customer->setAddress($form->get('address')->getData());
            $customer->setUser($user);

            $account = new Account();
            $account->setCustomer($customer);
            $account->setIban($this->generateIban());
            $account->setType(AccountType::CHECKING);
            $account->setStatus(AccountStatus::PENDING);
            $account->setBalance('0.00');
            $account->setScore(0);   // the admin sets the real score on approval

            $em->persist($user);
            $em->persist($customer);
            $em->persist($account);
            $em->flush();

            $this->addFlash('success', 'Registration sent. An admin must approve your account before you can log in.');
            return $this->redirectToRoute('app_login');
        }

        return $this->render('registration/register.html.twig', ['registrationForm' => $form]);
    }

    // Simple placeholder number, not a real IBAN algorithm.
    private function generateIban(): string
    {
        return 'BK' . str_pad((string) random_int(0, 9999999999999999), 16, '0', STR_PAD_LEFT);
    }
}