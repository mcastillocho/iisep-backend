<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Branch;
use App\Models\Career;
use App\Models\Course;
use App\Models\Module;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PublicCatalogResource extends JsonResource
{
    /**
     * @param  Collection<int, Branch>  $branches
     * @param  Collection<int, Career>  $careers
     * @param  Collection<int, Course>  $workshops
     */
    public function __construct(
        protected Collection $branches,
        protected Collection $careers,
        protected Collection $workshops,
    ) {
        parent::__construct(null);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'branches' => array_values($this->branches->map(fn (Branch $b): array => [
                'id' => $b->id,
                'name' => $b->name,
                'code' => $b->code ?? 'SED-'.$b->id,
                'address' => $b->address ?? '',
                'phone' => $b->phone ?? '',
                'classrooms_count' => (int) ($b->classrooms_count ?? 0),
            ])->all()),
            'careers' => array_values($this->careers->map(fn (Career $c): array => [
                'id' => $c->id,
                'name' => $c->name,
                'description' => $c->description ?? '',
                'duration_in_weeks' => $c->duration_in_weeks,
                'modules' => array_values($c->modules->map(function (Module $m, int $index): array {
                    $pivot = $m->getRelationValue('pivot');
                    $order = $pivot instanceof Pivot ? $pivot->getAttribute('order') : null;

                    return [
                        'id' => $m->id,
                        'name' => $m->name,
                        'duration_in_weeks' => (int) ($m->duration_in_weeks ?: 8),
                        'order' => $order !== null ? (int) $order : ($index + 1),
                    ];
                })->all()),
                'branches' => array_values($c->branches->map(fn (Branch $b): array => [
                    'id' => $b->id,
                    'name' => $b->name,
                ])->all()),
            ])->all()),
            'workshops' => array_values($this->workshops->map(fn (Course $w): array => [
                'id' => $w->id,
                'name' => $w->name,
                'description' => $w->description ?? '',
                'duration_in_weeks' => (int) ($w->duration_in_weeks ?: 4),
            ])->all()),
        ];
    }
}
