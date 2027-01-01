<?php

namespace App\Livewire\Admin;

use App\Models\SupportedRouterModel;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Super-admin CRUD for the supported-router catalog (2026-12-18, Phase 2).
 * Feeds the landing page, zero-touch setup warnings and router photos.
 */
class RouterCatalogManager extends Component
{
    use WithFileUploads;

    public bool $showFormModal = false;

    public ?int $editingId = null;

    public string $name = '';

    public string $board_name = '';

    public string $tier = '';

    public string $ethernet_ports = '';

    public string $wifi = '';

    public bool $supports_zerotier = false;

    public bool $needs_device_mode_unlock = false;

    public string $min_routeros = '';

    public string $notes = '';

    public bool $is_published = true;

    public string $sort_order = '0';

    public $image = null;

    public bool $remove_image = false;

    public ?string $savedMessage = null;

    public function mount(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
    }

    public function create(): void
    {
        $this->resetForm();
        $this->showFormModal = true;
    }

    public function edit(int $id): void
    {
        $model = SupportedRouterModel::findOrFail($id);
        $this->resetForm();
        $this->editingId = $model->id;
        $this->name = $model->name;
        $this->board_name = (string) $model->board_name;
        $this->tier = (string) $model->tier;
        $this->ethernet_ports = $model->ethernet_ports === null ? '' : (string) $model->ethernet_ports;
        $this->wifi = (string) $model->wifi;
        $this->supports_zerotier = $model->supports_zerotier;
        $this->needs_device_mode_unlock = $model->needs_device_mode_unlock;
        $this->min_routeros = (string) $model->min_routeros;
        $this->notes = (string) $model->notes;
        $this->is_published = $model->is_published;
        $this->sort_order = (string) $model->sort_order;
        $this->showFormModal = true;
    }

    public function save(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $data = $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'board_name' => ['nullable', 'string', 'max:120'],
            'tier' => ['nullable', 'string', 'max:60'],
            'ethernet_ports' => ['nullable', 'integer', 'min:0', 'max:128'],
            'wifi' => ['nullable', 'string', 'max:120'],
            'supports_zerotier' => ['boolean'],
            'needs_device_mode_unlock' => ['boolean'],
            'min_routeros' => ['nullable', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_published' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $model = $this->editingId ? SupportedRouterModel::findOrFail($this->editingId) : new SupportedRouterModel;
        $attributes = collect($data)->except('image')
            ->map(fn ($value) => $value === '' ? null : $value)
            ->all();
        $attributes['sort_order'] = (int) ($attributes['sort_order'] ?? 0);

        if ($this->remove_image && $model->image_path) {
            Storage::disk('public')->delete($model->image_path);
            $attributes['image_path'] = null;
        }
        if ($this->image) {
            if ($model->image_path) {
                Storage::disk('public')->delete($model->image_path);
            }
            $attributes['image_path'] = $this->image->store('router-models', 'public');
        }

        $model->fill($attributes)->save();

        $this->savedMessage = $this->editingId ? 'Router model updated.' : 'Router model added.';
        $this->showFormModal = false;
        $this->resetForm();
    }

    public function delete(int $id): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $model = SupportedRouterModel::findOrFail($id);
        if ($model->image_path) {
            Storage::disk('public')->delete($model->image_path);
        }
        $model->delete();
        $this->savedMessage = __('Router model removed.');
    }

    private function resetForm(): void
    {
        $this->reset(['editingId', 'name', 'board_name', 'tier', 'ethernet_ports', 'wifi', 'supports_zerotier', 'needs_device_mode_unlock', 'min_routeros', 'notes', 'image', 'remove_image']);
        $this->is_published = true;
        $this->sort_order = '0';
        $this->resetValidation();
    }

    public function render()
    {
        return view('livewire.admin.router-catalog-manager', [
            'models' => SupportedRouterModel::query()->orderBy('sort_order')->orderBy('name')->get(),
        ]);
    }
}
