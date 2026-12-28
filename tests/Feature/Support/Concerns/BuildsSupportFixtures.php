<?php

declare(strict_types=1);

namespace Tests\Feature\Support\Concerns;

use App\Domain\Support\Models\SupportTicket;
use App\Domain\Support\Services\SupportService;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;

/**
 * Shared builders for support tests.
 */
trait BuildsSupportFixtures
{
    protected function configureSupport(): void
    {
        Config::set('support.max_open_per_user', 5);
        Config::set('support.max_new_per_day', 10);
        Config::set('support.max_message_length', 5000);
        Config::set('support.reopen_days', 7);
        Config::set('support.attachments.disk', 'local');
    }

    protected function supportUser(): User
    {
        $this->configureSupport();

        return User::factory()->create();
    }

    protected function supportStaff(string $role = 'support-agent'): User
    {
        $this->configureSupport();
        (new RolePermissionSeeder)->run();

        $staff = User::factory()->create();
        $staff->assignRole($role);

        return $staff;
    }

    protected function support(): SupportService
    {
        return app(SupportService::class);
    }

    protected function openTicket(User $user, string $category = 'other', string $subject = 'I need help', string $message = 'Something went wrong.'): SupportTicket
    {
        return $this->support()->open($user, $category, $subject, $message);
    }

    /**
     * A real 1x1 PNG, so the content sniffing in SupportService sees an
     * image without needing the GD extension.
     */
    protected function supportPng(string $name = 'screen.png'): UploadedFile
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        return UploadedFile::fake()->createWithContent($name, $png);
    }
}
