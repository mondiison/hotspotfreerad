<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Testimonial extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'has_consent' => 'boolean',
            'is_published' => 'boolean',
            'sort_order' => 'integer',
            'rating' => 'integer',
        ];
    }

    /** Only real, consented, published testimonials ever reach the public site. */
    public function scopePublic(Builder $query): Builder
    {
        return $query->where('is_published', true)
            ->where('has_consent', true)
            ->orderBy('sort_order')
            ->latest();
    }

    public function photoUrl(): ?string
    {
        return $this->photo_path ? Storage::disk('public')->url($this->photo_path) : null;
    }
}
