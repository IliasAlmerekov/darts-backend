<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\RoundRepository;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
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
    private Game $game;
    #[ORM\Column]
    private int $roundNumber;
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $startedAt = null;
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $finishedAt = null;
    /** @var Collection<int, RoundThrows> */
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

    public function setGame(Game $game): static
    {
        $this->game = $game;

        return $this;
    }

    public function getRoundNumber(): ?int
    {
        return $this->roundNumber ?? null;
    }

    public function setRoundNumber(int $roundNumber): static
    {
        $this->roundNumber = $roundNumber;

        return $this;
    }

    public function getStartedAt(): ?DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function setStartedAt(?DateTimeInterface $startedAt): static
    {
        $this->startedAt = !$startedAt instanceof DateTimeInterface || $startedAt instanceof DateTimeImmutable
            ? $startedAt
            : DateTimeImmutable::createFromInterface($startedAt);

        return $this;
    }

    public function getFinishedAt(): ?DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function setFinishedAt(?DateTimeInterface $finishedAt): static
    {
        $this->finishedAt = !$finishedAt instanceof DateTimeInterface || $finishedAt instanceof DateTimeImmutable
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
}
