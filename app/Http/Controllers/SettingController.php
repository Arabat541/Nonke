<?php

namespace App\Http\Controllers;

use App\Http\Requests\SettingsRequest;
use App\Models\BackupRun;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class SettingController extends Controller
{
    public function edit(Settings $settings): View
    {
        return view('settings.edit', ['s' => array_merge(Settings::DEFAULTS, $settings->all()), 'backup' => BackupRun::lastSuccess(), 'failure' => BackupRun::latest('id')->first()?->error]);
    }

    public function update(SettingsRequest $request, Settings $settings): RedirectResponse
    {
        $settings->setMany($request->typed());

        return redirect()->route('reglages.edit')->with('status', 'Réglages enregistrés. Ils s\'appliquent à toutes les boutiques.');
    }
}
