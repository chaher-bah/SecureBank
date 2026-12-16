<?php

namespace App\Security;

use App\Entity\User;
use App\Enum\UserStatus;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

class UserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void {}

    // Runs after the password is verified, so the status isn't revealed to someone guessing emails.
    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
        if (!$user instanceof User) {
            return;
        }
        match ($user->getStatus()) {
            UserStatus::PENDING  => throw new CustomUserMessageAccountStatusException('Your account is waiting for admin approval.'),
            UserStatus::REJECTED => throw new CustomUserMessageAccountStatusException('Your registration was rejected.'),
            UserStatus::BLOCKED  => throw new CustomUserMessageAccountStatusException('Your account has been blocked. Please contact the bank.'),
            default => null,
        };
    }
}