<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\User;
use App\Support\ActivityPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ActivityLogController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'du' => ['nullable', 'date'],
            'au' => ['nullable', 'date'],
            'user_id' => ['nullable', 'integer'],
            'log_name' => ['nullable', Rule::in(array_keys(ActivityPresenter::LOG_NAMES))],
        ]);

        // Le filtre boutique vient du sélecteur de l'en-tête (scope automatique sur Activity).
        $activities = Activity::with(['causer', 'shop'])
            ->when($filters['du'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', Carbon::parse($d)->startOfDay()))
            ->when($filters['au'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', Carbon::parse($d)->endOfDay()))
            ->when($filters['user_id'] ?? null, fn ($q, $id) => $q->where('causer_type', (new User)->getMorphClass())->where('causer_id', $id))
            ->when($filters['log_name'] ?? null, fn ($q, $name) => $q->where('log_name', $name))
            ->latest('created_at')->latest('id')
            ->paginate(25)
            ->withQueryString();

        return view('activity.index', [
            'activities' => $activities,
            'filters' => $filters,
            'users' => User::orderBy('name')->get(['id', 'name']),
        ]);
    }
}
