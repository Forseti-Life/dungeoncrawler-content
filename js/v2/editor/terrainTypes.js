export const TERRAIN_TYPES = [
  'stone_floor', 'rough_stone', 'smooth_stone', 'dirt', 'grass', 'mud', 'sand', 'snow',
  'water_shallow', 'water_deep', 'ice', 'lava', 'fungal_growth', 'bone',
  'crystal', 'metal_grate', 'wooden_floor', 'carpet', 'rubble', 'stairs',
  'noplatform', 'open_air', 'void', 'wall', 'fence',
];

export const TERRAIN_LABELS = {
  stairs: 'Stairs (slope from adjacent elevations)',
  stairs_up: 'Stairs (legacy; direction from elevation)',
  stairs_down: 'Stairs (legacy; direction from elevation)',
  noplatform: 'No platform (neither floor)',
  open_air: 'Open Air (20+ ft fall)',
  fence: 'Fence',
  grass: 'Grass',
};

export const LIGHTING_LEVELS = ['bright_light', 'dim_light', 'darkness', 'magical_darkness'];

export function formatTerrainLabel(value) {
  return TERRAIN_LABELS[value] || String(value || '').replace(/_/g, ' ');
}
