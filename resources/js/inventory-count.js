// Comptage d'un inventaire : chaque IMEI lu et chaque quantité saisie sont enregistrés aussitôt sur le serveur.

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content;

const send = (url, method, body) => fetch(url, {
    method,
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
    body: JSON.stringify(body),
});

export default (config) => ({
    ...config,
    accessories: config.accessories.map((a) => ({ ...a, counted: a.counted ?? '', saved: false })),
    extra: config.extra.map((a) => ({ ...a, saved: false })),
    entry: '',
    entryError: '',
    adding: '',
    busy: false,
    offline: false,

    async addScan() {
        // Douchette + Entrée manuelle : un seul envoi à la fois.
        if (this.busy) return;
        const imei = this.entry.replace(/\D/g, '');
        this.entryError = '';
        if (imei.length !== 15) { this.entryError = `${imei.length} chiffre${imei.length > 1 ? 's' : ''} sur 15.`; return; }
        if (this.scans.some((s) => s.imei === imei)) { this.entry = ''; return; }
        this.busy = true;
        try {
            const response = await send(this.urls.scan, 'POST', { imei });
            const data = await response.json();
            if (!response.ok) { this.entryError = data.errors?.imei?.[0] ?? data.message; return; }
            this.scans.unshift(data);
            this.entry = '';
            this.offline = false;
        } catch (e) {
            this.offline = true;
        } finally {
            this.busy = false;
            this.$nextTick(() => this.$refs.imei?.focus());
        }
    },

    async removeScan(scan) {
        try {
            const response = await send(this.urls.scan, 'DELETE', { imei: scan.imei });
            if (response.ok) this.scans = this.scans.filter((s) => s.imei !== scan.imei);
            this.offline = false;
        } catch (e) { this.offline = true; }
    },

    async saveCount(line) {
        line.saved = false;
        if (line.counted === '' || Number(line.counted) < 0) return;
        try {
            const response = await send(this.urls.count, 'POST', { accessory_id: line.id, counted: Number(line.counted) });
            line.saved = response.ok;
            this.offline = false;
        } catch (e) { this.offline = true; }
    },

    addAccessory() {
        const item = this.catalog.find((a) => String(a.id) === this.adding);
        if (!item) return;
        this.extra.push({ id: item.id, label: item.label, counted: '', saved: false });
        this.catalog = this.catalog.filter((a) => a.id !== item.id);
        this.adding = '';
    },
});
