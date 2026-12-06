<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\Classroom;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Classroom
 */
class ClassroomResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->whenLoaded('branch', fn () => $this->branch->name),
            'name' => $this->name,
            'capacity' => $this->capacity,
            'schedules_count' => $this->whenCounted('courseSchedules'),
        ];
    }
}
