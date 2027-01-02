<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Admin\Exports\CsvExports;
use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV downloads for staff. The page lists only the exports the signed-in
 * staff member has the permission for, and each download checks that
 * permission again and writes an audit event (who, which export, which
 * dates), since exports carry personal data.
 */
final class ExportController extends Controller
{
    public function __construct(private readonly CsvExports $exports) {}

    public function index(Request $request): Response
    {
        $available = [];

        foreach (CsvExports::catalog() as $type => $export) {
            if ($request->user()->can($export['permission'])) {
                $available[] = ['type' => $type, 'label' => $export['label'], 'description' => $export['description']];
            }
        }

        return Inertia::render('admin/exports/index', [
            'exports' => $available,
            'maxRows' => CsvExports::MAX_ROWS,
        ]);
    }

    public function download(Request $request, string $type): StreamedResponse
    {
        abort_unless(CsvExports::exists($type), 404);
        abort_unless($request->user()->can(CsvExports::catalog()[$type]['permission']), 403);

        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $from = isset($validated['from']) ? Carbon::parse($validated['from'])->startOfDay() : null;
        $to = isset($validated['to']) ? Carbon::parse($validated['to'])->addDay()->startOfDay() : null;

        AuditEvent::record(
            actor: $request->user(),
            action: 'export.downloaded',
            entityType: 'export',
            entityId: null,
            before: [],
            after: ['export' => $type, 'from' => $from?->toDateString(), 'to' => $to?->copy()->subDay()->toDateString()],
            reason: 'CSV export downloaded.',
            entityKey: $type.':'.strtolower((string) Str::ulid()),
        );

        $filename = sprintf('ellipzo-%s-%s.csv', $type, Carbon::now()->format('Ymd-His'));

        return response()->streamDownload(function () use ($type, $from, $to): void {
            $out = fopen('php://output', 'wb');
            $this->exports->write($type, $from, $to, $out);
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
