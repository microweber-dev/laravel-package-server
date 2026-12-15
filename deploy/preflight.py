"""Read-only checks of the server before a deploy: system, PHP and its extensions, Composer, the app folder, its .env
keys, the web/cron/queue setup. Changes nothing.

    python deploy/preflight.py
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from remote import connect, run, settings  # noqa: E402

CHECKS = [
    ("system", "uname -srm; (. /etc/os-release 2>/dev/null && echo \"$PRETTY_NAME\"); nproc; free -m | awk '/Mem:/{print $2\" MB RAM\"}'; df -h ~ | tail -1"),
    ("php", "php -v 2>&1 | head -1; ls -1 /usr/bin/php* /usr/local/bin/php* 2>/dev/null | tr '\\n' ' '; echo; php -m 2>/dev/null | grep -iE '^(bcmath|pdo_mysql|pdo_sqlite|curl|mbstring|openssl|intl|pcntl|posix|zip|gd|dom|redis|fileinfo|tokenizer|xml)$' | tr '\\n' ' '; echo"),
    ("composer", "composer --version 2>&1 | head -1 || echo 'composer: not found'"),
    ("tools", "for t in git crontab docker mysql redis-cli supervisorctl; do printf '%s: ' $t; command -v $t || echo missing; done"),
    ("deploy path", "ls -la \"$DEPLOY_PATH\" 2>&1 | head -60"),
    ("git state on server", "cd \"$DEPLOY_PATH\" && git log --oneline -3 2>&1 | head -3; git status --short 2>&1 | head -20"),
    ("server laravel version", "cd \"$DEPLOY_PATH\" && php artisan --version 2>&1 | head -2"),
    ("server .env keys", "cd \"$DEPLOY_PATH\" && grep -oE '^[A-Z0-9_]+=' .env 2>&1 | tr -d '=' | tr '\\n' ' '; echo; grep -E '^(APP_ENV|APP_DEBUG|APP_URL|DB_CONNECTION|DB_HOST|DB_DATABASE|QUEUE_CONNECTION|CACHE_DRIVER|CACHE_STORE|SESSION_DRIVER)=' .env"),
    ("storage sizes", "cd \"$DEPLOY_PATH\" && du -sh storage storage/* public 2>/dev/null | head -30"),
    ("crontab", "crontab -l 2>&1"),
    ("processes", "ps -u \"$USER\" -o pid,etime,args 2>/dev/null | grep -vE 'ps -u|grep|sshd|bash -c' | head -30"),
    ("site", "curl -s -o /dev/null -w 'https://market.microweberapi.com/ HTTP %{http_code} in %{time_total}s\\n' https://market.microweberapi.com/"),
]


def main():
    cfg = settings()
    print("server %s:%d as %s, path %s" % (cfg["host"], cfg["port"], cfg["user"], cfg["path"]))
    client = connect(cfg)
    try:
        for name, command in CHECKS:
            code, out, err = run(client, "export DEPLOY_PATH='%s'; %s" % (cfg["path"], command), timeout=60)
            print("\n== %s" % name)
            print((out + err).strip() or "(nothing)")
    finally:
        client.close()


if __name__ == "__main__":
    main()
