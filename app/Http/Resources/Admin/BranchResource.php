<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\Branch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Branch
 */
class BranchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $attributes = $this->resource->getAttributes();
        $hasSumCapacity = array_key_exists('classrooms_sum_capacity', $attributes);
        $hasRestorableCount = array_key_exists('restorable_classrooms_count', $attributes);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code ?? 'SED-'.$this->id,
            'address' => $this->address,
            'phone' => $this->phone,
            'is_active' => $this->is_active && $this->deleted_at === null,
            'deleted_at' => $this->deleted_at?->toIso8601String(),
            'classrooms_count' => $this->whenCounted('classrooms'),
            'total_capacity' => $this->when(
                $hasSumCapacity,
                fn (): int => (int) ($this->resource->getAttribute('classrooms_sum_capacity') ?? 0)
            ),
            'restorable_classrooms_count' => $this->when(
                $hasRestorableCount,
                fn (): int => (int) ($this->resource->getAttribute('restorable_classrooms_count') ?? 0)
            ),
            'classrooms' => ClassroomResource::collection($this->whenLoaded('classrooms')),
        ];
    }
}
