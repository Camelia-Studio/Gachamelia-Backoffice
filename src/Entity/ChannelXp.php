<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * XP distribuée par salon (texte ou vocal) d'un serveur, alimentée par ProgressionStats.
 */
#[ORM\Entity]
#[ORM\Table(name: 'channel_xp')]
#[ORM\UniqueConstraint(name: 'uniq_channel_xp_server_channel', columns: ['server_id', 'channel_id'])]
class ChannelXp
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT)]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: DiscordServer::class)]
        #[ORM\JoinColumn(name: 'server_id', nullable: false, onDelete: 'CASCADE')]
        private DiscordServer $server,
        #[ORM\Column(name: 'channel_id', length: 32)]
        private string $channelId,
        #[ORM\Column(type: Types::BIGINT)]
        private int $xp,
    ) {
    }

    public function id(): ?int
    {
        return $this->id;
    }

    public function server(): DiscordServer
    {
        return $this->server;
    }

    public function channelId(): string
    {
        return $this->channelId;
    }

    public function xp(): int
    {
        return $this->xp;
    }
}
