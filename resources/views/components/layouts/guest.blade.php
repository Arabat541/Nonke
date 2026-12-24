<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#1D4ED8">
    <title>{{ $title ?? 'Connexion' }} · Nonké</title>
    <x-head-icons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-dvh bg-white sm:bg-slate-50">
    <main class="mx-auto flex min-h-dvh max-w-sm flex-col justify-center px-5 py-10 sm:px-0">
        {{ $slot }}
    </main>
</body>
</html>
