<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\UserConsent;
use App\Support\EligibilityAssessor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lets a signed-in user accept the current version of any required legal
 * document they haven't accepted yet - for example after the terms are
 * updated, or for an account made before the documents were published.
 *
 * Which documents are pending, and which version gets recorded, always
 * come from the server (EligibilityAssessor and config('legal')), never
 * from the request: the form only sends one "I agree" checkbox.
 */
class LegalAcceptanceController extends Controller
{
    public const METHOD = 'acceptance_page';

    public function __construct(
        private readonly EligibilityAssessor $eligibilityAssessor,
    ) {}

    public function show(Request $request): Response
    {
        return Inertia::render('account/legal-acceptance', [
            'documents' => $this->pendingDocuments($request),
            'status' => $request->session()->get('status'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(
            ['accept' => ['accepted']],
            ['accept.accepted' => 'Tick the box to accept the updated documents.'],
        );

        $user = $request->user();

        DB::transaction(function () use ($user): void {
            // Worked out again here rather than trusted from the page, so a
            // document published or changed since the page loaded is still
            // recorded at its current version, and nothing is recorded twice.
            foreach ($this->eligibilityAssessor->missingRequiredConsentDocuments($user) as $document) {
                UserConsent::recordAcceptance($user, $document, self::METHOD);
            }
        });

        return redirect()->route('legal.acceptance.show')->with('status', 'legal-accepted');
    }

    /**
     * @return array<int, array{slug: string, title: string, version: string}>
     */
    private function pendingDocuments(Request $request): array
    {
        return array_map(
            fn (string $slug): array => [
                'slug' => $slug,
                'title' => (string) config("legal.documents.{$slug}.title"),
                'version' => (string) config("legal.documents.{$slug}.version"),
            ],
            $this->eligibilityAssessor->missingRequiredConsentDocuments($request->user()),
        );
    }
}
