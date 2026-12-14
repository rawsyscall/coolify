<?php

namespace App\Livewire\Server\Proxy;

use App\Enums\ServerSharePermission;
use App\Livewire\Concerns\WorksOnSharedHost;
use App\Models\Server;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Component;

class CertificatesShow extends Component
{
    use AuthorizesRequests;
    use WorksOnSharedHost;

    private const HOST_PERMISSION = ServerSharePermission::Proxy;

    public Server $server;

    public function mount(string $server_uuid): void
    {
        $this->server = Server::hostForCurrentTeam($server_uuid, self::HOST_PERMISSION);
        $this->authorize('view', $this->server);
    }

    public function render(): View
    {
        return view('livewire.server.proxy.certificates-show');
    }
}
