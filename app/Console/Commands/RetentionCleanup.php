<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\ProcessDeliveryNoteJob;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Permanently deletes database records older than the configured retention
 * period (config: delivery_note_processor.retention_days, default 30).
 *
 * Scope is the DATABASE ONLY:
 *   - documents on any disk or share are never read, moved or deleted;
 *   - the `users` and `migrations` tables are never written to;
 *   - all deletes are real SQL DELETEs through the query builder (no Eloquent
 *     models, so no model events/observers can fire), in small batches, one
 *     transaction per batch, with the eligibility condition re-applied inside
 *     the DELETE so a row that changed in the meantime is not removed;
 *   - foreign keys are never disabled; child rows (company_aliases) are
 *     deleted explicitly before their parent (company_identities).
 *
 * Log output contains counts only — never OCR text, file names or company names.
 */
class RetentionCleanup extends Command
{
    protected $signature = 'retention:cleanup
        {--dry-run : Only report what would be deleted; nothing is changed}';

    protected $description = 'Permanently delete database records older than the retention period (documents and users are never touched)';

    /** Rows per DELETE statement / transaction. */
    private const BATCH_SIZE = 500;

    private const LOCK_NAME = 'retention:cleanup';

    private const LOCK_SECONDS = 3600;

    /** Process statuses that may still belong to queued or running work. */
    private const ACTIVE_STATUSES = ['pending', 'running'];

    /** @var list<array{0:string,1:string,2:int,3:int|string,4:string}> */
    private array $report = [];

    public function handle(): int
    {
        // The console kernel may reuse this instance within one PHP process.
        $this->report = [];

        $days = (int)config('delivery_note_processor.retention_days');
        if ($days < 1) {
            $this->error("Invalid retention period ({$days} days). Set DATA_RETENTION_DAYS to 1 or more.");
            return self::FAILURE;
        }

        $dryRun = (bool)$this->option('dry-run');
        $now = Carbon::now();
        $cutoff = $now->copy()->subDays($days);
        $startedAt = microtime(true);

        $this->line(($dryRun ? 'DRY RUN — nothing will be changed.' : 'PERMANENT DELETION.'));
        $this->line("Retention period: {$days} days");
        $this->line('Cutoff:           ' . $cutoff->toIso8601String() . ' (records strictly older are eligible)');
        $this->newLine();

        $lock = $dryRun ? null : Cache::lock(self::LOCK_NAME, self::LOCK_SECONDS);
        if ($lock !== null && !$lock->get()) {
            $this->error('Another retention:cleanup run is in progress. Nothing was done.');
            Log::warning('retention:cleanup skipped: another run holds the lock');
            return self::FAILURE;
        }

        $error = null;

        try {
            $this->cleanProcesses($cutoff, $dryRun);
            // Preserve learned company names and OCR aliases permanently.
            // $this->cleanCompanies($cutoff, $dryRun);
            $this->cleanSimple('failed_jobs', 'id', 'older than cutoff (failed_at)', $dryRun,
                fn(Builder $q) => $q->where('failed_at', '<', $cutoff));
            $this->cleanJobBatches($cutoff, $dryRun);
            $this->cleanSimple('sessions', 'id', 'inactive since cutoff (last_activity)', $dryRun,
                fn(Builder $q) => $q->where('last_activity', '<', $cutoff->getTimestamp()));
            $this->cleanSimple('password_reset_tokens', 'email', 'older than cutoff (created_at)', $dryRun,
                fn(Builder $q) => $q->where('created_at', '<', $cutoff));
            $this->cleanSimple('cache', 'key', 'expired entries only (expiration < now)', $dryRun,
                fn(Builder $q) => $q->where('expiration', '<', $now->getTimestamp()));
            $this->cleanSimple('cache_locks', 'key', 'expired locks only (expiration < now)', $dryRun,
                fn(Builder $q) => $q->where('expiration', '<', $now->getTimestamp()));
            $this->reportJobs($cutoff);
            $this->reportPreserved('users', 'NEVER touched');
            $this->reportPreserved('migrations', 'NEVER touched (schema metadata)');
        } catch (Throwable $e) {
            $error = $e;
        } finally {
            $lock?->release();
        }

        $duration = round(microtime(true) - $startedAt, 2);
        $total = array_sum(array_map(fn(array $row): int => $row[2], $this->report));

        $this->table(
            ['Table', 'Policy', $dryRun ? 'Would delete' : 'Deleted', 'Kept / skipped', 'Note'],
            $this->report
        );
        $this->line(($dryRun ? 'Total that would be deleted: ' : 'Total deleted: ') . $total);
        $this->line("Duration: {$duration}s");

        $context = [
            'dry_run' => $dryRun,
            'retention_days' => $days,
            'cutoff' => $cutoff->toIso8601String(),
            'counts' => array_column($this->report, 2, 0),
            'skipped' => array_column($this->report, 3, 0),
            'total' => $total,
            'duration_seconds' => $duration,
        ];

        if ($error !== null) {
            $this->error('Status: FAILED — ' . get_class($error) . ': ' . Str::limit($error->getMessage(), 500));
            $this->error('Batches completed before the error are permanently deleted; a re-run continues safely.');
            Log::error('retention:cleanup failed', $context + [
                    'status' => 'failed',
                    'exception' => get_class($error),
                    'message' => Str::limit($error->getMessage(), 500),
                ]);

            return self::FAILURE;
        }

        $this->info('Status: SUCCESS');
        Log::info('retention:cleanup finished', $context + ['status' => 'success']);

        return self::SUCCESS;
    }

    /**
     * processes: one row per document incl. OCR text, extracted data, tokens
     * and errors. No other table references it, so a row is deleted on its own.
     *
     * finished/failed rows older than the cutoff are deleted. pending/running
     * rows older than the cutoff are deleted only when ABANDONED: not updated
     * for the whole retention period AND no queued job for them exists in the
     * queue backend. If the queue backend cannot be inspected, all of them are
     * kept and reported.
     */
    private function cleanProcesses(Carbon $cutoff, bool $dryRun): void
    {
        $queuedIds = $this->queuedProcessIds();

        $abandoned = function (Builder $q) use ($cutoff, $queuedIds): Builder {
            return $q->whereIn('status', self::ACTIVE_STATUSES)
                ->where('updated_at', '<', $cutoff)
                ->when($queuedIds !== [], fn(Builder $q) => $q->whereNotIn('id', $queuedIds ?? []));
        };

        $eligible = function (Builder $q) use ($cutoff, $queuedIds, $abandoned): Builder {
            return $q->where('created_at', '<', $cutoff)
                ->where(function (Builder $q) use ($queuedIds, $abandoned) {
                    $q->whereNotIn('status', self::ACTIVE_STATUSES);
                    if ($queuedIds !== null) {
                        $q->orWhere(fn(Builder $q) => $abandoned($q));
                    }
                });
        };

        $oldActive = DB::table('processes')
            ->where('created_at', '<', $cutoff)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->count();
        $abandonedCount = $queuedIds === null
            ? 0
            : $abandoned(DB::table('processes')->where('created_at', '<', $cutoff))->count();
        $kept = $oldActive - $abandonedCount;

        $count = $this->purge('processes', 'id', $eligible, $dryRun);

        $note = "incl. {$abandonedCount} abandoned pending/running";
        if ($kept > 0) {
            $note .= "; {$kept} pending/running kept as potentially active";
        }
        if ($queuedIds === null) {
            $note .= ' (queue backend not inspectable)';
        }

        $this->report[] = ['processes', 'created_at older than cutoff', $count, $kept, $note];
    }

    /**
     * company_identities + company_aliases: a company is deleted when it has
     * not been recognised (last_seen_at) for the whole retention period. Its
     * aliases are deleted explicitly first, inside the same transaction.
     * Identities with a NULL last_seen_at are never deleted (only reported).
     */
    private function cleanCompanies(Carbon $cutoff, bool $dryRun): void
    {
        $inactive = fn(Builder $q): Builder => $q
            ->whereNotNull('last_seen_at')
            ->where('last_seen_at', '<', $cutoff);

        $nullLastSeen = DB::table('company_identities')->whereNull('last_seen_at')->count();

        if ($dryRun) {
            $identities = $inactive(DB::table('company_identities'))->count();
            $aliases = DB::table('company_aliases')
                ->whereIn('company_identity_id', $inactive(DB::table('company_identities')->select('id')))
                ->count();
        } else {
            $identities = 0;
            $aliases = 0;

            do {
                $ids = $inactive(DB::table('company_identities'))
                    ->orderBy('id')->limit(self::BATCH_SIZE)->pluck('id')->all();

                if ($ids === []) {
                    break;
                }

                DB::transaction(function () use ($ids, $inactive, &$identities, &$aliases) {
                    // Re-check under a row lock: a company recognised since the
                    // select above has a fresh last_seen_at and is kept.
                    $confirmed = $inactive(DB::table('company_identities'))
                        ->whereIn('id', $ids)->lockForUpdate()->pluck('id')->all();

                    if ($confirmed === []) {
                        return;
                    }

                    $aliases += DB::table('company_aliases')->whereIn('company_identity_id', $confirmed)->delete();
                    $identities += DB::table('company_identities')->whereIn('id', $confirmed)->delete();
                });
            } while (count($ids) === self::BATCH_SIZE);
        }

        $this->report[] = [
            'company_identities',
            'last_seen_at older than cutoff',
            $identities,
            $nullLastSeen,
            $nullLastSeen > 0 ? "{$nullLastSeen} with NULL last_seen_at kept (needs decision)" : '',
        ];
        $this->report[] = ['company_aliases', 'aliases of deleted companies', $aliases, 0, 'deleted before their company'];
    }

    private function cleanJobBatches(Carbon $cutoff, bool $dryRun): void
    {
        if (!Schema::hasTable('job_batches')) {
            return;
        }

        $old = fn(Builder $q): Builder => $q->where('created_at', '<', $cutoff->getTimestamp());
        $count = $this->purge('job_batches', 'id', fn(Builder $q) => $old($q)
            ->where(fn(Builder $q) => $q->whereNotNull('finished_at')->orWhereNotNull('cancelled_at')), $dryRun);
        $unfinished = $old(DB::table('job_batches'))->whereNull('finished_at')->whereNull('cancelled_at')->count();

        $this->report[] = ['job_batches', 'finished/cancelled, older than cutoff', $count, $unfinished,
            $unfinished > 0 ? 'unfinished batches kept' : ''];
    }

    /**
     * jobs: queued work is never deleted. Old rows are only reported, because
     * whether they are abandoned cannot be decided safely from the table alone.
     */
    private function reportJobs(Carbon $cutoff): void
    {
        if (!Schema::hasTable('jobs')) {
            return;
        }

        $old = DB::table('jobs')->where('created_at', '<', $cutoff->getTimestamp())->count();

        $this->report[] = ['jobs', 'report only — never deleted', 0, $old,
            $old > 0 ? "{$old} queued job(s) older than cutoff: potentially abandoned, review manually" : ''];
    }

    private function reportPreserved(string $table, string $policy): void
    {
        if (Schema::hasTable($table)) {
            $this->report[] = [$table, $policy, 0, DB::table($table)->count(), 'preserved'];
        }
    }

    /**
     * @param Closure(Builder): Builder $scope
     */
    private function cleanSimple(string $table, string $key, string $policy, bool $dryRun, Closure $scope): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }

        $this->report[] = [$table, $policy, $this->purge($table, $key, $scope, $dryRun), 0, ''];
    }

    /**
     * Count (dry run) or delete in batches. Each DELETE re-applies $scope, so
     * a row that stopped being eligible since it was selected is not removed.
     *
     * @param Closure(Builder): Builder $scope
     */
    private function purge(string $table, string $key, Closure $scope, bool $dryRun): int
    {
        if ($dryRun) {
            return $scope(DB::table($table))->count();
        }

        $deleted = 0;

        do {
            $keys = $scope(DB::table($table))->orderBy($key)->limit(self::BATCH_SIZE)->pluck($key)->all();

            if ($keys === []) {
                break;
            }

            $deleted += DB::transaction(
                fn(): int => $scope(DB::table($table))->whereIn($key, $keys)->delete()
            );
        } while (count($keys) === self::BATCH_SIZE);

        return $deleted;
    }

    /**
     * Process ids referenced by ProcessDeliveryNoteJob payloads that are still
     * waiting in (or reserved by) the queue. Returns null when the queue
     * backend cannot be inspected — callers must then treat every
     * pending/running process as potentially active.
     *
     * @return list<int>|null
     */
    private function queuedProcessIds(): ?array
    {
        $connection = (string)config('queue.default');
        $config = (array)config("queue.connections.{$connection}", []);

        try {
            $payloads = match ($config['driver'] ?? null) {
                'sync', 'null' => [],
                'database' => DB::connection($config['connection'] ?? null)
                    ->table($config['table'] ?? 'jobs')
                    ->pluck('payload')->all(),
                'redis' => $this->redisPayloads($config),
                default => null,
            };
        } catch (Throwable $e) {
            Log::warning('retention:cleanup could not inspect the queue; pending/running processes are kept', [
                'exception' => get_class($e),
            ]);

            return null;
        }

        if ($payloads === null) {
            return null;
        }

        $ids = [];
        foreach ($payloads as $payload) {
            $data = json_decode((string)$payload, true);

            if (($data['data']['commandName'] ?? null) !== ProcessDeliveryNoteJob::class) {
                continue;
            }

            if (preg_match('/"processId";i:(\d+);/', (string)($data['data']['command'] ?? ''), $m) === 1) {
                $ids[] = (int)$m[1];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Waiting, delayed and reserved payloads of the Redis queue(s) the
     * processing job is dispatched to ('default', see fileArrived()).
     *
     * @param array<string, mixed> $config
     * @return list<string>
     */
    private function redisPayloads(array $config): array
    {
        $redis = Redis::connection($config['connection'] ?? 'default');
        $payloads = [];

        foreach (array_unique(['default', (string)($config['queue'] ?? 'default')]) as $queue) {
            $key = "queues:{$queue}";
            array_push(
                $payloads,
                ...(array)$redis->lrange($key, 0, -1),
                ...(array)$redis->zrange("{$key}:delayed", 0, -1),
                ...(array)$redis->zrange("{$key}:reserved", 0, -1),
            );
        }

        return $payloads;
    }
}
