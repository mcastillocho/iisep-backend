<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\Student;

use App\Enums\DocumentType;
use App\Models\Staff;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class StoreStudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $staff = $this->user()?->staff;

        return $staff instanceof Staff
            && ($staff->isAdmin() || $staff->isCoordinador() || $staff->isSecretaria());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $todayInPeru = Carbon::now('America/Lima')->toDateString();
        $documentTypeInput = (string) ($this->input('document_type') ?: DocumentType::DNI->value);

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
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'has_guardian' => ['nullable', 'boolean'],
            'guardian_document' => ['nullable', 'string', 'max:20'],
            'guardian_first_name' => ['nullable', 'string', 'max:100'],
            'guardian_paternal_surname' => ['nullable', 'string', 'max:100'],
            'guardian_maternal_surname' => ['nullable', 'string', 'max:100'],
            'guardian_phone' => ['nullable', 'string', 'max:30'],
            'guardian_email' => ['nullable', 'email', 'max:255'],
        ];
    }

    public function resolvedDocumentType(): DocumentType
    {
        return DocumentType::from((string) ($this->input('document_type') ?: DocumentType::DNI->value));
    }
}
