#!/usr/bin/env bash
# Run ON THE SERVER, from the prepared release folder (see DEPLOY_RULES.md):
#   bash ~/nankanadist_release/scripts/deploy/deploy.sh <full-tested-commit-hash>
# The release folder is a git checkout of the tested commit with
# `composer install --no-dev` already done. The site stays in maintenance
# mode at the end; bring it up yourself after checking.
# It keeps running if SSH drops. Do not start it again; check the last step with
#   tail ~/.nankana-deploy.status
# (DONE, FAILED, or a STEP with no live process = it was killed there).
set -euo pipefail
umask 077

APP="$HOME/nankanadist"
OLD="$HOME/nankanadist_old"
RELEASE="${RELEASE:-$HOME/nankanadist_release}"
WEB="$HOME/public_html"
BACKUPS="$HOME/nankana_backups"
CRON_LOCK="$HOME/.config/nankanadist/push-cron.lock"
PHP=/usr/local/bin/php
EXPECTED="${1:-}"
STATUS="$HOME/.nankana-deploy.status"
LOGS="$HOME/nankana_logs"

die() { echo "ERROR: $*" >&2; exit 1; }
# Only the run that holds the deploy lock writes the status file.
record() { printf '%s deploy pid=%s log=%s backup=%s | %s\n' "$(date '+%F %T')" "$$" "${NK_LOG:-}" "${BK:-}" "$*" >> "$STATUS"; }
step() { LAST="$*"; echo "==> $*"; record "STEP $*"; }

# ---- checks (nothing is changed yet) ----------------------------------------
[[ "$EXPECTED" =~ ^[0-9a-f]{40}$ ]] || die "pass the full 40-character tested commit hash"
for c in git rsync tar gzip mysqldump mysql flock crontab; do
    command -v "$c" >/dev/null || die "missing command: $c"
done
flock -n "$HOME/.nankana-deploy.lock" true ||
    die "a deploy or rollback is running; see: tail $STATUS"
[[ -d "$APP" && -f "$APP/.env" && -d "$WEB" ]] || die "live folders not found"
[[ -d "$RELEASE" && -f "$RELEASE/vendor/autoload.php" ]] || die "release folder or its vendor/ is missing"
[[ ! -e "$OLD" ]] || die "$OLD already exists; move it away after checking it"
[[ ! -e "$APP/storage/framework/down" ]] || die "live app is already in maintenance mode"
[[ "$(git -C "$RELEASE" rev-parse HEAD)" == "$EXPECTED" ]] || die "release is not at the tested commit"
[[ -z "$(git -C "$RELEASE" status --porcelain --untracked-files=no)" ]] || die "release has modified tracked files"

# Run the real work detached from this terminal: a dropped SSH connection only
# stops the log display, never the deploy.
if [[ -z "${NK_DETACHED:-}" ]]; then
    mkdir -p "$LOGS"
    LOG="$LOGS/deploy-$(date +%Y%m%d-%H%M%S)-$$.log"
    : > "$LOG"
    DETACH=nohup
    ! command -v setsid >/dev/null || DETACH="setsid nohup"
    NK_DETACHED=1 NK_LOG="$LOG" $DETACH "$BASH" "$0" "$@" </dev/null >>"$LOG" 2>&1 &
    CHILD=$!
    echo "Running in the background; safe to disconnect."
    echo "Log:       $LOG"
    echo "Last step: cat $STATUS"
    tail -n +1 -f "$LOG" &
    TAIL=$!
    rc=0
    wait "$CHILD" || rc=$?
    sleep 1
    kill "$TAIL" 2>/dev/null || true
    exit "$rc"
fi

exec 8>"$HOME/.nankana-deploy.lock"
flock -n 8 || die "another deploy or rollback is running"

LAST="lock taken"
FINISHED=0
record "STARTED $EXPECTED"
trap 'rc=$?; rm -f "${CNF:-}"
      if [[ $FINISHED -ne 1 ]]; then
          record "FAILED rc=$rc, last step: $LAST"
          echo "DEPLOY STOPPED. Maintenance mode and the crontab are left as they are." >&2
          [[ ! -f "${BK:-}/crontab" ]] || echo "Roll back with: bash $BK/rollback.sh $BK" >&2
      fi' EXIT
STAMP="$(date +%Y%m%d-%H%M%S)"
BK="$BACKUPS/$STAMP"
mkdir -p "$BK"
CNF="$BK/.client.cnf"
cp "$RELEASE/scripts/deploy/rollback.sh" "$BK/rollback.sh"
crontab -l > "$BK/crontab"
[[ -s "$BK/crontab" ]] || die "crontab is empty; refusing to continue"

# ---- maintenance and cron ---------------------------------------------------
step "Maintenance mode on"
SECRET="$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
printf '%s\n' "$SECRET" > "$BK/bypass-secret"
( umask 022; cd "$APP" && "$PHP" artisan down --retry=60 --secret="$SECRET" >/dev/null )

step "Pausing crontab"
printf '# paused for deploy %s\n' "$STAMP" | crontab -
# Wait for a running cron job, then hold its lock until this script exits.
exec 9>"$CRON_LOCK"
flock -w 180 9 || die "the cron job is still running after 180s"

# ---- backups ----------------------------------------------------------------
step "Backing up database"
DB="$("$PHP" -r '
    [$_, $app, $out] = $argv;
    require "$app/vendor/autoload.php";
    $e = Dotenv\Dotenv::createArrayBacked($app)->load();
    $c = "[client]\n";
    foreach (["host" => "DB_HOST", "port" => "DB_PORT", "socket" => "DB_SOCKET",
              "user" => "DB_USERNAME", "password" => "DB_PASSWORD"] as $k => $v) {
        if (($e[$v] ?? "") !== "") $c .= $k . "=\"" . addcslashes($e[$v], "\\\"") . "\"\n";
    }
    file_put_contents($out, $c);
    echo $e["DB_DATABASE"];
' "$APP" "$CNF")"
[[ -n "$DB" ]] || die "could not read the database name"
printf '%s\n' "$DB" > "$BK/db-name"

mysql --defaults-extra-file="$CNF" -N -B -e 'SHOW FULL TABLES' "$DB" > "$BK/tables-before.tsv"
mysqldump --defaults-extra-file="$CNF" --single-transaction --routines --triggers \
    --no-tablespaces --hex-blob --default-character-set=utf8mb4 "$DB" | gzip > "$BK/db.sql.gz"

gzip -t "$BK/db.sql.gz"
zcat "$BK/db.sql.gz" | tail -n 5 | grep -q 'Dump completed' || die "database dump is incomplete"
zcat "$BK/db.sql.gz" | sed -n 's/^CREATE TABLE `\([^`]*\)`.*/\1/p' | LC_ALL=C sort -u > "$BK/tables-in-dump"
awk -F'\t' '$2=="BASE TABLE"{print $1}' "$BK/tables-before.tsv" | LC_ALL=C sort > "$BK/tables-live"
[[ -s "$BK/tables-live" ]] || die "no tables found in the live database"
[[ -z "$(LC_ALL=C comm -23 "$BK/tables-live" "$BK/tables-in-dump")" ]] || die "dump is missing tables"

step "Backing up application and web root"
for dir in nankanadist public_html; do
    tar -C "$HOME" -czf "$BK/$dir.tar.gz" "$dir"
    tar -C "$HOME" -dzf "$BK/$dir.tar.gz" >/dev/null || die "$dir backup does not match the source"
done
( cd "$BK" && sha256sum db.sql.gz nankanadist.tar.gz public_html.tar.gz > SHA256SUMS )
touch "$BK/backups-verified"

# ---- prepare the release ----------------------------------------------------
step "Copying live .env, storage and uploads into the release"
cp -p "$APP/.env" "$RELEASE/.env"
rm -rf "$RELEASE/storage"
cp -a "$APP/storage" "$RELEASE/storage"
# Uploads live in storage/app. Also carry over any live-only file in public/.
rsync -a --ignore-existing --exclude=/storage "$APP/public/" "$RELEASE/public/"
# The release was checked out under a normal umask or not; make it readable.
chmod 755 "$RELEASE"
chmod -R u=rwX,go=rX "$RELEASE/public"

# ---- swap -------------------------------------------------------------------
step "Swapping folders"
touch "$BK/swap-started"
mv "$APP" "$OLD"
mv "$RELEASE" "$APP"
cd "$APP"

step "Recreating public/storage"
[[ -L public/storage || ! -e public/storage ]] || die "public/storage is a real directory"
rm -f public/storage
ln -s "$APP/storage/app/public" public/storage

# ---- database and caches ----------------------------------------------------
step "Migrating"
touch "$BK/migrate-started"
"$PHP" artisan migrate --force --no-interaction 2>&1 | tee "$BK/migrate.log"

step "Assets and caches"
( umask 022
  "$PHP" artisan filament:assets
  "$PHP" artisan optimize:clear
  "$PHP" artisan optimize
  "$PHP" artisan queue:restart )

step "Copying public assets to the web root (no deletions)"
# No -p/-g: existing permissions and ownership in public_html are kept.
( umask 022
  rsync -rlt --omit-dir-times \
      --exclude=/index.php --exclude=/.htaccess --exclude=/storage \
      "$APP/public/" "$WEB/" )

step "Restoring crontab"
crontab "$BK/crontab"

echo
echo "Deployed $EXPECTED. The site is STILL in maintenance mode."
echo "Backup: $BK"
echo "To preview: open https://<your-domain>/<contents of $BK/bypass-secret>"
echo "To go live: cd $APP && $PHP artisan up"
echo "To undo:    bash $BK/rollback.sh $BK"
FINISHED=1
record "DONE $EXPECTED (site still in maintenance mode)"
