<?php

namespace App\Livewire\Admin;

use App\Models\Testimonial;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Super-admin CRUD for landing-page testimonials (2026-12-18, Phase 2).
 * Only entries marked both consented and published ever reach the public
 * site (Testimonial::scopePublic) -- the section hides itself otherwise.
 */
class TestimonialsManager extends Component
{
    use WithFileUploads;

    public bool $showFormModal = false;

    public ?int $editingId = null;

    public string $quote = '';

    public string $author_name = '';

    public string $business_name = '';

    public string $city = '';

    public bool $has_consent = false;

    public bool $is_published = false;

    public string $sort_order = '0';

    public $photo = null;

    public bool $remove_photo = false;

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
        $testimonial = Testimonial::findOrFail($id);
        $this->resetForm();
        $this->editingId = $testimonial->id;
        $this->quote = $testimonial->quote;
        $this->author_name = $testimonial->author_name;
        $this->business_name = (string) $testimonial->business_name;
        $this->city = (string) $testimonial->city;
        $this->has_consent = $testimonial->has_consent;
        $this->is_published = $testimonial->is_published;
        $this->sort_order = (string) $testimonial->sort_order;
        $this->showFormModal = true;
    }

    public function save(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $data = $this->validate([
            'quote' => ['required', 'string', 'max:600'],
            'author_name' => ['required', 'string', 'max:120'],
            'business_name' => ['nullable', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:80'],
            'has_consent' => ['boolean'],
            'is_published' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        // Publishing without consent is refused rather than silently saved.
        if ($data['is_published'] && ! $data['has_consent']) {
            $this->addError('has_consent', 'Confirm this person agreed to be quoted before publishing.');

            return;
        }

        $testimonial = $this->editingId ? Testimonial::findOrFail($this->editingId) : new Testimonial;
        $attributes = collect($data)->except('photo')
            ->map(fn ($value) => $value === '' ? null : $value)
            ->all();
        $attributes['sort_order'] = (int) ($attributes['sort_order'] ?? 0);

        if ($this->remove_photo && $testimonial->photo_path) {
            Storage::disk('public')->delete($testimonial->photo_path);
            $attributes['photo_path'] = null;
        }
        if ($this->photo) {
            if ($testimonial->photo_path) {
                Storage::disk('public')->delete($testimonial->photo_path);
            }
            $attributes['photo_path'] = $this->photo->store('testimonials', 'public');
        }

        $testimonial->fill($attributes)->save();

        $this->savedMessage = $this->editingId ? 'Testimonial updated.' : 'Testimonial added.';
        $this->showFormModal = false;
        $this->resetForm();
    }

    public function delete(int $id): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $testimonial = Testimonial::findOrFail($id);
        if ($testimonial->photo_path) {
            Storage::disk('public')->delete($testimonial->photo_path);
        }
        $testimonial->delete();
        $this->savedMessage = 'Testimonial removed.';
    }

    private function resetForm(): void
    {
        $this->reset(['editingId', 'quote', 'author_name', 'business_name', 'city', 'has_consent', 'is_published', 'photo', 'remove_photo']);
        $this->sort_order = '0';
        $this->resetValidation();
    }

    public function render()
    {
        return view('livewire.admin.testimonials-manager', [
            'testimonials' => Testimonial::query()->orderBy('sort_order')->latest()->get(),
        ]);
    }
}
