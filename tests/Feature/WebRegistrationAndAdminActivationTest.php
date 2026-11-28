<?php

use App\Models\AutoEcoleUser;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

function createWebRegistrationSponsor(): AutoEcoleUser
{
    return AutoEcoleUser::create([
        'nom' => 'Parrain',
        'prenom' => 'Test',
        'telephone' => '612345670',
        'password' => Hash::make('mot-de-passe'),
        'code_parrainage' => 'PARRAIN'.Str::upper(Str::random(5)),
    ]);
}

function createAdminActivationStudent(array $attributes = []): AutoEcoleUser
{
    return AutoEcoleUser::create(array_merge([
        'nom' => 'Étudiant',
        'prenom' => 'Test',
        'telephone' => '612345671',
        'password' => Hash::make('mot-de-passe'),
        'code_parrainage' => Str::upper(Str::random(10)),
        'telephone_verified' => false,
        'telephone_verified_at' => null,
        'validated' => false,
        'cours_debloques' => false,
    ], $attributes));
}

it('crée un compte web sans exiger de vérification WhatsApp', function () {
    $parrain = createWebRegistrationSponsor();

    $this->postJson('/api/inscription-web', [
        'nom' => 'Nouveau',
        'prenom' => 'Compte',
        'telephone' => '+237 612 345 679',
        'password' => 'mot-de-passe',
        'password_confirmation' => 'mot-de-passe',
        'type_permis' => 'permis_b',
        'code_parrainage' => $parrain->code_parrainage,
    ])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('user.telephone_verified', false)
        ->assertJsonMissingPath('token');

    $this->assertDatabaseHas('auto_ecole_users', [
        'telephone' => '612345679',
        'telephone_verified' => false,
    ]);
});

it('permet à un utilisateur authentifié d’activer le compte et les cours sans changer les paiements', function () {
    $admin = User::create([
        'name' => 'Admin test',
        'email' => 'admin-activation@example.com',
        'password' => Hash::make('mot-de-passe'),
    ]);
    $student = createAdminActivationStudent();

    $this->actingAs($admin)
        ->post(route('admin.auto-ecole.users.activate', $student))
        ->assertRedirect()
        ->assertSessionHas('success');

    $student->refresh();

    expect($student->validated)->toBeTrue()
        ->and($student->cours_debloques)->toBeTrue()
        ->and($student->telephone_verified)->toBeTrue()
        ->and($student->telephone_verified_at)->not->toBeNull()
        ->and($student->status_frais_formation)->toBe('non_paye')
        ->and($student->status_frais_inscription)->toBe('non_paye');
});
