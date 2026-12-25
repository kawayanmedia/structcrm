<?php

declare(strict_types=1);

namespace App\Domains\Takeoff\Requests;

use App\Domains\ProjectManagement\Models\Project;
use App\Domains\Sales\Models\Client;
use App\Domains\Sales\Models\Estimate;
use App\Domains\Takeoff\Models\DrawingWorkspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreDrawingWorkspaceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', DrawingWorkspace::class) ?? false;
    }

    public function rules(): array
    {
        $companyId = $this->user()->company_id;

        return [
            'name' => ['required', 'string', 'max:255'],
            'project_id' => ['nullable', 'integer', Rule::exists('projects', 'id')->where('company_id', $companyId)],
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->where('company_id', $companyId)],
            'estimate_id' => ['nullable', 'integer', Rule::exists('estimates', 'id')->where('company_id', $companyId)],
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $data = $this->validated();
                if (empty($data['project_id']) && empty($data['client_id']) && empty($data['estimate_id'])) {
                    $validator->errors()->add('project_id', 'Select a project, client, or estimate for this workspace.');

                    return;
                }

                if (! empty($data['project_id']) && ! empty($data['client_id'])) {
                    $project = Project::query()
                        ->where('company_id', $this->user()->company_id)
                        ->find($data['project_id']);

                    if ($project?->client_id !== (int) $data['client_id']) {
                        $validator->errors()->add('client_id', 'The selected client is not associated with this project.');
                    }
                }

                if (! empty($data['project_id']) && ! empty($data['estimate_id'])) {
                    $estimate = Estimate::query()
                        ->where('company_id', $this->user()->company_id)
                        ->find($data['estimate_id']);

                    if ($estimate?->project_id !== (int) $data['project_id']) {
                        $validator->errors()->add('estimate_id', 'The selected estimate is not associated with this project.');
                    }
                }
            },
        ];
    }
}
