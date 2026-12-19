#!/usr/bin/env python3
"""Leafole Social - centralized build.

Targets:
  topicos-k   Build Tópicos K  -> "Tópicos K/Aplicação final/"
  topicos-a   Build Tópicos A  -> "Tópicos A/Aplicação final/"
  all         Build both clients
  dist        Build both clients + assemble a distributable folder (./dist)

Rules:
- Each client is built separately.
- Source files under "Frontend/" are never modified.
- Outputs for K and A are never mixed.
- Reproducible: output is cleaned before copy.
"""

from __future__ import annotations

import argparse
import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parent

CLIENTS = {
    "topicos-k": {
        "name": "Tópicos K",
        "src": ROOT / "Tópicos K" / "Frontend",
        "out": ROOT / "Tópicos K" / "Aplicação final",
    },
    "topicos-a": {
        "name": "Tópicos A",
        "src": ROOT / "Tópicos A" / "Frontend",
        "out": ROOT / "Tópicos A" / "Aplicação final",
    },
}


def clean_dir(path: Path) -> None:
    if path.exists():
        shutil.rmtree(path)
    path.mkdir(parents=True, exist_ok=True)


def build_client(key: str) -> None:
    c = CLIENTS[key]
    src = c["src"]
    out = c["out"]
    if not src.exists():
        raise SystemExit(f"Fonte não encontrada: {src}")
    clean_dir(out)
    # copy frontend files
    for item in src.rglob("*"):
        rel = item.relative_to(src)
        dest = out / rel
        if item.is_dir():
            dest.mkdir(parents=True, exist_ok=True)
        else:
            dest.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(item, dest)
    print(f"[ok] {c['name']} -> {out}")


def build_dist() -> None:
    dist = ROOT / "dist"
    clean_dir(dist)
    # server (Sociverso) - copy needed parts, exclude local db/config
    soc_out = dist / "Sociverso"
    for sub in ["API", "Core", "Database", "SPEC"]:
        src = ROOT / "Sociverso" / sub
        if src.exists():
            shutil.copytree(src, soc_out / sub, ignore=shutil.ignore_patterns("*.db", "*.db-wal", "*.db-shm", "config.php"))
    # config example
    shutil.copy2(ROOT / "Sociverso" / "config.example.php", soc_out / "config.example.php")
    # clients
    for key in CLIENTS:
        c = CLIENTS[key]
        shutil.copytree(c["out"], dist / c["name"] / "Aplicação final")
    # root docs
    for name in ["README.md", "ARCHITECTURE.md", "LICENSE"]:
        p = ROOT / name
        if p.exists():
            shutil.copy2(p, dist / name)
    print(f"[ok] dist -> {dist}")


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(prog="build.py", description="Leafole Social build")
    parser.add_argument("target", choices=["topicos-k", "topicos-a", "all", "dist"], help="Build target")
    args = parser.parse_args(argv)

    targets = [args.target] if args.target in CLIENTS else (list(CLIENTS.keys()) if args.target in ("all", "dist") else [])
    for t in targets:
        build_client(t)
    if args.target == "dist":
        build_dist()
    return 0


if __name__ == "__main__":
    import sys
    raise SystemExit(main(sys.argv[1:]))
