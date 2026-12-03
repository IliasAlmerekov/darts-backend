<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\InvitationRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV4;

/**
 * @ORM\Entity(repositoryClass: InvitationRepository::class)
 * This class represents an invitation to join a game.
 */
#[ORM\Entity(repositoryClass: InvitationRepository::class)]
class Invitation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;
    #[ORM\Column(length: 255, unique: true)]
    private ?string $uuid = null;
    #[ORM\OneToOne(targetEntity: Game::class)]
    #[ORM\JoinColumn(name: 'game_id', referencedColumnName: 'game_id', nullable: false, onDelete: 'CASCADE')]
    private ?Game $game = null;

    public function getUuid(): ?string
    {
        return $this->uuid;
    }

    public function setUuid(UuidV4|string $uuid): static
    {
        $this->uuid = (string) $uuid;

        return $this;
    }

    public function getGameId(): ?int
    {
        return $this->game?->getGameId();
    }

    public function setGame(Game $game): static
    {
        $this->game = $game;

        return $this;
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
