<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\Career;
use App\Models\Module;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Module
 */
class ModuleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'duration_in_weeks' => $this->duration_in_weeks,
            'courses_count' => $this->whenCounted('courses'),
            'careers_count' => $this->whenCounted('careers'),
            'careers' => $this->whenLoaded(
                'careers',
                fn (): array => array_values($this->careers->map(fn (Career $career): array => [
                    'id' => $career->id,
                    'name' => $career->name,
                ])->all())
            ),
            'courses' => CourseResource::collection($this->whenLoaded('courses')),
        ];
    }
}
