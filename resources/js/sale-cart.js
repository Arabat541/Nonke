// Écran « Nouvelle vente » : recherche d'articles, panier, client, remise et parts de paiement.
// Panier, client, remise, paiements et jeton d'idempotence sont gardés dans le navigateur (par boutique)
// jusqu'au succès de la vente (la page suivante efface le brouillon).

export const newKey = () => (window.crypto?.randomUUID ? window.crypto.randomUUID()
    : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => { const r = Math.random() * 16 | 0; return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16); }));

export const toInt = (value) => { const n = parseInt(value, 10); return Number.isFinite(n) ? n : 0; };
const emptyPart = (amount = '') => ({ method: 'especes', network: '', reference: '', amount });

// Parts de paiement partagées par l'écran de vente et l'encaissement d'une vente validée.
export const paymentBlock = () => ({
    payments: [],
    get paid() { return this.payments.reduce((sum, p) => sum + toInt(p.amount), 0); },
    get remaining() { return this.total - this.paid; },
    addPayment() { this.payments.push(emptyPart(this.remaining > 0 ? this.remaining : '')); },
    removePayment(i) { this.payments.splice(i, 1); },
    partError(i, field) { return this.errors[`payments.${i}.${field}`]?.[0] ?? null; },
    // Un seul moyen : son montant suit le total.
    syncPayments() {
        if (this.total <= 0) { this.payments = []; return; }
        if (this.payments.length === 0) this.payments.push(emptyPart(this.total));
        else if (this.payments.length === 1) this.payments[0].amount = this.total;
    },
});

// Client choisi ou créé sur place, partagé par la vente et le troc.
export const customerBlock = () => ({
    customer: null,
    customerQuery: '',
    customerResults: [],
    customerTimer: null,
    creating: false,
    newCustomer: { name: '', phone: '', address: '' },
    newCustomerErrors: {},

    // Client : recherche par nom ou numéro, création sur place.
    onCustomerQuery() {
        clearTimeout(this.customerTimer);
        if (this.customerQuery.trim().length < 2) { this.customerResults = []; return; }
        this.customerTimer = setTimeout(async () => {
            try {
                const response = await fetch(`${this.customerSearchUrl}?${new URLSearchParams({ q: this.customerQuery.trim() })}`, { headers: { Accept: 'application/json' } });
                this.customerResults = response.ok ? await response.json() : [];
            } catch (e) { this.customerResults = []; }
        }, 300);
    },

    pickCustomer(c) {
        this.customer = { id: c.id, name: c.name, phone: c.phone_formatted };
        this.customerQuery = '';
        this.customerResults = [];
        this.creating = false;
    },

    async createCustomer() {
        this.newCustomerErrors = {};
        try {
            const response = await fetch(this.customerStoreUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf, 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify(this.newCustomer),
            });
            const data = await response.json();
            if (response.status === 422) { this.newCustomerErrors = data.errors ?? {}; return; }
            if (!response.ok) { this.newCustomerErrors = { name: ['Création impossible pour le moment.'] }; return; }
            this.pickCustomer({ id: data.id, name: data.name, phone_formatted: data.phone_formatted });
            this.newCustomer = { name: '', phone: '', address: '' };
        } catch (e) {
            this.newCustomerErrors = { name: ['Création impossible hors connexion.'] };
        }
    },
});

// Ajoute des blocs à un composant en gardant leurs accesseurs (get).
export const withBlocks = (component, ...blocks) => blocks.reduce((c, block) => Object.defineProperties(c, Object.getOwnPropertyDescriptors(block)), component);

export const formatFcfa = (value) => `${Number(value).toLocaleString('fr-FR').replace(/[\u202f\u00a0]/g, ' ')} FCFA`;

// Encaissement d'une vente déjà validée (fiche vente).
export const collectForm = (config) => withBlocks({
    ...config,
    errors: config.errors ?? {},
    sending: false,
    init() {
        // Après un refus du serveur : la saisie revient, sinon l'erreur du réseau ou de la référence resterait cachée.
        const filled = (part) => Object.fromEntries(Object.entries(part).filter(([, value]) => value !== null));
        this.payments = (config.payments ?? []).map((part) => ({ ...emptyPart(), ...filled(part) }));
        this.syncPayments();
    },
    err(key) { return this.errors[key]?.[0] ?? null; },
    formatFcfa,
}, paymentBlock());

export default (config) => withBlocks({
    ...config,
    items: [],
    warranty: '0',
    discount: '0',
    query: '',
    results: [],
    searchNote: '',
    searchTimer: null,
    restored: false,
    sending: false,

    get storageKey() { return `nonke.vente.${this.shopId}`; },
    get subtotal() { return this.items.reduce((sum, i) => sum + i.price * toInt(i.quantity), 0); },
    get discountValue() { return Math.min(Math.max(toInt(this.discount), 0), this.subtotal); },
    get total() { return this.subtotal - this.discountValue; },
    get cap() { return Math.floor(this.subtotal * this.capPct / 100); },
    get percent() { return this.subtotal ? Math.round(this.discountValue * 1000 / this.subtotal) / 10 : 0; },
    get needsValidation() { return this.discountValue > this.cap && !this.canValidate; },
    get devices() { return this.items.filter((i) => i.type === 'device'); },
    get accessories() { return this.items.filter((i) => i.type === 'product'); },

    init() {
        try {
            const draft = JSON.parse(localStorage.getItem(this.storageKey) || 'null');
            if (draft && draft.items?.length) {
                this.items = draft.items;
                this.customer = draft.customer ?? null;
                this.warranty = draft.warranty ?? '0';
                this.discount = draft.discount ?? '0';
                this.payments = draft.payments ?? [];
                if (draft.idempotencyKey) this.idempotencyKey = draft.idempotencyKey;
                this.restored = true;
            }
        } catch (e) { /* brouillon illisible */ }

        for (const key of ['items', 'customer', 'warranty', 'discount', 'payments']) {
            this.$watch(key, () => this.saveDraft(), { deep: true });
        }
        this.$watch('total', () => this.syncPayments());
        this.syncPayments();
    },

    saveDraft() {
        try {
            localStorage.setItem(this.storageKey, JSON.stringify({
                items: this.items, customer: this.customer, warranty: this.warranty, discount: this.discount,
                payments: this.payments, idempotencyKey: this.idempotencyKey,
            }));
        } catch (e) { /* stockage plein ou désactivé */ }
    },

    clearDraft() {
        localStorage.removeItem(this.storageKey);
        this.items = [];
        this.customer = null;
        this.warranty = '0';
        this.discount = '0';
        this.payments = [];
        this.idempotencyKey = newKey();
        this.restored = false;
    },

    err(key) { return this.errors[key]?.[0] ?? null; },
    deviceIndex(item) { return this.devices.findIndex((d) => d.key === item.key); },
    accessoryIndex(item) { return this.accessories.findIndex((d) => d.key === item.key); },
    lineError(item) {
        return item.type === 'device'
            ? this.err(`imeis.${this.deviceIndex(item)}`)
            : (this.err(`accessories.${this.accessoryIndex(item)}.product_id`) ?? this.err(`accessories.${this.accessoryIndex(item)}.quantity`));
    },

    // Recherche d'articles (attente de 300 ms après la frappe).
    onQuery() {
        clearTimeout(this.searchTimer);
        this.searchNote = '';
        if (this.query.trim().length < 2) { this.results = []; return; }
        this.searchTimer = setTimeout(() => this.search(), 300);
    },

    async search() {
        const q = this.query.trim();
        try {
            const response = await fetch(`${this.lookupUrl}?${new URLSearchParams({ q })}`, { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('recherche');
            const results = await response.json();
            if (q !== this.query.trim()) return;
            if (/^\d{15}$/.test(q.replace(/\s/g, '')) && results.length === 1) {
                this.add(results[0]);
                return;
            }
            this.results = results;
            this.searchNote = results.length ? '' : 'Aucun article vendable ne correspond.';
        } catch (e) {
            this.searchNote = 'Recherche impossible pour le moment.';
        }
    },

    add(result) {
        const key = `${result.type}-${result.id}`;
        const existing = this.items.find((i) => i.key === key);
        if (existing) {
            if (result.type === 'product') existing.quantity = Math.min(toInt(existing.quantity) + 1, existing.max);
        } else {
            this.items.push({
                key, type: result.type, id: result.id, label: result.label, imei: result.imei,
                price: result.sale_price, quantity: 1, max: result.type === 'product' ? result.quantity : 1,
            });
        }
        this.query = '';
        this.results = [];
        this.searchNote = '';
        this.$nextTick(() => this.$refs.query?.focus());
    },

    remove(item) { this.items = this.items.filter((i) => i.key !== item.key); },

    formatFcfa,
}, paymentBlock(), customerBlock());
