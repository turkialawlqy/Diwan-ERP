<?php

namespace App\Services\Assistant\Operations;

use App\Models\AssistantMessage;
use App\Models\Project;
use App\Models\User;
use App\Services\Projects\ProjectMaterialRequests;

/** A site's request for materials on a project: saved pending, approved by another user, then issued from the warehouse. */
class MaterialRequestOperation extends Operation
{
    public function key(): string
    {
        return 'material_request';
    }

    public function label(): string
    {
        return 'طلب صرف مواد لمشروع';
    }

    public function permission(): string
    {
        return 'projects.material_requests.create';
    }

    public function lookups(): array
    {
        return ['project', 'product'];
    }

    public function description(): string
    {
        return 'Record a request to issue materials for a project (saved pending approval; nothing leaves stock). '
            .'Needs the project and every material with its quantity, each resolved to an id with the lookup tool. Ask when the project or a material is unclear.';
    }

    public function schema(): array
    {
        return ['type' => 'object', 'required' => ['project_id', 'lines'], 'properties' => [
            'project_id' => ['type' => 'integer'],
            'date' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD, today when not said'],
            'required_date' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD the materials are needed by'],
            'notes' => ['type' => ['string', 'null']],
            'lines' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'object', 'required' => ['product_id', 'quantity'], 'properties' => [
                'product_id' => ['type' => 'integer'],
                'quantity' => ['type' => 'number'],
                'notes' => ['type' => ['string', 'null']],
            ]]],
        ]];
    }

    protected function rules(): array
    {
        return [
            'project_id' => 'required|integer|tenant_exists:projects,id',
            'date' => 'nullable|date',
            'required_date' => 'nullable|date',
            'notes' => 'nullable|string|max:2000',
            'lines' => 'required|array|min:1|max:200',
            'lines.*.product_id' => 'required|integer|tenant_exists:products,id',
            'lines.*.quantity' => 'required|numeric|min:0.0001',
            'lines.*.notes' => 'nullable|string|max:255',
        ];
    }

    protected function record(array $input, AssistantMessage $message, User $user): array
    {
        $project = Project::findOrFail($input['project_id']);
        $request = app(ProjectMaterialRequests::class)->record($project, ['date' => $input['date'] ?? $this->today()] + $input);

        return ['label' => $this->label(), 'number' => $request->number, 'url' => route('projects.show', $project->id, false), 'note' => 'Saved with status pending approval.'];
    }
}
