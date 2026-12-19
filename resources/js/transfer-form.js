// Formulaire « Nouveau transfert » : IMEI tapés un par un (vérifiés auprès du serveur), accessoires de la
// boutique avec quantité, brouillon gardé dans le navigateur avec son jeton d'idempotence.

const newKey = () => (window.crypto?.randomUUID ? window.crypto.randomUUID()
    : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => { const r = Math.random() * 16 | 0; return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16); }));

const emptyAccessory = () => ({ product_id: '', quantity: '1' });

export default (config) => ({
    ...config,
    header: { from_shop_id: '', to_shop_id: '', note: '' },
    imeis: [],
    accessories: [],
    entry: '',
    entryError: '',
    checking: false,
    restored: false,
    sending: false,

    get storageKey() { return `nonke.transfert.${this.userId}`; },

    init() {
        const old = this.old;
        if (old && (old.imeis?.length || old.accessories?.length)) {
            this.header = { from_shop_id: old.from_shop_id ?? '', to_shop_id: old.to_shop_id ?? '', note: old.note ?? '' };
            this.imeis = (old.imeis ?? []).filter(Boolean).map((imei) => ({ imei, model: null, sale_price: null }));
            this.accessories = (old.accessories ?? []).map((a) => ({ ...emptyAccessory(), ...a }));
        } else {
            try {
                const draft = JSON.parse(localStorage.getItem(this.storageKey) || 'null');
                if (draft && (draft.imeis?.length || draft.accessories?.length)) {
                    this.header = { ...this.header, ...draft.header };
                    this.imeis = draft.imeis;
                    this.accessories = draft.accessories;
                    if (draft.idempotencyKey) this.idempotencyKey = draft.idempotencyKey;
                    this.restored = true;
                }
            } catch (e) { /* brouillon illisible */ }
        }

        this.$watch('header', () => this.saveDraft(), { deep: true });
        this.$watch('imeis', () => this.saveDraft(), { deep: true });
        this.$watch('accessories', () => this.saveDraft(), { deep: true });
    },

    saveDraft() {
        try {
            localStorage.setItem(this.storageKey, JSON.stringify({ header: this.header, imeis: this.imeis, accessories: this.accessories, idempotencyKey: this.idempotencyKey }));
        } catch (e) { /* stockage plein ou désactivé */ }
    },

    clearDraft() {
        localStorage.removeItem(this.storageKey);
        this.header = { from_shop_id: '', to_shop_id: '', note: '' };
        this.imeis = [];
        this.accessories = [];
        this.idempotencyKey = newKey();
        this.restored = false;
    },

    err(key) { return this.errors[key]?.[0] ?? null; },

    async addImei() {
        if (this.checking) return;
        const imei = this.entry.replace(/\D/g, '');
        this.entryError = '';
        if (imei.length !== 15) { this.entryError = `${imei.length} chiffre${imei.length > 1 ? 's' : ''} sur 15.`; return; }
        if (this.imeis.some((line) => line.imei === imei)) { this.entryError = 'Cet IMEI est déjà dans la liste.'; return; }

        this.checking = true;
        try {
            const params = new URLSearchParams({ imei, from: this.header.from_shop_id || '' });
            const response = await fetch(`${this.lookupUrl}?${params}`, { headers: { Accept: 'application/json' } });
            const data = await response.json();
            if (!response.ok) { this.entryError = data.message; return; }
            this.imeis.push({ imei, model: data.model, sale_price: data.sale_price });
            this.entry = '';
        } catch (e) {
            // Hors ligne : on garde l'IMEI, le serveur le vérifiera à l'envoi.
            this.imeis.push({ imei, model: null, sale_price: null });
            this.entry = '';
        } finally {
            this.checking = false;
            this.$nextTick(() => this.$refs.entry?.focus());
        }
    },

    removeImei(i) { this.imeis.splice(i, 1); },
    addAccessory() { this.accessories.push(emptyAccessory()); },
    removeAccessory(i) { this.accessories.splice(i, 1); },
    available(line) { return this.products.find((p) => String(p.id) === String(line.product_id))?.available ?? null; },
    formatFcfa(value) { return value === null ? 'Sans prix' : `${Number(value).toLocaleString('fr-FR').replace(/\u202f/g, ' ')} FCFA`; },
});
