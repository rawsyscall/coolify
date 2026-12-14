<?php

namespace App\Livewire\Concerns;

/**
 * For a component of a host-level page of a server (the proxy, Sentinel, Docker cleanup, ...).
 *
 * The team of a shared copy opens such a page on the source server. The component names the permission
 * that the page needs in its HOST_PERMISSION constant, and every request names it on the server again
 * (Server::forHostPage()). So each authorize() call of the component asks for the permission that the
 * copy has now: the access can be taken away while the page is open.
 */
trait WorksOnSharedHost
{
    public function hydrateWorksOnSharedHost(): void
    {
        if (isset($this->server)) {
            $this->server->forHostPage(self::HOST_PERMISSION);
        }
    }
}
