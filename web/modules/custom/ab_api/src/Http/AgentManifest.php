<?php

declare(strict_types=1);

namespace Drupal\ab_api\Http;

use Drupal\ab_agent\AgentTokenManager;
use Drupal\ab_agent\AgentTokenScope;
use Drupal\ab_agent\StoredAgentToken;
use Drupal\ab_api\ApiException;
use Drupal\ab_api\ProblemDetails;
use Drupal\ab_core\Authorization\ActorContext;
use Drupal\Core\Extension\ModuleExtensionList;
use Symfony\Component\HttpFoundation\Request;

/**
 * Publishes the adapter floor, required scopes and the operating guide.
 *
 * The token keeps the scopes it was issued. This read reports the gap.
 * It does not grant a missing scope.
 */
final class AgentManifest {

  /**
   * Contract revision that introduced this read.
   */
  public const API_VERSION = '1.4.0';

  /**
   * Oldest adapter that can fetch this guide.
   */
  public const ADAPTER_MIN_VERSION = '1.1.0';

  /**
   * Guide revision served with the manifest.
   */
  public const GUIDE_VERSION = '1';

  public function __construct(
    private readonly ApiCaller $caller,
    private readonly AgentTokenManager $tokens,
    private readonly ModuleExtensionList $modules,
    private readonly string $root,
  ) {}

  /**
   * Returns the manifest for one authenticated workspace caller.
   *
   * @return array<string, mixed>
   *   Versions, scopes and the operating guide.
   */
  public function read(Request $request, string $workspaceUuid): array {
    $actor = $this->caller->actor($request, $workspaceUuid);
    $required = AgentTokenScope::all();
    $tokenScopes = [];
    $missing = [];
    if ($actor->actorType === ActorContext::TYPE_AGENT) {
      $token = is_string($actor->tokenId) ? $this->tokens->load($actor->tokenId) : NULL;
      if ($token instanceof StoredAgentToken) {
        $tokenScopes = $this->split($token->scopes);
        $missing = array_values(array_diff($required, $tokenScopes));
      }
    }
    return [
      'api_version' => self::API_VERSION,
      'adapter_min_version' => self::ADAPTER_MIN_VERSION,
      'guide_version' => self::GUIDE_VERSION,
      'required_scopes' => $required,
      'token_scopes' => $tokenScopes,
      'missing_scopes' => $missing,
      'guide_markdown' => $this->guide(),
    ];
  }

  /**
   * Reads the guide shipped with the module.
   */
  private function guide(): string {
    $path = $this->root . '/' . $this->modules->getPath('ab_api') . '/resources/agent-guide.md';
    $contents = is_file($path) ? file_get_contents($path) : FALSE;
    if (!is_string($contents) || trim($contents) === '') {
      throw new ApiException(500, 'internal', ProblemDetails::fixedDetail(500));
    }
    return $contents;
  }

  /**
   * Splits the stored scope list.
   *
   * @return list<string>
   *   Scope ids in stored order.
   */
  private function split(string $scopes): array {
    $parts = [];
    foreach (explode(',', $scopes) as $scope) {
      if ($scope !== '') {
        $parts[] = $scope;
      }
    }
    return $parts;
  }

}
