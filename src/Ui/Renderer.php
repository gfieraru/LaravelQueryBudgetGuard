<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Ui;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Http\Request;
use QueryBudgetGuard\Analysis\QueryReport;
use QueryBudgetGuard\Analysis\Violation;
use QueryBudgetGuard\Budget;
use QueryBudgetGuard\Exceptions\QueryBudgetExceededException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Draws the developer UI:
 *
 * - the overlay: a floating badge injected into HTML pages, which opens a
 *   panel with the full report;
 * - the error page: shown instead of Laravel's error page when the
 *   middleware throws in debug mode.
 *
 * It is never active in production, whatever the config says.
 *
 * @internal
 */
final class Renderer
{
    public function __construct(
        private readonly Application $app,
        private readonly Repository $config,
        private readonly ViewFactory $views,
    ) {}

    /**
     * The badge and the report page both need all three: the UI switched on,
     * APP_DEBUG=true, and a non-production environment. Turning the UI on in
     * config can never expose SQL on a server running with debug off.
     */
    public function enabled(): bool
    {
        return (bool) $this->config->get('query-budget.ui.enabled', false)
            && (bool) $this->config->get('app.debug', false)
            && ! $this->app->isProduction();
    }

    public function shouldInject(Request $request, Response $response): bool
    {
        if (! $this->enabled()
            || $request->expectsJson()
            || $request->isMethod('HEAD')
            || $response instanceof StreamedResponse
            || $response instanceof BinaryFileResponse
            || $response->isRedirection()) {
            return false;
        }

        $type = (string) $response->headers->get('Content-Type', '');

        if ($type !== '' && ! str_contains(strtolower($type), 'text/html')) {
            return false;
        }

        $content = $response->getContent();

        return is_string($content) && stripos($content, '</body>') !== false;
    }

    /**
     * @param  list<Violation>  $violations
     */
    public function inject(Response $response, QueryReport $report, Budget $budget, array $violations, string $context): void
    {
        $content = (string) $response->getContent();
        $position = strripos($content, '</body>');

        if ($position === false) {
            return;
        }

        try {
            $overlay = $this->views->make('query-budget::overlay', [
                'r' => ReportPresenter::present($report, $budget, $violations, $context, $this->maxListed()),
                'nonce' => $this->nonce(),
                'position' => $this->position(),
            ])->render();
        } catch (Throwable $e) {
            // A broken overlay must never break the page it is added to.
            report($e);

            return;
        }

        $response->setContent(substr_replace($content, $overlay, $position, 0));
        $response->headers->remove('Content-Length');
    }

    public function canRenderErrorPage(Request $request): bool
    {
        return $this->enabled() && ! $request->expectsJson();
    }

    public function errorPage(QueryBudgetExceededException $exception): Response
    {
        $html = $this->views->make('query-budget::page', [
            'r' => ReportPresenter::present(
                $exception->report,
                $exception->budget ?? Budget::make(),
                $exception->violations,
                $exception->context,
                $this->maxListed(),
            ),
            'nonce' => $this->nonce(),
        ])->render();

        return new Response($html, 500, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    private function maxListed(): int
    {
        $max = $this->config->get('query-budget.ui.max_queries_listed', 200);

        return is_numeric($max) ? max(1, (int) $max) : 200;
    }

    private function position(): string
    {
        return $this->config->get('query-budget.ui.position') === 'bottom-left' ? 'bottom-left' : 'bottom-right';
    }

    /**
     * Reuse the app's Content-Security-Policy nonce (Vite::useCspNonce())
     * so the overlay works on pages with a strict CSP.
     */
    private function nonce(): ?string
    {
        $vite = 'Illuminate\Foundation\Vite';

        if (! class_exists($vite)) {
            return null;
        }

        $nonce = $this->app->make($vite)->cspNonce();

        return is_string($nonce) && $nonce !== '' ? $nonce : null;
    }
}
