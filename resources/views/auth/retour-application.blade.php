<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Retour à Reliance</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 24px; padding: 24px; box-sizing: border-box; background: #2b2a36; color: #fff; font: 16px/1.5 system-ui, sans-serif; text-align: center; }
        a { background: #c2410c; color: #fff; text-decoration: none; font-weight: 600; padding: 16px 32px; border-radius: 999px; }
    </style>
</head>
<body>
    <p>Retour à l'application Reliance…</p>
    <a href="{{ $url }}">Ouvrir Reliance</a>
    <script>window.location.replace(@json($url));</script>
</body>
</html>
