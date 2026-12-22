<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
</head>
<body>
    <p>{{ $greeting ?: __('Hello!') }}</p>
    @foreach ($introLines as $line)
        <p>{{ $line }}</p>
    @endforeach
    @if (isset($actionText, $actionUrl))
        <p><a href="{{ $actionUrl }}">{{ $actionText }}</a></p>
    @endif
    @foreach ($outroLines as $line)
        <p>{{ $line }}</p>
    @endforeach
    @if ($salutation)
        <p>{{ $salutation }}</p>
    @else
        <p>{{ __('Regards,') }}<br>{{ config('app.name') }}</p>
    @endif
</body>
</html>
