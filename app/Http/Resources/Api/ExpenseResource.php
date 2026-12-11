<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Backs the operator mobile app's Expenses feature (2026-12-11) -- a thin
 * JSON mirror of what Admin\ExpenseController/admin.expenses.index already
 * shows on the web, reusing the exact same Expense model/relations.
 */
class ExpenseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'amount' => (float) $this->amount,
            'currency' => $this->currency,
            'incurred_on' => $this->incurred_on?->toDateString(),
            'vendor' => $this->vendor,
            'category_id' => $this->expense_category_id,
            'category_name' => $this->whenLoaded('category', fn () => $this->category?->name ?? 'Uncategorized'),
            'is_recurring' => (bool) $this->is_recurring,
            'recurring_frequency' => $this->recurring_frequency,
            'next_due_on' => $this->next_due_on?->toDateString(),
            'notes' => $this->notes,
            'has_receipt' => filled($this->receipt_path),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
