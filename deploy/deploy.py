"""Deploy this checkout to the marketplace server in .env's DEPLOYMENT_* (https://market.microweberapi.com/).

    python deploy/deploy.py               back up, upload the changes, composer, migrate, restart the workers
    python deploy/deploy.py --dry-run     only check the server and list what would be uploaded
    python deploy/deploy.py --no-backup   skip the code + database backup (not recommended)
    python deploy/deploy.py --rollback    restore the newest backup from ~/deploy-backups (code only, not the DB)
                                          and set the website back to PHP 8.1 (--web-php to choose)

What it does on the server, in order:
  1. reads the PHP version serving the website (PHP-FPM, not the CLI). Laravel 11 needs >= 8.2 while the old app
     crashes on 8.4, so the switch (sudo virtualmin modify-web, --web-php, default 8.4) happens in step 4b, inside the
     maintenance window, once the new code is installed;
  2. backs up the code (app, bootstrap, config, database, resources, routes, vendor, composer.*, .env, public/*.php)
     and a mysqldump of the database to ~/deploy-backups/<time>;
  3. php artisan down; uploads the files git tracks whose size or date changed. Nothing on the server is deleted
     (public/ holds ~300 GB of built packages) and the server's own .env is kept;
  4. clears bootstrap/cache/*.php, composer install --no-dev, php artisan migrate --force, optimize:clear;
  4b. switches the domain's PHP-FPM to --web-php if it differs;
  5. queue:restart and stops `schedule:work`: supervisor (mw_market.conf) starts them again on the new code;
  6. php artisan up and checks that the site and packages.json answer.

Needs paramiko (pip install paramiko).
"""
import argparse
import io
import os
import posixpath
import secrets
import subprocess
import sys
import time
import urllib.request

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from remote import ROOT, connect, run, settings, sudo  # noqa: E402

SITE = "https://market.microweberapi.com"
MIN_WEB_PHP = (8, 2)
BACKUP_DIR = "deploy-backups"  # in the deploy user's home
BACKUP_ITEMS = ["app", "bootstrap", "config", "database", "resources", "routes", "vendor", "composer.json",
                "composer.lock", "artisan", ".env", "public/index.php", "public/.htaccess"]
CODE_DIRS = ["app", "bootstrap", "config", "database", "resources", "routes"]
SKIP = ("deploy/known_hosts",)
DOMAIN = "marketplace.microweberapi.com"  # the Virtualmin domain; market.microweberapi.com is one of its aliases


def set_web_php(client, cfg, version):
    print("-- set %s to PHP %s (virtualmin modify-web)" % (DOMAIN, version), flush=True)
    code, out = sudo(client, cfg, "virtualmin modify-web --domain %s --php-version %s 2>&1 | tail -3 && "
                     "virtualmin list-domains --domain %s --multiline | grep -E 'PHP version'" % (DOMAIN, version, DOMAIN), 600)
    print("   " + "\n   ".join(out.strip().splitlines()))
    if code != 0:
        raise SystemExit("   failed (exit %d)" % code)
    time.sleep(3)


def tracked_files():
    out = subprocess.run(["git", "ls-files", "-z"], cwd=ROOT, capture_output=True, check=True).stdout.decode("utf-8")
    return [f for f in out.split("\0") if f and f not in SKIP and os.path.isfile(os.path.join(ROOT, f))]


def ensure_dir(sftp, path, made):
    if path in made or path in ("", "/"):
        return
    ensure_dir(sftp, posixpath.dirname(path), made)
    try:
        sftp.stat(path)
    except FileNotFoundError:
        sftp.mkdir(path)
    made.add(path)


def changed_files(sftp, base, files):
    out = []
    for rel in files:
        st = os.stat(os.path.join(ROOT, rel))
        try:
            rs = sftp.stat(posixpath.join(base, rel))
            if rs.st_size == st.st_size and int(rs.st_mtime) == int(st.st_mtime):
                continue
        except FileNotFoundError:
            pass
        out.append(rel)
    return out


def upload(sftp, base, files):
    made = set()
    for rel in files:
        local = os.path.join(ROOT, rel)
        remote = posixpath.join(base, rel)
        st = os.stat(local)
        ensure_dir(sftp, posixpath.dirname(remote), made)
        if rel.endswith(".sh"):
            # Shell scripts need Unix line endings on the server, whatever this checkout has.
            with open(local, "rb") as handle:
                sftp.putfo(io.BytesIO(handle.read().replace(b"\r\n", b"\n")), remote)
            sftp.chmod(remote, 0o755)
        else:
            sftp.put(local, remote)
        sftp.utime(remote, (int(st.st_atime), int(st.st_mtime)))


def step(client, title, command, timeout=900, ok_codes=(0,), fatal=True):
    print("-- %s" % title, flush=True)
    code, out, err = run(client, command, timeout=timeout)
    text = (out + err).strip()
    if text:
        print("   " + "\n   ".join(text.splitlines()[-15:]))
    if code not in ok_codes and fatal:
        raise SystemExit("   failed (exit %d)" % code)
    return code, out


def http_get(url, timeout=30):
    req = urllib.request.Request(url, headers={"User-Agent": "deploy-check"})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            return resp.status, resp.read(4096).decode("utf-8", "replace")
    except urllib.error.HTTPError as error:
        return error.code, error.read(4096).decode("utf-8", "replace")
    except Exception as error:  # noqa: BLE001
        return 0, str(error)


def web_php_version(sftp, base):
    """The PHP version the website runs on: a one-off probe file in public/, fetched over HTTPS and removed."""
    name = "__php_probe_%s.php" % secrets.token_hex(8)
    remote = posixpath.join(base, "public", name)
    sftp.putfo(io.BytesIO(b"<?php echo PHP_VERSION;"), remote)
    try:
        status, body = http_get("%s/%s" % (SITE, name))
    finally:
        sftp.remove(remote)
    body = body.strip()
    if status != 200 or not body[:1].isdigit():
        return None, "HTTP %s: %s" % (status, body[:120])
    return tuple(int(x) for x in body.split(".")[:2]), body


def stale_files(client, base, files):
    """Files on the server in the code folders that git no longer tracks (reported, never deleted)."""
    tracked = set(files)
    out = run(client, "cd '%s' && find %s -type f -not -path 'bootstrap/cache/*' 2>/dev/null" % (base, " ".join(CODE_DIRS)), 120)[1]
    return sorted(f for f in out.splitlines() if f and f not in tracked)


def backup(client, sftp, base, stamp):
    target = "~/%s/%s" % (BACKUP_DIR, stamp)
    step(client, "back up the code to %s/code.tgz" % target,
         "mkdir -p %s && cd '%s' && tar czf %s/code.tgz --ignore-failed-read %s 2>&1 | grep -v 'Removing leading' ; ls -lh %s/code.tgz"
         % (target, base, target, " ".join(BACKUP_ITEMS), target), timeout=1800)
    # The DB credentials come from the server's own .env, through a mode-600 option file (never on a command line).
    env = {}
    with sftp.open(posixpath.join(base, ".env")) as handle:
        for line in handle.read().decode("utf-8", "replace").splitlines():
            if "=" in line and not line.lstrip().startswith("#"):
                key, value = line.split("=", 1)
                value = value.strip()
                if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
                    value = value[1:-1]
                env[key.strip()] = value
    if env.get("DB_CONNECTION", "mysql") != "mysql":
        print("-- database is not mysql: no dump")
        return target
    home = run(client, "echo $HOME")[1].strip()
    cnf = "%s/%s/%s/.my.cnf" % (home, BACKUP_DIR, stamp)
    with sftp.open(cnf, "w") as handle:
        handle.write("[client]\nuser=%s\npassword=\"%s\"\nhost=%s\nport=%s\n" % (
            env.get("DB_USERNAME", ""), env.get("DB_PASSWORD", "").replace("\\", "\\\\").replace('"', '\\"'),
            env.get("DB_HOST", "127.0.0.1"), env.get("DB_PORT", "3306")))
    sftp.chmod(cnf, 0o600)
    try:
        step(client, "dump the database to %s/db.sql.gz" % target,
             "set -o pipefail; mysqldump --defaults-extra-file='%s' --single-transaction --quick --no-tablespaces '%s' | gzip > %s/db.sql.gz && ls -lh %s/db.sql.gz"
             % (cnf, env.get("DB_DATABASE", ""), target, target), timeout=3600)
    finally:
        sftp.remove(cnf)
    return target


def restart_workers(client, base):
    # Horizon is not used: supervisor (mw_market.conf) runs `queue:work redis` x5 and `schedule:work`.
    step(client, "restart the queue workers (supervisor starts them again)", "cd '%s' && php artisan queue:restart 2>&1 | tail -2" % base, fatal=False)
    step(client, "restart schedule:work (supervisor starts it again)",
         "pkill -u \"$USER\" -f 'artisan schedule:work' && echo stopped || echo 'not running'", fatal=False)


def smoke_test(client, base):
    ok = True
    for path in ("/", "/packages.json"):
        status, body = http_get(SITE + path, timeout=60)
        print("-- GET %s%s -> HTTP %s" % (SITE, path, status))
        ok = ok and status == 200
    step(client, "errors in today's log", "cd '%s' && tail -n 300 storage/logs/laravel-$(date +%%F).log 2>/dev/null | grep -aE '\\.(ERROR|CRITICAL|EMERGENCY)' | tail -n 5 | cut -c1-300; true" % base, fatal=False)
    time.sleep(10)
    step(client, "workers", "ps -u \"$USER\" -o pid,etime,args | grep -E 'artisan (queue|schedule)' | grep -v grep | cut -c1-140", fatal=False)
    return ok


def rollback(client, cfg, base, web_php):
    newest = run(client, "ls -1d ~/%s/*/ 2>/dev/null | sort | tail -1" % BACKUP_DIR)[1].strip().rstrip("/")
    if not newest:
        raise SystemExit("no backup in ~/%s" % BACKUP_DIR)
    stamp = time.strftime("%Y%m%d-%H%M%S")
    print("restoring %s/code.tgz (the database is NOT restored: see db.sql.gz there)" % newest)
    step(client, "maintenance mode", "cd '%s' && php artisan down --retry=60 2>&1 | tail -2" % base, fatal=False)
    dirs = " ".join(d for d in BACKUP_ITEMS if "/" not in d and "." not in d and d != "artisan")
    step(client, "move the current code aside (*.failed-%s) and extract" % stamp,
         "cd '%s' && for d in %s; do [ -e \"$d\" ] && mv \"$d\" \"$d.failed-%s\"; done; tar xzf '%s/code.tgz' && rm -f bootstrap/cache/*.php && echo restored"
         % (base, dirs, stamp, newest), timeout=1800)
    set_web_php(client, cfg, web_php)
    step(client, "storage dirs", "cd '%s' && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache && php artisan package:discover 2>&1 | tail -2; php artisan optimize:clear 2>&1 | tail -2" % base, fatal=False)
    restart_workers(client, base)
    step(client, "leave maintenance mode", "cd '%s' && php artisan up 2>&1 | tail -2; rm -f storage/framework/down storage/framework/maintenance.php" % base, fatal=False)
    smoke_test(client, base)
    print("rolled back. The *.failed-%s folders can be removed once you are happy." % stamp)


def main():
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--dry-run", action="store_true")
    parser.add_argument("--no-backup", action="store_true")
    parser.add_argument("--rollback", action="store_true")
    parser.add_argument("--web-php", help="PHP version for the website (default 8.4; 8.1 with --rollback)")
    args = parser.parse_args()

    cfg = settings()
    base = cfg["path"]
    client = connect(cfg)
    sftp = client.open_sftp()
    try:
        if args.rollback:
            return rollback(client, cfg, base, args.web_php or "8.1")

        files = tracked_files()
        print("deploying %d tracked files to %s@%s:%s" % (len(files), cfg["user"], cfg["host"], base))

        version, raw = web_php_version(sftp, base)
        print("-- website PHP (FPM): %s" % raw)
        web_php = args.web_php or "8.4"
        if tuple(int(x) for x in web_php.split(".")[:2]) < MIN_WEB_PHP:
            raise SystemExit("   --web-php %s: Laravel 11 needs >= %d.%d" % (web_php, MIN_WEB_PHP[0], MIN_WEB_PHP[1]))
        switch_php = version is None or "%d.%d" % version != web_php
        if switch_php:
            print("   will switch the website to PHP %s inside the maintenance window" % web_php)

        todo = changed_files(sftp, base, files)
        print("-- files: %d to upload, %d unchanged" % (len(todo), len(files) - len(todo)))
        stale = stale_files(client, base, files)
        if stale:
            print("-- %d files on the server that git does not track (kept, not deleted):" % len(stale))
            for f in stale[:40]:
                print("     " + f)
            if len(stale) > 40:
                print("     ... and %d more" % (len(stale) - 40))
        if args.dry_run:
            for f in todo:
                print("  would upload", f)
            step(client, "pending migrations (current code)", "cd '%s' && php artisan migrate:status 2>/dev/null | grep -i pending || echo none" % base, fatal=False)
            return

        stamp = time.strftime("%Y%m%d-%H%M%S")
        if not args.no_backup:
            target = backup(client, sftp, base, stamp)
            print("   rollback: python deploy/deploy.py --rollback   (backup %s)" % target)

        step(client, "maintenance mode", "cd '%s' && php artisan down --retry=60 2>&1 | tail -2" % base, fatal=False)
        try:
            upload(sftp, base, todo)
            print("-- uploaded %d files" % len(todo))
            old_app = [f for f in stale if f.startswith("app/")]
            if old_app:
                # Laravel 11 loads every class in app/Console/Commands: an old command could break artisan.
                step(client, "move %d untracked app/ files to ~/%s/%s/stale" % (len(old_app), BACKUP_DIR, stamp),
                     "cd '%s' && for f in %s; do mkdir -p ~/%s/%s/stale/$(dirname $f) && mv $f ~/%s/%s/stale/$f; done; echo moved"
                     % (base, " ".join("'%s'" % f for f in old_app), BACKUP_DIR, stamp, BACKUP_DIR, stamp))
            step(client, "folders + clear the old framework caches",
                 "cd '%s' && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache storage/app/public && rm -f bootstrap/cache/*.php && echo ok" % base)
            step(client, "composer install", "cd '%s' && composer install --no-dev --optimize-autoloader --no-interaction --no-progress 2>&1" % base, timeout=1800)
            step(client, "migrate", "cd '%s' && php artisan migrate --force --no-interaction 2>&1" % base, timeout=1800)
            # public/storage -> storage/app/public (profile photos); idempotent.
            step(client, "storage link", "cd '%s' && ([ -e public/storage ] && echo 'public/storage exists' || php artisan storage:link 2>&1 | tail -1)" % base)
            step(client, "optimize:clear", "cd '%s' && php artisan optimize:clear 2>&1 | tail -8" % base)
            if switch_php:
                set_web_php(client, cfg, web_php)
        except SystemExit:
            print("!! deploy failed: the site stays in maintenance mode. Fix and deploy again, or: python deploy/deploy.py --rollback")
            raise
        restart_workers(client, base)
        step(client, "leave maintenance mode", "cd '%s' && php artisan up 2>&1 | tail -2" % base)
        if not smoke_test(client, base):
            raise SystemExit("!! the site does not answer 200: check it, or roll back with: python deploy/deploy.py --rollback")
        print("deployed.")
    finally:
        sftp.close()
        client.close()


if __name__ == "__main__":
    main()
