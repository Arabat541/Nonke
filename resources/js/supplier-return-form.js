// Retours fournisseur : formulaire d'envoi (IMEI vérifiés auprès du serveur, accessoires par facture, brouillon gardé dans
// le navigateur avec son jeton d'idempotence) et formulaire de réponse d'une ligne.
import { luhnOk } from './purchase-form';
import { formatFcfa } from './sale-cart';

const newKey = () => (window.crypto?.randomUUID ? window.crypto.randomUUID()
    : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => { const r = Math.random() * 16 | 0; return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16); }));
const list = (value) => (Array.isArray(value) ? value : []);

export default (config) => ({
    ...config,
    header: { ...config.defaults, reason: '' },
    devices: [],
    accessories: [],
    entry: config.imei,
    entryError: '',
    checking: false,
    options: [],
    optionsLoading: false,
    optionsFailed: false,
    optionsRequest: 0,
    picked: '',
    pickedError: '',
    restored: false,
    sending: false,

    get storageKey() { return `nonke.retour.${this.userId}`; },
    get count() { return this.devices.length + this.accessories.length; },

    init() {
        const old = this.old;
        if (old) {
            // L'erreur est posée sur sa ligne : elle la suit si une autre est retirée.
            this.header = { shop_id: String(old.shop_id ?? ''), supplier_id: String(old.supplier_id ?? ''), reason: old.reason ?? '' };
            this.devices = list(old.imeis).map((imei, i) => ({ imei, model: null, warranty: null, warning: false, error: this.err(`imeis.${i}`) }));
            this.accessories = list(old.accessories).map((a, i) => ({
                purchase_id: a.purchase_id, product_id: a.product_id, label: a.label ?? 'Accessoire', quantity: a.quantity ?? '', warning: null,
                error: this.err(`accessories.${i}.quantity`) ?? this.err(`accessories.${i}.purchase_id`) ?? this.err(`accessories.${i}.product_id`),
            }));
        } else {
            try {
                const draft = JSON.parse(localStorage.getItem(this.storageKey) || 'null');
                if (draft && (draft.devices?.length || draft.accessories?.length)) {
                    this.header = { ...this.header, ...draft.header };
                    this.devices = draft.devices.map((line) => ({ ...line, error: null }));
                    this.accessories = draft.accessories.map((line) => ({ ...line, error: null }));
                    if (draft.idempotencyKey) this.idempotencyKey = draft.idempotencyKey;
                    this.restored = true;
                }
            } catch (e) { /* brouillon illisible */ }
        }
        if (!this.choosesShop) this.header.shop_id = this.defaults.shop_id;

        ['header', 'devices', 'accessories'].forEach((key) => this.$watch(key, () => this.saveDraft(), { deep: true }));
        this.$watch('header.shop_id', () => this.loadOptions());
        this.$watch('header.supplier_id', () => this.loadOptions());
        this.loadOptions();
        // Venu de la fiche d'un appareil : son IMEI est ajouté comme s'il était tapé.
        if (!old && this.entry && !this.devices.some((line) => line.imei === this.entry)) this.addDevice();
        else this.entry = '';
    },

    saveDraft() {
        try {
            localStorage.setItem(this.storageKey, JSON.stringify({ header: this.header, devices: this.devices, accessories: this.accessories, idempotencyKey: this.idempotencyKey }));
        } catch (e) { /* stockage plein ou désactivé */ }
    },

    clearDraft() {
        this.header = { ...this.defaults, reason: '' };
        this.devices = [];
        this.accessories = [];
        this.entryError = '';
        this.idempotencyKey = newKey();
        this.restored = false;
        this.$nextTick(() => localStorage.removeItem(this.storageKey));
    },

    err(key) { return this.errors[key]?.[0] ?? null; },

    async addDevice() {
        if (this.checking) return;
        const imei = this.entry.replace(/\D/g, '');
        this.entryError = '';
        if (this.choosesShop && !this.header.shop_id) { this.entryError = "Choisissez d'abord la boutique."; return; }
        if (imei.length !== 15) { this.entryError = `${imei.length} chiffre${imei.length > 1 ? 's' : ''} sur 15.`; return; }
        if (this.devices.some((line) => line.imei === imei)) { this.entryError = 'Cet IMEI est déjà dans la liste.'; return; }

        this.checking = true;
        try {
            const params = new URLSearchParams({ imei, shop_id: this.header.shop_id, supplier_id: this.header.supplier_id });
            const response = await fetch(`${this.urls.lookup}?${params}`, { headers: { Accept: 'application/json' } });
            const data = await response.json();
            if (!response.ok) { this.entryError = data.message; return; }
            this.header.supplier_id = String(data.supplier_id);
            this.devices.push({ imei, model: data.model, warranty: data.warranty, warning: data.warranty_warning, error: null });
            this.entry = '';
        } catch (e) {
            // Hors ligne : on garde l'IMEI, le serveur le vérifiera à l'envoi.
            this.devices.push({ imei, model: null, warranty: null, warning: false, error: null });
            this.entry = '';
        } finally {
            this.checking = false;
        }
    },

    // Accessoires encore à renvoyer pour cette boutique et ce fournisseur. Une réponse dépassée par un autre choix est ignorée.
    async loadOptions() {
        const request = ++this.optionsRequest;
        this.options = [];
        this.picked = '';
        this.pickedError = '';
        this.optionsFailed = false;
        this.optionsLoading = false;
        if (!this.header.shop_id || !this.header.supplier_id) return;

        this.optionsLoading = true;
        try {
            const params = new URLSearchParams({ shop_id: this.header.shop_id, supplier_id: this.header.supplier_id });
            const response = await fetch(`${this.urls.accessories}?${params}`, { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('refus');
            const options = await response.json();
            if (request === this.optionsRequest) this.options = options;
        } catch (e) {
            if (request === this.optionsRequest) this.optionsFailed = true;
        } finally {
            if (request === this.optionsRequest) this.optionsLoading = false;
        }
    },

    optionKey(option) { return `${option.purchase_id}-${option.product_id}`; },
    available(line) { return this.options.find((option) => this.optionKey(option) === this.optionKey(line))?.available ?? null; },

    addAccessory() {
        const option = this.options.find((o) => this.optionKey(o) === this.picked);
        this.pickedError = '';
        if (!option) return;
        if (this.accessories.some((line) => this.optionKey(line) === this.picked)) { this.pickedError = 'Cet accessoire est déjà dans la liste pour cette facture.'; return; }
        this.accessories.push({ purchase_id: option.purchase_id, product_id: option.product_id, label: option.label, quantity: '1', warning: option.warranty_warning, error: null });
        this.picked = '';
    },
});

/** Réponse du fournisseur sur une ligne. `unit_cost` est null pour qui ne voit pas les prix d'achat. */
export const supplierReturnAnswer = (config) => ({
    ...config,
    sending: false,

    get fullCredit() {
        const quantity = Math.trunc(Number(this.quantity)) || 0;
        return this.unit_cost === null || quantity < 1 ? '' : ` (${formatFcfa(this.unit_cost * quantity)})`;
    },
    get imeiHint() {
        const digits = String(this.imei).replace(/\D/g, '');
        if (!digits) return '';
        if (digits.length !== 15) return `${digits.length} chiffre${digits.length > 1 ? 's' : ''} sur 15.`;
        return luhnOk(digits) ? '' : 'Clé de contrôle incorrecte : vérifiez cet IMEI. Vous pouvez quand même enregistrer.';
    },
});
