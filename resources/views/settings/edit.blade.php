<x-layouts.app title="Réglages">
    <x-page-header title="Réglages" subtitle="Communs à toutes les boutiques. Chaque changement est inscrit au journal." />

    <form method="POST" action="{{ route('reglages.update') }}"
          x-data="{
              envoi: false,
              type: @js(old('penalite_type', $s['penalite_type'])),
              valeur: @js((int) old('penalite_valeur', $s['penalite_valeur'])),
              rythme: @js(old('penalite_rythme', $s['penalite_rythme'])),
              grace: @js((int) old('penalite_grace_jours', $s['penalite_grace_jours'])),
              plafond: @js(old('penalite_plafond', $s['penalite_plafond'])),
              get resume() {
                  const unite = { jour: 'jour', semaine: 'semaine', mois: 'mois' }[this.rythme];
                  const montant = this.type === 'pourcentage'
                      ? `${this.valeur} % du montant impayé de l'échéance`
                      : `${Number(this.valeur).toLocaleString('fr-FR')} FCFA`;
                  const plafond = this.plafond === '' || this.plafond === null
                      ? 'sans plafond'
                      : `plafonnée à ${Number(this.plafond).toLocaleString('fr-FR')} FCFA`;
                  return `${montant} par ${unite} de retard commencé, après ${this.grace} ${this.grace > 1 ? 'jours' : 'jour'} de grâce, ${plafond}.`;
              }
          }" @submit="envoi = true">
        @csrf @method('PUT')

        <div class="space-y-6">
            <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
                <legend class="px-1 text-sm font-semibold text-slate-900">Vente</legend>
                <x-number-field name="remise_plafond_pct" label="Plafond de remise" :value="$s['remise_plafond_pct']" unit="%" max="100"
                                hint="Au-delà, la vente ou le prix de reprise attend la validation du patron ou du gérant." class="sm:max-w-xs" />
                <a href="{{ route('reglages.deductions.edit') }}" class="btn-secondary mt-4 w-full sm:w-auto">Déductions du troc</a>
            </fieldset>

            <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
                <legend class="px-1 text-sm font-semibold text-slate-900">Vente à crédit</legend>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-number-field name="credit_acompte_min_pct" label="Acompte minimum" :value="$s['credit_acompte_min_pct']" unit="%" max="100"
                                    hint="Exigé avant de remettre l'appareil." />
                    <x-number-field name="credit_duree_max_mois" label="Durée maximale" :value="$s['credit_duree_max_mois']" unit="mois" min="1" max="12" />
                    <x-number-field name="credit_retractation_jours" label="Délai de rétractation" :value="$s['credit_retractation_jours']" unit="jours" min="3" max="7"
                                    hint="Après la remise du téléphone. Aucun paiement autre que l'acompte pendant ce délai." />
                    <x-number-field name="credit_defaut_jours" label="En défaut après" :value="$s['credit_defaut_jours']" unit="jours" min="1" max="90"
                                    hint="Avec 3 échéances impayées de suite, ou la dernière date du contrat passée." />
                    <x-number-field name="credit_mise_en_demeure_jours" label="Mise en demeure : délai pour payer" :value="$s['credit_mise_en_demeure_jours']" unit="jours" min="1" max="90" />
                </div>
                <h2 class="mt-5 mb-3 text-sm font-semibold text-slate-900">Données personnelles, imprimées au contrat</h2>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-number-field name="credit_conservation_ans" label="Conservation après la fin du contrat" :value="$s['credit_conservation_ans']" unit="ans" min="1" max="30" />
                    <x-field name="credit_artci_numero" label="Numéro de déclaration ARTCI" :value="$s['credit_artci_numero']" maxlength="60" />
                    <x-field name="credit_contact_donnees" label="Contact pour les données" :value="$s['credit_contact_donnees']" maxlength="150" class="sm:col-span-2" hint="Adresse, e-mail ou numéro. Vide : le contrat renvoie à la boutique." />
                </div>
                <p class="mt-3 text-sm text-slate-500">Un changement ne touche pas les contrats déjà signés.</p>
            </fieldset>

            <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
                <legend class="px-1 text-sm font-semibold text-slate-900">Pénalités de retard</legend>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="f-penalite_type" class="field-label">Calcul</label>
                        <select id="f-penalite_type" name="penalite_type" x-model="type" class="field-input">
                            <option value="pourcentage">Pourcentage de l'impayé</option>
                            <option value="montant">Montant fixe</option>
                        </select>
                        @error('penalite_type')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="f-penalite_valeur" class="field-label">Valeur</label>
                        <div class="relative">
                            <input id="f-penalite_valeur" name="penalite_valeur" type="number" inputmode="numeric" min="0" step="1" required
                                   x-model.number="valeur" class="field-input tabular pr-16" @error('penalite_valeur') aria-invalid="true" @enderror>
                            <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm text-slate-500" x-text="type === 'pourcentage' ? '%' : 'FCFA'"></span>
                        </div>
                        @error('penalite_valeur')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="f-penalite_rythme" class="field-label">Appliquée par</label>
                        <select id="f-penalite_rythme" name="penalite_rythme" x-model="rythme" class="field-input">
                            <option value="jour">Jour de retard</option>
                            <option value="semaine">Semaine de retard</option>
                            <option value="mois">Mois de retard</option>
                        </select>
                        @error('penalite_rythme')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <x-number-field name="penalite_grace_jours" label="Délai de grâce" :value="$s['penalite_grace_jours']" unit="jours" model="grace" max="365" />
                    <div class="sm:col-span-2">
                        <label for="f-penalite_plafond" class="field-label">Plafond par échéance <span class="font-normal text-slate-500">(facultatif)</span></label>
                        <div class="relative sm:max-w-xs">
                            <input id="f-penalite_plafond" name="penalite_plafond" type="number" inputmode="numeric" min="0" step="1"
                                   x-model="plafond" class="field-input tabular pr-16" placeholder="Aucun" @error('penalite_plafond') aria-invalid="true" @enderror>
                            <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm text-slate-500">FCFA</span>
                        </div>
                        @error('penalite_plafond')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                </div>
                <p class="mt-4 rounded-field bg-slate-50 px-3 py-2.5 text-sm text-slate-700 ring-1 ring-slate-200 ring-inset">
                    <span class="font-medium">En clair :</span> <span x-text="resume"></span>
                </p>
                <p class="mt-2 text-sm text-slate-500">Le barème figure au contrat de crédit et doit être relu par un juriste avant la mise en service.</p>
            </fieldset>

            <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
                <legend class="px-1 text-sm font-semibold text-slate-900">Transferts de stock</legend>
                <x-number-field name="transfert_alerte_heures" label="Alerte si non reçu après" :value="$s['transfert_alerte_heures']" unit="heures" min="1" max="720" class="sm:max-w-xs" />
            </fieldset>

            <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
                <legend class="px-1 text-sm font-semibold text-slate-900">Retours fournisseur</legend>
                <x-number-field name="retour_fournisseur_alerte_jours" label="Alerte si sans réponse après" :value="$s['retour_fournisseur_alerte_jours']" unit="jours" min="1" max="365" class="sm:max-w-xs" />
            </fieldset>

            <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
                <legend class="px-1 text-sm font-semibold text-slate-900">Rapports</legend>
                <x-number-field name="stock_dormant_jours" label="Un appareil dort en stock après" :value="$s['stock_dormant_jours']" unit="jours" min="7" max="365" class="sm:max-w-xs" />
            </fieldset>
        </div>

        <div class="sticky bottom-16 mt-6 flex gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
            <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="envoi">Enregistrer</button>
        </div>
    </form>

    @if (auth()->user()->isPatron())
        <section id="sauvegarde" class="mt-6 rounded-field border border-slate-200 bg-white p-4 sm:p-5">
            <h2 class="text-sm font-semibold text-slate-900">Sauvegarde</h2>
            @if (\App\Models\BackupRun::isLate())
                <p class="mt-2 text-sm font-medium text-red-700">{{ $backup ? 'Aucune sauvegarde réussie depuis plus de '.config('backup.late_after_hours').' heures.' : "Aucune sauvegarde n'a encore réussi." }} Prévenez la personne qui s'occupe de l'application.</p>
            @endif
            <p class="mt-2 text-sm text-slate-700">
                @if ($backup)
                    Dernière sauvegarde réussie : {{ $backup->finished_at->format('d/m/Y à H:i') }}.@if ($backup->files_waiting > 0) {{ $backup->files_waiting }} photos partiront au prochain passage.@endif
                @elseif (! \App\Models\BackupRun::isConfigured())
                    La sauvegarde n'est pas encore réglée sur ce serveur.
                @else
                    La base, les photos et les contrats signés partent chaque nuit, chiffrés, vers un espace externe.
                @endif
            </p>
            @if ($failure)<p class="mt-1 text-sm break-words text-slate-600">Dernière erreur : {{ $failure }}</p>@endif
        </section>
    @endif
</x-layouts.app>
