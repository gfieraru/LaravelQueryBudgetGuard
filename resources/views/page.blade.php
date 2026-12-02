<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Query budget exceeded · {{ $r['context'] }}</title>
    <style @if ($nonce) nonce="{{ $nonce }}" @endif>@include('query-budget::partials.styles')</style>
</head>
<body class="qbg page">
    <p class="page-note"><strong>This request was stopped</strong> because it went over its query budget. You are seeing this page because <code>APP_DEBUG=true</code>; in production users get a normal error page.</p>
    <main class="panel" aria-label="Query budget report">
        @include('query-budget::partials.report', ['closable' => false])
    </main>
    <script @if ($nonce) nonce="{{ $nonce }}" @endif>
    (function () {
        document.querySelectorAll('[data-w]').forEach(function (el) {
            requestAnimationFrame(function () { el.style.width = el.getAttribute('data-w') + '%'; });
        });
        document.querySelectorAll('[data-copy]').forEach(function (el) {
            el.addEventListener('click', function () {
                if (!navigator.clipboard) { return; }
                navigator.clipboard.writeText(el.getAttribute('data-copy')).then(function () {
                    el.classList.add('copied');
                    setTimeout(function () { el.classList.remove('copied'); }, 1400);
                });
            });
        });
    })();
    </script>
</body>
</html>
