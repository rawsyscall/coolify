<?php

namespace App\Enums;

/**
 * What the team of a shared copy of a server may do on the host (see Server::isShared()).
 * The server of the team that shares the host has every permission.
 */
enum ServerSharePermission: string
{
    case Deploy = 'deploy';
    case Terminal = 'terminal';
    case Metrics = 'metrics';
    case Manage = 'manage';

    public function label(): string
    {
        return match ($this) {
            self::Deploy => 'Deploy',
            self::Terminal => 'Terminal',
            self::Metrics => 'Monitoring',
            self::Manage => 'Manage host',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Deploy => 'Place resources on the server and add destinations. This gives root access to the host.',
            self::Terminal => 'Open a terminal on the host and in the containers.',
            self::Metrics => 'See the metrics of the server and of the own resources.',
            self::Manage => 'Manage the proxy, Sentinel, Docker cleanup, images, patches, log drains, and the CA certificate of the host.',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
