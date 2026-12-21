<?php

declare(strict_types=1);

namespace Drupal\Tests\ab_ui\Functional;

use Drupal\ab_board\Entity\Board;
use Drupal\ab_board\Entity\Task;
use Drupal\Tests\BrowserTestBase;

/**
 * Verifies board documents and the task reference in the session.
 *
 * @group ab_ui
 */
class DocumentUiTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ab_ui'];

  /**
   * A human publishes a document and links it to a task.
   */
  public function testHumanPublishesAndLinksDocument(): void {
    $ada = $this->drupalCreateUser();
    $this->drupalLogin($ada);
    $this->drupalGet('workspaces/add');
    $this->submitForm([
      'name' => 'Casa Docs',
      'timezone' => 'America/Sao_Paulo',
    ], 'Criar workspace');
    $this->drupalGet('boards/add');
    $this->submitForm([
      'name' => 'Quadro Docs',
      'description' => '',
    ], 'Criar board');
    $board = $this->boardByName('Quadro Docs');

    $this->drupalGet('/boards/' . $board->uuid() . '/tasks/add');
    $this->submitForm([
      'title' => 'Ler a arquitetura',
    ], 'Criar tarefa');
    $task = $this->taskByTitle('Ler a arquitetura');

    $this->drupalGet('/boards/' . $board->uuid() . '/docs');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Nenhum documento neste quadro.');
    $this->clickLink('Novo documento');
    $this->submitForm([
      'title' => 'Arquitetura do quadro',
      'content_markdown' => 'O claim é atômico.',
    ], 'Publicar');
    $this->assertSession()->pageTextContains('Documento publicado.');
    $this->assertSession()->pageTextContains('Arquitetura do quadro');
    $this->assertSession()->pageTextContains('arquitetura-do-quadro');
    $this->assertSession()->pageTextContains('O claim é atômico.');
    $this->assertSession()->buttonExists('Arquivar');

    $this->drupalGet('/tasks/' . $task->uuid());
    $this->assertSession()->statusCodeEquals(200);
    $document = $this->assertSession()->selectExists('document');
    $document->selectOption('Arquitetura do quadro');
    $this->submitForm([], 'Adicionar documento');
    $this->assertSession()->pageTextContains('Documento adicionado à tarefa.');
    $this->assertSession()->linkExists('Arquitetura do quadro');

    $this->clickLink('Arquitetura do quadro');
    $this->submitForm([], 'Arquivar');
    $this->assertSession()->pageTextContains('Documento arquivado.');
    $this->assertSession()->pageTextContains('Arquivado');
    $this->assertSession()->buttonNotExists('Arquivar');

    $this->drupalGet('/boards/' . $board->uuid() . '/docs');
    $this->assertSession()->linkNotExists('Arquitetura do quadro');
    $this->drupalGet('/boards/' . $board->uuid() . '/docs', ['query' => ['status' => 'archived']]);
    $this->assertSession()->linkExists('Arquitetura do quadro');
  }

  /**
   * Loads a board by name.
   */
  private function boardByName(string $name): Board {
    $ids = \Drupal::entityTypeManager()->getStorage('ab_board')->getQuery()
      ->accessCheck(FALSE)
      ->condition('name', $name)
      ->range(0, 1)
      ->execute();
    $board = $ids === [] ? NULL : \Drupal::entityTypeManager()->getStorage('ab_board')->load(reset($ids));
    $this->assertInstanceOf(Board::class, $board);
    return $board;
  }

  /**
   * Loads a task by title.
   */
  private function taskByTitle(string $title): Task {
    $ids = \Drupal::entityTypeManager()->getStorage('ab_task')->getQuery()
      ->accessCheck(FALSE)
      ->condition('title', $title)
      ->range(0, 1)
      ->execute();
    $task = $ids === [] ? NULL : \Drupal::entityTypeManager()->getStorage('ab_task')->load(reset($ids));
    $this->assertInstanceOf(Task::class, $task);
    return $task;
  }

}
