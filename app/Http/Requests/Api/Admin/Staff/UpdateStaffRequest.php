<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\Staff;

use App\Enums\DocumentType;
use App\Enums\StaffPosition;
use App\Models\Staff;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class UpdateStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actorStaff = $this->user()?->staff;
        if (! $actorStaff instanceof Staff || ! $actorStaff->isAdmin()) {
            return false;
        }

        $staff = $this->route('staff');
        if (! $staff instanceof Staff) {
            return false;
        }

        abort_if($staff->user === null, 404, 'El usuario asociado al personal no existe.');

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $todayInPeru = Carbon::now('America/Lima')->toDateString();
        $documentTypeInput = $this->documentTypeInput();

        $staff = $this->route('staff');
        $fallbackPosition = $staff instanceof Staff
            ? ($staff->position ?? StaffPosition::ADMIN->value)
            : StaffPosition::ADMIN->value;

        $positionInput = (string) ($this->input('position') ?: $fallbackPosition);
        $requiresBranch = $positionInput !== StaffPosition::ADMIN->value;

        return [
            'first_name' => ['required', 'string', 'max:100'],
            'paternal_surname' => ['required', 'string', 'max:100'],
            'maternal_surname' => ['nullable', 'string', 'max:100'],
            'document_type' => ['nullable', Rule::enum(DocumentType::class)],
            'document' => [
                'required',
                'string',
                $documentTypeInput === DocumentType::DNI->value ? 'regex:/^\d{8}$/' : 'max:20',
            ],
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$todayInPeru],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'position' => ['required', Rule::enum(StaffPosition::class)],
            'branch_id' => [
                Rule::requiredIf($requiresBranch),
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'username' => ['sometimes', 'nullable', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
            'password' => ['sometimes', 'nullable', 'string', 'min:6', 'max:100'],
        ];
    }

    public function resolvedDocumentType(): DocumentType
    {
        return DocumentType::from($this->documentTypeInput());
    }

    private function documentTypeInput(): string
    {
        $staff = $this->route('staff');
        $fallback = $staff instanceof Staff && $staff->user !== null
            ? $staff->user->document_type->value
            : DocumentType::DNI->value;

        return (string) ($this->input('document_type') ?: $fallback);
    }
}
