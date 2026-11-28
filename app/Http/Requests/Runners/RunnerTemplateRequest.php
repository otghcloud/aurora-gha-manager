<?php

namespace App\Http\Requests\Runners;

use App\Enums\PoolOs;
use App\Models\Credentials\Credential;
use App\Models\Templates\RunnerTemplate;
use App\Services\Builds\TemplateCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validates runner template metadata, credentials, and node mappings.
 */
class RunnerTemplateRequest extends FormRequest
{
    /** Allow authenticated administrators to submit template changes. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    /** @return array<string, mixed> Validation rules for template configuration. */
    public function rules(): array
    {
        $template = $this->route('runnerTemplate');

        return [
            'environment_id' => ['required', 'exists:environments,id'],
            'environment_ids' => ['required', 'array', 'min:1'],
            'environment_ids.*' => ['integer', 'distinct', 'exists:environments,id'],
            'target_ids' => ['array'],
            'target_ids.*' => ['integer', 'exists:proxmox_targets,id', 'distinct'],
            'mappings' => ['array'],
            'mappings.*.build_iso_file' => ['nullable', 'string', 'max:255'],
            'mappings.*.build_cores' => ['nullable', 'integer', 'min:1', 'max:512'],
            'mappings.*.build_memory_mb' => ['nullable', 'integer', 'min:1024'],
            'mappings.*.build_disk_gb' => ['nullable', 'integer', 'min:20'],
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('runner_templates', 'name')
                    ->where('environment_id', $this->input('environment_id'))
                    ->ignore($template),
            ],
            'os' => ['required', Rule::enum(PoolOs::class)],
            'credential_id' => ['required', 'integer', 'exists:credentials,id'],
            'description' => ['nullable', 'string', 'max:2000'],

            'template_catalog_id' => ['required', 'string'],
        ];
    }

    /** Resolve catalog values and credential defaults before validation. */
    protected function prepareForValidation(): void
    {
        $entry = app(TemplateCatalog::class)->entryForId($this->input('template_catalog_id'));
        $environmentIds = $this->input('environment_ids');
        if (! is_array($environmentIds)) {
            $environmentIds = $this->input('environment_id') === null ? [] : [(int) $this->input('environment_id')];
        }
        $environmentIds = array_values(array_unique(array_map('intval', $environmentIds)));

        $credentialId = $this->input('credential_id');
        if ($credentialId === null && ($entry?->platform() === PoolOs::Linux->slug() || $this->input('os') === (string) PoolOs::Linux->value)) {
            $credentialId = Credential::query()->where('name', 'Default Linux SSH')->value('id');
        }

        $this->merge([
            'environment_id' => $environmentIds[0] ?? null,
            'environment_ids' => $environmentIds,
            'name' => $entry?->name(),
            'os' => $entry === null ? $this->input('os') : PoolOs::fromSlug($entry->platform())->value,
            'credential_id' => $credentialId,
        ]);
    }

    /** Add catalog, credential, and mapping consistency checks. */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $validator->errors()->has('name') && ! $validator->errors()->has('environment_ids')) {
                $template = $this->route('runnerTemplate');
                $duplicate = RunnerTemplate::where('name', $this->input('name'))
                    ->when($template !== null, fn ($query) => $query->where('runner_templates.id', '!=', $template->id))
                    ->whereHas('environments', fn ($query) => $query->whereIn('environments.id', $this->input('environment_ids', [])))
                    ->exists();
                if ($duplicate) {
                    $validator->errors()->add('name', 'A template with this name already exists in one of the selected environments.');
                }
            }

            $entry = app(TemplateCatalog::class)->entryForId($this->input('template_catalog_id'));

            if ($entry === null) {
                $validator->errors()->add('template_catalog_id', 'The selected template is not present in the installed catalog.');
            } elseif (! $entry->isBuildable()) {
                $validator->errors()->add('template_catalog_id', $entry->disabledReason() ?? 'The selected template is not buildable.');
            }

            $credential = Credential::find($this->input('credential_id'));
            if ($credential === null || $credential->os !== PoolOs::tryFrom((int) $this->input('os'))) {
                $validator->errors()->add('credential_id', 'Select a credential for the template operating system.');
            }

            $selected = array_map('intval', $this->input('target_ids', []));

            foreach (array_keys($this->input('mappings', [])) as $targetId) {
                if (! in_array((int) $targetId, $selected, true)) {
                    $validator->errors()->add("mappings.{$targetId}", 'This node is not selected for the template.');
                }
            }
        });
    }
}
