{{ $brand['name'] }}

@if (! empty($greeting))
{{ $greeting }}

@endif
@foreach ($introLines as $line)
{{ $line }}

@endforeach
@isset($actionText)
{{ $actionText }}: {{ $actionUrl }}

@endisset
@foreach ($outroLines as $line)
{{ $line }}

@endforeach
{{ $salutation }}
@if ($brand['support_email'])

Dúvidas: {{ $brand['support_email'] }}
@endif
