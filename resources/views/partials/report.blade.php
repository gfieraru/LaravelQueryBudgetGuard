{{-- Shared by the overlay panel and the full-page report. Expects $r (ReportPresenter) and $closable. --}}
<header class="hero hero--{{ $r['status'] }}">
    <div class="hero-top">
        <span class="brand"><span class="brand-mark">QB</span>Query Budget</span>
        <span class="route" title="{{ $r['context'] }}">{{ $r['context'] }}</span>
        @if ($closable)
            <button class="close" type="button" aria-label="Close the query budget panel">×</button>
        @endif
    </div>

    <div class="hero-main">
        <span class="hero-icon" aria-hidden="true">{{ $r['status'] === 'fail' ? '✕' : ($r['status'] === 'warn' ? '!' : '✓') }}</span>
        <div>
            <h2 class="hero-title">{{ $r['headline'] }}</h2>
            <p class="hero-sub">{{ $r['subline'] }}</p>
        </div>
    </div>

    @if ($r['meter'])
        <div class="meter" role="meter" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $r['meter']['percent'] }}" aria-label="{{ $r['meter']['label'] }}">
            <div class="meter-track"><div class="meter-fill" data-w="{{ $r['meter']['percent'] }}"></div></div>
            <div class="meter-legend"><span>{{ $r['meter']['label'] }}</span><strong>{{ $r['meter']['limit'] }}</strong></div>
        </div>
    @endif
</header>

<section class="stats" aria-label="Summary">
    @foreach ($r['stats'] as $stat)
        <div class="stat stat--{{ $stat['state'] }}">
            <div class="stat-label">{{ $stat['label'] }}</div>
            <div class="stat-value">{{ $stat['value'] }}</div>
            <span class="stat-limit">{{ $stat['limit'] }}</span>
            <div class="stat-state">{{ $stat['state_label'] }}</div>
        </div>
    @endforeach
</section>

<section class="section">
    @if ($r['issues'] === [])
        <h3 class="section-title">Result</h3>
        <p class="good">✓ No problems. Every check that is switched on passed for this request.</p>
    @else
        <h3 class="section-title">What to fix</h3>
        @foreach ($r['issues'] as $issue)
            <article class="issue issue--{{ $issue['type'] }}">
                <div class="issue-head">
                    <span class="tag">{{ $issue['tag'] }}</span>
                    <h4 class="issue-title">{{ $issue['title'] }}</h4>
                </div>

                @if ($issue['note'])
                    <p class="issue-note">{{ $issue['note'] }}</p>
                @endif

                @foreach ($issue['groups'] as $group)
                    <div class="group">
                        <div class="group-head">
                            <span class="times">{{ $group['count'] }}×</span>
                            @if ($group['origin'])
                                <button class="origin" type="button" data-copy="{{ $group['origin_full'] }}" title="{{ $group['origin_full'] }} (click to copy)">📍 {{ $group['origin'] }}</button>
                            @endif
                            @foreach ($group['extras'] as $extra)
                                <span class="chip">{{ $extra }}</span>
                            @endforeach
                        </div>
                        <pre class="sql">{!! $group['sql_html'] !!}</pre>
                        @if ($group['values'] !== [])
                            <div class="values">
                                <span class="values-label">Values</span>
                                @foreach ($group['values'] as $value)
                                    <code class="value">{{ $value }}</code>
                                @endforeach
                                @if ($group['values_more'] > 0)
                                    <span class="more">+{{ $group['values_more'] }} more</span>
                                @endif
                            </div>
                        @elseif ($group['values_note'])
                            <div class="values values--hidden">🔒 {{ $group['values_note'] }}</div>
                        @endif
                    </div>
                @endforeach

                @if ($issue['groups_more'] > 0)
                    <p class="groups-more">… and {{ $issue['groups_more'] }} more</p>
                @endif

                {{-- fix_html is escaped by ReportPresenter::codeSpans() --}}
                <p class="fix"><strong>How to fix</strong><span>{!! $issue['fix_html'] !!}</span></p>
            </article>
        @endforeach
    @endif
</section>

@if ($r['queries'] !== [])
    <details class="queries" @if ($r['issues'] === []) open @endif>
        <summary>All queries <span class="badge-count">{{ $r['count'] }}</span><span class="summary-hint">in the order they ran</span></summary>
        <ol class="qlist">
            @foreach ($r['queries'] as $query)
                <li class="q @if ($query['flags'] !== []) q--flagged @endif @foreach ($query['flags'] as $flag) q--{{ $flag['key'] }} @endforeach">
                    <span class="q-n">{{ $query['n'] }}</span>
                    <div>
                        <code class="q-sql">{!! $query['sql_html'] !!}</code>
                        @if ($query['flags'] !== [] || $query['origin'])
                            <div class="q-meta">
                                @foreach ($query['flags'] as $flag)
                                    <span class="flag flag--{{ $flag['key'] }}">{{ $flag['label'] }}</span>
                                @endforeach
                                @if ($query['origin'])
                                    <span class="q-origin">{{ $query['origin'] }}</span>
                                @endif
                            </div>
                        @endif
                    </div>
                    <span class="q-time">{{ $query['time'] }}<span class="q-bar" data-w="{{ $query['width'] }}"></span></span>
                </li>
            @endforeach
        </ol>
        @if ($r['queries_hidden'] > 0)
            <p class="list-more">… {{ $r['queries_hidden'] }} more not listed. They are still counted and checked.</p>
        @endif
    </details>
@endif

<footer class="foot">
    @if ($r['redacted'])
        <span>🔒 Values hidden: set <kbd>QUERY_BUDGET_REDACT_BINDINGS=false</kbd> to show them</span>
    @endif
    @if ($r['incomplete'])
        <span>So many different queries ran that some could not be grouped (max_recorded_queries)</span>
    @endif
    @if ($closable)
        <span><kbd>Esc</kbd> to close</span>
    @endif
    <span>Only shown in local development</span>
</footer>
