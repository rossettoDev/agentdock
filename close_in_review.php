<?php

/**
 * @file
 * Moves in_review tasks on one board to done through TaskReview.
 *
 * Legacy one-off script. Prefer the UI or POST .../tasks/{id}/approve.
 * Direct status writes left active_execution set and confused agents.
 */

declare(strict_types=1);

use Drupal\ab_agent\TaskReview;
use Drupal\ab_board\Entity\Task;

$board_uuid = '27f43bb5-e88e-4f15-98b0-37964440d701';
$boards = \Drupal::entityTypeManager()->getStorage('ab_board')->loadByProperties(['uuid' => $board_uuid]);
$board = $boards ? reset($boards) : NULL;
if (!$board) {
  throw new \RuntimeException('Board not found');
}
$storage = \Drupal::entityTypeManager()->getStorage('ab_task');
$ids = $storage->getQuery()->accessCheck(FALSE)
  ->condition('board', $board->id())
  ->condition('status', 'in_review')
  ->execute();
echo 'matched=' . count($ids) . "\n";
$reviews = \Drupal::service(TaskReview::class);
assert($reviews instanceof TaskReview);
foreach ($storage->loadMultiple($ids) as $task) {
  if (!$task instanceof Task) {
    continue;
  }
  $version = (int) $task->get('version')->getString();
  $reviews->approve((string) $task->uuid(), $version);
  echo 'DONE|#' . $task->id() . '|' . $task->label() . "\n";
}
echo "DONE_ALL\n";
