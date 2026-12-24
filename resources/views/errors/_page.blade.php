{{-- Page d'erreur autonome : ni session, ni base, ni feuille de style compilée, qui peuvent être la cause de l'erreur. --}}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · Nonké</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f8fafc; color: #0f172a; font: 16px/1.5 system-ui, Roboto, Arial, sans-serif; }
        main { max-width: 24rem; padding: 2rem 1.25rem; }
        .brand { margin: 0 0 1.5rem; font-size: 1.5rem; font-weight: 700; color: #1D4ED8; }
        h1 { margin: 0 0 .5rem; font-size: 1.25rem; }
        p { margin: 0 0 1.5rem; color: #475569; }
        a { display: block; padding: .75rem 1rem; border-radius: .375rem; background: #1D4ED8; color: #fff; font-weight: 600; text-align: center; text-decoration: none; }
    </style>
</head>
<body>
    <main>
        <p class="brand">Nonké</p>
        <h1>{{ $title }}</h1>
        <p>{{ $text }}</p>
        <a href="{{ url($href ?? '/') }}">{{ $action ?? "Retour à l'accueil" }}</a>
    </main>
</body>
</html>
