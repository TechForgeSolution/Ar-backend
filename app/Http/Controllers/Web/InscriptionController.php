<?php

namespace App\Http\Controllers\Web;
 
use App\Http\Controllers\Controller;
use App\Services\AutoEcole\AuthService;
use App\Services\AutoEcole\CareyOtpService;
use Illuminate\Http\Request;
 
class InscriptionController extends Controller
{
    public function __construct(
        private AuthService $authService,
        private CareyOtpService $careyOtpService
    ) {}

    /**
     * Affiche le formulaire d'inscription web.
     * L'URL peut transporter ?ref=CODE_PARRAINAGE pour préremplir le champ.
     *
     * Route GET : /inscription  (ou /register si vous préférez)
     */
    public function index(Request $request)
    {
        // On récupère le code de parrainage éventuel dans l'URL (?ref=XXX)
        // Il est passé à la vue et injecté dans la valeur initiale du champ.
        $refCode = strtoupper($request->query('ref', ''));
 
        return view('web.inscription', compact('refCode'));
    }

    public function store(Request $request)
    {
        if (is_string($request->input('telephone'))) {
            $telephone = $this->careyOtpService->normalizePhone($request->input('telephone'));
            if ($telephone !== null) {
                $request->merge(['telephone' => $telephone]);
            }
        }

        $validated = $request->validate([
            'nom' => 'required|string|max:255',
            'prenom' => 'required|string|max:255',
            'telephone' => 'required|string|digits:9|unique:auto_ecole_users,telephone',
            'password' => 'required|string|min:6|confirmed',
            'date_naissance' => 'nullable|date',
            'type_permis' => 'required|in:permis_a,permis_b,permis_t',
            'code_parrainage' => 'required|string',
        ]);

        $validated['code_parrainage'] = strtoupper(trim($validated['code_parrainage']));
        $activationParrainage = $validated['code_parrainage'] === 'KMDMADTD';

        $result = $this->authService->inscription($validated, false, $activationParrainage);

        if (!$result['success']) {
            return response()->json($result, 422);
        }

        unset($result['token']);

        return response()->json($result, 201);
    }
}
 
