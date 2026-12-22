{!! $greeting ?: __('Hello!') !!}

@foreach ($introLines as $line)
{!! $line !!}

@endforeach
@if (isset($actionText, $actionUrl))
{!! $actionText !!} ({!! $actionUrl !!})

@endif
@foreach ($outroLines as $line)
{!! $line !!}

@endforeach
@if ($salutation)
{!! $salutation !!}
@else
{!! __('Regards,') !!}
{!! config('app.name') !!}
@endif
