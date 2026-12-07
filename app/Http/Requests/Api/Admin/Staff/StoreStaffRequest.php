<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\Staff;

use App\Enums\DocumentType;
use App\Enums\StaffPosition;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class StoreStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        $staff = $this->user()?->staff;

        return $staff instanceof Staff && $staff->isAdmin();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $todayInPeru = Carbon::now('America/Lima')->toDateString();
        $documentTypeInput = (string) ($this->input('document_type') ?: DocumentType::DNI->value);
        $rawDocument = trim((string) $this->input('document', ''));

        $existingUserPreview = $rawDocument !== '' && DocumentType::tryFrom($documentTypeInput) !== null
            ? User::withTrashed()
                ->where('document_type', $documentTypeInput)
                ->where('document', $rawDocument)
                ->first()
            : null;

        $isNewUser = $existingUserPreview === null;
        $positionInput = (string) $this->input('position', '');
        $requiresBranch = $positionInput !== StaffPosition::ADMIN->value;

        return [
            'first_name' => [Rule::requiredIf($isNewUser), 'nullable', 'string', 'max:100'],
            'paternal_surname' => [Rule::requiredIf($isNewUser), 'nullable', 'string', 'max:100'],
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
            'username' => ['nullable', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
            'password' => ['nullable', 'string', 'min:6', 'max:100'],
        ];
    }

    public function resolvedDocumentType(): DocumentType
    {
        return DocumentType::from((string) ($this->input('document_type') ?: DocumentType::DNI->value));
    }
}
