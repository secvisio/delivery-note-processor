# Data retention — deployment and configuration guide (Ubuntu, no Docker)

This guide installs and activates the 30-day data-retention changes on the customer's Ubuntu production server. It
covers:

- OpenAI `store: false`;
- the `retention:cleanup` Artisan command and its nightly schedule;
- log rotation with `logrotate`.

It assumes **no prior knowledge of the server**. Work through the steps in order. Nothing in this guide was verified on
the production server by the developers: every server-specific value has to be determined in Step 1 and Step 2.

## Legend

| Marker              | Meaning                                                        |
|---------------------|----------------------------------------------------------------|
| 🔍 **READ-ONLY**    | Inspects only. Safe at any time.                               |
| ✏️ **MODIFIES**     | Changes server or application configuration. Reversible.       |
| ⚠️ **DELETES DATA** | Permanently deletes data. **Not reversible** without a backup. |
| `<PLACEHOLDER>`     | Must be replaced with the value found on the server.           |

## What this release changes

| Area         | Change                                                                                                                                                |
|--------------|-------------------------------------------------------------------------------------------------------------------------------------------------------|
| OpenAI       | All three agents (`FrachtbriefAgent`, `ProductionOrderAgent`, `DeliveryNoteAgent`) send `store: false` to the Responses API.                          |
| Database     | New command `php artisan retention:cleanup [--dry-run]`. It is scheduled daily at 02:00 (application timezone **UTC**, i.e. 03:00 CET / 04:00 CEST).  |
| Config       | New optional `.env` keys `DATA_RETENTION_DAYS` (default `30`) and `DATA_RETENTION_SCHEDULE_ENABLED` (default `true`).                                 |
| Schema       | **None.** No migrations, no new tables, no new indexes.                                                                                               |
| Dependencies | **None.** `composer.lock` is unchanged.                                                                                                               |
| Documents    | **Never touched.** This covers `storage/delivery-notes/**` and `/mnt/laufwerk/**`. The command contains no file operations at all.                    |
| Backups      | **Not touched.** Retention applies to the live database only. Existing backups still contain the old records until your backup rotation removes them. |

---

## Step 0 — Shell variables used in this guide

Set these after Step 1 has told you the real values. The commands below use them.

```bash
APP_DIR=<APP_DIR>        # e.g. /var/www/delivery-note-processor
APP_USER=<APP_USER>      # e.g. www-data
APP_GROUP=<APP_GROUP>    # e.g. www-data
PHP_BIN=<PHP_BIN>        # e.g. /usr/bin/php or /usr/bin/php8.3
art() { (cd "$APP_DIR" && sudo -u "$APP_USER" "$PHP_BIN" artisan "$@"); }
```

- `art …` runs Artisan **as the application user**.
- Never run Artisan as root. Root-owned files in `storage/` break logging and caching for the application.

---

## Step 1 — Production environment inspection (🔍 read-only)

### 1.1 Application directory

```bash
sudo supervisorctl status
sudo grep -rn "artisan" /etc/supervisor/conf.d/ 2>/dev/null
ps -eo user,pid,cmd | grep -E "artisan (horizon|queue)|inotifywait|watch-delivery" | grep -v grep
sudo grep -rn "root " /etc/nginx/sites-enabled/ 2>/dev/null
```

**Expected:** an absolute path appears in the Supervisor `command=` lines and in the nginx `root …/public;` line. The
application directory is that path without `/public`.

**Check:**

```bash
ls -l <APP_DIR>/artisan <APP_DIR>/.env
```

Both files must exist.

**If there is no Supervisor and no nginx entry:** search with
`sudo find / -name artisan -path "*delivery*" 2>/dev/null`.

### 1.2 Currently deployed version

```bash
git -C "$APP_DIR" log -1 --format='%h %ci %s'
git -C "$APP_DIR" status --short
```

**Expected:** the commit that is currently deployed, and an empty `status` output.

**If `status` lists modified files,** someone changed code on the server. Do not deploy over it. Clarify first.

**If this is not a Git checkout,** note how the application was deployed (copy, archive, …) and use the same method in
Step 3.

### 1.3 PHP version and executable

```bash
which -a php; ls -1 /usr/bin/php* 2>/dev/null
sudo grep -rhn "command=" /etc/supervisor/conf.d/ | grep -o '/[^ ]*php[0-9.]*' | sort -u
"$PHP_BIN" -v
"$PHP_BIN" -m | grep -iE "pdo_mysql|redis"
ls /run/php/ 2>/dev/null          # PHP-FPM sockets reveal the FPM version
```

**Expected:**

- Laravel 12 requires PHP ≥ 8.2.
- `pdo_mysql` must be listed.
- `PHP_BIN` must be **the same binary Supervisor uses** for Horizon.

**If several PHP versions exist,** use the one that matches the PHP-FPM version and the Supervisor `command=`.

### 1.4 Operating-system user

```bash
ps -eo user,cmd | grep -E "php-fpm: pool|artisan horizon" | grep -v grep
stat -c '%U:%G %a %n' "$APP_DIR/storage" "$APP_DIR/storage/logs" "$APP_DIR"/storage/logs/* 2>/dev/null
```

**Expected:** the FPM pool user, the Horizon user and the owner of `storage/logs` are the same user, typically
`www-data`. That user is `<APP_USER>`.

**If files in `storage/logs` are owned by `root`,** see Step 9. Supervisor-captured logs are written by root; everything
else must belong to `<APP_USER>`.

### 1.5 Supervisor, Horizon and watcher

```bash
sudo supervisorctl status
ls -l /etc/supervisor/conf.d/
sudo grep -nE "^\[program|command=|user=|logfile|redirect_stderr|environment=" /etc/supervisor/conf.d/*.conf
pgrep -af inotifywait
art horizon:status
```

**Expected:**

- Programs for Horizon and the document watcher (`watch-delivery.sh` / `inotifywait`) show `RUNNING`.
- `horizon:status` prints `Horizon is running.`

**Write down** every `stdout_logfile` / `stderr_logfile` path. You will need them in Step 9.

### 1.6 Existing cron jobs

```bash
sudo crontab -l -u "$APP_USER" 2>&1
sudo crontab -l 2>&1
ls -l /etc/cron.d/
sudo grep -rn "artisan" /etc/crontab /etc/cron.d /var/spool/cron/crontabs 2>/dev/null
```

**Expected:** at most one line containing `schedule:run` for this application. It is quite possible that there is none,
because the scheduler was never needed before.

**If there are two or more** `schedule:run` lines for this application, every scheduled task runs twice. Fix this in
Step 8.

### 1.7 Laravel overview

```bash
art about --only=environment,cache,drivers
ls -l "$APP_DIR/bootstrap/cache/config.php" 2>/dev/null && echo "CONFIG IS CACHED" || echo "config not cached"
```

**Expected:** `Environment: production` and `Database: mysql`. Note the **Queue** driver (probably `redis`), the
**Cache** driver, and whether the configuration is cached. Step 3 depends on it.

---

## Step 2 — MySQL database verification (🔍 read-only)

> **Never** run `art config:show database` or `art config:show database.connections.mysql`. They print the **password**.
> Use only the narrow keys shown below.

### 2.1 Effective Laravel database configuration

```bash
art config:show database.default
art config:show database.connections.mysql.host
art config:show database.connections.mysql.port
art config:show database.connections.mysql.database
```

**Expected:** `mysql`, then a hostname, the port (usually `3306`), and the database name.

**If `database.default` is not `mysql`,** stop. This guide assumes MySQL.

### 2.2 MySQL version, host, data directory and connection test

```bash
art tinker --execute='print_r(DB::selectOne("SELECT VERSION() AS version, @@hostname AS server_host, @@datadir AS datadir, DATABASE() AS db, @@time_zone AS tz"));'
```

**Expected:** MySQL ≥ 5.7 or MariaDB ≥ 10.3, the server hostname, the data directory (for example `/var/lib/mysql/`),
and the database name from 2.1.

**If you see `SQLSTATE[HY000] [2002]` or `[1045]`,** see Step 11 (database connection errors).

### 2.3 Local or separate server?

```bash
art config:show database.connections.mysql.host
systemctl is-active mysql mariadb 2>/dev/null
sudo ss -ltnp | grep -E ':3306\b'
```

**Interpretation:**

| Situation                                                                                                       | Meaning                                                                |
|-----------------------------------------------------------------------------------------------------------------|------------------------------------------------------------------------|
| Host is `127.0.0.1`, `localhost` or a socket, `mysql`/`mariadb` is `active`, and port 3306 is listening locally | **Local** server                                                       |
| Otherwise                                                                                                       | **Separate** server. The data directory from 2.2 is on *that* machine. |

On a local server you can also run `sudo grep -rn "^datadir" /etc/mysql/`.

### 2.4 Tables, sizes, foreign keys, indexes

```bash
art migrate:status
art tinker --execute='print_r(DB::select("SELECT table_name, table_rows, ROUND((data_length+index_length)/1024/1024,1) AS mb FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY table_name"));'
art tinker --execute='print_r(DB::select("SELECT constraint_name, table_name, referenced_table_name, delete_rule FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()"));'
art db:table processes
art db:table company_identities
art db:table company_aliases
```

**Expected:**

- `migrate:status`: all 8 migrations `Ran`, none `Pending`.
- Tables:
  `cache, cache_locks, company_aliases, company_identities, failed_jobs, job_batches, jobs, migrations, password_reset_tokens, processes, sessions, users`.
- Exactly one foreign key: `company_aliases_company_identity_id_foreign`, from `company_aliases` to
  `company_identities`, `DELETE_RULE = CASCADE`.
- The relevant timestamp columns are `processes.created_at`, `processes.updated_at`, `processes.status` and
  `company_identities.last_seen_at`. They are **not indexed**, and that is acceptable (see below).

**If the foreign key is missing,** the cleanup still works: it deletes aliases explicitly before their company. Note it
and investigate separately.

**About indexes:**

- The cleanup selects candidate IDs, which is a non-locking read in InnoDB, and then deletes by primary key in batches
  of 500.
- Without an index on `created_at`, the selection scans the table. That is negligible for the expected size of a few
  thousand rows once the retention policy is active.
- **If `processes` has well over 1,000,000 rows,** tell the developers before the first run. An index migration may then
  be worthwhile.

### 2.5 Compatibility check

The retention command uses only standard SQL through Laravel's query builder: `SELECT`, `DELETE … WHERE id IN (…)`, and
`SELECT … FOR UPDATE`. It was tested against MySQL 8.4 and SQLite.

**Compatible if:** 2.1 shows `mysql`, 2.2 shows MySQL ≥ 5.7 / MariaDB ≥ 10.3, and 2.4 lists the tables above.

---

## Step 3 — Application deployment (✏️ modifies)

> **Database safety:**
> - This release contains **no migrations**. **Never** run `migrate:fresh`, `migrate:refresh`, `migrate:reset`,
    `migrate:rollback`, `db:wipe` or `db:seed` on production.
> - No database file or dump is part of the Git repository (`*.sqlite*` is git-ignored), so a code deployment cannot
    overwrite MySQL data.
> - **Note:** `.env.production` and `.env.development` **are tracked in Git.** This release does not change them. Do
    **not** copy either of them over the server's `.env`. The server's `.env` is the only configuration that counts.

> Backups are out of scope for this change. Make sure your regular backup ran successfully before Step 7.

### 3.1 Get the new code

Use the same method as the existing deployment (see 1.2). For a Git checkout:

```bash
cd "$APP_DIR"
sudo -u "$APP_USER" git fetch
sudo -u "$APP_USER" git log --oneline HEAD..origin/main   # review the incoming commits
sudo -u "$APP_USER" git diff --stat HEAD origin/main -- composer.lock database/migrations   # expected: no output
sudo -u "$APP_USER" git pull --ff-only
```

If the repository is owned by another user, run Git as that user.

### 3.2 Dependencies

`composer.lock` is unchanged. Running Composer is still safe and keeps the autoloader in sync with the new command
class:

```bash
cd "$APP_DIR" && sudo -u "$APP_USER" composer install --no-dev --optimize-autoloader --no-interaction
```

### 3.3 Migrations: none

```bash
art migrate:status
```

**Expected:** no `Pending` rows.

**If anything is Pending,** it is not from this release. Stop and clarify. Do **not** run `migrate`.

### 3.4 Environment configuration (✏️)

Inspect the current logging keys. These values are not secret:

```bash
sudo grep -nE '^(LOG_CHANNEL|LOG_STACK|LOG_DAILY_DAYS|LOG_LEVEL|DATA_RETENTION_[A-Z_]+)=' "$APP_DIR/.env"
```

Edit `.env` (for example `sudoedit "$APP_DIR/.env"`) and add or adjust:

```dotenv
DATA_RETENTION_DAYS=30
# Keep the nightly run OFF until the first manual run (Step 7) is done.
DATA_RETENTION_SCHEDULE_ENABLED=false
# One rotation mechanism only: logrotate manages laravel.log (Step 9).
LOG_CHANNEL=stack
LOG_STACK=single
```

**If `LOG_STACK=daily`** was set before, Laravel created `laravel-YYYY-MM-DD.log` files and deleted them itself after
`LOG_DAILY_DAYS` days (default 14). After switching to `single`, those old files are no longer managed. Step 9.8
explains how to remove them.

### 3.5 Configuration cache

```bash
if [ -f "$APP_DIR/bootstrap/cache/config.php" ]; then art config:cache; else art config:clear; fi
art config:show delivery_note_processor.retention_days                # expected: 30
art config:show delivery_note_processor.retention_schedule_enabled    # expected: false
```

**If the values are not as expected,** the cache is stale or the `.env` edit did not save. Re-check 3.4 and run 3.5
again.

### 3.6 Restart long-running processes

The agents run **inside the Horizon workers**, which keep the old code in memory until they restart.

```bash
art horizon:terminate            # Supervisor restarts Horizon automatically
sleep 10; art horizon:status     # expected: Horizon is running.
sudo supervisorctl status
```

- **The document watcher** does **not** need a restart. It starts a fresh `php artisan app:process-file` for every file.
- **PHP-FPM:** reload it only if OPcache does not revalidate timestamps. Check with
  `"$PHP_BIN" -i | grep validate_timestamps`. If it is `Off`, run `sudo systemctl reload php<VERSION>-fpm`. The web part
  does not call OpenAI, so this only matters for consistency.

### 3.7 Check the command and the schedule

```bash
art list retention          # expected: retention:cleanup
art schedule:list           # expected: 0 2 * * *  php artisan retention:cleanup … Next Due: …
```

`schedule:list` shows the entry even while it is disabled. The `DATA_RETENTION_SCHEDULE_ENABLED` switch is evaluated
when the task is due.

---

## Step 4 — OpenAI verification

### 4.1 Configuration in the deployed code (🔍)

```bash
grep -n "'store' => false" "$APP_DIR"/app/Neuron/*.php
```

**Expected:** exactly 3 lines, one each in `DeliveryNoteAgent.php`, `FrachtbriefAgent.php` and
`ProductionOrderAgent.php`.

**How it works:** the installed `neuron-core/neuron-ai` 2.10.2 adds `parameters` unchanged to the JSON body of
`POST /v1/responses` (`vendor/neuron-core/neuron-ai/src/Providers/OpenAI/Responses/HandleResponses.php`). The automated
test `tests/Unit/OpenAIStoreDisabledTest.php` asserts `"store": false` in the request body of all three agents.

### 4.2 Make sure the workers run the new code (🔍)

```bash
ps -eo lstart,cmd | grep "artisan horizon" | grep -v grep
```

**Expected:** the start time is after Step 3.6.

### 4.3 Controlled manual API test

This sends one tiny, synthetic request with no customer data. The API key is read into a shell variable and **never
printed**.

```bash
cd "$APP_DIR"
OPENAI_KEY=$(sudo -u "$APP_USER" grep -m1 '^NEURON_OPENAI_KEY=' .env | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//')
MODEL=$(sudo -u "$APP_USER" grep -m1 '^NEURON_OPENAI_MODEL=' .env | cut -d= -f2- | tr -d '"')
echo "model=$MODEL key_length=${#OPENAI_KEY}"     # expected: your model and a non-zero length

# a) Create a response with store=false, exactly like the application does now
RESP=$(curl -sS https://api.openai.com/v1/responses \
  -H "Authorization: Bearer $OPENAI_KEY" -H "Content-Type: application/json" \
  -d "{\"model\":\"$MODEL\",\"input\":\"Reply with the word OK.\",\"store\":false}")
RESP_ID=$(printf '%s' "$RESP" | "$PHP_BIN" -r '$r=json_decode(stream_get_contents(STDIN),true); echo $r["id"] ?? "";')
printf '%s' "$RESP" | "$PHP_BIN" -r '$r=json_decode(stream_get_contents(STDIN),true); echo "id=", $r["id"] ?? "-", " status=", $r["status"] ?? "-", " store=", var_export($r["store"] ?? null, true), " error=", $r["error"]["message"] ?? "-", "\n";'

# b) Try to retrieve it again
curl -sS -o /dev/null -w 'retrieve HTTP %{http_code}\n' \
  "https://api.openai.com/v1/responses/$RESP_ID" -H "Authorization: Bearer $OPENAI_KEY"

unset OPENAI_KEY RESP RESP_ID
```

**Expected:**

- (a) prints `status=completed store=false`.
- (b) prints `retrieve HTTP 404`. The response was not stored.

**If the result differs:**

| Result                     | Meaning                                                                                                                                       |
|----------------------------|-----------------------------------------------------------------------------------------------------------------------------------------------|
| (a) shows an error         | Key, model or network problem. See Step 11, "OpenAI request errors".                                                                          |
| (b) returns `200`          | The response **was** stored. Stop and inform the developers.                                                                                  |
| (b) returns `401` or `403` | The key is not allowed to read responses. The test is inconclusive. Repeat it with a key that has read access to *Responses*, or rely on 4.4. |

**Optional control test** (stores one synthetic response for a moment, then deletes it): repeat (a) with `"store":true`.
Retrieval should then return `200`. Then delete it:

```bash
curl -sS -X DELETE "https://api.openai.com/v1/responses/$RESP_ID" -H "Authorization: Bearer $OPENAI_KEY"
```

**Expected:** `"deleted": true`.

### 4.4 Application-level check

1. Process one test document (Step 10).
2. In the OpenAI dashboard, open **Logs** (Responses) for the project.
3. New requests from the application are expected **not** to appear as stored responses. This expectation is based on
   OpenAI's documentation; it was not verified by the developers.

### 4.5 Remaining provider-side limitations (document for the customer)

- **Historical responses cannot be actively deleted.** Their response IDs were never stored: the library discarded them,
  and they are not in the database or the logs. OpenAI offers no endpoint to list responses.
- **Their actual deletion cannot be verified by the application.** Historical responses are subject to OpenAI's default
  retention: per OpenAI's documentation, Responses are stored for 30 days by default.
- **`store: false` does not prevent abuse-monitoring retention.** OpenAI documents that abuse-monitoring logs may be
  retained for up to 30 days, longer where legally required. These logs cannot be deleted through the API. Only Zero
  Data Retention or Modified Abuse Monitoring, which require OpenAI's approval, change this.
- **This change does not eliminate all provider-side data storage,** and it is not on its own sufficient for GDPR
  compliance. The data processing agreement and transfer basis with OpenAI remain separate legal topics.

---

## Step 5 — Inspector.dev verification

### Background

- **When it is active:** `neuron-ai` automatically attaches Inspector.dev monitoring to every agent call **if the PHP
  variable `$_ENV['INSPECTOR_INGESTION_KEY']` is non-empty** in the process that runs the agent
  (`vendor/neuron-core/neuron-ai/src/Observability/Observable.php`). In this application, that process is the Horizon
  queue workers.
- **What it would send:** data goes to `https://ingest.inspector.dev`, including:
    - the agent class names and timings;
    - for each inference, the **message sent to OpenAI**, which contains the **full OCR text of the document**;
    - the **model's response**, which contains the extracted company names and document numbers.
- **Where the key comes from:**
    - From `.env` (Laravel loads `.env` into `$_ENV`) **when the configuration is not cached**.
    - When the configuration is cached, `.env` is not read at runtime. The variable then only takes effect if it is set
      in the real process environment, for example through a Supervisor `environment=` line, a systemd unit or a shell
      profile.

### 5.1 Checks (🔍)

None of these print the key.

```bash
# Is the library present? (expected: yes, it is a neuron-ai dependency, not by itself a sign of activity)
cd "$APP_DIR" && composer show inspector-apm/inspector-php 2>/dev/null | head -3

# Is a non-empty key in .env?  Output is only a count: 0 = no, 1 = yes
sudo grep -cE '^INSPECTOR_INGESTION_KEY=.+' "$APP_DIR/.env"

# Is it set for the Supervisor programs?  Count only.
sudo grep -c "INSPECTOR_INGESTION_KEY" /etc/supervisor/conf.d/*.conf

# Is it in the environment of the running Horizon processes?  Count only, per process.
for p in $(pgrep -f "artisan horizon"); do echo "pid $p: $(sudo tr '\0' '\n' < /proc/$p/environ | grep -c '^INSPECTOR_INGESTION_KEY=.')"; done

# Effective result inside Laravel, bootstrapped the same way as the workers
art tinker --execute='echo empty($_ENV["INSPECTOR_INGESTION_KEY"] ?? null) ? "Inspector monitoring: INACTIVE\n" : "Inspector monitoring: ACTIVE\n";'
```

### 5.2 Interpretation

| Result                            | Meaning                                                                                                                                                                                                                                                                                                                                 |
|-----------------------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| All counts `0` **and** `INACTIVE` | Inspector.dev is not used. Nothing to do.                                                                                                                                                                                                                                                                                               |
| Any count `1`, or `ACTIVE`        | Agent data, **including OCR text**, is or was sent to Inspector.dev. Decide with the customer whether this is intended (it must then be covered by a data processing agreement). If not, disable it (5.3). Data already sent stays at Inspector.dev and must be deleted in the Inspector.dev account. That is outside this application. |

### 5.3 Disable (✏️, only if not required)

1. Remove or comment out the `INSPECTOR_INGESTION_KEY=` line in `.env`. Also remove it from any Supervisor
   `environment=` line or systemd unit found in 5.1.
2. Apply the change:

```bash
if [ -f "$APP_DIR/bootstrap/cache/config.php" ]; then art config:cache; else art config:clear; fi
sudo supervisorctl reread && sudo supervisorctl update    # only if a Supervisor config was edited
art horizon:terminate
```

3. Repeat 5.1. **Expected:** `INACTIVE`.

**Consequence:** no more AI monitoring in the Inspector dashboard. Document processing is not affected.

---

## Step 6 — Manual database cleanup test (dry run, 🔍)

### 6.1 Record the document inventory before the cleanup (counts only)

```bash
sudo find "$APP_DIR/storage/delivery-notes" -type f | wc -l | tee /tmp/dnp-files-app-before.txt
sudo find /mnt/laufwerk/Lieferscheine "/mnt/laufwerk/Nicht zugeordnet" "/mnt/laufwerk/Produktionsaufträge" /mnt/laufwerk/Frachtbriefe -type f 2>/dev/null | wc -l | tee /tmp/dnp-files-share-before.txt
art tinker --execute='echo "users=", DB::table("users")->count(), "\n";' | tee /tmp/dnp-users-before.txt
```

### 6.2 Dry run

```bash
art retention:cleanup --dry-run
```

**Expected output (example):**

```
DRY RUN — nothing will be changed.
Retention period: 30 days
Cutoff:           2026-11-04T02:00:00+00:00 (records strictly older are eligible)

| Table                 | Policy                                  | Would delete | Kept / skipped | Note                                     |
| processes             | created_at older than cutoff            | 812          | 1              | incl. 3 abandoned pending/running; 1 pending/running kept as potentially active |
| company_identities    | last_seen_at older than cutoff          | 14           | 0              |                                          |
| company_aliases       | aliases of deleted companies            | 19           | 0              | deleted before their company             |
| failed_jobs           | older than cutoff (failed_at)           | 2            | 0              |                                          |
| job_batches           | finished/cancelled, older than cutoff   | 0            | 0              |                                          |
| sessions              | inactive since cutoff (last_activity)   | 5            | 0              |                                          |
| password_reset_tokens | older than cutoff (created_at)          | 0            | 0              |                                          |
| cache                 | expired entries only (expiration < now) | 0            | 0              |                                          |
| cache_locks           | expired locks only (expiration < now)   | 0            | 0              |                                          |
| jobs                  | report only — never deleted             | 0            | 0              |                                          |
| users                 | NEVER touched                           | 0            | 3              | preserved                                |
| migrations            | NEVER touched (schema metadata)         | 0            | 8              | preserved                                |
Total that would be deleted: 852
Duration: 0.21s
Status: SUCCESS
```

**What the rows mean:**

| Row                                              | Meaning                                                                                                                                                                                                                                                                                                                                                                                             |
|--------------------------------------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `processes`                                      | Documents processed before the cutoff, including their OCR text, extracted data, tokens and errors. *Abandoned* means `pending`/`running`, not updated for the whole retention period, and **no queued job** for them was found in the queue (Redis or database). *Kept as potentially active* means it is still referenced by a queued job, or was updated recently. These rows are never deleted. |
| `(queue backend not inspectable)`                | Redis/queue could not be read. All old `pending`/`running` rows are kept. Check Redis (Step 11).                                                                                                                                                                                                                                                                                                    |
| `company_identities` / `company_aliases`         | Companies **not recognised** in the last 30 days, and their aliases.                                                                                                                                                                                                                                                                                                                                |
| `… with NULL last_seen_at kept (needs decision)` | Companies without any recognition timestamp. The application itself always sets one, so such rows were created by hand. They are **never** deleted automatically. Report them to the developers.                                                                                                                                                                                                    |
| `jobs`                                           | Queued jobs are **never** deleted. A non-zero *Kept / skipped* value means jobs older than the cutoff exist in the database queue. Review them manually.                                                                                                                                                                                                                                            |

### 6.3 Review eligible records in detail (🔍, no document contents)

```bash
# processes by status
art tinker --execute='print_r(DB::table("processes")->where("created_at","<",now()->subDays(config("delivery_note_processor.retention_days")))->selectRaw("status, COUNT(*) AS n, MIN(created_at) AS oldest, MAX(created_at) AS newest")->groupBy("status")->get()->toArray());'

# old pending/running rows (candidates for "abandoned")
art tinker --execute='print_r(DB::table("processes")->where("created_at","<",now()->subDays(config("delivery_note_processor.retention_days")))->whereIn("status",["pending","running"])->get(["id","status","created_at","updated_at"])->toArray());'

# companies that would be deleted (name + last recognition)
art tinker --execute='print_r(DB::table("company_identities")->whereNotNull("last_seen_at")->where("last_seen_at","<",now()->subDays(config("delivery_note_processor.retention_days")))->orderBy("last_seen_at")->get(["id","canonical_name","last_seen_at","updated_at"])->toArray());'

# companies with NULL last_seen_at (never deleted)
art tinker --execute='print_r(DB::table("company_identities")->whereNull("last_seen_at")->get(["id","canonical_name","created_at"])->toArray());'
```

**Note on manually corrected companies.** A company renamed in the Companies screen keeps its old `last_seen_at`.
Editing it does **not** count as recognition. Under the approved policy, it is deleted together with its correction once
it has not been recognised for 30 days. If a listed company must be kept, inform the developers **before** Step 7.

### 6.4 Protected data

- `users` and `migrations` appear as *NEVER touched / preserved*. The command contains no statement for these tables.
- **Document files:** the command only issues SQL. It contains no file, storage or disk call:

```bash
grep -nE "Storage::|unlink|File::|rename\(|copy\(" "$APP_DIR/app/Console/Commands/RetentionCleanup.php"
```

**Expected:** no output.

Deletes use the query builder, so no Eloquent model events or observers run. The application has no observers anyway.

---

## Step 7 — First actual cleanup (⚠️ deletes data)

> ⚠️ **The deleted database records are permanently removed.** Rolling back the application code does **not** bring them
> back. Only a database backup taken **before** this step can, and backups are outside this change. Make sure the regular
> backup has run, and that the dry run (Step 6) was reviewed and approved.

Run it at a quiet time, when no scans are expected:

```bash
art retention:cleanup
```

**Expected:**

- The same table as in the dry run, with the column **Deleted**.
- `Total deleted: <n>`, the duration, and `Status: SUCCESS`.
- Exit code 0 (`echo $?`).
- A log entry with counts only:

```bash
grep "retention:cleanup" "$APP_DIR/storage/logs/laravel.log" | tail -1
```

**If `Status: FAILED` is shown,** see Step 11. Batches completed before the error stay deleted. A re-run continues
safely.

### 7.1 Verify the result in MySQL (🔍)

```bash
art tinker --execute='$c=now()->subDays(config("delivery_note_processor.retention_days"));
echo "old processes left:      ", DB::table("processes")->where("created_at","<",$c)->count(), " (only kept pending/running expected)\n";
echo "inactive companies left: ", DB::table("company_identities")->whereNotNull("last_seen_at")->where("last_seen_at","<",$c)->count(), " (expected 0)\n";
echo "orphaned aliases:        ", DB::table("company_aliases as a")->leftJoin("company_identities as i","i.id","=","a.company_identity_id")->whereNull("i.id")->count(), " (expected 0)\n";
echo "users:                   ", DB::table("users")->count(), "\n";'
cat /tmp/dnp-users-before.txt
art retention:cleanup --dry-run | tail -3      # expected: Total that would be deleted: 0 (or only rows that aged since)
```

### 7.2 Foreign-key integrity (🔍)

Re-run the foreign-key query from 2.4. **Expected:** the constraint still exists with `CASCADE`. The orphaned-aliases
count in 7.1 must be `0`. The command never disables foreign-key checks.

### 7.3 Documents still present (🔍)

```bash
sudo find "$APP_DIR/storage/delivery-notes" -type f | wc -l; cat /tmp/dnp-files-app-before.txt
sudo find /mnt/laufwerk/Lieferscheine "/mnt/laufwerk/Nicht zugeordnet" "/mnt/laufwerk/Produktionsaufträge" /mnt/laufwerk/Frachtbriefe -type f 2>/dev/null | wc -l; cat /tmp/dnp-files-share-before.txt
```

**Expected:** the counts are equal, or higher if new documents arrived in the meantime. They are never lower.

### 7.4 Visible effects for users

| Screen                  | Effect                                                                                                                                                                                                                        |
|-------------------------|-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| Dashboard (process log) | Shows only the last 30 days of processing. Older entries, including their OCR text and error details, are gone. The documents themselves stay in their folders and on `/mnt/laufwerk`, under their generated filenames.       |
| Companies / aliases     | Show only companies recognised within the last 30 days. A deleted company that reappears later is learned again from scratch. Its filename slug is then derived from the new raw name, so it can differ from the earlier one. |

---

## Step 8 — Laravel scheduler configuration (✏️)

### 8.1 Inspect

Use the findings from 1.6, then:

```bash
systemctl is-active cron; systemctl is-enabled cron     # expected: active / enabled
art schedule:list                                       # expected: the retention:cleanup entry at 0 2 * * *
```

### 8.2 Install the cron job (exactly one per application)

If 1.6 found **no** `schedule:run` line for this application, create `/etc/cron.d/delivery-note-processor`. The filename
must not contain dots. The file is owned by root, with mode 0644.

```bash
sudo tee /etc/cron.d/delivery-note-processor >/dev/null <<EOF
# Laravel scheduler for delivery-note-processor (runs retention:cleanup daily 02:00 UTC)
SHELL=/bin/bash
* * * * * $APP_USER cd $APP_DIR && $PHP_BIN artisan schedule:run >> /dev/null 2>&1
EOF
sudo chmod 0644 /etc/cron.d/delivery-note-processor
cat /etc/cron.d/delivery-note-processor     # check that the variables were expanded to real values
```

**If a `schedule:run` line already exists** (for example in `crontab -u $APP_USER`), keep that one and do **not** create
the file. Make sure it runs as `<APP_USER>`, uses `<PHP_BIN>`, and `cd`s into `<APP_DIR>`.

**Duplicates:** with two lines, every task would start twice. `withoutOverlapping()` and the command's own lock would
prevent parallel cleanups, but still keep **only one** line.

### 8.3 Enable the nightly cleanup

Set this in `.env`:

```dotenv
DATA_RETENTION_SCHEDULE_ENABLED=true
```

Then apply it:

```bash
if [ -f "$APP_DIR/bootstrap/cache/config.php" ]; then art config:cache; else art config:clear; fi
art config:show delivery_note_processor.retention_schedule_enabled     # expected: true
```

### 8.4 Verify

```bash
sudo grep -a "schedule:run" /var/log/syslog | tail -3      # or: journalctl -u cron --since "-5 min" | grep schedule:run
```

**Expected:** one `CRON[…]: (<APP_USER>) CMD (cd … artisan schedule:run …)` entry per minute.

The morning after the first scheduled run:

```bash
grep "retention:cleanup finished" "$APP_DIR/storage/logs/laravel.log" | tail -1
```

**Expected:** an entry with `"status":"success"` just after 02:00 UTC.

> Do **not** use `artisan schedule:test` or `schedule:run` by hand to "try" the scheduler at another time. They execute
> the **real** cleanup. To test the command itself, use the dry run.

---

## Step 9 — Logrotate configuration (✏️)

### 9.1 Application log inventory (🔍)

| Log                                          | Written by                                               | Location in the repository configuration                                                        | Find it on the server                                               |
|----------------------------------------------|----------------------------------------------------------|-------------------------------------------------------------------------------------------------|---------------------------------------------------------------------|
| Laravel application log                      | PHP-FPM, Horizon workers, artisan/cron (as `<APP_USER>`) | `<APP_DIR>/storage/logs/laravel.log` (`LOG_STACK=single`) or `laravel-YYYY-MM-DD.log` (`daily`) | `ls -la $APP_DIR/storage/logs/`                                     |
| Horizon console output                       | supervisord (as root), `redirect_stderr=true`            | `<APP_DIR>/storage/logs/horizon.log`                                                            | `stdout_logfile` of the Horizon program (1.5)                       |
| Watcher output / errors                      | supervisord (as root)                                    | `<APP_DIR>/storage/logs/watch.log`, `watch-error.log`                                           | `stdout_logfile`/`stderr_logfile` of the watcher program            |
| Programs without explicit log paths          | supervisord                                              | `/var/log/supervisor/<program>-stdout---supervisor-*.log` (`AUTO`)                              | `ls -la /var/log/supervisor/`                                       |
| Scheduler                                    | cron                                                     | No file: output goes to `/dev/null`. The result is logged to `laravel.log`.                     | –                                                                   |
| supervisord's own log, nginx, PHP-FPM, MySQL | System services                                          | `/var/log/...`                                                                                  | Governed by the system's own logrotate policy and not changed here. |

```bash
ls -la "$APP_DIR/storage/logs/" /var/log/supervisor/
sudo grep -nE "logfile" /etc/supervisor/conf.d/*.conf
cat /etc/logrotate.d/supervisor 2>/dev/null       # system policy for /var/log/supervisor/*.log, leave unchanged
```

### 9.2 Install and check logrotate

```bash
logrotate --version || sudo apt-get install -y logrotate
systemctl status logrotate.timer --no-pager 2>/dev/null || ls -l /etc/cron.daily/logrotate
```

**Expected:** logrotate ≥ 3.8 (needed for `su`), and an active daily `logrotate.timer` (or the `cron.daily` script).

### 9.3 Laravel: avoid a second rotation mechanism

`LOG_STACK=single` was set in Step 3.4. Laravel then writes only `laravel.log` and rotates nothing itself.

**Alternative:** keep Laravel's own `daily` channel with `LOG_DAILY_DAYS=30`, and **remove section A** from the
logrotate file. Never use both.

### 9.4 Supervisor: dedicated log directory, internal rotation off

**Why:**

- Supervisor rotates program logs by size by default (`*_logfile_maxbytes=50MB`, 10 backups). That would conflict with
  logrotate.
- Supervisor opens these files **as root**. Keeping root-owned files in the application-writable `storage/logs` would
  force logrotate to run as root in a directory a non-root user can write to, which is unsafe.

Create a root-owned directory:

```bash
sudo install -d -o root -g adm -m 0750 /var/log/delivery-note-processor
```

Edit the existing program sections in `/etc/supervisor/conf.d/<FILE>.conf`. Keep all other lines unchanged.

```ini
[program:horizon]                  ; <- your existing Horizon program name
; …existing command/user/autostart lines stay…
redirect_stderr = true
stdout_logfile = /var/log/delivery-note-processor/horizon.log
stdout_logfile_maxbytes = 0          ; 0 = Supervisor never rotates; logrotate does

[program:delivery-note-watcher]    ; <- your existing watcher program name
; …existing lines stay…
stdout_logfile = /var/log/delivery-note-processor/watch.log
stdout_logfile_maxbytes = 0
stderr_logfile = /var/log/delivery-note-processor/watch-error.log
stderr_logfile_maxbytes = 0
```

Apply the change. This **restarts** the changed programs:

```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl status            # expected: all RUNNING
date -u +"%F %T UTC" | tee /tmp/dnp-supervisor-restart.txt
ls -la /var/log/delivery-note-processor/
```

> **Watcher restart caveat:** files saved to the source folder *during* the few seconds the watcher is down produce no
> inotify event and are not processed automatically. Do this when no scans are expected. Afterwards, list any files that
> arrived around the restart:
>
> ```bash
> sudo find "$APP_DIR/storage/delivery-notes/source" -type f -newermt "$(date -d '-5 min' '+%F %T')"
> ```
>
> Check them in the dashboard. Process any missing file with `art app:process-file "<FILENAME>"`.

If more programs log to `/var/log/supervisor/…AUTO…` and belong to this application, give them explicit paths in the new
directory as well, and add them to section B of the logrotate file.

### 9.5 Install the logrotate configuration

The template is in the repository at `docs/deployment/logrotate/delivery-note-processor`.

```bash
sudo sed -e "s#<APP_DIR>#$APP_DIR#g" -e "s#<APP_USER>#$APP_USER#g" -e "s#<APP_GROUP>#$APP_GROUP#g" \
  "$APP_DIR/docs/deployment/logrotate/delivery-note-processor" | sudo tee /etc/logrotate.d/delivery-note-processor >/dev/null
sudo chown root:root /etc/logrotate.d/delivery-note-processor && sudo chmod 0644 /etc/logrotate.d/delivery-note-processor
grep -n "<" /etc/logrotate.d/delivery-note-processor     # expected: no output (no placeholders left)
cat /etc/logrotate.d/delivery-note-processor
```

**What the configuration does:**

- **Section A** (`laravel.log`) runs as `<APP_USER>`. **Section B** (Supervisor logs) runs as root.
- Both rotate daily, keep 30 rotations, enforce `maxage 30`, and gzip the rotated files (`delaycompress` keeps the
  newest rotation uncompressed for a day).
- Both use `copytruncate`. Horizon workers and the watcher keep their files open, so they continue logging without a
  restart.
- Only explicitly named files are listed, with **no wildcards**. Document folders cannot be matched.

### 9.6 Validate (🔍, the debug mode changes nothing)

```bash
sudo logrotate -d /etc/logrotate.d/delivery-note-processor
```

**Expected:** `considering log …` for every file, with no `error:` lines. On a first run it is normal to see
`log does not need rotating`.

| Error                                                          | Cause and fix                                   |
|----------------------------------------------------------------|-------------------------------------------------|
| `skipping … because parent directory has insecure permissions` | The `su` line in section A is missing or wrong. |
| `error: … No such file or directory`                           | A path is wrong. Fix it, or keep `missingok`.   |
| `unknown user`                                                 | `<APP_USER>` or `<APP_GROUP>` is wrong.         |

### 9.7 Controlled rotation test (✏️)

```bash
sudo logrotate -f -v /etc/logrotate.d/delivery-note-processor
ls -la "$APP_DIR/storage/logs/" /var/log/delivery-note-processor/
```

**Expected:**

- A `.1` file next to every log.
- The original files still exist and have size 0 (or small).
- The original owner is unchanged: `laravel.log` still belongs to `<APP_USER>`.

**Continued logging:**

```bash
art tinker --execute='Illuminate\Support\Facades\Log::info("logrotate test");'
tail -1 "$APP_DIR/storage/logs/laravel.log"                 # expected: … production.INFO: logrotate test
```

`horizon.log` and `watch.log` grow again when the next document is processed (Step 10).

**If a file stays at 0 bytes while its process is working,** see Step 11.

### 9.8 Existing historical logs (⚠️ deletes log files)

These files are **not** managed by the new configuration. Review them first; delete only after approval.

```bash
# Old daily Laravel files (only if LOG_STACK=daily was used before)
sudo find "$APP_DIR/storage/logs" -maxdepth 1 -type f -name 'laravel-*.log' -mtime +30 -printf '%TY-%Tm-%Td %s %p\n'
# Former Supervisor log files in storage/logs, no longer written after 9.4
sudo ls -la "$APP_DIR"/storage/logs/{horizon,watch,watch-error}.log* 2>/dev/null
# Former Supervisor AUTO logs of this application's programs
sudo ls -la /var/log/supervisor/
```

After review, delete what is older than 30 days, or the former Supervisor files that are no longer written:

```bash
sudo find "$APP_DIR/storage/logs" -maxdepth 1 -type f -name 'laravel-*.log' -mtime +30 -delete
sudo rm -i "$APP_DIR"/storage/logs/{horizon,watch,watch-error}.log      # only if 9.4 was done and they are no longer written
```

**Note:** the first rotation (9.7) moved the existing `laravel.log`, which may contain entries older than 30 days, to
`laravel.log.1`. It is removed automatically after 30 more days. To remove the old history immediately, delete that
`laravel.log.1` after the test rotation.

---

## Step 10 — Final verification (🔍, except the test upload)

| Check                          | Command or action                                                                       | Expected                                                                     |
|--------------------------------|-----------------------------------------------------------------------------------------|------------------------------------------------------------------------------|
| Application availability       | Open the dashboard URL in a browser                                                     | The dashboard loads                                                          |
| Document upload and processing | Upload a test document (or scan one)                                                    | A new dashboard entry, status `finished`                                     |
| Horizon                        | `art horizon:status`; `tail -5 /var/log/delivery-note-processor/horizon.log`            | `running`; job lines for the test document                                   |
| Watcher                        | `pgrep -af inotifywait`; `tail -5 /var/log/delivery-note-processor/watch.log`           | Process running; the test file appears if it went through the source folder  |
| Company recognition            | Process a document from a known company                                                 | Same filename slug as before; `last_seen_at` updated on the Companies screen |
| OpenAI                         | Step 4.1–4.3                                                                            | `store=false`; retrieve returns 404                                          |
| Retention configuration        | `art config:show delivery_note_processor.retention_days`                                | `30`                                                                         |
| Scheduled cleanup              | `art schedule:list`; the next morning `grep "retention:cleanup finished" …/laravel.log` | Listed; daily success entry                                                  |
| Log rotation                   | Next day: `ls -la …/storage/logs/ /var/log/delivery-note-processor/`                    | `.1` files and `.gz` files appear over time; never more than 30 rotations    |
| Document files                 | Repeat 7.3                                                                              | Counts not lower                                                             |

---

## Step 11 — Troubleshooting and rollback

| Problem                                                                                                | Diagnosis                                                                                                                                                                       | Fix                                                                                                                                                                                                                                           |
|--------------------------------------------------------------------------------------------------------|---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| **Database connection errors** (`SQLSTATE[HY000] [2002]` / `[1045]`)                                   | Run 2.1 and 2.2. Check `systemctl status mysql`.                                                                                                                                | `2002`: MySQL is not running or the host/port is wrong. `1045`: wrong credentials in `.env`; compare without printing them. After any `.env` change, run `config:cache` if the config is cached.                                              |
| **Foreign-key violation** during cleanup (`SQLSTATE[23000] … 1451`)                                    | Should not happen: aliases are deleted before their company, and foreign-key checks stay on. Occurs only if an unexpected table references `company_identities` or `processes`. | Run the foreign-key query from 2.4 and report the result to the developers. **Never** disable foreign-key checks. Batches already deleted stay deleted.                                                                                       |
| **Permission errors** (`Permission denied` on `storage/logs/laravel.log` or `storage/framework/cache`) | `stat -c '%U:%G %n' $APP_DIR/storage/logs/* $APP_DIR/storage/framework/cache`                                                                                                   | Cause is usually an Artisan command run as root. Fix with `sudo chown -R $APP_USER:$APP_GROUP $APP_DIR/storage $APP_DIR/bootstrap/cache`. Always use `art …`.                                                                                 |
| **Wrong PHP executable** (`Class "…" not found`, `could not find driver`, syntax errors)               | `$PHP_BIN -v` versus the FPM version; `$PHP_BIN -m \| grep pdo_mysql`                                                                                                           | Use the PHP binary from the Supervisor `command=` in `PHP_BIN` and in the cron line.                                                                                                                                                          |
| **Scheduler not running**                                                                              | `systemctl is-active cron`; the syslog check from 8.4; `cat /etc/cron.d/delivery-note-processor`                                                                                | Start cron with `sudo systemctl enable --now cron`. Fix the user, path or PHP in the cron line. The file must have mode 0644, be owned by root, and have no dot in its name. Check that `retention_schedule_enabled` is `true`.               |
| **Cleanup reports "Another retention:cleanup run is in progress"**                                     | A previous run is still active or crashed while holding the lock.                                                                                                               | The lock expires automatically after 1 hour. Check with `ps -ef \| grep retention:cleanup`.                                                                                                                                                   |
| **Logrotate permission errors**                                                                        | `sudo logrotate -d …`                                                                                                                                                           | See 9.6. Section A needs a correct `su`. Section B files must be in the root-owned directory.                                                                                                                                                 |
| **Process no longer writes its log after rotation**                                                    | `ls -la` shows 0 bytes while the process works                                                                                                                                  | Check that the section uses `copytruncate`. If a section was changed to `create`, restore `copytruncate`, or restart the process: `art horizon:terminate`, or `sudo supervisorctl restart <program>`.                                         |
| **OpenAI request errors** (dashboard shows failed documents with `400 … store …`, `401`, `429`)        | Check `failed_message` in the dashboard, and `grep -i openai $APP_DIR/storage/logs/laravel.log \| tail`                                                                         | `401`: invalid key. `429`: quota or rate limit. A `400` mentioning `store`: inform the developers. The emergency fallback is to revert the three `'store' => false` lines and restart Horizon. That restores OpenAI's default 30-day storage. |
| **Redis not reachable** (`queue backend not inspectable` in the cleanup output)                        | `redis-cli ping`, Horizon status                                                                                                                                                | Restore Redis. Until then, old `pending`/`running` rows are kept. That is safe.                                                                                                                                                               |

### Disable the automated cleanup (without affecting anything else)

1. Set `DATA_RETENTION_SCHEDULE_ENABLED=false` in `.env`.
2. Run `art config:cache` if the config is cached (otherwise nothing more is needed).
3. Check that `art config:show delivery_note_processor.retention_schedule_enabled` returns `false`.

The cron line can stay. Document processing, OpenAI, logging and the manual command are unaffected.

### Rollback of the code

Deploy the previous commit with your normal method, then run `config:cache` if used, and `art horizon:terminate`.

> ⚠️ **A code rollback does not restore deleted database records.** Only a database backup taken before the deletion
> contains them. Restoring such a backup would also bring back data the retention policy is meant to remove.

To roll back log rotation:

1. Remove `/etc/logrotate.d/delivery-note-processor`.
2. Restore the previous Supervisor log lines.
3. Run `supervisorctl reread && supervisorctl update`.

---

## Appendix — Retention policy per table

| Table                   | Policy                                                                                                                     | Basis                                                                         |
|-------------------------|----------------------------------------------------------------------------------------------------------------------------|-------------------------------------------------------------------------------|
| `processes`             | Deleted when `created_at` is older than the cutoff. `pending`/`running` rows are deleted only if abandoned (see Step 6.2). | Contains OCR text, extracted data, tokens and errors. No table references it. |
| `company_identities`    | Deleted when `last_seen_at` is older than the cutoff. Rows with `NULL` are kept and reported.                              | Approved policy. `last_seen_at` is updated on every recognition.              |
| `company_aliases`       | Deleted together with their company, explicitly before it, in one transaction.                                             | Foreign key with `ON DELETE CASCADE` exists as a safety net.                  |
| `failed_jobs`           | Deleted when `failed_at` is older than the cutoff.                                                                         | Payload and exception text may contain processing details.                    |
| `job_batches`           | Finished or cancelled batches older than the cutoff are deleted. Unfinished ones are kept and reported.                    | Not used by the application.                                                  |
| `sessions`              | Deleted when `last_activity` is older than the cutoff.                                                                     | No foreign key to `users`. Users are not affected.                            |
| `password_reset_tokens` | Deleted when `created_at` is older than the cutoff.                                                                        | Tokens expire after 60 minutes anyway.                                        |
| `cache`, `cache_locks`  | Only **expired** entries are deleted.                                                                                      | No creation timestamp exists. Live entries and locks must stay.               |
| `jobs`                  | **Never deleted.** Old rows are reported.                                                                                  | Deleting queued work would silently drop documents.                           |
| `users`                 | **Never touched.**                                                                                                         | Requirement.                                                                  |
| `migrations`            | **Never touched.**                                                                                                         | Schema metadata.                                                              |

Outside the database, the following are **not** affected:

- all documents (`storage/delivery-notes/**`, `/mnt/laufwerk/**`);
- database backups;
- Redis/Horizon data (Horizon trims itself: 60 minutes for completed jobs, 7 days for failed ones);
- data at OpenAI and Inspector.dev.
