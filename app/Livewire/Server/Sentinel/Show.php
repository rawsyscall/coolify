<?php

namespace App\Livewire\Server\Sentinel;

use App\Enums\ServerSharePermission;
use App\Livewire\Concerns\WorksOnSharedHost;
use App\Models\Server;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\View\View;
use Livewire\Component;

class Show extends Component
{
    use AuthorizesRequests;
    use WorksOnSharedHost;

    private const HOST_PERMISSION = ServerSharePermission::Sentinel;

    public ?Server $server = null;

    public array $parameters = [];

    public function mount(): void
    {
        $this->parameters = get_route_parameters();
        try {
            $this->server = Server::hostForCurrentTeam((string) request()->server_uuid, self::HOST_PERMISSION);
        } catch (\Throwable $e) {
            handleError($e, $this);

            return;
        }

        $this->authorize('viewSentinel', $this->server);
    }

    public function render(): View
    {
        return view('livewire.server.sentinel.show');
    }
}
