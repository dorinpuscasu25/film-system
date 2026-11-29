<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\CmsPage;
use App\Models\Content;
use App\Models\HomePageSection;
use App\Models\Invitation;
use App\Models\MenuItem;
use App\Models\PlatformSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\Backups\BackupSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Incident triage: who can reach the admin panel and what changed recently.
 *
 *   php artisan security:audit --since=2026-11-20
 */
class SecurityAudit extends Command
{
    protected $signature = 'security:audit {--since= : Only show changes after this date (default: 14 days ago)}';

    protected $description = 'List admin-capable accounts and recently changed CMS, menus, home page, roles and backup settings';

    public function handle(BackupSettings $backups): int
    {
        $since = $this->option('since')
            ? CarbonImmutable::parse((string) $this->option('since'))
            : now()->subDays(14);

        $this->info("Changes since {$since->toDateTimeString()}");

        $this->newLine();
        $this->line('<options=bold>Accounts with admin panel access</>');
        $admins = User::query()
            ->with('roles')
            ->whereHas('roles', fn ($q) => $q->where('admin_panel_access', true)
                ->orWhereHas('permissions', fn ($p) => $p->where('code', 'admin.access')))
            ->orderBy('id')
            ->get();
        $this->table(['id', 'email', 'status', 'roles', 'created', 'last seen', 'tokens', 'must change pwd'], $admins->map(fn (User $u) => [
            $u->id,
            $u->email,
            $u->status,
            $u->roles->pluck('name')->implode(', '),
            $u->created_at?->toDateTimeString(),
            $u->last_seen_at?->toDateTimeString(),
            $u->apiTokens()->count(),
            $u->must_change_password ? 'yes' : 'no',
        ]));

        $this->line('<options=bold>Roles changed recently</>');
        $this->table(['id', 'name', 'admin access', 'updated'], Role::query()->where('updated_at', '>=', $since)->get()
            ->map(fn (Role $r) => [$r->id, $r->name, $r->admin_panel_access ? 'yes' : 'no', $r->updated_at?->toDateTimeString()]));

        $this->line('<options=bold>Invitations created recently</>');
        $this->table(['id', 'email', 'status', 'invited by', 'created'], Invitation::query()->where('created_at', '>=', $since)->get()
            ->map(fn (Invitation $i) => [$i->id, $i->email, $i->status, $i->invited_by, $i->created_at?->toDateTimeString()]));

        $this->line('<options=bold>CMS pages changed recently</>');
        $this->table(['id', 'slug', 'status', 'updated', 'has <script>/on*='], CmsPage::query()->where('updated_at', '>=', $since)->get()
            ->map(fn (CmsPage $p) => [
                $p->id,
                implode(' / ', array_filter($p->getTranslations('slug'))),
                $p->status,
                $p->updated_at?->toDateTimeString(),
                collect($p->getTranslations('content'))->contains(fn ($html) => preg_match('/<script|\son\w+\s*=|javascript:|<iframe/i', (string) $html) === 1) ? 'YES' : '',
            ]));

        $this->line('<options=bold>Menu items changed recently</>');
        $this->table(['id', 'menu', 'title', 'url', 'updated'], MenuItem::query()->where('updated_at', '>=', $since)->get()
            ->map(fn (MenuItem $m) => [$m->id, $m->menu_id, implode(' / ', array_filter($m->getTranslations('title'))), $m->url ?? '', $m->updated_at?->toDateTimeString()]));

        $this->line('<options=bold>Content / home sections changed recently</>');
        $this->table(['type', 'id', 'title', 'updated'], collect()
            ->merge(Content::query()->where('updated_at', '>=', $since)->limit(50)->get()
                ->map(fn (Content $c) => ['content', $c->id, $c->original_title, $c->updated_at?->toDateTimeString()]))
            ->merge(HomePageSection::query()->where('updated_at', '>=', $since)->get()
                ->map(fn (HomePageSection $s) => ['home section', $s->id, $s->name ?? '', $s->updated_at?->toDateTimeString()])));

        $this->line('<options=bold>Platform settings changed recently</>');
        $this->table(['key', 'updated'], PlatformSetting::query()->where('updated_at', '>=', $since)->get()
            ->map(fn (PlatformSetting $s) => [$s->key, $s->updated_at?->toDateTimeString()]));

        $remote = $backups->all()['remote'] ?? [];
        $config = $backups->rcloneConfig();
        $this->line('<options=bold>Backup remote</>');
        $this->table(['enabled', 'destination', 'rclone config', 'unsafe options'], [[
            ! empty($remote['enabled']) ? 'yes' : 'no',
            $remote['destination'] ?? '',
            $config !== null ? 'set' : 'none',
            $config !== null ? (BackupSettings::unsafeRcloneConfigReason($config) ?? '') : '',
        ]]);

        $this->line('<options=bold>Sensitive audit log events</>');
        $this->table(['when', 'user', 'action', 'entity', 'ip'], AuditLog::query()
            ->where('created_at', '>=', $since)
            ->where(fn ($q) => $q->where('action', 'like', 'user.%')
                ->orWhere('action', 'like', 'role%')
                ->orWhere('action', 'like', 'backup%')
                ->orWhere('action', 'like', 'auth.%')
                ->orWhere('action', 'like', 'cms%')
                ->orWhere('action', 'like', 'menu%'))
            ->latest('id')
            ->limit(200)
            ->get()
            ->map(fn (AuditLog $l) => [$l->created_at?->toDateTimeString(), $l->user_id, $l->action, "{$l->entity_type}#{$l->entity_id}", $l->ip_address]));

        return self::SUCCESS;
    }
}
