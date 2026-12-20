<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Reset Password | Grand Hotel Misurina</title>
    <meta name="description" content="Reset a local demo account password.">
    <meta name="robots" content="noindex, nofollow">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap">
    @vite(['resources/css/output.css', 'resources/js/main.js'])
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
</head>
<body class="bg-paper font-sans text-ink antialiased">
    <nav class="fixed inset-x-0 top-0 z-50 h-20 bg-forest transition-all duration-300">
        <div class="container mx-auto flex h-full w-[min(90%,1280px)] items-center justify-between">
            <a class="nav-brand font-display text-lg font-semibold text-white sm:text-xl" href="{{ url('/#Home') }}">
                <span>Grand Hotel Misurina</span>
            </a>
            <ul class="nav_menu invisible pointer-events-none absolute right-0 top-[calc(100%+0.75rem)] z-20 flex w-[min(20rem,calc(100vw-2rem))] translate-y-2 flex-col gap-1 rounded-md border border-white/10 bg-forest p-2 opacity-0 shadow-2xl transition-all duration-200 md:visible md:pointer-events-auto md:static md:w-auto md:translate-y-0 md:flex-row md:items-center md:gap-6 md:border-0 md:bg-transparent md:p-0 md:opacity-100 md:shadow-none" id="primary-navigation">
                <li><a class="nav-link block px-4 py-3 text-sm text-white/85 transition md:px-0 md:py-2" href="{{ url('/#Home') }}">Explore Hotels</a></li>
                <li><a class="nav-link block px-4 py-3 text-sm text-white/85 transition md:px-0 md:py-2" href="{{ url('/#About') }}">Our Story</a></li>
                <li><a class="nav-link block px-4 py-3 text-sm text-white/85 transition md:px-0 md:py-2" href="{{ url('/#Deals') }}">Deals &amp; Offers</a></li>
                <li><a class="nav-link block px-4 py-3 text-sm text-white/85 transition md:px-0 md:py-2" href="{{ url('/#Destinations') }}">Destinations</a></li>
                <li><a class="nav-auth-login" href="{{ url('/login') }}#login"><span>Log in</span><i class="fa-solid fa-arrow-right-to-bracket" aria-hidden="true"></i></a></li>
            </ul>
            <button class="nav_toggle grid size-11 place-items-center rounded-full border border-white/30 bg-white/10 text-white transition hover:bg-white hover:text-forest focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-sun md:hidden" type="button" aria-controls="primary-navigation" aria-expanded="false" aria-label="Open navigation">
                <i class="fa-solid fa-bars" aria-hidden="true"></i>
            </button>
        </div>
    </nav>

    <main class="grid min-h-svh place-items-center bg-mist px-5 py-28 sm:px-8">
        <section class="w-full max-w-xl rounded-sm bg-white p-7 shadow-xl sm:p-12">
            <p class="mb-2 text-xs font-bold uppercase tracking-[0.16em] text-clay">Account help</p>
            <h1 class="mb-3 font-display text-3xl font-semibold text-forest">Change password</h1>
            <p class="mb-7 text-sm leading-6 text-ink/65">Enter the email address for your local demo account and choose a new password.</p>

            <form class="grid gap-5" id="reset-password-form">
                <div>
                    <label class="mb-2 block text-sm font-medium text-forest" for="reset-email">Email address</label>
                    <input class="w-full rounded-sm border border-forest/20 bg-paper px-4 py-3 text-ink outline-none transition focus:border-lake focus:ring-2 focus:ring-lake/20" id="reset-email" name="email" type="email" autocomplete="email" required>
                </div>
                <div>
                    <label class="mb-2 block text-sm font-medium text-forest" for="reset-password">New password</label>
                    <input class="w-full rounded-sm border border-forest/20 bg-paper px-4 py-3 text-ink outline-none transition focus:border-lake focus:ring-2 focus:ring-lake/20" id="reset-password" name="password" type="password" autocomplete="new-password" minlength="8" pattern="(?=.*[0-9]).{8,}" title="Use at least 8 characters and include a number." required>
                    <p class="mt-2 text-xs text-ink/60">At least 8 characters and include a number.</p>
                </div>
                <div>
                    <label class="mb-2 block text-sm font-medium text-forest" for="reset-confirm-password">Confirm new password</label>
                    <input class="w-full rounded-sm border border-forest/20 bg-paper px-4 py-3 text-ink outline-none transition focus:border-lake focus:ring-2 focus:ring-lake/20" id="reset-confirm-password" name="confirmPassword" type="password" autocomplete="new-password" minlength="8" required>
                </div>
                <button class="inline-flex items-center justify-center gap-3 rounded-full bg-forest px-5 py-3 font-semibold text-white transition hover:bg-clay focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-clay" type="submit">Change password <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button>
                <p class="hidden rounded-sm border border-lake/30 bg-mist p-4 text-sm leading-6 text-forest" role="status" aria-live="polite"></p>
            </form>

            <p class="mt-6 text-xs leading-5 text-ink/55">Demo-only reset: this form checks the account email but does not verify ownership by email. Do not use for real accounts.</p>
            <a class="mt-5 inline-flex text-sm font-semibold text-forest underline decoration-clay underline-offset-4" href="{{ url('/login') }}#login">Back to login</a>
        </section>
    </main>
</body>
</html>
