<?php

declare(strict_types=1);

namespace Drupal\ab_api\Controller;

use Drupal\ab_api\Http\DocumentCommands;
use Drupal\ab_api\StoredResponse;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Serves the document HTTP routes under /api/agent-board/v1.
 *
 * Access stays in DocumentCommands and DocumentService. This controller
 * only forwards the request and returns JSON envelopes.
 */
final class DocumentController extends ControllerBase {

  public function __construct(
    #[Autowire(service: DocumentCommands::class)]
    private readonly DocumentCommands $documents,
  ) {}

  /**
   * Lists documents on one board.
   */
  public function listing(Request $request, string $workspace_id): JsonResponse {
    return new JsonResponse($this->documents->listing($request, $workspace_id));
  }

  /**
   * Creates a published document.
   */
  public function createDocument(Request $request, string $workspace_id): JsonResponse {
    return $this->stored($this->documents->create($request, $workspace_id));
  }

  /**
   * Reads one document, including an archived one.
   */
  public function view(Request $request, string $workspace_id, string $document_id): JsonResponse {
    return new JsonResponse($this->documents->get($request, $workspace_id, $document_id));
  }

  /**
   * Creates a new revision of a published document.
   */
  public function revise(Request $request, string $workspace_id, string $document_id): JsonResponse {
    return $this->stored($this->documents->revise($request, $workspace_id, $document_id));
  }

  /**
   * Archives a published document. Humans only.
   */
  public function archive(Request $request, string $workspace_id, string $document_id): JsonResponse {
    return $this->stored($this->documents->archive($request, $workspace_id, $document_id));
  }

  /**
   * Lists revisions of one document.
   */
  public function revisions(Request $request, string $workspace_id, string $document_id): JsonResponse {
    return new JsonResponse($this->documents->revisions($request, $workspace_id, $document_id));
  }

  /**
   * Returns a stored success body without encoding it twice.
   */
  private function stored(StoredResponse $stored): JsonResponse {
    return new JsonResponse($stored->body, $stored->status, [], TRUE);
  }

}
