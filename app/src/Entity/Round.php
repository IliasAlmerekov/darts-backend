<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\RoundRepository;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * @ORM\Entity(repositoryClass: RoundRepository::class)
 * This class represents a round of a game.
 */
#[ORM\Entity(repositoryClass: RoundRepository::class)]
#[ORM\Table(name: '`round`')]
#[ORM\Index(name: 'idx_round_finished_at_round_id', columns: ['finished_at', 'round_id'])]
#[ORM\UniqueConstraint(name: 'uniq_round_game_round_number', columns: ['game_id', 'round_number'])]
class Round
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $roundId = null;
    #[ORM\ManyToOne(inversedBy: 'rounds')]
    #[ORM\JoinColumn(referencedColumnName: 'game_id', nullable: false)]
    private ?Game $game = null;
    #[ORM\Column]
    private ?int $roundNumber = null;
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $startedAt = null;
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $finishedAt = null;
    #[ORM\OneToMany(
        targetEntity: RoundThrows::class,
        mappedBy: 'round',
        cascade: ['persist', 'remove'],
        orphanRemoval: true
    )]
    private Collection $roundThrows;

    public function __construct()
    {
        $this->roundThrows = new ArrayCollection();
    }

    public function getRoundId(): ?int
    {
        return $this->roundId;
    }

    public function setRoundId(int $roundId): static
    {
        $this->roundId = $roundId;

        return $this;
    }

    public function getGame(): ?Game
    {
        return $this->game;
    }

    public function setGame(?Game $game): static
    {
        $this->game = $game;

        return $this;
    }

    public function getRoundNumber(): ?int
    {
        return $this->roundNumber;
    }

    public function setRoundNumber(int $roundNumber): static
    {
        $this->roundNumber = $roundNumber;

        return $this;
    }

    public function getStartedAt(): ?DateTimeInterface
    {
        return $this->startedAt;
    }

    public function setStartedAt(?DateTimeInterface $startedAt): static
    {
        $this->startedAt = $startedAt instanceof DateTimeImmutable || !$startedAt instanceof DateTime
            ? $startedAt
            : DateTimeImmutable::createFromInterface($startedAt);

        return $this;
    }

    public function getFinishedAt(): ?DateTimeInterface
    {
        return $this->finishedAt;
    }

    public function setFinishedAt(?DateTimeInterface $finishedAt): static
    {
        $this->finishedAt = $finishedAt instanceof DateTimeImmutable || !$finishedAt instanceof DateTime
            ? $finishedAt
            : DateTimeImmutable::createFromInterface($finishedAt);

        return $this;
    }

    /**
     * @return Collection<int, RoundThrows>
     */
    public function getRoundThrows(): Collection
    {
        return $this->roundThrows;
    }

    public function addRoundThrow(RoundThrows $roundThrow): static
    {
        if (!$this->roundThrows->contains($roundThrow)) {
            $this->roundThrows->add($roundThrow);
            $roundThrow->setRound($this);
        }

        return $this;
    }

    public function removeRoundThrow(RoundThrows $roundThrow): static
    {
        if ($this->roundThrows->removeElement($roundThrow)) {
            // orphanRemoval will delete on a flush
        }

        return $this;
    }
}
