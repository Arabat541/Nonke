<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Shop;
use App\Support\ShopContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;

/** Message après l'envoi d'un formulaire à jeton : réussite, ou jeton déjà utilisé (rien n'a été écrit). */
trait AnnouncesReplay
{
    /**
     * $document : ce que l'action a renvoyé ; au rejeu elle le relit en base, il n'est donc pas « créé à l'instant ».
     * $recorded dit ce qui avait été enregistré : le contenu renvoyé a pu changer (bouton Retour).
     * Le patron peut avoir changé de boutique entre les deux envois : la fiche y est introuvable, on montre $listUrl et on
     * nomme la boutique. Un non-patron n'arrive jamais là, l'action refuse le jeton d'une autre boutique.
     */
    private function announceOnce(Model $document, int $shopId, string $url, string $listUrl, string $success, string $recorded): RedirectResponse
    {
        if ($document->wasRecentlyCreated) {
            return redirect($url)->with('status', $success);
        }

        $viewed = app(ShopContext::class)->shopId();
        if ($viewed !== null && $viewed !== $shopId) {
            $url = $listUrl;
            $recorded .= ' (boutique '.Shop::findOrFail($shopId)->displayName().')';
        }

        return redirect($url)->with('replayed', $this->alreadyUsed($recorded, $document->created_at));
    }

    private function alreadyUsed(string $recorded, CarbonInterface $at): string
    {
        $when = $at->isToday() ? $at->format('\à H:i') : $at->format('\l\e d/m/Y \à H:i');

        return "Ce formulaire avait déjà servi : {$recorded} {$when}. Rien de nouveau n'a été enregistré.";
    }
}
