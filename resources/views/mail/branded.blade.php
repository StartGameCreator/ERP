{{-- E-mail com a marca do revendedor. Todo dado vem escapado ({{ }}); cores já validadas como #RRGGBB. --}}
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{{ $brand['name'] }}</title>
</head>
<body style="margin:0;padding:0;background:#f3f4f8;font-family:'Segoe UI',Arial,sans-serif;color:#1b1f2e;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f8;padding:24px 0;">
<tr><td align="center">
<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;border-radius:12px;overflow:hidden;">
<tr><td style="background:{{ $brand['accent'] }};padding:20px 24px;text-align:center;">
@if ($brand['logo_url'])
<img src="{{ $brand['logo_url'] }}" alt="{{ $brand['name'] }}" style="max-height:56px;max-width:220px;">
@else
<span style="font-size:20px;font-weight:600;color:{{ $brand['accent_fg'] }};">{{ $brand['name'] }}</span>
@endif
</td></tr>
<tr><td style="padding:28px 24px;font-size:15px;line-height:1.6;">
@if (! empty($greeting))
<p style="margin:0 0 16px;font-size:18px;font-weight:600;">{{ $greeting }}</p>
@endif
@foreach ($introLines as $line)
<p style="margin:0 0 12px;">{{ $line }}</p>
@endforeach
@isset($actionText)
<p style="margin:24px 0;text-align:center;">
<a href="{{ $actionUrl }}" style="display:inline-block;background:{{ $brand['accent'] }};color:{{ $brand['accent_fg'] }};text-decoration:none;font-weight:600;padding:12px 24px;border-radius:8px;">{{ $actionText }}</a>
</p>
@endisset
@foreach ($outroLines as $line)
<p style="margin:0 0 12px;">{{ $line }}</p>
@endforeach
<p style="margin:24px 0 0;">{{ $salutation }}</p>
@isset($actionText)
<p style="margin:24px 0 0;font-size:12px;color:#5b6275;word-break:break-all;">Se o botão não funcionar, copie e cole este endereço no navegador:<br>{{ $actionUrl }}</p>
@endisset
</td></tr>
@if ($brand['support_email'])
<tr><td style="padding:16px 24px;border-top:1px solid #e5e7ef;font-size:12px;color:#5b6275;text-align:center;">Dúvidas? Responda este e-mail ou escreva para {{ $brand['support_email'] }}.</td></tr>
@endif
</table>
</td></tr>
</table>
</body>
</html>
