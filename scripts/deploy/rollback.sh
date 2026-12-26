#!/usr/bin/env bash
# Run ON THE SERVER:  bash rollback.sh ~/nankana_backups/<stamp>
# Leaves the site in maintenance mode; bring it up yourself after checking.
# It keeps running if SSH drops. Check the last step with
#   tail ~/.nankana-deploy.status
set -euo pipefail
umask 077

APP="$HOME/nankanadist"
OLD="$HOME/nankanadist_old"
WEB="$HOME/public_html"
CRON_LOCK="$HOME/.config/nankanadist/push-cron.lock"
PHP=/usr/local/bin/php
BK="${1:-}"
STATUS="$HOME/.nankana-deploy.status"
LOGS="$HOME/nankana_logs"

die() { echo "ERROR: $*" >&2; exit 1; }
# Only the run that holds the deploy lock writes the status file.
record() { printf '%s rollback pid=%s log=%s backup=%s | %s\n' "$(date '+%F %T')" "$$" "${NK_LOG:-}" "${BK:-}" "$*" >> "$STATUS"; }
step() { LAST="$*"; echo "==> $*"; record "STEP $*"; }

[[ -n "$BK" && -f "$BK/crontab" ]] || die "pass the backup folder of the deploy to undo"
BK="$(cd "$BK" && pwd)"
[[ ! -e "$BK/rolled-back" ]] || die "this deploy was already rolled back"

flock -n "$HOME/.nankana-deploy.lock" true ||
    die "a deploy or rollback is running; see: tail $STATUS"

if [[ -e "$BK/swap-started" ]]; then
    ( cd "$BK" && sha256sum -c --quiet SHA256SUMS ) || die "backup checksums do not match"
    # If the site was brought up, customers may have written data since the backup.
    if [[ -d "$APP" && ! -e "$APP/storage/framework/down" && "${ALLOW_DATA_LOSS:-}" != "yes" ]]; then
        die "site is live: restoring loses newer orders/uploads. Re-run with ALLOW_DATA_LOSS=yes if intended"
    fi
fi

# Ask while still attached to the terminal.
if [[ -z "${NK_DETACHED:-}" && -e "$BK/swap-started" ]]; then
    read -r -p "Type ROLLBACK to continue: " answer
    [[ "$answer" == "ROLLBACK" ]] || die "cancelled"
    export NK_CONFIRMED=ROLLBACK
fi

# Run the real work detached from this terminal: a dropped SSH connection only
# stops the log display, never the rollback.
if [[ -z "${NK_DETACHED:-}" ]]; then
    mkdir -p "$LOGS"
    LOG="$LOGS/rollback-$(date +%Y%m%d-%H%M%S)-$$.log"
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
flock -n 8 || die "a deploy or rollback is running"
[[ ! -e "$BK/rolled-back" ]] || die "this deploy was already rolled back"
[[ ! -e "$BK/swap-started" || "${NK_CONFIRMED:-}" == "ROLLBACK" ]] || die "not confirmed; run it again"

LAST="checks passed"
FINISHED=0
TMP=""
CNF="$BK/.client.cnf"
record "STARTED"
trap 'rc=$?; rm -rf "$CNF" ${TMP:+"$TMP"}
      [[ $FINISHED -eq 1 ]] || record "FAILED rc=$rc, last step: $LAST"' EXIT
trap 'echo "ROLLBACK STOPPED (line $LINENO). Fix the cause and re-run; the site stays down." >&2' ERR

# Deploy stopped before the swap: live files and DB are untouched.
if [[ ! -e "$BK/swap-started" ]]; then
    step "Nothing was swapped; restoring crontab only"
    crontab "$BK/crontab"
    touch "$BK/rolled-back"
    echo "Check the site, then: cd $APP && $PHP artisan up"
    FINISHED=1
    record "DONE (crontab only)"
    exit 0
fi

STAMP="$(date +%Y%m%d-%H%M%S)"
TMP="$BK/restore-$STAMP"
step "Maintenance on, crontab paused"
[[ ! -d "$APP" || -e "$APP/storage/framework/down" ]] ||
    ( umask 022; cd "$APP" && "$PHP" artisan down --retry=60 >/dev/null )
printf '# paused for rollback %s\n' "$STAMP" | crontab -
exec 9>"$CRON_LOCK"
flock -w 180 9 || die "the cron job is still running after 180s"

step "Restoring application folder"
if [[ -d "$OLD" ]]; then
    [[ ! -d "$APP" ]] || mv "$APP" "$HOME/nankanadist_failed_$STAMP"
    mv "$OLD" "$APP"
fi
[[ -f "$APP/artisan" && -f "$APP/.env" ]] || die "application folder is not usable; restore $BK/nankanadist.tar.gz by hand"
[[ -e "$APP/storage/framework/down" ]] ||
    ( umask 022; cd "$APP" && "$PHP" artisan down --retry=60 >/dev/null )

step "Restoring web root"
mkdir -p "$TMP"
tar -C "$TMP" -xzpf "$BK/public_html.tar.gz"
rsync -a --delete "$TMP/public_html/" "$WEB/"

# Restore the DB only if migrate started and did not report "Nothing to migrate".
if [[ -e "$BK/migrate-started" ]] && ! grep -q 'Nothing to migrate' "$BK/migrate.log" 2>/dev/null; then
    DB="$(cat "$BK/db-name")"
    "$PHP" -r '
        [$_, $app, $out] = $argv;
        require "$app/vendor/autoload.php";
        $e = Dotenv\Dotenv::createArrayBacked($app)->load();
        $c = "[client]\n";
        foreach (["host" => "DB_HOST", "port" => "DB_PORT", "socket" => "DB_SOCKET",
                  "user" => "DB_USERNAME", "password" => "DB_PASSWORD"] as $k => $v) {
            if (($e[$v] ?? "") !== "") $c .= $k . "=\"" . addcslashes($e[$v], "\\\"") . "\"\n";
        }
        file_put_contents($out, $c);
    ' "$APP" "$CNF"

    step "Saving the current database before overwriting it"
    mysqldump --defaults-extra-file="$CNF" --single-transaction --routines --triggers \
        --no-tablespaces --hex-blob --default-character-set=utf8mb4 "$DB" |
        gzip > "$BK/db-before-rollback-$STAMP.sql.gz"

    step "Removing tables and views created by the new migrations"
    cut -f1 "$BK/tables-before.tsv" | LC_ALL=C sort > "$TMP/before"
    [[ -s "$TMP/before" ]] || die "table list from the backup is empty; refusing to drop anything"
    mysql --defaults-extra-file="$CNF" -N -B -e 'SHOW FULL TABLES' "$DB" > "$TMP/now.tsv"
    {
        echo 'SET FOREIGN_KEY_CHECKS=0;'
        while IFS=$'\t' read -r name type; do
            grep -qxF -- "$name" "$TMP/before" && continue
            echo "  dropping $name" >&2
            if [[ "$type" == "VIEW" ]]; then echo "DROP VIEW \`$name\`;"; else echo "DROP TABLE \`$name\`;"; fi
        done < "$TMP/now.tsv"
    } > "$TMP/drop.sql"
    mysql --defaults-extra-file="$CNF" "$DB" < "$TMP/drop.sql"

    step "Restoring database"
    zcat "$BK/db.sql.gz" | mysql --defaults-extra-file="$CNF" --default-character-set=utf8mb4 "$DB"
else
    step "No migrations ran; database left as it is"
fi

step "Restarting workers and restoring crontab"
( umask 022; cd "$APP" && "$PHP" artisan queue:restart )
crontab "$BK/crontab"
touch "$BK/rolled-back"

echo
echo "Rolled back. The site is STILL in maintenance mode."
echo "To go live: cd $APP && $PHP artisan up"
FINISHED=1
record "DONE (site still in maintenance mode)"
