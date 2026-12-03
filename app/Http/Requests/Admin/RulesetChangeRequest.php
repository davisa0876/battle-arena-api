<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** Body of draft edits and validation: bounded dotted-path changes against a known draft state. */
class RulesetChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'base_checksum' => ['required', 'string', 'size:64'],
            'changes' => ['required', 'array', 'min:1', 'max:50'],
            'changes.*' => ['nullable'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, mixed> */
    public function changes(): array
    {
        $changes = (array) $this->validated('changes');
        foreach (array_keys($changes) as $path) {
            if (preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+){0,7}$/', (string) $path) !== 1) {
                abort(422, 'Invalid path.');
            }
        }

        return $changes;
    }
}
