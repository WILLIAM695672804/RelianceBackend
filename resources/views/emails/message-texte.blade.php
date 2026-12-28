{!! $titre !!}

{!! $greeting !!}

{!! implode("\n\n", $introLines) !!}

@isset($actionText)
{!! $actionText !!} :
{!! $actionUrl !!}

@endisset
{!! $salutation !!}

{!! implode("\n\n", $outroLines) !!}
