<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Applies strictly additive JSON-pointer operations to a copy of an object.
 */
final class StorylineAdditiveOverlayService {

  /**
   * Adds absent object properties or appends to existing arrays.
   *
   * This validates structural additivity only; object-specific validation and
   * publication attestation must still be performed by the calling authority.
   *
   * @param array<int, array{op:string,path:string,value:mixed}> $operations
   */
  public function apply(array $source, array $operations): array {
    if (!array_is_list($operations)) {
      throw new \InvalidArgumentException('storyline_overlay_operations_invalid');
    }
    $document = json_decode($this->encode($source), FALSE, 512, JSON_THROW_ON_ERROR);
    if (!$document instanceof \stdClass) {
      throw new \InvalidArgumentException('storyline_overlay_source_invalid');
    }
    foreach ($operations as $index => $operation) {
      if (!is_array($operation) || ($operation['op'] ?? NULL) !== 'add'
        || !is_string($operation['path'] ?? NULL) || !str_starts_with($operation['path'], '/')
        || !array_key_exists('value', $operation)
        || array_diff(array_keys($operation), ['op', 'path', 'value']) !== []) {
        throw new \InvalidArgumentException('storyline_overlay_operation_invalid:' . $index);
      }
      $segments = explode('/', substr($operation['path'], 1));
      foreach ($segments as &$segment) {
        if (preg_match('/~(?![01])/', $segment)) {
          throw new \InvalidArgumentException('storyline_overlay_pointer_invalid:' . $index);
        }
        $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
      }
      unset($segment);
      $key = array_pop($segments);
      $parent = &$document;
      foreach ($segments as $segment) {
        if ($parent instanceof \stdClass && property_exists($parent, $segment)) {
          $parent = &$parent->{$segment};
        }
        elseif (is_array($parent) && preg_match('/^(0|[1-9][0-9]*)$/', $segment)
          && (string) (int) $segment === $segment
          && array_key_exists((int) $segment, $parent)) {
          $parent = &$parent[(int) $segment];
        }
        else {
          throw new \UnexpectedValueException('storyline_overlay_parent_missing:' . $index);
        }
      }
      $value = json_decode($this->encode($operation['value']), FALSE, 512, JSON_THROW_ON_ERROR);
      if ($parent instanceof \stdClass) {
        if (property_exists($parent, $key)) {
          throw new \UnexpectedValueException('storyline_overlay_property_exists:' . $index);
        }
        $parent->{$key} = $value;
      }
      elseif (is_array($parent) && $key === '-') {
        $parent[] = $value;
      }
      else {
        throw new \UnexpectedValueException('storyline_overlay_add_target_invalid:' . $index);
      }
      unset($parent);
    }
    $result = $this->toPhp($document);
    if (!is_array($result)) {
      throw new \UnexpectedValueException('storyline_overlay_result_invalid');
    }
    return $result;
  }

  private function encode(mixed $value): string {
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
  }

  private function toPhp(mixed $value): mixed {
    if ($value instanceof \stdClass) {
      $members = [];
      foreach (get_object_vars($value) as $key => $member) {
        $members[$key] = $this->toPhp($member);
      }
      return array_is_list($members) ? (object) $members : $members;
    }
    if (is_array($value)) {
      return array_map($this->toPhp(...), $value);
    }
    return $value;
  }

}
