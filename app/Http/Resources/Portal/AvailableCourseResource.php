<?php

declare(strict_types=1);

namespace App\Http\Resources\Portal;

use App\Http\Resources\Admin\ScheduledCourseResource;
use App\Models\ScheduledCourse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ScheduledCourse
 */
class AvailableCourseResource extends JsonResource
{
    public function __construct(
        ScheduledCourse $resource,
        protected string $todayInPeru,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $base = (new ScheduledCourseResource($this->resource))->toArray($request);

        $firstSchedule = $this->relationLoaded('schedules') ? $this->schedules->first() : null;
        $capacity = $firstSchedule?->classroom?->capacity;
        $occupied = (int) ($this->getAttribute('enrollments_count') ?? 0);

        $availableSeats = $capacity !== null ? max(0, $capacity - $occupied) : null;
        $isFull = $capacity !== null && $occupied >= $capacity;

        $status = $this->start_date->format('Y-m-d') > $this->todayInPeru
            ? 'programado'
            : 'vigente';

        return [
            ...$base,
            'status' => $status,
            'available_seats' => $availableSeats,
            'is_full' => $isFull,
        ];
    }
}
