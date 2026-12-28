@php
    $lines = array_values($lines);
@endphp
{{ $subjectLine }}

@foreach ($lines as $line)
{{ $line }}

@endforeach
@if ($actionUrl)
{{ $actionLabel ?: 'Open CourtFlex' }}: {{ $actionUrl }}

@endif
--
CourtFlex · {{ $websiteUrl }}
Questions? Write to {{ $supportEmail }}.
Privacy policy: {{ $privacyUrl }}
Terms and conditions: {{ $termsUrl }}
@if ($unsubscribeUrl)
Stop these emails: {{ $unsubscribeUrl }}
@else
You're getting this because of your CourtFlex account.
@endif
