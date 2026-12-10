<?php

namespace App\Livewire\Admin;

use App\Models\Router;
use App\Services\RouterOsConnectionService;
use Livewire\Attributes\Locked;
use Livewire\Component;

class RouterConsole extends Component
{
    #[Locked]
    public int $routerId;

    public string $command = '/system resource print';

    public array $rows = [];

    public array $columns = [];

    public ?string $path = null;

    public ?string $error = null;

    public bool $hasRun = false;

    public string $writeScript = '';

    public bool $showRunWriteScriptModal = false;

    public ?string $writeScriptError = null;

    public ?string $writeScriptSuccessMessage = null;

    public function mount(Router $router): void
    {
        $this->routerId = $router->id;
    }

    public function run(RouterOsConnectionService $routerOs): void
    {
        $router = Router::find($this->routerId);

        if (! $router) {
            return;
        }

        $this->hasRun = true;
        $result = $routerOs->runReadOnlyCommand($router, $this->command);

        if (! $result['success']) {
            $this->error = $result['error'];
            $this->rows = [];
            $this->columns = [];
            $this->path = null;

            return;
        }

        $this->error = null;
        $this->path = $result['path'];
        $this->rows = $result['rows'];
        $this->columns = collect($this->rows)->flatMap(fn (array $row): array => array_keys($row))->unique()->values()->all();
    }

    public function confirmRunWriteScript(): void
    {
        if (trim($this->writeScript) === '') {
            return;
        }

        $this->showRunWriteScriptModal = true;
    }

    /**
     * The write sibling of run() above -- see
     * RouterOsConnectionService::runAdHocScript()'s own docblock for the
     * full reasoning. Gated behind confirmRunWriteScript()'s own modal
     * first, since this runs arbitrary RouterOS script text exactly as the
     * terminal would, unlike run()'s own read-only, allow-listed parser.
     */
    public function runWriteScript(RouterOsConnectionService $routerOs): void
    {
        $router = Router::find($this->routerId);
        $this->showRunWriteScriptModal = false;

        if (! $router) {
            return;
        }

        $result = $routerOs->runAdHocScript($router, $this->writeScript);

        $this->writeScriptError = $result['success'] ? null : $result['error'];
        $this->writeScriptSuccessMessage = $result['success'] ? 'Ran successfully, no error reported.' : null;
    }

    public function render()
    {
        return view('livewire.admin.router-console');
    }
}
