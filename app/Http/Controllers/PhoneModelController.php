<?php

namespace App\Http\Controllers;

use App\Http\Requests\PhoneModelRequest;
use App\Models\PhoneModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class PhoneModelController extends Controller
{
    public function create(): View
    {
        return view('catalog.model', ['model' => new PhoneModel(['category' => 'telephone'])]);
    }

    /**
     * Le formulaire classique (patron) redirige ; la création rapide depuis une facture répond en JSON.
     */
    public function store(PhoneModelRequest $request): RedirectResponse|JsonResponse
    {
        $model = PhoneModel::create($request->safe()->only(['brand', 'name', 'category']));

        if ($request->expectsJson()) {
            return response()->json(['id' => $model->id, 'label' => $model->label(), 'category' => $model->category], 201);
        }

        return redirect()->route('catalogue.index')->with('status', "Modèle {$model->label()} ajouté.");
    }

    public function edit(PhoneModel $phoneModel): View
    {
        return view('catalog.model', ['model' => $phoneModel]);
    }

    public function update(PhoneModelRequest $request, PhoneModel $phoneModel): RedirectResponse
    {
        $phoneModel->update($request->safe()->only(['brand', 'name', 'category']));

        return redirect()->route('catalogue.index')->with('status', "Modèle {$phoneModel->label()} enregistré.");
    }

    public function archive(PhoneModel $phoneModel): RedirectResponse
    {
        $phoneModel->update(['is_active' => false]);

        return back()->with('status', "Modèle {$phoneModel->label()} archivé : il n'est plus proposé dans les factures fournisseurs.");
    }

    public function restore(PhoneModel $phoneModel): RedirectResponse
    {
        $phoneModel->update(['is_active' => true]);

        return back()->with('status', "Modèle {$phoneModel->label()} réactivé.");
    }
}
