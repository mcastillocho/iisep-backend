<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\DocumentType;
use App\Models\Branch;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

test('profile endpoints require auth and return 401 json even without accept header', function () {
    $this->get('/api/perfil')
        ->assertUnauthorized()
        ->assertHeader('content-type', 'application/json');

    $this->put('/api/perfil', ['email' => 'test@iisep.edu.pe'])
        ->assertUnauthorized()
        ->assertHeader('content-type', 'application/json');

    $this->put('/api/perfil/password', [])
        ->assertUnauthorized()
        ->assertHeader('content-type', 'application/json');
});

test('multi-role user (staff + teacher + student) can read and update own basic profile without altering identity or roles', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 6, 14, 0, 0, 'America/Lima'));

    try {
        $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);

        $user = User::create([
            'first_name' => 'Carlos',
            'paternal_surname' => 'Gomez',
            'maternal_surname' => 'Paredes',
            'document' => '34567890',
            'document_type' => DocumentType::DNI,
            'birth_date' => '1990-05-10',
            'email' => 'carlos.old@iisep.edu.pe',
            'phone' => '900111222',
            'username' => 'cgomez',
            'password' => 'ClaveActual123',
        ]);

        Staff::create(['user_id' => $user->id, 'branch_id' => $branch->id, 'position' => 'coord']);
        Teacher::create(['user_id' => $user->id, 'specialty' => 'Barbería Profesional']);
        Student::create(['user_id' => $user->id]);

        // GET /api/perfil devuelve los 3 roles en una sola consulta limpia
        $this->actingAs($user)
            ->getJson(route('api.profile.show'))
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.username', 'cgomez')
            ->assertJsonPath('data.roles', ['staff', 'teacher', 'student'])
            ->assertJsonPath('data.staff.position', 'coord')
            ->assertJsonPath('data.staff.branch_name', 'Sede Comas')
            ->assertJsonPath('data.teacher.specialty', 'Barbería Profesional')
            ->assertJsonPath('data.student.guardian_id', null);

        // PUT /api/perfil solo actualiza email, phone, birth_date e ignora campos protegidos
        $this->actingAs($user)
            ->putJson(route('api.profile.update'), [
                'email' => 'carlos.nuevo@iisep.edu.pe',
                'phone' => '987654321',
                'birth_date' => '1991-06-15',
                // Campos protegidos que deben ser ignorados por completo:
                'first_name' => 'Hackeado',
                'paternal_surname' => 'Malicioso',
                'document' => '99999999',
                'username' => 'admin_hack',
                'position' => 'admin',
                'branch_id' => null,
            ])
            ->assertOk()
            ->assertJsonPath('data.email', 'carlos.nuevo@iisep.edu.pe')
            ->assertJsonPath('data.phone', '987654321')
            ->assertJsonPath('data.birth_date', '1991-06-15')
            ->assertJsonPath('data.first_name', 'Carlos')
            ->assertJsonPath('data.paternal_surname', 'Gomez')
            ->assertJsonPath('data.document', '34567890')
            ->assertJsonPath('data.username', 'cgomez')
            ->assertJsonPath('data.staff.position', 'coord')
            ->assertJsonPath('data.staff.branch_id', $branch->id);

        // Rechaza email inválido y birth_date futuro
        $this->actingAs($user)
            ->putJson(route('api.profile.update'), [
                'email' => 'no-es-correo',
                'birth_date' => '2026-12-07',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'birth_date']);
    } finally {
        Carbon::setTestNow();
    }
});

test('any authenticated user (including pure student) can change own password with strict validation', function () {
    $studentUser = User::create([
        'first_name' => 'Diego',
        'paternal_surname' => 'Mendoza',
        'document' => '76543210',
        'document_type' => DocumentType::DNI,
        'username' => 'est_76543210',
        'password' => '76543210',
    ]);
    Student::create(['user_id' => $studentUser->id]);

    // Contraseña actual incorrecta -> 422
    $this->actingAs($studentUser)
        ->putJson(route('api.profile.password'), [
            'current_password' => 'incorrecta',
            'password' => 'NuevaClave123',
            'password_confirmation' => 'NuevaClave123',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['current_password']);

    // Misma contraseña que la actual -> 422
    $this->actingAs($studentUser)
        ->putJson(route('api.profile.password'), [
            'current_password' => '76543210',
            'password' => '76543210',
            'password_confirmation' => '76543210',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['password']);

    // Confirmación no coincide o muy corta -> 422
    $this->actingAs($studentUser)
        ->putJson(route('api.profile.password'), [
            'current_password' => '76543210',
            'password' => 'corta',
            'password_confirmation' => 'otra',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['password']);

    // Cambio válido -> 200 y hash actualizado en users
    $this->actingAs($studentUser)
        ->putJson(route('api.profile.password'), [
            'current_password' => '76543210',
            'password' => 'MiClaveSegura2026',
            'password_confirmation' => 'MiClaveSegura2026',
        ])
        ->assertOk()
        ->assertJsonPath('message', 'Contraseña actualizada correctamente.');

    expect(Hash::check('MiClaveSegura2026', $studentUser->fresh()->password))->toBeTrue()
        ->and(Hash::check('76543210', $studentUser->fresh()->password))->toBeFalse();
});
