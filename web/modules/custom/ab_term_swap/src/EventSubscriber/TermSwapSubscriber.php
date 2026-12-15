<?php

declare(strict_types=1);

namespace Drupal\ab_term_swap\EventSubscriber;

use Drupal\ab_term_swap\TermSwapper;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Render\HtmlResponse;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Swaps a configured term in HTML responses while the flag is on.
 */
final class TermSwapSubscriber implements EventSubscriberInterface {

  /**
   * Route that edits the term and must show it unchanged.
   */
  private const SETTINGS_ROUTE = 'ab_term_swap.settings';

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly TermSwapper $swapper,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After the dynamic page cache stores the original HTML, and before
    // AJAX commands are encoded.
    return [KernelEvents::RESPONSE => ['onResponse', -50]];
  }

  /**
   * Applies the display swap and tags the page with the config.
   */
  public function onResponse(ResponseEvent $event): void {
    $response = $event->getResponse();
    $config = $this->configFactory->get('ab_term_swap.settings');
    if ($response instanceof HtmlResponse) {
      $response->addCacheableDependency($config);
    }
    if (!$config->get('enabled')) {
      return;
    }
    if ($event->getRequest()->attributes->get('_route') === self::SETTINGS_ROUTE) {
      return;
    }
    $source = trim((string) $config->get('source'));
    $replacement = (string) $config->get('replacement');
    if ($source === '' || $source === $replacement) {
      return;
    }
    if ($response instanceof AjaxResponse) {
      $commands = &$response->getCommands();
      foreach ($commands as $index => $command) {
        $commands[$index] = $this->swapper->swapStructure($command, $source, $replacement);
      }
      return;
    }
    $this->swapHtmlResponse($response, $source, $replacement);
  }

  /**
   * Replaces the term in an HTML body.
   */
  private function swapHtmlResponse(Response $response, string $source, string $replacement): void {
    if (!$response instanceof HtmlResponse) {
      $content_type = (string) $response->headers->get('Content-Type', '');
      if (!str_starts_with($content_type, 'text/html')) {
        return;
      }
    }
    $content = $response->getContent();
    if (!is_string($content) || $content === '') {
      return;
    }
    $response->setContent($this->swapper->swapHtml($content, $source, $replacement));
  }

}
