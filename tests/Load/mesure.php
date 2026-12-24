<?php

/*
| Temps de chaque écran sur la base du test de charge : DB_DATABASE=nonke_charge php tests/Load/mesure.php [secondes]
| N'affiche que les écrans plus lents que la limite (1 s par défaut), avec leurs requêtes lentes, puis le résumé. Lecture seule.
*/

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! str_contains(DB::getDatabaseName(), 'charge')) {
    exit('Base refusée : son nom doit contenir « charge ».'.PHP_EOL);
}

$limit = (float) ($argv[1] ?? 1);
$since = now()->subDays(700)->toDateString();
$patron = User::role('patron')->first();
$gerant = User::role('gerant')->first();
$seller = User::role('vendeur')->first();
$screens = [
    'patron' => [$patron, ['/', '/stock', '/stock/accessoires', '/arrivages', '/arrivages?etat=en_retard', '/fournisseurs', '/fournisseurs/1', '/clients', '/clients?q=client+77', '/clients/100500',
        '/ventes', '/ventes?onglet=historique', '/ventes/1000100', '/credits', '/credits?onglet=retard', '/credits/1000010', '/sav', '/caisse', '/transferts', '/journal', '/utilisateurs', '/boutiques',
        '/rapports/evolution', '/rapports/evolution?periode=jours', '/rapports/boutiques?du='.$since, '/rapports/caisse', '/rapports/benefice', '/rapports/benefice?du='.$since, '/rapports/stock',
        '/rapports/trocs-dettes', '/rapports/dettes-fournisseurs', '/rapports/achats-qualite?du='.$since]],
    'gerant' => [$gerant, ['/', '/stock', '/ventes', '/credits', '/credits?onglet=retard', '/caisse', '/transferts', '/inventaires', '/retours-fournisseur']],
    'vendeur' => [$seller, ['/', '/stock', '/ventes/nouvelle', '/ventes/articles?q=9000000', '/clients/recherche?q=077', '/trocs/nouveau', '/credits/nouveau', '/credits', '/caisse']],
];

$slow = [];
$queries = $sql = 0;
DB::listen(function ($query) use (&$slow, &$queries, &$sql) {
    $queries++;
    $sql += $query->time / 1000;
    if ($query->time > 150) {
        $slow[] = round($query->time).' ms '.substr(preg_replace('/\s+/', ' ', $query->sql), 0, 260);
    }
});
$kernel = $app->make(Kernel::class);
$total = $worst = 0;
foreach ($screens as $who => [$user, $urls]) {
    Auth::login($user);
    foreach ($urls as $url) {
        // Deux passages : le premier charge les fichiers PHP, ce que le serveur garde en mémoire (opcache). On garde le second.
        $app->forgetScopedInstances();
        $kernel->handle(Request::create($url));
        $app->forgetScopedInstances();
        $slow = [];
        $queries = $sql = 0;
        $start = microtime(true);
        $response = $kernel->handle(Request::create($url));
        $time = microtime(true) - $start;
        $total++;
        $worst = max($worst, $time);
        if ($response->getStatusCode() >= 400 || $time > $limit) {
            printf("%-8s %s : %d, %.2f s (%d requêtes, %.2f s)\n", $who, $url, $response->getStatusCode(), $time, $queries, $sql);
            foreach (array_slice($slow, 0, 6) as $line) {
                echo "      $line\n";
            }
        }
    }
}
printf("%d écrans, le plus lent en %.2f s, %d Mo.\n", $total, $worst, memory_get_peak_usage(true) / 1048576);
