<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Delete the lead calls made by Renu Sisodiya and Vaibhav Vishwakarma, so they no
 * longer show in Lead Call History or on the lead pages.
 *
 *  - Only lead calls (lead_id set, not a Call Management call) whose agent
 *    (call_logs.user_id) is one of these two users.
 *  - Users are found by name (case and extra spaces ignored). If a name
 *    matches more than one user, the migration stops without deleting.
 *  - Every deleted row is first saved to
 *    storage/app/backups/deleted-lead-calls-renu-vaibhav-<time>.json; `migrate:rollback`
 *    puts them back from that file.
 */
return new class extends Migration
{
    private const AGENTS = ['Renu Sisodiya', 'Vaibhav Vishwakarma'];
    private const BACKUP_DIR = 'backups';
    private const BACKUP_PREFIX = 'deleted-lead-calls-renu-vaibhav-';

    public function up(): void
    {
        $userIds = [];
        foreach (self::AGENTS as $name) {
            $matches = DB::table('users')
                ->whereRaw("LOWER(TRIM(REPLACE(name, '  ', ' '))) = ?", [strtolower($name)])
                ->pluck('id');
            if ($matches->count() > 1) {
                throw new RuntimeException("More than one user is named \"{$name}\" (ids: {$matches->implode(', ')}). Nothing was deleted.");
            }
            if ($matches->isEmpty()) {
                echo "  No user named \"{$name}\" — skipped.\n";
                continue;
            }
            $userIds[$name] = (int) $matches->first();
        }
        if (! $userIds) {
            return;
        }

        $calls = DB::table('call_logs')
            ->whereIn('user_id', array_values($userIds))
            ->whereNotNull('lead_id')
            ->whereNull('call_management_entry_id');

        $rows = (clone $calls)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            echo "  No lead calls found for these users.\n";
            return;
        }

        $file = self::BACKUP_DIR.'/'.self::BACKUP_PREFIX.now()->format('Ymd-His').'.json';
        Storage::disk('local')->put($file, json_encode([
            'users' => $userIds,
            'deleted_at' => now()->toDateTimeString(),
            'rows' => $rows,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $deleted = DB::transaction(fn () => DB::table('call_logs')->whereIn('id', $rows->pluck('id'))->delete());

        foreach ($userIds as $name => $id) {
            echo "  {$name} (#{$id}): ".$rows->where('user_id', $id)->count()." lead calls deleted.\n";
        }
        echo "  Total {$deleted} deleted. Backup: storage/app/{$file}\n";
    }

    public function down(): void
    {
        $files = collect(Storage::disk('local')->files(self::BACKUP_DIR))
            ->filter(fn ($path) => str_starts_with(basename($path), self::BACKUP_PREFIX))
            ->sort()->values();
        if ($files->isEmpty()) {
            return;
        }

        $backup = json_decode(Storage::disk('local')->get($files->last()), true);
        $existing = DB::table('call_logs')->whereIn('id', collect($backup['rows'])->pluck('id'))->pluck('id')->all();
        collect($backup['rows'])
            ->reject(fn ($row) => in_array($row['id'], $existing))
            ->chunk(200)
            ->each(fn ($chunk) => DB::table('call_logs')->insert($chunk->values()->all()));
    }
};
