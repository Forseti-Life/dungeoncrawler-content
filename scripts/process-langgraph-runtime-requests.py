#!/usr/bin/env python3
from __future__ import annotations

import os
import sys
from pathlib import Path


def main() -> int:
    repo_root = Path(__file__).resolve().parent.parent
    hq_root = Path(
        os.environ.get("COPILOT_HQ_ROOT")
        or repo_root.parent / "copilot-hq"
    ).resolve()
    worker = hq_root / "scripts" / "process-langgraph-runtime-requests.py"
    if not worker.is_file():
        raise RuntimeError(f"Canonical LangGraph runtime worker not found: {worker}")
    os.execv(
        sys.executable,
        [sys.executable, str(worker), *sys.argv[1:]],
    )


if __name__ == "__main__":
    raise SystemExit(main())
