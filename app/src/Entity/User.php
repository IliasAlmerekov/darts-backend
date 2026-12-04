<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UserRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Override;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * This class represents a registered user.
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
#[ORM\Index(name: 'idx_user_is_guest_id', columns: ['is_guest', 'id'])]
#[ORM\UniqueConstraint(name: 'UNIQ_IDENTIFIER_EMAIL', fields: ['email'])]
#[ORM\UniqueConstraint(name: 'UNIQ_IDENTIFIER_USERNAME', fields: ['username'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;
    #[ORM\Column(length: 30)]
    private string $username = '';
    #[ORM\Column(length: 30)]
    private string $displayName = '';
    #[ORM\Column(length: 180)]
    private string $email = '';
    /**
     * @var list<string> The user roles
     */
    #[ORM\Column]
    private array $roles = [];
    /**
     * @var string The hashed password
     */
    #[ORM\Column]
    private string $password = '';
    #[ORM\Column(options: ['default' => false])]
    private bool $isGuest = false;
    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $registeredAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUsername(): ?string
    {
        return '' !== $this->username ? $this->username : null;
    }

    public function setUsername(string $username): static
    {
        $this->username = $username;
        if ('' === $this->displayName) {
            $this->displayName = $username;
        }

        return $this;
    }

    public function getDisplayNameRaw(): ?string
    {
        return '' !== $this->displayName ? $this->displayName : null;
    }

    public function setDisplayName(string $displayName): static
    {
        $this->displayName = $displayName;

        return $this;
    }

    public function getEmail(): ?string
    {
        return '' !== $this->email ? $this->email : null;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    /**
     * A visual identifier that represents this user.
     *
     * @see UserInterface
     *
     * @return non-empty-string
     */
    #[Override]
    public function getUserIdentifier(): string
    {
        return '' !== $this->email ? $this->email : 'unknown';
    }

    /**
     * @see UserInterface
     *
     * @return string[]
     */
    #[Override]
    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = 'ROLE_USER';

        return array_unique($roles);
    }

    /**
     * @return list<string>
     */
    public function getStoredRoles(): array
    {
        return $this->roles;
        // Returns only roles from a database
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    /**
     * @see PasswordAuthenticatedUserInterface
     */
    #[Override]
    public function getPassword(): ?string
    {
        return '' !== $this->password ? $this->password : null;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    public function isGuest(): bool
    {
        return $this->isGuest;
    }

    /**
     * A registered player: has a Public profile, unlike a guest or the admin account.
     */
    public function isRegisteredPlayer(): bool
    {
        $roles = $this->getStoredRoles();

        return !$this->isGuest
            && in_array('ROLE_PLAYER', $roles, true)
            && !in_array('ROLE_ADMIN', $roles, true);
    }

    public function setIsGuest(bool $isGuest): static
    {
        $this->isGuest = $isGuest;

        return $this;
    }

    /**
     * The Registration date. Only a player who registered has one; guests and the admin never do.
     */
    public function getRegisteredAt(): ?DateTimeImmutable
    {
        return $this->registeredAt;
    }

    public function setRegisteredAt(DateTimeImmutable $registeredAt): static
    {
        $this->registeredAt = $registeredAt;

        return $this;
    }

    public function getDisplayName(): ?string
    {
        return $this->getDisplayNameRaw() ?? $this->getUsername();
    }

    /**
     * Ensure the session doesn't contain actual password hashes by CRC32C-hashing them, as supported since Symfony 7.3.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $data = [];
        foreach ((array) $this as $key => $value) {
            $data[(string) $key] = $value;
        }
        $data["\0".self::class."\0password"] = hash('crc32c', $this->password);

        return $data;
    }
}
