<?php

declare(strict_types=1);

use App\Enums\DocumentType;
use App\Enums\StaffPosition;
use App\Models\Branch;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

function makeAuthUser(string $username, string $email, string $document, string $password = 'Secret123!'): User
{
    return User::query()->create([
        'first_name' => 'Carlos',
        'paternal_surname' => 'Rojas',
        'maternal_surname' => 'Paredes',
        'document_type' => DocumentType::DNI,
        'document' => $document,
        'email' => $email,
        'username' => $username,
        'password' => $password,
    ]);
}

it('autentica personal staff por username y devuelve perfil y redirect_to /admin', function () {
    $branch = Branch::query()->create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $user = makeAuthUser('coord_auth', 'coord_auth@iisep.test', '72220001');
    Staff::query()->create([
        'user_id' => $user->id,
        'branch_id' => $branch->id,
        'position' => StaffPosition::COORD->value,
    ]);

    $response = $this->postJson('/api/auth/login', [
        'login' => 'coord_auth',
        'password' => 'Secret123!',
        'remember' => true,
    ]);

    $response->assertOk()
        ->assertJsonPath('redirect_to', '/admin')
        ->assertJsonPath('user.username', 'coord_auth')
        ->assertJsonPath('user.roles', ['staff'])
        ->assertJsonPath('user.staff.position', 'coord')
        ->assertJsonPath('user.staff.branch_id', $branch->id)
        ->assertJsonPath('user.staff.branch_name', 'Sede Comas');

    $this->assertAuthenticatedAs($user);
});

it('autentica estudiante por email y devuelve redirect_to /', function () {
    $user = makeAuthUser('est_auth', 'est_auth@iisep.test', '72220002');
    Student::query()->create(['user_id' => $user->id]);

    $response = $this->postJson('/api/auth/login', [
        'login' => 'est_auth@iisep.test',
        'password' => 'Secret123!',
    ]);

    $response->assertOk()
        ->assertJsonPath('redirect_to', '/')
        ->assertJsonPath('user.roles', ['student'])
        ->assertJsonPath('user.staff', null);

    $this->assertAuthenticatedAs($user);
});

it('rechaza credenciales inválidas y cuentas desactivadas con 422 JSON incluso sin header Accept', function () {
    $user = makeAuthUser('deleted_auth', 'deleted_auth@iisep.test', '72220003');
    $user->delete();

    $this->post('/api/auth/login', [
        'login' => 'deleted_auth',
        'password' => 'Secret123!',
    ])->assertUnprocessable()->assertJsonValidationErrors(['login']);

    $this->post('/api/auth/login', [
        'login' => 'no_existe',
        'password' => 'wrong',
    ])->assertUnprocessable()->assertJsonValidationErrors(['login']);

    $this->assertGuest();
});

it('aplica rate limiting tras 5 intentos fallidos de inicio de sesión', function () {
    $user = makeAuthUser('ratelimit_user', 'rl@iisep.test', '72220004');
    $key = 'api-login:ratelimit_user|127.0.0.1';
    RateLimiter::clear($key);

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/auth/login', [
            'login' => 'ratelimit_user',
            'password' => 'wrong-password',
        ])->assertUnprocessable();
    }

    $this->postJson('/api/auth/login', [
        'login' => 'ratelimit_user',
        'password' => 'Secret123!',
    ])->assertStatus(429)
        ->assertJsonStructure(['message', 'retry_after']);

    $this->assertGuest();
    RateLimiter::clear($key);
});

it('cierra sesión vía /api/auth/logout y exige autenticación para invitados', function () {
    // Sin autenticar y sin header Accept -> 401 JSON
    $this->post('/api/auth/logout')
        ->assertUnauthorized()
        ->assertJsonStructure(['message']);

    $user = makeAuthUser('logout_user', 'logout@iisep.test', '72220005');

    $this->actingAs($user)
        ->postJson('/api/auth/logout')
        ->assertOk()
        ->assertJsonPath('redirect_to', '/');

    $this->assertGuest();
});

it('emite token Sanctum Bearer cuando se envía device_name, permite consumir API protegida y revoca solo ese dispositivo en logout', function () {
    $user = makeAuthUser('token_student', 'token_student@iisep.test', '72220006');
    Student::query()->create(['user_id' => $user->id]);

    // 1. Login desde dispositivo A con device_name -> devuelve token Bearer sin sesión cookie
    $loginA = $this->postJson('/api/auth/login', [
        'login' => 'token_student',
        'password' => 'Secret123!',
        'device_name' => 'android-pixel',
    ]);

    $loginA->assertOk()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('user.username', 'token_student')
        ->assertJsonPath('user.roles', ['student'])
        ->assertJsonStructure(['message', 'token', 'token_type', 'redirect_to', 'user']);

    $tokenA = (string) $loginA->json('token');
    expect($tokenA)->not->toBeEmpty();

    // 2. Login desde dispositivo B
    $tokenB = (string) $this->postJson('/api/auth/login', [
        'login' => 'token_student@iisep.test',
        'password' => 'Secret123!',
        'device_name' => 'web-externo',
    ])->assertOk()->json('token');

    expect($user->tokens()->count())->toBe(2);

    // 3. Consumir endpoints protegidos usando Authorization: Bearer <token>
    $this->withToken($tokenA)
        ->getJson('/api/perfil')
        ->assertOk()
        ->assertJsonPath('data.username', 'token_student');

    $this->withToken($tokenA)
        ->getJson('/api/estudiante/cursos')
        ->assertOk()
        ->assertJsonPath('can_self_enroll', true);

    // 4. Logout con token A revoca únicamente token A (token B sigue vivo)
    $this->withToken($tokenA)
        ->postJson('/api/auth/logout')
        ->assertOk()
        ->assertJsonPath('redirect_to', '/');

    expect($user->tokens()->count())->toBe(1);

    // Limpiar usuario cacheado en el guard para simular una petición HTTP nueva
    app('auth')->forgetGuards();

    $this->withToken($tokenA)
        ->getJson('/api/perfil')
        ->assertUnauthorized();

    app('auth')->forgetGuards();

    $this->withToken($tokenB)
        ->getJson('/api/perfil')
        ->assertOk()
        ->assertJsonPath('data.username', 'token_student');
});

it('rechaza credenciales inválidas o cuenta eliminada al solicitar token con device_name sin crear tokens', function () {
    $user = makeAuthUser('deleted_token', 'deleted_token@iisep.test', '72220007');
    $user->delete();

    $this->postJson('/api/auth/login', [
        'login' => 'deleted_token',
        'password' => 'Secret123!',
        'device_name' => 'mobile-app',
    ])->assertUnprocessable()->assertJsonValidationErrors(['login']);

    expect($user->tokens()->count())->toBe(0);
});
