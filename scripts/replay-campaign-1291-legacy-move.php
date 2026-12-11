<?php

$account = \Drupal::currentUser()->getAccount();
try {
  $editor = \Drupal\user\Entity\User::load(1);
  \Drupal::currentUser()->setAccount($editor);
  $controller = \Drupal::service('class_resolver')
    ->getInstanceFromDefinition(\Drupal\dungeoncrawler_content\Controller\CampaignEntityController::class);
  $request = new Symfony\Component\HttpFoundation\Request(
    [],
    [],
    [],
    [],
    [],
    [],
    json_encode([
      'locationType' => 'room',
      'locationRef' => '71d3a23f-cb28-52a2-837b-cd02004c01bc',
      'stateData' => [
        'placement' => [
          'room_id' => '71d3a23f-cb28-52a2-837b-cd02004c01bc',
          'hex' => ['q' => 12, 'r' => -27],
        ],
      ],
    ], JSON_THROW_ON_ERROR),
  );
  try {
    $response = $controller->moveEntity(1291, 'pc-1291-8596', $request);
    echo json_encode([
      'status' => $response->getStatusCode(),
      'body' => $response->getContent(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
  }
  catch (\Throwable $exception) {
    echo json_encode([
      'exception' => get_class($exception),
      'message' => $exception->getMessage(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
  }
}
finally {
  \Drupal::currentUser()->setAccount($account);
}
