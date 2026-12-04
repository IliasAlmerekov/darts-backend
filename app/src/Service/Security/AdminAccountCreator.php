<?php

declare(strict_types=1);

namespace App\Service\Security;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class AdminAccountCreator implements AdminAccountCreatorInterface
{
    private const string ADMIN_ROLE = 'ROLE_ADMIN';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    #[Override]
    public function create(string $email, string $username, string $plainPassword): User
    {
        $user = new User()
            ->setEmail($email)
            ->setUsername($username)
            ->setRoles([self::ADMIN_ROLE]);
        $user->setPassword($this->passwordHasher->hashPassword($user, $plainPassword));

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
