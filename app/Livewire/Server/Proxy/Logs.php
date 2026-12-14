<?php

namespace App\Livewire\Server\Proxy;

use App\Enums\ServerSharePermission;
use App\Livewire\Concerns\WorksOnSharedHost;
use App\Models\Server;
use Livewire\Component;

class Logs extends Component
{
    use WorksOnSharedHost;

    private const HOST_PERMISSION = ServerSharePermission::Proxy;

    public ?Server $server = null;

    public $parameters = [];

    public function mount()
    {
        $this->parameters = get_route_parameters();
        try {
            $this->server = Server::hostForCurrentTeam((string) request()->server_uuid, self::HOST_PERMISSION);
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    public function render()
    {
        return view('livewire.server.proxy.logs');
    }
}
