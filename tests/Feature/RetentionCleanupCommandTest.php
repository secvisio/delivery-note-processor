<?php

declare(strict_types=1);

use App\Jobs\ProcessDeliveryNoteJob;
use App\Services\CompanyResolverService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

uses(Tests\TestCase::class, RefreshDatabase::class);

const RETENTION_SECRET_OCR = 'SECRET-OCR-CONTENT Musterstrasse 1';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-04 02:00:00'));
    config()->set('delivery_note_processor.retention_days', 30);
    config()->set('queue.default', 'sync');
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Insert a processes row with explicit timestamps (Eloquent would overwrite them). */
function retentionProcess(Carbon $createdAt, string $status = 'finished', ?Carbon $updatedAt = null, array $extra = []): int
{
    return (int)DB::table('processes')->insertGetId(array_merge([
        'source_file_path' => 'source/scan.pdf',
        'source_file_hash' => str_repeat('a', 64),
        'target_file_path' => 'target/firma_ls_1.pdf',
        'status' => $status,
        'company_name' => 'Firma',
        'ocr_result' => base64_encode(RETENTION_SECRET_OCR),
        'input_token' => 100,
        'output_token' => 20,
        'total_token' => 120,
        'created_at' => $createdAt,
        'updated_at' => $updatedAt ?? $createdAt,
    ], $extra));
}

function retentionCompany(?Carbon $lastSeen, ?Carbon $createdAt = null, int $aliases = 1): int
{
    $created = $createdAt ?? Carbon::now()->subDays(100);
    $id = (int)DB::table('company_identities')->insertGetId([
        'canonical_name' => 'Firma ' . uniqid(),
        'rename_slug' => 'firma',
        'normalized_canonical' => 'firma',
        'first_seen_at' => $created,
        'last_seen_at' => $lastSeen,
        'created_at' => $created,
        'updated_at' => $created,
    ]);

    for ($i = 0; $i < $aliases; $i++) {
        DB::table('company_aliases')->insert([
            'company_identity_id' => $id,
            'raw_name' => "Firma {$i}",
            'normalized_name' => "firma {$i}",
            'first_seen_at' => $created,
            'last_seen_at' => $lastSeen,
            'created_at' => $created,
            'updated_at' => $created,
        ]);
    }

    return $id;
}

function processExists(int $id): bool
{
    return DB::table('processes')->where('id', $id)->exists();
}

// ---------------------------------------------------------------- processes

it('permanently deletes processing records older than the retention period and keeps younger ones', function () {
    $old = retentionProcess(Carbon::now()->subDays(31));
    $oldFailed = retentionProcess(Carbon::now()->subDays(45), 'failed', null, ['failed_message' => 'boom']);
    $young = retentionProcess(Carbon::now()->subDays(29));

    $this->artisan('retention:cleanup')->assertSuccessful();

    expect(processExists($old))->toBeFalse()
        ->and(processExists($oldFailed))->toBeFalse()
        ->and(processExists($young))->toBeTrue()
        // a real DELETE: the row (incl. OCR text) is gone from the table itself
        ->and(DB::table('processes')->count())->toBe(1);
});

it('keeps a record exactly at the cutoff and deletes one a second older', function () {
    $atCutoff = retentionProcess(Carbon::now()->subDays(30));
    $justOlder = retentionProcess(Carbon::now()->subDays(30)->subSecond());

    $this->artisan('retention:cleanup')->assertSuccessful();

    expect(processExists($atCutoff))->toBeTrue()
        ->and(processExists($justOlder))->toBeFalse();
});

it('uses the configured retention period', function () {
    config()->set('delivery_note_processor.retention_days', 10);
    $eleven = retentionProcess(Carbon::now()->subDays(11));
    $nine = retentionProcess(Carbon::now()->subDays(9));

    $this->artisan('retention:cleanup')
        ->expectsOutputToContain('Retention period: 10 days')
        ->assertSuccessful();

    expect(processExists($eleven))->toBeFalse()
        ->and(processExists($nine))->toBeTrue();
});

it('refuses a retention period below one day', function () {
    config()->set('delivery_note_processor.retention_days', 0);
    $id = retentionProcess(Carbon::now()->subDays(1));

    $this->artisan('retention:cleanup')->assertFailed();

    expect(processExists($id))->toBeTrue();
});

it('deletes old pending/running records that are abandoned', function () {
    $stalePending = retentionProcess(Carbon::now()->subDays(40), 'pending');
    $staleRunning = retentionProcess(Carbon::now()->subDays(40), 'running');

    $this->artisan('retention:cleanup')
        ->expectsOutputToContain('incl. 2 abandoned pending/running')
        ->assertSuccessful();

    expect(processExists($stalePending))->toBeFalse()
        ->and(processExists($staleRunning))->toBeFalse();
});

it('keeps old pending/running records that were updated within the retention period', function () {
    $active = retentionProcess(Carbon::now()->subDays(40), 'running', Carbon::now()->subMinute());

    $this->artisan('retention:cleanup')
        ->expectsOutputToContain('1 pending/running kept as potentially active')
        ->assertSuccessful();

    expect(processExists($active))->toBeTrue();
});

it('keeps old pending records that still have a queued job (database queue)', function () {
    config()->set('queue.default', 'database');
    $queued = retentionProcess(Carbon::now()->subDays(40), 'pending');
    $abandoned = retentionProcess(Carbon::now()->subDays(40), 'pending');

    // A real payload, exactly as Laravel would queue it.
    DB::table('jobs')->insert([
        'queue' => 'default',
        'payload' => json_encode([
            'displayName' => ProcessDeliveryNoteJob::class,
            'data' => [
                'commandName' => ProcessDeliveryNoteJob::class,
                'command' => serialize(new ProcessDeliveryNoteJob($queued)),
            ],
        ]),
        'attempts' => 0,
        'available_at' => Carbon::now()->subDays(40)->getTimestamp(),
        'created_at' => Carbon::now()->subDays(40)->getTimestamp(),
    ]);

    $this->artisan('retention:cleanup')
        ->expectsOutputToContain('potentially abandoned, review manually')
        ->assertSuccessful();

    expect(processExists($queued))->toBeTrue()
        ->and(processExists($abandoned))->toBeFalse()
        // queued jobs are never deleted
        ->and(DB::table('jobs')->count())->toBe(1);
});

it('keeps all old pending/running records when the queue backend cannot be inspected', function () {
    config()->set('queue.default', 'sqs');
    $pending = retentionProcess(Carbon::now()->subDays(40), 'pending');
    $finished = retentionProcess(Carbon::now()->subDays(40));

    $this->artisan('retention:cleanup')
        ->expectsOutputToContain('queue backend not inspectable')
        ->assertSuccessful();

    expect(processExists($pending))->toBeTrue()
        ->and(processExists($finished))->toBeFalse();
});

// ---------------------------------------------------------------- companies

it('deletes companies not recognised within the retention period together with their aliases', function () {
    $inactive = retentionCompany(Carbon::now()->subDays(31), aliases: 3);
    $recent = retentionCompany(Carbon::now()->subDays(2), aliases: 2);
    // created long ago but recognised recently: kept
    $oldButActive = retentionCompany(Carbon::now()->subHour(), Carbon::now()->subDays(300));

    $this->artisan('retention:cleanup')->assertSuccessful();

    expect(DB::table('company_identities')->pluck('id')->all())->toEqualCanonicalizing([$recent, $oldButActive])
        ->and(DB::table('company_aliases')->where('company_identity_id', $inactive)->count())->toBe(0)
        ->and(DB::table('company_aliases')->count())->toBe(3);
});

it('keeps a company whose last_seen_at is exactly at the cutoff', function () {
    $id = retentionCompany(Carbon::now()->subDays(30));

    $this->artisan('retention:cleanup')->assertSuccessful();

    expect(DB::table('company_identities')->where('id', $id)->exists())->toBeTrue();
});

it('never deletes companies with a NULL last_seen_at and reports them', function () {
    $id = retentionCompany(null, Carbon::now()->subDays(400));

    $this->artisan('retention:cleanup')
        ->expectsOutputToContain('1 with NULL last_seen_at kept')
        ->assertSuccessful();

    expect(DB::table('company_identities')->where('id', $id)->exists())->toBeTrue()
        ->and(DB::table('company_aliases')->where('company_identity_id', $id)->count())->toBe(1);
});

it('leaves no orphaned aliases and passes the foreign key check', function () {
    retentionCompany(Carbon::now()->subDays(60), aliases: 4);
    retentionCompany(Carbon::now()->subDays(1), aliases: 2);

    $this->artisan('retention:cleanup')->assertSuccessful();

    $orphans = DB::table('company_aliases')
        ->leftJoin('company_identities', 'company_identities.id', '=', 'company_aliases.company_identity_id')
        ->whereNull('company_identities.id')
        ->count();

    expect($orphans)->toBe(0);

    if (DB::getDriverName() === 'sqlite') {
        expect(DB::select('PRAGMA foreign_key_check'))->toBe([])
            ->and((int)DB::selectOne('PRAGMA foreign_keys')->foreign_keys)->toBe(1);
    }
});

it('updates last_seen_at whenever an existing company is recognised again', function () {
    $resolver = new CompanyResolverService();
    $ocr = 'Lieferschein Nr. 4711 Musterbau GmbH Industriestrasse 5';

    Carbon::setTestNow(Carbon::parse('2026-11-01 10:00:00'));
    $slug = $resolver->resolve('Musterbau GmbH', 0.95, $ocr);
    expect($slug)->not->toBeNull();

    $identity = DB::table('company_identities')->first();
    expect(Carbon::parse($identity->last_seen_at)->equalTo(Carbon::parse('2026-11-01 10:00:00')))->toBeTrue();

    Carbon::setTestNow(Carbon::parse('2026-11-20 08:00:00'));
    expect($resolver->resolve('Musterbau GmbH', 0.95, $ocr))->toBe($slug);

    $identity = DB::table('company_identities')->first();
    $alias = DB::table('company_aliases')->first();

    expect(DB::table('company_identities')->count())->toBe(1)
        ->and(Carbon::parse($identity->last_seen_at)->equalTo(Carbon::parse('2026-11-20 08:00:00')))->toBeTrue()
        ->and(Carbon::parse($alias->last_seen_at)->equalTo(Carbon::parse('2026-11-20 08:00:00')))->toBeTrue()
        ->and((int)$alias->times_seen)->toBe(2);
});

// ------------------------------------------------- users & technical tables

it('never touches users, even very old ones, while deleting their old sessions', function () {
    $userId = DB::table('users')->insertGetId([
        'name' => 'Admin',
        'email' => 'admin@example.test',
        'password' => 'x',
        'created_at' => Carbon::now()->subYears(2),
        'updated_at' => Carbon::now()->subYears(2),
    ]);
    $before = (array)DB::table('users')->where('id', $userId)->first();

    DB::table('sessions')->insert([
        ['id' => 'old', 'user_id' => $userId, 'payload' => 'x', 'last_activity' => Carbon::now()->subDays(31)->getTimestamp()],
        ['id' => 'new', 'user_id' => $userId, 'payload' => 'x', 'last_activity' => Carbon::now()->subDay()->getTimestamp()],
    ]);

    $this->artisan('retention:cleanup')->assertSuccessful();

    expect((array)DB::table('users')->where('id', $userId)->first())->toBe($before)
        ->and(DB::table('users')->count())->toBe(1)
        ->and(DB::table('sessions')->pluck('id')->all())->toBe(['new']);
});

it('applies the technical table policies', function () {
    $now = Carbon::now()->getTimestamp();

    DB::table('cache')->insert([
        ['key' => 'expired', 'value' => 'x', 'expiration' => $now - 10],
        ['key' => 'live', 'value' => 'x', 'expiration' => $now + 3600],
    ]);
    DB::table('cache_locks')->insert([
        ['key' => 'expired-lock', 'owner' => 'a', 'expiration' => $now - 10],
        ['key' => 'live-lock', 'owner' => 'b', 'expiration' => $now + 600],
    ]);
    DB::table('failed_jobs')->insert([
        ['uuid' => 'old', 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'e', 'failed_at' => Carbon::now()->subDays(31)],
        ['uuid' => 'new', 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'e', 'failed_at' => Carbon::now()->subDays(3)],
    ]);
    DB::table('password_reset_tokens')->insert([
        ['email' => 'old@example.test', 'token' => 't', 'created_at' => Carbon::now()->subDays(31)],
        ['email' => 'new@example.test', 'token' => 't', 'created_at' => Carbon::now()->subMinutes(5)],
    ]);
    DB::table('job_batches')->insert([
        ['id' => 'done', 'name' => 'b', 'total_jobs' => 1, 'pending_jobs' => 0, 'failed_jobs' => 0, 'failed_job_ids' => '[]',
            'created_at' => Carbon::now()->subDays(40)->getTimestamp(), 'finished_at' => Carbon::now()->subDays(40)->getTimestamp()],
        ['id' => 'open', 'name' => 'b', 'total_jobs' => 1, 'pending_jobs' => 1, 'failed_jobs' => 0, 'failed_job_ids' => '[]',
            'created_at' => Carbon::now()->subDays(40)->getTimestamp(), 'finished_at' => null],
    ]);
    DB::table('jobs')->insert([
        'queue' => 'default', 'payload' => '{}', 'attempts' => 0,
        'available_at' => Carbon::now()->subDays(90)->getTimestamp(),
        'created_at' => Carbon::now()->subDays(90)->getTimestamp(),
    ]);
    $migrations = DB::table('migrations')->count();

    $this->artisan('retention:cleanup')->assertSuccessful();

    expect(DB::table('cache')->pluck('key')->all())->toBe(['live'])
        ->and(DB::table('cache_locks')->pluck('key')->all())->toBe(['live-lock'])
        ->and(DB::table('failed_jobs')->pluck('uuid')->all())->toBe(['new'])
        ->and(DB::table('password_reset_tokens')->pluck('email')->all())->toBe(['new@example.test'])
        ->and(DB::table('job_batches')->pluck('id')->all())->toBe(['open'])
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('migrations')->count())->toBe($migrations)->toBeGreaterThan(0);
});

// ------------------------------------------------------------------ files

it('never touches any document file', function () {
    $disk = Storage::fake(config('delivery_note_processor.delivery_notes_disk'));
    $files = [
        'source/scan.pdf',
        'target/firma_ls_1.pdf',
        'Nicht zugeordnet/xxxxxx_xxxxxx_1.pdf',
        'Produktionsaufträge/pa_1.pdf',
        'Frachtbriefe/Rhenus/fb_1.pdf',
    ];
    foreach ($files as $file) {
        $disk->put($file, 'document bytes');
    }
    retentionProcess(Carbon::now()->subDays(60), 'finished', null, ['source_file_path' => 'source/scan.pdf']);

    $this->artisan('retention:cleanup')->assertSuccessful();

    expect(DB::table('processes')->count())->toBe(0);
    foreach ($files as $file) {
        expect($disk->exists($file))->toBeTrue()
            ->and($disk->get($file))->toBe('document bytes');
    }
});

// ---------------------------------------------------- dry-run & execution

it('changes nothing in dry-run mode and reports what would be deleted', function () {
    retentionProcess(Carbon::now()->subDays(31));
    retentionProcess(Carbon::now()->subDays(31), 'running');
    retentionProcess(Carbon::now()->subDays(31), 'pending', Carbon::now());
    retentionProcess(Carbon::now()->subDays(5));
    retentionCompany(Carbon::now()->subDays(31), aliases: 2);
    retentionCompany(Carbon::now());

    $this->artisan('retention:cleanup', ['--dry-run' => true])
        ->expectsOutputToContain('DRY RUN')
        ->expectsOutputToContain('Cutoff:           2026-11-04T02:00:00')
        ->expectsOutputToContain('incl. 1 abandoned pending/running; 1 pending/running kept as potentially active')
        ->expectsOutputToContain('Total that would be deleted: 5') // 2 processes + 1 identity + 2 aliases
        ->assertSuccessful();

    expect(DB::table('processes')->count())->toBe(4)
        ->and(DB::table('company_identities')->count())->toBe(2)
        ->and(DB::table('company_aliases')->count())->toBe(3);
});

it('can be executed repeatedly without side effects', function () {
    retentionProcess(Carbon::now()->subDays(31));
    $young = retentionProcess(Carbon::now()->subDays(1));
    retentionCompany(Carbon::now()->subDays(31));

    $this->artisan('retention:cleanup')->expectsOutputToContain('Total deleted: 3')->assertSuccessful();
    $this->artisan('retention:cleanup')->expectsOutputToContain('Total deleted: 0')->assertSuccessful();

    expect(processExists($young))->toBeTrue();
});

it('refuses to run while another cleanup holds the lock', function () {
    $id = retentionProcess(Carbon::now()->subDays(31));
    $lock = Cache::lock('retention:cleanup', 60);
    $lock->get();

    $this->artisan('retention:cleanup')
        ->expectsOutputToContain('Another retention:cleanup run is in progress')
        ->assertFailed();

    expect(processExists($id))->toBeTrue();
    $lock->release();
});

it('logs counts only, never document contents', function () {
    Log::spy();
    retentionProcess(Carbon::now()->subDays(31));

    $this->artisan('retention:cleanup')->assertSuccessful();

    Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context): bool {
        $json = json_encode($context);

        return $message === 'retention:cleanup finished'
            && $context['counts']['processes'] === 1
            && !str_contains($json, 'SECRET-OCR')
            && !str_contains($json, 'Firma');
    })->once();
});

it('is scheduled nightly at 02:00 without overlapping and can be switched off', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn($e) => str_contains((string)$e->command, 'retention:cleanup'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 2 * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->filtersPass(app()))->toBeTrue();

    config()->set('delivery_note_processor.retention_schedule_enabled', false);
    expect($event->filtersPass(app()))->toBeFalse();
});
