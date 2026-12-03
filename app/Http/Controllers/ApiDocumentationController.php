<?php

namespace App\Http\Controllers;

use App\Services\ApiDocumentation\ApiDocumentationService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ApiDocumentationController extends Controller
{
    /**
     * Show the API documentation portal.
     */
    public function __invoke(Request $request, ApiDocumentationService $documentation): View
    {
        abort_unless(config('api-docs.enabled'), 404);

        $baseUrl = config('api-docs.base_url')
            ?: (app()->isProduction() ? config('app.url') : null)
            ?: $request->root();

        return view('api-docs.index', [
            'documentation' => $documentation->build((string) $baseUrl),
        ]);
    }
}
