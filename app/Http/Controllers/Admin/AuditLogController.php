<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Admin\Services\AuditLogPresenter;
use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The staff action log: every AuditEvent, newest first, with a few
 * allowlisted filters. Needs audit.view. Read-only by construction -
 * AuditEvent itself refuses updates and deletes.
 */
final class AuditLogController extends Controller
{
    private const int PER_PAGE = 50;

    public function __construct(
        private readonly AuditLogPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        $action = (string) $request->query('action', '');
        $action = array_key_exists($action, AuditLogPresenter::actionOptions()) ? $action : '';
        $entity = (string) $request->query('entity', '');
        $entity = array_key_exists($entity, AuditLogPresenter::entityOptions()) ? $entity : '';
        $actor = mb_substr(trim((string) $request->query('actor', '')), 0, 100);
        $from = self::date($request->query('from'));
        $to = self::date($request->query('to'));

        $query = AuditEvent::query()->with('actor:id,name,email');

        if ($action !== '') {
            $query->where('action', $action);
        }

        if ($entity !== '') {
            $query->where('entity_type', $entity);
        }

        if ($actor !== '') {
            $like = '%'.$actor.'%';
            $query->whereHas('actor', fn ($q) => $q->where('email', 'like', $like)->orWhere('name', 'like', $like));
        }

        if ($from !== null) {
            $query->where('created_at', '>=', $from->copy()->startOfDay());
        }

        if ($to !== null) {
            $query->where('created_at', '<=', $to->copy()->endOfDay());
        }

        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('admin/audit/index', [
            'events' => $this->presenter->present($page->getCollection()),
            'pagination' => [
                'currentPage' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'total' => $page->total(),
                'previousUrl' => $page->previousPageUrl(),
                'nextUrl' => $page->nextPageUrl(),
            ],
            'filters' => [
                'action' => $action,
                'entity' => $entity,
                'actor' => $actor,
                'from' => $from?->toDateString() ?? '',
                'to' => $to?->toDateString() ?? '',
            ],
            'actionOptions' => AuditLogPresenter::actionOptions(),
            'entityOptions' => AuditLogPresenter::entityOptions(),
        ]);
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = Carbon::createFromFormat('!Y-m-d', $value, 'UTC');

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
