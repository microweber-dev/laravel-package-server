"""Follow the server's Laravel log (today's daily file), errors only unless --all.

    python deploy/logs.py          errors and warnings, as they come
    python deploy/logs.py --all    every log line
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from remote import connect, settings  # noqa: E402


def main():
    cfg = settings()
    client = connect(cfg)
    command = "cd '%s' && tail -n 20 -F storage/logs/laravel-$(date +%%F).log storage/logs/laravel.log 2>/dev/null" % cfg["path"]
    if "--all" not in sys.argv:
        command += " | grep --line-buffered -aE '\\.(ERROR|CRITICAL|EMERGENCY|ALERT|WARNING)|==>'"
    _stdin, stdout, _stderr = client.exec_command(command)
    for line in iter(stdout.readline, ""):
        print(line.rstrip()[:400], flush=True)


if __name__ == "__main__":
    main()
