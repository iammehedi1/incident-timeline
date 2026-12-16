<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Incident Timeline</title>
    <meta name="theme-color" content="#141414">
    @vite(['resources/css/app.css', 'resources/ts/app.ts'])
</head>
<body>
<a class="skip" href="#main">Skip to content</a>
<header class="band">
    <div class="wrap">
        <a class="wordmark" href="{{ route('incidents.index') }}">Incident Timeline</a>
        <span class="band-note">Local single-operator tool. Times stored in UTC.</span>
    </div>
</header>
@yield('content')
</body>
</html>
