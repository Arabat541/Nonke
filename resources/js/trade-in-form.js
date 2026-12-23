// Écran « Nouveau troc » en quatre étapes : téléphone voulu et client, reprise et état, prix, paiement.
// Tout est gardé dans le navigateur (par boutique) jusqu'au succès ; la fiche de la vente efface le brouillon.
import { customerBlock, formatFcfa, newKey, paymentBlock, toInt, withBlocks } from './sale-cart';
import { luhnOk } from './purchase-form';

const emptyTrade = () => ({ phone_model_id: '', imei: '', storage: '', color: '', answers: {}, declared: false, starting_value: '', final_price: '', edited: false });
const emptyQuick = () => ({ open: false, brand: '', name: '', category: 'telephone', confirm: false, similar: false, error: '', busy: false });

// Étape où se corrige une erreur du serveur.
const stepOf = (key) => {
    if (key === 'imei' || key === 'customer_id') return 1;
    if (/^trade\.(starting_value|suggested_price|final_price)$/.test(key)) return 3;
    return key.startsWith('trade') ? 2 : 4;
};

export default (config) => withBlocks({
    ...config,
    step: 1,
    stepError: '',
    phone: null,
    trade: emptyTrade(),
    warranty: '0',
    query: '',
    results: [],
    searchNote: '',
    searchTimer: null,
    quick: emptyQuick(),
    restored: false,
    sending: false,

    get storageKey() { return `nonke.troc.${this.shopId}`; },
    get defects() {
        return Object.entries(this.points)
            .filter(([point]) => ['leger', 'grave'].includes(this.trade.answers[point]))
            .map(([point, { label, answers }]) => ({ point, label: `${label} · ${answers[this.trade.answers[point]].toLowerCase()}`, amount: this.amounts[point][this.trade.answers[point]] }));
    },
    get noAmounts() { return Object.values(this.amounts).every((a) => a.leger === 0 && a.grave === 0); },
    get startingValue() { return Math.max(toInt(this.trade.starting_value), 0); },
    get suggested() { return Math.max(0, this.startingValue - this.defects.reduce((sum, d) => sum + d.amount, 0)); },
    get finalPrice() { return Math.max(toInt(this.trade.final_price), 0); },
    get limit() { return this.suggested + Math.floor(this.suggested * this.capPct / 100); },
    get needsValidation() { return this.finalPrice > this.limit && !this.canValidate; },
    get price() { return this.phone?.price ?? 0; },
    // Ce que le client paie ; négatif : troc refusé.
    get difference() { return this.price - this.finalPrice; },
    get total() { return Math.max(this.difference, 0); },
    get blocker() {
        const point = Object.keys(this.blocking).find((p) => this.trade.answers[p] === 'non');
        return point ? this.blocking[point] : null;
    },
    get imeiDigits() { return this.trade.imei.replace(/\D/g, ''); },
    get imeiHint() {
        if (this.imeiDigits.length !== 15) return null;
        if (this.imeiDigits === this.phone?.imei) return "C'est l'IMEI du téléphone voulu : saisissez celui de l'ancien.";
        return luhnOk(this.imeiDigits) ? null : "Clé de contrôle incorrecte : vérifiez l'IMEI (l'enregistrement reste possible).";
    },

    init() {
        try {
            const draft = JSON.parse(localStorage.getItem(this.storageKey) || 'null');
            if (draft && (draft.phone || draft.customer || draft.trade?.imei)) {
                this.phone = draft.phone ?? null;
                this.customer = draft.customer ?? null;
                this.trade = { ...emptyTrade(), ...draft.trade };
                this.warranty = draft.warranty ?? '0';
                this.payments = draft.payments ?? [];
                this.step = draft.step ?? 1;
                if (draft.idempotencyKey) this.idempotencyKey = draft.idempotencyKey;
                this.restored = true;
            }
        } catch (e) { /* brouillon illisible */ }

        const wrong = Object.keys(this.errors).filter((key) => key !== 'shop' && key !== 'idempotency_key').map(stepOf);
        if (wrong.length) this.step = Math.min(...wrong);

        this.$watch('suggested', () => this.proposePrice());
        this.proposePrice();
        for (const key of ['step', 'phone', 'customer', 'trade', 'warranty', 'payments']) {
            this.$watch(key, () => this.saveDraft(), { deep: true });
        }
        this.$watch('total', () => this.syncPayments());
        this.syncPayments();
        if (this.phone) this.refreshPhone();
    },

    saveDraft() {
        try {
            localStorage.setItem(this.storageKey, JSON.stringify({
                step: this.step, phone: this.phone, customer: this.customer, trade: this.trade, warranty: this.warranty,
                payments: this.payments, idempotencyKey: this.idempotencyKey,
            }));
        } catch (e) { /* stockage plein ou désactivé */ }
    },

    clearDraft() {
        this.phone = null;
        this.customer = null;
        this.trade = emptyTrade();
        this.warranty = '0';
        this.payments = [];
        this.errors = {};
        this.stepError = '';
        this.step = 1;
        this.idempotencyKey = newKey();
        this.restored = false;
        this.$nextTick(() => localStorage.removeItem(this.storageKey));
    },

    err(key) { return this.errors[key]?.[0] ?? null; },
    partError(i, field) { return this.err(`payments.${i}.${field}`); },

    // Le prix final suit le prix suggéré tant que le vendeur ne l'a pas changé.
    proposePrice() {
        if (!this.trade.edited) this.trade.final_price = this.startingValue > 0 ? String(this.suggested) : '';
    },

    // Ce qui manque pour quitter une étape ; vide si elle est complète. Le serveur refait tous les contrôles.
    missing(step) {
        if (step === 1) {
            if (!this.phone) return 'Choisissez le téléphone voulu par le client.';
            if (!this.customer) return 'Choisissez le client : il est obligatoire pour un troc.';
        }
        if (step === 2) {
            if (this.blocker) return this.blocker;
            if (!this.trade.phone_model_id) return "Choisissez le modèle de l'ancien téléphone.";
            if (this.imeiDigits.length !== 15) return "L'IMEI de l'ancien téléphone doit compter 15 chiffres.";
            if (this.imeiDigits === this.phone?.imei) return this.imeiHint;
            const left = [...Object.keys(this.points), ...Object.keys(this.blocking)].filter((p) => !this.trade.answers[p]).length;
            if (left) return left === 1 ? 'Il reste 1 point sans réponse.' : `Il reste ${left} points sans réponse.`;
            if (!this.trade.declared) return 'Cochez la déclaration du client.';
        }
        if (step === 3) {
            if (this.startingValue < 1) return "Indiquez la valeur de départ de l'ancien téléphone.";
            if (String(this.trade.final_price).trim() === '') return 'Indiquez le prix de reprise final.';
            if (this.difference < 0) return "La boutique ne rend pas d'argent : baissez le prix de reprise ou proposez un téléphone plus cher.";
            if (this.finalPrice > this.suggested && !this.canExceed) return "Vous n'avez pas le droit de dépasser le prix suggéré.";
        }
        return '';
    },

    go(step) {
        this.stepError = '';
        for (let s = 1; s < step; s += 1) {
            const missing = this.missing(s);
            if (missing) { this.step = s; this.stepError = missing; return; }
        }
        this.step = step;
        this.$nextTick(() => window.scrollTo({ top: 0 }));
    },

    submit(event) {
        if (this.step < 4) { event.preventDefault(); this.go(this.step + 1); return; }
        this.go(4);
        if (this.step < 4) { event.preventDefault(); return; }
        this.sending = true;
    },

    // Téléphone voulu : appareils vendables de la boutique seulement.
    async lookup(q) {
        const response = await fetch(`${this.lookupUrl}?${new URLSearchParams({ q })}`, { headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error('recherche');
        return (await response.json()).filter((r) => r.type === 'device');
    },

    onQuery() {
        clearTimeout(this.searchTimer);
        this.searchNote = '';
        if (this.query.trim().length < 2) { this.results = []; return; }
        this.searchTimer = setTimeout(() => this.search(), 300);
    },

    async search() {
        const q = this.query.trim();
        try {
            const results = await this.lookup(q);
            if (q !== this.query.trim()) return;
            if (/^\d{15}$/.test(q.replace(/\s/g, '')) && results.length === 1) { this.pickPhone(results[0]); return; }
            this.results = results;
            this.searchNote = results.length ? '' : 'Aucun téléphone vendable ne correspond.';
        } catch (e) {
            this.searchNote = 'Recherche impossible pour le moment.';
        }
    },

    pickPhone(result) {
        this.phone = { imei: result.imei, label: result.label, price: result.sale_price };
        this.query = '';
        this.results = [];
        this.searchNote = '';
        this.stepError = '';
    },

    // Brouillon repris : le prix a pu changer, le téléphone a pu être vendu.
    async refreshPhone() {
        try {
            const [found] = await this.lookup(this.phone.imei);
            if (found) { this.phone.price = found.sale_price; return; }
            this.phone = null;
            this.step = 1;
            this.stepError = "Le téléphone choisi n'est plus vendable : choisissez-en un autre.";
        } catch (e) { /* hors connexion : le serveur vérifiera */ }
    },

    // Modèle absent du catalogue, créé sur place.
    async saveQuick() {
        const q = this.quick;
        q.busy = true;
        q.error = '';
        try {
            const response = await fetch(this.modelStoreUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf, 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ brand: q.brand, name: q.name, category: q.category, confirm_similar: q.confirm ? 1 : 0 }),
            });
            const data = await response.json();
            if (response.status !== 201) {
                q.error = Object.values(data.errors ?? {}).flat()[0] ?? 'Enregistrement impossible.';
                q.similar = q.error.includes('proche existe déjà');
                return;
            }
            this.models.push({ id: data.id, label: data.label });
            this.models.sort((a, b) => a.label.localeCompare(b.label, 'fr'));
            this.quick = emptyQuick();
            this.$nextTick(() => { this.trade.phone_model_id = String(data.id); });
        } catch (e) {
            q.error = 'Connexion impossible. Réessayez.';
        } finally {
            q.busy = false;
        }
    },

    formatFcfa,
}, paymentBlock(), customerBlock());
