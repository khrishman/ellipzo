<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <title>Opening {{ $label }} - {{ config('app.name', 'Ellipzo') }}</title>
        <style>
            body { font-family: system-ui, sans-serif; margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f8fafc; color: #0f172a; }
            main { max-width: 26rem; padding: 2rem; text-align: center; }
            button { margin-top: 1rem; padding: 0.6rem 1.2rem; border: 0; border-radius: 0.4rem; background: #0f172a; color: #fff; font-size: 1rem; cursor: pointer; }
        </style>
    </head>
    <body>
        <main>
            <p>Taking you to {{ $label }} to pay&hellip;</p>
            <form id="gateway-form" method="POST" action="{{ $start->url }}">
                @foreach ($start->fields as $name => $value)
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endforeach
                <button type="submit">Continue to {{ $label }}</button>
            </form>
        </main>
        <script>document.getElementById('gateway-form').submit();</script>
    </body>
</html>
