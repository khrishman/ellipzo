<?php

declare(strict_types=1);

namespace App\Domain\Offerwall\Contracts;

use App\Domain\Offerwall\Data\OfferwallPostback;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * One outside offerwall (surveys, app installs, sign-up offers). Configured
 * in config/offerwalls.php; another provider only needs a new class.
 */
interface OfferwallProvider
{
    public function key(): string;

    public function label(): string;

    /**
     * Switched on, with its wall link and postback secret set.
     */
    public function isReady(): bool;

    /**
     * The offerwall page for this worker, or null when not ready.
     */
    public function wallUrl(User $user): ?string;

    /**
     * Reads a postback. Returns null unless it is correctly signed with
     * the postback secret and complete.
     */
    public function parsePostback(Request $request): ?OfferwallPostback;

    /**
     * The body the provider expects back when Ellipzo has handled (or
     * already handled) a postback.
     */
    public function acceptedResponse(): string;
}
