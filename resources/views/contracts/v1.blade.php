{{--
    Contrat de crédit, version 1. Une fois en service, ce fichier ne se modifie plus : une nouvelle rédaction crée
    v2.blade.php et change CreditContract::VERSION. Toutes les valeurs viennent de $c, copiées quand le contrat est établi.
--}}
@php
    $shop = $c['shop'];
    $buyer = $c['customer'];
    $ref = $c['reference'];
    $device = $c['device'];
    $price = $c['price'];
    $penalty = $c['penalty'];
    $dates = $c['installments'];
    $n = count($dates);
    $days = fn (int $count) => $count.' '.($count > 1 ? 'jours' : 'jour');
    $company = collect([$shop['rccm'] ? 'RCCM n° '.$shop['rccm'] : null, $shop['tax_number'] ? 'compte contribuable n° '.$shop['tax_number'] : null])->filter()->implode(', ');
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Contrat {{ $number }}</title>
    <style>
        @page { margin: 16mm 16mm 18mm; }
        body { color: #111; font-family: DejaVu Sans, sans-serif; font-size: 9.5px; line-height: 1.4; }
        h1 { margin: 0 0 4px; font-size: 14px; text-align: center; color: #1D4ED8; }
        h2 { margin: 10px 0 3px; font-size: 10.5px; color: #1D4ED8; page-break-after: avoid; }
        p { margin: 0 0 4px; }
        ul, ol { margin: 0 0 4px; padding-left: 16px; }
        .center { text-align: center; }
        .copy { margin-bottom: 6px; text-align: right; font-size: 8.5px; color: #444; }
        .break { page-break-before: always; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #94a3b8; padding: 3px 5px; text-align: left; vertical-align: top; }
        th { background: #eff6ff; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        .right { text-align: right; }
        .sign td { height: 80px; width: 50%; }
        .annex { border: 1px dashed #64748b; padding: 10px; margin-bottom: 14px; page-break-inside: avoid; }
        .lines { height: 90px; border-bottom: 1px dotted #64748b; }
        footer { position: fixed; bottom: -12mm; left: 0; right: 0; text-align: center; font-size: 8px; color: #444; }
        footer .page:after { content: counter(page); }
    </style>
</head>
<body>
<footer>Contrat n° {{ $number }} · modèle version {{ $version }} · page <span class="page"></span></footer>
@foreach (['Exemplaire de l\'Acheteur', 'Exemplaire du Vendeur'] as $copy)
<div @class(['break' => ! $loop->first])>
    <p class="copy">{{ $copy }}</p>
    <h1>OFFRE PRÉALABLE ET CONTRAT DE VENTE À CRÉDIT D'UN TÉLÉPHONE<br>avec réserve de propriété — N° {{ $number }}</h1>
    <p class="center">Fait à {{ $shop['city'] }}, le {{ $c['issued_on'] }}.</p>

    <h2>Entre les soussignés</h2>
    <p><strong>Le vendeur</strong> : {{ $shop['name'] }}, boutique {{ $shop['display'] }}@if ($shop['address']), {{ $shop['address'] }}@endif, {{ $shop['city'] }}.@if ($company !== '') {{ $company }}.@endif @if ($shop['phones'] !== '') Téléphone : {{ $shop['phones'] }}.@endif Représenté par {{ $c['seller']['name'] }}, {{ mb_strtolower($c['seller']['role']) }}. Ci-après « le Vendeur ».</p>
    <p><strong>L'acheteur</strong> : {{ $buyer['name'] }}, domicilié(e) à {{ $buyer['address'] }}. Téléphone : {{ $buyer['phone'] }}. Pièce d'identité : {{ $buyer['identity_type'] }} n° {{ $buyer['identity_number'] }}, délivrée le {{ $buyer['identity_issued_on'] }}, valable jusqu'au {{ $buyer['identity_expires_on'] }}. Ci-après « l'Acheteur ».</p>
    <p><strong>Personne de référence</strong> désignée par l'Acheteur : {{ $ref['name'] }}, téléphone {{ $ref['phone'] }}, lien avec l'Acheteur : {{ $ref['link'] }}. La personne de référence peut être contactée pour joindre l'Acheteur. Elle ne doit rien au Vendeur et ne garantit pas le paiement.</p>

    <h2>Article 1. Objet</h2>
    <p>Le Vendeur vend à l'Acheteur le téléphone décrit à l'article 2, payable en plusieurs fois. Le Vendeur accorde lui-même ce crédit, sans banque ni établissement de crédit. Le Vendeur reste propriétaire du téléphone jusqu'au paiement complet du prix (article 7).</p>

    <h2>Article 2. Désignation du téléphone</h2>
    <ul>
        <li>Marque : {{ $device['brand'] }} · Modèle : {{ $device['model'] }}</li>
        @if ($device['storage'] || $device['color'])<li>{{ collect([$device['storage'] ? 'Capacité : '.$device['storage'] : null, $device['color'] ? 'Couleur : '.$device['color'] : null])->filter()->implode(' · ') }}</li>@endif
        <li>IMEI : <strong>{{ $device['imei'] }}</strong> · État : {{ mb_strtolower($device['condition']) }}</li>
        <li>Accessoires remis : {{ $c['accessories'] === [] ? 'aucun' : implode(', ', $c['accessories']) }}</li>
    </ul>
    <p>L'Acheteur reconnaît avoir vu le téléphone, l'avoir essayé et avoir vérifié que l'IMEI affiché (code *#06#) est celui inscrit ci-dessus.</p>

    <h2>Article 3. Prix</h2>
    <ul>
        <li>Prix au comptant : {{ fcfa($price['subtotal']) }}</li>
        <li>Remise accordée : {{ fcfa($price['discount']) }}</li>
        <li>Frais de crédit : {{ fcfa(0) }}</li>
        <li><strong>Prix total à crédit : {{ fcfa($price['total']) }}</strong></li>
        <li>Coût total du crédit : {{ fcfa(0) }} · Taux annuel effectif global : 0 %</li>
    </ul>
    <p>Tous les montants sont en francs CFA, sans décimales.</p>

    <h2>Article 4. Acompte</h2>
    <p>L'Acheteur verse ce jour un acompte de <strong>{{ fcfa($price['deposit']) }}</strong>, soit {{ str_replace('.', ',', (string) $price['deposit_pct']) }} % du prix total à crédit (minimum exigé : {{ $price['deposit_min_pct'] }} %), en espèces ou par mobile money. Un reçu lui est remis.</p>
    <p>Reste à payer après acompte : <strong>{{ fcfa($price['balance']) }}</strong>.</p>

    <h2>Article 5. Échéancier</h2>
    <p>L'Acheteur a choisi un rythme de paiement {{ $c['rhythm'] }}. Le solde est payé en {{ $n }} échéance{{ $n > 1 ? 's' : '' }} de {{ fcfa($dates[0]['amount']) }}@if ($dates[$n - 1]['amount'] !== $dates[0]['amount']), la dernière de {{ fcfa($dates[$n - 1]['amount']) }}@endif. La première échéance tombe le {{ $dates[0]['due_on'] }}, la dernière le {{ $dates[$n - 1]['due_on'] }}. La durée totale ne dépasse pas {{ $c['max_months'] }} mois à compter de ce jour.</p>
    <p>Le détail des dates et montants figure à l'annexe 1, qui fait partie du contrat. L'Acheteur peut toujours payer plus que le minimum : le surplus s'impute sur les échéances suivantes.</p>

    <h2>Article 6. Paiements</h2>
    <p>L'Acheteur paie à la boutique {{ $shop['display'] }}, en espèces ou par mobile money (Orange Money, MTN MoMo, Moov Money ou Wave)@if ($shop['mobile_money'] !== '') au numéro {{ $shop['mobile_money'] }}@endif. Pour un paiement par mobile money, il communique la référence de la transaction. Chaque paiement donne lieu à un reçu.</p>
    <p>Un paiement règle d'abord la pénalité de retard de l'échéance, puis le montant de l'échéance elle-même. L'Acheteur peut rembourser par avance tout ou partie du solde, sans frais ni indemnité.</p>

    <h2>Article 7. Réserve de propriété</h2>
    <p>Le Vendeur reste propriétaire du téléphone jusqu'au paiement complet du prix total à crédit et des pénalités éventuelles. La propriété passe à l'Acheteur, sans autre formalité, au jour du dernier paiement. Le Vendeur lui remet alors une attestation de fin de paiement.</p>
    <p>Jusqu'à ce paiement complet, l'Acheteur garde et utilise le téléphone comme un bon père de famille. Il ne peut pas le vendre, le donner, le mettre en gage, l'échanger dans un troc, ni en modifier l'IMEI.</p>

    <h2>Article 8. Remise du téléphone et droit de rétractation</h2>
    <p>L'Acheteur peut renoncer au crédit dans un délai de quinze (15) jours ouvrables à compter de la signature, en remplissant le formulaire de l'annexe 2.</p>
    <p>S'il demande par écrit, de sa main et avec la date, la remise immédiate du téléphone (annexe 3), ce délai prend fin {{ $days($c['withdrawal_days']) }} après la remise, soit le <strong>{{ $c['withdrawal_ends_on'] }}</strong> inclus.</p>
    <p>En cas de rétractation, l'Acheteur rend le téléphone et ses accessoires dans l'état où il les a reçus. Le Vendeur lui rembourse l'acompte et toute somme versée, sans frais. Avant la fin de ce délai, le Vendeur ne reçoit aucun autre paiement que l'acompte prévu à l'article 4.</p>

    <h2>Article 9. Retards et pénalités</h2>
    <p>Une échéance non payée à sa date est en retard. Après un délai de grâce de {{ $days($penalty['grace']) }}, elle porte une pénalité de {{ \App\Support\CreditContract::penaltyText($penalty) }}, comptée depuis la date de l'échéance.@if ($penalty['cap'] !== null) La pénalité totale d'une échéance ne dépasse pas {{ fcfa($penalty['cap']) }}.@endif</p>
    <p>La pénalité ne porte jamais sur le solde total du crédit. Le Vendeur peut la réduire ou l'annuler. Aucun frais de relance ou de recouvrement n'est facturé à l'Acheteur.</p>
    <p>En cas de retard, le Vendeur peut contacter l'Acheteur par appel, SMS ou WhatsApp, puis la personne de référence pour le joindre. Il ne communique pas le montant de la dette à la personne de référence.</p>

    <h2>Article 10. Défaut de paiement et reprise du téléphone</h2>
    <p>L'Acheteur est en défaut de paiement lorsqu'au moins trois (3) échéances consécutives restent impayées et que le retard atteint au moins {{ $days($c['default_days']) }}. Le Vendeur lui adresse alors une mise en demeure écrite (lettre, SMS ou WhatsApp) de payer sous {{ $days($c['notice_days']) }}.</p>
    <p>Si la mise en demeure reste sans effet, le Vendeur peut, au choix :</p>
    <ol>
        <li>exiger le paiement de tout le solde restant dû ;</li>
        <li>ou demander la restitution du téléphone. L'Acheteur le rapporte à la boutique dans un délai de {{ $days($c['return_days']) }}. À défaut d'accord, le Vendeur saisit le juge compétent. Il ne reprend jamais le téléphone par la force.</li>
    </ol>
    <p>En cas de restitution, la valeur du téléphone au jour de la reprise est estimée de façon contradictoire, en présence de l'Acheteur, avec le formulaire d'état que la boutique utilise pour les trocs. Cette valeur est déduite du solde restant dû :</p>
    <ul>
        <li>si elle est supérieure au solde, le Vendeur rembourse la différence à l'Acheteur ;</li>
        <li>si elle est inférieure, l'Acheteur reste redevable de la différence.</li>
    </ul>
    <p>Les sommes déjà versées ne sont jamais confisquées en bloc.</p>

    <h2>Article 11. Garantie et service après-vente</h2>
    @if ($c['warranty_ends_on'])
        <p>Le téléphone est garanti {{ $days($c['warranty_days']) }}, jusqu'au {{ $c['warranty_ends_on'] }}, contre les pannes de fonctionnement. Sont exclus : la casse, l'oxydation, l'ouverture ou la réparation par un tiers et le blocage d'un compte par l'Acheteur. Cette garantie ne retire rien à la garantie de conformité prévue par la loi.</p>
        <p>Pendant la garantie, la boutique décide d'une réparation, d'un échange ou d'un remboursement. Les échéances restent dues pendant une réparation. En cas d'échange, le contrat continue sur le nouvel appareil, dont l'IMEI est noté par avenant. En cas de remboursement, les sommes versées sur le prix sont rendues, moins le prix des accessoires que l'Acheteur garde, et le contrat prend fin.</p>
    @else
        <p>La boutique ne donne pas de garantie particulière sur ce téléphone. La garantie de conformité prévue par la loi s'applique.</p>
    @endif

    <h2>Article 12. Perte, vol ou casse</h2>
    <p>À partir de la remise, l'Acheteur a la garde du téléphone et en supporte les risques. La perte, le vol ou la casse ne l'empêchent pas de devoir les échéances. En cas de vol ou de perte, l'Acheteur prévient la boutique dans les 48 heures et fait une déclaration auprès de la police ou de la gendarmerie, en citant l'IMEI.</p>

    <h2>Article 13. Changement de coordonnées</h2>
    <p>L'Acheteur informe la boutique de tout changement de numéro de téléphone ou d'adresse jusqu'au paiement complet.</p>

    <h2>Article 14. Données personnelles</h2>
    <p>Le Vendeur enregistre les données de l'Acheteur et de la personne de référence (identité, numéros, adresse, photo de la pièce d'identité, photo du contrat signé) pour gérer la vente, le crédit, les paiements et les relances. Ces données sont vues par la boutique qui a fait la vente et par le propriétaire du réseau {{ $shop['name'] }}. Les autres boutiques du réseau voient seulement s'il existe un retard, sans détail.</p>
    <p>Elles sont conservées {{ $c['keep_years'] }} {{ $c['keep_years'] > 1 ? 'ans' : 'an' }} après la fin du contrat, puis supprimées. La pièce d'identité originale est rendue immédiatement : la boutique n'en garde qu'une photo.</p>
    <p>L'Acheteur peut demander l'accès à ses données, leur correction ou leur suppression {{ $c['data_contact'] ? 'en écrivant à '.$c['data_contact'] : "en s'adressant à la boutique" }}.@if ($c['artci']) Traitement déclaré à l'ARTCI sous le n° {{ $c['artci'] }}.@endif</p>

    <h2>Article 15. Litiges</h2>
    <p>En cas de désaccord, les parties cherchent d'abord une solution amiable. L'Acheteur peut aussi saisir une association de consommateurs. À défaut d'accord, le litige est porté devant le tribunal compétent selon la loi ivoirienne.</p>

    <h2>Article 16. Dispositions finales</h2>
    <p>Le contrat est rédigé en français et établi en deux exemplaires originaux, un pour chaque partie. L'Acheteur reconnaît en avoir reçu un exemplaire, l'avoir lu ou se l'être fait lire, et l'avoir compris.</p>

    <h2>Signatures</h2>
    <table class="sign">
        <tr><th>L'Acheteur : {{ $buyer['name'] }}</th><th>Le Vendeur : {{ $c['seller']['name'] }}, {{ mb_strtolower($c['seller']['role']) }}</th></tr>
        <tr><td>Mention manuscrite « Lu et approuvé », date et signature :</td><td>Signature et cachet :</td></tr>
    </table>
    <p style="margin-top: 6px">Témoin, si le contrat est lu dans une autre langue. Nom : ______________________ Signature : ______________________</p>

    <h1 style="margin-top: 24px">Annexe 1. Échéancier du contrat n° {{ $number }}</h1>
    <table>
        <thead><tr><th>N°</th><th>Date</th><th class="right">Montant minimum</th><th>Payé le</th><th>Montant payé</th><th>Pénalité</th><th>Reçu n°</th></tr></thead>
        <tbody>
        @foreach ($dates as $i => $line)
            <tr><td>{{ $i + 1 }}</td><td>{{ $line['due_on'] }}</td><td class="right">{{ fcfa($line['amount']) }}</td><td></td><td></td><td></td><td></td></tr>
        @endforeach
        <tr><th colspan="2">Total</th><th class="right">{{ fcfa(array_sum(array_column($dates, 'amount'))) }}</th><th colspan="4"></th></tr>
        </tbody>
    </table>

    <h1 class="break">Annexe 2. Formulaire de rétractation</h1>
    <div class="annex">
        <p><em>À détacher et à remettre à la boutique, ou à envoyer par SMS ou WhatsApp au numéro de la boutique, avant la fin du délai de l'article 8.</em></p>
        <p>Je soussigné(e) {{ $buyer['name'] }} déclare renoncer au contrat de vente à crédit n° {{ $number }} du {{ $c['issued_on'] }}, portant sur le téléphone IMEI {{ $device['imei'] }}. Je rends le téléphone et ses accessoires, et je demande le remboursement des sommes versées.</p>
        <p style="margin-top: 14px">Date : ______________________ Signature : ______________________</p>
    </div>

    <h1>Annexe 3. Demande de remise immédiate</h1>
    <div class="annex">
        <p><em>À recopier en entier de la main de l'Acheteur :</em></p>
        <p>« Je demande que le téléphone me soit remis aujourd'hui. Je sais que mon délai pour renoncer au crédit prend fin dans {{ $days($c['withdrawal_days']) }}. »</p>
        <div class="lines"></div>
        <p style="margin-top: 14px">Date (écrite à la main) : ______________________ Signature : ______________________</p>
    </div>
</div>
@endforeach
</body>
</html>
