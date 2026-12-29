<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class LegalController extends Controller
{
    /**
     * Show a legal document.
     *
     * The slug is only ever used after it has matched a key in
     * config('legal.documents') - an unknown slug 404s before anything
     * else happens - so the file path below is built from an allowlisted
     * key, never from free client input.
     *
     * A published document's text is read from resources/legal/{slug}.md
     * and rendered to HTML on the server. The markdown is ours (committed
     * to the repo), and raw HTML in it is stripped anyway, so the page
     * can show the result as-is. An unpublished document sends no body.
     */
    public function show(string $document): Response
    {
        $config = config("legal.documents.{$document}");

        if ($config === null) {
            abort(404);
        }

        $published = (bool) $config['published'];

        return Inertia::render('legal/show', [
            'document' => [
                'slug' => $document,
                'title' => $config['title'],
                'version' => $config['version'],
                'published' => $published,
                'body' => $published ? $this->renderBody($document) : null,
            ],
        ]);
    }

    private function renderBody(string $document): ?string
    {
        $path = resource_path("legal/{$document}.md");

        if (! is_file($path)) {
            return null;
        }

        return Str::markdown((string) file_get_contents($path), [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }
}
