<?php

declare(strict_types=1);

namespace App\Entity;

use App\Progression\ProgressionSettings;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'discord_servers')]
#[ORM\UniqueConstraint(name: 'uniq_discord_servers_discord_id', columns: ['discord_id'])]
class DiscordServer
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT)]
    private ?int $id = null;

    #[ORM\Column(name: 'welcome_channel_id', length: 32, nullable: true)]
    private ?string $welcomeChannelId = null;

    #[ORM\Column(name: 'bye_channel_id', length: 32, nullable: true)]
    private ?string $byeChannelId = null;

    #[ORM\Column(name: 'staff_role_id', length: 32, nullable: true)]
    private ?string $staffRoleId = null;

    /** @var array<string, mixed>|null */
    #[ORM\Column(name: 'progression_settings', type: Types::JSON, nullable: true)]
    private ?array $progressionSettings = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    #[ORM\Column(name: 'last_seen_at', type: Types::DATETIME_IMMUTABLE, options: ['default' => new CurrentTimestamp()])]
    private \DateTimeImmutable $lastSeenAt;

    #[ORM\Column(name: 'inactive_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $inactiveAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(#[ORM\Column(name: 'discord_id', length: 32)]
        private string $discordId, #[ORM\Column(length: 255)]
        private string $name, #[ORM\Column(length: 255, nullable: true)]
        private ?string $icon = null)
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
        $this->lastSeenAt = $this->createdAt;
    }

    public function id(): ?int
    {
        return $this->id;
    }

    public function discordId(): string
    {
        return $this->discordId;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function icon(): ?string
    {
        return $this->icon;
    }

    public function welcomeChannelId(): ?string
    {
        return $this->welcomeChannelId;
    }

    public function byeChannelId(): ?string
    {
        return $this->byeChannelId;
    }

    public function staffRoleId(): ?string
    {
        return $this->staffRoleId;
    }

    /** @return array<string, mixed> */
    public function progressionSettings(): array
    {
        return array_replace(ProgressionSettings::DEFAULTS, $this->progressionSettings ?? [], [
            'voice_interval_minutes' => ProgressionSettings::VOICE_INTERVAL_MINUTES,
        ]);
    }

    /** @param array<string, mixed> $settings */
    public function updateProgressionSettings(array $settings): void
    {
        $validated = ProgressionSettings::validate($settings);
        if (null === $validated) {
            throw new \InvalidArgumentException('Invalid progression settings.');
        }
        $this->progressionSettings = $validated;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function active(): bool
    {
        return $this->active;
    }

    public function lastSeenAt(): \DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function inactiveAt(): ?\DateTimeImmutable
    {
        return $this->inactiveAt;
    }

    public function refreshCache(string $name, ?string $icon): void
    {
        $this->refreshMetadata($name, $icon);
        $this->markSeen();
    }

    public function refreshMetadata(string $name, ?string $icon): void
    {
        $this->name = $name;
        $this->icon = $icon;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function markSeen(?\DateTimeImmutable $at = null): void
    {
        $at ??= new \DateTimeImmutable();
        $this->active = true;
        $this->lastSeenAt = $at;
        $this->inactiveAt = null;
        $this->updatedAt = $at;
    }

    public function deactivate(?\DateTimeImmutable $at = null): void
    {
        if (!$this->active) {
            return;
        }

        $at ??= new \DateTimeImmutable();
        $this->active = false;
        $this->inactiveAt = $at;
        $this->updatedAt = $at;
    }

    public function updateSettings(?string $welcomeChannelId, ?string $byeChannelId, ?string $staffRoleId): void
    {
        if (
            $this->welcomeChannelId === $welcomeChannelId
            && $this->byeChannelId === $byeChannelId
            && $this->staffRoleId === $staffRoleId
        ) {
            return;
        }

        $this->welcomeChannelId = $welcomeChannelId;
        $this->byeChannelId = $byeChannelId;
        $this->staffRoleId = $staffRoleId;
        $this->updatedAt = new \DateTimeImmutable();
    }
}
