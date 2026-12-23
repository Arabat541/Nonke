// Compte fournisseur : formulaire de paiement ou d'avoir remboursé, et correction d'une facture.
// Les aperçus reprennent les règles du serveur (App\Support\SupplierAccount), qui seul décide.
import { formatFcfa } from './sale-cart';

const toInt = (value) => Math.trunc(Number(value)) || 0;

export const supplierMoneyForm = (config) => ({
    ...config,
    sending: false,
    formatFcfa,

    init() {
        // Premier affichage seulement (null) : tout ce qui est dû, ou tout l'avoir. Après un refus, le montant reste celui
        // du serveur, même vide ; boutique et facture ne sont jamais choisies ici.
        if (this.amount === null) this.propose();
    },

    get account() { return this.accounts.find((a) => String(a.id) === String(this.shop)) ?? null; },
    get target() { return this.account?.purchases.find((p) => String(p.id) === String(this.purchase)) ?? null; },
    get max() { return this.target ? this.target.due : (this.account?.amount ?? 0); },
    propose() { this.amount = this.max || ''; },

    // Factures réglées par ce montant, dans l'ordre du serveur (date limite la plus ancienne d'abord).
    get preview() {
        let left = toInt(this.amount);
        return (this.target ? [this.target] : this.account?.purchases ?? []).map((p) => {
            const paid = Math.max(0, Math.min(left, p.due));
            left -= paid;
            return { ...p, paid, left: p.due - paid };
        }).filter((p) => p.paid > 0);
    },
});

export const supplierCorrectionForm = (config) => ({
    ...config,
    sending: false,
    formatFcfa,

    get tooLow() { return toInt(this.amount) < 0 && this.value + toInt(this.amount) < 0; },
    // Dette et avoir n'existent jamais ensemble : l'excédent règle d'abord les autres factures, le reste devient un avoir.
    get after() {
        const due = this.due + toInt(this.amount);
        const credit = this.credit + Math.max(0, -due);
        const used = Math.min(credit, Math.max(0, due));
        const others = due > 0 ? 0 : Math.min(credit, this.othersDue);
        return { due: Math.max(0, due) - used, credit: credit - used - others, others };
    },
});
