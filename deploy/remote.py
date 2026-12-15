"""Shared by the deploy tools: read DEPLOYMENT_* from .env and open SSH/SFTP to the server (paramiko).

The password is only used to log in; it is never printed. Needs paramiko (pip install paramiko).
"""
import os
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))


def read_env(path=os.path.join(ROOT, ".env")):
    values = {}
    with open(path, encoding="utf-8") as handle:
        for line in handle:
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            key, value = line.split("=", 1)
            value = value.strip()
            if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
                value = value[1:-1]
            values[key.strip()] = value
    return values


def settings():
    env = read_env()
    missing = [k for k in ("DEPLOYMENT_HOST", "DEPLOYMENT_USERNAME", "DEPLOYMENT_PASSWORD", "DEPLOYMENT_PATH") if not env.get(k)]
    if missing:
        sys.exit("missing in .env: " + ", ".join(missing))
    if env.get("DEPLOYMENT_PROTOCOL", "sftp").lower() not in ("sftp", "ssh"):
        sys.exit("DEPLOYMENT_PROTOCOL must be sftp")
    return {
        "host": env["DEPLOYMENT_HOST"],
        "port": int(env.get("DEPLOYMENT_PORT") or 22),
        "user": env["DEPLOYMENT_USERNAME"],
        "password": env["DEPLOYMENT_PASSWORD"],
        "path": env["DEPLOYMENT_PATH"].rstrip("/"),
    }


def connect(cfg):
    import paramiko

    client = paramiko.SSHClient()
    client.load_system_host_keys()
    # First contact: the server's key is remembered in deploy/known_hosts (not in git) and checked from then on.
    known = os.path.join(ROOT, "deploy", "known_hosts")
    if os.path.exists(known):
        client.load_host_keys(known)
    client.set_missing_host_key_policy(paramiko.AutoAddPolicy())
    client.connect(cfg["host"], port=cfg["port"], username=cfg["user"], password=cfg["password"],
                   look_for_keys=False, allow_agent=False, timeout=20)
    client.save_host_keys(known)
    return client


def run(client, command, timeout=600):
    """(exit code, stdout, stderr) of a command on the server."""
    _stdin, stdout, stderr = client.exec_command(command, timeout=timeout)
    out = stdout.read().decode("utf-8", "replace")
    err = stderr.read().decode("utf-8", "replace")
    return stdout.channel.recv_exit_status(), out, err


def sudo(client, cfg, command, timeout=600):
    """(exit code, output) of a command run as root: sudo reads the deploy password on stdin (never printed)."""
    quoted = "'" + command.replace("'", "'\\''") + "'"
    stdin, stdout, stderr = client.exec_command("sudo -S -p '' bash -c %s" % quoted, timeout=timeout)
    stdin.write(cfg["password"] + "\n")
    stdin.flush()
    out = stdout.read().decode("utf-8", "replace") + stderr.read().decode("utf-8", "replace")
    return stdout.channel.recv_exit_status(), out
