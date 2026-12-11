<?php

$account = \Drupal::currentUser()->getAccount();
try {
  $editor = \Drupal\user\Entity\User::load(1);
  \Drupal::currentUser()->setAccount($editor);
  $controller = \Drupal::service('class_resolver')
    ->getInstanceFromDefinition(\Drupal\dungeoncrawler_content\Controller\CampaignEntityController::class);

  $current = '8e489e3467764e7';
  $neighbors = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3GridDisk($current, 1);
  foreach ([$current, ...array_slice($neighbors, 1, 2)] as $target) {
    $request = new Symfony\Component\HttpFoundation\Request(
      [],
      [],
      [],
      [],
      [],
      [],
      json_encode(['targetH3' => $target], JSON_THROW_ON_ERROR),
    );
    try {
      $response = $controller->moveEntity(1290, 'pc-1290-8596', $request);
      echo json_encode([
        'targetH3' => $target,
        'status' => $response->getStatusCode(),
        'body' => $response->getContent(),
      ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    }
    catch (\Throwable $exception) {
      echo json_encode([
        'targetH3' => $target,
        'exception' => get_class($exception),
        'message' => $exception->getMessage(),
      ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    }
  }
}
finally {
  \Drupal::currentUser()->setAccount($account);
}
