<?php

namespace App\Livewire\Admin;

use App\Services\SalesReportService;
use Livewire\Component;

class SalesReport extends Component
{
    public string $preset = '';

    public string $from = '';

    public string $to = '';

    public string $group = 'day';

    public string $shop_id = '';

    public string $package_id = '';

    public string $operator = '';

    protected $queryString = [
        'preset' => ['except' => ''],
        'from' => ['except' => ''],
        'to' => ['except' => ''],
        'group' => ['except' => 'day'],
        'shop_id' => ['except' => ''],
        'package_id' => ['except' => ''],
        'operator' => ['except' => ''],
    ];

    public function mount(array $filters = []): void
    {
        $this->preset = (string) ($filters['preset'] ?? '');
        $this->from = (string) ($filters['from'] ?? now()->startOfMonth()->toDateString());
        $this->to = (string) ($filters['to'] ?? now()->toDateString());
        $this->group = (string) ($filters['group'] ?? 'day');
        $this->shop_id = (string) ($filters['shop_id'] ?? '');
        $this->package_id = (string) ($filters['package_id'] ?? '');
        $this->operator = (string) ($filters['operator'] ?? '');
    }

    public function clearFilters(): void
    {
        $this->reset(['preset', 'shop_id', 'package_id', 'operator']);
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
        $this->group = 'day';
    }

    public function updated($property): void
    {
        if (in_array($property, ['from', 'to'], true)) {
            $this->preset = '';
        }

        // A plan belongs to one shop; switching shop clears the plan pick.
        if ($property === 'shop_id') {
            $this->package_id = '';
        }
    }

    public function setPreset(string $preset, SalesReportService $reports): void
    {
        if (! array_key_exists($preset, $reports->presets())) {
            return;
        }

        $filters = $reports->filters([
            'preset' => $preset,
        ]);

        $this->preset = (string) $filters['preset'];
        $this->from = (string) $filters['from'];
        $this->to = (string) $filters['to'];
        $this->group = (string) $filters['group'];
    }

    public function useCustomRange(): void
    {
        $this->preset = '';
    }

    public function render(SalesReportService $reports)
    {
        $report = $reports->build(auth()->user(), [
            'preset' => $this->preset,
            'from' => $this->from,
            'to' => $this->to,
            'group' => $this->group,
            'shop_id' => $this->shop_id,
            'package_id' => $this->package_id,
            'operator' => $this->operator,
        ]);

        $this->preset = (string) ($report['filters']['preset'] ?? '');
        $this->from = (string) $report['filters']['from'];
        $this->to = (string) $report['filters']['to'];
        $this->group = (string) $report['filters']['group'];
        $this->shop_id = (string) ($report['filters']['shop_id'] ?? '');
        $this->package_id = (string) ($report['filters']['package_id'] ?? '');
        $this->operator = (string) ($report['filters']['operator'] ?? '');

        return view('livewire.admin.sales-report', [
            ...$report,
            'exportQuery' => $reports->queryParams($report['filters']),
        ]);
    }
}
