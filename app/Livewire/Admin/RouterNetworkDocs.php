<?php

namespace App\Livewire\Admin;

use App\Models\Router;
use App\Support\RouterNetworkDocumentation;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The router page's network documentation (super admin only, like the
 * whole router page): networks/VLANs, a port table with access/trunk
 * mode, Wi-Fi networks, and an on-demand live check against the router.
 */
class RouterNetworkDocs extends Component
{
    #[Locked]
    public int $routerId;

    /** @var array<string, mixed>|null */
    public ?array $liveCheck = null;

    public function mount(Router $router): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $this->routerId = $router->id;
    }

    public function runLiveCheck(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $router = Router::findOrFail($this->routerId);
        $this->liveCheck = RouterNetworkDocumentation::liveCheck($router, RouterNetworkDocumentation::build($router));
    }

    public function render()
    {
        $router = Router::findOrFail($this->routerId);

        return view('livewire.admin.router-network-docs', [
            'router' => $router,
            'doc' => RouterNetworkDocumentation::build($router),
        ]);
    }
}
