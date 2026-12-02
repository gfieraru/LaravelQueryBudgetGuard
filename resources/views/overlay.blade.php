{{-- Query Budget Guard overlay. Rendered inside a Shadow DOM so the page's CSS cannot affect it (and it cannot affect the page). --}}
<div id="query-budget-guard" data-status="{{ $r['status'] }}"></div>
<template id="query-budget-guard-template">
    <style @if ($nonce) nonce="{{ $nonce }}" @endif>@include('query-budget::partials.styles')</style>
    <div class="qbg" data-position="{{ $position }}">
        <button class="pill pill--{{ $r['status'] }}" type="button" aria-expanded="false" aria-controls="qbg-panel"
                title="Query budget: click for details">
            <span class="pill-dot" aria-hidden="true"></span>
            <span class="pill-count">{{ $r['count'] }}</span>
            <span class="pill-unit">{{ $r['meter'] ? '/ '.\Illuminate\Support\Str::after($r['meter']['label'], ' of ') : ($r['count'] === 1 ? 'query' : 'queries') }}</span>
            @if ($r['meter'])
                <span class="pill-meter" aria-hidden="true"><i data-w="{{ $r['meter']['percent'] }}"></i></span>
            @endif
            @if ($r['issues'] !== [])
                <span class="pill-issues">{{ count($r['issues']) }} {{ count($r['issues']) === 1 ? 'issue' : 'issues' }}</span>
            @else
                <span class="pill-ok" aria-label="Within budget">✓</span>
            @endif
        </button>
        <section class="panel" id="qbg-panel" role="dialog" aria-label="Query budget report" hidden>
            @include('query-budget::partials.report', ['closable' => true])
        </section>
    </div>
</template>
<script @if ($nonce) nonce="{{ $nonce }}" @endif>
(function () {
    var host = document.getElementById('query-budget-guard');
    var template = document.getElementById('query-budget-guard-template');
    if (!host || !template || host.shadowRoot || !host.attachShadow) { return; }

    var root = host.attachShadow({ mode: 'open' });
    root.appendChild(template.content.cloneNode(true));
    template.remove();

    var pill = root.querySelector('.pill');
    var panel = root.querySelector('.panel');
    var key = 'query-budget-guard:open';

    root.querySelectorAll('[data-w]').forEach(function (el) {
        requestAnimationFrame(function () { el.style.width = el.getAttribute('data-w') + '%'; });
    });

    function setOpen(open) {
        panel.hidden = !open;
        pill.setAttribute('aria-expanded', open ? 'true' : 'false');
        try { localStorage.setItem(key, open ? '1' : '0'); } catch (e) {}
    }

    // Open by default when the budget is broken, unless the developer closed it before.
    var open = host.getAttribute('data-status') === 'fail';
    try { if (localStorage.getItem(key) === '0') { open = false; } else if (localStorage.getItem(key) === '1') { open = true; } } catch (e) {}
    setOpen(open);

    pill.addEventListener('click', function () { setOpen(panel.hidden); });
    root.querySelector('.close').addEventListener('click', function () { setOpen(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !panel.hidden) { setOpen(false); } });

    root.querySelectorAll('[data-copy]').forEach(function (el) {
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
