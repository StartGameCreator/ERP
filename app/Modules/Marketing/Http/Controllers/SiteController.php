<?php

namespace App\Modules\Marketing\Http\Controllers;

use App\Modules\Marketing\Services\MarketingService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * O que buscadores e verificadores leem direto do servidor (sem JavaScript), por domínio: a página inicial com as meta
 * tags de verificação, robots.txt, sitemap.xml e os arquivos de verificação do Google e do Bing (ADR 0031).
 */
class SiteController
{
    public function __construct(private MarketingService $marketing) {}

    /** index.html do front-end com as meta tags de verificação do dono do domínio. */
    public function home(Request $request): Response
    {
        $file = (string) config('erp.frontend_index');
        if (! is_file($file)) {
            return response(view('welcome')->render());
        }
        $v = $this->config($request)['verifications'];
        $metas = array_filter([
            isset($v['google_meta']) ? '<meta name="google-site-verification" content="'.e($v['google_meta']).'">' : null,
            isset($v['bing']) ? '<meta name="msvalidate.01" content="'.e($v['bing']).'">' : null,
            isset($v['meta_domain']) ? '<meta name="facebook-domain-verification" content="'.e($v['meta_domain']).'">' : null,
            isset($v['pinterest']) ? '<meta name="p:domain_verify" content="'.e($v['pinterest']).'">' : null,
        ]);
        $html = (string) file_get_contents($file);
        if ($metas !== []) {
            $html = preg_replace('#</head>#i', '    '.implode("\n    ", $metas)."\n  </head>", $html, 1);
        }

        return response($html)->header('Content-Type', 'text/html; charset=UTF-8')->header('Cache-Control', 'no-cache');
    }

    public function robots(Request $request): Response
    {
        $base = $request->getSchemeAndHttpHost();
        $body = "User-agent: *\nAllow: /$\nAllow: /login\nAllow: /agendar/\nDisallow: /\n\nSitemap: {$base}/sitemap.xml\n";

        return response($body)->header('Content-Type', 'text/plain; charset=UTF-8');
    }

    public function sitemap(Request $request): Response
    {
        $base = $request->getSchemeAndHttpHost();
        $slugs = collect(DB::select('SELECT * FROM erp_public_booking_slugs(?) AS slug', [$this->reseller($request)]))->pluck('slug');
        $urls = collect(['/login'])->merge($slugs->map(fn ($s) => "/agendar/{$s}"))
            ->map(fn ($path) => '  <url><loc>'.e($base.$path).'</loc></url>')->implode("\n");

        return response("<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n{$urls}\n</urlset>\n")
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    /** Arquivo de verificação do Google (googleXXXX.html), só se for o cadastrado para este domínio. */
    public function googleFile(Request $request, string $code): Response
    {
        $file = "google{$code}.html";
        abort_unless(($this->config($request)['verifications']['google_file'] ?? null) === $file, 404);

        return response("google-site-verification: {$file}")->header('Content-Type', 'text/html; charset=UTF-8');
    }

    public function bing(Request $request): Response
    {
        $code = $this->config($request)['verifications']['bing'] ?? null;
        abort_if($code === null, 404);

        return response("<?xml version=\"1.0\"?>\n<users>\n  <user>".e($code)."</user>\n</users>\n")->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    private function reseller(Request $request): ?string
    {
        return DB::selectOne('SELECT erp_resolve_domain(?) AS id', [$request->getHost()])?->id;
    }

    /** @return array{tags: array<string, string>, verifications: array<string, string>, consent: array<string, string>} */
    private function config(Request $request): array
    {
        return $this->marketing->public($this->reseller($request), null);
    }
}
