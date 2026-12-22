{{-- Standalone on purpose: no layout, database or routes, so this page
     still renders when the application itself is failing. Nothing about the
     error is shown. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <meta name="theme-color" content="#11130e">
    <title>Something went wrong | {{ config('app.name', 'MacFood') }}</title>
</head>
<body style="margin:0;font-family:system-ui,-apple-system,'Segoe UI',sans-serif;background:#11130e;color:#f1ece0">
    <main style="max-width:36rem;margin:0 auto;padding:4rem 1rem;text-align:center">
        <p style="font-size:.875rem;font-weight:600;color:#c9a95c">500</p>
        <h1 style="font-size:1.875rem;margin:.5rem 0 0">Something went wrong</h1>
        <p style="margin-top:1rem;color:#cfc8b8">An unexpected error occurred. Please try again in a few minutes.</p>
        <p style="margin-top:2rem"><a href="/" style="color:#c9a95c">Go to the home page</a></p>
    </main>
</body>
</html>
