<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ProgressionRecordCategory;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Haut-fait de progression : meilleure valeur d'un joueur dans une catégorie, parmi le classement du serveur.
 * Le pseudo et l'ID Discord sont conservés pour que le haut-fait survive au départ du joueur.
 */
#[ORM\Entity]
#[ORM\Table(name: 'progression_records')]
#[ORM\UniqueConstraint(name: 'uniq_progression_records_player', columns: ['server_id', 'category', 'user_discord_id'])]
class ProgressionRecord
{
    public const int PLAYER_NAME_MAX_LENGTH = 100;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT)]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: DiscordServer::class)]
    #[ORM\JoinColumn(name: 'server_id', nullable: false, onDelete: 'CASCADE')]
    private DiscordServer $server;

    /** Fiche du joueur ; null s'il a quitté le serveur depuis. */
    #[ORM\ManyToOne(targetEntity: GachaUser::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: true, onDelete: 'SET NULL')]
    private ?GachaUser $user;

    #[ORM\Column(name: 'user_discord_id', length: 32)]
    private string $userDiscordId;

    public function __construct(
        GachaUser $user,
        #[ORM\Column(length: 32, enumType: ProgressionRecordCategory::class)]
        private ProgressionRecordCategory $category,
        #[ORM\Column(type: Types::BIGINT)]
        private int $value,
        #[ORM\Column(name: 'achieved_at', type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $achievedAt,
        #[ORM\Column(name: 'player_name', length: self::PLAYER_NAME_MAX_LENGTH, nullable: true)]
        private ?string $playerName = null,
    ) {
        $this->server = $user->server();
        $this->user = $user;
        $this->userDiscordId = $user->discordId();
    }

    public function id(): ?int
    {
        return $this->id;
    }

    public function server(): DiscordServer
    {
        return $this->server;
    }

    public function user(): ?GachaUser
    {
        return $this->user;
    }

    public function userDiscordId(): string
    {
        return $this->userDiscordId;
    }

    public function playerName(): ?string
    {
        return $this->playerName;
    }

    public function category(): ProgressionRecordCategory
    {
        return $this->category;
    }

    public function value(): int
    {
        return $this->value;
    }

    public function achievedAt(): \DateTimeImmutable
    {
        return $this->achievedAt;
    }

    /** Remplace la valeur si elle est meilleure ; renvoie vrai en cas d'amélioration. */
    public function improve(int $value, \DateTimeImmutable $achievedAt): bool
    {
        if (!$this->isBetter($value, $this->value)) {
            return false;
        }
        $this->value = $value;
        $this->achievedAt = $achievedAt;

        return true;
    }

    /** Rattache la fiche actuelle du joueur et met à jour son pseudo quand il est connu. */
    public function refreshPlayer(GachaUser $user, ?string $playerName): void
    {
        if ($user->server() !== $this->server || $user->discordId() !== $this->userDiscordId) {
            throw new \InvalidArgumentException('A progression record can only be refreshed by its player.');
        }
        $this->user = $user;
        if (null !== $playerName) {
            $this->playerName = $playerName;
        }
    }

    /** Vrai si `$value` est strictement meilleure que `$reference` dans la catégorie. */
    public function isBetter(int $value, int $reference): bool
    {
        return $this->category->lowerWins() ? $value < $reference : $value > $reference;
    }

    /** Ordre du classement : meilleure valeur d'abord, puis la plus ancienne. */
    public static function compare(self $left, self $right): int
    {
        $byValue = $left->category->lowerWins() ? $left->value <=> $right->value : $right->value <=> $left->value;

        return 0 !== $byValue ? $byValue : $left->achievedAt <=> $right->achievedAt;
    }
}
