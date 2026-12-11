<?php

$account = \Drupal::currentUser()->getAccount();
try {
  $editor = \Drupal\user\Entity\User::load(1);
  \Drupal::currentUser()->setAccount($editor);
  $controller = \Drupal::service('class_resolver')
    ->getInstanceFromDefinition(\Drupal\dungeoncrawler_content\Controller\CampaignEntityController::class);
  $h3 = '8e489e3467764e7';
  $payloads = [
    ['targetH3' => $h3],
    [
      'locationType' => 'room',
      'locationRef' => '71d3a23f-cb28-52a2-837b-cd02004c01bc',
      'stateData' => [
        'placement' => [
          'room_id' => '71d3a23f-cb28-52a2-837b-cd02004c01bc',
          'hex' => ['q' => 12, 'r' => -27],
        ],
      ],
    ],
  ];
  foreach ($payloads as $payload) {
    $request = new Symfony\Component\HttpFoundation\Request(
      [],
      [],
      [],
      [],
      [],
      [],
      json_encode($payload, JSON_THROW_ON_ERROR),
    );
    try {
      $response = $controller->moveEntity(1290, 'pc-1290-8596', $request);
      echo json_encode([
        'payload' => $payload,
        'status' => $response->getStatusCode(),
        'body' => $response->getContent(),
      ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    }
    catch (\Throwable $exception) {
      echo json_encode([
        'payload' => $payload,
        'exception' => get_class($exception),
        'message' => $exception->getMessage(),
      ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    }
  }
}
finally {
  \Drupal::currentUser()->setAccount($account);
}
