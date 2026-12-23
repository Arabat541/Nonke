<?php

namespace App\Http\Controllers;

use App\Models\DeductionRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Déductions du formulaire d'état du troc, communes à toutes les boutiques. */
class DeductionRuleController extends Controller
{
    public function edit(): View
    {
        return view('settings.deductions', ['amounts' => DeductionRule::amounts()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $rules = ['amounts' => ['required', 'array']];
        foreach (DeductionRule::amounts() as $point => $answers) {
            foreach (array_keys($answers) as $answer) {
                $rules["amounts.$point.$answer"] = ['required', 'integer', 'min:0', 'max:100000000'];
            }
        }
        DeductionRule::setMany($request->validate($rules, [], ['amounts.*.*' => 'montant'])['amounts']);

        return redirect()->route('reglages.deductions.edit')->with('status', "Déductions enregistrées. Elles s'appliquent à toutes les boutiques.");
    }
}
