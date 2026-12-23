// Crédit : préparation en quatre étapes, conditions (partagées avec « Modifier le crédit »), signature et paiement.
// La préparation est gardée dans le navigateur (par boutique) jusqu'au succès ; la fiche du crédit efface le brouillon.
import { collectForm, customerBlock, formatFcfa, newKey, paymentBlock, toInt, withBlocks } from './sale-cart';
import { shrinkInput, shrinkPhoto } from './photo';

const emptyTerms = () => ({
    discount: '0', warranty: '0', deposit: '', rhythm: 'mensuel', amount: '', reference_name: '', reference_phone: '', reference_link: '',
});
const emptyIdentity = () => ({ type: 'cni', number: '', issued_on: '', expires_on: '' });

// Remise, acompte et échéancier : mêmes calculs que CreditSchedule, sur les dates données par le serveur.
const termsBlock = () => ({
    // Acompte et montant suivent leur minimum tant que le vendeur ne les a pas changés.
    depositEdited: false,
    amountEdited: false,

    get discountValue() { return Math.min(Math.max(toInt(this.terms.discount), 0), this.subtotal); },
    get total() { return this.subtotal - this.discountValue; },
    get cap() { return Math.floor(this.subtotal * this.capPct / 100); },
    get needsValidation() { return this.discountValue > this.cap && !this.canValidate; },
    get minDeposit() { return Math.ceil(this.total * this.minPct / 100); },
    get depositValue() { return Math.max(toInt(this.terms.deposit), 0); },
    get balance() { return Math.max(this.total - this.depositValue, 0); },
    get possible() { return this.dates[this.terms.rhythm] ?? []; },
    get minimum() { return this.possible.length ? Math.ceil(this.balance / this.possible.length) : 0; },
    get amountValue() { return Math.max(toInt(this.terms.amount), 0); },
    get count() { return this.amountValue > 0 ? Math.ceil(this.balance / this.amountValue) : 0; },
    get lastAmount() { return this.balance - (this.count - 1) * this.amountValue; },
    get termsError() {
        if (this.total <= 0) return 'Le total est à 0 : rien à payer à crédit.';
        if (this.depositValue < this.minDeposit) return `L'acompte doit être au moins de ${formatFcfa(this.minDeposit)}.`;
        if (this.depositValue >= this.total) return "L'acompte couvre tout le prix : faites une vente au comptant.";
        if (!this.possible.length) return 'Aucune échéance possible à ce rythme.';
        if (this.amountValue < this.minimum) return `Le montant par ${this.units[this.terms.rhythm]} doit être au moins de ${formatFcfa(this.minimum)}.`;
        if (this.amountValue > this.balance) return `Le montant par échéance dépasse le reste à payer (${formatFcfa(this.balance)}).`;
        return '';
    },
    get schedule() {
        if (this.termsError) return '';
        const last = this.lastAmount === this.amountValue ? '' : `, la dernière de ${formatFcfa(this.lastAmount)}`;
        return this.count === 1
            ? `1 échéance de ${formatFcfa(this.balance)}, le ${this.possible[0]}`
            : `${this.count} échéances de ${formatFcfa(this.amountValue)}${last}, du ${this.possible[0]} au ${this.possible[this.count - 1]}`;
    },
    get referenceError() {
        if (!this.terms.reference_name.trim()) return 'Indiquez le nom de la personne de référence.';
        if (this.terms.reference_phone.replace(/\D/g, '').replace(/^225(?=\d{10}$)/, '').length !== 10) return 'Le numéro de la personne de référence doit compter 10 chiffres.';
        return this.terms.reference_link.trim() ? '' : 'Indiquez son lien avec le client.';
    },

    proposeTerms() {
        if (!this.depositEdited) this.terms.deposit = this.total > 0 ? String(this.minDeposit) : '';
        if (!this.amountEdited) this.terms.amount = this.minimum > 0 ? String(this.minimum) : '';
    },
    watchTerms() {
        this.$watch('minDeposit', () => this.proposeTerms());
        this.$watch('minimum', () => this.proposeTerms());
        this.proposeTerms();
    },
    err(key) { return this.errors[key]?.[0] ?? null; },
    formatFcfa,
});

// Fiche « Modifier le crédit ».
export const creditTermsForm = (config) => withBlocks({
    ...config,
    sending: false,
    init() {
        this.depositEdited = true;
        this.amountEdited = true;
        this.watchTerms();
    },
    // Autre rythme : on repart de son minimum.
    pickRhythm(rhythm) { this.terms.rhythm = rhythm; this.amountEdited = false; this.proposeTerms(); },
}, termsBlock());

// Signature : photos du contrat et acompte.
export const creditSignForm = (config) => withBlocks({
    photoCount: 0,
    shrinking: false,
    async onPhotos(event) {
        this.shrinking = true;
        this.photoCount = await shrinkInput(event.target);
        this.shrinking = false;
    },
}, collectForm(config));

// Paiement d'échéance : le montant se saisit, les parts le suivent.
export const creditPaymentForm = (config) => withBlocks({
    ...config,
    sending: false,
    get total() { return Math.max(toInt(this.amount), 0); },
    init() {
        this.payments = (this.oldPayments ?? []).map((part) => ({ method: part.method ?? 'especes', network: part.network ?? '', reference: part.reference ?? '', amount: part.amount ?? '' }));
        this.$watch('total', () => this.syncPayments());
        this.syncPayments();
    },
    err(key) { return this.errors[key]?.[0] ?? null; },
    formatFcfa,
}, paymentBlock());

// Étape où se corrige une erreur du serveur.
const stepOf = (key) => {
    if (key === 'imei' || key.startsWith('accessories')) return 1;
    if (key === 'customer_id' || key === 'address' || key.startsWith('reference')) return 2;
    return 3;
};

export default (config) => withBlocks({
    ...config,
    step: 1,
    stepError: '',
    phone: null,
    accessories: [],
    terms: emptyTerms(),
    address: '',
    approveLate: false,
    // Adresse, pièce et retards du client choisi, lus au serveur (jamais gardés dans le brouillon).
    status: null,
    statusError: '',
    identity: emptyIdentity(),
    identityPhoto: null,
    identityErrors: {},
    identityOpen: false,
    identityBusy: false,
    query: '',
    results: [],
    searchNote: '',
    searchTimer: null,
    restored: false,
    sending: false,

    get storageKey() { return `nonke.credit.${this.shopId}`; },
    get subtotal() { return (this.phone?.price ?? 0) + this.accessories.reduce((sum, a) => sum + a.price * Math.max(toInt(a.quantity), 0), 0); },
    get late() { return Boolean(this.status?.late.here || this.status?.late.elsewhere); },

    init() {
        try {
            const draft = JSON.parse(localStorage.getItem(this.storageKey) || 'null');
            if (draft && (draft.phone || draft.customer || draft.accessories?.length)) {
                this.phone = draft.phone ?? null;
                this.accessories = draft.accessories ?? [];
                this.customer = draft.customer ?? null;
                this.terms = { ...emptyTerms(), ...draft.terms };
                this.address = draft.address ?? '';
                this.depositEdited = draft.depositEdited ?? false;
                this.amountEdited = draft.amountEdited ?? false;
                this.step = draft.step ?? 1;
                if (draft.idempotencyKey) this.idempotencyKey = draft.idempotencyKey;
                this.restored = true;
            }
        } catch (e) { /* brouillon illisible */ }

        const wrong = Object.keys(this.errors).filter((key) => key !== 'shop' && key !== 'idempotency_key').map(stepOf);
        if (wrong.length) this.step = Math.min(...wrong);

        this.watchTerms();
        for (const key of ['step', 'phone', 'accessories', 'customer', 'terms', 'address', 'depositEdited', 'amountEdited']) {
            this.$watch(key, () => this.saveDraft(), { deep: true });
        }
        this.$watch('customer', () => this.loadStatus());
        if (this.customer) this.loadStatus();
        if (this.phone) this.refreshPhone();
    },

    saveDraft() {
        try {
            localStorage.setItem(this.storageKey, JSON.stringify({
                step: this.step, phone: this.phone, accessories: this.accessories, customer: this.customer, terms: this.terms, address: this.address,
                depositEdited: this.depositEdited, amountEdited: this.amountEdited, idempotencyKey: this.idempotencyKey,
            }));
        } catch (e) { /* stockage plein ou désactivé */ }
    },

    clearDraft() {
        this.phone = null;
        this.accessories = [];
        this.customer = null;
        this.terms = emptyTerms();
        this.address = '';
        this.depositEdited = false;
        this.amountEdited = false;
        this.errors = {};
        this.stepError = '';
        this.step = 1;
        this.idempotencyKey = newKey();
        this.restored = false;
        this.$nextTick(() => localStorage.removeItem(this.storageKey));
    },

    pickRhythm(rhythm) { this.terms.rhythm = rhythm; this.amountEdited = false; this.proposeTerms(); },

    // Ce qui manque pour quitter une étape ; vide si elle est complète. Le serveur refait tous les contrôles.
    missing(step) {
        if (step === 1 && !this.phone) return this.accessories.length ? 'Ajoutez un téléphone : des accessoires seuls ne se vendent pas à crédit.' : 'Choisissez le téléphone vendu à crédit.';
        if (step === 2) {
            if (!this.customer) return 'Choisissez le client : il est obligatoire pour un crédit.';
            if (this.status) {
                if (!this.status.address && !this.address.trim()) return "Indiquez l'adresse du client.";
                if (!this.status.identity) return "Ajoutez la pièce d'identité du client, avec sa photo.";
            }
            return this.referenceError;
        }
        if (step === 3) return this.termsError;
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

    // Articles vendables de la boutique : un téléphone, et des accessoires si le client en veut.
    async lookup(q) {
        const response = await fetch(`${this.lookupUrl}?${new URLSearchParams({ q })}`, { headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error('recherche');
        return response.json();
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
            if (/^\d{15}$/.test(q.replace(/\s/g, '')) && results.length === 1) { this.pick(results[0]); return; }
            this.results = results;
            this.searchNote = results.length ? '' : 'Aucun article vendable ne correspond.';
        } catch (e) {
            this.searchNote = 'Recherche impossible pour le moment.';
        }
    },

    pick(result) {
        if (result.type === 'device') {
            this.phone = { imei: result.imei, label: result.label, price: result.sale_price };
        } else {
            const line = this.accessories.find((a) => a.id === result.id);
            if (line) line.quantity = Math.min(toInt(line.quantity) + 1, line.max);
            else this.accessories.push({ id: result.id, label: result.label, price: result.sale_price, quantity: 1, max: result.quantity });
        }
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

    async loadStatus() {
        this.status = null;
        this.statusError = '';
        this.identityOpen = false;
        const id = this.customer?.id;
        if (!id) return;
        try {
            const response = await fetch(this.customerStatusUrl.replace('/clients/0/', `/clients/${id}/`), { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('client');
            const status = await response.json();
            if (this.customer?.id === id) this.status = status;
        } catch (e) {
            this.statusError = 'La fiche du client ne se charge pas. Vérifiez la connexion, puis choisissez-le de nouveau.';
        }
    },

    async onIdentityPhoto(event) {
        const [file] = event.target.files;
        this.identityPhoto = file ? await shrinkPhoto(file) : null;
    },

    // Pièce envoyée à part, tout de suite : une photo ne tient pas dans le brouillon.
    async saveIdentity() {
        this.identityErrors = {};
        this.identityBusy = true;
        const body = new FormData();
        Object.entries(this.identity).forEach(([key, value]) => body.append(key, value));
        if (this.identityPhoto) body.append('photo', this.identityPhoto);
        try {
            const response = await fetch(this.identityStoreUrl.replace('/clients/0/', `/clients/${this.customer.id}/`), {
                method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': this.csrf, 'X-Requested-With': 'XMLHttpRequest' }, body,
            });
            const data = await response.json();
            if (response.status !== 201) {
                this.identityErrors = data.errors ?? { photo: ['Enregistrement impossible pour le moment.'] };
                return;
            }
            this.status.identity = data;
            this.identity = emptyIdentity();
            this.identityPhoto = null;
            this.identityOpen = false;
            this.stepError = '';
        } catch (e) {
            this.identityErrors = { photo: ['Connexion impossible. Réessayez.'] };
        } finally {
            this.identityBusy = false;
        }
    },
}, termsBlock(), customerBlock());
