<?php

namespace App\Traits;

use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;

/**
 * For records that hang on a project and have no branch of their own (subcontracts, letters of guarantee):
 * a user sees those of the projects of his branch, plus the ones tied to no project.
 */
trait InProjectBranch
{
    public static function bootInProjectBranch(): void
    {
        static::addGlobalScope('project_branch', function (Builder $builder) {
            $branchIds = Project::branchLimit();
            if ($branchIds === null) {
                return;
            }

            $column = $builder->getModel()->qualifyColumn('project_id');
            $builder->where(fn ($q) => $q->whereNull($column)->orWhereIn($column, Project::withTrashed()->select('projects.id')));
        });
    }
}
