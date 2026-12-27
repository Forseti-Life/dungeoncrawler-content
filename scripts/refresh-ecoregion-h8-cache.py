#!/usr/bin/env python3
"""
Refresh local ecoregion lookup cache for active DungeonCrawler H3 scope.

The loader intentionally does not ingest full global H3 coverage. It computes
the h8 set currently needed by canonical runtime data (res14 room cells plus
published district origins), fetches matching rows from Source Coop H3 parquet
assets, normalizes into local reference tables, and marks one selected region
per h8 using dataset priority:

  1. EPA Level 4
  2. EPA Level 3
  3. WWF global
"""

from __future__ import annotations

import argparse
import json
import os
import shlex
import subprocess
import sys
import tempfile
from dataclasses import dataclass
from typing import Dict, Iterable, List, Tuple

try:
    import duckdb
except ModuleNotFoundError as exc:
    raise SystemExit(
        "Missing python dependency 'duckdb'. Install it in a virtualenv and run:\n"
        "  <venv>/bin/python scripts/refresh-ecoregion-h8-cache.py --apply"
    ) from exc


DEFAULT_DRUSH = "/var/www/html/dungeoncrawler/vendor/bin/drush"


@dataclass(frozen=True)
class SourceSpec:
    dataset: str
    priority: int
    parquet_path: str
    region_code_expr: str
    region_name_expr: str
    biome_expr: str
    realm_expr: str
    environment_expr: str


SOURCES: Tuple[SourceSpec, ...] = (
    SourceSpec(
        dataset="epa_l4",
        priority=1,
        parquet_path="s3://public-ecoregion/epa-ecoregions-l4/hex/h0=*/data_0.parquet",
        region_code_expr="US_L4CODE",
        region_name_expr="US_L4NAME",
        biome_expr="NA_L1NAME",
        realm_expr="'Nearctic'",
        environment_expr="NA_L2NAME",
    ),
    SourceSpec(
        dataset="epa_l3",
        priority=2,
        parquet_path="s3://public-ecoregion/epa-ecoregions-l3/hex/h0=*/data_0.parquet",
        region_code_expr="US_L3CODE",
        region_name_expr="US_L3NAME",
        biome_expr="NA_L1NAME",
        realm_expr="'Nearctic'",
        environment_expr="NA_L2NAME",
    ),
    SourceSpec(
        dataset="wwf",
        priority=3,
        parquet_path="s3://public-ecoregion/ecoregion/hex/h0=*/data_0.parquet",
        region_code_expr="CAST(ECO_ID AS VARCHAR)",
        region_name_expr="ECO_NAME",
        biome_expr="BIOME_NAME",
        realm_expr="REALM",
        environment_expr="NNH_NAME",
    ),
)


def run_shell(command: str) -> str:
    return subprocess.check_output(command, shell=True, text=True)


def drush_eval(drush_path: str, php_code: str) -> str:
    quoted = shlex.quote(php_code)
    command = f"{shlex.quote(drush_path)} php:eval {quoted}"
    return run_shell(command).strip()


def fetch_required_h8_cells(drush_path: str) -> List[str]:
    php = r"""
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
$db = \Drupal::database();
$h8 = [];
$res14 = $db->select('dungeoncrawler_content_h3_room_cells', 'h')
  ->fields('h', ['h3_index'])
  ->condition('h3_resolution', 14)
  ->distinct()
  ->execute();
while (($row = $res14->fetchAssoc()) !== FALSE) {
  $h8[H3SpatialHelper::h3CellParent((string) $row['h3_index'], 8)] = TRUE;
}
$districts = $db->select('dungeoncrawler_content_dungeons', 'd')
  ->fields('d', ['dungeon_data', 'publication_status'])
  ->condition('publication_status', 'published')
  ->execute();
while (($row = $districts->fetchAssoc()) !== FALSE) {
  $data = json_decode((string) $row['dungeon_data'], TRUE);
  $origin = $data['metadata']['h3_origin'] ?? NULL;
  if (is_array($origin)
    && is_numeric($origin['latitude'] ?? NULL)
    && is_numeric($origin['longitude'] ?? NULL)) {
    $h10 = H3SpatialHelper::latLngToH3Index(
      (float) $origin['latitude'],
      (float) $origin['longitude'],
      10
    );
    $h8[H3SpatialHelper::h3CellParent($h10, 8)] = TRUE;
  }
}
$list = array_keys($h8);
sort($list);
echo json_encode($list), PHP_EOL;
"""
    out = drush_eval(drush_path, php)
    cells = json.loads(out)
    if not isinstance(cells, list):
        raise RuntimeError("Expected JSON array of h8 cells from drush php:eval.")
    for cell in cells:
        if not isinstance(cell, str):
            raise RuntimeError("Non-string h8 cell returned by drush php:eval.")
    return cells


def build_duckdb_connection() -> duckdb.DuckDBPyConnection:
    con = duckdb.connect()
    con.execute("INSTALL httpfs;")
    con.execute("LOAD httpfs;")
    con.execute("SET s3_region='us-east-1';")
    con.execute("SET s3_url_style='path';")
    con.execute("SET s3_endpoint='s3-west.nrp-nautilus.io';")
    con.execute("SET s3_use_ssl=true;")
    con.execute("SET s3_access_key_id='';")
    con.execute("SET s3_secret_access_key='';")
    return con


def normalize_records(h8_cells: List[str]) -> Tuple[List[dict], List[dict], dict]:
    if not h8_cells:
        raise RuntimeError("No h8 cells requested; cannot build lookup cache.")
    h8_uints = [int(x, 16) for x in h8_cells]
    h8_sql = ",".join(str(x) for x in h8_uints)

    con = build_duckdb_connection()
    regions: Dict[Tuple[str, str], dict] = {}
    lookup_rows: Dict[Tuple[str, str, str], dict] = {}
    selected_per_h8: Dict[str, Tuple[int, str, str]] = {}

    for source in SOURCES:
        query = f"""
        SELECT
          h8,
          {source.region_code_expr} AS region_code,
          {source.region_name_expr} AS region_name,
          {source.biome_expr} AS biome_name,
          {source.realm_expr} AS realm_name,
          {source.environment_expr} AS environment_type
        FROM read_parquet('{source.parquet_path}', hive_partitioning=1)
        WHERE h8 IN ({h8_sql})
        """
        for h8, code, name, biome, realm, env_type in con.execute(query).fetchall():
            if code is None:
                continue
            code_s = str(code).strip()
            if code_s == "":
                continue
            h8_hex = format(int(h8), "x").lower()
            region_key = (source.dataset, code_s)
            if region_key not in regions:
                regions[region_key] = {
                    "source_dataset": source.dataset,
                    "region_code": code_s,
                    "region_name": "" if name is None else str(name),
                    "biome_name": None if biome is None else str(biome),
                    "realm_name": None if realm is None else str(realm),
                    "environment_type": None if env_type is None else str(env_type),
                    "attributes_json": None,
                }
            lookup_key = (h8_hex, source.dataset, code_s)
            lookup_rows[lookup_key] = {
                "h3_index_h8": h8_hex,
                "source_dataset": source.dataset,
                "source_priority": source.priority,
                "region_code": code_s,
            }
            candidate = (source.priority, code_s, source.dataset)
            current = selected_per_h8.get(h8_hex)
            if current is None or candidate < current:
                selected_per_h8[h8_hex] = candidate

    normalized_lookup: List[dict] = []
    for row in lookup_rows.values():
        pick = selected_per_h8.get(row["h3_index_h8"])
        row["selected"] = int(
            pick is not None
            and pick[0] == row["source_priority"]
            and pick[1] == row["region_code"]
            and pick[2] == row["source_dataset"]
        )
        normalized_lookup.append(row)

    summary = {
        "h8_cells_requested": len(h8_cells),
        "h8_cells_with_selection": len(selected_per_h8),
        "h8_cells_without_selection": len(h8_cells) - len(selected_per_h8),
        "regions_normalized": len(regions),
        "lookup_rows": len(normalized_lookup),
    }

    return list(regions.values()), normalized_lookup, summary


def apply_to_database(drush_path: str, regions: List[dict], lookup_rows: List[dict]) -> None:
    with tempfile.NamedTemporaryFile("w", delete=False, suffix=".json") as rf:
        json.dump(regions, rf, separators=(",", ":"))
        regions_path = rf.name
    with tempfile.NamedTemporaryFile("w", delete=False, suffix=".json") as lf:
        json.dump(lookup_rows, lf, separators=(",", ":"))
        lookup_path = lf.name
    try:
        php = f"""
        $regions = json_decode(file_get_contents('{regions_path}'), TRUE, 512, JSON_THROW_ON_ERROR);
        $lookup = json_decode(file_get_contents('{lookup_path}'), TRUE, 512, JSON_THROW_ON_ERROR);
        $db = \\Drupal::database();
        $tx = $db->startTransaction();
        $now = time();
        $db->truncate('dungeoncrawler_content_ecoregion_h8_lookup')->execute();
        $db->truncate('dungeoncrawler_content_ecoregion_regions')->execute();
        $region_ids = [];
        foreach ($regions as $region) {{
          $id = $db->insert('dungeoncrawler_content_ecoregion_regions')->fields([
            'source_dataset' => (string) $region['source_dataset'],
            'region_code' => (string) $region['region_code'],
            'region_name' => (string) $region['region_name'],
            'biome_name' => $region['biome_name'] === NULL ? NULL : (string) $region['biome_name'],
            'realm_name' => $region['realm_name'] === NULL ? NULL : (string) $region['realm_name'],
            'environment_type' => $region['environment_type'] === NULL ? NULL : (string) $region['environment_type'],
            'attributes_json' => $region['attributes_json'] === NULL ? NULL : (string) $region['attributes_json'],
            'created' => $now,
            'updated' => $now,
          ])->execute();
          $region_ids[$region['source_dataset'] . ':' . $region['region_code']] = (int) $id;
        }}
        foreach ($lookup as $row) {{
          $key = $row['source_dataset'] . ':' . $row['region_code'];
          if (!isset($region_ids[$key])) {{
            throw new \\RuntimeException('Missing region key: ' . $key);
          }}
          $db->insert('dungeoncrawler_content_ecoregion_h8_lookup')->fields([
            'h3_index_h8' => (string) $row['h3_index_h8'],
            'source_dataset' => (string) $row['source_dataset'],
            'source_priority' => (int) $row['source_priority'],
            'region_id' => $region_ids[$key],
            'selected' => (int) $row['selected'],
            'created' => $now,
            'updated' => $now,
          ])->execute();
        }}
        echo json_encode(['regions_loaded' => count($regions), 'lookup_loaded' => count($lookup)]), PHP_EOL;
        """
        print(drush_eval(drush_path, php))
    finally:
        for path in (regions_path, lookup_path):
            try:
                os.unlink(path)
            except FileNotFoundError:
                pass


def main(argv: Iterable[str]) -> int:
    parser = argparse.ArgumentParser(description="Refresh local ecoregion h8 cache.")
    parser.add_argument("--drush", default=DEFAULT_DRUSH, help="Path to drush executable.")
    parser.add_argument(
        "--apply",
        action="store_true",
        help="Write normalized results into local DB tables.",
    )
    args = parser.parse_args(list(argv))

    if not os.path.exists(args.drush):
        raise SystemExit(f"Drush path does not exist: {args.drush}")

    h8_cells = fetch_required_h8_cells(args.drush)
    regions, lookup_rows, summary = normalize_records(h8_cells)
    print(json.dumps(summary, separators=(",", ":")))

    if args.apply:
        apply_to_database(args.drush, regions, lookup_rows)

    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
