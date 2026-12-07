<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\Teacher;

use App\Enums\DocumentType;
use App\Models\Staff;
use App\Models\Teacher;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class UpdateTeacherRequest extends FormRequest
{
    public function authorize(): bool
    {
        $staff = $this->user()?->staff;
        if (! $staff instanceof Staff || (! $staff->isAdmin() && ! $staff->isCoordinador())) {
            return false;
        }

        $teacher = $this->route('teacher');
        if (! $teacher instanceof Teacher) {
            return false;
        }

        $teacher->load(['user.staff:id,user_id,branch_id,position']);
        $user = $teacher->user;

        abort_if($user === null, 404, 'El usuario asociado al docente no existe.');

        // Anti-escalamiento: Coordinación no puede modificar un usuario que también es Admin General
        if (! $staff->isAdmin() && $user->staff !== null && $user->staff->isAdmin()) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $todayInPeru = Carbon::now('America/Lima')->toDateString();
        $documentTypeInput = $this->documentTypeInput();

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
            'specialty' => ['nullable', 'string', 'max:500'],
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
        $teacher = $this->route('teacher');
        $fallback = $teacher instanceof Teacher && $teacher->user !== null
            ? $teacher->user->document_type->value
            : DocumentType::DNI->value;

        return (string) ($this->input('document_type') ?: $fallback);
    }
}
