<?php

namespace App\Http\Controllers;

use App\Services\Seo\PagePreviews;
use App\Services\Seo\Sitemap;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The two answers the player app can't give by itself: the list of pages for
 * search engines, and the title and picture a shared link shows in a chat.
 * The web server sends them here; people always get the app.
 */
class SearchAndSharingController extends Controller
{
    public function sitemap(Sitemap $sitemap): Response
    {
        return response($sitemap->xml(), Response::HTTP_OK, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=900',
        ]);
    }

    public function preview(Request $request, PagePreviews $previews, string $path = ''): Response
    {
        $token = $request->query('token');
        $card = $previews->for($path, is_string($token) ? $token : null);

        return response()->view('share.preview', $card ?? [
            'title' => 'Page not found | CourtFlex',
            'description' => "This page isn't on CourtFlex, or it isn't public.",
            'image' => null,
            'url' => null,
            'is_indexable' => false,
        ], $card === null ? Response::HTTP_NOT_FOUND : Response::HTTP_OK);
    }
}
