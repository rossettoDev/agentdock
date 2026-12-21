<?php

declare(strict_types=1);

namespace Drupal\ab_api\Controller;

use Drupal\ab_api\Http\AgentManifest;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Serves the agent manifest under /api/agent-board/v1.
 *
 * Access stays in AgentManifest. This controller only forwards the
 * request and returns JSON.
 */
final class AgentManifestController extends ControllerBase {

  public function __construct(
    #[Autowire(service: AgentManifest::class)]
    private readonly AgentManifest $manifest,
  ) {}

  /**
   * Returns versions, scopes and the operating guide.
   */
  public function read(Request $request, string $workspace_id): JsonResponse {
    return new JsonResponse($this->manifest->read($request, $workspace_id));
  }

}
