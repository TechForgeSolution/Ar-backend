<?php

namespace App\Services\AutoEcole;

use App\Models\AutoEcoleUser;
use App\Models\Filleul;
use App\Models\ConfigPaiement;
use App\Models\AutoEcoleNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AuthService
{
    // =========================================================================
    // INSCRIPTION
    // =========================================================================

    public function inscription(
        array $data,
        bool $telephoneVerified = true,
        bool $activateAccount = false
    ): array
    {
        Log::info('Début inscription', [
            'telephone'       => $data['telephone'],
            'code_parrainage' => $data['code_parrainage'] ?? 'absent',
            'nom_prenom'      => trim(($data['nom'] ?? '') . ' ' . ($data['prenom'] ?? '')),
        ]);

        DB::beginTransaction();

        try {
            $codeParrainage = $this->genererCodeParrainage();

            $parrain = AutoEcoleUser::where('code_parrainage', $data['code_parrainage'])->first();

            if (!$parrain) {
                Log::warning('Code de parrainage invalide', ['code_saisi' => $data['code_parrainage']]);
                DB::rollBack();
                return ['success' => false, 'message' => 'Code de parrainage invalide.'];
            }

            $parrainId = $this->trouverEmplacementFilleul($parrain);

            $user = AutoEcoleUser::create([
                'nom'                => $data['nom'],
                'prenom'             => $data['prenom'],
                'telephone'          => $data['telephone'],
                'password'           => Hash::make($data['password']),
                'auth_provider'      => 'telephone',
                'date_naissance'     => $data['date_naissance'] ?? null,
                'type_permis'        => $data['type_permis'] ?? 'permis_b',
                'centre_examen_id'   => $data['centre_examen_id'] ?? null,
                'code_parrainage'    => $codeParrainage,
                'parrain_id'         => $parrainId,
                'profil_complet'     => true,
                'telephone_verified' => $telephoneVerified || $activateAccount,
                'telephone_verified_at' => ($telephoneVerified || $activateAccount) ? now() : null,
                'email_verified'     => false,
                'solde'              => 0,
                'validated'          => $activateAccount,
                'cours_debloques'    => $activateAccount,
            ]);

            Log::info('Utilisateur créé', [
                'user_id'       => $user->id,
                'auth_provider' => 'telephone',
                'parrain_id'    => $parrainId,
            ]);

            if ($parrainId) {
                Filleul::create([
                    'parrain_id' => $parrainId,
                    'filleul_id' => $user->id,
                ]);

                AutoEcoleNotification::envoyer(
                    $parrainId,
                    'Nouveau filleul !',
                    "{$user->prenom} {$user->nom} s'est inscrit avec votre code de parrainage.",
                    'parrainage'
                );
            }

            DB::commit();

            Log::info('Inscription terminée avec succès', ['user_id' => $user->id]);

            $token = $user->createToken('auto-ecole-token')->plainTextToken;

            return [
                'success'         => true,
                'message'         => 'Inscription réussie',
                'user'            => $user->fresh()->load(['centreExamen', 'parrain']),
                'token'           => $token,
                'code_parrainage' => $codeParrainage,
            ];

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Échec inscription', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);
            return ['success' => false, 'message' => 'Erreur lors de l\'inscription : ' . $e->getMessage()];
        }
    }

    // =========================================================================
    // CONNEXION CLASSIQUE (téléphone)
    // =========================================================================

    public function connexion(string $telephone, string $password): array
    {
        Log::debug('Service Auth - Tentative de connexion', [
            'telephone' => $telephone,
        ]);

        $user = AutoEcoleUser::where('telephone', $telephone)->first();

        if (!$user) {
            Log::warning('Utilisateur non trouvé', ['telephone' => $telephone]);
            return ['success' => false, 'message' => 'Identifiants incorrects'];
        }

        if (!Hash::check($password, $user->password)) {
            Log::warning('Mot de passe incorrect', ['user_id' => $user->id]);
            return ['success' => false, 'message' => 'Identifiants incorrects'];
        }

        Log::info('Mot de passe vérifié', ['user_id' => $user->id]);

        try {
            $token = $user->createToken('auto-ecole-token')->plainTextToken;

            return [
                'success' => true,
                'message' => 'Connexion réussie',
                'user'    => $user->load(['session', 'centreExamen', 'parrain', 'lieuxPratique']),
                'token'   => $token,
            ];

        } catch (\Exception $e) {
            Log::error('Erreur création token', ['user_id' => $user->id, 'exception' => $e->getMessage()]);
            return ['success' => false, 'message' => 'Erreur lors de la création de la session'];
        }
    }

    // =========================================================================
    // PROFIL & MISE À JOUR
    // =========================================================================

    public function deconnexion(AutoEcoleUser $user): array
    {
        $user->tokens()->delete();
        return ['success' => true, 'message' => 'Déconnexion réussie'];
    }

    public function profil(AutoEcoleUser $user): array
    {
        return [
            'success' => true,
            'user'    => $user->load(['session', 'centreExamen', 'parrain', 'filleuls', 'lieuxPratique']),
        ];
    }

    public function mettreAJourProfil(AutoEcoleUser $user, array $data): array
    {
        $champsModifiables = ['nom', 'prenom', 'telephone', 'quartier', 'type_cours'];

        foreach ($champsModifiables as $champ) {
            if (isset($data[$champ])) {
                $user->{$champ} = $data[$champ];
            }
        }

        if (!empty($data['password'])) {
            $user->password = Hash::make($data['password']);
        }

        if (isset($data['lieux_pratique']) && is_array($data['lieux_pratique'])) {
            $user->lieuxPratique()->sync($data['lieux_pratique']);
        }

        $user->save();

        return [
            'success' => true,
            'message' => 'Profil mis à jour',
            'user'    => $user->fresh()->load(['session', 'centreExamen', 'parrain', 'lieuxPratique']),
        ];
    }

    public function reinitialiserMotDePasse(string $telephone, string $nouveauPassword): array
    {
        $user = AutoEcoleUser::where('telephone', $telephone)->first();

        if (!$user) {
            return ['success' => false, 'message' => 'Utilisateur non trouvé'];
        }

        $user->password = Hash::make($nouveauPassword);
        $user->save();

        return ['success' => true, 'message' => 'Mot de passe réinitialisé avec succès'];
    }

    public function getCodeParrainageDefaut(): array
    {
        $config = ConfigPaiement::getConfig();
        return [
            'success'         => true,
            'code_parrainage' => $config->code_parrainage_defaut ?? null,
        ];
    }

    // =========================================================================
    // MÉTHODES PRIVÉES
    // =========================================================================

    private function genererCodeParrainage(): string
    {
        do {
            $code = strtoupper(Str::random(8));
        } while (AutoEcoleUser::where('code_parrainage', $code)->exists());

        return $code;
    }

    private function trouverEmplacementFilleul(AutoEcoleUser $parrain): ?int
    {
        $nbFilleuls = Filleul::where('parrain_id', $parrain->id)->count();

        if ($nbFilleuls < 3) {
            return $parrain->id;
        }

        $filleuls = Filleul::where('parrain_id', $parrain->id)
            ->orderBy('created_at')
            ->get();

        foreach ($filleuls as $filleul) {
            $sousParrain = AutoEcoleUser::find($filleul->filleul_id);
            if ($sousParrain) {
                $emplacement = $this->trouverEmplacementFilleul($sousParrain);
                if ($emplacement) {
                    return $emplacement;
                }
            }
        }

        return null;
    }

    private function normaliserTelephone(string $telephone): string
    {
        $chiffres = preg_replace('/\D/', '', $telephone);

        if (strlen($chiffres) === 9) {
            return '+237' . $chiffres;
        }

        if (strlen($chiffres) === 12 && str_starts_with($chiffres, '237')) {
            return '+' . $chiffres;
        }

        return '+' . $chiffres;
    }

}