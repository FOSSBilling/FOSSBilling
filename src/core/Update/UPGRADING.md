# Built-in upgrades

Back up the installation and start the update from the administration screen.
The updater verifies the archive and drains active web and cron work before
replacing files. If the drain times out, retry once active work finishes.
The next request applies configuration and database patches before normal
requests resume. If a patch fails, correct the reported problem and retry
finalization while maintenance mode remains active.

PHP needs write access to the application root, the selected bootstrap lock,
and the configured data directory. Every web, CLI, cron and updater process
must share the same lock storage for in-place updates. Keep the bootstrap and
finalization lock files in place while workers are running.

## Using the application-root bootstrap lock

Bootstrap automatically selects the root `.update-runtime.lock` when it can
hard-link it to `data/uploads/.update-runtime.lock` and open it. Both names
refer to the same file. Keep the legacy name for older processes and rollbacks.
If promotion fails, bootstrap keeps using the legacy path. Lock selection is
independent of `path_data`.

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

A replacement release still needs update finalization. Keep `install/`
removable or omit it from the served replacement. PHP must be able to replace
`config.php` in its containing directory, write to the data directory and
database, and modify files touched by upgrade patches. Complete finalization
in a writable phase if the served release is read-only.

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

Drain web, CLI, cron and update processes before upgrading from a version
that predates request and cron coordination. Later built-in upgrades drain
participating processes automatically. [Coordination backport](https://github.com/FOSSBilling/FOSSBilling/pull/4699)

## Interrupted extraction recovery

The updater writes `.update-extraction-pending` before replacing application
files. Once written, it blocks requests and cron until extraction succeeds
and finalization state is saved. The marker does not expire.

If extraction was interrupted, stop the updater and restore a complete
verified release or backup. Then remove `.update-extraction-pending`
and retry finalization. Release archives exclude lock and recovery files.
