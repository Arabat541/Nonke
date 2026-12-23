// Formulaire « Nouvelle facture » : lignes téléphones et accessoires, brouillon gardé dans le navigateur,
// avertissement IMEI (clé de Luhn), prix proposé, date limite et garantie proposées selon le fournisseur,
// création rapide d'un modèle, d'un accessoire ou d'un fournisseur.

// Jeton d'idempotence : crypto.randomUUID n'existe qu'en HTTPS, d'où la solution de repli.
const newKey = () => (window.crypto?.randomUUID ? window.crypto.randomUUID()
    : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => { const r = Math.random() * 16 | 0; return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16); }));

const emptyDevice = () => ({ phone_model_id: '', imei: '', condition: 'occasion', acquisition_cost: '', sale_price: '', storage: '', color: '', suggested: null });
const emptyAccessory = () => ({ accessory_id: '', quantity: '1', unit_cost: '', sale_price: '' });

// due_edited : date limite saisie à la main, que le changement de date d'achat ne remplace plus.
const emptyHeader = (today) => ({ supplier_id: '', invoice_number: '', purchased_on: today, due_on: '', due_edited: false, warranty_days: '', shop_id: '' });
// from : lieu de la caisse (« tiroir », « coffre ») « banque » ou « hors_caisse ».
const emptySettlement = () => ({ mode: 'credit', from: 'tiroir', bucket: 'especes', amount: '', reference: '', paid_on: '' });
// Argent qui ne passe pas par la caisse de la boutique (patron seul).
const OUTSIDE = ['banque', 'hors_caisse'];
const emptyQuick = () => ({ open: false, kind: 'model', brand: '', name: '', category: 'telephone', terms: '', warranty: '', confirm: false, error: '', similar: false, busy: false, target: null });

export function luhnOk(imei) {
    if (!/^\d{15}$/.test(imei)) return false;
    let sum = 0;
    [...imei].reverse().forEach((c, i) => {
        let d = Number(c);
        if (i % 2 === 1) { d *= 2; if (d > 9) d -= 9; }
        sum += d;
    });
    return sum % 10 === 0;
}

export default (config) => ({
    ...config,
    header: emptyHeader(config.today),
    devices: [],
    accessories: [],
    settlement: emptySettlement(),
    restored: false,
    sending: false,
    quick: emptyQuick(),

    get storageKey() { return `nonke.arrivage.${this.userId}`; },

    init() {
        const old = this.old;
        if (old && (old.devices?.length || old.accessories?.length || old.supplier_id)) {
            this.header = {
                supplier_id: String(old.supplier_id ?? ''), invoice_number: old.invoice_number ?? '', purchased_on: old.purchased_on || this.today,
                due_on: old.due_on ?? '', due_edited: !!old.due_on, warranty_days: old.warranty_days ?? '', shop_id: old.shop_id ?? '',
            };
            const { source, place, ...paid } = old.settlement ?? {};
            this.settlement = { ...emptySettlement(), ...paid, from: (OUTSIDE.includes(source) ? source : place) || 'tiroir' };
            this.devices = (old.devices ?? []).map((d) => ({ ...emptyDevice(), ...d }));
            this.accessories = (old.accessories ?? []).map((a) => ({ ...emptyAccessory(), ...a }));
        } else {
            try {
                const draft = JSON.parse(localStorage.getItem(this.storageKey) || 'null');
                if (draft && (draft.devices?.length || draft.accessories?.length)) {
                    this.header = { ...this.header, ...draft.header };
                    this.devices = draft.devices;
                    // Un brouillon d'avant le règlement n'en a pas : la facture reste à crédit.
                    this.settlement = { ...emptySettlement(), ...draft.settlement };
                    this.accessories = draft.accessories;
                    // Un brouillon repris garde son jeton : si l'envoi précédent est arrivé au serveur sans
                    // que la réponse revienne, le renvoyer retrouve la facture au lieu d'en créer une seconde.
                    if (draft.idempotencyKey) this.idempotencyKey = draft.idempotencyKey;
                    this.restored = true;
                }
            } catch (e) { /* brouillon illisible : on repart de zéro */ }
        }
        // Lieu qui n'est plus proposé (droit retiré depuis) : sans ce repli, la liste paraîtrait vide et l'envoi serait refusé.
        if (!this.payFrom.includes(this.settlement.from)) this.settlement.from = 'tiroir';
        if (!this.devices.length && !this.accessories.length) this.devices.push(emptyDevice());

        this.$watch('header', () => this.saveDraft(), { deep: true });
        this.$watch('devices', () => this.saveDraft(), { deep: true });
        this.$watch('accessories', () => this.saveDraft(), { deep: true });
        this.$watch('settlement', () => this.saveDraft(), { deep: true });
    },

    saveDraft() {
        try {
            localStorage.setItem(this.storageKey, JSON.stringify({ header: this.header, devices: this.devices, accessories: this.accessories, settlement: this.settlement, idempotencyKey: this.idempotencyKey }));
        } catch (e) { /* stockage plein ou désactivé */ }
    },

    clearDraft() {
        localStorage.removeItem(this.storageKey);
        this.header = emptyHeader(this.today);
        this.devices = [emptyDevice()];
        this.accessories = [];
        this.settlement = emptySettlement();
        this.idempotencyKey = newKey();
        this.restored = false;
    },

    get supplierRecord() { return this.suppliers.find((s) => String(s.id) === String(this.header.supplier_id)) ?? null; },

    // Fournisseur choisi : son délai et sa garantie habituels, modifiables ensuite.
    proposeTerms() {
        this.header.due_edited = false;
        this.header.warranty_days = this.supplierRecord ? String(this.supplierRecord.warranty) : '';
        this.proposeDueOn();
    },
    proposeDueOn() {
        if (this.header.due_edited) return;
        const date = new Date(`${this.header.purchased_on}T00:00:00Z`);
        if (!this.supplierRecord || Number.isNaN(date.getTime())) { this.header.due_on = ''; return; }
        date.setUTCDate(date.getUTCDate() + this.supplierRecord.terms);
        this.header.due_on = date.toISOString().slice(0, 10);
    },

    // Total saisi, avoir que la facture consommera (connu seulement de qui voit les montants) et reste à payer.
    get total() {
        return this.devices.reduce((sum, d) => sum + Number(d.acquisition_cost || 0), 0)
            + this.accessories.reduce((sum, a) => sum + Number(a.quantity || 0) * Number(a.unit_cost || 0), 0);
    },
    get creditUsed() {
        const shop = this.needsShop ? this.header.shop_id : this.shopId;
        return Math.min(this.credits?.[shop]?.[this.header.supplier_id] ?? 0, this.total);
    },
    get outside() { return OUTSIDE.includes(this.settlement.from); },
    get toPay() { return this.total - this.creditUsed; },

    addDevice() {
        const last = this.devices[this.devices.length - 1];
        // Même modèle, même état et même prix que la ligne précédente : une facture compte souvent plusieurs pièces identiques.
        this.devices.push(last ? { ...emptyDevice(), phone_model_id: last.phone_model_id, condition: last.condition, acquisition_cost: last.acquisition_cost, sale_price: last.sale_price, storage: last.storage, suggested: last.suggested } : emptyDevice());
        this.$nextTick(() => document.getElementById(`imei-${this.devices.length - 1}`)?.focus());
    },
    addAccessory() { this.accessories.push(emptyAccessory()); },
    removeDevice(i) { this.devices.splice(i, 1); },
    removeAccessory(i) { this.accessories.splice(i, 1); },

    err(key) { return this.errors[key]?.[0] ?? null; },
    digits(value) { return String(value ?? '').replace(/\D/g, ''); },
    imeiHint(line) {
        const imei = this.digits(line.imei);
        if (!imei) return null;
        if (imei.length !== 15) return `${imei.length} chiffre${imei.length > 1 ? 's' : ''} sur 15`;
        return luhnOk(imei) ? null : 'Clé de contrôle incorrecte : vérifiez l\'IMEI (l\'enregistrement reste possible).';
    },
    duplicateImei(i) {
        const imei = this.digits(this.devices[i].imei);
        return imei.length === 15 && this.devices.some((d, j) => j < i && this.digits(d.imei) === imei);
    },

    canPrice(line) { return line.condition === 'neuf' ? this.canPriceNew : this.canPriceUsed; },

    async suggest(line) {
        line.suggested = null;
        if (!line.phone_model_id || !this.canPrice(line)) return;
        const params = new URLSearchParams({ phone_model_id: line.phone_model_id, condition: line.condition });
        if (this.needsShop && this.header.shop_id) params.set('shop_id', this.header.shop_id);
        try {
            const res = await fetch(`${this.urls.suggest}?${params}`, { headers: { Accept: 'application/json' } });
            const { price } = await res.json();
            line.suggested = price;
            if (price !== null && line.sale_price === '') line.sale_price = String(price);
        } catch (e) { /* réseau lent : pas de proposition */ }
    },

    formatFcfa(value) {
        return value === null || value === '' ? '' : `${Number(value).toLocaleString('fr-FR').replace(/\u202f/g, '\u00a0')}\u00a0FCFA`;
    },

    openQuick(kind, target) {
        this.quick = { ...emptyQuick(), open: true, kind, target };
        this.$nextTick(() => document.getElementById(kind === 'model' ? 'quick-brand' : 'quick-name')?.focus());
    },

    async saveQuick() {
        const q = this.quick;
        q.busy = true;
        q.error = '';
        const body = {
            model: { brand: q.brand, name: q.name, category: q.category },
            accessory: { name: q.name },
            supplier: { name: q.name, payment_terms_days: q.terms, warranty_days: q.warranty },
        }[q.kind];
        body.confirm_similar = q.confirm ? 1 : 0;
        try {
            const res = await fetch(this.urls[q.kind], {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
                body: JSON.stringify(body),
            });
            const data = await res.json();
            if (res.status === 201) {
                if (q.kind === 'model') {
                    this.models.push({ id: data.id, label: data.label });
                    this.models.sort((a, b) => a.label.localeCompare(b.label, 'fr'));
                    if (q.target !== null) { this.devices[q.target].phone_model_id = String(data.id); }
                } else if (q.kind === 'supplier') {
                    this.suppliers.push({ id: data.id, label: data.name, terms: data.payment_terms_days, warranty: data.warranty_days });
                    this.suppliers.sort((a, b) => a.label.localeCompare(b.label, 'fr'));
                    this.header.supplier_id = String(data.id);
                    this.proposeTerms();
                } else {
                    this.accessoryCatalog.push({ id: data.id, label: data.label });
                    this.accessoryCatalog.sort((a, b) => a.label.localeCompare(b.label, 'fr'));
                    if (q.target !== null) { this.accessories[q.target].accessory_id = String(data.id); }
                }
                q.open = false;
            } else {
                const errors = data.errors ?? {};
                q.error = Object.values(errors).flat()[0] ?? 'Enregistrement impossible.';
                q.similar = q.error.includes('proche existe déjà');
            }
        } catch (e) {
            q.error = 'Connexion impossible. Réessayez.';
        } finally {
            q.busy = false;
        }
    },
});
