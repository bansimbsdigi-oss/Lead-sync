{{-- Shared shell of the error pages. No layout, database, session or sign-in: any of them may be what broke. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }} - Lead Sync</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 1.5rem; box-sizing: border-box; font-family: "Plus Jakarta Sans", system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; background: radial-gradient(44rem 30rem at 12% 8%, rgb(94 234 212 / 0.55), transparent 60%), radial-gradient(40rem 28rem at 90% 92%, rgb(252 211 77 / 0.4), transparent 60%), #f6f3ee; color: #1c1917; }
        main { max-width: 28rem; width: 100%; text-align: center; background: #fff; border: 1px solid rgb(28 25 23 / 0.06); border-radius: 1.75rem; padding: 2.75rem 2rem; box-sizing: border-box; box-shadow: 0 40px 80px -40px rgb(28 25 23 / 0.45); animation: rise 0.5s cubic-bezier(0.2, 0.7, 0.2, 1) both; }
        .brand { display: flex; align-items: center; justify-content: center; gap: 0.5rem; font-weight: 800; font-size: 1.125rem; letter-spacing: -0.02em; }
        .brand span { color: #0d9488; }
        .code { margin: 1.5rem 0 0; font-size: 4.5rem; line-height: 1; font-weight: 800; letter-spacing: -0.05em; background: linear-gradient(135deg, #2dd4bf, #0f766e); -webkit-background-clip: text; background-clip: text; color: transparent; }
        h1 { margin: 0.75rem 0 0.5rem; font-size: 1.375rem; font-weight: 800; letter-spacing: -0.02em; }
        p { line-height: 1.55; color: #57534e; }
        a { display: inline-block; margin-top: 1rem; padding: 0.7rem 1.4rem; border-radius: 0.75rem; background: linear-gradient(135deg, #14b8a6, #0f766e); color: #fff; text-decoration: none; font-weight: 700; box-shadow: 0 8px 18px -8px rgb(13 148 136 / 0.7); transition: transform 0.18s; }
        a:hover { transform: translateY(-2px); }
        @keyframes rise { from { opacity: 0; transform: translateY(18px) scale(0.97); } to { opacity: 1; transform: none; } }
        @media (prefers-reduced-motion: reduce) { main { animation: none; } a { transition: none; } }
        @media (prefers-color-scheme: dark) {
            body { background: radial-gradient(44rem 30rem at 12% 8%, rgb(13 148 136 / 0.35), transparent 60%), radial-gradient(40rem 28rem at 90% 92%, rgb(180 83 9 / 0.2), transparent 60%), #0c0a09; color: #fafaf9; }
            main { background: #1c1917; border-color: rgb(255 255 255 / 0.08); box-shadow: none; }
            .brand span { color: #2dd4bf; }
            p { color: #a8a29e; }
        }
    </style>
</head>
<body>
    <main>
        <div class="brand">
            <svg width="28" height="28" viewBox="0 0 32 32" aria-hidden="true">
                <defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#2dd4bf"/><stop offset="1" stop-color="#0f766e"/></linearGradient></defs>
                <rect width="32" height="32" rx="10" fill="url(#g)"/>
                <g fill="none" stroke="#fff" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M9 14a7.5 7.5 0 0 1 13-3.5M23 18a7.5 7.5 0 0 1-13 3.5"/>
                    <path d="M22.5 6.5v4.5H18M9.5 25.5v-4.5H14"/>
                </g>
            </svg>
            <div>Lead<span>Sync</span></div>
        </div>
        <p class="code">{{ $code }}</p>
        <h1>{{ $title }}</h1>
        <p>{{ $message }}</p>
        <a href="{{ url('/admin') }}">Back to the admin</a>
    </main>
</body>
</html>
