#!/usr/bin/env bash
set -euo pipefail
set +x
umask 077

site_root="$HOME/public_html"
private="$HOME/aslenix-mysql"
archive="${1:-$HOME/Aslenix_NestNepal_Deploy.zip}"
lock="$HOME/.aslenix-mysql-deployment"
runner="$private/run-email-queue.sh"
domain=aslenix.tech
origin_ip=182.93.80.120
api="https://$domain/aslenix-api/index.php"

[[ -s "$archive" ]] || { echo "Upload the release ZIP to $archive first."; exit 1; }
[[ -d "$private" && ! -L "$private" && -f "$private/config.json" && -f "$private/schema.json" &&
   -f "$site_root/index.html" && ! -L "$site_root/index.html" && -d "$site_root/assets" && ! -L "$site_root/assets" &&
   -d "$site_root/aslenix-api" && ! -L "$site_root/aslenix-api" &&
   -f "$site_root/aslenix-api/index.php" && ! -L "$site_root/aslenix-api/index.php" &&
   -f "$site_root/aslenix-api/media.php" && ! -L "$site_root/aslenix-api/media.php" &&
   ! -L "$runner" ]] || {
  echo 'The existing Aslenix website, admin login, and media installation could not be verified.'
  exit 1
}

php_exec=''
for path in "$(command -v php || true)" /opt/cpanel/ea-php{85,84,83,82,81,80}/root/usr/bin/php /opt/alt/php{85,84,83,82,81,80}/usr/bin/php; do
  if [[ -n "$path" && -x "$path" ]] && "$path" -r 'exit(PHP_VERSION_ID >= 80000 && extension_loaded("pdo_mysql") ? 0 : 1);' >/dev/null 2>&1; then
    php_exec="$path"
    break
  fi
done
[[ -n "$php_exec" ]] || { echo 'Aslenix needs PHP 8 with PDO MySQL.'; exit 1; }
mkdir "$lock" 2>/dev/null || { echo 'Another Aslenix update is running.'; exit 1; }

stage=''
runtime=''
backup=''
cron_exec=''
api_switched=0
index_switched=0
media_switched=0
runner_switched=0
cron_switched=0

cleanup() {
  local status=$?
  trap - EXIT
  set +e
  if [[ "$status" != 0 ]]; then
    if [[ "$index_switched" = 1 ]]; then
      cp -p "$backup/index.html" "$stage/restore-index.html" &&
        mv -f "$stage/restore-index.html" "$site_root/index.html" ||
        echo "Restore index.html from $backup"
    fi
    if [[ "$api_switched" = 1 ]]; then
      if cp -p "$backup/api-index.php" "$stage/restore-api.php" &&
         mv -f "$stage/restore-api.php" "$site_root/aslenix-api/index.php"; then
        api_switched=0
      else
        echo "Restore the API entry from $backup"
      fi
    fi
    if [[ "$media_switched" = 1 ]]; then
      if cp -p "$backup/media.php" "$stage/restore-media.php" &&
         mv -f "$stage/restore-media.php" "$site_root/aslenix-api/media.php"; then
        media_switched=0
      else
        echo "Restore the media entry from $backup"
      fi
    fi
    if [[ "$cron_switched" = 1 ]]; then
      "$cron_exec" "$backup/crontab" || echo "Restore the crontab from $backup"
    fi
    if [[ "$runner_switched" = 1 ]]; then
      if [[ -f "$backup/run-email-queue.sh" ]]; then
        if cp -p "$backup/run-email-queue.sh" "$stage/restore-runner" &&
           mv -f "$stage/restore-runner" "$runner"; then
          runner_switched=0
        else
          echo "Restore the email runner from $backup"
        fi
      else
        if rm -f -- "$runner"; then runner_switched=0; fi
      fi
    fi
    if [[ -n "$runtime" && "$api_switched" = 0 && "$media_switched" = 0 && "$runner_switched" = 0 ]]; then
      rm -rf -- "$runtime"
    fi
  fi
  if [[ -n "$stage" ]]; then rm -rf -- "$stage"; fi
  rmdir "$lock"
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
stage=$(mktemp -d "$HOME/aslenix-release-stage.XXXXXX")
marker=${stage##*.}

site_curl() {
  curl --disable --silent --show-error --noproxy '*' --connect-timeout 8 --max-time 20 \
    --resolve "$domain:443:$origin_ip" "$@"
}

site_curl --fail "$api?health=1&check=$marker" -o "$stage/health.json"
site_curl --fail "$api?auth=session&check=$marker" -o "$stage/session.json"
site_curl --fail "$api?media=ready&check=$marker" -o "$stage/media.json"
python3 - "$stage" <<'PY'
import json
import sys
from pathlib import Path
stage = Path(sys.argv[1])
health = json.loads((stage / 'health.json').read_text())
session = json.loads((stage / 'session.json').read_text())
media = json.loads((stage / 'media.json').read_text())
if health != {'status': 'ok', 'engine': 'mysql'} or session != {'user': None} or media.get('storage') != 'local':
    raise SystemExit('The live Aslenix MySQL, admin session, or media service could not be verified.')
PY

unzip -q "$archive" 'runtime/*' 'web/*' 'integration/*' -d "$stage"
release="$stage/web"
new_entry=$(python3 "$stage/integration/prepare-build.py" "$private/config.json" "$release")
for file in "$stage/runtime/"*.php "$stage/integration/"*.php; do "$php_exec" -l "$file" >/dev/null; done

runtime=$(mktemp -d "$private/admin-runtime.XXXXXX")
for file in "$stage/runtime/"*.php; do install -m 600 "$file" "$runtime/$(basename "$file")"; done
"$php_exec" "$runtime/mail-worker.php" setup
"$php_exec" "$runtime/mail-worker.php" status > "$stage/worker.json"
sed "s/ASLENIX_ADMIN_RUNTIME/${runtime##*/}/" "$stage/integration/index.php" > "$stage/api.php"
sed "s/ASLENIX_ADMIN_RUNTIME/${runtime##*/}/" "$stage/integration/media.php" > "$stage/media.php"
chmod 644 "$stage/api.php" "$stage/media.php"

backup=$(mktemp -d "$HOME/aslenix-before-release.XXXXXX")
cp -p "$site_root/index.html" "$backup/index.html"
cp -p "$site_root/aslenix-api/index.php" "$backup/api-index.php"
cp -p "$site_root/aslenix-api/media.php" "$backup/media.php"
if [[ -f "$runner" ]]; then cp -p "$runner" "$backup/run-email-queue.sh"; fi
printf '#!/usr/bin/env bash\nexec %q %q "$@"\n' "$php_exec" "$runtime/mail-worker.php" > "$stage/run-email-queue.sh"
chmod 700 "$stage/run-email-queue.sh"
runner_switched=1
mv -f "$stage/run-email-queue.sh" "$runner"
touch "$private/email-queue.log"
chmod 600 "$private/email-queue.log"

cron_exec=$(command -v crontab || true)
cron_ready=0
if [[ -n "$cron_exec" ]] && python3 - "$stage/worker.json" <<'PY'
import json
import sys
from pathlib import Path
raise SystemExit(0 if json.loads(Path(sys.argv[1]).read_text())['local_mail'] else 1)
PY
then
  if "$cron_exec" -l > "$backup/crontab" 2> "$stage/crontab-error" ||
     grep -qi 'no crontab for' "$stage/crontab-error"; then
    printf -v job '*/5 * * * * /bin/bash %q >> %q 2>&1 # aslenix-email-queue' "$runner" "$private/email-queue.log"
    sed '/# aslenix-email-queue$/d' "$backup/crontab" > "$stage/new-crontab"
    printf '%s\n' "$job" >> "$stage/new-crontab"
    if cmp -s "$backup/crontab" "$stage/new-crontab"; then
      cron_ready=1
    elif "$cron_exec" "$stage/new-crontab" 2> "$stage/crontab-error"; then
      cron_ready=1
      cron_switched=1
    fi
  fi
fi

for file in "$release/assets/"*; do
  target="$site_root/assets/${file##*/}"
  if [[ -e "$target" ]]; then
    cmp -s "$file" "$target" || { echo "An existing website asset differs from the update: ${file##*/}"; exit 1; }
  else
    install -m 644 "$file" "$stage/new-asset"
    mv -f "$stage/new-asset" "$target"
  fi
done

api_switched=1
mv -f "$stage/api.php" "$site_root/aslenix-api/index.php"
media_switched=1
mv -f "$stage/media.php" "$site_root/aslenix-api/media.php"
site_curl --fail "$api?health=mail&check=$marker" -o "$stage/mail-ready.json"
site_curl --fail "$api?media=ready&check=$marker" -o "$stage/media-ready.json"
python3 - "$stage/mail-ready.json" "$cron_ready" "$stage/media-ready.json" <<'PY'
import json
import sys
from pathlib import Path
status = json.loads(Path(sys.argv[1]).read_text())
if status.get('status') != 'ok' or status.get('queue') != 'mysql':
    raise SystemExit('The live Aslenix email queue did not pass its check.')
if status.get('instant') is not True and sys.argv[2] != '1':
    raise SystemExit('No mail worker can run yet. Check PHP mail and the Cron Jobs permission in cPanel.')
media = json.loads(Path(sys.argv[3]).read_text())
if media.get('storage') != 'local' or media.get('videoMaxBytes') != 1024 ** 3:
    raise SystemExit('The updated 1 GB video upload limit could not be verified.')
PY

reset_code=$(site_curl -o /dev/null -w '%{http_code}' -H "Origin: https://$domain" \
  -H 'Content-Type: application/json' -H 'X-Aslenix-Request: 1' --data-binary '{}' "$api?auth=reset-password")
leads_code=$(site_curl -o /dev/null -w '%{http_code}' "$api?resource=leads&select=id")
media_code=$(site_curl -o /dev/null -D "$stage/media-headers" -w '%{http_code}' \
  -H "Origin: https://www.$domain" \
  "https://$domain/aslenix-api/media.php?file=00000000-0000-0000-0000-000000000000.png&check=$marker")
[[ "$reset_code" = 400 && "$leads_code" = 401 && "$media_code" = 404 ]] &&
  grep -Eiq '^access-control-allow-origin: https://www\.aslenix\.tech[[:space:]]*$' "$stage/media-headers" || {
  echo "The live reset, Leads, or media checks failed (HTTP $reset_code, $leads_code, and $media_code)."
  exit 1
}

chmod 644 "$release/index.html"
index_switched=1
mv -f "$release/index.html" "$site_root/index.html"
site_curl --fail "https://$domain/admin/forgot-password?check=$marker" -o "$stage/forgot.html"
grep -Fq "/$new_entry" "$stage/forgot.html" || { echo 'The updated Forgot Password page could not be verified.'; exit 1; }
site_curl --fail "https://$domain/$new_entry" -o /dev/null

echo 'Aslenix Nest Nepal release installed and verified.'
echo 'New website enquiries will be emailed to hr@aslenix.tech and saved in Leads.'
if [[ "$cron_ready" != 1 ]]; then
  echo 'Email sends after website requests. cPanel Cron Jobs is needed for scheduled retries.'
  printf 'Cron job every five minutes: /bin/bash %q >> %q 2>&1\n' "$runner" "$private/email-queue.log"
fi
echo "Backup saved at $backup"
