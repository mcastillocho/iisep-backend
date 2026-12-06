<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\Staff;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Staff
 */
class StaffResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $positionEnum = $this->positionEnum();

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'first_name' => $this->user?->first_name,
            'paternal_surname' => $this->user?->paternal_surname,
            'maternal_surname' => $this->user?->maternal_surname,
            'full_name' => $this->user?->full_name,
            'document_type' => $this->user?->document_type->value,
            'document' => $this->user?->document,
            'birth_date' => $this->user?->birth_date?->format('Y-m-d'),
            'email' => $this->user?->email,
            'phone' => $this->user?->phone,
            'username' => $this->user?->username,
            'position' => $this->position,
            'position_label' => $positionEnum?->label() ?? $this->position,
            'level' => $this->level(),
            'is_global' => $this->branch_id === null,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->whenLoaded('branch', fn () => $this->branch?->name),
            'is_active' => $this->deleted_at === null,
            'deleted_at' => $this->deleted_at?->toIso8601String(),
            'is_teacher' => $this->when(
                $this->relationLoaded('user') && $this->user !== null && $this->user->relationLoaded('teacher'),
                fn (): bool => $this->user?->teacher !== null
            ),
            'is_student' => $this->when(
                $this->relationLoaded('user') && $this->user !== null && $this->user->relationLoaded('student'),
                fn (): bool => $this->user?->student !== null
            ),
        ];
    }
}
