<?php

namespace App\Http\Controllers;

use App\Models\Accessory;
use App\Models\PhoneModel;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CatalogController extends Controller
{
    public function index(Request $request): View
    {
        $category = $request->query('categorie');

        return view('catalog.index', [
            'models' => PhoneModel::query()
                ->when(array_key_exists((string) $category, PhoneModel::CATEGORIES), fn ($q) => $q->where('category', $category))
                ->orderByDesc('is_active')->orderBy('brand')->orderBy('name')->get(),
            'accessories' => Accessory::orderByDesc('is_active')->orderBy('name')->get(),
            'category' => $category,
        ]);
    }
}
