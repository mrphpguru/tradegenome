"""Connection settings for the Sentinel store, read at run time from local configuration — never copied into source.

Order: `bots/tradegenome_sentinel/.env` (SENTINEL_DB_HOST/PORT/DATABASE/USER/PASSWORD — the intended least-privilege
`sentinel_writer` account once it exists), else the Laravel `.env` (DB_HOST/PORT/DATABASE/USERNAME/PASSWORD).
`describe()` never includes the password.
"""
from __future__ import annotations

from dataclasses import dataclass
from pathlib import Path

REPO = Path(__file__).resolve().parents[3]
SENTINEL_ENV = REPO / "bots" / "tradegenome_sentinel" / ".env"
LARAVEL_ENV = REPO / ".env"


def _read_env(path: Path) -> dict:
    out = {}
    if not path.exists():
        return out
    for line in path.read_text(encoding="utf-8").splitlines():
        if "=" in line and not line.lstrip().startswith("#"):
            k, v = line.split("=", 1)
            out[k.strip()] = v.strip().strip('"').strip("'")
    return out


@dataclass(frozen=True)
class Settings:
    host: str
    port: int
    database: str
    user: str
    password: str
    source: str

    def describe(self) -> str:
        return f"{self.user}@{self.host}:{self.port}/{self.database} (credentials from {self.source})"


def settings() -> Settings:
    s = _read_env(SENTINEL_ENV)
    if s.get("SENTINEL_DB_USER"):
        return Settings(s.get("SENTINEL_DB_HOST", "127.0.0.1"), int(s.get("SENTINEL_DB_PORT", "3306")),
                        s.get("SENTINEL_DB_DATABASE", "tradegenome"), s["SENTINEL_DB_USER"],
                        s.get("SENTINEL_DB_PASSWORD", ""), "bots/tradegenome_sentinel/.env")
    e = _read_env(LARAVEL_ENV)
    return Settings(e.get("DB_HOST", "127.0.0.1"), int(e.get("DB_PORT", "3306")), e.get("DB_DATABASE", "tradegenome"),
                    e.get("DB_USERNAME", ""), e.get("DB_PASSWORD", ""), "Laravel .env")


def connect(cfg: Settings | None = None):
    import MySQLdb  # mysqlclient, the C driver: about twice PyMySQL's read speed, identical values (measured 22 Nov 2026)

    cfg = cfg or settings()
    if cfg.database != "tradegenome":
        raise RuntimeError(f"refusing to write Sentinel data to database {cfg.database!r}; expected 'tradegenome'")
    return MySQLdb.connect(host=cfg.host, port=cfg.port, user=cfg.user, password=cfg.password, database=cfg.database,
                           charset="utf8mb4", autocommit=False)
