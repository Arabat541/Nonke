<?php

namespace App\Support;

use App\Models\CreditPlan;
use App\Models\Installment;

/** Messages WhatsApp préremplis d'un crédit. Le vendeur les relit et les envoie lui-même. */
class CreditMessages
{
    /** Numéros ivoiriens à 10 chiffres. */
    public static function link(string $phone, string $text): string
    {
        return 'https://wa.me/225'.$phone.'?text='.rawurlencode($text);
    }

    /** Rappel d'un retard, ou de la prochaine échéance si rien n'est en retard. */
    public static function reminder(CreditPlan $plan): string
    {
        $shop = $plan->shop->displayName();
        $start = "Bonjour {$plan->customer->name},\n";

        if (! $plan->isLate()) {
            $next = $plan->nextInstallment();

            return $start."{$shop} vous rappelle votre échéance de ".self::money($next->remaining())." pour le {$next->due_on->format('d/m/Y')} (contrat {$plan->number}).\nMerci.";
        }

        return $start."{$shop} vous rappelle votre contrat {$plan->number}. À ce jour, il reste à payer :\n".self::overdueLines($plan)
            ."\nTotal dû au ".today()->format('d/m/Y').' : '.self::money($plan->overdueAmount()).".\nMerci de passer à la boutique ou de nous appeler.";
    }

    /** À la personne de référence : aucun montant, aucune mention d'argent dû. */
    public static function reference(CreditPlan $plan): string
    {
        return "Bonjour {$plan->reference_name},\n{$plan->customer->name} nous a donné votre numéro comme contact. "
            ."Pouvez-vous lui demander de rappeler {$plan->shop->displayName()} ?\nMerci.";
    }

    public static function notice(CreditPlan $plan): string
    {
        $end = $plan->noticeEndsOn() ?? today()->addDays((int) $plan->notice_days);

        return "MISE EN DEMEURE\n{$plan->customer->name},\nMalgré nos rappels, les échéances suivantes de votre contrat {$plan->number} ne sont pas payées :\n"
            .self::overdueLines($plan)."\nVous devez payer ".self::money($plan->overdueAmount())." au plus tard le {$end->format('d/m/Y')}. "
            ."Passé cette date, la boutique pourra exiger le paiement de tout le solde restant dû et saisir le juge compétent, comme prévu au contrat.\n{$plan->shop->displayName()}";
    }

    private static function overdueLines(CreditPlan $plan): string
    {
        return $plan->overdue()->map(function (Installment $i) use ($plan) {
            $penalty = $plan->penaltyOf($i);

            return "- échéance du {$i->due_on->format('d/m/Y')} : ".self::money($i->remaining()).($penalty > 0 ? ' + pénalité '.self::money($penalty) : '');
        })->implode("\n");
    }

    /** Espaces ordinaires : certains téléphones affichent mal l'espace insécable. */
    private static function money(int $amount): string
    {
        return str_replace("\u{00A0}", ' ', fcfa($amount));
    }
}
