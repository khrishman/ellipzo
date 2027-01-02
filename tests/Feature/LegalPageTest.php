<?php

use Illuminate\Support\Facades\Config;

test('a known legal document slug renders', function () {
    $response = $this->get('/legal/terms');

    $response->assertStatus(200);
    $response->assertInertia(
        fn ($page) => $page->component('legal/show')
            ->where('document.slug', 'terms')
    );
});

test('the other known legal document slug also renders', function () {
    $response = $this->get('/legal/privacy');

    $response->assertStatus(200);
    $response->assertInertia(fn ($page) => $page->component('legal/show')->where('document.slug', 'privacy'));
});

test('an unknown legal document slug returns 404', function () {
    $response = $this->get('/legal/does-not-exist');

    $response->assertStatus(404);
});

test('a legal document slug is never treated as a filesystem path', function () {
    // If the slug were ever interpolated into a file/view path, a
    // traversal-shaped slug would risk resolving outside the intended
    // directory instead of cleanly 404ing like any other unknown key.
    $response = $this->get('/legal/'.rawurlencode('../../../../etc/passwd'));

    $response->assertStatus(404);
});

test('both legal documents ship published at the current version', function () {
    $shipped = require config_path('legal.php');

    foreach (['terms' => '2026-12-29', 'privacy' => '2027-01-02'] as $slug => $version) {
        expect($shipped['documents'][$slug]['published'])->toBeTrue()
            ->and($shipped['documents'][$slug]['version'])->toBe($version);
    }
});

test('a published document sends its text, rendered from markdown', function () {
    Config::set('legal.documents.terms.published', true);

    $response = $this->get('/legal/terms');

    $response->assertInertia(
        fn ($page) => $page->where('document.published', true)
            ->where('document.body', fn ($body) => is_string($body)
                && str_contains($body, '<h2>1. Who we are</h2>')
                && str_contains($body, 'support@ellipzo.com'))
    );
});

test('the privacy policy table is rendered as a table', function () {
    Config::set('legal.documents.privacy.published', true);

    $response = $this->get('/legal/privacy');

    $response->assertInertia(
        fn ($page) => $page->where('document.body', fn ($body) => is_string($body) && str_contains($body, '<table>'))
    );
});

test('an unpublished document sends no text', function () {
    Config::set('legal.documents.terms.published', false);

    $response = $this->get('/legal/terms');

    $response->assertInertia(
        fn ($page) => $page->where('document.published', false)->where('document.body', null)
    );
});

test('the published legal texts have no placeholders left', function () {
    foreach (['terms', 'privacy'] as $slug) {
        $text = file_get_contents(resource_path("legal/{$slug}.md"));

        expect($text)->not->toContain('\\[')->not->toContain('[support email]');
    }
});
