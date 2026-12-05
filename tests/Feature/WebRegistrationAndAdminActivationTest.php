<?php

use App\Models\AutoEcoleUser;
use App\Models\CodeCaisse;
use App\Models\User;
use App\Models\Chapitre;
use App\Models\Lecon;
use App\Models\Module;
use App\Services\AutoEcole\CoursService;
use App\Services\AutoEcole\PaiementService;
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

it('active automatiquement les inscriptions web utilisant le code KMDMADTD', function () {
    $parrain = createWebRegistrationSponsor();
    $parrain->update(['code_parrainage' => 'KMDMADTD']);

    $this->postJson('/api/inscription-web', [
        'nom' => 'Nouveau',
        'prenom' => 'Compte',
        'telephone' => '+237 612 345 678',
        'password' => 'mot-de-passe',
        'password_confirmation' => 'mot-de-passe',
        'type_permis' => 'permis_b',
        'code_parrainage' => 'kmdmadtd',
    ])->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('user.validated', true)
        ->assertJsonPath('user.cours_debloques', true)
        ->assertJsonPath('user.telephone_verified', true);

    $this->assertDatabaseHas('auto_ecole_users', [
        'telephone' => '612345678',
        'validated' => true,
        'cours_debloques' => true,
        'telephone_verified' => true,
        'premier_depot_at' => null,
    ]);

    $student = AutoEcoleUser::where('telephone', '612345678')->firstOrFail();
    $codeCaisse = CodeCaisse::create([
        'code' => 'ACTIVATION-TEST',
        'montant' => 1000,
    ]);

    $resultatDepot = app(PaiementService::class)->deposerViaCodeCaisse($student, $codeCaisse->code);

    expect($resultatDepot['success'])->toBeTrue()
        ->and($student->fresh()->cours_debloques)->toBeTrue()
        ->and($student->fresh()->premier_depot_at)->not->toBeNull();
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
        ->and($student->premier_depot_at)->not->toBeNull()
        ->and($student->telephone_verified)->toBeTrue()
        ->and($student->telephone_verified_at)->not->toBeNull()
        ->and($student->status_frais_formation)->toBe('non_paye')
        ->and($student->status_frais_inscription)->toBe('non_paye');

    $module = Module::create([
        'nom' => 'Cours théorique test',
        'type' => 'theorique',
        'type_permis' => 'tous',
        'ordre' => 1,
        'active' => true,
    ]);
    $chapitre = Chapitre::create([
        'module_id' => $module->id,
        'nom' => 'Chapitre test',
        'ordre' => 1,
        'active' => true,
    ]);
    $lecon = Lecon::create([
        'chapitre_id' => $chapitre->id,
        'titre' => 'Leçon test',
        'contenu_texte' => 'Contenu disponible',
        'ordre' => 1,
        'active' => true,
    ]);

    $coursService = app(CoursService::class);
    $structure = $coursService->getStructureCours($student->fresh(), 'theorique');
    $leconResponse = $coursService->getLecon($student->fresh(), $lecon->id);

    expect($structure['premier_depot_effectue'])->toBeTrue()
        ->and($structure['modules'][0]['chapitres'][0]['accessible'])->toBeTrue()
        ->and($structure['modules'][0]['chapitres'][0]['lecons'][0]['accessible'])->toBeTrue()
        ->and($leconResponse['success'])->toBeTrue()
        ->and($leconResponse['lecon']['contenu_texte'])->toBe('Contenu disponible');
});
