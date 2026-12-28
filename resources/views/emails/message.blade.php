{{-- Modèle commun des courriels, aux couleurs de l'application mobile (src/core/theme/tokens.ts).
     Tableaux et styles en ligne : seules formes comprises de toutes les messageries. --}}
@php
    $police = "font-family:'Plus Jakarta Sans','Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
    $site = rtrim((string) config('app.frontend_url'), '/');
    // Liens cliquables dans le texte, une fois celui-ci échappé.
    $lier = fn ($ligne) => preg_replace('~https?://[^\s<]+~', '<a href="$0" style="color:#c2410c;text-decoration:underline;">$0</a>', e($ligne));
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>{{ $titre }}</title>
    <style>
        @media (max-width: 480px) {
            .marge { padding-left: 24px !important; padding-right: 24px !important; }
            .bouton a { display: block !important; }
        }
    </style>
</head>
<body style="margin:0;padding:0;background-color:#f6f6f8;">
<div style="display:none;max-height:0;overflow:hidden;">{{ $introLines[0] ?? $titre }}</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#f6f6f8" style="background-color:#f6f6f8;">
<tr><td align="center" style="padding:32px 12px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;border-collapse:separate;background-color:#ffffff;border:1px solid #ececf1;border-radius:20px;overflow:hidden;">
    <tr>
        <td class="marge" bgcolor="#2b2a36" style="background-color:#2b2a36;padding:26px 40px;border-radius:19px 19px 0 0;">
            <a href="{{ $site }}" style="text-decoration:none;color:#ffffff;{{ $police }}font-size:22px;font-weight:800;"><img src="{{ $message->embed(resource_path('images/courriel-logo.png')) }}" width="168" height="44" alt="Reliance" style="display:block;border:0;"></a>
        </td>
    </tr>
    <tr>
        <td class="marge" style="padding:36px 40px 8px;{{ $police }}">
            <span style="display:inline-block;background-color:#fff1e6;color:#9a3412;font-size:13px;line-height:18px;font-weight:700;padding:5px 12px;border-radius:14px;">{{ $rubrique }}</span>
            <h1 style="margin:18px 0 0;color:#17161f;font-size:24px;line-height:32px;font-weight:800;">{{ $titre }}</h1>
        </td>
    </tr>
    <tr>
        <td class="marge" style="padding:12px 40px 0;{{ $police }}color:#57556a;font-size:16px;line-height:26px;">
            <p style="margin:0 0 14px;color:#17161f;font-weight:600;">{{ $greeting }}</p>
            @foreach ($introLines as $ligne)
                <p style="margin:0 0 14px;">{!! $lier($ligne) !!}</p>
            @endforeach
        </td>
    </tr>
    @isset($actionText)
    <tr>
        <td class="marge bouton" style="padding:14px 40px 26px;">
            <a href="{{ $actionUrl }}" style="display:inline-block;background-color:#c2410c;border:1px solid #c2410c;border-radius:14px;color:#ffffff;{{ $police }}font-size:16px;line-height:22px;font-weight:700;text-align:center;text-decoration:none;padding:14px 28px;">{{ $actionText }}</a>
        </td>
    </tr>
    @endisset
    <tr>
        <td class="marge" style="padding:0 40px 34px;{{ $police }}color:#57556a;font-size:16px;line-height:26px;">
            <p style="margin:0;">{{ $salutation }}</p>
        </td>
    </tr>
    @if ($outroLines || isset($actionText))
    <tr>
        <td class="marge" bgcolor="#f6f6f8" style="background-color:#f6f6f8;border-top:1px solid #ececf1;border-radius:0 0 19px 19px;padding:22px 40px;{{ $police }}color:#57556a;font-size:13px;line-height:20px;">
            @foreach ($outroLines as $ligne)
                <p style="margin:0 0 10px;word-break:break-word;">{!! $lier($ligne) !!}</p>
            @endforeach
            @isset($actionText)
                <p style="margin:0;">Le bouton ne s'ouvre pas ? Copiez cette adresse dans votre navigateur :<br><a href="{{ $actionUrl }}" style="color:#c2410c;word-break:break-all;">{{ $actionUrl }}</a></p>
            @endisset
        </td>
    </tr>
    @endif
</table>
<p style="margin:20px 0 0;{{ $police }}color:#57556a;font-size:12px;line-height:18px;">Reliance, le dépannage près de chez vous<br><a href="{{ $site }}" style="color:#57556a;">{{ parse_url($site, PHP_URL_HOST) ?: $site }}</a></p>
</td></tr>
</table>
</body>
</html>
