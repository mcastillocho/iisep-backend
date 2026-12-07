<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DocumentType;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class UserAccountService
{
    public function normalizeNullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    public function generateUniqueUsername(string $base): string
    {
        if (! User::withTrashed()->where('username', $base)->exists()) {
            return $base;
        }

        $suffix = 1;
        while (User::withTrashed()->where('username', $base.'_'.$suffix)->exists()) {
            $suffix++;
        }

        return $base.'_'.$suffix;
    }

    /**
     * Prevalida el apoderado antes de abrir una transacción de BD.
     *
     * @param  array<string, mixed>  $validated
     */
    public function prevalidateGuardian(array $validated, string $studentDocument, bool $requireDocumentWhenEnabled = true): ?string
    {
        if (! (bool) ($validated['has_guardian'] ?? false)) {
            return null;
        }

        $guardianDoc = $this->normalizeNullableString($validated['guardian_document'] ?? null);
        if ($guardianDoc === null) {
            if ($requireDocumentWhenEnabled) {
                throw ValidationException::withMessages([
                    'guardian_document' => 'El documento del apoderado es obligatorio.',
                ]);
            }

            return null;
        }

        if ($studentDocument !== '' && $guardianDoc === $studentDocument) {
            throw ValidationException::withMessages([
                'guardian_document' => 'El estudiante no puede ser su propio apoderado.',
            ]);
        }

        $existingGuardian = User::withTrashed()->where('document', $guardianDoc)->first();
        if ($existingGuardian !== null && $existingGuardian->trashed()) {
            throw ValidationException::withMessages([
                'guardian_document' => 'El documento del apoderado pertenece a una cuenta desactivada.',
            ]);
        }

        if ($existingGuardian === null) {
            $gFirst = trim((string) ($validated['guardian_first_name'] ?? ''));
            $gPat = trim((string) ($validated['guardian_paternal_surname'] ?? ''));
            if ($gFirst === '' || $gPat === '') {
                throw ValidationException::withMessages(array_filter([
                    'guardian_first_name' => $gFirst === '' ? 'El nombre del apoderado es obligatorio.' : null,
                    'guardian_paternal_surname' => $gPat === '' ? 'El apellido paterno del apoderado es obligatorio.' : null,
                ]));
            }
        }

        return $guardianDoc;
    }

    /**
     * Busca el usuario apoderado por documento o lo crea en BD con credenciales iniciales.
     *
     * @param  array<string, mixed>  $validated
     */
    public function resolveOrCreateGuardianId(?string $guardianDoc, array $validated): ?int
    {
        if ($guardianDoc === null) {
            return null;
        }

        $guardianUser = User::query()->where('document', $guardianDoc)->first();
        if ($guardianUser !== null) {
            return $guardianUser->id;
        }

        $created = User::query()->create([
            'first_name' => trim((string) $validated['guardian_first_name']),
            'paternal_surname' => trim((string) $validated['guardian_paternal_surname']),
            'maternal_surname' => $this->normalizeNullableString($validated['guardian_maternal_surname'] ?? null),
            'document' => $guardianDoc,
            'document_type' => DocumentType::DNI,
            'phone' => $this->normalizeNullableString($validated['guardian_phone'] ?? null),
            'email' => $this->normalizeNullableString($validated['guardian_email'] ?? null),
            'username' => $this->generateUniqueUsername('apod_'.strtolower($guardianDoc)),
            'password' => $guardianDoc,
        ]);

        return $created->id;
    }
}
