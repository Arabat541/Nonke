<?php

namespace App\Http\Controllers;

use App\Http\Requests\AccessoryRequest;
use App\Models\Accessory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class AccessoryController extends Controller
{
    public function create(): View
    {
        return view('catalog.accessory', ['accessory' => new Accessory]);
    }

    public function store(AccessoryRequest $request): RedirectResponse|JsonResponse
    {
        $accessory = Accessory::create($request->safe()->only(['name', 'category']));

        if ($request->expectsJson()) {
            return response()->json(['id' => $accessory->id, 'label' => $accessory->name], 201);
        }

        return redirect()->route('catalogue.index')->with('status', "Accessoire {$accessory->name} ajouté.");
    }

    public function edit(Accessory $accessory): View
    {
        return view('catalog.accessory', ['accessory' => $accessory]);
    }

    public function update(AccessoryRequest $request, Accessory $accessory): RedirectResponse
    {
        $accessory->update($request->safe()->only(['name', 'category']));

        return redirect()->route('catalogue.index')->with('status', "Accessoire {$accessory->name} enregistré.");
    }

    public function archive(Accessory $accessory): RedirectResponse
    {
        $accessory->update(['is_active' => false]);

        return back()->with('status', "Accessoire {$accessory->name} archivé : il n'est plus proposé dans les factures fournisseurs.");
    }

    public function restore(Accessory $accessory): RedirectResponse
    {
        $accessory->update(['is_active' => true]);

        return back()->with('status', "Accessoire {$accessory->name} réactivé.");
    }
}
