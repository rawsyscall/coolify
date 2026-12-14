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
    case Proxy = 'proxy';
    case Sentinel = 'sentinel';
    case Docker = 'docker';
    case Patches = 'patches';
    case LogDrains = 'log_drains';
    case CaCertificate = 'ca_certificate';

    public function label(): string
    {
        return match ($this) {
            self::Deploy => 'Deploy',
            self::Terminal => 'Terminal',
            self::Metrics => 'Monitoring',
            self::Proxy => 'Proxy',
            self::Sentinel => 'Sentinel',
            self::Docker => 'Images and cleanup',
            self::Patches => 'Patching',
            self::LogDrains => 'Log drains',
            self::CaCertificate => 'CA certificate',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Deploy => 'Place resources on the server and add destinations. This gives root access to the host.',
            self::Terminal => 'Open a terminal on the host and in the containers.',
            self::Metrics => 'See the metrics of the server and of the own resources.',
            self::Proxy => 'Start, stop, and configure the proxy, its dynamic configurations and TLS certificates, and read its logs.',
            self::Sentinel => 'Configure and restart Sentinel, and read its logs.',
            self::Docker => 'See and delete the Docker images of the host, and change the Docker cleanup.',
            self::Patches => 'Check for package updates of the host and install them.',
            self::LogDrains => 'Configure the log drains of the server.',
            self::CaCertificate => 'See and replace the CA certificate of the server.',
        };
    }

    /**
     * Whether the permission lets the admins of the team change a host-level function on the server that
     * shares the host. Such a change affects every team on the host.
     */
    public function managesHost(): bool
    {
        return ! in_array($this, [self::Deploy, self::Terminal, self::Metrics], true);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
