<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class HomeController extends Controller
{
    public function index()
    {
        return view("index");
    }

    public function robots()
    {
        $sitemapUrl = rtrim(config('app.url'), '/').'/sitemap.xml';

        return response("User-agent: *\nAllow: /\nSitemap: {$sitemapUrl}\n")
            ->header('Content-Type', 'text/plain; charset=UTF-8');
    }

    public function sitemap()
    {
        $baseUrl = rtrim(config('app.url'), '/');
        $locations = array_map(
            fn (string $path) => htmlspecialchars($baseUrl.$path, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
            ['/', '/book']
        );
        $entries = implode('', array_map(
            fn (string $location) => "<url><loc>{$location}</loc></url>",
            $locations
        ));
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .$entries
            .'</urlset>';

        return response($xml)->header('Content-Type', 'application/xml; charset=UTF-8');
    }
}
