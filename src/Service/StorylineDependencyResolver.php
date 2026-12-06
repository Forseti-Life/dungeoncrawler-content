<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Resolves a storyline's exact, transitive publication dependencies.
 */
final class StorylineDependencyResolver {

  public function __construct(private readonly StorylinePublicationStorage $publications) {}

  /**
   * Prevents treating dependent storylines as standalone before composition.
   */
  public static function assertCompositionAvailable(string $template_id, array $definition): void {
    $metadata = array_key_exists('metadata', $definition) ? $definition['metadata'] : [];
    if (!is_array($metadata)) {
      throw new \UnexpectedValueException('storyline_dependency_metadata_invalid:' . $template_id);
    }
    if (!array_key_exists('storyline_dependencies', $metadata)) {
      return;
    }
    $dependencies = $metadata['storyline_dependencies'];
    if (!is_array($dependencies) || !array_is_list($dependencies)) {
      throw new \UnexpectedValueException('storyline_dependency_list_invalid:' . $template_id);
    }
    if ($dependencies !== []) {
      throw new \DomainException('storyline_dependency_composition_not_ready:' . $template_id);
    }
  }

  /**
   * Returns dependencies in owner-before-dependent order.
   *
   * The root may be an unpublished draft projection; all dependencies must be
   * immutable stored publications. This resolves the graph only, not the
   * completeness or compatibility of its object manifests.
   */
  public function resolve(string $template_id, array $definition): array {
    if ($template_id === '' || trim($template_id) !== $template_id || ($definition['template_id'] ?? NULL) !== $template_id) {
      throw new \InvalidArgumentException('storyline_dependency_root_identity_invalid:' . $template_id);
    }
    $pins = [];
    $active = [$template_id => TRUE];
    $resolved = [];
    $visit = function (array $node, string $owner) use (&$visit, &$pins, &$active, &$resolved): void {
      $metadata = array_key_exists('metadata', $node) ? $node['metadata'] : [];
      if (!is_array($metadata)) {
        throw new \UnexpectedValueException('storyline_dependency_metadata_invalid:' . $owner);
      }
      $dependencies = array_key_exists('storyline_dependencies', $metadata) ? $metadata['storyline_dependencies'] : [];
      if (!is_array($dependencies) || !array_is_list($dependencies)) {
        throw new \UnexpectedValueException('storyline_dependency_list_invalid:' . $owner);
      }
      $direct = [];
      foreach ($dependencies as $dependency) {
        if (!is_array($dependency)
          || !is_string($dependency['template_id'] ?? NULL)
          || trim($dependency['template_id']) !== $dependency['template_id']
          || $dependency['template_id'] === ''
          || (!is_string($dependency['version'] ?? NULL) && !is_string($dependency['publication_id'] ?? NULL))) {
          throw new \UnexpectedValueException('storyline_dependency_reference_invalid:' . $owner);
        }
        $id = $dependency['template_id'];
        $publication = isset($dependency['version'])
          ? $this->publications->loadVersion($id, $dependency['version'])
          : $this->publications->load($id, $dependency['publication_id']);
        $publication_id = $publication['publication_id'];
        if (isset($direct[$id])) {
          throw new \UnexpectedValueException('storyline_dependency_duplicate:' . $owner . ':' . $id);
        }
        $direct[$id] = TRUE;
        if (isset($active[$id])) {
          throw new \UnexpectedValueException('storyline_dependency_cycle:' . $owner . ':' . $id);
        }
        if (isset($pins[$id])) {
          if ($pins[$id] !== $publication_id) {
            throw new \UnexpectedValueException('storyline_dependency_version_conflict:' . $id);
          }
          continue;
        }
        $pins[$id] = $publication_id;
        if (!$publication['is_publication']) {
          throw new \UnexpectedValueException('storyline_dependency_publication_unverified:' . $id . ':' . $publication_id);
        }
        $active[$id] = TRUE;
        $visit($publication['template_data'], $id);
        unset($active[$id]);
        $resolved[] = $publication;
      }
    };
    $visit($definition, $template_id);
    return $resolved;
  }

}
