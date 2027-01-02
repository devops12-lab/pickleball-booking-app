<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>{{ $title }}</title>
  <meta name="description" content="{{ $description }}" />
  <meta name="robots" content="{{ $is_indexable ? 'index, follow' : 'noindex, nofollow' }}" />
@if ($url !== null)
@if ($is_indexable)
  <link rel="canonical" href="{{ $url }}" />
@endif
  <meta property="og:type" content="website" />
  <meta property="og:site_name" content="CourtFlex" />
  <meta property="og:locale" content="en_PH" />
  <meta property="og:title" content="{{ $title }}" />
  <meta property="og:description" content="{{ $description }}" />
  <meta property="og:url" content="{{ $url }}" />
  <meta property="og:image" content="{{ $image }}" />
  <meta name="twitter:card" content="summary_large_image" />
  <meta name="twitter:title" content="{{ $title }}" />
  <meta name="twitter:description" content="{{ $description }}" />
  <meta name="twitter:image" content="{{ $image }}" />
@endif
</head>
<body>
  <h1>{{ $title }}</h1>
  <p>{{ $description }}</p>
@if ($url !== null)
  <p><a href="{{ $url }}">Open on CourtFlex</a></p>
@endif
</body>
</html>
