<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · {{ config('app.name') }}</title>
    @vite(['resources/scss/app.scss', 'resources/js/app.js'])
</head>
<body>
<main class="auth-wrap">
    <div class="auth-card">
        <div class="text-center">
            <div class="app-logo__mark">SEO</div>
            <h1 class="fs-4 mb-1">Welcome back</h1>
            <p class="text-secondary mb-4">Sign in to {{ config('app.name') }}</p>
        </div>
        @if($errors->any() && !$errors->has('email') && !$errors->has('password'))
            <x-alert type="danger">{{ $errors->first() }}</x-alert>
        @endif
        <form method="POST" action="{{ route('login.store') }}" novalidate>
            @csrf
            <x-field name="email" label="Email address" type="email" required autocomplete="username" autofocus />
            <x-field name="password" label="Password" type="password" required autocomplete="current-password" />
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="remember" id="remember" value="1">
                <label class="form-check-label" for="remember">Keep me signed in on this device</label>
            </div>
            <x-button class="w-100" loading="Signing in…">Sign in</x-button>
        </form>
        <p class="small text-secondary text-center mt-4 mb-0">Access is by invitation. Contact an administrator for an account.</p>
    </div>
</main>
</body>
</html>
