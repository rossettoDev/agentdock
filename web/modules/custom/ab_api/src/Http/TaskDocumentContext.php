<?php

declare(strict_types=1);

namespace Drupal\ab_api\Http;

use Drupal\ab_agent\AgentAccessDeniedException;
use Drupal\ab_agent\AgentTokenScope;
use Drupal\ab_core\Authorization\ActorContext;
use Drupal\ab_document\DocumentService;
use Symfony\Component\HttpFoundation\Request;

/**
 * Adds the explicit document list to a task when the caller may read it.
 *
 * Reading the list never claims a task or creates an execution.
 */
final class TaskDocumentContext {

  public function __construct(
    private readonly ApiCaller $caller,
    private readonly DocumentService $documents,
    private readonly DocumentProjection $projection,
  ) {}

  /**
   * Adds documents when the caller may read board documents.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   Current API request.
   * @param string $workspaceUuid
   *   Workspace from the path.
   * @param string $taskUuid
   *   Task being read.
   * @param array<string, mixed> $document
   *   Public task document.
   *
   * @return array<string, mixed>
   *   Task document, optionally with documents.
   */
  public function enrich(Request $request, string $workspaceUuid, string $taskUuid, array $document): array {
    $actor = $this->caller->actor($request, $workspaceUuid);
    if ($actor->actorType === ActorContext::TYPE_AGENT) {
      try {
        $this->caller->assertScope($actor, AgentTokenScope::DOCUMENTS_READ);
      }
      catch (AgentAccessDeniedException) {
        return $document;
      }
    }
    $links = $this->documents->taskDocumentsOrNull($actor, $taskUuid);
    if ($links === NULL) {
      return $document;
    }
    $items = [];
    foreach ($links as $link) {
      $items[] = $this->projection->taskLink($link);
    }
    $document['documents'] = $items;
    return $document;
  }

}
