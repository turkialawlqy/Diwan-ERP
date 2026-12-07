<?php

namespace App\Services\Assistant\Operations;

use App\Models\AssistantMessage;
use App\Models\Company;
use App\Models\User;
use App\Services\Saas\PlanGuard;
use Illuminate\Support\Facades\Validator;

/**
 * One kind of document the assistant may record from a message. To add a kind: write a class like the ones beside this
 * and list it in OperationRegistry — it then appears in «الإعدادات ← المساعد الذكي» and is offered to the AI model as a tool.
 */
abstract class Operation
{
    /** Stable key, also the tool's name. */
    abstract public function key(): string;

    /** Arabic label for the settings page and the log (translated through lang/en.json). */
    abstract public function label(): string;

    /** The permission the linked user needs: the same one the screen asks for. */
    abstract public function permission(): string;

    /** What the model is told the tool does and when to use it. */
    abstract public function description(): string;

    /** JSON schema of the tool's input. */
    abstract public function schema(): array;

    /** Master data the model may search to fill this operation: supplier, product, equipment, project, employee. */
    abstract public function lookups(): array;

    /** Laravel validation rules for the input (checked before record). */
    abstract protected function rules(): array;

    /**
     * Records the document as the linked user.
     *
     * @return array{label: string, number: string, url: ?string, review?: bool, payload?: array, note?: string}
     */
    abstract protected function record(array $input, AssistantMessage $message, User $user): array;

    public function available(User $user, Company $company): bool
    {
        if (app(PlanGuard::class)->permissionUnavailable($company, $this->permission())) {
            return false; // the module is off for this company
        }

        return $user->isCompanyOwner() || $user->can($this->permission());
    }

    public function tool(): array
    {
        return ['name' => $this->key(), 'description' => $this->description(), 'input_schema' => $this->schema()];
    }

    public function run(array $input, AssistantMessage $message, User $user): array
    {
        $data = Validator::make($input, $this->rules())->validate();

        return $this->record($data, $message, $user) + ['operation' => $this->key()];
    }

    protected function today(): string
    {
        return now()->toDateString();
    }
}
