# Built-in upgrades

Use the administration update screen after taking a backup. The updater downloads
and verifies the release archive, stops new application work, and waits for active
requests and cron jobs before replacing application files. If work does not drain
within the wait limit, no files are extracted; retry once that work finishes.
Requests arriving during extraction receive the maintenance/retry response and
restart with a fresh bootstrap after the update. Cron can retry on its next run.
There is no routine requirement to stop cron, run SQL, reset payment claims or
manually purge support files between coordination-capable releases.

After extraction, a request running the newly installed code applies pending
configuration patches, database patches and additive schema synchronization before
normal application/session queries resume. The finalization screen retains its
review/completion step. A schema-sync failure keeps finalization pending and
maintenance enabled; correct the reported problem and retry finalization.
Interrupted patches are designed to resume on retry. This does not roll back a
partially extracted archive: restore a backup or replace the application files
with a complete verified release if extraction itself was interrupted.

Built-in upgrades require the PHP ZIP extension and write access to the application
root and selected bootstrap lock. The configured data directory must also be
writable for finalization state and its lock. Keep the selected bootstrap lock
and the finalization lock in place while application processes are running.

Every web, CLI and cron process must load the application bootstrap and share the
same lock storage with working advisory-lock semantics. Built-in coordination
does not cover direct database scripts or multi-node installations whose lock
files are independent. Those installations and manual file replacement require a
coordinated rollout appropriate to their infrastructure.

## Using the application-root bootstrap lock

On a writable installation, bootstrap selects `.update-runtime.lock` at the
application root automatically when it can hard-link the existing
`data/uploads/.update-runtime.lock` to it. Both paths then refer to the same file,
so older processes keep coordinating with the new release. Keep the legacy
name in place for compatibility. Bootstrap continues to use the legacy path
when the application root is read-only or the filesystem cannot create the
hard link. Both paths are independent of `path_data`.

The Docker runtime image leaves lock selection to bootstrap. If containers
with private application roots use a shared uploads volume for in-place
updates, mount the same volume in every web, CLI, cron and updater container.
If those processes cannot share a lock file, drain them and coordinate code
replacement through the deployment system.

To use a separate root lock on a fresh read-only application tree, provision
`.update-runtime.lock` and `.update-lock-location` as regular files before
mounting the tree read-only. For an existing installation, drain web, CLI,
cron and update processes before selecting a separate root lock. Give PHP read
access to the selected lock. Deploy replacement code through the deployment
system when the built-in updater cannot write the application tree.

To roll back to a release that only understands the legacy path after selecting
a separate root lock, drain processes and remove `.update-lock-location`.
Before starting that release, verify that PHP can open
`data/uploads/.update-runtime.lock` for reading and writing under the application
root. Restore the directory and lock file if needed.

Replacing the code with a new version still requires FOSSBilling update
finalization. Through completion, PHP must be able to back up and replace
`config.php` in its containing directory when enabling and restoring
maintenance mode. For an existing installation, omit `install/` from the
served replacement or keep it removable during finalization. If needed,
complete finalization in a writable phase before serving the read-only
release. In that phase, PHP needs write access to the deployment's
configuration, data directory, database and the paths under `themes/`
affected by theme migration.

## Recovering a missing bootstrap lock on shared hosting

Use your hosting control panel to pause site traffic and scheduled cron jobs.
Confirm all PHP requests, cron jobs and updater processes have stopped before
repairing lock storage. If you cannot verify this, ask your hosting provider.

In File Manager, enable hidden files and open the FOSSBilling directory
containing `index.php`. If the reported lock file exists, keep it in place and
ask your host to restore PHP access. For read-only code or shared lock storage
across servers, ask your host to restore that storage.

If the lock is missing on a writable, single-server installation, restore the
missing `data/uploads/` directory from the same release archive and give PHP
write access to it. If `data/` itself is missing, restore it with the access
rules shipped in the archive. Keep existing files in place. If the missing
file is the selected root `.update-runtime.lock`, remove
`.update-lock-location` after restoring the legacy directory. This lets
bootstrap use or create the legacy lock when the site starts again.

Leave `.update-lock` and `.update-extraction-pending` in place during this
procedure. If extraction was interrupted, follow the recovery procedure below.
Re-enable site traffic and check that the site loads before resuming cron.

## Transition from older releases

Request and cron coordination was merged into `0.8-next` in
[#4699](https://github.com/FOSSBilling/FOSSBilling/pull/4699). The complete Phase
B/C changes target `main` for 0.9.0. Install a published coordination-capable
maintenance release before moving to that release.

Processes already running code from an older release cannot join the new lock
protocol retroactively. During the first transition, let those processes finish;
use the installation's existing maintenance controls if necessary. Subsequent
built-in updates drain participating requests and cron automatically.

Historical SQL/config upgrade tests cover 0.7.2, 0.8.1 and 0.8.9 on MySQL/MariaDB,
including interruption and retry. Portable schema and concurrency tests also
exercise SQLite and PostgreSQL. Historical MySQL-only data transformations remain
MySQL/MariaDB-only; this upgrade does not provide cross-database conversion.

## Interrupted extraction recovery

Before changing application files, the updater records `.update-extraction-pending`
in the application root. It removes this marker only after extraction succeeds and
finalization state is saved. An exception or killed updater leaves the marker in
place; it does not expire. New web and cron requests stay blocked before Composer
loads, so they cannot execute a partially replaced release.

An archive rejected before any writes leaves the application available. After an
interrupted write, stop the updater and restore a complete verified release or
backup, then remove `.update-extraction-pending` before retrying finalization.
Do not clear this marker merely to bypass the recovery check. Release archives
must exclude it, alongside the transient update lock and other runtime state.
