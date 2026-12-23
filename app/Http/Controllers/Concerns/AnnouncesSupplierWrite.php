<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\SupplierPaymentKind;
use App\Models\Purchase;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\User;
use App\Support\SupplierAccess;
use Illuminate\Http\RedirectResponse;

/** Message après l'envoi d'un formulaire fournisseur à jeton : réussite, ou jeton déjà utilisé (rien n'a été écrit). */
trait AnnouncesSupplierWrite
{
    /**
     * $document : ce que l'action a renvoyé. Au rejeu, elle le relit en base : il n'est ni « créé à l'instant », ni, pour une
     * réponse complète (qui modifie sa ligne au lieu d'en créer une), changé à l'instant.
     */
    private function announce(
        RedirectResponse $redirect,
        User $user,
        SupplierPayment|SupplierLedgerEntry|Purchase|SupplierReturn|SupplierReturnLine $document,
        string $success,
    ): RedirectResponse {
        return $document->wasRecentlyCreated || $document->wasChanged('outcome')
            ? $redirect->with('status', $success)
            : $redirect->with('replayed', $this->replayMessage($user, $document));
    }

    /**
     * Le contenu renvoyé a pu changer (bouton Retour, réponse perdue) : on dit ce qui a été enregistré la première fois.
     * Payer, être remboursé ou corriger un compte donne déjà le droit de voir ces montants ; le reste se vérifie ici.
     */
    private function replayMessage(User $user, SupplierPayment|SupplierLedgerEntry|Purchase|SupplierReturn|SupplierReturnLine $document): string
    {
        [$what, $at] = match (true) {
            $document instanceof SupplierPayment => [
                ($document->kind === SupplierPaymentKind::RemboursementAvoir ? 'remboursement' : 'paiement').' de '.fcfa($document->amount).' enregistré',
                $document->created_at,
            ],
            $document instanceof SupplierLedgerEntry => ['correction de '.($document->amount > 0 ? '+' : '').fcfa($document->amount).' enregistrée', $document->created_at],
            $document instanceof Purchase => ["facture « {$document->displayNumber()} » enregistrée", $document->created_at],
            $document instanceof SupplierReturn => ["retour {$document->number} envoyé", $document->sent_at],
            $document instanceof SupplierReturnLine => ["réponse « {$document->outcome->label()} »{$this->answerDetails($user, $document)} enregistrée", $document->resolved_at],
        };
        $when = $at->isToday() ? $at->format('\à H:i') : $at->format('\l\e d/m/Y \à H:i');

        return "Ce formulaire avait déjà servi : {$what} {$when}. Rien de nouveau n'a été enregistré.";
    }

    /** « (2 pièces, 3 000 FCFA) ». L'avoir révèle le prix d'achat : `marges.voir` ; les frais : qui voit les montants. */
    private function answerDetails(User $user, SupplierReturnLine $line): string
    {
        $details = array_filter([
            $line->isDevice() ? null : $line->quantity.' pièce'.($line->quantity > 1 ? 's' : ''),
            $line->credit_amount !== null && $user->can('marges.voir') ? fcfa($line->credit_amount) : null,
            $line->repair_fee !== null && SupplierAccess::seesAmounts($user) ? fcfa($line->repair_fee) : null,
        ]);

        return $details === [] ? '' : ' ('.implode(', ', $details).')';
    }
}
