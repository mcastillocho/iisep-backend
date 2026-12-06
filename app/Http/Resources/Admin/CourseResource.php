<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\Course;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Course
 */
class CourseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'module_id' => $this->module_id,
            'module_name' => $this->whenLoaded('module', fn () => $this->module?->name),
            'name' => $this->name,
            'description' => $this->description,
            'duration_in_weeks' => $this->duration_in_weeks,
            'is_workshop' => (bool) $this->is_workshop,
            'scheduled_courses_count' => $this->whenCounted('scheduledCourses'),
        ];
    }
}
