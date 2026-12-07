# Feat Effect Audit

## Current validation runthrough

The spell audit manifest now includes an in-order feat revalidation queue:

- 578 approved class feats across 20 classes
- 40 focus-related feats queued before the remaining 538 rows
- 0 currently validated; all 578 require revalidation against the expanded
  shared primitive and Focus Spell Runtime
- Evidence is recorded in `tests/fixtures/feat_audit_evidence.json`

Generate the combined spell and feat audit with:

```bash
php tests/spell_audit_manifest.php --output=/tmp/validation-audit.json
```

The `feat_validation.rows` entries use the same gates as the spell runthrough:
identity, catalog, prerequisites, eligibility, activation, resource cost,
targeting, check/save, effect resolution, lifecycle, progression, and UI.
Focus-related rows are prioritized because their entitlement, pool, spend,
heightening, and restore behavior now has one shared runtime owner.

## Legacy CharacterManager reference scan

Automated reference audit for feat definitions in CharacterManager constants.

- Total feats scanned: 162
- DISPLAY_OR_CONTEXT_ONLY: 1
- NO_EXTERNAL_REFERENCE: 161

Status guide:
- NO_EXTERNAL_REFERENCE: feat id is not referenced outside CharacterManager definitions.
- DISPLAY_OR_CONTEXT_ONLY: feat id appears outside definitions, but only in creation/sheet/context layers.
- CHECK_MANUAL: feat id appears in at least one mechanics-oriented service file and requires manual behavior validation.

| Source | Feat ID | Name | Status | Mechanics Refs | Other Refs |
|---|---|---|---|---|---|
| ANCESTRY_FEATS | adapted-cantrip | Adapted Cantrip | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | ancestral-longevity | Ancestral Longevity | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | animal-accomplice | Animal Accomplice | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | beak-adept | Beak Adept | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | burn-it | Burn It! | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | burrow-elocutionist | Burrow Elocutionist | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | cat-nap | Cat Nap | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | catfolk-lore | Catfolk Lore | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | catfolk-weapon-familiarity | Catfolk Weapon Familiarity | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | cheek-pouches | Cheek Pouches | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | city-scavenger | City Scavenger | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | communal-instinct | Communal Instinct | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | cooperative-nature | Cooperative Nature | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | cross-cultural-upbringing | Cross-Cultural Upbringing | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | distracting-shadows | Distracting Shadows | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | draconic-scout | Draconic Scout | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | draconic-ties | Draconic Ties | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | dwarven-lore | Dwarven Lore | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | dwarven-weapon-familiarity | Dwarven Weapon Familiarity | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | elf-atavism | Elf Atavism | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | elven-instincts | Elven Instincts | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | elven-lore | Elven Lore | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | elven-weapon-familiarity | Elven Weapon Familiarity | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | feline-eyes | Feline Eyes | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | feral-endurance | Feral Endurance | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | fey-fellowship | Fey Fellowship | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | first-world-magic | First World Magic | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | forest-step | Forest Step | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | forlorn | Forlorn | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | forlorn-half-elf | Forlorn Half-Elf | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | general-training | General Training | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | gnome-obsession | Gnome Obsession | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | gnome-weapon-familiarity | Gnome Weapon Familiarity | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | goblin-lore | Goblin Lore | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | goblin-scuttle | Goblin Scuttle | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | goblin-song | Goblin Song | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | goblin-weapon-familiarity | Goblin Weapon Familiarity | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | graceful-step | Graceful Step | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | halfling-lore | Halfling Lore | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | halfling-luck | Halfling Luck | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | halfling-weapon-familiarity | Halfling Weapon Familiarity | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | haughty-obstinacy | Haughty Obstinacy | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | hold-scarred | Hold-Scarred Orc | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | illusion-sense | Illusion Sense | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | intimidating-glare-half-orc | Intimidating Glare | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | junk-tinker | Junk Tinker | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | kobold-lore | Kobold Lore | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | kobold-weapon-familiarity | Kobold Weapon Familiarity | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | leshy-lore | Leshy Lore | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | mixed-heritage-adaptability | Mixed Heritage Adaptability | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | multitalented | Multitalented | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | natural-ambition | Natural Ambition | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | natural-skill | Natural Skill | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | nimble-elf | Nimble Elf | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | one-toed-hop | One-Toed Hop | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | orc-atavism | Orc Atavism | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | orc-ferocity | Orc Ferocity | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | orc-sight | Orc Sight | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | orc-superstition | Orc Superstition | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | orc-weapon-carnage | Orc Weapon Carnage | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | orc-weapon-familiarity | Orc Weapon Familiarity | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | orc-weapon-familiarity-half-orc | Orc Weapon Familiarity | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | otherworldly-magic | Otherworldly Magic | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | photosynthetic-recovery | Photosynthetic Recovery | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | ratfolk-lore | Ratfolk Lore | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | ratfolk-weapon-familiarity | Ratfolk Weapon Familiarity | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | rock-runner | Rock Runner | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | rooted-resilience | Rooted Resilience | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | scar-thickened | Scar-Thickened | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | scrounger | Scrounger | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | seedpod | Seedpod | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | sky-bridge-runner | Sky-Bridge Runner | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | snare-setter | Snare Setter | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | squawk | Squawk | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | stonecunning | Stonecunning | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | sure-feet | Sure Feet | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | tengu-lore | Tengu Lore | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | tengu-weapon-familiarity | Tengu Weapon Familiarity | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | titan-slinger | Titan Slinger | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | tunnel-runner | Tunnel Runner | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | tunnel-vision | Tunnel Vision | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | unburdened-iron | Unburdened Iron | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | unconventional-weaponry | Unconventional Weaponry | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | unfettered-halfling | Unfettered Halfling | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | unwavering-mien | Unwavering Mien | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | unyielding-will | Unyielding Will | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | vengeful-hatred | Vengeful Hatred | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | verdant-voice | Verdant Voice | NO_EXTERNAL_REFERENCE |  |  |
| ANCESTRY_FEATS | well-groomed | Well-Groomed | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | animal-companion | Animal Companion | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | counterspell | Counterspell | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | crossbow-ace | Crossbow Ace | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | double-slice | Double Slice | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | eschew-materials | Eschew Materials | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | exacting-strike | Exacting Strike | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | familiar | Familiar | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | hand-of-the-apprentice | Hand of the Apprentice | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | hunted-shot | Hunted Shot | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | monster-hunter | Monster Hunter | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | nimble-dodge | Nimble Dodge | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | point-blank-shot | Point-Blank Shot | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | power-attack | Power Attack | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | reach-spell | Reach Spell | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | reactive-shield | Reactive Shield | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | snagging-strike | Snagging Strike | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | trap-finder | Trap Finder | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | twin-feint | Twin Feint | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | twin-takedown | Twin Takedown | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | widen-spell | Widen Spell | NO_EXTERNAL_REFERENCE |  |  |
| CLASS_FEATS | you-re-next | You\ | NO_EXTERNAL_REFERENCE |  |  |
| GENERAL_FEATS | adopted-ancestry | Adopted Ancestry | NO_EXTERNAL_REFERENCE |  |  |
| GENERAL_FEATS | armor-proficiency | Armor Proficiency | NO_EXTERNAL_REFERENCE |  |  |
| GENERAL_FEATS | breath-control | Breath Control | NO_EXTERNAL_REFERENCE |  |  |
| GENERAL_FEATS | canny-acumen | Canny Acumen | NO_EXTERNAL_REFERENCE |  |  |
| GENERAL_FEATS | diehard | Diehard | NO_EXTERNAL_REFERENCE |  |  |
| GENERAL_FEATS | fast-recovery | Fast Recovery | NO_EXTERNAL_REFERENCE |  |  |
| GENERAL_FEATS | feather-step | Feather Step | NO_EXTERNAL_REFERENCE |  |  |
| GENERAL_FEATS | fleet | Fleet | NO_EXTERNAL_REFERENCE |  |  |
| GENERAL_FEATS | incredible-initiative | Incredible Initiative | NO_EXTERNAL_REFERENCE |  |  |
| GENERAL_FEATS | ride | Ride | NO_EXTERNAL_REFERENCE |  |  |
| GENERAL_FEATS | shield-block | Shield Block | NO_EXTERNAL_REFERENCE |  |  |
| GENERAL_FEATS | toughness | Toughness | NO_EXTERNAL_REFERENCE |  |  |
| GENERAL_FEATS | weapon-proficiency | Weapon Proficiency | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | assurance | Assurance | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | bargain-hunter | Bargain Hunter | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | cat-fall | Cat Fall | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | charming-liar | Charming Liar | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | combat-climber | Combat Climber | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | courtly-graces | Courtly Graces | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | experienced-smuggler | Experienced Smuggler | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | experienced-tracker | Experienced Tracker | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | fascinating-performance | Fascinating Performance | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | forager | Forager | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | group-impression | Group Impression | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | hefty-hauler | Hefty Hauler | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | hobnobber | Hobnobber | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | intimidating-glare | Intimidating Glare | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | lengthy-diversion | Lengthy Diversion | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | lie-to-me | Lie to Me | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | multilingual | Multilingual | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | natural-medicine | Natural Medicine | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | oddity-identification | Oddity Identification | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | pickpocket | Pickpocket | DISPLAY_OR_CONTEXT_ONLY |  | src/Service/NarrationEngine.php |
| SKILL_FEATS | quick-identification | Quick Identification | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | quick-jump | Quick Jump | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | rapid-mantel | Rapid Mantel | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | read-lips | Read Lips | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | recognize-spell | Recognize Spell | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | sign-language | Sign Language | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | snare-crafting | Snare Crafting | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | specialty-crafting | Specialty Crafting | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | steady-balance | Steady Balance | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | streetwise | Streetwise | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | student-of-the-canon | Student of the Canon | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | subtle-theft | Subtle Theft | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | survey-wildlife | Survey Wildlife | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | terrain-expertise | Terrain Expertise | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | titan-wrestler | Titan Wrestler | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | train-animal | Train Animal | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | trick-magic-item | Trick Magic Item | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | underwater-marauder | Underwater Marauder | NO_EXTERNAL_REFERENCE |  |  |
| SKILL_FEATS | virtuosic-performer | Virtuosic Performer | NO_EXTERNAL_REFERENCE |  |  |