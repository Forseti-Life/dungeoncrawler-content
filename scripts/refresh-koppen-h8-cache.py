#!/usr/bin/env python3
"""
Refresh local Koppen-Geiger climate lookup for active H3 r8 cells.

The loader samples the Beck et al. present-day 0.083 degree raster at H3 r8
cell centers currently needed by canonical runtime scope.
"""

from __future__ import annotations

import json
import os
import shlex
import subprocess
import sys
from pathlib import Path

import tifffile


ROOT = Path("/home/ubuntu/forseti.life/dungeoncrawler-content")
DRUSH = Path("/var/www/html/dungeoncrawler/vendor/bin/drush")
ZIP_PATH = ROOT / "data/koppen-geiger/Beck_KG_V1.zip"
TIF_PATH = ROOT / "data/koppen-geiger/Beck_KG_V1_present_0p083.tif"
SOURCE_DATASET = "koppen_geiger_v1"
SOURCE_RESOLUTION = "0p083"
GRID_STEP_DEGREES = 1.0 / 12.0
ROWS = 2160
COLS = 4320

LEGEND = {
    0: ("NODATA", "No climate data", "No data", "178 178 178"),
    1: ("Af", "Tropical, rainforest", "Tropical", "0 0 255"),
    2: ("Am", "Tropical, monsoon", "Tropical", "0 120 255"),
    3: ("Aw", "Tropical, savannah", "Tropical", "70 170 250"),
    4: ("BWh", "Arid, desert, hot", "Arid", "255 0 0"),
    5: ("BWk", "Arid, desert, cold", "Arid", "255 150 150"),
    6: ("BSh", "Arid, steppe, hot", "Arid", "245 165 0"),
    7: ("BSk", "Arid, steppe, cold", "Arid", "255 220 100"),
    8: ("Csa", "Temperate, dry summer, hot summer", "Temperate", "255 255 0"),
    9: ("Csb", "Temperate, dry summer, warm summer", "Temperate", "200 200 0"),
    10: ("Csc", "Temperate, dry summer, cold summer", "Temperate", "150 150 0"),
    11: ("Cwa", "Temperate, dry winter, hot summer", "Temperate", "150 255 150"),
    12: ("Cwb", "Temperate, dry winter, warm summer", "Temperate", "100 200 100"),
    13: ("Cwc", "Temperate, dry winter, cold summer", "Temperate", "50 150 50"),
    14: ("Cfa", "Temperate, no dry season, hot summer", "Temperate", "200 255 80"),
    15: ("Cfb", "Temperate, no dry season, warm summer", "Temperate", "100 255 80"),
    16: ("Cfc", "Temperate, no dry season, cold summer", "Temperate", "50 200 0"),
    17: ("Dsa", "Cold, dry summer, hot summer", "Cold", "255 0 255"),
    18: ("Dsb", "Cold, dry summer, warm summer", "Cold", "200 0 200"),
    19: ("Dsc", "Cold, dry summer, cold summer", "Cold", "150 50 150"),
    20: ("Dsd", "Cold, dry summer, very cold winter", "Cold", "150 100 150"),
    21: ("Dwa", "Cold, dry winter, hot summer", "Cold", "170 175 255"),
    22: ("Dwb", "Cold, dry winter, warm summer", "Cold", "90 120 220"),
    23: ("Dwc", "Cold, dry winter, cold summer", "Cold", "75 80 180"),
    24: ("Dwd", "Cold, dry winter, very cold winter", "Cold", "50 0 135"),
    25: ("Dfa", "Cold, no dry season, hot summer", "Cold", "0 255 255"),
    26: ("Dfb", "Cold, no dry season, warm summer", "Cold", "55 200 255"),
    27: ("Dfc", "Cold, no dry season, cold summer", "Cold", "0 125 125"),
    28: ("Dfd", "Cold, no dry season, very cold winter", "Cold", "0 70 95"),
    29: ("ET", "Polar, tundra", "Polar", "178 178 178"),
    30: ("EF", "Polar, frost", "Polar", "102 102 102"),
}


def run(command: str) -> str:
    return subprocess.check_output(command, shell=True, text=True)


def drush_eval(php_code: str) -> str:
    command = f"{shlex.quote(str(DRUSH))} php:eval {shlex.quote(php_code)}"
    return run(command).strip()


def ensure_raster_present() -> None:
    if TIF_PATH.exists():
        return
    if not ZIP_PATH.exists():
        raise SystemExit(f"Missing Koppen-Geiger zip: {ZIP_PATH}")
    TIF_PATH.parent.mkdir(parents=True, exist_ok=True)
    unzip_cmd = (
        f"cd {shlex.quote(str(TIF_PATH.parent))} && "
        f"unzip -o -j {shlex.quote(str(ZIP_PATH))} Beck_KG_V1_present_0p083.tif >/dev/null"
    )
    run(unzip_cmd)
    if not TIF_PATH.exists():
        raise SystemExit(f"Failed to extract raster from {ZIP_PATH}")


def load_h8_centers() -> list[dict]:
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
    $rows = [];
    foreach (array_keys($h8) as $cell) {
      $center = H3SpatialHelper::h3CellCenter($cell);
      $rows[] = [
        'h3_index_h8' => $cell,
        'latitude' => (float) $center['latitude'],
        'longitude' => (float) $center['longitude'],
      ];
    }
    usort($rows, static fn(array $a, array $b): int => strcmp($a['h3_index_h8'], $b['h3_index_h8']));
    echo json_encode($rows), PHP_EOL;
    """
    rows = json.loads(drush_eval(php))
    if not isinstance(rows, list):
        raise SystemExit("Failed to load H3 centers via drush.")
    return rows


def climate_at(lat: float, lon: float, raster) -> int:
    col = int((lon + 180.0) / GRID_STEP_DEGREES)
    row = int((90.0 - lat) / GRID_STEP_DEGREES)
    if col < 0:
        col = 0
    elif col >= COLS:
        col = COLS - 1
    if row < 0:
        row = 0
    elif row >= ROWS:
        row = ROWS - 1
    return int(raster[row, col])


def build_rows(h8_centers: list[dict], raster) -> list[dict]:
    rows = []
    for cell in h8_centers:
        value = climate_at(float(cell["latitude"]), float(cell["longitude"]), raster)
        if value not in LEGEND:
            raise SystemExit(f"Unexpected climate class value {value} for {cell['h3_index_h8']}")
        code, label, group, color_rgb = LEGEND[value]
        rows.append(
            {
                "h3_index_h8": str(cell["h3_index_h8"]).lower(),
                "source_dataset": SOURCE_DATASET,
                "source_resolution": SOURCE_RESOLUTION,
                "climate_value": value,
                "climate_code": code,
                "climate_label": label,
                "climate_group": group,
                "color_rgb": color_rgb,
            }
        )
    return rows


def apply_rows(rows: list[dict]) -> None:
    payload = json.dumps(rows, separators=(",", ":"))
    php = f"""
    $rows = json_decode({json.dumps(payload)}, TRUE, 512, JSON_THROW_ON_ERROR);
    $db = \\Drupal::database();
    $tx = $db->startTransaction();
    $db->truncate('dungeoncrawler_content_koppen_h8_lookup')->execute();
    $now = time();
    foreach ($rows as $row) {{
      $db->insert('dungeoncrawler_content_koppen_h8_lookup')->fields([
        'h3_index_h8' => (string) $row['h3_index_h8'],
        'source_dataset' => (string) $row['source_dataset'],
        'source_resolution' => (string) $row['source_resolution'],
        'climate_value' => (int) $row['climate_value'],
        'climate_code' => (string) $row['climate_code'],
        'climate_label' => (string) $row['climate_label'],
        'climate_group' => (string) $row['climate_group'],
        'color_rgb' => (string) $row['color_rgb'],
        'created' => $now,
        'updated' => $now,
      ])->execute();
    }}
    echo json_encode(['rows_loaded' => count($rows)]), PHP_EOL;
    """
    print(drush_eval(php))


def main() -> int:
    if not DRUSH.exists():
        raise SystemExit(f"Missing drush executable: {DRUSH}")
    ensure_raster_present()
    h8_centers = load_h8_centers()
    raster = tifffile.imread(TIF_PATH)
    if raster.shape != (ROWS, COLS):
        raise SystemExit(f"Unexpected raster shape {raster.shape}, expected {(ROWS, COLS)}")
    rows = build_rows(h8_centers, raster)
    apply_rows(rows)
    distinct = sorted({row["climate_code"] for row in rows})
    print(
        json.dumps(
            {
                "h8_cells": len(rows),
                "distinct_climate_codes": len(distinct),
                "climate_codes": distinct,
            },
            separators=(",", ":"),
        )
    )
    return 0


if __name__ == "__main__":
    sys.exit(main())
