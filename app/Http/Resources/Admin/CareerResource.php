<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\Branch;
use App\Models\Career;
use App\Models\Module;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Career
 */
class CareerResource extends JsonResource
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
            'students_count' => $this->whenCounted('studentCareers'),
            'available_branch_ids' => $this->whenLoaded(
                'branches',
                fn (): array => array_values($this->branches->pluck('id')->map(fn ($id): int => (int) $id)->all())
            ),
            'branches' => $this->whenLoaded(
                'branches',
                fn (): array => array_values($this->branches->map(fn (Branch $branch): array => [
                    'id' => $branch->id,
                    'name' => $branch->name,
                    'code' => $branch->code,
                ])->all())
            ),
            'modules' => $this->whenLoaded(
                'modules',
                fn (): array => array_values($this->modules->map(function (Module $module): array {
                    $pivot = $module->getRelationValue('pivot');
                    $order = $pivot instanceof Pivot ? $pivot->getAttribute('order') : null;

                    return [
                        'id' => $module->id,
                        'name' => $module->name,
                        'duration_in_weeks' => $module->duration_in_weeks,
                        'order' => $order !== null ? (int) $order : null,
                    ];
                })->all())
            ),
        ];
    }
}
